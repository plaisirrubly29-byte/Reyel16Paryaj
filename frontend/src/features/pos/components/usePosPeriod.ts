import { useSearchParams } from 'react-router-dom';
import type { PeriodPreset, PeriodQuery } from '../../../admin/api/dashboard';

/** Mêmes périodes et mêmes libellés que le tableau de bord de l'administration (journées d'Haïti, côté serveur). */
export const POS_PERIODS: { value: PeriodPreset; label: string }[] = [
  { value: 'today', label: 'Aujourd’hui' },
  { value: 'yesterday', label: 'Hier' },
  { value: '7d', label: '7 jours' },
  { value: '30d', label: '30 jours' },
  { value: 'month', label: 'Ce mois' },
  { value: 'last_month', label: 'Mois dernier' },
  { value: 'custom', label: 'Personnalisée' },
];

const DATE = /^\d{4}-\d{2}-\d{2}$/;

/** Période lue dans l'adresse (lien partageable) ; aujourd'hui par défaut, la question la plus fréquente au guichet. */
export function usePosPeriod(): [PeriodQuery, (next: PeriodQuery) => void] {
  const [params, setParams] = useSearchParams();
  const raw = params.get('period');
  const preset = POS_PERIODS.some((p) => p.value === raw) ? (raw as PeriodPreset) : 'today';
  const from = DATE.test(params.get('from') ?? '') ? params.get('from')! : undefined;
  const to = DATE.test(params.get('to') ?? '') ? params.get('to')! : undefined;
  const period: PeriodQuery = preset === 'custom' && from && to ? { period: 'custom', from, to } : { period: preset === 'custom' ? 'today' : preset };

  function setPeriod(next: PeriodQuery) {
    const p = new URLSearchParams();
    p.set('period', next.period);
    if (next.period === 'custom' && next.from && next.to) { p.set('from', next.from); p.set('to', next.to); }
    setParams(p, { replace: true });
  }

  return [period, setPeriod];
}
