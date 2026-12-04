<?php

namespace App\Modules\PointOfSale\Models;

use App\Models\User;
use App\Modules\PointOfSale\Enums\OutletStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Point de vente (D-22) : créé inactif, un seul Admin PDV, ses caisses et ses caissiers.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $address
 * @property OutletStatus $status
 * @property string $currency
 * @property int|null $admin_user_id
 * @property int|null $house_user_id
 * @property int $created_by
 * @property Carbon|null $activated_at
 */
class PosOutlet extends Model
{
    protected $fillable = ['code', 'name', 'address', 'status', 'currency', 'admin_user_id', 'house_user_id', 'created_by', 'activated_at'];

    /** Valeurs par défaut aussi côté modèle : un PDV naît inactif, en HTG. */
    protected $attributes = [
        'status' => 'inactive',
        'currency' => 'HTG',
    ];

    protected function casts(): array
    {
        return [
            'status' => OutletStatus::class,
            'activated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_user_id');
    }

    /** Compte technique qui porte les tickets au porteur du PDV (note V2-H01, A1). @return BelongsTo<User, $this> */
    public function houseAccount(): BelongsTo
    {
        return $this->belongsTo(User::class, 'house_user_id');
    }

    /** @return HasMany<PosRegister, $this> */
    public function registers(): HasMany
    {
        return $this->hasMany(PosRegister::class, 'outlet_id');
    }

    /** @return HasMany<PosStaff, $this> */
    public function staff(): HasMany
    {
        return $this->hasMany(PosStaff::class, 'outlet_id');
    }

    /** Sessions de caisse du PDV (V2-H09) ; nom attendu par scopeBindings pour {session}. @return HasMany<PosCashSession, $this> */
    public function sessions(): HasMany
    {
        return $this->hasMany(PosCashSession::class, 'outlet_id');
    }
}
