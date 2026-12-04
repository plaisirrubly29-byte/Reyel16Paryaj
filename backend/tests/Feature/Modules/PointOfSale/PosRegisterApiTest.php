<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\PointOfSale\Models\PosAssignmentPermission;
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
 * Caisses, attributions et permissions d'opération (V2-H06, spec § 4, § 5, § 5.3 « profil d'impression », choix K1 à
 * K6) : gérées par l'Admin du PDV seul, dans son PDV seul ; l'Admin PDV n'a de caisse que par le Super Admin.
 */
class PosRegisterApiTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $admin;

    private User $cashier;

    private User $otherCashier;

    private PosOutlet $outlet;

    private PosOutlet $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true]);

        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->admin = $this->account(AccountType::PosAdmin);
        $this->cashier = $this->account(AccountType::Cashier);
        $this->otherCashier = $this->account(AccountType::Cashier);

        $this->outlet = PosOutlet::create(['code' => 'PDV-0001', 'name' => 'Delmas', 'admin_user_id' => $this->admin->id, 'created_by' => $this->superAdmin->id]);
        $this->other = PosOutlet::create(['code' => 'PDV-0002', 'name' => 'Pétion-Ville', 'admin_user_id' => $this->account(AccountType::PosAdmin)->id, 'created_by' => $this->superAdmin->id]);
        PosStaff::create(['user_id' => $this->cashier->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        PosStaff::create(['user_id' => $this->otherCashier->id, 'outlet_id' => $this->other->id, 'created_by' => $this->superAdmin->id]);
    }

    // ---------------------------------------------------------------- Caisses

    public function test_the_outlet_admin_creates_inactive_registers_with_server_codes(): void
    {
        $this->pos($this->admin, 'POST', 'registers', ['name' => 'Caisse entrée', 'code' => 'X9', 'status' => 'active'])
            ->assertCreated()
            ->assertJsonPath('data.code', 'C1')
            ->assertJsonPath('data.status', 'inactive')
            ->assertJsonPath('data.print_profile', 'desktop_80');

        $this->pos($this->admin, 'POST', 'registers', ['name' => 'Caisse H10', 'print_profile' => 'h10_58'])
            ->assertCreated()
            ->assertJsonPath('data.code', 'C2')
            ->assertJsonPath('data.print_profile', 'h10_58');

        // Les codes se suivent par PDV.
        $this->pos($this->other->admin, 'POST', 'registers', ['name' => 'Caisse 1'], $this->other)->assertCreated()->assertJsonPath('data.code', 'C1');

        $this->pos($this->admin, 'POST', 'registers', ['print_profile' => 'laser'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'print_profile'], 'error.details');

        $log = AuditLog::where('action', AuditAction::PosRegisterCreated)->orderBy('id')->first();
        $this->assertSame('C1', $log->after['code']);
        $this->assertSame($this->admin->id, $log->actor_id);
        $entry = PosAuditEntry::where('action', 'pos.register_created')->orderBy('id')->first();
        $this->assertTrue($entry->visible_to_outlet_admin);
        $this->assertNotNull($entry->register_id);
    }

    public function test_name_and_print_profile_changes_are_audited(): void
    {
        $register = $this->register();

        $this->pos($this->admin, 'PATCH', "registers/{$register->id}", ['print_profile' => 'a4'])
            ->assertOk()
            ->assertJsonPath('data.print_profile', 'a4');
        $this->pos($this->admin, 'PATCH', "registers/{$register->id}", ['print_profile' => 'a4'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'no_change');

        $log = AuditLog::where('action', AuditAction::PosRegisterUpdated)->sole();
        $this->assertSame('desktop_80', $log->before['print_profile']);
        $this->assertSame('a4', $log->after['print_profile']);
    }

    public function test_a_register_is_activated_and_deactivated(): void
    {
        $register = $this->register();

        $this->pos($this->admin, 'POST', "registers/{$register->id}/status", ['status' => 'active'])->assertOk()->assertJsonPath('data.status', 'active');
        $this->pos($this->admin, 'POST', "registers/{$register->id}/status", ['status' => 'active'])->assertUnprocessable()->assertJsonPath('error.code', 'no_change');
        $this->pos($this->admin, 'POST', "registers/{$register->id}/status", ['status' => 'inactive'])->assertOk()->assertJsonPath('data.status', 'inactive');

        $this->assertSame(2, AuditLog::where('action', AuditAction::PosRegisterStatusChanged)->count());
    }

    public function test_a_cashier_cannot_manage_registers(): void
    {
        $register = $this->register();

        $this->pos($this->cashier, 'GET', 'registers')->assertForbidden()->assertJsonPath('error.code', 'forbidden');
        $this->pos($this->cashier, 'GET', 'staff')->assertForbidden();
        $this->pos($this->cashier, 'POST', 'registers', ['name' => 'Ma caisse'])->assertForbidden();
        $this->pos($this->cashier, 'PATCH', "registers/{$register->id}", ['print_profile' => 'a4'])->assertForbidden();
        $this->pos($this->cashier, 'POST', "registers/{$register->id}/status", ['status' => 'active'])->assertForbidden();
        $this->pos($this->cashier, 'PUT', "registers/{$register->id}/assignments/{$this->cashier->id}", ['operations' => ['bet']])->assertForbidden();

        $this->assertSame(1, PosRegister::count());
        $this->assertSame(0, PosRegisterAssignment::count());
    }

    public function test_a_register_of_another_outlet_is_not_found(): void
    {
        $theirs = PosRegister::create(['outlet_id' => $this->other->id, 'code' => 'C1', 'name' => 'Caisse 1']);

        $this->pos($this->admin, 'PATCH', "registers/{$theirs->id}", ['name' => 'Piratée'])->assertNotFound();
        $this->pos($this->admin, 'PUT', "registers/{$theirs->id}/assignments/{$this->cashier->id}", ['operations' => ['bet']])->assertNotFound();
        $this->assertSame('Caisse 1', $theirs->fresh()->name);
    }

    public function test_a_closed_outlet_no_longer_changes_but_a_suspended_one_is_still_prepared(): void
    {
        $register = $this->register();

        $this->outlet->update(['status' => 'suspended']);
        $this->pos($this->admin, 'POST', 'registers', ['name' => 'Caisse 2'])->assertCreated();

        $this->outlet->update(['status' => 'closed']);
        $this->pos($this->admin, 'POST', 'registers', ['name' => 'Caisse 3'])->assertStatus(409)->assertJsonPath('error.code', 'outlet_closed');
        $this->pos($this->admin, 'POST', "registers/{$register->id}/status", ['status' => 'active'])->assertStatus(409);
        $this->pos($this->admin, 'PUT', "registers/{$register->id}/assignments/{$this->cashier->id}", ['operations' => ['bet']])->assertStatus(409);
        // Consultation toujours possible.
        $this->pos($this->admin, 'GET', 'registers')->assertOk()->assertJsonCount(2, 'data');
    }

    // ---------------------------------------------------------------- Attributions et permissions

    public function test_the_outlet_admin_assigns_a_cashier_with_individual_operations(): void
    {
        $register = $this->register();

        $this->pos($this->admin, 'PUT', "registers/{$register->id}/assignments/{$this->cashier->id}", ['operations' => ['bet', 'deposit', 'view']])
            ->assertOk()
            ->assertJsonPath('data.assignments.0.user.id', (string) $this->cashier->id)
            ->assertJsonPath('data.assignments.0.operations', ['bet', 'deposit', 'view'])
            ->assertJsonMissingPath('data.assignments.0.user.phone');

        // Les opérations envoyées remplacent les précédentes : « consultation uniquement ».
        $this->pos($this->admin, 'PUT', "registers/{$register->id}/assignments/{$this->cashier->id}", ['operations' => ['view']])
            ->assertOk()
            ->assertJsonPath('data.assignments.0.operations', ['view']);
        $this->pos($this->admin, 'PUT', "registers/{$register->id}/assignments/{$this->cashier->id}", ['operations' => ['view']])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'no_change');

        $this->assertSame(1, PosRegisterAssignment::count());
        $this->assertSame(['view'], PosAssignmentPermission::pluck('operation')->map->value->all());

        $logs = AuditLog::where('action', AuditAction::PosAssignmentChanged)->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertNull($logs[0]->before); // première attribution : rien avant
        $this->assertSame(['bet', 'deposit', 'view'], $logs[1]->before['operations']);
        $this->assertSame(['view'], $logs[1]->after['operations']);
        $this->assertSame($this->cashier->id, $logs[1]->after['user_id']);
        $this->assertTrue(PosAuditEntry::where('action', 'pos.assignment_changed')->firstOrFail()->visible_to_outlet_admin);
    }

    public function test_operations_are_validated(): void
    {
        $register = $this->register();
        $uri = "registers/{$register->id}/assignments/{$this->cashier->id}";

        $this->pos($this->admin, 'PUT', $uri, [])->assertUnprocessable()->assertJsonValidationErrors('operations', 'error.details');
        $this->pos($this->admin, 'PUT', $uri, ['operations' => []])->assertUnprocessable()->assertJsonValidationErrors('operations', 'error.details');
        $this->pos($this->admin, 'PUT', $uri, ['operations' => ['bet', 'jackpot']])->assertUnprocessable()->assertJsonValidationErrors('operations.1', 'error.details');
        $this->pos($this->admin, 'PUT', $uri, ['operations' => ['bet', 'bet']])->assertUnprocessable()->assertJsonValidationErrors('operations.0', 'error.details');

        $this->assertSame(0, PosRegisterAssignment::count());
    }

    public function test_only_an_active_cashier_of_this_outlet_can_be_assigned(): void
    {
        $register = $this->register();

        // Caissier d'un autre PDV, compte joueur, compte inexistant : même réponse.
        $this->pos($this->admin, 'PUT', "registers/{$register->id}/assignments/{$this->otherCashier->id}", ['operations' => ['bet']])->assertNotFound();
        $this->pos($this->admin, 'PUT', "registers/{$register->id}/assignments/".User::factory()->create()->id, ['operations' => ['bet']])->assertNotFound();
        $this->pos($this->admin, 'PUT', "registers/{$register->id}/assignments/999999", ['operations' => ['bet']])->assertNotFound();

        PosStaff::where('user_id', $this->cashier->id)->update(['status' => 'disabled']);
        $this->pos($this->admin, 'PUT', "registers/{$register->id}/assignments/{$this->cashier->id}", ['operations' => ['bet']])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'cashier_disabled');

        $this->assertSame(0, PosRegisterAssignment::count());
    }

    public function test_the_outlet_admin_cannot_give_himself_a_register_and_the_attempt_is_audited(): void
    {
        $register = $this->register();

        $this->pos($this->admin, 'PUT', "registers/{$register->id}/assignments/{$this->admin->id}", ['operations' => ['payout']])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'forbidden');
        $this->pos($this->admin, 'DELETE', "registers/{$register->id}/assignments/{$this->admin->id}")->assertForbidden();

        $this->assertSame(0, PosRegisterAssignment::count());
        $denied = AuditLog::where('action', AuditAction::PosAccessDenied)->orderBy('id')->get();
        $this->assertCount(2, $denied);
        $this->assertSame('self_assignment', $denied[0]->metadata['reason']);
        $this->assertSame('refused', $denied[0]->metadata['pos']['result']);
        $this->assertSame($this->admin->id, $denied[0]->actor_id);
    }

    public function test_removing_an_assignment_removes_its_permissions(): void
    {
        $register = $this->register();
        $uri = "registers/{$register->id}/assignments/{$this->cashier->id}";
        $this->pos($this->admin, 'PUT', $uri, ['operations' => ['bet', 'payout']])->assertOk();

        $this->pos($this->admin, 'DELETE', $uri)->assertOk()->assertJsonCount(0, 'data.assignments');
        $this->pos($this->admin, 'DELETE', $uri)->assertNotFound();

        $this->assertSame(0, PosRegisterAssignment::count());
        $this->assertSame(0, PosAssignmentPermission::count());
        $log = AuditLog::where('action', AuditAction::PosAssignmentRemoved)->sole();
        $this->assertSame(['bet', 'payout'], $log->before['operations']);
    }

    public function test_a_cashier_sees_his_registers_and_operations_only(): void
    {
        $mine = $this->register('C1');
        $notMine = $this->register('C2');
        $this->pos($this->admin, 'PUT', "registers/{$mine->id}/assignments/{$this->cashier->id}", ['operations' => ['deposit', 'withdrawal']])->assertOk();

        $this->pos($this->cashier, 'GET', 'my-registers')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'C1')
            ->assertJsonPath('data.0.print_profile', 'desktop_80')
            ->assertJsonPath('data.0.operations', ['deposit', 'withdrawal']);

        $this->pos($this->admin, 'GET', 'staff')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $this->cashier->id)
            ->assertJsonPath('data.0.register_ids', [(string) $mine->id])
            ->assertJsonMissingPath('data.0.phone');
        $this->assertNotNull($notMine->id);
    }

    public function test_a_transfer_removes_the_registers_and_their_permissions(): void
    {
        $register = $this->register();
        $this->pos($this->admin, 'PUT', "registers/{$register->id}/assignments/{$this->cashier->id}", ['operations' => ['bet']])->assertOk();
        $this->flushAuth();

        $this->actingAsVerifiedAdmin($this->superAdmin)
            ->postJson("/api/v1/admin/pos/accounts/{$this->cashier->id}/transfer", ['outlet_id' => $this->other->id, 'reason' => 'Renfort à Pétion-Ville'], $this->key())
            ->assertOk();

        $this->assertSame(0, PosRegisterAssignment::count());
        $this->assertSame(0, PosAssignmentPermission::count());
    }

    // ---------------------------------------------------------------- Super Admin (K4)

    public function test_only_the_super_admin_gives_a_register_to_the_outlet_admin_with_a_reason(): void
    {
        $register = $this->register();
        $uri = "outlets/{$this->outlet->id}/registers/{$register->id}/assignments/{$this->admin->id}";

        $this->superAdmin('PUT', $uri, ['operations' => ['payout']])->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.details');
        // Un caissier passe par l'Admin PDV : la route du Super Admin ne vise que l'Admin de ce PDV.
        $this->superAdmin('PUT', "outlets/{$this->outlet->id}/registers/{$register->id}/assignments/{$this->cashier->id}", ['operations' => ['payout'], 'reason' => 'Renfort du samedi'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user', 'error.details');

        $this->superAdmin('PUT', $uri, ['operations' => ['payout', 'view'], 'reason' => 'Renfort du samedi'])
            ->assertOk()
            ->assertJsonPath('data.assignments.0.user.id', (string) $this->admin->id)
            ->assertJsonPath('data.assignments.0.operations', ['payout', 'view']);

        $log = AuditLog::where('action', AuditAction::PosAssignmentChanged)->sole();
        $this->assertSame('Renfort du samedi', $log->reason);
        $this->assertSame($this->superAdmin->id, $log->actor_id);

        // L'Admin PDV voit alors cette caisse dans « mes caisses » (il y opère comme caissier, § 1.1).
        $this->flushAuth();
        $this->pos($this->admin, 'GET', 'my-registers')->assertOk()->assertJsonPath('data.0.operations', ['payout', 'view']);
        $this->flushAuth();

        $this->superAdmin('DELETE', $uri, ['reason' => 'Fin du renfort'])->assertOk()->assertJsonCount(0, 'data.assignments');
        $this->assertSame('Fin du renfort', AuditLog::where('action', AuditAction::PosAssignmentRemoved)->sole()->reason);
    }

    public function test_the_super_admin_route_searches_the_register_inside_the_outlet(): void
    {
        $theirs = PosRegister::create(['outlet_id' => $this->other->id, 'code' => 'C1', 'name' => 'Caisse 1']);

        $this->superAdmin('PUT', "outlets/{$this->outlet->id}/registers/{$theirs->id}/assignments/{$this->admin->id}", ['operations' => ['bet'], 'reason' => 'Renfort du samedi'])
            ->assertNotFound();
        $this->superAdmin('GET', "outlets/{$this->outlet->id}/registers")->assertOk()->assertJsonCount(0, 'data');
    }

    // ---------------------------------------------------------------- Aides

    /** @param array<string, mixed> $data */
    private function pos(User $user, string $method, string $uri, array $data = [], ?PosOutlet $outlet = null): TestResponse
    {
        $this->flushAuth();
        $outlet ??= $this->outlet;

        return $this->actingAsVerifiedAdmin($user)->json($method, "/api/v1/pos/outlets/{$outlet->id}/{$uri}", $data, $this->key());
    }

    /** @param array<string, mixed> $data */
    private function superAdmin(string $method, string $uri, array $data = []): TestResponse
    {
        $this->flushAuth();

        return $this->actingAsVerifiedAdmin($this->superAdmin)->json($method, "/api/v1/admin/pos/{$uri}", $data, $this->key());
    }

    /** @return array<string, string> */
    private function key(): array
    {
        return ['Idempotency-Key' => (string) Str::uuid()];
    }

    private function flushAuth(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    private function register(string $code = 'C1'): PosRegister
    {
        return PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => $code, 'name' => "Caisse {$code}"]);
    }

    private function account(AccountType $type): User
    {
        return User::factory()->create(['account_type' => $type]);
    }
}
