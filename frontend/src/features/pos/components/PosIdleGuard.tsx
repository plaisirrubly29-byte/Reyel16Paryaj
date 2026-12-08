import { useEffect, useId, useRef, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { Button } from '../../../shared/components/Button';
import { Icon } from '../../../shared/components/Icon';
import { POS_OUTLETS_KEY, usePosIdleMinutes, usePosOutlets } from '../api/pos';
import { usePosSignOut } from './usePosSignOut';

/** Avertissement avant la déconnexion. */
export const IDLE_WARNING_SECONDS = 60;
/** Signe de vie au serveur pendant que le caissier travaille : au plus un par minute. */
const PING_EVERY_MS = 60_000;
const TICK_MS = 1_000;
const ACTIVITY_EVENTS = ['pointerdown', 'keydown', 'touchstart', 'wheel'] as const;

/**
 * Déconnexion après inactivité sur un POS ou un ordinateur partagé (spec § 14.3).
 *
 * La vraie barrière est le serveur (EnsurePosActivity, même délai) ; cet écran prévient une minute avant, puis vide
 * l'écran (données du client comprises) et revient à « Connexion caisse » sans ?redirect=, avant même la requête
 * suivante. Une touche ou un clic repousse l'échéance, et un signe de vie (GET /pos/outlets, au plus une fois par
 * minute, envoyé après l'action) le dit au serveur : un caissier qui travaille n'est jamais coupé par le serveur avant
 * que cet écran l'ait prévenu.
 */
export function PosIdleGuard() {
  // Lecture seule du cache rempli par RequirePosAccount : actif seulement pour un compte de point de vente, MFA validé.
  // À la déconnexion, ces données sont oubliées (signOutLocally) et le minuteur s'arrête.
  const outlets = usePosOutlets(false);
  const minutes = usePosIdleMinutes(false);
  if (!outlets.isSuccess) return null;
  // Nouveau délai : le décompte repart.
  return <IdleClock key={minutes} limitMs={minutes * 60_000} />;
}

function IdleClock({ limitMs }: { limitMs: number }) {
  const queryClient = useQueryClient();
  const signOut = usePosSignOut();
  const lastActivity = useRef(Date.now());
  const lastPing = useRef(Date.now());
  const pendingPing = useRef(false);
  const done = useRef(false);
  const [remaining, setRemaining] = useState(limitMs);

  useEffect(() => {
    const ping = () => {
      pendingPing.current = false;
      lastPing.current = Date.now();
      // Une réponse 401 (session déjà fermée) ferme aussi la session de l'écran (queryClient).
      void queryClient.refetchQueries({ queryKey: POS_OUTLETS_KEY, exact: true });
    };
    const onActivity = () => {
      if (done.current) return;
      lastActivity.current = Date.now();
      setRemaining(limitMs);
      if (Date.now() - lastPing.current >= PING_EVERY_MS) ping();
      else pendingPing.current = true;
    };
    const tick = () => {
      if (done.current) return;
      if (pendingPing.current && Date.now() - lastPing.current >= PING_EVERY_MS) ping();
      const left = limitMs - (Date.now() - lastActivity.current);
      setRemaining(left);
      if (left <= 0) {
        done.current = true;
        signOut('idle');
      }
    };

    ACTIVITY_EVENTS.forEach((type) => window.addEventListener(type, onActivity, { passive: true }));
    const timer = window.setInterval(tick, TICK_MS);
    return () => {
      ACTIVITY_EVENTS.forEach((type) => window.removeEventListener(type, onActivity));
      window.clearInterval(timer);
    };
  }, [limitMs, signOut, queryClient]);

  const seconds = Math.ceil(remaining / 1000);
  return seconds > 0 && seconds <= IDLE_WARNING_SECONDS ? <IdleWarning seconds={seconds} /> : null;
}

function IdleWarning({ seconds }: { seconds: number }) {
  const titleId = useId();
  return (
    <div className="session-reminder-backdrop">
      <div className="session-reminder" role="alertdialog" aria-modal="true" aria-labelledby={titleId}>
        <span className="session-reminder-icon" aria-hidden="true"><Icon name="clock" size={26} /></span>
        <h2 id={titleId}>Toujours là ?</h2>
        <p className="muted">
          Sans activité, la caisse se déconnecte dans <strong>{seconds} s</strong>. Votre session de caisse reste ouverte.
        </p>
        <div className="session-reminder-actions">
          {/* Le clic lui-même est une activité : il repousse l'échéance et ferme ce message. */}
          <Button type="button" className="pos-big">Je suis là</Button>
        </div>
      </div>
    </div>
  );
}
