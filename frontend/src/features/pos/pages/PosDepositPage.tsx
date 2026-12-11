import { useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { newIdempotencyKey } from '../../../shared/api/client';
import { Alert } from '../../../shared/components/Alert';
import { Button } from '../../../shared/components/Button';
import { Spinner } from '../../../shared/components/Spinner';
import { formatMoney } from '../../../shared/format/money';
import {
  canOperate, useCurrentSession, useCustomerLookup, useDeposit,
  type PosCustomer, type PosDepositReceipt, type PosMyRegister, type PosOutlet,
} from '../api/pos';
import { amountMinor } from '../amount';
import { AmountPad } from '../components/AmountPad';
import { NumericKeypad } from '../components/NumericKeypad';
import { PosErrorAlert } from '../components/PosErrorAlert';
import { RegisterBanner } from '../components/RegisterBanner';
import { needsNewLookup, outcomeUnknown } from '../errors';
import { DepositReceiptDoc } from '../print/PosPrintDocs';
import { PrintButton, PrintHint } from '../print/PrintSheet';
import { paperForProfile } from '../print/printing';
import { RegisterGate } from './PosRegisterPage';

type Step = 'phone' | 'confirm' | 'amount' | 'review' | 'receipt';

/**
 * Dépôt au guichet (V2-H11, spec § 2.4) : téléphone du client → nom confirmé par le client → montant → récapitulatif →
 * reçu. Le dépôt n'envoie que le jeton de la recherche, jamais un identifiant de compte ; une seule clé d'idempotence
 * par dépôt, gardée tant que la réponse n'est pas arrivée : un double clic ou un renvoi ne dépose jamais deux fois.
 */
export function PosDepositPage() {
  return <RegisterGate>{(outlet, register) => <DepositScreen outlet={outlet} register={register} />}</RegisterGate>;
}

function DepositScreen({ outlet, register }: { outlet: PosOutlet; register: PosMyRegister }) {
  const session = useCurrentSession(outlet.id, register.id);
  const back = `/pos/outlets/${outlet.id}/registers/${register.id}`;

  if (session.isPending) return <div className="pos-state"><Spinner /></div>;

  const blockedReason = outlet.status !== 'active' || register.status !== 'active' || register.blocked.register
    ? null // le bandeau l'explique
    : !register.operations.includes('deposit') ? 'Vous n’avez pas la permission « Dépôt » sur cette caisse.'
      : register.blocked.operations.includes('deposit') ? 'Le dépôt est bloqué sur cette caisse par le Super Admin.' : null;

  return (
    <div className="stack">
      <h1 className="pos-title">Dépôt <span className="muted">· caisse {register.code}</span></h1>
      <RegisterBanner outlet={outlet} register={register} />
      {blockedReason && <Alert tone="error" title="Opération non autorisée">{blockedReason}</Alert>}
      {!session.data && !session.isError && (
        <Alert tone="error" title="Caisse non ouverte">Ouvrez votre session de caisse avant toute opération. <Link to={back}>Ouvrir la session</Link></Alert>
      )}
      {session.data && canOperate(register, 'deposit') && outlet.status === 'active'
        ? <DepositFlow outlet={outlet} register={register} back={back} />
        : <Link to={back} className="pos-back">Retour à la caisse</Link>}
    </div>
  );
}

function DepositFlow({ outlet, register, back }: { outlet: PosOutlet; register: PosMyRegister; back: string }) {
  const lookup = useCustomerLookup(outlet.id, register.id);
  const deposit = useDeposit(outlet.id, register.id);
  const [step, setStep] = useState<Step>('phone');
  const [phone, setPhone] = useState('');
  const [customer, setCustomer] = useState<PosCustomer | null>(null);
  const [digits, setDigits] = useState('');
  const [receipt, setReceipt] = useState<PosDepositReceipt | null>(null);
  const [lookupError, setLookupError] = useState<unknown>(null);
  // Dernier envoi sans issue connue : seul « Réessayer » (même clé) est proposé, le montant ne se modifie plus.
  const [uncertain, setUncertain] = useState(false);
  // Clé du dépôt en cours : créée au récapitulatif, gardée jusqu'à une réponse du serveur.
  const key = useRef<string>(newIdempotencyKey());
  const sending = useRef(false);

  function restart(error: unknown = null) {
    setStep('phone'); setPhone(''); setCustomer(null); setDigits(''); setReceipt(null); setLookupError(error); setUncertain(false);
    lookup.reset(); deposit.reset();
    key.current = newIdempotencyKey();
  }

  function search() {
    setLookupError(null);
    lookup.mutate(phone, { onSuccess: (c) => { setCustomer(c); setStep('confirm'); } });
  }

  function confirmDeposit() {
    // Double clic : le second est ignoré tant que le premier n'a pas de réponse (et le bouton est désactivé).
    if (!customer || sending.current) return;
    sending.current = true;
    deposit.mutate({ customerToken: customer.customer_token, amountMinor: amountMinor(digits), idempotencyKey: key.current }, {
      onSuccess: (r) => { setUncertain(false); setReceipt(r); setStep('receipt'); },
      onError: (e) => {
        if (needsNewLookup(e)) return restart(e);
        // Issue inconnue (réseau, « en cours », 5xx…) : même clé, rejouable sans risque. Refus certain : nouvelle intention.
        if (outcomeUnknown(e)) { setUncertain(true); return; }
        setUncertain(false);
        key.current = newIdempotencyKey();
      },
      onSettled: () => { sending.current = false; },
    });
  }

  const money = (minor: number) => formatMoney({ minor, currency: outlet.currency });

  if (step === 'phone') {
    return (
      <section className="pos-panel stack" aria-label="Téléphone du client">
        <h2>Téléphone du client</h2>
        <p className="pos-amount"><output aria-label="Téléphone saisi">{phone.padEnd(8, '·').replace(/^(.{4})/, '$1 ')}</output></p>
        <NumericKeypad value={phone} onChange={setPhone} maxLength={8} label="Téléphone du client" disabled={lookup.isPending} />
        <PosErrorAlert error={lookupError ?? lookup.error} />
        <Button className="pos-big" block loading={lookup.isPending} disabled={phone.length !== 8} onClick={search}>Chercher le compte</Button>
        <Link to={back} className="pos-back">Retour à la caisse</Link>
      </section>
    );
  }

  if (step === 'confirm' && customer) {
    return (
      <section className="pos-panel stack" aria-label="Confirmation du client">
        <h2>Le client confirme-t-il son compte ?</h2>
        <p className="pos-customer"><strong>{customer.display_name}</strong><span>{customer.phone_masked}</span></p>
        <Button className="pos-big" block onClick={() => setStep('amount')}>Oui, c’est bien son compte</Button>
        <Button variant="secondary" className="pos-big" block onClick={() => restart()}>Non, chercher un autre numéro</Button>
      </section>
    );
  }

  if (step === 'amount' && customer) {
    return (
      <section className="pos-panel stack" aria-label="Montant du dépôt">
        <h2>Montant remis par {customer.display_name}</h2>
        <AmountPad label="Montant du dépôt" digits={digits} onChange={setDigits} currency={outlet.currency} />
        <Button className="pos-big" block disabled={digits === ''} onClick={() => { key.current = newIdempotencyKey(); setStep('review'); }}>Continuer</Button>
        <Button variant="ghost" block onClick={() => setStep('confirm')}>Retour</Button>
      </section>
    );
  }

  if (step === 'review' && customer) {
    return (
      <section className="pos-panel stack" aria-label="Récapitulatif du dépôt">
        <h2>Vérifiez avant de confirmer</h2>
        <dl className="pos-summary">
          <dt>Client</dt><dd>{customer.display_name} · {customer.phone_masked}</dd>
          <dt>Montant</dt><dd className="pos-strong">{money(amountMinor(digits))}</dd>
          <dt>Caisse</dt><dd>{register.code} · {outlet.name}</dd>
        </dl>
        <PosErrorAlert error={deposit.error} />
        {uncertain && <p className="muted small">Le dépôt est peut-être déjà passé. Réessayez : il ne sera pas compté deux fois, et le reçu s’affichera s’il est enregistré.</p>}
        <Button className="pos-big" block loading={deposit.isPending} onClick={confirmDeposit}>{uncertain ? 'Réessayer le dépôt' : 'Confirmer le dépôt'}</Button>
        <Button variant="ghost" block disabled={deposit.isPending || uncertain} onClick={() => { deposit.reset(); setStep('amount'); }}>Modifier le montant</Button>
      </section>
    );
  }

  if (step === 'receipt' && receipt) {
    return (
      <section className="pos-panel stack" aria-label="Reçu du dépôt">
        <Alert tone="success" title="Dépôt enregistré">Le compte du client est crédité.</Alert>
        <dl className="pos-summary pos-receipt">
          <dt>Référence</dt><dd><code>{receipt.reference}</code></dd>
          <dt>Date</dt><dd>{new Date(receipt.created_at).toLocaleString('fr-FR')}</dd>
          <dt>Point de vente</dt><dd>{receipt.outlet.name} ({receipt.outlet.code})</dd>
          <dt>Caisse</dt><dd>{receipt.register.code}</dd>
          <dt>Caissier</dt><dd>{receipt.cashier.name}</dd>
          <dt>Client</dt><dd>{receipt.customer.display_name} · {receipt.customer.phone_masked}</dd>
          <dt>Montant</dt><dd className="pos-strong">{formatMoney({ minor: receipt.amount_minor, currency: receipt.currency })}</dd>
        </dl>
        <PrintButton label="Imprimer un reçu (si le client le demande)" block format={paperForProfile(register.print_profile)}
          render={() => <DepositReceiptDoc format={paperForProfile(register.print_profile)} receipt={receipt} />} />
        <PrintHint />
        <Button className="pos-big" block onClick={() => restart()}>Nouveau dépôt</Button>
        <Link to={back} className="pos-back">Retour à la caisse</Link>
      </section>
    );
  }

  return null;
}
