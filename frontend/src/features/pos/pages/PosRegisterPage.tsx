import { useState, type ReactNode } from 'react';
import { Link, useParams } from 'react-router-dom';
import { ApiError, newIdempotencyKey } from '../../../shared/api/client';
import { Alert } from '../../../shared/components/Alert';
import { Button } from '../../../shared/components/Button';
import { ErrorAlert } from '../../../shared/components/ErrorAlert';
import { Spinner } from '../../../shared/components/Spinner';
import { formatMoney } from '../../../shared/format/money';
import {
  canOperate, useCloseSession, useCurrentSession, useMyRegisters, useOpenSession, usePosOutlets,
  type PosMyRegister, type PosOutlet, type PosSession,
} from '../api/pos';
import { amountMinor } from '../amount';
import { AmountPad } from '../components/AmountPad';
import { PosErrorAlert } from '../components/PosErrorAlert';
import { RegisterBanner } from '../components/RegisterBanner';
import { OPERATION_LABELS } from '../labels';

/** PDV et caisse de l'adresse, relus dans les données du compte (une caisse non attribuée n'est pas affichée). */
function useRegisterContext() {
  const { outletId = '', registerId = '' } = useParams();
  const outlets = usePosOutlets();
  const registers = useMyRegisters(outletId);
  const outlet = outlets.data?.find((o) => o.id === outletId);
  const register = registers.data?.find((r) => r.id === registerId);

  return { outletId, registerId, outlet, register, pending: outlets.isPending || registers.isPending, error: outlets.error ?? registers.error, refetch: registers.refetch };
}

/** Garde d'une page de caisse : chargement, erreur, caisse non attribuée. */
export function RegisterGate({ children }: { children: (outlet: PosOutlet, register: PosMyRegister) => ReactNode }) {
  const ctx = useRegisterContext();

  if (ctx.pending) return <div className="pos-state"><Spinner /></div>;
  if (ctx.error) return <ErrorAlert error={ctx.error} onRetry={() => ctx.refetch()} />;
  if (!ctx.outlet || !ctx.register) {
    return (
      <Alert tone="error" title="Caisse non attribuée">
        Cette caisse ne vous est pas attribuée. <Link to="/pos">Choisir une autre caisse</Link>
      </Alert>
    );
  }

  return <>{children(ctx.outlet, ctx.register)}</>;
}

/** Caisse : ouverture de session, opérations autorisées, fermeture à l'aveugle (spec § 8, V2-H09). */
export function PosRegisterPage() {
  return <RegisterGate>{(outlet, register) => <RegisterScreen outlet={outlet} register={register} />}</RegisterGate>;
}

function RegisterScreen({ outlet, register }: { outlet: PosOutlet; register: PosMyRegister }) {
  const session = useCurrentSession(outlet.id, register.id);
  const [closing, setClosing] = useState(false);
  const [closed, setClosed] = useState<PosSession | null>(null);

  return (
    <div className="stack">
      <h1 className="pos-title">Caisse {register.code} <span className="muted">· {outlet.name}</span></h1>
      <RegisterBanner outlet={outlet} register={register} />

      {closed ? (
        <CloseResult session={closed} onDone={() => setClosed(null)} />
      ) : session.isPending ? (
        <div className="pos-state"><Spinner /></div>
      ) : session.isError ? (
        <PosErrorAlert error={session.error} />
      ) : !session.data ? (
        <OpenSession outlet={outlet} register={register} />
      ) : closing ? (
        <CloseSession outlet={outlet} register={register} onCancel={() => setClosing(false)} onClosed={(s) => { setClosing(false); setClosed(s); }} />
      ) : (
        <SessionMenu outlet={outlet} register={register} session={session.data} onClose={() => setClosing(true)} />
      )}
    </div>
  );
}

function OpenSession({ outlet, register }: { outlet: PosOutlet; register: PosMyRegister }) {
  const open = useOpenSession(outlet.id, register.id);
  const [digits, setDigits] = useState('');
  const [key, setKey] = useState(newIdempotencyKey);
  const unavailable = outlet.status !== 'active' || register.status !== 'active';

  function submit() {
    if (open.isPending) return;
    open.mutate({ openingFloatMinor: amountMinor(digits), idempotencyKey: key }, {
      onError: (e) => { if (e instanceof ApiError && e.status !== 0) setKey(newIdempotencyKey()); },
    });
  }

  if (unavailable) {
    return <Alert tone="info" title="Session impossible">La session ne peut pas être ouverte tant que le point de vente et la caisse ne sont pas actifs.</Alert>;
  }

  return (
    <section className="pos-panel stack" aria-label="Ouvrir la session">
      <h2>Ouvrir la session</h2>
      <p className="muted">Comptez les espèces du tiroir et saisissez le fonds d’ouverture.</p>
      <AmountPad label="Fonds d’ouverture" digits={digits} onChange={setDigits} currency={outlet.currency} disabled={open.isPending} />
      <PosErrorAlert error={open.error} />
      <Button className="pos-big" block loading={open.isPending} onClick={submit}>Ouvrir la session</Button>
    </section>
  );
}

function SessionMenu({ outlet, register, session, onClose }: { outlet: PosOutlet; register: PosMyRegister; session: PosSession; onClose: () => void }) {
  const opened = new Date(session.opened_at).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
  const depositAllowed = canOperate(register, 'deposit') && outlet.status === 'active';
  const withdrawalAllowed = canOperate(register, 'withdrawal') && outlet.status === 'active';

  return (
    <section className="pos-panel stack" aria-label="Session ouverte">
      <p className="pos-session-line">
        Session ouverte à {opened} · fonds d’ouverture {formatMoney({ minor: session.opening_float_minor, currency: session.currency })}
      </p>

      <nav className="pos-actions" aria-label="Opérations">
        {depositAllowed && <Link to="deposit" className="pos-action">Dépôt</Link>}
        {withdrawalAllowed && <Link to="withdrawal" className="pos-action">Retrait</Link>}
      </nav>

      {!depositAllowed && !withdrawalAllowed && <OperationUnavailable register={register} outlet={outlet} />}

      <Button variant="secondary" className="pos-big" block onClick={onClose}>Fermer la session</Button>
    </section>
  );
}

/** Pourquoi aucune opération n'est proposée : la raison du dépôt, opération de base du guichet. */
function OperationUnavailable({ register, outlet }: { register: PosMyRegister; outlet: PosOutlet }) {
  if (outlet.status !== 'active' || register.status !== 'active' || register.blocked.register) return null; // déjà dans le bandeau
  if (!register.operations.includes('deposit')) {
    return <Alert tone="info" title="Opération non autorisée">Vous n’avez pas la permission « {OPERATION_LABELS.deposit} » sur cette caisse.</Alert>;
  }
  if (register.blocked.operations.includes('deposit')) {
    return <Alert tone="warning" title="Opération bloquée">Le dépôt est bloqué sur cette caisse par le Super Admin.</Alert>;
  }
  return null;
}

function CloseSession({ outlet, register, onCancel, onClosed }: {
  outlet: PosOutlet; register: PosMyRegister; onCancel: () => void; onClosed: (session: PosSession) => void;
}) {
  const close = useCloseSession(outlet.id, register.id);
  const [digits, setDigits] = useState('');
  const [key, setKey] = useState(newIdempotencyKey);

  function submit() {
    if (close.isPending || digits === '') return;
    close.mutate({ countedMinor: amountMinor(digits), idempotencyKey: key }, {
      onSuccess: onClosed,
      onError: (e) => { if (e instanceof ApiError && e.status !== 0) setKey(newIdempotencyKey()); },
    });
  }

  return (
    <section className="pos-panel stack" aria-label="Fermer la session">
      <h2>Fermer la session</h2>
      <p className="muted">Comptez toutes les espèces du tiroir. Le montant attendu s’affichera après la fermeture.</p>
      <AmountPad label="Espèces comptées" digits={digits} onChange={setDigits} currency={outlet.currency} disabled={close.isPending} />
      <PosErrorAlert error={close.error} />
      <Button className="pos-big" block loading={close.isPending} disabled={digits === ''} onClick={submit}>Fermer la session</Button>
      <Button variant="ghost" block onClick={onCancel} disabled={close.isPending}>Annuler</Button>
    </section>
  );
}

function CloseResult({ session, onDone }: { session: PosSession; onDone: () => void }) {
  const money = (minor: number | null | undefined) => formatMoney({ minor: minor ?? 0, currency: session.currency });

  return (
    <section className="pos-panel stack" aria-label="Session fermée">
      <h2>Session fermée</h2>
      <dl className="pos-summary">
        <dt>Espèces comptées</dt><dd>{money(session.counted_minor)}</dd>
        <dt>Montant attendu</dt><dd>{money(session.expected_minor)}</dd>
        <dt>Écart</dt><dd>{money(session.difference_minor)}</dd>
      </dl>
      {session.close_alert
        ? <Alert tone="warning" title="Écart enregistré">L’écart dépasse la tolérance : il est enregistré et sera vérifié par l’Admin du point de vente.</Alert>
        : <Alert tone="success" title="Caisse équilibrée">L’écart est dans la tolérance.</Alert>}
      <Button className="pos-big" block onClick={onDone}>Terminer</Button>
    </section>
  );
}
