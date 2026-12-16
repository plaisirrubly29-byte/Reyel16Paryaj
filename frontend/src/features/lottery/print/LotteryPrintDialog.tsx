import { PrintOfferDialog } from '../../betting/print/TicketPrintDialog';
import type { TicketPlayer } from '../../betting/print/BetTicketDoc';
import type { LotteryTicket } from '../api/lottery';
import { LotteryTicketDoc } from './LotteryTicketDoc';

/**
 * Après une fiche de borlette validée : propose de l'imprimer (même fenêtre que le ticket de pari). Seules les fiches
 * en cours (« pending ») sont proposées. Mode « reprint » (Mes paris) : la feuille porte « Réimprimé le … ».
 */
export function LotteryPrintDialog({ ticket, player, onClose, mode = 'placed' }: {
  ticket: LotteryTicket; player: TicketPlayer; onClose: () => void; mode?: 'placed' | 'reprint';
}) {
  if (ticket.status !== 'pending') return null;
  const reprint = mode === 'reprint';

  return (
    <PrintOfferDialog
      icon={reprint ? 'coupon' : 'check'}
      title={reprint ? 'Réimprimer la fiche' : 'Fiche validée'}
      message={reprint
        ? <>Fiche <span className="mono">{ticket.reference}</span> : la copie portera la date de réimpression.</>
        : <>Voulez-vous imprimer votre fiche <span className="mono">{ticket.reference}</span> ?</>}
      closeLabel={reprint ? 'Annuler' : 'Non merci'}
      items={[{
        id: ticket.id,
        reference: ticket.reference,
        render: (format) => <LotteryTicketDoc format={format} ticket={ticket} player={player} reprintedAt={reprint ? new Date().toISOString() : undefined} />,
      }]}
      onClose={onClose}
    />
  );
}
