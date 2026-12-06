<?php

/*
| Module PointOfSale — points de vente : établissements, caisses, caissiers et opérations au comptoir.
| Décision D-22 et spécification docs/pdv-spec.md (phase V2-H).
*/

return [

    // Interrupteur général : tant qu'il est à false, toutes les routes /pos/* et /admin/pos/* répondent 404,
    // avant même l'authentification. Le module est développé éteint et allumé seulement par décision du Super Admin.
    'enabled' => (bool) env('PDV_ENABLED', false),

];
