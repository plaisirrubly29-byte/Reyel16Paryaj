<?php

namespace App\Modules\IdentityAccess\Http\Resources;

use App\Models\User;
use App\Modules\IdentityAccess\Services\MfaService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Utilisateur connecté (GET /me). Ne jamais réutiliser pour l'admin : les données y dépendent du rôle.
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'status' => $this->status->value,
            // Vérification d'identité (V2-C03) : détail par GET /me/kyc.
            'kyc_status' => $this->kyc_status->value,
            'roles' => $this->roles->pluck('slug')->values(),
            // Permissions effectives (via les rôles) : le frontend s'en sert pour afficher le menu admin.
            // Confort d'affichage uniquement — chaque route reste protégée par le middleware "permission".
            'permissions' => $this->permissionSlugs()->sort()->values(),
            'is_admin' => $this->isAdmin(),
            // Pour le frontend : rediriger un admin (ou un compte de point de vente, V2-H03) vers l'activation ou la
            // saisie du code MFA.
            'mfa' => [
                'enabled' => $this->mfa_confirmed_at !== null,
                'verified' => app(MfaService::class)->isVerified($this->resource, $request->hasSession() ? $request->session() : null),
                'required' => $this->requiresMfa(),
            ],
            'profile' => $this->whenLoaded('profile', fn () => [
                'first_name' => $this->profile?->first_name,
                'last_name' => $this->profile?->last_name,
                'birth_date' => $this->profile?->birth_date?->toDateString(),
                'country' => $this->profile?->country,
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
