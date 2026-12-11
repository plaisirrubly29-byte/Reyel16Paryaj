<?php

namespace App\Modules\PointOfSale\Http\Resources;

use App\Modules\PointOfSale\Models\PosCounterOperation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Opération au guichet vue par le Super Admin (V2-H20) : qui, où, quoi, combien, quand. Jamais la clé d'idempotence
 * ni l'empreinte de la requête (détails techniques internes).
 *
 * @mixin PosCounterOperation
 */
class AdminPosOperationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'reference' => $this->reference,
            'type' => $this->type->value,
            'amount_minor' => $this->amount_minor,
            'currency' => $this->currency,
            'outlet' => ['id' => (string) $this->outlet_id, 'code' => $this->outlet?->code, 'name' => $this->outlet?->name],
            'register' => ['id' => (string) $this->register_id, 'code' => $this->register?->code],
            'session_id' => (string) $this->session_id,
            'cashier' => ['id' => (string) $this->cashier_id, 'name' => $this->cashier?->name],
            'acting_as' => $this->acting_as,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
