<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Payments\Enums\PaymentDirection;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\Payments\Services\PayoutService;
use App\Modules\PointOfSale\Enums\OutletStatus;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosWithdrawalCode;
use App\Support\Http\ApiException;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Demande de retrait en point de vente par le joueur (V2-H12, 1re partie, décidée le 15/12) : le joueur choisit un PDV
 * ouvert et un montant ; le montant est réservé par le circuit de retrait de Payments (PayoutService::reserve, mêmes
 * règles que MonCash et NatCash : KYC, un seul retrait en cours, plafond sur 24 heures), puis un code est créé pour ce
 * PDV (PosWithdrawalCodes::issue). Le tout dans une seule transaction : sans code, rien n'est réservé.
 *
 * Ne dépend que de l'interrupteur des retraits (PAYMENTS_WITHDRAWALS_ENABLED) et du module PDV, jamais de Plop Plop :
 * un retrait « pos » n'est jamais envoyé à un prestataire (payments:payouts ne lit que son prestataire).
 * Code non utilisé avant son expiration : retrait libéré et montant rendu (pos:expire-withdrawal-codes).
 */
class PosPlayerWithdrawals
{
    public function __construct(
        private readonly PayoutService $payouts,
        private readonly PosWithdrawalCodes $codes,
    ) {}

    /**
     * @return array{transaction: PaymentTransaction, code: string, expires_at: Carbon, outlet: PosOutlet}
     *
     * @throws ApiException payment_provider_unavailable | not_a_player | outlet_not_active | withdrawal_codes_unavailable
     *                      | kyc_required | withdrawal_already_pending | withdrawal_daily_limit_exceeded
     *                      | insufficient_funds | wallet_frozen | currency_not_supported
     */
    public function request(User $user, PosOutlet $outlet, Money $amount): array
    {
        if (! config('payments.withdrawals.enabled')) {
            throw new ApiException('payment_provider_unavailable', __('Les retraits ne sont pas disponibles pour le moment.'), 422);
        }
        // Un compte de PDV n'est jamais un joueur (D-22, A2) : en plus d'EnsurePosAccountScope, qui ne voit que la session.
        if ($user->isPosAccount()) {
            throw new ApiException('not_a_player', __('Seul un joueur peut retirer.'), 422);
        }
        if ($outlet->status !== OutletStatus::Active) {
            throw new ApiException('outlet_not_active', __('Ce point de vente n\'est pas ouvert.'), 409);
        }

        // Une seule transaction : une erreur à la création du code (clé absente, PDV fermé entre-temps) annule aussi la
        // réservation du montant et son audit.
        return DB::transaction(function () use ($user, $outlet, $amount) {
            $transaction = $this->payouts->reserve(
                $user,
                PosWithdrawalCodes::PROVIDER,
                $amount,
                PayoutService::COUNTER_METHOD,
                PayoutService::methodLabel(PayoutService::COUNTER_METHOD),
                ['outlet_id' => $outlet->id],
            );

            $code = $this->codes->issue($transaction, $outlet);
            $issued = PosWithdrawalCode::where('payment_transaction_id', $transaction->id)->firstOrFail();

            return ['transaction' => $transaction, 'code' => $code, 'expires_at' => $issued->expires_at, 'outlet' => $outlet];
        });
    }

    /**
     * Libère les retraits au guichet dont le code a expiré sans être payé : montant rendu, retrait « cancelled ».
     * Fonctionne même si le module PDV est coupé, pour ne jamais laisser un montant bloqué. Renvoie le nombre libéré.
     */
    public function releaseExpired(int $max = 500): int
    {
        $released = 0;

        PosWithdrawalCode::query()
            ->whereNull('paid_at')
            ->where('expires_at', '<=', now())
            ->whereHas('transaction', fn ($q) => $q->where('direction', PaymentDirection::Payout)
                ->where('provider', PosWithdrawalCodes::PROVIDER)
                ->where('status', PaymentStatus::Pending))
            ->with('transaction')
            ->orderBy('id')
            ->limit($max)
            ->get()
            ->each(function (PosWithdrawalCode $code) use (&$released) {
                if ($this->payouts->release($code->transaction, 'Code de retrait en point de vente expiré sans être payé')) {
                    $released++;
                }
            });

        return $released;
    }
}
