<?php

namespace App\Modules\PointOfSale\Http\Resources;

use App\Modules\PointOfSale\Models\PosStaff;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Caissier d'un PDV vu par son Admin PDV (V2-H06) : nom, statut et caisses attribuées. Ni téléphone ni email : les
 * données personnelles restent au Super Admin.
 *
 * @mixin PosStaff
 */
class PosStaffResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->user_id,
            'name' => $this->user?->name,
            'status' => $this->status->value,
            'register_ids' => $this->whenLoaded('assignments', fn () => $this->assignments
                ->map(fn ($a) => (string) $a->register_id)->sort()->values()->all()),
        ];
    }
}
