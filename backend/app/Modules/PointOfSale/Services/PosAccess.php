<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\PointOfSale\Enums\StaffStatus;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosStaff;
use Illuminate\Database\Eloquent\Builder;

/**
 * Périmètre d'un compte de point de vente (V2-H04, spec § 1.1 et § 7) : toujours lu en base à chaque requête, jamais
 * reçu du frontend. Retirer un PDV à son Admin ou désactiver un caissier coupe l'accès à la requête suivante.
 *
 * - Admin PDV : les PDV dont il est l'Admin (pos_outlets.admin_user_id) ;
 * - Caissier : son seul PDV, tant que son rattachement est actif (pos_staff) ;
 * - tout autre compte : aucun PDV (le Super Admin passe par /admin/pos, V2-H05).
 */
class PosAccess
{
    /** @return Builder<PosOutlet> */
    public function outlets(User $user): Builder
    {
        $query = PosOutlet::query();

        return match ($user->account_type) {
            AccountType::PosAdmin => $query->where('admin_user_id', $user->id),
            AccountType::Cashier => $query->whereIn('id', PosStaff::query()
                ->select('outlet_id')
                ->where('user_id', $user->id)
                ->where('status', StaffStatus::Active->value)),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /** PDV du périmètre, ou null : inexistant et hors périmètre donnent le même résultat (spec § 14.4). */
    public function find(User $user, int|string $outletId): ?PosOutlet
    {
        if (! ctype_digit((string) $outletId)) {
            return null;
        }

        return $this->outlets($user)->whereKey((int) $outletId)->first();
    }

    /** Admin de ce PDV (lecture de son audit, gestion à partir de V2-H06). */
    public function isOutletAdmin(User $user, PosOutlet $outlet): bool
    {
        return $user->account_type === AccountType::PosAdmin && (int) $outlet->admin_user_id === (int) $user->id;
    }

    /**
     * Rôle tenu pour l'audit (spec § 10.2) : un Admin PDV qui opère sur une caisse qui lui est attribuée agit comme
     * caissier (§ 1.1) ; un compte administratif agit comme admin.
     *
     * @return 'cashier'|'pos_admin'|'admin'|'system'
     */
    public function actingAs(?User $user, ?int $registerId = null): string
    {
        if ($user === null) {
            return 'system';
        }

        return match (true) {
            $user->account_type === AccountType::Cashier => 'cashier',
            $user->account_type === AccountType::PosAdmin => $registerId !== null
                && PosRegisterAssignment::where('register_id', $registerId)->where('user_id', $user->id)->exists()
                ? 'cashier' : 'pos_admin',
            default => 'admin',
        };
    }
}
