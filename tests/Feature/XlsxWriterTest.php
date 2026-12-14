<?php

namespace Tests\Feature;

use App\Support\XlsxWriter;
use Tests\TestCase;
use ZipArchive;

class XlsxWriterTest extends TestCase
{
    private ?string $file = null;

    protected function tearDown(): void
    {
        if ($this->file) {
            @unlink($this->file);
        }

        parent::tearDown();
    }

    private function build(callable $fn): ZipArchive
    {
        $x = new XlsxWriter();
        $fn($x);
        $this->file = tempnam(sys_get_temp_dir(), 'xl') . '.xlsx';
        $x->save($this->file);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($this->file));

        return $zip;
    }

    public function test_package_contains_required_well_formed_parts(): void
    {
        $zip = $this->build(function (XlsxWriter $x) {
            $x->sheet('الأولى')->row(['أ', 'ب'], 'header')->row(['x', 1]);
            $x->sheet('الثانية')->row(['y']);
        });

        libxml_use_internal_errors(true);

        foreach (['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml',
            'xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml'] as $part) {
            $xml = $zip->getFromName($part);
            $this->assertNotFalse($xml, "الجزء مفقود: {$part}");
            $this->assertNotFalse(simplexml_load_string($xml), "XML غير صالح: {$part}");
        }

        $workbook = $zip->getFromName('xl/workbook.xml');
        $this->assertStringContainsString('name="الأولى"', $workbook);
        $this->assertStringContainsString('name="الثانية"', $workbook);
        $this->assertStringContainsString('rightToLeft="1"', $zip->getFromName('xl/worksheets/sheet1.xml'));
    }

    public function test_money_and_numbers_become_numeric_cells_and_text_stays_text(): void
    {
        $zip = $this->build(function (XlsxWriter $x) {
            $x->sheet('S')->row(['₪1,234.50', '−₪5.00', '+₪7.00', '₪-3.25', '12', '3.5', 42, '0599123456', 'INV-000001', '12.5%', 'نص']);
        });

        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');

        $this->assertStringContainsString('<c r="A1" s="3"><v>1234.5</v></c>', $xml);
        $this->assertStringContainsString('<c r="B1" s="3"><v>-5</v></c>', $xml);
        $this->assertStringContainsString('<c r="C1" s="3"><v>7</v></c>', $xml);
        $this->assertStringContainsString('<c r="D1" s="3"><v>-3.25</v></c>', $xml);
        $this->assertStringContainsString('<c r="E1" s="0"><v>12</v></c>', $xml);
        $this->assertStringContainsString('<c r="F1" s="0"><v>3.5</v></c>', $xml);
        $this->assertStringContainsString('<c r="G1" s="0"><v>42</v></c>', $xml);
        // الأصفار البادئة والرموز تبقى نصاً
        $this->assertStringContainsString('t="inlineStr"><is><t xml:space="preserve">0599123456</t>', $xml);
        $this->assertStringContainsString('>INV-000001</t>', $xml);
        $this->assertStringContainsString('>12.5%</t>', $xml);
    }

    public function test_header_and_bold_styles(): void
    {
        $zip = $this->build(function (XlsxWriter $x) {
            $s = $x->sheet('S');
            $s->row(['عنوان'], 'header');
            $s->row(['إجمالي', '₪10.00'], 'bold');
        });

        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');

        $this->assertStringContainsString('<c r="A1" s="1" t="inlineStr">', $xml);
        $this->assertStringContainsString('<c r="A2" s="2" t="inlineStr">', $xml);
        $this->assertStringContainsString('<c r="B2" s="4"><v>10</v></c>', $xml);
    }

    public function test_special_characters_are_escaped_and_control_chars_removed(): void
    {
        $zip = $this->build(function (XlsxWriter $x) {
            $x->sheet('S')->row(["a<b>&\"c'" . "\x01\x02", 'ملاحظة']);
        });

        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');

        libxml_use_internal_errors(true);
        $this->assertNotFalse(simplexml_load_string($xml));
        $this->assertStringContainsString('a&lt;b&gt;&amp;&quot;c&apos;', $xml);
        $this->assertStringNotContainsString("\x01", $xml);
    }

    public function test_sheet_names_are_sanitized_and_unique(): void
    {
        $zip = $this->build(function (XlsxWriter $x) {
            $x->sheet('a/b:c*d?[e]');
            $x->sheet('تقرير');
            $x->sheet('تقرير');
            $x->sheet(str_repeat('س', 50));
        });

        $workbook = $zip->getFromName('xl/workbook.xml');

        $this->assertStringContainsString('name="abcde"', $workbook);
        $this->assertStringContainsString('name="تقرير"', $workbook);
        $this->assertStringContainsString('name="تقرير 2"', $workbook);
        $this->assertStringContainsString('name="' . str_repeat('س', 28) . '"', $workbook);   // حد 31 حرفاً
    }

    public function test_column_letters_beyond_z(): void
    {
        $zip = $this->build(function (XlsxWriter $x) {
            $x->sheet('S')->row(array_fill(0, 28, 'v'));
        });

        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');

        $this->assertStringContainsString('r="Z1"', $xml);
        $this->assertStringContainsString('r="AA1"', $xml);
        $this->assertStringContainsString('r="AB1"', $xml);
    }
}
