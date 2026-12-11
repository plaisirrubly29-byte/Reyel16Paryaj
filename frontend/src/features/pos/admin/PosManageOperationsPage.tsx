import { useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { dateTime } from '../../../admin/api/events';
import { FINANCIAL_OPERATIONS, type FinancialOperation } from '../../../admin/pos/api';
import { DataTable, type Column } from '../../../shared/components/DataTable';
import { ErrorAlert } from '../../../shared/components/ErrorAlert';
import { Pagination } from '../../../shared/components/Pagination';
import { formatMoney } from '../../../shared/format/money';
import { OPERATION_LABELS } from '../labels';
import { useOutletOperations, useOutletRegisters, useOutletStaff, type OutletOperation } from './api';
import { PeriodFields } from './PeriodFields';
import { validPeriod } from './period';
import { useManagedOutlet } from './useManagedOutlet';

/**
 * Journal des opérations au guichet du PDV (V2-H21) : lecture seule, opérations réussies seulement. Un refus est
 * annulé et tracé dans l'onglet Audit.
 */
export function PosManageOperationsPage() {
  const outlet = useManagedOutlet();
  const registers = useOutletRegisters(outlet.id);
  const staff = useOutletStaff(outlet.id);
  const [registerId, setRegisterId] = useState('');
  const [cashierId, setCashierId] = useState('');
  const [type, setType] = useState<'' | FinancialOperation>('');
  const [search, setSearch] = useState('');
  const [reference, setReference] = useState('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [page, setPage] = useState(1);
  const operations = useOutletOperations(outlet.id, {
    registerId: registerId || undefined, cashierId: cashierId || undefined, type: type || undefined,
    reference: reference || undefined, ...validPeriod(from, to), page,
  });
  const reset = <T,>(set: (v: T) => void) => (v: T) => { set(v); setPage(1); };

  function searchReference(e: FormEvent) {
    e.preventDefault();
    reset(setReference)(search.trim());
  }

  const columns: Column<OutletOperation>[] = [
    { key: 'date', header: 'Date', render: (o) => dateTime(o.created_at) },
    { key: 'type', header: 'Opération', render: (o) => OPERATION_LABELS[o.type] },
    { key: 'amount', header: 'Montant', align: 'right', render: (o) => formatMoney({ minor: o.amount_minor, currency: o.currency }) },
    { key: 'register', header: 'Caisse', render: (o) => o.register.code ?? '—' },
    { key: 'cashier', header: 'Caissier', render: (o) => o.cashier.name ?? `n° ${o.cashier.id}` },
    { key: 'reference', header: 'Reçu', render: (o) => <span className="mono small">{o.reference}</span> },
    { key: 'session', header: 'Session', render: (o) => <Link to={`/pos/outlets/${outlet.id}/manage/sessions/${o.session_id}`}>Voir</Link> },
  ];

  return (
    <section className="pos-panel stack" aria-labelledby="pos-operations-title">
      <h2 id="pos-operations-title">Opérations au guichet</h2>
      <p className="muted small">Opérations réussies seulement. Les opérations refusées figurent dans l’onglet Audit.</p>
      <div className="pos-filters">
        <div className="field">
          <label htmlFor="pos-ops-register">Caisse</label>
          <select id="pos-ops-register" value={registerId} onChange={(e) => reset(setRegisterId)(e.target.value)}>
            <option value="">Toutes</option>
            {registers.data?.map((r) => <option key={r.id} value={r.id}>{r.code} · {r.name}</option>)}
          </select>
        </div>
        <div className="field">
          <label htmlFor="pos-ops-cashier">Caissier</label>
          <select id="pos-ops-cashier" value={cashierId} onChange={(e) => reset(setCashierId)(e.target.value)}>
            <option value="">Tous</option>
            {staff.data?.map((c) => <option key={c.id} value={c.id}>{c.name ?? `n° ${c.id}`}</option>)}
          </select>
        </div>
        <div className="field">
          <label htmlFor="pos-ops-type">Opération</label>
          <select id="pos-ops-type" value={type} onChange={(e) => reset(setType)(e.target.value as typeof type)}>
            <option value="">Toutes</option>
            {FINANCIAL_OPERATIONS.map((op) => <option key={op} value={op}>{OPERATION_LABELS[op]}</option>)}
          </select>
        </div>
        <PeriodFields id="pos-ops" from={from} to={to} onFrom={reset(setFrom)} onTo={reset(setTo)} />
        <form className="field" onSubmit={searchReference} role="search" aria-label="Recherche par reçu">
          <label htmlFor="pos-ops-reference">Référence du reçu</label>
          <input id="pos-ops-reference" value={search} maxLength={24} onChange={(e) => setSearch(e.target.value)} placeholder="POS-…" />
        </form>
      </div>
      <ErrorAlert error={operations.error} onRetry={() => operations.refetch()} />
      <DataTable caption="Opérations au guichet du point de vente" columns={columns} rows={operations.data?.data} rowKey={(o) => o.id} loading={operations.isFetching && !operations.data} empty="Aucune opération pour ces critères." />
      <Pagination meta={operations.data?.meta} onPage={setPage} />
    </section>
  );
}
