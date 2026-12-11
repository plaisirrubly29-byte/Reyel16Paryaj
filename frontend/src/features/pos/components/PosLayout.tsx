import { Link, Outlet, useNavigate } from 'react-router-dom';
import { BRAND_LOGO_SMALL_URL } from '../../../app/layouts/BrandLogo';
import { useLogout, useMe } from '../../auth/api/auth';
import { RequirePosAccount } from './RequirePosAccount';
import '../pos.css';

/** Habillage de l'espace Caissier : en-tête compact (lisible sur le H10), compte connecté, déconnexion. */
export function PosLayout() {
  const { data: user } = useMe();
  const logout = useLogout();
  const navigate = useNavigate();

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
            <button
              type="button"
              className="pos-logout"
              disabled={logout.isPending}
              onClick={() => {
                // D'abord la connexion neutre, puis la déconnexion : sinon la garde de l'espace voit la session vidée et
                // renvoie vers /pos/login?redirect=<page quittée>, et la personne suivante (un caissier) atterrit sur la
                // page de l'utilisateur précédent (par exemple la gestion réservée à l'Admin PDV).
                navigate('/pos/login', { replace: true });
                logout.mutate();
              }}
            >
              Déconnexion
            </button>
          </div>
        )}
      </header>
      <main className="pos-main">
        <RequirePosAccount>
          <Outlet />
        </RequirePosAccount>
      </main>
    </div>
  );
}
