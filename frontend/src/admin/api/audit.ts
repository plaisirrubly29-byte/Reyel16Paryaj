import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { api, downloadFile, type Paginated } from '../../shared/api/client';

/** Entrée du journal d'audit (GET /admin/audit-logs, P6-01). */
export type AuditLogEntry = {
  id: string;
  action: string;
  actor: { id: string; email: string | null } | null;
  subject: { type: string; id: string | null } | null;
  before: Record<string, unknown> | null;
  after: Record<string, unknown> | null;
  reason: string | null;
  metadata: Record<string, unknown> | null;
  ip_address: string | null;
  request_id: string | null;
  created_at: string;
};

export type AuditFilters = { action?: string; actor_id?: string; subject_type?: string; subject_id?: string; from?: string; to?: string };

/** Libellés des actions (backend : App\Modules\Audit\Enums\AuditAction). */
export const AUDIT_ACTION_LABELS: Record<string, string> = {
  'auth.login_succeeded': 'Connexion réussie',
  'auth.login_failed': 'Échec de connexion',
  'auth.logout': 'Déconnexion',
  'auth.password_reset': 'Mot de passe réinitialisé',
  'roles.updated': 'Rôles modifiés',
  'user.suspended': 'Compte suspendu',
  'user.reactivated': 'Compte réactivé',
  'user.self_excluded': 'Auto-exclusion',
  'user.self_exclusion_ended': 'Fin d\'auto-exclusion',
  'user.stake_limit_changed': 'Mise maximale du joueur modifiée',
  'kyc.submitted': 'Dossier KYC envoyé',
  'kyc.approved': 'Dossier KYC validé',
  'kyc.rejected': 'Dossier KYC refusé',
  'kyc.document_viewed': 'Pièce KYC consultée',
  'responsible_gaming.viewed': 'Jeu responsable consulté',
  'mfa.reset': 'MFA réinitialisé',
  'mfa.enabled': 'MFA activé',
  'mfa.verified': 'MFA validé',
  'mfa.failed': 'Échec MFA',
  'mfa.recovery_codes_regenerated': 'Codes de secours régénérés',
  'sessions.revoked': 'Appareils déconnectés',
  'user.personal_data_viewed': 'Données personnelles consultées',
  'market.suspended': 'Marché suspendu',
  'market.reopened': 'Marché rouvert',
  'finance.correction_requested': 'Correction financière demandée',
  'finance.correction_approved': 'Correction financière validée',
  'finance.correction_rejected': 'Correction financière refusée',
  'wallet.deposited': 'Dépôt manuel (hors plateforme)',
  'wallet.withdrawn': 'Retrait manuel (hors plateforme)',
  'withdrawal.requested': 'Retrait demandé',
  'withdrawal.cancelled': 'Retrait annulé par le joueur',
  'withdrawal.paid': 'Retrait versé',
  'withdrawal.failed': 'Retrait échoué, montant rendu',
  'result.correction_requested': 'Correction de résultat demandée',
  'result.correction_approved': 'Correction de résultat validée',
  'result.correction_rejected': 'Correction de résultat refusée',
  'settings.updated': 'Paramètres modifiés',
  'ticket.copy_printed': 'Copie de vérification imprimée',
  'aml.alert_reviewed': 'Alerte AML traitée',
  'complaint.replied': 'Réponse à une réclamation',
  'complaint.note_added': 'Note interne sur une réclamation',
  'complaint.status_changed': 'Statut de réclamation modifié',
  'complaint.assigned': 'Réclamation attribuée',
  'complaint.attachment_viewed': 'Pièce de réclamation consultée',
  'audit.viewed': 'Journal consulté',
  'audit.exported': 'Journal exporté',
};

/** Les dates du formulaire (AAAA-MM-JJ) couvrent la journée entière. */
function toQuery(filters: AuditFilters) {
  return { ...filters, from: filters.from && `${filters.from} 00:00:00`, to: filters.to && `${filters.to} 23:59:59` };
}

export function useAuditLogs(filters: AuditFilters & { page: number }) {
  return useQuery({
    queryKey: ['admin', 'audit-logs', filters],
    queryFn: ({ signal }) => api<Paginated<AuditLogEntry>>('/admin/audit-logs', { signal, query: { ...toQuery(filters), page: filters.page, per_page: 25 } }),
    placeholderData: keepPreviousData,
  });
}

/** Export CSV (audit.export) avec motif, journalisé par le serveur avant l'envoi du fichier. */
export function exportAuditLogs(filters: AuditFilters, reason: string) {
  const body = Object.fromEntries(Object.entries({ ...toQuery(filters), reason }).filter(([, v]) => v !== undefined && v !== ''));
  return downloadFile('/admin/audit-logs/export', body);
}
