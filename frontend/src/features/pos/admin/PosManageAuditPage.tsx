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
  'pos.withdrawal_code_checked': 'Code de retrait lu',
  'pos.withdrawal_code_refused': 'Code de retrait refusé',
  'pos.withdrawal_codes_locked': 'Saisie des codes de retrait bloquée',
  'pos.withdrawal_codes_unlocked': 'Saisie des codes de retrait débloquée par l’Admin',
  'pos.withdrawal_approval_requested': 'Validation d’un retrait demandée',
  'pos.withdrawal_approval_approved': 'Retrait validé par l’Admin',
  'pos.withdrawal_approval_refused': 'Retrait refusé par l’Admin',
  'pos.admin_action_refused': 'Action de l’Admin refusée par le serveur',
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

type Filters = { action: string; registerId: string; actorId: string; reference: string; from: string; to: string };

const EMPTY: Filters = { action: '', registerId: '', actorId: '', reference: '', from: '', to: '' };

const sameFilters = (a: Filters, b: Filters) => (Object.keys(EMPTY) as (keyof Filters)[]).every((k) => a[k].trim() === b[k].trim());

/**
 * Audit du PDV (spec § 10.3) : lecture seule, filtres. Chaque lecture est journalisée par le serveur (pos.audit_viewed) :
 * les filtres se règlent en brouillon et partent ensemble avec « Appliquer les filtres » (une recherche = une lecture) ;
 * sinon la liste ne se relit qu'au changement de page ou avec « Actualiser ».
 */
export function PosManageAuditPage() {
  const outlet = useManagedOutlet();
  const registers = useOutletRegisters(outlet.id);
  const staff = useOutletStaff(outlet.id);
  const [draft, setDraft] = useState<Filters>(EMPTY);
  const [applied, setApplied] = useState<Filters>(EMPTY);
  const [page, setPage] = useState(1);
  const audit = useOutletAudit(outlet.id, {
    action: applied.action || undefined, registerId: applied.registerId || undefined, actorId: applied.actorId || undefined,
    reference: applied.reference.trim() || undefined, ...validPeriod(applied.from, applied.to), page,
  });
  const pending = !sameFilters(draft, applied);
  const set = (key: keyof Filters) => (value: string) => setDraft((d) => ({ ...d, [key]: value }));

  function apply(e: FormEvent) {
    e.preventDefault();
    if (!pending) return;
    setApplied({ ...draft, reference: draft.reference.trim() });
    setPage(1);
  }

  function clear() {
    setDraft(EMPTY);
    setApplied(EMPTY);
    setPage(1);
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
      <form className="stack" onSubmit={apply} role="search" aria-label="Filtres du journal d’audit">
        <div className="pos-filters">
          <div className="field">
            <label htmlFor="pos-audit-action">Action</label>
            <select id="pos-audit-action" value={draft.action} onChange={(e) => set('action')(e.target.value)}>
              <option value="">Toutes</option>
              {Object.entries(ACTION_LABELS).map(([code, label]) => <option key={code} value={code}>{label}</option>)}
            </select>
          </div>
          <div className="field">
            <label htmlFor="pos-audit-register">Caisse</label>
            <select id="pos-audit-register" value={draft.registerId} onChange={(e) => set('registerId')(e.target.value)}>
              <option value="">Toutes</option>
              {registers.data?.map((r) => <option key={r.id} value={r.id}>{r.code} · {r.name}</option>)}
            </select>
          </div>
          <div className="field">
            <label htmlFor="pos-audit-actor">Caissier</label>
            <select id="pos-audit-actor" value={draft.actorId} onChange={(e) => set('actorId')(e.target.value)}>
              <option value="">Tous</option>
              {staff.data?.map((c) => <option key={c.id} value={c.id}>{c.name ?? `n° ${c.id}`}</option>)}
            </select>
          </div>
          <PeriodFields id="pos-audit" from={draft.from} to={draft.to} onFrom={set('from')} onTo={set('to')} />
          <div className="field">
            <label htmlFor="pos-audit-reference">Référence du reçu</label>
            <input id="pos-audit-reference" value={draft.reference} maxLength={64} onChange={(e) => set('reference')(e.target.value)}
              placeholder="POS-…" aria-describedby="pos-audit-reference-hint" />
            <small id="pos-audit-reference-hint" className="field-hint">
              Numéro imprimé sur le reçu (aussi dans l’onglet Opérations). Seules les opérations au guichet en ont un.
            </small>
          </div>
        </div>
        <p className="muted small">Chaque consultation de l’audit est elle-même enregistrée : réglez vos filtres, puis appliquez-les en une fois.</p>
        <div className="pos-inline-actions">
          <Button type="submit" disabled={!pending}>Appliquer les filtres</Button>
          <Button variant="ghost" onClick={clear} disabled={sameFilters(draft, EMPTY) && sameFilters(applied, EMPTY)}>Effacer les filtres</Button>
          <Button variant="secondary" loading={audit.isFetching} onClick={() => audit.refetch()}>Actualiser</Button>
          {pending && <span className="text-danger small" role="status">Filtres modifiés, non appliqués.</span>}
        </div>
      </form>
      <ErrorAlert error={audit.error} onRetry={() => audit.refetch()} />
      <DataTable caption="Journal d’audit du point de vente" columns={columns} rows={audit.data?.data} rowKey={(e) => e.id} loading={audit.isFetching && !audit.data} empty="Aucune entrée pour ces critères." />
      <Pagination meta={audit.data?.meta} onPage={setPage} />
    </section>
  );
}
