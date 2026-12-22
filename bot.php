<?php
declare(strict_types=1);

// ╔═══════════════════════════════════════════════════════════════════╗
// ║       ДОМАШКИИ — @domashkii_bot · единый файл (Vercel+Turso)    ║
// ║  Webhook + AI (vision/text) + Stars + ForceSub + HTML-админка    ║
// ╚═══════════════════════════════════════════════════════════════════╝
//
// VERCEL ENV VARIABLES (Settings → Environment Variables):
//   TURSO_DATABASE_URL   libsql://ваша-база.turso.io
//   TURSO_AUTH_TOKEN     токен Turso
//   BOT_TOKEN            от @BotFather
//   BOT_USERNAME         domashkii_bot
//   WEBHOOK_SECRET       openssl rand -hex 32
//   ADMIN_IDS            123456789
//   ADMIN_PASSWORD       длинный пароль
//   API_BASE_URL         https://ваш-шлюз/v1
//   API_KEY              ваш ключ
//
// После деплоя: откройте https://<project>.vercel.app → войдите →
// на дашборде нажмите "Установить webhook".

// ═════════════════════════════════════════════════════════════════════
//                     КОНФИГ ИЗ ПЕРЕМЕННЫХ ОКРУЖЕНИЯ
// ═════════════════════════════════════════════════════════════════════

function env(string $k, ?string $default = null): ?string {
    $v = getenv($k);
    if ($v === false) $v = $_ENV[$k] ?? $_SERVER[$k] ?? null;
    return ($v === null || $v === '') ? $default : $v;
}

function cfg(): array {
    static $c = null;
    if ($c !== null) return $c;
    $c = [
        'bot_token'       => (string) env('BOT_TOKEN'),
        'bot_username'    => (string) env('BOT_USERNAME', 'domashkii_bot'),
        'webhook_secret'  => (string) env('WEBHOOK_SECRET', ''),
        'admin_ids'       => (string) env('ADMIN_IDS', ''),
        'admin_password'  => (string) env('ADMIN_PASSWORD'),
        'api_base'        => rtrim((string) env('API_BASE_URL', 'https://api.openai.com/v1'), '/'),
        'api_key'         => (string) env('API_KEY'),
        'model_vision'    => (string) env('MODEL_VISION', 'gemini-3.8-flash'),
        'model_text'      => (string) env('MODEL_TEXT', 'deepseek-v4.1-flash-1214'),
        'model_fallback'  => (string) env('MODEL_FALLBACK', 'claude-sonnet'),
        'free_daily'      => (int) env('FREE_DAILY', '3'),
        'sub_stars'       => (int) env('SUBSCRIPTION_STARS', '300'),
        'sub_days'        => (int) env('SUBSCRIPTION_DAYS', '30'),
        'turso_url'       => (string) env('TURSO_DATABASE_URL'),
        'turso_token'     => (string) env('TURSO_AUTH_TOKEN'),
    ];
    return $c;
}

// ═════════════════════════════════════════════════════════════════════
//                     ПРОВЕРКА КОНФИГА
// ═════════════════════════════════════════════════════════════════════

$cfg = cfg();
if ($cfg['bot_token'] === '') { http_response_code(500); exit('BOT_TOKEN не задан'); }
if ($cfg['admin_password'] === '') { http_response_code(500); exit('ADMIN_PASSWORD не задан'); }
if ($cfg['api_key'] === '') { http_response_code(500); exit('API_KEY не задан'); }
if ($cfg['turso_url'] === '' || $cfg['turso_token'] === '') {
    http_response_code(500); exit('TURSO_DATABASE_URL / TURSO_AUTH_TOKEN не заданы');
}

// ═════════════════════════════════════════════════════════════════════
//                    ХЕЛПЕРЫ
// ═════════════════════════════════════════════════════════════════════

function isAdmin(int $uid): bool {
    static $ids = null;
    if ($ids === null) {
        $ids = array_map('intval', array_filter(explode(',', cfg()['admin_ids']), 'strlen'));
    }
    return in_array($uid, $ids, true);
}

function adminToken(): string {
    return hash('sha256', cfg()['admin_password'] . '::' . cfg()['bot_token']);
}

function creditsPacks(): array {
    return [
        'credits:20'  => ['amount' => 50,  'credits' => 20,  'label' => '20 запросов'],
        'credits:60'  => ['amount' => 120, 'credits' => 60,  'label' => '60 запросов'],
        'credits:200' => ['amount' => 350, 'credits' => 200, 'label' => '200 запросов'],
    ];
}

function currentUrl(): string {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    return "$scheme://{$_SERVER['HTTP_HOST']}{$_SERVER['SCRIPT_NAME']}";
}

// ═════════════════════════════════════════════════════════════════════
//               TURSO · HTTP API через curl (без зависимостей)
// ═════════════════════════════════════════════════════════════════════
//
// Turso поддерживает libSQL HTTP API: POST /v2/pipeline
// Формат запроса: {"requests":[{"type":"execute","stmt":{"sql":"...","args":[{"type":"text","value":"x"}, ...]}}]}
// Ответ: {"results":[{"type":"ok","response":{"result":{"rows":[[{"value":"..."}...]],"cols":[{"name":"..."}...]}}}]}
//
// Ниже — упрощённая обёртка под наши нужды.

function tursoRequest(array $statements): array {
    $c = cfg();
    $url = rtrim($c['turso_url'], '/');

    // libsql://host → https://host
    if (str_starts_with($url, 'libsql://')) {
        $url = 'https://' . substr($url, strlen('libsql://'));
    }

    $requests = [];
    foreach ($statements as $st) {
        $args = [];
        foreach ($st['args'] ?? [] as $a) {
            if ($a === null)      $args[] = ['type' => 'null'];
            elseif (is_int($a))   $args[] = ['type' => 'integer', 'value' => (string) $a];
            elseif (is_float($a)) $args[] = ['type' => 'float',   'value' => (string) $a];
            else                  $args[] = ['type' => 'text',    'value' => (string) $a];
        }
        $requests[] = [
            'type' => 'execute',
            'stmt' => ['sql' => $st['sql'], 'args' => $args],
        ];
    }

    $ch = curl_init("$url/v2/pipeline");
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode(['requests' => $requests], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $c['turso_token'],
            'Content-Type: application/json',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false) throw new RuntimeException('Turso: curl failed');
    if ($code >= 400)    throw new RuntimeException("Turso HTTP $code: " . substr($resp, 0, 300));

    $data = json_decode($resp, true);
    if (!is_array($data)) throw new RuntimeException('Turso: bad JSON');

    return $data['results'] ?? [];
}

/**
 * Выполнить SELECT, вернуть массив ассоциативных строк.
 */
function dbSelect(string $sql, array $args = []): array {
    $results = tursoRequest([['sql' => $sql, 'args' => $args]]);
    $r = $results[0] ?? null;
    if (($r['type'] ?? '') !== 'ok') {
        throw new RuntimeException('Turso select error: ' . json_encode($r));
    }
    $res = $r['response']['result'] ?? [];
    $cols = array_map(fn($c) => $c['name'], $res['cols'] ?? []);
    $rows = [];
    foreach ($res['rows'] ?? [] as $row) {
        $assoc = [];
        foreach ($cols as $i => $name) {
            $assoc[$name] = $row[$i]['value'] ?? null;
        }
        $rows[] = $assoc;
    }
    return $rows;
}

/**
 * Выполнить SELECT, вернуть первую строку или null.
 */
function dbSelectOne(string $sql, array $args = []): ?array {
    return dbSelect($sql, $args)[0] ?? null;
}

/**
 * Выполнить SELECT, вернуть первое значение (скаляр).
 */
function dbScalar(string $sql, array $args = []) {
    $r = dbSelectOne($sql, $args);
    if ($r === null) return null;
    return array_values($r)[0] ?? null;
}

/**
 * Выполнить INSERT/UPDATE/DELETE (один или несколько запросов).
 */
function dbExec(string $sql, array $args = []): void {
    $results = tursoRequest([['sql' => $sql, 'args' => $args]]);
    $r = $results[0] ?? null;
    if (($r['type'] ?? '') !== 'ok') {
        throw new RuntimeException('Turso exec error: ' . json_encode($r));
    }
}

/**
 * Пакетное выполнение (несколько SQL за один запрос — быстрее).
 */
function dbBatch(array $statements): void {
    if (empty($statements)) return;
    $results = tursoRequest($statements);
    foreach ($results as $r) {
        if (($r['type'] ?? '') !== 'ok') {
            throw new RuntimeException('Turso batch error: ' . json_encode($r));
        }
    }
}

// ═════════════════════════════════════════════════════════════════════
//                     СХЕМА (один раз при первом запросе)
// ═════════════════════════════════════════════════════════════════════

function initDb(): void {
    static $done = false;
    if ($done) return;
    dbBatch([
        ['sql' => "CREATE TABLE IF NOT EXISTS users (
            user_id INTEGER PRIMARY KEY,
            username TEXT,
            first_name TEXT,
            created_at TEXT,
            day TEXT,
            used_today INTEGER DEFAULT 0,
            credits INTEGER DEFAULT 0,
            sub_until TEXT,
            is_banned INTEGER DEFAULT 0,
            total_requests INTEGER DEFAULT 0,
            total_spent INTEGER DEFAULT 0,
            admin_state TEXT,
            admin_data TEXT
        )"],
        ['sql' => "CREATE TABLE IF NOT EXISTS payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER,
            amount INTEGER,
            currency TEXT,
            payload TEXT,
            created_at TEXT
        )"],
        ['sql' => "CREATE TABLE IF NOT EXISTS mandatory_channels (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            channel_id TEXT UNIQUE,
            channel_username TEXT,
            title TEXT,
            invite_link TEXT,
            added_at TEXT
        )"],
        ['sql' => "CREATE INDEX IF NOT EXISTS idx_users_day ON users(day)"],
        ['sql' => "CREATE INDEX IF NOT EXISTS idx_payments_user ON payments(user_id)"],
    ]);
    $done = true;
}

function today(): string { return date('Y-m-d'); }

// ═════════════════════════════════════════════════════════════════════
//                     ЛОГИКА ПОЛЬЗОВАТЕЛЕЙ
// ═════════════════════════════════════════════════════════════════════

function ensureUser(int $id, ?string $un = null, ?string $fn = null): void {
    $t = today();
    dbExec(
        'INSERT OR IGNORE INTO users(user_id, username, first_name, created_at, day) VALUES(?, ?, ?, ?, ?)',
        [$id, $un, $fn, $t, $t]
    );
    if ($un !== null || $fn !== null) {
        dbExec(
            'UPDATE users SET username = COALESCE(?, username), first_name = COALESCE(?, first_name) WHERE user_id = ?',
            [$un, $fn, $id]
        );
    }
}

function getUser(int $id): ?array {
    return dbSelectOne('SELECT * FROM users WHERE user_id = ?', [$id]);
}

function consumeRequest(int $uid): array {
    $t = today();
    ensureUser($uid);

    $r = dbSelectOne(
        'SELECT day, used_today, credits, sub_until FROM users WHERE user_id = ?',
        [$uid]
    ) ?? [];

    $used = (int) ($r['used_today'] ?? 0);
    if (($r['day'] ?? null) !== $t) {
        $used = 0;
        dbExec('UPDATE users SET day = ?, used_today = 0 WHERE user_id = ?', [$t, $uid]);
    }

    if (!empty($r['sub_until']) && $r['sub_until'] >= $t) {
        dbExec('UPDATE users SET used_today = ?, total_requests = total_requests + 1 WHERE user_id = ?',
            [$used + 1, $uid]);
        return ['allowed' => true, 'mode' => 'sub'];
    }
    if ($used < cfg()['free_daily']) {
        dbExec('UPDATE users SET used_today = ?, total_requests = total_requests + 1 WHERE user_id = ?',
            [$used + 1, $uid]);
        return ['allowed' => true, 'mode' => 'free'];
    }
    if ((int) ($r['credits'] ?? 0) > 0) {
        dbExec('UPDATE users SET credits = credits - 1, total_requests = total_requests + 1 WHERE user_id = ?',
            [$uid]);
        return ['allowed' => true, 'mode' => 'credits'];
    }
    return ['allowed' => false, 'mode' => 'limit'];
}

function getBalance(int $uid): array {
    $t = today();
    ensureUser($uid);
    $r = dbSelectOne('SELECT day, used_today, credits, sub_until FROM users WHERE user_id = ?', [$uid]) ?? [];
    $used = ($r['day'] ?? '') === $t ? (int) ($r['used_today'] ?? 0) : 0;
    return [
        'free_left'  => max(0, cfg()['free_daily'] - $used),
        'credits'    => (int) ($r['credits'] ?? 0),
        'sub_active' => !empty($r['sub_until']) && $r['sub_until'] >= $t,
        'sub_until'  => $r['sub_until'] ?? null,
    ];
}

function addCredits(int $uid, int $n): void {
    ensureUser($uid);
    dbExec('UPDATE users SET credits = credits + ? WHERE user_id = ?', [$n, $uid]);
}

function addSubscription(int $uid, int $days): string {
    ensureUser($uid);
    $t = today();
    $cur = dbScalar('SELECT sub_until FROM users WHERE user_id = ?', [$uid]);
    $base = ($cur && $cur >= $t) ? new DateTime($cur) : new DateTime($t);
    $new = (clone $base)->modify("+$days days")->format('Y-m-d');
    dbExec('UPDATE users SET sub_until = ? WHERE user_id = ?', [$new, $uid]);
    return $new;
}

function recordPayment(int $uid, int $amt, string $cur, string $payload): void {
    dbExec(
        'INSERT INTO payments(user_id, amount, currency, payload, created_at) VALUES(?, ?, ?, ?, ?)',
        [$uid, $amt, $cur, $payload, date('c')]
    );
    dbExec('UPDATE users SET total_spent = total_spent + ? WHERE user_id = ?', [$amt, $uid]);
}

function banUser(int $uid, bool $b): void {
    ensureUser($uid);
    dbExec('UPDATE users SET is_banned = ? WHERE user_id = ?', [$b ? 1 : 0, $uid]);
}

function isBanned(int $uid): bool {
    $v = dbScalar('SELECT is_banned FROM users WHERE user_id = ?', [$uid]);
    return (bool) $v;
}

function getChannels(): array {
    return dbSelect('SELECT * FROM mandatory_channels');
}

function addChannel(string $cid, ?string $un, string $title, ?string $link): void {
    dbExec(
        'INSERT OR REPLACE INTO mandatory_channels(channel_id, channel_username, title, invite_link, added_at) VALUES(?, ?, ?, ?, ?)',
        [$cid, $un, $title, $link, date('c')]
    );
}

function removeChannel(string $cid): void {
    dbExec('DELETE FROM mandatory_channels WHERE channel_id = ?', [$cid]);
}

function getStats(): array {
    $t = today();
    return [
        'total_users'    => (int) dbScalar('SELECT COUNT(*) FROM users'),
        'active_today'   => (int) dbScalar('SELECT COUNT(*) FROM users WHERE day = ?', [$t]),
        'total_requests' => (int) dbScalar('SELECT COALESCE(SUM(total_requests), 0) FROM users'),
        'total_revenue'  => (int) dbScalar('SELECT COALESCE(SUM(amount), 0) FROM payments'),
        'total_payments' => (int) dbScalar('SELECT COUNT(*) FROM payments'),
        'subs_active'    => (int) dbScalar('SELECT COUNT(*) FROM users WHERE sub_until >= ?', [$t]),
        'banned'         => (int) dbScalar('SELECT COUNT(*) FROM users WHERE is_banned = 1'),
    ];
}

function getAllUserIds(): array {
    $rows = dbSelect('SELECT user_id FROM users WHERE is_banned = 0');
    return array_map(fn($r) => (int) $r['user_id'], $rows);
}

function getRecentPayments(int $n = 100): array {
    return dbSelect('SELECT * FROM payments ORDER BY id DESC LIMIT ?', [$n]);
}

function setAdminState(int $uid, ?string $st, ?array $data = null): void {
    ensureUser($uid);
    dbExec(
        'UPDATE users SET admin_state = ?, admin_data = ? WHERE user_id = ?',
        [$st, $data ? json_encode($data, JSON_UNESCAPED_UNICODE) : null, $uid]
    );
}

function getAdminState(int $uid): array {
    $r = dbSelectOne('SELECT admin_state, admin_data FROM users WHERE user_id = ?', [$uid]) ?? [];
    return [
        'state' => $r['admin_state'] ?? null,
        'data'  => !empty($r['admin_data']) ? json_decode($r['admin_data'], true) : null,
    ];
}

// ═════════════════════════════════════════════════════════════════════
//                          TELEGRAM API
// ═════════════════════════════════════════════════════════════════════

function tg(string $method, array $params = []): array {
    $ch = curl_init('https://api.telegram.org/bot' . cfg()['bot_token'] . '/' . $method);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($params, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $resp = curl_exec($ch);
    if ($resp === false) { error_log("TG $method: " . curl_error($ch)); curl_close($ch); return []; }
    curl_close($ch);
    $data = json_decode($resp, true);
    if (!empty($data) && ($data['ok'] ?? false) === false) {
        error_log("TG $method: " . ($data['description'] ?? 'unknown'));
    }
    return $data ?? [];
}

function tgDownload(string $path): string {
    $ch = curl_init('https://api.telegram.org/file/bot' . cfg()['bot_token'] . '/' . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $data = curl_exec($ch);
    curl_close($ch);
    return $data === false ? '' : $data;
}

function tgSend(int $chatId, string $text, ?array $kb = null, ?int $editId = null): array {
    $p = ['chat_id' => $chatId, 'text' => $text];
    if ($kb !== null) $p['reply_markup'] = ['inline_keyboard' => $kb];
    if ($editId !== null) {
        $p['message_id'] = $editId;
        return tg('editMessageText', $p);
    }
    return tg('sendMessage', $p);
}

function tgAnswer(string $cbId, string $text = '', bool $alert = false): array {
    $p = ['callback_query_id' => $cbId];
    if ($text !== '') $p['text'] = $text;
    if ($alert) $p['show_alert'] = true;
    return tg('answerCallbackQuery', $p);
}

// ═════════════════════════════════════════════════════════════════════
//                      AI · маршрутизация моделей
// ═════════════════════════════════════════════════════════════════════

function systemPrompt(): string {
    return "Ты — ДомашкИИ, помощник по домашним заданиям. Отвечай на русском.\n"
        . "Правила:\n"
        . "1. Сначала объясни тему, которая проверяется.\n"
        . "2. Дай пошаговое решение.\n"
        . "3. В конце — итоговый ответ.\n"
        . "4. Если просят только подсказку — не давай финальный ответ.\n"
        . "5. Если не уверен — честно скажи, не выдумывай.";
}

function askAI(array $opts): string {
    $c = cfg();
    $models = !empty($opts['imageBytes'])
        ? [$c['model_vision'], $c['model_fallback']]
        : [$c['model_text'], $c['model_fallback']];

    $lastErr = null;
    foreach (array_unique($models) as $model) {
        try {
            return callModel($model, $opts);
        } catch (Throwable $e) {
            $lastErr = $e;
            error_log("AI model $model failed: " . $e->getMessage());
        }
    }
    throw $lastErr ?? new RuntimeException('All AI models failed');
}

function callModel(string $model, array $opts): string {
    $content = [];
    if (!empty($opts['imageBytes'])) {
        $mime = $opts['mime'] ?? 'image/jpeg';
        $content[] = [
            'type'      => 'image_url',
            'image_url' => ['url' => "data:$mime;base64," . base64_encode($opts['imageBytes'])],
        ];
    }
    if (!empty($opts['text'])) {
        $content[] = ['type' => 'text', 'text' => $opts['text']];
    } else {
        $content[] = ['type' => 'text', 'text' => 'Реши задачу на изображении.'];
    }

    $system = systemPrompt();
    if (!empty($opts['hintOnly'])) $system .= "\nПользователь просит только подсказку.";

    $payload = [
        'model'    => $model,
        'messages' => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user',   'content' => $content],
        ],
        'temperature' => 0.2,
        'max_tokens'  => 1200,
    ];

    $ch = curl_init(cfg()['api_base'] . '/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . cfg()['api_key'], 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 90,
    ]);
    $resp = curl_execint) $p->query('SELECT COUNT(*) FROM users')->fetchColumn(),
        'active_today'   => (int) $p->query("SELECT COUNT(*) FROM users WHERE day = '$t'")->fetchColumn(),
        'total_requests' => (int) $p->query('SELECT COALESCE(SUM(total_requests), 0) FROM users')->fetchColumn(),
        'total_revenue'  => (int) $p->query('SELECT COALESCE(SUM(amount), 0) FROM payments')->fetchColumn(),
        'total_payments' => (int) $p->query('SELECT COUNT(*) FROM payments')->fetchColumn(),
        'subs_active'    => (int) $p->query("SELECT COUNT(*) FROM users WHERE sub_until >= '$t'")->fetchColumn(),
        'banned'         => (int) $p->query('SELECT COUNT(*) FROM users WHERE is_banned = 1')->fetchColumn(),
    ];
}

function getAllUserIds(): array {
    return array_map('intval', db()->query('SELECT user_id FROM users WHERE is_banned = 0')->fetchAll(PDO::FETCH_COLUMN));
}

function getRecentPayments(int $n = 100): array {
    $s = db()->prepare('SELECT * FROM payments ORDER BY id DESC LIMIT ?');
    $s->execute([$n]);
    return $s->fetchAll();
}

function setAdminState(int $uid, ?string $st, ?array $data = null): void {
    ensureUser($uid);
    db()->prepare('UPDATE users SET admin_state = ?, admin_data = ? WHERE user_id = ?')
        ->execute([$st, $data ? json_encode($data, JSON_UNESCAPED_UNICODE) : null, $uid]);
}

function getAdminState(int $uid): array {
    $s = db()->prepare('SELECT admin_state, admin_data FROM users WHERE user_id = ?');
    $s->execute([$uid]);
    $r = $s->fetch();
    return [
        'state' => $r['admin_state'] ?? null,
        'data'  => !empty($r['admin_data']) ? json_decode($r['admin_data'], true) : null,
    ];
}

// ═════════════════════════════════════════════════════════════════════
//                          TELEGRAM API
// ═════════════════════════════════════════════════════════════════════

function tg(string $method, array $params = []): array {
    $ch = curl_init('https://api.telegram.org/bot' . BOT_TOKEN . '/' . $method);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($params, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $resp = curl_exec($ch);
    if ($resp === false) { error_log("TG $method: " . curl_error($ch)); curl_close($ch); return []; }
    curl_close($ch);
    $data = json_decode($resp, true);
    if (!empty($data) && ($data['ok'] ?? false) === false) {
        error_log("TG $method: " . ($data['description'] ?? 'unknown'));
    }
    return $data ?? [];
}

function tgDownload(string $path): string {
    $ch = curl_init('https://api.telegram.org/file/bot' . BOT_TOKEN . '/' . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $data = curl_exec($ch);
    curl_close($ch);
    return $data === false ? '' : $data;
}

function tgSend(int $chatId, string $text, ?array $kb = null, ?int $editId = null): array {
    $p = ['chat_id' => $chatId, 'text' => $text];
    if ($kb !== null) $p['reply_markup'] = ['inline_keyboard' => $kb];
    if ($editId !== null) {
        $p['message_id'] = $editId;
        return tg('editMessageText', $p);
    }
    return tg('sendMessage', $p);
}

function tgAnswer(string $cbId, string $text = '', bool $alert = false): array {
    $p = ['callback_query_id' => $cbId];
    if ($text !== '') $p['text'] = $text;
    if ($alert) $p['show_alert'] = true;
    return tg('answerCallbackQuery', $p);
}

// ═════════════════════════════════════════════════════════════════════
//                      AI · маршрутизация моделей
// ═════════════════════════════════════════════════════════════════════

const SYSTEM_PROMPT = "Ты — ДомашкИИ, помощник по домашним заданиям. Отвечай на русском.\n"
    . "Правила:\n"
    . "1. Сначала объясни тему, которая проверяется.\n"
    . "2. Дай пошаговое решение.\n"
    . "3. В конце — итоговый ответ.\n"
    . "4. Если просят только подсказку — не давай финальный ответ.\n"
    . "5. Если не уверен — честно скажи, не выдумывай.";

/**
 * Основная функция: выбирает модель по типу задачи и делает fallback.
 */
function askAI(array $opts): string {
    $isVision = !empty($opts['imageBytes']);
    $models = $isVision
        ? [MODEL_VISION, MODEL_FALLBACK]
        : [MODEL_TEXT, MODEL_FALLBACK];

    $lastErr = null;
    foreach (array_unique($models) as $model) {
        try {
            return callModel($model, $opts);
        } catch (Throwable $e) {
            $lastErr = $e;
            error_log("AI model $model failed: " . $e->getMessage());
        }
    }
    throw $lastErr ?? new RuntimeException('All AI models failed');
}

function callModel(string $model, array $opts): string {
    $content = [];
    if (!empty($opts['imageBytes'])) {
        $mime = $opts['mime'] ?? 'image/jpeg';
        $content[] = [
            'type'      => 'image_url',
            'image_url' => ['url' => "data:$mime;base64," . base64_encode($opts['imageBytes'])],
        ];
    }
    if (!empty($opts['text'])) {
        $content[] = ['type' => 'text', 'text' => $opts['text']];
    } else {
        $content[] = ['type' => 'text', 'text' => 'Реши задачу на изображении.'];
    }

    $system = SYSTEM_PROMPT;
    if (!empty($opts['hintOnly'])) $system .= "\nПользователь просит только подсказку.";

    $payload = [
        'model'    => $model,
        'messages' => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user',   'content' => $content],
        ],
        'temperature' => TEMPERATURE,
        'max_tokens'  => MAX_TOKENS,
    ];

    $ch = curl_init(rtrim(API_BASE_URL, '/') . '/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . API_KEY, 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 90,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false) throw new RuntimeException('curl failed');
    if ($code >= 400)    throw new RuntimeException("HTTP $code: " . substr($resp, 0, 200));
    $data = json_decode($resp, true);
    $text = $data['choices'][0]['message']['content'] ?? '';
    if ($text === '') throw new RuntimeException('empty response');
    return trim($text);
}

// ═════════════════════════════════════════════════════════════════════
//                          КЛАВИАТУРЫ
// ═════════════════════════════════════════════════════════════════════

function kbMain(): array {
    return [
        [['text' => '💳 Подписка',          'callback_data' => 'buy:sub']],
        [['text' => '⭐ Пакеты запросов',  'callback_data' => 'buy:credits_menu']],
        [['text' => '📊 Баланс',           'callback_data' => 'balance']],
        [['text' => '❓ Помощь',            'callback_data' => 'help']],
    ];
}

function kbCredits(): array {
    $kb = [];
    foreach (creditsPacks() as $payload => $pack) {
        $kb[] = [['text' => "{$pack['label']} — {$pack['amount']} ⭐", 'callback_data' => "buy:$payload"]];
    }
    $kb[] = [['text' => '⬅️ Назад', 'callback_data' => 'menu']];
    return $kb;
}

function kbBack(): array {
    return [[['text' => '⬅️ Назад', 'callback_data' => 'menu']]];
}

function kbForceSub(array $channels): array {
    $kb = [];
    foreach ($channels as $c) {
        $url = $c['invite_link'] ?: 'https://t.me/' . ltrim((string) $c['channel_username'], '@');
        $kb[] = [['text' => '📢 ' . $c['title'], 'url' => $url]];
    }
    $kb[] = [['text' => '✅ Я подписался', 'callback_data' => 'check_sub']];
    return $kb;
}

function kbAdmin(): array {
    return [
        [['text' => '📊 Статистика',      'callback_data' => 'adm:stats']],
        [['text' => '📢 Каналы подписки', 'callback_data' => 'adm:channels']],
        [['text' => '📨 Рассылка',        'callback_data' => 'adm:broadcast']],
        [['text' => '👤 Пользователь',    'callback_data' => 'adm:user']],
        [['text' => '💰 Платежи',         'callback_data' => 'adm:payments']],
        [['text' => '🤖 Модели',           'callback_data' => 'adm:models']],
    ];
}

function kbAdminChannels(): array {
    return [
        [['text' => '➕ Добавить канал', 'callback_data' => 'adm:channels:add']],
        [['text' => '🗑 Удалить канал',  'callback_data' => 'adm:channels:list_remove']],
        [['text' => '⬅️ Назад',          'callback_data' => 'adm:menu']],
    ];
}

function kbAdminRemoveChannels(array $ch): array {
    $kb = [];
    foreach ($ch as $c) {
        $kb[] = [['text' => '❌ ' . ($c['title'] ?: $c['channel_id']), 'callback_data' => 'adm:channels:remove:' . $c['channel_id']]];
    }
    $kb[] = [['text' => '⬅️ Назад', 'callback_data' => 'adm:channels']];
    return $kb;
}

function kbAdminUser(int $uid): array {
    return [
        [['text' => '+10 запросов',      'callback_data' => "adm:user:addcredits:$uid:10"]],
        [['text' => '+30 дней подписки', 'callback_data' => "adm:user:addsub:$uid:30"]],
        [['text' => '🚫 Забанить',        'callback_data' => "adm:user:ban:$uid"]],
        [['text' => '✅ Разбанить',        'callback_data' => "adm:user:unban:$uid"]],
        [['text' => '⬅️ Назад',           'callback_data' => 'adm:menu']],
    ];
}

// ═════════════════════════════════════════════════════════════════════
//                          WEBHOOK
// ═════════════════════════════════════════════════════════════════════

function handleWebhook(array $update): void {
    http_response_code(200);
    echo 'OK';
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        while (ob_get_level() > 0) ob_end_flush();
        flush();
    }

    if (WEBHOOK_SECRET !== '') {
        $hdr = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '';
        if (!hash_equals(WEBHOOK_SECRET, $hdr)) return;
    }

    try {
        initDb();
        if (isset($update['message']['successful_payment'])) {
            handleSuccessfulPayment($update['message']);
        } else {
            processUpdate($update);
        }
    } catch (Throwable $e) {
        error_log('Webhook: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    }
}

function processUpdate(array $u): void {
    $from = $u['message']['from'] ?? $u['callback_query']['from'] ?? null;
    if ($from) {
        $uid = (int) $from['id'];
        ensureUser($uid, $from['username'] ?? null, $from['first_name'] ?? null);

        if (!isAdmin($uid) && isBanned($uid)) {
            if (isset($u['callback_query'])) tgAnswer($u['callback_query']['id'], 'Заблокированы', true);
            elseif (isset($u['message'])) tgSend($uid, '🚫 Вы заблокированы.');
            return;
        }

        $skip = ($u['callback_query']['data'] ?? '') === 'check_sub' || isset($u['pre_checkout_query']);
        if (!$skip && !isAdmin($uid)) {
            $notSub = checkSubscriptions($uid);
            if ($notSub) {
                if (isset($u['callback_query'])) tgAnswer($u['callback_query']['id'], 'Сначала подпишитесь', true);
                $text = "📢 Подпишитесь на каналы:\n\n"
                      . implode("\n", array_map(fn($c) => "• {$c['title']}", $notSub))
                      . "\n\nПосле подписки нажмите «✅ Я подписался».";
                $chatId = (int) ($u['message']['chat']['id'] ?? $uid);
                tgSend($chatId, $text, kbForceSub($notSub));
                return;
            }
        }

        if (isAdmin($uid) && isset($u['message']['text']) && !str_starts_with($u['message']['text'], '/')) {
            $st = getAdminState($uid);
            if ($st['state'] !== null) {
                handleAdminState($u, $st['state']);
                return;
            }
        }
    }

    if (isset($u['callback_query'])) handleCallback($u['callback_query']);
    elseif (isset($u['pre_checkout_query'])) tg('answerPreCheckoutQuery', [
        'pre_checkout_query_id' => $u['pre_checkout_query']['id'], 'ok' => true,
    ]);
    elseif (isset($u['message'])) handleMessage($u['message']);
}

function checkSubscriptions(int $uid): array {
    $notSub = [];
    foreach (getChannels() as $ch) {
        $chatId = preg_match('/^-?\d+$/', (string) $ch['channel_id']) ? (int) $ch['channel_id'] : $ch['channel_id'];
        $r = tg('getChatMember', ['chat_id' => $chatId, 'user_id' => $uid]);
        $status = $r['result']['status'] ?? null;
        if (!in_array($status, ['member', 'administrator', 'creator'], true)) $notSub[] = $ch;
    }
    return $notSub;
}

function handleMessage(array $m): void {
    $chatId = (int) $m['chat']['id'];
    $uid = (int) $m['from']['id'];
    $text = $m['text'] ?? null;

    if ($text === '/cancel') {
        setAdminState($uid, null);
        tgSend($chatId, 'Отменено.', isAdmin($uid) ? kbAdmin() : kbMain());
        return;
    }
    if ($text !== null && str_starts_with($text, '/')) {
        handleCommand($chatId, $uid, $m, $text);
        return;
    }
    if (!empty($m['photo'])) { handlePhoto($chatId, $uid, $m); return; }
    if ($text !== null) {
        if (mb_strlen($text) > MAX_TEXT_LENGTH) {
            tgSend($chatId, "Слишком длинное сообщение (максимум " . MAX_TEXT_LENGTH . " символов).");
            return;
        }
        handleText($chatId, $uid, $text);
    }
}

function handleCommand(int $chatId, int $uid, array $m, string $text): void {
    $cmd = preg_replace('/@\w+$/', '', explode(' ', $text)[0]);

    if ($cmd === '/start') {
        setAdminState($uid, null);
        $name = $m['from']['first_name'] ?? 'друг';
        $msg = "Привет, $name! 👋\n\n"
             . "Я — *ДомашкИИ* (@" . BOT_USERNAME . "), твой помощник с домашними заданиями.\n\n"
             . "📸 Пришли фото задачи или напиши текст — объясню тему, покажу шаги и дам ответ.\n\n"
             . "🎓 Не просто списываешь — понимаешь.\n\n"
             . "⚡ Бесплатно " . FREE_DAILY . " задачи в день\n"
             . "💳 Подписка — безлимит " . SUBSCRIPTION_DAYS . " дней за " . SUBSCRIPTION_STARS . " ⭐\n"
             . "⭐ Пакеты запросов — от 50 ⭐\n\n"
             . "Команды: /help /balance /buy" . (isAdmin($uid) ? "\n/admin — админ-панель" : '');
        // markdown-совместимый вывод через HTML нельзя без parse_mode — оставим plain
        tgSend($chatId, str_replace('*', '', $msg), kbMain());
        return;
    }
    if ($cmd === '/help') {
        tgSend($chatId, "Как пользоваться:\n\n"
            . "1. Отправь текст задачи или фото.\n"
            . "2. Бесплатно " . FREE_DAILY . " решения в день.\n"
            . "3. Дальше — подписка или пакеты запросов.\n\n"
            . "Команды:\n"
            . "/start — меню\n"
            . "/balance — баланс\n"
            . "/buy — покупки", kbMain());
        return;
    }
    if ($cmd === '/balance') {
        $b = getBalance($uid);
        $sub = $b['sub_active'] ? "до {$b['sub_until']}" : 'нет';
        tgSend($chatId, "📊 Ваш баланс:\n\n"
            . "Бесплатных сегодня: {$b['free_left']}\n"
            . "Дополнительных запросов: {$b['credits']}\n"
            . "Подписка: $sub", kbMain());
        return;
    }
    if ($cmd === '/buy') { tgSend($chatId, '💳 Покупки:', kbMain()); return; }
    if ($cmd === '/admin' && isAdmin($uid)) {
        setAdminState($uid, null);
        tgSend($chatId, '🛠 Админ-панель', kbAdmin());
    }
}

function handleText(int $chatId, int $uid, string $text): void {
    $r = consumeRequest($uid);
    if (!$r['allowed']) {
        tgSend($chatId, "Лимит исчерпан.\nКупите подписку или пакет через /buy", kbMain());
        return;
    }
    tgSend($chatId, '🤔 Думаю...');
    try {
        $ans = askAI(['text' => $text]);
        foreach (str_split($ans, 4000) as $part) tgSend($chatId, $part);
    } catch (Throwable $e) {
        error_log('text error: ' . $e->getMessage());
        tgSend($chatId, '❌ Ошибка обработки. Попробуйте позже.');
    }
}

function handlePhoto(int $chatId, int $uid, array $m): void {
    $r = consumeRequest($uid);
    if (!$r['allowed']) {
        tgSend($chatId, "Лимит исчерпан.\nКупите подписку или пакет через /buy", kbMain());
        return;
    }
    tgSend($chatId, '🔍 Распознаю и решаю...');
    try {
        $photos = $m['photo'];
        $big = end($photos);
        $fr = tg('getFile', ['file_id' => $big['file_id']]);
        $path = $fr['result']['file_path'] ?? null;
        if (!$path) throw new RuntimeException('no file_path');
        $bytes = tgDownload($path);
        if ($bytes === '') throw new RuntimeException('empty download');
        $prompt = $m['caption'] ?? 'Реши задачу на изображении.';
        $ans = askAI(['text' => $prompt, 'imageBytes' => $bytes, 'mime' => 'image/jpeg']);
        foreach (str_split($ans, 4000) as $part) tgSend($chatId, $part);
    } catch (Throwable $e) {
        error_log('photo error: ' . $e->getMessage());
        tgSend($chatId, '❌ Ошибка обработки. Попробуйте позже.');
    }
}

function handleCallback(array $cb): void {
    $cbId = $cb['id'];
    $uid = (int) $cb['from']['id'];
    $chatId = (int) ($cb['message']['chat']['id'] ?? $uid);
    $msgId = (int) ($cb['message']['message_id'] ?? 0);
    $data = $cb['data'] ?? '';

    if ($data === 'menu') { tgAnswer($cbId); tgSend($chatId, 'Главное меню:', kbMain(), $msgId); return; }
    if ($data === 'help') {
        tgAnswer($cbId);
        tgSend($chatId, "Отправь текст или фото задачи.\n"
            . "Бесплатно " . FREE_DAILY . " решения в день.\n"
            . "Дальше — подписка или пакеты запросов.", kbBack(), $msgId);
        return;
    }
    if ($data === 'balance') {
        tgAnswer($cbId);
        $b = getBalance($uid);
        $sub = $b['sub_active'] ? "до {$b['sub_until']}" : 'нет';
        tgSend($chatId, "📊 Баланс:\n\nБесплатных сегодня: {$b['free_left']}\n"
            . "Доп. запросов: {$b['credits']}\nПодписка: $sub", kbBack(), $msgId);
        return;
    }
    if ($data === 'check_sub') {
        $notSub = checkSubscriptions($uid);
        if ($notSub) {
            tgAnswer($cbId);
            tgSend($chatId, '❌ Вы подписаны не на все каналы.', kbForceSub($notSub), $msgId);
        } else {
            tgAnswer($cbId, '✅ Подписка подтверждена!', true);
            tgSend($chatId, "✅ Подписка подтверждена!\n\nПришли текст задачи или фото.", kbMain(), $msgId);
        }
        return;
    }
    if ($data === 'buy:credits_menu') { tgAnswer($cbId); tgSend($chatId, 'Выберите пакет:', kbCredits(), $msgId); return; }
    if ($data === 'buy:sub') {
        tgAnswer($cbId);
        tg('sendInvoice', [
            'chat_id' => $chatId,
            'title' => "Подписка на " . SUBSCRIPTION_DAYS . " дней",
            'description' => "Безлимит на " . SUBSCRIPTION_DAYS . " дней",
            'payload' => 'sub:' . SUBSCRIPTION_DAYS,
            'currency' => 'XTR',
            'prices' => [['label' => 'Подписка ' . SUBSCRIPTION_DAYS . ' дн.', 'amount' => SUBSCRIPTION_STARS]],
        ]);
        return;
    }
    if (preg_match('/^buy:credits:(\d+)$/', $data, $mm)) {
        $key = 'credits:' . $mm[1];
        $pack = creditsPacks()[$key] ?? null;
        if (!$pack) { tgAnswer($cbId, 'Пакет не найден', true); return; }
        tgAnswer($cbId);
        tg('sendInvoice', [
            'chat_id' => $chatId,
            'title' => $pack['label'],
            'description' => 'Пакет: ' . $pack['label'],
            'payload' => $key,
            'currency' => 'XTR',
            'prices' => [['label' => $pack['label'], 'amount' => $pack['amount']]],
        ]);
        return;
    }
    if (str_starts_with($data, 'adm:')) {
        if (!isAdmin($uid)) { tgAnswer($cbId, 'Нет доступа', true); return; }
        handleAdminCallback($cbId, $chatId, $msgId, $uid, $data);
        return;
    }
}

function handleAdminCallback(string $cbId, int $chatId, int $msgId, int $uid, string $data): void {
    if ($data === 'adm:menu') { tgAnswer($cbId); tgSend($chatId, '🛠 Админ-панель', kbAdmin(), $msgId); return; }
    if ($data === 'adm:stats') {
        tgAnswer($cbId);
        $s = getStats();
        tgSend($chatId, "📊 Статистика\n\n"
            . "👥 Пользователей: {$s['total_users']}\n"
            . "🟢 Активных сегодня: {$s['active_today']}\n"
            . "📝 Запросов: {$s['total_requests']}\n"
            . "💳 Платежей: {$s['total_payments']}\n"
            . "💰 Выручка: {$s['total_revenue']} ⭐\n"
            . "⭐ Подписок: {$s['subs_active']}\n"
            . "🚫 Забанено: {$s['banned']}", kbBack(), $msgId);
        return;
    }
    if ($data === 'adm:models') {
        tgAnswer($cbId);
        tgSend($chatId, "🤖 Текущие модели:\n\n"
            . "📸 Фото: `" . MODEL_VISION . "`\n"
            . "📝 Текст: `" . MODEL_TEXT . "`\n"
            . "🔁 Fallback: `" . MODEL_FALLBACK . "`\n\n"
            . "Сменить можно в bot.php (константы MODEL_*).", kbBack(), $msgId);
        return;
    }
    if ($data === 'adm:channels') {
        tgAnswer($cbId);
        $ch = getChannels();
        $msg = "📢 Обязательные каналы:\n\n" . (empty($ch) ? 'Пока нет.' : implode("\n", array_map(fn($c) => "• {$c['title']} ({$c['channel_id']})", $ch)));
        tgSend($chatId, $msg, kbAdminChannels(), $msgId);
        return;
    }
    if ($data === 'adm:channels:add') {
        tgAnswer($cbId);
        setAdminState($uid, 'channel_add');
        tgSend($chatId, "Отправьте ID канала или `ID|Название|Ссылка`.\n/cancel — отмена");
        return;
    }
    if ($data === 'adm:channels:list_remove') {
        $ch = getChannels();
        if (!$ch) { tgAnswer($cbId, 'Нет каналов', true); return; }
        tgAnswer($cbId);
        tgSend($chatId, 'Выберите канал:', kbAdminRemoveChannels($ch), $msgId);
        return;
    }
    if (preg_match('/^adm:channels:remove:(.+)$/', $data, $mm)) {
        removeChannel($mm[1]);
        tgAnswer($cbId, 'Удалено');
        $ch = getChannels();
        $msg = "📢 Обязательные каналы:\n\n" . (empty($ch) ? 'Пока нет.' : implode("\n", array_map(fn($c) => "• {$c['title']}", $ch)));
        tgSend($chatId, $msg, kbAdminChannels(), $msgId);
        return;
    }
    if ($data === 'adm:broadcast') { tgAnswer($cbId); setAdminState($uid, 'broadcast'); tgSend($chatId, "Отправьте текст рассылки.\n/cancel — отмена"); return; }
    if ($data === 'adm:user') { tgAnswer($cbId); setAdminState($uid, 'user_find'); tgSend($chatId, "Отправьте user_id пользователя.\n/cancel — отмена"); return; }
    if (preg_match('/^adm:user:(addcredits|addsub|ban|unban):(\d+)(?::(\d+))?$/', $data, $mm)) {
        $act = $mm[1]; $tuid = (int) $mm[2]; $arg = (int) ($mm[3] ?? 0);
        if ($act === 'addcredits') { addCredits($tuid, $arg); tgAnswer($cbId, "+$arg"); }
        elseif ($act === 'addsub') { $u = addSubscription($tuid, $arg); tgAnswer($cbId, "до $u"); }
        elseif ($act === 'ban') { banUser($tuid, true); tgAnswer($cbId, 'Забанен'); }
        elseif ($act === 'unban') { banUser($tuid, false); tgAnswer($cbId, 'Разбанен'); }
        return;
    }
    if ($data === 'adm:payments') {
        tgAnswer($cbId);
        $p = getRecentPayments(20);
        $msg = $p
            ? "💰 Последние платежи:\n\n" . implode("\n", array_map(fn($x) => "#{$x['id']} · uid {$x['user_id']} · {$x['amount']}⭐ · {$x['payload']}", $p))
            : 'Платежей нет.';
        tgSend($chatId, $msg, kbBack(), $msgId);
    }
}

function handleAdminState(array $u, string $state): void {
    $m = $u['message'];
    $chatId = (int) $m['chat']['id'];
    $uid = (int) $m['from']['id'];
    $text = trim((string) ($m['text'] ?? ''));

    if ($state === 'broadcast') {
        setAdminState($uid, null);
        $uids = getAllUserIds();
        tgSend($chatId, "📨 Рассылка на " . count($uids) . " пользователей...");
        $ok = $fail = 0;
        foreach ($uids as $id) {
            $r = tg('sendMessage', ['chat_id' => $id, 'text' => $text]);
            if (!empty($r['ok'])) $ok++; else $fail++;
            usleep(BROADCAST_DELAY_US);
        }
        tgSend($chatId, "✅ Готово.\nУспешно: $ok, ошибок: $fail", kbAdmin());
        return;
    }
    if ($state === 'channel_add') {
        setAdminState($uid, null);
        $parts = array_map('trim', explode('|', $text));
        $cid = $parts[0] ?? '';
        $title = $parts[1] ?? null;
        $link = $parts[2] ?? null;
        if ($title === null || $title === '') {
            $chatParam = preg_match('/^-?\d+$/', $cid) ? (int) $cid : $cid;
            $r = tg('getChat', ['chat_id' => $chatParam]);
            if (empty($r['ok'])) {
                tgSend($chatId, "❌ Не могу получить канал: " . ($r['description'] ?? 'unknown')
                    . "\n\nДобавьте бота в канал или укажите вручную: `-100...|Название|ссылка`");
                return;
            }
            $title = $r['result']['title'] ?? $cid;
            if (!$link && !empty($r['result']['username'])) $link = 'https://t.me/' . $r['result']['username'];
        }
        addChannel($cid, null, (string) $title, $link);
        tgSend($chatId, "✅ Канал добавлен: $title", kbAdmin());
        return;
    }
    if ($state === 'user_find') {
        setAdminState($uid, null);
        if (!is_numeric($text)) { tgSend($chatId, '❌ Некорректный ID'); return; }
        $user = getUser((int) $text);
        if (!$user) { tgSend($chatId, '❌ Пользователь не найден'); return; }
        $info = "👤 Пользователь {$user['user_id']}\n"
              . "Имя: " . ($user['first_name'] ?: '—') . "\n"
              . "Username: " . ($user['username'] ? '@' . $user['username'] : '—') . "\n"
              . "Подписка до: " . ($user['sub_until'] ?: '—') . "\n"
              . "Кредитов: " . ($user['credits'] ?? 0) . "\n"
              . "Всего запросов: " . ($user['total_requests'] ?? 0) . "\n"
              . "Потрачено: " . ($user['total_spent'] ?? 0) . " ⭐\n"
              . "Забанен: " . ($user['is_banned'] ? 'да' : 'нет');
        tgSend($chatId, $info, kbAdminUser((int) $user['user_id']));
    }
}

function handleSuccessfulPayment(array $m): void {
    $sp = $m['successful_payment'];
    $payload = $sp['invoice_payload'] ?? '';
    $uid = (int) $m['from']['id'];
    $chatId = (int) $m['chat']['id'];
    $amount = (int) $sp['total_amount'];
    $currency = $sp['currency'] ?? 'XTR';

    if (str_starts_with($payload, 'sub:')) {
        $days = (int) explode(':', $payload)[1];
        $until = addSubscription($uid, $days);
        recordPayment($uid, $amount, $currency, $payload);
        tgSend($chatId, "✅ Подписка активирована до $until", kbBack());
    } elseif (str_starts_with($payload, 'credits:')) {
        $c = (int) explode(':', $payload)[1];
        addCredits($uid, $c);
        recordPayment($uid, $amount, $currency, $payload);
        tgSend($chatId, "✅ Начислено $c дополнительных запросов.", kbBack());
    } else {
        tgSend($chatId, '✅ Оплата получена.');
    }
}

// ═════════════════════════════════════════════════════════════════════
//                          ADMIN API
// ═════════════════════════════════════════════════════════════════════

function apiOk($data = null): void { echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE); exit; }
function apiErr(string $msg, int $code = 400): void { http_response_code($code); echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE); exit; }

function handleApi(string $action): void {
    header('Content-Type: application/json; charset=utf-8');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

    if ($action !== 'login') {
        $hdr = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
        if ($hdr === '' || !hash_equals(adminToken(), $hdr)) apiErr('unauthorized', 401);
    }

    initDb();
    $input = json_decode(file_get_contents('php://input'), true) ?: [];

    switch ($action) {
        case 'login': {
            $pw = (string) ($input['password'] ?? '');
            if ($pw === '' || !hash_equals(ADMIN_PASSWORD, $pw)) apiErr('Неверный пароль', 401);
            apiOk(['token' => adminToken()]);
        }
        case 'stats': apiOk(getStats());
        case 'webhook_info': apiOk(tg('getWebhookInfo'));
        case 'set_webhook': {
            apiOk(tg('setWebhook', [
                'url' => currentUrl(),
                'allowed_updates' => ['message', 'callback_query', 'pre_checkout_query'],
                'secret_token' => WEBHOOK_SECRET,
            ]));
        }
        case 'users': {
            $limit = min(200, max(1, (int) ($_GET['limit'] ?? 50)));
            $offset = max(0, (int) ($_GET['offset'] ?? 0));
            $q = trim((string) ($_GET['q'] ?? ''));
            if ($q !== '') {
                $like = "%$q%";
                $s = db()->prepare('SELECT user_id, username, first_name, created_at, day, used_today, credits, sub_until, is_banned, total_requests, total_spent FROM users WHERE CAST(user_id AS TEXT) LIKE ? OR username LIKE ? OR first_name LIKE ? ORDER BY created_at DESC LIMIT ? OFFSET ?');
                $s->execute([$like, $like, $like, $limit, $offset]);
                $cs = db()->prepare('SELECT COUNT(*) FROM users WHERE CAST(user_id AS TEXT) LIKE ? OR username LIKE ? OR first_name LIKE ?');
                $cs->execute([$like, $like, $like]);
                $total = (int) $cs->fetchColumn();
            } else {
                $s = db()->prepare('SELECT user_id, username, first_name, created_at, day, used_today, credits, sub_until, is_banned, total_requests, total_spent FROM users ORDER BY created_at DESC LIMIT ? OFFSET ?');
                $s->execute([$limit, $offset]);
                $total = (int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
            }
            apiOk(['users' => $s->fetchAll(), 'total' => $total, 'limit' => $limit, 'offset' => $offset]);
        }
        case 'user': {
            $u = getUser((int) ($_GET['id'] ?? 0));
            if (!$u) apiErr('Не найден', 404);
            apiOk($u);
        }
        case 'ban': banUser((int) ($input['id'] ?? 0), true); apiOk();
        case 'unban': banUser((int) ($input['id'] ?? 0), false); apiOk();
        case 'add_credits': {
            $a = (int) ($input['amount'] ?? 0);
            if ($a < 1) apiErr('amount > 0');
            addCredits((int) ($input['id'] ?? 0), $a);
            apiOk(['credits' => getUser((int) $input['id'])['credits'] ?? 0]);
        }
        case 'add_sub': {
            $d = (int) ($input['days'] ?? 0);
            if ($d < 1) apiErr('days > 0');
            apiOk(['sub_until' => addSubscription((int) ($input['id'] ?? 0), $d)]);
        }
        case 'channels': apiOk(getChannels());
        case 'channel_add': {
            $cid = trim((string) ($input['channel_id'] ?? ''));
            $title = trim((string) ($input['title'] ?? ''));
            $link = trim((string) ($input['link'] ?? ''));
            if ($cid === '') apiErr('channel_id required');
            if ($title === '') {
                $r = tg('getChat', ['chat_id' => preg_match('/^-?\d+$/', $cid) ? (int) $cid : $cid]);
                if (empty($r['ok'])) apiErr('Канал недоступен: ' . ($r['description'] ?? 'unknown') . '. Добавьте бота в канал или задайте название вручную.');
                $title = $r['result']['title'] ?? $cid;
                if (!$link && !empty($r['result']['username'])) $link = 'https://t.me/' . $r['result']['username'];
            }
            addChannel($cid, null, $title, $link ?: null);
            apiOk(['channel_id' => $cid, 'title' => $title]);
        }
        case 'channel_remove': removeChannel((string) ($input['channel_id'] ?? '')); apiOk();
        case 'broadcast': {
            $text = trim((string) ($input['text'] ?? ''));
            if ($text === '') apiErr('text required');
            $uids = getAllUserIds();
            $ok = $fail = 0;
            foreach ($uids as $id) {
                $r = tg('sendMessage', ['chat_id' => $id, 'text' => $text]);
                if (!empty($r['ok'])) $ok++; else $fail++;
                usleep(BROADCAST_DELAY_US);
            }
            apiOk(['total' => count($uids), 'ok' => $ok, 'fail' => $fail]);
        }
        case 'payments': apiOk(getRecentPayments(min(200, max(1, (int) ($_GET['limit'] ?? 100)))));
        case 'models': apiOk(['vision' => MODEL_VISION, 'text' => MODEL_TEXT, 'fallback' => MODEL_FALLBACK]);
        default: apiErr('unknown action', 404);
    }
}

// ═════════════════════════════════════════════════════════════════════
//                       HTML-АДМИН-ПАНЕЛЬ
// ═════════════════════════════════════════════════════════════════════

function serveHtml(): void {
    header('Content-Type: text/html; charset=utf-8');
    ?><!DOCTYPE html>
<html lang="ru"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>ДомашкИИ — Админка</title>
<style>
:root{--bg:#0f1419;--pn:#1a1f26;--pn2:#232a33;--bd:#2d3540;--tx:#e6e8eb;--mt:#8a94a0;--ac:#4a9eff;--ach:#63acff;--dg:#e04a4a;--ok:#4caf50}
*{box-sizing:border-box}body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;background:var(--bg);color:var(--tx);font-size:14px;line-height:1.5}
button{font:inherit;cursor:pointer}input,textarea{font:inherit}
.ls{display:flex;align-items:center;justify-content:center;min-height:100vh;padding:20px}
.lc{background:var(--pn);border:1px solid var(--bd);border-radius:12px;padding:32px;width:100%;max-width:380px}
.lc h1{font-size:20px;margin:0 0 8px}.lc p{color:var(--mt);margin:0 0 24px;font-size:13px}
.lc input{width:100%;padding:10px 12px;background:var(--pn2);border:1px solid var(--bd);border-radius:8px;color:var(--tx);margin-bottom:12px}
.lc input:focus{outline:none;border-color:var(--ac)}
.lc button{width:100%;padding:10px;background:var(--ac);color:#fff;border:none;border-radius:8px;font-weight:600}
.lc button:hover{background:var(--ach)}.lc button:disabled{opacity:.5}
.err{color:var(--dg);font-size:13px;margin-bottom:12px;min-height:18px}
.app{display:none;min-height:100vh;grid-template-columns:220px 1fr}.app.on{display:grid}
.sb{background:var(--pn);border-right:1px solid var(--bd);padding:20px 12px;display:flex;flex-direction:column}
.sb h2{font-size:14px;color:var(--mt);margin:0 8px 16px;text-transform:uppercase;letter-spacing:.5px}
.nv{padding:8px 12px;border-radius:8px;color:var(--mt);cursor:pointer;margin-bottom:2px;display:flex;gap:8px}
.nv:hover{background:var(--pn2);color:var(--tx)}.nv.on{background:var(--pn2);color:var(--ac)}
.mn{padding:24px;overflow:auto}
.hd{display:flex;justify-content:space-between;align-items:center;margin-bottom:24px}.hd h1{margin:0;font-size:22px}
.bt{padding:8px 14px;background:var(--pn2);color:var(--tx);border:1px solid var(--bd);border-radius:8px}
.bt:hover{background:var(--bd)}.bt-p{background:var(--ac);border-color:var(--ac);color:#fff}.bt-p:hover{background:var(--ach)}
.bt-d{background:var(--dg);border-color:var(--dg);color:#fff}.bt-s{padding:4px 10px;font-size:12px}
.sg{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin-bottom:24px}
.sc{background:var(--pn);border:1px solid var(--bd);border-radius:12px;padding:16px}
.sl{color:var(--mt);font-size:12px;margin-bottom:6px}.sv{font-size:24px;font-weight:600}
.tw{background:var(--pn);border:1px solid var(--bd);border-radius:12px;overflow:hidden}
table{width:100%;border-collapse:collapse}th,td{padding:10px 12px;text-align:left;border-bottom:1px solid var(--bd)}
th{color:var(--mt);font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:.5px}
tr:last-child td{border-bottom:none}tr:hover td{background:var(--pn2)}
.sr{width:100%;max-width:320px;padding:8px 12px;background:var(--pn2);border:1px solid var(--bd);border-radius:8px;color:var(--tx);margin-bottom:12px}
.sr:focus{outline:none;border-color:var(--ac)}
.fr{margin-bottom:16px}.fr label{display:block;margin-bottom:6px;color:var(--mt);font-size:13px}
.fr input,.fr textarea{width:100%;max-width:500px;padding:8px 12px;background:var(--pn2);border:1px solid var(--bd);border-radius:8px;color:var(--tx)}
.fr textarea{min-height:100px;resize:vertical}
.fr input:focus,.fr textarea:focus{outline:none;border-color:var(--ac)}
.tc{position:fixed;top:16px;right:16px;z-index:1000;display:flex;flex-direction:column;gap:8px}
.tt{background:var(--pn2);border:1px solid var(--bd);border-radius:8px;padding:12px 16px;min-width:220px}
.tt.ok{border-color:var(--ok)}.tt.er{border-color:var(--dg)}
.mb{position:fixed;inset:0;background:rgba(0,0,0,.6);display:none;align-items:center;justify-content:center;z-index:999;padding:20px}
.mb.on{display:flex}.mm{background:var(--pn);border:1px solid var(--bd);border-radius:12px;padding:24px;max-width:480px;width:100%;max-height:80vh;overflow:auto}
.mm h3{margin:0 0 16px}
.bg{display:inline-block;padding:2px 8px;border-radius:12px;font-size:11px;font-weight:600}
.bg-ok{background:rgba(76,175,80,.15);color:var(--ok)}.bg-bn{background:rgba(224,74,74,.15);color:var(--dg)}
@media(max-width:768px){.app.on{grid-template-columns:1fr}.sb{display:none}}
</style></head><body>

<div class="ls" id="ls">
  <div class="lc">
    <h1>🔐 ДомашкИИ</h1><p>@domashkii_bot · админ-панель</p>
    <input type="password" id="pw" placeholder="Пароль" autocomplete="current-password">
    <div class="err" id="er"></div>
    <button id="lb">Войти</button>
  </div>
</div>

<div class="app" id="app">
  <aside class="sb">
    <h2>Меню</h2>
    <div class="nv on" data-p="dashboard">📊 Дашборд</div>
    <div class="nv" data-p="users">👥 Пользователи</div>
    <div class="nv" data-p="channels">📢 Каналы</div>
    <div class="nv" data-p="broadcast">📨 Рассылка</div>
    <div class="nv" data-p="payments">💰 Платежи</div>
    <div style="flex:1"></div>
    <div class="nv" id="lo">🚪 Выйти</div>
  </aside>
  <main class="mn"><div class="hd"><h1 id="pt">Дашборд</h1></div><div id="pc"></div></main>
</div>

<div class="tc" id="tc"></div>
<div class="mb" id="mb"><div class="mm" id="mm"></div></div>

<script>
const S={token:localStorage.getItem('admin_token')||'',page:'dashboard',users:{list:[],total:0,limit:50,offset:0,q:''}};
const AP=window.location.pathname;

async function api(a,o={}){
  const{method='GET',params={},body=null,requireAuth=true}=o;
  const qs=new URLSearchParams({action:a,...params}).toString();
  const h={};if(requireAuth)h['X-Admin-Token']=S.token;
  const fo={method,headers:h};
  if(body){h['Content-Type']='application/json';fo.body=JSON.stringify(body)}
  const r=await fetch(`${AP}?${qs}`,fo);
  const d=await r.json();
  if(!r.ok||!d.ok)throw new Error(d.error||`HTTP ${r.status}`);
  return d.data;
}
function toast(msg,t='info'){
  const e=document.createElement('div');e.className='tt '+(t==='success'?'ok':t==='error'?'er':'');
  e.textContent=msg;document.getElementById('tc').appendChild(e);setTimeout(()=>e.remove(),3500);
}
function esc(s){return String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]))}
function fmt(s){if(!s)return'—';try{return new Date(s).toLocaleDateString('ru-RU')}catch{return s}}
function deb(fn,ms){let t;return(...a)=>{clearTimeout(t);t=setTimeout(()=>fn(...a),ms)}}

document.getElementById('lb').onclick=doLogin;
document.getElementById('pw').onkeydown=e=>{if(e.key==='Enter')doLogin()};

async function doLogin(){
  const pw=document.getElementById('pw').value,er=document.getElementById('er'),btn=document.getElementById('lb');
  if(!pw){er.textContent='Введите пароль';return}
  btn.disabled=true;btn.textContent='Вход...';er.textContent='';
  try{const d=await api('login',{method:'POST',body:{password:pw},requireAuth:false});
    S.token=d.token;localStorage.setItem('admin_token',d.token);showApp();
  }catch(e){er.textContent=e.message}
  finally{btn.disabled=false;btn.textContent='Войти'}
}

document.getElementById('lo').onclick=()=>{S.token='';localStorage.removeItem('admin_token');document.getElementById('app').classList.remove('on');document.getElementById('ls').style.display='flex'};

function showApp(){document.getElementById('ls').style.display='none';document.getElementById('app').classList.add('on');navigate('dashboard')}

document.querySelectorAll('.nv[data-p]').forEach(el=>{el.onclick=()=>navigate(el.dataset.p)});

function navigate(p){
  S.page=p;document.querySelectorAll('.nv').forEach(el=>el.classList.toggle('on',el.dataset.p===p));
  const t={dashboard:'Дашборд',users:'Пользователи',channels:'Каналы',broadcast:'Рассылка',payments:'Платежи'};
  document.getElementById('pt').textContent=t[p]||p;render();
}

function render(){
  const el=document.getElementById('pc');
  if(S.page==='dashboard')renderDash(el);
  else if(S.page==='users')renderUsers(el);
  else if(S.page==='channels')renderChannels(el);
  else if(S.page==='broadcast')renderBc(el);
  else if(S.page==='payments')renderPay(el);
}

async function renderDash(el){
  el.innerHTML='<div class="sc">Загрузка...</div>';
  try{
    const[s,wh,md]=await Promise.all([api('stats'),api('webhook_info'),api('models')]);
    const whUrl=wh?.result?.url||'',whErr=wh?.result?.last_error_message||'';
    el.innerHTML=`
      <div class="sg">
        <div class="sc"><div class="sl">Пользователей</div><div class="sv">${s.total_users}</div></div>
        <div class="sc"><div class="sl">Активных сегодня</div><div class="sv">${s.active_today}</div></div>
        <div class="sc"><div class="sl">Всего запросов</div><div class="sv">${s.total_requests}</div></div>
        <div class="sc"><div class="sl">Платежей</div><div class="sv">${s.total_payments}</div></div>
        <div class="sc"><div class="sl">Выручка</div><div class="sv">${s.total_revenue}⭐</div></div>
        <div class="sc"><div class="sl">Подписок</div><div class="sv">${s.subs_active}</div></div>
        <div class="sc"><div class="sl">Забанено</div><div class="sv">${s.banned}</div></div>
      </div>
      <div class="sc" style="margin-bottom:24px">
        <h3 style="margin-top:0">🤖 Модели</h3>
        <div style="color:var(--mt);font-size:13px">
          📸 Фото: <code style="color:var(--tx)">${esc(md.vision)}</code><br>
          📝 Текст: <code style="color:var(--tx)">${esc(md.text)}</code><br>
          🔁 Fallback: <code style="color:var(--tx)">${esc(md.fallback)}</code>
        </div>
      </div>
      <div class="sc">
        <h3 style="margin-top:0">🔗 Webhook</h3>
        <div style="margin-bottom:12px;color:var(--mt);font-size:13px">
          URL: <strong style="color:var(--tx)">${esc(whUrl)||'не установлен'}</strong>
          ${whErr?`<br>Ошибка: <span style="color:var(--dg)">${esc(whErr)}</span>`:''}
        </div>
        <button class="bt bt-p" onclick="setWebhook()">Установить/обновить webhook</button>
      </div>`;
  }catch(e){el.innerHTML=`<div class="sc">Ошибка: ${esc(e.message)}</div>`}
}

async function setWebhook(){
  try{await api('set_webhook',{method:'POST'});toast('Webhook установлен','success');renderDash(document.getElementById('pc'))}
  catch(e){toast(e.message,'error')}
}

async function renderUsers(el){
  el.innerHTML=`<input class="sr" id="us" placeholder="Поиск ID/имя/username" value="${esc(S.users.q)}">
    <div class="tw"><table><thead><tr><th>ID</th><th>Имя</th><th>@</th><th>Подписка</th><th>Кредиты</th><th>Запросов</th><th>Потрачено</th><th>Статус</th><th></th></tr></thead>
    <tbody id="ub"><tr><td colspan="9">Загрузка...</td></tr></tbody></table></div>
    <div id="up" style="margin-top:12px;display:flex;gap:8px;align-items:center"></div>`;
  document.getElementById('us').oninput=deb(e=>{S.users.q=e.target.value;S.users.offset=0;loadUsers()},300);
  await loadUsers();
}

async function loadUsers(){
  const tb=document.getElementById('ub');if(!tb)return;tb.innerHTML='<tr><td colspan="9">Загрузка...</td></tr>';
  try{
    const p={limit:S.users.limit,offset:S.users.offset};if(S.users.q)p.q=S.users.q;
    const d=await api('users',{params:p});S.users.list=d.users;S.users.total=d.total;renderUT();renderUP();
  }catch(e){tb.innerHTML=`<tr><td colspan="9">Ошибка: ${esc(e.message)}</td></tr>`}
}

function renderUT(){
  const tb=document.getElementById('ub');
  if(!S.users.list.length){tb.innerHTML='<tr><td colspan="9">Нет пользователей</td></tr>';return}
  tb.innerHTML=S.users.list.map(u=>`<tr>
    <td>${u.user_id}</td><td>${esc(u.first_name)||'—'}</td><td>${u.username?'@'+esc(u.username):'—'}</td>
    <td>${u.sub_until||'—'}</td><td>${u.credits||0}</td><td>${u.total_requests||0}</td><td>${u.total_spent||0}⭐</td>
    <td>${u.is_banned?'<span class="bg bg-bn">Бан</span>':'<span class="bg bg-ok">ОК</span>'}</td>
    <td><button class="bt bt-s" onclick="openUser(${u.user_id})">Открыть</button></td></tr>`).join('');
}

function renderUP(){
  const p=document.getElementById('up');if(!p)return;const{total,limit,offset}=S.users;
  const s=offset+1,e=Math.min(offset+limit,total),hp=offset>0,hn=offset+limit<total;
  p.innerHTML=`<span style="color:var(--mt)">${s}–${e} из ${total}</span>
    ${hp?'<button class="bt bt-s" onclick="pUp()">← Назад</button>':''}
    ${hn?'<button class="bt bt-s" onclick="nUp()">Вперёд →</button>':''}`;
}
function pUp(){S.users.offset=Math.max(0,S.users.offset-S.users.limit);loadUsers()}
function nUp(){S.users.offset+=S.users.limit;loadUsers()}

async function openUser(id){
  const mb=document.getElementById('mb'),mm=document.getElementById('mm');
  mm.innerHTML='Загрузка...';mb.classList.add('on');
  try{
    const u=await api('user',{params:{id}});
    mm.innerHTML=`<h3>👤 ${u.user_id}</h3>
      <div style="margin-bottom:12px;color:var(--mt);font-size:13px">
        <div>Имя: <strong style="color:var(--tx)">${esc(u.first_name)||'—'}</strong></div>
        <div>@: <strong style="color:var(--tx)">${u.username?'@'+esc(u.username):'—'}</strong></div>
        <div>Создан: <strong style="color:var(--tx)">${fmt(u.created_at)}</strong></div>
        <div>Подписка до: <strong style="color:var(--tx)">${u.sub_until||'—'}</strong></div>
      </div>
      <div style="margin-bottom:16px">
        <button class="bt bt-s" onclick="uAct(${u.user_id},'add_credits')">+ Кредиты</button>
        <button class="bt bt-s" onclick="uAct(${u.user_id},'add_sub')">+ Подписка</button>
        ${u.is_banned
          ?`<button class="bt bt-s bt-p" onclick="uAct(${u.user_id},'unban')">✅ Разбанить</button>`
          :`<button class="bt bt-s bt-d" onclick="uAct(${u.user_id},'ban')">🚫 Забанить</button>`}
      </div>
      <button class="bt" onclick="closeM()">Закрыть</button>`;
  }catch(e){mm.innerHTML=`<h3>Ошибка</h3>${esc(e.message)}<br><br><button class="bt" onclick="closeM()">Закрыть</button>`}
}

async function uAct(id,act){
  try{
    if(act==='add_credits'){const a=parseInt(prompt('Сколько?','10'),10);if(!a||a<1)return;await api('add_credits',{method:'POST',body:{id,amount:a}});toast(`+${a}`,'success')}
    else if(act==='add_sub'){const d=parseInt(prompt('Дней?','30'),10);if(!d||d<1)return;await api('add_sub',{method:'POST',body:{id,days:d}});toast(`+${d} дн.`,'success')}
    else if(act==='ban'){await api('ban',{method:'POST',body:{id}});toast('Забанен','success')}
    else if(act==='unban'){await api('unban',{method:'POST',body:{id}});toast('Разбанен','success')}
    openUser(id);loadUsers();
  }catch(e){toast(e.message,'error')}
}

function closeM(){document.getElementById('mb').classList.remove('on')}
document.getElementById('mb').onclick=e=>{if(e.target.id==='mb')closeM()};

async function renderChannels(el){
  el.innerHTML='<div class="sc">Загрузка...</div>';
  try{
    const ch=await api('channels');
    const rows=ch.length===0?'<tr><td colspan="4">Нет каналов</td></tr>':ch.map(c=>`<tr>
      <td>${esc(c.channel_id)}</td><td>${esc(c.title)||'—'}</td><td>${esc(c.invite_link)||'—'}</td>
      <td><button class="bt bt-s bt-d" onclick="rmCh('${esc(c.channel_id)}')">🗑</button></td></tr>`).join('');
    el.innerHTML=`<div class="tw" style="margin-bottom:24px"><table>
      <thead><tr><th>ID</th><th>Название</th><th>Ссылка</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>
      <div class="sc"><h3 style="margin-top:0">➕ Добавить канал</h3>
        <div class="fr"><label>ID канала</label><input id="ci" placeholder="-1001234567890"></div>
        <div class="fr"><label>Название (опционально)</label><input id="ct" placeholder="Мой канал"></div>
        <div class="fr"><label>Ссылка (опционально)</label><input id="cl" placeholder="https://t.me/mychannel"></div>
        <button class="bt bt-p" onclick="addCh()">Добавить</button></div>`;
  }catch(e){el.innerHTML=`<div class="sc">Ошибка: ${esc(e.message)}</div>`}
}

async function addCh(){
  const channel_id=document.getElementById('ci').value.trim();
  const title=document.getElementById('ct').value.trim();
  const link=document.getElementById('cl').value.trim();
  if(!channel_id){toast('Введите ID','error');return}
  try{await api('channel_add',{method:'POST',body:{channel_id,title,link}});toast('Добавлен','success');renderChannels(document.getElementById('pc'))}
  catch(e){toast(e.message,'error')}
}
async function rmCh(id){
  if(!confirm(`Удалить ${id}?`))return;
  try{await api('channel_remove',{method:'POST',body:{channel_id:id}});toast('Удалён','success');renderChannels(document.getElementById('pc'))}
  catch(e){toast(e.message,'error')}
}

function renderBc(el){
  el.innerHTML=`<div class="sc"><h3 style="margin-top:0">📨 Рассылка</h3>
    <div class="fr"><label>Текст</label><textarea id="bt"></textarea></div>
    <button class="bt bt-p" id="bb" onclick="sendBc()">Отправить</button>
    <div id="br" style="margin-top:12px;color:var(--mt)"></div></div>`;
}
async function sendBc(){
  const text=document.getElementById('bt').value.trim();
  if(!text){toast('Введите текст','error');return}
  if(!confirm('Отправить всем?'))return;
  const b=document.getElementById('bb'),r=document.getElementById('br');
  b.disabled=true;b.textContent='Отправка...';r.textContent='Идёт рассылка...';
  try{const d=await api('broadcast',{method:'POST',body:{text}});r.textContent=`✅ OK: ${d.ok}, ошибок: ${d.fail}, всего: ${d.total}`;toast('Готово','success')}
  catch(e){r.textContent=`Ошибка: ${e.message}`;toast(e.message,'error')}
  finally{b.disabled=false;b.textContent='Отправить'}
}

async function renderPay(el){
  el.innerHTML='<div class="sc">Загрузка...</div>';
  try{
    const p=await api('payments',{params:{limit:100}});
    if(!p.length){el.innerHTML='<div class="sc">Платежей нет.</div>';return}
    el.innerHTML=`<div class="tw"><table><thead><tr><th>#</th><th>UID</th><th>Сумма</th><th>Payload</th><th>Дата</th></tr></thead>
      <tbody>${p.map(x=>`<tr><td>${x.id}</td><td>${x.user_id}</td><td>${x.amount}⭐</td><td>${esc(x.payload)}</td><td>${fmt(x.created_at)}</td></tr>`).join('')}</tbody></table></div>`;
  }catch(e){el.innerHTML=`<div class="sc">Ошибка: ${esc(e.message)}</div>`}
}

(async()=>{if(S.token){try{await api('stats');showApp()}catch{localStorage.removeItem('admin_token');S.token=''}}})();
</script></body></html><?php
    exit;
}

// ═════════════════════════════════════════════════════════════════════
//                         ГЛАВНЫЙ РОУТЕР
// ═════════════════════════════════════════════════════════════════════

$action = $_GET['action'] ?? null;
if ($action !== null) { handleApi($action); exit; }

$ct = $_SERVER['CONTENT_TYPE'] ?? '';
if (str_contains($ct, 'application/json')) {
    $u = json_decode(file_get_contents('php://input'), true);
    if (is_array($u) && isset($u['update_id'])) { handleWebhook($u); exit; }
}

serveHtml();
