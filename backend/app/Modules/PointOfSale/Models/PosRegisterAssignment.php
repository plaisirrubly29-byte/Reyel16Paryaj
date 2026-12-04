<?php

namespace App\Modules\PointOfSale\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Attribution d'un caissier à une caisse de son PDV, par l'Admin PDV (spec § 4).
 * Le contrôle « même PDV » est fait par le service d'attribution (V2-H06).
 *
 * @property int $id
 * @property int $register_id
 * @property int $user_id
 * @property int $assigned_by
 * @property Carbon $created_at
 */
class PosRegisterAssignment extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['register_id', 'user_id', 'assigned_by'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PosRegister, $this> */
    public function register(): BelongsTo
    {
        return $this->belongsTo(PosRegister::class, 'register_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Opérations autorisées sur cette caisse (V2-H06, spec § 5). @return HasMany<PosAssignmentPermission, $this> */
    public function permissions(): HasMany
    {
        return $this->hasMany(PosAssignmentPermission::class, 'assignment_id');
    }
}
