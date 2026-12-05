import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api, type Envelope } from '../../../shared/api/client';
import type { PosOperation } from '../api/pos';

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
    queryFn: async ({ signal }) => (await api<Envelope<OutletBlock[]>>(`${outletPath(outletId)}/blocks`, { signal })).data,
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
