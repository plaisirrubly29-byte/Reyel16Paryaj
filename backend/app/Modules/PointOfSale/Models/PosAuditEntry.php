<?php

namespace App\Modules\PointOfSale\Models;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Rattachement d'une entrée de l'Audit Log central à un PDV (V2-H04, choix I1). En ajout seul : jamais modifiée ni
 * supprimée (déclencheurs PostgreSQL). Écrite seulement par PosAudit.
 *
 * @property int $id
 * @property int $audit_log_id
 * @property int $outlet_id
 * @property int|null $register_id
 * @property int|null $actor_id
 * @property string $action
 * @property string|null $reference
 * @property bool $visible_to_outlet_admin
 * @property Carbon $created_at
 */
class PosAuditEntry extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['audit_log_id', 'outlet_id', 'register_id', 'actor_id', 'action', 'reference', 'visible_to_outlet_admin', 'created_at'];

    protected function casts(): array
    {
        return [
            'visible_to_outlet_admin' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Le rattachement au PDV d\'une entrée d\'audit est en ajout seul.'));
        static::deleting(fn () => throw new LogicException('Le rattachement au PDV d\'une entrée d\'audit est en ajout seul.'));
    }

    /** @return BelongsTo<AuditLog, $this> */
    public function auditLog(): BelongsTo
    {
        return $this->belongsTo(AuditLog::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return BelongsTo<PosRegister, $this> */
    public function register(): BelongsTo
    {
        return $this->belongsTo(PosRegister::class, 'register_id');
    }
}
