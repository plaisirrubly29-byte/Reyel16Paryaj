# Plan de mise en Production de `develop` (module Points de vente)

| | |
|---|---|
| **Objet** | Faire passer `develop` (module PDV et fonctions V2 fusionnées depuis le 05/12) dans `main`, puis en Production |
| **Rédigé le** | 13/12/2026, par Benginio (chef de projet) |
| **État** | Plan, rien n'est fait. Chaque étape qui touche la Production demande l'accord de Benginio au moment de la lancer |
| **Références** | [deploiement-production.md](deploiement-production.md), [runbook-incident.md](runbook-incident.md), [sauvegarde-restauration.md](sauvegarde-restauration.md), [pdv-progress.md](../pdv-progress.md) |

**Principe :** on déploie d'abord le code avec le module **éteint** (`PDV_ENABLED=false`), on vérifie que rien n'a changé
pour les joueurs, puis on allume le module **un autre jour**, pour un seul PDV pilote. Deux étapes séparées, chacune avec
son propre retour arrière.

---

## 1. Ce qui part en Production

État relevé le 13/12 : `develop` a **117 commits** absents de `main`, et `main` en a **48** absents de `develop`
(corrections de sécurité et carte Plop Plop fusionnées directement dans `main`).

### 1.1. Fonctions

| PR | Fonction | Visible au déploiement |
|---|---|---|
| #384, #386 à #427 | Module Points de vente (H01 à H12 2e partie, H16 1re partie, H19 à H22) | **Non** : module éteint (404 sur `/pos/*` et `/admin/pos/*`) |
| #378 | Réclamations, côté administration (V2-G04) | Oui, pour les admins |
| #379 | Tableau de bord, écran V2 (V2-F05) | Oui, pour les admins |
| #380 | Messagerie et notifications du joueur (V2-E04) | **Oui, pour les joueurs** (voir § 2.5) |
| #385 | Copie de vérification d'un ticket | Oui, pour les admins |
| #381, #398, #400, #404, #419 | Corrections de sécurité déjà en Production par `main` | Aucun changement |
| #382, #383 | Documentation (runbook, contrat des agents) | — |

### 1.2. Migrations : 12, toutes des ajouts

| Migration | Effet |
|---|---|
| `2026_11_27_000200_create_player_notifications_tables` | Nouvelles tables (notifications) |
| `2026_12_04_000100_create_pos_tables` | Nouvelles tables (PDV, caisses, Admin PDV, caissiers) |
| `2026_12_04_000200_create_pos_setting_versions_table` | Nouvelle table, en ajout seul |
| `2026_12_04_000300_add_account_type_to_users_table` | **Seule modification d'une table existante** : colonne `users.account_type` (défaut `player`), index et contrainte CHECK |
| `2026_12_04_000400_create_pos_audit_entries_table` | Nouvelle table, en ajout seul |
| `2026_12_04_000500_create_pos_assignment_permissions_table` | Nouvelle table |
| `2026_12_04_000500_create_ticket_verification_copies_table` | Nouvelle table, en ajout seul |
| `2026_12_04_000600_create_pos_register_blocks_table` | Nouvelle table, protégée (levée unique) |
| `2026_12_04_000700_create_pos_cash_sessions_tables` | Nouvelles tables (sessions protégées, mouvements en ajout seul) |
| `2026_12_04_000800_create_pos_counter_operations_table` | Nouvelle table, en ajout seul |
| `2026_12_08_000100_create_pos_withdrawal_codes_table` | Nouvelle table |
| `2026_12_10_000100_create_pos_withdrawal_approvals_table` | Nouvelle table, protégée |

`users.account_type` : sur PostgreSQL 16, l'ajout d'une colonne avec un défaut constant ne réécrit pas la table ; l'index
et le contrôle de la contrainte lisent la table une fois (rapide au volume actuel). Aucune suppression, aucun
renommage : **l'ancien code fonctionne avec la base migrée**, ce qui rend le retour arrière par les images possible
(`deploiement-production.md` § 5).

---

## 2. Constats de préparation (vérifiés le 13/12)

| # | Constat | Conséquence |
|---|---|---|
| 2.1 | `main` et `develop` ont divergé ; la fusion produit **4 conflits** : `MfaService.php`, `config/permissions.php`, `PermissionMatrixTest.php`, `frontend/src/index.css`. Versions des dépendances identiques des deux côtés (Laravel 13.46.0, Carbon 3.15.2) | Une PR de synchronisation `main` → `develop` d'abord (étape A1), pour que la PR de mise en Production n'ait aucun conflit |
| 2.2 | La base de Production est le **conteneur PostgreSQL du même serveur** (`docker-compose.local-db.yml`), sans restauration à un instant donné (PITR) ; les sauvegardes du script vont dans `backups/` **sur ce même serveur** | Copie de la sauvegarde **hors du serveur** avant le déploiement (étape B2) |
| 2.3 | Serveur : 1 vCPU, 3,8 Gio de mémoire, **aucun swap** | Ajouter un swap de 2 Gio avant (étape A6) : la migration et le démarrage ne doivent pas faire tuer la base faute de mémoire |
| 2.4 | `scripts/db/restrict-app-role.sql` retire `UPDATE` et `DELETE` au compte de l'application sur les tables dont le déclencheur s'appelle `*_append_only`. Les tables PDV modifiables (blocages, sessions, validations) utilisent des fonctions `*_guard` : non concernées. Aucun code ne modifie ni ne verrouille (`FOR UPDATE`) les 5 nouvelles tables en ajout seul | Rien à corriger. Renforcement proposé plus tard : ajouter ces 5 tables à la liste `expected` du script |
| 2.5 | `NOTIFICATIONS_EMAIL` vaut **`true` par défaut** (`config/notifications.php`) et `MAIL_MAILER=smtp` en Production : les joueurs recevront des e-mails dès le déploiement | Décider avant (étape A4) : laisser, ou `NOTIFICATIONS_EMAIL=false` le temps de vérifier les modèles d'e-mail |
| 2.6 | `POS_CODE_KEY` absente du `.env` de Production ; sans elle, aucun code de retrait ne peut être créé | À ajouter avant d'allumer le module (phase C), pas nécessaire module éteint |
| 2.7 | L'image de Production ne migre pas au démarrage (`docker/production/entrypoint.sh` : caches seulement) | Changer une variable du `.env` puis recréer les conteneurs ne lance aucune migration |
| 2.8 | Incident du 11/12 : un redéploiement peut laisser un verrou orphelin du planificateur (matchs qui disparaissent) | Vérifier `schedule:list` après le déploiement (étape B7) |
| 2.9 | Pas de Staging ni de relecteur externe | Répétition générale en local (étape A2) et liste de contrôle stricte |

---

## 3. Phase A : préparation (aucun effet sur la Production)

| Étape | Action | Preuve attendue |
|---|---|---|
| A1 | **PR de synchronisation `main` → `develop`** : fusion de `origin/main` dans une branche partie de `develop` ; conflits résolus en gardant les deux côtés (permissions `complaints.*` et `pos.*`, `confirmCode` et `reset()` de `MfaService`, styles des deux côtés) | Suites backend (SQLite complète, jeux PostgreSQL), frontend, lint, build ; CI 4/4 ; fusionnée dans `develop` |
| A2 | **Répétition générale en local** : base locale ramenée au niveau de `main` (copie de la base de dev, ou base neuve migrée sur `main`), puis migrations de `develop` avec le compte propriétaire, puis `restrict-app-role.sql` avec un compte d'application séparé | 12 migrations « Ran », script des droits sans erreur, application démarrée avec le compte restreint, parcours joueur et admin OK |
| A3 | **PR de mise en Production `develop` → `main`**, ouverte mais **non fusionnée** avant le jour J | Aucun conflit, CI 4/4 |
| A4 | **Décisions sur le `.env`** : `NOTIFICATIONS_EMAIL` (§ 2.5), `PDV_ENABLED=false` écrit explicitement | Valeurs notées dans ce document (§ 7) |
| A5 | **Procédure de copie hors serveur** : depuis le PC de Benginio, `scp` du fichier de sauvegarde, puis contrôle de sa taille et de son contenu (`pg_restore --list`) | Une copie d'essai réussie |
| A6 | **Swap de 2 Gio sur le serveur** (commandes exactes présentées avant, avec accord) | `free -h` montre le swap |
| A7 | **Créneau** : heure creuse, sans match important en cours ni règlement attendu ; Benginio disponible 2 h après | Date et heure fixées |

---

## 4. Phase B : jour J, déploiement avec le module éteint

| Étape | Action | En cas d'échec |
|---|---|---|
| B1 | État avant : `docker ps`, `schedule:list`, version en service, nombre de joueurs et solde total du ledger notés | — |
| B2 | **Sauvegarde manuelle** (`scripts/db/backup.sh`) puis **copie hors du serveur** (A5) et vérification | On s'arrête |
| B3 | `.env` de Production : `PDV_ENABLED=false` (et `NOTIFICATIONS_EMAIL` selon A4) ; copie de l'ancien `.env` gardée sur le serveur (`chmod 600`) | On remet l'ancien `.env` |
| B4 | **Fusion de la PR A3 dans `main`**, avec le commentaire de trace habituel, CI verte | — |
| B5 | **Deploy Production** (Actions, depuis `main`, approbation) : le script sauvegarde, migre avec le compte propriétaire, recharge les rôles (`PermissionSeeder`), règle les droits du compte de l'application, démarre et contrôle la santé | Échec avant le démarrage : l'ancienne version reste en service. Échec au démarrage : retour automatique à l'ancienne image (base migrée compatible) |
| B6 | Contrôles automatiques et manuels : `/api/v1/health`, accueil, connexion joueur, liste des matchs, consultation d'un ticket, solde ; connexion admin avec MFA, tableau de bord, réclamations ; `migrate:status` (12 nouvelles migrations « Ran ») ; tous les comptes en `account_type = player` ; `/pos/outlets` répond 404 | § 5 |
| B7 | Planificateur : `schedule:list` sans « Has Mutex » ; sinon `schedule:clear-cache` (incident du 11/12) ; matchs présents | `schedule:clear-cache`, puis `sports-data:sportmonks` |
| B8 | Rapprochement du ledger sans écart (écran admin) ; journaux du backend sans erreur pendant 30 min | § 5 |
| B9 | Mise à jour de [pdv-progress.md](../pdv-progress.md) (Production) et de la mémoire de projet | — |

---

## 5. Retour arrière

| Situation | Action | Données |
|---|---|---|
| Le nouveau code pose problème | `production-deploy.sh rollback` (images seulement) : l'ancien code tourne sur la base migrée, compatible (§ 1.2) | Aucune perte |
| Un problème vient des notifications | `NOTIFICATIONS_EMAIL=false`, puis recréer `backend`, `queue`, `scheduler` | Aucune perte |
| La base est abîmée (cas extrême) | Restauration de la sauvegarde B2 selon [sauvegarde-restauration.md](sauvegarde-restauration.md), **site fermé pendant l'opération** | **Perte des opérations faites depuis B2** (paris, dépôts, retraits) : à éviter, décision de Benginio seulement |

On ne lance jamais `migrate:rollback` en Production : les tables vides du PDV ne gênent pas l'ancien code.

---

## 6. Phase C : allumer le module pour un PDV pilote (un autre jour)

| Étape | Action |
|---|---|
| C1 | `POS_CODE_KEY` : 64 caractères aléatoires (`openssl rand -hex 32`), écrite dans le `.env` de Production (`chmod 600`) et dans le gestionnaire de mots de passe du propriétaire ; **jamais dans Git ni dans une conversation** |
| C2 | Sauvegarde (B2), puis `PDV_ENABLED=true` et recréation de `backend`, `queue`, `scheduler` (aucune migration, § 2.7) |
| C3 | Super Admin : paramètres PDV **prudents** (validation de **tout** retrait par l'Admin PDV, tolérance d'écart 0, délai d'inactivité 15 min) |
| C4 | Création d'un seul PDV pilote, **le Siège** (D-22 PV-15) : aucun plafond de retrait propre, fonds de caisse prévu pour les gros paiements ; Admin PDV, un ou deux caissiers (premier mot de passe par lien e-mail, MFA activé), une caisse, profil d'impression ; test d'impression sur le vrai appareil |
| C5 | Première journée accompagnée : ouverture de session, quelques dépôts réels de petits montants, fermeture ; contrôle des écarts et des alertes |
| C6 | Chaque jour pendant 2 semaines : rapprochement de la caisse (fonds + dépôts = espèces comptées), alertes, journal d'audit |
| C7 | Arrêt d'urgence à tout moment : blocage de la caisse ou de l'opération, suspension du PDV, ou `PDV_ENABLED=false` |

Ce qui fonctionnera : dépôts au guichet, lecture des codes de retrait, validation au-delà du seuil, statistiques,
alertes. Ce qui ne fonctionnera pas encore : **paiement d'un retrait** (« Payer », H12 1re partie), paris au guichet
(H14 à H18).

---

## 7. Décisions à noter avant le jour J

| Point | Décision | Date |
|---|---|---|
| `NOTIFICATIONS_EMAIL` au déploiement | | |
| Date et heure du déploiement (A7) | | |
| Date d'allumage du PDV pilote et PDV choisi | PDV choisi : **le Siège** (D-22 PV-15) ; date à fixer | 16/12 |

---

## 8. Risques

| Risque | Niveau | Réponse |
|---|---|---|
| Conflits mal résolus entre `main` et `develop` (permissions, MFA) | Moyen | A1 séparée, matrice des permissions testée, suite complète, répétition A2 |
| Migration bloquée ou lente sur `users` | Faible | Défaut constant (pas de réécriture), volume faible, créneau creux |
| Droits du compte de l'application trop restreints sur une nouvelle table | Faible | Vérifié (§ 2.4) ; répétition A2 avec un compte restreint |
| Mémoire insuffisante pendant le déploiement | Moyen sans swap | A6 |
| Perte de la base (serveur perdu) | Élevé tant que les sauvegardes restent sur le serveur | Copie hors serveur à chaque déploiement (B2), puis sauvegarde automatique hors serveur à mettre en place |
| E-mails inattendus aux joueurs | Faible | A4 |
| Planificateur bloqué après le redéploiement | Moyen | B7 |
| Déploiement seul, sans relecteur | Moyen | Répétition A2, liste de contrôle, retour arrière préparé |
