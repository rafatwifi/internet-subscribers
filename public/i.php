<?php

$ip = isset($_GET['ip']) ? trim((string) $_GET['ip']) : '';
if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'not found';
    exit;
}

header('Cache-Control: no-store');
header('Location: http://' . $ip . '/', true, 302);
exit;
