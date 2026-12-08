#!/usr/local/bin/php -q
<?php
/**
 * Nagybani Gastro – beérkező rendelési e-mailek feldolgozása.
 *
 * Beállítás (egyszer): cPanel → E-mail → Továbbítók (Forwarders) → "Add Forwarder"
 *   Cím: rendeles@nagybanigastro.hu
 *   "Advanced Options" → "Pipe to a Program" → a fájl útvonala, pl.  public_html/rendeles/email-in.php
 * A fájl jogosultsága legyen 755 (Fájlkezelő → Engedélyek).
 *
 * A levél teljes tartalma és a képmellékletek a rendelesek/inbox mappába kerülnek,
 * az AI kiolvassa a rendelést, és a fejlesztői módban (Beérkezett) lehet módosítani és elfogadni.
 * A postafiókba ugyanúgy megérkezik a levél, ez csak egy másolat.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   // böngészőből nem hívható
error_reporting(0);
date_default_timezone_set('Europe/Budapest');
// Napló: minden futás és minden hiba a rendelesek/email-in.log fájlba kerül (a fejlesztői módban látszik)
function elog(string $m): void { @file_put_contents(__DIR__ . '/rendelesek/email-in.log', date('Y-m-d H:i:s') . ' ' . $m . "\n", FILE_APPEND); }
@mkdir(__DIR__ . '/rendelesek', 0750, true);
elog('indul (PHP ' . PHP_VERSION . ')');
register_shutdown_function(function () { $e = error_get_last(); if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) elog('HIBA: ' . $e['message'] . ' (' . basename($e['file']) . ':' . $e['line'] . ')'); });
require __DIR__ . '/ai-lib.php';
require __DIR__ . '/mail-lib.php';
if (is_file(__DIR__ . '/push-lib.php')) require __DIR__ . '/push-lib.php';
if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0750, true);
if (!is_file(DATA_DIR . '/.htaccess')) @file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\nDeny from all\n");

$raw = stream_get_contents(STDIN, 25 * 1024 * 1024);
if (!$raw) { elog('üres bemenet'); exit(0); }
@mkdir(DATA_DIR . '/inbox-raw', 0750, true);
@file_put_contents(DATA_DIR . '/inbox-raw/' . date('ymd-His') . '-' . substr(md5($raw), 0, 6) . '.eml', $raw);   // nyers másolat, ha bármi elromlana

// ---------- Egyszerű MIME-feldolgozó ----------
function split_head_body(string $s): array {
    $p = preg_split("/\r?\n\r?\n/", $s, 2);
    return [$p[0] ?? '', $p[1] ?? ''];
}
function parse_headers(string $h): array {
    $h = preg_replace("/\r?\n[ \t]+/", ' ', $h);
    $out = [];
    foreach (preg_split("/\r?\n/", $h) as $line) {
        if (strpos($line, ':') === false) continue;
        [$k, $v] = explode(':', $line, 2);
        $k = strtolower(trim($k)); if (!isset($out[$k])) $out[$k] = trim($v);
    }
    return $out;
}
function hdr_decode(string $v): string {
    if (strpos($v, '=?') === false) return mb_check_encoding($v, 'UTF-8') ? $v : (string)@iconv('ISO-8859-2', 'UTF-8//IGNORE', $v);
    return function_exists('iconv_mime_decode') ? (string)@iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') : $v;
}
function hparam(string $v, string $name): string {
    return preg_match('/' . $name . '\*?=\s*"?([^";]+)"?/i', $v, $m) ? trim($m[1]) : '';
}
function to_utf8(string $s, string $cs): string {
    $cs = strtolower($cs ?: 'utf-8');
    if ($cs === 'utf-8' || $cs === 'us-ascii') return $s;
    $r = @iconv($cs, 'UTF-8//IGNORE', $s);
    return $r === false ? $s : $r;
}
function decode_body(string $b, string $enc): string {
    $enc = strtolower(trim($enc));
    if ($enc === 'base64') return (string)base64_decode(preg_replace('/\s+/', '', $b));
    if ($enc === 'quoted-printable') return quoted_printable_decode($b);
    return $b;
}
/** Visszaadja: [szöveg részek, html részek, képek] */
function walk(string $part, array &$text, array &$html, array &$imgs, int $depth = 0): void {
    if ($depth > 8) return;
    [$h, $b] = split_head_body($part);
    $H = parse_headers($h);
    $ct = strtolower($H['content-type'] ?? 'text/plain');
    if (strpos($ct, 'multipart/') === 0) {
        $bd = hparam($H['content-type'], 'boundary'); if ($bd === '') return;
        foreach (preg_split('/\r?\n--' . preg_quote($bd, '/') . '(?:--)?\s*\r?\n?/', "\n" . $b) as $i => $sub) {
            if ($i === 0 || trim($sub) === '' || trim($sub) === '--') continue;
            walk($sub, $text, $html, $imgs, $depth + 1);
        }
        return;
    }
    $data = decode_body($b, $H['content-transfer-encoding'] ?? '');
    if (strpos($ct, 'image/') === 0) {
        // a saját leveleink képei (logó, furgon) egy válaszban visszajöhetnek – ezek nem rendelések
        if (preg_match('/logo-mail|truck-mail|@nagybani/i', ($H['content-type'] ?? '') . ($H['content-disposition'] ?? '') . ($H['content-id'] ?? ''))) return;
        if (strlen($data) > 2000) $imgs[] = $data; return;
    }
    if (strpos($ct, 'text/plain') === 0 && stripos($H['content-disposition'] ?? '', 'attachment') === false) { $text[] = to_utf8($data, hparam($ct, 'charset')); return; }
    if (strpos($ct, 'text/html') === 0) { $html[] = to_utf8($data, hparam($ct, 'charset')); return; }
}

[$head] = split_head_body($raw);
$H = parse_headers($head);
$from = hdr_decode($H['from'] ?? '');
$fromEmail = preg_match('/[\w.+\-]+@[\w\-]+(\.[\w\-]+)+/', $from, $m) ? strtolower($m[0]) : '';
// Saját magunknak küldött levelek (visszaigazolások) és automatikus válaszok kihagyása
$subject = hdr_decode($H['subject'] ?? '');
if ($fromEmail === strtolower(FROM_EMAIL) || stripos($H['auto-submitted'] ?? '', 'auto-') === 0 || preg_match('/mailer-daemon|postmaster/i', $fromEmail)
    || stripos($subject, 'SZEDÉSLISTA') !== false || preg_match('/^(automatic reply|automatikus válasz|out of office|házon kívül)/iu', $subject)) { elog('kihagyva: ' . $fromEmail . ' – ' . $subject); exit(0); }

$text = []; $html = []; $imgs = [];
walk($raw, $text, $html, $imgs);
$body = trim(implode("\n\n", $text));
if ($body === '' && $html) {
    $hb = preg_replace('#<(script|style)[^>]*>.*?</\1>#is', '', implode("\n", $html));
    $hb = preg_replace('#<br\s*/?>|</p>|</div>|</tr>|</li>#i', "\n", $hb);
    $body = trim(html_entity_decode(strip_tags($hb), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $body = preg_replace("/\n{3,}/", "\n\n", $body);
}

/** A válaszlevélből csak az új rész kell (az idézett eredetit levágjuk) */
function strip_quote(string $t): string {
    $lines = preg_split("/\r?\n/", $t); $out = [];
    foreach ($lines as $l) {
        if (preg_match('/^\s*>/', $l)) break;
        if (preg_match('/^(On .+wrote:|.+ írta:|-{2,}\s*Original Message|-{2,}\s*Eredeti üzenet|From:\s|Feladó:\s)/iu', trim($l))) break;
        $out[] = $l;
    }
    return trim(implode("\n", $out));
}
$saveImages = function (string $id) use ($imgs): array {
    $files = [];
    foreach (array_slice($imgs, 0, 6) as $i => $bin) {
        $fn = $id . '-' . ($i + 1) . '.jpg';
        if (function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($bin))) { imagejpeg($im, inbox_dir() . '/' . $fn, 88); imagedestroy($im); $files[] = $fn; }
    }
    return $files;
};

// ---------- Válasz a pontosító kérdéseinkre: a meglévő tételhez kötjük ----------
if (preg_match('/\[#([0-9]{6}-[0-9]{6}-[a-f0-9]{5})\]/', $subject, $mm) && ($orig = inbox_load($mm[1]))) {
    $reply = strip_quote($body);
    $orig['replies'][] = ['date' => date('c'), 'from' => mb_substr($from, 0, 200), 'text' => mb_substr($reply !== '' ? $reply : $body, 0, 20000), 'files' => $saveImages($orig['id'] . '-r' . count((array)($orig['replies'] ?? [])))];
    foreach (end($orig['replies'])['files'] as $f) $orig['files'][] = $f;
    $orig['hasReply'] = true;
    if (($orig['status'] ?? '') === 'new' && ai_key() !== '') inbox_parse($orig);
    inbox_save($orig);
    m_send_ai_notice($orig, 'reply');
    if (function_exists('push_notify')) push_notify('Válasz érkezett · ' . (($orig['parsed']['company'] ?? '') ?: $fromEmail), 'A vevő válaszolt a „megkaptuk” levelünkre.', 'inbox/' . $orig['id'], 'inbox-' . $orig['id']);
    elog('válasz: ' . $orig['id'] . ' (' . $fromEmail . ')');
    exit(0);
}

$id = date('ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 5);
$item = [
    'id' => $id, 'source' => 'email', 'status' => 'new', 'receivedAt' => date('c'),
    'from' => mb_substr($from, 0, 200), 'fromEmail' => $fromEmail,
    'subject' => mb_substr($subject, 0, 300), 'date' => $H['date'] ?? '',
    'text' => mb_substr($body, 0, 50000), 'files' => $saveImages($id), 'parsed' => null, 'parseError' => '', 'replies' => [],
];
if (ai_key() !== '') inbox_parse($item); else $item['parseError'] = 'Az AI nincs bekapcsolva, a rendelést kézzel kell felvinni.';
$n = count($item['parsed']['items'] ?? []);
inbox_save($item);
// Értesítések: nekünk (info@), és a vevőnek, hogy megkaptuk és átnézzük (a kérdésekkel)
if ($n > 0 || $item['parseError'] !== '') {
    m_send_ai_notice($item, 'new');
    $nq = count($item['parsed']['questions'] ?? []);
    if (function_exists('push_notify')) push_notify('Új e-mailes rendelés · ' . (($item['parsed']['company'] ?? '') ?: $fromEmail),
        $item['parseError'] !== '' ? 'Az AI nem tudta kiolvasni – nyisd meg és vidd fel kézzel.'
            : $n . ' tétel' . ($nq ? ' · ' . $nq . ' kérdés' : ' · kész az elfogadásra') . ' – jóváhagyásra vár', 'inbox/' . $id, 'inbox-' . $id);
}
if ($n > 0) { $item['pendingMailAt'] = m_send_pending($item) ? date('c') : ''; inbox_save($item); }
elog('mentve: ' . $id . ' (' . $fromEmail . ', ' . $n . ' tétel' . ($item['parseError'] ? ', AI: ' . $item['parseError'] : '') . ')');
exit(0);
