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
    /**
     * Identifiants internes que l'Admin du PDV n'a pas à connaître (revue de sécurité, lot 2) : numéro du compte du
     * joueur, écriture du ledger, portefeuille. Ils restent dans l'Audit Log du Super Admin. À compléter si une
     * opération (V2-H12 et suivantes) écrit un autre identifiant interne dans l'audit.
     */
    public const INTERNAL_KEYS = ['customer_id', 'ledger_entry_id', 'wallet_id'];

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
            'before' => self::withoutInternalIds($log->before),
            'after' => self::withoutInternalIds($log->after),
            'created_at' => $log->created_at->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>|null
     */
    private static function withoutInternalIds(?array $values): ?array
    {
        return $values === null ? null : array_diff_key($values, array_flip(self::INTERNAL_KEYS));
    }
}
