import { useCallback } from 'react';
import { useNavigate } from 'react-router-dom';

/** État passé à /pos/login : la page de connexion termine la session une fois affichée (PosLoginPage). */
export type PosSignOutState = { signOut?: boolean; idle?: boolean };

/**
 * Déconnexion de l'espace caisse (bouton « Déconnexion » et inactivité). On va d'abord sur la connexion neutre, et
 * c'est elle qui termine la session, une fois affichée : la page quittée n'existe plus. Si la session se vidait
 * avant (le routeur change de page en arrière-plan, et la page de connexion se charge à la demande), la garde de
 * l'espace (RequirePosAccount) renverrait vers /pos/login?redirect=<page quittée> et la personne suivante hériterait
 * de la page de la précédente.
 */
export function usePosSignOut(): (reason?: 'idle') => void {
  const navigate = useNavigate();

  return useCallback((reason?: 'idle') => {
    const state: PosSignOutState = { signOut: true, idle: reason === 'idle' };
    void navigate('/pos/login', { replace: true, state });
  }, [navigate]);
}
