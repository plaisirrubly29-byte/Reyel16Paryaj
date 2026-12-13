# Note de conception V2-H14 : vente d'un pari au nom d'un point de vente

Pour : Rubly (module des paris, règlement, ledger) · De : Benginio · Date : 11/12/2026 · État : proposition, rien n'est codé

**Mise à jour du 13/12 :** ajout des § 8 (préalables), § 9 (analyse des menaces), § 10 (précisions relevées en
comparant avec le ticket en ligne), § 11 (phasage et pilote) et § 12 (preuves exigées avant chaque fusion). Rubly étant
indisponible, la relecture des parties qui touchent l'argent sera faite par un relecteur externe (§ 8).

Base lue : `develop` (dernier commit). Les chemins sont relatifs à `backend/` sauf `docs/` et `frontend/`.
Rappel des décisions déjà prises : G1 (mise au guichet toujours en espèces), G2 (gain d'un ticket avec compte toujours
sur le portefeuille), G7 (pas de direct au guichet), A1 (ticket au porteur rattaché au compte technique `pos_house` du
PDV), A3 (registre des espèces par caisse, « aucun nouveau type d'écriture dans le ledger ») :
`docs/pdv-progress.md:15-31`, `docs/pdv-spec.md:59-69`.

Objectif de H14 : permettre à H15 (vente), H17 (paiement au porteur) et H18 (annulation) de s'appuyer sur le circuit
existant (`BetPlacementService`, `SettlementService`, `LedgerService`) **sans changer le comportement des paris en ligne**.

---

## 0. Ce que le code impose déjà (constats)

| Constat | Où |
|---|---|
| Le ticket fige `user_id` et `wallet_id` ; le règlement paie et rembourse **toujours** `$ticket->wallet` | `Models/BetTicket.php:49-52`, `Settlement/Services/SettlementService.php:180-184`, `:427-431`, `:498` |
| La mise est une écriture `stake` sur ce portefeuille, référence `bet:{id}:stake` ; solde négatif refusé (sauf `reversal`) | `Betting/Services/BetPlacementService.php:194`, `Wallet/Services/LedgerService.php:196-200` |
| Le rapprochement exige, pour **chaque** ticket : somme des écritures `related_type = 'bet'` = `payout_minor − stake_minor` | `Admin/Services/ReconciliationService.php:89-99` |
| Les limites de pertes du joueur lisent `stake`/`payout`/`refund` de **son** portefeuille ; les limites de mise lisent `bet_tickets.user_id` | `Wallet/Services/LedgerPlayHistory.php:26-34`, `Betting/Services/TicketStakeHistory.php:18-19` |
| Seuls `deposit` et `withdrawal` déclenchent le contrôle AML | `LedgerService.php:218-225` |
| Le tableau de bord compte `deposit`/`withdrawal` du ledger comme dépôts/retraits ; le produit brut ne lit que `related_type` `bet`/loterie | `Admin/Services/DashboardService.php:203-219`, `:160-170` |
| Un portefeuille gelé refuse tout débit, `reversal` compris | `LedgerService.php:189-191` |
| Le calcul du solde fait `SUM(amount_minor)` sur tout le portefeuille à chaque écriture | `LedgerService.php:193` |
| La porte PDV exécute l'opération **puis** insère `pos_counter_operations` (référence `POS-…` connue avant) | `PointOfSale/Services/PosOperationGate.php:170-187` |
| Le compte technique n'existe pas encore : `pos_outlets.house_user_id` nullable, à créer avec le porteur (J3) | `database/migrations/2026_12_04_000100_create_pos_tables.php:26`, `docs/pdv-progress.md:108` |

Conséquence directe : **un ticket vendu au guichet doit garder une écriture `stake` liée au ticket**, sinon le
rapprochement le signale en écart et les limites de pertes du joueur sont faussées.

---

## 1. Données à ajouter aux tickets

### État actuel
- `bet_tickets` : `reference` unique (`R16-` + 10 caractères, `2026_10_22_000100…:21`, `BetTicket.php:99-107`),
  `user_id`/`wallet_id` obligatoires (`:22-23`), `status` en `string(10)` (`:25`), contraintes PG (`:68-76`).
- `placement_key` unique par `(user_id, placement_key)` (`2026_10_26_000100…:19`).
- Le modèle interdit toute modification des conditions acceptées (`BetTicket.php:49-52`, `:90-96`) et liste ses colonnes
  à la main (`:55-59`).
- Rien ne relie aujourd'hui un ticket à un PDV ; la copie de vérification (#385) prévoit déjà `counter_payment`, rempli à
  `null` (`Admin/Http/Resources/TicketVerificationCopyResource.php:63`).

### Options

| | A. Colonnes nullable sur `bet_tickets` | B. Table annexe `pos_ticket_sales` (1 ligne par ticket vendu) | C. Mixte : une colonne `channel` + table annexe |
|---|---|---|---|
| Contenu | `pos_outlet_id`, `pos_register_id`, `pos_session_id`, `pos_cashier_id`, `pos_operation_reference`, `holder_mode`, `verification_hash` | `bet_ticket_id` (PK, FK), `outlet_id`, `register_id`, `session_id`, `cashier_id`, `operation_reference` (unique), `holder_mode` (`account`/`bearer`), `verification_hash`, `claim_deadline_at` (figé à la vente, `pdv-spec.md:123`), `funding_entry_id` (unique) | `bet_tickets.channel` (`online` par défaut) + B |
| Effet sur les tickets en ligne | ALTER sur la table chaude ; colonnes `null` ; à ajouter à `$fillable`/`FROZEN` | **Aucun** : `bet_tickets` inchangée | ALTER d'une colonne à défaut constant (instantané en PG 16) |
| Contraintes PG | CHECK « tout nul ou tout rempli », index partiels `WHERE pos_outlet_id IS NOT NULL` | CHECK `holder_mode`, FK, unique, déclencheur `*_append_only` (comme `pos_cash_movements`) | idem B + CHECK `channel` |
| Risques | Fuite du hash par un `toArray()` ou une ressource existante ; régression sur le code de Rubly ; migration sur la table la plus sollicitée | Une jointure de plus pour les écrans et statistiques PDV ; cohérence `bearer ⇔ user_id = house_user_id` vérifiée par le service (pas de CHECK inter-tables) | Deux sources pour la même information |

### Recommandation : B
Le module PDV possède ses données ; `bet_tickets` et le modèle `BetTicket` ne changent pas, donc aucun risque sur les
paris en ligne. Le numéro du ticket reste `bet_tickets.reference` (spec § 5.3 : « ne pas créer un deuxième format »).
Détails :
- `holder_mode = bearer` ⇔ `bet_tickets.user_id = pos_outlets.house_user_id` : vérifié dans le service et par un test.
- `operation_reference` : la ligne `pos_counter_operations` est créée après le travail (`PosOperationGate.php:173-175`).
  Soit une FK `DEFERRABLE INITIALLY DEFERRED` vers `pos_counter_operations(reference)` sous PostgreSQL, soit un index
  unique sans FK + test. Choix interne au PDV.
- `placement_key` laissé à `null` pour les ventes au guichet : l'idempotence est celle de la porte (clé unique par
  caissier, `2026_12_04_000800…:34`). Évite les collisions entre caissiers sur le même `user_id` technique.
- Code de vérification : HMAC-SHA256 avec `POS_CODE_KEY` (G4), comparé en `hash_equals` après lecture par numéro.
- H17 ajoutera `pos_ticket_payouts` avec **`UNIQUE (bet_ticket_id)`** : garantie en base d'un seul paiement au porteur.

---

## 2. Entrée de la mise en espèces dans le ledger

### État actuel
`accept()` lit le portefeuille du joueur (`BetPlacementService.php:114`), vérifie les limites de mise générale et
propre au joueur (`:120-128`), le jeu responsable sous verrou du joueur (`:136`, `Compliance/Services/ResponsibleGamingService.php:173-211`),
le direct (`:140-143`), les plafonds d'engagement après insertion (`:191`, `ExposureGuard.php:67-102`, tous joueurs
confondus), puis débite la mise (`:194`). L'autoexclusion passe le compte en `excluded`
(`IdentityAccess/Services/AccountStatusService.php:32`), ce que refuse déjà `PosCustomers::eligible` (`PosCustomers.php:65-74`).

### Options

| | A. Crédit « espèces reçues » puis mise, sur le portefeuille du ticket | B. Mise portée par le portefeuille technique du PDV, même pour un ticket avec compte | C. Aucune écriture au ledger (espèces seulement au registre, A3 à la lettre) |
|---|---|---|---|
| Écritures (avec compte) | `+X` nouveau type (ex. `counter_stake`, `related_type = pos_operation`) puis `stake −X` (`bet`), même transaction : solde du joueur inchangé | `+X` puis `stake −X` sur le portefeuille `pos_house`, ticket avec `wallet_id` du joueur (pour G2) | rien ; `reserveStake` sauté |
| Écritures (porteur) | les mêmes sur le portefeuille `pos_house` | idem | rien |
| Rapprochement `ticket_amount` | juste (`stake` et règlement liés au ticket) | juste (la somme est par `related_id`, toutes portefeuilles) | **faux pour chaque ticket guichet** : modifier `ReconciliationService` |
| Limites de pertes du joueur | justes | **fausses** : gains sur son portefeuille sans mise | **fausses** |
| AML / statistiques | nouveau type hors AML et hors dashboard (`LedgerService.php:218-225`, `DashboardService.php:160-170`) : une mise n'est jamais un dépôt (`pdv-spec.md:414-417`) | idem | rien dans le ledger |
| Écart avec les décisions | contredit **A3** (nouveau type) : à revoir avec Rubly | contredit A3 ; ticket dont la mise n'est pas sur `wallet_id` | respecte A3 mais casse deux invariants de Rubly |
| Régression en ligne | aucune si le type est seulement ajouté | aucune | modifications dans `ReconciliationService` et `LedgerPlayHistory` |

Variante rejetée : créditer en `deposit`. Déclenche les alertes AML de dépôt, compte dans les limites de dépôt futures
du joueur (`LedgerDepositHistory.php:14-21`) et dans les dépôts du tableau de bord (`DashboardService.php:203-219`).

### Recommandation : A, avec un nouveau type d'écriture créditeur
- Nouveau cas de `LedgerEntryType` (+1), méthode dédiée `LedgerService::counterStakeFunding(...)`, référence
  `pos:{POS-…}:stake_funding`. À compléter aussi : `sign()` (`Wallet/Enums/LedgerEntryType.php:32-38`, `match` sans
  `default`), les libellés du portefeuille (`frontend/src/features/wallet/api/wallet.ts:12`, `:24-32`).
- Adaptation de `BetPlacementService` : une **nouvelle méthode publique** (ex. `placeAtCounter`) qui partage `accept()`
  via un petit objet de contexte : portefeuille du ticket, financement appelé dans la transaction **juste avant**
  `reserveStake`, direct interdit (G7, code `live_not_available_at_counter`), mise maximale porteur
  (`PosSettings` `bearer_max_stake_minor`, `PosSettings.php:38`, null = vente refusée). `place()` ne change pas.
- Contrôles conservés : limites de mise, marchés maison, `ExposureGuard` (les tickets PDV comptent dans l'engagement :
  voulu), jeu responsable du **joueur** pour un ticket avec compte. Pour le porteur : pas de jeu responsable (aucune
  personne), mais le plafond PDV.
- Effets à connaître :
  - Un portefeuille gelé refuse la mise (`LedgerService.php:189-191`) : vente refusée, cohérent avec `eligible`.
  - Toutes les ventes au porteur d'un PDV se sérialisent sur le verrou du portefeuille technique (`:174`) et chaque
    écriture y refait un `SUM` complet (`:193`) : coût qui grandit avec l'historique du PDV (voir question 7).
  - AML : une mise en espèces n'est pas un dépôt, mais un gain (G2) ou un remboursement d'un ticket avec compte devient
    retirable. Aucune règle actuelle ne regarde ce circuit (`AmlMonitor.php:119-142` : sans dépôt, aucune alerte de
    retrait). À décider avec la Conformité (question 5). Idem pour le seuil KYC, appliqué aux dépôts seulement.
  - Le compte technique sera compté comme « joueur actif » (`DashboardService.php:74-78`) : à filtrer.

---

## 3. Règlement, paiement au porteur et annulation

### État actuel
Règlement idempotent sous verrou du ticket, références `settlement:{id}:r{rev}:{payout|refund}`
(`SettlementService.php:159-214`, `:325-328`). Une correction compense l'écriture précédente, solde négatif permis
(`:340`, `:423-425`). L'annulation administrative (double validation) rembourse sur `$ticket->wallet` et accepte un
ticket gagné ou perdu jusqu'à 72 h après règlement (`TicketVoidService.php:148-161`, `SettlementService.php:477-523`).
Notification de gain à `$ticket->user` (`:199-203`).

### 3.1 Ticket avec compte (G2)
Rien ne change : gain et remboursement (match annulé ou reporté) sur le portefeuille du joueur, retrait en espèces par
code (§ 2.5). H17 refuse un ticket avec compte au guichet (code `ticket_paid_to_account`).

### 3.2 Ticket au porteur

| | A. Le règlement crédite le portefeuille technique ; H17 le débite au paiement | B. Le règlement crédite le portefeuille technique ; H17 ne débite rien | C. Le règlement ignore les tickets au porteur ; H17 crée l'écriture de gain |
|---|---|---|---|
| Code de Rubly | inchangé | inchangé | modifié (cas particulier dans `settleTicket` et `reevaluate`) |
| Solde du portefeuille technique | = gains au porteur **non encore payés** (dette envers les porteurs) | grossit sans fin, sans signification | 0 |
| Garde contre le double paiement | `pos_ticket_payouts UNIQUE(bet_ticket_id)` + verrou du ticket + référence unique du débit `pos:{id}:bearer_payout` | unique + verrou seulement | unique + verrou ; rapprochement faux entre règlement et paiement |
| Type du débit | nouveau type débiteur (`bearer_cash_payout`) ; **pas** `withdrawal` (compté comme retrait au tableau de bord, `DashboardService.php:204`) | aucun | `payout` créé hors règlement |
| Correction après paiement en espèces | compensation du gain sur le portefeuille technique : solde négatif = perte de la maison, visible | perte invisible | ticket incohérent |

**Recommandation : A.** Le règlement reste celui de Rubly ; le ledger montre la dette envers les porteurs. Le débit au
paiement porte `related_type = pos_operation` (jamais `bet`, sinon le rapprochement du ticket devient faux).
Règles H17 dans la même transaction de la porte : verrou du ticket `FOR UPDATE` (même ordre que le règlement :
ticket puis portefeuille), statut `won` **ou `void`** (remboursement d'un match annulé à rendre en espèces, question 3),
même PDV, code de vérification, délai de réclamation figé, pièce d'identité au-delà du seuil, espèces suffisantes
(`bearer_payout`, `CashMovementType.php:15`). Remplir `counter_payment` de la copie de vérification depuis
`pos_ticket_payouts` ; la copie reste non encaissable (pas de code de vérification dessus).

**Délai avant paiement d'un gain au porteur (décidé par Benginio, chef de projet, le 11/12) : paramètre du Super Admin.**

Problème : un résultat peut être corrigé jusqu'à 72 h après le règlement (`TicketVoidService.php:148-161`,
`SettlementService.php:477-523`). Si un gain au porteur est payé en espèces avant, puis que le ticket passe de gagné à
perdu, l'argent est parti et ne peut pas être repris à un porteur anonyme.

Décision : un nouveau paramètre PDV, modifiable par le Super Admin seul, sur le modèle des paramètres existants de
`PosSettings` (V2-H08 : même écran, même motif obligatoire, même trace d'audit) :

| Clé proposée | Libellé | Type | Défaut proposé | Bornes proposées |
|---|---|---|---|---|
| `bearer_payout_delay_hours` | Délai avant paiement d'un gain au porteur (heures après le règlement) | entier | 72 (le délai de correction des résultats) | 0 à 168 |

Règles proposées :
- H17 refuse le paiement tant que `règlement + délai` n'est pas atteint (`bearer_payout_too_early`, avec l'heure à
  partir de laquelle le ticket est payable, affichée au caissier et imprimée sur le ticket si possible).
- Le délai est **figé à la vente** dans `pos_ticket_sales`, comme le délai de réclamation : un changement du paramètre
  ne modifie pas les tickets déjà vendus (règle des paramètres, `pdv-spec.md`).
- Un délai plus court que la fenêtre de correction est permis (choix du Super Admin), mais l'écran du paramètre
  affiche l'avertissement « risque de payer un gain ensuite corrigé », et l'alerte du point 2 ci-dessous reste active.
- Le délai de réclamation (`claim_period_days`) commence après ce délai, pour que le porteur ne perde pas de temps.

Deux protections à ajouter côté Settlement (petits changements, à valider) :
1. `TicketVoidService::assertVoidable` refuse un ticket au porteur **déjà payé en espèces** (`ticket_paid_at_counter`),
   via une interface fournie par le PDV pour ne pas créer de dépendance Settlement → PDV. Sinon l'annulation crédite
   le portefeuille technique d'une mise que le porteur a déjà récupérée sous forme de gain.
2. Après `reevaluate` sur un ticket au porteur déjà payé : alerte à l'Admin PDV et au Super Admin (pas de reprise
   possible sur un porteur). Notification `ticketWon` inutile pour `pos_house` (`SettlementService.php:199-203`).

### 3.3 Annulation au guichet (H18)
Dans la porte (`cancel`), ticket verrouillé, conditions du § 5.2 (`pdv-spec.md:213-235`) :
1. `SettlementService::voidTicket(apply: true)` : sélections à cote 1, remboursement `+X` sur le portefeuille du ticket
   (rapprochement juste : `payout_minor = stake`).
2. `LedgerService::reverse($fundingEntry)` : `−X`, type `reversal`, `related_type = pos_operation` : le portefeuille
   revient à son solde d'avant la vente, rien n'est retirable. `reversal_of_id` unique (`2026_10_15_000500…:36`) : une
   seconde annulation est impossible en base.
3. Mouvement `cancel_refund −X` au registre.

Le produit brut du tableau de bord ignore ce `reversal` (il n'est pas lié à `bet`, `DashboardService.php:160-163`).
Cas limite : portefeuille du joueur gelé entre la vente et l'annulation → le `reversal` est refusé (`LedgerService.php:189`),
toute l'annulation aussi ; le Super Admin traite le cas. L'annulation administrative (`TicketVoidService`) garde son
comportement : remboursement sur le portefeuille du ticket (joueur, ou technique pour un porteur, payé ensuite au
guichet par H17).

---

## 4. Ce qui ne change pas pour les paris en ligne

- `BetPlacementService::place()` : signature et comportement identiques ; la vente au guichet est une autre méthode.
- `bet_tickets`, `BetTicket`, `bet_selections` : aucune migration, aucune colonne (option 1-B).
- `SettlementService::settleTicket`, `reevaluate`, `voidTicket` : inchangés ; seuls ajouts proposés : garde de
  `TicketVoidService` et alerte, sans effet sur un ticket sans ligne `pos_ticket_sales`.
- `LedgerService` : nouvelles méthodes et nouveaux types seulement ; `post()` inchangé ; aucun nouveau type dans le
  `match` AML.
- Rapprochement : invariant `ticket_amount` respecté pour tous les tickets ; `ReconciliationService` inchangé.
- Limites de pertes et de mise du joueur : mêmes lectures, comptent aussi ses paris au guichet (voulu).
- Tableau de bord : nouveaux types hors dépôts, retraits et produit brut ; tickets PDV comptés dans les mises (voulu),
  compte technique à exclure des « joueurs actifs ».
- Tests à garder verts sans modification : suites Betting, Settlement, Wallet, Reconciliation, Dashboard.

---

## 5. Questions à trancher par Rubly

1. Accepter un **nouveau type d'écriture** créditeur (mise reçue en espèces) et un débiteur (gain au porteur payé),
   ce qui revient sur A3 ? Noms proposés : `counter_stake`, `bearer_cash_payout`.
2. Vente au guichet par une nouvelle méthode de `BetPlacementService` (recommandé) plutôt qu'un paramètre de `place()` ?
3. Ticket au porteur **annulé par le règlement** (match annulé) : remboursé en espèces au guichet par H17 ? (la spec
   ne parle que de « gagnant », `pdv-spec.md:302`)
4. Garde dans `TicketVoidService` pour un porteur déjà payé : interface fournie par le PDV, d'accord ?
5. AML / KYC : faut-il compter les mises en espèces d'un compte dans une règle (ex. espèces misées puis retirées) et
   dans le seuil KYC ? Avis de la Conformité nécessaire.
6. **Décidé par Benginio (11/12) :** le délai avant paiement d'un gain au porteur est un paramètre du Super Admin
   (`bearer_payout_delay_hours`, § 3.2). À confirmer par Rubly : défaut 72 h (aligné sur la fenêtre de correction) et
   bornes 0 à 168 h ; et la fenêtre de correction de 72 h est-elle une constante de ton module ou un réglage à lire ?
7. Solde du portefeuille technique : accepter le `SUM` complet à chaque écriture, ou passer par le
   `balance_after_minor` de la dernière écriture (changement dans `post()`, à mesurer) ?
8. Duplicata : la spec veut le même code sans le stocker en clair (`pdv-spec.md:258`, `:292`). Stocker le code chiffré
   (clé dédiée, lecture auditée) ou imprimer un duplicata sans code (porteur alors non payable avec le duplicata) ?
9. Notifications de règlement au compte `pos_house` : les ignorer dans `PlayerNotifier` ou dans `SettlementService` ?
10. Délai de réclamation dépassé : écriture qui solde la dette du portefeuille technique (quel type ?) ou dette laissée
    telle quelle ?
11. **(ajout du 13/12, menace T4)** Un caissier peut-il payer un ticket au porteur **qu'il a lui-même vendu** ?
    Proposition : permis (petits PDV à un seul caissier), mais tracé et signalé par une alerte à l'Admin PDV et au
    Super Admin ; refus possible plus tard par un paramètre.
12. **(ajout du 13/12, menace T12)** Pièce d'identité enregistrée au paiement au-delà du seuil : alerte si une même
    pièce encaisse plus de N gains au porteur sur 30 jours (N fixé par le Super Admin) ?
13. **(ajout du 13/12)** Code de vérification : 128 bits minimum, imprimé en groupes lisibles (ex. 26 caractères en
    base 32) ; le QR code porte le numéro et le code. D'accord sur la longueur ?

---

## 6. Découpage proposé en PR

| PR | Contenu | Touche le code de Rubly |
|---|---|---|
| H14-a | Tables `pos_ticket_sales` (et `pos_ticket_payouts` vide), types du ledger + méthodes `LedgerService`, création du compte technique et de son portefeuille, `placeAtCounter` (sans route), libellés frontend | oui (Wallet, Betting) : revue Rubly |
| H14-b | Gardes Settlement : `TicketVoidService` (porteur payé), alerte après correction, notifications `pos_house`, filtre « joueurs actifs » | oui : revue Rubly |
| H15-a | Pari au guichet **avec compte** (jeton client, porte `bet`, registre `bet`, reçu) | non |
| H15-b | Pari **au porteur** (plafond, code de vérification, QR) | non |
| H16-suite | Impression des tickets de pari | non |
| H17 | Paiement au porteur (`pos_ticket_payouts`, débit du portefeuille technique, `counter_payment` de la copie) | non (lecture seule) |
| H18 | Annulation au guichet (3 niveaux) via `voidTicket` + `reverse` | non (appel seulement) |

Ordre de livraison et conditions de passage : voir § 11. H15-b et H17 viennent seulement après l'avis juridique (P4) et
le pilote du ticket avec compte. « Revue Rubly » : relecteur externe (P2) tant que Rubly est indisponible.

---

## 7. Tests à écrire

**Non-régression :** suites existantes Betting/Settlement/Wallet inchangées ; `place()` en ligne n'écrit aucune ligne
PDV ; rapprochement sans écart après ventes, règlements, annulations et paiements au guichet.

**Vente (H14/H15) :** solde du joueur inchangé après une vente avec compte (crédit puis mise) ; limites de mise, de pertes,
pause et autoexclusion du joueur appliquées ; direct refusé ; porteur au-delà du plafond refusé, sans plafond refusé ;
`ExposureGuard` compte les tickets PDV ; échec d'une étape = ni ticket, ni écriture, ni mouvement d'espèces ; nouveau
type absent des alertes AML, des dépôts et des retraits du tableau de bord ; rejeu de la même clé = même ticket.

**Règlement et paiement (H17) :** gain avec compte sur le portefeuille, refus au guichet ; gain au porteur crédité au
portefeuille technique puis débité une fois ; mauvais code, autre PDV, délai dépassé, ticket perdant refusés ; paiement refusé avant `règlement + bearer_payout_delay_hours` (délai figé à la vente, inchangé si le paramètre change ensuite) ; copie
de vérification non encaissable ; correction après paiement : solde technique négatif et alerte ; annulation
administrative d'un porteur payé refusée.

**Annulation (H18) :** remboursement puis compensation, portefeuille revenu à son solde ; seconde annulation refusée
(`reversal_of_id` unique) ; annulation refusée si un match a commencé.

**Concurrence sous PostgreSQL (ignorés sous SQLite, comme les tests PDV existants) :**
- deux paiements simultanés du même ticket au porteur, dans deux caisses : un seul paiement, une seule écriture ;
- paiement au guichet pendant une correction de résultat sur le même ticket : ordre ticket → portefeuille, pas de
  blocage mutuel, état final cohérent ;
- annulation au guichet et annulation administrative simultanées : un seul remboursement ;
- annulation au guichet et règlement simultanés : un seul des deux gagne ;
- ventes au porteur simultanées dans deux caisses du même PDV : sérialisées sur le portefeuille technique, soldes justes.

---

## 8. Préalables avant toute ligne de code (ajout du 13/12)

H14 touche le cœur de l'argent (paris, règlement, ledger) d'un site en Production avec de l'argent réel. Rubly, auteur
de ces modules et seul administrateur du dépôt, est indisponible. Aucune PR H14 n'est ouverte tant que ces conditions ne
sont pas réunies :

| # | Condition | Pourquoi | Preuve attendue |
|---|---|---|---|
| P1 | **Staging en service** sur un serveur séparé de la Production (base, secrets et domaine propres, aucune donnée réelle) | Tester la vente, le règlement et le paiement sans risquer un HTG réel ; le Staging actuel n'est pas configuré (`STAGING_ENABLED` absent) | Un déploiement `deploy-staging.yml` réussi |
| P2 | **Relecteur externe pour l'argent** (développeur Laravel senior, accord de confidentialité, relit sans droit de fusion) | Rétablir la règle « deux personnes pour l'argent » en l'absence de Rubly | Son approbation écrite sur chaque PR H14-a, H14-b, H15, H17, H18 |
| P3 | **Accord écrit du propriétaire** : périmètre, risques résiduels (§ 9.4), plafonds du pilote, qui peut tout arrêter | Décision d'entreprise, pas seulement technique | Document signé, hors du dépôt, référencé dans `docs/pdv-progress.md` |
| P4 | **Avis juridique écrit** sur la vente au porteur et le paiement des gains en espèces (AGJ-3, PVJ-1) | Le ticket au porteur est un titre payable en espèces à une personne anonyme | Avis reçu **avant H15-b et H17** ; H15-a (ticket avec compte) peut le précéder si le propriétaire l'accepte |
| P5 | **Droits d'administration du dépôt** pour le chef de projet (ou un second administrateur) | Allumer le Staging (`STAGING_ENABLED`), gérer ses secrets et les règles de protection des branches demande ces droits | Accès vérifié |

---

## 9. Analyse des menaces (ajout du 13/12)

Principe : **un ticket au porteur est un titre payable en espèces**. Toute faiblesse se convertit directement en argent.
Pour chaque menace : le scénario, les contrôles (✅ déjà en place dans le module, 🔧 à construire par H14 à H18), le test
qui le prouve et le risque qui reste.

### 9.1. Acteurs

| Acteur | Ce qu'il peut | Ce qu'il cherche |
|---|---|---|
| Client au porteur | Présenter un ticket, un QR code, un code | Être payé plus d'une fois, payer un ticket qui n'est pas à lui, payer un ticket perdant |
| Joueur avec compte | Acheter au guichet sur son compte | Contourner ses limites, son auto-exclusion, blanchir des espèces |
| Caissier | Vendre, annuler (niveau 1), payer, voir et toucher les tickets imprimés | Encaisser sans vendre, annuler et garder la mise, payer un ticket à un complice |
| Admin PDV | Valider les annulations de niveau 2, les duplicatas, les paiements au-delà du seuil | Couvrir un caissier complice |
| Tiers externe | Appeler l'API, fabriquer un QR code, voler une session sur un POS partagé | Paiement frauduleux, fuite de données |
| Erreur interne | Bug, correction de résultat, coupure réseau, double clic | — (incohérence de solde, double paiement) |

### 9.2. Menaces et contrôles

| # | Menace | Contrôles | Test | Risque restant |
|---|---|---|---|---|
| T1 | **Double paiement** d'un ticket au porteur (deux caisses en même temps, photocopie) | 🔧 `pos_ticket_payouts UNIQUE(bet_ticket_id)`, verrou `FOR UPDATE` du ticket, référence unique de l'écriture de débit | PG : deux paiements simultanés → un seul | Nul si les trois gardes sont présentes |
| T2 | **Faux ticket / QR fabriqué** | 🔧 paiement = numéro + code ; code de 128 bits minimum, haché en HMAC-SHA256 (`POS_CODE_KEY`, G4), `hash_equals` ; le QR ne contient que numéro + code, vérifiés par le serveur (§ 14.1) | QR modifié, code faux, numéro inexistant → refus identique | Nul |
| T3 | **Code deviné** par essais répétés | ✅ limiteur `pos-operations` ; 🔧 blocage du ticket après N essais ratés + alerte Admin PDV, sur le modèle des codes de retrait (`PosWithdrawalCodes`) | N essais → `ticket_locked`, alerte | Nul |
| T4 | **Caissier qui recopie le code** d'un ticket au porteur vendu, puis le fait payer par un complice avant le vrai porteur | 🔧 le code n'apparaît jamais à l'écran ni dans l'API après l'impression ; paiement seulement dans le PDV de vente ; pièce d'identité au-delà du seuil ; audit du caissier qui paie ; alerte si **le même caissier vend et paie** un ticket gagnant (question 11) | Le code est absent de toute réponse API après la vente | **Moyen** : le caissier tient le papier. Réduit par la question 11 et les statistiques par caissier |
| T5 | **Caissier qui encaisse sans vendre** (ou vend sur papier hors système) | ✅ le ticket n'existe que s'il est en base avant l'impression (§ 5.3) ; 🔧 un ticket sans QR vérifiable n'est jamais payé ; mention sur le ticket « vérifiez votre ticket » | — | **Moyen** : hors système, non détectable par le code. Réduit par l'information des clients et le contrôle sur place |
| T6 | **Annulation abusive** : le caissier annule après le départ du client et garde la mise | ✅ annulation avant le début de tout événement seulement (§ 5.2), niveaux 2 et 3 validés ; 🔧 saisie ou scan du ticket original obligatoire, reçu d'annulation, alerte au-delà de 5 annulations par jour, total « annulations » séparé dans les statistiques | Annulation sans le code du ticket → refus ; seuil → alerte | **Faible** : le caissier doit avoir le ticket en main |
| T7 | **Collusion caissier + Admin PDV** (annulations de niveau 2, duplicatas, paiements au-delà du seuil) | ✅ alertes et statistiques visibles du Super Admin, audit en ajout seul protégé par la base, interdiction de valider ses propres saisies ; 🔧 alertes du Super Admin sur les taux d'annulation et de duplicata par PDV | Admin PDV qui valide sa propre demande → refus | **Moyen** : détecté a posteriori, pas empêché |
| T8 | **Gain payé puis résultat corrigé** (gagnant → perdant) | 🔧 délai `bearer_payout_delay_hours` figé à la vente (§ 3.2), garde dans `TicketVoidService`, alerte après `reevaluate` d'un ticket payé | Paiement avant le délai → `bearer_payout_too_early` | **Faible** si délai ≥ 72 h ; choisi par le Super Admin sinon |
| T9 | **Modification du prix par la requête** (cote, mise, gain potentiel, PDV, caisse envoyés par l'écran) | ✅ `PosOperationRequest` refuse les champs fixés par le serveur ; 🔧 la cote est relue en base dans la transaction ; cote changée → refus `odds_changed` avec les nouvelles cotes, le caissier les relit au client qui reconfirme (§ 10) | Cote envoyée différente → refus ; champs interdits → refus | Nul |
| T10 | **Pari sur un match déjà commencé** ou en direct | 🔧 contrôle serveur à l'heure serveur dans la transaction ; G7 : `live_not_available_at_counter` | Match commencé entre l'écran et la vente → refus | Nul |
| T11 | **Joueur auto-exclu ou au-delà de ses limites** qui achète au guichet sur son compte | ✅ `PosCustomers::eligible` refuse les comptes exclus ; 🔧 jeu responsable et mise maximale du joueur appliqués par `placeAtCounter` (§ 2) | Joueur en pause → refus | **Faible** : il peut acheter au porteur (pas d'identité). Réduit par le plafond au porteur |
| T12 | **Blanchiment** : espèces misées puis gains retirés, ou **achat de tickets gagnants** à leurs porteurs | 🔧 plafond au porteur, pièce d'identité (type et numéro) au-delà du seuil de gain ; alerte si une même pièce encaisse souvent ; règle AML sur les espèces misées d'un compte (question 5) | Paiement au-delà du seuil sans pièce → refus | **Moyen** : dépend de l'avis juridique et de la Conformité (P4) |
| T13 | **Double vente** (double clic, coupure réseau, nouvel envoi) | ✅ double idempotence de la porte (clé par caissier, `pos_counter_operations`) | Même clé → même ticket, aucune écriture de plus | Nul |
| T14 | **Incohérence partielle** (ticket sans mise, mise sans espèces au registre) | 🔧 ticket, écritures du ledger et mouvement au registre dans **une seule transaction** | Échec forcé à chaque étape → rien n'est écrit | Nul |
| T15 | **Blocage par contention** : toutes les ventes au porteur d'un PDV attendent le verrou du portefeuille technique | 🔧 mesure de charge sur Staging ; si besoin, question 7 (solde par dernière écriture) | Ventes simultanées dans deux caisses → soldes justes, temps mesuré | **Faible** pour quelques caisses par PDV |
| T16 | **Session volée** sur un POS partagé | ✅ MFA des caissiers, déconnexion après inactivité (§ 14.3), perte d'accès immédiate au retrait d'un droit | (existants) | Faible |
| T17 | **Code malveillant** dans un nom de match ou un motif, exécuté à l'écran ou sur le ticket | ✅ échappement par React ; 🔧 test sur la page d'impression du ticket de pari | Nom contenant `<script>` → texte imprimé tel quel | Nul |
| T18 | **Fuite entre PDV** (statut, ventes ou paiements d'un autre PDV) | ✅ `ResolvePosOutlet`, 404 identique à un PDV inexistant ; 🔧 paiement dans un autre PDV : statut seulement, sans montant ni code | Caissier d'un autre PDV → statut seul, paiement refusé et tracé | Nul |
| T19 | **Perte de la maison sur un match** (trop de mises au guichet sur une même issue) | 🔧 `ExposureGuard` compte les tickets PDV (§ 2) ; plafonds bas pendant le pilote (§ 11) | Vente au-delà de l'engagement → refus | Faible |
| T20 | **Changement de code non relu** qui affaiblit un contrôle | ✅ CI obligatoire (4 vérifications) ; 🔧 relecteur externe (P2), protection de `develop` et `main`, tests de sécurité obligatoires (§ 12) | — | Faible avec P2 et P5 |

### 9.3. Ce que le code ne peut pas empêcher

- Une vente faite **hors du système** (T5) : seuls l'information des clients (« un ticket sans QR n'est jamais payé ») et
  le contrôle sur place la limitent.
- Un caissier qui **recopie un code** (T4) : on le détecte, on ne l'empêche pas complètement.
- Une **collusion** entre le caissier et l'Admin PDV (T7) : détectée par les alertes et les statistiques, après coup.
- La **revente par des tiers non déclarés** de tickets achetés en ligne ou au guichet : hors du module, relève de
  D-13 (agents, option C reportée) et de l'avis juridique.

### 9.4. Risques résiduels à faire accepter par écrit au propriétaire (P3)

T4, T5, T7 et T12 restent à un niveau **moyen**. Ils sont réduits par le pilote (§ 11), les plafonds bas et le
rapprochement quotidien, pas supprimés.

---

## 10. Précisions relevées en comparant avec le ticket en ligne (ajout du 13/12)

À reporter dans `docs/pdv-spec.md` (section « Précisions V2-H14 ») une fois décidées.

| # | Point | Proposition |
|---|---|---|
| 10.1 | Ticket avec compte vendu au guichet | Soumis au jeu responsable du joueur (limites, pause, auto-exclusion) et à sa mise maximale, comme en ligne |
| 10.2 | Engagement de la maison | Les ventes au guichet comptent dans `ExposureGuard`, avec les paris en ligne |
| 10.3 | Cote changée entre l'écran et la vente | Refus `odds_changed` avec les nouvelles cotes ; le caissier les relit au client, qui reconfirme ; jamais d'acceptation automatique d'une cote plus basse |
| 10.4 | Compte technique `pos_house` | Exclu des alertes AML des joueurs et des « joueurs actifs » ; règle propre aux espèces du guichet à définir avec la Conformité (question 5) |
| 10.5 | Rapports | Une vente ou un paiement au porteur n'est **jamais** compté comme un dépôt ou un retrait (tableau de bord, grand livre, statistiques) |
| 10.6 | Classement des nouveaux types | `counter_stake` et `bearer_cash_payout` classés explicitement dans le tableau de bord, le grand livre, le rapprochement et les libellés des filtres par type (écrans admin et portefeuille) |
| 10.7 | Exclusion AML dans le code | Les nouveaux types sont exclus explicitement du `match` AML (`LedgerService.php:218-225`), avec un test |
| 10.8 | `placement_key` | `null` pour les ventes au guichet : un même `user_id` technique sert à tous les porteurs du PDV ; l'idempotence est celle de la porte (§ 1) |
| 10.9 | Copie de vérification d'un ticket (#385) | Ne porte jamais le code de vérification : elle n'est pas encaissable (déjà prévu) |
| 10.10 | Pas de pari en direct au guichet | Déjà décidé (G7), rappelé ici seulement |

---

## 11. Phasage et mise en service (ajout du 13/12)

**Par paliers, du moins risqué au plus risqué :**

| Palier | Contenu | Condition pour passer au suivant |
|---|---|---|
| 1 | H14-a, H14-b (fondations, sans route) | P1, P2, P3 ; relecteur externe OK ; suites Betting, Settlement, Wallet, Reconciliation, Dashboard vertes **sans modification** |
| 2 | H15-a **ticket avec compte** + H16 (impression) + H18 (annulation) | Essai complet sur Staging : vente, règlement, annulation, rapprochement sans écart |
| 3 | **Pilote** : un seul PDV, H15-a seulement, plafonds bas, 2 semaines | Rapprochement quotidien sans écart inexpliqué ; aucune alerte de fraude non résolue |
| 4 | H15-b **au porteur** + H17 (paiement des gains) | P4 (avis juridique) ; essai sur Staging ; tests de concurrence PG verts |
| 5 | Pilote au porteur sur le même PDV, puis ouverture PDV par PDV | Même critère que le palier 3 |

**Pendant le pilote :**
- Plafonds bas fixés par le Super Admin (mise maximale au porteur, seuil de pièce d'identité, seuil de validation).
- `bearer_payout_delay_hours` à 72 h au minimum.
- Rapprochement chaque jour par caisse : espèces comptées = fonds + ventes − annulations − gains payés.
- **Arrêt immédiat possible** à quatre niveaux, déjà en place : module (`PDV_ENABLED`), PDV (suspension), caisse
  (blocage complet), opération (blocage `bet` ou `bearer_payout`).
- Retour arrière : arrêt par l'interrupteur, sans suppression de données (tables en ajout seul) ; les tickets déjà
  vendus restent réglés et payables.

---

## 12. Preuves exigées avant chaque fusion (ajout du 13/12)

1. Suite backend complète sous SQLite **et** jeux PostgreSQL du module, Paris, Règlement, Portefeuille, Paiements,
   Conformité : verts, résultat observé.
2. Tests de concurrence PostgreSQL du § 7 concernés par la PR : verts.
3. Tests de sécurité du § 14 de la spécification concernés par la PR, et test de chaque menace du § 9.2 qu'elle traite.
4. Suites existantes des paris en ligne **inchangées** (aucun test de Rubly modifié pour faire passer la PR).
5. Pint, lint et build du frontend, tests du frontend (`--maxWorkers=2`).
6. Essai sur Staging pour toute PR qui touche l'argent.
7. Approbation écrite du relecteur externe (P2) pour H14-a, H14-b, H15, H17 et H18.
8. CI verte (4/4) sur le dernier commit.
