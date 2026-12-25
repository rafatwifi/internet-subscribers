<?php

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** ثيم الواجهة لكل مستخدم: classic | glass */
function ui_theme_normalize($theme)
{
    $theme = strtolower(trim((string) $theme));
    return ($theme === 'glass') ? 'glass' : 'classic';
}

function ui_theme_current($pdo = null)
{
    if ($pdo && function_exists('admin_ui_prefs_load')) {
        $prefs = admin_ui_prefs_load($pdo);
        if (is_array($prefs) && isset($prefs['ui_theme'])) {
            return ui_theme_normalize($prefs['ui_theme']);
        }
    }
    if (!empty($_SESSION['ui_prefs']) && is_array($_SESSION['ui_prefs']) && isset($_SESSION['ui_prefs']['ui_theme'])) {
        return ui_theme_normalize($_SESSION['ui_prefs']['ui_theme']);
    }
    return 'classic';
}

/** اسم ملف خلفية الزجاج الخاصة بالمستخدم */
function ui_glass_bg_filename($prefs)
{
    if (!is_array($prefs) || empty($prefs['glass_bg'])) {
        return '';
    }
    $file = basename(str_replace('\\', '/', (string) $prefs['glass_bg']));
    if ($file === '' || $file === '.' || $file === '..') {
        return '';
    }
    if (!preg_match('/^glass-bg-\d+\.(jpe?g|png|gif|webp)$/i', $file)) {
        return '';
    }
    return $file;
}

/** رابط خلفية الزجاج: شخصي ثم صورة النظام ثم فارغ */
function ui_glass_bg_url($pdo = null, $settings = null)
{
    $prefs = array();
    if ($pdo && function_exists('admin_ui_prefs_load')) {
        $prefs = admin_ui_prefs_load($pdo);
    } elseif (!empty($_SESSION['ui_prefs']) && is_array($_SESSION['ui_prefs'])) {
        $prefs = $_SESSION['ui_prefs'];
    }
    $file = ui_glass_bg_filename($prefs);
    if ($file !== '') {
        $dir = function_exists('login_uploads_dir')
            ? login_uploads_dir()
            : (dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'uploads');
        $path = $dir . DIRECTORY_SEPARATOR . $file;
        if (is_file($path)) {
            $v = @filemtime($path);
            $base = function_exists('app_web_dir') ? app_web_dir() : '';
            return $base . 'uploads/' . rawurlencode($file) . ($v ? ('?v=' . (int) $v) : '');
        }
    }
    if (is_array($settings) && function_exists('login_bg_url') && function_exists('app_bg_mode') && app_bg_mode($settings) === 'image') {
        $sys = login_bg_url($settings);
        if ($sys !== '') {
            if ($sys[0] !== '/' && strpos($sys, 'uploads/') === 0 && function_exists('app_web_dir')) {
                return app_web_dir() . $sys;
            }
            return $sys;
        }
    }
    return '';
}

function ui_glass_bg_delete_files($userId)
{
    $userId = (int) $userId;
    if ($userId <= 0) {
        return;
    }
    $dir = function_exists('login_uploads_dir')
        ? login_uploads_dir()
        : (dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'uploads');
    if (!is_dir($dir)) {
        return;
    }
    $list = glob($dir . DIRECTORY_SEPARATOR . 'glass-bg-' . $userId . '.*');
    if (!is_array($list)) {
        return;
    }
    foreach ($list as $old) {
        if (is_file($old)) {
            @unlink($old);
        }
    }
}

function ui_glass_bg_store_upload($fileInfo, $userId, &$failReason = null)
{
    $failReason = '';
    $userId = (int) $userId;
    if ($userId <= 0) {
        $failReason = 'user';
        return false;
    }
    if (!is_array($fileInfo) || empty($fileInfo['tmp_name'])) {
        $failReason = 'no_file';
        return false;
    }
    if (!is_uploaded_file($fileInfo['tmp_name'])) {
        $failReason = 'upload';
        return false;
    }
    if (!empty($fileInfo['error']) && (int) $fileInfo['error'] !== 0) {
        $err = (int) $fileInfo['error'];
        if ($err === 1 || $err === 2) {
            $failReason = 'size';
        } else {
            $failReason = 'php_' . $err;
        }
        return false;
    }
    $maxBytes = 8 * 1024 * 1024;
    if (function_exists('ini_get')) {
        $ini = trim((string) ini_get('upload_max_filesize'));
        if ($ini !== '') {
            $unit = strtolower(substr($ini, -1));
            $num = (float) $ini;
            $mul = 1;
            if ($unit === 'g') {
                $mul = 1024 * 1024 * 1024;
            } elseif ($unit === 'm') {
                $mul = 1024 * 1024;
            } elseif ($unit === 'k') {
                $mul = 1024;
            }
            $iniBytes = (int) ($num * $mul);
            if ($iniBytes > 0 && $iniBytes < $maxBytes) {
                $maxBytes = $iniBytes;
            }
        }
    }
    if ((int) $fileInfo['size'] > $maxBytes) {
        $failReason = 'size';
        return false;
    }
    $info = @getimagesize($fileInfo['tmp_name']);
    $map = array(
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_GIF => 'gif',
    );
    if (defined('IMAGETYPE_WEBP')) {
        $map[IMAGETYPE_WEBP] = 'webp';
    }
    $ext = '';
    if (is_array($info) && !empty($info[2]) && isset($map[(int) $info[2]])) {
        $ext = $map[(int) $info[2]];
    } else {
        $orig = isset($fileInfo['name']) ? strtolower((string) $fileInfo['name']) : '';
        if (preg_match('/\.(jpe?g)$/', $orig)) {
            $ext = 'jpg';
        } elseif (preg_match('/\.png$/', $orig)) {
            $ext = 'png';
        } elseif (preg_match('/\.gif$/', $orig)) {
            $ext = 'gif';
        } elseif (preg_match('/\.webp$/', $orig)) {
            $ext = 'webp';
        }
    }
    if ($ext === '') {
        $failReason = 'type';
        return false;
    }
    $dir = function_exists('login_uploads_dir')
        ? login_uploads_dir()
        : (dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'uploads');
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        $failReason = 'mkdir';
        return false;
    }
    if (!is_writable($dir)) {
        @chmod($dir, 0755);
    }
    if (!is_writable($dir)) {
        $failReason = 'writable';
        return false;
    }
    ui_glass_bg_delete_files($userId);
    $name = 'glass-bg-' . $userId . '.' . $ext;
    $dest = $dir . DIRECTORY_SEPARATOR . $name;
    if (!@move_uploaded_file($fileInfo['tmp_name'], $dest)) {
        if (!@copy($fileInfo['tmp_name'], $dest)) {
            $failReason = 'move';
            return false;
        }
        @unlink($fileInfo['tmp_name']);
    }
    @chmod($dest, 0644);
    return $name;
}

/** مجلد الواجهة على الويب مثل /albawaba/ — لروابط uploads/assets الثابتة */
function app_web_dir()
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $script = isset($_SERVER['SCRIPT_NAME']) ? str_replace('\\', '/', (string) $_SERVER['SCRIPT_NAME']) : '';
    $dir = str_replace('\\', '/', dirname($script));
    if ($dir === '/' || $dir === '\\' || $dir === '.' || $dir === '') {
        $cached = '/';
    } else {
        $cached = rtrim($dir, '/') . '/';
    }
    return $cached;
}

function app_public_url($path)
{
    $path = (string) $path;
    if ($path === '' || preg_match('#^[a-z][a-z0-9+\-.]*:#i', $path) || strpos($path, '//') === 0) {
        return $path;
    }
    $tail = '';
    $cut = strcspn($path, '?#');
    if ($cut < strlen($path)) {
        $tail = substr($path, $cut);
        $path = substr($path, 0, $cut);
    }
    if (strlen($path) >= 9 && substr($path, -9) === 'index.php') {
        $path = substr($path, 0, -9);
        if ($path === '') {
            $path = './';
        }
    } elseif (strlen($path) >= 4 && substr($path, -4) === '.php') {
        $path = substr($path, 0, -4);
    }
    return $path . $tail;
}

function redirect($path)
{
    header('Location: ' . app_public_url($path));
    exit;
}

function portal_safe_back_url($raw, $fallback = 'sas.php')
{
    $raw = trim((string) $raw);
    if ($raw === '') {
        return $fallback;
    }
    if (preg_match('#^https?://#i', $raw)) {
        $parts = parse_url($raw);
        $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
        $here = isset($_SERVER['HTTP_HOST']) ? strtolower((string) $_SERVER['HTTP_HOST']) : '';
        $here = preg_replace('/:\\d+$/', '', $here);
        if ($host === '' || ($here !== '' && $host !== $here)) {
            return $fallback;
        }
        $path = isset($parts['path']) ? (string) $parts['path'] : '';
        $raw = basename($path);
        if (!empty($parts['query'])) {
            $raw .= '?' . $parts['query'];
        }
        if (!empty($parts['fragment'])) {
            $raw .= '#' . $parts['fragment'];
        }
    }
    $raw = ltrim($raw, '/');
    if (strpos($raw, 'albawaba/') === 0) {
        $raw = substr($raw, 9);
    }
    if (!preg_match('/^[A-Za-z0-9_\\-]+(?:\\.php)?(?:\\?[A-Za-z0-9_\\-\\.\\=&%:@+]*)?(?:#[A-Za-z0-9_\\-]+)?$/', $raw)) {
        return $fallback;
    }
    $page = strtolower((string) preg_replace('/[\\?#].*$/', '', $raw));
    if ($page === 'sas_user' || $page === 'sas_user.php' || $page === 'login' || $page === 'login.php' || $page === 'logout' || $page === 'logout.php') {
        return $fallback;
    }
    return $raw;
}

/** يرد للمتصفح فوراً ويكمل الشغل حتى لو انسكر التلفون */
function app_detach_client()
{
    ignore_user_abort(true);
    $GLOBALS['app_detached'] = 1;
    if (function_exists('set_time_limit')) {
        @set_time_limit(0);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
}

function app_finish_and_continue($path)
{
    app_detach_client();
    if (!headers_sent()) {
        header('Location: ' . app_public_url($path));
        header('Content-Length: 0');
        header('Connection: close');
    }
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        @flush();
    }
}

function app_finish_json($ok, $message, $extra = array())
{
    app_detach_client();
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Connection: close');
        header('Cache-Control: no-store');
    }
    $payload = array('ok' => (bool) $ok, 'message' => (string) $message, 'background' => 1);
    if (is_array($extra)) {
        foreach ($extra as $k => $v) {
            $payload[$k] = $v;
        }
    }
    echo json_encode($payload);
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        @flush();
    }
}

function flash($type, $message, $sticky = false)
{
    $_SESSION['flash'] = array(
        'type' => $type,
        'message' => $message,
        'sticky' => $sticky ? 1 : 0,
    );
    if (session_status() !== PHP_SESSION_ACTIVE && function_exists('app_session_touch')) {
        app_session_touch();
    }
}

function get_flash()
{
    if (!isset($_SESSION['flash'])) {
        return null;
    }
    $flash = $_SESSION['flash'];
    $wasOpen = (session_status() === PHP_SESSION_ACTIVE);
    if (!$wasOpen && function_exists('app_session_reopen')) {
        app_session_reopen();
    }
    unset($_SESSION['flash']);
    if (!$wasOpen && function_exists('app_session_close')) {
        app_session_close();
    }
    return $flash;
}

/** حرّر قفل جلسة PHP حتى لا تنتظر صفحات التنقّل طلبات أجاكس طويلة */
function app_schema_fresh($name, $seconds = 3600)
{
    $name = preg_replace('/[^a-z0-9_]/', '', (string) $name);
    if ($name === '') {
        return false;
    }
    $path = dirname(__DIR__) . '/storage/cache/schema_' . $name . '.txt';
    return is_file($path) && (time() - (int) @filemtime($path)) < (int) $seconds;
}

function app_schema_touch($name)
{
    $name = preg_replace('/[^a-z0-9_]/', '', (string) $name);
    if ($name === '') {
        return;
    }
    $dir = dirname(__DIR__) . '/storage/cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    @touch($dir . '/schema_' . $name . '.txt');
}

function app_session_close()
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        $GLOBALS['app_session_snapshot'] = $_SESSION;
        @session_write_close();
    }
}

/** طبّق بس المفاتيح اللي تغيّرت بعد إغلاق الجلسة، وخلّي تحديث التاب الثاني */
function app_session_apply_pending($pending)
{
    if (!is_array($pending)) {
        $pending = array();
    }
    $snap = (isset($GLOBALS['app_session_snapshot']) && is_array($GLOBALS['app_session_snapshot']))
        ? $GLOBALS['app_session_snapshot']
        : null;
    if ($snap === null) {
        foreach ($pending as $k => $v) {
            $_SESSION[$k] = $v;
        }
        return;
    }
    foreach ($snap as $k => $v) {
        if (!array_key_exists($k, $pending)) {
            unset($_SESSION[$k]);
        }
    }
    foreach ($pending as $k => $v) {
        if (!array_key_exists($k, $snap) || $snap[$k] !== $v) {
            $_SESSION[$k] = $v;
        }
    }
}

/** أعد فتح الجلسة واحتفظ بتعديلات الذاكرة حتى تنحفظ */
function app_session_reopen()
{
    if (!empty($GLOBALS['app_detached'])) {
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $pending = (isset($_SESSION) && is_array($_SESSION)) ? $_SESSION : array();
    if (function_exists('app_session_start')) {
        app_session_start();
    } elseif (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        app_session_apply_pending($pending);
    }
}

/** احفظ تعديلات الجلسة ثم اترك القفل فوراً */
function app_session_touch()
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    app_session_reopen();
    app_session_close();
}

function money_format_iqd($amount, $currency = 'د.ع')
{
    return number_format((float) $amount, 0, '.', ',') . ' ' . $currency;
}

function normalize_phone($phone)
{
    $phone = preg_replace('/\D+/', '', (string) $phone);
    if ($phone === null) {
        $phone = '';
    }

    if (strpos($phone, '07') === 0 && strlen($phone) === 11) {
        $phone = '964' . substr($phone, 1);
    }
    if (strpos($phone, '7') === 0 && strlen($phone) === 10) {
        $phone = '964' . $phone;
    }
    return $phone;
}

/** رقم وهمي/فارغ (مثل 964000000000 اللي يظهر 00000000) */
function phone_is_placeholder($phone)
{
    $d = preg_replace('/\D+/', '', (string) $phone);
    if ($d === null || $d === '') {
        return true;
    }
    if ($d === '964000000000' || $d === '0000000000' || $d === '00000000000' || $d === '00000000') {
        return true;
    }
    if (preg_match('/^(964)?0+$/', $d)) {
        return true;
    }
    return false;
}

/** أول رقم صالح من قائمة مرشحين */
function phone_first_valid($candidates)
{
    if (!is_array($candidates)) {
        $candidates = array($candidates);
    }
    foreach ($candidates as $p) {
        $p = trim((string) $p);
        if ($p === '' || phone_is_placeholder($p)) {
            continue;
        }
        return $p;
    }
    return '';
}

function format_phone_display($phone)
{
    if (function_exists('phone_is_placeholder') && phone_is_placeholder($phone)) {
        return '—';
    }
    $p = preg_replace('/\D+/', '', (string) $phone);
    if ($p === null) {
        $p = '';
    }
    if (strpos($p, '964') === 0 && strlen($p) >= 12) {
        return '0' . substr($p, 3);
    }
    return (string) $phone;
}

function add_one_month($dateYmd)
{
    $ts = strtotime($dateYmd . ' +1 month');
    if ($ts === false) {
        return $dateYmd;
    }
    return date('Y-m-d', $ts);
}

/**
 * مدة الاشتراك: days_30 | calendar_month | sas
 */
function subscription_period_normalize($mode)
{
    $mode = (string) $mode;
    if ($mode === 'calendar_month' || $mode === 'sas') {
        return $mode;
    }
    return 'days_30';
}

function subscription_period_mode($config = null)
{
    if ($config === null && isset($GLOBALS['config'])) {
        $config = $GLOBALS['config'];
    }
    $mode = 'days_30';
    if (is_array($config) && isset($config['subscription_period_mode'])) {
        $mode = (string) $config['subscription_period_mode'];
    }
    return subscription_period_normalize($mode);
}

/** تاريخ نهاية الاشتراك الافتراضي من تاريخ البداية */
function subscription_period_end($startDate, $config = null)
{
    $startDate = (string) $startDate;
    if ($startDate === '' || strtotime($startDate) === false) {
        $startDate = date('Y-m-d');
    }
    if (subscription_period_mode($config) === 'calendar_month') {
        return add_one_month($startDate);
    }
    // 30 يوم ثابت: 30-7 → 29-8
    return date('Y-m-d', strtotime($startDate . ' +30 days'));
}

/** عدد الأيام بين البداية والنهاية حسب وضع النظام */
function subscription_period_default_days($startDate, $config = null)
{
    $start = strtotime((string) $startDate);
    $end = strtotime(subscription_period_end($startDate, $config));
    if ($start === false || $end === false) {
        return 30;
    }
    return max(0, (int) round(($end - $start) / 86400));
}

function csrf_token()
{
    if (!empty($_SESSION['csrf'])) {
        return $_SESSION['csrf'];
    }
    $wasOpen = (session_status() === PHP_SESSION_ACTIVE);
    if (!$wasOpen && function_exists('app_session_reopen')) {
        app_session_reopen();
    }
    if (empty($_SESSION['csrf'])) {
        if (function_exists('random_bytes')) {
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
        } else {
            $_SESSION['csrf'] = md5(uniqid((string) mt_rand(), true));
        }
    }
    $token = $_SESSION['csrf'];
    if (!$wasOpen && function_exists('app_session_close')) {
        app_session_close();
    }
    return $token;
}

function verify_csrf($token)
{
    return is_string($token)
        && isset($_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], $token);
}

function post($key, $default = null)
{
    return isset($_POST[$key]) ? trim((string) $_POST[$key]) : $default;
}

function arabic_month_label($ym)
{
    $parts = explode('-', $ym);
    $y = isset($parts[0]) ? $parts[0] : '';
    $m = isset($parts[1]) ? $parts[1] : '';
    $months = array(
        '01' => 'كانون الثاني', '02' => 'شباط', '03' => 'آذار',
        '04' => 'نيسان', '05' => 'أيار', '06' => 'حزيران',
        '07' => 'تموز', '08' => 'آب', '09' => 'أيلول',
        '10' => 'تشرين الأول', '11' => 'تشرين الثاني', '12' => 'كانون الأول',
    );
    $monthName = isset($months[$m]) ? $months[$m] : $m;
    return $monthName . ' ' . $y;
}

/**
 * تسمية شهر للقوائم: 1-1-2026 / 1-2-2026 (اليوم-الشهر-السنة)
 * السنة تتبع شهر الخيار نفسه (تتغير تلقائياً مع مرور السنين)
 */
function month_ym_label_numeric($ym)
{
    $parts = explode('-', (string) $ym);
    $y = isset($parts[0]) && preg_match('/^\d{4}$/', $parts[0]) ? $parts[0] : date('Y');
    $m = isset($parts[1]) ? (int) $parts[1] : (int) date('n');
    if ($m < 1) {
        $m = 1;
    }
    if ($m > 12) {
        $m = 12;
    }
    return '1-' . $m . '-' . $y;
}

/**
 * خيارات الأشهر (للتوافق) — مجمّعة بالسنة
 */
function month_ym_options_html($selected = '', $monthsBack = 11, $monthsFwd = 2)
{
    $selected = trim((string) $selected);
    if ($selected === '') {
        $selected = date('Y-m');
    }
    $byYear = array();
    for ($i = -$monthsBack; $i <= $monthsFwd; $i++) {
        $ts = strtotime(date('Y-m-01') . ' ' . ($i >= 0 ? '+' : '') . $i . ' month');
        if ($ts === false) {
            continue;
        }
        $ym = date('Y-m', $ts);
        $y = date('Y', $ts);
        if (!isset($byYear[$y])) {
            $byYear[$y] = array();
        }
        $byYear[$y][] = $ym;
    }
    $html = '';
    foreach ($byYear as $y => $months) {
        $html .= '<optgroup label="' . htmlspecialchars((string) $y, ENT_QUOTES, 'UTF-8') . '">';
        foreach ($months as $ym) {
            $label = month_ym_label_numeric($ym);
            $sel = ($ym === $selected) ? ' selected' : '';
            $html .= '<option value="' . htmlspecialchars($ym, ENT_QUOTES, 'UTF-8') . '"' . $sel . '>'
                . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</option>';
        }
        $html .= '</optgroup>';
    }
    return $html;
}

/**
 * اختيار شهر مضغوط: شهر + سنة (ما يملأ الشاشة)
 * القيمة المخفية Y-m بنفس اسم الحقل
 */
function month_ym_picker_html($name = 'debt_month[]', $selected = '')
{
    $selected = trim((string) $selected);
    if ($selected === '' || !preg_match('/^\d{4}-\d{1,2}$/', $selected)) {
        $selected = date('Y-m');
    }
    $parts = explode('-', $selected);
    $year = (int) $parts[0];
    $month = (int) $parts[1];
    if ($month < 1) {
        $month = 1;
    }
    if ($month > 12) {
        $month = 12;
    }
    $curY = (int) date('Y');
    $years = array();
    for ($y = $curY - 1; $y <= $curY + 1; $y++) {
        $years[] = $y;
    }
    if (!in_array($year, $years, true)) {
        $years[] = $year;
        sort($years);
    }
    $ymVal = $year . '-' . str_pad((string) $month, 2, '0', STR_PAD_LEFT);
    $html = '<div class="ym-picker">';
    $html .= '<select class="ym-month" aria-label="month">';
    for ($m = 1; $m <= 12; $m++) {
        $lab = '1-' . $m . '-' . $year;
        $sel = ($m === $month) ? ' selected' : '';
        $html .= '<option value="' . $m . '"' . $sel . '>' . htmlspecialchars($lab, ENT_QUOTES, 'UTF-8') . '</option>';
    }
    $html .= '</select>';
    $html .= '<select class="ym-year" aria-label="year">';
    foreach ($years as $y) {
        $sel = ((int) $y === $year) ? ' selected' : '';
        $html .= '<option value="' . (int) $y . '"' . $sel . '>' . (int) $y . '</option>';
    }
    $html .= '</select>';
    $html .= '<input type="hidden" class="ym-value" name="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '" value="'
        . htmlspecialchars($ymVal, ENT_QUOTES, 'UTF-8') . '">';
    $html .= '</div>';
    return $html;
}

function month_short_label($ym, $shortOnly = false)
{
    $ym = trim((string) $ym);
    if ($ym === '') {
        $lang = isset($GLOBALS['lang']) ? $GLOBALS['lang'] : 'ar';
        return $lang === 'en' ? 'Item' : 'غرض';
    }
    // ليس شهر تقويمي (مثل غرض / راوتر)
    if (!preg_match('/^\d{4}-\d{1,2}$/', $ym)) {
        return $ym;
    }
    $parts = explode('-', $ym);
    $y = isset($parts[0]) ? $parts[0] : date('Y');
    $m = isset($parts[1]) ? (int) $parts[1] : (int) date('n');
    if ($m < 1) {
        $m = 1;
    }
    if ($m > 12) {
        $m = 12;
    }
    $lang = isset($GLOBALS['lang']) ? $GLOBALS['lang'] : 'ar';
    if ($lang === 'en') {
        $label = 'M' . $m;
    } else {
        $label = 'ش' . $m;
    }
    if ($shortOnly) {
        return $label;
    }
    return $label . ' ' . $y;
}

function tpl_money_number($text)
{
    $text = str_replace(',', '', (string) $text);
    if (!preg_match('/-?\d+(?:\.\d+)?/', $text, $m)) {
        return null;
    }
    return (float) $m[0];
}

function tpl_fill($template, $vars)
{
    $out = (string) $template;
    if (preg_match_all('/\{[A-Za-z0-9_]+\}(?:\s*\+\s*\{[A-Za-z0-9_]+\})+/', $out, $found)) {
        foreach ($found[0] as $expr) {
            preg_match_all('/\{([A-Za-z0-9_]+)\}/', $expr, $keys);
            $sum = 0.0;
            $ok = true;
            $cur = 'د.ع';
            foreach ($keys[1] as $key) {
                if (!isset($vars[$key])) {
                    $ok = false;
                    break;
                }
                $raw = (string) $vars[$key];
                $num = tpl_money_number($raw);
                if ($num === null) {
                    $ok = false;
                    break;
                }
                $sum += $num;
                if (preg_match('/د\.ع|IQD|USD/u', $raw, $c)) {
                    $cur = $c[0];
                }
            }
            if ($ok) {
                $out = str_replace($expr, money_format_iqd($sum, $cur), $out);
            }
        }
    }
    foreach ($vars as $k => $v) {
        if (strpos((string) $k, '__') === 0) {
            continue;
        }
        $out = str_replace(array('{' . $k . '}', '$' . $k), (string) $v, $out);
    }
    if (function_exists('portal_setup_apply_text')) {
        $out = portal_setup_apply_text($out);
    }
    return $out;
}

function subscription_days_info($startDate, $endDate)
{
    $today = strtotime(date('Y-m-d'));
    $start = strtotime($startDate);
    $end = strtotime($endDate);
    if ($start === false || $end === false) {
        return array('total' => 30, 'left' => 0, 'pct' => 0);
    }
    if ($end < $start) {
        // نهاية قبل البداية: اعتبر المتبقي سالباً من اليوم
        $left = (int) ceil(($end - $today) / 86400);
        return array('total' => 30, 'left' => $left, 'pct' => 0);
    }
    $total = max(1, (int) round(($end - $start) / 86400));
    $left = (int) ceil(($end - $today) / 86400);
    // لا نقصّر السالب إلى 0 — نعرض كم يوم منتهي
    if ($left > $total) {
        $left = $total;
    }
    $pct = ($left <= 0) ? 0 : (int) round(($left / $total) * 100);
    return array('total' => $total, 'left' => $left, 'pct' => $pct);
}

function export_csv($filename, $headers, $rows)
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, $headers);
    foreach ($rows as $row) {
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

/** ملف يفتحه إكسل (HTML table + .xls) بدون مكتبات. */
function export_excel_html($filename, $headers, $rows)
{
    $filename = preg_replace('/[^A-Za-z0-9._\-\x{0600}-\x{06FF}]+/u', '_', (string) $filename);
    if ($filename === '') {
        $filename = 'export.xls';
    }
    if (!preg_match('/\.xls$/i', $filename)) {
        $filename .= '.xls';
    }
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    echo "\xEF\xBB\xBF";
    echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel">';
    echo '<head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>';
    echo '<table border="1" cellspacing="0" cellpadding="4">';
    echo '<tr>';
    foreach ($headers as $h) {
        echo '<th style="background:#eef2f6;font-weight:700">' . htmlspecialchars((string) $h, ENT_QUOTES, 'UTF-8') . '</th>';
    }
    echo '</tr>';
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        echo '<tr>';
        foreach ($row as $cell) {
            $t = (string) $cell;
            $style = '';
            if ($t !== '' && preg_match('/^[=+\-@]/', $t)) {
                $t = "'" . $t;
            }
            if ($t !== '' && preg_match('/^[0-9+\-].*$/', $t)) {
                $style = ' style="mso-number-format:\'\\@\'"';
            }
            echo '<td' . $style . '>' . htmlspecialchars($t, ENT_QUOTES, 'UTF-8') . '</td>';
        }
        echo '</tr>';
    }
    echo '</table></body></html>';
    exit;
}

/** تصدير مشتركين الساس: بدون أب، أو عنده وكلاء تحته. */
function sas_may_export_excel($pdo)
{
    if (!function_exists('current_admin')) {
        return false;
    }
    $me = current_admin();
    $uid = $me ? (int) $me['id'] : 0;
    if ($uid <= 0 || !$pdo) {
        return false;
    }
    $boss = 0;
    if (function_exists('account_user_boss_id')) {
        $boss = (int) account_user_boss_id($pdo, $uid);
    } elseif (function_exists('account_viewer_parent_id')) {
        $boss = (int) account_viewer_parent_id($pdo);
    }
    if ($boss <= 0) {
        return true;
    }
    if (function_exists('account_viewer_has_downline') && account_viewer_has_downline($pdo, $uid)) {
        return true;
    }
    if (function_exists('account_has_card_downline') && account_has_card_downline($pdo, $uid)) {
        return true;
    }
    return false;
}

function message_type_base($type)
{
    return preg_replace('/(_retry)+$/', '', (string) $type);
}

function message_type_title($type)
{
    $lang = isset($GLOBALS['lang']) ? $GLOBALS['lang'] : 'ar';
    $en = ($lang === 'en');
    $map = array(
        'payment' => $en ? 'payment notice' : 'إشعار تسديد',
        'reminder_debt' => $en ? 'debt notice' : 'إشعار بالدين',
        'reminder_manual' => $en ? 'debt notice' : 'إشعار بالدين',
        'bulk_debt' => $en ? 'debt notice' : 'إشعار بالدين',
        'debt_created' => $en ? 'new debt notice' : 'إشعار إضافة دين',
        'activation' => $en ? 'activation notice' : 'إشعار تفعيل',
        'plus_day' => $en ? 'trial days added' : 'اضافة ايام تجريبية',
        'rental_fee' => $en ? 'rental fee notice' : 'إشعار إيجار جهاز',
        'rental_return' => $en ? 'device return request' : 'طلب استرجاع جهاز',
        'bulk_filter' => $en ? 'expiry notice' : 'تنبيه قرب الانتهاء',
        'remind_days' => $en ? 'days left notice' : 'إشعار الأيام المتبقية',
        'unpaid_overdue' => $en ? 'unpaid warning' : 'تنبيه تسديد/قطع',
        'bulk_overdue' => $en ? 'unpaid warning' : 'تنبيه تسديد/قطع',
        'expiry_auto' => $en ? 'expiry reminder' : 'تذكير قرب الانتهاء',
        'reminder_auto' => $en ? 'auto debt reminder' : 'تذكير دين تلقائي',
        'text' => $en ? 'message' : 'رسالة',
        'card_transfer' => $en ? 'card transfer' : 'تحويل كروت',
        'card_pull' => $en ? 'card pull' : 'سحب كروت',
        'card_payment' => $en ? 'card payment' : 'تسديد كروت',
        'card_debt_remind' => $en ? 'card debt reminder' : 'تذكير دين كروت',
        'card_return' => $en ? 'card return' : 'استرجاع كروت',
        'agent_welcome' => $en ? 'portal welcome' : 'ترحيب مستخدم البوابة',
        'agent_approved' => $en ? 'portal approval' : 'موافقة مستخدم البوابة',
        'agent_renew' => $en ? 'portal renewal' : 'تجديد اشتراك البوابة',
        'membership_joined' => $en ? 'new membership' : 'عضوية جديدة',
    );
    $type = message_type_base($type);
    return isset($map[$type]) ? $map[$type] : ($en ? 'message' : 'رسالة');
}

function message_extract_amount_text($body)
{
    $body = (string) $body;
    if (preg_match('/([\d]{1,3}(?:[,\s][\d]{3})+|\d{4,})(?:\s*(?:د\.ع|دينار))?/u', $body, $m)) {
        return trim(str_replace(' ', '', $m[1]));
    }
    return '';
}

function message_extract_month_text($body)
{
    $body = (string) $body;
    if (preg_match('/ش\s*([0-9]{1,2})/u', $body, $m)) {
        return 'ش' . (int) $m[1];
    }
    if (preg_match('/عن(?:\s*شهر)?[:\s]+([^\n\r]+)/u', $body, $m)) {
        $t = trim($m[1]);
        if ($t !== '') {
            return $t;
        }
    }
    return '';
}

/**
 * ملخص مختصر لحالة الرسالة
 * مثال: تم إرسال إشعار بالدين بمبلغ 35,000 عن ش9
 */
function message_short_summary($type, $body, $success = true)
{
    $lang = isset($GLOBALS['lang']) ? $GLOBALS['lang'] : 'ar';
    $en = ($lang === 'en');
    $title = message_type_title($type);
    if (!$success) {
        return $en
            ? ('Failed to send ' . $title)
            : ('فشل إرسال ' . $title);
    }
    $amount = message_extract_amount_text($body);
    $month = message_extract_month_text($body);
    if ($en) {
        $out = 'Sent ' . $title;
        if ($amount !== '') {
            $out .= ' amount ' . $amount;
        }
        if ($month !== '') {
            $out .= ' for ' . $month;
        }
        return $out;
    }
    $out = 'تم إرسال ' . $title;
    if ($amount !== '') {
        $out .= ' بمبلغ ' . $amount;
    }
    if ($month !== '') {
        $out .= ' عن ' . $month;
    }
    return $out;
}

/**
 * ضبط الأيام المتبقية للمشترك.
 * إن وُجد اشتراك يحدّث end_date، وإلا ينشئ اشتراكاً نشطاً من الباقة بدون فاتورة (نقل دفتر).
 * يرجع: array(ok, message)
 */
function apply_subscriber_days_left($pdo, $subscriberId, $days, $planId = 0)
{
    $subscriberId = (int) $subscriberId;
    $days = (int) $days;
    $planId = (int) $planId;
    if ($subscriberId <= 0) {
        return array(false, 'مشترك غير صالح');
    }
    if ($days < 0) {
        return array(false, 'عدد الأيام غير صالح');
    }
    if ($days > 3650) {
        $days = 3650;
    }
    $endDate = date('Y-m-d', strtotime('+' . $days . ' days'));

    $st = $pdo->prepare(
        'SELECT * FROM subscriptions
         WHERE subscriber_id = :sid AND status = "active" AND end_date >= CURDATE()
         ORDER BY id DESC LIMIT 1'
    );
    $st->execute(array(':sid' => $subscriberId));
    $activeSub = $st->fetch();
    if (!$activeSub) {
        $st = $pdo->prepare(
            'SELECT * FROM subscriptions WHERE subscriber_id = :sid ORDER BY id DESC LIMIT 1'
        );
        $st->execute(array(':sid' => $subscriberId));
        $activeSub = $st->fetch();
    }

    if ($activeSub) {
        $oldEnd = $activeSub['end_date'];
        $newStatus = $days > 0 ? 'active' : 'expired';
        $pdo->prepare(
            'UPDATE subscriptions SET end_date = :end, status = :st WHERE id = :id AND subscriber_id = :sid'
        )->execute(array(
            ':end' => $endDate,
            ':st' => $newStatus,
            ':id' => (int) $activeSub['id'],
            ':sid' => $subscriberId,
        ));
        if (function_exists('activity_log')) {
            activity_log(
                $pdo,
                $subscriberId,
                'subscription',
                (int) $activeSub['id'],
                'update',
                'تعديل الأيام المتبقية: ' . $days,
                'الانتهاء: ' . $oldEnd . ' ← ' . $endDate
            );
        }
        return array(true, 'تم ضبط الأيام المتبقية: ' . $days);
    }

    if ($planId <= 0) {
        return array(false, 'اختر الباقة لتسجيل الأيام من الدفتر');
    }
    $planStmt = $pdo->prepare('SELECT * FROM service_plans WHERE id = :id AND is_active = 1');
    $planStmt->execute(array(':id' => $planId));
    $plan = $planStmt->fetch();
    if (!$plan) {
        return array(false, 'الباقة غير موجودة');
    }
    $startDate = date('Y-m-d');
    $costPrice = isset($plan['cost_price']) ? (float) $plan['cost_price'] : 0;
    $monthlySaved = (float) $plan['monthly_price'];
    if (function_exists('current_admin') && function_exists('account_package_rates')) {
        $priceMe = current_admin();
        $priceUid = $priceMe ? (int) $priceMe['id'] : 0;
        $sasPid = isset($plan['sas_profile_id']) ? (int) $plan['sas_profile_id'] : 0;
        $rates = account_package_rates($pdo, $priceUid, $plan['name'], $sasPid);
        if (!empty($rates['found'])) {
            $costPrice = (float) $rates['cost'];
            $monthlySaved = (float) $rates['retail'] > 0 ? (float) $rates['retail'] : $costPrice;
        }
    }
    $newStatus = $days > 0 ? 'active' : 'expired';
    $pdo->prepare(
        'INSERT INTO subscriptions
        (subscriber_id, service_name, monthly_price, cost_price, start_date, end_date, status, activation_msg_sent)
        VALUES
        (:subscriber_id, :service_name, :monthly_price, :cost_price, :start_date, :end_date, :status, 0)'
    )->execute(array(
        ':subscriber_id' => $subscriberId,
        ':service_name' => $plan['name'],
        ':monthly_price' => $monthlySaved,
        ':cost_price' => $costPrice,
        ':start_date' => $startDate,
        ':end_date' => $endDate,
        ':status' => $newStatus,
    ));
    $newId = (int) $pdo->lastInsertId();
    if ($monthlySaved > 0 && function_exists('account_record_activation_profit')) {
        $sasPidProfit = isset($plan['sas_profile_id']) ? (int) $plan['sas_profile_id'] : 0;
        account_record_activation_profit($pdo, $newId, $subscriberId, $plan['name'], $sasPidProfit, $monthlySaved);
    }
    if (function_exists('activity_log')) {
        activity_log(
            $pdo,
            $subscriberId,
            'subscription',
            $newId,
            'create',
            'نقل من الدفتر — أيام متبقية: ' . $days,
            'الباقة: ' . $plan['name'] . "\nمن: " . $startDate . "\nإلى: " . $endDate . "\nبدون فاتورة جديدة"
        );
    }
    return array(true, 'تم تسجيل الأيام من الدفتر: ' . $days . ' (بدون فاتورة)');
}

/** السماح بتكرار رقم الهاتف (اشتراكان لنفس الرقم / نفس العائلة). */
function ensure_phone_not_unique($pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $idx = $pdo->query("SHOW INDEX FROM subscribers WHERE Key_name = 'uq_phone'")->fetch();
        if ($idx) {
            $pdo->exec('ALTER TABLE subscribers DROP INDEX uq_phone');
        }
    } catch (Exception $e) {
        // تجاهل
    }
}

/** توحيد كتابة الاسم قبل الحفظ/المقارنة */
function normalize_subscriber_name($name)
{
    $name = trim((string) $name);
    $name = preg_replace('/\s+/u', ' ', $name);
    return $name === null ? '' : $name;
}

/** هل الاسم مستخدم لمشترك آخر؟ */
function subscriber_name_taken($pdo, $name, $excludeId = 0)
{
    $name = normalize_subscriber_name($name);
    if ($name === '') {
        return false;
    }
    $sql = 'SELECT id FROM subscribers WHERE LOWER(TRIM(name)) = LOWER(:name)';
    $params = array(':name' => $name);
    if (function_exists('current_tenant_id')) {
        $sql .= ' AND tenant_id = :tid';
        $params[':tid'] = (int) current_tenant_id();
    }
    if ((int) $excludeId > 0) {
        $sql .= ' AND id <> :id';
        $params[':id'] = (int) $excludeId;
    }
    $sql .= ' LIMIT 1';
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return (bool) $st->fetchColumn();
    } catch (Exception $e) {
        $sql2 = 'SELECT id FROM subscribers WHERE LOWER(TRIM(name)) = LOWER(:name)';
        $params2 = array(':name' => $name);
        if ((int) $excludeId > 0) {
            $sql2 .= ' AND id <> :id';
            $params2[':id'] = (int) $excludeId;
        }
        $sql2 .= ' LIMIT 1';
        $st = $pdo->prepare($sql2);
        $st->execute($params2);
        return (bool) $st->fetchColumn();
    }
}

/** منع تكرار الاسم في قاعدة البيانات (إن لم توجد مكررات). */
function ensure_name_unique($pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $idx = $pdo->query("SHOW INDEX FROM subscribers WHERE Key_name = 'uq_name'")->fetch();
        if ($idx) {
            return;
        }
        $dup = $pdo->query(
            "SELECT LOWER(TRIM(name)) AS n, COUNT(*) AS c
             FROM subscribers
             GROUP BY LOWER(TRIM(name))
             HAVING c > 1
             LIMIT 1"
        )->fetch();
        if ($dup) {
            return;
        }
        $pdo->exec('ALTER TABLE subscribers ADD UNIQUE KEY uq_name (name)');
    } catch (Exception $e) {
        // تجاهل إن فشل (مكررات موجودة أو صلاحيات)
    }
}

function csv_blob_from_assoc_rows($rows)
{
    if (!is_array($rows) || !$rows) {
        return '';
    }
    $headers = array_keys($rows[0]);
    $fp = fopen('php://temp', 'r+');
    fwrite($fp, "\xEF\xBB\xBF");
    fputcsv($fp, $headers);
    foreach ($rows as $row) {
        $line = array();
        foreach ($headers as $h) {
            $v = isset($row[$h]) ? $row[$h] : '';
            if (is_array($v) || is_object($v)) {
                $v = json_encode($v);
            }
            $line[] = ($v === null) ? '' : $v;
        }
        fputcsv($fp, $line);
    }
    rewind($fp);
    $out = stream_get_contents($fp);
    fclose($fp);
    return $out;
}

function csv_blob_from_matrix($headers, $rows)
{
    $fp = fopen('php://temp', 'r+');
    fwrite($fp, "\xEF\xBB\xBF");
    fputcsv($fp, $headers);
    foreach ($rows as $row) {
        $line = array();
        if (!is_array($row)) {
            continue;
        }
        foreach ($row as $v) {
            if (is_array($v) || is_object($v)) {
                $v = json_encode($v);
            }
            $line[] = ($v === null) ? '' : $v;
        }
        fputcsv($fp, $line);
    }
    rewind($fp);
    $out = stream_get_contents($fp);
    fclose($fp);
    return $out;
}

function export_table_assoc($pdo, $sql)
{
    try {
        $st = $pdo->query($sql);
        if (!$st) {
            return array();
        }
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        return is_array($rows) ? $rows : array();
    } catch (Exception $e) {
        return array();
    }
}

/**
 * تصدير كامل لدفتر الأوفلاين: مشتركين + ديون + اشتراكات + رسائل + حركات
 */
function export_offline_subscribers_full($pdo)
{
    $stamp = date('Y-m-d');
    $scope = function_exists('backup_subscriber_scope_sql')
        ? backup_subscriber_scope_sql('s')
        : (function_exists('subscriber_agent_scope_sql') ? subscriber_agent_scope_sql('s') : '');
    $subs = export_table_assoc($pdo, 'SELECT s.* FROM subscribers s WHERE 1=1' . $scope . ' ORDER BY s.name ASC, s.id ASC');
    $invoices = export_table_assoc(
        $pdo,
        'SELECT i.*, s.name AS subscriber_name, s.phone AS subscriber_phone
         FROM invoices i
         JOIN subscribers s ON s.id = i.subscriber_id
         WHERE 1=1' . $scope . '
         ORDER BY s.name ASC, i.due_date ASC, i.id ASC'
    );
    $subscriptions = export_table_assoc(
        $pdo,
        'SELECT sub.*, s.name AS subscriber_name, s.phone AS subscriber_phone
         FROM subscriptions sub
         JOIN subscribers s ON s.id = sub.subscriber_id
         WHERE 1=1' . $scope . '
         ORDER BY s.name ASC, sub.id DESC'
    );
    $messages = export_table_assoc(
        $pdo,
        'SELECT m.*, s.name AS subscriber_name
         FROM message_logs m
         INNER JOIN subscribers s ON s.id = m.subscriber_id
         WHERE 1=1' . $scope . '
         ORDER BY m.id DESC'
    );
    $activity = export_table_assoc(
        $pdo,
        'SELECT a.*, s.name AS subscriber_name
         FROM activity_logs a
         LEFT JOIN subscribers s ON s.id = a.subscriber_id
         WHERE a.subscriber_id IS NOT NULL' . $scope . '
         ORDER BY a.id DESC'
    );

    $lastPkg = array();
    $activeSub = array();
    foreach ($subscriptions as $sub) {
        $sid = isset($sub['subscriber_id']) ? (int) $sub['subscriber_id'] : 0;
        if ($sid <= 0) {
            continue;
        }
        if (!isset($lastPkg[$sid]) && !empty($sub['service_name'])) {
            $lastPkg[$sid] = $sub['service_name'];
        }
        if (!isset($activeSub[$sid]) && isset($sub['status']) && $sub['status'] === 'active') {
            $activeSub[$sid] = $sub;
        }
    }
    $unpaidTotal = array();
    $unpaidBySub = array();
    foreach ($invoices as $inv) {
        if (!isset($inv['status']) || $inv['status'] !== 'unpaid') {
            continue;
        }
        $sid = isset($inv['subscriber_id']) ? (int) $inv['subscriber_id'] : 0;
        if ($sid <= 0) {
            continue;
        }
        if (!isset($unpaidTotal[$sid])) {
            $unpaidTotal[$sid] = 0;
            $unpaidBySub[$sid] = array();
        }
        $unpaidTotal[$sid] += isset($inv['amount']) ? (float) $inv['amount'] : 0;
        $lab = isset($inv['month_label']) ? $inv['month_label'] : '';
        if ($lab !== '' && function_exists('month_short_label')) {
            $lab = month_short_label($lab);
        }
        $amt = isset($inv['amount']) ? $inv['amount'] : 0;
        $note = isset($inv['notes']) ? $inv['notes'] : '';
        $unpaidBySub[$sid][] = $lab . ': ' . $amt . ($note !== '' ? (' (' . $note . ')') : '');
    }
    $subsById = array();
    foreach ($subs as $k => $row) {
        $sid = isset($row['id']) ? (int) $row['id'] : 0;
        $subs[$k]['phone_display'] = isset($row['phone']) && function_exists('format_phone_display')
            ? format_phone_display($row['phone'])
            : (isset($row['phone']) ? $row['phone'] : '');
        $subs[$k]['last_package'] = isset($lastPkg[$sid]) ? $lastPkg[$sid] : '';
        $subs[$k]['active_start'] = (isset($activeSub[$sid]) && !empty($activeSub[$sid]['start_date']))
            ? $activeSub[$sid]['start_date'] : '';
        $subs[$k]['active_end'] = (isset($activeSub[$sid]) && !empty($activeSub[$sid]['end_date']))
            ? $activeSub[$sid]['end_date'] : '';
        $subs[$k]['unpaid_total'] = isset($unpaidTotal[$sid]) ? $unpaidTotal[$sid] : 0;
        $subsById[$sid] = $subs[$k];
    }

    $unpaidRows = array();
    $unpaidHeaders = array(
        'الاسم', 'الهاتف', 'عنوان', 'ملاحظات المشترك', 'يوزرنيم SAS',
        'الشهر', 'المبلغ', 'حالة الفاتورة', 'تاريخ الاستحقاق', 'ملاحظات الدين',
        'الباقة الحالية', 'من', 'إلى', 'إجمالي الدين غير المسدد',
    );
    foreach ($invoices as $inv) {
        if (!isset($inv['status']) || $inv['status'] !== 'unpaid') {
            continue;
        }
        $sid = isset($inv['subscriber_id']) ? (int) $inv['subscriber_id'] : 0;
        $subRow = isset($subsById[$sid]) ? $subsById[$sid] : null;
        $phone = '';
        if ($subRow && isset($subRow['phone_display'])) {
            $phone = $subRow['phone_display'];
        } elseif (isset($inv['subscriber_phone'])) {
            $phone = function_exists('format_phone_display')
                ? format_phone_display($inv['subscriber_phone'])
                : $inv['subscriber_phone'];
        }
        $monthLab = isset($inv['month_label']) ? $inv['month_label'] : '';
        if ($monthLab !== '' && function_exists('month_short_label')) {
            $monthLab = month_short_label($monthLab);
        }
        $unpaidRows[] = array(
            isset($inv['subscriber_name']) ? $inv['subscriber_name'] : '',
            $phone,
            ($subRow && isset($subRow['address'])) ? $subRow['address'] : '',
            ($subRow && isset($subRow['notes'])) ? $subRow['notes'] : '',
            ($subRow && isset($subRow['sas_username'])) ? $subRow['sas_username'] : '',
            $monthLab,
            isset($inv['amount']) ? $inv['amount'] : 0,
            isset($inv['status']) ? $inv['status'] : '',
            isset($inv['due_date']) ? $inv['due_date'] : '',
            isset($inv['notes']) ? $inv['notes'] : '',
            ($subRow && isset($subRow['last_package'])) ? $subRow['last_package'] : '',
            ($subRow && isset($subRow['active_start'])) ? $subRow['active_start'] : '',
            ($subRow && isset($subRow['active_end'])) ? $subRow['active_end'] : '',
            ($subRow && isset($subRow['unpaid_total'])) ? $subRow['unpaid_total'] : '',
        );
    }
    $overviewHeaders = array(
        'الاسم', 'الهاتف', 'العنوان', 'ملاحظات', 'يوزرنيم SAS', 'الباقة', 'من', 'إلى',
        'إجمالي الدين', 'تفاصيل الديون غير المسددة',
    );
    $overviewRows = array();
    foreach ($subs as $s) {
        $sid = isset($s['id']) ? (int) $s['id'] : 0;
        $phone = isset($s['phone_display']) ? $s['phone_display'] : (isset($s['phone']) ? $s['phone'] : '');
        $detail = isset($unpaidBySub[$sid]) ? implode(' | ', $unpaidBySub[$sid]) : '';
        $overviewRows[] = array(
            isset($s['name']) ? $s['name'] : '',
            $phone,
            isset($s['address']) ? $s['address'] : '',
            isset($s['notes']) ? $s['notes'] : '',
            isset($s['sas_username']) ? $s['sas_username'] : '',
            isset($s['last_package']) ? $s['last_package'] : '',
            isset($s['active_start']) ? $s['active_start'] : '',
            isset($s['active_end']) ? $s['active_end'] : '',
            isset($s['unpaid_total']) ? $s['unpaid_total'] : 0,
            $detail,
        );
    }

    $files = array(
        '00-README.txt' => "تصدير دفتر الأوفلاين — " . $stamp . "\r\n"
            . "احفظ هذا الأرشيف قبل حذف المشتركين الأوفلاين.\r\n\r\n"
            . "01-subscribers.csv = كل المشتركين\r\n"
            . "02-invoices.csv = كل الفواتير (مسدد وغير مسدد)\r\n"
            . "03-subscriptions.csv = الاشتراكات\r\n"
            . "04-messages.csv = سجل الرسائل\r\n"
            . "05-activity.csv = سجل الحركات\r\n"
            . "06-unpaid-debts.csv = الديون غير المسددة لإعادة الإدخال\r\n"
            . "07-overview.csv = ملخص لكل مشترك مع تفاصيل الدين\r\n",
        '01-subscribers.csv' => csv_blob_from_assoc_rows($subs),
        '02-invoices.csv' => csv_blob_from_assoc_rows($invoices),
        '03-subscriptions.csv' => csv_blob_from_assoc_rows($subscriptions),
        '04-messages.csv' => csv_blob_from_assoc_rows($messages),
        '05-activity.csv' => csv_blob_from_assoc_rows($activity),
        '06-unpaid-debts.csv' => csv_blob_from_matrix($unpaidHeaders, $unpaidRows),
        '07-overview.csv' => csv_blob_from_matrix($overviewHeaders, $overviewRows),
    );

    if (class_exists('ZipArchive')) {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'offline-' . uniqid('', true) . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE) === true) {
            foreach ($files as $name => $body) {
                $zip->addFromString($name, $body !== '' ? $body : "\xEF\xBB\xBF");
            }
            $zip->close();
            $zipName = 'offline-subscribers-' . $stamp . '.zip';
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $zipName . '"');
            header('Content-Length: ' . (string) filesize($tmp));
            readfile($tmp);
            @unlink($tmp);
            exit;
        }
        @unlink($tmp);
    }

    export_csv(
        'offline-unpaid-debts-' . $stamp . '.csv',
        $unpaidHeaders,
        $unpaidRows
    );
}

function ensure_subscriber_grace_days_column($pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM subscribers LIKE 'grace_days'")->fetch();
        if (!$col) {
            $pdo->exec(
                'ALTER TABLE subscribers
                 ADD COLUMN grace_days INT NULL DEFAULT NULL AFTER notes'
            );
        } else {
            // NULL = حسب إعداد النظام
            $nullOk = isset($col['Null']) && strtoupper((string) $col['Null']) === 'YES';
            if (!$nullOk) {
                $pdo->exec('ALTER TABLE subscribers MODIFY COLUMN grace_days INT NULL DEFAULT NULL');
                // القيم القديمة الافتراضية → حسب النظام للجميع
                $pdo->exec('UPDATE subscribers SET grace_days = NULL');
            }
        }
    } catch (Exception $e) {
    }
}

/**
 * تفعيل تلقائي عند انتهاء الاشتراك (عمود subscribers.auto_activate_on_expire).
 */
function ensure_subscriber_auto_activate_column($pdo)
{
    static $done = false;
    if ($done || !$pdo) {
        return;
    }
    $done = true;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM subscribers LIKE 'auto_activate_on_expire'")->fetch();
        if (!$col) {
            $pdo->exec(
                'ALTER TABLE subscribers
                 ADD COLUMN auto_activate_on_expire TINYINT(1) NOT NULL DEFAULT 0 AFTER grace_days'
            );
        }
    } catch (Exception $e) {
    }
}

function subscriber_auto_activate_on_expire($row)
{
    return is_array($row) && !empty($row['auto_activate_on_expire']);
}

function subscriber_default_grace_days($config = null)
{
    if (!is_array($config) && isset($GLOBALS['config']) && is_array($GLOBALS['config'])) {
        $config = $GLOBALS['config'];
    }
    if (is_array($config) && isset($config['grace_days'])) {
        return max(0, (int) $config['grace_days']);
    }
    return 3;
}

/**
 * أيام السماح الفعلية:
 * - grace_days = NULL → حسب النظام
 * - رقم → استثناء خاص بهذا المشترك فقط
 */
function subscriber_grace_days($row, $config = null)
{
    if (is_array($row) && array_key_exists('grace_days', $row)
        && $row['grace_days'] !== null && $row['grace_days'] !== '') {
        return max(0, (int) $row['grace_days']);
    }
    return subscriber_default_grace_days($config);
}

function subscriber_grace_is_custom($row)
{
    return is_array($row) && array_key_exists('grace_days', $row)
        && $row['grace_days'] !== null && $row['grace_days'] !== '';
}

function subscriber_grace_label($row, $config = null, $lang = 'ar')
{
    $en = ($lang === 'en');
    if (subscriber_grace_is_custom($row)) {
        return (string) max(0, (int) $row['grace_days']);
    }
    $sys = subscriber_default_grace_days($config);
    return $en ? ('Default ' . $sys) : ('افتراضي ' . $sys);
}
