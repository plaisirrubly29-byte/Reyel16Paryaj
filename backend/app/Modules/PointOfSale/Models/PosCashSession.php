<?php

namespace App\Modules\PointOfSale\Models;

use App\Models\User;
use App\Modules\PointOfSale\Enums\CashSessionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Session de caisse (V2-H09, spec § 8, G5) : un caissier, une caisse, un fonds d'ouverture ; à la fermeture, montant
 * compté, solde théorique, écart et tolérance figés. Fermée une seule fois, jamais supprimée. Écrite seulement par
 * PosCashSessionService.
 *
 * @property int $id
 * @property int $outlet_id
 * @property int $register_id
 * @property int $cashier_id
 * @property string $currency
 * @property CashSessionStatus $status
 * @property int $opening_float_minor
 * @property int|null $previous_counted_minor
 * @property int|null $opening_difference_minor
 * @property bool $opening_alert
 * @property Carbon $opened_at
 * @property Carbon|null $closed_at
 * @property int|null $closed_by
 * @property int|null $counted_minor
 * @property int|null $expected_minor
 * @property int|null $difference_minor
 * @property int|null $tolerance_minor
 * @property bool $close_alert
 * @property bool $forced
 * @property string|null $close_reason
 */
class PosCashSession extends Model
{
    public $timestamps = false;

    /** Champs de l'ouverture : figés dès la création. */
    private const OPENING = ['outlet_id', 'register_id', 'cashier_id', 'currency', 'opening_float_minor', 'previous_counted_minor',
        'opening_difference_minor', 'opening_alert', 'opened_at'];

    protected $fillable = self::OPENING;

    protected function casts(): array
    {
        return [
            'status' => CashSessionStatus::class,
            'opening_float_minor' => 'integer',
            'previous_counted_minor' => 'integer',
            'opening_difference_minor' => 'integer',
            'opening_alert' => 'boolean',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'counted_minor' => 'integer',
            'expected_minor' => 'integer',
            'difference_minor' => 'integer',
            'tolerance_minor' => 'integer',
            'close_alert' => 'boolean',
            'forced' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Même règle que le déclencheur PostgreSQL, aussi sous SQLite.
        static::deleting(fn () => throw new LogicException('Une session de caisse ne se supprime jamais.'));
        static::updating(function (self $session) {
            if ($session->getOriginal('status') !== CashSessionStatus::Open || $session->isDirty(self::OPENING)) {
                throw new LogicException('Une session de caisse se ferme une seule fois et ne change plus.');
            }
        });
    }

    public function isOpen(): bool
    {
        return $this->status === CashSessionStatus::Open;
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

    /** @return BelongsTo<User, $this> */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    /** @return BelongsTo<User, $this> */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /** @return HasMany<PosCashMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(PosCashMovement::class, 'session_id');
    }
}
