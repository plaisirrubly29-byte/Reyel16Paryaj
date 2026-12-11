import { Link } from 'react-router-dom';
import { Alert } from '../../../shared/components/Alert';
import { ErrorAlert } from '../../../shared/components/ErrorAlert';
import { Spinner } from '../../../shared/components/Spinner';
import { useMyRegisters, usePosOutlets, type PosMyRegister, type PosOutlet } from '../api/pos';

/** Accueil de l'espace Caissier : PDV du compte et ses caisses attribuées, avec leur état. */
export function PosHomePage() {
  const outlets = usePosOutlets();

  if (outlets.isPending) return <div className="pos-state"><Spinner /></div>;
  if (outlets.isError) return <ErrorAlert error={outlets.error} onRetry={() => outlets.refetch()} />;
  if (outlets.data.length === 0) return <Alert tone="info" title="Aucun point de vente">Votre compte n’est rattaché à aucun point de vente.</Alert>;

  return (
    <div className="stack">
      <h1 className="pos-title">Choisissez votre caisse</h1>
      {outlets.data.map((outlet) => <OutletRegisters key={outlet.id} outlet={outlet} />)}
    </div>
  );
}

function OutletRegisters({ outlet }: { outlet: PosOutlet }) {
  const registers = useMyRegisters(outlet.id);

  return (
    <section className="pos-outlet" aria-label={outlet.name}>
      <h2>{outlet.name} <span className="muted">({outlet.code})</span></h2>
      {outlet.role === 'pos_admin' && (
        <Link to={`/pos/outlets/${outlet.id}/manage`} className="pos-manage-link">Gérer ce point de vente</Link>
      )}
      {outlet.status !== 'active' && <Alert tone="warning" title="Point de vente non ouvert">Aucune opération n’est possible pour le moment.</Alert>}
      {registers.isPending && <Spinner />}
      {registers.isError && <ErrorAlert error={registers.error} onRetry={() => registers.refetch()} />}
      {registers.data?.length === 0 && <p className="muted">Aucune caisse ne vous est attribuée dans ce point de vente.</p>}
      <div className="pos-register-grid">
        {registers.data?.map((register) => (
          <Link key={register.id} to={`/pos/outlets/${outlet.id}/registers/${register.id}`} className="pos-register-card">
            <strong>{register.code}</strong>
            <span>{register.name}</span>
            <span className={`pos-tag ${registerTone(register)}`}>{registerState(register)}</span>
          </Link>
        ))}
      </div>
    </section>
  );
}

function registerState(register: PosMyRegister): string {
  if (register.status !== 'active') return 'Désactivée';
  if (register.blocked.register) return 'Bloquée';
  return 'Disponible';
}

function registerTone(register: PosMyRegister): string {
  return register.status === 'active' && !register.blocked.register ? 'is-ok' : 'is-off';
}
