<?php
declare(strict_types=1);
require_once __DIR__ . '/game.php';
/**
 * Shared API plumbing (PHP 7.4+).
 * Response contract (every endpoint):
 *   success: {"ok":true,"data":{...}}
 *   failure: {"ok":false,"error":{"code":"snake_case","message":"...","details":{...}?}}
 * HTTP outcomes used: 200/201 ok, 400 malformed JSON, 401 not logged in,
 *   404 unknown run, 405 wrong method, 409 conflict/duplicate, 413 too large,
 *   415 wrong content type, 422 validation/eligibility, 429 throttled,
 *   500 unexpected, 503 database unavailable, 504 database timeout.
 */

class ApiException extends Exception {
    public $status; public $errCode; public $details;
    public function __construct(int $status, string $errCode, string $message, array $details = []) {
        parent::__construct($message);
        $this->status = $status; $this->errCode = $errCode; $this->details = $details;
    }
}
class DbUnavailable extends RuntimeException {}

const VISUAL_MODES = ['snowy_village', 'gingerbread', 'northern_lights'];
const BOARD_SIZES  = [3, 4, 6, 8, 10];

/* ---------- configuration: environment variables, then api/config.local.php ---------- */
function cfg(string $key, ?string $default = null): ?string {
    static $local = null;
    if ($local === null) {
        $f = __DIR__ . '/../config.local.php';
        $local = is_file($f) ? (array)(require $f) : [];
    }
    $v = getenv($key);
    if ($v !== false && $v !== '') return $v;
    return isset($local[$key]) ? (string)$local[$key] : $default;
}

/* ---------- responses ---------- */
function send_json(int $status, array $body) {
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function ok(array $data = [], int $status = 200) { send_json($status, ['ok' => true, 'data' => $data]); }
function fail(int $status, string $code, string $message, array $details = []) {
    throw new ApiException($status, $code, $message, $details);
}
function error_body(string $code, string $message, array $details = []): array {
    $e = ['code' => $code, 'message' => $message];
    if ($details) $e['details'] = $details;
    return ['ok' => false, 'error' => $e];
}

/** Maps every uncaught problem to the consistent JSON error shape. Never leaks SQL or secrets. */
function handle_exception(Throwable $e) {
    if ($e instanceof ApiException) {
        send_json($e->status, error_body($e->errCode, $e->getMessage(), $e->details));
    }
    if ($e instanceof DbUnavailable) {
        send_json(503, error_body('database_unavailable', 'The database is unavailable. Nothing was saved.'));
    }
    if ($e instanceof PDOException) {
        $driver = (int)($e->errorInfo[1] ?? 0);
        $conn   = (int)$e->getCode();
        if (in_array($driver, [2002, 2003, 2006, 2013], true) || in_array($conn, [1044, 1045, 1049, 2002, 2003, 2006, 2013], true)) {
            $GLOBALS['__db_down'] = true;
            send_json(503, error_body('database_unavailable', 'The database is unavailable. Nothing was saved.'));
        }
        if ($driver === 1205) {
            send_json(504, error_body('database_timeout', 'The database timed out. Nothing was saved; please retry.'));
        }
        error_log('[santa-api] PDO error ' . $driver . ': ' . $e->getMessage());
        send_json(500, error_body('database_error', 'A database error occurred. Nothing was saved.'));
    }
    error_log('[santa-api] ' . get_class($e) . ': ' . $e->getMessage());
    send_json(500, error_body('internal_error', 'Unexpected server error.'));
}

/** Call first in every endpoint file. Installs error handling and records a system metric. */
function endpoint(string $name): void {
    $GLOBALS['__endpoint'] = $name;
    $GLOBALS['__t0'] = microtime(true);
    set_exception_handler('handle_exception');
    register_shutdown_function(function () {
        try {
            if (!empty($GLOBALS['__db_down']) || is_file(__DIR__ . '/../.simulate_db_down')) return;
            $ms = (int)round((microtime(true) - $GLOBALS['__t0']) * 1000);
            $st = http_response_code() ?: 200;
            db()->prepare('INSERT INTO system_metrics (endpoint, http_status, duration_ms) VALUES (?, ?, ?)')
                ->execute([$GLOBALS['__endpoint'], $st, $ms]);
        } catch (Throwable $e) { /* metrics are best-effort */ }
    });
}

/* ---------- request helpers ---------- */
function require_method(string $method): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        header('Allow: ' . $method);
        fail(405, 'method_not_allowed', "Use $method for this endpoint.");
    }
}
function read_json(): array {
    $ct = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($ct, 'application/json') !== 0) {
        fail(415, 'unsupported_media_type', 'Send Content-Type: application/json.');
    }
    $raw = file_get_contents('php://input');
    if ($raw === false || strlen($raw) > 262144) fail(413, 'payload_too_large', 'Request body is too large.');
    try {
        $d = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        fail(400, 'malformed_json', 'Request body is not valid JSON.');
    }
    if (!is_array($d) || ($d !== [] && array_values($d) === $d)) {
        fail(400, 'invalid_body', 'The JSON body must be an object.');
    }
    return $d;
}

/* ---------- validators: strict, no silent coercion ---------- */
function v_int($v, string $field, int $min, int $max): int {
    if (!is_int($v)) fail(422, 'validation_failed', "$field must be an integer.", ['field' => $field]);
    if ($v < $min || $v > $max) fail(422, 'validation_failed', "$field must be between $min and $max.", ['field' => $field]);
    return $v;
}
function v_int_in($v, string $field, array $allowed): int {
    if (!is_int($v) || !in_array($v, $allowed, true)) {
        fail(422, 'validation_failed', "$field must be one of: " . implode(', ', $allowed) . '.', ['field' => $field]);
    }
    return $v;
}
function v_str($v, string $field, int $min, int $max, bool $bytes = false): string {
    if (!is_string($v)) fail(422, 'validation_failed', "$field must be a string.", ['field' => $field]);
    $len = ($bytes || !function_exists('mb_strlen')) ? strlen($v) : mb_strlen($v, 'UTF-8');
    if ($len < $min || $len > $max) fail(422, 'validation_failed', "$field must be $min-$max characters.", ['field' => $field]);
    return $v;
}
function v_enum($v, string $field, array $allowed): string {
    if (!is_string($v) || !in_array($v, $allowed, true)) {
        fail(422, 'validation_failed', "$field must be one of: " . implode(', ', $allowed) . '.', ['field' => $field]);
    }
    return $v;
}
function v_move_log($log, int $min = 0): array {
    if (!is_array($log) || $log !== array_values($log) || count($log) < $min || count($log) > MAX_MOVES) {
        fail(422, 'validation_failed', "move_log must be a list of $min-" . MAX_MOVES . ' integers.', ['field' => 'move_log']);
    }
    foreach ($log as $t) if (!is_int($t)) fail(422, 'validation_failed', 'move_log must contain only integers.', ['field' => 'move_log']);
    return $log;
}
function v_token($v): string {
    if (!is_string($v) || !preg_match('/^[a-f0-9]{32}$/', $v)) {
        fail(422, 'validation_failed', 'run_token must be a 32-character hex string.', ['field' => 'run_token']);
    }
    return $v;
}
function v_query_int(string $name, int $min, int $max, ?int $default = null): int {
    $raw = $_GET[$name] ?? null;
    if ($raw === null || $raw === '') {
        if ($default !== null) return $default;
        fail(422, 'validation_failed', "$name is required.", ['field' => $name]);
    }
    if (!is_string($raw) || !preg_match('/^\d{1,9}$/', $raw)) fail(422, 'validation_failed', "$name must be an integer.", ['field' => $name]);
    $n = (int)$raw;
    if ($n < $min || $n > $max) fail(422, 'validation_failed', "$name must be between $min and $max.", ['field' => $name]);
    return $n;
}

/* ---------- database ---------- */
function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    // App-scoped outage drill (F1): create api/.simulate_db_down to simulate; delete it to recover.
    if (is_file(__DIR__ . '/../.simulate_db_down')) {
        $GLOBALS['__db_down'] = true;
        throw new DbUnavailable('Simulated outage');
    }
    $dsn = 'mysql:host=' . cfg('DB_HOST', 'localhost') . ';dbname=' . cfg('DB_NAME', '') . ';charset=utf8mb4';
    $pdo = new PDO($dsn, cfg('DB_USER', ''), cfg('DB_PASS', ''), [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 5,
    ]);
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 5');
    return $pdo;
}
/** Runs $fn(PDO) in a transaction; any exception rolls everything back. */
function tx(callable $fn) {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $r = $fn($pdo);
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/* ---------- authentication (server-side PHP session) ---------- */
function start_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name('santa_sid');
    session_set_cookie_params([
        'lifetime' => 0, 'path' => '/', 'httponly' => true,
        'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']),
    ]);
    session_start();
}
function login_user(int $uid): void {
    start_session();
    session_regenerate_id(true);
    $_SESSION['uid'] = $uid;
}
function require_auth(): int {
    start_session();
    if (empty($_SESSION['uid'])) fail(401, 'unauthenticated', 'Log in first.');
    return (int)$_SESSION['uid'];
}
