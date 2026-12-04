<?php

namespace App\Modules\PointOfSale\Models;

use App\Modules\PointOfSale\Enums\PosOperation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Permission d'une opération pour un caissier sur une caisse (V2-H06, spec § 5, K1). Écrite seulement par
 * PosRegisterService.
 *
 * @property int $id
 * @property int $assignment_id
 * @property PosOperation $operation
 * @property int $granted_by
 * @property Carbon $created_at
 */
class PosAssignmentPermission extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['assignment_id', 'operation', 'granted_by'];

    protected function casts(): array
    {
        return [
            'operation' => PosOperation::class,
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PosRegisterAssignment, $this> */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(PosRegisterAssignment::class, 'assignment_id');
    }
}
