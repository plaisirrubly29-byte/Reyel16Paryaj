<?php

namespace App\Modules\Complaints\Events;

use App\Modules\Complaints\Models\Complaint;
use App\Modules\Complaints\Models\ComplaintMessage;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * L'équipe a répondu au joueur (réponse visible, jamais une note interne). Émis après l'enregistrement.
 * Point d'accroche de la notification au joueur (V2-E04, #182) : aucun écouteur tant qu'elle n'existe pas.
 */
class StaffRepliedToComplaint
{
    use Dispatchable;

    public function __construct(
        public readonly Complaint $complaint,
        public readonly ComplaintMessage $message,
    ) {}
}
