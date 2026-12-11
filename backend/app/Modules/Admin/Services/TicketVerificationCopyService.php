<?php

namespace App\Modules\Admin\Services;

use App\Models\User;
use App\Modules\Admin\Enums\VerificationCopyFormat;
use App\Modules\Admin\Models\TicketVerificationCopy;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Betting\Models\BetTicket;
use App\Support\TransactionLock;
use Illuminate\Support\Facades\DB;

/**
 * Copie de vérification d'un ticket (Super Admin, tickets.print_copy) : numéro de copie suivant pour ce ticket, format,
 * motif, auteur ; enregistrée et auditée avant d'être renvoyée pour l'impression. Le ticket n'est jamais modifié et la
 * copie ne porte rien qui permette d'encaisser un gain.
 */
class TicketVerificationCopyService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function print(User $actor, BetTicket $ticket, VerificationCopyFormat $format, string $reason): TicketVerificationCopy
    {
        return DB::transaction(function () use ($actor, $ticket, $format, $reason) {
            // Pas de FOR UPDATE sur une table en ajout seul (droit UPDATE retiré en Production) : verrou applicatif
            // par ticket, deux impressions simultanées ne prennent pas le même numéro.
            TransactionLock::acquire("ticket_verification_copies:{$ticket->id}");
            $number = (int) TicketVerificationCopy::query()->where('bet_ticket_id', $ticket->id)->max('copy_number') + 1;

            $copy = TicketVerificationCopy::create([
                'bet_ticket_id' => $ticket->id,
                'copy_number' => $number,
                'format' => $format,
                'reason' => $reason,
                'printed_by' => $actor->id,
            ]);

            $this->audit->record(AuditAction::TicketCopyPrinted, $ticket,
                after: ['copy_number' => $number, 'format' => $format->value],
                reason: $reason,
                actor: $actor,
                metadata: ['copy_id' => $copy->id, 'reference' => $ticket->reference],
            );

            return $copy;
        });
    }
}
