import { useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { DataTable, type Column } from '../../shared/components/DataTable';
import { Pagination } from '../../shared/components/Pagination';
import { Spinner } from '../../shared/components/Spinner';
import { formatMoney } from '../../shared/format/money';
import { useMe } from '../../features/auth/api/auth';
import { dateTime } from '../api/events';
import { PageHeader } from '../components/PageHeader';
import { ReasonForm } from '../components/ReasonForm';
import { parseGourdes, useAllPosOutlets, useForceCloseSession, usePosSession, usePosSessions, type AdminPosOutlet, type AdminPosSession } from './api';
import { PosAdminNav, PosErrorState } from './components';

const money = (minor: number | null | undefined, currency: string) => (minor === null || minor === undefined ? '—' : formatMoney({ minor, currency }));

const MOVEMENT_LABELS: Record<string, string> = {
  opening_float: 'Fonds d’ouverture',
  deposit: 'Dépôt',
  withdrawal: 'Retrait',
  bet: 'Mise',
  payout: 'Paiement des gains',
  cancel: 'Annulation',
};

type Movement = NonNullable<AdminPosSession['movements']>[number];

const movementColumns: Column<Movement>[] = [
  { key: 'date', header: 'Date', render: (m) => dateTime(m.created_at) },
  { key: 'type', header: 'Mouvement', render: (m) => MOVEMENT_LABELS[m.type] ?? m.type },
  { key: 'reference', header: 'Référence', render: (m) => <span className="mono small">{m.reference ?? '—'}</span> },
  { key: 'amount', header: 'Montant', align: 'right', render: (m) => money(m.amount_minor, m.currency) },
];

function SessionStatus({ session }: { session: AdminPosSession }) {
  if (session.status === 'open') return <span className="badge status-active">Ouverte</span>;
  return <span className="badge status-closed">{session.forced ? 'Fermée de force' : 'Fermée'}</span>;
}

function Difference({ session }: { session: AdminPosSession }) {
  if (session.difference_minor === null) return <span className="muted">—</span>;
  return (
    <span className={session.close_alert ? 'text-danger' : undefined}>
      {money(session.difference_minor, session.currency)}
      {session.close_alert && <> <span className="badge status-suspended">Au-delà de la tolérance</span></>}
    </span>
  );
}

/** Sessions de caisse de tous les PDV (V2-H09, pos.view), filtre « écarts » ; plus récentes d'abord. */
export function PosSessionsPage() {
  const [params, setParams] = useSearchParams();
  const outletId = /^\d+$/.test(params.get('outlet_id') ?? '') ? params.get('outlet_id')! : undefined;
  const statusParam = params.get('status');
  const status = statusParam === 'open' || statusParam === 'closed' ? statusParam : undefined;
  const alert = params.get('alert') === '1';
  const page = Math.max(1, Number(params.get('page')) || 1);
  const sessions = usePosSessions({ outletId, status, alert, page });
  const outlets = useAllPosOutlets(!sessions.error);
  const byId = new Map((outlets.data ?? []).map((o) => [o.id, o]));

  function update(changes: Record<string, string | undefined>) {
    const next = new URLSearchParams(params);
    for (const [key, value] of Object.entries(changes)) {
      if (value) next.set(key, value); else next.delete(key);
    }
    if (!('page' in changes)) next.delete('page');
    setParams(next);
  }

  const columns: Column<AdminPosSession>[] = [
    {
      key: 'session',
      header: 'Session',
      render: (s) => (
        <div className="cell-stack">
          <Link to={`/admin/pos/sessions/${s.id}`}>Session n° {s.id}</Link>
          <span className="muted small">Ouverte {dateTime(s.opened_at)}</span>
        </div>
      ),
    },
    { key: 'outlet', header: 'Point de vente', render: (s) => outletLabel(byId.get(s.outlet_id), s.outlet_id) },
    { key: 'register', header: 'Caisse', render: (s) => <span className="mono">{s.register.code ?? s.register.id}</span> },
    { key: 'cashier', header: 'Caissier', render: (s) => s.cashier.name ?? `n° ${s.cashier.id}` },
    { key: 'difference', header: 'Écart', align: 'right', render: (s) => <Difference session={s} /> },
    { key: 'status', header: 'Statut', render: (s) => <SessionStatus session={s} /> },
  ];

  return (
    <section className="admin-page">
      <PageHeader title="Sessions de caisse" subtitle="Ouverture, comptage à l’aveugle et écarts de toutes les caisses. Un écart au-delà de la tolérance est figé et signalé ici." />
      <PosAdminNav />

      <div className="admin-card">
        <div className="filters">
          <div className="field">
            <label htmlFor="pos-sessions-outlet">Point de vente</label>
            <select id="pos-sessions-outlet" value={outletId ?? ''} onChange={(e) => update({ outlet_id: e.target.value || undefined })}>
              <option value="">Tous les PDV</option>
              {(outlets.data ?? []).map((o) => <option key={o.id} value={o.id}>{o.code} · {o.name}</option>)}
            </select>
          </div>
          <div className="field">
            <label htmlFor="pos-sessions-status">Statut</label>
            <select id="pos-sessions-status" value={status ?? ''} onChange={(e) => update({ status: e.target.value || undefined })}>
              <option value="">Toutes</option>
              <option value="open">Ouvertes</option>
              <option value="closed">Fermées</option>
            </select>
          </div>
          <div className="setting-toggle">
            <input id="pos-sessions-alert" type="checkbox" checked={alert} onChange={(e) => update({ alert: e.target.checked ? '1' : undefined })} />
            <label htmlFor="pos-sessions-alert">Seulement les écarts signalés</label>
          </div>
        </div>

        {sessions.error ? <PosErrorState error={sessions.error} onRetry={() => sessions.refetch()} list /> : (
          <>
            <DataTable
              caption="Sessions de caisse"
              columns={columns}
              rows={sessions.data?.data}
              rowKey={(s) => s.id}
              loading={sessions.isFetching}
              empty={alert ? 'Aucun écart signalé sur ces critères.' : 'Aucune session sur ces critères.'}
            />
            <Pagination meta={sessions.data?.meta} onPage={(p) => update({ page: String(p) })} />
          </>
        )}
      </div>
    </section>
  );
}

function outletLabel(outlet: AdminPosOutlet | undefined, id: string) {
  return outlet ? <Link to={`/admin/pos/outlets/${id}`}><span className="mono">{outlet.code}</span> · {outlet.name}</Link> : `PDV n° ${id}`;
}

/** Détail d'une session : montants, mouvements du registre ; fermeture forcée avec motif (pos.manage). */
export function PosSessionPage() {
  const { id = '' } = useParams();
  const session = usePosSession(id);
  const outlets = useAllPosOutlets();
  const { data: me } = useMe();
  const s = session.data;
  const outlet = s ? outlets.data?.find((o) => o.id === s.outlet_id) : undefined;

  return (
    <section className="admin-page">
      <PageHeader
        back={{ to: '/admin/pos/sessions', label: 'Sessions de caisse' }}
        title={`Session n° ${id}`}
        subtitle={s ? <>Caisse <span className="mono">{s.register.code}</span> · {s.cashier.name}</> : undefined}
        actions={s && <SessionStatus session={s} />}
      />
      <PosAdminNav />

      {session.isPending && <div className="table-state"><Spinner /></div>}
      {session.error && <PosErrorState error={session.error} onRetry={() => session.refetch()} />}

      {s && (
        <div className="detail-grid">
          <section className="admin-card">
            <h2 className="card-title">Session</h2>
            <dl className="details">
              <dt>Point de vente</dt><dd>{outletLabel(outlet, s.outlet_id)}</dd>
              <dt>Caissier</dt><dd>{s.cashier.name ?? `n° ${s.cashier.id}`}</dd>
              <dt>Ouverte le</dt><dd>{dateTime(s.opened_at)}</dd>
              <dt>Fonds d’ouverture</dt><dd>{money(s.opening_float_minor, s.currency)}</dd>
              {s.opening_difference_minor !== null && (
                <><dt>Écart à l’ouverture</dt><dd className={s.opening_alert ? 'text-danger' : undefined}>{money(s.opening_difference_minor, s.currency)}{s.opening_alert && ' (signalé)'}</dd></>
              )}
              {s.status === 'open' && s.balance_minor !== undefined && <><dt>Espèces attendues maintenant</dt><dd>{money(s.balance_minor, s.currency)}</dd></>}
              {s.status === 'closed' && (
                <>
                  <dt>Fermée le</dt><dd>{s.closed_at ? dateTime(s.closed_at) : '—'}{s.closed_by && ` par ${s.closed_by.name ?? `n° ${s.closed_by.id}`}`}</dd>
                  <dt>Espèces comptées</dt><dd>{money(s.counted_minor, s.currency)}</dd>
                  <dt>Montant attendu</dt><dd>{money(s.expected_minor, s.currency)}</dd>
                  <dt>Écart</dt><dd><Difference session={s} /></dd>
                  <dt>Tolérance</dt><dd>{money(s.tolerance_minor, s.currency)}</dd>
                  {s.forced && <><dt>Motif de la fermeture forcée</dt><dd>{s.close_reason}</dd></>}
                </>
              )}
            </dl>
          </section>

          {s.status === 'open' && me?.permissions.includes('pos.manage') && <ForceClose session={s} />}

          <section className="admin-card stack" aria-labelledby="pos-movements-title">
            <h2 id="pos-movements-title" className="card-title">Registre des espèces</h2>
            <DataTable
              caption="Mouvements d’espèces"
              columns={movementColumns}
              rows={s.movements ?? []}
              rowKey={(m) => m.id}
              empty="Aucun mouvement."
            />
            <p className="muted small">Chaque opération ajoute une ligne ; rien ne s’efface ni ne se corrige à la main.</p>
          </section>
        </div>
      )}
    </section>
  );
}

/** Fermeture forcée (caissier absent, fin de journée) : montant compté par le Super Admin et motif (spec § 8, M5). */
function ForceClose({ session }: { session: AdminPosSession }) {
  const close = useForceCloseSession(session.id);
  const [amount, setAmount] = useState('');
  const counted = parseGourdes(amount);

  return (
    <section className="admin-card">
      <ReasonForm
        id="pos-force-close"
        title="Forcer la fermeture"
        description="Comptez les espèces du tiroir. L’écart avec le montant attendu sera calculé et figé."
        submitLabel="Fermer la session"
        variant="danger"
        incomplete={counted === null}
        successMessage="Session fermée."
        onSubmit={(reason, idempotencyKey) => close.mutateAsync({ countedMinor: counted!, reason, idempotencyKey })}
      >
        <div className={['field', amount !== '' && counted === null && 'field-invalid'].filter(Boolean).join(' ')}>
          <label htmlFor="pos-force-close-amount">Espèces comptées ({session.currency})</label>
          <input id="pos-force-close-amount" inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} placeholder="ex. 15000" />
          {amount !== '' && counted === null && <small className="field-error">Montant invalide (ex. 15000 ou 15000.50).</small>}
        </div>
      </ReasonForm>
    </section>
  );
}
