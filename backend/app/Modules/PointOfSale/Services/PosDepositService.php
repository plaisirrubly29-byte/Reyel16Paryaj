<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Compliance\Exceptions\ResponsibleGamingException;
use App\Modules\Compliance\Services\ResponsibleGamingService;
use App\Modules\IdentityAccess\Services\KycService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\PointOfSale\Enums\CashMovementType;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Models\PosCounterOperation;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Support\PosCustomerToken;
use App\Modules\Wallet\Models\LedgerEntry;
use App\Modules\Wallet\Services\LedgerService;
use App\Support\Http\ApiException;
use App\Support\Money;

/**
 * Dépôt en espèces au guichet sur le compte d'un joueur (V2-H11, spec § 2.1, § 2.2 et § 2.4, choix O3 à O7).
 *
 * Par PosOperationGate (sept conditions, idempotence, refus tracés), puis dans la même transaction :
 *  - compte du client relu sous verrou (joueur actif, portefeuille non gelé) ;
 *  - mêmes contrôles que le dépôt en ligne (O5) : seuil d'identité vérifiée (kyc_required) et limites de dépôt du
 *    joueur (deposit_limit_exceeded), en comptant ses dépôts en ligne en attente ; contrôle AML par le ledger ;
 *  - espèces + dans la caisse, écriture « dépôt » au ledger (aucun nouveau type, A3), même référence d'opération.
 * Verrous : PDV, caisse, session (le point de passage), puis joueur et portefeuille, comme le dépôt en ligne.
 */
class PosDepositService
{
    public function __construct(
        private readonly PosOperationGate $gate,
        private readonly PosCash $cash,
        private readonly LedgerService $ledger,
        private readonly KycService $kyc,
        private readonly ResponsibleGamingService $responsibleGaming,
        private readonly PaymentService $payments,
    ) {}

    /**
     * @throws ApiException customer_token_invalid | customer_token_expired | customer_unavailable | kyc_required
     *                      | deposit_limit_exceeded | conditions du § 5.1 | idempotency_key_reused
     */
    public function deposit(User $cashier, PosRegister $register, string $customerToken, int $amountMinor, string $currency): PosCounterOperation
    {
        try {
            $token = PosCustomerToken::read($customerToken, $cashier, $register);
        } catch (ApiException $invalid) {
            // Jeton falsifié, d'un autre caissier ou d'une autre caisse : refusé avant la porte, mais tracé comme ses refus.
            $this->gate->traceRefusal($cashier, $register, PosOperation::Deposit, $amountMinor, $invalid->errorCode);

            throw $invalid;
        }
        $customer = null;

        try {
            // Clé d'idempotence = numéro unique de la recherche (jeton) : une recherche, au plus un dépôt. La clé de l'en-tête
            // reste exigée et contrôlée par le middleware « idempotent » (rejeu exact de la requête HTTP).
            return $this->gate->run($cashier, $register, PosOperation::Deposit, $amountMinor, $currency, $token->nonce,
                ['customer' => $token->customerId],
                function (PosOperationContext $context) use ($token, &$customer) {
                    if ($token->expired()) {
                        throw new ApiException('customer_token_expired', __('Recherchez à nouveau le compte du client.'), 422);
                    }

                    // Verrou sur le joueur, comme le dépôt en ligne : ses dépôts simultanés passent un par un.
                    $customer = User::whereKey($token->customerId)->lockForUpdate()->first();
                    if ($customer === null || ! PosCustomers::eligible($customer, $context->currency)) {
                        throw new ApiException('customer_unavailable', __('Ce compte ne peut pas recevoir de dépôt au guichet. Le client doit se renseigner depuis son compte.'), 422);
                    }

                    $pending = $this->payments->pendingDepositsMinor($customer);
                    $this->kyc->assertCanDeposit($customer, $context->amountMinor + $pending);
                    $this->responsibleGaming->assertCanDeposit($customer, $context->amountMinor, $pending);

                    $this->cash->record($context->session, CashMovementType::Deposit, $context->amountMinor, $context->actor, $context->reference);
                    $entry = $this->ledger->counterDeposit($this->ledger->walletFor($customer, $context->currency),
                        Money::ofMinor($context->amountMinor, $context->currency), self::ledgerReference($context->reference),
                        $context->reference, $context->outlet->name, $context->actor);

                    return ['customer_id' => $customer->id, 'ledger_entry_id' => $entry->id];
                });
        } catch (ResponsibleGamingException $refusal) {
            // Refus journalisé hors de la transaction annulée, comme le dépôt en ligne ; auteur : le caissier.
            if ($customer !== null) {
                $this->responsibleGaming->recordDepositRefusal($customer, $refusal, $amountMinor, $cashier);
            }

            throw $refusal;
        }
    }

    /** Écriture du ledger d'un dépôt au guichet (aussi pour un rejeu). */
    public function ledgerEntry(PosCounterOperation $operation): LedgerEntry
    {
        return LedgerEntry::where('reference', self::ledgerReference($operation->reference))->with('wallet.user.profile')->firstOrFail();
    }

    public static function ledgerReference(string $operationReference): string
    {
        return "pos:{$operationReference}:deposit";
    }
}
