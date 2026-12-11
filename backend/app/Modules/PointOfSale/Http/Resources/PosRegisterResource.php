<?php

namespace App\Modules\PointOfSale\Http\Resources;

use App\Modules\PointOfSale\Models\PosAssignmentPermission;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Caisse vue par l'Admin PDV ou le Super Admin (V2-H06, spec § 4) : liste fermée de champs. Les attributions, si
 * chargées, donnent le nom du caissier et ses opérations, jamais son téléphone ni son email.
 *
 * @mixin PosRegister
 */
class PosRegisterResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'status' => $this->status->value,
            'print_profile' => $this->print_profile->value,
            'assignments' => $this->whenLoaded('assignments', fn () => $this->assignments
                ->map(fn (PosRegisterAssignment $a) => [
                    'user' => ['id' => (string) $a->user_id, 'name' => $a->user?->name],
                    'operations' => self::operations($a),
                ])->values()->all()),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /** @return list<string> */
    public static function operations(PosRegisterAssignment $assignment): array
    {
        return $assignment->permissions
            ->map(fn (PosAssignmentPermission $p) => $p->operation->value)
            ->sort()->values()->all();
    }
}
