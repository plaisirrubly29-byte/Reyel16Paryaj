import { useRef, useState, type FormEvent } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { ApiError, newIdempotencyKey } from '../../shared/api/client';
import { Button } from '../../shared/components/Button';
import { DataTable, type Column } from '../../shared/components/DataTable';
import { ErrorAlert } from '../../shared/components/ErrorAlert';
import { Pagination } from '../../shared/components/Pagination';
import { useMe } from '../../features/auth/api/auth';
import { PageHeader } from '../components/PageHeader';
import { OUTLET_STATUSES, OUTLET_STATUS_LABELS, useCreateOutlet, usePosOutlets, type AdminPosOutlet, type OutletStatus } from './api';
import { OutletStatusBadge, PosAdminNav, PosErrorState } from './components';

const columns: Column<AdminPosOutlet>[] = [
  {
    key: 'outlet',
    header: 'Point de vente',
    render: (o) => (
      <div className="cell-stack">
        <Link to={`/admin/pos/outlets/${o.id}`} className="mono">{o.code}</Link>
        <span className="small">{o.name}</span>
      </div>
    ),
  },
  { key: 'admin', header: 'Admin PDV', render: (o) => o.admin?.name ?? <span className="muted">Aucun</span> },
  { key: 'registers', header: 'Caisses', align: 'right', render: (o) => o.registers_count ?? '—' },
  { key: 'cashiers', header: 'Caissiers', align: 'right', render: (o) => o.cashiers_count ?? '—' },
  { key: 'status', header: 'Statut', render: (o) => <OutletStatusBadge status={o.status} /> },
];

/** Liste des points de vente (V2-H20, pos.view) ; création réservée à pos.manage. Filtres dans l'URL. */
export function PosOutletsPage() {
  const { data: me } = useMe();
  const [params, setParams] = useSearchParams();
  const status = OUTLET_STATUSES.includes(params.get('status') as OutletStatus) ? (params.get('status') as OutletStatus) : undefined;
  const q = params.get('q')?.trim() || undefined;
  const page = Math.max(1, Number(params.get('page')) || 1);
  const outlets = usePosOutlets({ status, q, page });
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
      <PageHeader title="Points de vente" subtitle="Points de vente physiques, leurs caisses et leurs caissiers. Un PDV est créé inactif ; il s’ouvre quand il est prêt." />
      <PosAdminNav />

      <div className="admin-card">
        <div className="filters">
          <div className="field">
            <label htmlFor="pos-status">Statut</label>
            <select id="pos-status" value={status ?? ''} onChange={(e) => update({ status: e.target.value || undefined })}>
              <option value="">Tous les statuts</option>
              {OUTLET_STATUSES.map((s) => <option key={s} value={s}>{OUTLET_STATUS_LABELS[s]}</option>)}
            </select>
          </div>
          <form className="field" onSubmit={(e) => { e.preventDefault(); update({ q: search.trim() || undefined }); }}>
            <label htmlFor="pos-q">Recherche</label>
            <input id="pos-q" type="search" placeholder="Code ou nom" value={search} onChange={(e) => setSearch(e.target.value)} />
          </form>
        </div>

        {outlets.error ? <PosErrorState error={outlets.error} onRetry={() => outlets.refetch()} list /> : (
          <>
            <DataTable
              caption="Points de vente"
              columns={columns}
              rows={outlets.data?.data}
              rowKey={(o) => o.id}
              loading={outlets.isFetching}
              empty={q || status ? 'Aucun point de vente sur ces critères.' : 'Aucun point de vente pour l’instant.'}
            />
            <Pagination meta={outlets.data?.meta} onPage={(p) => update({ page: String(p) })} />
          </>
        )}
      </div>

      {me?.permissions.includes('pos.manage') && !outlets.error && <CreateOutlet />}
    </section>
  );
}

/** Création d'un PDV : inactif, code PDV-0001 donné par le serveur (V2-H05). */
function CreateOutlet() {
  const create = useCreateOutlet();
  const navigate = useNavigate();
  const [name, setName] = useState('');
  const [address, setAddress] = useState('');
  const key = useRef(newIdempotencyKey());
  // Verrou immédiat : isPending n'est à jour qu'au rendu suivant, trop tard pour un double clic.
  const sending = useRef(false);
  const fieldErrors = create.error instanceof ApiError ? create.error.fieldErrors : {};

  function submit(e: FormEvent) {
    e.preventDefault();
    if (sending.current) return; // double clic : une seule création
    sending.current = true;
    create.mutate({ name: name.trim(), address, idempotencyKey: key.current }, {
      // Succès : on quitte la page, le verrou reste fermé (un clic de plus ne recrée rien).
      onSuccess: (outlet) => navigate(`/admin/pos/outlets/${outlet.id}`),
      onError: (err) => {
        sending.current = false;
        if (err instanceof ApiError && err.status !== 0) key.current = newIdempotencyKey();
      },
    });
  }

  return (
    <form className="admin-card stack" onSubmit={submit} noValidate aria-labelledby="pos-create-title">
      <h2 id="pos-create-title" className="card-title">Nouveau point de vente</h2>
      <p className="muted small">Il est créé <strong>inactif</strong>. Pour l’ouvrir, il lui faudra un Admin PDV, un caissier actif et une caisse active attribuée.</p>
      {create.error !== null && !(create.error instanceof ApiError && create.error.code === 'validation_failed') && <ErrorAlert error={create.error} />}
      <div className={['field', fieldErrors.name && 'field-invalid'].filter(Boolean).join(' ')}>
        <label htmlFor="pos-create-name">Nom</label>
        <input id="pos-create-name" value={name} maxLength={100} onChange={(e) => setName(e.target.value)} />
        {fieldErrors.name && <small className="field-error" role="alert">{fieldErrors.name}</small>}
      </div>
      <div className={['field', fieldErrors.address && 'field-invalid'].filter(Boolean).join(' ')}>
        <label htmlFor="pos-create-address">Adresse (facultative)</label>
        <input id="pos-create-address" value={address} maxLength={255} onChange={(e) => setAddress(e.target.value)} />
        {fieldErrors.address && <small className="field-error" role="alert">{fieldErrors.address}</small>}
      </div>
      <div>
        <Button type="submit" loading={create.isPending} disabled={name.trim().length < 2}>Créer le point de vente</Button>
      </div>
    </form>
  );
}
