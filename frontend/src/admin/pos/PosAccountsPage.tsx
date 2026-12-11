import { useRef, useState, type FormEvent } from 'react';
import { Link, useLocation, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { ApiError, newIdempotencyKey } from '../../shared/api/client';
import { Alert } from '../../shared/components/Alert';
import { Button } from '../../shared/components/Button';
import { DataTable, type Column } from '../../shared/components/DataTable';
import { ErrorAlert } from '../../shared/components/ErrorAlert';
import { Pagination } from '../../shared/components/Pagination';
import { Spinner } from '../../shared/components/Spinner';
import { useMe } from '../../features/auth/api/auth';
import { dateTime } from '../api/events';
import { PageHeader } from '../components/PageHeader';
import { ReasonForm } from '../components/ReasonForm';
import {
  useAllPosOutlets, useCashierStatus, useCreatePosAccount, usePosAccount, usePosAccounts, useTransferCashier,
  type AdminPosAccount, type NewPosAccount,
} from './api';
import { PosAdminNav, PosErrorState } from './components';

const TYPE_LABELS: Record<AdminPosAccount['type'], string> = { pos_admin: 'Admin PDV', cashier: 'Caissier' };

function outletsOf(a: AdminPosAccount) {
  const list = a.type === 'cashier' ? (a.outlet ? [a.outlet] : []) : a.outlets;
  return list.length ? list.map((o) => `${o.code} · ${o.name}`).join(', ') : '—';
}

function AccountState({ account }: { account: AdminPosAccount }) {
  if (account.status !== 'active') return <span className="badge status-closed">Compte {account.status}</span>;
  if (account.type === 'cashier' && account.staff_status === 'disabled') return <span className="badge status-suspended">Désactivé</span>;
  return <span className="badge status-active">Actif</span>;
}

const columns: Column<AdminPosAccount>[] = [
  {
    key: 'name',
    header: 'Compte',
    render: (a) => (
      <div className="cell-stack">
        <Link to={`/admin/pos/accounts/${a.id}`}>{a.name}</Link>
        <span className="muted small">{TYPE_LABELS[a.type]}</span>
      </div>
    ),
  },
  { key: 'outlets', header: 'Point(s) de vente', render: outletsOf },
  { key: 'mfa', header: 'MFA', render: (a) => (a.mfa_enabled ? 'Configuré' : <span className="muted">Pas encore</span>) },
  { key: 'status', header: 'Statut', render: (a) => <AccountState account={a} /> },
];

/** Comptes Admin PDV et caissiers (V2-H05-2, pos.view) ; création réservée au Super Admin (pos.manage). */
export function PosAccountsPage() {
  const { data: me } = useMe();
  const [params, setParams] = useSearchParams();
  const typeParam = params.get('type');
  const type = typeParam === 'pos_admin' || typeParam === 'cashier' ? typeParam : undefined;
  const outletId = /^\d+$/.test(params.get('outlet_id') ?? '') ? params.get('outlet_id')! : undefined;
  const q = params.get('q')?.trim() || undefined;
  const page = Math.max(1, Number(params.get('page')) || 1);
  const accounts = usePosAccounts({ type, outletId, q, page });
  const outlets = useAllPosOutlets(!accounts.error);
  const [search, setSearch] = useState(q ?? '');

  function update(changes: Record<string, string | undefined>) {
    const next = new URLSearchParams(params);
    for (const [key, value] of Object.entries(changes)) {
      if (value) next.set(key, value); else next.delete(key);
    }
    if (!('page' in changes)) next.delete('page');
    setParams(next);
  }

  return (
    <section className="admin-page">
      <PageHeader title="Comptes PDV" subtitle="Admins PDV et caissiers. Ce ne sont ni des joueurs ni des administrateurs de la plateforme : ils n’accèdent qu’à l’espace des points de vente." />
      <PosAdminNav />

      <div className="admin-card">
        <div className="filters">
          <div className="field">
            <label htmlFor="pos-acc-type">Type</label>
            <select id="pos-acc-type" value={type ?? ''} onChange={(e) => update({ type: e.target.value || undefined })}>
              <option value="">Tous</option>
              <option value="pos_admin">Admins PDV</option>
              <option value="cashier">Caissiers</option>
            </select>
          </div>
          <div className="field">
            <label htmlFor="pos-acc-outlet">Point de vente</label>
            <select id="pos-acc-outlet" value={outletId ?? ''} onChange={(e) => update({ outlet_id: e.target.value || undefined })}>
              <option value="">Tous les PDV</option>
              {(outlets.data ?? []).map((o) => <option key={o.id} value={o.id}>{o.code} · {o.name}</option>)}
            </select>
          </div>
          <form className="field" onSubmit={(e) => { e.preventDefault(); update({ q: search.trim() || undefined }); }}>
            <label htmlFor="pos-acc-q">Nom</label>
            <input id="pos-acc-q" type="search" value={search} onChange={(e) => setSearch(e.target.value)} />
          </form>
        </div>

        {accounts.error ? <PosErrorState error={accounts.error} onRetry={() => accounts.refetch()} list /> : (
          <>
            <DataTable caption="Comptes PDV" columns={columns} rows={accounts.data?.data} rowKey={(a) => a.id} loading={accounts.isFetching} empty="Aucun compte sur ces critères." />
            <Pagination meta={accounts.data?.meta} onPage={(p) => update({ page: String(p) })} />
          </>
        )}
      </div>

      {me?.permissions.includes('pos.manage') && !accounts.error && <CreateAccount />}
    </section>
  );
}

const EMPTY: NewPosAccount = { type: 'cashier', name: '', phone: '', email: '', outletId: '' };

/** Création : le compte reçoit par email un lien pour choisir son mot de passe ; il configurera son MFA à la connexion. */
function CreateAccount() {
  const create = useCreatePosAccount();
  const outlets = useAllPosOutlets();
  const navigate = useNavigate();
  const [form, setForm] = useState<NewPosAccount>(EMPTY);
  const key = useRef(newIdempotencyKey());
  const sending = useRef(false); // verrou immédiat contre le double clic
  const fieldErrors = create.error instanceof ApiError ? create.error.fieldErrors : {};
  const usable = (outlets.data ?? []).filter((o) => o.status !== 'closed');
  const incomplete = form.name.trim().length < 2 || !/^\d{8}$/.test(form.phone.replace(/\D/g, '').replace(/^509(?=\d{8}$)/, ''))
    || !form.email.includes('@') || (form.type === 'cashier' && form.outletId === '');

  function set<K extends keyof NewPosAccount>(field: K, value: NewPosAccount[K]) {
    setForm((f) => ({ ...f, [field]: value }));
  }

  function submit(e: FormEvent) {
    e.preventDefault();
    if (sending.current) return;
    sending.current = true;
    create.mutate({ ...form, name: form.name.trim(), email: form.email.trim(), idempotencyKey: key.current }, {
      onSuccess: (account) => navigate(`/admin/pos/accounts/${account.id}`, { state: { created: true } }),
      onError: (err) => {
        sending.current = false;
        if (err instanceof ApiError && err.status !== 0) key.current = newIdempotencyKey();
      },
    });
  }

  const field = (name: string) => ['field', fieldErrors[name] && 'field-invalid'].filter(Boolean).join(' ');

  return (
    <form className="admin-card stack" onSubmit={submit} noValidate aria-labelledby="pos-acc-create-title">
      <h2 id="pos-acc-create-title" className="card-title">Nouveau compte PDV</h2>
      <p className="muted small">Un lien pour choisir le mot de passe part par email. La double authentification (MFA) sera exigée à la première connexion.</p>
      {create.error !== null && !(create.error instanceof ApiError && create.error.code === 'validation_failed') && <ErrorAlert error={create.error} />}
      <div className="field">
        <label htmlFor="pos-acc-new-type">Type de compte</label>
        <select id="pos-acc-new-type" value={form.type} onChange={(e) => set('type', e.target.value as NewPosAccount['type'])}>
          <option value="cashier">Caissier</option>
          <option value="pos_admin">Admin PDV</option>
        </select>
      </div>
      <div className={field('name')}>
        <label htmlFor="pos-acc-new-name">Nom complet</label>
        <input id="pos-acc-new-name" value={form.name} maxLength={100} onChange={(e) => set('name', e.target.value)} />
        {fieldErrors.name && <small className="field-error" role="alert">{fieldErrors.name}</small>}
      </div>
      <div className={field('phone')}>
        <label htmlFor="pos-acc-new-phone">Téléphone (8 chiffres)</label>
        <input id="pos-acc-new-phone" inputMode="tel" value={form.phone} maxLength={20} onChange={(e) => set('phone', e.target.value)} />
        {fieldErrors.phone && <small className="field-error" role="alert">{fieldErrors.phone}</small>}
      </div>
      <div className={field('email')}>
        <label htmlFor="pos-acc-new-email">Email</label>
        <input id="pos-acc-new-email" type="email" value={form.email} maxLength={255} onChange={(e) => set('email', e.target.value)} />
        {fieldErrors.email && <small className="field-error" role="alert">{fieldErrors.email}</small>}
      </div>
      {form.type === 'cashier' ? (
        <div className={field('outlet_id')}>
          <label htmlFor="pos-acc-new-outlet">Point de vente du caissier</label>
          <select id="pos-acc-new-outlet" value={form.outletId} onChange={(e) => set('outletId', e.target.value)}>
            <option value="">Choisir…</option>
            {usable.map((o) => <option key={o.id} value={o.id}>{o.code} · {o.name}</option>)}
          </select>
          {fieldErrors.outlet_id && <small className="field-error" role="alert">{fieldErrors.outlet_id}</small>}
        </div>
      ) : (
        <p className="muted small">Un Admin PDV est rattaché à ses PDV quand vous le nommez depuis la fiche du PDV.</p>
      )}
      <div><Button type="submit" loading={create.isPending} disabled={incomplete}>Créer le compte</Button></div>
    </form>
  );
}

/** Fiche d'un compte PDV : transfert et statut d'un caissier, avec motif (pos.manage). */
export function PosAccountPage() {
  const { id = '' } = useParams();
  const account = usePosAccount(id);
  const { data: me } = useMe();
  const a = account.data;
  const canManage = !!me?.permissions.includes('pos.manage');
  const location = useLocation();
  const created = (location.state as { created?: boolean } | null)?.created === true;

  return (
    <section className="admin-page">
      <PageHeader
        back={{ to: '/admin/pos/accounts', label: 'Comptes PDV' }}
        title={a?.name ?? 'Compte PDV'}
        subtitle={a ? `${TYPE_LABELS[a.type]} · n° ${a.id}` : undefined}
        actions={a && <AccountState account={a} />}
      />
      <PosAdminNav />

      {created && <Alert tone="success" title="Compte créé">Un lien pour choisir le mot de passe a été envoyé par email.</Alert>}
      {account.isPending && <div className="table-state"><Spinner /></div>}
      {account.error && <PosErrorState error={account.error} onRetry={() => account.refetch()} />}

      {a && (
        <div className="detail-grid">
          <section className="admin-card">
            <h2 className="card-title">Informations</h2>
            <dl className="details">
              <dt>Type</dt><dd>{TYPE_LABELS[a.type]}</dd>
              <dt>Téléphone</dt><dd className="mono">{a.phone}</dd>
              <dt>Email</dt><dd>{a.email}</dd>
              <dt>Point(s) de vente</dt><dd>{outletsOf(a)}</dd>
              <dt>Double authentification</dt><dd>{a.mfa_enabled ? 'Configurée' : 'Pas encore configurée'}</dd>
              <dt>Créé le</dt><dd>{a.created_at ? dateTime(a.created_at) : '—'}</dd>
            </dl>
          </section>
          {canManage && a.type === 'cashier' && <CashierStatus account={a} />}
          {canManage && a.type === 'cashier' && <TransferCashier account={a} />}
        </div>
      )}
    </section>
  );
}

function CashierStatus({ account }: { account: AdminPosAccount }) {
  const change = useCashierStatus(account.id);
  const target = account.staff_status === 'disabled' ? 'active' : 'disabled';

  return (
    <section className="admin-card">
      <ReasonForm
        id="pos-acc-status"
        title={target === 'disabled' ? 'Désactiver le caissier' : 'Réactiver le caissier'}
        description={target === 'disabled'
          ? 'Il perd l’accès à l’espace Caissier dès sa prochaine action : plus de session ni d’opération.'
          : 'Il retrouve ses caisses et ses opérations permises.'}
        submitLabel={target === 'disabled' ? 'Désactiver' : 'Réactiver'}
        variant={target === 'disabled' ? 'danger' : 'primary'}
        successMessage="Statut modifié."
        onSubmit={(reason, idempotencyKey) => change.mutateAsync({ status: target, reason, idempotencyKey })}
      />
    </section>
  );
}

function TransferCashier({ account }: { account: AdminPosAccount }) {
  const transfer = useTransferCashier(account.id);
  const outlets = useAllPosOutlets();
  const [outletId, setOutletId] = useState('');
  const choices = (outlets.data ?? []).filter((o) => o.status !== 'closed' && o.id !== account.outlet?.id);

  return (
    <section className="admin-card">
      <ReasonForm
        id="pos-acc-transfer"
        title="Transférer dans un autre PDV"
        description="Il perd aussitôt ses caisses et leurs opérations permises ; l’Admin du nouveau PDV lui en attribuera. Une session ouverte doit d’abord être fermée."
        submitLabel="Transférer"
        incomplete={outletId === ''}
        successMessage="Caissier transféré."
        onSubmit={async (reason, idempotencyKey) => {
          await transfer.mutateAsync({ outletId, reason, idempotencyKey });
          setOutletId('');
        }}
      >
        <div className="field">
          <label htmlFor="pos-acc-transfer-outlet">Nouveau point de vente</label>
          <select id="pos-acc-transfer-outlet" value={outletId} onChange={(e) => setOutletId(e.target.value)}>
            <option value="">Choisir…</option>
            {choices.map((o) => <option key={o.id} value={o.id}>{o.code} · {o.name}</option>)}
          </select>
        </div>
      </ReasonForm>
    </section>
  );
}
