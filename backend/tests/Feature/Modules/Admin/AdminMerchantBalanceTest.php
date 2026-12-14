<?php

namespace Tests\Feature\Modules\Admin;

use App\Models\User;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\Payments\Enums\PaymentDirection;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\Wallet\Services\LedgerService;
use App\Support\Money;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Solde du portefeuille marchand Plop Plop sur la vue d'ensemble du Super Admin : lu chez le prestataire (gardé une
 * minute), comparé aux retraits en attente et aux soldes des joueurs, signalé dans le centre d'alertes.
 */
class AdminMerchantBalanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $balanceCalls = 0;

    private mixed $merchantBalance = '1500.50';

    private int $balanceStatus = 200;

    private int $authStatus = 200;

    private mixed $merchantTotal = 71877;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->admin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();

        config([
            'payments.providers.plopplop.enabled' => true,
            'payments.providers.plopplop.client_id' => 'client',
            'payments.providers.plopplop.client_secret' => 'secret',
            'payments.withdrawals.enabled' => true,
            'payments.withdrawals.provider' => 'plopplop',
        ]);

        Http::fake(function (HttpRequest $request) {
            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/api/auth/marchand' => $this->authStatus === 200
                    ? Http::response(['success' => true, 'token' => 'jeton-marchand'])
                    : Http::response(['success' => false, 'error_code' => 'INVALID_CREDENTIALS', 'message' => 'Identifiants invalides'], $this->authStatus),
                // Comme en production : Plop Plop ne voit pas l'en-tête Authorization, seulement X-Authorization.
                '/api/marchand/balance' => ++$this->balanceCalls && $request->header('X-Authorization') !== ['Bearer jeton-marchand']
                    ? Http::response(['success' => false, 'message' => "Jeton d'authentification manquant.", 'error_code' => 'MISSING_BEARER'], 401)
                    : ($this->balanceStatus === 200
                    ? Http::response(['success' => true, 'data' => ['balance' => $this->merchantTotal, 'available_balance' => $this->merchantBalance, 'currency' => 'HTG']])
                    : Http::response(['success' => false], $this->balanceStatus)),
                default => Http::response([], 404),
            };
        });
    }

    /** @return array<string, mixed> */
    private function balance(string $query = ''): array
    {
        return $this->actingAsVerifiedAdmin($this->admin)->getJson('/api/v1/admin/merchant-balance'.$query)->assertOk()->json('data');
    }

    private function pendingWithdrawal(User $player, int $amount, PaymentStatus $status = PaymentStatus::Pending, array $metadata = []): void
    {
        PaymentTransaction::create([
            'user_id' => $player->id,
            'provider' => 'plopplop',
            'direction' => PaymentDirection::Payout,
            'status' => $status,
            'reference' => 'wd_'.uniqid(),
            'amount_minor' => $amount,
            'currency' => 'HTG',
            'metadata' => ['method' => 'moncash', 'recipient' => '37000000'] + $metadata,
        ]);
    }

    public function test_super_admin_sees_the_merchant_balance_against_what_the_platform_owes(): void
    {
        $player = User::factory()->create();
        app(LedgerService::class)->deposit(app(LedgerService::class)->walletFor($player), Money::ofMinor(800_00, 'HTG'), 'd:1', 'Dépôt', $this->admin);
        $this->pendingWithdrawal($player, 300_00);
        $this->pendingWithdrawal($player, 200_00, PaymentStatus::Processing);
        $this->pendingWithdrawal($player, 999_00, PaymentStatus::Succeeded);

        $data = $this->balance();

        $this->assertSame('plopplop', $data['provider']);
        $this->assertSame('ok', $data['status']);
        // Le compte prépayé (balance) sert aux retraits : c'est lui qui est comparé aux retraits en attente.
        $this->assertSame(71877_00, $data['available_minor']);
        $this->assertSame(71877_00, $data['total_minor']);
        $this->assertSame(2, $data['pending_withdrawals_count']);
        $this->assertSame(500_00, $data['pending_withdrawals_minor']);
        $this->assertSame(800_00, $data['players_balance_minor']);
        $this->assertTrue($data['covers_pending_withdrawals']);
        $this->assertTrue($data['covers_players_balance']);
        $this->assertNotNull($data['checked_at']);
    }

    public function test_the_balance_is_cached_for_a_minute_and_refresh_reads_it_again(): void
    {
        $this->balance();
        $this->balance();
        $this->assertSame(1, $this->balanceCalls);

        $this->merchantTotal = 10;
        $this->assertSame(10_00, $this->balance('?refresh=1')['available_minor']);
        $this->assertSame(2, $this->balanceCalls);

        $this->travel(61)->seconds();
        $this->balance();
        $this->assertSame(3, $this->balanceCalls);
    }

    public function test_an_unreachable_provider_is_reported_without_failing(): void
    {
        $this->balanceStatus = 500;

        $data = $this->balance();

        $this->assertSame('unavailable', $data['status']);
        $this->assertNull($data['available_minor']);
        $this->assertNull($data['covers_pending_withdrawals']);
    }

    public function test_the_exact_refusal_reason_is_shown_without_the_credentials(): void
    {
        $this->authStatus = 401;
        $this->pendingWithdrawal(User::factory()->create(), 100_00, metadata: ['last_retry_reason' => 'Authentification marchand Plop Plop refusée (HTTP 401).']);

        $data = $this->balance();

        $this->assertSame('unavailable', $data['status']);
        $this->assertStringContainsString('HTTP 401', $data['error']);
        $this->assertStringContainsString('INVALID_CREDENTIALS', $data['error']);
        $this->assertStringNotContainsString('secret', $data['error']);
        $this->assertSame('Authentification marchand Plop Plop refusée (HTTP 401).', $data['last_payout_issue']['reason']);
        $this->assertSame(0, $this->balanceCalls);
    }

    public function test_an_unexpected_balance_response_lists_the_fields_received(): void
    {
        $this->merchantBalance = null;

        $this->assertStringContainsString('Réponse de solde Plop Plop sans data.available_balance', $this->balance()['error']);
    }

    public function test_without_a_payout_provider_nothing_is_called(): void
    {
        config(['payments.providers.plopplop.enabled' => false]);

        $data = $this->balance();

        $this->assertSame('not_configured', $data['status']);
        $this->assertNull($data['provider']);
        $this->assertSame(0, $this->balanceCalls);
    }

    public function test_the_withdrawals_total_counts_manual_and_paid_withdrawals_but_not_pending_ones(): void
    {
        $player = User::factory()->create();
        $ledger = app(LedgerService::class);
        $wallet = $ledger->walletFor($player);
        $ledger->deposit($wallet, Money::ofMinor(1_000_00, 'HTG'), 'd:1', 'Dépôt', $this->admin);
        $ledger->withdraw($wallet, Money::ofMinor(123_00, 'HTG'), 'w:1', 'Retrait remis au guichet', $this->admin);
        $this->pendingWithdrawal($player, 300_00);
        $this->pendingWithdrawal($player, 50_00, PaymentStatus::Succeeded);
        $this->pendingWithdrawal($player, 70_00, PaymentStatus::Failed);

        $this->assertSame(173_00, $this->balance()['withdrawals_total_minor']);
    }

    public function test_a_zero_available_balance_does_not_block_when_the_prepaid_account_covers_the_withdrawals(): void
    {
        $this->merchantBalance = 0;
        $this->pendingWithdrawal(User::factory()->create(), 250_00);

        $this->assertTrue($this->balance()['covers_pending_withdrawals']);
        $keys = collect($this->actingAsVerifiedAdmin($this->admin)->getJson('/api/v1/admin/alerts')->json('data'))->pluck('key');
        $this->assertNotContains('merchant_balance_low', $keys);
    }

    public function test_an_insufficient_prepaid_account_raises_a_critical_alert_for_the_super_admin_only(): void
    {
        $this->merchantBalance = 100;
        $this->merchantTotal = 100;
        $this->pendingWithdrawal(User::factory()->create(), 250_00);

        $alerts = collect($this->actingAsVerifiedAdmin($this->admin)->getJson('/api/v1/admin/alerts')->assertOk()->json('data'));
        $alert = $alerts->firstWhere('key', 'merchant_balance_low');
        $this->assertSame('critical', $alert['severity']);
        $this->assertSame('Compte prépayé Plop Plop insuffisant', $alert['title']);

        $finance = User::factory()->withRole(RoleSlug::Finance)->create();
        $financeAlerts = collect($this->actingAsVerifiedAdmin($finance)->getJson('/api/v1/admin/alerts')->assertOk()->json('data'));
        $this->assertNull($financeAlerts->firstWhere('key', 'merchant_balance_low'));
    }

    public function test_an_unreadable_balance_is_flagged_when_withdrawals_are_open(): void
    {
        $this->balanceStatus = 401;

        $keys = collect($this->actingAsVerifiedAdmin($this->admin)->getJson('/api/v1/admin/alerts')->json('data'))->pluck('key');

        $this->assertContains('merchant_balance_unavailable', $keys);
    }
}
