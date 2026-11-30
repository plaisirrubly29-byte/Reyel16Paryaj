<?php

namespace App\Modules\IdentityAccess\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SeparateAdminHost;
use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\IdentityAccess\Http\Middleware\EnforceSessionLifetime;
use App\Modules\IdentityAccess\Http\Requests\LoginRequest;
use App\Modules\IdentityAccess\Http\Requests\RegisterRequest;
use App\Modules\IdentityAccess\Http\Resources\UserResource;
use App\Modules\IdentityAccess\Services\AuthService;
use App\Modules\IdentityAccess\Services\LoginFailureCounter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function __construct(private readonly AuthService $auth) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $user = $this->auth->register($request->validated(), $request->ip(), $request->userAgent());

        $this->startSession($request, $user);

        return (new UserResource($user->load('roles', 'profile')))->response()->setStatusCode(201);
    }

    public function login(LoginRequest $request): UserResource
    {
        $login = $request->identifier();
        $user = $this->auth->verifyCredentials($login['field'], $login['value'], $request->validated('password'));
        // Équipe sur le sous-domaine de l'administration, joueurs sur le site (ADMIN_HOST).
        $this->auth->assertSiteAllows($user, $login['field'], $login['value'], SeparateAdminHost::onAdminHost($request));

        $this->startSession($request, $user);
        $this->auth->recordLogin($user);
        // Connexion réussie : la vérification « humain » n'est plus exigée pour cet identifiant ni cette IP.
        app(LoginFailureCounter::class)->clear(LoginFailureCounter::identifierFrom($request), $request->ip());

        return new UserResource($user->load('roles', 'profile'));
    }

    public function logout(Request $request, AuditLogger $audit): Response
    {
        // Avant la fin de la session, pour connaître le compte (audit du 18/11/2026). Rien pour un visiteur.
        if (($user = $request->user()) !== null) {
            $audit->record(AuditAction::Logout, $user, actor: $user);
        }

        Auth::guard('web')->logout();
        // Le garde sanctum garde sinon le compte en mémoire : la nouvelle session (invitée) serait enregistrée à son nom
        // et listée parmi ses appareils (V2-C06).
        Auth::guard('sanctum')->forgetUser();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function me(Request $request): JsonResponse
    {
        // Statut explicite : JsonResource renverrait 201 si le modèle vient d'être créé dans le même cycle.
        return (new UserResource($request->user()->load('roles', 'profile')))->response()->setStatusCode(200);
    }

    private function startSession(Request $request, User $user): void
    {
        Auth::guard('web')->login($user);

        // Nouvel identifiant de session après authentification (anti fixation de session).
        $request->session()->regenerate();
        // Point de départ de la durée maximale de la session (EnforceSessionLifetime).
        $request->session()->put(EnforceSessionLifetime::STARTED_AT, now()->getTimestamp());
    }
}
