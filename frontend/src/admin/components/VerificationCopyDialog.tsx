import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { ApiError, newIdempotencyKey } from '../../shared/api/client';
import { Alert } from '../../shared/components/Alert';
import { Button } from '../../shared/components/Button';
import { ErrorAlert } from '../../shared/components/ErrorAlert';
import { usePrintVerificationCopy, type AdminTicketDetail, type VerificationCopy, type VerificationCopyFormat } from '../api/tickets';
import { VerificationCopyDocument } from './VerificationCopyDocument';
import { FORMAT_LABELS, FORMAT_STORAGE_KEY, copyTicketFromDetail } from './verificationCopy';

const FORMATS = Object.keys(FORMAT_LABELS) as VerificationCopyFormat[];

/** Format de la page imprimée : A4 avec marges, rouleaux thermiques sans marge. */
const PAGE_RULES: Record<VerificationCopyFormat, string> = {
  a4: '@page { size: A4 portrait; margin: 12mm; }',
  '80mm': '@page { size: 80mm auto; margin: 0; }',
  '58mm': '@page { size: 58mm auto; margin: 0; }',
};

function storedFormat(): VerificationCopyFormat {
  try {
    const value = localStorage.getItem(FORMAT_STORAGE_KEY);
    return FORMATS.includes(value as VerificationCopyFormat) ? (value as VerificationCopyFormat) : 'a4';
  } catch {
    return 'a4';
  }
}

/**
 * Attend que les images de la copie (le logo) soient chargées, sinon elles sortiraient vides. Jamais plus de 3 s :
 * sans logo, la copie reste imprimable.
 */
function imagesReady(root: ParentNode): Promise<unknown> {
  const pending = Array.from(root.querySelectorAll('img'))
    .filter((img) => !img.complete && typeof img.decode === 'function')
    .map((img) => img.decode().catch(() => undefined));

  return Promise.race([Promise.all(pending), new Promise((resolve) => setTimeout(resolve, 3000))]);
}

/** Lance l'impression du navigateur : seule la copie est visible, au format de page du papier choisi. */
function printWithPage(format: VerificationCopyFormat) {
  const style = document.createElement('style');
  style.textContent = PAGE_RULES[format];
  document.head.appendChild(style);
  document.body.classList.add('vc-printing');

  const cleanup = () => {
    document.body.classList.remove('vc-printing');
    style.remove();
    window.removeEventListener('afterprint', cleanup);
  };
  window.addEventListener('afterprint', cleanup);
  window.print();
  // window.print() rend la main une fois la boîte d'impression fermée (ou tout de suite selon le navigateur).
  setTimeout(cleanup, 1000);
}

/**
 * Bouton de la fiche du ticket : « Imprimer » à l'écran, nom complet pour les lecteurs d'écran et l'info-bulle
 * (le texte visible fait partie du nom, WCAG 2.5.3). Fond bordeaux du tableau de bord, bordure dorée au survol.
 */
export function PrintCopyButton({ onClick }: { onClick: () => void }) {
  return (
    <button type="button" className="btn vc-print-btn" onClick={onClick} aria-label="Imprimer une copie de vérification" title="Imprimer une copie de vérification">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
        <path d="M7 8V3h10v5M7 17H5a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2M7 14h10v7H7z" />
      </svg>
      <span>Imprimer</span>
    </button>
  );
}

type Props = { ticket: AdminTicketDetail; onClose: () => void };

/**
 * Fenêtre « Imprimer une copie de vérification » (tickets.print_copy) : papier, motif obligatoire, aperçu, puis
 * impression. L'aperçu n'enregistre rien ; « Imprimer » enregistre la copie côté serveur (numéro, audit) puis ouvre
 * l'impression du navigateur avec le contenu renvoyé par le serveur.
 */
export function VerificationCopyDialog({ ticket, onClose }: Props) {
  const [format, setFormat] = useState<VerificationCopyFormat>(storedFormat);
  const [reason, setReason] = useState('');
  const [previewing, setPreviewing] = useState(false);
  const [printed, setPrinted] = useState<VerificationCopy | null>(null);
  const [idempotencyKey, setIdempotencyKey] = useState(newIdempotencyKey);
  const print = usePrintVerificationCopy(ticket.id);
  const first = useRef<HTMLSelectElement>(null);
  const close = useRef(onClose);
  useEffect(() => {
    close.current = onClose;
  }, [onClose]);

  const reasonOk = reason.trim().length >= 5;
  const apiError = print.error instanceof ApiError ? print.error : null;

  // À l'ouverture seulement : focus sur le premier champ, Échap ferme la fenêtre.
  useEffect(() => {
    first.current?.focus();
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && close.current();
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, []);

  // Impression lancée après le rendu de la copie renvoyée par le serveur et le chargement du logo.
  useEffect(() => {
    if (!printed) return;
    let cancelled = false;
    void imagesReady(document.querySelector('.vc-print-root') ?? document).then(() => {
      if (!cancelled) printWithPage(printed.copy.format);
    });
    return () => {
      cancelled = true;
    };
  }, [printed]);

  function chooseFormat(value: VerificationCopyFormat) {
    setFormat(value);
    try {
      localStorage.setItem(FORMAT_STORAGE_KEY, value);
    } catch {
      // Stockage indisponible (navigation privée) : le format revient à A4 la fois suivante.
    }
  }

  async function submit() {
    try {
      const copy = await print.mutateAsync({ format, reason: reason.trim(), idempotencyKey });
      setIdempotencyKey(newIdempotencyKey());
      setPrinted(copy);
    } catch (err) {
      // Erreur réseau : même clé, le même envoi peut être rejoué sans doublon ; refus du serveur : nouvelle clé.
      if (err instanceof ApiError && err.status !== 0) setIdempotencyKey(newIdempotencyKey());
    }
  }

  return (
    <div className="vc-overlay" role="presentation" onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
      <div className="admin-card stack vc-dialog" role="dialog" aria-modal="true" aria-labelledby="vc-title">
        <h2 id="vc-title" className="card-title">Imprimer une copie de vérification</h2>
        <p className="muted small">
          Copie du ticket <span className="mono">{ticket.reference}</span>, marquée « non encaissable » : sans QR code ni code
          de vérification, elle ne permet pas d'encaisser un gain. Chaque impression est enregistrée dans le journal d'audit.
        </p>

        {printed ? (
          <Alert tone="success">
            Copie n° {printed.copy.number} enregistrée et envoyée à l'impression ({FORMAT_LABELS[printed.copy.format]}).
          </Alert>
        ) : (
          <>
            <div className="field">
              <label htmlFor="vc-format">Format du papier</label>
              <select id="vc-format" ref={first} value={format} onChange={(e) => chooseFormat(e.target.value as VerificationCopyFormat)}>
                {FORMATS.map((f) => <option key={f} value={f}>{FORMAT_LABELS[f]}</option>)}
              </select>
            </div>

            <div className={['field', apiError?.fieldErrors.reason && 'field-invalid'].filter(Boolean).join(' ')}>
              <label htmlFor="vc-reason">Motif (obligatoire)</label>
              <textarea id="vc-reason" rows={2} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />
              {apiError?.fieldErrors.reason && <small className="field-error" role="alert">{apiError.fieldErrors.reason}</small>}
              <small className="muted">5 caractères au moins. Enregistré dans le journal d'audit avec votre nom.</small>
            </div>

            {print.error !== null && apiError?.code !== 'validation_failed' && <ErrorAlert error={print.error} />}

            {previewing && (
              <div className="vc-preview" aria-label="Aperçu de la copie">
                <VerificationCopyDocument format={format} ticket={copyTicketFromDetail(ticket)} copy={null} />
              </div>
            )}
          </>
        )}

        <div className="vc-actions">
          {!printed && (
            previewing ? (
              <Button onClick={submit} loading={print.isPending} disabled={!reasonOk}>Imprimer</Button>
            ) : (
              <Button onClick={() => setPreviewing(true)} disabled={!reasonOk}>Aperçu</Button>
            )
          )}
          <Button variant="secondary" onClick={onClose}>{printed ? 'Fermer' : 'Annuler'}</Button>
        </div>
      </div>

      {printed && createPortal(
        <div className="vc-print-root">
          <VerificationCopyDocument format={printed.copy.format} ticket={printed.ticket} copy={printed.copy} />
        </div>,
        document.body,
      )}
    </div>
  );
}
