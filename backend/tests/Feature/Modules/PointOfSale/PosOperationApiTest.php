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
 * Journal des opérations d'un PDV pour son Admin (V2-H21) : GET /pos/outlets/{outlet}/operations, lecture seule,
 * limité à ce PDV (aucun filtre n'en sort), refusé au caissier, 404 sur un PDV qui n'est pas le sien.
 */
class PosOperationApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $adminB;

    private User $cashier;

    private User $cashierB;

    private PosOutlet $outlet;

    private PosOutlet $outletB;

    private PosRegister $register;

    private PosRegister $registerB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true]);

        $superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->admin = User::factory()->create(['account_type' => AccountType::PosAdmin]);
        $this->adminB = User::factory()->create(['account_type' => AccountType::PosAdmin]);
        $this->cashier = User::factory()->create(['account_type' => AccountType::Cashier, 'name' => 'Jean Caissier']);
        $this->cashierB = User::factory()->create(['account_type' => AccountType::Cashier]);

        $this->outlet = PosOutlet::create(['code' => 'PDV-0001', 'name' => 'Delmas', 'status' => 'active', 'admin_user_id' => $this->admin->id, 'created_by' => $superAdmin->id]);
        $this->outletB = PosOutlet::create(['code' => 'PDV-0002', 'name' => 'Pétion-Ville', 'status' => 'active', 'admin_user_id' => $this->adminB->id, 'created_by' => $superAdmin->id]);
        $this->register = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C1', 'name' => 'Caisse 1', 'status' => 'active']);
        $this->registerB = PosRegister::create(['outlet_id' => $this->outletB->id, 'code' => 'C1', 'name' => 'Caisse 1', 'status' => 'active']);

        foreach ([[$this->cashier, $this->outlet, $this->register, $this->admin], [$this->cashierB, $this->outletB, $this->registerB, $this->adminB]] as [$user, $outlet, $register, $admin]) {
            PosStaff::create(['user_id' => $user->id, 'outlet_id' => $outlet->id, 'created_by' => $superAdmin->id]);
            PosRegisterAssignment::create(['register_id' => $register->id, 'user_id' => $user->id, 'assigned_by' => $admin->id]);
        }
    }

    public function test_the_outlet_admin_reads_only_the_operations_of_his_outlet(): void
    {
        $first = $this->operation($this->cashier, $this->register, 2_000_00);
        $this->operation($this->cashierB, $this->registerB, 5_000_00);
        $second = $this->operation($this->cashier, $this->register, 1_000_00);

        $response = $this->as($this->admin)->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.reference', $second->reference)
            ->assertJsonPath('data.1.reference', $first->reference)
            ->assertJsonPath('data.1.amount_minor', 2_000_00)
            ->assertJsonPath('data.1.cashier.name', 'Jean Caissier')
            ->assertJsonPath('data.1.register.code', 'C1')
            ->assertJsonPath('data.1.outlet.code', 'PDV-0001');

        $this->assertStringNotContainsString($first->idempotency_key, $response->getContent());
        $this->assertStringNotContainsString($first->request_fingerprint, $response->getContent());
    }

    public function test_no_filter_leaves_the_outlet(): void
    {
        $mine = $this->operation($this->cashier, $this->register, 1_000_00);
        $other = $this->operation($this->cashierB, $this->registerB, 1_000_00);

        // outlet_id n'est pas un filtre ici : ignoré, le PDV reste celui de l'URL.
        $this->assertReferences("operations?outlet_id={$this->outletB->id}", [$mine]);
        $this->assertReferences("operations?register_id={$this->registerB->id}", []);
        $this->assertReferences("operations?cashier_id={$this->cashierB->id}", []);
        $this->assertReferences('operations?reference='.urlencode($other->reference), []);
        $this->assertReferences('operations?reference='.urlencode(mb_strtolower($mine->reference)), [$mine]);
        $this->assertReferences('operations?type=deposit', [$mine]);
        $this->as($this->admin, 'operations?type=view')->assertUnprocessable();
    }

    public function test_date_filters_include_the_whole_last_day(): void
    {
        // Journées d'Haïti (DayRange, 09/12) : heures données à Port-au-Prince.
        config(['app.display_timezone' => 'America/Port-au-Prince']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-04 10:00:00', 'America/Port-au-Prince'));
        $before = $this->operation($this->cashier, $this->register, 1_000_00);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-05 23:59:00', 'America/Port-au-Prince'));
        $lastMinute = $this->operation($this->cashier, $this->register, 1_000_00);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-06 00:00:01', 'America/Port-au-Prince'));
        $this->operation($this->cashier, $this->register, 1_000_00);

        $this->assertReferences('operations?from=2026-12-05&to=2026-12-05', [$lastMinute]);
        $this->assertReferences('operations?from=2026-12-04&to=2026-12-05', [$lastMinute, $before]);
    }

    public function test_another_outlet_is_not_found_and_a_cashier_is_refused(): void
    {
        $this->operation($this->cashier, $this->register, 1_000_00);

        $this->as($this->adminB)->assertNotFound();
        $this->as($this->cashier)->assertForbidden();
        // Joueur ou équipe de la plateforme : pas d'espace PDV (V2-H03).
        $this->as(User::factory()->create())->assertNotFound();
        $this->as(User::factory()->withRole(RoleSlug::SuperAdmin)->create())->assertNotFound();
    }

    public function test_the_route_does_not_exist_while_the_module_is_off(): void
    {
        config(['pos.enabled' => false]);

        $this->as($this->admin)->assertNotFound();
    }

    private function operation(User $cashier, PosRegister $register, int $amountMinor): PosCounterOperation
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
            'type' => 'deposit',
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
            array_column($this->as($this->admin, $uri)->assertOk()->json('data'), 'reference'),
            $uri,
        );
    }

    private function as(User $user, string $uri = 'operations'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->actingAsVerifiedAdmin($user)->getJson("/api/v1/pos/outlets/{$this->outlet->id}/{$uri}");
    }
}
