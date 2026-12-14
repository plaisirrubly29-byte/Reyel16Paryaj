import { useState } from 'react';
import { Icon } from '../../../shared/components/Icon';
import { useMe } from '../../auth/api/auth';
import type { BetTicket } from '../api/bets';
import { TicketPrintDialog } from './TicketPrintDialog';

/**
 * « Réimprimer » sur un ticket de Mes paris. Seulement un ticket validé et pas encore réglé (« pending ») : un ticket
 * gagnant réimprimé après le match pourrait servir à tromper. La feuille porte « Réimprimé le … ».
 */
export function ReprintButton({ ticket }: { ticket: BetTicket }) {
  const { data: user } = useMe();
  const [open, setOpen] = useState(false);

  if (ticket.status !== 'pending' || !user) return null;

  return (
    <>
      <button type="button" className="btn btn-secondary ticket-reprint" onClick={() => setOpen(true)}>
        <Icon name="coupon" size={16} /><span>Réimprimer</span>
      </button>
      {open && <TicketPrintDialog mode="reprint" tickets={[ticket]} player={user} onClose={() => setOpen(false)} />}
    </>
  );
}
