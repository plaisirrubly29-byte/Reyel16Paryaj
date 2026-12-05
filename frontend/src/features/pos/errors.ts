import { ApiError } from '../../shared/api/client';

/**
 * Messages du guichet pour les refus de l'API (codes stables, V2-H09 à V2-H11). Le caissier lit une phrase simple et
 * sait quoi faire ; un code inconnu garde le message du serveur.
 */
const MESSAGES: Record<string, { title: string; text: string }> = {
  outlet_not_active: { title: 'Point de vente non ouvert', text: 'Ce point de vente n’est pas ouvert. Aucune opération n’est possible pour le moment.' },
  register_inactive: { title: 'Caisse désactivée', text: 'Cette caisse est désactivée par l’Admin du point de vente.' },
  register_blocked: { title: 'Caisse bloquée', text: 'Cette caisse est bloquée par le Super Admin. Aucune opération n’est possible.' },
  operation_blocked: { title: 'Opération bloquée', text: 'Cette opération est bloquée sur cette caisse par le Super Admin.' },
  not_assigned: { title: 'Caisse non attribuée', text: 'Cette caisse ne vous est pas attribuée.' },
  operation_not_permitted: { title: 'Opération non autorisée', text: 'Vous n’avez pas la permission pour cette opération sur cette caisse.' },
  session_required: { title: 'Caisse non ouverte', text: 'Ouvrez votre session de caisse avant toute opération.' },
  session_closed: { title: 'Session fermée', text: 'Cette session de caisse est fermée. Ouvrez une nouvelle session.' },
  register_session_open: { title: 'Caisse déjà ouverte', text: 'Une autre session est déjà ouverte sur cette caisse.' },
  cashier_session_open: { title: 'Session déjà ouverte', text: 'Vous avez déjà une session ouverte sur une autre caisse. Fermez-la d’abord.' },
  insufficient_cash: { title: 'Espèces insuffisantes', text: 'La caisse n’a pas assez d’espèces pour cette opération.' },
  amount_invalid: { title: 'Montant refusé', text: 'Ce montant n’est pas accepté au guichet.' },
  currency_not_supported: { title: 'Devise refusée', text: 'Seuls les montants en HTG sont acceptés.' },
  customer_not_found: { title: 'Compte introuvable', text: 'Aucun compte joueur avec ce numéro. Vérifiez le numéro avec le client.' },
  customer_unavailable: { title: 'Dépôt impossible sur ce compte', text: 'Ce compte ne peut pas recevoir de dépôt au guichet. Le client doit se renseigner depuis son compte.' },
  customer_token_invalid: { title: 'Recherche à refaire', text: 'Recherchez à nouveau le compte du client.' },
  customer_token_expired: { title: 'Recherche expirée', text: 'La recherche a expiré. Recherchez à nouveau le compte du client.' },
  kyc_required: { title: 'Identité non vérifiée', text: 'Au-delà de ce montant, le client doit d’abord faire vérifier son identité depuis son compte.' },
  deposit_limit_exceeded: { title: 'Limite de dépôt atteinte', text: 'Ce dépôt dépasse la limite de dépôt choisie par le client. Proposez un montant plus faible.' },
  idempotency_key_reused: { title: 'Opération déjà envoyée', text: 'Cette opération a déjà été envoyée avec d’autres valeurs. Recommencez.' },
  too_many_requests: { title: 'Trop d’opérations', text: 'Trop d’opérations en peu de temps sur ce compte. Attendez une minute.' },
  network_error: { title: 'Connexion impossible', text: 'Le serveur ne répond pas. Vérifiez la connexion, puis réessayez : l’opération ne sera pas comptée deux fois.' },
};

export function posErrorMessage(error: unknown): { title: string; text: string; code: string } {
  const apiError = error instanceof ApiError ? error : null;
  const code = apiError?.code ?? 'unknown';
  const known = MESSAGES[code];

  if (known) return { ...known, code };
  if (code === 'validation_failed') return { title: 'Vérifiez la saisie', text: Object.values(apiError!.fieldErrors)[0] ?? apiError!.message, code };

  return { title: 'Action impossible', text: apiError?.message ?? 'Une erreur inattendue est survenue.', code };
}

/** Le client doit être recherché à nouveau (jeton refusé ou expiré). */
export function needsNewLookup(error: unknown): boolean {
  return error instanceof ApiError && ['customer_token_invalid', 'customer_token_expired'].includes(error.code);
}
