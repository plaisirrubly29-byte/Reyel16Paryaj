<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\IdentityAccess\Http\Middleware\EnforceSessionLifetime;
use App\Modules\IdentityAccess\Services\Totp;
use App\Modules\PointOfSale\Http\Middleware\EnsurePosEnabled;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Comptes des points de vente (V2-H03, D-22 PV-5 et PV-6, choix A2, G6) : ni joueurs ni admins, limités à l'espace
 * /pos, MFA obligatoire, session courte ; compte technique sans connexion ; MFA réinitialisable par le Super Admin.
 */
class PosAccountsTest extends TestCase
{
    use RefreshDatabase;

    private const PROBE = '/api/v1/pos/_accounts-probe';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true]);

        // Même pile que le groupe /pos du module (routes.php), qui n'a pas encore de route.
        Route::middleware(['api', EnsurePosEnabled::class, 'auth:sanctum', 'active', 'mfa'])
            ->get(self::PROBE, fn () => response()->json(['ok' => true]));
    }

    public function test_accounts_are_players_by_default(): void
    {
        $user = User::factory()->create()->fresh();

        $this->assertSame(AccountType::Player, $user->account_type);
        $this->assertFalse($user->isPosAccount());
        $this->assertFalse($user->requiresMfa());
    }

    public function test_the_database_refuses_an_unknown_account_type(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Contrainte CHECK propre à PostgreSQL.');
        }

        $user = User::factory()->create();

        $this->expectException(QueryException::class);
        DB::table('users')->where('id', $user->id)->update(['account_type' => 'admin']);
    }

    /** @return array<string, array{AccountType}> */
    public static function posStaff(): array
    {
        return ['Admin PDV' => [AccountType::PosAdmin], 'caissier' => [AccountType::Cashier]];
    }

    /** @return array<string, array{string, string}> */
    public static function forbiddenRoutes(): array
    {
        return [
            'dépôt' => ['POST', '/api/v1/payments/deposits'],
            'retrait' => ['POST', '/api/v1/payments/withdrawals'],
            'pari' => ['POST', '/api/v1/bets'],
            'loterie' => ['POST', '/api/v1/lottery/tickets'],
            'réclamation' => ['POST', '/api/v1/complaints'],
            'portefeuille' => ['GET', '/api/v1/wallet'],
            'KYC' => ['GET', '/api/v1/me/kyc'],
            'administration' => ['GET', '/api/v1/admin/tickets'],
        ];
    }

    #[DataProvider('forbiddenRoutes')]
    public function test_a_cashier_never_reaches_player_or_admin_routes(string $method, string $uri): void
    {
        $this->actingAsVerifiedAdmin($this->staff(AccountType::Cashier))
            ->json($method, $uri, [], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'pos_account_scope');
    }

    #[DataProvider('posStaff')]
    public function test_pos_staff_reach_their_space_and_their_profile(AccountType $type): void
    {
        $user = $this->staff($type);

        $this->actingAsVerifiedAdmin($user)->getJson(self::PROBE)->assertOk()->assertJsonPath('ok', true);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.mfa.required', true)->assertJsonPath('data.is_admin', false);
        $this->getJson('/api/v1/me/sessions')->assertOk();
        $this->getJson('/api/v1/admin/tickets')->assertForbidden()->assertJsonPath('error.code', 'pos_account_scope');
    }

    public function test_the_pos_space_requires_mfa(): void
    {
        $cashier = $this->staff(AccountType::Cashier, withMfa: false);

        // Message propre aux points de vente : le caissier n'a pas d'accès à l'administration.
        $this->actingAs($cashier)->withHeader('Origin', config('app.frontend_url'))
            ->getJson(self::PROBE)->assertForbidden()->assertJsonPath('error.code', 'mfa_setup_required')
            ->assertJsonPath('error.message', 'Activez la double authentification pour accéder à l\'espace des points de vente.');

        $cashier->forceFill(['mfa_secret' => Totp::generateSecret(), 'mfa_confirmed_at' => now()])->save();

        $this->getJson(self::PROBE)->assertForbidden()->assertJsonPath('error.code', 'mfa_required');
    }

    /** Le réglage du MFA des admins ne touche pas les comptes des points de vente : MFA toujours exigé (spec § 14.3). */
    #[DataProvider('posStaff')]
    public function test_pos_staff_need_mfa_even_when_the_admin_mfa_is_not_required(AccountType $type): void
    {
        config(['identity.mfa.admin_required' => false]);
        $user = $this->staff($type, withMfa: false);

        $this->assertTrue($user->requiresMfa());
        $this->actingAs($user)->withHeader('Origin', config('app.frontend_url'))
            ->getJson(self::PROBE)->assertForbidden()->assertJsonPath('error.code', 'mfa_setup_required');
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.mfa.required', true);
    }

    public function test_a_cashier_logs_in_on_the_player_site_and_is_asked_for_mfa(): void
    {
        $cashier = $this->staff(AccountType::Cashier);

        $this->withHeader('Origin', config('app.frontend_url'))
            ->postJson('/api/v1/auth/login', ['phone' => $cashier->phone, 'password' => 'motdepasse123'])
            ->assertOk()
            ->assertJsonPath('data.mfa.required', true)
            ->assertJsonPath('data.mfa.verified', false);

        $this->getJson(self::PROBE)->assertForbidden()->assertJsonPath('error.code', 'mfa_required');
    }

    public function test_the_technical_account_never_logs_in(): void
    {
        $house = User::factory()->create(['password' => 'motdepasse123', 'account_type' => AccountType::PosHouse]);

        $this->withHeader('Origin', config('app.frontend_url'))
            ->postJson('/api/v1/auth/login', ['phone' => $house->phone, 'password' => 'motdepasse123'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'invalid_credentials');

        $log = AuditLog::where('action', AuditAction::LoginFailed)->sole();
        $this->assertSame('technical_account', $log->metadata['reason']);
    }

    /** @return array<string, array{AccountStatus}> */
    public static function blockedStatuses(): array
    {
        return ['suspendu' => [AccountStatus::Suspended], 'exclu' => [AccountStatus::Excluded], 'fermé' => [AccountStatus::Closed]];
    }

    /** Un statut bloqué ne doit pas trahir l'existence du compte technique : même réponse qu'un mauvais identifiant. */
    #[DataProvider('blockedStatuses')]
    public function test_a_blocked_technical_account_still_answers_invalid_credentials(AccountStatus $status): void
    {
        $house = User::factory()->create(['password' => 'motdepasse123', 'account_type' => AccountType::PosHouse, 'status' => $status]);

        $this->withHeader('Origin', config('app.frontend_url'))
            ->postJson('/api/v1/auth/login', ['phone' => $house->phone, 'password' => 'motdepasse123'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'invalid_credentials');

        $this->assertSame('technical_account', AuditLog::where('action', AuditAction::LoginFailed)->sole()->metadata['reason']);
    }

    /** Agent : MFA obligatoire (D-13 AG-3) seulement avec V2-G01, quand ses routes l'imposeront. */
    public function test_an_agent_is_not_announced_as_requiring_mfa_before_its_routes_exist(): void
    {
        $agent = User::factory()->create(['account_type' => AccountType::Agent])->fresh();

        $this->assertFalse($agent->requiresMfa());
        $this->assertFalse($agent->isPosAccount());
    }

    public function test_an_admin_keeps_the_administration_message_when_mfa_is_missing(): void
    {
        // MFA des admins exigé (IDENTITY_ADMIN_MFA_REQUIRED, comme en Production) : sinon il n'y a rien à refuser.
        config(['identity.mfa.admin_required' => true]);
        $admin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();

        $this->actingAs($admin)->withHeader('Origin', config('app.frontend_url'))
            ->getJson('/api/v1/admin/audit-logs')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'mfa_setup_required')
            ->assertJsonPath('error.message', 'Activez la double authentification pour accéder à l\'administration.');
    }

    /** @return array<string, array{AccountType, int, bool}> */
    public static function sessionAges(): array
    {
        // Ancienneté de la session par rapport à la durée admin (8 h) ; joueur : 12 h, toujours connecté à 8 h + 1 min.
        return [
            'caissier, 8 h - 1 min' => [AccountType::Cashier, -1, true],
            'caissier, 8 h + 1 min' => [AccountType::Cashier, 1, false],
            'Admin PDV, 8 h + 1 min' => [AccountType::PosAdmin, 1, false],
            'joueur, 8 h + 1 min' => [AccountType::Player, 1, true],
        ];
    }

    #[DataProvider('sessionAges')]
    public function test_a_cashier_session_is_as_short_as_an_admin_session(AccountType $type, int $offset, bool $connected): void
    {
        $startedAt = now()->subMinutes((int) config('identity.session.admin_max_minutes') + $offset)->getTimestamp();

        $response = $this->actingAs($this->staff($type, withMfa: false))->withHeader('Origin', config('app.frontend_url'))
            ->withSession([EnforceSessionLifetime::STARTED_AT => $startedAt])
            ->getJson('/api/v1/me');

        $connected ? $response->assertOk() : $response->assertUnauthorized();
    }

    /** Désactiver le MFA des admins ne leur donne pas la session de 12 h d'un joueur (User::hasStaffSession). */
    public function test_an_admin_keeps_the_short_session_when_the_admin_mfa_is_not_required(): void
    {
        config(['identity.mfa.admin_required' => false]);
        $admin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->assertFalse($admin->requiresMfa());
        $startedAt = now()->subMinutes((int) config('identity.session.admin_max_minutes') + 1)->getTimestamp();

        $this->actingAs($admin)->withHeader('Origin', config('app.frontend_url'))
            ->withSession([EnforceSessionLifetime::STARTED_AT => $startedAt])
            ->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_players_are_not_affected(): void
    {
        $this->actingAs(User::factory()->create())->withHeader('Origin', config('app.frontend_url'))
            ->getJson('/api/v1/wallet')->assertOk();
    }

    public function test_super_admin_resets_a_cashiers_mfa_after_a_lost_phone(): void
    {
        $super = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $cashier = $this->staff(AccountType::Cashier);

        $this->actingAsVerifiedAdmin($super)
            ->deleteJson("/api/v1/admin/users/{$cashier->id}/mfa", ['reason' => 'Téléphone perdu, identité vérifiée au PDV'], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertNoContent();

        $cashier->refresh();
        $this->assertNull($cashier->mfa_confirmed_at);
        $this->assertNull($cashier->mfa_secret);
        $log = AuditLog::where('action', AuditAction::MfaReset)->sole();
        $this->assertSame($super->id, $log->actor_id);
        $this->assertSame('Téléphone perdu, identité vérifiée au PDV', $log->reason);

        // Le caissier doit configurer son nouveau téléphone avant de revenir dans l'espace /pos.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->actingAs($cashier)->getJson(self::PROBE)->assertForbidden()->assertJsonPath('error.code', 'mfa_setup_required');
    }

    private function staff(AccountType $type, bool $withMfa = true): User
    {
        $user = User::factory()->create(['password' => 'motdepasse123', 'account_type' => $type]);

        if ($withMfa) {
            $user->forceFill(['mfa_secret' => Totp::generateSecret(), 'mfa_confirmed_at' => now()])->save();
        }

        return $user;
    }
}
