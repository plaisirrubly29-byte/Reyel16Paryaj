# Reprise du projet REYEL 16 PARYAJ — guide de passation

| | |
|---|---|
| **Date** | 13/12/2026 |
| **De** | Rubly PLAISIR (`plaisirrubly29-byte`), qui quitte le projet |
| **À** | Benginio (`benginio`), chef de projet, et la nouvelle équipe (organisation GitHub `azedgroup0`) |
| **Suivi des tâches** | Issue #396 « Liste des tâches restantes » |

Ce document est le point d'entrée pour continuer le projet sans Rubly : ce qu'est le projet, où il en est, comment le
faire tourner, le déployer, et tout ce qu'il reste à faire. Il renvoie aux documents détaillés plutôt que de les répéter.

---

## 1. Le projet en bref

Plateforme de paris sportifs pour Haïti, en gourdes (HTG) : site joueur responsive, espace d'administration, et depuis
décembre 2026 un module **Points de vente** (guichets physiques : caissiers, Admin PDV, dépôts et retraits en espèces).

| Élément | Technologie | Où |
|---|---|---|
| API | Laravel 13 / PHP 8.3, Sanctum, monolithe modulaire | `backend/`, un module par dossier dans `backend/app/Modules/` (chacun a son `README.md`) |
| Site joueur, `/admin` et écrans PDV | React 19, TypeScript, Vite, TanStack Query | `frontend/` |
| Base | PostgreSQL 16 | |
| Cache, files d'attente | Redis 7, `queue` et `scheduler` Laravel | |
| Serveur web | Caddy (HTTPS Let's Encrypt) dans l'image `web` | `docker/production/` |
| Contrat de l'API | OpenAPI 3.1 | `docs/api/openapi.yaml` |

Modules : `IdentityAccess` (comptes, rôles, MFA), `SportsData` (The Odds API, SportMonks), `Catalogue`, `Betting`
(coupons, tickets), `Wallet` (ledger en ajout seul), `Settlement` (règlement des tickets), `Payments` (Plop Plop :
dépôts et retraits MonCash/NatCash), `Admin`, `Audit`, `Compliance` (jeu responsable, KYC), `Complaints`
(réclamations), `Lottery` (borlette, éteinte), `Monitoring`, et, sur `develop`, `Notifications` et le module Points de vente (`PointOfSale`).

**Lire d'abord :** [`architecture.md`](architecture.md) (règles non négociables : montants en entiers, ledger en ajout
seul, idempotence, décisions côté serveur), puis [`CONTRIBUTING.md`](../CONTRIBUTING.md) et le `README.md` du module
concerné.

## 2. Où en est le projet (13/12/2026)

### 2.1 Branches

| Branche | Contenu | Déployée sur |
|---|---|---|
| `main` | Version en Production | Production, à la demande (workflow manuel + approbation) |
| `develop` | `main` + module Points de vente + fonctions V2 non encore en Production (environ 120 commits d'avance, et environ 210 commits de `main` à y reporter) | Staging (automatique), **inactif** tant que `STAGING_ENABLED` n'est pas à `true` |

Plan pour faire passer `develop` en Production, module PDV éteint puis pilote : `docs/ops/mise-en-production-pdv.md`
(sur `develop`, rédigé par Benginio le 13/12).

### 2.2 En Production

- Site en argent réel : dépôts et retraits par **Plop Plop** (MonCash / NatCash), données sportives par The Odds API.
- Dernier déploiement : `main` au commit `0fdd626` (13/12, par Benginio), réussi.
- Carte « Portefeuille Plop Plop » sur la vue d'ensemble du Super Admin : compte prépayé, retraits en attente, total
  des retraits. Le **compte prépayé** Plop Plop sert aux retraits (confirmé par Plop Plop le 06/12) ; une alerte
  critique apparaît s'il ne couvre plus les retraits en attente.
- Module Points de vente : **pas encore en Production**.

### 2.3 PR ouvertes à la passation

| PR | Objet | Action |
|---|---|---|
| #429 | Ce guide, `CODEOWNERS` sans Rubly, double authentification des admins non exigée (`IDENTITY_ADMIN_MFA_REQUIRED=false`) | Relire et fusionner dans `main`, puis reporter dans `develop` (conflit attendu dans `EnsureMfaVerified` et `UserResource`, que le module PDV modifie aussi) |
| #416 | Note de conception V2-H14 (vente de paris au nom d'un PDV) | À valider par Benginio (voir § 6) |

## 3. Accès : ce que la nouvelle équipe doit avoir

### 3.1 GitHub — le transfert du dépôt

Le dépôt appartient au **compte personnel** de Rubly. Sur un compte personnel, seul le propriétaire peut ajouter des
membres, régler les environnements, les secrets et les variables. **Le transfert vers l'organisation `azedgroup0` est la
seule action qui reste à Rubly.**

1. Benginio, propriétaire de `azedgroup0`, invite Rubly dans l'organisation le temps du transfert.
2. Rubly : dépôt → **Settings → General → Danger Zone → Transfer ownership** → `azedgroup0`.
3. Benginio retire Rubly de l'organisation : Rubly n'a plus aucun accès.

Le code, l'historique, les issues, les PR, les secrets et variables d'Actions et les environnements suivent le dépôt.
L'ancienne adresse redirige vers la nouvelle. **Le site reste en ligne** : le serveur ne dépend pas de GitHub pour
fonctionner.

### 3.2 Juste après le transfert (Benginio)

- [ ] **`REGISTRY_IMAGE`** : les nouvelles images sont publiées sous `ghcr.io/azedgroup0/reyel16paryaj`. Mettre à jour
      cette ligne dans le `.env` du serveur de Production (et du Staging) **avant** le prochain déploiement, sinon il
      ne trouve pas la nouvelle version (le site reste en ligne avec l'ancienne).
- [ ] **Anciennes images** (retour arrière) : elles restent sous `ghcr.io/plaisirrubly29-byte/...`. Les versions déjà
      installées sur le serveur restent utilisables par `./production-deploy.sh rollback`.
- [ ] Environnement `production` : **Required reviewers** = Benginio et un second relecteur de l'équipe ; branches de
      déploiement limitées à `main`.
- [ ] Membres de l'équipe : organisation → People / Teams ; les ajouter dans `.github/CODEOWNERS`.
- [ ] Protection des branches `main` et `develop` : vérifier qu'aucune règle ne cite encore Rubly.
- [ ] Application Claude GitHub sur l'organisation, si l'équipe s'en sert :
      <https://github.com/apps/claude/installations/select_target>.

### 3.3 Hors GitHub

| Accès | À faire |
|---|---|
| Serveur de Production (Hostinger, D-10) | Clé SSH de Benginio ajoutée à l'utilisateur `deploy` ; clés personnelles de Rubly retirées ; compte Hostinger au nom d'Azed Group |
| Plop Plop (espace marchand) | Accès de Benginio ; **régénérer le *client secret*** (il a été exposé) et mettre à jour `PAYMENTS_PLOPPLOP_CLIENT_SECRET` dans le `.env` du serveur, puis redémarrer `backend`, `queue` et `scheduler` |
| The Odds API, SportMonks, Twilio, Sentry, UptimeRobot, Cloudflare, Turnstile, bot Telegram, e-mail, DNS du domaine | Propriétaire ou administrateur changé pour Benginio / Azed Group ; clés renouvelées si elles étaient au nom de Rubly |
| Site (rôle Super Admin) | Benginio garde son compte Super Admin ; retirer le rôle de Rubly depuis **Admin → Utilisateurs** |

## 4. Travailler sur le code

- Démarrage local : `docker compose up -d --build` (détails et dépannage dans le [`README`](../README.md)).
- Tests backend : `php artisan test` (environ 920 tests sur `main`, plus de 1 200 sur `develop`) ; formatage : `vendor/bin/pint` ; `composer audit` fait partie
  de la CI : une faille publiée sur une dépendance rend la CI rouge sans changement de code (cas fréquent : Laravel,
  Carbon, Pint) → mettre à jour la dépendance dans `composer.lock`, sur `main` **et** `develop`.
- Tests frontend : `npm run lint`, `npx vitest run`, `npm run build` ; bout en bout : `e2e/` (Playwright).
- Contrat de l'API : `docs/api/openapi.yaml`, vérifié par Redocly en CI (champ nullable : `type: [integer, "null"]`).
- Permissions : catalogue et rôles dans `backend/config/permissions.php`, synchronisés par `PermissionSeeder` à chaque
  déploiement ; toute route admin doit avoir sa ligne dans `PermissionMatrixTest` et `docs/permissions-matrix.md`.
- Règle de PR : modèle `.github/PULL_REQUEST_TEMPLATE.md` ; tout ce qui touche à l'argent est relu par une seconde
  personne.

## 5. Déployer

| Environnement | Comment | Document |
|---|---|---|
| Staging | Automatique à chaque push sur `develop`, une fois `STAGING_ENABLED=true` et les secrets `STAGING_SSH_*` renseignés (admin du dépôt) | [`ops/deploiement-staging.md`](ops/deploiement-staging.md) |
| Production | Actions → **Deploy Production** → Run workflow sur `main` → approbation dans l'environnement `production` | [`ops/deploiement-production.md`](ops/deploiement-production.md) |
| Retour arrière | Run workflow avec `image_tag` d'une version réussie, ou `./production-deploy.sh rollback` sur le serveur | idem, § 4 |
| Incident | | [`ops/runbook-incident.md`](ops/runbook-incident.md), [`ops/monitoring-alertes.md`](ops/monitoring-alertes.md) |
| Sauvegardes | | [`ops/sauvegarde-restauration.md`](ops/sauvegarde-restauration.md) |

Le `.env` de Production n'est que sur le serveur, dans le dossier de Production (voir la variable
`PRODUCTION_DEPLOY_DIR` de l'environnement GitHub `production`), lisible par son seul propriétaire (`chmod 600`) ; modèle :
`docker/production/production.env.example`. Interrupteurs utiles : `PAYMENTS_WITHDRAWALS_ENABLED` (retraits),
`PAYMENTS_PLOPPLOP_ENABLED`, `PDV_ENABLED` (module Points de vente, seulement sur `develop` pour l'instant),
`LOTTERY_ENABLED`, `IDENTITY_ADMIN_MFA_REQUIRED`.
Après une modification du `.env` (`IMAGE_TAG` n'y figure pas : c'est le script de déploiement qui le fournit) :
`IMAGE_TAG=$(cat .deploy/current) docker compose up -d backend queue scheduler`.

## 6. Ce qu'il reste à faire

La liste tenue à jour est l'issue **#396**. Les « décisions de Rubly » ou « accord de Rubly » qui figurent dans les
anciens documents (`docs/pdv-progress.md`, notes de conception) reviennent désormais à **Benginio**.

### 6.1 Priorité immédiate

1. Transfert du dépôt et accès (§ 3).
2. Régénérer le *client secret* Plop Plop.
3. Fusionner #429, puis synchroniser `main` → `develop` (corrections de sécurité et carte Plop Plop absentes de
   `develop`).
4. Activer le Staging (`STAGING_ENABLED`, secrets `STAGING_SSH_*`) : le plan de mise en Production du module PDV en
   dépend.

### 6.2 Module Points de vente (`docs/pdv-progress.md` sur `develop`)

Fait : H01 à H11, H12 2e partie a, H16 1re partie, H19 à H22 sans les paris.

| Reste | Dépend de |
|---|---|
| H12 1re partie (circuit de retrait) puis 2e partie b « Payer le retrait » ; H13 écran joueur | Décision de Benginio sur le circuit de retrait |
| **H14** vente de paris au nom d'un PDV | Validation de la note #416 ; touche l'argent réel : essai en Staging et relecture par une seconde personne |
| H15 pari au guichet (a : avec compte, b : au porteur), H16 tickets de pari, H17 paiement des gains, H18 annulation | H14 |
| H19 à H22 : parties « paris » | H15 à H18 |
| H23 revue de sécurité finale, tests de bout en bout, documentation | Tout le reste |
| Mise en Production (module éteint, puis PDV pilote) | `docs/ops/mise-en-production-pdv.md` ; `POS_CODE_KEY` à renseigner avant d'allumer |

Décisions ouvertes listées dans `docs/pdv-progress.md` § « À décider avec Rubly » (désormais : à décider par Benginio) : validation de `MfaService::confirmCode()`,
Super Admin à la place de l'Admin PDV, stratégie d'export (XLSX / CSV), `ext-zip` dans `composer.json`, G8, temps réel
des alertes.

### 6.3 Reste de la feuille de route V2

Issues ouvertes, par priorité (détail dans [`TASKS-V2.md`](TASKS-V2.md)) :

- **P1** : #350 limites d'envoi PHP (KYC), #189 / #190 / #191 Production, sauvegardes hors site, supervision ; #146
  rapprochement prestataire ↔ ledger ; #145 écran admin des retraits ; #163 revue de sécurité V2 ; #150 / #151
  vérification du téléphone ; #232 / #233 réclamations ; #226 à #229 agents et commissions ; #197 / #198 bêta puis
  ouverture ; #137 accord The Odds API ; #1 cadre juridique.
- **P2** : #230, #158, #152 / #153, #179 / #180 / #141, #182 / #183, #194 / #195, #193, #196.
- **P3** : #175 / #176 cash-out, #187 fidélité, #208 / #209 jeux virtuels, #236 / #237 casino.

Décisions en attente ([`decisions.md`](decisions.md)) : D-11 jeux virtuels, D-12 borlette (avis juridique), D-19
fidélité ; D-01, D-08, D-09 reportées.

## 7. Points d'attention

- **Argent réel** : tout changement dans `Wallet`, `Settlement`, `Payments`, `Betting` passe par une PR relue, des
  tests, et de préférence un essai en Staging. Le ledger ne se corrige que par écritures compensatoires.
- **Plop Plop** : l'API n'accepte le jeton que dans l'en-tête `X-Authorization: Bearer …` (pas `Authorization`). Le
  versement des retraits vérifie le compte prépayé avant d'envoyer.
- **Double authentification** : non exigée des admins par défaut (décision du 07/12). **En Production, elle reste
  exigée** : `IDENTITY_ADMIN_MFA_REQUIRED=true` ajouté au `.env` du serveur le 13/12 par Benginio. Sans cette ligne, le
  premier déploiement de `main` la retirerait à tous les admins. Un admin qui a activé sa MFA la voit toujours demandée,
  même si elle n'est pas exigée. Les comptes des points de vente (`develop`) l'ont toujours, quel que soit ce réglage.
- **Tâches planifiées** : après une coupure pendant une synchro, `php artisan schedule:clear-cache` puis
  `schedule:list` (aucune tâche ne doit afficher « Has Mutex », incident du 11/12).
- **Secrets** : jamais dans Git, GitHub (hors secrets d'Actions) ni dans une conversation ; si c'est arrivé, les
  renouveler.
