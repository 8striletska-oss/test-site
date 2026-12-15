<?php
// API для WhatsApp-бота на комп'ютері. Доступ лише з ключем BOT_KEY (заголовок X-Bot-Key).
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/wa.php';

$key = $_SERVER['HTTP_X_BOT_KEY'] ?? '';
if (!defined('BOT_KEY') || strlen(BOT_KEY) < 24 || !is_string($key) || !hash_equals(BOT_KEY, $key)) {
    if ($w = lockoutSeconds('bot')) failTooMany($w);
    recordFail('bot');
    fail('Невірний ключ бота', 401);
}
// Відмітка «бот на зв'язку» для адмінки (не частіше разу на хвилину).
$seen = readJson('bot_seen.json');
if (($seen['at'] ?? 0) < time() - 60) locked(fn() => writeJson('bot_seen.json', ['at' => time()]));

$action = $_GET['action'] ?? '';
$b = body();

switch ($action) {
    case 'login':
        // Бот отримав «ВХІД КОД» з номера з білого списку і передає, хто це і що йому можна.
        requirePost();
        $code = strtoupper(trim((string)($b['code'] ?? '')));
        $phone = normPhone($b['phone'] ?? '');
        $name = text($b['name'] ?? '', 60, true) ?? '';
        $admin = !empty($b['admin']);
        $pos = text($b['pos'] ?? '', 40, true) ?? '';
        if (!preg_match('/^[A-Z0-9]{6}$/', $code) || strlen($phone) < 9) fail('Невірні дані');
        if (!$admin && ($pos === '' || !posExists($pos))) {
            out(['ok' => false, 'error' => $pos === '' ? 'Для цього номера не вказано позицію' : "Позиції «{$pos}» немає в Постачанні"]);
        }
        $res = locked(function () use ($code, $phone, $name, $admin, $pos) {
            $l = waPruneLogins(readJson('wa_logins.json'));
            $r = $l[$code] ?? null;
            if (!$r || $r['created'] < time() - WA_LOGIN_TTL) return ['ok' => false, 'error' => 'Код не знайдено або він застарів. Почніть вхід у застосунку ще раз.'];
            if ($r['status'] !== 'pending') return ['ok' => false, 'error' => 'Цей код уже використано'];
            $l[$code] = array_merge($r, ['status' => 'approved', 'role' => $admin ? 'admin' : 'client',
                'posId' => $admin ? null : $pos, 'phone' => $phone, 'name' => $name]);
            writeJson('wa_logins.json', $l);
            return ['ok' => true, 'role' => $admin ? 'admin' : 'client', 'posId' => $admin ? null : $pos, 'device' => $r['device']];
        });
        out($res);

    case 'outbox':
        $now = time();
        $q = array_values(array_filter(readJson('wa_outbox.json'), fn($m) => ($m['at'] ?? 0) > $now - WA_OUTBOX_TTL));
        out(['messages' => array_map(fn($m) => ['id' => $m['id'], 'phone' => (string)$m['phone'], 'text' => $m['text']], array_slice($q, 0, 20))]);

    case 'sent':
        requirePost();
        $ids = array_filter((array)($b['ids'] ?? []), 'is_string');
        locked(function () use ($ids) {
            $q = readJson('wa_outbox.json');
            writeJson('wa_outbox.json', array_values(array_filter($q, fn($m) => !in_array($m['id'], $ids, true))));
        });
        out(['ok' => true]);

    default:
        fail('Невідома дія', 404);
}
