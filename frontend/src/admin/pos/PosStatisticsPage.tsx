import { Link } from 'react-router-dom';
import { Spinner } from '../../shared/components/Spinner';
import { PosPeriodPicker } from '../../features/pos/components/PosPeriodPicker';
import { PosStatAmount, PosStatRange, PosStatTotalsTable } from '../../features/pos/components/PosStatsBlocks';
import { statCount } from '../../features/pos/components/posStats';
import { usePosPeriod } from '../../features/pos/components/usePosPeriod';
import { PageHeader } from '../components/PageHeader';
import { PosExportButton } from '../../features/pos/components/PosExportButton';
import { exportPosStatistics, usePosStatistics } from './api';
import { OutletStatusBadge, PosAdminNav, PosErrorState } from './components';

/**
 * Statistiques de tous les points de vente (V2-H19, 1re partie b, spec § 9), pour le Super Admin et les rôles qui
 * voient les PDV (pos.view, vérifié par le serveur). Opérations réussies par catégorie, refus et écarts à part, une
 * ligne par PDV ; journées d'Haïti, aujourd'hui par défaut (décidé le 09/12).
 */
export function PosStatisticsPage() {
  const [period, setPeriod] = usePosPeriod();
  const stats = usePosStatistics(period);
  const data = stats.data;

  return (
    <section className="admin-page">
      <PageHeader
        title="Statistiques des points de vente"
        subtitle="Opérations réussies au guichet, par catégorie. Les opérations refusées et les écarts de caisse sont comptés à part."
      />
      <PosAdminNav />
      <div className="admin-card stack">
        <div className="pos-stat-toolbar">
          <PosPeriodPicker key={period.period} value={period} onChange={setPeriod} />
          <PosExportButton onExport={() => exportPosStatistics(period)} />
        </div>
        {stats.isPending && <Spinner />}
        {stats.error && <PosErrorState error={stats.error} onRetry={() => stats.refetch()} list />}
        {data && (
          <>
            <PosStatRange period={data.period} />
            <dl className="pos-stat-cards">
              <div><dt>PDV ouverts</dt><dd>{data.park.outlets.active}</dd></div>
              <div><dt>PDV suspendus</dt><dd>{data.park.outlets.suspended}</dd></div>
              <div><dt>PDV pas encore ouverts</dt><dd>{data.park.outlets.inactive}</dd></div>
              <div><dt>PDV fermés</dt><dd>{data.park.outlets.closed}</dd></div>
              <div><dt>Caisses actives</dt><dd>{data.park.registers.active}</dd></div>
              <div><dt>Caisses bloquées</dt><dd>{data.park.registers.blocked}</dd></div>
              <div><dt>Caissiers actifs</dt><dd>{data.park.cashiers.active} <span className="muted">/ {data.park.cashiers.total}</span></dd></div>
              <div><dt>Opérations refusées</dt><dd>{data.refused}</dd></div>
              <div><dt>Écarts de caisse</dt><dd>{data.discrepancies}</dd></div>
            </dl>
            <PosStatTotalsTable totals={data.totals} caption="Opérations réussies au guichet, tous les PDV" />
            <table className="pos-stat-table">
              <caption>Par point de vente</caption>
              <thead>
                <tr>
                  <th scope="col">Point de vente</th><th scope="col">État</th><th scope="col">Dépôts</th>
                  <th scope="col">Montant des dépôts</th><th scope="col">Refus</th><th scope="col">Écarts</th>
                </tr>
              </thead>
              <tbody>
                {data.rows.map((r) => (
                  <tr key={r.outlet.id}>
                    <th scope="row"><Link to={`/admin/pos/outlets/${r.outlet.id}`}>{r.outlet.code}</Link> <span className="muted">{r.outlet.name}</span></th>
                    <td><OutletStatusBadge status={r.outlet.status} /></td>
                    <td>{statCount(r.totals.deposit)}</td>
                    <td><PosStatAmount entries={r.totals.deposit} /></td>
                    <td>{r.refused}</td>
                    <td>{r.discrepancies}</td>
                  </tr>
                ))}
              </tbody>
            </table>
            {data.rows.length === 0 && <p className="muted">Aucun point de vente pour le moment.</p>}
          </>
        )}
      </div>
    </section>
  );
}
