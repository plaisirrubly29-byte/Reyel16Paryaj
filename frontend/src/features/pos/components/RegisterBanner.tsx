import { Alert } from '../../../shared/components/Alert';
import type { PosMyRegister, PosOutlet } from '../api/pos';
import { OPERATION_LABELS } from '../labels';

/**
 * État qui empêche les opérations, affiché en tête de la caisse : PDV non ouvert, caisse désactivée, caisse bloquée,
 * opérations bloquées. L'API refuse de toute façon ; ce bandeau évite au caissier de le découvrir au dernier moment.
 */
export function RegisterBanner({ outlet, register }: { outlet: PosOutlet; register: PosMyRegister }) {
  return (
    <>
      {outlet.status !== 'active' && (
        <Alert tone="error" title="Point de vente non ouvert">
          Ce point de vente est {outlet.status === 'suspended' ? 'suspendu' : outlet.status === 'closed' ? 'fermé' : 'pas encore ouvert'} : aucune opération n’est possible.
        </Alert>
      )}
      {register.status !== 'active' && (
        <Alert tone="error" title="Caisse désactivée">Cette caisse est désactivée par l’Admin du point de vente.</Alert>
      )}
      {register.blocked.register && (
        <Alert tone="error" title="Caisse bloquée">Cette caisse est bloquée par le Super Admin. Aucune opération n’est possible.</Alert>
      )}
      {!register.blocked.register && register.blocked.operations.length > 0 && (
        <Alert tone="warning" title="Opérations bloquées">
          Bloquées par le Super Admin : {register.blocked.operations.map((o) => OPERATION_LABELS[o]).join(', ')}.
        </Alert>
      )}
    </>
  );
}
