<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\PointOfSale\Models\PosAuditEntry;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Modules\PointOfSale\Services\PosAudit;
use App\Modules\PointOfSale\Services\PosStatisticsExport;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Statistiques des PDV (V2-H19, 1re partie, spec § 9) : catégories distinctes, une devise par total, journées d'Haïti,
 * refus et écarts à part, parc, accès (Super Admin pour tous les PDV, Admin de ce PDV pour le sien).
 */
class PosStatisticsApiTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $admin;

    private User $cashier;

    private PosOutlet $outlet;

    private PosRegister $c1;

    private PosRegister $c2;

    private User $otherAdmin;

    private User $otherCashier;

    private PosOutlet $other;

    private PosRegister $otherRegister;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true, 'app.display_timezone' => 'America/Port-au-Prince']);
        // Mercredi 10/12/2026, 12:00 UTC (07:00 en Haïti).
        $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'UTC'));

        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->admin = User::factory()->create(['account_type' => AccountType::PosAdmin]);
        $this->cashier = User::factory()->create(['account_type' => AccountType::Cashier]);
        $this->outlet = PosOutlet::create(['code' => 'PDV-0001', 'name' => 'Delmas', 'status' => 'active', 'admin_user_id' => $this->admin->id, 'created_by' => $this->superAdmin->id]);
        $this->c1 = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C1', 'name' => 'Caisse 1', 'status' => 'active']);
        $this->c2 = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => 'C2', 'name' => 'Caisse 2', 'status' => 'inactive']);
        PosStaff::create(['user_id' => $this->cashier->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);

        $this->otherAdmin = User::factory()->create(['account_type' => AccountType::PosAdmin]);
        $this->otherCashier = User::factory()->create(['account_type' => AccountType::Cashier, 'status' => 'suspended']);
        $this->other = PosOutlet::create(['code' => 'PDV-0002', 'name' => 'Pétion-Ville', 'status' => 'suspended', 'admin_user_id' => $this->otherAdmin->id, 'created_by' => $this->superAdmin->id]);
        $this->otherRegister = PosRegister::create(['outlet_id' => $this->other->id, 'code' => 'C1', 'name' => 'Caisse B', 'status' => 'active']);
        PosStaff::create(['user_id' => $this->otherCashier->id, 'outlet_id' => $this->other->id, 'created_by' => $this->superAdmin->id]);
    }

    public function test_all_outlets_by_category_with_one_row_per_outlet(): void
    {
        $this->operation($this->c1, 'deposit', 1_000_00, '2026-12-10 11:00:00');
        $this->operation($this->c1, 'deposit', 500_00, '2026-12-10 11:30:00');
        $this->operation($this->otherRegister, 'deposit', 2_000_00, '2026-12-10 11:45:00');
        $this->operation($this->c1, 'deposit', 9_999_00, '2026-12-09 11:00:00'); // hier : hors « aujourd'hui »
        DB::table('pos_register_blocks')->insert([
            'register_id' => $this->otherRegister->id, 'operation' => null, 'reason' => 'Contrôle', 'blocked_by' => $this->superAdmin->id, 'blocked_at' => now(),
        ]);

        $data = $this->global('?period=today')->assertOk()->json('data');

        $this->assertSame(['preset' => 'today', 'from' => '2026-12-10', 'to' => '2026-12-10', 'days' => 1, 'timezone' => 'America/Port-au-Prince'], $data['period']);
        $this->assertSame(['inactive' => 0, 'active' => 1, 'suspended' => 1, 'closed' => 0], $data['park']['outlets']);
        $this->assertSame(['inactive' => 1, 'active' => 2, 'blocked' => 1], $data['park']['registers']);
        $this->assertSame(['active' => 1, 'total' => 2], $data['park']['cashiers']);

        $this->assertSame([['currency' => 'HTG', 'count' => 3, 'amount_minor' => 3_500_00]], $data['totals']['deposit']);
        foreach (['withdrawal', 'bet', 'payout', 'cancel'] as $category) {
            $this->assertSame([], $data['totals'][$category], $category);
        }

        $this->assertSame(['PDV-0001', 'PDV-0002'], array_column(array_column($data['rows'], 'outlet'), 'code'));
        $this->assertSame([['currency' => 'HTG', 'count' => 2, 'amount_minor' => 1_500_00]], $data['rows'][0]['totals']['deposit']);
        $this->assertSame([['currency' => 'HTG', 'count' => 1, 'amount_minor' => 2_000_00]], $data['rows'][1]['totals']['deposit']);
    }

    public function test_a_day_is_a_day_in_haiti(): void
    {
        // Le 05/12 à 21:00 en Haïti = le 06/12 à 02:00 UTC.
        $this->operation($this->c1, 'deposit', 700_00, '2026-12-06 02:00:00');

        $day5 = $this->global('?period=custom&from=2026-12-05&to=2026-12-05')->assertOk()->json('data.totals.deposit');
        $day6 = $this->global('?period=custom&from=2026-12-06&to=2026-12-06')->assertOk()->json('data.totals.deposit');

        $this->assertSame([['currency' => 'HTG', 'count' => 1, 'amount_minor' => 700_00]], $day5);
        $this->assertSame([], $day6);

        // Même journée dans la liste des opérations de l'Admin PDV (filtre « du … au … », DayRange).
        $listed = $this->outletGet('operations?from=2026-12-05&to=2026-12-05')->assertOk()->json('data');
        $this->assertCount(1, $listed);
        $this->assertSame([], $this->outletGet('operations?from=2026-12-06&to=2026-12-06')->assertOk()->json('data'));
    }

    public function test_two_currencies_are_never_added_together(): void
    {
        $this->operation($this->c1, 'deposit', 1_000_00, '2026-12-10 11:00:00');
        $this->operation($this->c1, 'deposit', 50_00, '2026-12-10 11:10:00', 'USD');

        $this->assertSame([
            ['currency' => 'HTG', 'count' => 1, 'amount_minor' => 1_000_00],
            ['currency' => 'USD', 'count' => 1, 'amount_minor' => 50_00],
        ], $this->global('?period=today')->assertOk()->json('data.totals.deposit'));
    }

    public function test_refusals_and_cash_discrepancies_are_counted_apart(): void
    {
        $this->operation($this->c1, 'deposit', 1_000_00, '2026-12-10 11:00:00');
        app(PosAudit::class)->record(AuditAction::PosOperationRefused, $this->outlet, $this->c1, actor: $this->cashier, result: 'refused', metadata: ['operation' => 'deposit']);
        app(PosAudit::class)->record(AuditAction::PosOperationRefused, $this->outlet, $this->c1, actor: $this->cashier, result: 'refused', metadata: ['operation' => 'deposit']);
        // Une session avec un écart à l'ouverture et un écart à la fermeture, aujourd'hui : 2 écarts.
        $this->cashSession($this->c1, ['opened_at' => '2026-12-10 09:00:00', 'opening_alert' => true, 'opening_difference_minor' => 100_00,
            'status' => 'closed', 'closed_at' => '2026-12-10 11:50:00', 'close_alert' => true, 'closed_by' => $this->cashier->id,
            'counted_minor' => 0, 'expected_minor' => 100_00, 'difference_minor' => -100_00, 'tolerance_minor' => 0]);

        $data = $this->global('?period=today')->assertOk()->json('data');
        $this->assertSame(2, $data['refused']);
        $this->assertSame(2, $data['discrepancies']);
        $this->assertSame(1, $data['totals']['deposit'][0]['count']);

        $outlet = $this->outletGet('statistics?period=today')->assertOk()->json('data');
        $this->assertSame(2, $outlet['refused']);
        $this->assertSame(2, $outlet['discrepancies']);
        $this->assertSame([2, 0], array_column($outlet['rows'], 'refused'));
    }

    public function test_the_outlet_admin_sees_his_outlet_by_register_and_nothing_else(): void
    {
        $this->operation($this->c1, 'deposit', 1_000_00, '2026-12-10 11:00:00');
        $this->operation($this->otherRegister, 'deposit', 2_000_00, '2026-12-10 11:00:00');

        $data = $this->outletGet('statistics?period=7d')->assertOk()->json('data');

        $this->assertSame('7d', $data['period']['preset']);
        $this->assertSame(['inactive' => 1, 'active' => 1, 'blocked' => 0], $data['park']['registers']);
        $this->assertSame(['active' => 1, 'total' => 1], $data['park']['cashiers']);
        $this->assertArrayNotHasKey('outlets', $data['park']);
        $this->assertSame([['currency' => 'HTG', 'count' => 1, 'amount_minor' => 1_000_00]], $data['totals']['deposit']);
        $this->assertSame(['C1', 'C2'], array_column(array_column($data['rows'], 'register'), 'code'));
        $this->assertSame([], $data['rows'][1]['totals']['deposit']);
    }

    public function test_a_cashier_removed_from_the_outlet_is_not_counted_as_active(): void
    {
        // Compte toujours actif, mais rattachement au PDV désactivé : il ne travaille plus ici.
        PosStaff::where('user_id', $this->cashier->id)->update(['status' => 'disabled']);

        $this->assertSame(['active' => 0, 'total' => 1], $this->outletGet('statistics?period=today')->assertOk()->json('data.park.cashiers'));
        $this->assertSame(['active' => 0, 'total' => 2], $this->global('?period=today')->assertOk()->json('data.park.cashiers'));
    }

    public function test_access(): void
    {
        $this->outletGet('statistics', $this->cashier)->assertForbidden();
        $this->outletGet('statistics', $this->otherAdmin)->assertNotFound();
        $this->outletGet('statistics', $this->superAdmin)->assertNotFound();
        $this->global('', $this->admin)->assertForbidden();
    }

    public function test_the_period_is_checked(): void
    {
        $this->global('?period=week')->assertUnprocessable();
        $this->global('?period=custom&from=2026-12-05')->assertUnprocessable();
        $this->global('?period=custom&from=2025-01-01&to=2026-12-05')->assertUnprocessable();
        $this->outletGet('statistics?period=custom&from=2026-12-06&to=2026-12-05')->assertUnprocessable();
    }

    public function test_the_outlet_admin_exports_the_numbers_of_the_screen_as_an_excel_workbook(): void
    {
        $this->operation($this->c1, 'deposit', 1_000_00, '2026-12-10 11:00:00');
        $this->operation($this->c1, 'deposit', 500_00, '2026-12-10 11:30:00');
        app(PosAudit::class)->record(AuditAction::PosOperationRefused, $this->outlet, $this->c1, actor: $this->cashier, result: 'refused');

        $response = $this->outletPost('statistics/export', ['period' => 'today'])->assertOk();
        $this->assertSame(PosStatisticsExport::MIME, $response->headers->get('Content-Type'));
        $this->assertStringContainsString('statistiques-PDV-0001-20261210-20261210.xlsx', (string) $response->headers->get('Content-Disposition'));

        $rows = $this->workbook($response);
        $this->assertSame(['Période', 'du 10/12/2026 au 10/12/2026 (heure d\'Haïti)'], $rows[1]);
        $this->assertSame(['Caisse', 'Nom', 'État', 'Devise', 'Dépôts (nombre)', 'Dépôts (montant)'], array_slice($rows[4], 0, 6));
        $this->assertSame(['Opérations refusées', 'Écarts de caisse'], array_slice($rows[4], -2));
        // C1 : 2 dépôts, 1 500,00 HTG (un vrai nombre), 1 refus. C2 : rien. Puis le total.
        $this->assertSame(['C1', 'Caisse 1', 'Active', 'HTG', 2, 1500.0], array_slice($rows[5], 0, 6));
        $this->assertSame(1, $rows[5][count($rows[5]) - 2]);
        $this->assertSame(['C2', 'Caisse 2', 'Inactive', 'HTG', 0, 0.0], array_slice($rows[6], 0, 6));
        $this->assertSame(['Total', '', '', 'HTG', 2, 1500.0], array_slice($rows[7], 0, 6));
        // Lignes 1 et 2 : période et date ; 3 vide ; 4 en-tête ; 5 et 6 les caisses ; 7 le total.
        $this->assertSame([1, 2, 4, 5, 6, 7], array_keys($rows));

        $log = AuditLog::where('action', AuditAction::PosStatisticsExported)->sole();
        $this->assertSame([$this->admin->id, 'outlet', 'today', 'xlsx'], [$log->actor_id, $log->metadata['scope'], $log->metadata['period']['preset'], $log->metadata['format']]);
        $this->assertSame(1, PosAuditEntry::where('action', AuditAction::PosStatisticsExported->value)->where('outlet_id', $this->outlet->id)->count());
    }

    public function test_the_super_admin_exports_every_outlet(): void
    {
        $this->operation($this->c1, 'deposit', 1_000_00, '2026-12-10 11:00:00');
        $this->operation($this->otherRegister, 'deposit', 2_000_00, '2026-12-10 11:00:00');

        $response = $this->forget()->actingAsVerifiedAdmin($this->superAdmin)->postJson('/api/v1/admin/pos/statistics/export', ['period' => 'today'])->assertOk();
        $this->assertStringContainsString('statistiques-tous-les-pdv-20261210-20261210.xlsx', (string) $response->headers->get('Content-Disposition'));
        $rows = $this->workbook($response);

        $this->assertSame('Point de vente', $rows[4][0]);
        $this->assertSame(['PDV-0001', 'Delmas', 'Ouvert', 'HTG', 1, 1000.0], array_slice($rows[5], 0, 6));
        $this->assertSame(['PDV-0002', 'Pétion-Ville', 'Suspendu', 'HTG', 1, 2000.0], array_slice($rows[6], 0, 6));
        $this->assertSame(['Total', '', '', 'HTG', 2, 3000.0], array_slice($rows[7], 0, 6));
        $this->assertSame('all', AuditLog::where('action', AuditAction::PosStatisticsExported)->sole()->metadata['scope']);
    }

    public function test_a_name_that_looks_like_a_formula_stays_plain_text(): void
    {
        $this->c1->update(['name' => '=HYPERLINK("http://exemple.test","clic")']);
        $this->c2->update(['name' => '-1+1 <b>&</b>']);

        $response = $this->outletPost('statistics/export', ['period' => 'today'])->assertOk();
        $rows = $this->workbook($response);

        // Des chaînes, jamais des formules : le classeur ne contient aucune cellule de formule.
        $this->assertSame('=HYPERLINK("http://exemple.test","clic")', $rows[5][1]);
        $this->assertSame('-1+1 <b>&</b>', $rows[6][1]);
        $this->assertStringNotContainsString('<f>', $this->sheetXml($response));
    }

    public function test_an_invisible_control_character_never_breaks_the_workbook(): void
    {
        // Interdits en XML 1.0 : Excel refuserait le classeur. Ils sont retirés, le reste du nom est gardé.
        $this->c1->update(['name' => "Caisse\x01 A\x0B"]);

        $response = $this->outletPost('statistics/export', ['period' => 'today'])->assertOk();

        $this->assertNotFalse(simplexml_load_string($this->sheetXml($response)));
        $this->assertSame('Caisse A', $this->workbook($response)[5][1]);
    }

    public function test_the_export_follows_the_same_access_and_period_rules(): void
    {
        $this->outletPost('statistics/export', ['period' => 'today'], $this->cashier)->assertForbidden();
        $this->outletPost('statistics/export', ['period' => 'today'], $this->otherAdmin)->assertNotFound();
        $this->forget()->actingAsVerifiedAdmin($this->admin)->postJson('/api/v1/admin/pos/statistics/export', ['period' => 'today'])->assertForbidden();
        $this->outletPost('statistics/export', ['period' => 'week'])->assertUnprocessable();
        $this->assertSame(0, AuditLog::where('action', AuditAction::PosStatisticsExported)->count());
    }

    // ---------------------------------------------------------------- Aides

    private function global(string $query, ?User $user = null): TestResponse
    {
        $this->forget();

        return $this->actingAsVerifiedAdmin($user ?? $this->superAdmin)->getJson("/api/v1/admin/pos/statistics{$query}");
    }

    private function outletGet(string $uri, ?User $user = null): TestResponse
    {
        $this->forget();

        return $this->actingAsVerifiedAdmin($user ?? $this->admin)->getJson("/api/v1/pos/outlets/{$this->outlet->id}/{$uri}");
    }

    private function forget(): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this;
    }

    private function sheetXml(TestResponse $response): string
    {
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        return $xml;
    }

    /**
     * Cellules du classeur exporté, ligne par ligne (numéro de ligne Excel) : texte (chaîne) ou nombre (int ou float).
     *
     * @return array<int, list<string|int|float>>
     */
    private function workbook(TestResponse $response): array
    {
        $sheet = simplexml_load_string($this->sheetXml($response));
        $rows = [];
        foreach ($sheet->sheetData->row as $row) {
            $cells = [];
            foreach ($row->c as $c) {
                $cells[] = (string) $c['t'] === 'inlineStr'
                    ? (string) $c->is->t
                    : (str_contains((string) $c->v, '.') ? (float) (string) $c->v : (int) (string) $c->v);
            }
            $rows[(int) $row['r']] = $cells;
        }

        return array_filter($rows, fn (array $cells) => $cells !== []);
    }

    /** @param array<string, mixed> $body */
    private function outletPost(string $uri, array $body, ?User $user = null): TestResponse
    {
        return $this->forget()->actingAsVerifiedAdmin($user ?? $this->admin)->postJson("/api/v1/pos/outlets/{$this->outlet->id}/{$uri}", $body);
    }

    /** Opération réussie au guichet, à une heure UTC donnée. */
    private function operation(PosRegister $register, string $type, int $amount, string $atUtc, string $currency = 'HTG'): void
    {
        $cashier = $register->outlet_id === $this->outlet->id ? $this->cashier : $this->otherCashier;
        $session = DB::table('pos_cash_sessions')->where('register_id', $register->id)->value('id')
            ?? $this->cashSession($register, ['opened_at' => '2026-12-01 09:00:00']);

        DB::table('pos_counter_operations')->insert([
            'reference' => 'POS-'.Str::upper(Str::random(20)), 'outlet_id' => $register->outlet_id, 'register_id' => $register->id,
            'session_id' => $session, 'cashier_id' => $cashier->id, 'acting_as' => 'cashier', 'type' => $type,
            'amount_minor' => $amount, 'currency' => $currency, 'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', (string) Str::uuid()), 'created_at' => $atUtc,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function cashSession(PosRegister $register, array $attributes): int
    {
        $cashier = $register->outlet_id === $this->outlet->id ? $this->cashier : $this->otherCashier;

        return DB::table('pos_cash_sessions')->insertGetId(array_merge([
            'outlet_id' => $register->outlet_id, 'register_id' => $register->id, 'cashier_id' => $cashier->id,
            'currency' => 'HTG', 'status' => 'open', 'opening_float_minor' => 0, 'opened_at' => now(),
        ], $attributes));
    }
}
