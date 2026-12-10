<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\PointOfSale\Enums\OutletStatus;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Enums\RegisterStatus;
use App\Modules\PointOfSale\Enums\StaffStatus;
use App\Modules\PointOfSale\Models\PosAssignmentPermission;
use App\Modules\PointOfSale\Models\PosCashSession;
use App\Modules\PointOfSale\Models\PosCounterOperation;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosRegisterBlock;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Support\Http\ApiException;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Point de passage unique des opérations au guichet (V2-H10, spec § 5.1, § 6.4, § 13 et § 14, choix N1 à N6).
 * Aucune opération (dépôt, retrait, pari, paiement, annulation : V2-H11 à V2-H18) ne s'exécute par un autre chemin.
 *
 * Dans une seule transaction, verrous toujours dans le même ordre (N3) : PDV en lecture partagée, caisse, session,
 * puis ce que l'opération verrouille elle-même (portefeuille, ticket). Les sept conditions, dans cet ordre (N2) :
 *  1. PDV actif .................................................. outlet_not_active (409)
 *  2. caisse active et non bloquée entièrement .................. register_inactive | register_blocked (409)
 *  3. compte actif dans ce PDV et attribué à la caisse ........... not_assigned (403)
 *  4. permission de l'opération ................................. operation_not_permitted (403)
 *  5. opération non bloquée ..................................... operation_blocked (409)
 *  6. session de caisse ouverte (ce compte, cette caisse) ........ session_required (409)
 *  7. montant et devise ......................................... amount_invalid | currency_not_supported (422)
 * Les conditions 3 et 4 sont relues sous verrou, statut du compte compris : une suspension, une désactivation ou un
 * retrait de permission simultané gagne.
 *
 * Idempotence (N4) : clé unique par caissier ; même clé et même requête = l'opération déjà faite, rien n'est refait ;
 * même clé, autre requête = idempotency_key_reused. Tout refus annule la transaction, puis est tracé (N6).
 */
class PosOperationGate
{
    public function __construct(
        private readonly PosCash $cash,
        private readonly PosAudit $audit,
        private readonly PosAccess $access,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  champs propres à l'opération (compte client, ticket…), pour l'empreinte
     * @param  Closure(PosOperationContext): array<string, mixed>  $work  logique de l'opération, dans la transaction ;
     *                                                                    renvoie les détails à écrire dans l'audit
     *
     * @throws ApiException refus (codes ci-dessus, ou ceux de l'opération) | idempotency_key_reused
     */
    public function run(
        User $actor,
        PosRegister $register,
        PosOperation $operation,
        int $amountMinor,
        string $currency,
        string $idempotencyKey,
        array $payload,
        Closure $work,
        ?string $reason = null,
    ): PosCounterOperation {
        if (! $operation->isFinancial()) {
            throw new LogicException('La consultation passe par authorizeConsultation(), pas par run().');
        }

        $key = strtolower($idempotencyKey);
        $fingerprint = hash('sha256', json_encode([$operation->value, $register->id, $amountMinor, $currency, $payload], JSON_THROW_ON_ERROR));

        try {
            if (($existing = $this->replayed($actor, $key, $fingerprint)) !== null) {
                return $existing;
            }

            return DB::transaction(fn () => $this->execute($actor, $register, $operation, $amountMinor, $currency, $key, $fingerprint, $work, $reason));
        } catch (UniqueConstraintViolationException $e) {
            // Deux envois simultanés de la même clé : la contrainte unique a arrêté le second.
            if (($existing = $this->replayed($actor, $key, $fingerprint)) !== null) {
                return $existing;
            }

            throw $e;
        } catch (ApiException $e) {
            $this->refused($actor, $register, $operation, $amountMinor, $e->errorCode, 'refused');

            throw $e;
        } catch (Throwable $e) {
            $this->refused($actor, $register, $operation, $amountMinor, 'error', 'failed');

            throw $e;
        }
    }

    /**
     * Consultation (N5) : attribution à la caisse et permission « consultation » seulement ; ni session, ni blocage,
     * et possible sur un PDV suspendu. Rien n'est écrit, sauf un refus.
     *
     * $permission : la permission exigée pour lire, « consultation » par défaut ; « retrait » pour suivre une demande
     * de validation d'un retrait (V2-H12, décidé le 10/12), sans session ni blocage comme toute lecture.
     *
     * @throws ApiException not_assigned | operation_not_permitted
     */
    public function authorizeConsultation(User $actor, PosRegister $register, PosOperation $permission = PosOperation::View): PosRegisterAssignment
    {
        try {
            $outlet = PosOutlet::whereKey($register->outlet_id)->firstOrFail();
            $assignment = $this->assignment($actor, $outlet, $register, lock: false);
            $this->assertPermitted($assignment, $permission, lock: false);

            return $assignment;
        } catch (ApiException $e) {
            $this->refused($actor, $register, $permission, null, $e->errorCode, 'refused');

            throw $e;
        }
    }

    /**
     * Conditions 1 à 6 sans opération (V2-H11, choix O2) : ce qu'une étape préalable exige, comme la recherche du compte
     * d'un client avant un dépôt. Rien n'est écrit, sauf un refus.
     *
     * @throws ApiException codes des conditions 1 à 6
     */
    public function assertCanOperate(User $actor, PosRegister $register, PosOperation $operation): PosRegisterAssignment
    {
        if (! $operation->isFinancial()) {
            throw new LogicException('La consultation passe par authorizeConsultation().');
        }

        try {
            return DB::transaction(fn () => $this->conditions($actor, $register, $operation)['assignment']);
        } catch (ApiException $e) {
            $this->refused($actor, $register, $operation, null, $e->errorCode, 'refused');

            throw $e;
        }
    }

    /**
     * Refus décidé avant la porte (ex. jeton de recherche du client invalide, V2-H11) : tracé comme les refus de la
     * porte (N6), pour qu'aucune tentative ne passe sans trace (revue de sécurité, lot 2).
     */
    public function traceRefusal(User $actor, PosRegister $register, PosOperation $operation, ?int $amountMinor, string $code): void
    {
        $this->refused($actor, $register, $operation, $amountMinor, $code, 'refused');
    }

    /** @param Closure(PosOperationContext): array<string, mixed> $work */
    private function execute(User $actor, PosRegister $register, PosOperation $operation, int $amountMinor, string $currency,
        string $key, string $fingerprint, Closure $work, ?string $reason): PosCounterOperation
    {
        ['outlet' => $outlet, 'register' => $register, 'assignment' => $assignment, 'session' => $session]
            = $this->conditions($actor, $register, $operation);

        // 7. Montant et devise (déjà validés par PosOperationRequest ; revérifiés ici pour tout appel interne).
        if ($amountMinor <= 0 || $amountMinor > (int) config('pos.operations.max_amount_minor')) {
            throw new ApiException('amount_invalid', __('Montant invalide.'), 422);
        }
        if ($currency !== $outlet->currency || $currency !== $session->currency) {
            throw new ApiException('currency_not_supported', __('Seuls les montants en :currency sont acceptés.', ['currency' => $outlet->currency]), 422);
        }

        $context = new PosOperationContext($actor, $outlet, $register, $session, $assignment, $operation, $amountMinor,
            $currency, $this->newReference(), $this->access->actingAs($actor, $register->id));

        $details = $work($context);

        $record = PosCounterOperation::create([
            'reference' => $context->reference,
            'outlet_id' => $outlet->id,
            'register_id' => $register->id,
            'session_id' => $session->id,
            'cashier_id' => $actor->id,
            'acting_as' => $context->actingAs,
            'type' => $operation,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'idempotency_key' => $key,
            'request_fingerprint' => $fingerprint,
        ]);

        $this->audit->record(self::auditAction($operation), $outlet, $register, subject: $record, actor: $actor, reason: $reason,
            after: ['reference' => $record->reference, 'amount_minor' => $amountMinor, 'currency' => $currency, 'session_id' => $session->id] + $details,
            reference: $record->reference);

        return $record;
    }

    /**
     * Conditions 1 à 6, sous verrou, dans la transaction en cours.
     *
     * @return array{outlet: PosOutlet, register: PosRegister, assignment: PosRegisterAssignment, session: PosCashSession}
     */
    private function conditions(User $actor, PosRegister $register, PosOperation $operation): array
    {
        // 1. PDV actif — lecture partagée : les caisses d'un même PDV ne s'attendent pas, mais un changement de statut
        //    du PDV (verrou exclusif) attend la fin des opérations en cours.
        $outlet = PosOutlet::whereKey($register->outlet_id)->sharedLock()->firstOrFail();
        if ($outlet->status !== OutletStatus::Active) {
            throw new ApiException('outlet_not_active', __('Ce point de vente n\'est pas ouvert.'), 409);
        }

        // 2. Caisse active et non bloquée entièrement (verrou exclusif : comme la pose d'un blocage, § 6.4).
        $register = PosRegister::whereKey($register->id)->lockForUpdate()->firstOrFail();
        if ($register->status !== RegisterStatus::Active) {
            throw new ApiException('register_inactive', __('Cette caisse est désactivée.'), 409);
        }

        $blocks = PosBlocks::summary(PosRegisterBlock::active()->where('register_id', $register->id)->get());
        if ($blocks['register']) {
            throw new ApiException('register_blocked', __('Cette caisse est bloquée par le Super Admin.'), 409);
        }

        // 3 et 4. Compte attribué et permission, relus sous verrou.
        $assignment = $this->assignment($actor, $outlet, $register, lock: true);
        $this->assertPermitted($assignment, $operation, lock: true);

        // 5. Opération non bloquée.
        if (in_array($operation->value, $blocks['operations'], true)) {
            throw new ApiException('operation_blocked', __('Cette opération est bloquée sur cette caisse par le Super Admin.'), 409);
        }

        // 6. Session ouverte (verrouillée jusqu'à la fin).
        $session = $this->cash->assertSessionOpen($register, $actor);

        return ['outlet' => $outlet, 'register' => $register, 'assignment' => $assignment, 'session' => $session];
    }

    /**
     * Condition 3 : un caissier actif de ce PDV, ou l'Admin de ce PDV (qui agit alors comme caissier), attribué à la
     * caisse.
     *
     * @throws ApiException not_assigned
     */
    private function assignment(User $actor, PosOutlet $outlet, PosRegister $register, bool $lock): PosRegisterAssignment
    {
        $member = match ($actor->account_type) {
            AccountType::Cashier => PosStaff::where('user_id', $actor->id)->where('outlet_id', $outlet->id)
                ->where('status', StaffStatus::Active->value)
                ->when($lock, fn ($q) => $q->sharedLock())
                ->exists(),
            AccountType::PosAdmin => (int) $outlet->admin_user_id === (int) $actor->id,
            default => false,
        };

        $assignment = $member && $this->accountActive($actor, $lock)
            ? PosRegisterAssignment::where('register_id', $register->id)->where('user_id', $actor->id)
                ->when($lock, fn ($q) => $q->sharedLock())
                ->first()
            : null;

        if ($assignment === null) {
            throw new ApiException('not_assigned', __('Cette caisse ne vous est pas attribuée.'), 403);
        }

        return $assignment;
    }

    /**
     * Statut du compte : sous verrou, relu en base (revue de sécurité, lot 2). Le compte chargé au début de la requête
     * peut avoir été suspendu depuis ; la suspension simultanée gagne, comme la désactivation dans le PDV.
     */
    private function accountActive(User $actor, bool $lock): bool
    {
        if (! $lock) {
            return $actor->status->canAuthenticate();
        }

        $fresh = User::whereKey($actor->id)->sharedLock()->first(['id', 'status']);

        return $fresh !== null && $fresh->status->canAuthenticate();
    }

    /** @throws ApiException operation_not_permitted */
    private function assertPermitted(PosRegisterAssignment $assignment, PosOperation $operation, bool $lock): void
    {
        $permitted = PosAssignmentPermission::where('assignment_id', $assignment->id)->where('operation', $operation->value)
            ->when($lock, fn ($q) => $q->sharedLock())
            ->exists();

        if (! $permitted) {
            throw new ApiException('operation_not_permitted', __('Vous n\'avez pas la permission pour cette opération.'), 403);
        }
    }

    /** @throws ApiException idempotency_key_reused */
    private function replayed(User $actor, string $key, string $fingerprint): ?PosCounterOperation
    {
        $existing = PosCounterOperation::where('cashier_id', $actor->id)->where('idempotency_key', $key)->first();

        if ($existing === null) {
            return null;
        }

        if (! hash_equals($existing->request_fingerprint, $fingerprint)) {
            throw new ApiException('idempotency_key_reused', __('Cette clé d\'idempotence a déjà servi pour une autre opération.'), 409);
        }

        $existing->replayed = true;

        return $existing;
    }

    /**
     * Refus ou échec tracé après l'annulation de la transaction (N6, spec § 14.6), visible de l'Admin du PDV. Un
     * problème d'écriture ici ne masque jamais l'erreur d'origine.
     *
     * @param  'refused'|'failed'  $result
     */
    private function refused(User $actor, PosRegister $register, PosOperation $operation, ?int $amountMinor, string $code, string $result): void
    {
        try {
            $outlet = PosOutlet::find($register->outlet_id);

            if ($outlet !== null) {
                $this->audit->record(AuditAction::PosOperationRefused, $outlet, $register, actor: $actor, result: $result,
                    metadata: ['operation' => $operation->value, 'code' => $code, 'amount_minor' => $amountMinor]);
            }
        } catch (Throwable $e) {
            Log::error('pos.operation_refused non enregistré', ['code' => $code, 'error' => $e->getMessage()]);
        }
    }

    /** POS-AAAAMMJJ-XXXXXXXXXX : 10 caractères sans 0, O, 1, I ni L (lisibles sur un reçu), unique en base. */
    private function newReference(): string
    {
        $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
        $suffix = '';
        for ($i = 0; $i < 10; $i++) {
            $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return 'POS-'.now('America/Port-au-Prince')->format('Ymd').'-'.$suffix;
    }

    private static function auditAction(PosOperation $operation): AuditAction
    {
        return match ($operation) {
            PosOperation::Deposit => AuditAction::PosDeposit,
            PosOperation::Withdrawal => AuditAction::PosWithdrawal,
            PosOperation::Bet => AuditAction::PosBet,
            PosOperation::Payout => AuditAction::PosPayout,
            PosOperation::Cancel => AuditAction::PosCancel,
            PosOperation::View => throw new LogicException('La consultation n\'est pas une opération enregistrée.'),
        };
    }
}
