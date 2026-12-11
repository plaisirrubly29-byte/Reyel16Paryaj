<?php

namespace App\Modules\PointOfSale\Http\Middleware;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Services\AuditLogger;
use App\Support\Http\ApiException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un compte de point de vente (Admin PDV, caissier) n'est ni un joueur ni un admin (D-22, choix A2) : il n'accède qu'à
 * l'espace /pos, à sa connexion (auth, MFA), à /me et à ses appareils connectés. Toute autre route de l'API lui répond
 * 403 pos_account_scope, y compris les routes ajoutées plus tard : la règle ferme par défaut (V2-H03).
 *
 * Sans elle, les contrôles « réservé aux joueurs » du projet (qui testent seulement User::isAdmin) laisseraient un
 * caissier déposer, parier ou retirer pour lui-même. Branché sur le groupe "api", comme EnforceSessionLifetime.
 * Chaque refus est enregistré dans l'Audit Log (pos.access_denied, spec § 1.2 et § 14.6), réservé au Super Admin.
 */
class EnsurePosAccountScope
{
    /** Chemins ouverts aux comptes des points de vente, sous /api/v1. */
    private const ALLOWED = [
        'api/v1/pos',
        'api/v1/pos/*',
        'api/v1/auth/*',
        'api/v1/me',
        'api/v1/me/sessions',
        'api/v1/me/sessions/*',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || ! $user->isPosAccount() || $request->is(...self::ALLOWED)) {
            return $next($request);
        }

        $this->audit->record(AuditAction::PosAccessDenied, actor: $user, metadata: [
            'reason' => 'pos_account_scope',
            'method' => $request->method(),
            'path' => mb_substr($request->path(), 0, 255),
        ]);

        throw new ApiException('pos_account_scope', __('Ce compte de point de vente n\'a accès qu\'à l\'espace des points de vente.'), 403);
    }
}
