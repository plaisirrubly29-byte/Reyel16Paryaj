<?php

namespace App\Modules\PointOfSale\Http\Requests;

use App\Http\Middleware\RequireIdempotencyKey;
use App\Modules\PointOfSale\Services\PosSettings;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Base des requêtes d'opération au guichet (V2-H10, spec § 14.2) : chaque opération (V2-H11 et suivantes) l'étend
 * avec ses propres champs.
 *
 * - Montant en unité mineure, entier strict : ni texte, ni décimale, ni zéro, ni négatif, ni au-delà du maximum.
 * - Devise HTG seulement (§ 2.3) ; absente = HTG.
 * - Champs que le client ne contrôle pas (PDV, caisse, caissier, session, rôle, statut, référence) : requête refusée.
 *   Le PDV et la caisse viennent de l'adresse, vérifiés par ResolvePosOutlet et scopeBindings ; le reste du serveur.
 */
class PosOperationRequest extends FormRequest
{
    /** Champs interdits dans le corps (§ 14.2), en plus de ceux d'une opération donnée. */
    public const FORBIDDEN = ['outlet_id', 'pdv_id', 'register_id', 'caisse_id', 'cashier_id', 'session_id', 'user_id',
        'role', 'acting_as', 'status', 'statut', 'reference'];

    public function authorize(): bool
    {
        return true; // Périmètre et droits : ResolvePosOutlet puis PosOperationGate.
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return array_fill_keys(self::FORBIDDEN, ['prohibited']) + [
            'amount_minor' => ['required', 'integer:strict', 'min:1', 'max:'.(int) config('pos.operations.max_amount_minor')],
            'currency' => ['sometimes', 'string', 'in:'.PosSettings::CURRENCY],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'currency.in' => __('Seuls les montants en :currency sont acceptés.', ['currency' => PosSettings::CURRENCY]),
            '*.prohibited' => __('Ce champ est fixé par le serveur et ne peut pas être envoyé.'),
        ];
    }

    public function amountMinor(): int
    {
        return (int) $this->validated('amount_minor');
    }

    public function currency(): string
    {
        return (string) ($this->validated('currency') ?? PosSettings::CURRENCY);
    }

    /** Clé d'idempotence (en-tête obligatoire, vérifié par le middleware « idempotent »). */
    public function idempotencyKey(): string
    {
        return strtolower((string) $this->header(RequireIdempotencyKey::HEADER));
    }
}
