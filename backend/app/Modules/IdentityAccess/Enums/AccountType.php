<?php

namespace App\Modules\IdentityAccess\Enums;

/**
 * Nature d'un compte (G6, V2-H03). Un compte administratif reste un compte `player` en base : il se reconnaît à ses
 * rôles (User::isAdmin). Valeurs alignées sur le contrat des agents (V2-G01, account_type `agent`) et sur D-22 (comptes
 * des points de vente, distincts des joueurs et des admins, choix A2).
 */
enum AccountType: string
{
    case Player = 'player';
    case Agent = 'agent';
    /** Admin d'un ou plusieurs points de vente (D-22 PV-5). */
    case PosAdmin = 'pos_admin';
    case Cashier = 'cashier';
    /** Compte technique d'un PDV, porteur des tickets sans compte (choix A1) : ne se connecte jamais. */
    case PosHouse = 'pos_house';

    /** Compte des points de vente : n'accède qu'à l'espace /pos (EnsurePosAccountScope). */
    public function isPointOfSale(): bool
    {
        return in_array($this, [self::PosAdmin, self::Cashier, self::PosHouse], true);
    }

    /**
     * MFA obligatoire, comme un compte administratif (D-22 PV-6).
     *
     * Agent : MFA obligatoire aussi (D-13 AG-3), à ajouter ici avec V2-G01, quand ses routes porteront le middleware
     * "mfa". D'ici là, l'annoncer dans /me sans l'imposer nulle part donnerait une fausse impression de protection.
     */
    public function requiresMfa(): bool
    {
        return in_array($this, [self::PosAdmin, self::Cashier], true);
    }

    public function canAuthenticate(): bool
    {
        return $this !== self::PosHouse;
    }
}
