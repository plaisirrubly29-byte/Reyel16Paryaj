<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\PointOfSale\Http\Resources\PosAuditEntryResource;
use App\Modules\PointOfSale\Models\PosAuditEntry;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Services\PosAccess;
use App\Modules\PointOfSale\Services\PosAudit;
use App\Modules\PointOfSale\Support\DayRange;
use App\Support\Http\Pagination;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Audit Log d'un PDV, lu par son Admin (V2-H04, spec § 10.3) : lecture seule, ce PDV seulement, sans les événements
 * réservés au Super Admin. Filtres : période, caissier, caisse, type d'opération, référence. La consultation est
 * elle-même journalisée, comme audit.viewed. Permission dédiée (V2-H06, choix K5) : être l'Admin de ce PDV ; les droits
 * de l'Admin PDV sont fixes en v1.
 */
class PosAuditLogController extends Controller
{
    public function index(Request $request, PosOutlet $outlet, PosAccess $access, PosAudit $audit): AnonymousResourceCollection
    {
        if (! $access->isOutletAdmin($request->user(), $outlet)) {
            throw new AuthorizationException;
        }

        $filters = $request->validate([
            'action' => ['nullable', 'string', 'max:100'],
            'actor_id' => ['nullable', 'integer'],
            'register_id' => ['nullable', 'integer'],
            'reference' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $entries = PosAuditEntry::query()
            ->where('outlet_id', $outlet->id)
            ->where('visible_to_outlet_admin', true)
            ->when($filters['action'] ?? null, fn ($q, $v) => $q->where('action', $v))
            ->when($filters['actor_id'] ?? null, fn ($q, $v) => $q->where('actor_id', $v))
            ->when($filters['register_id'] ?? null, fn ($q, $v) => $q->where('register_id', $v))
            ->when($filters['reference'] ?? null, fn ($q, $v) => $q->where('reference', mb_strtoupper(trim($v)))) // comme les opérations (H20)
            ->tap(fn ($q) => DayRange::apply($q, 'created_at', $filters['from'] ?? null, $filters['to'] ?? null)) // jour de fin inclus
            ->with(['auditLog', 'actor:id,name', 'register:id,code'])
            ->orderByDesc('id')
            ->paginate(Pagination::perPage($request))
            ->withQueryString();

        $audit->record(AuditAction::PosAuditViewed, $outlet, metadata: ['filters' => $filters, 'page' => $entries->currentPage()], visibleToOutletAdmin: false);

        return PosAuditEntryResource::collection($entries);
    }
}
