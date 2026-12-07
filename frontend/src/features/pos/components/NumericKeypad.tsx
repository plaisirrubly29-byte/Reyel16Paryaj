import { useEffect } from 'react';

type Props = {
  /** Chiffres saisis (texte, sans séparateur). */
  value: string;
  onChange: (value: string) => void;
  maxLength: number;
  /** Nom du pavé pour les lecteurs d'écran (« Montant », « Téléphone du client »). */
  label: string;
  /** Touche « 00 » (montants) ; absente pour un numéro de téléphone. */
  doubleZero?: boolean;
  /** Garde les zéros en tête (code de retrait : « 012… » est un autre code que « 12… ») ; retirés pour un montant. */
  leadingZeros?: boolean;
  disabled?: boolean;
};

/**
 * Pavé numérique tactile du guichet (spec § 8) : grandes touches, rien au survol, utilisable au doigt sur le
 * terminal H10 comme à la souris ; le clavier physique de l'ordinateur marche aussi (chiffres, Retour arrière, Échap).
 */
export function NumericKeypad({ value, onChange, maxLength, label, doubleZero = false, leadingZeros = false, disabled = false }: Props) {
  function press(key: string) {
    if (disabled) return;
    if (key === 'back') return onChange(value.slice(0, -1));
    if (key === 'clear') return onChange('');
    if (leadingZeros) {
      if (value.length + key.length <= maxLength) onChange(value + key);
      return;
    }
    const next = (value === '0' ? '' : value) + key;
    if (next.length <= maxLength && next !== '00') onChange(next.replace(/^0+(?=\d)/, ''));
  }

  useEffect(() => {
    function onKey(e: KeyboardEvent) {
      if (disabled || e.target instanceof HTMLInputElement || e.target instanceof HTMLTextAreaElement) return;
      if (/^\d$/.test(e.key)) press(e.key);
      else if (e.key === 'Backspace') press('back');
      else if (e.key === 'Escape') press('clear');
    }
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  });

  const keys = ['1', '2', '3', '4', '5', '6', '7', '8', '9', doubleZero ? '00' : 'clear', '0', 'back'];

  return (
    <div className="pos-keypad" role="group" aria-label={label}>
      {keys.map((key) => (
        <button
          key={key}
          type="button"
          className="pos-key"
          disabled={disabled}
          onClick={() => press(key)}
          aria-label={key === 'back' ? 'Effacer le dernier chiffre' : key === 'clear' ? 'Tout effacer' : key}
        >
          {key === 'back' ? '⌫' : key === 'clear' ? 'C' : key}
        </button>
      ))}
    </div>
  );
}
