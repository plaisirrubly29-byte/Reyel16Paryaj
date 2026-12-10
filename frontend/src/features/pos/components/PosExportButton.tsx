import { useState } from 'react';
import { Button } from '../../../shared/components/Button';
import { ErrorAlert } from '../../../shared/components/ErrorAlert';

/**
 * Export Excel (.xlsx) des statistiques (décidé le 10/12) : le serveur produit le fichier avec les chiffres de l'écran (même
 * période) et trace l'export ; un double clic ne lance qu'un téléchargement.
 */
export function PosExportButton({ onExport }: { onExport: () => Promise<void> }) {
  const [pending, setPending] = useState(false);
  const [error, setError] = useState<unknown>(null);

  async function run() {
    if (pending) return;
    setPending(true);
    setError(null);
    try {
      await onExport();
    } catch (e) {
      setError(e);
    } finally {
      setPending(false);
    }
  }

  return (
    <div className="pos-export">
      <Button variant="secondary" loading={pending} onClick={run}>Exporter (Excel)</Button>
      {error !== null && <ErrorAlert error={error} />}
    </div>
  );
}
