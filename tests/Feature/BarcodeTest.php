<?php

namespace Tests\Feature;

use App\Support\Barcode;
use InvalidArgumentException;
use Tests\TestCase;

class BarcodeTest extends TestCase
{
    /** يفكّ وحدات Code 128 إلى قيم الرموز */
    private function decode128(string $m): array
    {
        $map = [];

        foreach (Barcode::C128 as $value => $pattern) {
            $s = '';

            foreach (str_split($pattern) as $i => $w) {
                $s .= str_repeat($i % 2 === 0 ? '1' : '0', (int) $w);
            }

            $map[$s] = $value;
        }

        $values = [];
        $pos = 0;

        while ($pos < strlen($m)) {
            if (($map[substr($m, $pos, 13)] ?? null) === 106) {
                $values[] = 106;
                $pos += 13;
                break;
            }

            $chunk = substr($m, $pos, 11);
            $this->assertArrayHasKey($chunk, $map, "نمط غير معروف عند الموضع {$pos}");
            $values[] = $map[$chunk];
            $pos += 11;
        }

        $this->assertSame(strlen($m), $pos, 'بقيت وحدات بعد رمز الإيقاف');

        return $values;
    }

    public function test_ean13_check_digit_validation(): void
    {
        $this->assertTrue(Barcode::isEan13('4006381333931'));
        $this->assertFalse(Barcode::isEan13('4006381333932'));
        $this->assertFalse(Barcode::isEan13('123'));
        $this->assertFalse(Barcode::isEan13('40063813339ab'));
    }

    public function test_ean13_structure_and_digits_round_trip(): void
    {
        $e = Barcode::encode('4006381333931');
        $m = $e['modules'];

        $this->assertSame('EAN-13', $e['type']);
        $this->assertSame(95, strlen($m));
        $this->assertSame('101', substr($m, 0, 3));
        $this->assertSame('01010', substr($m, 45, 5));
        $this->assertSame('101', substr($m, 92, 3));

        $digits = '';
        $parity = '';

        for ($i = 0; $i < 6; $i++) {
            $chunk = substr($m, 3 + 7 * $i, 7);

            if (($d = array_search($chunk, Barcode::EAN_L, true)) !== false) {
                $parity .= 'L';
            } else {
                $d = array_search($chunk, Barcode::EAN_G, true);
                $this->assertNotFalse($d);
                $parity .= 'G';
            }

            $digits .= $d;
        }

        $first = array_search($parity, Barcode::EAN_PARITY, true);

        for ($i = 0; $i < 6; $i++) {
            $d = array_search(substr($m, 50 + 7 * $i, 7), Barcode::EAN_R, true);
            $this->assertNotFalse($d);
            $digits .= $d;
        }

        $this->assertSame('4006381333931', $first . $digits);
    }

    public function test_upc_a_is_encoded_as_ean13_with_leading_zero(): void
    {
        $upc = Barcode::encode('036000291452');

        $this->assertSame('UPC-A', $upc['type']);
        $this->assertSame(Barcode::encode('0036000291452')['modules'], $upc['modules']);
    }

    public function test_code128_subset_b_values_and_checksum(): void
    {
        $e = Barcode::encode('ABC123');
        $values = $this->decode128($e['modules']);

        $this->assertSame('Code128', $e['type']);
        $this->assertSame(11 * (1 + 6 + 1) + 13, strlen($e['modules']));
        $this->assertSame(104, $values[0]);
        $this->assertSame(array_map(fn ($c) => ord($c) - 32, str_split('ABC123')), array_slice($values, 1, 6));

        $sum = 104;

        foreach (array_slice($values, 1, 6) as $i => $v) {
            $sum += ($i + 1) * $v;
        }

        $this->assertSame($sum % 103, $values[7]);
        $this->assertSame(106, $values[8]);
    }

    public function test_code128_subset_c_for_even_length_digits(): void
    {
        $e = Barcode::encode('12345678');       // EAN-8 وغيرها تُرمَّز Code 128 C
        $values = $this->decode128($e['modules']);

        $this->assertSame([105, 12, 34, 56, 78], array_slice($values, 0, 5));
        $this->assertSame(11 * (1 + 4 + 1) + 13, strlen($e['modules']));
    }

    public function test_unsupported_or_empty_codes_are_rejected(): void
    {
        foreach (['منتج', '', '   '] as $bad) {
            try {
                Barcode::encode($bad);
                $this->fail('كان يجب رفض الباركود: ' . $bad);
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_svg_contains_one_rect_per_bar_run(): void
    {
        $m = Barcode::encode('4006381333931')['modules'];
        $svg = Barcode::svg($m);

        $this->assertStringContainsString('viewBox="0 0 115 50"', $svg);     // 95 + 2×10 هامش
        $this->assertSame(preg_match_all('/1+/', $m), substr_count($svg, '<rect '));
    }
}
