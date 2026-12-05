import { useState, type FormEvent } from 'react';
import { dateTime } from '../../../admin/api/events';
import { Button } from '../../../shared/components/Button';
import { DataTable, type Column } from '../../../shared/components/DataTable';
import { ErrorAlert } from '../../../shared/components/ErrorAlert';
import { Pagination } from '../../../shared/components/Pagination';
import { useOutletAudit, useOutletRegisters, useOutletStaff, type OutletAuditEntry } from './api';
import { PeriodFields } from './PeriodFields';
import { validPeriod } from './period';
import { useManagedOutlet } from './useManagedOutlet';

/** Libellés des actions que l'Admin PDV peut voir (les événements réservés au Super Admin sont filtrés par le serveur). */
const ACTION_LABELS: Record<string, string> = {
  'pos.register_created': 'Caisse créée',
  'pos.register_updated': 'Caisse modifiée',
  'pos.register_status_changed': 'Caisse activée ou désactivée',
  'pos.assignment_changed': 'Caissier attribué ou opérations changées',
  'pos.assignment_removed': 'Caissier retiré d’une caisse',
  'pos.register_blocked': 'Caisse bloquée',
  'pos.register_unblocked': 'Blocage levé',
  'pos.session_opened': 'Session ouverte',
  'pos.session_closed': 'Session fermée',
  'pos.session_force_closed': 'Session fermée de force',
  'pos.deposit': 'Dépôt',
  'pos.withdrawal': 'Retrait',
  'pos.bet': 'Pari',
  'pos.payout': 'Paiement des gains',
  'pos.cancel': 'Annulation',
  'pos.operation_refused': 'Opération refusée',
  'pos.customer_lookup': 'Recherche d’un compte client',
  'pos.access_denied': 'Accès refusé',
  'pos.cashier_transferred': 'Caissier transféré',
  'pos.staff_status_changed': 'Caissier activé ou désactivé',
  'pos.outlet_status_changed': 'Statut du point de vente changé',
  'pos.outlet_admin_changed': 'Admin du point de vente changé',
  'pos.outlet_updated': 'Point de vente modifié',
};

const RESULT_LABELS: Record<string, string> = { success: 'Réussi', refused: 'Refusé', failed: 'Échec' };

/** Avant → après, en clair (valeurs simples ; le reste en JSON). */
function changes(entry: OutletAuditEntry): string | null {
  const keys = [...new Set([...Object.keys(entry.before ?? {}), ...Object.keys(entry.after ?? {})])];
  if (keys.length === 0) return null;
  const show = (v: unknown) => (v === null || v === undefined ? '—' : typeof v === 'object' ? JSON.stringify(v) : String(v));

  return keys.map((k) => `${k} : ${show(entry.before?.[k])} → ${show(entry.after?.[k])}`).join(' ; ');
}

/**
 * Audit du PDV (spec § 10.3) : lecture seule, filtres. Chaque lecture est journalisée par le serveur : la liste ne se
 * recharge que sur demande (filtre, page, « Actualiser »).
 */
export function PosManageAuditPage() {
  const outlet = useManagedOutlet();
  const registers = useOutletRegisters(outlet.id);
  const staff = useOutletStaff(outlet.id);
  const [action, setAction] = useState('');
  const [registerId, setRegisterId] = useState('');
  const [actorId, setActorId] = useState('');
  const [search, setSearch] = useState('');
  const [reference, setReference] = useState('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [page, setPage] = useState(1);
  const audit = useOutletAudit(outlet.id, {
    action: action || undefined, registerId: registerId || undefined, actorId: actorId || undefined,
    reference: reference || undefined, ...validPeriod(from, to), page,
  });
  const reset = <T,>(set: (v: T) => void) => (v: T) => { set(v); setPage(1); };

  function searchReference(e: FormEvent) {
    e.preventDefault();
    reset(setReference)(search.trim());
  }

  const columns: Column<OutletAuditEntry>[] = [
    { key: 'date', header: 'Date', render: (e) => dateTime(e.created_at) },
    {
      key: 'action',
      header: 'Action',
      render: (e) => (
        <div className="cell-stack">
          <span>{ACTION_LABELS[e.action] ?? e.action}</span>
          {e.result && e.result !== 'success' && <span className="text-danger small">{RESULT_LABELS[e.result] ?? e.result}</span>}
        </div>
      ),
    },
    { key: 'actor', header: 'Par', render: (e) => (e.actor ? e.actor.name ?? `n° ${e.actor.id}` : 'Système') },
    { key: 'register', header: 'Caisse', render: (e) => e.register?.code ?? '—' },
    {
      key: 'details',
      header: 'Détails',
      render: (e) => (
        <div className="cell-stack small">
          {e.reference && <span className="mono">{e.reference}</span>}
          {e.reason && <span>Motif : {e.reason}</span>}
          {changes(e) && <span className="muted">{changes(e)}</span>}
        </div>
      ),
    },
  ];

  return (
    <section className="pos-panel stack" aria-labelledby="pos-audit-title">
      <h2 id="pos-audit-title">Journal d’audit</h2>
      <p className="muted small">Lecture seule. Personne ne peut modifier ni supprimer une entrée.</p>
      <div className="pos-filters">
        <div className="field">
          <label htmlFor="pos-audit-action">Action</label>
          <select id="pos-audit-action" value={action} onChange={(e) => reset(setAction)(e.target.value)}>
            <option value="">Toutes</option>
            {Object.entries(ACTION_LABELS).map(([code, label]) => <option key={code} value={code}>{label}</option>)}
          </select>
        </div>
        <div className="field">
          <label htmlFor="pos-audit-register">Caisse</label>
          <select id="pos-audit-register" value={registerId} onChange={(e) => reset(setRegisterId)(e.target.value)}>
            <option value="">Toutes</option>
            {registers.data?.map((r) => <option key={r.id} value={r.id}>{r.code} · {r.name}</option>)}
          </select>
        </div>
        <div className="field">
          <label htmlFor="pos-audit-actor">Caissier</label>
          <select id="pos-audit-actor" value={actorId} onChange={(e) => reset(setActorId)(e.target.value)}>
            <option value="">Tous</option>
            {staff.data?.map((c) => <option key={c.id} value={c.id}>{c.name ?? `n° ${c.id}`}</option>)}
          </select>
        </div>
        <PeriodFields id="pos-audit" from={from} to={to} onFrom={reset(setFrom)} onTo={reset(setTo)} />
        <form className="field" onSubmit={searchReference} role="search" aria-label="Recherche par référence">
          <label htmlFor="pos-audit-reference">Référence</label>
          <input id="pos-audit-reference" value={search} maxLength={64} onChange={(e) => setSearch(e.target.value)} />
        </form>
      </div>
      <div><Button variant="secondary" loading={audit.isFetching} onClick={() => audit.refetch()}>Actualiser</Button></div>
      <ErrorAlert error={audit.error} onRetry={() => audit.refetch()} />
      <DataTable caption="Journal d’audit du point de vente" columns={columns} rows={audit.data?.data} rowKey={(e) => e.id} loading={audit.isFetching && !audit.data} empty="Aucune entrée pour ces critères." />
      <Pagination meta={audit.data?.meta} onPage={setPage} />
    </section>
  );
}
