<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Administration sur son propre sous-domaine (identity.admin_host, ex. bo.reyel16paryaj.com) :
 *
 * - l'API d'administration (/api/v1/admin/…) n'existe que sur ce nom : ailleurs, 404, comme une route inconnue ;
 * - le sous-domaine ne sert pas aux joueurs : pas d'inscription (404).
 * La connexion elle-même est triée par AuthService::assertSiteAllows (compte de l'équipe ou joueur).
 * Sans admin_host (développement, tests) : rien ne change, un seul site.
 */
class SeparateAdminHost
{
    public function handle(Request $request, Closure $next): Response
    {
        $adminHost = (string) config('identity.admin_host');
        if ($adminHost === '') {
            return $next($request);
        }

        $onAdminHost = strtolower($request->getHost()) === $adminHost;

        if (! $onAdminHost && $request->is('api/v1/admin', 'api/v1/admin/*')) {
            throw new NotFoundHttpException;
        }

        if ($onAdminHost && $request->is('api/v1/auth/register')) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }

    /** true quand la requête arrive sur le sous-domaine de l'administration (toujours false sans admin_host). */
    public static function onAdminHost(Request $request): bool
    {
        $adminHost = (string) config('identity.admin_host');

        return $adminHost !== '' && strtolower($request->getHost()) === $adminHost;
    }
}
