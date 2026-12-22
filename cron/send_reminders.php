<?php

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

$graceDays = isset($config['grace_days']) ? (int) $config['grace_days'] : 2;

$pdo->exec(
    "UPDATE subscriptions SET status = 'expired'
     WHERE status = 'active' AND end_date < CURDATE()"
);

$sql = "SELECT i.*, s.name, s.phone
        FROM invoices i
        JOIN subscribers s ON s.id = i.subscriber_id
        WHERE i.status = 'unpaid'
          AND i.due_date <= DATE_SUB(CURDATE(), INTERVAL :grace DAY)
          AND (
                i.reminder_sent_at IS NULL
                OR i.reminder_sent_at < DATE_SUB(NOW(), INTERVAL 1 DAY)
              )";

$stmt = $pdo->prepare($sql);
$stmt->bindValue(':grace', $graceDays, PDO::PARAM_INT);
$stmt->execute();
$rows = $stmt->fetchAll();

$sent = 0;
$failed = 0;
$skipped = 0;

foreach ($rows as $row) {
    $row['_wa_case'] = 'reminder_auto';
    $msg = reminder_message($row, $config);
    $waSession = function_exists('whatsapp_session_for_subscriber')
        ? whatsapp_session_for_subscriber($pdo, (int) $row['subscriber_id'], 0)
        : '';
    if ($waSession === '') {
        $skipped++;
        continue;
    }
    $result = whatsapp_send($config, $row['phone'], $msg, 'reminder_auto', $waSession);
    log_message($pdo, (int) $row['subscriber_id'], $result);

    if (!empty($result['success'])) {
        $pdo->prepare(
            'UPDATE invoices
             SET reminder_sent_at = NOW(), reminder_count = reminder_count + 1
             WHERE id = :id'
        )->execute(array(':id' => $row['id']));
        $sent++;
    } elseif (!empty($result['skipped'])) {
        $skipped++;
    } else {
        $failed++;
    }
}

$expiry = array('sent' => 0, 'failed' => 0, 'skipped' => 0, 'checked' => 0);
if (function_exists('schedule_each_tenant')) {
    $expiryParts = schedule_each_tenant($pdo, $config, function ($tid, $cfg, $sched) use ($pdo) {
        return function_exists('run_expiry_soon_reminders')
            ? run_expiry_soon_reminders($pdo, $cfg, 80)
            : array();
    });
    foreach ($expiryParts as $part) {
        if (!is_array($part)) {
            continue;
        }
        $expiry['sent'] += isset($part['sent']) ? (int) $part['sent'] : 0;
        $expiry['failed'] += isset($part['failed']) ? (int) $part['failed'] : 0;
        $expiry['skipped'] += isset($part['skipped']) ? (int) $part['skipped'] : 0;
        $expiry['checked'] += isset($part['checked']) ? (int) $part['checked'] : 0;
    }
} else {
    $expiry = run_expiry_soon_reminders($pdo, $config, 200);
}

$cardDebt = array('checked' => 0, 'sent' => 0, 'failed' => 0);
if (function_exists('run_card_debt_reminders')) {
    $cardDebt = run_card_debt_reminders($pdo, $config, 40);
}
if (is_file(__DIR__ . '/../includes/portal_warm.php')) {
    require_once __DIR__ . '/../includes/portal_warm.php';
    if (function_exists('portal_warm_schedule')) {
        @portal_warm_schedule(0);
    }
}
$waRetry = 0;
if (function_exists('wa_retry_due_batch')) {
    try {
        $waRetry = (int) wa_retry_due_batch($pdo, $config, 2);
    } catch (Exception $e) {
        $waRetry = 0;
    }
}

$summary = array(
    'debt' => array(
        'checked' => count($rows),
        'sent' => $sent,
        'failed' => $failed,
        'skipped' => $skipped,
        'grace_days' => $graceDays,
    ),
    'expiry_soon' => $expiry,
    'card_debt' => $cardDebt,
    'wa_retry' => $waRetry,
    'expiry_auto_enabled' => !empty($config['expiry_auto_remind_enabled']),
    'expiry_auto_days' => isset($config['expiry_auto_remind_days']) ? (int) $config['expiry_auto_remind_days'] : 1,
    'time' => date('Y-m-d H:i:s'),
);

try {
    if (isset($pdo, $config)) {
        require_once __DIR__ . '/../includes/device_watch.php';
        device_watch_cron_slice($pdo, $config);
        require_once __DIR__ . '/../includes/cpe_check.php';
        require_once __DIR__ . '/../includes/devices.php';
        cpe_check_slice($pdo, $config, 80);
        if (!defined('AUTO_ACTIVATE_EMBED')) {
            define('AUTO_ACTIVATE_EMBED', 1);
        }
        require_once __DIR__ . '/auto_activate.php';
        if (function_exists('auto_activate_cron_run')) {
            $summary['auto_activate'] = auto_activate_cron_run($pdo, $config);
        }
        if (function_exists('portal_backup_auto_tick')) {
            portal_backup_auto_tick($pdo);
        }
    }
} catch (Exception $eDw) {
}
$json = json_encode($summary);
if ($isCli) {
    echo $json . PHP_EOL;
} else {
    header('Content-Type: application/json; charset=utf-8');
    echo $json;
}
