import { useState } from 'react';
import type { PeriodQuery } from '../../../admin/api/dashboard';
import { POS_PERIODS } from './usePosPeriod';

/** Choix de la période des statistiques des PDV (styles du tableau de bord : .period-picker, .segmented). */
export function PosPeriodPicker({ value, onChange }: { value: PeriodQuery; onChange: (p: PeriodQuery) => void }) {
  const [custom, setCustom] = useState(value.period === 'custom');
  const [from, setFrom] = useState(value.from ?? '');
  const [to, setTo] = useState(value.to ?? '');
  const active = custom ? 'custom' : value.period;

  return (
    <div className="period-picker">
      <div className="segmented" role="radiogroup" aria-label="Période">
        {POS_PERIODS.map((p) => (
          <button
            key={p.value}
            type="button"
            role="radio"
            aria-checked={active === p.value}
            className={active === p.value ? 'is-active' : undefined}
            onClick={() => {
              if (p.value === 'custom') { setCustom(true); return; }
              setCustom(false);
              onChange({ period: p.value });
            }}
          >
            {p.label}
          </button>
        ))}
      </div>
      {custom && (
        <form className="period-custom" onSubmit={(e) => { e.preventDefault(); if (from && to) onChange({ period: 'custom', from, to }); }}>
          <label>Du <input type="date" value={from} max={to || undefined} onChange={(e) => setFrom(e.target.value)} required /></label>
          <label>au <input type="date" value={to} min={from || undefined} onChange={(e) => setTo(e.target.value)} required /></label>
          <button type="submit" className="btn btn-secondary btn-sm" disabled={!from || !to}>Appliquer</button>
        </form>
      )}
    </div>
  );
}
