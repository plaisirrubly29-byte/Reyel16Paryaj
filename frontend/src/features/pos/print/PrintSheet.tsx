import { useEffect, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { Button } from '../../../shared/components/Button';
import './print.css';
import { PRINT_LOGOS, imagesReady, printWithPage, type PaperFormat } from './printing';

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
 * Bouton d'impression : rend la feuille hors de l'écran (portail dans <body>), attend le logo, puis ouvre l'impression
 * du navigateur au format du papier. Rien n'est envoyé au serveur : la feuille reprend des données déjà affichées.
 */
export function PrintButton({ label, format, render, block = false }: {
  label: string; format: PaperFormat; render: () => ReactNode; block?: boolean;
}) {
  const [printing, setPrinting] = useState(false);

  useEffect(() => {
    if (!printing) return;
    let cancelled = false;
    void imagesReady(document.querySelector('.pos-print-root') ?? document).then(() => {
      if (cancelled) return;
      printWithPage(format);
      setPrinting(false);
    });
    return () => {
      cancelled = true;
    };
  }, [printing, format]);

  return (
    <>
      <Button variant="secondary" block={block} loading={printing} onClick={() => setPrinting(true)}>{label}</Button>
      {printing && createPortal(<div className="pos-print-root">{render()}</div>, document.body)}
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
