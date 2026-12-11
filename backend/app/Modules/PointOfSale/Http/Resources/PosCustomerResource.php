<?php

namespace App\Modules\PointOfSale\Http\Resources;

use App\Models\User;
use App\Modules\PointOfSale\Services\PosCustomers;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Compte d'un client vu au guichet (V2-H11, choix O2) : prénom et initiale du nom, téléphone masqué, jeton pour le
 * dépôt. Jamais l'identifiant, l'email, le solde ni le statut du compte.
 *
 * @mixin User
 */
class PosCustomerResource extends JsonResource
{
    public function __construct(User $customer, private readonly string $token)
    {
        parent::__construct($customer);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'display_name' => PosCustomers::displayName($this->resource),
            'phone_masked' => PosCustomers::maskPhone($this->phone),
            'customer_token' => $this->token,
            'expires_in_minutes' => (int) config('pos.customer_token_minutes'),
        ];
    }
}
