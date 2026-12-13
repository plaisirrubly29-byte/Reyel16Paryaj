<?php

namespace App\Modules\PointOfSale\Services;

use Illuminate\Support\Carbon;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/**
 * Export Excel (.xlsx) des statistiques (V2-H19, décidé le 10/12) : les mêmes chiffres que l'écran (PosStatistics, même
 * période, journées d'Haïti), une ligne par caisse ou par PDV et par devise, puis le total.
 *
 * Un vrai classeur et pas un CSV : un CSV dépend des réglages régionaux de Windows (séparateur « ; » ou « , »,
 * virgule ou point décimal) et s'ouvre mal dans un Excel réglé autrement (constaté en en-US le 10/12). Le classeur est
 * écrit à la main avec l'extension zip de PHP (présente en dev et dans l'image de Production), sans bibliothèque :
 * montants en vrais nombres à 2 décimales, textes en chaînes (jamais de formule : aucune injection possible).
 */
class PosStatisticsExport
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private const CATEGORIES = [
        'deposit' => 'Dépôts',
        'withdrawal' => 'Retraits',
        'bet' => 'Mises',
        'payout' => 'Gains payés',
        'cancel' => 'Annulations',
    ];

    private const OUTLET_STATES = ['inactive' => 'Pas encore ouvert', 'active' => 'Ouvert', 'suspended' => 'Suspendu', 'closed' => 'Fermé définitivement'];

    private const REGISTER_STATES = ['inactive' => 'Inactive', 'active' => 'Active'];

    /** Styles du classeur : 0 normal, 1 gras, 2 montant (0.00), 3 montant en gras. */
    private const BOLD = 1;

    private const MONEY = 2;

    private const MONEY_BOLD = 3;

    /**
     * @param  array<string, mixed>  $stats  résultat de PosStatistics::outlet() ou ::global()
     * @param  string  $scope  « PDV-0001 » ou « tous-les-pdv » (nom du fichier)
     * @param  bool  $byRegister  une ligne par caisse (Admin PDV) ou par PDV (Super Admin)
     */
    public function download(array $stats, string $scope, bool $byRegister): BinaryFileResponse
    {
        $period = $stats['period'];
        $filename = 'statistiques-'.$scope.'-'.str_replace('-', '', $period['from']).'-'.str_replace('-', '', $period['to']).'.xlsx';
        $path = $this->write($this->rows($stats, $byRegister));

        return response()->download($path, $filename, ['Content-Type' => self::MIME])->deleteFileAfterSend();
    }

    /**
     * Lignes du classeur : chaque cellule est un texte, un entier ou un montant (unité mineure).
     *
     * @param  array<string, mixed>  $stats
     * @return list<list<array{0: 'text'|'int'|'money', 1: string|int, 2?: bool}>>
     */
    public function rows(array $stats, bool $byRegister): array
    {
        $period = $stats['period'];
        $rows = [
            [['text', 'Période', true], ['text', 'du '.self::date($period['from']).' au '.self::date($period['to']).' (heure d\'Haïti)']],
            [['text', 'Exporté le', true], ['text', now((string) config('app.display_timezone', 'UTC'))->format('d/m/Y H:i')]],
            [],
        ];

        $header = [$byRegister ? 'Caisse' : 'Point de vente', 'Nom', 'État', 'Devise'];
        foreach (self::CATEGORIES as $label) {
            array_push($header, "{$label} (nombre)", "{$label} (montant)");
        }
        array_push($header, 'Opérations refusées', 'Écarts de caisse');
        $rows[] = array_map(fn (string $title) => ['text', $title, true], $header);

        foreach ($stats['rows'] as $row) {
            $who = $row['register'] ?? $row['outlet'];
            $state = ($byRegister ? self::REGISTER_STATES : self::OUTLET_STATES)[$who['status']] ?? $who['status'];
            foreach ($this->currencyCells($row['totals']) as $currency => $cells) {
                $rows[] = [['text', (string) $who['code']], ['text', (string) $who['name']], ['text', $state], ['text', $currency],
                    ...$cells, ['int', (int) $row['refused']], ['int', (int) $row['discrepancies']]];
            }
        }

        foreach ($this->currencyCells($stats['totals'], bold: true) as $currency => $cells) {
            $rows[] = [['text', 'Total', true], ['text', ''], ['text', ''], ['text', $currency, true],
                ...$cells, ['int', (int) $stats['refused'], true], ['int', (int) $stats['discrepancies'], true]];
        }

        return $rows;
    }

    /**
     * Une ligne par devise présente (le module est en HTG : une seule ligne en pratique), jamais deux devises additionnées.
     *
     * @param  array<string, list<array{currency: string, count: int, amount_minor: int}>>  $totals
     * @return array<string, list<array{0: 'int'|'money', 1: int, 2?: bool}>>
     */
    private function currencyCells(array $totals, bool $bold = false): array
    {
        $currencies = collect($totals)->flatten(1)->pluck('currency')->unique()->sort()->values()->all() ?: [PosSettings::CURRENCY];
        $lines = [];
        foreach ($currencies as $currency) {
            $cells = [];
            foreach (array_keys(self::CATEGORIES) as $category) {
                $entry = collect($totals[$category] ?? [])->firstWhere('currency', $currency);
                array_push($cells, ['int', (int) ($entry['count'] ?? 0), $bold], ['money', (int) ($entry['amount_minor'] ?? 0), $bold]);
            }
            $lines[$currency] = $cells;
        }

        return $lines;
    }

    /**
     * Écrit le classeur (Office Open XML, une feuille) dans un fichier temporaire supprimé après l'envoi.
     *
     * @param  list<list<array{0: string, 1: string|int, 2?: bool}>>  $rows
     */
    private function write(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pos-stats-');
        if ($path === false) {
            throw new RuntimeException('Classeur Excel impossible à créer.');
        }

        try {
            $this->fill($path, $rows);
        } catch (\Throwable $e) {
            // Rien ne reste dans le dossier temporaire si le classeur n'a pas pu être écrit.
            if (is_file($path)) {
                unlink($path);
            }

            throw $e;
        }

        return $path;
    }

    /** @param  list<list<array{0: string, 1: string|int, 2?: bool}>>  $rows */
    private function fill(string $path, array $rows): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Classeur Excel impossible à créer.');
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="Statistiques" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>');
        // Styles : 0 normal, 1 gras, 2 nombre à 2 décimales (format intégré 4 : #,##0.00), 3 les deux.
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="4">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="4" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyNumberFormat="1"/>'
            .'</cellXfs></styleSheet>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $this->sheet($rows));

        if ($zip->close() !== true) {
            throw new RuntimeException('Classeur Excel impossible à écrire.');
        }
    }

    /** @param  list<list<array{0: string, 1: string|int, 2?: bool}>>  $rows */
    private function sheet(array $rows): string
    {
        $widths = [16, 24, 18, 8];
        $cols = '<cols>';
        foreach (range(1, 4 + 2 * count(self::CATEGORIES) + 2) as $i) {
            $cols .= '<col min="'.$i.'" max="'.$i.'" width="'.($widths[$i - 1] ?? 16).'" customWidth="1"/>';
        }
        $cols .= '</cols>';

        $data = '<sheetData>';
        foreach ($rows as $r => $cells) {
            $data .= '<row r="'.($r + 1).'">';
            foreach ($cells as $c => $cell) {
                $ref = self::column($c).($r + 1);
                [$type, $value] = $cell;
                $bold = $cell[2] ?? false;
                $data .= match ($type) {
                    'money' => '<c r="'.$ref.'" s="'.($bold ? self::MONEY_BOLD : self::MONEY).'"><v>'.self::decimal((int) $value).'</v></c>',
                    'int' => '<c r="'.$ref.'"'.($bold ? ' s="'.self::BOLD.'"' : '').'><v>'.(int) $value.'</v></c>',
                    default => '<c r="'.$ref.'" t="inlineStr"'.($bold ? ' s="'.self::BOLD.'"' : '').'><is><t xml:space="preserve">'
                        .self::text((string) $value).'</t></is></c>',
                };
            }
            $data .= '</row>';
        }
        $data .= '</sheetData>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.$cols.$data.'</worksheet>';
    }

    /** Texte d'une cellule : caractères interdits en XML 1.0 retirés (sinon Excel refuse le classeur), puis échappé. */
    private static function text(string $value): string
    {
        $clean = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';

        return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** 0 → A, 25 → Z, 26 → AA. */
    private static function column(int $index): string
    {
        $name = '';
        for ($i = $index + 1; $i > 0; $i = intdiv($i - 1, 26)) {
            $name = chr(65 + (($i - 1) % 26)).$name;
        }

        return $name;
    }

    /** 150000 → « 1500.00 » : valeur numérique du classeur, indépendante de la langue d'Excel. */
    private static function decimal(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);

        return sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100);
    }

    private static function date(string $ymd): string
    {
        return Carbon::createFromFormat('Y-m-d', $ymd)->format('d/m/Y');
    }
}
