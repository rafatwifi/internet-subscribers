<?php

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login();

if (isset($_GET['ajax']) && (string) $_GET['ajax'] === 'wa_notice') {
    $meNotice = function_exists('current_admin') ? current_admin() : null;
    $aidNotice = ($meNotice && !empty($meNotice['id'])) ? (int) $meNotice['id'] : 0;
    $notice = function_exists('wa_resend_take_notice') ? wa_resend_take_notice($aidNotice) : null;
    $pending = function_exists('wa_resend_pending') ? wa_resend_pending($aidNotice) : 0;
    if (is_array($notice) && isset($_SESSION['wa_resend_wait'])) {
        unset($_SESSION['wa_resend_wait']);
    }
    if (function_exists('app_session_close')) {
        app_session_close();
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $out = array('ok' => true, 'pending' => (int) $pending);
    if (is_array($notice)) {
        $out['notice'] = $notice;
    }
    echo json_encode($out);
    exit;
}

if (isset($_GET['ajax']) && (string) $_GET['ajax'] === 'log_ring') {
    $rawIds = isset($_GET['ids']) ? (string) $_GET['ids'] : '';
    $ids = array();
    foreach (explode(',', $rawIds) as $part) {
        $id = (int) $part;
        if ($id > 0) {
            $ids[$id] = $id;
        }
        if (count($ids) >= 40) {
            break;
        }
    }
    $whereRing = '1=0';
    if ($ids) {
        $whereRing = 'm.id IN (' . implode(',', array_map('intval', $ids)) . ')';
        $mineSess = function_exists('whatsapp_session_id') ? whatsapp_session_id() : '';
        $scopeRing = ($mineSess !== '' && $mineSess !== 'default'
            && function_exists('whatsapp_log_uses_parent_scope') && whatsapp_log_uses_parent_scope()
            && function_exists('whatsapp_log_scope_sql'))
            ? whatsapp_log_scope_sql('s')
            : '';
        if (strpos($scopeRing, '1=0') !== false) {
            $scopeRing = '';
        }
        if ($scopeRing !== '') {
            $whereRing .= ' AND m.subscriber_id IS NOT NULL' . $scopeRing;
        }
        if (function_exists('message_log_tenant_sql')) {
            $whereRing .= message_log_tenant_sql('m', 's');
        }
    }
    if (function_exists('app_session_close')) {
        app_session_close();
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $out = array('ok' => true, 'rows' => array());
    if ($ids && isset($pdo)) {
        if (function_exists('ensure_message_log_extra')) {
            ensure_message_log_extra($pdo);
        }
        // فك التعليق وأعد المحاولة لما واتساب متصل فعلياً — حتى ما يضل السبنر يفرفر
        global $config;
        if (function_exists('wa_retry_release') && isset($config)) {
            try {
                wa_retry_release($pdo, $config);
            } catch (Exception $e) {
            }
        }
        if (function_exists('wa_retry_due_batch') && isset($config)) {
            try {
                // رسالة واحدة لكل نبضة — التباعد يحمي من حظر واتساب
                wa_retry_due_batch($pdo, $config, 1);
            } catch (Exception $e) {
            }
        }
        try {
            $q = $pdo->query(
                'SELECT m.id, m.success, m.subscriber_id, m.queued_at, m.next_retry_at, m.retry_hold
                 FROM message_logs m
                 LEFT JOIN subscribers s ON s.id = m.subscriber_id
                 WHERE ' . $whereRing
            );
            $ringRows = $q ? $q->fetchAll() : array();
            $settled = function_exists('message_logs_resolved_map') ? message_logs_resolved_map($pdo, $ringRows) : array();
            foreach ($ringRows as $row) {
                $rid = (int) $row['id'];
                if (!empty($row['success'])) {
                    $out['rows'][(string) $rid] = array('kind' => 'ok', 'label' => 'تم');
                    continue;
                }
                if (!empty($settled[$rid]) || (isset($row['retry_hold']) && (string) $row['retry_hold'] === 'dup')) {
                    $out['rows'][(string) $rid] = array('kind' => 'settled', 'label' => 'تمت المعالجة');
                    continue;
                }
                $pack = function_exists('message_log_live_pack') ? message_log_live_pack($row, 'ar') : array('kind' => 'fail', 'label' => 'فشل');
                $out['rows'][(string) $rid] = $pack;
            }
        } catch (Exception $e) {
        }
    }
    echo json_encode($out);
    exit;
}

$mode = isset($_GET['mode']) ? (string) $_GET['mode'] : 'send';
$filter = isset($_GET['filter']) ? (string) $_GET['filter'] : 'overdue';
// توافق مع الروابط القديمة: ?mode=debt|days|overdue
if (in_array($mode, array('debt', 'days', 'overdue'), true)) {
    $filter = $mode;
    $mode = 'send';
}
if (!in_array($mode, array('send', 'log', 'templates', 'schedule'), true)) {
    $mode = 'send';
}
if ($mode === 'schedule' && (!function_exists('user_can') || !user_can('settings'))) {
    $mode = 'send';
}
if (!in_array($filter, array('debt', 'days', 'overdue'), true)) {
    $filter = 'overdue';
}

$logQ = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
$logType = isset($_GET['type']) ? trim((string) $_GET['type']) : '';
$logStatus = isset($_GET['status']) ? (string) $_GET['status'] : '';
if ($logStatus !== '0' && $logStatus !== '1') {
    $logStatus = '';
}
$logPage = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
$logSize = isset($_GET['n']) ? (string) $_GET['n'] : 'all';
if ($logSize === '40') {
    $logPerPage = 40;
} elseif ($logSize === '100') {
    $logPerPage = 100;
} else {
    $logSize = 'all';
    $logPerPage = 5000;
}

$daysMax = isset($_GET['days']) ? (int) $_GET['days'] : 7;
if ($daysMax < 0) {
    $daysMax = 0;
}

$afterDays = unpaid_remind_after_days($config);

$tplOn = function ($case, $fallbackKey) use ($config) {
    $key = function_exists('wa_case_template_key') ? wa_case_template_key($config, $case) : $fallbackKey;
    if ($key === '') {
        $key = $fallbackKey;
    }
    if (function_exists('wa_template_is_on') && !wa_template_is_on($config, $key)) {
        return array($key, false);
    }
    return array($key, true);
};
list($debtKey, $debtOn) = $tplOn('debt_remind', 'debt_remind');
list($daysKey, $daysOn) = $tplOn('days_left', 'days_left');
list($overKey, $overOn) = $tplOn('unpaid_overdue', 'unpaid_overdue');

$defaultDebtTpl = '';
if ($debtOn) {
    if (isset($config['templates'][$debtKey]) && trim((string) $config['templates'][$debtKey]) !== '') {
        $defaultDebtTpl = (string) $config['templates'][$debtKey];
    } else {
        $defaultDebtTpl = 'السلام عليكم {name} يرجى تسديد الديون البالغة {debt} لتجنب قطع الخدمة';
    }
}

$defaultDaysTpl = '';
if ($daysOn) {
    if (isset($config['templates'][$daysKey]) && trim((string) $config['templates'][$daysKey]) !== '') {
        $defaultDaysTpl = (string) $config['templates'][$daysKey];
    } else {
        $defaultDaysTpl = 'السلام عليكم {name} تبقى لديك {days} يوم على الاشتراك ({package})';
    }
}

$defaultOverdueTpl = '';
if ($overOn) {
    if (isset($config['templates'][$overKey]) && trim((string) $config['templates'][$overKey]) !== '') {
        $defaultOverdueTpl = (string) $config['templates'][$overKey];
    } else {
        $defaultOverdueTpl = "السلام عليكم {name}\nمضى على تفعيل خطك {days_passed} أيام\nيرجى تسديد الديون البالغة {debt}\nوبعكسه سيتم إيقاف الخدمة";
    }
}

$previewMsg = isset($_GET['msg']) ? (string) $_GET['msg'] : '';
if ($previewMsg === '') {
    if ($filter === 'debt') {
        $previewMsg = $defaultDebtTpl;
    } elseif ($filter === 'days') {
        $previewMsg = $defaultDaysTpl;
    } else {
        $previewMsg = $defaultOverdueTpl;
    }
}
$agentScopeSql = function_exists('subscriber_agent_scope_sql') ? subscriber_agent_scope_sql('s') : '';

function messages_log_back_url()
{
    $redir = 'messages.php?mode=log';
    $rq = trim((string) post('q', ''));
    if ($rq !== '') {
        $redir .= '&q=' . rawurlencode($rq);
    }
    $rt = trim((string) post('type', ''));
    if ($rt !== '') {
        $redir .= '&type=' . rawurlencode($rt);
    }
    $rs = (string) post('status', '');
    if ($rs === '0' || $rs === '1') {
        $redir .= '&status=' . $rs;
    }
    $rp = (int) post('page', '1');
    if ($rp > 1) {
        $redir .= '&page=' . $rp;
    }
    return $redir;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf(post('csrf'))) {
        flash('error', $lang === 'en' ? 'Invalid request' : 'طلب غير صالح');
        redirect('messages.php');
    }

    $action = post('action');

    if ($action === 'save_templates') {
        $caseKeys = array(
            'activation_cash', 'activation_credit', 'activation_debts', 'activation_credit_debts',
            'debt_created', 'payment_ok', 'debt_remind', 'reminder_auto', 'days_left',
            'expiry_soon', 'schedule_cut', 'card_transfer', 'card_pull',
            'account_created', 'auto_activate_on',
            'device_watch_up', 'device_watch_down', 'device_watch_new'
        );

        $keysIn = isset($_POST['tpl_key']) && is_array($_POST['tpl_key']) ? $_POST['tpl_key'] : array();
        $labelsIn = isset($_POST['tpl_label']) && is_array($_POST['tpl_label']) ? $_POST['tpl_label'] : array();
        $bodiesIn = isset($_POST['tpl_body']) && is_array($_POST['tpl_body']) ? $_POST['tpl_body'] : array();
        $onIn = isset($_POST['tpl_on']) && is_array($_POST['tpl_on']) ? $_POST['tpl_on'] : array();

        $catalog = array();
        $n = max(count($keysIn), count($labelsIn), count($bodiesIn));
        for ($i = 0; $i < $n; $i++) {
            $rawKey = isset($keysIn[$i]) ? (string) $keysIn[$i] : '';
            $label = isset($labelsIn[$i]) ? trim((string) $labelsIn[$i]) : '';
            $body = isset($bodiesIn[$i]) ? (string) $bodiesIn[$i] : '';
            $key = function_exists('wa_sanitize_tpl_key') ? wa_sanitize_tpl_key($rawKey) : preg_replace('/[^a-z0-9_]/', '', strtolower($rawKey));
            $postedKey = $key;
            if ($key === '' && $label !== '') {
                $slug = function_exists('wa_sanitize_tpl_key') ? wa_sanitize_tpl_key($label) : '';
                if ($slug === '') {
                    $slug = 'tpl_' . substr(md5($label . '|' . $i . '|' . microtime(true)), 0, 8);
                }
                $key = $slug;
            }
            if ($key === '') {
                continue;
            }
            if ($label === '') {
                $label = $key;
            }
            // Avoid collisions: keep first, rename later duplicates.
            $base = $key;
            $suffix = 2;
            while (isset($catalog[$key])) {
                $key = $base . '_' . $suffix;
                $suffix++;
                if ($suffix > 50) {
                    $key = $base . '_' . substr(md5(uniqid('', true)), 0, 6);
                    break;
                }
            }
            $catalog[$key] = array(
                'label' => $label,
                'body' => $body,
                'on' => (!empty($onIn[$postedKey]) || !empty($onIn[$key])) ? 1 : 0,
            );
        }

        // Optional single "add new" fields.
        $newLabel = trim((string) post('tpl_new_label', ''));
        $newBody = (string) post('tpl_new_body', '');
        $newKeyRaw = trim((string) post('tpl_new_key', ''));
        if ($newLabel !== '' || trim($newBody) !== '') {
            $nk = function_exists('wa_sanitize_tpl_key') ? wa_sanitize_tpl_key($newKeyRaw !== '' ? $newKeyRaw : $newLabel) : '';
            if ($nk === '') {
                $nk = 'tpl_' . substr(md5($newLabel . microtime(true)), 0, 8);
            }
            $base = $nk;
            $suffix = 2;
            while (isset($catalog[$nk])) {
                $nk = $base . '_' . $suffix;
                $suffix++;
            }
            $catalog[$nk] = array(
                'label' => $newLabel !== '' ? $newLabel : $nk,
                'body' => $newBody,
                'on' => 1,
            );
        }

        if (!$catalog) {
            flash('error', $lang === 'en' ? 'Keep at least one template.' : 'لازم يبقى قالب واحد على الأقل.');
            redirect('messages.php?mode=templates');
        }

        $allowedKeys = array_keys($catalog);
        $cases = array();
        foreach ($caseKeys as $ck) {
            $v = trim((string) post('wa_case_' . $ck, ''));
            if ($v === '' || $v === '__none__') {
                $cases[$ck] = '__none__';
                continue;
            }
            $v = function_exists('wa_sanitize_tpl_key') ? wa_sanitize_tpl_key($v) : $v;
            if (!in_array($v, $allowedKeys, true)) {
                $cases[$ck] = '__none__';
                continue;
            }
            $cases[$ck] = $v;
        }

        $okSave = function_exists('user_wa_pack_save') && user_wa_pack_save($pdo, array(
            'templates' => $catalog,
            'cases' => $cases,
        ));
        if ($okSave && function_exists('user_apply_wa_pack_to_config')) {
            user_apply_wa_pack_to_config($config, $pdo);
        }
        flash(
            $okSave ? 'success' : 'error',
            $okSave
                ? ($lang === 'en' ? 'Saved for this account only' : 'تم الحفظ لهذا الحساب فقط')
                : ($lang === 'en' ? 'Save failed' : 'فشل الحفظ')
        );
        redirect('messages.php?mode=templates');
    }

    $modePost = post('mode', 'send');
    $filterPost = post('filter', post('mode', 'overdue'));
    if (in_array($modePost, array('debt', 'days', 'overdue'), true)) {
        $filterPost = $modePost;
        $modePost = 'send';
    }
    if (!in_array($filterPost, array('debt', 'days', 'overdue'), true)) {
        $filterPost = 'overdue';
    }
    $mode = 'send';
    $filter = $filterPost;
    $msgTpl = (string) post('msg', '');
    $ids = isset($_POST['ids']) && is_array($_POST['ids']) ? $_POST['ids'] : array();

    if ($action === 'save_msg') {
        $keyMap = array(
            'debt' => 'debt_remind',
            'days' => 'days_left',
            'overdue' => 'unpaid_overdue',
        );
        $tKey = isset($keyMap[$filterPost]) ? $keyMap[$filterPost] : 'unpaid_overdue';
        $pack = function_exists('user_wa_pack_get') ? user_wa_pack_get($pdo) : array();
        if (empty($pack['templates']) || !is_array($pack['templates'])) {
            $pack['templates'] = array();
            if (!empty($config['wa_templates']) && is_array($config['wa_templates'])) {
                foreach ($config['wa_templates'] as $k => $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $pack['templates'][$k] = array(
                        'label' => isset($row['label']) ? (string) $row['label'] : (string) $k,
                        'body' => isset($row['body']) ? (string) $row['body'] : '',
                    );
                }
            }
        }
        if (empty($pack['cases']) || !is_array($pack['cases'])) {
            $pack['cases'] = (isset($config['wa_cases']) && is_array($config['wa_cases'])) ? $config['wa_cases'] : array();
        }
        if (!isset($pack['templates'][$tKey]) || !is_array($pack['templates'][$tKey])) {
            $pack['templates'][$tKey] = array('label' => $tKey, 'body' => '');
        }
        $pack['templates'][$tKey]['body'] = $msgTpl;
        $okSave = function_exists('user_wa_pack_save') && user_wa_pack_save($pdo, $pack);
        flash(
            $okSave ? 'success' : 'error',
            $okSave
                ? ($lang === 'en' ? 'Message text saved for this account' : 'تم حفظ نص الرسالة لهذا الحساب')
                : ($lang === 'en' ? 'Save failed' : 'فشل الحفظ')
        );
        $back = 'messages.php?mode=send&filter=' . rawurlencode($filterPost);
        if ($filterPost === 'days') {
            $back .= '&days=' . (int) post('days', '7');
        }
        redirect($back);
    }

    if ($action === 'retry_log' || $action === 'retry_log_bulk') {
        $picked = array();
        if ($action === 'retry_log') {
            $oneId = (int) post('log_id', '0');
            if ($oneId > 0) {
                $picked[] = $oneId;
            }
        } else {
            foreach ($ids as $idRaw) {
                $id = (int) $idRaw;
                if ($id > 0 && !in_array($id, $picked, true)) {
                    $picked[] = $id;
                }
            }
        }
        if (!$picked) {
            flash('error', $lang === 'en' ? 'Select messages first.' : 'حدد رسائل أولاً.');
            redirect(messages_log_back_url());
        }
        list($flashKind, $flashMsg) = wa_resend_request($pdo, $picked);
        flash($flashKind, $flashMsg);
        redirect(messages_log_back_url());
    }

    if ($action === 'delete_log') {
        $logId = (int) post('log_id', '0');
        list($ok, $msg) = function_exists('delete_failed_message_log')
            ? delete_failed_message_log($pdo, $logId)
            : array(false, 'غير متاح');
        flash($ok ? 'success' : 'error', $msg);
        redirect(messages_log_back_url());
    }

    if ($action === 'delete_log_bulk') {
        $picked = array();
        foreach ($ids as $idRaw) {
            $id = (int) $idRaw;
            if ($id > 0 && !isset($picked[$id])) {
                $picked[$id] = $id;
            }
            if (count($picked) >= 40) {
                break;
            }
        }
        $okN = 0;
        $failN = 0;
        if (!$picked) {
            flash('error', $lang === 'en' ? 'Select messages first.' : 'حدد رسائل أولاً.');
            redirect(messages_log_back_url());
        }
        foreach ($picked as $logId) {
            list($okOne, $msgOne) = function_exists('delete_failed_message_log')
                ? delete_failed_message_log($pdo, $logId)
                : array(false, '');
            if ($okOne) {
                $okN++;
            } else {
                $failN++;
            }
        }
        $msg = ($lang === 'en' ? 'Deleted: ' : 'تم الحذف: ') . $okN
            . ($lang === 'en' ? ' / Failed: ' : ' / فشل: ') . $failN;
        flash($failN > 0 && $okN === 0 ? 'error' : 'success', $msg);
        redirect(messages_log_back_url());
    }

    if ($action === 'disable_users') {
        $okN = 0;
        $failN = 0;
        $skipped = 0;
        foreach ($ids as $idRaw) {
            $id = (int) $idRaw;
            if ($id <= 0) {
                continue;
            }
            if (function_exists('user_can_access_subscriber') && !user_can_access_subscriber($pdo, $id)) {
                $skipped++;
                continue;
            }
            $st = $pdo->prepare('SELECT id, name, sas_username FROM subscribers WHERE id = :id LIMIT 1');
            $st->execute(array(':id' => $id));
            $sub = $st->fetch();
            if (!$sub) {
                $skipped++;
                continue;
            }
            $username = trim((string) (isset($sub['sas_username']) ? $sub['sas_username'] : ''));
            if ($username === '') {
                $st2 = $pdo->prepare('SELECT username FROM sas_users_cache WHERE local_subscriber_id = :id LIMIT 1');
                $st2->execute(array(':id' => $id));
                $username = trim((string) $st2->fetchColumn());
            }
            if ($username === '' || !function_exists('sas_write_user')) {
                $failN++;
                continue;
            }
            if (function_exists('user_can_access_sas_username') && !user_can_access_sas_username($pdo, $username)) {
                $skipped++;
                continue;
            }
            list($okDis, $msgDis) = sas_write_user($pdo, $config, 'sas_enable', $username, array('enabled' => '0'));
            if ($okDis) {
                $okN++;
            } else {
                $failN++;
            }
            usleep(120000);
        }
        $msg = ($lang === 'en' ? 'Disabled: ' : 'تم الإيقاف: ') . $okN
            . ($lang === 'en' ? ' / Failed: ' : ' / فشل: ') . $failN;
        if ($skipped > 0) {
            $msg .= ($lang === 'en' ? ' / Skipped: ' : ' / تخطي: ') . $skipped;
        }
        flash($failN > 0 && $okN === 0 ? 'error' : 'success', $msg);
        $redir = 'messages.php?mode=send&filter=' . rawurlencode($filter);
        if ($filter === 'days') {
            $redir .= '&days=' . (int) post('days', '7');
        }
        redirect($redir);
    }

    if ($action === 'send') {
        $ok = 0;
        $fail = 0;
        $skipped = 0;
        $sendCase = array(
            'debt' => 'debt_remind',
            'days' => 'days_left',
            'overdue' => 'unpaid_overdue',
        );
        if (isset($sendCase[$filter]) && function_exists('wa_case_template_key') && function_exists('wa_template_is_on')) {
            $sendKey = wa_case_template_key($config, $sendCase[$filter]);
            if ($sendKey !== '' && !wa_template_is_on($config, $sendKey)) {
                $storedBody = isset($config['templates'][$sendKey]) ? trim((string) $config['templates'][$sendKey]) : '';
                if (trim($msgTpl) === '' || trim($msgTpl) === $storedBody) {
                    $msgTpl = '';
                }
            }
        }

        if ($filter === 'debt') {
            foreach ($ids as $idRaw) {
                $id = (int) $idRaw;
                if ($id <= 0) {
                    continue;
                }
                $st = $pdo->prepare(
                    'SELECT s.id, s.name, s.phone,
                        (SELECT COALESCE(SUM(amount),0) FROM invoices i
                         WHERE i.subscriber_id = s.id AND i.status = "unpaid") AS debt_total
                     FROM subscribers s WHERE s.id = :id'
                );
                $st->execute(array(':id' => $id));
                $sub = $st->fetch();
                if (!$sub || (float) $sub['debt_total'] <= 0) {
                    $skipped++;
                    continue;
                }
                if (function_exists('whatsapp_may_message_subscriber') && !whatsapp_may_message_subscriber($pdo, $id)) {
                    $skipped++;
                    continue;
                }
                $row = array(
                    'name' => $sub['name'],
                    'phone' => $sub['phone'],
                    'month_label' => date('Y-m'),
                    'amount' => (float) $sub['debt_total'],
                    'debt_total' => (float) $sub['debt_total'],
                    'notes' => '',
                );
                if (trim($msgTpl) !== '') {
                    $body = tpl_fill($msgTpl, array(
                        'name' => $sub['name'],
                        'debt' => money_format_iqd($sub['debt_total'], $config['currency']),
                        'amount' => money_format_iqd($sub['debt_total'], $config['currency']),
                        'month' => month_short_label(date('Y-m')),
                        'notes' => '',
                    ));
                } else {
                    $body = reminder_message($row, $config);
                }
                $result = whatsapp_send($config, $sub['phone'], $body, 'bulk_debt', whatsapp_session_id());
                log_message($pdo, $id, $result);
                if (!empty($result['success'])) {
                    $ok++;
                } elseif (!empty($result['skipped'])) {
                    $skipped++;
                } else {
                    $fail++;
                }
                usleep(350000);
            }
        } elseif ($filter === 'overdue') {
            if (empty($config['unpaid_remind_enabled'])) {
                flash('error', $lang === 'en'
                    ? 'Enable “warn after N days” in Schedule settings first.'
                    : 'فعّل «تنبيه بعد * يوم من التفعيل» من إعدادات الجدول الدوري أولاً.');
                redirect('messages.php');
            }
            $afterDays = unpaid_remind_after_days($config);
            foreach ($ids as $idRaw) {
                $id = (int) $idRaw;
                if ($id <= 0) {
                    continue;
                }
                $st = $pdo->prepare(
                    'SELECT s.id, s.name, s.phone,
                        (SELECT COALESCE(SUM(amount),0) FROM invoices i
                         WHERE i.subscriber_id = s.id AND i.status = "unpaid") AS debt_total,
                        (SELECT sub.service_name FROM subscriptions sub
                            WHERE sub.subscriber_id = s.id AND sub.status = "active" AND sub.end_date >= CURDATE()
                            ORDER BY sub.id DESC LIMIT 1) AS active_service,
                        (SELECT sub.start_date FROM subscriptions sub
                            WHERE sub.subscriber_id = s.id AND sub.status = "active" AND sub.end_date >= CURDATE()
                            ORDER BY sub.id DESC LIMIT 1) AS active_start
                     FROM subscribers s WHERE s.id = :id'
                );
                $st->execute(array(':id' => $id));
                $sub = $st->fetch();
                if (!$sub || empty($sub['active_start']) || (float) $sub['debt_total'] <= 0) {
                    $skipped++;
                    continue;
                }
                $daysPassed = days_since_date($sub['active_start']);
                if ($daysPassed < $afterDays) {
                    $skipped++;
                    continue;
                }
                if (function_exists('whatsapp_may_message_subscriber') && !whatsapp_may_message_subscriber($pdo, $id)) {
                    $skipped++;
                    continue;
                }
                if (trim($msgTpl) !== '') {
                    $body = tpl_fill($msgTpl, array(
                        'name' => $sub['name'],
                        'days_passed' => (string) $daysPassed,
                        'debt' => money_format_iqd($sub['debt_total'], $config['currency']),
                        'amount' => money_format_iqd($sub['debt_total'], $config['currency']),
                        'package' => !empty($sub['active_service']) ? $sub['active_service'] : '',
                    ));
                } else {
                    $body = unpaid_overdue_message(array(
                        'name' => $sub['name'],
                        'days_passed' => $daysPassed,
                        'debt_total' => (float) $sub['debt_total'],
                        'package' => !empty($sub['active_service']) ? $sub['active_service'] : '',
                    ), $config);
                }
                $result = whatsapp_send($config, $sub['phone'], $body, 'bulk_overdue', whatsapp_session_id());
                log_message($pdo, $id, $result);
                if (!empty($result['success'])) {
                    $ok++;
                } elseif (!empty($result['skipped'])) {
                    $skipped++;
                } else {
                    $fail++;
                }
                usleep(350000);
            }
        } else {
            $daysMax = (int) post('days', '7');
            $skipReasons = array();
            $sasPick = isset($_POST['sas']) && is_array($_POST['sas']) ? $_POST['sas'] : array();
            $sasTid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
            foreach ($sasPick as $uRaw) {
                $uname = trim((string) $uRaw);
                if ($uname === '' || !function_exists('sas_cache_ensure_local')) {
                    continue;
                }
                try {
                    $stC = $pdo->prepare(
                        'SELECT username, display_name, phone, profile_name, expire_at, local_subscriber_id, sas_user_id, parent_id, enabled, tenant_id
                         FROM sas_users_cache
                         WHERE username = :u AND tenant_id = :t
                         LIMIT 1'
                    );
                    $stC->execute(array(':u' => $uname, ':t' => $sasTid));
                    $crow = $stC->fetch();
                } catch (Exception $e) {
                    $crow = null;
                }
                if (!$crow) {
                    $skipped++;
                    continue;
                }
                list($sidLink, $errLink) = sas_cache_ensure_local($pdo, $config, $crow);
                $sidLink = (int) $sidLink;
                if ($sidLink > 0) {
                    $ids[] = $sidLink;
                } else {
                    $skipped++;
                }
            }
            foreach ($ids as $idRaw) {
                $id = (int) $idRaw;
                if ($id <= 0) {
                    continue;
                }
                if (function_exists('user_can_access_subscriber') && !user_can_access_subscriber($pdo, $id)) {
                    $skipped++;
                    $skipReasons[] = '#' . $id . ': بدون صلاحية';
                    continue;
                }
                if (function_exists('whatsapp_may_message_subscriber') && !whatsapp_may_message_subscriber($pdo, $id)) {
                    $skipped++;
                    $skipReasons[] = '#' . $id . ': مو تابع لواتساب هذا الحساب';
                    continue;
                }
                $st = $pdo->prepare(
                    'SELECT s.id AS subscriber_id, s.name, s.phone, s.sas_username,
                        (SELECT COALESCE(SUM(amount),0) FROM invoices i
                         WHERE i.subscriber_id = s.id AND i.status = "unpaid") AS debt_total
                     FROM subscribers s WHERE s.id = :id LIMIT 1'
                );
                $st->execute(array(':id' => $id));
                $sub = $st->fetch();
                if (!$sub) {
                    $skipped++;
                    $skipReasons[] = '#' . $id . ': مشترك غير موجود';
                    continue;
                }
                $endDate = '';
                $startDate = '';
                $serviceName = '';
                try {
                    $stExp = $pdo->prepare(
                        'SELECT expire_at, profile_name, phone FROM sas_users_cache
                         WHERE (local_subscriber_id = :id)
                            OR (username = :u AND :u <> \'\')
                         ORDER BY expire_at IS NULL, expire_at ASC
                         LIMIT 1'
                    );
                    $uname = isset($sub['sas_username']) ? trim((string) $sub['sas_username']) : '';
                    $stExp->execute(array(':id' => $id, ':u' => $uname));
                    $exp = $stExp->fetch();
                    if ($exp && !empty($exp['expire_at'])) {
                        $endDate = date('Y-m-d', strtotime((string) $exp['expire_at']));
                        $startDate = date('Y-m-d', strtotime($endDate . ' -30 days'));
                        $serviceName = isset($exp['profile_name']) ? (string) $exp['profile_name'] : '';
                        if (!empty($exp['phone'])) {
                            $sub['_cache_phone'] = $exp['phone'];
                        }
                    }
                } catch (Exception $e) {
                    // ignore
                }
                if ($endDate === '') {
                    $stSub = $pdo->prepare(
                        'SELECT service_name, start_date, end_date, monthly_price FROM subscriptions
                         WHERE subscriber_id = :id AND status = "active"
                         ORDER BY end_date ASC, id DESC LIMIT 1'
                    );
                    $stSub->execute(array(':id' => $id));
                    $locSub = $stSub->fetch();
                    if ($locSub) {
                        $endDate = $locSub['end_date'];
                        $startDate = $locSub['start_date'];
                        $serviceName = $locSub['service_name'];
                        $sub['monthly_price'] = $locSub['monthly_price'];
                    }
                }
                if ($endDate === '') {
                    $skipped++;
                    $skipReasons[] = $sub['name'] . ': ماكو تاريخ انتهاء';
                    continue;
                }
                $phone = function_exists('subscriber_whatsapp_phone')
                    ? subscriber_whatsapp_phone(
                        $pdo,
                        $id,
                        phone_first_valid(array(
                            isset($sub['_cache_phone']) ? $sub['_cache_phone'] : '',
                            $sub['phone'],
                        ))
                    )
                    : (string) $sub['phone'];
                if ($phone === '' || (function_exists('phone_is_placeholder') && phone_is_placeholder($phone))) {
                    $skipped++;
                    $skipReasons[] = $sub['name'] . ': ماكو رقم هاتف صالح';
                    continue;
                }
                // لا تعيد إرسال قرب الانتهاء لنفس تاريخ النهاية
                if (function_exists('subscribers_expiry_notice_map')) {
                    $already = subscribers_expiry_notice_map($pdo, array(array(
                        'subscriber_id' => $id,
                        'end_date' => $endDate,
                    )));
                    if (!empty($already[$id])) {
                        $skipped++;
                        $skipReasons[] = $sub['name'] . ': تم إرسال إشعار مسبقاً';
                        continue;
                    }
                }
                $info = subscription_days_info($startDate !== '' ? $startDate : date('Y-m-d', strtotime($endDate . ' -30 days')), $endDate);
                $row = array(
                    'subscriber_id' => $id,
                    'name' => $sub['name'],
                    'phone' => $phone,
                    'service_name' => $serviceName,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'monthly_price' => isset($sub['monthly_price']) ? $sub['monthly_price'] : 0,
                    'debt_total' => $sub['debt_total'],
                );
                if (trim($msgTpl) !== '') {
                    $body = tpl_fill($msgTpl, array(
                        'name' => $row['name'],
                        'days' => (string) (int) $info['left'],
                        'package' => $row['service_name'],
                        'from' => $row['start_date'],
                        'to' => $row['end_date'],
                        'amount' => money_format_iqd($row['monthly_price'], $config['currency']),
                        'debt' => ((float) $row['debt_total'] > 0)
                            ? money_format_iqd($row['debt_total'], $config['currency'])
                            : '',
                        'month' => month_short_label(date('Y-m', strtotime($row['start_date'] ? $row['start_date'] : 'now'))),
                    ));
                    if ((float) $row['debt_total'] > 0) {
                        $debtFmt = money_format_iqd($row['debt_total'], $config['currency']);
                        if (strpos($body, $debtFmt) === false) {
                            $body .= "\nعليك دين بمبلغ " . $debtFmt;
                        }
                    }
                } else {
                    $body = days_left_message(array(
                        'name' => $row['name'],
                        'days' => (int) $info['left'],
                        'package' => $row['service_name'],
                        'debt_total' => (float) $row['debt_total'],
                    ), $config);
                }
                $result = whatsapp_send($config, $phone, $body, 'bulk_filter', whatsapp_session_id());
                log_message($pdo, $id, $result);
                if (!empty($result['success'])) {
                    $ok++;
                    if (function_exists('mark_expiry_notice_sent')) {
                        mark_expiry_notice_sent($pdo, $id, $endDate);
                    }
                } elseif (!empty($result['skipped'])) {
                    $skipped++;
                    $why = isset($result['response']) ? (string) $result['response'] : 'تخطّي';
                    $skipReasons[] = $row['name'] . ': ' . $why;
                } else {
                    $fail++;
                }
                usleep(350000);
            }
            if ($skipped > 0 && $skipReasons) {
                $extra = implode(' | ', array_slice($skipReasons, 0, 5));
                if (count($skipReasons) > 5) {
                    $extra .= ' …';
                }
                // يُلحق لاحقاً برسالة الفلاش عبر متغير عام بسيط
                $GLOBALS['_msg_skip_detail'] = $extra;
            }
        }

        $msg = ($lang === 'en' ? 'Sent OK: ' : 'تم الإرسال: ') . $ok
            . ($lang === 'en' ? ' / Failed: ' : ' / فشل: ') . $fail;
        if ($skipped > 0) {
            $msg .= ($lang === 'en' ? ' / Skipped: ' : ' / تخطي: ') . $skipped;
            if (!empty($GLOBALS['_msg_skip_detail'])) {
                $msg .= ' — ' . $GLOBALS['_msg_skip_detail'];
                unset($GLOBALS['_msg_skip_detail']);
            }
        }
        flash($fail > 0 && $ok === 0 ? 'error' : 'success', $msg);
        $redir = 'messages.php?mode=send&filter=' . rawurlencode($filter);
        if ($filter === 'days') {
            $redir .= '&days=' . (int) post('days', '7');
        }
        redirect($redir);
    }
}

$pdo->exec(
    "UPDATE subscriptions SET status = 'expired'
     WHERE status = 'active' AND end_date < CURDATE()"
);

$filtered = array();
$logRows = array();
$logResolvedMap = array();
$logTotal = 0;
$logPages = 1;
$daysEmptyHint = '';

if ($mode === 'log') {
    if (function_exists('ensure_message_log_extra')) {
        ensure_message_log_extra($pdo);
    }
    $cardLogTypes = array('card_transfer', 'card_pull', 'card_payment', 'card_debt_remind', 'card_return');
    $wantCardOnly = ($logType === 'cards' || in_array($logType, $cardLogTypes, true));
    $cardTypeSql = "'card_transfer','card_pull','card_payment','card_debt_remind','card_return'";
    // السجل الافتراضي = رسائل المشتركين + تحويل/سحب/تسديد الكروت
    $where = '1=1';
    $params = array();
    $mineSess = function_exists('whatsapp_session_id') ? whatsapp_session_id() : '';
    $waLogScope = ($mineSess !== '' && $mineSess !== 'default'
        && function_exists('whatsapp_log_uses_parent_scope') && whatsapp_log_uses_parent_scope()
        && function_exists('whatsapp_log_scope_sql'))
        ? whatsapp_log_scope_sql('s')
        : '';
    if (strpos($waLogScope, '1=0') !== false) {
        $waLogScope = '';
    }
    $logTid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
    $cardScope = ($logTid > 0)
        ? '(IFNULL(m.subscriber_id, 0) = 0 AND REPLACE(m.message_type, \'_retry\', \'\') IN (' . $cardTypeSql . ') AND (m.tenant_id = ' . $logTid . ' OR m.tenant_id IS NULL))'
        : '(IFNULL(m.subscriber_id, 0) = 0 AND REPLACE(m.message_type, \'_retry\', \'\') IN (' . $cardTypeSql . '))';
    if ($wantCardOnly) {
        $where .= ' AND ' . $cardScope;
    } elseif ($waLogScope !== '') {
        $where .= ' AND ((m.subscriber_id > 0' . $waLogScope . ') OR ' . $cardScope . ')';
    } elseif (function_exists('subscriber_agent_scope_sql')) {
        $scopeLog = subscriber_agent_scope_sql('s');
        if (is_agent_user()) {
            $where .= ' AND ((m.subscriber_id > 0' . $scopeLog . ') OR ' . $cardScope . ')';
        } elseif ($scopeLog !== '' && $logTid > 0) {
            $where .= ' AND ((m.subscriber_id > 0' . $scopeLog . ') OR ' . $cardScope . ')';
        } elseif ($logTid > 0) {
            $where .= ' AND ((m.subscriber_id > 0 AND (m.tenant_id = ' . $logTid . ' OR s.tenant_id = ' . $logTid . ')) OR ' . $cardScope . ')';
        }
    }
    if ($logQ !== '') {
        $where .= ' AND (m.body LIKE :q OR m.phone LIKE :q OR m.message_type LIKE :q OR s.name LIKE :q)';
        $params[':q'] = '%' . $logQ . '%';
    }
    $autoTypes = array('expiry_auto', 'reminder_auto', 'unpaid_overdue', 'bulk_overdue', 'days_left', 'remind_days');
    if ($logType === 'auto') {
        $ins = array();
        foreach ($autoTypes as $i => $t) {
            $k = ':lt' . $i;
            $ins[] = $k;
            $params[$k] = $t;
        }
        $where .= ' AND m.message_type IN (' . implode(',', $ins) . ')';
    } elseif ($logType === 'cards') {
        $ins = array();
        foreach ($cardLogTypes as $i => $t) {
            $k = ':ct' . $i;
            $ins[] = $k;
            $params[$k] = $t;
        }
        $where .= ' AND REPLACE(m.message_type, \'_retry\', \'\') IN (' . implode(',', $ins) . ')';
    } elseif ($logType !== '') {
        $where .= ' AND REPLACE(m.message_type, \'_retry\', \'\') = :ltype';
        $params[':ltype'] = $logType;
    }
    if ($logStatus === '1') {
        $where .= ' AND m.success = 1';
    } elseif ($logStatus === '0') {
        $where .= ' AND m.success = 0 AND (m.subscriber_id IS NULL OR NOT EXISTS (
            SELECT 1 FROM message_logs mresolved
            WHERE mresolved.subscriber_id = m.subscriber_id
              AND mresolved.success = 1
              AND mresolved.id > m.id
              AND (
                mresolved.body = m.body
                OR REPLACE(mresolved.message_type, \'_retry\', \'\') = REPLACE(m.message_type, \'_retry\', \'\')
              )
        ))';
    }
    $stCount = $pdo->prepare(
        "SELECT COUNT(*) FROM message_logs m
         LEFT JOIN subscribers s ON s.id = m.subscriber_id
         WHERE $where"
    );
    $stCount->execute($params);
    $logTotal = (int) $stCount->fetchColumn();
    $logPages = max(1, (int) ceil($logTotal / $logPerPage));
    if ($logPage > $logPages) {
        $logPage = $logPages;
    }
    $offset = ($logPage - 1) * $logPerPage;
    $st = $pdo->prepare(
        "SELECT m.*, s.name AS subscriber_name, s.sas_username AS subscriber_user
         FROM message_logs m
         LEFT JOIN subscribers s ON s.id = m.subscriber_id
         WHERE $where
         ORDER BY m.id DESC
         LIMIT " . (int) $logPerPage . ' OFFSET ' . (int) $offset
    );
    $st->execute($params);
    $logRows = $st->fetchAll();
    $agentByPhone = array();
    $needAgentName = false;
    foreach ($logRows as $lrName) {
        if (empty($lrName['subscriber_id'])) {
            $needAgentName = true;
            break;
        }
    }
    if ($needAgentName) {
        try {
            // وكيل الاستلام قد يكون بشركة ثانية (مثل wifi@rjm) — طابق بالرقم مو فقط tenant السجل
            $phonesNeed = array();
            foreach ($logRows as $lrPhone) {
                if (!empty($lrPhone['subscriber_id'])) {
                    continue;
                }
                $pk = preg_replace('/\D+/', '', (string) (isset($lrPhone['phone']) ? $lrPhone['phone'] : ''));
                if (strlen($pk) >= 10) {
                    $pk = substr($pk, -10);
                }
                if ($pk !== '') {
                    $phonesNeed[$pk] = $pk;
                }
            }
            $agRows = array();
            if ($phonesNeed) {
                $stAg = $pdo->query(
                    'SELECT phone, display_name, username FROM admin_users
                     WHERE phone IS NOT NULL AND phone <> \'\''
                );
                $agRows = $stAg ? $stAg->fetchAll(PDO::FETCH_ASSOC) : array();
            }
            foreach ($agRows as $ar) {
                $pk = preg_replace('/\D+/', '', (string) $ar['phone']);
                if (strlen($pk) >= 10) {
                    $pk = substr($pk, -10);
                }
                if ($pk === '' || !isset($phonesNeed[$pk])) {
                    continue;
                }
                $nm = trim((string) $ar['display_name']);
                if ($nm === '') {
                    $nm = trim((string) $ar['username']);
                }
                if ($nm !== '' && !isset($agentByPhone[$pk])) {
                    $agentByPhone[$pk] = $nm;
                }
            }
        } catch (Exception $e) {
            $agentByPhone = array();
        }
    }
    $logResolvedMap = message_logs_resolved_map($pdo, $logRows);
} elseif ($mode === 'templates') {
    $sTpl = settings_load();
} elseif ($mode === 'send' && $filter === 'debt') {
    $filtered = $pdo->query(
        "SELECT s.id, s.name, s.phone,
            d.debt_total, d.debt_count
         FROM subscribers s
         INNER JOIN (
            SELECT subscriber_id,
                   COALESCE(SUM(amount),0) AS debt_total,
                   COUNT(*) AS debt_count
            FROM invoices
            WHERE status = 'unpaid'
            GROUP BY subscriber_id
         ) d ON d.subscriber_id = s.id
         WHERE d.debt_total > 0" . $agentScopeSql . "
         ORDER BY d.debt_total DESC, s.name ASC"
    )->fetchAll();
    $debtKept = array();
    foreach ($filtered as $row) {
        if (function_exists('whatsapp_may_message_subscriber') && !whatsapp_may_message_subscriber($pdo, (int) $row['id'])) {
            continue;
        }
        $debtKept[] = $row;
    }
    $filtered = $debtKept;
} elseif ($mode === 'send' && $filter === 'overdue') {
    $candidates = $pdo->query(
        "SELECT s.id, s.name, s.phone,
            d.debt_total, d.debt_count,
            (SELECT sub.service_name FROM subscriptions sub
                WHERE sub.subscriber_id = s.id AND sub.status = 'active' AND sub.end_date >= CURDATE()
                ORDER BY sub.id DESC LIMIT 1) AS active_service,
            (SELECT sub.start_date FROM subscriptions sub
                WHERE sub.subscriber_id = s.id AND sub.status = 'active' AND sub.end_date >= CURDATE()
                ORDER BY sub.id DESC LIMIT 1) AS active_start
         FROM subscribers s
         INNER JOIN (
            SELECT subscriber_id,
                   COALESCE(SUM(amount),0) AS debt_total,
                   COUNT(*) AS debt_count
            FROM invoices
            WHERE status = 'unpaid'
            GROUP BY subscriber_id
         ) d ON d.subscriber_id = s.id
         WHERE d.debt_total > 0" . $agentScopeSql . "
         ORDER BY s.name ASC"
    )->fetchAll();
    foreach ($candidates as $row) {
        if (function_exists('whatsapp_may_message_subscriber') && !whatsapp_may_message_subscriber($pdo, (int) $row['id'])) {
            continue;
        }
        if (empty($row['active_start'])) {
            continue;
        }
        $daysPassed = days_since_date($row['active_start']);
        if ($daysPassed >= $afterDays) {
            $row['_days_passed'] = $daysPassed;
            $filtered[] = $row;
        }
    }
    usort($filtered, function ($a, $b) {
        return (int) $b['_days_passed'] - (int) $a['_days_passed'];
    });
} elseif ($mode === 'send' && $filter === 'days') {
    $seenSubIds = array();
    // تحديث صامت لبيانات الانتهاء قبل العرض
    if (function_exists('sas_maybe_background_sync')) {
        try {
            @sas_maybe_background_sync($pdo, $config, true);
        } catch (Exception $e) {
            // ignore
        }
    }
    $sasCandidates = function_exists('sas_list_expiring_rows')
        ? sas_list_expiring_rows($pdo, $daysMax, 3000)
        : array();

    $cacheWithExpire = 0;
    try {
        $cacheWithExpire = (int) $pdo->query(
            "SELECT COUNT(*) FROM sas_users_cache WHERE expire_at IS NOT NULL AND expire_at > '2000-01-01'"
        )->fetchColumn();
    } catch (Exception $e) {
        $cacheWithExpire = count($sasCandidates);
    }

    $agentIdFilter = 0;
    if (function_exists('is_agent_user') && is_agent_user()
        && !(function_exists('current_admin_sas_manager_id') && current_admin_sas_manager_id() > 0)
        && function_exists('current_admin')
    ) {
        $me = current_admin();
        $agentIdFilter = $me ? (int) $me['id'] : 0;
    }

    $seenUsers = array();
    foreach ($sasCandidates as $crow) {
        $sid = isset($crow['sub_id']) ? (int) $crow['sub_id'] : 0;
        if ($sid <= 0 && !empty($crow['local_subscriber_id'])) {
            $sid = (int) $crow['local_subscriber_id'];
        }
        $uname = isset($crow['username']) ? trim((string) $crow['username']) : '';
        if ($agentIdFilter > 0) {
            $aid = isset($crow['agent_user_id']) ? (int) $crow['agent_user_id'] : 0;
            if ($aid !== $agentIdFilter) {
                continue;
            }
        }
        if ($sid > 0) {
            if (isset($seenSubIds[$sid])) {
                continue;
            }
        } elseif ($uname === '' || isset($seenUsers[$uname])) {
            continue;
        }
        $left = isset($crow['_days']) ? (int) $crow['_days'] : 0;
        $endDate = date('Y-m-d', strtotime((string) $crow['expire_at']));
        $startDate = date('Y-m-d', strtotime($endDate . ' -30 days'));
        $info = subscription_days_info($startDate, $endDate);
        $name = !empty($crow['sub_name']) ? (string) $crow['sub_name']
            : (!empty($crow['display_name']) ? (string) $crow['display_name'] : (string) $crow['username']);
        $phone = '';
        if (function_exists('phone_first_valid')) {
            $phone = phone_first_valid(array(
                isset($crow['sas_phone']) ? $crow['sas_phone'] : '',
                isset($crow['sub_phone']) ? $crow['sub_phone'] : '',
            ));
        }
        if ($phone === '' && $sid > 0 && function_exists('subscriber_whatsapp_phone')) {
            $phone = subscriber_whatsapp_phone($pdo, $sid, isset($crow['sub_phone']) ? $crow['sub_phone'] : '');
        }
        if ($phone === '') {
            $phone = !empty($crow['sas_phone']) ? (string) $crow['sas_phone']
                : (isset($crow['sub_phone']) ? (string) $crow['sub_phone'] : '');
        }
        if ($sid > 0) {
            $seenSubIds[$sid] = true;
        } else {
            $seenUsers[$uname] = true;
        }
        $filtered[] = array(
            'id' => $sid,
            'subscriber_id' => $sid,
            'sas_username' => $uname,
            'name' => $name,
            'phone' => $phone,
            'service_name' => isset($crow['profile_name']) ? (string) $crow['profile_name'] : '',
            'start_date' => $startDate,
            'end_date' => $endDate,
            '_days' => $left,
            '_pct' => (int) $info['pct'],
        );
    }
    // احتياطي: اشتراكات محلية
    try {
        $candidates = $pdo->query(
            "SELECT sub.*, s.name, s.phone
             FROM subscriptions sub
             JOIN subscribers s ON s.id = sub.subscriber_id
             WHERE sub.status = 'active'
               AND sub.end_date >= CURDATE()"
            . $agentScopeSql . "
             ORDER BY sub.end_date ASC
             LIMIT 800"
        )->fetchAll();
    } catch (Exception $e) {
        $candidates = array();
    }
    foreach ($candidates as $row) {
        $sid = (int) $row['subscriber_id'];
        if (isset($seenSubIds[$sid])) {
            continue;
        }
        $info = subscription_days_info($row['start_date'], $row['end_date']);
        if ((int) $info['left'] >= 0 && (int) $info['left'] <= $daysMax) {
            $row['_days'] = (int) $info['left'];
            $row['_pct'] = (int) $info['pct'];
            $filtered[] = $row;
            $seenSubIds[$sid] = true;
        }
    }
    usort($filtered, function ($a, $b) {
        return (int) $a['_days'] - (int) $b['_days'];
    });
    if ($filtered && function_exists('subscribers_expiry_notice_map')) {
        $noticeMap = subscribers_expiry_notice_map($pdo, $filtered);
        foreach ($filtered as $i => $row) {
            $sid = isset($row['subscriber_id']) ? (int) $row['subscriber_id'] : (int) $row['id'];
            $filtered[$i]['_notified'] = !empty($noticeMap[$sid]);
        }
    }
    if (!$filtered) {
        $hintEn = ($lang === 'en');
        if ($cacheWithExpire <= 0) {
            $daysEmptyHint = $hintEn
                ? 'Expiry dates are still updating in the background — wait a few seconds and press Show again.'
                : 'تواريخ الانتهاء عم تتحدث بالخلفية — انتظر ثواني واضغط عرض مرة ثانية.';
        } else {
            $daysEmptyHint = $hintEn
                ? ('No one within ' . $daysMax . ' day(s) right now. Try a larger number.')
                : ('حالياً ماكو أحد ضمن ' . $daysMax . ' يوم. جرّب رقم أكبر.');
        }
    }
}

$isEnMsg = ($lang === 'en');
render_header(t('messages'), 'messages');
$msgModes = array(
    'send' => array('label' => $isEnMsg ? 'Send' : 'الإرسال', 'hint' => $isEnMsg ? 'Filter & WhatsApp' : 'فلترة وواتساب'),
    'templates' => array('label' => t('templates'), 'hint' => $isEnMsg ? 'Edit & assign' : 'تعديل وتخصيص'),
    'log' => array('label' => $isEnMsg ? 'Sent log' : 'سجل الرسائل', 'hint' => $isEnMsg ? 'History' : 'الأرشيف'),
);
if (function_exists('user_can') && user_can('settings')) {
    $msgModes['schedule'] = array(
        'label' => $isEnMsg ? 'Schedule' : 'الجدول الدوري',
        'hint' => $isEnMsg ? 'Cuts and reminders' : 'قطع وتذكير',
    );
}
$sendFilters = array(
    'overdue' => array('label' => $isEnMsg ? 'Late payers' : 'المتأخرين بالتسديد', 'hint' => $isEnMsg ? 'Unpaid after activation' : 'دين بعد التفعيل'),
    'debt' => array('label' => t('msg_mode_debt'), 'hint' => $isEnMsg ? 'Everyone with debt' : 'عليهم دين'),
    'days' => array('label' => t('msg_mode_days'), 'hint' => $isEnMsg ? 'Expiring soon' : 'قرب الانتهاء'),
);
?>
<div class="msg-page">
    <style>
      .msg-sent-badge {
        display: inline-flex; align-items: center; gap: 5px;
        margin-inline-start: 8px; font-size: 12px; font-weight: 600; color: #15803d;
        background: #dcfce7; border-radius: 999px; padding: 2px 8px; white-space: nowrap;
      }
      .msg-sent-badge .dot-msg {
        width: 8px; height: 8px; border-radius: 50%; display: inline-block; background: #22c55e;
      }
      tr.msg-row-notified td { background: rgba(34, 197, 94, 0.04); }
      .tpl-on {
        display: inline-flex; align-items: center; gap: 6px; margin: 0;
        font-size: 12px; font-weight: 800; color: #0f766e; cursor: pointer; direction: ltr;
      }
      .tpl-card.is-off .tpl-on { color: #9f1239; }
      .tpl-card.is-off .tpl-model,
      .tpl-card.is-off textarea,
      .tpl-card.is-off .tpl-face-lab { opacity: 0.4; }
      .tpl-face-lab {
        display: block; margin: 2px 0 4px; font-size: 12px; font-weight: 800; color: #334155;
      }
      .tpl-model {
        margin: 0 0 8px; padding: 10px 12px; min-height: 52px;
        border-radius: 10px; background: #fff; border: 1px dashed #cbd5e1;
        color: #0f172a; font-size: 14px; font-weight: 600; line-height: 1.55;
        white-space: pre-wrap; word-break: break-word;
      }
      .tpl-card textarea { margin-top: 0; }
      .tpl-on-input { position: absolute; opacity: 0; width: 1px; height: 1px; }
      .tpl-on-ui {
        width: 36px; height: 20px; border-radius: 999px; background: #cbd5e1;
        position: relative; display: inline-block; flex: 0 0 auto;
      }
      .tpl-on-ui:after {
        content: ''; position: absolute; top: 2px; left: 2px; width: 16px; height: 16px;
        border-radius: 50%; background: #fff; transition: transform .15s ease;
      }
      .tpl-on-input:checked + .tpl-on-ui { background: #0f766e; }
      .tpl-on-input:checked + .tpl-on-ui:after { transform: translateX(16px); }
      .tpl-on-word { direction: rtl; }
      /* الهاتف: وسط العمود مع العنوان — بدون flex حتى ما يطفو */
      #msgLogTable th.log-phone-h,
      #msgLogTable td.log-phone {
        white-space: nowrap;
        vertical-align: middle;
        text-align: center !important;
      }
      #msgLogTable .log-phone-main {
        display: inline;
        direction: ltr;
        unicode-bidi: isolate;
        white-space: nowrap;
        font-variant-numeric: tabular-nums;
        font-weight: 700;
        letter-spacing: 0.02em;
      }
    </style>
    <div class="msg-hero">
        <div class="msg-hero-text">
            <h2><?php echo e(t('messages')); ?></h2>
            <p><?php echo e($isEnMsg
                ? 'Bulk WhatsApp and templates — delivery log at the end.'
                : 'إرسال جماعي والقوالب — سجل الرسائل بالآخر.'); ?></p>
        </div>
        <nav class="msg-tabs" aria-label="<?php echo e($isEnMsg ? 'Message sections' : 'أقسام الرسائل'); ?>">
            <?php foreach ($msgModes as $mk => $meta): ?>
                <?php
                $href = 'messages.php?mode=' . rawurlencode($mk);
                if ($mk === 'send') {
                    $href .= '&filter=' . rawurlencode($filter);
                    if ($filter === 'days') {
                        $href .= '&days=' . (int) $daysMax;
                    }
                }
                ?>
                <a class="msg-tab<?php echo $mode === $mk ? ' is-on' : ''; ?>" href="<?php echo e($href); ?>">
                    <strong><?php echo e($meta['label']); ?></strong>
                    <span><?php echo e($meta['hint']); ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
    </div>

<?php if ($mode === 'templates'): ?>
    <?php
    if (!isset($sTpl) || !is_array($sTpl)) {
        $sTpl = settings_load();
    }
    $catalog = isset($config['wa_templates']) && is_array($config['wa_templates'])
        ? $config['wa_templates']
        : (function_exists('wa_build_templates_catalog') ? wa_build_templates_catalog($sTpl, $lang) : array());
    $packView = function_exists('user_wa_pack_get') ? user_wa_pack_get($pdo) : array();
    $packCases = (isset($packView['cases']) && is_array($packView['cases'])) ? $packView['cases'] : null;
    $caseLabels = function_exists('wa_case_labels') ? wa_case_labels($lang) : array();
    $sysGroups = function_exists('wa_system_cases') ? wa_system_cases($lang) : array();
    $caseIssues = isset($config['wa_case_issues']) && is_array($config['wa_case_issues']) ? $config['wa_case_issues'] : array();
    $caseMap = isset($config['wa_cases']) && is_array($config['wa_cases']) ? $config['wa_cases'] : array();
    $warnMsgs = array();
    foreach ($sysGroups as $g) {
        foreach ($g['cases'] as $c) {
            $ck = $c['key'];
            if (empty($c['required'])) {
                continue;
            }
            if (is_array($packCases) && array_key_exists($ck, $packCases)) {
                $stored = trim((string) $packCases[$ck]);
            } else {
                $stored = isset($sTpl['wa_case_' . $ck]) ? trim((string) $sTpl['wa_case_' . $ck]) : null;
            }
            $issue = null;
            if ($stored === '__none__') {
                $issue = 'unassigned';
            } elseif (isset($caseIssues[$ck])) {
                $issue = $caseIssues[$ck];
            } elseif ($stored !== null && $stored !== '' && !isset($catalog[$stored])) {
                $issue = 'missing_template';
            }
            $useKey = '';
            if ($stored !== null && $stored !== '' && $stored !== '__none__') {
                $useKey = $stored;
            } elseif (isset($caseMap[$ck])) {
                $useKey = (string) $caseMap[$ck];
            }
            if ($issue !== 'unassigned' && $useKey !== '' && isset($catalog[$useKey])
                && trim((string) $catalog[$useKey]['body']) === '') {
                $issue = 'empty_body';
            }
            if ($issue) {
                $warnMsgs[] = array(
                    'case' => $ck,
                    'text' => function_exists('wa_case_issue_message')
                        ? wa_case_issue_message($issue, $c['label'], $lang)
                        : $c['label'],
                );
            }
        }
    }
    $usedBy = array();
    foreach ($caseMap as $ck => $tk) {
        if ($ck === 'activation' || $tk === '' || $tk === '__none__') {
            continue;
        }
        if (!isset($usedBy[$tk])) {
            $usedBy[$tk] = array();
        }
        $usedBy[$tk][] = $ck;
    }
    $commonVars = '{name} {package} {qty} {price} {total} {debt} {from} {to} {amount} {month} {notes} {days} {days_passed} {remaining} {grace} {site} {ip} {link} {time} {state} {kind} {count} {devices}';
    $dwTplOrder = array('device_watch_new', 'device_watch_up', 'device_watch_down', 'device_watch_site_down', 'device_watch_site_up');
    $dwTplOn = !function_exists('devices_system_is_on') || devices_system_is_on();
    if (function_exists('wa_device_watch_seeds')) {
        $dwLegacy = array(
            'device_watch_up' => array(
                "🟢 *اشتغال*\n*{name}*\n{site}\nhttp://{ip}\n{time}",
                "🟢 *اشتغال*\n*{name}*\n{site}\n{link}\n{time}",
                "🟢 *بطاقة اشتغال*\nالجهاز: *{name}*\nالسايت: *{site}*\nالنوع: *{kind}*\nالرابط: {link}\nالوقت: {time}",
            ),
            'device_watch_down' => array(
                "🔴 *انطفاء*\n*{name}*\n{site}\nhttp://{ip}\n{time}",
                "🔴 *انطفاء*\n*{name}*\n{site}\n{link}\n{time}",
                "🔴 *بطاقة انطفاء*\nالجهاز: *{name}*\nالسايت: *{site}*\nالنوع: *{kind}*\nالرابط: {link}\nالوقت: {time}",
            ),
            'device_watch_new' => array(
                "📡 *جهاز جديد*\n*{name}*\n{site}\nhttp://{ip}\n🟢 *اشتغال*",
                "📡 *جهاز جديد*\n*{name}*\n{site}\n{link}\n🟢 *اشتغال*",
                "📡 *بطاقة جهاز جديد*\nالجهاز: *{name}*\nالسايت: *{site}*\nالنوع: *{kind}*\nالرابط: {link}\nالحالة: 🟢 *اشتغال*",
            ),
            'device_watch_site_down' => array(
                "🔴 *السايت خارج الخدمة*\nالسايت: *{site}*\nعدد الأجهزة: *{count}*\nالأجهزة: {devices}\nالوقت: {time}",
            ),
            'device_watch_site_up' => array(
                "🟢 *السايت رجع للخدمة*\nالسايت: *{site}*\nعدد الأجهزة: *{count}*\nالأجهزة: {devices}\nالوقت: {time}",
            ),
        );
        foreach (wa_device_watch_seeds($lang) as $sk => $srow) {
            $curBody = (isset($catalog[$sk]['body'])) ? str_replace(array("\r\n", "\r"), "\n", trim((string) $catalog[$sk]['body'])) : '';
            $isLegacy = (isset($dwLegacy[$sk]) && in_array($curBody, $dwLegacy[$sk], true))
                || (strpos($curBody, 'بطاقة') !== false && strpos($sk, 'device_watch_') === 0);
            if (!isset($catalog[$sk]) || !is_array($catalog[$sk]) || $curBody === '' || $isLegacy) {
                $keptOn = (isset($catalog[$sk]) && is_array($catalog[$sk]) && array_key_exists('on', $catalog[$sk])) ? $catalog[$sk]['on'] : null;
                $catalog[$sk] = array(
                    'label' => (isset($catalog[$sk]['label']) && !$isLegacy) ? $catalog[$sk]['label'] : $srow['label'],
                    'body' => $srow['body'],
                    'builtin' => true,
                );
                if ($keptOn !== null) {
                    $catalog[$sk]['on'] = $keptOn;
                }
            }
        }
    }
    ?>
    <p class="meta tpl-lead">
        <?php echo e($isEnMsg
            ? 'Edit templates below, add or delete freely, then assign each system action to a template.'
            : 'عدّل القوالب بالأسفل، أضف أو احذف كما تريد، ثم خصّص كل حركة بالنظام لقالب. الحفظ لهذا الحساب فقط.'); ?>
    </p>

    <?php if ($warnMsgs): ?>
        <div class="tpl-warn" role="alert">
            <strong><?php echo e($isEnMsg ? 'Missing assignment for important actions:' : 'ماكو تخصيص لأشياء مهمة:'); ?></strong>
            <ul>
                <?php foreach ($warnMsgs as $w): ?>
                    <li><a href="#case-<?php echo e($w['case']); ?>"><?php echo e($w['text']); ?></a></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" class="tpl-form" id="tplDynForm">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="save_templates">

        <section class="panel" id="dwMsgs"<?php echo $dwTplOn ? '' : ' hidden'; ?>>
            <div class="tpl-section-head">
                <div>
                    <h3><?php echo e($isEnMsg ? 'Device watch messages' : 'رسائل مراقبة الأجهزة'); ?></h3>
                    <p class="meta"><?php echo e($isEnMsg
                        ? 'Shown only while network devices are on. Edit the words in the template box, including the status word, then save.'
                        : 'عنوان الجهاز جزء من النص: اكتب http://{ip} بالمكان اللي تريده، وغيّر http أو أضف بورتاً، ثم احفظ.'); ?></p>
                </div>
            </div>
            <div class="tpl-grid">
                <?php foreach ($dwTplOrder as $tk): ?>
                    <?php if (!isset($catalog[$tk]) || !is_array($catalog[$tk])) { continue; } ?>
                    <?php
                    $trow = $catalog[$tk];
                    $bodyVal = isset($trow['body']) ? (string) $trow['body'] : '';
                    if (function_exists('portal_setup_apply_text')) {
                        $bodyVal = portal_setup_apply_text($bodyVal);
                    }
                    $bodyVal = str_replace('{link}', 'http://{ip}', $bodyVal);
                    if ($tk === 'device_watch_new') {
                        $bodyVal = preg_replace('/^[ \t]*\{state\}[ \t]*$/m', "🟢 *اشتغال*", $bodyVal);
                    }
                    $labVal = isset($trow['label']) ? (string) $trow['label'] : $tk;
                    $tplOnCard = !array_key_exists('on', $trow) || !empty($trow['on']);
                    ?>
                    <article class="tpl-card<?php echo $tplOnCard ? '' : ' is-off'; ?>" data-tpl-card data-search="<?php echo e(strtolower($tk . ' ' . $labVal . ' ' . $bodyVal)); ?>">
                        <header class="tpl-card-head">
                            <input type="hidden" name="tpl_key[]" value="<?php echo e($tk); ?>">
                            <input type="text" name="tpl_label[]" class="tpl-label-input" value="<?php echo e($labVal); ?>" placeholder="<?php echo e($isEnMsg ? 'Template name' : 'اسم القالب'); ?>">
                            <span class="tpl-vars" title="<?php echo e($tk); ?>"><?php echo e($tk); ?></span>
                            <label class="tpl-on">
                                <input type="checkbox" class="tpl-on-input" name="tpl_on[<?php echo e($tk); ?>]" value="1" <?php echo $tplOnCard ? 'checked' : ''; ?>>
                                <i class="tpl-on-ui" aria-hidden="true"></i>
                                <span class="tpl-on-word"><?php echo e($tplOnCard ? ($isEnMsg ? 'On' : 'مفعّل') : ($isEnMsg ? 'Off' : 'متوقف')); ?></span>
                            </label>
                        </header>
                        <label class="tpl-face-lab"><?php echo e($isEnMsg ? 'Sample' : 'النموذج'); ?></label>
                        <div class="tpl-model" dir="auto"></div>
                        <label class="tpl-face-lab"><?php echo e($isEnMsg ? 'Template' : 'القالب'); ?></label>
                        <textarea name="tpl_body[]" rows="5" class="js-tpl-body" placeholder="<?php echo e($commonVars); ?>"><?php echo e($bodyVal); ?></textarea>
                        <div class="tpl-card-foot">
                            <span class="tpl-len"><?php echo function_exists('mb_strlen') ? mb_strlen($bodyVal, 'UTF-8') : strlen($bodyVal); ?> <?php echo e($isEnMsg ? 'chars' : 'حرف'); ?></span>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>

        <section class="tpl-assign panel">
            <div class="tpl-section-head">
                <div>
                    <h3><?php echo e($isEnMsg ? 'Assign templates to actions' : 'تخصيص القوالب للحركات'); ?></h3>
                    <p class="meta"><?php echo e($isEnMsg
                        ? 'Assign a template for each activation case (cash, credit, credit + old debts, debts appendix).'
                        : 'خصّص قالباً لكل حالة تفعيل (نقدي، آجل، آجل + ديون قديمة، ملحق الديون).'); ?></p>
                </div>
            </div>
            <div id="tplCaseMap">
                <?php foreach ($sysGroups as $g): ?>
                    <?php
                    $groupIsWatch = false;
                    foreach ($g['cases'] as $c0) {
                        if (isset($c0['key']) && strpos((string) $c0['key'], 'device_watch_') === 0) {
                            $groupIsWatch = true;
                            break;
                        }
                    }
                    ?>
                    <div class="tpl-case-group"<?php echo ($groupIsWatch && !$dwTplOn) ? ' hidden' : ''; ?>>
                        <h4><?php echo e($g['group']); ?></h4>
                        <div class="tpl-case-grid">
                            <?php foreach ($g['cases'] as $c): ?>
                                <?php
                                $caseKey = $c['key'];
                                $caseLab = $c['label'];
                                if (is_array($packCases) && array_key_exists($caseKey, $packCases)) {
                                    $stored = trim((string) $packCases[$caseKey]);
                                } else {
                                    $stored = isset($sTpl['wa_case_' . $caseKey]) ? trim((string) $sTpl['wa_case_' . $caseKey]) : null;
                                }
                                if ($stored === '__none__') {
                                    $sel = '__none__';
                                } elseif ($stored !== null && $stored !== '' && isset($catalog[$stored])) {
                                    $sel = $stored;
                                } else {
                                    $sel = isset($caseMap[$caseKey]) ? $caseMap[$caseKey] : '';
                                    if ($sel === '' || !isset($catalog[$sel])) {
                                        $sel = '__none__';
                                    }
                                }
                                $hasIssue = false;
                                foreach ($warnMsgs as $w) {
                                    if ($w['case'] === $caseKey) {
                                        $hasIssue = true;
                                        break;
                                    }
                                }
                                ?>
                                <label class="tpl-case-lab<?php echo $hasIssue ? ' is-warn' : ''; ?>" id="case-<?php echo e($caseKey); ?>">
                                    <span class="tpl-case-title"><?php echo e($caseLab); ?></span>
                                    <?php if (!empty($c['hint'])): ?>
                                        <span class="tpl-case-hint"><?php echo e($c['hint']); ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($c['vars'])): ?>
                                        <span class="tpl-case-vars"><?php echo e($c['vars']); ?></span>
                                    <?php endif; ?>
                                    <select name="wa_case_<?php echo e($caseKey); ?>" class="js-case-select">
                                        <option value="__none__"<?php echo $sel === '__none__' ? ' selected' : ''; ?>><?php echo e($isEnMsg ? '— Choose template —' : '— اختر قالباً —'); ?></option>
                                        <?php foreach ($catalog as $tk => $trow): ?>
                                            <option value="<?php echo e($tk); ?>"<?php echo $sel === $tk ? ' selected' : ''; ?>><?php echo e(isset($trow['label']) ? $trow['label'] : $tk); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <div class="tpl-lib-toolbar">
            <div>
                <strong><?php echo e($isEnMsg ? 'Templates' : 'القوالب'); ?></strong>
                <span class="meta" id="tplCountHint"><?php echo count($catalog); ?></span>
            </div>
            <input type="search" id="tplSearch" class="tpl-search" placeholder="<?php echo e($isEnMsg ? 'Filter templates…' : 'تصفية القوالب…'); ?>" autocomplete="off">
            <button type="button" class="btn secondary sm" id="tplAddBtn"><?php echo e($isEnMsg ? '+ Add template' : '+ إضافة قالب'); ?></button>
        </div>

        <div class="tpl-new panel" id="tplNewBox" hidden>
            <div class="form-grid tpl-new-grid">
                <div>
                    <label><?php echo e($isEnMsg ? 'Name' : 'الاسم'); ?></label>
                    <input type="text" name="tpl_new_label" id="tplNewLabel" placeholder="<?php echo e($isEnMsg ? 'e.g. Ramadan offer' : 'مثال: عرض رمضان'); ?>">
                </div>
                <div>
                    <label><?php echo e($isEnMsg ? 'Key (optional)' : 'مفتاح (اختياري)'); ?></label>
                    <input type="text" name="tpl_new_key" id="tplNewKey" dir="ltr" placeholder="my_template">
                </div>
            </div>
            <label class="tpl-new-body-lab"><?php echo e($isEnMsg ? 'Message text' : 'نص الرسالة'); ?></label>
            <textarea name="tpl_new_body" id="tplNewBody" rows="3" placeholder="<?php echo e($commonVars); ?>"></textarea>
            <div class="actions actions-tight" style="margin-top:8px">
                <button type="button" class="btn sm" id="tplNewConfirm"><?php echo e($isEnMsg ? 'Add to list' : 'أضف للقائمة'); ?></button>
                <button type="button" class="btn ghost sm" id="tplNewCancel"><?php echo e($isEnMsg ? 'Cancel' : 'إلغاء'); ?></button>
            </div>
        </div>

        <div class="tpl-grid" id="tplLib">
            <?php foreach ($catalog as $tk => $trow): ?>
                <?php
                if ($tk === 'device_watch_new' || $tk === 'device_watch_up' || $tk === 'device_watch_down') {
                    continue;
                }
                $inUseLabels = array();
                if (!empty($usedBy[$tk])) {
                    foreach ($usedBy[$tk] as $uck) {
                        $inUseLabels[] = isset($caseLabels[$uck]) ? $caseLabels[$uck] : $uck;
                    }
                }
                $bodyVal = isset($trow['body']) ? (string) $trow['body'] : '';
                if (function_exists('portal_setup_apply_text')) {
                    $bodyVal = portal_setup_apply_text($bodyVal);
                }
                $labVal = isset($trow['label']) ? (string) $trow['label'] : $tk;
                $tplOnCard = !array_key_exists('on', $trow) || !empty($trow['on']);
                $searchCard = strtolower($tk . ' ' . $labVal . ' ' . $bodyVal);
                ?>
                <article class="tpl-card<?php echo $tplOnCard ? '' : ' is-off'; ?>" data-tpl-card data-search="<?php echo e($searchCard); ?>">
                    <header class="tpl-card-head">
                        <input type="hidden" name="tpl_key[]" value="<?php echo e($tk); ?>">
                        <input type="text" name="tpl_label[]" class="tpl-label-input" value="<?php echo e($labVal); ?>" placeholder="<?php echo e($isEnMsg ? 'Template name' : 'اسم القالب'); ?>">
                        <span class="tpl-vars" title="<?php echo e($tk); ?>"><?php echo e($tk); ?></span>
                        <label class="tpl-on">
                            <input type="checkbox" class="tpl-on-input" name="tpl_on[<?php echo e($tk); ?>]" value="1" <?php echo $tplOnCard ? 'checked' : ''; ?>>
                            <i class="tpl-on-ui" aria-hidden="true"></i>
                            <span class="tpl-on-word"><?php echo e($tplOnCard ? ($isEnMsg ? 'On' : 'مفعّل') : ($isEnMsg ? 'Off' : 'متوقف')); ?></span>
                        </label>
                        <button type="button" class="btn ghost sm js-tpl-del"><?php echo e($isEnMsg ? 'Delete' : 'حذف'); ?></button>
                    </header>
                    <?php if ($inUseLabels): ?>
                        <p class="tpl-used"><?php echo e($isEnMsg ? 'Used by: ' : 'مستخدم في: '); ?><?php echo e(implode(' · ', $inUseLabels)); ?></p>
                    <?php endif; ?>
                    <label class="tpl-face-lab"><?php echo e($isEnMsg ? 'Sample' : 'النموذج'); ?></label>
                    <div class="tpl-model" dir="auto"></div>
                    <label class="tpl-face-lab"><?php echo e($isEnMsg ? 'Template' : 'القالب'); ?></label>
                    <textarea name="tpl_body[]" rows="4" class="js-tpl-body" placeholder="<?php echo e($commonVars); ?>"><?php echo e($bodyVal); ?></textarea>
                    <div class="tpl-card-foot">
                        <span class="tpl-len"><?php echo function_exists('mb_strlen') ? mb_strlen($bodyVal, 'UTF-8') : strlen($bodyVal); ?> <?php echo e($isEnMsg ? 'chars' : 'حرف'); ?></span>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>

        <div class="tpl-save is-sticky">
            <button class="btn" type="submit"><?php echo e(t('save')); ?></button>
            <span class="meta"><?php echo e($isEnMsg ? 'Saves text and choices for this account only.' : 'يحفظ النص والاختيارات لهذا الحساب فقط.'); ?></span>
        </div>
    </form>

    <template id="tplCardTpl">
        <article class="tpl-card" data-tpl-card data-search="">
            <header class="tpl-card-head">
                <input type="hidden" name="tpl_key[]" value="">
                <input type="text" name="tpl_label[]" class="tpl-label-input" value="" placeholder="<?php echo e($isEnMsg ? 'Template name' : 'اسم القالب'); ?>">
                <span class="tpl-vars"></span>
                <label class="tpl-on">
                    <input type="checkbox" class="tpl-on-input" name="tpl_on_new" value="1" checked>
                    <i class="tpl-on-ui" aria-hidden="true"></i>
                    <span class="tpl-on-word"><?php echo e($isEnMsg ? 'On' : 'مفعّل'); ?></span>
                </label>
                <button type="button" class="btn ghost sm js-tpl-del"><?php echo e($isEnMsg ? 'Delete' : 'حذف'); ?></button>
            </header>
            <label class="tpl-face-lab"><?php echo e($isEnMsg ? 'Sample' : 'النموذج'); ?></label>
            <div class="tpl-model" dir="auto"></div>
            <label class="tpl-face-lab"><?php echo e($isEnMsg ? 'Template' : 'القالب'); ?></label>
            <textarea name="tpl_body[]" rows="4" class="js-tpl-body" placeholder="<?php echo e($commonVars); ?>"></textarea>
            <div class="tpl-card-foot"><span class="tpl-len">0 <?php echo e($isEnMsg ? 'chars' : 'حرف'); ?></span></div>
        </article>
    </template>
    <script>
    (function () {
      var form = document.getElementById('tplDynForm');
      var lib = document.getElementById('tplLib');
      var tplNode = document.getElementById('tplCardTpl');
      var addBtn = document.getElementById('tplAddBtn');
      var newBox = document.getElementById('tplNewBox');
      var newConfirm = document.getElementById('tplNewConfirm');
      var newCancel = document.getElementById('tplNewCancel');
      var search = document.getElementById('tplSearch');
      var countHint = document.getElementById('tplCountHint');
      var charsWord = <?php echo json_encode($isEnMsg ? 'chars' : 'حرف'); ?>;
      var confirmDel = <?php echo json_encode($isEnMsg
          ? 'Delete this template? Reassign actions that used it.'
          : 'تحذف هذا القالب؟ عيّن قالباً آخر للحركات اللي كانت تستخدمه.'); ?>;
      var needOne = <?php echo json_encode($isEnMsg ? 'Keep at least one template.' : 'لازم يبقى قالب واحد على الأقل.'); ?>;
      var onWord = <?php echo json_encode($isEnMsg ? 'On' : 'مفعّل'); ?>;
      var offWord = <?php echo json_encode($isEnMsg ? 'Off' : 'متوقف'); ?>;
      var pickLabel = <?php echo json_encode($isEnMsg ? '— Choose template —' : '— اختر قالباً —'); ?>;

      function slugify(s) {
        s = String(s || '').toLowerCase().replace(/[^a-z0-9_]+/g, '_').replace(/_+/g, '_').replace(/^_|_$/g, '');
        if (!s) s = 'tpl_' + Math.random().toString(36).slice(2, 8);
        if (s.length > 40) s = s.slice(0, 40).replace(/_+$/, '');
        return s;
      }
      function tplCards() {
        return document.querySelectorAll('#dwMsgs [data-tpl-card], #tplLib [data-tpl-card]');
      }
      function existingKeys() {
        var keys = {}, inputs = form ? form.querySelectorAll('input[name="tpl_key[]"]') : [];
        for (var i = 0; i < inputs.length; i++) keys[inputs[i].value] = true;
        return keys;
      }
      function uniqueKey(base) {
        var keys = existingKeys(), k = slugify(base), n = 2;
        if (!keys[k]) return k;
        while (keys[k + '_' + n]) n++;
        return k + '_' + n;
      }
      var sampleVars = {
        name: 'أحمد', package: 'الباقة', qty: '4', price: '85,000 د.ع',
        total: '340,000 د.ع', debt: '85,000 د.ع', from: '2026-10-01', to: '2026-11-01',
        amount: '85,000 د.ع', month: 'تشرين', notes: 'ملاحظة', days: '3',
        days_passed: '10', remaining: '0', grace: '3',
        site: 'OB4', ip: '10.15.9.2', link: 'http://10.15.9.2',
        time: '2026-12-04 13:30', state: '🟢 اشتغال', kind: 'لنك'
      };
      function moneyJoin(n) {
        var x = Math.round(n);
        var s = String(Math.abs(x));
        var out = '';
        while (s.length > 3) {
          out = ',' + s.slice(-3) + out;
          s = s.slice(0, -3);
        }
        return (x < 0 ? '-' : '') + s + out + ' د.ع';
      }
      function fillSample(text) {
        var out = String(text || '');
        out = out.replace(/\{[A-Za-z0-9_]+\}(?:\s*\+\s*\{[A-Za-z0-9_]+\})+/g, function (expr) {
          var keys = expr.match(/\{([A-Za-z0-9_]+)\}/g) || [];
          var sum = 0;
          var i;
          for (i = 0; i < keys.length; i++) {
            var k = keys[i].slice(1, -1);
            var raw = sampleVars[k] || '';
            var num = String(raw).replace(/,/g, '').match(/-?\d+(?:\.\d+)?/);
            if (!num) return expr;
            sum += parseFloat(num[0]);
          }
          return moneyJoin(sum);
        });
        var key;
        for (key in sampleVars) {
          if (!Object.prototype.hasOwnProperty.call(sampleVars, key)) continue;
          out = out.split('{' + key + '}').join(sampleVars[key]);
        }
        return out.trim() === '' ? '—' : out;
      }
      function paintModel(card) {
        var ta = card.querySelector('.js-tpl-body');
        var box = card.querySelector('.tpl-model');
        if (!ta || !box) return;
        box.textContent = fillSample(ta.value);
      }
      function updateLen(card) {
        var ta = card.querySelector('.js-tpl-body');
        var el = card.querySelector('.tpl-len');
        if (!ta || !el) return;
        el.textContent = String(ta.value.length) + ' ' + charsWord;
        paintModel(card);
      }
      function refreshCount() {
        if (!lib || !countHint) return;
        countHint.textContent = String(lib.querySelectorAll('[data-tpl-card]:not(.is-hidden)').length);
      }
      function rebuildCaseOptions() {
        var cards = tplCards();
        var opts = [{ v: '__none__', t: pickLabel }];
        for (var i = 0; i < cards.length; i++) {
          var keyEl = cards[i].querySelector('input[name="tpl_key[]"]');
          var labEl = cards[i].querySelector('input[name="tpl_label[]"]');
          if (!keyEl) continue;
          opts.push({ v: keyEl.value, t: (labEl && labEl.value) ? labEl.value : keyEl.value });
        }
        var sels = document.querySelectorAll('.js-case-select');
        for (var s = 0; s < sels.length; s++) {
          var cur = sels[s].value;
          sels[s].innerHTML = '';
          for (var o = 0; o < opts.length; o++) {
            var op = document.createElement('option');
            op.value = opts[o].v;
            op.textContent = opts[o].t;
            sels[s].appendChild(op);
          }
          var ok = false;
          for (var o2 = 0; o2 < opts.length; o2++) if (opts[o2].v === cur) ok = true;
          sels[s].value = ok ? cur : '__none__';
        }
      }
      function paintOn(card) {
        var on = card.querySelector('.tpl-on-input');
        var word = card.querySelector('.tpl-on-word');
        if (!on) return;
        card.classList.toggle('is-off', !on.checked);
        if (word) word.textContent = on.checked ? onWord : offWord;
      }
      function bindCard(card) {
        var on = card.querySelector('.tpl-on-input');
        if (on) on.addEventListener('change', function () { paintOn(card); });
        paintOn(card);
        var del = card.querySelector('.js-tpl-del');
        if (del) {
          del.addEventListener('click', function () {
            var cards = tplCards();
            if (cards.length <= 1) { alert(needOne); return; }
            if (!window.confirm(confirmDel)) return;
            card.parentNode.removeChild(card);
            rebuildCaseOptions();
            refreshCount();
          });
        }
        var lab = card.querySelector('input[name="tpl_label[]"]');
        if (lab) lab.addEventListener('input', rebuildCaseOptions);
        var ta = card.querySelector('.js-tpl-body');
        if (ta) {
          ta.addEventListener('input', function () { updateLen(card); });
          updateLen(card);
        }
      }
      function addTemplateFromNew() {
        var labelEl = document.getElementById('tplNewLabel');
        var keyEl = document.getElementById('tplNewKey');
        var bodyEl = document.getElementById('tplNewBody');
        var label = labelEl ? String(labelEl.value || '').trim() : '';
        var keyRaw = keyEl ? String(keyEl.value || '').trim() : '';
        var body = bodyEl ? String(bodyEl.value || '') : '';
        if (!label && !body) {
          alert(<?php echo json_encode($isEnMsg ? 'Enter a name or message text.' : 'اكتب اسم القالب أو نص الرسالة.'); ?>);
          return;
        }
        if (!label) label = keyRaw || 'template';
        var key = uniqueKey(keyRaw || label);
        var node = document.importNode(tplNode.content, true);
        var card = node.querySelector('[data-tpl-card]');
        card.querySelector('input[name="tpl_key[]"]').value = key;
        var on = card.querySelector('.tpl-on-input');
        if (on) {
          on.name = 'tpl_on[' + key + ']';
          on.checked = true;
        }
        card.querySelector('input[name="tpl_label[]"]').value = label;
        var badge = card.querySelector('.tpl-vars');
        if (badge) badge.textContent = key;
        card.querySelector('textarea[name="tpl_body[]"]').value = body;
        card.setAttribute('data-search', (key + ' ' + label + ' ' + body).toLowerCase());
        lib.insertBefore(card, lib.firstChild);
        bindCard(card);
        rebuildCaseOptions();
        refreshCount();
        if (labelEl) labelEl.value = '';
        if (keyEl) keyEl.value = '';
        if (bodyEl) bodyEl.value = '';
        if (newBox) newBox.setAttribute('hidden', 'hidden');
      }
      var cards0 = tplCards();
      for (var i = 0; i < cards0.length; i++) bindCard(cards0[i]);
      if (addBtn && newBox) {
        addBtn.addEventListener('click', function () {
          newBox.removeAttribute('hidden');
          var labelEl = document.getElementById('tplNewLabel');
          if (labelEl) try { labelEl.focus(); } catch (e) {}
        });
      }
      if (newConfirm) newConfirm.addEventListener('click', addTemplateFromNew);
      if (newCancel) {
        newCancel.addEventListener('click', function () {
          if (newBox) newBox.setAttribute('hidden', 'hidden');
        });
      }
      if (search && lib) {
        search.addEventListener('input', function () {
          var q = String(search.value || '').toLowerCase().trim();
          var cards = lib.querySelectorAll('[data-tpl-card]');
          for (var i = 0; i < cards.length; i++) {
            var hay = cards[i].getAttribute('data-search') || '';
            cards[i].classList.toggle('is-hidden', !!(q && hay.indexOf(q) === -1));
          }
          refreshCount();
        });
      }
      refreshCount();
    })();
    </script>

<?php elseif ($mode === 'log'): ?>
    <?php
    $logQs = '';
    if ($logSize !== 'all') {
        $logQs .= '&n=' . rawurlencode($logSize);
    }
    if ($logQ !== '') {
        $logQs .= '&q=' . rawurlencode($logQ);
    }
    if ($logType !== '') {
        $logQs .= '&type=' . rawurlencode($logType);
    }
    if ($logStatus !== '') {
        $logQs .= '&status=' . rawurlencode($logStatus);
    }
    ?>
    <form method="get" class="msg-toolbar">
        <input type="hidden" name="mode" value="log">
        <input name="q" value="<?php echo e($logQ); ?>" placeholder="<?php echo e($isEnMsg ? 'Search message text, name, phone…' : 'بحث بنص الرسالة أو الاسم أو الرقم…'); ?>">
        <select name="type">
            <option value=""><?php echo e($isEnMsg ? 'All types' : 'كل الأنواع'); ?></option>
            <option value="auto"<?php echo $logType === 'auto' ? ' selected' : ''; ?>><?php echo e($isEnMsg ? 'Automatic only' : 'التلقائي فقط'); ?></option>
            <option value="activation"<?php echo $logType === 'activation' ? ' selected' : ''; ?>><?php echo e($isEnMsg ? 'Activation' : 'تفعيل'); ?></option>
            <option value="reminder_debt"<?php echo $logType === 'reminder_debt' ? ' selected' : ''; ?>><?php echo e($isEnMsg ? 'Debt reminder' : 'تذكير دين'); ?></option>
            <option value="unpaid_overdue"<?php echo $logType === 'unpaid_overdue' ? ' selected' : ''; ?>><?php echo e($isEnMsg ? 'Unpaid / delay' : 'تأخير الدين'); ?></option>
            <option value="expiry_auto"<?php echo $logType === 'expiry_auto' ? ' selected' : ''; ?>><?php echo e($isEnMsg ? 'Expiry auto' : 'قرب الانتهاء'); ?></option>
            <option value="cards"<?php echo $logType === 'cards' ? ' selected' : ''; ?>><?php echo e($isEnMsg ? 'Cards (all)' : 'الكروت (الكل)'); ?></option>
            <option value="card_transfer"<?php echo $logType === 'card_transfer' ? ' selected' : ''; ?>><?php echo e($isEnMsg ? 'Card transfer' : 'تحويل كروت'); ?></option>
            <option value="card_pull"<?php echo $logType === 'card_pull' ? ' selected' : ''; ?>><?php echo e($isEnMsg ? 'Card pull' : 'سحب كروت'); ?></option>
            <option value="card_payment"<?php echo $logType === 'card_payment' ? ' selected' : ''; ?>><?php echo e($isEnMsg ? 'Card payment' : 'تسديد كروت'); ?></option>
            <option value="card_return"<?php echo $logType === 'card_return' ? ' selected' : ''; ?>><?php echo e($isEnMsg ? 'Card return' : 'استرجاع كروت'); ?></option>
        </select>
        <select name="status">
            <option value=""><?php echo e($isEnMsg ? 'All statuses' : 'كل الحالات'); ?></option>
            <option value="1"<?php echo $logStatus === '1' ? ' selected' : ''; ?>><?php echo e($isEnMsg ? 'Sent' : 'تم'); ?></option>
            <option value="0"<?php echo $logStatus === '0' ? ' selected' : ''; ?>><?php echo e($isEnMsg ? 'Failed' : 'فشل'); ?></option>
        </select>
        <button class="btn secondary sm" type="submit"><?php echo e($isEnMsg ? 'Search' : 'بحث'); ?></button>
        <?php if ($logQ !== '' || $logType !== '' || $logStatus !== ''): ?>
            <a class="btn ghost sm" href="messages.php?mode=log"><?php echo e(t('show_all')); ?></a>
        <?php endif; ?>
        <span class="meta msg-count"><?php echo (int) $logTotal; ?> <?php echo e($isEnMsg ? 'messages' : 'رسالة'); ?></span>
        <span class="meta msg-size">
            <?php
            $sizeLinks = array('all' => ($isEnMsg ? 'All' : 'الكل'), '100' => '100', '40' => '40');
            foreach ($sizeLinks as $sk => $sl) {
                $on = ($logSize === $sk);
                $href = 'messages.php?mode=log' . ($sk === 'all' ? '' : '&n=' . rawurlencode($sk));
                if ($logQ !== '') {
                    $href .= '&q=' . rawurlencode($logQ);
                }
                if ($logType !== '') {
                    $href .= '&type=' . rawurlencode($logType);
                }
                if ($logStatus === '0' || $logStatus === '1') {
                    $href .= '&status=' . rawurlencode($logStatus);
                }
                echo $on
                    ? '<strong>' . e($sl) . '</strong>'
                    : '<a href="' . e($href) . '">' . e($sl) . '</a>';
                echo ' ';
            }
            ?>
        </span>
    </form>
    <form method="post" id="msgLogBulkForm">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" id="logBulkAction" value="retry_log_bulk">
        <input type="hidden" name="log_id" id="logRetryId" value="">
        <input type="hidden" name="q" value="<?php echo e($logQ); ?>">
        <input type="hidden" name="type" value="<?php echo e($logType); ?>">
        <input type="hidden" name="status" value="<?php echo e($logStatus); ?>">
        <input type="hidden" name="page" value="<?php echo (int) $logPage; ?>">
        <p class="msg-live-note"><?php echo e($isEnMsg
            ? 'Failed messages send themselves in the background when WhatsApp links again, the internet returns, or the subscriber gets a number. No number means no tries.'
            : 'الرسائل الفاشلة تنرسل وحدها بالخلفية إذا رجع ربط الواتساب، أو رجع النت، أو صار للمشترك رقم. إذا ما عنده رقم ما نحاول.'); ?></p>
        <div class="msg-bulk-bar">
            <button class="btn secondary sm" type="submit" onclick="return logBulkGo('retry_log_bulk')"><?php echo e($isEnMsg ? 'Resend selected' : 'إعادة إرسال المحدد'); ?></button>
            <button class="btn danger sm" type="submit" data-wait-label="<?php echo e($isEnMsg ? 'Deleting…' : 'جاري الحذف…'); ?>" onclick="return logBulkGo('delete_log_bulk')"><?php echo e($isEnMsg ? 'Delete selected' : 'حذف المحدد'); ?></button>
            <span class="meta" id="logBulkCount">0 <?php echo e($isEnMsg ? 'selected' : 'محدد'); ?></span>
        </div>
    <div class="table-wrap msg-table-wrap">
        <table class="table-compact log-table" id="msgLogTable">
            <colgroup>
                <col class="log-col-check">
                <col class="log-col-when">
                <col class="log-col-name">
                <col class="log-col-phone">
                <col class="log-col-type">
                <col class="log-col-status">
                <col class="log-col-body">
                <col class="log-col-act">
            </colgroup>
            <thead>
            <tr>
                <th class="sub-check-cell"><input type="checkbox" id="logCheckAll" title="<?php echo e($isEnMsg ? 'Select page' : 'تحديد الصفحة'); ?>"></th>
                <th><?php echo e($isEnMsg ? 'When' : 'الوقت'); ?></th>
                <th><?php echo e(t('name')); ?></th>
                <th class="log-phone-h"><?php echo e(t('phone')); ?></th>
                <th><?php echo e($isEnMsg ? 'Type' : 'النوع'); ?></th>
                <th><?php echo e($isEnMsg ? 'Status' : 'الحالة'); ?></th>
                <th><?php echo e($isEnMsg ? 'Message' : 'نص الرسالة'); ?></th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$logRows): ?>
                <tr><td colspan="8" class="msg-empty"><?php echo e($isEnMsg ? 'No messages yet' : 'ماكو رسائل بالسجل بعد'); ?></td></tr>
            <?php endif; ?>
            <?php foreach ($logRows as $row): ?>
                <?php
                $ok = !empty($row['success']);
                $resolved = !$ok && !empty($logResolvedMap[(int) $row['id']]);
                $bodyFull = (string) $row['body'];
                $bodyShort = $bodyFull;
                if (function_exists('mb_substr')) {
                    if (mb_strlen($bodyShort, 'UTF-8') > 90) {
                        $bodyShort = mb_substr($bodyShort, 0, 90, 'UTF-8') . '…';
                    }
                } elseif (strlen($bodyShort) > 120) {
                    $bodyShort = substr($bodyShort, 0, 120) . '…';
                }
                $bodyShort = str_replace(array("\r\n", "\n", "\r"), ' ', $bodyShort);
                $rowCls = $ok ? '' : ($resolved ? 'row-msg-resolved' : 'row-msg-fail');
                ?>
                <tr class="<?php echo e($rowCls); ?>"
                    data-log-id="<?php echo (int) $row['id']; ?>"
                    data-log-fail="<?php echo (!$ok && !$resolved) ? '1' : '0'; ?>">
                    <td class="sub-check-cell"><input type="checkbox" class="log-check" name="ids[]" value="<?php echo (int) $row['id']; ?>"></td>
                    <td class="nowrap log-when" title="<?php echo e($row['created_at']); ?>">
                        <span class="log-when-full"><?php echo e($row['created_at']); ?></span>
                        <span class="log-when-short"><?php
                        $whenRaw = (string) $row['created_at'];
                        $whenShort = $whenRaw;
                        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}:\d{2})/', $whenRaw, $whenM)) {
                            $whenShort = $whenM[3] . '-' . $whenM[2] . ' ' . $whenM[4];
                        }
                        echo e($whenShort);
                        ?></span>
                    </td>
                    <td class="log-name">
                        <?php
                        $logWho = '';
                        if (!empty($row['subscriber_id'])) {
                            $logWho = $row['subscriber_name'] ? (string) $row['subscriber_name'] : ('#' . (int) $row['subscriber_id']);
                        } else {
                            $pk = preg_replace('/\D+/', '', (string) $row['phone']);
                            if (strlen($pk) >= 10) {
                                $pk = substr($pk, -10);
                            }
                            if ($pk !== '' && isset($agentByPhone[$pk])) {
                                $logWho = (string) $agentByPhone[$pk];
                            }
                        }
                        ?>
                        <?php if (!empty($row['subscriber_id'])): ?>
                            <?php
                            $logUser = isset($row['subscriber_user']) ? trim((string) $row['subscriber_user']) : '';
                            $logHref = ($logUser !== '' && function_exists('sas_user_url'))
                                ? sas_user_url($logUser)
                                : ('subscriber.php?id=' . (int) $row['subscriber_id']);
                            ?>
                            <a href="<?php echo e($logHref); ?>"><?php echo e($logWho); ?></a>
                        <?php elseif ($logWho !== ''): ?>
                            <span class="log-agent"><?php echo e($logWho); ?></span>
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>
                    <td class="log-phone"<?php echo !empty($row['from_phone']) ? (' title="' . e(($isEnMsg ? 'From ' : 'من ') . format_phone_display($row['from_phone'])) . '"') : ''; ?>>
                        <span class="log-phone-main"><?php echo e(format_phone_display($row['phone'])); ?></span>
                    </td>
                    <td class="log-type"><small><?php echo e(message_type_title($row['message_type'])); ?></small></td>
                    <?php
                    $failText = (!$ok && function_exists('message_log_fail_text')) ? message_log_fail_text($row) : '';
                    ?>
                    <?php
                        $statusTip = '';
                        if (!$ok && function_exists('message_log_live_tip')) {
                            $statusTip = message_log_live_tip($row, $isEnMsg ? 'en' : 'ar');
                        }
                        if ($statusTip === '' && $failText !== '') {
                            $statusTip = $failText;
                        }
                    ?>
                    <td class="msg-status-log" data-log-live="<?php echo (!$ok && !$resolved) ? (int) $row['id'] : 0; ?>"<?php echo ($statusTip !== '' && !$ok) ? (' title="' . e($statusTip) . '"') : ''; ?>>
                        <?php
                        $tryN = isset($row['attempt']) ? (int) $row['attempt'] : 0;
                        if ($tryN < 1) {
                            $tryN = 1;
                        }
                        if ($tryN > 3) {
                            $tryN = 3;
                        }
                        $tryWaiting = !$ok && !empty($row['next_retry_at']);
                        $inQueue = !$ok && !empty($row['queued_at']);
                        $showTry = !$ok && ($tryWaiting || $tryN > 1);
                        ?>
                        <?php if ($ok): ?>
                            <span class="msg-st-line"><span class="dot-msg ok" title="<?php echo e($isEnMsg ? 'Sent' : 'تم'); ?>"></span><span class="msg-ok-word"><?php echo e($isEnMsg ? 'OK' : 'تم'); ?></span></span>
                        <?php elseif ($resolved): ?>
                            <span class="msg-st-line"><span class="dot-msg resolved"></span><span class="msg-resolved-ok" title="<?php echo e($statusTip !== '' ? $statusTip : ($isEnMsg ? 'Failure reason is not stored' : 'ماكو سبب محفوظ')); ?>"><?php echo e($isEnMsg ? 'Processed' : 'تمت المعالجة'); ?></span></span>
                        <?php else: ?>
                            <?php
                            $liveHtml = function_exists('message_log_live_html') ? message_log_live_html($row, $isEnMsg ? 'en' : 'ar') : '';
                            ?>
                            <?php if ($liveHtml !== ''): ?>
                                <?php echo $liveHtml; ?>
                            <?php else: ?>
                            <span class="msg-st-line"><span class="dot-msg fail"></span><span><?php echo e($isEnMsg ? 'Fail' : 'فشل'); ?></span><?php if ($showTry): ?><span class="msg-try"><?php echo (int) $tryN; ?>/3</span><?php endif; ?></span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td class="log-details msg-log-body" title="<?php echo e($bodyFull); ?>">
                        <div class="msg-log-clip"><?php echo e($bodyShort); ?></div>
                    </td>
                    <td class="acts-cell">
                        <?php if ($ok || (!$ok && !$resolved)): ?>
                            <button class="link-act" type="submit" value="<?php echo (int) $row['id']; ?>" onclick="document.getElementById('logBulkAction').value='retry_log'; document.getElementById('logRetryId').value=this.value; var bf=document.getElementById('msgLogBulkForm'); if(bf) bf.setAttribute('data-no-wait','1');" title="<?php echo e($isEnMsg ? 'Resend' : 'إعادة إرسال'); ?>">↻</button>
                        <?php elseif ($resolved): ?>
                            <button class="link-act" type="submit" value="<?php echo (int) $row['id']; ?>" onclick="document.getElementById('logBulkAction').value='retry_log'; document.getElementById('logRetryId').value=this.value; var bf=document.getElementById('msgLogBulkForm'); if(bf) bf.setAttribute('data-no-wait','1');" title="<?php echo e($isEnMsg ? 'Resend' : 'إعادة إرسال'); ?>">↻</button>
                            <span class="msg-resolved-arrow acts-resolved" title="<?php echo e($failText !== '' ? $failText : ($isEnMsg ? 'Failure reason is not stored' : 'ماكو سبب محفوظ')); ?>">→</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    </form>
    <?php if ($logPages > 1): ?>
        <div class="actions actions-tight" style="margin-top:10px">
            <?php if ($logPage > 1): ?>
                <a class="btn ghost sm" href="messages.php?mode=log&page=<?php echo (int) ($logPage - 1) . $logQs; ?>">‹</a>
            <?php endif; ?>
            <span class="meta" style="margin:0"><?php echo (int) $logPage; ?> / <?php echo (int) $logPages; ?></span>
            <?php if ($logPage < $logPages): ?>
                <a class="btn ghost sm" href="messages.php?mode=log&page=<?php echo (int) ($logPage + 1) . $logQs; ?>">›</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <form method="post" id="msgLogDeleteForm" style="display:none" data-wait-label="<?php echo e($isEnMsg ? 'Deleting…' : 'جاري الحذف…'); ?>">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="delete_log">
        <input type="hidden" name="log_id" id="msgLogDeleteId" value="">
        <input type="hidden" name="q" value="<?php echo e($logQ); ?>">
        <input type="hidden" name="type" value="<?php echo e($logType); ?>">
        <input type="hidden" name="status" value="<?php echo e($logStatus); ?>">
        <input type="hidden" name="page" value="<?php echo (int) $logPage; ?>">
    </form>
    <div id="msgLogCtx" class="msg-log-ctx" hidden>
        <button type="button" id="msgLogCtxDel"><?php echo e($isEnMsg ? 'Delete failed message' : 'حذف رسالة الفشل'); ?></button>
    </div>
    <style>
      .msg-sent-badge {
        display: inline-flex; align-items: center; gap: 5px;
        margin-inline-start: 8px; font-size: 12px; font-weight: 600; color: #15803d;
        background: #dcfce7; border-radius: 999px; padding: 2px 8px;
      }
      .msg-sent-badge .dot-msg {
        width: 8px; height: 8px; border-radius: 50%; display: inline-block; background: #22c55e;
      }
      tr.msg-row-notified td { background: rgba(34, 197, 94, 0.04); }
      .msg-log-ctx {
        position: fixed; z-index: 9999; min-width: 160px;
        background: #fff; border: 1px solid #e2e8f0; border-radius: 10px;
        box-shadow: 0 10px 30px rgba(15, 23, 42, 0.15); padding: 6px;
      }
      .msg-log-ctx button {
        display: block; width: 100%; text-align: start; border: 0; background: transparent;
        padding: 8px 10px; border-radius: 8px; cursor: pointer; color: #b91c1c; font-weight: 600;
      }
      .msg-log-ctx button:hover { background: #fef2f2; }
      #msgLogTable { width: 100%; }
      @media (min-width: 641px) {
        #msgLogTable { table-layout: fixed; }
        #msgLogTable .log-col-check { width: 42px; }
        #msgLogTable .log-col-when { width: 168px; }
        #msgLogTable .log-col-name { width: 132px; }
        #msgLogTable .log-col-phone { width: 132px; }
        #msgLogTable .log-col-type { width: 108px; }
        #msgLogTable .log-col-status { width: 156px; }
        #msgLogTable .log-col-act { width: 44px; }
        #msgLogTable th,
        #msgLogTable td {
          vertical-align: middle;
          height: 46px;
          white-space: nowrap;
          overflow: hidden;
          text-overflow: ellipsis;
        }
        #msgLogTable .msg-log-clip {
          display: block;
          white-space: nowrap;
          overflow: hidden;
          text-overflow: ellipsis;
          line-height: 46px;
          max-height: 46px;
          -webkit-line-clamp: unset;
        }
        #msgLogTable th.log-phone-h,
        #msgLogTable td.log-phone {
          text-align: center !important;
        }
        #msgLogTable .msg-live {
          max-width: 100%;
          height: 28px;
          padding: 0 8px;
          border-radius: 999px;
          background: rgba(37, 99, 235, 0.08);
        }
        #msgLogTable .msg-live b {
          overflow: hidden;
          text-overflow: ellipsis;
          font-weight: 800;
        }
        #msgLogTable .msg-st-line { height: 28px; }
      }
      #msgLogTable tr.row-msg-fail { cursor: context-menu; }
      .msg-bulk-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 0 0 10px; }
      #msgLogTable .sub-check-cell { width: 36px; text-align: center; }
      .msg-from-line { margin-top: 3px; font-size: 11px; font-weight: 700; color: #0f766e; direction: ltr; text-align: start; }
      .msg-fail-why { margin-top: 4px; max-width: 220px; font-size: 11px; font-weight: 700; color: #9f1239; line-height: 1.35; }
      .msg-try { display: inline-block; margin-inline-start: 6px; padding: 1px 6px; border-radius: 999px; background: #ffedd5; color: #9a3412; font-size: 11px; font-weight: 800; }
      .msg-live-note { margin: 0 0 10px; color: #475569; font-size: 13px; font-weight: 700; line-height: 1.6; }
      .msg-live { display: inline-flex; align-items: center; gap: 6px; font-weight: 800; font-size: 12px; color: #0f766e; }
      .msg-live b { font-weight: 800; }
      .msg-ring {
        width: 18px; height: 18px; border-radius: 50%; box-sizing: border-box; flex: 0 0 auto;
        border: 2px solid #d1fae5; border-top-color: #0f766e;
        animation: msgRingSpin .8s linear infinite;
      }
      .msg-live.is-wait { color: #b45309; }
      .msg-live.is-wait .msg-ring { border-color: #fde68a; border-top-color: #d97706; animation-duration: 1.4s; }
      .msg-live.is-link, .msg-live.is-net { color: #1d4ed8; }
      .msg-live.is-link .msg-ring, .msg-live.is-net .msg-ring { border-color: #dbeafe; border-top-color: #2563eb; animation-duration: 1.5s; }
      .msg-live.is-nophone { color: #64748b; }
      .msg-live.is-nophone .msg-ring { border-color: #e2e8f0; border-top-color: #e2e8f0; animation: none; }
      @keyframes msgRingSpin { to { transform: rotate(360deg); } }
      .log-when-short { display: none; }
      #msgLogTable .msg-log-clip {
        display: block;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        line-height: 1.4;
        max-height: none;
      }
      @media (max-width: 640px) {
        .msg-live { font-size: 11px; gap: 4px; }
        .msg-ring { width: 16px; height: 16px; }
        .msg-live-note {
          font-size: 12px;
          display: -webkit-box;
          -webkit-line-clamp: 2;
          -webkit-box-orient: vertical;
          overflow: hidden;
        }
        .msg-table-wrap { overflow: visible; }
        #msgLogTable { width: 100%; min-width: 0; }
        #msgLogTable thead { display: none; }
        #msgLogTable tbody tr {
          display: grid;
          grid-template-columns: 22px minmax(0, 1fr) auto;
          grid-template-areas:
            "chk type status"
            "chk when phone"
            "name name name"
            "body body body"
            "act act act";
          gap: 2px 8px;
          padding: 8px 10px;
          border-bottom: 1px solid #e8eef5;
        }
        #msgLogTable td {
          display: block;
          width: auto !important;
          max-width: none !important;
          padding: 0 !important;
          border: 0 !important;
          background: transparent !important;
          font-size: 12px;
        }
        #msgLogTable td.sub-check-cell { grid-area: chk; align-self: start; }
        #msgLogTable td.log-type { grid-area: type; }
        #msgLogTable td.log-type small { font-size: 12.5px; font-weight: 800; color: #0f172a; }
        #msgLogTable td.msg-status-log { grid-area: status; justify-self: end; white-space: nowrap; }
        #msgLogTable td.log-when { grid-area: when; color: #64748b; font-size: 11px; }
        #msgLogTable .log-when-full { display: none; }
        #msgLogTable .log-when-short { display: inline; }
        #msgLogTable td.log-phone {
          grid-area: phone;
          justify-self: end;
          font-size: 11px;
          text-align: center !important;
        }
        #msgLogTable td.log-name {
          grid-area: name;
          font-weight: 800;
          white-space: nowrap;
          overflow: hidden;
          text-overflow: ellipsis;
        }
        #msgLogTable td.msg-log-body { grid-area: body; }
        #msgLogTable td.acts-cell { grid-area: act; }
        #msgLogTable td.acts-cell:not(:has(button)) { display: none; }
        #msgLogTable .msg-fail-why { max-width: none; }
      }
      .msg-st-line { display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; vertical-align: middle; }
      .msg-ok-word { color: #15803d; font-weight: 800; }
      #msgLogTable tr.row-msg-fail .msg-ok-word { color: #15803d; }
      #msgLogTable .msg-status-log { white-space: nowrap; vertical-align: middle; }
      .msg-resolved-ok { cursor: help; }
    </style>
    <script>
    function logBulkGo(action) {
      var boxes = document.querySelectorAll('#msgLogBulkForm .log-check:checked');
      var form = document.getElementById('msgLogBulkForm');
      if (!boxes.length) {
        var emptyMsg = <?php echo json_encode($isEnMsg ? 'Select messages first.' : 'حدد رسائل أولاً.'); ?>;
        if (window.showCornerToast) window.showCornerToast(emptyMsg, 'error');
        return false;
      }
      var n = boxes.length;
      if (action === 'delete_log_bulk') {
        if (form) form.removeAttribute('data-no-wait');
        if (!confirm(<?php echo json_encode($isEnMsg ? 'Delete the selected messages from the log?' : 'تحذف الرسائل المحددة من السجل؟'); ?> + ' (' + n + ')')) {
          return false;
        }
      } else if (form) {
        form.setAttribute('data-no-wait', '1');
      }
      var act = document.getElementById('logBulkAction');
      if (act) act.value = action;
      return true;
    }
    (function () {
      var all = document.getElementById('logCheckAll');
      var countEl = document.getElementById('logBulkCount');
      function boxes() {
        return document.querySelectorAll('#msgLogBulkForm .log-check');
      }
      function paint() {
        var n = document.querySelectorAll('#msgLogBulkForm .log-check:checked').length;
        if (countEl) countEl.textContent = n + ' ' + <?php echo json_encode($isEnMsg ? 'selected' : 'محدد'); ?>;
      }
      if (all) {
        all.addEventListener('change', function () {
          var list = boxes();
          for (var i = 0; i < list.length; i++) list[i].checked = all.checked;
          paint();
        });
      }
      var form = document.getElementById('msgLogBulkForm');
      if (form) {
        form.addEventListener('change', function (e) {
          if (e.target && e.target.classList && e.target.classList.contains('log-check')) paint();
        });
      }
      paint();
    })();
    </script>
    <script>
    (function () {
      var menu = document.getElementById('msgLogCtx');
      var delBtn = document.getElementById('msgLogCtxDel');
      var form = document.getElementById('msgLogDeleteForm');
      var idInput = document.getElementById('msgLogDeleteId');
      var activeId = 0;
      function hide() {
        if (menu) menu.hidden = true;
        activeId = 0;
      }
      document.addEventListener('click', hide);
      document.addEventListener('scroll', hide, true);
      var table = document.getElementById('msgLogTable');
      if (table) {
        table.addEventListener('contextmenu', function (e) {
          var tr = e.target && e.target.closest ? e.target.closest('tr[data-log-fail="1"]') : null;
          if (!tr) return;
          e.preventDefault();
          activeId = parseInt(tr.getAttribute('data-log-id') || '0', 10) || 0;
          if (!menu || activeId <= 0) return;
          menu.hidden = false;
          var x = e.clientX;
          var y = e.clientY;
          menu.style.left = Math.min(window.innerWidth - 180, Math.max(8, x)) + 'px';
          menu.style.top = Math.min(window.innerHeight - 60, Math.max(8, y)) + 'px';
        });
      }
      if (delBtn) {
        delBtn.addEventListener('click', function (e) {
          e.preventDefault();
          e.stopPropagation();
          if (activeId <= 0 || !form || !idInput) return;
          if (!confirm(<?php echo json_encode($isEnMsg ? 'Delete this failed message from the log?' : 'تحذف رسالة الفشل من السجل؟'); ?>)) {
            hide();
            return;
          }
          idInput.value = String(activeId);
          form.submit();
        });
      }
    })();
    </script>
    <script>
    (function () {
      var cells = document.querySelectorAll('[data-log-live]');
      if (!cells.length) return;
      var ids = [];
      for (var i = 0; i < cells.length; i++) {
        var id = parseInt(cells[i].getAttribute('data-log-live') || '0', 10) || 0;
        if (id > 0) ids.push(id);
      }
      if (!ids.length) return;
      var labels = {
        ok: <?php echo json_encode($isEnMsg ? 'Sent' : 'تم'); ?>,
        fail: <?php echo json_encode($isEnMsg ? 'Failed' : 'فشل'); ?>
      };
      function rowOf(cell) {
        return cell && cell.closest ? cell.closest('tr') : null;
      }
      function paint(id, kind, label) {
        var cell = document.querySelector('[data-log-live="' + id + '"]');
        if (!cell || cell.getAttribute('data-log-live') === '0') return;
        var tr = rowOf(cell);
        if (kind === 'ok') {
          cell.innerHTML = '<span class="msg-st-line"><span class="dot-msg ok"></span><span class="msg-ok-word">' + labels.ok + '</span></span>';
          if (tr) {
            tr.classList.remove('row-msg-fail');
            tr.classList.remove('row-msg-resolved');
            tr.setAttribute('data-log-fail', '0');
          }
          cell.setAttribute('data-log-live', '0');
          return;
        }
        if (kind === 'settled') {
          cell.innerHTML = '<span class="msg-st-line"><span class="dot-msg resolved"></span><span class="msg-resolved-ok">' + (label || 'تمت المعالجة') + '</span></span>';
          if (tr) {
            tr.classList.remove('row-msg-fail');
            tr.classList.add('row-msg-resolved');
            tr.setAttribute('data-log-fail', '0');
          }
          cell.setAttribute('data-log-live', '0');
          return;
        }
        if (kind === 'fail') {
          cell.innerHTML = '<span class="msg-st-line"><span class="dot-msg fail"></span><span>' + labels.fail + '</span></span>';
          return;
        }
        var ring = (kind === 'nophone') ? '' : '<i class="msg-ring" aria-hidden="true"></i>';
        cell.innerHTML = '<span class="msg-live is-' + kind + '">' + ring + '<b>' + (label || '') + '</b></span>';
        if (kind === 'nophone') cell.setAttribute('title', <?php echo json_encode($isEnMsg ? 'This subscriber has no phone number.' : 'هذا المشترك ما عنده رقم هاتف.'); ?>);
      }
      function tick() {
        fetch('messages.php?ajax=log_ring&ids=' + ids.join(',') + '&_=' + Date.now(), { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (data) {
            if (!data || !data.rows) return;
            Object.keys(data.rows).forEach(function (id) {
              var row = data.rows[id];
              if (row && row.kind) paint(id, row.kind, row.label);
            });
          })
          .catch(function () {});
      }
      setInterval(tick, 4000);
    })();
    </script>

<?php elseif ($mode === 'schedule'): ?>
    <?php
    $GLOBALS['schedule_embed'] = true;
    include __DIR__ . '/schedule.php';
    ?>

<?php else: ?>

    <div class="msg-bulk-intro">
        <nav class="msg-filter-chips" aria-label="<?php echo e($isEnMsg ? 'Send filters' : 'فلاتر الإرسال'); ?>">
            <?php foreach ($sendFilters as $fk => $fmeta): ?>
                <?php
                $fhref = 'messages.php?mode=send&filter=' . rawurlencode($fk);
                if ($fk === 'days') {
                    $fhref .= '&days=' . (int) $daysMax;
                }
                ?>
                <a class="msg-chip<?php echo $filter === $fk ? ' is-on' : ''; ?>" href="<?php echo e($fhref); ?>">
                    <strong><?php echo e($fmeta['label']); ?></strong>
                    <span><?php echo e($fmeta['hint']); ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
    <?php if ($filter === 'days'): ?>
        <form method="get" class="msg-toolbar">
            <input type="hidden" name="mode" value="send">
            <input type="hidden" name="filter" value="days">
            <label class="msg-inline-lab">
                <span><?php echo e(t('filter_days')); ?></span>
                <input type="number" min="0" name="days" value="<?php echo (int) $daysMax; ?>">
            </label>
            <button class="btn sm" type="submit"><?php echo e(t('show')); ?></button>
            <span class="meta msg-count"><?php echo count($filtered); ?> <?php echo e($isEnMsg ? 'people' : 'مشترك'); ?></span>
        </form>
    <?php elseif ($filter === 'overdue'): ?>
        <p class="meta">
            <?php echo e($isEnMsg
                ? ('Active + unpaid for ' . $afterDays . '+ days. Edit days/text in Templates.')
                : ('مفعّل وعليه دين ومضى ' . $afterDays . '+ يوم. الأيام والنص من القوالب.')); ?>
            · <strong><?php echo count($filtered); ?></strong>
        </p>
    <?php else: ?>
        <p class="meta">
            <?php echo e($isEnMsg
                ? 'Everyone with unpaid debt. Uncheck to exclude.'
                : 'كل من عليه دين. شيل الجك بوكس للاستثناء.'); ?>
            · <strong><?php echo count($filtered); ?></strong>
        </p>
    <?php endif; ?>
    </div>

    <form method="post" id="bulkMsgForm" class="msg-bulk-form">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="send" id="bulkMsgAction">
        <input type="hidden" name="mode" value="send">
        <input type="hidden" name="filter" value="<?php echo e($filter); ?>">
        <?php if ($filter === 'days'): ?>
            <input type="hidden" name="days" value="<?php echo (int) $daysMax; ?>">
        <?php endif; ?>
        <div class="msg-compose panel">
            <label>
                <?php echo e($isEnMsg ? 'Message' : 'نص الرسالة'); ?>
                <?php if ($filter === 'debt'): ?>
                    <span class="tpl-case-vars">({name} {debt} {amount} {month})</span>
                <?php elseif ($filter === 'overdue'): ?>
                    <span class="tpl-case-vars">({name} {days_passed} {debt} {package})</span>
                <?php else: ?>
                    <span class="tpl-case-vars">({name} {days} {package} {from} {to} {debt})</span>
                <?php endif; ?>
            </label>
            <textarea name="msg" rows="4" class="msg-textarea-compact" id="bulkMsgText"><?php echo e($previewMsg); ?></textarea>
            <div class="msg-compose-bar">
                <button class="btn sm" type="submit"
                    onclick="document.getElementById('bulkMsgAction').value='save_msg';"><?php echo e($isEnMsg ? 'Save text' : 'حفظ النص'); ?></button>
                <button class="btn ghost sm" type="button" id="selAllMsg"><?php echo e(t('select_all')); ?></button>
                <button class="btn ghost sm" type="button" id="selNoneMsg"><?php echo e(t('select_none')); ?></button>
                <button class="btn secondary sm" type="submit" id="sendBulkBtn"
                    onclick="document.getElementById('bulkMsgAction').value='send'; return confirm(<?php echo json_encode($isEnMsg
                        ? 'Send WhatsApp to selected people only?'
                        : 'إرسال واتساب للمحددين فقط؟'); ?>);">
                    <?php echo e(t('send_selected')); ?> (<span id="selCount"><?php echo count($filtered); ?></span>)
                </button>
                <button class="btn danger sm" type="submit" id="disableBulkBtn"
                    onclick="document.getElementById('bulkMsgAction').value='disable_users'; return confirm(<?php echo json_encode($isEnMsg
                        ? 'Disable selected users on SAS?'
                        : 'إيقاف اليوزرات المحددين على الساس؟'); ?>);">
                    <?php echo e($isEnMsg ? 'Disable selected' : 'إيقاف المحددين'); ?>
                </button>
            </div>
        </div>

        <div class="table-wrap msg-table-wrap">
            <table class="table-compact" id="msgBulkTable">
                <thead>
                <tr>
                    <th class="chk-col"><input type="checkbox" id="checkAllMsg" class="chk-sm" checked></th>
                    <th><?php echo e(t('name')); ?></th>
                    <th><?php echo e(t('phone')); ?></th>
                    <?php if ($filter === 'debt'): ?>
                        <th><?php echo e(t('debts_total')); ?></th>
                        <th><?php echo e($isEnMsg ? 'Items' : 'عدد الديون'); ?></th>
                    <?php elseif ($filter === 'overdue'): ?>
                        <th><?php echo e(t('package')); ?></th>
                        <th><?php echo e($isEnMsg ? 'Activated' : 'تاريخ التفعيل'); ?></th>
                        <th><?php echo e($isEnMsg ? 'Days since' : 'مضى (يوم)'); ?></th>
                        <th><?php echo e(t('debts_total')); ?></th>
                    <?php else: ?>
                        <th><?php echo e(t('package')); ?></th>
                        <th><?php echo e(t('to_date')); ?></th>
                        <th><?php echo e(t('days_left')); ?></th>
                    <?php endif; ?>
                </tr>
                </thead>
                <tbody>
                <?php if (!$filtered): ?>
                    <tr><td colspan="6" class="msg-empty"><?php echo e($daysEmptyHint !== '' ? $daysEmptyHint : ($isEnMsg ? 'No results' : 'لا توجد نتائج')); ?></td></tr>
                <?php endif; ?>
                <?php foreach ($filtered as $row): ?>
                    <?php
                    $chkId = ($filter === 'days' && isset($row['subscriber_id']))
                        ? (int) $row['subscriber_id']
                        : (int) $row['id'];
                    $sasPickName = ($filter === 'days' && $chkId <= 0 && !empty($row['sas_username']))
                        ? (string) $row['sas_username']
                        : '';
                    $alreadyNotified = ($filter === 'days' && !empty($row['_notified']));
                    ?>
                    <tr class="<?php echo $alreadyNotified ? 'msg-row-notified' : ''; ?>">
                        <td class="chk-col">
                            <?php if ($sasPickName !== ''): ?>
                            <input type="checkbox" class="msg-check chk-sm" name="sas[]"
                                value="<?php echo e($sasPickName); ?>">
                            <?php else: ?>
                            <input type="checkbox" class="msg-check chk-sm" name="ids[]"
                                value="<?php echo $chkId; ?>"
                                <?php echo $alreadyNotified ? '' : 'checked'; ?>>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php echo e($row['name']); ?>
                            <?php if ($alreadyNotified): ?>
                                <span class="msg-sent-badge" title="<?php echo e($isEnMsg ? 'Expiry notice already sent' : 'تم إرسال إشعار قرب الانتهاء'); ?>">
                                    <span class="dot-msg ok"></span>
                                    <?php echo e($isEnMsg ? 'Notified' : 'تم الإشعار'); ?>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo e(format_phone_display($row['phone'])); ?></td>
                        <?php if ($filter === 'debt'): ?>
                            <td><strong><?php echo e(money_format_iqd($row['debt_total'], $config['currency'])); ?></strong></td>
                            <td><?php echo (int) $row['debt_count']; ?></td>
                        <?php elseif ($filter === 'overdue'): ?>
                            <td><?php echo e(!empty($row['active_service']) ? $row['active_service'] : '-'); ?></td>
                            <td><?php echo e($row['active_start']); ?></td>
                            <td><strong><?php echo (int) $row['_days_passed']; ?></strong></td>
                            <td><strong><?php echo e(money_format_iqd($row['debt_total'], $config['currency'])); ?></strong></td>
                        <?php else: ?>
                            <td><?php echo e($row['service_name']); ?></td>
                            <td><?php echo e($row['end_date']); ?></td>
                            <td>
                                <div class="days-bar">
                                    <div class="days-fill" style="width:<?php echo (int) $row['_pct']; ?>%"></div>
                                    <span><?php echo (int) $row['_days']; ?> <?php echo e(t('days_unit')); ?></span>
                                </div>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </form>
<script>
(function () {
  var all = document.getElementById('checkAllMsg');
  var btnAll = document.getElementById('selAllMsg');
  var btnNone = document.getElementById('selNoneMsg');
  var countEl = document.getElementById('selCount');
  function boxes() { return document.querySelectorAll('.msg-check'); }
  function refreshCount() {
    var n = 0;
    var list = boxes();
    for (var i = 0; i < list.length; i++) if (list[i].checked) n++;
    if (countEl) countEl.textContent = String(n);
    if (all) all.checked = (list.length > 0 && n === list.length);
  }
  function setAll(v) {
    var list = boxes();
    for (var i = 0; i < list.length; i++) list[i].checked = v;
    refreshCount();
  }
  if (all) all.addEventListener('change', function () { setAll(all.checked); });
  if (btnAll) btnAll.addEventListener('click', function () { setAll(true); });
  if (btnNone) btnNone.addEventListener('click', function () { setAll(false); });
  var list = boxes();
  for (var i = 0; i < list.length; i++) {
    list[i].addEventListener('change', refreshCount);
  }
  refreshCount();
})();
</script>
<?php endif; ?>
</div>
<?php render_footer(); ?>
