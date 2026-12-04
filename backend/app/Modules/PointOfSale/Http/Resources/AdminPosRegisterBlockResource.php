<?php

namespace App\Modules\PointOfSale\Http\Resources;

use App\Modules\PointOfSale\Models\PosRegisterBlock;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Blocage vu par le Super Admin (V2-H07, spec § 6.3) : motif, auteur, date, statut, levée.
 *
 * @mixin PosRegisterBlock
 */
class AdminPosRegisterBlockResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'register_id' => (string) $this->register_id,
            'scope' => $this->operation === null ? 'register' : 'operation',
            'operation' => $this->operation?->value,
            'status' => $this->isActive() ? 'active' : 'lifted',
            'reason' => $this->reason,
            'blocked_by' => ['id' => (string) $this->blocked_by, 'name' => $this->blocker?->name],
            'blocked_at' => $this->blocked_at->toIso8601String(),
            'lifted_by' => $this->lifted_by === null ? null : ['id' => (string) $this->lifted_by, 'name' => $this->lifter?->name],
            'lifted_at' => $this->lifted_at?->toIso8601String(),
            'lift_reason' => $this->lift_reason,
        ];
    }
}
