import { useEffect, useLayoutEffect, useRef } from 'react';
import { Outlet, useLocation, useNavigationType } from 'react-router-dom';

/**
 * Position de défilement du site (Rubly, 2026-12-01 : « le site mène le plus souvent vers le pied de page »).
 *
 * Sans gestion, le navigateur garde la position de la page précédente : un match ouvert depuis le bas de la liste
 * s'affichait directement sur le pied de page, la nouvelle page étant encore courte (chargement). Au rafraîchissement,
 * il replaçait la position avant l'arrivée des matchs, donc trop bas ou au pied de page.
 *
 * Règles :
 * - nouvelle page (lien, bouton) : en haut, ou sur l'ancre #… si l'adresse en a une ;
 * - simple changement de filtre ou d'onglet (même page, seule la partie « ?… » change) : on ne bouge pas ;
 * - retour / avancer : la position laissée sur cette page, replacée dès que la page est assez haute (les données
 *   arrivent après le premier affichage) ;
 * - rafraîchissement : en haut de la page.
 */

/** Positions par entrée de l'historique (location.key) ; vidées au rafraîchissement, qui repart en haut. */
const positions = new Map<string, number>();

/** Délai maximal d'attente du contenu avant de replacer la position au retour. */
const RESTORE_TIMEOUT_MS = 2000;

function scrollToHash(hash: string): boolean {
  const id = decodeURIComponent(hash.slice(1));
  const target = id ? document.getElementById(id) : null;
  target?.scrollIntoView?.({ block: 'start' });
  return target !== null;
}

/** Replace `y` dès que la page est assez haute pour l'atteindre (ou après RESTORE_TIMEOUT_MS, au plus près). */
function restore(y: number): () => void {
  const started = performance.now();
  let frame = 0;
  const attempt = () => {
    const reachable = document.documentElement.scrollHeight - window.innerHeight >= y;
    if (reachable || performance.now() - started > RESTORE_TIMEOUT_MS) {
      window.scrollTo(0, y);
      return;
    }
    frame = requestAnimationFrame(attempt);
  };
  attempt();
  return () => cancelAnimationFrame(frame);
}

export function ScrollManager() {
  const { key, pathname, hash } = useLocation();
  const navigationType = useNavigationType();
  // Entrée de l'historique affichée et page précédente : mis à jour avant tout défilement de la nouvelle page.
  const currentKey = useRef(key);
  const previousPage = useRef<string | null>(null);

  // Le site décide seul de la position (le navigateur la replacerait avant le chargement des données).
  useEffect(() => {
    if (!('scrollRestoration' in window.history)) return undefined;
    const previous = window.history.scrollRestoration;
    window.history.scrollRestoration = 'manual';
    return () => {
      window.history.scrollRestoration = previous;
    };
  }, []);

  // Position de la page affichée, gardée pour un retour. Les événements « scroll » arrivent après le changement de
  // page : ils sont rangés sous l'entrée en cours (currentKey), jamais sous la page quittée.
  useEffect(() => {
    const save = () => positions.set(currentKey.current, window.scrollY);
    window.addEventListener('scroll', save, { passive: true });
    return () => window.removeEventListener('scroll', save);
  }, []);

  useLayoutEffect(() => {
    currentKey.current = key;
    const page = pathname + hash;
    const samePage = previousPage.current === page;
    previousPage.current = page;
    // Seulement quand la page change : un filtre ou un onglet (?…) ne remonte pas en haut.
    if (samePage) return undefined;
    if (navigationType === 'POP' && positions.has(key)) return restore(positions.get(key) ?? 0);
    if (hash && scrollToHash(hash)) return undefined;
    window.scrollTo(0, 0);
    return undefined;
  }, [key, pathname, hash, navigationType]);

  return null;
}

/** Racine de toutes les routes : la gestion du défilement s'applique au site des joueurs comme à l'administration. */
export function ScrollRoot() {
  return (
    <>
      <ScrollManager />
      <Outlet />
    </>
  );
}
