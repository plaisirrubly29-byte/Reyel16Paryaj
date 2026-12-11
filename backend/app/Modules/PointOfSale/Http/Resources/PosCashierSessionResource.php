<?php

namespace App\Modules\PointOfSale\Http\Resources;

use App\Modules\PointOfSale\Models\PosCashSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Session de caisse vue par son caissier (V2-H09, M3) : comptage à l'aveugle. Tant qu'elle est ouverte, ni solde
 * théorique ni écart de l'ouverture ; après la fermeture, le théorique, l'écart et l'alerte.
 *
 * @mixin PosCashSession
 */
class PosCashierSessionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $closed = ! $this->isOpen();

        return [
            'id' => (string) $this->id,
            'register' => ['id' => (string) $this->register_id, 'code' => $this->register?->code],
            'status' => $this->status->value,
            'currency' => $this->currency,
            'opened_at' => $this->opened_at->toIso8601String(),
            'opening_float_minor' => $this->opening_float_minor,
            'closed_at' => $this->closed_at?->toIso8601String(),
            'counted_minor' => $this->when($closed, $this->counted_minor),
            'expected_minor' => $this->when($closed, $this->expected_minor),
            'difference_minor' => $this->when($closed, $this->difference_minor),
            'close_alert' => $this->when($closed, $this->close_alert),
        ];
    }
}
