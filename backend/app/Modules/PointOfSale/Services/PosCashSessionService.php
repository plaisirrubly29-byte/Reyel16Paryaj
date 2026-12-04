<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\PointOfSale\Enums\CashMovementType;
use App\Modules\PointOfSale\Enums\CashSessionStatus;
use App\Modules\PointOfSale\Enums\OutletStatus;
use App\Modules\PointOfSale\Enums\RegisterStatus;
use App\Modules\PointOfSale\Models\PosCashSession;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Support\Http\ApiException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Sessions de caisse (V2-H09, spec § 2.2 et § 8, choix M1 à M6).
 *
 * - Ouverture par le compte attribué à la caisse (caissier, ou Admin PDV attribué par le Super Admin) : PDV actif,
 *   caisse active ; un blocage n'empêche pas d'ouvrir, il est vérifié à chaque opération (M6). Une session ouverte par
 *   caisse et par caissier (M1). Fonds déclaré, comparé au comptage de la fermeture précédente de la caisse (M2).
 * - Fermeture par son caissier, comptage à l'aveugle (M3) ; fermeture forcée par l'Admin PDV ou le Super Admin, avec
 *   motif et montant compté par lui (M5). Toujours possible, même PDV suspendu ou fermé (M6).
 * - Écart au-delà de la tolérance (close_tolerance_minor) : alerte enregistrée, figée, visible de l'Admin PDV et du
 *   Super Admin (M4).
 */
class PosCashSessionService
{
    public function __construct(
        private readonly PosCash $cash,
        private readonly PosAudit $audit,
        private readonly PosSettings $settings,
    ) {}

    /**
     * @throws ApiException outlet_not_active | register_inactive | not_assigned | register_session_open | cashier_session_open
     */
    public function open(User $actor, PosRegister $register, int $openingFloatMinor): PosCashSession
    {
        return DB::transaction(function () use ($actor, $register, $openingFloatMinor) {
            $outlet = PosOutlet::whereKey($register->outlet_id)->lockForUpdate()->firstOrFail();
            $register = PosRegister::whereKey($register->id)->lockForUpdate()->firstOrFail();

            if ($outlet->status !== OutletStatus::Active) {
                throw new ApiException('outlet_not_active', __('Ce point de vente n\'est pas ouvert.'), 409);
            }

            if ($register->status !== RegisterStatus::Active) {
                throw new ApiException('register_inactive', __('Cette caisse est désactivée.'), 409);
            }

            if (! PosRegisterAssignment::where('register_id', $register->id)->where('user_id', $actor->id)->exists()) {
                throw new ApiException('not_assigned', __('Cette caisse ne vous est pas attribuée.'), 403);
            }

            $this->assertNoOpenSession($register, $actor);

            $previous = PosCashSession::where('register_id', $register->id)->where('status', CashSessionStatus::Closed->value)
                ->orderByDesc('closed_at')->orderByDesc('id')->value('counted_minor');
            $difference = $previous === null ? null : $openingFloatMinor - (int) $previous;
            $tolerance = $this->tolerance();

            $session = new PosCashSession([
                'outlet_id' => $outlet->id,
                'register_id' => $register->id,
                'cashier_id' => $actor->id,
                'currency' => $outlet->currency,
                'opening_float_minor' => $openingFloatMinor,
                'previous_counted_minor' => $previous,
                'opening_difference_minor' => $difference,
                'opening_alert' => $difference !== null && abs($difference) > $tolerance,
                'opened_at' => now(),
            ]);

            try {
                $session->forceFill(['status' => CashSessionStatus::Open])->save();
            } catch (QueryException) {
                // Index uniques partiels (M1) : filet derrière le verrou de la caisse, pour le cas d'un caissier qui
                // ouvre sur deux caisses en même temps.
                throw new ApiException('cashier_session_open', __('Vous avez déjà une session de caisse ouverte.'), 409);
            }

            if ($openingFloatMinor > 0) {
                $this->cash->record($session, CashMovementType::OpeningFloat, $openingFloatMinor, $actor);
            }

            $this->audit->record(AuditAction::PosSessionOpened, $outlet, $register, subject: $session, actor: $actor, after: [
                'opening_float_minor' => $openingFloatMinor,
                'previous_counted_minor' => $previous,
                'opening_difference_minor' => $difference,
                'tolerance_minor' => $tolerance,
                'opening_alert' => $session->opening_alert,
            ]);

            return $session;
        });
    }

    /**
     * Fermeture par le caissier de la session, avec son comptage (à l'aveugle, M3).
     *
     * @throws AuthorizationException session d'un autre
     * @throws ApiException session_closed
     */
    public function close(User $actor, PosCashSession $session, int $countedMinor): PosCashSession
    {
        if ((int) $session->cashier_id !== (int) $actor->id) {
            throw new AuthorizationException;
        }

        return $this->finish($actor, $session, $countedMinor, null);
    }

    /**
     * Fermeture forcée d'une session laissée ouverte (M5), par l'Admin du PDV ou le Super Admin, qui compte le
     * tiroir. Le contrôle du rôle est fait par la route ; personne ne force sa propre session.
     *
     * @throws AuthorizationException sa propre session
     * @throws ApiException session_closed
     */
    public function forceClose(User $actor, PosCashSession $session, int $countedMinor, string $reason): PosCashSession
    {
        if ((int) $session->cashier_id === (int) $actor->id) {
            throw new AuthorizationException(__('Fermez votre propre session depuis votre caisse.'));
        }

        return $this->finish($actor, $session, $countedMinor, $reason);
    }

    private function finish(User $actor, PosCashSession $session, int $countedMinor, ?string $reason): PosCashSession
    {
        return DB::transaction(function () use ($actor, $session, $countedMinor, $reason) {
            $outlet = PosOutlet::whereKey($session->outlet_id)->lockForUpdate()->firstOrFail();
            $register = PosRegister::whereKey($session->register_id)->lockForUpdate()->firstOrFail();
            $session = PosCashSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

            if (! $session->isOpen()) {
                throw new ApiException('session_closed', __('Cette session de caisse est déjà fermée.'), 409);
            }

            $expected = $this->cash->balance($session);
            $difference = $countedMinor - $expected;
            $tolerance = $this->tolerance();

            $session->forceFill([
                'status' => CashSessionStatus::Closed,
                'closed_at' => now(),
                'closed_by' => $actor->id,
                'counted_minor' => $countedMinor,
                'expected_minor' => $expected,
                'difference_minor' => $difference,
                'tolerance_minor' => $tolerance,
                'close_alert' => abs($difference) > $tolerance,
                'forced' => $reason !== null,
                'close_reason' => $reason,
            ])->save();

            $this->audit->record($reason === null ? AuditAction::PosSessionClosed : AuditAction::PosSessionForceClosed,
                $outlet, $register, subject: $session, actor: $actor, reason: $reason, after: [
                    'cashier_id' => $session->cashier_id,
                    'counted_minor' => $countedMinor,
                    'expected_minor' => $expected,
                    'difference_minor' => $difference,
                    'tolerance_minor' => $tolerance,
                    'close_alert' => $session->close_alert,
                ]);

            return $session;
        });
    }

    /** @throws ApiException register_session_open | cashier_session_open */
    private function assertNoOpenSession(PosRegister $register, User $actor): void
    {
        $open = PosCashSession::where('status', CashSessionStatus::Open->value)
            ->where(fn ($q) => $q->where('register_id', $register->id)->orWhere('cashier_id', $actor->id))
            ->get(['register_id', 'cashier_id']);

        if ($open->contains(fn ($s) => (int) $s->register_id === (int) $register->id)) {
            throw new ApiException('register_session_open', __('Une session est déjà ouverte sur cette caisse.'), 409);
        }

        if ($open->isNotEmpty()) {
            throw new ApiException('cashier_session_open', __('Vous avez déjà une session de caisse ouverte.'), 409);
        }
    }

    private function tolerance(): int
    {
        return (int) ($this->settings->value('close_tolerance_minor') ?? 0);
    }
}
