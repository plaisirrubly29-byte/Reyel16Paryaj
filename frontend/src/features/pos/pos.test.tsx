import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { ApiError } from '../../shared/api/client';
import { mockApi, player, renderApp } from '../../test/renderApp';
import { posErrorMessage } from './errors';

afterEach(() => vi.unstubAllGlobals());

const NBSP = new RegExp(`[${String.fromCharCode(0xa0, 0x202f)}]`, 'g');
const text = (el: Element | null) => (el?.textContent ?? '').replace(NBSP, ' ');

const cashier = { ...player, id: '7', name: 'Jean Caissier', mfa: { enabled: true, verified: true, required: true } };
const outlet = (status = 'active') => ({ id: '1', code: 'PDV-0001', name: 'Delmas', address: null, status, currency: 'HTG', activated_at: null, role: 'cashier' });
const register = (extra: Record<string, unknown> = {}) => ({
  id: '10', code: 'C1', name: 'Caisse 1', status: 'active', print_profile: 'thermal_80',
  operations: ['deposit', 'view'], blocked: { register: false, operations: [] }, ...extra,
});
const session = (extra: Record<string, unknown> = {}) => ({
  id: '5', register: { id: '10', code: 'C1' }, status: 'open', currency: 'HTG', opened_at: '2026-12-05T13:02:00+00:00',
  opening_float_minor: 250_000, closed_at: null, ...extra,
});
const customer = { display_name: 'Marie D.', phone_masked: '34•• ••56', customer_token: 'jeton-1', expires_in_minutes: 10 };
const receipt = {
  reference: 'POS-20261205-ABCDEFGHJK', type: 'deposit', created_at: '2026-12-05T14:00:00+00:00',
  outlet: { code: 'PDV-0001', name: 'Delmas' }, register: { code: 'C1' }, cashier: { name: 'Jean Caissier' },
  customer: { display_name: 'Marie D.', phone_masked: '34•• ••56' }, amount_minor: 100_000, currency: 'HTG', replayed: false,
};
const refusal = (status: number, code: string) => ({ status, body: { error: { code, message: `Refus ${code}` } } });

const R = '/pos/outlets/1/registers/10';
function base(over: { outlet?: unknown; register?: unknown; session?: unknown } = {}) {
  return {
    'GET /me': { status: 200, body: { data: cashier } },
    'GET /pos/outlets': { status: 200, body: { data: [over.outlet ?? outlet()] } },
    'GET /pos/outlets/1/my-registers': { status: 200, body: { data: [over.register ?? register()] } },
    [`GET ${R}/session`]: { status: 200, body: { data: over.session === undefined ? session() : over.session } },
  };
}

/** Saisie au pavé numérique (touches à l'écran, comme au doigt sur le H10). */
async function keypad(name: string, digits: string) {
  const pad = await screen.findByRole('group', { name });
  for (const d of digits) await userEvent.click(within(pad).getByRole('button', { name: d }));
}

/** Parcours du dépôt jusqu'au récapitulatif. */
async function upToReview(amount = '1000') {
  await keypad('Téléphone du client', '34123456');
  await userEvent.click(screen.getByRole('button', { name: 'Chercher le compte' }));
  await userEvent.click(await screen.findByRole('button', { name: 'Oui, c’est bien son compte' }));
  await keypad('Montant du dépôt', amount);
  await userEvent.click(screen.getByRole('button', { name: 'Continuer' }));
  await screen.findByRole('region', { name: 'Récapitulatif du dépôt' });
}

const posts = (fetchMock: ReturnType<typeof mockApi>, suffix: string) =>
  fetchMock.mock.calls.filter(([u, init]) => String(u).endsWith(suffix) && init?.method === 'POST');

describe('accès à l’espace Caissier', () => {
  it('sans session, renvoie vers la connexion de la caisse', async () => {
    mockApi({ 'GET /me': { status: 401, body: { error: { code: 'unauthenticated', message: 'Authentification requise.' } } } });
    renderApp('/pos');
    // Premier test du fichier : la page de connexion se charge à froid (comme dans pos-manage.test.tsx).
    expect(await screen.findByRole('heading', { name: 'Connexion caisse' }, { timeout: 8000 })).toBeInTheDocument();
  });

  it('demande le code MFA avant toute caisse', async () => {
    mockApi({ 'GET /me': { status: 200, body: { data: { ...cashier, mfa: { enabled: true, verified: false, required: true } } } } });
    renderApp('/pos');
    expect(await screen.findByRole('heading', { name: 'Vérification en deux étapes' })).toBeInTheDocument();
  });

  it('refuse un compte qui n’est pas un compte de point de vente', async () => {
    mockApi({ 'GET /me': { status: 200, body: { data: player } } }); // GET /pos/outlets : 404
    renderApp('/pos');
    expect(await screen.findByText('Espace réservé aux points de vente')).toBeInTheDocument();
  });

  it('liste les caisses attribuées avec leur état', async () => {
    mockApi({ ...base(), 'GET /pos/outlets/1/my-registers': { status: 200, body: { data: [register(), register({ id: '11', code: 'C2', blocked: { register: true, operations: [] } })] } } });
    renderApp('/pos');
    const c1 = await screen.findByRole('link', { name: /C1/ });
    expect(text(c1)).toContain('Disponible');
    expect(text(screen.getByRole('link', { name: /C2/ }))).toContain('Bloquée');
  });

  it('la déconnexion mène à une connexion neutre : la personne suivante n’hérite pas de la page quittée', async () => {
    let connected = true;
    mockApi({
      ...base(),
      'GET /me': () => (connected ? { status: 200, body: { data: cashier } } : { status: 401, body: { error: { code: 'unauthenticated', message: 'Authentification requise.' } } }),
      'POST /auth/logout': () => { connected = false; return { status: 204 }; },
    });
    const router = renderApp(R);
    await userEvent.click(await screen.findByRole('button', { name: 'Déconnexion' }));
    expect(await screen.findByRole('heading', { name: 'Connexion caisse' })).toBeInTheDocument();
    await waitFor(() => expect(connected).toBe(false));
    expect(router.state.location.pathname).toBe('/pos/login');
    expect(router.state.location.search).toBe(''); // sans ?redirect= vers la page de l'utilisateur précédent
  });
});

describe('affichage selon les permissions et les blocages', () => {
  it('propose le dépôt seulement s’il est permis', async () => {
    mockApi(base());
    renderApp(R);
    expect(await screen.findByRole('link', { name: 'Dépôt' })).toBeInTheDocument();
  });

  it('cache le dépôt sans la permission, avec un message clair', async () => {
    mockApi(base({ register: register({ operations: ['view'] }) }));
    renderApp(R);
    expect(await screen.findByText('Opération non autorisée')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Dépôt' })).toBeNull();
  });

  it('cache le dépôt bloqué par le Super Admin', async () => {
    mockApi(base({ register: register({ blocked: { register: false, operations: ['deposit'] } }) }));
    renderApp(R);
    expect(await screen.findByText('Le dépôt est bloqué sur cette caisse par le Super Admin.')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Dépôt' })).toBeNull();
  });

  it('caisse bloquée entièrement : bandeau et aucune opération', async () => {
    mockApi(base({ register: register({ blocked: { register: true, operations: [] } }) }));
    renderApp(R);
    expect(await screen.findByText('Caisse bloquée')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Dépôt' })).toBeNull();
  });

  it('point de vente non ouvert : pas d’ouverture de session', async () => {
    mockApi(base({ outlet: outlet('suspended'), session: null }));
    renderApp(R);
    expect(await screen.findByText('Point de vente non ouvert')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Ouvrir la session' })).toBeNull();
  });

  it('la page du dépôt rappelle d’ouvrir la caisse si la session n’est pas ouverte', async () => {
    mockApi(base({ session: null }));
    renderApp(`${R}/deposit`);
    expect(await screen.findByText('Caisse non ouverte')).toBeInTheDocument();
    expect(screen.queryByRole('group', { name: 'Téléphone du client' })).toBeNull();
  });
});

describe('session de caisse', () => {
  it('ouvre la session avec le fonds saisi au pavé', async () => {
    const fetchMock = mockApi({ ...base({ session: null }), [`POST ${R}/session`]: { status: 201, body: { data: session() } } });
    renderApp(R);
    await keypad('Fonds d’ouverture', '2500');
    expect(text(screen.getByLabelText('Fonds d’ouverture', { selector: 'output' }))).toContain('2 500,00');
    await userEvent.click(screen.getByRole('button', { name: 'Ouvrir la session' }));

    expect(await screen.findByRole('link', { name: 'Dépôt' })).toBeInTheDocument();
    const [post] = posts(fetchMock, `${R}/session`);
    expect(JSON.parse(String(post[1]!.body))).toEqual({ opening_float_minor: 250_000 });
    expect((post[1]!.headers as Record<string, string>)['Idempotency-Key']).toBeTruthy();
  });

  it('ferme à l’aveugle : le montant attendu n’apparaît qu’après la fermeture', async () => {
    const fetchMock = mockApi({
      ...base(),
      [`POST ${R}/session/close`]: { status: 200, body: { data: session({ status: 'closed', counted_minor: 240_000, expected_minor: 250_000, difference_minor: -10_000, close_alert: true }) } },
    });
    renderApp(R);
    await userEvent.click(await screen.findByRole('button', { name: 'Fermer la session' }));

    const panel = screen.getByRole('region', { name: 'Fermer la session' });
    expect(within(panel).queryByText('Montant attendu')).toBeNull();
    await keypad('Espèces comptées', '2400');
    await userEvent.click(within(panel).getByRole('button', { name: 'Fermer la session' }));

    const result = await screen.findByRole('region', { name: 'Session fermée' });
    expect(text(result)).toContain('Montant attendu');
    expect(text(result)).toContain('-100,00');
    expect(within(result).getByText('Écart enregistré')).toBeInTheDocument();
    // Aucune notification n'existe : l'écran ne doit pas promettre qu'elle a été envoyée.
    expect(text(result)).toContain('sera vérifié par l’Admin du point de vente');
    expect(text(result)).not.toContain('signalé');
    expect(JSON.parse(String(posts(fetchMock, '/session/close')[0][1]!.body))).toEqual({ counted_minor: 240_000 });
  });

  it('montre le refus du serveur à l’ouverture', async () => {
    mockApi({ ...base({ session: null }), [`POST ${R}/session`]: refusal(409, 'register_session_open') });
    renderApp(R);
    await keypad('Fonds d’ouverture', '100');
    await userEvent.click(screen.getByRole('button', { name: 'Ouvrir la session' }));
    expect(await screen.findByText('Caisse déjà ouverte')).toBeInTheDocument();
  });
});

describe('dépôt au guichet', () => {
  it('recherche, confirmation du client, montant, reçu sans solde', async () => {
    const fetchMock = mockApi({
      ...base(),
      [`POST ${R}/customers/lookup`]: { status: 200, body: { data: customer } },
      [`POST ${R}/deposits`]: { status: 201, body: { data: receipt } },
    });
    renderApp(`${R}/deposit`);
    await upToReview('1000');
    expect(text(screen.getByRole('region', { name: 'Récapitulatif du dépôt' }))).toContain('1 000,00');
    await userEvent.click(screen.getByRole('button', { name: 'Confirmer le dépôt' }));

    const done = await screen.findByRole('region', { name: 'Reçu du dépôt' });
    expect(text(done)).toContain('POS-20261205-ABCDEFGHJK');
    expect(text(done)).toContain('Marie D.');
    expect(text(done).toLowerCase()).not.toContain('solde');

    expect(JSON.parse(String(posts(fetchMock, '/customers/lookup')[0][1]!.body))).toEqual({ phone: '34123456' });
    expect(JSON.parse(String(posts(fetchMock, '/deposits')[0][1]!.body))).toEqual({ customer_token: 'jeton-1', amount_minor: 100_000 });
  });

  // V2-H16 : reçu imprimé au format de la caisse, à l'heure d'Haïti, jamais le solde.
  it.each([
    ['h10_58', 'pr-58mm'],
    ['desktop_80', 'pr-80mm'],
    ['a4', 'pr-a4'],
  ])('reçu imprimé : profil %s → feuille %s, mentions complètes, sans solde', async (profile, paperClass) => {
    let printed: { text: string; classes: string; logo: string | null; printingClass: boolean; page: string } | null = null;
    const print = vi.spyOn(window, 'print').mockImplementation(() => {
      const root = document.querySelector('.pos-print-root');
      printed = {
        text: root?.textContent ?? '',
        classes: root?.querySelector('.pr-doc')?.className ?? '',
        logo: root?.querySelector('img')?.getAttribute('src') ?? null,
        printingClass: document.body.classList.contains('pos-printing'),
        page: Array.from(document.head.querySelectorAll('style')).map((s) => s.textContent ?? '').find((t) => t.includes('@page')) ?? '',
      };
    });
    mockApi({
      ...base({ register: register({ print_profile: profile }) }),
      [`POST ${R}/customers/lookup`]: { status: 200, body: { data: customer } },
      [`POST ${R}/deposits`]: { status: 201, body: { data: receipt } },
    });
    renderApp(`${R}/deposit`);
    await upToReview('1000');
    await userEvent.click(screen.getByRole('button', { name: 'Confirmer le dépôt' }));
    await screen.findByRole('region', { name: 'Reçu du dépôt' });

    // Reçu papier au choix du client : rien ne s'imprime sans le bouton.
    await new Promise((r) => setTimeout(r, 50));
    expect(print).not.toHaveBeenCalled();
    await userEvent.click(screen.getByRole('button', { name: 'Imprimer un reçu (si le client le demande)' }));
    await waitFor(() => expect(print).toHaveBeenCalledTimes(1));

    expect(printed!.printingClass).toBe(true);
    expect(printed!.classes).toContain(paperClass);
    expect(printed!.logo).toBeTruthy();
    // Format de page valide posé pendant l'impression (« 80mm auto » était ignoré : page A4).
    expect(printed!.page).toMatch(/@page \{ size: (A4 portrait|\d+mm \d+mm);/);
    expect(printed!.page).not.toContain('auto');
    for (const part of ['Reçu de dépôt', 'POS-20261205-ABCDEFGHJK', 'Delmas (PDV-0001)', 'C1', 'Jean Caissier', 'Marie D.', '34•• ••56']) {
      expect(printed!.text).toContain(part);
    }
    expect(printed!.text).toMatch(/1\s000,00\sHTG/);
    // 14:00 UTC = 09:00 à Port-au-Prince (UTC−5 en décembre).
    expect(printed!.text).toMatch(/05\/12\/2026\D+09:00/);
    expect(printed!.text.toLowerCase()).not.toContain('solde');
    // Écran d'impression commun (main, 0b5adff) : la feuille reste à l'écran jusqu'à « Terminé », puis disparaît.
    await userEvent.click(await screen.findByRole('button', { name: 'Terminé' }));
    await waitFor(() => expect(document.querySelector('.pos-print-root')).toBeNull());
    expect(document.body.classList.contains('pos-printing')).toBe(false);
    print.mockRestore();
  });

  it('double clic sur Confirmer : un seul dépôt envoyé', async () => {
    let release: () => void = () => {};
    const slow = new Promise<void>((r) => { release = r; });
    const fetchMock = mockApi({
      ...base(),
      [`POST ${R}/customers/lookup`]: { status: 200, body: { data: customer } },
    });
    const inner = fetchMock.getMockImplementation()!;
    fetchMock.mockImplementation(async (input, init) => {
      if (String(input).endsWith('/deposits')) { await slow; return new Response(JSON.stringify({ data: receipt }), { status: 201 }); }
      return inner(input, init);
    });
    renderApp(`${R}/deposit`);
    await upToReview();

    const confirm = screen.getByRole('button', { name: 'Confirmer le dépôt' });
    await userEvent.dblClick(confirm);
    await userEvent.click(confirm);
    release();

    await screen.findByRole('region', { name: 'Reçu du dépôt' });
    expect(posts(fetchMock, '/deposits')).toHaveLength(1);
  });

  it('après une coupure réseau, le renvoi garde la même clé : pas de double dépôt', async () => {
    let calls = 0;
    const fetchMock = mockApi({ ...base(), [`POST ${R}/customers/lookup`]: { status: 200, body: { data: customer } } });
    const inner = fetchMock.getMockImplementation()!;
    fetchMock.mockImplementation(async (input, init) => {
      if (String(input).endsWith('/deposits')) {
        calls++;
        if (calls === 1) throw new TypeError('Failed to fetch');
        return new Response(JSON.stringify({ data: receipt }), { status: 201 });
      }
      return inner(input, init);
    });
    renderApp(`${R}/deposit`);
    await upToReview();

    await userEvent.click(screen.getByRole('button', { name: 'Confirmer le dépôt' }));
    expect(await screen.findByText('Connexion impossible')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Réessayer le dépôt' }));
    await screen.findByRole('region', { name: 'Reçu du dépôt' });

    const keys = posts(fetchMock, '/deposits').map(([, init]) => (init!.headers as Record<string, string>)['Idempotency-Key']);
    expect(keys).toHaveLength(2);
    expect(keys[0]).toBe(keys[1]);
  });

  // Revue de sécurité du 05/12 : une issue inconnue ne doit jamais produire une nouvelle clé (sinon second dépôt).
  it.each([
    ['opération encore en cours (409)', () => new Response(JSON.stringify(refusal(409, 'idempotency_request_in_progress').body), { status: 409 })],
    ['passerelle (502, sans corps JSON)', () => new Response('<html>Bad Gateway</html>', { status: 502 })],
    ['délai de la passerelle (504)', () => new Response('', { status: 504 })],
    ['erreur du serveur (500)', () => new Response(JSON.stringify(refusal(500, 'server_error').body), { status: 500 })],
  ])('issue inconnue — %s : même clé au renvoi, montant figé', async (_label, firstResponse) => {
    let calls = 0;
    const fetchMock = mockApi({ ...base(), [`POST ${R}/customers/lookup`]: { status: 200, body: { data: customer } } });
    const inner = fetchMock.getMockImplementation()!;
    fetchMock.mockImplementation(async (input, init) => {
      if (String(input).endsWith('/deposits')) {
        calls++;
        return calls === 1 ? firstResponse() : new Response(JSON.stringify({ data: { ...receipt, replayed: true } }), { status: 200 });
      }
      return inner(input, init);
    });
    renderApp(`${R}/deposit`);
    await upToReview();

    await userEvent.click(screen.getByRole('button', { name: 'Confirmer le dépôt' }));
    const retry = await screen.findByRole('button', { name: 'Réessayer le dépôt' });
    expect(screen.getByText(/Le dépôt est peut-être déjà passé/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Modifier le montant' })).toBeDisabled();
    await userEvent.click(retry);
    await screen.findByRole('region', { name: 'Reçu du dépôt' });

    const keys = posts(fetchMock, '/deposits').map(([, init]) => (init!.headers as Record<string, string>)['Idempotency-Key']);
    expect(keys).toHaveLength(2);
    expect(keys[0]).toBe(keys[1]);
  });

  it('refus certain (limite du joueur) : nouvelle clé pour le nouvel essai', async () => {
    let calls = 0;
    const fetchMock = mockApi({ ...base(), [`POST ${R}/customers/lookup`]: { status: 200, body: { data: customer } } });
    const inner = fetchMock.getMockImplementation()!;
    fetchMock.mockImplementation(async (input, init) => {
      if (String(input).endsWith('/deposits')) {
        calls++;
        return calls === 1
          ? new Response(JSON.stringify(refusal(422, 'deposit_limit_exceeded').body), { status: 422 })
          : new Response(JSON.stringify({ data: receipt }), { status: 201 });
      }
      return inner(input, init);
    });
    renderApp(`${R}/deposit`);
    await upToReview();

    await userEvent.click(screen.getByRole('button', { name: 'Confirmer le dépôt' }));
    expect(await screen.findByText('Limite de dépôt atteinte')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Modifier le montant' })).toBeEnabled();
    await userEvent.click(screen.getByRole('button', { name: 'Confirmer le dépôt' }));
    await screen.findByRole('region', { name: 'Reçu du dépôt' });

    const keys = posts(fetchMock, '/deposits').map(([, init]) => (init!.headers as Record<string, string>)['Idempotency-Key']);
    expect(keys).toHaveLength(2);
    expect(keys[0]).not.toBe(keys[1]);
  });

  it('recherche déjà utilisée pour un autre montant : retour à la saisie du téléphone', async () => {
    mockApi({ ...base(), [`POST ${R}/customers/lookup`]: { status: 200, body: { data: customer } }, [`POST ${R}/deposits`]: refusal(409, 'idempotency_key_reused') });
    renderApp(`${R}/deposit`);
    await upToReview();
    await userEvent.click(screen.getByRole('button', { name: 'Confirmer le dépôt' }));

    expect(await screen.findByText('Opération déjà envoyée')).toBeInTheDocument();
    expect(screen.getByRole('group', { name: 'Téléphone du client' })).toBeInTheDocument();
  });

  it.each([
    ['deposit_limit_exceeded', 422, 'Limite de dépôt atteinte'],
    ['kyc_required', 422, 'Identité non vérifiée'],
    ['register_blocked', 409, 'Caisse bloquée'],
    ['operation_blocked', 409, 'Opération bloquée'],
    ['session_required', 409, 'Caisse non ouverte'],
    ['outlet_not_active', 409, 'Point de vente non ouvert'],
    ['too_many_requests', 429, 'Trop d’opérations'],
  ])('refus %s : message clair, aucun reçu', async (code, status, title) => {
    mockApi({ ...base(), [`POST ${R}/customers/lookup`]: { status: 200, body: { data: customer } }, [`POST ${R}/deposits`]: refusal(status, code) });
    renderApp(`${R}/deposit`);
    await upToReview();
    await userEvent.click(screen.getByRole('button', { name: 'Confirmer le dépôt' }));

    const alert = await screen.findByRole('alert');
    expect(text(alert)).toContain(title);
    expect(screen.queryByRole('region', { name: 'Reçu du dépôt' })).toBeNull();
  });

  it('recherche expirée : retour à la saisie du téléphone', async () => {
    mockApi({ ...base(), [`POST ${R}/customers/lookup`]: { status: 200, body: { data: customer } }, [`POST ${R}/deposits`]: refusal(422, 'customer_token_expired') });
    renderApp(`${R}/deposit`);
    await upToReview();
    await userEvent.click(screen.getByRole('button', { name: 'Confirmer le dépôt' }));

    expect(await screen.findByText('Recherche expirée')).toBeInTheDocument();
    expect(screen.getByRole('group', { name: 'Téléphone du client' })).toBeInTheDocument();
  });

  it('compte introuvable : message et aucune confirmation', async () => {
    mockApi({ ...base(), [`POST ${R}/customers/lookup`]: refusal(404, 'customer_not_found') });
    renderApp(`${R}/deposit`);
    await keypad('Téléphone du client', '34999999');
    await userEvent.click(screen.getByRole('button', { name: 'Chercher le compte' }));

    expect(await screen.findByText('Compte introuvable')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Oui, c’est bien son compte' })).toBeNull();
  });
});

describe('retrait au guichet (lecture du code)', () => {
  const withdrawalRegister = () => register({ operations: ['deposit', 'withdrawal', 'view'] });
  const check = (extra: Record<string, unknown> = {}) => ({
    reference: 'wd_abc123', amount_minor: 150_000, currency: 'HTG',
    customer: { full_name: 'Marie Dupont', birth_date: '1990-01-31' },
    document: { type: 'cin', label: 'Carte d’identification nationale (CIN)' },
    expires_at: '2026-12-09T14:00:00+00:00', approval_required: false, approval: null, ...extra,
  });

  async function readCode(digits = '0123456789') {
    await keypad('Code de retrait', digits);
    await userEvent.click(screen.getByRole('button', { name: 'Lire le code' }));
  }

  it('propose le retrait seulement s’il est permis', async () => {
    mockApi(base({ register: withdrawalRegister() }));
    renderApp(R);
    expect(await screen.findByRole('link', { name: 'Retrait' })).toBeInTheDocument();
  });

  it('sans la permission « Retrait », pas de bouton', async () => {
    mockApi(base());
    renderApp(R);
    expect(await screen.findByRole('link', { name: 'Dépôt' })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Retrait' })).toBeNull();
  });

  it('lit le code (zéro en tête gardé) et montre ce qu’il faut vérifier sur la pièce, sans payer', async () => {
    const fetchMock = mockApi({ ...base({ register: withdrawalRegister() }), [`POST ${R}/withdrawal-codes/lookup`]: { status: 200, body: { data: check() } } });
    renderApp(`${R}/withdrawal`);

    await keypad('Code de retrait', '0123456789');
    expect(text(screen.getByLabelText('Code saisi', { selector: 'output' }))).toBe('012 345 6789');
    await userEvent.click(screen.getByRole('button', { name: 'Lire le code' }));

    const panel = await screen.findByRole('region', { name: 'Vérification du retrait' });
    expect(text(panel)).toContain('1 500,00');
    expect(within(panel).getByText('Marie Dupont')).toBeInTheDocument();
    expect(within(panel).getByText('31/01/1990')).toBeInTheDocument();
    expect(within(panel).getAllByText(/Carte d’identification nationale \(CIN\)/).length).toBeGreaterThan(0);
    expect(within(panel).queryByText('Validation de l’Admin PDV nécessaire')).toBeNull();
    expect(within(panel).getByRole('button', { name: 'Payer le retrait' })).toBeDisabled();

    const calls = posts(fetchMock, '/withdrawal-codes/lookup');
    expect(calls).toHaveLength(1);
    expect(JSON.parse(String(calls[0][1]!.body))).toEqual({ code: '0123456789' });
    expect(fetchMock.mock.calls.filter(([, init]) => init?.method === 'POST')).toHaveLength(1); // rien d'autre n'est envoyé
  });

  it('annonce la validation de l’Admin PDV au-delà du seuil', async () => {
    mockApi({ ...base({ register: withdrawalRegister() }), [`POST ${R}/withdrawal-codes/lookup`]: { status: 200, body: { data: check({ approval_required: true }) } } });
    renderApp(`${R}/withdrawal`);
    await readCode();
    expect(await screen.findByText('Validation de l’Admin PDV nécessaire')).toBeInTheDocument();
  });

  it('demande la validation, puis l’écran suit la décision tout seul', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    let status = 'pending';
    const state = () => ({ id: '21', status, amount_minor: 150_000, currency: 'HTG', requested_at: '2026-12-10T13:00:00+00:00',
      decided_by: status === 'pending' ? null : 'Paul Admin', decided_at: status === 'pending' ? null : '2026-12-10T13:05:00+00:00',
      reason: status === 'pending' ? null : 'Pièce et visage vérifiés' });
    const fetchMock = mockApi({
      ...base({ register: withdrawalRegister() }),
      [`POST ${R}/withdrawal-codes/lookup`]: { status: 200, body: { data: check({ approval_required: true }) } },
      [`POST ${R}/withdrawal-approvals`]: () => ({ status: 201, body: { data: state() } }),
      [`GET ${R}/withdrawal-approvals/21`]: () => ({ status: 200, body: { data: state() } }),
    });
    renderApp(`${R}/withdrawal`);
    await readCode('0123456789');

    await userEvent.click(await screen.findByRole('button', { name: 'Demander la validation' }));
    expect(await screen.findByText('En attente de l’Admin du point de vente')).toBeInTheDocument();
    const [post] = posts(fetchMock, '/withdrawal-approvals');
    expect(JSON.parse(String(post[1]!.body))).toEqual({ code: '0123456789' });
    expect((post[1]!.headers as Record<string, string>)['Idempotency-Key']).toBeTruthy();
    // Relecture automatique marquée « poll » : elle ne compte pas comme une activité du caissier.
    const reads = () => fetchMock.mock.calls.filter(([u]) => new URL(String(u)).pathname.endsWith('/withdrawal-approvals/21'));
    expect(new URL(String(reads()[0][0])).searchParams.get('poll')).toBe('1');

    status = 'approved';
    await act(async () => { await vi.advanceTimersByTimeAsync(15_500); });
    expect(await screen.findByText(/Validé par Paul Admin/)).toBeInTheDocument();
    expect(screen.getByText('Motif : Pièce et visage vérifiés')).toBeInTheDocument();
    // Plus de relecture après la décision.
    const count = reads().length;
    await act(async () => { await vi.advanceTimersByTimeAsync(31_000); });
    expect(reads()).toHaveLength(count);
    // Le paiement reste désactivé jusqu'au circuit de paiement.
    expect(screen.getByRole('button', { name: 'Payer le retrait' })).toBeDisabled();
    vi.useRealTimers();
  });

  it('un refus montre le motif et permet de redemander', async () => {
    const refused = { id: '20', status: 'refused', amount_minor: 150_000, currency: 'HTG', requested_at: '2026-12-10T12:00:00+00:00',
      decided_by: 'Paul Admin', decided_at: '2026-12-10T12:05:00+00:00', reason: 'Visage différent de la photo' };
    const fetchMock = mockApi({
      ...base({ register: withdrawalRegister() }),
      [`POST ${R}/withdrawal-codes/lookup`]: { status: 200, body: { data: check({ approval_required: true, approval: refused }) } },
      [`GET ${R}/withdrawal-approvals/20`]: { status: 200, body: { data: refused } },
      [`POST ${R}/withdrawal-approvals`]: { status: 201, body: { data: { ...refused, id: '22', status: 'pending', decided_by: null, decided_at: null, reason: null } } },
      [`GET ${R}/withdrawal-approvals/22`]: { status: 200, body: { data: { ...refused, id: '22', status: 'pending', decided_by: null, decided_at: null, reason: null } } },
    });
    renderApp(`${R}/withdrawal`);
    await readCode();

    expect(await screen.findByText('Refusé par Paul Admin')).toBeInTheDocument();
    expect(screen.getByText('Motif : Visage différent de la photo')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Redemander la validation' }));
    expect(await screen.findByText('En attente de l’Admin du point de vente')).toBeInTheDocument();
    expect(posts(fetchMock, '/withdrawal-approvals')).toHaveLength(1);
  });

  it('une demande dont le retrait n’est plus valable arrête l’attente', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    const pending = { id: '30', status: 'pending', amount_minor: 150_000, currency: 'HTG', requested_at: '2026-12-10T12:00:00+00:00',
      decided_by: null, decided_at: null, reason: null, still_valid: true };
    let stillValid = true;
    const fetchMock = mockApi({
      ...base({ register: withdrawalRegister() }),
      [`POST ${R}/withdrawal-codes/lookup`]: { status: 200, body: { data: check({ approval_required: true, approval: pending }) } },
      [`GET ${R}/withdrawal-approvals/30`]: () => ({ status: 200, body: { data: { ...pending, still_valid: stillValid } } }),
    });
    renderApp(`${R}/withdrawal`);
    await readCode();
    expect(await screen.findByText('En attente de l’Admin du point de vente')).toBeInTheDocument();

    // Le code expire pendant l'attente : l'écran le dit, n'attend plus et ne propose pas de redemander.
    stillValid = false;
    await act(async () => { await vi.advanceTimersByTimeAsync(15_500); });
    expect(await screen.findByText('Ce retrait n’est plus valable')).toBeInTheDocument();
    expect(screen.queryByText('En attente de l’Admin du point de vente')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /demander la validation/i })).not.toBeInTheDocument();
    const reads = () => fetchMock.mock.calls.filter(([u]) => new URL(String(u)).pathname.endsWith('/withdrawal-approvals/30'));
    const count = reads().length;
    await act(async () => { await vi.advanceTimersByTimeAsync(31_000); });
    expect(reads()).toHaveLength(count);
    vi.useRealTimers();
  });

  it('« Lire un autre code » repart d’un code vide', async () => {
    mockApi({ ...base({ register: withdrawalRegister() }), [`POST ${R}/withdrawal-codes/lookup`]: { status: 200, body: { data: check() } } });
    renderApp(`${R}/withdrawal`);
    await readCode();
    await userEvent.click(await screen.findByRole('button', { name: 'Lire un autre code' }));
    expect(text(await screen.findByLabelText('Code saisi', { selector: 'output' }))).toBe('··· ··· ····');
    expect(screen.getByRole('button', { name: 'Lire le code' })).toBeDisabled();
  });

  it('code invalide : message clair, aucune fiche', async () => {
    mockApi({ ...base({ register: withdrawalRegister() }), [`POST ${R}/withdrawal-codes/lookup`]: refusal(422, 'withdrawal_code_invalid') });
    renderApp(`${R}/withdrawal`);
    await readCode();
    expect(await screen.findByText('Code invalide ou expiré')).toBeInTheDocument();
    expect(screen.queryByRole('region', { name: 'Vérification du retrait' })).toBeNull();
  });

  it('saisie bloquée : l’heure de fin donnée par le serveur est affichée', async () => {
    mockApi({ ...base({ register: withdrawalRegister() }), [`POST ${R}/withdrawal-codes/lookup`]: { status: 429, body: { error: {
      code: 'withdrawal_codes_locked', message: 'Trop de codes faux sur cette caisse : saisie des codes bloquée jusqu’à 14:35.', details: { retry_after_seconds: 900 },
    } } } });
    renderApp(`${R}/withdrawal`);
    await readCode();
    expect(await screen.findByText('Saisie des codes bloquée')).toBeInTheDocument();
    expect(screen.getByText(/bloquée jusqu’à 14:35/)).toBeInTheDocument();
  });

  it('compte non payable : message du retrait, pas celui du dépôt', async () => {
    mockApi({ ...base({ register: withdrawalRegister() }), [`POST ${R}/withdrawal-codes/lookup`]: refusal(422, 'customer_unavailable') });
    renderApp(`${R}/withdrawal`);
    await readCode();
    expect(await screen.findByText('Retrait impossible au guichet')).toBeInTheDocument();
    expect(screen.queryByText('Dépôt impossible sur ce compte')).toBeNull();
  });

  it('la page du retrait rappelle d’ouvrir la caisse si la session n’est pas ouverte', async () => {
    mockApi(base({ register: withdrawalRegister(), session: null }));
    renderApp(`${R}/withdrawal`);
    expect(await screen.findByText('Caisse non ouverte')).toBeInTheDocument();
    expect(screen.queryByRole('group', { name: 'Code de retrait' })).toBeNull();
  });
});

describe('déconnexion après inactivité (POS partagé)', () => {
  afterEach(() => vi.useRealTimers());

  // Délai du serveur : 5 minutes (paramètre du Super Admin), l'avertissement vient une minute avant.
  function idleApi(extra: Record<string, unknown> = {}) {
    let connected = true;
    const fetchMock = mockApi({
      ...base(),
      'GET /me': () => (connected ? { status: 200, body: { data: cashier } } : { status: 401, body: { error: { code: 'unauthenticated', message: 'Authentification requise.' } } }),
      'GET /pos/outlets': { status: 200, body: { data: [outlet()], meta: { idle_logout_minutes: 5 } } },
      'POST /auth/logout': () => { connected = false; return { status: 204 }; },
      ...extra,
    });
    return fetchMock;
  }
  const wait = (ms: number) => act(async () => { await vi.advanceTimersByTimeAsync(ms); });
  const outletCalls = (fetchMock: ReturnType<typeof mockApi>) =>
    fetchMock.mock.calls.filter(([u, init]) => new URL(String(u)).pathname.endsWith('/pos/outlets') && (init?.method ?? 'GET') === 'GET').length;

  it('prévient une minute avant ; « Je suis là » repousse l’échéance', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    idleApi();
    renderApp('/pos');
    await screen.findByRole('link', { name: /C1/ });

    await wait(3 * 60_000 + 30_000);
    expect(screen.queryByRole('alertdialog')).toBeNull();

    await wait(31_000);
    const dialog = await screen.findByRole('alertdialog', { name: 'Toujours là ?' });
    expect(text(dialog)).toContain('la caisse se déconnecte dans');
    expect(text(dialog)).toContain('Votre session de caisse reste ouverte.');

    await userEvent.click(within(dialog).getByRole('button', { name: 'Je suis là' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());

    // L'échéance repart du clic : rien avant 4 minutes.
    await wait(3 * 60_000 + 50_000);
    expect(screen.queryByRole('alertdialog')).toBeNull();
    expect(screen.getByRole('link', { name: /C1/ })).toBeInTheDocument();
  });

  it('à l’échéance, vide l’écran et revient à une connexion neutre, en disant pourquoi', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    const fetchMock = idleApi();
    const router = renderApp(R);
    await screen.findByRole('heading', { name: /C1/ });

    await wait(5 * 60_000 + 1_000);
    expect(await screen.findByRole('heading', { name: 'Connexion caisse' })).toBeInTheDocument();
    expect(screen.getByText('Caisse déconnectée')).toBeInTheDocument();
    expect(router.state.location.pathname).toBe('/pos/login');
    expect(router.state.location.search).toBe('');
    await waitFor(() => expect(posts(fetchMock, '/auth/logout')).toHaveLength(1));
    expect(screen.queryByRole('heading', { name: /C1/ })).toBeNull();
  });

  it('signale l’activité du caissier au serveur, au plus une fois par minute', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    const fetchMock = idleApi();
    renderApp('/pos');
    await screen.findByRole('link', { name: /C1/ });
    const before = outletCalls(fetchMock);

    await wait(61_000);
    await userEvent.keyboard('{Shift}');
    await waitFor(() => expect(outletCalls(fetchMock)).toBe(before + 1));

    // Nouvelle action 10 s plus tard : signalée seulement à la fin de la minute.
    await wait(10_000);
    await userEvent.keyboard('{Shift}');
    expect(outletCalls(fetchMock)).toBe(before + 1);
    await wait(51_000);
    await waitFor(() => expect(outletCalls(fetchMock)).toBe(before + 2));
  });

  it('les rafraîchissements automatiques sont marqués pour ne pas compter comme une activité', async () => {
    const fetchMock = idleApi();
    renderApp('/pos');
    await screen.findByRole('link', { name: /C1/ });
    const call = fetchMock.mock.calls.find(([u]) => String(u).includes('/my-registers'));
    expect(new URL(String(call?.[0])).searchParams.get('poll')).toBe('1');
  });

  it('ne surveille rien sans compte de point de vente', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    mockApi({ 'GET /me': { status: 200, body: { data: player } } }); // GET /pos/outlets : 404
    renderApp('/pos');
    await screen.findByText('Espace réservé aux points de vente');
    await wait(20 * 60_000);
    expect(screen.queryByRole('alertdialog')).toBeNull();
    expect(screen.getByText('Espace réservé aux points de vente')).toBeInTheDocument();
  });
});

describe('code malveillant affiché comme du texte (spec § 14.2)', () => {
  const SCRIPT = '<script>alert(1)</script>';
  const IMG = '<img src=x onerror=alert(1)>';
  const injected = () => document.body.querySelector('script, img[onerror], [onerror]');

  it('noms de PDV et de caisse : texte à l’écran, jamais du code', async () => {
    mockApi({
      ...base({ outlet: { ...outlet(), name: IMG }, register: register({ name: SCRIPT }) }),
    });
    renderApp('/pos');
    const link = await screen.findByRole('link', { name: /C1/ });
    expect(text(link)).toContain(SCRIPT);
    expect(text(document.body)).toContain(IMG);
    expect(injected()).toBeNull();
  });

  it('reçu imprimé : noms piégés imprimés comme du texte', async () => {
    let printed: { text: string; injected: Element | null } | null = null;
    const print = vi.spyOn(window, 'print').mockImplementation(() => {
      const root = document.querySelector('.pos-print-root');
      printed = { text: root?.textContent ?? '', injected: root?.querySelector('script, img[onerror], [onerror]') ?? null };
    });
    mockApi({
      ...base(),
      [`POST ${R}/customers/lookup`]: { status: 200, body: { data: { ...customer, display_name: SCRIPT } } },
      [`POST ${R}/deposits`]: { status: 201, body: { data: {
        ...receipt, outlet: { code: 'PDV-0001', name: IMG }, cashier: { name: SCRIPT }, customer: { ...receipt.customer, display_name: SCRIPT },
      } } },
    });
    renderApp(`${R}/deposit`);
    await keypad('Téléphone du client', '34123456');
    await userEvent.click(screen.getByRole('button', { name: 'Chercher le compte' }));
    // Fiche du client : le nom piégé est du texte.
    expect(text(await screen.findByText(SCRIPT, { exact: false }))).toContain(SCRIPT);
    expect(injected()).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Oui, c’est bien son compte' }));
    await keypad('Montant du dépôt', '1000');
    await userEvent.click(screen.getByRole('button', { name: 'Continuer' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Confirmer le dépôt' }));
    await screen.findByRole('region', { name: 'Reçu du dépôt' });
    expect(injected()).toBeNull();

    await userEvent.click(screen.getByRole('button', { name: 'Imprimer un reçu (si le client le demande)' }));
    await waitFor(() => expect(print).toHaveBeenCalledTimes(1));
    expect(printed!.text).toContain(SCRIPT);
    expect(printed!.text).toContain(IMG);
    expect(printed!.injected).toBeNull();
    print.mockRestore();
  });
});

describe('messages du guichet', () => {
  it('espèces insuffisantes (retraits et paiements, V2-H12 et suivantes)', () => {
    expect(posErrorMessage(new ApiError(409, { error: { code: 'insufficient_cash', message: 'x' } })).title).toBe('Espèces insuffisantes');
  });

  it('retraits suspendus (interrupteur des retraits, G3)', () => {
    expect(posErrorMessage(new ApiError(409, { error: { code: 'withdrawals_suspended', message: 'x' } })).title).toBe('Retraits suspendus');
  });

  it('un message propre à l’écran remplace le message commun', () => {
    const error = new ApiError(422, { error: { code: 'customer_unavailable', message: 'x' } });
    expect(posErrorMessage(error).title).toBe('Dépôt impossible sur ce compte');
    expect(posErrorMessage(error, { customer_unavailable: { title: 'Autre titre', text: 'Autre texte' } }).title).toBe('Autre titre');
  });

  it('un code inconnu garde le message du serveur', () => {
    expect(posErrorMessage(new ApiError(409, { error: { code: 'autre', message: 'Message du serveur.' } })).text).toBe('Message du serveur.');
  });

  it('le pavé accepte aussi le clavier physique', async () => {
    mockApi(base({ session: null }));
    renderApp(R);
    await screen.findByRole('group', { name: 'Fonds d’ouverture' });
    await userEvent.keyboard('75');
    await waitFor(() => expect(text(screen.getByLabelText('Fonds d’ouverture', { selector: 'output' }))).toContain('75,00'));
  });
});
