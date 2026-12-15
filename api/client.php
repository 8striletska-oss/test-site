<?php
// API для позицій: вхід за PIN, продукти, замовлення.
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/push.php';
require __DIR__ . '/orders.php';
require __DIR__ . '/wa.php';

$action = $_GET['action'] ?? '';

if ($action === 'wa_start') waStart();
if ($action === 'wa_status') waStatus();

if ($action === 'login') {
    requirePost();
    if (!PIN_LOGIN) fail('Вхід за PIN вимкнено. Увійдіть через WhatsApp', 403);
    if ($w = lockoutSeconds('pin')) failTooMany($w);
    $pin = body()['pin'] ?? '';
    $posId = null;
    if (is_string($pin) && preg_match('/^\d{6}$/', $pin)) {
        foreach (getPins() as $p) {
            if (hash_equals((string)($p['pin'] ?? ''), $pin)) { $posId = (string)$p['id']; break; }
        }
    }
    if ($posId === null) {
        recordFail('pin');
        fail('Невірний пін-код', 401);
    }
    out(['posId' => $posId, 'token' => newSession('client', $posId)]);
}

$sess = requireSession('client');
$posId = (string)$sess['posId'];

switch ($action) {
    case 'me':
        out(['posId' => $posId, 'phone' => $sess['phone'] ?? '', 'name' => $sess['name'] ?? '']);

    case 'logout':
        logoutSession($sess);

    case 'register_device':
        registerDevice($sess);

    case 'products':
        $list = [];
        foreach (getProducts() as $p) {
            if (($p['active'] ?? true) === false) continue;
            $list[] = ['id' => $p['id'], 'name' => $p['name'], 'unit' => $p['unit'], 'color' => $p['color'] ?? 'none',
                'kind' => $p['kind'] ?? 'product', 'description' => $p['description'] ?? ''];
        }
        out(['products' => $list]);

    case 'order':
        requirePost();
        $raw = body()['items'] ?? null;
        if (!is_array($raw) || !$raw || count($raw) > 200) fail('Невірні дані замовлення');
        $products = getProducts();
        $items = [];
        foreach ($raw as $it) {
            $pid = is_array($it) ? ($it['productId'] ?? null) : null;
            $qty = is_array($it) ? ($it['qty'] ?? null) : null;
            if (!is_string($pid) || !isset($products[$pid]) || ($products[$pid]['active'] ?? true) === false) {
                fail('Продукт більше недоступний, оновіть список');
            }
            if (!is_int($qty) || $qty < 1 || $qty > 9999) fail('Невірна кількість');
            if (isset($items[$pid])) fail('Продукт повторюється в замовленні');
            // Назву й одиницю беремо з довідника, а не з того, що прислав телефон.
            $items[$pid] = ['productId' => $pid, 'qty' => $qty, 'name' => $products[$pid]['name'], 'unit' => $products[$pid]['unit']];
            if (($products[$pid]['description'] ?? '') !== '') $items[$pid]['desc'] = $products[$pid]['description'];
        }
        $id = 'ord_' . bin2hex(random_bytes(8));
        locked(function () use ($id, $posId, $items, $sess) {
            $orders = getOrders();
            $orders[$id] = [
                'id' => $id, 'posId' => $posId, 'items' => array_values($items),
                'status' => 'preparing', 'date' => date('Y-m-d H:i:s'),
                'by' => ['name' => $sess['name'] ?? '', 'phone' => $sess['phone'] ?? ''],
                'checks' => [], 'comment' => '', 'archived' => false, 'messages' => [], 'readAdmin' => 0, 'readClient' => 0,
            ];
            writeJson('orders.json', $orders);
        });
        $n = count($items);
        defer(fn() => pushTo('admin', null, 'Нове замовлення', "$posId: $n " . ($n % 10 === 1 && $n % 100 !== 11 ? 'позиція' : ($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 12 || $n % 100 > 14) ? 'позиції' : 'позицій')),
            ['type' => 'order', 'orderId' => $id]));
        out(['ok' => true, 'orderId' => $id]);

    case 'my_orders':
        out(listOrders('client', $posId));

    case 'send_message':
        requirePost();
        out(['ok' => true, 'order' => addOrderMessage(requestOrderId(), 'client', (string)(body()['text'] ?? ''), $posId)]);

    case 'mark_read':
        requirePost();
        markOrderRead(requestOrderId(), 'client', $posId);
        out(['ok' => true]);

    default:
        fail('Невідома дія', 404);
}
