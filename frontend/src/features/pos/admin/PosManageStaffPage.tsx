import { ErrorAlert } from '../../../shared/components/ErrorAlert';
import { Spinner } from '../../../shared/components/Spinner';
import { useOutletRegisters, useOutletStaff } from './api';
import { useManagedOutlet } from './useManagedOutlet';

/**
 * Caissiers rattachés au PDV, avec leur statut et leurs caisses (lecture seule). Créer, transférer, désactiver un
 * compte caissier reste au Super Admin (spec § 1.2) : l'Admin PDV attribue seulement les caisses.
 */
export function PosManageStaffPage() {
  const outlet = useManagedOutlet();
  const staff = useOutletStaff(outlet.id);
  const registers = useOutletRegisters(outlet.id);
  const codes = new Map(registers.data?.map((r) => [r.id, r.code]));

  return (
    <section className="pos-panel stack" aria-labelledby="pos-staff-title">
      <h2 id="pos-staff-title">Caissiers du point de vente</h2>
      <p className="muted small">
        Les comptes caissiers sont créés, transférés et désactivés par le Super Admin. Vous attribuez leurs caisses dans l’onglet Caisses.
      </p>
      {staff.isPending && <div className="pos-state"><Spinner /></div>}
      <ErrorAlert error={staff.error} onRetry={() => staff.refetch()} />
      {staff.data?.length === 0 && <p className="muted">Aucun caissier rattaché à ce point de vente. Demandez au Super Admin d’en créer un.</p>}
      {!!staff.data?.length && (
        <ul className="pos-staff">
          {staff.data.map((s) => (
            <li key={s.id}>
              <strong>{s.name ?? `Compte n° ${s.id}`}</strong>{' '}
              <span className={`pos-tag ${s.status === 'active' ? 'is-ok' : 'is-off'}`}>{s.status === 'active' ? 'Actif' : 'Désactivé'}</span>
              <div className="muted small">
                {s.register_ids.length ? `Caisses : ${s.register_ids.map((id) => codes.get(id) ?? `n° ${id}`).join(', ')}` : 'Aucune caisse attribuée'}
              </div>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}
