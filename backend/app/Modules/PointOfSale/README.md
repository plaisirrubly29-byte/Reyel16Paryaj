# Module PointOfSale — Points de vente

Établissements (PDV), caisses, caissiers, permissions d'opération, sessions de caisse, opérations au comptoir et
traçabilité. Décision [D-22](../../../../docs/decisions/D-22-points-de-vente.md), spécification
[docs/pdv-spec.md](../../../../docs/pdv-spec.md), tâches V2-H01 à V2-H23.

## Interrupteur

`PDV_ENABLED` (`config/pos.php`), **éteint par défaut**. Tant qu'il vaut `false`, toutes les routes `/api/v1/pos/*` et
`/api/v1/admin/pos/*` répondent **404**, avant l'authentification (`EnsurePosEnabled`).

Toute nouvelle route du module se déclare dans l'un des deux groupes de `routes.php`, jamais en dehors.

## Choix de conception (note V2-H01)

- **Ticket au porteur** : rattaché au compte technique (`pos_house`) du PDV ; le schéma des tickets et le règlement ne
  changent pas.
- **Comptes PDV** : type de compte distinct (`pos_admin`, `cashier`), jamais un rôle admin ; droits stockés par PDV et
  par caisse dans le module.
- **Espèces** : registre par caisse en ajout seul ; aucun nouveau type d'écriture dans le ledger des joueurs.
- **Retrait en point de vente** : nouveau mode de versement du circuit de retrait existant (`payment_transactions`).

## État

- V2-H01 : interrupteur et squelette.
- V2-H02 : tables `pos_outlets` (créé inactif, HTG, un seul Admin PDV), `pos_registers` (code unique dans son PDV,
  profil d'impression), `pos_staff` (un caissier, un seul PDV) et `pos_register_assignments`.
- V2-H08 : paramètres des points de vente (spec § 2.4 et § 5.2), versionnés dans `pos_setting_versions` (ajout seul,
  déclencheurs PostgreSQL). `GET /admin/pos/settings` et `/settings/versions` (`pos.view`), `PUT /admin/pos/settings`
  (`pos.manage`, Super Admin seul, motif, version de départ, audit `pos.settings_updated`).
- V2-H03 : `users.account_type` ; un compte PDV n'accède qu'à `/pos` (`EnsurePosAccountScope`), MFA obligatoire.
- Retrait par code (§ 2.5) : levée du blocage de la saisie des codes par l'Admin PDV (`PosWithdrawalCodes::unlock`,
  `POST …/withdrawal-codes/unlock`) : code MFA courant (`MfaService::confirmCode`), motif, 3 par caisse et par jour
  (`pos.withdrawal_codes.max_unlocks_per_day`), jamais sur ses propres saisies ; audit `pos.withdrawal_codes_unlocked`.
- Retrait par code (§ 2.4) : validation par l'Admin PDV (`PosWithdrawalApprovals`, table `pos_withdrawal_approvals`) :
  demande du caissier, validation (code MFA + motif) ou refus (motif), jamais sa propre demande ; `isApproved()` sera
  exigé par le paiement (V2-H12, 2e partie b).
- V2-H19 (1re partie) : statistiques (`PosStatistics`, `PosStatisticsController`) : `GET /admin/pos/statistics`
  (`pos.view`) et `GET /pos/outlets/{outlet}/statistics` (Admin de ce PDV), périodes `ReportingPeriod` (journées
  d'Haïti), catégories distinctes, une devise par total, refus et écarts à part.
  Export Excel (.xlsx) des mêmes chiffres (`PosStatisticsExport`, `POST …/statistics/export`), tracé (`pos.statistics_exported`).
- Spec § 2.4, § 2.5 et § 8 : alertes, calcul commun `PosAlerts` ; Super Admin : `GET /admin/pos/alerts` (`pos.view`, tous
  les PDV, lecture seule, sans l'identité des clients). Admin PDV (`GET /pos/outlets/{outlet}/alerts`) : saisie des
  codes bloquée, écarts de caisse et sessions laissées ouvertes, calculés à partir du journal et des sessions
  (`config('pos.alerts')` : 7 jours, 12 heures).
- Spec § 14.3 (POS partagé) : un compte PDV inactif depuis `idle_logout_minutes` (paramètre PDV, 15 min par défaut,
  de 5 à 60) est déconnecté par le serveur (`EnsurePosActivity`, groupe `api`, avant l'authentification et le MFA) :
  401 `session_idle`, audit `pos.idle_logout`. Les rafraîchissements automatiques de l'écran (`?poll=1`) ne comptent
  pas comme une activité. `GET /pos/outlets` donne le délai (`meta.idle_logout_minutes`) pour l'avertissement de l'écran.
- V2-H04 : périmètre par PDV (`PosAccess`), PDV dans l'adresse (`ResolvePosOutlet`, 404 hors périmètre, tentative
  auditée), audit des PDV (`PosAudit`, `pos_audit_entries`).
- V2-H05 : API du Super Admin (`pos.view`, `pos.manage`) : PDV (création inactive, code `PDV-0001`, statut, Admin PDV) ;
  comptes Admin PDV et caissiers (lien email pour le mot de passe), transfert et statut d'un caissier.
- V2-H06 : caisses et attributions par l'Admin du PDV (`/pos/outlets/{outlet}/registers`, `/staff`, `/my-registers`) :
  code `C1` donné par le serveur, caisse créée inactive, profil d'impression, permissions d'opération par caissier et
  par caisse (`pos_assignment_permissions`, `PosOperation`). L'Admin PDV n'a de caisse que par le Super Admin
  (`/admin/pos/outlets/{outlet}/registers/{register}/assignments/{user}`, motif). Activation d'un PDV : il faut aussi
  une caisse active attribuée à un caissier actif.
- V2-H07 : blocages par le Super Admin (`/admin/pos/outlets/{outlet}/registers/{register}/blocks`, motif) : caisse
  entière ou une opération financière, levée unique, historique (`pos_register_blocks`, déclencheurs). L'Admin PDV
  voit les blocages en cours sans motif (`/pos/outlets/{outlet}/blocks`) ; « mes caisses » donne `blocked`.
  `PosBlocks::assertOperationAllowed()` : à appeler dans la transaction de chaque opération (V2-H10).
- V2-H09 : sessions de caisse (`pos_cash_sessions`, une ouverte par caisse et par caissier, fermée une seule fois) et
  registre des espèces (`pos_cash_movements`, ajout seul). Caissier : `/pos/outlets/{outlet}/registers/{register}/session`
  (ouvrir, consulter, fermer à l'aveugle). Admin PDV : `/pos/outlets/{outlet}/sessions` (liste, fiche, fermeture
  forcée). Super Admin : `/admin/pos/sessions`. Pour les opérations : `PosCash::assertSessionOpen()` et
  `PosCash::record()` (refus `insufficient_cash`), dans leur transaction ; verrous dans l'ordre PDV, caisse, session.
- V2-H10 : `PosOperationGate::run()`, passage obligatoire de toute opération au guichet (spec § 5.4) : les sept
  conditions du § 5.1 sous verrou, dans une transaction, référence `POS-…`, journal `pos_counter_operations` (ajout
  seul, clé d'idempotence unique par caissier), audit de l'opération ou du refus (`pos.operation_refused`).
  `authorizeConsultation()` pour la consultation. Requêtes : étendre `PosOperationRequest` ; routes : middlewares
  `throttle:pos-operations` et `idempotent`.
- V2-H11 : dépôt au guichet (spec § 2.6). `POST /pos/outlets/{outlet}/registers/{register}/customers/lookup`
  (téléphone exact → prénom, initiale, téléphone masqué, jeton) puis `POST …/registers/{register}/deposits`
  (`customer_token`, `amount_minor`) : espèces + et écriture « dépôt » au ledger (`LedgerService::counterDeposit`),
  mêmes contrôles que le dépôt en ligne (KYC, limites du joueur, AML). Reçu sans solde.
- V2-H12, 2e partie a : codes de retrait en point de vente (spec § 2.5, G4), `PosWithdrawalCodes`. Code de 10 chiffres
  renvoyé une seule fois, empreinte HMAC-SHA256 (clé `POS_CODE_KEY`, 32 caractères au moins ; sans elle, aucun code
  n'est créé ni lu), valable dans le PDV choisi jusqu'à l'expiration des paramètres PDV. Table `pos_withdrawal_codes`
  rattachée à la transaction du circuit de retrait (`provider = pos`) : montant, joueur et état se lisent sur elle.
  `POST …/registers/{register}/withdrawal-codes/lookup` (`code`) : conditions du retrait (§ 5.1), interrupteur des
  retraits (G3), puis nom complet, date de naissance, type de pièce validé au KYC, montant et validation de l'Admin PDV
  requise ou non. Code faux, d'un autre PDV, expiré, payé ou annulé : même réponse (`withdrawal_code_invalid`), raison
  dans le journal. 5 codes faux en 15 min sur une caisse : saisie bloquée 15 min (`withdrawal_codes_locked`, 429) et
  alerte `pos.withdrawal_codes_locked` dans le journal du PDV. Création du retrait, paiement et remise en
  portefeuille : 1re partie (ci-dessous) et 2e partie b.
- V2-H12, 1re partie (décidée par Benginio le 15/12) : demande du joueur, `PosPlayerWithdrawals`.
  `GET /payments/point-of-sale/outlets` (PDV ouverts) et `POST /payments/withdrawals/point-of-sale` (`outlet_id`,
  `amount_minor`) : montant réservé par `PayoutService::reserve()` (mêmes règles que MonCash et NatCash : KYC, un seul
  retrait en cours, plafond sur 24 h partagé), puis code créé (`PosWithdrawalCodes::issue`), dans une seule transaction.
  Retrait `provider = pos`, jamais envoyé à un prestataire ; ne dépend que de `PAYMENTS_WITHDRAWALS_ENABLED`, pas de
  Plop Plop. Sans middleware `idempotent` (il garderait le code en clair dans `idempotency_keys`). Un compte de PDV est
  refusé deux fois : `EnsurePosAccountScope`, puis le service. Commande `pos:expire-withdrawal-codes` (chaque minute,
  même module coupé) : code expiré sans paiement → `PayoutService::release()`, montant rendu une fois, `cancelled`.
  Pour la 2e partie b : `PayoutService::markPaidAtCounter()` (retrait en attente → payé, audit, joueur prévenu) ; le
  paiement doit vérifier, sous verrou, que le code n'a pas expiré.
- V2-H20 : journal des opérations au guichet pour le Super Admin, `GET /admin/pos/operations` (`pos.view`, lecture
  seule ; filtres PDV, caisse, caissier, type, référence, dates incluses) : opérations réussies seulement, sans clé
  d'idempotence ni empreinte ; les refus restent dans l'Audit Log. Écrans : `frontend/src/admin/pos/` (section
  « Points de vente » de l'administration).
- V2-H21 : journal des opérations du PDV pour son Admin, `GET /pos/outlets/{outlet}/operations` (Admin de ce PDV
  seulement, caissier refusé ; mêmes filtres que H20, partagés par `AdminPosOperationController::filtered`, sans
  `outlet_id` : le PDV est celui de l'URL). Dates des listes (opérations, sessions, audit) : le jour de fin est inclus
  en entier (`Support\DayRange`) ; auparavant, sessions et audit s'arrêtaient à minuit. Écrans de l'Admin PDV :
  `frontend/src/features/pos/admin/` (« Gérer ce point de vente »).

## Paramètres

Lus par `PosSettings::value()` ou `::money()` à chaque usage, jamais copiés dans `config()`. `null` = **non fixé** :
la tâche qui l'utilise applique le comportement prudent de la spec (aucune vente sans compte, pièce exigée pour tout
gain au porteur, validation de tout retrait, pas d'expiration des gains). Une opération enregistre la valeur qu'elle a
utilisée : un changement ne vaut que pour les opérations suivantes.
