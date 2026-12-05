import { useEffect, useRef, useState, type ComponentProps, type FormEvent } from 'react';
import { useMe } from '../../auth/api/auth';
import { Alert } from '../../../shared/components/Alert';
import { Button } from '../../../shared/components/Button';
import { ErrorAlert } from '../../../shared/components/ErrorAlert';
import { Spinner } from '../../../shared/components/Spinner';
import type { PosOperation } from '../api/pos';
import { OPERATION_LABELS } from '../labels';
import {
  ALL_OPERATIONS, PRINT_PROFILE_LABELS, PRINT_PROFILES, useAssignCashier, useCreateRegister, useOutletBlocks, useOutletRegisters,
  useOutletStaff, useRegisterStatus, useUpdateRegister, type OutletBlock, type OutletRegister, type OutletStaffMember, type PrintProfile,
} from './api';
import { useManagedOutlet } from './useManagedOutlet';
import { TestTicketDoc } from '../print/PosPrintDocs';
import { PrintButton } from '../print/PrintSheet';
import { paperForProfile } from '../print/printing';
import { useGuardedAction } from './useGuardedAction';

const opsText = (ops: PosOperation[]) => (ops.length ? ALL_OPERATIONS.filter((o) => ops.includes(o)).map((o) => OPERATION_LABELS[o]).join(', ') : 'aucune');

/** Caisses du PDV (spec § 4) : création, nom et profil d'impression, activation, caissiers attribués et leurs opérations. */
export function PosManageRegistersPage() {
  const outlet = useManagedOutlet();
  const registers = useOutletRegisters(outlet.id);
  const staff = useOutletStaff(outlet.id);
  const blocks = useOutletBlocks(outlet.id);
  const editable = outlet.status !== 'closed';

  return (
    <div className="stack">
      {editable && <CreateRegister outletId={outlet.id} />}
      {registers.isPending && <div className="pos-state"><Spinner /></div>}
      <ErrorAlert error={registers.error} onRetry={() => registers.refetch()} />
      <ErrorAlert error={staff.error} onRetry={() => staff.refetch()} />
      {registers.data?.length === 0 && <p className="muted">Aucune caisse pour le moment : créez la première ci-dessus.</p>}
      {registers.data?.map((register) => (
        <RegisterPanel
          key={register.id}
          outletId={outlet.id}
          register={register}
          staff={staff.data ?? []}
          blocks={blocks.data?.filter((b) => b.register.id === register.id) ?? []}
          editable={editable}
        />
      ))}
    </div>
  );
}

function CreateRegister({ outletId }: { outletId: string }) {
  const create = useCreateRegister(outletId);
  const action = useGuardedAction();
  const [name, setName] = useState('');
  const [profile, setProfile] = useState<PrintProfile>('desktop_80');
  const [created, setCreated] = useState<string | null>(null);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setCreated(null);
    const ok = await action.run((idempotencyKey) => create.mutateAsync({ name: name.trim(), printProfile: profile, idempotencyKey })
      .then((r) => setCreated(`Caisse ${r.code} créée. Elle est inactive : attribuez-lui un caissier, puis activez-la.`)));
    if (ok) setName('');
  }

  return (
    <section className="pos-panel stack" aria-labelledby="pos-create-register">
      <h2 id="pos-create-register">Nouvelle caisse</h2>
      <form className="stack" onSubmit={submit}>
        <div className="field">
          <label htmlFor="pos-register-name">Nom de la caisse</label>
          <input id="pos-register-name" value={name} maxLength={100} onChange={(e) => setName(e.target.value)} placeholder="ex. Guichet entrée" />
        </div>
        <div className="field">
          <label htmlFor="pos-register-profile">Appareil d’impression</label>
          <select id="pos-register-profile" value={profile} onChange={(e) => setProfile(e.target.value as PrintProfile)}>
            {PRINT_PROFILES.map((p) => <option key={p} value={p}>{PRINT_PROFILE_LABELS[p]}</option>)}
          </select>
        </div>
        <ErrorAlert error={action.error} />
        {created && <Alert tone="success" title="Caisse créée">{created}</Alert>}
        <div><Button type="submit" loading={action.pending} disabled={name.trim().length === 0}>Créer la caisse</Button></div>
      </form>
    </section>
  );
}

function RegisterPanel({ outletId, register, staff, blocks, editable }: {
  outletId: string; register: OutletRegister; staff: OutletStaffMember[]; blocks: OutletBlock[]; editable: boolean;
}) {
  const { data: me } = useMe();
  const outlet = useManagedOutlet();
  const paper = paperForProfile(register.print_profile);
  const assigned = new Set(register.assignments.map((a) => a.user.id));
  const candidates = staff.filter((s) => s.status === 'active' && !assigned.has(s.id) && s.id !== me?.id);

  return (
    <article className="pos-panel stack" aria-label={`Caisse ${register.code}`}>
      <h2>
        {register.code} · {register.name}{' '}
        <span className={`pos-tag ${register.status === 'active' ? 'is-ok' : 'is-off'}`}>{register.status === 'active' ? 'Active' : 'Inactive'}</span>
      </h2>
      <div className="pos-inline-actions">
        <p className="muted small">Impression : {PRINT_PROFILE_LABELS[register.print_profile]}</p>
        {outlet.status !== 'closed' && (
          <PrintButton label="Imprimer un ticket de test" format={paper}
            render={() => <TestTicketDoc format={paper} outlet={outlet} register={register} printedAt={new Date().toISOString()} />} />
        )}
      </div>

      {blocks.map((b) => (
        <Alert key={b.id} tone={b.scope === 'register' ? 'error' : 'warning'} title={b.scope === 'register' ? 'Caisse bloquée par le Super Admin' : `« ${OPERATION_LABELS[b.operation!]} » bloqué par le Super Admin`}>
          Seul le Super Admin peut lever ce blocage.
        </Alert>
      ))}

      <h3 className="pos-subtitle">Caissiers attribués</h3>
      {register.assignments.length === 0 && <p className="muted">Personne : attribuez un caissier ci-dessous.</p>}
      <ul className="pos-assignments">
        {register.assignments.map((a) => (
          <Assignment key={a.user.id} outletId={outletId} registerId={register.id} assignment={a} self={a.user.id === me?.id} editable={editable} />
        ))}
      </ul>

      {editable && <AddAssignment outletId={outletId} registerId={register.id} candidates={candidates} />}
      {editable && <EditRegister outletId={outletId} register={register} />}
      {editable && <RegisterStatus outletId={outletId} register={register} />}
    </article>
  );
}

/** Cases des opérations ; « Consultation » seule = consultation uniquement (spec § 5). */
function OperationChecks({ id, value, onChange }: { id: string; value: PosOperation[]; onChange: (ops: PosOperation[]) => void }) {
  return (
    <fieldset className="pos-checks">
      <legend>Opérations permises</legend>
      {ALL_OPERATIONS.map((op) => (
        <label key={op} htmlFor={`${id}-${op}`}>
          <input
            id={`${id}-${op}`}
            type="checkbox"
            checked={value.includes(op)}
            onChange={() => onChange(value.includes(op) ? value.filter((o) => o !== op) : [...value, op])}
          />
          {OPERATION_LABELS[op]}
        </label>
      ))}
    </fieldset>
  );
}

/**
 * Bouton de l'encadré de confirmation : il apparaît sous le formulaire, parfois hors de l'écran. Il est amené à
 * l'écran et reçoit le focus, pour que l'action ne reste pas en attente sans que l'Admin le voie.
 */
function ConfirmButton(props: ComponentProps<typeof Button>) {
  const box = useRef<HTMLSpanElement>(null);

  useEffect(() => {
    const button = box.current?.querySelector('button');
    button?.scrollIntoView?.({ block: 'center', behavior: 'smooth' });
    button?.focus({ preventScroll: true });
  }, []);

  return <span ref={box} className="pos-confirm"><Button {...props} /></span>;
}

type AssignmentRow = OutletRegister['assignments'][number];

/** Une attribution : changer ses opérations (liste complète, avant/après confirmé) ou la retirer. */
function Assignment({ outletId, registerId, assignment, self, editable }: {
  outletId: string; registerId: string; assignment: AssignmentRow; self: boolean; editable: boolean;
}) {
  const assign = useAssignCashier(outletId, registerId);
  const action = useGuardedAction();
  const [mode, setMode] = useState<'view' | 'edit' | 'confirm-edit' | 'confirm-remove'>('view');
  const [ops, setOps] = useState<PosOperation[]>(assignment.operations);
  const name = assignment.user.name ?? `Compte n° ${assignment.user.id}`;
  const same = ops.length === assignment.operations.length && ops.every((o) => assignment.operations.includes(o));

  async function send(operations: PosOperation[] | null) {
    const ok = await action.run((idempotencyKey) => assign.mutateAsync({ userId: assignment.user.id, operations, idempotencyKey }));
    if (ok) setMode('view');
  }

  function cancel() {
    setMode('view');
    setOps(assignment.operations);
    action.clearError();
  }

  return (
    <li className="stack">
      <div>
        <strong>{name}</strong> : {opsText(assignment.operations)}
        {self && <span className="muted small"> · vous (attribution faite par le Super Admin)</span>}
      </div>
      {editable && !self && mode === 'view' && (
        <div className="pos-inline-actions">
          <Button variant="secondary" onClick={() => setMode('edit')}>Modifier les opérations</Button>
          <Button variant="ghost" onClick={() => setMode('confirm-remove')}>Retirer de la caisse</Button>
        </div>
      )}
      {mode === 'edit' && (
        <div className="stack">
          <OperationChecks id={`pos-ops-${registerId}-${assignment.user.id}`} value={ops} onChange={setOps} />
          <div className="pos-inline-actions">
            <Button disabled={ops.length === 0 || same} onClick={() => setMode('confirm-edit')}>Continuer</Button>
            <Button variant="ghost" onClick={cancel}>Annuler</Button>
          </div>
          {ops.length === 0 && <p className="muted small">Cochez au moins une opération, ou retirez le caissier de la caisse.</p>}
        </div>
      )}
      {mode === 'confirm-edit' && (
        <Alert tone="warning" title={`Confirmer les opérations de ${name}`}>
          <p>Avant : {opsText(assignment.operations)}</p>
          <p>Après : <strong>{opsText(ops)}</strong></p>
          <div className="pos-inline-actions">
            <ConfirmButton loading={action.pending} onClick={() => send(ops)}>Confirmer</ConfirmButton>
            <Button variant="ghost" onClick={cancel}>Annuler</Button>
          </div>
        </Alert>
      )}
      {mode === 'confirm-remove' && (
        <Alert tone="warning" title={`Retirer ${name} de cette caisse ?`}>
          <p>Impossible tant qu’il a une session ouverte sur cette caisse : elle doit d’abord être fermée.</p>
          <div className="pos-inline-actions">
            <ConfirmButton variant="danger" loading={action.pending} onClick={() => send(null)}>Retirer</ConfirmButton>
            <Button variant="ghost" onClick={cancel}>Annuler</Button>
          </div>
        </Alert>
      )}
      <ErrorAlert error={action.error} />
    </li>
  );
}

/** Nouvelle attribution : caissiers actifs de ce PDV seulement, jamais l'Admin lui-même (refusé et audité par l'API). */
function AddAssignment({ outletId, registerId, candidates }: { outletId: string; registerId: string; candidates: OutletStaffMember[] }) {
  const assign = useAssignCashier(outletId, registerId);
  const action = useGuardedAction();
  const [userId, setUserId] = useState('');
  const [ops, setOps] = useState<PosOperation[]>(['view']);
  const [confirming, setConfirming] = useState(false);
  const chosen = candidates.find((c) => c.id === userId);

  if (candidates.length === 0) {
    return <p className="muted small">Aucun autre caissier actif à attribuer. Les comptes caissiers sont créés et rattachés au PDV par le Super Admin.</p>;
  }

  async function send() {
    const ok = await action.run((idempotencyKey) => assign.mutateAsync({ userId, operations: ops, idempotencyKey }));
    if (ok) {
      setUserId('');
      setOps(['view']);
      setConfirming(false);
    }
  }

  return (
    <details className="pos-details">
      <summary>Attribuer un caissier</summary>
      <div className="stack">
        <div className="field">
          <label htmlFor={`pos-add-${registerId}`}>Caissier</label>
          <select id={`pos-add-${registerId}`} value={userId} onChange={(e) => { setUserId(e.target.value); setConfirming(false); }}>
            <option value="">Choisir…</option>
            {candidates.map((c) => <option key={c.id} value={c.id}>{c.name ?? `Compte n° ${c.id}`}</option>)}
          </select>
        </div>
        <OperationChecks id={`pos-add-ops-${registerId}`} value={ops} onChange={(v) => { setOps(v); setConfirming(false); }} />
        {!confirming && <div><Button disabled={!chosen || ops.length === 0} onClick={() => setConfirming(true)}>Continuer</Button></div>}
        {confirming && chosen && (
          <Alert tone="warning" title={`Attribuer cette caisse à ${chosen.name ?? `n° ${chosen.id}`} ?`}>
            <p>Opérations : <strong>{opsText(ops)}</strong></p>
            <div className="pos-inline-actions">
              <ConfirmButton loading={action.pending} onClick={send}>Confirmer</ConfirmButton>
              <Button variant="ghost" onClick={() => setConfirming(false)}>Annuler</Button>
            </div>
          </Alert>
        )}
        <ErrorAlert error={action.error} />
      </div>
    </details>
  );
}

/** Nom et appareil d'impression : seules les valeurs changées partent. */
function EditRegister({ outletId, register }: { outletId: string; register: OutletRegister }) {
  const update = useUpdateRegister(outletId, register.id);
  const action = useGuardedAction();
  const [name, setName] = useState(register.name);
  const [profile, setProfile] = useState<PrintProfile>(register.print_profile);
  const [saved, setSaved] = useState(false);
  const changes = {
    ...(name.trim() !== register.name ? { name: name.trim() } : {}),
    ...(profile !== register.print_profile ? { print_profile: profile } : {}),
  };
  const id = `pos-edit-${register.id}`;

  async function submit(e: FormEvent) {
    e.preventDefault();
    setSaved(await action.run((idempotencyKey) => update.mutateAsync({ changes, idempotencyKey })));
  }

  return (
    <details className="pos-details">
      <summary>Nom et appareil d’impression</summary>
      <form className="stack" onSubmit={submit}>
        <div className="field">
          <label htmlFor={`${id}-name`}>Nom de la caisse</label>
          <input id={`${id}-name`} value={name} maxLength={100} onChange={(e) => { setName(e.target.value); setSaved(false); }} />
        </div>
        <div className="field">
          <label htmlFor={`${id}-profile`}>Appareil d’impression</label>
          <select id={`${id}-profile`} value={profile} onChange={(e) => { setProfile(e.target.value as PrintProfile); setSaved(false); }}>
            {PRINT_PROFILES.map((p) => <option key={p} value={p}>{PRINT_PROFILE_LABELS[p]}</option>)}
          </select>
        </div>
        <ErrorAlert error={action.error} />
        {saved && <Alert tone="success" title="Enregistré">La caisse est à jour.</Alert>}
        <div><Button type="submit" variant="secondary" loading={action.pending} disabled={Object.keys(changes).length === 0 || name.trim().length === 0}>Enregistrer</Button></div>
      </form>
    </details>
  );
}

/** Activer ou désactiver la caisse, après confirmation. */
function RegisterStatus({ outletId, register }: { outletId: string; register: OutletRegister }) {
  const status = useRegisterStatus(outletId, register.id);
  const action = useGuardedAction();
  const [confirming, setConfirming] = useState(false);
  const active = register.status === 'active';

  async function send() {
    if (await action.run((idempotencyKey) => status.mutateAsync({ status: active ? 'inactive' : 'active', idempotencyKey }))) setConfirming(false);
  }

  return (
    <div className="stack">
      {!confirming && (
        <div><Button variant={active ? 'danger' : 'primary'} onClick={() => setConfirming(true)}>{active ? 'Désactiver la caisse' : 'Activer la caisse'}</Button></div>
      )}
      {confirming && (
        <Alert tone="warning" title={active ? `Désactiver la caisse ${register.code} ?` : `Activer la caisse ${register.code} ?`}>
          <p>{active ? 'Plus aucune opération ne sera possible sur cette caisse.' : 'Les caissiers attribués pourront ouvrir une session et faire leurs opérations permises.'}</p>
          <div className="pos-inline-actions">
            <ConfirmButton variant={active ? 'danger' : 'primary'} loading={action.pending} onClick={send}>Confirmer</ConfirmButton>
            <Button variant="ghost" onClick={() => { setConfirming(false); action.clearError(); }}>Annuler</Button>
          </div>
        </Alert>
      )}
      <ErrorAlert error={action.error} />
    </div>
  );
}
