<?php

namespace App\Modules\PointOfSale\Support;

use App\Models\User;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Support\Http\ApiException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Jeton remis par la recherche du compte d'un client au guichet (V2-H11, choix O3). Le dépôt n'accepte que ce jeton,
 * jamais un identifiant de compte : l'argent va au compte affiché au caissier et confirmé par le client (§ 2.4,
 * § 14.2). Chiffré et signé avec la clé de l'application, lié au caissier et à la caisse, valable quelques minutes.
 *
 * Numéro unique (n) : une recherche = au plus un dépôt (revue de sécurité du 05/12). Le dépôt s'en sert comme clé
 * d'idempotence : même si l'écran change de clé après une erreur réseau, un second envoi avec le même jeton est
 * reconnu comme la même opération (même reçu) ou refusé (autre montant), jamais crédité deux fois.
 */
final class PosCustomerToken
{
    private function __construct(
        public readonly int $customerId,
        public readonly int $expiresAt,
        public readonly string $nonce,
    ) {}

    public static function issue(User $customer, User $cashier, PosRegister $register): string
    {
        return Crypt::encryptString(json_encode([
            'c' => $customer->id,
            'u' => $cashier->id,
            'r' => $register->id,
            'e' => now()->addMinutes((int) config('pos.customer_token_minutes'))->getTimestamp(),
            'n' => (string) Str::uuid(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Lit le jeton sans vérifier sa date : un rejeu de la même opération (même clé d'idempotence) doit rester possible
     * après l'expiration. La date est vérifiée par l'opération elle-même (expired()).
     *
     * @throws ApiException customer_token_invalid
     */
    public static function read(string $token, User $cashier, PosRegister $register): self
    {
        try {
            $claims = json_decode(Crypt::decryptString($token), true, 4, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            $claims = null;
        }

        if (! is_array($claims) || ! is_int($claims['c'] ?? null) || ! is_int($claims['e'] ?? null)
            || ! is_string($claims['n'] ?? null) || ! Str::isUuid($claims['n'])
            || ($claims['u'] ?? null) !== $cashier->id || ($claims['r'] ?? null) !== $register->id) {
            throw new ApiException('customer_token_invalid', __('Recherchez à nouveau le compte du client.'), 422);
        }

        return new self($claims['c'], $claims['e'], $claims['n']);
    }

    public function expired(): bool
    {
        return now()->getTimestamp() > $this->expiresAt;
    }
}
