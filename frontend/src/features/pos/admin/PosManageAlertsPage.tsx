import { useState } from 'react';
import { Link } from 'react-router-dom';
import { dateTime } from '../../../admin/api/events';
import { ReasonForm } from '../../../admin/components/ReasonForm';
import { ApiError } from '../../../shared/api/client';
import { Alert } from '../../../shared/components/Alert';
import { ErrorAlert } from '../../../shared/components/ErrorAlert';
import { Spinner } from '../../../shared/components/Spinner';
import { formatMoney } from '../../../shared/format/money';
import { useOutletAlerts, useUnlockWithdrawalCodes, type OutletAlerts } from './api';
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
            {data.code_locks.map((l) => <CodeLock key={l.id} lock={l} outletId={outlet.id} auditLink={`${base}/audit`} />)}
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

type CodeLockAlert = OutletAlerts['code_locks'][number];

/** Un blocage de la saisie des codes : en cours (avec la levée par l'Admin si possible), levé, ou terminé. */
function CodeLock({ lock, outletId, auditLink }: { lock: CodeLockAlert; outletId: string; auditLink: string }) {
  const [open, setOpen] = useState(false);

  let state;
  if (lock.unlocked) state = <span className="pos-tag is-ok">Débloquée par {lock.unlocked.by} à {time(lock.unlocked.at)}</span>;
  else if (lock.active) state = <span className="pos-tag is-off">Encore bloquée jusqu’à {time(lock.until)}</span>;
  else state = <span className="pos-tag is-ok">Débloquée à {time(lock.until)}</span>;

  return (
    <li>
      <strong>Caisse {lock.register.code}</strong>
      <span>bloquée le {dateTime(lock.locked_at)}{lock.locked_by.name ? ` (codes saisis par ${lock.locked_by.name})` : ''}</span>
      {state}
      <Link to={auditLink}>Voir le journal</Link>
      {lock.active && lock.can_unlock && !open && (
        <button type="button" className="btn btn-secondary btn-sm" onClick={() => setOpen(true)}>Débloquer maintenant</button>
      )}
      {lock.active && !lock.can_unlock && (
        <span className="muted small">Déblocage impossible ici (vos propres saisies, ou 3 déblocages déjà faits aujourd’hui) : attendez la fin du blocage.</span>
      )}
      {lock.active && lock.can_unlock && open && <UnlockForm lock={lock} outletId={outletId} />}
    </li>
  );
}

/** Code MFA du moment (pas celui de la connexion) et motif : le serveur vérifie tout et trace la levée. */
function UnlockForm({ lock, outletId }: { lock: CodeLockAlert; outletId: string }) {
  const unlock = useUnlockWithdrawalCodes(outletId);
  const [code, setCode] = useState('');
  const id = `pos-unlock-${lock.id}`;
  const codeError = unlock.error instanceof ApiError ? unlock.error.fieldErrors.code : undefined;

  return (
    <div className="pos-unlock">
      <ReasonForm
        id={id}
        title={`Débloquer la caisse ${lock.register.code}`}
        description="Le caissier pourra de nouveau saisir des codes tout de suite. Au plus 3 déblocages par caisse et par jour."
        submitLabel="Débloquer"
        incomplete={!/^\d{6}$/.test(code)}
        successMessage="Caisse débloquée."
        onSubmit={async (reason, idempotencyKey) => {
          await unlock.mutateAsync({ registerId: lock.register.id, code, reason, idempotencyKey });
          setCode('');
        }}
      >
        <div className={['field', codeError && 'field-invalid'].filter(Boolean).join(' ')}>
          <label htmlFor={`${id}-code`}>Code de votre application d’authentification</label>
          <input
            id={`${id}-code`}
            inputMode="numeric"
            autoComplete="one-time-code"
            maxLength={6}
            value={code}
            onChange={(e) => setCode(e.target.value.replace(/\D/g, ''))}
            placeholder="6 chiffres"
          />
          <small className="muted">Un nouveau code, affiché maintenant dans l’application (pas celui de la connexion).</small>
        </div>
      </ReasonForm>
    </div>
  );
}
