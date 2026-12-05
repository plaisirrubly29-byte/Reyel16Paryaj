/** Montant saisi en gourdes entières, converti en unité mineure pour l'API (1 HTG = 100). */
export function amountMinor(digits: string): number {
  return digits === '' ? 0 : Number(digits) * 100;
}
