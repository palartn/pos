<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * توليد باركود بصيغة SVG بلا مكتبات خارجية:
 *  - EAN-13 (وUPC-A بـ 12 رقماً) إن كان الرقم صالحاً برقم تحقق صحيح
 *  - وإلا Code 128 (النوع C للأرقام الزوجية الطول، وB للنصوص الإنجليزية)
 */
class Barcode
{
    /** أنماط Code 128: 0-105 رموز، 106 إيقاف. كل رقم = عرض عنصر (شريط ثم فراغ بالتناوب) */
    public const C128 = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    public const EAN_L = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011'];
    public const EAN_G = ['0100111', '0110011', '0011011', '0100001', '0011101', '0111001', '0000101', '0010001', '0001001', '0010111'];
    public const EAN_R = ['1110010', '1100110', '1101100', '1000010', '1011100', '1001110', '1010000', '1000100', '1001000', '1110100'];
    public const EAN_PARITY = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'];

    public static function ean13CheckDigit(string $digits12): int
    {
        $sum = 0;

        foreach (str_split($digits12) as $i => $d) {
            $sum += (int) $d * ($i % 2 === 0 ? 1 : 3);
        }

        return (10 - $sum % 10) % 10;
    }

    public static function isEan13(string $code): bool
    {
        return preg_match('/^\d{13}$/', $code) === 1
            && self::ean13CheckDigit(substr($code, 0, 12)) === (int) $code[12];
    }

    /** @return array{type:string,modules:string,text:string} سلسلة وحدات 1 = شريط، 0 = فراغ */
    public static function encode(string $code): array
    {
        $code = trim($code);

        if ($code === '') {
            throw new InvalidArgumentException('باركود فارغ');
        }

        if (self::isEan13($code)) {
            return ['type' => 'EAN-13', 'modules' => self::ean13Modules($code), 'text' => $code];
        }

        if (preg_match('/^\d{12}$/', $code) === 1 && self::isEan13('0' . $code)) {
            return ['type' => 'UPC-A', 'modules' => self::ean13Modules('0' . $code), 'text' => $code];
        }

        return ['type' => 'Code128', 'modules' => self::code128Modules($code), 'text' => $code];
    }

    private static function ean13Modules(string $code): string
    {
        $parity = self::EAN_PARITY[(int) $code[0]];
        $m = '101';

        for ($i = 1; $i <= 6; $i++) {
            $d = (int) $code[$i];
            $m .= $parity[$i - 1] === 'L' ? self::EAN_L[$d] : self::EAN_G[$d];
        }

        $m .= '01010';

        for ($i = 7; $i <= 12; $i++) {
            $m .= self::EAN_R[(int) $code[$i]];
        }

        return $m . '101';
    }

    /** @return int[] قيم الرموز بما فيها البداية ورقم التحقق والإيقاف */
    public static function code128Values(string $code): array
    {
        if (preg_match('/^\d{4,}$/', $code) === 1 && strlen($code) % 2 === 0) {
            $values = [105];                                       // Start C
            foreach (str_split($code, 2) as $pair) {
                $values[] = (int) $pair;
            }
        } else {
            $values = [104];                                       // Start B
            foreach (str_split($code) as $ch) {
                $o = ord($ch);

                if ($o < 32 || $o > 126) {
                    throw new InvalidArgumentException('الباركود يحتوي رموزاً غير مدعومة');
                }

                $values[] = $o - 32;
            }
        }

        $sum = $values[0];

        foreach (array_slice($values, 1) as $i => $v) {
            $sum += ($i + 1) * $v;
        }

        $values[] = $sum % 103;
        $values[] = 106;

        return $values;
    }

    private static function code128Modules(string $code): string
    {
        $m = '';

        foreach (self::code128Values($code) as $v) {
            foreach (str_split(self::C128[$v]) as $i => $w) {
                $m .= str_repeat($i % 2 === 0 ? '1' : '0', (int) $w);
            }
        }

        return $m;
    }

    /** SVG يملأ الحاوية (يُحدَّد حجمه بالتنسيق) */
    public static function svg(string $modules, int $quiet = 10): string
    {
        $width = strlen($modules) + 2 * $quiet;
        $rects = '';

        if (preg_match_all('/1+/', $modules, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [$run, $pos]) {
                $rects .= '<rect x="' . ($quiet + $pos) . '" y="0" width="' . strlen($run) . '" height="50"/>';
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $width . ' 50" preserveAspectRatio="none" '
            . 'shape-rendering="crispEdges" style="display:block;width:100%;height:100%"><g fill="#000">' . $rects . '</g></svg>';
    }

    /** @return array{svg:string,text:string,type:string} */
    public static function render(string $code): array
    {
        $e = self::encode($code);

        return ['svg' => self::svg($e['modules']), 'text' => $e['text'], 'type' => $e['type']];
    }
}
