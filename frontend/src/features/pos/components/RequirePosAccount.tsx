import type { ReactNode } from 'react';
import { Navigate, useLocation } from 'react-router-dom';
import { ApiError } from '../../../shared/api/client';
import { Alert } from '../../../shared/components/Alert';
import { ErrorAlert } from '../../../shared/components/ErrorAlert';
import { Spinner } from '../../../shared/components/Spinner';
import { useMe } from '../../auth/api/auth';
import { MfaVerifyPage } from '../../../admin/pages/MfaVerifyPage';
import { usePosOutlets } from '../api/pos';
import { PosMfaSetup } from './PosMfaSetup';

/**
 * Entrée de l'espace Caissier : session → MFA activé → MFA validé → compte de point de vente. Reflète les contrôles de
 * l'API (auth, mfa, EnsurePosAccount, ResolvePosOutlet), qui restent la seule vraie barrière.
 */
export function RequirePosAccount({ children }: { children: ReactNode }) {
  const me = useMe();
  const location = useLocation();
  const user = me.data;
  const mfaDone = !!user && (!user.mfa.required || (user.mfa.enabled && user.mfa.verified));
  const outlets = usePosOutlets(mfaDone);

  if (me.isPending) return <div className="pos-state"><Spinner /></div>;
  if (me.isError) return <div className="pos-main"><ErrorAlert error={me.error} onRetry={() => me.refetch()} /></div>;

  if (!user) return <Navigate to={`/pos/login?redirect=${encodeURIComponent(location.pathname + location.search)}`} replace />;
  if (user.mfa.required && !user.mfa.enabled) return <div className="pos-main"><PosMfaSetup /></div>;
  if (user.mfa.required && !user.mfa.verified) return <div className="pos-main"><MfaVerifyPage /></div>;

  if (!mfaDone || outlets.isPending) return <div className="pos-state"><Spinner /></div>;
  if (outlets.isError) {
    // 404 : un compte joueur ou de l'équipe n'a pas d'espace Caissier.
    if (outlets.error instanceof ApiError && [403, 404].includes(outlets.error.status)) {
      return (
        <div className="pos-main">
          <Alert tone="error" title="Espace réservé aux points de vente">
            Cet espace est réservé aux caissiers et aux Admins des points de vente.
          </Alert>
        </div>
      );
    }
    return <div className="pos-main"><ErrorAlert error={outlets.error} onRetry={() => outlets.refetch()} /></div>;
  }

  return <>{children}</>;
}
