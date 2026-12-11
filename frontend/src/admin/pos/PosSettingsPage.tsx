import { useState } from 'react';
import { DataTable, type Column } from '../../shared/components/DataTable';
import { ErrorAlert } from '../../shared/components/ErrorAlert';
import { Pagination } from '../../shared/components/Pagination';
import { Spinner } from '../../shared/components/Spinner';
import { formatMoney } from '../../shared/format/money';
import { useMe } from '../../features/auth/api/auth';
import { dateTime } from '../api/events';
import { PageHeader } from '../components/PageHeader';
import { ReasonForm } from '../components/ReasonForm';
import { parseGourdes, usePosSettings, usePosSettingVersions, useUpdatePosSettings, type PosSettingItem, type PosSettingsData, type PosSettingVersion } from './api';
import { PosAdminNav, PosErrorState } from './components';

const CURRENCY = 'HTG';

/** Valeur lisible : montant, nombre, ou « non fixé ». */
function show(type: 'money' | 'integer' | null, value: number | null) {
  if (value === null) return 'Non fixé';
  return type === 'money' ? formatMoney({ minor: value, currency: CURRENCY }) : String(value);
}

/** Valeur affichée dans le champ : gourdes pour un montant (« 1500 » ou « 1500.50 »), entier sinon. */
function toInput(item: PosSettingItem): string {
  if (item.value === null) return '';
  if (item.type !== 'money') return String(item.value);
  return item.value % 100 === 0 ? String(item.value / 100) : (item.value / 100).toFixed(2);
}

/** Saisie → valeur de l'API, ou undefined si invalide. */
function fromInput(item: PosSettingItem, raw: string, unset: boolean): number | null | undefined {
  if (unset) return item.nullable ? null : undefined;
  const value = item.type === 'money' ? parseGourdes(raw) : /^\d+$/.test(raw.trim()) ? Number(raw.trim()) : null;
  if (value === null || value < item.min || value > item.max) return undefined;
  return value;
}

const versionColumns: Column<PosSettingVersion>[] = [
  { key: 'version', header: 'Version', render: (v) => <span className="mono">v{v.version}</span> },
  {
    key: 'changes',
    header: 'Changements',
    render: (v) => (
      <ul className="small">
        {v.changes.map((c) => <li key={c.key}>{c.label} : {show(c.type, c.from)} → <strong>{show(c.type, c.to)}</strong></li>)}
      </ul>
    ),
  },
  { key: 'reason', header: 'Motif', render: (v) => v.reason },
  { key: 'by', header: 'Par', render: (v) => <div className="cell-stack"><span>{v.created_by.name ?? `n° ${v.created_by.id}`}</span><span className="muted small">{dateTime(v.created_at)}</span></div> },
];

/** Paramètres des points de vente (V2-H08) : lecture avec pos.view, nouvelle version avec motif (pos.manage). */
export function PosSettingsPage() {
  const { data: me } = useMe();
  const settings = usePosSettings();
  const [page, setPage] = useState(1);
  const versions = usePosSettingVersions(page);
  const s = settings.data;

  return (
    <section className="admin-page">
      <PageHeader title="Paramètres des points de vente" subtitle="Seuils et délais communs à tous les PDV. Chaque modification crée une nouvelle version, avec son motif ; rien n’est effacé." />
      <PosAdminNav />

      {settings.isPending && <div className="table-state"><Spinner /></div>}
      {settings.error && <PosErrorState error={settings.error} onRetry={() => settings.refetch()} list />}

      {s && (
        <div className="detail-grid">
          <section className="admin-card">
            <h2 className="card-title">En vigueur {s.version > 0 && <span className="muted">· version {s.version}</span>}</h2>
            <dl className="details">
              {s.items.map((item) => (
                <div key={item.key} style={{ display: 'contents' }}>
                  <dt>{item.label}</dt>
                  <dd>
                    {show(item.type, item.value)}
                    {item.value === null && item.unset_behaviour && <><br /><small className="muted">{item.unset_behaviour}</small></>}
                  </dd>
                </div>
              ))}
            </dl>
            {s.updated_at && <p className="muted small">Modifiés le {dateTime(s.updated_at)} par {s.updated_by?.name ?? '—'}.</p>}
          </section>
          {me?.permissions.includes('pos.manage') && <EditSettings settings={s} />}
        </div>
      )}

      {s && (
        <section className="admin-card stack" aria-labelledby="pos-settings-history">
          <h2 id="pos-settings-history" className="card-title">Historique</h2>
          <ErrorAlert error={versions.error} onRetry={() => versions.refetch()} />
          <DataTable caption="Versions des paramètres" columns={versionColumns} rows={versions.data?.data} rowKey={(v) => v.id} loading={versions.isFetching} empty="Aucune modification : les valeurs par défaut s’appliquent." />
          <Pagination meta={versions.data?.meta} onPage={setPage} />
        </section>
      )}
    </section>
  );
}

/** Seules les valeurs changées partent, sur la version lue : si elle a bougé entre-temps, l'API répond 409 (settings_changed). */
function EditSettings({ settings }: { settings: PosSettingsData }) {
  const update = useUpdatePosSettings();
  const [raw, setRaw] = useState<Record<string, string>>(() => Object.fromEntries(settings.items.map((i) => [i.key, toInput(i)])));
  const [unset, setUnset] = useState<Record<string, boolean>>(() => Object.fromEntries(settings.items.map((i) => [i.key, i.value === null])));

  const parsed = settings.items.map((item) => ({ item, value: fromInput(item, raw[item.key] ?? '', unset[item.key] ?? false) }));
  const invalid = parsed.filter((p) => p.value === undefined).map((p) => p.item.key);
  const changes = Object.fromEntries(parsed.filter((p) => p.value !== undefined && p.value !== p.item.value).map((p) => [p.item.key, p.value as number | null]));
  const changed = Object.keys(changes).length;

  return (
    <section className="admin-card">
      <ReasonForm
        id="pos-settings"
        title="Modifier"
        description="Montants en gourdes. Les valeurs doivent suivre les avis juridiques (D-22) avant l’ouverture du premier PDV."
        submitLabel={changed > 1 ? `Enregistrer ${changed} changements` : 'Enregistrer'}
        incomplete={invalid.length > 0 || changed === 0}
        successMessage="Nouvelle version enregistrée."
        onSubmit={(reason, idempotencyKey) => update.mutateAsync({ values: changes, baseVersion: settings.version, reason, idempotencyKey })}
      >
        {settings.items.map((item) => {
          const id = `pos-setting-${item.key}`;
          const bad = invalid.includes(item.key);
          return (
            <div key={item.key} className={['field', bad && 'field-invalid'].filter(Boolean).join(' ')}>
              <label htmlFor={id}>{item.label}{item.type === 'money' && ` (${CURRENCY})`}</label>
              <input
                id={id}
                inputMode={item.type === 'money' ? 'decimal' : 'numeric'}
                value={raw[item.key] ?? ''}
                disabled={unset[item.key]}
                onChange={(e) => setRaw((r) => ({ ...r, [item.key]: e.target.value }))}
              />
              {item.nullable && (
                <div className="setting-toggle">
                  <input id={`${id}-unset`} type="checkbox" checked={unset[item.key] ?? false} onChange={(e) => setUnset((u) => ({ ...u, [item.key]: e.target.checked }))} />
                  <label htmlFor={`${id}-unset`}>Non fixé{item.unset_behaviour && ` — ${item.unset_behaviour}`}</label>
                </div>
              )}
              {bad && (
                <small className="field-error">
                  Valeur entre {show(item.type, item.min)} et {show(item.type, item.max)}{item.type === 'money' ? ' (ex. 1500 ou 1500.50)' : ''}.
                </small>
              )}
            </div>
          );
        })}
      </ReasonForm>
    </section>
  );
}
