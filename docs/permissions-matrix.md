# Matrice des permissions (rôle × action × ressource)

**Validée le 2026-10-29 par Rubly PLAISIR — décision [D-07](decisions/D-07-roles-admin.md) (tâche P0-06).** Chaque ligne validée doit avoir un test API (tâche P6-09).

> Implémentation : [`backend/config/permissions.php`](../backend/config/permissions.php) (P2-04) — synchronisé en base par
> `PermissionSeeder`. Toute modification de cette matrice se fait **dans la même PR** que la config.
> Vérification côté API : middleware `permission:<slug>` ou `Gate::allows('<slug>')`.
> Les permissions d'un rôle ne sont modifiables par aucune route : seule l'attribution des rôles l'est
> (`PUT /admin/users/{id}/roles`, Super Admin uniquement, jamais sur soi-même, motif obligatoire).

> **V2-G03 (#230), à valider :** colonnes Risk & Fraud et Gestion des agents ; ligne « Utilisateur — suspendre,
> limiter sa mise maximale » scindée en deux ; lignes « Paramètres — plafonds de risque », « Agents » et
> « Commissions des agents » ajoutées. Aucun accès des cinq rôles existants n'est retiré.

> **V2-G04 (#232) :** lignes « Réclamations » validées par Rubly PLAISIR le 2026-11-22 (commentaire de #232) :
> `complaints.view` et `complaints.manage` ; Finance en lecture seule (réclamations liées à une transaction) ;
> ni Opérations ni Gestion des agents.

Légende : ✅ autorisé · 👁 lecture seule · 2️⃣ double validation · ❌ interdit

| Ressource / action | Super Admin | Opérations | Finance | Support | Conformité | Risk & Fraud | Gestion des agents |
|---|---|---|---|---|---|---|---|
| Vue d'ensemble | 👁 | 👁 | 👁 | 👁 | 👁 | 👁 | 👁 |
| Événements & marchés — consulter | ✅ | ✅ | 👁 | 👁 | 👁 | 👁 | ❌ |
| Marché — suspendre / masquer, ou tous ceux d'un match (motif) | ✅ | ✅ | ❌ | ❌ | ❌ | ✅ | ❌ |
| Match — changer l'heure, reporter, annuler, masquer (motif ; D-05) | ✅ (2️⃣ pour annuler un match commencé) | ✅ (2️⃣ pour annuler un match commencé) | ❌ | ❌ | ❌ | ❌ | ❌ |
| Cotes — fixer à la main / valider (motif ; D-18) | ✅ (2️⃣ au-delà de ±20 %) | ✅ (2️⃣ au-delà de ±20 %) | ❌ | ❌ | ❌ | ❌ | ❌ |
| Résultats — saisir / valider | 2️⃣ | 2️⃣ | ❌ | ❌ | ❌ | ❌ | ❌ |
| Règlement — lancer / relancer | — | — | — | — | — | — | — |
| Utilisateurs — rechercher / consulter | ✅ | ❌ | 👁 | 👁 (email et téléphone masqués) | 👁 | 👁 (email et téléphone masqués) | 👁 (email et téléphone masqués) |
| Utilisateur — suspendre (motif) | ✅ | ❌ | ❌ | ✅ | ✅ | ❌ | ❌ |
| Utilisateur — limiter sa mise maximale (motif) | ✅ | ❌ | ❌ | ✅ | ✅ | ✅ | ❌ |
| Tickets et exposition — consulter | ✅ | 👁 | 👁 | 👁 | 👁 | 👁 | ❌ |
| Ticket — annuler (motif ; mise rendue, gain repris) | 2️⃣ | 2️⃣ | ❌ | ❌ | ❌ | ❌ | ❌ |
| Ticket — imprimer une copie de vérification, non encaissable (motif, format) | ✅ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ |
| Ledger / rapprochement / transactions des prestataires de paiement — consulter | 👁 | ❌ | ✅ | ❌ | 👁 | ❌ | ❌ |
| Correction financière | 2️⃣ | ❌ | 2️⃣ | ❌ | ❌ | ❌ | ❌ |
| Solde joueur — dépôt / retrait reçu hors plateforme (motif) | ✅ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ |
| Portefeuille marchand (Plop Plop, verse les retraits) — consulter le solde | 👁 | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ |
| Paramètres (limites, règles, fournisseur) | ✅ (versionné) | ❌ | ❌ | ❌ | 👁 | 👁 | ❌ |
| Paramètres — plafonds de risque (perte maximale par match et par marché) | ✅ (versionné) | ❌ | ❌ | ❌ | 👁 | ✅ (versionné) | ❌ |
| Points de vente — paramètres (seuils et délais ; D-22, V2-H08 ; `pos.view` / `pos.manage`) | ✅ (versionné) | ❌ | ❌ | ❌ | 👁 | 👁 | ❌ |
| Points de vente — consulter / créer, modifier, changer le statut, nommer l'Admin PDV (motif ; D-22, V2-H05) | ✅ | ❌ | ❌ | ❌ | 👁 | 👁 | ❌ |
| Points de vente — comptes Admin PDV et caissiers : consulter / créer, transférer, désactiver (motif ; V2-H05) | ✅ | ❌ | ❌ | ❌ | 👁 | 👁 | ❌ |
| Points de vente — caisses : consulter / attribuer une caisse à l'Admin PDV, la lui retirer (motif ; V2-H06, K4 : les caissiers sont attribués par l'Admin PDV dans son espace) | ✅ | ❌ | ❌ | ❌ | 👁 | 👁 | ❌ |
| Points de vente — blocages de caisse : historique / bloquer la caisse entière ou une opération, lever (motif ; V2-H07 ; l'Admin PDV voit les blocages en cours sans le motif) | ✅ | ❌ | ❌ | ❌ | 👁 | 👁 | ❌ |
| Points de vente — sessions de caisse : consulter, écarts / forcer la fermeture d'une session laissée ouverte (motif ; V2-H09 ; l'Admin PDV le fait aussi pour son PDV) | ✅ | ❌ | ❌ | ❌ | 👁 | 👁 | ❌ |
| Points de vente — opérations au guichet : consulter le journal (lecture seule ; V2-H20 ; opérations réussies seulement, les refus sont dans l'Audit Log) | 👁 | ❌ | ❌ | ❌ | 👁 | 👁 | ❌ |
| Points de vente — statistiques : consulter et exporter en Excel (lecture seule ; V2-H19 ; tous les PDV, par catégorie, journées d'Haïti ; export tracé) | 👁 | ❌ | ❌ | ❌ | 👁 | 👁 | ❌ |
| Points de vente — alertes : consulter (lecture seule ; tous les PDV qui ont une alerte, sans l'identité des clients) | 👁 | ❌ | ❌ | ❌ | 👁 | 👁 | ❌ |
| Limites jeu responsable | 👁 | ❌ | ❌ | ❌ | ✅ | ❌ | ❌ |
| Alertes AML — consulter / classer ou signaler (motif) | 👁 | ❌ | 👁 | ❌ | ✅ | ✅ | ❌ |
| KYC — consulter les pièces, valider un dossier (motif) | ✅ | ❌ | ❌ | ✅ | ✅ | ❌ | ❌ |
| KYC — refuser un dossier (motif) | ✅ | ❌ | ❌ | ❌ | ✅ | ❌ | ❌ |
| Réclamations — consulter (file, fiche, pièces jointes ; chaque ouverture de pièce auditée) | ✅ | ❌ | 👁 | ✅ | ✅ | ✅ | ❌ |
| Réclamations — traiter : répondre ou noter, changer le statut (motif), attribuer | ✅ | ❌ | ❌ | ✅ | ✅ | ✅ | ❌ |
| Audit & exports | 👁 | ❌ | 👁 | ❌ | 👁 | 👁 | ❌ |
| Gérer les rôles des autres | ✅ (jamais les siens) | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ |
| Agents — consulter / créer, rattacher un joueur, suspendre (motif) | ✅ | ❌ | ❌ | ❌ | ❌ | ❌ | ✅ |
| Commissions des agents — consulter | 👁 | ❌ | 👁 | ❌ | ❌ | ❌ | 👁 |
| Commissions des agents — modifier les taux | 2️⃣ | ❌ | 2️⃣ | ❌ | ❌ | ❌ | ❌ |

Règles : aucun rôle ne peut s'accorder lui-même des permissions ; MFA non exigé depuis le 2026-12-07 (décision du propriétaire, `IDENTITY_ADMIN_MFA_REQUIRED`) ; 2️⃣ = l'initiateur et le validateur sont deux comptes différents (limites d'action : voir D-07 §3) ;
toute action ✅/2️⃣ sur une donnée sensible est journalisée avec motif.
Règlement : automatique (jobs), relancé seulement par la commande serveur `settlement:run` ; aucune route
d'administration en V1 (`settlement.run` / `settlement.approve` réservées).

Risk & Fraud (V2-G03) : plafonds de risque (seulement les paramètres du groupe « Risque », permission `risk.manage`),
exposition, alertes AML, mise maximale d'un joueur, suspension d'un marché ; aucun accès au ledger ni aux corrections
financières. Les multi-comptes (V2-C05, #158) lui seront ouverts avec cette tâche.
Gestion des agents (V2-G03, D-13) : agents et commissions en consultation ; ni ledger global ni taux de commission
(fixés par la Finance ou le Super Admin, à double validation). Les documents des agents sont validés par la
Conformité (D-13, AG-10).
Agents et commissions : **pas encore de route** (V2-G01, V2-G02). Comme pour le règlement, le test vérifie que leurs
permissions sont réservées aux bons rôles ; les routes futures devront s'y rattacher.

Comptes des points de vente (V2-H03, D-22 PV-5, choix A2) : Admin PDV et caissier ne sont **pas des rôles** de cette
matrice. Ce sont des types de compte (`account_type` : `pos_admin`, `cashier`), sans rôle admin, limités à l'espace
`/pos` (toute autre route : 403 `pos_account_scope`), MFA obligatoire. Leurs droits par opération sont donnés dans
leur PDV (V2-H06). Le Super Admin réinitialise le MFA d'un caissier (téléphone perdu) par la route existante
`DELETE /admin/users/{id}/mfa`, avec motif ; toutes les sessions ouvertes du compte sont alors fermées. Un compte PDV
ne reçoit jamais de rôle de cette matrice (`PUT /admin/users/{id}/roles` : 422 `pos_account_no_role`).

## Tests API (P6-09)

[`backend/tests/Feature/Modules/Admin/PermissionMatrixTest.php`](../backend/tests/Feature/Modules/Admin/PermissionMatrixTest.php) :
un test par ligne du tableau. Chaque route de la ligne est appelée par un administrateur de chacun des sept rôles
(MFA vérifiée) : rôle autorisé → la requête passe le contrôle de permission ; rôle interdit → `403 forbidden`.

- Les permissions de `config/permissions.php` (et celles appliquées en base) sont comparées à ce tableau, rôle par rôle.
- Toute route `/api/v1/admin/*` doit appartenir à une ligne : une nouvelle route sans ligne fait échouer les tests.
- KYC (V2-C03) : le Support examine et valide les dossiers (pièce d'identité et selfie, chaque ouverture auditée)
  sans avoir `users.view_personal_data` ; seuls la Conformité et le Super Admin refusent un dossier.
- Réclamations (V2-G04) : la Finance lit la file, les fiches et les pièces jointes sans pouvoir répondre, changer le
  statut ni attribuer. Une réclamation n'est attribuée qu'à un administrateur qui a `complaints.manage`
  (`complaint_assignee_invalid`). Détail des règles : `AdminComplaintTest`.
- 👁 Support (D-07, I2) : email et téléphone masqués, ni profil ni rôles dans la fiche utilisateur ; coordonnées
  complètes pour les rôles qui ont `users.view_personal_data`.
- 2️⃣ : le demandeur ne valide jamais sa propre demande (`self_approval_forbidden`) ; « jamais les siens » pour les rôles
  (`cannot_modify_own_roles`). Détail des circuits et des limites d'action de D-07 (délai M3 `approver_role_too_recent`) :
  `FinanceCorrectionsApiTest`, `ResultCorrectionApiTest`, `TicketVoidApiTest`, `RbacTest`.
- Gestion d'un match (audit du 2026-11-22, A1 et A3 ; permissions `events.update` et `markets.suspend`) :
  `EventManagementApiTest`. Annuler un match pas encore joué est immédiat ; un match commencé passe par une demande de
  résultat « annulé » validée par un second administrateur (`results.approve`).
- **Règlement — lancer / relancer** (« — ») : le test vérifie que `settlement.run` / `settlement.approve` restent
  réservées au Super Admin et à la Finance et qu'**aucune route** ne les expose ; une route future devra être rattachée
  à cette ligne du test.
