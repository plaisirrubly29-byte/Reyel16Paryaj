<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Support\PhoneNumber;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Support\PosCustomerToken;
use App\Modules\Wallet\Models\Wallet;
use App\Support\Http\ApiException;

/**
 * Compte d'un client au guichet (V2-H11, spec § 2.4, choix O1 à O4) : recherche par téléphone exact, affichage
 * réduit (prénom, initiale du nom, téléphone masqué), jeton pour le dépôt. Pas de recherche partielle : on ne parcourt
 * pas les comptes. Chaque recherche est tracée (pos.customer_lookup), visible de l'Admin du PDV.
 */
class PosCustomers
{
    public function __construct(
        private readonly PosOperationGate $gate,
        private readonly PosAudit $audit,
    ) {}

    /**
     * @return array{customer: User, token: string}
     *
     * @throws ApiException conditions 1 à 6 du § 5.1 (opération « dépôt ») | customer_not_found | customer_unavailable
     */
    public function lookup(User $cashier, PosRegister $register, string $phone): array
    {
        // Mêmes conditions que le dépôt lui-même, sauf le montant : pas de recherche sans droit de déposer.
        $this->gate->assertCanOperate($cashier, $register, PosOperation::Deposit);

        $normalized = PhoneNumber::normalize($phone);
        $customer = preg_match('/^\d{8}$/', $normalized) === 1 ? User::where('phone', $normalized)->first() : null;
        $outlet = PosOutlet::findOrFail($register->outlet_id);

        $code = match (true) {
            $customer === null => 'customer_not_found',
            ! self::eligible($customer, $outlet->currency) => 'customer_unavailable',
            default => null,
        };

        // Ni l'identifiant ni le téléphone en clair dans l'audit visible du PDV : le téléphone masqué suffit.
        $this->audit->record(AuditAction::PosCustomerLookup, $outlet, $register, actor: $cashier,
            result: $code === null ? 'success' : 'refused',
            metadata: ['phone' => self::maskPhone($normalized), 'code' => $code]);

        return match ($code) {
            'customer_not_found' => throw new ApiException('customer_not_found', __('Aucun compte joueur avec ce numéro.'), 404),
            'customer_unavailable' => throw new ApiException('customer_unavailable', __('Ce compte ne peut pas recevoir de dépôt au guichet. Le client doit se renseigner depuis son compte.'), 422),
            default => ['customer' => $customer, 'token' => PosCustomerToken::issue($customer, $cashier, $register)],
        };
    }

    /**
     * Un joueur (jamais un compte admin ni un compte PDV), actif, au portefeuille non gelé (O4). La raison d'un refus
     * n'est pas donnée au caissier.
     */
    public static function eligible(User $customer, string $currency): bool
    {
        if ($customer->account_type !== AccountType::Player || $customer->status !== AccountStatus::Active || $customer->isAdmin()) {
            return false;
        }

        $wallet = Wallet::where('user_id', $customer->id)->where('currency', $currency)->first();

        return $wallet === null || $wallet->status === Wallet::STATUS_ACTIVE;
    }

    /** Prénom et initiale du nom (« Marie D. »), pour que le client confirme son compte (§ 2.4). */
    public static function displayName(User $customer): string
    {
        $profile = $customer->profile;
        [$first, $last] = $profile !== null && filled($profile->first_name)
            ? [(string) $profile->first_name, (string) $profile->last_name]
            : array_pad(preg_split('/\s+/', trim((string) $customer->name), 2) ?: [], 2, '');

        $initial = mb_substr(trim($last), 0, 1);

        return trim($first.($initial === '' ? '' : ' '.mb_strtoupper($initial).'.'));
    }

    /** « 34•• ••56 » : deux premiers et deux derniers chiffres. */
    public static function maskPhone(?string $phone): string
    {
        $digits = (string) $phone;

        return strlen($digits) < 4 ? '••••' : substr($digits, 0, 2).'•• ••'.substr($digits, -2);
    }
}
