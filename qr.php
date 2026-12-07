<?php
/**
 * Minimális QR-kód készítő (bájt mód, M hibajavítás, 1–10. verzió) – a szedéslista QR-kódjához.
 * qr_matrix("https://…") → bool[sor][oszlop]
 */
function qr_gf_mul(int $x, int $y): int {
    $z = 0;
    for ($i = 7; $i >= 0; $i--) { $z = ($z << 1) ^ (($z >> 7) * 0x11D); $z ^= (($y >> $i) & 1) * $x; }
    return $z & 0xFF;
}
function qr_rs_divisor(int $deg): array {
    $r = array_fill(0, $deg, 0); $r[$deg - 1] = 1; $root = 1;
    for ($i = 0; $i < $deg; $i++) {
        for ($j = 0; $j < $deg; $j++) { $r[$j] = qr_gf_mul($r[$j], $root); if ($j + 1 < $deg) $r[$j] ^= $r[$j + 1]; }
        $root = qr_gf_mul($root, 0x02);
    }
    return $r;
}
function qr_rs_rem(array $data, array $div): array {
    $res = array_fill(0, count($div), 0);
    foreach ($data as $b) {
        $f = $b ^ array_shift($res); $res[] = 0;
        foreach ($div as $i => $c) $res[$i] ^= qr_gf_mul($c, $f);
    }
    return $res;
}
function qr_matrix(string $text): array {
    // verzió => [ec/blokk, [blokkok adat-hossza…]] (M szint)
    $T = [1 => [10, [16]], 2 => [16, [28]], 3 => [26, [44]], 4 => [18, [32, 32]], 5 => [24, [43, 43]], 6 => [16, [27, 27, 27, 27]],
          7 => [18, [31, 31, 31, 31]], 8 => [22, [38, 38, 39, 39]], 9 => [22, [36, 36, 36, 37, 37]], 10 => [26, [43, 43, 43, 43, 44]]];
    $AL = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50]];
    $bytes = array_values(unpack('C*', $text) ?: []);
    $ver = 0;
    foreach ($T as $v => [$ec, $blocks]) { $cap = array_sum($blocks) * 8; $need = 4 + ($v < 10 ? 8 : 16) + count($bytes) * 8; if ($need <= $cap) { $ver = $v; break; } }
    if (!$ver) throw new RuntimeException('QR: túl hosszú szöveg');
    [$ecLen, $blocks] = $T[$ver]; $cap = array_sum($blocks);
    // bitfolyam
    $bits = '0100' . str_pad(decbin(count($bytes)), $ver < 10 ? 8 : 16, '0', STR_PAD_LEFT);
    foreach ($bytes as $b) $bits .= str_pad(decbin($b), 8, '0', STR_PAD_LEFT);
    $bits .= str_repeat('0', min(4, $cap * 8 - strlen($bits)));
    $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
    $data = []; foreach (str_split($bits, 8) as $c) $data[] = bindec($c);
    for ($p = 0; count($data) < $cap; $p ^= 1) $data[] = $p ? 0x11 : 0xEC;
    // blokkok + hibajavítás, összefésülés
    $div = qr_rs_divisor($ecLen); $db = []; $eb = []; $o = 0;
    foreach ($blocks as $n) { $d = array_slice($data, $o, $n); $o += $n; $db[] = $d; $eb[] = qr_rs_rem($d, $div); }
    $all = [];
    for ($i = 0; $i < max($blocks); $i++) foreach ($db as $d) if (isset($d[$i])) $all[] = $d[$i];
    for ($i = 0; $i < $ecLen; $i++) foreach ($eb as $e) $all[] = $e[$i];
    // mátrix
    $size = $ver * 4 + 17;
    $M = array_fill(0, $size, array_fill(0, $size, false));
    $F = array_fill(0, $size, array_fill(0, $size, false));
    $set = function (int $x, int $y, bool $v) use (&$M, &$F) { $M[$y][$x] = $v; $F[$y][$x] = true; };
    for ($i = 0; $i < $size; $i++) { $set(6, $i, $i % 2 === 0); $set($i, 6, $i % 2 === 0); }
    foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy])
        for ($dy = -4; $dy <= 4; $dy++) for ($dx = -4; $dx <= 4; $dx++) {
            $x = $cx + $dx; $y = $cy + $dy; if ($x < 0 || $y < 0 || $x >= $size || $y >= $size) continue;
            $d = max(abs($dx), abs($dy)); $set($x, $y, $d !== 2 && $d !== 4);
        }
    $al = $AL[$ver]; $na = count($al);
    for ($i = 0; $i < $na; $i++) for ($j = 0; $j < $na; $j++) {
        if (($i === 0 && $j === 0) || ($i === 0 && $j === $na - 1) || ($i === $na - 1 && $j === 0)) continue;
        for ($dy = -2; $dy <= 2; $dy++) for ($dx = -2; $dx <= 2; $dx++) $set($al[$i] + $dx, $al[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
    }
    $drawFormat = function (int $mask) use ($set, $size) {
        $d = (0 << 3) | $mask; $r = $d;                         // M szint = 00
        for ($i = 0; $i < 10; $i++) $r = ($r << 1) ^ (($r >> 9) * 0x537);
        $b = (($d << 10) | $r) ^ 0x5412;
        $g = fn($i) => (($b >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) $set(8, $i, $g($i));
        $set(8, 7, $g(6)); $set(8, 8, $g(7)); $set(7, 8, $g(8));
        for ($i = 9; $i < 15; $i++) $set(14 - $i, 8, $g($i));
        for ($i = 0; $i < 8; $i++) $set($size - 1 - $i, 8, $g($i));
        for ($i = 8; $i < 15; $i++) $set(8, $size - 15 + $i, $g($i));
        $set(8, $size - 8, true);
    };
    $drawFormat(0);
    if ($ver >= 7) {
        $r = $ver; for ($i = 0; $i < 12; $i++) $r = ($r << 1) ^ (($r >> 11) * 0x1F25);
        $b = ($ver << 12) | $r;
        for ($i = 0; $i < 18; $i++) { $bit = (($b >> $i) & 1) === 1; $a = $size - 11 + $i % 3; $c = intdiv($i, 3); $set($a, $c, $bit); $set($c, $a, $bit); }
    }
    // adatbitek kígyóvonalban
    $i = 0; $n = count($all) * 8;
    for ($right = $size - 1; $right >= 1; $right -= 2) {
        if ($right === 6) $right = 5;
        for ($vert = 0; $vert < $size; $vert++) for ($j = 0; $j < 2; $j++) {
            $x = $right - $j; $up = (($right + 1) & 2) === 0; $y = $up ? $size - 1 - $vert : $vert;
            if (!$F[$y][$x] && $i < $n) { $M[$y][$x] = (($all[$i >> 3] >> (7 - ($i & 7))) & 1) === 1; $i++; }
        }
    }
    // maszk választása (egyszerűsített büntetőpontok)
    $best = null; $bestScore = PHP_INT_MAX; $base = $M;
    for ($mask = 0; $mask < 8; $mask++) {
        $M = $base;
        for ($y = 0; $y < $size; $y++) for ($x = 0; $x < $size; $x++) {
            if ($F[$y][$x]) continue;
            switch ($mask) {
                case 0: $inv = ($x + $y) % 2 === 0; break;
                case 1: $inv = $y % 2 === 0; break;
                case 2: $inv = $x % 3 === 0; break;
                case 3: $inv = ($x + $y) % 3 === 0; break;
                case 4: $inv = (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0; break;
                case 5: $inv = ($x * $y % 2 + $x * $y % 3) === 0; break;
                case 6: $inv = ($x * $y % 2 + $x * $y % 3) % 2 === 0; break;
                default: $inv = (($x + $y) % 2 + $x * $y % 3) % 2 === 0;
            }
            if ($inv) $M[$y][$x] = !$M[$y][$x];
        }
        $drawFormat($mask);
        $score = 0; $dark = 0;
        for ($y = 0; $y < $size; $y++) {
            $runH = 1; $runV = 1;
            for ($x = 0; $x < $size; $x++) {
                if ($M[$y][$x]) $dark++;
                if ($x > 0) {
                    if ($M[$y][$x] === $M[$y][$x - 1]) { $runH++; if ($runH === 5) $score += 3; elseif ($runH > 5) $score++; } else $runH = 1;
                    if ($M[$x][$y] === $M[$x - 1][$y]) { $runV++; if ($runV === 5) $score += 3; elseif ($runV > 5) $score++; } else $runV = 1;
                }
                if ($x > 0 && $y > 0 && $M[$y][$x] === $M[$y - 1][$x] && $M[$y][$x] === $M[$y][$x - 1] && $M[$y][$x] === $M[$y - 1][$x - 1]) $score += 3;
            }
        }
        $score += intdiv(abs($dark * 20 - $size * $size * 10), $size * $size) * 10;
        if ($score < $bestScore) { $bestScore = $score; $best = $M; }
    }
    return $best;
}
