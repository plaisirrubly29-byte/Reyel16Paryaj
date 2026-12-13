<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Http\Requests\PosWithdrawalCodeLookupRequest;
use App\Modules\PointOfSale\Http\Resources\PosWithdrawalCodeResource;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Services\PosAccess;
use App\Modules\PointOfSale\Services\PosWithdrawalApprovals;
use App\Modules\PointOfSale\Services\PosWithdrawalCodes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Retrait en point de vente au guichet (V2-H12, spec § 2.5) : le caissier saisit le code dicté par le client et voit
 * ce qu'il doit vérifier sur la pièce présentée. Le paiement suit (V2-H12, 2e partie b). PDV et caisse viennent de
 * l'adresse.
 */
class PosWithdrawalController extends Controller
{
    public function __construct(
        private readonly PosWithdrawalCodes $codes,
        private readonly PosAccess $access,
        private readonly PosWithdrawalApprovals $approvals,
    ) {}

    /**
     * Levée du blocage de la saisie des codes sur une caisse, par l'Admin de ce PDV seulement (un caissier : 403), avec
     * un code MFA courant et un motif. 409 si la caisse n'est pas bloquée, 403 sur son propre blocage, 429 au-delà de
     * pos.withdrawal_codes.max_unlocks_per_day.
     */
    public function unlock(Request $request, PosOutlet $outlet, PosRegister $register): JsonResponse
    {
        if (! $this->access->isOutletAdmin($request->user(), $outlet)) {
            throw new AuthorizationException;
        }

        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $entry = $this->codes->unlock($request->user(), $register, $data['code'], trim($data['reason']), $request->session());

        return response()->json(['data' => ['register_id' => (string) $register->id, 'unlocked_at' => $entry->created_at->toIso8601String()]]);
    }

    public function lookup(PosWithdrawalCodeLookupRequest $request, PosOutlet $outlet, PosRegister $register): PosWithdrawalCodeResource
    {
        $read = $this->codes->lookup($request->user(), $register, $request->code());
        // État de la validation de l'Admin PDV pour ce code (V2-H12, spec § 2.4) : le caissier le voit à chaque lecture.
        $read['approval'] = $this->approvals->latest($read['code']);

        return new PosWithdrawalCodeResource($read);
    }
}
