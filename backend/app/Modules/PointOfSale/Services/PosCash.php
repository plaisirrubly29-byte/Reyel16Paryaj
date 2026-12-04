<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\PointOfSale\Enums\CashMovementType;
use App\Modules\PointOfSale\Enums\CashSessionStatus;
use App\Modules\PointOfSale\Models\PosCashMovement;
use App\Modules\PointOfSale\Models\PosCashSession;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Support\Http\ApiException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Registre des espèces d'une caisse (V2-H09, spec § 2.2, A3) et session ouverte exigée (§ 5.1, condition 6, G5).
 * Appelé par les opérations (V2-H10 à V2-H18), toujours dans leur transaction. Ordre des verrous du module : PDV,
 * caisse, puis session.
 */
class PosCash
{
    /** Session ouverte de ce compte sur cette caisse, sans verrou (affichage). */
    public function openSession(PosRegister $register, User $user): ?PosCashSession
    {
        return PosCashSession::where('register_id', $register->id)->where('cashier_id', $user->id)
            ->where('status', CashSessionStatus::Open->value)->first();
    }

    /**
     * Session ouverte de ce compte sur cette caisse, verrouillée jusqu'à la fin de l'opération.
     *
     * @throws ApiException session_required
     */
    public function assertSessionOpen(PosRegister $register, User $user): PosCashSession
    {
        $this->assertInTransaction();

        $session = PosCashSession::where('register_id', $register->id)->where('cashier_id', $user->id)
            ->where('status', CashSessionStatus::Open->value)->lockForUpdate()->first();

        if ($session === null) {
            throw new ApiException('session_required', __('Ouvrez une session de caisse avant toute opération.'), 409);
        }

        return $session;
    }

    /** Solde théorique : somme des mouvements de la session. */
    public function balance(PosCashSession $session): int
    {
        return (int) PosCashMovement::where('session_id', $session->id)->sum('amount_minor');
    }

    /**
     * Écrit un mouvement d'espèces. Une sortie est refusée si le tiroir n'a pas assez d'espèces (§ 2.2).
     *
     * @param  int  $amountMinor  montant positif ; le signe vient du type
     *
     * @throws ApiException insufficient_cash | session_closed
     */
    public function record(PosCashSession $session, CashMovementType $type, int $amountMinor, User $actor, ?string $reference = null): PosCashMovement
    {
        $this->assertInTransaction();

        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('Un mouvement d\'espèces a un montant positif ; le signe vient du type.');
        }

        $session = PosCashSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

        if (! $session->isOpen()) {
            throw new ApiException('session_closed', __('Cette session de caisse est fermée.'), 409);
        }

        if ($type->sign() < 0 && $this->balance($session) < $amountMinor) {
            throw new ApiException('insufficient_cash', __('La caisse n\'a pas assez d\'espèces pour cette opération.'), 409);
        }

        return PosCashMovement::create([
            'session_id' => $session->id,
            'register_id' => $session->register_id,
            'type' => $type,
            'amount_minor' => $type->sign() * $amountMinor,
            'currency' => $session->currency,
            'reference' => $reference,
            'created_by' => $actor->id,
        ]);
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Les espèces d\'une caisse se lisent et s\'écrivent dans la transaction de l\'opération.');
        }
    }
}
