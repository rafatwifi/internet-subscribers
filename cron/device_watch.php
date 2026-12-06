<?php

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/device_watch.php';

@set_time_limit(0);
if (isset($pdo, $config)) {
    device_watch_cron_slice($pdo, $config);
}
