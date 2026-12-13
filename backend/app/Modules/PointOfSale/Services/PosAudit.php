<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\PointOfSale\Models\PosAuditEntry;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Support\Http\ApiException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Audit des points de vente (V2-H04, spec § 10) : une entrée dans l'Audit Log central, catégorie « pos.* », avec le
 * PDV, la caisse, le rôle tenu et le résultat dans les métadonnées ; plus son rattachement au PDV (pos_audit_entries,
 * choix I1) pour la lecture par l'Admin PDV. Les deux écritures réussissent ou échouent ensemble.
 * Jamais de mot de passe, de jeton, de code ni de secret dans before, after ou metadata (§ 10.2).
 */
class PosAudit
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PosAccess $access,
    ) {}

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>  $metadata
     * @param  'success'|'refused'|'failed'  $result
     * @param  bool  $visibleToOutletAdmin  false : réservé au Super Admin (§ 10.3)
     */
    public function record(
        AuditAction $action,
        PosOutlet $outlet,
        ?PosRegister $register = null,
        ?Model $subject = null,
        array $before = [],
        array $after = [],
        ?string $reason = null,
        ?User $actor = null,
        array $metadata = [],
        string $result = 'success',
        ?string $reference = null,
        bool $visibleToOutletAdmin = true,
    ): AuditLog {
        $actor ??= request()->user();

        return DB::transaction(function () use ($action, $outlet, $register, $subject, $before, $after, $reason, $actor, $metadata, $result, $reference, $visibleToOutletAdmin) {
            $log = $this->audit->record($action, $subject ?? $outlet, $before, $after, $reason, $actor, $metadata + ['pos' => [
                'outlet_id' => $outlet->id,
                'register_id' => $register?->id,
                'acting_as' => $this->access->actingAs($actor, $register?->id),
                'result' => $result,
                'reference' => $reference,
            ]]);

            PosAuditEntry::create([
                'audit_log_id' => $log->id,
                'outlet_id' => $outlet->id,
                'register_id' => $register?->id,
                'actor_id' => $log->actor_id,
                'action' => $action->value,
                'reference' => $reference,
                'visible_to_outlet_admin' => $visibleToOutletAdmin,
                'created_at' => $log->created_at ?? now(),
            ]);

            return $log;
        });
    }

    /**
     * Action de l'Admin PDV refusée par le serveur (spec § 14 : toute tentative refusée est enregistrée) : action tentée
     * (unlock, approve, refuse) et code du refus. Hors de toute transaction ; un échec d'écriture est journalisé sans
     * masquer le refus d'origine.
     */
    public function adminActionRefused(User $admin, PosOutlet $outlet, ?PosRegister $register, string $action, ApiException $refusal,
        ?string $reason = null, array $metadata = []): void
    {
        try {
            $this->record(AuditAction::PosAdminActionRefused, $outlet, $register, reason: $reason, actor: $admin, result: 'refused',
                metadata: ['action' => $action, 'code' => $refusal->errorCode] + $metadata);
        } catch (Throwable $e) {
            Log::error('pos.admin_action_refused non enregistré', ['code' => $refusal->errorCode, 'error' => $e->getMessage()]);
        }
    }
}
