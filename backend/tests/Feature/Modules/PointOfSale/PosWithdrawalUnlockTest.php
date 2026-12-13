<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\IdentityAccess\Services\Totp;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Models\PosAssignmentPermission;
use App\Modules\PointOfSale\Models\PosAuditEntry;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Modules\PointOfSale\Services\PosAudit;
use App\Modules\PointOfSale\Services\PosCashSessionService;
use App\Modules\PointOfSale\Services\PosWithdrawalCodes;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Levée du blocage de la saisie des codes de retrait par l'Admin du PDV (spec § 2.5, décidé le 09/12) : code MFA
 * courant, motif obligatoire, 3 par caisse et par journée d'Haïti, jamais sur un blocage causé par ses propres saisies.
 */
class PosWithdrawalUnlockTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'cle-de-test-des-codes-de-retrait-0123456789abcdef';

    private const REASON = 'Client qui a mal recopié son code';

    private User $admin;

    private string $secret;

    private User $cashier;

    private User $otherAdmin;

    private PosOutlet $outlet;

    private PosOutlet $other;

    private PosRegister $register;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true, 'payments.withdrawals.enabled' => true, 'pos.withdrawal_codes.key' => self::KEY,
            'app.display_timezone' => 'America/Port-au-Prince']);
        // 10/12/2026 à 15:00 en Haïti.
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'America/Port-au-Prince'));

        $superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->secret = Totp::generateSecret();
        $this->admin = User::factory()->create(['account_type' => AccountType::PosAdmin, 'name' => 'Paul Admin',
            'mfa_secret' => $this->secret, 'mfa_confirmed_at' => now()]);
        $this->cashier = User::factory()->create(['account_type' => AccountType::Cashier, 'name' => 'Jean Caissier']);
        $this->otherAdmin = User::factory()->create(['account_type' => AccountType::PosAdmin]);

        $this->outlet = PosOutlet::create(['code' => 'PDV-0001', 'name' => 'Delmas', 'status' => 'active', 'admin_user_id' => $this->admin->id, 'created_by' => $superAdmin->id]);
        $this->other = PosOutlet::create(['code' => 'PDV-0002', 'name' => 'Pétion-Ville', 'status' => 'active', 'admin_user_id' => $this->otherAdmin->id, 'created_by' => $superAdmin->id]);
        $this->register = $this->registerFor($this->cashier, 'C1');
        PosStaff::create(['user_id' => $this->cashier->id, 'outlet_id' => $this->outlet->id, 'created_by' => $superAdmin->id]);
        app(PosCashSessionService::class)->open($this->cashier, $this->register, 10_000);
    }

    public function test_the_outlet_admin_lifts_a_running_lock_and_the_cashier_gets_a_full_series_again(): void
    {
        $this->lock();
        $this->lookup('0000000000')->assertStatus(429)->assertJsonPath('error.code', 'withdrawal_codes_locked');
        $this->assertStringContainsString('peut lever ce blocage', (string) $this->lookup('0000000000')->json('error.message'));

        $this->unlock()->assertOk()->assertJsonPath('data.register_id', (string) $this->register->id);

        $this->assertNull(app(PosWithdrawalCodes::class)->lockedUntil($this->register));
        $log = AuditLog::where('action', AuditAction::PosWithdrawalCodesUnlocked)->sole();
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertSame(self::REASON, $log->reason);

        // Une série complète : 4 codes faux sans blocage, le 5e bloque de nouveau.
        foreach (range(1, 4) as $i) {
            $this->lookup('1111111111')->assertStatus(422)->assertJsonPath('error.code', 'withdrawal_code_invalid');
        }
        $this->lookup('1111111111')->assertStatus(422);
        $this->lookup('1111111111')->assertStatus(429);
    }

    public function test_a_wrong_or_replayed_mfa_code_lifts_nothing(): void
    {
        $this->lock();

        $this->unlock(code: '000000')->assertStatus(422)->assertJsonPath('error.code', 'invalid_mfa_code');
        $this->assertNotNull(app(PosWithdrawalCodes::class)->lockedUntil($this->register));
        $this->assertSame(1, AuditLog::where('action', AuditAction::MfaFailed)->count());

        $code = $this->totp();
        $this->unlock(code: $code)->assertOk();
        $this->lock();
        // Même code, même période : refusé (anti-rejeu).
        $this->unlock(code: $code)->assertStatus(422)->assertJsonPath('error.code', 'invalid_mfa_code');
        $this->assertNotNull(app(PosWithdrawalCodes::class)->lockedUntil($this->register));
    }

    public function test_a_reason_and_a_six_digit_code_are_required(): void
    {
        $this->lock();

        $this->unlock(reason: '')->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.details');
        $this->unlock(reason: 'Ok')->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.details');
        $this->unlock(code: '12345')->assertUnprocessable()->assertJsonValidationErrors('code', 'error.details');
        $this->unlock(code: 'abcdef')->assertUnprocessable()->assertJsonValidationErrors('code', 'error.details');
    }

    public function test_nothing_to_lift_does_not_use_the_mfa_code(): void
    {
        $this->unlock()->assertStatus(409)->assertJsonPath('error.code', 'withdrawal_codes_not_locked');
        $this->assertNull($this->admin->fresh()->mfa_last_used_step);

        // Un blocage terminé de lui-même non plus.
        $this->lock();
        $this->travel(16)->minutes();
        $this->unlock()->assertStatus(409);
    }

    public function test_an_admin_never_lifts_a_lock_caused_by_his_own_entries(): void
    {
        $own = $this->registerFor($this->admin, 'C2');
        app(PosCashSessionService::class)->open($this->admin, $own, 0);
        $this->lock($own, $this->admin);

        $this->unlock($own)->assertForbidden()->assertJsonPath('error.code', 'withdrawal_unlock_own');
        $this->assertNull($this->admin->fresh()->mfa_last_used_step);
    }

    public function test_an_admin_never_lifts_a_lock_his_own_wrong_codes_helped_cause(): void
    {
        // 4 codes faux saisis par l'Admin, le 5e par le caissier : le blocage est au nom du caissier.
        $this->refusedBy($this->admin, 4);
        $this->lookup('9999999999')->assertStatus(422);
        $this->assertNotNull(app(PosWithdrawalCodes::class)->lockedUntil($this->register));

        $this->alerts()->assertJsonPath('data.code_locks.0.locked_by.name', 'Jean Caissier')
            ->assertJsonPath('data.code_locks.0.can_unlock', false);
        $this->unlock()->assertForbidden()->assertJsonPath('error.code', 'withdrawal_unlock_own');
        $this->assertNull($this->admin->fresh()->mfa_last_used_step);
    }

    public function test_his_wrong_codes_outside_the_series_do_not_count(): void
    {
        $this->refusedBy($this->admin, 4);
        $this->travel(16)->minutes();
        $this->lock();

        $this->alerts()->assertJsonPath('data.code_locks.0.can_unlock', true);
        $this->unlock()->assertOk();
    }

    public function test_a_refused_lift_is_written_to_the_journal_and_never_counts_as_a_lift(): void
    {
        $this->unlock()->assertStatus(409)->assertJsonPath('error.code', 'withdrawal_codes_not_locked');

        $log = AuditLog::where('action', AuditAction::PosAdminActionRefused)->sole();
        $this->assertSame([$this->admin->id, 'unlock', 'withdrawal_codes_not_locked', 'refused', self::REASON],
            [$log->actor_id, $log->metadata['action'], $log->metadata['code'], $log->metadata['pos']['result'], $log->reason]);
        // Visible de l'Admin du PDV, sans compter comme une levée.
        $this->assertSame(1, PosAuditEntry::where('outlet_id', $this->outlet->id)->where('action', AuditAction::PosAdminActionRefused->value)->count());
        $this->assertSame(0, app(PosWithdrawalCodes::class)->unlocksToday($this->register));

        $this->lock();
        $this->unlock()->assertOk();
    }

    public function test_three_lifts_per_register_and_per_day_in_haiti(): void
    {
        foreach (range(1, 3) as $i) {
            $this->lock();
            $this->unlock()->assertOk();
            $this->nextMfaPeriod();
        }

        $this->lock();
        $this->unlock()->assertStatus(429)->assertJsonPath('error.code', 'withdrawal_unlock_limit');

        // Le lendemain (minuit en Haïti) : de nouveau possible.
        $this->travelTo(Carbon::parse('2026-12-11 00:05:00', 'America/Port-au-Prince'));
        $this->nextMfaPeriod();
        $this->lock();
        $this->unlock()->assertOk();
    }

    public function test_only_the_admin_of_this_outlet_lifts_a_lock(): void
    {
        $this->lock();

        $this->unlock(user: $this->cashier)->assertForbidden();
        $this->unlock(user: $this->otherAdmin)->assertNotFound();
        $this->assertNotNull(app(PosWithdrawalCodes::class)->lockedUntil($this->register));
    }

    public function test_the_alert_shows_who_lifted_the_lock(): void
    {
        $this->lock();
        $lock = $this->alerts()->json('data.code_locks.0');
        $this->assertSame([true, true, 'Jean Caissier', null], [$lock['active'], $lock['can_unlock'], $lock['locked_by']['name'], $lock['unlocked']]);

        $this->unlock()->assertOk();

        $lock = $this->alerts()->assertJsonPath('meta.count', 0)->json('data.code_locks.0');
        $this->assertSame([false, false, 'Paul Admin'], [$lock['active'], $lock['can_unlock'], $lock['unlocked']['by']]);
    }

    // ---------------------------------------------------------------- Aides

    private function registerFor(User $user, string $code): PosRegister
    {
        $register = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => $code, 'name' => "Caisse {$code}", 'status' => 'active']);
        $assignment = PosRegisterAssignment::create(['register_id' => $register->id, 'user_id' => $user->id, 'assigned_by' => $this->admin->id]);
        PosAssignmentPermission::create(['assignment_id' => $assignment->id, 'operation' => PosOperation::Withdrawal, 'granted_by' => $this->admin->id]);

        return $register;
    }

    /** 5 codes faux : la saisie est bloquée sur cette caisse. */
    private function lock(?PosRegister $register = null, ?User $by = null): void
    {
        foreach (range(1, 5) as $i) {
            $this->lookup('9999999999', $register, $by)->assertStatus(422);
        }
        $this->assertNotNull(app(PosWithdrawalCodes::class)->lockedUntil($register ?? $this->register));
    }

    /** Code de l'application d'authentification : à l'heure réelle, comme le contrôle MFA (Totp::verify, time()). */
    private function totp(): string
    {
        return Totp::codeAt($this->secret, intdiv(time(), Totp::PERIOD));
    }

    /** Nouvelle période de 30 s pour le code MFA (l'anti-rejeu suit l'heure réelle, pas le voyage dans le temps). */
    private function nextMfaPeriod(): void
    {
        $this->admin->forceFill(['mfa_last_used_step' => null])->save();
    }

    /** Codes faux attribués à $user dans le journal de cette caisse, comme les enregistre la lecture au guichet. */
    private function refusedBy(User $user, int $count): void
    {
        foreach (range(1, $count) as $i) {
            app(PosAudit::class)->record(AuditAction::PosWithdrawalCodeRefused, $this->outlet, $this->register, actor: $user,
                result: 'refused', metadata: ['reason' => 'unknown']);
        }
    }

    private function lookup(string $code, ?PosRegister $register = null, ?User $by = null): TestResponse
    {
        $this->forget();
        $register ??= $this->register;

        return $this->actingAsVerifiedAdmin($by ?? $this->cashier)
            ->postJson("/api/v1/pos/outlets/{$this->outlet->id}/registers/{$register->id}/withdrawal-codes/lookup", ['code' => $code]);
    }

    private function unlock(?PosRegister $register = null, ?string $code = null, ?string $reason = null, ?User $user = null): TestResponse
    {
        $this->forget();
        $register ??= $this->register;
        $outlet = $user?->is($this->otherAdmin) ? $this->other : $this->outlet;

        return $this->actingAsVerifiedAdmin($user ?? $this->admin)->postJson(
            "/api/v1/pos/outlets/{$outlet->id}/registers/{$register->id}/withdrawal-codes/unlock",
            ['code' => $code ?? $this->totp(), 'reason' => $reason ?? self::REASON],
            ['Idempotency-Key' => (string) Str::uuid()],
        );
    }

    private function alerts(): TestResponse
    {
        $this->forget();

        return $this->actingAsVerifiedAdmin($this->admin)->getJson("/api/v1/pos/outlets/{$this->outlet->id}/alerts")->assertOk();
    }

    private function forget(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }
}
