<?php

namespace App\Modules\IdentityAccess\Http\Middleware;

use App\Modules\IdentityAccess\Services\MfaService;
use App\Support\Http\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un compte administratif doit avoir activé le MFA et l'avoir validé dans la session courante. Même règle pour les
 * comptes qui l'exigent sans être admin (User::requiresMfa : comptes des points de vente ; V2-H03).
 * Alias : "mfa". À placer sur toutes les routes /admin et /pos, après auth:sanctum.
 */
class EnsureMfaVerified
{
    public function __construct(private readonly MfaService $mfa) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->requiresMfa()) {
            return $next($request);
        }

        if (! $this->mfa->isEnabled($user)) {
            // Message inchangé pour les admins ; un compte de point de vente n'a pas d'accès à l'administration.
            $message = $user->isPosAccount()
                ? __('Activez la double authentification pour accéder à l\'espace des points de vente.')
                : __('Activez la double authentification pour accéder à l\'administration.');

            throw new ApiException('mfa_setup_required', $message, 403);
        }

        if (! $this->mfa->isVerified($user, $request->hasSession() ? $request->session() : null)) {
            throw new ApiException('mfa_required', __('Saisissez votre code de double authentification.'), 403);
        }

        $this->mfa->touch($request->session());

        return $next($request);
    }
}
