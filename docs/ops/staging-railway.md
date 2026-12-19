# Staging sur Railway

| | |
|---|---|
| **Objet** | Staging de `develop` sur Railway (workspace Transversal), en attendant le VPS de [D-10](../decisions/D-10-hebergement.md) |
| **Images** | [`docker/production/Dockerfile`](../../docker/production/Dockerfile), les mêmes qu'en Production |
| **Modèle** | [`docker/staging/docker-compose.yml`](../../docker/staging/docker-compose.yml) : un conteneur = un service Railway |
| **Données** | Fictives uniquement (`WALLET_SIMULATED=true`, fournisseur de données sportives `fake`, e-mails en `log`) |

Le Staging sur VPS ([deploiement-staging.md](deploiement-staging.md)) reste la cible de D-10 : ce document ne le
remplace pas et ne touche ni à `deploy-staging.yml` ni à la Production.

## 1. Services

| Service | Image | Rôle | Exposé |
|---|---|---|---|
| `Postgres` | PostgreSQL 16 géré par Railway | Base | non |
| `Redis` | Redis géré par Railway | Cache, files, verrous | non |
| `backend` | `FINAL_STAGE=backend` | php-fpm sur le port 9000 ; migrations avant chaque déploiement | non |
| `queue` | `FINAL_STAGE=backend` | `php artisan queue:work --tries=3 --max-time=3600` | non |
| `scheduler` | `FINAL_STAGE=backend` | `php artisan schedule:work` | non |
| `web` | `FINAL_STAGE=web` (défaut) | Caddy : frontend React, API transmise à `backend.railway.internal:9000` | oui |

Railway construit le Dockerfile **sans `--target`** : la dernière étape, `FROM ${FINAL_STAGE}`, choisit l'image.
Railway passe les variables du service au build (`ARG`) : `FINAL_STAGE` et `VITE_VIRTUAL_GAMES` y sont lues.
Les workflows GitHub passent `--target` et ne sont pas concernés.

Réglages de chaque service construit depuis le dépôt (`Azedgroup0/Reyel16Paryaj`, branche `develop`) :

- Dockerfile : `docker/production/Dockerfile`, dossier racine du dépôt.
- `backend` : commande avant déploiement `php artisan migrate --force && php artisan db:seed --class=PermissionSeeder --force`.
  **Pas de volume KYC** : un volume Railway appartient à root et l'image tourne en `www-data`, qui ne pourrait pas y
  écrire. Les documents KYC (fictifs) sont donc perdus à chaque déploiement du Staging.
- `queue`, `scheduler` : commande de démarrage `reyel16-entrypoint php artisan …`. Le point d'entrée construit les
  caches de Laravel à partir des variables ; le répéter est sans effet si Railway le garde déjà.
- `web` : domaine Railway sur le port 8080 ; contrôle de santé `/api/v1/health`.

## 2. Variables

Variables partagées de l'environnement, référencées par `backend`, `queue` et `scheduler` : les mêmes que
[`staging.env.example`](../../docker/staging/staging.env.example), avec ces différences.

| Variable | Valeur sur Railway | Pourquoi |
|---|---|---|
| `FINAL_STAGE` | `backend` | Image php-fpm au lieu de Caddy |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | `${{Postgres.PGHOST}}`, `${{Postgres.PGPORT}}`, … | Références Railway, aucun mot de passe recopié |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD` | `${{Redis.REDISHOST}}`, `${{Redis.REDISPORT}}`, `${{Redis.REDISPASSWORD}}` | Idem |
| `TRUSTED_PROXIES` | `*` | Laravel est derrière le proxy de Railway : sans cela, tous les joueurs ont la même IP (limites anti-abus, journaux). **À ne pas recopier en Production sans revue.** |
| `PDV_ENABLED`, `POS_CODE_KEY` | `true`, 64 caractères (`openssl rand -hex 32`) | Module PDV testable sur le Staging |
| `APP_URL`, `FRONTEND_URL`, `CORS_ALLOWED_ORIGINS`, `SANCTUM_STATEFUL_DOMAINS` | Domaine Railway du service `web` | Frontend et API sur la même origine |

`web` : `PORT=8080`, `SITE_ADDRESS=:8080` (HTTP seulement, Railway fournit le HTTPS),
`PHP_FPM_ADDRESS=backend.railway.internal:9000`, `ACME_EMAIL` (exigée par le Caddyfile, inutilisée),
`VITE_VIRTUAL_GAMES=true` (jeux virtuels visibles sur le Staging, décision de Rubly PLAISIR du 2026-11-08).

`APP_KEY` et `POS_CODE_KEY` sont générées et écrites directement dans Railway : jamais dans Git ni dans une conversation.

## 3. Après le premier déploiement

1. `https://<domaine>/api/v1/health` répond `"status":"ok"`, la page d'accueil s'affiche.
2. Catalogue fictif : `php artisan sports-data:sync` dans le service `backend` (`railway ssh`).
3. Compte de démonstration : inscription, pari, borlette, impression du ticket.
