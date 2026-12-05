import { useRef, useState, type FormEvent } from 'react';
import { Link, useParams } from 'react-router-dom';
import { ApiError, newIdempotencyKey } from '../../shared/api/client';
import { Alert } from '../../shared/components/Alert';
import { Button } from '../../shared/components/Button';
import { ErrorAlert } from '../../shared/components/ErrorAlert';
import { Spinner } from '../../shared/components/Spinner';
import { useMe } from '../../features/auth/api/auth';
import { OPERATION_LABELS } from '../../features/pos/labels';
import type { PosOperation } from '../../features/pos/api/pos';
import { dateTime } from '../api/events';
import { PageHeader } from '../components/PageHeader';
import { ReasonForm } from '../components/ReasonForm';
import {
  FINANCIAL_OPERATIONS, MISSING_LABELS, OUTLET_STATUS_LABELS, OUTLET_TRANSITIONS,
  useAssignOutletAdmin, useBlockRegister, useLiftBlock, useOutletAdmin, useOutletStatus, usePosAccounts, usePosBlocks,
  usePosOutlet, usePosRegisters, useUpdateOutlet,
  type AdminPosOutlet, type AdminPosRegister, type FinancialOperation, type OutletStatus,
} from './api';
import { OutletStatusBadge, PosAdminNav, PosErrorState } from './components';

const date = (iso: string | null) => (iso ? dateTime(iso) : '—');

/**
 * Fiche d'un point de vente (V2-H20) : informations, statut, Admin PDV, caisses (attributions, blocages) et caissiers.
 * Actions avec pos.manage seulement ; un PDV fermé ne change plus (l'API refuse de toute façon : outlet_closed).
 */
export function PosOutletPage() {
  const { id = '' } = useParams();
  const outlet = usePosOutlet(id);
  const { data: me } = useMe();
  const o = outlet.data;
  const canManage = !!me?.permissions.includes('pos.manage') && o?.status !== 'closed';

  return (
    <section className="admin-page">
      <PageHeader
        back={{ to: '/admin/pos', label: 'Points de vente' }}
        title={o ? <><span className="mono">{o.code}</span> · {o.name}</> : 'Point de vente'}
        subtitle={o?.address ?? undefined}
        actions={o && <OutletStatusBadge status={o.status} />}
      />
      <PosAdminNav />

      {outlet.isPending && <div className="table-state"><Spinner /></div>}
      {outlet.error && <PosErrorState error={outlet.error} onRetry={() => outlet.refetch()} />}

      {o && (
        <>
          <div className="detail-grid">
            <section className="admin-card">
              <h2 className="card-title">Informations</h2>
              <dl className="details">
                <dt>Code</dt><dd className="mono">{o.code}</dd>
                <dt>Statut</dt><dd>{OUTLET_STATUS_LABELS[o.status]}</dd>
                <dt>Admin PDV</dt><dd>{o.admin?.name ?? 'Aucun'}</dd>
                <dt>Caisses</dt><dd>{o.registers_count ?? '—'}</dd>
                <dt>Caissiers</dt><dd>{o.cashiers_count ?? '—'}</dd>
                <dt>Devise</dt><dd>{o.currency}</dd>
                <dt>Créé le</dt><dd>{date(o.created_at)}</dd>
                <dt>Ouvert le</dt><dd>{date(o.activated_at)}</dd>
              </dl>
              <p className="small"><Link to={`/admin/pos/sessions?outlet_id=${o.id}`}>Sessions de caisse de ce PDV</Link></p>
            </section>
            {canManage && <StatusPanel outlet={o} />}
            {canManage && <AdminPanel outlet={o} />}
            {canManage && <EditPanel outlet={o} />}
          </div>

          <Registers outlet={o} canManage={canManage} />
          <Cashiers outlet={o} />
        </>
      )}
    </section>
  );
}

function StatusPanel({ outlet }: { outlet: AdminPosOutlet }) {
  const change = useOutletStatus(outlet.id);
  const targets = OUTLET_TRANSITIONS[outlet.status];
  const [status, setStatus] = useState<OutletStatus | ''>('');
  const [missing, setMissing] = useState<string[]>([]);
  const target = targets.includes(status as OutletStatus) ? (status as OutletStatus) : '';

  return (
    <section className="admin-card">
      <ReasonForm
        id="pos-status"
        title="Statut du point de vente"
        description={target === 'closed'
          ? <strong>La fermeture est définitive : le PDV ne pourra plus être rouvert ni modifié.</strong>
          : 'Seul un PDV ouvert accepte des opérations. Suspendre arrête les opérations sans rien effacer.'}
        submitLabel={target ? `Passer à « ${OUTLET_STATUS_LABELS[target]} »` : 'Changer le statut'}
        variant={target === 'closed' || target === 'suspended' ? 'danger' : 'primary'}
        incomplete={target === ''}
        successMessage="Statut modifié."
        onSubmit={async (reason, idempotencyKey) => {
          setMissing([]);
          try {
            await change.mutateAsync({ status: target as OutletStatus, reason, idempotencyKey });
            setStatus('');
          } catch (e) {
            if (e instanceof ApiError && e.code === 'outlet_not_ready') setMissing((e.details.missing as string[] | undefined) ?? []);
            throw e;
          }
        }}
      >
        <div className="field">
          <label htmlFor="pos-status-target">Nouveau statut</label>
          <select id="pos-status-target" value={target} onChange={(e) => setStatus(e.target.value as OutletStatus | '')}>
            <option value="">Choisir…</option>
            {targets.map((s) => <option key={s} value={s}>{OUTLET_STATUS_LABELS[s]}</option>)}
          </select>
        </div>
        {missing.length > 0 && (
          <Alert tone="warning" title="Il manque encore">
            <ul>{missing.map((m) => <li key={m}>{MISSING_LABELS[m] ?? m}</li>)}</ul>
          </Alert>
        )}
      </ReasonForm>
    </section>
  );
}

function AdminPanel({ outlet }: { outlet: AdminPosOutlet }) {
  const admins = usePosAccounts({ type: 'pos_admin' });
  const nominate = useOutletAdmin(outlet.id);
  const [adminId, setAdminId] = useState('');
  const choices = (admins.data?.data ?? []).filter((a) => a.id !== outlet.admin?.id && a.status === 'active');

  return (
    <section className="admin-card">
      <ReasonForm
        id="pos-admin"
        title={outlet.admin ? 'Remplacer l’Admin PDV' : 'Nommer l’Admin PDV'}
        description={outlet.admin
          ? <>Admin actuel : <strong>{outlet.admin.name}</strong>. Il perd l’accès à ce PDV dès sa prochaine action.</>
          : <>Un seul Admin par PDV. Le compte se crée dans <Link to="/admin/pos/accounts">Comptes PDV</Link>.</>}
        submitLabel={outlet.admin ? 'Remplacer' : 'Nommer'}
        incomplete={adminId === ''}
        successMessage="Admin PDV enregistré."
        onSubmit={async (reason, idempotencyKey) => {
          await nominate.mutateAsync({ adminUserId: adminId, reason, idempotencyKey });
          setAdminId('');
        }}
      >
        <div className="field">
          <label htmlFor="pos-admin-user">Compte Admin PDV</label>
          <select id="pos-admin-user" value={adminId} onChange={(e) => setAdminId(e.target.value)} disabled={admins.isPending}>
            <option value="">{admins.isPending ? 'Chargement…' : choices.length ? 'Choisir…' : 'Aucun autre compte Admin PDV actif'}</option>
            {choices.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
          </select>
        </div>
        {admins.error && <ErrorAlert error={admins.error} onRetry={() => admins.refetch()} />}
      </ReasonForm>
    </section>
  );
}

function EditPanel({ outlet }: { outlet: AdminPosOutlet }) {
  const update = useUpdateOutlet(outlet.id);
  const [name, setName] = useState(outlet.name);
  const [address, setAddress] = useState(outlet.address ?? '');
  const key = useRef(newIdempotencyKey());
  const sending = useRef(false); // verrou immédiat contre le double clic
  const fieldErrors = update.error instanceof ApiError ? update.error.fieldErrors : {};
  const unchanged = name.trim() === outlet.name && address.trim() === (outlet.address ?? '');

  function submit(e: FormEvent) {
    e.preventDefault();
    if (sending.current) return;
    sending.current = true;
    update.mutate({ name: name.trim(), address, idempotencyKey: key.current }, {
      onSettled: (_d, err) => {
        sending.current = false;
        if (!(err instanceof ApiError && err.status === 0)) key.current = newIdempotencyKey();
      },
    });
  }

  return (
    <form className="admin-card stack" onSubmit={submit} noValidate aria-labelledby="pos-edit-title">
      <h2 id="pos-edit-title" className="card-title">Nom et adresse</h2>
      {update.isSuccess && <Alert tone="success">Modifications enregistrées.</Alert>}
      {update.error !== null && !(update.error instanceof ApiError && update.error.code === 'validation_failed') && <ErrorAlert error={update.error} />}
      <div className={['field', fieldErrors.name && 'field-invalid'].filter(Boolean).join(' ')}>
        <label htmlFor="pos-edit-name">Nom</label>
        <input id="pos-edit-name" value={name} maxLength={100} onChange={(e) => setName(e.target.value)} />
        {fieldErrors.name && <small className="field-error" role="alert">{fieldErrors.name}</small>}
      </div>
      <div className="field">
        <label htmlFor="pos-edit-address">Adresse</label>
        <input id="pos-edit-address" value={address} maxLength={255} onChange={(e) => setAddress(e.target.value)} />
      </div>
      <div><Button type="submit" variant="secondary" loading={update.isPending} disabled={unchanged || name.trim().length < 2}>Enregistrer</Button></div>
    </form>
  );
}

function Registers({ outlet, canManage }: { outlet: AdminPosOutlet; canManage: boolean }) {
  const registers = usePosRegisters(outlet.id);

  return (
    <section className="admin-card stack" aria-labelledby="pos-registers-title">
      <h2 id="pos-registers-title" className="card-title">Caisses</h2>
      <p className="muted small">Les caisses sont créées et attribuées aux caissiers par l’Admin PDV. Le Super Admin peut bloquer une caisse ou une opération, et attribuer une caisse à l’Admin PDV.</p>
      {registers.isPending && <Spinner />}
      <ErrorAlert error={registers.error} onRetry={() => registers.refetch()} />
      {registers.data?.length === 0 && <p className="muted">Aucune caisse : l’Admin PDV doit en créer une.</p>}
      {registers.data?.map((r) => <RegisterCard key={r.id} outlet={outlet} register={r} canManage={canManage} />)}
    </section>
  );
}

function operationsText(operations: PosOperation[]) {
  return operations.length ? operations.map((op) => OPERATION_LABELS[op]).join(', ') : '—';
}

function RegisterCard({ outlet, register, canManage }: { outlet: AdminPosOutlet; register: AdminPosRegister; canManage: boolean }) {
  const adminAssignment = register.assignments?.find((a) => a.user.id === outlet.admin?.id);

  return (
    <article className="admin-card stack" aria-label={`Caisse ${register.code}`}>
      <h3 className="card-title">
        Caisse <span className="mono">{register.code}</span> · {register.name}{' '}
        <span className={`badge ${register.status === 'active' ? 'status-active' : 'status-suspended'}`}>{register.status === 'active' ? 'Active' : 'Inactive'}</span>
      </h3>
      <dl className="details">
        <dt>Attribuée à</dt>
        <dd>
          {register.assignments?.length
            ? <ul>{register.assignments.map((a) => <li key={a.user.id}>{a.user.name ?? `Compte n° ${a.user.id}`} : {operationsText(a.operations)}</li>)}</ul>
            : 'Personne'}
        </dd>
      </dl>
      <Blocks outlet={outlet} register={register} canManage={canManage} />
      {canManage && outlet.admin && <AssignAdmin outlet={outlet} register={register} current={adminAssignment?.operations ?? null} />}
    </article>
  );
}

function Blocks({ outlet, register, canManage }: { outlet: AdminPosOutlet; register: AdminPosRegister; canManage: boolean }) {
  const blocks = usePosBlocks(outlet.id, register.id);
  const block = useBlockRegister(outlet.id, register.id);
  const lift = useLiftBlock(outlet.id, register.id);
  const [scope, setScope] = useState<'register' | FinancialOperation>('register');
  const active = blocks.data?.filter((b) => b.status === 'active') ?? [];
  const lifted = blocks.data?.filter((b) => b.status === 'lifted') ?? [];
  const blockedOps = new Set(active.map((b) => b.operation ?? 'register'));

  return (
    <div className="stack">
      <h4>Blocages</h4>
      <ErrorAlert error={blocks.error} onRetry={() => blocks.refetch()} />
      {blocks.isSuccess && active.length === 0 && <p className="muted small">Aucun blocage en cours.</p>}
      {active.map((b) => (
        <div key={b.id} className="stack">
          <Alert tone={b.scope === 'register' ? 'error' : 'warning'} title={b.scope === 'register' ? 'Caisse entière bloquée' : `« ${OPERATION_LABELS[b.operation!]} » bloqué`}>
            {b.reason} — {b.blocked_by.name ?? `n° ${b.blocked_by.id}`}, {dateTime(b.blocked_at)}
          </Alert>
          {canManage && (
            <ReasonForm
              id={`pos-lift-${b.id}`}
              title="Lever ce blocage"
              submitLabel="Lever le blocage"
              variant="secondary"
              onSubmit={(reason, idempotencyKey) => lift.mutateAsync({ blockId: b.id, reason, idempotencyKey })}
            />
          )}
        </div>
      ))}
      {lifted.length > 0 && (
        <details>
          <summary className="small">Historique ({lifted.length} blocage{lifted.length > 1 ? 's' : ''} levé{lifted.length > 1 ? 's' : ''})</summary>
          <ul className="small">
            {lifted.map((b) => (
              <li key={b.id}>
                {b.scope === 'register' ? 'Caisse entière' : OPERATION_LABELS[b.operation!]} : bloqué le {dateTime(b.blocked_at)} ({b.reason}),
                levé le {date(b.lifted_at)} par {b.lifted_by?.name ?? '—'} ({b.lift_reason})
              </li>
            ))}
          </ul>
        </details>
      )}
      {canManage && (
        <ReasonForm
          id={`pos-block-${register.id}`}
          title="Bloquer"
          description="Effet immédiat, même pendant une session ouverte. La consultation n’est jamais bloquée."
          submitLabel="Bloquer"
          variant="danger"
          incomplete={blockedOps.has(scope)}
          successMessage="Blocage en place."
          onSubmit={(reason, idempotencyKey) => block.mutateAsync({ operation: scope === 'register' ? null : scope, reason, idempotencyKey })}
        >
          <div className="field">
            <label htmlFor={`pos-block-scope-${register.id}`}>Que bloquer ?</label>
            <select id={`pos-block-scope-${register.id}`} value={scope} onChange={(e) => setScope(e.target.value as typeof scope)}>
              <option value="register">Toute la caisse</option>
              {FINANCIAL_OPERATIONS.map((op) => <option key={op} value={op}>Seulement : {OPERATION_LABELS[op]}</option>)}
            </select>
            {blockedOps.has(scope) && <small className="muted">Déjà bloqué.</small>}
          </div>
        </ReasonForm>
      )}
    </div>
  );
}

/** Caisse de l'Admin PDV : seul le Super Admin la lui attribue (choix K4), opérations choisies, motif obligatoire. */
function AssignAdmin({ outlet, register, current }: { outlet: AdminPosOutlet; register: AdminPosRegister; current: PosOperation[] | null }) {
  const assign = useAssignOutletAdmin(outlet.id, register.id);
  const [operations, setOperations] = useState<PosOperation[]>(current ?? ['view']);
  const all: PosOperation[] = [...FINANCIAL_OPERATIONS, 'view'];

  function toggle(op: PosOperation) {
    setOperations((ops) => (ops.includes(op) ? ops.filter((o) => o !== op) : [...ops, op]));
  }

  return (
    <div className="stack">
      <ReasonForm
        id={`pos-assign-${register.id}`}
        title={current ? `Opérations de l’Admin PDV (${outlet.admin!.name}) sur cette caisse` : `Attribuer cette caisse à l’Admin PDV (${outlet.admin!.name})`}
        description="L’Admin PDV ne peut pas se donner lui-même une caisse ou des droits."
        submitLabel={current ? 'Modifier ses opérations' : 'Attribuer la caisse'}
        incomplete={operations.length === 0}
        successMessage="Attribution enregistrée."
        onSubmit={(reason, idempotencyKey) => assign.mutateAsync({ userId: outlet.admin!.id, operations, reason, remove: false, idempotencyKey })}
      >
        <fieldset className="field">
          <legend>Opérations permises</legend>
          {all.map((op) => (
            <div key={op} className="setting-toggle">
              <input id={`pos-assign-${register.id}-${op}`} type="checkbox" checked={operations.includes(op)} onChange={() => toggle(op)} />
              <label htmlFor={`pos-assign-${register.id}-${op}`}>{OPERATION_LABELS[op]}</label>
            </div>
          ))}
        </fieldset>
      </ReasonForm>
      {current && (
        <ReasonForm
          id={`pos-unassign-${register.id}`}
          title="Retirer cette caisse à l’Admin PDV"
          submitLabel="Retirer la caisse"
          variant="danger"
          successMessage="Caisse retirée."
          onSubmit={(reason, idempotencyKey) => assign.mutateAsync({ userId: outlet.admin!.id, operations: [], reason, remove: true, idempotencyKey })}
        />
      )}
    </div>
  );
}

function Cashiers({ outlet }: { outlet: AdminPosOutlet }) {
  const cashiers = usePosAccounts({ type: 'cashier', outletId: outlet.id });

  return (
    <section className="admin-card stack" aria-labelledby="pos-cashiers-title">
      <h2 id="pos-cashiers-title" className="card-title">Caissiers</h2>
      {cashiers.isPending && <Spinner />}
      <ErrorAlert error={cashiers.error} onRetry={() => cashiers.refetch()} />
      {cashiers.data?.data.length === 0 && <p className="muted">Aucun caissier rattaché à ce PDV.</p>}
      {!!cashiers.data?.data.length && (
        <ul>
          {cashiers.data.data.map((c) => (
            <li key={c.id}>
              {c.name} · <span className="mono">{c.phone}</span> · {c.staff_status === 'active' ? 'actif' : 'désactivé'}
              {!c.mfa_enabled && <span className="muted"> · MFA pas encore configuré</span>}
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}
