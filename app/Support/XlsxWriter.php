<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

/**
 * كاتب ملفات Excel (.xlsx) بلا مكتبات خارجية (يحتاج امتداد zip في PHP).
 * النصوص التي تشبه الأرقام أو المبالغ (₪1,234.50) تُحوَّل إلى خلايا رقمية قابلة للجمع.
 */
class XlsxWriter
{
    /** @var XlsxSheet[] */
    private array $sheets = [];

    public function sheet(string $name): XlsxSheet
    {
        $sheet = new XlsxSheet($this->uniqueName($name));
        $this->sheets[] = $sheet;

        return $sheet;
    }

    private function uniqueName(string $name): string
    {
        $clean = trim(preg_replace('/[\[\]:*?\/\\\\]/u', '', $name));
        $clean = mb_substr($clean === '' ? 'Sheet' : $clean, 0, 28);
        $used = array_map(fn ($s) => mb_strtolower($s->name), $this->sheets);
        $candidate = $clean;
        $i = 2;

        while (in_array(mb_strtolower($candidate), $used, true)) {
            $candidate = $clean . ' ' . $i++;
        }

        return $candidate;
    }

    private function esc(string $s): string
    {
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s) ?? '';

        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function col(int $index): string
    {
        $s = '';

        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26) . $s;
        }

        return $s;
    }

    /** @return array{0:string,1:string|float|int,2:bool} [النوع n|s، القيمة، هل مبلغ] */
    private function classify(mixed $v): array
    {
        if (is_int($v) || is_float($v)) {
            return ['n', $v, false];
        }

        $s = trim((string) $v);

        if (preg_match('/^([+\-−]?)₪\s?(-?[\d,]+(?:\.\d+)?)$/u', $s, $m)) {
            $num = (float) str_replace(',', '', $m[2]);

            return ['n', ($m[1] === '-' || $m[1] === '−') ? -abs($num) : $num, true];
        }

        // أرقام عادية بلا أصفار بادئة (حتى لا تضيع أصفار الهواتف والباركود)
        if (preg_match('/^-?(?:0|[1-9]\d{0,14})(?:\.\d+)?$/', $s)) {
            return ['n', (float) $s, false];
        }

        return ['s', (string) $v, false];
    }

    private function sheetXml(XlsxSheet $sheet): string
    {
        $widths = [];
        $rowsXml = '';

        foreach ($sheet->rows as $r => $row) {
            $cellsXml = '';

            foreach (array_values($row['cells']) as $c => $value) {
                $ref = $this->col($c) . ($r + 1);
                [$type, $val, $money] = $this->classify($value);

                $style = match (true) {
                    $row['style'] === 'header' => 1,
                    $money && $row['style'] === 'bold' => 4,
                    $money => 3,
                    $row['style'] === 'bold' => 2,
                    default => 0,
                };

                $len = $type === 'n' ? strlen((string) $val) + 4 : mb_strlen((string) $val) + 2;
                $widths[$c] = min(60, max($widths[$c] ?? 8, $len));

                $cellsXml .= $type === 'n'
                    ? "<c r=\"{$ref}\" s=\"{$style}\"><v>" . $val . '</v></c>'
                    : "<c r=\"{$ref}\" s=\"{$style}\" t=\"inlineStr\"><is><t xml:space=\"preserve\">" . $this->esc((string) $val) . '</t></is></c>';
            }

            $rowsXml .= '<row r="' . ($r + 1) . '">' . $cellsXml . '</row>';
        }

        $cols = '';

        foreach ($widths as $c => $w) {
            $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . ($w + 2) . '" customWidth="1"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView rightToLeft="1" workbookViewId="0"/></sheetViews>'
            . ($cols !== '' ? "<cols>{$cols}</cols>" : '')
            . "<sheetData>{$rowsXml}</sheetData></worksheet>";
    }

    private function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="&quot;₪&quot;#,##0.00"/></numFmts>'
            . '<fonts count="3">'
            . '<font><sz val="11"/><name val="Arial"/></font>'
            . '<font><b/><sz val="11"/><name val="Arial"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Arial"/></font>'
            . '</fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF065F46"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="5">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="2" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="center"/></xf>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="164" fontId="1" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    public function save(string $path): void
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('امتداد zip غير مفعّل في PHP (فعّل extension=zip في php.ini)');
        }

        if (empty($this->sheets)) {
            $this->sheet('Sheet1');
        }

        $zip = new ZipArchive();

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('تعذّر إنشاء ملف Excel');
        }

        $n = count($this->sheets);

        $overrides = '';
        $sheetEntries = '';
        $rels = '';

        foreach ($this->sheets as $i => $sheet) {
            $id = $i + 1;
            $overrides .= "<Override PartName=\"/xl/worksheets/sheet{$id}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
            $sheetEntries .= "<sheet name=\"" . $this->esc($sheet->name) . "\" sheetId=\"{$id}\" r:id=\"rId{$id}\"/>";
            $rels .= "<Relationship Id=\"rId{$id}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$id}.xml\"/>";
            $zip->addFromString("xl/worksheets/sheet{$id}.xml", $this->sheetXml($sheet));
        }

        $rels .= '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        $zip->addFromString('[Content_Types].xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $overrides . '</Types>');

        $zip->addFromString('_rels/.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');

        $zip->addFromString('xl/workbook.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheetEntries . '</sheets></workbook>');

        $zip->addFromString('xl/_rels/workbook.xml.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>');

        $zip->addFromString('xl/styles.xml', $this->stylesXml());

        $zip->close();
    }
}
