import { Alert } from '../../../shared/components/Alert';
import { posErrorMessage, type PosMessages } from '../errors';

/** Refus de l'API traduit pour le guichet (titre et phrase simple). */
export function PosErrorAlert({ error, messages }: { error: unknown; messages?: PosMessages }) {
  if (!error) return null;
  const { title, text } = posErrorMessage(error, messages);

  // Alert porte déjà role="alert" (ton « error ») : annoncé aux lecteurs d'écran.
  return <Alert tone="error" title={title}><p>{text}</p></Alert>;
}
