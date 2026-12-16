# Suivi du module Points de vente (phase V2-H)

Décision [D-22](decisions/D-22-points-de-vente.md) · Spécification [pdv-spec.md](pdv-spec.md) · Responsable : Benginio · Développeur : Vaillant (`Vaillantval`, depuis le 13/12)

## État général (13/12)

| Point | État |
|---|---|
| Signature de D-22 par Rubly | ❌ Non signée. Ne bloque pas : Rubly a fusionné D-22 et la spécification (#384) le 06/12 et donné son accord pour la suite |
| Code | Fusionné dans `develop` : #384 à #426 (voir le tableau des tâches). Fusions du 10 au 13/12 décidées par Benginio (chef de projet, nommé par Rubly le 10/12), Rubly étant indisponible, avec un commentaire de trace sur chaque PR |
| Production | **Pas encore** : la Production tourne `main` (0fdd626 au 13/12), sans le module. Le premier déploiement de `develop` appliquera 12 migrations, dont 9 `pos_*` (plan : [mise-en-production-pdv.md](ops/mise-en-production-pdv.md)) |
| Interrupteur | `PDV_ENABLED`, éteint par défaut (V2-H01) : rien du module n'est visible ni appelable tant qu'il est éteint |

## Choix de conception validés (note V2-H01, 04/12)

- **A1.** Ticket au porteur rattaché au compte technique (`pos_house`) du PDV.
- **A2.** Comptes PDV : type de compte distinct (`pos_admin`, `cashier`), jamais un rôle admin.
- **A3.** Registre des espèces par caisse, en ajout seul ; aucun nouveau type d'écriture dans le ledger.
- **A4.** Retrait en point de vente : nouveau mode de versement du circuit de retrait existant.

- **G4.** Codes secrets hachés en HMAC-SHA256 avec une clé dédiée `POS_CODE_KEY` (ajoutée en V2-H12, quand elle sert).
- **G5.** Sessions de caisse obligatoires (V2-H09, V2-H10).

- **G1.** Pas de pari payé par le portefeuille au guichet dans la première version : mise toujours en espèces (avec ou
  sans compte). Raison : le caissier pourrait débiter un portefeuille sans l'accord du joueur.
- **G2.** Le gain d'un ticket rattaché à un compte va toujours sur le portefeuille (règlement existant) ; les espèces
  passent par un retrait par code (§ 2.5). Seul le ticket au porteur est payé en espèces. Raison : pas de double paiement,
  règlement de Rubly inchangé.
- **G3.** L'interrupteur des retraits (`PAYMENTS_WITHDRAWALS_ENABLED`) couvre aussi les retraits en point de vente :
  coupé, ni création ni paiement de code ; les codes en attente expirent normalement (montant rendu).
- **G7.** Pas de pari en direct au guichet dans la première version (délai d'acceptation D-20, refus possible après
  impression).

- **G6.** `account_type` créé par V2-H03 (`player`, `agent`, `pos_admin`, `cashier`, `pos_house`), aligné sur le
  contrat des agents (#383) ; « admin » reste déduit des rôles. Les agents (#226) le réutilisent.
- **MFA des caissiers (PV-6).** Même MFA par code que les admins, pour les Admins PDV et les caissiers. Téléphone perdu :
  réinitialisation par le Super Admin seul, avec motif, après vérification de l'identité (spécification § 14.3).

**En attente de décision :** G8 (ligne du runbook après la fusion de #382).

## Répartition des tâches (14/12)

Principe : Vaillant commence là où une erreur ne coûte pas d'argent et prend plus de responsabilités au fil de ses PR.
Benginio garde ce qui touche à l'argent, au serveur et aux secrets. **Chacun relit les PR de l'autre.**

### Vaillant

| Ordre | Tâche | Détail |
|---|---|---|
| 1 | Prise en main | Projet en local (`README`), lecture de [`PASSATION.md`](PASSATION.md), [pdv-spec.md](pdv-spec.md), ce suivi et [D-22](decisions/D-22-points-de-vente.md) ; suites de tests lancées (frontend avec `--maxWorkers=2`) |
| 2 | Première PR : documentation et `ext-zip` | Texte MFA dépassé (« non exigé depuis le 07/12 ») dans [permissions-matrix.md](permissions-matrix.md), le README d'IdentityAccess et le commentaire de `config/identity.php` : exigé en Production depuis le 13/12, toujours exigé pour les comptes PDV ; `docker/staging/staging.env.example` : `IDENTITY_ADMIN_MFA_REQUIRED=true`, comme la Production ; `ext-zip` déclarée dans `composer.json` (export Excel) |
| 3 | V2-H23, parcours du caissier de bout en bout | Playwright (`e2e/`) : ouverture de session, dépôt, écran Retrait (lecture d'un code), déconnexion après inactivité, fermeture de session ; module allumé dans l'environnement du test seulement |
| 4 | Export CSV du journal d'audit | Illisible dans un Excel réglé en anglais (même défaut que celui corrigé par le `.xlsx`, #424) ; `Accept: text/csv` encore annoncé dans `frontend/src/shared/api/client.ts` |
| 5 | Alertes plus réactives pour l'Admin PDV (option A) | Relecture toutes les 15 s, en arrière-plan et au retour sur l'onglet ; compteur dans l'en-tête et le titre de l'onglet |
| 6 | Bouton « Expliquer cet écart » (option A) | Admin de ce PDV, ligne de journal, sans migration |
| 7 | Plus tard | Écrans du caissier pour les paris (V2-H22), une fois V2-H14 débloquée ; le backend de l'argent reste à Benginio |

### Benginio

| Tâche | Raison |
|---|---|
| Mise en Production de `develop` (A2 à A7, jour J, PDV pilote) : [plan](ops/mise-en-production-pdv.md) | Accès au serveur, secrets, approbation des déploiements |
| V2-H12 1re partie (circuit de retrait), puis « Payer le retrait » | Argent réel ; V2-H13 (écran du joueur) confiée à Vaillant |
| Staging séparé | Serveur, coût ; condition de V2-H14 |
| V2-H14 à V2-H18 (paris, gains, annulations au guichet) | Cœur de l'argent ; relecture par Vaillant |
| Plop Plop, revendeurs (D-23) | Secrets et argent |

### Règles de travail à deux

1. Une branche par tâche, partie du dernier `develop` ; une PR vers `develop`, relue par l'autre avant la fusion. Seul
   Benginio fusionne dans `main` et déploie.
2. Petites PR, une tâche à la fois.
3. Prévenir l'autre avant de toucher aux fichiers communs : `backend/config/permissions.php`, `PermissionMatrixTest`,
   `frontend/src/index.css`, les `routes.php`.
4. Aucun accès de Vaillant au serveur de Production, au `.env` de Production, aux secrets ni aux données réelles :
   base de dev et comptes de démonstration seulement.
5. Le backend reste la seule vraie protection : un contrôle d'écran a toujours son contrôle côté serveur ; un endpoint
   manquant est signalé, jamais contourné. Aucune commande qui supprime ou réinitialise des données ou des volumes
   Docker.

## Tâches

| ID | Tâche | Dépend de | PR | État |
|---|---|---|---|---|
| V2-H01 | Interrupteur `PDV_ENABLED`, squelette du module, note de conception | — | #386 | ✅ Fusionnée |
| V2-H02 | Modèle de données : PDV, caisses, Admin PDV unique, caissiers, devise HTG | H01 | #393 | ✅ Fusionnée |
| V2-H03 | Comptes PDV (type distinct, MFA), matrice des permissions | H02 | #395 | ✅ Fusionnée |
| V2-H04 | Isolation par PDV, audit `pos.*` | H03 | #401 | ✅ Fusionnée |
| V2-H05 | API Super Admin : PDV, Admin PDV, caissiers, transfert, remplacement, secours | H04 | #402 | ✅ Fusionnée |
| V2-H06 | API Admin PDV : caisses, attributions, permissions, profil d'impression | H05 | #405 | ✅ Fusionnée |
| V2-H07 | Blocages : caisse entière et par opération | H06 | #406 | ✅ Fusionnée |
| V2-H08 | Paramètres PDV (Super Admin) | H01 | #394 | ✅ Fusionnée |
| V2-H09 | Sessions de caisse et registre des espèces | H06, H08 | #407 | ✅ Fusionnée |
| V2-H10 | Règle d'autorisation § 5.1, idempotence, verrous | H07, H09 | #408 | ✅ Fusionnée |
| V2-H11 | Dépôt au guichet | H10 | #409 | ✅ Fusionnée |
| V2-H12 | Retrait en point de vente par code (§ 2.4, § 2.5) | H10 | #414, #421, #422, #426 | 🔄 2e partie a fusionnée : codes, lecture au guichet, anti-essais, écran Retrait, levée du blocage par l'Admin PDV, validation au-delà du seuil. 1re partie (demande du joueur, circuit commun des retraits) : branche `feature/pdv-h12-1-retrait-guichet`. **Reste** : 2e partie b (« Payer le retrait ») |
| V2-H13 | Écran joueur « Retrait en point de vente » | H12 1re partie | | ⏳ Après la fusion de H12 1re partie ; confiée à **Vaillant** |
| V2-H14 | Adaptation du module des paris (vente au nom d'un PDV) | H10, accord de Rubly | #416 (note, ouverte) | ⏳ Bloquée : cœur de l'argent, Staging + relecteur externe + accord écrit du propriétaire |
| V2-H15 | Pari au guichet, QR code | H14 | | ⏳ Bloquée (H14) |
| V2-H16 | Impression navigateur : 80 mm, POS H10 58 mm, A4 | H15 | #413 | 🔄 1re partie fusionnée (reçu de dépôt, ticket de test) ; tickets de pari après H15 |
| V2-H17 | Paiement des gains au guichet | H16 | | ⏳ Bloquée (H15, H16) |
| V2-H18 | Annulation au guichet (3 niveaux) | H16 | | ⏳ Bloquée (H15, H16) |
| V2-H19 | Statistiques | H11, H12, H15 à H18 | #418, #424, #425 | 🔄 1re partie fusionnée : dépôts, retraits, refus, écarts, caissiers actifs ; Admin PDV et Super Admin ; export Excel. Statistiques des paris après H15 à H18 |
| V2-H20 | Écrans Super Admin | H05, H07, H19 | #411, #418, #423 | 🔄 Fusionnée sans les paris : PDV, comptes, blocages, journal des opérations, statistiques, alertes de tous les PDV |
| V2-H21 | Écrans Admin PDV | H06, H19 | #412, #418, #421, #422, #426 | 🔄 Fusionnée sans les paris : caisses, caissiers, sessions, opérations, audit, alertes, statistiques, levée du blocage, validation des retraits |
| V2-H22 | Écrans Caissier (ordinateur et POS H10) | H11, H12, H15 à H18 | #410, #414, #415 | 🔄 Session, dépôt, écran Retrait (sans paiement), déconnexion après inactivité (§ 14.3). **Reste** : paiement du retrait, pari, paiement des gains, annulation |
| V2-H23 | Revue de sécurité finale, tests de bout en bout, documentation | Toutes | #415 (passe § 14) | ⏳ Faisable en partie maintenant : parcours caissier de bout en bout (Playwright, **Vaillant**), documentation d'exploitation |

## À décider avec Rubly

- ~~**V2-H12, 1re partie**~~ : décidée par Benginio le 15/12 (Rubly a quitté le projet), voir le journal.
- **V2-H14** : relire la note de conception #416 ; conditions posées pour le cœur de l'argent (Staging, relecteur externe,
  accord écrit du propriétaire).
- **Ajouts dans ses fichiers, à valider** : `MfaService::confirmCode()` (#421, ajout seul) ; règle de levée du blocage des
  codes (§ 2.5, décidée par Benginio le 09/12).
- **Super Admin à la place de l'Admin PDV** (valider un retrait, lever un blocage) : non prévu, à décider.
- **Export** : `frontend/src/shared/api/client.ts` annonce encore `Accept: text/csv` et `export.csv` ; l'export CSV du
  journal d'audit s'ouvre mal dans un Excel réglé en anglais (même défaut que celui corrigé par le .xlsx, #424).
- **`ext-zip`** à déclarer dans `composer.json` (installée dans les deux images, mais rien ne le vérifie).
- **G8** : ligne du runbook après la fusion de #382.
- **Temps réel des alertes** (Reverb) : décision d'architecture.

## Reporté (décidé par Benginio)

- Bouton « Expliquer cet écart » dans les alertes (option A recommandée : Admin de ce PDV, ligne de journal, sans
  migration).
- Alertes plus réactives pour l'Admin PDV : relecture toutes les 15 s, compteur dans l'en-tête et le titre de l'onglet ;
  son ou notification activable.
- Stratégie commune d'export (XLSX pour les rapports, CSV normalisé pour les données brutes, socle `Support/Export`).
- Cache du compteur des alertes de tous les PDV (la pastille recalcule tous les PDV chaque minute : sans souci pour
  une dizaine de PDV).
- Mineurs relevés en relecture : l'Admin d'un PDV suspendu peut encore décider une validation (le paiement passera par
  `PosOperationGate`) ; deux Admins qui valident en même temps consomment un code MFA pour rien (pas de double
  validation).

## Avant la mise en Production

Plan complet, étape par étape : [ops/mise-en-production-pdv.md](ops/mise-en-production-pdv.md) (13/12).

- **Sauvegarde** de la base (`pg_dump`) juste avant : le déploiement applique les migrations du module, dont
  `pos_withdrawal_approvals` (ajouts de tables seulement).
- `PDV_ENABLED` reste éteint au déploiement ; allumé ensuite, PDV par PDV, après l'essai en Staging.
- Après le déploiement : `php artisan schedule:clear-cache` si une synchro a été coupée (verrou orphelin, incident du
  11/12), puis `schedule:list` pour vérifier qu'aucune tâche n'affiche « Has Mutex ».
- `POS_CODE_KEY` (codes de retrait) à renseigner dans le `.env` de Production avant d'allumer le module.

## Journal

- **04/12** — Analyse et note de conception V2-H01 ; A1 à A4 validés. Début de V2-H01.
- **04/12** — V2-H01 terminée : interrupteur placé avant l'authentification (une ligne dans `bootstrap/app.php`,
  validée par Benginio) ; `PosSwitchTest` 4/4 ; suite backend 901 réussis, 0 échec, 6 ignorés. Ligne du runbook
  reportée après la fusion de #382.
- **04/12** — G4 et G5 validés. Début de V2-H02 (branche partie de `feature/pdv-h01-interrupteur`).
- **04/12** — V2-H02 terminée : 4 tables, 4 modèles, 4 énumérations ; tests PDV 12/12 ; suite backend 909 réussis,
  0 échec, 6 ignorés (tests propres à PostgreSQL). Tables créées dans la base locale au prochain démarrage du backend.
- **04/12** — V2-H08 avancée avant H03 et H04 (H03 attend #383) : elle n'attendait de H04 que l'action d'audit, qu'elle
  ajoute elle-même (`pos.settings_updated`). Circuit propre au module (`pos_setting_versions`) plutôt qu'un groupe
  dans `PlatformSettings`, qui ne sait pas représenter une valeur « non fixée ». Permissions existantes
  `settings.view` et `settings.update` en attendant la matrice de H03. Bornes techniques seulement : plafonds légaux
  (AGJ-2, AGJ-3, PVJ-1) à ajouter quand leurs valeurs seront connues. Premières routes `/admin/pos/*` : trois tests
  globaux de Rubly les ont vues (option 1 validée) : module allumé dans `AccessAndSessionTest`, ligne provisoire
  « Points de vente — paramètres » dans `PermissionMatrixTest` et `docs/permissions-matrix.md`. Tests PDV 21 réussis,
  1 ignoré ; suite backend 919 réussis, 0 échec, 7 ignorés (tests propres à PostgreSQL) ; Pint OK. Commitée (697aed4).
- **04/12** — G1, G2, G3 et G7 validés par Benginio. Spécification à adapter (§ 2.1, 2.2, 2.5, 5.2, 5.3) ; à montrer
  à Rubly avec la signature de D-22.
- **04/12** — G6 et MFA des caissiers validés par Benginio. Début de V2-H03 (branche partie de
  `feature/pdv-h08-parametres`) : `account_type` (migration, contrainte PostgreSQL), garde central
  `EnsurePosAccountScope` (un compte PDV n'accède qu'à `/pos`, auth, `/me` et ses appareils ; 403 `pos_account_scope`
  ailleurs, y compris sur les routes futures), MFA et durée de session admin pour les comptes PDV, compte technique
  sans connexion. Les contrôles « réservé aux joueurs » des autres modules (`isAdmin`) ne sont pas modifiés : le garde
  central suffit. À proposer à Rubly : refuser un rôle admin à un compte PDV (`PUT /admin/users/{id}/roles`) et fermer
  les sessions ouvertes lors d'une réinitialisation du MFA (V2-H05).
- **04/12** — Rappel V2-H17 : test « copie de vérification au comptoir = aucun paiement » et `counter_payment` de la
  copie de vérification (branche `feature/admin-copie-verification-ticket`) à remplir.
- **04/12** — I1 et I2 validés par Benginio. Début de V2-H04 (branche partie de `feature/pdv-h03-comptes`) :
  `PosAccess` (périmètre relu en base à chaque requête : Admin PDV = ses PDV, caissier = son PDV si actif) ;
  espace `/pos` réservé aux comptes PDV (`EnsurePosAccount`, 404 sinon) ; PDV dans l'adresse
  (`/pos/outlets/{outlet}/…`, I2) vérifié par `ResolvePosOutlet` avant la résolution des modèles : hors périmètre,
  404 identique à un PDV inexistant et `pos.access_denied` dans l'Audit Log ; sous-ressources par `scopeBindings()`.
  `PosAudit` écrit l'Audit Log central (métadonnées `pos` : PDV, caisse, rôle tenu, résultat, référence) et
  `pos_audit_entries` (I1, en ajout seul) ; routes `GET /pos/outlets`, `/pos/outlets/{outlet}`,
  `/pos/outlets/{outlet}/audit-logs` (Admin du PDV, lecture seule, `pos.audit_viewed` réservé au Super Admin).
  Permission dédiée de l'audit de l'Admin PDV en V2-H06. Piège évité : un second `$middleware->alias()` dans
  `bootstrap/app.php` remplacerait tous les alias ; les middlewares PDV sont déclarés par leur nom de classe.
- **04/12** — J1 à J6 validés par Benginio : premier mot de passe par lien email (email obligatoire des comptes PDV) ;
  `pos.view` (Super Admin, Conformité, Risk & Fraud) et `pos.manage` (Super Admin), qui remplacent `settings.*` sur
  les paramètres PDV ; compte technique créé avec le ticket au porteur (H14/H15) ; activation : Admin PDV et un
  caissier actifs (une caisse à partir de H06) ; protections dans le code de Rubly en commit séparé ; H05 en deux
  livraisons. Le « secours » (§ 1.1) attend les tâches qui créent des demandes (H12, H18).
- **04/12** — V2-H05-1 : `/admin/pos/outlets` (liste et recherche, fiche, création inactive avec code `PDV-0001`
  attribué par le serveur, modification, statut avec motif et transitions fermées, fermeture définitive, Admin PDV
  avec motif réservé au Super Admin dans l'audit). `EnsurePosAccountScope` enregistre désormais ses refus
  (`pos.access_denied`, § 1.2). Matrice : ligne « Points de vente » et ligne des paramètres définitive.
- **04/12** — V2-H05-2 : `/admin/pos/accounts` (liste filtrée, fiche, coordonnées masquées sans
  `users.view_personal_data`) ; création d'un Admin PDV (sans PDV, rattaché par sa nomination) ou d'un caissier
  (rattaché à son PDV), email obligatoire, mot de passe aléatoire inconnu et lien « mot de passe oublié » envoyé après
  la transaction (J1) ; email et téléphone normalisés avant la règle d'unicité ; transfert d'un caissier (ses caisses
  de l'ancien PDV lui sont retirées) et statut dans son PDV, avec motif, réservés au Super Admin dans l'audit.
  Commit séparé (J5) dans le code de Rubly : `RoleAssignmentService` refuse tout rôle à un compte PDV
  (`pos_account_no_role`) ; `MfaService::reset` ferme toutes les sessions du compte.
- **04/12** — K1 à K6 validés par Benginio. V2-H06 (branche partie de `feature/pdv-h05-super-admin`) : caisses de
  l'Admin PDV (`/pos/outlets/{outlet}/registers`, code `C1` attribué par le serveur K2, création inactive K3, nom et
  profil d'impression, activation), caissiers du PDV (`/staff`), attribution avec opérations permises
  (`pos_assignment_permissions`, une ligne par opération K1 ; la liste envoyée remplace la précédente), retrait,
  « mes caisses » (`/my-registers`). Caissier d'un autre PDV : 404 ; caissier désactivé : `cashier_disabled` ;
  l'Admin PDV qui se vise lui-même : 403 et `pos.access_denied`. Super Admin (K4, `pos.manage`, motif) : attribution
  d'une caisse à l'Admin du PDV, et consultation des caisses (`pos.view`, ajoutée pour connaître leurs identifiants).
  K5 : droits de l'Admin PDV fixes en v1, l'audit du PDV revient à son Admin. K6 : PDV fermé → `outlet_closed`,
  suspendu → encore modifiable. Activation d'un PDV : une caisse active attribuée à un caissier actif (`register`
  dans `missing`). Transfert d'un caissier : ses permissions partent avec ses caisses.
- **04/12** — L1 à L6 validés par Benginio. V2-H07 (branche partie de `feature/pdv-h06-caisses`) :
  `pos_register_blocks` (une ligne par blocage, caisse entière ou opération financière, levée unique, ni suppression ni
  modification : déclencheurs PostgreSQL et garde du modèle ; un seul blocage actif par caisse et opération, index
  unique partiel). Super Admin : historique (`pos.view`), blocage et levée avec motif (`pos.manage`), audit
  `pos.register_blocked` / `pos.register_unblocked` réservé au Super Admin (L5). Admin PDV : `GET /blocks`, blocages
  en cours sans motif ; « mes caisses » : champ `blocked`. `PosBlocks::assertOperationAllowed` (pour H10) : refuse
  hors transaction, verrouille la caisse, `register_blocked` / `operation_blocked`, jamais la consultation (L3).
  Test PostgreSQL (déclencheurs, index, verrou `FOR UPDATE`) ignoré sous SQLite : à lancer sur PostgreSQL.
- **04/12** — M1 à M8 validés par Benginio. V2-H09 (branche partie de `feature/pdv-h07-blocages`) :
  `pos_cash_sessions` (une session ouverte par caisse et par caissier, index uniques partiels M1 ; fonds déclaré
  comparé au comptage précédent M2 ; théorique, écart et tolérance figés à la fermeture ; garde PostgreSQL : fermée une
  seule fois) et `pos_cash_movements` (registre en ajout seul A3, contrainte de signe par type ; H09 n'écrit que le
  fonds d'ouverture). Caissier : ouvrir, consulter, fermer à l'aveugle (M3). Admin PDV : liste avec filtre « écarts »
  (M4), fiche avec mouvements et solde, fermeture forcée avec motif (M5) ; Super Admin : `/admin/pos/sessions`.
  Ouverture : PDV actif, caisse active, attribution ; blocage sans effet (M6). Pas de correction manuelle (M7).
  M8 : retrait d'une caisse et transfert refusés (`session_open`) tant que la session est ouverte ; désactivation
  toujours possible. `PosCash` pour H10 et suivantes (`assertSessionOpen`, `record`, `insufficient_cash`). Test
  PostgreSQL (déclencheurs, contrainte de signe, index) ignoré sous SQLite.
- **04/12** — N1 à N8 validés par Benginio. V2-H10 (branche partie de `feature/pdv-h09-sessions`) :
  `PosOperationGate` (N1), sept conditions dans l'ordre avec leurs codes (N2), verrous PDV partagé, caisse, session
  (N3), double idempotence et journal `pos_counter_operations` en ajout seul (N4), consultation sans session ni blocage
  (N5), refus tracés après annulation (`pos.operation_refused`, visible de l'Admin PDV, N6), limiteur
  `pos-operations` (N7, `AppServiceProvider`), aucune route d'opération réelle : tests par une route d'essai (N8).
  `PosOperationRequest` : montant entier strict, HTG, champs fixés par le serveur refusés. Fichiers de Rubly :
  `AuditAction` (+6), `AppServiceProvider` (+limiteur). Test PostgreSQL ignoré sous SQLite.
- **04/12** — O1 à O8 validés par Benginio. V2-H11 (branche partie de `feature/pdv-h10-autorisation`) : recherche du
  compte par téléphone exact (O1), affichage réduit et audit `pos.customer_lookup` (O2), jeton chiffré lié au caissier
  et à la caisse, 10 minutes (O3), joueur actif au portefeuille non gelé (O4), mêmes contrôles que le dépôt en ligne :
  KYC, limites du joueur avec dépôts en attente, AML (O5), espèces et ledger dans la même transaction (O6), reçu sans
  solde (O7), pas d'annulation (O8). `PosOperationGate::assertCanOperate` (conditions 1 à 6 sans opération). Aucune
  migration. Fichiers de Rubly : `LedgerService` (+`counterDeposit`), `PaymentService` (`pendingDepositsMinor`
  public), `AuditAction` (+1).
- **05/12** — V2-H22, 1re partie (branche partie de `feature/pdv-h11-depot`), validée par Benginio : écrans Caissier
  pour la session et le dépôt, sur ordinateur et terminal tactile H10 (`frontend/src/features/pos`). `/pos/login`
  (téléphone ou email, puis MFA), choix de la caisse, ouverture de session au pavé numérique, menu des opérations
  permises et non bloquées, fermeture à l'aveugle, dépôt (téléphone, confirmation du client, montant, récapitulatif,
  reçu sans solde). Une clé d'idempotence par dépôt, gardée après une coupure réseau ; double clic sans double dépôt.
  Limites affichées : celles qui existent (limite de dépôt du joueur, KYC, montant, débit) ; aucune limite par PDV
  n'existe (spec et backend). « Espèces insuffisantes » : message prêt, utile à partir du retrait (H12). Fichier
  partagé touché : `app/router.tsx` (routes `/pos`, groupées avec le site des joueurs ; `site.test.tsx` inchangé).
- **05/12** — Essai réel des écrans Caissier en local (données d'essai, module allumé sur la machine de Benginio
  seulement) : session, dépôt de 10 000 HTG, fermeture avec écart signalé, tout vérifié en base. Texte de fermeture
  corrigé (261565e) : l'écart est enregistré, aucune notification n'est envoyée.
- **05/12** — V2-H20, 1re partie sans statistiques, option B (deux livraisons). a (b43f256) : section « Points de
  vente » de l'administration (`pos.view`, actions avec `pos.manage`) : PDV, fiche, caisses, blocages, caisse de
  l'Admin PDV, sessions et fermeture forcée. b : endpoint `GET /admin/pos/operations` (journal en lecture seule, ligne
  de la matrice des permissions), écrans des comptes PDV, des paramètres et du journal. Section dans le groupe
  « Contrôle » (spec § 3). Fichiers partagés : `admin/navigation.ts`, `app/router.tsx`, `PermissionMatrixTest`,
  `docs/permissions-matrix.md` (ajouts). Statistiques : après H19.
- **05/12** — V2-H21, 1re partie a (branche partie de `a04e8fa`, frontend seul, endpoints V2-H06 et V2-H07) : espace
  de gestion de l'Admin PDV dans le site PDV (`/pos/outlets/:id/manage`, lien « Gérer ce point de vente » sur
  l'accueil, pour l'Admin de ce PDV seulement). Onglet Caisses : création (nom, appareil d'impression), renommage,
  activation et désactivation confirmées, caissiers attribués et leurs opérations (liste complète, avant et après
  confirmés), retrait d'une attribution, blocages en cours sans motif. Sa propre caisse (donnée par le Super Admin)
  reste en lecture seule ; il n'est jamais proposé à l'attribution. Onglet Caissiers : statut et caisses, lecture
  seule (comptes gérés par le Super Admin). b à venir : endpoint du journal des opérations du PDV, sessions,
  opérations, audit. Fichier partagé : `app/router.tsx` (ajouts).
- **05/12** — Essai réel de H21-1a par Benginio (Admin PDV d'essai, base locale) : caisse C2 créée, activée et
  attribuée au caissier d'essai, vérifié en base et dans l'audit du PDV.
- **05/12** — V2-H21, 1re partie b : endpoint `GET /pos/outlets/{outlet}/operations` (journal du PDV pour son Admin,
  filtres partagés avec H20) ; onglets Sessions (filtre « écarts », fiche, fermeture forcée avec montant et motif),
  Opérations et Audit (jamais relu automatiquement : chaque lecture est journalisée). Correction : le jour de fin des
  filtres de dates des sessions et de l'audit est maintenant inclus (il s'arrêtait à minuit), comme pour les
  opérations. Bouton « Confirmer » amené à l'écran avec le focus (retour de l'essai). Fichier partagé :
  `app/router.tsx` (ajouts).
- **05/12** — Audit de l'Admin PDV, retour de l'essai (un changement de date = une lecture journalisée de plus) :
  les filtres se règlent en brouillon et partent ensemble avec « Appliquer les filtres » ; mention « Filtres modifiés,
  non appliqués. » tant que ce n'est pas fait ; « Effacer » et « Actualiser » inchangés. Frontend seul.
- **05/12** — Audit de l'Admin PDV : le filtre de référence ignore les majuscules et les espaces autour, comme
  l'onglet Opérations (une référence tapée en minuscules ne trouvait rien) ; champ renommé « Référence du reçu », avec
  l'exemple « POS-… » et une aide (retour de l'essai : on ne savait pas quoi y taper).
- **05/12** — Revue de sécurité anticipée (H23, lecture seule) : 1 point élevé, 3 moyens, plusieurs faibles ; aucun accès
  entre PDV, aucun contournement du MFA. Lot 1 corrigé : un dépôt ne peut plus être crédité deux fois. Le jeton de la
  recherche du client porte un numéro unique, qui sert de clé d'idempotence au dépôt (une recherche = au plus un dépôt,
  même si l'écran change de clé) ; l'écran garde la même clé après une issue inconnue (réseau, « en cours », 408, 5xx)
  et ne propose plus que « Réessayer le dépôt ». Aucune migration. Lots 2 et 3 (points moyens et faibles, décisions de
  Rubly) à suivre.
- **05/12** — V2-H16, 1re partie (branche partie de `feature/pdv-h21-admin-pdv`, frontend seul) : reçu de dépôt
  imprimable et ticket de test de l'Admin PDV, au format du profil de la caisse (58 mm, 80 mm, A4), depuis le navigateur ;
  date à l'heure d'Haïti, jamais le solde ; logo noir et blanc repris à l'identique de #385 (mêmes fichiers, aucun conflit à
  la fusion). Ticket de test masqué sur un PDV fermé définitivement. Tickets de pari (QR code) après H14 et H15.
- **05/12** — Reçu de dépôt au choix du client (décision de Benginio) : jamais d'impression automatique, bouton
  « Imprimer un reçu (si le client le demande) » ; règle ajoutée à la spécification.
- **08/12** — V2-H12, 2e partie a (branche partie de `feature/pdv-h16-impression`), validée par Benginio : tout ce qui
  vit dans le module PDV, sans toucher au circuit de retrait de Rubly (1re partie, proposition en attente). Code de
  10 chiffres (dictable, clavier du POS H10), empreinte HMAC-SHA256 avec `POS_CODE_KEY` (G4) ; codes faux comptés dans
  le journal du PDV (permanent), sous verrou de la caisse ; une seule réponse pour tout code inutilisable. Le test du
  journal des opérations vide la table avec CASCADE, comme `AppendOnlyTruncateTest` : elle est maintenant référencée.
  Constat hors PDV : `ESCAPE ''` dans les recherches de l'administration (`UserSearch`, `AdminSupervisionController`,
  `AdminEventController`) fait échouer la requête sous PostgreSQL (SQLSTATE HY093) ; non couvert par la CI
  (`PermissionMatrixTest` y tourne sur SQLite). À signaler à Rubly.
- **08/12** — V2-H22, 2e partie a (même branche que V2-H12, 2e partie a), validée par Benginio : écran « Retrait » du
  caissier. Bouton « Retrait » sur la caisse si la permission est donnée ; code au pavé (zéros en tête gardés, option
  `leadingZeros` du pavé, sans effet sur les montants) ; fiche à vérifier : montant, nom complet, date de naissance,
  pièce validée au KYC, référence, expiration, validation de l'Admin PDV ; messages du retrait (code invalide, saisie
  bloquée avec l'heure du serveur, retraits suspendus, compte non payable). « Payer le retrait » visible mais
  désactivé : le paiement attend V2-H12 1re partie (Rubly) puis 2e partie b.
- **08/12** — Spec § 14.3, déconnexion après inactivité (branche partie de `feature/pdv-h12-retrait-code`), validée par
  Benginio (option A1, 15 min) : paramètre PDV `idle_logout_minutes` (15 min, de 5 à 60) ; `EnsurePosActivity` sur le
  groupe `api`, avant l'authentification et le MFA (sinon, après 30 min, le code MFA était redemandé au lieu de
  déconnecter) : session fermée, 401 `session_idle`, audit `pos.idle_logout`. Les rafraîchissements automatiques de
  l'écran portent `?poll=1` et ne repoussent pas l'échéance ; l'écran envoie un signe de vie (au plus un par minute)
  quand le caissier touche la caisse. Avertissement « Toujours là ? » une minute avant, puis connexion neutre avec le
  message « Caisse déconnectée ». Correction au passage de la déconnexion du 08/12 (85e97b8) : le routeur change de
  page en arrière-plan et la page de connexion se charge à la demande, donc la session pouvait se vider avant le
  changement de page ; c'est maintenant la page de connexion qui termine la session, une fois affichée
  (`usePosSignOut`).
- **09/12** — Passe de sécurité § 14 sur l'existant (branche `feature/pdv-securite-s14`, partie de
  `feature/pdv-h22-inactivite`), validée par Benginio (option A), en avance sur V2-H23. Inventaire des 44 adresses du
  module, puis tests (`PosSecurityChecklistTest`, tests de l'écran). Trou corrigé : l'ouverture, la fermeture et la
  fermeture forcée d'une session acceptaient un montant en texte (« 2500 ») ou en booléen (règle `integer` au lieu de
  `integer:strict`). Ajout : limite `pos-operations` sur ces trois actions d'espèces (§ 14.5). Prouvé sans
  changement : champs fixés par le serveur ignorés sur la gestion des caisses et l'ouverture de session ; filtres des
  sessions et de l'audit de l'Admin PDV limités à son PDV ; code malveillant rendu comme du texte (API en JSON avec
  `nosniff` et `default-src 'none'`, écran et reçu imprimé en texte). Déjà couvert avant : deux sessions ouvertes
  refusées par l'index unique de la base, verrous du dépôt, heure du serveur, accès retiré immédiatement.
- **09/12** — Alertes de l'Admin PDV (spec § 2.5 et § 8, branche `feature/pdv-alertes`, partie de
  `feature/pdv-securite-s14`), validées par Benginio (option A, 7 jours, 12 heures) : `GET /pos/outlets/{outlet}/alerts`
  (Admin de ce PDV seulement), calculé à partir du journal et des sessions, sans migration : saisie des codes de retrait
  bloquée (en cours ou récente), écarts de caisse à l'ouverture ou à la fermeture, sessions ouvertes depuis plus de
  12 heures. Réglages `pos.alerts.days` et `pos.alerts.stale_session_hours`. Onglet « Alertes » avec compteur,
  rafraîchi chaque minute (`?poll=1`). Pas d'accusé de lecture : à voir avec les notifications (V2-E04).
- **09/12** — V2-H19, 1re partie a (branche `feature/pdv-statistiques`, partie de `feature/pdv-alertes`), validée par
  Benginio (option A) : `PosStatistics`, `GET /admin/pos/statistics` (`pos.view` ; ligne ajoutée à la matrice des
  permissions) et `GET /pos/outlets/{outlet}/statistics` (Admin de ce PDV). Opérations réussies au guichet par
  catégorie distincte (dépôt, retrait, mise, gain payé, annulation ; 0 tant que l'opération n'existe pas), une devise
  par total, refus (`pos.operation_refused`) et écarts de caisse à part, parc (PDV, caisses, caissiers), une ligne par
  PDV ou par caisse. Périodes du tableau de bord (`ReportingPeriod`, réutilisé sans modification) : « cette semaine » de
  la spec devient « 7 derniers jours » (décision de Benginio). Onglet « Statistiques » de l'Admin PDV. Correction :
  les filtres « du … au … » (`DayRange`) découpaient les journées en UTC ; ce sont maintenant des journées d'Haïti,
  comme les statistiques. Page du Super Admin : 1re partie b.
- **09/12** — V2-H19, 1re partie b (même branche), validée par Benginio (option A, aujourd'hui par défaut) : page
  « Statistiques » du Super Admin (`/admin/pos/statistics`, sous-menu Points de vente) : parc (PDV par état, caisses,
  caissiers), refus et écarts, catégories, une ligne par PDV avec un lien vers sa fiche ; module éteint dit clairement.
  Styles des statistiques déplacés dans `features/pos/components/stats.css`, partagés avec l'onglet de l'Admin PDV.
- **09/12** — Levée du blocage de la saisie des codes par l'Admin PDV (branche `feature/pdv-deblocage-codes`, partie de
  `feature/pdv-statistiques`), décidée par Benginio après l'essai réel du blocage (option A : code MFA, motif, 3 par
  caisse et par jour, jamais sur ses propres saisies ; à valider par Rubly). `POST /pos/outlets/{outlet}/registers/
  {register}/withdrawal-codes/unlock`, audit `pos.withdrawal_codes_unlocked`, bouton « Débloquer maintenant » dans les
  alertes. Ajout additif dans `MfaService` : `confirmCode()` (code TOTP courant, mêmes anti-rejeu et compte des
  échecs que la régénération des codes de secours ; à signaler à Rubly). Correction : les codes faux d'une série
  étaient comptés par l'heure ; le 5e code et son blocage tombant dans la même seconde, ce code comptait encore pour la
  série suivante. Comptés maintenant par l'ordre du journal.
- **10/12** — V2-H12, validation des retraits par l'Admin PDV, 1re partie a (serveur ; branche
  `feature/pdv-validation-retraits`, partie de `feature/pdv-deblocage-codes`), validée par Benginio (option A, motif
  obligatoire) : table `pos_withdrawal_approvals` (une décision, jamais supprimée, une demande en attente par code,
  montant figé ; déclencheurs PostgreSQL), `PosWithdrawalApprovals` (demande après nouvelle lecture du code, validation
  avec code MFA + motif, refus avec motif, jamais sa propre demande, `isApproved()` pour le futur paiement), adresses
  `POST …/registers/{register}/withdrawal-approvals` (caissier) et `…/withdrawal-approvals/{approval}/approve|refuse`
  (Admin de ce PDV), état de la demande dans la lecture du code, section « Retraits à valider » des alertes. Demandes
  rattachées au PDV : un nouvel Admin reçoit les demandes en attente. Écrans : 1re partie b. Pint passé sur le lot.
- **10/12** — V2-H12, validation des retraits par l'Admin PDV, 1re partie b (écrans, même branche), validée par Benginio
  (option A) : écran Retrait du caissier (« Demander la validation », état suivi toutes les 15 s tant qu'il attend,
  `?poll=1`, « Validé par … » ou « Refusé : motif » avec « Redemander »), section « Retraits à valider » des alertes de
  l'Admin PDV (fiche, « Valider » avec code MFA + motif, « Refuser » avec motif ; sa propre demande ne se décide pas),
  libellés du journal. Écart signalé et accepté : une adresse serveur en lecture seule,
  `GET …/registers/{register}/withdrawal-approvals/{approval}` (permission « Retrait » sur cette caisse, rien n'est
  écrit sauf un refus), pour que la relecture automatique ne passe ni par la lecture du code (journal, anti-essais) ni
  par une nouvelle demande. « Payer le retrait » reste désactivé jusqu'au circuit de paiement (V2-H12, 1re partie).
- **10/12** — Alertes de tous les PDV pour le Super Admin (branche `feature/pdv-alertes-super-admin`, partie de
  `feature/pdv-validation-retraits`), validées par Benginio (option A, lecture seule) : calcul des alertes sorti dans le
  service `PosAlerts` (une seule règle pour l'Admin PDV et le Super Admin), `GET /admin/pos/alerts` (`pos.view`, ligne
  ajoutée à la matrice des permissions) : les PDV qui ont au moins une alerte, les plus chargés d'abord, **sans
  l'identité des clients** (nom, date de naissance, pièce : réservés à l'Admin du PDV qui compare la pièce) et sans
  action proposée. Page « Alertes » du Super Admin avec compteur dans le sous-menu, rafraîchie chaque minute
  (`?poll=1`). Styles du compteur et des listes d'alertes déplacés dans `features/pos/components/alerts.css`.
  Agir à la place de l'Admin PDV (valider un retrait, lever un blocage) : règle à décider avec Rubly.
- **10/12** — Export CSV des statistiques (branche `feature/pdv-export-statistiques`, partie de
  `feature/pdv-alertes-super-admin`), validé par Benginio (option A : sans motif, tracé) : `PosStatisticsExport`,
  `POST /admin/pos/statistics/export` (`pos.view`, ajouté à la ligne « statistiques » de la matrice) et
  `POST /pos/outlets/{outlet}/statistics/export` (Admin de ce PDV) ; mêmes chiffres et même période que l'écran, une
  ligne par caisse ou par PDV et par devise, puis le total ; pour Excel en français (BOM, « ; », virgule décimale).
  Injection de formule : apostrophe devant un texte qui commence par =, +, -, @ ; jamais devant un nombre. Audit
  `pos.statistics_exported` (journal général et journal du PDV). Bouton « Exporter (CSV) » sur les deux pages.
- **10/12** — Export des statistiques : **classeur Excel (.xlsx) au lieu du CSV**, après l'essai réel (Excel réglé en
  anglais, en-US : séparateur « , » et point décimal ; le CSV « ; » et virgule décimale tombait dans une seule colonne).
  Un CSV dépend des réglages régionaux de Windows ; un .xlsx s'ouvre partout. Écrit avec l'extension zip de PHP (présente
  en dev et dans l'image de Production), sans bibliothèque : montants en vrais nombres à 2 décimales, textes en chaînes
  (aucune formule, donc aucune injection possible). Bouton « Exporter (Excel) ». Même constat pour l'export CSV du journal
  d'audit (code commun) : à signaler à Rubly.
- **11/12** — PR #395 à #415 fusionnées dans `develop` (V2-H03 à V2-H22 1re partie, impression, retrait par code sans
  paiement, passe de sécurité § 14), fusionnées par Benginio.
- **12-13/12** — PR #418 (alertes et statistiques), #421 (levée du blocage des codes, avec la règle « jamais sur un
  blocage auquel l'Admin a contribué » étendue à toute la série de codes faux), #422 (validation des retraits ; corrigé
  en relecture : un Admin qui a lu le code ne décide pas, et une autre caisse du PDV suit la demande si son caissier a
  lu le code), #423 (alertes de tous les PDV), #424 (export Excel ; fichier temporaire supprimé en cas d'échec, limite
  de débit, caractères interdits en XML retirés), #425 (filtres décalés d'une heure au changement d'heure), #426
  (demande devenue sans objet signalée au caissier, refus de l'Admin tracés `pos.admin_action_refused`, champ MFA).
  Toutes fusionnées dans `develop` après une CI verte, par Benginio, Rubly étant indisponible.
- **15/12** — V2-H12, 1re partie (branche `feature/pdv-h12-1-retrait-guichet`), décidée par Benginio : le joueur
  demande un retrait en espèces dans un PDV ouvert ; montant réservé par le circuit des retraits de Payments, extrait en
  `PayoutService::reserve()` sans changer MonCash et NatCash (leurs tests passent tels quels) : KYC, un seul retrait en
  cours, plafond sur 24 h partagé. Code de 10 chiffres renvoyé une fois, dans la même transaction. Indépendant de Plop
  Plop (seul `PAYMENTS_WITHDRAWALS_ENABLED` compte). Sans clé d'idempotence (le code resterait en clair en base) : le
  double envoi est arrêté par « un seul retrait en cours ». Code expiré sans paiement : `pos:expire-withdrawal-codes`
  rend le montant. Ajouts dans `PayoutService` (fichier de Rubly) : `reserve()`, `markPaidAtCounter()` (pour la
  2e partie b), `release()`, libellé « Retrait en point de vente ». Écran du joueur : V2-H13 (Vaillant).

