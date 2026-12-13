<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Http\Requests\PosWithdrawalCodeLookupRequest;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosWithdrawalApproval;
use App\Modules\PointOfSale\Services\PosAccess;
use App\Modules\PointOfSale\Services\PosOperationGate;
use App\Modules\PointOfSale\Services\PosWithdrawalApprovals;
use App\Modules\PointOfSale\Services\PosWithdrawalCodes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Validation d'un retrait au guichet (V2-H12, spec § 2.4, décidé le 10/12) : le caissier demande depuis sa caisse ;
 * l'Admin de ce PDV valide (code MFA + motif) ou refuse (motif). Une demande d'un autre PDV : 404, comme une demande
 * inexistante. PDV et caisse viennent de l'adresse.
 */
class PosWithdrawalApprovalController extends Controller
{
    public function __construct(
        private readonly PosWithdrawalApprovals $approvals,
        private readonly PosAccess $access,
        private readonly PosOperationGate $gate,
    ) {}

    public function store(PosWithdrawalCodeLookupRequest $request, PosOutlet $outlet, PosRegister $register): JsonResponse
    {
        $approval = $this->approvals->request($request->user(), $register, $request->code());

        return response()->json(['data' => self::present($approval->load('decider:id,name'))], $approval->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * État d'une demande, pour l'écran du caissier qui attend la décision (rafraîchi toutes les 15 s, ?poll=1) : lecture
     * seule, rien n'est écrit sauf un refus. Permission « Retrait » sur cette caisse ; une demande d'une autre caisse
     * dont ce caissier n'a pas lu le code, ou d'un autre PDV : 404, comme une demande inexistante. Seulement l'état : ni le client, ni le code.
     */
    public function show(Request $request, PosOutlet $outlet, PosRegister $register, PosWithdrawalApproval $approval): JsonResponse
    {
        // Route sans liaison automatique : la caisse et la demande doivent appartenir au PDV de l'adresse.
        abort_unless((int) $register->outlet_id === (int) $outlet->id && (int) $approval->outlet_id === (int) $outlet->id, 404);
        // Le client a pu passer à une autre caisse du PDV : la demande d'origine y est renvoyée, à suivre par qui a lu le code.
        abort_unless((int) $approval->register_id === (int) $register->id || $this->approvals->readBy($request->user(), $approval), 404);
        $this->gate->authorizeConsultation($request->user(), $register, PosOperation::Withdrawal);

        return response()->json(['data' => self::present($approval->load('decider:id,name'))]);
    }

    public function approve(Request $request, PosOutlet $outlet, PosWithdrawalApproval $approval): JsonResponse
    {
        $this->authorizeAdmin($request, $outlet, $approval);
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $approval = $this->approvals->approve($request->user(), $approval, $data['code'], trim($data['reason']), $request->session());

        return response()->json(['data' => self::present($approval)]);
    }

    public function refuse(Request $request, PosOutlet $outlet, PosWithdrawalApproval $approval): JsonResponse
    {
        $this->authorizeAdmin($request, $outlet, $approval);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        $approval = $this->approvals->refuse($request->user(), $approval, trim($data['reason']));

        return response()->json(['data' => self::present($approval)]);
    }

    /** @return array<string, mixed> état d'une demande, tel que le caissier et l'Admin le voient */
    public static function present(PosWithdrawalApproval $approval): array
    {
        return [
            'id' => (string) $approval->id,
            'status' => $approval->status,
            'amount_minor' => $approval->amount_minor,
            'currency' => $approval->currency,
            'requested_at' => $approval->created_at->toIso8601String(),
            'decided_by' => $approval->decided_by === null ? null : $approval->decider?->name,
            'decided_at' => $approval->decided_at?->toIso8601String(),
            'reason' => $approval->decision_reason,
            // Le retrait est-il encore payable (ni payé, ni expiré, ni annulé) ? Une demande en attente ou validée dont
            // le code ne l'est plus ne doit pas laisser le caissier attendre ni croire qu'il peut payer.
            'still_valid' => self::stillValid($approval),
        ];
    }

    private static function stillValid(PosWithdrawalApproval $approval): bool
    {
        $outlet = PosOutlet::find($approval->outlet_id);

        return $approval->code !== null && $outlet !== null && PosWithdrawalCodes::usable($approval->code, $outlet);
    }

    private function authorizeAdmin(Request $request, PosOutlet $outlet, PosWithdrawalApproval $approval): void
    {
        abort_unless((int) $approval->outlet_id === (int) $outlet->id, 404);
        if (! $this->access->isOutletAdmin($request->user(), $outlet)) {
            throw new AuthorizationException;
        }
    }
}
