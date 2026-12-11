# Note de conception V2-H14 : vente d'un pari au nom d'un point de vente

Pour : Rubly (module des paris, règlement, ledger) · De : Benginio · Date : 11/12/2026 · État : proposition, rien n'est codé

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
