<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\PointOfSale\Enums\CashMovementType;
use App\Modules\PointOfSale\Models\PosCashMovement;
use App\Modules\PointOfSale\Models\PosCashSession;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosRegisterBlock;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Modules\PointOfSale\Services\PosCash;
use App\Modules\PointOfSale\Services\PosSettings;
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
 * Sessions de caisse et registre des espèces (V2-H09, spec § 2.2, § 8, § 13 « Clients et espèces », G5, A3, choix M1
 * à M8).
 */
class PosCashSessionApiTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $admin;

    private User $cashier;

    private User $colleague;

    private PosOutlet $outlet;

    private PosRegister $register;

    private PosRegister $register2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true]);

        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->admin = User::factory()->create(['account_type' => AccountType::PosAdmin]);
        $this->cashier = User::factory()->create(['account_type' => AccountType::Cashier]);
        $this->colleague = User::factory()->create(['account_type' => AccountType::Cashier]);

        $this->outlet = PosOutlet::create(['code' => 'PDV-0001', 'name' => 'Delmas', 'status' => 'active', 'admin_user_id' => $this->admin->id, 'created_by' => $this->superAdmin->id]);
        $this->register = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C1', 'name' => 'Caisse 1', 'status' => 'active']);
        $this->register2 = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C2', 'name' => 'Caisse 2', 'status' => 'active']);

        foreach ([$this->cashier, $this->colleague] as $user) {
            PosStaff::create(['user_id' => $user->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
            foreach ([$this->register, $this->register2] as $register) {
                PosRegisterAssignment::create(['register_id' => $register->id, 'user_id' => $user->id, 'assigned_by' => $this->admin->id]);
            }
        }
    }

    // ---------------------------------------------------------------- Ouverture

    public function test_a_cashier_opens_a_session_with_a_declared_float(): void
    {
        $this->pos($this->cashier, 'POST', $this->sessionUri(), [])->assertUnprocessable()->assertJsonValidationErrors('opening_float_minor', 'error.details');
        $this->pos($this->cashier, 'POST', $this->sessionUri(), ['opening_float_minor' => -1])->assertUnprocessable();

        $this->pos($this->cashier, 'POST', $this->sessionUri(), ['opening_float_minor' => 500_000])
            ->assertCreated()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.currency', 'HTG')
            ->assertJsonPath('data.opening_float_minor', 500_000)
            ->assertJsonPath('data.register.code', 'C1')
            // M3 : ni solde théorique ni écart tant que la session est ouverte.
            ->assertJsonMissingPath('data.expected_minor')
            ->assertJsonMissingPath('data.difference_minor');

        $movement = PosCashMovement::sole();
        $this->assertSame(CashMovementType::OpeningFloat, $movement->type);
        $this->assertSame(500_000, $movement->amount_minor);
        $this->assertSame('HTG', $movement->currency);

        $this->pos($this->cashier, 'GET', $this->sessionUri())->assertOk()->assertJsonPath('data.opening_float_minor', 500_000);
        $this->pos($this->cashier, 'GET', "registers/{$this->register2->id}/session")->assertOk()->assertJsonPath('data', null);

        $log = AuditLog::where('action', AuditAction::PosSessionOpened)->sole();
        $this->assertSame(500_000, $log->after['opening_float_minor']);
        $this->assertNull($log->after['previous_counted_minor']);
        $this->assertSame($this->register->id, $log->metadata['pos']['register_id']);
    }

    public function test_one_open_session_per_register_and_per_cashier(): void
    {
        $this->open($this->cashier, $this->register, 0);

        $this->pos($this->colleague, 'POST', $this->sessionUri(), ['opening_float_minor' => 0])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'register_session_open');
        $this->pos($this->cashier, 'POST', "registers/{$this->register2->id}/session", ['opening_float_minor' => 0])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'cashier_session_open');

        // Un collègue ouvre sur une autre caisse.
        $this->pos($this->colleague, 'POST', "registers/{$this->register2->id}/session", ['opening_float_minor' => 0])->assertCreated();
        // Fonds à zéro : aucun mouvement.
        $this->assertSame(0, PosCashMovement::count());
    }

    public function test_a_session_opens_only_on_an_active_outlet_and_register_assigned_to_the_cashier(): void
    {
        $other = User::factory()->create(['account_type' => AccountType::Cashier]);
        PosStaff::create(['user_id' => $other->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        $this->pos($other, 'POST', $this->sessionUri(), ['opening_float_minor' => 0])->assertForbidden()->assertJsonPath('error.code', 'not_assigned');

        $this->register->update(['status' => 'inactive']);
        $this->pos($this->cashier, 'POST', $this->sessionUri(), ['opening_float_minor' => 0])->assertStatus(409)->assertJsonPath('error.code', 'register_inactive');

        $this->register->update(['status' => 'active']);
        $this->outlet->update(['status' => 'suspended']);
        $this->pos($this->cashier, 'POST', $this->sessionUri(), ['opening_float_minor' => 0])->assertStatus(409)->assertJsonPath('error.code', 'outlet_not_active');

        // M6 : un blocage n'empêche pas d'ouvrir ; il est vérifié à chaque opération.
        $this->outlet->update(['status' => 'active']);
        PosRegisterBlock::create(['register_id' => $this->register->id, 'reason' => 'Contrôle', 'blocked_by' => $this->superAdmin->id, 'blocked_at' => now()]);
        $this->pos($this->cashier, 'POST', $this->sessionUri(), ['opening_float_minor' => 0])->assertCreated();

        $this->assertSame(1, PosCashSession::count());
    }

    public function test_the_declared_float_is_compared_with_the_previous_count(): void
    {
        $this->settings(500);
        $first = $this->open($this->cashier, $this->register, 100_000);
        $this->close($this->cashier, 100_000);

        // Écart dans la tolérance : pas d'alerte.
        $this->pos($this->colleague, 'POST', $this->sessionUri(), ['opening_float_minor' => 99_600])->assertCreated();
        $second = PosCashSession::whereKeyNot($first->id)->sole();
        $this->assertSame(100_000, $second->previous_counted_minor);
        $this->assertSame(-400, $second->opening_difference_minor);
        $this->assertFalse($second->opening_alert);
        $this->close($this->colleague, 99_600);

        // Au-delà : alerte enregistrée (M2).
        $this->pos($this->cashier, 'POST', $this->sessionUri(), ['opening_float_minor' => 90_000])->assertCreated();
        $third = PosCashSession::latest('id')->first();
        $this->assertSame(-9_600, $third->opening_difference_minor);
        $this->assertTrue($third->opening_alert);
        $this->assertTrue(AuditLog::where('action', AuditAction::PosSessionOpened)->latest('id')->first()->after['opening_alert']);
    }

    // ---------------------------------------------------------------- Fermeture

    public function test_closing_compares_the_blind_count_with_the_expected_balance(): void
    {
        $this->open($this->cashier, $this->register, 200_000);

        $this->pos($this->cashier, 'POST', "{$this->sessionUri()}/close", [])->assertUnprocessable()->assertJsonValidationErrors('counted_minor', 'error.details');
        // Un collègue ne ferme pas la session d'un autre : il n'en a pas sur cette caisse.
        $this->pos($this->colleague, 'POST', "{$this->sessionUri()}/close", ['counted_minor' => 0])->assertStatus(409)->assertJsonPath('error.code', 'session_required');

        $this->pos($this->cashier, 'POST', "{$this->sessionUri()}/close", ['counted_minor' => 199_000])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.counted_minor', 199_000)
            ->assertJsonPath('data.expected_minor', 200_000)
            ->assertJsonPath('data.difference_minor', -1_000)
            // Tolérance par défaut 0 : tout écart alerte (spec § 13).
            ->assertJsonPath('data.close_alert', true);

        $this->pos($this->cashier, 'POST', "{$this->sessionUri()}/close", ['counted_minor' => 199_000])->assertStatus(409)->assertJsonPath('error.code', 'session_required');
        $this->pos($this->cashier, 'GET', $this->sessionUri())->assertOk()->assertJsonPath('data', null);

        $log = AuditLog::where('action', AuditAction::PosSessionClosed)->sole();
        $this->assertSame(-1_000, $log->after['difference_minor']);
        $this->assertSame(0, $log->after['tolerance_minor']);
        $this->assertTrue($log->after['close_alert']);
    }

    public function test_a_difference_within_the_tolerance_raises_no_alert_and_the_tolerance_is_frozen(): void
    {
        $this->settings(2_000);
        $this->open($this->cashier, $this->register, 50_000);
        $session = $this->close($this->cashier, 51_500);

        $this->assertSame(1_500, $session->difference_minor);
        $this->assertSame(2_000, $session->tolerance_minor);
        $this->assertFalse($session->close_alert);

        // Une tolérance changée ensuite ne modifie pas la session passée (spec § 13).
        $this->settings(0, 1);
        $this->assertSame(2_000, $session->fresh()->tolerance_minor);
        $this->assertFalse($session->fresh()->close_alert);
    }

    public function test_closing_stays_possible_on_a_suspended_or_closed_outlet(): void
    {
        $this->open($this->cashier, $this->register, 0);
        $this->outlet->update(['status' => 'closed']);

        $this->pos($this->cashier, 'POST', "{$this->sessionUri()}/close", ['counted_minor' => 0])->assertOk()->assertJsonPath('data.close_alert', false);
    }

    // ---------------------------------------------------------------- Admin PDV et Super Admin

    public function test_the_outlet_admin_lists_sessions_and_reads_movements_and_balance(): void
    {
        $this->open($this->cashier, $this->register, 10_000);
        $this->close($this->cashier, 9_000);
        $this->open($this->colleague, $this->register2, 30_000);

        $this->pos($this->admin, 'GET', 'sessions')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.cashier.id', (string) $this->colleague->id);
        $this->pos($this->admin, 'GET', 'sessions?alert=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.difference_minor', -1_000);
        $this->pos($this->admin, 'GET', "sessions?status=open&register_id={$this->register2->id}")->assertJsonCount(1, 'data');

        $open = PosCashSession::where('cashier_id', $this->colleague->id)->sole();
        $this->pos($this->admin, 'GET', "sessions/{$open->id}")
            ->assertOk()
            ->assertJsonPath('data.balance_minor', 30_000)
            ->assertJsonPath('data.movements.0.type', 'opening_float')
            ->assertJsonPath('data.movements.0.amount_minor', 30_000);

        $this->pos($this->cashier, 'GET', 'sessions')->assertForbidden();
        $this->pos($this->cashier, 'GET', "sessions/{$open->id}")->assertForbidden();
    }

    public function test_session_date_filters_include_the_whole_last_day(): void
    {
        // Journées d'Haïti (DayRange, 09/12) : heures données à Port-au-Prince.
        config(['app.display_timezone' => 'America/Port-au-Prince']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-05 23:59:00', 'America/Port-au-Prince'));
        $this->open($this->cashier, $this->register, 10_000);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-06 00:00:01', 'America/Port-au-Prince'));
        $this->open($this->colleague, $this->register2, 10_000);

        // « Du 05/12 au 05/12 » : toute la journée (V2-H21), pas seulement minuit.
        $this->pos($this->admin, 'GET', 'sessions?from=2026-12-05&to=2026-12-05')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.cashier.id', (string) $this->cashier->id);
        $this->superAdmin('GET', 'sessions?to=2026-12-05')->assertOk()->assertJsonCount(1, 'data');
        $this->pos($this->admin, 'GET', 'sessions?from=2026-12-06')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_a_session_of_another_outlet_is_not_found(): void
    {
        $other = PosOutlet::create(['code' => 'PDV-0002', 'name' => 'Autre', 'status' => 'active', 'admin_user_id' => $this->admin->id, 'created_by' => $this->superAdmin->id]);
        $session = $this->open($this->cashier, $this->register, 0);

        $this->pos($this->admin, 'GET', "sessions/{$session->id}", [], $other)->assertNotFound();
        $this->pos($this->admin, 'POST', "sessions/{$session->id}/force-close", ['counted_minor' => 0, 'reason' => 'Caissier parti'], $other)->assertNotFound();
        $this->assertTrue($session->fresh()->isOpen());
    }

    public function test_the_outlet_admin_force_closes_a_session_left_open_with_a_reason(): void
    {
        $session = $this->open($this->cashier, $this->register, 40_000);
        $uri = "sessions/{$session->id}/force-close";

        $this->pos($this->admin, 'POST', $uri, ['counted_minor' => 40_000])->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.details');
        $this->pos($this->cashier, 'POST', $uri, ['counted_minor' => 40_000, 'reason' => 'Je ferme moi-même'])->assertForbidden();

        $this->pos($this->admin, 'POST', $uri, ['counted_minor' => 38_000, 'reason' => 'Caissier parti sans fermer'])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.forced', true)
            ->assertJsonPath('data.closed_by.id', (string) $this->admin->id)
            ->assertJsonPath('data.difference_minor', -2_000)
            ->assertJsonPath('data.close_alert', true);

        $this->pos($this->admin, 'POST', $uri, ['counted_minor' => 38_000, 'reason' => 'Caissier parti sans fermer'])->assertStatus(409)->assertJsonPath('error.code', 'session_closed');
        $this->assertSame('Caissier parti sans fermer', AuditLog::where('action', AuditAction::PosSessionForceClosed)->sole()->reason);
    }

    public function test_nobody_force_closes_his_own_session(): void
    {
        PosRegisterAssignment::create(['register_id' => $this->register->id, 'user_id' => $this->admin->id, 'assigned_by' => $this->superAdmin->id]);
        $session = $this->open($this->admin, $this->register, 0);

        $this->pos($this->admin, 'POST', "sessions/{$session->id}/force-close", ['counted_minor' => 0, 'reason' => 'Ma propre session'])->assertForbidden();
        $this->pos($this->admin, 'POST', "{$this->sessionUri()}/close", ['counted_minor' => 0])->assertOk();
    }

    public function test_an_outlet_admin_who_holds_a_register_counts_his_own_session_blind(): void
    {
        PosRegisterAssignment::create(['register_id' => $this->register->id, 'user_id' => $this->admin->id, 'assigned_by' => $this->superAdmin->id]);
        $own = $this->open($this->admin, $this->register, 20_000);
        $other = $this->open($this->colleague, $this->register2, 30_000);

        // Sa session ouverte : ni solde théorique ni mouvements, dans la fiche comme dans la liste (revue de sécurité, lot 2).
        $this->pos($this->admin, 'GET', "sessions/{$own->id}")
            ->assertOk()
            ->assertJsonPath('data.balance_hidden', true)
            ->assertJsonMissingPath('data.balance_minor')
            ->assertJsonMissingPath('data.movements')
            ->assertJsonPath('data.expected_minor', null);
        $this->pos($this->admin, 'GET', "sessions?register_id={$this->register->id}")->assertJsonPath('data.0.balance_hidden', true);

        // Celle d'un autre caissier reste lisible.
        $this->pos($this->admin, 'GET', "sessions/{$other->id}")
            ->assertJsonPath('data.balance_hidden', false)
            ->assertJsonPath('data.balance_minor', 30_000);

        // Une fois fermée, il voit le résultat de son comptage, comme le caissier.
        $this->close($this->admin, 19_000);
        $this->pos($this->admin, 'GET', "sessions/{$own->id}")
            ->assertJsonPath('data.balance_hidden', false)
            ->assertJsonPath('data.expected_minor', 20_000)
            ->assertJsonPath('data.difference_minor', -1_000)
            ->assertJsonPath('data.movements.0.type', 'opening_float');
    }

    public function test_the_super_admin_reads_all_sessions_and_force_closes(): void
    {
        $session = $this->open($this->cashier, $this->register, 5_000);

        $this->superAdmin('GET', "sessions?outlet_id={$this->outlet->id}")->assertOk()->assertJsonCount(1, 'data');
        $this->superAdmin('GET', "sessions/{$session->id}")->assertOk()->assertJsonPath('data.balance_minor', 5_000);
        $this->superAdmin('POST', "sessions/{$session->id}/force-close", ['counted_minor' => 5_000, 'reason' => 'PDV fermé ce soir'])
            ->assertOk()
            ->assertJsonPath('data.forced', true)
            ->assertJsonPath('data.close_alert', false);
    }

    // ---------------------------------------------------------------- M8

    public function test_an_open_session_blocks_unassignment_and_transfer_but_not_deactivation(): void
    {
        $session = $this->open($this->cashier, $this->register, 0);
        $other = PosOutlet::create(['code' => 'PDV-0002', 'name' => 'Autre', 'created_by' => $this->superAdmin->id]);

        $this->pos($this->admin, 'DELETE', "registers/{$this->register->id}/assignments/{$this->cashier->id}")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'session_open');
        // Sur une autre caisse, rien ne bloque.
        $this->pos($this->admin, 'DELETE', "registers/{$this->register2->id}/assignments/{$this->cashier->id}")->assertOk();

        $this->superAdmin('POST', "accounts/{$this->cashier->id}/transfer", ['outlet_id' => $other->id, 'reason' => 'Renfort ailleurs'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'session_open');

        // Couper l'accès reste toujours possible.
        $this->superAdmin('POST', "accounts/{$this->cashier->id}/status", ['status' => 'disabled', 'reason' => 'Départ immédiat'])->assertOk();
        $this->assertTrue($session->fresh()->isOpen());

        // Après une fermeture forcée, le transfert passe.
        $this->pos($this->admin, 'POST', "sessions/{$session->id}/force-close", ['counted_minor' => 0, 'reason' => 'Caissier parti'])->assertOk();
        $this->superAdmin('POST', "accounts/{$this->cashier->id}/transfer", ['outlet_id' => $other->id, 'reason' => 'Renfort ailleurs'])->assertOk();
    }

    // ---------------------------------------------------------------- Registre des espèces (pour V2-H10 et suivantes)

    public function test_the_cash_register_refuses_an_outflow_without_enough_cash(): void
    {
        $session = $this->open($this->cashier, $this->register, 10_000);
        $cash = app(PosCash::class);

        DB::transaction(fn () => $cash->record($session, CashMovementType::Deposit, 5_000, $this->cashier, 'DEP-1'));
        DB::transaction(fn () => $cash->record($session, CashMovementType::Withdrawal, 15_000, $this->cashier, 'WIT-1'));

        try {
            DB::transaction(fn () => $cash->record($session, CashMovementType::BearerPayout, 1, $this->cashier));
            $this->fail('Sortie acceptée sans espèces');
        } catch (ApiException $e) {
            $this->assertSame('insufficient_cash', $e->errorCode);
        }

        $this->assertSame(0, DB::transaction(fn () => $cash->balance($session)));
        $this->assertSame(-15_000, PosCashMovement::where('reference', 'WIT-1')->sole()->amount_minor);

        $this->close($this->cashier, 0);
        try {
            DB::transaction(fn () => $cash->record($session, CashMovementType::Deposit, 100, $this->cashier));
            $this->fail('Mouvement accepté sur une session fermée');
        } catch (ApiException $e) {
            $this->assertSame('session_closed', $e->errorCode);
        }
    }

    public function test_the_session_check_runs_inside_the_operation_transaction(): void
    {
        $cash = app(PosCash::class);

        try {
            DB::transaction(fn () => $cash->assertSessionOpen($this->register, $this->cashier));
            $this->fail('Opération acceptée sans session');
        } catch (ApiException $e) {
            $this->assertSame('session_required', $e->errorCode);
        }

        $session = $this->open($this->cashier, $this->register, 0);
        $this->assertSame($session->id, DB::transaction(fn () => $cash->assertSessionOpen($this->register, $this->cashier))->id);

        // Hors transaction : refusé.
        $level = DB::transactionLevel();
        for ($i = 0; $i < $level; $i++) {
            DB::rollBack();
        }
        try {
            $this->assertThrows(fn () => $cash->assertSessionOpen($this->register, $this->cashier), LogicException::class);
        } finally {
            for ($i = 0; $i < $level; $i++) {
                DB::beginTransaction();
            }
        }
    }

    public function test_sessions_and_movements_never_change_after_the_fact(): void
    {
        $session = $this->open($this->cashier, $this->register, 1_000);

        $this->assertThrows(fn () => $session->fresh()->forceFill(['opening_float_minor' => 2_000])->save(), LogicException::class);
        $this->assertThrows(fn () => $session->fresh()->delete(), LogicException::class);
        $this->assertThrows(fn () => PosCashMovement::sole()->delete(), LogicException::class);
        $this->assertThrows(fn () => PosCashMovement::sole()->update(['amount_minor' => 5]), LogicException::class);

        $closed = $this->close($this->cashier, 1_000);
        $this->assertThrows(fn () => $closed->fresh()->forceFill(['counted_minor' => 0])->save(), LogicException::class);
    }

    public function test_postgresql_guards_sessions_and_movements(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Déclencheurs et index PostgreSQL : base PostgreSQL requise.');
        }

        $session = $this->open($this->cashier, $this->register, 1_000);

        foreach ([
            ['UPDATE pos_cash_movements SET amount_minor = 5', 'ajout seul'],
            ['DELETE FROM pos_cash_movements', 'ajout seul'],
            ['TRUNCATE pos_cash_movements', 'ajout seul'],
            ['UPDATE pos_cash_sessions SET opening_float_minor = 5', 'se ferme une seule fois'],
            ['DELETE FROM pos_cash_sessions', 'se ferme une seule fois'],
        ] as [$statement, $message]) {
            try {
                DB::transaction(fn () => DB::statement($statement));
                $this->fail("Accepté : {$statement}");
            } catch (QueryException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }

        // Un mouvement de sortie positif est refusé par la contrainte de signe.
        $this->assertThrows(fn () => DB::transaction(fn () => DB::table('pos_cash_movements')->insert([
            'session_id' => $session->id, 'register_id' => $this->register->id, 'type' => 'withdrawal', 'amount_minor' => 100,
            'currency' => 'HTG', 'created_by' => $this->cashier->id,
        ])), QueryException::class);

        // Deux sessions ouvertes sur la même caisse : refusées par l'index unique, même sans passer par le service.
        $this->assertThrows(fn () => DB::transaction(fn () => DB::table('pos_cash_sessions')->insert([
            'outlet_id' => $this->outlet->id, 'register_id' => $this->register->id, 'cashier_id' => $this->colleague->id,
            'currency' => 'HTG', 'status' => 'open', 'opening_float_minor' => 0, 'opened_at' => now(),
        ])), QueryException::class);
    }

    // ---------------------------------------------------------------- Aides

    private function open(User $user, PosRegister $register, int $float): PosCashSession
    {
        $this->pos($user, 'POST', "registers/{$register->id}/session", ['opening_float_minor' => $float])->assertCreated();

        return PosCashSession::where('cashier_id', $user->id)->where('status', 'open')->sole();
    }

    private function close(User $user, int $counted): PosCashSession
    {
        $session = PosCashSession::where('cashier_id', $user->id)->where('status', 'open')->sole();
        $this->pos($user, 'POST', "registers/{$session->register_id}/session/close", ['counted_minor' => $counted])->assertOk();

        return $session->fresh();
    }

    private function settings(int $toleranceMinor, int $version = 0): void
    {
        app(PosSettings::class)->update($this->superAdmin, ['close_tolerance_minor' => $toleranceMinor], 'Tolérance de fermeture', $version);
    }

    private function sessionUri(): string
    {
        return "registers/{$this->register->id}/session";
    }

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
}
