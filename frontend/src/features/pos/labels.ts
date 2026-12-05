import type { PosOperation } from './api/pos';

export const OPERATION_LABELS: Record<PosOperation, string> = {
  deposit: 'Dépôt',
  withdrawal: 'Retrait',
  bet: 'Pari',
  payout: 'Paiement des gains',
  cancel: 'Annulation',
  view: 'Consultation',
};
