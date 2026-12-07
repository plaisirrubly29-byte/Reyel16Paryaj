<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\PointOfSale\Enums\CashMovementType;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Http\Middleware\EnsurePosAccount;
use App\Modules\PointOfSale\Http\Middleware\EnsurePosEnabled;
use App\Modules\PointOfSale\Http\Middleware\ResolvePosOutlet;
use App\Modules\PointOfSale\Http\Requests\PosOperationRequest;
use App\Modules\PointOfSale\Models\PosAssignmentPermission;
use App\Modules\PointOfSale\Models\PosAuditEntry;
use App\Modules\PointOfSale\Models\PosCashMovement;
use App\Modules\PointOfSale\Models\PosCounterOperation;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosRegisterBlock;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Modules\PointOfSale\Services\PosCash;
use App\Modules\PointOfSale\Services\PosCashSessionService;
use App\Modules\PointOfSale\Services\PosOperationContext;
use App\Modules\PointOfSale\Services\PosOperationGate;
use App\Support\Http\ApiException;
use Closure;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/**
 * Point de passage des opérations au guichet (V2-H10, spec § 5.1, § 6.4, § 13 et § 14, choix N1 à N8). Aucune vraie
 * opération n'existe encore (V2-H11) : les tests passent par une opération de test, définie ici.
 */
class PosOperationGateTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $admin;

    private User $cashier;

    private PosOutlet $outlet;

    private PosRegister $register;

    private PosRegisterAssignment $assignment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true]);

        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->admin = User::factory()->create(['account_type' => AccountType::PosAdmin]);
        $this->cashier = User::factory()->create(['account_type' => AccountType::Cashier]);
        $this->outlet = PosOutlet::create(['code' => 'PDV-0001', 'name' => 'Delmas', 'status' => 'active', 'admin_user_id' => $this->admin->id, 'created_by' => $this->superAdmin->id]);
        $this->register = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C1', 'name' => 'Caisse 1', 'status' => 'active']);
        PosStaff::create(['user_id' => $this->cashier->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        $this->assignment = $this->assign($this->cashier, [PosOperation::Deposit, PosOperation::Withdrawal, PosOperation::View]);
        app(PosCashSessionService::class)->open($this->cashier, $this->register, 10_000);

        // Opération de test, comme les vraies routes des tâches suivantes (N8) : rien de factice dans le code livré.
        Route::middleware(['api', EnsurePosEnabled::class, 'auth:sanctum', 'active', 'mfa', EnsurePosAccount::class, ResolvePosOutlet::class, 'throttle:pos-operations', 'idempotent'])
            ->scopeBindings()
            ->post('/api/v1/pos/outlets/{outlet}/registers/{register}/_probe-deposit', function (PosOperationRequest $request, PosOutlet $outlet, PosRegister $register, PosOperationGate $gate) {
                $operation = $gate->run($request->user(), $register, PosOperation::Deposit, $request->amountMinor(), $request->currency(),
                    $request->idempotencyKey(), [], fn (PosOperationContext $c) => $this->deposit($c));

                return response()->json(['reference' => $operation->reference], 201);
            });
    }

    // ---------------------------------------------------------------- Opération acceptée

    public function test_an_accepted_operation_is_recorded_once_with_its_reference_and_audit(): void
    {
        $operation = $this->operate();

        $this->assertMatchesRegularExpression('/^POS-\d{8}-[2-9A-HJKMNP-Z]{10}$/', $operation->reference);
        $this->assertSame('cashier', $operation->acting_as);
        $this->assertSame(PosOperation::Deposit, $operation->type);
        $this->assertSame(2_500, $operation->amount_minor);

        // Le travail de l'opération a reçu la référence, la session et la caisse relues en base.
        $movement = PosCashMovement::where('type', CashMovementType::Deposit->value)->sole();
        $this->assertSame($operation->reference, $movement->reference);
        $this->assertSame($operation->session_id, $movement->session_id);

        $log = AuditLog::where('action', AuditAction::PosDeposit)->sole();
        $this->assertSame($operation->reference, $log->after['reference']);
        $this->assertSame('test', $log->after['client']);
        $this->assertSame('cashier', $log->metadata['pos']['acting_as']);
        $this->assertSame('success', $log->metadata['pos']['result']);
        $this->assertSame($operation->reference, PosAuditEntry::where('action', 'pos.deposit')->sole()->reference);
    }

    public function test_the_outlet_admin_assigned_by_the_super_admin_acts_as_cashier(): void
    {
        $register2 = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C2', 'name' => 'Caisse 2', 'status' => 'active']);
        $this->assign($this->admin, [PosOperation::Deposit], $register2);
        app(PosCashSessionService::class)->open($this->admin, $register2, 0);

        $operation = $this->operate(actor: $this->admin, register: $register2);

        $this->assertSame('cashier', $operation->acting_as);
        $this->assertSame('cashier', AuditLog::where('action', AuditAction::PosDeposit)->sole()->metadata['pos']['acting_as']);
    }

    // ---------------------------------------------------------------- Les sept conditions, dans l'ordre (N2)

    public function test_1_the_outlet_must_be_active(): void
    {
        $this->outlet->update(['status' => 'suspended']);
        $this->assertRefused('outlet_not_active');
    }

    public function test_2_the_register_must_be_active_and_not_wholly_blocked_and_this_comes_before_the_permission(): void
    {
        $this->register->update(['status' => 'inactive']);
        $this->assertRefused('register_inactive');

        $this->register->update(['status' => 'active']);
        $this->block(null);
        // Sans permission de paiement : le blocage de la caisse est vu en premier.
        $this->assertRefused('register_blocked', PosOperation::Payout);
    }

    public function test_3_the_account_must_be_active_in_this_outlet_and_assigned_to_the_register(): void
    {
        $stranger = User::factory()->create(['account_type' => AccountType::Cashier]);
        PosStaff::create(['user_id' => $stranger->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        $this->assertRefused('not_assigned', actor: $stranger);

        // Désactivé ou retiré du PDV : refusé aussitôt, même avec une session ouverte (§ 14.3).
        PosStaff::where('user_id', $this->cashier->id)->update(['status' => 'disabled']);
        $this->assertRefused('not_assigned');

        PosStaff::where('user_id', $this->cashier->id)->update(['status' => 'active']);
        $this->cashier->forceFill(['status' => 'suspended'])->save();
        $this->assertRefused('not_assigned');
    }

    public function test_4_the_operation_must_be_permitted_and_a_removed_permission_counts_at_once(): void
    {
        $this->assertRefused('operation_not_permitted', PosOperation::Bet);

        PosAssignmentPermission::where('assignment_id', $this->assignment->id)->where('operation', 'deposit')->delete();
        $this->assertRefused('operation_not_permitted');
    }

    public function test_5_the_operation_must_not_be_blocked_and_the_others_still_pass(): void
    {
        $this->block(PosOperation::Deposit);
        $this->assertRefused('operation_blocked');

        $this->assertSame(PosOperation::Withdrawal, $this->operate(PosOperation::Withdrawal, work: fn () => [])->type);
    }

    public function test_6_a_session_must_be_open_for_this_account_on_this_register(): void
    {
        $session = app(PosCash::class)->openSession($this->register, $this->cashier);
        app(PosCashSessionService::class)->close($this->cashier, $session, 10_000);

        $this->assertRefused('session_required');
    }

    public function test_7_the_amount_and_the_currency_are_checked_again(): void
    {
        $this->assertRefused('amount_invalid', amount: 0);
        $this->assertRefused('amount_invalid', amount: -5);
        $this->assertRefused('amount_invalid', amount: (int) config('pos.operations.max_amount_minor') + 1);
        $this->assertRefused('currency_not_supported', currency: 'USD');
    }

    // ---------------------------------------------------------------- Refus tracés (N6)

    public function test_a_refusal_rolls_back_the_work_and_is_audited_for_the_outlet_admin(): void
    {
        $work = function (PosOperationContext $c) {
            $this->deposit($c);

            throw new ApiException('client_refused', 'Refus de l\'opération elle-même.', 409);
        };

        $this->assertRefused('client_refused', work: $work);

        $this->assertSame(0, PosCashMovement::where('type', 'deposit')->count());
        $this->assertSame(0, PosCounterOperation::count());

        $log = AuditLog::where('action', AuditAction::PosOperationRefused)->sole();
        $this->assertSame('client_refused', $log->metadata['code']);
        $this->assertSame('deposit', $log->metadata['operation']);
        $this->assertSame(2_500, $log->metadata['amount_minor']);
        $this->assertSame('refused', $log->metadata['pos']['result']);
        $this->assertSame($this->register->id, $log->metadata['pos']['register_id']);
        $this->assertTrue(PosAuditEntry::where('action', 'pos.operation_refused')->sole()->visible_to_outlet_admin);
    }

    public function test_an_unexpected_failure_is_rolled_back_and_traced_as_failed(): void
    {
        $this->assertThrows(fn () => $this->operate(work: function (PosOperationContext $c) {
            $this->deposit($c);

            throw new RuntimeException('panne');
        }), RuntimeException::class);

        $this->assertSame(0, PosCounterOperation::count());
        $log = AuditLog::where('action', AuditAction::PosOperationRefused)->sole();
        $this->assertSame('failed', $log->metadata['pos']['result']);
        $this->assertSame('error', $log->metadata['code']);
        $this->assertStringNotContainsString('panne', json_encode($log->metadata));
    }

    // ---------------------------------------------------------------- Idempotence (N4)

    public function test_a_replay_returns_the_same_operation_without_doing_it_again(): void
    {
        $key = (string) Str::uuid();
        $calls = 0;
        $work = function (PosOperationContext $c) use (&$calls) {
            $calls++;

            return $this->deposit($c);
        };

        $first = $this->operate(key: $key, work: $work);
        $again = $this->operate(key: strtoupper($key), work: $work);

        $this->assertSame($first->id, $again->id);
        $this->assertTrue($again->replayed);
        $this->assertSame(1, $calls);
        $this->assertSame(1, PosCounterOperation::count());
        $this->assertSame(1, AuditLog::where('action', AuditAction::PosDeposit)->count());

        // Même clé, autre requête : refusé et tracé.
        $this->assertRefused('idempotency_key_reused', key: $key, amount: 9_999);
    }

    public function test_the_key_is_unique_per_cashier(): void
    {
        $key = (string) Str::uuid();
        $colleague = User::factory()->create(['account_type' => AccountType::Cashier]);
        PosStaff::create(['user_id' => $colleague->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        $register2 = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C2', 'name' => 'Caisse 2', 'status' => 'active']);
        PosAssignmentPermission::create(['assignment_id' => PosRegisterAssignment::create(['register_id' => $register2->id, 'user_id' => $colleague->id, 'assigned_by' => $this->admin->id])->id, 'operation' => 'deposit', 'granted_by' => $this->admin->id]);
        app(PosCashSessionService::class)->open($colleague, $register2, 0);

        $this->operate(key: $key);
        $this->operate(actor: $colleague, register: $register2, key: $key);

        $this->assertSame(2, PosCounterOperation::count());
    }

    // ---------------------------------------------------------------- Consultation (N5)

    public function test_consultation_needs_only_the_assignment_and_its_permission(): void
    {
        $gate = app(PosOperationGate::class);
        $session = app(PosCash::class)->openSession($this->register, $this->cashier);
        app(PosCashSessionService::class)->close($this->cashier, $session, 10_000);
        $this->outlet->update(['status' => 'suspended']);
        $this->block(null);

        // Ni session, ni PDV actif, ni caisse débloquée : la consultation passe.
        $this->assertSame($this->assignment->id, $gate->authorizeConsultation($this->cashier, $this->register)->id);

        PosAssignmentPermission::where('assignment_id', $this->assignment->id)->where('operation', 'view')->delete();
        $this->assertThrows(fn () => $gate->authorizeConsultation($this->cashier, $this->register), ApiException::class);
        $this->assertSame('view', AuditLog::where('action', AuditAction::PosOperationRefused)->sole()->metadata['operation']);

        $this->assertThrows(fn () => $gate->run($this->cashier, $this->register, PosOperation::View, 1, 'HTG', 'k', [], fn () => []), LogicException::class);
    }

    // ---------------------------------------------------------------- Requête et limite (N7)

    public function test_the_request_refuses_bad_amounts_currencies_and_server_side_fields(): void
    {
        foreach ([
            ['amount_minor' => '2500'], ['amount_minor' => 25.5], ['amount_minor' => 0], ['amount_minor' => -1],
            ['amount_minor' => (int) config('pos.operations.max_amount_minor') + 1], [],
        ] as $body) {
            $this->probe($body)->assertUnprocessable()->assertJsonValidationErrors('amount_minor', 'error.details');
        }

        $this->probe(['amount_minor' => 2_500, 'currency' => 'USD'])->assertUnprocessable()->assertJsonValidationErrors('currency', 'error.details');

        foreach (['outlet_id', 'register_id', 'cashier_id', 'session_id', 'role', 'status', 'reference'] as $field) {
            $this->probe(['amount_minor' => 2_500, $field => 1])->assertUnprocessable()->assertJsonValidationErrors($field, 'error.details');
        }

        $this->assertSame(0, PosCounterOperation::count());
        $this->probe(['amount_minor' => 2_500])->assertCreated();
        $this->assertSame(1, PosCounterOperation::count());
    }

    public function test_operations_are_rate_limited_per_account(): void
    {
        config(['pos.operations.max_per_minute' => 3]);

        foreach (range(1, 3) as $i) {
            $this->probe(['amount_minor' => 100 + $i])->assertCreated();
        }

        $this->probe(['amount_minor' => 200])->assertStatus(429);
        $this->assertSame(3, PosCounterOperation::count());
    }

    // ---------------------------------------------------------------- Journal

    public function test_the_operation_journal_never_changes(): void
    {
        $operation = $this->operate();

        $this->assertThrows(fn () => $operation->fresh()->delete(), LogicException::class);
        $this->assertThrows(fn () => $operation->fresh()->update(['amount_minor' => 1]), LogicException::class);
    }

    public function test_postgresql_guards_the_operation_journal(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Déclencheurs PostgreSQL : base PostgreSQL requise.');
        }

        $this->operate();

        // CASCADE, comme AppendOnlyTruncateTest : la table est référencée (codes de retrait, V2-H12) ; même en cascade, le
        // déclencheur refuse tout.
        foreach (['UPDATE pos_counter_operations SET amount_minor = 1', 'DELETE FROM pos_counter_operations', 'TRUNCATE pos_counter_operations CASCADE'] as $statement) {
            try {
                DB::transaction(fn () => DB::statement($statement));
                $this->fail("Accepté : {$statement}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('ajout seul', $e->getMessage());
            }
        }
    }

    // ---------------------------------------------------------------- Aides

    private function operate(
        PosOperation $operation = PosOperation::Deposit,
        ?User $actor = null,
        ?PosRegister $register = null,
        int $amount = 2_500,
        string $currency = 'HTG',
        ?string $key = null,
        ?Closure $work = null,
    ): PosCounterOperation {
        return app(PosOperationGate::class)->run($actor ?? $this->cashier, $register ?? $this->register, $operation, $amount, $currency,
            $key ?? (string) Str::uuid(), [], $work ?? fn (PosOperationContext $c) => $this->deposit($c));
    }

    private function assertRefused(
        string $code,
        PosOperation $operation = PosOperation::Deposit,
        ?User $actor = null,
        int $amount = 2_500,
        string $currency = 'HTG',
        ?string $key = null,
        ?Closure $work = null,
    ): void {
        $before = PosCounterOperation::count();

        try {
            $this->operate($operation, $actor, null, $amount, $currency, $key, $work);
            $this->fail("Opération acceptée, refus attendu : {$code}");
        } catch (ApiException $e) {
            $this->assertSame($code, $e->errorCode);
        }

        $this->assertSame($before, PosCounterOperation::count());
        $this->assertSame($code, AuditLog::where('action', AuditAction::PosOperationRefused)->latest('id')->first()->metadata['code']);
    }

    /** @return array<string, mixed> */
    private function deposit(PosOperationContext $context): array
    {
        app(PosCash::class)->record($context->session, CashMovementType::Deposit, $context->amountMinor, $context->actor, $context->reference);

        return ['client' => 'test'];
    }

    /** @param list<PosOperation> $operations */
    private function assign(User $user, array $operations, ?PosRegister $register = null): PosRegisterAssignment
    {
        $assignment = PosRegisterAssignment::create(['register_id' => ($register ?? $this->register)->id, 'user_id' => $user->id, 'assigned_by' => $this->admin->id]);

        foreach ($operations as $operation) {
            PosAssignmentPermission::create(['assignment_id' => $assignment->id, 'operation' => $operation, 'granted_by' => $this->admin->id]);
        }

        return $assignment;
    }

    private function block(?PosOperation $operation): void
    {
        PosRegisterBlock::create(['register_id' => $this->register->id, 'operation' => $operation, 'reason' => 'Contrôle',
            'blocked_by' => $this->superAdmin->id, 'blocked_at' => now()]);
    }

    /** @param array<string, mixed> $body */
    private function probe(array $body): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->actingAsVerifiedAdmin($this->cashier)->postJson(
            "/api/v1/pos/outlets/{$this->outlet->id}/registers/{$this->register->id}/_probe-deposit",
            $body, ['Idempotency-Key' => (string) Str::uuid()]);
    }
}
