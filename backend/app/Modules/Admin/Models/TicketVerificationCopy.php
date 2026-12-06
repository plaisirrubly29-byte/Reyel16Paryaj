<?php

namespace App\Modules\Admin\Models;

use App\Models\User;
use App\Modules\Admin\Enums\VerificationCopyFormat;
use App\Modules\Betting\Models\BetTicket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Copie de vérification d'un ticket (ajout seul), non encaissable. Écrire uniquement via
 * App\Modules\Admin\Services\TicketVerificationCopyService.
 *
 * @property int $id
 * @property int $bet_ticket_id
 * @property int $copy_number
 * @property VerificationCopyFormat $format
 * @property string $reason
 * @property int $printed_by
 * @property Carbon $created_at
 */
class TicketVerificationCopy extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'copy_number' => 'integer',
            'format' => VerificationCopyFormat::class,
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<BetTicket, $this> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(BetTicket::class, 'bet_ticket_id');
    }

    /** @return BelongsTo<User, $this> */
    public function printer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'printed_by');
    }
}
