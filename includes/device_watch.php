<?php

function device_watch_ensure($pdo)
{
    static $done = false;
    if ($done || !$pdo) {
        return;
    }
    $done = true;
    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS device_watch (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT UNSIGNED NOT NULL,
                user_id INT UNSIGNED NOT NULL,
                name VARCHAR(120) NOT NULL DEFAULT "",
                ip VARCHAR(45) NOT NULL DEFAULT "",
                kind VARCHAR(20) NOT NULL DEFAULT "link",
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                last_up TINYINT(1) NULL DEFAULT NULL,
                last_check_at DATETIME NULL DEFAULT NULL,
                created_at DATETIME NOT NULL,
                INDEX idx_dw_user (tenant_id, user_id),
                INDEX idx_dw_due (enabled, last_check_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS device_watch_pref (
                tenant_id INT UNSIGNED NOT NULL,
                user_id INT UNSIGNED NOT NULL,
                active TINYINT(1) NOT NULL DEFAULT 0,
                dest VARCHAR(10) NOT NULL DEFAULT "group",
                phone VARCHAR(20) NOT NULL DEFAULT "",
                group_jid VARCHAR(80) NOT NULL DEFAULT "",
                group_name VARCHAR(120) NOT NULL DEFAULT "",
                PRIMARY KEY (tenant_id, user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    } catch (Exception $e) {
    }
    foreach (array(
        'site' => 'ALTER TABLE device_watch ADD COLUMN site VARCHAR(120) NOT NULL DEFAULT "" AFTER name',
        'pending_up' => 'ALTER TABLE device_watch ADD COLUMN pending_up TINYINT(1) NULL DEFAULT NULL AFTER last_up',
        'pending_at' => 'ALTER TABLE device_watch ADD COLUMN pending_at DATETIME NULL DEFAULT NULL AFTER pending_up',
        'up_at' => 'ALTER TABLE device_watch ADD COLUMN up_at DATETIME NULL DEFAULT NULL AFTER pending_at',
        'interval_sec' => 'ALTER TABLE device_watch ADD COLUMN interval_sec INT UNSIGNED NULL DEFAULT NULL AFTER up_at',
        'timeout_ms' => 'ALTER TABLE device_watch ADD COLUMN timeout_ms INT UNSIGNED NULL DEFAULT NULL AFTER interval_sec',
        'notify_phones' => 'ALTER TABLE device_watch ADD COLUMN notify_phones TEXT NULL DEFAULT NULL AFTER timeout_ms',
        'notify_groups' => 'ALTER TABLE device_watch ADD COLUMN notify_groups TEXT NULL DEFAULT NULL AFTER notify_phones',
        'alert_hold' => 'ALTER TABLE device_watch ADD COLUMN alert_hold DATETIME NULL DEFAULT NULL AFTER notify_groups',
        'notified_up' => 'ALTER TABLE device_watch ADD COLUMN notified_up TINYINT(1) NULL DEFAULT NULL AFTER alert_hold',
    ) as $col => $sql) {
        try {
            $has = $pdo->query("SHOW COLUMNS FROM device_watch LIKE " . $pdo->quote($col))->fetch();
            if (!$has) {
                $pdo->exec($sql);
            }
        } catch (Exception $e) {
        }
    }
    try {
        $pdo->exec(
            'UPDATE device_watch
             SET notified_up = last_up
             WHERE notified_up IS NULL AND last_up IS NOT NULL'
        );
    } catch (Exception $e) {
    }
    foreach (array(
        'interval_sec' => 'ALTER TABLE device_watch_pref ADD COLUMN interval_sec INT UNSIGNED NOT NULL DEFAULT 60 AFTER group_name',
        'timeout_ms' => 'ALTER TABLE device_watch_pref ADD COLUMN timeout_ms INT UNSIGNED NOT NULL DEFAULT 1000 AFTER interval_sec',
        'targets' => 'ALTER TABLE device_watch_pref ADD COLUMN targets TEXT NULL DEFAULT NULL AFTER timeout_ms',
    ) as $col => $sql) {
        try {
            $has = $pdo->query("SHOW COLUMNS FROM device_watch_pref LIKE " . $pdo->quote($col))->fetch();
            if (!$has) {
                $pdo->exec($sql);
            }
        } catch (Exception $e) {
        }
    }
    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS device_watch_log (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                device_id INT UNSIGNED NOT NULL,
                tenant_id INT UNSIGNED NOT NULL,
                user_id INT UNSIGNED NOT NULL,
                state TINYINT(1) NOT NULL,
                started_at DATETIME NOT NULL,
                ended_at DATETIME NULL DEFAULT NULL,
                INDEX idx_dwl_dev (device_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS device_watch_site (
                tenant_id INT UNSIGNED NOT NULL,
                user_id INT UNSIGNED NOT NULL,
                site_key CHAR(32) NOT NULL,
                down_sent TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (tenant_id, user_id, site_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    } catch (Exception $e) {
    }
}

function device_watch_uid()
{
    if (!function_exists('current_admin')) {
        return 0;
    }
    $me = current_admin();
    return $me ? (int) $me['id'] : 0;
}

function device_watch_tid()
{
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    return $tid > 0 ? $tid : 1;
}

function device_watch_kinds()
{
    return array(
        'link' => 'لنك',
        'sector' => 'سكتر',
        'switch' => 'سويج',
        'router' => 'راوتر',
        'radio' => 'مرسلة',
    );
}

function device_watch_interval_text($sec)
{
    $sec = (int) $sec;
    if ($sec < 0) {
        $sec = 0;
    }
    $h = (int) floor($sec / 3600);
    $m = (int) floor(($sec % 3600) / 60);
    $s = $sec % 60;
    return sprintf('%02d:%02d:%02d', $h, $m, $s);
}

function device_watch_parse_interval($raw)
{
    $raw = trim((string) $raw);
    if (preg_match('/^(\d+):(\d+):(\d+)$/', $raw, $m)) {
        $sec = ((int) $m[1]) * 3600 + ((int) $m[2]) * 60 + (int) $m[3];
    } elseif (preg_match('/^(\d+):(\d+)$/', $raw, $m)) {
        $sec = ((int) $m[1]) * 60 + (int) $m[2];
    } elseif (preg_match('/^\d+$/', $raw)) {
        $sec = (int) $raw;
    } else {
        $sec = 60;
    }
    if ($sec < 15) {
        $sec = 15;
    }
    if ($sec > 3600) {
        $sec = 3600;
    }
    return $sec;
}

function device_watch_kind_from_label($label)
{
    $label = trim((string) $label);
    if ($label === '') {
        return 'link';
    }
    foreach (device_watch_kinds() as $key => $name) {
        if ($label === $key || $label === $name) {
            return $key;
        }
    }
    return 'link';
}

function device_watch_sheet_rows($path)
{
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $rows = array();
    if ($ext === 'xlsx' && class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($path) === true) {
            $shared = array();
            $ss = $zip->getFromName('xl/sharedStrings.xml');
            if ($ss && preg_match_all('/<t[^>]*>(.*?)<\/t>/s', $ss, $m)) {
                foreach ($m[1] as $t) {
                    $shared[] = html_entity_decode(strip_tags($t), ENT_QUOTES, 'UTF-8');
                }
            }
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();
            if ($sheet && preg_match_all('/<row[^>]*>(.*?)<\/row>/s', $sheet, $rm)) {
                foreach ($rm[1] as $rowXml) {
                    $cells = array();
                    if (preg_match_all('/<c([^>]*)>(.*?)<\/c>/s', $rowXml, $cm)) {
                        foreach ($cm[1] as $i => $attrs) {
                            $inner = $cm[2][$i];
                            $val = '';
                            if (strpos($attrs, 't="s"') !== false && preg_match('/<v>(\d+)<\/v>/', $inner, $vm)) {
                                $idx = (int) $vm[1];
                                $val = isset($shared[$idx]) ? $shared[$idx] : '';
                            } elseif (preg_match('/<v>(.*?)<\/v>/s', $inner, $vm)) {
                                $val = html_entity_decode($vm[1], ENT_QUOTES, 'UTF-8');
                            }
                            $cells[] = trim($val);
                        }
                    }
                    if ($cells) {
                        $rows[] = $cells;
                    }
                }
            }
        }
        return $rows;
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return array();
    }
    if (stripos($raw, '<table') !== false && preg_match_all('/<tr[^>]*>(.*?)<\/tr>/si', $raw, $rm)) {
        foreach ($rm[1] as $rowHtml) {
            if (!preg_match_all('/<t[dh][^>]*>(.*?)<\/t[dh]>/si', $rowHtml, $cm)) {
                continue;
            }
            $cells = array();
            foreach ($cm[1] as $cell) {
                $cells[] = trim(html_entity_decode(strip_tags($cell), ENT_QUOTES, 'UTF-8'));
            }
            if ($cells) {
                $rows[] = $cells;
            }
        }
        return $rows;
    }
    $fh = fopen($path, 'r');
    if (!$fh) {
        return array();
    }
    $bom = fread($fh, 3);
    if ($bom !== "\xEF\xBB\xBF") {
        rewind($fh);
    }
    while (($data = fgetcsv($fh)) !== false) {
        $rows[] = $data;
        if (count($rows) >= 5000) {
            break;
        }
    }
    fclose($fh);
    return $rows;
}

function device_watch_kind_label($kind)
{
    $all = device_watch_kinds();
    return isset($all[$kind]) ? $all[$kind] : $kind;
}

/**
 * الماستر عادة من جهة الشركة/برج ثاني (AP / MASTER).
 * السليف والسويج والسكتر مجموعة الوكيل — هم أساس قرار السايت داون.
 */
function device_watch_is_master($row)
{
    if (!is_array($row)) {
        return false;
    }
    $kind = strtolower(trim((string) (isset($row['kind']) ? $row['kind'] : '')));
    // السويج/السكتر/الراديو من جهة الوكيل دائماً
    if ($kind === 'switch' || $kind === 'sector' || $kind === 'radio' || $kind === 'router') {
        return false;
    }
    $name = trim((string) (isset($row['name']) ? $row['name'] : ''));
    if ($name === '') {
        return false;
    }
    $upper = strtoupper($name);
    if (preg_match('/(^|[^A-Z0-9])(MASTER|MASTR)([^A-Z0-9]|$)/', $upper)) {
        return true;
    }
    if (preg_match('/ماستر|ماسطر|مسطر/u', $name)) {
        return true;
    }
    // روابط PtP: AP = ماستر الشركة، ST = سليف الوكيل
    if ($kind === 'link' || $kind === '') {
        if (preg_match('/^AP([\s\-_]|$)/i', $name)) {
            return true;
        }
        if (preg_match('/(^|[^A-Z0-9])AP[\s\-_]/i', $upper) && !preg_match('/(^|[^A-Z0-9])ST[\s\-_]/i', $upper)) {
            // اسم مثل LINK-AP أو AP B1 بدون ST
            if (preg_match('/(?:^|[\s\-_])AP(?:$|[\s\-_0-9])/i', $name)) {
                return true;
            }
        }
    }
    return false;
}

function device_watch_filter_agent_peers($peers)
{
    $out = array();
    if (!is_array($peers)) {
        return $out;
    }
    foreach ($peers as $peer) {
        if (!device_watch_is_master($peer)) {
            $out[] = $peer;
        }
    }
    return $out;
}

function device_watch_known_sites($pdo, $tid, $uid)
{
    $map = array();
    try {
        $st = $pdo->prepare(
            'SELECT DISTINCT site FROM device_watch
             WHERE tenant_id = :t AND user_id = :u AND site IS NOT NULL AND site <> ""
             ORDER BY site ASC
             LIMIT 500'
        );
        $st->execute(array(':t' => (int) $tid, ':u' => (int) $uid));
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $s = trim((string) $row['site']);
            if ($s !== '') {
                $map[$s] = $s;
            }
        }
    } catch (Exception $e) {
    }
    try {
        $st2 = $pdo->prepare(
            'SELECT DISTINCT site FROM network_devices
             WHERE tenant_id = :t AND site IS NOT NULL AND site <> ""
             ORDER BY site ASC
             LIMIT 500'
        );
        $st2->execute(array(':t' => (int) $tid));
        while ($row = $st2->fetch(PDO::FETCH_ASSOC)) {
            $s = trim((string) $row['site']);
            if ($s !== '') {
                $map[$s] = $s;
            }
        }
    } catch (Exception $e) {
    }
    $out = array_values($map);
    natcasesort($out);
    return array_values($out);
}

function device_watch_pref($pdo, $tid, $uid)
{
    device_watch_ensure($pdo);
    $st = $pdo->prepare('SELECT * FROM device_watch_pref WHERE tenant_id = :t AND user_id = :u LIMIT 1');
    $st->execute(array(':t' => (int) $tid, ':u' => (int) $uid));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return array(
            'active' => 0,
            'dest' => 'group',
            'phone' => '',
            'group_jid' => '',
            'group_name' => '',
            'interval_sec' => 60,
            'timeout_ms' => 1000,
        );
    }
    return $row;
}

function device_watch_groups_cache_file($session)
{
    $safe = preg_replace('/[^a-z0-9_]+/i', '', (string) $session);
    if ($safe === '') {
        $safe = 'none';
    }
    return rtrim(sys_get_temp_dir(), '/\\') . '/isp_wa_groups_' . $safe . '.json';
}

function device_watch_groups_cache_read($session, $maxAge)
{
    $file = device_watch_groups_cache_file($session);
    if (!is_file($file)) {
        return array();
    }
    $old = json_decode((string) @file_get_contents($file), true);
    if (!is_array($old) || empty($old['groups']) || !is_array($old['groups'])) {
        return array();
    }
    if ($maxAge > 0 && (!isset($old['at']) || (time() - (int) $old['at']) > $maxAge)) {
        return array();
    }
    return $old['groups'];
}

function device_watch_groups($config, $session = '', $force = false)
{
    $wa = isset($config['whatsapp']) ? $config['whatsapp'] : array();
    $base = isset($wa['local_url']) ? rtrim((string) $wa['local_url'], '/') : '';
    $key = isset($wa['local_key']) ? (string) $wa['local_key'] : '';
    if ($session === '' && function_exists('whatsapp_session_id')) {
        $session = whatsapp_session_id();
    }
    if ($base === '' || $session === '') {
        return array();
    }
    if (!$force) {
        $fresh = device_watch_groups_cache_read($session, 20);
        if ($fresh) {
            return $fresh;
        }
    }
    $url = $base . '/groups?fresh=1&key=' . rawurlencode($key) . '&session=' . rawurlencode($session);
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_HTTPHEADER => array('X-Api-Key: ' . $key, 'X-Wa-Session: ' . $session),
    ));
    $raw = curl_exec($ch);
    curl_close($ch);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (is_array($data) && !empty($data['groups']) && is_array($data['groups'])) {
        if (empty($data['cached'])) {
            $file = device_watch_groups_cache_file($session);
            @file_put_contents($file, json_encode(array('at' => time(), 'groups' => $data['groups'])));
            @chmod($file, 0666);
        }
        return $data['groups'];
    }
    return device_watch_groups_cache_read($session, 0);
}

function device_watch_session_for($pdo, $uid)
{
    $uid = (int) $uid;
    if ($uid <= 0 || !$pdo || !function_exists('whatsapp_session_for_user_row')) {
        return function_exists('whatsapp_session_id') ? whatsapp_session_id() : '';
    }
    try {
        $st = $pdo->prepare('SELECT * FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $uid));
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $row = null;
    }
    if (!$row) {
        return function_exists('whatsapp_session_id') ? whatsapp_session_id() : '';
    }
    return whatsapp_session_for_user_row($row, $pdo);
}

function device_watch_send_group($config, $jid, $message, $session, $imageBin = '')
{
    $wa = isset($config['whatsapp']) ? $config['whatsapp'] : array();
    $base = isset($wa['local_url']) ? rtrim((string) $wa['local_url'], '/') : '';
    $key = isset($wa['local_key']) ? (string) $wa['local_key'] : '';
    $session = trim((string) $session);
    if ($base === '' || $jid === '' || $session === '') {
        return false;
    }
    $payload = array(
        'phone' => $jid,
        'message' => $message,
        'session' => $session,
    );
    if ($imageBin !== '') {
        $payload['image_b64'] = base64_encode($imageBin);
        $payload['caption'] = $message;
    }
    $ch = curl_init($base . '/send');
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'X-Api-Key: ' . $key,
            'X-Wa-Session: ' . $session,
        ),
        CURLOPT_POSTFIELDS => json_encode($payload),
    ));
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($raw !== false && $code >= 200 && $code < 300);
}

function device_watch_send_phone($config, $phone, $message, $session, $imageBin = '')
{
    $wa = isset($config['whatsapp']) ? $config['whatsapp'] : array();
    $base = isset($wa['local_url']) ? rtrim((string) $wa['local_url'], '/') : '';
    $key = isset($wa['local_key']) ? (string) $wa['local_key'] : '';
    $session = trim((string) $session);
    $phone = function_exists('normalize_phone') ? normalize_phone($phone) : trim((string) $phone);
    if ($base === '' || $phone === '' || $session === '') {
        return false;
    }
    $payload = array(
        'phone' => $phone,
        'message' => $message,
        'session' => $session,
    );
    if ($imageBin !== '') {
        $payload['image_b64'] = base64_encode($imageBin);
        $payload['caption'] = $message;
    }
    $ch = curl_init($base . '/send');
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'X-Api-Key: ' . $key,
            'X-Wa-Session: ' . $session,
        ),
        CURLOPT_POSTFIELDS => json_encode($payload),
    ));
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($raw !== false && $code >= 200 && $code < 300);
}

function device_watch_target_list($pref)
{
    if (!empty($pref['targets'])) {
        $list = json_decode((string) $pref['targets'], true);
        if (is_array($list) && $list) {
            return $list;
        }
    }
    $out = array();
    if (!empty($pref['group_jid'])) {
        $out[] = array(
            'type' => 'group',
            'id' => (string) $pref['group_jid'],
            'name' => isset($pref['group_name']) ? (string) $pref['group_name'] : '',
        );
    }
    if (!empty($pref['phone'])) {
        $out[] = array('type' => 'phone', 'phone' => (string) $pref['phone']);
    }
    return $out;
}

function device_watch_device_phones($row)
{
    if (!is_array($row) || empty($row['notify_phones'])) {
        return array();
    }
    $list = json_decode((string) $row['notify_phones'], true);
    if (!is_array($list)) {
        return array();
    }
    $out = array();
    foreach ($list as $phone) {
        $phone = trim((string) $phone);
        if ($phone !== '') {
            $out[] = $phone;
        }
    }
    return $out;
}

function device_watch_ip_url($ip)
{
    $ip = trim((string) $ip);
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return $ip;
    }
    return 'http://' . $ip;
}

function device_watch_fill_lines($tpl, $vars)
{
    $lines = preg_split("/\r\n|\n|\r/", (string) $tpl);
    if (!is_array($lines)) {
        $lines = array((string) $tpl);
    }
    $out = array();
    foreach ($lines as $line) {
        $hadVar = (bool) preg_match('/\{[A-Za-z0-9_]+\}/', $line);
        $filled = function_exists('tpl_fill') ? tpl_fill($line, $vars) : $line;
        if (trim($filled) === '') {
            if ($hadVar) {
                continue;
            }
            if ($out && end($out) === '') {
                continue;
            }
            $out[] = '';
            continue;
        }
        $out[] = rtrim($filled);
    }
    while ($out && end($out) === '') {
        array_pop($out);
    }
    return implode("\n", $out);
}

function device_watch_vars_from_row($row, $state, $when)
{
    $name = (is_array($row) && isset($row['name'])) ? trim((string) $row['name']) : '';
    $site = (is_array($row) && isset($row['site'])) ? trim((string) $row['site']) : '';
    $ip = (is_array($row) && isset($row['ip'])) ? trim((string) $row['ip']) : '';
    $kind = '';
    if (is_array($row) && isset($row['kind'])) {
        $kind = device_watch_kind_label((string) $row['kind']);
    }
    if ($state === 'up') {
        $stateText = '🟢 *اشتغال*';
    } elseif ($state === 'down') {
        $stateText = '🔴 *انطفاء*';
    } else {
        $stateText = '⏳ يتم التأكد';
    }
    return array(
        'name' => $name,
        'site' => $site,
        'ip' => $ip,
        'link' => device_watch_ip_url($ip),
        'time' => (string) $when,
        'state' => $stateText,
        'kind' => $kind,
    );
}

function device_watch_message($pdo, $userId, $case, $vars)
{
    $seeds = function_exists('wa_device_watch_seeds') ? wa_device_watch_seeds('ar') : array();
    $body = (isset($seeds[$case]['body'])) ? (string) $seeds[$case]['body'] : '';
    $pack = ($pdo && function_exists('user_wa_pack_get')) ? user_wa_pack_get($pdo, (int) $userId) : array();
    $templates = (isset($pack['templates']) && is_array($pack['templates'])) ? $pack['templates'] : array();
    $cases = (isset($pack['cases']) && is_array($pack['cases'])) ? $pack['cases'] : array();
    $key = $case;
    if (isset($cases[$case])) {
        $picked = trim((string) $cases[$case]);
        if ($picked === '' || $picked === '__none__') {
            return '';
        }
        $key = $picked;
    }
    if ($key !== '' && isset($templates[$key]) && is_array($templates[$key])) {
        if (array_key_exists('on', $templates[$key]) && empty($templates[$key]['on'])) {
            return '';
        }
        $custom = isset($templates[$key]['body']) ? trim((string) $templates[$key]['body']) : '';
        if ($custom !== '') {
            $body = (string) $templates[$key]['body'];
        }
    }
    if ($body === '') {
        return '';
    }
    // طبّق اسم الشركة/المكتب من إعدادات الحساب بدون تغيير القالب الأساسي
    if ($pdo && (int) $userId > 0 && function_exists('portal_setup_row') && function_exists('portal_setup_text_for_row')) {
        $setupRow = portal_setup_row($pdo, (int) $userId);
        if ($setupRow) {
            $body = portal_setup_text_for_row($body, $setupRow);
        }
    }
    return device_watch_fill_lines($body, is_array($vars) ? $vars : array());
}

function device_watch_send_alert($pdo, $config, $pref, $row, $case, $vars)
{
    $msg = device_watch_message($pdo, isset($pref['user_id']) ? (int) $pref['user_id'] : (int) $row['user_id'], $case, $vars);
    if ($msg === '') {
        return false;
    }
    // نص مرتب فقط — بدون صورة حتى يظهر كامل على التلفون والكمبيوتر بدون استهلاك ذاكرة
    return device_watch_notify($pdo, $config, $pref, $msg, $row, '') ? true : false;
}

function device_watch_card_meta($case)
{
    $up = ($case === 'device_watch_up' || $case === 'device_watch_site_up' || $case === 'device_watch_new');
    $site = ($case === 'device_watch_site_down' || $case === 'device_watch_site_up');
    if ($case === 'device_watch_site_down') {
        $title = 'SITE DOWN';
        $ar = 'السايت داون';
    } elseif ($case === 'device_watch_site_up') {
        $title = 'SITE LIVE';
        $ar = 'السايت لايف';
    } elseif ($case === 'device_watch_down') {
        $title = 'DOWN';
        $ar = 'داون';
    } elseif ($case === 'device_watch_new') {
        $title = 'NEW';
        $ar = 'جهاز جديد';
    } else {
        $title = 'LIVE';
        $ar = 'لايف';
    }
    if ($case === 'device_watch_new') {
        $color = array(37, 99, 235); // أزرق للإضافة
    } elseif ($up) {
        $color = array(22, 163, 74);
    } else {
        $color = array(220, 38, 38);
    }
    return array(
        'up' => $up ? 1 : 0,
        'site' => $site ? 1 : 0,
        'title' => $title,
        'ar' => $ar,
        'color' => $color,
    );
}

function device_watch_card_font($bold = false)
{
    $base = dirname(__DIR__) . '/public/assets/fonts';
    $cands = $bold
        ? array(
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            $base . '/DejaVuSans-Bold.ttf',
        )
        : array(
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            $base . '/DejaVuSans.ttf',
            $base . '/NotoNaskhArabic-Regular.ttf',
        );
    foreach ($cands as $f) {
        if (is_file($f)) {
            return $f;
        }
    }
    return '';
}

function device_watch_card_png($case, $vars)
{
    // متوقف: الصور تفتح ناقصة على الموبايل وتاخذ مساحة — نستخدم نص واتساب مرتب
    return '';
    if (!function_exists('imagecreatetruecolor')) {
        return '';
    }
    $meta = device_watch_card_meta($case);
    $name = isset($vars['name']) ? trim((string) $vars['name']) : '';
    $site = isset($vars['site']) ? trim((string) $vars['site']) : '';
    $ip = isset($vars['ip']) ? trim((string) $vars['ip']) : '';
    $time = isset($vars['time']) ? trim((string) $vars['time']) : '';
    $line = $meta['site'] ? $site : ($name !== '' ? $name : $site);
    // على الصورة نعرض سطر لاتيني واضح؛ العربي يروح بالتعليق
    $lineLatin = preg_replace('/[^\x20-\x7E]+/u', ' ', $line);
    $lineLatin = trim(preg_replace('/\s+/', ' ', (string) $lineLatin));
    if ($lineLatin === '' && $ip !== '') {
        $lineLatin = $ip;
    }
    if (strlen($lineLatin) > 42) {
        $lineLatin = substr($lineLatin, 0, 40) . '..';
    }

    $w = 900;
    $h = 420;
    $im = imagecreatetruecolor($w, $h);
    if (!$im) {
        return '';
    }
    imagesavealpha($im, true);
    $bg = imagecolorallocate($im, 15, 23, 42);
    imagefilledrectangle($im, 0, 0, $w, $h, $bg);
    $band = imagecolorallocate($im, $meta['color'][0], $meta['color'][1], $meta['color'][2]);
    imagefilledrectangle($im, 0, 0, $w, 118, $band);
    $white = imagecolorallocate($im, 255, 255, 255);
    $muted = imagecolorallocate($im, 148, 163, 184);
    $soft = imagecolorallocate($im, 30, 41, 59);
    imagefilledrectangle($im, 36, 150, $w - 36, $h - 36, $soft);

    $fontB = device_watch_card_font(true);
    $font = device_watch_card_font(false);
    if ($fontB === '') {
        $fontB = $font;
    }
    // دائرة الحالة
    $cx = 90;
    $cy = 59;
    imagefilledellipse($im, $cx, $cy, 54, 54, $white);
    imagefilledellipse($im, $cx, $cy, 30, 30, $band);

    if ($fontB !== '' && function_exists('imagettftext')) {
        imagettftext($im, 34, 0, 140, 72, $white, $fontB, $meta['title']);
        if ($lineLatin !== '') {
            imagettftext($im, 22, 0, 64, 210, $white, $fontB, $lineLatin);
        }
        if ($ip !== '') {
            imagettftext($im, 20, 0, 64, 270, $white, $font !== '' ? $font : $fontB, $ip);
        }
        if ($time !== '') {
            imagettftext($im, 18, 0, 64, 330, $muted, $font !== '' ? $font : $fontB, $time);
        }
        imagettftext($im, 14, 0, 64, 372, $muted, $font !== '' ? $font : $fontB, 'Device Watch');
    } else {
        imagestring($im, 5, 140, 48, $meta['title'], $white);
        if ($lineLatin !== '') {
            imagestring($im, 4, 64, 190, $lineLatin, $white);
        }
        if ($ip !== '') {
            imagestring($im, 4, 64, 250, $ip, $white);
        }
        if ($time !== '') {
            imagestring($im, 3, 64, 310, $time, $muted);
        }
    }

    $dir = dirname(__DIR__) . '/storage/cache/wa_cards';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $file = $dir . '/dw_' . md5($case . '|' . $lineLatin . '|' . $ip . '|' . $time . '|' . microtime(true)) . '.png';
    $ok = imagepng($im, $file, 6);
    imagedestroy($im);
    if (!$ok || !is_file($file)) {
        return '';
    }
    $bin = @file_get_contents($file);
    @unlink($file);
    return ($bin !== false && $bin !== '') ? $bin : '';
}

function device_watch_row_groups($row, $pref)
{
    if (is_array($row) && array_key_exists('notify_groups', $row) && $row['notify_groups'] !== null && $row['notify_groups'] !== '') {
        $list = json_decode((string) $row['notify_groups'], true);
        if (is_array($list)) {
            return $list;
        }
    }
    $out = array();
    foreach (device_watch_target_list($pref) as $target) {
        if (is_array($target) && isset($target['type']) && $target['type'] === 'group' && !empty($target['id'])) {
            $out[] = $target;
        }
    }
    return $out;
}

function device_watch_notify($pdo, $config, $pref, $message, $row = null, $imageBin = '')
{
    $message = trim((string) $message);
    if ($message === '' || empty($pref['active'])) {
        return false;
    }
    $uid = isset($pref['user_id']) ? (int) $pref['user_id'] : device_watch_uid();
    $session = device_watch_session_for($pdo, $uid);
    $ok = false;
    foreach (device_watch_row_groups($row, $pref) as $target) {
        if (!is_array($target) || empty($target['type']) || $target['type'] === 'phone') {
            continue;
        }
        $jid = isset($target['id']) ? (string) $target['id'] : '';
        if ($jid === '') {
            continue;
        }
        if (device_watch_send_group($config, $jid, $message, $session, $imageBin)) {
            $ok = true;
        } elseif ($imageBin !== '' && device_watch_send_group($config, $jid, $message, $session, '')) {
            $ok = true;
        }
    }
    if (is_array($row)) {
        foreach (device_watch_device_phones($row) as $phone) {
            if (device_watch_send_phone($config, $phone, $message, $session, $imageBin)) {
                $ok = true;
            } elseif ($imageBin !== '' && device_watch_send_phone($config, $phone, $message, $session, '')) {
                $ok = true;
            } elseif (function_exists('whatsapp_send')) {
                $res = whatsapp_send($config, $phone, $message, 'text', $session);
                if (!empty($res['success'])) {
                    $ok = true;
                }
            }
        }
    }
    return $ok;
}

function device_watch_row_interval($row, $pref)
{
    if (is_array($row) && isset($row['interval_sec']) && $row['interval_sec'] !== null && $row['interval_sec'] !== '') {
        $n = (int) $row['interval_sec'];
        if ($n >= 15) {
            return $n > 3600 ? 3600 : $n;
        }
    }
    $n = (is_array($pref) && isset($pref['interval_sec'])) ? (int) $pref['interval_sec'] : 60;
    if ($n < 15) {
        $n = 15;
    }
    return $n > 3600 ? 3600 : $n;
}

function device_watch_row_timeout($row, $pref)
{
    if (is_array($row) && isset($row['timeout_ms']) && $row['timeout_ms'] !== null && $row['timeout_ms'] !== '') {
        $n = (int) $row['timeout_ms'];
        if ($n >= 200) {
            return $n > 10000 ? 10000 : $n;
        }
    }
    $n = (is_array($pref) && isset($pref['timeout_ms'])) ? (int) $pref['timeout_ms'] : 1000;
    if ($n < 200) {
        $n = 200;
    }
    return $n > 10000 ? 10000 : $n;
}

function device_watch_dur_text($sec)
{
    $sec = (int) $sec;
    if ($sec < 0) {
        $sec = 0;
    }
    $d = (int) floor($sec / 86400);
    $h = (int) floor(($sec % 86400) / 3600);
    $m = (int) floor(($sec % 3600) / 60);
    $s = $sec % 60;
    $parts = array();
    if ($d > 0) {
        $parts[] = $d . 'ي';
    }
    if ($h > 0) {
        $parts[] = $h . 'س';
    }
    if ($m > 0) {
        $parts[] = $m . 'د';
    }
    if (!$parts || $s > 0) {
        $parts[] = $s . 'ث';
    }
    return implode(' ', $parts);
}

function device_watch_log_set($pdo, $row, $state, $atTs)
{
    if (!$pdo || !is_array($row) || empty($row['id'])) {
        return;
    }
    device_watch_ensure($pdo);
    $deviceId = (int) $row['id'];
    $state = $state ? 1 : 0;
    if ($atTs <= 0) {
        $atTs = time();
    }
    $at = date('Y-m-d H:i:s', $atTs);
    try {
        $st = $pdo->prepare('SELECT id, state, started_at FROM device_watch_log WHERE device_id = :id AND ended_at IS NULL ORDER BY id DESC LIMIT 1');
        $st->execute(array(':id' => $deviceId));
        $open = $st->fetch(PDO::FETCH_ASSOC);
        if ($open && (int) $open['state'] === $state) {
            return;
        }
        if ($open) {
            $endAt = $at;
            $started = strtotime((string) $open['started_at']);
            if ($started && $atTs < $started) {
                $endAt = $open['started_at'];
            }
            $pdo->prepare('UPDATE device_watch_log SET ended_at = :e WHERE id = :id')
                ->execute(array(':e' => $endAt, ':id' => (int) $open['id']));
        }
        $pdo->prepare(
            'INSERT INTO device_watch_log (device_id, tenant_id, user_id, state, started_at) VALUES (:d, :t, :u, :s, :a)'
        )->execute(array(
            ':d' => $deviceId,
            ':t' => (int) $row['tenant_id'],
            ':u' => (int) $row['user_id'],
            ':s' => $state,
            ':a' => $at,
        ));
    } catch (Exception $e) {
    }
}

function device_watch_log_seed($pdo, $row)
{
    if (!$pdo || !is_array($row) || empty($row['id'])) {
        return;
    }
    device_watch_ensure($pdo);
    $state = device_watch_show_up($row);
    if ($state === null) {
        $state = (isset($row['last_up']) && $row['last_up'] !== null && $row['last_up'] !== '') ? (int) $row['last_up'] : null;
    }
    if ($state === null) {
        return;
    }
    try {
        $st = $pdo->prepare('SELECT id FROM device_watch_log WHERE device_id = :id LIMIT 1');
        $st->execute(array(':id' => (int) $row['id']));
        if ($st->fetchColumn()) {
            return;
        }
    } catch (Exception $e) {
        return;
    }
    $start = '';
    if ((int) $state === 1 && !empty($row['up_at'])) {
        $start = (string) $row['up_at'];
    } elseif (!empty($row['last_check_at'])) {
        $start = (string) $row['last_check_at'];
    } elseif (!empty($row['created_at'])) {
        $start = (string) $row['created_at'];
    }
    $ts = $start !== '' ? strtotime($start) : time();
    if (!$ts) {
        $ts = time();
    }
    device_watch_log_set($pdo, $row, $state, $ts);
}

function device_watch_log_rows($pdo, $row)
{
    device_watch_log_seed($pdo, $row);
    $out = array();
    try {
        $st = $pdo->prepare(
            'SELECT state, started_at, ended_at FROM device_watch_log WHERE device_id = :id AND tenant_id = :t AND user_id = :u ORDER BY id DESC LIMIT 80'
        );
        $st->execute(array(
            ':id' => (int) $row['id'],
            ':t' => (int) $row['tenant_id'],
            ':u' => (int) $row['user_id'],
        ));
        $now = time();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $one) {
            $startTs = !empty($one['started_at']) ? strtotime((string) $one['started_at']) : 0;
            $endTs = !empty($one['ended_at']) ? strtotime((string) $one['ended_at']) : $now;
            if (!$startTs) {
                $startTs = $endTs;
            }
            $out[] = array(
                'state' => (int) $one['state'],
                'start' => $startTs ? date('Y-m-d H:i', $startTs) : '',
                'end' => !empty($one['ended_at']) && $endTs ? date('Y-m-d H:i', $endTs) : '',
                'open' => empty($one['ended_at']) ? 1 : 0,
                'dur' => device_watch_dur_text($endTs - $startTs),
            );
        }
    } catch (Exception $e) {
        return array();
    }
    return $out;
}

function device_watch_mark_notified($pdo, $rows, $upN)
{
    $ids = array();
    foreach ($rows as $row) {
        $id = isset($row['id']) ? (int) $row['id'] : 0;
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    if (!$ids) {
        return;
    }
    try {
        $pdo->exec(
            'UPDATE device_watch SET notified_up = ' . ((int) $upN) .
            ' WHERE id IN (' . implode(',', $ids) . ')'
        );
    } catch (Exception $e) {
    }
}

function device_watch_ip_key($row)
{
    $ip = is_array($row) && isset($row['ip']) ? trim((string) $row['ip']) : '';
    if ($ip === '') {
        return '';
    }
    return (int) $row['tenant_id'] . '|' . (int) $row['user_id'] . '|' . $ip;
}

function device_watch_primary_id_for_ip($pdo, $row)
{
    $ip = is_array($row) && isset($row['ip']) ? trim((string) $row['ip']) : '';
    if ($ip === '' || !$pdo) {
        return isset($row['id']) ? (int) $row['id'] : 0;
    }
    try {
        $st = $pdo->prepare(
            'SELECT MIN(id) FROM device_watch
             WHERE tenant_id = :t AND user_id = :u AND ip = :ip AND enabled = 1'
        );
        $st->execute(array(
            ':t' => (int) $row['tenant_id'],
            ':u' => (int) $row['user_id'],
            ':ip' => $ip,
        ));
        $minId = (int) $st->fetchColumn();
        return $minId > 0 ? $minId : (int) $row['id'];
    } catch (Exception $e) {
        return isset($row['id']) ? (int) $row['id'] : 0;
    }
}

function device_watch_is_primary_ip_row($pdo, $row)
{
    $id = isset($row['id']) ? (int) $row['id'] : 0;
    if ($id <= 0) {
        return false;
    }
    return $id === device_watch_primary_id_for_ip($pdo, $row);
}

function device_watch_mark_ip_siblings($pdo, $row, $upN)
{
    $ip = is_array($row) && isset($row['ip']) ? trim((string) $row['ip']) : '';
    if ($ip === '' || !$pdo) {
        device_watch_mark_notified($pdo, array($row), $upN);
        return;
    }
    try {
        $st = $pdo->prepare(
            'UPDATE device_watch
             SET notified_up = :n, alert_hold = NULL
             WHERE tenant_id = :t AND user_id = :u AND ip = :ip AND enabled = 1'
        );
        $st->execute(array(
            ':n' => (int) $upN,
            ':t' => (int) $row['tenant_id'],
            ':u' => (int) $row['user_id'],
            ':ip' => $ip,
        ));
    } catch (Exception $e) {
        device_watch_mark_notified($pdo, array($row), $upN);
    }
}

function device_watch_emit($pdo, $config, $row, $case, $vars)
{
    $pref = device_watch_pref($pdo, (int) $row['tenant_id'], (int) $row['user_id']);
    $pref['user_id'] = (int) $row['user_id'];
    device_watch_send_alert($pdo, $config, $pref, $row, $case, $vars);
}

function device_watch_site_down_sent($pdo, $tenantId, $userId, $site)
{
    try {
        $st = $pdo->prepare('SELECT down_sent FROM device_watch_site WHERE tenant_id = :t AND user_id = :u AND site_key = :k LIMIT 1');
        $st->execute(array(
            ':t' => (int) $tenantId,
            ':u' => (int) $userId,
            ':k' => md5((string) $site),
        ));
        $v = $st->fetchColumn();
        return $v !== false && (int) $v === 1;
    } catch (Exception $e) {
        return false;
    }
}

function device_watch_site_set($pdo, $tenantId, $userId, $site, $downSent)
{
    try {
        $pdo->prepare(
            'INSERT INTO device_watch_site (tenant_id, user_id, site_key, down_sent)
             VALUES (:t, :u, :k, :d)
             ON DUPLICATE KEY UPDATE down_sent = VALUES(down_sent)'
        )->execute(array(
            ':t' => (int) $tenantId,
            ':u' => (int) $userId,
            ':k' => md5((string) $site),
            ':d' => $downSent ? 1 : 0,
        ));
    } catch (Exception $e) {
    }
}

function device_watch_clear_holds($pdo, $rows)
{
    $ids = array();
    foreach ($rows as $row) {
        $id = isset($row['id']) ? (int) $row['id'] : 0;
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    if (!$ids) {
        return;
    }
    try {
        $pdo->exec('UPDATE device_watch SET alert_hold = NULL WHERE id IN (' . implode(',', $ids) . ')');
    } catch (Exception $e) {
    }
}

function device_watch_emit_site($pdo, $config, $peers, $case, $when)
{
    if (!$peers) {
        return;
    }
    $names = array();
    $phones = array();
    $groups = array();
    $pref = device_watch_pref($pdo, (int) $peers[0]['tenant_id'], (int) $peers[0]['user_id']);
    foreach ($peers as $peer) {
        $name = trim((string) (isset($peer['name']) ? $peer['name'] : ''));
        if ($name !== '') {
            $names[] = $name;
        }
        foreach (device_watch_device_phones($peer) as $phone) {
            $phones[$phone] = $phone;
        }
        foreach (device_watch_row_groups($peer, $pref) as $group) {
            if (is_array($group) && !empty($group['id'])) {
                $groups[(string) $group['id']] = $group;
            }
        }
    }
    $row = $peers[0];
    if ($phones) {
        $row['notify_phones'] = json_encode(array_values($phones));
    }
    if ($groups) {
        $row['notify_groups'] = json_encode(array_values($groups));
    }
    $state = ($case === 'device_watch_site_down') ? 'down' : 'up';
    $vars = device_watch_vars_from_row($row, $state, $when);
    $vars['count'] = (string) count($peers);
    $listed = $names;
    if (count($listed) > 12) {
        $listed = array_slice($listed, 0, 12);
        $listed[] = '...';
    }
    $vars['devices'] = implode('، ', $listed);
    $vars['site'] = trim((string) (isset($row['site']) ? $row['site'] : ''));
    device_watch_emit($pdo, $config, $row, $case, $vars);
    device_watch_mark_notified($pdo, $peers, ($case === 'device_watch_site_up') ? 1 : 0);
}

function device_watch_site_peer_count($pdo, $row)
{
    $site = trim((string) (isset($row['site']) ? $row['site'] : ''));
    if ($site === '') {
        return 1;
    }
    try {
        $st = $pdo->prepare('SELECT id, name, kind FROM device_watch WHERE tenant_id = :t AND user_id = :u AND site = :s AND enabled = 1');
        $st->execute(array(
            ':t' => (int) $row['tenant_id'],
            ':u' => (int) $row['user_id'],
            ':s' => $site,
        ));
        $n = 0;
        while ($peer = $st->fetch(PDO::FETCH_ASSOC)) {
            if (!device_watch_is_master($peer)) {
                $n++;
            }
        }
        return $n > 0 ? $n : 1;
    } catch (Exception $e) {
        return 1;
    }
}

function device_watch_queue_alert($pdo, $config, $row, $case, $when)
{
    $upN = ($case === 'device_watch_up') ? 1 : 0;
    $notified = array_key_exists('notified_up', $row) ? $row['notified_up'] : null;
    if ($notified !== null && $notified !== '' && (int) $notified === $upN) {
        // نفس الحالة تم إشعارها مسبقاً (مثلاً ضمن إشعار السايت)
        try {
            $pdo->prepare('UPDATE device_watch SET alert_hold = NULL WHERE id = :id')
                ->execute(array(':id' => (int) $row['id']));
        } catch (Exception $e) {
        }
        return;
    }
    // نسخة مكررة لنفس الآيبي: حدّث الحالة فقط بدون رسالة ثانية
    if (!device_watch_is_primary_ip_row($pdo, $row)) {
        device_watch_mark_ip_siblings($pdo, $row, $upN);
        return;
    }
    $eventTs = strtotime((string) $when);
    if (!$eventTs) {
        $eventTs = time();
    }
    $holdAt = date('Y-m-d H:i:s', $eventTs);
    // الماستر (جهة الشركة/برج ثاني): إشعار فردي فوري، لا يدخل تجميع السايت
    if (device_watch_is_master($row)) {
        $state = $upN ? 'up' : 'down';
        device_watch_emit($pdo, $config, $row, $case, device_watch_vars_from_row($row, $state, date('Y-m-d H:i', $eventTs)));
        device_watch_mark_ip_siblings($pdo, $row, $upN);
        return;
    }
    $multi = device_watch_site_peer_count($pdo, $row) >= 2;
    if ($multi && ($case === 'device_watch_up' || $case === 'device_watch_down')) {
        // وقت الحدث الحقيقي لهذا الجهاز (آخر تغيّر مؤكد)
        try {
            $pdo->prepare('UPDATE device_watch SET alert_hold = :h WHERE id = :id')
                ->execute(array(':h' => $holdAt, ':id' => (int) $row['id']));
        } catch (Exception $e) {
        }
        return;
    }
    $state = $upN ? 'up' : 'down';
    device_watch_emit($pdo, $config, $row, $case, device_watch_vars_from_row($row, $state, date('Y-m-d H:i', $eventTs)));
    device_watch_mark_ip_siblings($pdo, $row, $upN);
}

function device_watch_flush_lock($acquire = true)
{
    static $fh = null;
    $lockPath = dirname(__DIR__) . '/storage/cache/device_watch_flush.lock';
    $dir = dirname($lockPath);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    if ($acquire) {
        if ($fh && is_resource($fh)) {
            return true;
        }
        $fh = @fopen($lockPath, 'c');
        if (!$fh) {
            return false;
        }
        if (!@flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            $fh = null;
            return false;
        }
        return true;
    }
    if ($fh && is_resource($fh)) {
        @flock($fh, LOCK_UN);
        fclose($fh);
        $fh = null;
    }
    return true;
}

function device_watch_claim_holds($pdo, $rows)
{
    $ids = array();
    foreach ($rows as $row) {
        $id = isset($row['id']) ? (int) $row['id'] : 0;
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    if (!$ids) {
        return array();
    }
    $idList = implode(',', $ids);
    try {
        // صفّر الانتظار قبل الإرسال حتى أي flush ثاني ما يعيد نفس الرسايل
        $pdo->exec('UPDATE device_watch SET alert_hold = NULL WHERE id IN (' . $idList . ') AND alert_hold IS NOT NULL');
        $st = $pdo->query('SELECT * FROM device_watch WHERE id IN (' . $idList . ')');
        $got = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : array();
        return is_array($got) ? $got : array();
    } catch (Exception $e) {
        return array();
    }
}

function device_watch_flush_holds($pdo, $config)
{
    device_watch_ensure($pdo);
    if (!device_watch_flush_lock(true)) {
        return;
    }
    try {
        device_watch_flush_holds_locked($pdo, $config);
    } catch (Exception $e) {
    }
    device_watch_flush_lock(false);
}

function device_watch_flush_holds_locked($pdo, $config)
{
    try {
        $held = $pdo->query('SELECT * FROM device_watch WHERE alert_hold IS NOT NULL AND enabled = 1')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return;
    }
    if (!$held) {
        return;
    }
    $groups = array();
    foreach ($held as $row) {
        $key = (int) $row['tenant_id'] . '|' . (int) $row['user_id'] . '|' . trim((string) $row['site']);
        if (!isset($groups[$key])) {
            $groups[$key] = array();
        }
        $groups[$key][] = $row;
    }
    $quietSec = 90;    // هدوء بعد آخر تغيّر قبل الإرسال
    $maxWait = 240;    // أقصى تجميع للـ cascade حتى ما يصير داون فردي + سايت
    foreach ($groups as $list) {
        $first = $list[0];
        $site = trim((string) $first['site']);
        $tid = (int) $first['tenant_id'];
        $uid = (int) $first['user_id'];
        $peers = $list;
        if ($site !== '') {
            try {
                $st = $pdo->prepare('SELECT * FROM device_watch WHERE tenant_id = :t AND user_id = :u AND site = :s AND enabled = 1');
                $st->execute(array(':t' => $tid, ':u' => $uid, ':s' => $site));
                $got = $st->fetchAll(PDO::FETCH_ASSOC);
                if ($got) {
                    $peers = $got;
                }
            } catch (Exception $e) {
            }
        }
        // الماستر خارج قرار السايت (برج/جهة الشركة)، مجموعة الوكيل فقط
        $agents = device_watch_filter_agent_peers($peers);
        $heldAgents = device_watch_filter_agent_peers($list);
        $heldMasters = array();
        foreach ($list as $heldRow) {
            if (device_watch_is_master($heldRow)) {
                $heldMasters[] = $heldRow;
            }
        }
        // أي ماستر بانتظار: أرسله فردي فوراً ولا يعلّق السايت
        if ($heldMasters) {
            $seenMasterIp = array();
            foreach ($heldMasters as $heldRow) {
                $claimedM = device_watch_claim_holds($pdo, array($heldRow));
                if (!$claimedM) {
                    continue;
                }
                $isUp = isset($heldRow['last_up']) && (string) $heldRow['last_up'] === '1';
                $upN = $isUp ? 1 : 0;
                $notified = array_key_exists('notified_up', $heldRow) ? $heldRow['notified_up'] : null;
                if ($notified !== null && $notified !== '' && (int) $notified === $upN) {
                    continue;
                }
                $ipKey = device_watch_ip_key($heldRow);
                if ($ipKey !== '' && isset($seenMasterIp[$ipKey])) {
                    device_watch_mark_ip_siblings($pdo, $heldRow, $upN);
                    continue;
                }
                if ($ipKey !== '') {
                    $seenMasterIp[$ipKey] = 1;
                }
                if (!device_watch_is_primary_ip_row($pdo, $heldRow)) {
                    device_watch_mark_ip_siblings($pdo, $heldRow, $upN);
                    continue;
                }
                $evt = !empty($heldRow['alert_hold']) ? strtotime((string) $heldRow['alert_hold']) : time();
                $evtWhen = date('Y-m-d H:i', $evt ? $evt : time());
                device_watch_emit($pdo, $config, $heldRow, $isUp ? 'device_watch_up' : 'device_watch_down', device_watch_vars_from_row($heldRow, $isUp ? 'up' : 'down', $evtWhen));
                device_watch_mark_ip_siblings($pdo, $heldRow, $upN);
            }
            if (!$heldAgents) {
                continue;
            }
            $list = $heldAgents;
        }
        $down = 0;
        $up = 0;
        $unknown = 0;
        foreach ($agents as $peer) {
            if (!isset($peer['last_up']) || $peer['last_up'] === null || $peer['last_up'] === '') {
                $unknown++;
            } elseif ((int) $peer['last_up'] === 1) {
                $up++;
            } else {
                $down++;
            }
        }
        $total = count($agents);
        $multi = ($site !== '' && $total >= 2);
        $allDown = ($multi && $unknown === 0 && $down === $total);
        $allUp = ($multi && $unknown === 0 && $up === $total);
        $flag = $multi ? device_watch_site_down_sent($pdo, $tid, $uid, $site) : false;
        $oldest = 0;
        $newest = 0;
        foreach ($list as $heldRow) {
            if (device_watch_is_master($heldRow)) {
                continue;
            }
            $ts = !empty($heldRow['alert_hold']) ? strtotime((string) $heldRow['alert_hold']) : 0;
            if (!$ts) {
                continue;
            }
            if (!$oldest || $ts < $oldest) {
                $oldest = $ts;
            }
            if ($ts > $newest) {
                $newest = $ts;
            }
        }
        if (!$oldest) {
            device_watch_clear_holds($pdo, $list);
            continue;
        }
        $nowTs = time();
        $quietFor = $nowTs - $newest;
        $age = $nowTs - $oldest;
        // ننتظر هدوءاً بعد آخر جهاز، مع سقف حتى ما تطول الرسايل
        if ($quietFor < $quietSec && $age < $maxWait) {
            continue;
        }
        // سايت متعدد: خلال نافذة التجميع لا نرسل فردي (حتى لو هدأ الوضع) حتى يكتمل الكل أو ينتهي السقف
        if ($multi && !$allDown && !$allUp && $age < $maxWait) {
            continue;
        }
        // وقت الإشعار = وقت الحدث الحقيقي (أول انطفاء/تشغيل)، مو بعد انتظار البوابة
        $when = date('Y-m-d H:i', $oldest);

        if ($allDown) {
            $claimed = device_watch_claim_holds($pdo, $agents);
            if (!$claimed) {
                continue;
            }
            if (!$flag) {
                device_watch_emit_site($pdo, $config, $agents, 'device_watch_site_down', $when);
                device_watch_site_set($pdo, $tid, $uid, $site, 1);
            } else {
                device_watch_mark_notified($pdo, $agents, 0);
            }
            continue;
        }

        if ($allUp) {
            $claimed = device_watch_claim_holds($pdo, $agents);
            if (!$claimed) {
                continue;
            }
            if ($flag) {
                device_watch_emit_site($pdo, $config, $agents, 'device_watch_site_up', $when);
                device_watch_site_set($pdo, $tid, $uid, $site, 0);
            } else {
                $seenIp = array();
                foreach ($list as $heldRow) {
                    $isUp = isset($heldRow['last_up']) && (string) $heldRow['last_up'] === '1';
                    if (!$isUp) {
                        continue;
                    }
                    $notified = array_key_exists('notified_up', $heldRow) ? $heldRow['notified_up'] : null;
                    if ($notified !== null && $notified !== '' && (int) $notified === 1) {
                        continue;
                    }
                    $ipKey = device_watch_ip_key($heldRow);
                    if ($ipKey !== '' && isset($seenIp[$ipKey])) {
                        device_watch_mark_ip_siblings($pdo, $heldRow, 1);
                        continue;
                    }
                    if ($ipKey !== '') {
                        $seenIp[$ipKey] = 1;
                    }
                    if (!device_watch_is_primary_ip_row($pdo, $heldRow)) {
                        device_watch_mark_ip_siblings($pdo, $heldRow, 1);
                        continue;
                    }
                    $evt = !empty($heldRow['alert_hold']) ? strtotime((string) $heldRow['alert_hold']) : $oldest;
                    $evtWhen = date('Y-m-d H:i', $evt ? $evt : $oldest);
                    device_watch_emit($pdo, $config, $heldRow, 'device_watch_up', device_watch_vars_from_row($heldRow, 'up', $evtWhen));
                    device_watch_mark_ip_siblings($pdo, $heldRow, 1);
                }
            }
            continue;
        }

        // مختلط بعد انتهاء نافذة التجميع
        if ($flag && !$allUp) {
            $claimed = device_watch_claim_holds($pdo, $list);
            if (!$claimed) {
                continue;
            }
            $seenIp = array();
            foreach ($list as $heldRow) {
                $isUp = isset($heldRow['last_up']) && (string) $heldRow['last_up'] === '1';
                if (!$isUp) {
                    device_watch_mark_notified($pdo, array($heldRow), 0);
                    continue;
                }
                $notified = array_key_exists('notified_up', $heldRow) ? $heldRow['notified_up'] : null;
                if ($notified !== null && $notified !== '' && (int) $notified === 1) {
                    continue;
                }
                $ipKey = device_watch_ip_key($heldRow);
                if ($ipKey !== '' && isset($seenIp[$ipKey])) {
                    device_watch_mark_ip_siblings($pdo, $heldRow, 1);
                    continue;
                }
                if ($ipKey !== '') {
                    $seenIp[$ipKey] = 1;
                }
                if (!device_watch_is_primary_ip_row($pdo, $heldRow)) {
                    device_watch_mark_ip_siblings($pdo, $heldRow, 1);
                    continue;
                }
                $evt = !empty($heldRow['alert_hold']) ? strtotime((string) $heldRow['alert_hold']) : $oldest;
                $evtWhen = date('Y-m-d H:i', $evt ? $evt : $oldest);
                device_watch_emit($pdo, $config, $heldRow, 'device_watch_up', device_watch_vars_from_row($heldRow, 'up', $evtWhen));
                device_watch_mark_ip_siblings($pdo, $heldRow, 1);
            }
            device_watch_site_set($pdo, $tid, $uid, $site, 0);
            continue;
        }

        // أجهزة مختلطة بدون إعلان سايت / جهاز منفرد: إشعار لكل جهاز تغيّر مرة واحدة
        $seenIp = array();
        foreach ($list as $heldRow) {
            $claimed = device_watch_claim_holds($pdo, array($heldRow));
            if (!$claimed) {
                continue;
            }
            $isUp = isset($heldRow['last_up']) && (string) $heldRow['last_up'] === '1';
            $upN = $isUp ? 1 : 0;
            $notified = array_key_exists('notified_up', $heldRow) ? $heldRow['notified_up'] : null;
            if ($notified !== null && $notified !== '' && (int) $notified === $upN) {
                continue;
            }
            $ipKey = device_watch_ip_key($heldRow);
            if ($ipKey !== '' && isset($seenIp[$ipKey])) {
                device_watch_mark_ip_siblings($pdo, $heldRow, $upN);
                continue;
            }
            if ($ipKey !== '') {
                $seenIp[$ipKey] = 1;
            }
            if (!device_watch_is_primary_ip_row($pdo, $heldRow)) {
                device_watch_mark_ip_siblings($pdo, $heldRow, $upN);
                continue;
            }
            $evt = !empty($heldRow['alert_hold']) ? strtotime((string) $heldRow['alert_hold']) : $oldest;
            $evtWhen = date('Y-m-d H:i', $evt ? $evt : $oldest);
            $case = $isUp ? 'device_watch_up' : 'device_watch_down';
            device_watch_emit($pdo, $config, $heldRow, $case, device_watch_vars_from_row($heldRow, $isUp ? 'up' : 'down', $evtWhen));
            device_watch_mark_ip_siblings($pdo, $heldRow, $upN);
        }
    }
}

function device_watch_apply_check($pdo, $config, $row, $up)
{
    $pref = device_watch_pref($pdo, (int) $row['tenant_id'], (int) $row['user_id']);
    $interval = device_watch_row_interval($row, $pref);
    $nowTs = time();
    $now = date('Y-m-d H:i:s', $nowTs);
    $upN = $up ? 1 : 0;
    $prev = array_key_exists('last_up', $row) ? $row['last_up'] : null;
    $id = (int) $row['id'];
    if ($prev === null || $prev === '') {
        $pdo->prepare(
            'UPDATE device_watch
             SET last_up = :u, notified_up = :n, pending_up = NULL, pending_at = NULL, alert_hold = NULL,
                 last_check_at = :c, up_at = IF(:u2 = 1, :c2, up_at)
             WHERE id = :id'
        )->execute(array(
            ':u' => $upN,
            ':n' => $upN,
            ':u2' => $upN,
            ':c' => $now,
            ':c2' => $now,
            ':id' => $id,
        ));
        device_watch_log_set($pdo, $row, $upN, $nowTs);
        return;
    }
    if ((int) $prev === $upN) {
        $pdo->prepare(
            'UPDATE device_watch
             SET pending_up = NULL, pending_at = NULL, last_check_at = :c, up_at = IF(:u = 1, :c2, up_at)
             WHERE id = :id'
        )->execute(array(':c' => $now, ':c2' => $now, ':u' => $upN, ':id' => $id));
        return;
    }
    // التشغيل والانطفاء يحتاجون نفس التأكيد حتى ما يصير رفرفة رسايل
    $pending = array_key_exists('pending_up', $row) ? $row['pending_up'] : null;
    $pendingAt = !empty($row['pending_at']) ? strtotime((string) $row['pending_at']) : 0;
    if ($pending === null || $pending === '' || (int) $pending !== $upN || !$pendingAt) {
        $pdo->prepare('UPDATE device_watch SET pending_up = :u, pending_at = :p, last_check_at = :c WHERE id = :id')
            ->execute(array(':u' => $upN, ':p' => $now, ':c' => $now, ':id' => $id));
        return;
    }
    if (($nowTs - $pendingAt) < $interval) {
        $pdo->prepare('UPDATE device_watch SET last_check_at = :c WHERE id = :id')
            ->execute(array(':c' => $now, ':id' => $id));
        return;
    }
    $pdo->prepare(
        'UPDATE device_watch
         SET last_up = :u, pending_up = NULL, pending_at = NULL, last_check_at = :c, up_at = IF(:u2 = 1, :c2, up_at)
         WHERE id = :id'
    )->execute(array(':u' => $upN, ':u2' => $upN, ':c' => $now, ':c2' => $now, ':id' => $id));
    device_watch_log_set($pdo, $row, $upN, $pendingAt > 0 ? $pendingAt : $nowTs);
    $when = date('Y-m-d H:i', $pendingAt > 0 ? $pendingAt : $nowTs);
    $row['last_up'] = $upN;
    device_watch_queue_alert($pdo, $config, $row, $up ? 'device_watch_up' : 'device_watch_down', $when);
}

function device_watch_ping_seconds($timeoutMs)
{
    $sec = (int) ceil(((int) $timeoutMs) / 1000);
    if ($sec < 1) {
        $sec = 1;
    }
    if ($sec > 8) {
        $sec = 8;
    }
    return $sec;
}

function device_watch_ping_read($text, $code)
{
    $text = (string) $text;
    if (preg_match('/(\d+)\s+received/i', $text, $m)) {
        return ((int) $m[1]) > 0;
    }
    if (preg_match('/time[=<]\s*[\d.]+\s*ms/i', $text)) {
        return true;
    }
    if (stripos($text, '100% packet loss') !== false || stripos($text, 'unreachable') !== false || stripos($text, 'timed out') !== false) {
        return false;
    }
    if ((int) $code === 0 && trim($text) !== '') {
        return true;
    }
    if ((int) $code === 1) {
        return false;
    }
    return null;
}

function device_watch_ping_wave($jobs)
{
    $running = array();
    foreach ($jobs as $id => $job) {
        $ip = isset($job['ip']) ? trim((string) $job['ip']) : '';
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
            continue;
        }
        $sec = device_watch_ping_seconds(isset($job['ms']) ? $job['ms'] : 1000);
        $cmd = 'ping -c 1 -W ' . $sec . ' ' . escapeshellarg($ip) . ' 2>&1';
        $pipes = array();
        $proc = @proc_open($cmd, array(
            0 => array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w'),
        ), $pipes);
        if (!is_resource($proc)) {
            continue;
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        if (isset($pipes[2]) && is_resource($pipes[2])) {
            fclose($pipes[2]);
        }
        $running[$id] = array('proc' => $proc, 'out' => $pipes[1]);
    }
    $result = array();
    foreach ($running as $id => $info) {
        $text = is_resource($info['out']) ? (string) stream_get_contents($info['out']) : '';
        if (is_resource($info['out'])) {
            fclose($info['out']);
        }
        $code = proc_close($info['proc']);
        $result[$id] = device_watch_ping_read($text, $code);
    }
    return $result;
}

function device_watch_ping_map($jobs)
{
    $out = array();
    $chunk = array();
    $n = 0;
    foreach ($jobs as $id => $job) {
        $chunk[$id] = $job;
        $n++;
        if ($n >= 30) {
            foreach (device_watch_ping_wave($chunk) as $k => $v) {
                $out[$k] = $v;
            }
            $chunk = array();
            $n = 0;
        }
    }
    if ($chunk) {
        foreach (device_watch_ping_wave($chunk) as $k => $v) {
            $out[$k] = $v;
        }
    }
    return $out;
}

function device_watch_ping_up($ip, $timeoutMs = 1000)
{
    $map = device_watch_ping_map(array(1 => array('ip' => $ip, 'ms' => $timeoutMs)));
    return array_key_exists(1, $map) ? $map[1] : null;
}

function device_watch_show_up($row)
{
    if (!is_array($row)) {
        return null;
    }
    if (array_key_exists('pending_up', $row) && $row['pending_up'] !== null && $row['pending_up'] !== '') {
        return (int) $row['pending_up'];
    }
    if (!array_key_exists('last_up', $row) || $row['last_up'] === null || $row['last_up'] === '') {
        return null;
    }
    return (int) $row['last_up'];
}

function device_watch_tick_view($row)
{
    $up = device_watch_show_up($row);
    $seen = '';
    if ($up === 0 && !empty($row['up_at'])) {
        $ts = strtotime((string) $row['up_at']);
        $seen = $ts ? date('Y-m-d H:i', $ts) : '';
    }
    return array(
        'id' => isset($row['id']) ? (int) $row['id'] : 0,
        'up' => $up,
        'seen' => $seen,
    );
}

function device_watch_row_due($row, $pref, $force)
{
    if (empty($row['enabled'])) {
        return false;
    }
    if ($force) {
        return true;
    }
    $last = !empty($row['last_check_at']) ? strtotime((string) $row['last_check_at']) : 0;
    if (!$last) {
        return true;
    }
    $elapsed = time() - $last;
    if (device_watch_show_up($row) === 0) {
        return $elapsed >= 15;
    }
    $interval = device_watch_row_interval($row, $pref);
    return $elapsed >= $interval;
}

function device_watch_tick_ids($pdo, $config, $ids, $force = false, $limit = 40)
{
    $clean = array();
    foreach ($ids as $id) {
        $id = (int) $id;
        if ($id > 0 && !isset($clean[$id])) {
            $clean[$id] = $id;
        }
    }
    $ids = array_values($clean);
    if (!$ids) {
        return array();
    }
    device_watch_ensure($pdo);
    $limit = (int) $limit;
    if ($limit < 1) {
        $limit = 40;
    }
    if ($limit > 200) {
        $limit = 200;
    }
    $rows = $pdo->query(
        'SELECT * FROM device_watch WHERE id IN (' . implode(',', $ids) . ')'
    )->fetchAll(PDO::FETCH_ASSOC);
    $byId = array();
    foreach ($rows as $row) {
        $byId[(int) $row['id']] = $row;
    }
    $prefs = array();
    $jobs = array();
    $n = 0;
    foreach ($ids as $id) {
        if (!isset($byId[$id]) || $n >= $limit) {
            continue;
        }
        $row = $byId[$id];
        $key = (int) $row['tenant_id'] . ':' . (int) $row['user_id'];
        if (!isset($prefs[$key])) {
            $prefs[$key] = device_watch_pref($pdo, (int) $row['tenant_id'], (int) $row['user_id']);
        }
        if (!device_watch_row_due($row, $prefs[$key], $force)) {
            continue;
        }
        $jobs[$id] = array(
            'ip' => $row['ip'],
            'ms' => device_watch_row_timeout($row, $prefs[$key]),
        );
        $n++;
    }
    if ($jobs) {
        $pings = device_watch_ping_map($jobs);
        foreach ($jobs as $id => $job) {
            if (!array_key_exists($id, $pings) || $pings[$id] === null || !isset($byId[$id])) {
                continue;
            }
            device_watch_apply_check($pdo, $config, $byId[$id], $pings[$id]);
        }
        $fresh = $pdo->query(
            'SELECT id, last_up, pending_up, up_at, last_check_at FROM device_watch WHERE id IN (' . implode(',', array_keys($jobs)) . ')'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($fresh as $row) {
            $id = (int) $row['id'];
            if (!isset($byId[$id])) {
                $byId[$id] = $row;
                continue;
            }
            foreach ($row as $col => $val) {
                $byId[$id][$col] = $val;
            }
        }
    }
    $out = array();
    foreach ($ids as $id) {
        if (!isset($byId[$id])) {
            continue;
        }
        $out[] = device_watch_tick_view($byId[$id]);
    }
    device_watch_flush_holds($pdo, $config);
    return $out;
}

function device_watch_cron_slice($pdo, $config)
{
    $lockPath = dirname(__DIR__) . '/storage/cache/device_watch.lock';
    $dir = dirname($lockPath);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $fh = @fopen($lockPath, 'c');
    if (!$fh || !@flock($fh, LOCK_EX | LOCK_NB)) {
        if (is_resource($fh)) {
            fclose($fh);
        }
        return;
    }
    device_watch_ensure($pdo);
    device_watch_flush_holds($pdo, $config);
    try {
        $rows = $pdo->query(
            'SELECT * FROM device_watch WHERE enabled = 1 AND (last_check_at IS NULL OR last_check_at < DATE_SUB(NOW(), INTERVAL 15 SECOND)) ORDER BY (last_check_at IS NULL) DESC, last_check_at ASC LIMIT 240'
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        flock($fh, LOCK_UN);
        fclose($fh);
        return;
    }
    $due = array();
    $prefs = array();
    foreach ($rows as $row) {
        $key = (int) $row['tenant_id'] . ':' . (int) $row['user_id'];
        if (!isset($prefs[$key])) {
            $prefs[$key] = device_watch_pref($pdo, (int) $row['tenant_id'], (int) $row['user_id']);
        }
        if (!device_watch_row_due($row, $prefs[$key], false)) {
            continue;
        }
        $due[] = (int) $row['id'];
        if (count($due) >= 180) {
            break;
        }
    }
    if ($due) {
        device_watch_tick_ids($pdo, $config, $due, false, 180);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
}
