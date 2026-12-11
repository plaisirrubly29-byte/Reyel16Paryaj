<?php

namespace App\Modules\PointOfSale\Enums;

/** Statut d'une session de caisse (V2-H09, spec § 8). Fermée : elle ne change plus. */
enum CashSessionStatus: string
{
    case Open = 'open';

    case Closed = 'closed';
}
