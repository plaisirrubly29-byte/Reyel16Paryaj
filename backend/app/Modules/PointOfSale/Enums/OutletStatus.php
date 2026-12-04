<?php

namespace App\Modules\PointOfSale\Enums;

/** Statut d'un point de vente (D-22, PV-3). */
enum OutletStatus: string
{
    /** Créé, pas encore prêt : aucune opération. Seul le Super Admin l'active. */
    case Inactive = 'inactive';

    case Active = 'active';

    /** Arrêté temporairement par le Super Admin. */
    case Suspended = 'suspended';

    /** Fermé définitivement ; son historique reste consultable. */
    case Closed = 'closed';

    /** Seul un PDV actif accepte des opérations (spec § 5.1, condition 1). */
    public function acceptsOperations(): bool
    {
        return $this === self::Active;
    }
}
