# Runbook d'incident — P8-04

| | |
|---|---|
| **Tâche** | P8-04 — procédure d'incident (ticket #55) |
| **Portée** | Production (en service depuis le 21/11/2026, **argent réel**) et Staging. En local, données et fonds fictifs : suivre la même démarche pour s'entraîner. |
| **Liés** | [Sauvegarde et restauration](sauvegarde-restauration.md) · D-10 (RPO 15 min, RTO 4 h) · [Monitoring et alertes](monitoring-alertes.md) (P9-02) · [Déploiement de la Production](deploiement-production.md) · [Lancement](lancement.md) |
| **Mis à jour** | 03/12/2026 : retour arrière `production-deploy.sh`, interrupteurs d'urgence, paiements et retraits, paris en direct, borlette, SportMonks |

Règle d'or : **ne jamais modifier le ledger, les tickets, les résultats ni le journal d'audit à la main.** Ils sont
en ajout seul (déclencheurs PostgreSQL) ; toute correction passe par une écriture compensatoire auditée (P6-04).

## 1. Gravité

| Niveau | Exemples | Délai de prise en charge |
|---|---|---|
| **P1 — critique** | Argent ou ledger incohérent, perte ou corruption de données, fuite de données ou de secrets, paris acceptés à tort | Immédiat |
| **P2 — majeur** | Paris impossibles pour tous, connexion impossible, règlement bloqué, dépôts ou retraits bloqués pour tous | Moins d'1 heure |
| **P3 — mineur** | Fonction dégradée (un sport sans cotes, lenteur), contournement possible | Jour ouvré |

En cas de doute, classer au niveau supérieur.

## 2. Rôles

Dans une équipe de deux, une même personne peut tenir plusieurs rôles, mais **le responsable d'incident est nommé
explicitement** au début.

| Rôle | Mission |
|---|---|
| **Responsable d'incident** | Décide (maintenance, restauration, retour arrière), coordonne, déclare la fin |
| **Opérateur** | Exécute les commandes, une à la fois, annoncées avant d'être lancées |
| **Communication** | Informe les joueurs (bannière, réseaux) et l'équipe ; prévient le conseil juridique si P1 de données (J-9) |
| **Secrétaire** | Tient le journal horodaté de l'incident (actions, décisions, commandes) — base du post-mortem |

Astreinte et canal d'alerte (P9-02, [monitoring-alertes.md](monitoring-alertes.md) §3) : Benginio Jean-Baptiste et
Rubly PLAISIR, tous les deux en permanence ; alertes sur le groupe Telegram d'astreinte et par e-mail. Le premier
disponible répond « je prends » et devient responsable d'incident ; sans réponse en 15 min sur une alerte critique,
appel téléphonique.

## 3. Déroulé général

1. **Détecter et déclarer** : ouvrir le journal d'incident (heure, symptôme, niveau), nommer le responsable.
2. **Évaluer** : périmètre (qui, quoi, depuis quand), argent en jeu ? données exposées ?
3. **Contenir** : si l'argent ou les données sont en jeu, **maintenance d'abord** :
   `php artisan down --secret=<jeton>` (l'équipe garde l'accès par l'URL secrète), puis arrêter worker et planificateur.
4. **Diagnostiquer** : logs JSON (`storage/logs/laravel.json.log`) filtrés par `request_id` (en-tête `X-Request-Id`
   renvoyé à chaque réponse), journal d'audit (`GET /admin/audit-logs`), derniers déploiements.
5. **Corriger** : la plus petite action sûre, dans cet ordre de préférence :
   - **couper la fonction en cause** (§3bis), sans redéployer ;
   - **revenir à la version précédente** : sur le serveur, dans le dossier de déploiement (`/opt/reyel16-production`),
     `./production-deploy.sh status` (version en service) puis `./production-deploy.sh rollback`. Le retour arrière
     remet les **images** précédentes ; **la base n'est pas restaurée** et reste migrée (migrations compatibles exigées,
     [deploiement-production.md](deploiement-production.md)) ;
   - **restaurer** la base (scénario « Base perdue ou corrompue »), seulement si les données elles-mêmes sont en cause.
6. **Vérifier** : `/api/v1/health`, connexion, consultation d'un ticket, solde, un pari de test (staging).
7. **Rétablir** : `php artisan up`, worker et planificateur relancés, communication de fin.
8. **Post-mortem** sous 5 jours ouvrés (§5).

## 3bis. Interrupteurs d'urgence

Couper une fonction est plus sûr et plus rapide qu'un redéploiement. Les mises déjà prises et les tickets déjà vendus
ne sont pas touchés : ils suivent leur cours normal (acceptation, règlement, remboursement).

**Depuis l'administration**, écran **Paramètres** (permission `settings.update`, motif obligatoire, versionné et audité),
effet immédiat :

| Paramètre | Effet de la coupure |
|---|---|
| Paris en direct autorisés (`betting.allow_live`) | Plus aucun pari en direct ; les paris « en cours de validation » sont refusés et leur mise rendue |
| Paris combinés autorisés (`betting.allow_multiple`) | Paris simples seulement |
| Mise maximale, mise maximale en direct, plafond de gain | Réduire l'exposition sans tout couper |
| Perte maximale sur un match ou sur un marché (groupe « Risque ») | Plafonner l'engagement de la maison (`risk.manage`) |

Un marché ou un match précis : écran **Événements & marchés**, suspendre avec motif (`markets.suspend`).

**Sur le serveur**, dans `/opt/reyel16-production/.env` (configuration mise en cache au démarrage des conteneurs :
il faut les recréer) :

| Variable | Mettre à | Effet |
|---|---|---|
| `PAYMENTS_WITHDRAWALS_ENABLED` | `false` | Plus de demande de retrait, et plus aucun versement : les retraits déjà demandés restent réservés et repartent à la remise en service |
| `PAYMENTS_PLOPPLOP_ENABLED` | `false` | Plus de dépôt ni de retrait par Plop Plop (MonCash, NatCash) |
| `LOTTERY_SALES_ENABLED` | `false` | Vente de borlette fermée |
| `SPORTMONKS_LIVE` | `false` | Plus de scores en direct SportMonks (à coupler avec la coupure du direct ci-dessus) |

Puis : `docker compose up -d --force-recreate backend queue scheduler` (même dossier), et vérifier `/api/v1/health`.
Remettre la valeur d'origine de la même manière à la fin de l'incident, et noter les deux changements au journal.

## 4. Scénarios

### API indisponible ou erreurs 500 (P2)
1. `/api/v1/health` et état des conteneurs (`docker compose ps`) ou des services.
2. Logs : la dernière erreur et son `request_id`.
3. Déploiement récent ? **Revenir à la version précédente** avant de chercher plus loin.
4. Base ou Redis injoignable : voir les scénarios suivants. Rappel local : l'API doit tourner avec
   `artisan serve --no-reload`, sinon elle ignore `DB_HOST` et `REDIS_HOST` du conteneur (#90).

### Base perdue ou corrompue (P1)
1. Maintenance (§3.3). **Ne rien supprimer** : l'ancienne base est une pièce de l'enquête.
2. Point de restauration : PITR juste avant l'incident (base managée), sinon dernier dump valide.
3. Restaurer **dans une nouvelle base** puis vérifier :
   `scripts/db/restore.sh <dump> <nouvelle_base>` puis `scripts/db/verify.sh <manifeste> <nouvelle_base>`
   (détail : [sauvegarde-restauration.md §4](sauvegarde-restauration.md#4-procédure-de-restauration-production)).
   Serveur perdu : partir de la sauvegarde hors site chiffrée avec `scripts/db/offsite-restore.sh`
   ([sauvegarde-restauration.md §6.3](sauvegarde-restauration.md#63-restauration-depuis-le-hors-site)).
4. Basculer l'application vers la base restaurée, vérifier (§3.6).
5. **Période perdue** (entre le point de restauration et l'incident) : lister les paris et écritures du ledger
   connus ailleurs (logs, reçus des joueurs), les rétablir par correction auditée. Prévenir les joueurs concernés.

### Fournisseur de cotes en panne ou quota épuisé (P3, P2 si tous les marchés)
Deux fournisseurs : **SportMonks** pour le football (matchs, cotes, résultats, scores en direct ; synchronisé
seulement si `SPORTMONKS_API_KEY` est renseignée) et **The Odds API** pour les autres sports (plan de 100 000 crédits
par mois, renouvelé le 3).
1. `php artisan sports-data:check` et `php artisan sports-data:credits` (budget de crédits et consommation de la
   période, sans appel au fournisseur) ; écran **Supervision technique** de l'administration.
2. Comportement attendu, **sans intervention** : la synchronisation n'écrit rien, les cotes vieillissent, les matchs
   aux cotes trop anciennes sont masqués et les paris refusés (`selection_unavailable`) — vérifié par les tests
   d'acceptation P4-07.
3. **Ne jamais** rouvrir un marché ni prolonger la fraîcheur des cotes pour « faire passer » des paris.
4. Scores en direct absents ou faux (football) : couper le direct (§3bis) plutôt que laisser parier sur un score
   inconnu.
5. Communiquer (« paris momentanément indisponibles ») ; contacter le fournisseur.

### Règlement bloqué ou en erreur (P2)
1. `php artisan settlement:run` : idempotent, ne paie jamais deux fois (P5-05, P4-07 critère 5).
2. Un marché inconnu reste en attente et apparaît dans le rapport : le régler par le processus prévu, pas à la main.
3. Résultat erroné du fournisseur : une correction crée une nouvelle version tracée ; un ticket déjà payé n'est
   pas repayé. Les gains versés à tort se corrigent par écriture compensatoire auditée à double validation (P6-04).

### Paris en direct bloqués « en cours de validation » (P2)
Normalement, un pari en direct est accepté ou refusé environ 8 s après sa prise (tâche en file, et
`betting:live-acceptance` planifiée toutes les 5 s en filet de sécurité). Sans vérification dans le délai maximal
(`BETTING_LIVE_ACCEPTANCE_TIMEOUT`, 60 s par défaut), il est **refusé et sa mise rendue**, jamais accepté par défaut.
1. Vérifier que la queue et le planificateur tournent (`docker compose ps`) ; les relancer au besoin.
2. `php artisan betting:live-acceptance` : traite tout de suite les paris en attente (sans risque de double
   traitement).
3. Si le problème dure : couper le direct (§3bis). Les paris en attente sont alors refusés et leur mise rendue.

### Dépôts ou retraits en anomalie (P2, P1 si de l'argent est perdu ou versé deux fois)
Prestataire : Plop Plop (MonCash, NatCash). Le solde n'est crédité qu'après une confirmation **signée** du
prestataire, une seule fois ; un retrait réserve le montant dès la demande et le rend s'il échoue. Écran **Paiements**
de l'administration (`ledger.view`) : statut expliqué, références, messages reçus du prestataire.
1. **Dépôt payé par le joueur mais pas crédité** : `php artisan payments:reconcile` (vérifie chez le prestataire les
   dépôts en attente et applique leur statut). **Jamais** de crédit manuel en dehors du circuit de correction à double
   validation (P6-04).
2. **Retraits qui ne partent pas** : `php artisan payments:payouts` (verse les retraits en attente et vérifie ceux en
   cours). Si le prestataire est en panne : couper les retraits (`PAYMENTS_WITHDRAWALS_ENABLED=false`, §3bis) ; les
   demandes déjà faites restent réservées et repartent à la remise en service.
3. **Prestataire en panne pour tout** : couper Plop Plop (`PAYMENTS_PLOPPLOP_ENABLED=false`) et communiquer ; les
   dépôts restés en attente passent en « expiré » (`payments:expire`, planifiée) sans toucher au solde.
4. **Doublon, montant faux, message du prestataire non signé** : niveau P1, scénario « Anomalie financière »
   ci-dessous ; garder les messages du prestataire (écran Paiements) comme pièces de l'enquête.

### Borlette : tirage ou résultat manquant (P2)
1. `php artisan lottery:sync` (tirages et résultats publiés), puis `php artisan lottery:settle` (règlement des fiches,
   idempotent : une fiche réglée n'est plus touchée).
2. Résultat introuvable : **ne pas** le saisir à la main. Sans résultat après `LOTTERY_VOID_AFTER_HOURS` (48 h par
   défaut), les fiches sont annulées et remboursées automatiquement.
3. Ventes à arrêter (tirage douteux, prestataire en panne) : `LOTTERY_SALES_ENABLED=false` (§3bis) ; numéros à risque :
   écran **Risques & exposition**, bloquer le numéro.

### Anomalie financière : solde incohérent, paiement en double (P1)
1. Maintenance si l'anomalie peut s'étendre.
2. Contrôle en lecture seule de la cohérence du ledger (même requête que `verify.sh`, contrôle 3) sur la base en service.
3. Geler les portefeuilles concernés (statut du portefeuille), **sans modifier le ledger**.
4. Corriger par écritures compensatoires auditées (P6-04, double validation), puis revérifier.

### Paris acceptés à tort (P1)
Exemples : match commencé, cote périmée, paris en direct hors périmètre (E1 de la revue P8-02).
1. Suspendre les marchés concernés : `PATCH /api/v1/admin/markets/{id}` avec motif (P6-02).
2. Lister les tickets concernés ; décision (annulation et remboursement) par le responsable d'incident, appliquée
   par le processus de correction audité.

### Incident de sécurité : secret exposé, accès suspect (P1)
1. **Révoquer d'abord** : clés SportMonks et The Odds API, clés et secret de signature Plop Plop, mot de passe de la
   base, jetons d'accès exposés. Une clé de paiement exposée : couper Plop Plop (§3bis) le temps de la remplacer.
2. `APP_KEY` compromise : générer une nouvelle clé **en gardant l'ancienne dans `APP_PREVIOUS_KEYS`**, sinon les secrets
   MFA chiffrés en base **et les pièces KYC et pièces jointes des réclamations** (chiffrées par l'application, disques
   `kyc` et `complaints`) deviennent illisibles. Toutes les sessions sont alors invalidées.
3. Compte administrateur compromis : le suspendre (`PATCH /admin/users/{id}`), réinitialiser son MFA, revoir le journal
   d'audit de ses actions.
4. Données personnelles exposées : prévenir le conseil juridique (obligations de notification, J-9). Pièces KYC ou
   pièces jointes des réclamations : chaque consultation par l'équipe est tracée au journal d'audit ; s'en servir pour
   établir qui a vu quoi.

## 5. Post-mortem (modèle)

Sans recherche de coupable : on corrige le système, pas les personnes.

```text
Incident : <titre>                    Niveau : P1 | P2 | P3
Début / détection / fin : <heures UTC>  Durée d'impact : <min>
Responsable d'incident : <nom>
Impact : <joueurs, paris, montants, données>
Chronologie : <heure — fait — décision — commande>
Cause racine : <cause technique et pourquoi elle n'a pas été détectée plus tôt>
Ce qui a bien fonctionné / moins bien fonctionné :
Actions (une personne et une date par action) :
  - [ ] <correction>        — <qui> — <quand>
  - [ ] <détection/alerte>  — <qui> — <quand>
  - [ ] <procédure/runbook> — <qui> — <quand>
```

Le runbook se met à jour après chaque incident et chaque test de restauration.

Avant une mise en production et pour revenir en arrière après un déploiement : [lancement.md](lancement.md)
(checklist, plan de rollback à trois niveaux, procès-verbal de recette — P9-01).
