<?php

namespace App\Modules\Complaints\Console;

use App\Modules\Complaints\Services\ComplaintService;
use Illuminate\Console\Command;

/**
 * Réclamations resolved depuis complaints.auto_close_days (7 jours) sans réouverture : passées en closed par le
 * système, avec une entrée d'historique et une ligne d'audit. Planifiée toutes les heures (routes/console.php).
 */
class CloseResolvedComplaintsCommand extends Command
{
    protected $signature = 'complaints:close-resolved';

    protected $description = 'Ferme les réclamations résolues depuis le délai de fermeture automatique';

    public function handle(ComplaintService $complaints): int
    {
        $count = $complaints->closeStaleResolved();
        if ($count > 0) {
            $this->info("{$count} réclamation(s) fermée(s).");
        }

        return self::SUCCESS;
    }
}
