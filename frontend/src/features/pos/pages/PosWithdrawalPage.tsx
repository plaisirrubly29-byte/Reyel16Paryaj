import { useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { newIdempotencyKey } from '../../../shared/api/client';
import { Alert } from '../../../shared/components/Alert';
import { Button } from '../../../shared/components/Button';
import { Spinner } from '../../../shared/components/Spinner';
import { formatMoney } from '../../../shared/format/money';
import {
  canOperate, useCurrentSession, useRequestWithdrawalApproval, useWithdrawalApprovalState, useWithdrawalCodeLookup,
  type PosMyRegister, type PosOutlet, type PosWithdrawalApprovalState, type PosWithdrawalCheck,
} from '../api/pos';
import { NumericKeypad } from '../components/NumericKeypad';
import { PosErrorAlert } from '../components/PosErrorAlert';
import { RegisterBanner } from '../components/RegisterBanner';
import type { PosMessages } from '../errors';
import { RegisterGate } from './PosRegisterPage';

const CODE_LENGTH = 10;

/** Messages propres au retrait (le même code d'erreur n'a pas le même sens qu'au dépôt). */
const WITHDRAWAL_MESSAGES: PosMessages = {
  customer_unavailable: {
    title: 'Retrait impossible au guichet',
    text: 'Ce retrait ne peut pas être payé au guichet. Le client doit se renseigner depuis son compte.',
  },
};

/** « 123 456 7890 », avec des points pour les chiffres pas encore saisis. */
function groupCode(digits: string): string {
  const padded = digits.padEnd(CODE_LENGTH, '·');
  return `${padded.slice(0, 3)} ${padded.slice(3, 6)} ${padded.slice(6)}`;
}

/** « 1990-01-31 » → « 31/01/1990 », sans passer par un fuseau horaire (une date de naissance n'a pas d'heure). */
function birthDate(value: string | null): string {
  const match = value?.match(/^(\d{4})-(\d{2})-(\d{2})$/);
  return match ? `${match[3]}/${match[2]}/${match[1]}` : 'Non renseignée';
}

/**
 * Retrait en point de vente (V2-H12, spec § 2.5) : le client dicte son code, le caissier voit ce qu'il doit vérifier sur
 * la pièce présentée (nom complet, date de naissance, type de pièce validé au KYC) et le montant fixé par la demande.
 * Le paiement (4 derniers caractères de la pièce, sortie des espèces, reçu) arrive avec la suite de V2-H12 ; rien
 * n'est payé ni débité ici.
 */
export function PosWithdrawalPage() {
  return <RegisterGate>{(outlet, register) => <WithdrawalScreen outlet={outlet} register={register} />}</RegisterGate>;
}

function WithdrawalScreen({ outlet, register }: { outlet: PosOutlet; register: PosMyRegister }) {
  const session = useCurrentSession(outlet.id, register.id);
  const back = `/pos/outlets/${outlet.id}/registers/${register.id}`;

  if (session.isPending) return <div className="pos-state"><Spinner /></div>;

  const blockedReason = outlet.status !== 'active' || register.status !== 'active' || register.blocked.register
    ? null // le bandeau l'explique
    : !register.operations.includes('withdrawal') ? 'Vous n’avez pas la permission « Retrait » sur cette caisse.'
      : register.blocked.operations.includes('withdrawal') ? 'Le retrait est bloqué sur cette caisse par le Super Admin.' : null;

  return (
    <div className="stack">
      <h1 className="pos-title">Retrait <span className="muted">· caisse {register.code}</span></h1>
      <RegisterBanner outlet={outlet} register={register} />
      {blockedReason && <Alert tone="error" title="Opération non autorisée">{blockedReason}</Alert>}
      {!session.data && !session.isError && (
        <Alert tone="error" title="Caisse non ouverte">Ouvrez votre session de caisse avant toute opération. <Link to={back}>Ouvrir la session</Link></Alert>
      )}
      {session.data && canOperate(register, 'withdrawal') && outlet.status === 'active'
        ? <WithdrawalFlow outlet={outlet} register={register} back={back} />
        : <Link to={back} className="pos-back">Retour à la caisse</Link>}
    </div>
  );
}

function WithdrawalFlow({ outlet, register, back }: { outlet: PosOutlet; register: PosMyRegister; back: string }) {
  const lookup = useWithdrawalCodeLookup(outlet.id, register.id);
  const [code, setCode] = useState('');
  const [check, setCheck] = useState<PosWithdrawalCheck | null>(null);

  function read() {
    if (lookup.isPending || code.length !== CODE_LENGTH) return;
    lookup.mutate(code, { onSuccess: setCheck });
  }

  function restart() {
    setCode(''); setCheck(null); lookup.reset();
  }

  if (!check) {
    return (
      <section className="pos-panel stack" aria-label="Code de retrait">
        <h2>Code de retrait du client</h2>
        <p className="muted">Le client a reçu ce code dans son compte en demandant son retrait. Le code seul ne suffit pas : il doit aussi présenter sa pièce d’identité.</p>
        <p className="pos-amount"><output aria-label="Code saisi">{groupCode(code)}</output></p>
        <NumericKeypad value={code} onChange={setCode} maxLength={CODE_LENGTH} label="Code de retrait" leadingZeros disabled={lookup.isPending} />
        <PosErrorAlert error={lookup.error} messages={WITHDRAWAL_MESSAGES} />
        <Button className="pos-big" block loading={lookup.isPending} disabled={code.length !== CODE_LENGTH} onClick={read}>Lire le code</Button>
        <Link to={back} className="pos-back">Retour à la caisse</Link>
      </section>
    );
  }

  const expires = new Date(check.expires_at).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' });

  return (
    <section className="pos-panel stack" aria-label="Vérification du retrait">
      <h2>Vérifiez la pièce d’identité</h2>
      <p className="pos-customer">
        <span>Montant à remettre</span>
        <strong>{formatMoney({ minor: check.amount_minor, currency: check.currency })}</strong>
      </p>
      <dl className="pos-summary">
        <dt>Nom complet</dt><dd className="pos-strong">{check.customer.full_name}</dd>
        <dt>Date de naissance</dt><dd className="pos-strong">{birthDate(check.customer.birth_date)}</dd>
        <dt>Pièce à exiger</dt><dd className="pos-strong">{check.document.label}</dd>
        <dt>Référence</dt><dd><code>{check.reference}</code></dd>
        <dt>Code valable jusqu’au</dt><dd>{expires}</dd>
      </dl>
      <Alert tone="info" title="À vérifier avant de payer">
        <p>La pièce présentée doit être une « {check.document.label} », au même nom et à la même date de naissance, et la photo doit correspondre à la personne. Sinon, ne payez pas.</p>
      </Alert>
      {check.approval_required && (
        <ApprovalPanel outletId={outlet.id} registerId={register.id} code={code} initial={check.approval} />
      )}
      <Button className="pos-big" block disabled aria-describedby="pos-withdrawal-soon">Payer le retrait</Button>
      <p id="pos-withdrawal-soon" className="muted small">Disponible prochainement : le paiement au guichet arrive avec la suite du retrait en point de vente.</p>
      <Button variant="secondary" className="pos-big" block onClick={restart}>Lire un autre code</Button>
      <Link to={back} className="pos-back">Retour à la caisse</Link>
    </section>
  );
}

const clock = (iso: string) => new Date(iso).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });

/**
 * Validation de l'Admin du PDV (V2-H12, spec § 2.4) : le caissier demande, puis l'écran suit la décision tout seul
 * (toutes les 15 s tant qu'elle attend). Le serveur décide de tout ; le paiement revérifiera la validation.
 */
function ApprovalPanel({ outletId, registerId, code, initial }: {
  outletId: string; registerId: string; code: string; initial: PosWithdrawalApprovalState | null;
}) {
  const request = useRequestWithdrawalApproval(outletId, registerId);
  const [approvalId, setApprovalId] = useState<string | null>(initial?.id ?? null);
  const state = useWithdrawalApprovalState(outletId, registerId, approvalId);
  // Une clé par intention : gardée après une coupure réseau, renouvelée après une réponse du serveur.
  const key = useRef(newIdempotencyKey());
  const current = state.data ?? (request.data?.id === approvalId ? request.data : null) ?? (initial?.id === approvalId ? initial : null);
  // Payé, expiré ou annulé depuis la demande : rien à attendre ni à redemander.
  const expired = current?.still_valid === false;

  function ask() {
    if (request.isPending) return;
    request.mutate({ code, idempotencyKey: key.current }, {
      onSuccess: (approval) => { key.current = newIdempotencyKey(); setApprovalId(approval.id); },
    });
  }

  const askButton = (label: string) => (
    <Button className="pos-big" block loading={request.isPending} onClick={ask}>{label}</Button>
  );

  return (
    <div className="stack" aria-live="polite">
      {!current && (
        <Alert tone="warning" title="Validation de l’Admin PDV nécessaire">
          <p>Ce montant dépasse le seuil fixé par le Super Admin : demandez la validation à l’Admin du point de vente avant de payer.</p>
        </Alert>
      )}
      {expired && (
        <Alert tone="warning" title="Ce retrait n’est plus valable">
          <p>Il a été payé, a expiré ou a été annulé depuis la demande : ne le payez pas. Lisez un autre code.</p>
        </Alert>
      )}
      {!expired && current?.status === 'pending' && (
        <Alert tone="info" title="En attente de l’Admin du point de vente">
          <p>Demande envoyée à {clock(current.requested_at)}. La réponse s’affichera ici toute seule.</p>
        </Alert>
      )}
      {!expired && current?.status === 'approved' && (
        <Alert tone="success" title={`Validé par ${current.decided_by ?? 'l’Admin'} à ${clock(current.decided_at!)}`}>
          {current.reason && <p>Motif : {current.reason}</p>}
        </Alert>
      )}
      {!expired && current?.status === 'refused' && (
        <Alert tone="error" title={`Refusé par ${current.decided_by ?? 'l’Admin'}`}>
          <p>Motif : {current.reason}</p>
        </Alert>
      )}
      <PosErrorAlert error={request.error} messages={WITHDRAWAL_MESSAGES} />
      {!current && askButton('Demander la validation')}
      {!expired && current?.status === 'refused' && askButton('Redemander la validation')}
    </div>
  );
}
