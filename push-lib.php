<?php
/**
 * Nagybani Gastro Admin – web push értesítések (külső szolgáltatás és csomag nélkül).
 * Szabványos Web Push: VAPID (ES256) + aes128gcm titkosítás (RFC 8291 / 8292), PHP openssl + curl.
 * Kulcsok: rendelesek/push.json, feliratkozások: rendelesek/push-subs.json
 */
defined('DATA_DIR') || define('DATA_DIR', __DIR__ . '/rendelesek');
defined('PUSH_SUBJECT') || define('PUSH_SUBJECT', 'mailto:info@nagybanigastro.hu');

function push_b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function push_unb64u(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }
function push_json(string $f): array { $p = DATA_DIR . '/' . $f; return is_file($p) ? (json_decode((string)file_get_contents($p), true) ?: []) : []; }
function push_save(string $f, array $d): void {
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0750, true);
    file_put_contents(DATA_DIR . '/' . $f, json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}
/** P-256 nyers (65 bájtos) nyilvános kulcs → PEM */
function push_pub_pem(string $raw): string {
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}
function push_new_ec(): array {
    $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if (!$k) throw new RuntimeException('Az openssl nem tud EC kulcsot készíteni.');
    $d = openssl_pkey_get_details($k);
    $x = str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT); $y = str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
    openssl_pkey_export($k, $pem);
    return ['key' => $k, 'pem' => $pem, 'raw' => "\x04" . $x . $y];
}
/** A szerver VAPID-kulcsa (első használatkor elkészül) */
function push_vapid(): array {
    $v = push_json('push.json');
    if (empty($v['private']) || empty($v['public'])) {
        $k = push_new_ec();
        $v = ['private' => $k['pem'], 'public' => push_b64u($k['raw']), 'created' => date('c')];
        push_save('push.json', $v);
    }
    return $v;
}
function push_hkdf(string $salt, string $ikm, string $info, int $len): string {
    $prk = hash_hmac('sha256', $ikm, $salt, true);
    return substr(hash_hmac('sha256', $info . "\x01", $prk, true), 0, $len);
}
/** DER ECDSA aláírás → nyers r||s (64 bájt) */
function push_der2raw(string $der): string {
    $pos = 2; if (ord($der[1]) & 0x80) $pos += ord($der[1]) & 0x7f;
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$pos + 1]); $v = substr($der, $pos + 2, $len); $pos += 2 + $len;
        $out .= str_pad(ltrim($v, "\0"), 32, "\0", STR_PAD_LEFT);
    }
    return $out;
}
function push_jwt(string $aud, array $v): string {
    $h = push_b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $c = push_b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => PUSH_SUBJECT]));
    openssl_sign("$h.$c", $sig, $v['private'], OPENSSL_ALGO_SHA256);
    return "$h.$c." . push_b64u(push_der2raw($sig));
}
/** A tartalom titkosítása a feliratkozás kulcsaival (aes128gcm) */
function push_encrypt(string $payload, string $p256dh, string $auth): string {
    $ua = push_unb64u($p256dh); $authSecret = push_unb64u($auth);
    if (strlen($ua) !== 65 || strlen($authSecret) < 16) throw new RuntimeException('Hibás feliratkozási kulcs.');
    $as = push_new_ec();
    $ecdh = openssl_pkey_derive(openssl_pkey_get_public(push_pub_pem($ua)), $as['key'], 32);
    if ($ecdh === false) throw new RuntimeException('ECDH hiba.');
    $ikm = push_hkdf($authSecret, $ecdh, "WebPush: info\0" . $ua . $as['raw'], 32);
    $salt = random_bytes(16);
    $cek = push_hkdf($salt, $ikm, "Content-Encoding: aes128gcm\0", 16);
    $nonce = push_hkdf($salt, $ikm, "Content-Encoding: nonce\0", 12);
    $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    return $salt . pack('N', 4096) . chr(65) . $as['raw'] . $ct . $tag;
}
/**
 * Értesítés minden feliratkozott eszközre. $msg: ['title','body','url','tag']
 * A lejárt feliratkozásokat (404/410) törli. Visszaadja a sikeres küldések számát.
 */
function push_send_all(array $msg): int {
    $subs = push_json('push-subs.json'); if (!$subs || !function_exists('curl_multi_init')) return 0;
    try { $v = push_vapid(); } catch (Throwable $e) { error_log('push: ' . $e->getMessage()); return 0; }
    $payload = json_encode($msg + ['ts' => time()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $mh = curl_multi_init(); $hs = [];
    foreach ($subs as $id => $s) {
        try {
            $u = parse_url($s['endpoint']); $aud = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
            $body = push_encrypt($payload, $s['keys']['p256dh'], $s['keys']['auth']);
            $ch = curl_init($s['endpoint']);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
                CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 86400', 'Urgency: high',
                    'Topic: ' . substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string)($msg['tag'] ?? 'nb')), 0, 32),
                    'Authorization: vapid t=' . push_jwt($aud, $v) . ', k=' . $v['public']]]);
            curl_multi_add_handle($mh, $ch); $hs[$id] = $ch;
        } catch (Throwable $e) { error_log('push: ' . $e->getMessage()); }
    }
    do { $st = curl_multi_exec($mh, $run); if ($run) curl_multi_select($mh, 1); } while ($run && $st === CURLM_OK);
    $ok = 0; $gone = [];
    foreach ($hs as $id => $ch) {
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($code >= 200 && $code < 300) $ok++;
        elseif ($code === 404 || $code === 410) $gone[] = $id;
        else error_log('push: HTTP ' . $code . ' ' . substr((string)curl_multi_getcontent($ch), 0, 200));
        curl_multi_remove_handle($mh, $ch); curl_close($ch);
    }
    curl_multi_close($mh);
    if ($gone) { $subs = push_json('push-subs.json'); foreach ($gone as $id) unset($subs[$id]); push_save('push-subs.json', $subs); }
    return $ok;
}
/** Kényelmi hívás a többi fájlból – soha nem dob hibát */
function push_notify(string $title, string $body, string $hash, string $tag = 'nb'): void {
    try {
        $base = '';
        $cfg = push_json('admin.json');
        if (preg_match('#^https?://[^\s"<>]+/$#', (string)($cfg['baseUrl'] ?? ''))) $base = $cfg['baseUrl'];
        push_send_all(['title' => $title, 'body' => $body, 'url' => $base . 'kezelo.html' . ($hash !== '' ? '#' . $hash : ''), 'tag' => $tag]);
    } catch (Throwable $e) { error_log('push_notify: ' . $e->getMessage()); }
}
