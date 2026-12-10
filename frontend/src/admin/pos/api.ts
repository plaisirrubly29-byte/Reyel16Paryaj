import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api, downloadFile, type Envelope, type Paginated } from '../../shared/api/client';
import type { PosOperation } from '../../features/pos/api/pos';
import type { OutletAlerts, PosStatPeriod, PosStatTotals } from '../../features/pos/admin/api';
import { POLL } from '../../features/pos/api/pos';
import type { PeriodQuery } from '../api/dashboard';

/**
 * Points de vente vus par le Super Admin (V2-H20, D-22) : API /admin/pos des tâches V2-H05 à V2-H09.
 * Lecture avec pos.view (Super Admin, Conformité, Risk & Fraud), actions avec pos.manage (Super Admin). L'API vérifie
 * tout elle-même (permission, MFA, motif, idempotence, audit) : ces écrans ne sont qu'un confort d'affichage.
 */
export type OutletStatus = 'inactive' | 'active' | 'suspended' | 'closed';
export type FinancialOperation = Exclude<PosOperation, 'view'>;

export type AdminPosOutlet = {
  id: string;
  code: string;
  name: string;
  address: string | null;
  status: OutletStatus;
  currency: string;
  admin: { id: string; name: string } | null;
  registers_count?: number;
  cashiers_count?: number;
  activated_at: string | null;
  created_at: string | null;
};

export type AdminPosRegister = {
  id: string;
  code: string;
  name: string;
  status: 'active' | 'inactive';
  print_profile: string;
  assignments?: { user: { id: string; name: string | null }; operations: PosOperation[] }[];
  created_at: string | null;
};

export type AdminPosBlock = {
  id: string;
  register_id: string;
  scope: 'register' | 'operation';
  operation: FinancialOperation | null;
  status: 'active' | 'lifted';
  reason: string;
  blocked_by: { id: string; name: string | null };
  blocked_at: string;
  lifted_by: { id: string; name: string | null } | null;
  lifted_at: string | null;
  lift_reason: string | null;
};

export type AdminPosSession = {
  id: string;
  outlet_id: string;
  register: { id: string; code: string | null };
  cashier: { id: string; name: string | null };
  status: 'open' | 'closed';
  currency: string;
  opened_at: string;
  opening_float_minor: number;
  previous_counted_minor: number | null;
  opening_difference_minor: number | null;
  opening_alert: boolean;
  closed_at: string | null;
  closed_by: { id: string; name: string | null } | null;
  counted_minor: number | null;
  expected_minor: number | null;
  difference_minor: number | null;
  tolerance_minor: number | null;
  close_alert: boolean;
  forced: boolean;
  close_reason: string | null;
  /** Sa propre session ouverte (Admin PDV qui tient une caisse) : solde et mouvements masqués, comptage à l'aveugle. */
  balance_hidden?: boolean;
  balance_minor?: number;
  movements?: { id: string; type: string; amount_minor: number; currency: string; reference: string | null; created_by: string; created_at: string }[];
};

/** Compte Admin PDV ou caissier (V2-H05-2). */
export type AdminPosAccount = {
  id: string;
  type: 'pos_admin' | 'cashier';
  name: string;
  phone: string;
  email: string;
  status: string;
  mfa_enabled: boolean;
  outlet: { id: string; code: string; name: string } | null;
  staff_status: 'active' | 'disabled' | null;
  outlets: { id: string; code: string; name: string }[];
  created_at: string | null;
};

export const OUTLET_STATUSES: OutletStatus[] = ['inactive', 'active', 'suspended', 'closed'];

export const OUTLET_STATUS_LABELS: Record<OutletStatus, string> = {
  inactive: 'Pas encore ouvert',
  active: 'Ouvert',
  suspended: 'Suspendu',
  closed: 'Fermé définitivement',
};

/** Couleur du badge, avec les classes existantes de l'administration. */
export const OUTLET_STATUS_TONES: Record<OutletStatus, string> = {
  inactive: 'status-suspended',
  active: 'status-active',
  suspended: 'status-suspended',
  closed: 'status-closed',
};

/** Changements permis (OutletStatus::canBecome côté serveur, qui reste seul juge). */
export const OUTLET_TRANSITIONS: Record<OutletStatus, OutletStatus[]> = {
  inactive: ['active', 'closed'],
  active: ['suspended', 'closed'],
  suspended: ['active', 'closed'],
  closed: [],
};

export const FINANCIAL_OPERATIONS: FinancialOperation[] = ['deposit', 'withdrawal', 'bet', 'payout', 'cancel'];

/** Éléments manquants d'un PDV pas prêt (erreur outlet_not_ready, détail `missing`). */
export const MISSING_LABELS: Record<string, string> = {
  admin: 'un Admin PDV',
  cashier: 'au moins un caissier actif',
  register: 'une caisse active attribuée à un caissier (créée par l’Admin PDV)',
};

/** Montant saisi en gourdes (« 1500 » ou « 1500.50 ») → unité mineure ; null si invalide. Zéro accepté. */
export function parseGourdes(value: string): number | null {
  const v = value.trim().replace(',', '.');
  if (!/^\d+(\.\d{1,2})?$/.test(v)) return null;
  const [int = '0', frac = ''] = v.split('.');
  return Number(int) * 100 + Number(frac.padEnd(2, '0'));
}

const KEY = ['admin', 'pos'] as const;

export function usePosOutlets(filters: { status?: OutletStatus; q?: string; page: number }) {
  return useQuery({
    queryKey: [...KEY, 'outlets', filters],
    queryFn: ({ signal }) => api<Paginated<AdminPosOutlet>>('/admin/pos/outlets', {
      signal, query: { status: filters.status, q: filters.q, page: filters.page, per_page: 25 },
    }),
    placeholderData: keepPreviousData,
  });
}

/** Tous les PDV d'un coup (listes déroulantes des filtres) : 100 au plus, largement assez en v1. */
export function useAllPosOutlets(enabled = true) {
  return useQuery({
    queryKey: [...KEY, 'outlets', 'all'],
    queryFn: async ({ signal }) => (await api<Paginated<AdminPosOutlet>>('/admin/pos/outlets', { signal, query: { per_page: 100 } })).data,
    enabled,
    staleTime: 60_000,
  });
}

export function usePosOutlet(id: string) {
  return useQuery({
    queryKey: [...KEY, 'outlet', id],
    queryFn: async ({ signal }) => (await api<Envelope<AdminPosOutlet>>(`/admin/pos/outlets/${encodeURIComponent(id)}`, { signal })).data,
  });
}

export function usePosRegisters(outletId: string) {
  return useQuery({
    queryKey: [...KEY, 'outlet', outletId, 'registers'],
    queryFn: async ({ signal }) => (await api<Envelope<AdminPosRegister[]>>(`/admin/pos/outlets/${encodeURIComponent(outletId)}/registers`, { signal })).data,
  });
}

export function usePosBlocks(outletId: string, registerId: string) {
  return useQuery({
    queryKey: [...KEY, 'outlet', outletId, 'blocks', registerId],
    queryFn: async ({ signal }) => (await api<Envelope<AdminPosBlock[]>>(
      `/admin/pos/outlets/${encodeURIComponent(outletId)}/registers/${encodeURIComponent(registerId)}/blocks`, { signal },
    )).data,
  });
}

export function usePosAccounts(filters: { type?: 'pos_admin' | 'cashier'; outletId?: string; q?: string; page?: number }, enabled = true) {
  return useQuery({
    queryKey: [...KEY, 'accounts', filters],
    queryFn: ({ signal }) => api<Paginated<AdminPosAccount>>('/admin/pos/accounts', {
      signal, query: { type: filters.type, outlet_id: filters.outletId, q: filters.q, page: filters.page, per_page: filters.page ? 25 : 100 },
    }),
    enabled,
    placeholderData: keepPreviousData,
  });
}

export type SessionFilters = { outletId?: string; status?: 'open' | 'closed'; alert?: boolean; page: number };

export function usePosSessions(filters: SessionFilters) {
  return useQuery({
    queryKey: [...KEY, 'sessions', filters],
    queryFn: ({ signal }) => api<Paginated<AdminPosSession>>('/admin/pos/sessions', {
      signal,
      query: { outlet_id: filters.outletId, status: filters.status, alert: filters.alert ? 1 : undefined, page: filters.page, per_page: 25 },
    }),
    placeholderData: keepPreviousData,
  });
}

export function usePosSession(id: string) {
  return useQuery({
    queryKey: [...KEY, 'session', id],
    queryFn: async ({ signal }) => (await api<Envelope<AdminPosSession>>(`/admin/pos/sessions/${encodeURIComponent(id)}`, { signal })).data,
  });
}

export function usePosAccount(id: string) {
  return useQuery({
    queryKey: [...KEY, 'account', id],
    queryFn: async ({ signal }) => (await api<Envelope<AdminPosAccount>>(`/admin/pos/accounts/${encodeURIComponent(id)}`, { signal })).data,
  });
}

/** Opération au guichet (journal, V2-H20) : opérations réussies seulement ; les refus sont dans l'Audit Log. */
export type AdminPosOperation = {
  id: string;
  reference: string;
  type: FinancialOperation;
  amount_minor: number;
  currency: string;
  outlet: { id: string; code: string | null; name: string | null };
  register: { id: string; code: string | null };
  session_id: string;
  cashier: { id: string; name: string | null };
  acting_as: string;
  created_at: string;
};

export type OperationFilters = { outletId?: string; type?: FinancialOperation; reference?: string; from?: string; to?: string; page: number };

/** Statistiques de tous les PDV (V2-H19, spec § 9), GET /admin/pos/statistics (pos.view). */
export type GlobalPosStatistics = {
  period: PosStatPeriod;
  park: {
    outlets: Record<OutletStatus, number>;
    registers: { active: number; inactive: number; blocked: number };
    cashiers: { active: number; total: number };
  };
  totals: PosStatTotals;
  refused: number;
  discrepancies: number;
  rows: { outlet: { id: string; code: string; name: string; status: OutletStatus }; totals: PosStatTotals; refused: number; discrepancies: number }[];
};

/** Export Excel (.xlsx) des statistiques de tous les PDV (pos.view), même période que l'écran ; tracé par le serveur. */
export function exportPosStatistics(period: PeriodQuery) {
  return downloadFile('/admin/pos/statistics/export', period);
}

export function usePosStatistics(period: PeriodQuery) {
  return useQuery({
    queryKey: [...KEY, 'statistics', period],
    queryFn: async ({ signal }) => (await api<Envelope<GlobalPosStatistics>>('/admin/pos/statistics', { signal, query: period })).data,
    placeholderData: keepPreviousData,
  });
}

/** Alertes de tous les PDV (GET /admin/pos/alerts, pos.view) : lecture seule, sans l'identité des clients. */
export type GlobalPosAlerts = {
  data: { outlet: { id: string; code: string; name: string; status: OutletStatus }; count: number; alerts: OutletAlerts }[];
  meta: { count: number; outlets: number; days: number; stale_session_hours: number };
};

/** Rafraîchie chaque minute (compteur du sous-menu), sans compter comme une activité (?poll=1). */
export function usePosAlertsGlobal() {
  return useQuery({
    queryKey: [...KEY, 'alerts'],
    queryFn: ({ signal }) => api<GlobalPosAlerts>('/admin/pos/alerts', { signal, query: POLL }),
    refetchInterval: 60_000,
  });
}

export function usePosOperations(filters: OperationFilters) {
  return useQuery({
    queryKey: [...KEY, 'operations', filters],
    queryFn: ({ signal }) => api<Paginated<AdminPosOperation>>('/admin/pos/operations', {
      signal,
      query: { outlet_id: filters.outletId, type: filters.type, reference: filters.reference, from: filters.from, to: filters.to, page: filters.page, per_page: 25 },
    }),
    placeholderData: keepPreviousData,
  });
}

/** Paramètre des points de vente (V2-H08) : montant en unité mineure ou entier ; null = non fixé. */
export type PosSettingItem = {
  key: string;
  label: string;
  type: 'money' | 'integer';
  nullable: boolean;
  unset_behaviour: string | null;
  currency: string | null;
  min: number;
  max: number;
  value: number | null;
  default: number | null;
};

export type PosSettingsData = { version: number; updated_at: string | null; updated_by: { id: string; name: string | null } | null; items: PosSettingItem[] };

export type PosSettingVersion = {
  id: string;
  version: number;
  changes: { key: string; label: string; type: 'money' | 'integer' | null; from: number | null; to: number | null }[];
  reason: string;
  created_by: { id: string; name: string | null };
  created_at: string;
};

export function usePosSettings() {
  return useQuery({
    queryKey: [...KEY, 'settings'],
    queryFn: async ({ signal }) => (await api<Envelope<PosSettingsData>>('/admin/pos/settings', { signal })).data,
  });
}

export function usePosSettingVersions(page: number) {
  return useQuery({
    queryKey: [...KEY, 'settings', 'versions', page],
    queryFn: ({ signal }) => api<Paginated<PosSettingVersion>>('/admin/pos/settings/versions', { signal, query: { page, per_page: 10 } }),
    placeholderData: keepPreviousData,
  });
}

/** Toute action relit les données PDV affichées (fiche, listes, caisses, blocages, sessions). */
function useInvalidatePos() {
  const queryClient = useQueryClient();
  return () => queryClient.invalidateQueries({ queryKey: KEY });
}

type Keyed = { idempotencyKey: string };

export function useCreateOutlet() {
  const invalidate = useInvalidatePos();
  return useMutation({
    mutationFn: async ({ name, address, idempotencyKey }: { name: string; address: string } & Keyed) =>
      (await api<Envelope<AdminPosOutlet>>('/admin/pos/outlets', {
        method: 'POST', body: { name, address: address.trim() === '' ? null : address }, idempotencyKey,
      })).data,
    onSuccess: invalidate,
  });
}

export function useUpdateOutlet(id: string) {
  const invalidate = useInvalidatePos();
  return useMutation({
    mutationFn: async ({ name, address, idempotencyKey }: { name: string; address: string } & Keyed) =>
      (await api<Envelope<AdminPosOutlet>>(`/admin/pos/outlets/${encodeURIComponent(id)}`, {
        method: 'PATCH', body: { name, address: address.trim() === '' ? null : address }, idempotencyKey,
      })).data,
    onSuccess: invalidate,
  });
}

export function useOutletStatus(id: string) {
  const invalidate = useInvalidatePos();
  return useMutation({
    mutationFn: async ({ status, reason, idempotencyKey }: { status: OutletStatus; reason: string } & Keyed) =>
      (await api<Envelope<AdminPosOutlet>>(`/admin/pos/outlets/${encodeURIComponent(id)}/status`, {
        method: 'POST', body: { status, reason }, idempotencyKey,
      })).data,
    onSuccess: invalidate,
  });
}

export function useOutletAdmin(id: string) {
  const invalidate = useInvalidatePos();
  return useMutation({
    mutationFn: async ({ adminUserId, reason, idempotencyKey }: { adminUserId: string; reason: string } & Keyed) =>
      (await api<Envelope<AdminPosOutlet>>(`/admin/pos/outlets/${encodeURIComponent(id)}/admin`, {
        method: 'PUT', body: { admin_user_id: Number(adminUserId), reason }, idempotencyKey,
      })).data,
    onSuccess: invalidate,
  });
}

/** Caisse attribuée à l'Admin de ce PDV, par le Super Admin seul (choix K4), avec ses opérations et un motif. */
export function useAssignOutletAdmin(outletId: string, registerId: string) {
  const invalidate = useInvalidatePos();
  const path = `/admin/pos/outlets/${encodeURIComponent(outletId)}/registers/${encodeURIComponent(registerId)}/assignments`;
  return useMutation({
    mutationFn: async ({ userId, operations, reason, remove, idempotencyKey }: { userId: string; operations: PosOperation[]; reason: string; remove: boolean } & Keyed) =>
      (await api<Envelope<AdminPosRegister>>(`${path}/${encodeURIComponent(userId)}`, remove
        ? { method: 'DELETE', body: { reason }, idempotencyKey }
        : { method: 'PUT', body: { operations, reason }, idempotencyKey })).data,
    onSuccess: invalidate,
  });
}

export function useBlockRegister(outletId: string, registerId: string) {
  const invalidate = useInvalidatePos();
  return useMutation({
    mutationFn: async ({ operation, reason, idempotencyKey }: { operation: FinancialOperation | null; reason: string } & Keyed) =>
      (await api<Envelope<AdminPosBlock>>(`/admin/pos/outlets/${encodeURIComponent(outletId)}/registers/${encodeURIComponent(registerId)}/blocks`, {
        method: 'POST', body: { operation, reason }, idempotencyKey,
      })).data,
    onSuccess: invalidate,
  });
}

export function useLiftBlock(outletId: string, registerId: string) {
  const invalidate = useInvalidatePos();
  return useMutation({
    mutationFn: async ({ blockId, reason, idempotencyKey }: { blockId: string; reason: string } & Keyed) =>
      (await api<Envelope<AdminPosBlock>>(
        `/admin/pos/outlets/${encodeURIComponent(outletId)}/registers/${encodeURIComponent(registerId)}/blocks/${encodeURIComponent(blockId)}/lift`,
        { method: 'POST', body: { reason }, idempotencyKey },
      )).data,
    onSuccess: invalidate,
  });
}

export type NewPosAccount = { type: 'pos_admin' | 'cashier'; name: string; phone: string; email: string; outletId: string };

/** Compte Admin PDV ou caissier, créé par le Super Admin seul ; un lien par email sert à choisir le mot de passe (J1). */
export function useCreatePosAccount() {
  const invalidate = useInvalidatePos();
  return useMutation({
    mutationFn: async ({ type, name, phone, email, outletId, idempotencyKey }: NewPosAccount & Keyed) =>
      (await api<Envelope<AdminPosAccount>>('/admin/pos/accounts', {
        method: 'POST',
        body: { type, name, phone, email, ...(type === 'cashier' ? { outlet_id: outletId === '' ? null : Number(outletId) } : {}) },
        idempotencyKey,
      })).data,
    onSuccess: invalidate,
  });
}

export function useTransferCashier(id: string) {
  const invalidate = useInvalidatePos();
  return useMutation({
    mutationFn: async ({ outletId, reason, idempotencyKey }: { outletId: string; reason: string } & Keyed) =>
      (await api<Envelope<AdminPosAccount>>(`/admin/pos/accounts/${encodeURIComponent(id)}/transfer`, {
        method: 'POST', body: { outlet_id: Number(outletId), reason }, idempotencyKey,
      })).data,
    onSuccess: invalidate,
  });
}

export function useCashierStatus(id: string) {
  const invalidate = useInvalidatePos();
  return useMutation({
    mutationFn: async ({ status, reason, idempotencyKey }: { status: 'active' | 'disabled'; reason: string } & Keyed) =>
      (await api<Envelope<AdminPosAccount>>(`/admin/pos/accounts/${encodeURIComponent(id)}/status`, {
        method: 'POST', body: { status, reason }, idempotencyKey,
      })).data,
    onSuccess: invalidate,
  });
}

/** Nouvelle version des paramètres : seulement les valeurs changées, sur la version lue (409 si elle a bougé). */
export function useUpdatePosSettings() {
  const invalidate = useInvalidatePos();
  return useMutation({
    mutationFn: async ({ values, baseVersion, reason, idempotencyKey }: { values: Record<string, number | null>; baseVersion: number; reason: string } & Keyed) =>
      (await api<Envelope<PosSettingsData>>('/admin/pos/settings', {
        method: 'PUT', body: { values, base_version: baseVersion, reason }, idempotencyKey,
      })).data,
    onSuccess: invalidate,
  });
}

export function useForceCloseSession(id: string) {
  const invalidate = useInvalidatePos();
  return useMutation({
    mutationFn: async ({ countedMinor, reason, idempotencyKey }: { countedMinor: number; reason: string } & Keyed) =>
      (await api<Envelope<AdminPosSession>>(`/admin/pos/sessions/${encodeURIComponent(id)}/force-close`, {
        method: 'POST', body: { counted_minor: countedMinor, reason }, idempotencyKey,
      })).data,
    onSuccess: invalidate,
  });
}
