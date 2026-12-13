<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\KycStatus;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\UserProfile;
use App\Modules\IdentityAccess\Notifications\ResetPasswordNotification;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * @property int $id
 * @property string $name
 * @property string|null $email
 * @property string $phone
 * @property AccountStatus $status
 * @property string|null $mfa_secret
 * @property Carbon|null $mfa_confirmed_at
 * @property list<string>|null $mfa_recovery_codes
 * @property int|null $mfa_last_used_step
 * @property int|null $max_stake_minor mise maximale par ticket posée par un administrateur (V2-D05)
 * @property int|null $session_reminder_minutes intervalle du rappel de durée de session, null : désactivé (V2-E06)
 * @property KycStatus $kyc_status statut KYC, tenu par KycService (V2-C03)
 * @property Carbon|null $kyc_verified_at
 * @property AccountType $account_type nature du compte (G6, V2-H03), jamais modifiable par le formulaire
 */
#[Fillable(['name', 'email', 'phone', 'password'])]
#[Hidden(['password', 'remember_token', 'mfa_secret', 'mfa_recovery_codes'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Le statut n'est pas "fillable" : il ne change que via les services du module IdentityAccess.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'active',
        'kyc_status' => 'none',
        'account_type' => 'player',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'status' => AccountStatus::class,
            'status_changed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'mfa_secret' => 'encrypted',
            'mfa_confirmed_at' => 'datetime',
            'mfa_recovery_codes' => 'encrypted:array',
            'mfa_last_used_step' => 'integer',
            'max_stake_minor' => 'integer',
            'session_reminder_minutes' => 'integer',
            'kyc_status' => KycStatus::class,
            'kyc_verified_at' => 'datetime',
            'account_type' => AccountType::class,
        ];
    }

    /**
     * Lien de réinitialisation vers le frontend, envoyé en file d'attente.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    /** @return HasOne<UserProfile, $this> */
    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class);
    }

    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles')->withPivot('assigned_by')->withTimestamps();
    }

    public function hasRole(RoleSlug|string $role): bool
    {
        $slug = $role instanceof RoleSlug ? $role->value : $role;

        return $this->roles->contains('slug', $slug);
    }

    /** Compte administratif (au moins un rôle admin) : MFA obligatoire. */
    public function isAdmin(): bool
    {
        return $this->roles->contains('is_admin', true);
    }

    /** Compte d'un point de vente (Admin PDV, caissier, compte technique) : jamais un joueur (D-22, choix A2). */
    public function isPosAccount(): bool
    {
        return $this->account_type->isPointOfSale();
    }

    /** MFA obligatoire : compte administratif ou compte de point de vente (V2-H03 ; agents avec V2-G01). */
    public function requiresMfa(): bool
    {
        return $this->isAdmin() || $this->account_type->requiresMfa();
    }

    /**
     * Permissions obtenues via les rôles (config/permissions.php).
     *
     * @return Collection<int, string>
     */
    public function permissionSlugs(): Collection
    {
        $this->loadMissing('roles.permissions');

        return $this->roles->flatMap(fn (Role $role) => $role->permissions->pluck('slug'))->unique()->values();
    }

    public function hasPermission(string $permission): bool
    {
        return $this->permissionSlugs()->contains($permission);
    }

    /**
     * $permission n'est tenue que par des rôles attribués par un administrateur depuis moins de $hours heures
     * (M3, décision D-07). Un rôle donné depuis le serveur (identity:grant-role, assigned_by null) compte comme ancien.
     */
    public function holdsPermissionOnlyRecently(string $permission, int $hours): bool
    {
        $this->loadMissing('roles.permissions');
        $granting = $this->roles->filter(fn (Role $role) => $role->permissions->contains('slug', $permission));

        return $granting->isNotEmpty() && $granting->every(fn (Role $role) => $role->pivot->assigned_by !== null
            && $role->pivot->created_at?->gt(now()->subHours($hours)));
    }
}
