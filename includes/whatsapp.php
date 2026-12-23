<?php

/**
 * جلسة واتساب لهذا الحساب على البوابة المشتركة.
 * الوكيل: agent_{id}. وكالة: u{id}. ما نرجع default إلا لمدير المنصة وهو فاتح الجلسة.
 */
function whatsapp_session_for_user_row($user, $pdo = null)
{
    if (!$user || empty($user['id'])) {
        return '';
    }
    $id = (int) $user['id'];
    $role = function_exists('normalize_admin_role')
        ? normalize_admin_role(isset($user['role']) ? $user['role'] : '')
        : (isset($user['role']) ? (string) $user['role'] : '');
    $tid = isset($user['tenant_id']) ? (int) $user['tenant_id'] : 1;
    if ($role === 'agent' && empty($_SESSION['admin_sas_shadow'])) {
        return 'agent_' . $id;
    }
    if ($role === 'admin' && $tid <= 1) {
        return 'default';
    }
    if ($role === 'admin' || $tid <= 1) {
        return $role === 'admin' ? ('u' . $id) : '';
    }
    if ($pdo && $tid > 1) {
        try {
            $st = $pdo->prepare(
                'SELECT id FROM admin_users WHERE tenant_id = :t AND role = "admin" AND is_active = 1 ORDER BY id ASC LIMIT 1'
            );
            $st->execute(array(':t' => $tid));
            $oid = (int) $st->fetchColumn();
            if ($oid > 0) {
                return 'u' . $oid;
            }
        } catch (Exception $e) {
        }
    }
    return 'u' . $id;
}

function whatsapp_session_id()
{
    if (!function_exists('current_admin')) {
        return '';
    }
    $admin = current_admin();
    if (!$admin || empty($admin['id'])) {
        return '';
    }
    global $pdo;
    if (!empty($_SESSION['admin_sas_shadow']) && !empty($_SESSION['admin_sas_manager_id']) && $pdo) {
        $shadow = whatsapp_session_for_sas_parent($pdo, (int) $_SESSION['admin_sas_manager_id']);
        if ($shadow !== '') {
            return $shadow;
        }
    }
    return whatsapp_session_for_user_row($admin, isset($pdo) ? $pdo : null);
}

function whatsapp_user_match_score($row)
{
    $role = function_exists('normalize_admin_role')
        ? normalize_admin_role(isset($row['role']) ? $row['role'] : '')
        : '';
    $score = !empty($row['is_active']) ? 2 : 0;
    if ($role === 'admin') {
        $score += 4;
    } elseif ($role === 'agent') {
        $score += 2;
    }
    return $score;
}

function whatsapp_portal_user_for_sas($pdo, $sasId)
{
    static $cache = array();
    static $ensured = false;
    $sasId = (int) $sasId;
    if ($sasId <= 0 || !$pdo) {
        return null;
    }
    if (array_key_exists($sasId, $cache)) {
        return $cache[$sasId];
    }
    if (!$ensured && function_exists('ensure_admin_users_table')) {
        try {
            ensure_admin_users_table($pdo);
        } catch (Exception $e) {
        }
        $ensured = true;
    }
    $best = null;
    $bestScore = -1;
    $consider = function ($row) use (&$best, &$bestScore) {
        if (!$row || empty($row['id'])) {
            return;
        }
        $score = whatsapp_user_match_score($row);
        if ($score > $bestScore) {
            $best = $row;
            $bestScore = $score;
        }
    };
    try {
        $st = $pdo->prepare(
            'SELECT id, username, display_name, role, is_active, tenant_id, sas_manager_id, wa_cover_ids
             FROM admin_users WHERE sas_manager_id = :m'
        );
        $st->execute(array(':m' => $sasId));
        foreach ($st->fetchAll() as $row) {
            $consider($row);
        }
    } catch (Exception $e) {
    }
    if ($bestScore < 5 && function_exists('portal_sas_tree_maps')) {
        $name = '';
        $maps = portal_sas_tree_maps($pdo);
        if (!empty($maps['by_user']) && is_array($maps['by_user'])) {
            foreach ($maps['by_user'] as $uname => $mid) {
                if ((int) $mid === $sasId) {
                    $name = strtolower(trim((string) $uname));
                    break;
                }
            }
        }
        if ($name !== '') {
            try {
                $stn = $pdo->prepare(
                    'SELECT id, username, display_name, role, is_active, tenant_id, sas_manager_id, wa_cover_ids
                     FROM admin_users
                     WHERE LOWER(username) = :u OR LOWER(display_name) = :d'
                );
                $stn->execute(array(':u' => $name, ':d' => $name));
                foreach ($stn->fetchAll() as $row) {
                    $consider($row);
                }
            } catch (Exception $e) {
            }
        }
    }
    $cache[$sasId] = $best;
    return $best;
}

function whatsapp_cover_id_set($row)
{
    $raw = ($row && isset($row['wa_cover_ids'])) ? (string) $row['wa_cover_ids'] : '';
    $out = array();
    foreach (explode(',', $raw) as $part) {
        $id = (int) trim($part);
        if ($id > 0) {
            $out[$id] = true;
        }
    }
    return $out;
}

/** جلسة الإشعار لمشتركي هذا المدير: رقمه، أو رقم اللي فوقه إذا مفعّل التغطية */
function whatsapp_session_for_sas_parent($pdo, $parentId)
{
    $parentId = (int) $parentId;
    $owner = whatsapp_portal_user_for_sas($pdo, $parentId);
    if (!$owner) {
        return '';
    }
    $ownerId = (int) $owner['id'];
    if (!whatsapp_audience_allows($pdo, $ownerId, 'subscribers')) {
        return '';
    }
    $parentOf = array();
    if (function_exists('portal_sas_tree_maps')) {
        $maps = portal_sas_tree_maps($pdo);
        if (!empty($maps['parent_of']) && is_array($maps['parent_of'])) {
            $parentOf = $maps['parent_of'];
        }
    }
    $cur = $parentId;
    for ($i = 0; $i < 8; $i++) {
        if (!isset($parentOf[$cur])) {
            break;
        }
        $up = (int) $parentOf[$cur];
        if ($up <= 0) {
            break;
        }
        $anc = whatsapp_portal_user_for_sas($pdo, $up);
        if ($anc && $anc !== $owner) {
            $cover = whatsapp_cover_id_set($anc);
            if (!empty($cover[$ownerId]) && whatsapp_audience_allows($pdo, (int) $anc['id'], 'subscribers')) {
                $sess = whatsapp_session_for_user_row($anc, $pdo);
                if ($sess !== '' && $sess !== 'default') {
                    return $sess;
                }
            }
        }
        $cur = $up;
    }
    $own = whatsapp_session_for_user_row($owner, $pdo);
    if ($own === 'default' || $own === '') {
        return '';
    }
    if (!whatsapp_audience_allows($pdo, $ownerId, 'subscribers')) {
        return '';
    }
    return $own;
}

function whatsapp_session_for_subscriber($pdo, $subscriberId, $parentId = 0)
{
    $parentId = (int) $parentId;
    $subscriberId = (int) $subscriberId;
    if ($parentId <= 0 && $subscriberId > 0 && $pdo) {
        try {
            $st = $pdo->prepare(
                'SELECT parent_id FROM sas_users_cache
                 WHERE local_subscriber_id = :id AND parent_id > 0
                 ORDER BY synced_at DESC LIMIT 1'
            );
            $st->execute(array(':id' => $subscriberId));
            $parentId = (int) $st->fetchColumn();
        } catch (Exception $e) {
            $parentId = 0;
        }
    }
    if ($parentId <= 0) {
        return '';
    }
    return whatsapp_session_for_sas_parent($pdo, $parentId);
}

/** هذا الرقم يرسل فقط لمن جلسة واتسابه هي جلسة الحساب المفتوح */
function whatsapp_may_message_subscriber($pdo, $subscriberId, $parentId = 0)
{
    $mine = function_exists('whatsapp_session_id') ? whatsapp_session_id() : '';
    if ($mine === '' || $mine === 'default') {
        return false;
    }
    $sess = whatsapp_session_for_subscriber($pdo, (int) $subscriberId, (int) $parentId);
    if ($sess === $mine) {
        return true;
    }
    if ($sess !== '') {
        return false;
    }
    // ماكو واتساب على الوكيل: مدير الشركة يرسل، الوكيل لا
    if (function_exists('is_agent_user') && is_agent_user()) {
        return false;
    }
    if (function_exists('is_group_manager_user') && is_group_manager_user()) {
        return false;
    }
    return true;
}

/** مدراء الساس اللي رسائلهم تطلع من واتساب الحساب المفتوح */
function whatsapp_my_sas_parent_ids($pdo)
{
    static $done = false;
    static $ready = false;
    static $ids = array();
    if ($done) {
        return array($ready, $ids);
    }
    $done = true;
    $mine = function_exists('whatsapp_session_id') ? whatsapp_session_id() : '';
    if ($mine === '' || $mine === 'default' || !$pdo || !function_exists('whatsapp_session_for_sas_parent')) {
        return array($ready, $ids);
    }
    $pool = array();
    if (function_exists('portal_sas_tree_maps')) {
        $maps = portal_sas_tree_maps($pdo);
        if (!empty($maps['parent_of']) && is_array($maps['parent_of'])) {
            $ready = true;
            foreach ($maps['parent_of'] as $child => $parent) {
                $pool[(int) $child] = true;
                $pool[(int) $parent] = true;
            }
        }
        if (!empty($maps['by_user']) && is_array($maps['by_user'])) {
            $ready = true;
            foreach ($maps['by_user'] as $mid) {
                $pool[(int) $mid] = true;
            }
        }
    }
    foreach (array_keys($pool) as $pid) {
        if ($pid > 0 && whatsapp_session_bound_to_sas_parent($pdo, $pid) === $mine) {
            $ids[] = (int) $pid;
        }
    }
    return array($ready, $ids);
}

/** جلسة المالك للعرض والسجل، بدون شرط جمهور الإرسال. */
function whatsapp_session_bound_to_sas_parent($pdo, $parentId)
{
    $parentId = (int) $parentId;
    $owner = whatsapp_portal_user_for_sas($pdo, $parentId);
    if (!$owner) {
        return '';
    }
    $ownerId = (int) $owner['id'];
    $parentOf = array();
    if (function_exists('portal_sas_tree_maps')) {
        $maps = portal_sas_tree_maps($pdo);
        if (!empty($maps['parent_of']) && is_array($maps['parent_of'])) {
            $parentOf = $maps['parent_of'];
        }
    }
    $cur = $parentId;
    for ($i = 0; $i < 8; $i++) {
        if (!isset($parentOf[$cur])) {
            break;
        }
        $up = (int) $parentOf[$cur];
        if ($up <= 0) {
            break;
        }
        $anc = whatsapp_portal_user_for_sas($pdo, $up);
        if ($anc && $anc !== $owner) {
            $cover = whatsapp_cover_id_set($anc);
            if (!empty($cover[$ownerId]) && whatsapp_audience_allows($pdo, (int) $anc['id'], 'subscribers')) {
                $sess = whatsapp_session_for_user_row($anc, $pdo);
                if ($sess !== '' && $sess !== 'default') {
                    return $sess;
                }
            }
        }
        $cur = $up;
    }
    $own = whatsapp_session_for_user_row($owner, $pdo);
    if ($own === 'default' || $own === '') {
        return '';
    }
    return $own;
}

function whatsapp_log_uses_parent_scope()
{
    if (!empty($_SESSION['admin_sas_shadow'])) {
        return true;
    }
    if (function_exists('is_agent_user') && is_agent_user()) {
        return true;
    }
    if (function_exists('is_group_manager_user') && is_group_manager_user()) {
        return true;
    }
    if (function_exists('is_accountant_user') && is_accountant_user()) {
        return true;
    }
    return false;
}

function whatsapp_log_scope_sql($alias = 's')
{
    global $pdo;
    $a = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $alias);
    if ($a === '') {
        $a = 's';
    }
    list($ready, $ids) = whatsapp_my_sas_parent_ids(isset($pdo) ? $pdo : null);
    if (!$ready) {
        return '';
    }
    if (!$ids) {
        return ' AND 1=0';
    }
    $in = implode(',', array_map('intval', $ids));
    $nameEq = function_exists('sas_sql_username_eq')
        ? sas_sql_username_eq($a . '.sas_username', 'cwa.username')
        : ($a . '.sas_username = cwa.username');
    return ' AND (
        SELECT cwa.parent_id FROM sas_users_cache cwa
        WHERE cwa.parent_id > 0
          AND (
            cwa.local_subscriber_id = ' . $a . '.id
            OR (
                ' . $a . '.sas_username IS NOT NULL AND ' . $a . '.sas_username <> \'\'
                AND ' . $nameEq . '
            )
          )
        ORDER BY cwa.synced_at DESC
        LIMIT 1
    ) IN (' . $in . ')';
}

function whatsapp_agency_sender_session($pdo, $userRow)
{
    if (!$userRow) {
        return '';
    }
    $tid = isset($userRow['tenant_id']) ? (int) $userRow['tenant_id'] : 0;
    if ($pdo && $tid > 1) {
        try {
            $st = $pdo->prepare(
                'SELECT id, username, display_name, role, is_active, tenant_id
                 FROM admin_users WHERE tenant_id = :t AND role = "admin" AND is_active = 1
                 ORDER BY id ASC LIMIT 1'
            );
            $st->execute(array(':t' => $tid));
            $boss = $st->fetch();
            if ($boss) {
                return whatsapp_session_for_user_row($boss, $pdo);
            }
        } catch (Exception $e) {
        }
    }
    $sess = whatsapp_session_for_user_row($userRow, $pdo);
    return $sess === 'default' ? '' : $sess;
}

function whatsapp_user_is_portal_admin($pdo, $userId)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return false;
    }
    try {
        $st = $pdo->prepare('SELECT role, tenant_id FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $userId));
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return false;
    }
    if (!$row) {
        return false;
    }
    $role = isset($row['role']) ? (string) $row['role'] : '';
    $tid = isset($row['tenant_id']) ? (int) $row['tenant_id'] : 0;
    return $role === 'admin' && $tid <= 1;
}

function whatsapp_portal_member_rows($pdo, $exceptId = 0)
{
    $exceptId = (int) $exceptId;
    $out = array();
    if (!$pdo) {
        return $out;
    }
    $ownerTid = function_exists('saas_owner_tenant_id') ? (int) saas_owner_tenant_id() : 0;
    try {
        $sql = 'SELECT id, username, display_name, role, is_active, tenant_id, phone
                FROM admin_users
                WHERE role = "admin" AND tenant_id > 1';
        if ($exceptId > 0) {
            $sql .= ' AND id <> ' . $exceptId;
        }
        if ($ownerTid > 1) {
            $sql .= ' AND tenant_id <> ' . $ownerTid;
        }
        $sql .= ' ORDER BY display_name ASC, id ASC';
        foreach ($pdo->query($sql)->fetchAll() as $row) {
            $out[] = $row;
        }
    } catch (Exception $e) {
        return array();
    }
    return $out;
}

function whatsapp_portal_admin_sync_cover($pdo, $userId)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo || !whatsapp_user_is_portal_admin($pdo, $userId)) {
        return;
    }
    $ids = array();
    foreach (whatsapp_portal_member_rows($pdo, $userId) as $row) {
        if (!empty($row['id']) && (!isset($row['is_active']) || (int) $row['is_active'] === 1)) {
            $ids[] = (int) $row['id'];
        }
    }
    try {
        $pdo->prepare('UPDATE admin_users SET wa_audience = "agents", wa_aud_set = 1, wa_cover_ids = :c WHERE id = :id')
            ->execute(array(':c' => implode(',', $ids), ':id' => $userId));
    } catch (Exception $e) {
    }
}

function whatsapp_cover_targets($pdo)
{
    $me = function_exists('current_admin') ? current_admin() : null;
    $meId = $me ? (int) $me['id'] : 0;
    if ($meId <= 0 || !$pdo) {
        return array();
    }
    if (whatsapp_user_is_portal_admin($pdo, $meId)) {
        return whatsapp_portal_member_rows($pdo, $meId);
    }
    $out = array();
    $seen = array();
    $add = function ($row) use (&$out, &$seen, $meId) {
        if (!is_array($row) || empty($row['id'])) {
            return;
        }
        $id = (int) $row['id'];
        if ($id <= 0 || $id === $meId || isset($seen[$id])) {
            return;
        }
        $seen[$id] = true;
        $out[] = $row;
    };
    $isAgent = function_exists('is_agent_user') && is_agent_user();
    $isGm = function_exists('is_group_manager_user') && is_group_manager_user();
    if ($isGm && function_exists('group_manager_team_ids')) {
        $ids = group_manager_team_ids($pdo);
        if ($ids) {
            $in = implode(',', array_map('intval', $ids));
            try {
                foreach ($pdo->query(
                    'SELECT id, username, display_name, role, is_active, tenant_id, phone FROM admin_users WHERE id IN (' . $in . ')'
                )->fetchAll() as $row) {
                    $add($row);
                }
            } catch (Exception $e) {
            }
        }
        return $out;
    }
    if ($isAgent) {
        $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
        try {
            $st = $pdo->prepare(
                'SELECT id, username, display_name, role, is_active, tenant_id, phone
                 FROM admin_users WHERE reports_to_user_id = :me AND tenant_id = :t AND is_active = 1'
            );
            $st->execute(array(':me' => $meId, ':t' => $tid));
            foreach ($st->fetchAll() as $row) {
                $add($row);
            }
        } catch (Exception $e) {
        }
        return $out;
    }
    if (function_exists('list_agent_users')) {
        foreach (list_agent_users($pdo, false) as $row) {
            $add($row);
        }
    }
    if (function_exists('portal_agencies_under_current')) {
        foreach (portal_agencies_under_current($pdo, '') as $row) {
            $add($row);
        }
    }
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
    if ($tid > 1) {
        try {
            $st = $pdo->prepare(
                'SELECT id, username, display_name, role, is_active, tenant_id, phone
                 FROM admin_users WHERE tenant_id = :t AND role = "group_manager"'
            );
            $st->execute(array(':t' => $tid));
            foreach ($st->fetchAll() as $row) {
                $add($row);
            }
        } catch (Exception $e) {
        }
    }
    return $out;
}

function whatsapp_audience_mode($pdo, $userId)
{
    $userId = (int) $userId;
    $mode = 'agents';
    if ($userId <= 0 || !$pdo) {
        return $mode;
    }
    if (function_exists('ensure_admin_users_table')) {
        try {
            ensure_admin_users_table($pdo);
        } catch (Exception $e) {
        }
    }
    if (function_exists('portal_setup_ensure')) {
        portal_setup_ensure($pdo);
    }
    try {
        $st = $pdo->prepare('SELECT wa_audience FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $userId));
        $raw = strtolower(trim((string) $st->fetchColumn()));
    } catch (Exception $e) {
        $raw = '';
    }
    if (whatsapp_user_is_portal_admin($pdo, $userId)) {
        return 'agents';
    }
    if ($raw === 'subscribers' || $raw === 'agents' || $raw === 'both') {
        try {
            $stSet = $pdo->prepare('SELECT wa_aud_set FROM admin_users WHERE id = :id LIMIT 1');
            $stSet->execute(array(':id' => $userId));
            $set = $stSet->fetchColumn();
            if ($set !== false && (string) $set === '0') {
                return '';
            }
        } catch (Exception $eSet) {
        }
        return $raw;
    }
    return $mode;
}

function whatsapp_audience_allows($pdo, $userId, $kind)
{
    $mode = whatsapp_audience_mode($pdo, $userId);
    $kind = ($kind === 'agents') ? 'agents' : 'subscribers';
    if ($mode === 'both') {
        return true;
    }
    return $mode === $kind;
}

function whatsapp_session_user_id($sessionId)
{
    $sessionId = trim((string) $sessionId);
    if (preg_match('/^u(\d+)$/', $sessionId, $m)) {
        return (int) $m[1];
    }
    if (preg_match('/^agent_(\d+)$/', $sessionId, $m)) {
        return (int) $m[1];
    }
    return 0;
}

function whatsapp_type_audience($type)
{
    $type = strtolower(trim((string) $type));
    if (substr($type, -6) === '_retry') {
        $type = substr($type, 0, -6);
    }
    $agents = array(
        'agent_welcome' => 1,
        'agent_approved' => 1,
        'agent_renew' => 1,
        'card_transfer' => 1,
        'card_pull' => 1,
        'card_return' => 1,
        'card_payment' => 1,
        'card_debt_remind' => 1,
    );
    if (isset($agents[$type])) {
        return 'agents';
    }
    $subs = array(
        'expiry_auto' => 1,
        'activation' => 1,
        'plus_day' => 1,
        'debt_created' => 1,
        'debt_updated' => 1,
        'reminder_debt' => 1,
        'reminder_auto' => 1,
        'reminder_manual' => 1,
        'days_left' => 1,
        'remind_days' => 1,
        'unpaid_overdue' => 1,
        'rental_fee' => 1,
        'rental_return' => 1,
        'payment' => 1,
        'bulk_debt' => 1,
        'bulk_overdue' => 1,
        'bulk_filter' => 1,
        'schedule_cut' => 1,
        'account_created' => 1,
        'phone_added' => 1,
        'auto_activate_on' => 1,
        'invoice' => 1,
        'debt_remind' => 1,
        'activation_cash' => 1,
        'activation_credit' => 1,
        'activation_debts' => 1,
        'activation_credit_debts' => 1,
    );
    if (isset($subs[$type])) {
        return 'subscribers';
    }
    return '';
}

function whatsapp_agent_notice_allowed($pdo, $senderId, $agentId)
{
    $senderId = (int) $senderId;
    $agentId = (int) $agentId;
    if ($senderId <= 0 || $agentId <= 0 || !$pdo) {
        return false;
    }
    if (!whatsapp_audience_allows($pdo, $senderId, 'agents')) {
        return false;
    }
    $cover = whatsapp_cover_selected($pdo, $senderId);
    return !empty($cover[$agentId]);
}

function whatsapp_notify_agent_card($pdo, $config, $senderId, $agentId, $profileName, $qty, $unit, $kind, $extra = '')
{
    $senderId = (int) $senderId;
    $agentId = (int) $agentId;
    $qty = (int) $qty;
    $unit = (float) $unit;
    $kind = ($kind === 'pull') ? 'pull' : 'transfer';
    $case = ($kind === 'pull') ? 'card_pull' : 'card_transfer';
    $logNotice = function ($ok, $phone, $body, $note) use ($pdo, $case, $config) {
        if (!function_exists('log_message')) {
            return;
        }
        $pack = array(
            'success' => !empty($ok),
            'phone' => (string) $phone,
            'body' => (string) $body,
            'type' => $case,
            'response' => ($note !== '' ? (string) $note : ($ok ? 'sent' : 'failed')),
        );
        if (is_array($config) && isset($config['tenant_id'])) {
            $pack['tenant_id'] = (int) $config['tenant_id'];
        }
        try {
            log_message($pdo, 0, $pack);
        } catch (Exception $eLog) {
        }
    };
    if ($senderId <= 0 || $agentId <= 0 || $qty < 1 || $unit <= 0 || !$pdo || !function_exists('whatsapp_send')) {
        return 'no_price';
    }
    if (!whatsapp_agent_notice_allowed($pdo, $senderId, $agentId)) {
        $logNotice(false, '', '', 'الوكيل مو ضمن تغطية إشعار التحويل');
        return 'not_covered';
    }
    $phone = '';
    $agentName = '';
    try {
        $st = $pdo->prepare('SELECT phone, display_name, username FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $agentId));
        $row = $st->fetch();
        if ($row) {
            $phone = trim((string) $row['phone']);
            $agentName = trim((string) $row['display_name']);
            if ($agentName === '') {
                $agentName = trim((string) $row['username']);
            }
        }
    } catch (Exception $e) {
        $phone = '';
    }
    if ($phone === '' || (function_exists('phone_is_placeholder') && phone_is_placeholder($phone))) {
        $logNotice(false, '', '', 'ما انرسل إشعار التحويل: ماكو رقم واتساب للوكيل');
        return 'no_phone';
    }
    $sendConfig = is_array($config) ? $config : array();
    if ($pdo && function_exists('user_apply_wa_pack_to_config')) {
        user_apply_wa_pack_to_config($sendConfig, $pdo, $senderId);
    }
    $key = function_exists('wa_case_template_key') ? wa_case_template_key($sendConfig, $case) : '';
    if ($key !== '' && function_exists('wa_template_is_on') && !wa_template_is_on($sendConfig, $key)) {
        $logNotice(false, $phone, '', 'ما انرسل إشعار التحويل: القالب متوقف');
        return 'no_template';
    }
    $tpl = '';
    if ($key !== '' && isset($sendConfig['templates'][$key])) {
        $tpl = trim((string) $sendConfig['templates'][$key]);
    }
    if ($tpl === '') {
        $logNotice(false, $phone, '', 'ما انرسل إشعار التحويل: القالب مو معيّن');
        return 'no_template';
    }
    $sum = $unit * $qty;
    $debt = function_exists('card_agent_running_debt') ? (float) card_agent_running_debt($pdo, $agentId) : $sum;
    $currency = isset($sendConfig['currency']) ? $sendConfig['currency'] : 'د.ع';
    $priceTxt = function_exists('money_format_iqd') ? money_format_iqd($unit, $currency) : number_format($unit, 0, '.', ',');
    $sumTxt = function_exists('money_format_iqd') ? money_format_iqd($sum, $currency) : number_format($sum, 0, '.', ',');
    $debtTxt = function_exists('money_format_iqd') ? money_format_iqd($debt, $currency) : number_format($debt, 0, '.', ',');
    $kindName = trim((string) $profileName);
    $msg = function_exists('tpl_fill') ? tpl_fill($tpl, array(
        'name' => $agentName,
        'package' => $kindName,
        'kind' => $kindName,
        'type' => $kindName,
        'category' => $kindName,
        'profile' => $kindName,
        'service' => $kindName,
        'qty' => (string) $qty,
        'count' => (string) $qty,
        'price' => $priceTxt,
        'total' => $sumTxt,
        'amount' => $sumTxt,
        'cost' => $sumTxt,
        'debt' => $debtTxt,
        'date' => date('Y-m-d'),
        'time' => date('H:i'),
    )) : $tpl;
    if ($kindName !== '' && strpos($msg, $kindName) === false) {
        $msg = rtrim($msg) . "\nالنوع: " . $kindName;
    }
    if (trim($msg) === '') {
        $logNotice(false, $phone, '', 'ما انرسل إشعار التحويل: القالب فارغ');
        return 'no_template';
    }
    $extra = trim((string) $extra);
    if (function_exists('mb_substr')) {
        $extra = mb_substr($extra, 0, 400, 'UTF-8');
    } elseif (strlen($extra) > 400) {
        $extra = substr($extra, 0, 400);
    }
    if ($extra !== '') {
        $msg = rtrim($msg) . "\n" . $extra;
    }
    $sender = null;
    if (function_exists('get_admin_user')) {
        $sender = get_admin_user($pdo, $senderId);
    }
    $sess = ($sender && function_exists('whatsapp_session_for_user_row'))
        ? whatsapp_session_for_user_row($sender, $pdo)
        : null;
    $sent = whatsapp_send($config, $phone, $msg, $case, $sess);
    if (!is_array($sent)) {
        $sent = array('success' => false, 'response' => 'failed');
    }
    $sent['phone'] = $phone;
    $sent['body'] = $msg;
    $sent['type'] = $case;
    if (empty($sent['response'])) {
        $sent['response'] = !empty($sent['success']) ? 'sent' : 'failed';
    }
    $logNotice(!empty($sent['success']), $phone, $msg, isset($sent['response']) ? (string) $sent['response'] : '');
    return !empty($sent['success']) ? 'sent' : 'failed';
}

function whatsapp_cover_selected($pdo, $userId)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return array();
    }
    if (function_exists('ensure_admin_users_table')) {
        try {
            ensure_admin_users_table($pdo);
        } catch (Exception $e) {
        }
    }
    try {
        $st = $pdo->prepare('SELECT wa_cover_ids FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $userId));
        $raw = $st->fetchColumn();
    } catch (Exception $e) {
        return array();
    }
    if (whatsapp_user_is_portal_admin($pdo, $userId)) {
        $out = array();
        foreach (whatsapp_portal_member_rows($pdo, $userId) as $row) {
            if (!empty($row['id']) && (!isset($row['is_active']) || (int) $row['is_active'] === 1)) {
                $out[(int) $row['id']] = true;
            }
        }
        return $out;
    }
    $out = array();
    foreach (explode(',', (string) $raw) as $part) {
        $id = (int) trim($part);
        if ($id > 0) {
            $out[$id] = true;
        }
    }
    return $out;
}

function whatsapp_notify_owner_id($pdo)
{
    $me = function_exists('current_admin') ? current_admin() : null;
    $meId = $me ? (int) $me['id'] : 0;
    if ($meId > 0 && function_exists('is_admin_user') && is_admin_user()
        && !(function_exists('is_accountant_user') && is_accountant_user())) {
        return $meId;
    }
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
    if ($tid > 0 && $pdo) {
        try {
            $st = $pdo->prepare(
                'SELECT id FROM admin_users WHERE role = "admin" AND tenant_id = :t ORDER BY id ASC LIMIT 1'
            );
            $st->execute(array(':t' => $tid));
            $oid = (int) $st->fetchColumn();
            if ($oid > 0) {
                return $oid;
            }
        } catch (Exception $e) {
        }
    }
    return $meId;
}

function whatsapp_notifications_enabled($pdo = null, $sessionId = null)
{
    if (!$pdo) {
        global $pdo;
    }
    if (!$pdo) {
        return true;
    }
    if (function_exists('ensure_admin_users_table')) {
        ensure_admin_users_table($pdo);
    }
    $uid = 0;
    $sessionId = trim((string) $sessionId);
    if (preg_match('/^u(\d+)$/', $sessionId, $m)) {
        $uid = (int) $m[1];
    } elseif (preg_match('/^agent_(\d+)$/', $sessionId, $m)) {
        $uid = (int) $m[1];
    }
    if ($uid <= 0) {
        $uid = whatsapp_notify_owner_id($pdo);
    } else {
        try {
            $stT = $pdo->prepare('SELECT tenant_id, role FROM admin_users WHERE id = :id LIMIT 1');
            $stT->execute(array(':id' => $uid));
            $rowT = $stT->fetch();
            if ($rowT && (string) $rowT['role'] !== 'admin') {
                $stO = $pdo->prepare(
                    'SELECT id FROM admin_users WHERE role = "admin" AND tenant_id = :t ORDER BY id ASC LIMIT 1'
                );
                $stO->execute(array(':t' => (int) $rowT['tenant_id']));
                $oid = (int) $stO->fetchColumn();
                if ($oid > 0) {
                    $uid = $oid;
                }
            }
        } catch (Exception $e) {
        }
    }
    if ($uid <= 0) {
        return true;
    }
    try {
        $st = $pdo->prepare('SELECT wa_notify FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $uid));
        $v = $st->fetchColumn();
        if ($v === false || $v === null) {
            return true;
        }
        return (int) $v === 1;
    } catch (Exception $e) {
        return true;
    }
}

function whatsapp_send($config, $phone, $message, $type = 'text', $sessionId = null)
{
    $wa = isset($config['whatsapp']) ? $config['whatsapp'] : array();
    if (trim((string) $message) === '') {
        return array(
            'success' => false,
            'skipped' => true,
            'response' => 'القالب متوقف',
            'phone' => (string) $phone,
            'body' => '',
            'type' => $type,
        );
    }
    $phone = normalize_phone($phone);

    if ($phone === '' || (function_exists('phone_is_placeholder') && phone_is_placeholder($phone))) {
        return array(
            'success' => false,
            'skipped' => true,
            'response' => 'رقم هاتف غير صالح أو فارغ',
            'phone' => $phone,
            'body' => $message,
            'type' => $type,
        );
    }

    if (empty($wa['enabled'])) {
        return array(
            'success' => false,
            'skipped' => true,
            'response' => 'WhatsApp disabled in config',
            'phone' => $phone,
            'body' => $message,
            'type' => $type,
        );
    }

    $notifySession = $sessionId;
    if ($notifySession === null && function_exists('whatsapp_session_id')) {
        $notifySession = whatsapp_session_id();
    }
    if (function_exists('whatsapp_notifications_enabled')) {
        global $pdo;
        if (isset($pdo) && !whatsapp_notifications_enabled($pdo, $notifySession)) {
            return array(
                'success' => false,
                'skipped' => true,
                'response' => 'إشعارات واتساب متوقفة لهذه الوكالة',
                'phone' => $phone,
                'body' => $message,
                'type' => $type,
            );
        }
    }

    if ($sessionId === null) {
        $sessionId = function_exists('whatsapp_session_id') ? whatsapp_session_id() : '';
    }
    $sessionId = trim((string) $sessionId);
    if (function_exists('portal_setup_text_for_user')) {
        global $pdo;
        $brandUser = function_exists('whatsapp_session_user_id') ? whatsapp_session_user_id($sessionId) : 0;
        if ($brandUser <= 0 && function_exists('current_admin')) {
            $brandMe = current_admin();
            $brandUser = $brandMe ? (int) $brandMe['id'] : 0;
        }
        if ($brandUser > 0 && $pdo) {
            $message = portal_setup_text_for_user($pdo, $brandUser, $message);
        }
    }
    if ($sessionId === '' || $sessionId === 'default') {
        $logged = function_exists('current_admin') ? current_admin() : null;
        $loggedId = $logged ? (int) $logged['id'] : 0;
        $allowDefault = $sessionId === 'default' && $loggedId > 0
            && function_exists('is_super_admin_user') && is_super_admin_user($logged);
        if (!$allowDefault) {
            return array(
                'success' => false,
                'skipped' => true,
                'response' => 'لا توجد جلسة واتساب لهذا الوكيل',
                'phone' => $phone,
                'body' => $message,
                'type' => $type,
            );
        }
    }

    $audKind = whatsapp_type_audience($type);
    if ($audKind !== '') {
        global $pdo;
        $audUser = whatsapp_session_user_id($sessionId);
        if ($audUser <= 0 && function_exists('current_admin')) {
            $audMe = current_admin();
            $audUser = $audMe ? (int) $audMe['id'] : 0;
        }
        if ($audUser <= 0 && $pdo && function_exists('current_tenant_id')) {
            $audTid = (int) current_tenant_id();
            if ($audTid > 0) {
                try {
                    $audSt = $pdo->prepare('SELECT owner_user_id FROM tenants WHERE id = :id LIMIT 1');
                    $audSt->execute(array(':id' => $audTid));
                    $audUser = (int) $audSt->fetchColumn();
                } catch (Exception $eAud) {
                    $audUser = 0;
                }
            }
        }
        if (!$pdo || !whatsapp_audience_allows($pdo, $audUser, $audKind)) {
            return array(
                'success' => false,
                'skipped' => true,
                'response' => 'هذا الرقم غير مخصص لهذا الإشعار',
                'phone' => $phone,
                'body' => $message,
                'type' => $type,
            );
        }
    }

    $provider = isset($wa['provider']) ? $wa['provider'] : 'meta';
    if ($provider === 'local') {
        return whatsapp_send_local($wa, $phone, $message, $type, $sessionId);
    }

    return whatsapp_send_meta($wa, $phone, $message, $type);
}

function whatsapp_gateway_fetch_status($wa, $sessionId)
{
    $base = isset($wa['local_url']) ? rtrim((string) $wa['local_url'], '/') : '';
    $key = isset($wa['local_key']) ? (string) $wa['local_key'] : '';
    $sessionId = trim((string) $sessionId);
    if ($base === '' || strpos($base, 'http') !== 0 || $sessionId === '') {
        return null;
    }
    $url = $base . '/status?key=' . rawurlencode($key) . '&session=' . rawurlencode($sessionId);
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_HTTPHEADER => array(
            'X-Api-Key: ' . $key,
            'X-Wa-Session: ' . $sessionId,
            'Accept: application/json',
        ),
    ));
    $raw = curl_exec($ch);
    curl_close($ch);
    if ($raw === false || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function whatsapp_gateway_status_for_account($wa, $sessionId)
{
    $sessionId = trim((string) $sessionId);
    $blank = array(
        'success' => true,
        'ready' => false,
        'has_qr' => false,
        'phone' => '',
        'session' => '',
        'session_ok' => false,
        'status' => 'need_link',
        'registered' => false,
        'unreachable' => false,
    );
    if ($sessionId === '') {
        return $blank;
    }
    $data = whatsapp_gateway_fetch_status($wa, $sessionId);
    if (!is_array($data)) {
        $blank['status'] = 'gateway_down';
        $blank['unreachable'] = true;
        return $blank;
    }
    if (!isset($data['session']) || (string) $data['session'] !== $sessionId) {
        return $blank;
    }
    $data['session_ok'] = true;
    $data['unreachable'] = false;
    if (!isset($data['registered'])) {
        $data['registered'] = false;
    }
    if (empty($data['ready'])) {
        $data['phone'] = '';
    }
    return $data;
}

function whatsapp_send_local($wa, $phone, $message, $type, $sessionId = '')
{
    $base = isset($wa['local_url']) ? rtrim($wa['local_url'], '/') : 'http://127.0.0.1:3001';
    $key = isset($wa['local_key']) ? (string) $wa['local_key'] : 'local-secret-change-me';
    $url = $base . '/send';

    $sessionId = trim((string) $sessionId);
    if ($sessionId === '') {
        $sessionId = function_exists('whatsapp_session_id') ? whatsapp_session_id() : '';
    }
    if ($sessionId === '') {
        return array(
            'success' => false,
            'skipped' => true,
            'response' => 'لا توجد جلسة واتساب لهذا الوكيل',
            'phone' => $phone,
            'body' => $message,
            'type' => $type,
        );
    }
    $gate = whatsapp_gateway_status_for_account($wa, $sessionId);
    $fromPhone = isset($gate['phone']) ? trim((string) $gate['phone']) : '';
    $gateSessionOk = isset($gate['session']) && (string) $gate['session'] === $sessionId;
    if (empty($gate['ready']) || !$gateSessionOk) {
        // بوابة ما ردت — مو «غير مربوط»
        if (!empty($gate['unreachable'])) {
            return array(
                'success' => false,
                'skipped' => true,
                'response' => 'ما وصل لبوابة واتساب — حاول بعد لحظات',
                'phone' => $phone,
                'from_phone' => $fromPhone,
                'body' => $message,
                'type' => $type,
                'http_code' => 0,
            );
        }
        // جلسة محفوظة وتعيد الاتصال — لا تعلّقها «ينتظر الربط»
        if ($gateSessionOk && (
            !empty($gate['registered'])
            || (isset($gate['status']) && (string) $gate['status'] === 'reconnecting')
        )) {
            return array(
                'success' => false,
                'skipped' => true,
                'response' => 'واتساب يعيد الاتصال — انتظر قليلاً',
                'phone' => $phone,
                'from_phone' => $fromPhone,
                'body' => $message,
                'type' => $type,
                'http_code' => 0,
            );
        }
        return array(
            'success' => false,
            'skipped' => true,
            'response' => 'يرجى ربط واتساب',
            'phone' => $phone,
            'from_phone' => $fromPhone,
            'body' => $message,
            'type' => $type,
        );
    }
    $payload = array(
        'phone' => $phone,
        'message' => $message,
        'session' => $sessionId,
    );

    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'X-Api-Key: ' . $key,
            'X-Wa-Session: ' . $sessionId,
        ),
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 60,
    ));

    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $ok = ($raw !== false && $code >= 200 && $code < 300);
    $decoded = null;
    $noWhatsapp = false;
    if ($raw !== false) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $errText = isset($decoded['error']) ? (string) $decoded['error'] : '';
            $sentAnyway = stripos($errText, 'did not confirm') !== false;
            if (isset($decoded['success']) && !$decoded['success'] && !$sentAnyway) {
                $ok = false;
            }
            if ($sentAnyway) {
                $ok = true;
                $decoded['success'] = true;
                $decoded['acked'] = true;
                $raw = json_encode($decoded);
            }
            $echo = isset($decoded['session']) ? (string) $decoded['session'] : '';
            $msgId = (isset($decoded['result']) && is_array($decoded['result']) && !empty($decoded['result']['id']))
                ? (string) $decoded['result']['id'] : '';
            if ($ok && !$sentAnyway && ($echo !== $sessionId || $msgId === '' || empty($decoded['acked']))) {
                $ok = false;
                $decoded['success'] = false;
                $decoded['code'] = 'no_ack';
                if (empty($decoded['error'])) {
                    $decoded['error'] = 'WhatsApp did not confirm the message';
                }
                $raw = json_encode($decoded);
            }
            $errText = '';
            if (isset($decoded['error'])) {
                $errText = (string) $decoded['error'];
            }
            if (isset($decoded['code']) && $decoded['code'] === 'no_whatsapp') {
                $noWhatsapp = true;
            }
            if ($errText !== '' && (
                stripos($errText, 'not on WhatsApp') !== false
                || stripos($errText, 'no_whatsapp') !== false
            )) {
                $noWhatsapp = true;
            }
        }
        if (!$ok && !$noWhatsapp && stripos((string) $raw, 'not on WhatsApp') !== false) {
            $noWhatsapp = true;
        }
    }

    return array(
        'success' => $ok,
        'skipped' => false,
        'no_whatsapp' => $noWhatsapp,
        'http_code' => $code,
        'response' => ($raw !== false) ? $raw : $err,
        'phone' => $phone,
        'from_phone' => $fromPhone,
        'body' => $message,
        'type' => $type,
    );
}

function whatsapp_send_meta($wa, $phone, $message, $type)
{
    $token = isset($wa['token']) ? (string) $wa['token'] : '';
    $phoneId = isset($wa['phone_number_id']) ? (string) $wa['phone_number_id'] : '';
    $version = isset($wa['api_version']) ? (string) $wa['api_version'] : 'v21.0';

    if ($token === '' || $phoneId === '' || strpos($token, 'YOUR_') !== false) {
        return array(
            'success' => false,
            'skipped' => true,
            'response' => 'WhatsApp credentials missing',
            'phone' => $phone,
            'body' => $message,
            'type' => $type,
        );
    }

    $url = 'https://graph.facebook.com/' . $version . '/' . $phoneId . '/messages';

    $payload = array(
        'messaging_product' => 'whatsapp',
        'to' => $phone,
        'type' => 'text',
        'text' => array(
            'preview_url' => false,
            'body' => $message,
        ),
    );

    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => array(
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ),
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_TIMEOUT => 30,
    ));

    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $ok = ($raw !== false && $code >= 200 && $code < 300);

    return array(
        'success' => $ok,
        'skipped' => false,
        'http_code' => $code,
        'response' => ($raw !== false) ? $raw : $err,
        'phone' => $phone,
        'body' => $message,
        'type' => $type,
    );
}

/**
 * الرقم مو على واتساب (من رد البوابة / سجل الرسائل)
 */
if (!function_exists('subscriber_msg_is_no_whatsapp')) {
function subscriber_msg_is_no_whatsapp($response)
{
    $response = (string) $response;
    if ($response === '') {
        return false;
    }
    // رقم تغيّر أو اتأكد — مو علامة حظر
    if ($response === 'phone_changed_retry' || $response === 'phone_verified_ok') {
        return false;
    }
    $decoded = json_decode($response, true);
    if (is_array($decoded)) {
        if (array_key_exists('no_whatsapp', $decoded)) {
            return !empty($decoded['no_whatsapp']);
        }
        if (isset($decoded['code']) && (string) $decoded['code'] === 'no_whatsapp') {
            return true;
        }
        $err = '';
        if (isset($decoded['error'])) {
            $err .= ' ' . (string) $decoded['error'];
        }
        if (isset($decoded['message'])) {
            $err .= ' ' . (string) $decoded['message'];
        }
        return (stripos($err, 'not on WhatsApp') !== false)
            || (strpos($err, 'لا يتوفر واتساب') !== false)
            || (strpos($err, 'ماعنده واتساب') !== false)
            || (strpos($err, 'ماكو واتساب') !== false);
    }
    return (stripos($response, 'not on WhatsApp') !== false)
        || (strpos($response, 'لا يتوفر واتساب') !== false)
        || (strpos($response, 'ماعنده واتساب') !== false)
        || (strpos($response, 'ماكو واتساب') !== false);
}
}

if (!function_exists('subscriber_phone_missing')) {
function subscriber_phone_missing($phone)
{
    $phone = trim((string) $phone);
    if ($phone === '' || $phone === '-' || $phone === '—') {
        return true;
    }
    if (function_exists('phone_is_placeholder') && phone_is_placeholder($phone)) {
        return true;
    }
    return false;
}
}

if (!function_exists('phones_wa_same')) {
function phones_wa_same($a, $b)
{
    $ka = phone_wa_keys($a);
    $kb = phone_wa_keys($b);
    if (!$ka || !$kb) {
        return false;
    }
    foreach ($ka as $k) {
        if (in_array($k, $kb, true)) {
            return true;
        }
    }
    return false;
}
}

if (!function_exists('phone_wa_keys')) {
function phone_wa_keys($phone)
{
    $d = preg_replace('/\D+/', '', (string) $phone);
    if ($d === '' || $d === '964000000000') {
        return array();
    }
    $keys = array($d);
    if (function_exists('normalize_phone')) {
        $n = normalize_phone($d);
        if ($n !== '') {
            $keys[] = $n;
        }
    }
    if (strlen($d) >= 10) {
        $tail = substr($d, -10);
        $keys[] = $tail;
        $keys[] = '964' . $tail;
        if (strpos($tail, '7') === 0) {
            $keys[] = '0' . $tail;
        }
    }
    if (strpos($d, '964') === 0 && strlen($d) >= 12) {
        $rest = substr($d, 3);
        $keys[] = $rest;
        $keys[] = '0' . $rest;
    }
    return array_values(array_unique($keys));
}
}

if (!function_exists('phones_known_on_whatsapp')) {
function phones_known_on_whatsapp($pdo = null, $addPhones = null)
{
    static $set = null;
    if ($set === null) {
        $set = array();
        if (!$pdo && isset($GLOBALS['pdo'])) {
            $pdo = $GLOBALS['pdo'];
        }
        if ($pdo) {
            try {
                $rows = $pdo->query(
                    "SELECT DISTINCT phone FROM message_logs
                     WHERE success = 1 AND phone IS NOT NULL AND phone <> ''"
                )->fetchAll(PDO::FETCH_COLUMN);
                foreach ($rows as $p) {
                    foreach (phone_wa_keys($p) as $k) {
                        $set[$k] = true;
                    }
                }
            } catch (Exception $e) {
            }
            try {
                $rows2 = $pdo->query(
                    "SELECT DISTINCT s.phone FROM subscribers s
                     INNER JOIN message_logs m ON m.subscriber_id = s.id AND m.success = 1
                     WHERE s.phone IS NOT NULL AND s.phone <> ''"
                )->fetchAll(PDO::FETCH_COLUMN);
                foreach ($rows2 as $p) {
                    foreach (phone_wa_keys($p) as $k) {
                        $set[$k] = true;
                    }
                }
            } catch (Exception $e2) {
            }
            try {
                $rows3 = $pdo->query(
                    "SELECT DISTINCT c.phone FROM sas_users_cache c
                     INNER JOIN subscribers s ON s.id = c.local_subscriber_id
                     INNER JOIN message_logs m ON m.subscriber_id = s.id AND m.success = 1
                     WHERE c.phone IS NOT NULL AND c.phone <> ''"
                )->fetchAll(PDO::FETCH_COLUMN);
                foreach ($rows3 as $p) {
                    foreach (phone_wa_keys($p) as $k) {
                        $set[$k] = true;
                    }
                }
            } catch (Exception $e3) {
            }
        }
    }
    if ($addPhones) {
        if (!is_array($addPhones)) {
            $addPhones = array($addPhones);
        }
        foreach ($addPhones as $p) {
            foreach (phone_wa_keys($p) as $k) {
                $set[$k] = true;
            }
        }
    }
    return $set;
}
}

if (!function_exists('phones_known_register_from_rows')) {
function phones_known_register_from_rows($rows, $pdo = null)
{
    if (!$rows || !is_array($rows)) {
        return;
    }
    $add = array();
    foreach ($rows as $row) {
        if (!is_array($row) || empty($row['last_msg_ok'])) {
            continue;
        }
        if (!empty($row['local_phone'])) {
            $add[] = $row['local_phone'];
        }
        if (!empty($row['phone'])) {
            $add[] = $row['phone'];
        }
        if (!empty($row['last_msg_phone'])) {
            $add[] = $row['last_msg_phone'];
        }
    }
    if ($add) {
        phones_known_on_whatsapp($pdo, $add);
    }
}
}

if (!function_exists('subscriber_no_whatsapp_for_current')) {
/**
 * آخر فشل "ماكو واتساب" يخص الرقم الحالي فقط.
 * إذا تغيّر رقم المشترك، الفشل القديم ما ينعرض كماكو واتساب.
 */
function subscriber_no_whatsapp_for_current($response, $logPhone, $currentPhones, $everOk = false)
{
    if (!subscriber_msg_is_no_whatsapp($response)) {
        return false;
    }
    if (!is_array($currentPhones)) {
        $currentPhones = array($currentPhones);
    }
    $shown = '';
    foreach ($currentPhones as $p) {
        if ((string) $p !== '') {
            $shown = (string) $p;
            break;
        }
    }
    $logPhone = (string) $logPhone;
    if ($logPhone !== '' && $shown !== '' && !phones_wa_same($logPhone, $shown)) {
        return false;
    }
    if (function_exists('subscriber_should_hide_no_whatsapp')
        && subscriber_should_hide_no_whatsapp($currentPhones, $everOk)) {
        return false;
    }
    return true;
}
}

if (!function_exists('wa_miss_html')) {
function wa_miss_html($noWa)
{
    if (!$noWa) {
        return '';
    }
    return '<span class="wa-miss" title="تحذير: الرقم موجود بس مو على واتساب">⊘</span>';
}
}

if (!function_exists('subscriber_row_is_no_whatsapp')) {
function subscriber_row_is_no_whatsapp($row)
{
    if (!is_array($row)) {
        return false;
    }
    $hasMsg = isset($row['last_msg_at']) && $row['last_msg_at'] !== null && $row['last_msg_at'] !== '';
    if (!$hasMsg || !empty($row['last_msg_ok'])) {
        return false;
    }
    $shown = '';
    if (isset($row['phone']) && $row['phone'] !== null && (string) $row['phone'] !== '') {
        $shown = (string) $row['phone'];
    } elseif (isset($row['local_phone']) && $row['local_phone'] !== null && (string) $row['local_phone'] !== '') {
        $shown = (string) $row['local_phone'];
    }
    return subscriber_no_whatsapp_for_current(
        isset($row['last_msg_response']) ? $row['last_msg_response'] : '',
        isset($row['last_msg_phone']) ? $row['last_msg_phone'] : '',
        $shown,
        false
    );
}
}

if (!function_exists('subscriber_whatsapp_phone')) {
function subscriber_whatsapp_phone($pdo, $subscriberId, $fallback = '')
{
    $subscriberId = (int) $subscriberId;
    $candidates = array();
    $live = '';
    $cachePhones = array();
    if ($subscriberId > 0 && $pdo) {
        try {
            $stU = $pdo->prepare('SELECT sas_username, phone FROM subscribers WHERE id = :id LIMIT 1');
            $stU->execute(array(':id' => $subscriberId));
            $loc = $stU->fetch();
            if ($loc) {
                $live = isset($loc['phone']) ? (string) $loc['phone'] : '';
                $u = isset($loc['sas_username']) ? trim((string) $loc['sas_username']) : '';
                if ($u !== '') {
                    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
                    $sqlC = 'SELECT phone FROM sas_users_cache WHERE username = :u AND phone IS NOT NULL AND phone <> \'\'';
                    $parC = array(':u' => $u);
                    if ($tid > 0) {
                        $sqlC .= ' AND tenant_id = :t';
                        $parC[':t'] = $tid;
                    }
                    $sqlC .= ' LIMIT 1';
                    $stC = $pdo->prepare($sqlC);
                    $stC->execute($parC);
                    $cp = $stC->fetchColumn();
                    if ($cp !== false && (string) $cp !== '') {
                        $cachePhones[] = (string) $cp;
                    }
                }
            }
        } catch (Exception $e2) {
        }
    }
    if ($live !== '') {
        $candidates[] = $live;
    }
    if ((string) $fallback !== '') {
        $candidates[] = (string) $fallback;
    }
    foreach ($cachePhones as $cachePhone) {
        $candidates[] = $cachePhone;
    }
    if (function_exists('phone_first_valid')) {
        return phone_first_valid($candidates);
    }
    foreach ($candidates as $p) {
        $p = trim((string) $p);
        if ($p !== '' && $p !== '964000000000') {
            return $p;
        }
    }
    return '';
}
}

if (!function_exists('subscriber_should_hide_no_whatsapp')) {
function subscriber_should_hide_no_whatsapp($phones, $everOk = false)
{
    if ($everOk) {
        return true;
    }
    if (!is_array($phones)) {
        $phones = array($phones);
    }
    $known = phones_known_on_whatsapp();
    foreach ($phones as $phone) {
        foreach (phone_wa_keys($phone) as $k) {
            if (!empty($known[$k])) {
                return true;
            }
        }
    }
    return false;
}
}

if (!function_exists('wa_known_no_whatsapp')) {
/**
 * هذا الرقم انفحص وطلع مو على واتساب، وما تغيّر بعده.
 * التذكير التلقائي يقف هنا وما يكرر الرسالة.
 */
function wa_known_no_whatsapp($pdo, $subscriberId, $phone)
{
    if (!$pdo) {
        return false;
    }
    $subscriberId = (int) $subscriberId;
    $phone = function_exists('normalize_phone') ? normalize_phone($phone) : preg_replace('/\D+/', '', (string) $phone);
    if ($subscriberId <= 0 && $phone === '') {
        return false;
    }
    try {
        if ($subscriberId > 0) {
            $st = $pdo->prepare(
                "SELECT phone, success, response_json, fail_reason
                 FROM message_logs
                 WHERE subscriber_id = :sid
                   AND created_at >= DATE_SUB(NOW(), INTERVAL 120 DAY)
                 ORDER BY id DESC
                 LIMIT 15"
            );
            $st->execute(array(':sid' => $subscriberId));
        } else {
            $st = $pdo->prepare(
                "SELECT phone, success, response_json, fail_reason
                 FROM message_logs
                 WHERE phone = :ph
                   AND created_at >= DATE_SUB(NOW(), INTERVAL 120 DAY)
                 ORDER BY id DESC
                 LIMIT 15"
            );
            $st->execute(array(':ph' => $phone));
        }
        $rows = $st->fetchAll();
    } catch (Exception $e) {
        return false;
    }
    if (!$rows) {
        return false;
    }
    foreach ($rows as $row) {
        $logPhone = isset($row['phone']) ? (string) $row['phone'] : '';
        if ($phone !== '' && $logPhone !== '' && function_exists('phones_wa_same') && !phones_wa_same($logPhone, $phone)) {
            continue;
        }
        $resp = isset($row['response_json']) ? (string) $row['response_json'] : '';
        if ($resp === 'phone_changed_retry' || $resp === 'phone_verified_ok') {
            continue;
        }
        if (!empty($row['success'])) {
            return false;
        }
        $reason = isset($row['fail_reason']) ? (string) $row['fail_reason'] : '';
        if ($reason === 'no_whatsapp' || $reason === 'not_on_whatsapp') {
            return true;
        }
        if (function_exists('subscriber_msg_is_no_whatsapp') && subscriber_msg_is_no_whatsapp($resp)) {
            return true;
        }
    }
    return false;
}
}

if (!function_exists('msg_table_status_html')) {
function msg_table_status_html($hasMsg, $msgOk, $noWa, $rowId, $logId, $lang = 'ar', $noPhone = false)
{
    $retryTitle = ($lang === 'en') ? 'Retry send' : 'إعادة المحاولة';
    $noWaLabel = ($lang === 'en') ? 'No WhatsApp' : 'ماعنده واتساب';
    $noWaTitle = ($lang === 'en') ? 'Warning: this number is not on WhatsApp' : 'تحذير: الرقم موجود بس مو على واتساب';
    $noPhoneLabel = ($lang === 'en') ? 'No number' : 'ماعنده رقم';
    $noPhoneTitle = ($lang === 'en') ? 'Warning: this subscriber has no phone number' : 'تحذير: المشترك ما عنده رقم';
    $failTitle = ($lang === 'en') ? 'Warning: send failed' : 'تحذير: فشل الإرسال';
    $retryBtn = '';
    if ((int) $logId > 0 && $hasMsg && !$msgOk && !$noPhone && !$noWa) {
        $retryBtn = '<button type="button" class="msg-retry-btn" data-retry="1" data-id="'
            . e((string) $rowId) . '" data-log-id="' . (int) $logId . '" title="' . e($retryTitle)
            . '" aria-label="' . e($retryTitle) . '">'
            . '<svg viewBox="0 0 16 16" width="12" height="12" aria-hidden="true">'
            . '<path fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round" d="M13.15 3.45A6 6 0 1 0 14 8"/>'
            . '<path fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round" d="M13.2 1.55v3.15h-3.15"/>'
            . '</svg></button>';
    }
    $html = '<span class="msg-status-row">';
    if ($noPhone) {
        $html .= '<span class="msg-nowa msg-nophone" title="' . e($noPhoneTitle) . '">' . e($noPhoneLabel) . '</span>';
    } elseif ($noWa) {
        $html .= '<span class="msg-nowa" title="' . e($noWaTitle) . '">' . e($noWaLabel) . '</span>';
    } else {
        $html .= $retryBtn;
        if (!$hasMsg) {
            $html .= '<span class="dot-msg off" title="' . e($lang === 'en' ? 'No message sent' : 'لم تُرسل رسالة') . '"></span>';
        } elseif ($msgOk) {
            $html .= '<span class="dot-msg ok" title="' . e($lang === 'en' ? 'Sent' : 'أُرسلت') . '"></span>';
        } else {
            $html .= '<span class="dot-msg fail" title="' . e($failTitle) . '"></span>';
        }
    }
    $html .= '</span>';
    return $html;
}
}

function whatsapp_fail_user_message($result, $fallback = 'فشل إرسال واتساب')
{
    if (!empty($result['success'])) {
        return '';
    }
    if (!empty($result['no_whatsapp'])) {
        return 'لا يتوفر واتساب لدى المشترك';
    }
    $resp = isset($result['response']) ? (string) $result['response'] : '';
    if ($resp !== '' && function_exists('subscriber_msg_is_no_whatsapp') && subscriber_msg_is_no_whatsapp($resp)) {
        return 'لا يتوفر واتساب لدى المشترك';
    }
    if ($resp === 'phone_changed_retry' || $resp === 'phone_verified_ok') {
        return '';
    }
    $err = '';
    $decoded = json_decode($resp, true);
    if (is_array($decoded) && isset($decoded['error']) && (string) $decoded['error'] !== '') {
        $err = (string) $decoded['error'];
    } elseif ($resp !== '') {
        $err = $resp;
    }
    if (!empty($result['skipped'])) {
        if ($err !== '') {
            if (strpos($err, 'رقم هاتف') !== false || stripos($err, 'invalid phone') !== false || stripos($err, 'bad_phone') !== false) {
                return 'ماكو رقم هاتف صالح للمشترك';
            }
            if (strpos($err, 'متوقفة') !== false || stripos($err, 'disabled') !== false) {
                return 'إشعارات واتساب متوقفة لهذه الوكالة';
            }
            if (strpos($err, 'يرجى ربط') !== false || strpos($err, 'لا توجد جلسة') !== false) {
                return 'يرجى ربط واتساب';
            }
            return $err;
        }
        return 'واتساب غير مفعّل بالإعدادات';
    }

    $http = isset($result['http_code']) ? (int) $result['http_code'] : 0;
    if ($http === 0 && ($err === '' || stripos($err, 'timed out') !== false || stripos($err, 'timeout') !== false || stripos($err, 'Failed to connect') !== false)) {
        if (stripos($err, 'timed out') !== false || stripos($err, 'timeout') !== false) {
            return 'واتساب متصل لكن الإرسال تأخر — أعد المحاولة';
        }
        return 'السيرفر ما وصل لبوابة واتساب — تأكد أن الجهاز شغّال';
    }
    if ($err !== '') {
        if (stripos($err, 'did not confirm') !== false || stripos($err, 'no_ack') !== false || stripos($err, 'Could not verify') !== false) {
            return 'واتساب ما أكد الإرسال — الرسالة ما وصلت للتلفون';
        }
        if (stripos($err, 'rejected the message') !== false || stripos($err, 'send_rejected') !== false) {
            return 'واتساب رفض الرسالة';
        }
        if (stripos($err, 'not ready') !== false || stripos($err, 'Scan QR') !== false) {
            return 'فشلت إعادة الإرسال — تأكد أن واتساب متصل';
        }
        if (stripos($err, 'circular') !== false || stripos($err, 'Converting circular') !== false) {
            return 'الرسالة انرسلت لكن رد البوابة فشل — حدّث ملف البوابة وأعد تشغيلها';
        }
        if (stripos($err, 'timeout') !== false || stripos($err, 'timed out') !== false) {
            return 'واتساب متصل لكن الإرسال تأخر — أعد المحاولة';
        }
        if (stripos($err, 'Connection Closed') !== false || stripos($err, 'Connection Terminated') !== false) {
            return 'انقطع اتصال واتساب أثناء الإرسال — أعد تشغيل البوابة ثم أعد المحاولة';
        }
        if (stripos($err, 'Forbidden') !== false) {
            return 'مفتاح البوابة غير مطابق';
        }
        $short = trim(preg_replace('/\s+/', ' ', $err));
        if (function_exists('mb_substr')) {
            if (mb_strlen($short, 'UTF-8') > 140) {
                $short = mb_substr($short, 0, 137, 'UTF-8') . '...';
            }
        } elseif (strlen($short) > 140) {
            $short = substr($short, 0, 137) . '...';
        }
        return 'فشل الإرسال: ' . $short;
    }
    return $fallback;
}

function ensure_message_log_extra($pdo)
{
    static $done = false;
    if ($done || !$pdo) {
        return;
    }
    $done = true;
    $cols = array(
        'from_phone' => 'VARCHAR(40) NULL DEFAULT NULL',
        'attempt' => 'TINYINT UNSIGNED NOT NULL DEFAULT 1',
        'next_retry_at' => 'DATETIME NULL DEFAULT NULL',
        'fail_reason' => 'VARCHAR(255) NULL DEFAULT NULL',
        'queued_at' => 'DATETIME NULL DEFAULT NULL',
        'retry_hold' => 'VARCHAR(16) NULL DEFAULT NULL',
        'tenant_id' => 'INT UNSIGNED NULL DEFAULT NULL',
    );
    foreach ($cols as $name => $def) {
        try {
            $c = $pdo->query('SHOW COLUMNS FROM message_logs LIKE ' . $pdo->quote($name))->fetch();
            if (!$c) {
                $pdo->exec('ALTER TABLE message_logs ADD COLUMN ' . $name . ' ' . $def);
            }
        } catch (Exception $e) {
        }
    }
    try {
        $idx = $pdo->query("SHOW INDEX FROM message_logs WHERE Key_name = 'idx_msg_retry'")->fetch();
        if (!$idx) {
            $pdo->exec('ALTER TABLE message_logs ADD INDEX idx_msg_retry (success, next_retry_at)');
        }
    } catch (Exception $e) {
    }
    // يسرّع كشف التكرار (JOIN على subscriber_id + success) بدون تغيير السلوك
    try {
        $idx2 = $pdo->query("SHOW INDEX FROM message_logs WHERE Key_name = 'idx_msg_sub_succ'")->fetch();
        if (!$idx2) {
            $pdo->exec('ALTER TABLE message_logs ADD INDEX idx_msg_sub_succ (subscriber_id, success, id)');
        }
    } catch (Exception $e) {
    }
    try {
        $idx3 = $pdo->query("SHOW INDEX FROM message_logs WHERE Key_name = 'idx_msg_fail_created'")->fetch();
        if (!$idx3) {
            $pdo->exec('ALTER TABLE message_logs ADD INDEX idx_msg_fail_created (success, created_at, retry_hold)');
        }
    } catch (Exception $e) {
    }
    message_log_backfill_tenant($pdo);
}

function message_log_backfill_tenant($pdo)
{
    if (!$pdo) {
        return;
    }
    $dir = dirname(__DIR__) . '/storage/cache';
    $mark = $dir . '/msg_tenant_backfill.txt';
    if (is_file($mark)) {
        return;
    }
    try {
        $pdo->exec(
            'UPDATE message_logs m
             INNER JOIN subscribers s ON s.id = m.subscriber_id
             SET m.tenant_id = s.tenant_id
             WHERE m.tenant_id IS NULL AND s.tenant_id IS NOT NULL AND s.tenant_id > 0'
        );
    } catch (Exception $e) {
    }
    $map = array();
    try {
        $rows = $pdo->query(
            'SELECT phone, tenant_id FROM admin_users
             WHERE phone IS NOT NULL AND phone <> "" AND tenant_id > 0'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $ar) {
            $pk = preg_replace('/\D+/', '', (string) $ar['phone']);
            if (strlen($pk) >= 10) {
                $pk = substr($pk, -10);
            }
            if ($pk === '') {
                continue;
            }
            $t = (int) $ar['tenant_id'];
            if (!isset($map[$pk])) {
                $map[$pk] = $t;
            } elseif ((int) $map[$pk] !== $t) {
                $map[$pk] = -1;
            }
        }
        if ($map) {
            $pend = $pdo->query(
                'SELECT id, phone FROM message_logs
                 WHERE tenant_id IS NULL AND (subscriber_id IS NULL OR subscriber_id = 0)
                   AND phone IS NOT NULL AND phone <> ""'
            );
            $upd = $pdo->prepare('UPDATE message_logs SET tenant_id = :t WHERE id = :id AND tenant_id IS NULL');
            if ($pend) {
                foreach ($pend->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $pk = preg_replace('/\D+/', '', (string) $row['phone']);
                    if (strlen($pk) >= 10) {
                        $pk = substr($pk, -10);
                    }
                    if ($pk === '' || !isset($map[$pk]) || (int) $map[$pk] <= 0) {
                        continue;
                    }
                    $upd->execute(array(':t' => (int) $map[$pk], ':id' => (int) $row['id']));
                }
            }
        }
    } catch (Exception $e) {
    }
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    @file_put_contents($mark, '1');
}

function message_log_tenant_sql($mAlias, $sAlias)
{
    $m = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $mAlias);
    $s = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $sAlias);
    if ($m === '') {
        $m = 'm';
    }
    if ($s === '') {
        $s = 's';
    }
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
    if ($tid <= 0) {
        return ' AND 1=0';
    }
    return ' AND (' . $m . '.tenant_id = ' . $tid
        . ' OR (' . $m . '.tenant_id IS NULL AND ' . $s . '.tenant_id = ' . $tid . '))';
}

function message_log_fail_text($row)
{
    if (is_array($row) && !empty($row['fail_reason'])) {
        return trim((string) $row['fail_reason']);
    }
    $resp = (is_array($row) && isset($row['response_json'])) ? (string) $row['response_json'] : '';
    if ($resp === '') {
        return '';
    }
    return whatsapp_fail_user_message(array(
        'success' => false,
        'response' => $resp,
    ));
}

function message_log_hold_kind($result)
{
    if (!is_array($result) || !empty($result['success']) || !empty($result['no_whatsapp'])) {
        return '';
    }
    $resp = isset($result['response']) ? (string) $result['response'] : '';
    $low = strtolower($resp);
    $phone = isset($result['phone']) ? trim((string) $result['phone']) : '';
    if ($phone === '' || strpos($resp, 'رقم هاتف') !== false || strpos($low, 'invalid phone') !== false || strpos($low, 'bad_phone') !== false) {
        return 'no_phone';
    }
    if (strpos($resp, 'متوقفة') !== false || strpos($low, 'disabled') !== false) {
        return 'wait_on';
    }
    // فقط حالات الربط الحقيقية — مو كل skipped (قالب متوقف / جمهور / إلخ)
    if (strpos($resp, 'يرجى ربط') !== false
        || strpos($resp, 'لا توجد جلسة واتساب') !== false
        || strpos($low, 'not ready') !== false
        || strpos($low, 'scan qr') !== false) {
        return 'wait_link';
    }
    $http = isset($result['http_code']) ? (int) $result['http_code'] : -1;
    if ($http === 0
        || strpos($resp, 'يعيد الاتصال') !== false
        || strpos($low, 'reconnecting') !== false
        || strpos($low, 'timed out') !== false
        || strpos($low, 'timeout') !== false
        || strpos($low, 'failed to connect') !== false
        || strpos($low, 'connection closed') !== false
        || strpos($low, 'connection terminated') !== false
        || strpos($resp, 'ما وصل') !== false
        || strpos($resp, 'انقطع') !== false) {
        return 'wait_net';
    }
    return '';
}

function message_log_hold_from_stored($reason, $response)
{
    $blob = trim((string) $reason);
    $decoded = json_decode((string) $response, true);
    if (is_array($decoded)) {
        if (!empty($decoded['no_whatsapp'])) {
            return '';
        }
        if (isset($decoded['response'])) {
            $blob .= "\n" . (string) $decoded['response'];
        }
        if (isset($decoded['error'])) {
            $blob .= "\n" . (string) $decoded['error'];
        }
    }
    $blob = trim($blob);
    if ($blob === '') {
        return '';
    }
    $low = strtolower($blob);
    if (strpos($blob, 'لا يتوفر واتساب') !== false || strpos($low, 'not on whatsapp') !== false || strpos($low, 'no_whatsapp') !== false) {
        return '';
    }
    if (strpos($blob, 'رقم هاتف') !== false || strpos($blob, 'غير صالح أو فارغ') !== false || strpos($low, 'invalid phone') !== false) {
        return 'no_phone';
    }
    if (strpos($blob, 'يرجى ربط') !== false || strpos($blob, 'لا توجد جلسة واتساب') !== false
        || strpos($low, 'not ready') !== false || strpos($low, 'scan qr') !== false) {
        return 'wait_link';
    }
    if (strpos($blob, 'متوقفة') !== false || strpos($blob, 'غير مفعّل') !== false || strpos($blob, 'غير مفعل') !== false || strpos($low, 'disabled in config') !== false) {
        return 'wait_on';
    }
    if (strpos($blob, 'يعيد الاتصال') !== false || strpos($low, 'reconnecting') !== false
        || strpos($low, 'timed out') !== false || strpos($low, 'timeout') !== false || strpos($low, 'failed to connect') !== false
        || strpos($blob, 'ما وصل لبوابة') !== false || strpos($blob, 'انقطع اتصال') !== false
        || strpos($low, 'connection closed') !== false || strpos($low, 'connection terminated') !== false
        || strpos($blob, 'تأكد أن واتساب متصل') !== false) {
        return 'wait_net';
    }
    return '';
}

function message_log_schedule_retry($result, $attempt)
{
    $attempt = (int) $attempt;
    $type = isset($result['type']) ? (string) $result['type'] : '';
    if ($type === 'expiry_auto' || strpos($type, 'expiry_auto') === 0) {
        return null;
    }
    if (!empty($result['success']) || $attempt >= 3) {
        return null;
    }
    if (message_log_hold_kind($result) !== '') {
        return null;
    }
    if (!empty($result['no_whatsapp']) || !empty($result['skipped'])) {
        return null;
    }
    return date('Y-m-d H:i:s', time() + 300);
}

function log_message($pdo, $subscriberId, $result)
{
    ensure_message_log_extra($pdo);
    $ok = !empty($result['success']);
    $attempt = isset($result['attempt']) ? (int) $result['attempt'] : 1;
    if ($attempt < 1) {
        $attempt = 1;
    }
    if ($attempt > 3) {
        $attempt = 3;
    }
    $reason = $ok ? '' : whatsapp_fail_user_message($result);
    if (function_exists('mb_substr') && mb_strlen($reason, 'UTF-8') > 250) {
        $reason = mb_substr($reason, 0, 247, 'UTF-8') . '...';
    } elseif (strlen($reason) > 250) {
        $reason = substr($reason, 0, 247) . '...';
    }
    $hold = $ok ? '' : message_log_hold_kind($result);
    $next = message_log_schedule_retry($result, $attempt);
    if ($hold !== '') {
        $next = null;
    }
    $nextSql = ($next === null || $next === '') ? 'NULL' : $pdo->quote($next);
    $holdSql = ($hold === '') ? 'NULL' : $pdo->quote($hold);
    $logTid = 0;
    if (isset($result['tenant_id']) && (int) $result['tenant_id'] > 0) {
        $logTid = (int) $result['tenant_id'];
    } elseif (function_exists('current_tenant_id')) {
        $logTid = (int) current_tenant_id();
    }
    $stmt = $pdo->prepare(
        'INSERT INTO message_logs
            (subscriber_id, phone, message_type, body, success, response_json, from_phone, attempt, next_retry_at, fail_reason, retry_hold, tenant_id)
         VALUES
            (:subscriber_id, :phone, :message_type, :body, :success, :response_json, :from_phone, :attempt, ' . $nextSql . ', :fail_reason, ' . $holdSql . ', :tenant_id)'
    );
    $stmt->execute(array(
        ':subscriber_id' => $subscriberId,
        ':tenant_id' => $logTid > 0 ? $logTid : null,
        ':phone' => isset($result['phone']) ? $result['phone'] : '',
        ':message_type' => isset($result['type']) ? $result['type'] : 'text',
        ':body' => isset($result['body']) ? $result['body'] : '',
        ':success' => $ok ? 1 : 0,
        ':response_json' => isset($result['response']) && is_string($result['response'])
            ? $result['response']
            : json_encode($result),
        ':from_phone' => isset($result['from_phone']) ? (string) $result['from_phone'] : '',
        ':attempt' => $attempt,
        ':fail_reason' => $reason,
    ));
}

function message_log_apply_result($pdo, $logId, $result, $attempt, $schedule = true)
{
    ensure_message_log_extra($pdo);
    $logId = (int) $logId;
    $ok = !empty($result['success']);
    $attempt = (int) $attempt;
    if ($attempt < 1) {
        $attempt = 1;
    }
    if ($attempt > 3) {
        $attempt = 3;
    }
    $reason = $ok ? '' : whatsapp_fail_user_message($result);
    if (function_exists('mb_substr') && mb_strlen($reason, 'UTF-8') > 250) {
        $reason = mb_substr($reason, 0, 247, 'UTF-8') . '...';
    } elseif (strlen($reason) > 250) {
        $reason = substr($reason, 0, 247) . '...';
    }
    $hold = $ok ? '' : message_log_hold_kind($result);
    $next = $schedule ? message_log_schedule_retry($result, $attempt) : null;
    if ($hold !== '') {
        $next = null;
    }
    $nextSql = ($next === null || $next === '') ? 'NULL' : $pdo->quote($next);
    $holdSql = ($hold === '') ? 'NULL' : $pdo->quote($hold);
    $stmt = $pdo->prepare(
        'UPDATE message_logs
         SET success = :success, response_json = :response_json, phone = :phone,
             from_phone = :from_phone, attempt = :attempt, next_retry_at = ' . $nextSql . ', fail_reason = :fail_reason,
             retry_hold = ' . $holdSql . ', queued_at = NULL
         WHERE id = :id'
    );
    $stmt->execute(array(
        ':success' => $ok ? 1 : 0,
        ':response_json' => isset($result['response']) && is_string($result['response'])
            ? $result['response']
            : json_encode($result),
        ':phone' => isset($result['phone']) ? $result['phone'] : '',
        ':from_phone' => isset($result['from_phone']) ? (string) $result['from_phone'] : '',
        ':attempt' => $attempt,
        ':fail_reason' => $reason,
        ':id' => $logId,
    ));
}

/** تعليم أن تذكير قرب الانتهاء أُرسل لهذا التاريخ */
function mark_expiry_notice_sent($pdo, $subscriberId, $endDate)
{
    $subscriberId = (int) $subscriberId;
    $endDate = date('Y-m-d', strtotime((string) $endDate));
    if ($subscriberId <= 0 || !$endDate || strtotime($endDate) === false) {
        return;
    }
    if (function_exists('ensure_sas_expiry_remind_column')) {
        ensure_sas_expiry_remind_column($pdo);
    }
    try {
        $pdo->prepare(
            'UPDATE sas_users_cache SET expiry_remind_for_expire = :e
             WHERE local_subscriber_id = :id'
        )->execute(array(':e' => $endDate, ':id' => $subscriberId));
    } catch (Exception $e) {
    }
    try {
        $st = $pdo->prepare('SELECT sas_username FROM subscribers WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $subscriberId));
        $u = trim((string) $st->fetchColumn());
        if ($u !== '') {
            $pdo->prepare(
                'UPDATE sas_users_cache SET expiry_remind_for_expire = :e WHERE username = :u'
            )->execute(array(':e' => $endDate, ':u' => $u));
        }
    } catch (Exception $e) {
    }
}

/**
 * خريطة: subscriber_id => true إذا سبق إرسال إشعار قرب انتهاء لنفس تاريخ النهاية.
 * $rows عناصر فيها subscriber_id و end_date
 */
function subscribers_expiry_notice_map($pdo, $rows)
{
    $map = array();
    if (!$rows || !is_array($rows)) {
        return $map;
    }
    $byEnd = array();
    foreach ($rows as $row) {
        $sid = isset($row['subscriber_id']) ? (int) $row['subscriber_id'] : (isset($row['id']) ? (int) $row['id'] : 0);
        $end = isset($row['end_date']) ? date('Y-m-d', strtotime((string) $row['end_date'])) : '';
        if ($sid <= 0 || $end === '' || strtotime($end) === false) {
            continue;
        }
        if (!isset($byEnd[$end])) {
            $byEnd[$end] = array();
        }
        $byEnd[$end][$sid] = true;
    }
    if (!$byEnd) {
        return $map;
    }
    if (function_exists('ensure_sas_expiry_remind_column')) {
        try {
            ensure_sas_expiry_remind_column($pdo);
        } catch (Exception $e) {
        }
    }
    foreach ($byEnd as $end => $idsMap) {
        $ids = array_map('intval', array_keys($idsMap));
        if (!$ids) {
            continue;
        }
        $in = implode(',', $ids);
        try {
            $q = $pdo->query(
                "SELECT local_subscriber_id AS sid FROM sas_users_cache
                 WHERE local_subscriber_id IN ($in) AND expiry_remind_for_expire = " . $pdo->quote($end)
            );
            if ($q) {
                while ($r = $q->fetch()) {
                    $map[(int) $r['sid']] = true;
                }
            }
        } catch (Exception $e) {
        }
        try {
            $q2 = $pdo->query(
                "SELECT s.id AS sid FROM subscribers s
                 INNER JOIN sas_users_cache c ON c.username = s.sas_username
                 WHERE s.id IN ($in) AND c.expiry_remind_for_expire = " . $pdo->quote($end)
            );
            if ($q2) {
                while ($r = $q2->fetch()) {
                    $map[(int) $r['sid']] = true;
                }
            }
        } catch (Exception $e) {
        }
        // سجل رسائل ناجحة قرب الانتهاء تتضمن تاريخ النهاية
        try {
            $like = '%' . $end . '%';
            $st = $pdo->prepare(
                "SELECT DISTINCT subscriber_id FROM message_logs
                 WHERE success = 1
                   AND subscriber_id IN ($in)
                   AND message_type IN ('expiry_auto','bulk_filter','days_left','remind_days')
                   AND body LIKE :like"
            );
            $st->execute(array(':like' => $like));
            while ($sid = $st->fetchColumn()) {
                $map[(int) $sid] = true;
            }
        } catch (Exception $e) {
        }
    }
    return $map;
}

function delete_failed_message_log($pdo, $logId)
{
    $logId = (int) $logId;
    if ($logId <= 0) {
        return array(false, 'معرّف غير صالح');
    }
    try {
        $st = $pdo->prepare('SELECT id, subscriber_id, tenant_id FROM message_logs WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $logId));
        $row = $st->fetch();
        if (!$row) {
            return array(false, 'الرسالة غير موجودة');
        }
        $sid = isset($row['subscriber_id']) ? (int) $row['subscriber_id'] : 0;
        $rowTid = isset($row['tenant_id']) ? (int) $row['tenant_id'] : 0;
        $myTid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
        if ($rowTid > 0 && $myTid > 0 && $rowTid !== $myTid) {
            return array(false, 'ما عندك صلاحية لهذه الرسالة');
        }
        if ($sid <= 0 && $rowTid <= 0) {
            return array(false, 'ما عندك صلاحية لهذه الرسالة');
        }
        if ($sid > 0 && function_exists('user_can_access_subscriber') && !user_can_access_subscriber($pdo, $sid)) {
            return array(false, 'ما عندك صلاحية لهذه الرسالة');
        }
        $pdo->prepare('DELETE FROM message_logs WHERE id = :id')
            ->execute(array(':id' => $logId));
        return array(true, 'تم الحذف');
    } catch (Exception $e) {
        return array(false, 'فشل الحذف');
    }
}

/**
 * فشل انحل لاحقاً: إرسال ناجح بعده لنفس المشترك (نفس النص أو نفس نوع الرسالة).
 * يرجع: [log_id => true, ...]
 */
function message_logs_resolved_map($pdo, $logRows)
{
    $map = array();
    $failIds = array();
    foreach ($logRows as $row) {
        if (empty($row['success']) && !empty($row['id']) && !empty($row['subscriber_id'])) {
            $failIds[] = (int) $row['id'];
        }
    }
    if (!$failIds) {
        return $map;
    }
    $failIds = array_values(array_unique($failIds));
    $in = implode(',', array_map('intval', $failIds));
    $sql = "SELECT m1.id
            FROM message_logs m1
            WHERE m1.id IN ($in)
              AND m1.success = 0
              AND EXISTS (
                  SELECT 1 FROM message_logs m2
                  WHERE m2.subscriber_id = m1.subscriber_id
                    AND m2.success = 1
                    AND m2.id > m1.id
                    AND (
                        m2.body = m1.body
                        OR REPLACE(m2.message_type, '_retry', '') = REPLACE(m1.message_type, '_retry', '')
                    )
              )";
    try {
        foreach ($pdo->query($sql)->fetchAll() as $r) {
            $map[(int) $r['id']] = true;
        }
    } catch (Exception $e) {
        // لا تكسر صفحة السجل
    }
    return $map;
}

/**
 * إعادة محاولة إرسال رسالة فاشلة من السجل
 * يرجع array($ok, $message)
 */
function whatsapp_session_for_tenant($pdo, $tenantId)
{
    $tenantId = (int) $tenantId;
    if ($tenantId <= 0 || !$pdo) {
        return '';
    }
    try {
        $st = $pdo->prepare(
            'SELECT id FROM admin_users
             WHERE tenant_id = :t AND role = "admin" AND is_active = 1
             ORDER BY id ASC LIMIT 1'
        );
        $st->execute(array(':t' => $tenantId));
        $oid = (int) $st->fetchColumn();
    } catch (Exception $e) {
        return '';
    }
    if ($oid <= 0) {
        return '';
    }
    return 'u' . $oid;
}

function wa_session_for_subscriber($pdo, $subscriberId)
{
    $subscriberId = (int) $subscriberId;
    if ($subscriberId <= 0 || !$pdo) {
        return '';
    }
    try {
        $st = $pdo->prepare('SELECT tenant_id FROM subscribers WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $subscriberId));
        $tid = (int) $st->fetchColumn();
    } catch (Exception $e) {
        return '';
    }
    if ($tid <= 0) {
        return '';
    }
    try {
        $st = $pdo->prepare(
            'SELECT id FROM admin_users WHERE tenant_id = :t AND role = "admin" AND is_active = 1 ORDER BY id ASC LIMIT 1'
        );
        $st->execute(array(':t' => $tid));
        $oid = (int) $st->fetchColumn();
    } catch (Exception $e) {
        return '';
    }
    if ($oid <= 0) {
        return '';
    }
    return 'u' . $oid;
}

function retry_failed_message($pdo, $config, $logId, $subscriberId = 0, $manual = false, $sessionOverride = '')
{
    $logId = (int) $logId;
    if ($logId <= 0) {
        return array(false, 'ما تحددت الرسالة. اضغط إعادة الإرسال مرة ثانية.');
    }
    $sql = 'SELECT m.*, s.phone AS sub_phone, s.id AS sid
            FROM message_logs m
            LEFT JOIN subscribers s ON s.id = m.subscriber_id
            WHERE m.id = :id';
    $params = array(':id' => $logId);
    if ($subscriberId > 0) {
        $sql .= ' AND m.subscriber_id = :sid';
        $params[':sid'] = (int) $subscriberId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $log = $stmt->fetch();
    if (!$log) {
        return array(false, 'الرسالة غير موجودة بالسجل. حدّث الصفحة وحاول مرة ثانية.');
    }
    // إعادة الإرسال اليدوي تسمح بإعادة الناجح بعد تغيير الرقم (manual_resend)
    $manualResend = ($manual && isset($log['response_json']) && (string) $log['response_json'] === 'manual_resend');
    if (!empty($log['success']) && !$manualResend) {
        return array(true, 'already');
    }
    if (!empty($log['success']) && $manualResend) {
        try {
            $pdo->prepare(
                'UPDATE message_logs SET success = 0, attempt = 1, queued_at = NOW(), next_retry_at = NULL WHERE id = :id'
            )->execute(array(':id' => $logId));
            $log['success'] = 0;
        } catch (Exception $eReset) {
        }
    }
    $body = trim((string) $log['body']);
    if ($body === '') {
        return array(false, 'نص الرسالة فارغ');
    }
    $currentPhone = !empty($log['sub_phone']) ? (string) $log['sub_phone'] : '';
    $phone = '';
    if ($currentPhone !== '' && (!function_exists('phone_is_placeholder') || !phone_is_placeholder($currentPhone))) {
        $phone = function_exists('normalize_phone') ? normalize_phone($currentPhone) : $currentPhone;
        if ($phone === '') {
            $phone = $currentPhone;
        }
    }
    if ($phone === '' && function_exists('subscriber_whatsapp_phone')) {
        $phone = subscriber_whatsapp_phone($pdo, (int) $log['sid'], '');
    }
    if ($phone === '') {
        $phone = !empty($log['phone']) ? (string) $log['phone'] : '';
    }
    if ($phone === '' || (function_exists('phone_is_placeholder') && phone_is_placeholder($phone))) {
        message_log_apply_result($pdo, (int) $log['id'], array(
            'success' => false,
            'skipped' => true,
            'phone' => '',
            'body' => $body,
            'type' => preg_replace('/_retry$/', '', (string) $log['message_type']),
            'response' => 'رقم هاتف غير صالح أو فارغ',
        ), isset($log['attempt']) ? (int) $log['attempt'] : 1, false);
        return array(false, 'المشترك ما عنده رقم');
    }
    $type = (string) $log['message_type'];
    if ($type === '') {
        $type = 'text';
    }
    if (substr($type, -6) !== '_retry') {
        $type .= '_retry';
    }
    $retrySession = trim((string) $sessionOverride);
    $logSid = isset($log['sid']) ? (int) $log['sid'] : (int) (isset($log['subscriber_id']) ? $log['subscriber_id'] : 0);
    $logTypeBase = preg_replace('/_retry$/', '', (string) $log['message_type']);
    $agentNotice = ($logSid <= 0 && ($logTypeBase === 'card_transfer' || $logTypeBase === 'card_pull'));
    if ($retrySession === '' && !$agentNotice) {
        $own = wa_session_for_subscriber($pdo, $logSid);
        if ($own !== '') {
            $retrySession = $own;
        }
    }
    if ($retrySession === '' && !$agentNotice && function_exists('whatsapp_may_message_subscriber') && !whatsapp_may_message_subscriber($pdo, $logSid)) {
        try {
            $pdo->prepare('UPDATE message_logs SET queued_at = NULL, next_retry_at = NULL, retry_hold = \'wait_link\' WHERE id = :id AND success = 0')
                ->execute(array(':id' => (int) $log['id']));
        } catch (Exception $e) {
        }
        return array(false, 'هذا المشترك مو تابع لواتساب الحساب المفتوح');
    }
    if ($retrySession === '') {
        $retrySession = function_exists('whatsapp_session_id') ? whatsapp_session_id() : '';
    }
    if ($manual && function_exists('wa_recent_same_sent') && wa_recent_same_sent($pdo, (int) $log['sid'], $phone, $body, (int) $log['id'])) {
        message_log_apply_result($pdo, (int) $log['id'], array(
            'success' => true,
            'phone' => $phone,
            'body' => $body,
            'type' => preg_replace('/_retry$/', '', (string) $log['message_type']),
            'response' => 'already_sent',
        ), 1, false);
        return array(true, 'already');
    }
    $result = whatsapp_send($config, $phone, $body, $type, $retrySession);
    $result['type'] = preg_replace('/_retry$/', '', (string) $log['message_type']);
    if ($result['type'] === '') {
        $result['type'] = 'text';
    }
    $prevTry = isset($log['attempt']) ? (int) $log['attempt'] : 1;
    if ($prevTry < 1) {
        $prevTry = 1;
    }
    $holdNow = message_log_hold_kind($result);
    if ($holdNow !== '') {
        $attempt = $prevTry;
    } else {
        $attempt = $prevTry + 1;
    }
    if ($attempt > 3) {
        $attempt = 3;
    }
    if (empty($result['from_phone']) && !empty($log['from_phone'])) {
        $result['from_phone'] = (string) $log['from_phone'];
    }
    message_log_apply_result($pdo, (int) $log['id'], $result, $attempt, $manual ? false : true);
    if (!empty($result['success'])) {
        return array(true, 'تمت إعادة الإرسال بنجاح');
    }
    return array(false, whatsapp_fail_user_message($result, 'فشلت إعادة الإرسال — تأكد أن واتساب متصل'));
}

function wa_phone_ready($phone)
{
    $phone = trim((string) $phone);
    if ($phone === '' || (function_exists('phone_is_placeholder') && phone_is_placeholder($phone))) {
        return false;
    }
    if (function_exists('normalize_phone')) {
        $phone = normalize_phone($phone);
    }
    $digits = preg_replace('/\D+/', '', (string) $phone);
    return $digits !== '' && strlen($digits) >= 10;
}

function message_log_live_pack($row, $lang = 'ar')
{
    $en = ($lang === 'en');
    $ok = is_array($row) && !empty($row['success']);
    if ($ok) {
        return array('kind' => 'ok', 'label' => $en ? 'Sent' : 'تم');
    }
    $hold = (is_array($row) && isset($row['retry_hold'])) ? (string) $row['retry_hold'] : '';
    if ($hold === 'no_phone') {
        return array('kind' => 'nophone', 'label' => $en ? 'No number' : 'بدون رقم');
    }
    if ($hold === 'wait_link') {
        return array('kind' => 'link', 'label' => $en ? 'Waiting for WhatsApp link' : 'ينتظر ربط واتساب');
    }
    if ($hold === 'wait_on') {
        return array('kind' => 'link', 'label' => $en ? 'WhatsApp alerts are off' : 'إشعارات واتساب متوقفة');
    }
    if ($hold === 'wait_net') {
        return array('kind' => 'net', 'label' => $en ? 'Reconnecting…' : 'يعيد الاتصال…');
    }
    if (is_array($row) && !empty($row['queued_at'])) {
        $queuedTs = strtotime((string) $row['queued_at']);
        if ($queuedTs && (time() - $queuedTs) < 180) {
            return array('kind' => 'send', 'label' => $en ? 'Sending' : 'يرسل');
        }
    }
    if (is_array($row) && !empty($row['next_retry_at'])) {
        return array('kind' => 'wait', 'label' => $en ? 'Waiting' : 'بالانتظار');
    }
    return array('kind' => 'fail', 'label' => $en ? 'Failed' : 'فشل');
}

function message_log_live_tip($row, $lang = 'ar')
{
    $en = ($lang === 'en');
    $hold = (is_array($row) && isset($row['retry_hold'])) ? (string) $row['retry_hold'] : '';
    if ($hold === 'no_phone') {
        return $en ? 'This subscriber has no phone number.' : 'هذا المشترك ما عنده رقم هاتف.';
    }
    if ($hold === 'wait_on') {
        return $en ? 'WhatsApp alerts are turned off for this agency.' : 'إشعارات واتساب متوقفة لهذه الوكالة.';
    }
    if ($hold === 'wait_link') {
        return $en ? 'WhatsApp is not linked yet.' : 'واتساب بعد ما مربوط.';
    }
    if ($hold === 'wait_net') {
        return $en ? 'WhatsApp is reconnecting.' : 'واتساب يعيد الاتصال.';
    }
    $respMark = (is_array($row) && isset($row['response_json'])) ? (string) $row['response_json'] : '';
    if ($respMark === 'phone_changed_retry') {
        return $en ? 'Resending to the new number now.' : 'يُعاد الإرسال الآن على الرقم الجديد.';
    }
    if (function_exists('message_log_fail_text')) {
        $tip = message_log_fail_text($row);
        if ($tip !== '') {
            if (strpos($tip, 'غير مفعّل بالإعدادات') !== false || stripos($tip, 'disabled in config') !== false) {
                if ($hold === 'no_phone' || (is_array($row) && (!isset($row['phone']) || trim((string) $row['phone']) === '' || (string) $row['phone'] === '-'))) {
                    return $en ? 'This subscriber has no phone number.' : 'هذا المشترك ما عنده رقم هاتف.';
                }
            }
            return $tip;
        }
    }
    return '';
}

function message_log_live_html($row, $lang = 'ar')
{
    $pack = message_log_live_pack($row, $lang);
    if ($pack['kind'] === 'ok' || $pack['kind'] === 'fail') {
        return '';
    }
    $tip = message_log_live_tip($row, $lang);
    $spin = ($pack['kind'] === 'nophone') ? '' : '<i class="msg-ring" aria-hidden="true"></i>';
    return '<span class="msg-live is-' . e($pack['kind']) . '"'
        . ($tip !== '' ? (' title="' . e($tip) . '"') : '')
        . '>'
        . $spin
        . '<b>' . e($pack['label']) . '</b></span>';
}

function wa_phone_added_body($pdo, $subscriberId, $config)
{
    $name = '';
    $subscriberId = (int) $subscriberId;
    if ($pdo && $subscriberId > 0) {
        try {
            $st = $pdo->prepare('SELECT name FROM subscribers WHERE id = :id LIMIT 1');
            $st->execute(array(':id' => $subscriberId));
            $name = trim((string) $st->fetchColumn());
        } catch (Exception $e) {
            $name = '';
        }
    }
    $default = "تمت إضافة رقم الهاتف بنجاح.\n{office}";
    if (!is_array($config)) {
        return ($name !== '' ? ("مرحباً " . $name . "\n") : '') . $default;
    }
    $key = '';
    if (isset($config['wa_cases']['phone_added'])) {
        $key = trim((string) $config['wa_cases']['phone_added']);
    }
    if ($key !== '' && function_exists('wa_template_is_on') && !wa_template_is_on($config, $key)) {
        return '';
    }
    $tpl = '';
    if ($key !== '' && isset($config['templates'][$key])) {
        $tpl = trim((string) $config['templates'][$key]);
    }
    if ($tpl === '' && isset($config['templates']['phone_added'])) {
        $tpl = trim((string) $config['templates']['phone_added']);
    }
    if ($tpl === '') {
        $tpl = $default;
    }
    if (function_exists('tpl_fill')) {
        return tpl_fill($tpl, array('name' => $name));
    }
    return str_replace('{name}', $name, $tpl);
}

/** بعد ما يتأكد الرقم على واتساب: رسالة واحدة، وجدولة خفيفة للفاشل القديم. */
function wa_phone_verified_followup($pdo, $subscriberId, $phone, $config)
{
    $subscriberId = (int) $subscriberId;
    $out = array('welcome' => 0, 'queued' => 0);
    if ($subscriberId <= 0 || !$pdo || !is_array($config)) {
        return $out;
    }
    $phone = function_exists('normalize_phone') ? normalize_phone($phone) : preg_replace('/\D+/', '', (string) $phone);
    if ($phone === '') {
        return $out;
    }
    try {
        $dup = $pdo->prepare(
            "SELECT id FROM message_logs
             WHERE subscriber_id = :sid AND message_type = 'phone_added' AND phone = :phone
               AND success = 1 AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
             LIMIT 1"
        );
        $dup->execute(array(':sid' => $subscriberId, ':phone' => $phone));
        $already = (int) $dup->fetchColumn();
    } catch (Exception $e) {
        $already = 0;
    }
    if ($already <= 0 && function_exists('whatsapp_send')) {
        $body = wa_phone_added_body($pdo, $subscriberId, $config);
        if ($body !== '') {
            $send = whatsapp_send($config, $phone, $body, 'phone_added', function_exists('whatsapp_session_id') ? whatsapp_session_id() : '');
            if (function_exists('log_message')) {
                log_message($pdo, $subscriberId, $send);
            }
            if (!empty($send['success'])) {
                $out['welcome'] = 1;
            }
        }
    }
    try {
        $st = $pdo->prepare(
            "SELECT id FROM message_logs
             WHERE subscriber_id = :sid AND success = 0
               AND message_type NOT IN ('wa_check', 'phone_added')
               AND created_at >= DATE_SUB(NOW(), INTERVAL 45 DAY)
             ORDER BY id DESC
             LIMIT 8"
        );
        $st->execute(array(':sid' => $subscriberId));
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        $ids = array();
    }
    if ($ids) {
        $mark = $pdo->prepare(
            "UPDATE message_logs
             SET phone = :phone, retry_hold = NULL, queued_at = NULL,
                 next_retry_at = :next, attempt = IF(attempt >= 3, 1, attempt),
                 response_json = 'phone_changed_retry'
             WHERE id = :id AND success = 0"
        );
        $i = 0;
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id <= 0) {
                continue;
            }
            $nextAt = date('Y-m-d H:i:s', time() + 8 + ($i * 12));
            try {
                $mark->execute(array(':phone' => $phone, ':next' => $nextAt, ':id' => $id));
                if ($mark->rowCount() > 0) {
                    $out['queued']++;
                    $i++;
                }
            } catch (Exception $e) {
            }
        }
        if ($out['queued'] > 0 && function_exists('wa_retry_due_batch')) {
            try {
                @wa_retry_due_batch($pdo, $config, 1);
            } catch (Exception $e) {
            }
        }
    }
    return $out;
}

/**
 * نتيجة فحص الرقم على واتساب (بدون إرسال): يحفظها عشان علامة ⊘ تظهر/تختفي بعد تحديث الصفحة.
 */
function wa_apply_phone_check_result($pdo, $subscriberId, $phone, $exists)
{
    $subscriberId = (int) $subscriberId;
    if ($subscriberId <= 0 || !$pdo) {
        return false;
    }
    $phone = function_exists('normalize_phone') ? normalize_phone($phone) : preg_replace('/\D+/', '', (string) $phone);
    if ($phone === '') {
        return false;
    }
    if (function_exists('ensure_message_log_extra')) {
        ensure_message_log_extra($pdo);
    }
    try {
        if ($exists) {
            $st = $pdo->prepare(
                "UPDATE message_logs
                 SET response_json = CASE
                       WHEN IFNULL(response_json,'') LIKE '%no_whatsapp%' THEN 'phone_verified_ok'
                       WHEN IFNULL(response_json,'') = 'phone_changed_retry' THEN response_json
                       ELSE response_json
                     END,
                     fail_reason = CASE
                       WHEN fail_reason IN ('no_whatsapp','not_on_whatsapp') THEN ''
                       WHEN fail_reason LIKE '%واتساب%' THEN ''
                       ELSE fail_reason
                     END,
                     retry_hold = CASE
                       WHEN retry_hold = 'no_whatsapp' THEN NULL
                       ELSE retry_hold
                     END
                 WHERE subscriber_id = :sid AND success = 0
                   AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                 LIMIT 40"
            );
            $st->execute(array(':sid' => $subscriberId));
            $cfg = (isset($GLOBALS['config']) && is_array($GLOBALS['config'])) ? $GLOBALS['config'] : array();
            $GLOBALS['wa_phone_check_extra'] = wa_phone_verified_followup($pdo, $subscriberId, $phone, $cfg);
            return true;
        }
        $resp = json_encode(array(
            'no_whatsapp' => true,
            'code' => 'no_whatsapp',
            'checked' => 1,
            'error' => 'Number not on WhatsApp',
        ));
        $st = $pdo->prepare(
            "UPDATE message_logs
             SET phone = :phone,
                 response_json = :resp,
                 fail_reason = 'no_whatsapp',
                 retry_hold = 'no_whatsapp',
                 next_retry_at = NULL
             WHERE subscriber_id = :sid AND success = 0
               AND (
                 IFNULL(response_json,'') = 'phone_changed_retry'
                 OR IFNULL(response_json,'') LIKE '%no_whatsapp%'
                 OR IFNULL(fail_reason,'') IN ('no_whatsapp','not_on_whatsapp')
               )
               AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
             ORDER BY id DESC
             LIMIT 5"
        );
        $st->execute(array(
            ':phone' => $phone,
            ':resp' => $resp,
            ':sid' => $subscriberId,
        ));
        if ($st->rowCount() > 0) {
            return true;
        }
        // ماكو سجل فاشل حديث — سجّل فحص بسيط عشان العلامة تبقى بعد الريفرش
        $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
        $ins = $pdo->prepare(
            "INSERT INTO message_logs
                (subscriber_id, phone, message_type, body, success, response_json, fail_reason, retry_hold, tenant_id)
             VALUES
                (:sid, :phone, 'wa_check', :body, 0, :resp, 'no_whatsapp', 'no_whatsapp', :tid)"
        );
        $ins->execute(array(
            ':sid' => $subscriberId,
            ':phone' => $phone,
            ':body' => '[wa_check]',
            ':resp' => $resp,
            ':tid' => $tid > 0 ? $tid : null,
        ));
        return true;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * يستدعي بوابة واتساب: هل الرقم عليه واتساب؟
 * @return array{success:bool,exists?:bool,code?:string,error?:string,phone?:string}
 */
function whatsapp_check_number($wa, $phone, $sessionId = '')
{
    $base = isset($wa['local_url']) ? rtrim((string) $wa['local_url'], '/') : '';
    $key = isset($wa['local_key']) ? (string) $wa['local_key'] : '';
    $sessionId = trim((string) $sessionId);
    if ($sessionId === '' && function_exists('whatsapp_session_id')) {
        $sessionId = whatsapp_session_id();
    }
    // صفحة التسجيل عامة وماكو مستخدم داخل — فحص الرقم يكفي بجلسة بوابة المنصة
    if ($sessionId === '') {
        $sessionId = 'default';
    }
    if ($base === '' || strpos($base, 'http') !== 0 || $sessionId === '') {
        return array('success' => false, 'error' => 'بوابة واتساب غير مضبوطة', 'code' => 'gateway_down');
    }
    $phone = function_exists('normalize_phone') ? normalize_phone($phone) : preg_replace('/\D+/', '', (string) $phone);
    if ($phone === '') {
        return array('success' => false, 'error' => 'رقم فارغ', 'code' => 'bad_phone');
    }
    $url = $base . '/check?key=' . rawurlencode($key)
        . '&session=' . rawurlencode($sessionId)
        . '&phone=' . rawurlencode($phone);
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 14,
        CURLOPT_HTTPHEADER => array(
            'X-Api-Key: ' . $key,
            'X-Wa-Session: ' . $sessionId,
            'Accept: application/json',
        ),
    ));
    $raw = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $raw === '') {
        return array('success' => false, 'error' => 'بوابة واتساب متوقفة', 'code' => 'gateway_down');
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return array('success' => false, 'error' => 'رد غير مفهوم من البوابة', 'code' => 'bad_response');
    }
    if (empty($data['success'])) {
        $failCode = isset($data['code']) ? (string) $data['code'] : '';
        // جلسة الوكيل غير مربوطة — فحص وجود الرقم يكفي بجلسة المنصة
        if ($sessionId !== 'default' && ($failCode === 'not_ready' || $failCode === 'no_session' || $http === 400 || $http === 404)) {
            return whatsapp_check_number($wa, $phone, 'default');
        }
        return array(
            'success' => false,
            'error' => isset($data['error']) ? (string) $data['error'] : 'فشل الفحص',
            'code' => $failCode,
            'phone' => $phone,
            'http' => $http,
        );
    }
    return array(
        'success' => true,
        'exists' => !empty($data['exists']),
        'phone' => isset($data['phone']) ? (string) $data['phone'] : $phone,
        'code' => isset($data['code']) ? (string) $data['code'] : '',
        'session' => $sessionId,
    );
}

/**
 * لما يتغيّر رقم المشترك: افتح الرسائل الفاشلة (خصوصاً ماكو واتساب) وأعد جدولتها على الرقم الجديد.
 */
function wa_on_subscriber_phone_changed($pdo, $subscriberId, $oldPhone, $newPhone)
{
    $subscriberId = (int) $subscriberId;
    if ($subscriberId <= 0 || !$pdo) {
        return 0;
    }
    if (!function_exists('wa_phone_ready') || !wa_phone_ready($newPhone)) {
        return 0;
    }
    $newPhone = function_exists('normalize_phone') ? normalize_phone($newPhone) : preg_replace('/\D+/', '', (string) $newPhone);
    if ($newPhone === '') {
        return 0;
    }
    $oldNorm = function_exists('normalize_phone') ? normalize_phone($oldPhone) : preg_replace('/\D+/', '', (string) $oldPhone);
    if ($oldNorm === $newPhone) {
        return 0;
    }
    ensure_message_log_extra($pdo);
    $released = 0;
    // حدّث الرقم على الرسائل الناجحة أيضاً حتى إعادة الإرسال اليدوي تستخدم الرقم الجديد
    try {
        $pdo->prepare(
            "UPDATE message_logs
             SET phone = :phone
             WHERE subscriber_id = :sid
               AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
               AND (
                    phone IS NULL OR phone = '' OR phone = :old1 OR phone = :old2
                    OR REPLACE(REPLACE(IFNULL(phone,''), '+', ''), ' ', '') = :oldn
               )"
        )->execute(array(
            ':phone' => $newPhone,
            ':sid' => $subscriberId,
            ':old1' => (string) $oldPhone,
            ':old2' => (string) $oldNorm,
            ':oldn' => (string) $oldNorm,
        ));
    } catch (Exception $ePhoneAll) {
    }
    try {
        $st = $pdo->prepare(
            "SELECT id, attempt, fail_reason, response_json, retry_hold
             FROM message_logs
             WHERE subscriber_id = :sid AND success = 0
               AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
             ORDER BY id DESC
             LIMIT 40"
        );
        $st->execute(array(':sid' => $subscriberId));
        $rows = $st->fetchAll();
    } catch (Exception $e) {
        return 0;
    }
    if (!$rows) {
        return 0;
    }
    $mark = $pdo->prepare(
        "UPDATE message_logs
         SET phone = :phone,
             retry_hold = 'wait_check',
             queued_at = NULL,
             next_retry_at = NULL,
             attempt = IF(attempt >= 3, 1, attempt),
             fail_reason = '',
             response_json = :resp
         WHERE id = :id AND success = 0
           AND message_type NOT IN ('wa_check', 'phone_added')"
    );
    foreach ($rows as $row) {
        $id = (int) $row['id'];
        if ($id <= 0) {
            continue;
        }
        $hold = isset($row['retry_hold']) ? (string) $row['retry_hold'] : '';
        if ($hold === 'dup') {
            continue;
        }
        try {
            $mark->execute(array(
                ':phone' => $newPhone,
                ':resp' => 'phone_changed_retry',
                ':id' => $id,
            ));
            if ($mark->rowCount() > 0) {
                $released++;
            }
        } catch (Exception $e) {
        }
    }
    return $released;
}

/**
 * يفك انتظار الرسائل لما ينحل السبب: ربط، نت، أو رقم جديد.
 */
function wa_retry_release($pdo, $config)
{
    if (!$pdo) {
        return 0;
    }
    // قفل غير حاجز: الميزة تبقى شغّالة، لكن نسخة واحدة فقط حتى لا يختنق MySQL
    $lockDir = dirname(__DIR__) . '/storage/cache';
    if (!is_dir($lockDir)) {
        @mkdir($lockDir, 0775, true);
    }
    $lockPath = $lockDir . '/wa_retry_release.lock';
    $lockFp = @fopen($lockPath, 'c');
    if (!$lockFp || !@flock($lockFp, LOCK_EX | LOCK_NB)) {
        return 0;
    }
    ensure_message_log_extra($pdo);
    $released = 0;
    try {
        $stale = $pdo->query(
            "SELECT id FROM message_logs
             WHERE success = 0 AND queued_at IS NOT NULL
               AND queued_at < DATE_SUB(NOW(), INTERVAL 3 MINUTE)
             ORDER BY queued_at ASC
             LIMIT 40"
        );
        $unstick = $pdo->prepare(
            "UPDATE message_logs
             SET queued_at = NULL,
                 attempt = IF(attempt >= 3, 2, attempt),
                 next_retry_at = IF(retry_hold IS NULL OR retry_hold = '', NOW(), next_retry_at)
             WHERE id = :id AND success = 0 AND queued_at IS NOT NULL
               AND queued_at < DATE_SUB(NOW(), INTERVAL 3 MINUTE)"
        );
        if ($stale) {
            while ($stuck = $stale->fetch()) {
                $unstick->execute(array(':id' => (int) $stuck['id']));
                if ($unstick->rowCount() > 0) {
                    $released++;
                }
            }
        }
    } catch (Exception $e) {
    }
    $mark = $pdo->prepare(
        "UPDATE message_logs
         SET retry_hold = NULL, next_retry_at = :next, queued_at = NULL,
             attempt = IF(attempt >= 3, 2, attempt)
         WHERE id = :id AND success = 0"
    );
    $releaseSlot = 0;
    try {
        $st = $pdo->query(
            "SELECT m.id, s.phone AS sub_phone
             FROM message_logs m
             INNER JOIN subscribers s ON s.id = m.subscriber_id
             WHERE m.success = 0 AND m.retry_hold = 'no_phone'
               AND m.created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)
             LIMIT 30"
        );
        if ($st) {
            while ($row = $st->fetch()) {
                if (!wa_phone_ready(isset($row['sub_phone']) ? $row['sub_phone'] : '')) {
                    continue;
                }
                $nextAt = date('Y-m-d H:i:s', time() + ($releaseSlot * 4));
                $mark->execute(array(':id' => (int) $row['id'], ':next' => $nextAt));
                $releaseSlot++;
                $released++;
            }
        }
    } catch (Exception $e) {
    }
    // رقم المشترك تغيّر بعد فشل «ماكو واتساب» — أعد الجدولة على الرقم الجديد
    try {
        $stCh = $pdo->query(
            "SELECT m.id, m.phone AS log_phone, s.phone AS sub_phone
             FROM message_logs m
             INNER JOIN subscribers s ON s.id = m.subscriber_id
             WHERE m.success = 0
               AND m.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
               AND (m.retry_hold IS NULL OR m.retry_hold = '' OR m.retry_hold IN ('no_phone'))
               AND (
                    m.fail_reason LIKE '%لا يتوفر واتساب%'
                    OR m.response_json LIKE '%no_whatsapp%'
                    OR m.response_json LIKE '%not on WhatsApp%'
               )
             ORDER BY m.id DESC
             LIMIT 40"
        );
        $markPhone = $pdo->prepare(
            "UPDATE message_logs
             SET phone = :phone, retry_hold = NULL, queued_at = NULL,
                 next_retry_at = :next, attempt = IF(attempt >= 3, 1, attempt),
                 fail_reason = '', response_json = 'phone_changed_retry'
             WHERE id = :id AND success = 0"
        );
        if ($stCh) {
            while ($row = $stCh->fetch()) {
                $subPhone = isset($row['sub_phone']) ? $row['sub_phone'] : '';
                if (!wa_phone_ready($subPhone)) {
                    continue;
                }
                $logPhone = isset($row['log_phone']) ? $row['log_phone'] : '';
                if (function_exists('phones_wa_same') && phones_wa_same($logPhone, $subPhone)) {
                    continue;
                }
                $norm = function_exists('normalize_phone') ? normalize_phone($subPhone) : preg_replace('/\D+/', '', (string) $subPhone);
                if ($norm === '') {
                    continue;
                }
                $nextAt = date('Y-m-d H:i:s', time() + ($releaseSlot * 4));
                $markPhone->execute(array(
                    ':phone' => $norm,
                    ':next' => $nextAt,
                    ':id' => (int) $row['id'],
                ));
                if ($markPhone->rowCount() > 0) {
                    $releaseSlot++;
                    $released++;
                }
            }
        }
    } catch (Exception $e) {
    }
    try {
        $stOld = $pdo->query(
            "SELECT id, phone, fail_reason, response_json
             FROM message_logs
             WHERE success = 0
               AND created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)
               AND (retry_hold IS NULL OR retry_hold = '')
               AND next_retry_at IS NULL
             LIMIT 20"
        );
        $setHold = $pdo->prepare(
            'UPDATE message_logs SET retry_hold = :h, next_retry_at = NULL, queued_at = NULL WHERE id = :id AND success = 0'
        );
        if ($stOld) {
            while ($row = $stOld->fetch()) {
                $kind = message_log_hold_from_stored(
                    isset($row['fail_reason']) ? $row['fail_reason'] : '',
                    isset($row['response_json']) ? $row['response_json'] : ''
                );
                if ($kind === '' && !wa_phone_ready(isset($row['phone']) ? $row['phone'] : '')) {
                    $kind = 'no_phone';
                }
                if ($kind === '') {
                    continue;
                }
                $setHold->execute(array(':h' => $kind, ':id' => (int) $row['id']));
            }
        }
    } catch (Exception $e) {
    }
    $readyCache = array();
    // نفس منطق إلغاء التكرار — كل 3 دقائق كحد أقصى (ما يلغي الخاصية، يمنع JOIN الثقيل على MySQL)
    $dupStamp = dirname(__DIR__) . '/storage/cache/wa_retry_dup.stamp';
    $dupDue = !is_file($dupStamp) || (time() - (int) @filemtime($dupStamp)) >= 180;
    if ($dupDue) {
        try {
            $pdo->exec(
                "UPDATE message_logs m1
                 INNER JOIN message_logs m2
                   ON m2.subscriber_id = m1.subscriber_id
                  AND m2.success = 1
                  AND m2.id > m1.id
                  AND (
                        m2.body = m1.body
                        OR REPLACE(m2.message_type, '_retry', '') = REPLACE(m1.message_type, '_retry', '')
                      )
                 SET m1.retry_hold = 'dup', m1.next_retry_at = NULL, m1.queued_at = NULL
                 WHERE m1.success = 0
                   AND m1.created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)
                   AND (m1.retry_hold IS NULL OR m1.retry_hold = '' OR m1.retry_hold IN ('wait_link', 'wait_net', 'wait_on'))"
            );
            @touch($dupStamp);
        } catch (Exception $e) {
        }
    }
    try {
        $stWait = $pdo->query(
            "SELECT id, subscriber_id, retry_hold, message_type
             FROM message_logs
             WHERE success = 0 AND retry_hold IN ('wait_link', 'wait_net', 'wait_on')
               AND (
                    created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)
                    OR (
                      IFNULL(response_json, '') = 'phone_changed_retry'
                      AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                    )
                  )
             ORDER BY (IFNULL(response_json, '') = 'phone_changed_retry') DESC, id DESC
             LIMIT 80"
        );
        $rows = $stWait ? $stWait->fetchAll() : array();
        $keptRemind = array();
        $parkDup = $pdo->prepare(
            "UPDATE message_logs SET retry_hold = 'dup', next_retry_at = NULL, queued_at = NULL
             WHERE id = :id AND success = 0"
        );
        foreach ($rows as $row) {
            $sid = isset($row['subscriber_id']) ? (int) $row['subscriber_id'] : 0;
            $hold = isset($row['retry_hold']) ? (string) $row['retry_hold'] : '';
            $mtype = isset($row['message_type']) ? (string) $row['message_type'] : '';
            if ($mtype === 'expiry_auto' && $sid > 0) {
                if (isset($keptRemind[$sid])) {
                    try {
                        $parkDup->execute(array(':id' => (int) $row['id']));
                    } catch (Exception $e) {
                    }
                    continue;
                }
                $keptRemind[$sid] = 1;
            }
            // جلسات مرشّحة: سلسلة الساس، حساب الشركة، والحساب المفتوح إن كان يملك الإرسال
            $candidates = array();
            if ($sid > 0 && function_exists('whatsapp_session_for_subscriber')) {
                $sTree = trim((string) whatsapp_session_for_subscriber($pdo, $sid));
                if ($sTree !== '' && $sTree !== 'default') {
                    $candidates[] = $sTree;
                }
            }
            if ($sid > 0 && function_exists('wa_session_for_subscriber')) {
                $sAdmin = trim((string) wa_session_for_subscriber($pdo, $sid));
                if ($sAdmin !== '' && $sAdmin !== 'default' && !in_array($sAdmin, $candidates, true)) {
                    $candidates[] = $sAdmin;
                }
            }
            $isAgentNotice = ($sid <= 0 && ($mtype === 'card_transfer' || $mtype === 'card_pull'));
            if (function_exists('whatsapp_session_id')) {
                $mine = trim((string) whatsapp_session_id());
                if ($mine !== '' && $mine !== 'default' && !in_array($mine, $candidates, true)) {
                    $may = $isAgentNotice;
                    if (!$may && $sid > 0 && function_exists('whatsapp_may_message_subscriber')) {
                        $may = whatsapp_may_message_subscriber($pdo, $sid);
                    }
                    if ($may) {
                        $candidates[] = $mine;
                    }
                }
            }
            if (!$candidates) {
                continue;
            }
            $linkedAny = false;
            $onAny = false;
            $waCfg = (is_array($config) && isset($config['whatsapp'])) ? $config['whatsapp'] : array();
            foreach ($candidates as $sess) {
                if (!isset($readyCache[$sess])) {
                    $on = function_exists('whatsapp_notifications_enabled')
                        ? whatsapp_notifications_enabled($pdo, $sess)
                        : true;
                    $linked = false;
                    if ($on && function_exists('whatsapp_gateway_status_for_account')) {
                        $gst = whatsapp_gateway_status_for_account($waCfg, $sess);
                        $linked = is_array($gst) && !empty($gst['ready']);
                    }
                    $readyCache[$sess] = array('on' => $on ? 1 : 0, 'linked' => $linked ? 1 : 0);
                }
                if (!empty($readyCache[$sess]['on'])) {
                    $onAny = true;
                }
                if (!empty($readyCache[$sess]['linked'])) {
                    $linkedAny = true;
                    break;
                }
            }
            if ($hold === 'wait_on') {
                if (!$onAny) {
                    continue;
                }
            } elseif (!$linkedAny) {
                continue;
            }
            // تباعد زمني: رسالة كل ~4 ثواني حتى واتساب ما ينخضر
            $nextAt = date('Y-m-d H:i:s', time() + ($releaseSlot * 4));
            $mark->execute(array(':id' => (int) $row['id'], ':next' => $nextAt));
            $releaseSlot++;
            $released++;
        }
    } catch (Exception $e) {
    }
    if (!empty($lockFp)) {
        @flock($lockFp, LOCK_UN);
        @fclose($lockFp);
    }
    return $released;
}

/**
 * إعادة رسائل فاشلة مستحقة — واحدة أو أكثر مع تباعد زمني، لحد 3 محاولات.
 */
function wa_retry_due_batch($pdo, $config, $limit = 1)
{
    if (!$pdo) {
        return 0;
    }
    $lock = __DIR__ . '/../config/wa_retry.lock';
    $now = time();
    if (is_file($lock)) {
        $prev = (int) trim((string) @file_get_contents($lock));
        if ($prev > 0 && ($now - $prev) < 4) {
            return 0;
        }
    }
    @file_put_contents($lock, (string) $now);
    ensure_message_log_extra($pdo);
    if (function_exists('wa_retry_release')) {
        try {
            wa_retry_release($pdo, $config);
        } catch (Exception $e) {
        }
    }
    $limit = (int) $limit;
    if ($limit < 1) {
        $limit = 1;
    }
    if ($limit > 3) {
        $limit = 3;
    }
    $tid = 0;
    if (!empty($_SESSION['admin_logged_in']) && function_exists('current_tenant_id')) {
        $tid = (int) current_tenant_id();
    }
    $sql = 'SELECT m.id, m.subscriber_id, m.message_type, m.tenant_id FROM message_logs m';
    if ($tid > 0) {
        $sql .= ' LEFT JOIN subscribers s ON s.id = m.subscriber_id';
    }
    $sql .= ' WHERE m.success = 0
              AND m.queued_at IS NULL
              AND (m.retry_hold IS NULL OR m.retry_hold = \'\')
              AND m.attempt < 3
              AND (
                    (
                      IFNULL(m.fail_reason, \'\') NOT LIKE \'%لا يتوفر واتساب%\'
                      AND IFNULL(m.response_json, \'\') NOT LIKE \'%no_whatsapp%\'
                    )
                    OR IFNULL(m.response_json, \'\') = \'phone_changed_retry\'
                  )
              AND (
                    m.created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)
                    OR (
                      IFNULL(m.response_json, \'\') = \'phone_changed_retry\'
                      AND m.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                    )
                  )
              AND (
                    m.subscriber_id IS NOT NULL
                    OR m.message_type IN (\'card_transfer\', \'card_pull\')
                  )';
    if ($tid > 0) {
        $sql .= ' AND (
                    (m.subscriber_id IS NOT NULL AND s.tenant_id = ' . $tid . ')
                    OR (
                        (m.subscriber_id IS NULL OR m.subscriber_id = 0)
                        AND m.message_type IN (\'card_transfer\', \'card_pull\')
                        AND (m.tenant_id = ' . $tid . ' OR m.tenant_id IS NULL)
                    )
                  )';
    }
    $sql .= ' ORDER BY (IFNULL(m.response_json, \'\') = \'phone_changed_retry\') DESC, m.id DESC LIMIT 60';
    try {
        $cands = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return 0;
    }
    if (!is_array($cands) || !$cands) {
        return 0;
    }
    try {
        $pdo->exec(
            "UPDATE message_logs
             SET next_retry_at = NULL
             WHERE success = 0 AND queued_at IS NULL
               AND (retry_hold IS NULL OR retry_hold = '')
               AND next_retry_at IS NOT NULL
               AND IFNULL(response_json, '') <> 'phone_changed_retry'"
        );
    } catch (Exception $e) {
    }
    $waCfg = (is_array($config) && isset($config['whatsapp'])) ? $config['whatsapp'] : array();
    $readyCache = array();
    $sendIds = array();
    $parkLink = array();
    $parkNet = array();
    foreach ($cands as $cand) {
        $cid = isset($cand['id']) ? (int) $cand['id'] : 0;
        if ($cid <= 0) {
            continue;
        }
        $sid = isset($cand['subscriber_id']) ? (int) $cand['subscriber_id'] : 0;
        $mtype = isset($cand['message_type']) ? (string) $cand['message_type'] : '';
        $agentNotice = ($sid <= 0 && ($mtype === 'card_transfer' || $mtype === 'card_pull'));
        $sess = '';
        if (!$agentNotice && $sid > 0 && function_exists('wa_session_for_subscriber')) {
            $sess = (string) wa_session_for_subscriber($pdo, $sid);
        }
        if ($sess === '' && $agentNotice && function_exists('whatsapp_session_for_tenant')) {
            $sess = (string) whatsapp_session_for_tenant($pdo, isset($cand['tenant_id']) ? (int) $cand['tenant_id'] : 0);
        }
        if ($sess === '') {
            $parkLink[] = $cid;
            continue;
        }
        if (!isset($readyCache[$sess])) {
            $gst = function_exists('whatsapp_gateway_status_for_account')
                ? whatsapp_gateway_status_for_account($waCfg, $sess)
                : array();
            $readyCache[$sess] = is_array($gst) ? $gst : array();
        }
        $gst = $readyCache[$sess];
        if (!empty($gst['ready'])) {
            if (count($sendIds) < $limit) {
                $sendIds[] = $cid;
            }
            continue;
        }
        // الجلسة محفوظة بس لسه تعيد الاتصال — مو «يحتاج ربط»
        if (!empty($gst['unreachable']) || !empty($gst['registered'])) {
            $parkNet[] = $cid;
        } else {
            $parkLink[] = $cid;
        }
    }
    $park = $pdo->prepare(
        "UPDATE message_logs
         SET retry_hold = :h, next_retry_at = NULL, queued_at = NULL
         WHERE id = :id AND success = 0 AND (retry_hold IS NULL OR retry_hold = '')"
    );
    foreach (array('wait_link' => $parkLink, 'wait_net' => $parkNet) as $holdName => $parkIds) {
        foreach ($parkIds as $pid) {
            try {
                $park->execute(array(':h' => $holdName, ':id' => (int) $pid));
            } catch (Exception $e) {
            }
        }
    }
    if (!$sendIds) {
        return 0;
    }
    $claim = $pdo->prepare(
        "UPDATE message_logs SET next_retry_at = NULL, queued_at = NOW()
         WHERE id = :id AND success = 0 AND queued_at IS NULL"
    );
    $done = 0;
    foreach ($sendIds as $id) {
        $id = (int) $id;
        if ($id <= 0) {
            continue;
        }
        try {
            $claim->execute(array(':id' => $id));
            if ($claim->rowCount() < 1) {
                continue;
            }
        } catch (Exception $e) {
            continue;
        }
        if ($done > 0) {
            // بين كل رسالة وأخرى ~4 ثواني
            usleep(4000000);
        }
        try {
            retry_failed_message($pdo, $config, $id, 0);
            $done++;
        } catch (Exception $e) {
            try {
                $pdo->prepare(
                    'UPDATE message_logs SET queued_at = NULL, next_retry_at = DATE_ADD(NOW(), INTERVAL 20 SECOND)
                     WHERE id = :id AND success = 0'
                )->execute(array(':id' => $id));
            } catch (Exception $e2) {
            }
        }
    }
    return $done;
}

function wa_recent_same_sent($pdo, $subId, $phone, $body, $exceptId)
{
    $body = (string) $body;
    $subId = (int) $subId;
    $exceptId = (int) $exceptId;
    $phone = trim((string) $phone);
    if (!$pdo || $body === '') {
        return false;
    }
    $parts = array();
    $params = array(':id' => $exceptId, ':body' => $body);
    if ($subId > 0) {
        $parts[] = 'subscriber_id = :sid';
        $params[':sid'] = $subId;
    }
    if ($phone !== '') {
        $parts[] = 'phone = :phone';
        $params[':phone'] = $phone;
    }
    if (!$parts) {
        return false;
    }
    $sql = 'SELECT id FROM message_logs WHERE success = 1 AND id <> :id AND body = :body'
        . ' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 MINUTE) AND ('
        . implode(' OR ', $parts) . ') LIMIT 1';
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return (int) $st->fetchColumn() > 0;
    } catch (Exception $e) {
        return false;
    }
}

function wa_resend_queue_file()
{
    $dir = dirname(__DIR__) . '/storage/cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir . '/wa_resend_queue.json';
}

function wa_resend_locked($fn)
{
    $path = wa_resend_queue_file();
    $fh = @fopen($path, 'c+');
    if (!$fh) {
        return false;
    }
    if (!@flock($fh, LOCK_EX)) {
        @fclose($fh);
        return false;
    }
    $raw = stream_get_contents($fh);
    $data = json_decode((string) $raw, true);
    if (!is_array($data)) {
        $data = array();
    }
    if (!isset($data['items']) || !is_array($data['items'])) {
        $data['items'] = array();
    }
    if (!isset($data['tally']) || !is_array($data['tally'])) {
        $data['tally'] = array();
    }
    $next = $data;
    try {
        $got = call_user_func($fn, $data);
        if (is_array($got)) {
            $next = $got;
        }
        $json = json_encode($next);
        if ($json === false) {
            $json = '{"items":[],"tally":{}}';
        }
        @ftruncate($fh, 0);
        @rewind($fh);
        @fwrite($fh, $json);
        @fflush($fh);
    } catch (Exception $e) {
    }
    @flock($fh, LOCK_UN);
    @fclose($fh);
    return true;
}

function wa_resend_enqueue($pdo, $logIds, $adminId, $sessionId)
{
    $adminId = (int) $adminId;
    $sessionId = trim((string) $sessionId);
    $out = array('queued' => 0, 'dup' => 0, 'missing' => 0);
    if (!$pdo) {
        return $out;
    }
    ensure_message_log_extra($pdo);
    $ids = array();
    foreach ($logIds as $raw) {
        $id = (int) $raw;
        if ($id > 0 && !isset($ids[$id])) {
            $ids[$id] = $id;
        }
        if (count($ids) >= 80) {
            break;
        }
    }
    if (!$ids) {
        return $out;
    }
    $box = array('queued' => 0, 'dup' => 0, 'missing' => 0);
    $okLock = wa_resend_locked(function ($data) use ($pdo, $ids, $adminId, $sessionId, &$box) {
        $have = array();
        $seenBody = array();
        foreach ($data['items'] as $item) {
            if (!is_array($item) || empty($item['id'])) {
                continue;
            }
            $have[(int) $item['id']] = true;
            $subKey = (isset($item['sub']) ? (int) $item['sub'] : 0) . '|' . (isset($item['body']) ? (string) $item['body'] : '');
            $seenBody[$subKey] = true;
        }
        $st = $pdo->prepare('SELECT id, subscriber_id, phone, body, success, queued_at, message_type FROM message_logs WHERE id = :id LIMIT 1');
        $mark = $pdo->prepare(
            'UPDATE message_logs
             SET success = 0,
                 phone = IF(:p = \'\', phone, :p2),
                 retry_hold = NULL,
                 fail_reason = \'\',
                 response_json = \'manual_resend\',
                 attempt = 1,
                 queued_at = NOW(),
                 next_retry_at = NULL
             WHERE id = :id'
        );
        foreach ($ids as $id) {
            if (!empty($have[$id])) {
                $box['dup']++;
                continue;
            }
            try {
                $st->execute(array(':id' => $id));
                $row = $st->fetch();
            } catch (Exception $e) {
                $row = null;
            }
            if (!$row) {
                $box['missing']++;
                continue;
            }
            $wasOk = !empty($row['success']);
            $qat = isset($row['queued_at']) ? (string) $row['queued_at'] : '';
            if (!$wasOk && $qat !== '') {
                $ts = strtotime($qat);
                if ($ts && $ts <= (time() + 120) && $ts >= (time() - 180)) {
                    $box['dup']++;
                    continue;
                }
            }
            $body = (string) $row['body'];
            $sub = isset($row['subscriber_id']) ? (int) $row['subscriber_id'] : 0;
            $phoneNow = isset($row['phone']) ? (string) $row['phone'] : '';
            if ($sub > 0) {
                try {
                    $pst = $pdo->prepare('SELECT phone FROM subscribers WHERE id = :id LIMIT 1');
                    $pst->execute(array(':id' => $sub));
                    $subPhone = trim((string) $pst->fetchColumn());
                    if ($subPhone !== '' && (!function_exists('phone_is_placeholder') || !phone_is_placeholder($subPhone))) {
                        $phoneNow = function_exists('normalize_phone') ? normalize_phone($subPhone) : $subPhone;
                        if ($phoneNow === '') {
                            $phoneNow = $subPhone;
                        }
                    }
                } catch (Exception $ePhone) {
                }
            }
            $key = $sub . '|' . $body . '|' . $phoneNow;
            if ($sub > 0 && $body !== '' && isset($seenBody[$key])) {
                $box['dup']++;
                continue;
            }
            // لا نعتبر «مُرسلة مسبقاً» مانعاً عند إعادة الإرسال اليدوي بعد تغيير الرقم
            if (!$wasOk && wa_recent_same_sent($pdo, $sub, $phoneNow, $body, $id)) {
                message_log_apply_result($pdo, $id, array(
                    'success' => true,
                    'phone' => $phoneNow,
                    'body' => $body,
                    'type' => isset($row['message_type']) ? (string) $row['message_type'] : 'text',
                    'response' => 'already_sent',
                ), 1, false);
                $box['dup']++;
                continue;
            }
            try {
                $mark->execute(array(':id' => $id, ':p' => $phoneNow, ':p2' => $phoneNow));
                if ($mark->rowCount() < 1) {
                    $box['dup']++;
                    continue;
                }
            } catch (Exception $e) {
                $box['missing']++;
                continue;
            }
            $data['items'][] = array(
                'id' => $id,
                'admin' => $adminId,
                'session' => $sessionId,
                'sub' => $sub,
                'body' => $body,
            );
            $seenBody[$key] = true;
            $have[$id] = true;
            $box['queued']++;
        }
        if ($box['queued'] > 0 && $adminId > 0) {
            $k = (string) $adminId;
            if (!isset($data['tally'][$k]) || !is_array($data['tally'][$k])) {
                $data['tally'][$k] = array('ok' => 0, 'fail' => 0, 'left' => 0);
            }
            $data['tally'][$k]['left'] = (int) $data['tally'][$k]['left'] + (int) $box['queued'];
        }
        return $data;
    });
    if (!$okLock) {
        return $out;
    }
    if ($box['queued'] > 0) {
        wa_resend_kick(0);
    }
    return $box;
}

function wa_resend_queue_message($result)
{
    global $lang;
    $en = (isset($lang) && $lang === 'en');
    $queued = isset($result['queued']) ? (int) $result['queued'] : 0;
    $dup = isset($result['dup']) ? (int) $result['dup'] : 0;
    if ($queued > 0) {
        if (isset($_SESSION) && is_array($_SESSION)) {
            $_SESSION['wa_resend_wait'] = 1;
        }
        $msg = $en
            ? ('Queued ' . $queued . ' message(s). Sending continues in the background.')
            : ('تم وضع ' . $queued . ' رسالة في الطابور وستُرسل بالخلفية');
        if ($dup > 0) {
            $msg .= $en
                ? (' Skipped ' . $dup . ' already sent.')
                : ('، وتُرك ' . $dup . ' مكرر');
        }
        return array('success', $msg);
    }
    $msg = $en
        ? 'Nothing new to send. They are already queued or already sent.'
        : 'ما انرسل جديد: الرسائل بالطابور أو مُرسلة مسبقاً';
    return array('info', $msg);
}

function wa_resend_request($pdo, $logIds)
{
    $me = function_exists('current_admin') ? current_admin() : null;
    $aid = ($me && !empty($me['id'])) ? (int) $me['id'] : 0;
    $sess = function_exists('whatsapp_session_id') ? whatsapp_session_id() : '';
    return wa_resend_queue_message(wa_resend_enqueue($pdo, $logIds, $aid, $sess));
}

function wa_resend_pop($limit)
{
    $limit = (int) $limit;
    if ($limit < 1) {
        $limit = 1;
    }
    $popped = array();
    wa_resend_locked(function ($data) use (&$popped, $limit) {
        if (count($data['items']) > $limit) {
            $popped = array_slice($data['items'], 0, $limit);
            $data['items'] = array_slice($data['items'], $limit);
        } else {
            $popped = $data['items'];
            $data['items'] = array();
        }
        return $data;
    });
    return $popped;
}

function wa_resend_finish_one($adminId, $kind)
{
    $adminId = (int) $adminId;
    if ($adminId <= 0) {
        return;
    }
    $notice = null;
    wa_resend_locked(function ($data) use ($adminId, $kind, &$notice) {
        $k = (string) $adminId;
        if (!isset($data['tally'][$k]) || !is_array($data['tally'][$k])) {
            return $data;
        }
        $data['tally'][$k]['left'] = (int) $data['tally'][$k]['left'] - 1;
        if ($kind === 'ok') {
            $data['tally'][$k]['ok'] = (int) $data['tally'][$k]['ok'] + 1;
        } elseif ($kind === 'fail') {
            $data['tally'][$k]['fail'] = (int) $data['tally'][$k]['fail'] + 1;
        }
        if ((int) $data['tally'][$k]['left'] <= 0) {
            $notice = array(
                'ok' => (int) $data['tally'][$k]['ok'],
                'fail' => (int) $data['tally'][$k]['fail'],
            );
            unset($data['tally'][$k]);
        }
        return $data;
    });
    if (!is_array($notice) || ((int) $notice['ok'] < 1 && (int) $notice['fail'] < 1)) {
        return;
    }
    $path = dirname(__DIR__) . '/storage/cache/wa_resend_notice_' . $adminId . '.json';
    @file_put_contents($path, json_encode($notice));
}

function wa_resend_run($pdo, $config, $limit = 2)
{
    $items = wa_resend_pop($limit);
    if (!$items) {
        return wa_resend_has_work();
    }
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $id = isset($item['id']) ? (int) $item['id'] : 0;
        $adminId = isset($item['admin']) ? (int) $item['admin'] : 0;
        $session = isset($item['session']) ? (string) $item['session'] : '';
        if ($id <= 0) {
            wa_resend_finish_one($adminId, 'skip');
            continue;
        }
        $claimed = false;
        try {
            $claim = $pdo->prepare('UPDATE message_logs SET queued_at = NOW() WHERE id = :id AND success = 0 AND queued_at IS NOT NULL');
            $claim->execute(array(':id' => $id));
            $claimed = $claim->rowCount() > 0;
        } catch (Exception $e) {
            $claimed = false;
        }
        if (!$claimed) {
            wa_resend_finish_one($adminId, 'skip');
            continue;
        }
        $kind = 'fail';
        try {
            list($okOne, $msgOne) = retry_failed_message($pdo, $config, $id, 0, true, $session);
            if ($okOne && $msgOne !== 'already') {
                $kind = 'ok';
            } elseif ($okOne) {
                $kind = 'skip';
            }
        } catch (Exception $e) {
            $kind = 'fail';
            try {
                $pdo->prepare('UPDATE message_logs SET queued_at = NULL WHERE id = :id')->execute(array(':id' => $id));
            } catch (Exception $e2) {
            }
        }
        wa_resend_finish_one($adminId, $kind);
    }
    return wa_resend_has_work();
}

function wa_resend_has_work()
{
    $path = wa_resend_queue_file();
    if (!is_file($path)) {
        return false;
    }
    $data = json_decode((string) @file_get_contents($path), true);
    return is_array($data) && !empty($data['items']);
}

function wa_resend_pending($adminId)
{
    $adminId = (int) $adminId;
    $path = wa_resend_queue_file();
    if ($adminId <= 0 || !is_file($path)) {
        return 0;
    }
    $fh = @fopen($path, 'r');
    if (!$fh) {
        return 0;
    }
    @flock($fh, LOCK_SH);
    $raw = stream_get_contents($fh);
    @flock($fh, LOCK_UN);
    @fclose($fh);
    $data = json_decode((string) $raw, true);
    $k = (string) $adminId;
    if (!is_array($data) || empty($data['tally'][$k]['left'])) {
        return 0;
    }
    return (int) $data['tally'][$k]['left'];
}

function wa_resend_take_notice($adminId)
{
    $adminId = (int) $adminId;
    if ($adminId <= 0) {
        return null;
    }
    $path = dirname(__DIR__) . '/storage/cache/wa_resend_notice_' . $adminId . '.json';
    if (!is_file($path)) {
        return null;
    }
    $fh = @fopen($path, 'c+');
    if (!$fh) {
        return null;
    }
    @flock($fh, LOCK_EX);
    $raw = stream_get_contents($fh);
    @ftruncate($fh, 0);
    @rewind($fh);
    @flock($fh, LOCK_UN);
    @fclose($fh);
    @unlink($path);
    $data = json_decode((string) $raw, true);
    return is_array($data) ? $data : null;
}

function wa_resend_kick($delaySec = 0)
{
    if (!function_exists('portal_warm_saved_base')) {
        $warm = __DIR__ . '/portal_warm.php';
        if (is_file($warm)) {
            require_once $warm;
        }
    }
    $base = function_exists('portal_warm_saved_base') ? portal_warm_saved_base() : '';
    if ($base === '' && function_exists('portal_warm_remember_base')) {
        $base = portal_warm_remember_base();
    }
    $secret = function_exists('portal_warm_secret') ? portal_warm_secret() : '';
    if ($base === '' || $secret === '') {
        return false;
    }
    $url = $base . '/wa_queue.php?key=' . rawurlencode($secret);
    $delaySec = max(0, (int) $delaySec);
    $inner = 'sleep ' . $delaySec . '; curl -fsS -k --max-time 8 ' . escapeshellarg($url) . ' >/dev/null 2>&1';
    $cmd = 'sh -c ' . escapeshellarg($inner) . ' >/dev/null 2>&1 &';
    if (function_exists('portal_warm_fn_on') && portal_warm_fn_on('popen') && function_exists('pclose')) {
        $h = @popen($cmd, 'r');
        if (is_resource($h)) {
            @pclose($h);
            return true;
        }
    }
    if (function_exists('portal_warm_fn_on') && portal_warm_fn_on('exec')) {
        @exec($cmd);
        return true;
    }
    if ($delaySec === 0 && function_exists('portal_warm_fsock')) {
        return portal_warm_fsock($url);
    }
    return false;
}

function wa_template_choices($lang = 'ar', $cfg = null)
{
    if ($cfg === null) {
        global $config;
        $cfg = (isset($config) && is_array($config)) ? $config : null;
    }
    if (is_array($cfg) && !empty($cfg['template_labels']) && is_array($cfg['template_labels'])) {
        return $cfg['template_labels'];
    }
    if (is_array($cfg) && !empty($cfg['wa_templates']) && is_array($cfg['wa_templates'])) {
        $out = array();
        foreach ($cfg['wa_templates'] as $k => $row) {
            $out[$k] = is_array($row) && isset($row['label']) && $row['label'] !== ''
                ? (string) $row['label']
                : $k;
        }
        if ($out) {
            return $out;
        }
    }
    return function_exists('wa_default_template_labels')
        ? wa_default_template_labels($lang)
        : array();
}

function wa_case_labels($lang = 'ar')
{
    $en = ($lang === 'en');
    return array(
        'activation_cash' => $en ? 'Cash activation' : 'تفعيل نقدي',
        'activation_credit' => $en ? 'Credit activation' : 'تفعيل آجل',
        'activation_credit_debts' => $en ? 'Credit + old debts' : 'تفعيل آجل + ديون قديمة',
        'activation_debts' => $en ? 'Old-debts appendix' : 'ملحق ديون قديمة',
        'debt_created' => $en ? 'Debt added' : 'إضافة دين',
        'payment_ok' => $en ? 'Payment received' : 'استلام التسديد',
        'debt_remind' => $en ? 'Debt reminder (manual / bulk)' : 'تذكير دين (يدوي / جماعي)',
        'reminder_auto' => $en ? 'Debt reminder (automatic)' : 'تذكير دين (تلقائي)',
        'days_left' => $en ? 'Days left (manual send)' : 'أيام متبقية (إرسال يدوي)',
        'unpaid_overdue' => $en ? 'Late payers warning' : 'تحذير المتأخرين بالدفع',
        'expiry_soon' => $en ? 'Expiry soon (auto cron)' : 'قرب الانتهاء (تلقائي)',
        'schedule_cut' => $en ? 'Auto-cut after grace' : 'القطع التلقائي بعد السماح',
        'account_created' => $en ? 'New account created' : 'إنشاء حساب جديد',
        'phone_added' => $en ? 'Phone number added' : 'إضافة رقم الهاتف',
        'device_watch_up' => $en ? 'Device is up' : 'اشتغال جهاز',
        'device_watch_down' => $en ? 'Device is down' : 'انطفاء جهاز',
        'device_watch_new' => $en ? 'New watched device' : 'جهاز جديد',
        'device_watch_site_down' => $en ? 'Site is down' : 'السايت داون',
        'device_watch_site_up' => $en ? 'Site is back' : 'السايت أب',
        'agent_welcome' => $en ? 'Portal user welcome' : 'ترحيب مستخدم البوابة',
        'agent_approved' => $en ? 'Portal user approved' : 'الموافقة على مستخدم البوابة',
        'agent_renew' => $en ? 'Portal subscription renewed' : 'تجديد اشتراك مستخدم البوابة',
        'card_transfer' => $en ? 'Card transfer to an agent' : 'تحويل كروت لوكيل',
        'card_pull' => $en ? 'Pull cards from an agent' : 'سحب كروت من وكيل',
        'auto_activate_on' => $en ? 'Auto-activate enabled' : 'تفعيل التجديد التلقائي',
    );
}

/**
 * Fixed system events that must be mapped to a template.
 */
function wa_system_cases($lang = 'ar')
{
    $en = ($lang === 'en');
    $labels = wa_case_labels($lang);
    $lab = function ($key, $ar, $enTxt) use ($labels, $en) {
        if (isset($labels[$key]) && $labels[$key] !== '') {
            return $labels[$key];
        }
        return $en ? $enTxt : $ar;
    };
    return array(
        array(
            'id' => 'subscriber',
            'group' => $en ? 'Subscriber' : 'المشترك',
            'cases' => array(
                array(
                    'key' => 'account_created',
                    'label' => $lab('account_created', 'إنشاء حساب جديد', 'New account created'),
                    'vars' => '{name} {username} {package} {password}',
                    'hint' => $en
                        ? 'Sent when a new SAS subscriber is created (phone required).'
                        : 'تُرسل عند إنشاء مشترك ساس جديد (يلزم رقم هاتف).',
                    'required' => false,
                ),
                array(
                    'key' => 'phone_added',
                    'label' => $lab('phone_added', 'إضافة رقم الهاتف', 'Phone number added'),
                    'vars' => '{name}',
                    'hint' => $en
                        ? 'After saving a new phone and confirming WhatsApp.'
                        : 'بعد حفظ رقم جديد والتأكد أنه على واتساب.',
                    'required' => false,
                ),
                array(
                    'key' => 'activation_cash',
                    'label' => $lab('activation_cash', 'تفعيل نقدي', 'Cash activation'),
                    'vars' => '{name} {package} {from} {to} {amount}',
                    'hint' => $en ? 'When activating with cash payment.' : 'عند التفعيل نقداً.',
                    'required' => true,
                ),
                array(
                    'key' => 'activation_credit',
                    'label' => $lab('activation_credit', 'تفعيل آجل', 'Credit activation'),
                    'vars' => '{name} {package} {from} {to} {amount}',
                    'hint' => $en
                        ? 'Credit activation without old debts.'
                        : 'تفعيل بالآجل بدون ديون قديمة.',
                    'required' => true,
                ),
                array(
                    'key' => 'activation_credit_debts',
                    'label' => $lab('activation_credit_debts', 'تفعيل آجل + ديون قديمة', 'Credit + old debts'),
                    'vars' => '{name} {package} {from} {to} {amount} {debt} {month} {notes}',
                    'hint' => $en
                        ? 'Credit activation with old debts in one message.'
                        : 'تفعيل آجل مع ديون قديمة برسالة واحدة.',
                    'required' => true,
                ),
                array(
                    'key' => 'activation_debts',
                    'label' => $lab('activation_debts', 'ملحق ديون قديمة', 'Old-debts appendix'),
                    'vars' => '{name} {debt} {amount} {month} {notes}',
                    'hint' => $en
                        ? 'Appendix with cash activation when old debts are attached.'
                        : 'ملحق مع التفعيل النقدي عند إرفاق ديون قديمة.',
                    'required' => true,
                ),
                array(
                    'key' => 'debt_created',
                    'label' => $lab('debt_created', 'إضافة دين', 'Debt added'),
                    'vars' => '{name} {amount} {month} {notes}',
                    'hint' => $en ? 'When staff add a debt.' : 'عند إضافة دين من النظام.',
                    'required' => true,
                ),
                array(
                    'key' => 'payment_ok',
                    'label' => $lab('payment_ok', 'استلام التسديد', 'Payment received'),
                    'vars' => '{name} {amount} {month} {remaining}',
                    'hint' => $en ? 'After a successful payment.' : 'بعد تسجيل تسديد ناجح.',
                    'required' => true,
                ),
                array(
                    'key' => 'debt_remind',
                    'label' => $lab('debt_remind', 'تذكير دين (يدوي / جماعي)', 'Debt reminder (manual / bulk)'),
                    'vars' => '{name} {debt} {amount} {month}',
                    'hint' => $en ? 'Manual remind and bulk “has debt”.' : 'تذكير يدوي والإرسال الجماعي لمن عليهم دين.',
                    'required' => true,
                ),
                array(
                    'key' => 'reminder_auto',
                    'label' => $lab('reminder_auto', 'تذكير دين (تلقائي)', 'Debt reminder (automatic)'),
                    'vars' => '{name} {debt} {amount} {month}',
                    'hint' => $en ? 'Automatic cron debt reminders.' : 'تذكير الديون التلقائي بالكرون.',
                    'required' => true,
                ),
                array(
                    'key' => 'days_left',
                    'label' => $lab('days_left', 'أيام متبقية (إرسال يدوي)', 'Days left (manual send)'),
                    'vars' => '{name} {days} {package} {from} {to} {debt}',
                    'hint' => $en ? 'Manual bulk from Messages → Expiring.' : 'الإرسال اليدوي من تبويب قرب الانتهاء.',
                    'required' => true,
                ),
                array(
                    'key' => 'expiry_soon',
                    'label' => $lab('expiry_soon', 'قرب الانتهاء (تلقائي)', 'Expiry soon (auto cron)'),
                    'vars' => '{name} {days} {package} {to}',
                    'hint' => $en ? 'Automatic expiry reminder.' : 'تذكير قرب الانتهاء التلقائي.',
                    'required' => true,
                ),
                array(
                    'key' => 'unpaid_overdue',
                    'label' => $lab('unpaid_overdue', 'تحذير المتأخرين بالدفع', 'Late payers warning'),
                    'vars' => '{name} {days_passed} {debt} {package}',
                    'hint' => $en
                        ? 'Warning N days after activation.'
                        : 'تنبيه بعد أيام من التفعيل.',
                    'required' => true,
                ),
                array(
                    'key' => 'schedule_cut',
                    'label' => $lab('schedule_cut', 'القطع التلقائي بعد السماح', 'Auto-cut after grace'),
                    'vars' => '{name} {debt} {grace} {package}',
                    'hint' => $en ? 'When auto-cut disconnects unpaid lines.' : 'عند القطع التلقائي بسبب الدين.',
                    'required' => true,
                ),
                array(
                    'key' => 'auto_activate_on',
                    'label' => $lab('auto_activate_on', 'تفعيل التجديد التلقائي', 'Auto-activate enabled'),
                    'vars' => '{name} {username} {package}',
                    'hint' => $en
                        ? 'When staff enable auto-activate and tick notify.'
                        : 'عند تشغيل التفعيل التلقائي مع خيار إشعار المشترك.',
                    'required' => false,
                ),
            ),
        ),
        array(
            'id' => 'agent',
            'group' => $en ? 'Agent' : 'الوكيل',
            'cases' => array(
                array(
                    'key' => 'agent_welcome',
                    'label' => $lab('agent_welcome', 'ترحيب مستخدم البوابة', 'Portal user welcome'),
                    'vars' => '{name} {username} {phone} {office}',
                    'hint' => $en
                        ? 'Sent when a portal user joins.'
                        : 'تُرسل عند انضمام مستخدم جديد إلى البوابة.',
                    'required' => false,
                ),
                array(
                    'key' => 'agent_approved',
                    'label' => $lab('agent_approved', 'الموافقة على مستخدم البوابة', 'Portal user approved'),
                    'vars' => '{name} {username} {phone} {office} {package} {to} {trial_days}',
                    'hint' => $en
                        ? 'Sent when the portal user account is approved.'
                        : 'تُرسل عند الموافقة على مستخدم البوابة.',
                    'required' => false,
                ),
                array(
                    'key' => 'agent_renew',
                    'label' => $lab('agent_renew', 'تجديد اشتراك مستخدم البوابة', 'Portal subscription renewed'),
                    'vars' => '{name} {username} {phone} {office} {package} {to}',
                    'hint' => $en
                        ? 'Sent when a portal user subscription is renewed.'
                        : 'تُرسل عند تجديد اشتراك مستخدم البوابة.',
                    'required' => false,
                ),
                array(
                    'key' => 'card_transfer',
                    'label' => $lab('card_transfer', 'تحويل كروت لوكيل', 'Card transfer to an agent'),
                    'vars' => '{name} {package} {kind} {qty} {count} {price} {total} {debt} {date}',
                    'hint' => $en
                        ? 'Sent only if you tick the notice when giving cards.'
                        : 'ينرسل فقط إذا علّمت الإشعار عند تحويل كروت.',
                    'required' => false,
                ),
                array(
                    'key' => 'card_pull',
                    'label' => $lab('card_pull', 'سحب كروت من وكيل', 'Pull cards from an agent'),
                    'vars' => '{name} {package} {kind} {qty} {count} {price} {total} {debt} {date}',
                    'hint' => $en
                        ? 'Sent only if you tick the notice when pulling cards back.'
                        : 'ينرسل فقط إذا علّمت الإشعار عند سحب كروت.',
                    'required' => false,
                ),
            ),
        ),
        array(
            'id' => 'watch',
            'group' => $en ? 'Device watch' : 'نظام المتابعة',
            'cases' => array(
                array(
                    'key' => 'device_watch_new',
                    'label' => $lab('device_watch_new', 'جهاز جديد', 'New watched device'),
                    'vars' => '{name} {site} {ip} {link} {time} {state} {kind}',
                    'hint' => $en ? 'When a device is added to watch.' : 'عند إضافة جهاز للمتابعة.',
                    'required' => false,
                ),
                array(
                    'key' => 'device_watch_down',
                    'label' => $lab('device_watch_down', 'انطفاء جهاز', 'Device is down'),
                    'vars' => '{name} {site} {ip} {link} {time} {state} {kind}',
                    'hint' => $en ? 'When a watched device goes down.' : 'لما الجهاز ينطفئ ويثبت الانقطاع.',
                    'required' => false,
                ),
                array(
                    'key' => 'device_watch_up',
                    'label' => $lab('device_watch_up', 'اشتغال جهاز', 'Device is up'),
                    'vars' => '{name} {site} {ip} {link} {time} {state} {kind}',
                    'hint' => $en ? 'When a watched device comes back.' : 'لما الجهاز يرجع يشتغل.',
                    'required' => false,
                ),
                array(
                    'key' => 'device_watch_site_down',
                    'label' => $lab('device_watch_site_down', 'السايت داون', 'Site is down'),
                    'vars' => '{site} {count} {devices} {time}',
                    'hint' => $en
                        ? 'One notice when every watched device on the site is down.'
                        : 'إشعار واحد إذا كل أجهزة السايت طفت.',
                    'required' => false,
                ),
                array(
                    'key' => 'device_watch_site_up',
                    'label' => $lab('device_watch_site_up', 'السايت أب', 'Site is back'),
                    'vars' => '{site} {count} {devices} {time}',
                    'hint' => $en
                        ? 'One notice when every device on that site is back.'
                        : 'إشعار واحد إذا كل أجهزة السايت رجعت.',
                    'required' => false,
                ),
            ),
        ),
    );
}

function wa_case_optional($case)
{
    return $case === 'card_transfer' || $case === 'card_pull'
        || $case === 'agent_welcome' || $case === 'agent_approved' || $case === 'agent_renew'
        || $case === 'account_created' || $case === 'auto_activate_on' || $case === 'phone_added'
        || $case === 'device_watch_up' || $case === 'device_watch_down' || $case === 'device_watch_new'
        || $case === 'device_watch_site_down' || $case === 'device_watch_site_up';
}

function wa_case_issue_message($issue, $caseLabel, $lang = 'ar')
{
    $en = ($lang === 'en');
    if ($issue === 'unassigned') {
        return $en
            ? ('Choose a template for: ' . $caseLabel)
            : ('لازم تختار قالب لـ: ' . $caseLabel);
    }
    if ($issue === 'missing_template') {
        return $en
            ? ('Template missing for: ' . $caseLabel . ' — pick another.')
            : ('القالب المربوط غير موجود لـ: ' . $caseLabel . ' — اختر قالباً آخر.');
    }
    if ($issue === 'empty_body') {
        return $en
            ? ('Template text is empty for: ' . $caseLabel)
            : ('نص القالب فارغ لـ: ' . $caseLabel . ' — اكتب النص أو غيّر القالب.');
    }
    return $en ? ('Check template for: ' . $caseLabel) : ('راجع القالب لـ: ' . $caseLabel);
}

/** @deprecated kept for compatibility */
function wa_template_editor_groups($lang = 'ar')
{
    return array();
}

/** @deprecated kept for compatibility */
function wa_case_editor_groups($lang = 'ar')
{
    $groups = wa_system_cases($lang);
    $out = array();
    foreach ($groups as $g) {
        $keys = array();
        foreach ($g['cases'] as $c) {
            $keys[] = $c['key'];
        }
        $out[] = array('title' => $g['group'], 'keys' => $keys);
    }
    return $out;
}

function wa_case_template_key($config, $case)
{
    $case = trim((string) $case);
    if ($case === '' || $case === 'activation') {
        $case = 'activation_cash';
    }
    $mapped = '';
    if (isset($config['wa_cases'][$case])) {
        $mapped = trim((string) $config['wa_cases'][$case]);
    }
    // النموذج الجديد: الحركة والقالب بنفس الاسم — بدون ربط يدوي
    $sameExists = isset($config['wa_templates'][$case]) && is_array($config['wa_templates'][$case]);
    if ($mapped !== '' && $mapped !== '__none__') {
        return $mapped;
    }
    if ($sameExists) {
        return $case;
    }
    if (wa_case_optional($case)) {
        return '';
    }
    $fallback = array(
        'activation_cash' => 'activation',
        'activation_credit' => 'activation_credit',
        'activation_debts' => 'activation_debts',
        'activation_credit_debts' => 'activation_credit_debts',
        'activation' => 'activation',
        'debt_created' => 'debt_created',
        'payment_ok' => 'payment_ok',
        'debt_remind' => 'debt_remind',
        'reminder_auto' => 'reminder_auto',
        'days_left' => 'days_left',
        'unpaid_overdue' => 'unpaid_overdue',
        'expiry_soon' => 'expiry_soon',
        'schedule_cut' => 'schedule_cut',
        'account_created' => 'account_created',
        'phone_added' => 'phone_added',
        'auto_activate_on' => 'auto_activate_on',
        'device_watch_up' => 'device_watch_up',
        'device_watch_down' => 'device_watch_down',
        'device_watch_new' => 'device_watch_new',
        'device_watch_site_down' => 'device_watch_site_down',
        'device_watch_site_up' => 'device_watch_site_up',
    );
    return isset($fallback[$case]) ? $fallback[$case] : $case;
}

/** القالب موقوف فقط إذا انحفظ له on=0. الغائب يبقى شغّال. */
function wa_template_is_on($config, $key)
{
    $key = trim((string) $key);
    if ($key === '' || !is_array($config)) {
        return true;
    }
    if (!isset($config['wa_templates'][$key]) || !is_array($config['wa_templates'][$key])) {
        return true;
    }
    if (!array_key_exists('on', $config['wa_templates'][$key])) {
        return true;
    }
    return !empty($config['wa_templates'][$key]['on']);
}

function wa_render_named_template($key, $sub, $config, $extra = array())
{
    $key = trim((string) $key);
    if ($key === '') {
        $key = 'activation';
    }
    if (!wa_template_is_on($config, $key)) {
        return '';
    }
    $currency = isset($config['currency']) ? $config['currency'] : 'د.ع';
    $amountVal = isset($extra['amount']) ? $extra['amount'] : (isset($sub['monthly_price']) ? $sub['monthly_price'] : 0);
    $debtVal = isset($extra['debt']) ? $extra['debt'] : (isset($sub['debt_total']) ? $sub['debt_total'] : $amountVal);
    $vars = array(
        'name' => isset($sub['name']) ? $sub['name'] : '',
        'package' => isset($extra['package']) ? $extra['package'] : (isset($sub['service_name']) ? $sub['service_name'] : ''),
        'from' => isset($sub['start_date']) ? $sub['start_date'] : '',
        'to' => isset($sub['end_date']) ? $sub['end_date'] : '',
        'amount' => money_format_iqd($amountVal, $currency),
        'debt' => money_format_iqd($debtVal, $currency),
        'month' => function_exists('month_short_label')
            ? month_short_label(isset($sub['month_label']) ? $sub['month_label'] : date('Y-m'))
            : date('Y-m'),
        'notes' => isset($extra['notes']) ? $extra['notes'] : (isset($sub['notes']) ? $sub['notes'] : ''),
        'days' => isset($extra['days']) ? $extra['days'] : (isset($sub['days']) ? $sub['days'] : ''),
        'days_passed' => isset($extra['days_passed']) ? $extra['days_passed'] : '',
        'remaining' => isset($extra['remaining'])
            ? money_format_iqd($extra['remaining'], $currency)
            : '',
    );
    $tpl = '';
    if (isset($config['templates'][$key]) && trim((string) $config['templates'][$key]) !== '') {
        $tpl = $config['templates'][$key];
    }
    if ($tpl === '' && $key === 'activation' && isset($config['templates']['activation'])) {
        $tpl = $config['templates']['activation'];
    }
    if ($tpl === '') {
        return '';
    }
    return function_exists('tpl_fill') ? tpl_fill($tpl, $vars) : $tpl;
}

function activation_message($sub, $config, $extraNote = '')
{
    $currency = isset($config['currency']) ? $config['currency'] : 'د.ع';
    $amount = money_format_iqd($sub['monthly_price'], $currency);
    $key = function_exists('wa_case_template_key') ? wa_case_template_key($config, 'activation') : 'activation';
    if (!wa_template_is_on($config, $key)) {
        return '';
    }
    $tpl = '';
    if (isset($config['templates'][$key]) && trim((string) $config['templates'][$key]) !== '') {
        $tpl = $config['templates'][$key];
    } elseif (isset($config['templates']['activation']) && trim((string) $config['templates']['activation']) !== '') {
        $tpl = $config['templates']['activation'];
    }
    if ($tpl !== '') {
        $msg = tpl_fill($tpl, array(
            'name' => $sub['name'],
            'package' => $sub['service_name'],
            'from' => $sub['start_date'],
            'to' => $sub['end_date'],
            'amount' => $amount,
        ));
    } else {
        $msg = "مرحباً {$sub['name']}\n"
            . "تم تفعيل خدمة الإنترنت ({$sub['service_name']})\n"
            . 'من تاريخ ' . $sub['start_date'] . ' إلى تاريخ ' . $sub['end_date'] . "\n"
            . 'المبلغ: ' . $amount;
    }
    if ($extraNote !== '') {
        $msg .= "\n" . $extraNote;
    }
    $senderNote = '';
    if (isset($config['whatsapp']['sender_note'])) {
        $senderNote = trim((string) $config['whatsapp']['sender_note']);
    }
    if ($senderNote !== '') {
        $msg .= "\n" . $senderNote;
    }
    return $msg;
}

/** تفعيل بالآجل: جملة التفعيل أولاً، ثم الديون السابقة في نفس الرسالة. */
function activation_credit_customer_message($sub, $config, $amount, $debtSum = 0, $notesLine = '')
{
    $creditKey = function_exists('wa_case_template_key') ? wa_case_template_key($config, 'activation_credit') : 'activation_credit';
    if (!wa_template_is_on($config, $creditKey)) {
        return '';
    }
    $row = is_array($sub) ? $sub : array();
    $row['monthly_price'] = $amount;
    $package = isset($row['service_name']) ? (string) $row['service_name'] : '';
    $extra = array(
        'amount' => $amount,
        'debt' => $debtSum,
        'package' => $package,
        'notes' => $notesLine,
    );
    $msg = '';
    if (function_exists('wa_render_named_template')) {
        $msg = wa_render_named_template('activation_credit', $row, $config, $extra);
    }
    $hasActivation = ($msg !== '' && (strpos($msg, 'تفعيل') !== false || stripos($msg, 'activat') !== false));
    if (!$hasActivation) {
        $currency = isset($config['currency']) ? $config['currency'] : 'د.ع';
        $amountTxt = function_exists('money_format_iqd') ? money_format_iqd($amount, $currency) : (string) $amount;
        $name = isset($row['name']) ? (string) $row['name'] : '';
        $from = isset($row['start_date']) ? (string) $row['start_date'] : '';
        $to = isset($row['end_date']) ? (string) $row['end_date'] : '';
        $msg = "مرحباً {$name}\n"
            . "تم تفعيل خدمة الإنترنت ({$package}) بالآجل\n"
            . "من {$from} إلى {$to}\n"
            . 'المبلغ المستحق: ' . $amountTxt;
    }
    $debtSum = (float) $debtSum;
    if ($debtSum > 0 && strpos($msg, 'ديون') === false) {
        $currency = isset($config['currency']) ? $config['currency'] : 'د.ع';
        $debtTxt = function_exists('money_format_iqd') ? money_format_iqd($debtSum, $currency) : (string) $debtSum;
        $msg .= "\nوعليك ديون سابقة بمبلغ " . $debtTxt;
        $notesLine = trim((string) $notesLine);
        if ($notesLine !== '') {
            $msg .= "\nالتفاصيل:\n" . $notesLine;
        }
    }
    return $msg;
}

function reminder_message($row, $config)
{
    $currency = isset($config['currency']) ? $config['currency'] : 'د.ع';
    $debt = money_format_iqd(isset($row['debt_total']) ? $row['debt_total'] : $row['amount'], $currency);
    $amount = money_format_iqd($row['amount'], $currency);
    $month = month_short_label($row['month_label']);
    $notes = isset($row['notes']) ? trim((string) $row['notes']) : '';
    $case = !empty($row['_wa_case']) ? (string) $row['_wa_case'] : 'debt_remind';
    $key = function_exists('wa_case_template_key') ? wa_case_template_key($config, $case) : 'debt_remind';
    if (!wa_template_is_on($config, $key)) {
        return '';
    }
    $tpl = '';
    if (isset($config['templates'][$key]) && trim((string) $config['templates'][$key]) !== '') {
        $tpl = $config['templates'][$key];
    } elseif (isset($config['templates']['debt_remind']) && trim((string) $config['templates']['debt_remind']) !== '') {
        $tpl = $config['templates']['debt_remind'];
    }
    if ($tpl !== '') {
        return tpl_fill($tpl, array(
            'name' => $row['name'],
            'debt' => $debt,
            'amount' => $amount,
            'month' => $month,
            'notes' => $notes,
        ));
    }
    return 'السلام عليكم ' . $row['name'] . ' يرجى تسديد الديون البالغة ' . $debt . ' لتجنب قطع الخدمة';
}

function debt_unpaid_lines($pdo, $subscriberId)
{
    $subscriberId = (int) $subscriberId;
    if ($subscriberId <= 0 || !$pdo) {
        return array();
    }
    try {
        $st = $pdo->prepare(
            'SELECT id, month_label, amount, notes
             FROM invoices
             WHERE subscriber_id = :id AND status = "unpaid"
             ORDER BY id ASC'
        );
        $st->execute(array(':id' => $subscriberId));
        $rows = $st->fetchAll();
    } catch (Exception $e) {
        return array();
    }
    $out = array();
    if (!is_array($rows)) {
        return $out;
    }
    foreach ($rows as $r) {
        $out[] = array(
            'id' => isset($r['id']) ? (int) $r['id'] : 0,
            'month' => isset($r['month_label']) ? (string) $r['month_label'] : '',
            'amount' => isset($r['amount']) ? (float) $r['amount'] : 0,
            'notes' => isset($r['notes']) ? trim((string) $r['notes']) : '',
        );
    }
    return $out;
}

function debt_lines_sum($lines)
{
    $sum = 0.0;
    if (!is_array($lines)) {
        return 0.0;
    }
    foreach ($lines as $line) {
        $sum += (is_array($line) && isset($line['amount'])) ? (float) $line['amount'] : 0;
    }
    return $sum;
}

function debt_lines_text($lines, $currency)
{
    if (!is_array($lines) || !$lines) {
        return '';
    }
    $parts = array();
    foreach ($lines as $line) {
        if (!is_array($line)) {
            continue;
        }
        $month = isset($line['month']) ? (string) $line['month'] : '';
        if ($month !== '' && function_exists('month_short_label')) {
            $month = month_short_label($month);
        }
        $amt = isset($line['amount']) ? (float) $line['amount'] : 0;
        $money = function_exists('money_format_iqd') ? money_format_iqd($amt, $currency) : (string) (int) round($amt);
        $bit = $month !== '' ? ($month . ': ' . $money) : $money;
        $notes = isset($line['notes']) ? trim((string) $line['notes']) : '';
        if ($notes !== '') {
            $bit .= ' — ' . $notes;
        }
        $parts[] = '- ' . $bit;
    }
    return implode("\n", $parts);
}

function debt_added_customer_message($name, $newLines, $oldLines, $currency)
{
    $name = trim((string) $name);
    if (!is_array($newLines)) {
        $newLines = array();
    }
    if (!is_array($oldLines)) {
        $oldLines = array();
    }
    $total = debt_lines_sum($newLines) + debt_lines_sum($oldLines);
    $totalTxt = function_exists('money_format_iqd') ? money_format_iqd($total, $currency) : (string) (int) round($total);
    $msg = 'السلام عليكم ' . $name;
    $newBlock = debt_lines_text($newLines, $currency);
    if ($newBlock !== '') {
        $msg .= "\nالديون الجديدة:\n" . $newBlock;
    }
    $oldBlock = debt_lines_text($oldLines, $currency);
    if ($oldBlock !== '') {
        $msg .= "\nالديون السابقة:\n" . $oldBlock;
    }
    $msg .= "\nالإجمالي: " . $totalTxt;
    return $msg;
}

function account_created_message($sub, $config)
{
    $key = function_exists('wa_case_template_key') ? wa_case_template_key($config, 'account_created') : 'account_created';
    if ($key === '') {
        $key = 'account_created';
    }
    if (!wa_template_is_on($config, $key)) {
        return '';
    }
    $name = isset($sub['name']) ? (string) $sub['name'] : '';
    $username = isset($sub['username']) ? (string) $sub['username'] : '';
    $package = isset($sub['service_name']) ? (string) $sub['service_name'] : '';
    $password = isset($sub['password']) ? (string) $sub['password'] : '';
    $tpl = '';
    if (isset($config['templates'][$key]) && trim((string) $config['templates'][$key]) !== '') {
        $tpl = $config['templates'][$key];
    } elseif (isset($config['templates']['account_created']) && trim((string) $config['templates']['account_created']) !== '') {
        $tpl = $config['templates']['account_created'];
    }
    if ($tpl !== '') {
        return tpl_fill($tpl, array(
            'name' => $name,
            'username' => $username,
            'package' => $package,
            'password' => $password,
        ));
    }
    $msg = "تم إنشاء الحساب\nالاسم: " . $name . "\nاليوزرنيم: " . $username;
    if ($package !== '') {
        $msg .= "\nالباقة: " . $package;
    }
    return $msg;
}

function debt_created_message($row, $config)
{
    $currency = isset($config['currency']) ? $config['currency'] : 'د.ع';
    $amount = money_format_iqd($row['amount'], $currency);
    $month = month_short_label($row['month_label']);
    $notes = isset($row['notes']) ? trim((string) $row['notes']) : '';
    $debt = money_format_iqd(isset($row['debt_total']) ? $row['debt_total'] : $row['amount'], $currency);
    $key = function_exists('wa_case_template_key') ? wa_case_template_key($config, 'debt_created') : 'debt_created';
    if (!wa_template_is_on($config, $key)) {
        return '';
    }
    $tpl = '';
    if (isset($config['templates'][$key]) && trim((string) $config['templates'][$key]) !== '') {
        $tpl = $config['templates'][$key];
    } elseif (isset($config['templates']['debt_created']) && trim((string) $config['templates']['debt_created']) !== '') {
        $tpl = $config['templates']['debt_created'];
    }
    if ($tpl !== '') {
        return tpl_fill($tpl, array(
            'name' => $row['name'],
            'amount' => $amount,
            'month' => $month,
            'notes' => $notes,
            'debt' => $debt,
        ));
    }
    $msg = "مرحباً {$row['name']}\nتم تسجيل دين بمبلغ {$amount}";
    if ($month !== '') {
        $msg .= "\nعن: {$month}";
    }
    if ($notes !== '') {
        $msg .= "\n{$notes}";
    }
    return $msg;
}

/**
 * رسالة الأيام المتبقية (+ سطر الدين إن وُجد)
 * $row: name, days, package?, debt_total?
 */
function days_left_message($row, $config)
{
    $currency = isset($config['currency']) ? $config['currency'] : 'د.ع';
    $days = isset($row['days']) ? (int) $row['days'] : 0;
    $debtTotal = isset($row['debt_total']) ? (float) $row['debt_total'] : 0;
    $debtFmt = $debtTotal > 0 ? money_format_iqd($debtTotal, $currency) : '';
    $package = isset($row['package']) ? (string) $row['package'] : '';
    $key = function_exists('wa_case_template_key') ? wa_case_template_key($config, 'days_left') : 'days_left';
    if (!wa_template_is_on($config, $key)) {
        return '';
    }
    $tpl = '';
    if (isset($config['templates'][$key]) && trim((string) $config['templates'][$key]) !== '') {
        $tpl = $config['templates'][$key];
    } elseif (isset($config['templates']['days_left']) && trim((string) $config['templates']['days_left']) !== '') {
        $tpl = $config['templates']['days_left'];
    }
    if ($tpl !== '') {
        $msg = tpl_fill($tpl, array(
            'name' => $row['name'],
            'days' => (string) $days,
            'package' => $package,
            'debt' => $debtFmt,
        ));
    } else {
        $msg = 'السلام عليكم ' . $row['name'] . "\nتبقى لديك " . $days . ' يوم على الاشتراك';
        if ($package !== '') {
            $msg .= ' (' . $package . ')';
        }
    }
    // إذا القالب ما فيه {debt} والدين موجود — نضيف سطر الدين
    if ($debtTotal > 0 && strpos($msg, $debtFmt) === false) {
        $msg .= "\nعليك دين بمبلغ " . $debtFmt;
    }
    return $msg;
}

/**
 * رسالة تأخر التسديد بعد أيام من التفعيل
 * $row: name, days_passed, debt_total, package?
 */
function unpaid_overdue_message($row, $config)
{
    $currency = isset($config['currency']) ? $config['currency'] : 'د.ع';
    $daysPassed = isset($row['days_passed']) ? (int) $row['days_passed'] : 0;
    $debtTotal = isset($row['debt_total']) ? (float) $row['debt_total'] : 0;
    $debtFmt = money_format_iqd($debtTotal, $currency);
    $package = isset($row['package']) ? (string) $row['package'] : '';
    $key = function_exists('wa_case_template_key') ? wa_case_template_key($config, 'unpaid_overdue') : 'unpaid_overdue';
    if (!wa_template_is_on($config, $key)) {
        return '';
    }
    $tpl = '';
    if (isset($config['templates'][$key]) && trim((string) $config['templates'][$key]) !== '') {
        $tpl = $config['templates'][$key];
    } elseif (isset($config['templates']['unpaid_overdue']) && trim((string) $config['templates']['unpaid_overdue']) !== '') {
        $tpl = $config['templates']['unpaid_overdue'];
    }
    if ($tpl !== '') {
        return tpl_fill($tpl, array(
            'name' => $row['name'],
            'days_passed' => (string) $daysPassed,
            'debt' => $debtFmt,
            'amount' => $debtFmt,
            'package' => $package,
        ));
    }
    return 'السلام عليكم ' . $row['name'] . "\n"
        . 'مضى على تفعيل خطك ' . $daysPassed . " أيام\n"
        . 'يرجى تسديد الديون البالغة ' . $debtFmt . "\n"
        . 'وبعكسه سيتم إيقاف الخدمة';
}

function unpaid_remind_after_days($config)
{
    if (isset($config['unpaid_remind_after_days'])) {
        return max(1, (int) $config['unpaid_remind_after_days']);
    }
    return 7;
}

/** أيام مضت منذ تاريخ التفعيل (من يوم التفعيل) */
function days_since_date($dateYmd)
{
    $start = strtotime(date('Y-m-d', strtotime($dateYmd)));
    $today = strtotime(date('Y-m-d'));
    if ($start === false || $today === false) {
        return 0;
    }
    return (int) floor(($today - $start) / 86400);
}

function payment_message($row, $config)
{
    $currency = isset($config['currency']) ? $config['currency'] : 'د.ع';
    $amount = money_format_iqd($row['amount'], $currency);
    if (!empty($row['about'])) {
        $month = trim((string) $row['about']);
    } elseif (function_exists('invoice_debt_label')) {
        $month = invoice_debt_label($row);
    } else {
        $month = month_short_label(isset($row['month_label']) ? $row['month_label'] : '');
        $notes = isset($row['notes']) ? trim((string) $row['notes']) : '';
        if ($notes !== '' && (empty($row['month_label']) || !preg_match('/^\d{4}-\d{1,2}$/', (string) $row['month_label']))) {
            $month .= ' — ' . $notes;
        }
    }
    $remaining = isset($row['remaining']) ? money_format_iqd($row['remaining'], $currency) : '';
    $hasRemaining = array_key_exists('remaining', $row);
    $key = function_exists('wa_case_template_key') ? wa_case_template_key($config, 'payment_ok') : 'payment_ok';
    if (!wa_template_is_on($config, $key)) {
        return '';
    }
    $tpl = '';
    if (isset($config['templates'][$key]) && trim((string) $config['templates'][$key]) !== '') {
        $tpl = $config['templates'][$key];
    } elseif (isset($config['templates']['payment_ok']) && trim((string) $config['templates']['payment_ok']) !== '') {
        $tpl = $config['templates']['payment_ok'];
    }
    if ($tpl !== '') {
        $msg = tpl_fill($tpl, array(
            'name' => $row['name'],
            'amount' => $amount,
            'month' => $month,
            'debt' => $amount,
            'remaining' => $remaining,
        ));
        if (strpos($tpl, '{amount}') === false && strpos($tpl, '{debt}') === false) {
            $msg .= "\nتم استلام مبلغ {$amount}";
        }
        if ($hasRemaining && strpos($tpl, '{remaining}') === false) {
            $msg .= "\nالمتبقي عليك: {$remaining}";
        }
        return $msg;
    }
    $msg = "مرحباً {$row['name']}\nتم استلام مبلغ {$amount}\nعن: {$month}";
    if ($hasRemaining) {
        $msg .= "\nالمتبقي عليك: {$remaining}";
    } else {
        $msg .= "\nشكراً لتسديدك.";
    }
    return $msg;
}

/**
 * إشعار تشغيل خدمة التفعيل التلقائي للمشترك.
 * $row: name, username?, package?/service_name?
 */
function auto_activate_on_message($row, $config)
{
    $row = is_array($row) ? $row : array();
    $name = isset($row['name']) ? (string) $row['name'] : '';
    $username = isset($row['username']) ? (string) $row['username'] : '';
    $package = '';
    if (!empty($row['package'])) {
        $package = (string) $row['package'];
    } elseif (!empty($row['service_name'])) {
        $package = (string) $row['service_name'];
    }
    $key = function_exists('wa_case_template_key') ? wa_case_template_key($config, 'auto_activate_on') : 'auto_activate_on';
    if ($key === '' || (function_exists('wa_template_is_on') && !wa_template_is_on($config, $key))) {
        return '';
    }
    $tpl = '';
    if ($key !== '' && isset($config['templates'][$key]) && trim((string) $config['templates'][$key]) !== '') {
        $tpl = (string) $config['templates'][$key];
    } elseif (isset($config['templates']['auto_activate_on']) && trim((string) $config['templates']['auto_activate_on']) !== '') {
        $tpl = (string) $config['templates']['auto_activate_on'];
    }
    if ($tpl !== '') {
        return function_exists('tpl_fill')
            ? tpl_fill($tpl, array(
                'name' => $name,
                'username' => $username,
                'package' => $package,
            ))
            : $tpl;
    }
    $msg = 'مرحباً ' . $name . "\nتم تفعيل خدمة التفعيل التلقائي لخطك\nنتمنى لك تجربة مميزة";
    return $msg;
}

/**
 * رسالة قرب انتهاء الاشتراك (تلقائي)
 * $row: name, days, package, from?, to?
 */
function expiry_soon_message($row, $config)
{
    $package = isset($row['package']) ? (string) $row['package'] : '';
    $days = isset($row['days']) ? (int) $row['days'] : 0;
    $from = isset($row['from']) ? (string) $row['from'] : '';
    $to = isset($row['to']) ? (string) $row['to'] : '';
    $key = function_exists('wa_case_template_key') ? wa_case_template_key($config, 'expiry_soon') : 'expiry_soon';
    if (!wa_template_is_on($config, $key)) {
        return '';
    }
    $tpl = '';
    if (isset($config['templates'][$key]) && trim((string) $config['templates'][$key]) !== '') {
        $tpl = $config['templates'][$key];
    } elseif (isset($config['templates']['expiry_soon']) && trim((string) $config['templates']['expiry_soon']) !== '') {
        $tpl = $config['templates']['expiry_soon'];
    }
    if ($tpl !== '') {
        return tpl_fill($tpl, array(
            'name' => $row['name'],
            'days' => (string) $days,
            'package' => $package,
            'from' => $from,
            'to' => $to,
        ));
    }
    $msg = 'السلام عليكم ' . $row['name'] . "\nتبقى لديك " . $days . ' يوم على الاشتراك';
    if ($package !== '') {
        $msg .= ' (' . $package . ')';
    }
    if ($to !== '') {
        $msg .= "\nينتهي بتاريخ " . $to;
    }
    $msg .= "\nيرجى التجديد لتجنب انقطاع الخدمة";
    return $msg;
}

function ensure_subscription_expiry_remind_column($pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $chk = $pdo->query("SHOW COLUMNS FROM subscriptions LIKE 'expiry_remind_for_end'");
        if (!$chk || !$chk->fetch()) {
            $pdo->exec('ALTER TABLE subscriptions ADD COLUMN expiry_remind_for_end DATE NULL DEFAULT NULL');
        }
    } catch (Exception $e) {
        // ignore
    }
    try {
        $chkDay = $pdo->query("SHOW COLUMNS FROM subscriptions LIKE 'expiry_remind_last_on'");
        if (!$chkDay || !$chkDay->fetch()) {
            $pdo->exec('ALTER TABLE subscriptions ADD COLUMN expiry_remind_last_on DATE NULL DEFAULT NULL');
        }
    } catch (Exception $e) {
        // ignore
    }
}

function ensure_sas_expiry_remind_column($pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if (function_exists('ensure_sas_users_cache_table')) {
        try {
            ensure_sas_users_cache_table($pdo);
        } catch (Exception $e) {
            // ignore
        }
    }
    try {
        $chk = $pdo->query("SHOW COLUMNS FROM sas_users_cache LIKE 'expiry_remind_for_expire'");
        if (!$chk || !$chk->fetch()) {
            $pdo->exec('ALTER TABLE sas_users_cache ADD COLUMN expiry_remind_for_expire DATE NULL DEFAULT NULL');
        }
    } catch (Exception $e) {
        // ignore
    }
    try {
        $chkDay = $pdo->query("SHOW COLUMNS FROM sas_users_cache LIKE 'expiry_remind_last_on'");
        if (!$chkDay || !$chkDay->fetch()) {
            $pdo->exec('ALTER TABLE sas_users_cache ADD COLUMN expiry_remind_last_on DATE NULL DEFAULT NULL');
        }
    } catch (Exception $e) {
        // ignore
    }
}

function expiry_remind_lock_name($key)
{
    return 'exr' . substr(sha1((string) $key), 0, 20);
}

function expiry_remind_lock($pdo, $key)
{
    if (!$pdo || $key === '') {
        return true;
    }
    try {
        $st = $pdo->query('SELECT GET_LOCK(' . $pdo->quote(expiry_remind_lock_name($key)) . ', 4) AS lk');
        $row = $st ? $st->fetch(PDO::FETCH_ASSOC) : null;
        return $row && isset($row['lk']) && (string) $row['lk'] === '1';
    } catch (Exception $e) {
        return true;
    }
}

function expiry_remind_unlock($pdo, $key)
{
    if (!$pdo || $key === '') {
        return;
    }
    try {
        $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote(expiry_remind_lock_name($key)) . ')');
    } catch (Exception $e) {
    }
}

function expiry_cache_has_mark($pdo, $username, $tenantId, $endDate)
{
    $username = trim((string) $username);
    $endDate = trim((string) $endDate);
    if ($username === '' || $endDate === '' || !$pdo) {
        return false;
    }
    $sql = 'SELECT expiry_remind_for_expire FROM sas_users_cache WHERE username = :u';
    $params = array(':u' => $username);
    if ((int) $tenantId > 0) {
        $sql .= ' AND tenant_id = :t';
        $params[':t'] = (int) $tenantId;
    }
    $sql .= ' LIMIT 1';
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $prev = $st->fetchColumn();
        return $prev !== false && $prev !== null && (string) $prev === $endDate;
    } catch (Exception $e) {
        return false;
    }
}

function expiry_remind_already($pdo, $phone, $subscriberId, $todayOnly = false)
{
    $phone = trim((string) $phone);
    if ($phone !== '' && function_exists('normalize_phone')) {
        $norm = normalize_phone($phone);
        if ($norm !== '') {
            $phone = $norm;
        }
    }
    $subscriberId = (int) $subscriberId;
    $parts = array();
    $params = array();
    if ($subscriberId > 0) {
        $parts[] = 'subscriber_id = :sid';
        $params[':sid'] = $subscriberId;
    }
    if ($phone !== '') {
        $parts[] = 'phone = :ph';
        $params[':ph'] = $phone;
    }
    if (!$parts) {
        return false;
    }
    $since = $todayOnly
        ? 'created_at >= CURDATE()'
        : 'created_at >= DATE_SUB(NOW(), INTERVAL 3 DAY)';
    $sql = 'SELECT id FROM message_logs
            WHERE success = 1
              AND message_type = \'expiry_auto\'
              AND ' . $since . '
              AND (' . implode(' OR ', $parts) . ')
            LIMIT 1';
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return (bool) $st->fetchColumn();
    } catch (Exception $e) {
        return false;
    }
}

function expiry_remind_waiting($pdo, $phone, $subscriberId)
{
    $phone = trim((string) $phone);
    if ($phone !== '' && function_exists('normalize_phone')) {
        $norm = normalize_phone($phone);
        if ($norm !== '') {
            $phone = $norm;
        }
    }
    $subscriberId = (int) $subscriberId;
    $parts = array();
    $params = array();
    if ($subscriberId > 0) {
        $parts[] = 'subscriber_id = :sid';
        $params[':sid'] = $subscriberId;
    }
    if ($phone !== '') {
        $parts[] = 'phone = :ph';
        $params[':ph'] = $phone;
    }
    if (!$parts) {
        return false;
    }
    $sql = 'SELECT id FROM message_logs
            WHERE success = 0
              AND message_type = \'expiry_auto\'
              AND created_at >= DATE_SUB(NOW(), INTERVAL 3 DAY)
              AND (' . implode(' OR ', $parts) . ')
            LIMIT 1';
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return (bool) $st->fetchColumn();
    } catch (Exception $e) {
        return false;
    }
}

function expiry_remind_mark($pdo, $username, $tenantId, $endDate, $subRowId, $subscriberId)
{
    $endDate = trim((string) $endDate);
    if ($endDate === '' || !$pdo) {
        return;
    }
    $username = trim((string) $username);
    $tenantId = (int) $tenantId;
    if ($username !== '') {
        try {
            $sql = 'UPDATE sas_users_cache SET expiry_remind_for_expire = :e WHERE username = :u';
            $params = array(':e' => $endDate, ':u' => $username);
            if ($tenantId > 0) {
                $sql .= ' AND tenant_id = :t';
                $params[':t'] = $tenantId;
            }
            $pdo->prepare($sql)->execute($params);
        } catch (Exception $e) {
        }
    }
    $subRowId = (int) $subRowId;
    if ($subRowId > 0) {
        try {
            $pdo->prepare('UPDATE subscriptions SET expiry_remind_for_end = :e WHERE id = :id')
                ->execute(array(':e' => $endDate, ':id' => $subRowId));
        } catch (Exception $e) {
        }
    }
    $subscriberId = (int) $subscriberId;
    if ($subscriberId > 0) {
        try {
            $pdo->prepare(
                'UPDATE subscriptions SET expiry_remind_for_end = end_date
                 WHERE subscriber_id = :sid AND status = \'active\'
                   AND end_date >= CURDATE()
                   AND (expiry_remind_for_end IS NULL OR expiry_remind_for_end <> end_date)'
            )->execute(array(':sid' => $subscriberId));
        } catch (Exception $e) {
        }
    }
}

function expiry_remind_claim($pdo, $username, $tenantId, $endDate, $subRowId)
{
    $claimed = false;
    $endDate = trim((string) $endDate);
    $username = trim((string) $username);
    $tenantId = (int) $tenantId;
    $subRowId = (int) $subRowId;
    if ($username !== '') {
        try {
            $sql = 'UPDATE sas_users_cache SET expiry_remind_for_expire = :e
                    WHERE username = :u
                      AND (expiry_remind_for_expire IS NULL OR expiry_remind_for_expire <> :e2)';
            $params = array(':e' => $endDate, ':e2' => $endDate, ':u' => $username);
            if ($tenantId > 0) {
                $sql .= ' AND tenant_id = :t';
                $params[':t'] = $tenantId;
            }
            $st = $pdo->prepare($sql);
            $st->execute($params);
            if ($st->rowCount() > 0) {
                $claimed = true;
            }
        } catch (Exception $e) {
        }
    }
    if ($subRowId > 0) {
        try {
            $st = $pdo->prepare(
                'UPDATE subscriptions SET expiry_remind_for_end = :e
                 WHERE id = :id AND (expiry_remind_for_end IS NULL OR expiry_remind_for_end <> :e2)'
            );
            $st->execute(array(':e' => $endDate, ':e2' => $endDate, ':id' => $subRowId));
            if ($st->rowCount() > 0) {
                $claimed = true;
            }
        } catch (Exception $e) {
        }
    }
    return $claimed;
}

function expiry_remind_repeat_on($config)
{
    return is_array($config) && !empty($config['expiry_auto_remind_repeat']);
}

function expiry_profile_key($name)
{
    $name = trim((string) $name);
    if ($name === '') {
        return '';
    }
    $name = preg_replace('/\s+/u', ' ', $name);
    if ($name === null) {
        $name = trim((string) $name);
    }
    if (function_exists('mb_strtolower')) {
        return mb_strtolower($name, 'UTF-8');
    }
    return strtolower($name);
}

function expiry_profile_list_clean($raw)
{
    $out = array();
    $seen = array();
    if (!is_array($raw)) {
        return $out;
    }
    foreach ($raw as $name) {
        $name = trim((string) $name);
        if ($name === '') {
            continue;
        }
        if (function_exists('mb_substr')) {
            $name = mb_substr($name, 0, 150, 'UTF-8');
        } elseif (strlen($name) > 150) {
            $name = substr($name, 0, 150);
        }
        $key = expiry_profile_key($name);
        if ($key === '' || isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = $name;
        if (count($out) >= 80) {
            break;
        }
    }
    return $out;
}

function expiry_daily_profile_map($config)
{
    $map = array();
    if (!is_array($config) || empty($config['expiry_auto_remind_profiles']) || !is_array($config['expiry_auto_remind_profiles'])) {
        return $map;
    }
    foreach ($config['expiry_auto_remind_profiles'] as $name) {
        $key = expiry_profile_key($name);
        if ($key !== '') {
            $map[$key] = true;
        }
    }
    return $map;
}

function expiry_name_is_extension($name)
{
    $key = expiry_profile_key($name);
    if ($key === '') {
        return false;
    }
    if (strpos($key, 'extend') !== false || strpos($key, 'تمديد') !== false) {
        return true;
    }
    if ($key === 'test' || $key === 'تست') {
        return true;
    }
    return false;
}

function expiry_remind_by($config)
{
    return (is_array($config) && isset($config['expiry_auto_remind_by']) && $config['expiry_auto_remind_by'] === 'service')
        ? 'service'
        : 'profile';
}

function expiry_extension_user_ids($pdo, $config, $tenantId, $wantMap)
{
    $ids = array();
    $tenantId = (int) $tenantId;
    if (!$pdo || $tenantId <= 0 || !is_array($wantMap) || !$wantMap) {
        return $ids;
    }
    $keys = array_keys($wantMap);
    sort($keys);
    $file = dirname(__DIR__) . '/storage/cache/expiry_ext_users_t' . $tenantId . '_' . md5(implode('|', $keys)) . '.json';
    if (is_file($file) && (time() - (int) @filemtime($file)) < 120) {
        $raw = json_decode((string) @file_get_contents($file), true);
        if (is_array($raw)) {
            foreach ($raw as $id) {
                $id = (int) $id;
                if ($id > 0) {
                    $ids[$id] = true;
                }
            }
            return $ids;
        }
    }
    if (!function_exists('sas_make_connector_for_tenant')) {
        return $ids;
    }
    try {
        $api = sas_make_connector_for_tenant($pdo, $config, $tenantId);
    } catch (Exception $e) {
        $api = null;
    }
    if (!$api || !method_exists($api, 'listActivationsPage')) {
        return $ids;
    }
    $seen = array();
    $cut = strtotime('-21 days');
    for ($page = 1; $page <= 12; $page++) {
        try {
            $rows = $api->listActivationsPage($page, 100);
        } catch (Exception $e) {
            break;
        }
        if (!is_array($rows) || !$rows) {
            break;
        }
        $old = false;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $uid = isset($row['user_id']) ? (int) $row['user_id'] : 0;
            if ($uid <= 0 || isset($seen[$uid])) {
                continue;
            }
            $seen[$uid] = true;
            $name = '';
            if (isset($row['profile_details']) && is_array($row['profile_details']) && !empty($row['profile_details']['name']) && !is_array($row['profile_details']['name'])) {
                $name = (string) $row['profile_details']['name'];
            }
            if (expiry_name_is_daily($wantMap, $name)) {
                $ids[$uid] = true;
            }
            if (!empty($row['created_at'])) {
                $ts = strtotime((string) $row['created_at']);
                if ($ts && $cut && $ts < $cut) {
                    $old = true;
                }
            }
        }
        if (count($rows) < 100 || $old) {
            break;
        }
    }
    @file_put_contents($file, json_encode(array_keys($ids)));
    return $ids;
}

function expiry_name_is_daily($map, $name)
{
    $key = expiry_profile_key($name);
    return $key !== '' && !empty($map[$key]);
}

function expiry_remind_claim_day($pdo, $username, $tenantId, $subRowId)
{
    $today = date('Y-m-d');
    $username = trim((string) $username);
    $tenantId = (int) $tenantId;
    $subRowId = (int) $subRowId;
    $claimed = false;
    if ($username !== '') {
        try {
            $sql = 'UPDATE sas_users_cache SET expiry_remind_last_on = :d
                    WHERE username = :u
                      AND (expiry_remind_last_on IS NULL OR expiry_remind_last_on < :d2)';
            $params = array(':d' => $today, ':d2' => $today, ':u' => $username);
            if ($tenantId > 0) {
                $sql .= ' AND tenant_id = :t';
                $params[':t'] = $tenantId;
            }
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $claimed = $st->rowCount() > 0;
        } catch (Exception $e) {
            $claimed = false;
        }
        if ($claimed && $subRowId > 0) {
            try {
                $pdo->prepare(
                    'UPDATE subscriptions SET expiry_remind_last_on = :d WHERE id = :id'
                )->execute(array(':d' => $today, ':id' => $subRowId));
            } catch (Exception $e) {
            }
        }
        return $claimed;
    }
    if ($subRowId > 0) {
        try {
            $st = $pdo->prepare(
                'UPDATE subscriptions SET expiry_remind_last_on = :d
                 WHERE id = :id AND (expiry_remind_last_on IS NULL OR expiry_remind_last_on < :d2)'
            );
            $st->execute(array(':d' => $today, ':d2' => $today, ':id' => $subRowId));
            return $st->rowCount() > 0;
        } catch (Exception $e) {
            return false;
        }
    }
    return false;
}

/**
 * إرسال تذكير لمن ينتهي اشتراكهم خلال N أيام
 * (اشتراكات محلية + تواريخ انتهاء كاش الساس)
 */
function run_expiry_soon_reminders($pdo, $config, $limit = 40)
{
    $out = array('sent' => 0, 'failed' => 0, 'skipped' => 0, 'checked' => 0);
    $repeat = expiry_remind_repeat_on($config);
    $normalOn = !empty($config['expiry_auto_remind_enabled']);
    if (!$normalOn && !$repeat) {
        return $out;
    }
    if (empty($config['whatsapp']['enabled'])) {
        return $out;
    }
    $expKey = function_exists('wa_case_template_key') ? wa_case_template_key($config, 'expiry_soon') : 'expiry_soon';
    if ($expKey !== '' && !wa_template_is_on($config, $expKey)) {
        return $out;
    }
    $daysN = isset($config['expiry_auto_remind_days']) ? (int) $config['expiry_auto_remind_days'] : 1;
    if ($daysN < 0) {
        $daysN = 0;
    }
    if ($daysN > 60) {
        $daysN = 60;
    }
    ensure_subscription_expiry_remind_column($pdo);
    ensure_sas_expiry_remind_column($pdo);
    try {
        $pdo->exec(
            "UPDATE subscriptions SET status = 'expired'
             WHERE status = 'active' AND end_date < CURDATE()"
        );
    } catch (Exception $e) {
        // ignore
    }

    $limit = max(1, (int) $limit);
    $doneUsers = array();
    $donePhones = array();
    $remindTid = 0;
    if (!empty($GLOBALS['schedule_tenant_id'])) {
        $remindTid = (int) $GLOBALS['schedule_tenant_id'];
    } elseif (function_exists('current_tenant_id')) {
        $remindTid = (int) current_tenant_id();
    }

    $dailyMap = expiry_daily_profile_map($config);
    $onceOn = !empty($config['expiry_auto_remind_once_enabled']);
    $onceDays = isset($config['expiry_auto_remind_once_days']) ? (int) $config['expiry_auto_remind_once_days'] : 1;
    if ($onceDays < 0) {
        $onceDays = 0;
    }
    if ($onceDays > 60) {
        $onceDays = 60;
    }
    $normalDays = $onceOn ? $onceDays : $daysN;
    $fetchDays = 0;
    if ($repeat && $daysN > $fetchDays) {
        $fetchDays = $daysN;
    }
    if ($normalOn && $normalDays > $fetchDays) {
        $fetchDays = $normalDays;
    }
    $todayMark = date('Y-m-d');

    // 1) تواريخ الانتهاء من كاش المشتركين
    $sasRows = array();
    if (function_exists('sas_list_expiring_rows')) {
        $sasRows = sas_list_expiring_rows($pdo, $fetchDays, $limit * 3);
    }
    $remindBy = expiry_remind_by($config);
    $extUsers = array();
    if ($repeat && $remindBy === 'service' && $dailyMap) {
        $extUsers = expiry_extension_user_ids($pdo, $config, $remindTid, $dailyMap);
    }
    if ($repeat && $remindBy === 'service' && $extUsers && $remindTid > 0) {
        $extIds = array();
        foreach ($extUsers as $extUid => $extOn) {
            $extUid = (int) $extUid;
            if ($extUid > 0) {
                $extIds[] = $extUid;
            }
        }
        $extSeen = array();
        foreach ($sasRows as $crow) {
            $seenName = isset($crow['username']) ? trim((string) $crow['username']) : '';
            if ($seenName !== '') {
                $extSeen[$seenName] = true;
            }
        }
        $extExtra = array();
        $extChunks = array_chunk($extIds, 300);
        foreach ($extChunks as $extChunk) {
            if (!$extChunk) {
                continue;
            }
            try {
                $stEx = $pdo->query(
                    'SELECT c.username, c.display_name, c.phone AS sas_phone, c.profile_name, c.expire_at,
                            c.local_subscriber_id, c.sas_user_id, c.parent_id, c.enabled,
                            s.id AS sub_id, s.name AS sub_name, s.phone AS sub_phone
                     FROM sas_users_cache c
                     LEFT JOIN subscribers s ON s.tenant_id = c.tenant_id AND s.id = c.local_subscriber_id
                     WHERE c.tenant_id = ' . (int) $remindTid . '
                       AND c.sas_user_id IN (' . implode(',', $extChunk) . ')
                       AND c.expire_at IS NOT NULL
                       AND DATE(c.expire_at) >= CURDATE()
                       AND DATE(c.expire_at) <= DATE_ADD(CURDATE(), INTERVAL ' . (int) $daysN . ' DAY)
                     ORDER BY c.expire_at ASC'
                );
                foreach ($stEx->fetchAll() as $crow) {
                    if (isset($crow['enabled']) && (int) $crow['enabled'] !== 1) {
                        continue;
                    }
                    $seenName = isset($crow['username']) ? trim((string) $crow['username']) : '';
                    if ($seenName === '' || isset($extSeen[$seenName])) {
                        continue;
                    }
                    $leftRaw = function_exists('sas_remaining_days') ? sas_remaining_days($crow['expire_at']) : '';
                    if ($leftRaw === '') {
                        continue;
                    }
                    $left = (int) $leftRaw;
                    if ($left < 0 || $left > $daysN) {
                        continue;
                    }
                    $crow['_days'] = $left;
                    $extSeen[$seenName] = true;
                    $extExtra[] = $crow;
                }
            } catch (Exception $e) {
            }
        }
        if ($extExtra) {
            $sasRows = array_merge($extExtra, $sasRows);
        }
    }
    // صفّي من تذكّروا مسبقاً لنفس تاريخ الانتهاء
    $sasFiltered = array();
    foreach ($sasRows as $crow) {
        $u = isset($crow['username']) ? trim((string) $crow['username']) : '';
        if ($u === '') {
            continue;
        }
        $leftDays = isset($crow['_days']) ? (int) $crow['_days'] : 0;
        $sasUid = isset($crow['sas_user_id']) ? (int) $crow['sas_user_id'] : 0;
        if ($remindBy === 'service') {
            $inRepeatSet = $repeat && $sasUid > 0 && !empty($extUsers[$sasUid]);
        } else {
            $matchName = isset($crow['profile_name']) ? $crow['profile_name'] : '';
            $inRepeatSet = $repeat && expiry_name_is_daily($dailyMap, $matchName);
        }
        if ($inRepeatSet) {
            if ($leftDays > $daysN) {
                continue;
            }
            $rowDaily = true;
        } elseif ($normalOn) {
            if ($leftDays > $normalDays) {
                continue;
            }
            $rowDaily = false;
        } else {
            continue;
        }
        $crow['_daily'] = $rowDaily ? 1 : 0;
        try {
            $markCol = $rowDaily ? 'expiry_remind_last_on' : 'expiry_remind_for_expire';
            $prevSql = 'SELECT ' . $markCol . ' FROM sas_users_cache WHERE username = :u';
            $prevParams = array(':u' => $u);
            if ($remindTid > 0) {
                $prevSql .= ' AND tenant_id = :t';
                $prevParams[':t'] = $remindTid;
            }
            $prevSql .= ' LIMIT 1';
            $stR = $pdo->prepare($prevSql);
            $stR->execute($prevParams);
            $prev = $stR->fetchColumn();
            $endDate = date('Y-m-d', strtotime((string) $crow['expire_at']));
            $blockOn = $rowDaily ? $todayMark : $endDate;
            if ($prev !== false && $prev !== null && (string) $prev === $blockOn) {
                continue;
            }
        } catch (Exception $e) {
            // ignore
        }
        $crow['subscriber_id'] = isset($crow['sub_id']) ? (int) $crow['sub_id'] : 0;
        $sasFiltered[] = $crow;
        if (count($sasFiltered) >= $limit) {
            break;
        }
    }
    $sasRows = $sasFiltered;

    foreach ($sasRows as $crow) {
        if ($out['sent'] + $out['failed'] + $out['skipped'] >= $limit) {
            break;
        }
        $username = isset($crow['username']) ? trim((string) $crow['username']) : '';
        if ($username === '' || isset($doneUsers[$username])) {
            continue;
        }
        $dailyNow = !empty($crow['_daily']);
        $out['checked']++;
        $sid = isset($crow['subscriber_id']) ? (int) $crow['subscriber_id'] : 0;
        if ($sid <= 0 && !empty($crow['local_subscriber_id'])) {
            $sid = (int) $crow['local_subscriber_id'];
        }
        if ($sid <= 0 && function_exists('sas_cache_ensure_local')) {
            list($sid, $errLink) = sas_cache_ensure_local($pdo, $config, $crow);
            $sid = (int) $sid;
        }
        if ($sid <= 0) {
            $out['skipped']++;
            continue;
        }
        $name = '';
        if (!empty($crow['sub_name'])) {
            $name = (string) $crow['sub_name'];
        } elseif (!empty($crow['display_name'])) {
            $name = (string) $crow['display_name'];
        } else {
            $name = $username;
        }
        $phone = '';
        if (function_exists('phone_first_valid')) {
            $phone = phone_first_valid(array(
                isset($crow['sas_phone']) ? $crow['sas_phone'] : '',
                isset($crow['sub_phone']) ? $crow['sub_phone'] : '',
            ));
        }
        if ($phone === '' && function_exists('subscriber_whatsapp_phone')) {
            $phone = subscriber_whatsapp_phone($pdo, $sid, '');
        }
        if ($phone === '') {
            try {
                $stPh = $pdo->prepare('SELECT phone FROM subscribers WHERE id = :id LIMIT 1');
                $stPh->execute(array(':id' => $sid));
                $phone = (string) $stPh->fetchColumn();
            } catch (Exception $e) {
                $phone = '';
            }
        }
        if ($phone !== '' && function_exists('normalize_phone')) {
            $normPhone = normalize_phone($phone);
            if ($normPhone !== '') {
                $phone = $normPhone;
            }
        }
        if ($phone === '' || (function_exists('phone_is_placeholder') && phone_is_placeholder($phone))) {
            $out['skipped']++;
            continue;
        }
        $endDate = date('Y-m-d', strtotime((string) $crow['expire_at']));
        $waSession = whatsapp_session_for_subscriber($pdo, $sid, isset($crow['parent_id']) ? (int) $crow['parent_id'] : 0);
        if ($waSession === '' && $remindTid > 0) {
            $waFallback = whatsapp_session_for_tenant($pdo, $remindTid);
            $waFallbackUser = whatsapp_session_user_id($waFallback);
            if ($waFallbackUser > 0 && whatsapp_audience_allows($pdo, $waFallbackUser, 'subscribers')) {
                $waSession = $waFallback;
            }
        }
        if ($waSession === '') {
            $out['skipped']++;
            continue;
        }
        if (isset($donePhones[$phone])) {
            if ($dailyNow) {
                expiry_remind_claim_day($pdo, $username, $remindTid, 0);
            } else {
                expiry_remind_mark($pdo, $username, $remindTid, $endDate, 0, $sid);
            }
            $doneUsers[$username] = true;
            $out['skipped']++;
            continue;
        }
        if (!expiry_remind_lock($pdo, $phone)) {
            $out['skipped']++;
            continue;
        }
        $sasHeld = $dailyNow
            ? (expiry_remind_already($pdo, $phone, $sid, true) || !expiry_remind_claim_day($pdo, $username, $remindTid, 0))
            : (expiry_remind_already($pdo, $phone, $sid) || !expiry_remind_claim($pdo, $username, $remindTid, $endDate, 0));
        if ($sasHeld) {
            if (!$dailyNow) {
                expiry_remind_mark($pdo, $username, $remindTid, $endDate, 0, $sid);
            }
            expiry_remind_unlock($pdo, $phone);
            $doneUsers[$username] = true;
            $donePhones[$phone] = true;
            $out['skipped']++;
            continue;
        }
        if (function_exists('wa_known_no_whatsapp') && wa_known_no_whatsapp($pdo, $sid, $phone)) {
            if (!$dailyNow) {
                expiry_remind_mark($pdo, $username, $remindTid, $endDate, 0, $sid);
            }
            expiry_remind_unlock($pdo, $phone);
            $doneUsers[$username] = true;
            $donePhones[$phone] = true;
            $out['skipped']++;
            continue;
        }
        $startDate = date('Y-m-d', strtotime($endDate . ' -30 days'));
        $info = subscription_days_info($startDate, $endDate);
        $pkg = isset($crow['profile_name']) ? (string) $crow['profile_name'] : '';
        $body = expiry_soon_message(array(
            'name' => $name,
            'days' => isset($crow['_days']) ? (int) $crow['_days'] : (int) $info['left'],
            'package' => $pkg,
            'from' => $startDate,
            'to' => $endDate,
        ), $config);
        $result = whatsapp_send($config, $phone, $body, 'expiry_auto', $waSession);
        if (!is_array($result)) {
            $result = array('success' => false, 'skipped' => true);
        }
        $result['type'] = 'expiry_auto';
        if (empty($result['skipped']) || !expiry_remind_waiting($pdo, $phone, $sid)) {
            log_message($pdo, $sid, $result);
        }
        expiry_remind_unlock($pdo, $phone);
        $doneUsers[$username] = true;
        $donePhones[$phone] = true;
        if (!empty($result['success'])) {
            if (!$dailyNow) {
                expiry_remind_mark($pdo, $username, $remindTid, $endDate, 0, $sid);
            }
            $out['sent']++;
            usleep(700000);
        } elseif (!empty($result['skipped'])) {
            $out['skipped']++;
        } else {
            $out['failed']++;
            usleep(150000);
        }
    }

    // 2) اشتراكات محلية بدون ربط ساس (أو بدون صف كاش)
    $remain = $limit - (int) $out['sent'] - (int) $out['failed'] - (int) $out['skipped'];
    if ($remain < 1) {
        $remain = 0;
    }
    if ($remain > 0) {
        $tenantSql = ($remindTid > 0) ? (' AND s.tenant_id = ' . (int) $remindTid) : '';
        $localDays = $repeat ? $fetchDays : $daysN;
        $onceGate = $repeat
            ? '((sub.expiry_remind_last_on IS NULL OR sub.expiry_remind_last_on < CURDATE()) OR (sub.expiry_remind_for_end IS NULL OR sub.expiry_remind_for_end <> sub.end_date))'
            : '(sub.expiry_remind_for_end IS NULL OR sub.expiry_remind_for_end <> sub.end_date)';
        $sql = 'SELECT sub.id AS sub_id, sub.subscriber_id, sub.service_name, sub.start_date, sub.end_date,
                       s.name, s.phone, s.sas_username
                FROM subscriptions sub
                JOIN subscribers s ON s.id = sub.subscriber_id
                WHERE sub.status = \'active\'
                  AND sub.end_date >= CURDATE()
                  AND sub.end_date <= DATE_ADD(CURDATE(), INTERVAL ' . (int) $localDays . ' DAY)
                  AND ' . $onceGate . $tenantSql . '
                ORDER BY sub.end_date ASC
                LIMIT ' . (int) $remain;
        try {
            $rows = $pdo->query($sql)->fetchAll();
        } catch (Exception $e) {
            $rows = array();
        }
        foreach ($rows as $row) {
            $u = isset($row['sas_username']) ? trim((string) $row['sas_username']) : '';
            if ($u !== '' && isset($doneUsers[$u])) {
                continue;
            }
            $out['checked']++;
            $info = subscription_days_info($row['start_date'], $row['end_date']);
            $leftLocal = (int) $info['left'];
            $profileName = '';
            $sasUid = 0;
            if ($u !== '' && $remindTid > 0) {
                try {
                    $stPn = $pdo->prepare(
                        'SELECT profile_name, sas_user_id FROM sas_users_cache
                         WHERE username = :u AND tenant_id = :t
                         LIMIT 1'
                    );
                    $stPn->execute(array(':u' => $u, ':t' => $remindTid));
                    $pnRow = $stPn->fetch(PDO::FETCH_ASSOC);
                    if (is_array($pnRow)) {
                        $profileName = isset($pnRow['profile_name']) ? (string) $pnRow['profile_name'] : '';
                        $sasUid = isset($pnRow['sas_user_id']) ? (int) $pnRow['sas_user_id'] : 0;
                    }
                } catch (Exception $e) {
                }
            }
            if ($remindBy === 'service') {
                $inRepeatSet = $repeat && $sasUid > 0 && !empty($extUsers[$sasUid]);
            } else {
                $inRepeatSet = $repeat && expiry_name_is_daily($dailyMap, $profileName);
            }
            if ($inRepeatSet) {
                if ($leftLocal > $daysN) {
                    continue;
                }
                $dailyNow = true;
            } elseif ($normalOn) {
                if ($leftLocal > $normalDays) {
                    continue;
                }
                $dailyNow = false;
            } else {
                continue;
            }
            $body = expiry_soon_message(array(
                'name' => $row['name'],
                'days' => (int) $info['left'],
                'package' => $row['service_name'],
                'from' => $row['start_date'],
                'to' => $row['end_date'],
            ), $config);
            $waSession = whatsapp_session_for_subscriber($pdo, (int) $row['subscriber_id'], 0);
            if ($waSession === '' && $remindTid > 0) {
                $waFallback = whatsapp_session_for_tenant($pdo, $remindTid);
                $waFallbackUser = whatsapp_session_user_id($waFallback);
                if ($waFallbackUser > 0 && whatsapp_audience_allows($pdo, $waFallbackUser, 'subscribers')) {
                    $waSession = $waFallback;
                }
            }
            if ($waSession === '') {
                $out['skipped']++;
                continue;
            }
            $localPhone = isset($row['phone']) ? trim((string) $row['phone']) : '';
            if ($localPhone !== '' && function_exists('normalize_phone')) {
                $normLocal = normalize_phone($localPhone);
                if ($normLocal !== '') {
                    $localPhone = $normLocal;
                }
            }
            if ($localPhone !== '' && isset($donePhones[$localPhone])) {
                if ($dailyNow) {
                    expiry_remind_claim_day($pdo, $u, $remindTid, (int) $row['sub_id']);
                } else {
                    expiry_remind_mark($pdo, $u, $remindTid, (string) $row['end_date'], (int) $row['sub_id'], (int) $row['subscriber_id']);
                }
                $out['skipped']++;
                continue;
            }
            $lockKey = $localPhone !== '' ? $localPhone : ('s' . (int) $row['subscriber_id']);
            if (!expiry_remind_lock($pdo, $lockKey)) {
                $out['skipped']++;
                continue;
            }
            $localHeld = $dailyNow
                ? (expiry_remind_already($pdo, $localPhone, (int) $row['subscriber_id'], true)
                    || !expiry_remind_claim_day($pdo, $u, $remindTid, (int) $row['sub_id']))
                : (expiry_cache_has_mark($pdo, $u, $remindTid, (string) $row['end_date'])
                    || expiry_remind_already($pdo, $localPhone, (int) $row['subscriber_id'])
                    || !expiry_remind_claim($pdo, $u, $remindTid, (string) $row['end_date'], (int) $row['sub_id']));
            if ($localHeld) {
                if (!$dailyNow) {
                    expiry_remind_mark($pdo, $u, $remindTid, (string) $row['end_date'], (int) $row['sub_id'], (int) $row['subscriber_id']);
                }
                expiry_remind_unlock($pdo, $lockKey);
                if ($localPhone !== '') {
                    $donePhones[$localPhone] = true;
                }
                $out['skipped']++;
                continue;
            }
            if (function_exists('wa_known_no_whatsapp') && wa_known_no_whatsapp($pdo, (int) $row['subscriber_id'], $localPhone !== '' ? $localPhone : (isset($row['phone']) ? $row['phone'] : ''))) {
                if (!$dailyNow) {
                    expiry_remind_mark($pdo, $u, $remindTid, (string) $row['end_date'], (int) $row['sub_id'], (int) $row['subscriber_id']);
                }
                expiry_remind_unlock($pdo, $lockKey);
                if ($u !== '') {
                    $doneUsers[$u] = true;
                }
                if ($localPhone !== '') {
                    $donePhones[$localPhone] = true;
                }
                $out['skipped']++;
                continue;
            }
            $result = whatsapp_send($config, $row['phone'], $body, 'expiry_auto', $waSession);
            if (!is_array($result)) {
                $result = array('success' => false, 'skipped' => true);
            }
            $result['type'] = 'expiry_auto';
            if (empty($result['skipped']) || !expiry_remind_waiting($pdo, $localPhone, (int) $row['subscriber_id'])) {
                log_message($pdo, (int) $row['subscriber_id'], $result);
            }
            expiry_remind_unlock($pdo, $lockKey);
            if ($u !== '') {
                $doneUsers[$u] = true;
            }
            if ($localPhone !== '') {
                $donePhones[$localPhone] = true;
            }
            if (!empty($result['success'])) {
                if (!$dailyNow) {
                    expiry_remind_mark($pdo, $u, $remindTid, (string) $row['end_date'], (int) $row['sub_id'], (int) $row['subscriber_id']);
                }
                $out['sent']++;
                usleep(700000);
            } elseif (!empty($result['skipped'])) {
                $out['skipped']++;
            } else {
                $out['failed']++;
                usleep(150000);
            }
        }
    }
    return $out;
}

/** تشغيل خفيف من الواجهة (تذكير انتهاء + قطع) بدون كرون */
function maybe_run_expiry_auto_reminders($pdo, $config)
{
    if (function_exists('maybe_run_auto_schedule_jobs')) {
        maybe_run_auto_schedule_jobs($pdo, $config);
        return;
    }
    if (empty($config['expiry_auto_remind_enabled']) && !expiry_remind_repeat_on($config)) {
        return;
    }
    $lock = __DIR__ . '/../config/expiry_auto_remind.lock';
    $now = time();
    if (is_file($lock)) {
        $prev = (int) trim((string) @file_get_contents($lock));
        if ($prev > 0 && ($now - $prev) < 180) {
            return;
        }
    }
    @file_put_contents($lock, (string) $now);
    @run_expiry_soon_reminders($pdo, $config, 20);
}

/**
 * تشغيل تلقائي للتذكير والقطع + تحديث بيانات الانتهاء أثناء استخدام اللوحة.
 */
function maybe_run_auto_schedule_jobs($pdo, $config)
{
    $lockTid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    if ($lockTid <= 0) {
        $lockTid = 1;
    }
    if (function_exists('schedule_settings_for_tenant') && function_exists('schedule_config_with_tenant')) {
        try {
            $schedNow = schedule_settings_for_tenant($pdo, $lockTid);
            $config = schedule_config_with_tenant($config, $schedNow);
        } catch (Exception $e) {
        }
    }
    $lock = __DIR__ . '/../config/auto_schedule_t' . $lockTid . '.lock';
    $now = time();
    if (is_file($lock)) {
        $prev = (int) trim((string) @file_get_contents($lock));
        if ($prev > 0 && ($now - $prev) < 120) {
            return;
        }
    }
    @file_put_contents($lock, (string) $now);

    if ((!empty($config['expiry_auto_remind_enabled']) || !empty($config['expiry_auto_remind_repeat'])) && function_exists('run_expiry_soon_reminders')) {
        try {
            @run_expiry_soon_reminders($pdo, $config, 20);
        } catch (Exception $e) {
            // ignore
        }
    }
    if (!empty($config['schedule_cut_enabled']) && function_exists('run_schedule_debt_cuts')) {
        try {
            @run_schedule_debt_cuts($pdo, $config, 40);
        } catch (Exception $e) {
            // ignore
        }
    }
}
