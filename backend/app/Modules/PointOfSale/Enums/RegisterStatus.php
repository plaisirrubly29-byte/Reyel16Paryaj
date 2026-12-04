<?php

namespace App\Modules\PointOfSale\Enums;

/** Statut d'une caisse, géré par l'Admin PDV (spec § 4). Le blocage par le Super Admin est distinct (§ 6). */
enum RegisterStatus: string
{
    case Inactive = 'inactive';

    case Active = 'active';
}
