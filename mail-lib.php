<?php
/**
 * Nagybani Gastro – közös levélkészítő (send-order.php, email-in.php, admin.php használja).
 * Arculat: a rendelőfelület "üveg" stílusa. A levelezők nem ismerik az elmosást, ezért
 * halvány színátmenetes háttér + áttetsző fehér, lekerekített kártyák adják a hatást
 * (ahol az áttetszőség nem megy, ott tömör fehér marad).
 */
defined('FROM_EMAIL')    || define('FROM_EMAIL', 'rendeles@nagybanigastro.hu');
defined('FROM_NAME')     || define('FROM_NAME', 'Nagybani Gastro Zrt.');
defined('NOTIFY_EMAIL')  || define('NOTIFY_EMAIL', 'info@nagybanigastro.hu');      // értesítő a cégnek
defined('PICKLIST_EMAIL')|| define('PICKLIST_EMAIL', 'info@nagybanigastro.hu');     // ide megy a szedéslista PDF
defined('PHONE')         || define('PHONE', '+36 70 7729 373');
defined('SITE_URL')      || define('SITE_URL', 'https://nagybanigastro.hu/rendeles/');

const M_INK = '#17210f'; const M_MUTED = '#56614f'; const M_GREEN = '#2f8a3c'; const M_GREEN_D = '#256f30';
const M_MINT = '#e8f2e4'; const M_LINE = '#e6ebe2';
const M_FONT = "font-family:'Manrope','Segoe UI',Helvetica,Arial,sans-serif";
const M_CAT_COLOR = [
    'Zöldségek' => '#f0882a', 'Paprika, paradicsom, padlizsán' => '#e0442f', 'Burgonya, hagyma' => '#c98f4e',
    'Káposzta, saláta' => '#6fa838', 'Uborka, cukkini, tök' => '#3f7d2a', 'Gomba' => '#9a7b63',
    'Fűszernövények' => '#3b8a4a', 'Gyümölcs' => '#e0442f', 'Egzotikus gyümölcsök' => '#e8a910',
    'Száraz áru' => '#a8683a', 'Tojások' => '#d9a066', 'Csíra' => '#6fa838', 'Savanyúságok' => '#8a4fb0',
    'Konyhakész, tisztított termékek' => '#3b8ea5', 'Egyéb' => '#56614f',
];

/** Érkezés szövege: "07:00-tól" vagy "Kulcs van – bármikor" */
function m_arrive(array $o, bool $long = true): string {
    if (!empty($o['hasKey'])) return $long ? 'Kulcs van – bármikor hozhatjuk' : 'Kulcs van – bármikor';
    return (string)($o['arriveFrom'] ?? '') . ($long ? ' órától' : '-tól');
}
function m_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function m_qty($n): string { return rtrim(rtrim(number_format((float)$n, 2, ',', ''), '0'), ','); }
function m_site(): string {
    $f = (defined('DATA_DIR') ? DATA_DIR : __DIR__ . '/rendelesek') . '/admin.json';
    $c = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    $u = (string)($c['baseUrl'] ?? '');
    return preg_match('#^https?://[^\s"<>]+/$#', $u) ? $u : SITE_URL;
}
function m_day(string $ymd, bool $long = false): string {
    $napok = ['vasárnap','hétfő','kedd','szerda','csütörtök','péntek','szombat'];
    $honap = ['január','február','március','április','május','június','július','augusztus','szeptember','október','november','december'];
    $ho = ['jan.','febr.','márc.','ápr.','máj.','jún.','júl.','aug.','szept.','okt.','nov.','dec.'];
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd); if (!$d) return $ymd;
    $wd = $napok[(int)$d->format('w')];
    return $long ? ucfirst($wd) . ', ' . $honap[(int)$d->format('n') - 1] . ' ' . $d->format('j') . '.' : $wd . ', ' . $ho[(int)$d->format('n') - 1] . ' ' . $d->format('j') . '.';
}

/* ---------- Építőkockák ---------- */
function m_pill(string $t, string $bg, string $fg): string {
    return '<span style="display:inline-block;padding:4px 11px;border-radius:999px;background:' . $bg . ';color:' . $fg . ';font-size:12px;font-weight:800;line-height:1.4;white-space:nowrap">' . $t . '</span>';
}
/** Üvegkártya: áttetsző fehér, fehér perem, lágy árnyék */
function m_card(string $inner, string $pad = '22px 24px', string $extra = ''): string {
    return '<tr><td style="padding:0 0 12px"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" bgcolor="#fbfcfa" style="border-collapse:separate;background:#fbfcfa;background:rgba(255,255,255,.74);border:1px solid #ffffff;border-radius:24px;box-shadow:0 14px 34px -22px rgba(23,40,18,.45),inset 0 1px 0 #ffffff;' . $extra . '">'
        . '<tr><td style="padding:' . $pad . '">' . $inner . '</td></tr></table></td></tr>';
}
function m_header(string $badge): string {
    return '<tr><td style="padding:0 0 12px"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" bgcolor="#ffffff" style="border-collapse:separate;background:#ffffff;background:rgba(255,255,255,.82);border:1px solid #ffffff;border-radius:999px;box-shadow:0 10px 28px -20px rgba(23,40,18,.5)"><tr>'
        . '<td width="52" style="padding:8px 0 8px 10px;vertical-align:middle"><img src="cid:logo@nagybani" width="44" height="44" alt="Nagybani Gastro" style="display:block;border:0;border-radius:50%"></td>'
        . '<td style="padding:8px 10px;vertical-align:middle"><div style="font-size:16.5px;font-weight:800;letter-spacing:-.2px;color:' . M_INK . '">Nagybani Gastro</div>'
        . '<div style="font-size:11.5px;color:' . M_MUTED . ';margin-top:1px">Frissesség · Minőség · Megbízhatóság</div></td>'
        . '<td align="right" style="padding:8px 14px 8px 6px;vertical-align:middle">' . $badge . '</td></tr></table></td></tr>';
}
function m_cell(string $label, string $value, string $bg = '#f3f6f1', string $fg = M_INK): string {
    return '<td width="50%" style="padding:5px;vertical-align:top"><div style="background:' . $bg . ';border-radius:18px;padding:12px 14px;border:1px solid rgba(255,255,255,.8)">'
        . '<div style="font-size:11.5px;font-weight:800;color:' . ($fg === M_INK ? M_MUTED : $fg) . ';opacity:.85">' . $label . '</div>'
        . '<div style="font-size:16px;font-weight:800;color:' . $fg . ';margin-top:3px">' . $value . '</div></div></td>';
}
function m_h2(string $t, string $sub = ''): string {
    return '<div style="font-size:17px;font-weight:800;color:' . M_INK . '">' . $t . ($sub !== '' ? ' <span style="color:' . M_MUTED . ';font-weight:700">' . $sub . '</span>' : '') . '</div>';
}
function m_truck(int $w = 200): string {
    return '<img src="cid:truck@nagybani" width="' . $w . '" alt="" style="display:block;border:0;width:' . $w . 'px;max-width:100%;height:auto">';
}
function m_sign(): string {
    return '<div style="font-size:15px;color:' . M_INK . '">Üdvözlettel,<br><b>Nagybani Gastro Zrt.</b></div>'
        . '<div style="font-size:13px;color:' . M_MUTED . ';margin-top:8px"><a href="tel:' . preg_replace('/\s+/', '', PHONE) . '" style="color:' . M_GREEN_D . ';text-decoration:none;font-weight:700">' . PHONE . '</a> · <a href="mailto:' . FROM_EMAIL . '" style="color:' . M_GREEN_D . ';text-decoration:none;font-weight:700">' . FROM_EMAIL . '</a></div>';
}
function m_wrap(string $pre, string $rows, string $foot = ''): string {
    return '<!DOCTYPE html><html lang="hu"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light only"></head>'
        . '<body style="margin:0;padding:0;background:#eef2eb;' . M_FONT . ';color:' . M_INK . '">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0">' . m_h($pre) . '</div>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" bgcolor="#eef2eb" style="background:#eef2eb;background-image:radial-gradient(circle at 12% 0%,#d5ecc9 0,rgba(213,236,201,0) 46%),radial-gradient(circle at 100% 30%,#fde3cb 0,rgba(253,227,203,0) 42%),linear-gradient(170deg,#e6f1e0 0%,#f4f6f1 50%,#f7efe6 100%)"><tr><td align="center" style="padding:20px 12px 28px">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px">' . $rows
        . ($foot !== '' ? '<tr><td align="center" style="padding:6px 10px 0;font-size:12px;color:#7a8473">' . $foot . '</td></tr>' : '')
        . '</table></td></tr></table></body></html>';
}
/** Tételsorok kategóriánként. $lines: [name, product, variant, qty, unit, note, category, cleaned, custom, (warn)] */
function m_items(array $lines, bool $internal = false): string {
    $groups = []; foreach ($lines as $it) $groups[$it['category'] ?? 'Egyéb'][] = $it;
    $out = '';
    foreach ($groups as $cat => $list) {
        $col = M_CAT_COLOR[$cat] ?? M_MUTED;
        $out .= '<tr><td colspan="2" style="padding:16px 0 6px"><span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:' . $col . ';margin-right:8px;vertical-align:middle"></span>'
            . '<span style="font-size:13px;font-weight:800;color:' . M_MUTED . ';vertical-align:middle">' . m_h($cat) . ' · ' . count($list) . '</span></td></tr>';
        foreach ($list as $it) {
            $q = m_qty($it['qty']) . ' ' . ($it['unit'] ?? '');
            $title = !empty($it['custom']) ? ($it['name'] ?? '') : ($it['product'] ?? $it['name'] ?? '');
            $tags = (!empty($it['cleaned']) ? ' ' . m_pill('tisztított', '#e3f1f5', '#2b6f85') : '')
                  . (!empty($it['custom']) ? ' ' . m_pill($internal ? 'nincs a listában' : 'egyeztetjük', '#fdeedd', '#9a5a1c') : '')
                  . (!empty($it['warn']) ? ' ' . m_pill(m_h($it['warn']), '#fff1c2', '#7a5a00') : '');
            $sub = (string)($it['variant'] ?? '') !== '' ? '<div style="font-size:13px;color:' . M_MUTED . ';margin-top:2px">' . m_h($it['variant']) . '</div>' : '';
            $note = (string)($it['note'] ?? '') !== ''
                ? '<div style="margin-top:4px;font-size:13px;' . ($internal ? 'font-weight:800;color:#9a5a1c' : 'font-style:italic;color:' . M_MUTED) . '">' . ($internal ? 'Megjegyzés: ' : '„') . m_h($it['note']) . ($internal ? '' : '”') . '</div>' : '';
            $out .= '<tr><td style="padding:11px 0;border-top:1px solid ' . M_LINE . ';vertical-align:top">'
                . '<div style="font-size:15.5px;font-weight:700;color:' . M_INK . '">' . m_h($title) . $tags . '</div>' . $sub . $note . '</td>'
                . '<td align="right" style="padding:11px 0 11px 12px;border-top:1px solid ' . M_LINE . ';vertical-align:top;white-space:nowrap">'
                . '<span style="display:inline-block;padding:6px 12px;border-radius:999px;background:' . ($internal ? M_INK : M_MINT) . ';color:' . ($internal ? '#ffffff' : M_GREEN_D) . ';font-size:14.5px;font-weight:800">' . m_h($q) . '</span></td></tr>';
        }
    }
    return '<table role="presentation" width="100%" cellspacing="0" cellpadding="0">' . $out . '</table>';
}
function m_items_text(array $lines, string $box = '- '): string {
    $groups = []; foreach ($lines as $it) $groups[$it['category'] ?? 'Egyéb'][] = $it;
    $t = '';
    foreach ($groups as $cat => $list) {
        $t .= "\n$cat\n";
        foreach ($list as $it) $t .= $box . ($it['name'] ?? $it['product'] ?? '') . ': ' . m_qty($it['qty']) . ' ' . ($it['unit'] ?? '')
            . (!empty($it['custom']) ? ' (egyeztetjük)' : '') . ((string)($it['note'] ?? '') !== '' ? ' – „' . $it['note'] . '”' : '') . "\n";
    }
    return $t;
}
function m_button(string $href, string $label): string {
    return '<a href="' . m_h($href) . '" style="display:inline-block;padding:13px 22px;border-radius:999px;background:' . M_GREEN . ';color:#ffffff;font-size:15px;font-weight:800;text-decoration:none">' . $label . '</a>';
}

/* ---------- Küldés: szöveg + HTML + beágyazott képek + csatolmányok ---------- */
/** Kiküldött levelek naplója (rendelesek/levelek) – a rendeléskezelő Levelek fülén látszik, 90 napig. */
function m_log(array $rec): void {
    $dir = (defined('DATA_DIR') ? DATA_DIR : __DIR__ . '/rendelesek') . '/levelek';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $id = date('ymd-His') . '-' . substr(bin2hex(random_bytes(4)), 0, 6);
    @file_put_contents("$dir/$id.json", json_encode(['id' => $id, 'at' => date('c')] + $rec, JSON_UNESCAPED_UNICODE), LOCK_EX);
    if (random_int(1, 25) === 1) foreach (glob("$dir/*.json") ?: [] as $f) if (filemtime($f) < time() - 90 * 86400) @unlink($f);
}
/** $meta: ['kind' => confirm|order|pending|ai_notice|picklist|cancel, 'ref' => [rendelésszám / beérkezett azonosító], 'company' => …] */
function m_send(string $to, string $subject, string $text, string $html, string $replyTo = FROM_EMAIL, array $inline = [], array $attach = [], array $meta = []): bool {
    if (defined('MAIL_LOG')) {   // tesztkörnyezet
        @file_put_contents(MAIL_LOG, json_encode(['to' => $to, 'subject' => $subject, 'attach' => array_keys($attach), 'html' => $html, 'text' => $text], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
    }
    $ok = m_send_raw($to, $subject, $text, $html, $replyTo, $inline, $attach);
    m_log(['to' => $to, 'subject' => $subject, 'kind' => (string)($meta['kind'] ?? ''), 'ref' => array_values(array_filter((array)($meta['ref'] ?? []))),
           'company' => (string)($meta['company'] ?? ''), 'ok' => $ok, 'attach' => array_keys($attach), 'html' => $html]);
    return $ok;
}
function m_send_raw(string $to, string $subject, string $text, string $html, string $replyTo = FROM_EMAIL, array $inline = [], array $attach = []): bool {
    $alt = 'nba_' . bin2hex(random_bytes(8)); $rel = 'nbr_' . bin2hex(random_bytes(8)); $mix = 'nbm_' . bin2hex(random_bytes(8));
    $altPart = "--$alt\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
             . "--$alt\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html))
             . "--$alt--\r\n";
    $files = array_filter($inline, fn($p) => $p !== '' && is_readable($p));
    $mime = fn($p) => ['gif' => 'image/gif', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'][strtolower(pathinfo($p, PATHINFO_EXTENSION))] ?? 'image/png';
    if ($files) {
        $core = "Content-Type: multipart/related; boundary=\"$rel\"; type=\"multipart/alternative\"\r\n";
        $coreBody = "--$rel\r\nContent-Type: multipart/alternative; boundary=\"$alt\"\r\n\r\n" . $altPart;
        foreach ($files as $cid => $path) {
            $fn = basename($path);
            $coreBody .= "--$rel\r\nContent-Type: " . $mime($path) . "; name=\"$fn\"\r\nContent-Transfer-Encoding: base64\r\n"
                . "Content-ID: <$cid>\r\nContent-Disposition: inline; filename=\"$fn\"\r\n\r\n" . chunk_split(base64_encode((string)file_get_contents($path)));
        }
        $coreBody .= "--$rel--\r\n";
    } else {
        $core = "Content-Type: multipart/alternative; boundary=\"$alt\"\r\n";
        $coreBody = $altPart;
    }
    $headers = 'From: =?UTF-8?B?' . base64_encode(FROM_NAME) . '?= <' . FROM_EMAIL . ">\r\nReply-To: $replyTo\r\nMIME-Version: 1.0\r\n";
    if ($attach) {
        $headers .= "Content-Type: multipart/mixed; boundary=\"$mix\"\r\n";
        $body = "--$mix\r\n" . $core . "\r\n" . $coreBody;
        foreach ($attach as $name => $data) {
            $type = preg_match('/\.pdf$/i', $name) ? 'application/pdf' : 'application/octet-stream';
            $enc = '=?UTF-8?B?' . base64_encode($name) . '?=';
            $body .= "--$mix\r\nContent-Type: $type; name=\"$enc\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$enc\"\r\n\r\n" . chunk_split(base64_encode($data));
        }
        $body .= "--$mix--";
    } else {
        $headers .= $core;
        $body = $coreBody;
    }
    $headers .= "Auto-Submitted: " . (in_array($to, [FROM_EMAIL, NOTIFY_EMAIL, PICKLIST_EMAIL], true) ? 'auto-generated' : 'no') . "\r\n";
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers, '-f' . FROM_EMAIL);
}
function m_imgs(bool $truck = true): array {
    $d = __DIR__;
    $r = ['logo@nagybani' => is_file("$d/logo-mail.png") ? "$d/logo-mail.png" : ''];
    if ($truck) $r['truck@nagybani'] = is_file("$d/truck-mail.gif") ? "$d/truck-mail.gif" : (is_file("$d/truck-mail.png") ? "$d/truck-mail.png" : '');
    return $r;
}

/* =====================================================================
   AI-RENDELÉSEK LEVELEI
   ===================================================================== */
/** Kérdések listája HTML-ben (a vevőnek: válaszoljon erre a levélre) */
function m_questions(array $qs, array $items, bool $internal = false): string {
    if (!$qs) return '';
    $rows = '';
    foreach (array_values($qs) as $i => $q) {
        $what = ($q['item'] ?? -1) >= 0 && isset($items[$q['item']]) ? ($items[$q['item']]['text'] ?: $items[$q['item']]['name']) : '';
        $opts = array_map(fn($o) => m_h($o['label']), (array)($q['options'] ?? []));
        $rows .= '<tr><td width="30" style="padding:10px 0;border-top:1px solid ' . M_LINE . ';vertical-align:top"><div style="width:24px;height:24px;border-radius:50%;background:#f5c22c;color:' . M_INK . ';font-size:13px;font-weight:800;text-align:center;line-height:24px">' . ($i + 1) . '</div></td>'
            . '<td style="padding:10px 0 10px 6px;border-top:1px solid ' . M_LINE . ';vertical-align:top"><div style="font-size:15px;font-weight:700;color:' . M_INK . '">' . m_h($q['text']) . '</div>'
            . ($what !== '' && $internal ? '<div style="font-size:12.5px;color:' . M_MUTED . '">' . m_h($what) . '</div>' : '')
            . ($opts ? '<div style="margin-top:6px">' . implode(' ', array_map(fn($o) => '<span style="display:inline-block;margin:0 4px 4px 0;padding:4px 10px;border-radius:999px;border:1px solid #d9e2d3;background:#ffffff;font-size:13px;font-weight:700;color:' . M_GREEN_D . '">' . $o . '</span>', $opts)) . '</div>' : '')
            . '</td></tr>';
    }
    return '<table role="presentation" width="100%" cellspacing="0" cellpadding="0">' . $rows . '</table>';
}
function m_ai_lines(array $parsed): array {
    $out = [];
    $open = []; foreach ((array)($parsed['questions'] ?? []) as $q) if (($q['item'] ?? -1) >= 0) $open[$q['item']] = true;
    foreach ((array)($parsed['items'] ?? []) as $i => $l) $out[] = [
        'name' => $l['name'] . ((string)($l['variant'] ?? '') !== '' ? ' – ' . $l['variant'] : ''), 'product' => $l['name'], 'variant' => $l['variant'] ?? '',
        'qty' => $l['qty'], 'unit' => $l['unit'], 'note' => $l['note'] ?? '', 'category' => $l['category'] ?? 'Egyéb',
        'cleaned' => !empty($l['cleaned']), 'custom' => !empty($l['custom']), 'warn' => isset($open[$i]) ? 'pontosítjuk' : '',
    ];
    return $out;
}
/** A vevőnek: „Megkaptuk, megerősítésre vár” – kérdés nélkül. A tárgyban a hivatkozás, hogy egy esetleges válasz ide kötődjön. */
function m_send_pending(array $item): bool {
    $to = (string)($item['fromEmail'] ?? ''); $p = (array)($item['parsed'] ?? []);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    $company = (string)($p['company'] ?? '');
    $ref = '[#' . $item['id'] . ']';
    $hero = '<div style="font-size:15px;color:' . M_MUTED . '">Kedves Partnerünk!</div>'
        . '<div style="font-size:25px;line-height:1.15;font-weight:800;letter-spacing:-.5px;color:' . M_INK . ';margin:6px 0 8px">Megkaptuk a rendelését!</div>'
        . '<div style="font-size:14.5px;line-height:1.55;color:' . M_MUTED . '">Kollégánk átnézi, és hamarosan küldjük a <b style="color:' . M_INK . '">végleges visszaigazolást</b> a rendelt tételekkel és a szállítás idejével. Addig nincs teendője.</div>'
        . '<div style="margin-top:14px">' . m_truck(190) . '</div>';
    $info = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:-5px"><tr>'
        . m_cell('Állapot', 'Megerősítésre vár', '#fff1c2', '#5c4300')
        . m_cell('Beérkezett', m_h(m_day(date('Y-m-d')) . ' ' . date('H:i')))
        . '</tr></table>'
        . '<div style="font-size:13.5px;line-height:1.5;color:' . M_MUTED . ';margin-top:12px">Sürgős módosítás esetén hívjon minket: <a href="tel:+36707729373" style="color:' . M_GREEN_D . ';font-weight:800;text-decoration:none">' . PHONE . '</a></div>';
    $html = m_wrap('Megkaptuk a rendelését, hamarosan visszaigazoljuk.',
        m_header(m_pill('MEGERŐSÍTÉSRE VÁR', '#fff1c2', '#7a5a00'))
        . m_card($hero, '24px', 'background:#f4f8f1;')
        . m_card($info, '17px')
        . m_card(m_sign()),
        'Ez automatikus visszajelzés. A rendelés a visszaigazolással válik véglegessé.');
    $text = "Kedves Partnerünk!\n\nMegkaptuk a rendelését. Kollégánk átnézi, és hamarosan küldjük a végleges visszaigazolást.\n"
          . "Sürgős módosítás esetén hívjon minket: " . PHONE . "\n\nÜdvözlettel,\nNagybani Gastro Zrt.\n";
    return m_send($to, 'Megkaptuk a rendelését – megerősítésre vár ' . $ref, $text, $html, FROM_EMAIL, m_imgs(true), [],
        ['kind' => 'pending', 'ref' => [$item['id']], 'company' => $company]);
}
/** Belső értesítő: új (vagy megválaszolt) AI-rendelés vár jóváhagyásra */
function m_send_ai_notice(array $item, string $kind = 'new'): bool {
    $p = (array)($item['parsed'] ?? []); $lines = m_ai_lines($p); $qs = (array)($p['questions'] ?? []);
    $url = m_site() . 'kezelo.html#inbox/' . rawurlencode($item['id']);
    $who = (string)($p['company'] ?? '') !== '' ? $p['company'] : ($item['from'] ?? 'Ismeretlen feladó');
    $title = $kind === 'reply' ? 'Válasz érkezett a kérdéseinkre' : ($item['source'] === 'photo' ? 'Új fotós rendelés' : 'Új e-mailes rendelés');
    $top = '<div style="font-size:12.5px;font-weight:800;color:#a9d79b">' . m_h($title) . ' · jóváhagyásra vár</div>'
        . '<div style="font-size:28px;line-height:1.1;font-weight:800;letter-spacing:-.5px;color:#ffffff;margin:6px 0 10px">' . m_h($who) . '</div>'
        . '<div style="font-size:14px;color:#d9e6d2">' . m_h($item['from'] ?? '') . ' · ' . m_h($item['subject'] ?? '') . '</div>'
        . '<div style="margin-top:16px">' . m_button($url, 'Megnyitás a rendeléskezelőben') . '</div>';
    $info = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:-5px"><tr>'
        . m_cell('Kiolvasott tétel', (string)count($lines))
        . m_cell('Nyitott kérdés', (string)count($qs), $qs ? '#fff1c2' : '#e8f2e4', $qs ? '#5c4300' : M_GREEN_D)
        . '</tr><tr>' . m_cell('Szállítás', (string)($p['deliveryDate'] ?? '') !== '' ? m_h(m_day($p['deliveryDate'])) : '–') . m_cell('AI', ($item['parseError'] ?? '') !== '' ? m_h($item['parseError']) : 'kiolvasva') . '</tr></table>';
    $note = trim((string)($p['note'] ?? ''));
    $html = m_wrap("$title: $who", m_header(m_pill($kind === 'reply' ? 'VÁLASZ' : 'ÚJ AI-RENDELÉS', M_GREEN, '#ffffff'))
        . m_card($top, '22px', 'background:#17210f;border-color:#17210f;')
        . m_card($info, '17px')
        . ($note !== '' ? m_card(m_h2('AI megjegyzés') . '<div style="font-size:14px;line-height:1.55;color:' . M_INK . ';margin-top:6px;white-space:pre-line">' . m_h($note) . '</div>') : '')
        . ($qs ? m_card(m_h2('Nyitott kérdések') . m_questions($qs, (array)($p['items'] ?? []), true), '20px 22px 12px') : '')
        . ($lines ? m_card(m_h2('Kiolvasott tételek') . m_items($lines, true), '20px 22px 12px') : ''),
        'Az elfogadásig a rendelés nem kerül az összesítőbe és a szedéslistára.');
    $text = "$title – jóváhagyásra vár\n\n$who\n" . ($item['from'] ?? '') . "\n\nMegnyitás: $url\n\nTételek: " . count($lines) . ", nyitott kérdés: " . count($qs) . "\n" . m_items_text($lines);
    return m_send(NOTIFY_EMAIL, ($kind === 'reply' ? 'Válasz érkezett' : 'Új AI-rendelés') . " · $who · jóváhagyásra vár", $text, $html, ($item['fromEmail'] ?? '') ?: FROM_EMAIL, m_imgs(false), [],
        ['kind' => 'ai_notice', 'ref' => [$item['id']], 'company' => (string)($p['company'] ?? '')]);
}
