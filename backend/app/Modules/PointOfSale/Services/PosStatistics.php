<?php

namespace App\Modules\PointOfSale\Services;

use App\Modules\Admin\Support\ReportingPeriod;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\PointOfSale\Enums\OutletStatus;
use App\Modules\PointOfSale\Enums\RegisterStatus;
use App\Modules\PointOfSale\Enums\StaffStatus;
use App\Modules\PointOfSale\Models\PosOutlet;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Statistiques des points de vente (V2-H19, 1re partie, spec § 9), en lecture seule, calculées à partir des tables :
 *
 * - argent : opérations réussies au guichet (pos_counter_operations : une ligne n'y est écrite que pour une
 *   opération validée), par catégorie distincte (dépôt, retrait, mise, gain payé, annulation), une devise par total ;
 * - à part : opérations refusées (journal du PDV, pos.operation_refused) et écarts de caisse (sessions) ;
 * - parc : PDV, caisses, caissiers.
 *
 * Période : ReportingPeriod (journées d'Haïti, bornes en UTC), la même que le tableau de bord de l'administration.
 * Chaque requête est groupée (jamais une requête par ligne), et une opération n'est comptée qu'une fois.
 */
class PosStatistics
{
    /** Catégories financières, toujours présentes dans la réponse (0 tant que l'opération n'existe pas au guichet). */
    public const CATEGORIES = ['deposit', 'withdrawal', 'bet', 'payout', 'cancel'];

    /**
     * Tous les PDV, avec une ligne par PDV (Super Admin).
     *
     * @return array<string, mixed>
     */
    public function global(ReportingPeriod $period): array
    {
        $outlets = PosOutlet::query()->orderBy('code')->get(['id', 'code', 'name', 'status']);
        $byOutlet = $this->operations($period, 'outlet_id');
        $refused = $this->refused($period, 'outlet_id');
        $gaps = $this->discrepancies($period, 'outlet_id');

        return [
            'period' => $period->toArray(),
            'park' => [
                'outlets' => $this->countBy(DB::table('pos_outlets'), 'status', array_map(fn (OutletStatus $s) => $s->value, OutletStatus::cases())),
                'registers' => $this->registers(),
                'cashiers' => $this->cashiers(),
            ],
            'totals' => $this->categories($byOutlet),
            'refused' => (int) $refused->sum(),
            'discrepancies' => (int) $gaps->sum(),
            'rows' => $outlets->map(fn (PosOutlet $outlet) => [
                'outlet' => ['id' => (string) $outlet->id, 'code' => $outlet->code, 'name' => $outlet->name, 'status' => $outlet->status->value],
                'totals' => $this->categories($byOutlet->where('group_id', $outlet->id)),
                'refused' => (int) ($refused[$outlet->id] ?? 0),
                'discrepancies' => (int) ($gaps[$outlet->id] ?? 0),
            ])->values()->all(),
        ];
    }

    /**
     * Un PDV, avec une ligne par caisse (Admin de ce PDV).
     *
     * @return array<string, mixed>
     */
    public function outlet(PosOutlet $outlet, ReportingPeriod $period): array
    {
        $registers = $outlet->registers()->orderBy('id')->get(['id', 'code', 'name', 'status']);
        $byRegister = $this->operations($period, 'register_id', $outlet->id);
        $refused = $this->refused($period, 'register_id', $outlet->id);
        $gaps = $this->discrepancies($period, 'register_id', $outlet->id);

        return [
            'period' => $period->toArray(),
            'park' => [
                'registers' => $this->registers($outlet->id),
                'cashiers' => $this->cashiers($outlet->id),
            ],
            'totals' => $this->categories($byRegister),
            // Un refus sans caisse (par exemple avant le choix de la caisse) compte dans le total du PDV.
            'refused' => (int) $refused->sum(),
            'discrepancies' => (int) $gaps->sum(),
            'rows' => $registers->map(fn ($register) => [
                'register' => ['id' => (string) $register->id, 'code' => $register->code, 'name' => $register->name, 'status' => $register->status->value],
                'totals' => $this->categories($byRegister->where('group_id', $register->id)),
                'refused' => (int) ($refused[$register->id] ?? 0),
                'discrepancies' => (int) ($gaps[$register->id] ?? 0),
            ])->values()->all(),
        ];
    }

    /**
     * Opérations réussies de la période, groupées par $group (outlet_id ou register_id), catégorie et devise.
     *
     * @return Collection<int, object{group_id: int, type: string, currency: string, count: int, amount_minor: int}>
     */
    private function operations(ReportingPeriod $period, string $group, ?int $outletId = null): Collection
    {
        return DB::table('pos_counter_operations')
            ->where('created_at', '>=', $period->startUtc())
            ->where('created_at', '<', $period->endUtc())
            ->when($outletId !== null, fn (Builder $q) => $q->where('outlet_id', $outletId))
            ->groupBy($group, 'type', 'currency')
            ->get([DB::raw("{$group} as group_id"), 'type', 'currency', DB::raw('COUNT(*) as count'), DB::raw('SUM(amount_minor) as amount_minor')])
            ->map(fn (object $row) => (object) [
                'group_id' => (int) $row->group_id, 'type' => $row->type, 'currency' => $row->currency,
                'count' => (int) $row->count, 'amount_minor' => (int) $row->amount_minor,
            ]);
    }

    /**
     * Totaux par catégorie : une entrée par devise, jamais deux devises additionnées.
     *
     * @param  Collection<int, object{group_id: int, type: string, currency: string, count: int, amount_minor: int}>  $rows
     * @return array<string, list<array{currency: string, count: int, amount_minor: int}>>
     */
    private function categories(Collection $rows): array
    {
        $totals = [];
        foreach (self::CATEGORIES as $category) {
            $totals[$category] = $rows->where('type', $category)->groupBy('currency')
                ->map(fn (Collection $items, string $currency) => [
                    'currency' => $currency, 'count' => (int) $items->sum('count'), 'amount_minor' => (int) $items->sum('amount_minor'),
                ])->sortKeys()->values()->all();
        }

        return $totals;
    }

    /** @return Collection<int, int> refus de la période, par $group */
    private function refused(ReportingPeriod $period, string $group, ?int $outletId = null): Collection
    {
        return DB::table('pos_audit_entries')
            ->where('action', AuditAction::PosOperationRefused->value)
            ->where('created_at', '>=', $period->startUtc())
            ->where('created_at', '<', $period->endUtc())
            ->when($outletId !== null, fn (Builder $q) => $q->where('outlet_id', $outletId))
            ->groupBy($group)
            ->selectRaw("{$group} as k, COUNT(*) as n") // alias explicites : SQLite et PostgreSQL nomment COUNT(*) autrement
            ->pluck('n', 'k')
            ->mapWithKeys(fn ($count, $key) => [(int) $key => (int) $count]);
    }

    /**
     * Écarts de caisse de la période : une alerte d'ouverture (session ouverte dans la période) et une alerte de
     * fermeture (session fermée dans la période) comptent chacune une fois.
     *
     * @return Collection<int, int>
     */
    private function discrepancies(ReportingPeriod $period, string $group, ?int $outletId = null): Collection
    {
        $count = fn (string $flag, string $column) => DB::table('pos_cash_sessions')
            ->where($flag, true)
            ->where($column, '>=', $period->startUtc())
            ->where($column, '<', $period->endUtc())
            ->when($outletId !== null, fn (Builder $q) => $q->where('outlet_id', $outletId))
            ->groupBy($group)
            ->selectRaw("{$group} as k, COUNT(*) as n")
            ->pluck('n', 'k');

        $totals = collect();
        foreach ([$count('opening_alert', 'opened_at'), $count('close_alert', 'closed_at')] as $part) {
            foreach ($part as $key => $value) {
                $totals[(int) $key] = ($totals[(int) $key] ?? 0) + (int) $value;
            }
        }

        return $totals;
    }

    /** @return array{active: int, inactive: int, blocked: int} caisses ; « bloquée » = blocage de la caisse entière en cours */
    private function registers(?int $outletId = null): array
    {
        $registers = DB::table('pos_registers')->when($outletId !== null, fn (Builder $q) => $q->where('outlet_id', $outletId));
        $statuses = $this->countBy(clone $registers, 'status', array_map(fn (RegisterStatus $s) => $s->value, RegisterStatus::cases()));

        $blocked = DB::table('pos_register_blocks')
            ->join('pos_registers', 'pos_registers.id', '=', 'pos_register_blocks.register_id')
            ->whereNull('pos_register_blocks.lifted_at')
            ->whereNull('pos_register_blocks.operation')
            ->when($outletId !== null, fn (Builder $q) => $q->where('pos_registers.outlet_id', $outletId))
            ->distinct()
            ->count('pos_register_blocks.register_id');

        return $statuses + ['blocked' => $blocked];
    }

    /** @return array{active: int, total: int} caissiers rattachés (un caissier n'a qu'un PDV) */
    private function cashiers(?int $outletId = null): array
    {
        $staff = DB::table('pos_staff')
            ->join('users', 'users.id', '=', 'pos_staff.user_id')
            ->when($outletId !== null, fn (Builder $q) => $q->where('pos_staff.outlet_id', $outletId));

        return [
            // Actif = compte actif ET rattachement au PDV actif (PosAccess fait autorité sur pos_staff.status).
            'active' => (clone $staff)->where('users.status', AccountStatus::Active->value)
                ->where('pos_staff.status', StaffStatus::Active->value)->count(),
            'total' => $staff->count(),
        ];
    }

    /**
     * @param  list<string>  $values
     * @return array<string, int> chaque valeur, à 0 si absente
     */
    private function countBy(Builder $query, string $column, array $values): array
    {
        $counts = $query->groupBy($column)->selectRaw("{$column} as k, COUNT(*) as n")->pluck('n', 'k');

        return array_combine($values, array_map(fn (string $v) => (int) ($counts[$v] ?? 0), $values));
    }
}
