<?php

namespace App\Modules\PointOfSale\Http\Resources;

use App\Modules\PointOfSale\Models\PosRegisterBlock;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Blocage en cours vu par l'Admin PDV (V2-H07, spec § 7, L5) : caisse, opération et date. Ni le motif ni son auteur :
 * le motif peut viser l'Admin PDV ou ses caissiers.
 *
 * @mixin PosRegisterBlock
 */
class PosRegisterBlockResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'register' => ['id' => (string) $this->register_id, 'code' => $this->register?->code],
            'scope' => $this->operation === null ? 'register' : 'operation',
            'operation' => $this->operation?->value,
            'blocked_at' => $this->blocked_at->toIso8601String(),
        ];
    }
}
