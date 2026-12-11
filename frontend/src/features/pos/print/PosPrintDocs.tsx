import { formatMoney } from '../../../shared/format/money';
import type { PosDepositReceipt } from '../api/pos';
import { PrintDoc, PrintHeader, PrintRow } from './PrintSheet';
import { LINE_CHARS, PAPER_LABELS, haitiDateTime, type PaperFormat } from './printing';

/**
 * Reçu de dépôt imprimé (spec § 2.4) : référence, date d'Haïti, PDV, caisse, caissier, client masqué, montant ;
 * jamais le solde. Mêmes données que le reçu à l'écran, renvoyées par le serveur au dépôt.
 */
export function DepositReceiptDoc({ format, receipt }: { format: PaperFormat; receipt: PosDepositReceipt }) {
  return (
    <PrintDoc format={format}>
      <PrintHeader format={format} title="Reçu de dépôt" />
      <dl className="pr-rows">
        <PrintRow label="Référence"><span className="pr-mono">{receipt.reference}</span></PrintRow>
        <PrintRow label="Date">{haitiDateTime(receipt.created_at)}</PrintRow>
        <PrintRow label="Point de vente">{receipt.outlet.name} ({receipt.outlet.code})</PrintRow>
        <PrintRow label="Caisse">{receipt.register.code}</PrintRow>
        <PrintRow label="Caissier">{receipt.cashier.name}</PrintRow>
        <PrintRow label="Client">{receipt.customer.display_name} · {receipt.customer.phone_masked}</PrintRow>
        <PrintRow label="Montant"><span className="pr-amount">{formatMoney({ minor: receipt.amount_minor, currency: receipt.currency })}</span></PrintRow>
      </dl>
      <p className="pr-foot">Montant crédité sur le compte du client. Gardez ce reçu.</p>
    </PrintDoc>
  );
}

/**
 * Ticket de test d'une caisse (spec § 5.3) : à imprimer après chaque changement de profil. La règle numérotée montre
 * si une ligne pleine du papier tient sans être coupée.
 */
export function TestTicketDoc({ format, outlet, register, printedAt }: {
  format: PaperFormat; outlet: { name: string; code: string }; register: { code: string; name: string }; printedAt: string;
}) {
  const width = LINE_CHARS[format];
  const ruler = Array.from({ length: width }, (_, i) => String((i + 1) % 10)).join('');

  return (
    <PrintDoc format={format}>
      <PrintHeader format={format} title="Ticket de test" />
      <p className="pr-mention">TICKET DE TEST — SANS VALEUR</p>
      <dl className="pr-rows">
        <PrintRow label="Point de vente">{outlet.name} ({outlet.code})</PrintRow>
        <PrintRow label="Caisse">{register.code} · {register.name}</PrintRow>
        <PrintRow label="Papier">{PAPER_LABELS[format]}</PrintRow>
        <PrintRow label="Date">{haitiDateTime(printedAt)}</PrintRow>
      </dl>
      <p className="pr-ruler" aria-label={`Règle de ${width} caractères`}>{ruler}</p>
      <p className="pr-foot">Vérifiez : logo net, aucun texte coupé, règle de {width} caractères entière.</p>
    </PrintDoc>
  );
}
