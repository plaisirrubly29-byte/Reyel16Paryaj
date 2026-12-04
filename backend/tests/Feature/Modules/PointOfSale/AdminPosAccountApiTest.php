<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\IdentityAccess\Notifications\ResetPasswordNotification;
use App\Modules\PointOfSale\Enums\StaffStatus;
use App\Modules\PointOfSale\Models\PosAuditEntry;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosStaff;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * API du Super Admin pour les comptes des points de vente (V2-H05-2, spec § 1.1 et § 1.2, J1).
 */
class AdminPosAccountApiTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private PosOutlet $outlet;

    private PosOutlet $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true]);
        Notification::fake();

        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->outlet = PosOutlet::create(['code' => 'PDV-0001', 'name' => 'Delmas 33', 'created_by' => $this->superAdmin->id]);
        $this->other = PosOutlet::create(['code' => 'PDV-0002', 'name' => 'Pétion-Ville', 'created_by' => $this->superAdmin->id]);
    }

    // ---------------------------------------------------------------- Création (J1)

    public function test_a_cashier_is_created_in_his_outlet_and_receives_a_setup_link(): void
    {
        $this->send('POST', 'accounts', $this->cashierData(['phone' => '+509 3712-3456']))
            ->assertCreated()
            ->assertJsonPath('data.type', 'cashier')
            ->assertJsonPath('data.phone', '37123456')
            ->assertJsonPath('data.outlet.code', 'PDV-0001')
            ->assertJsonPath('data.staff_status', 'active')
            ->assertJsonPath('data.mfa_enabled', false)
            ->assertJsonPath('meta.setup_link_sent', true);

        $cashier = User::where('phone', '37123456')->sole();
        $this->assertSame(AccountType::Cashier, $cashier->account_type);
        $this->assertSame($this->outlet->id, PosStaff::where('user_id', $cashier->id)->sole()->outlet_id);
        Notification::assertSentTo($cashier, ResetPasswordNotification::class);

        // Création auditée, rattachée au PDV, réservée au Super Admin ; ni mot de passe ni jeton dans l'entrée.
        $log = AuditLog::where('action', AuditAction::PosAccountCreated)->sole();
        $this->assertSame(['type' => 'cashier', 'name' => 'Jean Caissier', 'outlet_id' => $this->outlet->id], $log->after);
        $this->assertFalse(PosAuditEntry::where('audit_log_id', $log->id)->sole()->visible_to_outlet_admin);
        $this->assertStringNotContainsString('password', json_encode($log->toArray()));
    }

    public function test_the_new_cashier_chooses_his_password_with_the_link_then_must_set_up_mfa(): void
    {
        $this->send('POST', 'accounts', $this->cashierData())->assertCreated();
        $cashier = User::where('email', 'jean@example.com')->sole();

        $token = null;
        Notification::assertSentTo($cashier, ResetPasswordNotification::class, function (ResetPasswordNotification $n) use (&$token) {
            $token = $n->token;

            return true;
        });

        $this->flushAuth();
        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'jean@example.com', 'token' => $token, 'password' => 'caisse-delmas-2026', 'password_confirmation' => 'caisse-delmas-2026',
        ])->assertOk();

        $this->withHeader('Origin', config('app.frontend_url'))
            ->postJson('/api/v1/auth/login', ['phone' => '37123456', 'password' => 'caisse-delmas-2026'])
            ->assertOk()
            ->assertJsonPath('data.mfa.required', true)
            ->assertJsonPath('data.mfa.enabled', false);
    }

    public function test_an_outlet_admin_is_created_without_outlet_and_gets_his_outlets_by_nomination(): void
    {
        $this->send('POST', 'accounts', $this->cashierData(['type' => 'pos_admin', 'outlet_id' => $this->outlet->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('outlet_id', 'error.details');

        $response = $this->send('POST', 'accounts', $this->cashierData(['type' => 'pos_admin', 'outlet_id' => null]))
            ->assertCreated()
            ->assertJsonPath('data.type', 'pos_admin')
            ->assertJsonPath('data.outlet', null)
            ->assertJsonPath('data.outlets', []);

        $id = $response->json('data.id');
        $this->send('PUT', "outlets/{$this->outlet->id}/admin", ['admin_user_id' => $id, 'reason' => 'Nomination initiale'])->assertOk();
        $this->send('GET', "accounts/{$id}")->assertOk()->assertJsonPath('data.outlets.0.code', 'PDV-0001');
    }

    public function test_creation_rules(): void
    {
        User::factory()->create(['phone' => '37123456', 'email' => 'pris@example.com']);

        $this->send('POST', 'accounts', $this->cashierData(['email' => null]))->assertJsonValidationErrors('email', 'error.details');
        $this->send('POST', 'accounts', $this->cashierData(['outlet_id' => null]))->assertJsonValidationErrors('outlet_id', 'error.details');
        $this->send('POST', 'accounts', $this->cashierData(['type' => 'player']))->assertJsonValidationErrors('type', 'error.details');
        $this->send('POST', 'accounts', $this->cashierData(['phone' => '3712345']))->assertJsonValidationErrors('phone', 'error.details');
        $this->send('POST', 'accounts', $this->cashierData())->assertJsonValidationErrors('phone', 'error.details');
        $this->send('POST', 'accounts', $this->cashierData(['phone' => '37000000', 'email' => 'PRIS@example.com']))->assertJsonValidationErrors('email', 'error.details');

        $this->outlet->update(['status' => 'closed']);
        $this->send('POST', 'accounts', $this->cashierData(['phone' => '37000000']))->assertStatus(409)->assertJsonPath('error.code', 'outlet_closed');

        $this->assertSame(0, PosStaff::count());
        Notification::assertNothingSent();
    }

    // ---------------------------------------------------------------- Consultation

    public function test_list_filters_and_masks_contact_data_without_personal_data_permission(): void
    {
        $cashier = $this->cashier($this->outlet);
        $this->cashier($this->other);
        User::factory()->create(); // un joueur n'apparaît jamais

        $this->send('GET', 'accounts')->assertOk()->assertJsonCount(2, 'data');
        // Super Admin (users.view_personal_data) : coordonnées complètes.
        $this->send('GET', "accounts?outlet_id={$this->outlet->id}")
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $cashier->id)
            ->assertJsonPath('data.0.phone', $cashier->phone);
        $this->send('GET', 'accounts?type=pos_admin')->assertJsonCount(0, 'data');

        // Risk & Fraud : pos.view sans users.view_personal_data.
        $risk = User::factory()->withRole(RoleSlug::RiskFraud)->create();
        $this->flushAuth();
        $this->actingAsVerifiedAdmin($risk)->getJson("/api/v1/admin/pos/accounts/{$cashier->id}")
            ->assertOk()
            ->assertJsonPath('data.phone', '•••• '.substr($cashier->phone, -4));
    }

    public function test_a_player_is_not_a_pos_account(): void
    {
        $player = User::factory()->create();

        $this->send('GET', "accounts/{$player->id}")->assertNotFound();
        $this->send('POST', "accounts/{$player->id}/status", ['status' => 'disabled', 'reason' => 'Test du statut'])->assertNotFound();
    }

    // ---------------------------------------------------------------- Transfert et statut

    public function test_a_transferred_cashier_loses_his_former_outlet_and_registers(): void
    {
        $cashier = $this->cashier($this->outlet);
        $register = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C1', 'name' => 'Caisse 1']);
        PosRegisterAssignment::create(['register_id' => $register->id, 'user_id' => $cashier->id, 'assigned_by' => $this->superAdmin->id]);

        $this->send('POST', "accounts/{$cashier->id}/transfer", ['outlet_id' => $this->other->id])->assertJsonValidationErrors('reason', 'error.details');
        $this->send('POST', "accounts/{$cashier->id}/transfer", ['outlet_id' => $this->other->id, 'reason' => 'Renfort à Pétion-Ville'])
            ->assertOk()
            ->assertJsonPath('data.outlet.code', 'PDV-0002');
        $this->send('POST', "accounts/{$cashier->id}/transfer", ['outlet_id' => $this->other->id, 'reason' => 'Renfort à Pétion-Ville'])
            ->assertJsonPath('error.code', 'no_change');

        $this->assertSame(0, PosRegisterAssignment::count());
        $log = AuditLog::where('action', AuditAction::PosCashierTransferred)->sole();
        $this->assertSame(['outlet_id' => $this->outlet->id, 'register_ids' => [$register->id]], $log->before);
        $this->assertSame('Renfort à Pétion-Ville', $log->reason);

        // Accès : l'ancien PDV disparaît, le nouveau apparaît, à la requête suivante.
        $this->flushAuth();
        $this->actingAsVerifiedAdmin($cashier)->getJson("/api/v1/pos/outlets/{$this->outlet->id}")->assertNotFound();
        $this->getJson("/api/v1/pos/outlets/{$this->other->id}")->assertOk();
    }

    public function test_only_a_cashier_is_transferred_and_never_to_a_closed_outlet(): void
    {
        $admin = User::factory()->create(['account_type' => AccountType::PosAdmin]);
        $this->send('POST', "accounts/{$admin->id}/transfer", ['outlet_id' => $this->other->id, 'reason' => 'Test du transfert'])
            ->assertJsonPath('error.code', 'not_a_cashier');

        $cashier = $this->cashier($this->outlet);
        $this->other->update(['status' => 'closed']);
        $this->send('POST', "accounts/{$cashier->id}/transfer", ['outlet_id' => $this->other->id, 'reason' => 'Test du transfert'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'outlet_closed');
    }

    public function test_a_disabled_cashier_loses_access_until_reactivated(): void
    {
        $cashier = $this->cashier($this->outlet);

        $this->send('POST', "accounts/{$cashier->id}/status", ['status' => 'disabled', 'reason' => 'Absence prolongée'])
            ->assertOk()
            ->assertJsonPath('data.staff_status', 'disabled');
        $this->send('POST', "accounts/{$cashier->id}/status", ['status' => 'disabled', 'reason' => 'Absence prolongée'])
            ->assertJsonPath('error.code', 'no_change');

        $this->flushAuth();
        $this->actingAsVerifiedAdmin($cashier)->getJson('/api/v1/pos/outlets')->assertJsonCount(0, 'data');

        $this->flushAuth();
        $this->send('POST', "accounts/{$cashier->id}/status", ['status' => 'active', 'reason' => 'Retour du caissier'])->assertOk();
        $this->assertSame(2, AuditLog::where('action', AuditAction::PosStaffStatusChanged)->count());
        $this->assertSame(StaffStatus::Active, PosStaff::where('user_id', $cashier->id)->sole()->status);
    }

    public function test_an_outlet_admin_cannot_create_a_cashier_and_the_attempt_is_audited(): void
    {
        $admin = User::factory()->create(['account_type' => AccountType::PosAdmin]);

        $this->actingAsVerifiedAdmin($admin)
            ->postJson('/api/v1/admin/pos/accounts', $this->cashierData(), ['Idempotency-Key' => (string) Str::uuid()])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'pos_account_scope');

        $this->assertSame(0, User::where('account_type', 'cashier')->count());
        $this->assertSame('api/v1/admin/pos/accounts', AuditLog::where('action', AuditAction::PosAccessDenied)->sole()->metadata['path']);
    }

    /** @param array<string, mixed> $override */
    private function cashierData(array $override = []): array
    {
        return array_merge([
            'type' => 'cashier', 'name' => 'Jean Caissier', 'phone' => '37123456', 'email' => 'jean@example.com', 'outlet_id' => $this->outlet->id,
        ], $override);
    }

    private function cashier(PosOutlet $outlet): User
    {
        $cashier = User::factory()->create(['account_type' => AccountType::Cashier]);
        PosStaff::create(['user_id' => $cashier->id, 'outlet_id' => $outlet->id, 'created_by' => $this->superAdmin->id]);

        return $cashier;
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
}
