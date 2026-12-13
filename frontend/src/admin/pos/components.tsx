import { Link, useLocation } from 'react-router-dom';
import { ApiError } from '../../shared/api/client';
import { Alert } from '../../shared/components/Alert';
import { ErrorAlert } from '../../shared/components/ErrorAlert';
import { OUTLET_STATUS_LABELS, OUTLET_STATUS_TONES, usePosAlertsGlobal, type OutletStatus } from './api';
import '../../features/pos/components/alerts.css';

const LINKS = [
  { to: '/admin/pos', label: 'Points de vente', match: (p: string) => p === '/admin/pos' || p.startsWith('/admin/pos/outlets') },
  { to: '/admin/pos/sessions', label: 'Sessions de caisse', match: (p: string) => p.startsWith('/admin/pos/sessions') },
  { to: '/admin/pos/operations', label: 'Opérations', match: (p: string) => p.startsWith('/admin/pos/operations') },
  { to: '/admin/pos/statistics', label: 'Statistiques', match: (p: string) => p.startsWith('/admin/pos/statistics') },
  { to: '/admin/pos/alerts', label: 'Alertes', match: (p: string) => p.startsWith('/admin/pos/alerts') },
  { to: '/admin/pos/accounts', label: 'Comptes PDV', match: (p: string) => p.startsWith('/admin/pos/accounts') },
  { to: '/admin/pos/settings', label: 'Paramètres', match: (p: string) => p.startsWith('/admin/pos/settings') },
];

/** Sous-navigation de la section Points de vente. */
export function PosAdminNav() {
  const { pathname } = useLocation();
  const alerts = usePosAlertsGlobal();
  const count = alerts.data?.meta.count ?? 0;
  return (
    <nav className="subnav" aria-label="Points de vente">
      {LINKS.map((l) => {
        const active = l.match(pathname);
        return (
          <Link key={l.to} to={l.to} className={active ? 'active' : undefined} aria-current={active ? 'page' : undefined}>
            {l.label}
            {l.to === '/admin/pos/alerts' && count > 0 && <span className="pos-count" aria-label={`${count} à surveiller`}>{count}</span>}
          </Link>
        );
      })}
    </nav>
  );
}

export function OutletStatusBadge({ status }: { status: OutletStatus }) {
  return <span className={`badge ${OUTLET_STATUS_TONES[status]}`}>{OUTLET_STATUS_LABELS[status]}</span>;
}

/**
 * Erreur d'un écran PDV. Toutes les routes /admin/pos répondent 404 quand le module est éteint sur le serveur
 * (PDV_ENABLED=false, V2-H01) : on le dit clairement au lieu d'un « introuvable » trompeur sur une liste.
 */
export function PosErrorState({ error, onRetry, list = false }: { error: unknown; onRetry?: () => void; list?: boolean }) {
  if (list && error instanceof ApiError && error.status === 404) {
    return (
      <Alert tone="info" title="Module Points de vente éteint">
        Le module n’est pas activé sur ce serveur. Il s’allume avec l’interrupteur PDV_ENABLED, après la validation de D-22.
      </Alert>
    );
  }
  return <ErrorAlert error={error} onRetry={onRetry} />;
}
