import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api, downloadFile, type Envelope, type Paginated } from '../../../shared/api/client';
import type { PeriodQuery } from '../../../admin/api/dashboard';
import type { AdminPosOperation, AdminPosSession, FinancialOperation } from '../../../admin/pos/api';
import { POLL, type PosOperation } from '../api/pos';

/**
 * API de l'espace Admin PDV (V2-H21, endpoints V2-H06 et V2-H07). Le PDV et les droits sont lus côté serveur
 * (ResolvePosOutlet, Admin de ce PDV seulement) : un autre identifiant dans l'URL ne donne accès à rien (403 ou 404).
 */

export type PrintProfile = 'desktop_80' | 'h10_58' | 'a4';

export const PRINT_PROFILES: PrintProfile[] = ['desktop_80', 'h10_58', 'a4'];

export const PRINT_PROFILE_LABELS: Record<PrintProfile, string> = {
  desktop_80: 'Imprimante de bureau 80 mm',
  h10_58: 'Terminal H10 (58 mm)',
  a4: 'Page A4',
};

/** Toutes les opérations, dans l'ordre d'affichage. */
export const ALL_OPERATIONS: PosOperation[] = ['deposit', 'withdrawal', 'bet', 'payout', 'cancel', 'view'];

export type OutletRegister = {
  id: string;
  code: string;
  name: string;
  status: 'active' | 'inactive';
  print_profile: PrintProfile;
  assignments: { user: { id: string; name: string | null }; operations: PosOperation[] }[];
  created_at: string | null;
};

/** Caissier rattaché au PDV : ni téléphone ni email (données réservées au Super Admin). */
export type OutletStaffMember = {
  id: string;
  name: string | null;
  status: 'active' | 'disabled';
  register_ids: string[];
};

/** Blocage en cours, sans motif ni auteur (spec § 6). */
export type OutletBlock = {
  id: string;
  register: { id: string; code: string | null };
  scope: 'register' | 'operation';
  operation: PosOperation | null;
  blocked_at: string;
};

const outletPath = (outletId: string) => `/pos/outlets/${outletId}`;
const registersKey = (outletId: string) => ['pos', 'outlets', outletId, 'registers'] as const;
const staffKey = (outletId: string) => ['pos', 'outlets', outletId, 'staff'] as const;
const blocksKey = (outletId: string) => ['pos', 'outlets', outletId, 'blocks'] as const;

/** Alertes de l'Admin du PDV (GET /pos/outlets/{outlet}/alerts, spec § 2.5 et § 8). */
export type OutletAlertRef = { id: string; code: string | null };
export type OutletAlerts = {
  code_locks: {
    id: string; register: OutletAlertRef; locked_by: { id: string; name: string | null }; locked_at: string; until: string; active: boolean;
    unlocked: { at: string; by: string | null } | null;
    /** Indication du serveur : blocage en cours, pas causé par ce compte, limite du jour non atteinte. */
    can_unlock: boolean;
  }[];
  discrepancies: {
    session_id: string; moment: 'opening' | 'closing'; register: OutletAlertRef; cashier: { id: string; name: string | null };
    difference_minor: number; currency: string; at: string;
  }[];
  stale_sessions: { session_id: string; register: OutletAlertRef; cashier: { id: string; name: string | null }; opened_at: string; hours_open: number }[];
  /** Retraits à valider (spec § 2.4) : la fiche que l'Admin compare avant de décider. */
  withdrawal_approvals: {
    id: string; register: OutletAlertRef; requested_by: { id: string; name: string | null }; requested_at: string;
    amount_minor: number; currency: string; expires_at: string | null;
    /** Fiche du client : seulement dans les alertes de l'Admin du PDV, jamais dans la vue de tous les PDV. */
    reference?: string | null;
    customer?: { full_name: string | null; birth_date: string | null }; document?: string | null;
    /** Indication du serveur : pas sa propre demande. */
    can_decide: boolean;
  }[];
};
export type OutletAlertsResponse = { data: OutletAlerts; meta: { count: number; days: number; stale_session_hours: number } };

/** Levée du blocage de la saisie des codes d'une caisse : code MFA courant et motif (décidé le 09/12). */
export function useUnlockWithdrawalCodes(outletId: string) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: async (input: { registerId: string; code: string; reason: string; idempotencyKey: string }) =>
      (await api<Envelope<{ register_id: string; unlocked_at: string }>>(`${outletPath(outletId)}/registers/${input.registerId}/withdrawal-codes/unlock`, {
        method: 'POST', body: { code: input.code, reason: input.reason }, idempotencyKey: input.idempotencyKey,
      })).data,
    onSettled: () => queryClient.invalidateQueries({ queryKey: ['pos', 'outlets', outletId, 'alerts'] }),
  });
}

/** Décision de l'Admin sur un retrait à valider : validation (code MFA + motif) ou refus (motif). */
export function useDecideWithdrawal(outletId: string) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: async (input: { approvalId: string; decision: 'approve' | 'refuse'; code?: string; reason: string; idempotencyKey: string }) =>
      (await api<Envelope<{ id: string; status: string }>>(`${outletPath(outletId)}/withdrawal-approvals/${input.approvalId}/${input.decision}`, {
        method: 'POST',
        body: input.decision === 'approve' ? { code: input.code, reason: input.reason } : { reason: input.reason },
        idempotencyKey: input.idempotencyKey,
      })).data,
    onSettled: () => queryClient.invalidateQueries({ queryKey: ['pos', 'outlets', outletId, 'alerts'] }),
  });
}

/** Rafraîchie chaque minute (compteur de l'onglet), sans compter comme une activité du compte (?poll=1). */
export function useOutletAlerts(outletId: string, enabled = true) {
  return useQuery({
    queryKey: ['pos', 'outlets', outletId, 'alerts'] as const,
    enabled,
    queryFn: ({ signal }) => api<OutletAlertsResponse>(`${outletPath(outletId)}/alerts`, { signal, query: POLL }),
    refetchInterval: 60_000,
  });
}

/** Statistiques (V2-H19, spec § 9) : une entrée par devise et par catégorie, jamais deux devises additionnées. */
export type PosStatCategory = 'deposit' | 'withdrawal' | 'bet' | 'payout' | 'cancel';
export type PosStatTotals = Record<PosStatCategory, { currency: string; count: number; amount_minor: number }[]>;
export type PosStatPeriod = { preset: string; from: string; to: string; days: number; timezone: string };
export type OutletStatistics = {
  period: PosStatPeriod;
  park: { registers: { active: number; inactive: number; blocked: number }; cashiers: { active: number; total: number } };
  totals: PosStatTotals;
  refused: number;
  discrepancies: number;
  rows: { register: { id: string; code: string; name: string; status: string }; totals: PosStatTotals; refused: number; discrepancies: number }[];
};

/** Export Excel (.xlsx) des statistiques du PDV (Admin de ce PDV), même période que l'écran ; tracé par le serveur. */
export function exportOutletStatistics(outletId: string, period: PeriodQuery) {
  return downloadFile(`${outletPath(outletId)}/statistics/export`, period);
}

export function useOutletStatistics(outletId: string, period: PeriodQuery) {
  return useQuery({
    queryKey: ['pos', 'outlets', outletId, 'statistics', period] as const,
    queryFn: async ({ signal }) => (await api<Envelope<OutletStatistics>>(`${outletPath(outletId)}/statistics`, { signal, query: period })).data,
    placeholderData: keepPreviousData,
  });
}

export function useOutletRegisters(outletId: string) {
  return useQuery({
    queryKey: registersKey(outletId),
    queryFn: async ({ signal }) => (await api<Envelope<OutletRegister[]>>(`${outletPath(outletId)}/registers`, { signal })).data,
  });
}

export function useOutletStaff(outletId: string) {
  return useQuery({
    queryKey: staffKey(outletId),
    queryFn: async ({ signal }) => (await api<Envelope<OutletStaffMember[]>>(`${outletPath(outletId)}/staff`, { signal })).data,
  });
}

export function useOutletBlocks(outletId: string) {
  return useQuery({
    queryKey: blocksKey(outletId),
    queryFn: async ({ signal }) => (await api<Envelope<OutletBlock[]>>(`${outletPath(outletId)}/blocks`, { signal, query: POLL })).data,
    // Un blocage posé par le Super Admin doit apparaître sans recharger la page.
    refetchInterval: 60_000,
  });
}

/** Après une modification : caisses, caissiers (leurs caisses) et « mes caisses » de l'accueil. */
function useRefresh(outletId: string) {
  const queryClient = useQueryClient();

  return () => Promise.all([
    queryClient.invalidateQueries({ queryKey: registersKey(outletId) }),
    queryClient.invalidateQueries({ queryKey: staffKey(outletId) }),
    queryClient.invalidateQueries({ queryKey: ['pos', 'outlets', outletId, 'my-registers'] }),
  ]);
}

/** Nouvelle caisse : code donné par le serveur (C1, C2…), créée inactive. */
export function useCreateRegister(outletId: string) {
  const refresh = useRefresh(outletId);

  return useMutation({
    mutationFn: async (input: { name: string; printProfile: PrintProfile; idempotencyKey: string }) =>
      (await api<Envelope<OutletRegister>>(`${outletPath(outletId)}/registers`, {
        method: 'POST', body: { name: input.name, print_profile: input.printProfile }, idempotencyKey: input.idempotencyKey,
      })).data,
    onSuccess: refresh,
  });
}

/** Nom et profil d'impression : seules les valeurs changées partent. */
export function useUpdateRegister(outletId: string, registerId: string) {
  const refresh = useRefresh(outletId);

  return useMutation({
    mutationFn: async (input: { changes: { name?: string; print_profile?: PrintProfile }; idempotencyKey: string }) =>
      (await api<Envelope<OutletRegister>>(`${outletPath(outletId)}/registers/${registerId}`, {
        method: 'PATCH', body: input.changes, idempotencyKey: input.idempotencyKey,
      })).data,
    onSuccess: refresh,
  });
}

export function useRegisterStatus(outletId: string, registerId: string) {
  const refresh = useRefresh(outletId);

  return useMutation({
    mutationFn: async (input: { status: 'active' | 'inactive'; idempotencyKey: string }) =>
      (await api<Envelope<OutletRegister>>(`${outletPath(outletId)}/registers/${registerId}/status`, {
        method: 'POST', body: { status: input.status }, idempotencyKey: input.idempotencyKey,
      })).data,
    onSuccess: refresh,
  });
}

/**
 * Attribution d'un caissier à la caisse : la liste envoyée remplace la précédente (au moins une opération).
 * `operations: null` retire l'attribution (refusé par l'API si le caissier a une session ouverte sur cette caisse).
 */
export function useAssignCashier(outletId: string, registerId: string) {
  const refresh = useRefresh(outletId);

  return useMutation({
    mutationFn: async (input: { userId: string; operations: PosOperation[] | null; idempotencyKey: string }) => {
      const path = `${outletPath(outletId)}/registers/${registerId}/assignments/${input.userId}`;

      return (await api<Envelope<OutletRegister>>(path, input.operations === null
        ? { method: 'DELETE', idempotencyKey: input.idempotencyKey }
        : { method: 'PUT', body: { operations: input.operations }, idempotencyKey: input.idempotencyKey })).data;
    },
    onSuccess: refresh,
  });
}

// ---------------------------------------------------------------- Sessions, opérations, audit (V2-H21, 1re partie b)

/** Même forme que côté Super Admin (PosCashSessionResource) : fiche avec mouvements et solde si ouverte. */
export type OutletSession = AdminPosSession;
export type OutletOperation = AdminPosOperation;

/** Entrée de l'audit du PDV : jamais les événements réservés au Super Admin (filtrés par le serveur). */
export type OutletAuditEntry = {
  id: string;
  action: string;
  actor: { id: string; name: string | null } | null;
  acting_as: string | null;
  register: { id: string; code: string | null } | null;
  result: string | null;
  reference: string | null;
  reason: string | null;
  before: Record<string, unknown> | null;
  after: Record<string, unknown> | null;
  created_at: string;
};

/** Dates au format AAAA-MM-JJ : le jour de fin est inclus par le serveur. */
type Period = { from?: string; to?: string };

export type OutletSessionFilters = Period & { registerId?: string; cashierId?: string; status?: 'open' | 'closed'; alert?: boolean; page: number };

export function useOutletSessions(outletId: string, f: OutletSessionFilters) {
  return useQuery({
    queryKey: ['pos', 'outlets', outletId, 'sessions', f],
    queryFn: ({ signal }) => api<Paginated<OutletSession>>(`${outletPath(outletId)}/sessions`, {
      signal,
      query: { register_id: f.registerId, cashier_id: f.cashierId, status: f.status, alert: f.alert ? 1 : undefined, from: f.from, to: f.to, page: f.page, per_page: 25 },
    }),
    placeholderData: keepPreviousData,
  });
}

export function useOutletSession(outletId: string, sessionId: string) {
  return useQuery({
    queryKey: ['pos', 'outlets', outletId, 'session', sessionId],
    queryFn: async ({ signal }) => (await api<Envelope<OutletSession>>(`${outletPath(outletId)}/sessions/${encodeURIComponent(sessionId)}`, { signal })).data,
  });
}

/** Fermeture forcée d'une session laissée ouverte : montant compté par l'Admin et motif (refusée sur sa propre session). */
export function useOutletForceClose(outletId: string, sessionId: string) {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: async (input: { countedMinor: number; reason: string; idempotencyKey: string }) =>
      (await api<Envelope<OutletSession>>(`${outletPath(outletId)}/sessions/${encodeURIComponent(sessionId)}/force-close`, {
        method: 'POST', body: { counted_minor: input.countedMinor, reason: input.reason }, idempotencyKey: input.idempotencyKey,
      })).data,
    onSuccess: () => Promise.all([
      queryClient.invalidateQueries({ queryKey: ['pos', 'outlets', outletId, 'session', sessionId] }),
      queryClient.invalidateQueries({ queryKey: ['pos', 'outlets', outletId, 'sessions'] }),
    ]),
  });
}

export type OutletOperationFilters = Period & { registerId?: string; cashierId?: string; type?: FinancialOperation; reference?: string; page: number };

export function useOutletOperations(outletId: string, f: OutletOperationFilters) {
  return useQuery({
    queryKey: ['pos', 'outlets', outletId, 'operations', f],
    queryFn: ({ signal }) => api<Paginated<OutletOperation>>(`${outletPath(outletId)}/operations`, {
      signal,
      query: { register_id: f.registerId, cashier_id: f.cashierId, type: f.type, reference: f.reference, from: f.from, to: f.to, page: f.page, per_page: 25 },
    }),
    placeholderData: keepPreviousData,
  });
}

export type OutletAuditFilters = Period & { action?: string; registerId?: string; actorId?: string; reference?: string; page: number };

/**
 * Audit du PDV. Chaque lecture est elle-même journalisée par le serveur (pos.audit_viewed) : jamais de rechargement
 * automatique (retour sur l'onglet, reconnexion, intervalle). Seuls l'ouverture, un filtre, une page ou « Actualiser »
 * déclenchent une lecture.
 */
export function useOutletAudit(outletId: string, f: OutletAuditFilters) {
  return useQuery({
    queryKey: ['pos', 'outlets', outletId, 'audit', f],
    queryFn: ({ signal }) => api<Paginated<OutletAuditEntry>>(`${outletPath(outletId)}/audit-logs`, {
      signal,
      query: { action: f.action, register_id: f.registerId, actor_id: f.actorId, reference: f.reference, from: f.from, to: f.to, page: f.page, per_page: 25 },
    }),
    placeholderData: keepPreviousData,
    staleTime: Infinity,
    refetchOnWindowFocus: false,
    refetchOnReconnect: false,
    refetchOnMount: false,
    retry: false,
  });
}
