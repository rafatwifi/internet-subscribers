<?php

$isCli = (PHP_SAPI === 'cli');

require_once __DIR__ . '/../includes/bootstrap.php';

if (!$isCli) {
    $key = isset($_GET['key']) ? $_GET['key'] : '';
    $secret = isset($config['cron_secret']) ? (string) $config['cron_secret'] : '';
    if ($secret === '' || !hash_equals($secret, (string) $key)) {
        http_response_code(403);
        echo 'Forbidden';
        exit;
    }
}

// منع تداخل النسخ: الكرون كل دقيقة بينما الجولة قد تطول → بدون قفل يختنق MySQL
$lockPath = dirname(__DIR__) . '/storage/cache/sync_sas_users.lock';
$lockDir = dirname($lockPath);
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0775, true);
}
$lockFp = @fopen($lockPath, 'c');
if (!$lockFp || !@flock($lockFp, LOCK_EX | LOCK_NB)) {
    echo "busy\n";
    exit(0);
}

if (!function_exists('sas_sync_users_from_api')) {
    echo "sas_cache missing\n";
    exit(1);
}

@set_time_limit(0);
$deadline = time() + 50;
$out = array();

$tenants = array();
try {
    $rows = $pdo->query(
        'SELECT t.id,
                m.sync_offset,
                m.syncing_at,
                m.last_ok_at,
                (SELECT COUNT(*) FROM sas_users_cache c WHERE c.tenant_id = t.id) AS n
         FROM tenants t
         LEFT JOIN sas_sync_meta m ON m.tenant_id = t.id
         ORDER BY
           CASE WHEN IFNULL(m.sync_offset,0) > 0 OR m.syncing_at IS NOT NULL THEN 0 ELSE 1 END,
           CASE WHEN m.last_ok_at IS NULL THEN 0 ELSE 1 END,
           m.last_ok_at ASC,
           n DESC,
           t.id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $tid = (int) $row['id'];
        if ($tid <= 0) {
            continue;
        }
        $tenants[] = $row;
    }
} catch (Exception $e) {
    echo "tenants fail\n";
    exit(1);
}

foreach ($tenants as $row) {
    if (time() >= $deadline) {
        break;
    }
    $tid = (int) $row['id'];
    $offset = isset($row['sync_offset']) ? (int) $row['sync_offset'] : 0;
    $syncingAt = !empty($row['syncing_at']) ? strtotime((string) $row['syncing_at']) : 0;
    $lastOk = !empty($row['last_ok_at']) ? strtotime((string) $row['last_ok_at']) : 0;

    // علم syncing بدون offset = عالق/منتهي — لا يُعدّ جولة جارية (كان يعيد المزامنة فوراً)
    if ($offset <= 0 && $syncingAt > 0) {
        try {
            if (function_exists('sas_sync_meta_save')) {
                $GLOBALS['portal_warm_tenant_id'] = $tid;
                sas_sync_meta_save($pdo, array('syncing_at' => null));
            }
        } catch (Exception $eClr) {
        }
        $syncingAt = 0;
    }

    $cacheN = isset($row['n']) ? (int) $row['n'] : 0;
    // شركات كبيرة: نفس المزامنة، لكن بفواصل أطول حتى لا يختنق MySQL
    $staleSec = 300;
    if ($cacheN >= 4000) {
        $staleSec = 1200;
    } elseif ($cacheN >= 2000) {
        $staleSec = 900;
    } elseif ($cacheN >= 800) {
        $staleSec = 600;
    }
    $inProgress = ($offset > 0);
    $stale = (!$lastOk || (time() - $lastOk) >= $staleSec);
    if (!$inProgress && !$stale) {
        continue;
    }

    $GLOBALS['portal_warm_tenant_id'] = $tid;
    if (function_exists('sas_is_ready') && !sas_is_ready($config)) {
        $out[] = 't' . $tid . '=skip_not_ready';
        continue;
    }

    // صفحات أكثر لكل جولة = أقل إعادة دخول للساس، وكتابة مرتبة بدل طوفان عمليات قصيرة
    if ($cacheN >= 2000) {
        $GLOBALS['sas_warm_pages'] = 4;
    } elseif ($cacheN >= 800) {
        $GLOBALS['sas_warm_pages'] = 3;
    } else {
        $GLOBALS['sas_warm_pages'] = 2;
    }

    $reset = (!$inProgress && $stale);
    $guard = 0;
    $ok = false;
    $count = 0;
    $mode = 'error';
    $meta = array();
    $maxGuards = ($cacheN >= 2000) ? 12 : 24;
    do {
        if (time() >= $deadline) {
            break;
        }
        list($ok, $count, $mode, $meta) = sas_sync_users_from_api($pdo, $config, true, $reset);
        $reset = false;
        $guard++;
    } while ($ok && $mode === 'progress' && $guard < $maxGuards && time() < $deadline);
    unset($GLOBALS['sas_warm_pages']);

    $err = (!empty($meta['last_error'])) ? (' err=' . $meta['last_error']) : '';
    $out[] = 't' . $tid . '=' . ($ok ? 'OK' : 'FAIL') . ' mode=' . $mode . ' count=' . (int) $count . $err;

    // بعد جولة على شركة كبيرة: أوقف باقي الشركات في نفس الدقيقة — يمنع تداخل الكتابة على MySQL
    if ($cacheN >= 800) {
        break;
    }
}

unset($GLOBALS['portal_warm_tenant_id']);
echo ($out ? implode(' | ', $out) : 'nothing_due') . "\n";
exit(0);
