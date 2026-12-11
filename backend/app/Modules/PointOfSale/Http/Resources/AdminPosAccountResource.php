<?php

namespace App\Modules\PointOfSale\Http\Resources;

use App\Models\User;
use App\Modules\Admin\Http\Resources\AdminUserResource;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosStaff;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Compte d'un point de vente vu par le Super Admin (V2-H05-2) : liste fermée de champs. Téléphone et email complets
 * seulement avec users.view_personal_data, masqués sinon, comme la fiche d'un compte (D-07). Relations posées par le
 * contrôleur : posStaff (caissier) et posOutlets (Admin PDV).
 *
 * @mixin User
 */
class AdminPosAccountResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $full = $request->user()?->hasPermission('users.view_personal_data') ?? false;
        /** @var PosStaff|null $staff */
        $staff = $this->relationLoaded('posStaff') ? $this->getRelation('posStaff') : null;
        $outlets = $this->relationLoaded('posOutlets') ? $this->getRelation('posOutlets') : collect();

        return [
            'id' => (string) $this->id,
            'type' => $this->account_type->value,
            'name' => $this->name,
            'phone' => $full ? $this->phone : AdminUserResource::maskPhone($this->phone),
            'email' => $full ? $this->email : AdminUserResource::maskEmail($this->email),
            'status' => $this->status->value,
            'mfa_enabled' => $this->mfa_confirmed_at !== null,
            // Caissier : son PDV et son statut dans ce PDV. Admin PDV : les PDV dont il est l'Admin.
            'outlet' => $staff === null ? null : self::outlet($staff->outlet),
            'staff_status' => $staff?->status->value,
            'outlets' => $outlets->map(fn (PosOutlet $o) => self::outlet($o))->values(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /** @return array{id: string, code: string, name: string, status: string} */
    private static function outlet(PosOutlet $outlet): array
    {
        return ['id' => (string) $outlet->id, 'code' => $outlet->code, 'name' => $outlet->name, 'status' => $outlet->status->value];
    }
}
