<?php

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/cpe_check.php';
require_once __DIR__ . '/../includes/devices.php';

$lockPath = dirname(__DIR__) . '/storage/cache/cpe_watch.lock';
$lockDir = dirname($lockPath);
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0775, true);
}
$lock = @fopen($lockPath, 'c');
if (!$lock || !@flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

@set_time_limit(50);
if (isset($pdo, $config) && function_exists('cpe_check_slice')) {
    // اتصال جديد أولاً، ثم كل ساعة من بداية الجلسة
    cpe_check_slice($pdo, $config, 10);
}

flock($lock, LOCK_UN);
fclose($lock);
