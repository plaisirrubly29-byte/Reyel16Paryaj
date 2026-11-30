import { describe, expect, it } from 'vitest';
import { routesFor } from './router';
import { siteMode } from './site';

const paths = (mode: Parameters<typeof routesFor>[0]) => routesFor(mode).map((r) => ('path' in r ? r.path : '(site)'));

describe('administration sur son sous-domaine', () => {
  it('reconnaît le sous-domaine de l’administration, sans tenir compte de la casse', () => {
    expect(siteMode('bo.reyel16paryaj.com', 'bo.reyel16paryaj.com')).toBe('admin');
    expect(siteMode('BO.reyel16paryaj.com', ' bo.reyel16paryaj.com ')).toBe('admin');
    expect(siteMode('reyel16paryaj.com', 'bo.reyel16paryaj.com')).toBe('players');
    expect(siteMode('localhost', '')).toBe('both');
  });

  it('sert seulement l’administration sur le sous-domaine, toute autre adresse menant à /admin', () => {
    expect(paths('admin')).toEqual(['admin/login', 'admin', '*']);
  });

  it('n’a plus d’administration sur le site des joueurs', () => {
    expect(paths('players')).toEqual(['(site)']);
  });

  it('garde les deux sans sous-domaine configuré (développement, tests)', () => {
    expect(paths('both')).toEqual(['(site)', 'admin/login', 'admin']);
  });
});

describe('lien vers le site des joueurs', () => {
  it('sort du sous-domaine de l’administration vers le site des joueurs', async () => {
    const { playerSiteUrl } = await import('./site');
    expect(playerSiteUrl('admin', { protocol: 'https:', hostname: 'bo.reyel16paryaj.com' })).toBe('https://reyel16paryaj.com/');
    expect(playerSiteUrl('players', { protocol: 'https:', hostname: 'reyel16paryaj.com' })).toBe('/');
    expect(playerSiteUrl('both', { protocol: 'http:', hostname: 'localhost' })).toBe('/');
  });
});
