<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Http\Resources\AdminPosOperationResource;
use App\Modules\PointOfSale\Models\PosCounterOperation;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Services\PosAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Journal des opérations au guichet d'un PDV, pour son Admin (V2-H21, spec § 7) : lecture seule, opérations réussies
 * seulement, mêmes filtres que le journal du Super Admin (V2-H20). Le PDV vient de l'URL résolue côté serveur
 * (ResolvePosOutlet) : aucun filtre ne permet d'en sortir. Un caissier est refusé.
 */
class PosOperationController extends Controller
{
    public function index(Request $request, PosOutlet $outlet, PosAccess $access): AnonymousResourceCollection
    {
        if (! $access->isOutletAdmin($request->user(), $outlet)) {
            throw new AuthorizationException;
        }

        return AdminPosOperationResource::collection(
            AdminPosOperationController::filtered($request, PosCounterOperation::query()->where('outlet_id', $outlet->id)),
        );
    }
}
