# D-22 — Points de vente : établissements, caisses, caissiers et opérations au comptoir

| | |
|---|---|
| **Tâche** | Module Points de vente, phase P10 (voir PV-11) |
| **Statut** | ✅ Ordonnée par Rubly PLAISIR (chef de projet) ; mise par écrit le 2026-12-04. La signature ci-dessous sert d'archive et **ne bloque pas** le développement. |
| **Décideur** | Rubly PLAISIR (chef de projet), qui a ordonné le module ; choix de détail par Benginio ; avis juridiques AGJ-2, AGJ-3 et PVJ-1 déjà obtenus |
| **Préparé le** | 2026-12-04, par Benginio |
| **Dépend de** | D-01/D-09 (cadre juridique, KYC), D-06 (devise, plafonds), D-07 (rôles admin), D-08 (paiements), D-13 (agents, options B et C), V2-G03 (matrice des permissions) |
| **Détail fonctionnel** | `docs/pdv-spec.md` |

> Ce document n'est pas un avis juridique. Il autorise le **développement** du module Points de vente maintenant.
> La plateforme fonctionne déjà en **argent réel** : le module est donc conçu directement pour de l'argent réel.

## 1. Besoin

Le projet doit pouvoir s'appuyer sur des **points de vente physiques** : des établissements avec plusieurs caisses, des
caissiers, des permissions par opération, des blocages par le Super Admin, des tickets imprimés et une traçabilité
complète dans l'Audit Log.

Rubly a **ordonné** à Benginio de réaliser ce module. Cette décision met cet ordre par écrit, fixe son périmètre et
précise son lien avec D-13. Le développement commence sans attendre de validation supplémentaire.

## 2. Lien avec D-13

D-13 décrit trois rôles possibles pour un agent. Le module Points de vente couvre ses options **B** (encaissement des
dépôts et paiement des retraits en espèces) et **C** (vente de tickets au comptoir et paiement des gains).

D-13 avait reporté l'option C et conditionné l'option B à la licence et à un avis juridique, à une époque où la
plateforme était en fonds fictifs. La plateforme fonctionne désormais en **argent réel**. **D-22 lève le report de
l'option C et autorise les options B et C pour les points de vente**, dans les conditions de la section 7.

## 3. Déjà en place, à réutiliser

- **Ledger en ajout seul** (`Wallet`) : écritures typées (`deposit`, `withdrawal`, `stake`, `payout`, `refund`,
  `reversal`…) avec clé d'idempotence. Le module PDV utilise ce ledger et ne crée pas de système parallèle.
- **Audit Log central** : réutilisé avec une catégorie « Point de vente ».
- **Rôles admin** (D-07) et **matrice des permissions** (V2-G03) : les rôles Admin PDV et Caissier y sont ajoutés.
- **KYC** (V2-C03), **AML** (V2-C04) et **réclamations** (V2-G04) : réutilisés pour les vérifications au guichet.
- **Ajustement manuel** `wallet.adjust` : le circuit PDV pourra le remplacer pour l'argent reçu au comptoir, une fois
  mis en service.

## 4. Choix retenus

| # | Question | Proposition | Décision |
|---|---|---|---|
| PV-1 | Développer le module Points de vente maintenant ? | Oui, selon `docs/pdv-spec.md` | ✅ Retenu |
| PV-2 | Dans quel mode ? | **Argent réel**, comme le reste de la plateforme. Les tests se font dans l'environnement de développement, jamais sur les données de production. | ✅ Retenu |
| PV-3 | Ouverture d'un PDV | Un nouveau PDV est créé **inactif**. Seul le Super Admin l'active, quand il est prêt (Admin PDV, caisses, caissiers, paramètres). Toute activation est auditée. | ✅ Retenu |
| PV-4 | Lien entre un PDV et un agent de D-13 | Le PDV est une **entité indépendante** des agents (option A, parrain). Un lien éventuel avec un agent « commerce » sera étudié plus tard. | ✅ Retenu |
| PV-5 | Rôles | Trois niveaux : Super Admin (global), **Admin PDV** (un ou plusieurs PDV, un seul Admin par PDV), **Caissier** (un seul PDV, attribué par le Super Admin). Comptes à part, ni joueur ni admin plateforme, ajoutés à la matrice V2-G03. | ✅ Retenu |
| PV-6 | Connexion des Admins PDV et caissiers | **MFA obligatoire** pour les Admins PDV, comme pour les agents (AG-3). Pour les caissiers : la méthode (MFA ou code personnel sur le POS) est proposée dans la tâche des rôles, **sans bloquer** les autres tâches. | ✅ Retenu |
| PV-7 | Devise | **HTG uniquement** (D-06) | ✅ Retenu |
| PV-8 | Écritures du ledger | Réutiliser les types existants. Les nouveaux types nécessaires (fonds de caisse, mouvements d'espèces d'une caisse) sont proposés dans la tâche de modèle de données et validés avant d'être créés. | ✅ Retenu |
| PV-9 | Clients au comptoir | Avec compte (dépôt, retrait, pari, gains) **et** ticket au porteur sans compte (pari et gains seulement, mise plafonnée). | ✅ Retenu |
| PV-10 | Répartition backend / frontend | **Benginio réalise tout le module, backend et frontend** (développeur full stack), comme demandé par Rubly. Contrairement à D-13, où le frontend revient à Rubly. | ✅ Retenu |
| PV-11 | Identifiants des tâches | Une phase dédiée au module, **P10-01, P10-02…**, attribuée à Benginio. Si la convention du document de répartition utilise un autre format, on garde le même découpage avec ce format. | ✅ Retenu |
| PV-12 | PDV Siège | Le Siège est un **PDV ordinaire** : créé inactif par le Super Admin, avec son Admin PDV, ses caisses et ses caissiers, puis activé une fois prêt (PV-3). Aucun code particulier : contrôles du guichet, audit, blocages et sessions de caisse s'appliquent. *(Décidé par Benginio le 16/12, S1.)* | ✅ Retenu |
| PV-13 | Qui vend au Siège | Un **compte caissier à part**, tenu par **une autre personne** que le Super Admin, pour éviter le conflit d'intérêts (corriger un résultat et vendre). *(16/12, S2.)* | ✅ Retenu |
| PV-14 | Le Super Admin au guichet | **Jamais.** Les comptes PDV sont séparés des comptes admin (PV-5) ; le Super Admin supervise : opérations, écarts, blocages, audit. *(16/12, S3.)* | ✅ Retenu |
| PV-15 | PDV pilote | Le **Siège** est le PDV pilote de l'allumage du module (phase C du plan `docs/ops/mise-en-production-pdv.md`). *(16/12, S4.)* | ✅ Retenu |
| PV-16 | Rôle du Siège | Dépôts et retraits, et **lieu des gros retraits** : aucun plafond de retrait propre au Siège (seul le plafond général s'applique), fonds de caisse prévu pour les gros paiements, validation de l'Admin du Siège au-delà du seuil. Les autres PDV peuvent recevoir un plafond plus bas ; au-delà, le joueur choisit le Siège. *(16/12, S5.)* | ✅ Retenu |
| PV-17 | Code de retrait payé dans un autre PDV | **Non.** Un code ne vaut que dans le PDV choisi par le joueur (spec § 2.5). Pour aller au Siège, le joueur annule son retrait depuis son compte (montant rendu tout de suite) et en demande un nouveau pour le Siège. *(16/12, S6.)* | ✅ Retenu |

## 5. Avis juridiques

Les trois avis sont **obtenus**. Les règles du module (âge, seuils, délais, plafonds) doivent les respecter. Si un avis contredit `docs/pdv-spec.md`, c'est l'avis qui s'applique.

| # | Question | Réponse (avis écrit) |
|---|---|---|
| AGJ-2 | Encaissement des dépôts et paiement des retraits en espèces par un point de vente : agrément, plafonds, obligations AML ? | ✅ Obtenu (avis écrit, hors du dépôt) |
| AGJ-3 | Vente de tickets au comptoir à des clients sans compte, ticket au porteur et paiement des gains en espèces ? | ✅ Obtenu (avis écrit, hors du dépôt) |
| PVJ-1 | Âge minimum, seuils de pièce d'identité au comptoir et délai de réclamation d'un gain ? | ✅ Obtenu (avis écrit, hors du dépôt) |

## 6. Conséquences techniques

- **Backend (Benginio)** : nouveau module dédié ; tables des PDV, caisses, rattachements, permissions, blocages,
  sessions de caisse et paramètres ; opérations au comptoir par écritures du ledger ; isolation stricte par PDV ;
  contrat écrit d'abord dans `docs/api/openapi.yaml`.
- **Frontend (Benginio, PV-10)** : espace Super Admin (Control → Points de vente), espace Admin PDV, espace Caissier adapté
  à l'ordinateur et au terminal POS H10 (écran tactile, impression 58 mm depuis le navigateur).
- **Sécurité** : tests de sécurité obligatoires pour chaque tâche (`docs/pdv-spec.md`, section 14).
- **Ouverture** : PDV créés inactifs, activés un par un par le Super Admin (PV-3).

## 7. Conditions

**Pour commencer le développement :** aucune condition. Le module a été ordonné par Rubly ; les choix ci-dessus s'appliquent dès maintenant.

**Pour ouvrir le premier PDV :**
1. Seuils et paramètres fixés par le Super Admin, conformes aux avis juridiques.
2. Revue de sécurité finale du module réussie.

## 8. Validation

| Rôle | Nom | Date | Décision |
|---|---|---|---|
| Chef de projet | Rubly PLAISIR | | |
