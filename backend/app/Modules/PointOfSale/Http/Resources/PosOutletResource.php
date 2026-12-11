<?php

namespace App\Modules\PointOfSale\Http\Resources;

use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Services\PosAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * PDV vu depuis l'espace /pos (V2-H04) : liste fermée de champs. Ni le compte technique, ni l'auteur de la création.
 *
 * @mixin PosOutlet
 */
class PosOutletResource extends JsonResource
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
            'activated_at' => $this->activated_at?->toIso8601String(),
            // Rôle du compte connecté dans ce PDV : le frontend affiche l'espace Admin PDV ou Caissier.
            'role' => app(PosAccess::class)->isOutletAdmin($request->user(), $this->resource) ? 'pos_admin' : 'cashier',
        ];
    }
}
