<?php

namespace App\Modules\PointOfSale\Http\Resources;

use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Services\PosBlocks;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Caisse attribuée au compte connecté, avec ses opérations permises (V2-H06, spec § 5) : le frontend n'affiche que
 * les boutons permis ; le backend revérifie chaque opération (tâches suivantes).
 *
 * @mixin PosRegisterAssignment
 */
class PosMyRegisterResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->register->id,
            'code' => $this->register->code,
            'name' => $this->register->name,
            'status' => $this->register->status->value,
            'print_profile' => $this->register->print_profile->value,
            'operations' => PosRegisterResource::operations($this->resource),
            // Blocages en cours posés par le Super Admin (V2-H07) : { register: bool, operations: [...] }.
            'blocked' => PosBlocks::summary($this->register->blocks->filter->isActive()),
        ];
    }
}
