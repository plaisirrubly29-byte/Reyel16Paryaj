<?php

namespace App\Modules\PointOfSale\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Demande de validation d'un retrait au guichet par l'Admin du PDV (V2-H12, spec § 2.4) : en attente, puis validée ou
 * refusée une seule fois, jamais supprimée. Montant figé à la demande. Écrite seulement par PosWithdrawalApprovals.
 *
 * @property int $id
 * @property int $withdrawal_code_id
 * @property int $outlet_id
 * @property int $register_id
 * @property int $requested_by
 * @property int $amount_minor
 * @property string $currency
 * @property string $status pending|approved|refused
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_reason
 * @property Carbon $created_at
 */
class PosWithdrawalApproval extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REFUSED = 'refused';

    public const UPDATED_AT = null;

    protected $fillable = ['withdrawal_code_id', 'outlet_id', 'register_id', 'requested_by', 'amount_minor', 'currency', 'status'];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'decided_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Même règle que le déclencheur PostgreSQL, aussi sous SQLite.
        static::deleting(fn () => throw new LogicException('Une demande de validation ne se supprime jamais.'));
        static::updating(function (self $approval) {
            if ($approval->getOriginal('status') !== self::PENDING
                || $approval->isDirty(['withdrawal_code_id', 'outlet_id', 'register_id', 'requested_by', 'amount_minor', 'currency', 'created_at'])) {
                throw new LogicException('Une demande de validation se décide une seule fois et ne change pas.');
            }
        });
    }

    /** @return BelongsTo<PosWithdrawalCode, $this> */
    public function code(): BelongsTo
    {
        return $this->belongsTo(PosWithdrawalCode::class, 'withdrawal_code_id');
    }

    /** @return BelongsTo<PosRegister, $this> */
    public function register(): BelongsTo
    {
        return $this->belongsTo(PosRegister::class, 'register_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
