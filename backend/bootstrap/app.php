<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SeparateAdminHost;
use App\Modules\IdentityAccess\Http\Middleware\EnforceSessionLifetime;
use App\Modules\IdentityAccess\Http\Middleware\EnsureAccountIsActive;
use App\Modules\IdentityAccess\Http\Middleware\EnsureMfaVerified;
use App\Modules\IdentityAccess\Http\Middleware\RequireHumanVerification;
use App\Modules\IdentityAccess\Http\Middleware\RequirePermission;
use App\Modules\Monitoring\Http\Middleware\CountApiResponses;
use App\Modules\PointOfSale\Http\Middleware\EnsurePosAccountScope;
use App\Modules\PointOfSale\Http\Middleware\EnsurePosActivity;
use App\Modules\PointOfSale\Http\Middleware\EnsurePosEnabled;
use App\Modules\PointOfSale\Http\Middleware\ResolvePosOutlet;
use App\Support\Http\ApiErrorRenderer;
use App\Support\Http\ApiException;
use App\Support\QueryErrorSanitizer;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Commandes artisan des modules (ex. sports-data:check, settlement:import-results, identity:grant-role).
    ->withCommands([
        __DIR__.'/../app/Modules/SportsData/Console',
        __DIR__.'/../app/Modules/Betting/Console',
        __DIR__.'/../app/Modules/Settlement/Console',
        __DIR__.'/../app/Modules/IdentityAccess/Console',
        __DIR__.'/../app/Modules/Monitoring/Console',
        __DIR__.'/../app/Modules/Payments/Console',
        __DIR__.'/../app/Modules/Lottery/Console',
        __DIR__.'/../app/Modules/Complaints/Console',
        __DIR__.'/../app/Modules/PointOfSale/Console',
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        // Identifiant de corrélation X-Request-Id (P1-04) : en tête, pour figurer dans tous les logs de la requête.
        $middleware->prepend(AssignRequestId::class);

        // En-têtes de sécurité (nosniff, DENY, CSP, Referrer-Policy, HSTS en HTTPS) sur toutes les réponses (P8-02, F13) :
        // en tête de pile, pour couvrir aussi les réponses rendues avant la route (préflight CORS, maintenance, 413).
        $middleware->prepend(SecurityHeaders::class);

        // Sanctum en mode SPA : session par cookie + CSRF pour le frontend first-party (SANCTUM_STATEFUL_DOMAINS).
        $middleware->statefulApi();

        // Limite globale par compte connecté, limiteur « api » (AppServiceProvider, revue P8-02 F12).
        $middleware->throttleApi();

        // Compteurs des réponses de l'API et des 5xx pour l'alerte « erreurs API » (P9-02, monitoring:check).
        $middleware->appendToGroup('api', CountApiResponses::class);

        // Administration sur son sous-domaine (ADMIN_HOST) : API /admin absente du site des joueurs, pas d'inscription
        // sur le sous-domaine. Sans ADMIN_HOST, un seul site. Middleware global, donc avant la session et auth:sanctum :
        // sur le site des joueurs, l'API /admin répond « introuvable » (404) même sans session, jamais « non connecté »
        // (401), qui trahirait son existence.
        $middleware->append(SeparateAdminHost::class);

        // Durée maximale d'une session depuis la connexion : 12 h joueur, 8 h admin (V2-C06). Après la session Sanctum,
        // mais avant auth:sanctum, que la liste de priorité ferait passer devant : sinon le compte, déjà chargé, servirait
        // encore la requête qui dépasse la durée.
        $middleware->appendToGroup('api', EnforceSessionLifetime::class);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, EnforceSessionLifetime::class);

        // Interrupteur des points de vente (PDV_ENABLED, D-22) avant l'authentification : module éteint, 404 même
        // sans session, sans révéler que ses routes existent.
        $middleware->prependToPriorityList(AuthenticatesRequests::class, EnsurePosEnabled::class);

        // Comptes des points de vente limités à l'espace /pos (V2-H03) : ni joueurs ni admins, sur toutes les routes.
        $middleware->appendToGroup('api', EnsurePosAccountScope::class);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, EnsurePosAccountScope::class);

        // Compte de point de vente inactif (spec § 14.3, POS partagé) : session fermée, comme la durée maximale ci-dessus,
        // avant l'authentification et donc avant le MFA (sinon le code serait redemandé au lieu de déconnecter).
        $middleware->appendToGroup('api', EnsurePosActivity::class);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, EnsurePosActivity::class);

        // L'API ne redirige jamais : un invité reçoit 401 "unauthenticated".
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/');

        $middleware->alias([
            'idempotent' => RequireIdempotencyKey::class,
            'permission' => RequirePermission::class,
            'active' => EnsureAccountIsActive::class,
            'mfa' => EnsureMfaVerified::class,
            'human' => RequireHumanVerification::class,
        ]);

        // Permissions vérifiées AVANT la résolution des {modèles} de l'URL : sans permission, 403 que
        // l'identifiant existe ou non (pas de sondage des identifiants).
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureAccountIsActive::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureMfaVerified::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, RequirePermission::class);

        // PDV de l'adresse vérifié dans le périmètre du compte avant la résolution des {modèles} (V2-H04) : hors
        // périmètre, 404 comme un PDV inexistant ; les caisses se cherchent ensuite dans ce PDV seulement.
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolvePosOutlet::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Erreurs SQL : sans la ligne DETAIL de PostgreSQL, qui cite les valeurs refusées (revue P8-02, M5).
        $exceptions->map(fn (QueryException $e) => QueryErrorSanitizer::sanitize($e));

        // Refus métier attendus (4xx : solde insuffisant, clé d'idempotence absente, cote changée…) : réponse normale
        // au client, pas une panne. Ils ne vont plus au journal, où ils noyaient les vraies erreurs (bilan du
        // 27/11/2026 : 37 865 lignes ERROR en local, journaux Docker sans limite en Production). Les ApiException 5xx
        // restent journalisées.
        $exceptions->dontReportWhen(fn (Throwable $e) => $e instanceof ApiException && $e->status < 500);

        // Format d'erreur unique de l'API (docs/api/README.md).
        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return (new ApiErrorRenderer)($e);
            }
        });
    })->create();
