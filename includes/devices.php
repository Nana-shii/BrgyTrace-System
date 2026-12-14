<?php
// Other computers in the barangay hall (Section 5.7.4): only devices the administrator approved may open
// BrgyTrace, and each account may be signed in on one device at a time.
//
// A device is one browser on one computer. It is recognised by a random token kept in a long-lived cookie;
// only the token's SHA-256 hash is stored (app_settings: approved_devices, device_requests). The server
// computer itself is always approved.

const DEVICE_COOKIE = 'bt_device';
const SESSION_HEARTBEAT_SECONDS = 60;    // the open page answers every minute
const SESSION_HEARTBEAT_GRACE = 150;     // no answer for 2½ minutes: the page was closed

function request_is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

/** Every cookie BrgyTrace sends is HttpOnly and SameSite=Strict, and Secure over HTTPS. */
function cookies_harden(): void {
    $lines = array_values(array_filter(headers_list(), fn($h) => stripos($h, 'Set-Cookie:') === 0));
    if (!$lines) { return; }
    header_remove('Set-Cookie');
    foreach ($lines as $line) {
        $value = trim(substr($line, strlen('Set-Cookie:')));
        $value = preg_replace('/;\s*(secure|httponly|samesite=[a-z]*)\s*(?=;|$)/i', '', $value);
        $value .= '; HttpOnly; SameSite=Strict' . (request_is_https() ? '; Secure' : '');
        header('Set-Cookie: ' . $value, false);
    }
}

/** True when the request comes from the server computer itself (localhost or its own address). */
function device_is_server(): bool {
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if ($remote === '' || $remote === '::1' || str_starts_with($remote, '127.') || $remote === '::ffff:127.0.0.1') {
        return true;
    }
    return $remote === (string)($_SERVER['SERVER_ADDR'] ?? '');
}

function device_is_phone(): bool {
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    return (bool)preg_match('/iPhone|iPod|Android.+Mobile|Windows Phone|Mobile Safari|Opera Mini|IEMobile/i', $ua);
}

/** The browser's device token: read from its cookie, or made now and sent with this response. */
function device_token(): string {
    static $token = null;
    if ($token !== null) { return $token; }
    $cookie = (string)($_COOKIE[DEVICE_COOKIE] ?? '');
    if (preg_match('/\A[0-9a-f]{64}\z/', $cookie)) {
        return $token = $cookie;
    }
    $token = bin2hex(random_bytes(32));
    if (!headers_sent()) {
        setcookie(DEVICE_COOKIE, $token, ['expires' => time() + 10 * 365 * 86400, 'path' => '/', 'httponly' => true,
            'secure' => request_is_https(), 'samesite' => 'Strict']);
    }
    $_COOKIE[DEVICE_COOKIE] = $token;
    return $token;
}

function device_hash(): string { return hash('sha256', device_token()); }

/** Short code the user reads to the administrator, e.g. "7F3A-9C". */
function device_code(string $hash): string {
    $c = strtoupper(substr($hash, 0, 6));
    return substr($c, 0, 4) . '-' . substr($c, 4, 2);
}

function device_json(PDO $pdo, string $key): array {
    $v = json_decode(app_setting($pdo, $key, '[]'), true);
    return is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
}
function device_json_save(PDO $pdo, string $key, array $list): void {
    save_app_setting($pdo, $key, json_encode(array_values($list), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function devices_approved(PDO $pdo): array { return device_json($pdo, 'approved_devices'); }
function devices_waiting(PDO $pdo): array { return device_json($pdo, 'device_requests'); }

function device_find(array $list, string $hash): ?int {
    foreach ($list as $i => $d) { if (hash_equals((string)($d['hash'] ?? ''), $hash)) { return $i; } }
    return null;
}

/** Name of this device as the audit log and the Users page show it. */
function device_name(PDO $pdo): string {
    if (device_is_server()) { return 'Server computer'; }
    $list = devices_approved($pdo);
    $i = device_find($list, device_hash());
    return $i === null ? 'Device ' . device_code(device_hash()) : (string)$list[$i]['name'];
}

/** Short description of the browser, for the administrator's list of devices waiting for approval. */
function device_browser_label(): string {
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $browser = preg_match('/Edg\//', $ua) ? 'Edge' : (preg_match('/Firefox\//', $ua) ? 'Firefox' : (preg_match('/Chrome\//', $ua) ? 'Chrome' : (preg_match('/Safari\//', $ua) ? 'Safari' : 'Browser')));
    $os = preg_match('/Windows/', $ua) ? 'Windows' : (preg_match('/Mac OS X/', $ua) ? 'Mac' : (preg_match('/Linux/', $ua) ? 'Linux' : 'other'));
    return $browser . ' on ' . $os;
}

/** Notes a refused device so the administrator can approve it; the refusal is audited at most every 10 minutes. */
function device_note_request(PDO $pdo, string $hash): void {
    $waiting = devices_waiting($pdo);
    $i = device_find($waiting, $hash);
    $now = now();
    $logIt = true;
    if ($i === null) {
        $waiting[] = ['hash' => $hash, 'code' => device_code($hash), 'ip' => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
                      'browser' => device_browser_label(), 'first_seen' => $now, 'last_seen' => $now, 'logged_at' => $now];
        $waiting = array_slice($waiting, -30);   // keep the list short
    } else {
        $logIt = strtotime((string)($waiting[$i]['logged_at'] ?? '2000-01-01')) < time() - 600;
        $waiting[$i]['last_seen'] = $now;
        $waiting[$i]['ip'] = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if ($logIt) { $waiting[$i]['logged_at'] = $now; }
    }
    device_json_save($pdo, 'device_requests', $waiting);
    if ($logIt) {
        audit($pdo, 'Device refused', 'Device ' . device_code($hash) . ' · ' . device_browser_label() . ' · ' . ($_SERVER['REMOTE_ADDR'] ?? ''), current_user()['id'] ?? null);
    }
}

/** Stops the request with a plain page (403). */
function device_refuse_page(string $title, string $text, string $extra = ''): void {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>' . e($title) . ' · BrgyTrace</title><link rel="stylesheet" href="assets/vendor/bootstrap.min.css"><link rel="stylesheet" href="assets/css/style.css"></head>'
       . '<body class="device-refused"><main class="device-refused-card card-box"><img src="assets/img/finallogo.png" alt="BrgyTrace" class="device-refused-logo">'
       . '<h1>' . e($title) . '</h1><p>' . e($text) . '</p>' . $extra . '</main></body></html>';
    exit;
}

/**
 * Runs before every page: the server computer and approved devices may continue; phones and other
 * devices see a refusal. A device whose approval was revoked loses its session at once.
 */
/** "Allow other devices" in Settings (default off): device approval, one session per account and the heartbeat. */
function devices_enabled(PDO $pdo): bool {
    static $on = null;
    if ($on === null) { $on = app_setting($pdo, 'allow_other_devices', '0') === '1'; }
    return $on;
}

function device_gate(PDO $pdo): void {
    if (device_is_phone()) {
        device_refuse_page('Phones are not supported', 'BrgyTrace works on desktop and laptop computers only.');
    }
    if (device_is_server()) { return; }
    $hash = device_hash();
    $list = devices_approved($pdo);
    $i = device_find($list, $hash);
    if ($i !== null) {
        if (empty($list[$i]['last_seen']) || strtotime((string)$list[$i]['last_seen']) < time() - 300) {
            $list[$i]['last_seen'] = now();
            device_json_save($pdo, 'approved_devices', $list);
        }
        return;
    }
    if (current_user()) {
        account_session_end($pdo, (int)current_user()['id'], session_token_hash());
        unset($_SESSION['user'], $_SESSION['last_activity'], $_SESSION['session_token']);
    }
    device_note_request($pdo, $hash);
    device_refuse_page('This device is not approved', 'This device is not approved. Ask the administrator.',
        '<p class="device-code">Device code: <strong>' . e(device_code($hash)) . '</strong></p>'
        . '<p class="small text-secondary">Tell the administrator this code. Once the device is approved, reload this page.</p>');
}

// ---- One active session per account ----

function session_timeout_minutes(PDO $pdo): int {
    $m = (int)app_setting($pdo, 'session_timeout_minutes', '10');
    return in_array($m, [5, 10, 15, 30, 60], true) ? $m : 10;
}

function session_token_hash(): ?string {
    return isset($_SESSION['session_token']) ? hash('sha256', (string)$_SESSION['session_token']) : null;
}

/** True while the account's session is open on some device: its page still answers and it is not idle too long. */
function account_session_active(PDO $pdo, array $u): bool {
    if (empty($u['session_token']) || empty($u['session_seen_at']) || empty($u['session_active_at'])) { return false; }
    return strtotime((string)$u['session_seen_at']) >= time() - SESSION_HEARTBEAT_GRACE
        && strtotime((string)$u['session_active_at']) > time() - session_timeout_minutes($pdo) * 60;
}

/** Starts the account's session on this device. */
function account_session_start(PDO $pdo, int $userId): void {
    $token = bin2hex(random_bytes(32));
    $_SESSION['session_token'] = $token;
    $now = now();
    $pdo->prepare('UPDATE users SET session_token = ?, session_device_hash = ?, session_device = ?, session_started_at = ?, session_seen_at = ?, session_active_at = ? WHERE id = ?')
        ->execute([hash('sha256', $token), device_is_server() ? 'server' : device_hash(), device_name($pdo), $now, $now, $now, $userId]);
}

/** Ends the account's session; with $tokenHash, only if that session is still the account's current one. */
function account_session_end(PDO $pdo, int $userId, ?string $tokenHash = null): void {
    $sql = 'UPDATE users SET session_token = NULL, session_device_hash = NULL, session_device = NULL, session_started_at = NULL, session_seen_at = NULL, session_active_at = NULL WHERE id = ?';
    $args = [$userId];
    if ($tokenHash !== null) { $sql .= ' AND session_token = ?'; $args[] = $tokenHash; }
    $pdo->prepare($sql)->execute($args);
}

/** Can this device sign in to $u now? Returns null, or the refusal message. */
function account_session_refusal(PDO $pdo, array $u): ?string {
    if (!account_session_active($pdo, $u)) { return null; }
    $here = device_is_server() ? 'server' : device_hash();
    if (hash_equals((string)$u['session_device_hash'], $here)) { return null; }   // same device and browser: allowed
    return 'This account is already in use on ' . $u['session_device'] . ' (since ' . date('g:i A', strtotime((string)$u['session_started_at'])) . '). '
        . 'Sign out there first. If that device was left open, the session ends automatically after the inactivity timeout, or the administrator can end it.';
}

/** Addresses other computers type to open BrgyTrace, e.g. https://192.168.1.50/brgytrace/brgytrace-new/ */
function server_addresses(): array {
    $ips = [];
    $host = gethostname() ?: '';
    foreach (array_merge([(string)($_SERVER['SERVER_ADDR'] ?? '')], $host !== '' ? (gethostbynamel($host) ?: []) : []) as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !str_starts_with($ip, '127.')
            && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE)) {   // private (LAN) addresses only
            $ips[$ip] = true;
        }
    }
    $path = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/';
    return array_map(fn($ip) => 'https://' . $ip . $path, array_keys($ips));
}
