<?php

namespace App\Modules\PointOfSale\Enums;

/**
 * Mouvement d'espèces d'une caisse (V2-H09, spec § 2.2, A3) : entrée (+) ou sortie (−) du tiroir. H09 n'écrit que le
 * fonds d'ouverture ; les autres types sont écrits par les opérations (V2-H11 à V2-H18).
 */
enum CashMovementType: string
{
    case OpeningFloat = 'opening_float';
    case Deposit = 'deposit';
    case Bet = 'bet';
    case Withdrawal = 'withdrawal';
    case BearerPayout = 'bearer_payout';
    case CancelRefund = 'cancel_refund';

    /** +1 : les espèces entrent dans le tiroir ; -1 : elles en sortent. */
    public function sign(): int
    {
        return match ($this) {
            self::OpeningFloat, self::Deposit, self::Bet => 1,
            self::Withdrawal, self::BearerPayout, self::CancelRefund => -1,
        };
    }
}
