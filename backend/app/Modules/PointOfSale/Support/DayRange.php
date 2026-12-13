<?php

namespace App\Modules\PointOfSale\Support;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * Filtre « du … au … » des listes du module (V2-H21) : le jour de fin est inclus en entier. « Du 05/12 au 05/12 »
 * donne toute la journée du 05/12, et non rien (une date seule vaut minuit). Une heure explicite reste respectée.
 *
 * Une date seule est une journée d'Haïti (config app.display_timezone, spec § 9), de minuit à minuit, convertie en UTC
 * pour la base : un dépôt fait le 05/12 à 21 h en Haïti (06/12 02 h UTC) est bien dans « le 05/12 », comme dans les
 * statistiques (V2-H19). Avant le 09/12, les journées étaient découpées en UTC.
 */
final class DayRange
{
    public static function apply(Builder $query, string $column, ?string $from, ?string $to): void
    {
        if ($from !== null && $from !== '') {
            $start = self::isDateOnly($from) ? self::localMidnight($from) : Carbon::parse($from);
            $query->where($column, '>=', $start);
        }
        if ($to !== null && $to !== '') {
            self::isDateOnly($to)
                ? $query->where($column, '<', self::localMidnight($to, nextDay: true))
                : $query->where($column, '<=', Carbon::parse($to));
        }
    }

    /**
     * Minuit de cette journée (ou du lendemain) en Haïti, exprimé en UTC (heure de la base). Le jour est ajouté en heure
     * d'Haïti, avant la conversion : au changement d'heure, la journée dure 23 h ou 25 h, pas 24 h.
     */
    private static function localMidnight(string $date, bool $nextDay = false): Carbon
    {
        $midnight = Carbon::parse(trim($date), (string) config('app.display_timezone', 'UTC'))->startOfDay();

        return ($nextDay ? $midnight->addDay() : $midnight)->utc();
    }

    private static function isDateOnly(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) === 1;
    }
}
