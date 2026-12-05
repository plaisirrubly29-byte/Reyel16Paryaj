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

describe('section Points de vente du Super Admin (V2-H20)', () => {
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

    const table = await screen.findByRole('table', { name: 'Points de vente' });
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

describe('sessions de caisse du Super Admin (V2-H20)', () => {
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
