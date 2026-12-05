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
    ) as $col => $sql) {
        try {
            $has = $pdo->query("SHOW COLUMNS FROM device_watch LIKE " . $pdo->quote($col))->fetch();
            if (!$has) {
                $pdo->exec($sql);
            }
        } catch (Exception $e) {
        }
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

function device_watch_send_group($config, $jid, $message, $session)
{
    $wa = isset($config['whatsapp']) ? $config['whatsapp'] : array();
    $base = isset($wa['local_url']) ? rtrim((string) $wa['local_url'], '/') : '';
    $key = isset($wa['local_key']) ? (string) $wa['local_key'] : '';
    $session = trim((string) $session);
    if ($base === '' || $jid === '' || $session === '') {
        return false;
    }
    $ch = curl_init($base . '/send');
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'X-Api-Key: ' . $key,
            'X-Wa-Session: ' . $session,
        ),
        CURLOPT_POSTFIELDS => json_encode(array(
            'phone' => $jid,
            'message' => $message,
            'session' => $session,
        )),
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
    if ($body === '') {
        return '';
    }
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
        $custom = isset($templates[$key]['body']) ? (string) $templates[$key]['body'] : '';
        if (trim($custom) !== '') {
            $body = $custom;
        }
    }
    return device_watch_fill_lines($body, is_array($vars) ? $vars : array());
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

function device_watch_notify($pdo, $config, $pref, $message, $row = null)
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
        if ($jid !== '' && device_watch_send_group($config, $jid, $message, $session)) {
            $ok = true;
        }
    }
    if (is_array($row) && function_exists('whatsapp_send')) {
        foreach (device_watch_device_phones($row) as $phone) {
            $res = whatsapp_send($config, $phone, $message, 'text', $session);
            if (!empty($res['success'])) {
                $ok = true;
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
        $pdo->prepare('UPDATE device_watch SET last_up = :u, pending_up = NULL, pending_at = NULL, last_check_at = :c, up_at = IF(:u2 = 1, :c2, up_at) WHERE id = :id')
            ->execute(array(':u' => $upN, ':u2' => $upN, ':c' => $now, ':c2' => $now, ':id' => $id));
        return;
    }
    if ((int) $prev === $upN) {
        $pdo->prepare('UPDATE device_watch SET pending_up = NULL, pending_at = NULL, last_check_at = :c, up_at = IF(:u = 1, :c2, up_at) WHERE id = :id')
            ->execute(array(':c' => $now, ':c2' => $now, ':u' => $upN, ':id' => $id));
        return;
    }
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
    $pdo->prepare('UPDATE device_watch SET last_up = :u, pending_up = NULL, pending_at = NULL, last_check_at = :c, up_at = IF(:u2 = 1, :c2, up_at) WHERE id = :id')
        ->execute(array(':u' => $upN, ':u2' => $upN, ':c' => $now, ':c2' => $now, ':id' => $id));
    $pref['user_id'] = (int) $row['user_id'];
    $when = date('Y-m-d H:i', $pendingAt > 0 ? $pendingAt : $nowTs);
    $case = $up ? 'device_watch_up' : 'device_watch_down';
    $msg = device_watch_message($pdo, (int) $row['user_id'], $case, device_watch_vars_from_row($row, $up ? 'up' : 'down', $when));
    if ($msg !== '') {
        device_watch_notify($pdo, $config, $pref, $msg, $row);
    }
}

function device_watch_ping_up($ip, $timeoutMs = 1000)
{
    $ip = trim((string) $ip);
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP) || !function_exists('shell_exec')) {
        return null;
    }
    $sec = (int) ceil(((int) $timeoutMs) / 1000);
    if ($sec < 1) {
        $sec = 1;
    }
    if ($sec > 8) {
        $sec = 8;
    }
    $out = @shell_exec('ping -c 1 -W ' . $sec . ' ' . escapeshellarg($ip) . ' 2>&1');
    if (!is_string($out) || trim($out) === '') {
        return null;
    }
    if (preg_match('/(\d+)\s+received/i', $out, $m)) {
        return ((int) $m[1]) > 0;
    }
    if (preg_match('/time[=<]\s*[\d.]+\s*ms/i', $out)) {
        return true;
    }
    if (stripos($out, '100% packet loss') !== false || stripos($out, 'unreachable') !== false) {
        return false;
    }
    return null;
}

function device_watch_tick_view($row)
{
    $up = (!is_array($row) || !array_key_exists('last_up', $row) || $row['last_up'] === null || $row['last_up'] === '')
        ? null
        : (int) $row['last_up'];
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

function device_watch_tick_ids($pdo, $config, $ids)
{
    if (!$ids) {
        return array();
    }
    device_watch_ensure($pdo);
    $out = array();
    $n = 0;
    foreach ($ids as $id) {
        if ($n >= 5) {
            break;
        }
        $id = (int) $id;
        if ($id <= 0) {
            continue;
        }
        $st = $pdo->prepare('SELECT * FROM device_watch WHERE id = :id AND enabled = 1 LIMIT 1');
        $st->execute(array(':id' => $id));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            continue;
        }
        $prefRow = device_watch_pref($pdo, (int) $row['tenant_id'], (int) $row['user_id']);
        $interval = device_watch_row_interval($row, $prefRow);
        if (!empty($row['last_check_at']) && (time() - strtotime((string) $row['last_check_at'])) < $interval) {
            $out[] = device_watch_tick_view($row);
            continue;
        }
        $timeoutMs = device_watch_row_timeout($row, $prefRow);
        $up = device_watch_ping_up($row['ip'], $timeoutMs);
        if ($up === null) {
            continue;
        }
        device_watch_apply_check($pdo, $config, $row, $up);
        $fresh = $pdo->prepare('SELECT id, last_up, up_at FROM device_watch WHERE id = :id LIMIT 1');
        $fresh->execute(array(':id' => $id));
        $got = $fresh->fetch(PDO::FETCH_ASSOC);
        $out[] = device_watch_tick_view($got ? $got : $row);
        $n++;
    }
    return $out;
}

function device_watch_cron_slice($pdo, $config)
{
    $stamp = dirname(__DIR__) . '/storage/cache/device_watch.stamp';
    $dir = dirname($stamp);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    if (is_file($stamp) && (time() - (int) @filemtime($stamp)) < 20) {
        return;
    }
    @touch($stamp);
    device_watch_ensure($pdo);
    try {
        $rows = $pdo->query(
            'SELECT id FROM device_watch WHERE enabled = 1 AND (last_check_at IS NULL OR last_check_at < DATE_SUB(NOW(), INTERVAL 90 SECOND)) ORDER BY (last_check_at IS NULL) DESC, last_check_at ASC LIMIT 5'
        )->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        return;
    }
    if ($rows) {
        device_watch_tick_ids($pdo, $config, $rows);
    }
}
