import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { guest, mockApi, player, renderApp } from '../test/renderApp';
import { visibleSections } from './navigation';

afterEach(() => vi.unstubAllGlobals());

type AdminOverrides = {
  roles?: string[];
  permissions?: string[];
  mfa?: Partial<typeof player.mfa>;
};

const admin = ({ mfa, ...overrides }: AdminOverrides = {}) => ({
  ...player,
  name: 'Sam Support',
  roles: ['support'],
  is_admin: true,
  permissions: ['dashboard.view', 'events.view', 'users.view', 'users.suspend', 'tickets.view'],
  ...overrides,
  mfa: { enabled: true, verified: true, required: true, ...mfa },
});

const emptyPage = { data: [], links: { first: null, last: null, prev: null, next: null }, meta: { current_page: 1, per_page: 5, total: 0, last_page: 1, from: null, to: null } };

describe('accès à l\'administration', () => {
  it('envoie un visiteur vers la connexion administrateur', async () => {
    mockApi({ 'GET /me': guest });

    const router = renderApp('/admin/users');

    await waitFor(() => expect(router.state.location.pathname).toBe('/admin/login'));
    expect(router.state.location.search).toBe('?redirect=%2Fadmin%2Fusers');
    expect(await screen.findByRole('heading', { name: 'Connexion administrateur' })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Créer un compte' })).not.toBeInTheDocument();
  });

  it('refuse un joueur', async () => {
    mockApi({ 'GET /me': { status: 200, body: { data: player } } });

    renderApp('/admin');

    expect(await screen.findByText('Accès refusé')).toBeInTheDocument();
    expect(screen.queryByRole('navigation', { name: 'Administration' })).toBeNull();
  });

  it("ouvre l'administration sans code MFA quand l'API ne l'exige pas", async () => {
    mockApi({
      'GET /me': { status: 200, body: { data: admin({ mfa: { enabled: false, verified: false, required: false } }) } },
      'GET /admin/audit-logs': { status: 403, body: { error: { code: 'forbidden', message: 'Action non autorisée.' } } },
    });
    renderApp('/admin');

    expect(await screen.findByRole('heading', { name: "Vue d'ensemble" })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Commencer' })).toBeNull();
    expect(screen.queryByLabelText('Code de vérification')).toBeNull();
  });

  it("impose l'activation du MFA, affiche le QR code puis les codes de secours", async () => {
    let enabled = false;
    mockApi({
      'GET /me': () => ({ status: 200, body: { data: admin({ mfa: { enabled, verified: enabled } }) } }),
      'POST /auth/mfa/setup': { status: 200, body: { data: { secret: 'JBSWY3DPEHPK3PXP', otpauth_uri: 'otpauth://totp/R16P:sam?secret=JBSWY3DPEHPK3PXP' } } },
      'POST /auth/mfa/confirm': () => { enabled = true; return { status: 200, body: { data: { recovery_codes: ['aaaaa-bbbbb', 'ccccc-ddddd'] } } }; },
      'GET /admin/audit-logs': { status: 403, body: { error: { code: 'forbidden', message: 'Action non autorisée.' } } },
    });
    renderApp('/admin');

    await userEvent.click(await screen.findByRole('button', { name: 'Commencer' }));
    expect(await screen.findByText('JBSWY3DPEHPK3PXP')).toBeInTheDocument();
    expect(await screen.findByRole('img', { name: /QR code/ })).toBeInTheDocument();

    await userEvent.type(screen.getByLabelText('Code de vérification'), '123 456');
    await userEvent.click(screen.getByRole('button', { name: 'Activer' }));

    const codes = await screen.findByRole('list', { name: 'Codes de secours' });
    expect(within(codes).getByText('aaaaa-bbbbb')).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: "J'ai conservé mes codes" }));
    expect(await screen.findByRole('heading', { name: "Vue d'ensemble" })).toBeInTheDocument();
  });

  it('demande le code MFA à chaque connexion et affiche une erreur si le code est faux', async () => {
    let verified = false;
    const fetchMock = mockApi({
      'GET /me': () => ({ status: 200, body: { data: admin({ mfa: { verified } }) } }),
      'POST /auth/mfa/verify': (init) => {
        const body = JSON.parse(String(init?.body));
        if (body.code !== '654321') return { status: 422, body: { error: { code: 'invalid_mfa_code', message: 'Code de vérification invalide.' } } };
        verified = true;
        return { status: 204 };
      },
    });
    renderApp('/admin');

    await userEvent.type(await screen.findByLabelText('Code de vérification'), '000000');
    await userEvent.click(screen.getByRole('button', { name: 'Vérifier' }));
    expect(await screen.findByText('Code de vérification invalide.')).toBeInTheDocument();

    await userEvent.clear(screen.getByLabelText('Code de vérification'));
    await userEvent.type(screen.getByLabelText('Code de vérification'), '654 321');
    await userEvent.click(screen.getByRole('button', { name: 'Vérifier' }));

    expect(await screen.findByRole('heading', { name: "Vue d'ensemble" })).toBeInTheDocument();
    const verifyCall = fetchMock.mock.calls.filter(([u]) => String(u).endsWith('/auth/mfa/verify')).pop();
    expect(JSON.parse(String(verifyCall?.[1]?.body))).toEqual({ code: '654321' });
  });

  it('permet de basculer sur un code de secours', async () => {
    const fetchMock = mockApi({
      'GET /me': { status: 200, body: { data: admin({ mfa: { verified: false } }) } },
      'POST /auth/mfa/verify': { status: 422, body: { error: { code: 'invalid_mfa_code', message: 'Code de vérification invalide.' } } },
    });
    renderApp('/admin');

    await userEvent.click(await screen.findByRole('button', { name: 'Utiliser un code de secours' }));
    await userEvent.type(screen.getByLabelText('Code de secours'), 'aaaaa-bbbbb');
    await userEvent.click(screen.getByRole('button', { name: 'Vérifier' }));

    await screen.findByText('Code de vérification invalide.');
    const call = fetchMock.mock.calls.filter(([u]) => String(u).endsWith('/auth/mfa/verify')).pop();
    expect(JSON.parse(String(call?.[1]?.body))).toEqual({ recovery_code: 'aaaaa-bbbbb' });
  });
});

describe('menu selon les permissions', () => {
  it("n'affiche que les sections autorisées par l'API", async () => {
    mockApi({ 'GET /me': { status: 200, body: { data: admin() } } });

    renderApp('/admin');

    const nav = await screen.findByRole('navigation', { name: 'Administration' });
    expect(within(nav).getByRole('link', { name: 'Utilisateurs' })).toBeInTheDocument();
    expect(within(nav).getByRole('link', { name: 'Tickets' })).toBeInTheDocument();
    expect(within(nav).queryByRole('link', { name: 'Finance' })).toBeNull();
    expect(within(nav).queryByRole('link', { name: 'Audit & rapports' })).toBeNull();
    expect(within(screen.getByRole('button', { name: /Menu du compte/ })).getByText('Support')).toBeInTheDocument();
  });

  it('bloque une section saisie directement dans l\'URL sans la permission', async () => {
    mockApi({ 'GET /me': { status: 200, body: { data: admin() } } });

    renderApp('/admin/finance');

    expect(await screen.findByText('Votre rôle ne donne pas accès à cette section.')).toBeInTheDocument();
  });

  it("affiche les actions récentes du journal d'audit à qui peut le lire", async () => {
    mockApi({
      'GET /me': { status: 200, body: { data: admin({ roles: ['compliance'], permissions: ['dashboard.view', 'audit.view'] }) } },
      'GET /admin/audit-logs': {
        status: 200,
        body: { ...emptyPage, data: [{ id: '1', action: 'user.suspended', actor: { id: '2', email: 'c@example.com' }, subject: null, reason: 'Fraude suspectée', created_at: '2026-10-15T18:00:00+00:00' }] },
      },
    });

    renderApp('/admin');

    expect(await screen.findByText('Fraude suspectée')).toBeInTheDocument();
    expect(screen.getByText('c@example.com')).toBeInTheDocument();
  });

  it('calcule les sections visibles (une permission suffit)', () => {
    expect(visibleSections(['settlement.run']).map((s) => s.label)).toEqual(['Résultats & règlement']);
    expect(visibleSections([])).toEqual([]);
  });
});

describe('tableau de bord', () => {
  const series = (values: number[]) => values.map((value, i) => ({ date: `2026-10-${String(23 + i).padStart(2, '0')}`, value }));
  const superAdmin = admin({ roles: ['super_admin'], permissions: ['dashboard.view', 'tickets.view', 'users.view', 'ledger.view', 'events.view', 'settings.view'] });

  const summary = {
    generated_at: '2026-10-29T14:00:00+00:00',
    currency: 'HTG',
    period: { preset: '7d', from: '2026-10-23', to: '2026-10-29', days: 7, timezone: 'America/Port-au-Prince' },
    users: { total: 1250, active: 1200, suspended: 3, excluded: 1, new_today: 4, new_in_period: 42, registrations: series([1, 2, 3, 4, 5, 6, 7]) },
    betting: {
      tickets_placed: 30,
      stakes_minor: 1_500_00,
      tickets_settled: 13,
      payouts_minor: 3_000_00,
      refunds_minor: 0,
      pending_count: 7,
      pending_exposure_minor: 9_800_00,
      status_breakdown: [{ status: 'pending', count: 7 }, { status: 'won', count: 3 }, { status: 'lost', count: 10 }, { status: 'void', count: 0 }],
      stakes_by_sport: [{ sport: 'soccer', name: 'Football', tickets: 25, stakes_minor: 1_200_00 }],
      tickets: series(Array(7).fill(2)),
      stakes_daily_minor: series(Array(7).fill(100_00)),
    },
    finance: { settled_stakes_minor: 5_000_00, payouts_minor: 3_000_00, gross_gaming_revenue_minor: 2_000_00, pending_corrections: 2, payments_available: false },
    catalogue: { events_live: 1, events_scheduled: 40, events_next_24h: 8, markets_open: 40, markets_suspended: 0 },
  };

  const alerts = [
    { key: 'provider_credits', severity: 'critical', category: 'Données sportives', title: 'Crédits du fournisseur épuisés', detail: 'Plus de synchronisation.', link: '/admin/system' },
    { key: 'finance_corrections', severity: 'warning', category: 'Finance', title: '2 correction(s) financière(s) à valider', detail: 'Second validateur requis.', link: '/admin/finance' },
  ];

  it('affiche les indicateurs de la période, leurs définitions et le centre d\'alertes', async () => {
    mockApi({
      'GET /me': { status: 200, body: { data: superAdmin } },
      'GET /admin/dashboard': { status: 200, body: { data: summary } },
      'GET /admin/alerts': { status: 200, body: { data: alerts } },
    });

    renderApp('/admin');

    const stakes = (await screen.findByText('Mises', { selector: '.kpi-label' })).closest('a')!;
    expect(stakes).toHaveAttribute('href', '/admin/tickets');
    expect(within(stakes).getByText(/1\s500,00/)).toBeInTheDocument();
    expect(within(stakes).getByText(/Définition : Montant des tickets placés/)).toBeInTheDocument();
    expect(screen.getByText('1 250')).toBeInTheDocument();
    expect(screen.getByText('Manuels')).toBeInTheDocument();
    expect(await screen.findByText('Crédits du fournisseur épuisés')).toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'Mises par sport' })).toBeInTheDocument();
    // Une alerte critique sur un service : l'indicateur de la barre du haut le signale.
    expect(screen.getByRole('link', { name: /Incident en cours/ })).toHaveAttribute('href', '/admin/system');
  });

  it('affiche les dépôts, retraits, la marge par produit, la borlette et les joueurs actifs (V2-F05)', async () => {
    const withPayments = {
      ...summary,
      users: { ...summary.users, active_players: 250 },
      betting: { ...summary.betting, lottery: { tickets_sold: 12, stakes_minor: 240_00, tickets_settled: 9, payouts_minor: 400_00 } },
      finance: {
        ...summary.finance,
        payments_available: true,
        withdrawals_available: true,
        ledger: {
          stakes_minor: 1_740_00,
          returns_minor: 1_200_00,
          gross_gaming_revenue_minor: 540_00,
          by_product: [
            { product: 'sports', stakes_minor: 1_500_00, returns_minor: 800_00, gross_gaming_revenue_minor: 700_00 },
            { product: 'lottery', stakes_minor: 240_00, returns_minor: 400_00, gross_gaming_revenue_minor: -160_00 },
          ],
        },
        payments: {
          deposits_count: 18,
          deposits_minor: 25_000_00,
          depositors: 15,
          first_deposits: 6,
          withdrawals_count: 4,
          withdrawals_minor: 8_000_00,
          net_deposits_minor: 17_000_00,
          pending_withdrawals_count: 2,
          pending_withdrawals_minor: 1_500_00,
          deposits_daily_minor: series(Array(7).fill(3_000_00)),
        },
      },
    };
    mockApi({
      'GET /me': { status: 200, body: { data: superAdmin } },
      'GET /admin/dashboard': { status: 200, body: { data: withPayments } },
      'GET /admin/alerts': { status: 200, body: { data: [] } },
    });

    renderApp('/admin');

    // Le prestataire est actif : la carte « Manuels » (fausse en Production) n'apparaît plus.
    const deposits = (await screen.findByText('Dépôts', { selector: '.kpi-label' })).closest('a')!;
    expect(within(deposits).getByText(/25\s000,00/)).toBeInTheDocument();
    expect(within(deposits).getByText('18 dépôts · 6 premiers dépôts')).toBeInTheDocument();
    expect(screen.queryByText('Manuels')).not.toBeInTheDocument();

    const activePlayers = screen.getByText('Joueurs actifs', { selector: '.kpi-label' }).closest('article')!;
    expect(within(activePlayers).getByText('250')).toBeInTheDocument();
    expect(within(activePlayers).getByText('20 % des comptes')).toBeInTheDocument();

    const payments = screen.getByRole('heading', { name: 'Paiements' }).closest('section')!;
    expect(within(payments).getByText(/8\s000,00/)).toBeInTheDocument();
    expect(within(payments).getByText(/\+\s?17\s000,00/)).toBeInTheDocument();
    expect(within(payments).getByText('Retraits en attente · 2 demandes')).toBeInTheDocument();

    const gaming = screen.getByRole('heading', { name: 'Produit brut par produit' }).closest('section')!;
    expect(within(gaming).getByText('Paris sportifs')).toBeInTheDocument();
    expect(within(gaming).getByText(/[−-]\s?160,00/)).toBeInTheDocument();
    expect(within(gaming).getByText(/\+\s?540,00/)).toBeInTheDocument();

    const lottery = screen.getByRole('heading', { name: 'Borlette' }).closest('section')!;
    expect(within(lottery).getByText('12')).toBeInTheDocument();
    expect(within(lottery).getByText(/400,00/)).toBeInTheDocument();
  });

  it('montre la carte « Manuels » seulement quand aucun prestataire n\'est activé', async () => {
    mockApi({
      'GET /me': { status: 200, body: { data: superAdmin } },
      'GET /admin/dashboard': { status: 200, body: { data: summary } },
      'GET /admin/alerts': { status: 200, body: { data: [] } },
    });

    renderApp('/admin');

    expect(await screen.findByText('Manuels')).toBeInTheDocument();
    // API plus ancienne, sans les nouveaux champs : pas de panneau vide ni d'erreur.
    expect(screen.queryByRole('heading', { name: 'Paiements' })).not.toBeInTheDocument();
    expect(screen.queryByText('Joueurs actifs', { selector: '.kpi-label' })).not.toBeInTheDocument();
  });

  it('transmet la période choisie à l\'API', async () => {
    const fetchMock = mockApi({
      'GET /me': { status: 200, body: { data: superAdmin } },
      'GET /admin/dashboard': { status: 200, body: { data: summary } },
      'GET /admin/alerts': { status: 200, body: { data: [] } },
    });

    renderApp('/admin');
    await userEvent.click(await screen.findByRole('radio', { name: '30 jours' }));

    await waitFor(() => {
      const url = new URL(String(fetchMock.mock.calls.filter(([u]) => String(u).includes('/admin/dashboard')).pop()?.[0]));
      expect(url.searchParams.get('period')).toBe('30d');
    });
    expect(await screen.findByText('Aucune alerte : tout est en ordre.')).toBeInTheDocument();
  });
});

describe('portefeuille marchand (Super Admin)', () => {
  const summary = {
    generated_at: '2026-10-29T14:00:00+00:00',
    currency: 'HTG',
    period: { preset: '7d', from: '2026-10-23', to: '2026-10-29', days: 7, timezone: 'America/Port-au-Prince' },
  };
  const balance = {
    provider: 'plopplop',
    provider_label: 'Plop Plop',
    status: 'ok',
    withdrawals_enabled: true,
    currency: 'HTG',
    available_minor: 1_000_00,
    total_minor: 71_877_00,
    checked_at: '2026-10-29T14:00:00+00:00',
    pending_withdrawals_count: 2,
    pending_withdrawals_minor: 1_500_00,
    withdrawals_total_minor: 123_00,
    players_balance_minor: 8_000_00,
    covers_pending_withdrawals: false,
    covers_players_balance: false,
    error: null,
    last_payout_issue: null,
  };

  it('affiche trois chiffres simples : compte prépayé, retraits en attente, total retraits', async () => {
    const fetchMock = mockApi({
      'GET /me': { status: 200, body: { data: admin({ roles: ['super_admin'], permissions: ['dashboard.view', 'payments.merchant_balance'] }) } },
      'GET /admin/dashboard': { status: 200, body: { data: summary } },
      'GET /admin/alerts': { status: 200, body: { data: [] } },
      'GET /admin/merchant-balance': (_init, url) => ({
        status: 200,
        body: { data: url.searchParams.get('refresh') === '1' ? { ...balance, total_minor: 70_000_00 } : balance },
      }),
    });

    renderApp('/admin');

    const panel = (await screen.findByRole('heading', { name: 'Portefeuille Plop Plop' })).closest('section')!;
    await within(panel).findByText('Compte prépayé', { selector: '.kpi-label' });
    const tile = (label: string) => within(panel).getByText(label, { selector: '.kpi-label' }).closest('.kpi') as HTMLElement;
    expect(within(tile('Compte prépayé')).getByText(/71\s877,00/)).toBeInTheDocument();
    expect(within(tile('Retraits en attente')).getByText(/1\s500,00/)).toBeInTheDocument();
    expect(within(tile('Retraits en attente')).getByText('2 demandes')).toBeInTheDocument();
    expect(within(tile('Total retraits')).getByText(/123,00/)).toBeInTheDocument();
    // Aucun détail technique pour les employés.
    expect(within(panel).queryByText(/available|disponible|illisible|insuffisant|validation/i)).not.toBeInTheDocument();
    expect(within(panel).queryByRole('alert')).not.toBeInTheDocument();

    await userEvent.click(within(panel).getByRole('button', { name: /Actualiser/ }));

    expect(await within(tile('Compte prépayé')).findByText(/70\s000,00/)).toBeInTheDocument();
    expect(fetchMock.mock.calls.some(([u]) => new URL(String(u)).searchParams.get('refresh') === '1')).toBe(true);
  });

  it('n\'est ni affiché ni demandé sans la permission', async () => {
    const fetchMock = mockApi({
      'GET /me': { status: 200, body: { data: admin({ roles: ['finance'], permissions: ['dashboard.view', 'ledger.view'] }) } },
      'GET /admin/dashboard': { status: 200, body: { data: summary } },
      'GET /admin/alerts': { status: 200, body: { data: [] } },
    });

    renderApp('/admin');

    expect(await screen.findByText('Aucune alerte : tout est en ordre.')).toBeInTheDocument();
    expect(screen.queryByRole('heading', { name: 'Portefeuille Plop Plop' })).not.toBeInTheDocument();
    expect(fetchMock.mock.calls.some(([u]) => String(u).includes('/admin/merchant-balance'))).toBe(false);
  });
});

describe('supervision et risques', () => {
  it('affiche l\'état des services sans présenter les sauvegardes comme réussies', async () => {
    mockApi({
      'GET /me': { status: 200, body: { data: admin({ roles: ['super_admin'], permissions: ['dashboard.view', 'settings.view'] }) } },
      'GET /admin/alerts': { status: 200, body: { data: [] } },
      'GET /admin/system': {
        status: 200,
        body: {
          data: {
            generated_at: '2026-10-29T14:00:00+00:00',
            scheduler: { running: false, last_heartbeat: null },
            sports_provider: {
              provider: 'theodds',
              budget_enabled: true,
              credits: { remaining: 24, used: 476, monthly: 500, reserve: 25, source: 'fournisseur', next_reset: '2026-11-01' },
              sync_cron: '0 */6 * * *',
              last_call_at: '2026-10-26T21:00:00+00:00',
              last_event_sync_at: '2026-10-26T21:00:04+00:00',
              competitions: [{ key: 'soccer_epl', name: 'Premier League', last_synced_at: '2026-10-26T21:00:00+00:00' }],
              recent_failures: [],
            },
            queue: { connection: 'redis', failed_24h: 0, recent_failures: [] },
            payments: { integrated: false, providers: [] },
            backups: { tracked: false },
          },
        },
      },
    });

    renderApp('/admin/system');

    expect(await screen.findByRole('heading', { name: 'Supervision technique' })).toBeInTheDocument();
    expect(await screen.findByText('Arrêté')).toBeInTheDocument();
    expect(screen.getByText('En panne')).toBeInTheDocument();
    expect(screen.getByText('Non suivies ici')).toBeInTheDocument();
    expect(screen.getByText('Premier League')).toBeInTheDocument();
  });

  it('montre le pire cas d\'un match et le détail par issue', async () => {
    mockApi({
      'GET /me': { status: 200, body: { data: admin() } },
      'GET /admin/alerts': { status: 200, body: { data: [] } },
      'GET /admin/risk/exposure': {
        status: 200,
        body: {
          data: {
            currency: 'HTG',
            total_events: 1,
            events: [{
              event_id: '5',
              name: 'Everton – Chelsea',
              starts_at: '2026-10-30T19:00:00+00:00',
              single_tickets: 2,
              single_stakes_minor: 150_00,
              worst_case_minor: 55_00,
              markets: [{
                market_key: 'h2h',
                line: null,
                stakes_minor: 150_00,
                worst_case_minor: 55_00,
                selections: [
                  { selection_id: '1', name: 'Everton', tickets: 1, stakes_minor: 100_00, potential_payout_minor: 205_00 },
                  { selection_id: '2', name: 'Chelsea', tickets: 1, stakes_minor: 50_00, potential_payout_minor: 170_00 },
                ],
              }],
              multiple_tickets: 1,
              multiple_potential_payout_minor: 900_00,
            }],
          },
        },
      },
    });

    renderApp('/admin/risk');

    const row = await screen.findByRole('button', { name: /Everton – Chelsea/ });
    expect(within(row).getByText(/-55,00/)).toBeInTheDocument();
    await userEvent.click(row);
    expect(screen.getByRole('table', { name: /Résultat du match/ })).toBeInTheDocument();
    expect(screen.getByText(/non comptés dans le pire cas/)).toBeInTheDocument();
  });
});
