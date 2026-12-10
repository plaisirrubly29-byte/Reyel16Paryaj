<?php

namespace App\Modules\PointOfSale\Http\Resources;

use App\Models\User;
use App\Modules\IdentityAccess\Enums\KycDocumentType;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\PointOfSale\Http\Controllers\PosWithdrawalApprovalController;
use App\Modules\PointOfSale\Models\PosWithdrawalCode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Retrait lu au guichet (V2-H12, spec § 2.5, étape 5) : ce que le caissier compare à la pièce présentée — nom complet,
 * date de naissance, type de pièce validé au KYC — et le montant fixé par la demande. Jamais l'identifiant du joueur,
 * son téléphone, son email, son solde ni le code.
 *
 * @property array{code: PosWithdrawalCode, transaction: PaymentTransaction, customer: User, document_type: KycDocumentType, approval_required: bool} $resource
 */
class PosWithdrawalCodeResource extends JsonResource
{
    public const DOCUMENT_LABELS = [
        'cin' => 'Carte d’identification nationale (CIN)',
        'passport' => 'Passeport',
        'driving_licence' => 'Permis de conduire',
        'nif' => 'Carte NIF',
    ];

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        ['code' => $code, 'transaction' => $transaction, 'customer' => $customer, 'document_type' => $document] = $this->resource;
        $profile = $customer->profile;
        $fullName = $profile !== null && filled($profile->first_name)
            ? trim($profile->first_name.' '.$profile->last_name)
            : (string) $customer->name;

        return [
            'reference' => $transaction->reference,
            'amount_minor' => (int) $transaction->amount_minor,
            'currency' => $transaction->currency,
            'customer' => [
                'full_name' => $fullName,
                'birth_date' => $profile?->birth_date?->format('Y-m-d'),
            ],
            'document' => [
                'type' => $document->value,
                'label' => self::DOCUMENT_LABELS[$document->value] ?? $document->value,
            ],
            'expires_at' => $code->expires_at->toIso8601String(),
            'approval_required' => $this->resource['approval_required'],
            // Dernière demande de validation de l'Admin PDV pour ce code (V2-H12, spec § 2.4), ou null.
            'approval' => isset($this->resource['approval']) ? PosWithdrawalApprovalController::present($this->resource['approval']) : null,
        ];
    }
}
