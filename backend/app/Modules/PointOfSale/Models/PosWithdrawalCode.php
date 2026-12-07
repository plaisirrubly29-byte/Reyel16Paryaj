<?php

namespace App\Modules\PointOfSale\Models;

use App\Modules\Payments\Models\PaymentTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Code de retrait en point de vente (V2-H12, spec § 2.5) : rattaché à une transaction du circuit de retrait des joueurs,
 * qui porte le montant, le joueur et l'état. Seule l'empreinte du code est gardée (HMAC-SHA256, G4). Écrit seulement
 * par PosWithdrawalCodes. Jamais supprimé ; payé une seule fois (V2-H12, 2e partie b).
 *
 * @property int $id
 * @property int $payment_transaction_id
 * @property int $outlet_id
 * @property string $code_hash
 * @property Carbon $expires_at
 * @property int|null $paid_register_id
 * @property int|null $paid_by
 * @property int|null $counter_operation_id
 * @property string|null $id_last4
 * @property Carbon|null $paid_at
 * @property Carbon $created_at
 * @property-read PaymentTransaction $transaction
 * @property-read PosOutlet $outlet
 */
class PosWithdrawalCode extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['payment_transaction_id', 'outlet_id', 'code_hash', 'expires_at'];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Un code de retrait ne se supprime jamais.'));
        static::updating(function (self $code) {
            if ($code->getOriginal('paid_at') !== null || $code->isDirty(['payment_transaction_id', 'outlet_id', 'code_hash', 'expires_at'])) {
                throw new LogicException('Un code de retrait ne change pas ; il est payé une seule fois.');
            }
        });
    }

    /** @return BelongsTo<PaymentTransaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(PaymentTransaction::class, 'payment_transaction_id');
    }

    /** @return BelongsTo<PosOutlet, $this> */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(PosOutlet::class, 'outlet_id');
    }

    public function isPaid(): bool
    {
        return $this->paid_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
