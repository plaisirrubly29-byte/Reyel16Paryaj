<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\PointOfSale\Models\PosCashSession;
use App\Modules\PointOfSale\Models\PosCounterOperation;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Modules\PointOfSale\Services\PosCashSessionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Journal des opérations au guichet côté Super Admin (V2-H20) : GET /admin/pos/operations, lecture seule (pos.view),
 * filtres, aucune donnée technique interne, refusé aux comptes PDV, aux joueurs et quand le module est éteint.
 */
class AdminPosOperationApiTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $cashier;

    private User $cashier2;

    private PosOutlet $outlet;

    private PosOutlet $outlet2;

    private PosRegister $register;

    private PosRegister $register2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true]);

        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $admin = User::factory()->create(['account_type' => AccountType::PosAdmin]);
        $this->cashier = User::factory()->create(['account_type' => AccountType::Cashier, 'name' => 'Jean Caissier']);
        $this->cashier2 = User::factory()->create(['account_type' => AccountType::Cashier, 'name' => 'Paul Caissier']);

        $this->outlet = PosOutlet::create(['code' => 'PDV-0001', 'name' => 'Delmas', 'status' => 'active', 'admin_user_id' => $admin->id, 'created_by' => $this->superAdmin->id]);
        $this->outlet2 = PosOutlet::create(['code' => 'PDV-0002', 'name' => 'Pétion-Ville', 'status' => 'active', 'created_by' => $this->superAdmin->id]);
        $this->register = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C1', 'name' => 'Caisse 1', 'status' => 'active']);
        $this->register2 = PosRegister::create(['outlet_id' => $this->outlet2->id, 'code' => 'C1', 'name' => 'Caisse 1', 'status' => 'active']);

        foreach ([[$this->cashier, $this->outlet, $this->register], [$this->cashier2, $this->outlet2, $this->register2]] as [$user, $outlet, $register]) {
            PosStaff::create(['user_id' => $user->id, 'outlet_id' => $outlet->id, 'created_by' => $this->superAdmin->id]);
            PosRegisterAssignment::create(['register_id' => $register->id, 'user_id' => $user->id, 'assigned_by' => $admin->id]);
        }
    }

    public function test_the_super_admin_reads_all_operations_newest_first_without_internal_details(): void
    {
        $first = $this->operation($this->cashier, $this->register, 'deposit', 10_000_00);
        $second = $this->operation($this->cashier2, $this->register2, 'deposit', 2_500_00);

        $response = $this->superAdmin('operations')->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.reference', $second->reference)
            ->assertJsonPath('data.0.outlet.code', 'PDV-0002')
            ->assertJsonPath('data.0.cashier.name', 'Paul Caissier')
            ->assertJsonPath('data.1.reference', $first->reference)
            ->assertJsonPath('data.1.type', 'deposit')
            ->assertJsonPath('data.1.amount_minor', 10_000_00)
            ->assertJsonPath('data.1.currency', 'HTG')
            ->assertJsonPath('data.1.register.code', 'C1')
            ->assertJsonPath('data.1.outlet.name', 'Delmas')
            ->assertJsonPath('data.1.acting_as', 'cashier');

        $this->assertSame(
            ['id', 'reference', 'type', 'amount_minor', 'currency', 'outlet', 'register', 'session_id', 'cashier', 'acting_as', 'created_at'],
            array_keys($response->json('data.0')),
        );
        $this->assertStringNotContainsString($first->idempotency_key, $response->getContent());
    }

    public function test_filters_by_outlet_register_cashier_type_and_reference(): void
    {
        $delmas = $this->operation($this->cashier, $this->register, 'deposit', 1_000_00);
        $petionVille = $this->operation($this->cashier2, $this->register2, 'deposit', 2_000_00);

        $this->assertReferences("operations?outlet_id={$this->outlet->id}", [$delmas]);
        $this->assertReferences("operations?register_id={$this->register2->id}", [$petionVille]);
        $this->assertReferences("operations?cashier_id={$this->cashier2->id}", [$petionVille]);
        $this->assertReferences('operations?type=deposit', [$petionVille, $delmas]);
        $this->assertReferences('operations?type=withdrawal', []);
        // Référence telle que le caissier la lit sur le reçu, en minuscules ou avec des espaces : retrouvée.
        $this->assertReferences('operations?reference='.urlencode(' '.mb_strtolower($delmas->reference).' '), [$delmas]);
    }

    public function test_date_filters_include_the_whole_last_day(): void
    {
        // Journées d'Haïti (DayRange, 09/12) : heures données à Port-au-Prince.
        config(['app.display_timezone' => 'America/Port-au-Prince']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-04 10:00:00', 'America/Port-au-Prince'));
        $before = $this->operation($this->cashier, $this->register, 'deposit', 1_000_00);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-05 23:59:00', 'America/Port-au-Prince'));
        $lastMinute = $this->operation($this->cashier, $this->register, 'deposit', 1_000_00);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-06 00:00:01', 'America/Port-au-Prince'));
        $after = $this->operation($this->cashier, $this->register, 'deposit', 1_000_00);

        $this->assertReferences('operations?from=2026-12-05&to=2026-12-05', [$lastMinute]);
        $this->assertReferences('operations?from=2026-12-04&to=2026-12-05', [$lastMinute, $before]);
        $this->assertReferences('operations?from=2026-12-06', [$after]);
        $this->superAdmin('operations?from=2026-12-06&to=2026-12-05')->assertUnprocessable();
    }

    public function test_only_financial_operation_types_are_accepted_as_filter(): void
    {
        $this->superAdmin('operations?type=view')->assertUnprocessable();
        $this->superAdmin('operations?type=nimporte')->assertUnprocessable();
    }

    public function test_compliance_and_risk_read_but_other_roles_pos_accounts_and_players_do_not(): void
    {
        $this->operation($this->cashier, $this->register, 'deposit', 1_000_00);

        foreach ([RoleSlug::Compliance, RoleSlug::RiskFraud] as $role) {
            $this->as(User::factory()->withRole($role)->create())->assertOk()->assertJsonPath('meta.total', 1);
        }
        foreach ([RoleSlug::Finance, RoleSlug::Support, RoleSlug::Operations] as $role) {
            $this->as(User::factory()->withRole($role)->create())->assertForbidden();
        }

        // Compte PDV : limité à /pos (V2-H03) ; joueur : aucune permission d'administration.
        $this->flushAuth();
        $this->actingAsVerifiedAdmin($this->cashier)->getJson('/api/v1/admin/pos/operations')->assertForbidden();
        $this->flushAuth();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/admin/pos/operations')->assertForbidden();
    }

    public function test_the_route_does_not_exist_while_the_module_is_off(): void
    {
        config(['pos.enabled' => false]);

        $this->superAdmin('operations')->assertNotFound();
    }

    private function operation(User $cashier, PosRegister $register, string $type, int $amountMinor): PosCounterOperation
    {
        $session = PosCashSession::where('register_id', $register->id)->where('status', 'open')->first()
            ?? app(PosCashSessionService::class)->open($cashier, $register, 0);

        return PosCounterOperation::create([
            'reference' => 'POS-'.now()->format('Ymd').'-'.Str::upper(Str::random(10)),
            'outlet_id' => $register->outlet_id,
            'register_id' => $register->id,
            'session_id' => $session->id,
            'cashier_id' => $cashier->id,
            'acting_as' => 'cashier',
            'type' => $type,
            'amount_minor' => $amountMinor,
            'currency' => 'HTG',
            'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', Str::random()),
        ]);
    }

    /** @param list<PosCounterOperation> $expected dans l'ordre attendu (plus récent d'abord) */
    private function assertReferences(string $uri, array $expected): void
    {
        $this->assertSame(
            array_map(fn (PosCounterOperation $o) => $o->reference, $expected),
            array_column($this->superAdmin($uri)->assertOk()->json('data'), 'reference'),
            $uri,
        );
    }

    private function superAdmin(string $uri): TestResponse
    {
        return $this->as($this->superAdmin, $uri);
    }

    private function as(User $user, string $uri = 'operations'): TestResponse
    {
        $this->flushAuth();

        return $this->actingAsVerifiedAdmin($user)->getJson("/api/v1/admin/pos/{$uri}");
    }

    private function flushAuth(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }
}
