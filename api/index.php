<?php
declare(strict_types=1);

/**
 * Medic Shift Log — PHP API
 * PHP 8.4+, PDO PostgreSQL, bcrypt-compatible password hashes, HS256 JWT.
 * Keeps the existing /api/* contract used by js/api-client.js.
 */

const API_JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
const JWT_TTL_SECONDS = 43200;
const LOGIN_WINDOW_SECONDS = 900;
const LOGIN_MAX_ATTEMPTS = 30;

function respond(array $body, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    echo json_encode($body, API_JSON_FLAGS | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function request_body(): array {
    static $body = null;
    if ($body !== null) return $body;
    $raw = file_get_contents('php://input', false, null, 0, 102401);
    if ($raw === false || strlen($raw) > 102400) respond(['error' => 'ข้อมูลคำขอมีขนาดใหญ่เกินไป'], 413);
    if ($raw === '') return $body = [];
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) respond(['error' => 'รูปแบบ JSON ไม่ถูกต้อง'], 400);
    return $body = $decoded;
}

function env_value(string $name, string $default = ''): string {
    $value = getenv($name);
    return $value === false ? $default : (string)$value;
}

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $url = env_value('DATABASE_URL');
    if ($url === '') respond(['error' => 'ยังไม่ได้ตั้งค่า DATABASE_URL'], 503);
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || empty($parts['path'])) {
        respond(['error' => 'รูปแบบ DATABASE_URL ไม่ถูกต้อง'], 503);
    }
    $database = ltrim((string)$parts['path'], '/');
    parse_str((string)($parts['query'] ?? ''), $query);
    $dsn = sprintf(
        'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s',
        $parts['host'],
        (int)($parts['port'] ?? 5432),
        $database,
        (string)($query['sslmode'] ?? 'require')
    );
    try {
        $pdo = new PDO($dsn, rawurldecode((string)($parts['user'] ?? '')), rawurldecode((string)($parts['pass'] ?? '')), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 8,
        ]);
        return $pdo;
    } catch (Throwable $e) {
        error_log('Medic PHP DB connection failed: ' . $e->getMessage());
        respond(['error' => 'เชื่อมต่อฐานข้อมูลไม่สำเร็จ'], 503);
    }
}

function execute_params(PDOStatement $statement, array $params): void {
    foreach ($params as $key => $value) {
        $parameter = is_int($key) ? $key + 1 : ':' . ltrim((string)$key, ':');
        $type = match (true) {
            is_bool($value) => PDO::PARAM_BOOL,
            is_int($value) => PDO::PARAM_INT,
            $value === null => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        };
        $statement->bindValue($parameter, $value, $type);
    }
    $statement->execute();
}

function sql_all(string $sql, array $params = []): array {
    $statement = db()->prepare($sql);
    execute_params($statement, $params);
    return $statement->fetchAll();
}

function sql_one(string $sql, array $params = []): ?array {
    $statement = db()->prepare($sql);
    execute_params($statement, $params);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

function sql_exec(string $sql, array $params = []): int {
    $statement = db()->prepare($sql);
    execute_params($statement, $params);
    return $statement->rowCount();
}

function now_thai(): array {
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok'));
    $year = (int)$now->format('Y') + 543;
    return [
        'now' => $now,
        'date' => $now->format('j/n/') . $year,
        'time' => $now->format('H:i:s'),
        'iso' => $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
    ];
}

function format_shift_duration(string $start, DateTimeImmutable $end): string {
    try { $startAt = new DateTimeImmutable($start); } catch (Throwable) { $startAt = $end; }
    $seconds = max(0, $end->getTimestamp() - $startAt->getTimestamp());
    $hours = intdiv($seconds, 3600);
    $minutes = intdiv($seconds % 3600, 60);
    $secs = $seconds % 60;
    $parts = [];
    if ($hours > 0) $parts[] = $hours . ' ชม.';
    if ($minutes > 0 || $hours > 0) $parts[] = $minutes . ' นาที';
    $parts[] = $secs . ' วินาที';
    return implode(' ', $parts);
}

function b64url_encode(string $value): string {
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function b64url_decode(string $value): string|false {
    $padded = strtr($value, '-_', '+/');
    $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);
    return base64_decode($padded, true);
}

function jwt_secret(): string {
    $secret = env_value('JWT_SECRET');
    if (strlen($secret) < 16) respond(['error' => 'ยังไม่ได้ตั้งค่า JWT_SECRET ให้ยาวอย่างน้อย 16 ตัวอักษร'], 503);
    return $secret;
}

function sign_token(array $user): string {
    $now = time();
    $header = b64url_encode(json_encode(['typ' => 'JWT', 'alg' => 'HS256'], API_JSON_FLAGS));
    $payload = b64url_encode(json_encode([
        'sub' => $user['username'],
        'role' => $user['role'] ?? '',
        'isAdmin' => (bool)($user['isAdmin'] ?? false),
        'canViewMonitoring' => (bool)($user['canViewMonitoring'] ?? false),
        'iat' => $now,
        'exp' => $now + JWT_TTL_SECONDS,
    ], API_JSON_FLAGS));
    $unsigned = $header . '.' . $payload;
    return $unsigned . '.' . b64url_encode(hash_hmac('sha256', $unsigned, jwt_secret(), true));
}

function current_user(): ?array {
    static $cached = false;
    if ($cached !== false) return $cached;
    $header = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (!preg_match('/^Bearer\s+(.+)$/i', $header, $match)) return $cached = null;
    $parts = explode('.', $match[1]);
    if (count($parts) !== 3) return $cached = null;
    [$h, $p, $sig] = $parts;
    $headerJson = b64url_decode($h);
    $payloadJson = b64url_decode($p);
    $signature = b64url_decode($sig);
    if ($headerJson === false || $payloadJson === false || $signature === false) return $cached = null;
    $headerData = json_decode($headerJson, true);
    $payload = json_decode($payloadJson, true);
    if (!is_array($headerData) || ($headerData['alg'] ?? '') !== 'HS256' || !is_array($payload)) return $cached = null;
    $expected = hash_hmac('sha256', $h . '.' . $p, jwt_secret(), true);
    if (!hash_equals($expected, $signature) || (int)($payload['exp'] ?? 0) < time() || empty($payload['sub'])) return $cached = null;

    // The signed token identifies the user; live permissions always come from PostgreSQL.
    // This makes role changes, admin demotions and account deletion effective immediately.
    $liveUser = sql_one(
        'SELECT role, is_admin AS "isAdmin", can_view_monitoring AS "canViewMonitoring" FROM users WHERE username = :username LIMIT 1',
        ['username' => (string)$payload['sub']]
    );
    if (!$liveUser) return $cached = null;

    $payload['role'] = (string)($liveUser['role'] ?? '');
    $payload['isAdmin'] = pg_bool($liveUser['isAdmin'] ?? false);
    $payload['canViewMonitoring'] = pg_bool($liveUser['canViewMonitoring'] ?? false);

    return $cached = $payload;
}

function require_auth(): array {
    $user = current_user();
    if (!$user) respond(['error' => 'โทเคนหมดอายุหรือไม่ถูกต้อง'], 401);
    return $user;
}

function is_admin(array $user): bool { return (bool)($user['isAdmin'] ?? false); }
function can_monitor(array $user): bool { return is_admin($user) || (bool)($user['canViewMonitoring'] ?? false); }
function require_admin(array $user): void { if (!is_admin($user)) respond(['error' => 'เฉพาะแอดมินเท่านั้น'], 403); }
function require_monitor(array $user): void { if (!can_monitor($user)) respond(['error' => 'สิทธิ์ไม่เพียงพอ'], 403); }

function client_ip(): string {
    $forwarded = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($forwarded !== '') return trim(explode(',', $forwarded)[0]);
    return (string)($_SERVER['HTTP_X_REAL_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
}

function login_rate_limit(): void {
    $key = hash('sha256', client_ip() . '|' . (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    $file = sys_get_temp_dir() . '/medic-login-rate-' . $key . '.json';
    $fp = @fopen($file, 'c+');
    if (!$fp) return; // WAF/rate-limits should also be configured at the edge.
    try {
        if (!flock($fp, LOCK_EX)) return;
        $raw = stream_get_contents($fp);
        $data = json_decode($raw ?: '[]', true);
        if (!is_array($data)) $data = [];
        $cutoff = time() - LOGIN_WINDOW_SECONDS;
        $data = array_values(array_filter($data, static fn($t) => is_int($t) && $t >= $cutoff));
        if (count($data) >= LOGIN_MAX_ATTEMPTS) {
            flock($fp, LOCK_UN);
            fclose($fp);
            respond(['error' => 'ลองเข้าสู่ระบบบ่อยเกินไป รอ 15 นาที'], 429);
        }
        $data[] = time();
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data));
        fflush($fp);
        flock($fp, LOCK_UN);
    } finally {
        if (is_resource($fp)) fclose($fp);
    }
}

function lookup_user_profile(string $username): array {
    $row = sql_one('SELECT display_name AS name, role FROM users WHERE username = :username LIMIT 1', ['username' => $username]);
    return $row ?: ['name' => $username, 'role' => '-'];
}

function is_banned(?string $fingerprint, ?string $ip): ?array {
    $conditions = [];
    $params = [];
    if ($fingerprint !== null && $fingerprint !== '') { $conditions[] = 'fingerprint = :fp'; $params['fp'] = $fingerprint; }
    if ($ip !== null && $ip !== '') { $conditions[] = 'ip_address = :ip'; $params['ip'] = $ip; }
    if (!$conditions) return null;
    return sql_one('SELECT id, reason, fingerprint, ip_address, username FROM security_bans WHERE active = true AND (' . implode(' OR ', $conditions) . ') ORDER BY created_at DESC LIMIT 1', $params);
}

function log_security_event(string $eventType, ?string $username = null, ?string $fingerprint = null, ?string $ip = null, ?string $detail = null): void {
    try {
        sql_exec('INSERT INTO security_events (event_type, username, fingerprint, ip_address, detail) VALUES (:event_type, :username, :fingerprint, :ip, :detail)', [
            'event_type' => $eventType, 'username' => $username, 'fingerprint' => $fingerprint,
            'ip' => $ip, 'detail' => $detail,
        ]);
    } catch (Throwable $e) { error_log('Medic security event log failed: ' . $e->getMessage()); }
}

function discord_embed(string $title, int $color, array $fields): array {
    return [
        'username' => 'Medic Shift Bot',
        'embeds' => [[
            'title' => $title, 'color' => $color,
            'fields' => array_values(array_filter($fields)),
            'footer' => ['text' => 'Medic Shift Log'],
            'timestamp' => gmdate('c'),
        ]],
    ];
}

function discord_post(string $url, array $payload): void {
    if ($url === '' || !function_exists('curl_init')) return;
    try {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, API_JSON_FLAGS),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT => 2,
        ]);
        $result = curl_exec($ch);
        if ($result === false || curl_getinfo($ch, CURLINFO_HTTP_CODE) >= 300) error_log('Medic Discord webhook failed: ' . curl_error($ch));
        curl_close($ch);
    } catch (Throwable $e) { error_log('Medic Discord notification failed: ' . $e->getMessage()); }
}

function notify_shift(string $type, string $username, array $profile, array $time, ?string $duration = null, bool $forced = false): void {
    $isIn = $type === 'เข้าเวร';
    $color = $isIn ? 0x22c55e : ($forced ? 0xf59e0b : 0xef4444);
    $title = $isIn ? '✅ เข้าเวร' : ($forced ? '⚠️ ถูกบังคับออกเวร' : '🚪 ออกเวร');
    $fields = [
        ['name' => 'ผู้ใช้', 'value' => (string)($profile['name'] ?? $username), 'inline' => true],
        ['name' => 'ตำแหน่ง', 'value' => (string)($profile['role'] ?? '-'), 'inline' => true],
        ['name' => 'วันที่', 'value' => $time['date'], 'inline' => true],
        ['name' => 'เวลา', 'value' => $time['time'], 'inline' => true],
    ];
    if (!$isIn && $duration !== null) $fields[] = ['name' => 'ระยะเวลา', 'value' => $duration, 'inline' => true];
    discord_post(env_value('DISCORD_WEBHOOK_URL'), discord_embed($title, $color, $fields));
}

function notify_fund_stock(string $title, int $color, array $fields): void {
    $url = env_value('DISCORD_WEBHOOK_FUND_STOCK', env_value('DISCORD_WEBHOOK_URL'));
    discord_post($url, discord_embed($title, $color, $fields));
}
function notify_vehicle(string $title, int $color, array $fields): void {
    $url = env_value('DISCORD_WEBHOOK_VEHICLE', env_value('DISCORD_WEBHOOK_URL'));
    discord_post($url, discord_embed($title, $color, $fields));
}

function pg_bool(mixed $value): bool {
    if (is_bool($value)) return $value;
    if (is_int($value) || is_float($value)) return $value === 1 || $value === 1.0;
    return in_array(strtolower(trim((string)$value)), ['1', 't', 'true', 'yes', 'on'], true);
}

function format_user_row(array $row): array {
    return [
        'name' => $row['name'], 'role' => $row['role'], 'avatar' => $row['avatar'],
        'isAdmin' => pg_bool($row['isAdmin']), 'canViewMonitoring' => pg_bool($row['canViewMonitoring']), 'desc' => $row['desc'],
    ];
}

function ip_is_private(string $ip): bool {
    if ($ip === '') return true;
    return !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
}

function fetch_geo_source(string $url): ?array {
    if (!function_exists('curl_init')) return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 4, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($body) || $code < 200 || $code >= 300) return null;
    $json = json_decode($body, true);
    return is_array($json) ? $json : null;
}

function lookup_ip_geo(string $ip, bool $precise = false): array {
    $clean = trim(preg_replace('/^::ffff:/', '', $ip) ?? $ip);
    if (ip_is_private($clean)) return [
        'ip' => $clean ?: null, 'private' => true, 'country' => null, 'region' => null, 'city' => null,
        'zip' => null, 'timezone' => null, 'lat' => null, 'lon' => null, 'isp' => null, 'org' => null,
        'as' => null, 'sources' => [], 'label' => 'เครือข่ายภายใน / ไม่ระบุสาธารณะ',
    ];
    if (function_exists('apcu_fetch')) {
        $cached = apcu_fetch('medic_geo_' . ($precise ? 'p_' : '') . md5($clean), $success);
        if ($success && is_array($cached)) return $cached;
    }
    $data = [
        'ip' => $clean, 'private' => false, 'country' => null, 'region' => null, 'city' => null,
        'zip' => null, 'timezone' => null, 'lat' => null, 'lon' => null, 'isp' => null, 'org' => null,
        'as' => null, 'sources' => [], 'label' => 'ไม่พบตำแหน่ง',
    ];
    $first = fetch_geo_source('https://ipwho.is/' . rawurlencode($clean));
    if (is_array($first) && ($first['success'] ?? true) !== false) {
        $data['country'] = $first['country'] ?? null;
        $data['region'] = $first['region'] ?? null;
        $data['city'] = $first['city'] ?? null;
        $data['zip'] = $first['postal'] ?? null;
        $data['timezone'] = $first['timezone']['id'] ?? null;
        $data['lat'] = $first['latitude'] ?? null;
        $data['lon'] = $first['longitude'] ?? null;
        $data['isp'] = $first['connection']['isp'] ?? null;
        $data['org'] = $first['connection']['org'] ?? null;
        $data['as'] = $first['connection']['asn'] ?? null;
        $data['sources'][] = 'ipwho';
    }
    if ($precise || !$data['city'] || $data['lat'] === null) {
        $second = fetch_geo_source('https://ip-api.com/json/' . rawurlencode($clean) . '?fields=status,message,country,regionName,city,zip,lat,lon,timezone,isp,org,as,query');
        if (is_array($second) && ($second['status'] ?? '') === 'success') {
            $data['country'] = $data['country'] ?: ($second['country'] ?? null);
            $data['region'] = $data['region'] ?: ($second['regionName'] ?? null);
            $data['city'] = $data['city'] ?: ($second['city'] ?? null);
            $data['zip'] = $data['zip'] ?: ($second['zip'] ?? null);
            $data['timezone'] = $data['timezone'] ?: ($second['timezone'] ?? null);
            $data['lat'] = $data['lat'] ?? ($second['lat'] ?? null);
            $data['lon'] = $data['lon'] ?? ($second['lon'] ?? null);
            $data['isp'] = $data['isp'] ?: ($second['isp'] ?? null);
            $data['org'] = $data['org'] ?: ($second['org'] ?? null);
            $data['as'] = $data['as'] ?: ($second['as'] ?? null);
            $data['ip'] = $second['query'] ?? $clean;
            $data['sources'][] = 'ip-api';
        }
    }
    $parts = array_filter([$data['city'], $data['region'], $data['country']]);
    $data['label'] = $parts ? implode(', ', $parts) : 'ไม่พบตำแหน่ง';
    $data['accuracyNote'] = 'ตำแหน่งจาก IP สาธารณะ — โดยทั่วไปละเอียดระดับเมือง/ย่าน ไม่ใช่พิกัดบ้าน';
    if (function_exists('apcu_store')) apcu_store('medic_geo_' . ($precise ? 'p_' : '') . md5($clean), $data, 21600);
    return $data;
}

function route_not_found(): never { respond(['error' => 'not found'], 404); }

// CORS: same-origin is the normal deployment model; configured origins are opt-in.
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
$allowedOrigins = array_values(array_filter(array_map('trim', explode(',', env_value('ALLOWED_ORIGINS')))));
if ($origin !== '' && ($allowedOrigins === [] || in_array('*', $allowedOrigins, true) || in_array($origin, $allowedOrigins, true))) {
    header('Access-Control-Allow-Origin: ' . ($origin));
    header('Vary: Origin');
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    header('Access-Control-Allow-Methods: GET, POST, PATCH, DELETE, OPTIONS');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(204); exit; }

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = preg_replace('#^/api#', '', $uriPath) ?: '/';
$path = rtrim($path, '/') ?: '/';
$input = null;
$body = static function () use (&$input): array { return $input ??= request_body(); };

try {
    // Health is intentionally public and checks the live PostgreSQL connection.
    if (($path === '/health' || $path === '/api/health') && $method === 'GET') {
        try { db()->query('SELECT 1'); respond(['ok' => true]); }
        catch (Throwable $e) { error_log('Medic health check failed: ' . $e->getMessage()); respond(['ok' => false, 'error' => 'db error'], 503); }
    }

    // Register
    if ($path === '/register' && $method === 'POST') {
        login_rate_limit();
        $b = $body();
        $username = strtolower(trim((string)($b['username'] ?? '')));
        $displayName = trim((string)($b['displayName'] ?? ''));
        $password = (string)($b['password'] ?? '');
        if ($username === '' || $displayName === '' || $password === '') respond(['error' => 'กรุณากรอกข้อมูลให้ครบ'], 400);
        if (strlen($username) < 3) respond(['error' => 'ชื่อผู้ใช้สั้นเกินไป'], 400);
        if (strlen($password) < 4) respond(['error' => 'รหัสผ่านอย่างน้อย 4 ตัว'], 400);
        if (!preg_match('/^[a-z0-9._\- ]+$/i', $username)) respond(['error' => 'ชื่อผู้ใช้ใช้ได้เฉพาะตัวอักษร ตัวเลข . _ - และเว้นวรรค'], 400);
        if (sql_one('SELECT username FROM users WHERE username = :u LIMIT 1', ['u' => $username])) respond(['error' => 'ชื่อผู้ใช้นี้ถูกใช้แล้ว'], 409);
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
        sql_exec('INSERT INTO users (username, password_hash, display_name, role, avatar, is_admin, can_view_monitoring, description) VALUES (:u, :p, :n, :r, :a, false, false, :d)', [
            'u' => $username, 'p' => $hash, 'n' => $displayName, 'r' => 'นักเรียนแพทย์', 'a' => 'assets/images/123.jpg', 'd' => 'สมัครผ่านหน้าเว็บ — รอแอดมินปรับสิทธิ์',
        ]);
        respond(['ok' => true, 'username' => $username, 'message' => 'สมัครสำเร็จ']);
    }

    // Login
    if ($path === '/login' && $method === 'POST') {
        login_rate_limit();
        $b = $body();
        $username = strtolower(trim((string)($b['username'] ?? '')));
        $password = (string)($b['password'] ?? '');
        if ($username === '' || $password === '') respond(['error' => 'กรุณากรอกชื่อผู้ใช้และรหัสผ่าน'], 400);
        $u = sql_one('SELECT username, password_hash, display_name AS name, role, avatar, is_admin AS "isAdmin", can_view_monitoring AS "canViewMonitoring", description AS desc FROM users WHERE username = :u', ['u' => $username]);
        if (!$u) respond(['error' => 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง'], 401);
        $stored = (string)$u['password_hash'];
        $valid = str_starts_with($stored, '$2') ? password_verify($password, $stored) : hash_equals($stored, $password);
        if (!$valid) respond(['error' => 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง'], 401);
        if (!str_starts_with($stored, '$2')) sql_exec('UPDATE users SET password_hash = :hash WHERE username = :u', ['hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]), 'u' => $username]);
        $fingerprint = isset($b['fingerprint']) ? (string)$b['fingerprint'] : null;
        $ip = client_ip();
        $ban = is_banned($fingerprint, $ip);
        if ($ban) {
            log_security_event('blocked_login', $username, $fingerprint, $ip, (string)($ban['reason'] ?? ''));
            respond(['error' => $ban['reason'] ?: 'บัญชีหรืออุปกรณ์นี้ถูกระงับการใช้งาน', 'banned' => true], 403);
        }
        $profile = format_user_row($u);
        $token = sign_token([
            'username' => $username, 'role' => $u['role'],
            'isAdmin' => pg_bool($u['isAdmin']), 'canViewMonitoring' => pg_bool($u['canViewMonitoring']),
        ]);
        respond(['username' => $username, 'profile' => $profile, 'token' => $token]);
    }

    $user = current_user();

    // Security device check is deliberately available before login.
    if ($path === '/security-check' && $method === 'POST') {
        $b = $body();
        $fingerprint = isset($b['fingerprint']) ? (string)$b['fingerprint'] : null;
        $ip = client_ip();
        $ban = is_banned($fingerprint, $ip);
        if ($ban) {
            log_security_event('blocked_access', null, $fingerprint, $ip, (string)($ban['reason'] ?? 'banned'));
            respond(['banned' => true, 'reason' => $ban['reason'] ?: 'บัญชีหรืออุปกรณ์นี้ถูกระงับการใช้งาน'], 403);
        }
        respond(['banned' => false, 'ip' => $ip]);
    }

    // All remaining application routes require a verified Bearer token.
    if (!$user) respond(['error' => 'ต้องเข้าสู่ระบบก่อน'], 401);

    if ($path === '/me' && $method === 'GET') {
        $u = sql_one('SELECT username, display_name AS name, role, avatar, is_admin AS "isAdmin", can_view_monitoring AS "canViewMonitoring", description AS desc FROM users WHERE username = :u', ['u' => $user['sub']]);
        if (!$u) respond(['error' => 'ไม่พบผู้ใช้'], 404);
        respond(['username' => $u['username'], 'profile' => format_user_row($u)]);
    }

    if ($path === '/users' && $method === 'GET') {
        $rows = sql_all('SELECT username, display_name AS name, role, avatar, is_admin AS "isAdmin", can_view_monitoring AS "canViewMonitoring", description AS desc FROM users ORDER BY username');
        $map = [];
        foreach ($rows as $r) $map[$r['username']] = format_user_row($r);
        respond($map);
    }

    if ($path === '/user-role' && $method === 'POST') {
        require_admin($user);
        $b = $body();
        $target = strtolower(trim((string)($b['username'] ?? '')));
        if ($target === '') respond(['error' => 'ไม่มี username'], 400);
        if ($target === $user['sub'] && array_key_exists('isAdmin', $b) && !pg_bool($b['isAdmin'])) respond(['error' => 'ไม่สามารถถอดสิทธิ์แอดมินของตัวเองได้'], 400);
        if (!sql_one('SELECT username FROM users WHERE username = :u', ['u' => $target])) respond(['error' => 'ไม่พบผู้ใช้'], 404);
        $allowed = ['role' => 'role', 'isAdmin' => 'is_admin', 'canViewMonitoring' => 'can_view_monitoring', 'description' => 'description'];
        foreach ($allowed as $key => $column) {
            if (!array_key_exists($key, $b)) continue;
            $value = $b[$key];
            if (in_array($key, ['isAdmin', 'canViewMonitoring'], true)) $value = pg_bool($value);
            else $value = (string)$value;
            sql_exec("UPDATE users SET {$column} = :value WHERE username = :u", ['value' => $value, 'u' => $target]);
        }
        $updated = sql_one('SELECT username, display_name AS name, role, avatar, is_admin AS "isAdmin", can_view_monitoring AS "canViewMonitoring", description AS desc FROM users WHERE username = :u', ['u' => $target]);
        respond(['ok' => true, 'user' => ['username' => $updated['username']] + format_user_row($updated)]);
    }

    if ($path === '/shifts' && $method === 'GET') {
        $requested = isset($_GET['username']) ? trim((string)$_GET['username']) : '';
        $canSeeAll = can_monitor($user);
        $target = $canSeeAll ? $requested : (string)$user['sub'];
        if ($target !== '') {
            $rows = sql_all('SELECT id, username, type, datetime, date_th AS date, time_th AS time, duration, is_forced AS "isForced" FROM shift_logs WHERE username = :u ORDER BY created_at DESC LIMIT 500', ['u' => $target]);
        } else {
            $rows = sql_all('SELECT id, username, type, datetime, date_th AS date, time_th AS time, duration, is_forced AS "isForced" FROM shift_logs ORDER BY created_at DESC LIMIT 2000');
        }
        $log = [];
        foreach ($rows as $r) {
            $log[$r['username']] ??= [];
            $r['isForced'] = pg_bool($r['isForced']);
            $log[$r['username']][] = $r;
        }
        respond($log);
    }

    if ($path === '/shift-checkin' && $method === 'POST') {
        $username = (string)$user['sub'];
        $t = now_thai();
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT pg_advisory_xact_lock(hashtext(:u))');
            $lock->execute(['u' => $username]);
            $open = sql_one("SELECT id FROM shift_logs WHERE username = :u AND type = 'เข้าเวร' AND duration IS NULL AND date_th = :d LIMIT 1", ['u' => $username, 'd' => $t['date']]);
            if ($open) { $pdo->rollBack(); respond(['error' => 'เข้าเวรอยู่แล้ว'], 400); }
            $inserted = sql_one("INSERT INTO shift_logs (username, type, datetime, date_th, time_th) VALUES (:u, 'เข้าเวร', :dt, :d, :t) RETURNING id, username, type, datetime, date_th AS date, time_th AS time", ['u' => $username, 'dt' => $t['iso'], 'd' => $t['date'], 't' => $t['time']]);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        notify_shift('เข้าเวร', $username, lookup_user_profile($username), $t);
        respond($inserted ?: []);
    }

    if ($path === '/shift-checkout' && $method === 'POST') {
        $b = $body();
        $isForced = (bool)($b['isForced'] ?? false);
        $targetUser = (string)($b['username'] ?? '');
        $username = (string)$user['sub'];
        if ($isForced) {
            if (!can_monitor($user)) respond(['error' => 'ไม่มีสิทธิ์บังคับออกเวร'], 403);
            if ($targetUser !== '' && $targetUser !== $username) $username = $targetUser;
        }
        $t = now_thai();
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT pg_advisory_xact_lock(hashtext(:u))'); $lock->execute(['u' => $username]);
            $open = sql_one("SELECT id, datetime FROM shift_logs WHERE username = :u AND type = 'เข้าเวร' AND duration IS NULL AND date_th = :d ORDER BY created_at DESC LIMIT 1 FOR UPDATE", ['u' => $username, 'd' => $t['date']]);
            if (!$open) { $pdo->rollBack(); respond(['error' => 'ไม่พบเวรที่ค้างอยู่'], 400); }
            $duration = format_shift_duration((string)$open['datetime'], $t['now']);
            sql_exec('UPDATE shift_logs SET duration = :duration WHERE id = :id', ['duration' => $duration, 'id' => $open['id']]);
            $inserted = sql_one("INSERT INTO shift_logs (username, type, date_th, time_th, duration, is_forced) VALUES (:u, 'ออกเวร', :d, :t, :duration, :forced) RETURNING id, username, type, date_th AS date, time_th AS time, duration, is_forced AS \"isForced\"", ['u' => $username, 'd' => $t['date'], 't' => $t['time'], 'duration' => $duration, 'forced' => $isForced]);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        if (is_array($inserted)) $inserted['isForced'] = pg_bool($inserted['isForced'] ?? $isForced);
        notify_shift('ออกเวร', $username, lookup_user_profile($username), $t, $duration, $isForced);
        respond(($inserted ?: []) + ['duration' => $duration]);
    }

    if ($path === '/fund' && $method === 'GET') {
        $fund = sql_one('SELECT * FROM central_fund WHERE id = 1') ?: [];
        $hist = sql_all('SELECT username, type, amount, note, date_th AS date, time_th AS time FROM fund_history ORDER BY created_at DESC LIMIT 50');
        respond([
            'balance' => (float)($fund['balance'] ?? 0),
            'allocations' => ['cash' => (float)($fund['cash'] ?? 0), 'deposit' => (float)($fund['deposit'] ?? 0), 'reserve' => (float)($fund['reserve'] ?? 0)],
            'totals' => ['income' => (float)($fund['total_income'] ?? 0), 'expense' => (float)($fund['total_expense'] ?? 0)],
            'history' => array_map(static fn($h) => ['username' => $h['username'], 'type' => $h['type'], 'amount' => (float)$h['amount'], 'note' => $h['note'], 'date' => $h['date'], 'time' => $h['time']], $hist),
        ]);
    }

    if ($path === '/fund-tx' && $method === 'POST') {
        $b = $body();
        $type = (string)($b['type'] ?? ''); $amount = (float)($b['amount'] ?? 0); $note = (string)($b['note'] ?? ''); $target = (string)($b['target'] ?? '');
        if ($type === '' || !is_finite($amount) || $amount <= 0) respond(['error' => 'ข้อมูลไม่ครบหรือจำนวนเงินไม่ถูกต้อง'], 400);
        if ($type === 'admin_add') require_admin($user);
        $pdo = db(); $pdo->beginTransaction();
        try {
            $f = sql_one('SELECT * FROM central_fund WHERE id = 1 FOR UPDATE');
            if (!$f) { $pdo->rollBack(); respond(['error' => 'ไม่พบข้อมูลกองกลาง'], 500); }
            $balance = (float)$f['balance']; $cash = (float)$f['cash']; $deposit = (float)$f['deposit']; $reserve = (float)$f['reserve'];
            $income = (float)$f['total_income']; $expense = (float)$f['total_expense']; $histType = '';
            if ($type === 'deposit') { $balance += $amount; $cash += $amount; $income += $amount; $histType = 'ฝาก'; }
            elseif ($type === 'withdraw') { if ($amount > $balance) { $pdo->rollBack(); respond(['error' => 'ยอดเงินไม่เพียงพอ'], 400); } $balance -= $amount; $cash = max(0, $cash - $amount); $expense += $amount; $histType = 'ถอน'; }
            elseif ($type === 'admin_add') { if ($target === 'deposit') { $deposit += $amount; $balance += $amount; $histType = 'เพิ่มเงินฝาก'; } else { $reserve += $amount; $balance += $amount; $histType = 'เพิ่มเงินสำรอง'; } }
            else { $pdo->rollBack(); respond(['error' => 'ประเภทธุรกรรมไม่ถูกต้อง'], 400); }
            sql_exec('UPDATE central_fund SET balance=:b, cash=:c, deposit=:d, reserve=:r, total_income=:i, total_expense=:e, updated_at=NOW() WHERE id=1', ['b' => $balance, 'c' => $cash, 'd' => $deposit, 'r' => $reserve, 'i' => $income, 'e' => $expense]);
            $t = now_thai();
            sql_exec('INSERT INTO fund_history (username,type,amount,note,date_th,time_th) VALUES (:u,:type,:amount,:note,:d,:t)', ['u' => $user['sub'], 'type' => $histType, 'amount' => $amount, 'note' => $note, 'd' => $t['date'], 't' => $t['time']]);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        $profile = lookup_user_profile((string)$user['sub']);
        $color = $type === 'withdraw' ? 0xef4444 : 0x22c55e;
        $title = $type === 'withdraw' ? '💸 ถอนเงินกองกลาง' : ($type === 'admin_add' ? '🏦 เพิ่มเงินกองกลาง (แอดมิน)' : '💰 ฝากเงินกองกลาง');
        notify_fund_stock($title, $color, [
            ['name' => 'ผู้ทำรายการ', 'value' => $profile['name'] ?? $user['sub'], 'inline' => true],
            ['name' => 'ประเภท', 'value' => $histType, 'inline' => true],
            ['name' => 'จำนวน', 'value' => number_format($amount) . ' บาท', 'inline' => true],
            ['name' => 'คงเหลือ', 'value' => number_format($balance) . ' บาท', 'inline' => true],
            $note !== '' ? ['name' => 'หมายเหตุ', 'value' => mb_substr($note, 0, 200), 'inline' => false] : null,
            ['name' => 'เวลา', 'value' => $t['date'] . ' ' . $t['time'], 'inline' => true],
        ]);
        respond(['ok' => true, 'balance' => $balance]);
    }

    if ($path === '/stock' && $method === 'GET') {
        respond(sql_all('SELECT id, name, quantity, min_quantity AS "minQuantity", source, added_by AS "addedBy", manual_status AS "manualStatus", date_th AS date, time_th AS time FROM stock_items ORDER BY created_at DESC'));
    }

    if ($path === '/stock' && $method === 'POST') {
        $b = $body(); $name = trim((string)($b['name'] ?? ''));
        $quantity = (int)($b['quantity'] ?? 0); $minQuantity = (int)($b['minQuantity'] ?? 0); $source = (string)($b['source'] ?? '');
        if ($name === '') respond(['error' => 'กรุณากรอกชื่ออุปกรณ์'], 400);
        if ($quantity < 0 || $minQuantity < 0) respond(['error' => 'จำนวนต้องไม่ติดลบ'], 400);
        $t = now_thai();
        $row = sql_one('INSERT INTO stock_items (name,quantity,min_quantity,source,added_by,date_th,time_th) VALUES (:n,:q,:m,:s,:u,:d,:t) RETURNING id,name,quantity,min_quantity AS "minQuantity",source,added_by AS "addedBy",manual_status AS "manualStatus",date_th AS date,time_th AS time', ['n' => $name, 'q' => $quantity, 'm' => $minQuantity, 's' => $source ?: 'ไม่ระบุแหล่งที่มา', 'u' => $user['sub'], 'd' => $t['date'], 't' => $t['time']]);
        $profile = lookup_user_profile((string)$user['sub']);
        notify_fund_stock('📦 เพิ่มสต็อกอุปกรณ์', 0x3b82f6, [
            ['name' => 'ผู้เพิ่ม', 'value' => $profile['name'] ?? $user['sub'], 'inline' => true], ['name' => 'รายการ', 'value' => $name, 'inline' => true],
            ['name' => 'จำนวน', 'value' => $quantity . ' ชิ้น', 'inline' => true], ['name' => 'ขั้นต่ำ', 'value' => $minQuantity . ' ชิ้น', 'inline' => true],
            ['name' => 'แหล่งที่มา', 'value' => $source ?: 'ไม่ระบุ', 'inline' => true], ['name' => 'เวลา', 'value' => $t['date'] . ' ' . $t['time'], 'inline' => true],
        ]);
        respond($row ?: []);
    }

    if ($path === '/stock-item' && $method === 'PATCH') {
        $b = $body(); $id = $b['id'] ?? $_GET['id'] ?? null;
        if (!$id) respond(['error' => 'ไม่มี id'], 400);
        if (array_key_exists('delta', $b)) {
            $delta = (int)$b['delta']; $pdo = db(); $pdo->beginTransaction();
            try {
                $item = sql_one('SELECT id,name,quantity FROM stock_items WHERE id=:id FOR UPDATE', ['id' => $id]);
                if (!$item) { $pdo->rollBack(); respond(['error' => 'ไม่พบรายการ'], 404); }
                $current = (int)$item['quantity'];
                if ($delta < 0 && abs($delta) > $current) { $pdo->rollBack(); respond(['error' => 'สต็อกไม่พอ คงเหลือ ' . $current . ' ชิ้น'], 400); }
                $newQty = max(0, $current + $delta);
                sql_exec('UPDATE stock_items SET quantity=:q,updated_at=NOW() WHERE id=:id', ['q' => $newQty, 'id' => $id]);
                $t = now_thai();
                sql_exec('INSERT INTO stock_withdrawals (stock_id,stock_name,username,requester,quantity,is_add,price,note,date_th,time_th) VALUES (:id,:name,:u,:requester,:qty,:add,:price,:note,:d,:t)', [
                    'id' => $id, 'name' => $item['name'], 'u' => $user['sub'], 'requester' => $b['requester'] ?? null, 'qty' => abs($delta), 'add' => $delta > 0,
                    'price' => (float)($b['price'] ?? 0), 'note' => (string)($b['note'] ?? ''), 'd' => $t['date'], 't' => $t['time'],
                ]);
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
            $profile = lookup_user_profile((string)$user['sub']);
            notify_fund_stock($delta > 0 ? '📥 เติมสต็อกอุปกรณ์' : '📤 เบิกสต็อกอุปกรณ์', $delta > 0 ? 0x22c55e : 0xf59e0b, [
                ['name' => 'ผู้ทำรายการ', 'value' => $profile['name'] ?? $user['sub'], 'inline' => true], ['name' => 'รายการ', 'value' => $item['name'], 'inline' => true],
                ['name' => 'จำนวน', 'value' => abs($delta) . ' ชิ้น', 'inline' => true], ['name' => 'คงเหลือ', 'value' => $newQty . ' ชิ้น', 'inline' => true],
                !empty($b['requester']) ? ['name' => 'ผู้ขอ', 'value' => (string)$b['requester'], 'inline' => true] : null,
                !empty($b['note']) ? ['name' => 'หมายเหตุ', 'value' => mb_substr((string)$b['note'], 0, 200), 'inline' => false] : null,
                ['name' => 'เวลา', 'value' => $t['date'] . ' ' . $t['time'], 'inline' => true],
            ]);
            respond(['ok' => true, 'quantity' => $newQty]);
        }
        $allowed = ['quantity' => 'quantity', 'minQuantity' => 'min_quantity', 'manualStatus' => 'manual_status'];
        $sets = []; $params = ['id' => $id];
        foreach ($allowed as $key => $column) {
            if (!array_key_exists($key, $b)) continue;
            $value = $key === 'manualStatus' ? (string)$b[$key] : (int)$b[$key];
            if ($key !== 'manualStatus' && $value < 0) respond(['error' => 'จำนวนต้องไม่ติดลบ'], 400);
            $sets[] = $column . ' = :' . $key; $params[$key] = $value;
        }
        if ($sets) { $sets[] = 'updated_at = NOW()'; sql_exec('UPDATE stock_items SET ' . implode(',', $sets) . ' WHERE id = :id', $params); }
        respond(['ok' => true]);
    }

    if ($path === '/stock-item' && $method === 'DELETE') {
        if (!can_monitor($user)) respond(['error' => 'ไม่มีสิทธิ์ลบสต็อก'], 403);
        $b = $body(); $id = $b['id'] ?? $_GET['id'] ?? null;
        if (!$id) respond(['error' => 'ไม่มี id'], 400);
        sql_exec('DELETE FROM stock_items WHERE id=:id', ['id' => $id]); respond(['ok' => true]);
    }

    if ($path === '/stock-withdrawals' && $method === 'GET') {
        require_monitor($user);
        $rows = sql_all('SELECT id,stock_id AS "stockId",stock_name AS "stockName",username,requester,quantity,is_add AS "isAdd",price,note,date_th AS date,time_th AS time FROM stock_withdrawals ORDER BY created_at DESC LIMIT 200');
        foreach ($rows as &$row) $row['isAdd'] = pg_bool($row['isAdd']);
        unset($row);
        respond($rows);
    }

    if ($path === '/vehicles' && $method === 'GET') {
        respond(sql_all('SELECT id,plate,model,username,note,date_th AS date,time_th AS time FROM vehicles ORDER BY created_at DESC'));
    }
    if ($path === '/vehicles' && $method === 'POST') {
        $b = $body(); $plate = strtoupper(trim((string)($b['plate'] ?? ''))); $model = (string)($b['model'] ?? ''); $note = (string)($b['note'] ?? '');
        if ($plate === '') respond(['error' => 'กรุณากรอกทะเบียนรถ'], 400);
        $t = now_thai();
        $row = sql_one('INSERT INTO vehicles (plate,model,username,note,date_th,time_th) VALUES (:p,:m,:u,:n,:d,:t) RETURNING id,plate,model,username,note,date_th AS date,time_th AS time', ['p' => $plate, 'm' => $model, 'u' => $user['sub'], 'n' => $note, 'd' => $t['date'], 't' => $t['time']]);
        $profile = lookup_user_profile((string)$user['sub']);
        notify_vehicle('🚗 เพิ่มทะเบียนรถ', 0x8b5cf6, [
            ['name' => 'เจ้าของ', 'value' => $profile['name'] ?? $user['sub'], 'inline' => true], ['name' => 'ทะเบียน', 'value' => $plate, 'inline' => true],
            ['name' => 'รุ่น', 'value' => $model ?: '-', 'inline' => true], $note !== '' ? ['name' => 'หมายเหตุ', 'value' => mb_substr($note, 0, 200), 'inline' => false] : null,
            ['name' => 'เวลา', 'value' => $t['date'] . ' ' . $t['time'], 'inline' => true],
        ]);
        respond($row ?: []);
    }
    if ($path === '/vehicle-item' && $method === 'DELETE') {
        $b = $body(); $id = $b['id'] ?? $_GET['id'] ?? null;
        if (!$id) respond(['error' => 'ไม่มี id'], 400);
        $row = sql_one('SELECT username FROM vehicles WHERE id=:id', ['id' => $id]);
        if (!$row) respond(['error' => 'ไม่พบรายการ'], 404);
        if ($row['username'] !== $user['sub'] && !is_admin($user)) respond(['error' => 'ไม่มีสิทธิ์ลบ'], 403);
        sql_exec('DELETE FROM vehicles WHERE id=:id', ['id' => $id]); respond(['ok' => true]);
    }

    if ($path === '/doctors' && $method === 'GET') {
        respond(sql_all('SELECT id,name,role,note,added_by AS "addedBy",date_th AS date,time_th AS time FROM doctors ORDER BY created_at DESC'));
    }
    if ($path === '/doctors' && $method === 'POST') {
        require_monitor($user);
        $b = $body(); $name = trim((string)($b['name'] ?? '')); $role = (string)($b['role'] ?? ''); $note = (string)($b['note'] ?? '');
        if ($name === '') respond(['error' => 'กรุณากรอกชื่อแพทย์'], 400);
        $t = now_thai();
        $row = sql_one('INSERT INTO doctors (name,role,note,added_by,date_th,time_th) VALUES (:n,:r,:note,:u,:d,:t) RETURNING id,name,role,note,added_by AS "addedBy",date_th AS date,time_th AS time', ['n' => $name, 'r' => $role, 'note' => $note, 'u' => $user['sub'], 'd' => $t['date'], 't' => $t['time']]);
        respond($row ?: []);
    }
    if ($path === '/doctor-item' && $method === 'DELETE') {
        require_admin($user);
        $b = $body(); $id = $b['id'] ?? $_GET['id'] ?? null;
        if (!$id) respond(['error' => 'ไม่มี id'], 400);
        sql_exec('DELETE FROM doctors WHERE id=:id', ['id' => $id]); respond(['ok' => true]);
    }

    if ($path === '/device-report' && $method === 'POST') {
        $b = $body(); $fingerprint = (string)($b['fingerprint'] ?? '');
        if ($fingerprint === '') respond(['error' => 'ไม่มี fingerprint'], 400);
        $ip = client_ip(); $ban = is_banned($fingerprint, $ip);
        if ($ban) respond(['banned' => true, 'reason' => $ban['reason'] ?: 'ถูกระงับ'], 403);
        sql_exec('INSERT INTO device_sessions (username,fingerprint,ip_address,user_agent,screen,platform,language) VALUES (:u,:fp,:ip,:ua,:screen,:platform,:lang)', [
            'u' => $user['sub'], 'fp' => $fingerprint, 'ip' => $ip, 'ua' => $b['userAgent'] ?? null, 'screen' => $b['screen'] ?? null, 'platform' => $b['platform'] ?? null, 'lang' => $b['language'] ?? null,
        ]);
        log_security_event('login_device', (string)$user['sub'], $fingerprint, $ip, (string)($b['userAgent'] ?? ''));
        respond(['ok' => true, 'ip' => $ip]);
    }

    if ($path === '/security-bans' && $method === 'GET') {
        require_admin($user);
        $rows = sql_all('SELECT id,fingerprint,ip_address AS "ipAddress",username,reason,banned_by AS "bannedBy",active,created_at AS "createdAt" FROM security_bans ORDER BY created_at DESC LIMIT 200');
        foreach ($rows as &$row) $row['active'] = pg_bool($row['active']);
        unset($row);
        respond($rows);
    }
    if ($path === '/security-sessions' && $method === 'GET') {
        require_admin($user);
        respond(sql_all('SELECT id,username,fingerprint,ip_address AS "ipAddress",user_agent AS "userAgent",screen,platform,language,last_seen_at AS "lastSeenAt",created_at AS "createdAt" FROM device_sessions ORDER BY created_at DESC LIMIT 300'));
    }
    if ($path === '/security-intel' && $method === 'GET') {
        require_admin($user);
        $rows = sql_all('SELECT id,username,fingerprint,ip_address AS "ipAddress",user_agent AS "userAgent",screen,platform,language,last_seen_at AS "lastSeenAt",created_at AS "createdAt" FROM device_sessions ORDER BY created_at DESC LIMIT 120');
        $ips = [];
        foreach ($rows as $row) if (!empty($row['ipAddress'])) $ips[$row['ipAddress']] = true;
        $geoMap = [];
        foreach (array_chunk(array_keys($ips), 5) as $chunk) foreach ($chunk as $ip) $geoMap[$ip] = lookup_ip_geo($ip);
        $options = []; $seen = [];
        foreach ($rows as $row) {
            $ip = $row['ipAddress'];
            if (!$ip || isset($seen[$ip])) continue;
            $seen[$ip] = true;
            $options[] = ['ip' => $ip, 'username' => $row['username'], 'lastSeenAt' => $row['lastSeenAt'] ?: $row['createdAt'], 'geo' => $geoMap[$ip] ?? null];
        }
        $items = array_map(static function($row) use ($geoMap) { $row['geo'] = !empty($row['ipAddress']) ? ($geoMap[$row['ipAddress']] ?? null) : null; return $row; }, $rows);
        respond(['items' => $items, 'ipOptions' => $options, 'uniqueIpCount' => count($ips), 'generatedAt' => gmdate('c')]);
    }
    if ($path === '/security-geo' && $method === 'POST') {
        require_admin($user);
        $b = $body(); $ip = trim((string)($b['ip'] ?? ''));
        if ($ip === '') respond(['error' => 'กรุณาระบุ IP'], 400);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) respond(['error' => 'รูปแบบ IP ไม่ถูกต้อง'], 400);
        $geo = lookup_ip_geo($ip, true);
        $rows = sql_all('SELECT DISTINCT username FROM device_sessions WHERE ip_address=:ip ORDER BY username LIMIT 20', ['ip' => $ip]);
        $users = array_values(array_filter(array_column($rows, 'username')));
        respond(['ok' => true, 'geo' => $geo, 'users' => $users, 'lookedUpAt' => gmdate('c')]);
    }
    if ($path === '/security-ban' && $method === 'POST') {
        require_admin($user);
        $b = $body(); $fingerprint = $b['fingerprint'] ?? null; $ip = $b['ipAddress'] ?? null; $username = $b['username'] ?? null; $reason = $b['reason'] ?? 'ละเมิดกฎ';
        if (!$fingerprint && !$ip && !$username) respond(['error' => 'ระบุ fingerprint หรือ IP หรือ username'], 400);
        $row = sql_one('INSERT INTO security_bans (fingerprint,ip_address,username,reason,banned_by,active) VALUES (:fp,:ip,:u,:r,:by,true) RETURNING id', ['fp' => $fingerprint, 'ip' => $ip, 'u' => $username, 'r' => $reason, 'by' => $user['sub']]);
        log_security_event('ban_created', (string)$user['sub'], $fingerprint ? (string)$fingerprint : null, $ip ? (string)$ip : null, (string)$reason);
        respond(['ok' => true, 'id' => $row['id'] ?? null]);
    }
    if ($path === '/security-unban' && $method === 'POST') {
        require_admin($user); $b = $body(); $id = $b['id'] ?? null;
        if (!$id) respond(['error' => 'ไม่มี id'], 400);
        sql_exec('UPDATE security_bans SET active=false WHERE id=:id', ['id' => $id]); respond(['ok' => true]);
    }
    if ($path === '/security-event' && $method === 'POST') {
        $b = $body(); $eventType = (string)($b['eventType'] ?? 'client_event'); $fingerprint = isset($b['fingerprint']) ? (string)$b['fingerprint'] : null; $ip = client_ip();
        log_security_event($eventType, (string)$user['sub'], $fingerprint, $ip, (string)($b['detail'] ?? ''));
        if ($eventType === 'rule_violation' && $fingerprint) {
            sql_exec("INSERT INTO security_bans (fingerprint,ip_address,username,reason,banned_by,active) VALUES (:fp,:ip,:u,:r,'system',true)", ['fp' => $fingerprint, 'ip' => $ip, 'u' => $user['sub'], 'r' => (string)($b['detail'] ?? 'ละเมิดกฎระบบ')]);
            respond(['ok' => true, 'banned' => true]);
        }
        respond(['ok' => true]);
    }

    route_not_found();
} catch (Throwable $e) {
    error_log('Medic PHP API error [' . $path . ']: ' . $e->getMessage());
    respond(['error' => 'เกิดข้อผิดพลาดภายใน'], 500);
}
