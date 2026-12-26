<?php

/** أيقونة SVG حديثة لروابط القائمة الجانبية */
function nav_side_ico($key)
{
    $key = strtolower(trim((string) $key));
    $paths = array(
        'dashboard' => '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
        'subscribers' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'cards' => '<rect x="2" y="5" width="20" height="14" rx="2.5"/><line x1="2" y1="10" x2="22" y2="10"/><line x1="6" y1="15" x2="10" y2="15"/>',
        'plans' => '<path d="M12 2l9 4.5v6.5c0 4.5-3.6 8.4-9 9.5-5.4-1.1-9-5-9-9.5V6.5L12 2z"/><path d="M9 12l2 2 4-4"/>',
        'agents' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/><path d="M16 11l2 2 4-4"/>',
        'accountants' => '<rect x="4" y="2" width="16" height="20" rx="2"/><line x1="8" y1="6" x2="16" y2="6"/><line x1="8" y1="10" x2="16" y2="10"/><line x1="8" y1="14" x2="12" y2="14"/><circle cx="16" cy="17" r="1.2"/>',
        'cabinets' => '<rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="3" y1="15" x2="21" y2="15"/><circle cx="7" cy="6" r="1"/><circle cx="7" cy="12" r="1"/><circle cx="7" cy="18" r="1"/>',
        'rentals' => '<path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><circle cx="12" cy="20" r="1.2"/>',
        'devices' => '<rect x="2" y="7" width="20" height="10" rx="2"/><path d="M6 7V5a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v2"/><circle cx="8" cy="12" r="1.2"/><circle cx="12" cy="12" r="1.2"/><circle cx="16" cy="12" r="1.2"/>',
        'debts' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="9" y1="13" x2="15" y2="13"/><line x1="9" y1="17" x2="13" y2="17"/>',
        'import_export' => '<path d="M12 3v12"/><polyline points="8 7 12 3 16 7"/><path d="M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4"/>',
        'movements' => '<polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><polyline points="7 23 3 19 7 15"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/>',
        'messages' => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'reports' => '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>',
        'profit' => '<polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/>',
        'logs' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><line x1="10" y1="9" x2="8" y2="9"/>',
        'activity' => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
        'company' => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/>',
        'billing' => '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/><circle cx="16" cy="15" r="1.5"/>',
        'invoices' => '<path d="M6 2h9l5 5v15a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2z"/><path d="M14 2v6h6"/><path d="M8 13h8"/><path d="M8 17h5"/>',
        'companies' => '<path d="M3 21h18"/><path d="M5 21V7l7-4 7 4v14"/><path d="M9 21v-6h6v6"/><path d="M9 9h.01"/><path d="M15 9h.01"/><path d="M9 13h.01"/><path d="M15 13h.01"/>',
        'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
    );
    $inner = isset($paths[$key]) ? $paths[$key] : $paths['dashboard'];
    return '<span class="nav-ico" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">'
        . $inner
        . '</svg></span>';
}

function nav_tenant_is_ftth($pdo, $config)
{
    if (function_exists('tenant_is_ftth') && tenant_is_ftth($pdo, $config)) {
        return true;
    }
    if (!$pdo || !function_exists('tenant_sas_accounts_list') || !function_exists('current_tenant_id')) {
        return false;
    }
    $tid = (int) current_tenant_id();
    if ($tid <= 0) {
        return false;
    }
    foreach (tenant_sas_accounts_list($pdo, $tid) as $acc) {
        if (!is_array($acc)) {
            continue;
        }
        if (isset($acc['service_kind']) && (string) $acc['service_kind'] === 'ftth') {
            return true;
        }
        $blob = strtolower(trim(
            (isset($acc['label']) ? (string) $acc['label'] : '')
            . ' '
            . (isset($acc['sas_host']) ? (string) $acc['sas_host'] : '')
        ));
        if (strpos($blob, 'ftth') !== false) {
            return true;
        }
        $cid = !empty($acc['company_id']) ? (int) $acc['company_id'] : 0;
        if ($cid <= 0) {
            continue;
        }
        try {
            $st = $pdo->prepare('SELECT name, sas_host FROM platform_companies WHERE id = :id LIMIT 1');
            $st->execute(array(':id' => $cid));
            $co = $st->fetch(PDO::FETCH_ASSOC);
            if (!$co) {
                continue;
            }
            $coBlob = strtolower(trim((string) $co['name'] . ' ' . (string) $co['sas_host']));
            if (strpos($coBlob, 'ftth') !== false) {
                return true;
            }
        } catch (Exception $e) {
        }
    }
    return false;
}

function render_header($title, $active = '', $subtitle = '', $titleAfter = '', $topToolsHtml = '')
{
    global $siteName, $lang, $settings, $pdo, $config;
    $flash = get_flash();
    $name = isset($siteName) ? $siteName : 'WiFi-Net-SALES';
    $page = isset($_SERVER['PHP_SELF']) ? basename($_SERVER['PHP_SELF']) : 'index.php';
    $isEn = ($lang === 'en');
    $adminNow = function_exists('current_admin') ? current_admin() : null;
    $setupError = '';
    if (!empty($_SESSION['setup_form_error'])) {
        $setupError = (string) $_SESSION['setup_form_error'];
        unset($_SESSION['setup_form_error']);
    }
    if ($adminNow && isset($pdo) && isset($_POST['setup_wizard']) && function_exists('portal_setup_save') && function_exists('verify_csrf') && verify_csrf(isset($_POST['csrf']) ? $_POST['csrf'] : '')) {
        $setupUid = (int) $adminNow['id'];
        $setupSkip = isset($_POST['setup_skip']) && (string) $_POST['setup_skip'] === '1';
        if ($setupSkip) {
            // تأجيل فقط: النافذة ترجع عند التحديث أو الدخول مرة ثانية
        } else {
            $setupOk = portal_setup_save($pdo, $setupUid, array(
                'display_name' => isset($_POST['setup_name']) ? $_POST['setup_name'] : '',
                'brand_name' => isset($_POST['setup_brand']) ? $_POST['setup_brand'] : '',
                'activity_name' => isset($_POST['setup_activity']) ? $_POST['setup_activity'] : '',
                'master_on' => isset($_POST['setup_master']) && (string) $_POST['setup_master'] === '1',
                'master_pan' => isset($_POST['setup_pan']) ? $_POST['setup_pan'] : '',
                'master_holder' => isset($_POST['setup_holder']) ? $_POST['setup_holder'] : '',
            ), true);
            if (!$setupOk) {
                $setupError = $isEn ? 'Master needs at least 10 digits and the name on the card, or leave it off.' : 'الماستر يحتاج رقم حساب من 10 أرقام أو أكثر واسم الحامل، أو خلّه مطفي.';
                $_GET['setup'] = '1';
            } else {
                $cpeFile = __DIR__ . '/cpe_check.php';
                if (is_file($cpeFile)) {
                    require_once $cpeFile;
                    $cpeTid = !empty($adminNow['tenant_id']) ? (int) $adminNow['tenant_id'] : 1;
                    $cpeOn = $cpeTid > 1 && isset($_POST['setup_cpe_on']) && (string) $_POST['setup_cpe_on'] === '1';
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
                if ($setupError === '' && ($setupPass !== '' || $setupPass2 !== '')) {
                    if (strlen($setupPass) < 4 || $setupPass !== $setupPass2) {
                        $setupError = $isEn
                            ? 'Password must be at least 4 characters and match the confirmation.'
                            : 'كلمة المرور لازم 4 أحرف أو أكثر وتتطابق مع التأكيد.';
                        $_GET['setup'] = '1';
                    } elseif (function_exists('change_user_password')) {
                        change_user_password($pdo, $setupUid, $setupPass);
                    }
                }
            }
        }
        if ($setupError === '' && function_exists('redirect')) {
            $setupBack = isset($_POST['setup_back']) ? (string) $_POST['setup_back'] : 'index.php';
            if (!preg_match('/^[A-Za-z0-9_]+\.php$/', $setupBack)) {
                $setupBack = 'index.php';
            }
            redirect($setupBack);
        }
    }
    $settingsActive = ($active === 'settings' || $active === 'whatsapp' || $active === 'backup' || $active === 'users' || $active === 'schedule' || $active === 'my_sas');
    $can = function ($p) {
        return function_exists('user_can') ? user_can($p) : true;
    };
    $userLabel = '';
    if ($adminNow) {
        $userLabel = !empty($adminNow['display_name']) ? $adminNow['display_name'] : (isset($adminNow['username']) ? $adminNow['username'] : '');
    }
    $qs = $_GET;
    unset($qs['lang']);
    $baseQs = http_build_query($qs);
    $langToggle = ($isEn ? 'ar' : 'en');
    $langHref = $page . '?' . ($baseQs !== '' ? $baseQs . '&' : '') . 'lang=' . $langToggle;
    $bgMode = (function_exists('app_bg_mode') && is_array($settings)) ? app_bg_mode($settings) : 'color';
    $bgColor = (function_exists('login_bg_color') && is_array($settings)) ? login_bg_color($settings) : '#1b2a38';
    $bgUrl = (function_exists('login_bg_url') && is_array($settings)) ? login_bg_url($settings) : '';
    if ($bgMode === 'image' && $bgUrl === '') {
        $bgMode = 'color';
    }
    $brandIcon = (function_exists('brand_icon_url') && is_array($settings))
        ? brand_icon_url($settings)
        : '';
    $uiTheme = function_exists('ui_theme_current') ? ui_theme_current(isset($pdo) ? $pdo : null) : 'classic';
    $uiTheme = ($uiTheme === 'glass') ? 'glass' : 'classic';
    $prefsBgEarly = array();
    if (isset($pdo) && function_exists('admin_ui_prefs_load')) {
        $prefsBgEarly = admin_ui_prefs_load($pdo);
        if (!is_array($prefsBgEarly)) {
            $prefsBgEarly = array();
        }
    }
    $webDir = function_exists('app_web_dir') ? app_web_dir() : '';
    ?>
<!DOCTYPE html>
<html lang="<?php echo e($lang); ?>" dir="<?php echo $isEn ? 'ltr' : 'rtl'; ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($title); ?> | <?php echo e($name); ?></title>
    <?php if ($brandIcon !== ''): ?>
    <link rel="icon" href="<?php echo e($brandIcon); ?>">
    <?php else: ?>
    <link rel="icon" href="assets/favicon.svg?v=2" type="image/svg+xml">
    <link rel="icon" href="assets/favicon.png?v=2" type="image/png" sizes="32x32">
    <?php endif; ?>
    <link rel="apple-touch-icon" href="<?php echo e($brandIcon !== '' ? $brandIcon : 'assets/apple-touch-icon.png?v=2'); ?>">
    <link rel="stylesheet" href="assets/style.css?v=ui32">
    <?php
    // خلفية الثيم الزجاجي: شخصية أولاً — لا يلغيها bg_mode=none الخاص بنظام الكلاسيك
    $userGlassOff = (is_array($prefsBgEarly) && !empty($prefsBgEarly['app_bg_off']));
    $bgOff = ($bgMode === 'none') || $userGlassOff;
    $glassBgSrc = '';
    if ($uiTheme === 'glass' && !$userGlassOff) {
        $glassCustom = function_exists('ui_glass_bg_url')
            ? ui_glass_bg_url(isset($pdo) ? $pdo : null, is_array($settings) ? $settings : null)
            : '';
        if ($glassCustom !== '') {
            $glassBgSrc = $glassCustom;
        } elseif ($bgMode === 'image' && $bgUrl !== '') {
            $glassBgSrc = $bgUrl;
            if ($glassBgSrc !== '' && $glassBgSrc[0] !== '/' && strpos($glassBgSrc, 'uploads/') === 0) {
                $glassBgSrc = $webDir . $glassBgSrc;
            }
        } else {
            $glassBgSrc = $webDir . 'assets/glass-bg.jpg?v=2';
        }
    } elseif (!$bgOff) {
        // كلاسيك مع خلفية نظام (إن وُجدت)
        if ($bgMode === 'image' && $bgUrl !== '') {
            $glassBgSrc = $bgUrl;
            if ($glassBgSrc !== '' && $glassBgSrc[0] !== '/' && strpos($glassBgSrc, 'uploads/') === 0) {
                $glassBgSrc = $webDir . $glassBgSrc;
            }
        }
    }
    ?>
    <style>
        /*
         * سبب التهنيك السابق: backdrop-filter + transform animation + background-attachment:fixed
         * على ويندوز يطلع مستطيلات بيض/سود (GPU compositing).
         * الحل: أنيميشن opacity فقط للثيم الزجاجي، وblur أقل طبقات، وخلفية scroll.
         */
        @keyframes uiEnterFade {
          from { opacity: 0; transform: translateY(14px); }
          to { opacity: 1; transform: none; }
        }
        @keyframes uiSideIn {
          from { opacity: 0; transform: translateX(var(--ui-side, -22px)); }
          to { opacity: 1; transform: none; }
        }
        @keyframes uiSoftPop {
          from { opacity: 0; transform: translateY(10px) scale(.98); }
          to { opacity: 1; transform: none; }
        }
        @keyframes uiGlassFade {
          from { opacity: 0; }
          to { opacity: 1; }
        }
        html[dir="rtl"] { --ui-side: 22px; }
        html[dir="ltr"] { --ui-side: -22px; }

        /* كلاسيك: حركة للمحتوى فقط — لا تلمس السايدبار (تكسر إخفاء الموبايل) */
        body.theme-classic .main { animation: uiEnterFade .58s .06s cubic-bezier(.22,.9,.28,1) both; }
        body.theme-classic .main-top { animation: uiSoftPop .5s .04s cubic-bezier(.22,.9,.28,1) both; }
        body.theme-classic .sas-boxes .sas-box,
        body.theme-classic .panel { animation: uiSoftPop .48s cubic-bezier(.22,.9,.28,1) both; }
        body.theme-classic .sas-boxes .sas-box:nth-child(1) { animation-delay: .05s; }
        body.theme-classic .sas-boxes .sas-box:nth-child(2) { animation-delay: .09s; }
        body.theme-classic .sas-boxes .sas-box:nth-child(3) { animation-delay: .13s; }
        body.theme-classic .sas-boxes .sas-box:nth-child(4) { animation-delay: .17s; }
        body.theme-classic .sas-boxes .sas-box:nth-child(5) { animation-delay: .21s; }
        body.theme-classic .sas-boxes .sas-box:nth-child(6) { animation-delay: .25s; }
        body.theme-classic .sas-boxes .sas-box:nth-child(7) { animation-delay: .29s; }
        body.theme-classic .sas-boxes .sas-box:nth-child(8) { animation-delay: .33s; }
        body.theme-classic .sas-boxes .sas-box:nth-child(n+9) { animation-delay: .37s; }

        /* زجاجي: opacity فقط — بدون أنيميشن على السايدبار */
        body.theme-glass .main,
        body.theme-glass .main-top,
        body.theme-glass .panel,
        body.theme-glass .sas-table-card,
        body.theme-glass .sas-boxes .sas-box {
          animation: uiGlassFade .45s ease both;
        }
        body.theme-glass .main { animation-delay: .05s; }
        body.theme-glass .sas-boxes .sas-box:nth-child(1) { animation-delay: .06s; }
        body.theme-glass .sas-boxes .sas-box:nth-child(2) { animation-delay: .1s; }
        body.theme-glass .sas-boxes .sas-box:nth-child(3) { animation-delay: .14s; }
        body.theme-glass .sas-boxes .sas-box:nth-child(4) { animation-delay: .18s; }
        body.theme-glass .sas-boxes .sas-box:nth-child(n+5) { animation-delay: .22s; }

        /* هاتف: القائمة مخفية حتى sidebar-open — لا تدع الأنيميشن يثبت transform */
        @media (max-width: 900px) {
          body.theme-classic .sidebar,
          body.theme-glass .sidebar {
            animation: none !important;
          }
          body.rtl .sidebar,
          body:not(.ltr) .sidebar {
            transform: translateX(110%) !important;
          }
          body.ltr .sidebar {
            transform: translateX(-110%) !important;
          }
          .app.sidebar-open .sidebar,
          body.ltr .app.sidebar-open .sidebar,
          body.rtl .app.sidebar-open .sidebar,
          body:not(.ltr) .app.sidebar-open .sidebar {
            transform: translateX(0) !important;
          }
        }

        @media (prefers-reduced-motion: reduce) {
          body.theme-classic .main,
          body.theme-classic .main-top,
          body.theme-classic .sas-boxes .sas-box,
          body.theme-classic .panel,
          body.theme-glass .main,
          body.theme-glass .main-top,
          body.theme-glass .panel,
          body.theme-glass .sas-table-card,
          body.theme-glass .sas-boxes .sas-box { animation: none !important; }
        }

        .glass-card {
            background: rgba(248, 250, 252, 0.48);
            border: 1px solid rgba(255, 255, 255, 0.28);
            border-radius: 16px;
            box-shadow: 0 8px 28px rgba(15, 23, 42, 0.12);
            color: #0f172a;
        }
        /* زجاج أشفّ — خلفية صورة واضحة + بطاقات شفافة فوقها */
        body.theme-glass {
            --glass-bg: rgba(248, 250, 252, 0.52);
            --glass-bg-soft: rgba(248, 250, 252, 0.4);
            --glass-line: rgba(255, 255, 255, 0.28);
            --glass-ink: #0f172a;
            --glass-text: #0f172a;
            --glass-muted: #334155;
            --glass-side: rgba(12, 18, 28, 0.78);
            background-color: #1a1f2a !important;
            background-image: <?php echo $glassBgSrc !== '' ? ('url("' . e($glassBgSrc) . '")') : 'none'; ?> !important;
            background-size: cover !important;
            background-position: center center !important;
            background-repeat: no-repeat !important;
            background-attachment: scroll !important;
            color: var(--glass-ink);
        }
        body.theme-glass .bg-bubbles { display: none !important; }
        body.theme-classic {
            --card: #ffffff;
            --card-solid: #ffffff;
            --line: #e6ebf2;
            --blur: none;
            background: #eef2f6 !important;
            background-image: none !important;
            background-attachment: scroll !important;
        }
        body.theme-classic .bg-bubbles { display: none !important; }
        body.theme-classic .panel,
        body.theme-classic .card,
        body.theme-classic .glass-panel,
        body.theme-classic .main-top,
        body.theme-classic .sas-table-card,
        body.theme-classic .modal-card,
        body.theme-classic .cat-block,
        body.theme-classic .sched-table-wrap,
        body.theme-classic .msg-table-wrap,
        body.theme-classic .debts-table-wrap,
        body.theme-classic .chart-panel,
        body.theme-classic .login-as-card {
            background: #fff !important;
            backdrop-filter: none !important;
            -webkit-backdrop-filter: none !important;
            border-color: #e6ebf2 !important;
        }
        body.theme-classic .sidebar {
            background: #2f3844 !important;
            backdrop-filter: none !important;
            -webkit-backdrop-filter: none !important;
        }
        body.theme-glass .app,
        body.theme-glass .main,
        body.theme-glass .container,
        body.theme-glass .table-wrap { background: transparent !important; color: inherit; }

        body.theme-glass .main-top,
        body.theme-glass .panel,
        body.theme-glass .card,
        body.theme-glass .sas-table-card,
        body.theme-glass .glass-panel,
        body.theme-glass .sched-table-wrap,
        body.theme-glass .msg-table-wrap,
        body.theme-glass .debts-table-wrap,
        body.theme-glass .chart-panel,
        body.theme-glass .cat-block,
        body.theme-glass .cards-page .cat-block,
        body.theme-glass .modal-card,
        body.theme-glass .ops-modal-card {
            background: var(--glass-bg) !important;
            backdrop-filter: blur(16px) saturate(1.2) !important;
            -webkit-backdrop-filter: blur(16px) saturate(1.2) !important;
            border: 1px solid var(--glass-line) !important;
            border-radius: 16px !important;
            box-shadow: 0 10px 30px rgba(15, 23, 42, 0.12);
            color: var(--glass-ink) !important;
        }
        /* نافذة الدخول بصفة: دائماً وسط الشاشة */
        .login-as-modal {
            position: fixed !important;
            inset: 0 !important;
            z-index: 200000 !important;
            display: flex !important;
            align-items: center !important;
            justify-content: center !important;
            padding: 16px !important;
            margin: 0 !important;
            background: rgba(15, 23, 42, 0.5) !important;
            box-sizing: border-box !important;
        }
        .login-as-modal[hidden] {
            display: none !important;
        }
        .login-as-card {
            position: relative !important;
            margin: auto !important;
            width: min(420px, 100%) !important;
            max-height: min(88vh, 640px) !important;
            overflow: auto !important;
            flex: 0 0 auto !important;
            align-self: center !important;
        }
        body.theme-glass .login-as-card {
            background: rgba(255, 255, 255, 0.94) !important;
            backdrop-filter: blur(18px) saturate(1.2) !important;
            -webkit-backdrop-filter: blur(18px) saturate(1.2) !important;
            border: 1px solid rgba(15, 23, 42, 0.12) !important;
            border-radius: 16px !important;
            box-shadow: 0 20px 50px rgba(15, 23, 42, 0.28) !important;
            color: #0f172a !important;
        }
        /* سايدبار غامق للقائمة فقط */
        body.theme-glass .sidebar {
            background: var(--glass-side) !important;
            backdrop-filter: blur(16px) saturate(1.15) !important;
            -webkit-backdrop-filter: blur(16px) saturate(1.15) !important;
            border: 0 !important;
            border-inline-end: 1px solid rgba(255,255,255,0.12) !important;
            border-radius: 0 !important;
            color: #f8fafc !important;
            box-shadow: none;
        }
        /* قوائم السياق فاتحة وواضحة */
        body.theme-glass .ops-dropdown,
        body.theme-glass .cols-dropdown,
        body.theme-glass .filter-dropdown,
        body.theme-glass .top-admin-dropdown,
        body.theme-glass .ops-panel {
            background: rgba(255, 255, 255, 0.88) !important;
            backdrop-filter: blur(18px) saturate(1.2) !important;
            -webkit-backdrop-filter: blur(18px) saturate(1.2) !important;
            border: 1px solid rgba(15, 23, 42, 0.12) !important;
            border-radius: 14px !important;
            box-shadow: 0 14px 36px rgba(15, 23, 42, 0.18) !important;
            color: #0f172a !important;
        }
        body.theme-glass .ops-dropdown .ops-item,
        body.theme-glass .ops-dropdown a.ops-item,
        body.theme-glass .ops-dropdown button.ops-item,
        body.theme-glass .ops-panel .ops-item,
        body.theme-glass .top-admin-dropdown a,
        body.theme-glass .top-admin-dropdown button,
        body.theme-glass .cols-dropdown,
        body.theme-glass .cols-dropdown label,
        body.theme-glass .filter-dropdown,
        body.theme-glass .filter-dropdown label {
            color: #0f172a !important;
            background: transparent !important;
        }
        body.theme-glass .ops-dropdown .ops-item:hover,
        body.theme-glass .ops-dropdown button.ops-item:hover,
        body.theme-glass .ops-dropdown a.ops-item:hover,
        body.theme-glass .top-admin-dropdown a:hover,
        body.theme-glass .top-admin-dropdown button:hover {
            background: #f1f5f9 !important;
            color: #0f172a !important;
        }
        body.theme-glass .ops-item.ops-warn { color: #b45309 !important; }
        body.theme-glass .ops-item.ops-danger { color: #dc2626 !important; }
        body.theme-glass #opsItemHint { color: #64748b !important; }

        body.theme-glass .panel,
        body.theme-glass .cat-block,
        body.theme-glass .cards-page .cat-block,
        body.theme-glass .sas-table-card,
        body.theme-glass .modal-card {
            overflow: hidden !important;
            border-radius: 16px !important;
        }
        body.theme-glass .cards-page .cat-head {
            background: rgba(15, 23, 42, 0.04) !important;
            color: var(--glass-ink) !important;
            border: 0 !important;
        }
        body.theme-glass .cards-page .cat-head h3,
        body.theme-glass .cards-page .cat-chevron { color: var(--glass-ink) !important; }
        body.theme-glass .cards-page .cat-body {
            border-top-color: rgba(15, 23, 42, 0.08) !important;
            background: transparent !important;
        }
        body.theme-glass .cards-page .chip,
        body.theme-glass .cards-page .chip.free {
            background: rgba(248, 250, 252, 0.42) !important;
            border-color: rgba(15, 23, 42, 0.1) !important;
            color: var(--glass-ink) !important;
            border-radius: 12px !important;
        }
        body.theme-glass .cards-page .pin,
        body.theme-glass .cards-page .by-line { color: #334155 !important; }
        body.theme-glass .cards-page .pill {
            background: #e2e8f0 !important;
            color: #334155 !important;
            border: 0;
        }
        body.theme-glass .cards-page .pill.ok {
            background: #dcfce7 !important;
            color: #166534 !important;
        }
        body.theme-glass .cards-page .pill.bad {
            background: #fee2e2 !important;
            color: #991b1b !important;
        }
        body.theme-glass .sched-toolbar,
        body.theme-glass .sched-stat,
        body.theme-glass .msg-toolbar,
        body.theme-glass .msg-compose,
        body.theme-glass .debts-toolbar,
        body.theme-glass .debts-add,
        body.theme-glass .ping-mode,
        body.theme-glass .theme-card {
            background: var(--glass-bg-soft) !important;
            border-color: rgba(15, 23, 42, 0.1) !important;
            color: var(--glass-ink) !important;
            backdrop-filter: none !important;
            -webkit-backdrop-filter: none !important;
            border-radius: 16px !important;
        }
        /* لا تلمس background-image لمعاينة صورة الخلفية */
        body.theme-glass .login-bg-preview {
            border-color: rgba(15, 23, 42, 0.1) !important;
            border-radius: 16px !important;
            background-color: transparent !important;
            background-size: cover !important;
            background-position: center center !important;
            background-repeat: no-repeat !important;
        }
        body.theme-glass .theme-prev-glass {
            background-color: #1a1f2a !important;
            background-size: cover !important;
            background-position: center center !important;
            background-repeat: no-repeat !important;
        }
        .ui-glass-photo {
            position: fixed;
            inset: 0;
            z-index: 0;
            pointer-events: none;
            background-color: #1a1f2a;
            background-size: cover;
            background-position: center center;
            background-repeat: no-repeat;
        }
        body.theme-glass .app,
        body.theme-glass .bg-bubbles {
            position: relative;
            z-index: 1;
        }
        body.theme-glass .msg-compose {
            overflow: hidden !important;
            padding: 14px !important;
        }
        body.theme-glass .msg-compose textarea,
        body.theme-glass .msg-compose input,
        body.theme-glass .msg-compose select {
            border-radius: 12px !important;
            background: rgba(248, 250, 252, 0.55) !important;
        }
        body.theme-glass .tabs a {
            background: var(--glass-bg-soft) !important;
            border-color: rgba(15, 23, 42, 0.1) !important;
            color: var(--glass-ink) !important;
            border-radius: 999px !important;
        }
        body.theme-glass .tabs {
            background: transparent !important;
            border: 0 !important;
            box-shadow: none !important;
            backdrop-filter: none !important;
            -webkit-backdrop-filter: none !important;
            gap: 8px;
            padding: 0;
        }
        body.theme-glass .sas-table-card,
        body.theme-glass .msg-table-wrap,
        body.theme-glass .debts-table-wrap,
        body.theme-glass .sched-table-wrap {
            overflow: hidden !important;
            border-radius: 16px !important;
            padding: 0 !important;
        }
        body.theme-glass .sas-table-headbar {
            background: rgba(15, 23, 42, 0.05) !important;
            border: 0 !important;
            border-bottom: 1px solid rgba(15, 23, 42, 0.08) !important;
            border-radius: 0 !important;
            color: var(--glass-ink) !important;
            backdrop-filter: none !important;
            -webkit-backdrop-filter: none !important;
        }
        body.theme-glass .sas-headbar-name,
        body.theme-glass .sas-headbar-title,
        body.theme-glass .sas-table-headbar .sas-found,
        body.theme-glass .sas-table-headbar,
        body.theme-glass .sas-table-headbar * {
            color: var(--glass-ink) !important;
        }
        body.theme-glass .sas-table-headbar .sas-found { opacity: 0.72 !important; }
        body.theme-glass .sas-table-card > .table-wrap,
        body.theme-glass .msg-table-wrap > .table-wrap,
        body.theme-glass .debts-table-wrap > .table-wrap {
            margin: 0 !important;
            border: 0 !important;
            border-radius: 0 !important;
            background: transparent !important;
            box-shadow: none !important;
        }
        body.theme-glass .sas-table-card table,
        body.theme-glass .sas-table-card #subsTable { border-radius: 0 !important; }
        body.theme-glass .sas-table-tools .tool-ico {
            color: #334155 !important;
            background: transparent !important;
        }
        body.theme-glass .sas-table-tools .tool-ico:hover,
        body.theme-glass .sas-table-tools .tool-ico.is-on {
            color: #0369a1 !important;
            background: rgba(14, 165, 233, 0.12) !important;
        }
        body.theme-glass .panel h2,
        body.theme-glass .card h2,
        body.theme-glass .meta,
        body.theme-glass label,
        body.theme-glass .sas-dash h2,
        body.theme-glass .sas-dash h2.sas-sec,
        body.theme-glass .theme-card-name,
        body.theme-glass .theme-card-sub,
        body.theme-glass small {
            color: var(--glass-muted) !important;
        }
        body.theme-glass .panel h2,
        body.theme-glass .theme-card-name { color: var(--glass-ink) !important; }

        body.theme-glass .main-top {
            margin: 12px 14px 0;
            border-radius: 18px !important;
            overflow: visible !important;
            color: var(--glass-ink);
        }
        body.theme-glass .main-top .page-title,
        body.theme-glass .main-top h1,
        body.theme-glass .main-top .title,
        body.theme-glass .menu-btn,
        body.theme-glass .side-menu-btn { color: var(--glass-ink) !important; }

        body.theme-glass .main-top-end,
        body.theme-glass .top-admin-menu {
            position: relative;
            z-index: 50;
            overflow: visible !important;
        }
        body.theme-glass .main-top-end .top-user-cluster,
        body.theme-glass .top-user-cluster {
            background: rgba(248, 250, 252, 0.55) !important;
            border: 1px solid rgba(255, 255, 255, 0.28) !important;
            border-radius: 999px !important;
            box-shadow: 0 4px 14px rgba(15, 23, 42, 0.08);
            overflow: visible !important;
            pointer-events: auto !important;
        }
        body.theme-glass .top-lang-btn,
        body.theme-glass .top-profile-btn {
            background: transparent !important;
            color: var(--glass-ink) !important;
            border: 0 !important;
            border-radius: 0 !important;
            box-shadow: none !important;
            pointer-events: auto !important;
            cursor: pointer !important;
            position: relative;
            z-index: 2;
        }
        body.theme-glass .top-admin-dropdown {
            z-index: 100050 !important;
            overflow: visible !important;
            pointer-events: auto !important;
        }
        /* بدون مربع خلف حرف اللغة */
        body.theme-glass .top-lang-btn {
            border-inline-start: 1px solid rgba(15, 23, 42, 0.1) !important;
            background: transparent !important;
        }
        body.theme-glass .top-lang-btn:hover,
        body.theme-glass .top-profile-btn:hover {
            background: rgba(15, 23, 42, 0.05) !important;
        }
        body.theme-glass .top-profile-btn { font-weight: 800; }
        body.theme-glass .top-profile-name { color: var(--glass-ink) !important; }
        body.theme-glass .top-as-agent {
            background: rgba(14, 165, 233, 0.18) !important;
            color: #0369a1 !important;
            border: 0;
        }
        body.theme-glass .top-profile-avatar {
            background: rgba(15, 23, 42, 0.08) !important;
            color: #334155 !important;
            border: 1px solid rgba(15, 23, 42, 0.08);
        }

        /* وجدز: شفافة + ألوان زاهية من نقاط التلوين بالإعدادات */
        body.theme-glass .sas-box {
            --g1: rgba(45, 212, 191, 0.62);
            --g2: rgba(13, 148, 136, 0.38);
            --gline: rgba(20, 184, 166, 0.85);
            --ink: #0f172a;
            background:
                linear-gradient(145deg, var(--g1) 0%, var(--g2) 72%, rgba(255,255,255,0.12) 100%) !important;
            border: 1px solid var(--gline) !important;
            border-radius: 16px !important;
            box-shadow: 0 8px 26px rgba(15, 23, 42, 0.12) !important;
            color: var(--ink) !important;
            padding: 1.25rem 1.35rem !important;
            backdrop-filter: blur(14px) saturate(1.45) !important;
            -webkit-backdrop-filter: blur(14px) saturate(1.45) !important;
            transition: filter .18s ease, box-shadow .18s ease, border-color .18s ease;
        }
        body.theme-glass .sas-box.tone-blue {
            --g1: rgba(56, 189, 248, 0.72); --g2: rgba(2, 132, 199, 0.42); --gline: rgba(14, 165, 233, 0.9);
        }
        body.theme-glass .sas-box.tone-green {
            --g1: rgba(74, 222, 128, 0.7); --g2: rgba(22, 163, 74, 0.4); --gline: rgba(34, 197, 94, 0.9);
        }
        body.theme-glass .sas-box.tone-red {
            --g1: rgba(251, 113, 133, 0.7); --g2: rgba(225, 29, 72, 0.4); --gline: rgba(244, 63, 94, 0.9);
        }
        body.theme-glass .sas-box.tone-yellow {
            --g1: rgba(250, 204, 21, 0.72); --g2: rgba(217, 119, 6, 0.4); --gline: rgba(245, 158, 11, 0.92);
        }
        body.theme-glass .sas-box.tone-teal {
            --g1: rgba(45, 212, 191, 0.7); --g2: rgba(13, 148, 136, 0.4); --gline: rgba(20, 184, 166, 0.9);
        }
        body.theme-glass .sas-box.tone-navy {
            --g1: rgba(148, 163, 184, 0.62); --g2: rgba(51, 65, 85, 0.42); --gline: rgba(100, 116, 139, 0.85);
        }
        body.theme-glass .sas-box.tone-lime {
            --g1: rgba(190, 242, 100, 0.72); --g2: rgba(101, 163, 13, 0.4); --gline: rgba(132, 204, 22, 0.92);
        }
        body.theme-glass .sas-box.tone-purple {
            --g1: rgba(251, 146, 60, 0.72); --g2: rgba(234, 88, 12, 0.4); --gline: rgba(249, 115, 22, 0.9);
        }
        body.theme-glass .sas-box.tone-aqua {
            --g1: rgba(34, 211, 238, 0.72); --g2: rgba(8, 145, 178, 0.4); --gline: rgba(6, 182, 212, 0.92);
        }
        body.theme-glass .sas-box.tone-maroon {
            --g1: rgba(251, 113, 133, 0.7); --g2: rgba(190, 18, 60, 0.42); --gline: rgba(225, 29, 72, 0.9);
        }
        body.theme-glass .sas-box:hover {
            transform: none !important;
            filter: saturate(1.12) brightness(1.04);
            border-color: var(--gline) !important;
            box-shadow: 0 12px 32px rgba(15, 23, 42, 0.16) !important;
            background:
                linear-gradient(145deg, var(--g1) 0%, var(--g2) 72%, rgba(255,255,255,0.16) 100%) !important;
        }
        body.theme-glass .sas-box::before {
            background: var(--gline) !important;
            box-shadow: 0 0 10px var(--gline);
            width: 4px;
            opacity: 1;
        }
        body.theme-glass .sas-box::after { display: none !important; }
        body.theme-glass .sas-box-title,
        body.theme-glass .sas-box-sub {
            color: rgba(15, 23, 42, 0.88) !important;
            font-weight: 800;
            text-shadow: 0 1px 0 rgba(255,255,255,0.35);
        }
        body.theme-glass .sas-box-val {
            color: #0f172a !important;
            font-weight: 900;
            text-shadow: 0 1px 0 rgba(255,255,255,0.35);
        }
        body.theme-glass .sas-box-ico {
            opacity: 1 !important;
            color: #0f172a !important;
            background: rgba(15, 23, 42, 0.1) !important;
            width: 36px;
            height: 36px;
            border-radius: 12px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        body.theme-glass .sas-box-ico .sas-ico-svg { width: 22px; height: 22px; }

        /* كل الجداول: شفافة + نص غامق — بدون صفوف بيضاء صلبة */
        body.theme-glass table,
        body.theme-glass .data-table,
        body.theme-glass table.data-table,
        body.theme-glass table.table-compact,
        body.theme-glass .log-table,
        body.theme-glass #subsTable {
            background: transparent !important;
            color: var(--glass-ink) !important;
        }
        body.theme-glass table th,
        body.theme-glass table td,
        body.theme-glass .data-table th,
        body.theme-glass .data-table td,
        body.theme-glass table.table-compact th,
        body.theme-glass table.table-compact td,
        body.theme-glass .log-table th,
        body.theme-glass .log-table td,
        body.theme-glass #subsTable th,
        body.theme-glass #subsTable td,
        body.theme-glass .sas-radius-page #subsTable tbody tr:nth-child(even) td,
        body.theme-glass .sas-radius-page #subsTable tbody tr:hover td {
            border-color: rgba(15, 23, 42, 0.1) !important;
            color: var(--glass-ink) !important;
            background: transparent !important;
        }
        body.theme-glass table th,
        body.theme-glass .data-table th,
        body.theme-glass table.table-compact th,
        body.theme-glass .log-table th,
        body.theme-glass #subsTable th {
            background: rgba(15, 23, 42, 0.06) !important;
            color: #1e293b !important;
        }
        body.theme-glass table tbody tr:hover td,
        body.theme-glass .data-table tbody tr:hover td,
        body.theme-glass #subsTable tbody tr:hover td,
        body.theme-glass .sas-radius-page #subsTable tbody tr:hover td {
            background: rgba(14, 165, 233, 0.1) !important;
            color: var(--glass-ink) !important;
        }
        /* تحديد مشترك: تمييز خفيف بدون طمس البيانات */
        body.theme-glass #subsTable tbody tr.sas-row-ctx {
            outline: 2px solid rgba(37, 99, 235, 0.7) !important;
            outline-offset: -2px;
        }
        body.theme-glass #subsTable tbody tr.sas-row-ctx td,
        body.theme-glass .sas-radius-page #subsTable tbody tr.sas-row-ctx td,
        body.theme-glass .sas-radius-page #subsTable tbody tr.row-status-expired.sas-row-ctx td,
        body.theme-glass .sas-radius-page #subsTable tbody tr.row-status-left.sas-row-ctx td,
        body.theme-glass .sas-radius-page #subsTable tbody tr.row-status-active.sas-row-ctx td,
        body.theme-glass .sas-radius-page #subsTable tbody tr.row-status-expired.sas-row-ctx:hover td,
        body.theme-glass .sas-radius-page #subsTable tbody tr.row-status-left.sas-row-ctx:hover td {
            background: rgba(59, 130, 246, 0.18) !important;
            color: #0f172a !important;
        }
        body.theme-glass #subsTable tbody tr.sas-row-ctx td *,
        body.theme-glass #subsTable tbody tr.sas-row-ctx a {
            color: inherit !important;
        }
        body.theme-glass .sas-radius-page #subsTable tbody tr.row-status-expired td {
            background: rgba(250, 204, 21, 0.14) !important;
        }
        body.theme-glass .sas-radius-page #subsTable tbody tr.row-status-left td {
            background: rgba(248, 113, 113, 0.14) !important;
        }
        body.theme-glass .btn,
        body.theme-glass .ops-top-btn,
        body.theme-glass .tool-ico,
        body.theme-glass .ping-mode-btn,
        body.theme-glass .cards-page .btn,
        body.theme-glass .cards-page .chip-copy {
            background: rgba(248, 250, 252, 0.45) !important;
            border: 1px solid rgba(15, 23, 42, 0.12) !important;
            color: var(--glass-ink) !important;
            box-shadow: none !important;
            border-radius: 12px !important;
        }
        body.theme-glass .btn:hover,
        body.theme-glass .ops-top-btn:hover,
        body.theme-glass .tool-ico:hover {
            background: rgba(248, 250, 252, 0.65) !important;
        }
        body.theme-glass .btn.ghost,
        body.theme-glass .btn.outline {
            background: transparent !important;
            border-color: rgba(15, 23, 42, 0.18) !important;
            color: var(--glass-ink) !important;
        }
        body.theme-glass .tabs a.on,
        body.theme-glass .ping-mode-btn.is-on {
            background: rgba(14, 165, 233, 0.2) !important;
            border-color: rgba(14, 165, 233, 0.45) !important;
            color: #0c4a6e !important;
        }
        body.theme-glass input,
        body.theme-glass select,
        body.theme-glass textarea {
            background: rgba(248, 250, 252, 0.5) !important;
            border-color: rgba(15, 23, 42, 0.14) !important;
            color: var(--glass-ink) !important;
        }
        body.theme-glass input::placeholder,
        body.theme-glass textarea::placeholder { color: #64748b; }
        body.theme-glass .alert {
            background: rgba(248, 250, 252, 0.55) !important;
            border: 1px solid rgba(15, 23, 42, 0.12) !important;
            color: var(--glass-ink) !important;
        }
        body.theme-glass a.sas-link,
        body.theme-glass .sas-user-copywrap a { color: #0369a1 !important; }
        body.theme-glass .footer {
            background: transparent;
            color: rgba(248, 250, 252, 0.75);
            border: 0;
            text-shadow: 0 1px 2px rgba(0,0,0,0.35);
        }

        /* ثيم كلاسيك */
        body.theme-classic .sidebar {
          background: #12181f !important;
          backdrop-filter: none;
          -webkit-backdrop-filter: none;
          border-inline-end: 1px solid rgba(255,255,255,0.06);
        }
        body.theme-classic.app-bg-image {
          background-color: <?php echo e($bgColor); ?> !important;
          background-image: url("<?php echo e($bgUrl !== '' ? $bgUrl : $glassBgSrc); ?>") !important;
          background-size: cover !important;
          background-position: center center !important;
          background-repeat: no-repeat !important;
          background-attachment: scroll !important;
        }
        body.theme-classic.app-bg-image .bg-bubbles { display: none; }
        body.theme-classic.app-bg-image .app,
        body.theme-classic.app-bg-image .main { background: transparent; }
        body.theme-classic.app-bg-image .panel,
        body.theme-classic.app-bg-image .sas-table-card,
        body.theme-classic.app-bg-image .glass-panel,
        body.theme-classic.app-bg-image .main-top {
          background: rgba(255,255,255,0.78) !important;
          backdrop-filter: blur(12px) saturate(1.15);
          -webkit-backdrop-filter: blur(12px) saturate(1.15);
          border-color: rgba(255,255,255,0.45) !important;
          color: #1c2430;
        }
        body.theme-classic.app-bg-color {
          background: <?php echo e($bgColor); ?> !important;
        }
        .sidebar-head {
          padding: 18px 14px 12px;
          border-bottom: 1px solid rgba(255,255,255,0.06);
          justify-content: center;
        }
        .sidebar-head .brand {
          width: 100%;
          text-align: center;
          font-size: 15px;
          font-weight: 800;
          letter-spacing: 0.02em;
          color: #f8fafc;
        }
        .side-links {
          padding: 10px 10px 16px;
          gap: 4px;
        }
        .side-links a {
          display: flex;
          align-items: center;
          justify-content: flex-start;
          gap: 10px;
          text-align: start;
          min-height: 42px;
          padding: 10px 14px;
          border-radius: 10px;
          font-size: 13.5px;
          font-weight: 700;
          color: rgba(248,250,252,0.72);
          border: 1px solid transparent;
        }
        /* عربي: من اليمين | إنكليزي: من اليسار */
        body.rtl .side-links a,
        body:not(.ltr) .side-links a {
          justify-content: flex-start;
          text-align: right;
        }
        body.ltr .side-links a {
          justify-content: flex-start;
          text-align: left;
        }
        .side-links a .nav-ico {
          display: inline-flex !important;
          align-items: center;
          justify-content: center;
          flex: 0 0 auto;
          width: 22px;
          height: 22px;
          color: rgba(148, 163, 184, 0.95);
        }
        .side-links a .nav-ico svg {
          display: block;
          width: 18px;
          height: 18px;
        }
        .side-links a:hover {
          background: rgba(255,255,255,0.06);
          color: #fff;
        }
        .side-links a:hover .nav-ico { color: #e2e8f0; }
        .side-links a.active {
          background: rgba(56, 189, 248, 0.14);
          color: #e0f2fe;
          border-color: rgba(56, 189, 248, 0.22);
          box-shadow: none;
        }
        .side-links a.active .nav-ico { color: #7dd3fc; }
        .side-links .nav-user { display: none !important; }
        .side-drop { display: block; }
        .side-drop summary {
          list-style: none;
          cursor: pointer;
          display: flex;
          align-items: center;
          gap: 10px;
          min-height: 42px;
          padding: 10px 14px;
          border-radius: 10px;
          font-size: 13.5px;
          font-weight: 700;
          color: rgba(248,250,252,0.72);
        }
        .side-drop > summary:has(> a.side-drop-go) {
          padding: 0;
          gap: 0;
        }
        .side-links a.side-drop-go {
          display: flex;
          align-items: center;
          justify-content: flex-start;
          gap: 10px;
          width: 100%;
          min-height: 42px;
          margin: 0;
          padding: 10px 14px;
          border: 1px solid transparent;
          border-radius: 10px;
          background: transparent;
          box-shadow: none;
          color: inherit;
          font-size: 13.5px;
          font-weight: 700;
          text-decoration: none;
          text-align: start;
        }
        .side-links a.side-drop-go:hover,
        .side-links a.side-drop-go.active {
          background: transparent;
          border-color: transparent;
          box-shadow: none;
          color: inherit;
        }
        .side-drop summary:hover {
          background: rgba(255,255,255,0.06);
          color: #fff;
        }
        .side-drop summary:hover .nav-ico { color: #e2e8f0; }
        .side-drop summary::-webkit-details-marker { display: none; }
        .side-drop summary .nav-caret {
          margin-inline-start: auto;
          width: 7px;
          height: 7px;
          border-right: 2px solid currentColor;
          border-bottom: 2px solid currentColor;
          transform: rotate(45deg);
          opacity: .7;
        }
        .side-drop[open] summary .nav-caret { transform: rotate(-135deg); margin-top: 4px; }
        .side-drop.is-on > summary,
        .side-drop[open] > summary { color: #fff; }
        .side-drop:not([open]) > .side-sub { display: none; }
        .side-sub { display: flex; flex-direction: column; gap: 2px; padding: 0 8px 8px; }
        .side-sub a { min-height: 36px; font-size: 13px; padding: 8px 12px; }
        body.theme-classic .side-drop summary { color: #b8c7ce; }
        body.theme-classic .side-drop.is-on > summary,
        body.theme-classic .side-drop[open] > summary { color: #fff; }
        .sidebar .lang-mini { display: none !important; }
        .main-top-end .top-user-cluster {
          display: inline-flex;
          align-items: center;
          gap: 8px;
          padding: 4px;
          border-radius: 999px;
          background: rgba(255,255,255,0.72);
          border: 1px solid rgba(15,23,42,0.08);
          box-shadow: 0 4px 14px rgba(15,23,42,0.06);
        }
        .top-lang-btn {
          width: 34px;
          height: 34px;
          border-radius: 999px;
          display: inline-flex;
          align-items: center;
          justify-content: center;
          font-weight: 800;
          font-size: 12px;
          color: #0f172a;
          text-decoration: none;
          background: #f1f5f9;
        }
        .top-profile-btn {
          display: inline-flex;
          align-items: center;
          gap: 8px;
          padding: 4px 10px 4px 4px;
          border-radius: 999px;
          text-decoration: none;
          color: #0f172a;
          font-weight: 700;
          font-size: 13px;
        }
        .top-profile-avatar {
          width: 30px;
          height: 30px;
          border-radius: 999px;
          display: inline-flex;
          align-items: center;
          justify-content: center;
          background: #e2e8f0;
          color: #334155;
        }
        .main-top-end .top-user-cluster,
        .top-admin-menu {
          overflow: visible;
        }
        .top-admin-menu { position: relative; }
        .top-admin-dropdown {
          position: absolute !important;
          top: calc(100% + 8px) !important;
          inset-inline-end: 0 !important;
          min-width: 280px;
          width: max-content;
          max-width: min(340px, 92vw);
          display: flex !important;
          flex-direction: column !important;
          align-items: stretch;
          z-index: 400;
          background: #fff;
          border: 1px solid #e2e8f0;
          border-radius: 12px;
          box-shadow: 0 12px 28px rgba(15, 23, 42, .16);
          padding: 6px;
        }
        .top-admin-dropdown[hidden] { display: none !important; }
        .top-admin-dropdown a,
        .top-admin-dropdown button {
          display: block !important;
          width: 100% !important;
          max-width: none !important;
          height: auto !important;
          min-height: 0 !important;
          white-space: normal !important;
          overflow: visible !important;
          text-overflow: clip !important;
          border: 0 !important;
          background: transparent;
          box-shadow: none;
          text-align: start;
          line-height: 1.45;
          padding: 10px 12px;
          border-radius: 8px;
          color: #0f172a;
          font-weight: 700;
          text-decoration: none;
          font-size: 14px;
        }
        .top-admin-dropdown a:hover,
        .top-admin-dropdown button:hover {
          background: #f1f5f9;
        }
        body.theme-glass .top-admin-dropdown a,
        body.theme-glass .top-admin-dropdown button {
          color: #f8fafc;
        }
        body.theme-glass .top-admin-dropdown a:hover,
        body.theme-glass .top-admin-dropdown button:hover {
          background: rgba(255,255,255,0.12);
        }
    </style>
</head>
<body class="<?php echo $isEn ? 'ltr' : 'rtl'; ?> theme-<?php echo e($uiTheme); ?><?php
    if (empty($bgOff) && $bgMode === 'image' && $bgUrl !== '') {
        echo ' app-bg-image';
    } elseif (empty($bgOff) && $bgMode === 'color') {
        echo ' app-bg-color';
    }
?>">
<?php
$setupRow = ($adminNow && isset($pdo) && function_exists('portal_setup_row')) ? portal_setup_row($pdo, (int) $adminNow['id']) : array();
$setupForce = isset($_GET['setup']) && (string) $_GET['setup'] === '1';
$setupDone = $setupRow && isset($setupRow['setup_done']) && (string) $setupRow['setup_done'] === '1';
$setupEdit = $setupForce && $setupDone;
$setupOpen = $adminNow && $setupRow && ($setupForce || !$setupDone);
if ($setupOpen):
    $setupName = isset($setupRow['display_name']) ? (string) $setupRow['display_name'] : '';
    $setupBrand = isset($setupRow['brand_name']) ? (string) $setupRow['brand_name'] : '';
    $setupPan = isset($setupRow['master_pan']) ? (string) $setupRow['master_pan'] : '';
    $setupHolder = isset($setupRow['master_holder']) ? (string) $setupRow['master_holder'] : '';
    $setupMaster = !empty($setupRow['master_on']);
?>
<div class="setup-veil" id="setupVeil">
    <form class="setup-card<?php echo $setupEdit ? ' is-edit' : ''; ?>" method="post" id="setupForm"<?php echo $setupEdit ? ' data-edit="1"' : ''; ?>>
        <input type="hidden" name="csrf" value="<?php echo e(function_exists('csrf_token') ? csrf_token() : ''); ?>">
        <input type="hidden" name="setup_wizard" value="1">
        <input type="hidden" name="setup_back" value="<?php echo e($page); ?>">
        <input type="hidden" name="setup_master" id="setupMasterFlag" value="<?php echo $setupMaster ? '1' : '0'; ?>">
        <div class="setup-top">
            <div>
                <b><?php echo e($setupEdit ? ($isEn ? 'Edit your details' : 'تعديل المعلومات') : ($isEn ? 'Set up your account' : 'تهيئة معلوماتك')); ?></b>
                <small><?php echo e($setupEdit ? ($isEn ? 'Saved details. Change them and save.' : 'المعلومات المحفوظة. عدّلها واضغط حفظ.') : ($isEn ? 'Once, so messages are ready' : 'مرة وحدة حتى القوالب تصير جاهزة')); ?></small>
            </div>
            <div class="setup-top-end">
                <div class="setup-dots" id="setupDots">
                    <i class="is-on"></i><i></i><i></i>
                </div>
                <?php if (!$setupEdit): ?>
                <button type="button" class="setup-x" id="setupClose" aria-label="<?php echo e($isEn ? 'Close' : 'إغلاق'); ?>">×</button>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($setupError !== ''): ?><p class="setup-err"><?php echo e($setupError); ?></p><?php endif; ?>
        <div class="setup-body">
        <section class="setup-step is-on" data-step="0">
            <h3><?php echo e($isEn ? 'Your name' : 'اسمك'); ?></h3>
            <p><?php echo e($isEn ? 'How should the portal greet you?' : 'شلون تحب البوابة تناديك؟'); ?></p>
            <input name="setup_name" value="<?php echo e($setupName); ?>" placeholder="<?php echo e($isEn ? 'Your name' : 'اسمك'); ?>">
        </section>
        <section class="setup-step" data-step="1">
            <h3><?php echo e($isEn ? 'Master card' : 'حساب الماستر'); ?></h3>
            <p><?php echo e($isEn ? 'Optional. Used in payment messages.' : 'اختياري. ينزل برسائل التسديد.'); ?></p>
            <label class="setup-switch setup-toggle"><input type="checkbox" id="setupMasterOn" <?php echo $setupMaster ? 'checked' : ''; ?>><i></i><span><?php echo e($isEn ? 'Use master account' : 'تفعيل حساب الماستر'); ?></span></label>
            <div id="setupMasterBox" <?php echo $setupMaster ? '' : 'hidden'; ?>>
                <label><?php echo e($isEn ? 'Account number (10 digits or more)' : 'رقم الحساب (10 أرقام أو أكثر)'); ?></label>
                <input class="ltr" name="setup_pan" id="setupPan" inputmode="numeric" maxlength="32" value="<?php echo e($setupPan); ?>" placeholder="0000000000">
                <label><?php echo e($isEn ? 'Name on the card' : 'اسم حامل البطاقة كما هو'); ?></label>
                <input name="setup_holder" id="setupHolder" value="<?php echo e($setupHolder); ?>">
            </div>
        </section>
        <section class="setup-step" data-step="2">
            <h3><?php echo e($isEn ? 'Office name' : 'اسم المكتب أو الشركة'); ?></h3>
            <p><?php echo e($isEn ? 'This name appears to subscribers in your messages.' : 'هذا الاسم يظهر للمشترك داخل الرسائل بدل ما تعدل كل قالب.'); ?></p>
            <input name="setup_brand" value="<?php echo e($setupBrand); ?>" placeholder="<?php echo e($isEn ? 'Office or company' : 'مكتب فلان أو اسم الشركة'); ?>">
            <label style="display:block;margin-top:10px"><?php echo e($isEn ? 'Business activity' : 'نشاط المكتب'); ?></label>
            <input name="setup_activity" value="<?php echo e(isset($setupRow['activity_name']) ? $setupRow['activity_name'] : ''); ?>" placeholder="<?php echo e($isEn ? 'What the office does' : 'مثلاً خدمات إنترنت'); ?>">
            <?php
            $setupCpeOn = false;
            $setupCpeUser = 'ubnt';
            $setupCpePass = '';
            $setupCpeExtra = array();
            $setupCpeUserExtra = array();
            $setupTid = $adminNow && !empty($adminNow['tenant_id']) ? (int) $adminNow['tenant_id'] : 1;
            $setupCpeFile = __DIR__ . '/cpe_check.php';
            if ($setupTid > 1 && is_file($setupCpeFile)) {
                require_once $setupCpeFile;
                if (isset($pdo) && $pdo && function_exists('cpe_watch_flag')) {
                    $setupCpeOn = cpe_watch_flag($pdo, $setupTid);
                    if (function_exists('cpe_agency_creds')) {
                        list($setupCpeUser, $setupCpePass) = cpe_agency_creds($pdo, $setupTid, isset($config) ? $config : null);
                        if ($setupCpeUser === '') {
                            $setupCpeUser = 'ubnt';
                        }
                    }
                    if (function_exists('cpe_agency_pass_extra')) {
                        $setupCpeExtra = cpe_agency_pass_extra($pdo, $setupTid);
                    }
                    if (function_exists('cpe_agency_user_extra')) {
                        $setupCpeUserExtra = cpe_agency_user_extra($pdo, $setupTid);
                    }
                }
            }
            ?>
            <?php if ($setupTid > 1): ?>
            <label class="setup-switch" style="margin-top:14px"><input type="checkbox" id="setupCpeOn" <?php echo $setupCpeOn ? 'checked' : ''; ?>><span><?php echo e($isEn ? 'Watch subscriber devices' : 'تفعيل متابعة المشتركين'); ?></span></label>
            <input type="hidden" name="setup_cpe_on" id="setupCpeFlag" value="<?php echo $setupCpeOn ? '1' : '0'; ?>">
            <div id="setupCpeBox" <?php echo $setupCpeOn ? '' : 'hidden'; ?>>
                <p><?php echo e($isEn ? 'One login for all subscriber radios. The portal checks them every hour.' : 'يوزر وباسورد موحّد لأجهزة المشتركين. البوابة تفحصهم كل ساعة.'); ?></p>
                <label><?php echo e($isEn ? 'User' : 'اليوزر'); ?></label>
                <input class="ltr" name="setup_cpe_user" id="setupCpeUser" value="<?php echo e($setupCpeUser); ?>" autocomplete="off">
                <div id="setupCpeUserExtraBox">
                    <?php
                    if (!$setupCpeUserExtra) {
                        $setupCpeUserExtra = array('');
                    }
                    foreach ($setupCpeUserExtra as $setupUserExtraOne):
                    ?>
                    <label><?php echo e($isEn ? 'Another user' : 'يوزر ثاني'); ?></label>
                    <input class="ltr" name="setup_cpe_user_extra[]" value="<?php echo e($setupUserExtraOne); ?>" autocomplete="off">
                    <?php endforeach; ?>
                </div>
                <button type="button" class="btn ghost" id="setupCpeAddUser">+</button>
                <label><?php echo e($isEn ? 'Password' : 'الباسورد'); ?></label>
                <input class="ltr" name="setup_cpe_pass" id="setupCpePass" value="<?php echo e($setupCpePass); ?>" autocomplete="off">
                <div id="setupCpeExtraBox">
                    <?php
                    if (!$setupCpeExtra) {
                        $setupCpeExtra = array('');
                    }
                    foreach ($setupCpeExtra as $setupExtraOne):
                    ?>
                    <label><?php echo e($isEn ? 'Another password' : 'باسورد ثاني'); ?></label>
                    <input class="ltr" name="setup_cpe_pass_extra[]" value="<?php echo e($setupExtraOne); ?>" autocomplete="off">
                    <?php endforeach; ?>
                </div>
                <button type="button" class="btn ghost" id="setupCpeAddPass">+</button>
            </div>
            <?php endif; ?>
        </section>
        </div>
        <?php if ($setupEdit): ?>
        <div class="setup-pass">
            <button type="button" class="btn ghost" id="setupPassBtn"><?php echo e($isEn ? 'Change password' : 'تغيير كلمة المرور'); ?></button>
            <div id="setupPassBox" hidden>
                <label><?php echo e($isEn ? 'New password' : 'كلمة المرور الجديدة'); ?></label>
                <input type="password" name="setup_pass" id="setupPass" autocomplete="new-password" minlength="4">
                <label><?php echo e($isEn ? 'Confirm password' : 'تأكيد كلمة المرور'); ?></label>
                <input type="password" name="setup_pass2" id="setupPass2" autocomplete="new-password" minlength="4">
            </div>
        </div>
        <?php endif; ?>
        <div class="setup-nav">
            <?php if ($setupEdit): ?>
            <a class="btn ghost" href="<?php echo e($page); ?>"><?php echo e($isEn ? 'Close' : 'إغلاق'); ?></a>
            <?php else: ?>
            <button type="button" class="btn ghost" id="setupPrev" hidden><?php echo e($isEn ? 'Back' : 'رجوع'); ?></button>
            <button type="submit" class="btn ghost" name="setup_skip" value="1"><?php echo e($isEn ? 'Customize later' : 'تخصيص فيما بعد'); ?></button>
            <?php endif; ?>
            <button type="button" class="btn" id="setupNext"><?php echo e($setupEdit ? ($isEn ? 'Save changes' : 'حفظ التعديل') : ($isEn ? 'Next' : 'التالي')); ?></button>
        </div>
    </form>
</div>
<style>
.setup-veil{position:fixed;inset:0;z-index:100080;background:rgba(15,23,42,.45);display:flex;align-items:flex-start;justify-content:center;overflow:auto;padding:18px 12px 28px}
.setup-veil[hidden]{display:none !important}
.setup-card{width:min(480px,100%);margin:auto;background:#fff;border-radius:22px;padding:22px 20px 16px;box-shadow:0 24px 60px rgba(15,23,42,.2);display:flex;flex-direction:column;gap:12px;box-sizing:border-box}
.setup-card.is-edit{width:min(1140px,calc(100vw - 24px))}
.setup-card.is-edit .setup-body{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;align-items:start}
.setup-card.is-edit .setup-step{display:flex;flex-direction:column;gap:8px;margin:0;padding:14px;border:1px solid #e2e8f0;border-radius:16px;background:#f8fafc;min-width:0}
.setup-pass{display:flex;flex-direction:column;gap:8px}
.setup-pass #setupPassBox{display:grid;grid-template-columns:1fr 1fr;gap:8px 12px}
.setup-pass #setupPassBox[hidden]{display:none}
.setup-step input,.setup-pass input{box-sizing:border-box}
@media (max-width:900px){
  .setup-card.is-edit .setup-body{grid-template-columns:1fr 1fr}
}
@media (max-width:680px){
  .setup-veil{padding:10px 8px 18px}
  .setup-card,.setup-card.is-edit{width:100%;border-radius:16px;padding:14px 12px}
  .setup-card.is-edit .setup-body,.setup-pass #setupPassBox{grid-template-columns:1fr}
}
.setup-top{display:flex;justify-content:space-between;align-items:center;gap:12px}
.setup-top b{display:block;font-size:18px}
.setup-top small{color:#64748b;font-weight:700}
.setup-top-end{display:flex;align-items:center;gap:10px}
.setup-x{border:0;background:#f1f5f9;color:#0f172a;width:34px;height:34px;border-radius:50%;font-size:22px;line-height:1;cursor:pointer;font-weight:700}
.setup-x:hover{background:#e2e8f0}
.setup-dots{display:flex;gap:8px}
.setup-dots i{width:12px;height:12px;border-radius:50%;background:#e2e8f0;display:block;transition:transform .25s,background .25s}
.setup-dots i.is-on{background:#16a34a;transform:scale(1.25)}
.setup-dots i.is-done{background:#86efac}
.setup-step{display:none;animation:setupIn .28s ease}
.setup-step.is-on{display:block}
.setup-card.is-edit .setup-step{display:block;margin-bottom:8px}
.setup-card.is-edit .setup-dots{display:none}
.setup-step h3{margin:0 0 4px}
.setup-step p{margin:0 0 10px;color:#64748b;font-weight:700;font-size:13px}
.setup-step input{width:100%;min-height:44px;border:1px solid #e2e8f0;border-radius:12px;padding:0 12px;font:inherit;font-weight:700}
.setup-switch{display:flex;align-items:center;gap:8px;font-weight:800;margin-bottom:8px}
.setup-toggle{cursor:pointer}
.setup-toggle input{position:absolute;opacity:0;width:1px;height:1px}
.setup-toggle i{width:42px;height:24px;border-radius:999px;background:#cbd5e1;display:inline-block;position:relative;flex:0 0 auto}
.setup-toggle i::after{content:"";position:absolute;top:3px;right:3px;width:18px;height:18px;border-radius:50%;background:#fff;transition:right .15s}
.setup-toggle input:checked + i{background:#16a34a}
.setup-toggle input:checked + i::after{right:21px}
.setup-nav{display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap}
.setup-err{margin:0;color:#be123c;font-weight:800}
@keyframes setupIn{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:none}}
</style>
<?php endif; ?>
<?php
$infoMissing = array();
$infoRemindOff = $setupRow && !empty($setupRow['info_remind_off']);
$onDash = ($page === 'index.php' || $active === 'dashboard');
if ($onDash && $adminNow && $setupRow && !$setupOpen && !$infoRemindOff) {
    $infoBrand = isset($setupRow['brand_name']) ? trim((string) $setupRow['brand_name']) : '';
    $infoAct = isset($setupRow['activity_name']) ? trim((string) $setupRow['activity_name']) : '';
    $infoPan = preg_replace('/\D+/', '', isset($setupRow['master_pan']) ? (string) $setupRow['master_pan'] : '');
    $infoHolder = isset($setupRow['master_holder']) ? trim((string) $setupRow['master_holder']) : '';
    if (!empty($setupRow['master_on']) && ($infoPan === '' || $infoHolder === '')) {
        $infoMissing[] = $isEn ? 'Master card' : 'معلومات الماستر';
    }
    if ($infoAct === '') {
        $infoMissing[] = $isEn ? 'Activity' : 'معلومات النشاط';
    }
    if ($infoBrand === '') {
        $infoMissing[] = $isEn ? 'Company name' : 'اسم الشركة';
    }
}
if ($infoMissing):
?>
<style>
.setup-veil{position:fixed;inset:0;z-index:100080;background:rgba(15,23,42,.55);display:flex;align-items:center;justify-content:center;padding:16px}
.setup-card{width:min(460px,100%);background:#fff;border-radius:22px;padding:22px 20px 16px;box-shadow:0 24px 60px rgba(15,23,42,.28);display:flex;flex-direction:column;gap:12px}
.setup-switch{display:flex;align-items:center;gap:8px;font-weight:800;margin-bottom:8px}
.setup-nav{display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap}
</style>
<div class="setup-veil" id="infoRemindVeil" role="dialog" aria-modal="true">
    <form class="setup-card" method="post" id="infoRemindForm">
        <input type="hidden" name="csrf" value="<?php echo e(function_exists('csrf_token') ? csrf_token() : ''); ?>">
        <input type="hidden" name="info_remind_skip" value="1">
        <input type="hidden" name="info_remind_back" value="index.php">
        <b style="font-size:18px"><?php echo e($isEn ? 'Complete your details' : 'تذكير: كمّل معلوماتك'); ?></b>
        <p class="meta" style="margin:0"><?php echo e($isEn ? 'Fill in your personal details so you can use every feature of the system.' : 'قم بملئ معلوماتك الشخصية لكي تتمكن من استخدام كل مميزات النظام'); ?></p>
        <ul style="margin:0;padding-inline-start:18px;font-weight:800">
            <?php foreach ($infoMissing as $miss): ?><li><?php echo e($miss); ?></li><?php endforeach; ?>
        </ul>
        <label class="setup-switch"><input type="checkbox" name="info_remind_off" value="1"><span><?php echo e($isEn ? 'Don\'t remind me again' : 'عدم التذكير مرة أخرى'); ?></span></label>
        <div class="setup-nav">
            <button class="btn ghost" type="button" id="infoRemindClose"><?php echo e($isEn ? 'Close' : 'إغلاق'); ?></button>
            <a class="btn" href="profile.php?setup=1"><?php echo e($isEn ? 'Fill in' : 'ملء المعلومات'); ?></a>
        </div>
    </form>
</div>
<script>
(function () {
  var veil = document.getElementById('infoRemindVeil');
  var btn = document.getElementById('infoRemindClose');
  var form = document.getElementById('infoRemindForm');
  if (!veil) return;
  try { document.body.appendChild(veil); } catch (e) {}
  document.body.style.overflow = 'hidden';
  function closeRemind() {
    var box = form ? form.querySelector('input[name="info_remind_off"]') : null;
    if (box && box.checked && form) { form.submit(); return; }
    veil.style.display = 'none';
    document.body.style.overflow = '';
  }
  if (btn) btn.addEventListener('click', closeRemind);
  veil.addEventListener('click', function (e) {
    if (e.target === veil) closeRemind();
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && veil.style.display !== 'none') closeRemind();
  });
})();
</script>
<?php endif; ?>
<?php if ($setupOpen): ?>
<script>
(function () {
  var form = document.getElementById('setupForm');
  if (!form) return;
  var editing = form.getAttribute('data-edit') === '1';
  var steps = form.querySelectorAll('.setup-step');
  var dots = document.querySelectorAll('#setupDots i');
  var prev = document.getElementById('setupPrev');
  var next = document.getElementById('setupNext');
  var i = 0;
  var master = document.getElementById('setupMasterOn');
  var box = document.getElementById('setupMasterBox');
  var flag = document.getElementById('setupMasterFlag');
  function paint() {
    for (var s = 0; s < steps.length; s++) steps[s].className = 'setup-step' + (s === i ? ' is-on' : '');
    for (var d = 0; d < dots.length; d++) dots[d].className = d < i ? 'is-done' : (d === i ? 'is-on' : '');
    if (prev) prev.hidden = i === 0;
    if (next) next.textContent = i === steps.length - 1 ? '<?php echo $isEn ? 'Save' : 'حفظ'; ?>' : '<?php echo $isEn ? 'Next' : 'التالي'; ?>';
  }
  function syncMaster() {
    var on = master && master.checked;
    if (box) box.hidden = !on;
    if (flag) flag.value = on ? '1' : '0';
  }
  if (master) master.addEventListener('change', syncMaster);
  syncMaster();
  var cpeAddUser = document.getElementById('setupCpeAddUser');
  var cpeUserExtraBox = document.getElementById('setupCpeUserExtraBox');
  if (cpeAddUser && cpeUserExtraBox) {
    cpeAddUser.addEventListener('click', function () {
      var lab = document.createElement('label');
      lab.textContent = <?php echo json_encode($isEn ? 'Another user' : 'يوزر ثاني'); ?>;
      var inp = document.createElement('input');
      inp.className = 'ltr';
      inp.name = 'setup_cpe_user_extra[]';
      inp.autocomplete = 'off';
      cpeUserExtraBox.appendChild(lab);
      cpeUserExtraBox.appendChild(inp);
      inp.focus();
    });
  }
  var cpeAdd = document.getElementById('setupCpeAddPass');
  var cpeExtraBox = document.getElementById('setupCpeExtraBox');
  if (cpeAdd && cpeExtraBox) {
    cpeAdd.addEventListener('click', function () {
      var lab = document.createElement('label');
      lab.textContent = <?php echo json_encode($isEn ? 'Another password' : 'باسورد ثاني'); ?>;
      var inp = document.createElement('input');
      inp.className = 'ltr';
      inp.name = 'setup_cpe_pass_extra[]';
      inp.autocomplete = 'off';
      cpeExtraBox.appendChild(lab);
      cpeExtraBox.appendChild(inp);
      inp.focus();
    });
  }
  var cpeOn = document.getElementById('setupCpeOn');
  var cpeBox = document.getElementById('setupCpeBox');
  var cpeFlag = document.getElementById('setupCpeFlag');
  function syncCpe() {
    var on = cpeOn && cpeOn.checked;
    if (cpeBox) cpeBox.hidden = !on;
    if (cpeFlag) cpeFlag.value = on ? '1' : '0';
  }
  if (cpeOn) {
    cpeOn.addEventListener('change', function () {
      var on = !!cpeOn.checked;
      syncCpe();
      var form = cpeOn.form;
      var fd = new FormData();
      var csrfInp = form ? form.querySelector('input[name="csrf"]') : null;
      fd.set('csrf', csrfInp ? csrfInp.value : '');
      fd.set('action', 'tower_watch');
      fd.set('on', on ? '1' : '0');
      fd.set('ajax', '1');
      fetch('profile.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j || !j.ok) {
            cpeOn.checked = !on;
            syncCpe();
          }
        })
        .catch(function () {
          cpeOn.checked = !on;
          syncCpe();
        });
    });
  }
  syncCpe();
  var passBtn = document.getElementById('setupPassBtn');
  var passBox = document.getElementById('setupPassBox');
  if (passBtn && passBox) {
    passBtn.addEventListener('click', function () {
      passBox.hidden = !passBox.hidden;
      if (passBox.hidden) {
        var cleared = passBox.querySelectorAll('input');
        for (var c = 0; c < cleared.length; c++) cleared[c].value = '';
      } else {
        var first = passBox.querySelector('input');
        if (first) first.focus();
      }
    });
  }
  function passOk() {
    if (!passBox || passBox.hidden) return true;
    var a = document.getElementById('setupPass');
    var b = document.getElementById('setupPass2');
    var av = a ? String(a.value || '') : '';
    var bv = b ? String(b.value || '') : '';
    if (!av && !bv) return true;
    if (av.length < 4 || av !== bv) {
      if (a) a.focus();
      return false;
    }
    return true;
  }
  function cpeOk() {
    if (!cpeOn || !cpeOn.checked) return true;
    var u = document.getElementById('setupCpeUser');
    var p = document.getElementById('setupCpePass');
    if (!p || !String(p.value || '').replace(/\s/g, '')) {
      if (p) p.focus();
      return false;
    }
    if (u && !String(u.value || '').replace(/\s/g, '')) u.value = 'ubnt';
    return true;
  }
  function masterOk() {
    if (!master || !master.checked) return true;
    var pan = document.getElementById('setupPan');
    var holder = document.getElementById('setupHolder');
    var digits = pan ? String(pan.value || '').replace(/\D/g, '') : '';
    if (pan) pan.value = digits;
    if (digits.length < 10 || !holder || !String(holder.value || '').replace(/\s/g, '')) {
      if (pan) pan.focus();
      return false;
    }
    return true;
  }
  if (editing) {
    if (next) next.addEventListener('click', function () {
      if (!masterOk() || !cpeOk() || !passOk()) return;
      form.submit();
    });
    return;
  }
  if (next) next.addEventListener('click', function () {
    if (i === 1 && !masterOk()) return;
    if (i < steps.length - 1) { i++; paint(); return; }
    if (!cpeOk() || !passOk()) return;
    form.submit();
  });
  if (prev) prev.addEventListener('click', function () { if (i > 0) { i--; paint(); } });
  var closeBtn = document.getElementById('setupClose');
  var veil = document.getElementById('setupVeil');
  function closeSetup() {
    if (veil) veil.hidden = true;
    if (veil) veil.style.display = 'none';
    document.body.style.overflow = '';
  }
  if (closeBtn) closeBtn.addEventListener('click', closeSetup);
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && veil && veil.style.display !== 'none') closeSetup();
  });
  paint();
})();
</script>
<?php endif; ?>
<?php if ($uiTheme === 'glass' && $glassBgSrc !== ''): ?>
<div class="ui-glass-photo" style="background-image:url('<?php echo e($glassBgSrc); ?>')" aria-hidden="true"></div>
<?php endif; ?>
<div class="bg-bubbles" aria-hidden="true">
    <span></span><span></span><span></span><span></span><span></span>
</div>
<div class="app" id="app">
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-head">
            <div class="brand"><?php echo e($name); ?></div>
            <button class="sidebar-close" type="button" id="sidebarClose" aria-label="<?php echo e(t('menu')); ?>">×</button>
        </div>
        <nav class="side-links">
            <?php
            $isPlatformAdmin = function_exists('is_super_admin_user') && is_super_admin_user();
            $navTidEarly = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
            ?>
            <?php if ($isPlatformAdmin): ?>
            <?php /* —— قائمة أدمن المنصة فقط —— */ ?>
            <a class="<?php echo $active === 'dashboard' ? 'active' : ''; ?>" href="index.php"><?php echo nav_side_ico('dashboard'); ?><?php echo e(t('dashboard')); ?></a>
            <a class="<?php echo $active === 'companies' ? 'active' : ''; ?>" href="companies.php"><?php echo nav_side_ico('companies'); ?><?php echo e($isEn ? 'Companies' : 'الشركات'); ?></a>
            <a class="<?php echo $active === 'saas_agents' ? 'active' : ''; ?>" href="saas_agents.php"><?php echo nav_side_ico('agents'); ?><?php echo e($isEn ? 'Agents' : 'وكلاء'); ?></a>
            <?php
            $msgNavModePlat = isset($_GET['mode']) ? (string) $_GET['mode'] : 'log';
            $msgHerePlat = ($active === 'messages');
            ?>
            <details class="side-drop<?php echo $msgHerePlat ? ' is-on' : ''; ?>"<?php echo $msgHerePlat ? ' open' : ''; ?>>
                <summary><a class="side-drop-go" href="messages.php"><?php echo nav_side_ico('messages'); ?><span><?php echo e(t('messages')); ?></span><i class="nav-caret" aria-hidden="true"></i></a></summary>
                <div class="side-sub">
                    <a class="<?php echo ($msgHerePlat && ($msgNavModePlat === '' || $msgNavModePlat === 'log')) ? 'active' : ''; ?>" href="messages.php"><?php echo nav_side_ico('messages'); ?><?php echo e($isEn ? 'Log' : 'السجل'); ?></a>
                    <a class="<?php echo ($msgHerePlat && $msgNavModePlat === 'templates') ? 'active' : ''; ?>" href="messages.php?mode=templates"><?php echo nav_side_ico('messages'); ?><?php echo e($isEn ? 'Templates' : 'القوالب'); ?></a>
                </div>
            </details>
            <a class="<?php echo $active === 'saas_plans' ? 'active' : ''; ?>" href="saas_plans.php"><?php echo nav_side_ico('plans'); ?><?php echo e($isEn ? 'Packages' : 'الباقات'); ?></a>
            <a class="<?php echo $active === 'backup' ? 'active' : ''; ?>" href="backup.php"><?php echo nav_side_ico('import_export'); ?><?php echo e($isEn ? 'Backup' : 'نسخة احتياطية'); ?></a>
            <?php if ($can('subscribers')): ?>
            <a class="<?php echo $active === 'import_export' ? 'active' : ''; ?>" href="import_export.php"><?php echo nav_side_ico('import_export'); ?><?php echo e($isEn ? 'Import & Export' : 'استيراد وتصدير'); ?></a>
            <?php endif; ?>
            <?php if ($can('logs')): ?>
            <a class="<?php echo $active === 'system_activity' ? 'active' : ''; ?>" href="logs.php?scope=system" data-nav="system_activity"><?php echo nav_side_ico('activity'); ?><?php echo e($isEn ? 'System activity' : 'حركات النظام'); ?></a>
            <a class="<?php echo $active === 'logs' ? 'active' : ''; ?>" href="logs.php?scope=audit" data-nav="logs"><?php echo nav_side_ico('logs'); ?><?php echo e($isEn ? 'Log' : 'اللوك'); ?></a>
            <?php endif; ?>
            <?php if ($can('settings') || $can('users') || $can('plans') || $can('backup')): ?>
            <a class="<?php echo $settingsActive && $active !== 'schedule' ? 'active' : ''; ?>" href="settings.php"><?php echo nav_side_ico('settings'); ?><?php echo e(t('settings')); ?></a>
            <?php endif; ?>
            <a class="<?php echo $active === 'company' ? 'active' : ''; ?>" href="company.php"><?php echo nav_side_ico('company'); ?><?php echo e($isEn ? 'About company' : 'عن الشركة'); ?></a>
            <a href="logout.php"><?php echo nav_side_ico('logout'); ?><?php echo e(t('logout')); ?></a>
            <?php else: ?>
            <?php
            $navFtth = nav_tenant_is_ftth(isset($pdo) ? $pdo : null, isset($config) ? $config : null);
            ?>
            <?php if ($navFtth): ?>
            <?php
            $navSettingsHref = 'settings.php?tab=general';
            $showCards = $can('cards') && !(isset($pdo) && function_exists('account_viewer_is_leaf_child') && account_viewer_is_leaf_child($pdo));
            $showPlans = $can('plans') || (function_exists('is_agent_user') && is_agent_user());
            $showAccountant = $can('agents') || (function_exists('is_agent_user') && is_agent_user()) || (function_exists('is_group_manager_user') && is_group_manager_user());
            $showReports = $can('reports');
            $showInvoices = $navTidEarly > 1;
            $showAccounts = $showCards || $showPlans || $showAccountant || $showReports || $showInvoices;
            $showSettings = $can('settings') || $can('users') || $can('plans') || $can('backup');
            $showImport = $can('subscribers');
            $showSettingsDrop = $showSettings || $showImport;
            $showBilling = $navTidEarly > 1;
            $showMsgNavFtth = $can('messages')
                && (!function_exists('whatsapp_notifications_enabled') || !isset($pdo) || whatsapp_notifications_enabled($pdo));
            $msgOpenFtth = ($active === 'messages');
            $accountsOpen = in_array($active, array('cards', 'plans', 'agent_prices', 'accountants', 'reports', 'invoices'), true);
            $settingsOpen = ($settingsActive && $active !== 'schedule') || $active === 'import_export';
            $companyOpen = in_array($active, array('company', 'billing'), true);
            ?>
            <?php if ($can('dashboard')): ?>
            <a class="<?php echo $active === 'dashboard' ? 'active' : ''; ?>" href="index.php"><?php echo nav_side_ico('dashboard'); ?><?php echo e(t('dashboard')); ?></a>
            <?php endif; ?>
            <?php if ($can('subscribers')): ?>
            <a class="<?php echo $active === 'sas' ? 'active' : ''; ?>" href="sas.php"><?php echo nav_side_ico('subscribers'); ?><?php echo e(t('sas')); ?></a>
            <?php endif; ?>
            <?php if ($can('subscribers') || $can('dashboard')): ?>
            <a class="<?php echo $active === 'cabinets' ? 'active' : ''; ?>" href="cabinets.php"><?php echo nav_side_ico('cabinets'); ?><?php echo e($isEn ? 'Cabinets' : 'الكابينات'); ?></a>
            <?php endif; ?>
            <?php if ($can('subscriptions')): ?>
            <a class="<?php echo $active === 'subscriptions' ? 'active' : ''; ?>" href="subscriptions.php"><?php echo nav_side_ico('movements'); ?><?php echo e(t('movements')); ?></a>
            <?php endif; ?>
            <?php if ($showMsgNavFtth): ?>
            <details class="side-drop<?php echo $msgOpenFtth ? ' is-on' : ''; ?>"<?php echo $msgOpenFtth ? ' open' : ''; ?>>
                <summary><a class="side-drop-go" href="messages.php"><?php echo nav_side_ico('messages'); ?><span><?php echo e(t('messages')); ?></span><i class="nav-caret" aria-hidden="true"></i></a></summary>
                <div class="side-sub">
                    <?php
                    $msgNavMode = isset($_GET['mode']) ? (string) $_GET['mode'] : 'log';
                    if ($msgNavMode === 'send' || in_array($msgNavMode, array('debt', 'days'), true)) {
                        $msgNavMode = 'filter';
                    }
                    $msgHere = ($active === 'messages');
                    ?>
                    <a class="<?php echo ($msgHere && ($msgNavMode === '' || $msgNavMode === 'log')) ? 'active' : ''; ?>" href="messages.php"><?php echo nav_side_ico('messages'); ?><?php echo e($isEn ? 'Log' : 'السجل'); ?></a>
                    <a class="<?php echo ($msgHere && $msgNavMode === 'filter') ? 'active' : ''; ?>" href="messages.php?mode=filter"><?php echo nav_side_ico('messages'); ?><?php echo e($isEn ? 'Filter' : 'فلترة'); ?></a>
                    <a class="<?php echo ($msgHere && $msgNavMode === 'templates') ? 'active' : ''; ?>" href="messages.php?mode=templates"><?php echo nav_side_ico('messages'); ?><?php echo e($isEn ? 'Templates' : 'القوالب'); ?></a>
                    <?php if ($can('settings')): ?>
                    <a class="<?php echo ($msgHere && $msgNavMode === 'schedule') ? 'active' : ''; ?>" href="messages.php?mode=schedule"><?php echo nav_side_ico('messages'); ?><?php echo e($isEn ? 'Schedule' : 'الجدول الدوري'); ?></a>
                    <?php endif; ?>
                </div>
            </details>
            <?php endif; ?>
            <?php if ($showAccounts): ?>
            <details class="side-drop<?php echo $accountsOpen ? ' is-on' : ''; ?>"<?php echo $accountsOpen ? ' open' : ''; ?>>
                <summary><?php echo nav_side_ico('agents'); ?><span><?php echo e($isEn ? 'Accounts' : 'الحسابات'); ?></span><i class="nav-caret" aria-hidden="true"></i></summary>
                <div class="side-sub">
                    <?php if ($showCards): ?>
                    <a class="<?php echo $active === 'cards' ? 'active' : ''; ?>" href="cards.php"><?php echo nav_side_ico('cards'); ?><?php echo e($isEn ? 'Cards' : 'الكارتات'); ?></a>
                    <?php endif; ?>
                    <?php if ($showPlans): ?>
                    <a class="<?php echo ($active === 'plans' || $active === 'agent_prices') ? 'active' : ''; ?>" href="agent_prices.php"><?php echo nav_side_ico('plans'); ?><?php echo e(t('plans')); ?></a>
                    <?php endif; ?>
                    <?php if ($showAccountant): ?>
                    <a class="<?php echo $active === 'accountants' ? 'active' : ''; ?>" href="agents.php?view=accountant"><?php echo nav_side_ico('accountants'); ?><?php echo e($isEn ? 'Accountant' : 'المحاسب'); ?></a>
                    <?php endif; ?>
                    <?php if ($showReports): ?>
                    <a class="<?php echo $active === 'reports' ? 'active' : ''; ?>" href="reports.php"><?php echo nav_side_ico('reports'); ?><?php echo e(t('reports')); ?></a>
                    <?php endif; ?>
                    <?php if ($showInvoices): ?>
                    <a class="<?php echo $active === 'invoices' ? 'active' : ''; ?>" href="settings.php?tab=invoices"><?php echo nav_side_ico('invoices'); ?><?php echo e($isEn ? 'Invoices' : 'الفواتير'); ?></a>
                    <?php endif; ?>
                </div>
            </details>
            <?php endif; ?>
            <?php if ($showSettingsDrop): ?>
            <details class="side-drop<?php echo $settingsOpen ? ' is-on' : ''; ?>"<?php echo $settingsOpen ? ' open' : ''; ?>>
                <summary><?php echo nav_side_ico('settings'); ?><span><?php echo e(t('settings')); ?></span><i class="nav-caret" aria-hidden="true"></i></summary>
                <div class="side-sub">
                    <?php if ($showSettings): ?>
                    <a class="<?php echo $settingsActive && $active !== 'schedule' ? 'active' : ''; ?>" href="<?php echo e($navSettingsHref); ?>"><?php echo nav_side_ico('settings'); ?><?php echo e(t('settings')); ?></a>
                    <?php endif; ?>
                    <?php if ($showImport): ?>
                    <a class="<?php echo $active === 'import_export' ? 'active' : ''; ?>" href="import_export.php"><?php echo nav_side_ico('import_export'); ?><?php echo e($isEn ? 'Import & Export' : 'استيراد وتصدير'); ?></a>
                    <?php endif; ?>
                </div>
            </details>
            <?php endif; ?>
            <details class="side-drop<?php echo $companyOpen ? ' is-on' : ''; ?>"<?php echo $companyOpen ? ' open' : ''; ?>>
                <summary><a class="side-drop-go" href="company.php"><?php echo nav_side_ico('company'); ?><span><?php echo e($isEn ? 'About' : 'حول'); ?></span><i class="nav-caret" aria-hidden="true"></i></a></summary>
                <div class="side-sub">
                    <a class="<?php echo $active === 'company' ? 'active' : ''; ?>" href="company.php"><?php echo nav_side_ico('company'); ?><?php echo e($isEn ? 'About company' : 'عن الشركة'); ?></a>
                    <a class="<?php echo $active === 'billing' ? 'active' : ''; ?>" href="billing.php"><?php echo nav_side_ico('billing'); ?><?php echo e($isEn ? 'Subscription' : 'الاشتراك'); ?></a>
                </div>
            </details>
            <?php else: ?>
            <?php
            $hideLeafCards = isset($pdo) && function_exists('account_viewer_is_leaf_child') && account_viewer_is_leaf_child($pdo);
            $showCardsNav = $can('cards') && !$hideLeafCards;
            $navChildAgents = 0;
            if (isset($pdo) && function_exists('admin_user_child_count') && function_exists('current_admin')) {
                $navMe = current_admin();
                if ($navMe) {
                    $navChildAgents = admin_user_child_count($pdo, (int) $navMe['id'], $navTidEarly);
                }
            }
            $accSeesAgents = function_exists('is_accountant_user') && is_accountant_user()
                && function_exists('user_boss_has_downline') && user_boss_has_downline(isset($pdo) ? $pdo : null);
            $navHasDownline = $navChildAgents > 0;
            if (!$navHasDownline && $can('agents') && isset($pdo) && function_exists('is_admin_user') && is_admin_user() && function_exists('current_admin')) {
                $navMeRow = current_admin();
                $navMeId = $navMeRow ? (int) $navMeRow['id'] : 0;
                if ($navMeId > 0) {
                    try {
                        $stDown = $pdo->prepare(
                            'SELECT COUNT(*) FROM admin_users
                             WHERE tenant_id = :t AND id <> :me AND role IN ("agent", "group_manager")'
                        );
                        $stDown->execute(array(':t' => $navTidEarly, ':me' => $navMeId));
                        $navHasDownline = ((int) $stDown->fetchColumn()) > 0;
                    } catch (Exception $eNav) {
                        $navHasDownline = false;
                    }
                }
                if (!$navHasDownline && function_exists('portal_agencies_under_current')) {
                    $navAgencies = portal_agencies_under_current($pdo, '');
                    $navHasDownline = is_array($navAgencies) && count($navAgencies) > 0;
                }
            }
            $showAgentsNav = ($can('agents') && $navHasDownline) || $accSeesAgents;
            $showAccountantNav = $can('agents') || (function_exists('is_agent_user') && is_agent_user()) || (function_exists('is_group_manager_user') && is_group_manager_user());
            $navCab = isset($pdo) && function_exists('tenant_is_ftth') && tenant_is_ftth($pdo);
            $navRentOn = !function_exists('rental_system_is_on') || rental_system_is_on();
            $showRentNav = $can('rentals') && !$navCab && $navRentOn;
            $navDevOn = !function_exists('devices_system_is_on') || devices_system_is_on();
            $showDevicesNav = $can('devices') && $navDevOn;
            $showDebtsNav = $can('debts') && !$navCab;
            $showPlansNav = $can('plans') || (function_exists('is_agent_user') && is_agent_user());
            $showReportsNav = $can('reports');
            $showMovesNav = $can('subscriptions');
            $showMsgNav = $can('messages')
                && (!function_exists('whatsapp_notifications_enabled') || !isset($pdo) || whatsapp_notifications_enabled($pdo));
            $showLogsNav = $can('logs');
            $showImportNav = $can('subscribers');
            $showSettingsNav = $can('settings') || $can('users') || $can('plans') || $can('backup');
            $showInvoicesNav = $navTidEarly > 1;
            $showBillingNav = $navTidEarly > 1;
            $showMoneyNav = $showPlansNav || $showAccountantNav || $showReportsNav || $showDebtsNav;
            $showOpsNav = $showMovesNav || $showLogsNav || $showRentNav || $showDevicesNav || ($navCab && ($can('subscribers') || $can('dashboard')));
            $showSettingsDrop = $showSettingsNav || $showImportNav;
            $navSettingsHref = 'settings.php?tab=general';
            $moneyOpen = in_array($active, array('plans', 'agent_prices', 'accountants', 'reports', 'profit', 'debts'), true);
            $opsOpen = in_array($active, array('subscriptions', 'logs', 'rentals', 'cabinets', 'devices', 'cpe_watch'), true);
            $settingsOpenWifi = ($settingsActive && $active !== 'schedule') || $active === 'import_export';
            $companyOpenWifi = in_array($active, array('company', 'billing'), true);
            $navTid = $navTidEarly;
            ?>
            <?php if ($can('dashboard')): ?>
            <a class="<?php echo $active === 'dashboard' ? 'active' : ''; ?>" href="index.php"><?php echo nav_side_ico('dashboard'); ?><?php echo e(t('dashboard')); ?></a>
            <?php endif; ?>
            <?php if ($can('subscribers')): ?>
            <a class="<?php echo $active === 'sas' ? 'active' : ''; ?>" href="sas.php"><?php echo nav_side_ico('subscribers'); ?><?php echo e(t('sas')); ?></a>
            <?php endif; ?>
            <?php if ($showCardsNav): ?>
            <a class="<?php echo $active === 'cards' ? 'active' : ''; ?>" href="cards.php"><?php echo nav_side_ico('cards'); ?><?php echo e($isEn ? 'Cards' : 'الكروت'); ?></a>
            <?php endif; ?>
            <?php if ($showAgentsNav): ?>
            <a class="<?php echo $active === 'agents' ? 'active' : ''; ?>" href="agents.php"><?php echo nav_side_ico('agents'); ?><?php echo e($isEn ? 'Agents' : 'الوكلاء'); ?></a>
            <?php endif; ?>
            <?php if ($showInvoicesNav): ?>
            <a class="<?php echo $active === 'invoices' ? 'active' : ''; ?>" href="settings.php?tab=invoices"><?php echo nav_side_ico('invoices'); ?><?php echo e($isEn ? 'Invoices' : 'الفواتير'); ?></a>
            <?php endif; ?>
            <?php if ($showMoneyNav): ?>
            <details class="side-drop<?php echo $moneyOpen ? ' is-on' : ''; ?>"<?php echo $moneyOpen ? ' open' : ''; ?>>
                <summary><?php echo nav_side_ico('reports'); ?><span><?php echo e($isEn ? 'Accounts' : 'الحسابات'); ?></span><i class="nav-caret" aria-hidden="true"></i></summary>
                <div class="side-sub">
                    <?php if ($showPlansNav): ?>
                    <a class="<?php echo ($active === 'plans' || $active === 'agent_prices') ? 'active' : ''; ?>" href="agent_prices.php"><?php echo nav_side_ico('plans'); ?><?php echo e(t('plans')); ?></a>
                    <?php endif; ?>
                    <?php if ($showAccountantNav): ?>
                    <a class="<?php echo $active === 'accountants' ? 'active' : ''; ?>" href="agents.php?view=accountant"><?php echo nav_side_ico('accountants'); ?><?php echo e($isEn ? 'Accountant' : 'المحاسب'); ?></a>
                    <?php endif; ?>
                    <?php if ($showReportsNav): ?>
                    <a class="<?php echo $active === 'reports' ? 'active' : ''; ?>" href="reports.php"><?php echo nav_side_ico('reports'); ?><?php echo e(t('reports')); ?></a>
                    <a class="<?php echo $active === 'profit' ? 'active' : ''; ?>" href="profit_report.php"><?php echo nav_side_ico('profit'); ?><?php echo e($isEn ? 'Profits' : 'الأرباح'); ?></a>
                    <?php endif; ?>
                    <?php if ($showDebtsNav): ?>
                    <a class="<?php echo $active === 'debts' ? 'active' : ''; ?>" href="debts.php"><?php echo nav_side_ico('debts'); ?><?php echo e(t('debts')); ?></a>
                    <?php endif; ?>
                </div>
            </details>
            <?php endif; ?>
            <?php if ($showOpsNav): ?>
            <details class="side-drop<?php echo $opsOpen ? ' is-on' : ''; ?>"<?php echo $opsOpen ? ' open' : ''; ?>>
                <summary><?php echo nav_side_ico('movements'); ?><span><?php echo e($isEn ? 'Follow-up' : 'المتابعة'); ?></span><i class="nav-caret" aria-hidden="true"></i></summary>
                <div class="side-sub">
                    <?php if ($navCab && ($can('subscribers') || $can('dashboard'))): ?>
                    <a class="<?php echo $active === 'cabinets' ? 'active' : ''; ?>" href="cabinets.php"><?php echo nav_side_ico('cabinets'); ?><?php echo e($isEn ? 'Cabinets' : 'الكابينات'); ?></a>
                    <?php endif; ?>
                    <?php if ($showMovesNav): ?>
                    <a class="<?php echo $active === 'subscriptions' ? 'active' : ''; ?>" href="subscriptions.php"><?php echo nav_side_ico('movements'); ?><?php echo e(t('movements')); ?></a>
                    <?php endif; ?>
                    <?php if ($showLogsNav): ?>
                    <a class="<?php echo $active === 'logs' ? 'active' : ''; ?>" href="logs.php"><?php echo nav_side_ico('logs'); ?><?php echo e($isEn ? 'Log' : 'اللوك'); ?></a>
                    <?php endif; ?>
                    <?php if ($showRentNav): ?>
                    <a class="<?php echo $active === 'rentals' ? 'active' : ''; ?>" href="rentals.php"><?php echo nav_side_ico('rentals'); ?><?php echo e($isEn ? 'Rentals' : 'الإيجار'); ?></a>
                    <?php endif; ?>
                    <?php if ($showDevicesNav): ?>
                    <a class="<?php echo $active === 'devices' ? 'active' : ''; ?>" href="devices.php"><?php echo nav_side_ico('devices'); ?><?php echo e($isEn ? 'Network devices' : 'أجهزة الشبكة'); ?></a>
                    <?php if ($can('subscribers') || $can('devices')): ?>
                    <a class="<?php echo $active === 'cpe_watch' ? 'active' : ''; ?>" href="cpe_watch.php"><?php echo nav_side_ico('devices'); ?><?php echo e($isEn ? 'Subscriber radios' : 'أجهزة المشتركين'); ?></a>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
            </details>
            <?php endif; ?>
            <?php if ($showMsgNav): ?>
            <details class="side-drop<?php echo ($active === 'messages') ? ' is-on' : ''; ?>"<?php echo ($active === 'messages') ? ' open' : ''; ?>>
                <summary><a class="side-drop-go" href="messages.php"><?php echo nav_side_ico('messages'); ?><span><?php echo e(t('messages')); ?></span><i class="nav-caret" aria-hidden="true"></i></a></summary>
                <div class="side-sub">
                    <?php
                    $msgNavMode = isset($_GET['mode']) ? (string) $_GET['mode'] : 'log';
                    if ($msgNavMode === 'send' || in_array($msgNavMode, array('debt', 'days'), true)) {
                        $msgNavMode = 'filter';
                    }
                    $msgHere = ($active === 'messages');
                    ?>
                    <a class="<?php echo ($msgHere && ($msgNavMode === '' || $msgNavMode === 'log')) ? 'active' : ''; ?>" href="messages.php"><?php echo nav_side_ico('messages'); ?><?php echo e($isEn ? 'Log' : 'السجل'); ?></a>
                    <a class="<?php echo ($msgHere && $msgNavMode === 'filter') ? 'active' : ''; ?>" href="messages.php?mode=filter"><?php echo nav_side_ico('messages'); ?><?php echo e($isEn ? 'Filter' : 'فلترة'); ?></a>
                    <a class="<?php echo ($msgHere && $msgNavMode === 'templates') ? 'active' : ''; ?>" href="messages.php?mode=templates"><?php echo nav_side_ico('messages'); ?><?php echo e($isEn ? 'Templates' : 'القوالب'); ?></a>
                    <?php if ($can('settings')): ?>
                    <a class="<?php echo ($msgHere && $msgNavMode === 'schedule') ? 'active' : ''; ?>" href="messages.php?mode=schedule"><?php echo nav_side_ico('messages'); ?><?php echo e($isEn ? 'Schedule' : 'الجدول الدوري'); ?></a>
                    <?php endif; ?>
                </div>
            </details>
            <?php endif; ?>
            <?php if ($showSettingsDrop): ?>
            <details class="side-drop<?php echo $settingsOpenWifi ? ' is-on' : ''; ?>"<?php echo $settingsOpenWifi ? ' open' : ''; ?>>
                <summary><?php echo nav_side_ico('settings'); ?><span><?php echo e(t('settings')); ?></span><i class="nav-caret" aria-hidden="true"></i></summary>
                <div class="side-sub">
                    <?php if ($showSettingsNav): ?>
                    <a class="<?php echo $settingsActive && $active !== 'schedule' ? 'active' : ''; ?>" href="<?php echo e($navSettingsHref); ?>"><?php echo nav_side_ico('settings'); ?><?php echo e(t('settings')); ?></a>
                    <?php endif; ?>
                    <?php if ($showImportNav): ?>
                    <a class="<?php echo $active === 'import_export' ? 'active' : ''; ?>" href="import_export.php"><?php echo nav_side_ico('import_export'); ?><?php echo e($isEn ? 'Import & Export' : 'استيراد وتصدير'); ?></a>
                    <?php endif; ?>
                </div>
            </details>
            <?php endif; ?>
            <details class="side-drop<?php echo $companyOpenWifi ? ' is-on' : ''; ?>"<?php echo $companyOpenWifi ? ' open' : ''; ?>>
                <summary><a class="side-drop-go" href="company.php"><?php echo nav_side_ico('company'); ?><span><?php echo e($isEn ? 'About' : 'حول'); ?></span><i class="nav-caret" aria-hidden="true"></i></a></summary>
                <div class="side-sub">
                    <a class="<?php echo $active === 'company' ? 'active' : ''; ?>" href="company.php"><?php echo nav_side_ico('company'); ?><?php echo e($isEn ? 'About company' : 'عن الشركة'); ?></a>
                    <a class="<?php echo $active === 'billing' ? 'active' : ''; ?>" href="billing.php"><?php echo nav_side_ico('billing'); ?><?php echo e($isEn ? 'Subscription' : 'الاشتراك'); ?></a>
                </div>
            </details>
            <?php
            $hideSideLogout = (function_exists('is_agent_user') && is_agent_user()) || $navTid > 1;
            if (!$hideSideLogout):
            ?>
            <a href="logout.php"><?php echo nav_side_ico('logout'); ?><?php echo e(t('logout')); ?></a>
            <?php endif; ?>
            <?php endif; ?>
            <?php endif; ?>
        </nav>
    </aside>

    <div class="main">
        <div class="main-top">
            <div class="main-top-start">
                <button class="sidebar-toggle sidebar-toggle-bar" type="button" id="sidebarToggleBar" title="<?php echo e(t('menu')); ?>" aria-label="<?php echo e(t('menu')); ?>">|||</button>
                <strong class="main-title name-cell">
                    <?php if ($brandIcon !== ''): ?>
                        <img class="dash-brand-ico" src="<?php echo e($brandIcon); ?>" alt="" width="28" height="28">
                    <?php endif; ?>
                    <?php echo e($title); ?>
                </strong>
                <?php if ($titleAfter !== '' && $titleAfter !== null): ?>
                    <div class="main-top-after"><?php echo $titleAfter; ?></div>
                <?php endif; ?>
                <?php if ($topToolsHtml !== '' && $topToolsHtml !== null): ?>
                    <div class="main-top-tools"><?php echo $topToolsHtml; ?></div>
                <?php endif; ?>
            </div>
            <div class="main-top-end">
                <?php
                $pendingUpd = function_exists('app_update_pending') ? app_update_pending(isset($settings) ? $settings : null) : null;
                $isImpersonating = function_exists('is_impersonating') && is_impersonating();
                $canLoginAs = function_exists('is_super_admin_user') && is_super_admin_user() && !$isImpersonating;
                $loginAsMode = (!$isImpersonating && isset($pdo) && function_exists('impersonate_actor_mode')) ? impersonate_actor_mode($pdo) : '';
                $canLoginAsChild = ($loginAsMode === 'agency' || $loginAsMode === 'parent');
                ?>
                <?php if ($pendingUpd && !$isImpersonating && function_exists('is_super_admin_user') && is_super_admin_user() && function_exists('user_can') && user_can('settings')): ?>
                    <a class="top-update-pill" href="settings.php?tab=update" title="<?php echo e($isEn ? 'System update available' : 'تحديث نظام متاح'); ?>">
                        <?php echo e($isEn ? 'Update' : 'تحديث'); ?>
                    </a>
                <?php endif; ?>
                <div class="top-user-cluster">
                    <div class="top-admin-menu" id="topAdminMenu">
                        <button type="button" class="top-profile-btn" id="topAdminBtn" aria-haspopup="true" aria-expanded="false">
                            <span class="top-profile-avatar" aria-hidden="true">
                                <?php
                                $meAv = function_exists('current_admin') ? current_admin() : null;
                                $avPath = '';
                                if ($meAv && !empty($meAv['id']) && isset($pdo)) {
                                    try {
                                        $avSt = $pdo->prepare('SELECT avatar_path, phone FROM admin_users WHERE id = :id LIMIT 1');
                                        $avSt->execute(array(':id' => (int) $meAv['id']));
                                        $avRow = $avSt->fetch();
                                        if ($avRow && !empty($avRow['avatar_path'])) {
                                            $avPath = (string) $avRow['avatar_path'];
                                        }
                                    } catch (Exception $e) {
                                    }
                                }
                                if ($avPath !== ''):
                                ?>
                                <img src="<?php echo e($avPath); ?>" alt="" width="28" height="28" style="border-radius:50%;object-fit:cover">
                                <?php else: ?>
                                <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M12 12a4.5 4.5 0 1 0-4.5-4.5A4.5 4.5 0 0 0 12 12zm0 2.25c-3.6 0-6.75 1.8-6.75 4V20h13.5v-1.75c0-2.2-3.15-4-6.75-4z"/></svg>
                                <?php endif; ?>
                            </span>
                            <?php if ($userLabel !== ''): ?>
                                <span class="top-profile-name"><?php echo e($userLabel); ?></span>
                            <?php endif; ?>
                            <?php if ($isImpersonating): ?>
                                <?php
                                $asLabel = (function_exists('is_agent_user') && (is_agent_user() || (function_exists('is_group_manager_user') && is_group_manager_user())))
                                    ? ($isEn ? 'as agent' : 'وكيل')
                                    : ($isEn ? 'as user' : 'مستخدم نظام');
                                ?>
                                <span class="top-as-agent"><?php echo e($asLabel); ?></span>
                            <?php endif; ?>
                        </button>
                        <div class="top-admin-dropdown" id="topAdminDropdown" hidden>
                            <?php if ($canLoginAsChild): ?>
                                <div class="top-login-as-box">
                                    <div class="top-login-as-label"><?php echo e($isEn ? 'Login as' : 'تسجيل الدخول بـ'); ?></div>
                                    <input type="search" id="loginAsQ" data-kind="child" autocomplete="off" placeholder="<?php echo e($isEn ? 'Agent name…' : 'اسم الوكيل…'); ?>">
                                    <div id="loginAsResults" class="login-as-results"></div>
                                    <form method="post" action="impersonate.php" id="loginAsForm" hidden>
                                        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                                        <input type="hidden" name="action" value="start">
                                        <input type="hidden" name="user_id" id="loginAsUserId" value="">
                                    </form>
                                </div>
                            <?php endif; ?>
                            <a href="profile.php"><?php echo e($isEn ? 'My profile' : 'البروفايل الشخصي'); ?></a>
                            <?php if ($canLoginAs): ?>
                                <button type="button" id="topLoginAsBtn"><?php echo e($isEn ? 'Login as system user…' : 'الدخول بصفة مستخدم نظام…'); ?></button>
                            <?php endif; ?>
                            <?php if ($isImpersonating): ?>
                                <form method="post" action="impersonate.php" class="top-admin-exit-form">
                                    <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                                    <input type="hidden" name="action" value="stop">
                                    <button type="submit"><?php echo e($isEn ? 'Back to my account' : 'رجوع لحسابي'); ?></button>
                                </form>
                            <?php endif; ?>
                            <a href="logout.php"><?php echo e(t('logout')); ?></a>
                        </div>
                    </div>
                    <a class="top-lang-btn" href="<?php echo e($langHref); ?>" title="<?php echo e(t('language')); ?>">
                        <span class="top-lang-glyph" aria-hidden="true"><?php echo $isEn ? 'E' : 'ع'; ?></span>
                    </a>
                </div>
            </div>
        </div>
        <?php if ($canLoginAs): ?>
        <div class="login-as-modal" id="loginAsModal" hidden>
            <div class="login-as-card" role="dialog" aria-modal="true" aria-labelledby="loginAsTitle">
                <h3 id="loginAsTitle"><?php echo e($isEn ? 'Login as system user' : 'الدخول بصفة مستخدم نظام'); ?></h3>
                <p class="meta"><?php echo e($isEn ? 'Type the username, then choose from matches.' : 'اكتب اسم المستخدم، ثم اختَر من النتائج المطابقة.'); ?></p>
                <input type="search" id="loginAsQ" autocomplete="off" placeholder="<?php echo e($isEn ? 'Username…' : 'اسم المستخدم…'); ?>">
                <div id="loginAsResults" class="login-as-results"></div>
                <div class="actions">
                    <button type="button" class="btn ghost sm" id="loginAsClose"><?php echo e($isEn ? 'Close' : 'إغلاق'); ?></button>
                </div>
                <form method="post" action="impersonate.php" id="loginAsForm" hidden>
                    <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                    <input type="hidden" name="action" value="start">
                    <input type="hidden" name="user_id" id="loginAsUserId" value="">
                </form>
            </div>
        </div>
        <?php endif; ?>
        <?php
        // شريط واتساب: للأدمن فقط (مو للوكيل / الدخول بصفة وكيل)
        $showWaBar = !$isImpersonating && function_exists('is_agent_user') && !is_agent_user();
        if ($showWaBar && function_exists('whatsapp_notifications_enabled') && isset($pdo) && !whatsapp_notifications_enabled($pdo)) {
            $showWaBar = false;
        }
        ?>
        <div id="waConnBar" class="wa-conn-bar wa-conn-checking wa-conn-hidden" role="status" aria-live="polite" <?php echo $showWaBar ? '' : 'hidden'; ?> data-disabled="<?php echo $showWaBar ? '0' : '1'; ?>">
            <span class="wa-conn-dot" aria-hidden="true"></span>
            <span class="wa-conn-text"><?php echo e($isEn ? 'Checking WhatsApp…' : 'جاري فحص واتساب…'); ?></span>
            <a class="wa-conn-link" href="settings.php?tab=whatsapp"><?php echo e($isEn ? 'Settings' : 'الإعدادات'); ?></a>
        </div>
        <?php
        // بانر حالة الساس — القراءة المحلية تبقى؛ الكتابة للساس تُمنع عند الانقطاع
        $sasBanner = null;
        if (!empty($pdo) && is_array(isset($config) ? $config : null) && function_exists('sas_connection_status') && function_exists('sas_is_ready') && sas_is_ready($config)) {
            $lockTid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
            $earthlinkOnly = false;
            if (function_exists('tenant_sas_accounts_ready') && function_exists('tenant_has_ready_sas_account')) {
                $readyAny = tenant_sas_accounts_ready($pdo, $lockTid);
                if ($readyAny && !tenant_has_ready_sas_account($pdo, $lockTid)) {
                    $earthlinkOnly = true;
                }
            }
            $lockFile = dirname(__DIR__) . '/config/sas_status_t' . $lockTid . '.json';
            if (!$earthlinkOnly && is_file($lockFile)) {
                $prev = @json_decode((string) @file_get_contents($lockFile), true);
                if (is_array($prev) && array_key_exists('ok', $prev) && empty($prev['ok'])) {
                    $sasBanner = $prev;
                }
            }
        }
        if ($sasBanner):
            $banDetail = isset($sasBanner['detail']) ? (string) $sasBanner['detail'] : '';
            if (stripos($banDetail, 'OTP_REQUIRED') !== false || stripos($banDetail, 'OTP_INVALID') !== false) {
                $sasBanner = null;
            }
        endif;
        if ($sasBanner):
            $banDetail = isset($sasBanner['detail']) ? (string) $sasBanner['detail'] : '';
            $banMsg = $isEn
                ? 'SAS offline — local data stays available. Writes blocked until reconnect.'
                : 'الساس غير متصل — البيانات المحلية تبقى. الكتابة موقوفة حتى يعود الاتصال.';
            if ($banDetail !== '' && stripos($banDetail, 'OTP_REQUIRED') === false && stripos($banDetail, 'OTP_INVALID') === false && stripos($banMsg, $banDetail) === false) {
                $banMsg .= ' — ' . $banDetail;
            }
            ?>
        <div class="sas-toast sas-toast-error sas-toast-stay" id="sasOfflineStickyToast" role="status" data-sas-offline="1">
            <span class="sas-toast-text"><?php echo e($banMsg); ?></span>
            <button type="button" class="sas-toast-x" aria-label="<?php echo e($isEn ? 'Close' : 'إغلاق'); ?>">×</button>
        </div>
        <script>
        (function () {
          var t = document.getElementById('sasOfflineStickyToast');
          if (!t) return;
          if (t.parentNode !== document.body) document.body.appendChild(t);
          if (window.placeCornerToast) window.placeCornerToast(t);
          var x = t.querySelector('.sas-toast-x');
          if (x) x.addEventListener('click', function () {
            t.classList.add('is-out');
            setTimeout(function () { if (t.parentNode) t.parentNode.removeChild(t); }, 500);
          });
        })();
        </script>
        <?php endif; ?>
        <main class="container">
            <?php if ($flash): ?>
                <?php $flashStay = !empty($flash['sticky']); ?>
                <div class="sas-toast sas-toast-<?php echo e($flash['type']); ?><?php echo $flashStay ? ' sas-toast-stay' : ' sas-toast-mid'; ?>" role="status">
                    <span class="sas-toast-text"><?php echo e($flash['message']); ?></span>
                    <?php if ($flashStay): ?>
                        <button type="button" class="sas-toast-x" aria-label="<?php echo e($isEn ? 'Close' : 'إغلاق'); ?>">×</button>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <?php
            $cardToastText = '';
            if (!$flash && isset($pdo) && function_exists('current_admin')) {
                $cardToastMe = current_admin();
                $cardToastId = $cardToastMe ? (int) $cardToastMe['id'] : 0;
                if ($cardToastId > 0) {
                    if (!function_exists('card_incoming_unseen')) {
                        require_once __DIR__ . '/card_accounting.php';
                    }
                    if (function_exists('card_incoming_unseen')) {
                        $cardToastPack = card_incoming_unseen($pdo, $cardToastId, 1);
                        $cardToastN = isset($cardToastPack['count']) ? (int) $cardToastPack['count'] : 0;
                        $cardToastRow = ($cardToastN > 0 && !empty($cardToastPack['rows'][0])) ? $cardToastPack['rows'][0] : null;
                        if ($cardToastRow) {
                            $cardToastText = card_incoming_line($cardToastRow, !empty($isEn));
                            if ($cardToastN > 1) {
                                $cardToastText .= !empty($isEn)
                                    ? (' +' . ($cardToastN - 1) . ' more')
                                    : (' و ' . ($cardToastN - 1) . ' غيرها');
                            }
                            // بعد وصول كروت: امسح كاش تفعيل الوكيل حتى الجلب الجاي يشوف الملكية الجديدة
                            if (function_exists('sas_agent_pins_cache_clear')) {
                                sas_agent_pins_cache_clear($cardToastId);
                            } else {
                                unset(
                                    $_SESSION['sas_agent_pins_v1_' . $cardToastId],
                                    $_SESSION['sas_agent_pins_v1_at_' . $cardToastId]
                                );
                            }
                        }
                    }
                }
            }
            if ($cardToastText !== ''):
            ?>
                <div class="sas-toast sas-toast-success sas-toast-stay" data-card-seen="1" role="status">
                    <span class="sas-toast-text"><?php echo e($cardToastText); ?></span>
                    <button type="button" class="sas-toast-x" aria-label="<?php echo e(!empty($isEn) ? 'Close' : 'إغلاق'); ?>">×</button>
                </div>
            <?php endif; ?>
            <style>
            #appVeil[hidden], #appRing[hidden] { display: none !important; }
            #appVeil {
                position: fixed !important;
                inset: 0 !important;
                z-index: 199998 !important;
                background: rgba(255,255,255,.22);
                backdrop-filter: blur(2.5px);
                -webkit-backdrop-filter: blur(2.5px);
                pointer-events: none;
                margin: 0 !important;
            }
            /* وسط الشاشة فعلياً (RTL/LTR) — inset+margin بدون left% اللي ينكسر بالعربي */
            #appRing {
                position: fixed !important;
                top: 0 !important;
                right: 0 !important;
                bottom: 0 !important;
                left: 0 !important;
                inset: 0 !important;
                width: 72px !important;
                height: 72px !important;
                margin: auto !important;
                transform: none !important;
                z-index: 199999 !important;
                border-radius: 50%;
                background: #fff; box-shadow: 0 10px 28px rgba(15, 23, 42, .16);
                display: flex !important; align-items: center; justify-content: center;
                pointer-events: none;
            }
            #appRing[hidden] { display: none !important; }
            #appRing svg { width: 46px; height: 46px; transform: rotate(-90deg); }
            #appRing .ring-track { fill: none; stroke: #e8eef5; stroke-width: 3.5; }
            #appRing .ring-fill {
                fill: none; stroke: #2563eb; stroke-width: 3.5; stroke-linecap: round;
                stroke-dasharray: 100; stroke-dashoffset: 100;
            }
            #appRing.is-on .ring-fill {
                stroke-dashoffset: 16;
                transition: stroke-dashoffset 7s cubic-bezier(.12, .7, .2, 1);
            }
            #appRing.is-done .ring-fill {
                stroke-dashoffset: 0;
                transition: stroke-dashoffset .22s ease;
            }
            .sas-toast {
                position: fixed !important;
                top: 8px !important;
                bottom: auto !important;
                z-index: 100050 !important;
                margin: 0 !important;
                inset-inline-start: auto !important;
                inset-inline-end: auto !important;
                left: auto !important;
                right: calc(250px + 16px) !important;
                width: min(340px, 42vw);
                max-width: min(420px, calc(100vw - 24px));
                padding: 12px 14px; border-radius: 14px; font-weight: 700;
                text-align: start !important;
                justify-content: flex-start !important;
                box-shadow: 0 14px 40px rgba(15, 23, 42, .22);
                display: flex; align-items: flex-start; gap: 10px;
                opacity: 1;
                transform: translateY(0);
                transition: opacity .55s ease, top .2s ease;
            }
            /* كل الإشعارات المؤقتة: أعلى الوسط، تطلع لفوق وتتلاشى */
            .sas-toast.sas-toast-mid {
                left: 50% !important;
                right: auto !important;
                width: min(420px, calc(100vw - 24px));
                max-width: min(420px, calc(100vw - 24px));
                text-align: center !important;
                justify-content: center !important;
                transform: translateX(-50%) !important;
                cursor: pointer;
            }
            body.ltr .sas-toast:not(.sas-toast-mid) {
                left: 16px !important;
                right: auto !important;
            }
            .app.sidebar-collapsed .sas-toast:not(.sas-toast-mid) {
                right: 16px !important;
            }
            body.ltr .app.sidebar-collapsed .sas-toast:not(.sas-toast-mid) {
                left: 16px !important;
                right: auto !important;
            }
            .sas-toast[hidden] { display: none !important; }
            .sas-toast.is-out {
                opacity: 0 !important;
            }
            .sas-toast.sas-toast-mid.is-out {
                opacity: 0 !important;
                transform: translateX(-50%) !important;
            }
            .sas-toast-text { flex: 1; line-height: 1.45; word-break: break-word; }
            .sas-toast.sas-toast-mid .sas-toast-text { flex: 0 1 auto; }
            .sas-toast-x {
                border: 0; background: transparent; color: inherit; font-size: 20px;
                line-height: 1; cursor: pointer; padding: 0 2px;
            }
            @media (max-width: 640px) {
                .sas-toast:not(.sas-toast-mid),
                body.ltr .sas-toast:not(.sas-toast-mid),
                .app.sidebar-collapsed .sas-toast:not(.sas-toast-mid),
                .sas-toast.sas-toast-mid {
                    top: 10px !important;
                    bottom: auto !important;
                    left: 50% !important;
                    right: auto !important;
                    width: calc(100vw - 24px) !important;
                    max-width: calc(100vw - 24px) !important;
                    transform: translateX(-50%) !important;
                }
                .sas-toast.is-out,
                .sas-toast.sas-toast-mid.is-out {
                    opacity: 0 !important;
                    transform: translateX(-50%) !important;
                }
            }
            .sas-toast-success { background: #146c43; color: #fff; }
            .sas-toast-error { background: #9b2331; color: #fff; }
            .sas-toast-info { background: #0b5e78; color: #fff; }
            </style>
            <!-- دائرة الانتظار: وسط الشاشة، مع ضباب خفيف، فقط إذا الطلب تأخر -->
            <div id="appVeil" hidden aria-hidden="true"></div>
            <div id="appRing" hidden aria-hidden="true">
                <svg viewBox="0 0 36 36">
                    <circle class="ring-track" cx="18" cy="18" r="15" pathLength="100"></circle>
                    <circle class="ring-fill" cx="18" cy="18" r="15" pathLength="100"></circle>
                </svg>
            </div>
<?php
    // بعد رسم الهيدر: حرّر قفل الجلسة لطلبات GET حتى لا يتوقف التنقّل على أجاكس خلفي
    // احفظ رمز الحماية قبل الإغلاق، وإلا تعديل الاسم يطلع «طلب غير صالح»
    if (function_exists('csrf_token')) {
        csrf_token();
    }
    if (
        (!isset($_SERVER['REQUEST_METHOD']) || strtoupper((string) $_SERVER['REQUEST_METHOD']) === 'GET')
        && empty($GLOBALS['app_keep_session'])
        && function_exists('app_session_close')
    ) {
        app_session_close();
    }
}

function render_footer()
{
    global $siteName, $lang;
    $name = isset($siteName) ? $siteName : 'WiFi-Net-SALES';
    $isEn = (isset($lang) && $lang === 'en');
    ?>
        </main>
        <footer class="footer"><?php echo e($name); ?> © <?php echo date('Y'); ?></footer>
    </div>
    <div class="sidebar-backdrop" id="sidebarBackdrop" hidden></div>
</div>
<button class="fab-menu" type="button" id="sidebarToggle" title="<?php echo e(t('menu')); ?>" aria-label="<?php echo e(t('menu')); ?>">
    <span class="fab-menu-bars" aria-hidden="true"><i></i><i></i><i></i></span>
</button>
<div class="ptr-spinner" id="ptrSpinner" hidden></div>
<style>
.nav-progress {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  height: 3px;
  z-index: 100000;
  pointer-events: none;
  display: none;
  background: linear-gradient(90deg, #38bdf8 0%, #2563eb 45%, #38bdf8 100%);
  background-size: 220% 100%;
  animation: navProgressSlide 0.9s linear infinite;
}
body.nav-pending .nav-progress { display: block; }
@keyframes navProgressSlide {
  0% { background-position: 100% 0; }
  100% { background-position: -100% 0; }
}
</style>
<script>
(function () {
  var app = document.getElementById('app');
  var btnFab = document.getElementById('sidebarToggle');
  var btnBar = document.getElementById('sidebarToggleBar');
  var closeBtn = document.getElementById('sidebarClose');
  var backdrop = document.getElementById('sidebarBackdrop');
  var sidebar = document.getElementById('sidebar');
  var key = 'sidebar_collapsed';
  var mobile = function () { return window.matchMedia('(max-width: 900px)').matches; };

  // شريط تقدّم خفيف بدل تبهيت الصفحة (كان يسبب مظهر ضبابي عند التنقّل)
  if (!document.getElementById('navProgress')) {
    var barProg = document.createElement('div');
    barProg.id = 'navProgress';
    barProg.className = 'nav-progress';
    barProg.setAttribute('aria-hidden', 'true');
    document.body.appendChild(barProg);
  }

  function setCollapsed(on) {
    if (!app) return;
    if (on) app.classList.add('sidebar-collapsed');
    else app.classList.remove('sidebar-collapsed');
    try { localStorage.setItem(key, on ? '1' : '0'); } catch (e) {}
  }

  function setMobileOpen(on) {
    if (!app) return;
    if (on) {
      app.classList.add('sidebar-open');
      document.body.classList.add('menu-open');
      if (backdrop) backdrop.hidden = false;
      if (btnFab) btnFab.classList.add('is-open');
    } else {
      app.classList.remove('sidebar-open');
      document.body.classList.remove('menu-open');
      if (backdrop) backdrop.hidden = true;
      if (btnFab) btnFab.classList.remove('is-open');
    }
  }

  function toggleMenu(e) {
    if (e) { e.preventDefault(); e.stopPropagation(); }
    if (mobile()) setMobileOpen(!app.classList.contains('sidebar-open'));
    else setCollapsed(!app.classList.contains('sidebar-collapsed'));
  }

  try {
    if (!mobile() && localStorage.getItem(key) === '1') setCollapsed(true);
  } catch (e) {}

  if (mobile()) {
    setCollapsed(false);
    setMobileOpen(false);
  }

  if (btnFab) btnFab.addEventListener('click', toggleMenu);
  if (btnBar) btnBar.addEventListener('click', toggleMenu);
  if (closeBtn) {
    closeBtn.addEventListener('click', function () {
      if (mobile()) setMobileOpen(false);
      else setCollapsed(true);
    });
  }
  if (backdrop) {
    backdrop.addEventListener('click', function () { setMobileOpen(false); });
  }
  if (sidebar) {
    sidebar.addEventListener('click', function (e) {
      var a = e.target.closest ? e.target.closest('a') : null;
      if (a && mobile()) setMobileOpen(false);
    });
  }
  window.addEventListener('resize', function () {
    if (!mobile()) {
      setMobileOpen(false);
      document.body.classList.remove('menu-open');
    } else {
      setCollapsed(false);
    }
  });

  window.addEventListener('pageshow', function () {
    document.body.classList.remove('nav-pending');
  });
})();

(function () {
  var bar = document.getElementById('waConnBar');
  if (!bar || bar.getAttribute('data-disabled') === '1') return;
  var text = bar.querySelector('.wa-conn-text');
  var isEn = document.documentElement.lang === 'en';
  var msgs = {
    offline: isEn ? 'WhatsApp is not linked. Open settings and scan once.' : 'واتساب غير مربوط. افتح الإعدادات وامسح الرمز مرة واحدة.',
    needQr: isEn ? 'Scan the WhatsApp picture once from settings.' : 'امسح صورة واتساب مرة واحدة من الإعدادات.',
    restoring: isEn ? 'Please wait until the QR code appears' : 'يرجى الانتظار لحين ظهور رمز QR',
    unreachable: isEn ? 'WhatsApp gateway is off. The saved link stays — start it on the Windows PC.' : 'بوابة واتساب متوقفة. الربط محفوظ — شغّلها على حاسبة الويندوز.'
  };
  var failStreak = 0;
  var lastKey = '';

  function showBar() {
    bar.hidden = false;
    bar.classList.remove('wa-conn-hidden');
  }
  function hideBar() {
    bar.hidden = true;
    bar.classList.add('wa-conn-hidden');
  }
  function stickyWa(msg) {
    var old = document.getElementById('waLinkToast');
    if (old) {
      var held = old.querySelector('.sas-toast-text');
      if (held && held.textContent === msg) return;
      if (old.parentNode) old.parentNode.removeChild(old);
    }
    hideBar();
    var el = document.createElement('div');
    el.id = 'waLinkToast';
    el.className = 'sas-toast sas-toast-error sas-toast-stay sas-toast-mid';
    el.setAttribute('role', 'status');
    var span = document.createElement('span');
    span.className = 'sas-toast-text';
    span.textContent = msg;
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'sas-toast-x';
    btn.setAttribute('aria-label', isEn ? 'Close' : 'إغلاق');
    btn.textContent = '×';
    btn.addEventListener('click', function () {
      if (el.parentNode) el.parentNode.removeChild(el);
    });
    el.appendChild(span);
    el.appendChild(btn);
    document.body.appendChild(el);
    if (window.placeCornerToast) window.placeCornerToast(el);
  }
  function clearWaToast() {
    var old = document.getElementById('waLinkToast');
    if (old && old.parentNode) old.parentNode.removeChild(old);
  }
  function setProblem(cls, msg) {
    var key = cls + '|' + msg;
    if (key === lastKey) return;
    lastKey = key;
    stickyWa(msg);
  }

  function check() {
    var xhr = new XMLHttpRequest();
    xhr.open('GET', 'wa_proxy.php?action=status&_=' + Date.now(), true);
    xhr.timeout = 4000;
    xhr.onload = function () {
      var data = null;
      try { data = JSON.parse(xhr.responseText); } catch (e) {}
      if (!data || data.success === false || data.status === 'gateway_down') {
        setProblem('wa-conn-off', msgs.unreachable);
        return;
      }
      failStreak = 0;
      if (data.ready === true) {
        hideBar();
        clearWaToast();
        lastKey = 'ok';
        failStreak = 0;
        return;
      }
      if (data.has_qr || data.status === 'qr_ready' || data.status === 'closed_401' || data.status === 'need_link') {
        setProblem('wa-conn-warn', data.status === 'qr_ready' || data.has_qr ? msgs.needQr : msgs.offline);
        return;
      }
      if (data.status === 'connecting' || data.status === 'starting' || (data.status && String(data.status).indexOf('closed_') === 0)) {
        setProblem('wa-conn-warn', msgs.restoring);
        return;
      }
      setProblem('wa-conn-off', msgs.offline);
    };
    xhr.onerror = xhr.ontimeout = function () {
      failStreak += 1;
      if (failStreak >= 3) setProblem('wa-conn-off', msgs.unreachable);
    };
    xhr.send();
  }

  setTimeout(check, 1500);
  setInterval(check, 60000);
})();

// تشغيل تلقائي (تذكير انتهاء + قطع) بالخلفية أثناء استخدام اللوحة
(function () {
  function fireTick() {
    try {
      if (navigator.sendBeacon) {
        navigator.sendBeacon('tick.php');
        return;
      }
      var x = new XMLHttpRequest();
      x.open('GET', 'tick.php', true);
      x.timeout = 20000;
      x.send();
    } catch (e) {}
  }
  setTimeout(fireTick, 800);
  setInterval(fireTick, 25000);
})();

window.stackCornerToasts = function () {
  var phone = window.matchMedia && window.matchMedia('(max-width: 640px)').matches;
  var top = phone ? 10 : 8;
  var nodes = document.querySelectorAll('.sas-toast');
  var list = [];
  for (var i = 0; i < nodes.length; i++) {
    var n = nodes[i];
    if (!n || n.hidden || n.getAttribute('hidden') !== null) continue;
    if (n.classList.contains('is-out')) continue;
    list.push(n);
  }
  list.sort(function (a, b) {
    var as = a.classList.contains('sas-toast-stay') ? 0 : 1;
    var bs = b.classList.contains('sas-toast-stay') ? 0 : 1;
    return as - bs;
  });
  for (var j = 0; j < list.length; j++) {
    list[j].style.setProperty('top', top + 'px', 'important');
    top += (list[j].offsetHeight || 48) + 8;
  }
};
window.placeCornerToast = function (el) {
  if (!el || !el.style) return;
  if (el.parentNode && el.parentNode !== document.body) document.body.appendChild(el);
  function set(prop, val) { el.style.setProperty(prop, val, 'important'); }
  set('position', 'fixed');
  set('z-index', '100050');
  var fading = !el.classList.contains('sas-toast-stay');
  if (fading) {
    el.classList.add('sas-toast-mid');
    el.classList.remove('is-in');
  }
  ['opacity', 'transform', 'inset-inline-start', 'inset-inline-end', 'bottom', 'margin'].forEach(function (prop) {
    el.style.removeProperty(prop);
  });
  var phone = window.matchMedia && window.matchMedia('(max-width: 640px)').matches;
  set('bottom', 'auto');
  if (fading || el.classList.contains('sas-toast-mid') || phone) {
    set('left', '50%');
    set('right', 'auto');
    set('width', phone ? 'calc(100vw - 24px)' : 'min(420px, calc(100vw - 24px))');
    set('max-width', phone ? 'calc(100vw - 24px)' : '420px');
    set('cursor', fading ? 'pointer' : 'default');
    set('text-align', 'center');
    set('justify-content', 'center');
    set('transform', 'translateX(-50%)');
  } else {
    var main = document.querySelector('.main');
    var r = main ? main.getBoundingClientRect() : null;
    set('width', 'min(340px, 42vw)');
    set('max-width', '340px');
    if (!r || r.width < 80) {
      set('left', '16px');
      set('right', 'auto');
    } else if (document.body.classList.contains('rtl')) {
      set('right', Math.max(12, Math.round(window.innerWidth - r.right + 14)) + 'px');
      set('left', 'auto');
    } else {
      set('left', Math.max(12, Math.round(r.left + 14)) + 'px');
      set('right', 'auto');
    }
  }
  if (window.stackCornerToasts) window.stackCornerToasts();
};
window.showCornerToast = function (msg, kind, href) {
  var text = String(msg || '').replace(/^\s+|\s+$/g, '');
  if (!text) return;
  var el = document.createElement('div');
  el.className = 'sas-toast sas-toast-mid ' + (kind === 'error' ? 'sas-toast-error' : 'sas-toast-success');
  el.setAttribute('role', 'status');
  var span = document.createElement('span');
  span.className = 'sas-toast-text';
  span.textContent = text;
  if (href) {
    var link = document.createElement('a');
    link.href = String(href);
    link.textContent = <?php echo json_encode($isEn ? 'Open invoice' : 'فتح الفاتورة'); ?>;
    link.style.color = 'inherit';
    link.style.fontWeight = '800';
    link.style.marginInlineStart = '8px';
    link.addEventListener('click', function (ev) { ev.stopPropagation(); });
    span.appendChild(link);
  }
  el.appendChild(span);
  document.body.appendChild(el);
  if (window.placeCornerToast) window.placeCornerToast(el);
  var closed = false;
  var closeEl = function () {
    if (closed) return;
    closed = true;
    el.classList.add('is-out');
    setTimeout(function () {
      if (el.parentNode) el.parentNode.removeChild(el);
      if (window.stackCornerToasts) window.stackCornerToasts();
    }, 560);
  };
  el.addEventListener('click', closeEl);
  setTimeout(closeEl, href ? 8000 : 3000);
};
</script>
<?php
$actSlipHref = '';
if (isset($_GET['activated']) && (string) $_GET['activated'] === '1' && isset($_GET['slip'])) {
    $actSlipRaw = (string) $_GET['slip'];
    if (preg_match('#^slip\\.php\\?k=[a-f0-9]{16,64}$#', $actSlipRaw)) {
        $actSlipHref = $actSlipRaw;
    }
}
if (isset($_GET['activated']) && (string) $_GET['activated'] === '1'):
?>
<script>
document.addEventListener('DOMContentLoaded', function () {
  if (window.showCornerToast) {
    window.showCornerToast(<?php echo json_encode($isEn ? 'Activated' : 'تم التفعيل'); ?>, 'ok', <?php echo json_encode($actSlipHref); ?>);
  }
  try {
    if (window.history && history.replaceState) history.replaceState(null, '', 'index.php');
  } catch (eAct) {}
});
</script>
<?php endif; ?>
<script>
(function () {
  var wait = <?php echo !empty($_SESSION['wa_resend_wait']) ? 'true' : 'false'; ?>;
  try {
    if (sessionStorage.getItem('waResendWait') === '1') wait = true;
    if (wait) sessionStorage.setItem('waResendWait', '1');
  } catch (e) {}
  if (!wait) return;
  var tries = 0;
  var idle = 0;
  var en = <?php echo !empty($isEn) ? 'true' : 'false'; ?>;
  function stopWait() {
    try { sessionStorage.removeItem('waResendWait'); } catch (e) {}
  }
  function poll() {
    var x = new XMLHttpRequest();
    x.open('GET', 'messages.php?ajax=wa_notice', true);
    x.timeout = 8000;
    x.onload = function () {
      var d = null;
      try { d = JSON.parse(x.responseText || ''); } catch (err) { d = null; }
      if (d && d.notice) {
        var ok = parseInt(d.notice.ok, 10) || 0;
        var fail = parseInt(d.notice.fail, 10) || 0;
        var msg = '';
        if (ok > 0 && fail < 1) msg = en ? ('Sent ' + ok) : ('تم إرسال ' + ok + ' رسالة');
        else if (ok > 0) msg = en ? ('Sent ' + ok + ', failed ' + fail) : ('تم إرسال ' + ok + ' وفشل ' + fail);
        else if (fail > 0) msg = en ? ('Failed to send ' + fail) : ('فشل إرسال ' + fail + ' رسالة');
        if (msg && window.showCornerToast) window.showCornerToast(msg, (fail > 0 && ok < 1) ? 'error' : 'success');
        stopWait();
        return;
      }
      var pending = d && d.pending ? parseInt(d.pending, 10) : 0;
      if (pending > 0) idle = 0;
      else idle += 1;
      tries += 1;
      if (idle >= 3 || tries > 200) {
        stopWait();
        return;
      }
      setTimeout(poll, 4000);
    };
    x.onerror = x.ontimeout = function () {
      tries += 1;
      if (tries > 200) { stopWait(); return; }
      setTimeout(poll, 4000);
    };
    x.send();
  }
  setTimeout(poll, 2500);
})();

(function () {
  var wrap = document.getElementById('topAdminMenu');
  var btn = document.getElementById('topAdminBtn');
  var drop = document.getElementById('topAdminDropdown');
  if (btn && drop) {
    btn.addEventListener('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      var open = drop.hidden;
      drop.hidden = !open;
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    document.addEventListener('click', function () {
      drop.hidden = true;
      btn.setAttribute('aria-expanded', 'false');
    });
    drop.addEventListener('click', function (e) { e.stopPropagation(); });
  }

  var modal = document.getElementById('loginAsModal');
  var openBtn = document.getElementById('topLoginAsBtn');
  var closeBtn = document.getElementById('loginAsClose');
  var qInput = document.getElementById('loginAsQ');
  var results = document.getElementById('loginAsResults');
  var form = document.getElementById('loginAsForm');
  var uid = document.getElementById('loginAsUserId');
  var timer = null;

  var catalog = null;
  var catalogKind = '';
  function loginKind() {
    return qInput ? (qInput.getAttribute('data-kind') || 'system') : 'system';
  }
  function applyLoginFilter() {
    var q = qInput ? (qInput.value || '').replace(/^\s+|\s+$/g, '').toLowerCase() : '';
    if (!catalog) return;
    if (q.length < 1) {
      renderAgents([]);
      return;
    }
    var out = [];
    for (var i = 0; i < catalog.length; i++) {
      var a = catalog[i];
      var blob = ((a.label || '') + ' ' + (a.username || '') + ' ' + (a.display_name || '')).toLowerCase();
      if (blob.indexOf(q) !== -1) out.push(a);
      if (out.length >= 20) break;
    }
    renderAgents(out);
  }
  function loadCatalog(cb) {
    var kind = loginKind();
    if (catalog && catalogKind === kind) {
      if (cb) cb();
      return;
    }
    var xhr = new XMLHttpRequest();
    xhr.open('GET', 'impersonate.php?action=search&ajax=1&preload=1&kind=' + encodeURIComponent(kind), true);
    xhr.onload = function () {
      var data = null;
      try { data = JSON.parse(xhr.responseText); } catch (e) {}
      catalog = (data && data.agents) ? data.agents : [];
      catalogKind = kind;
      if (cb) cb();
    };
    xhr.onerror = function () { if (cb) cb(); };
    xhr.send();
  }
  function showModal(on) {
    if (!modal) return;
    if (on && modal.parentNode !== document.body) {
      document.body.appendChild(modal);
    }
    modal.hidden = !on;
    if (on && qInput) {
      qInput.value = '';
      if (results) results.innerHTML = '';
      loadCatalog(function () {});
      setTimeout(function () { qInput.focus(); }, 50);
    }
  }
  if (openBtn) openBtn.addEventListener('click', function () {
    if (drop) drop.hidden = true;
    showModal(true);
  });
  if (closeBtn) closeBtn.addEventListener('click', function () { showModal(false); });
  if (modal) modal.addEventListener('click', function (e) {
    if (e.target === modal) showModal(false);
  });

  function renderAgents(list) {
    if (!results) return;
    results.innerHTML = '';
    if (!list || !list.length) {
      results.innerHTML = '<div class="meta">—</div>';
      return;
    }
    list.forEach(function (a) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'login-as-item';
      b.textContent = a.label || a.display_name || a.username;
      b.addEventListener('click', function () {
        if (results.getAttribute('data-busy') === '1') return;
        results.setAttribute('data-busy', '1');
        var picks = results.querySelectorAll('.login-as-item');
        for (var i = 0; i < picks.length; i++) picks[i].classList.remove('is-picked');
        b.classList.add('is-picked');
        if (window.appBusySet) window.appBusySet({ force: true });
        var csrfEl = form ? form.querySelector('input[name="csrf"]') : null;
        var body = new FormData();
        body.append('csrf', csrfEl ? csrfEl.value : '');
        body.append('action', 'start');
        body.append('user_id', String(a.id || 0));
        body.append('sas_id', String(a.sas_id || 0));
        body.append('ajax', '1');
        fetch('impersonate.php', { method: 'POST', body: body, credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (d) {
            if (d && d.ok) {
              window.location.href = d.redirect ? d.redirect : 'sas.php';
              return;
            }
            results.removeAttribute('data-busy');
            b.classList.remove('is-picked');
            if (window.appBusyDone) window.appBusyDone();
          })
          .catch(function () {
            results.removeAttribute('data-busy');
            b.classList.remove('is-picked');
            if (window.appBusyDone) window.appBusyDone();
          });
      });
      results.appendChild(b);
    });
  }

  if (qInput) {
    qInput.addEventListener('input', function () {
      clearTimeout(timer);
      if (catalog && catalogKind === loginKind()) {
        applyLoginFilter();
        return;
      }
      timer = setTimeout(function () { loadCatalog(applyLoginFilter); }, 40);
    });
  }
})();
</script>
<script>
(function () {
  var ring = document.getElementById('appRing');
  var veil = document.getElementById('appVeil');
  var arm = null;

  function pinToViewport(el) {
    if (el && el.parentNode !== document.body) {
      document.body.appendChild(el);
    }
  }
  function showWait(on) {
    if (!veil) return;
    if (on) pinToViewport(veil);
    veil.hidden = !on;
  }
  function showRing() {
    if (!ring) return;
    pinToViewport(veil);
    pinToViewport(ring);
    ring.style.top = '';
    ring.style.left = '';
    ring.style.right = '';
    ring.style.bottom = '';
    ring.style.inset = '';
    ring.style.margin = '';
    ring.style.transform = '';
    showWait(true);
    document.body.classList.add('is-skel');
    ring.hidden = false;
    ring.classList.remove('is-done');
    void ring.offsetWidth;
    ring.classList.add('is-on');
  }
  function hideRing() {
    if (arm) { clearTimeout(arm); arm = null; }
    showWait(false);
    document.body.classList.remove('is-skel');
    document.body.classList.remove('nav-pending');
    if (!ring) return;
    ring.classList.remove('is-on', 'is-done');
    ring.hidden = true;
  }
  function finishRing() {
    if (arm) { clearTimeout(arm); arm = null; }
    if (!ring || ring.hidden) {
      showWait(false);
      return;
    }
    ring.classList.remove('is-on');
    ring.classList.add('is-done');
    document.body.classList.remove('is-skel');
    setTimeout(function () {
      showWait(false);
      document.body.classList.remove('is-skel');
      if (!ring) return;
      ring.hidden = true;
      ring.classList.remove('is-done');
    }, 280);
  }
  function armRing() {
    if (arm || (ring && !ring.hidden)) return;
    arm = setTimeout(function () {
      arm = null;
      showRing();
    }, 450);
  }
  window.appBusySet = function (opt) {
    opt = opt || {};
    if (opt.force) { showRing(); return; }
    if (opt.soft || opt.mode === 'sync' || opt.mode === 'nav') return;
    armRing();
  };
  window.appBusyDone = function () { finishRing(); };

  function portalPageKey() {
    var page = (window.location.pathname || '').split('/').pop() || '';
    if (!page || page === 'albawaba') page = 'index.php';
    return page + (window.location.search || '') + (window.location.hash || '');
  }
  function portalScrollBox() {
    return document.querySelector('.nm-canvas') || document.querySelector('.dev-board-table') || document.querySelector('.main');
  }
  window.portalRememberReturn = function () {
    var box = portalScrollBox();
    var pack = {
      url: portalPageKey(),
      win: window.pageYOffset || document.documentElement.scrollTop || 0,
      box: box ? (box.scrollTop || 0) : 0,
      t: Date.now()
    };
    try { sessionStorage.setItem('suReturn_v1', JSON.stringify(pack)); } catch (eRem) {}
    return pack.url;
  };
  window.sasUserHref = function (username) {
    var back = window.portalRememberReturn();
    return 'sas_user.php?u=' + encodeURIComponent(username || '') + '&back=' + encodeURIComponent(back || '');
  };
  function portalRestoreReturn() {
    var pack = null;
    try { pack = JSON.parse(sessionStorage.getItem('suReturn_v1') || 'null'); } catch (eRest) { pack = null; }
    if (!pack || !pack.url) return;
    var here = portalPageKey();
    var want = String(pack.url || '');
    var hereBare = here.replace(/\.php(?=\?|#|$)/, '');
    var wantBare = want.replace(/\.php(?=\?|#|$)/, '');
    if (here !== want && hereBare !== wantBare) return;
    var apply = function () {
      if (pack.win) window.scrollTo(0, pack.win);
      var box = portalScrollBox();
      if (box && pack.box) box.scrollTop = pack.box;
    };
    apply();
    setTimeout(apply, 250);
    setTimeout(apply, 900);
  }
  portalRestoreReturn();
  window.addEventListener('pageshow', portalRestoreReturn);

  document.addEventListener('click', function (e) {
    var a = e.target && e.target.closest ? e.target.closest('a') : null;
    if (!a) return;
    if (a.hasAttribute('download') || a.getAttribute('data-no-wait') === '1') return;
    var href = a.getAttribute('href') || '';
    if (href.indexOf('sas_user') !== -1 && href.indexOf('back=') === -1) {
      var back = window.portalRememberReturn();
      href += (href.indexOf('?') >= 0 ? '&' : '?') + 'back=' + encodeURIComponent(back || '');
      a.setAttribute('href', href);
    }
    if (!href || href.charAt(0) === '#' || href.indexOf('javascript:') === 0 || href.indexOf('blob:') === 0) return;
    if (a.target && a.target !== '_self') return;
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button === 1) return;
    if (href.indexOf('logout.php') >= 0) return;
    try {
      var u = new URL(href, window.location.href);
      if (u.origin !== window.location.origin) return;
      if (u.pathname === window.location.pathname && u.search === window.location.search) return;
    } catch (err) { return; }
    navHold = Date.now();
    document.body.classList.add('nav-pending');
  }, true);
  var navHold = 0;
  document.addEventListener('submit', function (ev) {
    if (ev.defaultPrevented) return;
    var form = ev.target;
    if (!form || !form.getAttribute) return;
    if (form.getAttribute('data-no-wait') === '1') return;
    navHold = Date.now();
    var method = (form.getAttribute('method') || 'get').toLowerCase();
    if (method === 'get') {
      document.body.classList.add('nav-pending');
      return;
    }
    if (form.id === 'cardXferForm') showRing();
    else armRing();
  });
  window.addEventListener('pagehide', function () {
    if (navHold && (Date.now() - navHold) < 20000) return;
    finishRing();
  });
  window.addEventListener('pageshow', hideRing);

  (function () {
    var spinner = document.getElementById('ptrSpinner');
    var startY = 0;
    var pulling = false;
    var armed = false;
    function scrollTop() {
      return window.pageYOffset || document.documentElement.scrollTop || document.body.scrollTop || 0;
    }
    function setSpin(on) {
      if (!spinner) return;
      spinner.hidden = !on;
      spinner.classList.toggle('is-on', !!on);
    }
    document.addEventListener('touchstart', function (e) {
      if (window.innerWidth > 900) return;
      if (scrollTop() > 8) return;
      if (!e.touches || !e.touches.length) return;
      startY = e.touches[0].clientY;
      pulling = true;
      armed = false;
    }, { passive: true });
    document.addEventListener('touchmove', function (e) {
      if (!pulling) return;
      var y = e.touches && e.touches[0] ? e.touches[0].clientY : 0;
      var dy = y - startY;
      if (dy > 28 && scrollTop() <= 8) {
        setSpin(true);
        armed = dy > 72;
      }
    }, { passive: true });
    document.addEventListener('touchend', function () {
      if (!pulling) return;
      pulling = false;
      if (armed) {
        setSpin(true);
        window.location.reload();
        return;
      }
      setSpin(false);
    });
  })();

  (function () {
    var top = document.querySelector('.main-top');
    if (!top) return;
    function markHeight() {
      var h = top.offsetHeight || 64;
      document.documentElement.style.setProperty('--main-top-h', h + 'px');
    }
    markHeight();
    var lastWin = window.pageYOffset || 0;
    var topLock = 0;
    function onMove(y, prev) {
      if (Date.now() < topLock) return;
      markHeight();
      var hidden = document.body.classList.contains('top-away');
      if (!hidden && y > prev + 12 && y > 36) {
        document.body.classList.add('top-away');
        topLock = Date.now() + 400;
      } else if (hidden && (y < prev - 12 || y < 8)) {
        document.body.classList.remove('top-away');
        topLock = Date.now() + 400;
      }
    }
    window.addEventListener('scroll', function () {
      var y = window.pageYOffset || document.documentElement.scrollTop || 0;
      var prev = lastWin;
      lastWin = y;
      onMove(y, prev);
    }, { passive: true });
    var wraps = document.querySelectorAll('.table-wrap');
    for (var i = 0; i < wraps.length; i++) {
      (function (el) {
        var prev = el.scrollTop || 0;
        el.addEventListener('scroll', function () {
          var y = el.scrollTop || 0;
          var p = prev;
          prev = y;
          onMove(y, p);
        }, { passive: true });
      })(wraps[i]);
    }
  })();

  function placeAllToasts() {
    var nodes = document.querySelectorAll('.sas-toast');
    for (var i = 0; i < nodes.length; i++) {
      if (window.placeCornerToast) window.placeCornerToast(nodes[i]);
    }
  }
  placeAllToasts();
  window.addEventListener('resize', placeAllToasts);
  window.addEventListener('scroll', placeAllToasts, { passive: true });
  var toastBoxes = document.querySelectorAll('.table-wrap');
  for (var ti = 0; ti < toastBoxes.length; ti++) {
    toastBoxes[ti].addEventListener('scroll', placeAllToasts, { passive: true });
  }
  var toastNodes = document.querySelectorAll('.sas-toast:not(#sasSyncOkBanner)');
  for (var txi = 0; txi < toastNodes.length; txi++) {
    (function (toast) {
      var toastClosed = false;
      var closeToast = function () {
        if (toastClosed) return;
        toastClosed = true;
        toast.classList.add('is-out');
        setTimeout(function () {
          if (toast.parentNode) toast.parentNode.removeChild(toast);
          if (window.stackCornerToasts) window.stackCornerToasts();
        }, 560);
      };
      var xbtn = toast.querySelector('.sas-toast-x');
      if (xbtn) xbtn.addEventListener('click', function (ev) {
        if (ev && ev.stopPropagation) ev.stopPropagation();
        if (toast.getAttribute('data-card-seen') === '1') {
          try { fetch('cards.php?ajax=xfer_seen', { credentials: 'same-origin' }); } catch (e) {}
        }
        closeToast();
      });
      if (!toast.classList.contains('sas-toast-stay')) {
        toast.addEventListener('click', closeToast);
        setTimeout(closeToast, 3000);
      }
    })(toastNodes[txi]);
  }
})();
</script>
</body>
</html>
<?php
}
