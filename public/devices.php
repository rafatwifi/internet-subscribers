<?php

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login();
require_perm('devices');

if (function_exists('devices_system_is_on') && !devices_system_is_on()) {
    flash('error', (isset($lang) && $lang === 'en') ? 'Network devices are off' : 'قسم أجهزة الشبكة متوقف');
    redirect('index.php');
}

ensure_network_devices_schema($pdo);
$isEn = (isset($lang) && $lang === 'en');

if (isset($_GET['tab']) && (string) $_GET['tab'] === 'watch') {
    require __DIR__ . '/device_watch_ui.php';
    exit;
}

if (isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    $op = (string) $_GET['ajax'];
    if ($op === 'live_one') {
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        $row = devices_get($pdo, $id);
        if (!$row) {
            echo json_encode(array('ok' => false, 'error' => 'missing'));
            exit;
        }
        $doPoll = !isset($_GET['poll']) || (string) $_GET['poll'] !== '0';
        $meta = array();
        $st = isset($row['status']) ? (string) $row['status'] : 'unknown';
        $polledAt = !empty($row['polled_at']) ? strtotime((string) $row['polled_at']) : 0;
        if ($doPoll && (!$polledAt || (time() - $polledAt) >= 40)) {
            list($okP, $st, $meta) = devices_poll($pdo, $row);
            $row = devices_get($pdo, $id);
            unset($okP);
        }
        $pub = devices_row_public($row);
        $linked = devices_subscribers_for_device($pdo, $row);
        $linkedOut = array();
        foreach ($linked as $ls) {
            $linkedOut[] = array(
                'username' => isset($ls['username']) ? (string) $ls['username'] : '',
                'display_name' => trim((string) (isset($ls['display_name']) ? $ls['display_name'] : (isset($ls['firstname']) ? $ls['firstname'] : ''))),
                'mac_address' => isset($ls['mac_address']) ? (string) $ls['mac_address'] : '',
            );
        }
        echo json_encode(array(
            'ok' => true,
            'status' => $st,
            'device' => $pub,
            'live' => isset($meta['live']) ? $meta['live'] : null,
            'linked' => $linkedOut,
            'labels' => array(
                'status' => devices_status_label($st, $lang),
                'type' => devices_type_label($row['device_type'], $lang),
                'role' => devices_role_label($row['device_role'], $lang),
                'login' => devices_login_label(isset($pub['login_ok']) ? $pub['login_ok'] : null, $lang),
            ),
        ));
        exit;
    }
    if ($op === 'live_table') {
        $filters = array(
            'q' => isset($_GET['q']) ? (string) $_GET['q'] : '',
            'type' => isset($_GET['type']) ? (string) $_GET['type'] : '',
            'role' => isset($_GET['role']) ? (string) $_GET['role'] : '',
            'status' => isset($_GET['status']) ? (string) $_GET['status'] : '',
            'agent' => isset($_GET['agent']) ? (string) $_GET['agent'] : '',
        );
        $rows = devices_list($pdo, $filters);
        $out = array();
        foreach ($rows as $r) {
            $out[] = devices_row_public($r);
        }
        echo json_encode(array(
            'ok' => true,
            'rows' => $out,
            'stats' => devices_count_by_status($pdo),
        ));
        exit;
    }
    if ($op === 'clients') {
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        $row = devices_get($pdo, $id);
        if (!$row) {
            echo json_encode(array('ok' => false));
            exit;
        }
        $wantPoll = !isset($_GET['poll']) || (string) $_GET['poll'] !== '0';
        $polledAt = !empty($row['polled_at']) ? strtotime((string) $row['polled_at']) : 0;
        if ($wantPoll && (!$polledAt || (time() - $polledAt) >= 40)) {
            devices_poll($pdo, $row);
            $row = devices_get($pdo, $id);
        }
        $ssid = '';
        if ($row && !empty($row['live_snap'])) {
            $snapLive = json_decode((string) $row['live_snap'], true);
            if (is_array($snapLive) && !empty($snapLive['ssid'])) {
                $ssid = (string) $snapLive['ssid'];
            }
        }
        $pub = $row ? devices_row_public($row) : array();
        $clients = devices_clients_for($pdo, $id, false);
        $byMac = array();
        try {
            $stMac = $pdo->prepare('SELECT username, display_name, mac_address, framed_ip FROM sas_users_cache WHERE tenant_id = :t AND mac_address IS NOT NULL AND mac_address <> ""');
            $stMac->execute(array(':t' => (int) $row['tenant_id']));
            foreach ($stMac->fetchAll(PDO::FETCH_ASSOC) as $sr) {
                $fold = devices_mac_fold($sr['mac_address']);
                if ($fold !== '') {
                    $byMac[$fold] = $sr;
                }
            }
        } catch (Exception $eMac) {
            $byMac = array();
        }
        $outC = array();
        foreach ($clients as $c) {
            $mac = isset($c['mac']) ? (string) $c['mac'] : '';
            $fold = devices_mac_fold($mac);
            $sub = ($fold !== '' && isset($byMac[$fold])) ? $byMac[$fold] : null;
            $outC[] = array(
                'name' => isset($c['sta_name']) ? (string) $c['sta_name'] : '',
                'mac' => $mac,
                'signal' => isset($c['signal_dbm']) && $c['signal_dbm'] !== null && $c['signal_dbm'] !== '' ? (float) $c['signal_dbm'] : null,
                'ccq' => isset($c['ccq']) && $c['ccq'] !== null && $c['ccq'] !== '' ? (float) $c['ccq'] : null,
                'sinr' => isset($c['sinr']) && $c['sinr'] !== null && $c['sinr'] !== '' ? (float) $c['sinr'] : null,
                'uptime' => devices_dur_text(isset($c['uptime_txt']) ? $c['uptime_txt'] : ''),
                'ssid' => $ssid,
                'online' => !empty($c['online']) ? 1 : 0,
                'last_seen' => isset($c['last_seen_at']) ? (string) $c['last_seen_at'] : '',
                'ip' => $sub && !empty($sub['framed_ip']) ? (string) $sub['framed_ip'] : '',
                'subscriber' => $sub ? (trim((string) $sub['display_name']) !== '' ? (string) $sub['display_name'] : (string) $sub['username']) : '',
                'user' => $sub ? (string) $sub['username'] : '',
            );
        }
        echo json_encode(array('ok' => true, 'device' => $pub, 'clients' => $outC));
        exit;
    }
    echo json_encode(array('ok' => false, 'error' => 'bad_op'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf(post('csrf'))) {
        flash('error', $isEn ? 'Invalid request' : 'طلب غير صالح');
        redirect('devices.php');
    }
    $action = post('action');

    if ($action === 'save') {
        $id = (int) post('id', '0');
        $devType = post('device_type', 'ubiquiti');
        $fields = array(
            'name' => post('name', ''),
            'site' => post('site', ''),
            'device_type' => $devType,
            'device_role' => post('device_role', 'ap'),
            'mgmt_ip' => post('mgmt_ip', ''),
            'mgmt_port' => (int) post('mgmt_port', '0'),
            'username' => ($devType === 'mimosa') ? '' : post('username', ''),
            'password' => post('password', ''),
            'mac' => '',
            'notes' => post('notes', ''),
            'agent_user_id' => (int) post('agent_user_id', '0'),
        );
        list($ok, $err, $newId) = devices_save($pdo, $id, $fields);
        if ($ok) {
            if (function_exists('activity_log')) {
                activity_log(
                    $pdo,
                    0,
                    'network_device',
                    (int) $newId,
                    $id > 0 ? 'device_edit' : 'device_add',
                    ($id > 0 ? 'تعديل جهاز: ' : 'إضافة جهاز: ') . $fields['name'],
                    $fields['mgmt_ip']
                );
            }
            $row = devices_get($pdo, (int) $newId);
            $extra = '';
            if ($row) {
                list($okP, $st, $meta) = devices_poll($pdo, $row);
                $row = devices_get($pdo, (int) $newId);
                $extra = devices_poll_flash_extra($row, $meta, $isEn);
                unset($okP, $st);
            }
            flash('success', ($isEn ? 'Saved' : 'تم الحفظ') . $extra);
            redirect('devices.php?id=' . (int) $newId);
        }
        $msg = $isEn ? 'Could not save' : 'ما انحفظ';
        if ($err === 'ip') {
            $msg = $isEn ? 'Valid IP required' : 'آيبـي صحيح مطلوب';
        } elseif ($err === 'name') {
            $msg = $isEn ? 'Name required' : 'الاسم مطلوب';
        }
        flash('error', $msg);
        redirect('devices.php' . ($id > 0 ? ('?edit=' . $id) : '?new=1'));
    }

    if ($action === 'discover') {
        $hits = array();
        $err = 'ip';
        if (function_exists('devices_scan_range')) {
            list($hits, $err) = devices_scan_range(
                $pdo,
                post('device_type', 'ubiquiti'),
                post('range_from', ''),
                post('range_to', ''),
                post('username', ''),
                post('password', ''),
                (int) post('mgmt_port', '0')
            );
        }
        if ($err !== '') {
            flash('error', $isEn ? 'Check the IP range' : 'تأكد من رنج الآيبي');
            redirect('devices.php?new=1');
        }
        $_SESSION['dev_scan'] = array(
            'type' => function_exists('devices_canonical_type') ? devices_canonical_type(post('device_type', 'ubiquiti')) : post('device_type', 'ubiquiti'),
            'port' => (int) post('mgmt_port', '0'),
            'user' => post('username', ''),
            'pass' => post('password', ''),
            'role' => post('device_role', 'ap'),
            'hits' => $hits,
        );
        if (!$hits) {
            flash('error', $isEn ? 'Nothing answered on that range' : 'ماكو جهاز رد على هذا الرنج');
        }
        redirect('devices.php?new=1&found=1');
    }

    if ($action === 'add_found') {
        $scan = (isset($_SESSION['dev_scan']) && is_array($_SESSION['dev_scan'])) ? $_SESSION['dev_scan'] : array();
        $allowed = array();
        if (!empty($scan['hits']) && is_array($scan['hits'])) {
            foreach ($scan['hits'] as $h) {
                if (!empty($h['ip']) && empty($h['exists'])) {
                    $allowed[(string) $h['ip']] = $h;
                }
            }
        }
        $picked = (isset($_POST['pick']) && is_array($_POST['pick'])) ? $_POST['pick'] : array();
        $names = (isset($_POST['dev_name']) && is_array($_POST['dev_name'])) ? $_POST['dev_name'] : array();
        $devType = function_exists('devices_canonical_type')
            ? devices_canonical_type(post('device_type', isset($scan['type']) ? $scan['type'] : 'ubiquiti'))
            : post('device_type', 'ubiquiti');
        $n = 0;
        foreach ($picked as $ipRaw) {
            $ip = trim((string) $ipRaw);
            if ($ip === '' || !isset($allowed[$ip])) {
                continue;
            }
            $nameKey = str_replace('.', '_', $ip);
            $name = isset($names[$nameKey]) ? trim((string) $names[$nameKey]) : '';
            if ($name === '') {
                $name = $ip;
            }
            list($ok) = devices_save($pdo, 0, array(
                'name' => $name,
                'site' => post('site', ''),
                'device_type' => $devType,
                'device_role' => post('device_role', 'ap'),
                'mgmt_ip' => $ip,
                'mgmt_port' => (int) post('mgmt_port', '0'),
                'username' => ($devType === 'mimosa') ? '' : post('username', ''),
                'password' => post('password', ''),
                'mac' => '',
                'notes' => post('notes', ''),
                'agent_user_id' => (int) post('agent_user_id', '0'),
            ));
            if ($ok) {
                $n++;
            }
        }
        unset($_SESSION['dev_scan']);
        flash($n > 0 ? 'success' : 'error', $n > 0
            ? (($isEn ? 'Added ' : 'انضاف ') . (int) $n)
            : ($isEn ? 'Nothing selected' : 'ما اخترت جهاز'));
        redirect('devices.php');
    }

    if ($action === 'delete_many') {
        $ids = (isset($_POST['ids']) && is_array($_POST['ids'])) ? $_POST['ids'] : array();
        $n = 0;
        foreach ($ids as $idRaw) {
            $id = (int) $idRaw;
            if ($id <= 0) {
                continue;
            }
            $row = devices_get($pdo, $id);
            if ($row && devices_delete($pdo, $id)) {
                if (function_exists('activity_log')) {
                    activity_log($pdo, 0, 'network_device', $id, 'device_delete', 'حذف جهاز: ' . $row['name'], $row['mgmt_ip']);
                }
                $n++;
            }
        }
        flash($n > 0 ? 'success' : 'error', $n > 0
            ? (($isEn ? 'Deleted ' : 'انحذف ') . (int) $n)
            : ($isEn ? 'Nothing selected' : 'ما اخترت جهاز'));
        redirect('devices.php');
    }

    if ($action === 'delete') {
        $id = (int) post('id', '0');
        $row = devices_get($pdo, $id);
        if ($row && devices_delete($pdo, $id)) {
            if (function_exists('activity_log')) {
                activity_log($pdo, 0, 'network_device', $id, 'device_delete', 'حذف جهاز: ' . $row['name'], $row['mgmt_ip']);
            }
            flash('success', $isEn ? 'Deleted' : 'تم الحذف');
        } else {
            flash('error', $isEn ? 'Not found' : 'ماكو جهاز');
        }
        redirect('devices.php');
    }

    if ($action === 'transfer') {
        $id = (int) post('id', '0');
        $to = (int) post('to_agent', '0');
        if (devices_transfer($pdo, $id, $to)) {
            if (function_exists('activity_log')) {
                activity_log($pdo, 0, 'network_device', $id, 'device_transfer', 'نقل جهاز لوكيل', 'agent=' . $to);
            }
            flash('success', $isEn ? 'Transferred' : 'تم النقل');
        } else {
            flash('error', $isEn ? 'Transfer failed' : 'فشل النقل');
        }
        redirect('devices.php?id=' . $id);
    }

    if ($action === 'import') {
        $csv = '';
        if (!empty($_FILES['csv']['tmp_name']) && is_uploaded_file($_FILES['csv']['tmp_name'])) {
            $csv = file_get_contents($_FILES['csv']['tmp_name']);
        } else {
            $csv = (string) post('csv_text', '');
        }
        list($nOk, $nFail, $why) = devices_import_csv($pdo, $csv);
        if ($why === 'header' || $why === 'empty') {
            flash('error', $isEn ? 'Bad CSV' : 'ملف CSV غير صالح');
        } else {
            flash('success', ($isEn ? 'Imported: ' : 'تم الاستيراد: ') . $nOk . ($nFail ? ((' / ' . ($isEn ? 'failed ' : 'فشل ') . $nFail)) : ''));
        }
        redirect('devices.php');
    }

    if ($action === 'poll_one') {
        $id = (int) post('id', '0');
        $row = devices_get($pdo, $id);
        if ($row) {
            list($okP, $st, $meta) = devices_poll($pdo, $row);
            $row = devices_get($pdo, $id);
            $extra = devices_poll_flash_extra($row, isset($meta) ? $meta : array(), $isEn);
            flash($okP ? 'success' : 'error', $okP
                ? (($isEn ? 'Updated: ' : 'تحديث: ') . devices_status_label($st, $lang) . $extra)
                : ($isEn ? 'Poll failed' : 'فشل التحديث'));
            redirect('devices.php?id=' . $id);
        }
        redirect('devices.php');
    }

    if ($action === 'poll_all') {
        $rows = devices_list($pdo, array());
        $n = 0;
        foreach ($rows as $row) {
            list($okP) = devices_poll($pdo, $row);
            if ($okP) {
                $n++;
            }
            if ($n >= 40) {
                break;
            }
        }
        flash('success', ($isEn ? 'Polled: ' : 'تم فحص: ') . $n);
        redirect('devices.php');
    }

    if ($action === 'apply_freq') {
        $id = (int) post('id', '0');
        $row = devices_get($pdo, $id);
        if ($row) {
            list($okA, $errA) = devices_apply_best_freq($pdo, $row);
            flash($okA ? 'success' : 'error', $okA
                ? ($isEn ? 'Frequency applied' : 'تم ضبط التردد')
                : (($isEn ? 'Could not set frequency' : 'ما انضبط التردد') . ($errA ? (': ' . $errA) : '')));
            redirect('devices.php?id=' . $id);
        }
        redirect('devices.php');
    }

    redirect('devices.php');
}

if (isset($_GET['export']) && (string) $_GET['export'] === '1') {
    $csv = devices_export_csv($pdo, array(
        'q' => isset($_GET['q']) ? (string) $_GET['q'] : '',
        'type' => isset($_GET['type']) ? (string) $_GET['type'] : '',
        'role' => isset($_GET['role']) ? (string) $_GET['role'] : '',
        'status' => isset($_GET['status']) ? (string) $_GET['status'] : '',
        'agent' => isset($_GET['agent']) ? (string) $_GET['agent'] : '',
    ));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="network-devices.csv"');
    echo "\xEF\xBB\xBF";
    echo $csv;
    exit;
}

$q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
$filterType = isset($_GET['type']) ? (string) $_GET['type'] : '';
$filterRole = isset($_GET['role']) ? (string) $_GET['role'] : '';
$filterStatus = isset($_GET['status']) ? (string) $_GET['status'] : '';
$filterAgent = isset($_GET['agent']) ? (string) $_GET['agent'] : '';
$viewId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$isNew = isset($_GET['new']) && (string) $_GET['new'] === '1';

$filters = array(
    'q' => $q,
    'type' => $filterType,
    'role' => $filterRole,
    'status' => $filterStatus,
    'agent' => $filterAgent,
);
$rows = devices_list($pdo, $filters);
$clientHits = ($q !== '' && function_exists('devices_client_search')) ? devices_client_search($pdo, $q) : array();
$stats = devices_count_by_status($pdo);
$agents = devices_agents_for_select($pdo);
$mePick = function_exists('current_admin') ? current_admin() : null;
if ($mePick) {
    $haveMe = false;
    foreach ($agents as $agHave) {
        if ((int) $agHave['id'] === (int) $mePick['id']) {
            $haveMe = true;
            break;
        }
    }
    if (!$haveMe) {
        array_unshift($agents, array(
            'id' => (int) $mePick['id'],
            'username' => isset($mePick['username']) ? $mePick['username'] : '',
            'display_name' => $isEn ? 'You' : 'أنت',
            'is_active' => 1,
            'kind' => 'agent',
            'role' => isset($mePick['role']) ? $mePick['role'] : 'admin',
        ));
    }
}
$siteHints = array();
try {
    $stSites = $pdo->prepare('SELECT site FROM network_devices WHERE tenant_id = :t AND site <> "" GROUP BY site ORDER BY MIN(id) ASC');
    $stSites->execute(array(':t' => function_exists('current_tenant_id') ? (int) current_tenant_id() : 1));
    foreach ($stSites->fetchAll(PDO::FETCH_COLUMN) as $siteHint) {
        $siteHint = trim((string) $siteHint);
        if ($siteHint !== '') {
            $siteHints[] = $siteHint;
        }
    }
} catch (Exception $eSites) {
    $siteHints = array();
}
$types = devices_types();
$roles = devices_roles();
$statuses = devices_statuses();

$editRow = null;
if ($editId > 0) {
    $editRow = devices_get($pdo, $editId);
}
$viewRow = null;
if ($viewId > 0 && !$editRow && !$isNew) {
    $viewRow = devices_get($pdo, $viewId);
}
$linkedSubs = ($viewRow && function_exists('devices_subscribers_for_device'))
    ? devices_subscribers_for_device($pdo, $viewRow)
    : array();

$formRow = $editRow ? $editRow : array(
    'id' => 0,
    'name' => '',
    'site' => '',
    'device_type' => 'ubiquiti',
    'mgmt_port' => 0,
    'device_role' => 'ap',
    'mgmt_ip' => '',
    'username' => '',
    'password' => '',
    'mac' => '',
    'notes' => '',
    'agent_user_id' => 0,
);
if (function_exists('is_agent_user') && is_agent_user() && function_exists('current_admin')) {
    $formMe = current_admin();
    if ($formMe) {
        $formRow['agent_user_id'] = (int) $formMe['id'];
    }
}
$showForm = $isNew || $editRow;
$detailOnly = ($viewRow && !$showForm);
$scan = (isset($_GET['found']) && isset($_SESSION['dev_scan']) && is_array($_SESSION['dev_scan']))
    ? $_SESSION['dev_scan']
    : array();
$scanHits = (!empty($scan['hits']) && is_array($scan['hits'])) ? $scan['hits'] : array();

render_header($detailOnly
    ? (($isEn ? 'Device · ' : 'جهاز · ') . $viewRow['name'])
    : ($isEn ? 'Network devices' : 'أجهزة الشبكة'), 'devices');
?>
<style>
.dev-stats { display:grid; grid-template-columns:repeat(5,minmax(0,1fr)); gap:8px; margin:0 0 12px; }
@media (max-width:900px){ .dev-stats{ grid-template-columns:repeat(2,minmax(0,1fr)); } }
.dev-stat { border-radius:12px; padding:10px 12px; background:rgba(15,23,42,.04); }
.dev-stat b { display:block; font-size:20px; font-weight:800; }
.dev-stat span { font-size:11px; font-weight:700; color:#64748b; }
.dev-stat.is-ok b { color:#15803d; }
.dev-stat.is-full b { color:#c2410c; }
.dev-stat.is-timeout b { color:#b45309; }
.dev-stat.is-off b { color:#be123c; }
#devicesTable.table-compact th,#devicesTable.table-compact td{
  padding:6px 8px!important; font-size:12.5px!important; line-height:1.25!important;
  white-space:nowrap; vertical-align:middle!important;
}
#devicesTable .dev-name{ font-weight:800; color:#1c4fd8; text-decoration:none; }
#devicesTable .dev-name:hover{ text-decoration:underline; }
.badge{ display:inline-block; padding:2px 7px; border-radius:6px; font-size:11px; font-weight:800; }
.badge.ok{ background:rgba(34,197,94,.15); color:#15803d; }
.badge.full_load{ background:rgba(249,115,22,.18); color:#c2410c; }
.badge.timeout{ background:rgba(234,179,8,.2); color:#a16207; }
.badge.offline{ background:rgba(244,63,94,.16); color:#be123c; }
.badge.unknown{ background:rgba(100,116,139,.14); color:#475569; }
.dev-ico{
  display:inline-flex; align-items:center; justify-content:center;
  width:22px; height:22px; border-radius:6px; font-size:10px; font-weight:800; color:#0f172a;
  margin-inline-end:4px; vertical-align:middle;
}
.dev-ico.powerbeam{ background:#93c5fd; }
.dev-ico.litebeam{ background:#86efac; }
.dev-ico.nanostation{ background:#fdba74; }
.dev-ico.mimosa{ background:#c4b5fd; }
.dev-ico.mikrotik{ background:#67e8f9; }
.dev-actions{ display:inline-flex; gap:6px; flex-wrap:wrap; align-items:center; }
.dev-actions form{ display:inline; margin:0; }
.dev-panel{ margin-top:12px; }
.dev-radio{ font-variant-numeric:tabular-nums; font-weight:700; color:#334155; }
.dev-adv-filter{
  display:flex; flex-wrap:wrap; gap:8px; align-items:center;
  margin:0 0 12px; padding:10px; border-radius:12px;
  background:#fff; border:1px solid #e2e8f0;
}
.dev-adv-filter input[type="search"],
.dev-adv-filter input[name="q"],
.dev-adv-filter select{
  min-height:38px; border:1px solid #d8dee8; border-radius:10px;
  padding:6px 12px; font:inherit; font-weight:700; background:#fff; color:#334155;
}
.dev-adv-filter input[name="q"]{ flex:1 1 220px; min-width:180px; }
.dev-adv-filter select{ flex:0 1 140px; min-width:120px; }
.dev-adv-filter .btn{ border-radius:10px; min-height:38px; padding:0 16px; font-weight:800; }
.dev-live-bar{ display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin:0 0 10px; }
.dev-live-bar .live-chip{
  border:1px solid #d8dee8; background:#fff; border-radius:999px;
  padding:5px 12px; font-size:12px; font-weight:800; cursor:pointer; color:#475569;
}
.dev-live-bar .live-chip.is-on{ background:#16a34a; border-color:#16a34a; color:#fff; }
.dev-live-bar .live-chip.is-mid{ background:#0ea5e9; border-color:#0ea5e9; color:#fff; }
.dw-tabs{ display:flex; gap:6px; margin:0 0 8px; flex-wrap:wrap; }
.dw-tabs a{ display:inline-flex; align-items:center; min-height:30px; padding:0 12px; border-radius:9px; background:#fff; border:1px solid #e2e8f0; color:#334155; font-size:12px; font-weight:800; text-decoration:none; }
.dw-tabs a.on{ background:#0f172a; color:#fff; border-color:#0f172a; }
.dev-board{ margin:0 -8px 0; min-height:calc(100vh - 108px); background:#fff; border:1px solid #e6ebf2; border-radius:14px; display:flex; flex-direction:column; overflow:hidden; }
.dev-board-bar{ display:flex; align-items:center; justify-content:space-between; gap:10px; padding:10px 14px; border-bottom:1px solid #eef2f6; }
.dev-board-bar h2{ margin:0; font-size:16px; font-weight:800; }
.dev-board-bar h2 small{ font-weight:700; color:#64748b; margin-inline-start:6px; }
.dev-search-anchor{ position:relative; }
.dev-ops{ position:relative; }
.dev-search-btn,.dev-ops-btn{ border:0; background:#0f172a; color:#fff; border-radius:10px; min-height:36px; padding:0 16px; font-weight:800; cursor:pointer; }
.dev-ops-menu{ display:none; position:absolute; top:calc(100% + 6px); inset-inline-start:0; z-index:40; width:min(280px, calc(100vw - 24px)); max-height:min(70vh, 520px); overflow:auto; background:#fff; border:1px solid #e2e8f0; border-radius:12px; box-shadow:0 12px 28px rgba(15,23,42,.12); padding:6px; }
.dev-ops-menu.is-open{ display:flex; flex-direction:column; gap:4px; }
.dev-ops-menu > a,.dev-ops-menu > button,.dev-ops-menu form > button{ border:0; background:#f8fafc; border-radius:8px; min-height:36px; padding:0 12px; text-align:start; font-size:13px; font-weight:800; cursor:pointer; color:#0f172a; text-decoration:none; display:flex; align-items:center; width:100%; box-sizing:border-box; }
.dev-ops-menu > a[hidden],.dev-ops-menu > button[hidden]{ display:none !important; }
.dev-ops-menu > a:hover,.dev-ops-menu > button:hover,.dev-ops-menu form > button:hover{ background:#eef2ff; }
.dev-ops-menu form{ margin:0; }
.dev-ops-menu .dev-ops-file{ display:flex; align-items:center; min-height:36px; padding:0 12px; border-radius:8px; background:#f8fafc; font-size:13px; font-weight:800; cursor:pointer; }
.dev-ops-menu .dev-ops-file input{ display:none; }
.dev-ops-menu .dev-ops-note{ margin:8px 4px 0; font-size:12px; font-weight:800; color:#64748b; }
.dev-board-tools{ display:flex; align-items:center; gap:8px; }
.dev-search-pop{ display:none; position:absolute; top:calc(100% + 6px); inset-inline-end:0; z-index:50; width:min(380px, calc(100vw - 24px)); background:#fff; border:1px solid #e2e8f0; border-radius:12px; box-shadow:0 16px 40px rgba(15,23,42,.14); padding:12px; max-height:min(70vh, 520px); overflow:auto; }
.dev-search-pop.is-open{ display:block; }
.dev-search-pop label{ display:block; font-size:12px; font-weight:800; margin:8px 0 4px; }
.dev-search-pop input,.dev-search-pop select{ width:100%; min-height:36px; border:1px solid #d8dee8; border-radius:8px; padding:6px 10px; font:inherit; font-weight:700; box-sizing:border-box; }
.dev-pop-acts{ display:flex; flex-wrap:wrap; gap:6px; margin-top:10px; }
.dev-pop-acts a,.dev-pop-acts button{ border:1px solid #e2e8f0; background:#f8fafc; border-radius:8px; padding:6px 10px; font-size:12px; font-weight:800; color:#0f172a; text-decoration:none; cursor:pointer; }
.dev-col-row{ display:flex; align-items:center; gap:6px; margin-top:6px; font-size:13px; font-weight:700; }
.dev-col-row button{ border:0; background:#f1f5f9; border-radius:6px; width:22px; height:22px; cursor:pointer; font-weight:800; }
.dev-board-table{ flex:1; overflow:auto; }
#devGrid{ width:100%; border-collapse:collapse; min-width:720px; }
#devGrid th,#devGrid td{ padding:8px 10px; border-bottom:1px solid #f1f5f9; font-size:13px; white-space:nowrap; text-align:start; vertical-align:middle; }
#devGrid th{ position:sticky; top:0; background:#f8fafc; font-size:12px; font-weight:800; color:#64748b; z-index:2; }
#devGrid tr.dev-site td{ background:#eef2ff; color:#1e3a8a; font-size:12px; font-weight:800; }
#devGrid .dev-name{ font-weight:800; color:#1d4ed8; text-decoration:none; }
.dev-clients{ border:0; background:transparent; color:#1d4ed8; font-weight:800; cursor:pointer; padding:0; font-size:14px; }
.dev-row.is-dead td, body.dev-dead .dev-hero, body.dev-dead .dev-grid4, body.dev-dead .dev-spec{ filter:grayscale(1); opacity:.72; }
.dev-client-row.is-off{ color:#be123c; }
.dev-client-row.is-off small{ color:#be123c; }
.dev-client-sheet{position:fixed;inset:0;z-index:100060;background:rgba(15,23,42,.4);display:flex;align-items:flex-end;justify-content:center;padding:12px}
.dev-client-sheet[hidden]{display:none !important}
.dev-client-card{width:min(560px,100%);max-height:min(78vh,640px);background:#fff;border-radius:18px;padding:14px;display:flex;flex-direction:column;gap:8px}
.dev-client-card h3{margin:0;font-size:16px}
.dev-client-list{overflow:auto;display:flex;flex-direction:column;gap:6px}
.dev-client-row{display:flex;align-items:center;gap:8px;min-height:40px;border:1px solid #e2e8f0;border-radius:12px;padding:0 10px;font-weight:800;white-space:nowrap}
.dev-client-row span{min-width:0;overflow:hidden;text-overflow:ellipsis}
.dev-client-row .grow{flex:1}
.dev-client-row small{color:#64748b;font-weight:700}
.dev-client-row.is-off{opacity:.55}
@media (max-width:760px){
  #devStaTable thead{display:none}
  #devStaTable,#devStaTable tbody,#devStaTable tr,#devStaTable td{display:block;width:100%}
  #devStaTable tr{display:flex;flex-wrap:nowrap;gap:8px;align-items:center;border-bottom:1px solid #e2e8f0;padding:6px 0}
  #devStaTable td{border:0;padding:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;width:auto}
}
.dev-eth-bad{ color:#be123c; font-weight:800; }
.dev-subrow td{ background:#f8fafc; white-space:normal; }
.dev-mini{ width:100%; border-collapse:collapse; min-width:640px; }
.dev-mini th,.dev-mini td{ padding:6px 8px; border-bottom:1px solid #e8eef5; font-size:12px; text-align:start; }
.dev-mini tr.is-off td{ color:#94a3b8; }
.dev-hits{ border-bottom:1px solid #eef2f6; padding:8px 12px; overflow:auto; }
.dev-hits h3{ margin:0 0 6px; font-size:13px; }
.dev-agent{ position:relative; }
.dev-agent-btn{
  width:100%; height:var(--field-h); border:1px solid rgba(180,195,215,.7); border-radius:12px;
  background:rgba(255,255,255,.85); color:inherit; padding:0 12px; font:inherit; font-size:14px; font-weight:700;
  cursor:pointer; display:flex; align-items:center; text-align:start;
}
.dev-agent-btn span{ overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.dev-agent-pop{
  background:#fff; border:1px solid #e2e8f0; border-radius:12px; box-shadow:0 16px 40px rgba(15,23,42,.16);
  padding:8px; max-height:min(320px, 60vh); display:flex; flex-direction:column;
}
.dev-agent-pop[hidden]{ display:none !important; }
.dev-agent-q{ margin:0 0 6px; flex:0 0 auto; }
.dev-agent-list{ overflow:auto; }
.dev-agent-h{ font-size:11px; font-weight:800; color:#64748b; padding:8px 8px 2px; }
.dev-agent-h[hidden]{ display:none !important; }
.dev-agent-list button{
  display:flex; align-items:center; gap:8px; width:100%; min-height:34px; height:auto;
  border:0; border-radius:8px; background:#fff; padding:0 8px; font:inherit; font-size:13px; font-weight:700;
  cursor:pointer; text-align:start; color:#0f172a;
}
.dev-agent-list button[hidden]{ display:none !important; }
.dev-agent-list button span{ flex:1; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.dev-agent-list button small{ flex:0 0 auto; max-width:46%; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; color:#64748b; font-weight:700; }
.dev-agent-list button.is-on{ background:#ecfdf5; color:#047857; }
.dev-agent-list button.is-on small{ color:#047857; }
@media (max-width:760px){
  .dev-board{ margin:0 -4px; border-radius:10px; min-height:calc(100vh - 88px); }
  .dev-search-pop{ position:fixed; inset-inline:12px; top:64px; width:auto; }
  #devGrid{ min-width:640px; }
}
.dev-detail-top{
  display:flex; justify-content:space-between; gap:12px; flex-wrap:wrap; align-items:center;
  margin:0 0 14px;
}
.dev-hero{
  display:grid; grid-template-columns:1.1fr 1fr; gap:12px; margin:0 0 12px;
}
@media (max-width:980px){ .dev-hero{ grid-template-columns:1fr; } }
.dev-card{
  border-radius:16px; padding:14px 16px; color:#fff; position:relative; overflow:hidden;
  box-shadow:0 10px 28px rgba(15,23,42,.12);
}
.dev-card h3{ margin:0 0 8px; font-size:14px; font-weight:800; opacity:.92; }
.dev-card .big{ font-size:34px; font-weight:900; letter-spacing:-.02em; line-height:1.1; }
.dev-card .sub{ margin-top:6px; font-size:12px; font-weight:700; opacity:.9; }
.dev-card.signal{ background:linear-gradient(135deg,#0ea5e9,#2563eb 55%,#4f46e5); }
.dev-card.noise{ background:linear-gradient(135deg,#f59e0b,#ea580c); }
.dev-card.ping{ background:linear-gradient(135deg,#10b981,#059669); }
.dev-card.freq{ background:linear-gradient(135deg,#a855f7,#7c3aed); }
.dev-card.status{ background:linear-gradient(135deg,#334155,#0f172a); }
.dev-meter-wrap{ margin-top:10px; height:10px; border-radius:999px; background:rgba(255,255,255,.22); overflow:hidden; }
.dev-meter{ height:100%; width:0; border-radius:999px; background:#fff; transition:width .45s ease; }
.dev-grid4{ display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:10px; margin:0 0 12px; }
@media (max-width:900px){ .dev-grid4{ grid-template-columns:repeat(2,minmax(0,1fr)); } }
.dev-mini{
  border-radius:14px; padding:12px; background:#fff; border:1px solid #e2e8f0;
}
.dev-mini b{ display:block; font-size:11px; color:#64748b; font-weight:800; margin-bottom:4px; }
.dev-mini span{ font-size:16px; font-weight:900; color:#0f172a; font-variant-numeric:tabular-nums; }
.dev-spec{
  border-radius:16px; padding:14px; background:#0b1220; color:#e2e8f0; margin:0 0 12px;
  border:1px solid #1e293b;
}
.dev-spec .head{ display:flex; justify-content:space-between; gap:8px; align-items:center; margin-bottom:10px; }
.dev-spec h3{ margin:0; font-size:15px; font-weight:900; color:#7dd3fc; }
.dev-spec canvas{ width:100%; height:220px; display:block; border-radius:10px; background:#020617; }
.dev-pulse{ display:inline-flex; align-items:center; gap:6px; font-size:12px; font-weight:800; color:#86efac; }
.dev-pulse i{ width:8px; height:8px; border-radius:50%; background:#22c55e; box-shadow:0 0 0 0 rgba(34,197,94,.7); animation:devPulse 1.4s infinite; }
@keyframes devPulse{
  0%{ box-shadow:0 0 0 0 rgba(34,197,94,.55); }
  70%{ box-shadow:0 0 0 10px rgba(34,197,94,0); }
  100%{ box-shadow:0 0 0 0 rgba(34,197,94,0); }
}
.dev-sta-table td,.dev-sta-table th{ font-size:12.5px!important; }
</style>

<?php if ($detailOnly):
    $vPing = (isset($viewRow['ping_ms']) && $viewRow['ping_ms'] !== null && $viewRow['ping_ms'] !== '')
        ? round((float) $viewRow['ping_ms'], 1)
        : null;
    $vLogin = array_key_exists('login_ok', $viewRow) ? $viewRow['login_ok'] : null;
    $viewStations = array();
    if (!empty($viewRow['station_macs'])) {
        $viewStations = devices_normalize_stations(json_decode($viewRow['station_macs'], true));
    }
    $sigNum = ($viewRow['signal_dbm'] !== null && $viewRow['signal_dbm'] !== '') ? (float) $viewRow['signal_dbm'] : null;
    $noiseNum = ($viewRow['noise_dbm'] !== null && $viewRow['noise_dbm'] !== '') ? (float) $viewRow['noise_dbm'] : null;
    $freqNum = ($viewRow['freq_mhz'] !== null && $viewRow['freq_mhz'] !== '') ? (float) $viewRow['freq_mhz'] : null;
    $cpe = function_exists('sas_cpe_login_url') ? sas_cpe_login_url($viewRow['mgmt_ip']) : ('http://' . $viewRow['mgmt_ip'] . '/');
    $sigPct = 0;
    if ($sigNum !== null) {
        $sigPct = max(0, min(100, (($sigNum + 90) / 60) * 100));
    }
?>
<div id="devWarn" class="alert alert-error" hidden style="font-weight:800"></div>
<div class="dev-detail-top">
    <div>
        <a class="btn ghost sm" href="devices.php">← <?php echo e($isEn ? 'Back' : 'رجوع'); ?></a>
        <h2 style="margin:8px 0 0" id="devTitle"><?php echo e($viewRow['name']); ?></h2>
        <div class="meta" style="font-weight:700;margin-top:4px">
            <span id="devTypeLbl"><?php echo e(devices_type_label($viewRow['device_type'], $lang)); ?></span>
            · <span id="devRoleLbl"><?php echo e(devices_role_label($viewRow['device_role'], $lang)); ?></span>
            · <span class="badge <?php echo e($viewRow['status']); ?>" id="devStatusBadge"><?php echo e(devices_status_label($viewRow['status'], $lang)); ?></span>
            · IP <a class="ltr" id="devIpLink" href="<?php echo e($cpe); ?>" target="_blank" rel="noopener"><?php echo e($viewRow['mgmt_ip']); ?></a>
            · MAC <span class="ltr" id="devMac"><?php echo e($viewRow['mac'] ? $viewRow['mac'] : '—'); ?></span>
        </div>
    </div>
    <div class="dev-actions">
        <span class="dev-pulse" id="devLivePulse"><i></i> Live</span>
        <a class="btn secondary sm" href="devices.php?edit=<?php echo (int) $viewRow['id']; ?>"><?php echo e($isEn ? 'Edit' : 'تعديل'); ?></a>
        <?php if ($viewRow['best_freq_mhz'] !== null && $viewRow['best_freq_mhz'] !== ''): ?>
        <form method="post" onsubmit="return confirm(<?php echo json_encode($isEn ? 'Apply best frequency on the live radio?' : 'تضبط أفضل تردد على الجهاز الحي؟'); ?>);">
            <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="apply_freq">
            <input type="hidden" name="id" value="<?php echo (int) $viewRow['id']; ?>">
            <button class="btn sm" type="submit"><?php echo e($isEn ? 'Set best freq' : 'ضبط أفضل تردد'); ?></button>
        </form>
        <?php endif; ?>
        <form method="post" onsubmit="return confirm(<?php echo json_encode($isEn ? 'Delete this device?' : 'تحذف الجهاز؟'); ?>);">
            <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?php echo (int) $viewRow['id']; ?>">
            <button class="btn danger sm" type="submit"><?php echo e($isEn ? 'Delete' : 'حذف'); ?></button>
        </form>
    </div>
</div>

<div class="dev-hero">
    <div class="dev-card signal">
        <h3><?php echo e($isEn ? 'Signal' : 'الإشارة'); ?></h3>
        <div class="big" id="devSignalBig"><?php echo e($sigNum !== null ? ($sigNum . ' dBm') : '—'); ?></div>
        <div class="dev-meter-wrap"><div class="dev-meter" id="devSignalMeter" style="width:<?php echo (int) $sigPct; ?>%"></div></div>
        <div class="sub" id="devRatesSub"><?php echo e(($viewRow['tx_rate'] ? $viewRow['tx_rate'] : '—') . ' / ' . ($viewRow['rx_rate'] ? $viewRow['rx_rate'] : '—')); ?> Mbps</div>
    </div>
    <div class="dev-card status">
        <h3><?php echo e($isEn ? 'Connected' : 'المتصلين'); ?></h3>
        <div class="big" id="devModeBig" style="font-size:26px"><?php echo (int) (isset($viewStations) ? count($viewStations) : 0); ?></div>
        <div class="sub" id="devModeSub">
            <?php echo e(devices_login_label($vLogin, $lang)); ?>
            · <?php echo e($isEn ? 'Ping' : 'بنق'); ?> <span id="devPingSub"><?php echo e($vPing !== null ? ($vPing . ' ms') : '—'); ?></span>
        </div>
        <div class="sub" id="devLiveMeta" style="margin-top:8px"></div>
    </div>
</div>

<div class="dev-grid4">
    <div class="dev-mini"><b><?php echo e($isEn ? 'Noise' : 'النويز'); ?></b><span id="devNoise"><?php echo e($noiseNum !== null ? ($noiseNum . ' dBm') : '—'); ?></span></div>
    <div class="dev-mini"><b><?php echo e($isEn ? 'Frequency' : 'التردد'); ?></b><span id="devFreq"><?php echo e($freqNum !== null ? ($freqNum . ' MHz') : '—'); ?></span></div>
    <div class="dev-mini"><b>Uptime</b><span id="devUptime">—</span></div>
    <div class="dev-mini"><b><?php echo e($isEn ? 'CPU' : 'المعالج'); ?></b><span id="devLoad"><?php
        $cpuShow = devices_cpu_pct($viewRow['load_pct']);
        echo e($cpuShow !== null ? ($cpuShow . '%') : '—');
    ?></span></div>
</div>

<div class="dev-spec">
    <div class="head">
        <h3><?php echo e($isEn ? 'Spectrum' : 'الطيف الترددي'); ?></h3>
        <span class="dev-pulse"><i></i> <span id="devSpecHint"><?php echo e($isEn ? 'Live RF view' : 'عرض تردد حي'); ?></span></span>
    </div>
    <canvas id="devSpectrum" width="960" height="220"></canvas>
    <div class="sub" id="devSpecMeta" style="margin-top:8px;color:#cbd5e1;font-weight:700"></div>
</div>

<div class="panel glass-panel" style="margin:0 0 12px">
    <h3 style="margin:0 0 8px;font-size:15px">Ethernet</h3>
    <div class="table-wrap">
        <table class="table-compact">
            <thead><tr><th><?php echo e($isEn ? 'Port' : 'المنفذ'); ?></th><th><?php echo e($isEn ? 'State' : 'الحالة'); ?></th><th><?php echo e($isEn ? 'Speed' : 'السرعة'); ?></th></tr></thead>
            <tbody id="devEthBody"><tr><td colspan="3">—</td></tr></tbody>
        </table>
    </div>
</div>
<div class="panel glass-panel" style="margin:0 0 12px">
    <h3 style="margin:0 0 8px;font-size:15px"><?php echo e($isEn ? 'Connected stations' : 'المحطات المتصلة'); ?></h3>
    <div class="table-wrap">
        <table class="table-compact dev-sta-table" id="devStaTable">
            <thead>
            <tr>
                <th>#</th>
                <th>SSID</th>
                <th>IP</th>
                <th><?php echo e($isEn ? 'Link uptime' : 'ابتايم الربط'); ?></th>
                <th><?php echo e($isEn ? 'Signal' : 'الإشارة'); ?></th>
                <th><?php echo e($isEn ? 'Subscriber' : 'المشترك'); ?></th>
            </tr>
            </thead>
            <tbody id="devStaBody">
            <?php if (!$viewStations): ?>
                <tr><td colspan="6"><?php echo e($isEn ? 'Waiting for live data…' : 'بانتظار بيانات حية…'); ?></td></tr>
            <?php else:
                $linkedByMac = array();
                foreach ($linkedSubs as $ls) {
                    $linkedByMac[devices_mac_fold(isset($ls['mac_address']) ? $ls['mac_address'] : '')] = $ls;
                }
                foreach ($viewStations as $vs):
                    $fold = devices_mac_fold($vs['mac']);
                    $ls = isset($linkedByMac[$fold]) ? $linkedByMac[$fold] : null;
                    ?>
                    <tr>
                        <td class="ltr" style="direction:ltr"><?php echo e($vs['mac']); ?></td>
                        <td><?php echo e($vs['signal'] !== null ? ($vs['signal'] . ' dBm') : '—'); ?></td>
                        <td><?php echo e($vs['name'] !== '' ? $vs['name'] : '—'); ?></td>
                        <td><?php
                            if ($ls) {
                                $uname = isset($ls['username']) ? (string) $ls['username'] : '';
                                $dname = trim((string) (isset($ls['display_name']) ? $ls['display_name'] : ''));
                                echo '<a href="sas_user.php?u=' . e(rawurlencode($uname)) . '">' . e($dname !== '' ? $dname : $uname) . '</a>';
                            } else {
                                echo '—';
                            }
                        ?></td>
                    </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if (!(function_exists('is_agent_user') && is_agent_user())): ?>
<div class="panel glass-panel" style="margin:0 0 12px">
    <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="transfer">
        <input type="hidden" name="id" value="<?php echo (int) $viewRow['id']; ?>">
        <div>
            <label><?php echo e($isEn ? 'Transfer to agent' : 'نقل لوكيل'); ?></label>
            <select name="to_agent" required>
                <option value=""><?php echo e($isEn ? 'Choose…' : 'اختر…'); ?></option>
                <?php foreach ($agents as $ag): ?>
                    <option value="<?php echo (int) $ag['id']; ?>"><?php echo e(trim((string) $ag['display_name']) !== '' ? $ag['display_name'] : $ag['username']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn secondary sm" type="submit"><?php echo e($isEn ? 'Transfer' : 'نقل'); ?></button>
    </form>
</div>
<?php endif; ?>

<script>
(function () {
  var id = <?php echo (int) $viewRow['id']; ?>;
  var isEn = <?php echo $isEn ? 'true' : 'false'; ?>;
  var canvas = document.getElementById('devSpectrum');
  var ctx = canvas && canvas.getContext ? canvas.getContext('2d') : null;
  var state = {
    signal: <?php echo json_encode($sigNum); ?>,
    noise: <?php echo json_encode($noiseNum); ?>,
    freq: <?php echo json_encode($freqNum); ?>,
    bw: 80,
    t: 0
  };

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
  }
  function setTxt(id, v) {
    var el = document.getElementById(id);
    if (el) el.textContent = v;
  }
  function sigPct(v) {
    if (v == null || isNaN(v)) return 0;
    return Math.max(0, Math.min(100, ((v + 90) / 60) * 100));
  }
  function drawSpectrum() {
    if (!ctx || !canvas) return;
    var w = canvas.width, h = canvas.height;
    ctx.clearRect(0, 0, w, h);
    var grd = ctx.createLinearGradient(0, 0, 0, h);
    grd.addColorStop(0, '#0b1220');
    grd.addColorStop(1, '#020617');
    ctx.fillStyle = grd;
    ctx.fillRect(0, 0, w, h);
    ctx.strokeStyle = 'rgba(125,211,252,.12)';
    ctx.lineWidth = 1;
    for (var g = 0; g < 6; g++) {
      var y = (h / 6) * g;
      ctx.beginPath(); ctx.moveTo(0, y); ctx.lineTo(w, y); ctx.stroke();
    }
    var bars = 64;
    var noise = state.noise != null ? state.noise : -95;
    var sig = state.signal != null ? state.signal : -70;
    var center = Math.floor(bars / 2);
    var bwBars = Math.max(4, Math.round((state.bw || 80) / 5));
    for (var i = 0; i < bars; i++) {
      var dist = Math.abs(i - center);
      var base = noise + Math.sin(state.t * 0.05 + i * 0.45) * 0.8;
      var peak = 0;
      if (dist < bwBars) {
        peak = (sig - noise) * Math.exp(-(dist * dist) / (2 * (bwBars * 0.35) * (bwBars * 0.35)));
      }
      var db = base + peak;
      var norm = Math.max(0, Math.min(1, (db + 110) / 80));
      var bh = norm * (h - 28);
      var x = (i / bars) * w;
      var bw = w / bars * 0.82;
      var col = '#22c55e';
      if (db > -62) col = '#ef4444';
      else if (db > -72) col = '#f97316';
      else if (db > -82) col = '#eab308';
      else if (db > -92) col = '#84cc16';
      if (peak > 6) col = '#38bdf8';
      ctx.fillStyle = col;
      ctx.fillRect(x, h - 18 - bh, bw, bh);
    }
    ctx.fillStyle = '#94a3b8';
    ctx.font = '11px sans-serif';
    var f = state.freq != null ? state.freq : 0;
    var label = f ? ((f - 40).toFixed(0) + ' — ' + f.toFixed(0) + ' — ' + (f + 40).toFixed(0) + ' MHz') : 'MHz';
    ctx.fillText(label, 10, h - 4);
    ctx.fillStyle = '#ef4444'; ctx.fillRect(w - 168, h - 14, 10, 8);
    ctx.fillStyle = '#eab308'; ctx.fillRect(w - 154, h - 14, 10, 8);
    ctx.fillStyle = '#22c55e'; ctx.fillRect(w - 140, h - 14, 10, 8);
    ctx.fillStyle = '#94a3b8';
    ctx.fillText(isEn ? 'noise' : 'نويز', w - 126, h - 6);
    if (state.signal != null) {
      ctx.fillStyle = '#7dd3fc';
      ctx.fillText('RSSI ' + state.signal + ' dBm', w - 120, 16);
    }
  }
  drawSpectrum();

  function applyPayload(data) {
    if (!data || !data.ok || !data.device) return;
    var d = data.device;
    var live = data.live || {};
    setTxt('devTitle', d.name || '');
    setTxt('devMac', d.mac || '—');
    var badge = document.getElementById('devStatusBadge');
    if (badge) {
      badge.className = 'badge ' + (d.status || 'unknown');
      badge.textContent = (data.labels && data.labels.status) ? data.labels.status : (d.status || '');
    }
    state.signal = d.signal_dbm;
    state.noise = d.noise_dbm;
    state.freq = d.freq_mhz;
    if (live.bandwidth) {
      var m = String(live.bandwidth).match(/(\d+)/);
      if (m) state.bw = parseInt(m[1], 10) || state.bw;
    }
    setTxt('devSignalBig', d.signal_dbm != null ? (d.signal_dbm + ' dBm') : '—');
    var meter = document.getElementById('devSignalMeter');
    if (meter) meter.style.width = sigPct(d.signal_dbm) + '%';
    setTxt('devRatesSub', ((d.tx_rate || '—') + ' / ' + (d.rx_rate || '—')) + ' Mbps');
    setTxt('devNoise', d.noise_dbm != null ? (d.noise_dbm + ' dBm') : '—');
    setTxt('devFreq', d.freq_mhz != null ? (d.freq_mhz + ' MHz') : '—');
    var upShow = live.uptime || (live.uptime_sec != null ? fmtDur(live.uptime_sec) : '—');
    setTxt('devUptime', upShow);
    var dead = (d.status === 'offline' || d.status === 'timeout' || String(d.login_ok) === '0');
    document.body.classList.toggle('dev-dead', dead);
    var warn = document.getElementById('devWarn');
    if (warn) {
      if (!dead) warn.hidden = true;
      else {
        warn.hidden = false;
        warn.textContent = (String(d.login_ok) === '0')
          ? (isEn ? 'Password problem or the radio rejected login' : 'مشكلة بالباسورد أو الجهاز رفض الدخول')
          : (isEn ? 'Radio is not reachable on the network' : 'الجهاز غير متصل بالشبكة');
      }
    }
    var specMeta = document.getElementById('devSpecMeta');
    if (specMeta) {
      var lo = (d.freq_mhz && d.freq_mhz < 3000) ? 2412 : 4920;
      var hi = (d.freq_mhz && d.freq_mhz < 3000) ? 2484 : 6200;
      specMeta.textContent = (isEn ? 'On ' : 'على ') + (d.freq_mhz != null ? d.freq_mhz : '—') + ' MHz'
        + (isEn ? '  width ' : '  عرض ') + (state.bw || '—')
        + (isEn ? '  supported ' : '  المدعوم ') + lo + '-' + hi;
    }
    drawSpectrum();
    var ethBox = document.getElementById('devEthBody');
    if (ethBox) {
      var eths = live.ethernet || [];
      if (!eths.length) {
        ethBox.innerHTML = '<tr><td colspan="3">—</td></tr>';
      } else {
        ethBox.innerHTML = eths.map(function (x) {
          return '<tr><td>' + esc(x.name || '') + '</td><td>' + (x.up ? 'up' : 'down') + '</td><td>' + esc(x.speed || '') + '</td></tr>';
        }).join('');
      }
    }
    setTxt('devLoad', d.cpu != null ? (Math.round(d.cpu) + '%') : '—');
    setTxt('devModeBig', String((d.stations || []).length));
    setTxt('devLogin', (data.labels && data.labels.login) ? data.labels.login : '—');
    setTxt('devPingSub', d.ping_ms != null ? (d.ping_ms + ' ms') : '—');
    if (live.device_mode) setTxt('devModeBig', live.device_mode);
    var meta = [];
    if (live.ssid) meta.push('SSID ' + live.ssid);
    if (live.distance_m != null) meta.push((isEn ? 'Distance ' : 'المسافة ') + live.distance_m + ' m');
    if (live.availability != null) meta.push((isEn ? 'Avail ' : 'توفّر ') + live.availability + '%');
    if (live.temp_c != null) meta.push((isEn ? 'Temp ' : 'حرارة ') + live.temp_c + '°C');
    if (live.tx_power != null) meta.push('TX ' + live.tx_power + ' dBm');
    if (live.connected === true) meta.push(isEn ? 'Link up' : 'اللِنك متصل');
    if (live.connected === false) meta.push(isEn ? 'Link down' : 'اللِنك طافي');
    setTxt('devLiveMeta', meta.join(' · '));
    setTxt('devSpecHint', live.bandwidth
      ? ((isEn ? 'BW ' : 'عرض ') + live.bandwidth + (live.link_name ? (' · ' + live.link_name) : ''))
      : (isEn ? 'Live RF view' : 'عرض تردد حي'));

    var linked = {};
    (data.linked || []).forEach(function (ls) {
      linked[String(ls.mac_address || '').toLowerCase().replace(/[^0-9a-f]/g, '')] = ls;
    });
    var body = document.getElementById('devStaBody');
    if (body) {
      var stas = d.stations || [];
      if (!stas.length) {
        body.innerHTML = '<tr><td colspan="6">' + esc(isEn ? 'No stations' : 'ماكو محطات') + '</td></tr>';
      } else {
        body.innerHTML = stas.map(function (s, i) {
          var fold = String(s.mac || '').toLowerCase().replace(/[^0-9a-f]/g, '');
          var ls = linked[fold];
          var sub = '—';
          if (ls) {
            var dn = ls.display_name || ls.username || '';
            sub = '<a href="sas_user.php?u=' + encodeURIComponent(ls.username || '') + '">' + esc(dn) + '</a>';
          }
          var ip = (ls && ls.framed_ip) ? ls.framed_ip : '—';
          var up = (s.uptime != null && s.uptime !== '') ? fmtDur(s.uptime) : '—';
          return '<tr><td>' + (i + 1) + '</td><td>' + esc(s.ssid || live.ssid || s.name || '—') + '</td><td class="ltr">' + esc(ip) + '</td><td>' + esc(up) + '</td><td>' +
            esc(s.signal != null ? (s.signal + ' dBm') : '—') + '</td><td>' + sub + '</td></tr>';
        }).join('');
      }
    }
  }

  var busy = false;
  function fmtDur(sec) {
    sec = parseInt(sec, 10) || 0;
    var d = Math.floor(sec / 86400), h = Math.floor((sec % 86400) / 3600), m = Math.floor((sec % 3600) / 60);
    var p = [];
    if (d) p.push(d + ' يوم');
    if (h) p.push(h + ' ساعات');
    p.push(m + ' د');
    return p.join(' ');
  }
  var polls = 0;
  function tick() {
    if (busy || document.hidden) return;
    busy = true;
    var hard = (polls % 20) === 0;
    polls++;
    fetch('devices.php?ajax=live_one&id=' + id + '&poll=' + (hard ? '1' : '0') + '&_=' + Date.now(), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { applyPayload(data); })
      .catch(function () {})
      .then(function () { busy = false; });
  }
  tick();
  setInterval(tick, 2000);
})();
</script>
<?php
    render_footer();
    exit;
endif;
?>

<?php if (!$showForm): ?>
<?php
$exportQs = 'devices.php?export=1';
if ($q !== '') { $exportQs .= '&q=' . rawurlencode($q); }
if ($filterType !== '') { $exportQs .= '&type=' . rawurlencode($filterType); }
if ($filterRole !== '') { $exportQs .= '&role=' . rawurlencode($filterRole); }
if ($filterStatus !== '') { $exportQs .= '&status=' . rawurlencode($filterStatus); }
if ($filterAgent !== '') { $exportQs .= '&agent=' . rawurlencode($filterAgent); }
$colDefs = array(
    'name' => $isEn ? 'Name' : 'اسم المرسلة',
    'ip' => 'IP',
    'cpu' => $isEn ? 'CPU' : 'المعالج',
    'ram' => 'RAM',
    'up' => $isEn ? 'Uptime' : 'ابتايم',
    'eth' => $isEn ? 'Ethernet' : 'إيثرنت',
    'clients' => $isEn ? 'Clients' : 'المتصلين',
);
?>
<div class="dw-tabs">
    <a class="on" href="devices.php"><?php echo e($isEn ? 'Network devices' : 'أجهزة الشبكة'); ?></a>
    <a href="devices.php?tab=watch"><?php echo e($isEn ? 'Watch & alerts' : 'مراقبة الأجهزة والإشعار'); ?></a>
</div>
<div class="dev-board" id="devBoard">
    <div class="dev-board-bar">
        <div class="dev-ops">
            <button type="button" class="dev-ops-btn" id="devOpsBtn"><?php echo e($isEn ? 'Actions' : 'العمليات'); ?></button>
            <div class="dev-ops-menu" id="devOpsMenu">
                <a id="devOpsAdd" href="devices.php?new=1"><?php echo e($isEn ? 'Add device' : 'إضافة جهاز'); ?></a>
                <button type="button" id="devOpsEdit" hidden><?php echo e($isEn ? 'Edit' : 'تعديل'); ?></button>
                <button type="button" id="devOpsDel" hidden><?php echo e($isEn ? 'Delete selected' : 'حذف المحدد'); ?></button>
                <form method="post">
                    <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                    <input type="hidden" name="action" value="poll_all">
                    <button type="submit"><?php echo e($isEn ? 'Refresh' : 'تحديث'); ?></button>
                </form>
                <a data-no-wait="1" href="<?php echo e($exportQs); ?>"><?php echo e($isEn ? 'Export CSV' : 'تصدير CSV'); ?></a>
                <form method="post" enctype="multipart/form-data" id="devCsvForm">
                    <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                    <input type="hidden" name="action" value="import">
                    <label class="dev-ops-file"><?php echo e($isEn ? 'Import CSV' : 'استيراد CSV'); ?>
                        <input type="file" name="csv" id="devCsvFile" accept=".csv,text/csv">
                    </label>
                </form>
                <a href="settings.php?tab=devices"><?php echo e($isEn ? 'Settings' : 'إعدادات'); ?></a>
                <div class="dev-ops-note"><?php echo e($isEn ? 'Columns' : 'الأعمدة'); ?></div>
                <div id="devColList">
                    <?php foreach ($colDefs as $ck => $cl): ?>
                        <div class="dev-col-row" data-col-row="<?php echo e($ck); ?>">
                            <button type="button" class="dev-col-shift" data-dir="-1">▲</button>
                            <button type="button" class="dev-col-shift" data-dir="1">▼</button>
                            <label><input type="checkbox" data-col="<?php echo e($ck); ?>" checked> <?php echo e($cl); ?></label>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <h2><?php echo e($isEn ? 'Radios' : 'المرسلات'); ?> <small><?php echo count($rows); ?></small></h2>
        <div class="dev-search-anchor">
            <button type="button" class="dev-search-btn" id="devSearchBtn"><?php echo e($isEn ? 'Search' : 'بحث'); ?></button>
            <button type="button" class="dev-search-btn" id="devFoldAll" style="background:#334155"><?php echo e($isEn ? 'Clients' : 'المتصلين'); ?></button>
            <div class="dev-search-pop" id="devSearchPop">
                <form method="get" action="devices.php">
                    <label><?php echo e($isEn ? 'Subscriber or radio' : 'مشترك أو مرسلة'); ?></label>
                    <input name="q" value="<?php echo e($q); ?>" placeholder="<?php echo e($isEn ? 'Name, IP, or MAC' : 'الاسم أو الآيبي أو الماك'); ?>">
                    <label><?php echo e($isEn ? 'Type' : 'النوع'); ?></label>
                    <select name="type">
                        <option value=""><?php echo e($isEn ? 'All' : 'الكل'); ?></option>
                        <?php foreach ($types as $tid => $meta): ?>
                            <option value="<?php echo e($tid); ?>" <?php echo $filterType === $tid ? 'selected' : ''; ?>><?php echo e($isEn ? $meta['en'] : $meta['ar']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label><?php echo e($isEn ? 'Role' : 'الدور'); ?></label>
                    <select name="role">
                        <option value=""><?php echo e($isEn ? 'All' : 'الكل'); ?></option>
                        <?php foreach ($roles as $rid => $meta): ?>
                            <option value="<?php echo e($rid); ?>" <?php echo $filterRole === $rid ? 'selected' : ''; ?>><?php echo e($isEn ? $meta['en'] : $meta['ar']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label><?php echo e($isEn ? 'Status' : 'الحالة'); ?></label>
                    <select name="status">
                        <option value=""><?php echo e($isEn ? 'All' : 'الكل'); ?></option>
                        <?php foreach ($statuses as $sid => $meta): ?>
                            <option value="<?php echo e($sid); ?>" <?php echo $filterStatus === $sid ? 'selected' : ''; ?>><?php echo e($isEn ? $meta['en'] : $meta['ar']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="dev-pop-acts">
                        <button class="btn" type="submit"><?php echo e($isEn ? 'Search' : 'بحث'); ?></button>
                        <?php if ($q !== '' || $filterType !== '' || $filterRole !== '' || $filterStatus !== ''): ?>
                            <a href="devices.php"><?php echo e($isEn ? 'Clear' : 'مسح'); ?></a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php if ($q !== ''): ?>
    <div class="dev-hits">
        <h3><?php echo e($isEn ? 'Across radios' : 'بكل المرسلات'); ?></h3>
        <?php if (!$clientHits): ?>
            <div class="muted"><?php echo e($isEn ? 'No subscriber on the radios' : 'ماكو مشترك بهذا البحث'); ?></div>
        <?php else: ?>
        <table class="dev-mini">
            <thead>
            <tr>
                <th><?php echo e($isEn ? 'Radio' : 'المرسلة'); ?></th>
                <th><?php echo e($isEn ? 'Name' : 'الاسم'); ?></th>
                <th><?php echo e($isEn ? 'Signal' : 'الإشارة'); ?></th>
                <th>CCQ</th>
                <th>SINR</th>
                <th><?php echo e($isEn ? 'Uptime' : 'ابتايم'); ?></th>
                <th>MAC</th>
                <th><?php echo e($isEn ? 'Last seen' : 'آخر اتصال'); ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($clientHits as $h): ?>
                <tr class="<?php echo empty($h['online']) ? 'is-off' : ''; ?>">
                    <td><?php echo e($h['radio_name']); ?></td>
                    <td><?php echo e($h['sta_name'] !== '' ? $h['sta_name'] : '—'); ?></td>
                    <td class="ltr"><?php echo ($h['signal_dbm'] !== null && $h['signal_dbm'] !== '') ? e($h['signal_dbm']) : '—'; ?></td>
                    <td class="ltr"><?php echo ($h['ccq'] !== null && $h['ccq'] !== '') ? e($h['ccq']) : '—'; ?></td>
                    <td class="ltr"><?php echo ($h['sinr'] !== null && $h['sinr'] !== '') ? e($h['sinr']) : '—'; ?></td>
                    <td><?php echo e($h['uptime_txt'] !== '' ? $h['uptime_txt'] : '—'); ?></td>
                    <td class="ltr" dir="ltr"><?php echo e($h['mac']); ?></td>
                    <td class="ltr"><?php echo empty($h['online']) ? e($h['last_seen_at'] ? $h['last_seen_at'] : '—') : e($isEn ? 'Online' : 'متصل'); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <form method="post" id="devDelForm" class="dev-board-table" onsubmit="return document.querySelectorAll('.dev-pick:checked').length>0 && confirm(<?php echo json_encode($isEn ? 'Delete the selected devices?' : 'تأكيد حذف الأجهزة المحددة؟'); ?>);">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="delete_many">
        <table id="devGrid">
            <thead>
            <tr>
                <th>#</th>
                <th><input type="checkbox" id="devPickAll"></th>
                <th class="col-name"><?php echo e($colDefs['name']); ?></th>
                <th class="col-ip">IP</th>
                <th class="col-cpu"><?php echo e($colDefs['cpu']); ?></th>
                <th class="col-ram">RAM</th>
                <th class="col-up"><?php echo e($colDefs['up']); ?></th>
                <th class="col-eth"><?php echo e($colDefs['eth']); ?></th>
                <th class="col-clients"><?php echo e($colDefs['clients']); ?></th>
            </tr>
            </thead>
            <tbody id="devicesTbody">
            <?php if (!$rows): ?>
                <tr><td colspan="8"><?php echo e($isEn ? 'No devices yet' : 'ماكو أجهزة بعد'); ?></td></tr>
            <?php endif; ?>
            <?php
            $prevSite = null;
            $nDev = 0;
            foreach ($rows as $r):
                $nDev++;
                $siteName = isset($r['site']) ? trim((string) $r['site']) : '';
                if ($siteName !== $prevSite):
                    $prevSite = $siteName;
                    ?>
                <tr class="dev-site"><td colspan="9"><?php echo e($siteName !== '' ? $siteName : ($isEn ? 'No site' : 'بدون سايت')); ?></td></tr>
                <?php endif; ?>
            <?php
                $snap = array();
                if (!empty($r['live_snap'])) {
                    $dec = json_decode((string) $r['live_snap'], true);
                    if (is_array($dec)) {
                        $snap = $dec;
                    }
                }
                $cpuNum = devices_cpu_pct(isset($snap['cpu']) ? $snap['cpu'] : null);
                $cpuTxt = $cpuNum !== null ? ($cpuNum . '%') : '—';
                $ramNum = (isset($snap['ram']) && $snap['ram'] !== null && $snap['ram'] !== '' && is_numeric($snap['ram'])) ? (int) round((float) $snap['ram']) : null;
                $ramTxt = $ramNum !== null ? ($ramNum . '%') : '—';
                $upTxt = devices_dur_text(isset($snap['uptime']) ? $snap['uptime'] : '');
                $ethSp = devices_eth_label(isset($snap['eth_speed']) ? $snap['eth_speed'] : '');
                $ethErr = isset($snap['eth_error']) ? trim((string) $snap['eth_error']) : '';
                $cliN = isset($snap['clients']) ? (int) $snap['clients'] : 0;
                ?>
                <tr class="dev-row<?php echo ($r['status'] === 'offline' || (isset($r['login_ok']) && (string) $r['login_ok'] === '0')) ? ' is-dead' : ''; ?>" data-id="<?php echo (int) $r['id']; ?>">
                    <td class="dev-no"><?php echo (int) $nDev; ?></td>
                    <td><input type="checkbox" class="dev-pick" name="ids[]" value="<?php echo (int) $r['id']; ?>"></td>
                    <td class="col-name"><a class="dev-name" href="devices.php?id=<?php echo (int) $r['id']; ?>"><?php echo e($r['name']); ?></a></td>
                    <td class="col-ip ltr" dir="ltr"><a href="http://<?php echo e($r['mgmt_ip']); ?>" target="_blank" rel="noopener"><?php echo e($r['mgmt_ip']); ?></a></td>
                    <td class="col-cpu" data-k="cpu"><?php echo e($cpuTxt); ?></td>
                    <td class="col-ram" data-k="ram"><?php echo e($ramTxt); ?></td>
                    <td class="col-up" data-k="up"><?php echo e($upTxt); ?></td>
                    <td class="col-eth" data-k="eth"><?php echo e($ethSp !== '' ? $ethSp : '—'); ?><?php if ($ethErr !== ''): ?> <span class="dev-eth-bad"><?php echo e($ethErr); ?></span><?php endif; ?></td>
                    <td class="col-clients"><button type="button" class="dev-clients" data-clients="<?php echo (int) $r['id']; ?>"><?php echo (int) $cliN; ?></button></td>
                </tr>
                <tr class="dev-clients-row" data-for="<?php echo (int) $r['id']; ?>" hidden>
                    <td colspan="9"><div class="dev-client-list" id="devc<?php echo (int) $r['id']; ?>"></div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </form>
</div>
<?php endif; ?>


<?php if ($showForm): ?>
<div class="panel glass-panel dev-panel">
    <h2><?php echo e($editRow ? ($isEn ? 'Edit device' : 'تعديل جهاز') : ($isEn ? 'New device' : 'جهاز جديد')); ?></h2>
    <form method="post">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?php echo (int) $formRow['id']; ?>">
        <div class="form-grid cols-2">
            <div>
                <label><?php echo e($isEn ? 'Name' : 'الاسم'); ?></label>
                <input name="name" value="<?php echo e($formRow['name']); ?>" required>
            </div>
            <div>
                <label><?php echo e($isEn ? 'Site' : 'السايت'); ?></label>
                <input name="site" list="devSiteList" value="<?php echo e(isset($formRow['site']) ? $formRow['site'] : ''); ?>" placeholder="<?php echo e(!empty($siteHints[0]) ? $siteHints[0] : ($isEn ? 'Site name' : 'اسم السايت')); ?>">
                <datalist id="devSiteList">
                    <?php foreach ($siteHints as $siteHint): ?>
                        <option value="<?php echo e($siteHint); ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div>
                <label><?php echo e($isEn ? 'Type' : 'النوع'); ?></label>
                <select name="device_type" id="devTypeSel" required>
                    <?php foreach ($types as $tid => $meta): ?>
                        <option value="<?php echo e($tid); ?>" <?php echo $formRow['device_type'] === $tid ? 'selected' : ''; ?>><?php echo e($isEn ? $meta['en'] : $meta['ar']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label><?php echo e($isEn ? 'Role' : 'الدور'); ?></label>
                <select name="device_role" required>
                    <?php foreach ($roles as $rid => $meta): ?>
                        <option value="<?php echo e($rid); ?>" <?php echo $formRow['device_role'] === $rid ? 'selected' : ''; ?>><?php echo e($isEn ? $meta['en'] : $meta['ar']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>IP</label>
                <input class="ltr" name="mgmt_ip" value="<?php echo e($formRow['mgmt_ip']); ?>" required>
            </div>
            <div>
                <label><?php echo e($isEn ? 'Port (empty = default)' : 'البورت (فارغ = الافتراضي)'); ?></label>
                <input class="ltr" name="mgmt_port" value="<?php echo !empty($formRow['mgmt_port']) ? (int) $formRow['mgmt_port'] : ''; ?>" placeholder="80 / 443 / 8728">
            </div>
            <div id="devUserBox">
                <label><?php echo e($isEn ? 'Login user' : 'يوزر الدخول'); ?></label>
                <input class="ltr" name="username" id="devUsername" value="<?php echo e($formRow['username']); ?>">
            </div>
            <div>
                <label id="devPassLabel"><?php echo e($isEn ? 'Password' : 'الباسورد'); ?></label>
                <input class="ltr" type="password" name="password" id="devPassword" value="" placeholder="<?php echo e($editRow ? ($isEn ? 'Leave blank to keep' : 'فارغ = نفس الباسورد') : ''); ?>">
                <small class="muted" id="devUserHint" style="display:none;font-weight:700"><?php echo e($isEn ? 'Mimosa: password only (no username)' : 'ميموسا: باسورد فقط بدون يوزر'); ?></small>
            </div>
            <div>
                <label><?php echo e($isEn ? 'Agent' : 'الوكيل'); ?></label>
                <?php echo devices_agent_picker($agents, (int) $formRow['agent_user_id'], $isEn); ?>
            </div>
            <div style="grid-column:1/-1">
                <label><?php echo e($isEn ? 'Notes' : 'ملاحظات'); ?></label>
                <input name="notes" value="<?php echo e(isset($formRow['notes']) ? $formRow['notes'] : ''); ?>">
            </div>
        </div>
        <div class="actions">
            <button class="btn" type="submit"><?php echo e(t('save')); ?></button>
            <a class="btn ghost" href="devices.php"><?php echo e($isEn ? 'Cancel' : 'إلغاء'); ?></a>
        </div>
    </form>
    <?php if (!$editRow): ?>
    <form method="post" style="margin-top:16px">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="discover">
        <h3 style="margin:0 0 8px"><?php echo e($isEn ? 'Find on a range' : 'بحث برنج آيبي'); ?></h3>
        <div class="form-grid cols-2">
            <div>
                <label><?php echo e($isEn ? 'From' : 'من'); ?></label>
                <input class="ltr" name="range_from" placeholder="10.0.0.1" required>
            </div>
            <div>
                <label><?php echo e($isEn ? 'To' : 'إلى'); ?></label>
                <input class="ltr" name="range_to" placeholder="10.0.0.32" required>
            </div>
            <div>
                <label><?php echo e($isEn ? 'Type' : 'النوع'); ?></label>
                <select name="device_type">
                    <?php foreach ($types as $tid => $meta): ?>
                        <option value="<?php echo e($tid); ?>"><?php echo e($isEn ? $meta['en'] : $meta['ar']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label><?php echo e($isEn ? 'Port' : 'البورت'); ?></label>
                <input class="ltr" name="mgmt_port" placeholder="80">
            </div>
            <div>
                <label><?php echo e($isEn ? 'User' : 'اليوزر'); ?></label>
                <input class="ltr" name="username">
            </div>
            <div>
                <label><?php echo e($isEn ? 'Password' : 'الباسورد'); ?></label>
                <input class="ltr" type="password" name="password">
            </div>
            <input type="hidden" name="device_role" value="ap">
        </div>
        <button class="btn secondary" type="submit"><?php echo e($isEn ? 'Search range' : 'بحث الرنج'); ?></button>
    </form>
    <?php if ($scanHits): ?>
    <form method="post" style="margin-top:16px">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="add_found">
        <input type="hidden" name="device_type" value="<?php echo e(isset($scan['type']) ? $scan['type'] : 'ubiquiti'); ?>">
        <h3 style="margin:0 0 8px"><?php echo e($isEn ? 'Pick devices to add' : 'اختَر الأجهزة للإضافة'); ?></h3>
        <div style="max-width:280px;margin-bottom:8px">
            <label><?php echo e($isEn ? 'Site' : 'السايت'); ?></label>
            <input name="site" placeholder="<?php echo e($isEn ? 'Site name' : 'اسم السايت'); ?>">
        </div>
        <div class="table-wrap">
            <table class="table-compact">
                <thead>
                <tr>
                    <th><input type="checkbox" id="scanPickAll"></th>
                    <th>IP</th>
                    <th><?php echo e($isEn ? 'Name' : 'الاسم'); ?></th>
                    <th><?php echo e($isEn ? 'Login' : 'دخول'); ?></th>
                    <th><?php echo e($isEn ? 'Freq' : 'التردد'); ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($scanHits as $h):
                    $hip = isset($h['ip']) ? (string) $h['ip'] : '';
                    $exists = !empty($h['exists']);
                    $login = isset($h['login_ok']) ? $h['login_ok'] : null;
                    ?>
                    <tr>
                        <td>
                            <?php if (!$exists): ?>
                                <input type="checkbox" class="scan-pick" name="pick[]" value="<?php echo e($hip); ?>">
                            <?php endif; ?>
                        </td>
                        <td class="ltr" style="direction:ltr"><?php echo e($hip); ?><?php if ($exists): ?> <small><?php echo e($isEn ? 'already added' : 'مضاف'); ?></small><?php endif; ?></td>
                        <td>
                            <?php if (!$exists): ?>
                                <input class="ltr" name="dev_name[<?php echo e(str_replace('.', '_', $hip)); ?>]" value="<?php echo e($hip); ?>">
                            <?php endif; ?>
                        </td>
                        <td><?php echo e($login === null ? '—' : (((int) $login === 1) ? ($isEn ? 'Logged in' : 'تم الدخول') : ($isEn ? 'Login failed' : 'فشل الدخول'))); ?></td>
                        <td class="ltr"><?php echo (isset($h['freq']) && $h['freq'] !== null && $h['freq'] !== '') ? e($h['freq']) : '—'; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="form-grid cols-2" style="margin-top:10px">
            <div>
                <label><?php echo e($isEn ? 'Role' : 'الدور'); ?></label>
                <select name="device_role">
                    <?php foreach ($roles as $rid => $meta): ?>
                        <option value="<?php echo e($rid); ?>" <?php echo (isset($scan['role']) ? $scan['role'] : 'ap') === $rid ? 'selected' : ''; ?>><?php echo e($isEn ? $meta['en'] : $meta['ar']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label><?php echo e($isEn ? 'Port' : 'البورت'); ?></label>
                <input class="ltr" name="mgmt_port" value="<?php echo !empty($scan['port']) ? (int) $scan['port'] : ''; ?>">
            </div>
            <div>
                <label><?php echo e($isEn ? 'User' : 'اليوزر'); ?></label>
                <input class="ltr" name="username" value="<?php echo e(isset($scan['user']) ? $scan['user'] : ''); ?>">
            </div>
            <div>
                <label><?php echo e($isEn ? 'Password' : 'الباسورد'); ?></label>
                <input class="ltr" type="password" name="password" value="<?php echo e(isset($scan['pass']) ? $scan['pass'] : ''); ?>">
            </div>
            <div>
                <label><?php echo e($isEn ? 'Agent' : 'الوكيل'); ?></label>
                <?php echo devices_agent_picker($agents, 0, $isEn); ?>
            </div>
            <div>
                <label><?php echo e($isEn ? 'Notes' : 'ملاحظات'); ?></label>
                <input name="notes" value="">
            </div>
        </div>
        <button class="btn" type="submit"><?php echo e($isEn ? 'Add selected' : 'إضافة المحدد'); ?></button>
    </form>
    <script>
    (function () {
      var all = document.getElementById('scanPickAll');
      if (!all) return;
      all.addEventListener('change', function () {
        document.querySelectorAll('.scan-pick').forEach(function (box) { box.checked = all.checked; });
      });
    })();
    </script>
    <?php endif; ?>
    <?php endif; ?>
    <script>
    (function () {
      var sel = document.getElementById('devTypeSel');
      var userBox = document.getElementById('devUserBox');
      var userInp = document.getElementById('devUsername');
      var hint = document.getElementById('devUserHint');
      function syncMimosa() {
        var isM = sel && sel.value === 'mimosa';
        if (userBox) userBox.style.display = isM ? 'none' : '';
        if (userInp) {
          userInp.disabled = !!isM;
          if (isM) userInp.value = '';
        }
        if (hint) hint.style.display = isM ? 'block' : 'none';
      }
      if (sel) {
        sel.addEventListener('change', syncMimosa);
        syncMimosa();
      }
      function bindAgentPick(box) {
        var val = box.querySelector('input[type="hidden"]');
        var btn = box.querySelector('.dev-agent-btn');
        var lbl = btn ? btn.querySelector('span') : null;
        var pop = box.querySelector('.dev-agent-pop');
        var q = box.querySelector('.dev-agent-q');
        var list = box.querySelector('.dev-agent-list');
        if (!val || !btn || !pop || !list) return;
        function place() {
          var r = btn.getBoundingClientRect();
          var w = Math.max(r.width, 240);
          var left = r.left;
          if (left + w > window.innerWidth - 8) left = window.innerWidth - w - 8;
          if (left < 8) left = 8;
          pop.style.position = 'fixed';
          pop.style.zIndex = '100060';
          pop.style.width = w + 'px';
          pop.style.left = left + 'px';
          var top = r.bottom + 4;
          if (top + 280 > window.innerHeight) top = Math.max(8, r.top - 284);
          pop.style.top = top + 'px';
        }
        function filter() {
          var n = q ? String(q.value || '').toLowerCase() : '';
          var buttons = list.querySelectorAll('button');
          var heads = list.querySelectorAll('[data-h]');
          for (var i = 0; i < buttons.length; i++) {
            var t = String(buttons[i].getAttribute('data-find') || '').toLowerCase();
            buttons[i].hidden = !!(n && t.indexOf(n) === -1);
          }
          for (var h = 0; h < heads.length; h++) {
            var k = heads[h].getAttribute('data-h');
            var any = false;
            for (var j = 0; j < buttons.length; j++) {
              if (buttons[j].getAttribute('data-kind') === k && !buttons[j].hidden) any = true;
            }
            heads[h].hidden = !any;
          }
        }
        function open() {
          document.body.appendChild(pop);
          pop.hidden = false;
          place();
          if (q) { q.value = ''; filter(); q.focus(); }
        }
        function close() { pop.hidden = true; }
        btn.addEventListener('click', function (ev) {
          ev.preventDefault();
          ev.stopPropagation();
          if (pop.hidden) open(); else close();
        });
        if (q) {
          q.addEventListener('input', filter);
          q.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter') ev.preventDefault();
          });
        }
        list.addEventListener('click', function (ev) {
          var b = ev.target;
          while (b && b !== list && b.tagName !== 'BUTTON') b = b.parentNode;
          if (!b || b === list) return;
          ev.preventDefault();
          val.value = b.getAttribute('data-id') || '0';
          if (lbl) lbl.textContent = b.getAttribute('data-label') || b.textContent;
          var all = list.querySelectorAll('button');
          for (var i = 0; i < all.length; i++) {
            if (all[i] === b) all[i].classList.add('is-on');
            else all[i].classList.remove('is-on');
          }
          close();
        });
        document.addEventListener('click', function (ev) {
          if (pop.hidden) return;
          if (box.contains(ev.target) || pop.contains(ev.target)) return;
          close();
        });
        window.addEventListener('resize', function () { if (!pop.hidden) place(); });
        window.addEventListener('scroll', function () { if (!pop.hidden) place(); }, true);
      }
      var agentBoxes = document.querySelectorAll('.dev-agent');
      for (var ai = 0; ai < agentBoxes.length; ai++) bindAgentPick(agentBoxes[ai]);
    })();
    </script>
</div>
<?php endif; ?>

<script>
(function () {
  var board = document.getElementById('devBoard');
  if (!board) return;
  var opsBtn = document.getElementById('devOpsBtn');
  var opsMenu = document.getElementById('devOpsMenu');
  var opsAdd = document.getElementById('devOpsAdd');
  var opsEdit = document.getElementById('devOpsEdit');
  var opsDel = document.getElementById('devOpsDel');
  function devPicks() {
    return Array.prototype.slice.call(document.querySelectorAll('.dev-pick:checked'));
  }
  function paintOps() {
    var n = devPicks().length;
    if (opsAdd) opsAdd.hidden = n !== 0;
    if (opsDel) opsDel.hidden = n < 1;
    if (opsEdit) opsEdit.hidden = n !== 1;
  }
  if (opsBtn && opsMenu) {
    opsBtn.addEventListener('click', function (e) {
      e.stopPropagation();
      paintOps();
      opsMenu.classList.toggle('is-open');
    });
    document.addEventListener('click', function (e) {
      if (!opsMenu.contains(e.target) && e.target !== opsBtn) opsMenu.classList.remove('is-open');
    });
    document.addEventListener('change', function (e) {
      if (e.target && (e.target.classList.contains('dev-pick') || e.target.id === 'devPickAll')) paintOps();
    });
  }
  if (opsEdit) {
    opsEdit.addEventListener('click', function () {
      var boxes = devPicks();
      if (boxes.length !== 1) return;
      window.location.href = 'devices.php?edit=' + encodeURIComponent(boxes[0].value);
    });
  }
  var csvFile = document.getElementById('devCsvFile');
  var csvForm = document.getElementById('devCsvForm');
  if (csvFile && csvForm) {
    csvFile.addEventListener('change', function () {
      if (csvFile.files && csvFile.files.length) csvForm.submit();
    });
  }
  if (opsDel) {
    opsDel.addEventListener('click', function () {
      var form = document.getElementById('devDelForm');
      if (!form || !devPicks().length) return;
      if (form.requestSubmit) {
        form.requestSubmit();
        return;
      }
      if (confirm(<?php echo json_encode($isEn ? 'Delete the selected devices?' : 'تأكيد حذف الأجهزة المحددة؟'); ?>)) form.submit();
    });
  }
  var btn = document.getElementById('devSearchBtn');
  var pop = document.getElementById('devSearchPop');
  if (btn && pop) {
    btn.addEventListener('click', function (e) {
      e.stopPropagation();
      pop.classList.toggle('is-open');
    });
    document.addEventListener('click', function (e) {
      if (!pop.contains(e.target) && e.target !== btn) pop.classList.remove('is-open');
    });
  }
  var ORDER_KEY = 'dev_col_order_v1';
  var VIS_KEY = 'dev_col_vis_v1';
  var DEFAULT_ORDER = ['name','ip','cpu','ram','up','eth','clients'];
  function loadOrder() {
    var saved = [];
    try { saved = JSON.parse(localStorage.getItem(ORDER_KEY) || '[]'); } catch (e) {}
    var seen = {};
    var out = [];
    (saved || []).forEach(function (k) {
      if (DEFAULT_ORDER.indexOf(k) !== -1 && !seen[k]) { seen[k] = 1; out.push(k); }
    });
    DEFAULT_ORDER.forEach(function (k) { if (!seen[k]) out.push(k); });
    return out;
  }
  var order = loadOrder();
  var vis = {};
  try { vis = JSON.parse(localStorage.getItem(VIS_KEY) || '{}') || {}; } catch (e) { vis = {}; }
  function applyCols() {
    var table = document.getElementById('devGrid');
    if (!table) return;
    var rows = table.querySelectorAll('tr');
    for (var i = 0; i < rows.length; i++) {
      if (rows[i].className === 'dev-subrow') continue;
      order.forEach(function (k) {
        var cell = rows[i].querySelector('.col-' + k);
        if (cell) rows[i].appendChild(cell);
      });
    }
    var css = [];
    order.forEach(function (k) {
      if (vis[k] === false) css.push('#devGrid .col-' + k + '{display:none!important}');
    });
    var style = document.getElementById('devColsStyle');
    if (!style) {
      style = document.createElement('style');
      style.id = 'devColsStyle';
      document.head.appendChild(style);
    }
    style.textContent = css.join('');
    var list = document.getElementById('devColList');
    if (list) {
      order.forEach(function (k) {
        var row = list.querySelector('[data-col-row="' + k + '"]');
        if (row) list.appendChild(row);
        var box = list.querySelector('input[data-col="' + k + '"]');
        if (box) box.checked = vis[k] !== false;
      });
    }
  }
  applyCols();
  var list = document.getElementById('devColList');
  if (list) {
    list.addEventListener('change', function (e) {
      var inp = e.target;
      if (!inp || !inp.getAttribute) return;
      var k = inp.getAttribute('data-col');
      if (!k) return;
      vis[k] = !!inp.checked;
      try { localStorage.setItem(VIS_KEY, JSON.stringify(vis)); } catch (err) {}
      applyCols();
    });
    list.addEventListener('click', function (e) {
      var b = e.target && e.target.closest ? e.target.closest('.dev-col-shift') : null;
      if (!b) return;
      var row = b.closest('[data-col-row]');
      if (!row) return;
      var k = row.getAttribute('data-col-row');
      var i = order.indexOf(k);
      var dir = parseInt(b.getAttribute('data-dir'), 10) || 0;
      var j = i + dir;
      if (i < 0 || j < 0 || j >= order.length) return;
      var tmp = order[i];
      order[i] = order[j];
      order[j] = tmp;
      try { localStorage.setItem(ORDER_KEY, JSON.stringify(order)); } catch (err) {}
      applyCols();
    });
  }
  var pickAll = document.getElementById('devPickAll');
  if (pickAll) {
    pickAll.addEventListener('change', function () {
      document.querySelectorAll('.dev-pick').forEach(function (box) { box.checked = pickAll.checked; });
    });
  }
  function esc(s) {
    return String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
  }
  function fillRow(tr, dev) {
    if (!tr || !dev) return;
    var map = { cpu: dev.cpu != null ? (dev.cpu + '%') : '—', ram: dev.ram != null ? (dev.ram + '%') : '—', up: dev.uptime || '—' };
    Object.keys(map).forEach(function (k) {
      var cell = tr.querySelector('[data-k="' + k + '"]');
      if (cell) cell.textContent = map[k];
    });
    var eth = tr.querySelector('[data-k="eth"]');
    if (eth) {
      eth.innerHTML = esc(dev.eth_speed || '—') + (dev.eth_error ? (' <span class="dev-eth-bad">' + esc(dev.eth_error) + '</span>') : '');
    }
    var btn = tr.querySelector('.dev-clients');
    if (btn && dev.clients != null) btn.textContent = dev.clients;
  }
  var tbody = document.getElementById('devicesTbody');
  var openKey = 'devClientsOpen';
  function openMap() {
    try { return JSON.parse(localStorage.getItem(openKey) || '{}') || {}; } catch (e) { return {}; }
  }
  function saveOpen(map) {
    try { localStorage.setItem(openKey, JSON.stringify(map)); } catch (e) {}
  }
  function paintClients(id, rows) {
    var box = document.getElementById('devc' + id);
    if (!box) return;
    if (!rows || !rows.length) { box.innerHTML = '<div class="dev-client-row"><span>ماكو متصلين</span></div>'; return; }
    box.innerHTML = rows.map(function (c) {
      var who = c.subscriber ? ('<a href="sas_user.php?u=' + encodeURIComponent(c.user || '') + '">' + esc(c.subscriber) + '</a>') : esc(c.name || '—');
      var when = c.online ? '' : (' · ' + esc(c.last_seen || ''));
      return '<div class="dev-client-row' + (c.online ? '' : ' is-off') + '">' +
        '<span class="grow">' + who + when + '</span>' +
        '<small>' + esc(c.ssid || '—') + '</small>' +
        '<small class="ltr">' + esc(c.ip || '—') + '</small>' +
        '<small class="ltr">' + esc(c.uptime || '—') + '</small>' +
        '<small class="ltr">' + esc(c.signal != null ? (c.signal + ' dBm') : '—') + '</small>' +
        '</div>';
    }).join('');
  }
  var lastPoll = {};
  function loadClients(id, force) {
    var age = lastPoll[id] ? (Date.now() - lastPoll[id]) : 999999;
    var poll = (force || age > 40000) ? '1' : '0';
    if (poll === '1') lastPoll[id] = Date.now();
    fetch('devices.php?ajax=clients&id=' + encodeURIComponent(id) + '&poll=' + poll + '&_=' + Date.now(), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data || !data.ok) return;
        var tr = document.querySelector('tr.dev-row[data-id="' + id + '"]');
        fillRow(tr, data.device || {});
        paintClients(id, data.clients || []);
      })
      .catch(function () {});
  }
  function setOpen(id, on) {
    var row = document.querySelector('tr.dev-clients-row[data-for="' + id + '"]');
    if (!row) return;
    row.hidden = !on;
    var map = openMap();
    if (on) { map[id] = 1; loadClients(id, false); }
    else delete map[id];
    saveOpen(map);
  }
  if (tbody) {
    var saved = openMap();
    Object.keys(saved).forEach(function (id) { setOpen(id, true); });
    tbody.addEventListener('click', function (e) {
      var b = e.target && e.target.closest ? e.target.closest('.dev-clients') : null;
      if (!b) return;
      var id = b.getAttribute('data-clients');
      var row = document.querySelector('tr.dev-clients-row[data-for="' + id + '"]');
      if (!row) return;
      setOpen(id, !!row.hidden);
    });
    var foldAll = document.getElementById('devFoldAll');
    if (foldAll) foldAll.addEventListener('click', function () {
      var rows = document.querySelectorAll('tr.dev-clients-row');
      var anyHidden = false;
      for (var i = 0; i < rows.length; i++) if (rows[i].hidden) anyHidden = true;
      for (var j = 0; j < rows.length; j++) setOpen(rows[j].getAttribute('data-for'), anyHidden);
    });
    setInterval(function () {
      if (document.hidden) return;
      var map = openMap();
      Object.keys(map).forEach(function (id) { loadClients(id, false); });
    }, 2000);
  }
})();
</script>
<?php render_footer(); ?>
