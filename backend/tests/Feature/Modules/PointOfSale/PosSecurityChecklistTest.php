<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\PointOfSale\Models\PosCashSession;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosStaff;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Passe de sécurité sur l'existant (spec § 14.2, § 14.4, § 14.5), en avance sur la revue finale V2-H23 :
 * montants piégés et champs fixés par le serveur sur la gestion et les sessions, code malveillant rendu comme du
 * texte, filtres qui ne traversent jamais un PDV, limite de requêtes sur les actions d'espèces.
 */
class PosSecurityChecklistTest extends TestCase
{
    use RefreshDatabase;

    private const SCRIPT = '<script>alert(1)</script>';

    private User $superAdmin;

    private User $admin;

    private User $cashier;

    private User $colleague;

    private PosOutlet $outlet;

    private PosRegister $register;

    private PosRegister $register2;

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

        // Un autre PDV, avec son Admin, sa caisse et son caissier.
        $otherAdmin = User::factory()->create(['account_type' => AccountType::PosAdmin]);
        $this->otherCashier = User::factory()->create(['account_type' => AccountType::Cashier]);
        $this->other = PosOutlet::create(['code' => 'PDV-0002', 'name' => 'Pétion-Ville', 'status' => 'active', 'admin_user_id' => $otherAdmin->id, 'created_by' => $this->superAdmin->id]);
        $this->otherRegister = PosRegister::create(['outlet_id' => $this->other->id, 'code' => 'C1', 'name' => 'Caisse B', 'status' => 'active']);
        PosStaff::create(['user_id' => $this->otherCashier->id, 'outlet_id' => $this->other->id, 'created_by' => $this->superAdmin->id]);
        PosRegisterAssignment::create(['register_id' => $this->otherRegister->id, 'user_id' => $this->otherCashier->id, 'assigned_by' => $otherAdmin->id]);
    }

    // ---------------------------------------------------------------- § 14.2 Montants

    /** @return array<string, array{mixed}> */
    public static function badAmounts(): array
    {
        return [
            'texte de chiffres' => ['2500'],
            'texte' => ['abc'],
            'décimales' => [25.5],
            'négatif' => [-1],
            'booléen' => [true],
            'énorme' => [PHP_INT_MAX],
            'absent' => [null],
        ];
    }

    /** @dataProvider badAmounts */
    #[\PHPUnit\Framework\Attributes\DataProvider('badAmounts')]
    public function test_a_session_opens_only_with_a_true_amount(mixed $amount): void
    {
        $this->pos($this->cashier, 'POST', "registers/{$this->register->id}/session", ['opening_float_minor' => $amount])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('opening_float_minor', 'error.details');

        $this->assertSame(0, PosCashSession::count());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badAmounts')]
    public function test_a_session_closes_only_with_a_true_counted_amount(mixed $amount): void
    {
        $this->pos($this->cashier, 'POST', "registers/{$this->register->id}/session", ['opening_float_minor' => 0])->assertCreated();

        $this->pos($this->cashier, 'POST', "registers/{$this->register->id}/session/close", ['counted_minor' => $amount])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('counted_minor', 'error.details');

        $this->assertSame('open', PosCashSession::sole()->status->value);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badAmounts')]
    public function test_a_forced_close_needs_a_true_counted_amount(mixed $amount): void
    {
        $this->pos($this->cashier, 'POST', "registers/{$this->register->id}/session", ['opening_float_minor' => 0])->assertCreated();
        $session = PosCashSession::sole();

        $this->pos($this->admin, 'POST', "sessions/{$session->id}/force-close", ['counted_minor' => $amount, 'reason' => 'Caissier parti sans fermer'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('counted_minor', 'error.details');

        $this->assertSame('open', $session->fresh()->status->value);
    }

    // ---------------------------------------------------------------- § 14.2 Champs fixés par le serveur

    public function test_a_new_register_takes_its_outlet_code_and_status_from_the_server(): void
    {
        $response = $this->pos($this->admin, 'POST', 'registers', [
            'name' => 'Entrée', 'outlet_id' => $this->other->id, 'code' => 'C99', 'status' => 'active', 'id' => 999,
        ])->assertCreated();

        $register = PosRegister::findOrFail($response->json('data.id'));
        $this->assertSame($this->outlet->id, $register->outlet_id);
        $this->assertSame('C3', $register->code);
        $this->assertSame('inactive', $register->status->value);
        $this->assertNotSame(999, $register->id);
        $this->assertSame(1, PosRegister::where('outlet_id', $this->other->id)->count());
    }

    public function test_a_register_update_changes_only_what_the_outlet_admin_controls(): void
    {
        $this->register->update(['status' => 'inactive']);

        $this->pos($this->admin, 'PATCH', "registers/{$this->register->id}", [
            'name' => 'Comptoir', 'outlet_id' => $this->other->id, 'code' => 'C9', 'status' => 'active',
        ])->assertOk();

        $register = $this->register->fresh();
        $this->assertSame('Comptoir', $register->name);
        $this->assertSame($this->outlet->id, $register->outlet_id);
        $this->assertSame('C1', $register->code);
        $this->assertSame('inactive', $register->status->value);
    }

    public function test_a_session_belongs_to_the_connected_cashier_and_the_register_of_the_address(): void
    {
        $this->pos($this->cashier, 'POST', "registers/{$this->register->id}/session", [
            'opening_float_minor' => 1_000, 'cashier_id' => $this->colleague->id, 'register_id' => $this->register2->id,
            'outlet_id' => $this->other->id, 'status' => 'closed', 'expected_minor' => 0,
        ])->assertCreated();

        $session = PosCashSession::sole();
        $this->assertSame($this->cashier->id, $session->cashier_id);
        $this->assertSame($this->register->id, $session->register_id);
        $this->assertSame($this->outlet->id, $session->outlet_id);
        $this->assertSame('open', $session->status->value);
    }

    // ---------------------------------------------------------------- § 14.2 Code malveillant

    public function test_code_in_a_name_or_a_reason_comes_back_as_plain_text(): void
    {
        $this->pos($this->admin, 'PATCH', "registers/{$this->register->id}", ['name' => self::SCRIPT])->assertOk();

        $mine = $this->pos($this->cashier, 'GET', 'my-registers')->assertOk();
        $this->assertStringStartsWith('application/json', (string) $mine->headers->get('Content-Type'));
        $this->assertContains(self::SCRIPT, array_column($mine->json('data'), 'name'));
        // Le texte revient tel quel, dans du JSON que le navigateur ne peut jamais exécuter comme une page ;
        // l'écran (React) l'affiche comme du texte (tests de l'écran).
        $mine->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString("default-src 'none'", (string) $mine->headers->get('Content-Security-Policy'));

        $this->pos($this->cashier, 'POST', "registers/{$this->register->id}/session", ['opening_float_minor' => 0])->assertCreated();
        $session = PosCashSession::sole();
        $reason = '<img src=x onerror=alert(1)> caissier parti';
        $this->pos($this->admin, 'POST', "sessions/{$session->id}/force-close", ['counted_minor' => 0, 'reason' => $reason])->assertOk();
        $this->assertSame($reason, $this->pos($this->admin, 'GET', "sessions/{$session->id}")->assertOk()->json('data.close_reason'));
    }

    // ---------------------------------------------------------------- § 14.4 Filtres

    public function test_filters_never_reach_another_outlet(): void
    {
        $this->pos($this->otherCashier, 'POST', "registers/{$this->otherRegister->id}/session", ['opening_float_minor' => 0], $this->other)->assertCreated();
        $this->pos($this->cashier, 'POST', "registers/{$this->register->id}/session", ['opening_float_minor' => 0])->assertCreated();

        // Sans filtre : seulement la session de ce PDV.
        $this->assertCount(1, $this->pos($this->admin, 'GET', 'sessions')->assertOk()->json('data'));

        foreach ([
            "sessions?register_id={$this->otherRegister->id}",
            "sessions?cashier_id={$this->otherCashier->id}",
            "sessions?outlet_id={$this->other->id}&register_id={$this->otherRegister->id}",
            "audit-logs?register_id={$this->otherRegister->id}",
            "audit-logs?actor_id={$this->otherCashier->id}",
        ] as $uri) {
            $this->assertSame([], $this->pos($this->admin, 'GET', $uri)->assertOk()->json('data'), $uri);
        }
    }

    // ---------------------------------------------------------------- § 14.5 Limite de requêtes

    public function test_cash_actions_of_a_session_are_rate_limited(): void
    {
        config(['pos.operations.max_per_minute' => 2]);
        $uri = "registers/{$this->register->id}/session";

        $this->pos($this->cashier, 'POST', $uri, ['opening_float_minor' => 0])->assertCreated();
        $this->pos($this->cashier, 'POST', "{$uri}/close", ['counted_minor' => 0])->assertOk();
        $this->pos($this->cashier, 'POST', $uri, ['opening_float_minor' => 0])->assertStatus(429);
        // La consultation n'est jamais limitée par cette règle.
        $this->pos($this->cashier, 'GET', $uri)->assertOk();
    }

    public function test_forced_closes_are_rate_limited(): void
    {
        config(['pos.operations.max_per_minute' => 1]);
        $this->pos($this->cashier, 'POST', "registers/{$this->register->id}/session", ['opening_float_minor' => 0])->assertCreated();
        $this->pos($this->colleague, 'POST', "registers/{$this->register2->id}/session", ['opening_float_minor' => 0])->assertCreated();
        [$first, $second] = PosCashSession::orderBy('id')->get()->all();

        $this->pos($this->admin, 'POST', "sessions/{$first->id}/force-close", ['counted_minor' => 0, 'reason' => 'Caissier parti sans fermer'])->assertOk();
        $this->pos($this->admin, 'POST', "sessions/{$second->id}/force-close", ['counted_minor' => 0, 'reason' => 'Caissier parti sans fermer'])->assertStatus(429);
        $this->assertSame('open', $second->fresh()->status->value);
    }

    // ---------------------------------------------------------------- Aides

    /** @param array<string, mixed> $data */
    private function pos(User $user, string $method, string $uri, array $data = [], ?PosOutlet $outlet = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $outlet ??= $this->outlet;
        $headers = $method === 'GET' ? [] : ['Idempotency-Key' => (string) Str::uuid()];

        return $this->actingAsVerifiedAdmin($user)->json($method, "/api/v1/pos/outlets/{$outlet->id}/{$uri}", $data, $headers);
    }
}
