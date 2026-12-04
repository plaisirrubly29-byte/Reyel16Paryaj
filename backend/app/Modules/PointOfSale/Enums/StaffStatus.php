<?php

namespace App\Modules\PointOfSale\Enums;

/** Statut d'un caissier dans son PDV. Désactivé : il perd l'accès immédiatement (spec § 14.3). */
enum StaffStatus: string
{
    case Active = 'active';

    case Disabled = 'disabled';
}
