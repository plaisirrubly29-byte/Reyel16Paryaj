<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\IdentityAccess\Services\MfaService;
use App\Modules\PointOfSale\Models\PosAuditEntry;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosWithdrawalApproval;
use App\Modules\PointOfSale\Models\PosWithdrawalCode;
use App\Support\Http\ApiException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Validation d'un retrait au guichet par l'Admin du PDV (V2-H12, spec § 2.4, décidé le 10/12) : au-delà du seuil du
 * Super Admin (ou pour tout retrait si le seuil n'est pas fixé), le caissier demande ; l'Admin de ce PDV valide (code
 * MFA du moment + motif) ou refuse (motif). Jamais sur sa propre demande. La validation vaut pour ce code seulement et
 * tombe s'il n'est plus utilisable (payé, expiré, retrait annulé). Le paiement (2e partie b) exigera isApproved().
 *
 * Demandes rattachées au PDV : un nouvel Admin reçoit les demandes en attente (§ 1, remplacement).
 */
class PosWithdrawalApprovals
{
    public function __construct(
        private readonly PosWithdrawalCodes $codes,
        private readonly PosAudit $audit,
        private readonly MfaService $mfa,
    ) {}

    /**
     * Demande du caissier, après une nouvelle lecture du code (mêmes contrôles et même anti-essais que la lecture).
     * Une demande déjà en attente ou validée pour ce code est renvoyée telle quelle : pas de doublon.
     *
     * @throws ApiException conditions de la lecture | withdrawal_approval_not_required
     */
    public function request(User $cashier, PosRegister $register, string $code): PosWithdrawalApproval
    {
        $read = $this->codes->lookup($cashier, $register, $code);
        if (! $read['approval_required']) {
            throw new ApiException('withdrawal_approval_not_required', __('Ce retrait ne demande pas de validation de l\'Admin du point de vente.'), 409);
        }

        /** @var PosWithdrawalCode $withdrawalCode */
        $withdrawalCode = $read['code'];
        $outlet = PosOutlet::findOrFail($register->outlet_id);

        return DB::transaction(function () use ($cashier, $register, $outlet, $withdrawalCode, $read) {
            PosWithdrawalCode::whereKey($withdrawalCode->id)->lockForUpdate()->first();

            $current = PosWithdrawalApproval::where('withdrawal_code_id', $withdrawalCode->id)
                ->whereIn('status', [PosWithdrawalApproval::PENDING, PosWithdrawalApproval::APPROVED])
                ->orderByDesc('id')->first();
            if ($current !== null) {
                return $current;
            }

            $approval = PosWithdrawalApproval::create([
                'withdrawal_code_id' => $withdrawalCode->id,
                'outlet_id' => $outlet->id,
                'register_id' => $register->id,
                'requested_by' => $cashier->id,
                'amount_minor' => (int) $read['transaction']->amount_minor,
                'currency' => $read['transaction']->currency,
                'status' => PosWithdrawalApproval::PENDING,
            ]);

            $this->audit->record(AuditAction::PosWithdrawalApprovalRequested, $outlet, $register, actor: $cashier,
                metadata: ['approval_id' => $approval->id, 'amount_minor' => $approval->amount_minor],
                reference: $read['transaction']->reference);

            return $approval;
        });
    }

    /**
     * Validation par l'Admin du PDV : code MFA courant (anti-rejeu, échecs comptés) et motif.
     *
     * @throws ApiException withdrawal_approval_decided | withdrawal_approval_own | withdrawal_code_unusable | invalid_mfa_code
     */
    public function approve(User $admin, PosWithdrawalApproval $approval, string $mfaCode, string $reason, Session $session): PosWithdrawalApproval
    {
        // Contrôles avant le code MFA : un code n'est consommé que pour une validation possible. Un refus est tracé (§ 14).
        $this->assertDecidableOrTrace($admin, $approval, 'approve', $reason);
        // Hors transaction : un échec du code reste tracé (et compté) même si la demande s'arrête là.
        $this->mfa->confirmCode($admin, $mfaCode, $session);

        return $this->decide($admin, $approval, PosWithdrawalApproval::APPROVED, $reason, AuditAction::PosWithdrawalApprovalApproved);
    }

    /**
     * Refus par l'Admin du PDV, motif obligatoire. Le caissier peut redemander (nouvelle demande).
     *
     * @throws ApiException withdrawal_approval_decided | withdrawal_approval_own
     */
    public function refuse(User $admin, PosWithdrawalApproval $approval, string $reason): PosWithdrawalApproval
    {
        $this->assertDecidableOrTrace($admin, $approval, 'refuse', $reason, requireUsable: false);

        return $this->decide($admin, $approval, PosWithdrawalApproval::REFUSED, $reason, AuditAction::PosWithdrawalApprovalRefused);
    }

    /** Dernière demande de ce code (pour l'écran du caissier), ou null. */
    public function latest(PosWithdrawalCode $code): ?PosWithdrawalApproval
    {
        return PosWithdrawalApproval::where('withdrawal_code_id', $code->id)->with('decider:id,name')->orderByDesc('id')->first();
    }

    /** Validée par l'Admin et toujours utilisable : condition du paiement au-delà du seuil (V2-H12, 2e partie b). */
    public function isApproved(PosWithdrawalCode $code): bool
    {
        $outlet = PosOutlet::find($code->outlet_id);

        return $outlet !== null && PosWithdrawalCodes::usable($code, $outlet)
            && $this->latest($code)?->status === PosWithdrawalApproval::APPROVED;
    }

    /**
     * Demandes en attente du PDV dont le code est encore utilisable, plus anciennes d'abord (alertes de l'Admin).
     *
     * @return Collection<int, PosWithdrawalApproval>
     */
    public function pending(PosOutlet $outlet): Collection
    {
        return PosWithdrawalApproval::where('outlet_id', $outlet->id)
            ->where('status', PosWithdrawalApproval::PENDING)
            ->with(['code.transaction', 'register:id,code', 'requester:id,name'])
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->filter(fn (PosWithdrawalApproval $a) => $a->code !== null && PosWithdrawalCodes::usable($a->code, $outlet))
            ->values();
    }

    /**
     * Vrai si l'utilisateur sert ce retrait : il a fait la demande, ou il a lu le code au guichet (une demande déjà en
     * attente est renvoyée telle quelle à qui relit le code, avec le premier demandeur). Contrôle à deux personnes.
     */
    public function involves(User $user, PosWithdrawalApproval $approval): bool
    {
        return (int) $approval->requested_by === (int) $user->id || $this->readBy($user, $approval);
    }

    /** Vrai si l'utilisateur a lu le code de cette demande au guichet (journal pos.withdrawal_code_checked de ce PDV). */
    public function readBy(User $user, PosWithdrawalApproval $approval): bool
    {
        $reference = $approval->code?->transaction?->reference;

        return $reference !== null && PosAuditEntry::where('outlet_id', $approval->outlet_id)
            ->where('action', AuditAction::PosWithdrawalCodeChecked->value)
            ->where('actor_id', $user->id)
            ->where('reference', $reference)
            ->exists();
    }

    private function decide(User $admin, PosWithdrawalApproval $approval, string $status, string $reason, AuditAction $action): PosWithdrawalApproval
    {
        $outlet = PosOutlet::findOrFail($approval->outlet_id);

        return DB::transaction(function () use ($admin, $approval, $status, $reason, $action, $outlet) {
            $locked = PosWithdrawalApproval::whereKey($approval->id)->lockForUpdate()->firstOrFail();
            $this->assertDecidable($admin, $locked, requireUsable: $status === PosWithdrawalApproval::APPROVED);

            $locked->forceFill([
                'status' => $status,
                'decided_by' => $admin->id,
                'decided_at' => now(),
                'decision_reason' => $reason,
            ])->save();

            $register = PosRegister::find($locked->register_id);
            $this->audit->record($action, $outlet, $register, reason: $reason, actor: $admin,
                metadata: ['approval_id' => $locked->id, 'amount_minor' => $locked->amount_minor],
                reference: $locked->code?->transaction?->reference);

            return $locked->load('decider:id,name');
        });
    }

    private function assertDecidableOrTrace(User $admin, PosWithdrawalApproval $approval, string $action, string $reason, bool $requireUsable = true): void
    {
        try {
            $this->assertDecidable($admin, $approval, $requireUsable);
        } catch (ApiException $refusal) {
            $outlet = PosOutlet::findOrFail($approval->outlet_id);
            $this->audit->adminActionRefused($admin, $outlet, PosRegister::find($approval->register_id), $action, $refusal, $reason,
                ['approval_id' => $approval->id]);

            throw $refusal;
        }
    }

    private function assertDecidable(User $admin, PosWithdrawalApproval $approval, bool $requireUsable = true): void
    {
        if ($approval->status !== PosWithdrawalApproval::PENDING) {
            throw new ApiException('withdrawal_approval_decided', __('Cette demande a déjà été traitée.'), 409);
        }
        if ($this->involves($admin, $approval)) {
            throw new ApiException('withdrawal_approval_own', __('Vous ne pouvez pas décider d\'un retrait que vous avez demandé ou lu vous-même au guichet.'), 403);
        }
        $outlet = PosOutlet::findOrFail($approval->outlet_id);
        if ($requireUsable && ($approval->code === null || ! PosWithdrawalCodes::usable($approval->code, $outlet))) {
            throw new ApiException('withdrawal_code_unusable', __('Ce retrait n\'est plus valable (payé, expiré ou annulé).'), 409);
        }
    }
}
