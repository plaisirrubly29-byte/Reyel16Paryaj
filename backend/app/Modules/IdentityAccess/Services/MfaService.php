<?php

namespace App\Modules\IdentityAccess\Services;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Services\AuditLogger;
use App\Support\Http\ApiException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * MFA TOTP obligatoire pour les comptes administratifs.
 *
 * Parcours : setup (secret + QR) → confirm (premier code, codes de secours affichés une fois)
 * → à chaque connexion : verify (code TOTP ou code de secours) avant toute route admin.
 */
class MfaService
{
    public const SESSION_KEY = 'mfa_verified_user_id';

    /** Dernière requête d'administration (secondes) : au-delà de l'inactivité permise, nouveau code MFA (V2-C06). */
    public const LAST_ACTIVITY_KEY = 'mfa_last_activity_at';

    public const RECOVERY_CODES = 8;

    public function __construct(private readonly AuditLogger $audit) {}

    public function isEnabled(User $user): bool
    {
        return $user->mfa_confirmed_at !== null;
    }

    /**
     * Code MFA validé dans cette session, et administration utilisée depuis moins de
     * identity.session.admin_mfa_idle_minutes (revue P8-02 F12, V2-C06) : sinon le frontend redemande le code.
     */
    public function isVerified(User $user, ?Session $session): bool
    {
        if ($session === null || $session->get(self::SESSION_KEY) !== $user->getKey()) {
            return false;
        }

        $lastActivity = $session->get(self::LAST_ACTIVITY_KEY);

        return ! is_int($lastActivity)
            || now()->getTimestamp() - $lastActivity <= (int) config('identity.session.admin_mfa_idle_minutes') * 60;
    }

    /** Requête d'administration servie : repousse l'échéance d'inactivité du MFA. */
    public function touch(Session $session): void
    {
        $session->put(self::LAST_ACTIVITY_KEY, now()->getTimestamp());
    }

    /**
     * Génère un nouveau secret (non actif tant qu'il n'est pas confirmé).
     *
     * @return array{secret: string, otpauth_uri: string}
     */
    public function setup(User $user): array
    {
        if ($this->isEnabled($user)) {
            throw new ApiException('mfa_already_enabled', __('La double authentification est déjà activée.'), 409);
        }

        $secret = Totp::generateSecret();
        $user->forceFill(['mfa_secret' => $secret, 'mfa_last_used_step' => null])->save();

        return [
            'secret' => $secret,
            // Email facultatif depuis la connexion par téléphone : le numéro sert alors de nom de compte (revue P8-02, F1).
            'otpauth_uri' => Totp::provisioningUri($secret, $user->email ?? $user->phone, (string) config('app.name')),
        ];
    }

    /**
     * Active le MFA avec un premier code valide.
     *
     * @return list<string> codes de secours en clair, à afficher une seule fois
     */
    public function confirm(User $user, string $code, Session $session): array
    {
        if ($this->isEnabled($user)) {
            throw new ApiException('mfa_already_enabled', __('La double authentification est déjà activée.'), 409);
        }

        if ($user->mfa_secret === null) {
            throw new ApiException('mfa_setup_required', __('Commencez par configurer la double authentification.'), 409);
        }

        $this->consumeTotp($user, $code);

        $codes = $this->newRecoveryCodes($user);
        $user->forceFill(['mfa_confirmed_at' => now()])->save();
        // Jamais le secret, le code ni les codes de secours (audit du 18/11/2026).
        $this->audit->record(AuditAction::MfaEnabled, $user, after: ['mfa_enabled' => true], actor: $user);
        // Nouvel identifiant de session, comme verify : un identifiant fixé avant ne devient pas une session MFA (P8-02, F3).
        $session->migrate(true);
        $session->put(self::SESSION_KEY, $user->getKey());
        $this->touch($session);

        return $codes;
    }

    /** Valide la session courante avec un code TOTP ou un code de secours (consommé). */
    public function verify(User $user, ?string $code, ?string $recoveryCode, Session $session): void
    {
        if (! $this->isEnabled($user)) {
            throw new ApiException('mfa_setup_required', __('Commencez par configurer la double authentification.'), 409);
        }

        $method = $recoveryCode !== null && $recoveryCode !== '' ? 'recovery_code' : 'totp';

        try {
            if ($method === 'recovery_code') {
                $this->consumeRecoveryCode($user, $recoveryCode);
            } else {
                $this->consumeTotp($user, (string) $code);
            }
        } catch (ApiException $e) {
            $this->recordFailure($user, $method, $session);

            throw $e;
        }

        RateLimiter::clear($this->failuresKey($user));
        $session->migrate(true);
        $session->put(self::SESSION_KEY, $user->getKey());
        $this->touch($session);

        // Méthode utilisée : un code de secours signale souvent un téléphone perdu. Jamais le code lui-même.
        $this->audit->record(AuditAction::MfaVerified, $user, actor: $user, metadata: ['method' => $method]);
    }

    /**
     * Nouveaux codes de secours (les anciens sont invalidés). Exige un code TOTP courant, pas un code de secours :
     * une session admin volée ne suffit pas à obtenir 8 codes durables (revue P8-02, F6). Audité.
     *
     * @return list<string>
     *
     * @throws ApiException invalid_mfa_code, mfa_too_many_failures
     */
    public function regenerateRecoveryCodes(User $user, string $code, Session $session): array
    {
        try {
            $this->consumeTotp($user, $code);
        } catch (ApiException $e) {
            $this->recordFailure($user, 'totp', $session);

            throw $e;
        }

        return DB::transaction(function () use ($user) {
            $codes = $this->newRecoveryCodes($user);
            $this->audit->record(AuditAction::MfaRecoveryCodesRegenerated, $user, actor: $user, metadata: ['count' => count($codes)]);

            return $codes;
        });
    }

    /**
     * Confirmation d'une action sensible par un code TOTP courant (« reconfirmer son identité »), sans toucher à la
     * session : même anti-rejeu et même compte des échecs que la régénération des codes de secours. Pas de code de
     * secours : une session volée ne suffit pas. Utilisée par le déblocage de la saisie des codes de retrait par l'Admin
     * PDV (spec § 2.5, décidé le 09/12).
     *
     * @throws ApiException invalid_mfa_code, mfa_too_many_failures, mfa_setup_required
     */
    public function confirmCode(User $user, string $code, Session $session): void
    {
        if (! $this->isEnabled($user)) {
            throw new ApiException('mfa_setup_required', __('Commencez par configurer la double authentification.'), 409);
        }

        try {
            $this->consumeTotp($user, $code);
        } catch (ApiException $e) {
            $this->recordFailure($user, 'totp', $session);

            throw $e;
        }

        RateLimiter::clear($this->failuresKey($user));
    }

    /**
     * Réinitialise le MFA d'un autre compte, administrateur ou point de vente (appareil perdu). Audité.
     *
     * Ferme aussi toutes les sessions du compte et renouvelle son jeton « se souvenir de moi » : sinon, une session
     * restée ouverte (poste partagé, appareil perdu) pourrait enregistrer son propre authentificateur avant le
     * titulaire (mfa/setup ne demande qu'une session).
     */
    public function reset(User $actor, User $target, string $reason): void
    {
        if (! $actor->hasPermission('roles.manage')) {
            throw new AuthorizationException;
        }

        if ($actor->is($target)) {
            throw new ApiException('cannot_reset_own_mfa', __('Vous ne pouvez pas réinitialiser votre propre double authentification.'), 403);
        }

        DB::transaction(function () use ($actor, $target, $reason) {
            $before = ['mfa_enabled' => $this->isEnabled($target)];

            $target->forceFill([
                'mfa_secret' => null,
                'mfa_confirmed_at' => null,
                'mfa_recovery_codes' => null,
                'mfa_last_used_step' => null,
                'remember_token' => Str::random(60),
            ])->save();

            $closed = $this->closeSessions($target);

            $this->audit->record(AuditAction::MfaReset, $target, $before, ['mfa_enabled' => false, 'sessions_closed' => $closed], $reason, $actor);
        });
    }

    /** Supprime les sessions en base du compte (SESSION_DRIVER=database, comme en Production) ; renvoie leur nombre. */
    private function closeSessions(User $user): int
    {
        if (config('session.driver') !== 'database') {
            return 0;
        }

        return DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->delete();
    }

    /**
     * Échec de mfa/verify : audité (mfa.failed, base des alertes de sécurité) ; après N échecs consécutifs,
     * la session est fermée et il faut repasser par le mot de passe (revue P8-02, M2).
     * La session est fermée AVANT l'écriture d'audit : une base indisponible ne la laisse jamais ouverte.
     *
     * @throws ApiException mfa_too_many_failures
     */
    private function recordFailure(User $user, string $method, Session $session): void
    {
        $failures = RateLimiter::hit($this->failuresKey($user), 3600);
        $loggedOut = $failures >= (int) config('identity.mfa.max_failures_before_logout');

        if ($loggedOut) {
            Log::warning('mfa.too_many_failures', ['user_id' => $user->getKey(), 'consecutive_failures' => $failures]);

            // Le compteur n'est pas remis à zéro : après reconnexion, un nouvel échec referme la session.
            Auth::guard('web')->logout();
            $session->invalidate();
            $session->regenerateToken();
        }

        $this->audit->record(AuditAction::MfaFailed, $user, actor: $user, metadata: [
            'method' => $method,
            'consecutive_failures' => $failures,
            'logged_out' => $loggedOut,
        ]);

        if ($loggedOut) {
            throw new ApiException('mfa_too_many_failures', __('Trop de codes invalides : vous avez été déconnecté. Reconnectez-vous.'), 401);
        }
    }

    private function failuresKey(User $user): string
    {
        return 'mfa-failures:'.$user->getKey();
    }

    private function consumeTotp(User $user, string $code): void
    {
        $this->underLock($user, function (User $locked) use ($code) {
            $step = Totp::verify((string) $locked->mfa_secret, $code);

            // Un code déjà utilisé (même période ou antérieure) est refusé : pas de rejeu.
            if ($step === null || ($locked->mfa_last_used_step !== null && $step <= $locked->mfa_last_used_step)) {
                throw new ApiException('invalid_mfa_code', __('Code de vérification invalide.'), 422);
            }

            $locked->forceFill(['mfa_last_used_step' => $step])->save();
        });
    }

    private function consumeRecoveryCode(User $user, string $code): void
    {
        $hash = $this->hashRecoveryCode($code);

        $this->underLock($user, function (User $locked) use ($hash) {
            $remaining = collect($locked->mfa_recovery_codes ?? []);

            if (! $remaining->contains(fn (string $stored) => hash_equals($stored, $hash))) {
                throw new ApiException('invalid_mfa_code', __('Code de vérification invalide.'), 422);
            }

            $locked->forceFill(['mfa_recovery_codes' => $remaining->reject(fn (string $stored) => hash_equals($stored, $hash))->values()->all()])->save();
        });
    }

    /**
     * Lit l'état MFA verrouillé (SELECT … FOR UPDATE) avant de consommer un code : deux requêtes simultanées
     * ne peuvent pas utiliser le même code TOTP ou de secours (revue P8-02, F5). $user est ensuite mis à jour.
     *
     * @param  \Closure(User): void  $consume
     */
    private function underLock(User $user, \Closure $consume): void
    {
        DB::transaction(function () use ($user, $consume) {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $consume($locked);
            $user->setRawAttributes($locked->getAttributes(), sync: true);
        });
    }

    /** @return list<string> */
    private function newRecoveryCodes(User $user): array
    {
        $codes = collect(range(1, self::RECOVERY_CODES))
            ->map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)))
            ->all();

        $user->forceFill(['mfa_recovery_codes' => array_map($this->hashRecoveryCode(...), $codes)])->save();

        return $codes;
    }

    private function hashRecoveryCode(string $code): string
    {
        return hash_hmac('sha256', Str::lower(trim($code)), (string) config('app.key'));
    }
}
