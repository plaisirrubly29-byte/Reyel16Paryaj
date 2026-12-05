<?php

namespace App\Modules\PointOfSale\Http\Requests;

/**
 * Dépôt au guichet (V2-H11, choix O3 et O7) : le compte du client n'arrive que par le jeton de la recherche, jamais
 * par un identifiant (customer_id et autres champs du compte sont refusés).
 */
class PosDepositRequest extends PosOperationRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return parent::rules() + array_fill_keys(['customer_id', 'player_id', 'wallet_id', 'phone'], ['prohibited']) + [
            'customer_token' => ['required', 'string', 'max:2048'],
        ];
    }

    public function customerToken(): string
    {
        return (string) $this->validated('customer_token');
    }
}
