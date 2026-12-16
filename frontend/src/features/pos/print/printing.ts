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

  return `@page { size: ${ROLL_WIDTH_MM[format]}mm ${rollHeightMm(contentHeightPx)}mm; margin: 0; }`;
}

/** Hauteur de la page d'un rouleau : le ticket mesuré plus le passage de la lame, ou la hauteur de secours. */
function rollHeightMm(contentHeightPx?: number): number {
  return contentHeightPx && contentHeightPx > 0 ? Math.ceil(contentHeightPx / PX_PER_MM) + ROLL_FEED_MM : ROLL_FALLBACK_MM;
}

/** Hauteur réelle de la feuille, mesurée sur l'écran d'impression (la feuille y est affichée seule). */
function measureHeightPx(): number {
  const sheet = document.querySelector<HTMLElement>('.pos-print-sheet');
  return sheet ? sheet.getBoundingClientRect().height : 0;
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

/**
 * Prépare la page pour l'impression : format du papier (@page) et seule la feuille visible sur le papier. Renvoie le
 * nettoyage, à appeler quand l'écran d'impression se ferme (jamais sur une minuterie : voir printNow).
 */
export function preparePrint(format: PaperFormat): () => void {
  const style = document.createElement('style');
  const heightPx = format === 'a4' ? undefined : measureHeightPx();
  style.textContent = pageRule(format, heightPx);
  // Rouleau : la feuille ne dépasse jamais la page, sinon le terminal sort une 2e page blanche (essai Q1 du 15/12).
  if (format !== 'a4') {
    style.textContent += ` @media print { body.pos-printing .pos-print-root { height: ${rollHeightMm(heightPx)}mm; overflow: hidden; } }`;
  }
  document.head.appendChild(style);
  document.body.classList.add('pos-printing');

  return () => {
    document.body.classList.remove('pos-printing');
    style.remove();
  };
}

/** Au-delà de ce délai, window.print() a attendu la fin de l'impression (ordinateur). */
const BLOCKING_PRINT_MS = 500;

/**
 * Ouvre l'impression du navigateur. Renvoie true si l'impression est terminée au retour (ordinateur : window.print()
 * attend la fermeture de la boîte), false sinon (Android, iPhone : la page est préparée plus tard). Dans ce second cas,
 * la feuille doit rester à l'écran : la retirer après une seconde faisait imprimer la page derrière (essai sur
 * terminal Android Q1 du 15/12 : la fenêtre « Pari validé » sortait à la place du ticket).
 */
export function printNow(): boolean {
  const start = Date.now();
  window.print();
  return Date.now() - start >= BLOCKING_PRINT_MS;
}
