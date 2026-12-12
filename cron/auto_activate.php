<?php

/**
 * تفعيل تلقائي للمشتركين المنتهين إذا auto_activate_on_expire = 1
 */

$isCli = (PHP_SAPI === 'cli');

require_once __DIR__ . '/../includes/bootstrap.php';

if (!$isCli) {
    $key = isset($_GET['key']) ? $_GET['key'] : '';
    if (!hash_equals((string) $config['cron_secret'], (string) $key)) {
        http_response_code(403);
        echo 'Forbidden';
        exit;
    }
}

if (function_exists('ensure_subscriber_auto_activate_column')) {
    ensure_subscriber_auto_activate_column($pdo);
}

function auto_activate_skip_file()
{
    return dirname(__DIR__) . '/storage/cache/auto_act_skip.json';
}

function auto_activate_skip_map()
{
    $file = auto_activate_skip_file();
    if (!is_file($file)) {
        return array();
    }
    $data = json_decode((string) @file_get_contents($file), true);
    return is_array($data) ? $data : array();
}

function auto_activate_skip_touch($key, $ttl)
{
    $map = auto_activate_skip_map();
    $map[$key] = time() + (int) $ttl;
    $dir = dirname(auto_activate_skip_file());
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    @file_put_contents(auto_activate_skip_file(), json_encode($map));
}

function auto_activate_skip_hit($key)
{
    $map = auto_activate_skip_map();
    if (empty($map[$key])) {
        return false;
    }
    if ((int) $map[$key] < time()) {
        return false;
    }
    return true;
}

function auto_activate_owner($pdo, $tid)
{
    $tid = (int) $tid;
    $uid = 0;
    try {
        $st = $pdo->prepare('SELECT owner_user_id FROM tenants WHERE id = :t LIMIT 1');
        $st->execute(array(':t' => $tid));
        $uid = (int) $st->fetchColumn();
    } catch (Exception $e) {
        $uid = 0;
    }
    if ($uid <= 0) {
        try {
            $st = $pdo->prepare(
                'SELECT id FROM admin_users WHERE tenant_id = :t AND role = "admin" AND is_active = 1 ORDER BY id ASC LIMIT 1'
            );
            $st->execute(array(':t' => $tid));
            $uid = (int) $st->fetchColumn();
        } catch (Exception $e) {
            $uid = 0;
        }
    }
    $phone = '';
    $name = '';
    if ($uid > 0) {
        try {
            $st = $pdo->prepare('SELECT phone, display_name, username FROM admin_users WHERE id = :id LIMIT 1');
            $st->execute(array(':id' => $uid));
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $phone = trim((string) $row['phone']);
                $name = trim((string) $row['display_name']);
                if ($name === '') {
                    $name = trim((string) $row['username']);
                }
            }
        } catch (Exception $e) {
            $phone = '';
        }
    }
    return array($uid, $phone, $name);
}

function auto_activate_ping($pdo, $config, $tid, $body)
{
    $body = trim((string) $body);
    if ($body === '' || !function_exists('whatsapp_send')) {
        return;
    }
    list($uid, $phone) = auto_activate_owner($pdo, $tid);
    if ($phone === '' || (function_exists('phone_is_placeholder') && phone_is_placeholder($phone))) {
        return;
    }
    $result = whatsapp_send($config, $phone, $body, 'auto_activate_agent');
    if (function_exists('log_message')) {
        $pack = array(
            'success' => !empty($result['success']),
            'phone' => $phone,
            'body' => $body,
            'type' => 'auto_activate_agent',
            'response' => !empty($result['success']) ? 'sent' : 'failed',
            'tenant_id' => (int) $tid,
        );
        try {
            log_message($pdo, 0, $pack);
        } catch (Exception $e) {
        }
    }
}

function auto_activate_cron_run($pdo, $config)
{
    $out = array(
        'checked' => 0,
        'activated' => 0,
        'failed' => 0,
        'skipped' => 0,
        'by_tenant' => array(),
        'time' => date('Y-m-d H:i:s'),
    );
    $runner = function ($tid, $cfg) use ($pdo, &$out) {
        $GLOBALS['portal_warm_tenant_id'] = (int) $tid;
        list($ownerId, $ownerPhone, $ownerName) = auto_activate_owner($pdo, $tid);
        if ($ownerId > 0) {
            $_SESSION['admin_logged_in'] = 1;
            $_SESSION['admin_user_id'] = $ownerId;
            $_SESSION['admin_tenant_id'] = (int) $tid;
            $_SESSION['admin_role'] = 'admin';
            $_SESSION['admin_username'] = $ownerName;
            $_SESSION['admin_display_name'] = $ownerName;
        }
    $part = array('tenant_id' => (int) $tid, 'checked' => 0, 'activated' => 0, 'failed' => 0, 'skipped' => 0, 'errors' => array());
    try {
        $st = $pdo->prepare(
            'SELECT s.id AS local_id, s.sas_username, c.username, c.profile_id, c.profile_name, c.expire_at, c.provider
             FROM subscribers s
             INNER JOIN sas_users_cache c
                 ON c.tenant_id = s.tenant_id AND c.username = s.sas_username
             WHERE s.tenant_id = :t
               AND s.auto_activate_on_expire = 1
               AND s.sas_username IS NOT NULL AND s.sas_username <> ""
               AND c.expire_at IS NOT NULL
               AND c.expire_at < NOW()
               AND (c.provider IS NULL OR c.provider = "" OR c.provider = "sas")
             ORDER BY c.expire_at ASC
             LIMIT 30'
        );
        $st->execute(array(':t' => (int) $tid));
        $rows = $st->fetchAll();
    } catch (Exception $e) {
        $part['errors'][] = $e->getMessage();
        return $part;
    }
    foreach ($rows as $row) {
        $part['checked']++;
        $out['checked']++;
        $username = isset($row['username']) ? trim((string) $row['username']) : '';
        if ($username === '' || !function_exists('sas_write_user')) {
            $part['skipped']++;
            $out['skipped']++;
            continue;
        }
        $skipKey = (int) $tid . '|' . strtolower($username);
        if (auto_activate_skip_hit($skipKey)) {
            $part['skipped']++;
            $out['skipped']++;
            continue;
        }
        $fields = array(
            'profile_id' => isset($row['profile_id']) ? (string) (int) $row['profile_id'] : '0',
            'profile_name' => isset($row['profile_name']) ? (string) $row['profile_name'] : '',
            'units' => '1',
            'pay_mode' => 'credit',
            'send_whatsapp' => '1',
            'send_old_debts' => '0',
            'message_note' => 'تجديد تلقائي — آجل',
        );
        $write = sas_write_user($pdo, $cfg, 'sas_activate_credit', $username, $fields);
        $ok = is_array($write) && !empty($write[0]);
        $msg = (is_array($write) && isset($write[1])) ? (string) $write[1] : '';
        $who = $username;
        $pkg = isset($row['profile_name']) ? trim((string) $row['profile_name']) : '';
        if ($ok) {
            auto_activate_ping(
                $pdo,
                $cfg,
                $tid,
                "تم التجديد التلقائي\nالمشترك: " . $who . ($pkg !== '' ? ("\nالباقة: " . $pkg) : '') . "\nفاتورة آجل"
            );
            $part['activated']++;
            $out['activated']++;
            if (function_exists('activity_log')) {
                activity_log(
                    $pdo,
                    (int) $row['local_id'],
                    'subscriber',
                    (int) $row['local_id'],
                    'auto_activate',
                    'تفعيل تلقائي عند الانتهاء',
                    'اليوزرنيم: ' . $username . "\n" . $msg
                );
            }
        } else {
            $part['failed']++;
            $out['failed']++;
            auto_activate_skip_touch($skipKey, 6 * 3600);
            $low = function_exists('mb_strtolower') ? mb_strtolower($msg, 'UTF-8') : strtolower($msg);
            $noCards = ($msg !== '' && (
                strpos($low, 'كرت') !== false || strpos($low, 'كروت') !== false
                || strpos($low, 'card') !== false || strpos($low, 'pin') !== false
                || strpos($low, 'quota') !== false || strpos($msg, 'رصيد') !== false
            ));
            $why = $noCards ? 'ماكو كروت متاحة' : ($msg !== '' ? $msg : 'فشل التفعيل');
            auto_activate_ping(
                $pdo,
                $cfg,
                $tid,
                "فشل التجديد التلقائي\nالمشترك: " . $who . "\nالسبب: " . $why
            );
            if (count($part['errors']) < 8) {
                $part['errors'][] = $username . ': ' . ($msg !== '' ? $msg : 'fail');
            }
        }
    }
        return $part;
    };
    if (function_exists('schedule_each_tenant')) {
        $parts = schedule_each_tenant($pdo, $config, function ($tid, $cfg, $sched) use ($runner) {
            return $runner($tid, $cfg);
        });
        $out['by_tenant'] = $parts;
    } else {
        $out['by_tenant'][] = $runner(function_exists('current_tenant_id') ? (int) current_tenant_id() : 1, $config);
    }
    return $out;
}

if (!defined('AUTO_ACTIVATE_EMBED')) {
    $out = auto_activate_cron_run($pdo, $config);
    $json = json_encode($out);
    if ($isCli) {
        echo $json . PHP_EOL;
    } else {
        header('Content-Type: application/json; charset=utf-8');
        echo $json;
    }
}
