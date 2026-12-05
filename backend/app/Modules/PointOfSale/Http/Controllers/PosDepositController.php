<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Http\Requests\PosCustomerLookupRequest;
use App\Modules\PointOfSale\Http\Requests\PosDepositRequest;
use App\Modules\PointOfSale\Http\Resources\PosCustomerResource;
use App\Modules\PointOfSale\Http\Resources\PosDepositReceiptResource;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Services\PosCustomers;
use App\Modules\PointOfSale\Services\PosDepositService;
use Illuminate\Http\JsonResponse;

/**
 * Dépôt au guichet (V2-H11, spec § 2.1 et § 2.4) : le caissier cherche le compte par téléphone, le client confirme le
 * nom affiché, puis le caissier enregistre le dépôt avec le jeton reçu. PDV et caisse viennent de l'adresse.
 */
class PosDepositController extends Controller
{
    public function __construct(
        private readonly PosCustomers $customers,
        private readonly PosDepositService $deposits,
    ) {}

    public function lookup(PosCustomerLookupRequest $request, PosOutlet $outlet, PosRegister $register): PosCustomerResource
    {
        ['customer' => $customer, 'token' => $token] = $this->customers->lookup($request->user(), $register, $request->phone());

        return new PosCustomerResource($customer, $token);
    }

    public function store(PosDepositRequest $request, PosOutlet $outlet, PosRegister $register): JsonResponse
    {
        $operation = $this->deposits->deposit($request->user(), $register, $request->customerToken(), $request->amountMinor(),
            $request->currency(), $request->idempotencyKey());

        $customer = $this->deposits->ledgerEntry($operation)->wallet->user;
        $operation->load(['outlet:id,code,name', 'register:id,code', 'cashier:id,name']);

        return (new PosDepositReceiptResource($operation, $customer))->response()->setStatusCode($operation->replayed ? 200 : 201);
    }
}
