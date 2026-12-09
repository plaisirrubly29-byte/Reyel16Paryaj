<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\PointOfSale\Enums\StaffStatus;
use App\Modules\PointOfSale\Http\Middleware\EnsurePosAccount;
use App\Modules\PointOfSale\Http\Middleware\EnsurePosEnabled;
use App\Modules\PointOfSale\Http\Middleware\ResolvePosOutlet;
use App\Modules\PointOfSale\Models\PosAuditEntry;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Modules\PointOfSale\Services\PosAudit;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use LogicException;
use Tests\TestCase;

/**
 * Isolation par PDV et audit des points de vente (V2-H04, spec § 1.1, § 7, § 10, § 13 « Rattachement » et
 * « Isolation », § 14.4 et § 14.6).
 */
class PosIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $adminA;

    private User $adminB;

    private User $cashierA;

    private PosOutlet $a1;

    private PosOutlet $a2;

    private PosOutlet $b;

    private PosRegister $registerA1;

    private PosRegister $registerB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true]);

        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->adminA = $this->account(AccountType::PosAdmin);
        $this->adminB = $this->account(AccountType::PosAdmin);
        $this->cashierA = $this->account(AccountType::Cashier);

        // L'Admin A gère deux PDV, l'Admin B un seul.
        $this->a1 = $this->outlet('PDV-A1', $this->adminA);
        $this->a2 = $this->outlet('PDV-A2', $this->adminA);
        $this->b = $this->outlet('PDV-B', $this->adminB);
        $this->registerA1 = PosRegister::create(['outlet_id' => $this->a1->id, 'code' => 'C1', 'name' => 'Caisse 1']);
        $this->registerB = PosRegister::create(['outlet_id' => $this->b->id, 'code' => 'C1', 'name' => 'Caisse 1']);
        PosStaff::create(['user_id' => $this->cashierA->id, 'outlet_id' => $this->a1->id, 'created_by' => $this->superAdmin->id]);

        // Sous-ressource d'un PDV, comme les routes des tâches suivantes : caisse cherchée dans ce PDV seulement.
        Route::middleware(['api', EnsurePosEnabled::class, 'auth:sanctum', 'active', 'mfa', EnsurePosAccount::class, ResolvePosOutlet::class])
            ->scopeBindings()
            ->get('/api/v1/pos/outlets/{outlet}/_probe-registers/{register}', fn (PosOutlet $outlet, PosRegister $register) => response()->json(['code' => $register->code]));
    }

    // ---------------------------------------------------------------- Périmètre

    public function test_an_outlet_admin_lists_only_his_outlets(): void
    {
        $this->actingAsVerifiedAdmin($this->adminA)->getJson('/api/v1/pos/outlets')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.code', 'PDV-A1')
            ->assertJsonPath('data.1.code', 'PDV-A2')
            ->assertJsonPath('data.0.role', 'pos_admin')
            ->assertJsonMissingPath('data.0.house_user_id');

        $this->getJson("/api/v1/pos/outlets/{$this->a2->id}")->assertOk()->assertJsonPath('data.code', 'PDV-A2');
    }

    public function test_a_cashier_sees_only_his_outlet(): void
    {
        $this->actingAsVerifiedAdmin($this->cashierA)->getJson('/api/v1/pos/outlets')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'PDV-A1')
            ->assertJsonPath('data.0.role', 'cashier');

        $this->getJson("/api/v1/pos/outlets/{$this->a2->id}")->assertNotFound();
        $this->getJson("/api/v1/pos/outlets/{$this->b->id}")->assertNotFound();
    }

    public function test_another_outlet_answers_exactly_like_a_missing_one_and_is_audited(): void
    {
        $this->actingAsVerifiedAdmin($this->adminA);

        $other = $this->getJson("/api/v1/pos/outlets/{$this->b->id}")->assertNotFound();
        $missing = $this->getJson('/api/v1/pos/outlets/999999')->assertNotFound();
        $this->getJson('/api/v1/pos/outlets/abc')->assertNotFound();

        // Même corps de réponse : rien ne révèle que le PDV B existe (spec § 14.4).
        $this->assertSame($missing->json('error.code'), $other->json('error.code'));
        $this->assertSame($missing->json('error.message'), $other->json('error.message'));
        $this->assertSame('not_found', $other->json('error.code'));

        // Chaque tentative est enregistrée (§ 14.6), réservée au Super Admin : rien dans l'audit des PDV.
        $denied = AuditLog::where('action', AuditAction::PosAccessDenied)->orderBy('id')->get();
        $this->assertCount(3, $denied);
        $this->assertSame((string) $this->b->id, $denied[0]->metadata['requested_outlet_id']);
        $this->assertSame($this->adminA->id, $denied[0]->actor_id);
        $this->assertSame(0, PosAuditEntry::count());
    }

    public function test_a_player_or_an_admin_gets_the_same_404_without_filling_the_audit(): void
    {
        $player = User::factory()->create();
        $staff = User::factory()->withRole(RoleSlug::SuperAdmin)->create();

        foreach ([$player, $staff] as $user) {
            $this->app['auth']->forgetGuards();
            $this->actingAsVerifiedAdmin($user);
            $this->getJson("/api/v1/pos/outlets/{$this->a1->id}/registers")->assertNotFound();
            $this->getJson('/api/v1/pos/outlets/999999')->assertNotFound();
        }

        // Revue de sécurité, lot 2 : sans cela, tout compte connecté pouvait remplir l'Audit Log.
        $this->assertSame(0, AuditLog::where('action', AuditAction::PosAccessDenied)->count());
    }

    public function test_access_is_lost_immediately(): void
    {
        $this->actingAsVerifiedAdmin($this->adminA)->getJson("/api/v1/pos/outlets/{$this->a2->id}")->assertOk();

        // Le Super Admin confie le PDV A2 à l'Admin B : l'Admin A le perd à la requête suivante (§ 1.1).
        $this->a2->update(['admin_user_id' => $this->adminB->id]);

        $this->getJson("/api/v1/pos/outlets/{$this->a2->id}")->assertNotFound();
        $this->getJson('/api/v1/pos/outlets')->assertJsonCount(1, 'data');
    }

    public function test_a_disabled_cashier_loses_his_outlet(): void
    {
        PosStaff::where('user_id', $this->cashierA->id)->update(['status' => StaffStatus::Disabled->value]);

        $this->actingAsVerifiedAdmin($this->cashierA)->getJson('/api/v1/pos/outlets')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/pos/outlets/{$this->a1->id}")->assertNotFound();
    }

    public function test_players_and_platform_admins_do_not_see_the_pos_space(): void
    {
        $this->actingAs(User::factory()->create())->withHeader('Origin', config('app.frontend_url'))
            ->getJson('/api/v1/pos/outlets')->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->actingAsVerifiedAdmin($this->superAdmin)->getJson('/api/v1/pos/outlets')->assertNotFound();
    }

    public function test_a_register_is_searched_inside_its_outlet_only(): void
    {
        $this->actingAsVerifiedAdmin($this->adminA);

        $this->getJson("/api/v1/pos/outlets/{$this->a1->id}/_probe-registers/{$this->registerA1->id}")->assertOk()->assertJsonPath('code', 'C1');
        // Caisse du PDV B demandée sous le PDV A1 : introuvable, comme une caisse inexistante.
        $this->getJson("/api/v1/pos/outlets/{$this->a1->id}/_probe-registers/{$this->registerB->id}")->assertNotFound();
        $this->getJson("/api/v1/pos/outlets/{$this->b->id}/_probe-registers/{$this->registerB->id}")->assertNotFound();
    }

    // ---------------------------------------------------------------- Audit des PDV

    public function test_the_outlet_audit_is_isolated_and_hides_super_admin_events(): void
    {
        $audit = app(PosAudit::class);
        $audit->record(AuditAction::PosAccessDenied, $this->a1, $this->registerA1, actor: $this->cashierA, result: 'refused', reference: 'R16-A1');
        $audit->record(AuditAction::PosAccessDenied, $this->a1, actor: $this->superAdmin, visibleToOutletAdmin: false);
        $audit->record(AuditAction::PosAccessDenied, $this->b, $this->registerB, actor: $this->adminB);

        $this->actingAsVerifiedAdmin($this->adminA)->getJson("/api/v1/pos/outlets/{$this->a1->id}/audit-logs")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.action', 'pos.access_denied')
            ->assertJsonPath('data.0.actor.name', $this->cashierA->name)
            ->assertJsonPath('data.0.acting_as', 'cashier')
            ->assertJsonPath('data.0.register.code', 'C1')
            ->assertJsonPath('data.0.result', 'refused')
            ->assertJsonPath('data.0.reference', 'R16-A1')
            ->assertJsonMissingPath('data.0.ip_address')
            ->assertJsonMissingPath('data.0.metadata');

        // Filtres : caisse, caissier, référence.
        $this->getJson("/api/v1/pos/outlets/{$this->a1->id}/audit-logs?register_id={$this->registerB->id}")->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/pos/outlets/{$this->a1->id}/audit-logs?actor_id={$this->cashierA->id}")->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/pos/outlets/{$this->a1->id}/audit-logs?reference=AUTRE")->assertJsonCount(0, 'data');

        // La consultation est journalisée, réservée au Super Admin : elle n'apparaît pas dans la liste.
        $this->assertSame(4, AuditLog::where('action', AuditAction::PosAuditViewed)->count());
        $this->getJson("/api/v1/pos/outlets/{$this->a1->id}/audit-logs")->assertJsonCount(1, 'data');

        // Le PDV B n'est pas le sien : 404, comme partout.
        $this->getJson("/api/v1/pos/outlets/{$this->b->id}/audit-logs")->assertNotFound();
    }

    public function test_the_outlet_audit_date_filter_includes_the_whole_last_day(): void
    {
        // Journées d'Haïti (DayRange, 09/12) : heures données à Port-au-Prince.
        config(['app.display_timezone' => 'America/Port-au-Prince']);
        $audit = app(PosAudit::class);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-05 23:59:00', 'America/Port-au-Prince'));
        $audit->record(AuditAction::PosAccessDenied, $this->a1, actor: $this->cashierA, reference: 'SOIR');
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-06 00:00:01', 'America/Port-au-Prince'));
        $audit->record(AuditAction::PosAccessDenied, $this->a1, actor: $this->cashierA, reference: 'LENDEMAIN');

        // « Du 05/12 au 05/12 » : toute la journée (V2-H21), pas seulement minuit.
        $this->actingAsVerifiedAdmin($this->adminA)->getJson("/api/v1/pos/outlets/{$this->a1->id}/audit-logs?from=2026-12-05&to=2026-12-05")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.reference', 'SOIR');
    }

    public function test_the_outlet_audit_reference_filter_ignores_case_and_spaces(): void
    {
        $audit = app(PosAudit::class);
        $audit->record(AuditAction::PosAccessDenied, $this->a1, actor: $this->cashierA, reference: 'POS-20261205-ABC123');
        $audit->record(AuditAction::PosAccessDenied, $this->a1, actor: $this->cashierA, reference: 'POS-20261205-XYZ789');

        // Référence tapée à la main depuis un reçu : même résultat que l'onglet Opérations.
        $this->actingAsVerifiedAdmin($this->adminA)->getJson("/api/v1/pos/outlets/{$this->a1->id}/audit-logs?reference=".urlencode(' pos-20261205-abc123 '))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.reference', 'POS-20261205-ABC123');
    }

    public function test_a_cashier_cannot_read_the_outlet_audit(): void
    {
        $this->actingAsVerifiedAdmin($this->cashierA)->getJson("/api/v1/pos/outlets/{$this->a1->id}/audit-logs")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'forbidden');
    }

    public function test_an_outlet_admin_on_an_assigned_register_acts_as_cashier(): void
    {
        PosRegisterAssignment::create(['register_id' => $this->registerA1->id, 'user_id' => $this->adminA->id, 'assigned_by' => $this->superAdmin->id]);

        $audit = app(PosAudit::class);
        $asCashier = $audit->record(AuditAction::PosAccessDenied, $this->a1, $this->registerA1, actor: $this->adminA);
        $asAdmin = $audit->record(AuditAction::PosAccessDenied, $this->a1, actor: $this->adminA);

        $this->assertSame('cashier', $asCashier->metadata['pos']['acting_as']);
        $this->assertSame('pos_admin', $asAdmin->metadata['pos']['acting_as']);
        $this->assertSame($this->a1->id, $asCashier->metadata['pos']['outlet_id']);
    }

    public function test_outlet_audit_entries_are_append_only(): void
    {
        app(PosAudit::class)->record(AuditAction::PosAccessDenied, $this->a1, actor: $this->adminA);
        $entry = PosAuditEntry::sole();

        // Refusé par l'application, puis (PostgreSQL) par la base elle-même (spec § 14.6).
        $this->assertThrows(fn () => $entry->update(['visible_to_outlet_admin' => false]), LogicException::class);
        $this->assertThrows(fn () => $entry->delete(), LogicException::class);

        if (DB::getDriverName() !== 'pgsql') {
            return; // Déclencheurs propres à PostgreSQL.
        }

        $this->expectException(QueryException::class);
        DB::table('pos_audit_entries')->where('id', $entry->id)->delete();
    }

    private function account(AccountType $type): User
    {
        return User::factory()->create(['account_type' => $type]);
    }

    private function outlet(string $code, User $admin): PosOutlet
    {
        return PosOutlet::create(['code' => $code, 'name' => $code, 'admin_user_id' => $admin->id, 'created_by' => $this->superAdmin->id]);
    }
}
