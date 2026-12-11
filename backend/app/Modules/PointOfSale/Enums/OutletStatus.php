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

    /**
     * Changements permis par le Super Admin (V2-H05) : activer un PDV prêt, suspendre et réactiver, fermer. La
     * fermeture est définitive ; un PDV ne revient jamais à « inactif ».
     */
    public function canBecome(self $to): bool
    {
        return match ($this) {
            self::Inactive => in_array($to, [self::Active, self::Closed], true),
            self::Active => in_array($to, [self::Suspended, self::Closed], true),
            self::Suspended => in_array($to, [self::Active, self::Closed], true),
            self::Closed => false,
        };
    }

    /** Seul un PDV actif accepte des opérations (spec § 5.1, condition 1). */
    public function acceptsOperations(): bool
    {
        return $this === self::Active;
    }
}
