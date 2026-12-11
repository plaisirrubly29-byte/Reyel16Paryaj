import { describe, expect, it } from 'vitest';
import { ROLL_FALLBACK_MM, pageRule } from './printing';

const PX_PER_MM = 96 / 25.4;

describe('format de page imprimée (V2-H16)', () => {
  it('rouleau : largeur du papier, hauteur du ticket mesuré plus le passage de la lame, sans marge', () => {
    expect(pageRule('80mm', 100 * PX_PER_MM)).toBe('@page { size: 80mm 108mm; margin: 0; }');
    expect(pageRule('58mm', 120.2 * PX_PER_MM)).toBe('@page { size: 58mm 129mm; margin: 0; }');
  });

  it('mesure impossible (0 ou absente) : hauteur de secours, jamais une page A4', () => {
    expect(pageRule('80mm', 0)).toBe(`@page { size: 80mm ${ROLL_FALLBACK_MM}mm; margin: 0; }`);
    expect(pageRule('58mm')).toBe(`@page { size: 58mm ${ROLL_FALLBACK_MM}mm; margin: 0; }`);
  });

  it('A4 : format de bureau avec marges', () => {
    expect(pageRule('a4')).toBe('@page { size: A4 portrait; margin: 12mm; }');
  });

  // « size: 80mm auto » est invalide : le navigateur ignorait toute la règle (essai PDF du 05/12).
  it.each(['80mm', '58mm', 'a4'] as const)('%s : règle valide, sans « auto »', (format) => {
    const rule = pageRule(format, 300);
    expect(rule).not.toContain('auto');
    expect(rule).toMatch(/size: (A4 portrait|\d+mm \d+mm);/);
  });
});
