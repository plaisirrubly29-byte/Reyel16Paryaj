<?php

namespace App\Modules\Admin\Services;

use App\Modules\Payments\Contracts\PayoutProvider;
use App\Modules\Payments\Enums\PaymentDirection;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\Payments\Providers\PlopplopPaymentProvider;
use App\Modules\Payments\Services\PaymentProviderRegistry;
use App\Modules\Wallet\Enums\LedgerEntryType;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Solde du portefeuille marchand (compte prépayé chez le prestataire, ex. Plop Plop) d'où partent les retraits des
 * joueurs, réservé au Super Admin (permission payments.merchant_balance) : il le suit sans se connecter à l'espace
 * marchand du prestataire.
 *
 * Le solde est lu chez le prestataire (Plop Plop : api/auth/marchand puis api/marchand/balance) et gardé en cache une
 * minute : la vue d'ensemble et le centre d'alertes, rafraîchis chaque minute pour chaque admin connecté, ne
 * multiplient pas les appels. Il est mis en regard de ce que la plateforme doit pouvoir verser :
 * - retraits en attente ou en cours d'envoi ;
 * - soldes de tous les joueurs (ledger), c'est-à-dire tout ce qu'ils pourraient demander à retirer.
 */
class MerchantBalanceService
{
    private const CACHE_KEY = 'admin:merchant-balance';

    private const CACHE_SECONDS = 60;

    public function __construct(private readonly PaymentProviderRegistry $providers) {}

    /**
     * @return array{
     *     provider: string|null, provider_label: string|null, status: 'ok'|'unavailable'|'not_configured',
     *     withdrawals_enabled: bool, currency: string, available_minor: int|null, total_minor: int|null, checked_at: string|null,
     *     pending_withdrawals_count: int, pending_withdrawals_minor: int, withdrawals_total_minor: int, players_balance_minor: int,
     *     covers_pending_withdrawals: bool|null, covers_players_balance: bool|null, error: string|null,
     *     last_payout_issue: array{reason: string, at: string|null}|null
     * }
     */
    public function snapshot(bool $refresh = false): array
    {
        $name = (string) config('payments.withdrawals.provider');
        $provider = $this->providers->find($name);
        $provider = $provider instanceof PayoutProvider ? $provider : null;

        $remote = $provider === null
            ? ['status' => 'not_configured', 'available_minor' => null, 'total_minor' => null, 'checked_at' => null, 'error' => null]
            : $this->remote($provider, $refresh);

        $pending = PaymentTransaction::query()
            ->where('direction', PaymentDirection::Payout)
            ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Processing]);
        $pendingMinor = (int) (clone $pending)->sum('amount_minor');

        $currency = (string) config('wallet.currency');
        $playersMinor = (int) DB::table('ledger_entries')
            ->join('wallets', 'wallets.id', '=', 'ledger_entries.wallet_id')
            ->where('wallets.currency', $currency)
            ->sum('ledger_entries.amount_minor');

        $available = $remote['available_minor'];

        // Total des retraits effectués : retraits saisis par le Super Admin (hors plateforme), nets de leurs
        // compensations, et retraits versés par le prestataire. Les retraits encore en file n'y sont pas.
        $manual = DB::table('ledger_entries')
            ->where('type', LedgerEntryType::Withdrawal->value)
            ->where('reference', 'not like', 'payout:%');
        $manualMinor = -(int) (clone $manual)->sum('amount_minor')
            - (int) DB::table('ledger_entries')->where('type', LedgerEntryType::Reversal->value)
                ->whereIn('reversal_of_id', (clone $manual)->select('id'))->sum('amount_minor');
        $paidMinor = (int) PaymentTransaction::query()
            ->where('direction', PaymentDirection::Payout)
            ->where('status', PaymentStatus::Succeeded)
            ->sum('amount_minor');

        // Motif du dernier essai de versement non abouti (ex. authentification marchande refusée) : les retraits
        // restent en file pour la même raison que le solde illisible.
        $stuck = (clone $pending)->orderByDesc('updated_at')->get()
            ->first(fn (PaymentTransaction $t) => is_string($t->metadata['last_retry_reason'] ?? null));

        return [
            'provider' => $provider?->name(),
            'provider_label' => $provider ? (string) config("payments.providers.{$name}.label", $name) : null,
            'status' => $remote['status'],
            'withdrawals_enabled' => (bool) config('payments.withdrawals.enabled'),
            'currency' => $currency,
            'available_minor' => $available,
            'total_minor' => $remote['total_minor'],
            'checked_at' => $remote['checked_at'],
            'pending_withdrawals_count' => (clone $pending)->count(),
            'pending_withdrawals_minor' => $pendingMinor,
            'withdrawals_total_minor' => $manualMinor + $paidMinor,
            'players_balance_minor' => $playersMinor,
            'covers_pending_withdrawals' => $available === null ? null : $available >= $pendingMinor,
            'covers_players_balance' => $available === null ? null : $available >= $playersMinor,
            'error' => $remote['error'],
            'last_payout_issue' => $stuck ? ['reason' => (string) $stuck->metadata['last_retry_reason'], 'at' => $stuck->updated_at?->toIso8601String()] : null,
        ];
    }

    /** @return array{status: 'ok'|'unavailable', available_minor: int|null, total_minor: int|null, checked_at: string, error: string|null} */
    private function remote(PayoutProvider $provider, bool $refresh): array
    {
        $key = self::CACHE_KEY.':'.$provider->name();
        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, self::CACHE_SECONDS, function () use ($provider) {
            $error = null;
            $total = null;
            try {
                if ($provider instanceof PlopplopPaymentProvider) {
                    ['available' => $available, 'total' => $total] = $provider->balances();
                    // Le compte prépayé sert aux retraits (confirmé par Plop Plop le 2026-12-06).
                    $available = $total ?? $available;
                } else {
                    $available = $provider->availableBalance();
                }
            } catch (Throwable $e) {
                // Message seulement (statut, code et message du prestataire) : jamais la requête, qui porte les
                // identifiants marchands.
                $error = mb_substr($e->getMessage(), 0, 300);
                Log::warning('Solde du portefeuille marchand illisible.', ['provider' => $provider->name(), 'error' => $error]);
                $available = null;
            }

            return [
                'status' => $available === null ? 'unavailable' : 'ok',
                'available_minor' => $available,
                'total_minor' => $total,
                'checked_at' => now()->toIso8601String(),
                'error' => $available === null ? ($error ?? 'Le prestataire ne communique pas de solde.') : null,
            ];
        });
    }
}
