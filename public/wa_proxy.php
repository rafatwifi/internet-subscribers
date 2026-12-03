<?php

/**
 * Proxy WhatsApp gateway so browser never hits CORS / blocked LAN from mixed origins.
 * usage: wa_proxy.php?action=status|qr|logout|check
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_login();

if (function_exists('app_session_close')) {
    app_session_close();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$action = isset($_GET['action']) ? (string) $_GET['action'] : 'status';
$allowed = array('status', 'qr', 'logout', 'check');
if (!in_array($action, $allowed, true)) {
    http_response_code(400);
    echo json_encode(array('success' => false, 'error' => 'bad action'));
    exit;
}

$wa = isset($config['whatsapp']) ? $config['whatsapp'] : array();
$base = isset($wa['local_url']) ? rtrim((string) $wa['local_url'], '/') : '';
$key = isset($wa['local_key']) ? (string) $wa['local_key'] : '';
$sessionId = function_exists('whatsapp_session_id') ? whatsapp_session_id() : 'default';
$sessionQs = '&session=' . rawurlencode($sessionId);

if ($base === '' || strpos($base, 'http') !== 0) {
    http_response_code(502);
    echo json_encode(array(
        'success' => false,
        'ready' => false,
        'status' => 'gateway_down',
        'error' => 'عنوان بوابة واتساب غير مضبوط.',
    ));
    exit;
}

function wa_proxy_request($url, $method, $key, $timeout)
{
    $ch = curl_init($url);
    $opts = array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER => array(
            'X-Api-Key: ' . $key,
            'Accept: application/json',
        ),
    );
    if ($method === 'POST') {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = '{}';
        $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return array($raw, $code);
}

function wa_proxy_emit($payload, $http)
{
    http_response_code($http);
    echo json_encode($payload);
    exit;
}

function wa_proxy_down()
{
    wa_proxy_emit(array(
        'success' => false,
        'ready' => false,
        'has_qr' => false,
        'phone' => '',
        'session' => '',
        'status' => 'gateway_down',
        'qr_data_url' => null,
        'error' => 'بوابة واتساب متوقفة على جهاز الويندوز. الربط السابق محفوظ على الجهاز — شغّل start-gateway.bat وما تحتاج تمسح الرمز من جديد.',
    ), 502);
}

function wa_proxy_status_name($raw)
{
    $raw = trim((string) $raw);
    $ok = array('starting', 'connecting', 'qr_ready', 'qr_wait', 'reconnecting', 'connected', 'logout_cooldown', 'cert_expired', 'tls_retry');
    if (in_array($raw, $ok, true)) {
        return $raw;
    }
    if (strpos($raw, 'closed_') === 0 && preg_match('/^closed_[0-9]+$/', $raw)) {
        return $raw;
    }
    return 'connecting';
}

function wa_proxy_resolve_subscriber_id($pdo, $raw)
{
    $raw = trim((string) $raw);
    if ($raw === '' || !$pdo) {
        return 0;
    }
    if (ctype_digit($raw)) {
        $id = (int) $raw;
        return $id > 0 ? $id : 0;
    }
    try {
        $st = $pdo->prepare('SELECT id FROM subscribers WHERE sas_username = :u LIMIT 1');
        $st->execute(array(':u' => $raw));
        $id = (int) $st->fetchColumn();
        return $id > 0 ? $id : 0;
    } catch (Exception $e) {
        return 0;
    }
}

if ($action === 'check') {
    $phone = isset($_GET['phone']) ? (string) $_GET['phone'] : '';
    if ($phone === '' && isset($_POST['phone'])) {
        $phone = (string) $_POST['phone'];
    }
    $subRaw = '';
    if (isset($_GET['sub'])) {
        $subRaw = (string) $_GET['sub'];
    } elseif (isset($_GET['sid'])) {
        $subRaw = (string) $_GET['sid'];
    } elseif (isset($_POST['sub'])) {
        $subRaw = (string) $_POST['sub'];
    }
    if (!function_exists('whatsapp_check_number')) {
        wa_proxy_emit(array('success' => false, 'error' => 'check unavailable'), 500);
    }
    $result = whatsapp_check_number($wa, $phone, $sessionId);
    if (!empty($result['success']) && isset($pdo) && $pdo && $subRaw !== '' && function_exists('wa_apply_phone_check_result')) {
        $sid = wa_proxy_resolve_subscriber_id($pdo, $subRaw);
        if ($sid > 0 && function_exists('user_can_access_subscriber') && user_can_access_subscriber($pdo, $sid)) {
            wa_apply_phone_check_result($pdo, $sid, $phone, !empty($result['exists']));
            if (!empty($GLOBALS['wa_phone_check_extra']) && is_array($GLOBALS['wa_phone_check_extra'])) {
                $result['welcome'] = !empty($GLOBALS['wa_phone_check_extra']['welcome']) ? 1 : 0;
                $result['queued'] = isset($GLOBALS['wa_phone_check_extra']['queued']) ? (int) $GLOBALS['wa_phone_check_extra']['queued'] : 0;
            }
        }
    }
    $http = !empty($result['success']) ? 200 : (isset($result['code']) && $result['code'] === 'gateway_down' ? 502 : 400);
    wa_proxy_emit($result, $http);
}

list($raw, $code) = wa_proxy_request(
    $base . '/status?key=' . rawurlencode($key) . $sessionQs,
    'GET',
    $key,
    8
);
if ($raw === false || $code === 0) {
    wa_proxy_down();
}
$decoded = json_decode($raw, true);
if (!is_array($decoded)) {
    wa_proxy_down();
}

$echoed = isset($decoded['session']) ? (string) $decoded['session'] : '';
if ($echoed === '' || $echoed !== (string) $sessionId) {
    wa_proxy_emit(array(
        'success' => true,
        'ready' => false,
        'has_qr' => false,
        'phone' => '',
        'session' => '',
        'status' => 'need_link',
        'qr_data_url' => null,
    ), 200);
}

if ($action === 'logout') {
    $urlPost = $base . '/logout?key=' . rawurlencode($key) . $sessionQs;
    list($lraw, $lcode) = wa_proxy_request($urlPost, 'POST', $key, 12);
    if ($lraw === false || $lcode >= 400 || $lcode === 0) {
        list($lraw, $lcode) = wa_proxy_request($urlPost, 'GET', $key, 12);
    }
    $logout = is_string($lraw) ? json_decode($lraw, true) : null;
    if (is_array($logout)) {
        if (!isset($logout['session']) || (string) $logout['session'] !== (string) $sessionId) {
            $logout['session'] = $sessionId;
        }
        wa_proxy_emit($logout, 200);
    }
    wa_proxy_emit(array(
        'success' => true,
        'session' => $sessionId,
        'message' => 'Logout requested. Waiting for QR...',
    ), 200);
}

$registered = !empty($decoded['registered']);
$qrAge = isset($decoded['qr_age_ms']) ? (int) $decoded['qr_age_ms'] : 0;
if (!empty($decoded['ready'])) {
    wa_proxy_emit(array(
        'success' => true,
        'ready' => true,
        'has_qr' => false,
        'phone' => isset($decoded['phone']) ? (string) $decoded['phone'] : '',
        'session' => $sessionId,
        'status' => 'connected',
        'registered' => true,
        'qr_age_ms' => 0,
        'qr_left_ms' => 0,
        'qr_ttl_ms' => 20000,
        'qr_data_url' => null,
    ), 200);
}
/* status فقط: جلسة محفوظة بدون اتصال = إعادة ربط. طلب qr يكمل لجلب الصورة إن وجدت */
if ($registered && $action !== 'qr') {
    wa_proxy_emit(array(
        'success' => true,
        'ready' => false,
        'has_qr' => false,
        'phone' => '',
        'session' => $sessionId,
        'status' => 'reconnecting',
        'registered' => true,
        'qr_age_ms' => 0,
        'qr_left_ms' => 0,
        'qr_ttl_ms' => 20000,
        'qr_data_url' => null,
    ), 200);
}

$gwStatus = wa_proxy_status_name(isset($decoded['status']) ? $decoded['status'] : '');
$qrImage = null;
$hasQr = !empty($decoded['has_qr']);
$qrLeftMs = isset($decoded['qr_left_ms']) ? (int) $decoded['qr_left_ms'] : null;
$qrTtlMs = isset($decoded['qr_ttl_ms']) ? (int) $decoded['qr_ttl_ms'] : 20000;

if ($action === 'qr') {
    list($qraw, $qcode) = wa_proxy_request(
        $base . '/qr?key=' . rawurlencode($key) . $sessionQs,
        'GET',
        $key,
        8
    );
    $qr = is_string($qraw) ? json_decode($qraw, true) : null;
    if (is_array($qr)) {
        $qEcho = isset($qr['session']) ? (string) $qr['session'] : '';
        if ($qEcho === (string) $sessionId) {
            if (!empty($qr['registered'])) {
                $registered = true;
            }
            if (isset($qr['qr_age_ms'])) {
                $qrAge = (int) $qr['qr_age_ms'];
            }
            if (!empty($qr['ready'])) {
                wa_proxy_emit(array(
                    'success' => true,
                    'ready' => true,
                    'has_qr' => false,
                    'phone' => isset($qr['phone']) ? (string) $qr['phone'] : '',
                    'session' => $sessionId,
                    'status' => 'connected',
                    'registered' => true,
                    'qr_age_ms' => 0,
                    'qr_data_url' => null,
                ), 200);
            }
            if (!empty($qr['registered'])) {
                wa_proxy_emit(array(
                    'success' => true,
                    'ready' => false,
                    'has_qr' => false,
                    'phone' => '',
                    'session' => $sessionId,
                    'status' => 'reconnecting',
                    'registered' => true,
                    'qr_age_ms' => 0,
                    'qr_data_url' => null,
                ), 200);
            }
            if (isset($qr['qr_left_ms'])) {
                $qrLeftMs = (int) $qr['qr_left_ms'];
            }
            if (isset($qr['qr_ttl_ms'])) {
                $qrTtlMs = (int) $qr['qr_ttl_ms'];
            }
            $qrFresh = !empty($qr['qr_data_url']) && ($qrAge <= 0 || $qrAge <= 45000);
            if ($qrFresh) {
                $qrImage = $qr['qr_data_url'];
                $hasQr = true;
                $gwStatus = 'qr_ready';
                $registered = false;
            } elseif (isset($qr['status'])) {
                $gwStatus = wa_proxy_status_name($qr['status']);
                if ($gwStatus === 'qr_ready') {
                    $gwStatus = 'qr_wait';
                }
            }
        }
    }
}

$out = array(
    'success' => true,
    'ready' => false,
    'has_qr' => $hasQr,
    'phone' => '',
    'session' => $sessionId,
    'status' => $gwStatus,
    'registered' => $registered ? true : false,
    'qr_age_ms' => $qrAge,
    'qr_ttl_ms' => $qrTtlMs > 0 ? $qrTtlMs : 20000,
    'qr_data_url' => $qrImage,
);
if ($qrLeftMs !== null) {
    $out['qr_left_ms'] = max(0, (int) $qrLeftMs);
} elseif ($qrImage) {
    $ttl = $out['qr_ttl_ms'];
    $out['qr_left_ms'] = max(0, $ttl - max(0, $qrAge));
}
wa_proxy_emit($out, 200);
