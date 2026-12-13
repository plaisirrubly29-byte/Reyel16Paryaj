import { afterEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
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

  // V2-H16 : ticket de test au format de la caisse (spec § 5.3), rien n'est envoyé au serveur.
  it.each([
    ['h10_58', 'pr-58mm', 32],
    ['desktop_80', 'pr-80mm', 48],
    ['a4', 'pr-a4', 64],
  ])('ticket de test : profil %s → feuille %s, règle de %i caractères', async (profile, paperClass, width) => {
    let printed: { text: string; classes: string; ruler: string } | null = null;
    const print = vi.spyOn(window, 'print').mockImplementation(() => {
      const root = document.querySelector('.pos-print-root');
      printed = {
        text: root?.textContent ?? '',
        classes: root?.querySelector('.pr-doc')?.className ?? '',
        ruler: root?.querySelector('.pr-ruler')?.textContent ?? '',
      };
    });
    const fetchMock = mockApi(base({ registers: [register({ print_profile: profile })] }));
    renderApp('/pos/outlets/1/manage');
    const c1 = await card();
    const before = fetchMock.mock.calls.length;

    await userEvent.click(within(c1).getByRole('button', { name: 'Imprimer un ticket de test' }));
    await waitFor(() => expect(print).toHaveBeenCalledTimes(1));

    expect(printed!.classes).toContain(paperClass);
    expect(printed!.text).toContain('TICKET DE TEST — SANS VALEUR');
    expect(printed!.text).toContain('Delmas (PDV-0001)');
    expect(printed!.text).toContain('C1 · Guichet');
    expect(printed!.ruler).toHaveLength(width);
    expect(fetchMock.mock.calls.slice(before).filter(([, init]) => init?.method && init.method !== 'GET')).toHaveLength(0);
    print.mockRestore();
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

// ---------------------------------------------------------------- 1re partie b : sessions, opérations, audit

const page = (data: unknown[]) => ({
  data, links: { first: null, last: null, prev: null, next: null },
  meta: { current_page: 1, per_page: 25, total: data.length, last_page: 1, from: data.length ? 1 : null, to: data.length },
});
const session = (extra: Record<string, unknown> = {}) => ({
  id: '5', outlet_id: '1', register: { id: '10', code: 'C1' }, cashier: { id: '15', name: 'Jean Caissier' }, status: 'closed', currency: 'HTG',
  opened_at: '2026-12-05T02:40:00+00:00', opening_float_minor: 1_000_000, previous_counted_minor: null, opening_difference_minor: null,
  opening_alert: false, closed_at: '2026-12-05T03:10:00+00:00', closed_by: { id: '15', name: 'Jean Caissier' }, counted_minor: 1_000_000,
  expected_minor: 3_000_000, difference_minor: -2_000_000, tolerance_minor: null, close_alert: true, forced: false, close_reason: null,
  movements: [{ id: '1', type: 'opening_float', amount_minor: 1_000_000, currency: 'HTG', reference: null, created_by: '15', created_at: '2026-12-05T02:40:00+00:00' }],
  ...extra,
});
const operation = { id: '1', reference: 'POS-20261204-RQWQ55D37F', type: 'deposit', amount_minor: 1_000_000, currency: 'HTG', outlet: { id: '1', code: 'PDV-0001', name: 'Delmas' }, register: { id: '10', code: 'C1' }, session_id: '5', cashier: { id: '15', name: 'Jean Caissier' }, acting_as: 'cashier', created_at: '2026-12-05T02:50:00+00:00' };
const auditEntry = { id: '108', action: 'pos.register_created', actor: { id: '14', name: 'Paul Admin' }, acting_as: 'pos_admin', register: { id: '11', code: 'C2' }, result: 'success', reference: null, reason: null, before: null, after: { code: 'C2', name: 'caisse C2' }, created_at: '2026-12-05T08:48:36+00:00' };
const NBSP = new RegExp(`[${String.fromCharCode(0xa0, 0x202f)}]`, 'g');
const query = (call: unknown[]) => new URL(String(call[0])).searchParams;

describe('sessions du PDV', { timeout: 15_000 }, () => {
  it('liste les sessions avec l’écart ; « Écarts seulement » filtre côté serveur', async () => {
    const fetchMock = mockApi({ ...base(), [`GET ${O}/sessions`]: { status: 200, body: page([session()]) } });
    renderApp('/pos/outlets/1/manage/sessions');
    const table = await screen.findByRole('table', { name: 'Sessions de caisse du point de vente' }, { timeout: 8000 });
    expect(within(table).getByText('Jean Caissier')).toBeInTheDocument();
    expect((within(table).getByText(/au-delà de la tolérance/).textContent ?? '').replace(NBSP, ' ')).toMatch(/-20 000/);

    await userEvent.click(screen.getByLabelText('Écarts seulement'));
    await waitFor(() => expect(calls(fetchMock, 'GET', `${O}/sessions`).some((c) => query(c).get('alert') === '1')).toBe(true));
  });

  it('fiche : comptages et mouvements ; fermeture forcée avec montant et motif', async () => {
    const fetchMock = mockApi({
      ...base(),
      [`GET ${O}/sessions/6`]: { status: 200, body: { data: session({ id: '6', status: 'open', closed_at: null, closed_by: null, counted_minor: null, expected_minor: null, difference_minor: null, close_alert: false, balance_minor: 1_000_000 }) } },
      [`POST ${O}/sessions/6/force-close`]: { status: 200, body: { data: session({ id: '6', forced: true }) } },
    });
    renderApp('/pos/outlets/1/manage/sessions/6');
    await screen.findByRole('region', { name: 'Session 6' }, { timeout: 8000 });
    expect(screen.getByText('Solde théorique')).toBeInTheDocument();
    expect(screen.getByRole('table', { name: 'Mouvements de la session' })).toBeInTheDocument();

    await userEvent.type(screen.getByLabelText('Montant compté (HTG)'), '9500');
    await userEvent.type(screen.getByLabelText(/Motif/), 'Caissier parti sans fermer');
    await userEvent.click(screen.getByRole('button', { name: 'Fermer la session' }));

    await waitFor(() => expect(calls(fetchMock, 'POST', '/sessions/6/force-close')).toHaveLength(1));
    const call = calls(fetchMock, 'POST', '/sessions/6/force-close')[0];
    expect(body(call)).toEqual({ counted_minor: 950_000, reason: 'Caissier parti sans fermer' });
    expect(header(call, 'Idempotency-Key')).toBeTruthy();
  });

  it('sa propre session ouverte : comptage à l’aveugle, pas de fermeture forcée', async () => {
    // Le serveur ne renvoie ni solde ni mouvements de sa propre session ouverte (revue de sécurité, lot 2).
    const own = { ...session({ id: '7', status: 'open', cashier: { id: '14', name: 'Paul Admin' }, balance_hidden: true }), movements: undefined };
    mockApi({ ...base(), [`GET ${O}/sessions/7`]: { status: 200, body: { data: own } } });
    renderApp('/pos/outlets/1/manage/sessions/7');
    expect(await screen.findByText(/C’est votre propre session/, {}, { timeout: 8000 })).toBeInTheDocument();
    expect(screen.getByText('Masqué jusqu’à la fermeture')).toBeInTheDocument();
    expect(screen.getByText(/le solde et les mouvements restent masqués/)).toBeInTheDocument();
    expect(screen.queryByRole('table', { name: 'Mouvements de la session' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Fermer la session' })).not.toBeInTheDocument();
  });
});

describe('opérations du PDV', { timeout: 15_000 }, () => {
  it('liste le dépôt ; filtres type et dates envoyés au serveur, fin avant début ignorée', async () => {
    const fetchMock = mockApi({ ...base(), [`GET ${O}/operations`]: { status: 200, body: page([operation]) } });
    renderApp('/pos/outlets/1/manage/operations');
    const table = await screen.findByRole('table', { name: 'Opérations au guichet du point de vente' }, { timeout: 8000 });
    expect(within(table).getByText('POS-20261204-RQWQ55D37F')).toBeInTheDocument();
    expect(within(table).getByRole('link', { name: 'Voir' })).toHaveAttribute('href', '/pos/outlets/1/manage/sessions/5');

    await userEvent.selectOptions(screen.getByLabelText('Opération'), 'deposit');
    fireEvent.change(screen.getByLabelText('Du'), { target: { value: '2026-12-05' } });
    fireEvent.change(screen.getByLabelText('Au (inclus)'), { target: { value: '2026-12-05' } });
    await waitFor(() => expect(calls(fetchMock, 'GET', `${O}/operations`).some((c) => query(c).get('to') === '2026-12-05' && query(c).get('type') === 'deposit')).toBe(true));

    fireEvent.change(screen.getByLabelText('Au (inclus)'), { target: { value: '2026-12-01' } });
    expect(await screen.findByText(/La date de fin est avant la date de début/)).toBeInTheDocument();
    const all = calls(fetchMock, 'GET', `${O}/operations`);
    const last = all[all.length - 1];
    expect(query(last).get('to')).toBeNull();
  });
});

describe('audit du PDV', { timeout: 15_000 }, () => {
  it('libellés en clair ; aucune relecture automatique (chaque lecture est journalisée) ; « Actualiser » relit', async () => {
    const fetchMock = mockApi({ ...base(), [`GET ${O}/audit-logs`]: { status: 200, body: page([auditEntry]) } });
    renderApp('/pos/outlets/1/manage/audit');
    const table = await screen.findByRole('table', { name: 'Journal d’audit du point de vente' }, { timeout: 8000 });
    expect(within(table).getByText('Caisse créée')).toBeInTheDocument();
    expect(within(table).getByText(/name : — → caisse C2/)).toBeInTheDocument();
    expect(calls(fetchMock, 'GET', `${O}/audit-logs`)).toHaveLength(1);

    fireEvent.focus(window);
    window.dispatchEvent(new Event('visibilitychange'));
    window.dispatchEvent(new Event('online'));
    await new Promise((r) => setTimeout(r, 50));
    expect(calls(fetchMock, 'GET', `${O}/audit-logs`)).toHaveLength(1);

    await userEvent.click(screen.getByRole('button', { name: 'Actualiser' }));
    await waitFor(() => expect(calls(fetchMock, 'GET', `${O}/audit-logs`)).toHaveLength(2));
  });
  it('les filtres partent ensemble avec « Appliquer » : une recherche = une seule lecture journalisée', async () => {
    const fetchMock = mockApi({ ...base(), [`GET ${O}/audit-logs`]: { status: 200, body: page([auditEntry]) } });
    renderApp('/pos/outlets/1/manage/audit');
    await screen.findByRole('table', { name: 'Journal d’audit du point de vente' }, { timeout: 8000 });
    const reads = () => calls(fetchMock, 'GET', `${O}/audit-logs`);
    expect(reads()).toHaveLength(1);
    const applyButton = screen.getByRole('button', { name: 'Appliquer les filtres' });
    expect(applyButton).toBeDisabled();

    // Action, caisse, période et référence réglées : aucune lecture tant qu'on n'applique pas.
    await userEvent.selectOptions(screen.getByLabelText('Action'), 'pos.register_created');
    await userEvent.selectOptions(screen.getByLabelText('Caisse'), '10');
    fireEvent.change(screen.getByLabelText('Du'), { target: { value: '2026-12-05' } });
    fireEvent.change(screen.getByLabelText('Au (inclus)'), { target: { value: '2026-12-05' } });
    await userEvent.type(screen.getByLabelText('Référence du reçu'), ' R16-A1 ');
    expect(screen.getByText('Filtres modifiés, non appliqués.')).toBeInTheDocument();
    await new Promise((r) => setTimeout(r, 50));
    expect(reads()).toHaveLength(1);

    await userEvent.click(applyButton);
    await waitFor(() => expect(reads()).toHaveLength(2));
    const q = query(reads()[1]);
    expect(q.get('action')).toBe('pos.register_created');
    expect(q.get('register_id')).toBe('10');
    expect(q.get('from')).toBe('2026-12-05');
    expect(q.get('to')).toBe('2026-12-05');
    expect(q.get('reference')).toBe('R16-A1');
    expect(screen.queryByText('Filtres modifiés, non appliqués.')).not.toBeInTheDocument();
    expect(applyButton).toBeDisabled();

    // Effacer : retour à la liste complète (déjà en cache : aucune nouvelle lecture nécessaire).
    await userEvent.click(screen.getByRole('button', { name: 'Effacer les filtres' }));
    expect(screen.getByLabelText('Action')).toHaveValue('');
    await new Promise((r) => setTimeout(r, 50));
    expect(reads().length).toBeLessThanOrEqual(3);
  });
});

describe('confirmation visible', { timeout: 15_000 }, () => {
  it('le bouton « Confirmer » reçoit le focus dès que l’encadré s’affiche', async () => {
    mockApi(base({ registers: [register({ status: 'inactive' })] }));
    renderApp('/pos/outlets/1/manage');
    const c1 = await card();
    await userEvent.click(within(c1).getByRole('button', { name: 'Activer la caisse' }));
    await waitFor(() => expect(within(c1).getByRole('button', { name: 'Confirmer' })).toHaveFocus());
  });
});

describe('alertes du PDV (spec § 2.5 et § 8)', { timeout: 15_000 }, () => {
  const alerts = (data: Record<string, unknown[]> = {}, count = 0) => ({
    status: 200,
    body: {
      data: { code_locks: [], discrepancies: [], stale_sessions: [], withdrawal_approvals: [], ...data },
      meta: { count, days: 7, stale_session_hours: 12 },
    },
  });

  it('onglet avec compteur ; sessions oubliées, codes bloqués et écarts, avec leurs liens', async () => {
    const fetchMock = mockApi({
      ...base(),
      [`GET ${O}/alerts`]: alerts({
        stale_sessions: [{ session_id: '5', register: { id: '10', code: 'C1' }, cashier: { id: '15', name: 'Jean Caissier' }, opened_at: '2026-12-08T20:00:00+00:00', hours_open: 13 }],
        code_locks: [
          { id: '8', register: { id: '10', code: 'C1' }, locked_by: { id: '15', name: 'Jean Caissier' }, locked_at: '2026-12-09T09:00:00+00:00', until: '2026-12-09T09:15:00+00:00', active: true, unlocked: null, can_unlock: false },
          { id: '7', register: { id: '11', code: 'C2' }, locked_by: { id: '15', name: 'Jean Caissier' }, locked_at: '2026-12-08T09:00:00+00:00', until: '2026-12-08T09:15:00+00:00', active: false, unlocked: null, can_unlock: false },
        ],
        discrepancies: [{ session_id: '4', moment: 'closing', register: { id: '10', code: 'C1' }, cashier: { id: '15', name: 'Jean Caissier' }, difference_minor: -150_000, currency: 'HTG', at: '2026-12-07T22:00:00+00:00' }],
      }, 3),
    });
    renderApp('/pos/outlets/1/manage/alerts');

    const tab = await screen.findByRole('link', { name: /Alertes/ }, { timeout: 8000 });
    expect(await within(tab).findByLabelText('3 à surveiller')).toHaveTextContent('3');

    const stale = await screen.findByRole('region', { name: 'Sessions laissées ouvertes' });
    expect(stale).toHaveTextContent('Caisse C1');
    expect(stale).toHaveTextContent('ouverte depuis 13 h');
    expect(within(stale).getByRole('link', { name: /Voir la session/ })).toHaveAttribute('href', '/pos/outlets/1/manage/sessions/5');

    const locks = screen.getByRole('region', { name: 'Codes de retrait bloqués' });
    expect(within(locks).getByText(/Encore bloquée jusqu’à/)).toBeInTheDocument();
    expect(within(locks).getByText(/Débloquée à/)).toBeInTheDocument();

    const gaps = screen.getByRole('region', { name: 'Écarts de caisse' });
    expect(gaps).toHaveTextContent('À la fermeture');
    // \s couvre aussi les espaces insécables du format des montants.
    expect(gaps.textContent?.replace(/\s/g, ' ')).toMatch(/-1 500,00 HTG/);
    expect(within(gaps).getByRole('link', { name: 'Voir la session' })).toHaveAttribute('href', '/pos/outlets/1/manage/sessions/4');

    // Rafraîchissement automatique : ne compte pas comme une activité du compte.
    const call = fetchMock.mock.calls.find(([u]) => new URL(String(u)).pathname.endsWith('/alerts'));
    expect(new URL(String(call?.[0])).searchParams.get('poll')).toBe('1');
  });

  it('rien à signaler : pas de compteur', async () => {
    mockApi({ ...base(), [`GET ${O}/alerts`]: alerts() });
    renderApp('/pos/outlets/1/manage/alerts');
    expect(await screen.findByText('Rien à signaler', {}, { timeout: 8000 })).toBeInTheDocument();
    expect(screen.queryByLabelText(/à surveiller/)).toBeNull();
  });

  it('débloque la saisie des codes avec le code MFA du moment et un motif', async () => {
    const lock = { id: '8', register: { id: '10', code: 'C1' }, locked_by: { id: '15', name: 'Jean Caissier' }, locked_at: '2026-12-09T22:20:00+00:00', until: '2026-12-09T22:35:00+00:00' };
    let unlocked = false;
    const fetchMock = mockApi({
      ...base(),
      [`GET ${O}/alerts`]: () => alerts({ code_locks: [unlocked
        ? { ...lock, active: false, can_unlock: false, unlocked: { at: '2026-12-09T22:25:00+00:00', by: 'Paul Admin' } }
        : { ...lock, active: true, can_unlock: true, unlocked: null }] }, unlocked ? 0 : 1),
      [`POST ${O}/registers/10/withdrawal-codes/unlock`]: () => { unlocked = true; return { status: 200, body: { data: { register_id: '10', unlocked_at: '2026-12-09T22:25:00+00:00' } } }; },
    });
    renderApp('/pos/outlets/1/manage/alerts');

    const locks = await screen.findByRole('region', { name: 'Codes de retrait bloqués' }, { timeout: 8000 });
    expect(locks).toHaveTextContent('codes saisis par Jean Caissier');
    await userEvent.click(within(locks).getByRole('button', { name: 'Débloquer maintenant' }));

    const submit = within(locks).getByRole('button', { name: 'Débloquer' });
    await userEvent.type(within(locks).getByLabelText('Code de votre application d’authentification'), '12a3456');
    expect(submit).toBeDisabled(); // motif manquant
    await userEvent.type(within(locks).getByLabelText('Motif (obligatoire)'), 'Client qui a mal recopié son code');
    await userEvent.click(submit);

    const [post] = calls(fetchMock, 'POST', '/withdrawal-codes/unlock');
    expect(body(post)).toEqual({ code: '123456', reason: 'Client qui a mal recopié son code' });
    expect(header(post, 'Idempotency-Key')).toBeTruthy();
    expect(await within(locks).findByText(/Débloquée par Paul Admin/)).toBeInTheDocument();
    expect(within(locks).queryByRole('button', { name: 'Débloquer maintenant' })).toBeNull();
  });

  it('un code MFA refusé marque le champ en rouge et le vide', async () => {
    const lock = { id: '8', register: { id: '10', code: 'C1' }, locked_by: { id: '15', name: 'Jean Caissier' }, locked_at: '2026-12-09T22:20:00+00:00', until: '2026-12-09T22:35:00+00:00' };
    mockApi({
      ...base(),
      [`GET ${O}/alerts`]: alerts({ code_locks: [{ ...lock, active: true, can_unlock: true, unlocked: null }] }, 1),
      [`POST ${O}/registers/10/withdrawal-codes/unlock`]: { status: 422, body: { error: { code: 'invalid_mfa_code', message: 'Code invalide.' } } },
    });
    renderApp('/pos/outlets/1/manage/alerts');

    const locks = await screen.findByRole('region', { name: 'Codes de retrait bloqués' }, { timeout: 8000 });
    await userEvent.click(within(locks).getByRole('button', { name: 'Débloquer maintenant' }));
    const field = within(locks).getByLabelText('Code de votre application d’authentification');
    await userEvent.type(field, '123456');
    await userEvent.type(within(locks).getByLabelText('Motif (obligatoire)'), 'Client qui a mal recopié son code');
    await userEvent.click(within(locks).getByRole('button', { name: 'Débloquer' }));

    expect(await within(locks).findByText('Code invalide.')).toBeInTheDocument();
    expect(field).toHaveAttribute('aria-invalid', 'true');
    expect(field.closest('.field')).toHaveClass('field-invalid');
    expect(field).toHaveValue('');
  });

  it('pas de bouton quand le serveur refuse le déblocage (ses propres saisies, limite du jour)', async () => {
    mockApi({
      ...base(),
      [`GET ${O}/alerts`]: alerts({ code_locks: [{ id: '8', register: { id: '10', code: 'C1' }, locked_by: { id: '14', name: 'Paul Admin' }, locked_at: '2026-12-09T22:20:00+00:00', until: '2026-12-09T22:35:00+00:00', active: true, can_unlock: false, unlocked: null }] }, 1),
    });
    renderApp('/pos/outlets/1/manage/alerts');
    const locks = await screen.findByRole('region', { name: 'Codes de retrait bloqués' }, { timeout: 8000 });
    expect(within(locks).queryByRole('button', { name: 'Débloquer maintenant' })).toBeNull();
    expect(locks).toHaveTextContent('attendez la fin du blocage');
  });

  it('retrait à valider : la fiche, puis validation avec le code MFA et un motif', async () => {
    const approval = {
      id: '21', register: { id: '10', code: 'C1' }, requested_by: { id: '15', name: 'Jean Caissier' }, requested_at: '2026-12-10T13:00:00+00:00',
      amount_minor: 150_000, currency: 'HTG', reference: 'wd_abc', customer: { full_name: 'Marie Dupont', birth_date: '1990-01-31' },
      document: 'Carte d’identification nationale (CIN)', expires_at: '2026-12-11T13:00:00+00:00', can_decide: true,
    };
    let decided = false;
    const fetchMock = mockApi({
      ...base(),
      [`GET ${O}/alerts`]: () => alerts({ withdrawal_approvals: decided ? [] : [approval] }, decided ? 0 : 1),
      [`POST ${O}/withdrawal-approvals/21/approve`]: () => { decided = true; return { status: 200, body: { data: { id: '21', status: 'approved' } } }; },
    });
    renderApp('/pos/outlets/1/manage/alerts');

    const section = await screen.findByRole('region', { name: 'Retraits à valider' }, { timeout: 8000 });
    expect(section.textContent?.replace(/\s/g, ' ')).toContain('1 500,00 HTG');
    for (const part of ['Marie Dupont', '31/01/1990', 'Carte d’identification nationale (CIN)', 'Caisse C1', 'Jean Caissier']) {
      expect(section).toHaveTextContent(part);
    }

    await userEvent.click(within(section).getByRole('button', { name: 'Valider' }));
    const submit = within(section).getByRole('button', { name: 'Valider' });
    await userEvent.type(within(section).getByLabelText('Code de votre application d’authentification'), '654321');
    expect(submit).toBeDisabled(); // motif manquant
    await userEvent.type(within(section).getByLabelText('Motif (obligatoire)'), 'Pièce et visage vérifiés');
    await userEvent.click(submit);

    const [post] = calls(fetchMock, 'POST', '/withdrawal-approvals/21/approve');
    expect(body(post)).toEqual({ code: '654321', reason: 'Pièce et visage vérifiés' });
    expect(header(post, 'Idempotency-Key')).toBeTruthy();
    await waitFor(() => expect(screen.queryByRole('region', { name: 'Retraits à valider' })).toBeNull());
  });

  it('retrait à valider : refus avec motif seulement ; sa propre demande ne se décide pas', async () => {
    const approval = (id: string, extra: Record<string, unknown> = {}) => ({
      id, register: { id: '10', code: 'C1' }, requested_by: { id: '15', name: 'Jean Caissier' }, requested_at: '2026-12-10T13:00:00+00:00',
      amount_minor: 150_000, currency: 'HTG', reference: null, customer: { full_name: 'Marie Dupont', birth_date: null },
      document: null, expires_at: null, can_decide: true, ...extra,
    });
    const fetchMock = mockApi({
      ...base(),
      [`GET ${O}/alerts`]: alerts({ withdrawal_approvals: [approval('21'), approval('22', { requested_by: { id: '14', name: 'Paul Admin' }, can_decide: false })] }, 2),
      [`POST ${O}/withdrawal-approvals/21/refuse`]: { status: 200, body: { data: { id: '21', status: 'refused' } } },
    });
    renderApp('/pos/outlets/1/manage/alerts');

    const section = await screen.findByRole('region', { name: 'Retraits à valider' }, { timeout: 8000 });
    expect(section).toHaveTextContent('C’est votre propre demande');
    expect(within(section).getAllByRole('button', { name: 'Valider' })).toHaveLength(1);

    await userEvent.click(within(section).getByRole('button', { name: 'Refuser' }));
    expect(within(section).queryByLabelText('Code de votre application d’authentification')).toBeNull();
    await userEvent.type(within(section).getByLabelText('Motif (obligatoire)'), 'Visage différent de la photo');
    await userEvent.click(within(section).getByRole('button', { name: 'Refuser' }));

    const [post] = calls(fetchMock, 'POST', '/withdrawal-approvals/21/refuse');
    expect(body(post)).toEqual({ reason: 'Visage différent de la photo' });
  });

  it('un caissier ne demande jamais les alertes', async () => {
    const fetchMock = mockApi(base({ outlet: outlet({ role: 'cashier' }) }));
    renderApp('/pos/outlets/1/manage/alerts');
    expect(await screen.findByText('Accès réservé', {}, { timeout: 8000 })).toBeInTheDocument();
    expect(fetchMock.mock.calls.some(([u]) => String(u).includes('/alerts'))).toBe(false);
  });
});

describe('statistiques du PDV (V2-H19)', { timeout: 15_000 }, () => {
  const empty = { deposit: [], withdrawal: [], bet: [], payout: [], cancel: [] };
  const stats = (preset = 'today') => ({
    status: 200,
    body: { data: {
      period: { preset, from: '2026-12-10', to: '2026-12-10', days: 1, timezone: 'America/Port-au-Prince' },
      park: { registers: { active: 2, inactive: 1, blocked: 1 }, cashiers: { active: 3, total: 4 } },
      totals: { ...empty, deposit: [{ currency: 'HTG', count: 3, amount_minor: 350_000 }] },
      refused: 2,
      discrepancies: 1,
      rows: [
        { register: { id: '10', code: 'C1', name: 'Guichet', status: 'active' }, totals: { ...empty, deposit: [{ currency: 'HTG', count: 3, amount_minor: 350_000 }] }, refused: 2, discrepancies: 1 },
        { register: { id: '11', code: 'C2', name: 'Entrée', status: 'active' }, totals: empty, refused: 0, discrepancies: 0 },
      ],
    } },
  });
  const flat = (el: Element) => (el.textContent ?? '').replace(/\s/g, ' ');
  const cells = (row: Element) => Array.from(row.querySelectorAll('th, td')).map((c) => flat(c).replace(/ +/g, ' ').trim());
  const statCalls = (fetchMock: ReturnType<typeof mockApi>) =>
    fetchMock.mock.calls.map(([u]) => new URL(String(u))).filter((u) => u.pathname.endsWith('/statistics'));
  const lastStat = (fetchMock: ReturnType<typeof mockApi>) => { const all = statCalls(fetchMock); return all[all.length - 1]; };

  it('aujourd’hui par défaut : parc, catégories distinctes, refus et écarts à part, une ligne par caisse', async () => {
    const fetchMock = mockApi({ ...base(), [`GET ${O}/statistics`]: stats() });
    renderApp('/pos/outlets/1/manage/statistics');

    const table = await screen.findByRole('table', { name: 'Opérations réussies au guichet' }, { timeout: 8000 });
    expect(statCalls(fetchMock)[0].searchParams.get('period')).toBe('today');
    expect(screen.getByText(/Période le 10\/12\/2026/)).toBeInTheDocument();

    const deposits = within(table).getByRole('row', { name: /Dépôts/ });
    expect(cells(deposits)).toEqual(['Dépôts', '3', '3 500,00 HTG']);
    expect(cells(within(table).getByRole('row', { name: /Gains payés/ }))).toEqual(['Gains payés', '0', '0,00 HTG']);

    expect(flat(screen.getByText('Opérations refusées').parentElement!)).toContain('2');
    expect(flat(screen.getByText('Écarts de caisse').parentElement!)).toContain('1');
    expect(flat(screen.getByText('Caissiers actifs').parentElement!)).toMatch(/3 \/ 4/);

    const byRegister = screen.getByRole('table', { name: 'Par caisse' });
    expect(within(byRegister).getAllByRole('row')).toHaveLength(3);
    expect(cells(within(byRegister).getByRole('row', { name: /C2/ }))).toEqual(['C2 Entrée', '0', '0,00 HTG', '0', '0']);
  });

  it('exporte en Excel avec la période affichée', async () => {
    const createObjectURL = vi.fn(() => 'blob:export');
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL, revokeObjectURL: vi.fn() }));
    const fetchMock = mockApi({ ...base(), [`GET ${O}/statistics`]: stats('7d'), [`POST ${O}/statistics/export`]: { status: 200 } });
    renderApp('/pos/outlets/1/manage/statistics?period=7d');
    await screen.findByRole('table', { name: 'Opérations réussies au guichet' }, { timeout: 8000 });

    await userEvent.click(screen.getByRole('button', { name: 'Exporter (Excel)' }));
    await waitFor(() => expect(createObjectURL).toHaveBeenCalledTimes(1));
    const [post] = calls(fetchMock, 'POST', '/statistics/export');
    expect(body(post)).toEqual({ period: '7d' });
  });

  it('change de période : 7 jours, puis une période personnalisée', async () => {
    const fetchMock = mockApi({ ...base(), [`GET ${O}/statistics`]: stats() });
    const router = renderApp('/pos/outlets/1/manage/statistics');
    await screen.findByRole('table', { name: 'Opérations réussies au guichet' }, { timeout: 8000 });

    await userEvent.click(screen.getByRole('radio', { name: '7 jours' }));
    await waitFor(() => expect(lastStat(fetchMock).searchParams.get('period')).toBe('7d'));
    expect(router.state.location.search).toBe('?period=7d');

    await userEvent.click(screen.getByRole('radio', { name: 'Personnalisée' }));
    fireEvent.change(screen.getByLabelText('Du'), { target: { value: '2026-12-01' } });
    fireEvent.change(screen.getByLabelText('au'), { target: { value: '2026-12-05' } });
    await userEvent.click(screen.getByRole('button', { name: 'Appliquer' }));
    await waitFor(() => {
      const last = lastStat(fetchMock).searchParams;
      expect([last.get('period'), last.get('from'), last.get('to')]).toEqual(['custom', '2026-12-01', '2026-12-05']);
    });
  });
});
