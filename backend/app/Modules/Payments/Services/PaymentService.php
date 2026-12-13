<?php

namespace App\Modules\Payments\Services;

use App\Models\User;
use App\Modules\Compliance\Exceptions\ResponsibleGamingException;
use App\Modules\Compliance\Services\ResponsibleGamingService;
use App\Modules\IdentityAccess\Services\KycService;
use App\Modules\Notifications\Services\PlayerNotifier;
use App\Modules\Payments\Contracts\ChecksPaymentStatus;
use App\Modules\Payments\Contracts\PaymentProvider;
use App\Modules\Payments\Enums\PaymentDirection;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\WebhookOutcome;
use App\Modules\Payments\Exceptions\InvalidWebhookException;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\Payments\Models\WebhookEvent;
use App\Modules\Payments\Support\PaymentNotification;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Services\LedgerService;
use App\Support\Http\ApiException;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Règles communes à tous les prestataires de paiement (V2-B01) :
 * - seul un webhook à la signature vérifiée a un effet financier ;
 * - un même événement (provider, event_id) n'a qu'un effet, même rejoué ou reçu deux fois en parallèle ;
 * - un dépôt n'est crédité qu'une fois (référence unique au ledger) et seulement si le montant et la devise
 *   correspondent ; sinon la transaction passe en revue, sans effet financier ;
 * - un succès reçu après l'expiration est crédité (l'argent a quitté le compte du joueur) et signalé ;
 * - chaque webhook reçu est journalisé (webhook_events), même refusé.
 */
class PaymentService
{
    public function __construct(
        private readonly PaymentProviderRegistry $providers,
        private readonly LedgerService $ledger,
        private readonly ResponsibleGamingService $responsibleGaming,
        private readonly KycService $kyc,
        private readonly PlayerNotifier $notifier,
    ) {}

    /**
     * Ouvre le dépôt d'un joueur chez le prestataire (POST /payments/deposits). Contrôles avant tout appel au
     * prestataire : compte joueur, portefeuille actif, seuil de dépôts sans identité vérifiée (V2-C03) et limites
     * de dépôt du joueur (V2-B06), tous deux en comptant ses dépôts encore en attente. Rien n'est crédité ici :
     * seul le webhook vérifié du prestataire crédite.
     *
     * @param  string|null  $method  moyen choisi par le joueur (ex. moncash), obligatoire si le prestataire en propose
     *
     * @throws ApiException payment_provider_unavailable | payment_method_unavailable | not_a_player | wallet_frozen
     *                      | kyc_required | payment_provider_error
     * @throws ResponsibleGamingException deposit_limit_exceeded (refus journalisé)
     */
    public function startDeposit(User $user, Money $amount, string $providerName, ?string $method = null): PaymentTransaction
    {
        $provider = $this->providers->find($providerName)
            ?? throw new ApiException('payment_provider_unavailable', __('Ce moyen de paiement n\'est pas disponible.'), 422);

        $methods = $this->providers->methods($provider->name());
        if ($methods === [] ? $method !== null : ! array_key_exists((string) $method, $methods)) {
            throw new ApiException('payment_method_unavailable', __('Choisissez un moyen de paiement proposé.'), 422, [
                'methods' => array_keys($methods),
            ]);
        }

        if ($user->isAdmin()) {
            throw new ApiException('not_a_player', __('Seul un joueur peut déposer.'), 422);
        }

        try {
            $transaction = DB::transaction(function () use ($user, $amount, $provider, $method) {
                // Verrou sur le joueur : ses dépôts simultanés passent un par un devant les limites.
                User::whereKey($user->id)->lockForUpdate()->first();

                if ($this->ledger->walletFor($user, $amount->currency)->status !== Wallet::STATUS_ACTIVE) {
                    throw new ApiException('wallet_frozen', __('Ce portefeuille est gelé.'), 423);
                }

                $pending = $this->pendingDepositsMinor($user);
                // Au-delà du seuil (cumul des dépôts crédités + en attente + celui-ci), identité vérifiée exigée.
                $this->kyc->assertCanDeposit($user, $amount->minor + $pending);
                $this->responsibleGaming->assertCanDeposit($user, $amount->minor, $pending);

                return PaymentTransaction::create([
                    'user_id' => $user->id,
                    'provider' => $provider->name(),
                    'direction' => PaymentDirection::Deposit,
                    'status' => PaymentStatus::Pending,
                    'amount_minor' => $amount->minor,
                    'currency' => $amount->currency,
                    'reference' => 'pay_'.Str::lower((string) Str::ulid()),
                    'expires_at' => now()->addMinutes((int) config('payments.deposit_expiry_minutes')),
                    // Moyen choisi : transmis au prestataire (PaymentProvider::initiate) et affiché au joueur.
                    'metadata' => $method === null ? null : ['method' => $method],
                ]);
            });
        } catch (ResponsibleGamingException $refusal) {
            // Le dépôt n'est pas ouvert : le refus est journalisé hors de la transaction annulée.
            $this->responsibleGaming->recordDepositRefusal($user, $refusal, $amount->minor);

            throw $refusal;
        }

        // Appel au prestataire hors transaction : un prestataire lent ne garde pas le verrou du joueur.
        try {
            $initiation = $provider->initiate($transaction);
        } catch (Throwable $e) {
            $transaction->forceFill(['status' => PaymentStatus::Failed, 'completed_at' => now(), 'metadata' => ($transaction->metadata ?? []) + ['error' => 'initiation_failed']])->save();
            Log::error('Ouverture du paiement refusée par le prestataire.', ['provider' => $provider->name(), 'reference' => $transaction->reference, 'exception' => $e]);

            throw new ApiException('payment_provider_error', __('Le prestataire de paiement ne répond pas. Réessayez plus tard.'), 502);
        }

        $transaction->forceFill([
            'provider_reference' => $initiation->providerReference,
            'metadata' => ($initiation->redirectUrl === null ? [] : ['redirect_url' => $initiation->redirectUrl]) + ($transaction->metadata ?? []) ?: null,
        ])->save();

        return $transaction;
    }

    /** Traite un webhook et le journalise ; le résultat décide de la réponse HTTP. */
    public function handleWebhook(PaymentProvider $provider, Request $request): WebhookOutcome
    {
        $payload = $request->getContent();

        if (! $provider->verifyWebhook($request)) {
            Log::warning('Webhook de paiement refusé : signature invalide.', ['provider' => $provider->name(), 'ip' => $request->ip()]);

            return $this->journal($provider, $payload, $request->ip(), null, null, false, WebhookOutcome::InvalidSignature);
        }

        try {
            $notification = $provider->parseWebhook($request);
        } catch (InvalidWebhookException) {
            return $this->journal($provider, $payload, $request->ip(), null, null, true, WebhookOutcome::InvalidPayload);
        }

        return $this->process($provider, $notification, $payload, $request->ip());
    }

    /**
     * Relit le statut d'un paiement chez le prestataire (s'il le permet) et l'applique avec les règles d'un webhook.
     * Sert quand le webhook n'arrive pas. Null : rien à vérifier (statut final, prestataire sans vérification,
     * paiement inconnu du prestataire, prestataire injoignable).
     */
    public function reconcile(PaymentTransaction $transaction): ?WebhookOutcome
    {
        $provider = $this->providers->find($transaction->provider);
        if (! $provider instanceof ChecksPaymentStatus || $transaction->direction !== PaymentDirection::Deposit || $transaction->status->isFinal()) {
            return null;
        }

        try {
            $check = $provider->checkStatus($transaction);
        } catch (Throwable $e) {
            Log::warning('Vérification du paiement impossible chez le prestataire.', ['provider' => $provider->name(), 'reference' => $transaction->reference, 'exception' => $e->getMessage()]);

            return null;
        }

        return $check === null ? null : $this->process($provider, $check->notification, $check->payload, null);
    }

    /**
     * Vérifie les dépôts encore en attente (ou expirés : un succès tardif est crédité) des dernières heures, chez les
     * prestataires qui le permettent (commande payments:reconcile). Renvoie le nombre de paiements dont l'état a changé.
     */
    public function reconcilePending(int $hours = 24): int
    {
        $changed = 0;

        PaymentTransaction::where('direction', PaymentDirection::Deposit)->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Expired])
            ->where('created_at', '>=', now()->subHours($hours))
            ->orderBy('id')
            ->each(function (PaymentTransaction $transaction) use (&$changed) {
                if (in_array($this->reconcile($transaction), [WebhookOutcome::Applied, WebhookOutcome::AppliedLate, WebhookOutcome::Review], true)) {
                    $changed++;
                }
            });

        return $changed;
    }

    /** Règles communes à un webhook et à une vérification : idempotence, verrou, application, journal. */
    private function process(PaymentProvider $provider, PaymentNotification $notification, string $payload, ?string $ip): WebhookOutcome
    {
        // Événement déjà traité : même réponse, aucun nouvel effet.
        $known = WebhookEvent::where('provider', $provider->name())->where('event_id', $notification->eventId)->first();
        if ($known !== null) {
            return $known->outcome;
        }

        try {
            return DB::transaction(function () use ($provider, $notification, $payload, $ip) {
                // Verrou sur la transaction : deux webhooks d'un même paiement passent un par un.
                $transaction = PaymentTransaction::where('provider', $provider->name())->where('direction', PaymentDirection::Deposit)
                    ->where('reference', $notification->reference)
                    ->lockForUpdate()
                    ->first();

                $outcome = $transaction === null ? WebhookOutcome::UnknownTransaction : $this->apply($transaction, $notification);

                return $this->journal($provider, $payload, $ip, $notification->eventId, $transaction?->id, true, $outcome);
            });
        } catch (UniqueConstraintViolationException) {
            // Le même événement reçu deux fois en parallèle : le second est annulé avec sa transaction.
            return WebhookEvent::where('provider', $provider->name())->where('event_id', $notification->eventId)->sole()->outcome;
        }
    }

    /** Montant des dépôts du joueur ouverts et pas encore confirmés ni expirés (aussi pour le dépôt au guichet, V2-H11). */
    public function pendingDepositsMinor(User $user): int
    {
        return (int) PaymentTransaction::where('user_id', $user->id)
            ->where('direction', PaymentDirection::Deposit)
            ->where('status', PaymentStatus::Pending)
            ->where('expires_at', '>', now())
            ->sum('amount_minor');
    }

    /** Dépôts jamais confirmés dans le délai : « expired » (commande payments:expire). */
    public function expirePending(): int
    {
        return PaymentTransaction::where('direction', PaymentDirection::Deposit)->where('status', PaymentStatus::Pending)
            ->where('expires_at', '<=', now())
            ->update(['status' => PaymentStatus::Expired, 'updated_at' => now()]);
    }

    private function apply(PaymentTransaction $transaction, PaymentNotification $notification): WebhookOutcome
    {
        if ($transaction->status->isFinal() || $notification->status === PaymentStatus::Pending) {
            return WebhookOutcome::Ignored;
        }

        if ($notification->status === PaymentStatus::Failed) {
            $transaction->forceFill(['status' => PaymentStatus::Failed, 'completed_at' => now()])->save();

            return WebhookOutcome::Applied;
        }

        if ($notification->amountMinor !== $transaction->amount_minor || $notification->currency !== $transaction->currency) {
            $transaction->forceFill([
                'status' => PaymentStatus::Review,
                'review_reason' => 'amount_mismatch',
                'metadata' => ($transaction->metadata ?? []) + ['reported' => ['amount_minor' => $notification->amountMinor, 'currency' => $notification->currency]],
            ])->save();
            Log::warning('Paiement mis en revue : montant ou devise différents.', ['reference' => $transaction->reference]);

            return WebhookOutcome::Review;
        }

        $late = $transaction->status === PaymentStatus::Expired;

        // Dépôt : crédit unique (référence unique au ledger). Versement d'un retrait : le montant a déjà été débité
        // à la demande (V2-B03), le succès ne fait que le confirmer.
        $entry = $transaction->direction === PaymentDirection::Deposit
            ? $this->ledger->providerDeposit(
                $this->ledger->walletFor($transaction->user, $transaction->currency),
                Money::ofMinor($transaction->amount_minor, $transaction->currency),
                "payment:{$transaction->reference}",
                (string) $transaction->id,
                $this->providers->label($transaction->provider, $transaction->metadata['method'] ?? null),
            )
            : null;

        $transaction->forceFill([
            'status' => PaymentStatus::Succeeded,
            'ledger_entry_id' => $entry?->id,
            'completed_at' => now(),
            'metadata' => $late ? ($transaction->metadata ?? []) + ['late' => true] : $transaction->metadata,
        ])->save();

        if ($late) {
            Log::warning('Paiement confirmé après son expiration : appliqué.', ['reference' => $transaction->reference]);
        }

        if ($entry !== null) {
            $this->notifier->depositCredited($transaction->user, $transaction->reference, $transaction->amount_minor, $transaction->currency);
        }

        return $late ? WebhookOutcome::AppliedLate : WebhookOutcome::Applied;
    }

    /** Journal des webhooks et des vérifications ($ip null : statut relu par nous chez le prestataire). */
    private function journal(PaymentProvider $provider, string $payload, ?string $ip, ?string $eventId, ?int $transactionId, bool $signatureValid, WebhookOutcome $outcome): WebhookOutcome
    {
        WebhookEvent::create([
            'provider' => $provider->name(),
            'event_id' => $eventId,
            'payment_transaction_id' => $transactionId,
            'signature_valid' => $signatureValid,
            'outcome' => $outcome,
            'payload' => mb_substr($payload, 0, 60_000),
            'ip_address' => $ip,
            'created_at' => now(),
        ]);

        return $outcome;
    }
}
