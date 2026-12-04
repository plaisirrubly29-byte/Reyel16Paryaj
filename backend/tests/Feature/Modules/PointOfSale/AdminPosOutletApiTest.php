<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\PointOfSale\Models\PosAuditEntry;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosStaff;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * API du Super Admin pour les points de vente (V2-H05, partie 1 : PDV et Admin PDV ; spec § 1.1, § 3, D-22 PV-3).
 */
class AdminPosOutletApiTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true]);
        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
    }

    public function test_an_outlet_is_created_inactive_with_a_server_code_and_audited(): void
    {
        $this->send('POST', 'outlets', ['name' => 'Delmas 33', 'address' => 'Route de Delmas'])
            ->assertCreated()
            ->assertJsonPath('data.code', 'PDV-0001')
            ->assertJsonPath('data.status', 'inactive')
            ->assertJsonPath('data.currency', 'HTG')
            ->assertJsonPath('data.admin', null)
            ->assertJsonPath('data.cashiers_count', 0);

        $this->send('POST', 'outlets', ['name' => 'Pétion-Ville'])->assertCreated()->assertJsonPath('data.code', 'PDV-0002');

        $log = AuditLog::where('action', AuditAction::PosOutletCreated)->orderBy('id')->first();
        $this->assertSame('Delmas 33', $log->after['name']);
        $this->assertSame($this->superAdmin->id, $log->actor_id);
        $this->assertSame(2, PosAuditEntry::where('action', 'pos.outlet_created')->count());
    }

    public function test_the_client_cannot_choose_the_code_or_the_status(): void
    {
        $this->send('POST', 'outlets', ['name' => 'Delmas 33', 'code' => 'PDV-9999', 'status' => 'active'])
            ->assertCreated()
            ->assertJsonPath('data.code', 'PDV-0001')
            ->assertJsonPath('data.status', 'inactive');

        $this->send('POST', 'outlets', [])->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_name_and_address_changes_are_audited_with_before_and_after(): void
    {
        $outlet = $this->outlet();

        $this->send('PATCH', "outlets/{$outlet->id}", ['name' => 'Delmas 75'])->assertOk()->assertJsonPath('data.name', 'Delmas 75');
        $this->send('PATCH', "outlets/{$outlet->id}", ['name' => 'Delmas 75'])->assertUnprocessable()->assertJsonPath('error.code', 'no_change');

        $log = AuditLog::where('action', AuditAction::PosOutletUpdated)->sole();
        $this->assertSame('PDV test', $log->before['name']);
        $this->assertSame('Delmas 75', $log->after['name']);
    }

    public function test_an_outlet_is_activated_only_when_ready(): void
    {
        $outlet = $this->outlet();

        $this->send('POST', "outlets/{$outlet->id}/status", ['status' => 'active', 'reason' => 'Ouverture du PDV'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'outlet_not_ready')
            ->assertJsonPath('error.details.missing', ['admin', 'cashier', 'register']);

        $this->send('PUT', "outlets/{$outlet->id}/admin", ['admin_user_id' => $this->account(AccountType::PosAdmin)->id, 'reason' => 'Nomination initiale'])->assertOk();
        $this->send('POST', "outlets/{$outlet->id}/status", ['status' => 'active', 'reason' => 'Ouverture du PDV'])
            ->assertJsonPath('error.details.missing', ['cashier', 'register']);

        $cashier = $this->cashierIn($outlet);
        $this->send('POST', "outlets/{$outlet->id}/status", ['status' => 'active', 'reason' => 'Ouverture du PDV'])
            ->assertJsonPath('error.details.missing', ['register']);

        // V2-H06 : une caisse inactive, ou active sans caissier, ne suffit pas.
        $register = PosRegister::create(['outlet_id' => $outlet->id, 'code' => 'C1', 'name' => 'Caisse 1']);
        PosRegisterAssignment::create(['register_id' => $register->id, 'user_id' => $cashier->id, 'assigned_by' => $this->superAdmin->id]);
        $this->send('POST', "outlets/{$outlet->id}/status", ['status' => 'active', 'reason' => 'Ouverture du PDV'])
            ->assertJsonPath('error.details.missing', ['register']);

        $register->update(['status' => 'active']);
        $this->send('POST', "outlets/{$outlet->id}/status", ['status' => 'active', 'reason' => 'Ouverture du PDV'])
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.cashiers_count', 1);

        $this->assertNotNull($outlet->fresh()->activated_at);
        $log = AuditLog::where('action', AuditAction::PosOutletStatusChanged)->sole();
        $this->assertSame(['status' => 'inactive'], $log->before);
        $this->assertSame('Ouverture du PDV', $log->reason);
    }

    public function test_status_transitions_and_closing_is_final(): void
    {
        $outlet = $this->readyOutlet();
        $status = fn (string $to) => $this->send('POST', "outlets/{$outlet->id}/status", ['status' => $to, 'reason' => 'Test des statuts']);

        $status('active')->assertOk();
        $status('suspended')->assertOk()->assertJsonPath('data.status', 'suspended');
        $status('active')->assertOk();
        $firstActivation = $outlet->fresh()->activated_at;
        $status('inactive')->assertUnprocessable(); // jamais de retour à « inactif »
        $status('closed')->assertOk()->assertJsonPath('data.status', 'closed');

        // Fermé : plus aucun changement.
        $status('active')->assertStatus(409)->assertJsonPath('error.code', 'outlet_closed');
        $this->send('PATCH', "outlets/{$outlet->id}", ['name' => 'Autre'])->assertStatus(409)->assertJsonPath('error.code', 'outlet_closed');
        $this->assertEquals($firstActivation, $outlet->fresh()->activated_at);
    }

    public function test_an_inactive_outlet_cannot_be_suspended(): void
    {
        $outlet = $this->outlet();

        $this->send('POST', "outlets/{$outlet->id}/status", ['status' => 'suspended', 'reason' => 'Test des statuts'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'invalid_status_transition');
    }

    public function test_a_reason_is_required_for_status_and_admin_changes(): void
    {
        $outlet = $this->outlet();

        $this->send('POST', "outlets/{$outlet->id}/status", ['status' => 'closed'])->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.details');
        $this->send('PUT', "outlets/{$outlet->id}/admin", ['admin_user_id' => $this->account(AccountType::PosAdmin)->id])->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.details');
    }

    public function test_only_an_active_outlet_admin_account_can_be_named(): void
    {
        $outlet = $this->outlet();
        $suspended = $this->account(AccountType::PosAdmin);
        $suspended->forceFill(['status' => AccountStatus::Suspended])->save();

        foreach ([User::factory()->create(), $this->account(AccountType::Cashier), $suspended, $this->superAdmin] as $wrong) {
            $this->send('PUT', "outlets/{$outlet->id}/admin", ['admin_user_id' => $wrong->id, 'reason' => 'Nomination initiale'])
                ->assertUnprocessable()
                ->assertJsonPath('error.code', 'validation_failed');
        }

        $this->assertNull($outlet->fresh()->admin_user_id);
    }

    public function test_replacing_the_outlet_admin_cuts_the_former_one_off_immediately(): void
    {
        $outlet = $this->outlet();
        $former = $this->account(AccountType::PosAdmin);
        $next = $this->account(AccountType::PosAdmin);

        $this->send('PUT', "outlets/{$outlet->id}/admin", ['admin_user_id' => $former->id, 'reason' => 'Nomination initiale'])->assertOk();
        $this->flushAuth();
        $this->actingAsVerifiedAdmin($former)->getJson("/api/v1/pos/outlets/{$outlet->id}")->assertOk();

        $this->flushAuth();
        $this->send('PUT', "outlets/{$outlet->id}/admin", ['admin_user_id' => $next->id, 'reason' => 'Remplacement de l\'Admin'])
            ->assertOk()
            ->assertJsonPath('data.admin.id', (string) $next->id);
        $this->send('PUT', "outlets/{$outlet->id}/admin", ['admin_user_id' => $next->id, 'reason' => 'Remplacement de l\'Admin'])
            ->assertJsonPath('error.code', 'no_change');

        $this->flushAuth();
        $this->actingAsVerifiedAdmin($former)->getJson("/api/v1/pos/outlets/{$outlet->id}")->assertNotFound();
        $this->flushAuth();
        $this->actingAsVerifiedAdmin($next)->getJson("/api/v1/pos/outlets/{$outlet->id}")->assertOk();

        // Le motif peut parler de l'ancien Admin : réservé au Super Admin.
        $this->assertFalse(PosAuditEntry::where('action', 'pos.outlet_admin_changed')->firstOrFail()->visible_to_outlet_admin);
    }

    public function test_list_filters_by_status_and_search(): void
    {
        $this->outlet('PDV-0001', 'Delmas 33');
        $this->outlet('PDV-0002', 'Pétion-Ville');
        $this->readyOutlet()->update(['status' => 'active']);

        $this->send('GET', 'outlets')->assertOk()->assertJsonCount(3, 'data');
        $this->send('GET', 'outlets?status=active')->assertJsonCount(1, 'data');
        $this->send('GET', 'outlets?q=delmas')->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'PDV-0001');
        $this->send('GET', 'outlets?q=%25')->assertJsonCount(0, 'data'); // « % » cherché tel quel
    }

    public function test_an_outlet_admin_calling_super_admin_routes_is_refused_and_audited(): void
    {
        $admin = $this->account(AccountType::PosAdmin);

        $this->actingAsVerifiedAdmin($admin)
            ->postJson('/api/v1/admin/pos/outlets', ['name' => 'Mon PDV'], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'pos_account_scope');

        $this->assertSame(0, PosOutlet::count());
        $log = AuditLog::where('action', AuditAction::PosAccessDenied)->sole();
        $this->assertSame($admin->id, $log->actor_id);
        $this->assertSame('api/v1/admin/pos/outlets', $log->metadata['path']);
    }

    /** @param array<string, mixed> $data */
    private function send(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->actingAsVerifiedAdmin($this->superAdmin)
            ->json($method, "/api/v1/admin/pos/{$uri}", $data, ['Idempotency-Key' => (string) Str::uuid()]);
    }

    private function flushAuth(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    private function outlet(string $code = 'PDV-0001', string $name = 'PDV test'): PosOutlet
    {
        return PosOutlet::create(['code' => $code, 'name' => $name, 'created_by' => $this->superAdmin->id]);
    }

    private function readyOutlet(): PosOutlet
    {
        $outlet = $this->outlet('PDV-0100', 'PDV prêt');
        $outlet->update(['admin_user_id' => $this->account(AccountType::PosAdmin)->id]);
        $cashier = $this->cashierIn($outlet);
        $register = PosRegister::create(['outlet_id' => $outlet->id, 'code' => 'C1', 'name' => 'Caisse 1', 'status' => 'active']);
        PosRegisterAssignment::create(['register_id' => $register->id, 'user_id' => $cashier->id, 'assigned_by' => $this->superAdmin->id]);

        return $outlet;
    }

    private function cashierIn(PosOutlet $outlet): User
    {
        $cashier = $this->account(AccountType::Cashier);
        PosStaff::create(['user_id' => $cashier->id, 'outlet_id' => $outlet->id, 'created_by' => $this->superAdmin->id]);

        return $cashier;
    }

    private function account(AccountType $type): User
    {
        return User::factory()->create(['account_type' => $type]);
    }
}
