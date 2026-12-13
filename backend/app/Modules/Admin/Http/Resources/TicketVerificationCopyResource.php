<?php

namespace App\Modules\Admin\Http\Resources;

use App\Modules\Admin\Models\TicketVerificationCopy;
use App\Modules\Betting\Models\BetSelection;
use App\Modules\Catalogue\Http\Resources\MarketResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Contenu d'une copie de vérification, non encaissable. LISTE FERMÉE de champs, écrite à la main : jamais le ticket
 * entier, pour qu'un futur code de vérification, QR code ou secret de paiement (V2-H15) ne puisse pas y apparaître.
 * Joueur : nom et numéro de compte masqué. Charger ticket.user, ticket.selections.event.competition.sport et printer.
 *
 * @mixin TicketVerificationCopy
 */
class TicketVerificationCopyResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $ticket = $this->ticket;
        $money = fn (?int $minor) => $minor === null ? null : ['minor' => $minor, 'currency' => $ticket->currency];

        return [
            'copy' => [
                'id' => (string) $this->id,
                'number' => $this->copy_number,
                'format' => $this->format->value,
                'reason' => $this->reason,
                'printed_by' => ['id' => (string) $this->printed_by, 'name' => $this->printer?->name],
                'printed_at' => $this->created_at->toIso8601String(),
            ],
            'ticket' => [
                'reference' => $ticket->reference,
                'type' => $ticket->type->value,
                'status' => $ticket->status->value,
                'live' => (bool) $ticket->live,
                'placed_at' => $ticket->placed_at->toIso8601String(),
                'settled_at' => $ticket->settled_at?->toIso8601String(),
                'stake' => $money($ticket->stake_minor),
                'total_odds' => MarketResource::odds($ticket->total_odds),
                'potential_payout' => $money($ticket->potential_payout_minor),
                'payout' => $money($ticket->payout_minor),
                'rules_version' => $ticket->rules_version,
                'player' => [
                    'name' => $ticket->user?->name,
                    'account' => self::maskedAccount($ticket->user_id),
                ],
                'selections' => $ticket->selections->map(fn (BetSelection $s) => [
                    'event' => ['name' => $s->event_name, 'starts_at' => $s->event_starts_at->toIso8601String()],
                    'market' => [
                        'name' => MarketResource::marketName($s->market_key, $s->event?->competition?->sport?->slug),
                        'line' => $s->market_line,
                    ],
                    'selection' => ['label' => MarketResource::selectionLabel($s->selection_key, $s->market_line), 'name' => $s->selection_name],
                    'odds' => MarketResource::odds($s->odds),
                    'status' => $s->status->value,
                ])->values()->all(),
                // Paiement au comptoir (date, caisse, caissier) : rempli par le module Points de vente (V2-H17).
                // Aujourd'hui, un gain est crédité sur le portefeuille au règlement (settled_at).
                'counter_payment' => null,
            ],
        ];
    }

    /** Numéro de compte masqué, comme sur un ticket imprimé : « ••••0042 ». */
    public static function maskedAccount(int $userId): string
    {
        return '••••'.substr(str_pad((string) $userId, 4, '0', STR_PAD_LEFT), -4);
    }
}
