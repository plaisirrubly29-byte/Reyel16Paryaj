<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Services\PasswordResetService;
use App\Modules\PointOfSale\Enums\CashSessionStatus;
use App\Modules\PointOfSale\Enums\OutletStatus;
use App\Modules\PointOfSale\Enums\StaffStatus;
use App\Modules\PointOfSale\Models\PosAssignmentPermission;
use App\Modules\PointOfSale\Models\PosCashSession;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Support\Http\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Comptes des points de vente, créés par le Super Admin seul (V2-H05-2, spec § 1.2, D-22 PV-5) : Admin PDV et
 * caissiers. Le compte naît avec un mot de passe aléatoire que personne ne connaît ; son titulaire reçoit par email le
 * lien du parcours « mot de passe oublié » pour choisir le sien (J1), puis active le MFA à la première connexion (V2-H03).
 * Un caissier est rattaché à un seul PDV dès sa création ; seul le Super Admin le transfère ou le désactive (motif).
 */
class PosAccountService
{
    public function __construct(
        private readonly PosAudit $posAudit,
        private readonly AuditLogger $audit,
        private readonly PasswordResetService $passwords,
    ) {}

    /** @throws ApiException outlet_closed */
    public function create(User $actor, AccountType $type, string $name, string $phone, string $email, ?PosOutlet $outlet): User
    {
        $user = DB::transaction(function () use ($actor, $type, $name, $phone, $email, $outlet) {
            if ($outlet !== null) {
                $this->assertOpen(PosOutlet::whereKey($outlet->id)->lockForUpdate()->firstOrFail());
            }

            $user = new User(['name' => $name, 'phone' => $phone, 'email' => Str::lower($email), 'password' => Str::random(64)]);
            $user->forceFill(['account_type' => $type])->save();

            $after = ['type' => $type->value, 'name' => $name];

            if ($type === AccountType::Cashier && $outlet !== null) {
                PosStaff::create(['user_id' => $user->id, 'outlet_id' => $outlet->id, 'created_by' => $actor->id]);
                $this->posAudit->record(AuditAction::PosAccountCreated, $outlet, subject: $user, actor: $actor,
                    after: $after + ['outlet_id' => $outlet->id], visibleToOutletAdmin: false);
            } else {
                $this->audit->record(AuditAction::PosAccountCreated, $user, actor: $actor, after: $after);
            }

            return $user;
        });

        // Après la transaction : jamais de lien pour un compte qui n'existe pas. Envoi en file d'attente.
        $this->passwords->sendResetLink($user->email);

        return $user;
    }

    /**
     * Transfère un caissier dans un autre PDV (spec § 1.1) : il perd aussitôt ses caisses de l'ancien PDV et leurs
     * permissions d'opération.
     *
     * @throws ApiException not_a_cashier | no_change | outlet_closed | session_open
     */
    public function transfer(User $actor, User $cashier, PosOutlet $to, string $reason): PosStaff
    {
        return DB::transaction(function () use ($actor, $cashier, $to, $reason) {
            $staff = $this->lockStaff($cashier);
            $to = $this->assertOpen(PosOutlet::whereKey($to->id)->lockForUpdate()->firstOrFail());
            $from = $staff->outlet;

            if ((int) $staff->outlet_id === (int) $to->id) {
                throw new ApiException('no_change', __('Ce caissier appartient déjà à ce point de vente.'), 422);
            }

            // V2-H09 (M8) : sa session ouverte se ferme d'abord, au besoin par une fermeture forcée de l'Admin PDV.
            if (PosCashSession::where('cashier_id', $cashier->id)->where('status', CashSessionStatus::Open->value)->exists()) {
                throw new ApiException('session_open', __('Ce caissier a une session de caisse ouverte : fermez-la d\'abord.'), 409);
            }

            $assignments = PosRegisterAssignment::where('user_id', $cashier->id);
            $registers = (clone $assignments)->pluck('register_id')->all();
            // Les permissions d'opération d'abord (clé étrangère), puis les attributions (V2-H06).
            PosAssignmentPermission::whereIn('assignment_id', (clone $assignments)->select('id'))->delete();
            $assignments->delete();

            $staff->outlet_id = $to->id;
            $staff->save();

            // Rattaché à l'ancien PDV, réservé au Super Admin (le motif peut parler du caissier).
            $this->posAudit->record(AuditAction::PosCashierTransferred, $from, subject: $cashier, actor: $actor, reason: $reason,
                before: ['outlet_id' => $from->id, 'register_ids' => $registers], after: ['outlet_id' => $to->id], visibleToOutletAdmin: false);

            return $staff->refresh();
        });
    }

    /**
     * Désactive ou réactive un caissier dans son PDV : désactivé, il perd l'accès à la requête suivante (PosAccess).
     *
     * @throws ApiException not_a_cashier | no_change
     */
    public function setStatus(User $actor, User $cashier, StaffStatus $status, string $reason): PosStaff
    {
        return DB::transaction(function () use ($actor, $cashier, $status, $reason) {
            $staff = $this->lockStaff($cashier);

            if ($staff->status === $status) {
                throw new ApiException('no_change', __('Ce caissier a déjà ce statut.'), 422);
            }

            $before = $staff->status;
            $staff->status = $status;
            $staff->save();

            $this->posAudit->record(AuditAction::PosStaffStatusChanged, $staff->outlet, subject: $cashier, actor: $actor, reason: $reason,
                before: ['status' => $before->value], after: ['status' => $status->value], visibleToOutletAdmin: false);

            return $staff;
        });
    }

    /** @throws ApiException not_a_cashier */
    private function lockStaff(User $cashier): PosStaff
    {
        $staff = $cashier->account_type === AccountType::Cashier
            ? PosStaff::where('user_id', $cashier->id)->lockForUpdate()->first()
            : null;

        if ($staff === null) {
            throw new ApiException('not_a_cashier', __('Ce compte n\'est pas un caissier.'), 422);
        }

        return $staff;
    }

    /** @throws ApiException outlet_closed */
    private function assertOpen(PosOutlet $outlet): PosOutlet
    {
        if ($outlet->status === OutletStatus::Closed) {
            throw new ApiException('outlet_closed', __('Ce point de vente est fermé définitivement.'), 409);
        }

        return $outlet;
    }
}
