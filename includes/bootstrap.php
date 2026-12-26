<?php

$configFile = __DIR__ . '/../config/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    echo 'Config missing';
    exit;
}

$config = require $configFile;

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/lang.php';

$settings = settings_load();
$config = apply_settings_to_config($config, $settings);

date_default_timezone_set(isset($config['timezone']) ? $config['timezone'] : 'Asia/Baghdad');

function app_session_days()
{
    global $settings, $config;
    $days = 3;
    if (is_array($settings) && isset($settings['login_session_days'])) {
        $days = (int) $settings['login_session_days'];
    } elseif (is_array($config) && isset($config['login_session_days'])) {
        $days = (int) $config['login_session_days'];
    }
    if ($days < 1) {
        $days = 1;
    }
    if ($days > 30) {
        $days = 30;
    }
    return $days;
}

function app_session_lifetime()
{
    return app_session_days() * 24 * 60 * 60;
}

function app_remember_secret()
{
    global $config;
    if (is_array($config) && !empty($config['cron_secret'])) {
        return (string) $config['cron_secret'];
    }
    if (is_array($config) && !empty($config['admin_password'])) {
        return hash('sha256', (string) $config['admin_password']);
    }
    return 'wifi-net-sales-remember';
}

function app_remember_clear()
{
    $expires = time() - 3600;
    if (defined('PHP_VERSION_ID') && PHP_VERSION_ID >= 70300) {
        setcookie('app_remember', '', array(
            'expires' => $expires,
            'path' => '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ));
        setcookie('app_remember', '', array(
            'expires' => $expires,
            'path' => '/',
            'secure' => false,
            'httponly' => true,
            'samesite' => 'Lax',
        ));
    } else {
        setcookie('app_remember', '', $expires, '/', '', true, true);
        setcookie('app_remember', '', $expires, '/', '', false, true);
    }
    unset($_COOKIE['app_remember']);
}

function app_remember_set($userId, $username)
{
    $userId = (int) $userId;
    $username = trim((string) $username);
    $life = app_session_lifetime();
    $exp = time() + $life;
    $sig = hash_hmac('sha256', $userId . '|' . $username . '|' . $exp, app_remember_secret());
    $val = $userId . '|' . rawurlencode($username) . '|' . $exp . '|' . $sig;
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    if (defined('PHP_VERSION_ID') && PHP_VERSION_ID >= 70300) {
        setcookie('app_remember', $val, array(
            'expires' => $exp,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ));
    } else {
        setcookie('app_remember', $val, $exp, '/', '', $secure, true);
    }
    $_COOKIE['app_remember'] = $val;
}

function app_remember_try_restore($pdo)
{
    if (!empty($_SESSION['admin_logged_in'])) {
        return;
    }
    if (empty($_COOKIE['app_remember']) || !is_string($_COOKIE['app_remember'])) {
        return;
    }
    $parts = explode('|', (string) $_COOKIE['app_remember']);
    if (count($parts) !== 4) {
        app_remember_clear();
        return;
    }
    $userId = (int) $parts[0];
    $username = rawurldecode($parts[1]);
    $exp = (int) $parts[2];
    $sig = $parts[3];
    if ($exp < time() || $username === '') {
        app_remember_clear();
        return;
    }
    $expect = hash_hmac('sha256', $userId . '|' . $username . '|' . $exp, app_remember_secret());
    if (!hash_equals($expect, $sig)) {
        app_remember_clear();
        return;
    }
    try {
        if ($userId > 0) {
            $st = $pdo->prepare('SELECT * FROM admin_users WHERE id = :id AND is_active = 1 LIMIT 1');
            $st->execute(array(':id' => $userId));
        } else {
            $st = $pdo->prepare('SELECT * FROM admin_users WHERE username = :u AND is_active = 1 LIMIT 1');
            $st->execute(array(':u' => $username));
        }
        $row = $st->fetch();
        if ($row && function_exists('set_admin_session_from_row')) {
            set_admin_session_from_row($row);
            app_session_refresh_cookie();
            app_remember_set((int) $row['id'], isset($row['username']) ? $row['username'] : $username);
            return;
        }
        if ($userId === 0 && strtolower($username) === 'admin') {
            $_SESSION['admin_logged_in'] = true;
            $_SESSION['admin_user_id'] = 0;
            $_SESSION['admin_username'] = 'admin';
            $_SESSION['admin_display_name'] = 'Admin';
            $_SESSION['admin_role'] = 'admin';
            app_session_refresh_cookie();
            app_remember_set(0, 'admin');
            return;
        }
    } catch (Exception $e) {
    }
    app_remember_clear();
}

function app_session_refresh_cookie()
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $life = app_session_lifetime();
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    if (defined('PHP_VERSION_ID') && PHP_VERSION_ID >= 70300) {
        setcookie(session_name(), session_id(), array(
            'expires' => time() + $life,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ));
    } else {
        setcookie(session_name(), session_id(), time() + $life, '/', '', $secure, true);
    }
}

function app_session_start()
{
    $life = app_session_lifetime();
    if (function_exists('ini_set')) {
        @ini_set('session.gc_maxlifetime', (string) $life);
        @ini_set('session.cookie_lifetime', (string) $life);
        @ini_set('session.cookie_httponly', '1');
        @ini_set('session.use_only_cookies', '1');
        // مسار جلسات داخل المشروع إن أمكن — يقلل مسح الاستضافة
        $savePath = dirname(__DIR__) . '/storage/sessions';
        if (!is_dir($savePath)) {
            @mkdir($savePath, 0755, true);
        }
        if (is_dir($savePath) && is_writable($savePath)) {
            @ini_set('session.save_path', $savePath);
        }
    }
    if (session_status() === PHP_SESSION_NONE) {
        if (defined('PHP_VERSION_ID') && PHP_VERSION_ID >= 70300) {
            session_set_cookie_params(array(
                'lifetime' => $life,
                'path' => '/',
                'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
                'httponly' => true,
                'samesite' => 'Lax',
            ));
        } else {
            session_set_cookie_params($life, '/');
        }
        session_start();
    }
}

app_session_start();
if (!empty($_SESSION['admin_logged_in'])) {
    app_session_refresh_cookie();
}

if (isset($_GET['lang']) && ($_GET['lang'] === 'ar' || $_GET['lang'] === 'en')) {
    set_lang_preference($_GET['lang']);
}

$lang = current_lang($settings);
$GLOBALS['lang'] = $lang;
$siteName = isset($config['site_name']) ? $config['site_name'] : 'WiFi-Net-SALES';

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/system_status.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/whatsapp.php';
$earthlinkFile = __DIR__ . '/earthlink.php';
if (is_file($earthlinkFile)) {
    require_once $earthlinkFile;
}
$cardAccountingFile = __DIR__ . '/card_accounting.php';
if (is_file($cardAccountingFile)) {
    require_once $cardAccountingFile;
}
$packageGroupsFile = __DIR__ . '/package_groups.php';
if (is_file($packageGroupsFile)) {
    require_once $packageGroupsFile;
}

$pdo = db_connect($config);
$tenantsFile = __DIR__ . '/tenants.php';
if (is_file($tenantsFile)) {
    require_once $tenantsFile;
}
if (!empty($_SESSION['admin_logged_in'])
    && isset($_POST['info_remind_skip'])
    && function_exists('portal_setup_ensure')
    && function_exists('current_admin')
    && function_exists('verify_csrf')
    && verify_csrf(isset($_POST['csrf']) ? $_POST['csrf'] : '')) {
    $remindMe = current_admin();
    if ($remindMe && !empty($remindMe['id']) && !empty($_POST['info_remind_off'])) {
        portal_setup_ensure($pdo);
        try {
            $pdo->prepare('UPDATE admin_users SET info_remind_off = 1 WHERE id = :id')
                ->execute(array(':id' => (int) $remindMe['id']));
        } catch (Exception $eRemind) {
        }
    }
    $remindBack = isset($_POST['info_remind_back']) ? (string) $_POST['info_remind_back'] : 'index.php';
    if (!preg_match('/^[A-Za-z0-9_]+\.php$/', $remindBack)) {
        $remindBack = 'index.php';
    }
    redirect($remindBack);
}
if (!empty($_SESSION['admin_logged_in'])
    && isset($_POST['setup_wizard'])
    && function_exists('portal_setup_save')
    && function_exists('current_admin')
    && function_exists('verify_csrf')
    && verify_csrf(isset($_POST['csrf']) ? $_POST['csrf'] : '')) {
    $setupAdmin = current_admin();
    if ($setupAdmin && !empty($setupAdmin['id'])) {
        $setupUid = (int) $setupAdmin['id'];
        $setupSkip = isset($_POST['setup_skip']) && (string) $_POST['setup_skip'] === '1';
        $setupOk = true;
        if ($setupSkip) {
            // تأجيل فقط: النافذة ترجع عند التحديث أو الدخول مرة ثانية
            $setupOk = true;
        } else {
            $setupName = isset($_POST['setup_name']) ? trim((string) $_POST['setup_name']) : '';
            $setupOk = portal_setup_save($pdo, $setupUid, array(
                'display_name' => isset($_POST['setup_name']) ? $_POST['setup_name'] : '',
                'brand_name' => isset($_POST['setup_brand']) ? $_POST['setup_brand'] : '',
                'activity_name' => isset($_POST['setup_activity']) ? $_POST['setup_activity'] : '',
                'master_on' => isset($_POST['setup_master']) && (string) $_POST['setup_master'] === '1',
                'master_pan' => isset($_POST['setup_pan']) ? $_POST['setup_pan'] : '',
                'master_holder' => isset($_POST['setup_holder']) ? $_POST['setup_holder'] : '',
            ), true);
            if ($setupOk && $setupName !== '') {
                $_SESSION['admin_display_name'] = $setupName;
            }
            if ($setupOk) {
                $cpeFile = __DIR__ . '/cpe_check.php';
                if (is_file($cpeFile)) {
                    require_once $cpeFile;
                    $cpeTid = !empty($setupAdmin['tenant_id']) ? (int) $setupAdmin['tenant_id'] : 1;
                    $cpeOn = isset($_POST['setup_cpe_on']) && (string) $_POST['setup_cpe_on'] === '1';
                    $cpeUser = isset($_POST['setup_cpe_user']) ? trim((string) $_POST['setup_cpe_user']) : '';
                    $cpePass = isset($_POST['setup_cpe_pass']) ? (string) $_POST['setup_cpe_pass'] : '';
                    if (function_exists('cpe_watch_set')) {
                        if ($cpeOn && trim($cpePass) !== '') {
                            if ($cpeUser === '') {
                                $cpeUser = 'ubnt';
                            }
                            if (function_exists('cpe_agency_creds_save')) {
                                cpe_agency_creds_save($pdo, $cpeTid, $cpeUser, $cpePass);
                            }
                            if (function_exists('cpe_agency_pass_extra_save')) {
                                $cpeExtra = isset($_POST['setup_cpe_pass_extra']) && is_array($_POST['setup_cpe_pass_extra'])
                                    ? $_POST['setup_cpe_pass_extra'] : array();
                                cpe_agency_pass_extra_save($pdo, $cpeTid, $cpeExtra);
                            }
                            if (function_exists('cpe_agency_user_extra_save')) {
                                $cpeExtraUsers = isset($_POST['setup_cpe_user_extra']) && is_array($_POST['setup_cpe_user_extra'])
                                    ? $_POST['setup_cpe_user_extra'] : array();
                                cpe_agency_user_extra_save($pdo, $cpeTid, $cpeExtraUsers);
                            }
                        }
                        cpe_watch_set($pdo, $cpeTid, $cpeOn);
                    }
                }
                $setupPass = isset($_POST['setup_pass']) ? (string) $_POST['setup_pass'] : '';
                $setupPass2 = isset($_POST['setup_pass2']) ? (string) $_POST['setup_pass2'] : '';
                if ($setupPass !== '' || $setupPass2 !== '') {
                    if (strlen($setupPass) < 4 || $setupPass !== $setupPass2) {
                        $setupOk = false;
                        $_SESSION['setup_form_error'] = (isset($lang) && $lang === 'en')
                            ? 'Password must be at least 4 characters and match the confirmation.'
                            : 'كلمة المرور لازم 4 أحرف أو أكثر وتتطابق مع التأكيد.';
                    } elseif (function_exists('change_user_password')) {
                        change_user_password($pdo, $setupUid, $setupPass);
                    }
                }
            }
        }
        if ($setupOk) {
            if (!$setupSkip && function_exists('flash')) {
                flash('success', (isset($lang) && $lang === 'en') ? 'Saved' : 'تم حفظ المعلومات');
            }
            $setupBack = isset($_POST['setup_back']) ? (string) $_POST['setup_back'] : 'profile.php';
            if (!preg_match('/^[A-Za-z0-9_]+\.php$/', $setupBack)) {
                $setupBack = 'profile.php';
            }
            redirect($setupBack);
        }
        $_GET['setup'] = '1';
        if (empty($_SESSION['setup_form_error'])) {
            $_SESSION['setup_form_error'] = (isset($lang) && $lang === 'en')
                ? 'Master needs at least 10 digits and the name on the card, or leave it off.'
                : 'الماستر يحتاج رقم حساب من 10 أرقام أو أكثر واسم الحامل، أو خلّه مطفي.';
        }
    }
}
$zaincashFile = __DIR__ . '/zaincash.php';
if (is_file($zaincashFile)) {
    require_once $zaincashFile;
}
$tenantMigrateFile = __DIR__ . '/tenant_migrate.php';
if (is_file($tenantMigrateFile)) {
    require_once $tenantMigrateFile;
}
$tenantSasAccountsFile = __DIR__ . '/tenant_sas_accounts.php';
if (is_file($tenantSasAccountsFile)) {
    require_once $tenantSasAccountsFile;
}
$platformAdminFile = __DIR__ . '/platform_admin.php';
if (is_file($platformAdminFile)) {
    require_once $platformAdminFile;
}
$gdriveFile = __DIR__ . '/gdrive.php';
if (is_file($gdriveFile)) {
    require_once $gdriveFile;
}
$platformBackupFile = __DIR__ . '/platform_backup.php';
if (is_file($platformBackupFile)) {
    require_once $platformBackupFile;
}
$userHoldFile = __DIR__ . '/user_hold.php';
if (is_file($userHoldFile)) {
    require_once $userHoldFile;
}
if (function_exists('app_remember_try_restore')) {
    app_remember_try_restore($pdo);
}
if (!empty($_SESSION['admin_logged_in']) && function_exists('app_session_refresh_cookie')) {
    app_session_refresh_cookie();
}
if (!empty($_SESSION['admin_logged_in']) && isset($pdo) && function_exists('apply_admin_work_prefs_to_config')) {
    try {
        if (isset($_GET['lang']) && ($_GET['lang'] === 'ar' || $_GET['lang'] === 'en')
            && function_exists('admin_ui_prefs_save')) {
            admin_ui_prefs_save($pdo, 'language', $_GET['lang'] === 'en' ? 'en' : 'ar');
        }
        apply_admin_work_prefs_to_config($config, $settings, $pdo);
        if (isset($GLOBALS['lang']) && function_exists('current_lang')) {
            $lang = current_lang($settings);
            $GLOBALS['lang'] = $lang;
        }
    } catch (Exception $e) {
    }
}

require_once __DIR__ . '/invoices.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/rental.php';
require_once __DIR__ . '/cabinets.php';
require_once __DIR__ . '/devices.php';
require_once __DIR__ . '/earthlink_vpn.php';
require_once __DIR__ . '/dash_layout.php';
$sasServiceFile = __DIR__ . '/sas_service.php';
if (is_file($sasServiceFile)) {
    require_once $sasServiceFile;
}
$sasCacheFile = __DIR__ . '/sas_cache.php';
if (is_file($sasCacheFile)) {
    require_once $sasCacheFile;
}
$sasOwnFile = __DIR__ . '/sas_ownership.php';
if (is_file($sasOwnFile)) {
    require_once $sasOwnFile;
}
if (empty($GLOBALS['portal_light']) && function_exists('ensure_tenants_schema')) {
    try {
        ensure_tenants_schema($pdo, $config);
    } catch (Exception $e) {
    } catch (Throwable $e) {
    }
}
if (empty($GLOBALS['portal_light']) && !empty($_SESSION['admin_logged_in']) && function_exists('tenant_apply_wa_templates_to_config')) {
    try {
        tenant_apply_wa_templates_to_config($config, $pdo);
    } catch (Exception $e) {
    }
}
$portalScript = isset($_SERVER['SCRIPT_NAME']) ? (string) $_SERVER['SCRIPT_NAME'] : '';
$portalFastAuth = (strpos($portalScript, 'impersonate.php') !== false);
if (!empty($_SESSION['admin_logged_in']) && !$portalFastAuth && function_exists('user_apply_wa_pack_to_config')) {
    try {
        user_apply_wa_pack_to_config($config, $pdo);
    } catch (Exception $e) {
    }
}
if (empty($GLOBALS['portal_light']) && !empty($_SESSION['admin_logged_in']) && function_exists('tenant_attach_owner_data_if_empty')) {
    try {
        tenant_attach_owner_data_if_empty($pdo, $config);
    } catch (Exception $e) {
    }
}
if (empty($GLOBALS['portal_light']) && !empty($_SESSION['admin_logged_in']) && function_exists('subscriber_restore_foreign_ledger')) {
    try {
        subscriber_restore_foreign_ledger($pdo);
    } catch (Exception $e) {
    }
}
require_once __DIR__ . '/activate_service.php';
$scheduleCutFile = __DIR__ . '/schedule_cut.php';
if (is_file($scheduleCutFile)) {
    require_once $scheduleCutFile;
}
if (empty($GLOBALS['portal_light']) && !empty($_SESSION['admin_logged_in']) && isset($pdo) && function_exists('schedule_settings_for_tenant') && function_exists('current_tenant_id')) {
    try {
        $schedBoot = schedule_settings_for_tenant($pdo, (int) current_tenant_id());
        $config = schedule_config_with_tenant($config, $schedBoot);
    } catch (Exception $e) {
    }
}

$archivesFile = __DIR__ . '/archives.php';
if (is_file($archivesFile)) {
    require_once $archivesFile;
} else {
    if (!function_exists('ensure_monthly_archives_table')) {
        function ensure_monthly_archives_table($pdo) {}
    }
    if (!function_exists('archive_closed_months')) {
        function archive_closed_months($pdo) {}
    }
    if (!function_exists('compute_month_stats')) {
        function compute_month_stats($pdo, $ym)
        {
            return array(
                'activations' => 0,
                'sales' => 0.0,
                'collected' => 0.0,
                'cost' => 0.0,
                'profit' => 0.0,
                'debt' => 0.0,
            );
        }
    }
    if (!function_exists('list_monthly_archives')) {
        function list_monthly_archives($pdo)
        {
            return array();
        }
    }
    if (!function_exists('get_month_archive')) {
        function get_month_archive($pdo, $ym)
        {
            return null;
        }
    }
}

try {
    // فحص المخطط مرة كل ساعة لكل جلسة — لا تكرّر SHOW COLUMNS بكل طلب
    $needSchema = empty($GLOBALS['portal_light']) && (empty($_SESSION['_schema_ok_at']) || (time() - (int) $_SESSION['_schema_ok_at']) > 3600);
    if ($needSchema) {
        try {
            ensure_admin_users_table($pdo, $config);
        } catch (Exception $e) {
        }
        try {
            ensure_activity_logs_table($pdo);
        } catch (Exception $e) {
        }
        if (function_exists('ensure_monthly_archives_table')) {
            ensure_monthly_archives_table($pdo);
        }
        if (function_exists('ensure_rental_columns')) {
            ensure_rental_columns($pdo);
        }
        if (function_exists('ensure_subscriber_grace_days_column')) {
            ensure_subscriber_grace_days_column($pdo);
        }
        if (function_exists('ensure_subscriber_auto_activate_column')) {
            ensure_subscriber_auto_activate_column($pdo);
        }
        if (function_exists('ensure_preferred_plan_column')) {
            ensure_preferred_plan_column($pdo);
        }
        if (function_exists('ensure_subscriber_agent_column')) {
            ensure_subscriber_agent_column($pdo);
        }
        if (function_exists('ensure_card_accounting_tables')) {
            ensure_card_accounting_tables($pdo);
        }
        if (function_exists('ensure_phone_not_unique')) {
            ensure_phone_not_unique($pdo);
        }
        if (function_exists('ensure_name_unique')) {
            ensure_name_unique($pdo);
        }
        if (function_exists('ensure_sas_columns')) {
            ensure_sas_columns($pdo);
        }
        if (function_exists('ensure_sas_users_cache_table')) {
            ensure_sas_users_cache_table($pdo);
        }
        // ترقية خفيفة: عمود ترتيب الباقات
        try {
            $col = $pdo->query("SHOW COLUMNS FROM service_plans LIKE 'sort_order'")->fetch();
            if (!$col) {
                $pdo->exec('ALTER TABLE service_plans ADD COLUMN sort_order INT NOT NULL DEFAULT 100 AFTER cost_price');
                $pdo->exec('UPDATE service_plans SET sort_order = id * 10');
            }
        } catch (Exception $e) {
        }
        // ترقية: دين أغراض بدون اشتراك
        try {
            $col = $pdo->query("SHOW COLUMNS FROM invoices LIKE 'subscription_id'")->fetch();
            if ($col && strtoupper($col['Null']) === 'NO') {
                $fkRows = $pdo->query(
                    "SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = 'invoices'
                       AND COLUMN_NAME = 'subscription_id'
                       AND REFERENCED_TABLE_NAME IS NOT NULL"
                )->fetchAll();
                foreach ($fkRows as $fk) {
                    $pdo->exec('ALTER TABLE invoices DROP FOREIGN KEY `' . str_replace('`', '``', $fk['CONSTRAINT_NAME']) . '`');
                }
                $pdo->exec('ALTER TABLE invoices MODIFY subscription_id INT UNSIGNED NULL');
                try {
                    $pdo->exec(
                        'ALTER TABLE invoices
                         ADD CONSTRAINT fk_inv_subscription
                         FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE'
                    );
                } catch (Exception $e3) {
                }
            }
        } catch (Exception $e) {
        }
        $_SESSION['_schema_ok_at'] = time();
    }
} catch (Exception $e) {
} catch (Throwable $e) {
}

// مزامنة الدور/الاسم من قاعدة البيانات للجلسة الحالية
try {
    if (!empty($_SESSION['admin_logged_in']) && !empty($_SESSION['admin_user_id'])) {
        $stRole = $pdo->prepare(
            'SELECT role, display_name, username, is_active, sas_manager_id, wa_local_url, wa_local_key
             FROM admin_users WHERE id = :id LIMIT 1'
        );
        $stRole->execute(array(':id' => (int) $_SESSION['admin_user_id']));
        $liveUser = $stRole->fetch();
        if ($liveUser && (int) $liveUser['is_active'] === 1 && empty($_SESSION['admin_sas_shadow'])) {
            $_SESSION['admin_role'] = normalize_admin_role(isset($liveUser['role']) ? $liveUser['role'] : 'staff');
            $_SESSION['admin_display_name'] = $liveUser['display_name'];
            $_SESSION['admin_username'] = $liveUser['username'];
            $_SESSION['admin_sas_manager_id'] = isset($liveUser['sas_manager_id']) ? (int) $liveUser['sas_manager_id'] : 0;
            $_SESSION['admin_wa_local_url'] = isset($liveUser['wa_local_url']) ? (string) $liveUser['wa_local_url'] : '';
            $_SESSION['admin_wa_local_key'] = isset($liveUser['wa_local_key']) ? (string) $liveUser['wa_local_key'] : '';
        } elseif ($liveUser && (int) $liveUser['is_active'] !== 1
            && empty($_SESSION['admin_real_user_id'])
            && empty($_SESSION['admin_sas_shadow'])
        ) {
            $_SESSION = array();
        }
    }
    if (function_exists('impersonate_shadow_restore')) {
        impersonate_shadow_restore();
    }
} catch (Exception $e) {
} catch (Throwable $e) {
}

// طلبات العرض ما تبقى ماسكة قفل الجلسة. أي بنغ أو ساس بعدها ما يصفّن بقية التابات.
if (
    PHP_SAPI !== 'cli'
    && isset($_SERVER['REQUEST_METHOD'])
    && strtoupper((string) $_SERVER['REQUEST_METHOD']) === 'GET'
    && function_exists('app_session_close')
) {
    app_session_close();
}
