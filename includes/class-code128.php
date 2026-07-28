<?php
/**
 * Minimal, dependency-free CODE-128 (Code Set B) barcode generator.
 *
 * Renders a scalable SVG string — no external libraries, no temp files, no
 * network calls. Code Set B covers all printable ASCII (32-126), which is
 * everything TCC SKUs and order numbers use (digits, letters, hyphens).
 */

namespace TCC\LabelPrinter;

if (!defined('ABSPATH')) {
    exit;
}

class Code128
{
    /**
     * The 107 CODE-128 symbol patterns (indexes 0-106). Each string is a run of
     * element widths, alternating bar/space starting with a bar. Index 104 is
     * Start-B, 106 is the Stop symbol (7 elements incl. the terminating bar).
     *
     * @var string[]
     */
    private static $patterns = array(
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
    );

    /**
     * Build an SVG barcode for the given data.
     *
     * The SVG uses a module-unit viewBox with preserveAspectRatio="none" so it
     * can be stretched to any label width via CSS without distorting the
     * relative bar widths.
     *
     * @param string $data      Text to encode (printable ASCII).
     * @param float  $barHeight Height of the bars in the viewBox's own units.
     * @return string SVG markup.
     */
    public static function svg($data, $barHeight = 100.0)
    {
        // Restrict to Code-B printable ASCII; drop anything else.
        $data = preg_replace('/[^\x20-\x7E]/', '', (string) $data);
        if ($data === '') {
            $data = ' ';
        }

        $codes = array(104); // Start Code B
        $checksum = 104;     // start value has weight 1
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $value = ord($data[$i]) - 32;
            $codes[] = $value;
            $checksum += $value * ($i + 1);
        }
        $codes[] = $checksum % 103; // check symbol
        $codes[] = 106;             // Stop

        $quiet = 10; // quiet zone in modules on each side
        $x = $quiet;
        $total = $quiet;
        $rects = '';

        foreach ($codes as $code) {
            $pattern = self::$patterns[$code];
            $isBar = true;
            $plen = strlen($pattern);
            for ($j = 0; $j < $plen; $j++) {
                $w = (int) $pattern[$j];
                if ($isBar) {
                    $rects .= '<rect x="' . $x . '" y="0" width="' . $w . '" height="' . $barHeight . '"/>';
                }
                $x += $w;
                $total += $w;
                $isBar = !$isBar;
            }
        }
        $total += $quiet;

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $total . ' ' . $barHeight . '" '
            . 'preserveAspectRatio="none" shape-rendering="crispEdges" fill="#000000">' . $rects . '</svg>';
    }
}
