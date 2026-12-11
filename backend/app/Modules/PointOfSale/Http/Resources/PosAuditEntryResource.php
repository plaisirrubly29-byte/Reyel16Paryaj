<?php

namespace App\Modules\PointOfSale\Http\Resources;

use App\Modules\PointOfSale\Models\PosAuditEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Entrée de l'Audit Log d'un PDV, lue par son Admin (V2-H04, spec § 10.2 et § 10.3) : liste fermée de champs. Ni
 * adresse IP, ni navigateur, ni métadonnées brutes.
 *
 * @mixin PosAuditEntry
 */
class PosAuditEntryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $log = $this->auditLog;
        $pos = $log->metadata['pos'] ?? [];

        return [
            'id' => (string) $log->id,
            'action' => $this->action,
            'actor' => $this->actor_id === null ? null : [
                'id' => (string) $this->actor_id,
                'name' => $this->actor?->name,
            ],
            'acting_as' => $pos['acting_as'] ?? null,
            'register' => $this->register === null ? null : [
                'id' => (string) $this->register->id,
                'code' => $this->register->code,
            ],
            'result' => $pos['result'] ?? null,
            'reference' => $this->reference,
            'reason' => $log->reason,
            'before' => $log->before,
            'after' => $log->after,
            'created_at' => $log->created_at->toIso8601String(),
        ];
    }
}
