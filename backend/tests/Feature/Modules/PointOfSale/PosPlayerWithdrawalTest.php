<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\KycStatus;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\Payments\Enums\PaymentDirection;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\Payments\Services\PayoutService;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosWithdrawalCode;
use App\Modules\PointOfSale\Services\PosPlayerWithdrawals;
use App\Modules\PointOfSale\Services\PosWithdrawalCodes;
use App\Modules\Wallet\Enums\LedgerEntryType;
use App\Modules\Wallet\Models\LedgerEntry;
use App\Modules\Wallet\Services\LedgerService;
use App\Support\Http\ApiException;
use App\Support\Money;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Retrait en point de vente demandé par le joueur (V2-H12, 1re partie, décidée le 15/12) : montant réservé par le
 * circuit de retrait de Payments (mêmes règles que MonCash et NatCash), code créé pour le PDV choisi et renvoyé une fois,
 * libération à l'expiration, indépendant de Plop Plop.
 */
class PosPlayerWithdrawalTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'cle-de-test-des-codes-de-retrait-0123456789abcdef';

    private User $superAdmin;

    private User $player;

    private PosOutlet $outlet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();

        $this->seed(PermissionSeeder::class);
        config([
            'wallet.simulated' => true,
            'pos.enabled' => true,
            'pos.withdrawal_codes.key' => self::KEY,
            'payments.withdrawals.enabled' => true,
            'payments.withdrawals.require_kyc' => true,
            // Prestataire des retraits mobiles non configuré : le retrait au guichet n'en dépend pas.
            'payments.withdrawals.provider' => 'plopplop',
            'payments.providers.plopplop.enabled' => false,
        ]);

        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->player = User::factory()->create(['kyc_status' => KycStatus::Approved, 'kyc_verified_at' => now()]);
        $this->credit($this->player, 1_000_00);

        $this->outlet = PosOutlet::create(['code' => 'PDV-0001', 'name' => 'Delmas', 'address' => 'Delmas 33', 'status' => 'active',
            'admin_user_id' => User::factory()->create(['account_type' => AccountType::PosAdmin])->id, 'created_by' => $this->superAdmin->id]);
    }

    // ---------------------------------------------------------------- Liste des PDV

    public function test_the_player_sees_only_open_outlets_without_internal_data(): void
    {
        PosOutlet::create(['code' => 'PDV-0002', 'name' => 'Cap-Haïtien', 'status' => 'inactive', 'created_by' => $this->superAdmin->id]);
        PosOutlet::create(['code' => 'PDV-0003', 'name' => 'Jacmel', 'status' => 'suspended', 'created_by' => $this->superAdmin->id]);

        $this->actingAs($this->player)->getJson('/api/v1/payments/point-of-sale/outlets')
            ->assertOk()
            ->assertExactJson(['data' => [
                ['id' => (string) $this->outlet->id, 'code' => 'PDV-0001', 'name' => 'Delmas', 'address' => 'Delmas 33'],
            ]]);
    }

    public function test_the_routes_answer_404_while_the_module_is_off_and_need_a_session(): void
    {
        $this->getJson('/api/v1/payments/point-of-sale/outlets')->assertUnauthorized();
        $this->postJson('/api/v1/payments/withdrawals/point-of-sale', [])->assertUnauthorized();

        config(['pos.enabled' => false]);
        $this->actingAs($this->player)->getJson('/api/v1/payments/point-of-sale/outlets')->assertNotFound();
        $this->request()->assertNotFound();
        $this->assertSame(0, PaymentTransaction::count());
    }

    // ---------------------------------------------------------------- Demande

    public function test_a_request_reserves_the_amount_and_returns_the_code_once(): void
    {
        $response = $this->request(400_00)->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.withdrawal.provider', 'pos')
            ->assertJsonPath('data.withdrawal.method', 'pos')
            ->assertJsonPath('data.withdrawal.method_label', 'Retrait en point de vente')
            ->assertJsonPath('data.withdrawal.status', 'requested')
            ->assertJsonPath('data.withdrawal.amount.minor', 400_00)
            ->assertJsonPath('data.withdrawal.cancellable', true)
            ->assertJsonPath('data.outlet.id', (string) $this->outlet->id)
            ->assertJsonPath('data.outlet.name', 'Delmas');

        $formatted = (string) $response->json('data.code');
        $this->assertMatchesRegularExpression('/^\d{3} \d{3} \d{4}$/', $formatted);
        $digits = str_replace(' ', '', $formatted);

        // Montant réservé au ledger, comme un retrait MonCash.
        $this->assertSame(600_00, $this->balance());
        $transaction = PaymentTransaction::sole();
        $this->assertSame(PosWithdrawalCodes::PROVIDER, $transaction->provider);
        $this->assertSame(PaymentDirection::Payout, $transaction->direction);
        $this->assertSame(PaymentStatus::Pending, $transaction->status);
        $this->assertSame(['method' => 'pos', 'outlet_id' => $this->outlet->id], $transaction->metadata);
        $entry = LedgerEntry::findOrFail($transaction->ledger_entry_id);
        $this->assertSame(LedgerEntryType::Withdrawal, $entry->type);
        $this->assertSame(-400_00, $entry->amount_minor);

        // Code pour ce PDV, seule son empreinte est gardée, avec l'expiration des paramètres (24 h par défaut).
        $code = PosWithdrawalCode::sole();
        $this->assertSame($transaction->id, $code->payment_transaction_id);
        $this->assertSame($this->outlet->id, $code->outlet_id);
        $this->assertSame(hash_hmac('sha256', $digits, self::KEY), $code->code_hash);
        $this->assertTrue($code->expires_at->equalTo(now()->addHours(24)));
        $response->assertJsonPath('data.expires_at', $code->expires_at->toIso8601String());
        $this->assertTrue(PosWithdrawalCodes::usable($code, $this->outlet));

        // Audité comme toute demande de retrait ; le code en clair n'est écrit nulle part.
        $this->assertSame(1, AuditLog::where('action', AuditAction::WithdrawalRequested->value)->count());
        foreach (['audit_logs', 'idempotency_keys', 'payment_transactions', 'pos_withdrawal_codes'] as $table) {
            $this->assertStringNotContainsString($digits, json_encode(DB::table($table)->get()), $table);
        }

        // Visible dans « Mes retraits » du joueur.
        $this->actingAs($this->player)->getJson('/api/v1/payments/withdrawals')
            ->assertJsonPath('data.0.reference', $transaction->reference)
            ->assertJsonPath('data.0.method_label', 'Retrait en point de vente');
    }

    public function test_it_works_without_plopplop_but_not_when_withdrawals_are_off(): void
    {
        $this->assertNull(app(PayoutService::class)->provider());
        $this->request()->assertCreated();

        PaymentTransaction::query()->update(['status' => PaymentStatus::Cancelled]);
        config(['payments.withdrawals.enabled' => false]);
        $this->request()->assertUnprocessable()->assertJsonPath('error.code', 'payment_provider_unavailable');
        $this->assertSame(1, PaymentTransaction::count());
    }

    public function test_an_unknown_or_closed_outlet_is_refused_with_the_same_answer(): void
    {
        $closed = PosOutlet::create(['code' => 'PDV-0002', 'name' => 'Jacmel', 'status' => 'inactive', 'created_by' => $this->superAdmin->id]);

        $this->request(outletId: $closed->id)->assertStatus(409)->assertJsonPath('error.code', 'outlet_not_active');
        $this->request(outletId: 999_999)->assertStatus(409)->assertJsonPath('error.code', 'outlet_not_active');
        $this->assertSame(0, PaymentTransaction::count());
        $this->assertSame(1_000_00, $this->balance());
    }

    public function test_the_amount_and_the_outlet_are_validated(): void
    {
        $this->request(99_99)->assertUnprocessable()->assertJsonValidationErrors('amount_minor', 'error.details');
        $this->request(50_000_01)->assertUnprocessable()->assertJsonValidationErrors('amount_minor', 'error.details');
        $this->post('/api/v1/payments/withdrawals/point-of-sale', ['outlet_id' => $this->outlet->id, 'amount_minor' => '400.5'], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('amount_minor', 'error.details');
        $this->actingAs($this->player)->postJson('/api/v1/payments/withdrawals/point-of-sale', ['amount_minor' => 400_00])
            ->assertUnprocessable()->assertJsonValidationErrors('outlet_id', 'error.details');
        $this->assertSame(0, PaymentTransaction::count());
    }

    public function test_the_same_rules_as_mobile_withdrawals_apply(): void
    {
        // KYC exigé.
        $unverified = User::factory()->create(['kyc_status' => KycStatus::Pending]);
        $this->credit($unverified, 1_000_00);
        $this->request(as: $unverified)->assertUnprocessable()->assertJsonPath('error.code', 'kyc_required');

        // Solde insuffisant.
        $this->request(2_000_00)->assertUnprocessable()->assertJsonPath('error.code', 'insufficient_funds');

        // Un admin n'est pas un joueur.
        $this->request(as: $this->superAdmin)->assertUnprocessable()->assertJsonPath('error.code', 'not_a_player');

        $this->assertSame(0, PaymentTransaction::count());
        $this->assertSame(0, PosWithdrawalCode::count());
    }

    public function test_a_point_of_sale_account_cannot_withdraw_for_itself(): void
    {
        $cashier = User::factory()->create(['account_type' => AccountType::Cashier]);
        $this->credit($cashier, 1_000_00);

        // Session du site : arrêté avant la route par EnsurePosAccountScope (D-22, A2).
        $this->actingAsVerifiedAdmin($cashier)->postJson('/api/v1/payments/withdrawals/point-of-sale',
            ['outlet_id' => $this->outlet->id, 'amount_minor' => 400_00])->assertForbidden()->assertJsonPath('error.code', 'pos_account_scope');

        // Sans ce filtre, le service refuse aussi : le contrôle ne repose pas sur un seul verrou.
        $this->expectExceptionObject(new ApiException('not_a_player', 'Seul un joueur peut retirer.', 422));
        try {
            app(PosPlayerWithdrawals::class)->request($cashier, $this->outlet, Money::ofMinor(400_00, 'HTG'));
        } finally {
            $this->assertSame(0, PaymentTransaction::count());
        }
    }

    public function test_only_one_withdrawal_in_progress_whatever_its_method(): void
    {
        $first = $this->request()->assertCreated();
        // Double clic : le second est refusé, le premier code reste le seul.
        $this->request()->assertStatus(409)->assertJsonPath('error.code', 'withdrawal_already_pending')
            ->assertJsonPath('error.details.reference', $first->json('data.withdrawal.reference'));
        $this->assertSame(1, PosWithdrawalCode::count());

        // Un retrait mobile en attente bloque aussi le retrait au guichet.
        PaymentTransaction::query()->update(['status' => PaymentStatus::Cancelled]);
        $this->mobileWithdrawal(100_00);
        $this->request()->assertStatus(409)->assertJsonPath('error.code', 'withdrawal_already_pending');
    }

    public function test_the_24_hour_limit_is_shared_with_mobile_withdrawals(): void
    {
        config(['payments.withdrawals.daily_max_minor' => 500_00]);
        $this->mobileWithdrawal(300_00, PaymentStatus::Succeeded);

        $this->request(300_00)->assertUnprocessable()->assertJsonPath('error.code', 'withdrawal_daily_limit_exceeded')
            ->assertJsonPath('error.details.remaining_minor', 200_00);
        $this->request(200_00)->assertCreated();
    }

    public function test_nothing_is_reserved_when_the_code_cannot_be_created(): void
    {
        config(['pos.withdrawal_codes.key' => 'trop-courte']);

        $this->request()->assertStatus(503)->assertJsonPath('error.code', 'withdrawal_codes_unavailable');

        $this->assertSame(0, PaymentTransaction::count());
        $this->assertSame(0, LedgerEntry::where('type', LedgerEntryType::Withdrawal)->count());
        $this->assertSame(0, AuditLog::where('action', AuditAction::WithdrawalRequested->value)->count());
        $this->assertSame(1_000_00, $this->balance());
    }

    // ---------------------------------------------------------------- Après la demande

    public function test_an_expired_code_releases_the_withdrawal_once_even_with_the_module_off(): void
    {
        $this->request(400_00)->assertCreated();
        $transaction = PaymentTransaction::sole();

        $this->artisan('pos:expire-withdrawal-codes')->assertSuccessful();
        $this->assertSame(PaymentStatus::Pending, $transaction->fresh()->status); // pas encore expiré

        $this->travel(24)->hours();
        config(['pos.enabled' => false]);
        $this->artisan('pos:expire-withdrawal-codes')->expectsOutputToContain('1 retrait(s)')->assertSuccessful();
        $this->artisan('pos:expire-withdrawal-codes')->expectsOutputToContain('0 retrait(s)')->assertSuccessful();

        $transaction->refresh();
        $this->assertSame(PaymentStatus::Cancelled, $transaction->status);
        $this->assertNotNull($transaction->completed_at);
        $this->assertSame(1_000_00, $this->balance());
        $this->assertSame(1, LedgerEntry::where('type', LedgerEntryType::Reversal)->count());
        $this->assertSame('Code de retrait en point de vente expiré sans être payé',
            AuditLog::where('action', AuditAction::WithdrawalCancelled->value)->sole()->reason);

        // Le joueur peut en demander un autre.
        config(['pos.enabled' => true]);
        $this->request(400_00)->assertCreated();
    }

    public function test_the_player_can_cancel_and_the_code_becomes_unusable(): void
    {
        $reference = $this->request(400_00)->assertCreated()->json('data.withdrawal.reference');

        $this->actingAs($this->player)->postJson("/api/v1/payments/withdrawals/{$reference}/cancel", [], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(1_000_00, $this->balance());
        $this->assertFalse(PosWithdrawalCodes::usable(PosWithdrawalCode::sole(), $this->outlet));
        $this->artisan('pos:expire-withdrawal-codes')->assertSuccessful();
        $this->assertSame(1, LedgerEntry::where('type', LedgerEntryType::Reversal)->count());
    }

    public function test_the_payout_command_never_sends_a_counter_withdrawal_to_a_provider(): void
    {
        config(['payments.providers.fake.enabled' => true, 'payments.providers.fake.secret' => 'secret-de-test', 'payments.withdrawals.provider' => 'fake']);
        $this->request()->assertCreated();

        $this->artisan('payments:payouts')->assertSuccessful();

        $this->assertSame(PaymentStatus::Pending, PaymentTransaction::sole()->status);
    }

    public function test_a_counter_payment_marks_the_withdrawal_paid_once(): void
    {
        $this->request(400_00)->assertCreated();
        $transaction = PaymentTransaction::sole();
        $payouts = app(PayoutService::class);

        $payouts->markPaidAtCounter($transaction, ['outlet_id' => $this->outlet->id, 'register_id' => 7]);

        $transaction->refresh();
        $this->assertSame(PaymentStatus::Succeeded, $transaction->status);
        $this->assertSame(7, $transaction->metadata['register_id']);
        $this->assertSame('Payé en espèces au point de vente', AuditLog::where('action', AuditAction::WithdrawalPaid->value)->sole()->reason);
        $this->assertSame(600_00, $this->balance());

        try {
            $payouts->markPaidAtCounter($transaction, []);
            $this->fail('Un retrait payé ne se paie pas deux fois.');
        } catch (ApiException $e) {
            $this->assertSame('withdrawal_not_payable', $e->errorCode);
        }

        // Payé : jamais libéré à l'expiration.
        $this->travel(25)->hours();
        $this->assertFalse($payouts->release($transaction, 'test'));
        $this->assertSame(0, LedgerEntry::where('type', LedgerEntryType::Reversal)->count());
    }

    private function request(int $amountMinor = 400_00, ?int $outletId = null, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->player)->postJson('/api/v1/payments/withdrawals/point-of-sale',
            ['outlet_id' => $outletId ?? $this->outlet->id, 'amount_minor' => $amountMinor]);
    }

    /** Retrait mobile déjà demandé (sans passer par le prestataire). */
    private function mobileWithdrawal(int $amountMinor, PaymentStatus $status = PaymentStatus::Pending): void
    {
        $transaction = app(PayoutService::class)->reserve($this->player, 'plopplop', Money::ofMinor($amountMinor, 'HTG'), 'moncash', 'MonCash', ['recipient' => '50934123456']);
        $transaction->forceFill(['status' => $status])->save();
    }

    private function credit(User $user, int $amountMinor): void
    {
        $ledger = app(LedgerService::class);
        $ledger->creditSimulated($ledger->walletFor($user), Money::ofMinor($amountMinor, 'HTG'), 'test:gains:'.$user->id);
    }

    private function balance(): int
    {
        return $this->actingAs($this->player)->getJson('/api/v1/wallet')->json('data.balance.minor');
    }
}
