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
 * Mise en page serrée (essai sur terminal Q1 du 15/12) : plusieurs informations par ligne, texte plus petit, pour
 * économiser le papier du rouleau.
 */
export function BetTicketDoc({ format, ticket, player, reprintedAt }: {
  format: PaperFormat; ticket: BetTicket; player: TicketPlayer; reprintedAt?: string;
}) {
  const combined = ticket.selections.length > 1;

  return (
    <PrintDoc format={format}>
      <div className="pr-ticket">
        <PrintHeader format={format} title="Ticket de pari" />
        {reprintedAt && <p className="pr-mention">Réimprimé le {haitiDateTime(reprintedAt)}</p>}
        <dl className="pr-rows">
          <PrintRow label="Référence"><span className="pr-mono">{ticket.reference}</span></PrintRow>
        </dl>
        <p className="pr-line">
          <span>{haitiDateTime(ticket.placed_at)}</span>
          <span>{combined ? `Multiple (${ticket.selections.length} sélections)` : 'Simple'}</span>
        </p>
        <p className="pr-line">{player.name} · compte n° {player.id}</p>
        <ol className="pr-picks">
          {ticket.selections.map((s) => (
            <li key={s.id} className="pr-pick">
              <strong>{s.event.name}</strong>
              <span>{s.market.name}{s.market.line ? ` ${s.market.line}` : ''} : {s.selection.name}</span>
              <span className="pr-line">
                <span>{haitiDateTime(s.event.starts_at)}</span>
                <span>Cote <strong>{s.odds}</strong></span>
              </span>
            </li>
          ))}
        </ol>
        <p className="pr-line">
          <span>Mise <strong>{formatMoney(ticket.stake)}</strong></span>
          <span>Cote totale <strong>{ticket.total_odds}</strong></span>
        </p>
        <dl className="pr-rows">
          <PrintRow label="Gain possible"><span className="pr-amount">{formatMoney(ticket.potential_payout)}</span></PrintRow>
        </dl>
        <p className="pr-foot">Le ticket fait foi sur le compte du joueur (Mes paris). Ce papier n’est qu’une copie.</p>
      </div>
    </PrintDoc>
  );
}
