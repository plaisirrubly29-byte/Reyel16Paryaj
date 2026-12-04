<?php

namespace App\Modules\PointOfSale\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Version des paramètres des points de vente (ajout seul). Écrire uniquement via
 * App\Modules\PointOfSale\Services\PosSettings.
 *
 * @property int $id
 * @property int $version
 * @property array<string, int|null> $values
 * @property array<string, array{from: int|null, to: int|null}> $changes
 * @property string $reason
 * @property int $created_by
 * @property Carbon $created_at
 */
class PosSettingVersion extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'values' => 'array',
            'changes' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
