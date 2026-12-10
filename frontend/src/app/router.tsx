import { lazy, Suspense, type ComponentType, type ReactNode } from 'react';
import { createBrowserRouter, Navigate } from 'react-router-dom';
import { PublicLayout } from './layouts/PublicLayout';
import { HomePage } from '../features/catalogue/pages/HomePage';
import { SportsPage } from '../features/catalogue/pages/SportsPage';
import { VirtualGate } from '../features/virtual/components/VirtualGate';
import { RequireAuth } from '../features/auth/components/RequireAuth';
import { AccountLayout } from '../features/account/AccountLayout';
import { ADMIN_SECTIONS } from '../admin/navigation';
import { NotFoundPage } from '../features/legal/pages/NotFoundPage';
import { Spinner } from '../shared/components/Spinner';
import { RouteError } from './RouteError';
import { ScrollRoot } from './ScrollManager';
import { SITE_MODE, type SiteMode } from './site';
import { importOrReload } from './staleAssets';

/**
 * Écran chargé à la demande (V2-E05, site léger) : l'administration est dans des fichiers à part, que le joueur ne
 * télécharge jamais. Si le fichier a été effacé par un déploiement, la page se recharge sur la nouvelle version.
 */
// eslint-disable-next-line @typescript-eslint/no-explicit-any -- n'importe quel composant exporté par le module
function lazyPage<K extends string, M extends Record<K, ComponentType<any>>>(load: () => Promise<M>, name: K) {
  return lazy(async () => ({ default: (await importOrReload(load))[name] as M[K] }));
}

/** Pages joueur moins visitées, chargées à la demande (V2-E05) : le premier chargement reste léger. */
const TermsPage = lazyPage(() => import('../features/legal/pages/TermsPage'), 'TermsPage');
const BettingRulesPage = lazyPage(() => import('../features/legal/pages/BettingRulesPage'), 'BettingRulesPage');
const PrivacyPage = lazyPage(() => import('../features/legal/pages/PrivacyPage'), 'PrivacyPage');
const ResponsibleGamingPage = lazyPage(() => import('../features/legal/pages/ResponsibleGamingPage'), 'ResponsibleGamingPage');
const SelfExclusionDonePage = lazyPage(() => import('../features/responsible/pages/SelfExclusionDonePage'), 'SelfExclusionDonePage');
const VirtualGamesPage = lazyPage(() => import('../features/virtual/pages/VirtualGamesPage'), 'VirtualGamesPage');
const VirtualEventPage = lazyPage(() => import('../features/virtual/pages/VirtualEventPage'), 'VirtualEventPage');
const LotteryPage = lazyPage(() => import('../features/lottery/pages/LotteryPage'), 'LotteryPage');
const LoyaltyPage = lazyPage(() => import('../features/rewards/pages/LoyaltyPage'), 'LoyaltyPage');
const ReferralPage = lazyPage(() => import('../features/rewards/pages/ReferralPage'), 'ReferralPage');
const KycPage = lazyPage(() => import('../features/kyc/pages/KycPage'), 'KycPage');
const DevicesPage = lazyPage(() => import('../features/auth/pages/DevicesPage'), 'DevicesPage');
const ResponsibleSettingsPage = lazyPage(() => import('../features/responsible/pages/ResponsibleSettingsPage'), 'ResponsibleSettingsPage');
const SpendingHistoryPage = lazyPage(() => import('../features/responsible/pages/SpendingHistoryPage'), 'SpendingHistoryPage');
const TransactionsPage = lazyPage(() => import('../features/wallet/pages/TransactionsPage'), 'TransactionsPage');
const CouponsPage = lazyPage(() => import('../features/betting/pages/CouponsPage'), 'CouponsPage');
const ForgotPasswordPage = lazyPage(() => import('../features/auth/pages/ForgotPasswordPage'), 'ForgotPasswordPage');
const ResetPasswordPage = lazyPage(() => import('../features/auth/pages/ResetPasswordPage'), 'ResetPasswordPage');
const MessagesPage = lazyPage(() => import('../features/account/ComingSoonPage'), 'MessagesPage');

// Pages hors de l'accueil (page d'un match, Mes paris, Solde, compte, connexion), aussi à la demande.
const MatchPage = lazyPage(() => import('../features/catalogue/pages/MatchPage'), 'MatchPage');
const MyBetsPage = lazyPage(() => import('../features/betting/pages/MyBetsPage'), 'MyBetsPage');
const WalletPage = lazyPage(() => import('../features/wallet/pages/WalletPage'), 'WalletPage');
const AccountPage = lazyPage(() => import('../features/auth/pages/AccountPage'), 'AccountPage');
const LoginPage = lazyPage(() => import('../features/auth/pages/LoginPage'), 'LoginPage');
const RegisterPage = lazyPage(() => import('../features/auth/pages/RegisterPage'), 'RegisterPage');

const pageLoading = <div className="table-state"><Spinner /></div>;
const page = (element: ReactNode) => <Suspense fallback={pageLoading}>{element}</Suspense>;

const adminLoading = <div className="table-state"><Spinner label="Chargement…" /></div>;

// Contrôle des permissions (et écran de configuration MFA, avec sa bibliothèque de QR code) : à la demande aussi.
const RequirePermission = lazyPage(() => import('../admin/components/RequireAdmin'), 'RequirePermission');
const AdminLayout = lazyPage(() => import('./layouts/AdminLayout'), 'AdminLayout');
const KycQueuePage = lazyPage(() => import('../admin/pages/KycQueuePage'), 'KycQueuePage');
const KycSubmissionPage = lazyPage(() => import('../admin/pages/KycSubmissionPage'), 'KycSubmissionPage');
const AmlAlertDetailPage = lazyPage(() => import('../admin/pages/AmlAlertDetailPage'), 'AmlAlertDetailPage');
const AmlAlertsPage = lazyPage(() => import('../admin/pages/AmlAlertsPage'), 'AmlAlertsPage');
const PaymentDetailPage = lazyPage(() => import('../admin/pages/PaymentDetailPage'), 'PaymentDetailPage');
const PaymentsPage = lazyPage(() => import('../admin/pages/PaymentsPage'), 'PaymentsPage');
const AdminHomePage = lazyPage(() => import('../admin/pages/AdminHomePage'), 'AdminHomePage');
const AuditPage = lazyPage(() => import('../admin/pages/AuditPage'), 'AuditPage');
const CorrectionDetailPage = lazyPage(() => import('../admin/pages/CorrectionDetailPage'), 'CorrectionDetailPage');
const EventDetailPage = lazyPage(() => import('../admin/pages/EventDetailPage'), 'EventDetailPage');
const EventsPage = lazyPage(() => import('../admin/pages/EventsPage'), 'EventsPage');
const FinanceCorrectionDetailPage = lazyPage(() => import('../admin/pages/FinanceCorrectionDetailPage'), 'FinanceCorrectionDetailPage');
const FinanceCorrectionsPage = lazyPage(() => import('../admin/pages/FinanceCorrectionsPage'), 'FinanceCorrectionsPage');
const LedgerPage = lazyPage(() => import('../admin/pages/LedgerPage'), 'LedgerPage');
const ReconciliationPage = lazyPage(() => import('../admin/pages/ReconciliationPage'), 'ReconciliationPage');
const SettingsPage = lazyPage(() => import('../admin/pages/SettingsPage'), 'SettingsPage');
const SettlementsPage = lazyPage(() => import('../admin/pages/SettlementsPage'), 'SettlementsPage');
const OddsOverridesPage = lazyPage(() => import('../admin/pages/OddsOverridesPage'), 'OddsOverridesPage');
const OddsOverrideDetailPage = lazyPage(() => import('../admin/pages/OddsOverrideDetailPage'), 'OddsOverrideDetailPage');
const UserDetailPage = lazyPage(() => import('../admin/pages/UserDetailPage'), 'UserDetailPage');
const TicketDetailPage = lazyPage(() => import('../admin/pages/TicketDetailPage'), 'TicketDetailPage');
const TicketsPage = lazyPage(() => import('../admin/pages/TicketsPage'), 'TicketsPage');
const RiskPage = lazyPage(() => import('../admin/pages/RiskPage'), 'RiskPage');
const SystemPage = lazyPage(() => import('../admin/pages/SystemPage'), 'SystemPage');
const UsersPage = lazyPage(() => import('../admin/pages/UsersPage'), 'UsersPage');
// Points de vente, Super Admin (V2-H20, D-22).
const PosOutletsPage = lazyPage(() => import('../admin/pos/PosOutletsPage'), 'PosOutletsPage');
const PosOutletPage = lazyPage(() => import('../admin/pos/PosOutletPage'), 'PosOutletPage');
const PosSessionsPage = lazyPage(() => import('../admin/pos/PosSessionsPage'), 'PosSessionsPage');
const PosSessionPage = lazyPage(() => import('../admin/pos/PosSessionsPage'), 'PosSessionPage');
const PosOperationsPage = lazyPage(() => import('../admin/pos/PosOperationsPage'), 'PosOperationsPage');
const PosStatisticsPage = lazyPage(() => import('../admin/pos/PosStatisticsPage'), 'PosStatisticsPage');
const PosAlertsPage = lazyPage(() => import('../admin/pos/PosAlertsPage'), 'PosAlertsPage');
const PosAccountsPage = lazyPage(() => import('../admin/pos/PosAccountsPage'), 'PosAccountsPage');
const PosAccountPage = lazyPage(() => import('../admin/pos/PosAccountsPage'), 'PosAccountPage');
const PosSettingsPage = lazyPage(() => import('../admin/pos/PosSettingsPage'), 'PosSettingsPage');

/** Écran d'une section admin, protégé par la permission déclarée dans admin/navigation.ts. */
function section(path: string, element: ReactNode, sectionPath = path.split('/')[0]) {
  const permissions = ADMIN_SECTIONS.find((s) => s.to === `/admin${sectionPath ? `/${sectionPath}` : ''}`)?.permissions ?? [];
  return { ...(path ? { path } : { index: true }), element: <Suspense fallback={adminLoading}><RequirePermission permissions={permissions}>{element}</RequirePermission></Suspense> };
}

/** Site des joueurs : catalogue, paris, espace joueur. */
const playerRoutes = [
  {
    element: <PublicLayout />,
    errorElement: <RouteError />,
    children: [
      { index: true, element: <HomePage /> },
      { path: 'sports', element: <SportsPage /> },
      { path: 'events/:id', element: page(<MatchPage />) },
      { path: 'borlette', element: page(<LotteryPage />) },
      // Jeux virtuels (V2-D08) : « page introuvable » tant que VITE_VIRTUAL_GAMES n'est pas activée (D-11).
      { path: 'jeux-virtuels', element: <VirtualGate>{page(<VirtualGamesPage />)}</VirtualGate> },
      { path: 'jeux-virtuels/:id', element: <VirtualGate>{page(<VirtualEventPage />)}</VirtualGate> },
      { path: 'login', element: page(<LoginPage />) },
      { path: 'register', element: page(<RegisterPage />) },
      { path: 'forgot-password', element: page(<ForgotPasswordPage />) },
      { path: 'reset-password', element: page(<ResetPasswordPage />) },
      // Pages d'information (V2-E01), liées depuis le pied de page et l'inscription.
      { path: 'conditions', element: page(<TermsPage />) },
      { path: 'reglement', element: page(<BettingRulesPage />) },
      { path: 'confidentialite', element: page(<PrivacyPage />) },
      { path: 'jeu-responsable', element: page(<ResponsibleGamingPage />) },
      // Après l'auto-exclusion, le joueur est déconnecté : confirmation hors de l'espace joueur.
      { path: 'auto-exclusion', element: page(<SelfExclusionDonePage />) },
      // Espace joueur : menu commun des rubriques, accessible une fois connecté.
      {
        element: <RequireAuth><AccountLayout /></RequireAuth>,
        children: [
          { path: 'wallet', element: page(<WalletPage />) },
          { path: 'bets', element: page(<MyBetsPage />) },
          { path: 'coupons', element: page(<CouponsPage />) },
          { path: 'transactions', element: page(<TransactionsPage />) },
          { path: 'loyalty', element: page(<LoyaltyPage />) },
          { path: 'referral', element: page(<ReferralPage />) },
          { path: 'account', element: page(<AccountPage />) },
          { path: 'verification', element: page(<KycPage />) },
          { path: 'devices', element: page(<DevicesPage />) },
          { path: 'responsible-gaming', element: page(<ResponsibleSettingsPage />) },
          { path: 'responsible-gaming/history', element: page(<SpendingHistoryPage />) },
          { path: 'messages', element: page(<MessagesPage />) },
        ],
      },
      { path: '*', element: <NotFoundPage /> },
    ],
  },
];

// Espace Caissier des points de vente (module PDV, V2-H22) : sur le site des joueurs, jamais sur celui de l'administration.
const PosLayout = lazyPage(() => import('../features/pos/components/PosLayout'), 'PosLayout');
const PosLoginPage = lazyPage(() => import('../features/pos/pages/PosLoginPage'), 'PosLoginPage');
const PosHomePage = lazyPage(() => import('../features/pos/pages/PosHomePage'), 'PosHomePage');
const PosRegisterPage = lazyPage(() => import('../features/pos/pages/PosRegisterPage'), 'PosRegisterPage');
const PosDepositPage = lazyPage(() => import('../features/pos/pages/PosDepositPage'), 'PosDepositPage');
const PosWithdrawalPage = lazyPage(() => import('../features/pos/pages/PosWithdrawalPage'), 'PosWithdrawalPage');
const PosManageLayout = lazyPage(() => import('../features/pos/admin/PosManageLayout'), 'PosManageLayout');
const PosManageRegistersPage = lazyPage(() => import('../features/pos/admin/PosManageRegistersPage'), 'PosManageRegistersPage');
const PosManageStaffPage = lazyPage(() => import('../features/pos/admin/PosManageStaffPage'), 'PosManageStaffPage');
const PosManageSessionsPage = lazyPage(() => import('../features/pos/admin/PosManageSessionsPage'), 'PosManageSessionsPage');
const PosManageSessionPage = lazyPage(() => import('../features/pos/admin/PosManageSessionsPage'), 'PosManageSessionPage');
const PosManageOperationsPage = lazyPage(() => import('../features/pos/admin/PosManageOperationsPage'), 'PosManageOperationsPage');
const PosManageAuditPage = lazyPage(() => import('../features/pos/admin/PosManageAuditPage'), 'PosManageAuditPage');
const PosManageAlertsPage = lazyPage(() => import('../features/pos/admin/PosManageAlertsPage'), 'PosManageAlertsPage');
const PosManageStatsPage = lazyPage(() => import('../features/pos/admin/PosManageStatsPage'), 'PosManageStatsPage');
const posRoutes = [
  { path: 'pos/login', element: page(<PosLoginPage />), errorElement: <RouteError /> },
  {
    path: 'pos',
    element: page(<PosLayout />),
    errorElement: <RouteError />,
    children: [
      { index: true, element: page(<PosHomePage />) },
      { path: 'outlets/:outletId/registers/:registerId', element: page(<PosRegisterPage />) },
      { path: 'outlets/:outletId/registers/:registerId/deposit', element: page(<PosDepositPage />) },
      { path: 'outlets/:outletId/registers/:registerId/withdrawal', element: page(<PosWithdrawalPage />) },
      {
        path: 'outlets/:outletId/manage',
        element: page(<PosManageLayout />),
        children: [
          { index: true, element: page(<PosManageRegistersPage />) },
          { path: 'staff', element: page(<PosManageStaffPage />) },
          { path: 'sessions', element: page(<PosManageSessionsPage />) },
          { path: 'sessions/:sessionId', element: page(<PosManageSessionPage />) },
          { path: 'operations', element: page(<PosManageOperationsPage />) },
          { path: 'audit', element: page(<PosManageAuditPage />) },
          { path: 'alerts', element: page(<PosManageAlertsPage />) },
          { path: 'statistics', element: page(<PosManageStatsPage />) },
        ],
      },
    ],
  },
];

/** Administration (connexion de l'équipe et écrans /admin). */
const adminRoutes = [
  // Connexion de l'équipe : hors AdminLayout (qui exige déjà une session admin).
  { path: 'admin/login', element: <div className="admin-login">{page(<LoginPage admin />)}</div>, errorElement: <RouteError /> },
  {
    path: 'admin',
    element: <Suspense fallback={adminLoading}><AdminLayout /></Suspense>,
    errorElement: <RouteError />,
    children: [
      section('', <AdminHomePage />),
      section('events', <EventsPage />),
      section('events/:id', <EventDetailPage />),
      section('odds', <OddsOverridesPage />),
      section('odds/:id', <OddsOverrideDetailPage />),
      section('settlements', <SettlementsPage />),
      section('settlements/:id', <CorrectionDetailPage />),
      section('users', <UsersPage />),
      section('users/:id', <UserDetailPage />),
      section('kyc', <KycQueuePage />),
      section('kyc/:id', <KycSubmissionPage />),
      section('aml', <AmlAlertsPage />),
      section('aml/:id', <AmlAlertDetailPage />),
      section('payments', <PaymentsPage />),
      section('payments/:id', <PaymentDetailPage />),
      section('tickets', <TicketsPage />),
      section('tickets/:id', <TicketDetailPage />),
      section('risk', <RiskPage />),
      section('finance', <LedgerPage />),
      section('finance/reconciliation', <ReconciliationPage />),
      section('finance/corrections', <FinanceCorrectionsPage />),
      section('finance/corrections/:id', <FinanceCorrectionDetailPage />),
      section('system', <SystemPage />),
      section('settings', <SettingsPage />),
      section('pos', <PosOutletsPage />),
      section('pos/outlets/:id', <PosOutletPage />),
      section('pos/sessions', <PosSessionsPage />),
      section('pos/sessions/:id', <PosSessionPage />),
      section('pos/operations', <PosOperationsPage />),
      section('pos/statistics', <PosStatisticsPage />),
      section('pos/alerts', <PosAlertsPage />),
      section('pos/accounts', <PosAccountsPage />),
      section('pos/accounts/:id', <PosAccountPage />),
      section('pos/settings', <PosSettingsPage />),
      section('audit', <AuditPage />),
    ],
  },
];

/**
 * Routes du site selon son nom (app/site.ts) : sur le sous-domaine de l'administration, seule l'administration (toute
 * autre adresse mène à /admin) ; sur le site des joueurs, plus d'administration (« page introuvable ») ; sans
 * sous-domaine configuré, les deux.
 */
export function routesFor(mode: SiteMode) {
  if (mode === 'admin') return [...adminRoutes, { path: '*', element: <Navigate to="/admin" replace /> }];
  // Espace Caissier groupé avec le site des joueurs (même nom de domaine), sous une route sans chemin.
  const playerSite = [{ children: [...posRoutes, ...playerRoutes] }];
  if (mode === 'players') return playerSite;
  return [...playerSite, ...adminRoutes];
}

// Racine commune : position de défilement gérée par le site (ScrollManager), en haut à chaque nouvelle page.
export const routes = [{ element: <ScrollRoot />, children: routesFor(SITE_MODE) }];

// basename = sous-dossier de publication (ex. XAMPP : /dashboard/…/frontend/dist), "/" sinon.
export const router = createBrowserRouter(routes, { basename: import.meta.env.BASE_URL.replace(/\/$/, '') || '/' });
