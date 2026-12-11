<?php

namespace App\Modules\PointOfSale\Models;

use App\Models\User;
use App\Modules\PointOfSale\Enums\PosOperation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Blocage d'une caisse par le Super Admin (V2-H07, spec § 6, L1) : operation null = caisse entière. Levé une seule
 * fois (lifted_*), jamais supprimé. Écrit seulement par PosBlockService.
 *
 * @property int $id
 * @property int $register_id
 * @property PosOperation|null $operation
 * @property string $reason
 * @property int $blocked_by
 * @property Carbon $blocked_at
 * @property int|null $lifted_by
 * @property Carbon|null $lifted_at
 * @property string|null $lift_reason
 */
class PosRegisterBlock extends Model
{
    public $timestamps = false;

    protected $fillable = ['register_id', 'operation', 'reason', 'blocked_by', 'blocked_at'];

    protected function casts(): array
    {
        return [
            'operation' => PosOperation::class,
            'blocked_at' => 'datetime',
            'lifted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Même règle que le déclencheur PostgreSQL, aussi sous SQLite.
        static::deleting(fn () => throw new LogicException('Un blocage de caisse ne se supprime jamais.'));
        static::updating(function (self $block) {
            if ($block->getOriginal('lifted_at') !== null || $block->isDirty(['register_id', 'operation', 'reason', 'blocked_by', 'blocked_at'])) {
                throw new LogicException('Un blocage de caisse se lève une seule fois et ne change pas.');
            }
        });
    }

    /** @param Builder<self> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('lifted_at');
    }

    public function isActive(): bool
    {
        return $this->lifted_at === null;
    }

    /** @return BelongsTo<PosRegister, $this> */
    public function register(): BelongsTo
    {
        return $this->belongsTo(PosRegister::class, 'register_id');
    }

    /** @return BelongsTo<User, $this> */
    public function blocker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_by');
    }

    /** @return BelongsTo<User, $this> */
    public function lifter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lifted_by');
    }
}
