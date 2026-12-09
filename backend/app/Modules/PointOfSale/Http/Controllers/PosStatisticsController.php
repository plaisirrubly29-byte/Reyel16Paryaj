<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Http\Requests\ReportingPeriodRequest;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Services\PosAccess;
use App\Modules\PointOfSale\Services\PosStatistics;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;

/**
 * Statistiques (V2-H19, spec § 9) : tous les PDV pour le Super Admin (pos.view), un PDV par caisse pour son Admin
 * (un caissier : 403, un autre PDV : 404 par ResolvePosOutlet). Période : ?period=today|yesterday|7d|30d|month|
 * last_month|custom (&from=&to=), journées d'Haïti, comme le tableau de bord de l'administration.
 */
class PosStatisticsController extends Controller
{
    public function __construct(
        private readonly PosStatistics $statistics,
        private readonly PosAccess $access,
    ) {}

    public function global(ReportingPeriodRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->statistics->global($request->period())]);
    }

    public function outlet(ReportingPeriodRequest $request, PosOutlet $outlet): JsonResponse
    {
        if (! $this->access->isOutletAdmin($request->user(), $outlet)) {
            throw new AuthorizationException;
        }

        return response()->json(['data' => $this->statistics->outlet($outlet, $request->period())]);
    }
}
