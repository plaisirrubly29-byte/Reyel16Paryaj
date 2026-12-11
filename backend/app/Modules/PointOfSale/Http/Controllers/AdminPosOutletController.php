<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\PointOfSale\Enums\OutletStatus;
use App\Modules\PointOfSale\Enums\StaffStatus;
use App\Modules\PointOfSale\Http\Resources\AdminPosOutletResource;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Services\PosOutletService;
use App\Support\Http\Pagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Points de vente, côté Super Admin (V2-H05, spec § 3) : consultation (pos.view), création, modification, statut et
 * Admin PDV (pos.manage). Un PDV naît inactif (PV-3) ; le statut et l'Admin PDV exigent un motif.
 */
class AdminPosOutletController extends Controller
{
    public function __construct(private readonly PosOutletService $outlets) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(OutletStatus::class)],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $outlets = $this->withCounts(PosOutlet::query())
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['q'] ?? null, function ($q, $v) {
                $like = '%'.mb_strtolower(addcslashes($v, '%_\\')).'%';
                $q->where(fn ($w) => $w->whereRaw('LOWER(code) LIKE ?', [$like])->orWhereRaw('LOWER(name) LIKE ?', [$like]));
            })
            ->orderBy('code')
            ->paginate(Pagination::perPage($request))
            ->withQueryString();

        return AdminPosOutletResource::collection($outlets);
    }

    public function show(PosOutlet $outlet): AdminPosOutletResource
    {
        return new AdminPosOutletResource($this->withCounts(PosOutlet::query())->findOrFail($outlet->id));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'address' => ['nullable', 'string', 'max:255'],
        ]);

        $outlet = $this->outlets->create($request->user(), $data['name'], $data['address'] ?? null);

        return (new AdminPosOutletResource($outlet->loadCount(['registers', 'staff'])))->response()->setStatusCode(201);
    }

    public function update(Request $request, PosOutlet $outlet): AdminPosOutletResource
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:100'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        return $this->fresh($this->outlets->update($request->user(), $outlet, $data));
    }

    public function status(Request $request, PosOutlet $outlet): AdminPosOutletResource
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(OutletStatus::class)->except([OutletStatus::Inactive])],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        return $this->fresh($this->outlets->changeStatus($request->user(), $outlet, OutletStatus::from($data['status']), $data['reason']));
    }

    public function admin(Request $request, PosOutlet $outlet): AdminPosOutletResource
    {
        $data = $request->validate([
            'admin_user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $admin = User::findOrFail($data['admin_user_id']);

        return $this->fresh($this->outlets->assignAdmin($request->user(), $outlet, $admin, $data['reason']));
    }

    /**
     * @param  Builder<PosOutlet>  $query
     * @return Builder<PosOutlet>
     */
    private function withCounts(Builder $query): Builder
    {
        return $query->with('admin:id,name')->withCount([
            'registers',
            'staff' => fn ($q) => $q->where('status', StaffStatus::Active->value),
        ]);
    }

    private function fresh(PosOutlet $outlet): AdminPosOutletResource
    {
        return new AdminPosOutletResource($this->withCounts(PosOutlet::query())->findOrFail($outlet->id));
    }
}
