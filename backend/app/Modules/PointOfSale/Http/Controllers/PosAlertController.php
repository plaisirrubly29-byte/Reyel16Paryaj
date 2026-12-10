<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Services\PosAccess;
use App\Modules\PointOfSale\Services\PosAlerts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Alertes (spec § 2.4, § 2.5 et § 8), calcul commun dans PosAlerts :
 * - index : l'Admin de ce PDV (un autre PDV : 404 par ResolvePosOutlet ; un caissier : 403), avec la fiche du client
 *   des retraits à valider et les actions possibles ;
 * - global : le Super Admin et les rôles qui voient les PDV (pos.view), tous les PDV qui ont au moins une alerte, les
 *   plus chargés d'abord, en lecture seule et sans l'identité des clients (V2-H20, décidé le 10/12).
 *
 * Pas d'accusé de lecture : une alerte reste visible pendant sa période (pos.alerts.days). Notifications : V2-E04.
 */
class PosAlertController extends Controller
{
    public function __construct(
        private readonly PosAccess $access,
        private readonly PosAlerts $alerts,
    ) {}

    public function index(Request $request, PosOutlet $outlet): JsonResponse
    {
        if (! $this->access->isOutletAdmin($request->user(), $outlet)) {
            throw new AuthorizationException;
        }

        $alerts = $this->alerts->forOutlet($outlet, $request->user(), withCustomer: true);

        return response()->json(['data' => $alerts['data'], 'meta' => ['count' => $alerts['count']] + self::periods()]);
    }

    public function global(): JsonResponse
    {
        $rows = PosOutlet::query()->orderBy('code')->get(['id', 'code', 'name', 'status'])
            ->map(fn (PosOutlet $outlet) => ['outlet' => $outlet, 'alerts' => $this->alerts->forOutlet($outlet)])
            ->filter(fn (array $row) => $row['alerts']['count'] > 0)
            ->sortByDesc(fn (array $row) => $row['alerts']['count'])
            ->values();

        return response()->json([
            'data' => $rows->map(fn (array $row) => [
                'outlet' => ['id' => (string) $row['outlet']->id, 'code' => $row['outlet']->code, 'name' => $row['outlet']->name, 'status' => $row['outlet']->status->value],
                'count' => $row['alerts']['count'],
                'alerts' => $row['alerts']['data'],
            ])->all(),
            'meta' => ['count' => $rows->sum(fn (array $row) => $row['alerts']['count']), 'outlets' => $rows->count()] + self::periods(),
        ]);
    }

    /** @return array{days: int, stale_session_hours: int} */
    private static function periods(): array
    {
        return ['days' => (int) config('pos.alerts.days'), 'stale_session_hours' => (int) config('pos.alerts.stale_session_hours')];
    }
}
