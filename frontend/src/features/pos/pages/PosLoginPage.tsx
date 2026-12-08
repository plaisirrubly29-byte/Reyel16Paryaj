import { useEffect, useRef, useState, type FormEvent } from 'react';
import { useLocation, useNavigate, useSearchParams } from 'react-router-dom';
import { ApiError } from '../../../shared/api/client';
import { Alert } from '../../../shared/components/Alert';
import { Button } from '../../../shared/components/Button';
import { ErrorAlert } from '../../../shared/components/ErrorAlert';
import { TextField } from '../../../shared/components/TextField';
import { safeRedirect, useLogin, useLogout, type LoginInput } from '../../auth/api/auth';
import { AuthShell } from '../../auth/components/AuthShell';
import { digitsOnly } from '../../auth/phone';
import type { PosSignOutState } from '../components/usePosSignOut';
import '../pos.css';

const POS_VISUAL = {
  heading: 'Espace point de vente',
  highlights: [
    { icon: 'shield' as const, text: 'Double authentification obligatoire' },
    { icon: 'wallet' as const, text: 'Session de caisse et espèces contrôlées' },
    { icon: 'lock' as const, text: 'Seules vos opérations autorisées' },
  ],
};

/** Connexion des caissiers et Admins PDV (/pos/login) : téléphone ou email, puis MFA dans l'espace Caissier. */
export function PosLoginPage() {
  const login = useLogin();
  const navigate = useNavigate();
  const [params] = useSearchParams();
  const location = useLocation();
  const state = location.state as PosSignOutState | null;
  // Arrivée après la déconnexion automatique (PosIdleGuard) : on dit pourquoi.
  const idle = state?.idle === true;
  const { mutate: logout } = useLogout();
  const signedOut = useRef(false);

  // Déconnexion demandée par l'espace caisse (usePosSignOut) : la session se termine ici, une fois cette page affichée,
  // puis l'état est remplacé (un rechargement ne déconnecte pas une seconde fois).
  useEffect(() => {
    if (!state?.signOut || signedOut.current) return;
    signedOut.current = true;
    logout();
    void navigate(`${location.pathname}${location.search}`, { replace: true, state: { idle: state.idle } });
  }, [state, logout, navigate, location.pathname, location.search]);
  const [form, setForm] = useState({ login: '', password: '' });
  const error = login.error instanceof ApiError ? login.error : null;

  function submit(e: FormEvent) {
    e.preventDefault();
    const value = form.login.trim();
    const input: LoginInput = value.includes('@') ? { email: value, password: form.password } : { phone: digitsOnly(value), password: form.password };
    login.mutate(input, { onSuccess: () => navigate(safeRedirect(params.get('redirect'), '/pos'), { replace: true }) });
  }

  return (
    <AuthShell title="Connexion caisse" subtitle="Réservé aux caissiers et Admins des points de vente." icon="lock" visual={POS_VISUAL}>
      <form className="stack" onSubmit={submit} noValidate>
        {idle && !error && (
          <Alert tone="info" title="Caisse déconnectée">
            Personne ne l’utilisait : la caisse s’est déconnectée pour protéger les données. Votre session de caisse reste ouverte.
          </Alert>
        )}
        {error && !error.fieldErrors.phone && !error.fieldErrors.email && <ErrorAlert error={error} />}
        <TextField
          label="Téléphone ou email"
          name="login"
          autoComplete="username"
          value={form.login}
          onChange={(e) => setForm({ ...form, login: e.target.value })}
          error={error?.fieldErrors.phone ?? error?.fieldErrors.email}
        />
        <TextField
          label="Mot de passe"
          name="password"
          type="password"
          revealable
          autoComplete="current-password"
          value={form.password}
          onChange={(e) => setForm({ ...form, password: e.target.value })}
          error={error?.fieldErrors.password}
        />
        <Button type="submit" loading={login.isPending} block className="pos-big">Se connecter</Button>
      </form>
    </AuthShell>
  );
}
