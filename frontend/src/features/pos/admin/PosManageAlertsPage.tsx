import { Link } from 'react-router-dom';
import { dateTime } from '../../../admin/api/events';
import { Alert } from '../../../shared/components/Alert';
import { ErrorAlert } from '../../../shared/components/ErrorAlert';
import { Spinner } from '../../../shared/components/Spinner';
import { formatMoney } from '../../../shared/format/money';
import { useOutletAlerts } from './api';
import { useManagedOutlet } from './useManagedOutlet';

const time = (iso: string) => new Date(iso).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });

/**
 * Alertes de l'Admin du PDV (spec § 2.5 et § 8) : saisie des codes de retrait bloquée, écarts de caisse, sessions
 * laissées ouvertes. Calculées par le serveur à partir du journal et des sessions ; rien à effacer ici : une alerte
 * reste visible pendant sa période. Les notifications viendront avec V2-E04.
 */
export function PosManageAlertsPage() {
  const outlet = useManagedOutlet();
  const alerts = useOutletAlerts(outlet.id);
  const base = `/pos/outlets/${outlet.id}/manage`;

  if (alerts.isPending) return <Spinner />;
  if (alerts.isError) return <ErrorAlert error={alerts.error} onRetry={() => alerts.refetch()} />;

  const { data, meta } = alerts.data;
  const nothing = data.code_locks.length === 0 && data.discrepancies.length === 0 && data.stale_sessions.length === 0;

  return (
    <div className="stack">
      <p className="muted">
        À surveiller dans ce point de vente : les {meta.days} derniers jours, et les sessions ouvertes depuis plus de{' '}
        {meta.stale_session_hours} heures.
      </p>

      {nothing && <Alert tone="success" title="Rien à signaler">Aucune alerte pour le moment.</Alert>}

      {data.stale_sessions.length > 0 && (
        <section className="stack" aria-label="Sessions laissées ouvertes">
          <h2>Sessions laissées ouvertes</h2>
          <ul className="pos-alerts-list">
            {data.stale_sessions.map((s) => (
              <li key={s.session_id}>
                <strong>Caisse {s.register.code}</strong>
                <span>{s.cashier.name} · ouverte depuis {s.hours_open} h ({dateTime(s.opened_at)})</span>
                <Link to={`${base}/sessions/${s.session_id}`}>Voir la session (fermeture forcée possible)</Link>
              </li>
            ))}
          </ul>
        </section>
      )}

      {data.code_locks.length > 0 && (
        <section className="stack" aria-label="Codes de retrait bloqués">
          <h2>Codes de retrait bloqués</h2>
          <p className="muted">Trop de codes faux saisis à la même caisse : la saisie y est bloquée un moment.</p>
          <ul className="pos-alerts-list">
            {data.code_locks.map((l) => (
              <li key={l.id}>
                <strong>Caisse {l.register.code}</strong>
                <span>bloquée le {dateTime(l.locked_at)}</span>
                {l.active
                  ? <span className="pos-tag is-off">Encore bloquée jusqu’à {time(l.until)}</span>
                  : <span className="pos-tag is-ok">Débloquée à {time(l.until)}</span>}
                <Link to={`${base}/audit`}>Voir le journal</Link>
              </li>
            ))}
          </ul>
        </section>
      )}

      {data.discrepancies.length > 0 && (
        <section className="stack" aria-label="Écarts de caisse">
          <h2>Écarts de caisse</h2>
          <ul className="pos-alerts-list">
            {data.discrepancies.map((d) => (
              <li key={`${d.session_id}-${d.moment}`}>
                <strong>Caisse {d.register.code}</strong>
                <span>
                  {d.moment === 'closing' ? 'À la fermeture' : 'À l’ouverture'} · {d.cashier.name} · {dateTime(d.at)}
                </span>
                <span className="text-danger">Écart {formatMoney({ minor: d.difference_minor, currency: d.currency })}</span>
                <Link to={`${base}/sessions/${d.session_id}`}>Voir la session</Link>
              </li>
            ))}
          </ul>
        </section>
      )}
    </div>
  );
}
