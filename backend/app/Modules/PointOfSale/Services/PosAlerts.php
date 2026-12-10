<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\PointOfSale\Enums\CashSessionStatus;
use App\Modules\PointOfSale\Http\Resources\PosWithdrawalCodeResource;
use App\Modules\PointOfSale\Models\PosAuditEntry;
use App\Modules\PointOfSale\Models\PosCashSession;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosWithdrawalApproval;
use Illuminate\Database\Eloquent\Builder;

/**
 * Alertes d'un PDV (spec § 2.4, § 2.5 et § 8), calculées à partir des données existantes, en lecture seule. Une seule
 * règle pour l'Admin du PDV (ses alertes) et le Super Admin (tous les PDV) :
 * - saisie des codes de retrait bloquée sur une caisse (journal du PDV), en cours ou récente, et sa levée par l'Admin ;
 * - écarts de caisse à l'ouverture ou à la fermeture des pos.alerts.days derniers jours ;
 * - sessions laissées ouvertes depuis plus de pos.alerts.stale_session_hours heures ;
 * - retraits en attente de validation.
 *
 * $viewer : l'Admin du PDV qui agit depuis ses alertes (indications can_unlock et can_decide) ; null pour une vue en
 * lecture seule (Super Admin : aucune action proposée). $withCustomer : la fiche du client (nom, date de naissance,
 * pièce) seulement pour l'Admin du PDV, qui la compare à la pièce présentée ; jamais dans la vue de tous les PDV.
 */
class PosAlerts
{
    private const LIMIT = 50;

    public function __construct(
        private readonly PosWithdrawalCodes $codes,
        private readonly PosWithdrawalApprovals $approvals,
    ) {}

    /**
     * @return array{data: array<string, mixed>, count: int}
     */
    public function forOutlet(PosOutlet $outlet, ?User $viewer = null, bool $withCustomer = false): array
    {
        $since = now()->subDays((int) config('pos.alerts.days'));

        $locks = $this->locks($outlet, $since, $viewer);
        $discrepancies = $this->discrepancies($outlet, $since);
        $stale = $this->staleSessions($outlet);
        $approvals = $this->pendingApprovals($outlet, $viewer, $withCustomer);

        return [
            'data' => [
                'code_locks' => $locks,
                'discrepancies' => $discrepancies,
                'stale_sessions' => $stale,
                'withdrawal_approvals' => $approvals,
            ],
            // Le compteur : blocages en cours, écarts de la période, sessions oubliées, retraits à valider.
            'count' => collect($locks)->where('active', true)->count() + count($discrepancies) + count($stale) + count($approvals),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function locks(PosOutlet $outlet, \DateTimeInterface $since, ?User $viewer): array
    {
        $lockMinutes = (int) config('pos.withdrawal_codes.lock_minutes');
        $lockEntries = PosAuditEntry::query()
            ->where('outlet_id', $outlet->id)
            ->where('action', AuditAction::PosWithdrawalCodesLocked->value)
            ->where('created_at', '>=', $since)
            ->with(['register:id,code', 'actor:id,name'])
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get();

        // Levées par l'Admin PDV : chacune appartient au dernier blocage de sa caisse avant elle (ordre du journal).
        $unlocks = PosAuditEntry::query()
            ->where('outlet_id', $outlet->id)
            ->where('action', AuditAction::PosWithdrawalCodesUnlocked->value)
            ->where('created_at', '>=', $since)
            ->with('actor:id,name')
            ->orderBy('id')
            ->get();
        $unlockOf = [];
        foreach ($unlocks as $unlock) {
            $lock = $lockEntries->where('register_id', $unlock->register_id)->where('id', '<', $unlock->id)->sortByDesc('id')->first();
            if ($lock !== null && ! isset($unlockOf[$lock->id])) {
                $unlockOf[$lock->id] = $unlock;
            }
        }

        $maxUnlocks = (int) config('pos.withdrawal_codes.max_unlocks_per_day');

        return $lockEntries->map(function (PosAuditEntry $entry) use ($lockMinutes, $unlockOf, $viewer, $maxUnlocks) {
            $until = $entry->created_at->copy()->addMinutes($lockMinutes);
            $unlock = $unlockOf[$entry->id] ?? null;
            $active = $unlock === null && $until->isFuture();

            return [
                'id' => (string) $entry->id,
                'register' => ['id' => (string) $entry->register_id, 'code' => $entry->register?->code],
                'locked_by' => ['id' => (string) $entry->actor_id, 'name' => $entry->actor?->name],
                'locked_at' => $entry->created_at->toIso8601String(),
                'until' => $until->toIso8601String(),
                'active' => $active,
                'unlocked' => $unlock === null ? null : ['at' => $unlock->created_at->toIso8601String(), 'by' => $unlock->actor?->name],
                // Indication pour l'écran ; le serveur refait tous ces contrôles au déblocage.
                'can_unlock' => $viewer !== null && $active && (int) $entry->actor_id !== (int) $viewer->id
                    && $this->codes->unlocksToday($entry->register) < $maxUnlocks,
            ];
        })->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function discrepancies(PosOutlet $outlet, \DateTimeInterface $since): array
    {
        return $this->sessions($outlet)
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $w) => $w->where('opening_alert', true)->where('opened_at', '>=', $since))
                ->orWhere(fn (Builder $w) => $w->where('close_alert', true)->where('closed_at', '>=', $since)))
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get()
            ->flatMap(function (PosCashSession $session) use ($since) {
                $items = [];
                if ($session->close_alert && $session->closed_at?->gte($since)) {
                    $items[] = $this->discrepancy($session, 'closing', (int) $session->difference_minor, $session->closed_at->toIso8601String());
                }
                if ($session->opening_alert && $session->opened_at->gte($since)) {
                    $items[] = $this->discrepancy($session, 'opening', (int) $session->opening_difference_minor, $session->opened_at->toIso8601String());
                }

                return $items;
            })
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function staleSessions(PosOutlet $outlet): array
    {
        return $this->sessions($outlet)
            ->where('status', CashSessionStatus::Open->value)
            ->where('opened_at', '<=', now()->subHours((int) config('pos.alerts.stale_session_hours')))
            ->orderBy('opened_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (PosCashSession $session) => [
                'session_id' => (string) $session->id,
                'register' => ['id' => (string) $session->register_id, 'code' => $session->register?->code],
                'cashier' => ['id' => (string) $session->cashier_id, 'name' => $session->cashier?->name],
                'opened_at' => $session->opened_at->toIso8601String(),
                'hours_open' => (int) $session->opened_at->diffInHours(now(), true),
            ])
            ->values()
            ->all();
    }

    /**
     * Retraits à valider (spec § 2.4). La fiche du client (que l'Admin compare à la pièce présentée) seulement si
     * $withCustomer ; jamais l'identifiant du joueur, son téléphone ni son solde.
     *
     * @return list<array<string, mixed>>
     */
    private function pendingApprovals(PosOutlet $outlet, ?User $viewer, bool $withCustomer): array
    {
        return $this->approvals->pending($outlet)->map(function (PosWithdrawalApproval $approval) use ($viewer, $withCustomer) {
            $item = [
                'id' => (string) $approval->id,
                'register' => ['id' => (string) $approval->register_id, 'code' => $approval->register?->code],
                'requested_by' => ['id' => (string) $approval->requested_by, 'name' => $approval->requester?->name],
                'requested_at' => $approval->created_at->toIso8601String(),
                'amount_minor' => $approval->amount_minor,
                'currency' => $approval->currency,
                'expires_at' => $approval->code?->expires_at?->toIso8601String(),
                // Indication pour l'écran ; le serveur refait le contrôle à la décision.
                'can_decide' => $viewer !== null && (int) $approval->requested_by !== (int) $viewer->id,
            ];

            if ($withCustomer) {
                $customer = User::with('profile')->find($approval->code?->transaction?->user_id);
                $profile = $customer?->profile;
                $document = $customer === null ? null : PosWithdrawalCodes::validatedDocument($customer);
                $item['reference'] = $approval->code?->transaction?->reference;
                $item['customer'] = [
                    'full_name' => $profile !== null && filled($profile->first_name) ? trim($profile->first_name.' '.$profile->last_name) : $customer?->name,
                    'birth_date' => $profile?->birth_date?->format('Y-m-d'),
                ];
                $item['document'] = $document === null ? null : PosWithdrawalCodeResource::DOCUMENT_LABELS[$document->value] ?? $document->value;
            }

            return $item;
        })->values()->all();
    }

    /** @return Builder<PosCashSession> */
    private function sessions(PosOutlet $outlet): Builder
    {
        return $outlet->sessions()->getQuery()->with(['register:id,code', 'cashier:id,name']);
    }

    /** @return array<string, mixed> */
    private function discrepancy(PosCashSession $session, string $moment, int $difference, string $at): array
    {
        return [
            'session_id' => (string) $session->id,
            'moment' => $moment,
            'register' => ['id' => (string) $session->register_id, 'code' => $session->register?->code],
            'cashier' => ['id' => (string) $session->cashier_id, 'name' => $session->cashier?->name],
            'difference_minor' => $difference,
            'currency' => $session->currency,
            'at' => $at,
        ];
    }
}
