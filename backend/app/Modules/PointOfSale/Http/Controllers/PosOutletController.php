<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Http\Resources\PosOutletResource;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Services\PosAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Mes points de vente (V2-H04, spec § 7) : la liste du sélecteur de l'Admin PDV, ou le PDV unique du caissier, lue
 * côté serveur. Le PDV d'une fiche est déjà vérifié dans le périmètre par ResolvePosOutlet.
 */
class PosOutletController extends Controller
{
    public function index(Request $request, PosAccess $access): AnonymousResourceCollection
    {
        return PosOutletResource::collection($access->outlets($request->user())->orderBy('code')->get());
    }

    public function show(PosOutlet $outlet): PosOutletResource
    {
        return new PosOutletResource($outlet);
    }
}
