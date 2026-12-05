import { useRef, useState } from 'react';
import { ApiError, newIdempotencyKey } from '../../../shared/api/client';

/**
 * Action de l'Admin PDV envoyée une seule fois : un double clic ne part pas deux fois (verrou), et une clé
 * d'idempotence par intention, gardée après une coupure réseau (le renvoi ne crée pas de doublon), renouvelée après
 * un succès ou un refus du serveur.
 */
export function useGuardedAction() {
  const key = useRef(newIdempotencyKey());
  const sending = useRef(false);
  const [pending, setPending] = useState(false);
  const [error, setError] = useState<unknown>(null);

  async function run(send: (idempotencyKey: string) => Promise<unknown>): Promise<boolean> {
    if (sending.current) return false;
    sending.current = true;
    setPending(true);
    setError(null);
    try {
      await send(key.current);
      key.current = newIdempotencyKey();
      return true;
    } catch (e) {
      setError(e);
      if (!(e instanceof ApiError && e.code === 'network_error')) key.current = newIdempotencyKey();
      return false;
    } finally {
      sending.current = false;
      setPending(false);
    }
  }

  return { run, pending, error, clearError: () => setError(null) };
}
