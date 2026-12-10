<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\IdentityAccess\Http\Middleware\EnforceSessionLifetime;
use App\Modules\PointOfSale\Http\Middleware\EnsurePosActivity;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Modules\PointOfSale\Services\PosSettings;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Déconnexion d'un compte de point de vente après inactivité (spec § 14.3, POS et ordinateurs partagés) :
 * EnsurePosActivity, paramètre idle_logout_minutes (15 min par défaut).
 */
class PosIdleLogoutTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $admin;

    private User $cashier;

    private PosOutlet $outlet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true]);
        // Heure figée dès le départ : les délais se comptent à la seconde près, même sur une base lente (PostgreSQL).
        $this->freezeSecond();

        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->admin = User::factory()->create(['account_type' => AccountType::PosAdmin]);
        $this->cashier = User::factory()->create(['account_type' => AccountType::Cashier]);

        $this->outlet = PosOutlet::create(['code' => 'PDV-0001', 'name' => 'Delmas', 'status' => 'active', 'admin_user_id' => $this->admin->id, 'created_by' => $this->superAdmin->id]);
        $register = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C1', 'name' => 'Caisse 1', 'status' => 'active']);
        PosStaff::create(['user_id' => $this->cashier->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        PosRegisterAssignment::create(['register_id' => $register->id, 'user_id' => $this->cashier->id, 'assigned_by' => $this->admin->id]);
    }

    public function test_the_default_delay_is_15_minutes_and_is_given_to_the_screen(): void
    {
        $this->assertSame(15, app(PosSettings::class)->value('idle_logout_minutes'));

        $this->actingAsVerifiedAdmin($this->cashier)->getJson('/api/v1/pos/outlets')
            ->assertOk()
            ->assertJsonPath('meta.idle_logout_minutes', 15);
    }

    public function test_each_action_of_the_cashier_pushes_the_deadline_back(): void
    {
        $this->actingAsVerifiedAdmin($this->cashier);
        $this->myRegisters()->assertOk();

        $this->travel(14)->minutes();
        $this->myRegisters()->assertOk();

        // 28 minutes depuis la connexion, mais 14 depuis la dernière action.
        $this->travel(14)->minutes();
        $this->myRegisters()->assertOk();
        $this->assertSame(0, AuditLog::where('action', AuditAction::PosIdleLogout)->count());
    }

    public function test_an_idle_cashier_is_logged_out_and_the_next_person_cannot_use_the_session(): void
    {
        $this->actingAsVerifiedAdmin($this->cashier);
        $this->myRegisters()->assertOk();

        $this->travel(16)->minutes();
        $this->myRegisters()
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'session_idle')
            ->assertJsonPath('error.message', 'Session fermée après 15 minutes sans activité. Reconnectez-vous.');

        $log = AuditLog::where('action', AuditAction::PosIdleLogout)->sole();
        $this->assertSame($this->cashier->id, $log->actor_id);
        $this->assertSame(16, $log->metadata['idle_minutes']);
        $this->assertSame(15, $log->metadata['limit_minutes']);

        // La session est fermée : la requête suivante n'a plus de compte.
        $this->assertGuest('web');
        $this->myRegisters()->assertUnauthorized();
        $this->assertSame(1, AuditLog::where('action', AuditAction::PosIdleLogout)->count());
    }

    public function test_automatic_refreshes_of_the_screen_do_not_keep_the_session_alive(): void
    {
        $this->actingAsVerifiedAdmin($this->cashier);
        $this->myRegisters()->assertOk();

        // Écran laissé ouvert : rafraîchissement toutes les minutes, sans action du caissier.
        for ($minute = 1; $minute <= 15; $minute++) {
            $this->travel(1)->minutes();
            $this->myRegisters(poll: true)->assertOk();
        }

        $this->travel(1)->minutes();
        $this->myRegisters(poll: true)->assertUnauthorized()->assertJsonPath('error.code', 'session_idle');
    }

    public function test_after_30_minutes_the_account_is_logged_out_rather_than_asked_for_its_mfa_code(): void
    {
        $this->actingAsVerifiedAdmin($this->cashier);
        $this->myRegisters()->assertOk();

        $this->travel(31)->minutes();
        $this->myRegisters()->assertUnauthorized()->assertJsonPath('error.code', 'session_idle');
    }

    public function test_the_session_endpoint_of_the_screen_is_covered_too(): void
    {
        $this->actingAsVerifiedAdmin($this->cashier);
        $this->myRegisters()->assertOk();

        $this->travel(16)->minutes();
        $this->getJson('/api/v1/me')->assertUnauthorized()->assertJsonPath('error.code', 'session_idle');
    }

    public function test_the_super_admin_setting_is_applied(): void
    {
        app(PosSettings::class)->update($this->superAdmin, ['idle_logout_minutes' => 5], 'Guichets très fréquentés', 0);

        $this->actingAsVerifiedAdmin($this->cashier);
        $this->myRegisters()->assertOk();

        $this->travel(6)->minutes();
        $this->myRegisters()->assertUnauthorized()
            ->assertJsonPath('error.message', 'Session fermée après 5 minutes sans activité. Reconnectez-vous.');
    }

    public function test_the_setting_stays_between_5_and_60_minutes(): void
    {
        foreach ([4, 61] as $minutes) {
            $this->actingAsVerifiedAdmin($this->superAdmin)
                ->putJson('/api/v1/admin/pos/settings', ['values' => ['idle_logout_minutes' => $minutes], 'base_version' => 0, 'reason' => 'Essai hors bornes'], ['Idempotency-Key' => (string) Str::uuid()])
                ->assertUnprocessable();
        }
        $this->assertSame(15, app(PosSettings::class)->value('idle_logout_minutes'));
    }

    public function test_a_timestamp_left_by_a_previous_login_never_counts(): void
    {
        $this->actingAsVerifiedAdmin($this->cashier)->withSession([
            EnforceSessionLifetime::STARTED_AT => now()->getTimestamp(),
            EnsurePosActivity::SESSION_KEY => ['login' => now()->subHours(3)->getTimestamp(), 'at' => now()->subHours(3)->getTimestamp()],
        ]);

        $this->myRegisters()->assertOk();
    }

    public function test_the_outlet_admin_is_logged_out_too(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $this->getJson("/api/v1/pos/outlets/{$this->outlet->id}/registers")->assertOk();

        $this->travel(16)->minutes();
        $this->getJson("/api/v1/pos/outlets/{$this->outlet->id}/registers")->assertUnauthorized()->assertJsonPath('error.code', 'session_idle');
    }

    public function test_other_accounts_are_not_affected(): void
    {
        $this->actingAsVerifiedAdmin($this->superAdmin)->getJson('/api/v1/admin/pos/settings')->assertOk();
        $this->travel(20)->minutes();
        $this->getJson('/api/v1/admin/pos/settings')->assertOk();
        $this->assertSame(0, AuditLog::where('action', AuditAction::PosIdleLogout)->count());
    }

    private function myRegisters(bool $poll = false): TestResponse
    {
        return $this->getJson("/api/v1/pos/outlets/{$this->outlet->id}/my-registers".($poll ? '?poll=1' : ''));
    }
}
