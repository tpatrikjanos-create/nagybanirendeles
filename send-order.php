<?php
/**
 * Nagybani Gastro – rendelés fogadása és visszaigazoló e-mail
 *
 * Feltöltés: az index.html mellé (cPanel → Fájlkezelő → public_html).
 * A szkript első futáskor létrehozza a "rendelesek" mappát (rendelésszám-számláló,
 * napló, korlátozás), és lezárja a böngészős hozzáférés elől.
 *
 * Előfeltétel: a rendeles@nagybanigastro.hu cím létezik a cPanelben,
 * és az Email Deliverability menüben az SPF/DKIM rendben van ("Repair").
 */

// ================= Beállítások =================
defined('FROM_EMAIL') || define('FROM_EMAIL', 'rendeles@nagybanigastro.hu');
defined('FROM_NAME') || define('FROM_NAME', 'Nagybani Gastro Zrt.');
defined('NOTIFY_EMAIL') || define('NOTIFY_EMAIL', 'info@nagybanigastro.hu');  // értesítő a cégnek minden új rendelésről
const ALLOWED_ORIGINS = [
    'https://nagybanigastro.hu',
    'https://www.nagybanigastro.hu',
    'https://tpatrikjanos-create.github.io',   // GitHub Pages
];
defined('TURNSTILE_SECRET') || define('TURNSTILE_SECRET', '');      // Cloudflare Turnstile titkos kulcs (ha az index.html-ben a site key ki van töltve)
defined('TZ') || define('TZ', 'Europe/Budapest');
defined('CUTOFF_HOUR') || define('CUTOFF_HOUR', 13);          // tisztított áru: 13:00-ig leadva másnapra, utána holnaputánra
defined('MAX_ITEMS') || define('MAX_ITEMS', 200);
defined('IP_LIMIT') || define('IP_LIMIT', 5);           // ennyi rendelés ...
defined('IP_WINDOW') || define('IP_WINDOW', 600);         // ... ennyi másodperc alatt egy IP-címről
defined('DATA_DIR') || define('DATA_DIR', __DIR__ . '/rendelesek');
// ==============================================

date_default_timezone_set(TZ);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

// Belső hívás: az admin.php az elfogadott e-mailes / fotós rendelést ezen a szkripten keresztül rögzíti.
$INTERNAL = isset($GLOBALS['NB_INTERNAL_ORDER']) && is_array($GLOBALS['NB_INTERNAL_ORDER']);

if (!function_exists('out')) {
    function out(int $code, array $body): void {
        http_response_code($code);
        echo json_encode($body, JSON_UNESCAPED_UNICODE);
        exit;
    }
}
if (!function_exists('fail')) {
    function fail(int $code, string $msg, string $field = ''): void {
        out($code, ['ok' => false, 'error' => $msg] + ($field ? ['field' => $field] : []));
    }
}
if (!$INTERNAL):

// ---- CORS ----
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$sameOrigin = $origin !== '' && strcasecmp((string)parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : ''), (string)($_SERVER['HTTP_HOST'] ?? '')) === 0;
if ($origin !== '') {
    if (!$sameOrigin && !in_array($origin, ALLOWED_ORIGINS, true)) fail(403, 'Nem engedélyezett eredet.');
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
}
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method === 'OPTIONS') { http_response_code(204); exit; }
if ($method !== 'POST') fail(405, 'Csak POST engedélyezett.');

endif;

// ---- Adatmappa (védett) ----
if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0750, true);
if (!is_file(DATA_DIR . '/.htaccess')) @file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\nDeny from all\n");

// ---- Bemenet ----
$ip = $_SERVER['REMOTE_ADDR'] ?? 'x';
if ($INTERNAL) { $data = $GLOBALS['NB_INTERNAL_ORDER']; goto fields; }
$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > 100000) fail(413, 'Túl nagy kérés.');
$data = json_decode($raw, true);
if (!is_array($data)) fail(400, 'Hibás kérés.');

// Csapdamező: ember nem tölti ki. Robotnak "sikert" mondunk, de nem csinálunk semmit.
if (trim((string)($data['website'] ?? '')) !== '') out(200, ['ok' => true, 'orderNo' => 'NB-0000']);

// ---- IP-korlát ----
$ip = $_SERVER['REMOTE_ADDR'] ?? 'x';
$rlFile = DATA_DIR . '/ratelimit.json';
$fh = fopen($rlFile, 'c+');
if ($fh && flock($fh, LOCK_EX)) {
    $rl = json_decode(stream_get_contents($fh) ?: '{}', true) ?: [];
    $now = time();
    foreach ($rl as $k => $ts) { $rl[$k] = array_values(array_filter($ts, fn($t) => $now - $t < IP_WINDOW)); if (!$rl[$k]) unset($rl[$k]); }
    $key = hash('sha256', $ip);
    if (count($rl[$key] ?? []) >= IP_LIMIT) { flock($fh, LOCK_UN); fclose($fh); fail(429, 'Túl sok rendelés rövid idő alatt. Próbálja újra pár perc múlva, vagy hívjon minket: +36 70 7729 373.'); }
    $rl[$key][] = $now;
    ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($rl));
    flock($fh, LOCK_UN); fclose($fh);
}

// ---- Turnstile (ha be van állítva) ----
if (TURNSTILE_SECRET !== '') {
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'timeout' => 8,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => http_build_query(['secret' => TURNSTILE_SECRET, 'response' => (string)($data['turnstile'] ?? ''), 'remoteip' => $ip]),
    ]]);
    $v = json_decode((string)@file_get_contents('https://challenges.cloudflare.com/turnstile/v0/siteverify', false, $ctx), true);
    if (empty($v['success'])) fail(403, 'Az ellenőrzés nem sikerült. Frissítse az oldalt, és próbálja újra.');
}

// ---- Mezők ----
fields:
$company = trim((string)($data['company'] ?? ''));
$email   = trim((string)($data['email'] ?? ''));
$date    = (string)($data['deliveryDate'] ?? '');
$time    = (string)($data['arriveFrom'] ?? '');
$hasKey  = !empty($data['hasKey']);          // "kulcsunk van": bármikor hozhatjuk, időpont nem kell
if ($hasKey && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) $time = '';
$items   = $data['items'] ?? [];

if ($company === '' || mb_strlen($company) > 150 || preg_match('/[\r\n]/', $company)) fail(422, 'Adja meg a cég nevét.', 'company');
if (!($INTERNAL && $email === '') && (!filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $email))) fail(422, 'Hibás e-mail cím.', 'email');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date))               fail(422, 'Hibás dátum.', 'date');
if (!$hasKey && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time))                  fail(422, 'Hibás időpont.', 'time');
if (!is_array($items) || !$items || count($items) > MAX_ITEMS)                      fail(422, 'Hibás tétellista.', 'cart');
$PAY = ['kártya' => 'Kártya', 'készpénz' => 'Készpénz', 'átutalás' => 'Átutalás'];
$payment = (string)($data['payment'] ?? '');
if (!isset($PAY[$payment])) $payment = '';
$source = in_array($data['source'] ?? '', ['web', 'email', 'photo', 'chat', 'voice', 'admin'], true) ? $data['source'] : 'web';

$clean = []; $hasCleaned = false;
foreach ($items as $it) {
    $name = trim((string)($it['name'] ?? ''));
    $unit = trim((string)($it['unit'] ?? ''));
    $qty  = (float)($it['qty'] ?? 0);
    if ($name === '' || $qty <= 0 || $qty > 9999 || mb_strlen($name) > 160 || mb_strlen($unit) > 20) continue;
    $isCleaned = !empty($it['cleaned']);
    $hasCleaned = $hasCleaned || $isCleaned;
    $one = fn($k, $n) => preg_replace('/\s+/u', ' ', mb_substr(trim((string)($it[$k] ?? '')), 0, $n));
    $clean[] = [
        'name' => $name, 'product' => $one('product', 120) ?: $name, 'variant' => $one('variant', 40),
        'category' => $one('category', 60) ?: 'Egyéb', 'unit' => $unit, 'qty' => $qty,
        'cleaned' => $isCleaned, 'note' => $one('note', 120), 'custom' => !empty($it['custom']),
    ];
}
if (!$clean) fail(422, 'Nincs érvényes tétel.', 'cart');

// ---- Szállítási nap ellenőrzése (budapesti idő) ----
$today = new DateTimeImmutable('today');
$hour  = (int)(new DateTimeImmutable('now'))->format('G');
$min   = $hasCleaned ? $today->modify($hour < CUTOFF_HOUR ? '+1 day' : '+2 days') : $today;
while ($min->format('w') === '0') $min = $min->modify('+1 day');
$req = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
if ($req->format('w') === '0' && !$INTERNAL) fail(422, 'Vasárnap nem szállítunk. Válasszon másik napot.', 'date');
if ($req < $min && !$INTERNAL) {
    $msg = $hasCleaned
        ? 'A tisztított áru 13:00 után legkorábban holnaputánra kérhető. Válasszon későbbi napot.'
        : 'Ez a nap már nem választható.';
    fail(422, $msg, 'date');
}
if ($req > $today->modify('+60 days')) fail(422, 'Legfeljebb 60 nappal előre lehet rendelni.', 'date');

// ---- Rendelésszám ----
$orderNo = 'NB-' . date('ymd-His');
$cf = fopen(DATA_DIR . '/counter.txt', 'c+');
if ($cf && flock($cf, LOCK_EX)) {
    $n = (int)stream_get_contents($cf) + 1;
    ftruncate($cf, 0); rewind($cf); fwrite($cf, (string)$n);
    flock($cf, LOCK_UN); fclose($cf);
    $orderNo = 'NB-' . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
}


// ---- Napló (biztonsági másolat a Firebase mellé) ----
@file_put_contents(DATA_DIR . '/orders.jsonl', json_encode([
    'orderNo' => $orderNo, 'at' => date('c'), 'company' => $company, 'email' => $email,
    'deliveryDate' => $date, 'arriveFrom' => $time, 'hasKey' => $hasKey, 'payment' => $payment, 'source' => $source,
    'items' => $clean, 'ip' => hash('sha256', $ip),
], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);

// =====================================================================
//  E-MAILEK (mail-lib.php: a rendelőfelület üveg-arculata) + SZEDÉSLISTA (picklist.php)
// =====================================================================
require_once __DIR__ . '/mail-lib.php';
$h = 'm_h'; $fmtQty = 'm_qty';
$dateLong  = m_day($date, true);
$dateShort = m_day($date);
$placedAt  = m_day(date('Y-m-d')) . ' ' . date('H:i');
$payLabel  = $payment !== '' ? $PAY[$payment] : '';
$arrive    = m_arrive(['hasKey' => $hasKey, 'arriveFrom' => $time]);          // "07:00 órától" / "Kulcs van – bármikor hozhatjuk"
$arriveS   = m_arrive(['hasKey' => $hasKey, 'arriveFrom' => $time], false);
$SOURCE = ['web' => 'Webes rendelés', 'email' => 'E-mailes rendelés', 'photo' => 'Fotóról kiolvasott rendelés',
           'chat' => 'AI-csevegős rendelés', 'voice' => 'Szóban leadott rendelés', 'admin' => 'Admin rögzítette'];
$groups = [];
foreach ($clean as $it) $groups[$it['category']][] = $it;
$cleanedCount = count(array_filter($clean, fn($i) => $i['cleaned']));
$customCount  = count(array_filter($clean, fn($i) => $i['custom']));
$noteCount    = count(array_filter($clean, fn($i) => $i['note'] !== ''));
$tick = fn($t) => '<tr><td style="padding:3px 10px 3px 0;vertical-align:top;color:' . M_GREEN . ';font-weight:800">✓</td><td style="padding:3px 0">' . $t . '</td></tr>';

// ---------- 1) Vevő levele ----------
$heroInner = '<div style="font-size:15px;color:' . M_MUTED . '">Kedves Partnerünk!</div>'
  . '<div style="font-size:26px;line-height:1.15;font-weight:800;letter-spacing:-.5px;color:' . M_INK . ';margin:6px 0 8px">' . ($INTERNAL ? 'Rendelését elfogadtuk – érkezünk!' : 'A megrendelését rögzítettük! Köszönjük!') . '</div>'
  . '<div style="font-size:14.5px;line-height:1.5;color:' . M_MUTED . '">Az alábbiakban összefoglaltuk, mit és mikorra kért. Ha valamit módosítana, válaszoljon erre a levélre, vagy hívjon minket.</div>'
  . '<div style="margin-top:14px">' . m_truck(200) . '</div>';
$summary = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:-5px">'
  . '<tr>' . m_cell('Konyha', m_h($company)) . m_cell('Rendelésszám', m_h($orderNo)) . '</tr>'
  . '<tr>' . m_cell('Szállítás napja', m_h($dateLong), M_GREEN, '#ffffff') . m_cell('Érkezés az áruval', m_h($arrive), '#fde9b0', '#5c4300') . '</tr>'
  . '<tr>' . m_cell('Fizetés', $payLabel !== '' ? m_h($payLabel) : '<span style="font-weight:600;color:' . M_MUTED . '">Nem adta meg</span>') . m_cell('Leadva', m_h($placedAt)) . '</tr></table>';
$tips = m_h2('Jó tudni') . '<table role="presentation" cellspacing="0" cellpadding="0" style="font-size:14px;line-height:1.5;color:' . M_MUTED . ';margin-top:8px">'
  . $tick('Módosítás vagy kérdés esetén válaszoljon erre a levélre, vagy hívja a <a href="tel:+36707729373" style="color:' . M_GREEN_D . ';font-weight:800;text-decoration:none">' . PHONE . '</a> számot.')
  . ($cleanedCount ? $tick('A tisztított, konyhakész árut 13:00-ig leadva másnapra, utána holnaputánra tudjuk szállítani.') : '')
  . ($customCount ? $tick('A listában nem szereplő tételekkel kapcsolatban hamarosan keressük.') : '')
  . $tick('Vasárnap nem szállítunk.') . '</table>';
$html = m_wrap("Rendelés rögzítve: $company, $dateShort, $arrive. Rendelésszám: $orderNo",
    m_header(m_pill(m_h($orderNo), M_MINT, M_GREEN_D))
  . m_card($heroInner, '24px', 'background:#f4f8f1;')
  . m_card($summary, '17px')
  . m_card(m_h2('Rendelt tételek', '(' . count($clean) . ')') . m_items($clean), '20px 22px 12px')
  . m_card($tips)
  . m_card(m_sign()),
  'Ezt a levelet azért kapta, mert rendelést adott le a Nagybani Gastro ' . ($INTERNAL ? 'címére.' : 'rendelési felületén.'));
$text = "Kedves Partnerünk!\n\n" . ($INTERNAL ? 'Rendelését elfogadtuk – érkezünk!' : 'A megrendelését rögzítettük! Köszönjük!') . "\n\n"
      . "Rendelésszám: $orderNo\nKonyha: $company\nSzállítás napja: $dateLong\nÉrkezés az áruval: $arrive\n"
      . 'Fizetés: ' . ($payLabel !== '' ? $payLabel : 'nem adta meg') . "\nLeadva: $placedAt\n\nRendelt tételek:\n" . m_items_text($clean)
      . "\nMódosítás vagy kérdés esetén válaszoljon erre a levélre, vagy hívja a " . PHONE . " számot.\nVasárnap nem szállítunk.\n\nÜdvözlettel,\nNagybani Gastro Zrt.\n";

// ---------- 2) Belső értesítő (info@) ----------
$alert = fn($t, $bg, $fg) => '<div style="margin:0 0 8px;padding:11px 14px;border-radius:16px;background:' . $bg . ';color:' . $fg . ';font-size:14px;font-weight:800">' . $t . '</div>';
$alerts = ($cleanedCount ? $alert($cleanedCount . ' tisztított tétel – előkészítendő.', '#e3f1f5', '#2b6f85') : '')
        . ($customCount ? $alert($customCount . ' tétel nincs a listában – egyeztetni kell a vevővel.', '#fdeedd', '#9a5a1c') : '')
        . ($noteCount ? $alert($noteCount . ' tételhez megjegyzést írt.', '#fff4d6', '#7a5a00') : '');
$topInner = '<div style="font-size:12.5px;font-weight:800;color:#a9d79b">' . m_h($SOURCE[$source]) . ' · ' . m_h($orderNo) . '</div>'
  . '<div style="font-size:30px;line-height:1.1;font-weight:800;letter-spacing:-.6px;color:#ffffff;margin:6px 0 14px">' . m_h($company) . '</div>'
  . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:-4px"><tr>'
  . '<td style="padding:4px"><div style="background:' . M_GREEN . ';border-radius:16px;padding:10px 12px"><div style="font-size:11.5px;font-weight:800;color:#d9f0d2">Szállítás</div><div style="font-size:17px;font-weight:800;color:#fff;margin-top:2px">' . m_h($dateShort) . '</div></div></td>'
  . '<td style="padding:4px"><div style="background:#f5c22c;border-radius:16px;padding:10px 12px"><div style="font-size:11.5px;font-weight:800;color:#5c4300">Érkezés</div><div style="font-size:17px;font-weight:800;color:#17210f;margin-top:2px">' . m_h($arriveS) . '</div></div></td>'
  . '<td style="padding:4px"><div style="background:#ffffff;border-radius:16px;padding:10px 12px"><div style="font-size:11.5px;font-weight:800;color:' . M_MUTED . '">Fizetés</div><div style="font-size:17px;font-weight:800;color:#17210f;margin-top:2px">' . ($payLabel !== '' ? m_h($payLabel) : '–') . '</div></div></td>'
  . '</tr></table>';
$meta = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="font-size:14px;color:' . M_MUTED . '">'
  . '<tr><td style="padding:4px 0">Vevő e-mail</td><td align="right">' . ($email !== '' ? '<a href="mailto:' . m_h($email) . '?subject=' . rawurlencode("Rendelés $orderNo") . '" style="color:' . M_GREEN_D . ';font-weight:800;text-decoration:none">' . m_h($email) . '</a>' : '–') . '</td></tr>'
  . '<tr><td style="padding:4px 0">Leadva</td><td align="right" style="color:#17210f;font-weight:700">' . m_h($placedAt) . '</td></tr>'
  . '<tr><td style="padding:4px 0">Tételek</td><td align="right" style="color:#17210f;font-weight:800">' . count($clean) . ' tétel, ' . count($groups) . ' kategória</td></tr></table>';
$htmlInternal = m_wrap("$company · $dateShort $arriveS · " . count($clean) . ' tétel',
    m_header(m_pill('ÚJ RENDELÉS', M_GREEN, '#ffffff'))
  . m_card($topInner, '22px', 'background:#17210f;border-color:#17210f;')
  . m_card($meta . ($alerts ? '<div style="height:12px"></div>' . $alerts : ''), '16px 22px')
  . m_card(m_h2('Összekészítendő') . m_items($clean, true), '18px 22px 10px'),
  'A szedéslista PDF-ben külön levélben megy (' . PICKLIST_EMAIL . '). A „Válasz” gombbal közvetlenül a vevőnek ír.');
$textInternal = "ÚJ RENDELÉS – $orderNo (" . $SOURCE[$source] . ")\n\n$company\nSzállítás: $dateShort\nÉrkezés: $arrive\n"
  . 'Fizetés: ' . ($payLabel !== '' ? $payLabel : '–') . "\nVevő e-mail: $email\nLeadva: $placedAt\n" . m_items_text($clean, '[ ] ');

// ---------- 3) Szedéslista PDF a rendeles@ címre ----------
$orderRec = ['orderNo' => $orderNo, 'at' => date('c'), 'company' => $company, 'email' => $email, 'deliveryDate' => $date, 'arriveFrom' => $time, 'hasKey' => $hasKey,
             'payment' => $payment, 'source' => $source, 'items' => $clean];
if (PICKLIST_EMAIL !== '' && is_file(__DIR__ . '/picklist.php')) {
    try {
        require_once __DIR__ . '/picklist.php';
        pl_send($orderRec);
    } catch (Throwable $e) { error_log('send-order.php: szedéslista hiba: ' . $e->getMessage()); }
}

$noMail = $INTERNAL && !empty($data['noMail']);     // a rendeléskezelőben "e-mail nélkül" fogadták el
$sent = ($email === '' || $noMail) ? true : m_send($email, ($INTERNAL ? "Rendelését elfogadtuk ($orderNo)" : "Megrendelését rögzítettük ($orderNo)") . ' – Nagybani Gastro', $text, $html, FROM_EMAIL, m_imgs(true), [],
    ['kind' => 'confirm', 'ref' => [$orderNo, (string)($data['inboxId'] ?? '')], 'company' => $company]);
if (NOTIFY_EMAIL !== '') m_send(NOTIFY_EMAIL, "Új rendelés · $company · $dateShort $arriveS · $orderNo", $textInternal, $htmlInternal, $email ?: FROM_EMAIL, m_imgs(false), [],
    ['kind' => 'order', 'ref' => [$orderNo, (string)($data['inboxId'] ?? '')], 'company' => $company]);
if (!$INTERNAL && is_file(__DIR__ . '/push-lib.php')) {    // értesítés a rendeléskezelő appba (az elfogadott AI-rendelésről már szólt)
    require_once __DIR__ . '/push-lib.php';
    push_notify('Új rendelés · ' . $company, $SOURCE[$source] . ' · ' . $dateShort . ' · ' . $arriveS . ' · ' . count($clean) . ' tétel', 'osszesito/' . $date, 'order-' . $orderNo);
}
if (!$sent) {
    error_log("send-order.php: mail() sikertelen ($orderNo, $email)");
    out(200, ['ok' => false, 'orderNo' => $orderNo, 'error' => 'Az e-mail küldése nem sikerült.']);
}
out(200, ['ok' => true, 'orderNo' => $orderNo]);
