<?php
// Вхід через WhatsApp і черга повідомлень для WhatsApp-бота.
declare(strict_types=1);

const WA_LOGIN_TTL  = 300;   // код входу діє 5 хвилин
const WA_OUTBOX_TTL = 3600;  // повідомлення старші за годину бот уже не надсилає
const WA_OUTBOX_MAX = 500;
const WA_CODE_CHARS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // без 0/O, 1/I/L

function normPhone($p): string {
    $d = preg_replace('/\D/', '', (string)$p) ?? '';
    if (strlen($d) === 10 && $d[0] === '0') $d = '38' . $d;   // 0671234567 -> 380671234567
    return $d;
}

function botNumber(): string { return normPhone(defined('BOT_NUMBER') ? BOT_NUMBER : ''); }

/** Прибрати застарілі запити входу. Викликати всередині locked(). */
function waPruneLogins(array $l): array {
    $now = time();
    foreach ($l as $code => $r) if (($r['created'] ?? 0) < $now - WA_LOGIN_TTL - 60) unset($l[$code]);
    return $l;
}

/** Застосунок або сайт починає вхід: отримує одноразовий код і номер бота. */
function waStart(): void {
    requirePost();
    if (botNumber() === '') fail('Вхід через WhatsApp не налаштовано: немає BOT_NUMBER у api/config.php', 500);
    // Мобільні оператори дають одну адресу багатьом людям, тож ліміт тут м'якший, ніж для PIN.
    if ($w = lockoutSeconds('wa', 30, 300)) failTooMany($w);
    recordFail('wa'); // рахуємо кожен запит, щоб ніхто не засипав сервер кодами
    $device = text(body()['device'] ?? '', 60, true) ?? '';
    $id = bin2hex(random_bytes(16));
    $code = locked(function () use ($id, $device) {
        $l = waPruneLogins(readJson('wa_logins.json'));
        do {
            $code = '';
            for ($i = 0; $i < 6; $i++) $code .= WA_CODE_CHARS[random_int(0, strlen(WA_CODE_CHARS) - 1)];
        } while (isset($l[$code]));
        $l[$code] = ['req' => hash('sha256', $id), 'created' => time(), 'status' => 'pending', 'device' => $device];
        writeJson('wa_logins.json', $l);
        return $code;
    });
    out(['requestId' => $id, 'code' => $code, 'bot' => botNumber(), 'text' => 'ВХІД ' . $code, 'expiresIn' => WA_LOGIN_TTL]);
}

/** Застосунок питає, чи підтвердив бот вхід. Після підтвердження отримує токен (один раз). */
function waStatus(): void {
    requirePost();
    $id = body()['requestId'] ?? '';
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/', $id)) fail('Невірний запит');
    $h = hash('sha256', $id);
    $res = locked(function () use ($h) {
        $l = waPruneLogins(readJson('wa_logins.json'));
        foreach ($l as $code => $r) {
            if (!hash_equals($r['req'], $h)) continue;
            if ($r['created'] < time() - WA_LOGIN_TTL && $r['status'] === 'pending') {
                unset($l[$code]); writeJson('wa_logins.json', $l);
                return ['status' => 'expired'];
            }
            if ($r['status'] === 'approved') {
                unset($l[$code]); writeJson('wa_logins.json', $l);
                return ['status' => 'approved', 'r' => $r];
            }
            return ['status' => 'pending'];
        }
        return ['status' => 'expired'];
    });
    if ($res['status'] !== 'approved') out(['status' => $res['status']]);
    $r = $res['r'];
    $token = newSession($r['role'], $r['posId'], $r['phone'], $r['name']);
    out(['status' => 'approved', 'token' => $token, 'role' => $r['role'], 'posId' => $r['posId'] ?? '', 'phone' => $r['phone'], 'name' => $r['name']]);
}

/** Номери, яким треба написати: усі, хто увійшов через WhatsApp з цією роллю (і для позиції — з цієї позиції). */
function waPhonesFor(string $role, ?string $posId): array {
    $phones = [];
    foreach (pruneSessions(readJson('sessions.json')) as $s) {
        if (($s['role'] ?? '') !== $role || empty($s['phone'])) continue;
        if ($role === 'client' && ($s['posId'] ?? null) !== $posId) continue;
        $phones[$s['phone']] = true;
    }
    return array_map('strval', array_keys($phones)); // числові ключі PHP перетворює на int
}

/** Поставити повідомлення в чергу для бота. $link — посилання, що відкриває потрібний екран застосунку. */
function waNotify(string $role, ?string $posId, string $text, ?string $link = null): void {
    $phones = waPhonesFor($role, $posId);
    if (!$phones) return;
    $msg = $text . ($link ? "\n" . $link : '');
    locked(function () use ($phones, $msg) {
        $now = time();
        $q = array_values(array_filter(readJson('wa_outbox.json'), fn($m) => ($m['at'] ?? 0) > $now - WA_OUTBOX_TTL));
        foreach ($phones as $p) $q[] = ['id' => bin2hex(random_bytes(6)), 'phone' => (string)$p, 'text' => $msg, 'at' => $now];
        writeJson('wa_outbox.json', array_slice($q, -WA_OUTBOX_MAX));
    });
}

/** Посилання на екран застосунку. Без застосунку відкриється сайт. */
function appLink(array $params): ?string {
    $base = siteBase();
    return $base === null ? null : $base . '/app/?' . http_build_query($params);
}
