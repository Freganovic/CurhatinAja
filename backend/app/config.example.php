<?php
return [
    'db_dsn'  => getenv('DB_DSN')  ?: 'mysql:host=127.0.0.1;dbname=curhatinaja;charset=utf8mb4',
    'db_user' => getenv('DB_USER') ?: 'root',
    'db_pass' => getenv('DB_PASS') ?: '',
    // Ganti dengan string acak panjang (dipakai menyamarkan kunci rate limit)
    'app_key' => getenv('APP_KEY') ?: 'GANTI-DENGAN-STRING-ACAK',
];
