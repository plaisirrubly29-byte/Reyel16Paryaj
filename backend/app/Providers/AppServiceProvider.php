<?php

namespace App\Providers;

use App\Models\User;
use App\Modules\Admin\Services\PlatformSettings;
use App\Modules\Betting\Services\TicketStakeHistory;
use App\Modules\Compliance\Contracts\DepositHistory;
use App\Modules\Compliance\Contracts\LossHistory;
use App\Modules\Compliance\Contracts\SpendingHistory;
use App\Modules\Compliance\Contracts\StakeHistory;
use App\Modules\IdentityAccess\Contracts\HumanVerifier;
use App\Modules\IdentityAccess\Services\TurnstileVerifier;
use App\Modules\IdentityAccess\Support\PhoneNumber;
use App\Modules\Lottery\Contracts\LotteryProvider;
use App\Modules\Lottery\Providers\FakeLotteryProvider;
use App\Modules\Lottery\Providers\UnitySoftConnectLotteryProvider;
use App\Modules\Monitoring\Services\QueueHeartbeat;
use App\Modules\Settlement\Contracts\MatchStatisticsProvider;
use App\Modules\Settlement\Providers\ApiFootballProvider;
use App\Modules\Settlement\Providers\FakeMatchStatisticsProvider;
use App\Modules\Settlement\Providers\SportMonksStatisticsProvider;
use App\Modules\SportsData\Contracts\SportsDataProvider;
use App\Modules\SportsData\Providers\FakeSportsDataProvider;
use App\Modules\SportsData\Providers\SportMonksProvider;
use App\Modules\SportsData\Providers\TheOddsApiProvider;
use App\Modules\SportsData\Services\CreditBudget;
use App\Modules\Wallet\Services\LedgerDepositHistory;
use App\Modules\Wallet\Services\LedgerPlayHistory;
use App\Support\ProductionSafety;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Fournisseur de données sportives choisi par SPORTS_DATA_PROVIDER (config/sports_data.php).
        $this->app->singleton(SportsDataProvider::class, fn ($app) => match (config('sports_data.provider')) {
            'fake' => new FakeSportsDataProvider($app->make('cache.store')),
            'theodds' => new TheOddsApiProvider(
                $app->make(HttpFactory::class),
                $app->make('cache.store'),
                config('sports_data.theodds'),
                (int) config('sports_data.min_remaining_requests'),
            ),
            default => throw new InvalidArgumentException('SPORTS_DATA_PROVIDER inconnu : '.config('sports_data.provider')),
        });

        // Football depuis SportMonks, à côté du fournisseur principal (sports-data:sportmonks, actif avec SPORTMONKS_API_KEY).
        $this->app->singleton(SportMonksProvider::class, fn ($app) => new SportMonksProvider(
            $app->make(HttpFactory::class),
            $app->make('cache.store'),
            config('sports_data.sportmonks'),
        ));

        // Statistiques des matchs terminés (V2-D09) : STATISTICS_PROVIDER=sportmonks (clé SPORTMONKS_API_KEY) ou
        // apifootball ; sinon fournisseur en mémoire (tests ; l'import est coupé quand STATISTICS_PROVIDER est vide).
        $this->app->singleton(MatchStatisticsProvider::class, fn ($app) => match (config('sports_data.statistics.provider')) {
            'sportmonks' => new SportMonksStatisticsProvider($app->make(SportMonksProvider::class)),
            'apifootball' => new ApiFootballProvider($app->make(HttpFactory::class), config('sports_data.statistics')),
            default => new FakeMatchStatisticsProvider,
        });

        // Fournisseur des tirages de borlette choisi par LOTTERY_PROVIDER (config/lottery.php).
        $this->app->singleton(LotteryProvider::class, fn ($app) => match (config('lottery.provider')) {
            'fake' => new FakeLotteryProvider,
            'unitysoftconnect' => new UnitySoftConnectLotteryProvider($app->make(HttpFactory::class), config('lottery.api')),
            default => throw new InvalidArgumentException('LOTTERY_PROVIDER inconnu : '.config('lottery.provider')),
        });

        // Paramètres versionnés (P6-08) : une instance par processus, qui retient les valeurs par défaut de config/.
        $this->app->singleton(PlatformSettings::class);

        // Une instance par processus : le signal de vie du travailleur de file n'est écrit qu'une fois par 30 s (P9-02).
        $this->app->singleton(QueueHeartbeat::class);

        // Mises d'un joueur pour les limites de jeu responsable : fournies par Betting à Compliance (P7-02).
        // Vérification « humain » (D-17) : Cloudflare Turnstile.
        $this->app->bind(HumanVerifier::class, TurnstileVerifier::class);
        $this->app->bind(StakeHistory::class, TicketStakeHistory::class);
        // Dépôts d'un joueur pour ses limites de dépôt : fournis par Wallet à Compliance (V2-B06).
        $this->app->bind(DepositHistory::class, LedgerDepositHistory::class);
        // Pertes nettes et historique des dépenses, lus dans le ledger par Wallet (V2-E06).
        $this->app->bind(LossHistory::class, LedgerPlayHistory::class);
        $this->app->bind(SpendingHistory::class, LedgerPlayHistory::class);

        // Budget de crédits du fournisseur (sports-data:sync, sports-data:credits).
        $this->app->bind(CreditBudget::class, fn ($app) => new CreditBudget(
            $app->make(SportsDataProvider::class),
            $app->make('cache.store'),
            config('sports_data'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Mode debug, proxy « * », CORS ou Sanctum « * » : refus de démarrer en production (revue P8-02).
        // Sauf pour les commandes qui permettent de corriger une configuration mise en cache.
        if ($this->app->isProduction() && ! $this->app->runningConsoleCommand(...ProductionSafety::REPAIR_COMMANDS)) {
            ProductionSafety::assertSafe();
        }

        // Dernière version des paramètres modifiés depuis l'administration, par-dessus config/ (P6-08).
        $this->app->make(PlatformSettings::class)->apply();

        // Signal de vie du travailleur de file, lu par monitoring:check (P9-02) : écrit à chaque tour de queue:work.
        Queue::looping(fn () => $this->app->make(QueueHeartbeat::class)->beat());

        $this->configurePasswords();
        $this->configureRateLimiting();
        $this->configureAuthorization();
    }

    /**
     * Les permissions RBAC sont utilisables comme abilities : Gate::allows('users.suspend'),
     * $this->authorize('ledger.view'), @can… Une permission absente est un refus explicite.
     */
    private function configureAuthorization(): void
    {
        Gate::before(function (User $user, string $ability) {
            if (array_key_exists($ability, config('permissions.permissions'))) {
                return $user->hasPermission($ability);
            }

            return null;
        });
    }

    private function configurePasswords(): void
    {
        Password::defaults(function () {
            $rule = Password::min(10)->letters()->numbers();

            // Vérification "Have I Been Pwned" (appel réseau) hors développement et tests.
            return $this->app->environment('production', 'staging') ? $rule->uncompromised() : $rule;
        });
    }

    private function configureRateLimiting(): void
    {
        // Toute l'API (throttleApi, bootstrap/app.php) : par compte connecté (revue P8-02, F12), jamais par IP
        // (cybercafés) ; visiteur non connecté : par IP, large (D-17, PS-5), en plus des limites de ses routes.
        // Les webhooks de paiement en sont retirés (withoutMiddleware), avec leur propre limite.
        RateLimiter::for('api', function (Request $request) {
            $id = $request->user()?->getAuthIdentifier();

            if ($id !== null) {
                return Limit::perMinute(config('identity.api_rate_per_minute'))->by('api-account:'.$id);
            }

            // Visiteur non connecté (D-17, PS-5) : par IP, sur toute l'API ; 0 = sans limite (urgence).
            $guest = (int) config('identity.api_guest_rate_per_minute');

            return $guest > 0 ? Limit::perMinute($guest)->by('api-guest:'.$request->ip()) : Limit::none();
        });

        RateLimiter::for('login', function (Request $request) {
            // Le limiteur passe avant LoginRequest : il normalise lui-même le numéro (ou l'email), sinon "3412-3456"
            // et "+509 34123456" auraient chacun leur compteur (revue P8-02, M1).
            $phone = is_string($request->input('phone')) ? PhoneNumber::normalize($request->input('phone')) : '';
            $email = $phone === '' && is_string($request->input('email')) ? Str::lower(trim($request->input('email'))) : '';
            $login = $phone !== '' ? $phone : ($email !== '' ? 'email:'.$email : '');

            $limits = [
                Limit::perMinute(config('identity.login.max_attempts_per_phone'))->by('login:'.$login.'|'.$request->ip()),
                Limit::perMinute(config('identity.login.max_attempts_per_ip'))->by('login-ip:'.$request->ip()),
            ];

            // Par compte, quelle que soit l'IP : borne une attaque répartie sur de nombreuses adresses.
            // Compteur commun au téléphone et à l'email d'un même compte (sinon deux plafonds pour un compte).
            if ($login !== '') {
                $accountId = User::where($phone !== '' ? 'phone' : 'email', $phone !== '' ? $phone : $email)->value('id');
                $limits[] = Limit::perHour(config('identity.login.max_attempts_per_account'))
                    ->by('login-account:'.($accountId !== null ? 'id:'.$accountId : $login));
            }

            return $limits;
        });

        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(5)->by('register:'.$request->ip()));

        // POST /bets : par joueur connecté (V2-C06).
        RateLimiter::for('bets', fn (Request $request) => Limit::perMinute(config('betting.max_bets_per_minute'))
            ->by('bets:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Opérations au guichet des points de vente (V2-H10, D-22, spec § 14.5) : par compte PDV.
        RateLimiter::for('pos-operations', fn (Request $request) => Limit::perMinute(config('pos.operations.max_per_minute'))
            ->by('pos-operations:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Envoi d'un dossier KYC (V2-C03), par joueur : jusqu’à 3 fichiers de 5 Mo à chiffrer, pas de rafale.
        RateLimiter::for('kyc', fn (Request $request) => Limit::perHour(10)
            ->by('kyc:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // MFA, par compte : sans plafond long, 5 essais/min laissent 7 200 essais par jour (revue P8-02, M2).
        RateLimiter::for('mfa', function (Request $request) {
            $id = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return [
                Limit::perMinute(config('identity.mfa.max_attempts_per_minute'))->by('mfa:'.$id),
                Limit::perHour(config('identity.mfa.max_attempts_per_hour'))->by('mfa-hour:'.$id),
                Limit::perDay(config('identity.mfa.max_attempts_per_day'))->by('mfa-day:'.$id),
            ];
        });

        // Le limiteur passe avant la validation : un email envoyé en tableau ne doit pas provoquer de 500 (revue P8-02, F4).
        RateLimiter::for('password-reset', fn (Request $request) => [
            Limit::perMinute(3)->by('password-reset:'.(is_string($request->input('email')) ? Str::lower($request->input('email')) : '')),
            Limit::perMinute(10)->by('password-reset-ip:'.$request->ip()),
        ]);

        // Catalogue public : 120 requêtes/min par IP (lecture seule, sans authentification).
        // Webhooks des prestataires de paiement (V2-B01), par IP : large, un prestataire envoie par rafales.
        RateLimiter::for('payments-webhook', fn (Request $request) => Limit::perMinute(300)->by('payments-webhook:'.$request->ip()));
        // Dépôts ouverts par un joueur (V2-B02) : 10 par minute, chaque ouverture appelle le prestataire.
        RateLimiter::for('payments-deposit', fn (Request $request) => Limit::perMinute(10)->by('payments-deposit:'.$request->user()?->id));
        // Demandes de retrait d'un joueur (V2-B03) : 5 par minute.
        RateLimiter::for('payments-withdrawal', fn (Request $request) => Limit::perMinute(5)->by('payments-withdrawal:'.$request->user()?->id));

        RateLimiter::for('catalogue', fn (Request $request) => Limit::perMinute(120)->by('catalogue:'.$request->ip()));
        // Cotes en direct relues toutes les 3 s par page ouverte (D-20) ; large, plusieurs joueurs partagent souvent une IP.
        RateLimiter::for('live-odds', fn (Request $request) => Limit::perMinute(240)->by('live-odds:'.$request->ip()));
    }
}
