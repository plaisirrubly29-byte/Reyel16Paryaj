import { useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { DataTable, type Column } from '../../shared/components/DataTable';
import { Pagination } from '../../shared/components/Pagination';
import { formatMoney } from '../../shared/format/money';
import { OPERATION_LABELS } from '../../features/pos/labels';
import { dateTime } from '../api/events';
import { PageHeader } from '../components/PageHeader';
import { FINANCIAL_OPERATIONS, useAllPosOutlets, usePosOperations, type AdminPosOperation, type FinancialOperation } from './api';
import { PosAdminNav, PosErrorState } from './components';

const DATE = /^\d{4}-\d{2}-\d{2}$/;

const columns: Column<AdminPosOperation>[] = [
  {
    key: 'operation',
    header: 'Opération',
    render: (o) => (
      <div className="cell-stack">
        <span className="mono">{o.reference}</span>
        <span className="muted small">{OPERATION_LABELS[o.type]} · {dateTime(o.created_at)}</span>
      </div>
    ),
  },
  {
    key: 'outlet',
    header: 'Point de vente',
    render: (o) => <Link to={`/admin/pos/outlets/${o.outlet.id}`}><span className="mono">{o.outlet.code ?? o.outlet.id}</span> · {o.outlet.name}</Link>,
  },
  { key: 'register', header: 'Caisse', render: (o) => <Link to={`/admin/pos/sessions/${o.session_id}`} className="mono">{o.register.code ?? o.register.id}</Link> },
  { key: 'cashier', header: 'Caissier', render: (o) => o.cashier.name ?? `n° ${o.cashier.id}` },
  { key: 'amount', header: 'Montant', align: 'right', render: (o) => formatMoney({ minor: o.amount_minor, currency: o.currency }) },
];

/**
 * Journal des opérations au guichet de tous les PDV (V2-H20, pos.view), lecture seule, plus récentes d'abord. Seules les
 * opérations réussies y figurent : un refus est annulé et tracé dans l'Audit Log. Filtres dans l'URL.
 */
export function PosOperationsPage() {
  const [params, setParams] = useSearchParams();
  const outletId = /^\d+$/.test(params.get('outlet_id') ?? '') ? params.get('outlet_id')! : undefined;
  const type = FINANCIAL_OPERATIONS.includes(params.get('type') as FinancialOperation) ? (params.get('type') as FinancialOperation) : undefined;
  const reference = params.get('reference')?.trim() || undefined;
  const from = DATE.test(params.get('from') ?? '') ? params.get('from')! : undefined;
  const to = DATE.test(params.get('to') ?? '') ? params.get('to')! : undefined;
  const page = Math.max(1, Number(params.get('page')) || 1);
  const operations = usePosOperations({ outletId, type, reference, from, to, page });
  const outlets = useAllPosOutlets(!operations.error);
  const [search, setSearch] = useState(reference ?? '');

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
      <PageHeader
        title="Opérations au guichet"
        subtitle="Dépôts et autres opérations encaissées dans les points de vente. Lecture seule ; les opérations refusées sont dans le journal d’audit."
      />
      <PosAdminNav />

      <div className="admin-card">
        <div className="filters">
          <div className="field">
            <label htmlFor="pos-ops-outlet">Point de vente</label>
            <select id="pos-ops-outlet" value={outletId ?? ''} onChange={(e) => update({ outlet_id: e.target.value || undefined })}>
              <option value="">Tous les PDV</option>
              {(outlets.data ?? []).map((o) => <option key={o.id} value={o.id}>{o.code} · {o.name}</option>)}
            </select>
          </div>
          <div className="field">
            <label htmlFor="pos-ops-type">Opération</label>
            <select id="pos-ops-type" value={type ?? ''} onChange={(e) => update({ type: e.target.value || undefined })}>
              <option value="">Toutes</option>
              {FINANCIAL_OPERATIONS.map((op) => <option key={op} value={op}>{OPERATION_LABELS[op]}</option>)}
            </select>
          </div>
          <div className="field">
            <label htmlFor="pos-ops-from">Du</label>
            <input id="pos-ops-from" type="date" value={from ?? ''} onChange={(e) => update({ from: e.target.value || undefined })} />
          </div>
          <div className="field">
            <label htmlFor="pos-ops-to">Au</label>
            <input id="pos-ops-to" type="date" value={to ?? ''} onChange={(e) => update({ to: e.target.value || undefined })} />
          </div>
          <form className="field" onSubmit={(e) => { e.preventDefault(); update({ reference: search.trim() || undefined }); }}>
            <label htmlFor="pos-ops-reference">Référence du reçu</label>
            <input id="pos-ops-reference" type="search" placeholder="POS-…" value={search} onChange={(e) => setSearch(e.target.value)} />
          </form>
        </div>

        {operations.error ? <PosErrorState error={operations.error} onRetry={() => operations.refetch()} list /> : (
          <>
            <DataTable
              caption="Opérations au guichet"
              columns={columns}
              rows={operations.data?.data}
              rowKey={(o) => o.id}
              loading={operations.isFetching}
              empty={reference ? 'Aucune opération avec cette référence.' : 'Aucune opération sur ces critères.'}
            />
            <Pagination meta={operations.data?.meta} onPage={(p) => update({ page: String(p) })} />
          </>
        )}
      </div>
    </section>
  );
}
