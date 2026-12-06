import { useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { useMe } from '../../auth/api/auth';
import { dateTime } from '../../../admin/api/events';
import { parseGourdes } from '../../../admin/pos/api';
import { ReasonForm } from '../../../admin/components/ReasonForm';
import { Alert } from '../../../shared/components/Alert';
import { DataTable, type Column } from '../../../shared/components/DataTable';
import { ErrorAlert } from '../../../shared/components/ErrorAlert';
import { Pagination } from '../../../shared/components/Pagination';
import { Spinner } from '../../../shared/components/Spinner';
import { formatMoney } from '../../../shared/format/money';
import { useOutletForceClose, useOutletRegisters, useOutletSession, useOutletSessions, useOutletStaff, type OutletSession } from './api';
import { PeriodFields } from './PeriodFields';
import { validPeriod } from './period';
import { useManagedOutlet } from './useManagedOutlet';

const money = (minor: number | null | undefined, currency: string) => (minor === null || minor === undefined ? '—' : formatMoney({ minor, currency }));

const MOVEMENT_LABELS: Record<string, string> = {
  opening_float: 'Fonds d’ouverture',
  deposit: 'Dépôt',
  withdrawal: 'Retrait',
  bet: 'Mise',
  payout: 'Paiement des gains',
  cancel: 'Annulation',
};

function SessionState({ session }: { session: OutletSession }) {
  if (session.status === 'open') return <span className="pos-tag is-ok">Ouverte</span>;
  return <span className="pos-tag is-off">{session.forced ? 'Fermée de force' : 'Fermée'}</span>;
}

function Difference({ session }: { session: OutletSession }) {
  if (session.difference_minor === null) return <span className="muted">—</span>;
  return (
    <span className={session.close_alert ? 'text-danger' : undefined}>
      {money(session.difference_minor, session.currency)}
      {session.close_alert && ' · au-delà de la tolérance'}
    </span>
  );
}

/** Sessions de caisse du PDV (V2-H09, spec § 8) : filtres, « écarts seulement », plus récentes d'abord. */
export function PosManageSessionsPage() {
  const outlet = useManagedOutlet();
  const registers = useOutletRegisters(outlet.id);
  const staff = useOutletStaff(outlet.id);
  const [registerId, setRegisterId] = useState('');
  const [cashierId, setCashierId] = useState('');
  const [status, setStatus] = useState<'' | 'open' | 'closed'>('');
  const [alert, setAlert] = useState(false);
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [page, setPage] = useState(1);
  const period = validPeriod(from, to);
  const sessions = useOutletSessions(outlet.id, {
    registerId: registerId || undefined, cashierId: cashierId || undefined, status: status || undefined, alert, ...period, page,
  });
  const reset = <T,>(set: (v: T) => void) => (v: T) => { set(v); setPage(1); };

  const columns: Column<OutletSession>[] = [
    { key: 'opened', header: 'Ouverte le', render: (s) => <Link to={`/pos/outlets/${outlet.id}/manage/sessions/${s.id}`}>{dateTime(s.opened_at)}</Link> },
    { key: 'register', header: 'Caisse', render: (s) => s.register.code ?? '—' },
    { key: 'cashier', header: 'Caissier', render: (s) => s.cashier.name ?? `n° ${s.cashier.id}` },
    { key: 'status', header: 'État', render: (s) => <SessionState session={s} /> },
    { key: 'difference', header: 'Écart', align: 'right', render: (s) => <Difference session={s} /> },
  ];

  return (
    <section className="pos-panel stack" aria-labelledby="pos-sessions-title">
      <h2 id="pos-sessions-title">Sessions de caisse</h2>
      <div className="pos-filters">
        <div className="field">
          <label htmlFor="pos-sessions-register">Caisse</label>
          <select id="pos-sessions-register" value={registerId} onChange={(e) => reset(setRegisterId)(e.target.value)}>
            <option value="">Toutes</option>
            {registers.data?.map((r) => <option key={r.id} value={r.id}>{r.code} · {r.name}</option>)}
          </select>
        </div>
        <div className="field">
          <label htmlFor="pos-sessions-cashier">Caissier</label>
          <select id="pos-sessions-cashier" value={cashierId} onChange={(e) => reset(setCashierId)(e.target.value)}>
            <option value="">Tous</option>
            {staff.data?.map((c) => <option key={c.id} value={c.id}>{c.name ?? `n° ${c.id}`}</option>)}
          </select>
        </div>
        <div className="field">
          <label htmlFor="pos-sessions-status">État</label>
          <select id="pos-sessions-status" value={status} onChange={(e) => reset(setStatus)(e.target.value as typeof status)}>
            <option value="">Toutes</option>
            <option value="open">Ouvertes</option>
            <option value="closed">Fermées</option>
          </select>
        </div>
        <PeriodFields id="pos-sessions" from={from} to={to} onFrom={reset(setFrom)} onTo={reset(setTo)} />
        <label className="pos-check" htmlFor="pos-sessions-alert">
          <input id="pos-sessions-alert" type="checkbox" checked={alert} onChange={(e) => reset(setAlert)(e.target.checked)} />
          Écarts seulement
        </label>
      </div>
      <ErrorAlert error={sessions.error} onRetry={() => sessions.refetch()} />
      <DataTable caption="Sessions de caisse du point de vente" columns={columns} rows={sessions.data?.data} rowKey={(s) => s.id} loading={sessions.isFetching && !sessions.data} empty="Aucune session pour ces critères." />
      <Pagination meta={sessions.data?.meta} onPage={setPage} />
    </section>
  );
}

/** Fiche d'une session : comptages, écart, mouvements, fermeture forcée (spec § 8). */
export function PosManageSessionPage() {
  const outlet = useManagedOutlet();
  const { sessionId = '' } = useParams();
  const { data: me } = useMe();
  const session = useOutletSession(outlet.id, sessionId);
  const s = session.data;

  return (
    <div className="stack">
      <Link to={`/pos/outlets/${outlet.id}/manage/sessions`} className="pos-back-link">← Sessions</Link>
      {session.isPending && <div className="pos-state"><Spinner /></div>}
      <ErrorAlert error={session.error} onRetry={() => session.refetch()} />
      {s && (
        <section className="pos-panel stack" aria-label={`Session ${s.id}`}>
          <h2>Session de {s.cashier.name ?? `n° ${s.cashier.id}`} · caisse {s.register.code} <SessionState session={s} /></h2>
          <dl className="pos-summary">
            <dt>Ouverte le</dt><dd>{dateTime(s.opened_at)}</dd>
            <dt>Fonds d’ouverture</dt><dd>{money(s.opening_float_minor, s.currency)}</dd>
            {s.opening_difference_minor !== null && (
              <><dt>Écart à l’ouverture</dt><dd className={s.opening_alert ? 'text-danger' : undefined}>{money(s.opening_difference_minor, s.currency)}</dd></>
            )}
            {s.status === 'open' && (
              <><dt>Solde théorique</dt><dd>{s.balance_hidden ? 'Masqué jusqu’à la fermeture' : money(s.balance_minor, s.currency)}</dd></>
            )}
            {s.status === 'closed' && (
              <>
                <dt>Fermée le</dt><dd>{s.closed_at ? dateTime(s.closed_at) : '—'}{s.closed_by && ` par ${s.closed_by.name ?? `n° ${s.closed_by.id}`}`}</dd>
                <dt>Compté</dt><dd>{money(s.counted_minor, s.currency)}</dd>
                <dt>Théorique</dt><dd>{money(s.expected_minor, s.currency)}</dd>
                <dt>Écart</dt><dd><Difference session={s} /></dd>
                <dt>Tolérance</dt><dd>{s.tolerance_minor === null ? 'Non fixée' : money(s.tolerance_minor, s.currency)}</dd>
                {s.close_reason && <><dt>Motif</dt><dd>{s.close_reason}</dd></>}
              </>
            )}
          </dl>
          {s.close_alert && <Alert tone="warning" title="Écart au-delà de la tolérance">L’écart est enregistré et ne peut pas être modifié.</Alert>}

          <h3 className="pos-subtitle">Mouvements d’espèces</h3>
          {s.balance_hidden ? (
            <p className="muted small">
              C’est votre session de caisse : le solde et les mouvements restent masqués jusqu’à sa fermeture, pour un comptage à
              l’aveugle.
            </p>
          ) : (
            <DataTable
              caption="Mouvements de la session"
              columns={[
                { key: 'date', header: 'Date', render: (m) => dateTime(m.created_at) },
                { key: 'type', header: 'Mouvement', render: (m) => MOVEMENT_LABELS[m.type] ?? m.type },
                { key: 'reference', header: 'Référence', render: (m) => <span className="mono small">{m.reference ?? '—'}</span> },
                { key: 'amount', header: 'Montant', align: 'right', render: (m) => money(m.amount_minor, m.currency) },
              ]}
              rows={s.movements}
              rowKey={(m) => m.id}
              empty="Aucun mouvement."
            />
          )}

          {s.status === 'open' && s.cashier.id !== me?.id && <ForceClose outletId={outlet.id} session={s} />}
          {s.status === 'open' && s.cashier.id === me?.id && <p className="muted small">C’est votre propre session : fermez-la depuis votre caisse.</p>}
        </section>
      )}
    </div>
  );
}

/** Fermeture forcée : montant compté par l'Admin et motif ; l'écart est calculé et figé par le serveur. */
function ForceClose({ outletId, session }: { outletId: string; session: OutletSession }) {
  const close = useOutletForceClose(outletId, session.id);
  const [counted, setCounted] = useState('');
  const countedMinor = parseGourdes(counted);

  return (
    <ReasonForm
      id={`pos-force-close-${session.id}`}
      title="Forcer la fermeture"
      description="Pour une session laissée ouverte. Comptez les espèces de la caisse : l’écart sera calculé et enregistré."
      submitLabel="Fermer la session"
      variant="danger"
      incomplete={countedMinor === null}
      successMessage="Session fermée."
      onSubmit={(reason, idempotencyKey) => close.mutateAsync({ countedMinor: countedMinor!, reason, idempotencyKey })}
    >
      <div className={['field', counted !== '' && countedMinor === null && 'field-invalid'].filter(Boolean).join(' ')}>
        <label htmlFor={`pos-force-close-${session.id}-counted`}>Montant compté ({session.currency})</label>
        <input id={`pos-force-close-${session.id}-counted`} inputMode="decimal" value={counted} onChange={(e) => setCounted(e.target.value)} placeholder="ex. 2500" />
        {counted !== '' && countedMinor === null && <small className="field-error">Montant en gourdes, par exemple 2500 ou 2500.50.</small>}
      </div>
    </ReasonForm>
  );
}
