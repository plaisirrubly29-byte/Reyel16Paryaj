import { useEffect, useRef, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { Button } from '../../../shared/components/Button';
import './print.css';
import { PRINT_LOGOS, imagesReady, preparePrint, printNow, type PaperFormat } from './printing';

/**
 * En-tête de toute feuille du guichet : logo noir et blanc du papier. Si l'image ne se charge pas, le nom s'imprime
 * en texte, pour que la feuille reste utilisable.
 */
export function PrintHeader({ format, title }: { format: PaperFormat; title: string }) {
  const [logoFailed, setLogoFailed] = useState(false);

  return (
    <header className="pr-head">
      {logoFailed
        ? <p className="pr-brand">Reyel16 Paryaj</p>
        : <img className="pr-logo" src={PRINT_LOGOS[format]} alt="Reyel16 Paryaj" onError={() => setLogoFailed(true)} />}
      <h2 className="pr-title">{title}</h2>
    </header>
  );
}

/** Ligne « libellé : valeur » d'une feuille imprimée. */
export function PrintRow({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="pr-row">
      <dt>{label}</dt>
      <dd>{children}</dd>
    </div>
  );
}

/** Feuille imprimée : largeur et taille de police du papier. */
export function PrintDoc({ format, children }: { format: PaperFormat; children: ReactNode }) {
  return <div className={`pr-doc pr-${format}`}>{children}</div>;
}

/**
 * Bouton d'impression : ouvre l'écran d'impression (la feuille seule, en plein écran), attend le logo, puis lance
 * l'impression du navigateur au format du papier. La feuille reste à l'écran jusqu'à la fin : sur ordinateur, l'écran
 * se ferme seul après l'impression ; sur Android et iPhone (impression préparée plus tard), on le ferme avec
 * « Terminé ». Comme seule la feuille est affichée, le terminal imprime la feuille même s'il imprime l'écran.
 * Rien n'est envoyé au serveur : la feuille reprend des données déjà affichées.
 */
export function PrintButton({ label, format, render, block = false }: {
  label: string; format: PaperFormat; render: () => ReactNode; block?: boolean;
}) {
  const [open, setOpen] = useState(false);
  const [ready, setReady] = useState(false);
  const rootRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!open) return;
    let cancelled = false;
    let undo: (() => void) | undefined;
    rootRef.current?.querySelector<HTMLButtonElement>('.pos-print-done')?.focus();
    void imagesReady(rootRef.current ?? document).then(() => {
      if (cancelled) return;
      undo = preparePrint(format);
      setReady(true);
      if (printNow()) setOpen(false);
    });
    const onKey = (e: KeyboardEvent) => {
      if (e.key !== 'Escape') return;
      e.stopImmediatePropagation();
      setOpen(false);
    };
    window.addEventListener('keydown', onKey, true);
    return () => {
      cancelled = true;
      undo?.();
      setReady(false);
      window.removeEventListener('keydown', onKey, true);
    };
  }, [open, format]);

  return (
    <>
      <Button variant="secondary" block={block} loading={open} onClick={() => setOpen(true)}>{label}</Button>
      {open && createPortal(
        <div className="pos-print-root" ref={rootRef} role="dialog" aria-modal="true" aria-label="Impression">
          <div className="pos-print-sheet">{render()}</div>
          <div className="pos-print-toolbar">
            <p className="muted small">Si rien ne sort, touchez « Imprimer à nouveau ». Touchez « Terminé » une fois la feuille imprimée.</p>
            <Button variant="secondary" disabled={!ready} onClick={() => { if (printNow()) setOpen(false); }}>Imprimer à nouveau</Button>
            <Button className="pos-print-done" onClick={() => setOpen(false)}>Terminé</Button>
          </div>
        </div>,
        document.body,
      )}
    </>
  );
}

/** Conseil affiché sous les boutons d'impression. */
export function PrintHint() {
  return (
    <p className="muted small">
      Dans la fenêtre d’impression, choisissez l’imprimante de la caisse et décochez « En-têtes et pieds de page » si
      l’option apparaît.
    </p>
  );
}
