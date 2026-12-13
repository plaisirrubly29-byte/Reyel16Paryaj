<?php

namespace App\Modules\Audit\Enums;

/**
 * Registre des actions auditées. Chaque module ajoute ses actions ici ("<ressource>.<verbe passé>").
 */
enum AuditAction: string
{
    // Identity & Access
    case LoginSucceeded = 'auth.login_succeeded'; // connexion réussie, tout compte (revue P8-02, F12)
    case LoginFailed = 'auth.login_failed'; // échec : mauvais identifiants, compte suspendu ou exclu (F12)
    case Logout = 'auth.logout'; // déconnexion par le titulaire (audit du 18/11/2026)
    case PasswordReset = 'auth.password_reset'; // mot de passe changé par le lien « mot de passe oublié », sessions fermées
    case RolesUpdated = 'roles.updated';
    case UserSuspended = 'user.suspended';
    case UserReactivated = 'user.reactivated';
    case UserSelfExcluded = 'user.self_excluded'; // auto-exclusion du joueur (P7-02)
    case UserSelfExclusionEnded = 'user.self_exclusion_ended'; // réouverture par la Conformité, après échéance
    case UserStakeLimitChanged = 'user.stake_limit_changed'; // mise maximale propre au joueur (V2-D05)
    case ResponsibleGamingViewed = 'responsible_gaming.viewed';
    case MfaReset = 'mfa.reset';
    case MfaEnabled = 'mfa.enabled'; // double authentification activée par le titulaire (audit du 18/11/2026)
    case MfaVerified = 'mfa.verified'; // session validée par un code TOTP ou un code de secours (méthode en métadonnée)
    case MfaFailed = 'mfa.failed';
    case MfaRecoveryCodesRegenerated = 'mfa.recovery_codes_regenerated';
    case SessionsRevoked = 'sessions.revoked'; // le titulaire déconnecte un ou tous ses autres appareils (V2-C06)

    // KYC (V2-C03)
    case KycSubmitted = 'kyc.submitted'; // dossier envoyé par le joueur
    case KycApproved = 'kyc.approved';
    case KycRejected = 'kyc.rejected';
    case KycDocumentViewed = 'kyc.document_viewed'; // pièce ou selfie ouvert par un administrateur
    case UserPersonalDataViewed = 'user.personal_data_viewed';

    // Admin — événements et marchés (P6-02)
    case MarketSuspended = 'market.suspended';
    case MarketReopened = 'market.reopened';

    // Admin — gestion d'un match entier (audit du 2026-11-22, A1 et A3) : heure, report, annulation, masquage ;
    // suspension ou réouverture de tous ses marchés.
    case EventUpdated = 'event.updated';
    case EventSuspended = 'event.suspended';
    case EventReopened = 'event.reopened';

    // Admin — annulation d'un ticket à double validation (audit du 2026-11-22, A2)
    case TicketVoidRequested = 'ticket.void_requested';
    case TicketVoidApproved = 'ticket.void_approved';
    case TicketVoidRejected = 'ticket.void_rejected';

    // Admin — copie de vérification d'un ticket, non encaissable (motif et format)
    case TicketCopyPrinted = 'ticket.copy_printed';

    // Cotes fixées à la main, double validation au-delà de 20 % d'écart (V2-D03, D-18)
    case OddsOverrideRequested = 'odds.override_requested';
    case OddsOverrideApproved = 'odds.override_approved';
    case OddsOverrideRejected = 'odds.override_rejected';
    case OddsOverrideEnded = 'odds.override_ended';
    case OddsOverrideExpired = 'odds.override_expired';

    // Admin — corrections financières à double validation (P6-04)
    case FinanceCorrectionRequested = 'finance.correction_requested';
    case FinanceCorrectionApproved = 'finance.correction_approved';
    case FinanceCorrectionRejected = 'finance.correction_rejected';

    // Admin — dépôt / retrait enregistré par le Super Admin (paiement hors plateforme)
    case WalletDeposited = 'wallet.deposited';
    case WalletWithdrawn = 'wallet.withdrawn';

    // Payments — retraits des joueurs versés par le prestataire (V2-B03)
    case WithdrawalRequested = 'withdrawal.requested';
    case WithdrawalCancelled = 'withdrawal.cancelled';
    case WithdrawalPaid = 'withdrawal.paid';
    case WithdrawalFailed = 'withdrawal.failed';

    // Settlement — correction de résultat à double contrôle (P5-06)
    case ResultCorrectionRequested = 'result.correction_requested';
    case ResultCorrectionApproved = 'result.correction_approved';
    case ResultCorrectionRejected = 'result.correction_rejected';

    // Compliance — alerte AML classée ou signalée par la Conformité (V2-C04)
    case AmlAlertReviewed = 'aml.alert_reviewed';

    // Admin — paramètres de la plateforme versionnés (P6-08)
    case SettingsUpdated = 'settings.updated';

    // Points de vente (V2-H08, D-22) : paramètres fixés par le Super Admin
    case PosSettingsUpdated = 'pos.settings_updated';
    // Points de vente (V2-H04) : accès refusé hors du périmètre (PDV d'un autre ou inexistant), lecture de l'audit d'un PDV.
    case PosAccessDenied = 'pos.access_denied';
    case PosAuditViewed = 'pos.audit_viewed';
    // Points de vente (V2-H05) : gestion par le Super Admin. Statut et Admin PDV avec motif.
    case PosOutletCreated = 'pos.outlet_created';
    case PosOutletUpdated = 'pos.outlet_updated';
    case PosOutletStatusChanged = 'pos.outlet_status_changed';
    case PosOutletAdminChanged = 'pos.outlet_admin_changed';
    // Points de vente (V2-H05-2) : comptes Admin PDV et caissiers créés par le Super Admin ; transfert et statut avec motif.
    case PosAccountCreated = 'pos.account_created';
    case PosCashierTransferred = 'pos.cashier_transferred';
    case PosStaffStatusChanged = 'pos.staff_status_changed';
    // Points de vente (V2-H06) : caisses et attributions gérées par l'Admin PDV (valeurs avant / après, sans motif) ;
    // le Super Admin, seul à attribuer une caisse à l'Admin PDV, donne un motif.
    case PosRegisterCreated = 'pos.register_created';
    case PosRegisterUpdated = 'pos.register_updated';
    case PosRegisterStatusChanged = 'pos.register_status_changed';
    case PosAssignmentChanged = 'pos.assignment_changed';
    case PosAssignmentRemoved = 'pos.assignment_removed';
    // Points de vente (V2-H07) : blocage et levée d'un blocage d'une caisse par le Super Admin, avec motif.
    case PosRegisterBlocked = 'pos.register_blocked';
    case PosRegisterUnblocked = 'pos.register_unblocked';
    // Points de vente (V2-H09) : sessions de caisse. Ouverture et fermeture par le caissier sans motif (montants avant /
    // après) ; fermeture forcée par l'Admin PDV ou le Super Admin avec motif.
    case PosSessionOpened = 'pos.session_opened';
    case PosSessionClosed = 'pos.session_closed';
    case PosSessionForceClosed = 'pos.session_force_closed';
    // Points de vente (V2-H10) : opérations au guichet, écrites par PosOperationGate (référence de l'opération) ;
    // l'annulation exige un motif (spec § 5.2). Tout refus est tracé après l'annulation de la transaction (§ 14.6).
    case PosDeposit = 'pos.deposit';
    case PosWithdrawal = 'pos.withdrawal';
    case PosBet = 'pos.bet';
    case PosPayout = 'pos.payout';
    case PosCancel = 'pos.cancel';
    case PosOperationRefused = 'pos.operation_refused';
    // Recherche du compte d'un client au guichet, avant un dépôt (V2-H11, choix O2) : tracée, visible de l'Admin PDV.
    case PosCustomerLookup = 'pos.customer_lookup';

    // Points de vente (V2-H12, D-22) : code de retrait lu au guichet, code refusé, saisie bloquée après trop d'essais
    case PosWithdrawalCodeChecked = 'pos.withdrawal_code_checked';
    case PosWithdrawalCodeRefused = 'pos.withdrawal_code_refused';
    case PosWithdrawalCodesLocked = 'pos.withdrawal_codes_locked';
    // Levée du blocage par l'Admin du PDV, avec son code MFA et un motif (décidé le 09/12).
    case PosWithdrawalCodesUnlocked = 'pos.withdrawal_codes_unlocked';
    // Validation d'un retrait au guichet par l'Admin du PDV (spec § 2.4, décidé le 10/12) : demande du caissier,
    // validation (code MFA + motif) ou refus (motif).
    case PosWithdrawalApprovalRequested = 'pos.withdrawal_approval_requested';
    case PosWithdrawalApprovalApproved = 'pos.withdrawal_approval_approved';
    case PosWithdrawalApprovalRefused = 'pos.withdrawal_approval_refused';
    // Action de l'Admin PDV refusée par le serveur (levée du blocage, validation ou refus d'un retrait) : spec § 14,
    // toute tentative refusée est enregistrée. Distincte de pos.operation_refused (refus au guichet, comptés dans les
    // statistiques) et des actions réussies (le compteur des levées du jour ne la compte pas).
    case PosAdminActionRefused = 'pos.admin_action_refused';
    // Export CSV des statistiques des PDV (décidé le 10/12) : totaux sans données personnelles, sans motif.
    case PosStatisticsExported = 'pos.statistics_exported';
    // Compte de point de vente déconnecté par le serveur après inactivité (spec § 14.3, POS partagé).
    case PosIdleLogout = 'pos.idle_logout';

    // Borlette (V2-D09) : boules bloquées et débloquées.
    case LotteryNumberBlocked = 'lottery.number_blocked';
    case LotteryNumberUnblocked = 'lottery.number_unblocked';

    // Réclamations (V2-G04) : actions de l'équipe, et fermeture automatique (sans acteur).
    case ComplaintReplied = 'complaint.replied'; // réponse visible du joueur
    case ComplaintNoteAdded = 'complaint.note_added'; // note interne, jamais montrée au joueur
    case ComplaintStatusChanged = 'complaint.status_changed';
    case ComplaintAssigned = 'complaint.assigned';
    case ComplaintAttachmentViewed = 'complaint.attachment_viewed'; // pièce jointe ouverte par un administrateur

    // Audit
    case AuditViewed = 'audit.viewed';
    case AuditExported = 'audit.exported';

    /** Les actions sensibles exigent un motif écrit (règle §7 de l'architecture). */
    public function requiresReason(): bool
    {
        return match ($this) {
            self::AuditViewed, self::UserPersonalDataViewed, self::MfaFailed, self::MfaRecoveryCodesRegenerated, self::UserSelfExcluded,
            self::KycSubmitted, self::KycDocumentViewed,
            // Réclamations : le message est lui-même le contenu ; l'attribution n'a pas de motif (contrat).
            self::ComplaintReplied, self::ComplaintNoteAdded, self::ComplaintAssigned, self::ComplaintAttachmentViewed,
            self::ResponsibleGamingViewed, self::SessionsRevoked, self::LoginSucceeded, self::LoginFailed,
            // Actions du titulaire sur son propre compte, pas des décisions d'administration : sans motif.
            self::Logout, self::PasswordReset, self::MfaEnabled, self::MfaVerified,
            // Points de vente (V2-H04) : refus automatique et consultation, comme audit.viewed.
            self::PosAccessDenied, self::PosAuditViewed,
            // Création et changement de nom ou d'adresse d'un PDV : valeurs avant / après, sans motif.
            self::PosOutletCreated, self::PosOutletUpdated, self::PosAccountCreated,
            // Gestion courante des caisses par l'Admin PDV (V2-H06).
            self::PosRegisterCreated, self::PosRegisterUpdated, self::PosRegisterStatusChanged,
            self::PosAssignmentChanged, self::PosAssignmentRemoved,
            // Travail courant du caissier (V2-H09).
            self::PosSessionOpened, self::PosSessionClosed,
            // Opérations courantes du guichet et refus automatiques (V2-H10) ; l'annulation garde son motif.
            self::PosDeposit, self::PosWithdrawal, self::PosBet, self::PosPayout, self::PosOperationRefused,
            self::PosCustomerLookup,
            // Lecture d'un code de retrait au guichet et blocage automatique de la saisie (V2-H12).
            self::PosWithdrawalCodeChecked, self::PosWithdrawalCodeRefused, self::PosWithdrawalCodesLocked,
            // Déconnexion automatique après inactivité (spec § 14.3) : décision du serveur, sans motif.
            self::PosIdleLogout,
            // Demande de validation d'un retrait par le caissier : travail courant, sans motif.
            self::PosWithdrawalApprovalRequested,
            // Refus automatique d'une action de l'Admin PDV : décision du serveur (le motif saisi est gardé s'il y en a un).
            self::PosAdminActionRefused,
            // Export des statistiques (totaux, aucune donnée personnelle) : tracé, sans motif.
            self::PosStatisticsExported => false,
            default => true,
        };
    }
}
