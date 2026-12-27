<?php
declare(strict_types=1);
ini_set('display_errors', '0');
$config = require is_file(__DIR__.'/config.php') ? __DIR__.'/config.php' : __DIR__.'/config.example.php';

header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

function db(): PDO {
    global $config;
    static $pdo;
    if (!$pdo) {
        $pdo = new PDO($config['db_dsn'], $config['db_user'], $config['db_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
    }
    return $pdo;
}
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }

function cookie_opts(int $expires): array {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/').'/';
    return ['expires' => $expires, 'path' => $path, 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict'];
}
function admin_session(): void {
    $o = cookie_opts(0); unset($o['expires']); $o['lifetime'] = 0;
    ini_set('session.use_strict_mode', '1');
    session_name('ca_admin');
    session_set_cookie_params($o);
    session_start();
    if (isset($_SESSION['seen']) && time() - $_SESSION['seen'] > 7200) $_SESSION = [];
    $_SESSION['seen'] = time();
}

/** true jika masih di bawah batas. IP hanya disimpan sebagai HMAC sementara. */
function allow(string $key, int $max, int $window): bool {
    global $config;
    $k = hash_hmac('sha256', $key, $config['app_key']);
    q('DELETE FROM rate_limits WHERE expires_at < NOW()');
    q('INSERT INTO rate_limits (bucket, hits, expires_at) VALUES (?, 1, NOW() + INTERVAL ? SECOND)
       ON DUPLICATE KEY UPDATE hits = hits + 1', [$k, $window]);
    return (int) q('SELECT hits FROM rate_limits WHERE bucket = ?', [$k])->fetchColumn() <= $max;
}

/** Identitas anonim berdasarkan cookie; hanya hash token yang disimpan. */
function member(): ?array {
    $t = $_COOKIE['ca_anon'] ?? '';
    if (!is_string($t) || strlen($t) !== 64) return null;
    return q('SELECT id, anonymous_code FROM anonymous_users WHERE session_token_hash = ?', [hash('sha256', $t)])->fetch() ?: null;
}
function create_member(): array {
    $token = bin2hex(random_bytes(32));
    for ($i = 0; $i < 10; $i++) {
        $code = 'ANON-'.random_int(10000, $i < 5 ? 99999 : 9999999);
        try {
            q('INSERT INTO anonymous_users (anonymous_code, session_token_hash) VALUES (?, ?)', [$code, hash('sha256', $token)]);
        } catch (PDOException $ex) {
            if ($ex->getCode() === '23000') continue;
            throw $ex;
        }
        setcookie('ca_anon', $token, cookie_opts(time() + 31536000));
        return ['id' => (int) db()->lastInsertId(), 'anonymous_code' => $code];
    }
    throw new RuntimeException('Gagal membuat kode');
}

// Di produksi (PROXY_SECRET diisi), hanya terima request yang diteruskan Vercel
$expected = trim((string) getenv('PROXY_SECRET'));
$received = trim($_SERVER['HTTP_X_ORIGIN_SECRET'] ?? '');
if (PHP_SAPI !== 'cli' && $expected !== '' && !hash_equals($expected, $received)) {
    error_log('secret ditolak: railway=' . strlen($expected) . ' diterima=' . strlen($received));
    http_response_code(403);
    exit;
}
/** IP pengunjung asli untuk rate limit; header proxy hanya dipercaya jika secret cocok. */
function client_ip(): string {
    $fwd = getenv('PROXY_SECRET') ? ($_SERVER['HTTP_X_VERCEL_FORWARDED_FOR'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '') : '';
    return trim(explode(',', $fwd)[0]) ?: $_SERVER['REMOTE_ADDR'];
}
