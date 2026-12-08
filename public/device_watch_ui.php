<?php

require_once __DIR__ . '/../includes/device_watch.php';

device_watch_ensure($pdo);
$tid = device_watch_tid();
$uid = device_watch_uid();
$kinds = device_watch_kinds();
$perAllowed = array(15, 50, 100);
$perRaw = isset($_GET['per_page']) ? (string) $_GET['per_page'] : '15';
$showAll = ($perRaw === 'all');
if ($showAll) {
    $perPage = 100000;
} else {
    $perNum = (int) $perRaw;
    if (!in_array($perNum, $perAllowed, true)) {
        $perNum = 15;
    }
    $perPage = $perNum;
    $perRaw = (string) $perNum;
}
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
$q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;

$watchHeads = array('اسم الجهاز', 'السايت', 'الآيبي', 'النوع', 'مراقبة');
if (isset($_GET['export']) && (string) $_GET['export'] === 'template') {
    export_excel_html('watch-template', $watchHeads, array());
}
if (isset($_GET['export']) && (string) $_GET['export'] === 'excel') {
    $stEx = $pdo->prepare('SELECT name, site, ip, kind, enabled FROM device_watch WHERE tenant_id = :t AND user_id = :u ORDER BY (site = "") ASC, site ASC, name ASC');
    $stEx->execute(array(':t' => $tid, ':u' => $uid));
    $outEx = array();
    foreach ($stEx->fetchAll(PDO::FETCH_ASSOC) as $ex) {
        $outEx[] = array(
            $ex['name'],
            $ex['site'],
            $ex['ip'],
            device_watch_kind_label($ex['kind']),
            !empty($ex['enabled']) ? '1' : '0',
        );
    }
    export_excel_html('watch-devices', $watchHeads, $outEx);
}

if (isset($_GET['ajax']) && (string) $_GET['ajax'] === 'check_phone') {
    header('Content-Type: application/json; charset=utf-8');
    $phoneChk = isset($_GET['phone']) ? (string) $_GET['phone'] : '';
    $waChk = function_exists('whatsapp_check_number')
        ? whatsapp_check_number(isset($config['whatsapp']) ? $config['whatsapp'] : array(), $phoneChk)
        : array('success' => false, 'exists' => false);
    echo json_encode(array(
        'ok' => !empty($waChk['success']),
        'exists' => !empty($waChk['exists']),
    ));
    exit;
}
if (isset($_GET['ajax']) && (string) $_GET['ajax'] === 'groups') {
    header('Content-Type: application/json; charset=utf-8');
    $session = device_watch_session_for($pdo, $uid);
    echo json_encode(array('ok' => true, 'groups' => device_watch_groups($config, $session, true)));
    exit;
}
if (isset($_GET['ajax']) && (string) $_GET['ajax'] === 'tick') {
    header('Content-Type: application/json; charset=utf-8');
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $ids = array();
    if (!empty($_GET['ids'])) {
        foreach (explode(',', (string) $_GET['ids']) as $one) {
            $ids[] = (int) $one;
        }
    }
    $own = array();
    if ($ids) {
        $ph = array();
        $bind = array(':t' => $tid, ':u' => $uid);
        foreach ($ids as $i => $id) {
            if ($id <= 0) {
                continue;
            }
            $ph[] = ':i' . $i;
            $bind[':i' . $i] = $id;
        }
        if ($ph) {
            $st = $pdo->prepare('SELECT id FROM device_watch WHERE tenant_id = :t AND user_id = :u AND id IN (' . implode(',', $ph) . ')');
            $st->execute($bind);
            $own = $st->fetchAll(PDO::FETCH_COLUMN);
        }
    }
    $forceTick = isset($_GET['force']) && (string) $_GET['force'] === '1';
    echo json_encode(array(
        'ok' => true,
        'rows' => device_watch_tick_ids($pdo, $config, $own, $forceTick, $forceTick ? 60 : 40),
    ));
    exit;
}
if (isset($_GET['ajax']) && (string) $_GET['ajax'] === 'live') {
    header('Content-Type: application/json; charset=utf-8');
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $ids = array();
    if (!empty($_GET['ids'])) {
        foreach (explode(',', (string) $_GET['ids']) as $one) {
            $one = (int) $one;
            if ($one > 0) {
                $ids[$one] = $one;
            }
        }
    }
    $views = array();
    if ($ids) {
        $st = $pdo->prepare(
            'SELECT id, last_up, pending_up, up_at FROM device_watch WHERE tenant_id = :t AND user_id = :u AND id IN (' . implode(',', $ids) . ')'
        );
        $st->execute(array(':t' => $tid, ':u' => $uid));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $views[] = device_watch_tick_view($row);
        }
    }
    echo json_encode(array('ok' => true, 'rows' => $views));
    exit;
}
if (isset($_GET['ajax']) && (string) $_GET['ajax'] === 'log') {
    header('Content-Type: application/json; charset=utf-8');
    $logId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    $st = $pdo->prepare('SELECT * FROM device_watch WHERE id = :id AND tenant_id = :t AND user_id = :u LIMIT 1');
    $st->execute(array(':id' => $logId, ':t' => $tid, ':u' => $uid));
    $logRow = $st->fetch(PDO::FETCH_ASSOC);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if (!$logRow) {
        echo json_encode(array('ok' => false, 'rows' => array()));
        exit;
    }
    echo json_encode(array(
        'ok' => true,
        'name' => (string) $logRow['name'],
        'rows' => device_watch_log_rows($pdo, $logRow),
    ));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf(post('csrf'))) {
        flash('error', $isEn ? 'Invalid request' : 'طلب غير صالح');
        redirect('devices.php?tab=watch');
    }
    $action = post('action');
    if ($action === 'import' && !empty($_FILES['excel']['tmp_name']) && is_uploaded_file($_FILES['excel']['tmp_name'])) {
        $sheet = device_watch_sheet_rows($_FILES['excel']['tmp_name']);
        $added = 0;
        $nowImp = date('Y-m-d H:i:s');
        foreach ($sheet as $i => $cells) {
            if (!is_array($cells)) {
                continue;
            }
            $nameImp = isset($cells[0]) ? trim((string) $cells[0]) : '';
            $siteImp = isset($cells[1]) ? trim((string) $cells[1]) : '';
            $ipImp = isset($cells[2]) ? trim((string) $cells[2]) : '';
            if ($i === 0 && ($nameImp === 'اسم الجهاز' || stripos($nameImp, 'name') !== false)) {
                continue;
            }
            if ($nameImp === '' || !filter_var($ipImp, FILTER_VALIDATE_IP)) {
                continue;
            }
            $kindImp = device_watch_kind_from_label(isset($cells[3]) ? $cells[3] : 'link');
            $enImp = 1;
            if (isset($cells[4]) && trim((string) $cells[4]) !== '') {
                $flag = trim((string) $cells[4]);
                $enImp = ($flag === '0' || $flag === 'لا' || $flag === 'off') ? 0 : 1;
            }
            $ownImp = $pdo->prepare('SELECT id FROM device_watch WHERE tenant_id = :t AND user_id = :u AND ip = :ip LIMIT 1');
            $ownImp->execute(array(':t' => $tid, ':u' => $uid, ':ip' => $ipImp));
            $existId = (int) $ownImp->fetchColumn();
            if ($existId > 0) {
                $pdo->prepare('UPDATE device_watch SET name = :n, site = :s, kind = :k, enabled = :e WHERE id = :id')
                    ->execute(array(':n' => $nameImp, ':s' => $siteImp, ':k' => $kindImp, ':e' => $enImp, ':id' => $existId));
            } else {
                $pdo->prepare('INSERT INTO device_watch (tenant_id, user_id, name, site, ip, kind, enabled, created_at) VALUES (:t,:u,:n,:s,:ip,:k,:e,:c)')
                    ->execute(array(
                        ':t' => $tid, ':u' => $uid, ':n' => $nameImp, ':s' => $siteImp,
                        ':ip' => $ipImp, ':k' => $kindImp, ':e' => $enImp, ':c' => $nowImp,
                    ));
            }
            $added++;
        }
        flash($added > 0 ? 'success' : 'error', $added > 0
            ? (($isEn ? 'Imported ' : 'تم الاستيراد ') . $added)
            : ($isEn ? 'No rows imported' : 'ما انستورد شي'));
        redirect('devices.php?tab=watch');
    }
    $back = 'devices.php?tab=watch' . ($q !== '' ? ('&q=' . rawurlencode($q)) : '') . ($page > 1 ? ('&page=' . $page) : '');
    if ($action === 'save') {
        $id = (int) post('id', '0');
        $name = trim((string) post('name', ''));
        $site = trim((string) post('site', ''));
        $ip = trim((string) post('ip', ''));
        $kind = (string) post('kind', 'link');
        if (!isset($kinds[$kind])) {
            $kind = 'link';
        }
        $hasDevice = ($name !== '' || $ip !== '');
        if ($hasDevice && ($name === '' || !filter_var($ip, FILTER_VALIDATE_IP))) {
            flash('error', $isEn ? 'Device name and a valid IP are required' : 'اسم الجهاز وآيبي صحيح مطلوبان');
            redirect($back);
        }
        $now = date('Y-m-d H:i:s');
        $isNewDev = false;
        $savedId = 0;
        if ($hasDevice && $id > 0) {
            $own = $pdo->prepare('SELECT id FROM device_watch WHERE id = :id AND tenant_id = :t AND user_id = :u LIMIT 1');
            $own->execute(array(':id' => $id, ':t' => $tid, ':u' => $uid));
            if ($own->fetchColumn()) {
                $pdo->prepare('UPDATE device_watch SET name = :n, site = :site, ip = :ip, kind = :k WHERE id = :id AND tenant_id = :t AND user_id = :u')
                    ->execute(array(
                        ':n' => $name, ':site' => $site, ':ip' => $ip, ':k' => $kind,
                        ':id' => $id, ':t' => $tid, ':u' => $uid,
                    ));
                $savedId = $id;
                $watchOn = post('watch_on', '') === '1' ? 1 : 0;
                $pdo->prepare('UPDATE device_watch SET enabled = :en WHERE id = :id AND tenant_id = :t AND user_id = :u')
                    ->execute(array(':en' => $watchOn, ':id' => $id, ':t' => $tid, ':u' => $uid));
            }
        }
        if ($hasDevice && $savedId <= 0) {
            $isNewDev = true;
            $pdo->prepare('INSERT INTO device_watch (tenant_id, user_id, name, site, ip, kind, enabled, last_up, last_check_at, created_at) VALUES (:t, :u, :n, :site, :ip, :k, 1, NULL, NULL, :made)')
                ->execute(array(
                    ':t' => $tid, ':u' => $uid, ':n' => $name, ':site' => $site, ':ip' => $ip, ':k' => $kind,
                    ':made' => $now,
                ));
            $savedId = (int) $pdo->lastInsertId();
        }
        $intervalSec = device_watch_parse_interval(post('interval', '00:01:00'));
        $timeoutMs = (int) post('timeout', '1000');
        if ($timeoutMs < 200) {
            $timeoutMs = 200;
        }
        if ($timeoutMs > 10000) {
            $timeoutMs = 10000;
        }
        $prev = device_watch_pref($pdo, $tid, $uid);
        $active = post('active', '') === '1' ? 1 : 0;
        $targets = array();
        $useGroups = post('group_on', '') === '1';
        $usePeople = post('person_on', '') === '1';
        $postedGroups = ($useGroups && isset($_POST['group_ids']) && is_array($_POST['group_ids'])) ? $_POST['group_ids'] : array();
        $knownGroups = device_watch_groups($config, device_watch_session_for($pdo, $uid));
        $groupMap = array();
        foreach ($knownGroups as $g) {
            if (!empty($g['id'])) {
                $groupMap[(string) $g['id']] = isset($g['name']) ? (string) $g['name'] : '';
            }
        }
        foreach ($postedGroups as $jid) {
            $jid = trim((string) $jid);
            if ($jid === '' || strpos($jid, '@g.us') === false) {
                continue;
            }
            $targets[] = array('type' => 'group', 'id' => $jid, 'name' => isset($groupMap[$jid]) ? $groupMap[$jid] : $jid);
        }
        $devicePhones = array();
        if ($usePeople) {
            $postedPhones = (isset($_POST['phones']) && is_array($_POST['phones'])) ? $_POST['phones'] : array();
            foreach ($postedPhones as $onePhone) {
                $onePhone = trim((string) $onePhone);
                if ($onePhone === '') {
                    continue;
                }
                $chkPhone = function_exists('whatsapp_check_number') ? whatsapp_check_number(isset($config['whatsapp']) ? $config['whatsapp'] : array(), $onePhone) : array('exists' => false);
                if (empty($chkPhone['exists'])) {
                    flash('error', $isEn ? 'This number has no WhatsApp' : 'لا يتوفر واتساب بهذا الرقم');
                    redirect($back);
                }
                $devicePhones[] = isset($chkPhone['phone']) ? (string) $chkPhone['phone'] : $onePhone;
            }
        }
        $keepTargets = (isset($prev['targets']) && $prev['targets'] !== null && $prev['targets'] !== '') ? $prev['targets'] : null;
        $keepJid = isset($prev['group_jid']) ? (string) $prev['group_jid'] : '';
        $keepName = isset($prev['group_name']) ? (string) $prev['group_name'] : '';
        $keepInterval = isset($prev['interval_sec']) ? (int) $prev['interval_sec'] : 60;
        $keepTimeout = isset($prev['timeout_ms']) ? (int) $prev['timeout_ms'] : 1000;
        if ($keepInterval < 15) {
            $keepInterval = 60;
        }
        if ($keepTimeout < 200) {
            $keepTimeout = 1000;
        }
        $pdo->prepare(
            'INSERT INTO device_watch_pref (tenant_id, user_id, active, dest, phone, group_jid, group_name, interval_sec, timeout_ms, targets)
             VALUES (:t, :u, :a, :d, :p, :g, :n, :i, :ms, :tg)
             ON DUPLICATE KEY UPDATE active = VALUES(active)'
        )->execute(array(
            ':t' => $tid, ':u' => $uid, ':a' => $active, ':d' => 'group',
            ':p' => '', ':g' => $keepJid, ':n' => $keepName,
            ':i' => $keepInterval, ':ms' => $keepTimeout,
            ':tg' => $keepTargets,
        ));
        if (!$hasDevice) {
            flash('success', $isEn ? 'Saved' : 'تم الحفظ');
            redirect($back);
        }
        $chk = $pdo->prepare('SELECT id FROM device_watch WHERE id = :id AND tenant_id = :t AND user_id = :u LIMIT 1');
        $chk->execute(array(':id' => $savedId, ':t' => $tid, ':u' => $uid));
        if (!$chk->fetchColumn()) {
            flash('error', $isEn ? 'Could not save' : 'ما انحفظ');
            redirect($back);
        }
        $phoneJson = $devicePhones ? json_encode(array_values($devicePhones)) : null;
        $groupJson = json_encode(array_values($targets));
        $pdo->prepare('UPDATE device_watch SET notify_phones = :p, notify_groups = :g, interval_sec = :i, timeout_ms = :ms WHERE id = :id AND tenant_id = :t AND user_id = :u')
            ->execute(array(
                ':p' => $phoneJson, ':g' => $groupJson, ':i' => $intervalSec, ':ms' => $timeoutMs,
                ':id' => $savedId, ':t' => $tid, ':u' => $uid,
            ));
        $up = device_watch_ping_up($ip, $timeoutMs);
        $checkedAt = date('Y-m-d H:i:s');
        if ($up === true) {
            $pdo->prepare('UPDATE device_watch SET last_up = 1, pending_up = NULL, pending_at = NULL, up_at = :c, last_check_at = :c2 WHERE id = :id')
                ->execute(array(':c' => $checkedAt, ':c2' => $checkedAt, ':id' => $savedId));
            $stateKey = 'up';
        } elseif ($up === false) {
            $pdo->prepare('UPDATE device_watch SET last_up = NULL, pending_up = 0, pending_at = :p, last_check_at = :c WHERE id = :id')
                ->execute(array(':p' => $checkedAt, ':c' => $checkedAt, ':id' => $savedId));
            $stateKey = 'pending';
        } else {
            $stateKey = 'pending';
        }
        $pref = device_watch_pref($pdo, $tid, $uid);
        $pref['user_id'] = $uid;
        $sent = false;
        $watchMsg = '';
        $hasGroups = false;
        foreach ($targets as $oneTarget) {
            if (is_array($oneTarget) && !empty($oneTarget['id'])) {
                $hasGroups = true;
                break;
            }
        }
        $wantSend = $isNewDev && ($hasGroups || $phoneJson || !empty($pref['group_jid']));
        if ($wantSend) {
            if (empty($pref['active'])) {
                $pdo->prepare('UPDATE device_watch_pref SET active = 1 WHERE tenant_id = :t AND user_id = :u')
                    ->execute(array(':t' => $tid, ':u' => $uid));
                $pref['active'] = 1;
            }
            $varsNew = device_watch_vars_from_row(array(
                'name' => $name,
                'site' => $site,
                'ip' => $ip,
                'kind' => $kind,
            ), $stateKey, date('Y-m-d H:i'));
            $watchMsg = device_watch_message($pdo, $uid, 'device_watch_new', $varsNew);
            if ($watchMsg !== '') {
                $sent = device_watch_send_alert($pdo, $config, $pref, array(
                    'tenant_id' => $tid,
                    'user_id' => $uid,
                    'name' => $name,
                    'site' => $site,
                    'ip' => $ip,
                    'kind' => $kind,
                    'notify_phones' => $phoneJson,
                    'notify_groups' => $groupJson,
                ), 'device_watch_new', $varsNew);
            }
        }
        if ($isNewDev && $wantSend && $watchMsg !== '' && !$sent) {
            flash('error', $isEn ? 'Device saved. The message did not reach the group' : 'الجهاز انحفظ. الرسالة ما وصلت للكروب');
        } elseif ($isNewDev && !$wantSend) {
            flash('error', $isEn ? 'Device saved. WhatsApp was not sent — turn alerts on and pick the group' : 'الجهاز انحفظ. الواتساب ما انرسل — فعّل الإشعار واختر الكروب');
        } else {
            flash('success', $isNewDev
                ? ($sent
                    ? ($isEn ? 'Added and WhatsApp sent' : 'انضاف وانرسلت رسالة الواتساب')
                    : ($isEn ? 'Added' : 'انضاف'))
                : ($isEn ? 'Saved' : 'تم الحفظ'));
        }
        redirect($back);
    }
    if ($action === 'toggle') {
        $id = (int) post('id', '0');
        $pdo->prepare('UPDATE device_watch SET enabled = IF(enabled = 1, 0, 1) WHERE id = :id AND tenant_id = :t AND user_id = :u')
            ->execute(array(':id' => $id, ':t' => $tid, ':u' => $uid));
        redirect($back);
    }
        if ($action === 'set_groups') {
            $idsG = (isset($_POST['ids']) && is_array($_POST['ids'])) ? $_POST['ids'] : array();
            $cleanG = array();
            foreach ($idsG as $idG) {
                $idG = (int) $idG;
                if ($idG > 0) {
                    $cleanG[$idG] = $idG;
                }
            }
            $postedG = (isset($_POST['group_ids']) && is_array($_POST['group_ids'])) ? $_POST['group_ids'] : array();
            $knownG = device_watch_groups($config, device_watch_session_for($pdo, $uid), false);
            $nameG = array();
            foreach ($knownG as $g) {
                if (!empty($g['id'])) {
                    $nameG[(string) $g['id']] = isset($g['name']) ? (string) $g['name'] : '';
                }
            }
            $listG = array();
            foreach ($postedG as $jidG) {
                $jidG = trim((string) $jidG);
                if ($jidG === '' || strpos($jidG, '@g.us') === false) {
                    continue;
                }
                $listG[] = array(
                    'type' => 'group',
                    'id' => $jidG,
                    'name' => isset($nameG[$jidG]) && $nameG[$jidG] !== '' ? $nameG[$jidG] : $jidG,
                );
            }
            if ($cleanG) {
                $phG = array();
                $bindG = array(':t' => $tid, ':u' => $uid, ':g' => json_encode(array_values($listG)));
                $iG = 0;
                foreach ($cleanG as $idG) {
                    $phG[] = ':g' . $iG;
                    $bindG[':g' . $iG] = $idG;
                    $iG++;
                }
                $pdo->prepare('UPDATE device_watch SET notify_groups = :g WHERE tenant_id = :t AND user_id = :u AND id IN (' . implode(',', $phG) . ')')
                    ->execute($bindG);
                flash('success', $listG
                    ? ($isEn ? 'Groups saved for the selected devices' : 'الكروب انحفظ على المحدد فقط')
                    : ($isEn ? 'Groups cleared for the selected devices' : 'انمسح الكروب عن المحدد'));
            }
            redirect($back);
        }
        if ($action === 'set_time' && post('field', '') !== 'phone' && trim((string) post('value', '')) === '') {
            flash('error', $isEn ? 'Type the new value' : 'اكتب القيمة الجديدة');
            redirect($back);
        }
        if ($action === 'set_time' && post('field', '') === 'phone') {
        $rawPhone = trim((string) post('value', ''));
        $idsPhone = (isset($_POST['ids']) && is_array($_POST['ids'])) ? $_POST['ids'] : array();
        $cleanPhone = array();
        foreach ($idsPhone as $idPhone) {
            $idPhone = (int) $idPhone;
            if ($idPhone > 0) {
                $cleanPhone[] = $idPhone;
            }
        }
        $phoneJson = null;
        if ($rawPhone !== '') {
            $chkOne = function_exists('whatsapp_check_number') ? whatsapp_check_number(isset($config['whatsapp']) ? $config['whatsapp'] : array(), $rawPhone) : array('exists' => false);
            if (empty($chkOne['exists'])) {
                flash('error', $isEn ? 'This number has no WhatsApp' : 'لا يتوفر واتساب بهذا الرقم');
                redirect($back);
            }
            $phoneJson = json_encode(array(isset($chkOne['phone']) ? (string) $chkOne['phone'] : $rawPhone));
        }
        if ($cleanPhone) {
            $phP = array();
            $bindP = array(':t' => $tid, ':u' => $uid, ':p' => $phoneJson);
            foreach ($cleanPhone as $iP => $idP) {
                $phP[] = ':p' . $iP;
                $bindP[':p' . $iP] = $idP;
            }
            $pdo->prepare('UPDATE device_watch SET notify_phones = :p WHERE tenant_id = :t AND user_id = :u AND id IN (' . implode(',', $phP) . ')')
                ->execute($bindP);
            flash('success', $phoneJson ? ($isEn ? 'Recipient saved for the selected devices' : 'المستلم انحفظ على المحدد فقط') : ($isEn ? 'Recipient removed' : 'انمسح المستلم'));
        }
        redirect($back);
    }
    if ($action === 'set_time') {
        $field = post('field', '') === 'timeout' ? 'timeout' : 'interval';
        $raw = trim((string) post('value', ''));
        $idsTime = (isset($_POST['ids']) && is_array($_POST['ids'])) ? $_POST['ids'] : array();
        $cleanTime = array();
        foreach ($idsTime as $idTime) {
            $idTime = (int) $idTime;
            if ($idTime > 0) {
                $cleanTime[] = $idTime;
            }
        }
        if ($cleanTime) {
            if ($field === 'interval') {
                $saveVal = device_watch_parse_interval($raw);
                $col = 'interval_sec';
            } else {
                $saveVal = (int) $raw;
                if ($saveVal < 200) {
                    $saveVal = 200;
                }
                if ($saveVal > 10000) {
                    $saveVal = 10000;
                }
                $col = 'timeout_ms';
            }
            $phTime = array();
            $bindTime = array(':t' => $tid, ':u' => $uid, ':v' => $saveVal);
            foreach ($cleanTime as $iTime => $idTime) {
                $phTime[] = ':i' . $iTime;
                $bindTime[':i' . $iTime] = $idTime;
            }
            $pdo->prepare('UPDATE device_watch SET ' . $col . ' = :v WHERE tenant_id = :t AND user_id = :u AND id IN (' . implode(',', $phTime) . ')')
                ->execute($bindTime);
            flash('success', $isEn ? 'Updated' : 'تم التعديل');
        }
        redirect($back);
    }
    if ($action === 'enable' || $action === 'disable' || $action === 'delete') {
        $ids = (isset($_POST['ids']) && is_array($_POST['ids'])) ? $_POST['ids'] : array();
        $clean = array();
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $clean[] = $id;
            }
        }
        if ($clean) {
            $ph = array();
            $bind = array(':t' => $tid, ':u' => $uid);
            foreach ($clean as $i => $id) {
                $ph[] = ':i' . $i;
                $bind[':i' . $i] = $id;
            }
            $in = implode(',', $ph);
            if ($action === 'delete') {
                try {
                    $pdo->prepare('DELETE FROM device_watch_log WHERE tenant_id = :t AND user_id = :u AND device_id IN (' . $in . ')')->execute($bind);
                } catch (Exception $e) {
                }
                $pdo->prepare('DELETE FROM device_watch WHERE tenant_id = :t AND user_id = :u AND id IN (' . $in . ')')->execute($bind);
                flash('success', $isEn ? 'Deleted' : 'تم الحذف');
            } else {
                $flag = $action === 'enable' ? 1 : 0;
                $bind[':en'] = $flag;
                $pdo->prepare('UPDATE device_watch SET enabled = :en WHERE tenant_id = :t AND user_id = :u AND id IN (' . $in . ')')->execute($bind);
                flash('success', $flag ? ($isEn ? 'Monitoring on' : 'المراقبة شغالة') : ($isEn ? 'Monitoring off' : 'المراقبة متوقفة'));
            }
        }
        redirect($back);
    }
    if ($action === 'notify') {
        $prev = device_watch_pref($pdo, $tid, $uid);
        $active = post('active', '') === '1' ? 1 : 0;
        $dest = post('dest', 'group') === 'phone' ? 'phone' : 'group';
        $phone = trim((string) post('phone', ''));
        $groupJid = trim((string) post('group_jid', ''));
        $groupName = trim((string) post('group_name', ''));
        if ($active && $dest === 'phone') {
            $chk = function_exists('whatsapp_check_number') ? whatsapp_check_number(isset($config['whatsapp']) ? $config['whatsapp'] : array(), $phone) : array('exists' => false);
            if (empty($chk['exists'])) {
                flash('error', $isEn ? 'This number has no WhatsApp' : 'لا يتوفر واتساب بهذا الرقم');
                redirect($back);
            }
            $phone = isset($chk['phone']) ? (string) $chk['phone'] : $phone;
        }
        if ($dest === 'group') {
            if ($groupJid === '' || $groupJid === '—') {
                $groups = device_watch_groups($config, device_watch_session_for($pdo, $uid));
                if ($groupName !== '' && $groupName !== '—' && $groupName !== 'يتحمّل…') {
                    foreach ($groups as $g) {
                        if (isset($g['name']) && trim((string) $g['name']) === $groupName) {
                            $groupJid = (string) $g['id'];
                            break;
                        }
                    }
                }
                if ($groupJid === '' && count($groups) === 1) {
                    $groupJid = (string) $groups[0]['id'];
                    $groupName = (string) $groups[0]['name'];
                }
            }
            if ($groupJid === '' && !empty($prev['group_jid'])) {
                $groupJid = (string) $prev['group_jid'];
                if ($groupName === '' || $groupName === '—' || $groupName === 'يتحمّل…') {
                    $groupName = (string) $prev['group_name'];
                }
            }
            if ($groupJid === '') {
                flash('error', $isEn ? 'Pick the WhatsApp group' : 'اختَر كروب الواتساب');
                redirect($back);
            }
            $active = 1;
        }
        $pdo->prepare(
            'INSERT INTO device_watch_pref (tenant_id, user_id, active, dest, phone, group_jid, group_name)
             VALUES (:t, :u, :a, :d, :p, :g, :n)
             ON DUPLICATE KEY UPDATE active = VALUES(active), dest = VALUES(dest), phone = VALUES(phone), group_jid = VALUES(group_jid), group_name = VALUES(group_name)'
        )->execute(array(
            ':t' => $tid, ':u' => $uid, ':a' => $active, ':d' => $dest,
            ':p' => $phone, ':g' => $groupJid, ':n' => $groupName,
        ));
        $turnedOn = $active && empty($prev['active']);
        $targetChanged = $active && (
            (string) $prev['dest'] !== $dest
            || (string) $prev['phone'] !== $phone
            || (string) $prev['group_jid'] !== $groupJid
        );
        if ($turnedOn || $targetChanged) {
            $pref = device_watch_pref($pdo, $tid, $uid);
            $pref['user_id'] = $uid;
            $ok = device_watch_notify($pdo, $config, $pref, 'تم تفعيل مراقبة الأجهزة والإشعار. هذه رسالة تجريبية.');
            flash($ok ? 'success' : 'error', $ok
                ? ($isEn ? 'Alerts on. Test message sent' : 'الإشعار شغّال وانرسلت رسالة تجريبية')
                : ($isEn ? 'Saved, test message failed' : 'انحفظ، والرسالة التجريبية ما وصلت'));
        } else {
            flash('success', $isEn ? 'Alert saved' : 'تم حفظ الإشعار');
        }
        redirect($back);
    }
    redirect($back);
}

$where = 'tenant_id = :t AND user_id = :u';
$bind = array(':t' => $tid, ':u' => $uid);
if ($q !== '') {
    $where .= ' AND (name LIKE :q OR site LIKE :q OR ip LIKE :q)';
    $bind[':q'] = '%' . $q . '%';
}
$cst = $pdo->prepare('SELECT COUNT(*) FROM device_watch WHERE ' . $where);
$cst->execute($bind);
$total = (int) $cst->fetchColumn();
$pages = max(1, (int) ceil($total / $perPage));
if ($page > $pages) {
    $page = $pages;
}
$offset = ($page - 1) * $perPage;
$lst = $pdo->prepare('SELECT * FROM device_watch WHERE ' . $where . ' ORDER BY (site = "") ASC, site ASC, FIELD(kind, "link","sector","switch","router","radio"), name ASC LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset);
$lst->execute($bind);
$rows = $lst->fetchAll(PDO::FETCH_ASSOC);
$pref = device_watch_pref($pdo, $tid, $uid);
$edit = null;
if ($editId > 0) {
    foreach ($rows as $r) {
        if ((int) $r['id'] === $editId) {
            $edit = $r;
            break;
        }
    }
    if (!$edit) {
        $st = $pdo->prepare('SELECT * FROM device_watch WHERE id = :id AND tenant_id = :t AND user_id = :u LIMIT 1');
        $st->execute(array(':id' => $editId, ':t' => $tid, ':u' => $uid));
        $edit = $st->fetch(PDO::FETCH_ASSOC);
        if (!$edit) {
            $edit = null;
        }
    }
}
$isNewForm = isset($_GET['new']) && (string) $_GET['new'] === '1';
$openOps = (bool) ($edit || $isNewForm);

render_header($isEn ? 'Watch & alerts' : 'مراقبة الأجهزة والإشعار', 'devices');
?>
<style>
.footer{ display:none !important; }
.dw-tabs{ display:flex; gap:6px; margin:0 0 8px; flex-wrap:wrap; }
.dw-tabs a{ display:inline-flex; align-items:center; min-height:30px; padding:0 12px; border-radius:9px; background:#fff; border:1px solid #e2e8f0; color:#334155; font-size:12px; font-weight:800; text-decoration:none; }
.dw-tabs a.on{ background:#0f172a; color:#fff; border-color:#0f172a; }
.dw{ background:#fff; border:1px solid #e6ebf2; border-radius:14px; overflow:hidden; }
.dw-bar{ display:flex; align-items:center; gap:8px; padding:8px 10px; border-bottom:1px solid #eef2f6; }
.dw-bar h2{ margin:0; font-size:15px; font-weight:800; flex:1; text-align:center; }
.dw-bar h2 small{ color:#64748b; font-size:12px; margin-inline-start:6px; }
.dw-search{ display:flex; flex:0 1 220px; }
.dw-search input{ width:100%; min-height:34px; border:1px solid #e2e8f0; border-radius:8px; padding:0 8px; font:inherit; font-size:12px; font-weight:700; }
.dw-ops-btn{ border:0; background:#0f172a; color:#fff; border-radius:10px; min-height:42px; padding:0 22px; font-size:15px; font-weight:800; cursor:pointer; }
.dw-save,.dw-del{ animation:dw-btn-beat 1.35s ease-in-out infinite; }
.dw-save{ min-height:40px; min-width:96px; padding:0 18px; font-size:15px; border-radius:10px; }
@keyframes dw-btn-beat{ 0%,100%{ transform:scale(1); } 50%{ transform:scale(1.07); } }
.dw-acts{ display:flex; align-items:center; flex-wrap:wrap; gap:18px; margin-top:16px; }
.dw-acts-space{ flex:1 1 12px; }
.dw-toggle{ display:inline-flex; align-items:center; gap:8px; font-size:13px; font-weight:800; cursor:pointer; }
.dw-toggle input{ position:absolute; opacity:0; width:0; height:0; }
.dw-toggle i{ width:52px; height:30px; border-radius:99px; background:#cbd5e1; position:relative; display:inline-block; }
.dw-toggle i:before{ content:""; position:absolute; width:24px; height:24px; border-radius:99px; background:#fff; top:3px; left:3px; transition:left .15s; }
.dw-toggle input:checked + i{ background:#16a34a; }
.dw-toggle input:checked + i:before{ left:25px; }
.dw-del{ border:0; background:#fee2e2; color:#be123c; border-radius:10px; min-height:40px; min-width:84px; padding:0 16px; font-size:15px; font-weight:800; cursor:pointer; }
.dw-pop{ display:none; border-bottom:1px solid #eef2f6; padding:10px 12px; background:#f8fafc; }
.dw-pop.is-open{ display:block; }
.dw-grid{ display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:8px; }
.dw-grid label,.dw-note label{ display:block; font-size:11px; font-weight:800; margin-bottom:3px; }
.dw-grid input,.dw-grid select,.dw-note input,.dw-note select{ width:100%; min-height:30px; border:1px solid #e2e8f0; border-radius:8px; padding:0 8px; font:inherit; font-size:12px; font-weight:700; box-sizing:border-box; background:#fff; }
.dw-site-wrap{ position:relative; }
.dw-site-sug{ position:absolute; z-index:40; inset-inline:0; top:calc(100% + 4px); max-height:220px; overflow:auto; background:#fff; border:1px solid #cbd5e1; border-radius:10px; box-shadow:0 10px 28px rgba(15,23,42,.14); display:none; }
.dw-site-sug.is-open{ display:block; }
.dw-site-sug button{ display:block; width:100%; border:0; background:transparent; text-align:start; padding:9px 12px; font:inherit; font-size:13px; font-weight:700; color:#0f172a; cursor:pointer; }
.dw-site-sug button:hover,.dw-site-sug button.is-on{ background:#eff6ff; color:#1d4ed8; }
.dw-acts button.dw-ops-btn,.dw-acts button.dw-del{ border:0; }
.dw-note{ margin-top:10px; padding-top:8px; border-top:1px solid #e2e8f0; }
.dw table{ width:100%; border-collapse:collapse; table-layout:fixed; }
.dw th,.dw td{ padding:6px 8px; height:36px; font-size:14px; font-weight:650; line-height:1; border-bottom:1px solid #f1f5f9; white-space:nowrap; text-align:center; vertical-align:middle; }
.dw-idx{ display:inline-flex; align-items:center; justify-content:center; gap:6px; line-height:1; }
.dw-idx input,.dw th input{ width:16px; height:16px; margin:0; accent-color:#1d4ed8; vertical-align:middle; }
.dw th{ font-size:11px; color:#64748b; background:#f8fafc; position:sticky; top:0; }
.dw td:nth-child(1),.dw th:nth-child(1){ width:8%; }
.dw td:nth-child(2),.dw th:nth-child(2){ width:34%; }
.dw td:nth-child(3),.dw th:nth-child(3){ width:26%; }
.dw td:nth-child(4),.dw th:nth-child(4){ width:20%; }
.dw td:nth-child(5),.dw th:nth-child(5){ width:12%; }
.dw td.ip{ text-align:center; }
.dw a.ip-go{ display:inline-block; min-width:118px; color:#1d4ed8; font-weight:800; text-decoration:none; direction:ltr; unicode-bidi:isolate; text-align:left; }
.dw a.ip-go:hover{ text-decoration:underline; }
.dw-live small{ display:inline; font-size:11px; font-weight:700; color:#9f1239; }
.dw .g td{ height:22px; padding:2px 8px; background:#eef2ff; color:#1e3a8a; font-size:11px; font-weight:800; }
.dw a.name{ color:#1d4ed8; font-weight:800; text-decoration:none; }
.dw .ip{ direction:ltr; font-variant-numeric:tabular-nums; }
.dw-live{ display:inline-flex; align-items:center; justify-content:center; gap:5px; font-size:12px; font-weight:800; font-style:normal; color:#64748b; white-space:nowrap; }
.dw-live em,.dw-live small{ font-style:normal; display:inline; line-height:1; }
.dw-live b{ font-size:14px; display:inline-block; line-height:1; transform-origin:center; }
.dw-live.is-on b{ animation:dw-beat 1.15s ease-in-out infinite; }
@keyframes dw-beat{ 0%,100%{ transform:scale(1); } 45%{ transform:scale(1.28); } 70%{ transform:scale(.92); } }
.dw-live small{ font-size:11px; font-weight:700; color:#9f1239; margin-inline-start:4px; }
.dw-live.is-on{ color:#15803d; }
.dw-live.is-off{ color:#be123c; }
.dw-groups{ display:flex; flex-direction:column; gap:8px; max-height:320px; overflow:auto; text-align:start; padding:4px; border:1px solid #e2e8f0; border-radius:12px; background:#f8fafc; }
.dw-groups label{ display:flex; flex-direction:row; align-items:flex-start; gap:10px; margin:0; padding:10px 12px; border:1px solid #e2e8f0; border-radius:12px; background:#fff; font-size:14px; font-weight:700; line-height:1.4; color:#0f172a; }
.dw-groups input[type="checkbox"]{ width:18px; height:18px; min-height:18px; flex:0 0 18px; margin:2px 0 0; padding:0; }
.dw-gname{ display:block; flex:1; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; direction:auto; unicode-bidi:plaintext; text-align:start; }
.dw-groups label{ align-items:center; min-height:44px; }
.dw-fold{ display:contents; }
.dw-fold-btn{ display:none; }
.dw-phone-row{ display:flex; align-items:center; gap:8px; margin-top:4px; }
.dw-phone-row input{ flex:1; }
.dw-wa{ min-width:22px; text-align:center; font-size:13px; font-weight:800; white-space:nowrap; }
.dw-phone-row.is-ok .dw-wa{ color:#15803d; }
.dw-phone-row.is-bad .dw-wa{ color:#be123c; }
.dw-time-mark{ min-height:18px; font-size:13px; font-weight:800; }
.dw-time-mark.is-ok{ color:#15803d; }
.dw-time-mark.is-bad{ color:#be123c; }
.dw-phone-row.is-ok input{ border-color:#16a34a; background:#f0fdf4; }
.dw-phone-row.is-bad input{ border-color:#e11d48; background:#fff1f2; }
.dw-add-one{ display:inline-flex; margin-top:14px; border:1px solid #e2e8f0; background:#fff; border-radius:8px; min-height:32px; padding:0 10px; font-size:12px; font-weight:800; cursor:pointer; }
.sw{ width:28px; height:16px; border-radius:99px; border:0; background:#cbd5e1; position:relative; cursor:pointer; padding:0; }
.sw i{ position:absolute; top:2px; left:2px; width:12px; height:12px; border-radius:99px; background:#fff; }
.sw.on{ background:#16a34a; }
.sw.on i{ left:14px; }
.dw-ops-anchor{ position:relative; }
.dw-menu{ position:absolute; top:calc(100% + 6px); inset-inline-start:0; z-index:30; min-width:190px; background:#fff; border:1px solid #e2e8f0; border-radius:12px; box-shadow:0 12px 28px rgba(15,23,42,.12); padding:6px; display:flex; flex-direction:column; gap:4px; }
.dw-menu[hidden]{ display:none; }
.dw-menu button,.dw-menu a,.dw-menu-file{ border:0; background:#f8fafc; border-radius:8px; min-height:36px; padding:0 12px; text-align:start; font-size:13px; font-weight:800; cursor:pointer; color:#0f172a; text-decoration:none; display:flex; align-items:center; }
.dw-menu button[hidden],.dw-menu a[hidden]{ display:none !important; }
.dw-menu button:hover,.dw-menu a:hover,.dw-menu-file:hover{ background:#eef2ff; }
.dw-time{ position:fixed; inset:0; z-index:100060; background:rgba(15,23,42,.35); display:flex; align-items:center; justify-content:center; padding:16px; }
.dw-time[hidden]{ display:none !important; }
.dw-time form{ width:min(360px,100%); background:#fff; border-radius:14px; padding:16px; display:flex; flex-direction:column; gap:10px; }
.dw-time label{ display:flex; flex-direction:column; gap:4px; font-size:13px; font-weight:800; color:#64748b; }
.dw-time input:not([type="checkbox"]){ min-height:38px; border:1px solid #e2e8f0; border-radius:10px; padding:0 10px; font:inherit; font-weight:700; direction:ltr; text-align:left; }
.dw-time input[readonly]{ background:#f8fafc; color:#0f172a; }
.dw-pick-groups .dw-groups label{ flex-direction:row; align-items:flex-start; color:#0f172a; }
.dw-pick-groups form{ width:min(560px,100%); max-height:min(88vh,740px); overflow:hidden; }
.dw-pick-groups .dw-groups{ flex:1 1 auto; min-height:0; max-height:min(52vh,460px); }
.dw-pick-groups .dw-groups label:has(input:checked){ border-color:#93c5fd; background:#eff6ff; }
.dw-pick-groups .dw-acts{ flex-shrink:0; margin-top:4px; }
.dw-empty-tools{ display:flex; gap:8px; justify-content:center; padding:8px; }
.dw-page{ display:flex; gap:8px; align-items:center; justify-content:space-between; flex-wrap:wrap; padding:8px 10px; font-size:13px; font-weight:800; }
.dw-log{ position:fixed; inset:0; z-index:100060; background:rgba(15,23,42,.35); display:flex; align-items:center; justify-content:center; padding:16px; }
.dw-log[hidden]{ display:none !important; }
.dw-log-card{ width:min(520px,100%); max-height:min(86vh,640px); background:#fff; border-radius:14px; padding:14px; display:flex; flex-direction:column; gap:8px; }
.dw-log-card h3{ margin:0; font-size:16px; }
.dw-log-list{ overflow:auto; display:flex; flex-direction:column; gap:6px; }
.dw-log-row{ display:flex; align-items:center; gap:8px; min-height:36px; border:1px solid #e2e8f0; border-radius:10px; padding:6px 10px; font-size:13px; font-weight:700; }
.dw-log-row b{ flex:0 0 auto; }
.dw-log-row span{ flex:1; min-width:0; color:#64748b; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.dw-log-row em{ font-style:normal; font-weight:800; color:#0f172a; }
.dw-log-row.is-on b{ color:#15803d; }
.dw-log-row.is-off b{ color:#be123c; }
a.name, button.name{ font-weight:800; color:#1d4ed8; background:none; border:0; padding:0; cursor:pointer; font:inherit; font-weight:800; text-align:start; }
.dw-sizes,.dw-pages{ display:flex; gap:4px; align-items:center; }
.pager-n{ display:inline-flex; align-items:center; justify-content:center; min-width:28px; height:28px; padding:0 8px; border-radius:8px; border:1px solid #e2e8f0; background:#fff; color:#334155; text-decoration:none; font-size:13px; font-weight:800; }
.pager-n.is-on{ background:#0f172a; color:#fff; border-color:#0f172a; }
.pager-n.is-off{ opacity:.35; pointer-events:none; }
@media (max-width:760px){
  .dw-grid{ grid-template-columns:1fr; }
  .dw-grid > div,.dw-fold-btn{ grid-column:1 / -1 !important; }
  .dw-bar{ flex-wrap:wrap; }
  .dw-search{ flex:1 1 100%; }
  .dw-fold{ display:none; }
  .dw-fold.is-open{ display:contents; }
  .dw-fold-btn{
    display:flex; align-items:center; justify-content:center;
    min-height:40px; border:1px solid #cbd5e1; border-radius:10px;
    background:#fff; color:#0f172a; font-size:14px; font-weight:800; cursor:pointer;
  }
  .dw-pick-groups form{ width:100%; max-height:92vh; }
  .dw-pick-groups .dw-groups{ max-height:46vh; }
}
</style>
<div class="dw-tabs">
    <a href="devices.php"><?php echo e($isEn ? 'Network devices' : 'أجهزة الشبكة'); ?></a>
    <a class="on" href="devices.php?tab=watch"><?php echo e($isEn ? 'Watch & alerts' : 'مراقبة الأجهزة والإشعار'); ?></a>
</div>
<div class="dw">
    <div class="dw-bar">
        <div class="dw-ops-anchor">
            <button type="button" class="dw-ops-btn" id="dwOpsBtn"><?php echo e($isEn ? 'Actions' : 'العمليات'); ?></button>
            <button type="button" class="dw-ops-btn" id="dwRefresh"><?php echo e($isEn ? 'Refresh' : 'تحديث'); ?></button>
            <div class="dw-menu" id="dwMenu" hidden>
                <button type="button" id="dwMenuAdd"><?php echo e($isEn ? 'Add device' : 'إضافة جهاز جديد'); ?></button>
                <a data-no-wait="1" href="devices.php?tab=watch&export=excel"><?php echo e($isEn ? 'Export Excel' : 'تصدير إكسل'); ?></a>
                <label class="dw-menu-file"><?php echo e($isEn ? 'Import Excel' : 'استيراد إكسل'); ?>
                    <input type="file" id="dwImportFile" accept=".xls,.xlsx,.csv" hidden>
                </label>
                <button type="button" id="dwMenuEdit" hidden><?php echo e($isEn ? 'Edit' : 'تعديل'); ?></button>
                <button type="button" id="dwMenuTog" hidden><?php echo e($isEn ? 'Disable' : 'تعطيل'); ?></button>
                <button type="button" id="dwMenuDel" hidden><?php echo e($isEn ? 'Delete' : 'حذف'); ?></button>
                <button type="button" id="dwMenuInterval" hidden>Interval</button>
                <button type="button" id="dwMenuTimeout" hidden>Timeout</button>
                <button type="button" id="dwMenuPhone" hidden><?php echo e($isEn ? 'Recipient' : 'مستلم'); ?></button>
                <button type="button" id="dwMenuGroup" hidden><?php echo e($isEn ? 'Group' : 'كروب'); ?></button>
            </div>
        </div>
        <h2><?php echo e($isEn ? 'Watch' : 'المراقبة'); ?> <small><?php echo (int) $total; ?></small></h2>
        <form class="dw-search" method="get" action="devices.php">
            <input type="hidden" name="tab" value="watch">
            <input name="q" value="<?php echo e($q); ?>" placeholder="<?php echo e($isEn ? 'Search name, site or IP' : 'بحث بالاسم أو السايت أو الآيبي'); ?>">
        </form>
    </div>
    <div class="dw-pop<?php echo $openOps ? ' is-open' : ''; ?>" id="dwOps">
        <form method="post" action="devices.php?tab=watch" id="dwNotify">
            <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?php echo $edit ? (int) $edit['id'] : 0; ?>">
            <input type="hidden" name="group_name" id="dwGroupName" value="<?php echo e($pref['group_name']); ?>">
            <div class="dw-grid">
                <div>
                    <label><?php echo e($isEn ? 'Device name' : 'اسم الجهاز'); ?></label>
                    <input name="name" value="<?php echo e($edit ? $edit['name'] : ''); ?>">
                </div>
                <div>
                    <label><?php echo e($isEn ? 'Site' : 'السايت'); ?></label>
                    <?php $siteHints = device_watch_known_sites($pdo, $tid, $uid); ?>
                    <div class="dw-site-wrap">
                        <input name="site" id="dwSite" autocomplete="off" list="dwSiteList" value="<?php echo e($edit && isset($edit['site']) ? $edit['site'] : ''); ?>" placeholder="<?php echo e($isEn ? 'Type to suggest sites' : 'اكتب لاقتراح السايت'); ?>">
                        <datalist id="dwSiteList">
                            <?php foreach ($siteHints as $hint): ?>
                                <option value="<?php echo e($hint); ?>">
                            <?php endforeach; ?>
                        </datalist>
                        <div class="dw-site-sug" id="dwSiteSug" hidden></div>
                    </div>
                </div>
                <div>
                    <label>IP</label>
                    <input class="ip" name="ip" value="<?php echo e($edit ? $edit['ip'] : ''); ?>" placeholder="10.0.0.1">
                </div>
                <div>
                    <label><?php echo e($isEn ? 'Type' : 'النوع'); ?></label>
                    <select name="kind">
                        <?php foreach ($kinds as $k => $lab): ?>
                            <option value="<?php echo e($k); ?>" <?php echo ($edit && $edit['kind'] === $k) ? 'selected' : ''; ?>><?php echo e($lab); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="button" class="dw-fold-btn" id="dwFoldBtn" data-show="<?php echo e($isEn ? 'Show fields' : 'إظهار الحقول'); ?>" data-hide="<?php echo e($isEn ? 'Hide fields' : 'إخفاء الحقول'); ?>"><?php echo e($isEn ? 'Show fields' : 'إظهار الحقول'); ?></button>
                <div class="dw-fold" id="dwFold">
                <div>
                    <label>Interval</label>
                    <input class="ip" name="interval" value="<?php
                        $intervalShow = ($edit && isset($edit['interval_sec']) && $edit['interval_sec'] !== null && $edit['interval_sec'] !== '')
                            ? (int) $edit['interval_sec']
                            : (isset($pref['interval_sec']) ? (int) $pref['interval_sec'] : 60);
                        echo e(device_watch_interval_text($intervalShow));
                    ?>" placeholder="00:01:00">
                </div>
                <div>
                    <label>Timeout</label>
                    <input class="ip" name="timeout" value="<?php
                        if ($edit && isset($edit['timeout_ms']) && $edit['timeout_ms'] !== null && $edit['timeout_ms'] !== '') {
                            echo (int) $edit['timeout_ms'];
                        } else {
                            echo (int) (isset($pref['timeout_ms']) ? $pref['timeout_ms'] : 1000);
                        }
                    ?>" placeholder="1000">
                </div>
                <?php
                // جهاز جديد: بدون مستلم/كروب تلقائي — المستخدم يختار بنفسه
                $savedTargets = array();
                $savedPhones = array();
                if ($edit) {
                    $savedPhones = device_watch_device_phones($edit);
                    if (array_key_exists('notify_groups', $edit) && $edit['notify_groups'] !== null && $edit['notify_groups'] !== '') {
                        $ownGroups = json_decode((string) $edit['notify_groups'], true);
                        if (is_array($ownGroups)) {
                            $savedTargets = $ownGroups;
                        }
                    }
                }
                $savedIds = array();
                foreach ($savedTargets as $target) {
                    if (!is_array($target) || empty($target['type']) || $target['type'] !== 'group' || empty($target['id'])) {
                        continue;
                    }
                    $savedIds[(string) $target['id']] = isset($target['name']) ? (string) $target['name'] : '';
                }
                $savedGroupHas = (bool) $savedIds;
                $groupRows = $openOps ? device_watch_groups($config, device_watch_session_for($pdo, $uid), true) : array();
                $seenG = array();
                ob_start();
                if (is_array($groupRows)) {
                    foreach ($groupRows as $g) {
                        if (empty($g['id'])) {
                            continue;
                        }
                        $gid = (string) $g['id'];
                        $seenG[$gid] = 1;
                        $gname = (isset($g['name']) && $g['name'] !== '') ? (string) $g['name'] : $gid;
                        echo '<label><input type="checkbox" name="group_ids[]" value="' . e($gid) . '"' . (isset($savedIds[$gid]) ? ' checked' : '') . '> <span class="dw-gname">' . e($gname) . '</span></label>';
                    }
                }
                foreach ($savedIds as $gid => $gname) {
                    if (isset($seenG[$gid])) {
                        continue;
                    }
                    $label = $gname !== '' ? $gname : $gid;
                    echo '<label><input type="checkbox" name="group_ids[]" value="' . e($gid) . '" checked> <span class="dw-gname">' . e($label) . '</span></label>';
                }
                $savedGroupHtml = ob_get_clean();
                if (!$savedPhones) {
                    $savedPhones[] = '';
                }
                ?>
                <div style="grid-column:1 / -1">
                    <label><?php echo e($isEn ? 'Recipients' : 'المستلمين'); ?></label>
                    <div class="dw-acts" style="margin-top:6px">
                        <label class="dw-toggle">
                            <input type="checkbox" name="person_on" id="dwPersonOn" value="1" <?php echo ($savedPhones[0] !== '') ? 'checked' : ''; ?>>
                            <i></i>
                            <?php echo e($isEn ? 'This device only' : 'مستلم لهذا الجهاز'); ?>
                        </label>
                        <label class="dw-toggle">
                            <input type="checkbox" name="group_on" id="dwGroupOn" value="1" <?php echo $savedGroupHas ? 'checked' : ''; ?>>
                            <i></i>
                            <?php echo e($isEn ? 'Group' : 'كروب'); ?>
                        </label>
                    </div>
                </div>
                <div id="dwPhoneBox" style="grid-column:span 2;<?php echo ($savedPhones[0] === '') ? 'display:none' : ''; ?>">
                    <label><?php echo e($isEn ? 'Number' : 'رقم المستلم'); ?></label>
                    <div id="dwPhoneList">
                        <?php foreach ($savedPhones as $savedPhone): ?>
                            <div class="dw-phone-row<?php echo $savedPhone !== '' ? ' is-ok' : ''; ?>"><input class="dw-phone" name="phones[]" value="<?php echo e($savedPhone); ?>" placeholder="9647xxxxxxxxx"><span class="dw-wa"><?php echo $savedPhone !== '' ? '✓ متوفر واتساب' : ''; ?></span></div>
                        <?php endforeach; ?>
                    </div>
                    <button class="dw-add-one" type="button" id="dwAddPhone"><?php echo e($isEn ? 'Add recipient' : 'إضافة مستلم'); ?></button>
                </div>
                <div id="dwGroupBox" style="grid-column:span 2;<?php echo $savedGroupHas ? '' : 'display:none'; ?>">
                    <label><?php echo e($isEn ? 'Groups for this device' : 'كروبات هذا الجهاز فقط'); ?></label>
                    <div class="dw-groups" id="dwGroupList"><?php echo $savedGroupHtml; ?></div>
                </div>
                </div>
            </div>
            <div class="dw-acts">
                <label class="dw-toggle">
                    <input type="checkbox" name="active" value="1" <?php echo (!empty($pref['active']) || !empty($pref['group_jid']) || !empty($pref['phone'])) ? 'checked' : ''; ?>>
                    <i></i>
                    <?php echo e($isEn ? 'Alerts' : 'تفعيل الإشعار'); ?>
                </label>
                <span class="dw-acts-space"></span>
                <button class="dw-ops-btn dw-save" type="submit"><?php echo e($isEn ? 'Save' : 'حفظ'); ?></button>
            </div>
        </form>
        <form method="post" action="devices.php?tab=watch" id="dwImport" enctype="multipart/form-data" hidden>
            <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="import">
            <input type="file" name="excel" id="dwImportReal" accept=".xls,.xlsx,.csv">
        </form>
        <form method="post" action="devices.php?tab=watch" id="dwAct" onsubmit="return document.getElementById('dwActName').value!=='delete' || confirm('تأكيد حذف الجهاز؟');">
            <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" id="dwActName" value="delete">
        </form>
    </div>
    <table>
        <thead>
        <tr>
            <th><span class="dw-idx"><input type="checkbox" id="dwAll"> #</span></th>
            <th><?php echo e($isEn ? 'Device' : 'اسم الجهاز'); ?></th>
            <th>IP</th>
            <th><?php echo e($isEn ? 'Link' : 'الحالة'); ?></th>
            <th><?php echo e($isEn ? 'Watch' : 'مراقبة'); ?></th>
        </tr>
        </thead>
        <tbody>
        <?php
        $prevSite = null;
        $n = $offset;
        $ids = array();
        if (!$rows):
        ?>
            <tr><td colspan="5">
                <?php echo e($isEn ? 'No devices' : 'ماكو أجهزة'); ?>
                <div class="dw-empty-tools">
                    <a class="dw-ops-btn" data-no-wait="1" href="devices.php?tab=watch&export=template"><?php echo e($isEn ? 'Empty template' : 'قالب فارغ'); ?></a>
                </div>
            </td></tr>
        <?php endif;
        foreach ($rows as $r):
            $ids[] = (int) $r['id'];
            $siteName = isset($r['site']) ? trim((string) $r['site']) : '';
            if ($siteName !== $prevSite):
                $prevSite = $siteName;
                ?>
                <tr class="g"><td colspan="5"><?php echo e($siteName !== '' ? $siteName : ($isEn ? 'No site' : 'بدون سايت')); ?></td></tr>
            <?php endif;
            $n++;
            $showUp = device_watch_show_up($r);
            $stCls = $showUp === null ? '' : ($showUp === 1 ? 'on' : 'off');
            $seen = '';
            if ($stCls === 'off' && !empty($r['up_at'])) {
                $seenTs = strtotime((string) $r['up_at']);
                $seen = $seenTs ? date('Y-m-d H:i', $seenTs) : '';
            }
            ?>
            <tr data-id="<?php echo (int) $r['id']; ?>">
                <?php
                $rowInterval = (isset($r['interval_sec']) && $r['interval_sec'] !== null && $r['interval_sec'] !== '')
                    ? (int) $r['interval_sec']
                    : (int) (isset($pref['interval_sec']) ? $pref['interval_sec'] : 60);
                $rowTimeout = (isset($r['timeout_ms']) && $r['timeout_ms'] !== null && $r['timeout_ms'] !== '')
                    ? (int) $r['timeout_ms']
                    : (int) (isset($pref['timeout_ms']) ? $pref['timeout_ms'] : 1000);
                $rowGroupIds = array();
                $rowGroupNames = array();
                $rowOwnGroups = null;
                if (isset($r['notify_groups']) && $r['notify_groups'] !== null && $r['notify_groups'] !== '') {
                    $rowOwnGroups = json_decode((string) $r['notify_groups'], true);
                }
                $rowGroupSource = is_array($rowOwnGroups) ? $rowOwnGroups : device_watch_target_list($pref);
                foreach ($rowGroupSource as $rowG) {
                    if (!is_array($rowG) || empty($rowG['id']) || (isset($rowG['type']) && $rowG['type'] !== 'group')) {
                        continue;
                    }
                    $rowGroupIds[] = (string) $rowG['id'];
                    $rowGroupNames[] = !empty($rowG['name']) ? (string) $rowG['name'] : (string) $rowG['id'];
                }
                ?>
                <td><span class="dw-idx"><input type="checkbox" class="dw-pick" form="dwAct" name="ids[]" value="<?php echo (int) $r['id']; ?>" data-on="<?php echo !empty($r['enabled']) ? '1' : '0'; ?>" data-interval="<?php echo e(device_watch_interval_text($rowInterval)); ?>" data-timeout="<?php echo (int) $rowTimeout; ?>" data-phone="<?php $rowPhones = device_watch_device_phones($r); echo e($rowPhones ? $rowPhones[0] : ''); ?>" data-groups="<?php echo e(implode(',', $rowGroupIds)); ?>" data-group-names="<?php echo e(implode('، ', $rowGroupNames)); ?>"><span><?php echo (int) $n; ?></span></span></td>
                <td><a class="name" href="devices.php?tab=watch&edit=<?php echo (int) $r['id']; ?>"><?php echo e($r['name']); ?></a></td>
                <td class="ip"><a class="ip-go" href="http://<?php echo e($r['ip']); ?>" target="_blank" rel="noopener"><?php echo e($r['ip']); ?></a></td>
                <td><span class="dw-live <?php echo $stCls === 'on' ? 'is-on' : ($stCls === 'off' ? 'is-off' : ''); ?>" data-st="<?php echo (int) $r['id']; ?>"><b><?php echo $stCls === 'on' ? '🟢' : ($stCls === 'off' ? '🔴' : '⚪'); ?></b> <em><?php echo $stCls === 'on' ? 'Live' : ($stCls === 'off' ? 'Down' : '—'); ?></em><?php if ($seen !== ''): ?><small><?php echo e($seen); ?></small><?php endif; ?></span></td>
                <td>
                    <form method="post" action="devices.php?tab=watch" style="margin:0">
                        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                        <input type="hidden" name="action" value="toggle">
                        <input type="hidden" name="id" value="<?php echo (int) $r['id']; ?>">
                        <button class="sw<?php echo !empty($r['enabled']) ? ' on' : ''; ?>" type="submit" title="<?php echo e(!empty($r['enabled']) ? ($isEn ? 'On' : 'شغالة') : ($isEn ? 'Off' : 'متوقفة')); ?>"><i></i></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
    $qBit = $q !== '' ? ('&q=' . rawurlencode($q)) : '';
    $perBit = ($perRaw !== '15') ? ('&per_page=' . rawurlencode($perRaw)) : '';
    ?>
    <div class="dw-page">
        <div class="dw-sizes">
            <?php foreach ($perAllowed as $choice): ?>
                <a class="pager-n<?php echo (!$showAll && (int) $perRaw === (int) $choice) ? ' is-on' : ''; ?>" href="devices.php?tab=watch&per_page=<?php echo (int) $choice . $qBit; ?>"><?php echo (int) $choice; ?></a>
            <?php endforeach; ?>
            <a class="pager-n<?php echo $showAll ? ' is-on' : ''; ?>" href="devices.php?tab=watch&per_page=all<?php echo $qBit; ?>"><?php echo e($isEn ? 'All' : 'الكل'); ?></a>
        </div>
        <div class="dw-pages">
            <?php if ($page > 1): ?>
                <a class="pager-n" href="devices.php?tab=watch&page=<?php echo (int) ($page - 1) . $perBit . $qBit; ?>">&lsaquo;</a>
            <?php else: ?>
                <span class="pager-n is-off">&lsaquo;</span>
            <?php endif; ?>
            <span class="pager-n is-on"><?php echo (int) $page; ?></span>
            <?php if ($page < $pages): ?>
                <a class="pager-n" href="devices.php?tab=watch&page=<?php echo (int) ($page + 1) . $perBit . $qBit; ?>">&rsaquo;</a>
            <?php else: ?>
                <span class="pager-n is-off">&rsaquo;</span>
            <?php endif; ?>
        </div>
    </div>
</div>
<div class="dw-time" id="dwTime" hidden>
    <form method="post" action="devices.php?tab=watch" id="dwTimeForm">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="set_time">
        <input type="hidden" name="field" id="dwTimeField" value="interval">
        <div id="dwTimeIds"></div>
        <b id="dwTimeTitle">Interval</b>
        <label><?php echo e($isEn ? 'Current' : 'القديم'); ?>
            <input class="ip" id="dwTimeOld" value="" readonly>
        </label>
                <label><?php echo e($isEn ? 'New' : 'الجديد'); ?>
                    <input class="ip" name="value" id="dwTimeVal" value="" autocomplete="off">
                </label>
                <div class="dw-time-mark" id="dwTimeMark"></div>
        <div class="dw-acts">
            <button class="dw-ops-btn dw-save" type="submit"><?php echo e($isEn ? 'Save' : 'حفظ'); ?></button>
            <button class="dw-del" type="button" id="dwTimeClose"><?php echo e($isEn ? 'Close' : 'إغلاق'); ?></button>
        </div>
    </form>
</div>
<?php $opsGroups = device_watch_groups($config, device_watch_session_for($pdo, $uid), false); ?>
<div class="dw-time dw-pick-groups" id="dwPickGroups" hidden>
    <form method="post" action="devices.php?tab=watch" id="dwGroupPickForm">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="set_groups">
        <div id="dwPickGroupIds"></div>
        <b><?php echo e($isEn ? 'Groups for the selection' : 'كروب للمحدد فقط'); ?></b>
        <label><?php echo e($isEn ? 'Current' : 'القديم'); ?>
            <input class="ip" id="dwPickGroupOld" value="" readonly>
        </label>
        <div class="dw-groups" id="dwPickGroupList">
            <?php if (!$opsGroups): ?>
                <span class="meta"><?php echo e($isEn ? 'Groups are still loading. Refresh the page.' : 'الكروبات لسا ما تحملت. حدّث الصفحة.'); ?></span>
            <?php else: ?>
                <?php foreach ($opsGroups as $opsG): ?>
                    <?php if (empty($opsG['id'])) { continue; } ?>
                    <label><input type="checkbox" name="group_ids[]" value="<?php echo e($opsG['id']); ?>"> <span class="dw-gname"><?php echo e(!empty($opsG['name']) ? $opsG['name'] : $opsG['id']); ?></span></label>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <div class="dw-acts">
            <button class="dw-ops-btn dw-save" type="submit"><?php echo e($isEn ? 'Save' : 'حفظ'); ?></button>
            <button class="dw-del" type="button" id="dwPickGroupClose"><?php echo e($isEn ? 'Close' : 'إغلاق'); ?></button>
        </div>
    </form>
</div>
<script>
(function () {
  var btn = document.getElementById('dwOpsBtn');
  var menu = document.getElementById('dwMenu');
  var menuAdd = document.getElementById('dwMenuAdd');
  var menuEdit = document.getElementById('dwMenuEdit');
  var menuTog = document.getElementById('dwMenuTog');
  var menuDel = document.getElementById('dwMenuDel');
  var menuInterval = document.getElementById('dwMenuInterval');
  var menuTimeout = document.getElementById('dwMenuTimeout');
  var menuPhone = document.getElementById('dwMenuPhone');
  var menuGroup = document.getElementById('dwMenuGroup');
  var pickGroups = document.getElementById('dwPickGroups');
  var pickGroupIds = document.getElementById('dwPickGroupIds');
  var pickGroupOld = document.getElementById('dwPickGroupOld');
  var pickGroupList = document.getElementById('dwPickGroupList');
  var timeBox = document.getElementById('dwTime');
  var timeField = document.getElementById('dwTimeField');
  var timeOld = document.getElementById('dwTimeOld');
  var timeVal = document.getElementById('dwTimeVal');
  var timeTitle = document.getElementById('dwTimeTitle');
  var timeIds = document.getElementById('dwTimeIds');
  var actForm = document.getElementById('dwAct');
  var actName = document.getElementById('dwActName');
  function picks() {
    return Array.prototype.slice.call(document.querySelectorAll('.dw-pick:checked'));
  }
  function paintMenu() {
    var boxes = picks();
    if (menuAdd) menuAdd.hidden = boxes.length !== 0;
    if (menuDel) menuDel.hidden = boxes.length < 1;
    if (menuInterval) menuInterval.hidden = boxes.length < 1;
    if (menuPhone) menuPhone.hidden = boxes.length < 1;
    if (menuGroup) menuGroup.hidden = boxes.length < 1;
    if (menuTimeout) menuTimeout.hidden = boxes.length < 1;
    if (menuEdit) menuEdit.hidden = boxes.length !== 1;
    if (menuTog) {
      menuTog.hidden = boxes.length !== 1;
      if (boxes.length === 1) {
        var on = boxes[0].getAttribute('data-on') === '1';
        menuTog.textContent = on ? 'تعطيل' : 'تفعيل';
        menuTog.setAttribute('data-act', on ? 'disable' : 'enable');
      }
    }
  }
  if (btn && menu) {
    btn.addEventListener('click', function (e) {
      e.stopPropagation();
      paintMenu();
      menu.hidden = !menu.hidden;
    });
    document.addEventListener('click', function (e) {
      if (!menu.contains(e.target) && e.target !== btn) menu.hidden = true;
    });
  }
  if (menuAdd) {
    menuAdd.addEventListener('click', function () {
      window.location.href = 'devices.php?tab=watch&new=1';
    });
  }
  if (menuEdit) {
    menuEdit.addEventListener('click', function () {
      var boxes = picks();
      if (boxes.length !== 1) return;
      window.location.href = 'devices.php?tab=watch&edit=' + encodeURIComponent(boxes[0].value);
    });
  }
  function runAct(name, ask) {
    var boxes = picks();
    if (!boxes.length || !actForm || !actName) return;
    if (ask && !confirm(ask)) return;
    actName.value = name;
    actForm.submit();
  }
  function oldTime(kind) {
    var boxes = picks();
    var key = kind === 'phone' ? 'data-phone' : (kind === 'timeout' ? 'data-timeout' : 'data-interval');
    var first = boxes.length ? (boxes[0].getAttribute(key) || '') : '';
    var same = true;
    boxes.forEach(function (box) {
      if ((box.getAttribute(key) || '') !== first) same = false;
    });
    return same ? first : null;
  }
  function openTime(kind) {
    var boxes = picks();
    if (!boxes.length || !timeBox || !timeIds) return;
    menu.hidden = true;
    timeField.value = kind === 'phone' ? 'phone' : (kind === 'timeout' ? 'timeout' : 'interval');
    timeTitle.textContent = kind === 'phone' ? 'مستلم للمحدد فقط' : (kind === 'timeout' ? 'Timeout' : 'Interval');
    var current = oldTime(kind);
    if (timeOld) {
      if (current === null) timeOld.value = 'قيم مختلفة';
      else if (current === '') timeOld.value = kind === 'phone' ? 'ماكو رقم' : '—';
      else timeOld.value = current;
    }
    timeVal.value = '';
    timeVal.placeholder = kind === 'phone' ? '9647xxxxxxxxx' : (kind === 'timeout' ? '1000' : '00:01:00');
    timeIds.innerHTML = '';
    boxes.forEach(function (box) {
      var h = document.createElement('input');
      h.type = 'hidden';
      h.name = 'ids[]';
      h.value = box.value;
      timeIds.appendChild(h);
    });
    if (timeBox.parentNode !== document.body) document.body.appendChild(timeBox);
    timeBox.hidden = false;
    try { timeVal.focus(); } catch (err) {}
    paintTimePhone();
  }
  var timeMark = document.getElementById('dwTimeMark');
  function paintTimePhone() {
    if (!timeMark || !timeVal || !timeField) return;
    if (timeField.value !== 'phone') {
      timeMark.textContent = '';
      timeMark.className = 'dw-time-mark';
      return;
    }
    var phone = (timeVal.value || '').replace(/\D+/g, '');
    if (phone.length < 10) {
      timeMark.textContent = '';
      timeMark.className = 'dw-time-mark';
      return;
    }
    timeMark.textContent = 'يتحقق…';
    timeMark.className = 'dw-time-mark';
    fetch('devices.php?tab=watch&ajax=check_phone&phone=' + encodeURIComponent(phone), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d && d.exists) {
          timeMark.textContent = '✓ متوفر واتساب';
          timeMark.className = 'dw-time-mark is-ok';
        } else {
          timeMark.textContent = '✕ ما يتوفر واتساب';
          timeMark.className = 'dw-time-mark is-bad';
        }
      })
      .catch(function () {
        timeMark.textContent = '';
      });
  }
  if (timeVal) {
    timeVal.addEventListener('input', function () {
      clearTimeout(timeVal._wait);
      timeVal._wait = setTimeout(paintTimePhone, 500);
    });
    timeVal.addEventListener('blur', paintTimePhone);
  }
  if (menuInterval) menuInterval.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); openTime('interval'); });
  if (menuTimeout) menuTimeout.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); openTime('timeout'); });
  if (menuPhone) menuPhone.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); openTime('phone'); });
  function openGroups() {
    var boxes = picks();
    if (!boxes.length || !pickGroups || !pickGroupIds || !pickGroupList) return;
    menu.hidden = true;
    var first = boxes[0].getAttribute('data-groups') || '';
    var firstName = boxes[0].getAttribute('data-group-names') || '';
    var same = true;
    boxes.forEach(function (box) {
      if ((box.getAttribute('data-groups') || '') !== first) same = false;
    });
    if (pickGroupOld) {
      if (!same) pickGroupOld.value = 'قيم مختلفة';
      else if (firstName === '') pickGroupOld.value = 'ماكو كروب';
      else pickGroupOld.value = firstName;
    }
    var chosen = {};
    if (same && first !== '') {
      first.split(',').forEach(function (id) { if (id) chosen[id] = 1; });
    }
    pickGroupList.querySelectorAll('input[name="group_ids[]"]').forEach(function (box) {
      box.checked = !!chosen[box.value];
    });
    pickGroupIds.innerHTML = '';
    boxes.forEach(function (box) {
      var h = document.createElement('input');
      h.type = 'hidden';
      h.name = 'ids[]';
      h.value = box.value;
      pickGroupIds.appendChild(h);
    });
    if (pickGroups.parentNode !== document.body) document.body.appendChild(pickGroups);
    pickGroups.hidden = false;
  }
  if (menuGroup) menuGroup.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); openGroups(); });
  var pickGroupClose = document.getElementById('dwPickGroupClose');
  if (pickGroupClose && pickGroups) pickGroupClose.addEventListener('click', function () { pickGroups.hidden = true; });
  var timeClose = document.getElementById('dwTimeClose');
  if (timeClose && timeBox) timeClose.addEventListener('click', function () { timeBox.hidden = true; });
  if (menuDel) menuDel.addEventListener('click', function (e) {
    e.preventDefault();
    e.stopPropagation();
    runAct('delete', 'تأكيد حذف الجهاز؟');
  });
  if (menuTog) menuTog.addEventListener('click', function () { runAct(menuTog.getAttribute('data-act') || 'disable', ''); });
  var importPick = document.getElementById('dwImportFile');
  var importReal = document.getElementById('dwImportReal');
  var importForm = document.getElementById('dwImport');
  if (importPick && importReal && importForm) {
    importPick.addEventListener('change', function () {
      if (!importPick.files || !importPick.files.length) return;
      var dt = new DataTransfer();
      dt.items.add(importPick.files[0]);
      importReal.files = dt.files;
      importForm.submit();
    });
  }
  var all = document.getElementById('dwAll');
  if (all) {
    all.addEventListener('change', function () {
      document.querySelectorAll('.dw-pick').forEach(function (box) { box.checked = all.checked; });
    });
  }
  var personOn = document.getElementById('dwPersonOn');
  var groupOn = document.getElementById('dwGroupOn');
  var phoneBox = document.getElementById('dwPhoneBox');
  var groupBox = document.getElementById('dwGroupBox');
  function syncRecv() {
    if (phoneBox) phoneBox.style.display = (personOn && personOn.checked) ? '' : 'none';
    if (groupBox) groupBox.style.display = (groupOn && groupOn.checked) ? '' : 'none';
  }
  var fold = document.getElementById('dwFold');
  var foldBtn = document.getElementById('dwFoldBtn');
  if (fold && foldBtn) {
    foldBtn.addEventListener('click', function () {
      var open = fold.classList.toggle('is-open');
      foldBtn.textContent = open ? (foldBtn.getAttribute('data-hide') || '') : (foldBtn.getAttribute('data-show') || '');
    });
  }
  if (personOn) personOn.addEventListener('change', syncRecv);
  if (groupOn) groupOn.addEventListener('change', syncRecv);
  syncRecv();
  (function () {
    var inp = document.getElementById('dwSite');
    var box = document.getElementById('dwSiteSug');
    if (!inp || !box) return;
    var sites = <?php echo json_encode(array_values($siteHints), JSON_UNESCAPED_UNICODE); ?>;
    if (!sites || !sites.length) return;
    var active = -1;
    function norm(s) {
      return String(s || '').toLowerCase().replace(/\s+/g, ' ').trim();
    }
    function closeSug() {
      box.classList.remove('is-open');
      box.hidden = true;
      box.innerHTML = '';
      active = -1;
    }
    function openSug(items) {
      box.innerHTML = '';
      active = -1;
      if (!items.length) {
        closeSug();
        return;
      }
      items.slice(0, 12).forEach(function (name, idx) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = name;
        btn.setAttribute('data-i', String(idx));
        btn.addEventListener('mousedown', function (e) {
          e.preventDefault();
          inp.value = name;
          closeSug();
          inp.focus();
        });
        box.appendChild(btn);
      });
      box.hidden = false;
      box.classList.add('is-open');
    }
    function filterSites() {
      var q = norm(inp.value);
      if (!q) {
        closeSug();
        return;
      }
      var word = q.split(' ')[0];
      var hits = [];
      sites.forEach(function (s) {
        var n = norm(s);
        if (n.indexOf(word) === 0 || n.indexOf(q) !== -1) hits.push(s);
      });
      hits.sort(function (a, b) {
        var an = norm(a);
        var bn = norm(b);
        var as = an.indexOf(word) === 0 ? 0 : 1;
        var bs = bn.indexOf(word) === 0 ? 0 : 1;
        if (as !== bs) return as - bs;
        return an.localeCompare(bn);
      });
      openSug(hits);
    }
    inp.addEventListener('input', filterSites);
    inp.addEventListener('focus', filterSites);
    inp.addEventListener('keydown', function (e) {
      var buttons = box.querySelectorAll('button');
      if (!buttons.length || box.hidden) return;
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        active = Math.min(buttons.length - 1, active + 1);
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        active = Math.max(0, active - 1);
      } else if (e.key === 'Enter' && active >= 0 && buttons[active]) {
        e.preventDefault();
        inp.value = buttons[active].textContent;
        closeSug();
        return;
      } else if (e.key === 'Escape') {
        closeSug();
        return;
      } else {
        return;
      }
      Array.prototype.forEach.call(buttons, function (b, i) {
        b.classList.toggle('is-on', i === active);
      });
    });
    inp.addEventListener('blur', function () {
      setTimeout(closeSug, 120);
    });
  })();
  var addPhone = document.getElementById('dwAddPhone');
  var phoneList = document.getElementById('dwPhoneList');
  function paintPhone(input, state) {
    var row = input && input.parentNode;
    if (!row) return;
    var mark = row.querySelector('.dw-wa');
    row.classList.remove('is-ok', 'is-bad');
    if (state === 'wait') {
      if (mark) mark.textContent = 'يتحقق…';
    } else if (state === 'ok') {
      row.classList.add('is-ok');
      if (mark) mark.textContent = '✓ متوفر واتساب';
    } else if (state === 'bad') {
      row.classList.add('is-bad');
      if (mark) mark.textContent = '✕ ما يتوفر واتساب';
    } else if (mark) {
      mark.textContent = '';
    }
  }
  function checkPhone(input) {
    var phone = (input.value || '').replace(/\D+/g, '');
    if (phone.length < 10) {
      paintPhone(input, '');
      return;
    }
    paintPhone(input, 'wait');
    fetch('devices.php?tab=watch&ajax=check_phone&phone=' + encodeURIComponent(phone), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) { paintPhone(input, d && d.exists ? 'ok' : 'bad'); })
      .catch(function () { paintPhone(input, ''); });
  }
  function bindPhone(input) {
    if (!input || input.getAttribute('data-bound')) return;
    input.setAttribute('data-bound', '1');
    var wait = null;
    input.addEventListener('input', function () {
      paintPhone(input, '');
      clearTimeout(wait);
      wait = setTimeout(function () { checkPhone(input); }, 500);
    });
    input.addEventListener('blur', function () { checkPhone(input); });
  }
  if (phoneList) {
    phoneList.querySelectorAll('.dw-phone').forEach(bindPhone);
  }
  if (addPhone && phoneList) {
    addPhone.addEventListener('click', function () {
      var row = document.createElement('div');
      row.className = 'dw-phone-row';
      row.innerHTML = '<input class="dw-phone" name="phones[]" value="" placeholder="9647xxxxxxxxx"><span class="dw-wa"></span>';
      bindPhone(row.querySelector('.dw-phone'));
      phoneList.appendChild(row);
    });
  }
  var list = document.getElementById('dwGroupList');
  if (list) {
    fetch('devices.php?tab=watch&ajax=groups', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.groups || !d.groups.length) return;
        var have = {};
        list.querySelectorAll('input[name="group_ids[]"]').forEach(function (box) { have[box.value] = 1; });
        var extra = false;
        d.groups.forEach(function (g) { if (g && g.id && !have[g.id]) extra = true; });
        if (!extra) return;
        var picked = {};
        list.querySelectorAll('input[name="group_ids[]"]').forEach(function (box) {
          if (box.checked) picked[box.value] = 1;
        });
        list.innerHTML = '';
        d.groups.forEach(function (g) {
          var lab = document.createElement('label');
          var box = document.createElement('input');
          box.type = 'checkbox';
          box.name = 'group_ids[]';
          box.value = g.id;
          if (picked[g.id]) box.checked = true;
          lab.appendChild(box);
          var name = document.createElement('span');
          name.className = 'dw-gname';
          name.textContent = g.name || g.id;
          lab.appendChild(name);
          list.appendChild(lab);
        });
      })
      .catch(function () {});
  }
})();
</script>
<div class="dw-log" id="dwLog" hidden>
  <div class="dw-log-card">
    <h3 id="dwLogTitle"></h3>
    <div class="dw-log-list" id="dwLogList"></div>
    <button class="dw-ops-btn" type="button" id="dwLogClose"><?php echo e($isEn ? 'Close' : 'إغلاق'); ?></button>
  </div>
</div>
<script>
(function () {
  var ids = <?php echo json_encode(isset($ids) ? $ids : array()); ?>;
  var logEmpty = <?php echo json_encode($isEn ? 'No log yet' : 'ماكو سجل بعد'); ?>;
  var logOn = <?php echo json_encode($isEn ? 'Up' : 'اشتغال'); ?>;
  var logOff = <?php echo json_encode($isEn ? 'Down' : 'انطفاء'); ?>;
  var logNow = <?php echo json_encode($isEn ? 'ongoing' : 'مستمر'); ?>;
  function paint(rows) {
    (rows || []).forEach(function (r) {
      var dot = document.querySelector('[data-st="' + r.id + '"]');
      if (!dot) return;
      var known = !(r.up === null || typeof r.up === 'undefined');
      var on = known && parseInt(r.up, 10) === 1;
      dot.className = 'dw-live' + (known ? (on ? ' is-on' : ' is-off') : '');
      var emo = dot.querySelector('b');
      if (emo) emo.textContent = known ? (on ? '🟢' : '🔴') : '⚪';
      var word = dot.querySelector('em');
      if (word) word.textContent = known ? (on ? 'Live' : 'Down') : '—';
      var when = dot.querySelector('small');
      if (!on && r.seen) {
        if (!when) {
          when = document.createElement('small');
          dot.appendChild(when);
        }
        when.textContent = r.seen;
      } else if (when) {
        when.parentNode.removeChild(when);
      }
    });
  }
  var tickBusy = false;
  function tick(force) {
    if (!ids.length || tickBusy) return;
    if (!force && document.hidden) return;
    tickBusy = true;
    if (force && window.appBusySet) window.appBusySet();
    var url = 'devices.php?tab=watch&ajax=tick&ids=' + encodeURIComponent(ids.join(','));
    if (force) url += '&force=1';
    fetch(url, { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) { if (d && d.rows) paint(d.rows); })
      .catch(function () {})
      .then(function () {
        tickBusy = false;
        if (force && window.appBusyDone) window.appBusyDone();
      });
  }
  var refreshBtn = document.getElementById('dwRefresh');
  if (refreshBtn) refreshBtn.addEventListener('click', function () { tick(true); });
  var logBox = document.getElementById('dwLog');
  var logTitle = document.getElementById('dwLogTitle');
  var logList = document.getElementById('dwLogList');
  var logId = 0;
  function paintLog(d) {
    if (!logList) return;
    if (logTitle) logTitle.textContent = (d && d.name) ? d.name : '';
    logList.innerHTML = '';
    var rows = (d && d.rows) ? d.rows : [];
    if (!rows.length) {
      var empty = document.createElement('div');
      empty.className = 'dw-log-row';
      empty.textContent = logEmpty;
      logList.appendChild(empty);
      return;
    }
    rows.forEach(function (row) {
      var line = document.createElement('div');
      var on = parseInt(row.state, 10) === 1;
      line.className = 'dw-log-row ' + (on ? 'is-on' : 'is-off');
      var b = document.createElement('b');
      b.textContent = on ? logOn : logOff;
      var span = document.createElement('span');
      span.textContent = (row.start || '') + (row.end ? (' → ' + row.end) : '');
      var em = document.createElement('em');
      em.textContent = row.open ? (logNow + ' ' + (row.dur || '')) : (row.dur || '');
      line.appendChild(b);
      line.appendChild(span);
      line.appendChild(em);
      logList.appendChild(line);
    });
  }
  function loadLog() {
    if (!logId) return;
    fetch('devices.php?tab=watch&ajax=log&id=' + logId, { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(paintLog)
      .catch(function () {});
  }
  function openLog(id) {
    logId = parseInt(id, 10) || 0;
    if (!logBox || !logId) return;
    if (logBox.parentNode !== document.body) document.body.appendChild(logBox);
    logBox.hidden = false;
    loadLog();
  }
  document.querySelectorAll('.dw-log-open').forEach(function (btn) {
    btn.addEventListener('click', function () { openLog(btn.getAttribute('data-id')); });
  });
  var logClose = document.getElementById('dwLogClose');
  if (logClose) logClose.addEventListener('click', function () { logId = 0; if (logBox) logBox.hidden = true; });
  if (logBox) logBox.addEventListener('click', function (ev) { if (ev.target === logBox) { logId = 0; logBox.hidden = true; } });
  function live() {
    if (!ids.length || document.hidden) return;
    fetch('devices.php?tab=watch&ajax=live&ids=' + encodeURIComponent(ids.join(',')), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) { if (d && d.rows) paint(d.rows); })
      .catch(function () {});
    if (logId && logBox && !logBox.hidden) loadLog();
  }
  setTimeout(function () { tick(false); }, 400);
  setInterval(function () { tick(false); }, 15000);
  setInterval(live, 5000);
})();
</script>
<?php
render_footer();
