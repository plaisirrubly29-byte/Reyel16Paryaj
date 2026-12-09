<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Enums\CashSessionStatus;
use App\Modules\PointOfSale\Http\Resources\PosCashierSessionResource;
use App\Modules\PointOfSale\Http\Resources\PosCashSessionResource;
use App\Modules\PointOfSale\Models\PosCashSession;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Services\PosAccess;
use App\Modules\PointOfSale\Services\PosCash;
use App\Modules\PointOfSale\Services\PosCashSessionService;
use App\Modules\PointOfSale\Support\DayRange;
use App\Support\Http\ApiException;
use App\Support\Http\Pagination;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Sessions de caisse dans l'espace /pos (V2-H09, spec § 8). Le caissier ouvre, consulte et ferme sa session sur une
 * caisse qui lui est attribuée (comptage à l'aveugle, M3). L'Admin du PDV liste les sessions (filtre « écarts »,
 * M4), lit leurs mouvements et force la fermeture d'une session laissée ouverte (M5).
 */
class PosCashSessionController extends Controller
{
    public const MAX_AMOUNT_MINOR = 10_000_000_000;

    public function __construct(
        private readonly PosCashSessionService $sessions,
        private readonly PosCash $cash,
        private readonly PosAccess $access,
    ) {}

    /** Ma session ouverte sur cette caisse, ou null. */
    public function current(Request $request, PosOutlet $outlet, PosRegister $register): JsonResponse
    {
        $session = $this->cash->openSession($register, $request->user());

        return response()->json(['data' => $session === null ? null : (new PosCashierSessionResource($session->load('register:id,code')))->resolve($request)]);
    }

    public function open(Request $request, PosOutlet $outlet, PosRegister $register): JsonResponse
    {
        $data = $request->validate(['opening_float_minor' => ['required', 'integer:strict', 'min:0', 'max:'.self::MAX_AMOUNT_MINOR]]);

        $session = $this->sessions->open($request->user(), $register, (int) $data['opening_float_minor']);

        return (new PosCashierSessionResource($session->load('register:id,code')))->response()->setStatusCode(201);
    }

    public function close(Request $request, PosOutlet $outlet, PosRegister $register): PosCashierSessionResource
    {
        $data = $request->validate(['counted_minor' => ['required', 'integer:strict', 'min:0', 'max:'.self::MAX_AMOUNT_MINOR]]);
        $session = $this->cash->openSession($register, $request->user())
            ?? throw new ApiException('session_required', __('Aucune session ouverte sur cette caisse.'), 409);

        return new PosCashierSessionResource($this->sessions->close($request->user(), $session, (int) $data['counted_minor'])->load('register:id,code'));
    }

    public function index(Request $request, PosOutlet $outlet): AnonymousResourceCollection
    {
        $this->authorizeAdmin($request, $outlet);

        return PosCashSessionResource::collection(self::filtered($request, $outlet->sessions()->getQuery()));
    }

    public function show(Request $request, PosOutlet $outlet, PosCashSession $session): PosCashSessionResource
    {
        $this->authorizeAdmin($request, $outlet);

        return new PosCashSessionResource($session->load(['register:id,code', 'cashier:id,name', 'closer:id,name', 'movements']));
    }

    public function forceClose(Request $request, PosOutlet $outlet, PosCashSession $session): PosCashSessionResource
    {
        $this->authorizeAdmin($request, $outlet);
        $data = self::validateForceClose($request);

        $session = $this->sessions->forceClose($request->user(), $session, (int) $data['counted_minor'], $data['reason']);

        return new PosCashSessionResource($session->load(['register:id,code', 'cashier:id,name', 'closer:id,name']));
    }

    /**
     * Filtres communs à l'Admin PDV et au Super Admin : caisse, caissier, statut, alerte, période d'ouverture.
     *
     * @param  Builder<PosCashSession>  $query
     * @param  array<string, mixed>  $extraRules  règles de filtres en plus (Super Admin : outlet_id)
     * @return LengthAwarePaginator<int, PosCashSession>
     */
    public static function filtered(Request $request, Builder $query, array $extraRules = []): LengthAwarePaginator
    {
        $filters = $request->validate($extraRules + [
            'register_id' => ['nullable', 'integer'],
            'cashier_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::enum(CashSessionStatus::class)],
            'alert' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        return $query
            ->when($filters['outlet_id'] ?? null, fn ($q, $v) => $q->where('outlet_id', $v))
            ->when($filters['register_id'] ?? null, fn ($q, $v) => $q->where('register_id', $v))
            ->when($filters['cashier_id'] ?? null, fn ($q, $v) => $q->where('cashier_id', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($request->boolean('alert'), fn ($q) => $q->where(fn ($w) => $w->where('opening_alert', true)->orWhere('close_alert', true)))
            ->tap(fn ($q) => DayRange::apply($q, 'opened_at', $filters['from'] ?? null, $filters['to'] ?? null)) // jour de fin inclus
            ->with(['register:id,code', 'cashier:id,name', 'closer:id,name'])
            ->orderByDesc('id')
            ->paginate(Pagination::perPage($request))
            ->withQueryString();
    }

    /** @return array{counted_minor: int, reason: string} */
    public static function validateForceClose(Request $request): array
    {
        return $request->validate([
            'counted_minor' => ['required', 'integer:strict', 'min:0', 'max:'.self::MAX_AMOUNT_MINOR],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
    }

    /** @throws AuthorizationException compte qui n'est pas l'Admin de ce PDV (un caissier) */
    private function authorizeAdmin(Request $request, PosOutlet $outlet): void
    {
        if (! $this->access->isOutletAdmin($request->user(), $outlet)) {
            throw new AuthorizationException;
        }
    }
}
