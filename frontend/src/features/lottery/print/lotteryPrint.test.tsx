import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, player, renderApp } from '../../../test/renderApp';
import type { LotteryGameOffer, LotterySales, LotteryTicket, LotteryTicketStatus } from '../api/lottery';
import { LotteryPrintDialog } from './LotteryPrintDialog';

beforeEach(() => localStorage.clear());
afterEach(() => vi.restoreAllMocks());

const NBSP = new RegExp(`[${String.fromCharCode(0xa0, 0x202f)}]`, 'g');
const text = (el: Element | null) => (el?.textContent ?? '').replace(NBSP, ' ');
const htg = (minor: number) => ({ minor, currency: 'HTG' });

function fiche(status: LotteryTicketStatus = 'pending'): LotteryTicket {
  return {
    id: '41', reference: 'B16-7KQ2M9XAPB',
    draw: { key: 'NYM', name: 'New York Midi', date: '2099-01-01', draw_at: '2099-01-01T19:20:00Z' },
    status, stake: htg(6000), max_payout: htg(5250000), payout: null,
    plays: [
      { game: 'bolet', option: null, numbers: ['25'], stake: htg(5000), max_payout: htg(250000), status, winning_lot: null, payout: null },
      { game: 'maryaj', option: null, numbers: ['12', '34'], stake: htg(1000), max_payout: htg(5000000), status, winning_lot: null, payout: null },
    ],
    result: null, placed_at: '2026-12-15T15:00:00Z', settled_at: null,
  };
}

const PLAYER = { id: '42', name: 'Ana Joueuse' };

/** Contenu de la feuille au moment où le navigateur imprime. */
function capturePrint() {
  const sheets: string[] = [];
  vi.spyOn(window, 'print').mockImplementation(() => { sheets.push(text(document.querySelector('.pos-print-sheet'))); });
  return sheets;
}

describe('impression d’une fiche de borlette', () => {
  it('propose d’imprimer la fiche validée en 58 mm : tirage, joueur, chaque ligne avec son gain, totaux', async () => {
    const sheets = capturePrint();
    render(<LotteryPrintDialog ticket={fiche()} player={PLAYER} onClose={() => {}} />);

    const dialog = screen.getByRole('dialog', { name: 'Fiche validée' });
    expect(within(dialog).getByText('B16-7KQ2M9XAPB')).toBeInTheDocument();
    expect(within(dialog).getByLabelText('Papier')).toHaveValue('58mm');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Imprimer' }));

    await waitFor(() => expect(sheets).toHaveLength(1));
    for (const part of [
      'Fiche de borlette', 'B16-7KQ2M9XAPB', 'New York Midi', 'Tirage du', 'Ana Joueuse · compte n° 42',
      'Bolèt 25', '50,00 HTG', 'Gain max. 2 500,00 HTG', 'Maryaj 12x34', '10,00 HTG', 'Gain max. 50 000,00 HTG',
      'Mise totale', '60,00 HTG', 'Gain maximal', '52 500,00 HTG', 'La fiche fait foi sur le compte du joueur',
    ]) expect(sheets[0]).toContain(part);
    expect(sheets[0]).not.toContain('Réimprimé');
  });

  it.each<LotteryTicketStatus>(['won', 'lost', 'void'])('ne propose rien pour une fiche %s', (status) => {
    render(<LotteryPrintDialog ticket={fiche(status)} player={PLAYER} onClose={() => {}} />);
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('réimpression : la copie porte « Réimprimé le »', async () => {
    const sheets = capturePrint();
    const onClose = vi.fn();
    render(<LotteryPrintDialog mode="reprint" ticket={fiche()} player={PLAYER} onClose={onClose} />);

    const dialog = screen.getByRole('dialog', { name: 'Réimprimer la fiche' });
    await userEvent.click(within(dialog).getByRole('button', { name: 'Imprimer' }));
    await waitFor(() => expect(sheets).toHaveLength(1));
    expect(sheets[0]).toMatch(/Réimprimé le \d{2}\/\d{2}\/\d{4} \d{2}:\d{2}/);

    await userEvent.click(within(dialog).getByRole('button', { name: 'Annuler' }));
    expect(onClose).toHaveBeenCalledOnce();
  });
});

const BOLET: LotteryGameOffer = {
  key: 'bolet', digits: 2, count: 1, options: [], min_stake: htg(500), max_stake: htg(500000),
  payouts: [{ lot: 1, multiplier: '50' }, { lot: 2, multiplier: '20' }, { lot: 3, multiplier: '10' }],
};
const SALES: LotterySales = { sales_open: true, close_before_minutes: 10, max_plays_per_ticket: 3, games: [BOLET] };
const DRAWS = [{
  key: 'NYM', name: 'New York Midi', draw_time: '14:20', timezone: 'America/Port-au-Prince', days: null,
  next_draw_at: '2099-01-01T19:20:00Z', latest_result: null,
}];
const page = (data: unknown[]) => ({
  data, links: { first: null, last: null, prev: null, next: null },
  meta: { current_page: 1, per_page: 20, total: data.length, last_page: 1, from: 1, to: data.length },
});

function backend(tickets: LotteryTicket[] = []) {
  return mockApi({
    'GET /me': { status: 200, body: { data: player } },
    'GET /sports': { status: 200, body: { data: [] } },
    'GET /events': { status: 200, body: page([]) },
    'GET /wallet': { status: 200, body: { data: { currency: 'HTG', balance: htg(100000), status: 'active', simulated: true } } },
    'GET /bets': { status: 200, body: page([]) },
    'GET /lottery/draws': { status: 200, body: { data: DRAWS } },
    'GET /lottery/games': { status: 200, body: { data: SALES } },
    'GET /lottery/results': { status: 200, body: page([]) },
    'POST /lottery/tickets': { status: 201, body: { data: fiche() } },
    'GET /lottery/tickets': { status: 200, body: page(tickets) },
  });
}

describe('borlette : fenêtre d’impression dans les écrans', () => {
  it('s’ouvre au milieu de l’écran dès que la fiche est validée ; « Non merci » la ferme', async () => {
    backend();
    renderApp('/borlette?tirage=NYM');

    const slip = await screen.findByRole('region', { name: 'Fiche : New York Midi' });
    await userEvent.type(within(slip).getByLabelText('Numéro'), '25');
    await userEvent.type(within(slip).getByLabelText(/Mise/), '50');
    await userEvent.click(within(slip).getByRole('button', { name: 'Ajouter à la fiche' }));
    await userEvent.click(within(slip).getByRole('button', { name: 'Valider la fiche' }));
    await userEvent.click(within(slip).getByRole('button', { name: 'Confirmer et payer' }));

    const dialog = await screen.findByRole('dialog', { name: 'Fiche validée' });
    expect(slip.contains(dialog)).toBe(false);
    await userEvent.click(within(dialog).getByRole('button', { name: 'Non merci' }));
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(within(slip).getByText('B16-7KQ2M9XAPB')).toBeInTheDocument();
  });

  it('Mes paris : « Réimprimer » seulement sur une fiche en cours', async () => {
    backend([fiche(), { ...fiche('won'), id: '40', reference: 'B16-WON0000001' }]);
    renderApp('/bets');

    await userEvent.click(await screen.findByRole('button', { name: /Borlette/ }));
    const list = await screen.findByRole('list', { name: 'Fiches de borlette' });
    const pending = within(list).getByRole('listitem', { name: 'Fiche B16-7KQ2M9XAPB' });
    const won = within(list).getByRole('listitem', { name: 'Fiche B16-WON0000001' });
    expect(within(won).queryByRole('button', { name: 'Réimprimer' })).toBeNull();

    await userEvent.click(within(pending).getByRole('button', { name: 'Réimprimer' }));
    expect(await screen.findByRole('dialog', { name: 'Réimprimer la fiche' })).toBeInTheDocument();
  });
});
