import { formatMoney } from '../../../shared/format/money';
import { PrintDoc, PrintHeader, PrintRow } from '../../pos/print/PrintSheet';
import { haitiDateTime, type PaperFormat } from '../../pos/print/printing';
import type { TicketPlayer } from '../../betting/print/BetTicketDoc';
import '../../betting/print/ticket-print.css';
import type { LotteryTicket } from '../api/lottery';
import { formatResultDate } from '../format';
import { gameName, playLabel } from '../games';

/**
 * Fiche de borlette imprimée par le joueur : même feuille serrée que le ticket de pari (logo noir et blanc, 58 mm,
 * 80 mm ou A4). Chaque ligne avec sa mise et son gain maximal, puis la mise totale et le gain maximal de la fiche.
 * Reprend les données renvoyées par le serveur : rien n'est recalculé ici. Le compte du joueur fait foi.
 */
export function LotteryTicketDoc({ format, ticket, player, reprintedAt }: {
  format: PaperFormat; ticket: LotteryTicket; player: TicketPlayer; reprintedAt?: string;
}) {
  return (
    <PrintDoc format={format}>
      <div className="pr-ticket">
        <PrintHeader format={format} title="Fiche de borlette" />
        {reprintedAt && <p className="pr-mention">Réimprimé le {haitiDateTime(reprintedAt)}</p>}
        <dl className="pr-rows">
          <PrintRow label="Référence"><span className="pr-mono">{ticket.reference}</span></PrintRow>
        </dl>
        <p className="pr-line">
          <span>{haitiDateTime(ticket.placed_at)}</span>
          <span>{ticket.draw.name}</span>
        </p>
        <p className="pr-line">Tirage du {formatResultDate(ticket.draw.date)}</p>
        <p className="pr-line">{player.name} · compte n° {player.id}</p>
        <ol className="pr-picks">
          {ticket.plays.map((play, i) => (
            <li key={i} className="pr-pick">
              <span className="pr-line">
                <strong>{gameName(play.game)} {playLabel(play)}</strong>
                <span>{formatMoney(play.stake)}</span>
              </span>
              <span className="pr-gain">Gain max. {formatMoney(play.max_payout)}</span>
            </li>
          ))}
        </ol>
        <p className="pr-line">
          <span>Mise totale</span>
          <strong>{formatMoney(ticket.stake)}</strong>
        </p>
        <dl className="pr-rows">
          <PrintRow label="Gain maximal"><span className="pr-amount">{formatMoney(ticket.max_payout)}</span></PrintRow>
        </dl>
        <p className="pr-foot">La fiche fait foi sur le compte du joueur (Mes paris). Ce papier n’est qu’une copie.</p>
      </div>
    </PrintDoc>
  );
}
