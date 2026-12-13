<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Modules\PointOfSale\Services\PosAudit;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Alertes de l'Admin du PDV (spec § 2.5 et § 8, décidé le 09/12 : 7 jours, sessions oubliées au-delà de 12 h) :
 * saisie des codes bloquée, écarts de caisse, sessions laissées ouvertes. Lecture seule, Admin de ce PDV seulement.
 */
class PosAlertsApiTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $admin;

    /** @var list<User> */
    private array $cashiers = [];

    private PosOutlet $outlet;

    /** @var list<PosRegister> */
    private array $registers = [];

    private User $otherAdmin;

    private User $otherCashier;

    private PosOutlet $other;

    private PosRegister $otherRegister;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true]);

        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->admin = User::factory()->create(['account_type' => AccountType::PosAdmin]);
        $this->outlet = PosOutlet::create(['code' => 'PDV-0001', 'name' => 'Delmas', 'status' => 'active', 'admin_user_id' => $this->admin->id, 'created_by' => $this->superAdmin->id]);
        foreach ([1, 2, 3] as $i) {
            $this->registers[] = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => "C{$i}", 'name' => "Caisse {$i}", 'status' => 'active']);
            $cashier = User::factory()->create(['account_type' => AccountType::Cashier, 'name' => "Caissier {$i}"]);
            PosStaff::create(['user_id' => $cashier->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
            $this->cashiers[] = $cashier;
        }

        $this->otherAdmin = User::factory()->create(['account_type' => AccountType::PosAdmin]);
        $this->otherCashier = User::factory()->create(['account_type' => AccountType::Cashier]);
        $this->other = PosOutlet::create(['code' => 'PDV-0002', 'name' => 'Pétion-Ville', 'status' => 'active', 'admin_user_id' => $this->otherAdmin->id, 'created_by' => $this->superAdmin->id]);
        $this->otherRegister = PosRegister::create(['outlet_id' => $this->other->id, 'code' => 'C1', 'name' => 'Caisse B', 'status' => 'active']);
        PosStaff::create(['user_id' => $this->otherCashier->id, 'outlet_id' => $this->other->id, 'created_by' => $this->superAdmin->id]);
    }

    public function test_nothing_to_watch(): void
    {
        $this->alerts()->assertOk()
            ->assertExactJson([
                'data' => ['code_locks' => [], 'discrepancies' => [], 'stale_sessions' => [], 'withdrawal_approvals' => []],
                'meta' => ['count' => 0, 'days' => 7, 'stale_session_hours' => 12],
            ]);
    }

    public function test_code_locks_of_the_last_7_days_with_the_ones_still_running(): void
    {
        // Horloge figée à la seconde : l'heure de fin est comparée à la seconde près.
        $now = now()->startOfSecond();
        $this->travelTo($now->copy()->subDays(8));
        $this->lock($this->registers[0]);   // trop ancien
        $this->travelTo($now->copy()->subHours(2));
        $this->lock($this->registers[1]);   // terminé
        $this->travelTo($now);
        $this->lock($this->registers[2]);   // en cours (15 min)

        $locks = $this->alerts()->assertOk()->assertJsonPath('meta.count', 1)->json('data.code_locks');

        $this->assertSame(['C3', 'C2'], array_column(array_column($locks, 'register'), 'code'));
        $this->assertSame([true, false], array_column($locks, 'active'));
        $this->assertSame($now->copy()->addMinutes(15)->toIso8601String(), $locks[0]['until']);
    }

    public function test_cash_discrepancies_of_the_last_7_days(): void
    {
        // Écart à la fermeture il y a 2 jours : signalé.
        $closed = $this->cashSession(0, ['opened_at' => now()->subDays(2)->subHours(8), 'closed_at' => now()->subDays(2), 'close_alert' => true, 'difference_minor' => -1_500_00]);
        // Écart à la fermeture il y a 9 jours : hors période.
        $this->cashSession(1, ['opened_at' => now()->subDays(9)->subHours(8), 'closed_at' => now()->subDays(9), 'close_alert' => true, 'difference_minor' => 500_00]);
        // Session fermée sans écart : rien.
        $this->cashSession(1, ['opened_at' => now()->subDay()->subHours(8), 'closed_at' => now()->subDay()]);
        // Écart à l'ouverture, session en cours : signalé.
        $opening = $this->cashSession(2, ['opened_at' => now()->subHour(), 'opening_alert' => true, 'opening_difference_minor' => 200_00], open: true);

        $response = $this->alerts()->assertOk()->assertJsonPath('meta.count', 2);
        $items = collect($response->json('data.discrepancies'))->keyBy('session_id');

        $this->assertSame(['closing', -1_500_00, 'C1', 'Caissier 1', 'HTG'], [
            $items[(string) $closed]['moment'], $items[(string) $closed]['difference_minor'],
            $items[(string) $closed]['register']['code'], $items[(string) $closed]['cashier']['name'], $items[(string) $closed]['currency'],
        ]);
        $this->assertSame(['opening', 200_00], [$items[(string) $opening]['moment'], $items[(string) $opening]['difference_minor']]);
        $this->assertCount(2, $items);
    }

    public function test_sessions_left_open_for_more_than_12_hours(): void
    {
        $stale = $this->cashSession(0, ['opened_at' => now()->subHours(13)], open: true);
        $this->cashSession(1, ['opened_at' => now()->subHours(11)], open: true);

        $sessions = $this->alerts()->assertOk()->assertJsonPath('meta.count', 1)->json('data.stale_sessions');

        $this->assertCount(1, $sessions);
        $this->assertSame([(string) $stale, 'C1', 'Caissier 1', 13], [
            $sessions[0]['session_id'], $sessions[0]['register']['code'], $sessions[0]['cashier']['name'], $sessions[0]['hours_open'],
        ]);
    }

    public function test_the_period_and_the_delay_come_from_the_configuration(): void
    {
        config(['pos.alerts.days' => 30, 'pos.alerts.stale_session_hours' => 1]);
        $this->cashSession(0, ['opened_at' => now()->subDays(9)->subHours(8), 'closed_at' => now()->subDays(9), 'close_alert' => true, 'difference_minor' => 500_00]);
        $this->cashSession(1, ['opened_at' => now()->subHours(2)], open: true);

        $this->alerts()->assertOk()
            ->assertJsonPath('meta.days', 30)
            ->assertJsonPath('meta.stale_session_hours', 1)
            ->assertJsonPath('meta.count', 2);
    }

    public function test_only_the_admin_of_this_outlet_sees_its_alerts(): void
    {
        $this->lock($this->registers[0]);

        $this->alerts($this->cashiers[0])->assertForbidden();
        $this->alerts($this->otherAdmin)->assertNotFound();
        $this->alerts($this->superAdmin)->assertNotFound();
    }

    public function test_alerts_of_another_outlet_never_appear(): void
    {
        app(PosAudit::class)->record(AuditAction::PosWithdrawalCodesLocked, $this->other, $this->otherRegister, actor: $this->otherCashier, result: 'refused');
        DB::table('pos_cash_sessions')->insert([
            'outlet_id' => $this->other->id, 'register_id' => $this->otherRegister->id, 'cashier_id' => $this->otherCashier->id,
            'currency' => 'HTG', 'status' => 'open', 'opening_float_minor' => 0, 'opened_at' => now()->subDays(2),
            'opening_alert' => true, 'opening_difference_minor' => 100,
        ]);

        $this->alerts()->assertOk()->assertJsonPath('meta.count', 0);
        $this->alerts($this->otherAdmin, $this->other)->assertOk()->assertJsonPath('meta.count', 3);
    }

    public function test_the_super_admin_sees_every_outlet_with_alerts_most_loaded_first(): void
    {
        // PDV-0001 : 2 alertes (session oubliée + écart). PDV-0002 : 1 alerte (session oubliée).
        $this->cashSession(0, ['opened_at' => now()->subHours(13)], open: true);
        $this->cashSession(1, ['opened_at' => now()->subHour(), 'opening_alert' => true, 'opening_difference_minor' => 100_00], open: true);
        DB::table('pos_cash_sessions')->insert([
            'outlet_id' => $this->other->id, 'register_id' => $this->otherRegister->id, 'cashier_id' => $this->otherCashier->id,
            'currency' => 'HTG', 'status' => 'open', 'opening_float_minor' => 0, 'opened_at' => now()->subHours(20),
        ]);

        $response = $this->forget()->actingAsVerifiedAdmin($this->superAdmin)->getJson('/api/v1/admin/pos/alerts?poll=1')->assertOk()
            ->assertJsonPath('meta.count', 3)
            ->assertJsonPath('meta.outlets', 2)
            ->assertJsonPath('meta.days', 7);

        $this->assertSame(['PDV-0001', 'PDV-0002'], array_column(array_column($response->json('data'), 'outlet'), 'code'));
        $this->assertSame([2, 1], array_column($response->json('data'), 'count'));
    }

    public function test_the_global_view_is_read_only_and_never_shows_the_customer(): void
    {
        $this->lock($this->registers[0]);

        $lock = $this->forget()->actingAsVerifiedAdmin($this->superAdmin)->getJson('/api/v1/admin/pos/alerts')->assertOk()->json('data.0.alerts.code_locks.0');
        $this->assertTrue($lock['active']);
        $this->assertFalse($lock['can_unlock']);

        // Un PDV sans alerte n'apparaît pas.
        $this->assertCount(1, $this->forget()->actingAsVerifiedAdmin($this->superAdmin)->getJson('/api/v1/admin/pos/alerts')->json('data'));
    }

    public function test_point_of_sale_accounts_never_reach_the_global_view(): void
    {
        $this->forget()->actingAsVerifiedAdmin($this->admin)->getJson('/api/v1/admin/pos/alerts')->assertForbidden();
        $this->forget()->actingAsVerifiedAdmin($this->cashiers[0])->getJson('/api/v1/admin/pos/alerts')->assertForbidden();
    }

    // ---------------------------------------------------------------- Aides

    private function forget(): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this;
    }

    private function alerts(?User $user = null, ?PosOutlet $outlet = null): TestResponse
    {
        $this->forget();
        $outlet ??= $this->outlet;

        return $this->actingAsVerifiedAdmin($user ?? $this->admin)->getJson("/api/v1/pos/outlets/{$outlet->id}/alerts");
    }

    private function lock(PosRegister $register): void
    {
        app(PosAudit::class)->record(AuditAction::PosWithdrawalCodesLocked, $this->outlet, $register, actor: $this->cashiers[0],
            result: 'refused', metadata: ['failures' => 5, 'minutes' => 15]);
    }

    /** @param array<string, mixed> $attributes */
    private function cashSession(int $index, array $attributes, bool $open = false): int
    {
        $closed = $open ? [] : [
            'status' => 'closed', 'closed_by' => $this->cashiers[$index]->id, 'counted_minor' => 0, 'expected_minor' => 0,
            'difference_minor' => 0, 'tolerance_minor' => 0,
        ];

        return DB::table('pos_cash_sessions')->insertGetId(array_merge([
            'outlet_id' => $this->outlet->id, 'register_id' => $this->registers[$index]->id, 'cashier_id' => $this->cashiers[$index]->id,
            'currency' => 'HTG', 'status' => 'open', 'opening_float_minor' => 0, 'opened_at' => now(),
        ], $closed, $attributes));
    }
}
