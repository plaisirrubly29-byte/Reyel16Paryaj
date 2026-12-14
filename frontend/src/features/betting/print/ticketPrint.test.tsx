import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, player, renderApp } from '../../../test/renderApp';
import type { BetTicket, BetTicketStatus } from '../api/bets';
import { PAPER_KEY, TicketPrintDialog } from './TicketPrintDialog';

beforeEach(() => localStorage.clear());
afterEach(() => vi.unstubAllGlobals());

const NBSP = new RegExp(`[${String.fromCharCode(0xa0, 0x202f)}]`, 'g');
const text = (el: Element | null) => (el?.textContent ?? '').replace(NBSP, ' ');

function ticket(id: string, status: BetTicketStatus = 'pending', picks = 1): BetTicket {
  return {
    id, reference: `R16-TICKET000${id}`, type: picks > 1 ? 'multiple' : 'single', status,
    stake: { minor: 10000, currency: 'HTG' }, total_odds: '2.00', potential_payout: { minor: 20000, currency: 'HTG' },
    payout: null, placed_at: '2026-12-14T15:30:00Z', settled_at: null,
    selections: Array.from({ length: picks }, (_, i) => ({
      id: `${id}${i}`, event: { id: `${i}`, name: i === 0 ? 'Everton – Chelsea' : 'Arsenal – Leeds', starts_at: '2026-12-14T20:00:00Z' },
      market: { key: 'h2h', name: 'Résultat du match (1X2)', line: null },
      selection: { key: 'home', label: '1', name: i === 0 ? 'Everton' : 'Arsenal' }, odds: '2.00', status: 'pending' as BetTicketStatus,
    })),
  };
}

const PLAYER = { id: '42', name: 'Ana Joueuse' };

/** Contenu de la feuille au moment où le navigateur imprime. */
function capturePrint() {
  const sheets: string[] = [];
  vi.stubGlobal('print', vi.fn(() => sheets.push(text(document.querySelector('.pos-print-root')))));
  return sheets;
}

describe('fenêtre d’impression du ticket', () => {
  it('propose d’imprimer un ticket validé, en 58 mm par défaut, avec le joueur et les sélections', async () => {
    const sheets = capturePrint();
    render(<TicketPrintDialog tickets={[ticket('1')]} player={PLAYER} onClose={() => {}} />);

    const dialog = screen.getByRole('dialog', { name: 'Pari validé' });
    expect(within(dialog).getByText('R16-TICKET0001')).toBeInTheDocument();
    expect(within(dialog).getByLabelText('Papier')).toHaveValue('58mm');

    await userEvent.click(within(dialog).getByRole('button', { name: 'Imprimer' }));

    await waitFor(() => expect(sheets).toHaveLength(1));
    expect(document.querySelector('style')?.textContent ?? '').toContain('58mm');
    expect(sheets[0]).toContain('Ticket de pari');
    expect(sheets[0]).toContain('R16-TICKET0001');
    expect(sheets[0]).toContain('Ana Joueuse · compte n° 42');
    expect(sheets[0]).toContain('Everton – Chelsea');
    expect(sheets[0]).toContain('Résultat du match (1X2) : Everton');
    expect(sheets[0]).toContain('100,00 HTG');
    expect(sheets[0]).toContain('200,00 HTG');
    expect(sheets[0]).toContain('Le ticket fait foi sur le compte du joueur');
  });

  it.each<BetTicketStatus>(['awaiting', 'rejected'])('ne s’ouvre pas pour un ticket %s (pas encore validé ou refusé)', (status) => {
    render(<TicketPrintDialog tickets={[ticket('1', status)]} player={PLAYER} onClose={() => {}} />);

    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('plusieurs tickets : un bouton (une feuille) par ticket validé, les autres sont écartés', async () => {
    const sheets = capturePrint();
    render(<TicketPrintDialog tickets={[ticket('1'), ticket('2', 'awaiting'), ticket('3')]} player={PLAYER} onClose={() => {}} />);

    const dialog = screen.getByRole('dialog', { name: '2 paris validés' });
    expect(within(dialog).getByRole('button', { name: 'Imprimer R16-TICKET0001' })).toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: 'Imprimer R16-TICKET0002' })).toBeNull();

    await userEvent.click(within(dialog).getByRole('button', { name: 'Imprimer R16-TICKET0003' }));

    await waitFor(() => expect(sheets).toHaveLength(1));
    expect(sheets[0]).toContain('R16-TICKET0003');
    expect(sheets[0]).not.toContain('R16-TICKET0001');
  });

  it('retient le papier choisi pour les fois suivantes', async () => {
    const { unmount } = render(<TicketPrintDialog tickets={[ticket('1')]} player={PLAYER} onClose={() => {}} />);
    await userEvent.selectOptions(screen.getByLabelText('Papier'), 'a4');
    expect(localStorage.getItem(PAPER_KEY)).toBe('a4');
    unmount();

    render(<TicketPrintDialog tickets={[ticket('2')]} player={PLAYER} onClose={() => {}} />);
    expect(screen.getByLabelText('Papier')).toHaveValue('a4');
  });

  it('se ferme avec « Non merci » ou la touche Échap', async () => {
    const onClose = vi.fn();
    render(<TicketPrintDialog tickets={[ticket('1')]} player={PLAYER} onClose={onClose} />);

    await userEvent.click(screen.getByRole('button', { name: 'Non merci' }));
    await userEvent.keyboard('{Escape}');

    expect(onClose).toHaveBeenCalledTimes(2);
  });

  it('un pari multiple imprime toutes ses sélections', async () => {
    const sheets = capturePrint();
    render(<TicketPrintDialog tickets={[ticket('1', 'pending', 2)]} player={PLAYER} onClose={() => {}} />);

    await userEvent.click(screen.getByRole('button', { name: 'Imprimer' }));

    await waitFor(() => expect(sheets).toHaveLength(1));
    expect(sheets[0]).toContain('Multiple (2 sélections)');
    expect(sheets[0]).toContain('Everton – Chelsea');
    expect(sheets[0]).toContain('Arsenal – Leeds');
  });
});

describe('coupon : impression après le pari', () => {
  const EVENT = {
    id: '1', sport: { slug: 'soccer', name: 'Football' }, competition: { id: '1', name: 'Premier League', country: 'Angleterre' },
    home_team: 'Everton', away_team: 'Chelsea', starts_at: new Date(Date.now() + 5 * 3_600_000).toISOString(), status: 'scheduled',
    markets: [{
      id: 'm1', key: 'h2h', name: 'Résultat du match (1X2)', odds_version: 1, odds_updated_at: new Date().toISOString(), bettable: true,
      selections: [
        { id: '11', key: 'home', label: '1', name: 'Everton', odds: '2.00' },
        { id: '12', key: 'draw', label: 'X', name: 'Match nul', odds: '3.60' },
        { id: '13', key: 'away', label: '2', name: 'Chelsea', odds: '2.05' },
      ],
    }],
  };
  const page = (data: unknown[]) => ({
    data, links: { first: null, last: null, prev: null, next: null },
    meta: { current_page: 1, per_page: 50, total: data.length, last_page: 1, from: 1, to: data.length },
  });

  function placeOne(status: BetTicketStatus) {
    mockApi({
      'GET /me': { status: 200, body: { data: player } },
      'GET /sports': { status: 200, body: { data: [] } },
      'GET /events': { status: 200, body: page([EVENT]) },
      'GET /wallet': { status: 200, body: { data: { currency: 'HTG', balance: { minor: 100000, currency: 'HTG' }, status: 'active', simulated: false } } },
      'GET /bets': { status: 200, body: page([]) },
      'POST /bets': { status: 201, body: { data: ticket('1', status) } },
    });
    renderApp('/');
  }

  async function bet() {
    await userEvent.click((await screen.findAllByRole('button', { name: '1 Everton à 2.00' }))[0]);
    const slip = screen.getByRole('complementary', { name: 'Coupon' });
    await userEvent.type(within(slip).getByLabelText('Montant de la mise'), '100');
    await userEvent.click(within(slip).getByRole('button', { name: 'Placer mon pari' }));
    return slip;
  }

  it('ouvre la fenêtre au milieu de l’écran dès que le pari est validé ; « Non merci » la ferme', async () => {
    placeOne('pending');
    const slip = await bet();

    const dialog = await screen.findByRole('dialog', { name: 'Pari validé' });
    expect(slip.contains(dialog)).toBe(false);
    expect(within(dialog).getByText('R16-TICKET0001')).toBeInTheDocument();

    await userEvent.click(within(dialog).getByRole('button', { name: 'Non merci' }));
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(within(slip).getByText('Pari placé')).toBeInTheDocument();
  });
});

describe('Mes paris : réimprimer un ticket', () => {
  it('la fenêtre de réimpression imprime une copie marquée « Réimprimé le »', async () => {
    const sheets = capturePrint();
    const onClose = vi.fn();
    render(<TicketPrintDialog mode="reprint" tickets={[ticket('1')]} player={PLAYER} onClose={onClose} />);

    const dialog = screen.getByRole('dialog', { name: 'Réimprimer le ticket' });
    expect(within(dialog).getByText('R16-TICKET0001')).toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Imprimer' }));

    await waitFor(() => expect(sheets).toHaveLength(1));
    expect(sheets[0]).toMatch(/Réimprimé le \d{2}\/\d{2}\/\d{4} \d{2}:\d{2}/);
    expect(sheets[0]).toContain('R16-TICKET0001');

    await userEvent.click(within(dialog).getByRole('button', { name: 'Annuler' }));
    expect(onClose).toHaveBeenCalledOnce();
  });

  it('l’impression après le pari ne porte pas la mention de réimpression', async () => {
    const sheets = capturePrint();
    render(<TicketPrintDialog tickets={[ticket('1')]} player={PLAYER} onClose={() => {}} />);

    await userEvent.click(screen.getByRole('button', { name: 'Imprimer' }));

    await waitFor(() => expect(sheets).toHaveLength(1));
    expect(sheets[0]).not.toContain('Réimprimé');
  });

  it('« Réimprimer » seulement sur un ticket en cours ; ouvre la fenêtre au milieu de l’écran', async () => {
    const page = (data: unknown[]) => ({
      data, links: { first: null, last: null, prev: null, next: null },
      meta: { current_page: 1, per_page: 20, total: data.length, last_page: 1, from: 1, to: data.length },
    });
    mockApi({
      'GET /me': { status: 200, body: { data: player } },
      'GET /sports': { status: 200, body: { data: [] } },
      'GET /wallet': { status: 200, body: { data: { currency: 'HTG', balance: { minor: 100000, currency: 'HTG' }, status: 'active', simulated: false } } },
      'GET /bets': { status: 200, body: page([ticket('1'), { ...ticket('2'), status: 'won', payout: { minor: 20000, currency: 'HTG' } }, ticket('3', 'lost')]) },
    });
    renderApp('/bets');

    await screen.findByText('R16-TICKET0001', { exact: false });
    const buttons = await screen.findAllByRole('button', { name: 'Réimprimer' });
    expect(buttons).toHaveLength(1);

    await userEvent.click(buttons[0]);
    const dialog = await screen.findByRole('dialog', { name: 'Réimprimer le ticket' });
    expect(within(dialog).getByText('R16-TICKET0001')).toBeInTheDocument();
  });
});
