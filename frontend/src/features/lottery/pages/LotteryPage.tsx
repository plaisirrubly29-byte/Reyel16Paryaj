import { useEffect, useRef, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { SportsSidebar } from '../../catalogue/components/SportsSidebar';
import { Alert } from '../../../shared/components/Alert';
import { Icon } from '../../../shared/components/Icon';
import { Spinner } from '../../../shared/components/Spinner';
import { ApiError } from '../../../shared/api/client';
import { ErrorAlert } from '../../../shared/components/ErrorAlert';
import { useLotteryDraws, useLotteryGames, useLotteryResults, type LotteryDraw, type LotterySales } from '../api/lottery';
import { LotteryBalls } from '../components/LotteryBalls';
import { LotterySlip } from '../components/LotterySlip';
import { formatCountdown, formatDrawMoment, formatResultDate } from '../format';

/** Tirage proposé par défaut : celui qui ferme le plus tôt. */
function soonest(draws: LotteryDraw[]): LotteryDraw | undefined {
  return [...draws]
    .filter((d) => d.next_draw_at)
    .sort((a, b) => Date.parse(a.next_draw_at!) - Date.parse(b.next_draw_at!))[0] ?? draws[0];
}

/**
 * Borlette : les tirages du jour (heure, temps restant, dernières boules sorties), puis pour le tirage choisi
 * l'historique des résultats et la fiche pour jouer. Le tirage choisi reste dans l'URL (?tirage=NYM).
 *
 * Avec les vrais tirages (19 en production), la fiche est loin sous la liste : un clic sur un tirage amène la page
 * jusqu'à sa fiche (16/12, « le bouton ne marche pas »). À l'arrivée sur la page, rien ne bouge.
 */
export function LotteryPage() {
  const draws = useLotteryDraws();
  const [params, setParams] = useSearchParams();
  const list = draws.data ?? [];
  const selected = list.find((d) => d.key === params.get('tirage')) ?? soonest(list);
  const slipRef = useRef<HTMLDivElement>(null);
  /** Tirage cliqué dont la fiche reste à montrer (null : pas de défilement en attente). */
  const [jumpTo, setJumpTo] = useState<string | null>(null);

  function select(key: string) {
    const p = new URLSearchParams(params);
    p.set('tirage', key);
    setParams(p, { replace: true });
    setJumpTo(key);
  }

  // Après l'affichage de la fiche du tirage cliqué : on descend jusqu'à elle (sans animation si l'appareil le demande).
  useEffect(() => {
    if (jumpTo === null || selected?.key !== jumpTo) return;
    const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;
    slipRef.current?.scrollIntoView?.({ block: 'start', behavior: reduce ? 'auto' : 'smooth' });
    setJumpTo(null);
  }, [jumpTo, selected?.key]);

  return (
    <div className="sportsbook">
      <SportsSidebar />

      <div className="sportsbook-main lottery">
        <section className="lottery-hero" aria-labelledby="lottery-title">
          <span className="lottery-hero-icon" aria-hidden="true"><Icon name="lottery" size={30} /></span>
          <div>
            <h1 id="lottery-title">Borlette</h1>
            <p>Tirages des États-Unis (New York, Floride, Texas, Géorgie…), résultats publiés en direct. Choisissez un tirage : sa fiche s&apos;ouvre pour jouer.</p>
          </div>
        </section>

        {draws.isPending ? (
          <Spinner label="Chargement des tirages…" />
        ) : list.length === 0 ? (
          <Alert tone="info" title="Borlette indisponible">
            <p>Aucun tirage n&apos;est proposé pour le moment. Revenez un peu plus tard.</p>
          </Alert>
        ) : (
          <>
            <ul className="lottery-draws" aria-label="Tirages">
              {list.map((d) => (
                <li key={d.key}>
                  <button
                    type="button"
                    className={`lottery-draw${d.key === selected?.key ? ' active' : ''}`}
                    aria-pressed={d.key === selected?.key}
                    onClick={() => select(d.key)}
                  >
                    <span className="lottery-draw-head">
                      <strong className="lottery-draw-name">{d.name}</strong>
                      <span className="lottery-draw-time"><Icon name="clock" size={14} /> {d.draw_time}</span>
                    </span>
                    {d.next_draw_at && (
                      <span className="lottery-draw-next">
                        Prochain : {formatDrawMoment(d.next_draw_at, d.timezone)}
                        <span className="lottery-draw-countdown">dans {formatCountdown(d.next_draw_at)}</span>
                      </span>
                    )}
                    {d.latest_result ? (
                      <span className="lottery-draw-result">
                        <span className="lottery-draw-date">{formatResultDate(d.latest_result.date)}</span>
                        <LotteryBalls result={d.latest_result} />
                      </span>
                    ) : (
                      <span className="lottery-draw-none">Pas encore de résultat publié</span>
                    )}
                  </button>
                </li>
              ))}
            </ul>

            {selected && (
              <div className="lottery-detail">
                <LotteryHistory draw={selected} />
                <div className="lottery-slip-area" ref={slipRef}>
                  <SlipArea draw={selected} />
                </div>
              </div>
            )}
          </>
        )}
      </div>
    </div>
  );
}

/** Vente fermée côté serveur (borlette coupée : 404) : même affichage que sales_open false. */
const SALES_CLOSED: LotterySales = { sales_open: false, close_before_minutes: 0, max_plays_per_ticket: 1, games: [] };

/** Fiche du tirage choisi, une fois connues les conditions de vente (GET /lottery/games). */
function SlipArea({ draw }: { draw: LotteryDraw }) {
  const games = useLotteryGames();
  if (games.isPending) return <Spinner label="Chargement de la fiche…" />;
  if (games.isError && !(games.error instanceof ApiError && games.error.status === 404)) {
    return <ErrorAlert error={games.error} onRetry={() => games.refetch()} />;
  }
  return <LotterySlip key={draw.key} draw={draw} sales={games.data ?? SALES_CLOSED} />;
}

/** Derniers résultats publiés d'un tirage. */
function LotteryHistory({ draw }: { draw: LotteryDraw }) {
  const results = useLotteryResults(draw.key);
  const list = results.data?.data ?? [];

  return (
    <section className="lottery-history" aria-labelledby="lottery-history-title">
      <h2 id="lottery-history-title">Résultats : {draw.name}</h2>
      {results.isPending ? (
        <Spinner label="Chargement des résultats…" />
      ) : list.length === 0 ? (
        <p className="lottery-empty">Aucun résultat publié pour ce tirage pour l&apos;instant.</p>
      ) : (
        <ol className="lottery-history-list">
          {list.map((r) => (
            <li key={`${r.draw.key}-${r.date}`}>
              <span className="lottery-history-date">{formatResultDate(r.date)}</span>
              <LotteryBalls result={r} />
            </li>
          ))}
        </ol>
      )}
    </section>
  );
}
