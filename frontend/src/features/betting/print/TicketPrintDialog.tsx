import { useEffect, useId, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { Button } from '../../../shared/components/Button';
import { Icon, type IconName } from '../../../shared/components/Icon';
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

/** Une feuille à proposer : sa référence (libellé du bouton) et son rendu au papier choisi. */
export type PrintItem = { id: string; reference: string; render: (format: PaperFormat) => ReactNode };

/**
 * Fenêtre au milieu de l'écran qui propose d'imprimer une ou plusieurs feuilles (ticket de pari, fiche de borlette) :
 * papier retenu dans le navigateur (58 mm par défaut), un bouton par feuille (une feuille par bouton), fermeture par
 * le bouton ou Échap. Impression faite par le navigateur : rien n'est envoyé au serveur.
 */
export function PrintOfferDialog({ items, title, message, icon, closeLabel, onClose }: {
  items: PrintItem[]; title: string; message: ReactNode; icon: IconName; closeLabel: string; onClose: () => void;
}) {
  const titleId = useId();
  const paperId = useId();
  const [paper, setPaper] = useState<PaperFormat>(savedPaper);

  useEffect(() => {
    const close = (e: KeyboardEvent) => e.key === 'Escape' && onClose();
    window.addEventListener('keydown', close);
    return () => window.removeEventListener('keydown', close);
  }, [onClose]);

  function choose(value: PaperFormat) {
    setPaper(value);
    try {
      window.localStorage.setItem(PAPER_KEY, value);
    } catch {
      // Stockage indisponible (navigation privée) : le choix vaut pour cette fenêtre seulement.
    }
  }

  const single = items.length === 1;

  // Portail dans <body> : la fenêtre reste centrée sur l'écran, hors du coupon ou de la fiche.
  return createPortal(
    <div className="ticket-print-backdrop">
      <div className="ticket-print" role="dialog" aria-modal="true" aria-labelledby={titleId}>
        <span className="ticket-print-icon" aria-hidden="true"><Icon name={icon} size={26} /></span>
        <h2 id={titleId}>{title}</h2>
        <p className="muted">{message}</p>
        <label className="ticket-print-paper" htmlFor={paperId}>
          <span>Papier</span>
          <select id={paperId} value={paper} onChange={(e) => choose(e.target.value as PaperFormat)}>
            {PAPERS.map((p) => <option key={p.value} value={p.value}>{p.label}</option>)}
          </select>
        </label>
        <div className="ticket-print-actions">
          {items.map((item) => (
            <PrintButton
              key={item.id}
              label={single ? 'Imprimer' : `Imprimer ${item.reference}`}
              format={paper}
              block={!single}
              render={() => item.render(paper)}
            />
          ))}
          <Button variant="ghost" onClick={onClose}>{closeLabel}</Button>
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

/**
 * Après un pari validé : propose d'imprimer le ticket. Seuls les tickets acceptés (« pending ») sont proposés : un pari
 * en direct encore en attente ou refusé ne s'imprime pas. Une feuille par ticket, au format retenu.
 * Mode « reprint » (Mes paris) : même fenêtre pour réimprimer, la feuille porte « Réimprimé le … ».
 */
export function TicketPrintDialog({ tickets, player, onClose, mode = 'placed' }: {
  tickets: BetTicket[]; player: TicketPlayer; onClose: () => void; mode?: 'placed' | 'reprint';
}) {
  const printable = tickets.filter((t) => t.status === 'pending');
  if (printable.length === 0) return null;

  const single = printable.length === 1;
  const reprint = mode === 'reprint';

  return (
    <PrintOfferDialog
      icon={reprint ? 'coupon' : 'check'}
      title={reprint ? 'Réimprimer le ticket' : single ? 'Pari validé' : `${printable.length} paris validés`}
      message={reprint
        ? <>Ticket <span className="mono">{printable[0].reference}</span> : la copie portera la date de réimpression.</>
        : single
          ? <>Voulez-vous imprimer votre ticket <span className="mono">{printable[0].reference}</span> ?</>
          : 'Voulez-vous imprimer vos tickets ? Une feuille par ticket.'}
      closeLabel={reprint ? 'Annuler' : single ? 'Non merci' : 'Fermer'}
      items={printable.map((t) => ({
        id: t.id,
        reference: t.reference,
        render: (format) => <BetTicketDoc format={format} ticket={t} player={player} reprintedAt={reprint ? new Date().toISOString() : undefined} />,
      }))}
      onClose={onClose}
    />
  );
}
