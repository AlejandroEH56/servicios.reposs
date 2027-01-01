<?php

namespace App\Modules\Inventories\Infrastructure\Persistence;

use App\Modules\AcademicPlanning\Application\LaboratoryCalendar;
use App\Modules\AcademicPlanning\Application\PlanningDirectory;
use App\Modules\IAM\Application\AuthorizationDirectory;
use App\Modules\IAM\Application\IdentityDirectory;
use App\Modules\Inventories\Application\InventoryDirectory;
use App\Modules\Inventories\Domain\ItemType;
use App\Modules\Organization\Application\OrganizationDirectory;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InventoryStore implements InventoryDirectory
{
    private const COMMON = ['name' => 'nombre', 'code' => 'codigo_inventario', 'serial' => 'numero_serie', 'brand' => 'marca', 'model' => 'modelo', 'description' => 'descripcion', 'acquiredOn' => 'fecha_adquisicion', 'expiresOn' => 'fecha_caducidad'];

    public function __construct(private PlanningDirectory $planning, private LaboratoryCalendar $calendar, private OrganizationDirectory $organization, private IdentityDirectory $identities, private AuthorizationDirectory $permissions) {}

    /** @return list<string> */
    private function responsible(string $actor): array
    {
        if (! $this->permissions->allows($actor, 'inventarios.administrar', $actor)) {
            return [];
        }
        $employee = $this->organization->employees($actor, '')[0] ?? null;

        return $employee && $employee['status'] === 'ACTIVO' ? $this->planning->responsibleLaboratoryIds($employee['id']) : [];
    }

    public function handle(string $actor, string $action, ?string $inventory, ?string $record, array $input, ?int $version, ?string $key, string $correlation): array
    {
        try {
            return DB::transaction(function () use ($actor, $action, $inventory, $record, $input, $version, $key, $correlation): array {
                $write = ! in_array($action, ['index', 'dashboard', 'locations', 'items', 'item', 'access'], true);
                if ($write) {
                    DB::table('inventario_controles')->where('codigo', 'WRITER')->lockForUpdate()->firstOrFail();
                    $this->calendar->lockForCapture();
                }
                $owned = $this->responsible($actor);
                $levels = DB::table('inventario_permisos_acceso')->where('id_identidad', $actor)->where('activo', true)->pluck('nivel_acceso', 'id_laboratorio')->all();
                foreach ($owned as $lab) {
                    $levels[$lab] = 'ADMIN';
                }
                if ($action === 'index') {
                    $items = [];
                    $available = [];
                    $existing = DB::table('inventario_inventarios')->whereIn('id_laboratorio', array_keys($levels))->get()->keyBy('id_laboratorio');
                    foreach ($levels as $lab => $level) {
                        $laboratory = $this->planning->read('laboratories', $lab, []);
                        $entry = ['laboratoryId' => $lab, 'name' => $laboratory['name'], 'code' => $laboratory['code'], 'level' => $level];
                        if (isset($existing[$lab])) {
                            $items[] = $entry + ['id' => $existing[$lab]->id, 'active' => $laboratory['active'] && $existing[$lab]->estado === 'ACTIVO'];
                        } elseif (in_array($lab, $owned, true) && $laboratory['active']) {
                            $available[] = $entry;
                        }
                    }

                    return ['items' => $items, 'available' => $available];
                }
                if ($action === 'initialize') {
                    $lab = $input['laboratoryId'];
                    abort_unless(in_array($lab, $owned, true), 403);
                } else {
                    $root = DB::table('inventario_inventarios')->where('id', $inventory)->first() ?? abort(404);
                    $lab = $root->id_laboratorio;
                    $level = $levels[$lab] ?? abort(404);
                    if (in_array($action, ['access', 'assign', 'create-location', 'edit-location', 'retire'], true)) {
                        abort_unless($level === 'ADMIN', 403);
                    }
                    if (! $write) {
                        return $this->read($root, $action, $record, $input);
                    }
                    abort_unless(in_array($level, ['ADMIN', 'EDITOR'], true), 403);
                    abort_unless($root->estado === 'ACTIVO', 409);
                }
                abort_unless($this->planning->read('laboratories', $lab, [])['active'], 409);
                abort_if($key === null, 422);
                $cache = hash('sha256', implode('|', [$actor, $key]));
                $hash = hash('sha256', json_encode([$action, $inventory, $record, $input, $version], JSON_THROW_ON_ERROR));
                $previous = DB::table('inventario_claves_idempotencia')->where('clave', $cache)->first();
                if ($previous) {
                    abort_unless(hash_equals($previous->hash_solicitud, $hash) && $previous->expira_en > now()->format('Y-m-d H:i:s'), 409);

                    return json_decode($previous->cuerpo_respuesta, true, flags: JSON_THROW_ON_ERROR);
                }
                $id = $record ?? (string) Str::ulid();
                if ($action === 'initialize') {
                    DB::table('inventario_inventarios')->insert(['id' => $id, 'id_laboratorio' => $lab, 'estado' => 'ACTIVO', 'inicializado_en' => now(), 'id_identidad_inicializador' => $actor, 'creado_en' => now(), 'actualizado_en' => now()]);
                    $result = ['id' => $id];
                } elseif ($action === 'assign') {
                    abort_if($actor === $id, 403);
                    $old = DB::table('inventario_permisos_acceso')->where(['id_laboratorio' => $lab, 'id_identidad' => $id])->first();
                    abort_unless((int) ($old->version ?? 0) === $version, 409);
                    $revoke = $input['level'] === 'REVOCADO';
                    if ($revoke) {
                        abort_unless($old && $old->activo, 409);
                    } else {
                        abort_unless(($this->identities->find($id)['status'] ?? null) === 'ACTIVA', 422);
                    }
                    $values = ['activo' => ! $revoke, 'nivel_acceso' => $revoke ? $old->nivel_acceso : $input['level'], 'version' => $version + 1, 'revocado_en' => $revoke ? now() : null];
                    if (! $revoke) {
                        $values += ['id_identidad_otorgante' => $actor, 'otorgado_en' => now()];
                    }
                    if ($old) {
                        DB::table('inventario_permisos_acceso')->where('id', $old->id)->update($values);
                    } else {
                        DB::table('inventario_permisos_acceso')->insert($values + ['id' => (string) Str::ulid(), 'id_identidad' => $id, 'id_laboratorio' => $lab]);
                    }
                    $result = ['id' => $id, 'version' => $version + 1, 'level' => $input['level']];
                } elseif (in_array($action, ['create-location', 'edit-location'], true)) {
                    $result = $this->location((string) $inventory, $id, $input, $version);
                } else {
                    $result = $this->saveItem($actor, (string) $inventory, $id, $action, $input, $version);
                }
                DB::table('compartido_registros_auditoria')->insert(['id' => (string) Str::ulid(), 'ocurrido_en' => now(), 'id_identidad_actor' => $actor, 'nombre_contexto' => 'Inventories', 'accion' => strtoupper(str_replace('-', '_', $action)), 'tipo_sujeto' => match ($action) {
                    'assign' => 'InventoryAccess','initialize' => 'Inventory','create-location','edit-location' => 'Location',default => 'InventoryItem'
                }, 'id_sujeto' => $id, 'id_correlacion' => $correlation, 'metadatos' => json_encode(['laboratoryId' => $lab, 'level' => $input['level'] ?? null, 'version' => $result['version'] ?? null], JSON_THROW_ON_ERROR)]);
                DB::table('inventario_claves_idempotencia')->insert(['clave' => $cache, 'hash_solicitud' => $hash, 'cuerpo_respuesta' => json_encode($result, JSON_THROW_ON_ERROR), 'expira_en' => now()->addDay()]);

                return $result;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Código, serie, etiqueta o ubicación duplicados.');
        }
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    private function read(object $root, string $action, ?string $record, array $input): array
    {
        $query = DB::table('inventario_articulos')->where('id_inventario', $root->id);
        if ($action === 'dashboard') {
            return ['total' => (clone $query)->count(), 'retired' => (clone $query)->where('estado', 'RETIRADO')->count(),
                'locations' => DB::table('inventario_ubicaciones')->where('id_inventario', $root->id)->count(),
                'byType' => (object) $query->selectRaw('tipo_articulo, COUNT(*) AS total')->groupBy('tipo_articulo')->pluck('total', 'tipo_articulo')->all()];
        }
        if ($action === 'locations') {
            return ['items' => DB::table('inventario_ubicaciones')->where('id_inventario', $root->id)->orderBy('nombre')->get()->map(fn ($r) => ['id' => $r->id, 'parentId' => $r->id_padre, 'name' => $r->nombre, 'kind' => $r->tipo_ubicacion, 'version' => (int) $r->version])->all()];
        }
        if ($action === 'access') {
            $grants = DB::table('inventario_permisos_acceso')->where('id_laboratorio', $root->id_laboratorio)->get()->keyBy('id_identidad');
            $people = $this->identities->search($input['q'] ?? '');
            $items = [];
            foreach ($people as $person) {
                $g = $grants[$person['id']] ?? null;
                $items[] = ['id' => $person['id'], 'name' => $person['displayName'], 'level' => $g?->activo ? $g->nivel_acceso : 'REVOCADO', 'version' => (int) ($g->version ?? 0)];
            }

            return ['items' => $items];
        }
        if ($action === 'item') {
            $row = $query->where('id', $record)->first() ?? abort(404);

            return $this->present($row, true);
        }
        if (isset($input['type'])) {
            $query->where('tipo_articulo', $input['type']);
        }
        if (isset($input['after'])) {
            $query->where('id', '>', $input['after']);
        }
        if (isset($input['q'])) {
            $query->where('nombre', 'like', '%'.$input['q'].'%');
        }
        $rows = $query->orderBy('id')->limit(26)->get();

        return ['items' => $rows->take(25)->map(fn ($r) => $this->present($r, false))->all(), 'nextCursor' => $rows->count() > 25 ? $rows[24]->id : null];
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    private function location(string $inventory, string $id, array $input, ?int $version): array
    {
        $locations = DB::table('inventario_ubicaciones')->where('id_inventario', $inventory)->where('activo', true)->get()->keyBy('id');
        if ($version !== null) {
            $current = $locations[$id] ?? abort(404);
            abort_unless((int) $current->version === $version, 409);
        }
        $seen = [$id => true];
        $parent = $input['parentId'];
        while ($parent !== null) {
            abort_if(isset($seen[$parent]), 409, 'La ubicación formaría un ciclo.');
            $seen[$parent] = true;
            $parent = ($locations[$parent] ?? abort(422))->id_padre;
        }
        $name = Str::squish($input['name']);
        abort_if($name === '', 422);
        $values = ['id_padre' => $input['parentId'], 'nombre' => $name, 'nombre_normalizado' => mb_strtolower($name), 'tipo_ubicacion' => $input['kind'], 'version' => ($version ?? 0) + 1, 'actualizado_en' => now()];
        if ($version === null) {
            DB::table('inventario_ubicaciones')->insert($values + ['id' => $id, 'id_inventario' => $inventory, 'creado_en' => now()]);
        } else {
            DB::table('inventario_ubicaciones')->where('id', $id)->update($values);
        }

        return ['id' => $id, 'version' => $values['version']];
    }

    /** @return array<string,mixed> */
    private function present(object $row, bool $full): array
    {
        $type = ItemType::from($row->tipo_articulo);
        $data = ['id' => $row->id, 'type' => $type->value, 'version' => (int) $row->version, 'status' => $row->estado, 'locationId' => $row->id_ubicacion, 'quantity' => (string) $row->cantidad, 'unit' => $row->codigo_unidad];
        foreach (self::COMMON as $field => $column) {
            $data[$field] = $row->$column;
        }
        if ($full) {
            foreach (ItemType::cases() as $case) {
                $detail = DB::table('inventario_detalles_'.strtolower($case->value))->where('id_articulo', $row->id)->first();
                abort_unless(($detail !== null) === ($case === $type), 409, 'Detalle inconsistente.');
                if ($detail !== null) {
                    foreach ($type->fields() as $key => $column) {
                        $value = $detail->$column;
                        $data[$type->block()][$key] = $value !== null && in_array($key, ['minimum', 'reorder'], true) ? (string) $value : $value;
                    }
                }
            }
        }

        return $data;
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    private function saveItem(string $actor, string $inventory, string $id, string $action, array $input, ?int $version): array
    {
        $query = DB::table('inventario_articulos')->where('id_inventario', $inventory)->where('id', $id);
        if ($action !== 'register') {
            $current = (clone $query)->first() ?? abort(404);
            abort_unless((int) $current->version === $version && $current->estado !== 'RETIRADO', 409);
            $this->present($current, true);
        }
        $values = ['version' => ($version ?? 0) + 1, 'actualizado_en' => now()];
        if ($action === 'retire') {
            $query->update($values + ['estado' => 'RETIRADO', 'retirado_en' => now()]);
        } else {
            $type = ItemType::from($input['type']);
            if (isset($current)) {
                abort_unless($current->tipo_articulo === $type->value, 409);
            }
            foreach (self::COMMON as $field => $column) {
                if (array_key_exists($field, $input)) {
                    $values[$column] = in_array($field, ['code', 'serial'], true) && $input[$field] !== null ? mb_strtoupper(trim($input[$field])) : $input[$field];
                }
            }
            // A PATCH may supply just one end of the date range or explicitly clear it.
            $dates = $values + (array) ($current ?? []);
            if (isset($dates['fecha_adquisicion'], $dates['fecha_caducidad'])) {
                abort_if($dates['fecha_caducidad'] < $dates['fecha_adquisicion'], 422, 'La caducidad no puede ser anterior a la adquisición.');
            }
            $detail = [];
            foreach ($type->fields() as $field => $column) {
                if (array_key_exists($field, $input[$type->block()])) {
                    $detail[$column] = $input[$type->block()][$field];
                }
            }
            $table = DB::table('inventario_detalles_'.strtolower($type->value));
            if ($action === 'register') {
                abort_unless(DB::table('inventario_ubicaciones')->where(['id_inventario' => $inventory, 'id' => $input['locationId'], 'activo' => true])->exists(), 422);
                DB::table('inventario_articulos')->insert($values + ['id' => $id, 'id_inventario' => $inventory, 'id_ubicacion' => $input['locationId'], 'tipo_articulo' => $type->value, 'cantidad' => $input['quantity'], 'codigo_unidad' => strtoupper($input['unit']), 'estado' => 'ACTIVO', 'creado_en' => now()]);
                $table->insert(['id_articulo' => $id] + $detail);
            } else {
                $query->update($values);
                $table->where('id_articulo', $id)->update($detail);
            }
        }
        $result = $this->present(DB::table('inventario_articulos')->where('id_inventario', $inventory)->where('id', $id)->firstOrFail(), true);
        if ($action !== 'edit') {
            DB::table('inventario_movimientos')->insert(['id' => (string) Str::ulid(), 'id_articulo' => $id, 'tipo_movimiento' => $action === 'register' ? 'REGISTRADO' : 'RETIRADO',
                'id_identidad_actor' => $actor, 'ocurrido_en' => now(), 'motivo' => $input['reason'] ?? null, 'variacion_cantidad' => $input['quantity'] ?? null, 'id_ubicacion_destino' => $input['locationId'] ?? null]);
        }

        return $result;
    }
}
