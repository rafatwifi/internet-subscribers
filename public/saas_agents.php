<?php

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login();

if (!function_exists('is_super_admin_user') || !is_super_admin_user()) {
    flash('error', ($lang === 'en') ? 'Super admin only' : 'للمدير العام فقط');
    redirect('index.php');
}

$isEn = ($lang === 'en');
ensure_tenants_schema($pdo, $config);
if (function_exists('saas_mark_expired_tenants')) {
    saas_mark_expired_tenants($pdo);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf(post('csrf'))) {
        flash('error', $isEn ? 'Invalid request' : 'طلب غير صالح');
        redirect('saas_agents.php');
    }
    $action = post('action');
    $tid = (int) post('tenant_id', '0');
    $ownerTidPost = function_exists('saas_owner_tenant_id') ? saas_owner_tenant_id($settings) : 0;
    if ($ownerTidPost > 1 && $tid === $ownerTidPost && in_array($action, array('delete', 'extend', 'reject', 'approve', 'resume', 'update'), true)) {
        flash('error', $isEn ? 'This is the portal owner account' : 'هذا حساب صاحب البوابة');
        redirect('saas_agents.php');
    }
    if ($action === 'create') {
        $loginName = trim((string) post('username', ''));
        $phoneNew = trim((string) post('phone', ''));
        if ($phoneNew !== '' && function_exists('whatsapp_check_number')) {
            $chkNew = whatsapp_check_number(isset($config['whatsapp']) ? $config['whatsapp'] : array(), $phoneNew);
            if (empty($chkNew['success'])) {
                flash('error', $isEn ? 'Could not verify the WhatsApp number' : 'ما قدرنا نتحقق من رقم الواتساب');
                redirect('saas_agents.php?add=1');
            }
            if (empty($chkNew['exists'])) {
                flash('error', $isEn ? 'This number has no WhatsApp' : 'لا يتوفر واتساب بهذا الرقم');
                redirect('saas_agents.php?add=1');
            }
        }
        $saasCreate = function_exists('saas_settings') ? saas_settings($settings) : array('plans' => array(), 'trial_days' => 7);
        $planNew = trim((string) post('plan_code', ''));
        if ($planNew === '' && function_exists('saas_default_plan_code')) {
            $planNew = saas_default_plan_code($settings);
        }
        if ($planNew === '' || empty($saasCreate['plans'][$planNew])) {
            flash('error', $isEn ? 'Choose a package' : 'اختار الباقة');
            redirect('saas_agents.php?add=1');
        }
        list($ok, $msg) = saas_admin_create_user(
            $pdo,
            $loginName,
            $loginName,
            post('display_name', ''),
            post('password', ''),
            $phoneNew,
            $settings,
            post('email', ''),
            array('plan_code' => $planNew)
        );
        $restorePick = (string) post('restore_agency_id', '0');
        if ($ok && $restorePick === 'file' && !empty($_FILES['agency_pack']['tmp_name']) && function_exists('platform_agents_pack_import')) {
            $find = $pdo->prepare('SELECT tenant_id FROM admin_users WHERE username = :u ORDER BY id DESC LIMIT 1');
            $find->execute(array(':u' => $loginName));
            $newTid = (int) $find->fetchColumn();
            if ($newTid > 1) {
                list($okI, $msgI) = platform_agents_pack_import($pdo, $_FILES['agency_pack']['tmp_name'], $newTid);
                $msg = $okI
                    ? ($isEn ? 'Agent added and file imported' : 'تمت إضافة الوكيل وتحميل ملف بياناته')
                    : $msgI;
                $ok = $okI;
            }
        } elseif ($ok && function_exists('saas_attach_parked_agency')) {
            $oldTid = (int) $restorePick;
            if ($oldTid > 1) {
                $find = $pdo->prepare('SELECT tenant_id FROM admin_users WHERE username = :u ORDER BY id DESC LIMIT 1');
                $find->execute(array(':u' => $loginName));
                $newTid = (int) $find->fetchColumn();
                if ($newTid > 1) {
                    saas_attach_parked_agency($pdo, $newTid, $oldTid);
                    $msg = $isEn ? 'Agent added and saved data attached' : 'تمت إضافة الوكيل وربط بياناته المحفوظة';
                }
            }
        }
        flash($ok ? 'success' : 'error', $msg);
    } elseif ($action === 'update') {
        $loginName = trim((string) post('username', ''));
        $emailCheck = trim((string) post('email', ''));
        if ($emailCheck !== '' && !filter_var($emailCheck, FILTER_VALIDATE_EMAIL)) {
            flash('error', $isEn ? 'Invalid email' : 'الإيميل غير صالح');
            redirect('saas_agents.php?edit=' . $tid);
        }
        $phoneCheck = trim((string) post('phone', ''));
        if ($phoneCheck !== '' && function_exists('whatsapp_check_number')) {
            $chkAg = whatsapp_check_number(isset($config['whatsapp']) ? $config['whatsapp'] : array(), $phoneCheck);
            if (empty($chkAg['success'])) {
                flash('error', $isEn ? 'Could not verify the WhatsApp number' : 'ما قدرنا نتحقق من رقم الواتساب');
                redirect('saas_agents.php?edit=' . $tid);
            }
            if (empty($chkAg['exists'])) {
                flash('error', $isEn ? 'This number has no WhatsApp' : 'لا يتوفر واتساب بهذا الرقم');
                redirect('saas_agents.php?edit=' . $tid);
            }
        }
        list($ok, $msg) = saas_admin_update_user(
            $pdo,
            $tid,
            $loginName,
            $loginName,
            post('display_name', ''),
            post('password', ''),
            post('phone', ''),
            post('email', '')
        );
        if ($ok) {
            $expRaw = trim((string) post('expires_at', ''));
            if ($expRaw !== '') {
                $expTs = strtotime(str_replace('T', ' ', $expRaw));
                if ($expTs) {
                    try {
                        $expSql = date('Y-m-d H:i:s', $expTs);
                        $pdo->prepare('UPDATE tenants SET subscription_expires_at = :e WHERE id = :id')
                            ->execute(array(':e' => $expSql, ':id' => $tid));
                        if ($expTs >= time()) {
                            $pdo->prepare('UPDATE tenants SET status = "active", is_active = 1 WHERE id = :id')
                                ->execute(array(':id' => $tid));
                            $pdo->prepare('UPDATE admin_users SET is_active = 1 WHERE tenant_id = :t AND role = "admin"')
                                ->execute(array(':t' => $tid));
                        }
                    } catch (Exception $e) {
                    }
                }
            }
        }
        flash($ok ? 'success' : 'error', $msg);
    } elseif ($action === 'delete') {
        $dest = (string) post('data_dest', '');
        list($ok, $msg) = saas_admin_delete_user($pdo, $tid, $dest);
        flash($ok ? 'success' : 'error', $msg);
    } elseif ($action === 'discard_hold') {
        $oldTid = (int) post('old_tenant_id', '0');
        list($ok, $msg) = function_exists('saas_agency_hold_discard')
            ? saas_agency_hold_discard($pdo, $oldTid)
            : array(false, 'غير متاح');
        flash($ok ? 'success' : 'error', $msg);
    } elseif ($action === 'approve') {
        $planPick = trim((string) post('plan_code', ''));
        $saasAppr = function_exists('saas_settings') ? saas_settings($settings) : array('plans' => array());
        if ($planPick === '' || empty($saasAppr['plans'][$planPick])) {
            flash('error', $isEn ? 'Choose a package' : 'اختار الباقة');
            redirect('saas_agents.php?view=pending');
        }
        list($ok, $msg) = saas_approve_tenant($pdo, $tid, $settings, array('plan_code' => $planPick));
        flash($ok ? 'success' : 'error', $msg);
    } elseif ($action === 'reject') {
        flash(saas_reject_tenant($pdo, $tid) ? 'success' : 'error', $isEn ? 'Suspended' : 'تم التعليق');
    } elseif ($action === 'resume') {
        flash(function_exists('saas_resume_tenant') && saas_resume_tenant($pdo, $tid) ? 'success' : 'error', $isEn ? 'Resumed' : 'تم الاستئناف');
    } elseif ($action === 'delete_many') {
        $ids = isset($_POST['tenant_ids']) && is_array($_POST['tenant_ids']) ? $_POST['tenant_ids'] : array();
        $dest = (string) post('data_dest', '');
        $done = 0;
        $fail = '';
        foreach ($ids as $rawId) {
            $one = (int) $rawId;
            if ($one <= 1) {
                continue;
            }
            if (strpos($dest, 'tenant:') === 0 && (int) substr($dest, 7) === $one) {
                $fail = $isEn ? 'Cannot move a agency onto itself' : 'ما يصير تنقل الوكالة على نفسها';
                break;
            }
            list($okDel, $msgDel) = saas_admin_delete_user($pdo, $one, $dest);
            if (!$okDel) {
                $fail = $msgDel;
                break;
            }
            $done++;
        }
        if ($fail !== '') {
            flash('error', $fail);
        } elseif ($done < 1) {
            flash('error', $isEn ? 'Choose agents first' : 'علّم الوكلاء أول');
        } else {
            flash('success', $isEn ? 'Deleted' : 'تم الحذف');
        }
    } elseif ($action === 'extend') {
        $planCode = trim((string) post('plan_code', ''));
        $saasNow = function_exists('saas_settings') ? saas_settings($settings) : array('plans' => array());
        $planRow = (isset($saasNow['plans'][$planCode]) && is_array($saasNow['plans'][$planCode])) ? $saasNow['plans'][$planCode] : null;
        $postedDays = (int) post('days', '0');
        if ($postedDays > 0) {
            $days = max(1, min(3650, $postedDays));
        } elseif ($planRow) {
            $days = max(1, (int) $planRow['days']);
        } else {
            $days = 30;
        }
        if (!$planRow || (int) $planRow['days'] !== $days) {
            $planCode = 'manual';
        }
        $extended = saas_extend_subscription($pdo, $tid, $days, $planCode);
        $waNote = '';
        if ($extended) {
            $phone = '';
            $expShow = '';
            $tn = function_exists('tenant_row') ? tenant_row($pdo, $tid) : null;
            if ($tn && !empty($tn['contact_phone'])) {
                $phone = trim((string) $tn['contact_phone']);
            }
            if ($phone === '' && $tn && !empty($tn['owner_user_id'])) {
                try {
                    $phSt = $pdo->prepare('SELECT phone FROM admin_users WHERE id = :id LIMIT 1');
                    $phSt->execute(array(':id' => (int) $tn['owner_user_id']));
                    $phone = trim((string) $phSt->fetchColumn());
                } catch (Exception $e) {
                    $phone = '';
                }
            }
            if ($tn && !empty($tn['subscription_expires_at'])) {
                $expTs = strtotime((string) $tn['subscription_expires_at']);
                $expShow = $expTs ? date('d-m-Y H:i', $expTs) : (string) $tn['subscription_expires_at'];
            }
            if ($phone !== '' && function_exists('saas_notify_agent_portal')) {
                $sentOk = saas_notify_agent_portal($pdo, $tid, 'agent_renew');
                $waNote = $sentOk
                    ? ($isEn ? ' WhatsApp sent.' : ' ووصلت رسالة واتساب.')
                    : ($isEn ? ' WhatsApp was not sent.' : ' وما وصلت رسالة واتساب.');
            } elseif ($phone === '') {
                $waNote = $isEn ? ' No phone on this portal user.' : ' وماكو رقم لمستخدم البوابة.';
            }
        }
        flash($extended ? 'success' : 'error', $extended
            ? (($isEn ? 'Renewed until the new date.' : 'تم التجديد وكتب تاريخ الانتهاء.') . $waNote)
            : ($isEn ? 'Could not renew' : 'ما تم التجديد'));
    } elseif ($action === 'allow_login_as') {
        $uid = (int) post('user_id', '0');
        $allowAs = post('allow_login_as') === '1' ? 1 : 0;
        $okAs = false;
        if ($tid > 1 && $uid > 0) {
            try {
                $stAs = $pdo->prepare(
                    'UPDATE admin_users SET allow_login_as = :a
                     WHERE id = :id AND tenant_id = :t AND role = "admin"'
                );
                $stAs->execute(array(':a' => $allowAs, ':id' => $uid, ':t' => $tid));
                $chkAs = $pdo->prepare('SELECT id FROM admin_users WHERE id = :id AND tenant_id = :t AND role = "admin" LIMIT 1');
                $chkAs->execute(array(':id' => $uid, ':t' => $tid));
                $okAs = (int) $chkAs->fetchColumn() > 0;
            } catch (Exception $e) {
                $okAs = false;
            }
        }
        if (post('ajax') === '1') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array('ok' => $okAs, 'on' => $allowAs));
            exit;
        }
        flash($okAs ? 'success' : 'error', $okAs ? ($isEn ? 'Saved' : 'تم الحفظ') : ($isEn ? 'Could not save' : 'ما انحفظ'));
    }
    redirect('saas_agents.php');
}

if (isset($_GET['ajax']) && (string) $_GET['ajax'] === 'wa_phone') {
    header('Content-Type: application/json; charset=utf-8');
    $phone = isset($_GET['phone']) ? (string) $_GET['phone'] : '';
    $wa = (isset($config['whatsapp']) && is_array($config['whatsapp'])) ? $config['whatsapp'] : array();
    $res = function_exists('whatsapp_check_number') ? whatsapp_check_number($wa, $phone) : array('success' => false, 'exists' => false);
    echo json_encode(array(
        'ok' => !empty($res['exists']),
        'checked' => !empty($res['success']),
    ));
    exit;
}

if (isset($_GET['export_agent']) && function_exists('platform_agents_pack_zip')) {
    $exportTid = (int) $_GET['export_agent'];
    if ($exportTid <= 1) {
        flash('error', $isEn ? 'Cannot export' : 'ما ينزل الملف');
        redirect('saas_agents.php');
    }
    list($expOk, $expPath, $expMsg) = platform_agents_pack_zip($pdo, $exportTid);
    if (!$expOk || !is_file($expPath)) {
        flash('error', $expMsg !== '' ? $expMsg : ($isEn ? 'Export failed' : 'فشل تحميل النسخة'));
        redirect('saas_agents.php');
    }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="agent-data-' . $exportTid . '.zip"');
    readfile($expPath);
    @unlink($expPath);
    exit;
}

$rows = array();
try {
    $rows = $pdo->query(
        'SELECT t.*, u.username AS owner_username, u.display_name AS owner_name, u.is_active AS owner_active,
                u.allow_login_as AS owner_allow_login_as, u.last_login_ip AS owner_login_ip
         FROM tenants t
         LEFT JOIN admin_users u ON u.id = t.owner_user_id
         WHERE t.id > 1
         ORDER BY FIELD(t.status, "pending", "active", "expired", "suspended"), t.id DESC'
    )->fetchAll();
} catch (Exception $e) {
    try {
        $rows = $pdo->query(
            'SELECT t.*, u.username AS owner_username, u.display_name AS owner_name, u.is_active AS owner_active,
                    u.allow_login_as AS owner_allow_login_as
             FROM tenants t
             LEFT JOIN admin_users u ON u.id = t.owner_user_id
             WHERE t.id > 1
             ORDER BY FIELD(t.status, "pending", "active", "expired", "suspended"), t.id DESC'
        )->fetchAll();
    } catch (Exception $e2) {
        $rows = tenants_list($pdo);
        $rows = array_values(array_filter($rows, function ($r) {
            return (int) $r['id'] > 1;
        }));
    }
}

$ownerTid = function_exists('saas_owner_tenant_id') ? saas_owner_tenant_id($settings) : 0;
if ($ownerTid > 1) {
    $rows = array_values(array_filter($rows, function ($r) use ($ownerTid) {
        return (int) $r['id'] !== $ownerTid;
    }));
}
$allRows = $rows;
$agencyMap = array();
$ipMap = array();
try {
    if (function_exists('ensure_tenant_sas_accounts_schema')) {
        ensure_tenant_sas_accounts_schema($pdo);
    }
    $accRows = $pdo->query(
        'SELECT tenant_id, label, sas_username
         FROM tenant_sas_accounts
         WHERE tenant_id > 1
         ORDER BY is_default DESC, id ASC'
    )->fetchAll();
    foreach ($accRows as $acc) {
        $tidAcc = (int) $acc['tenant_id'];
        $labelAcc = trim((string) (isset($acc['label']) ? $acc['label'] : ''));
        $userAcc = trim((string) (isset($acc['sas_username']) ? $acc['sas_username'] : ''));
        $bit = $labelAcc;
        if ($userAcc !== '' && strcasecmp($userAcc, $labelAcc) !== 0) {
            $bit = ($bit !== '' ? ($bit . ' · ') : '') . $userAcc;
        }
        if ($bit === '') {
            continue;
        }
        if (!isset($agencyMap[$tidAcc])) {
            $agencyMap[$tidAcc] = array();
        }
        if (!in_array($bit, $agencyMap[$tidAcc], true)) {
            $agencyMap[$tidAcc][] = $bit;
        }
    }
} catch (Exception $eAcc) {
    $agencyMap = array();
}
foreach ($allRows as $ipRow) {
    $uidIp = !empty($ipRow['owner_user_id']) ? (int) $ipRow['owner_user_id'] : 0;
    $savedIp = isset($ipRow['owner_login_ip']) ? trim((string) $ipRow['owner_login_ip']) : '';
    if ($uidIp > 0 && $savedIp !== '' && filter_var($savedIp, FILTER_VALIDATE_IP)) {
        $ipMap[$uidIp] = $savedIp;
    }
}
try {
    $logIps = $pdo->query(
        "SELECT actor_user_id, actor_ip
         FROM activity_logs
         WHERE action = 'login' AND actor_user_id IS NOT NULL AND actor_ip IS NOT NULL AND actor_ip <> ''
         ORDER BY id DESC
         LIMIT 4000"
    )->fetchAll();
    foreach ($logIps as $logIp) {
        $uidLog = (int) $logIp['actor_user_id'];
        $oneIp = trim((string) $logIp['actor_ip']);
        if ($uidLog <= 0 || $oneIp === '' || !filter_var($oneIp, FILTER_VALIDATE_IP)) {
            continue;
        }
        $have = isset($ipMap[$uidLog]) ? $ipMap[$uidLog] : '';
        $onePublic = function_exists('activity_ip_is_public') ? activity_ip_is_public($oneIp) : false;
        $havePublic = ($have !== '' && function_exists('activity_ip_is_public')) ? activity_ip_is_public($have) : false;
        if ($have === '' || ($onePublic && !$havePublic)) {
            $ipMap[$uidLog] = $oneIp;
        }
    }
} catch (Exception $eIp) {
}
$view = isset($_GET['view']) ? (string) $_GET['view'] : '';
if (!in_array($view, array('pending', 'active', 'expired'), true)) {
    $view = '';
}
$q = trim((string) (isset($_GET['q']) ? $_GET['q'] : ''));
$statusLabel = array(
    'pending' => $isEn ? 'Pending' : 'بانتظار',
    'active' => $isEn ? 'Active' : 'نشط',
    'expired' => $isEn ? 'Expired' : 'منتهي',
    'suspended' => $isEn ? 'Suspended' : 'معلّق',
);

$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$editRow = null;
if ($editId > 1) {
    foreach ($allRows as $r) {
        if ((int) $r['id'] === $editId) {
            $editRow = $r;
            break;
        }
    }
}

if ($view !== '') {
    $filtered = array();
    foreach ($rows as $r) {
        $stRow = isset($r['status']) ? (string) $r['status'] : 'active';
        if ($stRow === $view) {
            $filtered[] = $r;
        }
    }
    $rows = $filtered;
}
if ($q !== '') {
    $needle = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);
    $filtered = array();
    foreach ($rows as $r) {
        $stRow = isset($r['status']) ? (string) $r['status'] : '';
        $bits = array(isset($statusLabel[$stRow]) ? $statusLabel[$stRow] : '');
        $tidSearch = (int) $r['id'];
        if (!empty($agencyMap[$tidSearch])) {
            $bits[] = implode(' ', $agencyMap[$tidSearch]);
        }
        $uidSearch = !empty($r['owner_user_id']) ? (int) $r['owner_user_id'] : 0;
        if ($uidSearch > 0 && !empty($ipMap[$uidSearch])) {
            $bits[] = $ipMap[$uidSearch];
        }
        foreach ($r as $val) {
            if (is_scalar($val) && $val !== null && $val !== '') {
                $bits[] = $val;
            }
        }
        $hay = function_exists('mb_strtolower') ? mb_strtolower(implode(' ', $bits), 'UTF-8') : strtolower(implode(' ', $bits));
        $hit = function_exists('mb_strpos') ? (mb_strpos($hay, $needle, 0, 'UTF-8') !== false) : (strpos($hay, $needle) !== false);
        if ($hit) {
            $filtered[] = $r;
        }
    }
    $rows = $filtered;
}

render_header($isEn ? 'Agents' : 'وكلاء', 'saas_agents');
$viewLabel = array(
    'pending' => $isEn ? 'Registration requests' : 'طلبات التسجيل',
    'active' => $isEn ? 'Active' : 'الفعالين',
    'expired' => $isEn ? 'Expired' : 'المنتهين',
);
?>
<div class="panel">
    <div class="sys-head">
        <h2><?php echo e($view !== '' && isset($viewLabel[$view]) ? $viewLabel[$view] : ($isEn ? 'Agents' : 'الوكلاء')); ?></h2>
        <div class="subs-ops-anchor" id="agOpsAnchor">
            <button type="button" class="btn ops-top-btn" id="agOpsBtn" aria-haspopup="true" aria-expanded="false"><?php echo e($isEn ? 'Actions' : 'العمليات'); ?></button>
        </div>
        <button class="btn" type="button" id="sysUserToggle"><?php echo e($editRow ? ($isEn ? 'Edit system user' : 'تعديل مستخدم النظام') : ($isEn ? 'Add system user' : 'إضافة مستخدم نظام')); ?></button>
    </div>
    <?php
    $autoOnUi = function_exists('saas_auto_approve_on') && saas_auto_approve_on($settings);
    $autoPlanUi = function_exists('saas_default_plan_code') ? saas_default_plan_code($settings) : '';
    $autoPlanLab = '';
    if ($autoPlanUi !== '') {
        $saasNote = function_exists('saas_settings') ? saas_settings($settings) : array('plans' => array());
        if (!empty($saasNote['plans'][$autoPlanUi]['label'])) {
            $autoPlanLab = (string) $saasNote['plans'][$autoPlanUi]['label'];
        }
    }
    ?>
    <p class="ag-reg-mode"><?php
        if ($autoOnUi && $autoPlanLab !== '') {
            echo e($isEn
                ? ('New registrations are approved automatically on ' . $autoPlanLab . '.')
                : ('طلبات التسجيل الجديدة تتوافق تلقائياً على باقة ' . $autoPlanLab . '.'));
        } else {
            echo e($isEn
                ? 'New registrations wait for manual approval, and a package must be chosen.'
                : 'طلبات التسجيل الجديدة تنتظر موافقة يدوية، ولازم تختار الباقة.');
        }
    ?> <a href="saas_plans.php"><?php echo e($isEn ? 'Packages' : 'الباقات'); ?></a></p>
    <form method="get" class="sys-search">
        <?php if ($view !== ''): ?>
            <input type="hidden" name="view" value="<?php echo e($view); ?>">
        <?php endif; ?>
        <input type="search" name="q" value="<?php echo e($q); ?>" placeholder="<?php echo e($isEn ? 'Search username, name, phone, email, status…' : 'بحث باليوزر أو الاسم أو الهاتف أو الإيميل أو الحالة…'); ?>" autocomplete="off">
        <button class="btn" type="submit"><?php echo e($isEn ? 'Search' : 'بحث'); ?></button>
        <?php if ($q !== '' || $view !== ''): ?>
            <a class="btn ghost" href="saas_agents.php"><?php echo e($isEn ? 'Show all' : 'عرض الكل'); ?></a>
        <?php endif; ?>
    </form>
    <form method="post" id="agDelShared" class="js-agency-del ag-del-form" hidden>
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="delete_many">
        <div id="agDelIds"></div>
        <label><?php echo e($isEn ? 'Where does the data go?' : 'وين تروح البيانات؟'); ?></label>
        <select name="data_dest" required>
            <option value=""><?php echo e($isEn ? 'Choose' : 'اختار'); ?></option>
            <option value="download"><?php echo e($isEn ? 'Download a copy of the data' : 'تحميل نسخة من البيانات'); ?></option>
            <?php foreach ($allRows as $otherAg):
                $otherName = !empty($otherAg['owner_username']) ? $otherAg['owner_username'] : $otherAg['name'];
                ?>
                <option value="tenant:<?php echo (int) $otherAg['id']; ?>"><?php echo e(($isEn ? 'To ' : 'إلى ') . $otherName); ?></option>
            <?php endforeach; ?>
            <option value="hold"><?php echo e($isEn ? 'Keep until a new agency' : 'تبقى محفوظة حتى وكالة جديدة'); ?></option>
        </select>
        <button class="btn danger sm js-del-confirm" type="submit" disabled><?php echo e($isEn ? 'Confirm delete' : 'تأكيد الحذف'); ?></button>
        <button class="btn ghost sm" type="button" id="agDelCancel"><?php echo e($isEn ? 'Cancel' : 'إلغاء'); ?></button>
    </form>
    <form method="post" id="sysUserBox" enctype="multipart/form-data" <?php echo ($editRow || (isset($_GET['add']) && (string) $_GET['add'] === '1')) ? '' : 'hidden'; ?>>
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="<?php echo $editRow ? 'update' : 'create'; ?>">
        <?php if ($editRow): ?>
            <input type="hidden" name="tenant_id" value="<?php echo (int) $editRow['id']; ?>">
        <?php endif; ?>
        <div class="form-grid cols-2">
            <div>
                <label><?php echo e($isEn ? 'Username' : 'اسم المستخدم'); ?></label>
                <input class="ltr" name="username" required pattern="[A-Za-z0-9._@\-]{2,40}" value="<?php echo e($editRow && isset($editRow['owner_username']) ? $editRow['owner_username'] : ''); ?>" autocomplete="off">
            </div>
            <div>
                <label><?php echo e($isEn ? 'Owner name' : 'اسم المالك'); ?></label>
                <input name="display_name" value="<?php echo e($editRow && isset($editRow['owner_name']) ? $editRow['owner_name'] : ''); ?>" autocomplete="off">
            </div>
            <div>
                <label><?php echo e($editRow ? ($isEn ? 'New password (optional)' : 'باسورد جديد (اختياري)') : ($isEn ? 'Password' : 'الباسورد')); ?></label>
                <input type="password" name="password" <?php echo $editRow ? '' : 'required'; ?> minlength="4">
            </div>
            <div>
                <label><?php echo e($isEn ? 'Phone' : 'الهاتف'); ?></label>
                <input class="ltr" id="sysPhoneInp" name="phone" inputmode="tel" value="<?php echo e($editRow && !empty($editRow['contact_phone']) ? $editRow['contact_phone'] : ''); ?>" placeholder="07xxxxxxxxx" autocomplete="off">
                <small class="sys-phone-note" id="sysPhoneNote"></small>
            </div>
            <div>
                <label><?php echo e($isEn ? 'Email' : 'الإيميل'); ?></label>
                <input class="ltr" type="text" inputmode="email" name="email" value="<?php echo e($editRow && !empty($editRow['contact_email']) ? $editRow['contact_email'] : ''); ?>" placeholder="name@example.com" autocomplete="off" spellcheck="false">
            </div>
            <?php if (!$editRow):
                $saasForm = function_exists('saas_settings') ? saas_settings($settings) : array('plans' => array());
                $defaultPlanUi = function_exists('saas_default_plan_code') ? saas_default_plan_code($settings) : '';
            ?>
            <div>
                <label><?php echo e($isEn ? 'Package' : 'الباقة'); ?></label>
                <select name="plan_code" required>
                    <option value=""><?php echo e($isEn ? 'Choose package' : 'اختار الباقة'); ?></option>
                    <?php foreach ($saasForm['plans'] as $planCodeUi => $planRowUi):
                        if (!is_array($planRowUi)) {
                            continue;
                        }
                        $planLabelUi = isset($planRowUi['label']) ? (string) $planRowUi['label'] : (string) $planCodeUi;
                        $planDaysUi = isset($planRowUi['days']) ? (int) $planRowUi['days'] : 0;
                        $planSel = ($defaultPlanUi !== '' && (string) $planCodeUi === $defaultPlanUi) ? ' selected' : '';
                    ?>
                    <option value="<?php echo e($planCodeUi); ?>"<?php echo $planSel; ?>><?php echo e($planLabelUi . ($planDaysUi > 0 ? (' — ' . $planDaysUi . ($isEn ? ' days' : ' يوم')) : '') . ($planSel !== '' ? ($isEn ? ' (default)' : ' (افتراضية)') : '')); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <?php if ($editRow):
                $expVal = '';
                if (!empty($editRow['subscription_expires_at'])) {
                    $expTsForm = strtotime((string) $editRow['subscription_expires_at']);
                    if ($expTsForm) {
                        $expVal = date('Y-m-d\TH:i', $expTsForm);
                    }
                }
            ?>
            <div>
                <label><?php echo e($isEn ? 'Expiry date' : 'تاريخ الانتهاء'); ?></label>
                <input class="ltr" type="datetime-local" name="expires_at" value="<?php echo e($expVal); ?>">
            </div>
            <?php endif; ?>
            <?php if (!$editRow):
                $parkedAgencies = function_exists('saas_parked_agencies') ? saas_parked_agencies($pdo) : array();
                ?>
            <div>
                <label><?php echo e($isEn ? 'Saved data' : 'البيانات المحفوظة'); ?></label>
                <select name="restore_agency_id" id="restoreAgencyPick">
                    <option value="0"><?php echo e($isEn ? '— none —' : '— بدون —'); ?></option>
                    <option value="file"><?php echo e($isEn ? 'Upload agent data file' : 'تحميل بيانات الوكيل'); ?></option>
                    <?php foreach ($parkedAgencies as $park):
                        $parkLabel = $park['username'];
                        if (!empty($park['display_name']) && $park['display_name'] !== $park['username']) {
                            $parkLabel .= ' — ' . $park['display_name'];
                        }
                        $parkLabel .= ' (' . (int) $park['subscribers'] . ($isEn ? ' subscribers' : ' مشترك');
                        if ((int) $park['cache'] > 0) {
                            $parkLabel .= ' · ' . (int) $park['cache'] . ($isEn ? ' cache' : ' كاش');
                        }
                        $parkLabel .= ')';
                        ?>
                        <option value="<?php echo (int) $park['old_tenant_id']; ?>"><?php echo e($parkLabel); ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="file" name="agency_pack" id="agencyPackFile" accept=".zip,application/zip" hidden style="margin-top:8px">
            </div>
            <?php endif; ?>
        </div>
        <div class="actions">
            <button class="btn" type="submit"><?php echo e($editRow ? ($isEn ? 'Save' : 'حفظ التعديل') : ($isEn ? 'Add' : 'إضافة')); ?></button>
            <?php if ($editRow): ?>
                <a class="btn ghost" href="saas_agents.php"><?php echo e($isEn ? 'Cancel' : 'إلغاء'); ?></a>
            <?php endif; ?>
        </div>
    </form>
    <?php if (empty($editRow)):
        $parkedDel = function_exists('saas_parked_agencies') ? saas_parked_agencies($pdo) : array();
        if ($parkedDel):
    ?>
    <div class="panel" style="margin-top:12px">
        <h3 style="margin:0 0 8px"><?php echo e($isEn ? 'Saved agency data' : 'بيانات وكالات محفوظة'); ?></h3>
        <?php foreach ($parkedDel as $parkDel): ?>
        <form method="post" style="display:flex;gap:8px;align-items:center;margin:0 0 8px" onsubmit="return confirm(<?php echo json_encode($isEn ? 'Delete this saved data permanently?' : 'حذف البيانات المحفوظة نهائياً؟'); ?>);">
            <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="discard_hold">
            <input type="hidden" name="old_tenant_id" value="<?php echo (int) $parkDel['old_tenant_id']; ?>">
            <span><?php echo e($parkDel['username']); ?> — <?php echo (int) $parkDel['subscribers']; ?> <?php echo e($isEn ? 'subscribers' : 'مشترك'); ?></span>
            <button class="btn danger sm" type="submit"><?php echo e($isEn ? 'Delete saved data' : 'حذف المحفوظ'); ?></button>
        </form>
        <?php endforeach; ?>
    </div>
    <?php endif; endif; ?>
    <div class="table-wrap">
        <table class="table-compact" id="saasAgentTable">
            <thead>
            <tr>
                <th class="ag-check"><input type="checkbox" id="agCheckAll" title="<?php echo e($isEn ? 'All' : 'الكل'); ?>"></th>
                <th>#</th>
                <th><?php echo e($isEn ? 'Username' : 'اسم المستخدم'); ?></th>
                <th><?php echo e($isEn ? 'Owner' : 'المالك'); ?></th>
                <th><?php echo e($isEn ? 'Agencies' : 'الوكالات'); ?></th>
                <th><?php echo e($isEn ? 'Real IP' : 'العنوان الحقيقي'); ?></th>
                <th><?php echo e($isEn ? 'Status' : 'الحالة'); ?></th>
                <th class="ag-as-col" title="<?php echo e($isEn ? 'Allow login-as' : 'السماح بالدخول بـ'); ?>"><?php echo e($isEn ? 'Login-as' : 'دخول بـ'); ?></th>
                <th><?php echo e($isEn ? 'Days left' : 'أيام متبقية'); ?></th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="9" class="msg-empty"><?php echo e($q !== '' ? ($isEn ? 'No matches' : 'ماكو نتيجة') : ($isEn ? 'No registrations yet' : 'ماكو تسجيلات بعد')); ?></td></tr>
            <?php endif; ?>
            <?php $rowNo = 0; foreach ($rows as $r):
                $rowNo++;
                $tid = (int) $r['id'];
                $st = isset($r['status']) ? $r['status'] : 'active';
                $ownerUidRow = !empty($r['owner_user_id']) ? (int) $r['owner_user_id'] : 0;
                $loginUidRow = $ownerUidRow;
                if ($loginUidRow <= 0 && $st === 'active') {
                    try {
                        $ownSt = $pdo->prepare('SELECT id FROM admin_users WHERE tenant_id = :t AND role = "admin" AND is_active = 1 ORDER BY id ASC LIMIT 1');
                        $ownSt->execute(array(':t' => $tid));
                        $loginUidRow = (int) $ownSt->fetchColumn();
                    } catch (Exception $e) {
                        $loginUidRow = 0;
                    }
                }
                $renewBaseRow = time();
                $renewCurRow = !empty($r['subscription_expires_at']) ? strtotime((string) $r['subscription_expires_at']) : 0;
                if ($renewCurRow > $renewBaseRow) {
                    $renewBaseRow = $renewCurRow;
                }
                $renewTrialRow = !empty($r['trial_ends_at']) ? strtotime((string) $r['trial_ends_at']) : 0;
                if ($renewTrialRow > $renewBaseRow) {
                    $renewBaseRow = $renewTrialRow;
                }
                $rowUser = !empty($r['owner_username']) ? (string) $r['owner_username'] : (string) $r['name'];
                $rowPhone = !empty($r['contact_phone']) ? (string) $r['contact_phone'] : '';
                $rowIp = ($ownerUidRow > 0 && !empty($ipMap[$ownerUidRow])) ? (string) $ipMap[$ownerUidRow] : '';
                if ($rowIp !== '' && function_exists('activity_ip_is_public') && !activity_ip_is_public($rowIp)) {
                    $rowIp = '';
                }
                $rowAgencies = !empty($agencyMap[$tid]) ? $agencyMap[$tid] : array();
                $rowPlan = !empty($r['plan_code']) ? (string) $r['plan_code'] : '';
                if ($rowPlan === '' && function_exists('saas_default_plan_code')) {
                    $rowPlan = saas_default_plan_code($settings);
                }
                ?>
                <tr class="saas-agent-main" data-tid="<?php echo $tid; ?>" data-status="<?php echo e($st); ?>" data-user="<?php echo e($rowUser); ?>" data-phone="<?php echo e($rowPhone); ?>" data-login-uid="<?php echo (int) $loginUidRow; ?>" data-base="<?php echo (int) $renewBaseRow; ?>" data-plan="<?php echo e($rowPlan); ?>">
                    <td class="ag-check" data-label=""><input type="checkbox" class="ag-row-check" value="<?php echo $tid; ?>"></td>
                    <td data-label="#"><?php echo (int) $rowNo; ?></td>
                    <td data-label="<?php echo e($isEn ? 'Username' : 'اسم المستخدم'); ?>">
                        <div class="ag-id">
                            <a class="ag-user-link ltr" href="saas_agents.php?edit=<?php echo $tid; ?>"><?php echo e($rowUser); ?></a>
                            <?php if (!empty($r['contact_phone'])): ?>
                                <small class="ag-phone ltr" data-phone="<?php echo e($r['contact_phone']); ?>"><?php echo e($r['contact_phone']); ?></small>
                            <?php else: ?>
                                <small class="ag-sub">—</small>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td data-label="<?php echo e($isEn ? 'Owner' : 'المالك'); ?>">
                        <div class="ag-id">
                            <b><?php echo e(isset($r['owner_name']) && $r['owner_name'] !== '' ? $r['owner_name'] : '—'); ?></b>
                            <?php if (!empty($r['contact_email'])): ?>
                                <small class="meta ltr"><?php echo e($r['contact_email']); ?></small>
                            <?php else: ?>
                                <small class="ag-sub">—</small>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td data-label="<?php echo e($isEn ? 'Agencies' : 'الوكالات'); ?>">
                        <?php if ($rowAgencies): ?>
                            <div class="ag-agencies">
                                <?php foreach ($rowAgencies as $agBit): ?>
                                    <span><?php echo e($agBit); ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <span class="ag-sub">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="ag-ip ltr" data-label="<?php echo e($isEn ? 'Real IP' : 'العنوان الحقيقي'); ?>"><?php echo $rowIp !== '' ? e($rowIp) : '—'; ?></td>
                    <td data-label="<?php echo e($isEn ? 'Status' : 'الحالة'); ?>"><span class="sys-st st-<?php echo e($st); ?>"><?php echo e(isset($statusLabel[$st]) ? $statusLabel[$st] : $st); ?></span></td>
                    <td class="ag-as-col" data-label="<?php echo e($isEn ? 'Login-as' : 'دخول بـ'); ?>">
                        <?php
                        $asUid = !empty($r['owner_user_id']) ? (int) $r['owner_user_id'] : 0;
                        $asOn = !isset($r['owner_allow_login_as']) || (int) $r['owner_allow_login_as'] === 1;
                        if ($asUid <= 0) {
                            try {
                                $asSt = $pdo->prepare(
                                    'SELECT id, allow_login_as FROM admin_users
                                     WHERE tenant_id = :t AND role = "admin"
                                     ORDER BY id ASC LIMIT 1'
                                );
                                $asSt->execute(array(':t' => $tid));
                                $asRow = $asSt->fetch();
                                if ($asRow) {
                                    $asUid = (int) $asRow['id'];
                                    $asOn = !isset($asRow['allow_login_as']) || (int) $asRow['allow_login_as'] === 1;
                                }
                            } catch (Exception $e) {
                                $asUid = 0;
                            }
                        }
                        if ($asUid > 0):
                        ?>
                        <form method="post" class="ag-as-form">
                            <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                            <input type="hidden" name="action" value="allow_login_as">
                            <input type="hidden" name="tenant_id" value="<?php echo $tid; ?>">
                            <input type="hidden" name="user_id" value="<?php echo $asUid; ?>">
                            <input type="hidden" name="allow_login_as" value="0">
                            <label class="ag-as" title="<?php echo e($isEn ? 'Allow login-as' : 'السماح بالدخول بـ'); ?>">
                                <input type="checkbox" name="allow_login_as" value="1" <?php echo $asOn ? 'checked' : ''; ?>>
                                <i></i>
                            </label>
                        </form>
                        <?php endif; ?>
                    </td>
                    <td data-label="<?php echo e($isEn ? 'Days left' : 'أيام متبقية'); ?>">
                        <?php
                        $endTs = 0;
                        if (!empty($r['subscription_expires_at'])) {
                            $subTs = strtotime((string) $r['subscription_expires_at']);
                            if ($subTs) {
                                $endTs = $subTs;
                            }
                        }
                        if (!empty($r['trial_ends_at'])) {
                            $trialTs = strtotime((string) $r['trial_ends_at']);
                            if ($trialTs && $trialTs > $endTs) {
                                $endTs = $trialTs;
                            }
                        }
                        $daysLeft = $endTs ? (int) ceil(($endTs - time()) / 86400) : null;
                        $gaugePct = 0;
                        $gaugeTone = 'is-none';
                        if ($daysLeft !== null) {
                            if ($daysLeft <= 0) {
                                $gaugePct = 100;
                                $gaugeTone = 'is-out';
                            } else {
                                $gaugePct = (int) min(100, round(($daysLeft / 30) * 100));
                                $gaugeTone = $daysLeft <= 7 ? 'is-low' : 'is-ok';
                            }
                        }
                        $gaugeText = $daysLeft === null
                            ? '—'
                            : ($daysLeft > 0
                                ? ($daysLeft . ($isEn ? ' d' : ' يوم'))
                                : ($isEn ? 'Ended' : 'منتهي'));
                        ?>
                        <div class="ag-gauge <?php echo e($gaugeTone); ?>" title="<?php echo e($endTs ? date('d-m-Y H:i', $endTs) : ''); ?>">
                            <b><?php echo e($gaugeText); ?></b>
                            <i><span style="width:<?php echo (int) $gaugePct; ?>%"></span></i>
                        </div>
                        <?php
                        $lastSale = function_exists('platform_tenant_last_sale') ? platform_tenant_last_sale($pdo, $tid) : null;
                        $saleLabel = '';
                        $saleNet = 0;
                        $saleDis = 0;
                        if ($lastSale):
                            $saleLabel = isset($lastSale['plan_label']) ? (string) $lastSale['plan_label'] : '';
                            $saleNet = isset($lastSale['net']) ? (float) $lastSale['net'] : 0;
                            $saleDis = isset($lastSale['discount']) ? (float) $lastSale['discount'] : 0;
                        ?>
                        <small class="ag-sale"><?php echo e($saleLabel); ?> · <?php echo e(money_format_iqd($saleNet, $config['currency'])); ?>
                        <?php if ($saleDis > 0): ?>
                            · <?php echo e($isEn ? 'Discount' : 'خصم'); ?> <?php echo e(money_format_iqd($saleDis, $config['currency'])); ?>
                        <?php endif; ?>
                        </small>
                        <?php else: ?>
                        <small class="ag-sale">—</small>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<div class="ops-dropdown hidden" id="agOpsDropdown" role="menu">
    <button type="button" class="ops-item" id="agOpsAdd"><?php echo e($isEn ? 'Add' : 'إضافة'); ?></button>
    <div class="ops-sep" id="agOpsSep" hidden></div>
    <div class="ops-item" id="agOpsHint" style="cursor:default;color:#64748b"><?php echo e($isEn ? 'Select a row first' : 'حدد قيداً من الجدول أولاً'); ?></div>
    <button type="button" class="ops-item" id="agOpsEdit" hidden><?php echo e($isEn ? 'Edit' : 'تعديل'); ?></button>
    <button type="button" class="ops-item" id="agOpsRenew" hidden><?php echo e($isEn ? 'Renew' : 'تجديد'); ?></button>
    <button type="button" class="ops-item" id="agOpsApprove" hidden><?php echo e($isEn ? 'Approve' : 'موافقة'); ?></button>
    <button type="button" class="ops-item" id="agOpsDisable" hidden><?php echo e($isEn ? 'Disable' : 'تعطيل'); ?></button>
    <button type="button" class="ops-item" id="agOpsEnable" hidden><?php echo e($isEn ? 'Enable' : 'تفعيل'); ?></button>
    <button type="button" class="ops-item" id="agOpsLogin" hidden><?php echo e($isEn ? 'Login as user' : 'دخول'); ?></button>
    <button type="button" class="ops-item ops-danger" id="agOpsDel" hidden><?php echo e($isEn ? 'Delete' : 'حذف'); ?></button>
</div>
<form method="post" id="agActForm" hidden>
    <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="action" id="agActName" value="">
    <input type="hidden" name="tenant_id" id="agActTid" value="">
    <input type="hidden" name="plan_code" id="agActPlan" value="">
</form>
<form method="post" action="impersonate.php" id="agLoginForm" hidden>
    <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="action" value="start">
    <input type="hidden" name="user_id" id="agLoginUid" value="">
</form>
<div class="ag-approve-veil" id="agApproveVeil" hidden>
    <form method="post" class="ag-approve-card" id="agApproveForm">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="approve">
        <input type="hidden" name="tenant_id" id="agApproveTid" value="">
        <b><?php echo e($isEn ? 'Approve and choose a package' : 'موافقة واختيار الباقة'); ?></b>
        <select name="plan_code" id="agApprovePlan" required>
            <option value=""><?php echo e($isEn ? 'Choose package' : 'اختار الباقة'); ?></option>
            <?php
            $saasPendAll = function_exists('saas_settings') ? saas_settings($settings) : array('plans' => array());
            $pendPlansAll = isset($saasPendAll['plans']) && is_array($saasPendAll['plans']) ? $saasPendAll['plans'] : array();
            foreach ($pendPlansAll as $pendCode => $pendRow):
                if (!is_array($pendRow)) {
                    continue;
                }
                $pendLabel = isset($pendRow['label']) ? (string) $pendRow['label'] : (string) $pendCode;
                $pendDays = isset($pendRow['days']) ? (int) $pendRow['days'] : 0;
            ?>
            <option value="<?php echo e($pendCode); ?>"><?php echo e($pendLabel . ($pendDays > 0 ? (' — ' . $pendDays . ($isEn ? 'd' : ' يوم')) : '')); ?></option>
            <?php endforeach; ?>
        </select>
        <div class="actions">
            <button class="btn" type="submit"><?php echo e($isEn ? 'Approve' : 'موافقة'); ?></button>
            <button class="btn ghost" type="button" id="agApproveClose"><?php echo e($isEn ? 'Cancel' : 'إلغاء'); ?></button>
        </div>
    </form>
</div>
<style>
.sys-head { display:flex; align-items:center; justify-content:space-between; gap:12px; margin:0 0 12px; flex-wrap:wrap; }
.sys-head h2 { margin:0; }
#sysUserBox { margin:0 0 14px; }
.ag-reg-mode { margin: 0 0 12px; font-weight: 800; color: #334155; }
.ag-reg-mode a { margin-inline-start: 6px; }
.sys-search { display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin:0 0 14px; }
.sys-search input[type="search"] { flex:1; min-width:220px; max-width:480px; }
.sys-st { display:inline-block; padding:3px 10px; border-radius:999px; font-size:12px; font-weight:800; }
.st-active { background:#dcfce7; color:#166534; }
.st-pending { background:#fef9c3; color:#854d0e; }
.st-expired { background:#fee2e2; color:#991b1b; }
.st-suspended { background:#f1f5f9; color:#475569; }
#saasAgentTable { width: 100%; border-collapse: collapse; border-spacing: 0; background: #fff; }
#saasAgentTable th, #saasAgentTable td { padding: 7px 8px; line-height: 1.35; font-size: 13px; vertical-align: middle; border: 1px solid #d7dee8; }
#saasAgentTable th { background: #f4f4f4; color: #475569; font-weight: 700; }
#saasAgentTable tbody tr.saas-agent-main td { background: #fff; border-radius: 0; }
#saasAgentTable tbody tr.saas-agent-main:nth-child(even) td { background: #f8fafc; }
#saasAgentTable tbody tr.saas-agent-main.is-on td, #saasAgentTable tbody tr.saas-agent-main:hover td { background: #eef6ff; }
.ag-user-link { color: #0f4c81; font-weight: 800; text-decoration: none; }
.ag-user-link:hover { text-decoration: underline; }
.ag-agencies { display: flex; flex-direction: column; gap: 2px; }
.ag-agencies span { font-weight: 700; }
.ag-ip { font-variant-numeric: tabular-nums; white-space: nowrap; }
.ag-approve-veil { position: fixed; inset: 0; z-index: 100040; background: rgba(15,23,42,.45); display: flex; align-items: center; justify-content: center; padding: 16px; }
.ag-approve-veil[hidden] { display: none !important; }
.ag-approve-card { width: min(420px, 100%); background: #fff; border-radius: 16px; padding: 16px; display: flex; flex-direction: column; gap: 10px; box-shadow: 0 24px 60px rgba(15,23,42,.22); }
.ag-approve-card select { height: 40px; font: inherit; }
.ag-id { display: flex; flex-direction: column; gap: 4px; min-height: 38px; justify-content: center; }
.ag-id b { font-size: 13px; line-height: 1.3; }
.ag-sub, .ag-sale { display: block; min-height: 16px; color: #64748b; font-size: 12px; font-weight: 700; }
.ag-actions { display: flex; align-items: center; gap: 8px; flex-wrap: nowrap; }
.ag-actions .inline-form { margin: 0; display: inline-flex; }
.ag-approve { gap: 6px; align-items: center; }
.ag-approve select { height: 32px; max-width: 150px; font: inherit; font-size: 12px; font-weight: 700; }
.ag-actions .btn { margin: 0; white-space: nowrap; }
.ag-check { width: 28px; text-align: center; }
.ag-check input { width: 15px; height: 15px; }
.ag-phone { display: inline-flex; align-items: center; gap: 4px; font-weight: 700; }
.ag-phone.is-wa { color: #15803d; font-weight: 800; }
#sysPhoneInp.is-wa { border-color: #16a34a; box-shadow: 0 0 0 3px rgba(22,163,74,.16); }
#sysPhoneInp.is-wait { border-color: #38bdf8; }
.sys-phone-note { display: block; margin-top: 4px; font-size: 12px; font-weight: 800; color: #64748b; min-height: 1em; }
.sys-phone-note.is-wa { color: #15803d; }
.sys-trial-toggle { display: flex; align-items: center; gap: 8px; margin: 0 0 6px; font-weight: 700; }
.sys-trial-toggle input { width: 16px; height: 16px; }
.ag-gauge { min-width: 72px; }
.ag-gauge b { display: block; font-size: 12px; line-height: 1.2; }
.ag-gauge i { display: block; height: 6px; border-radius: 99px; background: #e2e8f0; overflow: hidden; margin-top: 3px; }
.ag-gauge i span { display: block; height: 100%; border-radius: 99px; background: #94a3b8; }
.ag-gauge.is-ok b { color: #15803d; }
.ag-gauge.is-ok i span { background: #16a34a; }
.ag-gauge.is-low b { color: #b45309; }
.ag-gauge.is-low i span { background: #d97706; }
.ag-gauge.is-out b { color: #be123c; }
.ag-gauge.is-out i span { background: #e11d48; }
.ag-actions { display:flex; flex-wrap:nowrap; gap:4px; align-items:center; justify-content:flex-end; }
.ag-ops { position: relative; }
.ag-ops summary { list-style: none; cursor: pointer; background: #3d4856; color: #fff; border-radius: 14px; padding: 0 16px; height: 40px; min-width: 108px; font-weight: 700; font-size: 14px; display: inline-flex; align-items: center; justify-content: center; box-shadow: 0 4px 12px rgba(61,72,86,.12); }
.ag-ops summary::-webkit-details-marker { display: none; }
.ag-ops-menu { position: absolute; z-index: 30; top: 100%; inset-inline-end: 0; min-width: 120px; background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; box-shadow: 0 12px 30px rgba(15,23,42,.16); display: flex; flex-direction: column; padding: 4px; }
.ag-ops-menu a, .ag-ops-menu button { background: transparent; border: 0; text-align: start; padding: 7px 8px; border-radius: 8px; font: inherit; font-weight: 800; color: #0f172a; cursor: pointer; text-decoration: none; }
.ag-ops-menu a:hover, .ag-ops-menu button:hover { background: #f1f5f9; }
.ag-ops-menu button { color: #0f172a; }
.ag-ops-all { margin-inline-start: auto; }
.ag-hold { background: #b45309; color: #fff; border: 0; }
.ag-resume { background: #15803d; color: #fff; border: 0; }
#agOpsDel { color: #be123c; }
.ag-extend { display:inline-flex; gap:4px; align-items:center; }
.ag-extend input[type="number"] { width:64px; height:32px; }
.ag-as-col { width:52px; text-align:center; padding-left:4px; padding-right:4px; }
.ag-as-form { margin:0; display:inline-flex; }
.ag-as { position:relative; display:inline-flex; margin:0; cursor:pointer; }
.ag-as input { position:absolute; opacity:0; width:1px; height:1px; }
.ag-as i { width:30px; height:16px; border-radius:999px; background:#cbd5e1; display:inline-block; position:relative; }
.ag-as i::after { content:""; position:absolute; top:2px; right:2px; width:12px; height:12px; border-radius:50%; background:#fff; transition:right .15s; }
.ag-as input:checked + i { background:#16a34a; }
.ag-as input:checked + i::after { right:16px; }
.ag-as input:focus + i { box-shadow:0 0 0 2px rgba(22,163,74,.25); }
.del-row[hidden] { display:none !important; }
.del-row td { background:#f8fafc; }
.ag-del-form { display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
.ag-del-form[hidden] { display:none !important; }
.ag-del-form select { min-width:240px; max-width:360px; }
.table-compact td { vertical-align:middle; }
@media (max-width: 720px) {
  #saasAgentTable thead { display: none; }
  #saasAgentTable, #saasAgentTable tbody, #saasAgentTable tr.saas-agent-main, #saasAgentTable td {
    display: block; width: 100%; box-sizing: border-box;
  }
  #saasAgentTable tr.saas-agent-main {
    border: 1px solid #e2e8f0; border-radius: 14px; margin: 0 0 12px;
    padding: 10px 12px; background: #fff;
  }
  #saasAgentTable tr.saas-agent-main td {
    display: flex; justify-content: space-between; align-items: flex-start;
    gap: 10px; border: 0; padding: 6px 0; white-space: normal;
  }
  #saasAgentTable tr.saas-agent-main td::before {
    content: attr(data-label); font-weight: 800; color: #64748b; flex: 0 0 auto;
  }
  #saasAgentTable { border-spacing: 0; }
  #saasAgentTable tbody tr.saas-agent-main td { border: 0; border-radius: 0; background: transparent; }
}
</style>
<?php
$renewPlans = function_exists('saas_settings') ? saas_settings($settings) : array('plans' => array());
$renewPlans = isset($renewPlans['plans']) && is_array($renewPlans['plans']) ? $renewPlans['plans'] : array();
$renewPlanJs = array();
foreach ($renewPlans as $pCode => $pRow) {
    if (!is_array($pRow)) {
        continue;
    }
    $pPrice = isset($pRow['amount']) ? (float) $pRow['amount'] : 0;
    $pDis = isset($pRow['discount']) ? (float) $pRow['discount'] : 0;
    if ($pDis > $pPrice) {
        $pDis = $pPrice;
    }
    $renewPlanJs[] = array(
        'code' => (string) $pCode,
        'label' => isset($pRow['label']) ? (string) $pRow['label'] : (string) $pCode,
        'days' => max(1, (int) (isset($pRow['days']) ? $pRow['days'] : 30)),
        'net' => money_format_iqd($pPrice - $pDis, $config['currency']),
    );
}
?>
<div class="renew-veil" id="renewVeil" hidden>
    <form class="renew-card" method="post" id="renewForm">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="extend">
        <input type="hidden" name="tenant_id" id="renewTid" value="">
        <input type="hidden" name="plan_code" id="renewPlan" value="">
        <input type="hidden" name="days" id="renewDays" value="30">
        <div class="renew-top">
            <b id="renewTitle"><?php echo e($isEn ? 'Renew' : 'تجديد الاشتراك'); ?></b>
            <button class="btn ghost sm" type="button" id="renewClose"><?php echo e($isEn ? 'Close' : 'إغلاق'); ?></button>
        </div>
        <p class="meta" id="renewWho"></p>
        <div class="renew-plans" id="renewPlans"></div>
        <label for="renewRange"><?php echo e($isEn ? 'Days to add' : 'الأيام المتوفرة'); ?></label>
        <input type="range" id="renewRange" min="1" max="365" value="30">
        <div class="renew-read">
            <span id="renewLeft"></span>
            <strong id="renewEnd"></strong>
        </div>
        <div class="actions">
            <button class="btn" type="submit"><?php echo e($isEn ? 'Renew and send WhatsApp' : 'تجديد وإرسال واتساب'); ?></button>
        </div>
    </form>
</div>
<style>
.renew-veil{position:fixed;inset:0;z-index:100040;background:rgba(15,23,42,.45);display:flex;align-items:center;justify-content:center;padding:16px}
.renew-veil[hidden]{display:none !important}
.renew-card{width:min(460px,100%);background:#fff;border-radius:22px;padding:18px 16px 14px;box-shadow:0 24px 60px rgba(15,23,42,.22);display:flex;flex-direction:column;gap:10px}
.renew-top{display:flex;justify-content:space-between;align-items:center;gap:10px}
.renew-plans{display:flex;flex-direction:column;gap:8px}
.renew-plan{display:flex;justify-content:space-between;gap:8px;align-items:center;border:1px solid #e2e8f0;border-radius:12px;padding:10px 12px;background:#fff;font-weight:800;cursor:pointer;text-align:start}
.renew-plan.is-on{border-color:#16a34a;background:#f0fdf4;color:#166534}
.renew-read{display:flex;flex-direction:column;gap:4px;font-weight:800}
.renew-read strong{color:#0f172a}
#renewRange{width:100%}
</style>
<script>
(function () {
  var plans = <?php echo json_encode($renewPlanJs); ?>;
  var veil = document.getElementById('renewVeil');
  var form = document.getElementById('renewForm');
  if (!veil || !form) return;
  var tidEl = document.getElementById('renewTid');
  var planEl = document.getElementById('renewPlan');
  var daysEl = document.getElementById('renewDays');
  var range = document.getElementById('renewRange');
  var list = document.getElementById('renewPlans');
  var who = document.getElementById('renewWho');
  var left = document.getElementById('renewLeft');
  var end = document.getElementById('renewEnd');
  var title = document.getElementById('renewTitle');
  var base = 0;
  var picked = '';
  var isEn = <?php echo $isEn ? 'true' : 'false'; ?>;
  function z(n) { return n < 10 ? '0' + n : '' + n; }
  function fmt(ts) {
    var d = new Date(ts * 1000);
    return z(d.getDate()) + '-' + z(d.getMonth() + 1) + '-' + d.getFullYear() + ' ' + z(d.getHours()) + ':' + z(d.getMinutes());
  }
  function paint() {
    var days = range ? parseInt(range.value, 10) : 30;
    if (!days || days < 1) days = 1;
    if (daysEl) daysEl.value = String(days);
    var exp = base + (days * 86400);
    var now = Math.floor(Date.now() / 1000);
    var remain = Math.max(0, Math.ceil((exp - now) / 86400));
    if (left) left.textContent = (isEn ? 'Days left after renew: ' : 'الأيام المتبقية بعد التجديد: ') + remain;
    if (end) end.textContent = (isEn ? 'Ends: ' : 'تاريخ الانتهاء: ') + fmt(exp);
    var nodes = list ? list.querySelectorAll('.renew-plan') : [];
    for (var i = 0; i < nodes.length; i++) {
      nodes[i].className = 'renew-plan' + (nodes[i].getAttribute('data-code') === picked ? ' is-on' : '');
    }
    if (planEl) planEl.value = picked;
  }
  function choose(code, days) {
    picked = code;
    if (range) {
      var max = parseInt(range.max, 10) || 365;
      if (days > max) range.max = String(days);
      range.value = String(days);
    }
    paint();
  }
  if (list) {
    list.innerHTML = '';
    for (var p = 0; p < plans.length; p++) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'renew-plan';
      b.setAttribute('data-code', plans[p].code);
      b.setAttribute('data-days', String(plans[p].days));
      b.textContent = plans[p].label + ' · ' + plans[p].days + (isEn ? ' days · ' : ' يوم · ') + plans[p].net;
      b.addEventListener('click', function () {
        choose(this.getAttribute('data-code'), parseInt(this.getAttribute('data-days'), 10) || 30);
      });
      list.appendChild(b);
    }
  }
  if (range) range.addEventListener('input', function () {
    picked = '';
    paint();
  });
  window.agOpenRenew = function (tid, name, phone, baseTs) {
    base = parseInt(baseTs, 10) || Math.floor(Date.now() / 1000);
    if (tidEl) tidEl.value = tid || '';
    if (title) title.textContent = (isEn ? 'Renew ' : 'تجديد ') + (name || '');
    if (who) who.textContent = phone ? ((isEn ? 'WhatsApp: ' : 'واتساب على: ') + phone) : (isEn ? 'No phone saved' : 'ماكو رقم محفوظ');
    if (plans.length) choose(plans[0].code, plans[0].days);
    else choose('', 30);
    veil.hidden = false;
  };
  var closeBtn = document.getElementById('renewClose');
  if (closeBtn) closeBtn.addEventListener('click', function () { veil.hidden = true; });
  veil.addEventListener('click', function (e) { if (e.target === veil) veil.hidden = true; });
})();
</script>
<script>
(function () {
  var btn = document.getElementById('sysUserToggle');
  var box = document.getElementById('sysUserBox');
  if (btn && box) {
  btn.addEventListener('click', function () {
    box.hidden = !box.hidden;
    if (!box.hidden) {
      var first = box.querySelector('input[name="username"]');
      if (first) first.focus();
    }
  });
  }
  var pick = document.getElementById('restoreAgencyPick');
  var pack = document.getElementById('agencyPackFile');
  if (pick && pack) {
    pick.addEventListener('change', function () {
      var on = pick.value === 'file';
      pack.hidden = !on;
      pack.required = on;
    });
  }
  function checkedIds() {
    var boxes = document.querySelectorAll('.ag-row-check:checked');
    var ids = [];
    for (var i = 0; i < boxes.length; i++) ids.push(boxes[i].value);
    return ids;
  }
  var needOne = <?php echo json_encode($isEn ? 'Tick one agent.' : 'علّم وكيل واحد.'); ?>;
  var needSome = <?php echo json_encode($isEn ? 'Tick the agents first.' : 'علّم الوكلاء أول.'); ?>;
  var editBtn = document.getElementById('agOpsEdit');
  var addBtn = document.getElementById('agOpsAdd');
  var delBtn = document.getElementById('agOpsDel');
  var opsBtn = document.getElementById('agOpsBtn');
  var opsDrop = document.getElementById('agOpsDropdown');
  var opsHint = document.getElementById('agOpsHint');
  var opsSep = document.getElementById('agOpsSep');
  var renewBtn = document.getElementById('agOpsRenew');
  var approveBtn = document.getElementById('agOpsApprove');
  var disableBtn = document.getElementById('agOpsDisable');
  var enableBtn = document.getElementById('agOpsEnable');
  var loginBtn = document.getElementById('agOpsLogin');
  var actForm = document.getElementById('agActForm');
  var approveVeil = document.getElementById('agApproveVeil');
  function selectedRows() {
    var ids = checkedIds();
    var rows = [];
    for (var i = 0; i < ids.length; i++) {
      var tr = document.querySelector('tr.saas-agent-main[data-tid="' + ids[i] + '"]');
      if (tr) rows.push(tr);
    }
    return rows;
  }
  function markSelected() {
    var rows = document.querySelectorAll('tr.saas-agent-main');
    for (var i = 0; i < rows.length; i++) {
      var box = rows[i].querySelector('.ag-row-check');
      rows[i].classList.toggle('is-on', !!(box && box.checked));
    }
  }
  function syncEdit() {
    var rows = selectedRows();
    var n = rows.length;
    var one = n === 1 ? rows[0] : null;
    var st = one ? (one.getAttribute('data-status') || '') : '';
    if (opsHint) opsHint.hidden = n > 0;
    if (opsSep) opsSep.hidden = n < 1;
    if (editBtn) editBtn.hidden = n !== 1;
    if (renewBtn) renewBtn.hidden = !(one && st !== 'pending');
    if (approveBtn) approveBtn.hidden = !(one && st === 'pending');
    if (disableBtn) disableBtn.hidden = !(one && st !== 'suspended');
    if (enableBtn) enableBtn.hidden = !(one && (st === 'suspended' || st === 'pending'));
    if (loginBtn) loginBtn.hidden = !(one && st === 'active' && parseInt(one.getAttribute('data-login-uid') || '0', 10) > 0);
    if (delBtn) delBtn.hidden = n < 1;
    markSelected();
  }
  function closeOps() {
    if (!opsDrop) return;
    opsDrop.classList.add('hidden');
    opsDrop.classList.remove('ops-float');
    if (opsBtn) opsBtn.setAttribute('aria-expanded', 'false');
  }
  function placeOps(x, y) {
    if (!opsDrop) return;
    opsDrop.classList.remove('hidden');
    opsDrop.classList.add('ops-float');
    var w = opsDrop.offsetWidth || 210;
    var h = opsDrop.offsetHeight || 180;
    var left = Math.max(8, Math.min(x, window.innerWidth - w - 8));
    var top = Math.max(8, Math.min(y, window.innerHeight - h - 8));
    opsDrop.style.left = left + 'px';
    opsDrop.style.top = top + 'px';
    if (opsBtn) opsBtn.setAttribute('aria-expanded', 'true');
  }
  function selectOnly(tr) {
    var boxes = document.querySelectorAll('.ag-row-check');
    for (var i = 0; i < boxes.length; i++) boxes[i].checked = false;
    var box = tr ? tr.querySelector('.ag-row-check') : null;
    if (box) box.checked = true;
    syncEdit();
  }
  function postAct(action, tid, plan) {
    if (!actForm) return;
    document.getElementById('agActName').value = action;
    document.getElementById('agActTid').value = tid;
    document.getElementById('agActPlan').value = plan || '';
    actForm.submit();
  }
  if (editBtn) editBtn.addEventListener('click', function () {
    var ids = checkedIds();
    if (ids.length !== 1) return;
    window.location.href = 'saas_agents.php?edit=' + encodeURIComponent(ids[0]);
  });
  if (renewBtn) renewBtn.addEventListener('click', function () {
    var rows = selectedRows();
    if (rows.length !== 1 || typeof window.agOpenRenew !== 'function') return;
    closeOps();
    window.agOpenRenew(rows[0].getAttribute('data-tid'), rows[0].getAttribute('data-user'), rows[0].getAttribute('data-phone'), rows[0].getAttribute('data-base'));
  });
  if (disableBtn) disableBtn.addEventListener('click', function () {
    var rows = selectedRows();
    if (rows.length !== 1) return;
    var stOff = rows[0].getAttribute('data-status') || '';
    if (!confirm(stOff === 'pending'
      ? <?php echo json_encode($isEn ? 'Reject this request?' : 'رفض هذا الطلب؟'); ?>
      : <?php echo json_encode($isEn ? 'Disable this user?' : 'تعطيل هذا المستخدم؟'); ?>)) return;
    postAct('reject', rows[0].getAttribute('data-tid'));
  });
  if (enableBtn) enableBtn.addEventListener('click', function () {
    var rows = selectedRows();
    if (rows.length !== 1) return;
    var st = rows[0].getAttribute('data-status') || '';
    if (st === 'pending') {
      if (approveBtn) approveBtn.click();
      return;
    }
    postAct('resume', rows[0].getAttribute('data-tid'));
  });
  if (approveBtn) approveBtn.addEventListener('click', function () {
    var rows = selectedRows();
    if (rows.length !== 1 || !approveVeil) return;
    closeOps();
    document.getElementById('agApproveTid').value = rows[0].getAttribute('data-tid') || '';
    var planSel = document.getElementById('agApprovePlan');
    if (planSel) planSel.value = rows[0].getAttribute('data-plan') || '';
    approveVeil.hidden = false;
  });
  var approveClose = document.getElementById('agApproveClose');
  if (approveClose && approveVeil) approveClose.addEventListener('click', function () { approveVeil.hidden = true; });
  if (approveVeil) approveVeil.addEventListener('click', function (e) { if (e.target === approveVeil) approveVeil.hidden = true; });
  if (loginBtn) loginBtn.addEventListener('click', function () {
    var rows = selectedRows();
    var uid = rows.length === 1 ? (rows[0].getAttribute('data-login-uid') || '') : '';
    if (!uid) return;
    document.getElementById('agLoginUid').value = uid;
    document.getElementById('agLoginForm').submit();
  });
  if (opsBtn && opsDrop) {
    opsBtn.addEventListener('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      syncEdit();
      if (!opsDrop.classList.contains('hidden') && !opsDrop.classList.contains('ops-float')) {
        closeOps();
        return;
      }
      var rect = opsBtn.getBoundingClientRect();
      placeOps(rect.left, rect.bottom + 4);
      opsDrop.classList.remove('ops-float');
      opsDrop.style.left = rect.left + 'px';
      opsDrop.style.top = (rect.bottom + 4) + 'px';
    });
  }
  var agentTable = document.getElementById('saasAgentTable');
  if (agentTable) {
    agentTable.addEventListener('click', function (e) {
      if (e.target.closest('a,button,input,label,select,textarea')) return;
      var tr = e.target.closest('tr.saas-agent-main');
      if (!tr) return;
      selectOnly(tr);
    });
    agentTable.addEventListener('contextmenu', function (e) {
      var tr = e.target.closest('tr.saas-agent-main');
      if (!tr) return;
      e.preventDefault();
      selectOnly(tr);
      placeOps(e.clientX, e.clientY);
    });
  }
  document.addEventListener('click', function (e) {
    if (!opsDrop || opsDrop.classList.contains('hidden')) return;
    if (e.target.closest('#agOpsDropdown') || e.target.closest('#agOpsBtn')) return;
    closeOps();
  });
  var rowChecks = document.querySelectorAll('.ag-row-check');
  for (var rc = 0; rc < rowChecks.length; rc++) {
    rowChecks[rc].addEventListener('change', syncEdit);
  }
  syncEdit();
  if (addBtn) addBtn.addEventListener('click', function () {
    window.location.href = 'saas_agents.php?add=1';
  });
  var delForm = document.getElementById('agDelShared');
  var delIds = document.getElementById('agDelIds');
  var delCancel = document.getElementById('agDelCancel');
  function fillDelIds(ids) {
    if (!delIds) return;
    delIds.innerHTML = '';
    for (var i = 0; i < ids.length; i++) {
      var input = document.createElement('input');
      input.type = 'hidden';
      input.name = 'tenant_ids[]';
      input.value = ids[i];
      delIds.appendChild(input);
    }
  }
  if (delBtn && delForm) delBtn.addEventListener('click', function () {
    var ids = checkedIds();
    if (!ids.length) { alert(needSome); return; }
    fillDelIds(ids);
    delForm.hidden = false;
    var ops = document.getElementById('agOpsAll');
    if (ops) ops.removeAttribute('open');
  });
  if (delCancel && delForm) delCancel.addEventListener('click', function () { delForm.hidden = true; });
  if (delForm) {
    var sel = delForm.querySelector('[name="data_dest"]');
    var go = delForm.querySelector('.js-del-confirm');
    function arm(on) { if (go) go.disabled = !on; }
    function downloadOne(tid) {
      return fetch('saas_agents.php?export_agent=' + encodeURIComponent(tid), { credentials: 'same-origin' })
        .then(function (r) {
          if (!r.ok) throw new Error('fail');
          return r.blob();
        })
        .then(function (blob) {
          var a = document.createElement('a');
          a.href = URL.createObjectURL(blob);
          a.download = 'agent-data-' + tid + '.zip';
          document.body.appendChild(a);
          a.click();
          a.remove();
        });
    }
    if (sel) sel.addEventListener('change', function () {
      delForm.removeAttribute('data-ready');
      if (!sel.value) { arm(false); return; }
      if (sel.value !== 'download') { arm(true); return; }
      var ids = checkedIds();
      if (ids.length !== 1) {
        arm(false);
        alert(needOne);
        sel.value = '';
        return;
      }
      arm(false);
      downloadOne(ids[0]).then(function () {
        delForm.setAttribute('data-ready', '1');
        arm(true);
      }).catch(function () {
        arm(false);
        alert(<?php echo json_encode($isEn ? 'Download failed. The agent was not deleted.' : 'ما انحمل الملف، وما انحذف الوكيل'); ?>);
      });
    });
    delForm.addEventListener('submit', function (e) {
      fillDelIds(checkedIds());
      if (!sel || !sel.value || (go && go.disabled) || !delIds || !delIds.children.length) {
        e.preventDefault();
        return;
      }
      if (sel.value === 'download' && delForm.getAttribute('data-ready') !== '1') {
        e.preventDefault();
      }
    });
  }
  var checkAll = document.getElementById('agCheckAll');
  if (checkAll) {
    checkAll.addEventListener('change', function () {
      var boxes = document.querySelectorAll('.ag-row-check');
      for (var b = 0; b < boxes.length; b++) boxes[b].checked = checkAll.checked;
      syncEdit();
    });
  }
  var phoneNodes = document.querySelectorAll('.ag-phone');
  var phoneQueue = [];
  for (var pn = 0; pn < phoneNodes.length; pn++) phoneQueue.push(phoneNodes[pn]);
  var phoneBusy = 0;
  function pumpPhones() {
    while (phoneBusy < 3 && phoneQueue.length) {
      phoneBusy++;
      var el = phoneQueue.shift();
      (function (node) {
        var phone = node.getAttribute('data-phone') || '';
        var xhr = new XMLHttpRequest();
        xhr.open('GET', 'saas_agents.php?ajax=wa_phone&phone=' + encodeURIComponent(phone), true);
        xhr.timeout = 12000;
        function done() {
          phoneBusy--;
          pumpPhones();
        }
        xhr.onload = function () {
          try {
            var data = JSON.parse(xhr.responseText);
            if (data && data.ok) {
              node.className += ' is-wa';
              node.appendChild(document.createTextNode(' \u2713 \u062a\u0645 \u0627\u0644\u062a\u062d\u0642\u0642'));
            }
          } catch (err) {}
          done();
        };
        xhr.onerror = xhr.ontimeout = done;
        xhr.send();
      })(el);
    }
  }
  pumpPhones();
})();
</script>
<script>
(function () {
  var phone = document.getElementById('sysPhoneInp');
  var note = document.getElementById('sysPhoneNote');
  var trialOn = document.getElementById('sysTrialOn');
  var trialDays = document.getElementById('sysTrialDays');
  if (trialOn && trialDays) {
    function syncTrial() { trialDays.disabled = !trialOn.checked; }
    trialOn.addEventListener('change', syncTrial);
    syncTrial();
  }
  if (!phone) return;
  var wait = 0;
  var ticket = 0;
  function digitsOf(raw) {
    var d = String(raw || '').replace(/\D/g, '');
    if (d.indexOf('00964') === 0) d = d.slice(2);
    if (d.indexOf('964') === 0 && d.length >= 12) d = '0' + d.slice(3);
    if (d.charAt(0) === '7' && d.length === 10) d = '0' + d;
    return d.slice(0, 11);
  }
  function paint(state, text) {
    phone.classList.toggle('is-wa', state === 'wa');
    phone.classList.toggle('is-wait', state === 'wait');
    if (!note) return;
    note.textContent = text || '';
    note.classList.toggle('is-wa', state === 'wa');
  }
  function check() {
    var digits = digitsOf(phone.value);
    if (digits.length !== 11) {
      paint('', '');
      return;
    }
    var mine = ++ticket;
    paint('wait', <?php echo json_encode($isEn ? 'Checking WhatsApp…' : 'جاري التأكد من واتساب…'); ?>);
    fetch('saas_agents.php?ajax=wa_phone&phone=' + encodeURIComponent(digits), { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (mine !== ticket) return;
        if (d && d.ok) {
          paint('wa', <?php echo json_encode($isEn ? 'On WhatsApp' : 'عليه واتساب'); ?>);
        } else if (d && d.checked) {
          paint('', <?php echo json_encode($isEn ? 'No WhatsApp on this number' : 'ماكو واتساب على هذا الرقم'); ?>);
        } else {
          paint('', <?php echo json_encode($isEn ? 'Could not check WhatsApp' : 'ما قدرنا نتحقق من واتساب'); ?>);
        }
      })
      .catch(function () {
        if (mine !== ticket) return;
        paint('', '');
      });
  }
  phone.addEventListener('input', function () {
    if (wait) clearTimeout(wait);
    wait = setTimeout(check, 450);
  });
  phone.addEventListener('blur', check);
  if (digitsOf(phone.value).length === 11) check();
})();
</script>
<script>
(function () {
  var forms = document.querySelectorAll('.ag-as-form');
  for (var i = 0; i < forms.length; i++) {
    (function (form) {
      var box = form.querySelector('input[type="checkbox"]');
      if (!box) return;
      box.addEventListener('change', function () {
        var body = new FormData(form);
        body.set('allow_login_as', box.checked ? '1' : '0');
        body.set('ajax', '1');
        fetch('saas_agents.php', { method: 'POST', body: body, credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (d) {
            if (!d || !d.ok) box.checked = !box.checked;
          })
          .catch(function () { box.checked = !box.checked; });
      });
    })(forms[i]);
  }
})();
</script>
<?php render_footer(); ?>
