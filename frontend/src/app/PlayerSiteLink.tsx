import type { AnchorHTMLAttributes, ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { SITE_MODE, playerSiteUrl } from './site';

type Props = Omit<AnchorHTMLAttributes<HTMLAnchorElement>, 'href'> & { children: ReactNode };

/**
 * Lien « Retour au site » / « Voir le site » de l'administration. Sur le sous-domaine (bo.), « / » mènerait de nouveau à
 * l'administration : le lien sort vers le site des joueurs. Sinon, lien interne habituel.
 */
export function PlayerSiteLink({ children, ...props }: Props) {
  if (SITE_MODE === 'admin') return <a href={playerSiteUrl()} {...props}>{children}</a>;
  return <Link to="/" {...props}>{children}</Link>;
}
