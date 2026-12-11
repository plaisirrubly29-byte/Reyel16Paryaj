<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Models\PosCashSession;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;

/**
 * Ce qu'une opération au guichet reçoit de PosOperationGate (V2-H10), une fois les sept conditions du § 5.1 vérifiées
 * sous verrou : PDV, caisse, session et attribution relus en base, référence de l'opération déjà attribuée (à mettre
 * sur les mouvements d'espèces, reçus et écritures). Rien ici ne vient du corps de la requête.
 */
final class PosOperationContext
{
    public function __construct(
        public readonly User $actor,
        public readonly PosOutlet $outlet,
        public readonly PosRegister $register,
        public readonly PosCashSession $session,
        public readonly PosRegisterAssignment $assignment,
        public readonly PosOperation $operation,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly string $reference,
        /** 'cashier' : un Admin PDV attribué à la caisse y agit comme caissier (spec § 1.1). */
        public readonly string $actingAs,
    ) {}
}
