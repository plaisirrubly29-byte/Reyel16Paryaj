<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Enums\PrintProfile;
use App\Modules\PointOfSale\Enums\RegisterStatus;
use App\Modules\PointOfSale\Http\Resources\PosMyRegisterResource;
use App\Modules\PointOfSale\Http\Resources\PosRegisterBlockResource;
use App\Modules\PointOfSale\Http\Resources\PosRegisterResource;
use App\Modules\PointOfSale\Http\Resources\PosStaffResource;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosRegisterBlock;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Modules\PointOfSale\Services\PosAccess;
use App\Modules\PointOfSale\Services\PosRegisterService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Caisses d'un PDV dans l'espace /pos (V2-H06, spec § 4 et § 5). Gestion réservée à l'Admin de ce PDV (un caissier
 * reçoit 403) ; « mes caisses » pour tout compte du PDV. Le PDV est déjà vérifié dans le périmètre (ResolvePosOutlet),
 * la caisse cherchée dans ce PDV seulement (scopeBindings).
 */
class PosRegisterController extends Controller
{
    public function __construct(
        private readonly PosRegisterService $registers,
        private readonly PosAccess $access,
    ) {}

    public function index(Request $request, PosOutlet $outlet): AnonymousResourceCollection
    {
        $this->authorizeAdmin($request, $outlet);

        return PosRegisterResource::collection($outlet->registers()->with(['assignments.user:id,name', 'assignments.permissions'])->orderBy('id')->get());
    }

    public function store(Request $request, PosOutlet $outlet): JsonResponse
    {
        $this->authorizeAdmin($request, $outlet);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'print_profile' => ['nullable', Rule::enum(PrintProfile::class)],
        ]);

        $register = $this->registers->create($request->user(), $outlet, $data['name'],
            isset($data['print_profile']) ? PrintProfile::from($data['print_profile']) : null);

        return (new PosRegisterResource($register))->response()->setStatusCode(201);
    }

    public function update(Request $request, PosOutlet $outlet, PosRegister $register): PosRegisterResource
    {
        $this->authorizeAdmin($request, $outlet);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'min:1', 'max:100'],
            'print_profile' => ['sometimes', 'required', Rule::enum(PrintProfile::class)],
        ]);

        return new PosRegisterResource($this->registers->update($request->user(), $register, $data));
    }

    public function status(Request $request, PosOutlet $outlet, PosRegister $register): PosRegisterResource
    {
        $this->authorizeAdmin($request, $outlet);
        $data = $request->validate(['status' => ['required', Rule::enum(RegisterStatus::class)]]);

        return new PosRegisterResource($this->registers->setStatus($request->user(), $register, RegisterStatus::from($data['status'])));
    }

    /** Remplace les opérations permises du caissier sur cette caisse (au moins une). */
    public function assign(Request $request, PosOutlet $outlet, PosRegister $register, string $user): PosRegisterResource
    {
        $this->authorizeAdmin($request, $outlet);
        $operations = self::operations($request);

        $this->registers->assignByOutletAdmin($request->user(), $register, (int) $user, $operations);

        return $this->fresh($register);
    }

    public function unassign(Request $request, PosOutlet $outlet, PosRegister $register, string $user): PosRegisterResource
    {
        $this->authorizeAdmin($request, $outlet);
        $this->registers->unassignByOutletAdmin($request->user(), $register, (int) $user);

        return $this->fresh($register);
    }

    /** Caissiers de ce PDV, actifs ou désactivés, avec leurs caisses. */
    public function staff(Request $request, PosOutlet $outlet): AnonymousResourceCollection
    {
        $this->authorizeAdmin($request, $outlet);

        $staff = PosStaff::where('outlet_id', $outlet->id)
            ->with(['user:id,name', 'assignments' => fn ($q) => $q->whereHas('register', fn ($r) => $r->where('outlet_id', $outlet->id))])
            ->orderBy('id')
            ->get();

        return PosStaffResource::collection($staff);
    }

    /** Caisses attribuées au compte connecté dans ce PDV, avec ses opérations (caissier, ou Admin PDV attribué). */
    public function mine(Request $request, PosOutlet $outlet): AnonymousResourceCollection
    {
        $assignments = PosRegisterAssignment::where('user_id', $request->user()->id)
            ->whereHas('register', fn ($q) => $q->where('outlet_id', $outlet->id))
            ->with(['register.blocks' => fn ($q) => $q->active(), 'permissions'])
            ->orderBy('register_id')
            ->get();

        return PosMyRegisterResource::collection($assignments);
    }

    /** Blocages en cours sur les caisses de ce PDV (V2-H07, L5) : lecture seule, sans motif ; seul le Super Admin lève. */
    public function blocks(Request $request, PosOutlet $outlet): AnonymousResourceCollection
    {
        $this->authorizeAdmin($request, $outlet);

        $blocks = PosRegisterBlock::active()
            ->whereIn('register_id', $outlet->registers()->select('id'))
            ->with('register:id,code')
            ->orderBy('id')
            ->get();

        return PosRegisterBlockResource::collection($blocks);
    }

    /** @return list<PosOperation> */
    public static function operations(Request $request): array
    {
        $data = $request->validate([
            'operations' => ['required', 'array', 'min:1'],
            'operations.*' => ['required', 'distinct', Rule::enum(PosOperation::class)],
        ]);

        return array_map(fn (string $o) => PosOperation::from($o), array_values($data['operations']));
    }

    /** @throws AuthorizationException compte qui n'est pas l'Admin de ce PDV (un caissier) */
    private function authorizeAdmin(Request $request, PosOutlet $outlet): void
    {
        if (! $this->access->isOutletAdmin($request->user(), $outlet)) {
            throw new AuthorizationException;
        }
    }

    private function fresh(PosRegister $register): PosRegisterResource
    {
        return new PosRegisterResource($register->fresh(['assignments.user:id,name', 'assignments.permissions']));
    }
}
