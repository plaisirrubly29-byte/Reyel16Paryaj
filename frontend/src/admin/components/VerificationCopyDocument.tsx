import { Fragment, type ReactNode } from 'react';
import { formatMoney } from '../../shared/format/money';
import { TICKET_STATUS_LABELS, type VerificationCopy, type VerificationCopyFormat, type VerificationCopyTicket } from '../api/tickets';
import { NOT_CASHABLE, PRINT_LOGOS } from './verificationCopy';
import './verification-copy.css';

const dateTime = (iso: string | null) => (iso ? new Date(iso).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' }) : '—');

type Props = {
  format: VerificationCopyFormat;
  ticket: VerificationCopyTicket;
  /** null pendant l'aperçu : le numéro est attribué par le serveur à l'impression. */
  copy: VerificationCopy['copy'] | null;
};

/**
 * Copie de vérification d'un ticket, une mise en page par papier. Jamais de QR code ni de code de vérification : ce
 * document ne permet pas d'encaisser un gain. La mention « non encaissable » apparaît en haut, en bas et, en A4, en
 * filigrane ; sur papier thermique (pas de filigrane lisible), encadrée entre chaque partie.
 */
export function VerificationCopyDocument({ format, ticket: t, copy }: Props) {
  const thermal = format !== 'a4';
  const money = (m: { minor: number; currency: string } | null) => (m ? formatMoney(m, 'fr-FR') : '—');
  const settled = t.status !== 'pending' && t.status !== 'awaiting';

  const sections: { title: string; body: ReactNode }[] = [
    {
      title: 'Ticket',
      body: (
        <dl className="vc-rows">
          <Row label="Référence" value={<span className="vc-mono">{t.reference}</span>} />
          <Row label="Type" value={t.type === 'single' ? 'Pari simple' : `Combiné (${t.selections.length} sélections)`} />
          <Row label="Placé le" value={dateTime(t.placed_at)} />
          <Row label="Joueur" value={`${t.player.name ?? '—'} · compte ${t.player.account}`} />
        </dl>
      ),
    },
    {
      title: 'Sélections',
      body: (
        <ol className="vc-selections">
          {t.selections.map((s, i) => (
            <li key={i}>
              <strong>{s.event.name}</strong> <span className="vc-muted">({dateTime(s.event.starts_at)})</span>
              <br />
              {s.market.name} : {s.selection.label} · cote {s.odds} · {TICKET_STATUS_LABELS[s.status]}
            </li>
          ))}
        </ol>
      ),
    },
    {
      title: 'Montants',
      body: (
        <dl className="vc-rows">
          <Row label="Mise" value={money(t.stake)} />
          <Row label="Cote totale" value={t.total_odds} />
          <Row label="Gain potentiel" value={money(t.potential_payout)} />
        </dl>
      ),
    },
    {
      title: 'Statut actuel',
      body: (
        <dl className="vc-rows">
          <Row label="Statut" value={<strong>{TICKET_STATUS_LABELS[t.status]}</strong>} />
          <Row label="Réglé le" value={settled ? dateTime(t.settled_at) : 'En attente des résultats'} />
          {settled && <Row label="Gain versé" value={money(t.payout)} />}
          {t.counter_payment ? (
            <>
              <Row label="Payé au comptoir le" value={dateTime(t.counter_payment.paid_at)} />
              <Row label="Caisse" value={t.counter_payment.register} />
              <Row label="Caissier" value={t.counter_payment.cashier} />
            </>
          ) : (
            t.status === 'won' && <Row label="Paiement" value="Crédité sur le portefeuille du joueur au règlement" />
          )}
        </dl>
      ),
    },
  ];

  return (
    <article className={`vc-doc vc-${format}`} aria-label={`Copie de vérification ${t.reference}`}>
      {!thermal && <div className="vc-watermark" aria-hidden="true">{NOT_CASHABLE}</div>}

      <Mention thermal={thermal} />
      <header className="vc-head">
        <img className="vc-logo" src={PRINT_LOGOS[format]} alt="Reyel16 Paryaj" />
        <span>Copie de vérification d'un ticket</span>
      </header>

      {sections.map((s, i) => (
        <Fragment key={s.title}>
          {thermal && i > 0 && <Mention thermal />}
          <section className="vc-section">
            <h2>{s.title}</h2>
            {s.body}
          </section>
        </Fragment>
      ))}

      <footer className="vc-foot">
        <dl className="vc-rows">
          <Row label="Imprimé par" value={copy ? (copy.printed_by.name ?? '—') : '—'} />
          <Row label="Date et heure" value={copy ? dateTime(copy.printed_at) : '—'} />
          <Row label="Copie n°" value={copy ? String(copy.number) : 'attribué à l\'impression'} />
        </dl>
        <p className="vc-small">Ce document ne permet pas d'encaisser un gain.</p>
      </footer>
      <Mention thermal={thermal} />
    </article>
  );
}

function Mention({ thermal }: { thermal: boolean }) {
  return <p className={thermal ? 'vc-mention vc-mention-boxed' : 'vc-mention'}>{NOT_CASHABLE}</p>;
}

function Row({ label, value }: { label: string; value: ReactNode }) {
  return (
    <div className="vc-row">
      <dt>{label}</dt>
      <dd>{value}</dd>
    </div>
  );
}
