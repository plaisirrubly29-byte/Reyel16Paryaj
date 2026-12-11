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

];
