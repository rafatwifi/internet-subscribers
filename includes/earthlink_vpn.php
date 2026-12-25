<?php

/**
 * اتصال OpenVPN لإيرثلنك من إعدادات أدمن البوابة.
 * PHP 7.0.
 */

function earthlink_vpn_dir()
{
    return dirname(__DIR__) . '/storage/earthlink-vpn';
}

function earthlink_vpn_helper_path()
{
    return '/usr/local/sbin/isp-earthlink-vpn';
}

function earthlink_vpn_ensure_dir()
{
    $dir = earthlink_vpn_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    return is_dir($dir);
}

function earthlink_vpn_read_meta()
{
    $file = earthlink_vpn_dir() . '/meta.json';
    if (!is_file($file)) {
        return array();
    }
    $raw = @file_get_contents($file);
    $data = json_decode((string) $raw, true);
    return is_array($data) ? $data : array();
}

function earthlink_vpn_write_meta($data)
{
    if (!earthlink_vpn_ensure_dir() || !is_array($data)) {
        return false;
    }
    $file = earthlink_vpn_dir() . '/meta.json';
    $json = json_encode($data);
    if ($json === false) {
        return false;
    }
    return @file_put_contents($file, $json) !== false;
}

function earthlink_vpn_has_config()
{
    return is_file(earthlink_vpn_dir() . '/client.ovpn');
}

function earthlink_vpn_has_auth()
{
    $file = earthlink_vpn_dir() . '/auth.txt';
    if (!is_file($file)) {
        return false;
    }
    $raw = trim((string) @file_get_contents($file));
    return $raw !== '' && strpos($raw, "\n") !== false;
}

function earthlink_vpn_username()
{
    $meta = earthlink_vpn_read_meta();
    return isset($meta['username']) ? (string) $meta['username'] : '';
}

function earthlink_vpn_ovpn_safe($text)
{
    $text = (string) $text;
    if (stripos($text, 'remote ') === false || stripos($text, '<ca>') === false) {
        return false;
    }
    $blocked = array(
        'up ', 'down ', 'route-up', 'ipchange', 'client-connect', 'client-disconnect',
        'learn-address', 'auth-user-pass-verify', 'tls-verify', 'plugin ', 'script-security',
    );
    $lines = preg_split('/\r\n|\n|\r/', $text);
    foreach ($lines as $line) {
        $trim = strtolower(trim($line));
        if ($trim === '' || $trim[0] === '#' || $trim[0] === ';') {
            continue;
        }
        foreach ($blocked as $bad) {
            if (strpos($trim, $bad) === 0) {
                return false;
            }
        }
    }
    return true;
}

function earthlink_vpn_save_upload($tmpPath)
{
    if (!is_uploaded_file($tmpPath) && !is_file($tmpPath)) {
        return array(false, 'ملف غير صالح');
    }
    $size = @filesize($tmpPath);
    if ($size === false || $size < 40 || $size > 262144) {
        return array(false, 'حجم ملف OVPN غير مقبول');
    }
    $text = (string) @file_get_contents($tmpPath);
    if (!earthlink_vpn_ovpn_safe($text)) {
        return array(false, 'ملف OVPN غير مقبول');
    }
    if (!earthlink_vpn_ensure_dir()) {
        return array(false, 'تعذر حفظ الملف');
    }
    $dest = earthlink_vpn_dir() . '/client.ovpn';
    if (@file_put_contents($dest, $text) === false) {
        return array(false, 'تعذر حفظ الملف');
    }
    @chmod($dest, 0660);
    $meta = earthlink_vpn_read_meta();
    $meta['config_name'] = 'client.ovpn';
    $meta['config_at'] = date('Y-m-d H:i:s');
    earthlink_vpn_write_meta($meta);
    return array(true, '');
}

function earthlink_vpn_save_auth($username, $password)
{
    $username = trim((string) $username);
    $password = (string) $password;
    if ($username === '' || $password === '') {
        return false;
    }
    if (!earthlink_vpn_ensure_dir()) {
        return false;
    }
    $file = earthlink_vpn_dir() . '/auth.txt';
    if (@file_put_contents($file, $username . "\n" . $password . "\n") === false) {
        return false;
    }
    @chmod($file, 0660);
    $meta = earthlink_vpn_read_meta();
    $meta['username'] = $username;
    $meta['auth_at'] = date('Y-m-d H:i:s');
    earthlink_vpn_write_meta($meta);
    return true;
}

function earthlink_vpn_helper($action)
{
    $action = (string) $action;
    if (!in_array($action, array('start', 'stop', 'status', 'watchdog'), true)) {
        return array('ok' => false, 'connected' => false, 'error' => 'bad_action');
    }
    $bin = earthlink_vpn_helper_path();
    if (!is_file($bin)) {
        return array('ok' => false, 'connected' => false, 'error' => 'helper_missing');
    }
    $out = array();
    $code = 0;
    @exec('sudo -n ' . escapeshellarg($bin) . ' ' . escapeshellarg($action) . ' 2>&1', $out, $code);
    $raw = trim(implode("\n", $out));
    $json = json_decode($raw, true);
    if (!is_array($json)) {
        return array(
            'ok' => false,
            'connected' => false,
            'error' => $raw !== '' ? $raw : 'helper_failed',
        );
    }
    return $json;
}

function earthlink_vpn_status()
{
    $st = earthlink_vpn_helper('status');
    $st['has_config'] = earthlink_vpn_has_config();
    $st['has_auth'] = earthlink_vpn_has_auth();
    $st['username'] = earthlink_vpn_username();
    $meta = earthlink_vpn_read_meta();
    $st['config_at'] = isset($meta['config_at']) ? (string) $meta['config_at'] : '';
    return $st;
}

function earthlink_vpn_is_up()
{
    return is_dir('/sys/class/net/tun0');
}

function earthlink_vpn_company_id($pdo)
{
    if (!$pdo) {
        return 0;
    }
    try {
        $id = $pdo->query(
            "SELECT id FROM platform_companies
             WHERE provider_type = 'earthlink'
             ORDER BY id ASC LIMIT 1"
        )->fetchColumn();
        return (int) $id;
    } catch (Exception $e) {
        return 0;
    }
}

function earthlink_vpn_companies_url($pdo)
{
    $id = earthlink_vpn_company_id($pdo);
    return $id > 0 ? ('companies.php?id=' . $id) : 'companies.php';
}
