import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, player, renderApp } from '../test/renderApp';
import type { VerificationCopyFormat, VerificationCopyTicket } from './api/tickets';
import { VerificationCopyDocument } from './components/VerificationCopyDocument';
import { FORMAT_STORAGE_KEY, NOT_CASHABLE } from './components/verificationCopy';

beforeEach(() => {
  localStorage.clear();
  vi.stubGlobal('print', vi.fn());
});
afterEach(() => vi.unstubAllGlobals());

const me = (permissions: string[]) => ({
  status: 200,
  body: {
    data: {
      ...player,
      id: '99',
      name: 'Rose Admin',
      is_admin: true,
      roles: ['super_admin'],
      permissions: ['dashboard.view', 'tickets.view', ...permissions],
      mfa: { enabled: true, verified: true, required: true },
    },
  },
});

const htg = (minor: number) => ({ minor, currency: 'HTG' });

const page = (data: unknown[]) => ({
  data,
  links: { first: null, last: null, prev: null, next: null },
  meta: { current_page: 1, per_page: 20, total: data.length, last_page: 1, from: 1, to: data.length },
});

const ticket = {
  id: '41',
  reference: 'R16-7KQ2M9XAPB',
  type: 'single',
  status: 'won',
  user: { id: '7', name: 'Ana Joueuse' },
  wallet_id: '3',
  stake: htg(100_00),
  total_odds: '2.10',
  potential_payout: htg(210_00),
  payout: htg(210_00),
  rules_version: '2026-10-01',
  placed_at: '2026-10-20T15:00:00+00:00',
  settled_at: '2026-10-21T17:30:00+00:00',
  rules_snapshot: {},
  selections: [{
    id: '1',
    event: { id: '12', name: 'Arsenal – Chelsea', starts_at: '2026-10-21T15:00:00+00:00' },
    market: { key: 'h2h', name: 'Résultat du match', line: null },
    selection: { key: 'home', label: '1', name: 'Arsenal' },
    odds: '2.10',
    status: 'won',
  }],
  voids: [],
};

const copyTicket: VerificationCopyTicket = {
  reference: 'R16-7KQ2M9XAPB',
  type: 'single',
  status: 'won',
  live: false,
  placed_at: ticket.placed_at,
  settled_at: ticket.settled_at,
  stake: htg(100_00),
  total_odds: '2.10',
  potential_payout: htg(210_00),
  payout: htg(210_00),
  rules_version: '2026-10-01',
  player: { name: 'Ana Joueuse', account: '••••0007' },
  selections: [{
    event: { name: 'Arsenal – Chelsea', starts_at: '2026-10-21T15:00:00+00:00' },
    market: { name: 'Résultat du match', line: null },
    selection: { label: '1', name: 'Arsenal' },
    odds: '2.10',
    status: 'won',
  }],
  counter_payment: null,
};

const printedCopy = (format: VerificationCopyFormat) => ({
  copy: { id: '5', number: 1, format, reason: 'Litige avec le joueur', printed_by: { id: '99', name: 'Rose Admin' }, printed_at: '2026-12-04T15:00:00+00:00' },
  ticket: copyTicket,
});

const openDialog = async () => {
  const button = await screen.findByRole('button', { name: 'Imprimer une copie de vérification' });
  expect(button).toHaveTextContent(/^Imprimer$/); // texte visible court, nom complet pour les lecteurs d'écran
  expect(button).toHaveClass('vc-print-btn');
  await userEvent.click(button);
  return screen.getByRole('dialog', { name: 'Imprimer une copie de vérification' });
};

describe('copie de vérification d\'un ticket', () => {
  it('n\'affiche pas le bouton sans la permission', async () => {
    mockApi({ 'GET /me': me(['tickets.void']), 'GET /admin/tickets/41': { status: 200, body: { data: ticket } } });

    renderApp('/admin/tickets/41');

    expect(await screen.findByText('Arsenal – Chelsea')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Imprimer une copie de vérification' })).not.toBeInTheDocument();
  });

  it('exige un motif, montre l\'aperçu puis imprime la copie enregistrée par le serveur', async () => {
    let post: RequestInit | undefined;
    mockApi({
      'GET /me': me(['tickets.print_copy']),
      'GET /admin/tickets/41': { status: 200, body: { data: ticket } },
      'POST /admin/tickets/41/verification-copies': (init) => {
        post = init;
        return { status: 201, body: { data: printedCopy('a4') } };
      },
    });

    renderApp('/admin/tickets/41');
    const dialog = await openDialog();

    expect(within(dialog).getByLabelText('Format du papier')).toHaveValue('a4'); // A4 par défaut
    const preview = within(dialog).getByRole('button', { name: 'Aperçu' });
    expect(preview).toBeDisabled(); // motif obligatoire
    await userEvent.type(within(dialog).getByLabelText('Motif (obligatoire)'), 'abc');
    expect(preview).toBeDisabled(); // 5 caractères au moins
    await userEvent.type(within(dialog).getByLabelText('Motif (obligatoire)'), ' : litige');
    await userEvent.click(preview);

    // Aperçu : rien n'est encore enregistré, le numéro sera attribué à l'impression.
    const previewBox = within(dialog).getByLabelText('Aperçu de la copie');
    expect(within(previewBox).getAllByText(NOT_CASHABLE).length).toBeGreaterThanOrEqual(3);
    expect(within(previewBox).getByText('attribué à l\'impression')).toBeInTheDocument();
    expect(post).toBeUndefined();

    await userEvent.click(within(dialog).getByRole('button', { name: 'Imprimer' }));

    expect(await within(dialog).findByText(/Copie n° 1 enregistrée et envoyée à l'impression/)).toBeInTheDocument();
    expect(JSON.parse(String(post?.body))).toEqual({ format: 'a4', reason: 'abc : litige' });
    expect((post?.headers as Record<string, string>)['Idempotency-Key']).toMatch(/^[0-9a-f-]{36}$/);
    await vi.waitFor(() => expect(window.print).toHaveBeenCalledTimes(1)); // après le chargement du logo

    // Document imprimé : contenu renvoyé par le serveur, avec l'auteur et le numéro de copie.
    const printed = document.querySelector('.vc-print-root') as HTMLElement;
    expect(within(printed).getByText('Rose Admin')).toBeInTheDocument();
    expect(within(printed).getAllByText(NOT_CASHABLE).length).toBeGreaterThanOrEqual(3);
  });

  it('propose le dernier format choisi dans ce navigateur', async () => {
    mockApi({ 'GET /me': me(['tickets.print_copy']), 'GET /admin/tickets/41': { status: 200, body: { data: ticket } } });

    renderApp('/admin/tickets/41');
    let dialog = await openDialog();
    await userEvent.selectOptions(within(dialog).getByLabelText('Format du papier'), '58mm');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Annuler' }));
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(localStorage.getItem(FORMAT_STORAGE_KEY)).toBe('58mm');

    dialog = await openDialog();
    expect(within(dialog).getByLabelText('Format du papier')).toHaveValue('58mm');
  });

  it('ouvre le détail depuis la liste par une icône', async () => {
    mockApi({ 'GET /me': me([]), 'GET /admin/tickets': { status: 200, body: page([ticket]) } });

    renderApp('/admin/tickets');

    expect(await screen.findByRole('link', { name: 'Voir le détail du ticket R16-7KQ2M9XAPB' })).toHaveAttribute('href', '/admin/tickets/41');
    expect(screen.queryByRole('button', { name: 'Imprimer une copie de vérification' })).not.toBeInTheDocument();
  });
});

describe('mise en page de la copie', () => {
  it.each(['a4', '80mm', '58mm'] as const)('format %s : mention « non encaissable », ni QR code ni code de vérification', (format) => {
    const { container } = render(<VerificationCopyDocument format={format} ticket={copyTicket} copy={printedCopy(format).copy} />);

    const mentions = screen.getAllByText(NOT_CASHABLE);
    if (format === 'a4') {
      // En haut, en bas et en filigrane.
      expect(mentions).toHaveLength(3);
      expect(container.querySelector('.vc-watermark')).toHaveTextContent(NOT_CASHABLE);
    } else {
      // Encadrée, en haut, en bas et entre chaque partie (4 parties) ; pas de filigrane.
      expect(mentions).toHaveLength(5);
      expect(container.querySelector('.vc-watermark')).toBeNull();
      mentions.forEach((m) => expect(m).toHaveClass('vc-mention-boxed'));
    }

    // Aucun QR code : ni svg ni canvas, et une seule image, le logo noir et blanc du papier choisi.
    expect(container.querySelector('svg, canvas')).toBeNull();
    const images = container.querySelectorAll('img');
    expect(images).toHaveLength(1);
    expect(images[0]).toHaveAttribute('alt', 'Reyel16 Paryaj');
    expect(images[0].getAttribute('src')).toContain(`reyel16-logo-impression-${format === 'a4' ? 'A4' : format}`);
    expect(container.textContent).not.toMatch(/QR|code de vérification/i);
    expect(screen.getByText('Gagné')).toBeInTheDocument(); // statut actuel
    expect(screen.getByText(/••••0007/)).toBeInTheDocument(); // compte masqué
    expect(screen.getByText('Copie n°').nextSibling).toHaveTextContent('1');
  });
});
