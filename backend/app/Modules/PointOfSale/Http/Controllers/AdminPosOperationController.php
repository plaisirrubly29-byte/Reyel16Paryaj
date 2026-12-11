<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Http\Resources\AdminPosOperationResource;
use App\Modules\PointOfSale\Models\PosCounterOperation;
use App\Modules\PointOfSale\Support\DayRange;
use App\Support\Http\Pagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

/**
 * Journal des opérations au guichet de tous les PDV, côté Super Admin (V2-H20) : lecture seule (pos.view). Seules les
 * opérations réussies y figurent : un refus est annulé puis tracé dans l'Audit Log (pos.operation_refused, V2-H10).
 * Le client n'apparaît pas : la ligne du ledger (related_type pos_operation) le relie au joueur pour qui a ledger.view.
 */
class AdminPosOperationController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return AdminPosOperationResource::collection(self::filtered($request, PosCounterOperation::query(), [
            'outlet_id' => ['nullable', 'integer'],
        ]));
    }

    /**
     * Filtres communs au journal du Super Admin et à celui de l'Admin PDV (V2-H21, déjà limité à son PDV) : caisse,
     * caissier, type financier, référence du reçu (casse et espaces ignorés), dates (jour de fin inclus).
     *
     * @param  Builder<PosCounterOperation>  $query
     * @param  array<string, list<mixed>>  $extraRules
     * @return LengthAwarePaginator<int, PosCounterOperation>
     */
    public static function filtered(Request $request, Builder $query, array $extraRules = []): LengthAwarePaginator
    {
        $filters = $request->validate($extraRules + [
            'register_id' => ['nullable', 'integer'],
            'cashier_id' => ['nullable', 'integer'],
            'type' => ['nullable', Rule::enum(PosOperation::class)->only(PosOperation::financial())],
            'reference' => ['nullable', 'string', 'max:24'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        return $query
            ->tap(fn ($q) => DayRange::apply($q, 'created_at', $filters['from'] ?? null, $filters['to'] ?? null))
            ->when($filters['outlet_id'] ?? null, fn ($q, $v) => $q->where('outlet_id', $v))
            ->when($filters['register_id'] ?? null, fn ($q, $v) => $q->where('register_id', $v))
            ->when($filters['cashier_id'] ?? null, fn ($q, $v) => $q->where('cashier_id', $v))
            ->when($filters['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->when($filters['reference'] ?? null, fn ($q, $v) => $q->where('reference', mb_strtoupper(trim($v))))
            ->with(['outlet:id,code,name', 'register:id,code', 'cashier:id,name'])
            ->orderByDesc('id')
            ->paginate(Pagination::perPage($request))
            ->withQueryString();
    }
}
