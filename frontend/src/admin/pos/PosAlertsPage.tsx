import { Link } from 'react-router-dom';
import { Alert } from '../../shared/components/Alert';
import { Spinner } from '../../shared/components/Spinner';
import { formatMoney } from '../../shared/format/money';
import { dateTime } from '../api/events';
import { PageHeader } from '../components/PageHeader';
import { usePosAlertsGlobal, type GlobalPosAlerts } from './api';
import { OutletStatusBadge, PosAdminNav, PosErrorState } from './components';

const time = (iso: string) => new Date(iso).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });

/**
 * Alertes de tous les PDV (spec § 2.4, § 2.5 et § 8, décidé le 10/12), pour le Super Admin et les rôles qui voient les
 * PDV : les PDV qui ont au moins une alerte, les plus chargés d'abord. Lecture seule : c'est l'Admin du PDV qui agit
 * depuis ses alertes. Jamais l'identité des clients.
 */
export function PosAlertsPage() {
  const alerts = usePosAlertsGlobal();
  const data = alerts.data;

  return (
    <section className="admin-page">
      <PageHeader
        title="Alertes des points de vente"
        subtitle="Ce qui demande de l’attention dans chaque point de vente. Lecture seule : l’Admin du point de vente agit depuis ses propres alertes."
      />
      <PosAdminNav />
      <div className="admin-card stack">
        {alerts.isPending && <Spinner />}
        {alerts.error && <PosErrorState error={alerts.error} onRetry={() => alerts.refetch()} list />}
        {data && (
          <>
            <p className="muted">
              Retraits à valider, saisie des codes bloquée, écarts de caisse des {data.meta.days} derniers jours et sessions
              ouvertes depuis plus de {data.meta.stale_session_hours} heures.
            </p>
            {data.data.length === 0 && <Alert tone="success" title="Rien à signaler">Aucune alerte dans les points de vente.</Alert>}
            {data.data.map((row) => <OutletAlerts key={row.outlet.id} row={row} />)}
          </>
        )}
      </div>
    </section>
  );
}

function OutletAlerts({ row }: { row: GlobalPosAlerts['data'][number] }) {
  const { outlet, alerts } = row;
  const activeLocks = alerts.code_locks.filter((l) => l.active);

  return (
    <section className="stack" aria-label={`Alertes de ${outlet.code}`}>
      <h2>
        <Link to={`/admin/pos/outlets/${outlet.id}`}>{outlet.code}</Link> <span className="muted">{outlet.name}</span>{' '}
        <OutletStatusBadge status={outlet.status} />{' '}
        <span className="pos-count" aria-label={`${row.count} à surveiller`}>{row.count}</span>
      </h2>
      <ul className="pos-alerts-list">
        {alerts.withdrawal_approvals.map((a) => (
          <li key={`a-${a.id}`}>
            <strong>Retrait à valider</strong>
            <span>{formatMoney({ minor: a.amount_minor, currency: a.currency })} · caisse {a.register.code} · demandé par {a.requested_by.name} à {time(a.requested_at)}</span>
          </li>
        ))}
        {activeLocks.map((l) => (
          <li key={`l-${l.id}`}>
            <strong>Codes de retrait bloqués</strong>
            <span>Caisse {l.register.code} · jusqu’à {time(l.until)}{l.locked_by.name ? ` · codes saisis par ${l.locked_by.name}` : ''}</span>
          </li>
        ))}
        {alerts.stale_sessions.map((s) => (
          <li key={`s-${s.session_id}`}>
            <strong>Session laissée ouverte</strong>
            <span>Caisse {s.register.code} · {s.cashier.name} · depuis {s.hours_open} h</span>
            <Link to={`/admin/pos/sessions/${s.session_id}`}>Voir la session</Link>
          </li>
        ))}
        {alerts.discrepancies.map((d) => (
          <li key={`d-${d.session_id}-${d.moment}`}>
            <strong>Écart de caisse</strong>
            <span>
              Caisse {d.register.code} · {d.moment === 'closing' ? 'à la fermeture' : 'à l’ouverture'} · {d.cashier.name} · {dateTime(d.at)} ·{' '}
              <span className="text-danger">{formatMoney({ minor: d.difference_minor, currency: d.currency })}</span>
            </span>
            <Link to={`/admin/pos/sessions/${d.session_id}`}>Voir la session</Link>
          </li>
        ))}
      </ul>
    </section>
  );
}
