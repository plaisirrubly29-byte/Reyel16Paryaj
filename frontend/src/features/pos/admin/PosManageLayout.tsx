import { Link, NavLink, Outlet, useParams } from 'react-router-dom';
import { Alert } from '../../../shared/components/Alert';
import { usePosOutlets, type PosOutlet } from '../api/pos';
import { useOutletAlerts } from './api';
import '../components/alerts.css';

const STATUS_LABELS: Record<PosOutlet['status'], string> = {
  inactive: 'Pas encore ouvert',
  active: 'Ouvert',
  suspended: 'Suspendu',
  closed: 'Fermé définitivement',
};

/**
 * Espace de gestion d'un PDV par son Admin (V2-H21, spec § 7). Le lien n'apparaît que pour l'Admin de ce PDV ; l'API
 * refuse tout autre compte (Admin de ce PDV seulement, lu côté serveur), quel que soit l'identifiant de l'URL.
 */
export function PosManageLayout() {
  const { outletId = '' } = useParams();
  const outlets = usePosOutlets(); // déjà chargé par RequirePosAccount
  const outlet = outlets.data?.find((o) => o.id === outletId);
  const isAdmin = outlet?.role === 'pos_admin';
  const alerts = useOutletAlerts(outletId, isAdmin);
  const alertCount = alerts.data?.meta.count ?? 0;

  if (!outlet || !isAdmin) {
    return (
      <Alert tone="error" title="Accès réservé">
        Seul l’Admin de ce point de vente peut le gérer. <Link to="/pos">Retour à l’accueil</Link>
      </Alert>
    );
  }

  return (
    <div className="stack pos-manage">
      <Link to="/pos" className="pos-back-link">← Accueil</Link>
      <h1 className="pos-title">
        Gérer {outlet.name} <span className="muted">({outlet.code})</span>{' '}
        <span className={`pos-tag ${outlet.status === 'active' ? 'is-ok' : 'is-off'}`}>{STATUS_LABELS[outlet.status]}</span>
      </h1>
      {outlet.status === 'inactive' && (
        <Alert tone="info" title="Point de vente pas encore ouvert">
          Le Super Admin pourra l’ouvrir dès qu’une caisse active sera attribuée à un caissier actif.
        </Alert>
      )}
      {outlet.status === 'suspended' && (
        <Alert tone="warning" title="Point de vente suspendu">Aucune opération au guichet. Vous pouvez encore préparer les caisses.</Alert>
      )}
      {outlet.status === 'closed' && (
        <Alert tone="warning" title="Point de vente fermé définitivement">Plus aucune modification n’est possible.</Alert>
      )}
      <nav className="pos-tabs" aria-label="Gestion du point de vente">
        <NavLink to={`/pos/outlets/${outlet.id}/manage`} end>Caisses</NavLink>
        <NavLink to={`/pos/outlets/${outlet.id}/manage/staff`}>Caissiers</NavLink>
        <NavLink to={`/pos/outlets/${outlet.id}/manage/sessions`}>Sessions</NavLink>
        <NavLink to={`/pos/outlets/${outlet.id}/manage/operations`}>Opérations</NavLink>
        <NavLink to={`/pos/outlets/${outlet.id}/manage/statistics`}>Statistiques</NavLink>
        <NavLink to={`/pos/outlets/${outlet.id}/manage/alerts`}>
          Alertes
          {alertCount > 0 && <span className="pos-count" aria-label={`${alertCount} à surveiller`}>{alertCount}</span>}
        </NavLink>
        <NavLink to={`/pos/outlets/${outlet.id}/manage/audit`}>Audit</NavLink>
      </nav>
      <Outlet context={outlet} />
    </div>
  );
}

