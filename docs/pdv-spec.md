# Spécification — Module Points de Vente (PDV)

Projet : Reyel16Paryaj · Responsable : **Benginio, développeur full stack**

Benginio réalise l'ensemble du module, backend et frontend : modèle de données, migrations, API, sécurité, tests, interfaces Super Admin, Admin PDV et Caissier. Toutes les tâches de la phase **V2-H** lui sont attribuées. *(Répartition fixée par D-22, point PV-10 ; numérotation selon PV-11.)*

**Cadre :** ce module est autorisé par la décision **D-22 — Points de vente**. La plateforme fonctionne en **argent réel** : le module est conçu pour de l'argent réel. Un nouveau PDV est créé inactif et activé par le Super Admin (D-22, PV-3). En cas de différence, D-22 prime sur ce document.

Ce document décrit **ce que** le module doit faire. Les règles de travail (validation, Git, rapports) sont dans le prompt.

Les points marqués **À DÉCIDER** doivent être tranchés avant le développement des tâches concernées.

---

## 1. Rôles et hiérarchie

| Rôle | Périmètre |
|---|---|
| **Super Admin** | Tous les PDV. Crée et gère les PDV, nomme les Admins PDV, bloque et débloque, voit tous les rapports et l'Audit Log global. |
| **Admin PDV** | Uniquement les PDV que le Super Admin lui a attribués (un ou plusieurs). Dans chacun : gère les caisses, attribue aux caisses les caissiers rattachés à ce PDV et gère leurs permissions (dans ses propres limites), consulte les statistiques et l'Audit Log. Ne crée pas de comptes caissiers. |
| **Caissier** | Les caisses qui lui sont attribuées uniquement. Exécute les opérations autorisées. Ne voit aucun autre PDV. |

Règles :
- Personne ne peut s'attribuer ni attribuer des privilèges supérieurs aux siens.
- Un Admin PDV ne peut pas modifier ses propres permissions.
- Un Admin PDV **ne peut pas lever** un blocage posé par le Super Admin.

### 1.1. Rattachement aux PDV (décidé)

- **Un caissier appartient à un seul PDV**, celui que le **Super Admin** lui a attribué. Il ne peut pas choisir son PDV ni en changer. Seul le Super Admin peut le transférer dans un autre PDV, et ce transfert est audité.
- Dans son PDV, le caissier travaille uniquement sur les caisses qui lui sont attribuées.
- **Un Admin PDV peut gérer plusieurs PDV.** C'est le Super Admin qui lui attribue ou lui retire chaque PDV, et chaque attribution ou retrait est audité.
  - Il n'a accès qu'aux PDV qui lui sont attribués. La liste de ses PDV est lue côté backend, jamais envoyée par le frontend.
  - Il choisit le PDV sur lequel il travaille dans son espace. Chaque requête vérifie que ce PDV fait bien partie de ses PDV attribués.
  - Il peut voir une vue consolidée de ses PDV (statistiques additionnées), mais jamais les données d'un PDV qui ne lui est pas attribué.
  - Un caissier, une caisse ou une opération reste rattaché à **un seul** PDV : on ne mélange jamais les données de deux PDV dans une même opération.
  - Retirer un PDV à un Admin PDV lui retire immédiatement l'accès à ce PDV.
- **Un PDV a un seul Admin PDV** à la fois (décidé). La base de données l'impose : chaque PDV pointe vers un seul Admin PDV, et un Admin PDV peut être lié à plusieurs PDV.
  - **Remplacement :** quand le Super Admin change l'Admin d'un PDV, l'ancien perd l'accès immédiatement et le nouveau récupère les demandes en attente (validations de retrait, annulations de niveau 2, duplicatas).
  - **Secours :** si l'Admin PDV est absent, le Super Admin peut traiter lui-même une demande en attente de ce PDV. L'action est enregistrée dans l'Audit Log.
- **Un Admin PDV peut aussi exercer comme caissier**, uniquement dans un des PDV qui lui sont attribués. Quand il le fait :
  - il doit être attribué à la caisse comme n'importe quel caissier ;
  - il est soumis aux mêmes règles : permissions, blocages, sessions de caisse (§ 5.1) ;
  - comme il ne peut pas modifier ses propres permissions, ses permissions de caissier sont attribuées par le **Super Admin** ;
  - ses opérations sont enregistrées dans l'Audit Log avec son identité et l'indication qu'il agissait comme caissier.

### 1.2. Création des comptes caissiers (décidé)

- **Seul le Super Admin crée les comptes caissiers** et les rattache à un PDV.
- L'Admin PDV **ne peut pas** créer, supprimer ni transférer un compte caissier. Il travaille avec les caissiers que le Super Admin a rattachés à chacun de ses PDV : il les attribue aux caisses de ce même PDV et gère leurs permissions d'opération.
- Les endpoints de création de compte caissier sont réservés au Super Admin côté backend. Un appel fait par un Admin PDV est refusé et enregistré dans l'Audit Log.

---

## 2. Modèle métier au guichet

### 2.1. Identification du client (décidé) : deux modes

| Opération | Avec compte | Sans compte (ticket au porteur) |
|---|---|---|
| Dépôt | ✅ Crédite le portefeuille du client | ❌ Impossible |
| Retrait | ✅ Débite le portefeuille | ❌ Impossible |
| Pari | ✅ Payé en espèces, ticket rattaché au compte (paiement par le portefeuille : pas dans la première version, G1) | ✅ Payé en espèces, mise plafonnée |
| Paiement des gains | Toujours crédités sur le portefeuille par le règlement ; pour des espèces, retrait par code (§ 2.5) (G2) | En espèces au porteur, pièce d'identité exigée au-delà d'un seuil |

- Les dépôts et retraits sont **toujours** liés à un compte identifié.
- Chaque ticket a un **numéro unique** et un **code de vérification secret**, imprimés sur le ticket avec un QR code (voir § 5.3).
- Un gain n'est payé **qu'une seule fois** : le ticket est verrouillé pendant le paiement.
- **Pas de pari en direct au guichet** dans la première version (G7) : uniquement des paris d'avant-match. Le direct reste disponible en ligne.

### 2.2. Fonds de caisse (décidé) : solde d'espèces propre à chaque caisse

Chaque caisse a un solde d'espèces distinct des portefeuilles clients et des revenus de la plateforme.

| Mouvement | Effet sur les espèces de la caisse |
|---|---|
| Fonds d'ouverture de session | + |
| Dépôt client | + |
| Pari payé en espèces | + |
| Retrait client | − |
| Gain d'un ticket au porteur payé en espèces | − |
| Annulation remboursée en espèces | − |

- À la fermeture de session, le caissier compte les espèces. Le système compare ce montant au **solde théorique**.
- Un écart au-delà de la tolérance déclenche une alerte vers l'Admin PDV et le Super Admin. L'écart est enregistré et ne peut pas être modifié.
- Un retrait ou un paiement de gain est refusé si la caisse n'a pas assez d'espèces.
- Ce solde sert uniquement au contrôle des espèces. Il ne remplace pas les statistiques financières (§ 9).

### 2.3. Devise (décidé) : HTG uniquement

- Le module fonctionne **uniquement en HTG** pour l'instant. Toute opération dans une autre devise est refusée côté backend.
- Prévoir l'évolution sans la développer : les montants, soldes et totaux portent un champ **devise**, aligné sur le modèle existant du projet. Ajouter une devise plus tard ne doit pas obliger à refaire le module.
- Aucune conversion de devise.

### 2.4. Vérifications du client (décidé)

| Situation | Vérification |
|---|---|
| Dépôt | Recherche du compte par téléphone ou identifiant, affichage du nom, confirmation par le client |
| Retrait | **Code de retrait** créé par le joueur depuis son compte **et** pièce d'identité **du type validé dans son KYC**, avec nom et date de naissance identiques à son compte (voir § 2.5) |
| Retrait au-delà d'un seuil | Validation par l'Admin PDV |
| Pari sans compte | Mise maximale par ticket |
| Gain au porteur au-delà d'un seuil | Pièce d'identité exigée, type et numéro enregistrés |
| Âge | **18 ans minimum** (avis PVJ-1). Vérifié à la création du compte. Au guichet, le caissier refuse tout client de moins de 18 ans ; en cas de doute, il exige une pièce d'identité avant toute opération, y compris pour un ticket au porteur. |

**Paramètres fixés par le Super Admin dans son tableau de bord (en HTG) :**

| Paramètre | Qui le fixe | Tant qu'il n'est pas fixé (comportement prudent) |
|---|---|---|
| Mise maximale d'un ticket sans compte | Super Admin | Aucun ticket sans compte ne peut être vendu. Le caissier voit un message clair. |
| Gain au porteur au-delà duquel une pièce d'identité est exigée | Super Admin | Pièce d'identité exigée pour **tout** paiement de gain au porteur. |
| Retrait au-delà duquel l'Admin PDV doit valider | Super Admin | **Tout** retrait au guichet doit être validé par l'Admin PDV. |
| Tolérance d'écart à la fermeture de session | Super Admin | 0 HTG : **tout** écart déclenche une alerte. |
| Délai pour réclamer un gain (en jours) | Super Admin | Les tickets gagnants n'expirent pas. |
| Durée de validité d'un code de retrait (en heures) | Super Admin | 24 heures |

**Réglage par le Super Admin :**
- Le tableau de bord du Super Admin (Control → Points de vente) contient un écran **Paramètres** où il fixe toutes ces valeurs.
- Les valeurs doivent respecter les avis juridiques (D-22).
- Seul le Super Admin peut les modifier. L'Admin PDV et le caissier peuvent seulement les consulter.
- Chaque modification est enregistrée dans l'Audit Log : ancienne valeur, nouvelle valeur, auteur, date.
- Les montants doivent être positifs ou nuls et le délai positif. Le backend refuse toute autre valeur.
- Une nouvelle valeur s'applique aux opérations et sessions **suivantes**. Elle ne change pas une opération déjà faite ni une session déjà fermée. Un nouveau délai de réclamation s'applique aux tickets créés après le changement.

**Confidentialité :** on enregistre seulement le type et le numéro de la pièce d'identité, partiellement masqués dans l'Audit Log. On ne stocke ni photo, ni code de retrait en clair, ni secret.

**Conformité :** les avis juridiques AGJ-2, AGJ-3 et PVJ-1 sont obtenus (D-22). L'âge minimum est fixé à **18 ans**. Les seuils d'identification, les plafonds et les obligations de déclaration doivent respecter ces avis. Si une valeur de ce document les contredit, c'est l'avis qui s'applique. Demande ces valeurs à Benginio ou à Rubly si tu ne les trouves pas dans le projet.

---

### 2.5. Retrait en point de vente (décidé)

Le retrait au comptoir est **toujours initié par le joueur** depuis son compte. Le caissier ne peut jamais lancer un retrait de lui-même.

**Parcours :**

1. Le joueur se connecte à son compte et choisit **« Retrait en point de vente »**.
2. Il indique le **montant** et le **PDV** où il va se présenter (liste des PDV actifs). Le système lui indique la **pièce à présenter** : celle **validée dans son KYC** (par exemple sa CIN ou son passeport). Le joueur ne choisit pas la pièce au moment du retrait.
3. Le système **débite le montant** de son portefeuille, comme pour un retrait en ligne (écriture `withdrawal` du ledger existant), et lui affiche un **code de retrait**. Pour le joueur, ce montant apparaît comme « bloqué pour un retrait en point de vente ».
4. Au comptoir, le joueur donne le code et présente sa pièce d'identité.
5. Le caissier saisit le code. Le système affiche : **nom complet** et **date de naissance** du joueur, **type de pièce validé dans son KYC**, et montant.
6. Le caissier vérifie que la pièce présentée est du bon type, que le nom et la date de naissance correspondent, et que la photo correspond à la personne. Il **saisit les 4 derniers chiffres** du numéro de la pièce présentée, puis confirme.
7. Le système marque le retrait comme **payé**, avec la caisse, le caissier, l'heure et les 4 chiffres saisis. Aucun nouveau débit : le montant a été débité à l'étape 3. Le caissier remet les espèces (sortie du tiroir) et imprime le reçu. Le joueur reçoit une notification dans son compte (dès que les notifications V2-E04 sont en place).

**Règles :**
- Le montant débité à la demande ne peut plus être parié ni retiré ailleurs. S'il n'est pas payé, il est **rendu** au portefeuille par une écriture de remboursement (jamais par une suppression).
- Le code est **unique, aléatoire, à usage unique**, stocké sous forme de hash, et valable **uniquement dans le PDV choisi**.
- Le code **expire** après la durée fixée par le Super Admin (24 heures par défaut). À l'expiration, le montant est rendu au portefeuille.
- Le joueur peut **annuler** sa demande depuis son compte tant qu'elle n'est pas payée. Le montant est rendu au portefeuille.
- Le **montant est fixé** par la demande. Le caissier ne peut pas le modifier.
- **Le code seul ne suffit pas** : la pièce présentée doit être du **type validé dans le KYC**, au même nom et à la même date de naissance que le compte.
- **KYC validé obligatoire** : sans KYC validé, le joueur ne peut pas créer de demande de retrait (règle existante). Pour utiliser une autre pièce, il doit d'abord la faire valider dans son KYC, jamais au comptoir.
- **Traçabilité** : les 4 derniers chiffres saisis par le caissier sont enregistrés avec le retrait et dans l'Audit Log. Le numéro complet n'est jamais stocké.
- Après plusieurs codes faux saisis à une même caisse, la caisse est bloquée temporairement et une alerte part vers l'Admin PDV.
  - **Levée par l'Admin PDV (décidée par Benginio le 09/12, à valider par Rubly) :** pendant le blocage (15 minutes), l'Admin du PDV peut le lever depuis ses alertes, avec un **code MFA du moment** (pas celui de la connexion : anti-rejeu, échecs comptés) et un **motif obligatoire**, au plus **3 fois par caisse et par jour** (heure d'Haïti), et **jamais sur un blocage causé par ses propres saisies**. La levée est enregistrée dans l'Audit Log ; la saisie reprend avec une série complète de 5 essais. S'il n'est pas là, le caissier attend la fin du blocage. Le logiciel ne peut pas vérifier que l'Admin est sur place : c'est une consigne de travail.
- Les règles habituelles s'appliquent : permission « Retrait », seuil de validation par l'Admin PDV, espèces suffisantes dans le tiroir, reçu, Audit Log.
  - **Validation par l'Admin PDV (précisée le 10/12) :** au-delà du seuil (ou pour tout retrait si le seuil n'est pas fixé), le caissier **demande** la validation depuis l'écran Retrait ; l'Admin du PDV la voit dans ses alertes avec la fiche (montant, nom, date de naissance, pièce validée, caisse, caissier) et **valide avec son code MFA du moment et un motif**, ou **refuse avec un motif** (le caissier peut redemander). Jamais sur sa propre demande. La validation vaut pour ce code seulement et tombe si le retrait n'est plus valable (payé, expiré, annulé). Les demandes sont rattachées au PDV : un nouvel Admin reçoit celles en attente.
- Le retrait est possible dans **n'importe quel PDV actif** choisi par le joueur.
- **Interrupteur des retraits** : quand les retraits sont suspendus sur la plateforme (`PAYMENTS_WITHDRAWALS_ENABLED`), le joueur ne peut plus créer de code et le caissier ne peut plus en payer. Les codes en attente expirent normalement et le montant est rendu au portefeuille. Le caissier voit « Retraits suspendus » (G3).
- Un joueur qui a perdu son téléphone ou sa carte SIM se connecte depuis un autre appareil. Le changement de numéro de téléphone passe par la procédure de récupération de compte existante, **jamais au comptoir**.

**Intégration au circuit de retrait existant :** le retrait en point de vente est un **nouveau mode de versement** du circuit de retrait des joueurs (`payment_transactions`), à côté des modes existants. Il est versé au guichet au lieu d'être versé automatiquement, et les modes existants ne changent pas. Il réutilise les règles existantes : KYC obligatoire, plafond sur 24 heures, un seul retrait en cours, annulation par le joueur, Audit Log. Aucun deuxième système de retrait n'est créé. Ce module est partagé avec Rubly : l'ajout est proposé à part avant d'être codé.
Depuis le 13/11, les retraits en ligne sont versés automatiquement, sans validation de la Finance. Au guichet, seule la validation de l'Admin PDV au-delà du seuil s'applique (§ 2.4).
**Écran joueur :** l'écran « Retrait en point de vente » se trouve dans l'espace joueur, dont les écrans de retrait sont de Rubly. Qui le réalise est à décider avec lui.

### 2.6. Dépôt au guichet : précisions V2-H11 (décidé)
- **Recherche du compte** par téléphone exact (normalisé : `3412-3456` = `+509 34 12 34 56`), jamais une partie du numéro. Elle exige les mêmes conditions que le dépôt (§ 5.1, sans le montant) et passe par la limite de débit. Chaque recherche est tracée (`pos.customer_lookup`, téléphone masqué), visible de l'Admin PDV.
- **Affichage pour la confirmation par le client :** prénom et initiale du nom (« Marie D. »), téléphone masqué (« 34•• ••56 »). Jamais l'identifiant, l'email, le solde ni le statut du compte.
- **Compte accepté :** un joueur actif, au portefeuille non gelé ; jamais un compte admin ni un compte PDV. Sinon `customer_not_found` (404) ou `customer_unavailable` (422), sans la raison.
- **Jeton :** la recherche remet un jeton chiffré, lié au caissier et à la caisse, valable 10 minutes. Le dépôt n'accepte que ce jeton, jamais un identifiant de compte (§ 14.2). Un jeton expiré est refusé (`customer_token_expired`), sauf pour le rejeu d'un dépôt déjà fait. Ce jeton est une clé d'accès temporaire, **pas de l'argent** : tout se compte en gourdes (HTG) dans le portefeuille et le ledger ([Wallet/README](../backend/app/Modules/Wallet/README.md), [D-06](decisions/D-06-devise-mises-plafonds.md)).
- **Mêmes contrôles que le dépôt en ligne :** seuil de dépôts sans identité vérifiée (`kyc_required`), limites de dépôt du joueur en comptant ses dépôts en ligne en attente (`deposit_limit_exceeded`, refus journalisé avec le caissier comme auteur), contrôle AML de chaque dépôt.
- **Écritures, dans une seule transaction :** espèces + dans la caisse, écriture « dépôt » au ledger du joueur (référence `pos:<référence>:deposit`, liée à l'opération, description « Dépôt au point de vente … »), audit `pos.deposit`.
- **Reçu :** référence, date, PDV, caisse, caissier, client masqué, montant ; jamais le solde.
- **Pas d'annulation d'un dépôt au guichet** dans cette version : une erreur se corrige par une écriture compensatoire du Super Admin. À revoir avec Rubly.

## 3. Points de Vente (Super Admin)

Nouvelle catégorie **« Points de vente »** dans la section **Control** de l'espace Super Admin.

Fonctions : créer, modifier, consulter, changer le statut, nommer ou changer l'Admin PDV, **créer les comptes caissiers et les rattacher à un PDV, transférer un caissier**, consulter les caisses, caissiers, opérations, statistiques et l'historique.

Statuts : **actif**, **suspendu**, **fermé** (à aligner sur les conventions existantes du projet).

Chaque PDV a un identifiant unique et des relations claires avec ses caisses, ses utilisateurs et ses transactions.

---

## 4. Caisses (Admin PDV)

- Chaque caisse appartient à **un seul** PDV.
- Attributs : nom, identifiant unique, statut (active ou inactive), caissiers attribués.
- L'Admin PDV crée plusieurs caisses, attribue les caissiers, active ou désactive, consulte l'activité, les transactions et les totaux.
- **Précisions V2-H06 (décidé) :** l'identifiant de la caisse est donné par le serveur (`C1`, `C2`… dans chaque PDV, jamais réutilisé) ; une caisse naît **inactive** ; un PDV n'est activé que s'il a une caisse active attribuée à un caissier actif ; un PDV **fermé** ne change plus, un PDV **suspendu** se prépare encore.
- **Droits de l'Admin PDV (décidé, V2-H06) :** fixes en v1, sans permissions à cocher. Ils découlent du fait d'être l'Admin de ce PDV (`pos_outlets.admin_user_id`), y compris la lecture de l'Audit Log du PDV. Il ne s'attribue jamais une caisse : toute tentative est refusée et enregistrée (§ 1.1).

---

## 5. Permissions d'opération

Permissions **individuelles et extensibles** (pas de profils figés), attribuées par caissier et par caisse :

| Opération | Autorisé |
|---|---|
| Dépôt | Oui / Non |
| Retrait | Oui / Non |
| Placement de pari (création de ticket) | Oui / Non |
| **Paiement de gains** | Oui / Non |
| **Annulation de ticket** | Oui / Non |
| Consultation | Oui / Non |

« Consultation uniquement » = Consultation Oui, toutes les opérations financières Non.

Stockage (V2-H06) : une ligne par opération permise (`pos_assignment_permissions`, codes `deposit`, `withdrawal`, `bet`, `payout`, `cancel`, `view`). Ajouter une opération = un nouveau code, sans changer les attributions existantes. L'Admin PDV envoie la liste complète des opérations d'un caissier sur une caisse ; elle remplace la précédente, avant et après dans l'Audit Log.

### 5.2. Annulation d'un ticket (décidé)

**Règle de base :** un ticket est annulable uniquement si **aucun événement du ticket n'a commencé**. Cette règle ne connaît aucune exception. Les paris en direct ne sont pas vendus au guichet (G7).

| Niveau | Situation | Qui annule | Conditions |
|---|---|---|---|
| 1 | Moins de **10 minutes** après la création | Le **caissier** qui a créé le ticket | Même caisse, même session ouverte, permission « Annulation de ticket », motif obligatoire |
| 2 | Plus de 10 minutes, aucun événement commencé | Le caissier, **après validation de l'Admin PDV** | L'Admin PDV approuve ou refuse depuis son espace, motif obligatoire |
| 3 | Cas exceptionnel (litige…) | **Super Admin** uniquement | Toujours avant le début du premier événement, motif obligatoire |

**Paramètres modifiables par le Super Admin :** délai du niveau 1 (10 min par défaut), seuil d'alerte (5 annulations par caissier et par jour par défaut).

**Garde-fous :**
- Le caissier saisit ou scanne le code du ticket original avant d'annuler.
- Le client récupère la mise totale en espèces, dans la même devise (G1).
- Aucune suppression : le ticket passe au statut « annulé » et une opération de compensation est créée.
- Un ticket déjà payé ou réglé n'est jamais annulable.
- Les tickets annulés ne comptent pas dans les mises. Ils apparaissent dans un total « annulations » séparé.
- Une alerte est envoyée à l'Admin PDV et au Super Admin quand un caissier dépasse le seuil d'annulations.
- Chaque demande, validation, refus et annulation est enregistré dans l'Audit Log (auteur, motif, ticket, montant, caisse).
- Toutes ces conditions sont vérifiées côté backend, dans la même transaction que l'annulation, avec verrouillage du ticket.

**À distinguer (annulation) :** l'annulation ou le report d'un match par l'organisateur n'est pas une annulation au guichet. Ce cas relève du règlement normal des paris prévu par le projet.

### 5.3. Impression du ticket (décidé)

Le ticket imprimé est la **preuve du pari**. C'est avec lui que le joueur réclame son gain au guichet. Tout pari placé à une caisse produit un ticket imprimé, avec ou sans compte.

Réutiliser le format de ticket du module tickets existant s'il y en a un. Ne pas créer un deuxième format.

**Contenu du ticket imprimé :**

| Zone | Contenu |
|---|---|
| En-tête | Nom de la plateforme, nom du PDV, identifiant de la caisse, identifiant du caissier (pas son nom complet) |
| Identification | **Numéro de ticket** unique, date et heure de création |
| Paris | Pour chaque sélection : événement, date du match, type de pari, choix, cote |
| Montants | Mise, cote totale, **gain potentiel**, devise (HTG) |
| Sécurité | **QR code** + **code de vérification** secret |
| Mode | « Ticket au porteur » ou « Rattaché au compte » (numéro de compte partiellement masqué) |
| Conditions | Délai pour réclamer le gain ; « Le ticket au porteur est payé à la personne qui le présente » ; « Conservez ce ticket » |

**Code de vérification :**
- Le **numéro de ticket** seul permet de consulter le statut du ticket (en attente, gagnant, perdant, payé, annulé), mais **jamais** de le payer.
- Le paiement exige le **numéro de ticket + le code de vérification**, ou le scan du QR code qui contient les deux.
- Le code de vérification n'est stocké en base que sous forme de **hash**. Il n'apparaît ni dans l'Audit Log, ni dans les écrans, ni dans les réponses de l'API après l'impression.

**Profil d'impression de chaque caisse (décidé) :**

L'**Admin PDV** choisit pour chaque caisse le type d'appareil utilisé. Le ticket s'imprime automatiquement dans le bon format.

| Profil | Appareil | Papier | Mise en page |
|---|---|---|---|
| **Ordinateur** *(par défaut)* | PC + imprimante thermique | 80 mm | Complète, ~48 caractères par ligne, grand QR code |
| **POS intelligent H10** | Terminal POS intelligent H10, écran tactile, imprimante intégrée | 58 mm | Compacte, ~32 caractères par ligne, noms raccourcis, une sélection sur 2 lignes, QR code réduit mais lisible |
| **Imprimante classique** *(secours)* | PC + imprimante de bureau | A4 | Ticket centré, pour dépanner si l'imprimante thermique est en panne |

Règles :
- Seul l'Admin PDV choisit le profil des caisses de ses PDV. Le caissier ne peut pas le changer. Chaque changement est enregistré dans l'Audit Log.
- Un nouveau profil s'applique au **ticket suivant**. Un duplicata utilise le profil actuel de la caisse.
- Bouton **« Imprimer un ticket de test »** pour l'Admin PDV, à utiliser après chaque changement.
- **Un seul contenu, plusieurs mises en page :** le backend produit le contenu du ticket une seule fois. Le frontend le met en page selon le profil. Le contenu est identique quel que soit le papier.
- **Mentions toujours imprimées**, même sur le papier le plus étroit : numéro de ticket, mise, gain potentiel, QR code, code de vérification, mode (au porteur ou compte). On raccourcit seulement les textes secondaires.
- **Taille minimale du QR code** fixée et testée : il doit se scanner sans erreur sur le papier du H10.
- Les reçus (dépôt, retrait, paiement, annulation) suivent le même profil.
- **Logo (ajout du 05/12) :** le logo Reyel16 Paryaj en **noir et blanc** est imprimé en tête de chaque ticket et reçu, un fichier par papier (1 bit, à la largeur de la tête thermique, pour les rouleaux). Mêmes fichiers que la copie de vérification des tickets (#385) ; version noir et blanc à valider par Rubly. Si l'image ne se charge pas, le nom s'imprime en texte.

**Méthode d'impression (décidé) :** les trois profils impriment **depuis le navigateur**, y compris le H10, qui imprime directement depuis son navigateur sur son imprimante intégrée. **Aucune application Android ni SDK** n'est nécessaire.
- Une page d'impression dédiée par profil, avec la largeur de papier fixée en CSS (`@page`) : 80 mm, 58 mm ou A4.
- Pas de marges inutiles, pas d'en-têtes ni de pieds de page du navigateur, police lisible à la largeur du papier.
- Tester sur un vrai H10 (papier 58 mm) : rendu, lisibilité, coupe du papier et scan du QR code.

**Impression technique :**
- Le ticket est enregistré en base **avant** l'impression. L'impression ne crée jamais le pari.
- Si l'impression échoue, le caissier peut relancer l'impression **une fois** depuis son écran, dans le délai d'annulation de niveau 1 (§ 5.2).

**Réimpression (duplicata) :**
- Au-delà de ce cas, une réimpression demande la **validation de l'Admin PDV**, avec un motif obligatoire.
- Un duplicata porte la mention **« DUPLICATA »** et son numéro (duplicata n° 1, 2…).
- Un duplicata ne génère pas de nouveau code de vérification et ne crée aucun nouveau pari.
- Impossible de réimprimer un ticket déjà payé ou annulé.
- Chaque impression et réimpression est enregistrée dans l'Audit Log.

**Ticket perdu :**
- **Ticket au porteur :** sans le ticket (ou son numéro et son code de vérification), le gain n'est pas payé.
- **Ticket rattaché à un compte :** le gain est crédité automatiquement sur le portefeuille du titulaire ; le ticket papier n'est pas nécessaire (G2).

**Paiement du gain avec le ticket :** concerne uniquement les tickets au porteur (G2).
1. Le caissier scanne le QR code ou saisit le numéro et le code de vérification.
2. Le système vérifie que le ticket est **gagnant, non payé, non annulé et non expiré**.
3. Le ticket est **verrouillé** pendant le paiement : un même ticket n'est jamais payé deux fois, même dans deux caisses à la fois.
4. Une fois payé, le ticket passe au statut **« payé »**, avec date, caisse et caissier.
5. Un **reçu de paiement** est imprimé.

**Lieu du paiement (décidé) :** un ticket est payé **uniquement dans le PDV où il a été créé**, dans n'importe quelle caisse de ce PDV, si le caissier a la permission « Paiement de gains ».
- Dans un autre PDV, le paiement est **refusé côté backend**, avec un message clair qui indique au caissier le PDV où le client doit se présenter.
- Chaque refus est enregistré dans l'Audit Log.
- Le caissier d'un autre PDV peut seulement voir le statut du ticket (gagnant, perdant…) avec son numéro, sans le payer.

**Autres reçus imprimés :** dépôt, retrait, annulation de ticket. Chaque reçu porte un numéro de référence de l'opération.
**Reçu de dépôt au choix du client (décidé le 05/12) :** il ne s'imprime jamais automatiquement ; le caissier l'imprime seulement si le client le demande. Le dépôt reste toujours visible dans l'historique du compte du client, avec la même référence. La règle du retrait, du paiement et de l'annulation sera fixée avec ces opérations.

**Délai pour réclamer un gain :** fixé par le Super Admin dans son tableau de bord (§ 2.4). Tant qu'il n'est pas fixé, les tickets gagnants n'expirent pas.

### 5.1. Règle d'autorisation effective

Une opération est acceptée **uniquement si toutes** ces conditions sont vraies, vérifiées **côté backend** :

1. Le PDV est **actif**.
2. La caisse est **active** et **non bloquée entièrement**.
3. Le caissier est **attribué** à cette caisse.
4. Le caissier a la **permission** pour cette opération.
5. L'opération n'est **pas bloquée** individuellement par le Super Admin.
6. Une **session de caisse est ouverte** (si les sessions sont retenues, voir § 8).
7. Le montant et la devise sont **valides**.

Le frontend sert seulement à l'affichage. Il n'est jamais un mécanisme de sécurité.

### 5.4. Précisions V2-H10 (décidé)
- Toute opération au guichet passe par `PosOperationGate` (N1), dans une seule transaction, et dans cet ordre (N2) :

  | Ordre | Vérification | Code de refus |
  |---|---|---|
  | 1 | PDV actif | `outlet_not_active` (409) |
  | 2 | caisse active, non bloquée entièrement | `register_inactive`, `register_blocked` (409) |
  | 3 | compte actif dans le PDV et attribué à la caisse | `not_assigned` (403) |
  | 4 | permission de l'opération | `operation_not_permitted` (403) |
  | 5 | opération non bloquée | `operation_blocked` (409) |
  | 6 | session ouverte par ce compte sur cette caisse | `session_required` (409) |
  | 7 | montant et devise | refusés par la requête (422), puis revérifiés (`amount_invalid`, `currency_not_supported`) |

- Verrous toujours dans le même ordre (N3) : PDV en lecture partagée, caisse, session, puis portefeuille ou ticket. Le compte, l'attribution et la permission sont relus sous verrou : une désactivation ou un retrait simultané l'emporte.
- Double idempotence (N4) : middleware `idempotent` sur la requête, et clé unique par caissier dans `pos_counter_operations` (journal en ajout seul). Un rejeu renvoie l'opération déjà faite ; la même clé pour une autre requête donne 409 `idempotency_key_reused`.
- Chaque opération reçoit une référence `POS-AAAAMMJJ-XXXXXXXXXX` (date d'Haïti), reprise sur les mouvements d'espèces, reçus et audits.
- Consultation (N5) : attribution et permission « consultation » seulement ; ni session, ni blocage ; possible quand le PDV est suspendu ; aucune ligne d'opération.
- Refus (N6) : la transaction est annulée, puis `pos.operation_refused` est écrit (code, opération, montant, caisse), visible de l'Admin PDV ; une erreur inattendue est tracée avec le résultat `failed`.
- Limite de débit (N7) : `pos-operations`, par compte, 30 par minute par défaut (`config/pos.php`).
- Le corps d'une requête ne choisit jamais le PDV, la caisse, le caissier, la session, le rôle, le statut ni la référence : ces champs sont refusés (§ 14.2).

---

## 6. Blocages (Super Admin)

### 6.1. Blocage complet d'une caisse
Plus aucune opération financière n'est possible sur la caisse.

### 6.2. Blocage par opération
Le Super Admin bloque une catégorie (dépôt, retrait, pari, paiement de gains, annulation) sans bloquer le reste. Toute combinaison est possible.

### 6.3. Données de chaque blocage et déblocage
Motif (**obligatoire**), auteur, date et heure, statut, historique complet.

### 6.4. Opérations en cours
Une opération déjà validée en base avant le blocage reste valide. Une opération non encore validée au moment du blocage est **refusée** et tracée. La vérification du blocage se fait **dans la même transaction SQL** que l'opération.

### 6.5. Précisions V2-H07 (décidé)
- Une ligne par blocage : caisse entière ou une opération financière (dépôt, retrait, pari, paiement des gains, annulation). La **consultation n'est jamais bloquée**, même par un blocage de la caisse entière.
- Un blocage total et des blocages par opération coexistent : lever l'un ne lève pas les autres. Le même blocage ne se pose pas deux fois tant qu'il est actif.
- Un blocage se lève une seule fois, avec motif ; il n'est jamais supprimé ni modifié (déclencheurs PostgreSQL) : c'est l'historique complet.
- L'Admin PDV et le caissier voient les blocages en cours (caisse, opération, date), **sans le motif** ni son auteur ; les entrées d'audit des blocages sont réservées au Super Admin.
- Un PDV fermé ne change plus ; un PDV suspendu peut encore être bloqué.
- La vérification (`PosBlocks::assertOperationAllowed`) verrouille la ligne de la caisse, comme la pose d'un blocage : une opération et un blocage simultanés passent l'un après l'autre. Ordre des verrous : PDV, puis caisse. Le traçage des opérations refusées arrive avec les opérations (V2-H10).

---

## 7. Espace Admin PDV

Sélecteur de PDV (parmi ses PDV attribués) et vue consolidée de tous ses PDV. Pour chaque PDV : tableau de bord et statistiques, gestion des caisses, attribution des caissiers de ce PDV à ses caisses (sans création de compte), permissions, consultation des dépôts, retraits, paris, tickets, gains payés, statistiques par caisse et par caissier, blocages en cours et Audit Log.

**Isolation stricte :** toute requête est filtrée côté backend sur les PDV attribués à l'utilisateur. Modifier un identifiant dans l'URL ou dans la requête ne donne accès à rien (réponse 403 ou 404).

---

## 8. Espace Caissier

Interface simple qui n'affiche que les opérations autorisées, avec un message clair si une opération est interdite ou si la caisse est bloquée.

L'interface doit fonctionner sur **ordinateur** et sur le **terminal POS intelligent H10 à écran tactile** : grands boutons faciles à toucher, saisie des montants avec un pavé numérique, pas d'action qui dépend du survol de la souris, lisible sur petit écran. Sur le H10, utiliser la caméra ou le scanner du terminal (s'il en a un) pour lire le QR code des tickets.

Sessions de caisse, en réutilisant l'existant si le projet en a déjà : ouverture, fermeture, caissier identifié, horodatage, opérations rattachées à la session, contrôle des montants à la fermeture.

**Précisions V2-H09 (décidé) :** le projet n'avait pas de session de caisse ; le module crée les siennes.
- Une seule session ouverte à la fois par caisse et par caissier.
- Ouverture par le compte attribué à la caisse, sur un PDV actif et une caisse active. Un blocage n'empêche pas d'ouvrir : il est vérifié à chaque opération.
- Le caissier déclare son fonds d'ouverture. Il est comparé au montant compté à la fermeture précédente de la caisse ; un écart au-delà de la tolérance est enregistré et signalé, comme à la fermeture.
- **Comptage à l'aveugle :** le caissier ne voit pas le solde théorique avant de saisir son comptage ; il découvre l'écart après la fermeture.
- Écart, solde théorique et tolérance en vigueur sont figés à la fermeture. Une session fermée ne change plus ; le registre des espèces est en ajout seul, sans correction manuelle dans la première version.
- L'Admin PDV ou le Super Admin force la fermeture d'une session laissée ouverte, avec motif et montant compté par lui. Personne ne force sa propre session. La fermeture reste possible même sur un PDV suspendu ou fermé.
- Tant qu'un caissier a une session ouverte sur une caisse, on ne peut ni lui retirer cette caisse ni le transférer : la session se ferme d'abord. Le désactiver reste toujours possible.
- Alertes d'écart : visibles dans les listes de sessions de l'Admin PDV et du Super Admin (filtre « écarts »). Les notifications arriveront avec V2-E04.

### 8.1. Mon compte : mot de passe (décidé le 16/12, V2-H24)

Pour tous les comptes PDV : caissiers et Admins PDV.

- **Changer son mot de passe** depuis « Mon compte », une fois connecté :
  - ancien mot de passe, puis nouveau mot de passe saisi deux fois, avec les mêmes règles qu'à l'inscription ;
  - **code MFA exigé** (les comptes PDV ont tous le MFA, § 14.3) ;
  - les autres connexions du compte sont fermées ; celle en cours reste ouverte ;
  - un e-mail « votre mot de passe a été changé » est envoyé, et le changement est enregistré dans l'Audit Log (jamais
    le mot de passe lui-même) ;
  - nombre d'essais limité : un mauvais ancien mot de passe ou un mauvais code MFA est compté et tracé.
- **Mot de passe oublié** : lien sur la page « Connexion caisse », qui utilise le circuit existant du projet (lien par
  e-mail, durée de validité limitée). La réponse est la même que l'adresse existe ou non.
- **Demander un nouveau mot de passe** quand le caissier n'a plus accès à son e-mail : il prévient son Admin PDV, et
  seul le **Super Admin** lui renvoie un lien depuis la fiche du compte, avec un motif (Audit Log).
  - **Personne ne voit ni ne choisit le mot de passe d'un autre**, pas même le Super Admin.
  - L'Admin PDV ne renvoie pas de lien : seul le Super Admin gère les comptes (§ 1.2).
  - Un lien renvoyé ne change rien au MFA (§ 14.3 : téléphone perdu, autre procédure).
- La session de caisse (fonds, espèces) n'est pas touchée par un changement de mot de passe.

---

## 9. Statistiques

**Global (Super Admin) :** nombre de PDV (total, actifs, suspendus), de caisses (actives, bloquées) et de caissiers ; totaux des dépôts, retraits, mises, gains payés ; nombre de tickets créés aux caisses.

**Par PDV et par caisse :** les mêmes totaux, plus l'activité et l'historique.

**Périodes :** aujourd'hui, hier, cette semaine, ce mois, période personnalisée. Fuseau horaire : **America/Port-au-Prince**.

**Précision V2-H19 (décidé le 09/12) :** les périodes sont celles du tableau de bord de l'administration : aujourd'hui, hier, 7 derniers jours (à la place de « cette semaine »), 30 jours, ce mois, le mois dernier, période personnalisée (366 jours au plus). Les filtres « du … au … » des listes du module comptent les mêmes journées d'Haïti.

**Règles financières :**
- Les **dépôts**, **retraits**, **mises**, **gains payés** et **revenus de la plateforme** sont des catégories distinctes. Une mise n'est jamais un dépôt, et un gain payé n'est jamais un retrait classique.
- Seules les opérations **validées** sont comptées. Les opérations échouées, annulées ou compensées sont comptées à part.
- Aucune opération n'est comptée deux fois.
- **Une devise par total.** On n'additionne jamais deux devises.

---

## 10. Audit Log

On **réutilise l'Audit Log central** et on ne crée pas de journal séparé. Catégorie : **« Point de vente »**.

### 10.1. Événements enregistrés
- PDV : création, modification, changement de statut, attribution ou changement d'Admin PDV.
- Caisses : création, modification, désactivation, attribution de caissier, changement de permissions.
- Blocages et déblocages (caisse entière ou opération).
- Sessions : ouverture et fermeture.
- Opérations : dépôts, retraits, paris, tickets, gains payés, annulations, **refus et échecs**.
- Consultations sensibles uniquement (exports, rapports financiers), selon les règles d'audit existantes. On n'enregistre pas chaque page vue.

### 10.2. Contenu d'une entrée
Utilisateur, rôle, PDV, caisse, type d'action, date et heure, résultat, motif, référence de transaction. Jamais de mot de passe, de jeton ni de secret.

### 10.3. Accès
- **Super Admin :** lecture globale.
- **Admin PDV :** permission dédiée, **lecture seule**, limitée à ses PDV attribués. Il ne voit pas les événements réservés au Super Admin. Filtres : période, caissier, caisse, type d'opération, statut, référence.
- Personne ne peut modifier ni supprimer une entrée par l'application.

---

## 11. Sécurité et intégrité financière

1. Permissions vérifiées côté backend à chaque opération (§ 5.1).
2. Isolation stricte entre PDV.
3. Aucun accès à une caisse non attribuée.
4. Aucune élévation de privilèges.
5. Validation des montants (> 0, précision de la devise) ; seule la devise HTG est acceptée pour l'instant.
6. Transactions SQL atomiques.
7. Verrouillage pour éviter les doubles opérations et les conflits de solde.
8. Clé d'idempotence sur chaque opération financière.
9. Historique immuable des transactions validées. Les corrections passent par une **compensation** tracée, jamais par une suppression.
10. Statuts alignés sur le modèle existant : en attente, validée, échouée, annulée, compensée.

---

## 12. Fonctionnalités complémentaires à évaluer (sans les développer)

Pour chacune : utilité, risques, compatibilité avec le modèle financier, priorité proposée.

1. Limites de montant par opération, au-delà de celles déjà décidées au § 2.4.
2. Plafonds journaliers par caisse.
3. Historique des sessions.
4. Rapports journaliers et mensuels.
5. Exports selon les permissions.
6. Transferts entre caisses.
7. Double validation des autres opérations sensibles.
8. Prise en charge du USD.
9. Paiement d'un gain dans un autre PDV que celui de création (avec rapport des gains payés entre PDV et rééquilibrage des espèces).
10. Admin suppléant pour un PDV.
11. Numéro de pièce enregistré dans le KYC (saisi à la validation du dossier, chiffré), pour comparer automatiquement les 4 chiffres saisis au guichet. Modification du module KYC, à décider avec Rubly.

Le fonds de caisse, le rapprochement à la fermeture et les alertes d'écart ne sont plus à évaluer : ils sont décidés au § 2.2.

On ne les ajoute à la répartition des tâches qu'après validation.

---

## 13. Tests minimum

**Permissions :** caissier sans permission refusé ; Admin PDV refusé sur un autre PDV ; pas d'auto-élévation de privilèges ; un Admin PDV ne peut pas lever un blocage du Super Admin.

**Rattachement :** un caissier ne peut pas changer de PDV lui-même ; un caissier refusé sur une caisse d'un autre PDV ; un Admin PDV avec plusieurs PDV accède à chacun mais refusé sur un PDV non attribué ; accès perdu immédiatement quand un PDV lui est retiré ; vue consolidée limitée à ses PDV ; un Admin PDV ne peut pas attribuer à une caisse un caissier d'un autre de ses PDV ; un Admin PDV qui agit comme caissier est refusé sans attribution à la caisse ou sans permission, et ne peut pas s'attribuer ses propres permissions de caissier ; un Admin PDV qui tente de créer un compte caissier est refusé et la tentative est enregistrée dans l'Audit Log.

**Isolation :** Admin PDV A sans accès au PDV B, y compris en modifiant les identifiants ; statistiques et Audit Log isolés.

**Blocages :** caisse bloquée qui refuse les opérations ; opération bloquée seule refusée pendant que les autres passent ; déblocage qui restaure uniquement ce qu'il faut ; opération concurrente pendant un blocage.

**Finances :** catégories comptées séparément ; échecs non comptés ; double soumission comptée une seule fois ; devises jamais mélangées ; périodes calculées dans le bon fuseau horaire.

**Annulation de ticket :** refus dès qu'un événement du ticket a commencé ; refus pour un pari live et pour un ticket déjà payé ; refus au niveau 1 après le délai, ou par un autre caissier ou une autre caisse ; niveau 2 bloqué tant que l'Admin PDV n'a pas validé ; deux annulations simultanées du même ticket donnent un seul remboursement ; ticket annulé exclu des mises ; alerte déclenchée au seuil.

**Clients et espèces :** dépôt ou retrait sans compte refusé ; mise sans compte au-delà du plafond refusée ; ticket au porteur payé une seule fois, même avec deux demandes simultanées ; mauvais code de vérification refusé ; retrait refusé sans code de retrait valide, avec un code expiré, déjà utilisé, annulé ou saisi dans un autre PDV que celui choisi ; montant débité non pariable et rendu à l'expiration ou à l'annulation ; demande de retrait refusée sans KYC validé ; paiement refusé si les 4 derniers chiffres de la pièce ne sont pas saisis ; numéro complet de la pièce jamais stocké ; caissier incapable de lancer un retrait ou de changer son montant ; deux paiements simultanés du même code donnent un seul retrait ; retrait ou gain refusé si la caisse n'a pas assez d'espèces ; solde théorique juste pour chaque type de mouvement ; écart de fermeture qui déclenche l'alerte ; seul le Super Admin peut modifier les paramètres ; sans seuil fixé, tout retrait exige la validation de l'Admin PDV ; sans tolérance fixée, tout écart déclenche l'alerte ; sans mise maximale fixée, la vente sans compte est refusée ; sans seuil d'identité fixé, tout gain au porteur exige une pièce d'identité ; un changement de paramètre ne modifie pas les opérations passées ; toute devise autre que HTG refusée ; compte refusé pour une date de naissance donnant moins de 18 ans.

**Impression et paiement des tickets :** ticket enregistré avant l'impression ; numéro seul refusé pour un paiement ; mauvais code de vérification refusé ; code de vérification jamais renvoyé par l'API après l'impression ni écrit dans l'Audit Log ; même ticket payé une seule fois avec deux caisses simultanées ; ticket perdant, annulé, déjà payé ou expiré refusé ; paiement refusé dans un autre PDV que celui de création, et refus enregistré ; impossible de lier deux Admins PDV au même PDV ; après un changement d'Admin, l'ancien est refusé et le nouveau voit les demandes en attente ; duplicata sans validation de l'Admin PDV refusé ; duplicata marqué et sans nouveau pari ; réimpression d'un ticket payé ou annulé refusée ; seul l'Admin PDV peut changer le profil d'impression d'une caisse ; chaque profil (80 mm, H10, A4) contient toutes les mentions obligatoires ; QR code scanné sans erreur sur le papier du H10.

**Audit :** chaque action sensible tracée ; Admin PDV sans possibilité de modifier ou supprimer ; Super Admin avec vue globale ; aucun secret dans les entrées.

---

## 14. Tests de sécurité

Ces tests sont **obligatoires**. Chaque tâche écrit ceux qui la concernent. Une tâche n'est pas terminée tant que ses tests de sécurité ne passent pas.

### 14.1. Codes secrets
- **Code de vérification d'un ticket :** long et aléatoire (impossible à deviner), stocké sous forme de hash. Après quelques essais ratés sur un même ticket, le ticket est bloqué temporairement et une alerte part vers l'Admin PDV.
- **Code de retrait :** long et aléatoire, stocké sous forme de hash, usage unique, valable dans un seul PDV, expiration, nombre d'essais limité par caisse.
- **QR code :** son contenu est vérifié par le serveur. Un QR code fabriqué ou modifié est refusé.

### 14.2. Requêtes piégées
- **Champs interdits :** un caissier ou un Admin PDV qui ajoute dans sa requête `pdv_id`, `role`, `statut`, `caisse_id` d'une autre caisse, ou tout champ qu'il ne doit pas contrôler : champ ignoré ou requête refusée. Le PDV et le rôle sont toujours lus côté serveur.
- **Montants :** montant négatif, nul, énorme, avec trop de décimales ou sous forme de texte : refusé.
- **Heure :** les délais (annulation, expiration des codes, délai de réclamation) utilisent l'heure du serveur, jamais celle de l'appareil.
- **Injection :** les entrées utilisateur ne peuvent pas modifier une requête SQL.
- **Code malveillant (XSS) :** un nom de match, de PDV, de caisse ou un motif contenant du code n'est jamais exécuté, ni à l'écran ni sur le ticket ou le reçu imprimé.

### 14.3. Sessions et comptes
- Un caissier **désactivé, transféré** ou dont une permission est **retirée** perd l'accès **immédiatement**, même avec une session ouverte.
- Un Admin PDV remplacé ou à qui on retire un PDV perd l'accès immédiatement.
- **POS et ordinateurs partagés :** déconnexion automatique après une période d'inactivité. Le caissier suivant ne peut pas utiliser la session du précédent.
  - **Précisions (décidé le 08/12) :** délai fixé par le Super Admin dans les paramètres PDV, **15 minutes** par défaut (de 5 à 60), pour les caissiers et les Admins PDV. Le serveur ferme la session au-delà du délai et l'enregistre dans l'Audit Log ; il ne compte que les actions de l'utilisateur, pas les rafraîchissements automatiques de l'écran. L'écran prévient **une minute avant** (« Toujours là ? »), puis vide l'écran et revient à « Connexion caisse », sans renvoyer la personne suivante vers la page quittée. La **session de caisse** (fonds, espèces) reste ouverte : le caissier la retrouve en se reconnectant.
- **MFA des comptes PDV (V2-H03, décidé) :** obligatoire pour les Admins PDV **et les caissiers**, même application de codes que les admins. Les 8 codes de secours reçus à l'activation sont gardés sur papier par le caissier, **jamais sur le POS**.
- **Téléphone perdu (décidé) :** le caissier prévient son Admin PDV, qui le bloque sur ses caisses (V2-H07). Le **Super Admin seul** réinitialise le MFA (motif obligatoire, Audit Log), après avoir vérifié l'identité du caissier (en personne au PDV ou par l'Admin PDV). Le caissier configure son nouveau téléphone à la connexion suivante, puis l'Admin PDV le débloque. Un code de secours permet de se connecter en attendant, pas de changer de téléphone. L'Admin PDV ne réinitialise jamais un MFA (prise de compte).
- Protection CSRF sur toutes les actions qui modifient des données, selon le mécanisme existant du projet.

### 14.4. Fuites de données
- Une ressource d'un autre PDV renvoie **la même réponse** qu'une ressource inexistante : on ne révèle pas qu'elle existe.
- Les **exports, filtres, recherches et pagination** respectent l'isolation par PDV.
- Les messages d'erreur ne révèlent ni détails techniques, ni données d'un autre PDV.

### 14.5. Abus et surcharge
- Limite du nombre de requêtes sur les opérations financières, la recherche de tickets et la saisie des codes.
- Opérations envoyées en même temps sur le même ticket, la même caisse ou le même portefeuille : aucune incohérence de solde, aucun double paiement.

### 14.6. Audit Log
- La **base de données elle-même** empêche la modification et la suppression des entrées (droits ou déclencheurs), pas seulement l'application.
- Toute tentative refusée (permission, isolation, blocage, code faux) est enregistrée.

### 14.7. Non-régression
- Après chaque tâche, **tous les tests existants** du projet passent toujours, en particulier ceux des dépôts, retraits, paris et tickets.

### 14.8. Revue finale (dernière tâche du module)
- Relecture de sécurité de tout le module, endpoint par endpoint : authentification, permission, isolation, validation des données.
- Vérification des dépendances : aucune bibliothèque avec une faille connue.
- Lancement de tous les tests de l'application, avec un rapport complet.
