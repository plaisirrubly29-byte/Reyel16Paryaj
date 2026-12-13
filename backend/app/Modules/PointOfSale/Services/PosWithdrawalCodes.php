<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\KycDocumentType;
use App\Modules\IdentityAccess\Enums\KycStatus;
use App\Modules\IdentityAccess\Enums\KycSubmissionStatus;
use App\Modules\IdentityAccess\Models\KycSubmission;
use App\Modules\IdentityAccess\Services\MfaService;
use App\Modules\Payments\Enums\PaymentDirection;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\PointOfSale\Enums\OutletStatus;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Models\PosAuditEntry;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosWithdrawalCode;
use App\Support\Http\ApiException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Codes de retrait en point de vente (V2-H12, 2e partie a, spec § 2.5, G4).
 *
 * - Création (issue) : 10 chiffres au hasard, renvoyés une seule fois ; seule l'empreinte HMAC-SHA256 (clé POS_CODE_KEY)
 *   est gardée. Valable dans le PDV choisi seulement, jusqu'à l'expiration fixée par le Super Admin (PosSettings).
 *   Appelée par la demande de retrait du joueur (V2-H12, 1re partie, circuit de retrait de Rubly).
 * - Lecture au guichet (lookup) : conditions 1 à 6 du § 5.1 pour l'opération « retrait », interrupteur des retraits
 *   (G3), puis le code. Code faux, d'un autre PDV, expiré, payé ou dont le retrait n'est plus en attente : une seule
 *   réponse (withdrawal_code_invalid), la vraie raison dans le journal du PDV. Le guichet ne révèle jamais qu'un code
 *   existe ailleurs.
 * - Anti-essais : après max_failures codes faux en lock_minutes sur une caisse, la saisie y est bloquée lock_minutes et
 *   une alerte (pos.withdrawal_codes_locked) part dans le journal du PDV. Compté dans le journal (permanent), sous
 *   verrou de la caisse : deux saisies simultanées ne passent pas à côté du compte.
 *
 * Le paiement lui-même (espèces, retrait marqué payé, 4 derniers caractères de la pièce) : V2-H12, 2e partie b.
 */
class PosWithdrawalCodes
{
    /** Mode de versement du circuit de retrait (payment_transactions.provider) pour un retrait au guichet. */
    public const PROVIDER = 'pos';

    public const CODE_LENGTH = 10;

    private const ISSUE_ATTEMPTS = 5;

    public function __construct(
        private readonly PosOperationGate $gate,
        private readonly PosAudit $audit,
        private readonly PosSettings $settings,
        private readonly MfaService $mfa,
    ) {}

    /**
     * Crée le code d'un retrait en attente, pour le PDV choisi par le joueur. Le code en clair n'existe qu'ici : il est
     * renvoyé pour être affiché une fois au joueur, jamais enregistré ni journalisé.
     *
     * @throws ApiException withdrawal_codes_unavailable | outlet_not_active | currency_not_supported
     */
    public function issue(PaymentTransaction $transaction, PosOutlet $outlet): string
    {
        $key = self::key() ?? throw self::unavailable();

        if ($transaction->direction !== PaymentDirection::Payout || $transaction->provider !== self::PROVIDER
            || $transaction->status !== PaymentStatus::Pending) {
            throw new LogicException('Un code de retrait ne se crée que pour un retrait au guichet en attente.');
        }
        if (PosWithdrawalCode::where('payment_transaction_id', $transaction->id)->exists()) {
            throw new LogicException('Ce retrait a déjà son code.');
        }
        if ($outlet->status !== OutletStatus::Active) {
            throw new ApiException('outlet_not_active', __('Ce point de vente n\'est pas ouvert.'), 409);
        }
        if ($transaction->currency !== $outlet->currency) {
            throw new ApiException('currency_not_supported', __('Seuls les montants en :currency sont acceptés.', ['currency' => $outlet->currency]), 422);
        }

        $expiresAt = now()->addHours((int) $this->settings->value('withdrawal_code_ttl_hours'));

        for ($attempt = 1; ; $attempt++) {
            $code = self::generate();

            try {
                PosWithdrawalCode::create([
                    'payment_transaction_id' => $transaction->id,
                    'outlet_id' => $outlet->id,
                    'code_hash' => self::hash($code, $key),
                    'expires_at' => $expiresAt,
                ]);

                return $code;
            } catch (UniqueConstraintViolationException $collision) {
                // Même code qu'un autre retrait (une chance sur des milliards) : on en tire un autre.
                if ($attempt >= self::ISSUE_ATTEMPTS) {
                    throw $collision;
                }
            }
        }
    }

    /**
     * Lecture d'un code au guichet : ce que le caissier doit vérifier sur la pièce présentée (§ 2.5, étape 5).
     *
     * @return array{code: PosWithdrawalCode, transaction: PaymentTransaction, customer: User, document_type: KycDocumentType, approval_required: bool}
     *
     * @throws ApiException conditions 1 à 6 du § 5.1 | withdrawals_suspended | withdrawal_codes_unavailable
     *                      | withdrawal_codes_locked | withdrawal_code_invalid | customer_unavailable
     */
    public function lookup(User $cashier, PosRegister $register, string $code): array
    {
        // Mêmes conditions que le retrait lui-même, sauf le montant : pas de lecture sans droit de payer un retrait.
        $this->gate->assertCanOperate($cashier, $register, PosOperation::Withdrawal);

        if (! config('payments.withdrawals.enabled')) {
            $this->gate->traceRefusal($cashier, $register, PosOperation::Withdrawal, null, 'withdrawals_suspended');

            throw new ApiException('withdrawals_suspended', __('Retraits suspendus.'), 409);
        }

        $key = self::key();
        if ($key === null) {
            $this->gate->traceRefusal($cashier, $register, PosOperation::Withdrawal, null, 'withdrawal_codes_unavailable');

            throw self::unavailable();
        }

        $outlet = PosOutlet::findOrFail($register->outlet_id);

        // Sous verrou de la caisse : le compte des codes faux et le blocage ne laissent passer aucune saisie simultanée.
        // Rien n'est levé dans la transaction : refus et alertes restent écrits, l'erreur part après.
        $outcome = DB::transaction(function () use ($cashier, $register, $outlet, $code, $key) {
            PosRegister::whereKey($register->id)->lockForUpdate()->first();

            if (($until = $this->lockedUntil($register)) !== null) {
                return ['locked' => $until];
            }

            $digits = self::normalize($code);
            $found = $digits === null ? null
                : PosWithdrawalCode::where('code_hash', self::hash($digits, $key))->with('transaction')->first();

            if (($reason = self::refusal($found, $outlet, $digits)) !== null) {
                $this->audit->record(AuditAction::PosWithdrawalCodeRefused, $outlet, $register, actor: $cashier,
                    result: 'refused', metadata: ['reason' => $reason]);

                $failures = $this->recentFailures($register);
                if ($failures >= (int) config('pos.withdrawal_codes.max_failures')) {
                    $this->audit->record(AuditAction::PosWithdrawalCodesLocked, $outlet, $register, actor: $cashier,
                        result: 'refused', metadata: ['failures' => $failures, 'minutes' => (int) config('pos.withdrawal_codes.lock_minutes')]);
                }

                return ['invalid' => true];
            }

            /** @var PosWithdrawalCode $found */
            $transaction = $found->transaction;
            $customer = User::with('profile')->find($transaction->user_id);
            $documentType = $customer === null ? null : self::validatedDocument($customer);

            if ($customer === null || $documentType === null || $customer->kyc_status !== KycStatus::Approved
                || ! PosCustomers::eligible($customer, $outlet->currency)) {
                return ['unavailable' => true];
            }

            $approvalRequired = $this->approvalRequired($transaction->amount_minor);
            $this->audit->record(AuditAction::PosWithdrawalCodeChecked, $outlet, $register, actor: $cashier,
                metadata: ['amount_minor' => $transaction->amount_minor, 'approval_required' => $approvalRequired],
                reference: $transaction->reference);

            return ['code' => $found, 'transaction' => $transaction, 'customer' => $customer,
                'document_type' => $documentType, 'approval_required' => $approvalRequired];
        });

        if (isset($outcome['locked'])) {
            $this->gate->traceRefusal($cashier, $register, PosOperation::Withdrawal, null, 'withdrawal_codes_locked');
            $seconds = max(1, (int) ceil(now()->diffInSeconds($outcome['locked'])));

            throw new ApiException('withdrawal_codes_locked',
                __('Trop de codes faux sur cette caisse : saisie des codes bloquée jusqu\'à :time. L\'Admin du point de vente est prévenu et peut lever ce blocage.',
                    ['time' => $outcome['locked']->copy()->timezone('America/Port-au-Prince')->format('H:i')]),
                429, ['retry_after_seconds' => $seconds], ['Retry-After' => (string) $seconds]);
        }
        if (isset($outcome['invalid'])) {
            throw new ApiException('withdrawal_code_invalid', __('Code invalide ou expiré.'), 422);
        }
        if (isset($outcome['unavailable'])) {
            $this->gate->traceRefusal($cashier, $register, PosOperation::Withdrawal, null, 'customer_unavailable');

            throw new ApiException('customer_unavailable', __('Ce retrait ne peut pas être payé au guichet. Le client doit se renseigner depuis son compte.'), 422);
        }

        return $outcome;
    }

    /** Au-delà du seuil fixé par le Super Admin, l'Admin PDV valide ; seuil non fixé : toujours (§ 2.4, comportement prudent). */
    public function approvalRequired(int $amountMinor): bool
    {
        $threshold = $this->settings->value('withdrawal_approval_threshold_minor');

        return $threshold === null || $amountMinor > $threshold;
    }

    /** Fin du blocage de la saisie sur cette caisse, ou null si elle n'est pas bloquée (ou débloquée par l'Admin PDV). */
    public function lockedUntil(PosRegister $register): ?Carbon
    {
        $lock = $this->activeLock($register);

        return $lock === null ? null : $lock->created_at->copy()->addMinutes((int) config('pos.withdrawal_codes.lock_minutes'));
    }

    /**
     * Blocage en cours sur cette caisse : le dernier de la fenêtre lock_minutes, s'il n'a pas été levé depuis par l'Admin
     * PDV. L'ordre des lignes du journal (id) départage les événements de la même seconde.
     */
    public function activeLock(PosRegister $register): ?PosAuditEntry
    {
        $lock = $this->entries($register, AuditAction::PosWithdrawalCodesLocked)
            ->where('created_at', '>', now()->subMinutes((int) config('pos.withdrawal_codes.lock_minutes')))
            ->orderByDesc('id')
            ->first();

        if ($lock === null || $this->entries($register, AuditAction::PosWithdrawalCodesUnlocked)->where('id', '>', $lock->id)->exists()) {
            return null;
        }

        return $lock;
    }

    /**
     * Levée du blocage par l'Admin du PDV (spec § 2.5, décidé le 09/12) : code MFA courant (anti-rejeu, échecs comptés),
     * motif, jamais sur un blocage causé par ses propres saisies, pos.withdrawal_codes.max_unlocks_per_day par caisse et
     * par journée d'Haïti. Tracé (pos.withdrawal_codes_unlocked) ; la saisie reprend avec une série d'essais complète.
     *
     * @throws ApiException withdrawal_codes_not_locked | withdrawal_unlock_own | withdrawal_unlock_limit | invalid_mfa_code
     */
    public function unlock(User $admin, PosRegister $register, string $mfaCode, string $reason, Session $session): AuditLog
    {
        $outlet = PosOutlet::findOrFail($register->outlet_id);

        // Contrôles avant le code MFA : un code n'est consommé que pour un déblocage possible. Un refus est tracé (§ 14).
        try {
            $this->assertUnlockable($admin, $register);
        } catch (ApiException $refusal) {
            $this->audit->adminActionRefused($admin, $outlet, $register, 'unlock', $refusal, $reason);

            throw $refusal;
        }

        // Hors transaction : un échec du code reste tracé (et compté) même si la demande s'arrête là.
        $this->mfa->confirmCode($admin, $mfaCode, $session);

        return DB::transaction(function () use ($admin, $register, $outlet, $reason) {
            PosRegister::whereKey($register->id)->lockForUpdate()->first();
            $lock = $this->assertUnlockable($admin, $register);

            return $this->audit->record(AuditAction::PosWithdrawalCodesUnlocked, $outlet, $register, reason: $reason, actor: $admin,
                metadata: ['locked_at' => $lock->created_at->toIso8601String(), 'lock_entry_id' => $lock->id]);
        });
    }

    /** Nombre de déblocages de cette caisse depuis minuit (heure d'Haïti). */
    public function unlocksToday(PosRegister $register): int
    {
        $midnight = Carbon::now((string) config('app.display_timezone', 'UTC'))->startOfDay()->utc();

        return $this->entries($register, AuditAction::PosWithdrawalCodesUnlocked)->where('created_at', '>=', $midnight)->count();
    }

    /**
     * Vrai si l'utilisateur a saisi l'un des codes faux de la série qui a mené à ce blocage, pas seulement le dernier :
     * même fenêtre et même repère (blocage ou levée précédents) que le compte de recentFailures().
     */
    public function lockInvolves(PosAuditEntry $lock, User $user): bool
    {
        if ((int) $lock->actor_id === (int) $user->id) {
            return true;
        }

        $sameRegister = fn () => PosAuditEntry::where('outlet_id', $lock->outlet_id)->where('register_id', $lock->register_id)
            ->where('id', '<', $lock->id);

        $previous = $sameRegister()
            ->whereIn('action', [AuditAction::PosWithdrawalCodesLocked->value, AuditAction::PosWithdrawalCodesUnlocked->value])
            ->max('id');

        return $sameRegister()
            ->where('action', AuditAction::PosWithdrawalCodeRefused->value)
            ->where('actor_id', $user->id)
            ->where('created_at', '>=', $lock->created_at->copy()->subMinutes((int) config('pos.withdrawal_codes.lock_minutes')))
            ->when($previous !== null, fn ($q) => $q->where('id', '>', $previous))
            ->exists();
    }

    private function assertUnlockable(User $admin, PosRegister $register): PosAuditEntry
    {
        $lock = $this->activeLock($register)
            ?? throw new ApiException('withdrawal_codes_not_locked', __('La saisie des codes n\'est pas bloquée sur cette caisse.'), 409);

        if ($this->lockInvolves($lock, $admin)) {
            throw new ApiException('withdrawal_unlock_own', __('Vous ne pouvez pas lever un blocage causé par vos propres saisies.'), 403);
        }

        $max = (int) config('pos.withdrawal_codes.max_unlocks_per_day');
        if ($this->unlocksToday($register) >= $max) {
            throw new ApiException('withdrawal_unlock_limit',
                __('Déjà :max déblocages aujourd\'hui sur cette caisse : attendez la fin du blocage.', ['max' => $max]), 429);
        }

        return $lock;
    }

    /** @return Builder<PosAuditEntry> */
    private function entries(PosRegister $register, AuditAction $action): Builder
    {
        return PosAuditEntry::where('outlet_id', $register->outlet_id)->where('register_id', $register->id)->where('action', $action->value);
    }

    /** « 123 456 7890 » : lisible à voix haute et au clavier du POS. */
    public static function format(string $code): string
    {
        return substr($code, 0, 3).' '.substr($code, 3, 3).' '.substr($code, 6);
    }

    /**
     * Codes faux sur cette caisse dans la fenêtre, après le dernier blocage ou déblocage. Comparé par l'ordre du journal
     * (id), pas par l'heure : le 5e code faux et son blocage tombent dans la même seconde, et ce code ne doit pas
     * compter pour la série suivante.
     */
    private function recentFailures(PosRegister $register): int
    {
        $marker = PosAuditEntry::where('outlet_id', $register->outlet_id)->where('register_id', $register->id)
            ->whereIn('action', [AuditAction::PosWithdrawalCodesLocked->value, AuditAction::PosWithdrawalCodesUnlocked->value])
            ->max('id');

        return $this->entries($register, AuditAction::PosWithdrawalCodeRefused)
            ->where('created_at', '>=', now()->subMinutes((int) config('pos.withdrawal_codes.lock_minutes')))
            ->when($marker !== null, fn ($q) => $q->where('id', '>', $marker))
            ->count();
    }

    /** Raison d'un refus, pour le journal seulement ; null = code utilisable dans ce PDV. */
    private static function refusal(?PosWithdrawalCode $found, PosOutlet $outlet, ?string $digits): ?string
    {
        $transaction = $found?->transaction;

        return match (true) {
            $digits === null => 'format',
            $found === null || $transaction === null => 'unknown',
            (int) $found->outlet_id !== (int) $outlet->id => 'other_outlet',
            $found->isPaid() => 'paid',
            $found->isExpired() => 'expired',
            $transaction->direction !== PaymentDirection::Payout || $transaction->provider !== self::PROVIDER => 'unknown',
            $transaction->status !== PaymentStatus::Pending => 'not_pending',
            default => null,
        };
    }

    /** Code encore utilisable dans ce PDV : pas payé, pas expiré, retrait toujours en attente (validation, paiement). */
    public static function usable(PosWithdrawalCode $code, PosOutlet $outlet): bool
    {
        return self::refusal($code, $outlet, 'lu') === null;
    }

    /** Type de la dernière pièce validée au KYC : la seule que le caissier accepte (§ 2.5). */
    public static function validatedDocument(User $customer): ?KycDocumentType
    {
        return KycSubmission::where('user_id', $customer->id)->where('status', KycSubmissionStatus::Approved->value)
            ->orderByDesc('decided_at')->orderByDesc('id')->first()?->document_type;
    }

    /** Chiffres seulement (espaces et tirets ignorés), exactement CODE_LENGTH ; sinon null. */
    private static function normalize(string $code): ?string
    {
        $digits = preg_replace('/[\s\-]+/u', '', $code) ?? '';

        return preg_match('/^\d{'.self::CODE_LENGTH.'}$/', $digits) === 1 ? $digits : null;
    }

    private static function generate(): string
    {
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= (string) random_int(0, 9);
        }

        return $code;
    }

    private static function hash(string $digits, string $key): string
    {
        return hash_hmac('sha256', $digits, $key);
    }

    /** Clé dédiée (G4), d'au moins 32 caractères ; sans elle, aucun code n'est créé ni lu. */
    private static function key(): ?string
    {
        $key = config('pos.withdrawal_codes.key');

        return is_string($key) && strlen($key) >= 32 ? $key : null;
    }

    private static function unavailable(): ApiException
    {
        return new ApiException('withdrawal_codes_unavailable', __('Le retrait en point de vente n\'est pas disponible pour le moment.'), 503);
    }
}
