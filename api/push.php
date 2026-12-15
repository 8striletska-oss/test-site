<?php
// Сповіщення через Firebase Cloud Messaging (HTTP v1).
// Працює, лише якщо поклали ключ сервісного акаунта Firebase у папку з даними (див. README).
declare(strict_types=1);

function fcmKeyPath(): string {
    return defined('FCM_SERVICE_ACCOUNT') ? FCM_SERVICE_ACCOUNT : dataDir() . '/fcm-service-account.json';
}

function fcmServiceAccount(): ?array {
    $p = fcmKeyPath();
    if (!is_file($p)) return null;
    $sa = json_decode((string)file_get_contents($p), true);
    if (!is_array($sa) || empty($sa['client_email']) || empty($sa['private_key']) || empty($sa['project_id'])) return null;
    return $sa;
}

function httpPost(string $url, string $body, array $headers): array {
    if (function_exists('curl_init')) {
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $res = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $err = curl_error($c);
        curl_close($c);
        return [$code, $res === false ? $err : (string)$res];
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body,
        'timeout' => 8, 'ignore_errors' => true,
    ]]);
    $res = @file_get_contents($url, false, $ctx);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+ (\d{3})#', $h, $m)) $code = (int)$m[1];
    return [$code, $res === false ? 'немає з\'єднання' : (string)$res];
}

function b64url(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

/** Токен доступу Google, кешується приблизно на годину. */
function fcmAccessToken(array $sa, ?string &$error = null): ?string {
    $cache = readJson('fcm-token.json');
    if (!empty($cache['token']) && ($cache['exp'] ?? 0) > time() + 60) return $cache['token'];

    $now = time();
    $tokenUri = $sa['token_uri'] ?? 'https://oauth2.googleapis.com/token';
    $jwt = b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . b64url(json_encode([
        'iss' => $sa['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'aud' => $tokenUri, 'iat' => $now, 'exp' => $now + 3600,
    ]));
    if (!openssl_sign($jwt, $sig, $sa['private_key'], OPENSSL_ALGO_SHA256)) { $error = 'не вдалося підписати запит ключем'; return null; }
    $jwt .= '.' . b64url($sig);

    [$code, $res] = httpPost($tokenUri,
        http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt]),
        ['Content-Type: application/x-www-form-urlencoded']);
    $j = json_decode($res, true);
    if ($code !== 200 || empty($j['access_token'])) { $error = "Google відповів $code: " . substr($res, 0, 300); return null; }
    locked(fn() => writeJson('fcm-token.json', ['token' => $j['access_token'], 'exp' => $now + (int)($j['expires_in'] ?? 3600)]));
    return $j['access_token'];
}

/** Надсилає одне сповіщення. Повертає 'ok', 'gone' (пристрій більше не існує) або текст помилки. */
function fcmSend(array $sa, string $access, string $deviceToken, string $title, string $text, array $data, ?string $webLink = null): string {
    $msg = ['message' => [
        'token' => $deviceToken,
        'notification' => ['title' => $title, 'body' => $text],
        'data' => array_map('strval', $data),
        'android' => ['priority' => 'HIGH', 'notification' => ['channel_id' => 'orders']],
    ]];
    if ($webLink !== null) {
        $msg['message']['webpush'] = ['headers' => ['Urgency' => 'high'], 'fcm_options' => ['link' => $webLink]];
    }
    [$code, $res] = httpPost('https://fcm.googleapis.com/v1/projects/' . rawurlencode($sa['project_id']) . '/messages:send',
        json_encode($msg, JSON_UNESCAPED_UNICODE),
        ['Content-Type: application/json; charset=utf-8', 'Authorization: Bearer ' . $access]);
    if ($code === 200) return 'ok';
    if ($code === 404 || strpos($res, 'UNREGISTERED') !== false) return 'gone';
    return "FCM $code: " . substr($res, 0, 300);
}

/**
 * Сповістити всі пристрої ролі ('admin' або 'client'); для клієнта — лише пристрої позиції $posId.
 * Повертає [надіслано, помилок, остання помилка].
 */
function pushTo(string $role, ?string $posId, string $title, string $text, array $data = []): array {
    // Тест: кожне сповіщення також іде у WhatsApp тим, хто входив через бота, з посиланням на потрібний екран.
    if (function_exists('waNotify') && ($data['type'] ?? '') !== 'test') {
        waNotify($role, $posId, "*{$title}*\n{$text}", isset($data['orderId']) ? appLink(['o' => $data['orderId']]) : appLink([]));
    }
    $sa = fcmServiceAccount();
    if (!$sa) return [0, 0, 'сповіщення не налаштовані'];
    $sessions = pruneSessions(readJson('sessions.json'));
    $targets = [];
    foreach (readJson('devices.json') as $tok => $d) {
        if (($d['role'] ?? '') !== $role || !isset($sessions[$d['sess'] ?? ''])) continue;
        if ($role === 'client' && ($d['posId'] ?? null) !== $posId) continue;
        $targets[(string)$tok] = ($d['platform'] ?? 'android') === 'web';
    }
    if (!$targets) return [0, 0, 'немає пристроїв'];
    $err = null;
    $access = fcmAccessToken($sa, $err);
    if (!$access) { error_log('postachannia push: ' . $err); return [0, count($targets), $err]; }

    $base = siteBase();
    $link = $base === null ? null : $base . ($role === 'admin' ? '/admin/' : '/');
    $sent = 0; $failed = 0; $last = null; $gone = [];
    foreach ($targets as $tok => $isWeb) {
        $tok = (string)$tok;
        $r = fcmSend($sa, $access, $tok, $title, $text, $data, $isWeb ? $link : null);
        if ($r === 'ok') $sent++;
        elseif ($r === 'gone') $gone[] = $tok;
        else { $failed++; $last = $r; error_log('postachannia push: ' . $r); }
    }
    if ($gone) {
        locked(function () use ($gone) {
            $d = readJson('devices.json');
            foreach ($gone as $t) unset($d[$t]);
            writeJson('devices.json', $d);
        });
    }
    return [$sent, $failed, $last];
}
