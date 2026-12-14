import logoA4 from '../../../assets/reyel16-logo-impression-A4.png';
import logo58 from '../../../assets/reyel16-logo-impression-58mm-384px.png';
import logo80 from '../../../assets/reyel16-logo-impression-80mm-576px.png';

/**
 * Impression au guichet depuis le navigateur (V2-H16, spec § 5.3) : un seul contenu, trois mises en page selon le
 * profil d'impression de la caisse. Même méthode que la copie de vérification des tickets (Admin) : seule la feuille
 * imprimée est visible sur le papier, au format de page posé au moment de l'impression.
 */
export type PaperFormat = 'a4' | '80mm' | '58mm';

/** Profil de la caisse (choisi par l'Admin PDV) → papier. Profil inconnu : 80 mm, le profil par défaut. */
export function paperForProfile(profile: string): PaperFormat {
  if (profile === 'h10_58') return '58mm';
  if (profile === 'a4') return 'a4';
  return '80mm';
}

export const PAPER_LABELS: Record<PaperFormat, string> = {
  a4: 'A4 (imprimante de bureau)',
  '80mm': '80 mm (imprimante thermique)',
  '58mm': '58 mm (terminal H10)',
};

/** Logo noir et blanc, un fichier par papier : rouleaux en 1 bit à la largeur de la tête thermique (384 et 576 points). */
export const PRINT_LOGOS: Record<PaperFormat, string> = { a4: logoA4, '80mm': logo80, '58mm': logo58 };

/** Largeur d'une ligne de texte, en caractères (spec § 5.3) : sert à la règle du ticket de test. */
export const LINE_CHARS: Record<PaperFormat, number> = { a4: 64, '80mm': 48, '58mm': 32 };

/** Largeur des rouleaux thermiques, en mm. */
const ROLL_WIDTH_MM = { '80mm': 80, '58mm': 58 } as const;
/** Papier déroulé sous le ticket pour le passage de la lame, en mm. */
const ROLL_FEED_MM = 8;
/** Hauteur de page si la mesure du ticket échoue, en mm : assez pour un reçu, sans dérouler une page A4. */
export const ROLL_FALLBACK_MM = 200;
const PX_PER_MM = 96 / 25.4;

/**
 * Format de la page imprimée : A4 avec marges ; rouleau thermique sans marge, de la largeur du papier et de la hauteur
 * du ticket. « size » attend deux longueurs : « 80mm auto » est invalide et le navigateur ignorait toute la règle
 * (page A4, marges par défaut, papier blanc déroulé ; essai du 05/12).
 */
export function pageRule(format: PaperFormat, contentHeightPx?: number): string {
  if (format === 'a4') return '@page { size: A4 portrait; margin: 12mm; }';

  const heightMm = contentHeightPx && contentHeightPx > 0 ? Math.ceil(contentHeightPx / PX_PER_MM) + ROLL_FEED_MM : ROLL_FALLBACK_MM;
  return `@page { size: ${ROLL_WIDTH_MM[format]}mm ${heightMm}mm; margin: 0; }`;
}

/** Hauteur réelle de la feuille, mesurée hors de l'écran (le conteneur d'impression est masqué à l'écran). */
function measureHeightPx(): number {
  const root = document.querySelector<HTMLElement>('.pos-print-root');
  if (!root) return 0;

  root.style.cssText = 'display:block;position:absolute;left:-10000px;top:0;visibility:hidden';
  const height = root.getBoundingClientRect().height;
  root.style.cssText = '';
  return height;
}

/** Date et heure d'Haïti (référence des opérations, § 8), quel que soit le fuseau de l'appareil. */
export function haitiDateTime(iso: string): string {
  return new Intl.DateTimeFormat('fr-FR', {
    timeZone: 'America/Port-au-Prince', day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
  }).format(new Date(iso));
}

/** Attend le chargement du logo, sinon il sortirait vide. Jamais plus de 3 s : sans logo, la feuille reste imprimable. */
export function imagesReady(root: ParentNode): Promise<unknown> {
  const pending = Array.from(root.querySelectorAll('img'))
    .filter((img) => !img.complete && typeof img.decode === 'function')
    .map((img) => img.decode().catch(() => undefined));

  return Promise.race([Promise.all(pending), new Promise((resolve) => setTimeout(resolve, 3000))]);
}

/** Lance l'impression du navigateur : seule la feuille du guichet est visible, au format de page du papier. */
export function printWithPage(format: PaperFormat): void {
  const style = document.createElement('style');
  style.textContent = pageRule(format, format === 'a4' ? undefined : measureHeightPx());
  document.head.appendChild(style);
  document.body.classList.add('pos-printing');

  const cleanup = () => {
    document.body.classList.remove('pos-printing');
    style.remove();
    window.removeEventListener('afterprint', cleanup);
  };
  window.addEventListener('afterprint', cleanup);
  window.print();
  // window.print() rend la main une fois la boîte d'impression fermée (ou tout de suite selon le navigateur).
  setTimeout(cleanup, 1000);
}
