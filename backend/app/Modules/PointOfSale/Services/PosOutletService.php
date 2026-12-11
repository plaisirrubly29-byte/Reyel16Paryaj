<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\PointOfSale\Enums\OutletStatus;
use App\Modules\PointOfSale\Enums\StaffStatus;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Support\Http\ApiException;
use App\Support\TransactionLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Gestion des points de vente par le Super Admin (V2-H05, spec § 3, D-22 PV-3) : création toujours inactive, code
 * attribué par le serveur, statut, Admin PDV. Chaque changement est audité (PosAudit) ; le statut et l'Admin PDV
 * exigent un motif. Un PDV fermé ne change plus.
 */
class PosOutletService
{
    public function __construct(
        private readonly PosAudit $audit,
        private readonly PosRegisterService $registers,
    ) {}

    public function create(User $actor, string $name, ?string $address): PosOutlet
    {
        return DB::transaction(function () use ($actor, $name, $address) {
            // Deux créations simultanées ne prennent pas le même code.
            TransactionLock::acquire('pos_outlets:code');

            $outlet = PosOutlet::create([
                'code' => $this->nextCode(),
                'name' => $name,
                'address' => $address,
                'created_by' => $actor->id,
            ])->refresh();

            $this->audit->record(AuditAction::PosOutletCreated, $outlet, actor: $actor, after: $this->snapshot($outlet));

            return $outlet;
        });
    }

    /** @param array{name?: string, address?: string|null} $changes */
    public function update(User $actor, PosOutlet $outlet, array $changes): PosOutlet
    {
        return DB::transaction(function () use ($actor, $outlet, $changes) {
            $outlet = $this->lockOpen($outlet);
            $before = $this->snapshot($outlet);
            $outlet->fill(array_intersect_key($changes, array_flip(['name', 'address'])));

            if (! $outlet->isDirty()) {
                throw new ApiException('no_change', __('Aucune modification.'), 422);
            }

            $outlet->save();
            $this->audit->record(AuditAction::PosOutletUpdated, $outlet, actor: $actor, before: $before, after: $this->snapshot($outlet));

            return $outlet;
        });
    }

    /**
     * Activer (PDV prêt, J4), suspendre, réactiver ou fermer (définitif). Motif obligatoire.
     *
     * @throws ApiException invalid_status_transition | outlet_not_ready | outlet_closed
     */
    public function changeStatus(User $actor, PosOutlet $outlet, OutletStatus $to, string $reason): PosOutlet
    {
        return DB::transaction(function () use ($actor, $outlet, $to, $reason) {
            $outlet = $this->lockOpen($outlet);
            $from = $outlet->status;

            if (! $from->canBecome($to)) {
                throw new ApiException('invalid_status_transition', __('Ce changement de statut n\'est pas permis.'), 409);
            }

            if ($to === OutletStatus::Active) {
                $this->assertReady($outlet);
            }

            $outlet->status = $to;
            $outlet->activated_at ??= $to === OutletStatus::Active ? now() : null;
            $outlet->save();

            $this->audit->record(AuditAction::PosOutletStatusChanged, $outlet, actor: $actor, reason: $reason,
                before: ['status' => $from->value], after: ['status' => $to->value]);

            return $outlet;
        });
    }

    /**
     * Nomme ou remplace l'Admin PDV (spec § 1.1) : un compte Admin PDV qui peut se connecter. L'ancien perd l'accès à
     * la requête suivante (PosAccess) ; le nouveau voit les demandes en attente du PDV. Motif obligatoire, visible du
     * Super Admin seul (il peut parler de l'ancien Admin).
     *
     * @throws ValidationException compte qui n'est pas un Admin PDV actif
     * @throws ApiException no_change | outlet_closed
     */
    public function assignAdmin(User $actor, PosOutlet $outlet, User $admin, string $reason): PosOutlet
    {
        return DB::transaction(function () use ($actor, $outlet, $admin, $reason) {
            $outlet = $this->lockOpen($outlet);

            if ($admin->account_type !== AccountType::PosAdmin || ! $admin->status->canAuthenticate()) {
                throw ValidationException::withMessages(['admin_user_id' => __('Choisissez un compte Admin PDV actif.')]);
            }

            if ((int) $outlet->admin_user_id === (int) $admin->id) {
                throw new ApiException('no_change', __('Ce compte est déjà l\'Admin de ce point de vente.'), 422);
            }

            $before = ['admin_user_id' => $outlet->admin_user_id];
            $outlet->admin_user_id = $admin->id;
            $outlet->save();

            $this->audit->record(AuditAction::PosOutletAdminChanged, $outlet, actor: $actor, reason: $reason,
                before: $before, after: ['admin_user_id' => $admin->id], visibleToOutletAdmin: false);

            return $outlet;
        });
    }

    /**
     * Prêt à ouvrir (J4) : un Admin PDV actif, au moins un caissier actif et une caisse active attribuée à un caissier
     * actif (V2-H06).
     *
     * @throws ApiException outlet_not_ready
     */
    private function assertReady(PosOutlet $outlet): void
    {
        $missing = [];

        if ($outlet->admin === null || ! $outlet->admin->status->canAuthenticate()) {
            $missing[] = 'admin';
        }

        $cashiers = PosStaff::where('outlet_id', $outlet->id)->where('status', StaffStatus::Active->value)
            ->whereHas('user', fn ($q) => $q->where('account_type', AccountType::Cashier->value))
            ->exists();

        if (! $cashiers) {
            $missing[] = 'cashier';
        }

        if (! $this->registers->hasStaffedActiveRegister($outlet)) {
            $missing[] = 'register';
        }

        if ($missing !== []) {
            throw new ApiException('outlet_not_ready', __('Ce point de vente n\'est pas prêt : il lui faut un Admin PDV, au moins un caissier actif et une caisse active attribuée à un caissier.'), 422, ['missing' => $missing]);
        }
    }

    /** Relit le PDV verrouillé ; un PDV fermé ne change plus. */
    private function lockOpen(PosOutlet $outlet): PosOutlet
    {
        $outlet = PosOutlet::whereKey($outlet->id)->lockForUpdate()->firstOrFail();

        if ($outlet->status === OutletStatus::Closed) {
            throw new ApiException('outlet_closed', __('Ce point de vente est fermé définitivement.'), 409);
        }

        return $outlet;
    }

    private function nextCode(): string
    {
        $last = PosOutlet::where('code', 'like', 'PDV-%')->orderByDesc('code')->value('code');
        $next = $last === null ? 1 : ((int) substr($last, 4)) + 1;

        return sprintf('PDV-%04d', $next);
    }

    /** @return array<string, mixed> */
    private function snapshot(PosOutlet $outlet): array
    {
        return ['code' => $outlet->code, 'name' => $outlet->name, 'address' => $outlet->address, 'status' => $outlet->status->value];
    }
}
