<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Insights;

use RuntimeException;
use ZipArchive;

/**
 * Minimal .xlsx writer (Office Open XML via ZipArchive, no extra dependency):
 * inline strings, numbers, a few styles, right-to-left sheets, frozen header row and auto column widths.
 *
 * A cell is a scalar, null (empty) or ['v' => value, 's' => one of the STYLE_* constants].
 */
class XlsxWriter
{
    public const STYLE_DEFAULT = 0;

    public const STYLE_HEADER = 1;

    public const STYLE_TITLE = 2;

    public const STYLE_INTEGER = 3;

    public const STYLE_DECIMAL = 4;

    public const STYLE_PERCENT = 5;

    public const STYLE_MUTED = 6;

    public const STYLE_SECTION = 7;

    private const MAX_SHEET_NAME = 31;

    /** @var list<array{name: string, rows: list<list<mixed>>, freeze: int}> */
    private array $sheets = [];

    /**
     * @param  list<list<mixed>>  $rows
     * @param  int  $freezeRows  rows kept visible while scrolling (e.g. 1 for a header row)
     */
    public function addSheet(string $name, array $rows, int $freezeRows = 0): self
    {
        $this->sheets[] = ['name' => $this->uniqueName($name), 'rows' => $rows, 'freeze' => max(0, $freezeRows)];

        return $this;
    }

    public function sheetCount(): int
    {
        return count($this->sheets);
    }

    /** The workbook as the bytes of an .xlsx file. */
    public function toString(): string
    {
        if ($this->sheets === []) {
            $this->addSheet('Sheet1', []);
        }

        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        if ($file === false) {
            throw new RuntimeException('Cannot create a temporary file for the workbook.');
        }

        $zip = new ZipArchive;
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot open the workbook archive.');
        }

        $zip->addFromString('[Content_Types].xml', $this->contentTypes());
        $zip->addFromString('_rels/.rels', $this->rootRels());
        $zip->addFromString('xl/workbook.xml', $this->workbook());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRels());
        $zip->addFromString('xl/styles.xml', $this->styles());
        foreach ($this->sheets as $index => $sheet) {
            $zip->addFromString('xl/worksheets/sheet'.($index + 1).'.xml', $this->sheet($sheet));
        }
        $zip->close();

        $bytes = (string) file_get_contents($file);
        @unlink($file);

        return $bytes;
    }

    /**
     * @param  array{name: string, rows: list<list<mixed>>, freeze: int}  $sheet
     */
    private function sheet(array $sheet): string
    {
        $widths = [];
        $rowsXml = '';

        foreach ($sheet['rows'] as $r => $row) {
            $cells = '';
            foreach (array_values($row) as $c => $cell) {
                [$value, $style] = is_array($cell) ? [$cell['v'] ?? null, (int) ($cell['s'] ?? self::STYLE_DEFAULT)] : [$cell, self::STYLE_DEFAULT];
                if ($value === null || $value === '') {
                    if ($style !== self::STYLE_DEFAULT) {
                        $cells .= '<c r="'.$this->ref($c, $r).'" s="'.$style.'"/>';
                    }

                    continue;
                }

                // Titles span several columns visually: don't let them widen the first column.
                if ($style !== self::STYLE_TITLE && $style !== self::STYLE_MUTED && $style !== self::STYLE_SECTION) {
                    $widths[$c] = max($widths[$c] ?? 0, $this->displayLength($value));
                }

                $cells .= is_int($value) || is_float($value)
                    ? '<c r="'.$this->ref($c, $r).'" s="'.$style.'"><v>'.$this->number($value).'</v></c>'
                    : '<c r="'.$this->ref($c, $r).'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'.$this->escape(is_bool($value) ? ($value ? 'نعم' : 'لا') : (string) $value).'</t></is></c>';
            }
            $rowsXml .= '<row r="'.($r + 1).'">'.$cells.'</row>';
        }

        $cols = '';
        foreach ($widths as $c => $length) {
            $cols .= '<col min="'.($c + 1).'" max="'.($c + 1).'" width="'.min(60, max(10, $length * 1.15 + 3)).'" customWidth="1"/>';
        }

        $pane = $sheet['freeze'] > 0
            ? '<pane ySplit="'.$sheet['freeze'].'" topLeftCell="A'.($sheet['freeze'] + 1).'" activePane="bottomLeft" state="frozen"/>'
            : '';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheetViews><sheetView workbookViewId="0" rightToLeft="1">'.$pane.'</sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="18"/>'
            .($cols !== '' ? '<cols>'.$cols.'</cols>' : '')
            .'<sheetData>'.$rowsXml.'</sheetData>'
            .'</worksheet>';
    }

    private function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="0.0&quot;%&quot;"/></numFmts>'
            .'<fonts count="5">'
            .'<font><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="15"/><color rgb="FF002F29"/><name val="Calibri"/></font>'
            .'<font><sz val="10"/><color rgb="FF6B7280"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="12"/><color rgb="FF002F29"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF0F4C45"/><bgColor indexed="64"/></patternFill></fill></fills>'
            .'<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>'
            .'<border><left/><right/><top/><bottom style="thin"><color rgb="FFD1D5DB"/></bottom><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="8">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="3" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
            .'<xf numFmtId="4" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
            .'<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="0" fontId="4" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';
    }

    private function workbook(): string
    {
        $sheets = '';
        foreach ($this->sheets as $index => $sheet) {
            $sheets .= '<sheet name="'.$this->escape($sheet['name']).'" sheetId="'.($index + 1).'" r:id="rId'.($index + 1).'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<bookViews><workbookView/></bookViews><sheets>'.$sheets.'</sheets></workbook>';
    }

    private function workbookRels(): string
    {
        $rels = '';
        foreach ($this->sheets as $index => $sheet) {
            $rels .= '<Relationship Id="rId'.($index + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.($index + 1).'.xml"/>';
        }
        $rels .= '<Relationship Id="rId'.(count($this->sheets) + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels.'</Relationships>';
    }

    private function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private function contentTypes(): string
    {
        $sheets = '';
        foreach ($this->sheets as $index => $sheet) {
            $sheets .= '<Override PartName="/xl/worksheets/sheet'.($index + 1).'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .$sheets
            .'</Types>';
    }

    /** Excel sheet names: max 31 chars, no []:*?/\ and unique (case-insensitive). */
    private function uniqueName(string $name): string
    {
        $base = trim(preg_replace('/[\[\]:*?\/\\\\]/u', ' ', $name) ?? '') ?: 'Sheet';
        $base = mb_substr($base, 0, self::MAX_SHEET_NAME);
        $taken = array_map(fn (array $sheet) => mb_strtolower($sheet['name']), $this->sheets);

        $candidate = $base;
        for ($i = 2; in_array(mb_strtolower($candidate), $taken, true); $i++) {
            $suffix = " ({$i})";
            $candidate = mb_substr($base, 0, self::MAX_SHEET_NAME - mb_strlen($suffix)).$suffix;
        }

        return $candidate;
    }

    private function ref(int $column, int $row): string
    {
        $letters = '';
        for ($n = $column + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letters = chr(65 + ($n - 1) % 26).$letters;
        }

        return $letters.($row + 1);
    }

    private function number(int|float $value): string
    {
        return is_float($value) && ! is_finite($value) ? '0' : (string) $value;
    }

    private function displayLength(mixed $value): int
    {
        return is_float($value) || is_int($value) ? strlen(number_format((float) $value, 2)) : mb_strlen((string) $value);
    }

    private function escape(string $text): string
    {
        // XML 1.0 forbids most control characters.
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? '';

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
