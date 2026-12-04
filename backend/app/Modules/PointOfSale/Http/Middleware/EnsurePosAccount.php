<?php

namespace App\Modules\PointOfSale\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Espace /pos réservé aux comptes des points de vente (V2-H04) : un joueur, un agent ou un admin reçoit 404, comme
 * une route inexistante. Le Super Admin gère les PDV par /admin/pos (V2-H05). Après auth:sanctum.
 */
class EnsurePosAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->isPosAccount() === true, 404);

        return $next($request);
    }
}
