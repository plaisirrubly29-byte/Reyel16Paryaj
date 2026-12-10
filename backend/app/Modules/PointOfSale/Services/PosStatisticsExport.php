<?php

namespace App\Modules\PointOfSale\Services;

use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Export CSV des statistiques (V2-H19, décidé le 10/12) : les mêmes chiffres que l'écran (PosStatistics, même période,
 * journées d'Haïti), une ligne par caisse ou par PDV et par devise, puis le total. Pour Excel en français, comme l'export
 * du journal d'audit : BOM UTF-8, séparateur « ; », montants avec une virgule décimale.
 *
 * Injection de formule : un texte qui commence par =, +, -, @, tabulation ou retour chariot reçoit une apostrophe
 * (sinon Excel pourrait l'exécuter). Jamais les nombres : un montant reste un nombre.
 */
class PosStatisticsExport
{
    private const CATEGORIES = [
        'deposit' => 'Dépôts',
        'withdrawal' => 'Retraits',
        'bet' => 'Mises',
        'payout' => 'Gains payés',
        'cancel' => 'Annulations',
    ];

    private const OUTLET_STATES = ['inactive' => 'Pas encore ouvert', 'active' => 'Ouvert', 'suspended' => 'Suspendu', 'closed' => 'Fermé définitivement'];

    private const REGISTER_STATES = ['inactive' => 'Inactive', 'active' => 'Active'];

    /**
     * @param  array<string, mixed>  $stats  résultat de PosStatistics::outlet() ou ::global()
     * @param  string  $scope  « PDV-0001 » ou « tous-les-pdv » (nom du fichier)
     * @param  bool  $byRegister  une ligne par caisse (Admin PDV) ou par PDV (Super Admin)
     */
    public function download(array $stats, string $scope, bool $byRegister): StreamedResponse
    {
        $period = $stats['period'];
        $filename = 'statistiques-'.$scope.'-'.str_replace('-', '', $period['from']).'-'.str_replace('-', '', $period['to']).'.csv';

        return response()->streamDownload(function () use ($stats, $period, $byRegister) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM : accents lisibles dans Excel

            $this->line($out, ['Période', 'du '.self::date($period['from']).' au '.self::date($period['to']).' (heure d\'Haïti)']);
            $this->line($out, ['Exporté le', now((string) config('app.display_timezone', 'UTC'))->format('d/m/Y H:i')]);
            $this->line($out, []);

            $header = [$byRegister ? 'Caisse' : 'Point de vente', 'Nom', 'État', 'Devise'];
            foreach (self::CATEGORIES as $label) {
                array_push($header, "{$label} (nombre)", "{$label} (montant)");
            }
            array_push($header, 'Opérations refusées', 'Écarts de caisse');
            $this->line($out, $header);

            foreach ($stats['rows'] as $row) {
                $who = $row['register'] ?? $row['outlet'];
                $state = ($byRegister ? self::REGISTER_STATES : self::OUTLET_STATES)[$who['status']] ?? $who['status'];
                foreach ($this->currencyLines($row['totals']) as $currency => $cells) {
                    $this->line($out, [self::text($who['code']), self::text($who['name']), $state, $currency, ...$cells, $row['refused'], $row['discrepancies']]);
                }
            }

            foreach ($this->currencyLines($stats['totals']) as $currency => $cells) {
                $this->line($out, ['Total', '', '', $currency, ...$cells, $stats['refused'], $stats['discrepancies']]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Une ligne par devise présente (le module est en HTG : une seule ligne en pratique), jamais deux devises additionnées.
     *
     * @param  array<string, list<array{currency: string, count: int, amount_minor: int}>>  $totals
     * @return array<string, list<int|string>>
     */
    private function currencyLines(array $totals): array
    {
        $currencies = collect($totals)->flatten(1)->pluck('currency')->unique()->sort()->values()->all() ?: [PosSettings::CURRENCY];
        $lines = [];
        foreach ($currencies as $currency) {
            $cells = [];
            foreach (array_keys(self::CATEGORIES) as $category) {
                $entry = collect($totals[$category] ?? [])->firstWhere('currency', $currency);
                array_push($cells, (int) ($entry['count'] ?? 0), self::amount((int) ($entry['amount_minor'] ?? 0)));
            }
            $lines[$currency] = $cells;
        }

        return $lines;
    }

    /** @param  resource  $out  @param  list<int|string>  $cells */
    private function line($out, array $cells): void
    {
        fputcsv($out, $cells, ';', '"', '');
    }

    /** 150000 → « 1500,00 » (unité mineure → montant avec virgule décimale, sans séparateur de milliers). */
    private static function amount(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);

        return sprintf('%s%d,%02d', $sign, intdiv($abs, 100), $abs % 100);
    }

    private static function text(?string $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    private static function date(string $ymd): string
    {
        return Carbon::createFromFormat('Y-m-d', $ymd)->format('d/m/Y');
    }
}
