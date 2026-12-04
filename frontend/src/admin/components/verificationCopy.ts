import type { AdminTicketDetail, VerificationCopyFormat, VerificationCopyTicket } from '../api/tickets';

/** Dernier papier choisi, gardé dans ce navigateur et proposé à l'ouverture suivante. */
export const FORMAT_STORAGE_KEY = 'r16p.admin.verificationCopyFormat';

/** Mention imprimée sur chaque copie de vérification. */
export const NOT_CASHABLE = 'COPIE DE VÉRIFICATION — NON ENCAISSABLE';

export const FORMAT_LABELS: Record<VerificationCopyFormat, string> = {
  a4: 'A4 (imprimante de bureau)',
  '80mm': '80 mm (imprimante thermique)',
  '58mm': '58 mm (terminal POS)',
};

/** Numéro de compte masqué, identique à celui du serveur (TicketVerificationCopyResource::maskedAccount). */
export const maskedAccount = (userId: string) => `••••${userId.padStart(4, '0').slice(-4)}`;

/** Aperçu avant impression : mêmes champs que la copie renvoyée par le serveur, construits depuis le détail du ticket. */
export function copyTicketFromDetail(t: AdminTicketDetail): VerificationCopyTicket {
  return {
    reference: t.reference,
    type: t.type,
    status: t.status,
    live: false,
    placed_at: t.placed_at,
    settled_at: t.settled_at,
    stake: t.stake,
    total_odds: t.total_odds,
    potential_payout: t.potential_payout,
    payout: t.payout,
    rules_version: t.rules_version,
    player: { name: t.user.name, account: maskedAccount(t.user.id) },
    selections: t.selections.map((s) => ({
      event: { name: s.event.name, starts_at: s.event.starts_at },
      market: { name: s.market.name, line: s.market.line },
      selection: { label: s.selection.label, name: s.selection.name },
      odds: s.odds,
      status: s.status,
    })),
    counter_payment: null,
  };
}
