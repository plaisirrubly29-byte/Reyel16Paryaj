import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '../../shared/api/client';

export type DailyPoint = { date: string; value: number };

export type PeriodPreset = 'today' | 'yesterday' | '7d' | '30d' | 'month' | 'last_month' | 'custom';
export type PeriodQuery = { period: PeriodPreset; from?: string; to?: string };

/** GET /admin/dashboard : chaque section n'est présente que si le rôle peut la consulter. */
export type DashboardSummary = {
  generated_at: string;
  currency: string;
  period: { preset: PeriodPreset; from: string; to: string; days: number; timezone: string };
  users?: {
    total: number;
    active: number;
    suspended: number;
    excluded: number;
    new_today: number;
    new_in_period: number;
    /** V2-F05 : joueurs qui ont misé dans la période (paris ou borlette). Absent d'une API plus ancienne. */
    active_players?: number;
    registrations: DailyPoint[];
  };
  betting?: {
    tickets_placed: number;
    stakes_minor: number;
    tickets_settled: number;
    payouts_minor: number;
    refunds_minor: number;
    pending_count: number;
    pending_exposure_minor: number;
    status_breakdown: { status: 'pending' | 'won' | 'lost' | 'void'; count: number }[];
    stakes_by_sport: { sport: string; name: string; tickets: number; stakes_minor: number }[];
    tickets: DailyPoint[];
    stakes_daily_minor: DailyPoint[];
    /** V2-F05 : borlette (fiches vendues, gains des fiches réglées). */
    lottery?: { tickets_sold: number; stakes_minor: number; tickets_settled: number; payouts_minor: number };
  };
  finance?: {
    settled_stakes_minor: number;
    payouts_minor: number;
    gross_gaming_revenue_minor: number;
    pending_corrections: number;
    payments_available: boolean;
    withdrawals_available?: boolean;
    /** V2-F05 : jeu d'après le ledger (argent entré et sorti dans la période), paris et borlette. */
    ledger?: {
      stakes_minor: number;
      returns_minor: number;
      gross_gaming_revenue_minor: number;
      by_product: { product: 'sports' | 'lottery'; stakes_minor: number; returns_minor: number; gross_gaming_revenue_minor: number }[];
    };
    /** V2-F05 : dépôts et retraits d'après le ledger (prestataire et saisies manuelles, crédits fictifs exclus). */
    payments?: {
      deposits_count: number;
      deposits_minor: number;
      depositors: number;
      first_deposits: number;
      withdrawals_count: number;
      withdrawals_minor: number;
      net_deposits_minor: number;
      pending_withdrawals_count: number;
      pending_withdrawals_minor: number;
      deposits_daily_minor: DailyPoint[];
    };
  };
  catalogue?: { events_live: number; events_scheduled: number; events_next_24h: number; markets_open: number; markets_suspended: number };
};

/** GET /admin/merchant-balance : portefeuille marchand (Plop Plop) d'où partent les retraits, Super Admin seulement. */
export type MerchantBalance = {
  provider: string | null;
  provider_label: string | null;
  /** ok : solde lu ; unavailable : prestataire injoignable ou identifiants refusés ; not_configured : aucun prestataire de retrait. */
  status: 'ok' | 'unavailable' | 'not_configured';
  withdrawals_enabled: boolean;
  currency: string;
  available_minor: number | null;
  /** Solde total du compte marchand (peut dépasser le disponible pour les retraits). */
  total_minor: number | null;
  checked_at: string | null;
  pending_withdrawals_count: number;
  pending_withdrawals_minor: number;
  /** Retraits effectués : saisis par le Super Admin et versés par le prestataire (hors retraits en file). */
  withdrawals_total_minor: number;
  players_balance_minor: number;
  covers_pending_withdrawals: boolean | null;
  covers_players_balance: boolean | null;
  /** Motif précis de l'échec de lecture (statut HTTP, code et message de Plop Plop). */
  error: string | null;
  /** Dernier essai de versement d'un retrait resté en file, avec son motif. */
  last_payout_issue: { reason: string; at: string | null } | null;
};

export type AdminAlert = {
  key: string;
  severity: 'critical' | 'warning' | 'info';
  category: string;
  title: string;
  detail: string;
  link: string | null;
};

export type AuditEntry = {
  id: string;
  action: string;
  actor: { id: string; email: string | null } | null;
  subject: { type: string; id: string } | null;
  reason: string | null;
  created_at: string;
};

export function useDashboard(period: PeriodQuery) {
  return useQuery<DashboardSummary>({
    queryKey: ['admin', 'dashboard', period],
    queryFn: ({ signal }) => api<{ data: DashboardSummary }>('/admin/dashboard', { signal, query: period }).then((r) => r.data),
    placeholderData: keepPreviousData,
    // Indicateurs « vivants » : rafraîchis toutes les minutes tant que la page est ouverte.
    refetchInterval: 60_000,
  });
}

/** Points d'attention : partagés par la barre du haut (cloche) et la vue d'ensemble. */
export function useAlerts() {
  return useQuery<AdminAlert[]>({
    queryKey: ['admin', 'alerts'],
    queryFn: ({ signal }) => api<{ data: AdminAlert[] }>('/admin/alerts', { signal }).then((r) => r.data),
    refetchInterval: 60_000,
  });
}

/** Solde marchand : lu chez le prestataire (gardé une minute côté serveur) ; refresh() force une nouvelle lecture. */
export function useMerchantBalance(enabled: boolean) {
  const queryClient = useQueryClient();
  const query = useQuery<MerchantBalance>({
    queryKey: ['admin', 'merchant-balance'],
    queryFn: ({ signal }) => api<{ data: MerchantBalance }>('/admin/merchant-balance', { signal }).then((r) => r.data),
    enabled,
    refetchInterval: 60_000,
  });
  const refresh = useMutation({
    mutationFn: () => api<{ data: MerchantBalance }>('/admin/merchant-balance', { query: { refresh: 1 } }).then((r) => r.data),
    onSuccess: (data) => queryClient.setQueryData(['admin', 'merchant-balance'], data),
  });

  return { ...query, refresh };
}
