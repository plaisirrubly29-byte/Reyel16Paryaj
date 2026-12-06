<?php

namespace App\Modules\PointOfSale\Http\Middleware;

use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\PointOfSale\Services\PosAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * PDV de l'adresse (/pos/outlets/{outlet}/…, choix I2) : il doit faire partie du périmètre du compte, relu en base à
 * chaque requête (PosAccess). Sinon 404, exactement comme un PDV inexistant (spec § 14.4), et la tentative est
 * enregistrée dans l'Audit Log (§ 14.6), visible du Super Admin seul.
 *
 * Le paramètre {outlet} devient le modèle PosOutlet avant SubstituteBindings (liste de priorité, bootstrap/app.php) :
 * la résolution implicite le laisse tel quel, et les routes imbriquées (->scopeBindings()) cherchent leurs caisses
 * dans ce PDV seulement. Déclaré par son nom de classe dans routes.php.
 */
class ResolvePosOutlet
{
    public function __construct(
        private readonly PosAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Ce middleware passe avant EnsurePosAccount (liste de priorité, bootstrap/app.php) : un joueur ou un admin reçoit
        // le même 404, mais sans ligne d'audit, sinon n'importe quel compte connecté pourrait remplir l'Audit Log
        // (revue de sécurité, lot 2). Seul un compte PDV hors de son périmètre est tracé.
        abort_unless($request->user()?->isPosAccount() === true, 404);

        $route = $request->route();
        $requested = $route->parameter('outlet');
        $outlet = $this->access->find($request->user(), is_scalar($requested) ? (string) $requested : '');

        if ($outlet === null) {
            $this->audit->record(AuditAction::PosAccessDenied, metadata: [
                'requested_outlet_id' => mb_substr(is_scalar($requested) ? (string) $requested : '', 0, 20),
                'method' => $request->method(),
                'path' => mb_substr($request->path(), 0, 255),
            ]);

            abort(404);
        }

        $route->setParameter('outlet', $outlet);

        return $next($request);
    }
}
