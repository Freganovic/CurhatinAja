<?php
require __DIR__.'/../app/lib.php';
header('Content-Type: application/json; charset=utf-8');

function out(array $d = [], int $code = 200): void { http_response_code($code); echo json_encode($d + ['ok' => $code < 400]); exit; }
function fail(string $m, int $code = 400): void { out(['error' => $m], $code); }
function text($v): string {
    $v = is_string($v) ? trim($v) : '';
    if ($v === '' || !mb_check_encoding($v, 'UTF-8') || mb_strlen($v) > 2000) fail('Pesan harus berisi 1–2000 karakter.', 422);
    return $v;
}
/** Pesan baru setelah $after, plus ID terakhir milik $me yang sudah dibaca. */
function thread(int $cid, int $after, string $me): array {
    $rows = q('SELECT id, sender_type, message, created_at FROM messages WHERE conversation_id = ? AND id > ? ORDER BY id LIMIT 200', [$cid, $after])->fetchAll();
    foreach ($rows as &$r) $r['created_at'] = str_replace(' ', 'T', $r['created_at']).'Z';
    return ['messages' => $rows, 'more' => count($rows) === 200,
        'read_upto' => (int) q('SELECT MAX(id) FROM messages WHERE conversation_id = ? AND sender_type = ? AND is_read = 1', [$cid, $me])->fetchColumn()];
}
function add(int $cid, string $who, string $msg): void {
    q('INSERT INTO messages (conversation_id, sender_type, message) VALUES (?, ?, ?)', [$cid, $who, $msg]);
    q("UPDATE conversations SET last_message_at = NOW(), status = 'active', {$who}_typing_at = NULL WHERE id = ?", [$cid]);
}

try {
    // Header khusus memicu preflight CORS, sehingga situs lain tidak bisa memalsukan request
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') fail('Permintaan ditolak.', 403);
    $in = json_decode(file_get_contents('php://input', false, null, 0, 20000), true) ?: [];
    $action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
    $after = max(0, (int) ($in['after'] ?? 0));

    if (strncmp($action, 'm_', 2) === 0) {
        $u = member();
        if ($action === 'm_init') {
            if (!$u) {
                if (!allow('new|'.$_SERVER['REMOTE_ADDR'], 30, 3600)) fail('Terlalu banyak permintaan. Coba lagi nanti.', 429);
                $u = create_member();
            }
            out(['code' => $u['anonymous_code']]);
        }
        if (!$u) fail('Sesi tidak ditemukan. Muat ulang halaman.', 401);
        // Conversation selalu dicari dari cookie, tidak pernah dari input klien
        $cid = (int) q('SELECT id FROM conversations WHERE anonymous_user_id = ?', [$u['id']])->fetchColumn();
        if ($action === 'm_send') {
            $msg = text($in['message'] ?? null);
            if (!allow('msg|'.$u['id'], 20, 60)) fail('Terlalu cepat. Tunggu sebentar ya.', 429);
            if (!$cid) {
                q('INSERT INTO conversations (anonymous_user_id) VALUES (?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)', [$u['id']]);
                $cid = (int) db()->lastInsertId();
            }
            add($cid, 'member', $msg);
            out();
        }
        if ($action === 'm_typing') { q('UPDATE conversations SET member_typing_at = NOW() WHERE id = ?', [$cid]); out(); }
        if ($action === 'm_sync') {
            if (!$cid) out(['cid' => 0, 'messages' => []]);
            q('UPDATE conversations SET member_seen_at = NOW() WHERE id = ?', [$cid]);
            if (!empty($in['read'])) q("UPDATE messages SET is_read = 1 WHERE conversation_id = ? AND sender_type = 'admin' AND is_read = 0", [$cid]);
            $typing = (bool) q('SELECT admin_typing_at > NOW() - INTERVAL 5 SECOND FROM conversations WHERE id = ?', [$cid])->fetchColumn();
            out(['cid' => $cid, 'typing' => $typing] + thread($cid, $after, 'member'));
        }
        fail('Aksi tidak dikenal.', 404);
    }

    admin_session();
    if ($action === 'a_me') { out(['csrf' => empty($_SESSION['admin']) ? null : $_SESSION['csrf']]); }
    if ($action === 'a_login') {
        if (!allow('login|'.$_SERVER['REMOTE_ADDR'], 5, 900)) fail('Terlalu banyak percobaan. Coba lagi dalam 15 menit.', 429);
        $a = q('SELECT id, password FROM admins WHERE username = ?', [trim((string) ($in['username'] ?? ''))])->fetch();
        $hash = $a['password'] ?? password_hash('dummy', PASSWORD_DEFAULT);
        if (!password_verify((string) ($in['password'] ?? ''), $hash) || !$a) fail('Username atau password salah.', 403);
        session_regenerate_id(true);
        $_SESSION['admin'] = $a['id']; $_SESSION['csrf'] = bin2hex(random_bytes(32));
        out(['csrf' => $_SESSION['csrf']]);
    }
    $ok = !empty($_SESSION['admin']) && hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF'] ?? '');
    if ($ok && $action === 'a_logout') { $_SESSION = []; session_destroy(); out(); }
    session_write_close(); // agar polling tidak saling mengunci
    if (!$ok) fail('Sesi admin berakhir. Silakan login lagi.', 401);

    if ($action === 'a_list') {
        $status = ($in['status'] ?? '') === 'archived' ? 'archived' : 'active';
        $s = addcslashes(substr(is_string($in['q'] ?? null) ? $in['q'] : '', 0, 30), '%_\\');
        out(['items' => q("SELECT c.id, u.anonymous_code code, c.status,
              CONCAT(REPLACE(c.last_message_at, ' ', 'T'), 'Z') at,
              COALESCE(c.member_seen_at > NOW() - INTERVAL 30 SECOND, 0) online,
              (SELECT LEFT(message, 60) FROM messages WHERE conversation_id = c.id ORDER BY id DESC LIMIT 1) preview,
              (SELECT COUNT(*) FROM messages WHERE conversation_id = c.id AND sender_type = 'member' AND is_read = 0) unread
            FROM conversations c JOIN anonymous_users u ON u.id = c.anonymous_user_id
            WHERE c.status = ? AND u.anonymous_code LIKE ? ORDER BY c.last_message_at DESC LIMIT 200", [$status, "%$s%"])->fetchAll()]);
    }
    if ($action === 'a_readall') { q("UPDATE messages SET is_read = 1 WHERE sender_type = 'member' AND is_read = 0"); out(); }

    $cid = (int) ($in['id'] ?? 0);
    if (!q('SELECT 1 FROM conversations WHERE id = ?', [$cid])->fetchColumn()) fail('Percakapan tidak ditemukan.', 404);
    switch ($action) {
        case 'a_thread':
            if (!empty($in['read'])) q("UPDATE messages SET is_read = 1 WHERE conversation_id = ? AND sender_type = 'member' AND is_read = 0", [$cid]);
            $typing = (bool) q('SELECT member_typing_at > NOW() - INTERVAL 5 SECOND FROM conversations WHERE id = ?', [$cid])->fetchColumn();
            out(['cid' => $cid, 'typing' => $typing] + thread($cid, $after, 'admin'));
        case 'a_send': add($cid, 'admin', text($in['message'] ?? null)); out();
        case 'a_typing': q('UPDATE conversations SET admin_typing_at = NOW() WHERE id = ?', [$cid]); out();
        case 'a_status':
            q('UPDATE conversations SET status = ? WHERE id = ?', [($in['status'] ?? '') === 'archived' ? 'archived' : 'active', $cid]); out();
        case 'a_delete': q('DELETE FROM conversations WHERE id = ?', [$cid]); out();
        default: fail('Aksi tidak dikenal.', 404);
    }
} catch (Throwable $ex) {
    error_log('CurhatinAja: '.get_class($ex).' '.$ex->getCode()); // tanpa isi pesan atau token
    fail('Terjadi kesalahan di server.', 500);
}
