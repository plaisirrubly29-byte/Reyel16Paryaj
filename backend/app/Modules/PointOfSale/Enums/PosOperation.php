<?php

namespace App\Modules\PointOfSale\Enums;

/**
 * Opérations au guichet, autorisées une par une par caissier et par caisse (spec § 5, K1). Liste extensible : une
 * nouvelle opération = un cas ici et la contrainte PostgreSQL de pos_assignment_permissions.
 */
enum PosOperation: string
{
    case Deposit = 'deposit';
    case Withdrawal = 'withdrawal';
    case Bet = 'bet';
    case Payout = 'payout';
    case Cancel = 'cancel';
    /** « Consultation uniquement » = cette seule permission (§ 5). */
    case View = 'view';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** Opération financière : bloquable par le Super Admin (§ 6). La consultation ne l'est jamais (V2-H07, L3). */
    public function isFinancial(): bool
    {
        return $this !== self::View;
    }

    /** @return list<self> */
    public static function financial(): array
    {
        return array_values(array_filter(self::cases(), fn (self $o) => $o->isFinancial()));
    }
}
