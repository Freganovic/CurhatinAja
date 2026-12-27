<?php
// Membuat tabel (aman dijalankan berulang)
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../app/lib.php';
foreach (array_filter(array_map('trim', explode(';', file_get_contents(__DIR__.'/../database/schema.sql')))) as $sql) db()->exec($sql);
echo "Skema siap.\n";
