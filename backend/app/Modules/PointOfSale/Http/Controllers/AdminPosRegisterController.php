<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Http\Resources\PosRegisterResource;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Services\PosRegisterService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Caisses d'un PDV côté Super Admin (V2-H06) : consultation (pos.view) ; attribution d'une caisse à l'Admin de ce PDV
 * (pos.manage, motif obligatoire, choix K4). Les caissiers sont attribués par l'Admin PDV dans son espace.
 */
class AdminPosRegisterController extends Controller
{
    public function __construct(private readonly PosRegisterService $registers) {}

    public function index(PosOutlet $outlet): AnonymousResourceCollection
    {
        return PosRegisterResource::collection($outlet->registers()->with(['assignments.user:id,name', 'assignments.permissions'])->orderBy('id')->get());
    }

    public function assign(Request $request, PosOutlet $outlet, PosRegister $register, string $user): PosRegisterResource
    {
        $operations = PosRegisterController::operations($request);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']])['reason'];

        $this->registers->assignOutletAdmin($request->user(), $register, (int) $user, $operations, $reason);

        return $this->fresh($register);
    }

    public function unassign(Request $request, PosOutlet $outlet, PosRegister $register, string $user): PosRegisterResource
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']])['reason'];

        $this->registers->unassignOutletAdmin($request->user(), $register, (int) $user, $reason);

        return $this->fresh($register);
    }

    private function fresh(PosRegister $register): PosRegisterResource
    {
        return new PosRegisterResource($register->fresh(['assignments.user:id,name', 'assignments.permissions']));
    }
}
