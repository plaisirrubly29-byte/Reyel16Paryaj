<?php

namespace App\Modules\PointOfSale\Models;

use App\Models\User;
use App\Modules\PointOfSale\Enums\CashMovementType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Mouvement d'espèces d'une caisse (V2-H09, spec § 2.2, A3) : en ajout seul. Écrit seulement par PosCash.
 *
 * @property int $id
 * @property int $session_id
 * @property int $register_id
 * @property CashMovementType $type
 * @property int $amount_minor
 * @property string $currency
 * @property string|null $reference
 * @property int $created_by
 * @property Carbon $created_at
 */
class PosCashMovement extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['session_id', 'register_id', 'type', 'amount_minor', 'currency', 'reference', 'created_by'];

    protected function casts(): array
    {
        return [
            'type' => CashMovementType::class,
            'amount_minor' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Le registre des espèces est en ajout seul.'));
        static::deleting(fn () => throw new LogicException('Le registre des espèces est en ajout seul.'));
    }

    /** @return BelongsTo<PosCashSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(PosCashSession::class, 'session_id');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
