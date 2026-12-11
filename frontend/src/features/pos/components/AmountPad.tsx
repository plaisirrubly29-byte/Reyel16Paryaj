import { formatMoney } from '../../../shared/format/money';
import { amountMinor } from '../amount';
import { NumericKeypad } from './NumericKeypad';

type Props = {
  label: string;
  /** Montant saisi en gourdes entières (chiffres). */
  digits: string;
  onChange: (digits: string) => void;
  currency?: string;
  disabled?: boolean;
};

/** Saisie d'un montant au pavé numérique, affiché en grand (lisible sur le petit écran du H10). */
export function AmountPad({ label, digits, onChange, currency = 'HTG', disabled }: Props) {
  return (
    <div className="pos-amount-pad">
      <p className="pos-amount" aria-live="polite">
        <span className="pos-amount-label">{label}</span>
        <output aria-label={label}>{formatMoney({ minor: amountMinor(digits), currency })}</output>
      </p>
      <NumericKeypad value={digits} onChange={onChange} maxLength={9} label={label} doubleZero disabled={disabled} />
    </div>
  );
}
