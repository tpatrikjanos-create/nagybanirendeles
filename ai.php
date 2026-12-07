<?php
/**
 * Nagybani Gastro – AI rendelésfelvétel a vevői oldalnak.
 *   status – be van-e kapcsolva az AI
 *   chat   – csevegés / hangos rendelés: {messages:[{role:"user"|"assistant", text}]}
 *   photo  – fotóról kiolvasás: {image:"data:image/jpeg;base64,..."}
 * A válasz mindig a terméklistához igazított tételeket adja vissza; a kosárba a vevő teszi be, ellenőrzés után.
 */
require __DIR__ . '/ai-lib.php';
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

const AI_ALLOWED_ORIGINS = ['https://nagybanigastro.hu', 'https://www.nagybanigastro.hu', 'https://tpatrikjanos-create.github.io'];
const AI_IP_LIMIT  = 60;      // kérés ...
const AI_IP_WINDOW = 3600;    // ... óránként egy IP-címről

function jout(int $code, array $b): void { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE); exit; }

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $host = parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '');
    $same = strcasecmp($host, (string)($_SERVER['HTTP_HOST'] ?? '')) === 0;
    if (!$same && !in_array($origin, AI_ALLOWED_ORIGINS, true)) jout(403, ['ok' => false, 'error' => 'Nem engedélyezett eredet.']);
    header('Access-Control-Allow-Origin: ' . $origin); header('Vary: Origin');
    header('Access-Control-Allow-Methods: POST, OPTIONS'); header('Access-Control-Allow-Headers: Content-Type');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') jout(405, ['ok' => false, 'error' => 'Csak POST.']);

$raw = (string)file_get_contents('php://input');
if (strlen($raw) > 9 * 1024 * 1024) jout(413, ['ok' => false, 'error' => 'Túl nagy kérés.']);
$in = json_decode($raw, true);
if (!is_array($in)) jout(400, ['ok' => false, 'error' => 'Hibás kérés.']);
$action = (string)($in['action'] ?? '');

if ($action === 'status') jout(200, ['ok' => true, 'enabled' => ai_key() !== '' && ai_products()]);
if (ai_key() === '') jout(503, ['ok' => false, 'error' => 'Az AI-rendelés még nincs bekapcsolva.']);

// ---- IP-korlát ----
if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0750, true);
$fh = fopen(DATA_DIR . '/ai-ratelimit.json', 'c+');
if ($fh && flock($fh, LOCK_EX)) {
    $rl = json_decode(stream_get_contents($fh) ?: '{}', true) ?: []; $now = time();
    foreach ($rl as $k => $ts) { $rl[$k] = array_values(array_filter($ts, fn($t) => $now - $t < AI_IP_WINDOW)); if (!$rl[$k]) unset($rl[$k]); }
    $key = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? 'x');
    if (count($rl[$key] ?? []) >= AI_IP_LIMIT) { flock($fh, LOCK_UN); fclose($fh); jout(429, ['ok' => false, 'error' => 'Túl sok kérés. Próbálja újra később, vagy hívjon minket: +36 70 7729 373.']); }
    $rl[$key][] = $now; ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($rl)); flock($fh, LOCK_UN); fclose($fh);
}

if ($action === 'chat') {
    $msgs = [];
    foreach (array_slice((array)($in['messages'] ?? []), -30) as $m) {
        $role = ($m['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
        $text = mb_substr(trim((string)($m['text'] ?? '')), 0, 2000);
        if ($text === '') continue;
        if ($msgs && end($msgs)['role'] === $role) { $msgs[count($msgs) - 1]['content'] .= "\n" . $text; continue; }
        $msgs[] = ['role' => $role, 'content' => $text];
    }
    if (!$msgs || $msgs[0]['role'] !== 'user') array_unshift($msgs, ['role' => 'user', 'content' => 'Szia, rendelni szeretnék.']);
    if (end($msgs)['role'] !== 'user') jout(400, ['ok' => false, 'error' => 'Hiányzó üzenet.']);
    $r = ai_call(ai_system('chat'), $msgs, 2500);
    if (!$r['ok']) jout(502, $r);
    jout(200, ['ok' => true] + ai_clean_items($r['data'], 'chat'));
}

if ($action === 'photo') {
    $img = (string)($in['image'] ?? '');
    if (!preg_match('#^data:image/[a-z+]+;base64,#', $img)) jout(422, ['ok' => false, 'error' => 'Hiányzó kép.']);
    $bin = base64_decode(substr($img, strpos($img, ',') + 1), true);
    if ($bin === false || strlen($bin) < 1000) jout(422, ['ok' => false, 'error' => 'A képet nem sikerült beolvasni.']);
    $block = ai_image_block($bin);
    if (!$block) jout(413, ['ok' => false, 'error' => 'A kép túl nagy.']);
    $r = ai_call(ai_system('photo'), [['role' => 'user', 'content' => [$block, ['type' => 'text', 'text' => 'Olvasd ki erről a képről a rendelést.']]]], 4000);
    if (!$r['ok']) jout(502, $r);
    jout(200, ['ok' => true] + ai_clean_items($r['data'], 'photo'));
}

jout(400, ['ok' => false, 'error' => 'Ismeretlen művelet.']);
