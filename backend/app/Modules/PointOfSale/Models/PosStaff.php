<?php

namespace App\Modules\PointOfSale\Models;

use App\Models\User;
use App\Modules\PointOfSale\Enums\StaffStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Rattachement d'un caissier à son point de vente (spec § 1.1) : un seul PDV, attribué par le Super Admin.
 *
 * @property int $id
 * @property int $user_id
 * @property int $outlet_id
 * @property StaffStatus $status
 * @property int $created_by
 */
class PosStaff extends Model
{
    protected $table = 'pos_staff';

    protected $fillable = ['user_id', 'outlet_id', 'status', 'created_by'];

    protected $attributes = [
        'status' => 'active',
    ];

    protected function casts(): array
    {
        return [
            'status' => StaffStatus::class,
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<PosOutlet, $this> */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(PosOutlet::class, 'outlet_id');
    }

    /** Caisses attribuées à ce caissier (V2-H06). @return HasMany<PosRegisterAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(PosRegisterAssignment::class, 'user_id', 'user_id');
    }
}
