# Module Notifications (notifications joueur)

**Namespace :** `App\Modules\Notifications`
**Tâche :** V2-E04 (#182) — écrans : #183
**Contrat :** `docs/api/openapi.yaml`, tag `Notifications` (#352)
**Décision :** D-15 (prestataires SMS et e-mail)

## Périmètre

Chaque événement important du joueur crée une notification dans sa **messagerie** (toujours), puis, selon ses choix,
un **e-mail** (et plus tard un **SMS**).

| Partie | Contenu | État |
|---|---|---|
| A | Messagerie, choix des canaux, branchement des événements, e-mail prêt | Fait |
| B | E-mails réellement envoyés (Postmark) | Avec V2-C02 (#152) : configuration seulement |
| C | SMS, pour « retrait versé » et « KYC refusé » (D-15, SE-8) | Avec V2-C01 (#150) |

## Événements

| Type | Déclenché par | Lien |
|---|---|---|
| `ticket_won` | `SettlementService` (premier règlement gagnant) ; `LotterySettlementService` (gain de borlette) | `bet` ou `lottery_ticket` |
| `ticket_corrected` | `SettlementService` : correction de résultat qui change le ticket, ou nouveau règlement après correction | `bet` |
| `deposit_credited` | `PaymentService` : dépôt confirmé par le prestataire | `payment` (référence `pay_…`) |
| `withdrawal_paid` / `withdrawal_failed` | `PayoutService` | `payment` (référence `pay_…`) |
| `kyc_approved` / `kyc_rejected` | `KycService` (le motif d'un refus est repris) | `kyc` |
| `complaint_replied` | Module Complaints (#232) : à brancher quand il sera fusionné | `complaint` |

## Règles

- **La messagerie est toujours active** ; e-mail activé par défaut, SMS désactivé.
- **E-mail** : seulement à une adresse confirmée (`email_verified_at`, V2-C02), en file d'attente, **après** la
  validation de la transaction qui l'a produit (rien ne part si elle est annulée). `NOTIFICATIONS_EMAIL=false` coupe
  tous les e-mails.
- **SMS** : aucun tant que `NOTIFICATIONS_SMS=false` (pas de prestataire) ; ensuite seulement pour `withdrawal_paid` et
  `kyc_rejected`, à un numéro vérifié.
- **Contenu minimal** (D-15 §6) : ni solde ni mot de passe ; le détail est sur la page liée.
- **Une notification ne bloque jamais l'opération** : elle est écrite dans un point de sauvegarde de la transaction
  appelante ; une erreur est journalisée (`notifications.send_failed`) et le règlement ou le paiement continue.
- **Conservation** : `NOTIFICATIONS_RETENTION_DAYS` (90 jours), puis suppression par `model:prune` (chaque jour).

## Tables

- `player_notifications` : joueur, type, titre, texte, lien (`link_type`, `link_id`), `read_at`, `created_at`.
- `notification_preferences` : une ligne par joueur et par type **seulement s'il a changé un réglage** (`email`,
  `sms`) ; sinon, valeurs par défaut de `NotificationType`.

## Routes (joueur connecté)

`GET /me/notifications` (`?unread=true`), `GET /me/notifications/unread-count`, `POST /me/notifications/{id}/read`,
`POST /me/notifications/read-all`, `GET` et `PUT /me/notification-preferences`.
