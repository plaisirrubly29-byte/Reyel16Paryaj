<?php

namespace App\Modules\PointOfSale\Http\Resources;

use App\Modules\PointOfSale\Models\PosOutlet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * PDV vu par le Super Admin (V2-H05) : liste fermée de champs, Admin PDV en nom seulement (pas de téléphone ni
 * d'email : la fiche du compte reste derrière users.view).
 *
 * @mixin PosOutlet
 */
class AdminPosOutletResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'address' => $this->address,
            'status' => $this->status->value,
            'currency' => $this->currency,
            'admin' => $this->admin === null ? null : ['id' => (string) $this->admin->id, 'name' => $this->admin->name],
            'registers_count' => $this->whenCounted('registers'),
            'cashiers_count' => $this->whenCounted('staff'),
            'activated_at' => $this->activated_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
