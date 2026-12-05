import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, player, renderApp } from '../../../test/renderApp';

afterEach(() => vi.unstubAllGlobals());

const admin = { ...player, id: '14', name: 'Paul Admin', mfa: { enabled: true, verified: true, required: true } };
const outlet = (extra: Record<string, unknown> = {}) => ({
  id: '1', code: 'PDV-0001', name: 'Delmas', address: null, status: 'active', currency: 'HTG', activated_at: null, role: 'pos_admin', ...extra,
});
const register = (extra: Record<string, unknown> = {}) => ({
  id: '10', code: 'C1', name: 'Guichet', status: 'active', print_profile: 'desktop_80', created_at: '2026-12-04T10:00:00+00:00',
  assignments: [{ user: { id: '15', name: 'Jean Caissier' }, operations: ['deposit', 'view'] }], ...extra,
});
const staff = [
  { id: '15', name: 'Jean Caissier', status: 'active', register_ids: ['10'] },
  { id: '17', name: 'Marie Caissière', status: 'active', register_ids: [] },
  { id: '18', name: 'Luc Désactivé', status: 'disabled', register_ids: [] },
];

const O = '/pos/outlets/1';
function base(over: { outlet?: unknown; registers?: unknown[]; blocks?: unknown[] } = {}) {
  return {
    'GET /me': { status: 200, body: { data: admin } },
    'GET /pos/outlets': { status: 200, body: { data: [over.outlet ?? outlet()] } },
    'GET /pos/outlets/1/my-registers': { status: 200, body: { data: [] } },
    [`GET ${O}/registers`]: { status: 200, body: { data: over.registers ?? [register()] } },
    [`GET ${O}/staff`]: { status: 200, body: { data: staff } },
    [`GET ${O}/blocks`]: { status: 200, body: { data: over.blocks ?? [] } },
  };
}

const calls = (fetchMock: ReturnType<typeof mockApi>, method: string, suffix: string) =>
  fetchMock.mock.calls.filter(([u, init]) => new URL(String(u)).pathname.endsWith(suffix) && init?.method === method);
const body = (call: unknown[]) => JSON.parse(String((call[1] as RequestInit).body));
const header = (call: unknown[], name: string) => new Headers((call[1] as RequestInit).headers).get(name);

const card = async (code = 'C1') => screen.findByRole('article', { name: `Caisse ${code}` }, { timeout: 8000 });

describe('accès à l’espace Admin PDV', { timeout: 15_000 }, () => {
  it('l’accueil propose « Gérer ce point de vente » à l’Admin du PDV seulement', async () => {
    mockApi({ ...base(), 'GET /pos/outlets': { status: 200, body: { data: [outlet(), outlet({ id: '2', code: 'PDV-0002', name: 'Pétion-Ville', role: 'cashier' })] } }, 'GET /pos/outlets/2/my-registers': { status: 200, body: { data: [] } } });
    renderApp('/pos');
    const link = await screen.findByRole('link', { name: 'Gérer ce point de vente' }, { timeout: 8000 });
    expect(link).toHaveAttribute('href', '/pos/outlets/1/manage');
    expect(screen.getAllByRole('link', { name: 'Gérer ce point de vente' })).toHaveLength(1);
  });

  it('un caissier du PDV n’a pas l’espace de gestion (l’API le refuse aussi)', async () => {
    const fetchMock = mockApi(base({ outlet: outlet({ role: 'cashier' }) }));
    renderApp('/pos/outlets/1/manage');
    expect(await screen.findByText('Accès réservé', {}, { timeout: 8000 })).toBeInTheDocument();
    expect(calls(fetchMock, 'GET', `${O}/registers`)).toHaveLength(0);
  });

  it('un PDV qui n’est pas le sien : accès réservé', async () => {
    mockApi(base());
    renderApp('/pos/outlets/99/manage');
    expect(await screen.findByText('Accès réservé', {}, { timeout: 8000 })).toBeInTheDocument();
  });
});

describe('caisses du PDV', { timeout: 15_000 }, () => {
  it('liste les caisses, leurs caissiers et opérations ; blocage du Super Admin sans motif', async () => {
    mockApi(base({
      registers: [register({ assignments: [{ user: { id: '15', name: 'Jean Caissier' }, operations: ['view', 'deposit'] }, { user: { id: '14', name: 'Paul Admin' }, operations: ['view'] }] })],
      blocks: [{ id: '3', register: { id: '10', code: 'C1' }, scope: 'operation', operation: 'deposit', blocked_at: '2026-12-05T09:00:00+00:00' }],
    }));
    renderApp('/pos/outlets/1/manage');
    const c1 = await card();
    expect(within(c1).getByText(/Dépôt, Consultation/)).toBeInTheDocument();
    expect(within(c1).getByText('« Dépôt » bloqué par le Super Admin')).toBeInTheDocument();
    expect(within(c1).getByText('Seul le Super Admin peut lever ce blocage.')).toBeInTheDocument();
    // Sa propre attribution (faite par le Super Admin) : lecture seule.
    expect(within(c1).getByText(/vous \(attribution faite par le Super Admin\)/)).toBeInTheDocument();
    expect(within(c1).getAllByRole('button', { name: 'Modifier les opérations' })).toHaveLength(1);
  });

  it('crée une caisse : nom, appareil, clé d’idempotence ; double clic = un seul envoi', async () => {
    let release!: () => void;
    const gate = new Promise<void>((r) => { release = r; });
    const fetchMock = mockApi({
      ...base(),
      [`POST ${O}/registers`]: () => ({ status: 201, body: { data: register({ id: '11', code: 'C2', name: 'Entrée', status: 'inactive', assignments: [] }) } }),
    });
    const original = fetchMock.getMockImplementation()!;
    fetchMock.mockImplementation(async (input, init) => {
      if (init?.method === 'POST' && String(input).endsWith('/registers')) await gate;
      return original(input, init);
    });

    renderApp('/pos/outlets/1/manage');
    const form = await screen.findByRole('region', { name: 'Nouvelle caisse' }, { timeout: 8000 });
    await userEvent.type(within(form).getByLabelText('Nom de la caisse'), 'Entrée');
    await userEvent.selectOptions(within(form).getByLabelText('Appareil d’impression'), 'h10_58');
    const submit = within(form).getByRole('button', { name: 'Créer la caisse' });
    await userEvent.click(submit);
    await userEvent.click(submit);
    release();

    expect(await screen.findByText(/Caisse C2 créée/)).toBeInTheDocument();
    const posts = calls(fetchMock, 'POST', `${O}/registers`);
    expect(posts).toHaveLength(1);
    expect(body(posts[0])).toEqual({ name: 'Entrée', print_profile: 'h10_58' });
    expect(header(posts[0], 'Idempotency-Key')).toBeTruthy();
  });

  it('modifie les opérations d’un caissier : avant/après confirmé, liste complète envoyée', async () => {
    const fetchMock = mockApi({ ...base(), [`PUT ${O}/registers/10/assignments/15`]: { status: 200, body: { data: register() } } });
    renderApp('/pos/outlets/1/manage');
    const c1 = await card();
    const jean = within(c1).getByText('Jean Caissier').closest('li')!;
    await userEvent.click(within(jean).getByRole('button', { name: 'Modifier les opérations' }));
    await userEvent.click(within(jean).getByLabelText('Retrait'));
    await userEvent.click(within(jean).getByRole('button', { name: 'Continuer' }));
    expect(within(jean).getByText('Avant : Dépôt, Consultation')).toBeInTheDocument();
    expect(within(jean).getByText('Dépôt, Retrait, Consultation')).toBeInTheDocument();
    expect(calls(fetchMock, 'PUT', '/assignments/15')).toHaveLength(0); // rien sans confirmation
    await userEvent.click(within(jean).getByRole('button', { name: 'Confirmer' }));

    await waitFor(() => expect(calls(fetchMock, 'PUT', '/assignments/15')).toHaveLength(1));
    expect(body(calls(fetchMock, 'PUT', '/assignments/15')[0])).toEqual({ operations: ['deposit', 'view', 'withdrawal'] });
  });

  it('retire un caissier : refus du serveur (session ouverte) affiché', async () => {
    const fetchMock = mockApi({
      ...base(),
      [`DELETE ${O}/registers/10/assignments/15`]: { status: 409, body: { error: { code: 'session_open', message: 'Ce caissier a une session ouverte sur cette caisse : fermez-la d\'abord.' } } },
    });
    renderApp('/pos/outlets/1/manage');
    const c1 = await card();
    await userEvent.click(within(c1).getByRole('button', { name: 'Retirer de la caisse' }));
    await userEvent.click(within(c1).getByRole('button', { name: 'Retirer' }));

    expect(await within(c1).findByText(/session ouverte sur cette caisse : fermez-la/)).toBeInTheDocument();
    expect(calls(fetchMock, 'DELETE', '/assignments/15')).toHaveLength(1);
  });

  it('attribue un caissier : seulement les caissiers actifs pas encore attribués, jamais l’Admin', async () => {
    const fetchMock = mockApi({
      ...base(),
      [`GET ${O}/staff`]: { status: 200, body: { data: [...staff, { id: '14', name: 'Paul Admin', status: 'active', register_ids: [] }] } },
      [`PUT ${O}/registers/10/assignments/17`]: { status: 200, body: { data: register() } },
    });
    renderApp('/pos/outlets/1/manage');
    const c1 = await card();
    await userEvent.click(within(c1).getByText('Attribuer un caissier'));
    const select = await within(c1).findByLabelText('Caissier');
    await waitFor(() => expect(within(select).getAllByRole('option').map((o) => o.textContent)).toEqual(['Choisir…', 'Marie Caissière']));

    await userEvent.selectOptions(select, '17');
    await userEvent.click(within(c1).getByLabelText('Dépôt'));
    await userEvent.click(within(c1).getByRole('button', { name: 'Continuer' }));
    await userEvent.click(within(c1).getByRole('button', { name: 'Confirmer' }));

    await waitFor(() => expect(calls(fetchMock, 'PUT', '/assignments/17')).toHaveLength(1));
    expect(body(calls(fetchMock, 'PUT', '/assignments/17')[0])).toEqual({ operations: ['view', 'deposit'] });
  });

  it('active une caisse après confirmation', async () => {
    const fetchMock = mockApi({ ...base({ registers: [register({ status: 'inactive' })] }), [`POST ${O}/registers/10/status`]: { status: 200, body: { data: register() } } });
    renderApp('/pos/outlets/1/manage');
    const c1 = await card();
    await userEvent.click(within(c1).getByRole('button', { name: 'Activer la caisse' }));
    expect(calls(fetchMock, 'POST', '/status')).toHaveLength(0);
    await userEvent.click(within(c1).getByRole('button', { name: 'Confirmer' }));

    await waitFor(() => expect(calls(fetchMock, 'POST', '/status')).toHaveLength(1));
    expect(body(calls(fetchMock, 'POST', '/status')[0])).toEqual({ status: 'active' });
  });

  it('renomme une caisse : seules les valeurs changées partent', async () => {
    const fetchMock = mockApi({ ...base(), [`PATCH ${O}/registers/10`]: { status: 200, body: { data: register({ name: 'Guichet 1' }) } } });
    renderApp('/pos/outlets/1/manage');
    const c1 = await card();
    await userEvent.click(within(c1).getByText('Nom et appareil d’impression'));
    const name = within(c1).getByLabelText('Nom de la caisse');
    await userEvent.clear(name);
    await userEvent.type(name, 'Guichet 1');
    await userEvent.click(within(c1).getByRole('button', { name: 'Enregistrer' }));

    await waitFor(() => expect(calls(fetchMock, 'PATCH', `${O}/registers/10`)).toHaveLength(1));
    expect(body(calls(fetchMock, 'PATCH', `${O}/registers/10`)[0])).toEqual({ name: 'Guichet 1' });
  });

  it('PDV fermé définitivement : plus aucune action proposée', async () => {
    mockApi(base({ outlet: outlet({ status: 'closed' }) }));
    renderApp('/pos/outlets/1/manage');
    const c1 = await card();
    expect(screen.getByText('Point de vente fermé définitivement')).toBeInTheDocument();
    expect(within(c1).queryAllByRole('button')).toHaveLength(0);
    expect(screen.queryByRole('button', { name: 'Créer la caisse' })).not.toBeInTheDocument();
  });
});

describe('caissiers du PDV', { timeout: 15_000 }, () => {
  it('liste les caissiers, leur statut et leurs caisses, sans création de compte', async () => {
    mockApi(base());
    renderApp('/pos/outlets/1/manage/staff');
    expect(await screen.findByText('Jean Caissier', {}, { timeout: 8000 })).toBeInTheDocument();
    expect(await screen.findByText('Caisses : C1')).toBeInTheDocument();
    expect(screen.getByText('Désactivé')).toBeInTheDocument();
    expect(screen.getAllByText('Aucune caisse attribuée')).toHaveLength(2);
    expect(screen.queryByRole('button', { name: /créer/i })).not.toBeInTheDocument();
  });
});
