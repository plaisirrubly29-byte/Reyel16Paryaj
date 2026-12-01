import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, waitFor } from '@testing-library/react';
import { createMemoryRouter, RouterProvider } from 'react-router-dom';
import { ScrollRoot } from './ScrollManager';

let entries = 0;

/** Position de défilement simulée (jsdom ne fait défiler rien). */
let y = 0;

beforeEach(() => {
  y = 0;
  vi.spyOn(window, 'scrollTo').mockImplementation(((...args: unknown[]) => {
    y = typeof args[0] === 'object' ? ((args[0] as ScrollToOptions).top ?? 0) : Number(args[1]);
  }) as typeof window.scrollTo);
  Object.defineProperty(window, 'scrollY', { configurable: true, get: () => y });
  Object.defineProperty(document.documentElement, 'scrollHeight', { configurable: true, value: 5000 });
  // Absent de jsdom, présent dans les navigateurs (« auto » : le navigateur replace lui-même la position).
  Object.defineProperty(window.history, 'scrollRestoration', { configurable: true, writable: true, value: 'auto' });
});

afterEach(() => vi.restoreAllMocks());

/** L'utilisateur fait défiler la page jusqu'à `top`. */
function scrollBy(top: number) {
  act(() => {
    y = top;
    window.dispatchEvent(new Event('scroll'));
  });
}

function app(initial = '/') {
  const page = (name: string) => <div>{name}</div>;
  const router = createMemoryRouter(
    [{ element: <ScrollRoot />, children: [{ path: '/', element: page('Accueil') }, { path: '/events/:id', element: page('Match') }] }],
    // Clé unique par test : les positions gardées ne passent pas d'un test à l'autre.
    { initialEntries: [{ pathname: initial, key: `entree-${++entries}` }] },
  );
  render(<RouterProvider router={router} />);
  return router;
}

describe('Position de défilement (pied de page au changement de page)', () => {
  it('une nouvelle page s’ouvre en haut, pas à la position de la page quittée', async () => {
    const router = app();
    scrollBy(2500);

    await act(() => router.navigate('/events/7'));

    expect(window.scrollY).toBe(0);
  });

  it('un filtre ou un onglet (?…) sur la même page ne remonte pas en haut', async () => {
    const router = app();
    scrollBy(900);

    await act(() => router.navigate('/?sport=soccer'));

    expect(window.scrollY).toBe(900);
  });

  it('au retour, la liste revient à l’endroit quitté', async () => {
    const router = app();
    scrollBy(2500);
    await act(() => router.navigate('/events/7'));
    scrollBy(300);

    await act(() => router.navigate(-1));

    await waitFor(() => expect(window.scrollY).toBe(2500));
  });

  it('au chargement (rafraîchissement), la page s’ouvre en haut et le navigateur ne replace plus la position', () => {
    y = 3000;
    app('/events/7');

    expect(window.scrollY).toBe(0);
    expect(window.history.scrollRestoration).toBe('manual');
  });
});
