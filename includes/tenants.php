<?php

/**
 * شركات متعددة (tenants) — الداتا الحالية = tenant_id = 1
 * لا تمسح ديون ولا مشتركين؛ الكاش معزول لكل شركة.
 */

function ensure_tenants_schema($pdo, $config = null)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $stamp = dirname(__DIR__) . '/storage/cache/schema_tenants.txt';
    if (is_file($stamp) && (time() - (int) @filemtime($stamp)) < 3600) {
        return true;
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS tenants (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(120) NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            sas_enabled TINYINT(1) NOT NULL DEFAULT 0,
            sas_host VARCHAR(255) NULL DEFAULT NULL,
            sas_username VARCHAR(120) NULL DEFAULT NULL,
            sas_password VARCHAR(255) NULL DEFAULT NULL,
            sas_parent_id INT UNSIGNED NULL DEFAULT 1,
            sas_default_password VARCHAR(120) NULL DEFAULT NULL,
            sas_activate_units INT UNSIGNED NOT NULL DEFAULT 1,
            sas_extend_method VARCHAR(32) NOT NULL DEFAULT \'reward_points\',
            sas_extend_profile_id INT UNSIGNED NOT NULL DEFAULT 0,
            sas_on_failure VARCHAR(16) NOT NULL DEFAULT \'warn\',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );

    $exists = $pdo->query('SELECT id FROM tenants WHERE id = 1')->fetch();
    if (!$exists) {
        $pdo->exec("INSERT INTO tenants (id, name, is_active) VALUES (1, 'الشركة الافتراضية', 1)");
    }

    // نسخ إعدادات الساس الحالية إلى tenant 1 إن كانت فارغة
    try {
        $row = $pdo->query('SELECT sas_host, sas_username FROM tenants WHERE id = 1')->fetch();
        $needCopy = $row && (empty($row['sas_host']) || empty($row['sas_username']));
        if ($needCopy && is_array($config) && !empty($config['sas']) && is_array($config['sas'])) {
            $s = $config['sas'];
            $pdo->prepare(
                'UPDATE tenants SET
                    sas_enabled = :en,
                    sas_host = :h,
                    sas_username = :u,
                    sas_password = :p,
                    sas_parent_id = :pid,
                    sas_default_password = :dp,
                    sas_activate_units = :au,
                    sas_extend_method = :em,
                    sas_extend_profile_id = :ep,
                    sas_on_failure = :of
                 WHERE id = 1
                   AND (sas_host IS NULL OR sas_host = \'\' OR sas_username IS NULL OR sas_username = \'\')'
            )->execute(array(
                ':en' => !empty($s['enabled']) ? 1 : 0,
                ':h' => isset($s['host']) ? preg_replace('#^https?://#i', '', rtrim(trim((string) $s['host']), '/')) : '',
                ':u' => isset($s['username']) ? trim((string) $s['username']) : '',
                ':p' => isset($s['password']) ? (string) $s['password'] : '',
                ':pid' => isset($s['parent_id']) ? (int) $s['parent_id'] : 1,
                ':dp' => isset($s['default_password']) ? (string) $s['default_password'] : '',
                ':au' => max(1, isset($s['activate_units']) ? (int) $s['activate_units'] : 1),
                ':em' => (isset($s['extend_method']) && $s['extend_method'] === 'credit') ? 'credit' : 'reward_points',
                ':ep' => isset($s['extend_profile_id']) ? (int) $s['extend_profile_id'] : 0,
                ':of' => (isset($s['on_failure']) && $s['on_failure'] === 'rollback') ? 'rollback' : 'warn',
            ));
        }
    } catch (Exception $e) {
    }

    tenants_ensure_column($pdo, 'admin_users', 'tenant_id', 'INT UNSIGNED NOT NULL DEFAULT 1');
    tenants_ensure_column($pdo, 'admin_users', 'last_login_ip', 'VARCHAR(45) NULL DEFAULT NULL');
    tenants_ensure_column($pdo, 'admin_users', 'last_login_at', 'DATETIME NULL DEFAULT NULL');
    tenants_ensure_column($pdo, 'subscribers', 'tenant_id', 'INT UNSIGNED NOT NULL DEFAULT 1');
    try {
        $pdo->exec('UPDATE admin_users SET tenant_id = 1 WHERE tenant_id IS NULL OR tenant_id = 0');
    } catch (Exception $e) {
    }
    try {
        $pdo->exec('UPDATE subscribers SET tenant_id = 1 WHERE tenant_id IS NULL OR tenant_id = 0');
    } catch (Exception $e) {
    }
    try {
        $pdo->exec('ALTER TABLE admin_users ADD INDEX idx_admin_tenant (tenant_id)');
    } catch (Exception $e) {
    }
    try {
        $pdo->exec('ALTER TABLE subscribers ADD INDEX idx_sub_tenant (tenant_id)');
    } catch (Exception $e) {
    }

    // كاش الساس: tenant_id + PK مركّب
    if (function_exists('ensure_sas_users_cache_table')) {
        ensure_sas_users_cache_table($pdo);
    }
    tenants_ensure_column($pdo, 'sas_users_cache', 'tenant_id', 'INT UNSIGNED NOT NULL DEFAULT 1');
    try {
        $pdo->exec('UPDATE sas_users_cache SET tenant_id = 1 WHERE tenant_id IS NULL OR tenant_id = 0');
    } catch (Exception $e) {
    }
    tenants_migrate_sas_cache_pk($pdo);
    tenants_migrate_sync_meta($pdo);

    // أسعار كروت الوكلاء
    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS agent_card_prices (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT UNSIGNED NOT NULL DEFAULT 1,
                agent_user_id INT UNSIGNED NOT NULL,
                profile_id INT UNSIGNED NOT NULL DEFAULT 0,
                profile_name VARCHAR(120) NOT NULL DEFAULT "",
                wholesale_price DECIMAL(12,2) NOT NULL DEFAULT 0,
                agent_price DECIMAL(12,2) NOT NULL DEFAULT 0,
                updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_agent_price (agent_user_id, profile_id, profile_name(60)),
                KEY idx_price_tenant (tenant_id),
                KEY idx_price_agent (agent_user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    } catch (Exception $e) {
    }

    // tenant_id على جداول الكروت (وراثة لاحقة من الوكيل)
    if (function_exists('ensure_card_accounting_tables')) {
        try {
            ensure_card_accounting_tables($pdo);
        } catch (Exception $e) {
        }
    }
    tenants_ensure_column($pdo, 'agent_card_stock', 'tenant_id', 'INT UNSIGNED NOT NULL DEFAULT 1');
    tenants_ensure_column($pdo, 'agent_card_transfers', 'tenant_id', 'INT UNSIGNED NOT NULL DEFAULT 1');
    tenants_ensure_column($pdo, 'agent_card_payments', 'tenant_id', 'INT UNSIGNED NOT NULL DEFAULT 1');

    // اشتراك SaaS للوكلاء
    tenants_ensure_column($pdo, 'tenants', 'status', "VARCHAR(20) NOT NULL DEFAULT 'active'");
    tenants_ensure_column($pdo, 'tenants', 'owner_user_id', 'INT UNSIGNED NULL DEFAULT NULL');
    tenants_ensure_column($pdo, 'tenants', 'trial_ends_at', 'DATETIME NULL DEFAULT NULL');
    tenants_ensure_column($pdo, 'tenants', 'subscription_expires_at', 'DATETIME NULL DEFAULT NULL');
    tenants_ensure_column($pdo, 'tenants', 'plan_code', "VARCHAR(32) NULL DEFAULT NULL");
    tenants_ensure_column($pdo, 'tenants', 'contact_phone', 'VARCHAR(32) NULL DEFAULT NULL');
    tenants_ensure_column($pdo, 'tenants', 'contact_email', 'VARCHAR(150) NULL DEFAULT NULL');
    tenants_ensure_column($pdo, 'tenants', 'company_email', 'VARCHAR(150) NULL DEFAULT NULL');
    tenants_ensure_column($pdo, 'tenants', 'company_address', 'VARCHAR(255) NULL DEFAULT NULL');
    tenants_ensure_column($pdo, 'tenants', 'company_about', 'TEXT NULL');
    tenants_ensure_column($pdo, 'tenants', 'company_logo', 'VARCHAR(255) NULL DEFAULT NULL');
    tenants_ensure_column($pdo, 'tenants', 'company_map_url', 'VARCHAR(500) NULL DEFAULT NULL');
    tenants_ensure_column($pdo, 'tenants', 'wa_templates', 'LONGTEXT NULL');
    tenants_ensure_column($pdo, 'tenants', 'sas_company_id', 'INT UNSIGNED NULL DEFAULT NULL');
    try {
        $pdo->exec("UPDATE tenants SET status = 'active' WHERE id = 1 AND (status IS NULL OR status = '')");
    } catch (Exception $e) {
    }
    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS subscription_payments (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT UNSIGNED NOT NULL,
                amount DECIMAL(12,2) NOT NULL DEFAULT 0,
                currency VARCHAR(16) NOT NULL DEFAULT "IQD",
                plan_code VARCHAR(32) NULL DEFAULT NULL,
                period_days INT UNSIGNED NOT NULL DEFAULT 30,
                zaincash_id VARCHAR(64) NULL DEFAULT NULL,
                order_id VARCHAR(120) NULL DEFAULT NULL,
                status VARCHAR(20) NOT NULL DEFAULT "initiated",
                raw_response TEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                paid_at DATETIME NULL DEFAULT NULL,
                KEY idx_pay_tenant (tenant_id),
                KEY idx_pay_order (order_id),
                KEY idx_pay_zc (zaincash_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    } catch (Exception $e) {
    }
}

function tenants_ensure_column($pdo, $table, $col, $sqlType)
{
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $table);
    $col = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $col);
    if ($table === '' || $col === '') {
        return;
    }
    try {
        $chk = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($table))->fetch();
        if (!$chk) {
            return;
        }
        $c = $pdo->query('SHOW COLUMNS FROM `' . $table . '` LIKE ' . $pdo->quote($col))->fetch();
        if (!$c) {
            $pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $col . '` ' . $sqlType);
        }
    } catch (Exception $e) {
    }
}

function tenants_sas_cache_pk_is_ok($pdo)
{
    try {
        $pk = $pdo->query("SHOW KEYS FROM sas_users_cache WHERE Key_name = 'PRIMARY'")->fetchAll();
        $cols = array();
        foreach ($pk as $r) {
            $cols[] = isset($r['Column_name']) ? $r['Column_name'] : '';
        }
        // مفتاح ثلاثي: نفس اليوزر يُسمح به لأكثر من رسلر/مزود (ساس + إيرث)
        return in_array('tenant_id', $cols, true)
            && in_array('username', $cols, true)
            && in_array('sas_account_id', $cols, true)
            && count($cols) >= 3;
    } catch (Exception $e) {
        return false;
    }
}

function tenants_migrate_sas_cache_pk($pdo)
{
    static $pkDone = false;
    static $pkOk = false;
    if ($pkDone && $pkOk) {
        return $pkOk;
    }
    // مسار سريع: المفتاح المركّب جاهز — بدون SHOW COLUMNS / UPDATE كامل للكاش
    if (tenants_sas_cache_pk_is_ok($pdo)) {
        $pkDone = true;
        $pkOk = true;
        return true;
    }
    if (function_exists('ensure_sas_users_cache_table')) {
        try {
            ensure_sas_users_cache_table($pdo);
        } catch (Exception $e) {
        }
    }
    tenants_ensure_column($pdo, 'sas_users_cache', 'tenant_id', 'INT UNSIGNED NOT NULL DEFAULT 1');
    tenants_ensure_column($pdo, 'sas_users_cache', 'sas_account_id', 'INT UNSIGNED NOT NULL DEFAULT 0');
    try {
        $pdo->exec('UPDATE sas_users_cache SET tenant_id = 1 WHERE tenant_id IS NULL OR tenant_id = 0');
    } catch (Exception $e) {
    }
    try {
        $pdo->exec('UPDATE sas_users_cache SET sas_account_id = 0 WHERE sas_account_id IS NULL');
    } catch (Exception $e) {
    }
    if (tenants_sas_cache_pk_is_ok($pdo)) {
        $pkDone = true;
        $pkOk = true;
        return true;
    }
    try {
        try {
            $pdo->exec('ALTER TABLE sas_users_cache DROP PRIMARY KEY');
        } catch (Exception $e) {
        }
        // إيرث ونور قد يشتركان بنفس اليوزر — صف لكل حساب رسلر
        $pdo->exec('ALTER TABLE sas_users_cache ADD PRIMARY KEY (tenant_id, username, sas_account_id)');
    } catch (Exception $e) {
        $pkDone = false;
        $pkOk = false;
        return false;
    }
    try {
        $pdo->exec('ALTER TABLE sas_users_cache ADD INDEX idx_sas_tenant (tenant_id)');
    } catch (Exception $e) {
    }
    $pkOk = tenants_sas_cache_pk_is_ok($pdo);
    $pkDone = $pkOk;
    if ($pkOk) {
        $stampDir = dirname(__DIR__) . '/storage/cache';
        if (!is_dir($stampDir)) {
            @mkdir($stampDir, 0775, true);
        }
        @touch($stampDir . '/schema_tenants.txt');
    }
    return $pkOk;
}

function tenants_migrate_sync_meta($pdo)
{
    tenants_ensure_column($pdo, 'sas_sync_meta', 'tenant_id', 'INT UNSIGNED NOT NULL DEFAULT 1');
    try {
        $pdo->exec('UPDATE sas_sync_meta SET tenant_id = 1 WHERE id = 1 AND (tenant_id IS NULL OR tenant_id = 0)');
    } catch (Exception $e) {
    }
    // صف لكل tenant لاحقاً؛ نضمن صف tenant=1
    try {
        $has = $pdo->query('SELECT tenant_id FROM sas_sync_meta WHERE tenant_id = 1 LIMIT 1')->fetch();
        if (!$has) {
            $pdo->exec('INSERT INTO sas_sync_meta (id, tenant_id, last_count) VALUES (1, 1, 0)');
        }
    } catch (Exception $e) {
    }
    try {
        $pdo->exec('ALTER TABLE sas_sync_meta ADD UNIQUE KEY uq_sync_tenant (tenant_id)');
    } catch (Exception $e) {
    }
}

function current_tenant_id()
{
    if (!empty($GLOBALS['portal_warm_tenant_id'])) {
        return max(1, (int) $GLOBALS['portal_warm_tenant_id']);
    }
    if (!empty($_SESSION['admin_tenant_id'])) {
        $t = (int) $_SESSION['admin_tenant_id'];
        if ($t > 0) {
            return $t;
        }
    }
    if (function_exists('current_admin')) {
        $a = current_admin();
        if ($a && !empty($a['tenant_id'])) {
            return max(1, (int) $a['tenant_id']);
        }
    }
    return 1;
}

function tenant_scope_sql($alias = 's')
{
    $a = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $alias);
    if ($a === '') {
        $a = 's';
    }
    return ' AND ' . $a . '.tenant_id = ' . (int) current_tenant_id();
}

function tenant_row($pdo, $tenantId = null)
{
    $tenantId = $tenantId === null ? current_tenant_id() : max(1, (int) $tenantId);
    try {
        ensure_tenants_schema($pdo);
        $st = $pdo->prepare('SELECT * FROM tenants WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $tenantId));
        $row = $st->fetch();
        return $row ? $row : null;
    } catch (Exception $e) {
        return null;
    }
}

/**
 * إعدادات ساس للشركة — مع سقوط آمن لإعدادات النظام الحالية لـ tenant 1
 */
function sas_config_for_tenant($pdo, $config, $tenantId = null)
{
    $tenantId = $tenantId === null ? current_tenant_id() : max(1, (int) $tenantId);
    $base = function_exists('sas_config') ? sas_config($config) : array(
        'enabled' => false,
        'host' => '',
        'username' => '',
        'password' => '',
        'parent_id' => 1,
        'default_password' => '',
        'activate_units' => 1,
        'extend_method' => 'reward_points',
        'extend_profile_id' => 0,
        'on_failure' => 'warn',
    );

    // حسابات ريسيلر متعددة — استخدم الافتراضي إن وُجد
    if (function_exists('ensure_tenant_sas_accounts_schema')) {
        ensure_tenant_sas_accounts_schema($pdo);
    }
    if (function_exists('tenant_sas_account_default')) {
        $acc = tenant_sas_account_default($pdo, $tenantId);
        if ($acc && trim((string) $acc['sas_host']) !== '' && trim((string) $acc['sas_username']) !== '') {
            $cfg = sas_config_from_account_row($acc);
            $cfg['tenant_id'] = $tenantId;
            return $cfg;
        }
    }

    $row = tenant_row($pdo, $tenantId);
    if (!$row) {
        return $base;
    }

    $host = isset($row['sas_host']) ? trim((string) $row['sas_host']) : '';
    $user = isset($row['sas_username']) ? trim((string) $row['sas_username']) : '';
    // tenant 1: إذا فاضي استخدم الإعدادات العامة
    if ($tenantId === 1 && ($host === '' || $user === '')) {
        return $base;
    }

    return array(
        'enabled' => !empty($row['sas_enabled']),
        'host' => preg_replace('#^https?://#i', '', rtrim($host, '/')),
        'username' => $user,
        'password' => isset($row['sas_password']) ? (string) $row['sas_password'] : '',
        'parent_id' => isset($row['sas_parent_id']) ? (int) $row['sas_parent_id'] : 1,
        'default_password' => isset($row['sas_default_password']) ? (string) $row['sas_default_password'] : '',
        'activate_units' => isset($row['sas_activate_units']) ? max(0, (int) $row['sas_activate_units']) : 1,
        'extend_method' => (isset($row['sas_extend_method']) && $row['sas_extend_method'] === 'credit') ? 'credit' : 'reward_points',
        'extend_profile_id' => isset($row['sas_extend_profile_id']) ? (int) $row['sas_extend_profile_id'] : 0,
        'on_failure' => (isset($row['sas_on_failure']) && $row['sas_on_failure'] === 'rollback') ? 'rollback' : 'warn',
        'tenant_id' => $tenantId,
    );
}

function sas_make_connector_for_tenant($pdo, $config, $tenantId = null)
{
    if (!class_exists('SASConnector')) {
        return null;
    }
    $s = sas_config_for_tenant($pdo, $config, $tenantId);
    if (empty($s['host']) || $s['username'] === '' || $s['password'] === '') {
        return null;
    }
    if (function_exists('sas_host_looks_earthlink') && sas_host_looks_earthlink($s['host'])) {
        return null;
    }
    $api = new SASConnector($s['host'], $s['username'], $s['password'], 'acp');
    sas_attach_reclaim_account($pdo, $api, $s['host'], $s['username']);
    return $api;
}

function sas_attach_reclaim_account($pdo, $api, $host, $currentUser)
{
    if (!$pdo || !$api || !method_exists($api, 'setReclaimAccount')) {
        return;
    }
    $currentUser = trim((string) $currentUser);
    $host = strtolower(preg_replace('#^https?://#i', '', rtrim(trim((string) $host), '/')));
    if ($host === '' || strcasecmp($currentUser, 'wifi') === 0) {
        return;
    }
    try {
        $st = $pdo->query("SELECT sas_host, sas_username, sas_password FROM tenant_sas_accounts WHERE sas_username = 'wifi'");
        $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : array();
    } catch (Exception $e) {
        return;
    }
    if (!is_array($rows)) {
        return;
    }
    foreach ($rows as $r) {
        if (!is_array($r)) {
            continue;
        }
        $h = strtolower(preg_replace('#^https?://#i', '', rtrim(trim((string) $r['sas_host']), '/')));
        $pass = isset($r['sas_password']) ? (string) $r['sas_password'] : '';
        if ($h === $host && $pass !== '') {
            $api->setReclaimAccount('wifi', $pass);
            return;
        }
    }
}

function tenant_save($pdo, $tenantId, $fields)
{
    $tenantId = (int) $tenantId;
    if ($tenantId <= 0 || !is_array($fields) || !$fields) {
        return false;
    }
    $allow = array(
        'name', 'is_active', 'sas_enabled', 'sas_host', 'sas_username', 'sas_password',
        'sas_parent_id', 'sas_default_password', 'sas_activate_units', 'sas_extend_method',
        'sas_extend_profile_id', 'sas_on_failure',
        'status', 'owner_user_id', 'trial_ends_at', 'subscription_expires_at', 'plan_code', 'contact_phone', 'contact_email',
        'company_email', 'company_address', 'company_about', 'company_logo', 'company_map_url', 'wa_templates', 'sas_company_id',
    );
    $cols = array();
    $params = array(':id' => $tenantId);
    foreach ($fields as $k => $v) {
        if (!in_array($k, $allow, true)) {
            continue;
        }
        if ($k === 'wa_templates' && is_array($v)) {
            $flags = 0;
            if (defined('JSON_UNESCAPED_UNICODE')) {
                $flags |= JSON_UNESCAPED_UNICODE;
            }
            $v = json_encode($v, $flags);
        }
        $cols[] = '`' . $k . '` = :' . $k;
        $params[':' . $k] = $v;
    }
    if (!$cols) {
        return false;
    }
    try {
        $pdo->prepare('UPDATE tenants SET ' . implode(', ', $cols) . ' WHERE id = :id')->execute($params);
        return true;
    } catch (Exception $e) {
        return false;
    }
}

function tenant_create($pdo, $name, $sasFields = array())
{
    $name = trim((string) $name);
    if ($name === '') {
        return array(0, 'اسم الشركة مطلوب');
    }
    ensure_tenants_schema($pdo);
    try {
        $st = $pdo->prepare(
            'INSERT INTO tenants (name, is_active, sas_enabled, sas_host, sas_username, sas_password, sas_parent_id,
                sas_default_password, sas_activate_units, sas_extend_method, sas_extend_profile_id, sas_on_failure)
             VALUES (:n, 1, :en, :h, :u, :p, :pid, :dp, :au, :em, :ep, :of)'
        );
        $st->execute(array(
            ':n' => $name,
            ':en' => !empty($sasFields['sas_enabled']) ? 1 : 0,
            ':h' => isset($sasFields['sas_host']) ? preg_replace('#^https?://#i', '', rtrim(trim((string) $sasFields['sas_host']), '/')) : '',
            ':u' => isset($sasFields['sas_username']) ? trim((string) $sasFields['sas_username']) : '',
            ':p' => isset($sasFields['sas_password']) ? (string) $sasFields['sas_password'] : '',
            ':pid' => isset($sasFields['sas_parent_id']) ? (int) $sasFields['sas_parent_id'] : 1,
            ':dp' => isset($sasFields['sas_default_password']) ? (string) $sasFields['sas_default_password'] : '',
            ':au' => max(1, isset($sasFields['sas_activate_units']) ? (int) $sasFields['sas_activate_units'] : 1),
            ':em' => (isset($sasFields['sas_extend_method']) && $sasFields['sas_extend_method'] === 'credit') ? 'credit' : 'reward_points',
            ':ep' => isset($sasFields['sas_extend_profile_id']) ? (int) $sasFields['sas_extend_profile_id'] : 0,
            ':of' => (isset($sasFields['sas_on_failure']) && $sasFields['sas_on_failure'] === 'rollback') ? 'rollback' : 'warn',
        ));
        $id = (int) $pdo->lastInsertId();
        if ($id > 0) {
            try {
                $pdo->prepare(
                    'INSERT INTO sas_sync_meta (id, tenant_id, last_count) VALUES (:id, :t, 0)
                     ON DUPLICATE KEY UPDATE tenant_id = VALUES(tenant_id)'
                )->execute(array(':id' => min(255, $id), ':t' => $id));
            } catch (Exception $e) {
                try {
                    $pdo->prepare('INSERT IGNORE INTO sas_sync_meta (id, tenant_id, last_count) VALUES (1, :t, 0)')
                        ->execute(array(':t' => $id));
                } catch (Exception $e2) {
                }
            }
        }
        return array($id, '');
    } catch (Exception $e) {
        return array(0, 'تعذر إنشاء الشركة');
    }
}

function tenants_list($pdo)
{
    ensure_tenants_schema($pdo);
    try {
        return $pdo->query('SELECT * FROM tenants ORDER BY id ASC')->fetchAll();
    } catch (Exception $e) {
        return array();
    }
}

/**
 * شركات الإدمن اللي عليها هوست ساس — لاختيار الوكالة
 * يفضّل جدول platform_companies ثم القديم من tenants
 */
function tenants_sas_company_catalog($pdo, $config = null)
{
    if (function_exists('ensure_platform_companies_schema')) {
        ensure_platform_companies_schema($pdo);
    }
    if (function_exists('platform_companies_list')) {
        $pc = platform_companies_list($pdo, true);
        if ($pc) {
            $out = array();
            foreach ($pc as $r) {
                $prov = function_exists('platform_company_normalize_provider')
                    ? platform_company_normalize_provider(isset($r['provider_type']) ? $r['provider_type'] : 'sas')
                    : 'sas';
                $out[] = array(
                    'id' => (int) $r['id'],
                    'name' => $r['name'],
                    'sas_host' => $r['sas_host'],
                    'provider_type' => $prov,
                    'logo_path' => isset($r['logo_path']) ? $r['logo_path'] : '',
                    'sas_enabled' => 1,
                    'owner_user_id' => null,
                    '_from' => 'platform',
                );
            }
            return $out;
        }
    }
    ensure_tenants_schema($pdo);
    $raw = array();
    try {
        $raw = $pdo->query(
            "SELECT id, name, sas_host, sas_enabled, owner_user_id
             FROM tenants
             WHERE is_active = 1
               AND sas_host IS NOT NULL AND TRIM(sas_host) <> ''
             ORDER BY
               CASE WHEN id = 1 THEN 0
                    WHEN owner_user_id IS NULL OR owner_user_id = 0 THEN 1
                    ELSE 2 END,
               id ASC"
        )->fetchAll();
        if (!is_array($raw)) {
            $raw = array();
        }
    } catch (Exception $e) {
        $raw = array();
    }
    $has1 = false;
    foreach ($raw as $r) {
        if ((int) $r['id'] === 1) {
            $has1 = true;
            break;
        }
    }
    if (!$has1 && is_array($config) && function_exists('sas_config')) {
        $base = sas_config($config);
        $h = isset($base['host']) ? trim((string) $base['host']) : '';
        if ($h !== '') {
            array_unshift($raw, array(
                'id' => 1,
                'name' => 'الشركة الرئيسية',
                'sas_host' => $h,
                'sas_enabled' => !empty($base['enabled']) ? 1 : 0,
                'owner_user_id' => null,
            ));
        }
    }
    $out = array();
    $seenHost = array();
    foreach ($raw as $r) {
        $h = strtolower(preg_replace('#^https?://#i', '', rtrim(trim((string) $r['sas_host']), '/')));
        if ($h === '' || isset($seenHost[$h])) {
            continue;
        }
        $seenHost[$h] = true;
        $out[] = $r;
    }
    return $out;
}

/**
 * هوست الشركة المختارة (لربط وكالة)
 */
function tenant_company_sas_host($pdo, $companyId, $config = null)
{
    $companyId = (int) $companyId;
    if ($companyId <= 0) {
        return '';
    }
    // أولاً كتالوج المنصة
    if (function_exists('platform_company_row')) {
        $pc = platform_company_row($pdo, $companyId);
        if ($pc && isset($pc['sas_host']) && trim((string) $pc['sas_host']) !== '') {
            return preg_replace('#^https?://#i', '', rtrim(trim((string) $pc['sas_host']), '/'));
        }
    }
    $row = tenant_row($pdo, $companyId);
    if ($row && isset($row['sas_host']) && trim((string) $row['sas_host']) !== '') {
        return preg_replace('#^https?://#i', '', rtrim(trim((string) $row['sas_host']), '/'));
    }
    if ($companyId === 1 && is_array($config) && function_exists('sas_config')) {
        $base = sas_config($config);
        $h = isset($base['host']) ? trim((string) $base['host']) : '';
        return $h !== '' ? preg_replace('#^https?://#i', '', rtrim($h, '/')) : '';
    }
    return '';
}

function is_super_admin_user($user = null)
{
    if ($user === null && function_exists('current_admin')) {
        $user = current_admin();
    }
    if (!$user || !is_array($user)) {
        return false;
    }
    $role = isset($user['role']) ? (string) $user['role'] : '';
    if ($role !== 'admin') {
        return false;
    }
    // سوبر أدمن = أدمن على tenant 1 أو بدون قيد شركة أخرى
    $tid = isset($user['tenant_id']) ? (int) $user['tenant_id'] : 1;
    return $tid <= 1;
}

/**
 * فحص اتصال ساس بدون حفظ — يرجع [ok, message]
 */
function tenant_test_sas_connection($host, $username, $password, $otp = '')
{
    $host = preg_replace('#^https?://#i', '', rtrim(trim((string) $host), '/'));
    $username = trim((string) $username);
    $password = (string) $password;
    $otp = trim((string) $otp);
    if ($host === '' || $username === '' || $password === '') {
        return array(false, 'أكمل الرابط واسم المستخدم وكلمة المرور');
    }
    if (function_exists('sas_host_looks_earthlink') && sas_host_looks_earthlink($host)) {
        return array(false, 'هذا الحساب Earthlink وليس ساس');
    }
    if (!class_exists('SASConnector')) {
        return array(false, 'مكتبة الساس غير محمّلة');
    }
    try {
        $api = new SASConnector($host, $username, $password, 'acp');
        if (method_exists($api, 'setTimeout')) {
            $api->setTimeout(20);
        }
        if (!$api->login($otp)) {
            $err = method_exists($api, 'getLastError') ? (string) $api->getLastError() : '';
            if ($err === 'OTP_REQUIRED' || $err === 'OTP_INVALID') {
                return array(false, $err);
            }
            $errLow = strtolower($err);
            if ($err === '' || strpos($errLow, 'pass') !== false || strpos($errLow, 'user') !== false
                || strpos($errLow, 'auth') !== false || strpos($errLow, 'login') !== false
                || strpos($errLow, 'credential') !== false || strpos($err, 'باسورد') !== false
                || strpos($err, 'مستخدم') !== false) {
                return array(false, 'خطأ باسم المستخدم أو كلمة المرور');
            }
            if (strpos($errLow, 'resolve') !== false || strpos($errLow, 'connect') !== false
                || strpos($errLow, 'timeout') !== false || strpos($errLow, 'curl') !== false) {
                return array(false, 'غير متصل — تعذر الوصول لرابط الساس');
            }
            return array(false, $err);
        }
        return array(true, 'متصل بهذا المكان');
    } catch (Exception $e) {
        $msg = $e->getMessage();
        $low = strtolower($msg);
        if (strpos($low, 'pass') !== false || strpos($low, 'auth') !== false || strpos($low, 'login') !== false) {
            return array(false, 'خطأ باسم المستخدم أو كلمة المرور');
        }
        if (strpos($low, 'resolve') !== false || strpos($low, 'connect') !== false || strpos($low, 'timeout') !== false) {
            return array(false, 'غير متصل — تعذر الوصول لرابط الساس');
        }
        return array(false, $msg);
    }
}

/** حالة الساس للواجهة — لا تمسح داتا عند الفشل */
function sas_connection_status($pdo, $config, $tenantId = null, $live = true)
{
    $tenantId = $tenantId === null ? current_tenant_id() : max(1, (int) $tenantId);
    $out = array(
        'ok' => false,
        'ready' => false,
        'label' => 'غير مضبوط',
        'detail' => '',
        'tenant_id' => $tenantId,
    );
    $s = sas_config_for_tenant($pdo, $config, $tenantId);
    $earthlinkOnly = false;
    if ($pdo && function_exists('tenant_sas_accounts_ready') && function_exists('tenant_has_ready_sas_account')) {
        $readyAny = tenant_sas_accounts_ready($pdo, $tenantId);
        if ($readyAny && !tenant_has_ready_sas_account($pdo, $tenantId)) {
            $earthlinkOnly = true;
        }
    }
    if ($earthlinkOnly || (function_exists('sas_host_looks_earthlink') && sas_host_looks_earthlink(isset($s['host']) ? $s['host'] : ''))) {
        $out['label'] = 'Earthlink';
        $out['detail'] = 'earthlink';
        $out['ok'] = true;
        $out['ready'] = false;
        return $out;
    }
    if (empty($s['enabled']) || $s['host'] === '' || $s['username'] === '') {
        $out['label'] = 'ساس مطفأ / غير مضبوط';
        return $out;
    }
    $out['ready'] = true;
    $lock = __DIR__ . '/../config/sas_status_t' . $tenantId . '.json';
    $now = time();
    if (is_file($lock)) {
        $prev = @json_decode((string) @file_get_contents($lock), true);
        if (is_array($prev) && !empty($prev['at']) && (!$live || ($now - (int) $prev['at']) < 90)) {
            return array_merge($out, $prev, array('tenant_id' => $tenantId));
        }
    }
    if (!$live) {
        return $out;
    }
    list($ok, $msg) = tenant_test_sas_connection($s['host'], $s['username'], $s['password']);
    $out['ok'] = $ok;
    $out['label'] = $ok ? 'ساس متصل' : 'ساس غير متصل';
    $out['detail'] = $msg;
    $out['at'] = $now;
    @file_put_contents($lock, json_encode($out));
    return $out;
}

/**
 * هل يُسمح بالكتابة للساس؟ القراءة المحلية دائماً مسموحة.
 * يستخدم كاش الحالة — بدون فحص حي في كل طلب كتابة إن كان حديثاً.
 */
function sas_writes_allowed($pdo, $config, $tenantId = null)
{
    if (!function_exists('sas_is_ready') || !sas_is_ready($config)) {
        return false;
    }
    $tenantId = $tenantId === null ? current_tenant_id() : max(1, (int) $tenantId);
    if ($pdo && function_exists('tenant_sas_accounts_ready') && function_exists('tenant_has_ready_sas_account')) {
        $readyAny = tenant_sas_accounts_ready($pdo, $tenantId);
        if ($readyAny && !tenant_has_ready_sas_account($pdo, $tenantId)) {
            return true;
        }
    }
    $lock = __DIR__ . '/../config/sas_status_t' . $tenantId . '.json';
    if (is_file($lock)) {
        $prev = @json_decode((string) @file_get_contents($lock), true);
        if (is_array($prev) && array_key_exists('ok', $prev) && !empty($prev['at'])) {
            // إذا آخر فحص خلال 3 دقائق وقال فاشل → امنع الكتابة
            if ((time() - (int) $prev['at']) < 180 && empty($prev['ok'])) {
                return false;
            }
            if (!empty($prev['ok'])) {
                return true;
            }
        }
    }
    // لا كاش سلبي حديث → اسمح بالمحاولة (الـ connector يفشل بأمان بدون مسح)
    return true;
}

function sas_mark_connection($pdo, $config, $ok, $detail = '', $tenantId = null)
{
    // رفرش السهم الهادئ: لا تكتب حالة أوفـلاين من تايم-آوت عابر
    if (!$ok && !empty($GLOBALS['sas_quiet_refresh'])) {
        return array(
            'ok' => false,
            'ready' => true,
            'label' => 'ساس غير متصل',
            'detail' => (string) $detail,
            'skipped' => 1,
            'at' => time(),
        );
    }
    $tenantId = $tenantId === null ? current_tenant_id() : max(1, (int) $tenantId);
    if ($pdo && function_exists('tenant_sas_accounts_ready') && function_exists('tenant_has_ready_sas_account')) {
        $readyAny = tenant_sas_accounts_ready($pdo, $tenantId);
        if ($readyAny && !tenant_has_ready_sas_account($pdo, $tenantId)) {
            return array(
                'ok' => true,
                'ready' => false,
                'label' => 'Earthlink',
                'detail' => 'earthlink',
                'tenant_id' => $tenantId,
                'at' => time(),
                'skipped' => 1,
            );
        }
    }
    $lock = __DIR__ . '/../config/sas_status_t' . $tenantId . '.json';
    $out = array(
        'ok' => (bool) $ok,
        'ready' => true,
        'label' => $ok ? 'ساس متصل' : 'ساس غير متصل',
        'detail' => (string) $detail,
        'tenant_id' => $tenantId,
        'at' => time(),
    );
    @file_put_contents($lock, json_encode($out));
    return $out;
}

/** مزامنة إعدادات settings.json إلى صف tenant الحالي (عادة 1) */
function tenant_sync_from_settings($pdo, $settings, $tenantId = null)
{
    $tenantId = $tenantId === null ? current_tenant_id() : max(1, (int) $tenantId);
    ensure_tenants_schema($pdo);
    $fields = array(
        'sas_enabled' => !empty($settings['sas_enabled']) ? 1 : 0,
        'sas_host' => isset($settings['sas_host'])
            ? preg_replace('#^https?://#i', '', rtrim(trim((string) $settings['sas_host']), '/'))
            : '',
        'sas_username' => isset($settings['sas_username']) ? trim((string) $settings['sas_username']) : '',
        'sas_parent_id' => isset($settings['sas_parent_id']) ? (int) $settings['sas_parent_id'] : 1,
        'sas_default_password' => isset($settings['sas_default_password']) ? (string) $settings['sas_default_password'] : '',
        'sas_activate_units' => isset($settings['sas_activate_units']) ? max(1, (int) $settings['sas_activate_units']) : 1,
        'sas_extend_method' => (isset($settings['sas_extend_method']) && $settings['sas_extend_method'] === 'credit')
            ? 'credit' : 'reward_points',
        'sas_extend_profile_id' => isset($settings['sas_extend_profile_id']) ? (int) $settings['sas_extend_profile_id'] : 0,
        'sas_on_failure' => (isset($settings['sas_on_failure']) && $settings['sas_on_failure'] === 'rollback')
            ? 'rollback' : 'warn',
    );
    if (isset($settings['sas_password']) && (string) $settings['sas_password'] !== '') {
        $fields['sas_password'] = (string) $settings['sas_password'];
    }
    return tenant_save($pdo, $tenantId, $fields);
}

/** هل الوكيل/المستخدم ضمن نفس الشركة الحالية؟ */
function admin_user_same_tenant($pdo, $userId)
{
    $userId = (int) $userId;
    if ($userId <= 0) {
        return false;
    }
    try {
        $st = $pdo->prepare('SELECT tenant_id FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $userId));
        $tid = (int) $st->fetchColumn();
        $cur = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
        return $tid === $cur || ($tid <= 0 && $cur <= 1);
    } catch (Exception $e) {
        return true;
    }
}

/**
 * هل اشتراك الـ tenant ساري؟ (tenant 1 دائماً OK)
 * @return array(bool ok, string reason_code, string message_ar)
 */
function tenant_subscription_status($pdo, $tenantId = null)
{
    $tenantId = $tenantId === null
        ? (function_exists('current_tenant_id') ? (int) current_tenant_id() : 1)
        : max(1, (int) $tenantId);
    if ($tenantId <= 1) {
        return array(true, 'ok', '');
    }
    $row = tenant_row($pdo, $tenantId);
    if (!$row) {
        return array(false, 'missing', 'الشركة غير موجودة');
    }
    $status = isset($row['status']) ? (string) $row['status'] : 'active';
    if ($status === 'pending') {
        return array(false, 'pending', 'بانتظار موافقة الإدارة');
    }
    if ($status === 'suspended') {
        return array(false, 'suspended', 'الحساب معلّق — تواصل مع الإدارة');
    }
    $now = time();
    $subExp = !empty($row['subscription_expires_at']) ? strtotime($row['subscription_expires_at']) : 0;
    $trialExp = !empty($row['trial_ends_at']) ? strtotime($row['trial_ends_at']) : 0;
    $validUntil = max($subExp, $trialExp);
    if ($status === 'expired' || ($validUntil > 0 && $validUntil < $now)) {
        return array(false, 'expired', 'انتهى الاشتراك — جدّد من صفحة الفوترة');
    }
    // نشط بدون تواريخ = اعتبر صالحاً (tenant قديم)
    return array(true, 'ok', '');
}

function tenant_access_allowed($pdo, $tenantId = null)
{
    list($ok) = tenant_subscription_status($pdo, $tenantId);
    return $ok;
}

/**
 * قوالب واتساب الخاصة بالشركة (معزول عن settings العامة)
 * @return array
 */
function tenant_wa_templates_get($pdo, $tenantId = null)
{
    $tenantId = $tenantId === null
        ? (function_exists('current_tenant_id') ? (int) current_tenant_id() : 1)
        : max(1, (int) $tenantId);
    if ($tenantId <= 1 || !$pdo) {
        return array();
    }
    $row = tenant_row($pdo, $tenantId);
    if (!$row || empty($row['wa_templates'])) {
        return array();
    }
    $raw = $row['wa_templates'];
    if (is_array($raw)) {
        return $raw;
    }
    $decoded = json_decode((string) $raw, true);
    return is_array($decoded) ? $decoded : array();
}

function tenant_wa_templates_save($pdo, $catalog, $tenantId = null)
{
    $tenantId = $tenantId === null
        ? (function_exists('current_tenant_id') ? (int) current_tenant_id() : 1)
        : max(1, (int) $tenantId);
    if ($tenantId <= 1 || !$pdo) {
        return false;
    }
    if (!is_array($catalog)) {
        $catalog = array();
    }
    return tenant_save($pdo, $tenantId, array('wa_templates' => $catalog));
}

/** دمج قوالب الشركة في $config للواجهة والإرسال */
function tenant_apply_wa_templates_to_config(&$config, $pdo = null)
{
    if (!$pdo && isset($GLOBALS['pdo'])) {
        $pdo = $GLOBALS['pdo'];
    }
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    if ($tid <= 1 || !$pdo) {
        return;
    }
    $catalog = tenant_wa_templates_get($pdo, $tid);
    if (!$catalog) {
        // أول مرة: انسخ القوالب العامة كنقطة بداية خاصة بالشركة
        if (!empty($config['wa_templates']) && is_array($config['wa_templates'])) {
            $catalog = $config['wa_templates'];
            tenant_wa_templates_save($pdo, $catalog, $tid);
        } else {
            return;
        }
    }
    if (!isset($config['templates']) || !is_array($config['templates'])) {
        $config['templates'] = array();
    }
    if (!isset($config['template_labels']) || !is_array($config['template_labels'])) {
        $config['template_labels'] = array();
    }
    $config['wa_templates'] = array();
    foreach ($catalog as $tKey => $tRow) {
        if (!is_array($tRow)) {
            continue;
        }
        $body = isset($tRow['body']) ? (string) $tRow['body'] : '';
        $label = isset($tRow['label']) ? (string) $tRow['label'] : (string) $tKey;
        $config['templates'][$tKey] = $body;
        $config['template_labels'][$tKey] = $label;
        $tplRow = array(
            'label' => $label,
            'body' => $body,
            'builtin' => !empty($tRow['builtin']),
        );
        if (array_key_exists('on', $tRow)) {
            $tplRow['on'] = !empty($tRow['on']) ? 1 : 0;
        }
        $config['wa_templates'][$tKey] = $tplRow;
    }
}

/** قوالب واتساب لهذا الحساب فقط، ما تنزل على وكيل ثاني. */
function user_wa_pack_uid()
{
    if (!function_exists('current_admin')) {
        return 0;
    }
    $me = current_admin();
    return ($me && !empty($me['id'])) ? (int) $me['id'] : 0;
}

function user_wa_pack_ensure($pdo)
{
    static $done = false;
    if ($done || !$pdo) {
        return;
    }
    $done = true;
    tenants_ensure_column($pdo, 'admin_users', 'wa_pack', 'LONGTEXT NULL');
}

function user_wa_pack_get($pdo, $userId = 0)
{
    user_wa_pack_ensure($pdo);
    if ((int) $userId <= 0) {
        $userId = user_wa_pack_uid();
    }
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return array();
    }
    try {
        $st = $pdo->prepare('SELECT wa_pack FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $userId));
        $raw = $st->fetchColumn();
    } catch (Exception $e) {
        return array();
    }
    if ($raw === false || $raw === null || $raw === '') {
        return array();
    }
    $decoded = json_decode((string) $raw, true);
    return is_array($decoded) ? $decoded : array();
}

function user_wa_pack_save($pdo, $pack, $userId = 0)
{
    user_wa_pack_ensure($pdo);
    if ((int) $userId <= 0) {
        $userId = user_wa_pack_uid();
    }
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return false;
    }
    if (!is_array($pack)) {
        $pack = array();
    }
    $json = json_encode($pack, JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return false;
    }
    try {
        $st = $pdo->prepare('UPDATE admin_users SET wa_pack = :p WHERE id = :id');
        return $st->execute(array(':p' => $json, ':id' => $userId));
    } catch (Exception $e) {
        return false;
    }
}

function tenant_schedule_wa_user_id($pdo, $tenantId)
{
    $tenantId = (int) $tenantId;
    if ($tenantId <= 0 || !$pdo) {
        return 0;
    }
    user_wa_pack_ensure($pdo);
    try {
        $st = $pdo->prepare(
            "SELECT id FROM admin_users
             WHERE tenant_id = :t AND is_active = 1
               AND wa_pack IS NOT NULL AND wa_pack <> ''
             ORDER BY (role = 'admin') DESC, id ASC
             LIMIT 1"
        );
        $st->execute(array(':t' => $tenantId));
        return (int) $st->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

function user_apply_wa_pack_to_config(&$config, $pdo = null, $userId = 0)
{
    if (!$pdo && isset($GLOBALS['pdo'])) {
        $pdo = $GLOBALS['pdo'];
    }
    if (function_exists('portal_setup_sync_pack')) {
        portal_setup_sync_pack($pdo, (int) $userId);
    }
    $pack = user_wa_pack_get($pdo, (int) $userId);
    if (!$pack) {
        return;
    }
    $catalog = (isset($pack['templates']) && is_array($pack['templates'])) ? $pack['templates'] : array();
    if ($catalog) {
        $config['templates'] = array();
        $config['template_labels'] = array();
        $config['wa_templates'] = array();
        foreach ($catalog as $tKey => $tRow) {
            if (!is_array($tRow)) {
                continue;
            }
            $body = isset($tRow['body']) ? (string) $tRow['body'] : '';
            $label = isset($tRow['label']) ? (string) $tRow['label'] : (string) $tKey;
            $config['templates'][$tKey] = $body;
            $config['template_labels'][$tKey] = $label;
            $tplRow = array(
                'label' => $label,
                'body' => $body,
                'builtin' => !empty($tRow['builtin']),
            );
            if (array_key_exists('on', $tRow)) {
                $tplRow['on'] = !empty($tRow['on']) ? 1 : 0;
            }
            $config['wa_templates'][$tKey] = $tplRow;
        }
        // بذرة ناعمة لقالب التفعيل التلقائي إن ناقص من باقة قديمة
        if (!isset($config['templates']['auto_activate_on'])) {
            $seedBody = "مرحباً {name}\nتم تفعيل خدمة التفعيل التلقائي لخطك\nنتمنى لك تجربة مميزة";
            if (function_exists('settings_defaults')) {
                $defs = settings_defaults();
                if (!empty($defs['tpl_auto_activate_on'])) {
                    $seedBody = (string) $defs['tpl_auto_activate_on'];
                }
            }
            $seedLabel = 'تفعيل التجديد التلقائي';
            if (function_exists('wa_default_template_labels')) {
                $labs = wa_default_template_labels(isset($config['language']) ? $config['language'] : 'ar');
                if (!empty($labs['auto_activate_on'])) {
                    $seedLabel = (string) $labs['auto_activate_on'];
                }
            }
            $config['templates']['auto_activate_on'] = $seedBody;
            $config['template_labels']['auto_activate_on'] = $seedLabel;
            $config['wa_templates']['auto_activate_on'] = array(
                'label' => $seedLabel,
                'body' => $seedBody,
                'builtin' => true,
            );
        }
    }
    if (function_exists('wa_device_watch_seeds')) {
        $seedLang = isset($config['language']) ? $config['language'] : 'ar';
        foreach (wa_device_watch_seeds($seedLang) as $sk => $srow) {
            if (!isset($config['templates'][$sk])) {
                if (!isset($config['templates']) || !is_array($config['templates'])) {
                    $config['templates'] = array();
                }
                if (!isset($config['template_labels']) || !is_array($config['template_labels'])) {
                    $config['template_labels'] = array();
                }
                if (!isset($config['wa_templates']) || !is_array($config['wa_templates'])) {
                    $config['wa_templates'] = array();
                }
                $config['templates'][$sk] = $srow['body'];
                $config['template_labels'][$sk] = $srow['label'];
                $config['wa_templates'][$sk] = array(
                    'label' => $srow['label'],
                    'body' => $srow['body'],
                    'builtin' => true,
                );
            }
        }
    }
    if (function_exists('settings_defaults') && function_exists('wa_default_template_labels')) {
        $agentDefs = settings_defaults();
        $agentLabs = wa_default_template_labels(isset($config['language']) ? $config['language'] : 'ar');
        $agentSeeds = array(
            'agent_welcome' => 'tpl_agent_welcome',
            'agent_approved' => 'tpl_agent_approved',
            'agent_renew' => 'tpl_agent_renew',
        );
        foreach ($agentSeeds as $ak => $field) {
            if (isset($config['templates'][$ak]) && trim((string) $config['templates'][$ak]) !== '') {
                continue;
            }
            $seedBody = isset($agentDefs[$field]) ? (string) $agentDefs[$field] : '';
            if ($seedBody === '') {
                continue;
            }
            if (!isset($config['templates']) || !is_array($config['templates'])) {
                $config['templates'] = array();
            }
            if (!isset($config['template_labels']) || !is_array($config['template_labels'])) {
                $config['template_labels'] = array();
            }
            if (!isset($config['wa_templates']) || !is_array($config['wa_templates'])) {
                $config['wa_templates'] = array();
            }
            $seedLabel = isset($agentLabs[$ak]) ? (string) $agentLabs[$ak] : $ak;
            $config['templates'][$ak] = $seedBody;
            $config['template_labels'][$ak] = $seedLabel;
            $config['wa_templates'][$ak] = array(
                'label' => $seedLabel,
                'body' => $seedBody,
                'builtin' => true,
            );
        }
    }
    $cases = (isset($pack['cases']) && is_array($pack['cases'])) ? $pack['cases'] : array();
    if (!$cases || empty($config['templates']) || !is_array($config['templates'])) {
        return;
    }
    $tplKeys = array_keys($config['templates']);
    $caseDefaults = array(
        'activation_cash' => 'activation',
        'activation_credit' => 'activation_credit',
        'activation_debts' => 'activation_debts',
        'activation_credit_debts' => 'activation_credit_debts',
        'debt_created' => 'debt_created',
        'payment_ok' => 'payment_ok',
        'debt_remind' => 'debt_remind',
        'days_left' => 'days_left',
        'expiry_soon' => 'expiry_soon',
        'unpaid_overdue' => 'unpaid_overdue',
        'reminder_auto' => 'reminder_auto',
        'schedule_cut' => 'schedule_cut',
        'card_transfer' => '',
        'card_pull' => '',
        'agent_welcome' => 'agent_welcome',
            'agent_approved' => 'agent_approved',
            'agent_renew' => 'agent_renew',
        'account_created' => 'account_created',
        'phone_added' => 'phone_added',
        'auto_activate_on' => 'auto_activate_on',
        'device_watch_up' => 'device_watch_up',
        'device_watch_down' => 'device_watch_down',
        'device_watch_new' => 'device_watch_new',
        'device_watch_site_down' => 'device_watch_site_down',
        'device_watch_site_up' => 'device_watch_site_up',
    );
    $config['wa_cases'] = array();
    $config['wa_case_issues'] = array();
    foreach ($caseDefaults as $case => $def) {
        $raw = isset($cases[$case]) ? trim((string) $cases[$case]) : $def;
        if ($raw === '__none__') {
            $raw = '';
        }
        if (function_exists('wa_case_optional') && wa_case_optional($case)) {
            if ($raw === '' || !in_array($raw, $tplKeys, true)) {
                $config['wa_cases'][$case] = '';
                continue;
            }
            if (isset($config['templates'][$raw]) && trim((string) $config['templates'][$raw]) === '') {
                $config['wa_cases'][$case] = '';
                continue;
            }
            $config['wa_cases'][$case] = $raw;
            continue;
        }
        if ($raw !== '' && !in_array($raw, $tplKeys, true)) {
            $config['wa_case_issues'][$case] = 'missing_template';
            $raw = in_array($def, $tplKeys, true) ? $def : (isset($tplKeys[0]) ? $tplKeys[0] : '');
        }
        if ($raw === '') {
            $config['wa_case_issues'][$case] = 'unassigned';
            $raw = in_array($def, $tplKeys, true) ? $def : (isset($tplKeys[0]) ? $tplKeys[0] : '');
        } elseif (isset($config['templates'][$raw]) && trim((string) $config['templates'][$raw]) === '') {
            $config['wa_case_issues'][$case] = 'empty_body';
        }
        if ($case === 'reminder_auto' && ($raw === 'debt_remind' || $raw === '')
            && isset($config['templates']['reminder_auto'])
            && trim((string) $config['templates']['reminder_auto']) !== '') {
            $raw = 'reminder_auto';
            unset($config['wa_case_issues'][$case]);
        }
        $config['wa_cases'][$case] = $raw;
    }
    $config['wa_cases']['activation'] = isset($config['wa_cases']['activation_cash'])
        ? $config['wa_cases']['activation_cash']
        : 'activation';
    if (isset($config['wa_case_issues']['activation_cash'])) {
        $config['wa_case_issues']['activation'] = $config['wa_case_issues']['activation_cash'];
    }
}

function saas_settings($settings = null)
{
    if ($settings === null && function_exists('settings_load')) {
        $settings = settings_load();
    }
    if (!is_array($settings)) {
        $settings = array();
    }
    $plans = isset($settings['saas_plans']) && is_array($settings['saas_plans'])
        ? $settings['saas_plans']
        : array(
            'monthly' => array('label' => 'شهري', 'days' => 30, 'amount' => 25000, 'discount' => 0),
            'quarter' => array('label' => '3 أشهر', 'days' => 90, 'amount' => 70000, 'discount' => 0),
            'half' => array('label' => '6 أشهر', 'days' => 180, 'amount' => 130000, 'discount' => 0),
            'yearly' => array('label' => 'سنوي', 'days' => 365, 'amount' => 250000, 'discount' => 0),
        );
    return array(
        'registration_enabled' => !isset($settings['saas_registration_enabled']) || !empty($settings['saas_registration_enabled']),
        'trial_days' => 0,
        'plans' => $plans,
        'default_plan' => isset($settings['saas_default_plan']) ? trim((string) $settings['saas_default_plan']) : '',
        'default_plan_on' => !empty($settings['saas_default_plan_on']),
        'auto_approve' => !empty($settings['saas_auto_approve']),
        'zaincash_merchant_id' => isset($settings['zaincash_merchant_id']) ? trim((string) $settings['zaincash_merchant_id']) : '',
        'zaincash_secret' => isset($settings['zaincash_secret']) ? (string) $settings['zaincash_secret'] : '',
        'zaincash_msisdn' => isset($settings['zaincash_msisdn']) ? trim((string) $settings['zaincash_msisdn']) : '',
        'zaincash_production' => !empty($settings['zaincash_production']),
        'zaincash_redirect_base' => isset($settings['zaincash_redirect_base'])
            ? rtrim(trim((string) $settings['zaincash_redirect_base']), '/')
            : '',
    );
}

/**
 * رسالة واتساب من قوالب مدير البوابة إلى وكيل جديد.
 * $case: agent_welcome أو agent_approved
 */
function saas_notify_agent_portal($pdo, $tenantId, $case)
{
    $tenantId = (int) $tenantId;
    $case = (string) $case;
    if ($tenantId <= 1 || !$pdo || ($case !== 'agent_welcome' && $case !== 'agent_approved' && $case !== 'agent_renew')) {
        return false;
    }
    if (!function_exists('whatsapp_send') || !function_exists('tpl_fill')) {
        return false;
    }
    $row = function_exists('tenant_row') ? tenant_row($pdo, $tenantId) : null;
    if (!$row) {
        return false;
    }
    $phone = !empty($row['contact_phone']) ? trim((string) $row['contact_phone']) : '';
    $name = !empty($row['name']) ? trim((string) $row['name']) : '';
    $username = $name;
    $ownerId = !empty($row['owner_user_id']) ? (int) $row['owner_user_id'] : 0;
    if ($ownerId > 0) {
        try {
            $st = $pdo->prepare('SELECT username, display_name, phone FROM admin_users WHERE id = :id LIMIT 1');
            $st->execute(array(':id' => $ownerId));
            $own = $st->fetch(PDO::FETCH_ASSOC);
            if ($own) {
                if (!empty($own['username'])) {
                    $username = (string) $own['username'];
                }
                if (!empty($own['display_name'])) {
                    $name = (string) $own['display_name'];
                }
                if ($phone === '' && !empty($own['phone'])) {
                    $phone = trim((string) $own['phone']);
                }
            }
        } catch (Exception $e) {
        }
    }
    if ($phone !== '' && function_exists('normalize_phone')) {
        $normPhone = normalize_phone($phone);
        if ($normPhone !== '') {
            $phone = $normPhone;
        }
    }
    $logSkip = function ($reason) use ($pdo, $case, $phone) {
        if (!function_exists('log_message')) {
            return;
        }
        try {
            log_message($pdo, 0, array(
                'success' => false,
                'skipped' => true,
                'phone' => (string) $phone,
                'body' => '',
                'type' => $case,
                'response' => (string) $reason,
                'tenant_id' => 1,
            ));
        } catch (Exception $eLog) {
        }
    };
    if ($phone === '' || (function_exists('phone_is_placeholder') && phone_is_placeholder($phone))) {
        $logSkip('رقم هاتف غير صالح أو فارغ');
        return false;
    }
    $body = '';
    $on = true;
    try {
        $adm = $pdo->query("SELECT id FROM admin_users WHERE tenant_id = 1 AND role = 'admin' AND is_active = 1 ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($adm && function_exists('user_wa_pack_get')) {
            $pack = user_wa_pack_get($pdo, (int) $adm['id']);
            if (is_array($pack) && !empty($pack['templates'][$case]) && is_array($pack['templates'][$case])) {
                $tpl = $pack['templates'][$case];
                if (isset($tpl['body'])) {
                    $body = trim((string) $tpl['body']);
                }
                if (array_key_exists('on', $tpl)) {
                    $on = !empty($tpl['on']);
                }
            }
        }
    } catch (Exception $e) {
    }
    if ($body === '' && function_exists('settings_defaults')) {
        $defs = settings_defaults();
        $field = 'tpl_agent_welcome';
        if ($case === 'agent_approved') {
            $field = 'tpl_agent_approved';
        } elseif ($case === 'agent_renew') {
            $field = 'tpl_agent_renew';
        }
        $body = isset($defs[$field]) ? trim((string) $defs[$field]) : '';
    }
    if (!$on || $body === '') {
        $logSkip(!$on ? 'القالب متوقف' : 'نص القالب فارغ');
        return false;
    }
    $office = '';
    if (function_exists('settings_load')) {
        $stLoad = settings_load();
        $office = isset($stLoad['site_name']) ? trim((string) $stLoad['site_name']) : '';
    }
    $package = '';
    $planCode = !empty($row['plan_code']) ? (string) $row['plan_code'] : '';
    if ($planCode !== '' && function_exists('saas_settings')) {
        $saas = saas_settings();
        if (!empty($saas['plans'][$planCode]['label'])) {
            $package = (string) $saas['plans'][$planCode]['label'];
        }
    }
    $endRaw = '';
    if (!empty($row['subscription_expires_at'])) {
        $endRaw = (string) $row['subscription_expires_at'];
    } elseif (!empty($row['trial_ends_at'])) {
        $endRaw = (string) $row['trial_ends_at'];
    }
    $endShow = '';
    if ($endRaw !== '') {
        $endTs = strtotime($endRaw);
        $endShow = $endTs ? date('d-m-Y', $endTs) : $endRaw;
    }
    $trialDays = '';
    if (!empty($row['trial_ends_at'])) {
        $trialTs = strtotime((string) $row['trial_ends_at']);
        if ($trialTs) {
            $trialDays = (string) max(0, (int) ceil(($trialTs - time()) / 86400));
        }
    }
    if ($package !== '' && strpos($body, '{package}') === false) {
        $body .= "\nالباقة: {package}";
    }
    $msg = tpl_fill($body, array(
        'name' => $name !== '' ? $name : $username,
        'username' => $username,
        'phone' => $phone,
        'office' => $office,
        'package' => $package !== '' ? $package : '—',
        'to' => $endShow !== '' ? $endShow : '—',
        'trial_days' => $trialDays !== '' ? $trialDays : '0',
    ));
    $config = isset($GLOBALS['config']) && is_array($GLOBALS['config']) ? $GLOBALS['config'] : array();
    $wa = isset($config['whatsapp']) && is_array($config['whatsapp']) ? $config['whatsapp'] : array();
    if (empty($wa['enabled'])) {
        $logSkip('WhatsApp disabled in config');
        return false;
    }
    $provider = isset($wa['provider']) ? (string) $wa['provider'] : 'local';
    if ($provider === 'local' && function_exists('whatsapp_send_local')) {
        $sent = whatsapp_send_local($wa, $phone, $msg, $case, 'default');
    } elseif (function_exists('whatsapp_send_meta')) {
        $sent = whatsapp_send_meta($wa, $phone, $msg, $case);
    } else {
        $logSkip('تعذر إرسال واتساب');
        return false;
    }
    if (!is_array($sent)) {
        $sent = array('success' => false, 'phone' => $phone, 'body' => $msg, 'type' => $case);
    }
    $sent['tenant_id'] = 1;
    $sent['type'] = $case;
    $sent['body'] = $msg;
    $sent['phone'] = $phone;
    if (function_exists('log_message')) {
        try {
            log_message($pdo, 0, $sent);
        } catch (Exception $eLog) {
        }
    }
    return !empty($sent['success']);
}

/**
 * إشعار أدمن البوابة على نفس رقم واتسابه عند تسجيل عضوية جديدة.
 */
function saas_notify_portal_admin_new_membership($pdo, $tenantId)
{
    $tenantId = (int) $tenantId;
    if ($tenantId <= 1 || !$pdo) {
        return false;
    }
    $row = function_exists('tenant_row') ? tenant_row($pdo, $tenantId) : null;
    if (!$row) {
        return false;
    }
    if (function_exists('ensure_admin_users_table')) {
        ensure_admin_users_table($pdo);
    }
    $admin = null;
    try {
        $st = $pdo->query(
            "SELECT id, phone, wa_notify FROM admin_users
             WHERE tenant_id = 1 AND role = 'admin' AND is_active = 1
             ORDER BY id ASC LIMIT 1"
        );
        $admin = $st ? $st->fetch(PDO::FETCH_ASSOC) : null;
    } catch (Exception $e) {
        $admin = null;
    }
    if (!$admin) {
        return false;
    }
    if (array_key_exists('wa_notify', $admin) && (int) $admin['wa_notify'] === 0) {
        return false;
    }
    $config = isset($GLOBALS['config']) && is_array($GLOBALS['config']) ? $GLOBALS['config'] : array();
    $wa = isset($config['whatsapp']) && is_array($config['whatsapp']) ? $config['whatsapp'] : array();
    if (empty($wa['enabled'])) {
        return false;
    }
    $phone = !empty($admin['phone']) ? trim((string) $admin['phone']) : '';
    if ($phone === '' && function_exists('whatsapp_gateway_status_for_account')) {
        $gate = whatsapp_gateway_status_for_account($wa, 'default');
        if (!empty($gate['phone'])) {
            $phone = trim((string) $gate['phone']);
        }
    }
    if ($phone !== '' && function_exists('normalize_phone')) {
        $phone = normalize_phone($phone);
    }
    if ($phone === '' || !function_exists('whatsapp_send_local')) {
        return false;
    }
    $agency = !empty($row['name']) ? trim((string) $row['name']) : '';
    $username = $agency;
    $memberPhone = !empty($row['contact_phone']) ? trim((string) $row['contact_phone']) : '';
    $ownerId = !empty($row['owner_user_id']) ? (int) $row['owner_user_id'] : 0;
    if ($ownerId > 0) {
        try {
            $ownSt = $pdo->prepare('SELECT username, display_name, phone FROM admin_users WHERE id = :id LIMIT 1');
            $ownSt->execute(array(':id' => $ownerId));
            $own = $ownSt->fetch(PDO::FETCH_ASSOC);
            if ($own) {
                if (!empty($own['username'])) {
                    $username = (string) $own['username'];
                }
                if ($agency === '' && !empty($own['display_name'])) {
                    $agency = (string) $own['display_name'];
                }
                if ($memberPhone === '' && !empty($own['phone'])) {
                    $memberPhone = trim((string) $own['phone']);
                }
            }
        } catch (Exception $eOwn) {
        }
    }
    if ($agency === '') {
        $agency = $username !== '' ? $username : ('#' . $tenantId);
    }
    $msg = 'عضوية جديدة انضمت للبوابة' . "\n"
        . 'العضوية: ' . $agency . "\n"
        . 'اسم الدخول: ' . $username;
    if ($memberPhone !== '') {
        $msg .= "\n" . 'الرقم: ' . $memberPhone;
    }
    $provider = isset($wa['provider']) ? (string) $wa['provider'] : 'local';
    if ($provider === 'local') {
        $sent = whatsapp_send_local($wa, $phone, $msg, 'membership_joined', 'default');
    } elseif (function_exists('whatsapp_send_meta')) {
        $sent = whatsapp_send_meta($wa, $phone, $msg, 'membership_joined');
    } else {
        return false;
    }
    if (!is_array($sent)) {
        $sent = array('success' => false, 'phone' => $phone, 'body' => $msg, 'type' => 'membership_joined');
    }
    $sent['tenant_id'] = 1;
    $sent['type'] = 'membership_joined';
    $sent['body'] = $msg;
    if (function_exists('log_message')) {
        try {
            log_message($pdo, 0, $sent);
        } catch (Exception $eLog) {
        }
    }
    return !empty($sent['success']);
}

/**
 * تسجيل وكيل جديد → tenant pending + مستخدم admin غير نشط للدخول حتى الموافقة
 * @return array(bool, string message, int tenantId, int userId)
 */
function saas_register_agent($pdo, $agencyName, $username, $displayName, $password, $phone, $email = '', $planCode = '')
{
    ensure_tenants_schema($pdo);
    $agencyName = trim((string) $agencyName);
    $username = trim((string) $username);
    $displayName = trim((string) $displayName);
    $phone = trim((string) $phone);
    $email = trim((string) $email);
    if ($username === '' || strlen($password) < 4) {
        return array(false, 'أكمل الحقول (الباسورد 4 أحرف على الأقل)', 0, 0);
    }
    if (!preg_match('/^[a-zA-Z0-9._@-]{2,40}$/', $username)) {
        return array(false, 'اسم الدخول غير صالح', 0, 0);
    }
    $claimUserId = 0;
    $claimOldTenant = 0;
    try {
        $ex = $pdo->prepare(
            'SELECT u.id, u.role, u.tenant_id, t.owner_user_id
             FROM admin_users u
             LEFT JOIN tenants t ON t.id = u.tenant_id
             WHERE u.username = :u LIMIT 1'
        );
        $ex->execute(array(':u' => $username));
        $taken = $ex->fetch(PDO::FETCH_ASSOC);
        if ($taken) {
            $roleTaken = isset($taken['role']) ? (string) $taken['role'] : '';
            $takenId = (int) $taken['id'];
            $takenTid = isset($taken['tenant_id']) ? (int) $taken['tenant_id'] : 0;
            $ownerId = isset($taken['owner_user_id']) ? (int) $taken['owner_user_id'] : 0;
            $isChild = ($roleTaken === 'agent' || $roleTaken === 'group_manager')
                && $takenTid > 1
                && $takenId > 0
                && $takenId !== $ownerId;
            if ($isChild) {
                // وكيل تحت وكالة أب: يحق له يسجّل بوابة مستقلة بنفس يوزره
                $claimUserId = $takenId;
                $claimOldTenant = $takenTid;
            } else {
                return array(false, 'هذا الحساب موجود مسبقاً', 0, 0);
            }
        }
    } catch (Exception $e) {
        return array(false, 'تعذر التحقق من اليوزر', 0, 0);
    }

    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare(
            'INSERT INTO tenants (name, is_active, status, contact_phone, contact_email, sas_enabled)
             VALUES (:n, 0, "pending", :ph, :em, 0)'
        );
        $st->execute(array(
            ':n' => ($agencyName !== '' ? $agencyName : $username),
            ':ph' => $phone !== '' ? $phone : null,
            ':em' => $email !== '' ? $email : null,
        ));
        $tenantId = (int) $pdo->lastInsertId();
        if ($tenantId <= 0) {
            $pdo->rollBack();
            return array(false, 'تعذر إنشاء الشركة', 0, 0);
        }
        $hash = function_exists('admin_password_hash') ? admin_password_hash($password) : password_hash($password, PASSWORD_DEFAULT);
        $disp = $displayName !== '' ? $displayName : $agencyName;
        if ($claimUserId > 0) {
            $pdo->prepare(
                'UPDATE admin_users
                 SET display_name = :d, password_hash = :h, role = "admin", is_active = 0,
                     tenant_id = :t, phone = :ph, reports_to_user_id = NULL
                 WHERE id = :id'
            )->execute(array(
                ':d' => $disp,
                ':h' => $hash,
                ':t' => $tenantId,
                ':ph' => $phone !== '' ? $phone : null,
                ':id' => $claimUserId,
            ));
            $userId = $claimUserId;
            if ($claimOldTenant > 1) {
                $oldOwner = 0;
                try {
                    $ow = $pdo->prepare('SELECT owner_user_id FROM tenants WHERE id = :t LIMIT 1');
                    $ow->execute(array(':t' => $claimOldTenant));
                    $oldOwner = (int) $ow->fetchColumn();
                } catch (Exception $eOwn) {
                    $oldOwner = 0;
                }
                if ($oldOwner > 0) {
                    $pdo->prepare(
                        'UPDATE admin_users SET reports_to_user_id = :o
                         WHERE tenant_id = :t AND reports_to_user_id = :u'
                    )->execute(array(':o' => $oldOwner, ':t' => $claimOldTenant, ':u' => $claimUserId));
                }
            }
        } else {
            $pdo->prepare(
                'INSERT INTO admin_users (username, display_name, password_hash, role, is_active, tenant_id, phone)
                 VALUES (:u, :d, :h, "admin", 0, :t, :ph)'
            )->execute(array(
                ':u' => $username,
                ':d' => $disp,
                ':h' => $hash,
                ':t' => $tenantId,
                ':ph' => $phone !== '' ? $phone : null,
            ));
            $userId = (int) $pdo->lastInsertId();
        }
        try {
            portal_setup_ensure($pdo);
            if (function_exists('ensure_admin_users_table')) {
                ensure_admin_users_table($pdo);
            }
            $pdo->prepare('UPDATE admin_users SET setup_done = 0, wa_aud_set = 0, brand_name = :b WHERE id = :id')
                ->execute(array(':b' => ($agencyName !== '' ? $agencyName : $disp), ':id' => $userId));
            try {
                $pdo->prepare('UPDATE admin_users SET wa_notify = 0 WHERE id = :id')
                    ->execute(array(':id' => $userId));
            } catch (Exception $eWa) {
            }
        } catch (Exception $eSet) {
        }
        $pdo->prepare('UPDATE tenants SET owner_user_id = :u WHERE id = :id')
            ->execute(array(':u' => $userId, ':id' => $tenantId));
        $pdo->commit();
        $planCode = trim((string) $planCode);
        $saasPlan = function_exists('saas_settings') ? saas_settings() : array('plans' => array());
        if ($planCode === '' || empty($saasPlan['plans'][$planCode])) {
            $planCode = function_exists('saas_auto_approve_plan_code') ? saas_auto_approve_plan_code() : '';
        }
        if ($planCode !== '') {
            try {
                $pdo->prepare('UPDATE tenants SET plan_code = :p WHERE id = :id')
                    ->execute(array(':p' => $planCode, ':id' => $tenantId));
            } catch (Exception $ePlan) {
            }
        }
        if (function_exists('saas_notify_portal_admin_new_membership')) {
            try {
                saas_notify_portal_admin_new_membership($pdo, $tenantId);
            } catch (Exception $eAdm) {
            }
        }
        return array(true, 'تم التسجيل — بانتظار موافقة الإدارة', $tenantId, $userId);
    } catch (Exception $e) {
        try {
            $pdo->rollBack();
        } catch (Exception $e2) {
        }
        return array(false, 'فشل التسجيل', 0, 0);
    }
}

/**
 * موافقة سوبر أدمن → تفعيل + بدء التجريبي
 */
function saas_owner_tenant_id($settings = null)
{
    if ($settings === null && function_exists('settings_load')) {
        $settings = settings_load();
    }
    if (!is_array($settings)) {
        return 0;
    }
    $id = isset($settings['saas_owner_tenant_id']) ? (int) $settings['saas_owner_tenant_id'] : 0;
    return $id > 1 ? $id : 0;
}

function saas_default_plan_code($settings = null)
{
    $saas = saas_settings($settings);
    $code = isset($saas['default_plan']) ? trim((string) $saas['default_plan']) : '';
    if ($code === '' || empty($saas['plans'][$code]) || !is_array($saas['plans'][$code])) {
        return '';
    }
    return $code;
}

function saas_auto_approve_on($settings = null)
{
    $saas = saas_settings($settings);
    return !empty($saas['auto_approve']);
}

function saas_auto_approve_plan_code($settings = null)
{
    if (!saas_auto_approve_on($settings)) {
        return '';
    }
    return saas_default_plan_code($settings);
}

function saas_assign_default_plan($pdo, $tenantId, $settings = null)
{
    $tenantId = (int) $tenantId;
    $code = saas_default_plan_code($settings);
    if ($tenantId <= 1 || $code === '' || !$pdo) {
        return '';
    }
    try {
        $pdo->prepare('UPDATE tenants SET plan_code = :p WHERE id = :id AND (plan_code IS NULL OR plan_code = "")')
            ->execute(array(':p' => $code, ':id' => $tenantId));
    } catch (Exception $e) {
        return '';
    }
    return $code;
}

function saas_approve_tenant($pdo, $tenantId, $settings = null, $opts = null)
{
    $tenantId = (int) $tenantId;
    if ($tenantId <= 1) {
        return array(false, 'لا يمكن تعديل الشركة الافتراضية هكذا');
    }
    $saas = saas_settings($settings);
    $planCode = '';
    $planDays = 0;
    if (is_array($opts) && !empty($opts['plan_code'])) {
        $wantPlan = (string) $opts['plan_code'];
        if (isset($saas['plans'][$wantPlan]) && is_array($saas['plans'][$wantPlan])) {
            $planCode = $wantPlan;
            $planDays = isset($saas['plans'][$wantPlan]['days']) ? (int) $saas['plans'][$wantPlan]['days'] : 0;
        }
    }
    if ($planCode === '') {
        $rowPlan = function_exists('tenant_row') ? tenant_row($pdo, $tenantId) : null;
        if ($rowPlan && !empty($rowPlan['plan_code']) && isset($saas['plans'][$rowPlan['plan_code']])) {
            $planCode = (string) $rowPlan['plan_code'];
            $planDays = isset($saas['plans'][$planCode]['days']) ? (int) $saas['plans'][$planCode]['days'] : 0;
        }
    }
    if ($planCode === '' || $planDays <= 0) {
        return array(false, 'اختار الباقة');
    }
    $trialEnd = null;
    $subEnd = $planDays > 0 ? date('Y-m-d H:i:s', time() + ($planDays * 86400)) : null;
    try {
        $sql = 'UPDATE tenants SET status = "active", is_active = 1, trial_ends_at = :tr';
        $bind = array(':tr' => $trialEnd, ':id' => $tenantId);
        if ($planCode !== '') {
            $sql .= ', plan_code = :pc';
            $bind[':pc'] = $planCode;
        }
        $sql .= ' WHERE id = :id';
        $pdo->prepare($sql)->execute($bind);
        if ($subEnd) {
            $pdo->prepare(
                'UPDATE tenants SET subscription_expires_at = :tr
                 WHERE id = :id AND (subscription_expires_at IS NULL OR subscription_expires_at < :tr2)'
            )->execute(array(':tr' => $subEnd, ':tr2' => $subEnd, ':id' => $tenantId));
        }
        $pdo->prepare('UPDATE admin_users SET is_active = 1 WHERE tenant_id = :t AND role = "admin"')
            ->execute(array(':t' => $tenantId));
        if (function_exists('saas_notify_agent_portal')) {
            saas_notify_agent_portal($pdo, $tenantId, 'agent_approved');
        }
        return array(true, 'تمت الموافقة');
    } catch (Exception $e) {
        return array(false, 'تعذر الموافقة');
    }
}

function saas_reject_tenant($pdo, $tenantId)
{
    $tenantId = (int) $tenantId;
    if ($tenantId <= 1) {
        return false;
    }
    try {
        $pdo->prepare('UPDATE tenants SET status = "suspended", is_active = 0 WHERE id = :id')
            ->execute(array(':id' => $tenantId));
        $pdo->prepare('UPDATE admin_users SET is_active = 0 WHERE tenant_id = :t')
            ->execute(array(':t' => $tenantId));
        return true;
    } catch (Exception $e) {
        return false;
    }
}

function saas_resume_tenant($pdo, $tenantId)
{
    $tenantId = (int) $tenantId;
    if ($tenantId <= 1) {
        return false;
    }
    $row = function_exists('tenant_row') ? tenant_row($pdo, $tenantId) : null;
    if (!$row) {
        return false;
    }
    $now = time();
    $sub = !empty($row['subscription_expires_at']) ? strtotime((string) $row['subscription_expires_at']) : 0;
    $trial = !empty($row['trial_ends_at']) ? strtotime((string) $row['trial_ends_at']) : 0;
    $end = $sub > $trial ? $sub : $trial;
    $active = ($end >= $now) ? 1 : 0;
    $status = $active ? 'active' : 'expired';
    try {
        $pdo->prepare('UPDATE tenants SET status = :s, is_active = :a WHERE id = :id')
            ->execute(array(':s' => $status, ':a' => $active, ':id' => $tenantId));
        $pdo->prepare('UPDATE admin_users SET is_active = :a WHERE tenant_id = :t AND role = "admin"')
            ->execute(array(':a' => $active, ':t' => $tenantId));
        return true;
    } catch (Exception $e) {
        return false;
    }
}

function saas_extend_subscription($pdo, $tenantId, $periodDays, $planCode = null)
{
    $tenantId = (int) $tenantId;
    $periodDays = max(1, (int) $periodDays);
    $row = tenant_row($pdo, $tenantId);
    if (!$row) {
        return false;
    }
    $base = time();
    $cur = !empty($row['subscription_expires_at']) ? strtotime($row['subscription_expires_at']) : 0;
    if ($cur > $base) {
        $base = $cur;
    }
    $trial = !empty($row['trial_ends_at']) ? strtotime($row['trial_ends_at']) : 0;
    if ($trial > $base) {
        $base = $trial;
    }
    $newExp = date('Y-m-d H:i:s', $base + ($periodDays * 86400));
    $data = array(
        'status' => 'active',
        'is_active' => 1,
        'subscription_expires_at' => $newExp,
    );
    if ($planCode !== null && $planCode !== '') {
        $data['plan_code'] = (string) $planCode;
    }
    tenant_save($pdo, $tenantId, $data);
    try {
        $pdo->prepare('UPDATE admin_users SET is_active = 1 WHERE tenant_id = :t AND role = "admin"')
            ->execute(array(':t' => $tenantId));
    } catch (Exception $e) {
    }
    if ($planCode !== null && $planCode !== '' && $planCode !== 'manual' && function_exists('platform_sale_record')) {
        platform_sale_record($pdo, $tenantId, (string) $planCode);
    }
    return true;
}

/**
 * إضافة مستخدم نظام من الأدمن: وكالة + دخول فعّال فوراً
 * @return array(bool, string)
 */
function saas_admin_create_user($pdo, $agencyName, $username, $displayName, $password, $phone, $settings = null, $email = '', $opts = null)
{
    $email = trim((string) $email);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return array(false, 'الإيميل غير صالح');
    }
    $planNew = (is_array($opts) && !empty($opts['plan_code'])) ? (string) $opts['plan_code'] : '';
    list($ok, $msg, $tenantId) = saas_register_agent($pdo, $agencyName, $username, $displayName, $password, $phone, $email, $planNew);
    if (!$ok) {
        return array(false, $msg);
    }
    list($ok2, $msg2) = saas_approve_tenant($pdo, $tenantId, $settings, $opts);
    return array($ok2, $ok2 ? 'تمت إضافة المستخدم وتفعيله' : $msg2);
}

/**
 * تعديل وكالة ومالكها
 * @return array(bool, string)
 */
function saas_admin_update_user($pdo, $tenantId, $agencyName, $username, $displayName, $password, $phone, $email = '')
{
    $tenantId = (int) $tenantId;
    if ($tenantId <= 1) {
        return array(false, 'لا يمكن تعديل شركة المنصة');
    }
    $agencyName = trim((string) $agencyName);
    $username = trim((string) $username);
    $displayName = trim((string) $displayName);
    $phone = trim((string) $phone);
    $email = trim((string) $email);
    if ($username === '') {
        return array(false, 'اسم الدخول مطلوب');
    }
    if ($agencyName === '') {
        $agencyName = $username;
    }
    if (!preg_match('/^[a-zA-Z0-9._@-]{2,40}$/', $username)) {
        return array(false, 'اسم الدخول غير صالح');
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return array(false, 'الإيميل غير صالح');
    }
    $owner = $pdo->prepare('SELECT owner_user_id FROM tenants WHERE id = :id LIMIT 1');
    $owner->execute(array(':id' => $tenantId));
    $ownerId = (int) $owner->fetchColumn();
    if ($ownerId <= 0) {
        $own = $pdo->prepare('SELECT id FROM admin_users WHERE tenant_id = :t AND role = "admin" ORDER BY id ASC LIMIT 1');
        $own->execute(array(':t' => $tenantId));
        $ownerId = (int) $own->fetchColumn();
    }
    $ex = $pdo->prepare('SELECT id FROM admin_users WHERE username = :u AND id <> :id LIMIT 1');
    $ex->execute(array(':u' => $username, ':id' => $ownerId));
    if ($ex->fetchColumn()) {
        return array(false, 'اسم الدخول مستخدم');
    }
    try {
        $pdo->prepare('UPDATE tenants SET name = :n, contact_phone = :ph, contact_email = :em WHERE id = :id')
            ->execute(array(
                ':n' => $agencyName,
                ':ph' => $phone !== '' ? $phone : null,
                ':em' => $email !== '' ? $email : null,
                ':id' => $tenantId,
            ));
        if ($ownerId > 0) {
            $pdo->prepare(
                'UPDATE admin_users SET username = :u, display_name = :d, phone = :ph WHERE id = :id'
            )->execute(array(
                ':u' => $username,
                ':d' => $displayName !== '' ? $displayName : $agencyName,
                ':ph' => $phone !== '' ? $phone : null,
                ':id' => $ownerId,
            ));
            $pdo->prepare('UPDATE tenants SET owner_user_id = :u WHERE id = :id')
                ->execute(array(':u' => $ownerId, ':id' => $tenantId));
            if (strlen((string) $password) >= 4 && function_exists('admin_password_hash')) {
                $pdo->prepare('UPDATE admin_users SET password_hash = :h WHERE id = :id')
                    ->execute(array(':h' => admin_password_hash($password), ':id' => $ownerId));
            }
        }
        return array(true, 'تم التعديل');
    } catch (Exception $e) {
        return array(false, 'تعذر التعديل');
    }
}

/**
 * حذف وكالة ومستخدمي دخولها وبياناتها
 * @return array(bool, string)
 */
function saas_admin_delete_user($pdo, $tenantId, $dest = '')
{
    $tenantId = (int) $tenantId;
    $dest = (string) $dest;
    if ($tenantId <= 1) {
        return array(false, 'لا يمكن حذف شركة المنصة');
    }
    if ($dest === '') {
        return array(false, 'حدد وين تروح بيانات الوكالة');
    }
    $moveTo = 0;
    if (strpos($dest, 'tenant:') === 0) {
        $moveTo = (int) substr($dest, 7);
        if ($moveTo <= 1 || $moveTo === $tenantId) {
            return array(false, 'اختر وكالة غيرها');
        }
        $chk = $pdo->prepare('SELECT id FROM tenants WHERE id = :id AND id > 1 LIMIT 1');
        $chk->execute(array(':id' => $moveTo));
        if (!(int) $chk->fetchColumn()) {
            return array(false, 'الوكالة مو موجودة');
        }
    } elseif ($dest !== 'hold' && $dest !== 'download') {
        return array(false, 'حدد وين تروح بيانات الوكالة');
    }
    try {
        $pdo->beginTransaction();
        if ($moveTo > 0) {
            saas_attach_parked_agency($pdo, $moveTo, $tenantId);
        } elseif ($dest === 'hold') {
            saas_agency_hold_save($pdo, $tenantId);
        } elseif ($dest === 'download') {
            $pdo->prepare(
                'DELETE i FROM invoices i INNER JOIN subscribers s ON s.id = i.subscriber_id WHERE s.tenant_id = :t'
            )->execute(array(':t' => $tenantId));
            $pdo->prepare(
                'DELETE sub FROM subscriptions sub INNER JOIN subscribers s ON s.id = sub.subscriber_id WHERE s.tenant_id = :t'
            )->execute(array(':t' => $tenantId));
            $pdo->prepare('DELETE FROM subscribers WHERE tenant_id = :t')->execute(array(':t' => $tenantId));
            try {
                $pdo->prepare('DELETE FROM sas_users_cache WHERE tenant_id = :t')->execute(array(':t' => $tenantId));
            } catch (Exception $eCache) {
            }
        }
        if ($dest === 'hold') {
            $pdo->prepare('DELETE FROM admin_users WHERE tenant_id = :t')->execute(array(':t' => $tenantId));
            $pdo->prepare('DELETE FROM tenants WHERE id = :id AND id > 1')->execute(array(':id' => $tenantId));
            $pdo->commit();
            return array(true, 'تم حذف الوكالة والبيانات محفوظة حتى تختارها عند إضافة وكيل');
        }
        foreach (array('tenant_sas_accounts', 'agent_card_prices', 'agent_card_stock', 'agent_card_transfers', 'agent_card_payments') as $table) {
            try {
                $pdo->exec('DELETE FROM `' . $table . '` WHERE tenant_id = ' . $tenantId);
            } catch (Exception $e2) {
            }
        }
        $pdo->prepare('DELETE FROM admin_users WHERE tenant_id = :t')->execute(array(':t' => $tenantId));
        $pdo->prepare('DELETE FROM tenants WHERE id = :id AND id > 1')->execute(array(':id' => $tenantId));
        $pdo->commit();
        return array(true, 'تم حذف المستخدم وبيانات وكالته');
    } catch (Exception $e) {
        try {
            $pdo->rollBack();
        } catch (Exception $e2) {
        }
        return array(false, 'تعذر الحذف');
    }
}

function saas_agency_hold_ensure($pdo)
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS agency_data_holds (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            old_tenant_id INT UNSIGNED NOT NULL,
            username VARCHAR(80) NOT NULL DEFAULT "",
            display_name VARCHAR(120) NOT NULL DEFAULT "",
            restored_tenant_id INT UNSIGNED NULL DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_adh_old (old_tenant_id),
            KEY idx_adh_open (restored_tenant_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
}

function saas_agency_hold_save($pdo, $tenantId)
{
    saas_agency_hold_ensure($pdo);
    $tenantId = (int) $tenantId;
    if ($tenantId <= 1) {
        return;
    }
    $st = $pdo->prepare(
        'SELECT t.name, u.username, u.display_name
         FROM tenants t
         LEFT JOIN admin_users u ON u.id = t.owner_user_id
         WHERE t.id = :id LIMIT 1'
    );
    $st->execute(array(':id' => $tenantId));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $username = $row && !empty($row['username']) ? (string) $row['username'] : ($row ? (string) $row['name'] : '');
    $display = $row && !empty($row['display_name']) ? (string) $row['display_name'] : $username;
    $open = $pdo->prepare(
        'SELECT id FROM agency_data_holds WHERE old_tenant_id = :t AND restored_tenant_id IS NULL LIMIT 1'
    );
    $open->execute(array(':t' => $tenantId));
    if ($open->fetchColumn()) {
        $pdo->prepare(
            'UPDATE agency_data_holds SET username = :u, display_name = :d WHERE old_tenant_id = :t AND restored_tenant_id IS NULL'
        )->execute(array(':u' => $username, ':d' => $display, ':t' => $tenantId));
        return;
    }
    $pdo->prepare(
        'INSERT INTO agency_data_holds (old_tenant_id, username, display_name) VALUES (:t, :u, :d)'
    )->execute(array(':t' => $tenantId, ':u' => $username, ':d' => $display));
}

function saas_parked_agencies($pdo)
{
    saas_agency_hold_ensure($pdo);
    $named = array();
    $st = $pdo->query(
        'SELECT old_tenant_id, username, display_name FROM agency_data_holds WHERE restored_tenant_id IS NULL ORDER BY id DESC'
    );
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $oid = (int) $row['old_tenant_id'];
        $named[$oid] = $row;
    }
    $out = array();
    foreach (array_keys($named) as $oid) {
        $subs = 0;
        $cache = 0;
        try {
            $c = $pdo->prepare('SELECT COUNT(*) FROM subscribers WHERE tenant_id = :t');
            $c->execute(array(':t' => $oid));
            $subs = (int) $c->fetchColumn();
        } catch (Exception $e) {
        }
        try {
            $c = $pdo->prepare('SELECT COUNT(*) FROM sas_users_cache WHERE tenant_id = :t');
            $c->execute(array(':t' => $oid));
            $cache = (int) $c->fetchColumn();
        } catch (Exception $e) {
        }
        $username = isset($named[$oid]['username']) ? (string) $named[$oid]['username'] : '';
        $display = isset($named[$oid]['display_name']) ? (string) $named[$oid]['display_name'] : '';
        if ($username === '' && $display === '') {
            continue;
        }
        $out[] = array(
            'old_tenant_id' => $oid,
            'username' => $username,
            'display_name' => $display,
            'subscribers' => $subs,
            'cache' => $cache,
        );
    }
    return $out;
}

function saas_agency_hold_discard($pdo, $oldTenantId)
{
    $oldTenantId = (int) $oldTenantId;
    if ($oldTenantId <= 1) {
        return array(false, 'ما ينحذف');
    }
    saas_agency_hold_ensure($pdo);
    $hold = $pdo->prepare(
        'SELECT id FROM agency_data_holds WHERE old_tenant_id = :t AND restored_tenant_id IS NULL LIMIT 1'
    );
    $hold->execute(array(':t' => $oldTenantId));
    if (!(int) $hold->fetchColumn()) {
        return array(false, 'ماكو بيانات محفوظة لهذا الحساب');
    }
    $live = $pdo->prepare('SELECT id FROM tenants WHERE id = :id LIMIT 1');
    $live->execute(array(':id' => $oldTenantId));
    if ((int) $live->fetchColumn()) {
        return array(false, 'الوكالة لسه موجودة');
    }
    try {
        $pdo->prepare(
            'DELETE i FROM invoices i INNER JOIN subscribers s ON s.id = i.subscriber_id WHERE s.tenant_id = :t'
        )->execute(array(':t' => $oldTenantId));
        $pdo->prepare(
            'DELETE sub FROM subscriptions sub INNER JOIN subscribers s ON s.id = sub.subscriber_id WHERE s.tenant_id = :t'
        )->execute(array(':t' => $oldTenantId));
        $pdo->prepare('DELETE FROM subscribers WHERE tenant_id = :t')->execute(array(':t' => $oldTenantId));
        $pdo->prepare('DELETE FROM sas_users_cache WHERE tenant_id = :t')->execute(array(':t' => $oldTenantId));
        $pdo->prepare('DELETE FROM agency_data_holds WHERE old_tenant_id = :t AND restored_tenant_id IS NULL')
            ->execute(array(':t' => $oldTenantId));
        return array(true, 'تم حذف البيانات المحفوظة');
    } catch (Exception $e) {
        return array(false, 'تعذر حذف البيانات');
    }
}

function saas_attach_parked_agency($pdo, $newTenantId, $oldTenantId)
{
    $newTenantId = (int) $newTenantId;
    $oldTenantId = (int) $oldTenantId;
    if ($newTenantId <= 1 || $oldTenantId <= 1 || $newTenantId === $oldTenantId) {
        return false;
    }
    $tables = array(
        'subscribers',
        'sas_users_cache',
        'tenant_sas_accounts',
        'agent_card_prices',
        'agent_card_stock',
        'agent_card_transfers',
        'agent_card_payments',
    );
    foreach ($tables as $table) {
        try {
            $pdo->prepare('UPDATE `' . $table . '` SET tenant_id = :to WHERE tenant_id = :from')
                ->execute(array(':to' => $newTenantId, ':from' => $oldTenantId));
        } catch (Exception $e) {
        }
    }
    try {
        saas_agency_hold_ensure($pdo);
        $pdo->prepare(
            'UPDATE agency_data_holds SET restored_tenant_id = :n WHERE old_tenant_id = :o AND restored_tenant_id IS NULL'
        )->execute(array(':n' => $newTenantId, ':o' => $oldTenantId));
    } catch (Exception $e) {
    }
    return true;
}

function portal_setup_ensure($pdo)
{
    if (!$pdo || !function_exists('tenants_ensure_column')) {
        return;
    }
    tenants_ensure_column($pdo, 'admin_users', 'setup_done', 'TINYINT(1) NOT NULL DEFAULT 1');
    tenants_ensure_column($pdo, 'admin_users', 'brand_name', 'VARCHAR(120) NOT NULL DEFAULT ""');
    tenants_ensure_column($pdo, 'admin_users', 'master_on', 'TINYINT(1) NOT NULL DEFAULT 0');
    tenants_ensure_column($pdo, 'admin_users', 'master_pan', 'VARCHAR(32) NOT NULL DEFAULT ""');
    try {
        $pdo->exec('ALTER TABLE admin_users MODIFY master_pan VARCHAR(32) NOT NULL DEFAULT ""');
    } catch (Exception $e) {
    }
    tenants_ensure_column($pdo, 'admin_users', 'master_holder', 'VARCHAR(80) NOT NULL DEFAULT ""');
    tenants_ensure_column($pdo, 'admin_users', 'activity_name', 'VARCHAR(120) NOT NULL DEFAULT ""');
    tenants_ensure_column($pdo, 'admin_users', 'info_remind_off', 'TINYINT(1) NOT NULL DEFAULT 0');
    tenants_ensure_column($pdo, 'admin_users', 'wa_aud_set', 'TINYINT(1) NOT NULL DEFAULT 1');
}

function portal_setup_row($pdo, $userId = 0)
{
    portal_setup_ensure($pdo);
    if ($userId <= 0 && function_exists('current_admin')) {
        $me = current_admin();
        $userId = $me ? (int) $me['id'] : 0;
    }
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return array();
    }
    try {
        $st = $pdo->prepare('SELECT id, display_name, username, setup_done, brand_name, activity_name, master_on, master_pan, master_holder, info_remind_off, wa_aud_set FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $userId));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? $row : array();
    } catch (Exception $e) {
        return array();
    }
}

function portal_setup_office_line($row)
{
    $brand = '';
    $activity = '';
    if (is_array($row)) {
        $brand = isset($row['brand_name']) ? trim((string) $row['brand_name']) : '';
        $activity = isset($row['activity_name']) ? trim((string) $row['activity_name']) : '';
    }
    if ($brand === '' && $activity === '') {
        return '******';
    }
    if ($activity === '') {
        return $brand;
    }
    if ($brand === '') {
        return $activity;
    }
    if (preg_match('/^ل/u', $activity)) {
        return $brand . ' ' . $activity;
    }
    if (preg_match('/^خدمات/u', $activity)) {
        return $brand . ' ل' . $activity;
    }
    return $brand . "\n" . $activity;
}

function portal_setup_text_for_user($pdo, $userId, $text)
{
    $text = (string) $text;
    if ($text === '' || !$pdo || (int) $userId <= 0 || !function_exists('portal_setup_row')) {
        return $text;
    }
    $row = portal_setup_row($pdo, (int) $userId);
    if (!$row) {
        return $text;
    }
    return portal_setup_text_for_row($text, $row);
}

function portal_setup_text_for_row($text, $row)
{
    $text = (string) $text;
    if (!is_array($row) || $text === '') {
        return $text;
    }
    $brand = isset($row['brand_name']) ? trim((string) $row['brand_name']) : '';
    $blank = '******';
    $company = ($brand !== '') ? $brand : $blank;
    $office = portal_setup_office_line($row);
    $text = str_replace(array('{company}', '{office}'), array($company, $office), $text);
    // الاسم الافتراضي القديم للبوابة يتبدّل باسم المكتب المسجّل للحساب
    $text = str_replace(
        array(
            'شركة واي فاي لخدمات الإنترنت',
            'شركة واي فاي لخدمات الانترنت',
            'شركة واي فاي',
        ),
        array($office, $office, ($brand !== '' ? $brand : $office)),
        $text
    );
    $pan = preg_replace('/\D+/', '', isset($row['master_pan']) ? (string) $row['master_pan'] : '');
    $holder = isset($row['master_holder']) ? trim((string) $row['master_holder']) : '';
    $masterOn = !empty($row['master_on']) && $pan !== '';
    $panShow = $masterOn ? $pan : $blank;
    $holderShow = ($masterOn && $holder !== '') ? $holder : $blank;
    $text = str_replace(array('{master_account}', '{master_name}'), array($panShow, $holderShow), $text);
    $text = preg_replace_callback('/^.*$/mu', function ($line) use ($panShow, $holderShow, $company, $office, $brand, $masterOn) {
        $one = $line[0];
        if ($masterOn && $panShow !== '' && $panShow !== '******' && preg_match('/رقم|حساب|ماستر|بطاقة/u', $one)) {
            $one = preg_replace_callback('/\(\s*(?:-|\*{3,}|\d[\d\s]{8,40})\s*\)/u', function ($n) use ($panShow) {
                $digits = preg_replace('/\D+/', '', $n[0]);
                if ($digits !== '' && (strlen($digits) < 10 || strlen($digits) > 32)) {
                    return $n[0];
                }
                return '(' . $panShow . ')';
            }, $one);
            $one = preg_replace('/(رقم\s*(?:الماستر|الحساب|البطاقة)\s*[:：]?\s*)\*{3,}/u', '$1' . $panShow, $one);
            $one = preg_replace('/(اسم\s*\()\s*(?:[^)\r\n]{0,90}|\*{2,})(\s*\))/u', '$1' . $holderShow . '$2', $one);
            if ($holderShow !== '' && $holderShow !== '******') {
                $one = preg_replace('/(اسم\s*الماستر\s*[:：]\s*)[^\r\n]{0,80}/u', '$1' . $holderShow, $one);
            }
        }
        if ($brand !== '' && $company !== '' && $company !== '******') {
            $one = preg_replace('/(الشركة\s*[:：]\s*)[^\r\n]{0,80}/u', '$1' . $company, $one);
            $one = preg_replace('/(اسم\s*المكتب\s*[:：]\s*)[^\r\n]{0,120}/u', '$1' . $office, $one);
        }
        if (preg_match('/^\s*(?:شركة\s+\S|-\s*لخدمات|-|\*{3,})\s*$/u', $one) && strpos($one, '{') === false && !preg_match('/تم |مرحبا|السلام|مبلغ|كارت|تحويل/u', $one)) {
            return $company;
        }
        return $one;
    }, $text);
    return $text;
}

function portal_setup_apply_text($text)
{
    $text = (string) $text;
    if ($text === '' || !function_exists('current_admin')) {
        return $text;
    }
    $me = current_admin();
    if (!$me) {
        return $text;
    }
    global $pdo;
    $row = (isset($pdo) && $pdo) ? portal_setup_row($pdo, (int) $me['id']) : array();
    return portal_setup_text_for_row($text, $row);
}

function portal_setup_sync_pack($pdo, $userId = 0)
{
    static $done = array();
    if ((int) $userId <= 0 && function_exists('user_wa_pack_uid')) {
        $userId = user_wa_pack_uid();
    }
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return;
    }
    $row = portal_setup_row($pdo, $userId);
    if (!$row) {
        return;
    }
    $pan = preg_replace('/\D+/', '', isset($row['master_pan']) ? (string) $row['master_pan'] : '');
    $holder = isset($row['master_holder']) ? trim((string) $row['master_holder']) : '';
    $brand = isset($row['brand_name']) ? trim((string) $row['brand_name']) : '';
    $sig = $userId . '|' . $pan . '|' . $holder . '|' . $brand . '|' . (empty($row['master_on']) ? '0' : '1');
    if (isset($done[$sig])) {
        return;
    }
    $done[$sig] = true;
    $pack = user_wa_pack_get($pdo, $userId);
    if (!empty($pack['templates']) && is_array($pack['templates'])) {
        $changed = false;
        if (!isset($pack['templates']['reminder_auto']) || !is_array($pack['templates']['reminder_auto'])
            || trim((string) (isset($pack['templates']['reminder_auto']['body']) ? $pack['templates']['reminder_auto']['body'] : '')) === '') {
            $seedBody = "السلام عليكم {name}\nتذكير تلقائي: يرجى تسديد الديون البالغة {debt}\nلتجنب قطع الخدمة";
            if (!empty($pack['templates']['debt_remind']['body'])) {
                $seedBody = (string) $pack['templates']['debt_remind']['body'];
            }
            $pack['templates']['reminder_auto'] = array(
                'label' => 'تذكير دين (تلقائي)',
                'body' => $seedBody,
                'on' => 1,
                'builtin' => true,
            );
            $changed = true;
        }
        if ($pan !== '' && !empty($row['master_on'])) {
            $payBlock = "اسم المكتب: {office}\nالشركة: {company}\nاسم الماستر: {master_name}\nرقم الماستر: ({master_account})";
            foreach (array('activation_credit', 'activation_credit_debts') as $pk) {
                if (empty($pack['templates'][$pk]['body'])) {
                    continue;
                }
                $body = (string) $pack['templates'][$pk]['body'];
                if (strpos($body, '{master_account}') !== false || ($pan !== '' && strpos($body, $pan) !== false) || strpos($body, '****') !== false) {
                    continue;
                }
                $pack['templates'][$pk]['body'] = rtrim($body) . "\n" . $payBlock;
                $changed = true;
            }
        }
        foreach ($pack['templates'] as $k => $tRow) {
            if (!is_array($tRow) || !isset($tRow['body'])) {
                continue;
            }
            $body = (string) $tRow['body'];
            $new = portal_setup_text_for_row($body, $row);
            if ($new !== $body) {
                $pack['templates'][$k]['body'] = $new;
                $changed = true;
            }
        }
        if ($changed) {
            user_wa_pack_save($pdo, $pack, $userId);
        }
    }
    portal_setup_sync_tenant_templates($pdo, $userId, $row);
}

function portal_setup_sync_tenant_templates($pdo, $userId, $row)
{
    if (!$pdo || !function_exists('tenant_wa_templates_get') || !function_exists('tenant_wa_templates_save')) {
        return;
    }
    try {
        $st = $pdo->prepare('SELECT tenant_id FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => (int) $userId));
        $tid = (int) $st->fetchColumn();
    } catch (Exception $e) {
        return;
    }
    if ($tid <= 1) {
        return;
    }
    $catalog = tenant_wa_templates_get($pdo, $tid);
    if (!$catalog) {
        return;
    }
    $changed = false;
    foreach ($catalog as $k => $tRow) {
        if (!is_array($tRow) || !isset($tRow['body'])) {
            continue;
        }
        $body = (string) $tRow['body'];
        $new = portal_setup_text_for_row($body, $row);
        if ($new !== $body) {
            $catalog[$k]['body'] = $new;
            $changed = true;
        }
    }
    if ($changed) {
        tenant_wa_templates_save($pdo, $catalog, $tid);
    }
}

function portal_setup_save($pdo, $userId, $fields, $done)
{
    portal_setup_ensure($pdo);
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return false;
    }
    $name = isset($fields['display_name']) ? trim((string) $fields['display_name']) : '';
    $brand = isset($fields['brand_name']) ? trim((string) $fields['brand_name']) : '';
    $activity = isset($fields['activity_name']) ? trim((string) $fields['activity_name']) : '';
    $masterOn = !empty($fields['master_on']) ? 1 : 0;
    $pan = preg_replace('/\D+/', '', isset($fields['master_pan']) ? (string) $fields['master_pan'] : '');
    $holder = isset($fields['master_holder']) ? trim((string) $fields['master_holder']) : '';
    if ($masterOn) {
        if (strlen($pan) < 10 || strlen($pan) > 32 || $holder === '') {
            return false;
        }
    } else {
        $pan = '';
        $holder = '';
    }
    try {
        $sql = 'UPDATE admin_users SET setup_done = :done, brand_name = :b, activity_name = :act, master_on = :mo, master_pan = :pan, master_holder = :mh';
        $bind = array(
            ':done' => $done ? 1 : 0,
            ':b' => $brand,
            ':act' => $activity,
            ':mo' => $masterOn,
            ':pan' => $pan,
            ':mh' => $holder,
            ':id' => $userId,
        );
        if ($name !== '') {
            $sql .= ', display_name = :dn';
            $bind[':dn'] = $name;
        }
        $sql .= ' WHERE id = :id';
        $pdo->prepare($sql)->execute($bind);
        if (function_exists('portal_setup_sync_pack')) {
            portal_setup_sync_pack($pdo, $userId);
        }
        return true;
    } catch (Exception $e) {
        return false;
    }
}

function saas_mark_expired_tenants($pdo)
{
    try {
        $pdo->exec(
            "UPDATE tenants SET status = 'expired'
             WHERE id > 1 AND status = 'active'
               AND (
                 (subscription_expires_at IS NOT NULL AND subscription_expires_at < NOW())
                 OR (subscription_expires_at IS NULL AND trial_ends_at IS NOT NULL AND trial_ends_at < NOW())
               )
               AND NOT (
                 (subscription_expires_at IS NOT NULL AND subscription_expires_at >= NOW())
                 OR (trial_ends_at IS NOT NULL AND trial_ends_at >= NOW())
               )"
        );
    } catch (Exception $e) {
    }
}
