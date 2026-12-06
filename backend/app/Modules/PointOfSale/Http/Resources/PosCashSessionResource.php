<?php

namespace App\Modules\PointOfSale\Http\Resources;

use App\Modules\PointOfSale\Models\PosCashMovement;
use App\Modules\PointOfSale\Models\PosCashSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Session de caisse vue par l'Admin du PDV ou le Super Admin (V2-H09) : ouverture, fermeture, écarts et alertes. Avec
 * ses mouvements (fiche), le solde théorique en cours d'une session ouverte — sauf la sienne (balance_hidden).
 *
 * @mixin PosCashSession
 */
class PosCashSessionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $movements = $this->relationLoaded('movements') ? $this->movements : null;
        // Comptage à l'aveugle (spec § 13) : un Admin PDV qui tient aussi une caisse ne voit ni le solde théorique ni
        // les mouvements de SA session tant qu'elle est ouverte, comme le caissier depuis sa caisse (revue de sécurité,
        // lot 2). Les sessions des autres restent lisibles.
        $blind = $this->isOpen() && (int) $this->cashier_id === (int) $request->user()?->id;

        return [
            'id' => (string) $this->id,
            'outlet_id' => (string) $this->outlet_id,
            'register' => ['id' => (string) $this->register_id, 'code' => $this->register?->code],
            'cashier' => ['id' => (string) $this->cashier_id, 'name' => $this->cashier?->name],
            'status' => $this->status->value,
            'currency' => $this->currency,
            'opened_at' => $this->opened_at->toIso8601String(),
            'opening_float_minor' => $this->opening_float_minor,
            'previous_counted_minor' => $this->previous_counted_minor,
            'opening_difference_minor' => $this->opening_difference_minor,
            'opening_alert' => $this->opening_alert,
            'closed_at' => $this->closed_at?->toIso8601String(),
            'closed_by' => $this->closed_by === null ? null : ['id' => (string) $this->closed_by, 'name' => $this->closer?->name],
            'counted_minor' => $this->counted_minor,
            'expected_minor' => $this->expected_minor,
            'difference_minor' => $this->difference_minor,
            'tolerance_minor' => $this->tolerance_minor,
            'close_alert' => $this->close_alert,
            'forced' => $this->forced,
            'close_reason' => $this->close_reason,
            'balance_hidden' => $blind,
            'balance_minor' => $this->when($movements !== null && $this->isOpen() && ! $blind, fn () => (int) $movements->sum('amount_minor')),
            'movements' => $this->when($movements !== null && ! $blind, fn () => $movements->map(fn (PosCashMovement $m) => [
                'id' => (string) $m->id,
                'type' => $m->type->value,
                'amount_minor' => $m->amount_minor,
                'currency' => $m->currency,
                'reference' => $m->reference,
                'created_by' => (string) $m->created_by,
                'created_at' => $m->created_at->toIso8601String(),
            ])->values()->all()),
        ];
    }
}
