import { formatMoney } from '../../../shared/format/money';
import type { PosStatCategory, PosStatPeriod, PosStatTotals } from '../admin/api';
import { POS_STAT_CATEGORIES, statCount } from './posStats';
import './stats.css';

const localDate = (d: string) => new Date(`${d}T12:00:00`).toLocaleDateString('fr-FR');

/** « le 10/12/2026 » ou « du 04/12/2026 au 10/12/2026 », journées d'Haïti. */
export function PosStatRange({ period }: { period: PosStatPeriod }) {
  const range = period.from === period.to ? `le ${localDate(period.from)}` : `du ${localDate(period.from)} au ${localDate(period.to)}`;
  return <p className="dash-range">Période {range} <span className="muted">(heure d’Haïti)</span></p>;
}

/** Montant d'une catégorie : une ligne par devise ; « 0 » dans la devise du module quand rien n'a été fait. */
export function PosStatAmount({ entries, currency = 'HTG' }: { entries: PosStatTotals[PosStatCategory]; currency?: string }) {
  if (entries.length === 0) return <>{formatMoney({ minor: 0, currency })}</>;
  return <>{entries.map((e) => <span key={e.currency} className="pos-stat-amount">{formatMoney({ minor: e.amount_minor, currency: e.currency })}</span>)}</>;
}

/** Tableau des catégories de la période : nombre d'opérations réussies et montant. */
export function PosStatTotalsTable({ totals, caption }: { totals: PosStatTotals; caption: string }) {
  return (
    <table className="pos-stat-table">
      <caption>{caption}</caption>
      <thead><tr><th scope="col">Catégorie</th><th scope="col">Opérations</th><th scope="col">Montant</th></tr></thead>
      <tbody>
        {POS_STAT_CATEGORIES.map((c) => (
          <tr key={c.key}>
            <th scope="row">{c.label}</th>
            <td>{statCount(totals[c.key])}</td>
            <td><PosStatAmount entries={totals[c.key]} /></td>
          </tr>
        ))}
      </tbody>
    </table>
  );
}
