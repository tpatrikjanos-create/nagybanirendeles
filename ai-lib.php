<?php
/**
 * Nagybani Gastro – közös AI-segédfüggvények (ai.php, admin.php, email-in.php használja).
 * A Claude API-kulcsot a fejlesztői módban kell megadni; a rendelesek/admin.json-ba kerül.
 */
defined('DATA_DIR') || define('DATA_DIR', __DIR__ . '/rendelesek');
defined('CATALOG')  || define('CATALOG', __DIR__ . '/catalog.json');
defined('AI_MODEL') || define('AI_MODEL', 'claude-sonnet-5-5');      // pontosság miatt a fotós és e-mailes kiolvasáshoz is ez
defined('AI_TZ')    || define('AI_TZ', 'Europe/Budapest');

function ai_cfg(): array {
    $f = DATA_DIR . '/admin.json';
    return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
}
function ai_key(): string { return (string)(ai_cfg()['anthropic'] ?? ''); }

function ai_catalog(): array {
    static $c = null;
    if ($c === null) $c = is_file(CATALOG) ? (json_decode((string)file_get_contents(CATALOG), true) ?: []) : [];
    return $c;
}
function ai_products(): array {
    $out = [];
    foreach ((array)(ai_catalog()['products'] ?? []) as $p) if (empty($p['hidden'])) $out[$p['id']] = $p;
    return $out;
}

/** A terméklista tömören, a modellnek. */
function ai_catalog_text(): string {
    $lines = [];
    foreach (ai_products() as $p) {
        $l = $p['id'] . ' | ' . $p['name'] . ' | ' . $p['cat'] . ' | egység: ' . implode(', ', (array)$p['units']);
        if (!empty($p['variants']['options'])) $l .= ' | ' . ($p['variants']['label'] ?? 'változat') . ': ' . implode(', ', $p['variants']['options']);
        if (!empty($p['cleaned'])) $l .= ' | tisztított (13:00-ig leadva másnapra, utána holnaputánra)';
        if (isset($p['orderable']) && !$p['orderable']) $l .= ' | NEM RENDELHETŐ (ár egyeztetés)';
        $lines[] = $l;
    }
    return implode("\n", $lines);
}

function ai_today_text(): string {
    $tz = new DateTimeZone(AI_TZ); $now = new DateTimeImmutable('now', $tz);
    $napok = ['vasárnap','hétfő','kedd','szerda','csütörtök','péntek','szombat'];
    return $now->format('Y-m-d') . ' (' . $napok[(int)$now->format('w')] . '), ' . $now->format('H:i');
}

/** A rendelés szerkezete, amit a modellnek ki kell töltenie (tool use). */
function ai_tool(): array {
    return [
        'name' => 'rendeles',
        'description' => 'A rendelés aktuális állapota és a válasz a megrendelőnek.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'reply' => ['type' => 'string', 'description' => 'Rövid magyar válasz/üzenet a megrendelőnek (csevegésnél ezt látja).'],
                'items' => ['type' => 'array', 'description' => 'A listában szereplő, felismert tételek.', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string', 'description' => 'A termék azonosítója a listából.'],
                        'variant' => ['type' => 'string', 'description' => 'Változat a megadott lehetőségek közül, ha van.'],
                        'qty' => ['type' => 'number'],
                        'unit' => ['type' => 'string', 'description' => 'A termék egyik megengedett egysége.'],
                        'note' => ['type' => 'string'],
                    ],
                    'required' => ['id', 'qty', 'unit'],
                ]],
                'unknown' => ['type' => 'array', 'description' => 'Kért tételek, amelyek nincsenek a listában vagy nem egyértelműek.', 'items' => [
                    'type' => 'object',
                    'properties' => ['text' => ['type' => 'string'], 'qty' => ['type' => 'number'], 'unit' => ['type' => 'string'], 'note' => ['type' => 'string']],
                    'required' => ['text'],
                ]],
                'company' => ['type' => 'string', 'description' => 'Konyha/cég neve, ha kiderül.'],
                'email' => ['type' => 'string'],
                'delivery_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, ha kiderül, különben üres.'],
                'arrive_from' => ['type' => 'string', 'description' => 'HH:MM, ha kiderül, különben üres.'],
                'confirmed' => ['type' => 'boolean', 'description' => 'Csak akkor igaz, ha a megrendelő a visszamondott teljes rendelést kifejezetten jóváhagyta.'],
            ],
            'required' => ['reply', 'items', 'unknown', 'confirmed'],
        ],
    ];
}

function ai_system(string $mode): string {
    $base = "Te a Nagybani Gastro (zöldség-gyümölcs nagykereskedés éttermeknek, konyháknak) rendelésfelvevő asszisztense vagy. "
        . "Ma: " . ai_today_text() . " (budapesti idő). Vasárnap nem szállítunk. "
        . "Árakról nem beszélsz, árat nem mondasz. Csak az alábbi terméklistából vehetsz fel tételt, a megadott egységekkel és változatokkal. "
        . "Ha a kért termék nincs a listában, vagy nem egyértelmű, tedd az 'unknown' közé, ne találgass. "
        . "A 'NEM RENDELHETŐ' tételeknél jelezd, hogy az ára egyeztetés tárgya, telefonon (+36 70 7729 373) kérhető, és ne vedd fel. "
        . "Magyar mértékegység-szinonimák: kiló = kg, darab = db, zsák = zsák, csomó, csomag, doboz, vödör. "
        . "Ha egy terméknek van változata (pl. vágás: kocka, karika, reszelt), és nem derül ki, melyik kell, kérdezz rá (csevegésnél) vagy írd a megjegyzésbe, hogy ellenőrizni kell.\n\n"
        . "TERMÉKLISTA (azonosító | név | kategória | egységek | változatok):\n" . ai_catalog_text();
    if ($mode === 'chat') {
        return $base . "\n\nCSEVEGÉS: tegeződés helyett magázódj, legyél rövid és barátságos (1–3 mondat). "
            . "Minden válaszodban az 'items' mezőben add vissza a TELJES eddigi rendelést (nem csak az újat). "
            . "Ha a megrendelő azt jelzi, hogy nincs több tétel, mondd vissza tételesen az egész rendelést, és kérj megerősítést. "
            . "A 'confirmed' csak akkor legyen igaz, ha erre kifejezetten igent mondott. "
            . "A cégnevet, a szállítás napját és idejét nem kell kérdezned, azt a következő lépésben adja meg az űrlapon. "
            . "A válasz szövegét felolvashatjuk, ezért ne használj felsorolásjelet, emojit vagy táblázatot; tételeket vesszővel sorolj.";
    }
    return $base . "\n\nKIOLVASÁS: a kapott e-mailből vagy képből (kézzel írt lista, kitöltött táblázat) olvasd ki a rendelést. "
        . "Ha kiderül a konyha/cég neve, a szállítás napja (pl. 'holnap', 'péntekre' – számold ki a mai dátumból), az érkezési idő vagy az e-mail-cím, töltsd ki. "
        . "A 'reply' mezőbe írj egy rövid magyar összefoglalót arról, mi volt bizonytalan vagy olvashatatlan. 'confirmed' legyen hamis.";
}

/** Claude-hívás kényszerített tool use-zal. $messages: Anthropic messages formátum. */
function ai_call(string $system, array $messages, int $maxTokens = 2000): array {
    $key = ai_key();
    if ($key === '') return ['ok' => false, 'error' => 'Az AI még nincs bekapcsolva (hiányzik az API-kulcs).'];
    $body = json_encode([
        'model' => AI_MODEL, 'max_tokens' => $maxTokens, 'messages' => $messages,
        'system' => $system . "\n\nFONTOS: minden válaszodat KIZÁRÓLAG a 'rendeles' eszköz meghívásával add meg, sima szöveget ne írj.",
        'tools' => [ai_tool()], 'tool_choice' => ['type' => 'auto'],
    ], JSON_UNESCAPED_UNICODE);
    $headers = ['Content-Type: application/json', 'x-api-key: ' . $key, 'anthropic-version: 2023-06-01'];
    $url = defined('AI_URL') ? AI_URL : 'https://api.anthropic.com/v1/messages';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90]);
        $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $cerr = curl_error($ch); curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => 90, 'ignore_errors' => true]]);
        $res = @file_get_contents($url, false, $ctx); $code = 0; $cerr = $res === false ? (error_get_last()['message'] ?? 'kapcsolódási hiba') : '';
        foreach ($http_response_header ?? [] as $hl) if (preg_match('#^HTTP/\S+\s+(\d+)#', $hl, $m)) $code = (int)$m[1];
    }
    $d = json_decode((string)$res, true);
    $GLOBALS['AI_DEBUG'] = ['http' => $code, 'curl' => $cerr ?? '', 'via' => function_exists('curl_init') ? 'curl' : 'stream', 'model' => AI_MODEL,
        'response' => mb_substr((string)$res, 0, 600)];
    if ($code === 0) return ['ok' => false, 'error' => 'A tárhely nem tudott kapcsolódni az AI-hoz' . (($cerr ?? '') ? ' (' . $cerr . ')' : '') . '.'];
    if ($code === 401) return ['ok' => false, 'error' => 'Az API-kulcs érvénytelen.'];
    if ($code === 400 && stripos((string)($d['error']['message'] ?? ''), 'credit') !== false) return ['ok' => false, 'error' => 'Elfogyott vagy nincs feltöltve az egyenleg az Anthropic-fiókon (Billing).'];
    if ($code === 429 || $code === 529) return ['ok' => false, 'error' => 'Az AI most túlterhelt, próbálja újra egy perc múlva.'];
    if ($code !== 200 || !is_array($d)) {
        error_log('ai_call: ' . $code . ' ' . substr((string)$res, 0, 300));
        return ['ok' => false, 'error' => 'Az AI most nem érhető el (HTTP ' . $code . ').' . (($d['error']['message'] ?? '') ? ' (' . $d['error']['message'] . ')' : '')];
    }
    $text = '';
    foreach ((array)($d['content'] ?? []) as $c) {
        if (($c['type'] ?? '') === 'tool_use') return ['ok' => true, 'data' => (array)$c['input']];
        if (($c['type'] ?? '') === 'text') $text .= $c['text'];
    }
    // Ha mégis szöveggel válaszolt: JSON-t keresünk benne, különben a szöveg a válasz, a tételek maradnak
    if (preg_match('/\{.*\}/s', $text, $m) && is_array($j = json_decode($m[0], true)) && isset($j['items'])) return ['ok' => true, 'data' => $j];
    if (trim($text) !== '') return ['ok' => true, 'data' => ['reply' => trim($text), 'keep' => true]];
    return ['ok' => false, 'error' => 'Az AI nem adott értelmezhető választ.'];
}

/** A modell tételeit a valódi terméklistához igazítja: rossz azonosító, egység, változat → bizonytalan tétel. */
function ai_clean_items(array $data): array {
    $P = ai_products();
    $items = []; $unknown = [];
    foreach ((array)($data['items'] ?? []) as $it) {
        $p = $P[(string)($it['id'] ?? '')] ?? null;
        $qty = round((float)($it['qty'] ?? 0), 2);
        $unit = trim((string)($it['unit'] ?? ''));
        $var = trim((string)($it['variant'] ?? ''));
        $note = mb_substr(trim((string)($it['note'] ?? '')), 0, 120);
        if (!$p || (isset($p['orderable']) && !$p['orderable']) || $qty <= 0 || $qty > 9999) {
            $unknown[] = ['text' => $p['name'] ?? (string)($it['id'] ?? '?'), 'qty' => $qty, 'unit' => $unit, 'note' => $note]; continue;
        }
        if (!in_array($unit, (array)$p['units'], true)) {
            $note = trim($note . ' (kért egység: ' . $unit . ')'); $unit = $p['units'][0];
        }
        $opts = (array)($p['variants']['options'] ?? []);
        if ($var !== '' && !in_array($var, $opts, true)) { $note = trim($note . ' (' . $var . ')'); $var = ''; }
        $items[] = ['id' => $p['id'], 'name' => $p['name'], 'variant' => $var, 'qty' => $qty, 'unit' => $unit, 'note' => $note,
                    'category' => $p['cat'], 'cleaned' => !empty($p['cleaned']), 'needsVariant' => $opts && $var === ''];
    }
    foreach ((array)($data['unknown'] ?? []) as $u) {
        $t = mb_substr(trim((string)($u['text'] ?? '')), 0, 120); if ($t === '') continue;
        $unknown[] = ['text' => $t, 'qty' => round((float)($u['qty'] ?? 0), 2), 'unit' => mb_substr(trim((string)($u['unit'] ?? '')), 0, 20), 'note' => mb_substr(trim((string)($u['note'] ?? '')), 0, 120)];
    }
    $date = (string)($data['delivery_date'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = '';
    $time = (string)($data['arrive_from'] ?? ''); if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) $time = '';
    $email = trim((string)($data['email'] ?? '')); if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';
    return [
        'keep' => !empty($data['keep']),
        'reply' => mb_substr(trim((string)($data['reply'] ?? '')), 0, 2000), 'items' => $items, 'unknown' => $unknown,
        'company' => mb_substr(trim((string)($data['company'] ?? '')), 0, 150), 'email' => $email,
        'deliveryDate' => $date, 'arriveFrom' => $time, 'confirmed' => !empty($data['confirmed']),
    ];
}

/** Kép (bináris) → Anthropic image blokk, szükség esetén kicsinyítve. */
function ai_image_block(string $bin): ?array {
    $mime = 'image/jpeg';
    if (function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($bin))) {
        $w = imagesx($im); $h = imagesy($im); $max = 1600;
        if ($w > $max || $h > $max || strlen($bin) > 3500000) {
            $s = min(1, $max / max($w, $h)); $nw = (int)($w * $s); $nh = (int)($h * $s);
            $dst = imagecreatetruecolor($nw, $nh); imagecopyresampled($dst, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
            ob_start(); imagejpeg($dst, null, 85); $bin = (string)ob_get_clean(); imagedestroy($dst);
        } else {
            $info = @getimagesizefromstring($bin); $mime = $info['mime'] ?? 'image/jpeg';
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) { ob_start(); imagejpeg($im, null, 85); $bin = (string)ob_get_clean(); $mime = 'image/jpeg'; }
        }
        imagedestroy($im);
    } elseif (strlen($bin) > 4500000) return null;
    return ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($bin)]];
}

/** Beérkezett tétel (e-mail / admin fotó) mentése a rendelesek/inbox mappába. */
function inbox_dir(): string {
    $d = DATA_DIR . '/inbox';
    if (!is_dir($d)) @mkdir($d, 0750, true);
    return $d;
}
function inbox_save(array $item): void {
    file_put_contents(inbox_dir() . '/' . $item['id'] . '.json', json_encode($item, JSON_UNESCAPED_UNICODE), LOCK_EX);
}
function inbox_load(string $id): ?array {
    $id = preg_replace('/[^a-z0-9-]/', '', $id);
    $f = inbox_dir() . '/' . $id . '.json';
    return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: null) : null;
}

/** Beérkezett tétel kiolvasása AI-val (szöveg + képek). */
function inbox_parse(array &$item): void {
    $content = [];
    $txt = "Feladó: " . ($item['from'] ?? '') . "\nTárgy: " . ($item['subject'] ?? '') . "\nDátum: " . ($item['date'] ?? '') . "\n\n" . mb_substr((string)($item['text'] ?? ''), 0, 20000);
    foreach ((array)($item['files'] ?? []) as $f) {
        $bin = @file_get_contents(inbox_dir() . '/' . $f);
        if ($bin !== false && ($b = ai_image_block($bin))) $content[] = $b;
        if (count($content) >= 5) break;
    }
    $content[] = ['type' => 'text', 'text' => trim($txt) !== '' ? $txt : 'A rendelés a képen van.'];
    $r = ai_call(ai_system('extract'), [['role' => 'user', 'content' => $content]], 3000);
    if ($r['ok']) {
        $item['parsed'] = ai_clean_items($r['data']);
        if (($item['parsed']['email'] ?? '') === '' && !empty($item['fromEmail'])) $item['parsed']['email'] = $item['fromEmail'];
        $item['parseError'] = '';
    } else {
        $item['parseError'] = $r['error'];
    }
}
