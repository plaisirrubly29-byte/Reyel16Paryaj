<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Compliance\Enums\ResponsiblePlayEventType;
use App\Modules\Compliance\Models\ResponsiblePlayEvent;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\KycStatus;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\Payments\Enums\PaymentDirection;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\PointOfSale\Enums\CashMovementType;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Models\PosAssignmentPermission;
use App\Modules\PointOfSale\Models\PosCashMovement;
use App\Modules\PointOfSale\Models\PosCounterOperation;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosRegisterBlock;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Modules\PointOfSale\Services\PosCashSessionService;
use App\Modules\PointOfSale\Services\PosDepositService;
use App\Modules\PointOfSale\Support\PosCustomerToken;
use App\Modules\Wallet\Enums\LedgerEntryType;
use App\Modules\Wallet\Models\LedgerEntry;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Services\LedgerService;
use App\Support\Http\ApiException;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Dépôt au guichet (V2-H11, spec § 2.1, § 2.2, § 2.4 et § 14.2, choix O1 à O8). */
class PosDepositApiTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $admin;

    private User $cashier;

    private User $player;

    private PosOutlet $outlet;

    private PosRegister $register;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true, 'kyc.deposits_require_kyc' => true, 'kyc.deposit_threshold_minor' => 10_000_00]);

        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->admin = User::factory()->create(['account_type' => AccountType::PosAdmin]);
        $this->cashier = User::factory()->create(['account_type' => AccountType::Cashier, 'name' => 'Jean Caissier']);
        $this->player = User::factory()->create(['phone' => '34123456', 'name' => 'Marie Dupont']);
        $this->player->profile()->create(['first_name' => 'Marie', 'last_name' => 'Dupont', 'birth_date' => '1990-01-01', 'country' => 'HT']);

        $this->outlet = PosOutlet::create(['code' => 'PDV-0001', 'name' => 'Delmas', 'status' => 'active', 'admin_user_id' => $this->admin->id, 'created_by' => $this->superAdmin->id]);
        $this->register = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C1', 'name' => 'Caisse 1', 'status' => 'active']);
        PosStaff::create(['user_id' => $this->cashier->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        $assignment = PosRegisterAssignment::create(['register_id' => $this->register->id, 'user_id' => $this->cashier->id, 'assigned_by' => $this->admin->id]);
        PosAssignmentPermission::create(['assignment_id' => $assignment->id, 'operation' => PosOperation::Deposit, 'granted_by' => $this->admin->id]);
        app(PosCashSessionService::class)->open($this->cashier, $this->register, 10_000);
    }

    // ---------------------------------------------------------------- Recherche du compte (O1, O2, O4)

    public function test_the_lookup_shows_a_reduced_identity_and_a_token_and_is_audited(): void
    {
        $response = $this->lookup('+509 34-12-34-56')->assertOk()
            ->assertJsonPath('data.display_name', 'Marie D.')
            ->assertJsonPath('data.phone_masked', '34•• ••56')
            ->assertJsonPath('data.expires_in_minutes', 10);

        $this->assertSame(['display_name', 'phone_masked', 'customer_token', 'expires_in_minutes'], array_keys($response->json('data')));
        $this->assertStringNotContainsString((string) $this->player->id, json_encode($response->json('data')['display_name']));

        $log = AuditLog::where('action', AuditAction::PosCustomerLookup)->sole();
        $this->assertSame('34•• ••56', $log->metadata['phone']);
        $this->assertNull($log->metadata['code']);
        $this->assertStringNotContainsString('34123456', json_encode($log->toArray()));
    }

    public function test_an_unknown_or_partial_number_finds_nothing_and_is_traced(): void
    {
        $this->lookup('99999999')->assertNotFound()->assertJsonPath('error.code', 'customer_not_found');
        $this->lookup('3412')->assertNotFound()->assertJsonPath('error.code', 'customer_not_found');

        $this->assertSame(['customer_not_found', 'customer_not_found'],
            AuditLog::where('action', AuditAction::PosCustomerLookup)->orderBy('id')->get()->map(fn ($l) => $l->metadata['code'])->all());
    }

    public function test_only_an_active_player_with_a_usable_wallet_can_receive_a_counter_deposit(): void
    {
        $suspended = User::factory()->create(['phone' => '34000001', 'status' => 'suspended']);
        $cashier = User::factory()->create(['phone' => '34000002', 'account_type' => AccountType::Cashier]);
        $staff = User::factory()->withRole(RoleSlug::SuperAdmin)->create(['phone' => '34000003']);
        $frozen = User::factory()->create(['phone' => '34000004']);
        Wallet::create(['user_id' => $frozen->id, 'currency' => 'HTG', 'status' => Wallet::STATUS_FROZEN]);

        foreach (['34000001', '34000002', '34000003', '34000004'] as $phone) {
            $this->lookup($phone)->assertStatus(422)->assertJsonPath('error.code', 'customer_unavailable')
                ->assertJsonMissingPath('error.details');
        }
    }

    public function test_the_lookup_needs_the_deposit_permission(): void
    {
        PosAssignmentPermission::where('operation', 'deposit')->delete();
        $this->lookup('34123456')->assertForbidden()->assertJsonPath('error.code', 'operation_not_permitted');

        $this->assertSame(0, AuditLog::where('action', AuditAction::PosCustomerLookup)->count());
        $this->assertSame('operation_not_permitted', AuditLog::where('action', AuditAction::PosOperationRefused)->sole()->metadata['code']);
    }

    // ---------------------------------------------------------------- Dépôt (O3, O5, O6, O7)

    public function test_a_deposit_credits_the_wallet_and_the_cash_once_with_the_same_reference(): void
    {
        $response = $this->deposit($this->token(), 2_500_00)->assertCreated()
            ->assertJsonPath('data.type', 'deposit')
            ->assertJsonPath('data.amount_minor', 2_500_00)
            ->assertJsonPath('data.currency', 'HTG')
            ->assertJsonPath('data.outlet.code', 'PDV-0001')
            ->assertJsonPath('data.register.code', 'C1')
            ->assertJsonPath('data.cashier.name', 'Jean Caissier')
            ->assertJsonPath('data.customer.display_name', 'Marie D.')
            ->assertJsonPath('data.replayed', false);
        $reference = $response->json('data.reference');
        $this->assertStringNotContainsString('balance', json_encode($response->json()));

        $entry = LedgerEntry::where('type', LedgerEntryType::Deposit)->sole();
        $this->assertSame(2_500_00, $entry->amount_minor);
        $this->assertSame("pos:{$reference}:deposit", $entry->reference);
        $this->assertSame('pos_operation', $entry->related_type);
        $this->assertSame($reference, $entry->related_id);
        $this->assertSame($this->cashier->id, $entry->created_by);
        $this->assertSame('Dépôt au point de vente Delmas', $entry->description);
        $this->assertSame(2_500_00, app(LedgerService::class)->balance(app(LedgerService::class)->walletFor($this->player))->minor);

        $movement = PosCashMovement::where('type', CashMovementType::Deposit->value)->sole();
        $this->assertSame(2_500_00, $movement->amount_minor);
        $this->assertSame($reference, $movement->reference);

        $log = AuditLog::where('action', AuditAction::PosDeposit)->sole();
        $this->assertSame($this->player->id, $log->after['customer_id']);
        $this->assertSame($entry->id, $log->after['ledger_entry_id']);
    }

    public function test_a_replay_returns_the_same_receipt_without_a_second_credit(): void
    {
        $token = $this->token();
        $key = (string) Str::uuid();

        // Même requête rejouée : servie par le middleware « idempotent » (première réponse, telle quelle).
        $first = $this->deposit($token, 1_000_00, $key)->assertCreated();
        $this->deposit($token, 1_000_00, $key)->assertCreated()
            ->assertJsonPath('data.reference', $first->json('data.reference'));

        // Rejeu au niveau métier (réponse du middleware perdue ou expirée) : même jeton, même opération, marquée « rejouée ».
        $operation = app(PosDepositService::class)->deposit($this->cashier, $this->register, $token, 1_000_00, 'HTG');
        $this->assertTrue($operation->replayed);
        $this->assertSame($first->json('data.reference'), $operation->reference);

        // Après l'expiration du jeton, le rejeu reste possible ; un autre montant avec le même jeton est refusé.
        $this->travel(11)->minutes();
        $this->assertTrue(app(PosDepositService::class)->deposit($this->cashier, $this->register, $token, 1_000_00, 'HTG')->replayed);
        try {
            app(PosDepositService::class)->deposit($this->cashier, $this->register, $token, 2_000_00, 'HTG');
            $this->fail('Même clé, autre montant : refus attendu.');
        } catch (ApiException $e) {
            $this->assertSame('idempotency_key_reused', $e->errorCode);
        }

        $this->assertSame(1, LedgerEntry::where('type', LedgerEntryType::Deposit)->count());
        $this->assertSame(1, PosCashMovement::where('type', CashMovementType::Deposit->value)->count());
        $this->assertSame(1, PosCounterOperation::count());
    }

    public function test_the_account_only_comes_from_a_valid_token_of_this_cashier_and_register(): void
    {
        $this->deposit('faux-jeton', 1_000_00)->assertStatus(422)->assertJsonPath('error.code', 'customer_token_invalid');
        $this->deposit($this->token(), 1_000_00, extra: ['customer_id' => $this->superAdmin->id])->assertStatus(422)
            ->assertJsonValidationErrors(['customer_id'], 'error.details');

        // Jeton d'une autre caisse du même caissier : refusé.
        $register2 = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C2', 'name' => 'Caisse 2', 'status' => 'active']);
        $otherToken = PosCustomerToken::issue($this->player, $this->cashier, $register2);
        $this->deposit($otherToken, 1_000_00)->assertStatus(422)->assertJsonPath('error.code', 'customer_token_invalid');

        $this->assertSame(0, LedgerEntry::count());
    }

    public function test_an_expired_token_is_refused_and_traced(): void
    {
        $token = $this->token();
        $this->travel(11)->minutes();

        $this->deposit($token, 1_000_00)->assertStatus(422)->assertJsonPath('error.code', 'customer_token_expired');

        $this->assertSame(0, LedgerEntry::count());
        $this->assertSame(0, PosCashMovement::where('type', CashMovementType::Deposit->value)->count());
        $this->assertSame('customer_token_expired', AuditLog::where('action', AuditAction::PosOperationRefused)->sole()->metadata['code']);
    }

    public function test_an_account_suspended_after_the_lookup_receives_nothing(): void
    {
        $token = $this->token();
        $this->player->forceFill(['status' => 'suspended'])->save();

        $this->deposit($token, 1_000_00)->assertStatus(422)->assertJsonPath('error.code', 'customer_unavailable');

        $this->assertSame(0, LedgerEntry::count());
        $this->assertSame(0, PosCounterOperation::count());
    }

    public function test_the_kyc_threshold_of_online_deposits_applies_at_the_counter(): void
    {
        $this->player->forceFill(['kyc_status' => KycStatus::Pending])->save();
        $token = $this->token();

        $this->deposit($token, 6_000_00)->assertCreated();
        $this->deposit($this->token(), 5_000_00)->assertStatus(422)->assertJsonPath('error.code', 'kyc_required');

        $this->assertSame(1, LedgerEntry::count());
        $this->assertSame(1, PosCashMovement::where('type', CashMovementType::Deposit->value)->count());
        $this->assertSame('kyc_required', AuditLog::where('action', AuditAction::PosOperationRefused)->sole()->metadata['code']);
    }

    public function test_the_player_deposit_limit_counts_pending_online_deposits_and_the_refusal_is_logged(): void
    {
        $this->player->forceFill(['kyc_status' => KycStatus::Approved])->save();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->player)->putJson('/api/v1/responsible-gaming/deposit-limits/day', ['amount_minor' => 1_000_00],
            ['Idempotency-Key' => (string) Str::uuid()])->assertOk();
        PaymentTransaction::create(['user_id' => $this->player->id, 'provider' => 'test', 'direction' => PaymentDirection::Deposit,
            'status' => PaymentStatus::Pending, 'amount_minor' => 600_00, 'currency' => 'HTG', 'reference' => 'pay_test', 'expires_at' => now()->addHour()]);

        $this->deposit($this->token(), 500_00)->assertStatus(422)->assertJsonPath('error.code', 'deposit_limit_exceeded');

        $this->assertSame(0, LedgerEntry::count());
        $refusal = ResponsiblePlayEvent::where('type', ResponsiblePlayEventType::DepositRefusedLimit)->sole();
        $this->assertSame($this->cashier->id, $refusal->actor_id);
        $this->assertSame(500_00, $refusal->data['amount_minor']);
    }

    public function test_the_conditions_of_the_gate_still_apply(): void
    {
        $token = $this->token();
        PosRegisterBlock::create(['register_id' => $this->register->id, 'operation' => PosOperation::Deposit, 'reason' => 'Contrôle',
            'blocked_by' => $this->superAdmin->id, 'blocked_at' => now()]);

        $this->deposit($token, 1_000_00)->assertStatus(409)->assertJsonPath('error.code', 'operation_blocked');
        $this->lookup('34123456')->assertStatus(409)->assertJsonPath('error.code', 'operation_blocked');

        $this->assertSame(0, LedgerEntry::count());
    }

    // ---------------------------------------------------------------- Une recherche = au plus un dépôt (revue du 05/12)

    public function test_the_same_lookup_never_credits_twice_even_with_a_new_key(): void
    {
        $token = $this->token();

        // Coupure réseau : l'écran renvoie le même dépôt avec une autre clé. Même reçu, aucun second crédit.
        $first = $this->deposit($token, 5_000_00)->assertCreated();
        $this->deposit($token, 5_000_00)->assertOk()
            ->assertJsonPath('data.reference', $first->json('data.reference'))
            ->assertJsonPath('data.replayed', true);

        // Même recherche, autre montant : refusé, rien n'est crédité.
        $this->deposit($token, 6_000_00)->assertStatus(409)->assertJsonPath('error.code', 'idempotency_key_reused');

        $this->assertSame(1, PosCounterOperation::count());
        $this->assertSame(1, LedgerEntry::where('type', LedgerEntryType::Deposit)->count());
        $this->assertSame(1, PosCashMovement::where('type', CashMovementType::Deposit->value)->count());
        $this->assertSame(5_000_00, app(LedgerService::class)->balance(app(LedgerService::class)->walletFor($this->player))->minor);
    }

    public function test_two_lookups_make_two_distinct_deposits(): void
    {
        $this->deposit($this->token(), 1_000_00)->assertCreated();
        $this->deposit($this->token(), 1_000_00)->assertCreated();

        $this->assertSame(2, PosCounterOperation::count());
        $this->assertSame(2_000_00, app(LedgerService::class)->balance(app(LedgerService::class)->walletFor($this->player))->minor);
    }

    public function test_a_refused_deposit_leaves_the_lookup_usable(): void
    {
        $this->player->forceFill(['kyc_status' => KycStatus::Pending])->save();
        $token = $this->token();

        // Refus certain (seuil d'identité) : rien n'est enregistré, le caissier corrige le montant avec la même recherche.
        $this->deposit($token, 20_000_00)->assertStatus(422)->assertJsonPath('error.code', 'kyc_required');
        $this->deposit($token, 2_000_00)->assertCreated();

        $this->assertSame(1, PosCounterOperation::count());
    }

    public function test_a_token_without_a_unique_number_is_refused(): void
    {
        $old = Crypt::encryptString(json_encode(['c' => $this->player->id, 'u' => $this->cashier->id, 'r' => $this->register->id,
            'e' => now()->addMinutes(5)->getTimestamp()], JSON_THROW_ON_ERROR));

        $this->deposit($old, 1_000_00)->assertStatus(422)->assertJsonPath('error.code', 'customer_token_invalid');
        $this->assertSame(0, LedgerEntry::count());
    }

    public function test_a_forged_or_foreign_token_is_refused_and_traced(): void
    {
        $foreign = Crypt::encryptString(json_encode(['c' => $this->player->id, 'u' => $this->admin->id, 'r' => $this->register->id,
            'e' => now()->addMinutes(5)->getTimestamp(), 'n' => (string) Str::uuid()], JSON_THROW_ON_ERROR));

        $this->deposit('faux-jeton', 1_000_00)->assertStatus(422)->assertJsonPath('error.code', 'customer_token_invalid');
        $this->deposit($foreign, 1_000_00)->assertStatus(422)->assertJsonPath('error.code', 'customer_token_invalid');

        // Revue de sécurité, lot 2 : chaque tentative laisse une trace visible de l'Admin du PDV.
        $refused = AuditLog::where('action', AuditAction::PosOperationRefused)->orderBy('id')->get();
        $this->assertCount(2, $refused);
        $this->assertSame('customer_token_invalid', $refused[0]->metadata['code']);
        $this->assertSame('deposit', $refused[0]->metadata['operation']);
        $this->assertSame($this->cashier->id, $refused[0]->actor_id);
        $this->assertSame(0, LedgerEntry::count());
    }

    public function test_a_suspension_during_the_request_wins(): void
    {
        $token = $this->token();

        // Le compte chargé au début de la requête est encore « actif » ; la base dit « suspendu » (revue de sécurité, lot 2).
        $stale = User::findOrFail($this->cashier->id);
        User::whereKey($this->cashier->id)->update(['status' => 'suspended']);

        try {
            app(PosDepositService::class)->deposit($stale, $this->register, $token, 1_000_00, 'HTG');
            $this->fail('Le dépôt d’un compte suspendu doit être refusé.');
        } catch (ApiException $e) {
            $this->assertSame('not_assigned', $e->errorCode);
        }

        $this->assertSame(0, LedgerEntry::count());
        $this->assertSame(0, PosCounterOperation::count());
    }

    public function test_the_outlet_admin_audit_hides_internal_ids(): void
    {
        $this->deposit($this->token(), 1_000_00)->assertCreated();

        $raw = AuditLog::where('action', AuditAction::PosDeposit)->sole();
        $this->assertSame($this->player->id, $raw->after['customer_id']); // l'audit complet (Super Admin) les garde

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $entries = $this->actingAsVerifiedAdmin($this->admin)->getJson("/api/v1/pos/outlets/{$this->outlet->id}/audit-logs")
            ->assertOk()->json('data');
        $deposit = collect($entries)->firstWhere('action', 'pos.deposit');

        $this->assertNotNull($deposit);
        $this->assertSame(100_000, $deposit['after']['amount_minor']);
        foreach (['customer_id', 'ledger_entry_id', 'wallet_id'] as $key) {
            $this->assertArrayNotHasKey($key, $deposit['after']);
        }
    }

    // ---------------------------------------------------------------- Aides

    private function lookup(string $phone): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->actingAsVerifiedAdmin($this->cashier)->postJson(
            "/api/v1/pos/outlets/{$this->outlet->id}/registers/{$this->register->id}/customers/lookup", ['phone' => $phone]);
    }

    private function token(): string
    {
        return $this->lookup('34123456')->assertOk()->json('data.customer_token');
    }

    /** @param array<string, mixed> $extra */
    private function deposit(string $token, int $amount, ?string $key = null, array $extra = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->actingAsVerifiedAdmin($this->cashier)->postJson(
            "/api/v1/pos/outlets/{$this->outlet->id}/registers/{$this->register->id}/deposits",
            ['customer_token' => $token, 'amount_minor' => $amount] + $extra,
            ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }
}
