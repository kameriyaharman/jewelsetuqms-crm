<?php
/* =============================================================================
 * Small PNG charts for PDFs (Dompdf cannot run JS). Drawn with GD at 3× and
 * scaled down for smooth edges. Every function returns a data: URI or null
 * when GD / FreeType is not available (the PDF then falls back to tables).
 * ========================================================================== */

const CH_S = 3; // supersampling factor
const CH_TEAL = [15, 118, 110], CH_RED = [220, 82, 82], CH_GOLD = [201, 162, 75], CH_INK = [29, 43, 51], CH_MUTED = [120, 130, 138], CH_GRID = [228, 232, 236];

function ch_ok(): bool { return function_exists('imagecreatetruecolor') && function_exists('imagettftext') && is_file(ch_font()); }
function ch_font(bool $bold = false): string { return ROOT . '/lib/dompdf/vendor/dompdf/dompdf/lib/fonts/DejaVuSans' . ($bold ? '-Bold' : '') . '.ttf'; }
function ch_new(int $w, int $h) { $im = imagecreatetruecolor($w * CH_S, $h * CH_S); imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255)); imagesetthickness($im, CH_S); return $im; }
function ch_c($im, array $rgb, int $alpha = 0) { return imagecolorallocatealpha($im, $rgb[0], $rgb[1], $rgb[2], $alpha); }
function ch_text($im, string $t, float $x, float $y, float $size, array $rgb, string $align = 'left', bool $bold = false, float $angle = 0): void {
    $s = $size * CH_S; $f = ch_font($bold); $b = imagettfbbox($s, $angle, $f, $t); $w = abs($b[2] - $b[0]);
    $X = $x * CH_S - ($align === 'center' ? $w / 2 : ($align === 'right' ? $w : 0));
    imagettftext($im, $s, $angle, (int)$X, (int)($y * CH_S), ch_c($im, $rgb), $f, $t);
}
function ch_out($im, int $w, int $h): string {
    $o = imagecreatetruecolor($w * 2, $h * 2); imagecopyresampled($o, $im, 0, 0, 0, 0, $w * 2, $h * 2, $w * CH_S, $h * CH_S);
    ob_start(); imagepng($o, null, 6); $png = ob_get_clean(); imagedestroy($im); imagedestroy($o);
    return 'data:image/png;base64,' . base64_encode($png);
}
function ch_short(string $t, int $n): string { return mb_strlen($t) > $n ? mb_substr($t, 0, $n - 1) . '…' : $t; }

/** Line chart: two % series (FPY, rejection) over buckets. */
function chart_lines(array $labels, array $series, int $w = 520, int $h = 230): ?string {
    if (!ch_ok() || !$labels) return null;
    $im = ch_new($w, $h); $L = 40; $R = 26; $T = 30; $B = 34; $pw = $w - $L - $R; $ph = $h - $T - $B; $S = CH_S;
    for ($g = 0; $g <= 5; $g++) { $y = $T + $ph - $ph * $g / 5; imageline($im, $L * $S, (int)($y * $S), ($L + $pw) * $S, (int)($y * $S), ch_c($im, CH_GRID)); ch_text($im, ($g * 20) . '%', $L - 5, $y + 3, 7, CH_MUTED, 'right'); }
    $n = count($labels); $step = $n > 1 ? $pw / ($n - 1) : 0; $every = max(1, (int)ceil($n / 10));
    foreach ($labels as $k => $l) if ($k % $every === 0 || $k === $n - 1) ch_text($im, ch_short($l, 9), $L + ($n > 1 ? $k * $step : $pw / 2), $T + $ph + 15, 7, CH_MUTED, 'center');
    $lx = $L + 4;
    foreach ($series as $s) {
        $c = ch_c($im, $s['color']); $pts = [];
        foreach ($s['values'] as $k => $v) $pts[] = [($L + ($n > 1 ? $k * $step : $pw / 2)) * $S, ($T + $ph - $ph * max(0, min(100, (float)$v)) / 100) * $S];
        imagesetthickness($im, (int)(2.2 * $S));
        for ($k = 1; $k < count($pts); $k++) imageline($im, (int)$pts[$k - 1][0], (int)$pts[$k - 1][1], (int)$pts[$k][0], (int)$pts[$k][1], $c);
        foreach ($pts as $p) { imagefilledellipse($im, (int)$p[0], (int)$p[1], 7 * $S, 7 * $S, $c); imagefilledellipse($im, (int)$p[0], (int)$p[1], 3 * $S, 3 * $S, ch_c($im, [255, 255, 255])); }
        $last = end($s['values']); if ($pts) ch_text($im, number_format((float)$last, 1) . '%', min($w - 4, end($pts)[0] / $S + 2), end($pts)[1] / $S - 6, 7.5, $s['color'], 'right', true);
        imagesetthickness($im, $S);
        imagefilledrectangle($im, (int)($lx * $S), 9 * $S, (int)(($lx + 10) * $S), 17 * $S, $c); ch_text($im, $s['name'], $lx + 14, 17, 8, CH_INK); $lx += 24 + mb_strlen($s['name']) * 6;
    }
    return ch_out($im, $w, $h);
}

/** Horizontal bars (defect pareto). $rows = [[label, value], …] */
function chart_hbars(array $rows, int $w = 520, int $h = 230): ?string {
    if (!ch_ok() || !$rows) return null;
    $im = ch_new($w, $h); $L = 185; $R = 34; $T = 12; $S = CH_S; $max = max(1, max(array_column($rows, 1)));
    $bh = min(26, ($h - $T - 10) / count($rows)); $gap = $bh * 0.28;
    foreach ($rows as $k => [$label, $v]) {
        $y = $T + $k * $bh; $bw = ($w - $L - $R) * $v / $max;
        ch_text($im, ch_short((string)$label, 33), $L - 6, $y + $bh / 2 + 3, 7.5, CH_INK, 'right');
        imagefilledrectangle($im, $L * $S, (int)(($y + $gap / 2) * $S), (int)(($L + max(2, $bw)) * $S), (int)(($y + $bh - $gap / 2) * $S), ch_c($im, $k === 0 ? [176, 132, 40] : CH_GOLD));
        ch_text($im, (string)$v, $L + $bw + 5, $y + $bh / 2 + 3, 8, CH_INK, 'left', true);
    }
    return ch_out($im, $w, $h);
}

/** Stacked columns per vendor: accepted (teal) + rejected/repair (red), rejection % badge on top. */
function chart_stack(array $rows, int $w = 520, int $h = 230): ?string {
    if (!ch_ok() || !$rows) return null;
    $im = ch_new($w, $h); $L = 40; $R = 10; $T = 30; $B = 34; $pw = $w - $L - $R; $ph = $h - $T - $B; $S = CH_S;
    $max = max(1, max(array_map(fn($r) => $r['acc'] + $r['rej'], $rows))); $mag = 10 ** floor(log10($max)); $top = ceil($max / $mag) * $mag;
    for ($g = 0; $g <= 4; $g++) { $y = $T + $ph - $ph * $g / 4; imageline($im, $L * $S, (int)($y * $S), ($L + $pw) * $S, (int)($y * $S), ch_c($im, CH_GRID)); ch_text($im, num((int)($top * $g / 4)), $L - 5, $y + 3, 7, CH_MUTED, 'right'); }
    $n = count($rows); $slot = $pw / $n; $bw = min(70, $slot * 0.6);
    foreach ($rows as $k => $r) {
        $x = $L + $slot * $k + ($slot - $bw) / 2; $ha = $ph * $r['acc'] / $top; $hr = $ph * $r['rej'] / $top; $y0 = $T + $ph;
        imagefilledrectangle($im, (int)($x * $S), (int)(($y0 - $ha) * $S), (int)(($x + $bw) * $S), (int)($y0 * $S), ch_c($im, CH_TEAL));
        if ($hr > 0) imagefilledrectangle($im, (int)($x * $S), (int)(($y0 - $ha - $hr) * $S), (int)(($x + $bw) * $S), (int)(($y0 - $ha) * $S), ch_c($im, CH_RED));
        if ($ha > 14) ch_text($im, num($r['acc']), $x + $bw / 2, $y0 - $ha / 2 + 3, 7.5, [255, 255, 255], 'center', true);
        ch_text($im, number_format($r['rate'], 1) . '%', $x + $bw / 2, $y0 - $ha - $hr - 4, 7.5, $r['rate'] > 5 ? [176, 48, 63] : CH_INK, 'center', true);
        ch_text($im, ch_short(mb_strtoupper($r['name']), max(6, (int)($slot / 6))), $x + $bw / 2, $y0 + 15, 7, CH_INK, 'center');
    }
    imagefilledrectangle($im, (int)(($L + 4) * $S), 9 * $S, (int)(($L + 14) * $S), 17 * $S, ch_c($im, CH_TEAL)); ch_text($im, 'Accepted', $L + 18, 17, 8, CH_INK);
    imagefilledrectangle($im, (int)(($L + 80) * $S), 9 * $S, (int)(($L + 90) * $S), 17 * $S, ch_c($im, CH_RED)); ch_text($im, 'Rejected / repair', $L + 94, 17, 8, CH_INK);
    return ch_out($im, $w, $h);
}

/** Donut: [[label, value, rgb], …] with % labels in a legend. */
function chart_donut(array $parts, int $w = 520, int $h = 230): ?string {
    $tot = array_sum(array_column($parts, 1)); if (!ch_ok() || $tot <= 0) return null;
    $im = ch_new($w, $h); $S = CH_S; $cx = 130; $cy = $h / 2; $r = min(95, $h / 2 - 12); $a = -90.0;
    foreach ($parts as [$l, $v, $c]) { if ($v <= 0) continue; $sw = 360 * $v / $tot; imagefilledarc($im, $cx * $S, (int)($cy * $S), (int)(2 * $r * $S), (int)(2 * $r * $S), (int)round($a), (int)round($a + max(1, $sw)), ch_c($im, $c), IMG_ARC_PIE); $a += $sw; }
    imagefilledellipse($im, $cx * $S, (int)($cy * $S), (int)(1.2 * $r * $S), (int)(1.2 * $r * $S), ch_c($im, [255, 255, 255]));
    ch_text($im, number_format($parts[0][1] * 100 / $tot, 1) . '%', $cx, $cy + 2, 13, CH_INK, 'center', true); ch_text($im, mb_strtolower($parts[0][0]), $cx, $cy + 16, 7, CH_MUTED, 'center');
    $y = $cy - count($parts) * 18 + 10;
    foreach ($parts as [$l, $v, $c]) {
        imagefilledrectangle($im, 270 * $S, (int)(($y - 9) * $S), 282 * $S, (int)(($y + 1) * $S), ch_c($im, $c));
        ch_text($im, $l, 290, $y, 9, CH_INK, 'left', true); ch_text($im, num($v) . ' pcs · ' . number_format($v * 100 / $tot, 2) . '%', 290, $y + 13, 8, CH_MUTED); $y += 36;
    }
    return ch_out($im, $w, $h);
}
