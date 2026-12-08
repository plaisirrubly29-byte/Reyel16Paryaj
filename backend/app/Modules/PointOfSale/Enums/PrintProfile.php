<?php

namespace App\Modules\PointOfSale\Enums;

/** Profil d'impression d'une caisse, choisi par l'Admin PDV (spec § 5.3). */
enum PrintProfile: string
{
    /** Ordinateur et imprimante thermique 80 mm (par défaut). */
    case Desktop80 = 'desktop_80';

    /** Terminal POS intelligent H10, imprimante intégrée 58 mm. */
    case H1058 = 'h10_58';

    /** Imprimante de bureau A4, en secours. */
    case A4 = 'a4';
}
