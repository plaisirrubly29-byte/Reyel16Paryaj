<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Http\Resources\AdminPosRegisterBlockResource;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterBlock;
use App\Modules\PointOfSale\Services\PosBlockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Blocages d'une caisse, côté Super Admin (V2-H07, spec § 6) : historique complet (pos.view), blocage de la caisse
 * entière ou d'une opération financière, et levée (pos.manage, motif obligatoire).
 */
class AdminPosRegisterBlockController extends Controller
{
    public function __construct(private readonly PosBlockService $blocks) {}

    public function index(PosOutlet $outlet, PosRegister $register): AnonymousResourceCollection
    {
        return AdminPosRegisterBlockResource::collection($register->blocks()->with(['blocker:id,name', 'lifter:id,name'])->orderByDesc('id')->get());
    }

    /** operation absente ou null : caisse entière (opérations financières seulement). */
    public function store(Request $request, PosOutlet $outlet, PosRegister $register): JsonResponse
    {
        $data = $request->validate([
            'operation' => ['nullable', Rule::enum(PosOperation::class)->only(PosOperation::financial())],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $operation = isset($data['operation']) ? PosOperation::from($data['operation']) : null;
        $block = $this->blocks->block($request->user(), $register, $operation, $data['reason']);

        return (new AdminPosRegisterBlockResource($block->load('blocker:id,name')))->response()->setStatusCode(201);
    }

    public function lift(Request $request, PosOutlet $outlet, PosRegister $register, PosRegisterBlock $block): AdminPosRegisterBlockResource
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        return new AdminPosRegisterBlockResource($this->blocks->lift($request->user(), $block, $data['reason'])->load(['blocker:id,name', 'lifter:id,name']));
    }
}
