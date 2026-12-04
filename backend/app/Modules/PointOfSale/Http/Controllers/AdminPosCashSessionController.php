<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Http\Resources\PosCashSessionResource;
use App\Modules\PointOfSale\Models\PosCashSession;
use App\Modules\PointOfSale\Services\PosCashSessionService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Sessions de caisse de tous les PDV, côté Super Admin (V2-H09) : consultation et filtre « écarts » (pos.view, M4) ;
 * fermeture forcée d'une session laissée ouverte, avec motif et montant compté (pos.manage, M5).
 */
class AdminPosCashSessionController extends Controller
{
    public function __construct(private readonly PosCashSessionService $sessions) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return PosCashSessionResource::collection(PosCashSessionController::filtered($request, PosCashSession::query(), [
            'outlet_id' => ['nullable', 'integer'],
        ]));
    }

    public function show(PosCashSession $session): PosCashSessionResource
    {
        return new PosCashSessionResource($session->load(['register:id,code', 'cashier:id,name', 'closer:id,name', 'movements']));
    }

    public function forceClose(Request $request, PosCashSession $session): PosCashSessionResource
    {
        $data = PosCashSessionController::validateForceClose($request);

        $session = $this->sessions->forceClose($request->user(), $session, (int) $data['counted_minor'], $data['reason']);

        return new PosCashSessionResource($session->load(['register:id,code', 'cashier:id,name', 'closer:id,name']));
    }
}
