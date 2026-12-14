import { formatMoney } from '../../../shared/format/money';
import { PrintDoc, PrintHeader, PrintRow } from '../../pos/print/PrintSheet';
import { haitiDateTime, type PaperFormat } from '../../pos/print/printing';
import type { BetTicket } from '../api/bets';

/** Joueur imprimé sur le ticket : nom et numéro de compte, jamais le téléphone ni l'email. */
export type TicketPlayer = { id: string; name: string };

/**
 * Ticket de pari imprimé par le joueur : même feuille que les reçus du guichet (logo noir et blanc, 58 mm, 80 mm ou
 * A4). Reprend les données déjà renvoyées par le serveur à la validation : rien n'est recalculé ici. Le compte du
 * joueur fait foi : le papier n'est qu'une copie. reprintedAt : réimpression depuis Mes paris, datée sur la feuille.
 */
export function BetTicketDoc({ format, ticket, player, reprintedAt }: {
  format: PaperFormat; ticket: BetTicket; player: TicketPlayer; reprintedAt?: string;
}) {
  const combined = ticket.selections.length > 1;

  return (
    <PrintDoc format={format}>
      <PrintHeader format={format} title="Ticket de pari" />
      {reprintedAt && <p className="pr-mention">Réimprimé le {haitiDateTime(reprintedAt)}</p>}
      <dl className="pr-rows">
        <PrintRow label="Référence"><span className="pr-mono">{ticket.reference}</span></PrintRow>
        <PrintRow label="Date">{haitiDateTime(ticket.placed_at)}</PrintRow>
        <PrintRow label="Type">{combined ? `Multiple (${ticket.selections.length} sélections)` : 'Simple'}</PrintRow>
        <PrintRow label="Joueur">{player.name} · compte n° {player.id}</PrintRow>
      </dl>
      <ol className="pr-picks">
        {ticket.selections.map((s) => (
          <li key={s.id} className="pr-pick">
            <strong>{s.event.name}</strong>
            <span>{haitiDateTime(s.event.starts_at)}</span>
            <span>{s.market.name}{s.market.line ? ` ${s.market.line}` : ''} : {s.selection.name}</span>
            <span>Cote <strong>{s.odds}</strong></span>
          </li>
        ))}
      </ol>
      <dl className="pr-rows">
        <PrintRow label="Mise">{formatMoney(ticket.stake)}</PrintRow>
        <PrintRow label="Cote totale">{ticket.total_odds}</PrintRow>
        <PrintRow label="Gain possible"><span className="pr-amount">{formatMoney(ticket.potential_payout)}</span></PrintRow>
      </dl>
      <p className="pr-foot">Le ticket fait foi sur le compte du joueur (Mes paris). Ce papier n’est qu’une copie.</p>
    </PrintDoc>
  );
}
