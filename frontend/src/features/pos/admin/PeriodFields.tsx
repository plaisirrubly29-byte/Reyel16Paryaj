/** Champs « Du » et « Au » d'un filtre : le jour de fin est inclus en entier par le serveur. */
export function PeriodFields({ id, from, to, onFrom, onTo }: {
  id: string; from: string; to: string; onFrom: (v: string) => void; onTo: (v: string) => void;
}) {
  const reversed = from !== '' && to !== '' && to < from;

  return (
    <>
      <div className="field">
        <label htmlFor={`${id}-from`}>Du</label>
        <input id={`${id}-from`} type="date" value={from} onChange={(e) => onFrom(e.target.value)} />
      </div>
      <div className={['field', reversed && 'field-invalid'].filter(Boolean).join(' ')}>
        <label htmlFor={`${id}-to`}>Au (inclus)</label>
        <input id={`${id}-to`} type="date" value={to} onChange={(e) => onTo(e.target.value)} />
        {reversed && <small className="field-error">La date de fin est avant la date de début : elle est ignorée.</small>}
      </div>
    </>
  );
}
