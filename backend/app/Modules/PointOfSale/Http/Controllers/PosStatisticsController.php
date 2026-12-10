<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Http\Requests\ReportingPeriodRequest;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Services\PosAccess;
use App\Modules\PointOfSale\Services\PosAudit;
use App\Modules\PointOfSale\Services\PosStatistics;
use App\Modules\PointOfSale\Services\PosStatisticsExport;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Statistiques (V2-H19, spec § 9) : tous les PDV pour le Super Admin (pos.view), un PDV par caisse pour son Admin
 * (un caissier : 403, un autre PDV : 404 par ResolvePosOutlet). Période : ?period=today|yesterday|7d|30d|month|
 * last_month|custom (&from=&to=), journées d'Haïti, comme le tableau de bord de l'administration. Export des mêmes
 * chiffres en classeur Excel (POST …/export, même période dans le corps), tracé dans le journal (pos.statistics_exported).
 */
class PosStatisticsController extends Controller
{
    public function __construct(
        private readonly PosStatistics $statistics,
        private readonly PosAccess $access,
        private readonly PosStatisticsExport $export,
        private readonly PosAudit $posAudit,
        private readonly AuditLogger $audit,
    ) {}

    /** Export Excel (.xlsx) de tous les PDV (pos.view) : les chiffres de l'écran, tracé dans le journal (décidé le 10/12). */
    public function exportGlobal(ReportingPeriodRequest $request): BinaryFileResponse
    {
        $stats = $this->statistics->global($request->period());
        $this->audit->record(AuditAction::PosStatisticsExported, actor: $request->user(),
            metadata: ['scope' => 'all', 'period' => $stats['period'], 'rows' => count($stats['rows']), 'format' => 'xlsx']);

        return $this->export->download($stats, 'tous-les-pdv', byRegister: false);
    }

    /** Export Excel (.xlsx) d'un PDV par caisse, pour son Admin seulement ; tracé dans le journal du PDV. */
    public function exportOutlet(ReportingPeriodRequest $request, PosOutlet $outlet): BinaryFileResponse
    {
        if (! $this->access->isOutletAdmin($request->user(), $outlet)) {
            throw new AuthorizationException;
        }

        $stats = $this->statistics->outlet($outlet, $request->period());
        $this->posAudit->record(AuditAction::PosStatisticsExported, $outlet, actor: $request->user(),
            metadata: ['scope' => 'outlet', 'period' => $stats['period'], 'rows' => count($stats['rows']), 'format' => 'xlsx']);

        return $this->export->download($stats, $outlet->code, byRegister: true);
    }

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
