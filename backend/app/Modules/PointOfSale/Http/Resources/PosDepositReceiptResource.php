<?php

namespace App\Modules\PointOfSale\Http\Resources;

use App\Models\User;
use App\Modules\PointOfSale\Models\PosCounterOperation;
use App\Modules\PointOfSale\Services\PosCustomers;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Reçu d'un dépôt au guichet (V2-H11, choix O7 ; impression en V2-H15/H16) : référence, date, PDV, caisse, caissier,
 * client masqué et montant. Jamais le solde du client.
 *
 * @mixin PosCounterOperation
 */
class PosDepositReceiptResource extends JsonResource
{
    public function __construct(PosCounterOperation $operation, private readonly User $customer)
    {
        parent::__construct($operation);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'reference' => $this->reference,
            'type' => $this->type->value,
            'created_at' => $this->created_at->toIso8601String(),
            'outlet' => ['code' => $this->outlet->code, 'name' => $this->outlet->name],
            'register' => ['code' => $this->register->code],
            'cashier' => ['name' => $this->cashier->name],
            'customer' => [
                'display_name' => PosCustomers::displayName($this->customer),
                'phone_masked' => PosCustomers::maskPhone($this->customer->phone),
            ],
            'amount_minor' => $this->amount_minor,
            'currency' => $this->currency,
            'replayed' => $this->replayed,
        ];
    }
}
