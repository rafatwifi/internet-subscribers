<?php

require_once __DIR__ . '/../includes/bootstrap.php';
require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
$count = 0;
$title = 'البوابة';
$body = '';
if ($tid > 0 && isset($pdo)) {
    try {
        if (is_file(__DIR__ . '/../includes/cpe_check.php')) {
            require_once __DIR__ . '/../includes/cpe_check.php';
        }
        if (function_exists('cpe_alert_rows')) {
            $rows = cpe_alert_rows($pdo, $tid);
            $count = is_array($rows) ? count($rows) : 0;
        }
    } catch (Exception $e) {
        $count = 0;
    }
}
if ($count > 0) {
    $title = 'تنبيه البوابة';
    $body = $count === 1 ? 'عندك تنبيه واحد يحتاج متابعة' : ('عندك ' . $count . ' تنبيهات تحتاج متابعة');
}
echo json_encode(array(
    'ok' => true,
    'count' => $count,
    'title' => $title,
    'body' => $body,
));
