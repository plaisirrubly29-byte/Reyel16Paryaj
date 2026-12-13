# REYEL 16 PAYAJ

Plateforme de paris sportifs multi-sports : site web responsive, espace joueur et panneau d'administration,
alimentés par une API de données sportives (matchs, cotes, résultats).

> ⚠️ **V1 en développement — données et fonds fictifs uniquement.** Les paiements, retraits et paris réels
> restent désactivés jusqu'à validation juridique, contractuelle et fournisseur.

## Structure du dépôt

```
.
├── backend/                 API Laravel 13 (PHP 8.3) — monolithe modulaire
│   └── app/Modules/         10 modules métier (un README par module)
├── frontend/                React 19 + TypeScript (Vite) — site joueur + /admin
├── docs/
│   ├── architecture.md      résumé de l'architecture + règles non négociables
│   ├── architecture/        document de référence (.docx)
│   ├── TASKS.md             plan de tâches par phase et par rôle (généré)
│   ├── decisions.md         décisions à valider (Phase 0)
│   ├── permissions-matrix.md
│   └── api/openapi.yaml     contrat de l'API v1
├── scripts/github/          tasks.json + script de création des issues GitHub
├── .github/                 CI, modèles d'issues et de PR, CODEOWNERS
└── docker-compose.yml       PostgreSQL, Redis, backend, queue, frontend
```

## Démarrage rapide

### Option A — Docker (recommandé)

Prérequis : Docker Desktop (Windows : backend WSL 2), ports 5432, 6379, 8000 et 5173 libres.

```bash
docker compose up -d --build
```

Au démarrage, le service `backend` ([`backend/docker/dev-entrypoint.sh`](backend/docker/dev-entrypoint.sh))
crée `backend/.env` depuis `.env.example`, lance `composer install`, génère `APP_KEY` et applique les migrations
si nécessaire. Le premier lancement prend quelques minutes ; suivre avec `docker compose logs -f backend`.
La `queue` démarre une fois le backend prêt (`docker compose ps` → `healthy`).

- API : http://localhost:8000/api/v1/health
- Frontend : http://localhost:5173 — la page d'accueil doit afficher « API : ok (v1) »
- Admin : http://localhost:5173/admin

**Ports ouverts sur votre machine seulement.** PostgreSQL, Redis, l'API et Vite écoutent sur `127.0.0.1` : sur un
Wi-Fi partagé, personne d'autre ne peut atteindre la base de développement (mot de passe `secret`) ni Redis (sans mot
de passe). Pour ouvrir le site depuis un téléphone du même réseau, il faut à la fois :

1. ouvrir les ports : `DEV_BIND_IP=0.0.0.0 docker compose up -d` (PowerShell : `$env:DEV_BIND_IP='0.0.0.0'; docker compose up -d`) ;
2. faire appeler l'API par l'adresse du PC (ex. `192.168.1.36`) et non `localhost` : `VITE_API_URL` du service
   `frontend` et `FRONTEND_URL` dans `backend/.env` (CORS), puis `docker compose up -d`.

Revenir ensuite à `docker compose up -d` sans la variable, qui referme les ports.

Dépannage :

| Symptôme | Solution |
|---|---|
| Port déjà utilisé (WAMP/XAMPP : PostgreSQL, Redis…) | Arrêter le service local ou changer le port dans `docker-compose.yml` (`${DEV_BIND_IP:-127.0.0.1}:<port>:…`) |
| Site injoignable depuis un téléphone ou un autre PC | Normal : ports fermés au réseau par défaut (voir « Ports ouverts sur votre machine seulement ») |
| Frontend « API : injoignable » | `FRONTEND_URL` dans `backend/.env` doit correspondre à l'URL du frontend (CORS) |
| Modification de `backend/.env` non prise en compte | `docker compose restart backend queue` |
| Requêtes lentes sous Windows | Cloner le dépôt dans le système de fichiers WSL (`\\wsl$\...`) plutôt que sur `C:\` |
| Repartir de zéro (base comprise) | `docker compose down -v && docker compose up -d --build` |

### Option B — Installation locale

Prérequis : **PHP 8.3+** (avec `pdo_pgsql`), Composer 2, Node 22, PostgreSQL 16, Redis 7.

> XAMPP livre souvent PHP 8.0/8.1 : trop ancien pour Laravel 13. Utiliser Docker, Laragon ou `php.new`.

```bash
# Backend
cd backend
cp .env.example .env        # ajuster DB_* et REDIS_*
composer install
php artisan key:generate
php artisan migrate
php artisan serve           # http://localhost:8000

# Queue (autre terminal)
php artisan queue:work

# Frontend (autre terminal)
cd frontend
cp .env.example .env
npm install
npm run dev                 # http://localhost:5173
```

## Commandes utiles

| Où | Commande | Rôle |
|---|---|---|
| backend | `php artisan test` | Tests |
| backend | `vendor/bin/pint` | Formatage du code PHP |
| frontend | `npm run lint` | ESLint |
| frontend | `npm run build` | Vérification TypeScript + build |
| racine | `node scripts/github/bootstrap.mjs --markdown` | Régénérer `docs/TASKS.md` |
| racine | `node scripts/github/bootstrap.mjs --github` | Créer labels, milestones et issues |
| e2e | `npx playwright test` | Parcours complet de bout en bout (voir [`e2e/README.md`](e2e/README.md)) |

## Déploiement

Reprise du projet (accès, état, reste à faire) : [`docs/PASSATION.md`](docs/PASSATION.md).

Le **Staging** est déployé automatiquement à chaque push sur `develop`, après la CI complète du commit (images de
production, HTTPS, migrations, contrôle de santé, retour arrière automatique) : voir
[`docs/ops/deploiement-staging.md`](docs/ops/deploiement-staging.md). Sauvegardes : [`docs/ops/sauvegarde-restauration.md`](docs/ops/sauvegarde-restauration.md).

## Organisation de l'équipe

1. Lire [`docs/architecture.md`](docs/architecture.md) puis le README du module sur lequel vous travaillez.
2. Prendre une issue assignée (voir [`docs/TASKS.md`](docs/TASKS.md) et le tableau GitHub).
3. Suivre [`CONTRIBUTING.md`](CONTRIBUTING.md) : branche, commits, PR, définition de « terminé ».

## Stack

Laravel 13 · PHP 8.3 · Sanctum · PostgreSQL 16 · Redis 7 · React 19 · TypeScript · Vite · React Router · GitHub Actions

---

Azed Group — document et code destinés à l'équipe de programmation.
