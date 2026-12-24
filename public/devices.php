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
        if ($doPoll && (!$polledAt || (time() - $polledAt) >= 45)) {
            list($okP, $st, $meta) = devices_poll($pdo, $row);
            $row = devices_get($pdo, $id);
            unset($okP);
        }
        $pub = devices_row_public($row);
        if (empty($meta['live']) && !empty($row['live_snap'])) {
            $snapLive = json_decode((string) $row['live_snap'], true);
            if (is_array($snapLive)) {
                $meta['live'] = $snapLive;
            }
        }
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
        $forcePoll = isset($_GET['force']) && (string) $_GET['force'] === '1';
        if ($wantPoll && ($forcePoll || !$polledAt || (time() - $polledAt) >= 45)) {
            devices_poll($pdo, $row, $forcePoll);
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
                'tx_rate' => isset($c['tx_rate']) ? devices_rate_txt($c['tx_rate']) : '',
                'rx_rate' => isset($c['rx_rate']) ? devices_rate_txt($c['rx_rate']) : '',
                'rates' => devices_rates_pair(isset($c['tx_rate']) ? $c['tx_rate'] : '', isset($c['rx_rate']) ? $c['rx_rate'] : ''),
                'uptime' => devices_dur_text(isset($c['uptime_txt']) ? $c['uptime_txt'] : ''),
                'ssid' => $ssid,
                'online' => !empty($c['online']) ? 1 : 0,
                'last_seen' => isset($c['last_seen_at']) ? (string) $c['last_seen_at'] : '',
                'ip' => $sub && !empty($sub['framed_ip']) ? (string) $sub['framed_ip'] : '',
                'subscriber' => $sub ? (trim((string) $sub['display_name']) !== '' ? (string) $sub['display_name'] : (string) $sub['username']) : '',
                'user' => $sub ? (string) $sub['username'] : '',
            );
        }
        $noiseFloor = ($row && isset($row['noise_dbm']) && $row['noise_dbm'] !== null && $row['noise_dbm'] !== '')
            ? (float) $row['noise_dbm'] : null;
        echo json_encode(array(
            'ok' => true,
            'device' => $pub,
            'clients' => $outC,
            'noise_dbm' => $noiseFloor,
        ));
        exit;
    }
    if ($op === 'sub_ping') {
        $ip = isset($_GET['ip']) ? trim((string) $_GET['ip']) : '';
        $okIp = false;
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
            try {
                $tidPing = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
                $stPing = $pdo->prepare('SELECT 1 FROM sas_users_cache WHERE tenant_id = :t AND framed_ip = :ip LIMIT 1');
                $stPing->execute(array(':t' => $tidPing, ':ip' => $ip));
                $okIp = (bool) $stPing->fetchColumn();
            } catch (Exception $ePing) {
                $okIp = false;
            }
        }
        if (!$okIp) {
            echo json_encode(array('ok' => false, 'error' => 'bad_ip'));
            exit;
        }
        $ms = devices_ping_ms($ip);
        echo json_encode(array('ok' => $ms !== null, 'ms' => $ms, 'ip' => $ip));
        exit;
    }
    if ($op === 'tree') {
        $filters = array(
            'q' => isset($_GET['q']) ? (string) $_GET['q'] : '',
            'type' => isset($_GET['type']) ? (string) $_GET['type'] : '',
            'role' => isset($_GET['role']) ? (string) $_GET['role'] : '',
            'status' => isset($_GET['status']) ? (string) $_GET['status'] : '',
            'agent' => isset($_GET['agent']) ? (string) $_GET['agent'] : '',
        );
        $rowsTree = devices_list($pdo, $filters);
        if (isset($_GET['poll']) && (string) $_GET['poll'] === '1') {
            foreach ($rowsTree as $pollRow) {
                $polledAt = !empty($pollRow['polled_at']) ? strtotime((string) $pollRow['polled_at']) : 0;
                if (!$polledAt || (time() - $polledAt) >= 45) {
                    devices_poll($pdo, $pollRow);
                    break;
                }
            }
            $rowsTree = devices_list($pdo, $filters);
        }
        $byMac = array();
        try {
            $tidTree = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
            $stMac = $pdo->prepare('SELECT username, display_name, mac_address, framed_ip FROM sas_users_cache WHERE tenant_id = :t AND mac_address IS NOT NULL AND mac_address <> ""');
            $stMac->execute(array(':t' => $tidTree));
            foreach ($stMac->fetchAll(PDO::FETCH_ASSOC) as $sr) {
                $fold = devices_mac_fold($sr['mac_address']);
                if ($fold !== '') {
                    $byMac[$fold] = $sr;
                }
            }
        } catch (Exception $eMac) {
            $byMac = array();
        }
        $outDev = array();
        $totalOn = 0;
        foreach ($rowsTree as $r) {
            $role = isset($r['device_role']) ? (string) $r['device_role'] : '';
            if ($role === 'switch') {
                continue;
            }
            $kids = array();
            $cliRows = devices_tree_clients($pdo, (int) $r['id']);
            $kidNo = 0;
            foreach ($cliRows as $c) {
                $mac = isset($c['mac']) ? (string) $c['mac'] : '';
                $fold = devices_mac_fold($mac);
                $sub = ($fold !== '' && isset($byMac[$fold])) ? $byMac[$fold] : null;
                $kidNo++;
                $kids[] = devices_tree_client_view($c, $sub, $kidNo);
            }
            $nKids = count($kids);
            $totalOn += $nKids;
            $snapLink = array();
            if (!empty($r['live_snap'])) {
                $decLink = json_decode((string) $r['live_snap'], true);
                if (is_array($decLink)) {
                    $snapLink = $decLink;
                }
            }
            $linkCcq = '—';
            if ($kids && isset($kids[0]['ccq']) && $kids[0]['ccq'] !== '' && $kids[0]['ccq'] !== '—') {
                $linkCcq = (string) $kids[0]['ccq'];
            }
            $upRaw = '';
            if (!empty($snapLink['uptime'])) {
                $upRaw = $snapLink['uptime'];
            } elseif ($kids && !empty($kids[0]['uptime'])) {
                $upRaw = $kids[0]['uptime'];
            }
            $outDev[] = array(
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'ip' => isset($r['mgmt_ip']) ? (string) $r['mgmt_ip'] : '',
                'ip_url' => (isset($r['mgmt_ip']) && $r['mgmt_ip'] !== '' && function_exists('sas_cpe_login_url'))
                    ? sas_cpe_login_url($r['mgmt_ip'])
                    : ('http://' . (isset($r['mgmt_ip']) ? $r['mgmt_ip'] : '') . '/'),
                'uplink_id' => isset($r['uplink_id']) ? (int) $r['uplink_id'] : 0,
                'site' => isset($r['site']) ? trim((string) $r['site']) : '',
                'type' => isset($r['device_type']) ? (string) $r['device_type'] : '',
                'role' => $role,
                'status' => isset($r['status']) ? (string) $r['status'] : 'unknown',
                'login_ok' => array_key_exists('login_ok', $r) && $r['login_ok'] !== null && $r['login_ok'] !== '' ? (int) $r['login_ok'] : null,
                'clients_n' => $nKids,
                'clients' => $kids,
                'rates' => devices_rate_m(isset($r['tx_rate']) ? $r['tx_rate'] : '') . ' / ' . devices_rate_m(isset($r['rx_rate']) ? $r['rx_rate'] : ''),
                'uptime' => devices_uptime_clock($upRaw),
                'ccq' => $linkCcq,
                'peer' => 0,
                'img' => devices_tree_image_key(
                    isset($r['device_type']) ? $r['device_type'] : '',
                    $role,
                    isset($snapLink['model']) ? $snapLink['model'] : '',
                    isset($snapLink['identity']) ? $snapLink['identity'] : '',
                    isset($r['name']) ? $r['name'] : ''
                ),
            );
        }
        $peerMap = array();
        $bySite = array();
        foreach ($outDev as $od) {
            if ($od['site'] === '') {
                continue;
            }
            $bySite[$od['site']][] = $od;
        }
        foreach ($bySite as $siteList) {
            $masterId = 0;
            $slaveId = 0;
            foreach ($siteList as $sd) {
                if (preg_match('/ماستر|master/iu', $sd['name'])) {
                    $masterId = (int) $sd['id'];
                }
                if (preg_match('/سليف|slave/iu', $sd['name'])) {
                    $slaveId = (int) $sd['id'];
                }
            }
            if ($masterId > 0 && $slaveId > 0 && $masterId !== $slaveId) {
                $peerMap[$masterId] = $slaveId;
                $peerMap[$slaveId] = $masterId;
            }
        }
        foreach ($outDev as $oi => $od) {
            if (isset($peerMap[$od['id']])) {
                $outDev[$oi]['peer'] = (int) $peerMap[$od['id']];
            }
        }
        echo json_encode(array(
            'ok' => true,
            'total' => $totalOn,
            'updated' => date('H:i:s Y-m-d'),
            'devices' => $outDev,
            'topo' => devices_topo_get($pdo),
            'stats' => devices_count_by_status($pdo),
        ));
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

    if ($action === 'topo_save') {
        $kind = post('topo_kind', 'switch');
        $linkId = (int) post('topo_link', '0');
        devices_topo_save($pdo, $kind, $linkId);
        flash('success', $isEn ? 'Connection updated' : 'تم تحديث الربط');
        redirect('devices.php');
    }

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
            'uplink_id' => (int) post('uplink_id', '0'),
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
                list($okP, $st, $meta) = devices_poll($pdo, $row, true);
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
            list($okP, $st, $meta) = devices_poll($pdo, $row, true);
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
            list($okP) = devices_poll($pdo, $row, true);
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
$viewMode = isset($_GET['view']) ? (string) $_GET['view'] : 'tree';
if ($viewMode !== 'list' && $viewMode !== 'stats') {
    $viewMode = 'tree';
}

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
    'uplink_id' => 0,
);
if (!$editRow) {
    $topoDefault = devices_topo_get($pdo);
    if (!empty($topoDefault['kind']) && $topoDefault['kind'] === 'link' && !empty($topoDefault['link_id'])) {
        $formRow['uplink_id'] = (int) $topoDefault['link_id'];
    }
}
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
.dev-ops-note{ margin:0 0 6px; font-size:12px; font-weight:800; color:#64748b; }
.tx-bar-tools{ display:flex; align-items:center; gap:6px; position:relative; flex:0 0 auto; }
.tx-cols-btn{ width:38px; height:38px; border:0; border-radius:12px; background:rgba(255,255,255,.16); color:#fff; cursor:pointer; display:inline-flex; align-items:center; justify-content:center; font:inherit; font-size:15px; font-weight:800; letter-spacing:-1px; line-height:1; }
.tx-cols-btn.is-open,.tx-cols-btn:hover{ background:rgba(255,255,255,.28); }
.dev-cols-pop{ display:none; position:fixed; z-index:200000; width:min(260px, calc(100vw - 24px)); max-height:min(70vh, 420px); overflow:auto; background:#fff; border:1px solid #e2e8f0; border-radius:12px; box-shadow:0 16px 40px rgba(15,23,42,.18); padding:10px 12px 12px; color:#0f172a; box-sizing:border-box; }
.dev-cols-pop.is-open{ display:block; }
.dev-cols-pop[data-cols="tree"] #devColList,
.dev-cols-pop[data-cols="list"] #nmColList{ display:none; }
#devBoard[data-view="stats"] .tx-cols-btn{ display:none; }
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
.dev-clients{ border:0; background:transparent; color:#1d4ed8; font-weight:800; cursor:pointer; padding:0; font-size:14px; display:inline-flex; align-items:center; gap:6px; }
.dev-tree-caret{ display:inline-block; width:14px; color:#334155; font-size:12px; line-height:1; }
.dev-row.is-folded .dev-tree-caret{ transform:rotate(-90deg); }
.dev-clients-row td{ background:#f8fafc; padding:6px 12px 10px; }
.dev-tree{ position:relative; margin-inline-start:10px; padding-inline-start:16px; }
.dev-tree:before{ content:""; position:absolute; inset-inline-start:6px; top:0; bottom:14px; width:1px; background:#cbd5e1; }
.dev-tree .dev-client-head,.dev-tree .dev-client-row{ position:relative; }
.dev-tree .dev-client-row:before{ content:""; position:absolute; inset-inline-start:-10px; top:50%; width:10px; height:1px; background:#cbd5e1; }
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
  border:1px solid #1e293b; direction:ltr; text-align:left;
}
.dev-spec .head{ display:flex; justify-content:space-between; gap:8px; align-items:center; margin-bottom:10px; direction:rtl; }
.dev-spec h3{ margin:0; font-size:15px; font-weight:900; color:#7dd3fc; }
.dev-spec canvas{ width:100%; height:220px; display:block; border-radius:10px; background:#020617; direction:ltr; cursor:crosshair; }
.dev-spec-wrap{ position:relative; direction:ltr; }
.dev-spec-tip{
  position:absolute; top:8px; left:8px; z-index:2; pointer-events:none;
  min-width:118px; padding:6px 10px; border-radius:10px;
  background:rgba(15,23,42,.88); border:1px solid rgba(125,211,252,.35);
  color:#e2e8f0; font-size:12px; font-weight:800; font-variant-numeric:tabular-nums;
  opacity:0; transform:translateY(-4px); transition:opacity .12s ease;
}
.dev-spec-tip.is-on{ opacity:1; transform:none; }
.dev-spec-tip b{ display:block; color:#7dd3fc; font-size:13px; }
.dev-pulse{ display:inline-flex; align-items:center; gap:6px; font-size:12px; font-weight:800; color:#86efac; }
.dev-pulse i{ width:8px; height:8px; border-radius:50%; background:#22c55e; box-shadow:0 0 0 0 rgba(34,197,94,.7); animation:devPulse 1.4s infinite; }
@keyframes devPulse{
  0%{ box-shadow:0 0 0 0 rgba(34,197,94,.55); }
  70%{ box-shadow:0 0 0 10px rgba(34,197,94,0); }
  100%{ box-shadow:0 0 0 0 rgba(34,197,94,0); }
}
.dev-sta-table td,.dev-sta-table th{ font-size:12.5px!important; }
.dev-rings{ display:flex; gap:10px; flex-wrap:wrap; margin:0; }
.dev-ring{ width:88px; text-align:center; background:rgba(255,255,255,.06); border:1px solid rgba(148,163,184,.25); border-radius:14px; padding:8px 6px 10px; color:#e2e8f0; }
.dev-ring svg{ width:72px; height:72px; display:block; margin:0 auto; }
.dev-ring b{ display:block; margin-top:2px; font-size:13px; font-weight:900; color:#f8fafc; }
.dev-ring .meta{ color:#94a3b8; }
.dev-spec-top{ display:flex; gap:12px; align-items:flex-start; flex-wrap:wrap; margin:0 0 10px; }
.dev-spec-top .dev-chips{ margin:0; flex:1; min-width:220px; }
.dev-spec .dev-chip{ background:rgba(15,23,42,.55); border-color:rgba(148,163,184,.28); color:#e2e8f0; }
.dev-spec .dev-chip b{ color:#94a3b8; }
.dev-spec .dev-clients-btn{ color:#4ade80; }
.dev-facts{ display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:8px; margin:0 0 12px; }
.dev-mini-ring{ display:inline-flex; align-items:center; gap:6px; }
.dev-mini-ring svg{ width:34px; height:34px; }
.dev-chips{ display:flex; flex-wrap:wrap; gap:6px; margin:0 0 12px; }
.dev-chip{ display:inline-flex; align-items:center; gap:6px; min-height:30px; padding:0 10px; border-radius:999px; background:#fff; border:1px solid #e2e8f0; font-size:12px; font-weight:800; color:#0f172a; }
.dev-chip b{ color:#64748b; font-weight:800; }
.dev-chip .ltr{ font-variant-numeric:tabular-nums; }
.dev-clients-btn{ min-width:42px; border:0; background:transparent; font:inherit; font-weight:900; color:#047857; cursor:pointer; text-decoration:underline; }
.dev-client-head{ display:grid; grid-template-columns:minmax(110px,1.3fr) 68px 56px 72px 78px 78px 80px; gap:6px; padding:0 10px 6px; font-size:11px; font-weight:800; color:#64748b; }
.dev-client-row{ display:grid; grid-template-columns:minmax(110px,1.3fr) 68px 56px 72px 78px 78px 80px; gap:6px; align-items:center; min-height:40px; border:1px solid #e2e8f0; border-radius:12px; padding:0 10px; font-weight:800; margin:0 0 6px; }
.dev-client-row .grow{ min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.dev-client-row small{ color:#64748b; font-weight:700; font-variant-numeric:tabular-nums; }
.dev-pulse.is-off{ color:#fca5a5; }
.dev-pulse.is-off i{ background:#ef4444; box-shadow:0 0 0 0 rgba(239,68,68,.55); }
.dev-spec-axis{ display:flex; justify-content:space-between; gap:4px; margin-top:6px; font-size:11px; font-weight:800; color:#94a3b8; font-variant-numeric:tabular-nums; direction:ltr; unicode-bidi:isolate; }
.dev-spec-legend{ display:flex; flex-wrap:wrap; gap:10px; margin-top:8px; font-size:12px; font-weight:800; color:#cbd5e1; direction:rtl; }
.dev-spec-legend i{ display:inline-block; width:10px; height:10px; border-radius:2px; margin-inline-end:4px; vertical-align:-1px; }
@media (max-width:980px){ .dev-facts{ grid-template-columns:repeat(2,minmax(0,1fr)); } .dev-client-head,.dev-client-row{ grid-template-columns:minmax(90px,1.1fr) 58px 48px 64px 70px 70px 70px; font-size:10px; } }
#devBoard[data-view="tree"] .dev-list-pane,
#devBoard[data-view="stats"] .dev-list-pane,
#devBoard[data-view="list"] .tx-wrap,
#devBoard[data-view="stats"] .tx-wrap,
#devBoard[data-view="tree"] .tx-stats,
#devBoard[data-view="list"] .tx-stats{ display:none !important; }
#devBoard[data-view="tree"] #devFoldAll,
#devBoard[data-view="stats"] #devFoldAll{ display:none; }
#devBoard[data-view="tree"] .dev-board-bar h2,
#devBoard[data-view="tree"] .tx-head{ display:none; }
#devBoard[data-view="list"] .nm-bar-folds,
#devBoard[data-view="stats"] .nm-bar-folds{ display:none; }
.dev-board-bar{ background:#1d4ed8; border-bottom:0; color:#fff; }
.dev-board-bar h2{ color:#fff; }
.dev-ops-btn,.dev-search-btn{ background:#fff; color:#1d4ed8; }
.tx-search{ display:flex; align-items:center; gap:8px; min-width:min(280px,100%); background:#fff; border-radius:12px; padding:0 10px; min-height:38px; color:#1d4ed8; }
.tx-search svg{ width:18px; height:18px; flex:0 0 auto; }
.tx-search input{ border:0; outline:0; width:100%; min-height:36px; font:inherit; font-weight:800; color:#0f172a; background:transparent; }
.tx-refresh-bar{ width:38px; height:38px; border:0; border-radius:12px; background:rgba(255,255,255,.16); color:#fff; cursor:pointer; display:inline-flex; align-items:center; justify-content:center; }
.tx-refresh-bar svg{ width:18px; height:18px; }
.tx-pair{ grid-column:1 / -1; display:grid; grid-template-columns:minmax(0,1fr) minmax(150px,220px) minmax(0,1fr); gap:10px; align-items:start; }
.tx-linkline{ display:flex; flex-direction:column; align-items:center; justify-content:center; gap:4px; min-height:92px; padding:8px 6px; }
.tx-linkline i{ display:block; width:100%; height:3px; border-radius:99px; background:#2563eb; }
.tx-linkline b{ font-size:12px; font-weight:800; color:#0f172a; direction:ltr; }
.tx-linkline span{ font-size:11px; font-weight:800; color:#334155; direction:ltr; }
.tx-wrap{ display:flex; flex-direction:column; flex:1; min-height:0; background:#f8fafc; }
.tx-head{ display:flex; align-items:center; justify-content:space-between; gap:10px; padding:12px 16px; background:#1d4ed8; color:#fff; }
.tx-head h3{ margin:0; font-size:18px; font-weight:800; }
.tx-head-side{ display:flex; align-items:center; gap:10px; }
.tx-live{ display:inline-flex; align-items:center; gap:6px; font-size:12px; font-weight:800; }
.tx-live i{ width:8px; height:8px; border-radius:50%; background:#4ade80; box-shadow:0 0 0 3px rgba(74,222,128,.25); }
.tx-refresh{ width:34px; height:34px; border:0; border-radius:10px; background:rgba(255,255,255,.16); color:#fff; cursor:pointer; display:inline-flex; align-items:center; justify-content:center; }
.tx-refresh svg{ width:18px; height:18px; }
.tx-stage{ position:relative; flex:1; overflow:auto; overflow-x:hidden; padding:18px 14px 8px; }
.tx-lines{ position:absolute; inset:0; width:100%; height:100%; pointer-events:none; z-index:0; }
.tx-root-wrap{ position:relative; z-index:2; display:flex; justify-content:center; margin:0 0 28px; }
.tx-root{ display:flex; align-items:center; gap:12px; width:min(280px,100%); border:2px solid #1d4ed8; background:#dbeafe; border-radius:16px; padding:12px 16px; cursor:pointer; text-align:start; box-sizing:border-box; }
.tx-root svg{ width:54px; height:54px; flex:0 0 auto; }
.tx-root b{ display:block; font-size:14px; font-weight:800; color:#1e3a8a; }
.tx-root strong{ display:block; font-size:28px; line-height:1.1; font-weight:900; color:#1d4ed8; font-variant-numeric:tabular-nums; }
.tx-root small{ display:block; font-size:12px; font-weight:800; color:#334155; }
.tx-grid{ position:relative; z-index:2; display:grid; width:100%; grid-template-columns:repeat(3,minmax(0,1fr)); gap:28px 12px; align-items:start; box-sizing:border-box; }
.tx-grid.cols-1{ grid-template-columns:minmax(0,420px); justify-content:center; }
.tx-grid.cols-2{ grid-template-columns:repeat(2,minmax(0,1fr)); }
.tx-col{ position:relative; z-index:2; min-width:0; width:100%; display:flex; flex-direction:column; gap:8px; }
.tx-card{ display:flex; align-items:center; gap:8px; width:100%; min-height:0; border:2px solid #2563eb; border-radius:12px; padding:4px 8px; cursor:pointer; text-align:start; box-sizing:border-box; background:#dbeafe; }
.tx-card.tone-0{ background:#dbeafe; border-color:#2563eb; }
.tx-card.tone-1{ background:#ede9fe; border-color:#7c3aed; }
.tx-card.tone-2{ background:#d1fae5; border-color:#059669; }
.tx-card.is-dead{ background:#fee2e2; border-color:#be123c; }
.tx-card svg,.tx-card img.tx-devimg{ width:36px; height:36px; flex:0 0 auto; object-fit:contain; }
.tx-card-body{ min-width:0; flex:1; }
.tx-card-name{ display:block; font-size:14px; font-weight:800; color:#0f172a; text-decoration:none; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.tx-card-name:hover{ text-decoration:underline; }
.tx-card-site{ display:inline; font-size:11px; font-weight:700; color:#334155; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; margin-inline-start:6px; }
.tx-pill{ display:inline-flex; align-items:center; gap:5px; margin-top:1px; padding:1px 7px; border-radius:999px; background:#15803d; color:#fff; font-size:11px; font-weight:800; }
.tx-pill i{ width:6px; height:6px; border-radius:50%; background:#fff; }
.tx-pill.is-warn{ background:#d97706; }
.tx-pill.is-off{ background:#be123c; }
.tx-card-n{ display:block; margin-top:1px; font-size:12px; font-weight:800; color:#0f172a; }
.tx-card-n b{ font-size:15px; font-variant-numeric:tabular-nums; }
.tx-kids{ position:relative; z-index:2; background:#fff; border:2px solid #94a3b8; border-radius:12px; overflow:hidden; max-width:100%; }
.tx-col.tone-0 .tx-kids{ border-color:#2563eb; }
.tx-col.tone-1 .tx-kids{ border-color:#7c3aed; }
.tx-col.tone-2 .tx-kids{ border-color:#059669; }
.tx-col.is-folded .tx-kids{ display:none; }
.tx-kid{ display:grid; grid-template-columns:1.7em minmax(0,1fr) 4.6em 2.4em 2.4em 5.8em 7.4em; align-items:center; column-gap:6px; width:100%; max-width:100%; box-sizing:border-box; padding:8px 8px; border-bottom:1px solid #e2e8f0; color:#0f172a; overflow:hidden; }
.tx-kid:last-child{ border-bottom:0; }
.tx-kid-top,.tx-kid-meta{ display:contents; }
.tx-kid-no{ color:#1d4ed8; font-size:13px; font-weight:900; white-space:nowrap; text-align:center; }
.tx-kid-name,.tx-kid-name a{ min-width:0; font-size:13px; font-weight:800; color:#0f172a; text-decoration:none; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; text-align:start; }
.tx-kid-name a:hover{ text-decoration:underline; }
.tx-kid-meta span{ display:block; white-space:nowrap; font-size:12px; font-weight:800; color:#0f172a; text-align:left; direction:ltr; font-variant-numeric:tabular-nums; }
.tx-lat-ok{ color:#15803d !important; }
.tx-lat-mid{ color:#ca8a04 !important; }
.tx-lat-bad{ color:#dc2626 !important; }
#devBoard[data-view="tree"] .tx-wrap{ background:#f8fafc; color:#0f172a; }
#devBoard[data-view="tree"] .dev-board-bar{ display:flex; align-items:center; gap:8px; background:#0b3d91; }
#devBoard[data-view="tree"] .tx-search{ margin-inline:auto; width:min(420px,46%); }
.nm-bar-folds{ display:flex; gap:6px; }
.nm-bar-folds button{ border:0; background:#fff; color:#1d4ed8; border-radius:10px; min-height:38px; padding:0 12px; font:inherit; font-size:12px; font-weight:800; cursor:pointer; }
.nm-wrap{ display:flex; flex-direction:column; min-height:0; flex:1; background:#f8fafc; }
.nm-split{ display:grid; grid-template-columns:minmax(0,1fr); gap:12px; padding:12px 14px 16px; min-height:0; flex:1; }
.nm-fold{ width:32px; height:32px; border:1px solid #bfdbfe; background:#eff6ff; color:#1d4ed8; border-radius:8px; cursor:pointer; font-size:16px; line-height:1; }
.nm-node.is-folded .nm-kids{ display:none; }
.nm-node.is-folded .nm-fold{ transform:rotate(-90deg); }
.nm-kids{ margin-top:8px; }
.nm-canvas{ position:relative; min-width:0; background:#f8fafc; border:1px solid #dbe3ee; border-radius:16px; padding:14px; overflow:auto; }
#txGrid{ display:block; width:100%; }
.nm-grid{ display:grid; grid-template-columns:minmax(0,1fr); gap:16px; width:100%; }
.nm-hub,.nm-linkgroup{ position:relative; width:100%; margin:0 0 18px; padding:16px 16px 18px; border:1px solid #bfdbfe; border-radius:18px; background:#fff; box-sizing:border-box; }
.nm-hub-core,.nm-link-core{ display:flex; align-items:center; justify-content:center; gap:8px; margin:0 auto 22px; width:min(260px,100%); min-height:44px; border-radius:12px; background:#0b3d91; color:#fff; font-weight:800; }
.nm-hub-core{ width:auto; min-height:0; padding:0; background:transparent; border-radius:0; }
.nm-hub-core img{ display:block; width:168px; height:auto; object-fit:contain; }
.nm-hub-core small,.nm-link-core small{ font-weight:700; opacity:.9; }
.nm-cables{ position:relative; padding-top:16px; }
.nm-cables:before{ content:none; }
.nm-node{ position:relative; min-width:0; overflow:hidden; background:#fff; border:1px solid #dbe3ee; border-radius:16px; padding:12px 12px 8px; box-shadow:0 1px 2px rgba(15,23,42,.04); box-sizing:border-box; }
.nm-node:before{ content:none; }
.nm-node.is-dead{ border-color:#fecaca; background:#fff1f2; }
.nm-node{ padding:0; }
.nm-node-h{ display:grid; grid-template-columns:auto minmax(0,1fr) auto; align-items:center; gap:10px; min-width:0; padding:12px 14px; color:#0f172a; background:#f8fafc; border-bottom:3px solid #0b3d91; }
.nm-head-stats{ display:flex; align-items:stretch; gap:8px; flex-wrap:wrap; justify-content:flex-end; }
.nm-head-stats span{ min-width:78px; padding:5px 8px; border:1px solid #dbe3ee; border-radius:10px; background:#fff; text-align:center; }
.nm-head-stats small{ display:block; color:#64748b; font-size:10px; font-weight:800; }
.nm-head-stats b{ display:block; color:#0f172a; font-size:12px; font-weight:800; direction:ltr; font-variant-numeric:tabular-nums; }
.nm-node.tone-0 .nm-node-h{ border-bottom-color:#0b3d91; }
.nm-node.tone-1 .nm-node-h{ border-bottom-color:#0f4c81; }
.nm-node.tone-2 .nm-node-h{ border-bottom-color:#155eef; }
.nm-node.tone-3 .nm-node-h{ border-bottom-color:#123a73; }
.nm-node.tone-4 .nm-node-h{ border-bottom-color:#1d4f91; }
.nm-node.tone-5 .nm-node-h{ border-bottom-color:#0a2f6b; }
.nm-node-h > div{ min-width:0; flex:1; }
.nm-node-h .nm-name,.nm-node-h small,.nm-node-h b{ color:#0f172a; }
.nm-up{ flex:0 0 auto; min-width:72px; padding:4px 6px; border-radius:8px; background:#e8eef8; color:#0b3d91; font-size:11px; font-weight:800; direction:ltr; text-align:center; font-variant-numeric:tabular-nums; }
.nm-tele{ padding:0 10px; }
.nm-ico{ width:36px; height:36px; border-radius:12px; background:#dbeafe; color:#1d4ed8; display:inline-flex; align-items:center; justify-content:center; flex:0 0 auto; }
.nm-ico svg{ width:20px; height:20px; }
.nm-node-h b{ display:flex; align-items:center; gap:6px; min-width:0; color:#0f172a; font-size:14px; }
.nm-node-h b .nm-name{ min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.nm-node-h small{ display:block; color:#475569; font-weight:800; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.nm-ip{ display:inline-flex; align-items:center; flex:0 0 auto; padding:1px 8px; border-radius:999px; background:#eff6ff; color:#1d4ed8; font-size:12px; font-weight:800; text-decoration:none; direction:ltr; font-variant-numeric:tabular-nums; }
.nm-ip:hover{ background:#dbeafe; }
.nm-dot{ width:8px; height:8px; border-radius:50%; background:#16a34a; display:inline-block; flex:0 0 auto; }
.nm-dot.is-off{ background:#dc2626; }
.nm-badge{ margin-inline-start:auto; background:#eff6ff; color:#1e3a8a; border-radius:999px; padding:2px 8px; font-size:12px; font-weight:800; font-variant-numeric:tabular-nums; flex:0 0 auto; }
.nm-tele{ display:flex; flex-wrap:wrap; gap:6px; margin:10px 0 4px; color:#334155; font-size:12px; font-weight:800; font-variant-numeric:tabular-nums; }
.nm-tele span{ background:#f8fafc; border:1px solid #e2e8f0; border-radius:999px; padding:3px 8px; }
.nm-kids{ margin:0; }
.nm-table{ width:100%; border-collapse:collapse; table-layout:fixed; margin-top:0; }
.nm-table th,.nm-table td{ border:1px solid #e2e8f0; padding:8px 8px; font-size:13px; font-weight:800; vertical-align:middle; }
.nm-table th{ background:#f1f5f9; color:#334155; font-size:11px; }
.nm-table td{ color:#0f172a; background:#fff; }
.nm-table tr:nth-child(even) td{ background:#f8fafc; }
.nm-table .c-name{ width:28%; }
.nm-table .c-sig{ width:12%; }
.nm-table .c-ccq{ width:10%; }
.nm-table .c-lat{ width:8%; }
.nm-table .c-up{ width:18%; }
.nm-table .c-rate{ width:24%; }
.nm-table .nm-namecell{ text-align:start; }
.nm-table .nm-namecell a,.nm-table .nm-namecell span{ display:block; color:#0f172a; text-decoration:none; line-height:1.25; white-space:normal; overflow-wrap:anywhere; }
.nm-table .ltr{ direction:ltr; text-align:center; font-variant-numeric:tabular-nums; white-space:nowrap; padding-left:6px; padding-right:6px; }
.nm-row{ display:none; }
.nm-inspect{ background:#111a2e; border:1px solid #1b2942; border-radius:16px; padding:12px; min-width:0; overflow:auto; }
.nm-inspect h3{ margin:0 0 10px; color:#f8fafc; font-size:15px; }
.nm-tools{ display:flex; gap:8px; margin-bottom:10px; }
.nm-tools input,.nm-tools select{ flex:1; min-height:36px; border:1px solid #1b2942; background:#0b111e; color:#e2e8f0; border-radius:10px; padding:0 10px; font:inherit; font-weight:800; }
.nm-sub{ background:#0b111e; border:1px solid #1b2942; border-radius:14px; padding:10px; margin-bottom:8px; }
.nm-sub-top{ display:flex; align-items:center; justify-content:space-between; gap:8px; }
.nm-sub-top b{ color:#f8fafc; }
.nm-live{ color:#10b981; font-size:11px; font-weight:800; }
.nm-gauges{ display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:6px; margin:8px 0; }
.nm-gauge{ background:#111a2e; border-radius:10px; padding:8px; text-align:center; }
.nm-gauge strong{ display:block; color:#f8fafc; font-variant-numeric:tabular-nums; }
.nm-gauge small{ color:#94a3b8; font-weight:800; }
.nm-sig-ok strong{ color:#10b981; }
.nm-sig-mid strong{ color:#f59e0b; }
.nm-sig-bad strong{ color:#ef4444; }
.nm-actions{ display:flex; flex-wrap:wrap; gap:6px; }
.nm-actions button,.nm-actions a{ border:1px solid #1b2942; background:#1b2942; color:#e2e8f0; border-radius:10px; min-height:32px; padding:0 10px; font:inherit; font-size:12px; font-weight:800; text-decoration:none; display:inline-flex; align-items:center; cursor:pointer; }
.nm-hub,.nm-linkgroup{ position:relative; }
.nm-wires{ position:absolute; inset:0; width:100%; height:100%; pointer-events:none; z-index:1; }
.nm-hub-core,.nm-link-core,.nm-node{ position:relative; z-index:2; }
button.nm-hub-core,button.nm-link-core{ border:0; cursor:pointer; font:inherit; }
.nm-hub-core small,.nm-link-core small{ display:block; font-size:11px; font-weight:700; opacity:.9; }
.nm-topo-pop{ position:fixed !important; inset:0 !important; background:rgba(15,23,42,.45); z-index:200000; display:flex; align-items:center; justify-content:center; padding:16px; }
.nm-topo-pop[hidden]{ display:none !important; }
.nm-topo-card{ width:min(360px,100%); background:#fff; border-radius:16px; padding:16px; display:grid; gap:8px; }
.nm-topo-card h3{ margin:0 0 6px; }
.nm-topo-card select{ min-height:38px; border:1px solid #cbd5e1; border-radius:10px; padding:0 10px; font:inherit; font-weight:800; }
.nm-topo-actions{ display:flex; gap:8px; margin-top:6px; }
.nm-topo-actions button{ min-height:36px; border:0; border-radius:10px; padding:0 12px; font:inherit; font-weight:800; cursor:pointer; background:#1d4ed8; color:#fff; }
.nm-topo-actions button[type="button"]{ background:#e2e8f0; color:#0f172a; }
.nm-empty{ color:#64748b; font-weight:800; padding:18px 8px; text-align:center; }
.nm-skel{ height:88px; border-radius:14px; background:linear-gradient(90deg,#e2e8f0,#f8fafc,#e2e8f0); background-size:200% 100%; animation:nmSh 1.2s linear infinite; }
@keyframes nmSh{ to{ background-position:-200% 0; } }
@media (min-width:721px){
  .nm-grid{ grid-template-columns:minmax(0,1fr); }
  .nm-canvas{ padding:16px; }
  .nm-hub,.nm-linkgroup{ padding:16px; }
  .nm-table{ table-layout:auto; }
  .nm-table .nm-namecell a,.nm-table .nm-namecell span{ white-space:nowrap; overflow:visible; }
}
@media (max-width:720px){
  .nm-node-h{ grid-template-columns:auto minmax(0,1fr); }
  .nm-head-stats{ grid-column:1 / -1; justify-content:stretch; }
  .nm-head-stats span{ flex:1; min-width:0; }
  body .main{ padding-left:0 !important; padding-right:0 !important; }
  .nm-split{ padding:4px 0 8px; }
  .nm-canvas{ padding:4px 0; border-radius:0; border-left:0; border-right:0; }
  .nm-hub,.nm-linkgroup{ padding:8px 2px 10px; border-radius:0; border-left:0; border-right:0; }
  .nm-node{ border-radius:8px; }
  .nm-table th,.nm-table td{ padding:6px 2px; font-size:11px; }
  .nm-table .c-name{ width:28%; }
  .nm-table .c-sig{ width:14%; }
  .nm-table .c-ccq{ width:9%; }
  .nm-table .c-lat{ width:7%; }
  .nm-table .c-up{ width:20%; }
  .nm-table .c-rate{ width:22%; }
  #devBoard[data-view="tree"] .dev-board-bar{ flex-wrap:wrap; padding:8px 6px; }
  #devBoard[data-view="tree"] .tx-search{ width:100%; margin:0; order:5; }
  .nm-hub-core img{ width:132px; height:auto; }
}
@media (max-width:980px){
  .nm-split{ grid-template-columns:minmax(0,1fr); }
  .nm-grid,.nm-kpis{ grid-template-columns:minmax(0,1fr); }
}
.tx-kid-meta b{ color:#0f172a; font-size:12px; font-variant-numeric:tabular-nums; }
.tx-empty{ display:block; width:100%; border:0; background:#fff; color:#475569; min-height:34px; font:inherit; font-size:12px; font-weight:800; }
.tx-foot{ display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap; padding:10px 14px; border-top:1px solid #e2e8f0; background:#fff; }
.tx-stamp{ font-size:12px; font-weight:800; color:#64748b; font-variant-numeric:tabular-nums; }
.tx-views{ display:flex; gap:6px; flex-wrap:wrap; }
.tx-views button{ border:1px solid #dbe3ee; background:#fff; color:#334155; border-radius:10px; min-height:34px; padding:0 12px; font:inherit; font-size:12px; font-weight:800; cursor:pointer; }
.tx-views button.on{ background:#1d4ed8; border-color:#1d4ed8; color:#fff; }
.tx-stats{ padding:14px; }
.tx-stats .dev-stats{ margin:0; }
@media (max-width:980px){
  .tx-grid,.tx-grid.cols-2,.tx-grid.cols-3{ grid-template-columns:minmax(0,1fr); }
  .tx-pair{ grid-template-columns:minmax(0,1fr); }
  .tx-head h3{ font-size:15px; }
  .tx-stage{ padding:12px 8px 6px; }
  .tx-foot{ position:sticky; bottom:0; }
  .tx-search{ min-width:0; flex:1 1 140px; }
}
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
    $bestNum = ($viewRow['best_freq_mhz'] !== null && $viewRow['best_freq_mhz'] !== '') ? (float) $viewRow['best_freq_mhz'] : null;
    $viewSnap = array();
    if (!empty($viewRow['live_snap'])) {
        $decSnap = json_decode((string) $viewRow['live_snap'], true);
        if (is_array($decSnap)) {
            $viewSnap = $decSnap;
        }
    }
    $cpuShow0 = devices_cpu_pct(isset($viewSnap['cpu']) ? $viewSnap['cpu'] : $viewRow['load_pct']);
    $ramShow0 = (isset($viewSnap['ram']) && $viewSnap['ram'] !== '' && is_numeric($viewSnap['ram'])) ? (int) round((float) $viewSnap['ram']) : null;
    $bwShow = isset($viewSnap['bandwidth']) ? trim((string) $viewSnap['bandwidth']) : '';
    $idShow = isset($viewSnap['identity']) ? trim((string) $viewSnap['identity']) : '';
    if ($idShow === '' && !empty($viewSnap['ssid'])) {
        $idShow = trim((string) $viewSnap['ssid']);
    }
    if ($idShow === '' && !empty($viewSnap['link_name'])) {
        $idShow = trim((string) $viewSnap['link_name']);
    }
    $linkShow = '—';
    if (array_key_exists('connected', $viewSnap)) {
        $linkShow = !empty($viewSnap['connected']) ? ($isEn ? 'Link up' : 'اللِنك شغال') : ($isEn ? 'Link down' : 'اللِنك طافي');
    }
    $cliShow = isset($viewStations) ? count($viewStations) : 0;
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
    </div>
    <div class="dev-actions">
        <span class="dev-pulse<?php echo ((string) $vLogin === '0') ? ' is-off' : ''; ?>" id="devLivePulse"><i></i> <span id="devLiveTxt"><?php echo ((string) $vLogin === '1') ? 'Live' : (((string) $vLogin === '0') ? ($isEn ? 'No login' : 'بدون دخول') : ($isEn ? 'Ping' : 'بنق')); ?></span></span>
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

<div class="dev-spec">
    <div class="head">
        <h3><?php echo e($isEn ? 'Spectrum' : 'الطيف الترددي'); ?></h3>
        <span class="dev-pulse" id="devSpecPulse"><i></i> <span id="devSpecHint"><?php echo e($isEn ? 'RF' : 'RF'); ?></span></span>
    </div>
    <div class="dev-spec-top">
        <?php
        $ringDraw = function ($pct, $color) {
            $p = ($pct === null) ? 0 : max(0, min(100, (float) $pct));
            $c = 264;
            $on = round($c * ($p / 100), 1);
            return '<svg viewBox="0 0 100 100"><circle cx="50" cy="50" r="42" fill="none" stroke="rgba(148,163,184,.25)" stroke-width="8"></circle>'
                . '<circle class="dev-arc" cx="50" cy="50" r="42" fill="none" stroke="' . $color . '" stroke-width="8" stroke-linecap="round"'
                . ' stroke-dasharray="' . $on . ' ' . $c . '" transform="rotate(-90 50 50)"></circle></svg>';
        };
        ?>
        <div class="dev-rings" id="devRings">
            <div class="dev-ring" data-ring="cpu">
                <?php echo $ringDraw($cpuShow0, '#60a5fa'); ?>
                <b id="devLoad"><?php echo e($cpuShow0 !== null ? ($cpuShow0 . '%') : '—'); ?></b>
                <span class="meta"><?php echo e($isEn ? 'CPU' : 'المعالج'); ?></span>
            </div>
            <div class="dev-ring" data-ring="ram">
                <?php echo $ringDraw($ramShow0, '#c084fc'); ?>
                <b id="devRam"><?php echo e($ramShow0 !== null ? ($ramShow0 . '%') : '—'); ?></b>
                <span class="meta">RAM</span>
            </div>
        </div>
        <div class="dev-chips" id="devChips">
            <span class="dev-chip"><b><?php echo e($isEn ? 'ID' : 'الهوية'); ?></b> <span id="devIdentity"><?php echo e($idShow !== '' ? $idShow : '—'); ?></span></span>
            <span class="dev-chip"><b><?php echo e($isEn ? 'Freq' : 'التردد'); ?></b> <span class="ltr" id="devFreq"><?php echo e($freqNum !== null ? ($freqNum . ' MHz') : '—'); ?></span></span>
            <span class="dev-chip"><b><?php echo e($isEn ? 'Best' : 'الأفضل'); ?></b> <span class="ltr" id="devBest"><?php echo e($bestNum !== null ? ($bestNum . ' MHz') : '—'); ?></span></span>
            <span class="dev-chip"><b><?php echo e($isEn ? 'Width' : 'العرض'); ?></b> <span id="devWidth"><?php echo e($bwShow !== '' ? $bwShow : '—'); ?></span></span>
            <span class="dev-chip"><b><?php echo e($isEn ? 'Link' : 'اللِنك'); ?></b> <span id="devLink"><?php echo e($linkShow); ?></span></span>
            <span class="dev-chip"><b><?php echo e($isEn ? 'Noise' : 'النويز'); ?></b> <span class="ltr" id="devNoise"><?php echo e($noiseNum !== null ? ($noiseNum . ' dBm') : '—'); ?></span></span>
            <span class="dev-chip"><b><?php echo e($isEn ? 'Signal' : 'الإشارة'); ?></b> <span class="ltr" id="devSignalBig"><?php echo e($sigNum !== null ? ($sigNum . ' dBm') : '—'); ?></span></span>
            <span class="dev-chip"><b>Ping</b> <span class="ltr" id="devPingSub"><?php echo e($vPing !== null ? ($vPing . ' ms') : '—'); ?></span></span>
            <span class="dev-chip"><b>Uptime</b> <span id="devUptime"><?php echo e(isset($viewSnap['uptime']) && $viewSnap['uptime'] !== '' ? $viewSnap['uptime'] : '—'); ?></span></span>
            <span class="dev-chip"><b><?php echo e($isEn ? 'Clients' : 'المتصلين'); ?></b> <button type="button" class="dev-clients-btn" id="devClientsToggle"><?php echo (int) $cliShow; ?></button></span>
        </div>
    </div>
    <div class="dev-spec-wrap">
        <div class="dev-spec-tip" id="devSpecTip" hidden><b id="devSpecTipFreq">—</b><span id="devSpecTipDb">—</span></div>
        <canvas id="devSpectrum" width="960" height="260"></canvas>
    </div>
    <div class="dev-spec-axis" id="devSpecAxis"></div>
    <div class="dev-spec-legend">
        <span><i style="background:#38bdf8"></i><?php echo e($isEn ? 'You' : 'موقعك'); ?></span>
        <span><i style="background:#fbbf24"></i><?php echo e($isEn ? 'Best' : 'الأفضل'); ?></span>
        <span><i style="background:#f472b6"></i><?php echo e($isEn ? 'Noise' : 'النويز'); ?></span>
        <span><i style="background:#22c55e"></i><?php echo e($isEn ? 'Clean' : 'نظيف'); ?></span>
        <span><i style="background:#ef4444"></i><?php echo e($isEn ? 'Busy' : 'مشغول'); ?></span>
    </div>
</div>
<span id="devLogin" hidden><?php echo e(devices_login_label($vLogin, $lang)); ?></span>
<span id="devRatesSub" hidden></span>
<span id="devLiveMeta" hidden></span>
<span id="devSpecMeta" hidden></span>
<span id="devModeSub" hidden></span>

<div class="panel glass-panel" id="devClientsPanel" style="margin:0 0 12px" hidden>
    <h3 style="margin:0 0 8px;font-size:15px"><?php echo e($isEn ? 'Connected under this radio' : 'المتصلين تحت المرسلة'); ?></h3>
    <div class="dev-client-head">
        <span><?php echo e($isEn ? 'Name' : 'الاسم'); ?></span>
        <span><?php echo e($isEn ? 'Signal' : 'الإشارة'); ?></span>
        <span>CCQ</span>
        <span><?php echo e($isEn ? 'Noise' : 'النويز'); ?></span>
        <span class="ltr">TX/RX</span>
        <span>IP</span>
        <span><?php echo e($isEn ? 'Uptime' : 'ابتايم'); ?></span>
    </div>
    <div id="devDetailClients"></div>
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
    <h3 style="margin:0 0 8px;font-size:15px"><?php echo e($isEn ? 'Stations' : 'المحطات'); ?></h3>
    <div class="table-wrap">
        <table class="table-compact dev-sta-table" id="devStaTable">
            <thead>
            <tr>
                <th>#</th>
                <th><?php echo e($isEn ? 'Name / MAC' : 'الاسم / الماك'); ?></th>
                <th><?php echo e($isEn ? 'Signal' : 'الإشارة'); ?></th>
                <th>CCQ</th>
                <th><?php echo e($isEn ? 'Noise' : 'النويز'); ?></th>
                <th>TX/RX</th>
                <th><?php echo e($isEn ? 'Subscriber' : 'المشترك'); ?></th>
            </tr>
            </thead>
            <tbody id="devStaBody">
            <?php if (!$viewStations): ?>
                <tr><td colspan="7"><?php echo e($isEn ? 'Waiting for live data…' : 'بانتظار بيانات حية…'); ?></td></tr>
            <?php else:
                $linkedByMac = array();
                foreach ($linkedSubs as $ls) {
                    $linkedByMac[devices_mac_fold(isset($ls['mac_address']) ? $ls['mac_address'] : '')] = $ls;
                }
                $si = 0;
                foreach ($viewStations as $vs):
                    $si++;
                    $fold = devices_mac_fold($vs['mac']);
                    $ls = isset($linkedByMac[$fold]) ? $linkedByMac[$fold] : null;
                    $pair = devices_rates_pair(isset($vs['tx_rate']) ? $vs['tx_rate'] : '', isset($vs['rx_rate']) ? $vs['rx_rate'] : '');
                    if ($pair === '' && !empty($viewRow['tx_rate'])) {
                        $pair = devices_rates_pair($viewRow['tx_rate'], isset($viewRow['rx_rate']) ? $viewRow['rx_rate'] : '');
                    }
                    ?>
                    <tr>
                        <td><?php echo (int) $si; ?></td>
                        <td><?php echo e($vs['name'] !== '' ? $vs['name'] : $vs['mac']); ?></td>
                        <td class="ltr"><?php echo e($vs['signal'] !== null ? ($vs['signal'] . ' dBm') : '—'); ?></td>
                        <td class="ltr"><?php echo e(isset($vs['ccq']) && $vs['ccq'] !== null ? $vs['ccq'] : '—'); ?></td>
                        <td class="ltr"><?php echo e($noiseNum !== null ? ($noiseNum . ' dBm') : '—'); ?></td>
                        <td class="ltr"><?php echo e($pair !== '' ? $pair : '—'); ?></td>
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
  var tip = document.getElementById('devSpecTip');
  var tipFreq = document.getElementById('devSpecTipFreq');
  var tipDb = document.getElementById('devSpecTipDb');
  var state = {
    signal: <?php echo json_encode($sigNum); ?>,
    noise: <?php echo json_encode($noiseNum); ?>,
    freq: <?php echo json_encode($freqNum); ?>,
    best: <?php echo json_encode($bestNum); ?>,
    bw: 80,
    bins: <?php echo json_encode(isset($viewSnap['spectrum']) && is_array($viewSnap['spectrum']) ? $viewSnap['spectrum'] : array()); ?>,
    t: 0,
    mouseX: -1,
    mouseOn: false,
    padL: 36,
    padR: 12,
    padT: 18,
    padB: 18,
    lo: 4920,
    hi: 6200,
    points: null
  };
  var axisPainted = false;
  var drawPending = false;

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
  }
  function setTxt(id, v) {
    var el = document.getElementById(id);
    if (el) el.textContent = v;
  }
  function paintRing(key, pct) {
    var box = document.querySelector('.dev-ring[data-ring="' + key + '"] .dev-arc');
    if (!box) return;
    var p = (pct == null || isNaN(pct)) ? 0 : Math.max(0, Math.min(100, pct));
    var c = 264;
    box.setAttribute('stroke-dasharray', (Math.round(c * (p / 100) * 10) / 10) + ' ' + c);
  }
  function bandOf(f) {
    if (f != null && f < 3000) return { lo: 2412, hi: 2484, step: 5 };
    return { lo: 4920, hi: 6200, step: 20 };
  }
  function xOf(freq, lo, hi, w, padL, padR) {
    padL = padL || 0; padR = padR || 0;
    var usable = Math.max(1, w - padL - padR);
    return padL + ((freq - lo) / Math.max(1, hi - lo)) * usable;
  }
  function freqAtX(x, w) {
    var u = Math.max(1, w - state.padL - state.padR);
    var t = (x - state.padL) / u;
    t = Math.max(0, Math.min(1, t));
    return state.lo + t * (state.hi - state.lo);
  }
  function normNoise(v) {
    if (v == null || isNaN(v)) return null;
    var n = Number(v);
    if (n > 0 && n <= 120) n = -n;
    if (n > -40 || n < -120) return null;
    return n;
  }
  function normSig(v) {
    if (v == null || isNaN(v)) return null;
    var n = Number(v);
    if (n > 0 && n <= 120) n = -n;
    if (n > 0 || n < -120) return null;
    return n;
  }
  function dbToY(db, top, bottom, loDb, hiDb) {
    var n = (db - loDb) / Math.max(1, hiDb - loDb);
    n = Math.max(0, Math.min(1, n));
    return bottom - n * (bottom - top);
  }
  function energyAt(f, noise, sig, bwMhz, binMap, step) {
    // تموج ثابت يعتمد على التردد + النويز الحقيقي فقط (بدون حركة زمنية)
    var shape =
      Math.sin(f * 0.017) * 3.2 +
      Math.sin(f * 0.041 + 1.3) * 5.0 +
      Math.sin(f * 0.0095 + 0.7) * 2.4 +
      Math.sin(f * 0.067 + 2.1) * 1.7;
    var energy = noise + Math.max(0, shape);
    if (binMap) {
      var key = Math.round(f / step) * step;
      if (binMap[key] != null) energy = Math.max(energy, binMap[key]);
    }
    if (state.freq != null && sig != null) {
      var dist = Math.abs(f - state.freq);
      if (dist < bwMhz * 0.7) {
        energy += Math.max(0, (sig - noise)) * Math.exp(-(dist * dist) / (2 * (bwMhz * 0.22) * (bwMhz * 0.22)));
      }
    }
    return energy;
  }
  function buildBinMap() {
    var map = {};
    if (!state.bins || !state.bins.length) return map;
    for (var i = 0; i < state.bins.length; i++) {
      var b = state.bins[i];
      if (!b || b.f == null || b.db == null) continue;
      var bd = normNoise(b.db);
      if (bd == null) {
        bd = Number(b.db);
        if (bd > 0 && bd <= 120) bd = -bd;
      }
      map[Math.round(Number(b.f))] = bd;
    }
    return map;
  }
  function drawSpectrum(now) {
    if (!ctx || !canvas) return;
    var w = canvas.width, h = canvas.height;
    var padL = state.padL, padR = state.padR, padT = state.padT, padB = state.padB;
    var band = bandOf(state.freq || state.best);
    state.lo = band.lo; state.hi = band.hi;
    var noise = normNoise(state.noise);
    if (noise == null) noise = -96;
    var sig = normSig(state.signal);
    if (sig != null && noise > sig) noise = sig - 25;
    var bwMhz = state.bw || 40;
    var loDb = Math.min(-110, noise - 8);
    var hiDb = Math.max(-42, (sig != null ? sig + 6 : -42));
    var binMap = buildBinMap();
    var usableW = w - padL - padR;
    var samples = 96;
    var pts = new Array(samples);
    var i, f, db, x, y;
    for (i = 0; i < samples; i++) {
      f = state.lo + (i / (samples - 1)) * (state.hi - state.lo);
      db = energyAt(f, noise, sig, bwMhz, binMap, band.step);
      x = padL + (i / (samples - 1)) * usableW;
      y = dbToY(db, padT, h - padB, loDb, hiDb);
      pts[i] = { x: x, y: y, f: f, db: db };
    }
    state.points = pts;

    ctx.clearRect(0, 0, w, h);
    var bg = ctx.createLinearGradient(0, 0, 0, h);
    bg.addColorStop(0, '#07111f');
    bg.addColorStop(1, '#020617');
    ctx.fillStyle = bg;
    ctx.fillRect(0, 0, w, h);

    // تموج مملوء بتدرج لوني بدون أعمدة
    ctx.beginPath();
    ctx.moveTo(pts[0].x, h - padB);
    ctx.lineTo(pts[0].x, pts[0].y);
    for (i = 1; i < samples; i++) {
      var p0 = pts[i - 1], p1 = pts[i];
      var mx = (p0.x + p1.x) * 0.5;
      ctx.quadraticCurveTo(p0.x, p0.y, mx, (p0.y + p1.y) * 0.5);
    }
    ctx.lineTo(pts[samples - 1].x, pts[samples - 1].y);
    ctx.lineTo(pts[samples - 1].x, h - padB);
    ctx.closePath();
    var fill = ctx.createLinearGradient(0, padT, 0, h - padB);
    fill.addColorStop(0, 'rgba(56,189,248,.55)');
    fill.addColorStop(0.35, 'rgba(34,197,94,.38)');
    fill.addColorStop(0.65, 'rgba(234,179,8,.28)');
    fill.addColorStop(1, 'rgba(239,68,68,.12)');
    ctx.fillStyle = fill;
    ctx.fill();

    ctx.beginPath();
    ctx.moveTo(pts[0].x, pts[0].y);
    for (i = 1; i < samples; i++) {
      p0 = pts[i - 1]; p1 = pts[i];
      mx = (p0.x + p1.x) * 0.5;
      ctx.quadraticCurveTo(p0.x, p0.y, mx, (p0.y + p1.y) * 0.5);
    }
    ctx.lineTo(pts[samples - 1].x, pts[samples - 1].y);
    var stroke = ctx.createLinearGradient(padL, 0, w - padR, 0);
    stroke.addColorStop(0, '#22c55e');
    stroke.addColorStop(0.35, '#eab308');
    stroke.addColorStop(0.65, '#f97316');
    stroke.addColorStop(1, '#ef4444');
    ctx.strokeStyle = stroke;
    ctx.lineWidth = 2;
    ctx.lineJoin = 'round';
    ctx.stroke();

    // علامات الموقع/الأفضل كنقاط ناعمة بدون خطوط شبكة
    function markDot(freq, color, label) {
      if (freq == null || isNaN(freq)) return;
      var mx2 = xOf(freq, state.lo, state.hi, w, padL, padR);
      var my = h - padB;
      for (var j = 0; j < pts.length - 1; j++) {
        if (pts[j].x <= mx2 && pts[j + 1].x >= mx2) {
          var tt = (mx2 - pts[j].x) / Math.max(1, pts[j + 1].x - pts[j].x);
          my = pts[j].y + (pts[j + 1].y - pts[j].y) * tt;
          break;
        }
      }
      ctx.beginPath();
      ctx.fillStyle = color;
      ctx.arc(mx2, my, 4.5, 0, Math.PI * 2);
      ctx.fill();
      ctx.font = 'bold 11px sans-serif';
      ctx.fillText(label + ' ' + Math.round(freq), Math.max(padL, Math.min(w - padR - 88, mx2 - 28)), Math.max(padT + 10, my - 10));
    }
    markDot(state.freq, '#38bdf8', isEn ? 'You' : 'أنت');
    if (state.best != null && (state.freq == null || Math.abs(state.best - state.freq) >= 1)) {
      markDot(state.best, '#fbbf24', isEn ? 'Best' : 'أفضل');
    }

    // مؤشر الماوس
    if (state.mouseOn && state.mouseX >= padL && state.mouseX <= w - padR) {
      var mf = freqAtX(state.mouseX, w);
      var md = noise;
      var my2 = h - padB;
      for (i = 0; i < pts.length - 1; i++) {
        if (pts[i].x <= state.mouseX && pts[i + 1].x >= state.mouseX) {
          var u = (state.mouseX - pts[i].x) / Math.max(1, pts[i + 1].x - pts[i].x);
          my2 = pts[i].y + (pts[i + 1].y - pts[i].y) * u;
          md = pts[i].db + (pts[i + 1].db - pts[i].db) * u;
          break;
        }
      }
      ctx.strokeStyle = 'rgba(226,232,240,.65)';
      ctx.lineWidth = 1;
      ctx.beginPath();
      ctx.moveTo(state.mouseX, padT);
      ctx.lineTo(state.mouseX, h - padB);
      ctx.stroke();
      ctx.beginPath();
      ctx.fillStyle = '#f8fafc';
      ctx.arc(state.mouseX, my2, 3.5, 0, Math.PI * 2);
      ctx.fill();
      if (tip) {
        tip.hidden = false;
        tip.classList.add('is-on');
        if (tipFreq) tipFreq.textContent = Math.round(mf) + ' MHz';
        if (tipDb) tipDb.textContent = (Math.round(md * 10) / 10) + ' dBm';
        var tipX = state.mouseX + 12;
        if (tipX > w - 140) tipX = state.mouseX - 130;
        tip.style.left = tipX + 'px';
        tip.style.top = Math.max(6, my2 - 42) + 'px';
      }
    } else if (tip) {
      tip.classList.remove('is-on');
      tip.hidden = true;
    }

    if (!axisPainted) {
      var axis = document.getElementById('devSpecAxis');
      if (axis) {
        var ticks = [];
        for (var n = 0; n < 7; n++) ticks.push(Math.round(state.lo + (n / 6) * (state.hi - state.lo)) + '');
        axis.style.direction = 'ltr';
        axis.style.paddingLeft = padL + 'px';
        axis.innerHTML = ticks.map(function (x) { return '<span>' + x + '</span>'; }).join('');
      }
      axisPainted = true;
    }
  }
  function requestDraw() {
    if (drawPending) return;
    drawPending = true;
    requestAnimationFrame(function () {
      drawPending = false;
      drawSpectrum();
    });
  }
  if (ctx && canvas) {
    drawSpectrum();
    canvas.addEventListener('mousemove', function (e) {
      var rect = canvas.getBoundingClientRect();
      var scaleX = canvas.width / Math.max(1, rect.width);
      state.mouseX = (e.clientX - rect.left) * scaleX;
      state.mouseOn = true;
      requestDraw();
    });
    canvas.addEventListener('mouseleave', function () {
      state.mouseOn = false;
      state.mouseX = -1;
      requestDraw();
    });
  }

  function paintDetailClients(stas, noiseFloor, linked, liveSsid) {
    var box = document.getElementById('devDetailClients');
    var btn = document.getElementById('devClientsToggle');
    if (btn) btn.textContent = String((stas && stas.length) || 0);
    if (!box) return;
    if (!stas || !stas.length) {
      box.innerHTML = '<div class="dev-client-row"><span class="grow">' + esc(isEn ? 'No clients' : 'ماكو متصلين') + '</span></div>';
      return;
    }
    box.innerHTML = stas.map(function (s) {
      var fold = String(s.mac || '').toLowerCase().replace(/[^0-9a-f]/g, '');
      var ls = linked[fold];
      var who = s.name || s.mac || '—';
      if (ls) {
        var dn = ls.display_name || ls.username || who;
        who = '<a href="sas_user.php?u=' + encodeURIComponent(ls.username || '') + '">' + esc(dn) + '</a>';
      } else {
        who = esc(who);
      }
      var ip = (ls && ls.framed_ip) ? ls.framed_ip : '—';
      var up = (s.uptime != null && s.uptime !== '') ? (isNaN(s.uptime) ? s.uptime : fmtDur(s.uptime)) : '—';
      var rates = s.rates || ((s.tx_rate || s.rx_rate) ? ((s.tx_rate || '—') + '/' + (s.rx_rate || '—')) : '—');
      return '<div class="dev-client-row">' +
        '<span class="grow">' + who + '</span>' +
        '<small class="ltr">' + esc(s.signal != null ? (s.signal + ' dBm') : '—') + '</small>' +
        '<small class="ltr">' + esc(s.ccq != null ? s.ccq : '—') + '</small>' +
        '<small class="ltr">' + esc(noiseFloor != null ? (noiseFloor + ' dBm') : '—') + '</small>' +
        '<small class="ltr">' + esc(rates) + '</small>' +
        '<small class="ltr">' + esc(ip) + '</small>' +
        '<small>' + esc(up) + '</small></div>';
    }).join('');
  }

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
    state.signal = normSig(d.signal_dbm);
    state.noise = normNoise(d.noise_dbm);
    if (state.noise != null && state.signal != null && state.noise > state.signal) {
      state.noise = state.signal - 25;
    }
    state.freq = d.freq_mhz;
    state.best = d.best_freq_mhz;
    if (live.spectrum && live.spectrum.length) state.bins = live.spectrum;
    else if (d.spectrum && d.spectrum.length) state.bins = d.spectrum;
    axisPainted = false;
    requestDraw();
    if (live.bandwidth) {
      var m = String(live.bandwidth).match(/(\d+)/);
      if (m) state.bw = parseInt(m[1], 10) || state.bw;
    }
    setTxt('devSignalBig', state.signal != null ? (state.signal + ' dBm') : '—');
    setTxt('devNoise', state.noise != null ? (state.noise + ' dBm') : '—');
    setTxt('devFreq', d.freq_mhz != null ? (d.freq_mhz + ' MHz') : '—');
    var upShow = live.uptime || d.uptime || (live.uptime_sec != null ? fmtDur(live.uptime_sec) : '—');
    setTxt('devUptime', upShow);
    var offline = (d.status === 'offline' || d.status === 'timeout');
    var noLogin = String(d.login_ok) === '0';
    document.body.classList.toggle('dev-dead', offline || noLogin);
    var warn = document.getElementById('devWarn');
    var err = d.last_error || '';
    if (warn) {
      if (!offline && !noLogin) warn.hidden = true;
      else {
        warn.hidden = false;
        if (offline) warn.textContent = isEn ? 'Radio is not reachable on the network' : 'الجهاز غير متصل بالشبكة';
        else if (err === 'rest_disabled' || err === 'api_unreachable') {
          warn.textContent = isEn
            ? 'Device replies to ping, but REST/API is closed. Open www-ssl or API (8728) or set the correct port.'
            : 'الجهاز يرد على البنق، بس REST/API مطفي. فعّل www-ssl أو API (8728) أو صحح البورت.';
        } else if (err === 'mimosa_unreachable') {
          warn.textContent = isEn
            ? 'Mimosa is unreachable on HTTP — check IP/port 80'
            : 'ميموسا ما ردّت على HTTP — تأكد من الآيبي وبورت 80';
        } else {
          warn.textContent = isEn
            ? 'Login rejected — check the password saved for this radio'
            : 'الدخول مرفوض — تأكد من الباسورد المحفوظ لهذا الجهاز';
        }
      }
    }
    var pulse = document.getElementById('devLivePulse');
    var liveTxt = document.getElementById('devLiveTxt');
    if (pulse) pulse.classList.toggle('is-off', noLogin || offline);
    if (liveTxt) {
      liveTxt.textContent = (!offline && !noLogin) ? 'Live' : (offline ? (isEn ? 'Down' : 'طافي') : (isEn ? 'No login' : 'بدون دخول'));
    }
    var ethBox = document.getElementById('devEthBody');
    if (ethBox) {
      var eths = live.ethernet || [];
      if (!eths.length && d.eth_speed) {
        eths = [{ name: 'LAN', up: 1, speed: d.eth_speed }];
      }
      if (!eths.length) {
        ethBox.innerHTML = '<tr><td colspan="3">—</td></tr>';
      } else {
        ethBox.innerHTML = eths.map(function (x) {
          return '<tr><td>' + esc(x.name || '') + '</td><td>' + (x.up ? 'up' : 'down') + '</td><td>' + esc(x.speed || d.eth_speed || '—') + '</td></tr>';
        }).join('');
      }
    }
    var cpuN = (d.cpu != null) ? Math.round(d.cpu) : null;
    var ramN = (d.ram != null) ? Math.round(d.ram) : ((live.ram != null) ? Math.round(live.ram) : null);
    var cliN = (d.stations || []).length;
    setTxt('devLoad', cpuN != null ? (cpuN + '%') : '—');
    setTxt('devRam', ramN != null ? (ramN + '%') : '—');
    paintRing('cpu', cpuN);
    paintRing('ram', ramN);
    var bwTxt = live.bandwidth || d.bandwidth || '';
    setTxt('devWidth', bwTxt || '—');
    if (bwTxt) {
      var mb = String(bwTxt).match(/(\d+)/);
      if (mb) state.bw = parseInt(mb[1], 10) || state.bw;
    }
    setTxt('devBest', d.best_freq_mhz != null ? (d.best_freq_mhz + ' MHz') : '—');
    var who = live.identity || live.link_name || live.ssid || d.identity || d.link_name || d.ssid || '';
    setTxt('devIdentity', who || '—');
    var linkOn = (live.connected === true || live.connected === 1 || d.connected === 1 || d.connected === true);
    var linkOff = (live.connected === false || live.connected === 0 || d.connected === 0);
    setTxt('devLink', linkOn ? (isEn ? 'Link up' : 'اللِنك شغال') : (linkOff ? (isEn ? 'Link down' : 'اللِنك طافي') : '—'));
    setTxt('devLogin', (data.labels && data.labels.login) ? data.labels.login : '—');
    setTxt('devPingSub', d.ping_ms != null ? (d.ping_ms + ' ms') : '—');
    var meta = [];
    if (live.ssid) meta.push('SSID ' + live.ssid);
    if (live.distance_m != null) meta.push((isEn ? 'Distance ' : 'المسافة ') + live.distance_m + ' m');
    if (live.availability != null) meta.push((isEn ? 'Avail ' : 'توفّر ') + live.availability + '%');
    if (live.temp_c != null) meta.push((isEn ? 'Temp ' : 'حرارة ') + live.temp_c + '°C');
    if (live.tx_power != null) meta.push('TX ' + live.tx_power + ' dBm');
    setTxt('devLiveMeta', meta.join(' · '));
    setTxt('devSpecHint', state.bw ? ('BW ' + state.bw) : 'RF');

    var linked = {};
    (data.linked || []).forEach(function (ls) {
      linked[String(ls.mac_address || '').toLowerCase().replace(/[^0-9a-f]/g, '')] = ls;
    });
    paintDetailClients(d.stations || [], d.noise_dbm, linked, live.ssid || '');
    var body = document.getElementById('devStaBody');
    if (body) {
      var stas = d.stations || [];
      if (!stas.length) {
        body.innerHTML = '<tr><td colspan="8">' + esc(isEn ? 'No stations' : 'ماكو محطات') + '</td></tr>';
      } else {
        body.innerHTML = stas.map(function (s, i) {
          var fold = String(s.mac || '').toLowerCase().replace(/[^0-9a-f]/g, '');
          var ls = linked[fold];
          var sub = '—';
          if (ls) {
            var dn = ls.display_name || ls.username || '';
            sub = '<a href="sas_user.php?u=' + encodeURIComponent(ls.username || '') + '">' + esc(dn) + '</a>';
          }
          var noiseShow = state.noise != null ? (state.noise + ' dBm') : '—';
          var rates = s.rates || ((s.tx_rate || s.rx_rate) ? ((s.tx_rate || '—') + '/' + (s.rx_rate || '—')) : (d.tx_rate || d.rx_rate ? ((d.tx_rate || '—') + '/' + (d.rx_rate || '—')) : '—'));
          return '<tr><td>' + (i + 1) + '</td><td>' + esc(s.name || s.mac || '—') + '</td><td class="ltr">' +
            esc(s.signal != null ? (s.signal + ' dBm') : '—') + '</td><td class="ltr">' +
            esc(s.ccq != null ? s.ccq : '—') + '</td><td class="ltr">' + esc(noiseShow) + '</td><td class="ltr">' +
            esc(rates) + '</td><td>' + sub + '</td></tr>';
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
  var clientsBtn = document.getElementById('devClientsToggle');
  var clientsPanel = document.getElementById('devClientsPanel');
  if (clientsBtn && clientsPanel) {
    clientsBtn.addEventListener('click', function () {
      clientsPanel.hidden = !clientsPanel.hidden;
    });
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
$treeColDefs = array(
    'name' => $isEn ? 'Name' : 'الاسم',
    'sig' => 'dBm',
    'ccq' => 'CCQ',
    'lat' => 'ms',
    'up' => $isEn ? 'Uptime' : 'ابتايم',
    'rate' => $isEn ? 'Rate' : 'ريت',
);
$treeMac = array();
try {
    $stTreeMac = $pdo->prepare('SELECT username, display_name, mac_address, framed_ip FROM sas_users_cache WHERE tenant_id = :t AND mac_address IS NOT NULL AND mac_address <> ""');
    $stTreeMac->execute(array(':t' => function_exists('current_tenant_id') ? (int) current_tenant_id() : 1));
    foreach ($stTreeMac->fetchAll(PDO::FETCH_ASSOC) as $srTree) {
        $foldTree = devices_mac_fold($srTree['mac_address']);
        if ($foldTree !== '') {
            $treeMac[$foldTree] = $srTree;
        }
    }
} catch (Exception $eTreeMac) {
    $treeMac = array();
}
$treeDevices = array();
$treeTotal = 0;
foreach ($rows as $trRow) {
    $trRole = isset($trRow['device_role']) ? (string) $trRow['device_role'] : '';
    if ($trRole === 'switch') {
        continue;
    }
    $trKids = array();
    $trCli = devices_tree_clients($pdo, (int) $trRow['id']);
    $trNo = 0;
    foreach ($trCli as $trC) {
        $trMac = isset($trC['mac']) ? (string) $trC['mac'] : '';
        $trFold = devices_mac_fold($trMac);
        $trSub = ($trFold !== '' && isset($treeMac[$trFold])) ? $treeMac[$trFold] : null;
        $trNo++;
        $trKids[] = devices_tree_client_view($trC, $trSub, $trNo);
    }
    $trN = count($trKids);
    $treeTotal += $trN;
    $trStatus = isset($trRow['status']) ? (string) $trRow['status'] : 'unknown';
    $trDead = ($trStatus === 'offline' || (isset($trRow['login_ok']) && (string) $trRow['login_ok'] === '0'));
    $trSnap = array();
    if (!empty($trRow['live_snap'])) {
        $trDec = json_decode((string) $trRow['live_snap'], true);
        if (is_array($trDec)) {
            $trSnap = $trDec;
        }
    }
    $trCcq = '—';
    if ($trKids && isset($trKids[0]['ccq']) && $trKids[0]['ccq'] !== '' && $trKids[0]['ccq'] !== '—') {
        $trCcq = (string) $trKids[0]['ccq'];
    }
    $trUp = '';
    if (!empty($trSnap['uptime'])) {
        $trUp = $trSnap['uptime'];
    } elseif ($trKids && !empty($trKids[0]['uptime'])) {
        $trUp = $trKids[0]['uptime'];
    }
    $treeDevices[] = array(
        'id' => (int) $trRow['id'],
        'name' => (string) $trRow['name'],
        'ip' => isset($trRow['mgmt_ip']) ? (string) $trRow['mgmt_ip'] : '',
        'ip_url' => (isset($trRow['mgmt_ip']) && $trRow['mgmt_ip'] !== '' && function_exists('sas_cpe_login_url'))
            ? sas_cpe_login_url($trRow['mgmt_ip'])
            : ('http://' . (isset($trRow['mgmt_ip']) ? $trRow['mgmt_ip'] : '') . '/'),
        'uplink_id' => isset($trRow['uplink_id']) ? (int) $trRow['uplink_id'] : 0,
        'site' => isset($trRow['site']) ? trim((string) $trRow['site']) : '',
        'type' => isset($trRow['device_type']) ? (string) $trRow['device_type'] : '',
        'role' => $trRole,
        'status' => $trStatus,
        'dead' => $trDead,
        'clients_n' => $trN,
        'clients' => $trKids,
        'rates' => devices_rate_m(isset($trRow['tx_rate']) ? $trRow['tx_rate'] : '') . ' / ' . devices_rate_m(isset($trRow['rx_rate']) ? $trRow['rx_rate'] : ''),
        'uptime' => devices_uptime_clock($trUp),
        'ccq' => $trCcq,
        'peer' => 0,
        'img' => devices_tree_image_key(
            isset($trRow['device_type']) ? $trRow['device_type'] : '',
            $trRole,
            isset($trSnap['model']) ? $trSnap['model'] : '',
            isset($trSnap['identity']) ? $trSnap['identity'] : '',
            isset($trRow['name']) ? $trRow['name'] : ''
        ),
    );
}
$treePeer = array();
$treeSiteMap = array();
foreach ($treeDevices as $tdPeer) {
    if ($tdPeer['site'] === '') {
        continue;
    }
    $treeSiteMap[$tdPeer['site']][] = $tdPeer;
}
foreach ($treeSiteMap as $sitePeers) {
    $masterId = 0;
    $slaveId = 0;
    foreach ($sitePeers as $sp) {
        if (preg_match('/ماستر|master/iu', $sp['name'])) {
            $masterId = (int) $sp['id'];
        }
        if (preg_match('/سليف|slave/iu', $sp['name'])) {
            $slaveId = (int) $sp['id'];
        }
    }
    if ($masterId > 0 && $slaveId > 0 && $masterId !== $slaveId) {
        $treePeer[$masterId] = $slaveId;
        $treePeer[$slaveId] = $masterId;
    }
}
foreach ($treeDevices as $tdi => $tdPeer) {
    if (isset($treePeer[$tdPeer['id']])) {
        $treeDevices[$tdi]['peer'] = (int) $treePeer[$tdPeer['id']];
    }
}
$treeCols = count($treeDevices) <= 1 ? 1 : (count($treeDevices) === 2 ? 2 : 3);
$viewQs = '';
if ($q !== '') { $viewQs .= '&q=' . rawurlencode($q); }
if ($filterType !== '') { $viewQs .= '&type=' . rawurlencode($filterType); }
if ($filterRole !== '') { $viewQs .= '&role=' . rawurlencode($filterRole); }
if ($filterStatus !== '') { $viewQs .= '&status=' . rawurlencode($filterStatus); }
if ($filterAgent !== '') { $viewQs .= '&agent=' . rawurlencode($filterAgent); }
?>
<div class="dw-tabs">
    <a class="on" href="devices.php"><?php echo e($isEn ? 'Network devices' : 'أجهزة الشبكة'); ?></a>
    <a href="devices.php?tab=watch"><?php echo e($isEn ? 'Watch & alerts' : 'مراقبة الأجهزة والإشعار'); ?></a>
</div>
<div class="dev-board" id="devBoard" data-view="<?php echo e($viewMode); ?>">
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
            </div>
        </div>
        <div class="nm-bar-folds" id="nmBarFolds">
            <button type="button" id="nmOpenAll"><?php echo e($isEn ? 'Open all' : 'فتح الكل'); ?></button>
            <button type="button" id="nmFoldAll"><?php echo e($isEn ? 'Fold all' : 'طي الكل'); ?></button>
        </div>
        <h2 id="devBoardTitle"><?php echo e($viewMode === 'tree' ? ($isEn ? 'Connected on radios' : 'المتصلين على المرسلات') : ($isEn ? 'Radios' : 'المرسلات')); ?> <small><?php echo count($rows); ?></small></h2>
        <label class="tx-search">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
            <input type="search" id="txSearch" value="<?php echo e($q); ?>" placeholder="<?php echo e($isEn ? 'Search radio or subscriber' : 'بحث مرسلة أو مشترك'); ?>" autocomplete="off">
        </label>
        <div class="tx-bar-tools">
            <button type="button" class="tx-cols-btn" id="devColsBtn" title="<?php echo e($isEn ? 'Columns' : 'الأعمدة'); ?>" aria-label="<?php echo e($isEn ? 'Columns' : 'الأعمدة'); ?>" aria-expanded="false" aria-controls="devColsPop">|||</button>
            <button type="button" class="tx-refresh-bar" id="txRefreshBar" title="<?php echo e($isEn ? 'Refresh' : 'تحديث'); ?>" aria-label="<?php echo e($isEn ? 'Refresh' : 'تحديث'); ?>">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M20 12a8 8 0 1 1-2.2-5.5"/><path d="M20 4v6h-6"/></svg>
            </button>
            <div class="dev-cols-pop" id="devColsPop" data-cols="<?php echo e($viewMode === 'list' ? 'list' : 'tree'); ?>">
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
                <div id="nmColList">
                    <?php foreach ($treeColDefs as $ck => $cl): ?>
                        <div class="dev-col-row" data-nm-col-row="<?php echo e($ck); ?>">
                            <button type="button" class="dev-col-shift" data-dir="-1">▲</button>
                            <button type="button" class="dev-col-shift" data-dir="1">▼</button>
                            <label><input type="checkbox" data-nm-col="<?php echo e($ck); ?>" checked> <?php echo e($cl); ?></label>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <div class="dev-search-anchor">
            <button type="button" class="dev-search-btn" id="devSearchBtn" hidden><?php echo e($isEn ? 'Search' : 'بحث'); ?></button>
            <button type="button" class="dev-search-btn" id="devFoldAll" style="background:#334155"><?php echo e($isEn ? 'Clients' : 'المتصلين'); ?></button>
            <div class="dev-search-pop" id="devSearchPop">
                <form method="get" action="devices.php">
                    <input type="hidden" name="view" id="devSearchView" value="<?php echo e($viewMode); ?>">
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
    <div class="tx-stats" id="txStats">
        <div class="dev-stats">
            <div class="dev-stat"><b><?php echo (int) $stats['total']; ?></b><span><?php echo e($isEn ? 'Radios' : 'المرسلات'); ?></span></div>
            <div class="dev-stat is-ok"><b><?php echo (int) $stats['ok']; ?></b><span><?php echo e($isEn ? 'OK' : 'سليم'); ?></span></div>
            <div class="dev-stat is-full"><b><?php echo (int) $stats['full_load']; ?></b><span><?php echo e($isEn ? 'Full load' : 'فول لود'); ?></span></div>
            <div class="dev-stat is-timeout"><b><?php echo (int) $stats['timeout']; ?></b><span><?php echo e($isEn ? 'Timeout' : 'تايم أوت'); ?></span></div>
            <div class="dev-stat is-off"><b><?php echo (int) $stats['offline']; ?></b><span><?php echo e($isEn ? 'Offline' : 'طافي'); ?></span></div>
        </div>
        <div class="dev-stat" style="margin-top:8px"><b id="txStatsOnline"><?php echo number_format((int) $treeTotal); ?></b><span><?php echo e($isEn ? 'Connected subscribers' : 'مشترك متصل'); ?></span></div>
    </div>
    <div class="tx-wrap nm-wrap" id="txWrap">
        <div class="nm-split">
            <div class="nm-canvas tx-stage" id="txStage">
                <div id="txGrid">
                    <div class="nm-skel"></div>
                    <div class="nm-skel"></div>
                </div>
            </div>
        </div>
        <button type="button" id="txRefresh" hidden></button>
        <button type="button" id="txRoot" hidden></button>
        <script type="application/json" id="txBoot"><?php echo json_encode(array('devices' => $treeDevices, 'total' => (int) $treeTotal, 'topo' => devices_topo_get($pdo)), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
        <div class="nm-topo-pop" id="nmTopoPop" hidden>
            <form method="post" class="nm-topo-card">
                <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="action" value="topo_save">
                <h3><?php echo e($isEn ? 'Change connection' : 'تغيير الربط'); ?></h3>
                <label><?php echo e($isEn ? 'Root type' : 'نوع الربط'); ?></label>
                <select name="topo_kind" id="nmTopoKind">
                    <?php foreach (devices_topo_kinds() as $tk => $tm): ?>
                        <option value="<?php echo e($tk); ?>"><?php echo e($isEn ? $tm['en'] : $tm['ar']); ?></option>
                    <?php endforeach; ?>
                </select>
                <label id="nmTopoLinkLab"><?php echo e($isEn ? 'Link device' : 'جهاز اللنك'); ?></label>
                <select name="topo_link" id="nmTopoLink">
                    <option value="0"><?php echo e($isEn ? 'Choose link' : 'اختر اللنك'); ?></option>
                    <?php foreach ($treeDevices as $tdLink): ?>
                        <?php if ($tdLink['role'] === 'link' || $tdLink['role'] === 'switch'): ?>
                            <option value="<?php echo (int) $tdLink['id']; ?>"><?php echo e($tdLink['name']); ?></option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
                <div class="nm-topo-actions">
                    <button type="submit"><?php echo e($isEn ? 'Save' : 'حفظ'); ?></button>
                    <button type="button" id="nmTopoClose"><?php echo e($isEn ? 'Close' : 'إغلاق'); ?></button>
                </div>
            </form>
        </div>
    </div>
    <form method="post" id="devDelForm" class="dev-board-table dev-list-pane" onsubmit="return document.querySelectorAll('.dev-pick:checked').length>0 && confirm(<?php echo json_encode($isEn ? 'Delete the selected devices?' : 'تأكيد حذف الأجهزة المحددة؟'); ?>);">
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
                $cpuNum = devices_cpu_pct(isset($snap['cpu']) && $snap['cpu'] !== '' && $snap['cpu'] !== null ? $snap['cpu'] : (isset($r['load_pct']) ? $r['load_pct'] : null));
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
                    <td class="col-name"><a class="dev-name" href="devices.php?id=<?php echo (int) $r['id']; ?>"><?php echo e($r['name']); ?></a>
                        <?php
                        $rowFreq = ($r['freq_mhz'] !== null && $r['freq_mhz'] !== '') ? ((float) $r['freq_mhz'] . ' MHz') : '';
                        $rowBw = isset($snap['bandwidth']) ? trim((string) $snap['bandwidth']) : '';
                        $rowWho = '';
                        if (!empty($snap['identity'])) { $rowWho = trim((string) $snap['identity']); }
                        elseif (!empty($snap['ssid'])) { $rowWho = trim((string) $snap['ssid']); }
                        elseif (!empty($snap['link_name'])) { $rowWho = trim((string) $snap['link_name']); }
                        $rowBits = array();
                        if ($rowFreq !== '') { $rowBits[] = $rowFreq; }
                        if ($rowBw !== '') { $rowBits[] = $rowBw; }
                        if ($rowWho !== '') { $rowBits[] = $rowWho; }
                        if ($rowBits): ?>
                        <div class="meta" style="font-weight:700"><?php echo e(implode(' · ', $rowBits)); ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="col-ip ltr" dir="ltr"><a href="http://<?php echo e($r['mgmt_ip']); ?>" target="_blank" rel="noopener"><?php echo e($r['mgmt_ip']); ?></a></td>
                    <td class="col-cpu" data-k="cpu"><span class="dev-mini-ring"><?php
                        $cpuArc = ($cpuNum === null) ? 0 : round(84.8 * ($cpuNum / 100), 1);
                        echo '<svg viewBox="0 0 36 36"><circle cx="18" cy="18" r="13.5" fill="none" stroke="#e2e8f0" stroke-width="3.2"></circle><circle class="dev-arc" cx="18" cy="18" r="13.5" fill="none" stroke="#2563eb" stroke-width="3.2" stroke-linecap="round" stroke-dasharray="' . $cpuArc . ' 84.8" transform="rotate(-90 18 18)"></circle></svg>';
                    ?><b><?php echo e($cpuTxt); ?></b></span></td>
                    <td class="col-ram" data-k="ram"><span class="dev-mini-ring"><?php
                        $ramArc = ($ramNum === null) ? 0 : round(84.8 * ($ramNum / 100), 1);
                        echo '<svg viewBox="0 0 36 36"><circle cx="18" cy="18" r="13.5" fill="none" stroke="#e2e8f0" stroke-width="3.2"></circle><circle class="dev-arc" cx="18" cy="18" r="13.5" fill="none" stroke="#7c3aed" stroke-width="3.2" stroke-linecap="round" stroke-dasharray="' . $ramArc . ' 84.8" transform="rotate(-90 18 18)"></circle></svg>';
                    ?><b><?php echo e($ramTxt); ?></b></span></td>
                    <td class="col-up" data-k="up"><?php echo e($upTxt); ?></td>
                    <td class="col-eth" data-k="eth"><?php echo e($ethSp !== '' ? $ethSp : '—'); ?><?php if ($ethErr !== ''): ?> <span class="dev-eth-bad"><?php echo e($ethErr); ?></span><?php endif; ?></td>
                    <td class="col-clients" data-k="clients"><button type="button" class="dev-clients" data-clients="<?php echo (int) $r['id']; ?>" aria-expanded="true"><span class="dev-tree-caret" aria-hidden="true">▾</span><b><?php echo (int) $cliN; ?></b></button></td>
                </tr>
                <tr class="dev-clients-row" data-for="<?php echo (int) $r['id']; ?>">
                    <td colspan="9"><div class="dev-tree"><div class="dev-client-list" id="devc<?php echo (int) $r['id']; ?>"></div></div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </form>
    <div class="tx-foot" id="txFoot">
        <div class="tx-stamp" id="txStamp"><?php echo e(date('H:i:s Y-m-d')); ?></div>
        <div class="tx-views">
            <button type="button" data-view="stats" class="<?php echo $viewMode === 'stats' ? 'on' : ''; ?>"><?php echo e($isEn ? 'Stats' : 'إحصائيات'); ?></button>
            <button type="button" data-view="list" class="<?php echo $viewMode === 'list' ? 'on' : ''; ?>"><?php echo e($isEn ? 'List view' : 'عرض القوائم'); ?></button>
            <button type="button" data-view="tree" class="<?php echo $viewMode === 'tree' ? 'on' : ''; ?>"><?php echo e($isEn ? 'Tree view' : 'عرض الشجرة'); ?></button>
        </div>
    </div>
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
                <label><?php echo e($isEn ? 'Connected to' : 'جهة الربط'); ?></label>
                <select name="uplink_id">
                    <option value="0" <?php echo empty($formRow['uplink_id']) ? 'selected' : ''; ?>><?php echo e($isEn ? 'Hub / switch' : 'هب / سويج'); ?></option>
                    <?php
                    $uplinkChoices = array();
                    try {
                        $uplinkChoices = devices_list($pdo, array());
                    } catch (Exception $eUp) {
                        $uplinkChoices = array();
                    }
                    foreach ($uplinkChoices as $upRow):
                        $upRole = isset($upRow['device_role']) ? (string) $upRow['device_role'] : '';
                        if ($upRole !== 'link' && $upRole !== 'switch') {
                            continue;
                        }
                        if ((int) $upRow['id'] === (int) $formRow['id']) {
                            continue;
                        }
                        $upLabel = (string) $upRow['name'] . ' · ' . devices_role_label($upRole, $isEn ? 'en' : 'ar');
                    ?>
                        <option value="<?php echo (int) $upRow['id']; ?>" <?php echo ((int) $formRow['uplink_id'] === (int) $upRow['id']) ? 'selected' : ''; ?>><?php echo e($upLabel); ?></option>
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
                <input class="ltr" type="password" name="password" id="devPassword" value="" placeholder="<?php echo e($editRow && !empty($formRow['password']) ? ($isEn ? 'Saved — type only to change' : 'محفوظ — اكتبه بس إذا تبي تغيّره') : ''); ?>" autocomplete="new-password">
                <?php if ($editRow && trim((string) $formRow['username']) !== ''): ?>
                <small class="muted" style="font-weight:800"><?php echo e(($isEn ? 'Saved user: ' : 'اليوزر المحفوظ: ') . $formRow['username']); ?></small>
                <?php endif; ?>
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
      if (typeof closeColsPop === 'function') closeColsPop();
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
  var colsBtn = document.getElementById('devColsBtn');
  var colsPop = document.getElementById('devColsPop');
  function placeColsPop() {
    if (!colsBtn || !colsPop) return;
    var r = colsBtn.getBoundingClientRect();
    var w = colsPop.offsetWidth || 260;
    var left = r.left;
    if (left + w > window.innerWidth - 8) left = window.innerWidth - w - 8;
    if (left < 8) left = 8;
    var top = r.bottom + 6;
    if (top + colsPop.offsetHeight > window.innerHeight - 8) {
      top = Math.max(8, r.top - colsPop.offsetHeight - 6);
    }
    colsPop.style.left = left + 'px';
    colsPop.style.top = top + 'px';
  }
  function closeColsPop() {
    if (!colsPop || !colsBtn) return;
    colsPop.classList.remove('is-open');
    colsBtn.classList.remove('is-open');
    colsBtn.setAttribute('aria-expanded', 'false');
  }
  function openColsPop() {
    if (!colsPop || !colsBtn) return;
    if (opsMenu) opsMenu.classList.remove('is-open');
    if (typeof syncColsMode === 'function') syncColsMode();
    if (colsPop.parentNode !== document.body) document.body.appendChild(colsPop);
    colsPop.classList.add('is-open');
    colsBtn.classList.add('is-open');
    colsBtn.setAttribute('aria-expanded', 'true');
    placeColsPop();
  }
  if (colsBtn && colsPop) {
    colsBtn.addEventListener('click', function (e) {
      e.stopPropagation();
      if (colsPop.classList.contains('is-open')) closeColsPop();
      else openColsPop();
    });
    colsPop.addEventListener('click', function (e) { e.stopPropagation(); });
    document.addEventListener('click', function (e) {
      if (!colsPop.classList.contains('is-open')) return;
      if (colsPop.contains(e.target) || e.target === colsBtn) return;
      closeColsPop();
    });
    window.addEventListener('resize', function () {
      if (colsPop.classList.contains('is-open')) placeColsPop();
    });
    window.addEventListener('scroll', function () {
      if (colsPop.classList.contains('is-open')) placeColsPop();
    }, true);
  }
  var NM_ORDER_KEY = 'nm_col_order_v1';
  var NM_VIS_KEY = 'nm_col_vis_v1';
  var NM_DEFAULT_ORDER = ['name','sig','ccq','lat','up','rate'];
  function loadNmOrder() {
    var saved = [];
    try { saved = JSON.parse(localStorage.getItem(NM_ORDER_KEY) || '[]'); } catch (e) {}
    var seen = {};
    var out = [];
    (saved || []).forEach(function (k) {
      if (NM_DEFAULT_ORDER.indexOf(k) !== -1 && !seen[k]) { seen[k] = 1; out.push(k); }
    });
    NM_DEFAULT_ORDER.forEach(function (k) { if (!seen[k]) out.push(k); });
    return out;
  }
  var nmOrder = loadNmOrder();
  var nmVis = {};
  try { nmVis = JSON.parse(localStorage.getItem(NM_VIS_KEY) || '{}') || {}; } catch (eNm) { nmVis = {}; }
  function nmColClass(k) { return 'c-' + k; }
  function applyNmCols() {
    var tables = document.querySelectorAll('.nm-table');
    for (var t = 0; t < tables.length; t++) {
      var table = tables[t];
      var group = table.querySelector('colgroup');
      var head = table.querySelector('thead tr');
      if (group) {
        nmOrder.forEach(function (k) {
          var col = group.querySelector('.' + nmColClass(k));
          if (col) group.appendChild(col);
        });
      }
      if (head) {
        nmOrder.forEach(function (k) {
          var th = head.querySelector('.' + nmColClass(k));
          if (th) head.appendChild(th);
        });
      }
      var rows = table.querySelectorAll('tbody tr');
      for (var r = 0; r < rows.length; r++) {
        nmOrder.forEach(function (k) {
          var td = rows[r].querySelector('.' + nmColClass(k));
          if (td) rows[r].appendChild(td);
        });
      }
    }
    var css = [];
    nmOrder.forEach(function (k) {
      if (nmVis[k] === false) {
        css.push('.nm-table col.' + nmColClass(k) + ',.nm-table th.' + nmColClass(k) + ',.nm-table td.' + nmColClass(k) + '{display:none!important}');
      }
    });
    var style = document.getElementById('nmColsStyle');
    if (!style) {
      style = document.createElement('style');
      style.id = 'nmColsStyle';
      document.head.appendChild(style);
    }
    style.textContent = css.join('');
    var nmList = document.getElementById('nmColList');
    if (nmList) {
      nmOrder.forEach(function (k) {
        var row = nmList.querySelector('[data-nm-col-row="' + k + '"]');
        if (row) nmList.appendChild(row);
        var box = nmList.querySelector('input[data-nm-col="' + k + '"]');
        if (box) box.checked = nmVis[k] !== false;
      });
    }
  }
  function syncColsMode() {
    if (!colsPop) return;
    var mode = board.getAttribute('data-view') || 'tree';
    colsPop.setAttribute('data-cols', mode === 'list' ? 'list' : 'tree');
    if (mode === 'tree') applyNmCols();
    else applyCols();
  }
  applyNmCols();
  syncColsMode();
  var nmList = document.getElementById('nmColList');
  if (nmList) {
    nmList.addEventListener('change', function (e) {
      var inp = e.target;
      if (!inp || !inp.getAttribute) return;
      var k = inp.getAttribute('data-nm-col');
      if (!k) return;
      nmVis[k] = !!inp.checked;
      try { localStorage.setItem(NM_VIS_KEY, JSON.stringify(nmVis)); } catch (err) {}
      applyNmCols();
    });
    nmList.addEventListener('click', function (e) {
      var b = e.target && e.target.closest ? e.target.closest('.dev-col-shift') : null;
      if (!b) return;
      var row = b.closest('[data-nm-col-row]');
      if (!row) return;
      var k = row.getAttribute('data-nm-col-row');
      var i = nmOrder.indexOf(k);
      var dir = parseInt(b.getAttribute('data-dir'), 10) || 0;
      var j = i + dir;
      if (i < 0 || j < 0 || j >= nmOrder.length) return;
      var tmp = nmOrder[i];
      nmOrder[i] = nmOrder[j];
      nmOrder[j] = tmp;
      try { localStorage.setItem(NM_ORDER_KEY, JSON.stringify(nmOrder)); } catch (err) {}
      applyNmCols();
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
  function fillRing(tr, key, pct, label) {
    var cell = tr.querySelector('[data-k="' + key + '"]');
    if (!cell) return;
    var b = cell.querySelector('b') || cell.querySelector('.dev-clients');
    if (b) b.textContent = label;
    var arc = cell.querySelector('.dev-arc');
    if (!arc) return;
    var p = (pct == null || isNaN(pct)) ? 0 : Math.max(0, Math.min(100, pct));
    arc.setAttribute('stroke-dasharray', (Math.round(84.8 * (p / 100) * 10) / 10) + ' 84.8');
  }
  function fillRow(tr, dev) {
    if (!tr || !dev) return;
    fillRing(tr, 'cpu', dev.cpu, dev.cpu != null ? (dev.cpu + '%') : '—');
    fillRing(tr, 'ram', dev.ram, dev.ram != null ? (dev.ram + '%') : '—');
    var upCell = tr.querySelector('[data-k="up"]');
    if (upCell) upCell.textContent = dev.uptime || '—';
    var eth = tr.querySelector('[data-k="eth"]');
    if (eth) {
      eth.innerHTML = esc(dev.eth_speed || '—') + (dev.eth_error ? (' <span class="dev-eth-bad">' + esc(dev.eth_error) + '</span>') : '');
    }
    var btn = tr.querySelector('.dev-clients b');
    if (btn && dev.clients != null) btn.textContent = dev.clients;
  }
  var tbody = document.getElementById('devicesTbody');
  var isEn = <?php echo $isEn ? 'true' : 'false'; ?>;
  var treeQs = <?php echo json_encode($viewQs); ?>;
  var closeKey = 'devClientsClosed';
  var treeTenant = <?php echo function_exists('current_tenant_id') ? (int) current_tenant_id() : 1; ?>;
  var treeCloseKey = 'devTreeFold_t' + treeTenant;
  function closedMap() {
    try { return JSON.parse(localStorage.getItem(closeKey) || '{}') || {}; } catch (e) { return {}; }
  }
  function saveClosed(map) {
    try { localStorage.setItem(closeKey, JSON.stringify(map)); } catch (e) {}
  }
  function paintClients(id, rows, noiseFloor) {
    var box = document.getElementById('devc' + id);
    if (!box) return;
    if (!rows || !rows.length) {
      box.innerHTML = '<div class="dev-client-row"><span class="grow">ماكو متصلين</span></div>';
      return;
    }
    box.innerHTML = '<div class="dev-client-head"><span>الاسم</span><span>الإشارة</span><span>CCQ</span><span>النويز</span><span>TX/RX</span><span>IP</span><span>ابتايم</span></div>' +
      rows.map(function (c) {
        var who = c.subscriber
          ? ('<a href="sas_user.php?u=' + encodeURIComponent(c.user || '') + '">' + esc(c.subscriber) + '</a>')
          : esc(c.name || c.mac || '—');
        var when = c.online ? '' : (' · ' + esc(c.last_seen || ''));
        var rates = c.rates || ((c.tx_rate || c.rx_rate) ? ((c.tx_rate || '—') + '/' + (c.rx_rate || '—')) : '—');
        return '<div class="dev-client-row' + (c.online ? '' : ' is-off') + '">' +
          '<span class="grow">' + who + when + '</span>' +
          '<small class="ltr">' + esc(c.signal != null ? (c.signal + ' dBm') : '—') + '</small>' +
          '<small class="ltr">' + esc(c.ccq != null ? c.ccq : '—') + '</small>' +
          '<small class="ltr">' + esc(noiseFloor != null ? (noiseFloor + ' dBm') : '—') + '</small>' +
          '<small class="ltr">' + esc(rates) + '</small>' +
          '<small class="ltr">' + esc(c.ip || '—') + '</small>' +
          '<small>' + esc(c.uptime || '—') + '</small></div>';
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
        var noise = (data.noise_dbm != null) ? data.noise_dbm : (data.device && data.device.noise_dbm != null ? data.device.noise_dbm : null);
        paintClients(id, data.clients || [], noise);
      })
      .catch(function () {});
  }
  function setOpen(id, on) {
    var row = document.querySelector('tr.dev-clients-row[data-for="' + id + '"]');
    var dev = document.querySelector('tr.dev-row[data-id="' + id + '"]');
    var btn = dev ? dev.querySelector('.dev-clients') : null;
    if (!row) return;
    row.hidden = !on;
    if (dev) dev.classList.toggle('is-folded', !on);
    if (btn) btn.setAttribute('aria-expanded', on ? 'true' : 'false');
    var map = closedMap();
    if (on) { delete map[id]; loadClients(id, false); }
    else map[id] = 1;
    saveClosed(map);
  }
  function currentView() {
    return board.getAttribute('data-view') || 'tree';
  }
  var listReady = false;
  function initListTrees() {
    if (!tbody || listReady) return;
    listReady = true;
    var closed = closedMap();
    var allRows = document.querySelectorAll('tr.dev-clients-row');
    for (var ri = 0; ri < allRows.length; ri++) {
      var rid = allRows[ri].getAttribute('data-for');
      setOpen(rid, !closed[rid]);
    }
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
      if (document.hidden || currentView() !== 'list') return;
      var rows = document.querySelectorAll('tr.dev-clients-row');
      for (var i = 0; i < rows.length; i++) {
        if (!rows[i].hidden) loadClients(rows[i].getAttribute('data-for'), false);
      }
    }, 2000);
  }
  function fmtNum(n) {
    n = parseInt(n, 10) || 0;
    return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  }
  var treeKids = {};
  var treeMoreOpen = {};
  function bootTree() {
    var el = document.getElementById('txBoot');
    if (!el) return;
    try {
      var data = JSON.parse(el.textContent || '{}');
      rememberKids(data.devices || []);
    } catch (e) {}
  }
  function rememberKids(devs) {
    for (var i = 0; i < devs.length; i++) {
      treeKids[String(devs[i].id)] = devs[i].clients || [];
    }
  }
  function iconSvg(type, role, img) {
    var key = img || ((type === 'mimosa' || role === 'link') ? 'mimosa' : (type === 'mikrotik' ? 'mikrotik' : 'sector'));
    return '<img class="tx-devimg" src="dev_img.php?k=' + key + '&v=1" alt="" width="42" height="42" loading="lazy" decoding="async">';
  }
  function pillInfo(dev) {
    var dead = dev.status === 'offline' || dev.login_ok === 0;
    if (dead || dev.status === 'offline') return { cls: 'tx-pill is-off', txt: isEn ? 'Offline' : 'طافي', dead: true };
    if (dev.status === 'timeout') return { cls: 'tx-pill is-warn', txt: isEn ? 'Timeout' : 'تايم أوت', dead: false };
    return { cls: 'tx-pill', txt: isEn ? 'Online now' : 'متصل الآن', dead: false };
  }
  function treeClosedMap() {
    try { return JSON.parse(localStorage.getItem(treeCloseKey) || '{}') || {}; } catch (e) { return {}; }
  }
  function saveTreeClosed(map) {
    try { localStorage.setItem(treeCloseKey, JSON.stringify(map)); } catch (e) {}
  }
  var nmSelected = 0;
  var nmHist = {};
  var nmTree = { devices: [], total: 0 };
  function sigTone(n) {
    if (n == null || n === '') return '';
    n = parseFloat(n);
    if (isNaN(n)) return '';
    if (n >= -60) return 'nm-sig-ok';
    if (n >= -72) return 'nm-sig-mid';
    return 'nm-sig-bad';
  }
  function rateNum(txt) {
    var m = String(txt || '').match(/(\d+(?:\.\d+)?)/);
    return m ? parseFloat(m[1]) : 0;
  }
  function sparkHtml(id, n) {
    var key = String(id);
    if (!nmHist[key]) nmHist[key] = [];
    nmHist[key].push(parseInt(n, 10) || 0);
    if (nmHist[key].length > 12) nmHist[key].shift();
    var max = 1;
    for (var i = 0; i < nmHist[key].length; i++) if (nmHist[key][i] > max) max = nmHist[key][i];
    var html = '<div class="nm-spark" aria-hidden="true">';
    for (var j = 0; j < nmHist[key].length; j++) {
      var h = Math.max(8, Math.round((nmHist[key][j] / max) * 28));
      html += '<i style="height:' + h + 'px"></i>';
    }
    return html + '</div>';
  }
  function compactRow(c) {
    var latTone = c.latency_tone ? (' tx-lat-' + c.latency_tone) : '';
    var name = esc(c.name || '—');
    var who = c.user ? ('<a href="sas_user.php?u=' + encodeURIComponent(c.user) + '">' + name + '</a>') : name;
    return '<tr>' +
      '<td class="nm-namecell c-name" title="' + name + '">' + who + '</td>' +
      '<td class="ltr c-sig">' + esc(c.signal || '—') + '</td>' +
      '<td class="ltr c-ccq">' + esc(c.ccq || '—') + '</td>' +
      '<td class="ltr c-lat' + latTone + '">' + esc(c.latency || '—') + '</td>' +
      '<td class="ltr c-up">' + esc(c.uptime || '—') + '</td>' +
      '<td class="ltr c-rate">' + esc(c.rates || '—') + '</td>' +
      '</tr>';
  }
  function clientsTable(kids) {
    var html = '<table class="nm-table"><colgroup>' +
      '<col class="c-name"><col class="c-sig"><col class="c-ccq"><col class="c-lat"><col class="c-up"><col class="c-rate">' +
      '</colgroup><thead><tr>' +
      '<th class="c-name">' + (isEn ? 'Name' : 'الاسم') + '</th>' +
      '<th class="c-sig">dBm</th><th class="c-ccq">CCQ</th><th class="c-lat">ms</th>' +
      '<th class="c-up">' + (isEn ? 'Up' : 'وقت') + '</th>' +
      '<th class="c-rate">' + (isEn ? 'Rate' : 'ريت') + '</th>' +
      '</tr></thead><tbody>';
    for (var i = 0; i < kids.length; i++) html += compactRow(kids[i]);
    return html + '</tbody></table>';
  }
  function nodeIsOpen(id) {
    var map = treeClosedMap();
    return !!map[String(id)];
  }
  function TransmitterCard(d, tone) {
    var pill = pillInfo(d);
    var kids = d.clients || [];
    var open = nodeIsOpen(d.id);
    var toneN = (parseInt(tone, 10) || 0) % 6;
    var html = '<article class="nm-node tone-' + toneN + (open ? '' : ' is-folded') + (pill.dead ? ' is-dead' : '') + '" data-id="' + d.id + '">';
    html += '<div class="nm-node-h">';
    html += '<button type="button" class="nm-fold" data-fold="' + d.id + '" aria-expanded="' + (open ? 'true' : 'false') + '" title="' + (isEn ? 'Fold' : 'طي وفتح') + '">▾</button>';
    html += '<div><b><i class="nm-dot' + (pill.dead ? ' is-off' : '') + '"></i><span class="nm-name">' + esc(d.name) + '</span>';
    if (d.ip) html += '<a class="nm-ip" href="' + esc(d.ip_url || ('http://' + d.ip + '/')) + '" target="_blank" rel="noopener">' + esc(d.ip) + '</a>';
    html += '</b>';
    html += '<small>' + esc(d.site || (isEn ? 'Transmitter' : 'مرسلة')) + ' · ' + pill.txt + '</small></div>';
    html += '<div class="nm-head-stats">';
    html += '<span><small>' + (isEn ? 'Uptime' : 'أبتايم') + '</small><b>' + esc(d.uptime || '—') + '</b></span>';
    html += '<span><small>' + (isEn ? 'Rate' : 'ريت') + '</small><b>' + esc(d.rates || '—') + '</b></span>';
    html += '<span><small>CCQ</small><b>' + esc(d.ccq || '—') + '</b></span>';
    html += '<span><small>' + (isEn ? 'Users' : 'مشترك') + '</small><b>' + fmtNum(d.clients_n) + '</b></span>';
    html += '</div></div>';
    html += '<div class="nm-kids">';
    if (!kids.length) html += '<div class="nm-empty">' + (isEn ? 'No clients' : 'ماكو متصلين') + '</div>';
    else html += clientsTable(kids);
    html += '</div>';
    return html + '</article>';
  }
  function sortedKids(kids) {
    var qEl = document.getElementById('nmInspectSearch');
    var sortEl = document.getElementById('nmSort');
    var q = qEl ? String(qEl.value || '').trim().toLowerCase() : '';
    var sort = sortEl ? sortEl.value : 'name';
    var out = [];
    for (var i = 0; i < kids.length; i++) {
      var c = kids[i];
      var hay = String((c.name || '') + ' ' + (c.user || '') + ' ' + (c.mac || '')).toLowerCase();
      if (!q || hay.indexOf(q) !== -1) out.push(c);
    }
    out.sort(function (a, b) {
      if (sort === 'signal') return (parseFloat(a.signal_n) || -999) - (parseFloat(b.signal_n) || -999);
      if (sort === 'ccq') return (parseFloat(b.ccq) || 0) - (parseFloat(a.ccq) || 0);
      if (sort === 'latency') return (parseFloat(a.latency) || 999) - (parseFloat(b.latency) || 999);
      return String(a.name || '').localeCompare(String(b.name || ''), 'ar');
    });
    return out;
  }
  function SubscriberInspector(dev) {
    var body = document.getElementById('nmInspectBody');
    if (!body) return;
    if (!dev) {
      body.innerHTML = '<div class="nm-empty">' + (isEn ? 'Select a transmitter' : 'اختر مرسلة') + '</div>';
      return;
    }
    var kids = sortedKids(dev.clients || []);
    if (!kids.length) {
      body.innerHTML = '<div class="nm-empty">' + (isEn ? 'No matching subscribers' : 'ماكو مشترك مطابق') + '</div>';
      return;
    }
    var html = '';
    for (var i = 0; i < kids.length; i++) {
      var c = kids[i];
      var tone = sigTone(c.signal_n);
      var latTone = c.latency_tone ? (' tx-lat-' + c.latency_tone) : '';
      html += '<div class="nm-sub"><div class="nm-sub-top"><b>' + esc(c.name || '—') + '</b><span class="nm-live">' + (isEn ? 'Online now' : 'متصل الآن') + '</span></div>';
      html += '<div class="nm-gauges"><div class="nm-gauge ' + tone + '"><strong>' + esc(c.signal || '—') + '</strong><small>dBm</small></div>';
      html += '<div class="nm-gauge"><strong>' + esc(c.ccq || '—') + '</strong><small>CCQ</small></div>';
      html += '<div class="nm-gauge"><strong class="' + latTone + '">' + esc(c.latency || '—') + '</strong><small>' + (isEn ? 'Latency' : 'لاتنسي') + '</small></div></div>';
      html += '<div class="nm-tele"><span>' + esc(c.uptime || '—') + '</span><span>' + esc(c.rates || '—') + '</span></div>';
      html += '<div class="nm-actions">';
      if (c.ip) html += '<button type="button" data-ping="' + esc(c.ip) + '">Ping</button>';
      if (c.user) html += '<a href="sas_user.php?u=' + encodeURIComponent(c.user) + '">' + (isEn ? 'Subscriber' : 'المشترك') + '</a>';
      html += '<a href="devices.php?id=' + dev.id + '">' + (isEn ? 'Radio' : 'المرسلة') + '</a>';
      if (c.mac) html += '<button type="button" data-copy="' + esc(c.mac) + '">' + (isEn ? 'Copy MAC' : 'نسخ MAC') + '</button>';
      html += '</div></div>';
    }
    body.innerHTML = html;
  }
  function selectedDev() {
    var devs = nmTree.devices || [];
    for (var i = 0; i < devs.length; i++) if (String(devs[i].id) === String(nmSelected)) return devs[i];
    return devs.length ? devs[0] : null;
  }
  function paintKids(id) {
    if (String(id) === String(nmSelected)) SubscriberInspector(selectedDev());
  }
  function updateKpis(data) {
    var totalEl = document.getElementById('txTotal');
    var txEl = document.getElementById('nmTxCount');
    var thruEl = document.getElementById('nmThru');
    var devs = data.devices || [];
    if (totalEl) totalEl.textContent = fmtNum(data.total || 0);
    if (txEl) txEl.textContent = fmtNum(devs.length);
    var sum = 0;
    for (var i = 0; i < devs.length; i++) {
      var kids = devs[i].clients || [];
      for (var k = 0; k < kids.length; k++) sum += rateNum(kids[k].rates);
    }
    if (thruEl) thruEl.textContent = sum >= 1000 ? ((sum / 1000).toFixed(1) + ' Gbps') : (Math.round(sum) + ' Mbps');
  }
  function applyTreeClosed() {
    var map = treeClosedMap();
    var cols = document.querySelectorAll('.tx-col');
    var anyOpen = false;
    for (var i = 0; i < cols.length; i++) {
      var id = cols[i].getAttribute('data-id');
      var on = !map[id];
      cols[i].classList.toggle('is-folded', !on);
      var card = cols[i].querySelector('.tx-card');
      if (card) card.setAttribute('aria-expanded', on ? 'true' : 'false');
      if (on) anyOpen = true;
    }
    var root = document.getElementById('txRoot');
    if (root) root.setAttribute('aria-expanded', anyOpen ? 'true' : 'false');
  }
  function setTreeFold(id, on) {
    var col = document.querySelector('.tx-col[data-id="' + id + '"]');
    if (!col) return;
    col.classList.toggle('is-folded', !on);
    var card = col.querySelector('.tx-card');
    if (card) card.setAttribute('aria-expanded', on ? 'true' : 'false');
    var map = treeClosedMap();
    if (on) delete map[id];
    else map[id] = 1;
    saveTreeClosed(map);
    applyTreeClosed();
    drawTreeLines();
  }
  function drawTreeLines() {
    var stage = document.getElementById('txStage');
    var svg = document.getElementById('txLines');
    var root = document.getElementById('txRoot');
    var grid = document.getElementById('txGrid');
    if (!stage || !svg || !root || !grid || currentView() !== 'tree') return;
    var cards = grid.querySelectorAll('.tx-card');
    var sw = stage.clientWidth;
    var sh = Math.max(stage.scrollHeight, stage.clientHeight);
    svg.setAttribute('width', sw);
    svg.setAttribute('height', sh);
    svg.setAttribute('viewBox', '0 0 ' + sw + ' ' + sh);
    if (!cards.length) {
      svg.innerHTML = '';
      return;
    }
    var sr = stage.getBoundingClientRect();
    function box(el) {
      var r = el.getBoundingClientRect();
      return {
        x: r.left + (r.width / 2) - sr.left + stage.scrollLeft,
        top: r.top - sr.top + stage.scrollTop,
        bottom: r.bottom - sr.top + stage.scrollTop
      };
    }
    var rootBox = box(root);
    var rows = [];
    for (var i = 0; i < cards.length; i++) {
      var col = cards[i].parentNode;
      var p = box(cards[i]);
      var colBox = box(col);
      p.bottom = colBox.bottom;
      var placed = false;
      for (var r = 0; r < rows.length; r++) {
        if (Math.abs(rows[r][0].top - p.top) < 12) {
          rows[r].push(p);
          placed = true;
          break;
        }
      }
      if (!placed) rows.push([p]);
    }
    var d = '';
    var prevX = rootBox.x;
    var prevY = rootBox.bottom;
    for (var ri = 0; ri < rows.length; ri++) {
      rows[ri].sort(function (a, b) { return a.x - b.x; });
      var cardTop = rows[ri][0].top;
      var busY = cardTop - 14;
      if (busY <= prevY + 4) busY = prevY + Math.max(6, (cardTop - prevY) / 2);
      if (busY >= cardTop - 2) busY = cardTop - 4;
      d += 'M' + prevX.toFixed(1) + ' ' + prevY.toFixed(1) + ' V' + busY.toFixed(1) + ' ';
      var minX = rows[ri][0].x;
      var maxX = rows[ri][rows[ri].length - 1].x;
      var rowBottom = rows[ri][0].bottom;
      if (rows[ri].length > 1) d += 'M' + minX.toFixed(1) + ' ' + busY.toFixed(1) + ' H' + maxX.toFixed(1) + ' ';
      for (var c = 0; c < rows[ri].length; c++) {
        d += 'M' + rows[ri][c].x.toFixed(1) + ' ' + busY.toFixed(1) + ' V' + rows[ri][c].top.toFixed(1) + ' ';
        if (rows[ri][c].bottom > rowBottom) rowBottom = rows[ri][c].bottom;
      }
      prevX = (minX + maxX) / 2;
      prevY = rowBottom + 8;
    }
    svg.innerHTML = '<path d="' + d + '" fill="none" stroke="#3b82f6" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/>';
  }
  function paintTree(data) {
    var grid = document.getElementById('txGrid');
    if (!grid || !data) return;
    nmTree = data;
    var devs = data.devices || [];
    rememberKids(devs);
    updateKpis(data);
    var statsEl = document.getElementById('txStatsOnline');
    if (statsEl) statsEl.textContent = fmtNum(data.total || 0);
    if (!devs.length) {
      grid.innerHTML = '<div class="nm-empty">' + (isEn ? 'No radios yet' : 'ماكو مرسلات بعد') + '</div>';
      return;
    }
    var byId = {};
    for (var bi = 0; bi < devs.length; bi++) byId[String(devs[bi].id)] = devs[bi];
    var groups = { hub: [] };
    var linkOrder = [];
    for (var gi = 0; gi < devs.length; gi++) {
      var dev = devs[gi];
      var up = parseInt(dev.uplink_id, 10) || 0;
      if (up > 0 && byId[String(up)]) {
        if (!groups[String(up)]) {
          groups[String(up)] = [];
          linkOrder.push(String(up));
        }
        groups[String(up)].push(dev);
      } else if (dev.role === 'link' || dev.role === 'switch') {
        if (!groups[String(dev.id)]) {
          groups[String(dev.id)] = [];
          linkOrder.push(String(dev.id));
        }
      } else {
        groups.hub.push(dev);
      }
    }
    var html = '';
    var topo = data.topo || {};
    var topoKind = topo.kind || 'switch';
    var topoLabel = topo.label || (isEn ? 'Switch' : 'سويج');
    if (topoKind === 'gateway') topoLabel = isEn ? 'Gateway' : 'كيتوي';
    else if (topoKind === 'hub') topoLabel = isEn ? 'Hub' : 'هب';
    else if (topoKind === 'switch') topoLabel = isEn ? 'Switch' : 'سويج';
    if (groups.hub.length || topoKind !== 'link') {
      html += '<section class="nm-hub"><svg class="nm-wires" aria-hidden="true"></svg>';
      html += '<button type="button" class="nm-hub-core" id="nmHubBtn" title="' + esc(topoLabel + (isEn ? ' · click to change connection' : ' · اضغط لتغيير الربط')) + '" aria-label="' + esc(topoLabel) + '"><img src="dev_img.php?k=switch&v=4" alt="' + esc(topoLabel) + '" width="168" height="95"></button>';
      html += '<div class="nm-cables nm-grid">';
      for (var hi = 0; hi < groups.hub.length; hi++) html += TransmitterCard(groups.hub[hi], hi);
      html += '</div></section>';
    }
    for (var li = 0; li < linkOrder.length; li++) {
      var linkDev = byId[linkOrder[li]];
      var kidsDev = groups[linkOrder[li]] || [];
      html += '<section class="nm-linkgroup"><svg class="nm-wires" aria-hidden="true"></svg><button type="button" class="nm-link-core" data-link="' + (linkDev ? linkDev.id : 0) + '">' + esc(linkDev ? linkDev.name : (isEn ? 'Link' : 'لنك'));
      if (linkDev && linkDev.ip) html += ' <a class="nm-ip" href="' + esc(linkDev.ip_url || ('http://' + linkDev.ip + '/')) + '" target="_blank" rel="noopener">' + esc(linkDev.ip) + '</a>';
      html += '<small>' + (isEn ? 'Click to change connection' : 'اضغط لتغيير الربط') + '</small></button>';
      if (linkDev) html += TransmitterCard(linkDev, li);
      html += '<div class="nm-cables nm-grid">';
      for (var ci = 0; ci < kidsDev.length; ci++) {
        if (linkDev && String(kidsDev[ci].id) === String(linkDev.id)) continue;
        html += TransmitterCard(kidsDev[ci], ci + 1);
      }
      html += '</div></section>';
    }
    grid.innerHTML = html;
    var hubImg = grid.querySelector('.nm-hub-core img');
    if (hubImg && !hubImg.complete) hubImg.addEventListener('load', drawTopoLines);
    if (typeof applyNmCols === 'function') applyNmCols();
    applyLiveSearch();
    drawTopoLines();
  }
  function drawTopoLines() {
    var sections = document.querySelectorAll('.nm-hub, .nm-linkgroup');
    for (var s = 0; s < sections.length; s++) {
      var sec = sections[s];
      var svg = sec.querySelector('.nm-wires');
      var root = sec.querySelector('.nm-hub-core, .nm-link-core');
      if (!svg || !root) continue;
      var sr = sec.getBoundingClientRect();
      svg.setAttribute('viewBox', '0 0 ' + sec.clientWidth + ' ' + sec.clientHeight);
      svg.setAttribute('width', sec.clientWidth);
      svg.setAttribute('height', sec.clientHeight);
      var rr = root.getBoundingClientRect();
      var x1 = (rr.left + rr.width / 2) - sr.left;
      var y1 = rr.bottom - sr.top;
      var nodes = sec.querySelectorAll('.nm-cables .nm-node');
      var d = '';
      var busY = y1 + 16;
      if (nodes.length) {
        var minX = x1;
        var maxX = x1;
        for (var i = 0; i < nodes.length; i++) {
          if (nodes[i].hidden) continue;
          var nr = nodes[i].getBoundingClientRect();
          var x = (nr.left + nr.width / 2) - sr.left;
          if (x < minX) minX = x;
          if (x > maxX) maxX = x;
        }
        d += 'M' + x1.toFixed(1) + ' ' + y1.toFixed(1) + ' V' + busY.toFixed(1) + ' ';
        d += 'M' + minX.toFixed(1) + ' ' + busY.toFixed(1) + ' H' + maxX.toFixed(1) + ' ';
        for (var j = 0; j < nodes.length; j++) {
          if (nodes[j].hidden) continue;
          var cr = nodes[j].getBoundingClientRect();
          var cx = (cr.left + cr.width / 2) - sr.left;
          var cy = cr.top - sr.top;
          d += 'M' + cx.toFixed(1) + ' ' + busY.toFixed(1) + ' V' + cy.toFixed(1) + ' ';
        }
      }
      svg.innerHTML = '<path d="' + d + '" fill="none" stroke="#2563eb" stroke-width="2.4" stroke-linecap="round"/>';
    }
  }
  var treeBusy = false;
  function loadTree(live) {
    if (currentView() !== 'tree' && currentView() !== 'stats') return;
    if (treeBusy) return;
    treeBusy = true;
    fetch('devices.php?ajax=tree' + treeQs + '&poll=' + (live ? '1' : '0') + '&_=' + Date.now(), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        treeBusy = false;
        if (!data || !data.ok) return;
        if (currentView() === 'tree') paintTree(data);
        else {
          var statsEl = document.getElementById('txStatsOnline');
          if (statsEl) statsEl.textContent = fmtNum(data.total || 0);
          var stamp = document.getElementById('txStamp');
          if (stamp && data.updated) stamp.textContent = data.updated;
        }
      })
      .catch(function () { treeBusy = false; });
  }
  function pollTreeThenReload() {
    var cols = document.querySelectorAll('.nm-node');
    var ids = [];
    for (var i = 0; i < cols.length; i++) ids.push(cols[i].getAttribute('data-id'));
    var n = 0;
    if (txRefreshBar) txRefreshBar.disabled = true;
    function next() {
      if (n >= ids.length) {
        loadTree();
        if (txRefreshBar) txRefreshBar.disabled = false;
        return;
      }
      var id = ids[n++];
      fetch('devices.php?ajax=clients&id=' + encodeURIComponent(id) + '&poll=1&force=1&_=' + Date.now(), { credentials: 'same-origin' })
        .then(function () { next(); })
        .catch(function () { next(); });
    }
    next();
  }
  function setView(mode) {
    if (mode !== 'list' && mode !== 'stats') mode = 'tree';
    board.setAttribute('data-view', mode);
    var btns = document.querySelectorAll('.tx-views button');
    for (var i = 0; i < btns.length; i++) {
      if (btns[i].getAttribute('data-view') === mode) btns[i].classList.add('on');
      else btns[i].classList.remove('on');
    }
    var title = document.getElementById('devBoardTitle');
    if (title) {
      var small = title.querySelector('small');
      var label = mode === 'tree' ? (isEn ? 'Connected on radios' : 'المتصلين على المرسلات') : (isEn ? 'Radios' : 'المرسلات');
      title.innerHTML = label + (small ? (' <small>' + small.textContent + '</small>') : '');
    }
    var hid = document.getElementById('devSearchView');
    if (hid) hid.value = mode;
    try {
      var u = new URL(window.location.href);
      u.searchParams.set('view', mode);
      history.replaceState(null, '', u.pathname + u.search);
    } catch (e) {}
    if (typeof closeColsPop === 'function') closeColsPop();
    if (typeof syncColsMode === 'function') syncColsMode();
    if (mode === 'list') initListTrees();
    if (mode === 'tree') {
      applyTreeClosed();
      if (typeof applyNmCols === 'function') applyNmCols();
      drawTreeLines();
      loadTree();
    }
  }
  var viewBtns = document.querySelectorAll('.tx-views button');
  for (var vb = 0; vb < viewBtns.length; vb++) {
    viewBtns[vb].addEventListener('click', function () {
      setView(this.getAttribute('data-view'));
    });
  }
  function setNodeOpen(id, open) {
    var map = treeClosedMap();
    if (open) map[String(id)] = 1;
    else delete map[String(id)];
    saveTreeClosed(map);
    var node = document.querySelector('.nm-node[data-id="' + id + '"]');
    if (!node) return;
    node.classList.toggle('is-folded', !open);
    var btn = node.querySelector('.nm-fold');
    if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    drawTopoLines();
  }
  function setAllNodes(open) {
    var map = {};
    var nodes = document.querySelectorAll('.nm-node');
    for (var i = 0; i < nodes.length; i++) {
      var id = nodes[i].getAttribute('data-id');
      if (open) map[String(id)] = 1;
      nodes[i].classList.toggle('is-folded', !open);
      var btn = nodes[i].querySelector('.nm-fold');
      if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    saveTreeClosed(map);
    drawTopoLines();
  }
  var txGrid = document.getElementById('txGrid');
  if (txGrid) {
    txGrid.addEventListener('click', function (e) {
      if (e.target && e.target.closest && e.target.closest('a')) return;
      var btn = e.target && e.target.closest ? e.target.closest('.nm-fold') : null;
      var head = e.target && e.target.closest ? e.target.closest('.nm-node-h') : null;
      if (!btn && !head) return;
      var node = (btn || head).closest('.nm-node');
      if (!node) return;
      var id = node.getAttribute('data-id');
      setNodeOpen(id, node.classList.contains('is-folded'));
    });
  }
  function openTopoPop(kind, linkId) {
    var pop = document.getElementById('nmTopoPop');
    var kindEl = document.getElementById('nmTopoKind');
    var linkEl = document.getElementById('nmTopoLink');
    if (!pop) return;
    if (kindEl && kind) kindEl.value = kind;
    if (linkEl && linkId) linkEl.value = String(linkId);
    if (pop.parentNode !== document.body) document.body.appendChild(pop);
    pop.hidden = false;
  }
  var txGridTopo = document.getElementById('txGrid');
  if (txGridTopo) {
    txGridTopo.addEventListener('click', function (e) {
      var hub = e.target && e.target.closest ? e.target.closest('.nm-hub-core, .nm-link-core') : null;
      if (!hub) return;
      if (e.target && e.target.closest && e.target.closest('a')) return;
      var topo = (nmTree && nmTree.topo) ? nmTree.topo : {};
      openTopoPop(topo.kind || 'switch', topo.link_id || 0);
    });
  }
  var nmTopoClose = document.getElementById('nmTopoClose');
  var nmTopoPop = document.getElementById('nmTopoPop');
  if (nmTopoClose && nmTopoPop) nmTopoClose.addEventListener('click', function () { nmTopoPop.hidden = true; });
  if (nmTopoPop) nmTopoPop.addEventListener('click', function (e) { if (e.target === nmTopoPop) nmTopoPop.hidden = true; });
  var nmOpenAll = document.getElementById('nmOpenAll');
  var nmFoldAll = document.getElementById('nmFoldAll');
  if (nmOpenAll) nmOpenAll.addEventListener('click', function () { setAllNodes(true); });
  if (nmFoldAll) nmFoldAll.addEventListener('click', function () { setAllNodes(false); });
  var txRoot = document.getElementById('txRoot');
  if (txRoot) {
    txRoot.addEventListener('click', function () {
      var cols = document.querySelectorAll('.tx-col');
      var anyOpen = false;
      for (var i = 0; i < cols.length; i++) if (!cols[i].classList.contains('is-folded')) anyOpen = true;
      for (var j = 0; j < cols.length; j++) setTreeFold(cols[j].getAttribute('data-id'), !anyOpen);
    });
  }
  function applyLiveSearch() {
    var box = document.getElementById('txSearch');
    var q = box ? String(box.value || '').trim().toLowerCase() : '';
    var cols = document.querySelectorAll('#txGrid .nm-node');
    for (var i = 0; i < cols.length; i++) {
      var txt = String(cols[i].innerText || '').toLowerCase();
      cols[i].hidden = !!(q && txt.indexOf(q) === -1);
    }
    var rows = document.querySelectorAll('#devGrid tr.dev-row');
    for (var r = 0; r < rows.length; r++) {
      var rowTxt = String(rows[r].innerText || '').toLowerCase();
      var hide = !!(q && rowTxt.indexOf(q) === -1);
      rows[r].hidden = hide;
      var extra = document.querySelector('tr.dev-clients-row[data-for="' + rows[r].getAttribute('data-id') + '"]');
      if (extra && hide) extra.hidden = true;
    }
  }
  var txSearch = document.getElementById('txSearch');
  if (txSearch) {
    txSearch.addEventListener('input', applyLiveSearch);
  }
  var txRefresh = document.getElementById('txRefresh');
  if (txRefresh) txRefresh.addEventListener('click', function () { pollTreeThenReload(); });
  var txRefreshBar = document.getElementById('txRefreshBar');
  if (txRefreshBar) txRefreshBar.addEventListener('click', function () { pollTreeThenReload(); });
  var txStage = document.getElementById('txStage');
  if (txStage) txStage.addEventListener('scroll', drawTreeLines);
  window.addEventListener('resize', function () { drawTreeLines(); drawTopoLines(); });
  bootTree();
  applyTreeClosed();
  if (currentView() === 'list') initListTrees();
  if (currentView() === 'tree') {
    var bootEl = document.getElementById('txBoot');
    if (bootEl) {
      try { paintTree(JSON.parse(bootEl.textContent || '{}')); } catch (eBoot) {}
    }
    if (typeof applyNmCols === 'function') applyNmCols();
    drawTreeLines();
    loadTree(false);
    setTimeout(drawTreeLines, 80);
  }
  applyLiveSearch();
  setInterval(function () {
    if (document.hidden) return;
    if (currentView() === 'tree' || currentView() === 'stats') loadTree(false);
  }, 3000);
  setInterval(function () {
    if (document.hidden) return;
    if (currentView() === 'tree' || currentView() === 'stats') loadTree(true);
  }, 15000);
})();
</script>
<?php render_footer(); ?>
