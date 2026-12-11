<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\PointOfSale\Enums\OutletStatus;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterBlock;
use App\Support\Http\ApiException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Blocages d'une caisse par le Super Admin seul (V2-H07, spec § 6) : caisse entière (opération vide) ou une opération
 * financière, motif obligatoire au blocage et à la levée. Un blocage total et des blocages par opération coexistent :
 * lever l'un ne lève pas les autres (L4). Audit réservé au Super Admin : le motif peut viser l'Admin PDV ou ses
 * caissiers (L5). Un PDV fermé ne change plus ; un PDV suspendu se bloque encore (L6).
 */
class PosBlockService
{
    public function __construct(private readonly PosAudit $audit) {}

    /** @throws ApiException already_blocked | outlet_closed */
    public function block(User $actor, PosRegister $register, ?PosOperation $operation, string $reason): PosRegisterBlock
    {
        return DB::transaction(function () use ($actor, $register, $operation, $reason) {
            [$outlet, $register] = $this->lock($register);

            $exists = PosRegisterBlock::active()->where('register_id', $register->id)
                ->when($operation, fn ($q, $o) => $q->where('operation', $o->value), fn ($q) => $q->whereNull('operation'))
                ->exists();

            if ($exists) {
                throw $this->alreadyBlocked();
            }

            try {
                $block = PosRegisterBlock::create([
                    'register_id' => $register->id,
                    'operation' => $operation,
                    'reason' => $reason,
                    'blocked_by' => $actor->id,
                    'blocked_at' => now(),
                ]);
            } catch (QueryException) {
                // Index unique « un seul blocage actif » : filet de sécurité derrière le verrou de la caisse.
                throw $this->alreadyBlocked();
            }

            $this->audit->record(AuditAction::PosRegisterBlocked, $outlet, $register, subject: $block, actor: $actor, reason: $reason,
                after: ['operation' => $operation?->value ?? 'register'], visibleToOutletAdmin: false);

            return $block;
        });
    }

    /** @throws ApiException already_lifted | outlet_closed */
    public function lift(User $actor, PosRegisterBlock $block, string $reason): PosRegisterBlock
    {
        return DB::transaction(function () use ($actor, $block, $reason) {
            [$outlet, $register] = $this->lock($block->register);
            $block = PosRegisterBlock::whereKey($block->id)->lockForUpdate()->firstOrFail();

            if (! $block->isActive()) {
                throw new ApiException('already_lifted', __('Ce blocage est déjà levé.'), 409);
            }

            $block->forceFill(['lifted_by' => $actor->id, 'lifted_at' => now(), 'lift_reason' => $reason])->save();

            $this->audit->record(AuditAction::PosRegisterUnblocked, $outlet, $register, subject: $block, actor: $actor, reason: $reason,
                before: ['operation' => $block->operation?->value ?? 'register'], visibleToOutletAdmin: false);

            return $block;
        });
    }

    /**
     * PDV puis caisse verrouillés (ordre du module) ; un PDV fermé ne change plus.
     *
     * @return array{0: PosOutlet, 1: PosRegister}
     */
    private function lock(PosRegister $register): array
    {
        $outlet = PosOutlet::whereKey($register->outlet_id)->lockForUpdate()->firstOrFail();

        if ($outlet->status === OutletStatus::Closed) {
            throw new ApiException('outlet_closed', __('Ce point de vente est fermé définitivement.'), 409);
        }

        return [$outlet, PosRegister::whereKey($register->id)->lockForUpdate()->firstOrFail()];
    }

    private function alreadyBlocked(): ApiException
    {
        return new ApiException('already_blocked', __('Ce blocage est déjà en place sur cette caisse.'), 409);
    }
}
