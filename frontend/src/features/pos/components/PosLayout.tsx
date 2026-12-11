import { Link, Outlet } from 'react-router-dom';
import { BRAND_LOGO_SMALL_URL } from '../../../app/layouts/BrandLogo';
import { useMe } from '../../auth/api/auth';
import { PosIdleGuard } from './PosIdleGuard';
import { RequirePosAccount } from './RequirePosAccount';
import { usePosSignOut } from './usePosSignOut';
import '../pos.css';

/** Habillage de l'espace Caissier : en-tête compact (lisible sur le H10), compte connecté, déconnexion. */
export function PosLayout() {
  const { data: user } = useMe();
  const signOut = usePosSignOut();

  return (
    <div className="pos-shell">
      <header className="pos-header">
        <Link to="/pos" className="pos-brand">
          <img src={BRAND_LOGO_SMALL_URL} alt="" width={32} height={32} />
          <span>Point de vente</span>
        </Link>
        {user && (
          <div className="pos-user">
            <span>{user.name}</span>
            {/* Connexion neutre d'abord, puis fin de session (usePosSignOut) : la personne suivante n'hérite pas de la page. */}
            <button type="button" className="pos-logout" onClick={() => signOut()}>
              Déconnexion
            </button>
          </div>
        )}
      </header>
      <main className="pos-main">
        <RequirePosAccount>
          <Outlet />
        </RequirePosAccount>
        <PosIdleGuard />
      </main>
    </div>
  );
}
