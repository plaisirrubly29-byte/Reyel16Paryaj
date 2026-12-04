<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Models\PosAuditEntry;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosRegisterBlock;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Modules\PointOfSale\Services\PosBlocks;
use App\Support\Http\ApiException;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\TestCase;

/**
 * Blocages d'une caisse par le Super Admin (V2-H07, spec § 1, § 6, § 13 « Blocages », choix L1 à L6).
 */
class PosRegisterBlockApiTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $admin;

    private User $cashier;

    private PosOutlet $outlet;

    private PosRegister $register;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true]);

        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->admin = User::factory()->create(['account_type' => AccountType::PosAdmin]);
        $this->cashier = User::factory()->create(['account_type' => AccountType::Cashier]);
        $this->outlet = PosOutlet::create(['code' => 'PDV-0001', 'name' => 'Delmas', 'admin_user_id' => $this->admin->id, 'created_by' => $this->superAdmin->id]);
        $this->register = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C1', 'name' => 'Caisse 1', 'status' => 'active']);
        PosStaff::create(['user_id' => $this->cashier->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        PosRegisterAssignment::create(['register_id' => $this->register->id, 'user_id' => $this->cashier->id, 'assigned_by' => $this->admin->id]);
    }

    // ---------------------------------------------------------------- Super Admin

    public function test_the_super_admin_blocks_a_whole_register_with_a_reason(): void
    {
        $this->superAdmin('POST', $this->blocksUri(), [])->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.details');

        $this->superAdmin('POST', $this->blocksUri(), ['reason' => 'Écart de caisse à vérifier'])
            ->assertCreated()
            ->assertJsonPath('data.scope', 'register')
            ->assertJsonPath('data.operation', null)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.reason', 'Écart de caisse à vérifier')
            ->assertJsonPath('data.blocked_by.id', (string) $this->superAdmin->id);

        $log = AuditLog::where('action', AuditAction::PosRegisterBlocked)->sole();
        $this->assertSame('Écart de caisse à vérifier', $log->reason);
        $this->assertSame(['operation' => 'register'], $log->after);
        // L5 : l'entrée n'apparaît pas dans l'audit lu par l'Admin PDV.
        $this->assertFalse(PosAuditEntry::where('action', 'pos.register_blocked')->sole()->visible_to_outlet_admin);
    }

    public function test_any_combination_of_financial_operations_can_be_blocked_but_never_the_consultation(): void
    {
        foreach (['payout', 'cancel'] as $operation) {
            $this->superAdmin('POST', $this->blocksUri(), ['operation' => $operation, 'reason' => 'Contrôle des paiements'])
                ->assertCreated()
                ->assertJsonPath('data.scope', 'operation')
                ->assertJsonPath('data.operation', $operation);
        }

        $this->superAdmin('POST', $this->blocksUri(), ['operation' => 'view', 'reason' => 'Contrôle des paiements'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('operation', 'error.details');
        $this->superAdmin('POST', $this->blocksUri(), ['operation' => 'jackpot', 'reason' => 'Contrôle des paiements'])
            ->assertUnprocessable();

        $this->assertSame(2, PosRegisterBlock::active()->count());
    }

    public function test_the_same_block_cannot_be_set_twice(): void
    {
        $this->superAdmin('POST', $this->blocksUri(), ['operation' => 'deposit', 'reason' => 'Contrôle des dépôts'])->assertCreated();
        $this->superAdmin('POST', $this->blocksUri(), ['operation' => 'deposit', 'reason' => 'Contrôle des dépôts'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'already_blocked');

        $this->superAdmin('POST', $this->blocksUri(), ['reason' => 'Caisse entière'])->assertCreated();
        $this->superAdmin('POST', $this->blocksUri(), ['reason' => 'Caisse entière'])->assertStatus(409);

        $this->assertSame(2, PosRegisterBlock::count());
    }

    public function test_lifting_restores_only_what_it_should_and_keeps_the_history(): void
    {
        $whole = $this->block(null);
        $payout = $this->block(PosOperation::Payout);

        $this->superAdmin('POST', $this->blocksUri()."/{$whole->id}/lift", [])->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.details');
        $this->superAdmin('POST', $this->blocksUri()."/{$whole->id}/lift", ['reason' => 'Écart expliqué'])
            ->assertOk()
            ->assertJsonPath('data.status', 'lifted')
            ->assertJsonPath('data.lift_reason', 'Écart expliqué')
            ->assertJsonPath('data.lifted_by.id', (string) $this->superAdmin->id);
        $this->superAdmin('POST', $this->blocksUri()."/{$whole->id}/lift", ['reason' => 'Écart expliqué'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'already_lifted');

        // Le blocage du paiement des gains reste en place (L4).
        $this->assertTrue($payout->fresh()->isActive());
        $this->assertOperation(PosOperation::Deposit, null);
        $this->assertOperation(PosOperation::Payout, 'operation_blocked');

        // Historique complet : rien n'est supprimé, et la caisse peut être rebloquée.
        $this->superAdmin('GET', $this->blocksUri())->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.status', 'lifted');
        $this->superAdmin('POST', $this->blocksUri(), ['reason' => 'Nouvel écart'])->assertCreated();
        $this->assertSame(3, PosRegisterBlock::count());
        $this->assertSame('Écart expliqué', AuditLog::where('action', AuditAction::PosRegisterUnblocked)->sole()->reason);
    }

    public function test_a_block_is_searched_inside_its_register_and_outlet(): void
    {
        $other = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C2', 'name' => 'Caisse 2']);
        $block = $this->block(null);

        $this->superAdmin('POST', "outlets/{$this->outlet->id}/registers/{$other->id}/blocks/{$block->id}/lift", ['reason' => 'Mauvaise caisse'])->assertNotFound();
        $this->superAdmin('POST', 'outlets/'.PosOutlet::create(['code' => 'PDV-0002', 'name' => 'Autre', 'created_by' => $this->superAdmin->id])->id."/registers/{$this->register->id}/blocks", ['reason' => 'Mauvais PDV'])->assertNotFound();

        $this->assertTrue($block->fresh()->isActive());
    }

    public function test_a_closed_outlet_no_longer_changes_but_a_suspended_one_is_still_blocked(): void
    {
        $this->outlet->update(['status' => 'suspended']);
        $block = $this->superAdmin('POST', $this->blocksUri(), ['reason' => 'Suspension en cours'])->assertCreated()->json('data.id');

        $this->outlet->update(['status' => 'closed']);
        $this->superAdmin('POST', $this->blocksUri(), ['operation' => 'bet', 'reason' => 'Fermeture'])->assertStatus(409)->assertJsonPath('error.code', 'outlet_closed');
        $this->superAdmin('POST', $this->blocksUri()."/{$block}/lift", ['reason' => 'Fermeture'])->assertStatus(409);
        $this->superAdmin('GET', $this->blocksUri())->assertOk()->assertJsonCount(1, 'data');
    }

    // ---------------------------------------------------------------- Admin PDV et caissier

    public function test_the_outlet_admin_sees_current_blocks_without_the_reason_and_cannot_lift_them(): void
    {
        $block = $this->block(PosOperation::Withdrawal);
        $lifted = $this->block(null);
        $lifted->forceFill(['lifted_by' => $this->superAdmin->id, 'lifted_at' => now(), 'lift_reason' => 'Levé'])->save();

        $this->pos($this->admin, 'GET', 'blocks')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $block->id)
            ->assertJsonPath('data.0.register.code', 'C1')
            ->assertJsonPath('data.0.operation', 'withdrawal')
            ->assertJsonMissingPath('data.0.reason')
            ->assertJsonMissingPath('data.0.blocked_by');

        $this->pos($this->cashier, 'GET', 'blocks')->assertForbidden();

        // Les routes du Super Admin restent fermées aux comptes PDV (V2-H03).
        $this->flushAuth();
        $this->actingAsVerifiedAdmin($this->admin)
            ->postJson("/api/v1/admin/pos/{$this->blocksUri()}/{$block->id}/lift", ['reason' => 'Je débloque'], $this->key())
            ->assertForbidden();
        $this->assertTrue($block->fresh()->isActive());
    }

    public function test_my_registers_show_the_current_blocks(): void
    {
        $this->block(PosOperation::Bet);
        $this->block(PosOperation::Deposit);

        $this->pos($this->cashier, 'GET', 'my-registers')
            ->assertOk()
            ->assertJsonPath('data.0.blocked', ['register' => false, 'operations' => ['bet', 'deposit']]);

        $this->block(null);
        $this->pos($this->cashier, 'GET', 'my-registers')->assertJsonPath('data.0.blocked.register', true);
    }

    // ---------------------------------------------------------------- Vérification pour V2-H10

    public function test_the_check_refuses_blocked_operations_and_never_the_consultation(): void
    {
        $this->assertOperation(PosOperation::Bet, null);

        $this->block(PosOperation::Bet);
        $this->assertOperation(PosOperation::Bet, 'operation_blocked');
        $this->assertOperation(PosOperation::Deposit, null);

        $this->block(null);
        $this->assertOperation(PosOperation::Deposit, 'register_blocked');
        $this->assertOperation(PosOperation::Bet, 'register_blocked');
        $this->assertOperation(PosOperation::View, null);
    }

    public function test_the_check_runs_only_inside_the_operation_transaction(): void
    {
        $this->expectException(LogicException::class);

        // RefreshDatabase ouvre déjà une transaction : on la referme le temps de l'appel.
        $level = DB::transactionLevel();
        for ($i = 0; $i < $level; $i++) {
            DB::rollBack();
        }

        try {
            app(PosBlocks::class)->assertOperationAllowed($this->register, PosOperation::Bet);
        } finally {
            for ($i = 0; $i < $level; $i++) {
                DB::beginTransaction();
            }
        }
    }

    public function test_a_block_is_never_deleted_nor_changed_after_its_lift(): void
    {
        $block = $this->block(null);

        $this->assertThrows(fn () => $block->delete(), LogicException::class);
        $this->assertThrows(fn () => $block->update(['reason' => 'Autre motif']), LogicException::class);

        $this->assertSame('Contrôle', $block->fresh()->reason);

        // Relu en base : la tentative refusée a laissé le modèle en mémoire modifié.
        $block->fresh()->forceFill(['lifted_by' => $this->superAdmin->id, 'lifted_at' => now(), 'lift_reason' => 'Levé'])->save();
        $this->assertThrows(fn () => $block->fresh()->forceFill(['lift_reason' => 'Changé'])->save(), LogicException::class);
    }

    public function test_postgresql_guards_blocks_and_the_check_locks_the_register(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Déclencheurs et verrous PostgreSQL : base PostgreSQL requise.');
        }

        $block = $this->block(null);

        foreach ([
            "UPDATE pos_register_blocks SET reason = 'modifié'",
            'DELETE FROM pos_register_blocks',
            'TRUNCATE pos_register_blocks',
        ] as $statement) {
            try {
                DB::transaction(fn () => DB::statement($statement));
                $this->fail("Accepté : {$statement}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('se lève une seule fois', $e->getMessage());
            }
        }

        // Deux blocages actifs identiques : refusés par l'index unique, même sans passer par le service.
        $this->assertThrows(fn () => DB::transaction(fn () => DB::table('pos_register_blocks')->insert([
            'register_id' => $this->register->id, 'reason' => 'Doublon', 'blocked_by' => $this->superAdmin->id,
        ])), QueryException::class);

        // La vérification verrouille la ligne de la caisse (§ 6.4).
        DB::enableQueryLog();
        DB::transaction(fn () => $this->assertThrows(
            fn () => app(PosBlocks::class)->assertOperationAllowed($this->register, PosOperation::Bet), ApiException::class));
        $this->assertTrue(collect(DB::getQueryLog())->contains(fn ($q) => str_contains($q['query'], 'pos_registers') && str_contains($q['query'], 'for update')));
        $this->assertTrue($block->fresh()->isActive());
    }

    // ---------------------------------------------------------------- Aides

    private function assertOperation(PosOperation $operation, ?string $expectedError): void
    {
        try {
            DB::transaction(fn () => app(PosBlocks::class)->assertOperationAllowed($this->register, $operation));
            $this->assertNull($expectedError, "{$operation->value} aurait dû être refusée ({$expectedError})");
        } catch (ApiException $e) {
            $this->assertSame($expectedError, $e->errorCode, "{$operation->value} : refus inattendu");
        }
    }

    private function block(?PosOperation $operation): PosRegisterBlock
    {
        return PosRegisterBlock::create([
            'register_id' => $this->register->id, 'operation' => $operation, 'reason' => 'Contrôle',
            'blocked_by' => $this->superAdmin->id, 'blocked_at' => now(),
        ]);
    }

    private function blocksUri(): string
    {
        return "outlets/{$this->outlet->id}/registers/{$this->register->id}/blocks";
    }

    /** @param array<string, mixed> $data */
    private function superAdmin(string $method, string $uri, array $data = []): TestResponse
    {
        $this->flushAuth();

        return $this->actingAsVerifiedAdmin($this->superAdmin)->json($method, "/api/v1/admin/pos/{$uri}", $data, $this->key());
    }

    /** @param array<string, mixed> $data */
    private function pos(User $user, string $method, string $uri, array $data = []): TestResponse
    {
        $this->flushAuth();

        return $this->actingAsVerifiedAdmin($user)->json($method, "/api/v1/pos/outlets/{$this->outlet->id}/{$uri}", $data, $this->key());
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
}
