import { ErrorAlert } from '../../../shared/components/ErrorAlert';
import { Spinner } from '../../../shared/components/Spinner';
import { PosPeriodPicker } from '../components/PosPeriodPicker';
import { usePosPeriod } from '../components/usePosPeriod';
import { PosStatAmount, PosStatRange, PosStatTotalsTable } from '../components/PosStatsBlocks';
import { statCount } from '../components/posStats';
import { PosExportButton } from '../components/PosExportButton';
import { exportOutletStatistics, useOutletStatistics } from './api';
import { useManagedOutlet } from './useManagedOutlet';

/**
 * Statistiques du PDV pour son Admin (V2-H19, spec § 9) : opérations réussies par catégorie, refus et écarts à part,
 * une ligne par caisse. Calculées par le serveur, journées d'Haïti.
 */
export function PosManageStatsPage() {
  const outlet = useManagedOutlet();
  const [period, setPeriod] = usePosPeriod();
  const stats = useOutletStatistics(outlet.id, period);

  return (
    <div className="stack">
      <div className="pos-stat-toolbar">
        <PosPeriodPicker key={period.period} value={period} onChange={setPeriod} />
        <PosExportButton onExport={() => exportOutletStatistics(outlet.id, period)} />
      </div>
      {stats.isPending && <Spinner />}
      {stats.isError && <ErrorAlert error={stats.error} onRetry={() => stats.refetch()} />}
      {stats.data && (
        <>
          <PosStatRange period={stats.data.period} />
          <dl className="pos-stat-cards">
            <div><dt>Caisses actives</dt><dd>{stats.data.park.registers.active}</dd></div>
            <div><dt>Caisses bloquées</dt><dd>{stats.data.park.registers.blocked}</dd></div>
            <div><dt>Caissiers actifs</dt><dd>{stats.data.park.cashiers.active} <span className="muted">/ {stats.data.park.cashiers.total}</span></dd></div>
            <div><dt>Opérations refusées</dt><dd>{stats.data.refused}</dd></div>
            <div><dt>Écarts de caisse</dt><dd>{stats.data.discrepancies}</dd></div>
          </dl>
          <PosStatTotalsTable totals={stats.data.totals} caption="Opérations réussies au guichet" />
          <table className="pos-stat-table">
            <caption>Par caisse</caption>
            <thead>
              <tr>
                <th scope="col">Caisse</th><th scope="col">Dépôts</th><th scope="col">Montant des dépôts</th>
                <th scope="col">Refus</th><th scope="col">Écarts</th>
              </tr>
            </thead>
            <tbody>
              {stats.data.rows.map((r) => (
                <tr key={r.register.id}>
                  <th scope="row">{r.register.code} <span className="muted">{r.register.name}</span></th>
                  <td>{statCount(r.totals.deposit)}</td>
                  <td><PosStatAmount entries={r.totals.deposit} /></td>
                  <td>{r.refused}</td>
                  <td>{r.discrepancies}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </>
      )}
    </div>
  );
}
