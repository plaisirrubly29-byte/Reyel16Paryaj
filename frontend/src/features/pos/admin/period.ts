const DATE = /^\d{4}-\d{2}-\d{2}$/;

/** Période envoyée au serveur : dates complètes seulement, et pas de fin avant le début (sinon 422). */
export function validPeriod(from: string, to: string): { from?: string; to?: string } {
  const f = DATE.test(from) ? from : undefined;
  const t = DATE.test(to) ? to : undefined;
  if (f && t && t < f) return { from: f };
  return { from: f, to: t };
}
