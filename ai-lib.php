<?php
/**
 * Nagybani Gastro – közös AI-segédfüggvények (ai.php, admin.php, email-in.php használja).
 * A Claude API-kulcsot a fejlesztői módban kell megadni; a rendelesek/admin.json-ba kerül.
 *
 * Felismerés három lépésben:
 *   1. a modell a terméklista azonosítóját adja vissza (a listában a más nevek / becenevek is szerepelnek),
 *   2. ha nem talált azonosítót, a szerver hasonlóság alapján keres (ékezet és elírás nem számít),
 *   3. amit az admin egyszer kézzel párosított, azt megjegyezzük (rendelesek/ai-aliases.json).
 * A bizonytalan pontokból egyenként megválaszolható kérdések lesznek (gombokkal).
 */
defined('DATA_DIR') || define('DATA_DIR', __DIR__ . '/rendelesek');
defined('CATALOG')  || define('CATALOG', __DIR__ . '/catalog.json');
defined('AI_MODEL') || define('AI_MODEL', 'claude-haiku-5-5');
defined('AI_TZ')    || define('AI_TZ', 'Europe/Budapest');
const AI_FREE_UNITS = ['kg', 'db', 'doboz', 'csomó', 'köteg', 'csomag', 'zsák'];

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

/* ---------- Szövegnormalizálás és hasonlóság ---------- */
function ai_norm(string $s): string {
    $s = mb_strtolower($s, 'UTF-8');
    $s = strtr($s, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ö'=>'o','ő'=>'o','ú'=>'u','ü'=>'u','ű'=>'u','ä'=>'a','ë'=>'e','ï'=>'i','ô'=>'o','û'=>'u','ç'=>'c','ñ'=>'n','ý'=>'y']);
    $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
    $s = preg_replace('/\b(\d+)\s*(kg|db|g|l)\b/', ' ', $s);          // mennyiség a névben nem számít
    $s = preg_replace('/\b(io|i o|extra)\b/', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}
/** Megtanult nevek: normalizált név → termékazonosító */
function ai_learned(): array {
    $f = DATA_DIR . '/ai-aliases.json';
    return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
}
function ai_learn(string $text, string $id): void {
    $k = ai_norm($text); if ($k === '' || mb_strlen($k) > 60 || !isset(ai_products()[$id])) return;
    $a = ai_learned(); if (($a[$k] ?? '') === $id) return;
    $a[$k] = $id;
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0750, true);
    file_put_contents(DATA_DIR . '/ai-aliases.json', json_encode($a, JSON_UNESCAPED_UNICODE), LOCK_EX);
}
/** Egy termék összes neve: fő név, zárójel nélkül, zárójeles részek, más nevek, megtanult nevek */
function ai_names(): array {
    static $idx = null;
    if ($idx !== null) return $idx;
    $idx = [];
    foreach (ai_products() as $id => $p) {
        $n = (string)$p['name'];
        $c = [$n, preg_replace('/\s*\(.*?\)\s*/u', ' ', $n)];
        if (preg_match_all('/\((.*?)\)/u', $n, $m)) foreach ($m[1] as $in) foreach (preg_split('/[,;\/]/u', $in) as $x) $c[] = $x;
        foreach (preg_split('/\s*[–-]\s*/u', $n) as $x) $c[] = $x;                        // "Szőlő – fehér" → "Szőlő"
        foreach ((array)($p['aliases'] ?? []) as $x) $c[] = (string)$x;
        foreach ($c as $x) { $k = ai_norm($x); if (mb_strlen($k) >= 3) $idx[$k][$id] = true; }
    }
    foreach (ai_learned() as $k => $id) if (isset(ai_products()[$id])) $idx[$k][$id] = true;
    return $idx;
}
function ai_sim(string $a, string $b): float {
    if ($a === $b) return 1.0;
    $la = strlen($a); $lb = strlen($b); if (!$la || !$lb) return 0.0;
    $lev = 1 - levenshtein(substr($a, 0, 250), substr($b, 0, 250)) / max($la, $lb);
    // szavak: "lollo verde" ↔ "lollo"; "pucolt krumpli kocka" ↔ "pucolt krumpli"
    $ta = explode(' ', $a); $tb = explode(' ', $b);
    $tm = function (string $t, array $set): float {
        $best = 0.0;
        foreach ($set as $u) {
            if ($t === $u) return 1.0;
            if (strlen($t) > 3 && strlen($u) > 3 && 1 - levenshtein($t, $u) / max(strlen($t), strlen($u)) >= .8) $best = .7;
        }
        return $best;
    };
    $cb = 0; foreach ($tb as $t) $cb += $tm($t, $ta); $cb /= count($tb);   // a jelölt szavai a kérésben
    $ca = 0; foreach ($ta as $t) $ca += $tm($t, $tb); $ca /= count($ta);   // a kérés szavai a jelöltben
    return max($lev, $cb * (0.62 + 0.33 * $ca));
}
/** A legjobb találatok: [[id, pont], ...] csökkenő sorrendben */
function ai_match(string $text, int $n = 3): array {
    $q = ai_norm($text); if ($q === '') return [];
    $best = [];
    foreach (ai_names() as $k => $ids) {
        $s = ai_sim($q, $k);
        foreach ($ids as $id => $_) if ($s > ($best[$id] ?? 0)) $best[$id] = $s;
    }
    arsort($best);
    $out = []; foreach (array_slice($best, 0, $n, true) as $id => $s) $out[] = [$id, round($s, 3)];
    return $out;
}

/* ---------- Mértékegységek ---------- */
function ai_unit(string $u, array $allowed): string {
    $n = ai_norm($u);
    $map = ['kilo' => 'kg', 'kilogramm' => 'kg', 'kg' => 'kg', 'kgs' => 'kg', 'darab' => 'db', 'db' => 'db', 'drb' => 'db', 'pcs' => 'db', 'fej' => 'db',
            'zsak' => 'zsák', 'zs' => 'zsák', 'csomo' => 'csomó', 'csom' => 'csomó', 'csokor' => 'köteg', 'koteg' => 'köteg', 'ktg' => 'köteg', 'kot' => 'köteg',
            'csomag' => 'csomag', 'cs' => 'csomag', 'csmg' => 'csomag', 'doboz' => 'doboz', 'dob' => 'doboz', 'db doboz' => 'doboz', 'talca' => 'doboz'];
    $c = $map[$n] ?? $u;
    if (in_array($c, $allowed, true)) return $c;
    foreach ($allowed as $a) if (ai_norm($a) === $n) return $a;
    if (preg_match('/vodor/', $n)) { foreach ($allowed as $a) if (strpos($a, 'vödör') === 0 && (preg_match('/10/', $n) ? strpos($a, '10') : strpos($a, '5 ')) !== false) return $a; }
    return '';
}

/** A terméklista tömören, a modellnek. */
function ai_catalog_text(): string {
    $learned = [];
    foreach (ai_learned() as $k => $id) $learned[$id][] = $k;
    $lines = [];
    foreach (ai_products() as $p) {
        $l = $p['id'] . ' | ' . $p['name'];
        $al = array_merge((array)($p['aliases'] ?? []), array_slice($learned[$p['id']] ?? [], 0, 6));
        if ($al) $l .= ' | más néven: ' . implode(', ', $al);
        $l .= ' | ' . $p['cat'] . ' | egység: ' . implode(', ', (array)$p['units']);
        if (!empty($p['variants']['options'])) $l .= ' | ' . ($p['variants']['label'] ?? 'változat') . ': ' . implode(', ', $p['variants']['options']);
        if (!empty($p['cleaned'])) $l .= ' | tisztított (13:00-ig leadva másnapra, utána holnaputánra)';
        if (isset($p['orderable']) && !$p['orderable']) $l .= ' | NEM RENDELHETŐ (ár egyeztetés)';
        $lines[] = $l;
    }
    return implode("\n", $lines);
}

function ai_now(): DateTimeImmutable { return new DateTimeImmutable('now', new DateTimeZone(AI_TZ)); }
function ai_day_label(string $ymd): string {
    $napok = ['vasárnap','hétfő','kedd','szerda','csütörtök','péntek','szombat'];
    $ho = ['jan.','febr.','márc.','ápr.','máj.','jún.','júl.','aug.','szept.','okt.','nov.','dec.'];
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new DateTimeZone(AI_TZ)); if (!$d) return $ymd;
    return $napok[(int)$d->format('w')] . ', ' . $ho[(int)$d->format('n') - 1] . ' ' . $d->format('j') . '.';
}
function ai_today_text(): string {
    $now = ai_now();
    return $now->format('Y-m-d') . ' (' . ai_day_label($now->format('Y-m-d')) . '), ' . $now->format('H:i');
}
/** A következő szállítási napok (vasárnap nincs) – a dátum-kérdés gombjaihoz */
function ai_next_days(int $n = 3): array {
    $d = ai_now()->setTime(0, 0); $out = [];
    while (count($out) < $n) { $d = $d->modify('+1 day'); if ($d->format('w') !== '0') $out[] = $d->format('Y-m-d'); }
    return $out;
}

/** A rendelés szerkezete, amit a modellnek ki kell töltenie (tool use). */
function ai_tool(): array {
    $opt = ['type' => 'object', 'properties' => ['label' => ['type' => 'string'], 'value' => ['type' => 'string']], 'required' => ['label', 'value']];
    return [
        'name' => 'rendeles',
        'description' => 'A rendelés aktuális állapota, a pontosító kérdések és a válasz.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'reply' => ['type' => 'string', 'description' => 'Rövid magyar válasz a megrendelőnek (1–2 mondat). A kérdéseket NE írd ide, azok a questions mezőbe kerülnek.'],
                'note' => ['type' => 'string', 'description' => 'Csak kiolvasásnál: belső megjegyzés a kollégáknak, rövid, tőmondatos pontokban (sorokra tördelve), ami a kérdéseken kívül fontos. Üres, ha nincs.'],
                'items' => ['type' => 'array', 'description' => 'Az összes kért tétel, a listában nem szereplők is (azoknál id üres).', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string', 'description' => 'A termék azonosítója a listából. Ha biztosan nincs a listában, üres.'],
                        'text' => ['type' => 'string', 'description' => 'A tétel neve úgy, ahogy a megrendelő írta (javítás nélkül).'],
                        'src' => ['type' => 'string', 'description' => 'A forrás pontos, szó szerinti részlete (sor vagy sorrész), amiből a tételt kiolvastad – betűre egyezzen az eredetivel. Képnél azt írd ide, amit a képen olvasol.'],
                        'qty' => ['type' => 'number'],
                        'unit' => ['type' => 'string', 'description' => 'A termék egyik megengedett egysége. Ha a megrendelő nem adta meg, és több egység is lehet, üres.'],
                        'variant' => ['type' => 'string', 'description' => 'Változat a megadott lehetőségek közül, ha kiderül.'],
                        'note' => ['type' => 'string', 'description' => 'A megrendelő megjegyzése a tételhez (pl. érettség, méret).'],
                        'uncertain' => ['type' => 'boolean', 'description' => 'Igaz, ha bármi bizonytalan ennél a tételnél.'],
                    ],
                    'required' => ['id', 'text', 'qty'],
                ]],
                'questions' => ['type' => 'array', 'description' => 'Pontosító kérdések, tételenként külön-külön, mindegyik egyetlen dologra kérdez. Ha a válasz néhány lehetőség közül választható, add meg őket (rövid, koppintható feliratok).', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'item' => ['type' => 'integer', 'description' => 'Az items tömb indexe (0-tól), vagy -1, ha nem tételhez tartozik (pl. szállítási nap).'],
                        'field' => ['type' => 'string', 'enum' => ['product', 'unit', 'variant', 'qty', 'note', 'date', 'company', 'other']],
                        'text' => ['type' => 'string', 'description' => 'A kérdés, röviden (pl. "Lollo saláta: kilóra vagy darabra?").'],
                        'kind' => ['type' => 'string', 'enum' => ['choice', 'yesno', 'text']],
                        'options' => ['type' => 'array', 'items' => $opt, 'description' => 'product: value = termékazonosító (üres = egyedi tétel); unit/variant: az egység / változat pontos neve; date: YYYY-MM-DD; yesno: value "igen" / "nem".'],
                    ],
                    'required' => ['item', 'field', 'text', 'kind'],
                ]],
                'company' => ['type' => 'string', 'description' => 'Konyha/cég neve, ha kiderül.'],
                'company_src' => ['type' => 'string', 'description' => 'A forrás szó szerinti részlete, amiből a cégnevet vetted.'],
                'email' => ['type' => 'string'],
                'delivery_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, ha kiderül, különben üres.'],
                'date_src' => ['type' => 'string', 'description' => 'A forrás szó szerinti részlete, amiből a szállítási napot számoltad (pl. "holnapra").'],
                'arrive_from' => ['type' => 'string', 'description' => 'HH:MM, ha kiderül, különben üres.'],
                'has_key' => ['type' => 'boolean', 'description' => 'Igaz, ha a megrendelő szerint van kulcsunk (bármikor hozhatjuk az árut).'],
                'confirmed' => ['type' => 'boolean', 'description' => 'Csak akkor igaz, ha a megrendelő a visszamondott teljes rendelést kifejezetten jóváhagyta.'],
            ],
            'required' => ['reply', 'items', 'questions', 'confirmed'],
        ],
    ];
}

function ai_system(string $mode): string {
    $base = "Te a Nagybani Gastro (zöldség-gyümölcs nagykereskedés éttermeknek, konyháknak) rendelésfelvevő asszisztense vagy. "
        . "Ma: " . ai_today_text() . " (budapesti idő). Vasárnap nem szállítunk. Árakról nem beszélsz.\n"
        . "FELISMERÉS: a megrendelők sokszor nem pontosan a listánk szerint írják a terméket (pl. \"lollo verde\", \"frisé\", \"bébyspenót\", \"kígyó uborka\", \"pucolt krumpli\"). "
        . "Keresd meg a legközelebbi terméket a listában a név, a más nevek és az elírások alapján, és add meg az azonosítóját. "
        . "Csak akkor hagyd üresen az id-t, ha tényleg nincs hasonló termék a listában. Ha két termék is szóba jöhet, add meg a valószínűbbet, és tegyél fel 'product' kérdést a lehetőségekkel.\n"
        . "EGYSÉG: csak a termék megengedett egységei közül választhatsz. Ha a megrendelő darabot kér és a termék darabban is rendelhető, az jó. "
        . "Ha nem derül ki az egység és több is lehet, hagyd üresen, és tegyél fel 'unit' kérdést gombokkal (pl. kg / db). Ne írj kérdést a tétel nevébe vagy megjegyzésébe.\n"
        . "VÁLTOZAT: ha a terméknek van változata (pl. vágás, szín) és nem derül ki, kérdezz rá 'variant' kérdéssel, a lehetőségek gombként.\n"
        . "KÉRDÉSEK: minden bizonytalanság külön kérdés, egyszerre egy dologra. Eldöntendő kérdésnél kind=yesno. Ha a válasz választható, mindig adj gombokat. "
        . "A 'NEM RENDELHETŐ' tételeket vedd fel id-vel, de jelezd a jegyzetben, hogy az ára egyeztetés tárgya.\n"
        . "Mértékegységek: kg, db, doboz, csomó, köteg, csomag, zsák – vödör csak savanyúságnál. A csomó és a köteg két külön egység, ne cseréld fel. "
        . "Rövidítések: kiló = kg, darab = db, fej = db, ktg = köteg, csom = csomó, cs = csomag, dob = doboz.\n"
        . "KULCS: ha a megrendelő jelzi, hogy van kulcsunk / bármikor hozhatjuk / nyitva hagyják, legyen has_key igaz.\n\n"
        . "TERMÉKLISTA (azonosító | név | más nevek | kategória | egységek | változatok):\n" . ai_catalog_text();
    if ($mode === 'chat') {
        return $base . "\n\nCSEVEGÉS: magázódj, legyél rövid és barátságos (1–2 mondat a reply-ban). "
            . "Minden válaszodban az 'items' mezőben add vissza a TELJES eddigi rendelést (nem csak az újat). "
            . "A pontosító kérdéseket a 'questions' mezőbe tedd, a reply-ban ne sorold fel őket – a megrendelő egyenként, gombokkal válaszol, és a válaszai \"Pontosítás:\" kezdetű üzenetként érkeznek. "
            . "Amire már válaszolt, arra ne kérdezz rá újra. "
            . "Ha a megrendelő jelzi, hogy nincs több tétel, mondd vissza tételesen az egész rendelést, és kérj megerősítést. 'confirmed' csak kifejezett igen után igaz. "
            . "A cégnevet, a szállítás napját és idejét nem kell kérdezned, azt a következő lépésben adja meg az űrlapon. "
            . "A reply szövegét felolvashatjuk: ne használj felsorolásjelet, emojit vagy táblázatot.";
    }
    if ($mode === 'photo') {
        return $base . "\n\nFOTÓ: a megrendelő a saját rendelését fotózta le (kézzel írt lista, táblázat). Olvasd ki az összes tételt. "
            . "A reply legyen egy rövid mondat (pl. \"12 tételt olvastam ki, 3 dolgot kell pontosítanunk.\"). "
            . "A cégnevet és a szállítást nem kell kérdezned. 'confirmed' legyen hamis.";
    }
    return $base . "\n\nKIOLVASÁS (e-mail vagy kép, a kollégák nézik át): olvasd ki a rendelést. "
        . "Ha kiderül a konyha/cég neve (pl. aláírásból, a feladó nevéből, domainből), a szállítás napja (pl. 'holnapra', 'péntekre' – számold ki a mai dátumból; ha a levél időpontja alapján más nap jönne ki, azt írd a jegyzetbe), az érkezési idő vagy az e-mail-cím, töltsd ki, és add meg a forrásrészletet is. "
        . "EGYSÉG KIOLVASÁSNÁL: ha a megrendelő megadott egységet, azt írd a unit mezőbe pontosan úgy, ahogy kérte (akkor is, ha a terméknél nincs ilyen egység), és ne kérdezz rá. Csak akkor kérdezz egységre, ha egyáltalán nem adta meg. "
        . "Ha a szállítás napja nem derül ki, tegyél fel 'date' kérdést (item -1). Ha a konyha neve nem derül ki, tegyél fel 'company' kérdést. "
        . "A reply legyen üres; a 'note' mezőbe tőmondatokban, soronként írd, amit a kollégáknak tudniuk kell. 'confirmed' legyen hamis.";
}

/** Claude-hívás tool use-zal. $messages: Anthropic messages formátum. */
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
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120]);
        $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $cerr = curl_error($ch); curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => 120, 'ignore_errors' => true]]);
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
    if (preg_match('/\{.*\}/s', $text, $m) && is_array($j = json_decode($m[0], true)) && isset($j['items'])) return ['ok' => true, 'data' => $j];
    if (trim($text) !== '') return ['ok' => true, 'data' => ['reply' => trim($text), 'keep' => true]];
    return ['ok' => false, 'error' => 'Az AI nem adott értelmezhető választ.'];
}

/**
 * A modell válaszát a valódi terméklistához igazítja, és egységes kérdéslistát készít.
 * Tétel: {id, name, text, src, qty, unit, variant, note, category, cleaned, custom, uncertain}
 * Kérdés: {id, item, field, text, kind, options:[{label,value}]}
 */
function ai_clean_items(array $data, string $mode = 'extract'): array {
    $P = ai_products();
    $s = fn($v, $n) => mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$v)), 0, $n);
    $raw = (array)($data['items'] ?? []);
    foreach ((array)($data['unknown'] ?? []) as $u) $raw[] = ['id' => '', 'text' => $u['text'] ?? '', 'qty' => $u['qty'] ?? 0, 'unit' => $u['unit'] ?? '', 'note' => $u['note'] ?? '', 'uncertain' => true];
    $items = []; $qs = []; $map = [];
    $addQ = function (int $item, string $field, string $text, string $kind, array $opts = []) use (&$qs) {
        foreach ($qs as $q) if ($q['item'] === $item && $q['field'] === $field && $field !== 'other' && $field !== 'note') return;
        $qs[] = ['id' => 'q' . count($qs), 'item' => $item, 'field' => $field, 'text' => $text, 'kind' => $kind, 'options' => array_values($opts)];
    };
    foreach ($raw as $i => $it) {
        $qty = round((float)str_replace(',', '.', (string)($it['qty'] ?? 0)), 2);
        $text = $s($it['text'] ?? '', 120);
        $id = (string)($it['id'] ?? '');
        $p = $P[$id] ?? null;
        $cands = [];
        if (!$p && $text !== '') {                       // a modell nem adott jó azonosítót → hasonlóság alapján
            $cands = ai_match($text, 3);
            if ($cands && ($cands[0][1] >= .95 || ($cands[0][1] >= .8 && $cands[0][1] - ($cands[1][1] ?? 0) >= .08))) $p = $P[$cands[0][0]];
        } elseif ($p && $text !== '') {
            $cands = [];
        }
        if ($text === '' && !$p) continue;
        if ($qty <= 0) $qty = 1;
        if ($qty > 9999) $qty = 9999;
        $k = count($items); $map[$i] = $k;
        $unitIn = $s($it['unit'] ?? '', 20);
        $line = ['id' => $p['id'] ?? '', 'name' => $p['name'] ?? $text, 'text' => $text ?: ($p['name'] ?? ''), 'src' => $s($it['src'] ?? '', 300),
                 'qty' => $qty, 'unit' => '', 'variant' => '', 'note' => $s($it['note'] ?? '', 160),
                 'category' => $p['cat'] ?? 'Egyéb', 'cleaned' => !empty($p['cleaned']), 'custom' => !$p, 'uncertain' => !empty($it['uncertain'])];
        // a modell néha a névbe/megjegyzésbe írja a kérdést – kiszedjük
        $line['note'] = trim(preg_replace('/\s*[–-]?\s*(kg|kiló|db|darab)\s+vagy\s+(kg|kiló|db|darab)\s*\??/iu', '', $line['note']));
        if ($p) {
            $units = (array)$p['units'];
            $u = $unitIn !== '' ? ai_unit($unitIn, $units) : '';
            // e-mailes rendelés: ha más / ismeretlen egységben kérték, úgy marad, ahogy kérték (szerkeszthető) – nem kötünk bele
            if ($u === '' && $unitIn !== '' && $mode === 'extract') $u = mb_strtolower($unitIn);
            if ($u === '' && count($units) === 1) $u = $units[0];
            if ($u === '') {
                $u = $units[0]; $line['uncertain'] = true;
                $addQ($k, 'unit', $p['name'] . ': ' . implode(' vagy ', $units) . '?', 'choice', array_map(fn($x) => ['label' => $x, 'value' => $x], $units));
            }
            $line['unit'] = $u;
            $opts = (array)($p['variants']['options'] ?? []);
            $var = $s($it['variant'] ?? '', 40);
            if ($var === '' && $opts && $text !== '') {          // "lollo verde" → zöld, "pucolt krumpli kocka" → kocka
                $tn = ' ' . ai_norm($text) . ' ';
                $hint = ['verde' => 'zold', 'green' => 'zold', 'rossa' => 'piros', 'rosso' => 'piros', 'red' => 'piros', 'kockazott' => 'kocka', 'kockara' => 'kocka',
                         'karikazott' => 'karika', 'reszelve' => 'reszelt', 'szeletelt' => 'szelet', 'cikkekre' => 'cikk', 'egeszben' => 'egesz'];
                foreach ($hint as $hk => $hv) $tn = str_replace(' ' . $hk . ' ', ' ' . $hv . ' ', $tn);
                foreach ($opts as $o) if (strpos($tn, ' ' . ai_norm($o) . ' ') !== false) { $var = $o; break; }
            }
            if ($var !== '') { foreach ($opts as $o) if (ai_norm($o) === ai_norm($var)) { $line['variant'] = $o; break; } }
            if ($var !== '' && $line['variant'] === '') $line['note'] = trim($line['note'] . ' (' . $var . ')');
            if ($opts && $line['variant'] === '') {
                $line['uncertain'] = true;
                $addQ($k, 'variant', $p['name'] . ' – ' . mb_strtolower($p['variants']['label'] ?? 'változat') . '?', 'choice', array_map(fn($o) => ['label' => $o, 'value' => $o], $opts));
            }
            if (isset($p['orderable']) && !$p['orderable']) { $line['uncertain'] = true; $line['note'] = trim($line['note'] . ' Ár egyeztetés.'); }
            if ($text !== '' && ai_norm($text) !== ai_norm($p['name'])) {
                // ha a hasonlóság gyenge volt, rákérdezünk
                $m = ai_match($text, 3);
                if ($m && $m[0][0] !== $p['id'] && $m[0][1] >= .9) $line['uncertain'] = true;
            }
        } else {
            // a listában nem szereplő tételnél is csak ezek (vödör csak savanyúságnál van)
            $line['unit'] = $unitIn !== '' ? (ai_unit($unitIn, AI_FREE_UNITS) ?: 'kg') : 'kg';
            $line['uncertain'] = true;
            $opts = [];
            foreach ($cands as [$cid, $sc]) if ($sc >= .55) $opts[] = ['label' => $P[$cid]['name'], 'value' => $cid];
            if ($opts) {
                $opts[] = ['label' => 'Egyik sem – egyedi tétel', 'value' => ''];
                $addQ($k, 'product', '„' . $text . '” – erre gondolt?', 'choice', $opts);
            }
        }
        $items[] = $line;
    }
    // a modell kérdései
    foreach ((array)($data['questions'] ?? []) as $q) {
        $field = (string)($q['field'] ?? 'other');
        if (!in_array($field, ['product', 'unit', 'variant', 'qty', 'note', 'date', 'company', 'other'], true)) $field = 'other';
        $ii = (int)($q['item'] ?? -1);
        $item = $ii >= 0 && isset($map[$ii]) ? $map[$ii] : -1;
        if ($item < 0 && !in_array($field, ['date', 'company', 'other', 'note'], true)) continue;
        if ($mode !== 'extract' && in_array($field, ['date', 'company'], true)) continue;     // a vevő az űrlapon adja meg
        $text = $s($q['text'] ?? '', 200); if ($text === '') continue;
        $kind = in_array($q['kind'] ?? '', ['choice', 'yesno', 'text'], true) ? $q['kind'] : 'text';
        $opts = [];
        foreach ((array)($q['options'] ?? []) as $o) {
            $lab = $s(is_array($o) ? ($o['label'] ?? '') : $o, 60); $val = $s(is_array($o) ? ($o['value'] ?? $lab) : $o, 60);
            if ($lab !== '') $opts[] = ['label' => $lab, 'value' => $val];
        }
        if ($item >= 0) {
            $line = $items[$item]; $p = $P[$line['id']] ?? null;
            if ($field === 'unit') { if (!$p || count($p['units']) < 2 || ($mode === 'extract' && trim((string)($raw[$ii]['unit'] ?? '')) !== '')) continue; $opts = array_map(fn($x) => ['label' => $x, 'value' => $x], $p['units']); $kind = 'choice'; }
            if ($field === 'variant') { if (!$p || empty($p['variants']['options'])) { $field = 'note'; } else { $opts = array_map(fn($x) => ['label' => $x, 'value' => $x], $p['variants']['options']); $kind = 'choice'; } }
            if ($field === 'product') { $opts = array_values(array_filter($opts, fn($o) => $o['value'] === '' || isset($P[$o['value']]))); if (count($opts) < 2) { $kind = 'text'; } else $kind = 'choice'; }
            $items[$item]['uncertain'] = true;
            // ha már a szerver feltette ugyanezt, a modell (jobb) szövegét használjuk
            $dup = false;
            foreach ($qs as &$e) if ($e['item'] === $item && $e['field'] === $field && in_array($field, ['unit', 'variant', 'product'], true)) { $e['text'] = $text; if ($field === 'product' && count($opts) >= 2) $e['options'] = $opts; $dup = true; }
            unset($e);
            if ($dup) continue;
        }
        if ($field === 'date') {
            $kind = 'choice'; $opts = array_map(fn($d) => ['label' => ai_day_label($d), 'value' => $d], ai_next_days(3));
        }
        if ($kind === 'yesno' && !$opts) $opts = [['label' => 'Igen', 'value' => 'igen'], ['label' => 'Nem', 'value' => 'nem']];
        if ($kind === 'choice' && count($opts) < 2) $kind = 'text';
        $addQ($item, $field, $text, $kind, $opts);
    }
    $date = (string)($data['delivery_date'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = '';
    $time = (string)($data['arrive_from'] ?? ''); if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) $time = '';
    $email = trim((string)($data['email'] ?? '')); if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';
    $company = $s($data['company'] ?? '', 150);
    if ($mode === 'extract' && $date === '') $addQ(-1, 'date', 'Melyik napra kéri a szállítást?', 'choice', array_map(fn($d) => ['label' => ai_day_label($d), 'value' => $d], ai_next_days(3)));
    if ($mode === 'extract' && $company === '') $addQ(-1, 'company', 'Melyik konyhának szól a rendelés?', 'text');
    foreach ($qs as $i => &$q) $q['id'] = 'q' . $i; unset($q);
    return [
        'keep' => !empty($data['keep']),
        'reply' => $s($data['reply'] ?? '', 1500),
        'note' => mb_substr(trim((string)($data['note'] ?? '')), 0, 2000),
        'items' => $items, 'questions' => $qs,
        'company' => $company, 'companySrc' => $s($data['company_src'] ?? '', 200), 'email' => $email,
        'deliveryDate' => $date, 'dateSrc' => $s($data['date_src'] ?? '', 200), 'arriveFrom' => $time, 'hasKey' => !empty($data['has_key']), 'confirmed' => !empty($data['confirmed']),
    ];
}

/** Kép (bináris) → Anthropic image blokk, szükség esetén kicsinyítve. */
function ai_image_block(string $bin): ?array {
    $mime = 'image/jpeg';
    if (function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($bin))) {
        $w = imagesx($im); $h = imagesy($im); $max = 1600;
        if ($w > $max || $h > $max || strlen($bin) > 3500000) {
            $sc = min(1, $max / max($w, $h)); $nw = (int)($w * $sc); $nh = (int)($h * $sc);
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

/** Beérkezett tétel kiolvasása AI-val (szöveg + képek + a vevő válaszai). */
function inbox_parse(array &$item): void {
    $content = [];
    $txt = "Feladó: " . ($item['from'] ?? '') . "\nTárgy: " . ($item['subject'] ?? '') . "\nDátum: " . ($item['date'] ?? '') . "\n\n" . mb_substr((string)($item['text'] ?? ''), 0, 20000);
    foreach ((array)($item['replies'] ?? []) as $r) $txt .= "\n\n--- A megrendelő válasza (" . ($r['date'] ?? '') . ") a pontosító kérdéseinkre ---\n" . mb_substr((string)($r['text'] ?? ''), 0, 8000);
    foreach ((array)($item['files'] ?? []) as $f) {
        $bin = @file_get_contents(inbox_dir() . '/' . $f);
        if ($bin !== false && ($b = ai_image_block($bin))) $content[] = $b;
        if (count($content) >= 5) break;
    }
    $content[] = ['type' => 'text', 'text' => trim($txt) !== '' ? $txt : 'A rendelés a képen van.'];
    $r = ai_call(ai_system('extract'), [['role' => 'user', 'content' => $content]], 4000);
    if ($r['ok']) {
        $item['parsed'] = ai_clean_items($r['data'], 'extract');
        if (($item['parsed']['email'] ?? '') === '' && !empty($item['fromEmail'])) $item['parsed']['email'] = $item['fromEmail'];
        $item['parseError'] = '';
    } else {
        $item['parseError'] = $r['error'];
    }
}
