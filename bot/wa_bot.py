"""
WhatsApp-бот на вашому власному номері (без сторонніх сервісів):
  1) пошук у таблиці Excel — для довірених номерів (як і раніше);
  2) вхід у застосунок 8СР / сайт через WhatsApp — для номерів з білого списку;
  3) надсилає повідомлення від сервера (статуси замовлень, чат) з посиланнями в застосунок.

Налаштування — у файлі bot_config.json поруч зі скриптом (зразок: bot_config.example.json).
Номери телефонів і ключ бота лежать тільки там, а не в коді.

Встановлення:
    pip install neonize openpyxl

Запуск:
    python wa_excel_bot.py
Перший раз у консолі з'явиться QR-код: WhatsApp на телефоні ->
Пов'язані пристрої -> Прив'язати пристрій -> скануєте.
Сесія зберігається в wa_session.sqlite3, далі QR не потрібен.

Вхід у застосунок:
    застосунок відкриває WhatsApp з готовим повідомленням "ВХІД ABC123" ->
    бот перевіряє номер за білим списком (users у bot_config.json) і підтверджує вхід на сервері.

Таблиця (пишете з довіреного номера на приймаючий):
    "Кожан"        -> пошук за частиною ПІБ (без урахування регістру)
    "Їжак"         -> пошук за позивним
    "3215110617"   -> пошук за ІПН або номером телефону
    "#5"           -> рядок із № з/п = 5
    "ДН"           -> дні народження в поточному місяці
    "ДН 12"        -> дні народження в 12-му місяці
    "ПОЗ"          -> хто сьогодні на яких позиціях (за графіком)
    "АДОЛЬФ"       -> хто сьогодні на ВП «АДОЛЬФ» з під-статусом
                      ("САРМАТ" -> обидва САРМАТ 1 і 2; можна "ПОЗ АДОЛЬФ")
    Бот відповідає всім рядком у форматі "Заголовок: значення".
    Якщо збігів більше за MAX_FULL — повертає короткий список.
"""

import datetime as dt
import json
import os
import random
import re
import sys
import threading
import time
import urllib.error
import urllib.request

from neonize.client import NewClient
from neonize.events import MessageEv, ConnectedEv, event
from neonize.utils import build_jid
from openpyxl import load_workbook

BASE_DIR = os.path.dirname(os.path.abspath(__file__))

# Запуск через pythonw (без вікна): консолі немає, тож пишемо все в лог.
if sys.stdout is None or sys.stderr is None:
    _log = open(os.path.join(BASE_DIR, "wa_bot.log"), "a",
                encoding="utf-8", buffering=1)
    sys.stdout = sys.stderr = _log
    print(f"\n===== старт {dt.datetime.now():%d.%m.%Y %H:%M:%S} =====")

# ---------------- НАЛАШТУВАННЯ ----------------
EXCEL_PATH = os.path.join(BASE_DIR, "ГРАФІК ОС.xlsm")
SHEET_NAME = "ОС"
HEADER_ROWS = (1, 2)     # двоповерхова шапка: "УБД" -> "Серія/Номер/..."
FIRST_DATA_ROW = 4       # рядок 3 — це нумерація колонок, пропускаємо
COL_NUM = 1              # № з/п
COL_NAME = 4             # Прізвище, ім'я по батькові
COL_IPN = 6              # ІПН
COL_BIRTH = 7            # Дата народження
COL_CALLSIGN = 10        # Позивний
COL_PHONE = 20           # Номер телефону
STATUS_HEADER = "статус"  # стовпець "Статус В\С" на ОС — значення береться з графіка
NO_STATUS = "ПТД"        # якщо в графіку на сьогодні порожньо
# Аркуші графіка (жовтень, листопад, ...): дати в рядку 1 з колонки G,
# люди парами рядків з 4-го: мітка в першому рядку, підпункт — у другому.
M_FIRST_DAY_COL = 7      # G
M_FIRST_ROW = 4
M_COL_SH_RANK = 2        # B — скорочене звання
M_COL_CALLSIGN = 5       # E
M_COL_PIB = 6            # F
DOV_SHEET = "Довідник"   # рядок 1 — тип мітки, рядок 4 — сама мітка
POS_TYPE = "#ПОЗИЦІЇ#"
M_COL_IPN = 38           # AL (прихований)
MAX_FULL = 3            # скільки знайдених рядків віддавати повністю
# ----------------------------------------------

# Номери, ключ і адреса сервера — у bot_config.json (не в коді й не в репозиторії).
CONFIG_PATH = os.path.join(BASE_DIR, "bot_config.json")
with open(CONFIG_PATH, encoding="utf-8") as _f:
    CFG = json.load(_f)


def _digits(s):
    return re.sub(r"\D", "", str(s))


# Довірені номери для таблиці (без "+"); можна додати LID (див. DEBUG).
ALLOWED = {_digits(x) for x in CFG.get("excel_allowed", [])}
# Білий список для входу в застосунок: номер -> {"name", "pos" або "admin": true, "lid"}.
USERS = {_digits(k): v for k, v in CFG.get("users", {}).items()}
# LID (внутрішній id WhatsApp) -> номер, якщо вказаний у users.
LID_TO_PHONE = {_digits(v["lid"]): k for k, v in USERS.items() if v.get("lid")}
API_URL = CFG.get("api_url", "").rstrip("/")          # https://8sr.info/test/api/bot.php
BOT_KEY = CFG.get("bot_key", "")
SITE_URL = API_URL.rsplit("/api/", 1)[0] if "/api/" in API_URL else ""
POLL_SECONDS = max(3, int(CFG.get("poll_seconds", 5)))
DEBUG = bool(CFG.get("debug", True))  # друкує в консоль, хто пише

client = NewClient(os.path.join(BASE_DIR, "wa_session.sqlite3"))


def load_rows():
    # read_only + data_only: швидко і беремо значення, а не формули.
    # Файл читається щоразу заново, тож правки в Excel одразу видно
    # (головне — зберегти файл).
    wb = load_workbook(EXCEL_PATH, read_only=True, data_only=True)
    ws = wb[SHEET_NAME]
    top, sub = (list(r) for r in ws.iter_rows(
        min_row=HEADER_ROWS[0], max_row=HEADER_ROWS[1], values_only=True))
    data = [r for r in ws.iter_rows(min_row=FIRST_DATA_ROW, values_only=True)
            if any(v not in (None, "") for v in r)]
    today_status = load_today_status(wb)
    if today_status is not None:
        today_status["positions"] = load_positions(wb)
    wb.close()

    # Склеюємо шапку: об'єднані комірки протягуємо вправо ("УБД"),
    # а підзаголовок додаємо, якщо він є ("УБД — Номер").
    header, last = [], ""
    for i in range(max(len(top), len(sub))):
        t = top[i] if i < len(top) else None
        s = sub[i] if i < len(sub) else None
        if t:
            last = str(t).strip()
        name = last if (t or s) else f"Колонка {i + 1}"
        if s and str(s).strip().lower() != name.lower():
            name = f"{name} — {str(s).strip()}" if name else str(s).strip()
        header.append(name)
    return header, data, today_status


def norm_ipn(v):
    return re.sub(r"\s", "", val(v)) if v not in (None, "") else ""


def norm_text(v):
    if v is None:
        return ""
    s = str(v).replace("\xa0", " ").replace("’", "'").replace("\n", " ")
    return " ".join(s.split()).lower()


def status_text(label, sub):
    if label and sub and label.lower() not in sub.lower():
        return f"{label} ({sub})"     # КСП «ДНІСТЕР» (чергування)
    if label and sub:
        return sub                    # ВІДПУСТКА ЧЕРГОВА, а не "ВГ (ВГ)"
    return label


def load_positions(wb):
    """Мітки типу #ПОЗИЦІЇ# з Довідника, у його порядку."""
    if DOV_SHEET not in wb.sheetnames:
        return []
    rows = list(wb[DOV_SHEET].iter_rows(min_row=1, max_row=4, values_only=True))
    if len(rows) < 4:
        return []
    return [val(lbl) for typ, lbl in zip(rows[0], rows[3])
            if typ and str(typ).strip() == POS_TYPE and lbl not in (None, "")]


def load_today_status(wb):
    """Статуси з графіка на сьогодні.
    Повертає None, якщо аркуша з сьогоднішньою датою немає, інакше dict:
      by_ipn: ІПН -> статус;  by_pib: ПІБ -> (ІПН рядка, статус);
      people: [(мітка, підпункт, ск. звання, ПІБ, позивний), ...]."""
    today = dt.date.today()
    for ws in wb.worksheets:
        if ws.title == SHEET_NAME:
            continue
        first = next(ws.iter_rows(min_row=1, max_row=1, values_only=True), ())
        if len(first) < M_FIRST_DAY_COL or as_date(first[M_FIRST_DAY_COL - 1]) is None:
            continue
        col = next((i + 1 for i, v in enumerate(first)
                    if i + 1 >= M_FIRST_DAY_COL and as_date(v) == today), None)
        if col is None:
            continue

        by_ipn, by_pib, people = {}, {}, []
        rows = list(ws.iter_rows(min_row=M_FIRST_ROW, values_only=True))
        for i in range(0, len(rows), 2):
            top = rows[i]
            bottom = rows[i + 1] if i + 1 < len(rows) else ()
            ipn = norm_ipn(cell(top, M_COL_IPN))
            pib = norm_text(cell(top, M_COL_PIB))
            if not ipn and not pib:
                continue
            label = val(cell(top, col) or "")
            sub = val(cell(bottom, col) or "")
            status = status_text(label, sub)
            if ipn:
                by_ipn.setdefault(ipn, status)
            if pib:
                by_pib.setdefault(pib, (ipn, status))
            people.append((label, sub, val(cell(top, M_COL_SH_RANK) or ""),
                           val(cell(top, M_COL_PIB) or ""),
                           val(cell(top, M_COL_CALLSIGN) or "")))
        return {"by_ipn": by_ipn, "by_pib": by_pib, "people": people}
    return None


def pos_key(s):
    """«ВП №3 «БАШТА»» -> "башта"; "Сармат 1" -> "сармат1"."""
    m = re.search(r"[«\"](.+?)[»\"]", s)
    return re.sub(r"[\s№]", "", (m[1] if m else s)).lower()


def match_positions(query, positions):
    """Позиції, яких стосується запит: точна назва або без номера
    в кінці ("САРМАТ" -> САРМАТ 1 і САРМАТ 2)."""
    q = re.sub(r"[\s№«»\"]", "", query).lower()
    if not q:
        return []
    exact = [p for p in positions if pos_key(p) == q or re.sub(r"[\s№«»\"]", "", p).lower() == q]
    if exact:
        return exact
    return [p for p in positions if re.sub(r"\d+$", "", pos_key(p)) == q]


def person_line(rank, pib, callsign, sub):
    parts = pib.split()
    name = parts[0] + (" " + "".join(p[0] + "." for p in parts[1:3]) if len(parts) > 1 else "")
    s = f"• {rank + ' ' if rank else ''}{name}"
    if callsign:
        s += f" «{callsign}»"
    return s + (f" — {sub}" if sub else "")


def positions_report(today_status, only=None):
    day = f"{dt.date.today():%d.%m.%Y}"
    if today_status is None:
        return f"Графіка на {day} немає."
    positions = only or today_status["positions"]
    blocks, empty = [], []
    for p in positions:
        lines = [person_line(rank, pib, cs, sub)
                 for label, sub, rank, pib, cs in today_status["people"] if label == p]
        if lines:
            blocks.append(f"*{p}* ({len(lines)})\n" + "\n".join(lines))
        else:
            empty.append(p)
    if only:
        text = "\n\n".join(blocks + [f"*{p}* — нікого" for p in empty])
        return f"📍 *На {day}*\n\n{text}"

    total = sum(1 for x in today_status["people"] if x[0] in positions)
    return f"📍 *Позиції на {day}* (на позиціях: {total})\n\n" + "\n\n".join(blocks)


def status_for(row, today_status):
    """Статус людини з графіка на сьогодні (як FindPersonRow у макросі:
    за ІПН, інакше за ПІБ, якщо в когось із двох ІПН немає)."""
    if today_status is None:
        return f"(графіка на {dt.date.today():%d.%m.%Y} немає)"
    by_ipn, by_pib = today_status["by_ipn"], today_status["by_pib"]
    ipn = norm_ipn(cell(row, COL_IPN))
    if ipn and ipn in by_ipn:
        return by_ipn[ipn] or NO_STATUS
    hit = by_pib.get(norm_text(cell(row, COL_NAME)))
    if hit and (not hit[0] or not ipn):
        return hit[1] or NO_STATUS
    return NO_STATUS


def with_graph_status(header, row, today_status):
    idx = next((i for i, h in enumerate(header)
                if h.lower().startswith(STATUS_HEADER)), None)
    if idx is None:
        return row
    row = list(row) + [None] * max(0, idx + 1 - len(row))
    row[idx] = status_for(row, today_status)
    return row


def val(v):
    if isinstance(v, dt.datetime):
        return v.strftime("%d.%m.%Y")
    if isinstance(v, float) and v.is_integer():
        return str(int(v))
    return str(v).strip()


def cell(row, col):
    return row[col - 1] if len(row) >= col and row[col - 1] is not None else None


def digits(v):
    return re.sub(r"\D", "", val(v)) if v is not None else ""


def fmt(header, row):
    lines = []
    for h, v in zip(header, row):
        if v is None or v == "":
            continue
        lines.append(f"*{h}*: {val(v)}")
    return "\n".join(lines) or "(рядок порожній)"


def short(row):
    return f"#{val(cell(row, COL_NUM) or '?')} {val(cell(row, COL_NAME) or '')}"


MONTHS = ["січень", "лютий", "березень", "квітень", "травень", "червень",
          "липень", "серпень", "вересень", "жовтень", "листопад", "грудень"]


def as_date(v):
    if isinstance(v, dt.datetime):
        return v.date()
    if isinstance(v, dt.date):
        return v
    if isinstance(v, str):
        m = re.fullmatch(r"\s*(\d{1,2})[./-](\d{1,2})[./-](\d{4})\s*", v)
        if m:
            try:
                return dt.date(int(m[3]), int(m[2]), int(m[1]))
            except ValueError:
                pass
    return None


def birthdays(data, month: int) -> str:
    # Вік на найближчий такий місяць: якщо він уже минув цього року —
    # рахуємо на наступний рік (у листопаді "ДН 1" = січень наступного року).
    today = dt.date.today()
    year = today.year if month >= today.month else today.year + 1
    items = []
    for r in data:
        b = as_date(cell(r, COL_BIRTH))
        if b and b.month == month:
            items.append((b.day, b, val(cell(r, COL_NAME) or "?")))
    if not items:
        return f"У місяці «{MONTHS[month - 1]}» днів народження немає."
    items.sort()
    lines = [f"{b:%d.%m.%Y} — {name} ({year - b.year} р.)"
             for _, b, name in items]
    return (f"🎂 *Дні народження: {MONTHS[month - 1]} {year}* ({len(items)})\n"
            + "\n".join(lines))


def find(query: str) -> str:
    header, data, today_status = load_rows()
    q = query.strip()
    ql = q.lower()

    m = re.fullmatch(r"дн(?:\s+(\d{1,2}))?", ql)
    if m:
        month = int(m[1]) if m[1] else dt.date.today().month
        if not 1 <= month <= 12:
            return "Місяць має бути від 1 до 12, наприклад: ДН 12"
        return birthdays(data, month)

    m = re.fullmatch(r"поз(?:\s+(.+))?", ql)
    if m:
        if not m[1]:
            return positions_report(today_status)
        pos = match_positions(m[1], (today_status or {}).get("positions", []))
        if not pos:
            return f"Позиції «{m[1].strip()}» немає в Довіднику."
        return positions_report(today_status, pos)

    if today_status and not any(val(cell(r, COL_CALLSIGN) or "").lower() == ql for r in data):
        pos = match_positions(q, today_status["positions"])
        if pos:
            return positions_report(today_status, pos)

    if q.startswith("#") and q[1:].strip().isdigit():
        n = q[1:].strip()
        found = [r for r in data if digits(cell(r, COL_NUM)) == n]
    elif re.fullmatch(r"[\d\s+()\-]{6,}", q):
        d = re.sub(r"\D", "", q)
        found = [r for r in data
                 if digits(cell(r, COL_IPN)) == d
                 or (len(d) >= 9 and digits(cell(r, COL_PHONE)).endswith(d[-9:]))]
    else:
        found = [r for r in data
                 if val(cell(r, COL_CALLSIGN) or "").lower() == ql]
        if not found:
            found = [r for r in data
                     if ql in val(cell(r, COL_NAME) or "").lower()]

    if not found:
        return f"Нічого не знайдено для «{q}»."
    if len(found) > MAX_FULL:
        lst = "\n".join(short(r) for r in found[:30])
        return f"Знайдено {len(found)}. Уточніть або напишіть #номер:\n{lst}"
    return "\n\n———\n\n".join(
        fmt(header, with_graph_status(header, r, today_status)) for r in found)


def sender_ids(ev: MessageEv) -> set:
    # WhatsApp зараз інколи передає не номер, а LID (внутрішній id).
    # Тому збираємо всі варіанти, які є в повідомленні.
    src = ev.Info.MessageSource
    ids = {src.Sender.User, src.Chat.User}
    alt = getattr(src, "SenderAlt", None)
    if alt is not None and getattr(alt, "User", ""):
        ids.add(alt.User)
    return {i for i in ids if i}


# ---------------- ВХІД У ЗАСТОСУНОК І ПОВІДОМЛЕННЯ ВІД СЕРВЕРА ----------------

# Кирилиця, схожа на латиницю: якщо код набрали вручну українською розкладкою.
_LOOKALIKE = str.maketrans("АВЕКМНОРСТХаеокрсху", "ABEKMHOPCTXaeokpcxy")
LOGIN_RE = re.compile(r"^\s*(?:вхід|вход|vhid|login)\s+(\S{6})\s*$", re.I)
CODE_RE = re.compile(r"^[A-Z0-9]{6}$")


def api(action, body=None):
    """Запит до сервера (api/bot.php) з ключем бота. Повертає dict."""
    url = f"{API_URL}?action={action}"
    data = json.dumps(body).encode("utf-8") if body is not None else None
    req = urllib.request.Request(url, data=data, method="POST" if data is not None else "GET", headers={
        "X-Bot-Key": BOT_KEY, "Content-Type": "application/json", "User-Agent": "8sr-wa-bot/1.0"})
    try:
        with urllib.request.urlopen(req, timeout=20) as r:
            return json.loads(r.read().decode("utf-8") or "{}")
    except urllib.error.HTTPError as e:
        try:
            return json.loads(e.read().decode("utf-8") or "{}") | {"_status": e.code}
        except Exception:
            return {"error": f"HTTP {e.code}", "_status": e.code}


def sender_phone(c: NewClient, ev: MessageEv, ids: set):
    """Номер з білого списку, з якого прийшло повідомлення (або None).
    WhatsApp інколи дає LID замість номера — тоді пробуємо дізнатися номер у WhatsApp
    або беремо LID, вказаний у bot_config.json."""
    for i in ids:
        if i in USERS:
            return i
        if i in LID_TO_PHONE:
            return LID_TO_PHONE[i]
    src = ev.Info.MessageSource
    if getattr(src.Sender, "Server", "") == "lid":
        try:
            pn = c.get_pn_from_lid(src.Sender).User
            if pn in USERS:
                return pn
        except Exception as e:
            if DEBUG:
                print(f"LID {src.Sender.User}: номер не визначено ({e})")
    return None


def handle_login(c: NewClient, ev: MessageEv, code: str, ids: set):
    phone = sender_phone(c, ev, ids)
    if phone is None:
        print(f"Вхід: номер {ids} не в білому списку")
        c.reply_message("⛔ Цього номера немає в списку доступу. Зверніться до адміністратора.", ev)
        return
    u = USERS[phone]
    res = api("login", {"code": code, "phone": phone, "name": u.get("name", ""),
                        "pos": u.get("pos", ""), "admin": bool(u.get("admin"))})
    if res.get("ok"):
        who = "адміністратор" if res.get("role") == "admin" else res.get("posId", "")
        device = f"\nПристрій: {res['device']}" if res.get("device") else ""
        back = f"\n\nПовернутися в застосунок: {SITE_URL}/app/" if SITE_URL else ""
        print(f"Вхід: {phone} ({u.get('name', '')}) -> {who}")
        c.reply_message(f"✅ Вхід підтверджено: {who}{device}{back}", ev)
    else:
        err = res.get("error") or "сервер недоступний, спробуйте пізніше"
        print(f"Вхід: {phone} відмовлено: {err}")
        c.reply_message(f"❌ {err}", ev)


def outbox_loop(c: NewClient):
    """Забирає з сервера повідомлення для надсилання і надсилає їх з паузами."""
    print(f"📤 Черга повідомлень: перевірка кожні {POLL_SECONDS} с")
    while True:
        try:
            res = api("outbox")
            done = []
            for m in res.get("messages", []):
                phone = _digits(m.get("phone", ""))
                if phone not in USERS:
                    # Пишемо лише тим, хто є в білому списку (і, отже, сам писав боту).
                    print(f"Черга: {phone} не в білому списку — пропускаю")
                    done.append(m["id"])
                    continue
                try:
                    c.send_message(build_jid(phone), m["text"])
                    done.append(m["id"])
                    if DEBUG:
                        print(f"→ {phone}: {m['text'][:60]!r}")
                except Exception as e:
                    print(f"Не надіслано {phone}: {e}")
                time.sleep(random.uniform(2, 5))  # не строчимо підряд
            if done:
                api("sent", {"ids": done})
        except Exception as e:
            print(f"Черга: помилка зв'язку з сервером: {e}")
        time.sleep(POLL_SECONDS)


_outbox_started = False


@client.event(ConnectedEv)
def on_connected(c: NewClient, __: ConnectedEv):
    global _outbox_started
    print("✅ Підключено до WhatsApp")
    if API_URL and BOT_KEY and not _outbox_started:
        _outbox_started = True
        threading.Thread(target=outbox_loop, args=(c,), daemon=True).start()


@client.event(MessageEv)
def on_message(c: NewClient, ev: MessageEv):
    src = ev.Info.MessageSource
    if src.IsFromMe or src.IsGroup:
        return

    msg = ev.Message
    text = msg.conversation or msg.extendedTextMessage.text
    if not text:
        return

    ids = sender_ids(ev)
    if DEBUG:
        print(f"Від {ids}: {text!r}")

    m = LOGIN_RE.match(text)
    code = m[1].translate(_LOOKALIKE).upper() if m else ""
    if m and CODE_RE.match(code) and API_URL:
        try:
            handle_login(c, ev, code, ids)
        except Exception as e:
            print(f"Вхід: помилка {e}")
            c.reply_message("❌ Не вдалося зв'язатися з сервером, спробуйте за хвилину.", ev)
        return

    if not ids & ALLOWED:
        return  # чужим мовчки не відповідаємо

    try:
        answer = find(text)
    except Exception as e:
        answer = f"Помилка читання таблиці: {e}"
    c.reply_message(answer, ev)


client.connect()
event.wait()
