<?php

namespace App\Modules\Admin\Enums;

/** Papier d'une copie de vérification d'un ticket : A4 (par défaut), ou rouleau thermique 80 mm ou 58 mm. */
enum VerificationCopyFormat: string
{
    case A4 = 'a4';
    case Thermal80 = '80mm';
    case Thermal58 = '58mm';
}
