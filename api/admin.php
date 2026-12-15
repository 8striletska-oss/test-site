<?php
// API адмін-панелі.
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/push.php';
require __DIR__ . '/orders.php';
require __DIR__ . '/wa.php';

$action = $_GET['action'] ?? '';

function adminHash(): ?string {
    $a = readJson('admin.json');
    return is_string($a['hash'] ?? null) ? $a['hash'] : null;
}

if ($action === 'login') {
    requirePost();
    if ($w = lockoutSeconds('admin')) failTooMany($w);
    $pass = body()['password'] ?? '';
    if (!is_string($pass) || $pass === '' || strlen($pass) > 200) { recordFail('admin'); fail('Невірний пароль адміна', 401); }
    $hash = adminHash();
    $ok = false;
    if ($hash !== null) {
        $ok = password_verify($pass, $hash);
    } elseif (ADMIN_INITIAL_PASSWORD !== '' && hash_equals(ADMIN_INITIAL_PASSWORD, $pass)) {
        // Перший вхід: пароль із config.php перетворюється на хеш у папці з даними.
        locked(fn() => writeJson('admin.json', ['hash' => password_hash($pass, PASSWORD_DEFAULT), 'changed' => date('c')]));
        $ok = true;
    } elseif ($hash === null && ADMIN_INITIAL_PASSWORD === '') {
        fail('Пароль адміна ще не налаштовано: задайте ADMIN_INITIAL_PASSWORD у api/config.php', 500);
    }
    if (!$ok) { recordFail('admin'); fail('Невірний пароль адміна', 401); }
    out(['ok' => true, 'token' => newSession('admin', null)]);
}

$sess = requireSession('admin');
$b = body();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/** Змінити одне замовлення під замком. Повертає замовлення після зміни. */
function updateOrder(string $id, callable $fn): array {
    return locked(function () use ($id, $fn) {
        $orders = getOrders();
        if (!isset($orders[$id])) fail('Замовлення не знайдено', 404);
        $before = $orders[$id];
        $orders[$id] = $fn($orders[$id]);
        writeJson('orders.json', $orders);
        return [$before, $orders[$id]];
    });
}

function orderId(): string {
    $id = body()['id'] ?? '';
    if (!is_string($id) || !preg_match('/^ord_[A-Za-z0-9._]{1,40}$/', $id)) fail('Невірний id замовлення');
    return $id;
}

function productFields(): array {
    $b = body();
    $name = text($b['name'] ?? null, 100);
    $unit = text($b['unit'] ?? null, 20);
    $color = $b['color'] ?? 'none';
    if ($name === null || $unit === null) fail('Заповніть назву (до 100 символів) і одиницю (до 20)');
    if (!in_array($color, PRODUCT_COLORS, true)) $color = 'none';
    $active = array_key_exists('active', $b) ? (bool)$b['active'] : true;
    $kind = ($b['kind'] ?? 'product') === 'menu' ? 'menu' : 'product';
    $desc = text($b['description'] ?? '', 300, true);
    if ($desc === null) fail('Опис до 300 символів');
    return ['name' => $name, 'unit' => $unit, 'color' => $color, 'active' => $active, 'kind' => $kind, 'description' => $desc];
}

function productId(): string {
    $id = body()['id'] ?? '';
    if (!is_string($id) || $id === '' || strlen($id) > 60) fail('Невірний id продукту');
    return $id;
}

/** Перевіряє і чистить стан графіка доставок: лише відомі поля потрібних типів. */
function calendarState($s): array {
    if (!is_array($s) || !is_array($s['pos'] ?? null)) fail('Невірні дані графіка');
    $int = fn($v, $min, $max, $def) => is_numeric($v) ? max($min, min($max, (int)$v)) : $def;
    $date = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    $out = [
        'limit' => $int($s['limit'] ?? 4, 1, 50, 4),
        'per'   => $int($s['per'] ?? 2, 1, 10, 2),
        'days'  => $int($s['days'] ?? 35, 7, 120, 35),
        'maxs'  => $int($s['maxs'] ?? 10, 1, 60, 10),
        'dur'   => [],
        'pos'   => [],
        'urg'   => [],
        'extra' => [],
    ];
    foreach (['w', 'f', 'b'] as $t) $out['dur'][$t] = $int($s['dur'][$t] ?? 4, 1, 60, 4);
    foreach (array_slice($s['pos'], 0, 200) as $p) {
        if (!is_array($p)) continue;
        $name = text($p['n'] ?? '', 60) ?? 'Позиція';
        $u = [];
        foreach (['w', 'f', 'b'] as $t) $u[$t] = $date($p['u'][$t] ?? '');
        $out['pos'][] = ['n' => $name, 'u' => $u];
    }
    foreach ((is_array($s['urg'] ?? null) ? $s['urg'] : []) as $k => $v) {
        if ($v && preg_match('/^\d{1,3}\|[wfb]$/', (string)$k)) $out['urg'][(string)$k] = true;
    }
    foreach ((is_array($s['extra'] ?? null) ? $s['extra'] : []) as $k => $v) {
        if ($date((string)$k) !== '') $out['extra'][(string)$k] = $int($v, 1, 10, 1);
    }
    return $out;
}

/**
 * Позиції графіка = позиції з пін-кодів «Постачання» (за абеткою). Дані графіка прив'язуються за назвою.
 * Позиції графіка, яких немає серед пін-кодів, лишаються в кінці з linked=false — їх можна видалити.
 * Позначки ⚡ (urg) прив'язані до номера рядка, тому переносяться на нові номери.
 */
function syncCalendar(array $st): array {
    $ids = array_values(array_unique(array_map('strval', array_column(getPins(), 'id'))));
    sort($ids, SORT_STRING);
    $old = $st['pos'];
    // Якщо назва повторюється (наприклад, стару позицію графіка перейменували на назву з «Постачання»),
    // беремо рядок, де заповнено більше дат.
    $filled = fn($p) => count(array_filter($p['u']));
    $byName = [];
    foreach ($old as $i => $p) {
        if (!isset($byName[$p['n']]) || $filled($p) > $filled($old[$byName[$p['n']]])) $byName[$p['n']] = $i;
    }
    $new = []; $map = []; $used = [];
    foreach ($ids as $id) {
        $i = $byName[$id] ?? null;
        $new[] = ['n' => $id, 'u' => $i !== null ? $old[$i]['u'] : ['w' => '', 'f' => '', 'b' => ''], 'linked' => true];
        if ($i !== null) { $map[$i] = count($new) - 1; $used[$i] = true; }
    }
    foreach ($old as $i => $p) {
        if (isset($used[$i])) continue;
        if (in_array($p['n'], $ids, true) && $filled($p) === 0) continue; // порожній дублікат
        $new[] = ['n' => $p['n'], 'u' => $p['u'], 'linked' => false];
        $map[$i] = count($new) - 1;
    }
    $urg = [];
    foreach ($st['urg'] as $k => $v) {
        [$i, $t] = explode('|', $k);
        if (isset($map[(int)$i])) $urg[$map[(int)$i] . '|' . $t] = true;
    }
    $st['pos'] = $new;
    // Порожні словники мають лишатися об'єктами в JSON.
    $st['urg'] = $urg ?: new stdClass();
    $st['extra'] = $st['extra'] ?: new stdClass();
    return $st;
}

switch ($action) {
    case 'logout':
        logoutSession($sess);

    case 'register_device':
        registerDevice($sess);

    case 'change_password':
        requirePost();
        $cur = $b['current'] ?? ''; $new = $b['new'] ?? '';
        $hash = adminHash();
        if (!is_string($cur) || !is_string($new)) fail('Невірні дані');
        $curOk = $hash !== null ? password_verify($cur, $hash) : (ADMIN_INITIAL_PASSWORD !== '' && hash_equals(ADMIN_INITIAL_PASSWORD, $cur));
        if (!$curOk) fail('Поточний пароль невірний', 403);
        if (strlen($new) < 8 || strlen($new) > 200) fail('Новий пароль має бути від 8 символів');
        locked(function () use ($new, $sess) {
            writeJson('admin.json', ['hash' => password_hash($new, PASSWORD_DEFAULT), 'changed' => date('c')]);
            // Інші пристрої адміна виходять із системи, поточний залишається.
            revokeSessions(fn($h, $x) => ($x['role'] ?? '') === 'admin' && $h !== $sess['hash']);
        });
        out(['ok' => true]);

    case 'orders':
        out(listOrders('admin', null));

    case 'send_message':
        requirePost();
        out(['ok' => true, 'order' => addOrderMessage(requestOrderId(), 'admin', (string)($b['text'] ?? ''), null)]);

    case 'mark_read':
        requirePost();
        markOrderRead(requestOrderId(), 'admin', null);
        out(['ok' => true]);

    case 'print_sheet':
        out(['html' => printSheetHtml()]);

    case 'order_status':
        requirePost();
        $id = orderId();
        $status = $b['status'] ?? '';
        if (!in_array($status, ORDER_STATUSES, true)) fail('Невірний статус');
        [$before, $o] = updateOrder($id, function ($o) use ($status) { $o['status'] = $status; return $o; });
        if ($before['status'] !== $status) {
            defer(fn() => pushTo('client', $o['posId'], 'Замовлення від ' . fmtDate($o['date']), 'Статус: ' . STATUS_LABELS[$status],
                ['type' => 'status', 'orderId' => $id, 'status' => $status]));
        }
        out(['ok' => true]);

    case 'order_comment': // старі версії: коментар тепер іде в чат
        requirePost();
        $comment = trim((string)($b['comment'] ?? ''));
        if ($comment !== '') addOrderMessage(requestOrderId(), 'admin', $comment, null);
        out(['ok' => true]);

    case 'order_archive':
        requirePost();
        $id = orderId();
        $state = !empty($b['archive']);
        updateOrder($id, function ($o) use ($state) { $o['archived'] = $state; return $o; });
        out(['ok' => true]);

    case 'order_checks':
        requirePost();
        $id = orderId();
        $checks = $b['checks'] ?? [];
        if (!is_array($checks)) fail('Невірні дані');
        updateOrder($id, function ($o) use ($checks) {
            $ids = array_column($o['items'] ?? [], 'productId');
            $o['checks'] = array_values(array_unique(array_filter($checks, fn($c) => is_string($c) && in_array($c, $ids, true))));
            return $o;
        });
        out(['ok' => true]);

    case 'products':
        if ($method === 'GET') out(['products' => array_values(getProducts())]);
        requirePost();
        $f = productFields();
        $id = 'prod_' . bin2hex(random_bytes(6));
        $p = locked(function () use ($id, $f) {
            $products = getProducts();
            $products[$id] = ['id' => $id] + $f;
            writeJson('products.json', $products);
            return $products[$id];
        });
        out(['ok' => true, 'product' => $p]);

    case 'edit_product':
        requirePost();
        $id = productId();
        $f = productFields();
        $p = locked(function () use ($id, $f) {
            $products = getProducts();
            if (!isset($products[$id])) fail('Продукт не знайдено', 404);
            $products[$id] = ['id' => $id] + $f;
            writeJson('products.json', $products);
            return $products[$id];
        });
        out(['ok' => true, 'product' => $p]);

    case 'toggle_product_status':
        requirePost();
        $id = productId();
        $active = locked(function () use ($id) {
            $products = getProducts();
            if (!isset($products[$id])) fail('Продукт не знайдено', 404);
            $products[$id]['active'] = !(($products[$id]['active'] ?? true) !== false);
            writeJson('products.json', $products);
            return $products[$id]['active'];
        });
        out(['ok' => true, 'active' => $active]);

    case 'delete_product':
        requirePost();
        $id = productId();
        locked(function () use ($id) {
            $products = getProducts();
            unset($products[$id]);
            writeJson('products.json', $products);
        });
        out(['ok' => true]);

    case 'pins':
        if ($method === 'GET') out(['pins' => getPins()]);
        requirePost();
        $pin = $b['pin'] ?? '';
        $pid = text($b['id'] ?? null, 40);
        if (!is_string($pin) || !preg_match('/^\d{6}$/', $pin)) fail('Пін-код має складатися з 6 цифр');
        if ($pid === null) fail('Вкажіть назву позиції (до 40 символів)');
        locked(function () use ($pin, $pid) {
            $pins = getPins();
            foreach ($pins as $p) {
                if ($p['pin'] === $pin) fail('Такий пін вже є');
                if ($p['id'] === $pid) fail('Така позиція вже є');
            }
            $pins[] = ['pin' => $pin, 'id' => $pid];
            writeJson('pins.json', $pins);
        });
        out(['ok' => true]);

    case 'delete_pin':
        requirePost();
        $pin = $b['pin'] ?? '';
        if (!is_string($pin) || $pin === '') fail('Немає пін-коду');
        locked(function () use ($pin) {
            $pins = getPins();
            $removed = array_filter($pins, fn($p) => $p['pin'] === $pin);
            writeJson('pins.json', array_values(array_filter($pins, fn($p) => $p['pin'] !== $pin)));
            // Усі, хто увійшов цим пін-кодом, виходять із системи.
            $ids = array_column($removed, 'id');
            if ($ids) revokeSessions(fn($h, $x) => ($x['role'] ?? '') === 'client' && in_array($x['posId'] ?? null, $ids, true));
        });
        out(['ok' => true]);

    case 'calendar_get':
        $c = readJson('calendar.json');
        $st = is_array($c['state'] ?? null) ? $c['state'] : ['pos' => []];
        out(['state' => syncCalendar(calendarState($st)), 'version' => (int)($c['version'] ?? 0)]);

    case 'calendar_save':
        requirePost();
        $state = syncCalendar(calendarState($b['state'] ?? null));
        $version = (int)($b['version'] ?? -1);
        $res = locked(function () use ($state, $version) {
            $c = readJson('calendar.json');
            $cur = (int)($c['version'] ?? 0);
            if ($cur !== $version) {
                $st = is_array($c['state'] ?? null) ? $c['state'] : ['pos' => []];
                return ['conflict' => true, 'state' => syncCalendar(calendarState($st)), 'version' => $cur];
            }
            writeJson('calendar.json', ['state' => $state, 'version' => $cur + 1, 'updated' => date('c')]);
            return ['ok' => true, 'version' => $cur + 1, 'state' => $state];
        });
        if (!empty($res['conflict'])) out(['error' => 'Графік змінив інший адмін', 'state' => $res['state'], 'version' => $res['version']], 409);
        out($res);

    case 'diagnostics':
        $sa = fcmServiceAccount();
        $devices = readJson('devices.json');
        $sessions = pruneSessions(readJson('sessions.json'));
        $count = ['admin' => 0, 'client' => 0];
        foreach ($devices as $d) if (isset($sessions[$d['sess'] ?? ''])) $count[$d['role'] ?? 'client'] = ($count[$d['role'] ?? 'client'] ?? 0) + 1;
        out([
            'php' => PHP_VERSION,
            'dataWritable' => is_writable(dataDir()),
            'https' => function_exists('curl_init') ? 'curl' : (ini_get('allow_url_fopen') ? 'allow_url_fopen' : 'немає'),
            'openssl' => function_exists('openssl_sign'),
            'push' => $sa ? 'налаштовано (проєкт ' . $sa['project_id'] . ')' : 'не налаштовано',
            'bot' => ($t = (int)(readJson('bot_seen.json')['at'] ?? 0)) ? date('d.m H:i', $t) : null,
            'botOk' => $t > time() - 180,
            'waQueue' => count(readJson('wa_outbox.json')),
            'devices' => $count,
        ]);

    case 'push_test':
        requirePost();
        [$sent, $failed, $err] = pushTo('admin', null, 'Перевірка сповіщень', 'Якщо ви це бачите, сповіщення працюють', ['type' => 'test']);
        out(['sent' => $sent, 'failed' => $failed, 'error' => $sent ? null : $err]);

    default:
        fail('Невідома дія', 404);
}
