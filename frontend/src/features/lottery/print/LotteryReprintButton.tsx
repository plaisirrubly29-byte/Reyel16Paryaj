import { useState } from 'react';
import { Icon } from '../../../shared/components/Icon';
import { useMe } from '../../auth/api/auth';
import type { LotteryTicket } from '../api/lottery';
import { LotteryPrintDialog } from './LotteryPrintDialog';

/**
 * « Réimprimer » sur une fiche de borlette de Mes paris. Seulement une fiche en cours (« pending ») : une fiche gagnante
 * réimprimée après le tirage pourrait servir à tromper. La feuille porte « Réimprimé le … ».
 */
export function LotteryReprintButton({ ticket }: { ticket: LotteryTicket }) {
  const { data: user } = useMe();
  const [open, setOpen] = useState(false);

  if (ticket.status !== 'pending' || !user) return null;

  return (
    <div className="ticket-actions">
      <button type="button" className="btn btn-secondary ticket-reprint" onClick={() => setOpen(true)}>
        <Icon name="coupon" size={16} /><span>Réimprimer</span>
      </button>
      {open && <LotteryPrintDialog mode="reprint" ticket={ticket} player={user} onClose={() => setOpen(false)} />}
    </div>
  );
}
