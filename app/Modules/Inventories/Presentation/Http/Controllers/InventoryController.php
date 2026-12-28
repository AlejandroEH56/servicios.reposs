<?php

namespace App\Modules\Inventories\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventories\Application\InventoryDirectory;
use App\Modules\Inventories\Domain\ItemType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InventoryController extends Controller
{
    public function __invoke(Request $request, InventoryDirectory $directory): JsonResponse
    {
        $action = substr((string) $request->route()?->getName(), strlen('inventories.'));
        $input = $request->validate(match ($action) {
            'initialize' => ['laboratoryId' => 'required|ulid'],
            'create-location','edit-location' => ['name' => 'required|string|max:160', 'kind' => 'required|string|max:40', 'parentId' => 'present|nullable|ulid'],
            'register','edit' => $this->itemRules($request, $action === 'register'),
            'retire' => ['reason' => 'required|string|min:3|max:500'],
            'assign' => ['level' => 'required|in:LECTOR,EDITOR,ADMIN,REVOCADO'],
            'access' => ['q' => 'sometimes|string|max:100'],
            'items' => ['after' => 'sometimes|ulid', 'q' => 'sometimes|string|max:100', 'type' => ['sometimes', Rule::enum(ItemType::class)]],
            default => [],
        });
        $extra = array_diff_key($request->all(), $input);
        if ($extra !== []) {
            throw ValidationException::withMessages(array_fill_keys(array_keys($extra), 'Campo inesperado.'));
        }
        $version = null;
        if (in_array($action, ['edit', 'edit-location', 'assign', 'retire'], true)) {
            abort_unless(preg_match('/^"(0|[1-9][0-9]{0,9})"$/D', $request->header('If-Match', ''), $match) === 1, 422);
            $version = (int) $match[1];
        }
        $key = null;
        if (! $request->isMethodSafe()) {
            $key = $request->header('Idempotency-Key', '');
            abort_unless(preg_match('/^[a-zA-Z0-9_-]{16,100}$/D', $key) === 1, 422);
        }
        $data = $directory->handle((string) $request->user()?->getAuthIdentifier(), $action, $request->route('inventory'), $request->route('record'), $input, $version, $key, (string) $request->attributes->get('correlationId'));
        $response = response()->json(['data' => $data], $request->isMethod('POST') && $action !== 'retire' ? 201 : 200)->header('Cache-Control', 'private, no-store');
        if (isset($data['version'])) {
            $response->setEtag((string) $data['version']);
        }

        return $response;
    }

    /** @return array<string,mixed> */
    private function itemRules(Request $request, bool $create): array
    {
        $type = is_string($request->input('type')) ? ItemType::tryFrom($request->input('type')) : null;
        $rules = ['type' => ['required', Rule::enum(ItemType::class)], 'name' => 'required|string|max:255',
            'code' => ['required', 'string', 'regex:/^[A-Za-z0-9_.-]{1,80}$/D'],
            'serial' => 'nullable|string|max:160', 'brand' => 'nullable|string|max:120', 'model' => 'nullable|string|max:120',
            'description' => 'nullable|string|max:4000', 'acquiredOn' => 'nullable|date_format:Y-m-d', 'expiresOn' => 'nullable|date_format:Y-m-d'];
        if ($request->filled('acquiredOn')) {
            $rules['expiresOn'] .= '|after_or_equal:acquiredOn';
        }
        $decimal = ['string', 'regex:/^(0|[1-9][0-9]{0,13})(\.[0-9]{1,4})?$/D'];
        if ($create) {
            $rules += ['locationId' => 'required|ulid', 'quantity' => ['required', ...$decimal], 'unit' => ['required', 'string', 'regex:/^[A-Za-z0-9_.-]{1,30}$/D']];
        }
        if ($type !== null) {
            $block = $type->block();
            $rules[$block] = 'required|array:'.implode(',', array_keys($type->fields()));
            foreach ($type->fields() as $field => $column) {
                $rules[$block.'.'.$field] = match ($field) {
                    'maintenanceOn' => 'nullable|date_format:Y-m-d','seats' => 'nullable|integer|min:1|max:1000000',
                    'minimum','reorder' => ['nullable', ...$decimal],
                    'cas' => ['nullable', 'string', 'regex:/^[0-9-]{1,40}$/D'],
                    'specification' => 'nullable|string|max:4000','condition','concentration','licenseType' => 'nullable|string|max:80',
                    'supplier' => 'nullable|string|max:160',default => 'nullable|string|max:100',
                };
            }
        }

        return $rules;
    }
}
