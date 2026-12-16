import { afterEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { PrintButton, PrintDoc } from './PrintSheet';

afterEach(() => vi.restoreAllMocks());

const pageStyle = () => Array.from(document.head.querySelectorAll('style')).find((s) => s.textContent?.includes('@page')) ?? null;

function renderButton() {
  return render(
    <PrintButton label="Imprimer" format="58mm" render={() => <PrintDoc format="58mm"><p>Ticket R16-ESSAI</p></PrintDoc>} />,
  );
}

// Essai sur terminal Android Q1 (15/12) : window.print() rend la main tout de suite et la page est préparée plus tard.
// La feuille retirée au bout d'une seconde faisait imprimer la fenêtre « Pari validé » à la place du ticket.
describe('écran d’impression', () => {
  it('Android : la feuille reste seule à l’écran pendant l’impression, jusqu’à « Terminé »', async () => {
    const print = vi.spyOn(window, 'print').mockImplementation(() => {});
    renderButton();

    await userEvent.click(screen.getByRole('button', { name: 'Imprimer' }));
    await waitFor(() => expect(print).toHaveBeenCalledTimes(1));

    const printScreen = screen.getByRole('dialog', { name: 'Impression' });
    expect(within(printScreen).getByText('Ticket R16-ESSAI')).toBeInTheDocument();
    expect(document.body.classList.contains('pos-printing')).toBe(true);
    expect(pageStyle()?.textContent).toContain('58mm');

    // Une seconde plus tard, rien n'a été retiré : c'était la cause du mauvais ticket.
    await new Promise((r) => setTimeout(r, 1100));
    expect(screen.getByRole('dialog', { name: 'Impression' })).toBeInTheDocument();
    expect(document.body.classList.contains('pos-printing')).toBe(true);

    await userEvent.click(within(printScreen).getByRole('button', { name: 'Terminé' }));
    expect(screen.queryByRole('dialog', { name: 'Impression' })).toBeNull();
    expect(document.body.classList.contains('pos-printing')).toBe(false);
    expect(pageStyle()).toBeNull();
  });

  it('ordinateur : l’impression attend la fin, l’écran se ferme seul ensuite', async () => {
    // window.print() bloque tant que la boîte d'impression est ouverte (ici 600 ms).
    const print = vi.spyOn(window, 'print').mockImplementation(() => {
      const end = Date.now() + 600;
      while (Date.now() < end) { /* boîte d'impression ouverte */ }
    });
    renderButton();

    await userEvent.click(screen.getByRole('button', { name: 'Imprimer' }));

    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Impression' })).toBeNull());
    expect(print).toHaveBeenCalledTimes(1);
    expect(document.body.classList.contains('pos-printing')).toBe(false);
    expect(pageStyle()).toBeNull();
  });

  it('« Imprimer à nouveau » relance l’impression de la même feuille', async () => {
    const print = vi.spyOn(window, 'print').mockImplementation(() => {});
    renderButton();

    await userEvent.click(screen.getByRole('button', { name: 'Imprimer' }));
    await waitFor(() => expect(print).toHaveBeenCalledTimes(1));
    const again = screen.getByRole('button', { name: 'Imprimer à nouveau' });
    await waitFor(() => expect(again).toBeEnabled());
    await userEvent.click(again);

    expect(print).toHaveBeenCalledTimes(2);
    expect(screen.getByRole('dialog', { name: 'Impression' })).toBeInTheDocument();
  });

  it('Échap ferme l’écran d’impression seulement, pas la fenêtre qui l’a ouvert', async () => {
    vi.spyOn(window, 'print').mockImplementation(() => {});
    const parentEscape = vi.fn();
    window.addEventListener('keydown', parentEscape);
    renderButton();

    await userEvent.click(screen.getByRole('button', { name: 'Imprimer' }));
    await screen.findByRole('dialog', { name: 'Impression' });
    await userEvent.keyboard('{Escape}');

    expect(screen.queryByRole('dialog', { name: 'Impression' })).toBeNull();
    expect(parentEscape).not.toHaveBeenCalled();
    window.removeEventListener('keydown', parentEscape);
  });
});
