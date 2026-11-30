/**
 * Administration sur son sous-domaine (VITE_ADMIN_HOST, ex. bo.reyel16paryaj.com), même build que le site des joueurs :
 * - sur ce nom, seule l'administration est servie (connexion de l'équipe, écrans /admin) ;
 * - sur le site des joueurs, l'administration n'existe plus (« page introuvable »).
 * Sans VITE_ADMIN_HOST (développement, tests, Staging) : un seul site, comme avant.
 * Le serveur applique la même séparation (ADMIN_HOST) : ce fichier n'est qu'un confort d'affichage.
 */
export type SiteMode = 'both' | 'players' | 'admin';

export function siteMode(hostname: string, adminHost = import.meta.env.VITE_ADMIN_HOST ?? ''): SiteMode {
  const admin = adminHost.trim().toLowerCase();
  if (admin === '') return 'both';
  return hostname.toLowerCase() === admin ? 'admin' : 'players';
}

export const SITE_MODE: SiteMode = siteMode(typeof window === 'undefined' ? '' : window.location.hostname);

/**
 * Adresse du site des joueurs vue depuis le sous-domaine de l'administration : même domaine sans le premier label
 * (bo.reyel16paryaj.com → https://reyel16paryaj.com/). Ailleurs : « / » du site courant.
 */
export function playerSiteUrl(mode: SiteMode = SITE_MODE, location: Pick<Location, 'protocol' | 'hostname'> = window.location): string {
  if (mode !== 'admin') return '/';
  return `${location.protocol}//${location.hostname.replace(/^[^.]+\./, '')}/`;
}
