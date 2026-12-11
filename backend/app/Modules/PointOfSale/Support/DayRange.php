<?php

namespace App\Modules\PointOfSale\Support;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * Filtre « du … au … » des listes du module (V2-H21) : le jour de fin est inclus en entier. « Du 05/12 au 05/12 »
 * donne toute la journée du 05/12, et non rien (une date seule vaut minuit). Une heure explicite reste respectée.
 */
final class DayRange
{
    public static function apply(Builder $query, string $column, ?string $from, ?string $to): void
    {
        if ($from !== null && $from !== '') {
            $query->where($column, '>=', Carbon::parse($from));
        }
        if ($to !== null && $to !== '') {
            self::isDateOnly($to)
                ? $query->where($column, '<', Carbon::parse($to)->startOfDay()->addDay())
                : $query->where($column, '<=', Carbon::parse($to));
        }
    }

    private static function isDateOnly(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) === 1;
    }
}
