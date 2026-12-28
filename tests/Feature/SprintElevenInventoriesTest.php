<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\AcademicPlanning\Application\PlanningDirectory;
use App\Modules\Organization\Application\OrganizationDirectory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SprintElevenInventoriesTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = '/api/v1/inventories';

    private User $admin;

    private User $guest;

    private string $first;

    private string $second;

    private string $location;

    private function login(User $user): void
    {
        $this->actingAs($user)->withSession(['iam_authenticated_at' => now()->timestamp, 'iam_last_activity' => now()->timestamp, 'iam_authorization_version' => $user->version_autorizacion]);
    }

    private function headersFor(int $version = 1): array
    {
        return ['Idempotency-Key' => (string) Str::uuid(), 'If-Match' => '"'.$version.'"'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create();
        $this->guest = User::factory()->create();
        foreach (['ADMIN_PLANIFICACION', 'ADMIN_ORGANIZACION', 'INVENTARIO_RESPONSABLE'] as $role) {
            DB::table('iam_identidad_roles')->insert(['id_identidad' => $this->admin->id, 'id_rol' => DB::table('iam_roles')->where('codigo', $role)->value('id'), 'id_identidad_otorgante' => $this->admin->id, 'otorgado_en' => now()]);
        }
        $employee = app(OrganizationDirectory::class)->execute('createEmployee', null, ['identityId' => $this->admin->id, 'givenNames' => 'Responsable', 'firstSurname' => 'Ensayo'], $this->admin->id, (string) Str::uuid());
        $this->login($this->admin);
        foreach (['first', 'second'] as $key) {
            $lab = app(PlanningDirectory::class)->execute('laboratories', 'create', null, ['code' => 'INV-'.strtoupper($key), 'name' => 'Lab '.$key, 'status' => 'ACTIVO', 'capacity' => 20, 'careerId' => null, 'responsibleEmployeeId' => $employee['id']], null, (string) Str::uuid(), $this->admin->id, (string) Str::uuid());
            $this->$key = self::ROOT.'/'.$this->postJson(self::ROOT, ['laboratoryId' => $lab['id']], $this->headersFor())->assertCreated()->json('data.id');
        }
        $this->location = $this->postJson($this->first.'/locations', ['name' => 'Sala', 'parentId' => null, 'kind' => 'SALA'], $this->headersFor())->assertCreated()->json('data.id');
    }

    private function payload(): array
    {
        return ['type' => 'EQUIPO', 'code' => 'EQ-11', 'name' => 'Equipo piloto', 'quantity' => '1', 'unit' => 'PIEZA', 'locationId' => $this->location, 'equipment' => ['assetTag' => 'ET-11'], 'serial' => 'SN-11'];
    }

    public function test_all_types_are_atomic_idempotent_and_have_one_matching_detail(): void
    {
        foreach (['EQUIPO' => ['equipment', 'assetTag', 'ET-11'], 'MATERIAL' => ['material', 'minimum', '1.25'], 'REACTIVO' => ['reagent', 'lot', 'LOTE'], 'SOFTWARE' => ['software', 'seats', 2], 'INFRAESTRUCTURA' => ['infrastructure', 'systemType', 'Red']] as $type => [$block,$field,$value]) {
            $body = ['type' => $type, 'code' => $type, 'name' => 'Ejemplo', 'locationId' => $this->location, 'quantity' => '1', 'unit' => 'PIEZA', $block => [$field => $value]];
            $headers = $this->headersFor();
            $id = $this->postJson($this->first.'/items', $body, $headers)->assertCreated()->json('data.id');
            $this->postJson($this->first.'/items', $body, $headers)->assertCreated()->assertJsonPath('data.id', $id);
            $this->getJson($this->first.'/items/'.$id)->assertOk()->assertJsonPath('data.type', $type)->assertJsonStructure(['data' => [$block => [$field]]]);
            $this->assertDatabaseCount('inventario_detalles_'.strtolower($type), 1);
        }
        $this->getJson($this->first.'/dashboard')->assertOk()->assertJsonPath('data.total', 5);
        $this->assertDatabaseCount('inventario_movimientos', 5);
    }

    public function test_wrong_detail_extra_fields_duplicate_serial_and_foreign_location_are_rejected(): void
    {
        $body = $this->payload();
        $this->postJson($this->first.'/items', $body + ['software' => ['seats' => 3]], $this->headersFor())->assertUnprocessable();
        $this->postJson($this->first.'/items', ['type' => 'MATERIAL'] + $body, $this->headersFor())->assertUnprocessable();
        $this->postJson($this->second.'/items', $body, $this->headersFor())->assertUnprocessable();
        $this->postJson($this->first.'/items', $body, $this->headersFor())->assertCreated();
        $this->postJson($this->first.'/items', ['code' => 'OTHER', 'serial' => 'sn-11', 'equipment' => ['condition' => 'OK']] + $body, $this->headersFor())->assertConflict();
        $this->assertDatabaseCount('inventario_articulos', 1);
        $this->assertDatabaseCount('inventario_detalles_equipo', 1);
    }

    public function test_partial_dates_respect_saved_values_and_a_detail_collision_rolls_back_the_article(): void
    {
        $payload = $this->payload() + ['acquiredOn' => '2026-12-01', 'expiresOn' => '2027-01-01'];
        $id = $this->postJson($this->first.'/items', $payload, $this->headersFor())->assertCreated()->json('data.id');
        $uri = $this->first.'/items/'.$id;
        $duplicateTag = ['code' => 'EQ-12', 'serial' => 'SN-12'] + $payload;
        $this->postJson($this->first.'/items', $duplicateTag, $this->headersFor())->assertConflict();
        $this->assertDatabaseCount('inventario_articulos', 1);
        $this->assertDatabaseCount('inventario_movimientos', 1);

        $edit = array_intersect_key($payload, array_flip(['type', 'name', 'code', 'equipment']));
        $this->patchJson($uri, $edit + ['expiresOn' => '2026-11-01'], $this->headersFor())->assertUnprocessable();
        $this->patchJson($uri, $edit + ['acquiredOn' => '2027-02-01'], $this->headersFor())->assertUnprocessable();
        $this->patchJson($uri, $edit + ['expiresOn' => null], $this->headersFor())->assertOk()->assertJsonPath('data.expiresOn', null);
        $this->patchJson($uri, $edit + ['acquiredOn' => '2027-02-01'], $this->headersFor(2))->assertOk();
    }

    public function test_location_tree_rejects_cycles_and_duplicate_siblings(): void
    {
        $body = ['name' => 'Sala', 'kind' => 'SALA', 'parentId' => null];
        $this->postJson($this->first.'/locations', ['name' => ' SALA '] + $body, $this->headersFor())->assertConflict();
        $child = $this->postJson($this->first.'/locations', ['parentId' => $this->location] + $body, $this->headersFor())->assertCreated()->json('data.id');
        $this->patchJson($this->first.'/locations/'.$this->location, ['parentId' => $child] + $body, $this->headersFor())->assertConflict();
        $this->patchJson($this->second.'/locations/'.$this->location, $body, $this->headersFor())->assertNotFound();
        $this->assertDatabaseHas('inventario_ubicaciones', ['id' => $this->location, 'id_padre' => null]);
    }

    public function test_access_is_scoped_revocable_and_cannot_be_self_elevated(): void
    {
        $uri = $this->first.'/access/'.$this->guest->id;
        $this->login($this->guest);
        $this->getJson(self::ROOT)->assertJsonCount(0, 'data.items');
        $this->getJson($this->first.'/dashboard')->assertNotFound();
        $this->login($this->admin);
        $this->putJson($uri, ['level' => 'LECTOR'], $this->headersFor(0))->assertOk();
        $this->login($this->guest);
        $this->getJson($this->first.'/dashboard')->assertOk();
        $this->getJson($this->second.'/items')->assertNotFound();
        $this->postJson($this->first.'/items', $this->payload(), $this->headersFor())->assertForbidden();
        $this->putJson($uri, ['level' => 'ADMIN'], $this->headersFor())->assertForbidden();
        $this->login($this->admin);
        $this->putJson($uri, ['level' => 'EDITOR'], $this->headersFor())->assertOk();
        $this->login($this->guest);
        $id = $this->postJson($this->first.'/items', $this->payload(), $this->headersFor())->assertCreated()->json('data.id');
        $item = $this->first.'/items/'.$id;
        $this->postJson($item.'/retire', ['reason' => 'Retiro de prueba'], $this->headersFor())->assertForbidden();
        $this->login($this->admin);
        $this->getJson($this->second.'/items/'.$id)->assertNotFound();
        $this->putJson($uri, ['level' => 'REVOCADO'], $this->headersFor(2))->assertOk();
        $this->login($this->guest);
        $this->getJson($item)->assertNotFound();
        $this->login($this->admin);
        $edit = ['type' => 'EQUIPO', 'name' => 'Cambio', 'code' => 'EQ-11', 'equipment' => ['condition' => 'OK']];
        $this->patchJson($item, $edit, $this->headersFor())->assertOk()->assertJsonPath('data.version', 2);
        $this->patchJson($item, $edit, $this->headersFor())->assertConflict();
        $this->postJson($item.'/retire', ['reason' => 'Retiro de prueba'], $this->headersFor(2))->assertOk()->assertJsonPath('data.status', 'RETIRADO');
        $this->patchJson($item, $edit, $this->headersFor(3))->assertConflict();
        $this->assertDatabaseCount('inventario_movimientos', 2);
    }
}
