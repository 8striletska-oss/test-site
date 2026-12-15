<?php
// Замовлення: чат, непрочитані повідомлення, аркуш для друку.
declare(strict_types=1);

const MSG_MAX_LEN = 500;
const MSG_LIMIT   = 300; // повідомлень в одному замовленні

/** Повідомлення замовлення. Старий «коментар для клієнта» показується як перше повідомлення адміна. */
function orderMessages(array $o): array {
    $msgs = is_array($o['messages'] ?? null) ? $o['messages'] : [];
    if (!$msgs && ($o['comment'] ?? '') !== '') {
        $msgs = [['from' => 'admin', 'text' => (string)$o['comment'], 'at' => (string)($o['date'] ?? ''), 'legacy' => true]];
    }
    return $msgs;
}

/** Замовлення для відповіді: з повідомленнями і кількістю непрочитаних для $role ('admin' або 'client'). */
function orderView(array $o, string $role): array {
    $msgs = orderMessages($o);
    $read = (int)($o[$role === 'admin' ? 'readAdmin' : 'readClient'] ?? 0);
    $other = $role === 'admin' ? 'client' : 'admin';
    $unread = 0;
    foreach ($msgs as $i => $m) {
        if ($i >= $read && ($m['from'] ?? '') === $other && empty($m['legacy'])) $unread++;
    }
    $o['messages'] = array_map(fn($m) => ['from' => $m['from'] ?? '', 'text' => $m['text'] ?? '', 'at' => $m['at'] ?? '', 'name' => $m['name'] ?? ''], $msgs);
    $o['unread'] = $unread;
    unset($o['readAdmin'], $o['readClient']);
    return $o;
}

function listOrders(string $role, ?string $posId): array {
    $active = []; $archived = [];
    foreach (getOrders() as $o) {
        if ($posId !== null && ($o['posId'] ?? null) !== $posId) continue;
        $v = orderView($o, $role);
        if (!empty($o['archived'])) $archived[] = $v; else $active[] = $v;
    }
    usort($active, fn($a, $b) => strcmp($b['date'], $a['date']));
    usort($archived, fn($a, $b) => strcmp($b['date'], $a['date']));
    return ['orders' => $active, 'archived' => $archived];
}

function requestOrderId(): string {
    $id = body()['id'] ?? '';
    if (!is_string($id) || !preg_match('/^ord_[A-Za-z0-9._]{1,40}$/', $id)) fail('Невірний id замовлення');
    return $id;
}

/** Додати повідомлення. $posId — для клієнта: замовлення має належати його позиції. Повертає замовлення для відповіді. */
function addOrderMessage(string $id, string $from, string $text, ?string $posId): array {
    $text = text($text, MSG_MAX_LEN);
    if ($text === null) fail('Повідомлення від 1 до ' . MSG_MAX_LEN . ' символів');
    $o = locked(function () use ($id, $from, $text, $posId) {
        $orders = getOrders();
        $o = $orders[$id] ?? null;
        if (!$o || ($posId !== null && ($o['posId'] ?? null) !== $posId)) fail('Замовлення не знайдено', 404);
        $msgs = orderMessages($o);
        $hadLegacy = !empty($msgs[0]['legacy']);
        foreach ($msgs as &$m) unset($m['legacy']); // старий коментар стає звичайним повідомленням
        unset($m);
        if (count($msgs) >= MSG_LIMIT) fail('Забагато повідомлень у цьому замовленні');
        $msgs[] = ['from' => $from, 'text' => $text, 'at' => date('Y-m-d H:i:s'), 'name' => $GLOBALS['sess']['name'] ?? ''];
        $o['messages'] = $msgs;
        // Той, хто пише, прочитав усе. Старий коментар вважається прочитаним обома.
        $o[$from === 'admin' ? 'readAdmin' : 'readClient'] = count($msgs);
        $legacyRead = $hadLegacy ? 1 : 0;
        $o['readClient'] = max((int)($o['readClient'] ?? 0), $legacyRead);
        $o['readAdmin'] = max((int)($o['readAdmin'] ?? 0), $legacyRead);
        if ($from === 'admin') $o['comment'] = $text; // для старих версій застосунку
        $orders[$id] = $o;
        writeJson('orders.json', $orders);
        return $o;
    });
    $title = $from === 'admin'
        ? 'Повідомлення до замовлення від ' . fmtDate($o['date'])
        : $o['posId'] . ': повідомлення';
    $short = preg_match('/^(.{180}).+$/us', $text, $mm) ? $mm[1] . '…' : $text;
    defer(fn() => pushTo($from === 'admin' ? 'client' : 'admin', $from === 'admin' ? $o['posId'] : null, $title, $short,
        ['type' => 'message', 'orderId' => $id]));
    return orderView($o, $from === 'admin' ? 'admin' : 'client');
}

function markOrderRead(string $id, string $role, ?string $posId): void {
    locked(function () use ($id, $role, $posId) {
        $orders = getOrders();
        $o = $orders[$id] ?? null;
        if (!$o || ($posId !== null && ($o['posId'] ?? null) !== $posId)) fail('Замовлення не знайдено', 404);
        $key = $role === 'admin' ? 'readAdmin' : 'readClient';
        $n = count(is_array($o['messages'] ?? null) ? $o['messages'] : []);
        if ((int)($o[$key] ?? 0) === $n) return;
        $orders[$id][$key] = $n;
        writeJson('orders.json', $orders);
    });
}

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/** Аркуш для друку: усі неархівні замовлення в статусі «Готується», по позиціях. */
function printSheetHtml(): string {
    $byPos = [];
    foreach (getOrders() as $o) {
        if (!empty($o['archived']) || ($o['status'] ?? '') !== 'preparing') continue;
        $byPos[$o['posId']][] = $o;
    }
    ksort($byPos, SORT_STRING);
    $totals = [];
    $count = 0;
    $blocks = '';
    foreach ($byPos as $pos => $orders) {
        usort($orders, fn($a, $b) => strcmp($a['date'], $b['date']));
        $inner = '';
        foreach ($orders as $o) {
            $count++;
            $rows = '';
            foreach ($o['items'] ?? [] as $it) {
                $desc = ($it['desc'] ?? '') !== '' ? '<span class="desc">' . h($it['desc']) . '</span>' : '';
                $rows .= '<div class="row"><span class="box"></span><span class="name">' . h($it['name']) . $desc . '</span>'
                    . '<span class="qty">' . h($it['qty']) . ' ' . h($it['unit']) . '</span></div>';
                $k = ($it['name'] ?? '') . "\x1F" . ($it['unit'] ?? '');
                $totals[$k] = ($totals[$k] ?? 0) + (int)($it['qty'] ?? 0);
            }
            $notes = '';
            foreach (orderMessages($o) as $m) {
                if (($m['from'] ?? '') === 'client') $notes .= '<div class="note">💬 ' . h($m['text']) . '</div>';
            }
            $inner .= '<div class="order"><div class="date">Замовлення від ' . h(fmtDate($o['date'])) . '</div>' . $rows . $notes . '</div>';
        }
        $blocks .= '<section class="pos"><h2><span>' . h($pos) . '</span><span class="given"><span class="box"></span> Видано</span></h2>' . $inner . '</section>';
    }
    ksort($totals, SORT_STRING);
    $sum = '';
    foreach ($totals as $k => $q) {
        [$name, $unit] = explode("\x1F", $k);
        $sum .= '<tr><td><span class="box"></span></td><td>' . h($name) . '</td><td class="qty">' . h($q) . ' ' . h($unit) . '</td></tr>';
    }
    $body = $blocks === ''
        ? '<p class="empty">Немає замовлень у статусі «Готується».</p>'
        : $blocks . '<section class="sum"><h2>Разом по продуктах</h2><table>' . $sum . '</table></section>';

    return '<!DOCTYPE html><html lang="uk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Замовлення до видачі ' . h(date('d.m.Y')) . '</title><style>'
        . '@page{size:A4;margin:12mm}*{box-sizing:border-box}'
        . 'body{margin:0;padding:16px;font:13px/1.4 -apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:#111;background:#fff}'
        . 'header{display:flex;justify-content:space-between;align-items:flex-end;border-bottom:3px solid #111;padding-bottom:8px;margin-bottom:14px}'
        . 'h1{font-size:21px;margin:0}.meta{color:#555;font-size:12px}'
        . '.toolbar{margin-bottom:14px}.toolbar button{font:600 15px sans-serif;padding:10px 18px;border-radius:8px;border:0;background:#e6a817;cursor:pointer}'
        . '.pos{border:2px solid #111;border-radius:8px;padding:10px 14px;margin-bottom:12px;break-inside:avoid;page-break-inside:avoid}'
        . '.pos h2{display:flex;justify-content:space-between;align-items:center;font-size:18px;margin:0 0 4px;letter-spacing:.5px}'
        . '.given{display:flex;align-items:center;gap:6px;font-size:13px;font-weight:600}'
        . '.date{font-size:11px;color:#555;text-transform:uppercase;letter-spacing:.6px;margin:8px 0 2px}'
        . '.row{display:flex;align-items:flex-start;gap:10px;padding:5px 0;border-bottom:1px dotted #bbb}.row:last-child{border-bottom:0}'
        . '.box{display:inline-block;width:15px;height:15px;border:1.6px solid #111;border-radius:3px;flex:none;margin-top:1px}'
        . '.name{flex:1}.desc{display:block;color:#555;font-size:11px}.qty{font-weight:700;white-space:nowrap}'
        . '.note{margin-top:4px;padding:4px 8px;background:#f3f3f3;border-radius:4px;font-size:12px}'
        . '.sum{break-inside:avoid;page-break-inside:avoid;margin-top:18px}.sum h2{font-size:16px;margin:0 0 6px}'
        . 'table{width:100%;border-collapse:collapse}td{padding:5px 6px;border-bottom:1px dotted #bbb}td:first-child{width:26px}td.qty{text-align:right}'
        . '.empty{font-size:16px;color:#555;padding:30px 0;text-align:center}'
        . '@media print{.toolbar{display:none}body{padding:0}}'
        . '</style></head><body>'
        . '<div class="toolbar"><button onclick="window.print()">🖨 Друкувати</button></div>'
        . '<header><h1>Замовлення до видачі</h1><div class="meta">' . h(date('d.m.Y H:i')) . ' · позицій: ' . count($byPos) . ' · замовлень: ' . $count . '</div></header>'
        . $body . '</body></html>';
}
