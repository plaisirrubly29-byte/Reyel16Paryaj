<?php

namespace App\Modules\PointOfSale\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Recherche du compte d'un client par son téléphone (V2-H11, choix O1) : numéro exact, jamais une partie. */
class PosCustomerLookupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Droits : PosOperationGate (conditions du dépôt).
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['phone' => ['required', 'string', 'max:30']];
    }

    public function phone(): string
    {
        return (string) $this->validated('phone');
    }
}
