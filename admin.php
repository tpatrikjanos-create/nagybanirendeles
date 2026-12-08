<?php
/**
 * Nagybani Gastro – rendeléskezelő (kezelo.html) és fejlesztői mód (fejleszto.html) szerveroldala
 *
 * Két szerepkör:  "ops" = rendeléskezelő (Beérkezett, Összesítő, Szedés) – a rendeléskezelő VAGY a fejlesztői jelszóval
 *                 "dev" = fejlesztői mód (termékek, képek, AI, beállítások) – csak a fejlesztői jelszóval
 *
 * Műveletek (POST):
 *   pick_*         – digitális szedés (rendelésenként, tételenként: kiszedve / hiány / pótolva / ellenőrizve / mért kg)
 *   picklist_pdf / picklist_send – szedéslista PDF letöltése / újraküldése
 *   staff_password – a rendeléskezelő jelszavának beállítása (fejlesztői módból)
 *   status         – van-e már jelszó beállítva
 *   setup          – első belépéskor a jelszó beállítása (csak ha még nincs)
 *   login          – belépés jelszóval, visszaad egy 12 órás belépési kulcsot
 *   save           – a terméklista mentése (catalog.json), előtte biztonsági másolat
 *   upload         – termékkép feltöltése (a "kepek" mappába, átméretezve)
 *   ai_status / ai_key – Claude API-kulcs (AI rendelésfelvétel) állapota és mentése
 *   inbox_*        – beérkezett e-mailes / fotós rendelések: lista, megnyitás, kép, új (beillesztés/fotó), újraelemzés, elfogadás, elutasítás
 *   summary        – összesítő egy szállítási napra (termékenként és konyhánként)
 *   alias          – konyhanevek összevonása az összesítőben;  order_cancel – rendelés kivétele az összesítőből
 *   pexels_status  – be van-e állítva a Pexels API-kulcs
 *   pexels_key     – a Pexels API-kulcs mentése (a rendelesek/admin.json-ba, a weboldalban nem látszik)
 *   pexels_search  – fotók keresése a Pexelsen (ingyenes, kereskedelmi célra is használható képek)
 *   pexels_pick    – a kiválasztott Pexels-fotó letöltése, négyzetesre vágása és mentése a "kepek" mappába
 *
 * A jelszó a "rendelesek/admin.json" fájlban van, titkosítva (hash).
 * Elfelejtett jelszó: a cPanel Fájlkezelőben töröld a rendelesek/admin.json fájlt,
 * és a következő megnyitáskor új jelszót állíthatsz be.
 */

const DATA_DIR    = __DIR__ . '/rendelesek';
const IMG_DIR     = __DIR__ . '/kepek';
const CATALOG     = __DIR__ . '/catalog.json';
const TOKEN_TTL   = 12 * 3600;
const MAX_UPLOAD  = 8 * 1024 * 1024;   // 8 MB
const IMG_MAX_PX  = 900;

date_default_timezone_set('Europe/Budapest');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function out(int $code, array $body): void { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; }
function fail(int $code, string $msg): void { out($code, ['ok' => false, 'error' => $msg]); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail(405, 'Csak POST engedélyezett.');

// Csak saját domainről
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $host = parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '');
    if (strcasecmp($host, (string)($_SERVER['HTTP_HOST'] ?? '')) !== 0) fail(403, 'Nem engedélyezett eredet.');
}

if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0750, true);
if (!is_file(DATA_DIR . '/.htaccess')) @file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\nDeny from all\n");
if (!is_dir(IMG_DIR)) @mkdir(IMG_DIR, 0755, true);

$cfgFile = DATA_DIR . '/admin.json';
$cfg = is_file($cfgFile) ? (json_decode((string)file_get_contents($cfgFile), true) ?: []) : [];
function save_cfg(array $c): void { global $cfgFile; file_put_contents($cfgFile, json_encode($c), LOCK_EX); @chmod($cfgFile, 0600); }

function make_token(array $cfg, string $role = 'dev'): string {
    $exp = time() + TOKEN_TTL;
    return $exp . '.' . $role . '.' . hash_hmac('sha256', $exp . '.' . $role, $cfg['secret']);
}
/** Visszaadja a szerepkört ("dev" / "ops"), vagy üres szöveget, ha érvénytelen. */
function check_token(array $cfg, string $t): string {
    if (empty($cfg['secret'])) return '';
    $p = explode('.', $t);
    if (count($p) === 2) { [$exp, $sig] = $p; $role = 'dev'; $msg = $exp; }          // régi formátum
    elseif (count($p) === 3) { [$exp, $role, $sig] = $p; $msg = $exp . '.' . $role; }
    else return '';
    if (!ctype_digit($exp) || (int)$exp <= time() || !in_array($role, ['dev', 'ops'], true)) return '';
    return hash_equals(hash_hmac('sha256', $msg, $cfg['secret']), $sig) ? $role : '';
}
function throttle(string $bucket, int $max, int $window): void {
    $f = DATA_DIR . '/admin-throttle.json';
    $fh = fopen($f, 'c+'); if (!$fh || !flock($fh, LOCK_EX)) return;
    $d = json_decode(stream_get_contents($fh) ?: '{}', true) ?: [];
    $now = time(); $k = hash('sha256', $bucket . ($_SERVER['REMOTE_ADDR'] ?? ''));
    $d[$k] = array_values(array_filter($d[$k] ?? [], fn($t) => $now - $t < $window));
    $over = count($d[$k]) >= $max;
    if (!$over) $d[$k][] = $now;
    ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($d)); flock($fh, LOCK_UN); fclose($fh);
    if ($over) fail(429, 'Túl sok próbálkozás. Várj 10 percet.');
}

/** Kép négyzetesre vágása középről, kicsinyítése és mentése a kepek mappába. Visszaadja az útvonalat. */
function save_square(string $bin, string $id): string {
    $src = @imagecreatefromstring($bin);
    if (!$src) fail(415, 'A képet nem sikerült beolvasni.');
    if (!is_dir(IMG_DIR)) @mkdir(IMG_DIR, 0755, true);
    $w = imagesx($src); $h = imagesy($src); $side = min($w, $h);
    $size = min(IMG_MAX_PX, $side);
    $dst = imagecreatetruecolor($size, $size);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagecopyresampled($dst, $src, 0, 0, (int)(($w - $side) / 2), (int)(($h - $side) / 2), $size, $size, $side, $side);
    $name = $id . '-' . substr(bin2hex(random_bytes(4)), 0, 6);
    $useWebp = function_exists('imagewebp');
    $path = 'kepek/' . $name . ($useWebp ? '.webp' : '.jpg');
    $ok = $useWebp ? imagewebp($dst, __DIR__ . '/' . $path, 82) : imagejpeg($dst, __DIR__ . '/' . $path, 85);
    imagedestroy($src); imagedestroy($dst);
    if (!$ok) fail(500, 'A képet nem sikerült menteni.');
    return $path;
}

/** Egyszerű HTTPS GET (curl, ha van; különben file_get_contents). */
function http_get(string $url, array $headers = [], int $max = MAX_UPLOAD): array {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => $headers, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'NagybaniGastro/1.0']);
        $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
        return [$code, $body === false ? '' : substr((string)$body, 0, $max + 1)];
    }
    $ctx = stream_context_create(['http' => ['timeout' => 25, 'header' => implode("\r\n", array_merge($headers, ['User-Agent: NagybaniGastro/1.0'])), 'ignore_errors' => true]]);
    $body = @file_get_contents($url, false, $ctx, 0, $max + 1);
    $code = 0;
    foreach ($http_response_header ?? [] as $hl) if (preg_match('#^HTTP/\S+\s+(\d+)#', $hl, $m)) $code = (int)$m[1];
    return [$code, (string)$body];
}
function pexels(string $path, array $cfg): array {
    if (empty($cfg['pexels'])) fail(409, 'Nincs beállítva a Pexels API-kulcs.');
    [$code, $body] = http_get('https://api.pexels.com/v1/' . $path, ['Authorization: ' . $cfg['pexels']], 2 * 1024 * 1024);
    if ($code === 401 || $code === 403) fail(401, 'A Pexels nem fogadta el az API-kulcsot. Ellenőrizd a beállításoknál.');
    if ($code === 429) fail(429, 'Elfogyott az óránkénti Pexels-keret. Próbáld újra később.');
    $d = json_decode($body, true);
    if ($code !== 200 || !is_array($d)) fail(502, 'A Pexels most nem érhető el.');
    return $d;
}

require __DIR__ . '/ai-lib.php';

/** Rendelésnapló beolvasása (minden webes és elfogadott rendelés). */
function read_orders(): array {
    $f = DATA_DIR . '/orders.jsonl'; $out = [];
    if (!is_file($f)) return $out;
    foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) { $o = json_decode($l, true); if (is_array($o)) $out[] = $o; }
    return $out;
}
function jfile(string $name): array { $f = DATA_DIR . '/' . $name; return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : []; }
function jsave(string $name, array $d): void { file_put_contents(DATA_DIR . '/' . $name, json_encode($d, JSON_UNESCAPED_UNICODE), LOCK_EX); }
function norm_company(string $c): string { return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $c))); }
function find_order(string $no): ?array { foreach (read_orders() as $o) if (($o['orderNo'] ?? '') === $no) return $o; return null; }
/** A szedéslista sorrendje (kategória, termék) – a papír és a telefon ugyanígy mutatja; az eredeti index megmarad */
function pick_sorted(array $o): array {
    $c = is_file(CATALOG) ? (json_decode((string)file_get_contents(CATALOG), true) ?: []) : [];
    $cats = []; $prods = [];
    foreach ((array)($c['products'] ?? []) as $i => $p) { $cats[$p['cat']] = $cats[$p['cat']] ?? count($cats); $prods[mb_strtolower($p['name'])] = $i; }
    $items = []; foreach ((array)$o['items'] as $i => $it) $items[] = $it + ['i' => $i];
    usort($items, fn($a, $b) => (($cats[$a['category'] ?? ''] ?? 999) <=> ($cats[$b['category'] ?? ''] ?? 999))
        ?: (($prods[mb_strtolower($a['product'] ?? $a['name'])] ?? 9999) <=> ($prods[mb_strtolower($b['product'] ?? $b['name'])] ?? 9999)));
    $o['items'] = $items; return $o;
}
/** Szedés állapota: kész / hiány / rakodható */
function pick_stat(array $o, array $st): array {
    $n = count((array)$o['items']); $done = 0; $missing = 0; $checked = 0;
    for ($i = 0; $i < $n; $i++) {
        $l = $st['lines'][$i] ?? [];
        $miss = !empty($l['m']) && empty($l['r']);
        if ($miss) $missing++;
        elseif (!empty($l['p']) || !empty($l['r'])) $done++;
        if (!empty($l['c'])) $checked++;
    }
    $loadable = $n > 0 && $done === $n && $checked === $n && $missing === 0;
    return ['done' => $done, 'missing' => $missing, 'checked' => $checked, 'total' => $n, 'loadable' => $loadable,
            'crates' => $st['crates'] ?? '', 'boxes' => $st['boxes'] ?? ''];
}

// Képfeltöltésnél multipart, minden másnál JSON
$isUpload = isset($_POST['action']) && $_POST['action'] === 'upload';
$in = $isUpload ? $_POST : (json_decode((string)file_get_contents('php://input'), true) ?: []);
$action = (string)($in['action'] ?? '');

switch ($action) {
case 'status':
    out(200, ['ok' => true, 'hasPassword' => !empty($cfg['hash']), 'hasStaff' => !empty($cfg['staffHash'])]);

case 'setup':
    if (!empty($cfg['hash'])) fail(409, 'A jelszó már be van állítva. Lépj be.');
    $pw = (string)($in['password'] ?? '');
    if (mb_strlen($pw) < 8) fail(422, 'A jelszó legalább 8 karakter legyen.');
    $cfg = ['hash' => password_hash($pw, PASSWORD_DEFAULT), 'secret' => bin2hex(random_bytes(32))];
    save_cfg($cfg);
    out(200, ['ok' => true, 'token' => make_token($cfg)]);

case 'login':
    if (empty($cfg['hash'])) fail(409, 'Még nincs jelszó beállítva.');
    throttle('login', 8, 600);
    $pw = (string)($in['password'] ?? ''); $scope = ($in['scope'] ?? 'dev') === 'ops' ? 'ops' : 'dev';
    $isDev = password_verify($pw, $cfg['hash']);
    $isOps = !$isDev && !empty($cfg['staffHash']) && password_verify($pw, $cfg['staffHash']);
    if (!$isDev && !($scope === 'ops' && $isOps)) fail(401, 'Hibás jelszó.');
    // a levelekben lévő linkekhez megjegyezzük az oldal címét
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($host !== '' && preg_match('/^[a-z0-9.\-:]+$/i', $host)) {
        $base = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://') . $host . rtrim(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/admin.php')), '/') . '/';
        if (($cfg['baseUrl'] ?? '') !== $base) { $cfg['baseUrl'] = $base; save_cfg($cfg); }
    }
    out(200, ['ok' => true, 'token' => make_token($cfg, $isDev ? $scope : 'ops'), 'role' => $isDev ? $scope : 'ops']);
}

// Innentől belépés kell
$ROLE = check_token($cfg, (string)($in['token'] ?? ''));
if ($ROLE === '') fail(401, 'Lejárt a belépés. Lépj be újra.');
const OPS_ACTIONS = ['inbox_list', 'inbox_get', 'inbox_file', 'inbox_add', 'inbox_accept', 'inbox_delete', 'summary', 'alias', 'order_cancel',
    'pick_list', 'pick_get', 'pick_set', 'picklist_pdf', 'picklist_send', 'picklist_day', 'push_key', 'push_sub', 'push_unsub', 'push_test', 'whoami', 'mail_list', 'mail_get'];
if ($ROLE === 'ops' && !in_array($action, OPS_ACTIONS, true)) fail(403, 'Ehhez a fejlesztői belépés kell.');

switch ($action) {
case 'save':
    $c = $in['catalog'] ?? null;
    if (!is_array($c) || !isset($c['products']) || !is_array($c['products']) || !$c['products']) fail(422, 'Hibás terméklista.');
    if (count($c['products']) > 2000) fail(422, 'Túl sok termék.');
    $str = fn($v, $max) => mb_substr(trim((string)$v), 0, $max);
    $units = array_values(array_unique(array_filter(array_map(fn($u) => $str($u, 20), (array)($c['units'] ?? [])))));
    $ids = []; $products = [];
    foreach ($c['products'] as $p) {
        $id = preg_replace('/[^a-z0-9-]/', '', strtolower((string)($p['id'] ?? '')));
        $name = $str($p['name'] ?? '', 80);
        $cat  = $str($p['cat'] ?? '', 60);
        if ($id === '' || $name === '' || $cat === '' || isset($ids[$id])) fail(422, "Hibás vagy duplikált termék: $name");
        $ids[$id] = true;
        $pu = array_values(array_unique(array_filter(array_map(fn($u) => $str($u, 20), (array)($p['units'] ?? [])))));
        if (!$pu) fail(422, "Nincs mértékegység: $name");
        $variants = null;
        if (!empty($p['variants']['options'])) {
            $opts = array_values(array_unique(array_filter(array_map(fn($o) => $str($o, 30), (array)$p['variants']['options']))));
            if ($opts) $variants = ['label' => $str($p['variants']['label'] ?? 'Változat', 30) ?: 'Változat', 'options' => $opts];
        }
        $okImg = fn($v) => preg_match('#^(kepek|termekkepek)/[a-z0-9-]+\.(jpg|webp)$#', (string)$v) === 1;
        $img = (string)($p['image'] ?? '');
        if ($img !== '' && !$okImg($img)) $img = '';
        $images = array_values(array_unique(array_filter((array)($p['images'] ?? []), $okImg)));
        if ($img !== '' && !in_array($img, $images, true)) array_unshift($images, $img);
        $aliases = array_values(array_unique(array_filter(array_map(fn($a) => $str($a, 40), (array)($p['aliases'] ?? [])))));
        $products[] = [
            'id' => $id, 'name' => $name, 'cat' => $cat, 'units' => $pu, 'variants' => $variants, 'aliases' => array_slice($aliases, 0, 30),
            'orderable' => !empty($p['orderable']), 'cleaned' => !empty($p['cleaned']),
            'hidden' => !empty($p['hidden']), 'image' => $img, 'images' => array_slice($images, 0, 24), 'q' => $str($p['q'] ?? '', 60),
        ];
    }
    $catalog = ['version' => (int)($c['version'] ?? 1), 'updatedAt' => gmdate('c'), 'units' => $units, 'products' => $products];
    $bdir = DATA_DIR . '/catalog-mentesek';
    if (!is_dir($bdir)) @mkdir($bdir, 0750, true);
    if (is_file(CATALOG)) @copy(CATALOG, $bdir . '/catalog-' . date('Ymd-His') . '.json');
    $tmp = CATALOG . '.tmp';
    if (file_put_contents($tmp, json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX) === false || !rename($tmp, CATALOG))
        fail(500, 'Nem sikerült menteni. Ellenőrizd a mappa írási jogát.');
    out(200, ['ok' => true, 'updatedAt' => $catalog['updatedAt'], 'count' => count($products)]);

case 'upload':
    $id = preg_replace('/[^a-z0-9-]/', '', strtolower((string)($in['id'] ?? '')));
    if ($id === '') fail(422, 'Hiányzó termékazonosító.');
    $f = $_FILES['file'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) fail(422, 'A feltöltés nem sikerült.');
    if ($f['size'] > MAX_UPLOAD) fail(413, 'A kép legfeljebb 8 MB lehet.');
    $info = @getimagesize($f['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) fail(415, 'Csak JPG, PNG, WEBP vagy GIF kép tölthető fel.');
    $path = save_square((string)file_get_contents($f['tmp_name']), $id);
    out(200, ['ok' => true, 'image' => $path]);

case 'pexels_status':
    out(200, ['ok' => true, 'hasKey' => !empty($cfg['pexels'])]);

case 'pexels_key':
    $k = trim((string)($in['key'] ?? ''));
    if ($k !== '' && !preg_match('/^[A-Za-z0-9]{20,100}$/', $k)) fail(422, 'Ez nem úgy néz ki, mint egy Pexels API-kulcs.');
    if ($k === '') unset($cfg['pexels']); else $cfg['pexels'] = $k;
    save_cfg($cfg);
    out(200, ['ok' => true, 'hasKey' => $k !== '']);

case 'pexels_search':
    throttle('pexels', 180, 3600);
    $q = mb_substr(trim((string)($in['q'] ?? '')), 0, 80);
    if ($q === '') fail(422, 'Adj meg keresőszót.');
    $page = max(1, min(20, (int)($in['page'] ?? 1)));
    $d = pexels('search?' . http_build_query(['query' => $q, 'per_page' => 15, 'page' => $page, 'orientation' => 'square']), $cfg);
    $photos = array_map(fn($p) => [
        'id' => (int)$p['id'], 'thumb' => (string)($p['src']['medium'] ?? ''), 'alt' => (string)($p['alt'] ?? ''),
        'by' => (string)($p['photographer'] ?? ''), 'url' => (string)($p['url'] ?? ''),
    ], (array)($d['photos'] ?? []));
    out(200, ['ok' => true, 'photos' => $photos, 'more' => !empty($d['next_page'])]);

case 'pexels_pick':
    throttle('pexels', 180, 3600);
    $id = preg_replace('/[^a-z0-9-]/', '', strtolower((string)($in['id'] ?? '')));
    $photo = (int)($in['photo'] ?? 0);
    if ($id === '' || $photo <= 0) fail(422, 'Hiányzó adat.');
    $d = pexels('photos/' . $photo, $cfg);
    $src = (string)($d['src']['large'] ?? $d['src']['original'] ?? '');
    if (!preg_match('#^https://images\.pexels\.com/#', $src)) fail(502, 'Érvénytelen képcím a Pexelstől.');
    [$code, $bin] = http_get($src);
    if ($code !== 200 || $bin === '') fail(502, 'A képet nem sikerült letölteni.');
    if (strlen($bin) > MAX_UPLOAD) fail(413, 'A kép túl nagy.');
    $path = save_square($bin, $id);
    out(200, ['ok' => true, 'image' => $path, 'by' => (string)($d['photographer'] ?? '')]);

case 'whoami':
    out(200, ['ok' => true, 'role' => $ROLE]);

case 'staff_password':   // a rendeléskezelő (csapat) jelszava; üresen törli
    $pw = (string)($in['password'] ?? '');
    if ($pw === '') { unset($cfg['staffHash']); save_cfg($cfg); out(200, ['ok' => true, 'hasStaff' => false]); }
    if (mb_strlen($pw) < 6) fail(422, 'A jelszó legalább 6 karakter legyen.');
    if (password_verify($pw, $cfg['hash'])) fail(422, 'Ez ne egyezzen a fejlesztői jelszóval.');
    $cfg['staffHash'] = password_hash($pw, PASSWORD_DEFAULT); save_cfg($cfg);
    out(200, ['ok' => true, 'hasStaff' => true]);

/* ---------- AI rendelésfelvétel ---------- */
case 'ai_status':
    out(200, ['ok' => true, 'hasKey' => !empty($cfg['anthropic']), 'model' => AI_MODEL, 'catalog' => is_file(CATALOG), 'hasStaff' => !empty($cfg['staffHash']), 'learned' => count(ai_learned())]);

case 'email_check':   // e-mail fogadás ellenőrzése és javítása (jogosultság, PHP elérési út)
    $f = __DIR__ . '/email-in.php';
    if (!is_file($f)) fail(404, 'Hiányzik az email-in.php a tárhelyről.');
    $res = ['fixed' => []];
    $cands = ['/usr/local/bin/php', '/usr/bin/php', '/opt/cpanel/ea-php' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION . '/root/usr/bin/php'];
    $found = [];
    foreach ($cands as $c) { $ok = @is_executable($c); $found[$c] = $ok; }
    $res['php'] = $found;
    $src = (string)file_get_contents($f);
    $first = strtok($src, "\n");
    $res['shebang'] = $first;
    $best = '';
    foreach ($found as $c => $ok) if ($ok) { $best = $c; break; }
    if ($best !== '' && trim($first) !== '#!' . $best . ' -q') {
        $src = preg_replace('/^#![^\n]*\n/', '#!' . $best . " -q\n", $src, 1);
        $src = str_replace("\r\n", "\n", $src);
        if (@file_put_contents($f, $src) !== false) { $res['fixed'][] = 'PHP útvonal: ' . $best; $res['shebang'] = '#!' . $best . ' -q'; }
    } elseif (strpos($src, "\r\n") !== false) { @file_put_contents($f, str_replace("\r\n", "\n", $src)); $res['fixed'][] = 'Windows-sorvégek'; }
    $perm = substr(sprintf('%o', fileperms($f)), -3);
    if ($perm !== '755' && @chmod($f, 0755)) { $res['fixed'][] = 'jogosultság ' . $perm . ' → 755'; $perm = '755'; }
    clearstatcache();
    $res['perm'] = substr(sprintf('%o', fileperms($f)), -3);
    $log = DATA_DIR . '/email-in.log';
    $res['log'] = is_file($log) ? implode("\n", array_slice(file($log, FILE_IGNORE_NEW_LINES), -15)) : '';
    $res['raw'] = count(glob(DATA_DIR . '/inbox-raw/*.eml') ?: []);
    $res['inbox'] = count(glob(DATA_DIR . '/inbox/*.json') ?: []);
    $res['path'] = $f;
    out(200, ['ok' => true] + $res);

case 'ai_test':   // diagnosztika: egy rövid próbahívás, a nyers válasszal
    $t0 = microtime(true);
    $r = ai_call('Válaszolj röviden magyarul.', [['role' => 'user', 'content' => 'Próba: 2 kg sárgarépát kérek.']], 300);
    out(200, ['ok' => true, 'result' => $r, 'debug' => $GLOBALS['AI_DEBUG'] ?? null, 'ms' => (int)((microtime(true) - $t0) * 1000),
        'php' => PHP_VERSION, 'curl' => function_exists('curl_init'), 'catalog' => is_file(CATALOG)]);

case 'ai_key':
    $k = trim((string)($in['key'] ?? ''));
    if ($k !== '' && !preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,200}$/', $k)) fail(422, 'Ez nem úgy néz ki, mint egy Claude API-kulcs (sk-ant-… kezdetű).');
    if ($k === '') unset($cfg['anthropic']); else $cfg['anthropic'] = $k;
    save_cfg($cfg);
    out(200, ['ok' => true, 'hasKey' => $k !== '']);

case 'inbox_list':
    $list = [];
    foreach (glob(inbox_dir() . '/*.json') ?: [] as $f) {
        $it = json_decode((string)file_get_contents($f), true); if (!is_array($it)) continue;
        if (($it['status'] ?? '') === 'deleted' || ($it['status'] ?? '') === 'rejected') continue;
        $list[] = ['id' => $it['id'], 'source' => $it['source'], 'status' => $it['status'], 'receivedAt' => $it['receivedAt'],
            'from' => $it['from'] ?? '', 'subject' => $it['subject'] ?? '', 'company' => $it['parsed']['company'] ?? '',
            'items' => count($it['parsed']['items'] ?? []), 'questions' => count($it['parsed']['questions'] ?? []),
            'deliveryDate' => $it['parsed']['deliveryDate'] ?? '', 'hasReply' => !empty($it['hasReply']),
            'orderNo' => $it['orderNo'] ?? '', 'error' => $it['parseError'] ?? ''];
    }
    usort($list, fn($a, $b) => strcmp($b['receivedAt'], $a['receivedAt']));
    out(200, ['ok' => true, 'items' => array_slice($list, 0, 200)]);

case 'inbox_get':
    $it = inbox_load((string)($in['id'] ?? '')); if (!$it) fail(404, 'Nem található.');
    // a frissítés előtt érkezett rendeléseket egyszer újra kiolvassuk (forrásrészletek, kérdések)
    if (($it['status'] ?? '') === 'new' && is_array($it['parsed'] ?? null) && !array_key_exists('questions', $it['parsed']) && !empty($cfg['anthropic'])) { inbox_parse($it); inbox_save($it); }
    out(200, ['ok' => true, 'item' => $it]);

case 'inbox_file':
    $it = inbox_load((string)($in['id'] ?? '')); if (!$it) fail(404, 'Nem található.');
    $fn = (string)($in['file'] ?? '');
    if (!in_array($fn, (array)$it['files'], true)) fail(404, 'Nem található.');
    out(200, ['ok' => true, 'data' => 'data:image/jpeg;base64,' . base64_encode((string)file_get_contents(inbox_dir() . '/' . $fn))]);

case 'inbox_add':   // admin: beillesztett levélszöveg és/vagy feltöltött fotó
    throttle('inbox_add', 60, 3600);
    $text = mb_substr(trim((string)($in['text'] ?? '')), 0, 50000);
    $id = date('ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 5);
    $files = [];
    foreach (array_slice((array)($in['images'] ?? []), 0, 5) as $i => $img) {
        if (!preg_match('#^data:image/[a-z+]+;base64,#', (string)$img)) continue;
        $bin = base64_decode(substr($img, strpos($img, ',') + 1), true);
        if ($bin === false || !($im = @imagecreatefromstring($bin))) continue;
        $fn = $id . '-' . ($i + 1) . '.jpg'; imagejpeg($im, inbox_dir() . '/' . $fn, 88); imagedestroy($im); $files[] = $fn;
    }
    if ($text === '' && !$files) fail(422, 'Illessz be szöveget vagy tölts fel fotót.');
    $item = ['id' => $id, 'source' => $files ? 'photo' : 'email', 'status' => 'new', 'receivedAt' => date('c'),
        'from' => 'Admin – kézi feltöltés', 'fromEmail' => '', 'subject' => $files ? 'Fotós rendelés' : 'Beillesztett rendelés',
        'date' => date('r'), 'text' => $text, 'files' => $files, 'parsed' => null, 'parseError' => ''];
    if (empty($cfg['anthropic'])) $item['parseError'] = 'Az AI nincs bekapcsolva (hiányzik az API-kulcs).';
    else inbox_parse($item);
    inbox_save($item);
    out(200, ['ok' => true, 'item' => $item]);

case 'inbox_parse':
    $it = inbox_load((string)($in['id'] ?? '')); if (!$it) fail(404, 'Nem található.');
    if (empty($cfg['anthropic'])) fail(409, 'Az AI nincs bekapcsolva (hiányzik az API-kulcs).');
    inbox_parse($it); inbox_save($it);
    out(200, ['ok' => true, 'item' => $it]);

case 'inbox_delete':   // téves vagy teszt rendelés – eltűnik a listából (a fájl megmarad)
case 'inbox_reject':
    $it = inbox_load((string)($in['id'] ?? '')); if (!$it) fail(404, 'Nem található.');
    if (($it['status'] ?? '') === 'accepted') fail(409, 'Ez már rögzített rendelés – az Összesítőben törölhető.');
    $it['status'] = 'deleted'; $it['deletedAt'] = date('c'); inbox_save($it);
    out(200, ['ok' => true]);

case 'inbox_accept':
    $it = inbox_load((string)($in['id'] ?? '')); if (!$it) fail(404, 'Nem található.');
    if (($it['status'] ?? '') === 'accepted') fail(409, 'Ez a rendelés már rögzítve van: ' . ($it['orderNo'] ?? ''));
    $o = (array)($in['order'] ?? []);
    $P = ai_products(); $items = [];
    foreach ((array)($o['items'] ?? []) as $x) {
        $qty = (float)($x['qty'] ?? 0); if ($qty <= 0) continue;
        $p = $P[(string)($x['id'] ?? '')] ?? null;
        // tanulás: amit a vevő másképp írt, és kézzel/kérdéssel párosítottunk, legközelebb magától felismerjük
        if ($p && trim((string)($x['orig'] ?? '')) !== '' && !empty($x['learn'])) ai_learn((string)$x['orig'], $p['id']);
        $var = trim((string)($x['variant'] ?? ''));
        if ($p) $items[] = ['name' => $p['name'] . ($var !== '' ? ' – ' . $var : ''), 'product' => $p['name'], 'variant' => $var, 'category' => $p['cat'],
            'qty' => $qty, 'unit' => (string)($x['unit'] ?? ''), 'note' => (string)($x['note'] ?? ''), 'cleaned' => !empty($p['cleaned'])];
        elseif (trim((string)($x['text'] ?? '')) !== '') $items[] = ['name' => trim((string)$x['text']), 'category' => 'Egyéb', 'qty' => $qty,
            'unit' => (string)($x['unit'] ?? ''), 'note' => (string)($x['note'] ?? ''), 'custom' => true];
    }
    $GLOBALS['NB_INTERNAL_ORDER'] = [
        'company' => (string)($o['company'] ?? ''), 'email' => (string)($o['email'] ?? ''), 'deliveryDate' => (string)($o['deliveryDate'] ?? ''),
        'arriveFrom' => (string)($o['arriveFrom'] ?? ''), 'hasKey' => !empty($o['hasKey']), 'inboxId' => $it['id'], 'noMail' => !empty($o['noMail']), 'payment' => (string)($o['payment'] ?? ''), 'source' => $it['source'] === 'photo' ? 'photo' : 'email', 'items' => $items,
    ];
    // A rendelés rögzítését és a leveleket a send-order.php végzi; a sikeres válasz előtt jelöljük meg a tételt.
    register_shutdown_function(function () use ($it) {
        $body = ob_get_contents();
        $r = json_decode((string)$body, true);
        if (!empty($r['orderNo'])) { $it['status'] = 'accepted'; $it['orderNo'] = $r['orderNo']; $it['acceptedAt'] = date('c'); inbox_save($it); }
    });
    ob_start();
    require __DIR__ . '/send-order.php';
    exit;

/* ---------- Összesítő ---------- */
case 'summary':
    $date = (string)($in['date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail(422, 'Hibás dátum.');
    $alias = jfile('aliases.json'); $cancel = jfile('cancelled.json');
    $orders = array_values(array_filter(read_orders(), fn($o) => ($o['deliveryDate'] ?? '') === $date && empty($cancel[$o['orderNo'] ?? ''])));
    $companies = []; $products = [];
    foreach ($orders as $o) {
        $n = norm_company((string)$o['company']); $n = $alias[$n] ?? $n;
        $label = $companies[$n]['name'] ?? trim((string)$o['company']);
        $companies[$n] = $companies[$n] ?? ['key' => $n, 'name' => $label, 'orders' => [], 'lines' => []];
        $companies[$n]['orders'][] = ['orderNo' => $o['orderNo'], 'arriveFrom' => $o['arriveFrom'] ?? '', 'hasKey' => !empty($o['hasKey']), 'payment' => $o['payment'] ?? '', 'source' => $o['source'] ?? 'web', 'at' => $o['at'] ?? '', 'email' => $o['email'] ?? '', 'original' => $o['company']];
        foreach ((array)$o['items'] as $it) {
            $prod = (string)($it['product'] ?? $it['name']); $var = (string)($it['variant'] ?? ''); $unit = (string)$it['unit'];
            $k = mb_strtolower($prod . '|' . $var);
            $products[$k] = $products[$k] ?? ['product' => $prod, 'variant' => $var, 'category' => $it['category'] ?? 'Egyéb', 'custom' => !empty($it['custom']), 'cleaned' => !empty($it['cleaned']), 'totals' => [], 'by' => []];
            $products[$k]['totals'][$unit] = ($products[$k]['totals'][$unit] ?? 0) + (float)$it['qty'];
            $products[$k]['by'][] = ['company' => $label, 'qty' => (float)$it['qty'], 'unit' => $unit, 'note' => $it['note'] ?? '', 'orderNo' => $o['orderNo']];
            $companies[$n]['lines'][] = ['product' => $prod, 'variant' => $var, 'qty' => (float)$it['qty'], 'unit' => $unit, 'note' => $it['note'] ?? '', 'category' => $it['category'] ?? 'Egyéb', 'custom' => !empty($it['custom'])];
        }
    }
    $products = array_values($products);
    usort($products, fn($a, $b) => strcmp($a['category'], $b['category']) ?: strcmp($a['product'], $b['product']));
    $companies = array_values($companies);
    usort($companies, fn($a, $b) => strcmp(min(array_column($a['orders'], 'arriveFrom')), min(array_column($b['orders'], 'arriveFrom'))) ?: strcmp($a['name'], $b['name']));
    // a következő napok, ahol van rendelés (gyors választáshoz)
    $days = [];
    foreach (read_orders() as $o) if (($o['deliveryDate'] ?? '') >= date('Y-m-d') && empty($cancel[$o['orderNo'] ?? ''])) $days[$o['deliveryDate']] = ($days[$o['deliveryDate']] ?? 0) + 1;
    ksort($days);
    out(200, ['ok' => true, 'date' => $date, 'orders' => count($orders), 'companies' => $companies, 'products' => $products, 'days' => $days, 'allCompanies' => array_values(array_unique(array_map(fn($o) => trim((string)$o['company']), read_orders())))]);

case 'alias':   // {from:"aquaworld resort", to:"Aquaworld"}  – üres "to" törli az összevonást
    $alias = jfile('aliases.json');
    $from = norm_company((string)($in['from'] ?? '')); $to = norm_company((string)($in['to'] ?? ''));
    if ($from === '') fail(422, 'Hiányzó név.');
    if ($to === '' || $to === $from) unset($alias[$from]); else $alias[$from] = $alias[$to] ?? $to;
    jsave('aliases.json', $alias);
    out(200, ['ok' => true]);

case 'order_cancel':  // rendelés törlése (minden tételével) / visszavétel
    $no = preg_replace('/[^A-Z0-9-]/', '', (string)($in['orderNo'] ?? ''));
    $cancel = jfile('cancelled.json');
    if (!empty($in['undo'])) unset($cancel[$no]); else $cancel[$no] = date('c');
    jsave('cancelled.json', $cancel);
    if (empty($in['undo']) && ($o = find_order($no))) {
        try { require_once __DIR__ . '/picklist.php'; pl_send_cancel($o); } catch (Throwable $e) { error_log('order_cancel: ' . $e->getMessage()); }
    }
    out(200, ['ok' => true]);

/* ---------- Értesítések (web push) ---------- */
case 'push_key':
    require_once __DIR__ . '/push-lib.php';
    try { out(200, ['ok' => true, 'key' => push_vapid()['public'], 'count' => count(push_json('push-subs.json'))]); }
    catch (Throwable $e) { fail(500, 'A tárhely nem tud értesítési kulcsot készíteni (openssl).'); }

case 'push_sub':     // {sub:{endpoint, keys:{p256dh, auth}}, label}
    require_once __DIR__ . '/push-lib.php';
    $sub = (array)($in['sub'] ?? []); $ep = (string)($sub['endpoint'] ?? '');
    if (!preg_match('#^https://[^\s"<>]+$#', $ep) || empty($sub['keys']['p256dh']) || empty($sub['keys']['auth'])) fail(422, 'Hibás feliratkozás.');
    $subs = push_json('push-subs.json');
    $subs[substr(hash('sha256', $ep), 0, 16)] = ['endpoint' => $ep, 'keys' => ['p256dh' => (string)$sub['keys']['p256dh'], 'auth' => (string)$sub['keys']['auth']],
        'label' => mb_substr((string)($in['label'] ?? ''), 0, 60), 'at' => date('c')];
    push_save('push-subs.json', $subs);
    out(200, ['ok' => true, 'count' => count($subs)]);

case 'push_unsub':
    require_once __DIR__ . '/push-lib.php';
    $subs = push_json('push-subs.json'); unset($subs[substr(hash('sha256', (string)($in['endpoint'] ?? '')), 0, 16)]); push_save('push-subs.json', $subs);
    out(200, ['ok' => true]);

case 'push_test':
    require_once __DIR__ . '/push-lib.php';
    $n = push_send_all(['title' => 'Nagybani Gastro Admin', 'body' => 'Az értesítések működnek ezen az eszközön.', 'url' => (string)($cfg['baseUrl'] ?? '') . 'kezelo.html', 'tag' => 'test']);
    out(200, ['ok' => $n > 0, 'sent' => $n, 'error' => $n ? '' : 'Nem sikerült értesítést küldeni.']);

/* ---------- Kiküldött levelek ---------- */
case 'mail_list':   // {q, kind, refs[], page}
    $dir = DATA_DIR . '/levelek'; $files = glob($dir . '/*.json') ?: []; rsort($files);
    $q = mb_strtolower(trim((string)($in['q'] ?? ''))); $kind = (string)($in['kind'] ?? '');
    $refs = array_values(array_filter(array_map('strval', (array)($in['refs'] ?? []))));
    $page = max(0, (int)($in['page'] ?? 0)); $per = 60; $out = []; $n = 0;
    foreach ($files as $f) {
        $m = json_decode((string)file_get_contents($f), true); if (!is_array($m)) continue;
        if ($kind !== '' && ($m['kind'] ?? '') !== $kind) continue;
        if ($refs && !array_intersect($refs, (array)($m['ref'] ?? []))) continue;
        if ($q !== '' && mb_strpos(mb_strtolower(($m['to'] ?? '') . ' ' . ($m['subject'] ?? '') . ' ' . ($m['company'] ?? '') . ' ' . implode(' ', (array)($m['ref'] ?? []))), $q) === false) continue;
        if ($n++ < $page * $per) continue;
        if (count($out) >= $per) { $more = true; break; }
        unset($m['html']); $out[] = $m;
    }
    out(200, ['ok' => true, 'items' => $out, 'more' => !empty($more)]);

case 'mail_get':
    $id = preg_replace('/[^a-z0-9-]/', '', (string)($in['id'] ?? ''));
    $f = DATA_DIR . '/levelek/' . $id . '.json';
    if ($id === '' || !is_file($f)) fail(404, 'Nem található.');
    out(200, ['ok' => true, 'mail' => json_decode((string)file_get_contents($f), true)]);

/* ---------- Szedés ---------- */
case 'pick_list':   // egy nap rendelései a szedés állapotával
    $date = (string)($in['date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail(422, 'Hibás dátum.');
    // a szedés a szállítás előtti napon történik: a mai (és korábbi) szállítások szedése már nem látszik
    $today = date('Y-m-d', strtotime('+1 day'));
    if ($date < $today) $date = $today;
    $cancel = jfile('cancelled.json'); $pick = jfile('picking.json'); $list = [];
    // a lejárt (be nem fejezett) szedések törlődnek
    $dates = []; foreach (read_orders() as $o) $dates[$o['orderNo'] ?? ''] = $o['deliveryDate'] ?? '';
    $old = array_filter(array_keys($pick), fn($no) => ($dates[$no] ?? '') < $today);
    if ($old) { foreach ($old as $no) unset($pick[$no]); jsave('picking.json', $pick); }
    foreach (read_orders() as $o) {
        if (($o['deliveryDate'] ?? '') !== $date || !empty($cancel[$o['orderNo'] ?? ''])) continue;
        $list[] = ['orderNo' => $o['orderNo'], 'company' => $o['company'], 'arriveFrom' => $o['arriveFrom'] ?? '', 'hasKey' => !empty($o['hasKey']), 'source' => $o['source'] ?? 'web',
                   'items' => count((array)$o['items'])] + pick_stat($o, $pick[$o['orderNo']] ?? []);
    }
    usort($list, fn($a, $b) => strcmp($a['arriveFrom'], $b['arriveFrom']) ?: strcmp($a['company'], $b['company']));
    $days = []; foreach (read_orders() as $o) if (($o['deliveryDate'] ?? '') >= $today && empty($cancel[$o['orderNo'] ?? ''])) $days[$o['deliveryDate']] = ($days[$o['deliveryDate']] ?? 0) + 1;
    ksort($days);
    out(200, ['ok' => true, 'date' => $date, 'orders' => $list, 'days' => $days]);

case 'pick_get':
    $no = preg_replace('/[^A-Z0-9-]/', '', (string)($in['orderNo'] ?? ''));
    $o = find_order($no); if (!$o) fail(404, 'Nincs ilyen rendelés.');
    $st = jfile('picking.json')[$no] ?? [];
    out(200, ['ok' => true, 'order' => pick_sorted($o), 'state' => $st, 'cancelled' => !empty(jfile('cancelled.json')[$no])] + pick_stat($o, $st));

case 'pick_set':    // {orderNo, line (index | "crates" | "boxes"), field: p|m|r|c|kg, value}
    $no = preg_replace('/[^A-Z0-9-]/', '', (string)($in['orderNo'] ?? ''));
    $o = find_order($no); if (!$o) fail(404, 'Nincs ilyen rendelés.');
    $line = (string)($in['line'] ?? ''); $field = (string)($in['field'] ?? ''); $val = $in['value'] ?? '';
    $f = DATA_DIR . '/picking.json';
    $fh = fopen($f, 'c+'); if (!$fh || !flock($fh, LOCK_EX)) fail(500, 'Nem sikerült menteni.');
    $all = json_decode(stream_get_contents($fh) ?: '{}', true) ?: [];
    $st = $all[$no] ?? ['lines' => []];
    if ($line === 'crates' || $line === 'boxes') $st[$line] = mb_substr(preg_replace('/[^0-9]/', '', (string)$val), 0, 4);
    elseif (ctype_digit($line) && (int)$line < count((array)$o['items']) && in_array($field, ['p', 'm', 'r', 'c', 'kg'], true)) {
        if ($field === 'kg') $st['lines'][$line]['kg'] = mb_substr(preg_replace('/[^0-9,.]/', '', (string)$val), 0, 8);
        else $st['lines'][$line][$field] = !empty($val);
        if ($field === 'm' && empty($val)) $st['lines'][$line]['r'] = false;
    } else { flock($fh, LOCK_UN); fclose($fh); fail(422, 'Hibás mező.'); }
    $st['updatedAt'] = date('c');
    $all[$no] = $st;
    ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($all, JSON_UNESCAPED_UNICODE)); flock($fh, LOCK_UN); fclose($fh);
    out(200, ['ok' => true, 'state' => $st] + pick_stat($o, $st));

case 'picklist_day':   // egy nap összes szedéslistája egy PDF-ben
    $date = (string)($in['date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail(422, 'Hibás dátum.');
    $cancel = jfile('cancelled.json'); $list = [];
    foreach (read_orders() as $o) if (($o['deliveryDate'] ?? '') === $date && empty($cancel[$o['orderNo'] ?? ''])) $list[] = $o;
    if (!$list) fail(404, 'Erre a napra nincs rendelés.');
    usort($list, fn($a, $b) => strcmp((string)($a['arriveFrom'] ?? ''), (string)($b['arriveFrom'] ?? '')) ?: strcmp($a['company'], $b['company']));
    require_once __DIR__ . '/picklist.php';
    out(200, ['ok' => true, 'name' => 'szedeslistak-' . $date . '.pdf', 'data' => 'data:application/pdf;base64,' . base64_encode(pl_build_many($list, 'Szedéslisták ' . $date))]);

case 'picklist_pdf':
case 'picklist_send':
    $no = preg_replace('/[^A-Z0-9-]/', '', (string)($in['orderNo'] ?? ''));
    $o = find_order($no); if (!$o) fail(404, 'Nincs ilyen rendelés.');
    require_once __DIR__ . '/picklist.php';
    if ($action === 'picklist_send') out(200, ['ok' => pl_send($o)]);
    out(200, ['ok' => true, 'name' => pl_filename($o), 'data' => 'data:application/pdf;base64,' . base64_encode(pl_build($o))]);

default:
    fail(400, 'Ismeretlen művelet.');
}
