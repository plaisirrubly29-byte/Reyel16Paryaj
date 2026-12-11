<?php

namespace App\Modules\PointOfSale\Models;

use App\Models\User;
use App\Modules\PointOfSale\Enums\PosOperation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Opération au guichet réussie (V2-H10, spec § 5.1 et § 9) : en ajout seul, écrite seulement par PosOperationGate.
 *
 * @property int $id
 * @property string $reference
 * @property int $outlet_id
 * @property int $register_id
 * @property int $session_id
 * @property int $cashier_id
 * @property string $acting_as
 * @property PosOperation $type
 * @property int $amount_minor
 * @property string $currency
 * @property string $idempotency_key
 * @property string $request_fingerprint
 * @property Carbon $created_at
 */
class PosCounterOperation extends Model
{
    public const UPDATED_AT = null;

    /** Vrai quand la requête rejoue une opération déjà faite (même clé, même requête) : rien n'a été refait. */
    public bool $replayed = false;

    protected $fillable = ['reference', 'outlet_id', 'register_id', 'session_id', 'cashier_id', 'acting_as', 'type',
        'amount_minor', 'currency', 'idempotency_key', 'request_fingerprint'];

    protected $hidden = ['request_fingerprint'];

    protected function casts(): array
    {
        return [
            'type' => PosOperation::class,
            'amount_minor' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Le journal des opérations au guichet est en ajout seul.'));
        static::deleting(fn () => throw new LogicException('Le journal des opérations au guichet est en ajout seul.'));
    }

    /** @return BelongsTo<PosOutlet, $this> */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(PosOutlet::class, 'outlet_id');
    }

    /** @return BelongsTo<PosRegister, $this> */
    public function register(): BelongsTo
    {
        return $this->belongsTo(PosRegister::class, 'register_id');
    }

    /** @return BelongsTo<PosCashSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(PosCashSession::class, 'session_id');
    }

    /** @return BelongsTo<User, $this> */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }
}
