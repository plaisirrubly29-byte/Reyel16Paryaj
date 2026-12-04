<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\PointOfSale\Enums\CashSessionStatus;
use App\Modules\PointOfSale\Enums\OutletStatus;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Enums\PrintProfile;
use App\Modules\PointOfSale\Enums\RegisterStatus;
use App\Modules\PointOfSale\Enums\StaffStatus;
use App\Modules\PointOfSale\Models\PosAssignmentPermission;
use App\Modules\PointOfSale\Models\PosCashSession;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Support\Http\ApiException;
use App\Support\TransactionLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Caisses d'un point de vente et attributions (V2-H06, spec § 4 et § 5) : l'Admin PDV crée ses caisses (code donné
 * par le serveur, K2 ; créées inactives, K3), choisit leur profil d'impression, les active ou les désactive, et attribue
 * ses caissiers avec leurs opérations permises (K1). Seul le Super Admin attribue une caisse à l'Admin PDV lui-même
 * (K4) : personne ne se donne de droits. Un PDV fermé ne change plus (K6) ; un PDV suspendu se prépare encore.
 * Chaque changement est audité (PosAudit), visible de l'Admin du PDV.
 */
class PosRegisterService
{
    public function __construct(private readonly PosAudit $audit) {}

    /** @throws ApiException outlet_closed */
    public function create(User $actor, PosOutlet $outlet, string $name, ?PrintProfile $profile): PosRegister
    {
        return DB::transaction(function () use ($actor, $outlet, $name, $profile) {
            $outlet = $this->lockOpen($outlet);
            // Deux créations simultanées dans le même PDV ne prennent pas le même code.
            TransactionLock::acquire('pos_registers:code:'.$outlet->id);

            $register = PosRegister::create([
                'outlet_id' => $outlet->id,
                'code' => $this->nextCode($outlet),
                'name' => $name,
                'print_profile' => $profile ?? PrintProfile::Desktop80,
            ])->refresh();

            $this->audit->record(AuditAction::PosRegisterCreated, $outlet, $register, actor: $actor, after: $this->snapshot($register));

            return $register;
        });
    }

    /**
     * Nom et profil d'impression (§ 5.3 : le nouveau profil vaut pour le ticket suivant).
     *
     * @param  array{name?: string, print_profile?: string}  $changes
     *
     * @throws ApiException no_change | outlet_closed
     */
    public function update(User $actor, PosRegister $register, array $changes): PosRegister
    {
        return DB::transaction(function () use ($actor, $register, $changes) {
            [$outlet, $register] = $this->lockRegister($register);
            $before = $this->snapshot($register);
            $register->fill(array_intersect_key($changes, array_flip(['name', 'print_profile'])));

            if (! $register->isDirty()) {
                throw new ApiException('no_change', __('Aucune modification.'), 422);
            }

            $register->save();
            $this->audit->record(AuditAction::PosRegisterUpdated, $outlet, $register, actor: $actor, before: $before, after: $this->snapshot($register));

            return $register;
        });
    }

    /** @throws ApiException no_change | outlet_closed */
    public function setStatus(User $actor, PosRegister $register, RegisterStatus $status): PosRegister
    {
        return DB::transaction(function () use ($actor, $register, $status) {
            [$outlet, $register] = $this->lockRegister($register);
            $from = $register->status;

            if ($from === $status) {
                throw new ApiException('no_change', __('Cette caisse a déjà ce statut.'), 422);
            }

            $register->status = $status;
            $register->save();

            $this->audit->record(AuditAction::PosRegisterStatusChanged, $outlet, $register, actor: $actor,
                before: ['status' => $from->value], after: ['status' => $status->value]);

            return $register;
        });
    }

    /**
     * L'Admin PDV attribue une caisse à un caissier actif de son PDV, avec ses opérations ; les permissions envoyées
     * remplacent les précédentes. Un caissier d'un autre PDV n'existe pas pour lui (404). Se viser soi-même est refusé
     * et audité (K4 : seul le Super Admin attribue une caisse à l'Admin PDV).
     *
     * @param  list<PosOperation>  $operations
     *
     * @throws AuthorizationException soi-même
     * @throws ApiException cashier_disabled | no_change | outlet_closed
     */
    public function assignByOutletAdmin(User $actor, PosRegister $register, int $userId, array $operations): PosRegisterAssignment
    {
        $this->refuseSelf($actor, $register, $userId);

        return DB::transaction(function () use ($actor, $register, $userId, $operations) {
            [$outlet, $register] = $this->lockRegister($register);
            $cashier = $this->cashierOf($outlet, $userId);

            return $this->replace($actor, $outlet, $register, $cashier, $operations, null);
        });
    }

    /**
     * Le Super Admin attribue une caisse à l'Admin de ce PDV (K4, spec § 1.1 : il y opère alors comme caissier). Motif
     * obligatoire.
     *
     * @param  list<PosOperation>  $operations
     *
     * @throws ValidationException compte qui n'est pas l'Admin de ce PDV
     * @throws ApiException no_change | outlet_closed
     */
    public function assignOutletAdmin(User $actor, PosRegister $register, int $userId, array $operations, string $reason): PosRegisterAssignment
    {
        return DB::transaction(function () use ($actor, $register, $userId, $operations, $reason) {
            [$outlet, $register] = $this->lockRegister($register);
            $admin = $this->outletAdmin($outlet, $userId);

            return $this->replace($actor, $outlet, $register, $admin, $operations, $reason);
        });
    }

    /**
     * Retire la caisse à un caissier de ce PDV (Admin PDV), avec ses permissions.
     *
     * @throws AuthorizationException soi-même
     * @throws ApiException outlet_closed
     */
    public function unassignByOutletAdmin(User $actor, PosRegister $register, int $userId): void
    {
        $this->refuseSelf($actor, $register, $userId);

        DB::transaction(function () use ($actor, $register, $userId) {
            [$outlet, $register] = $this->lockRegister($register);
            $this->remove($actor, $outlet, $register, $this->cashierOf($outlet, $userId, allowDisabled: true), null);
        });
    }

    /** Retire la caisse à l'Admin de ce PDV (Super Admin, motif obligatoire). */
    public function unassignOutletAdmin(User $actor, PosRegister $register, int $userId, string $reason): void
    {
        DB::transaction(function () use ($actor, $register, $userId, $reason) {
            [$outlet, $register] = $this->lockRegister($register);
            $this->remove($actor, $outlet, $register, $this->outletAdmin($outlet, $userId), $reason);
        });
    }

    /**
     * Prêt à ouvrir (J4, partie caisse) : une caisse active attribuée à un caissier actif de ce PDV.
     */
    public function hasStaffedActiveRegister(PosOutlet $outlet): bool
    {
        return PosRegisterAssignment::query()
            ->whereHas('register', fn ($q) => $q->where('outlet_id', $outlet->id)->where('status', RegisterStatus::Active->value))
            ->whereIn('user_id', PosStaff::query()->select('user_id')
                ->where('outlet_id', $outlet->id)
                ->where('status', StaffStatus::Active->value))
            ->exists();
    }

    /** @param list<PosOperation> $operations */
    private function replace(User $actor, PosOutlet $outlet, PosRegister $register, User $target, array $operations, ?string $reason): PosRegisterAssignment
    {
        $assignment = PosRegisterAssignment::where('register_id', $register->id)->where('user_id', $target->id)->first();
        $before = $assignment === null ? [] : ['operations' => $this->operationsOf($assignment)];
        $after = ['operations' => $this->sorted($operations)];

        if ($before === $after) {
            throw new ApiException('no_change', __('Ces opérations sont déjà attribuées.'), 422);
        }

        $assignment ??= PosRegisterAssignment::create(['register_id' => $register->id, 'user_id' => $target->id, 'assigned_by' => $actor->id]);
        PosAssignmentPermission::where('assignment_id', $assignment->id)->delete();

        foreach ($after['operations'] as $operation) {
            PosAssignmentPermission::create(['assignment_id' => $assignment->id, 'operation' => $operation, 'granted_by' => $actor->id]);
        }

        $this->audit->record(AuditAction::PosAssignmentChanged, $outlet, $register, subject: $target, actor: $actor, reason: $reason,
            before: $before, after: $after + ['user_id' => $target->id]);

        return $assignment->load('permissions');
    }

    private function remove(User $actor, PosOutlet $outlet, PosRegister $register, User $target, ?string $reason): void
    {
        $assignment = PosRegisterAssignment::where('register_id', $register->id)->where('user_id', $target->id)->first();

        if ($assignment === null) {
            abort(404);
        }

        // V2-H09 (M8) : une session ouverte se ferme d'abord, au besoin par une fermeture forcée.
        if (PosCashSession::where('register_id', $register->id)->where('cashier_id', $target->id)
            ->where('status', CashSessionStatus::Open->value)->exists()) {
            throw new ApiException('session_open', __('Ce caissier a une session ouverte sur cette caisse : fermez-la d\'abord.'), 409);
        }

        $before = ['user_id' => $target->id, 'operations' => $this->operationsOf($assignment)];
        PosAssignmentPermission::where('assignment_id', $assignment->id)->delete();
        $assignment->delete();

        $this->audit->record(AuditAction::PosAssignmentRemoved, $outlet, $register, subject: $target, actor: $actor, reason: $reason, before: $before);
    }

    /** @throws AuthorizationException */
    private function refuseSelf(User $actor, PosRegister $register, int $userId): void
    {
        if ((int) $actor->id !== $userId) {
            return;
        }

        // Hors transaction : le refus reste journalisé.
        $this->audit->record(AuditAction::PosAccessDenied, $register->outlet, $register, actor: $actor, result: 'refused',
            metadata: ['reason' => 'self_assignment']);

        throw new AuthorizationException(__('Seul le Super Admin peut vous attribuer une caisse.'));
    }

    /**
     * Caissier de ce PDV ; un compte hors de ce PDV donne 404, comme un compte inexistant (spec § 14.4).
     *
     * @throws ApiException cashier_disabled
     */
    private function cashierOf(PosOutlet $outlet, int $userId, bool $allowDisabled = false): User
    {
        $staff = PosStaff::where('outlet_id', $outlet->id)->where('user_id', $userId)
            ->whereHas('user', fn ($q) => $q->where('account_type', AccountType::Cashier->value))
            ->with('user')
            ->first();

        if ($staff === null) {
            abort(404);
        }

        if (! $allowDisabled && ($staff->status !== StaffStatus::Active || ! $staff->user->status->canAuthenticate())) {
            throw new ApiException('cashier_disabled', __('Ce caissier est désactivé.'), 422);
        }

        return $staff->user;
    }

    /** @throws ValidationException */
    private function outletAdmin(PosOutlet $outlet, int $userId): User
    {
        if ($outlet->admin_user_id === null || (int) $outlet->admin_user_id !== $userId) {
            throw ValidationException::withMessages(['user' => __('Ce compte n\'est pas l\'Admin PDV de ce point de vente.')]);
        }

        return User::findOrFail($userId);
    }

    /**
     * Relit la caisse et son PDV verrouillés ; un PDV fermé ne change plus (K6).
     *
     * @return array{0: PosOutlet, 1: PosRegister}
     */
    private function lockRegister(PosRegister $register): array
    {
        $outlet = $this->lockOpen($register->outlet);

        return [$outlet, PosRegister::whereKey($register->id)->lockForUpdate()->firstOrFail()];
    }

    /** @throws ApiException outlet_closed */
    private function lockOpen(PosOutlet $outlet): PosOutlet
    {
        $outlet = PosOutlet::whereKey($outlet->id)->lockForUpdate()->firstOrFail();

        if ($outlet->status === OutletStatus::Closed) {
            throw new ApiException('outlet_closed', __('Ce point de vente est fermé définitivement.'), 409);
        }

        return $outlet;
    }

    /** C1, C2… dans le PDV ; un code n'est jamais réutilisé (aucune caisse n'est supprimée). */
    private function nextCode(PosOutlet $outlet): string
    {
        $max = PosRegister::where('outlet_id', $outlet->id)->pluck('code')
            ->map(fn (string $code) => preg_match('/^C(\d+)$/', $code, $m) ? (int) $m[1] : 0)
            ->max() ?? 0;

        return 'C'.($max + 1);
    }

    /** @return list<string> */
    private function operationsOf(PosRegisterAssignment $assignment): array
    {
        return $this->sorted(PosAssignmentPermission::where('assignment_id', $assignment->id)->get()->pluck('operation')->all());
    }

    /**
     * @param  list<PosOperation>  $operations
     * @return list<string>
     */
    private function sorted(array $operations): array
    {
        $values = array_values(array_unique(array_map(fn (PosOperation $o) => $o->value, $operations)));
        sort($values);

        return $values;
    }

    /** @return array<string, mixed> */
    private function snapshot(PosRegister $register): array
    {
        return ['code' => $register->code, 'name' => $register->name, 'status' => $register->status->value, 'print_profile' => $register->print_profile->value];
    }
}
