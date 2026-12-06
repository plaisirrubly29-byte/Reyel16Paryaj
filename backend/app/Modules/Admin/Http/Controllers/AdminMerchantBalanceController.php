<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Services\MerchantBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Solde du portefeuille marchand (Plop Plop), réservé au Super Admin (payments.merchant_balance). */
class AdminMerchantBalanceController extends Controller
{
    /** ?refresh=1 relit le solde chez le prestataire au lieu de la valeur gardée une minute. */
    public function show(Request $request, MerchantBalanceService $balance): JsonResponse
    {
        return response()->json(['data' => $balance->snapshot($request->boolean('refresh'))]);
    }
}
