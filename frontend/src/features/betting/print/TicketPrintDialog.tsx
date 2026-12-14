import { useEffect, useId, useState } from 'react';
import { createPortal } from 'react-dom';
import { Button } from '../../../shared/components/Button';
import { Icon } from '../../../shared/components/Icon';
import { PrintButton } from '../../pos/print/PrintSheet';
import type { PaperFormat } from '../../pos/print/printing';
import type { BetTicket } from '../api/bets';
import { BetTicketDoc, type TicketPlayer } from './BetTicketDoc';
import './ticket-print.css';

/** Papier choisi par le joueur, retenu dans le navigateur. 58 mm par défaut (petite imprimante thermique). */
export const PAPER_KEY = 'reyel16.ticket-paper';
const DEFAULT_PAPER: PaperFormat = '58mm';
const PAPERS: { value: PaperFormat; label: string }[] = [
  { value: '58mm', label: '58 mm (petite imprimante thermique)' },
  { value: '80mm', label: '80 mm (imprimante thermique)' },
  { value: 'a4', label: 'A4 (imprimante de bureau)' },
];

function savedPaper(): PaperFormat {
  try {
    const saved = window.localStorage.getItem(PAPER_KEY);
    return PAPERS.some((p) => p.value === saved) ? (saved as PaperFormat) : DEFAULT_PAPER;
  } catch {
    return DEFAULT_PAPER;
  }
}

/**
 * Après un pari validé : fenêtre au milieu de l'écran qui propose d'imprimer le ticket. Seuls les tickets acceptés
 * (« pending ») sont proposés : un pari en direct encore en attente ou refusé ne s'imprime pas. Une feuille par
 * ticket (un bouton par ticket), au format retenu. Impression faite par le navigateur : rien n'est envoyé au serveur.
 * Mode « reprint » (Mes paris) : même fenêtre pour réimprimer, la feuille porte « Réimprimé le … ».
 */
export function TicketPrintDialog({ tickets, player, onClose, mode = 'placed' }: {
  tickets: BetTicket[]; player: TicketPlayer; onClose: () => void; mode?: 'placed' | 'reprint';
}) {
  const titleId = useId();
  const paperId = useId();
  const [paper, setPaper] = useState<PaperFormat>(savedPaper);
  const printable = tickets.filter((t) => t.status === 'pending');

  useEffect(() => {
    const close = (e: KeyboardEvent) => e.key === 'Escape' && onClose();
    window.addEventListener('keydown', close);
    return () => window.removeEventListener('keydown', close);
  }, [onClose]);

  if (printable.length === 0) return null;

  function choose(value: PaperFormat) {
    setPaper(value);
    try {
      window.localStorage.setItem(PAPER_KEY, value);
    } catch {
      // Stockage indisponible (navigation privée) : le choix vaut pour cette fenêtre seulement.
    }
  }

  const single = printable.length === 1;
  const reprint = mode === 'reprint';

  // Portail dans <body> : la fenêtre reste centrée sur l'écran, hors du coupon.
  return createPortal(
    <div className="ticket-print-backdrop">
      <div className="ticket-print" role="dialog" aria-modal="true" aria-labelledby={titleId}>
        <span className="ticket-print-icon" aria-hidden="true"><Icon name={reprint ? 'coupon' : 'check'} size={26} /></span>
        <h2 id={titleId}>{reprint ? 'Réimprimer le ticket' : single ? 'Pari validé' : `${printable.length} paris validés`}</h2>
        <p className="muted">
          {reprint
            ? <>Ticket <span className="mono">{printable[0].reference}</span> : la copie portera la date de réimpression.</>
            : single
              ? <>Voulez-vous imprimer votre ticket <span className="mono">{printable[0].reference}</span> ?</>
              : 'Voulez-vous imprimer vos tickets ? Une feuille par ticket.'}
        </p>
        <label className="ticket-print-paper" htmlFor={paperId}>
          <span>Papier</span>
          <select id={paperId} value={paper} onChange={(e) => choose(e.target.value as PaperFormat)}>
            {PAPERS.map((p) => <option key={p.value} value={p.value}>{p.label}</option>)}
          </select>
        </label>
        <div className="ticket-print-actions">
          {printable.map((t) => (
            <PrintButton
              key={t.id}
              label={single ? 'Imprimer' : `Imprimer ${t.reference}`}
              format={paper}
              block={!single}
              render={() => <BetTicketDoc format={paper} ticket={t} player={player} reprintedAt={reprint ? new Date().toISOString() : undefined} />}
            />
          ))}
          <Button variant="ghost" onClick={onClose}>{reprint ? 'Annuler' : single ? 'Non merci' : 'Fermer'}</Button>
        </div>
        <p className="muted small">
          Dans la fenêtre d’impression, choisissez votre imprimante et décochez « En-têtes et pieds de page » si l’option
          apparaît.
        </p>
      </div>
    </div>,
    document.body,
  );
}
