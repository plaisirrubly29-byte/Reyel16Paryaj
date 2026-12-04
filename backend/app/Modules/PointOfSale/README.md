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
  profil d'impression), `pos_staff` (un caissier, un seul PDV) et `pos_register_assignments`. Pas encore de route.
