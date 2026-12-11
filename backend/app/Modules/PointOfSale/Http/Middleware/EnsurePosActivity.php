<?php

namespace App\Modules\PointOfSale\Http\Middleware;

use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\IdentityAccess\Http\Middleware\EnforceSessionLifetime;
use App\Modules\PointOfSale\Services\PosSettings;
use App\Support\Http\ApiException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Déconnexion d'un compte de point de vente après inactivité (spec § 14.3, POS et ordinateurs partagés).
 *
 * Délai : paramètre PDV idle_logout_minutes (Super Admin, 15 min par défaut). Au-delà, la session est fermée comme
 * à la déconnexion (AuthController::logout), tracée (pos.idle_logout), et la requête reçoit 401 session_idle :
 * le caissier suivant ne peut pas utiliser la session du précédent. La session de caisse (le tiroir) reste ouverte.
 *
 * Activité = une requête de l'utilisateur sur l'espace PDV. Les rafraîchissements automatiques de l'écran
 * (?poll=1, toutes les 60 s) sont contrôlés mais ne repoussent pas l'échéance : sinon un écran laissé ouvert
 * ne serait jamais déconnecté. Branché sur le groupe "api" comme EnforceSessionLifetime, avant l'authentification
 * et donc avant le MFA : après 30 min, un compte inactif est déconnecté au lieu de se voir redemander le code ; toute
 * route ouverte aux comptes PDV (/pos, /me, /auth) est couverte.
 *
 * L'horodatage est lié à la connexion (EnforceSessionLifetime::STARTED_AT) : une valeur d'une connexion précédente
 * ne compte jamais pour la suivante.
 */
class EnsurePosActivity
{
    public const SESSION_KEY = 'pos_last_activity';

    public function __construct(
        private readonly PosSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ($user = Auth::guard('web')->user()) === null || ! $user->isPosAccount()) {
            return $next($request);
        }

        $session = $request->session();
        $now = now()->getTimestamp();
        $login = $session->get(EnforceSessionLifetime::STARTED_AT);
        $last = $session->get(self::SESSION_KEY);
        $minutes = (int) $this->settings->value('idle_logout_minutes');

        if (is_array($last) && ($last['login'] ?? null) === $login && is_int($last['at'] ?? null)
            && $now - $last['at'] > $minutes * 60) {
            $this->audit->record(AuditAction::PosIdleLogout, $user, actor: $user, metadata: [
                'idle_minutes' => intdiv($now - $last['at'], 60),
                'limit_minutes' => $minutes,
            ]);

            Auth::guard('web')->logout();
            // Comme AuthController::logout : le garde sanctum garde sinon le compte en mémoire.
            Auth::guard('sanctum')->forgetUser();
            $session->invalidate();
            $session->regenerateToken();

            throw new ApiException('session_idle', __('Session fermée après :minutes minutes sans activité. Reconnectez-vous.', ['minutes' => $minutes]), 401);
        }

        // Première requête de cette connexion, ou action de l'utilisateur : l'échéance repart de maintenant.
        if (! is_array($last) || ($last['login'] ?? null) !== $login || ! $request->boolean('poll')) {
            $session->put(self::SESSION_KEY, ['login' => $login, 'at' => $now]);
        }

        return $next($request);
    }
}
