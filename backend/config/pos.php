<?php

/*
| Module PointOfSale — points de vente : établissements, caisses, caissiers et opérations au comptoir.
| Décision D-22 et spécification docs/pdv-spec.md (phase V2-H).
*/

return [

    // Interrupteur général : tant qu'il est à false, toutes les routes /pos/* et /admin/pos/* répondent 404,
    // avant même l'authentification. Le module est développé éteint et allumé seulement par décision du Super Admin.
    'enabled' => (bool) env('PDV_ENABLED', false),

    // Opérations au guichet (V2-H10, spec § 14.2 et § 14.5) : limite de débit par compte PDV (limiteur
    // « pos-operations ») et montant maximal accepté pour une opération, en unité mineure (HTG). Les seuils métier
    // (validation de l'Admin PDV, mise sans compte…) sont des paramètres du Super Admin (PosSettings), pas ceux-ci.
    'operations' => [
        'max_per_minute' => 30,
        'max_amount_minor' => 10_000_000_000,
    ],

    // Dépôt au guichet (V2-H11, choix O3) : durée de validité du jeton remis par la recherche du compte client.
    'customer_token_minutes' => 10,

    // Retrait en point de vente (V2-H12, spec § 2.5, G4) : codes hachés en HMAC-SHA256 avec cette clé dédiée (sans
    // elle, aucun code n'est créé ni lu). Après max_failures codes faux en lock_minutes sur une caisse, la saisie des
    // codes y est bloquée lock_minutes et une alerte part dans le journal du PDV. Durée de validité et seuil de
    // validation : paramètres du Super Admin (PosSettings).
    'withdrawal_codes' => [
        'key' => env('POS_CODE_KEY'),
        'max_failures' => 5,
        'lock_minutes' => 15,
        // Levées du blocage par l'Admin du PDV (code MFA + motif), par caisse et par journée d'Haïti (décidé le 09/12).
        'max_unlocks_per_day' => 3,
    ],

    // Alertes de l'Admin PDV (spec § 2.5 et § 8, décidé le 09/12) : écarts de caisse et blocages de la saisie des codes
    // des « days » derniers jours, sessions ouvertes depuis plus de « stale_session_hours » heures (laissées ouvertes).
    'alerts' => [
        'days' => 7,
        'stale_session_hours' => 12,
    ],

];
