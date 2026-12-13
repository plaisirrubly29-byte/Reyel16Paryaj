<?php

namespace Tests\Unit\Modules\PointOfSale;

use App\Modules\PointOfSale\Support\DayRange;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Bornes UTC des filtres « du … au … » en journées d'Haïti, y compris les jours de changement d'heure (23 h et 25 h).
 */
class DayRangeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.display_timezone' => 'America/Port-au-Prince']);
    }

    public function test_an_ordinary_day_runs_from_local_midnight_to_local_midnight(): void
    {
        $this->assertSame(['2026-12-05 05:00:00', '2026-12-06 05:00:00'], $this->bounds('2026-12-05'));
    }

    public function test_the_spring_forward_day_lasts_23_hours(): void
    {
        // 8 mars 2026 : passage à l'heure d'été à 2 h (UTC-5 puis UTC-4).
        $this->assertSame(['2026-03-08 05:00:00', '2026-03-09 04:00:00'], $this->bounds('2026-03-08'));
    }

    public function test_the_fall_back_day_lasts_25_hours(): void
    {
        // 1er novembre 2026 : retour à l'heure d'hiver à 2 h (UTC-4 puis UTC-5).
        $this->assertSame(['2026-11-01 04:00:00', '2026-11-02 05:00:00'], $this->bounds('2026-11-01'));
    }

    public function test_an_explicit_time_is_kept(): void
    {
        $query = DB::table('pos_audit_entries');
        DayRange::apply($query, 'created_at', null, '2026-03-08T10:30:00Z');

        $this->assertStringContainsString('<=', $query->toSql());
        $this->assertSame('2026-03-08 10:30:00', $query->getBindings()[0]->utc()->format('Y-m-d H:i:s'));
    }

    /** @return array{0: string, 1: string} bornes UTC du filtre « du $day au $day » */
    private function bounds(string $day): array
    {
        $query = DB::table('pos_audit_entries');
        DayRange::apply($query, 'created_at', $day, $day);

        return array_map(fn (Carbon $at) => $at->copy()->utc()->format('Y-m-d H:i:s'), $query->getBindings());
    }
}
