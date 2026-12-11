<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Http\Requests\PosWithdrawalCodeLookupRequest;
use App\Modules\PointOfSale\Http\Resources\PosWithdrawalCodeResource;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Services\PosWithdrawalCodes;

/**
 * Retrait en point de vente au guichet (V2-H12, spec § 2.5) : le caissier saisit le code dicté par le client et voit
 * ce qu'il doit vérifier sur la pièce présentée. Le paiement suit (V2-H12, 2e partie b). PDV et caisse viennent de
 * l'adresse.
 */
class PosWithdrawalController extends Controller
{
    public function __construct(private readonly PosWithdrawalCodes $codes) {}

    public function lookup(PosWithdrawalCodeLookupRequest $request, PosOutlet $outlet, PosRegister $register): PosWithdrawalCodeResource
    {
        return new PosWithdrawalCodeResource($this->codes->lookup($request->user(), $register, $request->code()));
    }
}
