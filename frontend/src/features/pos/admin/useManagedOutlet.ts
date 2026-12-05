import { useOutletContext } from 'react-router-dom';
import type { PosOutlet } from '../api/pos';

/** PDV géré, fourni par PosManageLayout à ses onglets. */
export function useManagedOutlet(): PosOutlet {
  return useOutletContext<PosOutlet>();
}
