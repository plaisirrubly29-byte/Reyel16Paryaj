import { useState } from 'react';
import { Link } from 'react-router-dom';
import { dateTime } from '../../../admin/api/events';
import { ReasonForm } from '../../../admin/components/ReasonForm';
import { ApiError } from '../../../shared/api/client';
import { Alert } from '../../../shared/components/Alert';
import { ErrorAlert } from '../../../shared/components/ErrorAlert';
import { Spinner } from '../../../shared/components/Spinner';
import { formatMoney } from '../../../shared/format/money';
import { useDecideWithdrawal, useOutletAlerts, useUnlockWithdrawalCodes, type OutletAlerts } from './api';
import { useManagedOutlet } from './useManagedOutlet';
import '../components/alerts.css';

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
  const nothing = data.code_locks.length === 0 && data.discrepancies.length === 0 && data.stale_sessions.length === 0
    && data.withdrawal_approvals.length === 0;

  return (
    <div className="stack">
      <p className="muted">
        À surveiller dans ce point de vente : les {meta.days} derniers jours, et les sessions ouvertes depuis plus de{' '}
        {meta.stale_session_hours} heures.
      </p>

      {nothing && <Alert tone="success" title="Rien à signaler">Aucune alerte pour le moment.</Alert>}

      {data.withdrawal_approvals.length > 0 && (
        <section className="stack" aria-label="Retraits à valider">
          <h2>Retraits à valider</h2>
          <p className="muted">Comparez la fiche avec ce que le caissier vous dit de la pièce présentée, puis décidez.</p>
          <ul className="pos-alerts-list">
            {data.withdrawal_approvals.map((a) => <WithdrawalToApprove key={a.id} approval={a} outletId={outlet.id} />)}
          </ul>
        </section>
      )}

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
          await withMfaCode(() => unlock.mutateAsync({ registerId: lock.register.id, code, reason, idempotencyKey }), () => setCode(''));
          setCode('');
        }}
      >
        <MfaCodeField id={id} value={code} onChange={setCode} error={unlock.error} />
      </ReasonForm>
    </div>
  );
}

type ApprovalAlert = OutletAlerts['withdrawal_approvals'][number];

/** « 1990-01-31 » → « 31/01/1990 », sans fuseau horaire (une date de naissance n'a pas d'heure). */
const birth = (value: string | null) => {
  const m = value?.match(/^(\d{4})-(\d{2})-(\d{2})$/);
  return m ? `${m[3]}/${m[2]}/${m[1]}` : 'non renseignée';
};

/** Un retrait à valider : la fiche, puis « Valider » (code MFA + motif) ou « Refuser » (motif). */
function WithdrawalToApprove({ approval, outletId }: { approval: ApprovalAlert; outletId: string }) {
  const [open, setOpen] = useState<'approve' | 'refuse' | null>(null);

  return (
    <li>
      <strong>{formatMoney({ minor: approval.amount_minor, currency: approval.currency })}</strong>
      <span>Caisse {approval.register.code} · demandé par {approval.requested_by.name} à {time(approval.requested_at)}</span>
      <dl className="pos-approval-card">
        <dt>Nom complet</dt><dd>{approval.customer?.full_name}</dd>
        <dt>Date de naissance</dt><dd>{birth(approval.customer?.birth_date ?? null)}</dd>
        <dt>Pièce validée</dt><dd>{approval.document ?? '—'}</dd>
        {approval.reference && <><dt>Référence</dt><dd><code>{approval.reference}</code></dd></>}
      </dl>
      {!approval.can_decide && (
        <span className="muted small">C’est votre propre demande : un autre Admin ou le Super Admin doit en décider.</span>
      )}
      {approval.can_decide && open === null && (
        <span className="pos-actions-inline">
          <button type="button" className="btn btn-primary btn-sm" onClick={() => setOpen('approve')}>Valider</button>
          <button type="button" className="btn btn-secondary btn-sm" onClick={() => setOpen('refuse')}>Refuser</button>
        </span>
      )}
      {approval.can_decide && open !== null && <DecisionForm approval={approval} outletId={outletId} decision={open} onCancel={() => setOpen(null)} />}
    </li>
  );
}

function DecisionForm({ approval, outletId, decision, onCancel }: {
  approval: ApprovalAlert; outletId: string; decision: 'approve' | 'refuse'; onCancel: () => void;
}) {
  const decide = useDecideWithdrawal(outletId);
  const [code, setCode] = useState('');
  const id = `pos-approval-${approval.id}-${decision}`;
  const approve = decision === 'approve';

  return (
    <div className="pos-unlock">
      <ReasonForm
        id={id}
        title={approve ? 'Valider ce retrait' : 'Refuser ce retrait'}
        description={approve
          ? 'Le caissier verra la validation tout de suite. Elle ne vaut que pour ce retrait.'
          : 'Le caissier verra le motif et pourra redemander après vérification.'}
        submitLabel={approve ? 'Valider' : 'Refuser'}
        variant={approve ? 'primary' : 'danger'}
        incomplete={approve && !/^\d{6}$/.test(code)}
        onSubmit={(reason, idempotencyKey) => withMfaCode(
          () => decide.mutateAsync({ approvalId: approval.id, decision, code: approve ? code : undefined, reason, idempotencyKey }),
          () => setCode(''),
        )}
      >
        {approve && <MfaCodeField id={id} value={code} onChange={setCode} error={decide.error} />}
      </ReasonForm>
      <button type="button" className="btn btn-link btn-sm" onClick={onCancel}>Annuler</button>
    </div>
  );
}

/** Un code MFA refusé ne resert jamais : le champ est vidé pour le code suivant, puis l'erreur suit son cours. */
async function withMfaCode<T>(run: () => Promise<T>, clear: () => void): Promise<T> {
  try {
    return await run();
  } catch (error) {
    if (error instanceof ApiError && error.code === 'invalid_mfa_code') clear();
    throw error;
  }
}

/**
 * Code MFA du moment (pas celui de la connexion). En rouge sur une erreur de saisie (6 chiffres) ou un code refusé
 * par le serveur (invalid_mfa_code, dont le message s'affiche en tête du formulaire).
 */
function MfaCodeField({ id, value, onChange, error }: { id: string; value: string; onChange: (value: string) => void; error: unknown }) {
  const apiError = error instanceof ApiError ? error : null;
  const fieldError = apiError?.fieldErrors.code;
  const invalid = Boolean(fieldError) || apiError?.code === 'invalid_mfa_code';

  return (
    <div className={['field', invalid && 'field-invalid'].filter(Boolean).join(' ')}>
      <label htmlFor={`${id}-code`}>Code de votre application d’authentification</label>
      <input
        id={`${id}-code`}
        inputMode="numeric"
        autoComplete="one-time-code"
        maxLength={6}
        value={value}
        onChange={(e) => onChange(e.target.value.replace(/\D/g, ''))}
        placeholder="6 chiffres"
        aria-invalid={invalid || undefined}
        aria-describedby={fieldError ? `${id}-code-error` : undefined}
      />
      {fieldError && <small id={`${id}-code-error`} className="field-error" role="alert">{fieldError}</small>}
      <small className="muted">Un nouveau code, affiché maintenant dans l’application (pas celui de la connexion).</small>
    </div>
  );
}
