import type { PosStatCategory, PosStatTotals } from '../admin/api';

/** Catégories distinctes (spec § 9) : une mise n'est jamais un dépôt, un gain payé n'est jamais un retrait. */
export const POS_STAT_CATEGORIES: { key: PosStatCategory; label: string }[] = [
  { key: 'deposit', label: 'Dépôts' },
  { key: 'withdrawal', label: 'Retraits' },
  { key: 'bet', label: 'Mises' },
  { key: 'payout', label: 'Gains payés' },
  { key: 'cancel', label: 'Annulations' },
];

/** Nombre d'opérations d'une catégorie, toutes devises. */
export const statCount = (entries: PosStatTotals[PosStatCategory]) => entries.reduce((n, e) => n + e.count, 0);
