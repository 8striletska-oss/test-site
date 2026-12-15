<?php
// Спільний код API: налаштування, зберігання, сесії, ліміт спроб входу, відповіді.
declare(strict_types=1);

if (is_file(__DIR__ . '/config.php')) {
    require __DIR__ . '/config.php';
}
// Папка з даними. За замовчуванням: на три рівні вище за api/ (www/data), тобто поза сайтом.
if (!defined('DATA_DIR')) define('DATA_DIR', __DIR__ . '/../../../data');
if (!defined('ADMIN_INITIAL_PASSWORD')) define('ADMIN_INITIAL_PASSWORD', '');
if (!defined('PIN_LOGIN')) define('PIN_LOGIN', false); // вхід за PIN вимкнено: лише через WhatsApp

const CLIENT_SESSION_TTL = 90 * 86400; // позиція залишається в системі 90 днів від останнього входу в застосунок
const ADMIN_SESSION_TTL  = 14 * 86400;
const FAIL_WINDOW        = 900;        // 15 хвилин
const FAIL_LIMIT_IP      = 5;          // невдалих спроб з однієї адреси за вікно
const FAIL_LIMIT_ALL     = 100;        // невдалих спроб з усіх адрес разом за вікно
// 'received' лишається лише для старих замовлень.
const ORDER_STATUSES     = ['preparing', 'flight', 'onway', 'delayed', 'destroyed', 'refused', 'received'];
const STATUS_LABELS      = [
    'preparing' => 'Готується', 'flight' => 'Замовлено виліт', 'onway' => 'На шляху', 'delayed' => 'Затримка',
    'destroyed' => 'Знищено', 'refused' => 'Відмова', 'received' => 'Отримано',
];
const PRODUCT_COLORS     = ['none', 'green', 'red'];

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

// ---------- відповіді ----------

$GLOBALS['__deferred'] = [];

/** Виконати після того, як відповідь уже відправлена (сповіщення не гальмують інтерфейс). */
function defer(callable $fn): void { $GLOBALS['__deferred'][] = $fn; }

function out(array $data, int $code = 200): void {
    http_response_code($code);
    $json = (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($GLOBALS['__deferred']) {
        ignore_user_abort(true);
        header('Content-Length: ' . strlen($json));
        header('Connection: close');
        echo $json;
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        else { @ob_flush(); flush(); }
        foreach ($GLOBALS['__deferred'] as $fn) {
            try { $fn(); } catch (Throwable $e) { error_log('postachannia deferred: ' . $e->getMessage()); }
        }
    } else {
        echo $json;
    }
    exit;
}

function fail(string $msg, int $code = 400): void { out(['error' => $msg], $code); }

set_exception_handler(function (Throwable $e) {
    error_log('postachannia: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    fail('Помилка сервера', 500);
});

// ---------- запит ----------

function body(): array {
    static $b = null;
    if ($b === null) {
        $raw = file_get_contents('php://input') ?: '';
        if (strlen($raw) > 200000) fail('Завеликий запит', 413);
        $b = json_decode($raw, true);
        if (!is_array($b)) $b = [];
    }
    return $b;
}

function requirePost(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Потрібен POST', 405);
}

/** Текст із запиту: без керівних символів, обрізаний по краях, довжина 1..$max (або 0..$max, якщо $allowEmpty). */
function text($v, int $max, bool $allowEmpty = false): ?string {
    if (!is_string($v)) return $allowEmpty && $v === null ? '' : null;
    $v = preg_replace('/\R/u', ' ', $v) ?? '';
    $v = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $v) ?? '');
    if ($v === '') return $allowEmpty ? '' : null;
    if (!preg_match('/^.{1,' . $max . '}$/us', $v)) return null;
    return $v;
}

function clientIp(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    // Якщо запит прийшов через локальний проксі (nginx перед apache), справжню адресу передає проксі.
    $isLocal = !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    if ($isLocal) {
        $fwd = $_SERVER['HTTP_X_REAL_IP'] ?? '';
        if (!$fwd && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
            $fwd = end($parts);
        }
        if (filter_var($fwd, FILTER_VALIDATE_IP)) $ip = $fwd;
    }
    return $ip;
}

// ---------- зберігання ----------

function dataDir(): string {
    static $dir = null;
    if ($dir !== null) return $dir;
    $d = realpath(DATA_DIR);
    if ($d === false || !is_dir($d)) fail('Сервер: папку з даними не знайдено. Перевірте DATA_DIR у api/config.php', 500);
    $root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ($root && strpos($d . '/', rtrim($root, '/') . '/') === 0) {
        fail('Сервер: папка з даними лежить усередині сайту і доступна з інтернету. Перенесіть її за межі сайту', 500);
    }
    if (!is_writable($d)) fail('Сервер: немає права запису в папку з даними', 500);
    return $dir = $d;
}

function readJson(string $file): array {
    $p = dataDir() . '/' . $file;
    if (!is_file($p)) return [];
    $d = json_decode((string)file_get_contents($p), true);
    return is_array($d) ? $d : [];
}

/** Запис через тимчасовий файл: той, хто читає, ніколи не побачить файл наполовину записаним. */
function writeJson(string $file, array $data): void {
    $p = dataDir() . '/' . $file;
    $tmp = $p . '.tmp' . bin2hex(random_bytes(4));
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if ($json === false || file_put_contents($tmp, $json) === false || !rename($tmp, $p)) {
        @unlink($tmp);
        fail('Сервер: не вдалося зберегти дані', 500);
    }
}

/** Усі зміни даних проходять під одним замком, щоб одночасні запити не затирали один одного. */
function locked(callable $fn) {
    $h = fopen(dataDir() . '/.lock', 'c');
    if (!$h || !flock($h, LOCK_EX)) fail('Сервер: не вдалося заблокувати дані', 500);
    try { return $fn(); }
    finally { flock($h, LOCK_UN); fclose($h); }
}

function getPins(): array     { return array_values(readJson('pins.json')); }
function getProducts(): array { return readJson('products.json'); }
function getOrders(): array   { return readJson('orders.json'); }

function posExists(string $posId): bool {
    foreach (getPins() as $p) if (($p['id'] ?? null) === $posId) return true;
    return false;
}

// ---------- ліміт невдалих спроб ----------

/** Скільки секунд ще чекати (0 — можна пробувати). */
function lockoutSeconds(string $scope, int $ipLimit = FAIL_LIMIT_IP, int $allLimit = FAIL_LIMIT_ALL): int {
    $now = time();
    $a = readJson('attempts.json');
    $wait = 0;
    foreach ([[$scope . ':ip:' . clientIp(), $ipLimit], [$scope . ':all', $allLimit]] as [$key, $limit]) {
        $list = array_values(array_filter($a[$key] ?? [], fn($t) => $t > $now - FAIL_WINDOW));
        if (count($list) >= $limit) $wait = max($wait, $list[count($list) - $limit] + FAIL_WINDOW - $now);
    }
    return $wait;
}

function recordFail(string $scope): void {
    locked(function () use ($scope) {
        $now = time();
        $a = readJson('attempts.json');
        foreach ($a as $k => $list) {
            $a[$k] = array_values(array_filter($list, fn($t) => $t > $now - FAIL_WINDOW));
            if (!$a[$k]) unset($a[$k]);
        }
        $a[$scope . ':ip:' . clientIp()][] = $now;
        $a[$scope . ':all'][] = $now;
        writeJson('attempts.json', $a);
    });
}

function failTooMany(int $wait): void {
    fail('Забагато невдалих спроб. Спробуйте через ' . max(1, (int)ceil($wait / 60)) . ' хв', 429);
}

// ---------- сесії ----------

function tokenHash(string $t): string { return hash('sha256', $t); }

function newSession(string $role, ?string $posId, ?string $phone = null, ?string $name = null): string {
    $token = bin2hex(random_bytes(32));
    locked(function () use ($token, $role, $posId, $phone, $name) {
        $s = pruneSessions(readJson('sessions.json'));
        $s[tokenHash($token)] = ['role' => $role, 'posId' => $posId, 'phone' => $phone, 'name' => $name, 'created' => time(), 'seen' => time()];
        writeJson('sessions.json', $s);
    });
    return $token;
}

function pruneSessions(array $s): array {
    $now = time();
    foreach ($s as $h => $x) {
        $ttl = ($x['role'] ?? '') === 'admin' ? ADMIN_SESSION_TTL : CLIENT_SESSION_TTL;
        if (($x['seen'] ?? 0) < $now - $ttl) unset($s[$h]);
    }
    return $s;
}

/** Перевіряє токен із заголовка X-Auth-Token. Повертає сесію або відповідає 401. */
function requireSession(string $role): array {
    $t = $_SERVER['HTTP_X_AUTH_TOKEN'] ?? '';
    if (!is_string($t) || !preg_match('/^[a-f0-9]{64}$/', $t)) fail('Потрібно увійти', 401);
    $h = tokenHash($t);
    $all = readJson('sessions.json');
    $s = $all[$h] ?? null;
    $ttl = $role === 'admin' ? ADMIN_SESSION_TTL : CLIENT_SESSION_TTL;
    if (!$s || ($s['role'] ?? '') !== $role || ($s['seen'] ?? 0) < time() - $ttl) fail('Сесія завершилась, увійдіть знову', 401);
    if ($role === 'client' && !posExists((string)$s['posId'])) fail('Позицію видалено, увійдіть знову', 401);
    if ($s['seen'] < time() - 3600) { // оновлюємо «останній візит» не частіше разу на годину
        locked(function () use ($h) {
            $all = readJson('sessions.json');
            if (isset($all[$h])) { $all[$h]['seen'] = time(); writeJson('sessions.json', $all); }
        });
    }
    $s['hash'] = $h;
    return $s;
}

/** Видаляє сесії, для яких $match повертає true, разом із прив'язаними до них пристроями для сповіщень. Викликати всередині locked(). */
function revokeSessions(callable $match): void {
    $s = readJson('sessions.json');
    $gone = [];
    foreach ($s as $h => $x) if ($match($h, $x)) { $gone[$h] = true; unset($s[$h]); }
    if (!$gone) return;
    writeJson('sessions.json', $s);
    $d = readJson('devices.json');
    $before = count($d);
    $d = array_filter($d, fn($x) => !isset($gone[$x['sess'] ?? '']));
    if (count($d) !== $before) writeJson('devices.json', $d);
}

// ---------- пристрої для push ----------

function registerDevice(array $sess): void {
    requirePost();
    $tok = body()['fcmToken'] ?? '';
    if (!is_string($tok) || !preg_match('/^[A-Za-z0-9:_\-]{20,4096}$/', $tok)) fail('Невірний токен пристрою');
    $platform = (body()['platform'] ?? '') === 'web' ? 'web' : 'android';
    locked(function () use ($tok, $sess, $platform) {
        $d = readJson('devices.json');
        $d[$tok] = ['sess' => $sess['hash'], 'role' => $sess['role'], 'posId' => $sess['posId'], 'platform' => $platform, 'updated' => time()];
        writeJson('devices.json', $d);
    });
    out(['ok' => true]);
}

function logoutSession(array $sess): void {
    requirePost();
    locked(fn() => revokeSessions(fn($h) => $h === $sess['hash']));
    out(['ok' => true]);
}

/** Адреса сайту (https://домен/arm) — для посилань у сповіщеннях браузера. */
function siteBase(): ?string {
    $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || ($_SERVER['REQUEST_SCHEME'] ?? '') === 'https';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (!$https || !preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host)) return null;
    $dir = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/x/api/x.php'))), '/');
    return 'https://' . $host . $dir;
}

function fmtDate(string $date): string {
    $t = strtotime($date);
    return $t ? date('d.m H:i', $t) : $date;
}
