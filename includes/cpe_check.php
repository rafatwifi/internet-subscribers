<?php

function cpe_check_ensure($pdo)
{
    if (!$pdo) {
        return;
    }
    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS subscriber_cpe (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT UNSIGNED NOT NULL,
                username VARCHAR(80) NOT NULL,
                kind VARCHAR(16) NOT NULL DEFAULT "ubnt",
                user_custom VARCHAR(80) NOT NULL DEFAULT "",
                pass_custom VARCHAR(80) NOT NULL DEFAULT "",
                eth_mbps SMALLINT NULL DEFAULT NULL,
                dev_uptime INT UNSIGNED NULL DEFAULT NULL,
                user_uptime INT UNSIGNED NULL DEFAULT NULL,
                gap_sec INT NULL DEFAULT NULL,
                link_warn TINYINT(1) NOT NULL DEFAULT 0,
                uptime_warn TINYINT(1) NOT NULL DEFAULT 0,
                login_ok TINYINT(1) NOT NULL DEFAULT 0,
                last_error VARCHAR(80) NOT NULL DEFAULT "",
                last_check_at DATETIME NULL DEFAULT NULL,
                updated_at DATETIME NULL DEFAULT NULL,
                UNIQUE KEY uq_cpe_user (tenant_id, username)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    } catch (Exception $e) {
    }
    try {
        $cols = $pdo->query('SHOW COLUMNS FROM subscriber_cpe LIKE "user_custom"')->fetchAll();
        if (!$cols) {
            $pdo->exec('ALTER TABLE subscriber_cpe ADD COLUMN user_custom VARCHAR(80) NOT NULL DEFAULT "" AFTER kind');
        }
    } catch (Exception $e) {
    }
    try {
        $cols = $pdo->query('SHOW COLUMNS FROM subscriber_cpe LIKE "pass_extra"')->fetchAll();
        if (!$cols) {
            $pdo->exec('ALTER TABLE subscriber_cpe ADD COLUMN pass_extra TEXT NULL AFTER pass_custom');
        }
    } catch (Exception $e) {
    }
    try {
        $cols = $pdo->query('SHOW COLUMNS FROM subscriber_cpe LIKE "resolved_at"')->fetchAll();
        if (!$cols) {
            $pdo->exec('ALTER TABLE subscriber_cpe ADD COLUMN resolved_at DATETIME NULL DEFAULT NULL AFTER last_error');
        }
    } catch (Exception $e) {
    }
    try {
        $cols = $pdo->query('SHOW COLUMNS FROM subscriber_cpe LIKE "fix_gap_sec"')->fetchAll();
        if (!$cols) {
            $pdo->exec('ALTER TABLE subscriber_cpe ADD COLUMN fix_gap_sec INT NULL DEFAULT NULL AFTER resolved_at');
        }
    } catch (Exception $e) {
    }
    try {
        $cols = $pdo->query('SHOW COLUMNS FROM subscriber_cpe LIKE "fix_ratio_bp"')->fetchAll();
        if (!$cols) {
            $pdo->exec('ALTER TABLE subscriber_cpe ADD COLUMN fix_ratio_bp INT NULL DEFAULT NULL AFTER fix_gap_sec');
        }
    } catch (Exception $e) {
    }
    try {
        $cols = $pdo->query('SHOW COLUMNS FROM subscriber_cpe LIKE "eth_had_10"')->fetchAll();
        if (!$cols) {
            $pdo->exec('ALTER TABLE subscriber_cpe ADD COLUMN eth_had_10 TINYINT(1) NOT NULL DEFAULT 0 AFTER eth_mbps');
        }
    } catch (Exception $e) {
    }
    try {
        $cols = $pdo->query('SHOW COLUMNS FROM subscriber_cpe LIKE "eth_session"')->fetchAll();
        if (!$cols) {
            $pdo->exec('ALTER TABLE subscriber_cpe ADD COLUMN eth_session DATETIME NULL DEFAULT NULL AFTER eth_had_10');
        }
    } catch (Exception $e) {
    }
    try {
        $cols = $pdo->query('SHOW COLUMNS FROM subscriber_cpe LIKE "kind_session"')->fetchAll();
        if (!$cols) {
            $pdo->exec('ALTER TABLE subscriber_cpe ADD COLUMN kind_session VARCHAR(32) NOT NULL DEFAULT "" AFTER kind');
        }
    } catch (Exception $e) {
    }
    // باسورد أجهزة المشتركين يخص كل وكالة (tenant) — مو settings عام
    cpe_agency_creds_ensure($pdo);
}

/**
 * فرق ابتائم أقل حساسية:
 * مثال المرجع: برج 1 ساعة / جلسة 15 دقيقة → نسبة 0.25
 * تحذير فقط إذا ابتايم الجهاز ≥ ساعة والجلسة أقل من ربع ابتايم الجهاز
 * (أي فجوة مطلقة ≥ 45 دقيقة تقريباً عند ساعة جهاز).
 */
function cpe_gap_is_warn($devUp, $userUp)
{
    $devUp = (int) $devUp;
    $userUp = (int) $userUp;
    if ($devUp < 3600) {
        return false;
    }
    // نسبة المرجع: 15 دقيقة جلسة لكل ساعة جهاز → user/dev ≤ 15/60
    // مثال: برج 3600ث ويوزر 900ث = تحذير
    if (($userUp * 60) <= ($devUp * 15)) {
        return true;
    }
    return false;
}

function cpe_gap_abs($devUp, $userUp)
{
    return abs((int) $devUp - (int) $userUp);
}

/** نسبة جلسة المشترك من ابتائم الجهاز، بوحدة 1/10000. أعلى = أقرب. */
function cpe_gap_ratio_bp($devUp, $userUp)
{
    $devUp = (int) $devUp;
    $userUp = (int) $userUp;
    if ($devUp <= 0) {
        return null;
    }
    if ($userUp < 0) {
        $userUp = 0;
    }
    return (int) round(($userUp * 10000) / $devUp);
}

function cpe_agency_creds_ensure($pdo)
{
    if (!$pdo) {
        return;
    }
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if (function_exists('tenants_ensure_column')) {
        tenants_ensure_column($pdo, 'tenants', 'cpe_http_user', 'VARCHAR(80) NOT NULL DEFAULT ""');
        tenants_ensure_column($pdo, 'tenants', 'cpe_http_pass', 'VARCHAR(120) NOT NULL DEFAULT ""');
        tenants_ensure_column($pdo, 'tenants', 'cpe_http_pass_extra', 'TEXT NULL');
        tenants_ensure_column($pdo, 'tenants', 'cpe_http_user_extra', 'TEXT NULL');
        tenants_ensure_column($pdo, 'tenants', 'cpe_watch_on', 'TINYINT(1) NOT NULL DEFAULT 0');
    } else {
        try {
            $c = $pdo->query("SHOW COLUMNS FROM tenants LIKE 'cpe_http_user'")->fetch();
            if (!$c) {
                $pdo->exec('ALTER TABLE tenants ADD COLUMN cpe_http_user VARCHAR(80) NOT NULL DEFAULT ""');
            }
        } catch (Exception $e) {
        }
        try {
            $c = $pdo->query("SHOW COLUMNS FROM tenants LIKE 'cpe_http_pass'")->fetch();
            if (!$c) {
                $pdo->exec('ALTER TABLE tenants ADD COLUMN cpe_http_pass VARCHAR(120) NOT NULL DEFAULT ""');
            }
        } catch (Exception $e) {
        }
        try {
            $c = $pdo->query("SHOW COLUMNS FROM tenants LIKE 'cpe_watch_on'")->fetch();
            if (!$c) {
                $pdo->exec('ALTER TABLE tenants ADD COLUMN cpe_watch_on TINYINT(1) NOT NULL DEFAULT 0');
            }
        } catch (Exception $e) {
        }
    }
    // باسورد البرج يخص الوكالة فقط. أدمن البوابة ما عنده أجهزة مشتركين، وما ننسخ له باسورد وكالة.
    try {
        $pdo->exec('UPDATE tenants SET cpe_http_user = "", cpe_http_pass = "", cpe_http_pass_extra = NULL, cpe_watch_on = 0 WHERE id = 1');
    } catch (Exception $e) {
    }
    // وكالة بلا يوزر/باسورد محفوظ: المتابعة مطفية وماكو محاولة دخول
    try {
        $pdo->exec(
            'UPDATE tenants SET cpe_watch_on = 0
             WHERE id > 1
               AND (cpe_http_pass IS NULL OR TRIM(cpe_http_pass) = "")
               AND cpe_watch_on <> 0'
        );
    } catch (Exception $eOff) {
    }
}

function cpe_tenant_owns_creds($tenantId)
{
    return (int) $tenantId > 1;
}

/**
 * يوزر/باسورد CPE لهذي الوكالة فقط
 * @return array{0:string,1:string}
 */
function cpe_agency_creds($pdo, $tenantId, $config = null)
{
    static $cache = array();
    $tid = max(1, (int) $tenantId);
    if (isset($cache[$tid])) {
        return $cache[$tid];
    }
    $user = '';
    $pass = '';
    if ($pdo) {
        cpe_agency_creds_ensure($pdo);
        try {
            $st = $pdo->prepare('SELECT cpe_http_user, cpe_http_pass FROM tenants WHERE id = :id LIMIT 1');
            $st->execute(array(':id' => $tid));
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $user = trim((string) $row['cpe_http_user']);
                $pass = (string) $row['cpe_http_pass'];
            }
        } catch (Exception $e) {
        }
    }
    $cache[$tid] = array($user, $pass);
    return $cache[$tid];
}

function cpe_agency_has_creds($pdo, $tenantId)
{
    list($user, $pass) = cpe_agency_creds($pdo, $tenantId);
    return trim((string) $pass) !== '';
}

function cpe_watch_is_on($pdo, $tenantId)
{
    $tid = (int) $tenantId;
    if ($tid <= 0 || !$pdo) {
        return false;
    }
    cpe_agency_creds_ensure($pdo);
    try {
        $st = $pdo->prepare('SELECT cpe_watch_on, cpe_http_pass FROM tenants WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $tid));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        return ((int) $row['cpe_watch_on'] === 1) && trim((string) $row['cpe_http_pass']) !== '';
    } catch (Exception $e) {
        return false;
    }
}

function cpe_watch_flag($pdo, $tenantId)
{
    $tid = (int) $tenantId;
    if ($tid <= 0 || !$pdo) {
        return false;
    }
    cpe_agency_creds_ensure($pdo);
    try {
        $st = $pdo->prepare('SELECT cpe_watch_on FROM tenants WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $tid));
        return ((int) $st->fetchColumn()) === 1;
    } catch (Exception $e) {
        return false;
    }
}

function cpe_watch_set($pdo, $tenantId, $on)
{
    $tid = max(1, (int) $tenantId);
    if (!$pdo) {
        return false;
    }
    cpe_agency_creds_ensure($pdo);
    $wantOn = (bool) $on;
    if ($wantOn && !cpe_agency_has_creds($pdo, $tid)) {
        $on = false;
    }
    try {
        $st = $pdo->prepare('UPDATE tenants SET cpe_watch_on = :on WHERE id = :id');
        $st->execute(array(':on' => $on ? 1 : 0, ':id' => $tid));
        if ($wantOn && !$on) {
            return false;
        }
        return true;
    } catch (Exception $e) {
        return false;
    }
}

function cpe_agency_creds_save($pdo, $tenantId, $user, $pass)
{
    $tid = (int) $tenantId;
    if (!$pdo || !cpe_tenant_owns_creds($tid)) {
        return false;
    }
    cpe_agency_creds_ensure($pdo);
    $user = trim((string) $user);
    if ($user === '') {
        $user = 'ubnt';
    }
    $pass = (string) $pass;
    try {
        $st = $pdo->prepare('UPDATE tenants SET cpe_http_user = :u, cpe_http_pass = :p WHERE id = :id');
        $st->execute(array(':u' => $user, ':p' => $pass, ':id' => $tid));
        return $st->rowCount() >= 0;
    } catch (Exception $e) {
        return false;
    }
}

function cpe_pass_extra_clean($list)
{
    $out = array();
    if (!is_array($list)) {
        return $out;
    }
    foreach ($list as $one) {
        $one = trim((string) $one);
        if ($one === '' || in_array($one, $out, true)) {
            continue;
        }
        $out[] = $one;
        if (count($out) >= 12) {
            break;
        }
    }
    return $out;
}

function cpe_agency_pass_extra($pdo, $tenantId)
{
    $tid = max(1, (int) $tenantId);
    if (!$pdo) {
        return array();
    }
    cpe_agency_creds_ensure($pdo);
    try {
        $st = $pdo->prepare('SELECT cpe_http_pass_extra FROM tenants WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $tid));
        $raw = (string) $st->fetchColumn();
        $decoded = $raw !== '' ? json_decode($raw, true) : array();
        return cpe_pass_extra_clean(is_array($decoded) ? $decoded : array());
    } catch (Exception $e) {
        return array();
    }
}

function cpe_agency_pass_extra_save($pdo, $tenantId, $list)
{
    $tid = (int) $tenantId;
    if (!$pdo || !cpe_tenant_owns_creds($tid)) {
        return false;
    }
    cpe_agency_creds_ensure($pdo);
    $clean = cpe_pass_extra_clean($list);
    try {
        $st = $pdo->prepare('UPDATE tenants SET cpe_http_pass_extra = :x WHERE id = :id');
        $st->execute(array(
            ':x' => $clean ? json_encode(array_values($clean)) : null,
            ':id' => $tid,
        ));
        return true;
    } catch (Exception $e) {
        return false;
    }
}

function cpe_agency_user_extra($pdo, $tenantId)
{
    $tid = max(1, (int) $tenantId);
    if (!$pdo) {
        return array();
    }
    cpe_agency_creds_ensure($pdo);
    try {
        $st = $pdo->prepare('SELECT cpe_http_user_extra FROM tenants WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $tid));
        $raw = (string) $st->fetchColumn();
        $decoded = $raw !== '' ? json_decode($raw, true) : array();
        return cpe_pass_extra_clean(is_array($decoded) ? $decoded : array());
    } catch (Exception $e) {
        return array();
    }
}

function cpe_agency_user_extra_save($pdo, $tenantId, $list)
{
    $tid = (int) $tenantId;
    if (!$pdo || !cpe_tenant_owns_creds($tid)) {
        return false;
    }
    cpe_agency_creds_ensure($pdo);
    $clean = cpe_pass_extra_clean($list);
    try {
        $st = $pdo->prepare('UPDATE tenants SET cpe_http_user_extra = :x WHERE id = :id');
        $st->execute(array(
            ':x' => $clean ? json_encode(array_values($clean)) : null,
            ':id' => $tid,
        ));
        return true;
    } catch (Exception $e) {
        return false;
    }
}

function cpe_login_users($pdo, $tenantId, $kind, $config = null)
{
    list($user, $pass) = cpe_agency_creds($pdo, $tenantId, $config);
    $list = array();
    $user = trim((string) $user);
    if ($user !== '') {
        $list[] = $user;
    }
    foreach (cpe_agency_user_extra($pdo, $tenantId) as $extra) {
        if ($extra !== '' && !in_array($extra, $list, true)) {
            $list[] = $extra;
        }
    }
    $kind = cpe_check_kind($kind);
    $fallback = ($kind === 'tplink' || $kind === 'tenda') ? 'admin' : 'ubnt';
    if (!in_array($fallback, $list, true)) {
        $list[] = $fallback;
    }
    if ($kind === 'tplink' && !in_array('', $list, true)) {
        $list[] = '';
    }
    return $list;
}

function cpe_agency_pass_list($pdo, $tenantId, $config = null)
{
    list($user, $pass) = cpe_agency_creds($pdo, $tenantId, $config);
    $list = array();
    if ((string) $pass !== '') {
        $list[] = (string) $pass;
    }
    foreach (cpe_agency_pass_extra($pdo, $tenantId) as $extra) {
        if (!in_array($extra, $list, true)) {
            $list[] = $extra;
        }
    }
    return $list;
}

function cpe_login_passwords($pdo, $tenantId, $row, $config = null)
{
    $custom = isset($row['pass_custom']) ? (string) $row['pass_custom'] : '';
    $loginOk = isset($row['login_ok']) ? (int) $row['login_ok'] : 0;
    $hadCheck = !empty($row['last_check_at']);
    if ($hadCheck && $loginOk === 1 && $custom !== '') {
        return array($custom);
    }
    $list = array();
    if ($custom !== '') {
        $list[] = $custom;
    }
    foreach (cpe_sub_pass_extra($row) as $extra) {
        if ($extra !== '' && !in_array($extra, $list, true)) {
            $list[] = $extra;
        }
    }
    foreach (cpe_agency_pass_list($pdo, $tenantId, $config) as $pass) {
        if ($pass !== '' && !in_array($pass, $list, true)) {
            $list[] = $pass;
        }
    }
    return $list;
}

function cpe_sub_pass_extra($row)
{
    if (!is_array($row) || empty($row['pass_extra'])) {
        return array();
    }
    $raw = $row['pass_extra'];
    $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
    return cpe_pass_extra_clean(is_array($decoded) ? $decoded : array());
}

function cpe_open_passwords($pdo, $tenantId, $row, $config = null)
{
    $list = array();
    $custom = is_array($row) && isset($row['pass_custom']) ? (string) $row['pass_custom'] : '';
    if ($custom !== '') {
        $list[] = $custom;
    }
    foreach (cpe_sub_pass_extra($row) as $extra) {
        if ($extra !== '' && !in_array($extra, $list, true)) {
            $list[] = $extra;
        }
    }
    foreach (cpe_agency_pass_list($pdo, $tenantId, $config) as $pass) {
        if ($pass !== '' && !in_array($pass, $list, true)) {
            $list[] = $pass;
        }
    }
    return $list;
}

function cpe_radio_reachable($ip)
{
    $ip = trim((string) $ip);
    if ($ip === '') {
        return false;
    }
    if (!function_exists('devices_http_request')) {
        return true;
    }
    foreach (array('https://' . $ip . '/', 'http://' . $ip . '/') as $url) {
        $seed = devices_http_request($url, array(
            'timeout' => 2,
            'follow' => false,
        ));
        if (!empty($seed['code'])) {
            return true;
        }
    }
    return false;
}

function cpe_probe_passwords($kind, $ip, $user, $passwords)
{
    $last = array('ok' => false, 'error' => 'auth');
    if (!is_array($passwords) || !$passwords) {
        return $last;
    }
    if (!cpe_radio_reachable($ip)) {
        return array('ok' => false, 'error' => 'unreach');
    }
    foreach ($passwords as $pass) {
        $probe = cpe_probe_kind($kind, $ip, $user, $pass);
        if (!empty($probe['ok'])) {
            $probe['pass'] = (string) $pass;
            return $probe;
        }
        $last = $probe;
        $err = isset($probe['error']) ? (string) $probe['error'] : '';
        if ($err !== 'auth') {
            return $probe;
        }
    }
    return $last;
}

function cpe_scope_sql($alias = 'c')
{
    $a = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $alias);
    if ($a === '') {
        $a = 'c';
    }
    // وكيل / مدير مجموعة: نطاق SAS المعتاد (حسابه والتابعين)
    if (function_exists('is_agent_user') && is_agent_user() && function_exists('sas_agent_scope_sql')) {
        return sas_agent_scope_sql($a, true);
    }
    if (function_exists('is_group_manager_user') && is_group_manager_user() && function_exists('sas_agent_scope_sql')) {
        return sas_agent_scope_sql($a, true);
    }
    $ids = array();
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
    if ($tid > 0) {
        $ids[$tid] = $tid;
    }
    // الوكالة المفتوحة + الوكالات التابعة لها
    if (function_exists('portal_agencies_under_current') && isset($GLOBALS['pdo']) && $GLOBALS['pdo']) {
        try {
            foreach (portal_agencies_under_current($GLOBALS['pdo']) as $ag) {
                $t = isset($ag['tenant_id']) ? (int) $ag['tenant_id'] : 0;
                if ($t > 0) {
                    $ids[$t] = $t;
                }
            }
        } catch (Exception $e) {
        }
    }
    if (count($ids) > 1) {
        return ' AND ' . $a . '.tenant_id IN (' . implode(',', array_map('intval', $ids)) . ')';
    }
    if ($tid > 0) {
        return ' AND ' . $a . '.tenant_id = ' . $tid;
    }
    return '';
}

function cpe_check_kind($kind)
{
    $kind = strtolower(trim((string) $kind));
    if ($kind === 'tplink' || $kind === 'tp-link' || $kind === 'tp_link') {
        return 'tplink';
    }
    if ($kind === 'tenda') {
        return 'tenda';
    }
    return 'ubnt';
}

function cpe_check_get($pdo, $tenantId, $username)
{
    cpe_check_ensure($pdo);
    $username = trim((string) $username);
    if ($username === '' || !$pdo) {
        return array();
    }
    try {
        $st = $pdo->prepare('SELECT * FROM subscriber_cpe WHERE tenant_id = :t AND username = :u LIMIT 1');
        $st->execute(array(':t' => (int) $tenantId, ':u' => $username));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? $row : array();
    } catch (Exception $e) {
        return array();
    }
}

function cpe_check_save_setup($pdo, $tenantId, $username, $kind, $passCustom, $userCustom = '', $passExtra = null)
{
    cpe_check_ensure($pdo);
    $username = trim((string) $username);
    if ($username === '' || !$pdo) {
        return false;
    }
    $kind = cpe_check_kind($kind);
    $userCustom = trim((string) $userCustom);
    $passCustom = trim((string) $passCustom);
    $extraJson = null;
    if (is_array($passExtra)) {
        $clean = cpe_pass_extra_clean($passExtra);
        $extraJson = $clean ? json_encode(array_values($clean)) : null;
    }
    try {
        if (is_array($passExtra)) {
            $pdo->prepare(
                'INSERT INTO subscriber_cpe (tenant_id, username, kind, user_custom, pass_custom, pass_extra, updated_at)
                 VALUES (:t, :u, :k, :cu, :p, :x, NOW())
                 ON DUPLICATE KEY UPDATE kind = VALUES(kind), user_custom = VALUES(user_custom), pass_custom = VALUES(pass_custom), pass_extra = VALUES(pass_extra), updated_at = NOW()'
            )->execute(array(
                ':t' => (int) $tenantId,
                ':u' => $username,
                ':k' => $kind,
                ':cu' => $userCustom,
                ':p' => $passCustom,
                ':x' => $extraJson,
            ));
        } else {
            $pdo->prepare(
                'INSERT INTO subscriber_cpe (tenant_id, username, kind, user_custom, pass_custom, updated_at)
                 VALUES (:t, :u, :k, :cu, :p, NOW())
                 ON DUPLICATE KEY UPDATE kind = VALUES(kind), user_custom = VALUES(user_custom), pass_custom = VALUES(pass_custom), updated_at = NOW()'
            )->execute(array(
                ':t' => (int) $tenantId,
                ':u' => $username,
                ':k' => $kind,
                ':cu' => $userCustom,
                ':p' => $passCustom,
            ));
        }
        return true;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * باسورد واحد فقط: خاص بالمشترك إن وُجد، وإلا باسورد وكالة المشترك (tenant) — بلا تجربة بدائل.
 */
function cpe_check_credentials($config, $row, $pdo = null, $tenantId = 0)
{
    $kind = cpe_check_kind(isset($row['kind']) ? $row['kind'] : 'ubnt');
    $tid = (int) $tenantId;
    if ($tid <= 0 && isset($row['tenant_id'])) {
        $tid = (int) $row['tenant_id'];
    }
    if ($tid <= 0 && function_exists('current_tenant_id')) {
        $tid = (int) current_tenant_id();
    }
    if ($tid <= 0) {
        $tid = 1;
    }
    if (!$pdo && isset($GLOBALS['pdo'])) {
        $pdo = $GLOBALS['pdo'];
    }
    list($user, $pass) = cpe_agency_creds($pdo, $tid, $config);
    $customUser = isset($row['user_custom']) ? trim((string) $row['user_custom']) : '';
    $customPass = isset($row['pass_custom']) ? (string) $row['pass_custom'] : '';
    if ($customPass !== '') {
        $pass = $customPass;
    }
    if ($customUser !== '') {
        $user = $customUser;
    } elseif ($customPass !== '' && $kind === 'tplink') {
        // TP-Link فقط: يوزر فارغ + باسورد مسموح
        $user = '';
    } elseif ($kind === 'tplink' || $kind === 'tenda') {
        $user = 'admin';
    }
    return array($user, $pass, $kind);
}

function cpe_detect_kind($ip)
{
    $ip = trim((string) $ip);
    if ($ip === '' || !function_exists('devices_http_request')) {
        return '';
    }
    $home = devices_http_request('http://' . $ip . '/', array(
        'timeout' => 3,
        'follow' => true,
    ));
    $body = isset($home['body']) ? (string) $home['body'] : '';
    $code = isset($home['code']) ? (int) $home['code'] : 0;
    if ($code > 0 && $body !== '') {
        if (stripos($body, 'pcPassword') !== false
            || stripos($body, 'Base64Encoding') !== false
            || stripos($body, 'TL-WR') !== false
            || stripos($body, 'TP-LINK') !== false
            || stripos($body, 'tplinklogin') !== false
        ) {
            return 'tplink';
        }
        if (stripos($body, 'Tenda') !== false || stripos($body, 'tenda') !== false) {
            return 'tenda';
        }
    }
    $login = devices_http_request('https://' . $ip . '/login.cgi', array(
        'timeout' => 3,
        'follow' => false,
    ));
    $loginBody = isset($login['body']) ? (string) $login['body'] : '';
    $loginCode = isset($login['code']) ? (int) $login['code'] : 0;
    if ($loginCode > 0 && (stripos($loginBody, 'login.cgi') !== false || stripos($loginBody, 'Airos') !== false || stripos($loginBody, 'ubnt') !== false)) {
        return 'ubnt';
    }
    $seed = devices_http_request('https://' . $ip . '/', array(
        'timeout' => 3,
        'follow' => false,
    ));
    $loc = '';
    if (!empty($seed['headers_raw']) && preg_match('/^Location:\s*([^\r\n]+)/mi', (string) $seed['headers_raw'], $m)) {
        $loc = strtolower(trim($m[1]));
    }
    if (strpos($loc, 'cookiechecker') !== false || strpos($loc, 'login.cgi') !== false) {
        return 'ubnt';
    }
    return '';
}

function cpe_kind_login_user($kind, $user)
{
    $kind = cpe_check_kind($kind);
    $user = trim((string) $user);
    if ($kind === 'tplink' || $kind === 'tenda') {
        if ($user === '' || strtolower($user) === 'ubnt') {
            return 'admin';
        }
        return $user;
    }
    return $user !== '' ? $user : 'ubnt';
}

function cpe_probe_kind($kind, $ip, $user, $pass)
{
    $kind = cpe_check_kind($kind);
    if ($kind === 'tplink') {
        return cpe_probe_tplink($ip, $user, $pass);
    }
    if ($kind === 'tenda') {
        return cpe_probe_tenda($ip, $user, $pass);
    }
    return cpe_probe_ubnt($ip, $user, $pass);
}

function cpe_eth_mbps($value)
{
    if ($value === null || $value === '') {
        return 0;
    }
    if (is_numeric($value)) {
        $n = (float) $value;
        // بعض الأجهزة ترجع بت/ث
        if ($n >= 1000000) {
            $n = (int) round($n / 1000000);
        } else {
            $n = (int) $n;
        }
    } else {
        $txt = strtolower(trim((string) $value));
        if ($txt === '' || $txt === 'unknown' || $txt === 'down' || $txt === 'n/a') {
            return 0;
        }
        if (preg_match('/\b1\s*g(?:bit|be)?\b|\b1000(?:\s*m)?/', $txt)) {
            return 1000;
        }
        if (preg_match('/\b100(?:\s*m)?/', $txt)) {
            return 100;
        }
        // 10 فقط ككلمة/رقم مستقل — لا تمسك 100/1000
        if (preg_match('/(^|[^0-9])10([^0-9]|$)/', $txt)) {
            return 10;
        }
        return 0;
    }
    if ($n >= 1000 && $n < 10000) {
        return 1000;
    }
    if ($n >= 100 && $n < 1000) {
        return 100;
    }
    if ($n >= 10 && $n < 100) {
        return 10;
    }
    return 0;
}

function cpe_iface_is_eth_name($name)
{
    $name = strtolower(trim((string) $name));
    if ($name === '') {
        return false;
    }
    // تجاهل وايرلس / لوبك / PPP
    if (strpos($name, 'ath') === 0 || strpos($name, 'wifi') === 0 || strpos($name, 'wlan') === 0) {
        return false;
    }
    if ($name === 'lo' || strpos($name, 'ppp') === 0 || strpos($name, 'tun') === 0) {
        return false;
    }
    // إيثرنت حقيقي أو جسر LAN
    if (preg_match('/^(eth|en|lan|wan|br|switch)/', $name)) {
        return true;
    }
    return false;
}

function cpe_iface_is_up($if, $st)
{
    foreach (array($st, $if) as $bag) {
        if (!is_array($bag)) {
            continue;
        }
        if (array_key_exists('plugged', $bag)) {
            $p = $bag['plugged'];
            if ($p === 0 || $p === '0' || $p === false || $p === 'false') {
                return false;
            }
            if ($p === 1 || $p === '1' || $p === true || $p === 'true') {
                return true;
            }
        }
        if (array_key_exists('up', $bag)) {
            $u = $bag['up'];
            if ($u === 0 || $u === '0' || $u === false || $u === 'false' || $u === 'down') {
                return false;
            }
            if ($u === 1 || $u === '1' || $u === true || $u === 'true' || $u === 'up') {
                return true;
            }
        }
        if (array_key_exists('enabled', $bag) && ($bag['enabled'] === false || $bag['enabled'] === 0 || $bag['enabled'] === '0')) {
            return false;
        }
    }
    // إذا ماكو إشارة واضحة — اعتبره مرشّح
    return true;
}

function cpe_eth_from_json($j)
{
    if (!is_array($j)) {
        return 0;
    }
    $best = 0;
    $bags = array();
    foreach (array('interfaces', 'iflist', 'lan', 'wan', 'ethernet') as $key) {
        if (!empty($j[$key]) && is_array($j[$key])) {
            $bags[] = $j[$key];
        }
    }
    if (!$bags) {
        $bags[] = $j;
    }
    foreach ($bags as $bag) {
        if (!is_array($bag)) {
            continue;
        }
        $list = isset($bag[0]) ? $bag : array($bag);
        foreach ($list as $if) {
            if (!is_array($if)) {
                continue;
            }
            $name = '';
            foreach (array('ifname', 'name', 'iface') as $nk) {
                if (!empty($if[$nk])) {
                    $name = (string) $if[$nk];
                    break;
                }
            }
            if (!cpe_iface_is_eth_name($name)) {
                continue;
            }
            $st = (isset($if['status']) && is_array($if['status'])) ? $if['status'] : $if;
            if (!cpe_iface_is_up($if, $st)) {
                continue;
            }
            foreach (array('speed', 'linkspeed', 'link_speed', 'rate', 'eth_speed') as $sk) {
                $raw = null;
                if (isset($st[$sk])) {
                    $raw = $st[$sk];
                } elseif (isset($if[$sk])) {
                    $raw = $if[$sk];
                }
                if ($raw === null) {
                    continue;
                }
                $mb = cpe_eth_mbps($raw);
                if ($mb > $best) {
                    $best = $mb;
                }
            }
        }
    }
    return $best;
}

function cpe_uptime_sec($j)
{
    if (!is_array($j)) {
        return null;
    }
    $cands = array();
    if (isset($j['host']) && is_array($j['host']) && isset($j['host']['uptime'])) {
        $cands[] = $j['host']['uptime'];
    }
    foreach (array('uptime', 'sys_uptime', 'system_uptime') as $k) {
        if (isset($j[$k])) {
            $cands[] = $j[$k];
        }
    }
    foreach ($cands as $raw) {
        if (is_numeric($raw)) {
            return (int) $raw;
        }
    }
    return null;
}

function cpe_http_json($base, $path, $user, $pass, $cookie)
{
    if (!function_exists('devices_http_request')) {
        return null;
    }
    $st = devices_http_request(rtrim($base, '/') . $path, array(
        'user' => $user,
        'pass' => $pass,
        'cookie' => $cookie,
        'timeout' => 6,
        'headers' => array('Accept: application/json'),
    ));
    if (empty($st['body']) || $st['body'][0] !== '{') {
        return null;
    }
    $j = json_decode($st['body'], true);
    return is_array($j) ? $j : null;
}

function cpe_probe_ubnt($ip, $user, $pass)
{
    if (!function_exists('devices_ubiquiti_login') || !function_exists('devices_ubiquiti_status')) {
        return array('ok' => false, 'error' => 'no_login');
    }
    // أغلب AirOS على HTTPS؛ نبدأ فيه لتفادي Hop إضافي
    $bases = array('https://' . $ip, 'http://' . $ip);
    $sawLogin = false;
    $sawReject = false;
    $tried = array();
    foreach ($bases as $base) {
        $auth = devices_ubiquiti_login($base, $user, $pass);
        $useBase = !empty($auth['base']) ? (string) $auth['base'] : $base;
        $key = strtolower($useBase);
        if (isset($tried[$key])) {
            continue;
        }
        $tried[$key] = 1;
        if (empty($auth['ok'])) {
            if (!empty($auth['reject'])) {
                $sawReject = true;
            }
            continue;
        }
        $sawLogin = true;
        $cookie = !empty($auth['cookie']) ? (string) $auth['cookie'] : '';
        $j = devices_ubiquiti_status($useBase, $user, $pass, $cookie);
        if (!is_array($j)) {
            continue;
        }
        return array(
            'ok' => true,
            'eth' => cpe_eth_from_json($j),
            'uptime' => cpe_uptime_sec($j),
            'error' => '',
        );
    }
    // دخول نجح لكن status ما رجع → مو باسورد غلط
    if ($sawLogin) {
        return array('ok' => false, 'error' => 'status');
    }
    return array('ok' => false, 'error' => 'auth', 'reject' => $sawReject ? 1 : 0);
}

function cpe_asn1_tag($tag, $data)
{
    $len = strlen($data);
    if ($len < 128) {
        $lenBin = chr($len);
    } else {
        $hex = dechex($len);
        if (strlen($hex) % 2) {
            $hex = '0' . $hex;
        }
        $raw = hex2bin($hex);
        $lenBin = chr(0x80 | strlen($raw)) . $raw;
    }
    return chr($tag) . $lenBin . $data;
}

function cpe_tplink_rsa_pem($nHex, $eHex)
{
    $nHex = preg_replace('/[^0-9a-f]/i', '', (string) $nHex);
    $eHex = preg_replace('/[^0-9a-f]/i', '', (string) $eHex);
    if ($nHex === '' || $eHex === '' || (strlen($nHex) % 2) !== 0 || (strlen($eHex) % 2) !== 0) {
        return '';
    }
    $n = hex2bin($nHex);
    $e = hex2bin($eHex);
    if ($n === false || $e === false || $n === '' || $e === '') {
        return '';
    }
    if ((ord($n[0]) & 0x80) !== 0) {
        $n = "\x00" . $n;
    }
    if ((ord($e[0]) & 0x80) !== 0) {
        $e = "\x00" . $e;
    }
    $rsa = cpe_asn1_tag(0x30, cpe_asn1_tag(0x02, $n) . cpe_asn1_tag(0x02, $e));
    $alg = hex2bin('300d06092a864886f70d0101010500');
    if ($alg === false) {
        return '';
    }
    $spki = cpe_asn1_tag(0x30, $alg . cpe_asn1_tag(0x03, "\x00" . $rsa));
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

function cpe_tplink_encrypt_pass($pass, $nHex, $eHex)
{
    if (!function_exists('openssl_public_encrypt')) {
        return '';
    }
    $pem = cpe_tplink_rsa_pem($nHex, $eHex);
    if ($pem === '') {
        return '';
    }
    $out = '';
    if (!openssl_public_encrypt((string) $pass, $out, $pem, OPENSSL_PKCS1_PADDING) || $out === '') {
        return '';
    }
    return bin2hex($out);
}

function cpe_tplink_find_key($node)
{
    if (!is_array($node)) {
        return null;
    }
    if (isset($node[0], $node[1]) && is_string($node[0]) && is_string($node[1])
        && preg_match('/^[0-9a-f]{32,}$/i', $node[0]) && preg_match('/^[0-9a-f]{2,8}$/i', $node[1])
    ) {
        return array($node[0], $node[1]);
    }
    foreach ($node as $child) {
        if (!is_array($child)) {
            continue;
        }
        $hit = cpe_tplink_find_key($child);
        if ($hit) {
            return $hit;
        }
    }
    return null;
}

function cpe_tplink_login_ok($body)
{
    $body = (string) $body;
    return (strpos($body, '"error_code":0') !== false || strpos($body, '"error_code": 0') !== false);
}

function cpe_tplink_done($base, $user, $pass, $cookie)
{
    foreach (array('/data/status.json', '/data/sys.json') as $path) {
        $j = cpe_http_json($base, $path, $user, $pass, $cookie);
        if (!is_array($j)) {
            continue;
        }
        return array(
            'ok' => true,
            'eth' => cpe_eth_from_json($j),
            'uptime' => cpe_uptime_sec($j),
            'error' => '',
        );
    }
    return array('ok' => true, 'eth' => 0, 'uptime' => null, 'error' => '');
}

function cpe_tplink_json_login($base, $tryUser, $pass)
{
    $loginBlock = array('password' => $pass);
    if ($tryUser !== '') {
        $loginBlock = array('username' => $tryUser, 'password' => $pass);
    }
    $login = devices_http_request($base . '/data/login.json', array(
        'method' => 'POST',
        'body' => json_encode(array('method' => 'do', 'login' => $loginBlock)),
        'headers' => array('Content-Type: application/json', 'Referer: ' . $base . '/'),
        'timeout' => 6,
        'follow' => false,
    ));
    $code = isset($login['code']) ? (int) $login['code'] : 0;
    $cookie = !empty($login['cookie']) ? (string) $login['cookie'] : '';
    $body = isset($login['body']) ? (string) $login['body'] : '';
    $jsonOk = cpe_tplink_login_ok($body);
    $jsonFail = (!$jsonOk && strpos($body, '"error_code"') !== false);
    if ($jsonOk || ($code > 0 && $code < 400 && $cookie !== '' && !$jsonFail && $body !== '' && $body[0] === '{')) {
        return cpe_tplink_done($base, $tryUser, $pass, $cookie);
    }
    if ($code <= 0 || $code === 404 || $body === '' || $body[0] !== '{') {
        return null;
    }
    $crypto = devices_http_request($base . '/data/crypto.json', array(
        'timeout' => 5,
        'follow' => false,
        'headers' => array('Accept: application/json', 'Referer: ' . $base . '/'),
    ));
    $cj = json_decode(isset($crypto['body']) ? (string) $crypto['body'] : '', true);
    $key = cpe_tplink_find_key($cj);
    if (!$key) {
        return null;
    }
    $enc = cpe_tplink_encrypt_pass($pass, $key[0], $key[1]);
    if ($enc === '') {
        return null;
    }
    $loginBlock['password'] = $enc;
    $login2 = devices_http_request($base . '/data/login.json', array(
        'method' => 'POST',
        'body' => json_encode(array('method' => 'do', 'login' => $loginBlock)),
        'headers' => array('Content-Type: application/json', 'Referer: ' . $base . '/'),
        'timeout' => 6,
        'follow' => false,
    ));
    $code2 = isset($login2['code']) ? (int) $login2['code'] : 0;
    $cookie2 = !empty($login2['cookie']) ? (string) $login2['cookie'] : '';
    $body2 = isset($login2['body']) ? (string) $login2['body'] : '';
    if (cpe_tplink_login_ok($body2) || ($code2 > 0 && $code2 < 400 && $cookie2 !== '' && strpos($body2, '"error_code"') === false)) {
        return cpe_tplink_done($base, $tryUser, $pass, $cookie2);
    }
    return null;
}

function cpe_tplink_form_login($base, $tryUser, $pass)
{
    $fields = array('password' => $pass);
    if ($tryUser !== '') {
        $fields['username'] = $tryUser;
    }
    $login = devices_http_request($base . '/', array(
        'method' => 'POST',
        'body' => http_build_query($fields),
        'headers' => array(
            'Content-Type: application/x-www-form-urlencoded',
            'Referer: ' . $base . '/',
        ),
        'timeout' => 6,
        'follow' => false,
    ));
    $code = isset($login['code']) ? (int) $login['code'] : 0;
    $cookie = !empty($login['cookie']) ? (string) $login['cookie'] : '';
    if ($code <= 0) {
        return null;
    }
    $j = cpe_http_json($base, '/data/status.json', $tryUser, $pass, $cookie);
    if (is_array($j)) {
        return array(
            'ok' => true,
            'eth' => cpe_eth_from_json($j),
            'uptime' => cpe_uptime_sec($j),
            'error' => '',
        );
    }
    $hdr = isset($login['headers_raw']) ? (string) $login['headers_raw'] : '';
    if (($code === 301 || $code === 302) && (stripos($hdr, 'index') !== false || stripos($hdr, 'userRpm') !== false)) {
        return array('ok' => true, 'eth' => 0, 'uptime' => null, 'error' => '');
    }
    return null;
}

function cpe_tplink_rpm_login($base, $tryUser, $pass)
{
    $who = $tryUser !== '' ? $tryUser : 'admin';
    $login = devices_http_request($base . '/userRpm/LoginRpm.htm?Save=Save', array(
        'user' => $who,
        'pass' => $pass,
        'auth_basic' => true,
        'timeout' => 6,
        'follow' => false,
        'headers' => array('Referer: ' . $base . '/'),
    ));
    $code = isset($login['code']) ? (int) $login['code'] : 0;
    $body = isset($login['body']) ? (string) $login['body'] : '';
    if ($code <= 0 || $code >= 400) {
        return null;
    }
    $rpmOk = (stripos($body, 'userRpm/Index.htm') !== false)
        || (preg_match('/httpAutErrorArray\s*=\s*new Array\(\s*0\s*,/', $body) === 1);
    if (!$rpmOk) {
        return null;
    }
    $cookie = !empty($login['cookie']) ? (string) $login['cookie'] : '';
    $st = devices_http_request($base . '/userRpm/StatusRpm.htm', array(
        'user' => $who,
        'pass' => $pass,
        'auth_basic' => true,
        'cookie' => $cookie,
        'timeout' => 6,
        'follow' => false,
        'headers' => array('Referer: ' . $base . '/userRpm/Index.htm'),
    ));
    $eth = 0;
    $stBody = isset($st['body']) ? (string) $st['body'] : '';
    if (preg_match('/\b(1000|100|10)\s*(?:M|Mbps)?\b/i', $stBody, $mm)) {
        $eth = cpe_eth_mbps($mm[1]);
    }
    return array('ok' => true, 'eth' => $eth, 'uptime' => null, 'error' => '');
}

function cpe_tplink_webui_open($body)
{
    $body = (string) $body;
    if ($body === '') {
        return false;
    }
    if (stripos($body, 'pcPassword') !== false || stripos($body, 'id="loginForm"') !== false || stripos($body, 'name="pcPassword"') !== false) {
        return false;
    }
    if (stripos($body, 'Firmware Version') !== false
        || stripos($body, 'Hardware Version') !== false
        || stripos($body, 'userRpm/StatusRpm') !== false
        || stripos($body, 'userRpm/MenuRpm') !== false
        || (stripos($body, 'Operation Mode') !== false && stripos($body, 'Logout') !== false)
    ) {
        return true;
    }
    return false;
}

function cpe_tplink_rsa_block($msg, $nHex, $eHex, $k)
{
    $pem = cpe_tplink_rsa_pem($nHex, $eHex);
    $out = '';
    if ($pem !== '' && function_exists('openssl_public_encrypt')
        && @openssl_public_encrypt($msg, $out, $pem, OPENSSL_PKCS1_PADDING)
        && $out !== ''
    ) {
        return str_pad(bin2hex($out), $k * 2, '0', STR_PAD_LEFT);
    }
    if (!function_exists('gmp_powm')) {
        return '';
    }
    $psLen = $k - strlen($msg) - 3;
    if ($psLen < 8) {
        return '';
    }
    $ps = '';
    for ($i = 0; $i < $psLen; $i++) {
        $ps .= chr(mt_rand(1, 255));
    }
    $em = "\x00\x02" . $ps . "\x00" . $msg;
    $c = gmp_powm(gmp_init(bin2hex($em), 16), gmp_init($eHex, 16), gmp_init($nHex, 16));
    return str_pad(gmp_strval($c, 16), $k * 2, '0', STR_PAD_LEFT);
}

function cpe_tplink_rsa_chunks($text, $nHex, $eHex)
{
    $k = (int) (strlen($nHex) / 2);
    $max = $k - 11;
    if ($k < 16 || $max < 8) {
        return '';
    }
    $out = '';
    $len = strlen($text);
    for ($i = 0; $i < $len; $i += $max) {
        $hex = cpe_tplink_rsa_block(substr($text, $i, $max), $nHex, $eHex, $k);
        if ($hex === '') {
            return '';
        }
        $out .= $hex;
    }
    return $out;
}

function cpe_tplink_cgi_login($base, $tryUser, $pass)
{
    if (!function_exists('openssl_encrypt')) {
        return null;
    }
    $who = $tryUser !== '' ? $tryUser : 'admin';
    $parm = devices_http_request($base . '/cgi/getParm', array(
        'method' => 'POST',
        'body' => '',
        'timeout' => 6,
        'follow' => false,
        'headers' => array('Referer: ' . $base . '/'),
    ));
    $body = isset($parm['body']) ? (string) $parm['body'] : '';
    if (!preg_match('/nn="([0-9A-Fa-f]+)"/', $body, $nn)
        || !preg_match('/ee="([0-9A-Fa-f]+)"/', $body, $ee)
        || !preg_match('/seq="(\d+)"/', $body, $seqm)
    ) {
        return null;
    }
    $key = '';
    $iv = '';
    for ($i = 0; $i < 16; $i++) {
        $key .= (string) mt_rand(0, 9);
        $iv .= (string) mt_rand(0, 9);
    }
    $attrs = 'username=' . $who . "\r\npassword=" . $pass . "\r\n";
    $plain = "8\r\n[/cgi/login#0,0,0,0,0,0#0,0,0,0,0,0]0,2\r\n" . $attrs;
    $raw = openssl_encrypt($plain, 'AES-128-CBC', $key, OPENSSL_RAW_DATA, $iv);
    if ($raw === false || $raw === '') {
        return null;
    }
    $dataB64 = base64_encode($raw);
    $signPlain = 'key=' . $key . '&iv=' . $iv . '&h=' . md5($who . $pass) . '&s=' . ((int) $seqm[1] + strlen($dataB64));
    $sign = cpe_tplink_rsa_chunks($signPlain, $nn[1], $ee[1]);
    if ($sign === '') {
        return null;
    }
    $cookie = !empty($parm['cookie']) ? (string) $parm['cookie'] : '';
    $res = devices_http_request($base . '/cgi_gdpr', array(
        'method' => 'POST',
        'body' => "sign=" . $sign . "\r\ndata=" . $dataB64 . "\r\n",
        'cookie' => $cookie,
        'timeout' => 6,
        'follow' => false,
        'headers' => array(
            'Content-Type: text/plain; charset=UTF-8',
            'Referer: ' . $base . '/',
        ),
    ));
    $resp = isset($res['body']) ? trim((string) $res['body']) : '';
    $blob = $resp;
    if (preg_match('/data=([A-Za-z0-9+\/=]+)/', $resp, $dm)) {
        $blob = $dm[1];
    } elseif (preg_match('/^([A-Za-z0-9+\/=]+)\s+-?\d+\s*$/', $resp, $dm)) {
        $blob = $dm[1];
    }
    $cipher = base64_decode($blob, true);
    $dec = ($cipher !== false && $cipher !== '')
        ? openssl_decrypt($cipher, 'AES-128-CBC', $key, OPENSSL_RAW_DATA, $iv)
        : false;
    $dec = is_string($dec) ? $dec : '';
    if ($dec !== '' && preg_match('/\$\.ret\s*=\s*0(?!\d)/', $dec)) {
        return array('ok' => true, 'eth' => 0, 'uptime' => null, 'error' => '');
    }
    return null;
}

function cpe_tplink_webui_login($base, $tryUser, $pass)
{
    $cgi = cpe_tplink_cgi_login($base, $tryUser, $pass);
    if (is_array($cgi) && !empty($cgi['ok'])) {
        return $cgi;
    }
    $who = $tryUser !== '' ? $tryUser : 'admin';
    // نفس زر Login في TL-WR840N: Basic + Base64(اليوزر:الباسورد) ثم إعادة فتح الصفحة
    $auth = 'Basic ' . base64_encode($who . ':' . (string) $pass);
    $cookies = array('Authorization=' . $auth, 'Authorization=' . rawurlencode($auth));
    foreach ($cookies as $cookie) {
        $res = devices_http_request($base . '/', array(
            'cookie' => $cookie,
            'timeout' => 6,
            'follow' => true,
            'headers' => array('Referer: ' . $base . '/'),
        ));
        $code = isset($res['code']) ? (int) $res['code'] : 0;
        $body = isset($res['body']) ? (string) $res['body'] : '';
        if ($code < 200 || $code >= 400 || stripos($body, 'PCSubWin') !== false || stripos($body, 'id="loginBtn"') !== false) {
            continue;
        }
        if (cpe_tplink_webui_open($body) || stripos($body, 'frameset') !== false || stripos($body, 'userRpm/') !== false) {
            $eth = 0;
            if (preg_match('/\b(1000|100|10)\s*M/i', $body, $mm)) {
                $eth = cpe_eth_mbps($mm[1]);
            }
            return array('ok' => true, 'eth' => $eth, 'uptime' => null, 'error' => '');
        }
    }
    return null;
}

function cpe_probe_tplink($ip, $user, $pass)
{
    if (!function_exists('devices_http_request')) {
        return array('ok' => false, 'error' => 'curl');
    }
    $user = trim((string) $user);
    $names = array($user);
    if ($user === '') {
        $names[] = 'admin';
    }
    $bases = array('http://' . $ip);
    $home = devices_http_request('http://' . $ip . '/', array(
        'timeout' => 6,
        'follow' => false,
    ));
    $homeCode = isset($home['code']) ? (int) $home['code'] : 0;
    $homeBody = isset($home['body']) ? (string) $home['body'] : '';
    if ($homeCode <= 0) {
        $bases = array('https://' . $ip);
    }
    $classic = (
        stripos($homeBody, 'pcPassword') !== false
        || stripos($homeBody, 'Base64Encoding') !== false
        || stripos($homeBody, 'TL-WR') !== false
        || stripos($homeBody, 'Wireless N Router') !== false
    );
    foreach ($bases as $base) {
        foreach ($names as $tryUser) {
            $hit = cpe_tplink_webui_login($base, $tryUser, $pass);
            if (is_array($hit) && !empty($hit['ok'])) {
                return $hit;
            }
            if ($classic) {
                $hit = cpe_tplink_rpm_login($base, $tryUser, $pass);
                if (is_array($hit) && !empty($hit['ok'])) {
                    return $hit;
                }
                continue;
            }
            $hit = cpe_tplink_json_login($base, $tryUser, $pass);
            if (is_array($hit) && !empty($hit['ok'])) {
                return $hit;
            }
            $hit = cpe_tplink_rpm_login($base, $tryUser, $pass);
            if (is_array($hit) && !empty($hit['ok'])) {
                return $hit;
            }
            $hit = cpe_tplink_form_login($base, $tryUser, $pass);
            if (is_array($hit) && !empty($hit['ok'])) {
                return $hit;
            }
        }
    }
    return array('ok' => false, 'error' => 'auth');
}

function cpe_probe_tenda($ip, $user, $pass)
{
    if (!function_exists('devices_http_request')) {
        return array('ok' => false, 'error' => 'curl');
    }
    $md5 = md5($pass);
    foreach (array('http://' . $ip, 'https://' . $ip) as $base) {
        $login = devices_http_request($base . '/login/Auth', array(
            'method' => 'POST',
            'body' => http_build_query(array('username' => $user, 'password' => $md5)),
            'headers' => array('Content-Type: application/x-www-form-urlencoded'),
            'timeout' => 6,
        ));
        $cookie = !empty($login['cookie']) ? (string) $login['cookie'] : '';
        foreach (array('/goform/GetRouterStatus', '/goform/getSysTools') as $path) {
            $j = cpe_http_json($base, $path, $user, $pass, $cookie);
            if (!is_array($j)) {
                continue;
            }
            return array(
                'ok' => true,
                'eth' => cpe_eth_from_json($j),
                'uptime' => cpe_uptime_sec($j),
                'error' => '',
            );
        }
    }
    return array('ok' => false, 'error' => 'auth');
}

/**
 * هل المشترك متصل حالياً وبآيبي صالح للفحص؟
 * الطافي → لا نحاول الدخول على جهازه.
 */
function cpe_subscriber_live_target($pdo, $tenantId, $username, $ipHint = '')
{
    $username = trim((string) $username);
    $tid = (int) $tenantId;
    if ($username === '' || !$pdo) {
        return null;
    }
    if ($tid <= 0) {
        $tid = 1;
    }
    try {
        $st = $pdo->prepare(
            'SELECT is_online, framed_ip, online_since
             FROM sas_users_cache
             WHERE tenant_id = :t AND username = :u
             LIMIT 1'
        );
        $st->execute(array(':t' => $tid, ':u' => $username));
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $row = false;
    }
    if (!$row || empty($row['is_online'])) {
        return null;
    }
    $ip = isset($row['framed_ip']) ? trim((string) $row['framed_ip']) : '';
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $hint = trim((string) $ipHint);
        if ($hint !== '' && filter_var($hint, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip = $hint;
        } else {
            return null;
        }
    }
    return array(
        'framed_ip' => $ip,
        'online_since' => isset($row['online_since']) ? $row['online_since'] : '',
    );
}

function cpe_check_one($pdo, $config, $username, $ip, $onlineSince, $tenantId = 0)
{
    cpe_check_ensure($pdo);
    $tid = (int) $tenantId;
    if ($tid <= 0 && !empty($GLOBALS['cpe_check_tenant'])) {
        $tid = (int) $GLOBALS['cpe_check_tenant'];
    }
    if ($tid <= 0 && function_exists('current_tenant_id')) {
        $tid = (int) current_tenant_id();
    }
    if ($tid <= 0) {
        $tid = 1;
    }
    $username = trim((string) $username);
    $ip = trim((string) $ip);
    // لا تفحص جهاز مشترك طافي — حتى لو وقع بالدوري بآيبي قديم
    $live = cpe_subscriber_live_target($pdo, $tid, $username, $ip);
    if (!$live) {
        return false;
    }
    $ip = $live['framed_ip'];
    if ($onlineSince === '' || $onlineSince === null) {
        $onlineSince = $live['online_since'];
    }
    if (!cpe_watch_is_on($pdo, $tid)) {
        return false;
    }
    $row = cpe_check_get($pdo, $tid, $username);
    if (!$row) {
        $row = array('kind' => 'ubnt', 'user_custom' => '', 'pass_custom' => '', 'tenant_id' => $tid);
    } else {
        $row['tenant_id'] = $tid;
    }
    $loginPasses = cpe_login_passwords($pdo, $tid, $row, $config);
    if (!$loginPasses) {
        return false;
    }
    list($user, $pass, $kind) = cpe_check_credentials($config, $row, $pdo, $tid);
    $sessionKey = trim((string) $onlineSince);
    $savedKind = isset($row['kind']) ? cpe_check_kind($row['kind']) : '';
    $savedSession = isset($row['kind_session']) ? trim((string) $row['kind_session']) : '';
    $kindFresh = ($savedKind !== '' && $sessionKey !== '' && $savedSession === $sessionKey);
    if ($kindFresh) {
        $kind = $savedKind;
    } else {
        $detected = function_exists('cpe_detect_kind') ? cpe_detect_kind($ip) : '';
        if ($detected !== '') {
            $kind = $detected;
        } elseif ($savedKind !== '') {
            $kind = $savedKind;
        }
        $row['kind'] = $kind;
        $row['kind_session'] = $sessionKey;
    }
    $customUser = isset($row['user_custom']) ? trim((string) $row['user_custom']) : '';
    $tryUsers = array();
    if ($customUser !== '') {
        $tryUsers[] = $customUser;
    } else {
        $tryUsers = cpe_login_users($pdo, $tid, $kind, $config);
    }
    $probe = array('ok' => false, 'error' => 'auth');
    foreach ($tryUsers as $tryUser) {
        $probe = cpe_probe_passwords($kind, $ip, $tryUser, $loginPasses);
        if (!empty($probe['ok'])) {
            $user = $tryUser;
            break;
        }
        $probeErrNow = isset($probe['error']) ? (string) $probe['error'] : '';
        if ($probeErrNow !== 'auth') {
            break;
        }
    }
    $probeErr = isset($probe['error']) ? (string) $probe['error'] : '';
    if (empty($probe['ok']) && ($probeErr === 'auth' || $probeErr === 'status') && !$kindFresh) {
        foreach (array('ubnt', 'tplink', 'tenda') as $altKind) {
            if ($altKind === $kind) {
                continue;
            }
            $altUsers = $customUser !== '' ? array($customUser) : cpe_login_users($pdo, $tid, $altKind, $config);
            foreach ($altUsers as $altUser) {
                $alt = cpe_probe_passwords($altKind, $ip, $altUser, $loginPasses);
                if (!empty($alt['ok'])) {
                    $probe = $alt;
                    $kind = $altKind;
                    $row['kind'] = $altKind;
                    $row['kind_session'] = $sessionKey;
                    $user = $altUser;
                    break 2;
                }
            }
        }
    }
    if (!empty($probe['ok']) && !empty($probe['pass'])) {
        $row['pass_custom'] = (string) $probe['pass'];
    }
    $userUp = null;
    if ($onlineSince) {
        $ts = strtotime((string) $onlineSince);
        if ($ts) {
            $userUp = max(0, time() - $ts);
        }
    }
    $devUp = (isset($probe['uptime']) && $probe['uptime'] !== null) ? (int) $probe['uptime'] : null;
    $gap = null;
    $upWarn = 0;
    if ($devUp !== null && $userUp !== null) {
        $gap = cpe_gap_abs($devUp, $userUp);
        if (cpe_gap_is_warn($devUp, $userUp)) {
            $upWarn = 1;
        }
    }
    // بعد معالجة (ريبوت): الساعة الجاية تقارن النسبة مو الثواني.
    // إذا بقت نفسها أو تحسّنت → اعتبره اتصلح وامسح التنبيه. إذا زادت النسبة يبقى.
    $fixGap = isset($row['fix_gap_sec']) && $row['fix_gap_sec'] !== null && $row['fix_gap_sec'] !== ''
        ? (int) $row['fix_gap_sec'] : null;
    $fixRatio = isset($row['fix_ratio_bp']) && $row['fix_ratio_bp'] !== null && $row['fix_ratio_bp'] !== ''
        ? (int) $row['fix_ratio_bp'] : null;
    $ratioNow = ($devUp !== null && $userUp !== null) ? cpe_gap_ratio_bp($devUp, $userUp) : null;
    $measured = ($devUp !== null && $userUp !== null);
    $hadFix = !empty($row['resolved_at']) && ($fixRatio !== null || $fixGap !== null);
    if ($upWarn === 1 && $hadFix && $measured) {
        $sameOrBetter = false;
        if ($fixRatio !== null && $ratioNow !== null) {
            // تسامح 3 نقاط مئوية حتى فرق الساعة ما يرجع التنبيه
            if ($ratioNow + 300 >= $fixRatio) {
                $sameOrBetter = true;
            }
        } elseif ($fixGap !== null && $gap !== null && $gap <= ($fixGap + 120)) {
            $sameOrBetter = true;
        }
        if ($sameOrBetter) {
            $upWarn = 0;
        }
    }
    $eth = !empty($probe['ok']) ? (int) $probe['eth'] : 0;
    $sessionRaw = trim((string) $onlineSince);
    $sessionTs = $sessionRaw !== '' ? strtotime($sessionRaw) : false;
    $session = $sessionTs ? date('Y-m-d H:i:s', $sessionTs) : $sessionRaw;
    $prevRaw = isset($row['eth_session']) ? trim((string) $row['eth_session']) : '';
    $prevTs = $prevRaw !== '' ? strtotime($prevRaw) : false;
    $prevSession = $prevTs ? date('Y-m-d H:i:s', $prevTs) : $prevRaw;
    $sameSession = ($session !== '' && $prevSession !== '' && $prevSession === $session);
    $prevEth = isset($row['eth_mbps']) ? (int) $row['eth_mbps'] : 0;
    $had10 = ($sameSession && !empty($row['eth_had_10'])) ? 1 : 0;
    if ($eth === 10) {
        $had10 = 1;
    } elseif ($eth <= 0 && $sameSession && $prevEth > 0) {
        $eth = $prevEth;
        $had10 = !empty($row['eth_had_10']) ? 1 : 0;
    }
    $linkWarn = ($eth === 10) ? 1 : 0;
    $ok = !empty($probe['ok']) ? 1 : 0;
    $err = $ok ? '' : (isset($probe['error']) ? (string) $probe['error'] : 'fail');
    $hadChecked = !empty($row['last_check_at']);
    $oldBad = $hadChecked && (
        !empty($row['link_warn'])
        || !empty($row['uptime_warn'])
        || (isset($row['login_ok']) && (int) $row['login_ok'] === 0)
        || (isset($row['eth_mbps']) && (int) $row['eth_mbps'] === 10)
    );
    $newBad = ($linkWarn === 1) || ($upWarn === 1) || ($ok !== 1);
    // بعد الفحص: لا نبقي حالة «تمت معالجته» — إما تنبيه فعلي أو سليم.
    // إذا ما انقرت القراءة نخلي أساس النسبة للساعة الجاية.
    $resolvedAt = null;
    $keepFixGap = null;
    $keepRatio = null;
    if ($hadFix && !$measured) {
        $resolvedAt = $row['resolved_at'];
        $keepFixGap = $fixGap;
        $keepRatio = $fixRatio;
        $upWarn = !empty($row['uptime_warn']) ? 1 : $upWarn;
    }
    try {
        $pdo->prepare(
            'INSERT INTO subscriber_cpe
                (tenant_id, username, kind, kind_session, user_custom, pass_custom, eth_mbps, eth_had_10, eth_session, dev_uptime, user_uptime, gap_sec, link_warn, uptime_warn, login_ok, last_error, resolved_at, fix_gap_sec, fix_ratio_bp, last_check_at, updated_at)
             VALUES (:t, :u, :k, :ks, :cu, :p, :eth, :h10, :sess, :du, :uu, :gap, :lw, :uw, :ok, :err, :ra, :fg, :rb, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                kind = VALUES(kind),
                kind_session = VALUES(kind_session),
                pass_custom = IF(VALUES(login_ok) = 1 AND CHAR_LENGTH(VALUES(pass_custom)) > 0, VALUES(pass_custom), pass_custom),
                eth_mbps = VALUES(eth_mbps),
                eth_had_10 = VALUES(eth_had_10),
                eth_session = VALUES(eth_session),
                dev_uptime = VALUES(dev_uptime),
                user_uptime = VALUES(user_uptime),
                gap_sec = VALUES(gap_sec),
                link_warn = VALUES(link_warn),
                uptime_warn = VALUES(uptime_warn),
                login_ok = VALUES(login_ok),
                last_error = VALUES(last_error),
                resolved_at = VALUES(resolved_at),
                fix_gap_sec = VALUES(fix_gap_sec),
                fix_ratio_bp = VALUES(fix_ratio_bp),
                last_check_at = NOW(),
                updated_at = NOW()'
        )->execute(array(
            ':t' => $tid,
            ':u' => $username,
            ':k' => $kind,
            ':ks' => isset($row['kind_session']) ? (string) $row['kind_session'] : trim((string) $onlineSince),
            ':cu' => isset($row['user_custom']) ? (string) $row['user_custom'] : '',
            ':p' => isset($row['pass_custom']) ? (string) $row['pass_custom'] : '',
            ':eth' => $eth > 0 ? $eth : null,
            ':h10' => $had10 ? 1 : 0,
            ':sess' => $session !== '' ? $session : null,
            ':du' => $devUp,
            ':uu' => $userUp,
            ':gap' => $gap,
            ':lw' => $linkWarn,
            ':uw' => $upWarn,
            ':ok' => $ok,
            ':err' => substr($err, 0, 80),
            ':ra' => $resolvedAt,
            ':fg' => $keepFixGap,
            ':rb' => $keepRatio,
        ));
    } catch (Exception $e) {
    }
    return $ok ? true : false;
}

function cpe_check_candidates($pdo, $limit = 1, $force = false, $tenantId = 0, $useAgentScope = false)
{
    cpe_check_ensure($pdo);
    $limit = (int) $limit;
    if ($limit < 1) {
        $limit = 1;
    }
    if ($limit > 800) {
        $limit = 800;
    }
    // أول اتصال: فحص فوري. بعدها عند كل ساعة من بداية الاتصال نفسه.
    // فصل ورجوع = جلسة جديدة، فينفحص فوراً ثم الساعة تُحسب من بدايتها.
    $due = $force
        ? '1=1'
        : '(p.last_check_at IS NULL
            OR p.eth_session IS NULL
            OR p.eth_session <> c.online_since
            OR (
                c.online_since IS NOT NULL
                AND TIMESTAMPDIFF(HOUR, c.online_since, NOW()) >= 1
                AND p.last_check_at < DATE_ADD(c.online_since, INTERVAL TIMESTAMPDIFF(HOUR, c.online_since, NOW()) HOUR)
            ))';
    $scope = '';
    if ($useAgentScope) {
        $scope = cpe_scope_sql('c');
    } elseif ((int) $tenantId > 0) {
        $scope = ' AND c.tenant_id = ' . (int) $tenantId;
    }
    try {
        return $pdo->query(
            'SELECT c.tenant_id, c.username, c.framed_ip, c.online_since, p.kind
             FROM sas_users_cache c
             INNER JOIN tenants t ON t.id = c.tenant_id AND t.cpe_watch_on = 1 AND CHAR_LENGTH(t.cpe_http_pass) > 0
             LEFT JOIN subscriber_cpe p ON p.tenant_id = c.tenant_id AND p.username = c.username
             WHERE c.is_online = 1
               AND c.framed_ip IS NOT NULL AND c.framed_ip <> ""
               AND ' . $due . $scope . '
             ORDER BY (p.last_check_at IS NULL OR p.eth_session IS NULL OR p.eth_session <> c.online_since) DESC, c.online_since ASC
             LIMIT ' . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return array();
    }
}

function cpe_queue_rows($pdo, $tenantId = 0, $isEn = false, $ownOnly = false)
{
    cpe_check_ensure($pdo);
    $scope = $ownOnly && (int) $tenantId > 0
        ? (' AND c.tenant_id = ' . (int) $tenantId)
        : cpe_scope_sql('c');
    if ($scope === '' && (int) $tenantId > 0) {
        $scope = ' AND c.tenant_id = ' . (int) $tenantId;
    }
    try {
        $rows = $pdo->query(
            'SELECT c.tenant_id, c.username, c.framed_ip, c.online_since, c.display_name,
                    p.kind, p.eth_mbps, p.eth_had_10, p.eth_session, p.link_warn, p.uptime_warn, p.login_ok, p.gap_sec,
                    p.last_error, p.resolved_at, p.last_check_at, p.user_custom
             FROM sas_users_cache c
             INNER JOIN tenants t ON t.id = c.tenant_id AND t.cpe_watch_on = 1 AND CHAR_LENGTH(t.cpe_http_pass) > 0
             LEFT JOIN subscriber_cpe p ON p.tenant_id = c.tenant_id AND p.username = c.username
             WHERE c.is_online = 1
               AND c.framed_ip IS NOT NULL AND c.framed_ip <> ""
               ' . $scope . '
             ORDER BY c.username ASC
             LIMIT 800'
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return array();
    }
    $out = array();
    foreach ($rows as $row) {
        if (!filter_var($row['framed_ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            continue;
        }
        $sess = isset($row['eth_session']) ? trim((string) $row['eth_session']) : '';
        $live = isset($row['online_since']) ? trim((string) $row['online_since']) : '';
        $sessTs = $sess !== '' ? strtotime($sess) : false;
        $liveTs = $live !== '' ? strtotime($live) : false;
        if ($liveTs && (!$sessTs || abs($sessTs - $liveTs) > 180)) {
            $row['eth_mbps'] = null;
            $row['link_warn'] = 0;
            $row['uptime_warn'] = 0;
            $row['last_check_at'] = null;
        }
        $out[] = cpe_row_view($row, $isEn);
    }
    return $out;
}

function cpe_check_slice($pdo, $config, $limit = 6, $force = false, $tenantId = 0)
{
    if (!$pdo) {
        return 0;
    }
    // حدّث أونلاين قبل الدوري حتى ما نطرق أجهزة طافية
    cpe_refresh_live_ips($pdo, $config, false, 25);
    $rows = cpe_check_candidates($pdo, $limit, $force, $tenantId, false);
    $n = 0;
    foreach ($rows as $row) {
        if (!filter_var($row['framed_ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            continue;
        }
        $tidRow = (int) $row['tenant_id'];
        if (!cpe_subscriber_live_target($pdo, $tidRow, $row['username'], $row['framed_ip'])) {
            continue;
        }
        $GLOBALS['cpe_check_tenant'] = $tidRow;
        cpe_check_one($pdo, $config, $row['username'], $row['framed_ip'], isset($row['online_since']) ? $row['online_since'] : '', $tidRow);
        $n++;
    }
    return $n;
}

function cpe_gap_format($sec)
{
    $sec = max(0, (int) $sec);
    $d = (int) floor($sec / 86400);
    $h = (int) floor(($sec % 86400) / 3600);
    $m = (int) floor(($sec % 3600) / 60);
    return sprintf('%02d:%02d:%02d', $d, $h, $m);
}

function cpe_row_view($row, $isEn = false)
{
    $eth = isset($row['eth_mbps']) ? (int) $row['eth_mbps'] : 0;
    $is10 = ($eth === 10) || !empty($row['link_warn']);
    $ethTxt = $eth === 1000 ? '1G' : ($eth > 0 ? ($eth . 'M') : '—');
    $ethTone = '';
    if ($eth === 10) {
        $ethTone = '10';
    } elseif ($eth > 0 && !empty($row['eth_had_10'])) {
        $ethTone = 'back';
    }
    $gap = isset($row['gap_sec']) ? (int) $row['gap_sec'] : 0;
    $loginOk = !isset($row['login_ok']) ? null : (int) $row['login_ok'];
    $checked = !empty($row['last_check_at']);
    $hasGap = $checked && !empty($row['uptime_warn']);
    $hasAuth = $checked && ($loginOk === 0);
    $problem = $is10 || $hasGap || $hasAuth;
    $resolvedAt = !empty($row['resolved_at']) ? strtotime((string) $row['resolved_at']) : 0;
    $fixed = ($checked && !$problem && $resolvedAt && (time() - $resolvedAt) < 86400);
    $ip = isset($row['framed_ip']) ? trim((string) $row['framed_ip']) : '';
    $ipUrl = '';
    if ($ip !== '') {
        $ipUrl = function_exists('sas_cpe_login_url') ? sas_cpe_login_url($ip) : ('http://' . $ip . '/');
        if ($ipUrl === '') {
            $ipUrl = 'http://' . $ip . '/';
        }
    }
    $isOnline = !isset($row['is_online']) ? 1 : (!empty($row['is_online']) ? 1 : 0);
    if (!$checked) {
        $state = 'pending';
        $note = $isEn ? 'Not checked yet' : 'بانتظار الفحص';
    } elseif ($is10) {
        $state = 'bad'; // أحمر — 10M فقط
        $note = $isEn ? 'Cable at 10M' : 'السلك يشتغل 10M';
    } elseif ($hasAuth) {
        $state = 'auth'; // برتقالي — فشل الدخول / تعذر القراءة
        $err = isset($row['last_error']) ? (string) $row['last_error'] : '';
        if ($err === 'status') {
            $note = $isEn ? 'Status read failed' : 'تعذر قراءة الحالة';
        } elseif ($err === 'unreach') {
            $note = $isEn ? 'Radio unreachable' : 'تعذر الوصول';
        } else {
            $note = $isEn ? 'Login failed' : 'فشل الدخول';
        }
    } elseif ($hasGap) {
        $state = 'gap'; // أزرق — فرق ابتائم
        $note = $isEn ? 'Uptime gap' : 'فرق الابتائم';
    } else {
        // بعد المعالجة أو السليم — نفس الحالة الطبيعية (بدون صف أصفر «تمت معالجته»)
        $state = 'ok';
        $note = $isEn ? 'OK' : 'سليم';
    }
    if (!$isOnline) {
        // الطافي: يبقى آخر فحص، مع ملاحظة واضحة — بدون أزرار دخول/معالجة
        $note = $isEn ? ('Offline · ' . $note) : ('طافي · ' . $note);
        $ipUrl = '';
    }
    return array(
        'username' => isset($row['username']) ? (string) $row['username'] : '',
        'framed_ip' => $ip,
        'ip_url' => $ipUrl,
        'kind' => cpe_kind_label(isset($row['kind']) ? $row['kind'] : 'ubnt'),
        'kind_code' => cpe_check_kind(isset($row['kind']) ? $row['kind'] : 'ubnt'),
        'cpe_user' => isset($row['user_custom']) ? trim((string) $row['user_custom']) : '',
        'eth' => $eth,
        'eth_txt' => $ethTxt,
        'eth_tone' => $ethTone,
        'is10' => $is10 ? 1 : 0,
        'is_online' => $isOnline,
        'state' => $state,
        'can_fix' => ($isOnline && $state === 'gap' && $ip !== '') ? 1 : 0,
        'can_cred' => ($isOnline && $state === 'auth' && (!isset($row['last_error']) || (string) $row['last_error'] !== 'unreach')) ? 1 : 0,
        'fixed' => $fixed ? 1 : 0,
        'pending' => ($state === 'pending') ? 1 : 0,
        'gap_txt' => ($gap > 0 || $hasGap) ? cpe_gap_format($gap) : '—',
        'note' => $note,
        'url' => function_exists('sas_user_url')
            ? sas_user_url(isset($row['username']) ? $row['username'] : '')
            : ('sas_user.php?u=' . rawurlencode(isset($row['username']) ? $row['username'] : '')),
    );
}

/**
 * ريبوت CPE المشترك وتسجيل معالجة فرق الابتائم
 */
function cpe_fix_gap_reboot($pdo, $config, $username, $tenantId = 0, $isEn = false)
{
    $username = trim((string) $username);
    if ($username === '' || !$pdo) {
        return array('ok' => false, 'error' => 'user');
    }
    cpe_check_ensure($pdo);
    $tid = (int) $tenantId;
    if ($tid <= 0 && function_exists('current_tenant_id')) {
        $tid = (int) current_tenant_id();
    }
    if ($tid <= 0) {
        $tid = 1;
    }
    $scope = cpe_scope_sql('c');
    if ($scope === '' && $tid > 0) {
        $scope = ' AND c.tenant_id = ' . $tid;
    }
    try {
        $st = $pdo->prepare(
            'SELECT c.tenant_id, c.username, c.framed_ip, p.gap_sec, p.dev_uptime, p.user_uptime, p.kind, p.user_custom, p.pass_custom
             FROM sas_users_cache c
             LEFT JOIN subscriber_cpe p ON p.tenant_id = c.tenant_id AND p.username = c.username
             WHERE c.username = :u
               AND c.framed_ip IS NOT NULL AND c.framed_ip <> ""
               ' . $scope . '
             LIMIT 1'
        );
        $st->execute(array(':u' => $username));
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $row = false;
    }
    if (!$row || !filter_var($row['framed_ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return array('ok' => false, 'error' => 'ip');
    }
    $tid = (int) $row['tenant_id'];
    $ip = trim((string) $row['framed_ip']);
    $saved = array(
        'kind' => isset($row['kind']) ? $row['kind'] : 'ubnt',
        'user_custom' => isset($row['user_custom']) ? $row['user_custom'] : '',
        'pass_custom' => isset($row['pass_custom']) ? $row['pass_custom'] : '',
        'tenant_id' => $tid,
    );
    list($user, $pass, $kind) = cpe_check_credentials($config, $saved, $pdo, $tid);
    if ($kind !== 'ubnt' || !function_exists('devices_ubiquiti_reboot')) {
        return array('ok' => false, 'error' => 'kind');
    }
    $reboot = array('ok' => false);
    $rebootPasses = cpe_login_passwords($pdo, $tid, $saved, $config);
    if (!$rebootPasses) {
        return array('ok' => false, 'error' => 'auth');
    }
    if (trim((string) $user) === '') {
        $user = 'ubnt';
    }
    foreach ($rebootPasses as $tryPass) {
        foreach (array('https://' . $ip, 'http://' . $ip) as $base) {
            $reboot = devices_ubiquiti_reboot($base, $user, $tryPass);
            if (!empty($reboot['ok'])) {
                break 2;
            }
        }
    }
    if (empty($reboot['ok'])) {
        return array('ok' => false, 'error' => isset($reboot['error']) ? $reboot['error'] : 'reboot');
    }
    $gapNow = isset($row['gap_sec']) ? (int) $row['gap_sec'] : 0;
    $ratioNow = cpe_gap_ratio_bp(
        isset($row['dev_uptime']) ? $row['dev_uptime'] : 0,
        isset($row['user_uptime']) ? $row['user_uptime'] : 0
    );
    try {
        $pdo->prepare(
            'INSERT INTO subscriber_cpe
                (tenant_id, username, kind, user_custom, pass_custom, uptime_warn, resolved_at, fix_gap_sec, fix_ratio_bp, updated_at)
             VALUES (:t, :u, :k, :cu, :p, 0, NOW(), :fg, :rb, NOW())
             ON DUPLICATE KEY UPDATE
                uptime_warn = 0,
                resolved_at = NOW(),
                fix_gap_sec = VALUES(fix_gap_sec),
                fix_ratio_bp = VALUES(fix_ratio_bp),
                updated_at = NOW()'
        )->execute(array(
            ':t' => $tid,
            ':u' => $username,
            ':k' => $kind,
            ':cu' => (string) $saved['user_custom'],
            ':p' => (string) $saved['pass_custom'],
            ':fg' => $gapNow,
            ':rb' => $ratioNow,
        ));
    } catch (Exception $e) {
    }
    $full = cpe_check_get($pdo, $tid, $username);
    if ($full && !empty($row['framed_ip'])) {
        $full['framed_ip'] = $row['framed_ip'];
    }
    return array(
        'ok' => true,
        'row' => $full ? cpe_row_view($full, $isEn) : null,
    );
}

function cpe_refresh_live_ips($pdo, $config, $force = false, $minInterval = 8)
{
    if (!$pdo || !is_array($config)) {
        return 0;
    }
    $minInterval = (int) $minInterval;
    if ($minInterval < 0) {
        $minInterval = 0;
    }
    $n = 0;
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
    $hasSas = true;
    if ($tid > 0 && function_exists('tenant_has_ready_sas_account')) {
        $hasSas = tenant_has_ready_sas_account($pdo, $tid);
    }
    if ($hasSas && function_exists('sas_refresh_online_flags_throttled')) {
        $n += (int) sas_refresh_online_flags_throttled($pdo, $config, $force ? 0 : $minInterval, (bool) $force);
    }
    if ($tid > 0 && function_exists('earthlink_refresh_online_for_tenant')) {
        try {
            $n += (int) earthlink_refresh_online_for_tenant($pdo, $tid, $force ? 8 : max(8, $minInterval));
        } catch (Exception $eEl) {
        }
    }
    return $n;
}

function cpe_ip_snapshot($pdo, $tenantId = 0, $usernames = null)
{
    if (!$pdo) {
        return array();
    }
    $scope = cpe_scope_sql('c');
    if ($scope === '' && (int) $tenantId > 0) {
        $scope = ' AND c.tenant_id = ' . (int) $tenantId;
    }
    $params = array();
    $userFilter = '';
    if (is_array($usernames) && $usernames) {
        $in = array();
        $i = 0;
        foreach ($usernames as $u) {
            $u = trim((string) $u);
            if ($u === '') {
                continue;
            }
            $key = ':u' . $i;
            $in[] = $key;
            $params[$key] = $u;
            $i++;
            if ($i >= 400) {
                break;
            }
        }
        if ($in) {
            $userFilter = ' AND c.username IN (' . implode(',', $in) . ')';
        }
    }
    try {
        $st = $pdo->prepare(
            'SELECT c.username, c.framed_ip, c.is_online
             FROM sas_users_cache c
             WHERE 1=1 ' . $scope . $userFilter . '
             LIMIT 900'
        );
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return array();
    }
    $out = array();
    foreach ($rows as $row) {
        $user = isset($row['username']) ? (string) $row['username'] : '';
        if ($user === '') {
            continue;
        }
        $ip = isset($row['framed_ip']) ? trim((string) $row['framed_ip']) : '';
        if ($ip !== '' && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip = '';
        }
        $ipUrl = '';
        if ($ip !== '') {
            $ipUrl = function_exists('sas_cpe_login_url') ? sas_cpe_login_url($ip) : ('http://' . $ip . '/');
            if ($ipUrl === '') {
                $ipUrl = 'http://' . $ip . '/';
            }
        }
        $out[$user] = array(
            'framed_ip' => $ip,
            'ip_url' => $ipUrl,
            'is_online' => !empty($row['is_online']) ? 1 : 0,
        );
    }
    return $out;
}

function cpe_check_named($pdo, $config, $username, $tenantId = 0, $refreshIps = true)
{
    $username = trim((string) $username);
    if ($username === '' || !$pdo) {
        return null;
    }
    if ((int) $tenantId <= 0 && function_exists('current_tenant_id')) {
        $tenantId = (int) current_tenant_id();
    }
    // حدّث آيبيات الأونلاين (مخنوق) قبل قراءة IP هذا المشترك
    if ($refreshIps) {
        cpe_refresh_live_ips($pdo, $config, false, 18);
    }
    $scope = cpe_scope_sql('c');
    if ($scope === '' && (int) $tenantId > 0) {
        $scope = ' AND c.tenant_id = ' . (int) $tenantId;
    }
    try {
        $st = $pdo->prepare(
            'SELECT c.tenant_id, c.username, c.framed_ip, c.online_since
             FROM sas_users_cache c
             WHERE c.username = :u
               AND c.is_online = 1
               AND c.framed_ip IS NOT NULL AND c.framed_ip <> ""
               ' . $scope . '
             LIMIT 1'
        );
        $st->execute(array(':u' => $username));
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $row = false;
    }
    if (!$row || !filter_var($row['framed_ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return null;
    }
    $tid = (int) $row['tenant_id'];
    $GLOBALS['cpe_check_tenant'] = $tid;
    cpe_check_one($pdo, $config, $row['username'], $row['framed_ip'], isset($row['online_since']) ? $row['online_since'] : '', $tid);
    $full = cpe_check_get($pdo, $tid, $row['username']);
    if (!$full) {
        return null;
    }
    $full['framed_ip'] = $row['framed_ip'];
    $full['is_online'] = 1;
    return $full;
}

function cpe_check_next($pdo, $config, $force = true, $tenantId = 0)
{
    if ((int) $tenantId <= 0 && function_exists('current_tenant_id')) {
        $tenantId = (int) current_tenant_id();
    }
    $cands = cpe_check_candidates($pdo, 1, $force, $tenantId, true);
    if (!$cands) {
        return null;
    }
    $row = $cands[0];
    if (!filter_var($row['framed_ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return null;
    }
    $tid = (int) $row['tenant_id'];
    if (!cpe_subscriber_live_target($pdo, $tid, $row['username'], $row['framed_ip'])) {
        return null;
    }
    $GLOBALS['cpe_check_tenant'] = $tid;
    cpe_check_one($pdo, $config, $row['username'], $row['framed_ip'], isset($row['online_since']) ? $row['online_since'] : '', $tid);
    $full = cpe_check_get($pdo, $tid, $row['username']);
    if (!$full) {
        return null;
    }
    $full['framed_ip'] = $row['framed_ip'];
    $full['is_online'] = 1;
    return $full;
}

function cpe_warn_map($pdo)
{
    static $map = null;
    if ($map !== null) {
        return $map;
    }
    $map = array();
    if (!$pdo) {
        return $map;
    }
    cpe_check_ensure($pdo);
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
    try {
        $sql = 'SELECT p.username, p.eth_mbps, p.link_warn
             FROM subscriber_cpe p
             INNER JOIN sas_users_cache c ON c.tenant_id = p.tenant_id AND c.username = p.username
             INNER JOIN tenants t ON t.id = p.tenant_id AND t.cpe_watch_on = 1
             WHERE (p.link_warn = 1 OR p.eth_mbps = 10)';
        if ($tid > 0) {
            $sql .= ' AND p.tenant_id = ' . $tid;
        }
        $sql .= cpe_scope_sql('c');
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $map[(string) $row['username']] = $row;
        }
    } catch (Exception $e) {
    }
    return $map;
}

function cpe_warn_html($username)
{
    $username = (string) $username;
    if (!isset($GLOBALS['pdo'])) {
        return '';
    }
    $map = cpe_warn_map($GLOBALS['pdo']);
    if (!isset($map[$username])) {
        return '';
    }
    $row = $map[$username];
    if (empty($row['link_warn']) && (int) (isset($row['eth_mbps']) ? $row['eth_mbps'] : 0) !== 10) {
        return '';
    }
    return '<span title="السلك على 10M" style="display:inline-flex;margin-inline-start:6px;padding:1px 6px;border-radius:999px;background:#fee2e2;color:#b91c1c;font-size:11px;font-weight:800;">10M</span>';
}

function cpe_link_map($pdo)
{
    static $map = null;
    if ($map !== null) {
        return $map;
    }
    $map = array();
    if (!$pdo) {
        return $map;
    }
    cpe_check_ensure($pdo);
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
    try {
        $sql = 'SELECT p.username, p.eth_mbps, p.eth_had_10, p.link_warn, p.uptime_warn, p.login_ok, p.last_error,
                    p.eth_session, c.online_since
             FROM subscriber_cpe p
             INNER JOIN sas_users_cache c ON c.tenant_id = p.tenant_id AND c.username = p.username
             WHERE p.last_check_at IS NOT NULL';
        if ($tid > 0) {
            $sql .= ' AND p.tenant_id = ' . $tid;
        }
        $sql .= cpe_scope_sql('c');
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $sess = isset($row['eth_session']) ? trim((string) $row['eth_session']) : '';
            $live = isset($row['online_since']) ? trim((string) $row['online_since']) : '';
            $sessTs = $sess !== '' ? strtotime($sess) : false;
            $liveTs = $live !== '' ? strtotime($live) : false;
            if ($liveTs && (!$sessTs || abs($sessTs - $liveTs) > 180)) {
                continue;
            }
            $map[(string) $row['username']] = $row;
        }
    } catch (Exception $e) {
    }
    return $map;
}

function cpe_eth_cell_html($username, $isEn = false)
{
    $username = (string) $username;
    if (!isset($GLOBALS['pdo'])) {
        return '—';
    }
    $map = cpe_link_map($GLOBALS['pdo']);
    if (!isset($map[$username])) {
        return '—';
    }
    $row = $map[$username];
    $eth = isset($row['eth_mbps']) ? (int) $row['eth_mbps'] : 0;
    $txt = $eth === 1000 ? '1G' : ($eth > 0 ? ($eth . 'M') : '—');
    $recovered = ($eth > 0 && $eth !== 10 && !empty($row['eth_had_10']));
    $tone = ($eth === 10) ? ' is-10' : ($recovered ? ' is-back' : '');
    $authFail = ($eth <= 0 && isset($row['login_ok']) && (string) $row['login_ok'] === '0'
        && isset($row['last_error']) && (string) $row['last_error'] === 'auth');
    $unreachFail = ($eth <= 0 && isset($row['login_ok']) && (string) $row['login_ok'] === '0'
        && isset($row['last_error']) && (string) $row['last_error'] === 'unreach');
    $is10 = ($eth === 10) || !empty($row['link_warn']);
    $hasGap = !empty($row['uptime_warn']);
    $tipSpeed = '';
    if ($unreachFail) {
        $tipSpeed = $isEn ? 'Could not reach the radio IP' : 'ما وصلنا لآيبي الراديو';
    } elseif ($authFail) {
        $tipSpeed = $isEn ? 'Radio rejected the shared password' : 'الراديو رفض الباسورد الموحد';
    } elseif ($recovered) {
        $tipSpeed = $isEn ? 'Was 10M, then returned to normal' : 'كانت 10 ورجعت طبيعي';
    }
    $html = '<span class="cpe-eth-cell"><span class="cpe-eth-num' . $tone . '"'
        . ($tipSpeed !== '' ? ' title="' . e($tipSpeed) . '"' : '')
        . '>' . e($txt) . '</span>';
    if ($is10 || $hasGap) {
        if ($is10 && $hasGap) {
            $tip = $isEn ? '10M and uptime gap. Click to fix' : '10M وفرق ابتائم. اضغط للمعالجة';
        } elseif ($is10) {
            $tip = $isEn ? 'Cable at 10M. Click to fix' : 'السلك 10M. اضغط للمعالجة';
        } else {
            $tip = $isEn ? 'Uptime gap. Click to fix' : 'فرق الابتائم. اضغط للمعالجة';
        }
        $html .= '<button type="button" class="cpe-fix-dot" data-cpe-fix="' . e($username) . '"'
            . ($is10 ? ' data-cpe-10="1"' : '')
            . ' title="' . e($tip) . '" aria-label="' . e($tip) . '"></button>';
    }
    $html .= '</span>';
    return $html;
}

function cpe_kind_label($kind)
{
    $kind = cpe_check_kind($kind);
    if ($kind === 'tplink') {
        return 'TP-LINK';
    }
    if ($kind === 'tenda') {
        return 'TENDA';
    }
    return 'Ubiquiti';
}

function cpe_alert_rows($pdo, $tenantId = 0)
{
    return cpe_status_rows($pdo, $tenantId, true);
}

function cpe_status_rows($pdo, $tenantId = 0, $alertsOnly = false, $ownOnly = false)
{
    cpe_check_ensure($pdo);
    $params = array();
    if ($alertsOnly) {
        $sql = 'SELECT p.*, c.framed_ip, c.display_name, c.is_online
            FROM subscriber_cpe p
            INNER JOIN sas_users_cache c ON c.tenant_id = p.tenant_id AND c.username = p.username
            WHERE p.last_check_at IS NOT NULL
              AND (p.link_warn = 1 OR p.uptime_warn = 1 OR p.login_ok = 0 OR p.eth_mbps = 10)';
    } else {
        // كل مشتركي الوكالة: المتصل ينفحص، والطافي يبقى ظاهر
        $sql = 'SELECT c.tenant_id, c.username, c.framed_ip, c.display_name, c.is_online,
                p.kind, p.user_custom, p.pass_custom, p.eth_mbps, p.eth_had_10, p.link_warn,
                p.uptime_warn, p.login_ok, p.gap_sec, p.last_error, p.resolved_at, p.last_check_at
            FROM sas_users_cache c
            INNER JOIN tenants t ON t.id = c.tenant_id AND t.cpe_watch_on = 1 AND CHAR_LENGTH(t.cpe_http_pass) > 0
            LEFT JOIN subscriber_cpe p ON p.tenant_id = c.tenant_id AND p.username = c.username
            WHERE c.username IS NOT NULL AND c.username <> ""';
    }
    // صفحة المتابعة تعرض وكالة الحساب فقط، إذا المتابعة مفعّلة عندها
    if ($ownOnly && (int) $tenantId > 0) {
        $sql .= ' AND c.tenant_id = ' . (int) $tenantId;
    } else {
        $sql .= cpe_scope_sql('c');
    }
    // 10M أحمر → فشل دخول برتقالي → فرق ابتائم أزرق → سليم
    $sql .= ' ORDER BY
                CASE WHEN c.is_online = 1 THEN 0 ELSE 1 END ASC,
                CASE
                    WHEN p.eth_mbps = 10 OR p.link_warn = 1 THEN 0
                    WHEN p.login_ok = 0 THEN 1
                    WHEN p.uptime_warn = 1 THEN 2
                    ELSE 3
                END ASC,
                CASE
                    WHEN p.eth_mbps IS NULL OR p.eth_mbps = 0 THEN 9999
                    ELSE p.eth_mbps
                END ASC,
                c.username ASC
              LIMIT 800';
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return array();
    }
}
