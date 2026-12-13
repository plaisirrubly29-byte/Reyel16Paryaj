import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api, type Envelope } from '../../../shared/api/client';

/**
 * API de l'espace Caissier (module PDV, V2-H09 à V2-H12). Le frontend affiche, le serveur décide : chaque contrôle
 * (permission, blocage, session, montant, limites) est refait par l'API ; ce qui est masqué ici n'est qu'un confort.
 */

export type PosOperation = 'deposit' | 'withdrawal' | 'bet' | 'payout' | 'cancel' | 'view';

export type PosOutlet = {
  id: string;
  code: string;
  name: string;
  address: string | null;
  status: 'inactive' | 'active' | 'suspended' | 'closed';
  currency: string;
  activated_at: string | null;
  role: 'pos_admin' | 'cashier';
};

export type PosMyRegister = {
  id: string;
  code: string;
  name: string;
  status: 'inactive' | 'active';
  print_profile: string;
  /** Opérations permises à ce compte sur cette caisse. */
  operations: PosOperation[];
  /** Blocages en cours posés par le Super Admin. */
  blocked: { register: boolean; operations: PosOperation[] };
};

/** Session vue par son caissier : à l'aveugle tant qu'elle est ouverte (pas de solde théorique). */
export type PosSession = {
  id: string;
  register: { id: string; code: string | null };
  status: 'open' | 'closed';
  currency: string;
  opened_at: string;
  opening_float_minor: number;
  closed_at: string | null;
  counted_minor?: number | null;
  expected_minor?: number | null;
  difference_minor?: number | null;
  close_alert?: boolean | null;
};

export type PosCustomer = {
  display_name: string;
  phone_masked: string;
  customer_token: string;
  expires_in_minutes: number;
};

export type PosDepositReceipt = {
  reference: string;
  type: 'deposit';
  created_at: string;
  outlet: { code: string; name: string };
  register: { code: string };
  cashier: { name: string };
  customer: { display_name: string; phone_masked: string };
  amount_minor: number;
  currency: string;
  replayed: boolean;
};

/** Retrait lu au guichet (V2-H12, spec § 2.5) : ce que le caissier compare à la pièce présentée. */
export type PosWithdrawalCheck = {
  reference: string;
  amount_minor: number;
  currency: string;
  customer: { full_name: string; birth_date: string | null };
  document: { type: string; label: string };
  expires_at: string;
  /** Au-delà du seuil du Super Admin, l'Admin du PDV valide le paiement. */
  approval_required: boolean;
  /** Dernière demande de validation pour ce code, ou null (V2-H12, spec § 2.4). */
  approval: PosWithdrawalApprovalState | null;
};

/** État d'une demande de validation d'un retrait par l'Admin du PDV : jamais le client ni le code. */
export type PosWithdrawalApprovalState = {
  id: string;
  status: 'pending' | 'approved' | 'refused';
  amount_minor: number;
  currency: string;
  requested_at: string;
  decided_by: string | null;
  decided_at: string | null;
  reason: string | null;
  /** Le retrait est encore payable (ni payé, ni expiré, ni annulé). Absent des anciennes réponses : vrai par défaut. */
  still_valid?: boolean;
};

export const POS_OUTLETS_KEY = ['pos', 'outlets'] as const;
const registersKey = (outletId: string) => ['pos', 'outlets', outletId, 'my-registers'] as const;
const sessionKey = (outletId: string, registerId: string) => ['pos', 'outlets', outletId, 'registers', registerId, 'session'] as const;
const registerPath = (outletId: string, registerId: string) => `/pos/outlets/${outletId}/registers/${registerId}`;

type PosOutletsResponse = Envelope<PosOutlet[]> & { meta?: { idle_logout_minutes?: number } };

/** Délai d'inactivité par défaut (paramètre PDV idle_logout_minutes, spec § 14.3) si le serveur ne l'a pas donné. */
export const POS_IDLE_DEFAULT_MINUTES = 15;

/**
 * Rafraîchissement automatique de l'écran (toutes les 60 s) : ?poll=1 dit au serveur que ce n'est pas une action du
 * caissier, sinon un écran laissé ouvert ne serait jamais déconnecté pour inactivité (EnsurePosActivity).
 */
export const POLL = { poll: 1 } as const;

const fetchOutlets = async (signal?: AbortSignal) => api<PosOutletsResponse>('/pos/outlets', { signal });

/** PDV du compte connecté ; 404 pour un compte qui n'est pas un compte de point de vente. */
export function usePosOutlets(enabled = true) {
  return useQuery({
    queryKey: POS_OUTLETS_KEY,
    enabled,
    queryFn: ({ signal }) => fetchOutlets(signal),
    select: (response) => response.data,
    retry: false,
  });
}

/** Délai d'inactivité appliqué par le serveur (meta de GET /pos/outlets), en minutes. */
export function usePosIdleMinutes(enabled = true): number {
  const query = useQuery({
    queryKey: POS_OUTLETS_KEY,
    enabled,
    queryFn: ({ signal }) => fetchOutlets(signal),
    select: (response) => response.meta?.idle_logout_minutes ?? POS_IDLE_DEFAULT_MINUTES,
    retry: false,
  });
  return query.data ?? POS_IDLE_DEFAULT_MINUTES;
}

/** Caisses attribuées au compte connecté dans ce PDV, avec ses opérations permises et les blocages en cours. */
export function useMyRegisters(outletId: string) {
  return useQuery({
    queryKey: registersKey(outletId),
    queryFn: async ({ signal }) => (await api<Envelope<PosMyRegister[]>>(`/pos/outlets/${outletId}/my-registers`, { signal, query: POLL })).data,
    // Un blocage posé par le Super Admin doit apparaître sans recharger la page.
    refetchInterval: 60_000,
  });
}

/** Ma session ouverte sur cette caisse, ou null. */
export function useCurrentSession(outletId: string, registerId: string) {
  return useQuery({
    queryKey: sessionKey(outletId, registerId),
    queryFn: async ({ signal }) => (await api<Envelope<PosSession | null>>(`${registerPath(outletId, registerId)}/session`, { signal })).data,
  });
}

export function useOpenSession(outletId: string, registerId: string) {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: async (input: { openingFloatMinor: number; idempotencyKey: string }) =>
      (await api<Envelope<PosSession>>(`${registerPath(outletId, registerId)}/session`, {
        method: 'POST', body: { opening_float_minor: input.openingFloatMinor }, idempotencyKey: input.idempotencyKey,
      })).data,
    onSuccess: (session) => queryClient.setQueryData(sessionKey(outletId, registerId), session),
  });
}

/** Fermeture à l'aveugle : la réponse donne enfin le théorique, l'écart et l'alerte. */
export function useCloseSession(outletId: string, registerId: string) {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: async (input: { countedMinor: number; idempotencyKey: string }) =>
      (await api<Envelope<PosSession>>(`${registerPath(outletId, registerId)}/session/close`, {
        method: 'POST', body: { counted_minor: input.countedMinor }, idempotencyKey: input.idempotencyKey,
      })).data,
    onSuccess: () => queryClient.setQueryData(sessionKey(outletId, registerId), null),
  });
}

/** Recherche du compte d'un client par son téléphone exact (jeton valable quelques minutes). */
export function useCustomerLookup(outletId: string, registerId: string) {
  return useMutation({
    mutationFn: async (phone: string) =>
      (await api<Envelope<PosCustomer>>(`${registerPath(outletId, registerId)}/customers/lookup`, { method: 'POST', body: { phone } })).data,
  });
}

/** Dépôt : une clé d'idempotence par intention, gardée tant que la réponse n'est pas arrivée. */
export function useDeposit(outletId: string, registerId: string) {
  return useMutation({
    mutationFn: async (input: { customerToken: string; amountMinor: number; idempotencyKey: string }) =>
      (await api<Envelope<PosDepositReceipt>>(`${registerPath(outletId, registerId)}/deposits`, {
        method: 'POST', body: { customer_token: input.customerToken, amount_minor: input.amountMinor }, idempotencyKey: input.idempotencyKey,
      })).data,
  });
}

/** Lecture d'un code de retrait dicté par le client (rien n'est payé ni débité). */
export function useWithdrawalCodeLookup(outletId: string, registerId: string) {
  return useMutation({
    mutationFn: async (code: string) =>
      (await api<Envelope<PosWithdrawalCheck>>(`${registerPath(outletId, registerId)}/withdrawal-codes/lookup`, { method: 'POST', body: { code } })).data,
  });
}

/** Demande de validation à l'Admin du PDV : le serveur relit le code ; une demande en cours est renvoyée sans doublon. */
export function useRequestWithdrawalApproval(outletId: string, registerId: string) {
  return useMutation({
    mutationFn: async (input: { code: string; idempotencyKey: string }) =>
      (await api<Envelope<PosWithdrawalApprovalState>>(`${registerPath(outletId, registerId)}/withdrawal-approvals`, {
        method: 'POST', body: { code: input.code }, idempotencyKey: input.idempotencyKey,
      })).data,
  });
}

/**
 * État d'une demande, relu toutes les 15 s tant qu'elle attend une décision, puis plus du tout. ?poll=1 : ces
 * relectures automatiques ne comptent pas comme une activité (déconnexion après inactivité).
 */
export function useWithdrawalApprovalState(outletId: string, registerId: string, approvalId: string | null) {
  return useQuery({
    queryKey: ['pos', 'outlets', outletId, 'registers', registerId, 'withdrawal-approvals', approvalId] as const,
    enabled: approvalId !== null,
    queryFn: async ({ signal }) =>
      (await api<Envelope<PosWithdrawalApprovalState>>(`${registerPath(outletId, registerId)}/withdrawal-approvals/${approvalId}`, { signal, query: POLL })).data,
    // Relue tant que la décision est attendue ; plus jamais si le retrait n'est plus valable.
    refetchInterval: (query) => (query.state.data?.status === 'pending' && query.state.data.still_valid !== false ? 15_000 : false),
  });
}

/** Une opération est proposée si elle est permise et pas bloquée (l'API revérifie tout, toujours). */
export function canOperate(register: PosMyRegister, operation: PosOperation): boolean {
  return register.status === 'active' && !register.blocked.register
    && register.operations.includes(operation) && !register.blocked.operations.includes(operation);
}
