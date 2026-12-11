<?php

namespace App\Modules\PointOfSale\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Code de retrait dicté par le client au guichet (V2-H12, spec § 2.5) : chiffres, espaces et tirets tolérés. */
class PosWithdrawalCodeLookupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Droits : PosOperationGate (conditions du retrait).
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['code' => ['required', 'string', 'max:30']];
    }

    public function code(): string
    {
        return (string) $this->validated('code');
    }
}
