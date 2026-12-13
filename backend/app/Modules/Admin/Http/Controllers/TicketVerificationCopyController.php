<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Enums\VerificationCopyFormat;
use App\Modules\Admin\Http\Resources\TicketVerificationCopyResource;
use App\Modules\Admin\Services\TicketVerificationCopyService;
use App\Modules\Betting\Models\BetTicket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Copie de vérification d'un ticket, non encaissable (tickets.print_copy, Super Admin) : format et motif obligatoires,
 * enregistrée et auditée, puis renvoyée au navigateur qui l'imprime.
 */
class TicketVerificationCopyController extends Controller
{
    public function store(Request $request, BetTicket $ticket, TicketVerificationCopyService $copies): JsonResponse
    {
        $data = $request->validate([
            'format' => ['required', 'string', Rule::enum(VerificationCopyFormat::class)],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $copy = $copies->print($request->user(), $ticket, VerificationCopyFormat::from($data['format']), $data['reason']);
        $copy->load(['printer:id,name', 'ticket.user:id,name', 'ticket.selections.event.competition.sport']);

        return (new TicketVerificationCopyResource($copy))->response()->setStatusCode(201);
    }
}
