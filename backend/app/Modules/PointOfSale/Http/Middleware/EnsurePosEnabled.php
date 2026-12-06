<?php

namespace App\Modules\PointOfSale\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Interrupteur du module Points de vente (PDV_ENABLED, D-22) : 404 tant qu'il est éteint, comme une route inexistante.
 * Placé en tête de chaque groupe de routes du module, avant auth:sanctum, pour ne rien révéler du module.
 */
class EnsurePosEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('pos.enabled'), 404);

        return $next($request);
    }
}
