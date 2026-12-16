<?php

namespace App\Modules\PointOfSale\Console;

use App\Modules\PointOfSale\Services\PosPlayerWithdrawals;
use Illuminate\Console\Command;

/**
 * Libère les retraits en point de vente dont le code a expiré sans être payé (V2-H12) : montant rendu au joueur une
 * seule fois, retrait « cancelled », audité. Tourne même si le module PDV est coupé : aucun montant ne reste bloqué.
 */
class ExpireWithdrawalCodesCommand extends Command
{
    protected $signature = 'pos:expire-withdrawal-codes';

    protected $description = 'Libère les retraits en point de vente dont le code a expiré sans être payé';

    public function handle(PosPlayerWithdrawals $withdrawals): int
    {
        $this->info($withdrawals->releaseExpired().' retrait(s) en point de vente libéré(s).');

        return self::SUCCESS;
    }
}
