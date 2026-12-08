<?php
/**
 * Nagybani Gastro – szedéslista PDF (tollal pipálható) és kiküldése az info@ címre.
 * Minden tételnél: Kiszedve · Hiány · Pótolva · Ellenőrizve rublika + "Mért / küldött ___ kg".
 * Hiány = a tétel hiányzik, a rendelés addig nem rakodható, amíg pótolva nincs.
 * A végén: kiküldött rekeszek és ládák száma, Rakodható rublika. A QR-kód a digitális szedést nyitja.
 */
require_once __DIR__ . '/mail-lib.php';
require_once __DIR__ . '/qr.php';
defined('FPDF_FONTPATH') || define('FPDF_FONTPATH', __DIR__ . '/lib/font/');
require_once __DIR__ . '/lib/font/unifont/ttfonts.php';
require_once __DIR__ . '/lib/tfpdf.php';

class NB_PDF extends tFPDF {
    public string $footL = '';
    function hex(string $h): array { $h = ltrim($h, '#'); return [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))]; }
    function fill(string $h): void { [$r, $g, $b] = $this->hex($h); $this->SetFillColor($r, $g, $b); }
    function draw(string $h): void { [$r, $g, $b] = $this->hex($h); $this->SetDrawColor($r, $g, $b); }
    function ink(string $h): void { [$r, $g, $b] = $this->hex($h); $this->SetTextColor($r, $g, $b); }
    function RRect(float $x, float $y, float $w, float $h, float $r, string $style = ''): void {
        $k = $this->k; $hp = $this->h; $op = $style === 'F' ? 'f' : (($style === 'FD' || $style === 'DF') ? 'B' : 'S');
        $r = min($r, $w / 2, $h / 2); $MyArc = 4 / 3 * (sqrt(2) - 1);
        $this->_out(sprintf('%.2F %.2F m', ($x + $r) * $k, ($hp - $y) * $k));
        $xc = $x + $w - $r; $yc = $y + $r;
        $this->_out(sprintf('%.2F %.2F l', $xc * $k, ($hp - $y) * $k));
        $this->arc($xc + $r * $MyArc, $yc - $r, $xc + $r, $yc - $r * $MyArc, $xc + $r, $yc);
        $xc = $x + $w - $r; $yc = $y + $h - $r;
        $this->_out(sprintf('%.2F %.2F l', ($x + $w) * $k, ($hp - $yc) * $k));
        $this->arc($xc + $r, $yc + $r * $MyArc, $xc + $r * $MyArc, $yc + $r, $xc, $yc + $r);
        $xc = $x + $r; $yc = $y + $h - $r;
        $this->_out(sprintf('%.2F %.2F l', $xc * $k, ($hp - ($y + $h)) * $k));
        $this->arc($xc - $r * $MyArc, $yc + $r, $xc - $r, $yc + $r * $MyArc, $xc - $r, $yc);
        $xc = $x + $r; $yc = $y + $r;
        $this->_out(sprintf('%.2F %.2F l', $x * $k, ($hp - $yc) * $k));
        $this->arc($xc - $r, $yc - $r * $MyArc, $xc - $r * $MyArc, $yc - $r, $xc, $yc - $r);
        $this->_out($op);
    }
    private function arc($x1, $y1, $x2, $y2, $x3, $y3): void {
        $h = $this->h;
        $this->_out(sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', $x1 * $this->k, ($h - $y1) * $this->k, $x2 * $this->k, ($h - $y2) * $this->k, $x3 * $this->k, ($h - $y3) * $this->k));
    }
    function Footer(): void {
        $this->SetY(-11); $this->SetFont('manrope', '', 7.5); $this->ink('#7a8473');
        $this->Cell(0, 5, $this->footL, 0, 0, 'L');
        $this->Cell(0, 5, $this->PageNo() . ' / {nb}. oldal', 0, 0, 'R');
    }
    /** Pirula (lekerekített címke) – visszaadja a szélességét */
    function pill(float $x, float $y, string $t, string $bg, string $fg, float $size = 8.5, float $h = 6.2, bool $bold = true): float {
        $this->SetFont('manrope', $bold ? 'B' : '', $size);
        $w = $this->GetStringWidth($t) + 5.6;
        $this->fill($bg); $this->RRect($x, $y, $w, $h, $h / 2, 'F');
        $this->ink($fg); $this->SetXY($x, $y); $this->Cell($w, $h, $t, 0, 0, 'C');
        return $w;
    }
    function box(float $x, float $y, float $s = 5.2): void {
        $this->draw('#9aa892'); $this->SetLineWidth(.35); $this->fill('#ffffff'); $this->RRect($x, $y, $s, $s, 1.2, 'FD');
    }
}

/** Kategória- és termék-sorrend a katalógusból (a raktári útvonalhoz igazodva) */
function pl_order_index(): array {
    $f = __DIR__ . '/catalog.json';
    $c = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    $cats = []; $prods = [];
    foreach ((array)($c['products'] ?? []) as $i => $p) { $cats[$p['cat']] = $cats[$p['cat']] ?? count($cats); $prods[mb_strtolower($p['name'])] = $i; }
    return [$cats, $prods];
}

function pl_new(string $title): NB_PDF {
    $pdf = new NB_PDF('P', 'mm', 'A4');
    $pdf->AddFont('manrope', '', 'manrope.ttf', true);
    $pdf->AddFont('manrope', 'B', 'manropeb.ttf', true);
    $pdf->SetTitle($title, true); $pdf->SetAuthor('Nagybani Gastro', true);
    $pdf->SetMargins(12, 12, 12); $pdf->SetAutoPageBreak(false); $pdf->AliasNbPages();
    return $pdf;
}
function pl_build(array $o): string {
    $pdf = pl_new('Szedéslista ' . $o['orderNo']);
    pl_draw($pdf, $o);
    return $pdf->Output('S');
}
/** Egy nap összes szedéslistája egy PDF-ben, konyhánként új lapon */
function pl_build_many(array $orders, string $title): string {
    $pdf = pl_new($title);
    foreach ($orders as $o) pl_draw($pdf, $o);
    return $pdf->Output('S');
}
function pl_draw(NB_PDF $pdf, array $o): void {
    [$catIdx, $prodIdx] = pl_order_index();
    $items = array_values((array)$o['items']);
    usort($items, function ($a, $b) use ($catIdx, $prodIdx) {
        $ca = $catIdx[$a['category'] ?? ''] ?? 999; $cb = $catIdx[$b['category'] ?? ''] ?? 999;
        if ($ca !== $cb) return $ca <=> $cb;
        return ($prodIdx[mb_strtolower($a['product'] ?? $a['name'])] ?? 9999) <=> ($prodIdx[mb_strtolower($b['product'] ?? $b['name'])] ?? 9999);
    });
    $PAY = ['kártya' => 'Kártya', 'készpénz' => 'Készpénz', 'átutalás' => 'Átutalás'];
    $SRC = ['web' => 'Webes', 'email' => 'E-mail', 'photo' => 'Fotó', 'chat' => 'AI-csevegés', 'voice' => 'Szóban', 'admin' => 'Admin'];
    $W = 186; $X = 12;
    // oszlopok: termék | kért | kiszedve | hiány | pótolva | ellenőrizve | mért
    $cols = [['Termék', 66], ['Kért', 24], ['Kiszedve', 16], ['Hiány', 14], ['Pótolva', 15], ['Ellenőrizve', 19], ['Mért / küldött', 32]];

    $pdf->AddPage();
    $pdf->footL = 'Szedéslista · ' . $o['orderNo'] . ' · ' . $o['company'] . ' · ' . m_day($o['deliveryDate']);
    $page = 1;
    $bg = function () {};   // nyomtatásra: fehér lap (nincs festékpazarló háttér)
    $bg();
    // ---- Fejléc kártya ----
    $pdf->fill('#ffffff'); $pdf->draw('#e2e8dc'); $pdf->SetLineWidth(.3); $pdf->RRect($X, 12, $W, 50, 6, 'FD');
    $pdf->fill('#2f8a3c'); $pdf->RRect($X + 6, 12, 40, 1.6, .8, 'F');
    if (is_file(__DIR__ . '/logo-mail.png')) $pdf->Image(__DIR__ . '/logo-mail.png', $X + 6, 18, 14, 14);
    $pdf->SetXY($X + 23, 18.2); $pdf->SetFont('manrope', 'B', 9); $pdf->ink('#2f8a3c'); $pdf->Cell(80, 5, 'SZEDÉSLISTA · ' . $o['orderNo']);
    $pdf->SetXY($X + 23, 23.2); $pdf->SetFont('manrope', 'B', 21); $pdf->ink('#17210f');
    $name = $o['company']; while ($pdf->GetStringWidth($name) > 120 && mb_strlen($name) > 4) $name = mb_substr($name, 0, -2) . '…';
    $pdf->Cell(120, 10, $name);
    $y = 38; $x = $X + 6;
    $x += $pdf->pill($x, $y, 'Szállítás: ' . m_day($o['deliveryDate']), '#2f8a3c', '#ffffff', 9.5, 7.4) + 2;
    $x += !empty($o['hasKey'])
        ? $pdf->pill($x, $y, 'KULCS VAN – bármikor', '#d9412c', '#ffffff', 9.5, 7.4) + 2
        : $pdf->pill($x, $y, 'Érkezés: ' . $o['arriveFrom'] . '-tól', '#f5c22c', '#3d2e00', 9.5, 7.4) + 2;
    $x += $pdf->pill($x, $y, count($items) . ' tétel', '#e8f2e4', '#256f30', 9.5, 7.4) + 2;
    $y2 = 48; $x = $X + 6;
    if (!empty($o['payment'])) $x += $pdf->pill($x, $y2, 'Fizetés: ' . ($PAY[$o['payment']] ?? $o['payment']), '#f1f4ee', '#56614f', 8.5) + 2;
    $x += $pdf->pill($x, $y2, ($SRC[$o['source'] ?? 'web'] ?? 'Webes') . ' rendelés', '#f1f4ee', '#56614f', 8.5) + 2;
    $pdf->pill($x, $y2, 'Leadva: ' . date('m.d. H:i', strtotime($o['at'] ?? 'now')), '#f1f4ee', '#56614f', 8.5);
    // QR
    try {
        $url = m_site() . 'kezelo.html#szedes/' . $o['orderNo'];
        $m = qr_matrix($url); $n = count($m); $qs = 30; $mod = $qs / ($n + 2); $qx = $X + $W - $qs - 6; $qy = 16;
        $pdf->fill('#17210f');
        foreach ($m as $r => $row) foreach ($row as $c => $v) if ($v) $pdf->Rect($qx + ($c + 1) * $mod, $qy + ($r + 1) * $mod, $mod + .02, $mod + .02, 'F');
        $pdf->SetXY($qx - 4, $qy + $qs + .4); $pdf->SetFont('manrope', 'B', 7); $pdf->ink('#56614f'); $pdf->Cell($qs + 8, 4, 'Digitális szedés', 0, 0, 'C');
    } catch (Throwable $e) {}
    // jelmagyarázat
    $pdf->SetXY($X, 65); $pdf->SetFont('manrope', '', 8); $pdf->ink('#56614f');
    $pdf->MultiCell($W, 4, 'Pipáld ki tollal. Hiány: a tétel nincs meg – a rendelés addig nem mehet fel az autóra, amíg a hiány pótolva nincs. Mért / küldött: amit ténylegesen küldünk (ebből készül a számla).', 0, 'L');

    $head = function (float $y) use ($pdf, $cols, $X) {
        $pdf->fill('#17210f'); $pdf->RRect($X, $y, 186, 8, 3, 'F');
        $pdf->SetFont('manrope', 'B', 7.8); $pdf->ink('#ffffff'); $x = $X;
        foreach ($cols as $i => [$t, $w]) { $pdf->SetXY($x + ($i === 0 ? 3 : 0), $y); $pdf->Cell($w - ($i === 0 ? 3 : 0), 8, $t, 0, 0, $i === 0 ? 'L' : 'C'); $x += $w; }
        return $y + 10;
    };
    $y = $head(75);
    $lastCat = null; $zebra = false;
    $bottom = 297 - 16;
    foreach ($items as $idx => $it) {
        $cat = $it['category'] ?? 'Egyéb';
        $title = !empty($it['custom']) ? (string)$it['name'] : (string)($it['product'] ?? $it['name']);
        $sub = [];
        if ((string)($it['variant'] ?? '') !== '') $sub[] = $it['variant'];
        if (!empty($it['cleaned'])) $sub[] = 'tisztított';
        if (!empty($it['custom'])) $sub[] = 'nincs a listában';
        $note = trim((string)($it['note'] ?? ''));
        $rowH = 9.6 + ($sub ? 3.6 : 0) + ($note !== '' ? 3.8 : 0);
        $needCat = $cat !== $lastCat;
        if ($y + $rowH + ($needCat ? 7 : 0) > $bottom - 2) {
            $pdf->AddPage(); $bg(); $y = $head(14);
            $needCat = true;
        }
        if ($needCat) {
            $col = M_CAT_COLOR[$cat] ?? '#56614f';
            $pdf->fill($col); $pdf->RRect($X + 2, $y + 2, 2.6, 2.6, 1.3, 'F');
            $pdf->SetXY($X + 6.5, $y); $pdf->SetFont('manrope', 'B', 9); $pdf->ink('#56614f');
            $cnt = count(array_filter($items, fn($x) => ($x['category'] ?? 'Egyéb') === $cat));
            $pdf->Cell(120, 6.6, $cat . ' · ' . $cnt);
            $y += 7; $lastCat = $cat; $zebra = false;
        }
        $pdf->fill($zebra ? '#f3f6f0' : '#ffffff'); $pdf->draw('#e6ebe2'); $pdf->SetLineWidth(.2); $pdf->RRect($X, $y, $W, $rowH, 2.6, $zebra ? 'F' : 'FD'); $zebra = !$zebra;
        // termék
        $pdf->SetXY($X + 3, $y + 2.2); $pdf->SetFont('manrope', 'B', 10.5); $pdf->ink('#17210f');
        $t = $title; while ($pdf->GetStringWidth($t) > $cols[0][1] - 5 && mb_strlen($t) > 4) $t = mb_substr($t, 0, -2) . '…';
        $pdf->Cell($cols[0][1] - 4, 5.2, $t);
        $ly = $y + 7.4;
        if ($sub) { $pdf->SetXY($X + 3, $ly); $pdf->SetFont('manrope', '', 8.2); $pdf->ink('#56614f'); $pdf->Cell($cols[0][1] - 4, 3.6, implode(' · ', $sub)); $ly += 3.6; }
        if ($note !== '') {
            $pdf->SetXY($X + 3, $ly); $pdf->SetFont('manrope', 'B', 8.2); $pdf->ink('#9a5a1c');
            $nt = 'Megj.: ' . $note; while ($pdf->GetStringWidth($nt) > $W - 40 && mb_strlen($nt) > 6) $nt = mb_substr($nt, 0, -2) . '…';
            $pdf->Cell($W - 6, 3.8, $nt);
        }
        // kért mennyiség
        $x = $X + $cols[0][1];
        $q = m_qty($it['qty']) . ' ' . $it['unit'];
        $pdf->SetFont('manrope', 'B', 9.5); $pw = min($cols[1][1] - 2, $pdf->GetStringWidth($q) + 5);
        $pdf->fill('#17210f'); $pdf->RRect($x + ($cols[1][1] - $pw) / 2, $y + 2, $pw, 6.2, 3.1, 'F');
        $pdf->ink('#ffffff'); $pdf->SetXY($x + ($cols[1][1] - $pw) / 2, $y + 2); $pdf->Cell($pw, 6.2, $q, 0, 0, 'C');
        $x += $cols[1][1];
        // rublikák
        for ($c = 2; $c <= 5; $c++) { $pdf->box($x + ($cols[$c][1] - 5.4) / 2, $y + 2.4, 5.4); $x += $cols[$c][1]; }
        // mért / küldött
        $pdf->draw('#9aa892'); $pdf->SetLineWidth(.3); $pdf->Line($x + 2, $y + 7.6, $x + $cols[6][1] - 9, $y + 7.6);
        $pdf->SetXY($x + $cols[6][1] - 8.5, $y + 3.2); $pdf->SetFont('manrope', 'B', 8.5); $pdf->ink('#56614f'); $pdf->Cell(8, 5, 'kg');
        $y += $rowH + 1.2;
    }
    // ---- Zárás: rekesz, láda, rakodható ----
    $endH = 30;
    if ($y + $endH > $bottom) { $pdf->AddPage(); $bg(); $y = 14; }
    $y += 3;
    $pdf->fill('#ffffff'); $pdf->draw('#e2e8dc'); $pdf->SetLineWidth(.3); $pdf->RRect($X, $y, $W, $endH - 4, 6, 'FD');
    $fieldBox = function (float $x, float $y, string $label, string $unit) use ($pdf) {
        $pdf->SetXY($x, $y); $pdf->SetFont('manrope', 'B', 9); $pdf->ink('#56614f'); $pdf->Cell(40, 5, $label);
        $pdf->draw('#9aa892'); $pdf->SetLineWidth(.35); $pdf->fill('#f7f9f5'); $pdf->RRect($x, $y + 6, 26, 11, 3, 'FD');
        $pdf->SetXY($x + 27.5, $y + 9); $pdf->SetFont('manrope', 'B', 10); $pdf->ink('#17210f'); $pdf->Cell(10, 5, $unit);
    };
    $fieldBox($X + 8, $y + 4, 'Kiküldött rekesz', 'db');
    $fieldBox($X + 52, $y + 4, 'Kiküldött láda', 'db');
    $pdf->box($X + 100, $y + 10, 7);
    $pdf->SetXY($X + 110, $y + 8.6); $pdf->SetFont('manrope', 'B', 12); $pdf->ink('#17210f'); $pdf->Cell(60, 6, 'Rakodható');
    $pdf->SetXY($X + 110, $y + 14.6); $pdf->SetFont('manrope', '', 8); $pdf->ink('#56614f'); $pdf->MultiCell(36, 3.6, "minden kiszedve,\nhiány pótolva, ellenőrizve", 0, 'L');
    if (is_file(__DIR__ . '/van-pdf.png')) $pdf->Image(__DIR__ . '/van-pdf.png', $X + $W - 38, $y + 4, 32);
}

function pl_subject(array $o): string {
    return 'SZEDÉSLISTA – ' . $o['company'] . ' – ' . str_replace('-', '.', $o['deliveryDate']) . '. (' . explode(',', m_day($o['deliveryDate']))[0] . ')';
}
function pl_filename(array $o): string {
    $c = preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string)$o['company']) ?: 'konyha');
    return 'szedeslista-' . $o['orderNo'] . '-' . trim($c, '-') . '-' . $o['deliveryDate'] . '.pdf';
}
/** A szedéslista kiküldése PDF-ben (az info@ címre). */
function pl_send(array $o): bool {
    if (PICKLIST_EMAIL === '') return false;
    $pdf = pl_build($o);
    $fn = pl_filename($o);
    $kb = max(1, (int)round(strlen($pdf) / 1024));
    $big = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr>'
        . '<td width="92" style="vertical-align:top;padding-right:16px"><div style="width:76px;height:96px;border-radius:14px;background:#d9412c;color:#ffffff;text-align:center;font-size:22px;font-weight:800;line-height:96px;letter-spacing:.5px">PDF</div></td>'
        . '<td style="vertical-align:top"><div style="font-size:12.5px;font-weight:800;color:' . M_GREEN . '">SZEDÉSLISTA · ' . m_h($o['orderNo']) . '</div>'
        . '<div style="font-size:30px;line-height:1.08;font-weight:800;letter-spacing:-.6px;color:' . M_INK . ';margin:4px 0 8px">' . m_h($o['company']) . '</div>'
        . '<div style="font-size:16px;font-weight:700;color:' . M_INK . '">' . m_h(m_day($o['deliveryDate'], true)) . '</div>'
        . '<div style="font-size:15px;font-weight:700;color:' . (!empty($o['hasKey']) ? '#d9412c' : M_MUTED) . ';margin-top:2px">' . m_h(m_arrive($o)) . ' · ' . count($o['items']) . ' tétel</div></td></tr></table>'
        . '<div style="margin-top:18px;padding:14px 16px;border-radius:18px;background:#f3f6f1;border:1px solid #e2e8dc">'
        . '<div style="font-size:15px;font-weight:800;color:' . M_INK . '">Csatolva: ' . m_h($fn) . '</div>'
        . '<div style="font-size:13.5px;color:' . M_MUTED . ';margin-top:3px">' . $kb . ' KB · csatolva a levélhez – nyisd meg, és nyomtasd ki</div></div>';
    $html = m_wrap(pl_subject($o) . ' – nyomtatható szedéslista csatolva', m_header(m_pill('SZEDÉSLISTA', M_GREEN, '#ffffff'))
        . m_card($big, '24px')
        . m_card('<div style="font-size:14px;line-height:1.55;color:' . M_MUTED . '">Tételenként: Kiszedve · Hiány · Pótolva · Ellenőrizve, mellette a mért / küldött mennyiség. A végén a kiküldött rekeszek és ládák száma. Hiány esetén a rendelés addig nem mehet fel az autóra, amíg pótolva nincs.</div>', '16px 22px'),
        'Automatikus levél a rendelési rendszerből.');
    $text = pl_subject($o) . "\n\nA nyomtatható szedéslista csatolva: $fn\n" . m_items_text($o['items'], '[ ] ');
    return m_send(PICKLIST_EMAIL, pl_subject($o), $text, $html, FROM_EMAIL, m_imgs(false), [$fn => $pdf], ['kind' => 'picklist', 'ref' => [$o['orderNo']], 'company' => $o['company']]);
}
function pl_send_cancel(array $o): bool {
    if (PICKLIST_EMAIL === '') return false;
    $subj = 'SZEDÉSLISTA TÖRÖLVE – ' . $o['company'] . ' – ' . str_replace('-', '.', $o['deliveryDate']) . '.';
    $html = m_wrap($subj, m_header(m_pill('TÖRÖLVE', '#d9412c', '#ffffff'))
        . m_card('<div style="font-size:22px;font-weight:800;color:' . M_INK . '">' . m_h($o['company']) . ' – ' . m_h($o['orderNo']) . '</div>'
        . '<div style="font-size:14.5px;line-height:1.5;color:' . M_MUTED . ';margin-top:6px">Ezt a rendelést törölték. A(z) ' . m_h(m_day($o['deliveryDate'], true)) . ' szállításra kinyomtatott szedéslistáját ne szedjétek ki.</div>'),
        'Automatikus levél a rendelési rendszerből.');
    return m_send(PICKLIST_EMAIL, $subj, "$subj\n\nEzt a rendelést törölték, a szedéslistáját ne szedjétek ki.\n", $html, FROM_EMAIL, m_imgs(false), [], ['kind' => 'cancel', 'ref' => [$o['orderNo']], 'company' => $o['company']]);
}
