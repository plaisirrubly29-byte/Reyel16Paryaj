import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, player, renderApp } from '../../test/renderApp';
import { visibleSections } from '../navigation';
import { parseGourdes } from './api';

afterEach(() => vi.unstubAllGlobals());

const NBSP = new RegExp(`[${String.fromCharCode(0xa0, 0x202f)}]`, 'g');
const text = (el: Element | null) => (el?.textContent ?? '').replace(NBSP, ' ');

const me = (permissions: string[]) => ({
  status: 200,
  body: {
    data: {
      ...player, id: '2', name: 'Super Admin', is_admin: true, roles: ['super_admin'],
      permissions: ['dashboard.view', ...permissions], mfa: { enabled: true, verified: true, required: true },
    },
  },
});
const VIEW = ['pos.view'];
const MANAGE = ['pos.view', 'pos.manage'];

const page = (data: unknown[]) => ({
  data,
  links: { first: null, last: null, prev: null, next: null },
  meta: { current_page: 1, per_page: 25, total: data.length, last_page: 1, from: data.length ? 1 : null, to: data.length },
});

const outlet = (extra: Record<string, unknown> = {}) => ({
  id: '1', code: 'PDV-0001', name: 'PDV Essai Delmas', address: 'Delmas 33', status: 'active', currency: 'HTG',
  admin: { id: '14', name: 'Admin PDV Essai' }, registers_count: 1, cashiers_count: 1,
  activated_at: '2026-12-05T02:39:10+00:00', created_at: '2026-12-05T02:39:10+00:00', ...extra,
});
const register = { id: '1', code: 'C1', name: 'Caisse 1', status: 'active', print_profile: 'desktop_80', assignments: [{ user: { id: '15', name: 'Caissier Essai' }, operations: ['deposit', 'view'] }], created_at: null };
const block = (extra: Record<string, unknown> = {}) => ({
  id: '5', register_id: '1', scope: 'operation', operation: 'deposit', status: 'active', reason: 'Contrôle de caisse en cours',
  blocked_by: { id: '2', name: 'Super Admin' }, blocked_at: '2026-12-05T04:00:00+00:00', lifted_by: null, lifted_at: null, lift_reason: null, ...extra,
});
const cashier = { id: '15', type: 'cashier', name: 'Caissier Essai', phone: '34•• ••02', email: 'c•••@example.com', status: 'active', mfa_enabled: true, outlet: { id: '1', code: 'PDV-0001', name: 'PDV Essai Delmas' }, staff_status: 'active', outlets: [], created_at: null };
const session = (extra: Record<string, unknown> = {}) => ({
  id: '1', outlet_id: '1', register: { id: '1', code: 'C1' }, cashier: { id: '15', name: 'Caissier Essai' }, status: 'closed', currency: 'HTG',
  opened_at: '2026-12-05T02:49:05+00:00', opening_float_minor: 2_000_000, previous_counted_minor: null, opening_difference_minor: null, opening_alert: false,
  closed_at: '2026-12-05T03:49:43+00:00', closed_by: { id: '15', name: 'Caissier Essai' }, counted_minor: 1_000_000, expected_minor: 3_000_000,
  difference_minor: -2_000_000, tolerance_minor: 0, close_alert: true, forced: false, close_reason: null, ...extra,
});

/** Fiche d'un PDV avec ses données ; `extra` remplace ou ajoute des réponses. */
function outletApi(permissions: string[], o = outlet(), extra: Record<string, Parameters<typeof mockApi>[0][string]> = {}) {
  return mockApi({
    'GET /me': me(permissions),
    'GET /admin/pos/outlets/1': { status: 200, body: { data: o } },
    'GET /admin/pos/outlets/1/registers': { status: 200, body: { data: [register] } },
    'GET /admin/pos/outlets/1/registers/1/blocks': { status: 200, body: { data: [] } },
    'GET /admin/pos/accounts': (_init, url) => ({ status: 200, body: page(url?.searchParams.get('type') === 'pos_admin' ? [{ ...cashier, id: '20', type: 'pos_admin', name: 'Autre Admin', outlet: null, staff_status: null }] : [cashier]) }),
    ...extra,
  });
}

const calls = (fetchMock: ReturnType<typeof mockApi>, method: string, suffix: string) =>
  fetchMock.mock.calls.filter(([u, init]) => new URL(String(u)).pathname.endsWith(suffix) && init?.method === method);
const body = (call: unknown[]) => JSON.parse(String((call[1] as RequestInit).body));
const header = (call: unknown[], name: string) => ((call[1] as RequestInit).headers as Record<string, string>)[name];

describe('section Points de vente du Super Admin (V2-H20)', { timeout: 15_000 }, () => {
  it('apparaît dans le menu avec pos.view seulement', () => {
    expect(visibleSections(['pos.view']).map((s) => s.label)).toContain('Points de vente');
    expect(visibleSections(['dashboard.view', 'users.view', 'ledger.view']).map((s) => s.label)).not.toContain('Points de vente');
  });

  it('convertit un montant en gourdes, zéro compris, et refuse le reste', () => {
    expect(parseGourdes('15000')).toBe(1_500_000);
    expect(parseGourdes('15000,5')).toBe(1_500_050);
    expect(parseGourdes('0')).toBe(0);
    expect(parseGourdes('')).toBeNull();
    expect(parseGourdes('-5')).toBeNull();
    expect(parseGourdes('12.345')).toBeNull();
  });

  it('liste les PDV en lecture seule avec pos.view : pas de création', async () => {
    mockApi({ 'GET /me': me(VIEW), 'GET /admin/pos/outlets': { status: 200, body: page([outlet()]) } });
    renderApp('/admin/pos');

    // Premier rendu du fichier : chargement à la demande des écrans admin, lent sous la charge de la suite complète.
    const table = await screen.findByRole('table', { name: 'Points de vente' }, { timeout: 8000 });
    expect(text(table)).toContain('PDV-0001');
    expect(text(table)).toContain('Admin PDV Essai');
    expect(text(table)).toContain('Ouvert');
    expect(screen.queryByRole('form', { name: 'Nouveau point de vente' })).toBeNull();
  });

  it('dit clairement que le module est éteint quand l’API répond 404', async () => {
    mockApi({ 'GET /me': me(MANAGE) });
    renderApp('/admin/pos');

    expect(await screen.findByText('Module Points de vente éteint')).toBeInTheDocument();
    expect(screen.queryByRole('form', { name: 'Nouveau point de vente' })).toBeNull();
  });

  it('crée un PDV une seule fois malgré un double clic, puis ouvre sa fiche', async () => {
    const fetchMock = outletApi(MANAGE, outlet({ status: 'inactive', admin: null, activated_at: null }), {
      'GET /admin/pos/outlets': { status: 200, body: page([]) },
      'POST /admin/pos/outlets': { status: 201, body: { data: outlet({ status: 'inactive', admin: null }) } },
    });
    const router = renderApp('/admin/pos');

    const form = await screen.findByRole('form', { name: 'Nouveau point de vente' });
    await userEvent.type(within(form).getByLabelText('Nom'), 'PDV Essai Delmas');
    const submit = within(form).getByRole('button', { name: 'Créer le point de vente' });
    await userEvent.dblClick(submit);

    await waitFor(() => expect(router.state.location.pathname).toBe('/admin/pos/outlets/1'));
    const posts = calls(fetchMock, 'POST', '/admin/pos/outlets');
    expect(posts).toHaveLength(1);
    expect(body(posts[0])).toEqual({ name: 'PDV Essai Delmas', address: null });
    expect(header(posts[0], 'Idempotency-Key')).toBeTruthy();
  });

  it('montre la fiche sans aucune action avec pos.view seulement', async () => {
    outletApi(VIEW);
    renderApp('/admin/pos/outlets/1');

    const caisse = await screen.findByRole('article', { name: 'Caisse C1' });
    expect(text(caisse)).toContain('Caissier Essai : Dépôt, Consultation');
    expect(await screen.findByText(/34•• ••02/)).toBeInTheDocument();
    expect(screen.queryByRole('form', { name: 'Statut du point de vente' })).toBeNull();
    expect(screen.queryByRole('form', { name: 'Bloquer' })).toBeNull();
    expect(screen.queryByRole('form', { name: /Admin PDV/ })).toBeNull();
  });

  it('un PDV fermé ne propose plus aucune action, même avec pos.manage', async () => {
    outletApi(MANAGE, outlet({ status: 'closed' }));
    renderApp('/admin/pos/outlets/1');

    expect(await screen.findByRole('article', { name: 'Caisse C1' })).toBeInTheDocument();
    expect(screen.getAllByText('Fermé définitivement').length).toBeGreaterThan(0);
    expect(screen.queryByRole('form', { name: 'Statut du point de vente' })).toBeNull();
    expect(screen.queryByRole('form', { name: 'Bloquer' })).toBeNull();
  });

  it('activation refusée : liste ce qui manque au PDV', async () => {
    const fetchMock = outletApi(MANAGE, outlet({ status: 'inactive', admin: null, activated_at: null }), {
      'POST /admin/pos/outlets/1/status': {
        status: 422,
        body: { error: { code: 'outlet_not_ready', message: 'Ce point de vente n\'est pas prêt.', details: { missing: ['admin', 'register'] } } },
      },
    });
    renderApp('/admin/pos/outlets/1');

    const form = await screen.findByRole('form', { name: 'Statut du point de vente' });
    await userEvent.selectOptions(within(form).getByLabelText('Nouveau statut'), 'active');
    await userEvent.type(within(form).getByLabelText('Motif (obligatoire)'), 'Ouverture du PDV');
    await userEvent.click(within(form).getByRole('button', { name: 'Passer à « Ouvert »' }));

    const missing = await within(form).findByText('Il manque encore');
    expect(text(missing.closest('[role="alert"]') ?? missing.parentElement)).toContain('un Admin PDV');
    expect(text(form)).toContain('une caisse active attribuée à un caissier');
    expect(text(form)).not.toContain('au moins un caissier actif');
    expect(body(calls(fetchMock, 'POST', '/admin/pos/outlets/1/status')[0])).toEqual({ status: 'active', reason: 'Ouverture du PDV' });
  });

  it('le motif est obligatoire avant de bloquer, puis le blocage part avec l’opération choisie', async () => {
    const fetchMock = outletApi(MANAGE, outlet(), {
      'POST /admin/pos/outlets/1/registers/1/blocks': { status: 201, body: { data: block() } },
    });
    renderApp('/admin/pos/outlets/1');

    const caisse = await screen.findByRole('article', { name: 'Caisse C1' });
    const form = await within(caisse).findByRole('form', { name: 'Bloquer' });
    await userEvent.selectOptions(within(form).getByLabelText('Que bloquer ?'), 'deposit');
    const submit = within(form).getByRole('button', { name: 'Bloquer' });
    expect(submit).toBeDisabled();
    await userEvent.type(within(form).getByLabelText('Motif (obligatoire)'), 'abc');
    expect(submit).toBeDisabled();
    await userEvent.type(within(form).getByLabelText('Motif (obligatoire)'), 'de vérification');
    await userEvent.dblClick(submit);

    await within(form).findByText('Blocage en place.');
    const posts = calls(fetchMock, 'POST', '/registers/1/blocks');
    expect(posts).toHaveLength(1);
    expect(body(posts[0])).toEqual({ operation: 'deposit', reason: 'abcde vérification' });
  });

  it('montre un blocage en cours et le lève avec un motif', async () => {
    const fetchMock = outletApi(MANAGE, outlet(), {
      'GET /admin/pos/outlets/1/registers/1/blocks': { status: 200, body: { data: [block()] } },
      'POST /admin/pos/outlets/1/registers/1/blocks/5/lift': { status: 200, body: { data: block({ status: 'lifted' }) } },
    });
    renderApp('/admin/pos/outlets/1');

    expect(await screen.findByText('« Dépôt » bloqué')).toBeInTheDocument();
    const form = screen.getByRole('form', { name: 'Lever ce blocage' });
    await userEvent.type(within(form).getByLabelText('Motif (obligatoire)'), 'Contrôle terminé');
    await userEvent.click(within(form).getByRole('button', { name: 'Lever le blocage' }));

    await waitFor(() => expect(calls(fetchMock, 'POST', '/blocks/5/lift')).toHaveLength(1));
    expect(body(calls(fetchMock, 'POST', '/blocks/5/lift')[0])).toEqual({ reason: 'Contrôle terminé' });
  });

  it('attribue une caisse à l’Admin PDV avec les opérations cochées', async () => {
    const fetchMock = outletApi(MANAGE, outlet(), {
      'PUT /admin/pos/outlets/1/registers/1/assignments/14': { status: 200, body: { data: register } },
    });
    renderApp('/admin/pos/outlets/1');

    const form = await screen.findByRole('form', { name: 'Attribuer cette caisse à l’Admin PDV (Admin PDV Essai)' });
    await userEvent.click(within(form).getByLabelText('Dépôt'));
    await userEvent.type(within(form).getByLabelText('Motif (obligatoire)'), 'Remplacement du caissier');
    await userEvent.click(within(form).getByRole('button', { name: 'Attribuer la caisse' }));

    await waitFor(() => expect(calls(fetchMock, 'PUT', '/assignments/14')).toHaveLength(1));
    expect(body(calls(fetchMock, 'PUT', '/assignments/14')[0])).toEqual({ operations: ['view', 'deposit'], reason: 'Remplacement du caissier' });
  });
});

describe('sessions de caisse du Super Admin (V2-H20)', { timeout: 15_000 }, () => {
  it('liste les sessions avec l’écart signalé et filtre sur les écarts', async () => {
    const fetchMock = mockApi({
      'GET /me': me(VIEW),
      'GET /admin/pos/sessions': { status: 200, body: page([session()]) },
      'GET /admin/pos/outlets': { status: 200, body: page([outlet()]) },
    });
    renderApp('/admin/pos/sessions');

    const table = await screen.findByRole('table', { name: 'Sessions de caisse' });
    await waitFor(() => expect(text(table)).toContain('PDV-0001'));
    expect(text(table)).toContain('-20 000,00');
    expect(text(table)).toContain('Au-delà de la tolérance');

    await userEvent.click(screen.getByLabelText('Seulement les écarts signalés'));
    await waitFor(() => expect(fetchMock.mock.calls.some(([u]) => String(u).includes('/admin/pos/sessions') && new URL(String(u)).searchParams.get('alert') === '1')).toBe(true));
  });

  it('montre le détail d’une session fermée et son registre, sans fermeture forcée', async () => {
    mockApi({
      'GET /me': me(MANAGE),
      'GET /admin/pos/sessions/1': { status: 200, body: { data: session({ movements: [
        { id: '1', type: 'opening_float', amount_minor: 2_000_000, currency: 'HTG', reference: null, created_by: '15', created_at: '2026-12-05T02:49:05+00:00' },
        { id: '2', type: 'deposit', amount_minor: 1_000_000, currency: 'HTG', reference: 'POS-20261204-RQWQ55D37F', created_by: '15', created_at: '2026-12-05T03:48:46+00:00' },
      ] }) } },
      'GET /admin/pos/outlets': { status: 200, body: page([outlet()]) },
    });
    renderApp('/admin/pos/sessions/1');

    const movements = await screen.findByRole('table', { name: 'Mouvements d’espèces' });
    expect(text(movements)).toContain('POS-20261204-RQWQ55D37F');
    expect(text(movements)).toContain('Fonds d’ouverture');
    expect(text(document.body)).toContain('30 000,00');
    expect(screen.queryByRole('form', { name: 'Forcer la fermeture' })).toBeNull();
  });

  it('force la fermeture d’une session ouverte : montant valide et motif obligatoires', async () => {
    const fetchMock = mockApi({
      'GET /me': me(MANAGE),
      'GET /admin/pos/sessions/3': { status: 200, body: { data: session({ id: '3', status: 'open', closed_at: null, closed_by: null, counted_minor: null, expected_minor: null, difference_minor: null, tolerance_minor: null, close_alert: false, balance_minor: 2_000_000, movements: [] }) } },
      'GET /admin/pos/outlets': { status: 200, body: page([outlet()]) },
      'POST /admin/pos/sessions/3/force-close': { status: 200, body: { data: session({ id: '3' }) } },
    });
    renderApp('/admin/pos/sessions/3');

    const form = await screen.findByRole('form', { name: 'Forcer la fermeture' });
    const submit = within(form).getByRole('button', { name: 'Fermer la session' });
    await userEvent.type(within(form).getByLabelText('Motif (obligatoire)'), 'Caissier absent ce soir');
    await userEvent.type(within(form).getByLabelText('Espèces comptées (HTG)'), '15000,5x');
    expect(within(form).getByText(/Montant invalide/)).toBeInTheDocument();
    expect(submit).toBeDisabled();
    await userEvent.clear(within(form).getByLabelText('Espèces comptées (HTG)'));
    await userEvent.type(within(form).getByLabelText('Espèces comptées (HTG)'), '15000.50');
    await userEvent.click(submit);

    await waitFor(() => expect(calls(fetchMock, 'POST', '/sessions/3/force-close')).toHaveLength(1));
    expect(body(calls(fetchMock, 'POST', '/sessions/3/force-close')[0])).toEqual({ counted_minor: 1_500_050, reason: 'Caissier absent ce soir' });
  });
});

const operation = (extra: Record<string, unknown> = {}) => ({
  id: '1', reference: 'POS-20261204-RQWQ55D37F', type: 'deposit', amount_minor: 1_000_000, currency: 'HTG',
  outlet: { id: '1', code: 'PDV-0001', name: 'PDV Essai Delmas' }, register: { id: '1', code: 'C1' }, session_id: '1',
  cashier: { id: '15', name: 'Caissier Essai' }, acting_as: 'cashier', created_at: '2026-12-05T03:48:46+00:00', ...extra,
});

const query = (fetchMock: ReturnType<typeof mockApi>, path: string) =>
  fetchMock.mock.calls.map(([u]) => new URL(String(u))).filter((u) => u.pathname.endsWith(path)).map((u) => u.searchParams);

describe('journal des opérations au guichet (V2-H20-1b)', { timeout: 15_000 }, () => {
  it('montre le dépôt de l’essai et filtre par type et par référence', async () => {
    const fetchMock = mockApi({
      'GET /me': me(VIEW),
      'GET /admin/pos/operations': { status: 200, body: page([operation()]) },
      'GET /admin/pos/outlets': { status: 200, body: page([outlet()]) },
    });
    renderApp('/admin/pos/operations');

    const table = await screen.findByRole('table', { name: 'Opérations au guichet' });
    expect(text(table)).toContain('POS-20261204-RQWQ55D37F');
    expect(text(table)).toContain('Dépôt');
    expect(text(table)).toContain('PDV-0001');
    expect(text(table)).toContain('Caissier Essai');
    expect(text(table)).toContain('10 000,00');

    await userEvent.selectOptions(screen.getByLabelText('Opération'), 'deposit');
    await waitFor(() => expect(query(fetchMock, '/admin/pos/operations').some((q) => q.get('type') === 'deposit')).toBe(true));
    await userEvent.type(screen.getByLabelText('Référence du reçu'), 'POS-20261204-RQWQ55D37F{Enter}');
    await waitFor(() => expect(query(fetchMock, '/admin/pos/operations').some((q) => q.get('reference') === 'POS-20261204-RQWQ55D37F')).toBe(true));
  });
});

describe('comptes PDV (V2-H20-1b)', { timeout: 15_000 }, () => {
  const accountsApi = (permissions: string[], extra: Parameters<typeof mockApi>[0] = {}) => mockApi({
    'GET /me': me(permissions),
    'GET /admin/pos/accounts': { status: 200, body: page([cashier]) },
    'GET /admin/pos/outlets': { status: 200, body: page([outlet(), outlet({ id: '2', code: 'PDV-0002', name: 'Pétion-Ville' }), outlet({ id: '3', code: 'PDV-0003', name: 'Fermé', status: 'closed' })]) },
    ...extra,
  });

  it('liste les comptes en lecture seule avec pos.view', async () => {
    accountsApi(VIEW);
    renderApp('/admin/pos/accounts');

    const table = await screen.findByRole('table', { name: 'Comptes PDV' });
    expect(text(table)).toContain('Caissier Essai');
    expect(text(table)).toContain('PDV-0001 · PDV Essai Delmas');
    expect(screen.queryByRole('form', { name: 'Nouveau compte PDV' })).toBeNull();
  });

  it('crée un caissier une seule fois malgré un double clic, puis annonce le lien envoyé', async () => {
    const fetchMock = accountsApi(MANAGE, {
      'POST /admin/pos/accounts': { status: 201, body: { data: { ...cashier, id: '30' }, meta: { setup_link_sent: true } } },
      'GET /admin/pos/accounts/30': { status: 200, body: { data: { ...cashier, id: '30' } } },
    });
    const router = renderApp('/admin/pos/accounts');

    const form = await screen.findByRole('form', { name: 'Nouveau compte PDV' });
    await userEvent.type(within(form).getByLabelText('Nom complet'), 'Marc Caissier');
    await userEvent.type(within(form).getByLabelText('Téléphone (8 chiffres)'), '34009010');
    await userEvent.type(within(form).getByLabelText('Email'), 'marc@example.com');
    const submit = within(form).getByRole('button', { name: 'Créer le compte' });
    expect(submit).toBeDisabled(); // PDV pas encore choisi
    const select = within(form).getByLabelText('Point de vente du caissier');
    await waitFor(() => expect(within(select).getByText('PDV-0002 · Pétion-Ville')).toBeInTheDocument());
    expect(within(select).queryByText('PDV-0003 · Fermé')).toBeNull();
    await userEvent.selectOptions(select, '2');
    await userEvent.dblClick(submit);

    await waitFor(() => expect(router.state.location.pathname).toBe('/admin/pos/accounts/30'));
    expect(await screen.findByText('Compte créé')).toBeInTheDocument();
    const posts = calls(fetchMock, 'POST', '/admin/pos/accounts');
    expect(posts).toHaveLength(1);
    expect(body(posts[0])).toEqual({ type: 'cashier', name: 'Marc Caissier', phone: '34009010', email: 'marc@example.com', outlet_id: 2 });
  });

  it('un Admin PDV se crée sans PDV, et l’erreur du serveur s’affiche sous le champ', async () => {
    const fetchMock = accountsApi(MANAGE, {
      'POST /admin/pos/accounts': { status: 422, body: { error: { code: 'validation_failed', message: 'Données invalides.', details: { phone: ['Ce numéro est déjà utilisé.'] } } } },
    });
    renderApp('/admin/pos/accounts');

    const form = await screen.findByRole('form', { name: 'Nouveau compte PDV' });
    await userEvent.selectOptions(within(form).getByLabelText('Type de compte'), 'pos_admin');
    expect(within(form).queryByLabelText('Point de vente du caissier')).toBeNull();
    await userEvent.type(within(form).getByLabelText('Nom complet'), 'Anne Admin');
    await userEvent.type(within(form).getByLabelText('Téléphone (8 chiffres)'), '34009001');
    await userEvent.type(within(form).getByLabelText('Email'), 'anne@example.com');
    await userEvent.click(within(form).getByRole('button', { name: 'Créer le compte' }));

    expect(await within(form).findByText('Ce numéro est déjà utilisé.')).toBeInTheDocument();
    expect(body(calls(fetchMock, 'POST', '/admin/pos/accounts')[0])).toEqual({ type: 'pos_admin', name: 'Anne Admin', phone: '34009001', email: 'anne@example.com' });
  });

  it('désactive et transfère un caissier, avec motif', async () => {
    const fetchMock = accountsApi(MANAGE, {
      'GET /admin/pos/accounts/15': { status: 200, body: { data: cashier } },
      'POST /admin/pos/accounts/15/status': { status: 200, body: { data: { ...cashier, staff_status: 'disabled' } } },
      'POST /admin/pos/accounts/15/transfer': { status: 200, body: { data: cashier } },
    });
    renderApp('/admin/pos/accounts/15');

    const status = await screen.findByRole('form', { name: 'Désactiver le caissier' });
    await userEvent.type(within(status).getByLabelText('Motif (obligatoire)'), 'Absences répétées');
    await userEvent.click(within(status).getByRole('button', { name: 'Désactiver' }));
    await waitFor(() => expect(calls(fetchMock, 'POST', '/accounts/15/status')).toHaveLength(1));
    expect(body(calls(fetchMock, 'POST', '/accounts/15/status')[0])).toEqual({ status: 'disabled', reason: 'Absences répétées' });

    const transfer = screen.getByRole('form', { name: 'Transférer dans un autre PDV' });
    const select = within(transfer).getByLabelText('Nouveau point de vente');
    await waitFor(() => expect(within(select).getByText('PDV-0002 · Pétion-Ville')).toBeInTheDocument());
    expect(within(select).queryByText('PDV-0001 · PDV Essai Delmas')).toBeNull(); // son PDV actuel
    await userEvent.selectOptions(select, '2');
    await userEvent.type(within(transfer).getByLabelText('Motif (obligatoire)'), 'Renfort à Pétion-Ville');
    await userEvent.click(within(transfer).getByRole('button', { name: 'Transférer' }));
    await waitFor(() => expect(calls(fetchMock, 'POST', '/accounts/15/transfer')).toHaveLength(1));
    expect(body(calls(fetchMock, 'POST', '/accounts/15/transfer')[0])).toEqual({ outlet_id: 2, reason: 'Renfort à Pétion-Ville' });
  });

  it('un Admin PDV n’a ni transfert ni statut de caissier', async () => {
    accountsApi(MANAGE, { 'GET /admin/pos/accounts/14': { status: 200, body: { data: { ...cashier, id: '14', type: 'pos_admin', name: 'Admin PDV Essai', outlet: null, staff_status: null, outlets: [{ id: '1', code: 'PDV-0001', name: 'PDV Essai Delmas' }] } } } });
    renderApp('/admin/pos/accounts/14');

    expect(await screen.findByText('PDV-0001 · PDV Essai Delmas')).toBeInTheDocument();
    expect(screen.queryByRole('form', { name: 'Transférer dans un autre PDV' })).toBeNull();
    expect(screen.queryByRole('form', { name: /le caissier/ })).toBeNull();
  });
});

describe('paramètres des points de vente (V2-H20-1b)', { timeout: 15_000 }, () => {
  const item = (key: string, extra: Record<string, unknown>) => ({ key, label: key, type: 'money', nullable: false, unset_behaviour: null, currency: 'HTG', min: 0, max: 10_000_000_000, value: 0, default: 0, ...extra });
  const settings = {
    version: 3, updated_at: '2026-12-04T12:00:00+00:00', updated_by: { id: '2', name: 'Super Admin' },
    items: [
      item('close_tolerance_minor', { label: 'Tolérance d’écart à la fermeture de session', value: 0 }),
      item('bearer_max_stake_minor', { label: 'Mise maximale d’un ticket sans compte', nullable: true, value: null, default: null, unset_behaviour: 'Aucun ticket sans compte ne peut être vendu.' }),
      item('cancel_level1_minutes', { label: 'Délai d’annulation par le caissier (minutes)', type: 'integer', currency: null, min: 1, max: 60, value: 10, default: 10 }),
    ],
  };
  const settingsApi = (permissions: string[], extra: Parameters<typeof mockApi>[0] = {}) => mockApi({
    'GET /me': me(permissions),
    'GET /admin/pos/settings': { status: 200, body: { data: settings } },
    'GET /admin/pos/settings/versions': { status: 200, body: page([{ id: '3', version: 3, changes: [{ key: 'close_tolerance_minor', label: 'Tolérance d’écart à la fermeture de session', type: 'money', from: 10_000, to: 0 }], reason: 'Tolérance zéro au lancement', created_by: { id: '2', name: 'Super Admin' }, created_at: '2026-12-04T12:00:00+00:00' }]) },
    ...extra,
  });

  it('montre les valeurs en vigueur et l’historique, sans formulaire avec pos.view', async () => {
    settingsApi(VIEW);
    renderApp('/admin/pos/settings');

    expect(await screen.findByText('Aucun ticket sans compte ne peut être vendu.')).toBeInTheDocument();
    const history = await screen.findByRole('table', { name: 'Versions des paramètres' });
    expect(text(history)).toContain('Tolérance zéro au lancement');
    expect(text(history)).toContain('100,00');
    expect(screen.queryByRole('form', { name: 'Modifier' })).toBeNull();
  });

  it('n’envoie que les valeurs changées, sur la version lue, avec un motif', async () => {
    const fetchMock = settingsApi(MANAGE, { 'PUT /admin/pos/settings': { status: 200, body: { data: { ...settings, version: 4 } } } });
    renderApp('/admin/pos/settings');

    const form = await screen.findByRole('form', { name: 'Modifier' });
    const tolerance = within(form).getByLabelText('Tolérance d’écart à la fermeture de session (HTG)');
    await userEvent.clear(tolerance);
    await userEvent.type(tolerance, '500');
    await userEvent.click(within(form).getByLabelText(/^Non fixé/));
    await userEvent.type(within(form).getByLabelText('Mise maximale d’un ticket sans compte (HTG)'), '2500');
    const minutes = within(form).getByLabelText('Délai d’annulation par le caissier (minutes)');
    await userEvent.clear(minutes);
    await userEvent.type(minutes, '90');
    expect(within(form).getByText(/Valeur entre 1 et 60/)).toBeInTheDocument();
    await userEvent.type(within(form).getByLabelText('Motif (obligatoire)'), 'Seuils fixés selon l’avis juridique');
    expect(within(form).getByRole('button', { name: /Enregistrer/ })).toBeDisabled();
    await userEvent.clear(minutes);
    await userEvent.type(minutes, '10');
    await userEvent.click(within(form).getByRole('button', { name: 'Enregistrer 2 changements' }));

    await waitFor(() => expect(calls(fetchMock, 'PUT', '/admin/pos/settings')).toHaveLength(1));
    expect(body(calls(fetchMock, 'PUT', '/admin/pos/settings')[0])).toEqual({
      values: { close_tolerance_minor: 50_000, bearer_max_stake_minor: 250_000 }, base_version: 3, reason: 'Seuils fixés selon l’avis juridique',
    });
  });

  it('prévient quand les paramètres ont changé entre-temps', async () => {
    settingsApi(MANAGE, { 'PUT /admin/pos/settings': { status: 409, body: { error: { code: 'settings_changed', message: 'Les paramètres ont été modifiés entre-temps : rechargez la page.' } } } });
    renderApp('/admin/pos/settings');

    const form = await screen.findByRole('form', { name: 'Modifier' });
    const tolerance = within(form).getByLabelText('Tolérance d’écart à la fermeture de session (HTG)');
    await userEvent.clear(tolerance);
    await userEvent.type(tolerance, '100');
    await userEvent.type(within(form).getByLabelText('Motif (obligatoire)'), 'Ajustement de la tolérance');
    await userEvent.click(within(form).getByRole('button', { name: 'Enregistrer' }));

    expect(await within(form).findByText(/modifiés entre-temps/)).toBeInTheDocument();
  });
});

describe('statistiques de tous les PDV (V2-H19, 1re partie b)', () => {
  const empty = { deposit: [], withdrawal: [], bet: [], payout: [], cancel: [] };
  const stats = {
    status: 200,
    body: { data: {
      period: { preset: 'today', from: '2026-12-10', to: '2026-12-10', days: 1, timezone: 'America/Port-au-Prince' },
      park: {
        outlets: { inactive: 1, active: 2, suspended: 1, closed: 0 },
        registers: { active: 5, inactive: 1, blocked: 1 },
        cashiers: { active: 6, total: 7 },
      },
      totals: { ...empty, deposit: [{ currency: 'HTG', count: 4, amount_minor: 1_250_000 }] },
      refused: 3,
      discrepancies: 1,
      rows: [
        { outlet: { id: '1', code: 'PDV-0001', name: 'PDV Essai Delmas', status: 'active' }, totals: { ...empty, deposit: [{ currency: 'HTG', count: 4, amount_minor: 1_250_000 }] }, refused: 3, discrepancies: 1 },
        { outlet: { id: '2', code: 'PDV-0002', name: 'Pétion-Ville', status: 'suspended' }, totals: empty, refused: 0, discrepancies: 0 },
      ],
    } },
  };
  const cells = (row: Element) => Array.from(row.querySelectorAll('th, td')).map((c) => text(c).replace(/\s+/g, ' ').trim());
  const statUrls = (fetchMock: ReturnType<typeof mockApi>) =>
    fetchMock.mock.calls.map(([u]) => new URL(String(u))).filter((u) => u.pathname.endsWith('/admin/pos/statistics'));

  it('aujourd’hui par défaut : parc, catégories, une ligne par PDV avec un lien vers sa fiche', async () => {
    const fetchMock = mockApi({ 'GET /me': me(VIEW), 'GET /admin/pos/statistics': stats });
    renderApp('/admin/pos/statistics');

    const totals = await screen.findByRole('table', { name: 'Opérations réussies au guichet, tous les PDV' });
    expect(statUrls(fetchMock)[0].searchParams.get('period')).toBe('today');
    expect(screen.getByRole('link', { name: 'Statistiques' })).toHaveAttribute('aria-current', 'page');

    expect(cells(within(totals).getByRole('row', { name: /Dépôts/ }))).toEqual(['Dépôts', '4', '12 500,00 HTG']);
    expect(cells(within(totals).getByRole('row', { name: /Mises/ }))).toEqual(['Mises', '0', '0,00 HTG']);
    expect(text(screen.getByText('PDV suspendus').parentElement)).toContain('1');
    expect(text(screen.getByText('Caisses bloquées').parentElement)).toContain('1');
    expect(text(screen.getByText('Opérations refusées').parentElement)).toContain('3');

    const byOutlet = screen.getByRole('table', { name: 'Par point de vente' });
    expect(cells(within(byOutlet).getByRole('row', { name: /PDV-0002/ }))).toEqual(['PDV-0002 Pétion-Ville', 'Suspendu', '0', '0,00 HTG', '0', '0']);
    expect(within(byOutlet).getByRole('link', { name: 'PDV-0001' })).toHaveAttribute('href', '/admin/pos/outlets/1');
  });

  it('change de période', async () => {
    const fetchMock = mockApi({ 'GET /me': me(VIEW), 'GET /admin/pos/statistics': stats });
    renderApp('/admin/pos/statistics');
    await screen.findByRole('table', { name: 'Par point de vente' });

    await userEvent.click(screen.getByRole('radio', { name: 'Ce mois' }));
    await waitFor(() => {
      const urls = statUrls(fetchMock);
      expect(urls[urls.length - 1].searchParams.get('period')).toBe('month');
    });
  });

  it('exporte en Excel avec la période affichée, et montre un refus du serveur', async () => {
    const createObjectURL = vi.fn(() => 'blob:export');
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL, revokeObjectURL: vi.fn() }));
    let refuse = false;
    const fetchMock = mockApi({
      'GET /me': me(VIEW), 'GET /admin/pos/statistics': stats,
      'POST /admin/pos/statistics/export': () => (refuse ? { status: 403, body: { error: { code: 'forbidden', message: 'Accès refusé.' } } } : { status: 200 }),
    });
    renderApp('/admin/pos/statistics?period=month');
    await screen.findByRole('table', { name: 'Par point de vente' });

    await userEvent.click(screen.getByRole('button', { name: 'Exporter (Excel)' }));
    await waitFor(() => expect(createObjectURL).toHaveBeenCalledTimes(1));
    const post = fetchMock.mock.calls.find(([u, init]) => String(u).endsWith('/admin/pos/statistics/export') && init?.method === 'POST');
    expect(JSON.parse(String(post![1]!.body))).toEqual({ period: 'month' });

    refuse = true;
    await userEvent.click(screen.getByRole('button', { name: 'Exporter (Excel)' }));
    expect(await screen.findByText('Accès refusé.')).toBeInTheDocument();
  });

  it('module éteint : message clair', async () => {
    mockApi({ 'GET /me': me(VIEW) });
    renderApp('/admin/pos/statistics');
    expect(await screen.findByText('Module Points de vente éteint')).toBeInTheDocument();
  });
});

describe('alertes de tous les PDV (lecture seule)', () => {
  const empty = { code_locks: [], discrepancies: [], stale_sessions: [], withdrawal_approvals: [] };
  const global = (data: unknown[], count: number) => ({
    status: 200, body: { data, meta: { count, outlets: data.length, days: 7, stale_session_hours: 12 } },
  });
  const row = {
    outlet: { id: '1', code: 'PDV-0001', name: 'PDV Essai Delmas', status: 'active' },
    count: 3,
    alerts: {
      ...empty,
      withdrawal_approvals: [{ id: '21', register: { id: '10', code: 'C1' }, requested_by: { id: '15', name: 'Caissier Essai' }, requested_at: '2026-12-10T13:00:00+00:00', amount_minor: 150_000, currency: 'HTG', expires_at: null, can_decide: false }],
      code_locks: [{ id: '8', register: { id: '10', code: 'C1' }, locked_by: { id: '15', name: 'Caissier Essai' }, locked_at: '2026-12-10T12:00:00+00:00', until: '2026-12-10T12:15:00+00:00', active: true, unlocked: null, can_unlock: false }],
      stale_sessions: [{ session_id: '5', register: { id: '10', code: 'C1' }, cashier: { id: '15', name: 'Caissier Essai' }, opened_at: '2026-12-09T20:00:00+00:00', hours_open: 17 }],
    },
  };

  it('les PDV avec alertes, le compteur du menu, aucune action proposée', async () => {
    const fetchMock = mockApi({ 'GET /me': me(VIEW), 'GET /admin/pos/alerts': global([row], 3) });
    renderApp('/admin/pos/alerts');

    const outlet = await screen.findByRole('region', { name: 'Alertes de PDV-0001' });
    expect(text(outlet)).toContain('Retrait à valider');
    expect(text(outlet)).toContain('1 500,00 HTG');
    expect(text(outlet)).toContain('Codes de retrait bloqués');
    expect(text(outlet)).toContain('depuis 17 h');
    expect(within(outlet).getByRole('link', { name: 'PDV-0001' })).toHaveAttribute('href', '/admin/pos/outlets/1');
    expect(within(outlet).getByRole('link', { name: 'Voir la session' })).toHaveAttribute('href', '/admin/pos/sessions/5');
    expect(within(outlet).queryByRole('button')).toBeNull();
    // Jamais l'identité du client dans cette vue.
    expect(text(outlet)).not.toContain('Marie');

    const nav = screen.getByRole('navigation', { name: 'Points de vente' });
    expect(within(nav).getByLabelText('3 à surveiller')).toHaveTextContent('3');
    const call = fetchMock.mock.calls.find(([u]) => new URL(String(u)).pathname.endsWith('/admin/pos/alerts'));
    expect(new URL(String(call?.[0])).searchParams.get('poll')).toBe('1');
  });

  it('rien à signaler', async () => {
    mockApi({ 'GET /me': me(VIEW), 'GET /admin/pos/alerts': global([], 0) });
    renderApp('/admin/pos/alerts');
    expect(await screen.findByText('Rien à signaler')).toBeInTheDocument();
    expect(screen.queryByLabelText(/à surveiller/)).toBeNull();
  });

  it('module éteint : message clair', async () => {
    mockApi({ 'GET /me': me(VIEW) });
    renderApp('/admin/pos/alerts');
    expect(await screen.findByText('Module Points de vente éteint')).toBeInTheDocument();
  });
});
