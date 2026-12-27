<?php
// Buat admin atau ganti password: php bin/admin.php [username] [password]
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../app/lib.php';
$user = $argv[1] ?? 'admin';
$pass = $argv[2] ?? bin2hex(random_bytes(8));
if (strlen($pass) < 10) exit("Password minimal 10 karakter.\n");
q('INSERT INTO admins (username, password) VALUES (?, ?) ON DUPLICATE KEY UPDATE password = VALUES(password)', [$user, password_hash($pass, PASSWORD_DEFAULT)]);
echo "Username: $user\nPassword: $pass\n";
