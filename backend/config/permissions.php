<?php

/*
|--------------------------------------------------------------------------
| RBAC — permissions et rôles administratifs
|--------------------------------------------------------------------------
|
| Source de vérité, versionnée et relue en PR : AUCUNE route ne permet de modifier
| les permissions d'un rôle (un rôle ne peut donc pas s'accorder de permissions).
| Synchronisé en base par PermissionSeeder (idempotent).
|
| Transcription de docs/permissions-matrix.md, validée par la décision D-07 (tâche P0-06,
| 2026-10-29). Toute modification ici doit aussi mettre à jour la matrice
| et les tests de permissions (P6-09).
|
| Convention : "<ressource>.<action>". "*.approve" = second validateur d'une double validation
| (il doit être différent de l'initiateur).
|
*/

return [

    'permissions' => [
        'dashboard.view' => "Vue d'ensemble",
        'events.view' => 'Consulter événements et marchés',
        'markets.suspend' => 'Suspendre / masquer un marché, ou tous ceux d\'un match (motif)',
        'events.update' => 'Modifier un match : heure, report, annulation, masquage (motif)',
        'odds.override' => 'Fixer une cote à la main, ou valider celle d\'un autre au-delà de 20 % d\'écart (motif)',
        'results.enter' => 'Saisir un résultat',
        'results.approve' => 'Valider un résultat saisi par un autre',
        'settlement.run' => 'Lancer / relancer un règlement',
        'settlement.approve' => 'Valider un règlement lancé par un autre',
        'users.view' => 'Rechercher / consulter les comptes (données minimales)',
        'users.view_personal_data' => 'Consulter les données personnelles complètes',
        'users.suspend' => 'Suspendre / réactiver un compte (motif)',
        'tickets.view' => 'Consulter les tickets',
        'tickets.void' => 'Demander l\'annulation d\'un ticket (motif)',
        'tickets.void_approve' => 'Valider l\'annulation d\'un ticket demandée par un autre',
        'tickets.print_copy' => 'Imprimer une copie de vérification d\'un ticket, non encaissable (motif)',
        'ledger.view' => 'Consulter le ledger et le rapprochement',
        'finance.correct' => 'Initier une correction financière',
        'finance.approve' => 'Valider une correction financière initiée par un autre',
        'wallet.adjust' => "Créditer / débiter le solde d'un joueur (dépôt ou retrait reçu hors plateforme, motif)",
        'payments.merchant_balance' => 'Consulter le solde du portefeuille marchand (Plop Plop) qui verse les retraits',
        'settings.view' => 'Consulter les paramètres',
        'settings.update' => 'Modifier les paramètres (versionnés)',
        'responsible_gaming.view' => 'Consulter les limites de jeu responsable',
        'responsible_gaming.manage' => 'Gérer les limites de jeu responsable',
        'aml.view' => 'Consulter les alertes AML',
        'aml.review' => 'Classer ou signaler une alerte AML (motif)',
        'kyc.view' => 'Consulter les dossiers KYC (pièce d’identité, selfie)',
        'kyc.approve' => 'Valider un dossier KYC',
        'kyc.reject' => 'Refuser un dossier KYC (motif)',
        'audit.view' => "Consulter le journal d'audit",
        'audit.export' => "Exporter le journal d'audit",
        'roles.manage' => 'Attribuer les rôles des autres administrateurs (jamais les siens)',
        // V2-G03 (#230) : rôles Risk & Fraud et Gestion des agents.
        'risk.manage' => "Régler les plafonds de risque et la mise maximale d'un joueur (motif)",
        'agents.view' => 'Consulter les agents',
        'agents.manage' => 'Créer un agent, rattacher un joueur, suspendre un agent (motif)',
        'commissions.view' => 'Consulter les commissions des agents',
        'commissions.manage' => 'Modifier les taux de commission (double validation)',
        // V2-G04 (#232) : réclamations des joueurs (décision de Rubly du 2026-11-22).
        'complaints.view' => 'Consulter les réclamations (file, fiche, pièces jointes)',
        'complaints.manage' => 'Traiter une réclamation : répondre, changer le statut (motif), attribuer',
        // V2-H05 (D-22) : points de vente, leurs Admins et leurs caissiers, et leurs paramètres (V2-H08).
        'pos.view' => 'Consulter les points de vente, leurs Admins, leurs caissiers et leurs paramètres',
        'pos.manage' => 'Créer et gérer les points de vente, nommer leur Admin, modifier leurs paramètres (motif)',
    ],

    'roles' => [
        'super_admin' => [
            'dashboard.view', 'events.view', 'markets.suspend', 'events.update', 'odds.override', 'results.enter', 'results.approve',
            'settlement.run', 'settlement.approve', 'users.view', 'users.view_personal_data', 'users.suspend',
            'tickets.view', 'tickets.void', 'tickets.void_approve', 'tickets.print_copy', 'ledger.view', 'finance.correct', 'finance.approve', 'wallet.adjust', 'payments.merchant_balance', 'settings.view',
            'settings.update', 'responsible_gaming.view', 'aml.view', 'audit.view', 'audit.export', 'roles.manage',
            'kyc.view', 'kyc.approve', 'kyc.reject',
            'risk.manage', 'agents.view', 'agents.manage', 'commissions.view', 'commissions.manage',
            'complaints.view', 'complaints.manage', 'pos.view', 'pos.manage',
        ],
        'operations' => [
            'dashboard.view', 'events.view', 'markets.suspend', 'events.update', 'odds.override', 'results.enter', 'results.approve',
            'tickets.view', 'tickets.void', 'tickets.void_approve',
        ],
        'finance' => [
            'dashboard.view', 'events.view', 'settlement.run', 'settlement.approve', 'users.view',
            'users.view_personal_data', 'tickets.view', 'ledger.view', 'finance.correct', 'finance.approve', 'aml.view',
            'audit.view', 'audit.export', 'commissions.view', 'commissions.manage',
            'complaints.view', // lecture seule (réclamations liées à une transaction)
        ],
        'support' => [
            'dashboard.view', 'events.view', 'users.view', 'users.suspend', 'tickets.view',
            'kyc.view', 'kyc.approve', 'complaints.view', 'complaints.manage',
        ],
        'compliance' => [
            'dashboard.view', 'events.view', 'users.view', 'users.view_personal_data', 'users.suspend',
            'tickets.view', 'ledger.view', 'settings.view', 'responsible_gaming.view',
            'responsible_gaming.manage', 'aml.view', 'aml.review', 'audit.view', 'audit.export',
            'kyc.view', 'kyc.approve', 'kyc.reject', 'complaints.view', 'complaints.manage', 'pos.view',
        ],
        // V2-G03 : plafonds de risque (paramètres du groupe Risque seulement), exposition, AML, mise maximale d'un
        // joueur, suspension d'un marché ; ni ledger ni corrections financières.
        'risk_fraud' => [
            'dashboard.view', 'events.view', 'markets.suspend', 'users.view', 'tickets.view', 'settings.view',
            'risk.manage', 'aml.view', 'aml.review', 'audit.view', 'audit.export', 'complaints.view', 'complaints.manage', 'pos.view',
        ],
        // V2-G03, D-13 : agents et commissions en consultation ; ni ledger global ni taux de commission.
        'agent_manager' => [
            'dashboard.view', 'users.view', 'agents.view', 'agents.manage', 'commissions.view',
        ],
    ],

];
