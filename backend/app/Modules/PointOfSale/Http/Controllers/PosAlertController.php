<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\PointOfSale\Enums\CashSessionStatus;
use App\Modules\PointOfSale\Models\PosAuditEntry;
use App\Modules\PointOfSale\Models\PosCashSession;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Services\PosAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Alertes de l'Admin du PDV (spec § 2.5 et § 8), calculées à partir des données existantes, en lecture seule :
 * - saisie des codes de retrait bloquée sur une caisse (journal du PDV, pos.withdrawal_codes_locked), en cours ou
 *   récente ;
 * - écarts de caisse à l'ouverture ou à la fermeture ;
 * - sessions laissées ouvertes depuis plus de pos.alerts.stale_session_hours heures.
 *
 * Admin de ce PDV seulement (un autre PDV : 404 par ResolvePosOutlet ; un caissier : 403). Pas d'accusé de lecture :
 * une alerte reste visible pendant sa période (pos.alerts.days). Les notifications viendront avec V2-E04.
 */
class PosAlertController extends Controller
{
    private const LIMIT = 50;

    public function __construct(private readonly PosAccess $access) {}

    public function index(Request $request, PosOutlet $outlet): JsonResponse
    {
        if (! $this->access->isOutletAdmin($request->user(), $outlet)) {
            throw new AuthorizationException;
        }

        $days = (int) config('pos.alerts.days');
        $staleHours = (int) config('pos.alerts.stale_session_hours');
        $lockMinutes = (int) config('pos.withdrawal_codes.lock_minutes');
        $since = now()->subDays($days);

        $locks = PosAuditEntry::query()
            ->where('outlet_id', $outlet->id)
            ->where('action', AuditAction::PosWithdrawalCodesLocked->value)
            ->where('created_at', '>=', $since)
            ->with('register:id,code')
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get()
            ->map(function (PosAuditEntry $entry) use ($lockMinutes) {
                $until = $entry->created_at->copy()->addMinutes($lockMinutes);

                return [
                    'id' => (string) $entry->id,
                    'register' => ['id' => (string) $entry->register_id, 'code' => $entry->register?->code],
                    'locked_at' => $entry->created_at->toIso8601String(),
                    'until' => $until->toIso8601String(),
                    'active' => $until->isFuture(),
                ];
            });

        $discrepancies = $this->sessions($outlet)
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $w) => $w->where('opening_alert', true)->where('opened_at', '>=', $since))
                ->orWhere(fn (Builder $w) => $w->where('close_alert', true)->where('closed_at', '>=', $since)))
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get()
            ->flatMap(function (PosCashSession $session) use ($since) {
                $items = [];
                if ($session->close_alert && $session->closed_at?->gte($since)) {
                    $items[] = $this->discrepancy($session, 'closing', (int) $session->difference_minor, $session->closed_at->toIso8601String());
                }
                if ($session->opening_alert && $session->opened_at->gte($since)) {
                    $items[] = $this->discrepancy($session, 'opening', (int) $session->opening_difference_minor, $session->opened_at->toIso8601String());
                }

                return $items;
            })
            ->values();

        $stale = $this->sessions($outlet)
            ->where('status', CashSessionStatus::Open->value)
            ->where('opened_at', '<=', now()->subHours($staleHours))
            ->orderBy('opened_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (PosCashSession $session) => [
                'session_id' => (string) $session->id,
                'register' => ['id' => (string) $session->register_id, 'code' => $session->register?->code],
                'cashier' => ['id' => (string) $session->cashier_id, 'name' => $session->cashier?->name],
                'opened_at' => $session->opened_at->toIso8601String(),
                'hours_open' => (int) $session->opened_at->diffInHours(now(), true),
            ]);

        return response()->json([
            'data' => [
                'code_locks' => $locks,
                'discrepancies' => $discrepancies,
                'stale_sessions' => $stale,
            ],
            'meta' => [
                // Le compteur de l'onglet : blocages en cours, écarts de la période, sessions oubliées.
                'count' => $locks->where('active', true)->count() + $discrepancies->count() + $stale->count(),
                'days' => $days,
                'stale_session_hours' => $staleHours,
            ],
        ]);
    }

    /** @return Builder<PosCashSession> */
    private function sessions(PosOutlet $outlet): Builder
    {
        return $outlet->sessions()->getQuery()->with(['register:id,code', 'cashier:id,name']);
    }

    /** @return array<string, mixed> */
    private function discrepancy(PosCashSession $session, string $moment, int $difference, string $at): array
    {
        return [
            'session_id' => (string) $session->id,
            'moment' => $moment,
            'register' => ['id' => (string) $session->register_id, 'code' => $session->register?->code],
            'cashier' => ['id' => (string) $session->cashier_id, 'name' => $session->cashier?->name],
            'difference_minor' => $difference,
            'currency' => $session->currency,
            'at' => $at,
        ];
    }
}
