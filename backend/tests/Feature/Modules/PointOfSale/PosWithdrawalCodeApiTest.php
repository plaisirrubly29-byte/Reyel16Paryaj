<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\KycStatus;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\IdentityAccess\Models\KycSubmission;
use App\Modules\Payments\Enums\PaymentDirection;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Models\PosAssignmentPermission;
use App\Modules\PointOfSale\Models\PosAuditEntry;
use App\Modules\PointOfSale\Models\PosCounterOperation;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Modules\PointOfSale\Models\PosWithdrawalCode;
use App\Modules\PointOfSale\Services\PosCashSessionService;
use App\Modules\PointOfSale\Services\PosWithdrawalCodes;
use App\Support\Http\ApiException;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\TestCase;

/** Codes de retrait en point de vente : création, lecture au guichet, anti-essais (V2-H12, 2e partie a, spec § 2.5, G4). */
class PosWithdrawalCodeApiTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'cle-de-test-des-codes-de-retrait-0123456789abcdef';

    private User $superAdmin;

    private User $admin;

    private User $cashier;

    private User $player;

    private PosOutlet $outlet;

    private PosOutlet $otherOutlet;

    private PosRegister $register;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true, 'payments.withdrawals.enabled' => true, 'pos.withdrawal_codes.key' => self::KEY]);

        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->admin = User::factory()->create(['account_type' => AccountType::PosAdmin]);
        $this->cashier = User::factory()->create(['account_type' => AccountType::Cashier, 'name' => 'Jean Caissier']);
        $this->player = User::factory()->create(['phone' => '34123456', 'name' => 'Marie Dupont', 'kyc_status' => KycStatus::Approved]);
        $this->player->profile()->create(['first_name' => 'Marie', 'last_name' => 'Dupont', 'birth_date' => '1990-01-01', 'country' => 'HT']);
        KycSubmission::create(['user_id' => $this->player->id, 'document_type' => 'cin', 'status' => 'approved',
            'decided_by' => $this->superAdmin->id, 'decided_at' => now()->subDay(), 'decision_reason' => 'Pièce lisible']);

        $this->outlet = PosOutlet::create(['code' => 'PDV-0001', 'name' => 'Delmas', 'status' => 'active', 'admin_user_id' => $this->admin->id, 'created_by' => $this->superAdmin->id]);
        $this->otherOutlet = PosOutlet::create(['code' => 'PDV-0002', 'name' => 'Pétion-Ville', 'status' => 'active',
            'admin_user_id' => User::factory()->create(['account_type' => AccountType::PosAdmin])->id, 'created_by' => $this->superAdmin->id]);
        $this->register = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C1', 'name' => 'Caisse 1', 'status' => 'active']);
        PosStaff::create(['user_id' => $this->cashier->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        $assignment = PosRegisterAssignment::create(['register_id' => $this->register->id, 'user_id' => $this->cashier->id, 'assigned_by' => $this->admin->id]);
        PosAssignmentPermission::create(['assignment_id' => $assignment->id, 'operation' => PosOperation::Withdrawal, 'granted_by' => $this->admin->id]);
        app(PosCashSessionService::class)->open($this->cashier, $this->register, 10_000);
    }

    // ---------------------------------------------------------------- Création du code (§ 2.5, G4)

    public function test_a_code_has_ten_digits_only_its_hmac_is_stored_and_it_expires_after_the_setting(): void
    {
        $this->travelTo(now()->startOfMinute());
        $code = $this->issue(1_500_00);

        $this->assertMatchesRegularExpression('/^\d{10}$/', $code);
        $stored = PosWithdrawalCode::sole();
        $this->assertSame(hash_hmac('sha256', $code, self::KEY), $stored->code_hash);
        $this->assertNotSame(hash('sha256', $code), $stored->code_hash);
        $this->assertTrue($stored->expires_at->equalTo(now()->addHours(24)));
        $this->assertSame($this->outlet->id, $stored->outlet_id);

        // Le code en clair n'est écrit nulle part : ni table, ni journal.
        $this->assertStringNotContainsString($code, json_encode(DB::table('pos_withdrawal_codes')->get()));
        $this->assertStringNotContainsString($code, json_encode(DB::table('audit_logs')->get()));
        $this->assertArrayNotHasKey('code_hash', $stored->toArray());
    }

    public function test_two_withdrawals_get_two_different_codes_and_a_withdrawal_has_a_single_code(): void
    {
        $first = $this->issue(1_000_00);
        $second = $this->issue(2_000_00);
        $this->assertNotSame($first, $second);

        $this->expectException(LogicException::class);
        app(PosWithdrawalCodes::class)->issue(PaymentTransaction::orderBy('id')->first(), $this->outlet);
    }

    public function test_no_code_without_the_key_nor_for_an_online_withdrawal_nor_a_closed_outlet(): void
    {
        $codes = app(PosWithdrawalCodes::class);

        config(['pos.withdrawal_codes.key' => 'trop-courte']);
        try {
            $codes->issue($this->transaction(1_000_00), $this->outlet);
            $this->fail('Une clé trop courte ne doit pas servir.');
        } catch (ApiException $e) {
            $this->assertSame('withdrawal_codes_unavailable', $e->errorCode);
        }
        config(['pos.withdrawal_codes.key' => self::KEY]);

        $this->otherOutlet->forceFill(['status' => 'suspended'])->save();
        try {
            $codes->issue($this->transaction(1_000_00), $this->otherOutlet);
            $this->fail('Pas de code pour un PDV qui n\'est pas ouvert.');
        } catch (ApiException $e) {
            $this->assertSame('outlet_not_active', $e->errorCode);
        }

        $this->expectException(LogicException::class);
        $codes->issue($this->transaction(1_000_00, provider: 'plopplop'), $this->outlet);
    }

    // ---------------------------------------------------------------- Lecture au guichet (§ 2.5, étape 5)

    public function test_the_cashier_sees_what_to_check_on_the_id_and_nothing_more(): void
    {
        $code = $this->issue(1_500_00);

        $response = $this->lookup(PosWithdrawalCodes::format($code))->assertOk()
            ->assertJsonPath('data.amount_minor', 1_500_00)
            ->assertJsonPath('data.currency', 'HTG')
            ->assertJsonPath('data.customer.full_name', 'Marie Dupont')
            ->assertJsonPath('data.customer.birth_date', '1990-01-01')
            ->assertJsonPath('data.document.type', 'cin')
            ->assertJsonPath('data.document.label', 'Carte d’identification nationale (CIN)')
            ->assertJsonPath('data.approval_required', true);

        $this->assertSame(['reference', 'amount_minor', 'currency', 'customer', 'document', 'expires_at', 'approval_required', 'approval'], array_keys($response->json('data')));
        // Aucune demande de validation encore (V2-H12, spec § 2.4).
        $this->assertNull($response->json('data.approval'));
        $body = json_encode($response->json());
        foreach ([$code, '34123456', (string) $this->player->email] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }

        $log = AuditLog::where('action', AuditAction::PosWithdrawalCodeChecked)->sole();
        $this->assertSame($this->cashier->id, $log->actor_id);
        $this->assertSame(PaymentTransaction::sole()->reference, $log->metadata['pos']['reference']);
        $this->assertStringNotContainsString($code, json_encode($log->toArray()));
    }

    public function test_the_approval_follows_the_threshold_of_the_settings(): void
    {
        DB::table('pos_setting_versions')->insert(['version' => 1, 'values' => json_encode(['withdrawal_approval_threshold_minor' => 2_000_00]),
            'changes' => '{}', 'reason' => 'Seuil de test', 'created_by' => $this->superAdmin->id, 'created_at' => now()]);

        $this->lookup($this->issue(2_000_00))->assertOk()->assertJsonPath('data.approval_required', false);
        $this->lookup($this->issue(2_000_01))->assertOk()->assertJsonPath('data.approval_required', true);
    }

    public function test_a_wrong_foreign_expired_paid_or_cancelled_code_gets_the_same_answer_and_the_real_reason_is_logged(): void
    {
        config(['pos.withdrawal_codes.max_failures' => 10]); // ici, chaque raison ; le blocage a ses propres tests
        $foreign = $this->issue(1_000_00, $this->otherOutlet);
        $expired = $this->issue(1_000_00);
        $this->travel(25)->hours();

        $cancelled = $this->issue(1_000_00); // annulé par le joueur depuis son compte
        PaymentTransaction::whereKey(PosWithdrawalCode::latest('id')->value('payment_transaction_id'))->update(['status' => PaymentStatus::Cancelled]);
        $paid = $this->issue(1_000_00);
        $this->markPaid(PosWithdrawalCode::latest('id')->first());

        foreach (['12345', $foreign, $expired, $cancelled, $paid, '0000000000'] as $attempt) {
            $this->lookup($attempt)->assertStatus(422)
                ->assertJsonPath('error.code', 'withdrawal_code_invalid')
                ->assertJsonPath('error.message', 'Code invalide ou expiré.')
                ->assertJsonMissingPath('error.details');
        }

        $this->assertSame(['format', 'other_outlet', 'expired', 'not_pending', 'paid', 'unknown'],
            AuditLog::where('action', AuditAction::PosWithdrawalCodeRefused)->orderBy('id')->get()->map(fn ($l) => $l->metadata['reason'])->all());
    }

    public function test_the_lookup_needs_the_withdrawal_permission_and_an_open_session(): void
    {
        $code = $this->issue(1_000_00);

        PosAssignmentPermission::where('operation', 'withdrawal')->delete();
        $this->lookup($code)->assertForbidden()->assertJsonPath('error.code', 'operation_not_permitted');

        // Un collègue attribué avec la permission, mais sans session ouverte sur cette caisse.
        $colleague = User::factory()->create(['account_type' => AccountType::Cashier]);
        PosStaff::create(['user_id' => $colleague->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        $assignment = PosRegisterAssignment::create(['register_id' => $this->register->id, 'user_id' => $colleague->id, 'assigned_by' => $this->admin->id]);
        PosAssignmentPermission::create(['assignment_id' => $assignment->id, 'operation' => PosOperation::Withdrawal, 'granted_by' => $this->admin->id]);
        $this->lookup($code, cashier: $colleague)->assertStatus(409)->assertJsonPath('error.code', 'session_required');

        $this->assertSame(0, AuditLog::where('action', AuditAction::PosWithdrawalCodeChecked)->count());
        $this->assertSame(0, AuditLog::where('action', AuditAction::PosWithdrawalCodeRefused)->count());
        $this->assertSame(['operation_not_permitted', 'session_required'],
            AuditLog::where('action', AuditAction::PosOperationRefused)->orderBy('id')->get()->map(fn ($l) => $l->metadata['code'])->all());
    }

    public function test_the_withdrawal_switch_and_a_missing_key_stop_the_counter(): void
    {
        $code = $this->issue(1_000_00);

        config(['payments.withdrawals.enabled' => false]);
        $this->lookup($code)->assertStatus(409)->assertJsonPath('error.code', 'withdrawals_suspended')->assertJsonPath('error.message', 'Retraits suspendus.');

        config(['payments.withdrawals.enabled' => true, 'pos.withdrawal_codes.key' => null]);
        $this->lookup($code)->assertStatus(503)->assertJsonPath('error.code', 'withdrawal_codes_unavailable');

        $this->assertSame(['withdrawals_suspended', 'withdrawal_codes_unavailable'],
            AuditLog::where('action', AuditAction::PosOperationRefused)->orderBy('id')->get()->map(fn ($l) => $l->metadata['code'])->all());
        $this->assertSame(0, AuditLog::where('action', AuditAction::PosWithdrawalCodeRefused)->count());
    }

    public function test_a_suspended_player_or_one_without_a_validated_id_cannot_be_paid(): void
    {
        $code = $this->issue(1_000_00);

        $this->player->forceFill(['status' => 'suspended'])->save();
        $this->lookup($code)->assertStatus(422)->assertJsonPath('error.code', 'customer_unavailable');

        $this->player->forceFill(['status' => 'active', 'kyc_status' => KycStatus::Pending])->save();
        $this->lookup($code)->assertStatus(422)->assertJsonPath('error.code', 'customer_unavailable');

        // Un code valide ne compte pas comme un code faux.
        $this->assertSame(0, AuditLog::where('action', AuditAction::PosWithdrawalCodeRefused)->count());
    }

    // ---------------------------------------------------------------- Anti-essais (§ 2.5)

    public function test_five_wrong_codes_lock_the_register_for_fifteen_minutes_and_alert_the_outlet_admin(): void
    {
        $this->freezeSecond();
        $good = $this->issue(1_000_00);

        for ($i = 0; $i < 5; $i++) {
            $this->lookup('99999999'.$i.'9')->assertStatus(422)->assertJsonPath('error.code', 'withdrawal_code_invalid');
        }

        // Même le bon code est refusé pendant le blocage, sans compter comme un code faux.
        $this->lookup($good)->assertStatus(429)->assertJsonPath('error.code', 'withdrawal_codes_locked')
            ->assertJsonPath('error.details.retry_after_seconds', 900)
            ->assertHeader('Retry-After', '900');
        $this->assertSame(5, AuditLog::where('action', AuditAction::PosWithdrawalCodeRefused)->count());

        $alert = PosAuditEntry::where('action', AuditAction::PosWithdrawalCodesLocked->value)->sole();
        $this->assertSame($this->register->id, $alert->register_id);
        $this->assertTrue($alert->visible_to_outlet_admin);
        $this->assertSame(5, AuditLog::where('action', AuditAction::PosWithdrawalCodesLocked)->sole()->metadata['failures']);

        $this->travel(14)->minutes();
        $this->lookup($good)->assertStatus(429);

        $this->travel(2)->minutes();
        $this->lookup($good)->assertOk();

        // Le compteur repart à zéro après le blocage : un code faux ne rebloque pas.
        $this->lookup('1111111111')->assertStatus(422)->assertJsonPath('error.code', 'withdrawal_code_invalid');
        $this->lookup($good)->assertOk();
    }

    public function test_wrong_codes_spread_over_more_than_fifteen_minutes_do_not_lock(): void
    {
        $good = $this->issue(1_000_00);

        for ($i = 0; $i < 8; $i++) {
            $this->lookup('8888888'.$i.'88')->assertStatus(422);
            $this->travel(4)->minutes();
        }

        $this->lookup($good)->assertOk();
        $this->assertSame(0, AuditLog::where('action', AuditAction::PosWithdrawalCodesLocked)->count());
    }

    public function test_the_lock_is_per_register(): void
    {
        // Un caissier n'a qu'une session ouverte à la fois (V2-H09) : la caisse 2 est tenue par un autre caissier.
        $colleague = User::factory()->create(['account_type' => AccountType::Cashier]);
        PosStaff::create(['user_id' => $colleague->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        $other = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C2', 'name' => 'Caisse 2', 'status' => 'active']);
        $assignment = PosRegisterAssignment::create(['register_id' => $other->id, 'user_id' => $colleague->id, 'assigned_by' => $this->admin->id]);
        PosAssignmentPermission::create(['assignment_id' => $assignment->id, 'operation' => PosOperation::Withdrawal, 'granted_by' => $this->admin->id]);
        app(PosCashSessionService::class)->open($colleague, $other, 10_000);
        $good = $this->issue(1_000_00);

        for ($i = 0; $i < 5; $i++) {
            $this->lookup('7777777'.$i.'77');
        }

        $this->lookup($good)->assertStatus(429);
        $this->lookup($good, $other, $colleague)->assertOk();
    }

    // ---------------------------------------------------------------- Table

    public function test_a_code_is_never_deleted_nor_changed(): void
    {
        $this->issue(1_000_00);
        $stored = PosWithdrawalCode::sole();

        try {
            $stored->delete();
            $this->fail('Un code de retrait ne se supprime jamais.');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        $stored->forceFill(['outlet_id' => $this->otherOutlet->id])->save();
    }

    public function test_the_route_does_not_exist_while_the_module_is_off(): void
    {
        $code = $this->issue(1_000_00);
        config(['pos.enabled' => false]);

        $this->lookup($code)->assertNotFound();
    }

    // ---------------------------------------------------------------- Aides

    private function transaction(int $amount, string $provider = PosWithdrawalCodes::PROVIDER): PaymentTransaction
    {
        return PaymentTransaction::create(['user_id' => $this->player->id, 'provider' => $provider, 'direction' => PaymentDirection::Payout,
            'status' => PaymentStatus::Pending, 'amount_minor' => $amount, 'currency' => 'HTG', 'reference' => 'wd_'.Str::lower(Str::random(12))]);
    }

    /** Forme d'un code payé (tous les champs du paiement ensemble, comme l'exige PostgreSQL) : la 2e partie b l'écrira. */
    private function markPaid(PosWithdrawalCode $code): void
    {
        $session = DB::table('pos_cash_sessions')->where('register_id', $this->register->id)->value('id');
        $operation = PosCounterOperation::create(['reference' => 'POS-20261208-TEST'.$code->id, 'outlet_id' => $this->outlet->id,
            'register_id' => $this->register->id, 'session_id' => $session, 'cashier_id' => $this->cashier->id, 'acting_as' => 'cashier',
            'type' => PosOperation::Withdrawal, 'amount_minor' => 1_000_00, 'currency' => 'HTG',
            'idempotency_key' => (string) Str::uuid(), 'request_fingerprint' => hash('sha256', (string) $code->id)]);

        DB::table('pos_withdrawal_codes')->where('id', $code->id)->update(['paid_at' => now(), 'paid_register_id' => $this->register->id,
            'paid_by' => $this->cashier->id, 'counter_operation_id' => $operation->id, 'id_last4' => '4321']);
    }

    /** Demande de retrait au guichet telle que la créera la 1re partie (circuit de Rubly), puis son code. */
    private function issue(int $amount, ?PosOutlet $outlet = null): string
    {
        return app(PosWithdrawalCodes::class)->issue($this->transaction($amount), $outlet ?? $this->outlet);
    }

    private function lookup(string $code, ?PosRegister $register = null, ?User $cashier = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $register ??= $this->register;

        return $this->actingAsVerifiedAdmin($cashier ?? $this->cashier)->postJson(
            "/api/v1/pos/outlets/{$this->outlet->id}/registers/{$register->id}/withdrawal-codes/lookup", ['code' => $code]);
    }
}
