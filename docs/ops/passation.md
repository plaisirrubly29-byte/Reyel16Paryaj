# Passation du projet à la nouvelle équipe (13/12/2026)

Rubly (`plaisirrubly29-byte`) quitte le projet. Benginio (`benginio`) en devient le chef de projet et l'unique
responsable. Ce document liste ce qui change et ce qui reste à faire pour que la nouvelle équipe ait **tous** les accès.

## Pourquoi un transfert est obligatoire

Le dépôt appartient au **compte personnel** de Rubly. Sur un compte personnel, GitHub ne donne aux collaborateurs que
l'écriture : seul le propriétaire peut ajouter des membres, régler les environnements (`staging`, `production`), les
secrets et les variables (`STAGING_ENABLED`…). Tant que le dépôt n'est pas transféré, personne d'autre que Rubly ne
peut le faire. Le transfert est **la seule action qui reste à Rubly**.

## 1. Transfert (Rubly, une fois)

Option recommandée : une organisation GitHub dont Benginio est propriétaire (plusieurs administrateurs possibles).

1. Benginio crée l'organisation (formule Free) : <https://github.com/account/organizations/new>, et y invite Rubly
   comme membre le temps du transfert.
2. Rubly : dépôt → **Settings → General → Danger Zone → Transfer ownership** → nom de l'organisation.
   (Variante plus simple : transférer directement au compte `benginio`, qui accepte par e-mail.)
3. Benginio retire Rubly de l'organisation. Rubly n'a alors plus aucun accès.

Ce qui suit le dépôt : code, historique, issues, PR, secrets et variables d'Actions, environnements. L'ancienne adresse
redirige vers la nouvelle.

## 2. Juste après le transfert (Benginio)

- [ ] **Image Docker** : les images sont publiées sous `ghcr.io/<nouveau-propriétaire>/reyel16paryaj`. Sur le serveur
      de Production (et de Staging), mettre à jour `REGISTRY_IMAGE` dans le `.env` (voir
      `docker/production/production.env.example`), sinon le déploiement ne trouve pas la nouvelle version.
- [ ] Environnement `production` : vérifier les **Required reviewers** (Benginio et la nouvelle équipe).
- [ ] Ajouter les membres de l'équipe (organisation → People / Teams) et les inscrire dans `.github/CODEOWNERS`.
- [ ] Règles de protection des branches `main` et `develop` : vérifier qu'aucune ne cite encore Rubly.
- [ ] Application Claude GitHub : l'installer sur la nouvelle organisation si l'équipe s'en sert
      (<https://github.com/apps/claude/installations/select_target>).
- [ ] Staging : renseigner les secrets de l'environnement `staging` et la variable `STAGING_ENABLED=true`
      (voir [deploiement-staging.md](deploiement-staging.md)).

## 3. Accès hors GitHub (à remettre à Benginio)

- [ ] Serveur de Production : clé SSH de Benginio ajoutée, clés de Rubly retirées.
- [ ] Espace marchand Plop Plop : accès de Benginio ; *client secret* régénéré (il a été exposé) et `.env` du serveur
      mis à jour.
- [ ] Autres comptes de service (The Odds API, DNS, hébergeur, e-mails, Sentry…) : propriétaire ou administrateur
      changé pour Benginio.
- [ ] Comptes admin du site : Benginio garde son compte Super Admin ; le rôle Super Admin de Rubly est retiré depuis
      l'écran Utilisateurs.
