<?php

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/cpe_check.php';
require_login();
require_perm('subscribers');

if (isset($_GET['debug']) && $_GET['debug'] === '1') {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
}

$pageError = '';
$rows = array();
$totalRows = 0;
$offset = 0;
$syncMode = '';
$syncMeta = array();
$sasReady = function_exists('sas_is_ready') && sas_is_ready($config);

if (function_exists('ensure_sas_users_cache_table')) {
    try {
        ensure_sas_users_cache_table($pdo);
    } catch (Exception $e) {
        $pageError = 'تعذر إنشاء جداول SAS: ' . $e->getMessage();
    } catch (Error $e) {
        $pageError = 'تعذر إنشاء جداول SAS: ' . $e->getMessage();
    }
} else {
    $pageError = 'ملف includes/sas_cache.php غير مرفوع على السيرفر';
}

if (function_exists('cpe_check_ensure')) {
    try {
        cpe_check_ensure($pdo);
    } catch (Exception $e) {
    }
}

if (!function_exists('subscriber_msg_is_no_whatsapp')) {
    function subscriber_msg_is_no_whatsapp($response)
    {
        $response = (string) $response;
        if ($response === '') {
            return false;
        }
        return (
            stripos($response, 'not on WhatsApp') !== false
            || stripos($response, 'no_whatsapp') !== false
            || strpos($response, 'لا يتوفر واتساب') !== false
        );
    }
}

function sas_page_redirect($extra = '')
{
    $url = 'sas.php';
    if ($extra !== '') {
        $url .= (strpos($extra, '?') === 0) ? $extra : ('?' . ltrim($extra, '&?'));
    }
    redirect($url);
}

function sas_bulk_cards_short($cards, $jobs)
{
    $need = array();
    foreach ($jobs as $job) {
        if (!empty($job['blocked'])) {
            continue;
        }
        $label = isset($job['profile_name']) ? trim((string) $job['profile_name']) : '';
        $pid = isset($job['profile_id']) ? (int) $job['profile_id'] : 0;
        if ($label === '') {
            $label = $pid > 0 ? ('#' . $pid) : 'بدون فئة';
        }
        $key = function_exists('sas_profile_norm') ? sas_profile_norm($label) : strtolower($label);
        if ($key === '') {
            $key = 'p' . $pid;
        }
        if (!isset($need[$key])) {
            $need[$key] = array('n' => 0, 'label' => $label, 'pid' => $pid, 'name' => $label);
        }
        $need[$key]['n']++;
    }
    $parts = array();
    foreach ($need as $row) {
        $have = function_exists('sas_cards_filter_cached')
            ? count(sas_cards_filter_cached($cards, $row['pid'], $row['name']))
            : 0;
        if ($have < $row['n']) {
            $parts[] = $row['label'] . ': مطلوب ' . $row['n'] . ' وشاغر ' . $have;
        }
    }
    if (!$parts) {
        return '';
    }
    return 'الكروت ما تكفي. ' . implode(' — ', $parts) . '. ما انسجل بيع.';
}

function sas_resolve_local_from_username($pdo, $config, $username)
{
    $username = trim((string) $username);
    if ($username === '') {
        return array(0, 'ماكو يوزرنيم');
    }
    $cache = sas_cache_get($pdo, $username);
    if (!$cache) {
        return array(0, 'المشترك مو موجود بكاش SAS — حدّث القائمة');
    }
    return sas_cache_ensure_local($pdo, $config, $cache);
}

function sas_json_out($ok, $message, $extra = array())
{
    sas_json_flush($ok, $message, $extra);
    exit;
}

function sas_json_flush($ok, $message, $extra = array())
{
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Connection: close');
    }
    $payload = array_merge(array('ok' => (bool) $ok, 'message' => (string) $message), is_array($extra) ? $extra : array());
    $json = json_encode($payload);
    if (!headers_sent()) {
        header('Content-Length: ' . strlen($json));
    }
    echo $json;
    while (ob_get_level() > 0) {
        @ob_end_flush();
    }
    @flush();
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    }
}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'quote') {
    if (function_exists('app_session_close')) {
        app_session_close();
    }
    $username = isset($_GET['username']) ? trim((string) $_GET['username']) : '';
    $profileId = isset($_GET['profile_id']) ? (int) $_GET['profile_id'] : 0;
    $profileName = isset($_GET['profile_name']) ? trim((string) $_GET['profile_name']) : '';
    $quote = function_exists('sas_activation_quote')
        ? sas_activation_quote($pdo, $config, $username, $profileId, $profileName)
        : array();
    sas_json_out(true, '', is_array($quote) ? $quote : array());
}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'act_price') {
    if (function_exists('app_session_close')) {
        app_session_close();
    }
    $profileId = isset($_GET['profile_id']) ? (int) $_GET['profile_id'] : 0;
    $profileName = isset($_GET['profile_name']) ? trim((string) $_GET['profile_name']) : '';
    $mePrice = function_exists('current_admin') ? current_admin() : null;
    $uidPrice = $mePrice ? (int) $mePrice['id'] : 0;
    $locked = false;
    $price = 0;
    $priceCo = function_exists('account_package_company_id')
        ? (int) account_package_company_id($pdo, $profileName, $profileId)
        : 0;
    $selfPriceOk = ($priceCo > 0 && function_exists('account_agent_company_price_self_on'))
        ? account_agent_company_price_self_on($pdo, $uidPrice, $priceCo)
        : (!function_exists('account_agent_price_self_on') || account_agent_price_self_on($pdo, $uidPrice));
    if ($uidPrice > 0 && !$selfPriceOk) {
        $locked = true;
    }
    if ($uidPrice > 0 && function_exists('account_parent_assigned_price')) {
        $assigned = (float) account_parent_assigned_price($pdo, $uidPrice, $profileName, $profileId);
        if ($assigned > 0) {
            $locked = true;
            $price = $assigned;
        }
    }
    if (!$locked && function_exists('account_viewer_package_price')) {
        $catalog = 0;
        if (function_exists('account_earthlink_default_price')) {
            $catalog = (float) account_earthlink_default_price($pdo, $profileName, $profileId);
        }
        $price = (float) account_viewer_package_price($pdo, $profileName, $profileId, $catalog);
    }
    sas_json_out(true, '', array(
        'price' => $price,
        'locked' => $locked ? 1 : 0,
        'ask' => (!$locked && $price <= 0) ? 1 : 0,
    ));
}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'act_wallet') {
    if (function_exists('app_session_close')) {
        app_session_close();
    }
    $username = isset($_GET['username']) ? trim((string) $_GET['username']) : '';
    $provider = isset($_GET['provider']) ? strtolower(trim((string) $_GET['provider'])) : 'sas';
    $companyId = isset($_GET['company']) ? (int) $_GET['company'] : 0;
    $profileId = isset($_GET['profile_id']) ? (int) $_GET['profile_id'] : 0;
    $profileName = isset($_GET['profile_name']) ? trim((string) $_GET['profile_name']) : '';
    $out = array(
        'ok' => true,
        'provider' => $provider,
        'currency' => isset($config['currency']) ? $config['currency'] : 'د.ع',
        'balance_disp' => '',
        'balance_need_disp' => '',
        'points_disp' => '',
        'points_need_disp' => '',
    );
    $quote = function_exists('sas_activation_quote')
        ? sas_activation_quote($pdo, $config, $username, $profileId, $profileName)
        : array();
    $charge = isset($quote['charge']) ? (float) $quote['charge'] : 0;
    if ($charge > 0) {
        $out['balance_need_disp'] = number_format((int) round($charge));
        $out['currency'] = isset($quote['currency']) ? $quote['currency'] : $out['currency'];
    }
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
    $accRow = null;
    if ($tid > 0 && function_exists('tenant_sas_accounts_list')) {
        foreach (tenant_sas_accounts_list($pdo, $tid) as $a) {
            $acid = !empty($a['company_id']) ? (int) $a['company_id'] : 0;
            $isEl = function_exists('tenant_sas_account_is_earthlink') && tenant_sas_account_is_earthlink($pdo, $a);
            if ($provider === 'earthlink' && !$isEl) {
                continue;
            }
            if ($provider !== 'earthlink' && $isEl) {
                continue;
            }
            if ($companyId > 0 && $acid > 0 && $acid !== $companyId) {
                continue;
            }
            $accRow = $a;
            if ($companyId <= 0 || $acid === $companyId) {
                break;
            }
        }
    }
    if ($provider === 'earthlink' && $accRow && function_exists('earthlink_portal_balance_for_account')) {
        $bal = earthlink_portal_balance_for_account($pdo, $accRow);
        if (!empty($bal['ok'])) {
            $out['balance_disp'] = !empty($bal['disp']) ? $bal['disp'] : number_format((int) $bal['iqd']);
            $out['currency'] = 'IQD';
        }
        $elPrice = 0;
        if ($profileName !== '' && function_exists('earthlink_package_prices_for_ui')) {
            $elPrices = earthlink_package_prices_for_ui($pdo, $companyId);
            $elKey = strtolower(trim($profileName));
            if ($elKey !== '' && isset($elPrices[$elKey]['price'])) {
                $elPrice = (float) $elPrices[$elKey]['price'];
            }
        }
        if ($elPrice > 0) {
            $out['balance_need_disp'] = number_format((int) round($elPrice));
        } elseif ($profileName !== '' && preg_match('/([\d]{2,}[\d,]*)/', $profileName, $cm)) {
            $out['balance_need_disp'] = number_format((int) str_replace(',', '', $cm[1]));
        }
    } else {
        if (isset($_SESSION['sas_balance_disp']) && $_SESSION['sas_balance_disp'] !== '') {
            $out['balance_disp'] = (string) $_SESSION['sas_balance_disp'];
        }
        if (isset($_SESSION['sas_rp_val']) && $_SESSION['sas_rp_val'] !== null && $_SESSION['sas_rp_val'] !== '') {
            $pv = $_SESSION['sas_rp_val'];
            $out['points_disp'] = ((float) $pv == (int) $pv)
                ? number_format((int) $pv)
                : number_format((float) $pv, 2);
        } elseif (function_exists('sas_manager_reward_points')) {
            list($pok, $pval) = sas_manager_reward_points($config, $pdo);
            if ($pok && $pval !== null) {
                $out['points_disp'] = ((float) $pval == (int) $pval)
                    ? number_format((int) $pval)
                    : number_format((float) $pval, 2);
            }
        }
    }
    sas_json_out(true, '', $out);
}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'extensions') {
    $extUser = isset($_GET['u']) ? trim((string) $_GET['u']) : '';
    if ($extUser === '') {
        sas_json_out(false, 'ماكو يوزر');
    }
    if (function_exists('user_can_access_sas_username') && !user_can_access_sas_username($pdo, $extUser)) {
        sas_json_out(false, $lang === 'en' ? 'No access' : 'ما عندك صلاحية');
    }
    $extIsEn = (isset($lang) && $lang === 'en');
    $extRows = function_exists('sas_extensions_for_username')
        ? sas_extensions_for_username($pdo, $config, $extUser, $extIsEn)
        : array();
    sas_json_out(true, '', array('extensions' => $extRows));
}

if (isset($_GET['ajax']) && ($_GET['ajax'] === 'profiles' || $_GET['ajax'] === 'cards' || $_GET['ajax'] === 'managers')) {
    $ajaxKind = (string) $_GET['ajax'];
    $forceCards = isset($_GET['refresh']) && $_GET['refresh'] === '1';
    $ajaxProvider = isset($_GET['provider']) ? strtolower(trim((string) $_GET['provider'])) : '';
    $ajaxCompany = isset($_GET['company']) ? (int) $_GET['company'] : 0;
    $ajaxAccountId = isset($_GET['account_id']) ? (int) $_GET['account_id'] : 0;
    $ajaxUser = isset($_GET['u']) ? trim((string) $_GET['u']) : '';
    $ajaxCache = null;
    $ajaxAccRow = null;
    if ($ajaxUser !== '' && function_exists('sas_cache_get')) {
        $ajaxCache = sas_cache_get($pdo, $ajaxUser);
        if ($ajaxProvider === '' && $ajaxCache && !empty($ajaxCache['provider'])) {
            $ajaxProvider = strtolower(trim((string) $ajaxCache['provider']));
        }
        if ($ajaxCompany <= 0 && $ajaxCache && !empty($ajaxCache['company_id'])) {
            $ajaxCompany = (int) $ajaxCache['company_id'];
        }
    }
    $ajaxTid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
    if (function_exists('tenant_sas_accounts_list') && $ajaxTid > 0) {
        foreach (tenant_sas_accounts_list($pdo, $ajaxTid) as $_accPick) {
            $aid = isset($_accPick['id']) ? (int) $_accPick['id'] : 0;
            $acid = !empty($_accPick['company_id']) ? (int) $_accPick['company_id'] : 0;
            if ($ajaxAccountId > 0 && $aid === $ajaxAccountId) {
                $ajaxAccRow = $_accPick;
                break;
            }
            if ($ajaxAccountId <= 0 && $ajaxCompany > 0 && $acid === $ajaxCompany) {
                $ajaxAccRow = $_accPick;
                break;
            }
        }
        if ($ajaxAccRow && $ajaxProvider === '' && function_exists('tenant_sas_account_provider')) {
            $ajaxProvider = tenant_sas_account_provider($pdo, $ajaxAccRow);
        }
        if ($ajaxAccRow && $ajaxCompany <= 0 && !empty($ajaxAccRow['company_id'])) {
            $ajaxCompany = (int) $ajaxAccRow['company_id'];
        }
    }
    // بروفايلات إيرث لنك — مو بروفايلات ساس شركة ثانية
    if ($ajaxKind === 'profiles' && $ajaxProvider === 'earthlink' && function_exists('earthlink_packages_for_ui')) {
        if (function_exists('app_session_close')) {
            app_session_close();
        }
        sas_json_out(true, '', array(
            'profiles' => earthlink_packages_for_ui($pdo, $config, $ajaxCompany),
            'provider' => 'earthlink',
        ));
    }
    if ($ajaxKind === 'managers' && $ajaxProvider === 'earthlink') {
        if (function_exists('app_session_close')) {
            app_session_close();
        }
        $elMgrs = array();
        $elTid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
        try {
            $mgrSql = 'SELECT parent_name, COUNT(*) AS c FROM sas_users_cache WHERE tenant_id = :t'
                . ' AND provider = "earthlink"'
                . ($ajaxCompany > 0 ? ' AND company_id = :c' : '')
                . ' AND parent_name IS NOT NULL AND TRIM(parent_name) <> ""'
                . ' GROUP BY parent_name ORDER BY c DESC, parent_name ASC LIMIT 80';
            $mgrSt = $pdo->prepare($mgrSql);
            $mgrBind = array(':t' => $elTid);
            if ($ajaxCompany > 0) {
                $mgrBind[':c'] = $ajaxCompany;
            }
            $mgrSt->execute($mgrBind);
            $nMgr = 0;
            foreach ($mgrSt->fetchAll() as $mr) {
                $nMgr++;
                $nm = trim((string) $mr['parent_name']);
                $elMgrs[] = array(
                    'id' => 'elp:' . rawurlencode($nm),
                    'name' => $nm,
                );
            }
        } catch (Exception $e) {
            $elMgrs = array();
        }
        if (!$elMgrs && $ajaxCache && !empty($ajaxCache['parent_name'])) {
            $nm = trim((string) $ajaxCache['parent_name']);
            $elMgrs[] = array('id' => 'elp:' . rawurlencode($nm), 'name' => $nm);
        }
        sas_json_out(true, '', array('managers' => $elMgrs, 'provider' => 'earthlink'));
    }
    if ($ajaxKind === 'profiles' && !$forceCards
        && $ajaxProvider !== 'earthlink'
        && isset($_SESSION['sas_profiles_ui']) && is_array($_SESSION['sas_profiles_ui'])
        && !empty($_SESSION['sas_profiles_ui_at'])
        && (time() - (int) $_SESSION['sas_profiles_ui_at']) < 600
        && $_SESSION['sas_profiles_ui']
        && function_exists('sas_profiles_session_key')
        && isset($_SESSION['sas_profiles_ui_key'])
        && (string) $_SESSION['sas_profiles_ui_key'] === sas_profiles_session_key($config)) {
        sas_json_out(true, '', array('profiles' => $_SESSION['sas_profiles_ui']));
    }
    if ($ajaxKind === 'managers' && !$forceCards
        && $ajaxProvider !== 'earthlink'
        && isset($_SESSION['sas_managers_ui']) && is_array($_SESSION['sas_managers_ui'])
        && !empty($_SESSION['sas_managers_ui_at'])
        && (time() - (int) $_SESSION['sas_managers_ui_at']) < 600
        && $_SESSION['sas_managers_ui']) {
        sas_json_out(true, '', array('managers' => $_SESSION['sas_managers_ui']));
    }
    $ajaxIsAgentStock = function_exists('sas_viewer_uses_agent_card_stock')
        ? sas_viewer_uses_agent_card_stock()
        : (!empty($_SESSION['admin_sas_shadow']) || (function_exists('is_agent_user') && is_agent_user()));
    // وكيل/دخول بوكيل/وكيل ورقي: كروته من ملكية الساس — مو جرد المستودع
    if ($ajaxKind === 'cards' && !empty($ajaxIsAgentStock)) {
        $agentCards = function_exists('sas_agent_unused_cards_for_ui')
            ? sas_agent_unused_cards_for_ui($pdo, $config, $forceCards)
            : array();
        sas_json_out(true, '', array(
            'cards' => is_array($agentCards) ? $agentCards : array(),
            'profile_id' => 0,
        ));
    }
    // تحديث إجباري: لا تعتمد على ملف الجرد الناقص (عداد شاغر بدون pins)
    if ($ajaxKind === 'cards' && !$forceCards && function_exists('sas_cards_inventory_load_persisted')) {
        $invHit = sas_cards_inventory_load_persisted(0);
        if ($invHit && isset($invHit['groups']) && is_array($invHit['groups']) && function_exists('sas_unused_pins_from_inventory_cache')) {
            $pins = sas_unused_pins_from_inventory_cache();
            $needPins = function_exists('sas_inventory_needs_free_pins') && sas_inventory_needs_free_pins($invHit);
            if (!$needPins && is_array($pins)) {
                sas_json_out(true, '', array(
                    'cards' => $pins,
                    'profile_id' => 0,
                ));
            }
        }
    }
    if (function_exists('app_session_close')) {
        app_session_close();
    }
    $api = null;
    if ($ajaxAccRow && function_exists('tenant_sas_account_is_earthlink')
        && !tenant_sas_account_is_earthlink($pdo, $ajaxAccRow)
        && function_exists('sas_make_connector_from_account')
    ) {
        $api = sas_make_connector_from_account($ajaxAccRow);
        if ($api && method_exists($api, 'setTimeout')) {
            $api->setTimeout(40);
        }
        if ($api && method_exists($api, 'login') && !$api->login()) {
            $api = null;
        }
    }
    if (!$api) {
        $api = sas_page_connector($config);
    }
    if (!$api) {
        sas_json_out(false, 'تعذر الدخول للساس');
    }
    if (method_exists($api, 'setTimeout')) {
        $api->setTimeout(40);
    }
    if ($_GET['ajax'] === 'profiles') {
        // لا تستخدم كاش جلسة بروفايل شركة ثانية عندما محدد حساب/شركة
        if ($ajaxAccRow || $ajaxCompany > 0) {
            $profLive = array();
            if (method_exists($api, 'listProfiles')) {
                try {
                    $rawP = $api->listProfiles();
                    if (is_array($rawP)) {
                        foreach ($rawP as $pr) {
                            if (!is_array($pr)) {
                                continue;
                            }
                            $pid = isset($pr['id']) ? (int) $pr['id'] : 0;
                            $pnm = isset($pr['name']) ? trim((string) $pr['name']) : '';
                            if ($pid <= 0 && isset($pr['profile_id'])) {
                                $pid = (int) $pr['profile_id'];
                            }
                            if ($pnm === '' && isset($pr['profile_name'])) {
                                $pnm = trim((string) $pr['profile_name']);
                            }
                            if ($pid > 0 || $pnm !== '') {
                                $profLive[] = array('id' => $pid, 'name' => $pnm !== '' ? $pnm : ('#' . $pid));
                            }
                        }
                    }
                } catch (Exception $e) {
                }
            }
            if (!$profLive) {
                $profLive = sas_profiles_for_ui($api);
            }
            sas_json_out(true, '', array('profiles' => $profLive, 'provider' => 'sas'));
        }
        sas_json_out(true, '', array('profiles' => sas_profiles_for_ui($api)));
    }
    if ($_GET['ajax'] === 'managers') {
        sas_json_out(true, '', array('managers' => sas_managers_for_ui($api)));
    }
    $username = isset($_GET['username']) ? trim((string) $_GET['username']) : '';
    $profileId = isset($_GET['profile_id']) ? (int) $_GET['profile_id'] : 0;
    $profileName = isset($_GET['profile_name']) ? trim((string) $_GET['profile_name']) : '';
    $preload = isset($_GET['preload']) && $_GET['preload'] === '1';
    $forceCards = isset($_GET['refresh']) && $_GET['refresh'] === '1';
    if ($username !== '' && !$preload) {
        $cache = sas_cache_get($pdo, $username);
        if ($cache) {
            if ($profileId <= 0 && !empty($cache['profile_id'])) {
                $profileId = (int) $cache['profile_id'];
            }
            if ($profileName === '' && !empty($cache['profile_name'])) {
                $profileName = (string) $cache['profile_name'];
            }
        }
    }
    if (function_exists('set_time_limit')) {
        @set_time_limit(50);
    }
    $allCards = function_exists('sas_unused_cards_cached')
        ? sas_unused_cards_cached($api, $forceCards)
        : sas_cards_for_ui($api, 0, 0, '');
    $cards = $preload
        ? $allCards
        : (function_exists('sas_cards_filter_cached')
            ? sas_cards_filter_cached($allCards, $profileId, $profileName)
            : $allCards);
    $quote = array();
    if (!$preload && function_exists('sas_activation_quote')) {
        $quote = sas_activation_quote($pdo, $config, $username, $profileId, $profileName);
    }
    sas_json_out(true, '', array_merge(array(
        'cards' => is_array($cards) ? $cards : array(),
        'profile_id' => $profileId,
    ), is_array($quote) ? $quote : array()));
}

if (isset($_GET['ajax']) && ($_GET['ajax'] === 'sync' || $_GET['ajax'] === 'pull' || $_GET['ajax'] === 'diag')) {
    header('Content-Type: application/json; charset=utf-8');
    if (function_exists('app_session_close')) {
        app_session_close();
    }
    if (function_exists('set_time_limit')) {
        @set_time_limit(60);
    }
    register_shutdown_function(function () {
        $err = error_get_last();
        if (!$err || !in_array($err['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR), true)) {
            return;
        }
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(array(
            'ok' => false,
            'mode' => 'error',
            'count' => 0,
            'last_error' => 'PHP: ' . $err['message'] . ' @ ' . basename($err['file']) . ':' . $err['line'],
        ));
    });

    if ($_GET['ajax'] === 'diag') {
        $diag = array('ok' => true, 'steps' => array());
        $diag['steps'][] = 'php=' . PHP_VERSION;
        $diag['steps'][] = 'sas_cache=' . (function_exists('sas_sync_users_from_api') ? 'yes' : 'NO');
        $diag['steps'][] = 'listUsersPage=' . ((class_exists('SASConnector') && method_exists('SASConnector', 'listUsersPage')) ? 'yes' : 'NO');
        try {
            if (function_exists('ensure_sas_users_cache_table')) {
                ensure_sas_users_cache_table($pdo);
                $diag['steps'][] = 'tables=ok count=' . (int) $pdo->query('SELECT COUNT(*) FROM sas_users_cache')->fetchColumn();
            }
        } catch (Exception $e) {
            $diag['ok'] = false;
            $diag['steps'][] = 'tables=' . $e->getMessage();
        }
        try {
            $api = function_exists('sas_make_connector') ? sas_make_connector($config) : null;
            if (!$api) {
                $diag['ok'] = false;
                $diag['steps'][] = 'connector=NO';
            } else {
                $api->setTimeout(15);
                $diag['steps'][] = 'login=' . ($api->login() ? 'ok' : ('FAIL ' . $api->getLastError()));
                $one = $api->getFirstUser();
                if (is_array($one)) {
                    $diag['steps'][] = 'firstUser=' . implode(',', array_slice(array_keys($one), 0, 12));
                    $diag['steps'][] = 'username=' . (isset($one['username']) ? $one['username'] : '?');
                } else {
                    $diag['ok'] = false;
                    $diag['steps'][] = 'firstUser=empty';
                }
                if (method_exists($api, 'listUsersPage')) {
                    $pg = $api->listUsersPage(0, 1, '');
                    $diag['steps'][] = 'list1 ok=' . (!empty($pg['ok']) ? '1' : '0')
                        . ' rows=' . (isset($pg['rows']) ? count($pg['rows']) : 0)
                        . ' via=' . (isset($pg['via']) ? $pg['via'] : '')
                        . ' msg=' . (isset($pg['message']) ? $pg['message'] : '');
                }
            }
        } catch (Exception $e) {
            $diag['ok'] = false;
            $diag['steps'][] = 'ex=' . $e->getMessage();
        } catch (Error $e) {
            $diag['ok'] = false;
            $diag['steps'][] = 'err=' . $e->getMessage();
        }
        echo json_encode($diag);
        exit;
    }

    $force = isset($_GET['force']) && $_GET['force'] === '1';
    $reset = isset($_GET['reset']) && $_GET['reset'] === '1';
    if (!function_exists('sas_sync_users_from_api')) {
        echo json_encode(array('ok' => false, 'count' => 0, 'mode' => 'error', 'last_error' => 'sas_cache missing'));
        exit;
    }
    try {
        list($ok, $count, $mode, $meta) = sas_sync_users_from_api($pdo, $config, $force, $reset);
    } catch (Exception $e) {
        echo json_encode(array('ok' => false, 'count' => 0, 'mode' => 'error', 'last_error' => $e->getMessage()));
        exit;
    } catch (Error $e) {
        echo json_encode(array('ok' => false, 'count' => 0, 'mode' => 'error', 'last_error' => $e->getMessage()));
        exit;
    }
    $withdrawnOut = array();
    if (!empty($meta['withdrawn']) && is_array($meta['withdrawn'])) {
        $withdrawnOut = $meta['withdrawn'];
    } elseif (!empty($GLOBALS['sas_sync_withdrawn']) && is_array($GLOBALS['sas_sync_withdrawn'])) {
        $withdrawnOut = $GLOBALS['sas_sync_withdrawn'];
        unset($GLOBALS['sas_sync_withdrawn']);
    }
    echo json_encode(array(
        'ok' => $ok,
        'count' => (int) $count,
        'mode' => $mode,
        'offset' => isset($meta['sync_offset']) ? (int) $meta['sync_offset'] : 0,
        'expected' => isset($meta['sync_expected']) ? (int) $meta['sync_expected'] : 0,
        'last_ok_at' => isset($meta['last_ok_at']) ? $meta['last_ok_at'] : null,
        'last_error' => isset($meta['last_error']) ? $meta['last_error'] : null,
        'withdrawn' => $withdrawnOut,
        'withdrawn_count' => count($withdrawnOut),
    ));
    exit;
}

if (isset($_GET['prepare']) && (string) $_GET['prepare'] !== '') {
    $username = (string) $_GET['prepare'];
    $next = isset($_GET['next']) ? (string) $_GET['next'] : 'open';
    if ($next === 'activate') {
        redirect(sas_user_url($username, 'activate'));
    }
    if ($next === 'open' || $next === '') {
        redirect(sas_user_url($username));
    }
    list($localId, $err) = sas_resolve_local_from_username($pdo, $config, $username);
    if ($localId <= 0) {
        flash('error', $err !== '' ? $err : 'تعذر ربط المشترك');
        sas_page_redirect();
    }
    if ($next === 'pay') {
        redirect('debts.php?status=unpaid&subscriber_id=' . $localId);
    }
    redirect(sas_user_url($username));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf(post('csrf'))) {
        if (in_array(post('action'), array('sas_inline', 'sas_enable', 'sas_disconnect', 'sas_activate_card', 'sas_activate_credit', 'sas_activate_reward', 'sas_activate_status', 'sas_change_profile', 'give_test', 'sas_transfer_company', 'sas_update_rental', 'sas_update_debt', 'sas_update_grace', 'sas_save_cols', 'sas_ping_mode', 'bulk_disconnect', 'sas_add_debt', 'sas_list_debts', 'sas_delete_debt', 'sas_save_act_price'), true)) {
            sas_json_out(false, 'طلب غير صالح');
        }
        flash('error', 'طلب غير صالح');
        sas_page_redirect();
    }
    $action = post('action');

    if ($action === 'sas_save_act_price') {
        $profileId = (int) post('profile_id', '0');
        $profileName = trim((string) post('profile_name', ''));
        $price = (float) post('price', '0');
        $mePrice = function_exists('current_admin') ? current_admin() : null;
        $uidPrice = $mePrice ? (int) $mePrice['id'] : 0;
        if ($uidPrice <= 0 || $profileName === '' || $price <= 0) {
            sas_json_out(true, '', array('saved' => 0));
        }
        $saveCo = function_exists('account_package_company_id')
            ? (int) account_package_company_id($pdo, $profileName, $profileId)
            : 0;
        $saveSelfOk = ($saveCo > 0 && function_exists('account_agent_company_price_self_on'))
            ? account_agent_company_price_self_on($pdo, $uidPrice, $saveCo)
            : (!function_exists('account_agent_price_self_on') || account_agent_price_self_on($pdo, $uidPrice));
        if (!$saveSelfOk) {
            sas_json_out(true, '', array('saved' => 0, 'locked' => 1));
        }
        $assigned = function_exists('account_parent_assigned_price')
            ? (float) account_parent_assigned_price($pdo, $uidPrice, $profileName, $profileId)
            : 0;
        if ($assigned > 0) {
            sas_json_out(true, '', array('saved' => 0, 'locked' => 1));
        }
        $okSave = function_exists('agent_card_price_save')
            && agent_card_price_save($pdo, $uidPrice, $profileId, $profileName, $price, $price, $price);
        if ($okSave) {
            try {
                $pdo->prepare('UPDATE agent_card_prices SET price_by_agent = 1 WHERE agent_user_id = :a AND profile_name = :n')
                    ->execute(array(':a' => $uidPrice, ':n' => $profileName));
            } catch (Exception $eBy) {
            }
        }
        sas_json_out(true, '', array('saved' => $okSave ? 1 : 0));
    }

    if ($action === 'sas_missing_drop') {
        $tidDrop = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
        if (function_exists('sas_drop_missing_users')) {
            sas_drop_missing_users($pdo, $tidDrop);
        }
        sas_page_redirect();
    }

    if ($action === 'sas_save_cols') {
        $decoded = json_decode((string) post('cols', '{}'), true);
        if (!is_array($decoded)) {
            $decoded = array();
        }
        if (function_exists('admin_ui_prefs_save')) {
            admin_ui_prefs_save($pdo, 'sas_table_cols', $decoded);
        } else {
            if (!isset($_SESSION['ui_prefs']) || !is_array($_SESSION['ui_prefs'])) {
                $_SESSION['ui_prefs'] = array();
            }
            $_SESSION['ui_prefs']['sas_table_cols'] = $decoded;
        }
        $refreshSec = (int) post('refresh_sec', '0');
        if ($refreshSec < 0) {
            $refreshSec = 0;
        }
        if (function_exists('admin_ui_prefs_save')) {
            admin_ui_prefs_save($pdo, 'sas_refresh_sec', $refreshSec);
        } else {
            $_SESSION['ui_prefs']['sas_refresh_sec'] = $refreshSec;
        }
        sas_json_out(true, 'ok');
    }

    if ($action === 'sas_ping_mode') {
        $mode = function_exists('sas_ping_mode_normalize')
            ? sas_ping_mode_normalize(post('sub_ping_mode', 'sas'))
            : 'off';
        $pingAccId = (int) post('account_id', 0);
        $pingTid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
        if ($pingAccId <= 0 && $pingTid > 1 && function_exists('tenant_sas_accounts_list')) {
            $coPick = (int) post('company_id', 0);
            foreach (tenant_sas_accounts_list($pdo, $pingTid) as $accRow) {
                if ($coPick > 0 && (int) (isset($accRow['company_id']) ? $accRow['company_id'] : 0) === $coPick) {
                    $pingAccId = (int) $accRow['id'];
                    break;
                }
            }
            if ($pingAccId <= 0) {
                foreach (tenant_sas_accounts_list($pdo, $pingTid) as $accRow) {
                    if (!empty($accRow['is_default'])) {
                        $pingAccId = (int) $accRow['id'];
                        break;
                    }
                }
            }
            if ($pingAccId <= 0) {
                $firstAcc = tenant_sas_accounts_list($pdo, $pingTid);
                if ($firstAcc) {
                    $pingAccId = (int) $firstAcc[0]['id'];
                }
            }
        }
        if ($pingTid > 1 && $pingAccId > 0 && function_exists('sas_ping_mode_save_account')) {
            $savedPing = sas_ping_mode_save_account($pdo, $pingTid, $pingAccId, $mode);
            if (empty($savedPing['ok'])) {
                sas_json_out(false, isset($savedPing['message']) ? $savedPing['message'] : 'ما انحفظ', array('mode' => 'off'));
            }
            sas_json_out(true, 'ok', array('mode' => $savedPing['mode'], 'account_id' => $pingAccId));
        }
        sas_json_out(false, $lang === 'en' ? 'Add a reseller first' : 'أضف رسلر أولاً', array('mode' => 'off'));
    }

    if ($action === 'sas_inline' || $action === 'sas_enable' || $action === 'sas_disconnect' || $action === 'sas_activate_card'
        || $action === 'sas_activate_credit' || $action === 'sas_activate_reward' || $action === 'sas_change_profile' || $action === 'give_test') {
        $usernameGate = trim((string) post('id', ''));
        if ($usernameGate !== '' && function_exists('user_can_access_sas_username')
            && !user_can_access_sas_username($pdo, $usernameGate)) {
            sas_json_out(false, $lang === 'en' ? 'No access to this SAS user' : 'ما عندك صلاحية لهذا المشترك');
        }
        if ($action === 'give_test') {
            if (function_exists('app_maintenance_blocks') && app_maintenance_blocks('give_test', $config)) {
                sas_json_out(false, app_maintenance_message('give_test', $lang));
            }
            $username = trim((string) post('id', ''));
            $extPid = (int) post('profile_id', '0');
            if (!function_exists('sas_extend_one_day')) {
                sas_json_out(false, 'ملف SAS غير مكتمل');
            }
            list($ok, $msg) = sas_extend_one_day($pdo, $config, $username, true, $extPid);
            sas_json_out($ok, $msg);
        }
        if (in_array($action, array('sas_activate_card', 'sas_activate_credit', 'sas_activate_reward'), true)
            && function_exists('app_maintenance_blocks') && app_maintenance_blocks('activate', $config)) {
            sas_json_out(false, app_maintenance_message('activate', $lang));
        }
        $username = trim((string) post('id', ''));
        $fields = array(
            'field' => post('field', ''),
            'value' => post('value', ''),
            'enabled' => post('enabled', ''),
            'profile_id' => post('profile_id', '0'),
            'profile_name' => post('profile_name', ''),
            'units' => post('units', '1'),
            'pin' => post('pin', ''),
            'card_id' => post('card_id', '0'),
            'send_whatsapp' => post('send_whatsapp', '0'),
            'send_old_debts' => post('send_old_debts', '0'),
            'pay_mode' => post('pay_mode', 'cash'),
            'wa_template' => post('wa_template', 'activation'),
            'amount' => post('amount', ''),
            'ftth' => post('ftth', '0'),
            'defer_whatsapp' => 1,
        );
        $bgActivate = in_array($action, array('sas_activate_card', 'sas_activate_credit', 'sas_activate_reward'), true);
        if ($bgActivate) {
            @ignore_user_abort(true);
            if (function_exists('set_time_limit')) {
                @set_time_limit(120);
            }
        }
        if ($bgActivate && function_exists('app_session_close')) {
            app_session_close();
        }
        list($ok, $msg, $extra) = sas_write_user($pdo, $config, $action, $username, $fields);
        if ($bgActivate && !$ok && function_exists('activity_log')) {
                $sid = 0;
                $cacheLog = function_exists('sas_cache_get') ? sas_cache_get($pdo, $username) : null;
                if ($cacheLog && !empty($cacheLog['local_subscriber_id'])) {
                    $sid = (int) $cacheLog['local_subscriber_id'];
                }
                activity_log(
                    $pdo,
                    $sid,
                    'subscriber',
                    $sid,
                    'activate_fail',
                    $username . ': ما تفعّل وما انسجل بيع',
                    ($msg !== '' ? $msg : 'الساس ما أكد التفعيل') . "\nما انحسبت فلوس وما انفتحت فاتورة."
                );
        }
        if ($bgActivate) {
            sas_json_flush($ok, $msg, is_array($extra) ? $extra : array());
            if ($ok && function_exists('activate_run_pending_whatsapp')) {
                activate_run_pending_whatsapp($pdo, $config);
            }
            if ($ok && !empty($GLOBALS['activate_wa_notify']) && function_exists('sas_notify_activation_whatsapp')) {
                $waNote = $GLOBALS['activate_wa_notify'];
                unset($GLOBALS['activate_wa_notify']);
                sas_notify_activation_whatsapp(
                    $pdo,
                    $config,
                    isset($waNote['username']) ? $waNote['username'] : $username,
                    !empty($waNote['send_old']),
                    isset($waNote['pay_mode']) ? $waNote['pay_mode'] : 'cash'
                );
            }
            exit;
        }
        sas_json_out($ok, $msg, is_array($extra) ? $extra : array());
    }

    if ($action === 'sas_activate_status') {
        $username = trim((string) post('id', ''));
        if ($username === '') {
            sas_json_out(false, 'ماكو يوزر');
        }
        if (function_exists('user_can_access_sas_username') && !user_can_access_sas_username($pdo, $username)) {
            sas_json_out(false, $lang === 'en' ? 'No access to this SAS user' : 'ما عندك صلاحية لهذا المشترك');
        }
        $done = false;
        $cacheNow = function_exists('sas_cache_get') ? sas_cache_get($pdo, $username) : null;
        $expireTs = ($cacheNow && !empty($cacheNow['expire_at'])) ? strtotime((string) $cacheNow['expire_at']) : 0;
        $sidNow = ($cacheNow && !empty($cacheNow['local_subscriber_id'])) ? (int) $cacheNow['local_subscriber_id'] : 0;
        if ($sidNow > 0) {
            try {
                $stAct = $pdo->prepare(
                    'SELECT id FROM activity_logs
                     WHERE subscriber_id = :s AND action = "activate"
                       AND created_at >= DATE_SUB(NOW(), INTERVAL 4 MINUTE)
                     ORDER BY id DESC LIMIT 1'
                );
                $stAct->execute(array(':s' => $sidNow));
                if ((int) $stAct->fetchColumn() > 0 && $expireTs > time()) {
                    $done = true;
                }
            } catch (Exception $e) {
                $done = false;
            }
        }
        sas_json_out($done, $done ? 'تم التفعيل' : '', array('done' => $done ? 1 : 0));
    }

    if ($action === 'sas_transfer_company') {
        $username = trim((string) post('id', ''));
        // دعم id بصيغة username|accountId من صف الجدول
        $srcAccPosted = (int) post('source_account_id', '0');
        if (strpos($username, '|') !== false) {
            $bits = explode('|', $username, 2);
            $username = trim((string) $bits[0]);
            if ($srcAccPosted <= 0 && isset($bits[1])) {
                $srcAccPosted = (int) $bits[1];
            }
        }
        $targetAccId = (int) post('target_account_id', '0');
        $targetCoId = (int) post('target_company_id', '0');
        $newPass = trim((string) post('password', ''));
        if ($username === '' || ($targetAccId <= 0 && $targetCoId <= 0)) {
            sas_json_out(false, $lang === 'en' ? 'Pick a target company' : 'اختر الشركة الهدف');
        }
        if (function_exists('user_can_access_sas_username') && !user_can_access_sas_username($pdo, $username)) {
            sas_json_out(false, $lang === 'en' ? 'No access to this user' : 'ما عندك صلاحية لهذا المشترك');
        }
        $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
        $cache = null;
        // اجلب صف الرسلر المصدر تحديداً — لا تخلط إيرث مع نور لنفس اليوزر
        if ($srcAccPosted > 0 && $tid > 0) {
            try {
                $stSrc = $pdo->prepare(
                    'SELECT * FROM sas_users_cache
                     WHERE tenant_id = :t AND LOWER(username) = LOWER(:u) AND sas_account_id = :a
                     LIMIT 1'
                );
                $stSrc->execute(array(':t' => $tid, ':u' => $username, ':a' => $srcAccPosted));
                $cache = $stSrc->fetch(PDO::FETCH_ASSOC);
            } catch (Exception $eSrc) {
                $cache = null;
            }
        }
        if (!$cache && function_exists('sas_cache_get')) {
            $cache = sas_cache_get($pdo, $username);
        }
        if (!$cache) {
            sas_json_out(false, 'المشترك مو موجود بالكاش');
        }
        $srcAccId = !empty($cache['sas_account_id']) ? (int) $cache['sas_account_id'] : $srcAccPosted;
        $srcProvider = !empty($cache['provider']) ? strtolower(trim((string) $cache['provider'])) : 'sas';
        $srcCo = !empty($cache['company_id']) ? (int) $cache['company_id'] : 0;
        $targetAcc = null;
        if (function_exists('tenant_sas_accounts_list') && $tid > 0) {
            foreach (tenant_sas_accounts_list($pdo, $tid) as $a) {
                $aid = isset($a['id']) ? (int) $a['id'] : 0;
                $acid = !empty($a['company_id']) ? (int) $a['company_id'] : 0;
                if ($targetAccId > 0 && $aid === $targetAccId) {
                    $targetAcc = $a;
                    break;
                }
                if ($targetAccId <= 0 && $targetCoId > 0 && $acid === $targetCoId) {
                    $targetAcc = $a;
                    break;
                }
            }
        }
        if (!$targetAcc) {
            sas_json_out(false, $lang === 'en' ? 'Target company not found' : 'الشركة الهدف غير موجودة');
        }
        $dstCo = !empty($targetAcc['company_id']) ? (int) $targetAcc['company_id'] : 0;
        $dstName = !empty($targetAcc['label']) ? (string) $targetAcc['label'] : '';
        if ($dstCo > 0 && function_exists('platform_company_row')) {
            $coRow = platform_company_row($pdo, $dstCo);
            if ($coRow && !empty($coRow['name'])) {
                $dstName = (string) $coRow['name'];
            }
        }
        if ($dstName === '') {
            $dstName = function_exists('tenant_sas_account_is_earthlink') && tenant_sas_account_is_earthlink($pdo, $targetAcc)
                ? 'Earthlink' : 'SAS';
        }
        if ($srcCo > 0 && $dstCo > 0 && $srcCo === $dstCo) {
            sas_json_out(false, $lang === 'en' ? 'Already on this company' : 'المشترك أصلاً بهالشركة');
        }
        $isElTarget = function_exists('tenant_sas_account_is_earthlink') && tenant_sas_account_is_earthlink($pdo, $targetAcc);
        $host = isset($targetAcc['sas_host']) ? $targetAcc['sas_host'] : '';
        $lu = isset($targetAcc['sas_username']) ? $targetAcc['sas_username'] : '';
        $lp = isset($targetAcc['sas_password']) ? $targetAcc['sas_password'] : '';
        $alt = ($dstCo > 0 && function_exists('earthlink_company_alt_host'))
            ? earthlink_company_alt_host($pdo, $dstCo) : '';

        if ($isElTarget) {
            if (!function_exists('earthlink_user_exists') || !function_exists('earthlink_create_user')) {
                sas_json_out(false, 'دوال إيرث غير مكتملة');
            }
            $ex = earthlink_user_exists($host, $lu, $lp, $username, $alt);
            if (!empty($ex['ok']) && !empty($ex['exists'])) {
                sas_json_out(false, ($lang === 'en'
                    ? ('Username already reserved at ' . $dstName)
                    : ('اليوزر محجوز مسبقاً لدى الشركة ' . $dstName)), array(
                    'exists' => 1,
                    'company' => $dstName,
                ));
            }
            if ($newPass === '') {
                $newPass = substr(preg_replace('/[^a-zA-Z0-9]/', '', $username . 'Aa1'), 0, 10);
                if (strlen($newPass) < 6) {
                    $newPass = 'Aa' . substr(md5($username), 0, 6);
                }
            }
            $created = earthlink_create_user($host, $lu, $lp, $username, $newPass, '', $alt);
            if (!empty($created['exists'])) {
                sas_json_out(false, ($lang === 'en'
                    ? ('Username already reserved at ' . $dstName)
                    : ('اليوزر محجوز مسبقاً لدى الشركة ' . $dstName)), array(
                    'exists' => 1,
                    'company' => $dstName,
                ));
            }
            if (empty($created['ok'])) {
                sas_json_out(false, isset($created['error']) ? $created['error'] : 'فشل الإنشاء على إيرث');
            }
            // حدّث كاش إيرث بسرعة حتى يظهر اليوزر
            if (function_exists('earthlink_sync_to_cache')) {
                @earthlink_sync_to_cache(
                    $pdo,
                    $tid,
                    $host,
                    $lu,
                    $lp,
                    $dstCo,
                    $alt,
                    isset($targetAcc['id']) ? (int) $targetAcc['id'] : 0
                );
            }
            $okMsg = $lang === 'en'
                ? ('User pulled to ' . $dstName)
                : ('تم سحب اليوزر إلى ' . $dstName);
            if (function_exists('activity_log')) {
                activity_log(
                    $pdo,
                    !empty($cache['local_subscriber_id']) ? (int) $cache['local_subscriber_id'] : null,
                    'subscriber',
                    !empty($cache['local_subscriber_id']) ? (int) $cache['local_subscriber_id'] : 0,
                    'sas_withdrawn',
                    'سُحب المشترك ' . $username . ' من وكالتك إلى وكالة ثانية.',
                    $username
                );
            }
            sas_json_out(true, $okMsg, array(
                'company' => $dstName,
                'provider' => 'earthlink',
                'username' => $username,
            ));
        }

        // هدف ساس: أنشئ يوزر على حساب الريسلر الهدف
        $GLOBALS['sas_force_account'] = $targetAcc;
        if ($newPass === '') {
            $newPass = substr(preg_replace('/[^a-zA-Z0-9]/', '', $username . 'Aa1'), 0, 10);
            if (strlen($newPass) < 6) {
                $newPass = 'Aa' . substr(md5($username), 0, 6);
            }
        }
        $profileId = !empty($cache['profile_id']) ? (int) $cache['profile_id'] : 0;
        $alreadyOnTarget = false;
        $api = function_exists('sas_page_connector') ? sas_page_connector($config) : null;
        if ($api && method_exists($api, 'findUserByUsername')) {
            $found = $api->findUserByUsername($username);
            if (is_array($found) && function_exists('sas_extract_user_id') && sas_extract_user_id($found) > 0) {
                $alreadyOnTarget = true;
            }
        }
        if (!$alreadyOnTarget) {
            list($okC, $msgC) = sas_write_user($pdo, $config, 'sas_create', '', array(
                'username' => $username,
                'password' => $newPass,
                'confirm_password' => $newPass,
                'profile_id' => $profileId,
                'profile_name' => !empty($cache['profile_name']) ? $cache['profile_name'] : '',
                'firstname' => !empty($cache['firstname']) ? $cache['firstname'] : (!empty($cache['display_name']) ? $cache['display_name'] : ''),
            ));
            if (!$okC) {
                $low = strtolower((string) $msgC);
                if (strpos($low, 'exist') !== false || strpos($msgC, 'موجود') !== false || strpos($msgC, 'محجوز') !== false) {
                    $alreadyOnTarget = true;
                } else {
                    sas_json_out(false, $msgC !== '' ? $msgC : 'فشل النقل');
                }
            }
        }
        // إن السحب من إيرث إلى ساس: احذف صف إيرث من كاش هالوكالة حتى ينزل العدد فوراً
        if ($srcProvider === 'earthlink' && $srcAccId > 0 && $tid > 0) {
            try {
                $pdo->prepare(
                    "DELETE FROM sas_users_cache
                     WHERE tenant_id = :t AND sas_account_id = :a AND LOWER(username) = LOWER(:u)
                       AND provider = 'earthlink'"
                )->execute(array(':t' => $tid, ':a' => $srcAccId, ':u' => $username));
            } catch (Exception $eDelEl) {
            }
        }
        $okMsg = $lang === 'en'
            ? ('User pulled to ' . $dstName . ($alreadyOnTarget ? ' (already existed)' : ''))
            : ('تم سحب اليوزر إلى ' . $dstName . ($alreadyOnTarget ? ' (كان موجوداً مسبقاً)' : ''));
        if (function_exists('activity_log')) {
            activity_log(
                $pdo,
                !empty($cache['local_subscriber_id']) ? (int) $cache['local_subscriber_id'] : null,
                'subscriber',
                !empty($cache['local_subscriber_id']) ? (int) $cache['local_subscriber_id'] : 0,
                'sas_withdrawn',
                'سُحب المشترك ' . $username . ' من وكالتك إلى وكالة ثانية.',
                $username
            );
        }
        sas_json_out(true, $okMsg, array(
            'company' => $dstName,
            'provider' => 'sas',
            'username' => $username,
            'already' => $alreadyOnTarget ? 1 : 0,
        ));
    }

    if ($action === 'bulk_disconnect') {
        $ids = isset($_POST['ids']) && is_array($_POST['ids']) ? $_POST['ids'] : array();
        $okN = 0;
        $failN = 0;
        foreach ($ids as $raw) {
            $username = trim((string) $raw);
            if ($username === '') {
                continue;
            }
            list($ok, $msg) = sas_write_user($pdo, $config, 'sas_disconnect', $username, array());
            if ($ok) {
                $okN++;
            } else {
                $failN++;
            }
        }
        sas_json_out($okN > 0, 'قطع اتصال: ' . $okN . ($failN ? (' — فشل ' . $failN) : ''), array(
            'ok_n' => $okN,
            'fail_n' => $failN,
        ));
    }

    if ($action === 'sas_update_rental') {
        $username = trim((string) post('id', ''));
        $deviceId = trim((string) post('device_id', ''));
        $enabled = ($deviceId !== '');
        $opts = array(
            'charge_rent' => post('charge_rent', '0') === '1',
            'refund_rent' => post('refund_rent', '0') === '1',
        );
        // إذا ما أُرسلت الخيارات (طلبات قديمة) — سلوك الإضافة التلقائي يبقى كما كان
        if (!isset($_POST['charge_rent']) && !isset($_POST['refund_rent'])) {
            $opts = array();
        }
        if (!function_exists('sas_save_user_rental')) {
            sas_json_out(false, 'ملف الإيجار غير مكتمل');
        }
        try {
            list($ok, $msg, $extra) = sas_save_user_rental($pdo, $config, $username, $enabled, $deviceId, $opts);
        } catch (Exception $eRent) {
            sas_json_out(false, 'تعذر حفظ جهاز الإيجار');
        }
        sas_json_out($ok, $msg, is_array($extra) ? $extra : array());
    }

    if ($action === 'sas_update_debt') {
        $username = trim((string) post('id', ''));
        $amount = (float) post('amount', '0');
        if ($username === '') {
            sas_json_out(false, 'مشترك غير محدد');
        }
        if (!function_exists('apply_subscriber_unpaid_total_update')) {
            sas_json_out(false, 'ملف الديون غير مكتمل');
        }
        $cache = sas_cache_get($pdo, $username);
        if (!$cache) {
            sas_json_out(false, 'المشترك مو موجود بكاش SAS — حدّث القائمة');
        }
        list($localId, $err) = sas_cache_ensure_local($pdo, $config, $cache);
        if ($localId <= 0) {
            sas_json_out(false, $err !== '' ? $err : 'تعذر ربط المشترك');
        }
        list($ok, $msg, $total) = apply_subscriber_unpaid_total_update($pdo, $localId, $amount);
        $currency = isset($config['currency']) ? $config['currency'] : 'IQD';
        sas_json_out($ok, $msg, array(
            'local_id' => $localId,
            'debt' => $total,
            'debt_text' => function_exists('money_format_iqd') ? money_format_iqd($total, $currency) : (string) (int) $total,
        ));
    }

    if ($action === 'sas_add_debt' || $action === 'sas_list_debts' || $action === 'sas_delete_debt') {
        if (function_exists('user_can_edit_debts') && !user_can_edit_debts()) {
            sas_json_out(false, function_exists('debt_edit_denied_message') ? debt_edit_denied_message() : 'ماكو صلاحية تعديل الديون');
        }
        $username = trim((string) post('id', ''));
        if ($username === '') {
            sas_json_out(false, 'مشترك غير محدد');
        }
        $cache = function_exists('sas_cache_get') ? sas_cache_get($pdo, $username) : null;
        if (!$cache) {
            sas_json_out(false, 'المشترك مو موجود بكاش SAS — حدّث القائمة');
        }
        list($localId, $err) = function_exists('sas_cache_ensure_local')
            ? sas_cache_ensure_local($pdo, $config, $cache)
            : array(0, 'تعذر ربط المشترك');
        if ($localId <= 0) {
            sas_json_out(false, $err !== '' ? $err : 'تعذر ربط المشترك');
        }
        $currency = isset($config['currency']) ? $config['currency'] : 'IQD';

        if ($action === 'sas_list_debts') {
            $st = $pdo->prepare(
                'SELECT id, month_label, amount, notes, due_date
                 FROM invoices
                 WHERE subscriber_id = :sid AND status = "unpaid"
                 ORDER BY id DESC'
            );
            $st->execute(array(':sid' => $localId));
            $rows = $st->fetchAll();
            $out = array();
            foreach ($rows as $r) {
                $amt = (float) $r['amount'];
                $ml = isset($r['month_label']) ? (string) $r['month_label'] : '';
                $out[] = array(
                    'id' => (int) $r['id'],
                    'month_label' => $ml,
                    'month_text' => function_exists('month_short_label') ? month_short_label($ml) : $ml,
                    'amount' => $amt,
                    'amount_text' => function_exists('money_format_iqd') ? money_format_iqd($amt, $currency) : (string) (int) $amt,
                    'notes' => isset($r['notes']) ? (string) $r['notes'] : '',
                    'due_date' => isset($r['due_date']) ? (string) $r['due_date'] : '',
                );
            }
            $total = function_exists('subscriber_unpaid_total') ? subscriber_unpaid_total($pdo, $localId) : 0;
            sas_json_out(true, '', array(
                'local_id' => $localId,
                'debts' => $out,
                'debt' => $total,
                'debt_text' => function_exists('money_format_iqd') ? money_format_iqd($total, $currency) : (string) (int) $total,
            ));
        }

        if ($action === 'sas_delete_debt') {
            $invoiceId = (int) post('invoice_id', '0');
            if ($invoiceId <= 0 || !function_exists('apply_unpaid_invoice_delete')) {
                sas_json_out(false, 'دين غير صالح');
            }
            list($ok, $msg) = apply_unpaid_invoice_delete($pdo, $invoiceId, $localId);
            $total = function_exists('subscriber_unpaid_total') ? subscriber_unpaid_total($pdo, $localId) : 0;
            sas_json_out($ok, $msg, array(
                'local_id' => $localId,
                'invoice_id' => $invoiceId,
                'debt' => $total,
                'debt_text' => function_exists('money_format_iqd') ? money_format_iqd($total, $currency) : (string) (int) $total,
            ));
        }

        // sas_add_debt
        $rawKind = (string) post('debt_kind', 'month');
        if ($rawKind === 'item') {
            $debtKind = 'item';
        } elseif ($rawKind === 'month_rent') {
            $debtKind = 'month_rent';
        } else {
            $debtKind = 'month';
        }
        $amount = (float) post('amount', '0');
        $monthLabel = trim((string) post('month_label', date('Y-m')));
        $notes = trim((string) post('notes', ''));
        $sendWa = post('send_whatsapp') === '1';
        if ($amount <= 0) {
            sas_json_out(false, 'أدخل مبلغ الدين');
        }
        if (!function_exists('insert_opening_debts')) {
            sas_json_out(false, 'ملف الديون غير مكتمل');
        }
        $oldDebtLines = function_exists('debt_unpaid_lines') ? debt_unpaid_lines($pdo, $localId) : array();
        $added = insert_opening_debts($pdo, $localId, array(
            'debt_kind' => array($debtKind),
            'debt_amount' => array($amount),
            'debt_month' => array($monthLabel),
            'debt_notes' => array($notes),
        ));
        if (empty($added['count'])) {
            sas_json_out(false, $debtKind === 'month_rent' ? 'هذا المشترك ما عنده إيجار أو المبلغ غير صالح' : 'ما انضاف دين — راجع البيانات');
        }
        $total = function_exists('subscriber_unpaid_total') ? subscriber_unpaid_total($pdo, $localId) : 0;
        $waNote = '';
        if ($sendWa && function_exists('debt_created_message') && function_exists('whatsapp_send')) {
            $info = $pdo->prepare('SELECT name, phone FROM subscribers WHERE id = :id');
            $info->execute(array(':id' => $localId));
            $subRow = $info->fetch();
            if ($subRow && !empty($subRow['phone'])) {
                $mlStore = $monthLabel;
                if ($debtKind === 'item' && ($mlStore === '' || preg_match('/^\d{4}-\d{2}$/', $mlStore))) {
                    $mlStore = 'غرض';
                } elseif ($mlStore === '') {
                    $mlStore = date('Y-m');
                }
                $newDebtLines = (isset($added['lines']) && is_array($added['lines'])) ? $added['lines'] : array();
                if (!$newDebtLines) {
                    $newDebtLines = array(array(
                        'month' => $mlStore,
                        'amount' => isset($added['sum']) ? $added['sum'] : $amount,
                        'notes' => $notes,
                    ));
                }
                $currencyWa = isset($config['currency']) ? $config['currency'] : 'د.ع';
                $msgWa = function_exists('debt_added_customer_message')
                    ? debt_added_customer_message($subRow['name'], $newDebtLines, $oldDebtLines, $currencyWa)
                    : debt_created_message(array(
                        'name' => $subRow['name'],
                        'phone' => $subRow['phone'],
                        'month_label' => $mlStore,
                        'amount' => isset($added['sum']) ? $added['sum'] : $amount,
                        'debt_total' => $total,
                        'notes' => $notes,
                    ), $config);
                $result = whatsapp_send($config, $subRow['phone'], $msgWa, 'debt_created');
                if (function_exists('log_message')) {
                    log_message($pdo, $localId, $result);
                }
                if (!empty($result['success'])) {
                    $waNote = ' + واتساب';
                } else {
                    $waNote = ' (واتساب: ' . (function_exists('whatsapp_fail_user_message') ? whatsapp_fail_user_message($result) : 'فشل') . ')';
                }
            }
        }
        sas_json_out(true, 'تمت إضافة الدين' . $waNote, array(
            'local_id' => $localId,
            'debt' => $total,
            'debt_text' => function_exists('money_format_iqd') ? money_format_iqd($total, $currency) : (string) (int) $total,
            'added' => isset($added['sum']) ? $added['sum'] : $amount,
        ));
    }

    if ($action === 'sas_update_grace') {
        $username = trim((string) post('id', ''));
        $raw = trim((string) post('value', ''));
        if (!function_exists('sas_save_user_grace_days')) {
            sas_json_out(false, 'تعذر حفظ أيام السماح');
        }
        $rawLow = function_exists('mb_strtolower') ? mb_strtolower($raw, 'UTF-8') : strtolower($raw);
        $isSys = ($raw === ''
            || strcasecmp($raw, 'system') === 0
            || strcasecmp($raw, 'sys') === 0
            || $raw === 'حسب النظام'
            || strpos($raw, 'حسب النظام') === 0
            || $raw === 'افتراضي'
            || strpos($raw, 'افتراضي') === 0
            || stripos($rawLow, 'default') === 0
            || strpos($rawLow, 'system') === 0);
        if (!$isSys && !preg_match('/^\d+$/', $raw)) {
            sas_json_out(false, $lang === 'en'
                ? 'Enter a number, or leave empty / type default for system'
                : 'اكتب رقماً فقط، أو اتركه فارغاً / اكتب «افتراضي»');
        }
        list($ok, $msg, $saved) = sas_save_user_grace_days(
            $pdo,
            $config,
            $username,
            $isSys ? 'system' : $raw
        );
        $label = $isSys
            ? (function_exists('subscriber_grace_label')
                ? subscriber_grace_label(array('grace_days' => null), $config, $lang)
                : 'حسب النظام')
            : (string) (int) $saved;
        sas_json_out($ok, $msg, array(
            'value' => $label,
            'raw' => $isSys ? 'system' : (string) (int) $saved,
            'is_system' => $isSys ? 1 : 0,
        ));
    }

    if ($action === 'bulk_activate') {
        if (function_exists('app_maintenance_blocks') && app_maintenance_blocks('activate', $config)) {
            flash('error', app_maintenance_message('activate', $lang));
            sas_page_redirect();
        }
        $ids = isset($_POST['ids']) && is_array($_POST['ids']) ? $_POST['ids'] : array();
        $payMode = post('pay_mode') === 'credit' ? 'credit' : 'cash';
        $payFor = (isset($_POST['pay_for']) && is_array($_POST['pay_for'])) ? $_POST['pay_for'] : array();
        $sendWa = post('send_whatsapp') === '1';
        $sendOld = post('send_old_debts') === '1';
        $jobs = array();
        foreach ($ids as $rawId) {
            $username = trim((string) $rawId);
            if ($username === '') {
                continue;
            }
            $personPay = $payMode;
            if (isset($payFor[$username]) && ($payFor[$username] === 'credit' || $payFor[$username] === 'cash')) {
                $personPay = (string) $payFor[$username];
            }
            $cache = function_exists('sas_cache_get') ? sas_cache_get($pdo, $username) : null;
            $blocked = (function_exists('user_can_access_sas_username') && !user_can_access_sas_username($pdo, $username)) ? 1 : 0;
            $jobs[] = array(
                'username' => $username,
                'profile_id' => ($cache && !empty($cache['profile_id'])) ? (int) $cache['profile_id'] : 0,
                'profile_name' => ($cache && !empty($cache['profile_name'])) ? (string) $cache['profile_name'] : '',
                'pay' => $personPay,
                'blocked' => $blocked,
            );
        }
        if (!$jobs) {
            flash('error', 'حدد مشتركاً واحداً على الأقل');
            sas_page_redirect();
        }
        $previewCards = (isset($_SESSION['sas_unused_ui_v6']) && is_array($_SESSION['sas_unused_ui_v6']))
            ? $_SESSION['sas_unused_ui_v6']
            : array();
        if ($previewCards) {
            $shortNow = sas_bulk_cards_short($previewCards, $jobs);
            if ($shortNow !== '') {
                flash('error', $shortNow);
                if (function_exists('activity_log')) {
                    activity_log($pdo, 0, 'subscriber', 0, 'bulk_activate_fail', $shortNow, 'ما انحسبت فلوس وما انفتحت فاتورة.');
                }
                sas_page_redirect();
            }
        }
        if (function_exists('app_finish_and_continue')) {
            app_finish_and_continue('sas.php');
        }
        $cardPool = $previewCards;
        if (!$cardPool && function_exists('sas_page_connector') && function_exists('sas_unused_cards_cached')) {
            $apiCards = sas_page_connector($config);
            if ($apiCards) {
                $loaded = sas_unused_cards_cached($apiCards, false);
                if (is_array($loaded)) {
                    $cardPool = $loaded;
                }
            }
        }
        $shortLater = sas_bulk_cards_short($cardPool, $jobs);
        if ($shortLater !== '') {
            if (function_exists('activity_log')) {
                activity_log($pdo, 0, 'subscriber', 0, 'bulk_activate_fail', $shortLater, 'ما انحسبت فلوس وما انفتحت فاتورة.');
            }
            exit;
        }
        $spentPins = array();
        $okN = 0;
        $failN = 0;
        $lines = array();
        foreach ($jobs as $job) {
            $username = $job['username'];
            $personPay = $job['pay'];
            $modeWord = ($personPay === 'credit') ? 'آجل' : 'نقد';
            $profileId = (int) $job['profile_id'];
            $profileName = (string) $job['profile_name'];
            $summary = '';
            $details = '';
            $loggedOk = false;
            if (!empty($job['blocked'])) {
                $failN++;
                $summary = $username . ': ما تفعّل — ما عندك صلاحية، وما انسجل بيع';
                $details = 'ما انحسبت فلوس وما انفتحت فاتورة.';
            } elseif (!function_exists('sas_write_user')) {
                $failN++;
                $summary = $username . ': ما تفعّل — ملف الساس ناقص، وما انسجل بيع';
                $details = 'ما انحسبت فلوس وما انفتحت فاتورة.';
            } else {
                $matched = function_exists('sas_cards_filter_cached')
                    ? sas_cards_filter_cached($cardPool, $profileId, $profileName)
                    : array();
                $ok = false;
                $msg = '';
                $tried = 0;
                foreach ($matched as $card) {
                    $pin = (is_array($card) && isset($card['pin'])) ? trim((string) $card['pin']) : '';
                    if ($pin === '' || isset($spentPins[$pin])) {
                        continue;
                    }
                    $spentPins[$pin] = 1;
                    $tried++;
                    list($ok, $msg) = sas_write_user($pdo, $config, 'sas_activate_card', array(
                        'pin' => $pin,
                        'card_id' => (is_array($card) && isset($card['id'])) ? (string) $card['id'] : '0',
                        'profile_id' => (string) $profileId,
                        'profile_name' => $profileName,
                        'send_whatsapp' => $sendWa ? '1' : '0',
                        'send_old_debts' => $sendOld ? '1' : '0',
                        'pay_mode' => $personPay,
                    ));
                    if ($ok) {
                        break;
                    }
                    $low = strtolower((string) $msg);
                    if (strpos($low, 'فشل الدخول') !== false || strpos($low, 'login') !== false) {
                        break;
                    }
                    if ($tried >= 5) {
                        break;
                    }
                }
                if (!$ok && $tried === 0) {
                    $msg = 'ماكو كرت شاغر لهاي الفئة';
                }
                $msg = trim((string) $msg);
                if ($ok && strpos($msg, 'محلي:') !== false) {
                    $okN++;
                    $loggedOk = true;
                    $summary = $username . ': تفعّل بالساس بس التسجيل المحلي فشل';
                    $details = $msg . "\nالخط اشتغل. تأكد الفاتورة يدوياً، يمكن ما انسجل البيع.";
                } elseif ($ok) {
                    $okN++;
                    $loggedOk = true;
                    $summary = $username . ': تفعّل بالساس وانسجل ' . $modeWord;
                    $details = ($msg !== '' ? $msg : 'تم التفعيل') . "\nانسجل بيع " . $modeWord . ' بعد ما الساس أكد إن الخط تفعّل.';
                } else {
                    $failN++;
                    $summary = $username . ': ما تفعّل بالساس وما انسجل بيع';
                    $details = ($msg !== '' ? $msg : 'الساس ما أكد التفعيل') . "\nما انحسبت فلوس وما انفتحت فاتورة.";
                }
            }
            $lines[] = $summary;
            if (function_exists('activity_log')) {
                $sid = 0;
                $cacheLog = function_exists('sas_cache_get') ? sas_cache_get($pdo, $username) : null;
                if ($cacheLog && !empty($cacheLog['local_subscriber_id'])) {
                    $sid = (int) $cacheLog['local_subscriber_id'];
                }
                activity_log(
                    $pdo,
                    $sid,
                    'subscriber',
                    $sid,
                    $loggedOk ? 'bulk_activate' : 'bulk_activate_fail',
                    $summary,
                    $details
                );
            }
        }
        exit;
    }

    if ($action === 'remind_debt' || $action === 'bulk_remind_debt') {
        $ids = array();
        if ($action === 'remind_debt') {
            $ids[] = post('id', '');
        } else {
            $ids = isset($_POST['ids']) && is_array($_POST['ids']) ? $_POST['ids'] : array();
        }
        $okN = 0;
        $failN = 0;
        foreach ($ids as $raw) {
            $username = trim((string) $raw);
            if ($username === '') {
                continue;
            }
            $cache = sas_cache_get($pdo, $username);
            $localId = 0;
            if ($cache && function_exists('sas_cache_ensure_local')) {
                list($localId) = sas_cache_ensure_local($pdo, $config, $cache);
            }
            if ($localId <= 0) {
                $failN++;
                continue;
            }
            $st = $pdo->prepare('SELECT id, name, phone FROM subscribers WHERE id = :id');
            $st->execute(array(':id' => $localId));
            $sub = $st->fetch();
            if (!$sub) {
                $failN++;
                continue;
            }
            $debt = subscriber_unpaid_total($pdo, $localId);
            if ($debt <= 0) {
                continue;
            }
            $msg = reminder_message(array(
                'name' => $sub['name'],
                'phone' => $sub['phone'],
                'month_label' => date('Y-m'),
                'amount' => $debt,
                'debt_total' => $debt,
                'notes' => '',
            ), $config);
            $result = whatsapp_send($config, $sub['phone'], $msg, 'reminder_debt');
            log_message($pdo, $localId, $result);
            if (!empty($result['success'])) {
                $okN++;
            } else {
                $failN++;
            }
        }
        flash($okN > 0 ? 'success' : 'error', 'تذكير دين: نجح ' . $okN . ($failN ? (' / فشل ' . $failN) : ''));
        sas_page_redirect();
    }

    if ($action === 'remind_days') {
        $username = trim((string) post('id', ''));
        list($localId, $err) = sas_resolve_local_from_username($pdo, $config, $username);
        if ($localId <= 0) {
            flash('error', $err !== '' ? $err : 'تعذر الإرسال');
            sas_page_redirect();
        }
        $st = $pdo->prepare('SELECT * FROM subscribers WHERE id = :id');
        $st->execute(array(':id' => $localId));
        $sub = $st->fetch();
        $cache = sas_cache_get($pdo, $username);
        $days = 0;
        if ($cache && !empty($cache['expire_at'])) {
            $days = function_exists('sas_remaining_days')
                ? (int) sas_remaining_days($cache['expire_at'])
                : (int) round((strtotime(date('Y-m-d', strtotime($cache['expire_at']))) - strtotime(date('Y-m-d'))) / 86400);
        }
        $body = days_left_message(array(
            'name' => $sub ? $sub['name'] : $username,
            'phone' => $sub ? $sub['phone'] : '',
            'days' => $days,
        ), $config);
        $result = whatsapp_send($config, $sub ? $sub['phone'] : '', $body, 'days_left');
        log_message($pdo, $localId, $result);
        flash(!empty($result['success']) ? 'success' : 'error', !empty($result['success']) ? 'تم إرسال الأيام المتبقية' : whatsapp_fail_user_message($result));
        sas_page_redirect();
    }

    if ($action === 'retry_message') {
        $logId = (int) post('log_id', '0');
        $username = trim((string) post('id', ''));
        list($localId) = sas_resolve_local_from_username($pdo, $config, $username);
        list($flashKind, $flashMsg) = wa_resend_request($pdo, array($logId));
        flash($flashKind, $flashMsg);
        sas_page_redirect();
    }

    flash('info', 'الحذف من صفحة تفاصيل المشترك حتى ما تضيع الديون');
    sas_page_redirect();
}

$q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
$subFilter = isset($_GET['sub']) ? (string) $_GET['sub'] : '';
if (!function_exists('sas_cache_filter_sql') || sas_cache_filter_sql($subFilter) === '') {
    $subFilter = '';
}
$parentFilter = isset($_GET['parent']) ? trim((string) $_GET['parent']) : '';
if (strlen($parentFilter) > 80) {
    $parentFilter = '';
}
$withSubs = !isset($_GET['subs']) || (string) $_GET['subs'] !== '0';
$profFilter = isset($_GET['prof']) ? trim((string) $_GET['prof']) : '';
if (strlen($profFilter) > 150) {
    $profFilter = '';
}
$connFilter = isset($_GET['conn']) ? (string) $_GET['conn'] : '';
if ($connFilter !== 'online' && $connFilter !== 'offline') {
    $connFilter = '';
}
$rentFilter = isset($_GET['rent']) ? (string) $_GET['rent'] : '';
if ($rentFilter !== '1' && $rentFilter !== '0') {
    $rentFilter = '';
}
$companyFilter = isset($_GET['company']) ? (int) $_GET['company'] : 0;
if ($companyFilter < 0) {
    $companyFilter = 0;
}
$GLOBALS['parentFilter'] = $parentFilter;
$GLOBALS['sasWithSubs'] = $withSubs;
$GLOBALS['sasProfFilter'] = $profFilter;
$GLOBALS['sasConnFilter'] = $connFilter;
$GLOBALS['sasRentFilter'] = $rentFilter;
$GLOBALS['sasCompanyFilter'] = $companyFilter;
// لوكو افتراضي لصفوف الوكالة إن ماكو company_id بالصف
$GLOBALS['sas_row_company_id'] = 0;
try {
    $tidLogo = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    if ($tidLogo > 0 && function_exists('tenant_row')) {
        $tLogo = tenant_row($pdo, $tidLogo);
        if ($tLogo && !empty($tLogo['sas_company_id'])) {
            $GLOBALS['sas_row_company_id'] = (int) $tLogo['sas_company_id'];
        }
    }
} catch (Exception $e) {
}

$cacheCount = 0;
$sasAjaxEarly = isset($_GET['ajax']) ? (string) $_GET['ajax'] : '';
try {
    if ($sasAjaxEarly === '' && isset($_SERVER['REQUEST_METHOD']) && strtoupper((string) $_SERVER['REQUEST_METHOD']) === 'GET' && function_exists('app_session_close')) {
        app_session_close();
    }
    $tidCnt = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    $stCnt = $pdo->prepare('SELECT COUNT(*) FROM sas_users_cache WHERE tenant_id = :t');
    $stCnt->execute(array(':t' => $tidCnt));
    $cacheCount = (int) $stCnt->fetchColumn();
} catch (Exception $e) {
    $cacheCount = 0;
    if ($pageError === '') {
        $pageError = $e->getMessage();
    }
}

try {
    $syncMeta = function_exists('sas_sync_meta') ? sas_sync_meta($pdo) : array();
} catch (Exception $e) {
    $syncMeta = array();
    if ($pageError === '') {
        $pageError = $e->getMessage();
    }
}

if ($sasReady && $cacheCount <= 0) {
    $syncMode = 'stale';
} elseif ($sasReady && $cacheCount > 0) {
    $stale = true;
    if (!empty($syncMeta['last_ok_at'])) {
        $stale = (time() - strtotime($syncMeta['last_ok_at'])) > 300;
    }
    if ($stale || isset($_GET['refresh'])) {
        $syncMode = 'stale';
    }
}

$params = array();
$where = function_exists('sas_cache_search_sql') ? sas_cache_search_sql($q, $params) : '1=1';
if (function_exists('sas_cache_filter_sql')) {
    $where .= sas_cache_filter_sql($subFilter);
}
if (function_exists('sas_agent_scope_sql')) {
    $where .= sas_agent_scope_sql('c', $q !== '');
}
if ($profFilter !== '') {
    $where .= ' AND c.profile_name = :prof';
    $params[':prof'] = $profFilter;
}
if ($connFilter === 'online') {
    $where .= ' AND c.is_online = 1';
} elseif ($connFilter === 'offline') {
    $where .= ' AND (c.is_online = 0 OR c.is_online IS NULL)';
}
if ($rentFilter === '1') {
    $where .= ' AND s.rental_enabled = 1 AND s.rental_device_id IS NOT NULL AND s.rental_device_id <> ""';
} elseif ($rentFilter === '0') {
    $where .= ' AND (s.rental_enabled IS NULL OR s.rental_enabled = 0 OR s.rental_device_id IS NULL OR s.rental_device_id = "")';
}
if ($parentFilter !== '') {
    $selfLab = function_exists('sas_owner_parent_label') ? sas_owner_parent_label($pdo) : '';
    if ($selfLab !== '' && strtolower($parentFilter) === strtolower($selfLab)) {
        $where .= ' AND (c.parent_name IS NULL OR c.parent_name = "" OR LOWER(c.parent_name) = :parent_name)';
    } else {
        $where .= ' AND LOWER(c.parent_name) = :parent_name';
    }
    $params[':parent_name'] = strtolower($parentFilter);
}
$companyFilterOptions = array();
// فقط شركات الرسلرات المربوطة بهذه الوكالة — لا FTTH إن ماكو رسلر FTTH
$linkedCompanyIds = array();
$filterTid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
if ($filterTid > 0 && function_exists('tenant_sas_accounts_list')) {
    foreach (tenant_sas_accounts_list($pdo, $filterTid) as $linkAcc) {
        if (empty($linkAcc['sas_enabled'])) {
            continue;
        }
        $lcid = !empty($linkAcc['company_id']) ? (int) $linkAcc['company_id'] : 0;
        if ($lcid > 0) {
            $linkedCompanyIds[$lcid] = $lcid;
        }
    }
}
if ($linkedCompanyIds && function_exists('platform_company_row')) {
    foreach ($linkedCompanyIds as $lcid) {
        $coOpt = platform_company_row($pdo, $lcid);
        if ($coOpt && (!isset($coOpt['is_active']) || !empty($coOpt['is_active']))) {
            $companyFilterOptions[] = $coOpt;
        }
    }
} elseif (function_exists('platform_companies_list') && !$linkedCompanyIds) {
    // وكالة بدون رسلر مربوط: لا خيارات شركة
    $companyFilterOptions = array();
}
$transferCompanyTargets = array();
$xferTid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
if ($xferTid > 0 && function_exists('tenant_sas_accounts_list')) {
    foreach (tenant_sas_accounts_list($pdo, $xferTid) as $xferAcc) {
        $xferAid = isset($xferAcc['id']) ? (int) $xferAcc['id'] : 0;
        $xferCid = !empty($xferAcc['company_id']) ? (int) $xferAcc['company_id'] : 0;
        if ($xferAid <= 0) {
            continue;
        }
        $xferName = !empty($xferAcc['label']) ? trim((string) $xferAcc['label']) : '';
        $xferProv = function_exists('tenant_sas_account_provider')
            ? tenant_sas_account_provider($pdo, $xferAcc)
            : 'sas';
        if ($xferCid > 0 && function_exists('platform_company_row')) {
            $xferCo = platform_company_row($pdo, $xferCid);
            if ($xferCo && !empty($xferCo['name'])) {
                $xferName = (string) $xferCo['name'];
            }
        }
        if ($xferName === '') {
            $xferName = ($xferProv === 'earthlink') ? 'Earthlink' : 'SAS';
        }
        $transferCompanyTargets[] = array(
            'account_id' => $xferAid,
            'company_id' => $xferCid,
            'name' => $xferName,
            'provider' => $xferProv,
        );
    }
}
$missingOnly = isset($_GET['missing']) && (string) $_GET['missing'] === '1';
if ($missingOnly) {
    $where .= ' AND c.sas_missing = 1';
} else {
    $where .= ' AND (c.sas_missing = 0 OR c.sas_missing IS NULL)';
}
if ($companyFilter > 0) {
    $hasCoCol = false;
    try {
        $hasCoCol = (bool) $pdo->query("SHOW COLUMNS FROM sas_users_cache LIKE 'company_id'")->fetch();
    } catch (Exception $e) {
    }
    // يوزرات هالشركة فقط: company_id أو حساب رسلر تابع لنفس الشركة
    $coAccIds = array();
    $coFilterTid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
    if ($coFilterTid > 0 && function_exists('tenant_sas_accounts_list')) {
        foreach (tenant_sas_accounts_list($pdo, $coFilterTid) as $coAcc) {
            if (!empty($coAcc['sas_enabled'])
                && (int) (isset($coAcc['company_id']) ? $coAcc['company_id'] : 0) === $companyFilter
                && !empty($coAcc['id'])
            ) {
                $coAccIds[] = (int) $coAcc['id'];
            }
        }
    }
    if ($hasCoCol && $coAccIds) {
        $phCo = array();
        foreach ($coAccIds as $iCo => $aidCo) {
            $k = ':co_acc_' . $iCo;
            $phCo[] = $k;
            $params[$k] = $aidCo;
        }
        $where .= ' AND (c.company_id = :co_id OR c.sas_account_id IN (' . implode(',', $phCo) . '))';
        $params[':co_id'] = $companyFilter;
    } elseif ($hasCoCol) {
        $where .= ' AND c.company_id = :co_id';
        $params[':co_id'] = $companyFilter;
    } elseif ($coAccIds) {
        $phCo = array();
        foreach ($coAccIds as $iCo => $aidCo) {
            $k = ':co_acc_' . $iCo;
            $phCo[] = $k;
            $params[$k] = $aidCo;
        }
        $where .= ' AND c.sas_account_id IN (' . implode(',', $phCo) . ')';
    } elseif (!empty($GLOBALS['sas_row_company_id']) && (int) $GLOBALS['sas_row_company_id'] !== $companyFilter) {
        $where .= ' AND 1=0';
    }
}

$isLiveReq = isset($_GET['live']) && $_GET['live'] === '1';
if ($sasReady && !$isLiveReq && $q !== '' && strlen($q) >= 2 && function_exists('sas_cache_pull_search')) {
    $localHits = 0;
    try {
        $cntFrom = function_exists('sas_cache_list_from_sql')
            ? sas_cache_list_from_sql()
            : ' FROM sas_users_cache c LEFT JOIN subscribers s ON s.id = c.local_subscriber_id';
        $cntSql = 'SELECT COUNT(*)' . $cntFrom . ' WHERE ' . $where;
        $cntSt = $pdo->prepare($cntSql);
        $cntSt->execute($params);
        $localHits = (int) $cntSt->fetchColumn();
    } catch (Exception $e) {
        $localHits = 0;
    }
    if ($localHits <= 0) {
        try {
            sas_cache_pull_search($pdo, $config, $q);
        } catch (Exception $e) {
        } catch (Error $e) {
        }
    }
    // بعد البحث: حدّث أونلاين/IP فوراً حتى ما يطلع فاصل وهو متصل بالساس
    if (function_exists('sas_refresh_online_flags')) {
        try {
            sas_refresh_online_flags($pdo, $config);
        } catch (Exception $e) {
        } catch (Error $e) {
        }
    }
}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'refresh_now') {
    header('Content-Type: application/json; charset=utf-8');
    if (function_exists('app_session_close')) {
        app_session_close();
    }
    $quietRefresh = isset($_GET['quiet']) && $_GET['quiet'] === '1';
    if (function_exists('set_time_limit')) {
        @set_time_limit($quietRefresh ? 12 : 40);
    }
    // الرفرش الهادئ: دائماً ok حتى لو الساس طاف — الجدول يتحدث من الكاش
    if (!$sasReady) {
        echo json_encode(array(
            'ok' => $quietRefresh ? true : false,
            'count' => 0,
            'mode' => $quietRefresh ? 'local' : 'error',
            'last_error' => $quietRefresh ? '' : ($lang === 'en'
                ? 'SAS not linked — add a reseller account in Settings first'
                : 'الساس غير مربوط — أضف حساب ريسيلر من الإعدادات أولاً'),
        ));
        exit;
    }
    $qNow = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
    $usersRaw = isset($_GET['users']) ? (string) $_GET['users'] : '';
    $wantUsers = array();
    if ($usersRaw !== '') {
        foreach (explode(',', $usersRaw) as $part) {
            $part = trim($part);
            if ($part !== '') {
                $wantUsers[] = $part;
            }
        }
    }
    $n = 0;
    $prevQuiet = isset($GLOBALS['sas_quiet_refresh']) ? $GLOBALS['sas_quiet_refresh'] : null;
    if ($quietRefresh) {
        $GLOBALS['sas_quiet_refresh'] = 1;
    }
    try {
        $outsideFile = __DIR__ . '/../includes/sas_outside_sync.php';
        if (is_file($outsideFile)) {
            require_once $outsideFile;
        }
        if (!$wantUsers && function_exists('sas_refresh_online_flags')) {
            @sas_refresh_online_flags($pdo, $config);
        }
        if ($wantUsers && function_exists('sas_outside_refresh_users')) {
            $n = (int) @sas_outside_refresh_users($pdo, $config, $wantUsers);
        } elseif ($qNow !== '' && function_exists('sas_cache_pull_search')) {
            $n = (int) @sas_cache_pull_search($pdo, $config, $qNow);
        } else {
            $apiNow = function_exists('sas_page_connector') ? sas_page_connector($config) : null;
            if ($apiNow && method_exists($apiNow, 'listUsersPage')) {
                if (method_exists($apiNow, 'setTimeout')) {
                    $apiNow->setTimeout($quietRefresh ? 6 : 18);
                }
                $pageNow = $apiNow->listUsersPage(0, 80, '');
                if (!empty($pageNow['rows']) && is_array($pageNow['rows'])) {
                    foreach ($pageNow['rows'] as $rowNow) {
                        if (sas_cache_upsert_row($pdo, $rowNow)) {
                            $n++;
                        }
                    }
                }
            }
        }
        echo json_encode(array('ok' => true, 'count' => $n, 'mode' => 'synced', 'ready' => true));
    } catch (Exception $e) {
        echo json_encode(array(
            'ok' => $quietRefresh ? true : false,
            'count' => 0,
            'mode' => $quietRefresh ? 'local' : 'error',
            'last_error' => $quietRefresh ? '' : $e->getMessage(),
        ));
    } catch (Error $e) {
        echo json_encode(array(
            'ok' => $quietRefresh ? true : false,
            'count' => 0,
            'mode' => $quietRefresh ? 'local' : 'error',
            'last_error' => $quietRefresh ? '' : $e->getMessage(),
        ));
    }
    if ($quietRefresh) {
        if ($prevQuiet === null) {
            unset($GLOBALS['sas_quiet_refresh']);
        } else {
            $GLOBALS['sas_quiet_refresh'] = $prevQuiet;
        }
    }
    exit;
}

if (isset($_GET['live']) && $_GET['live'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    if (function_exists('app_session_close')) {
        app_session_close();
    }
    $html = '<tr><td colspan="21">' . e($lang === 'en' ? 'No matches' : 'ماكو نتيجة') . '</td></tr>';
    $liveCount = 0;
    try {
        $fromSql = function_exists('sas_cache_list_from_sql')
            ? sas_cache_list_from_sql()
            : ' FROM sas_users_cache c LEFT JOIN subscribers s ON s.id = c.local_subscriber_id';
        // إن ماكو نتائج بالكاش — اسحب من الساس ثم أعد البحث (حتى ما يضطر المستخدم يضغط Enter مرّات)
        if ($sasReady && $q !== '' && strlen($q) >= 2 && function_exists('sas_cache_pull_search')) {
            $localHits = 0;
            try {
                $cntSt = $pdo->prepare('SELECT COUNT(*)' . $fromSql . ' WHERE ' . $where);
                $cntSt->execute($params);
                $localHits = (int) $cntSt->fetchColumn();
            } catch (Exception $e) {
                $localHits = 0;
            }
            if ($localHits <= 0) {
                if (function_exists('set_time_limit')) {
                    @set_time_limit(25);
                }
                try {
                    sas_cache_pull_search($pdo, $config, $q);
                } catch (Exception $e) {
                } catch (Error $e) {
                }
            }
        }
        $sqlLive = sas_cache_list_select_sql(false) . $fromSql . '
            WHERE ' . $where . '
            ORDER BY c.display_name ASC
            LIMIT 80';
        $stLive = $pdo->prepare($sqlLive);
        $stLive->execute($params);
        $liveRows = $stLive->fetchAll();
        if (function_exists('sas_fill_online_pings')) {
            $liveRows = sas_fill_online_pings($pdo, $liveRows);
        }
        if (function_exists('phones_known_register_from_rows')) {
            phones_known_register_from_rows($liveRows, $pdo);
        }
        $html = '';
        $nLive = 1;
        foreach ($liveRows as $liveRow) {
            $html .= sas_render_table_row($liveRow, $nLive++, $config, $lang);
        }
        $liveCount = count($liveRows);
        if ($html === '') {
            $html = '<tr><td colspan="21">' . e($lang === 'en' ? 'No matches' : 'ماكو نتيجة') . '</td></tr>';
        }
    } catch (Exception $e) {
        $html = '<tr><td colspan="21">' . e($e->getMessage()) . '</td></tr>';
    } catch (Error $e) {
        $html = '<tr><td colspan="21">' . e($e->getMessage()) . '</td></tr>';
    }
    echo json_encode(array(
        'html' => $html,
        'count' => $liveCount,
        'capped' => $liveCount >= 80,
        'q' => $q,
    ));
    exit;
}

$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
$perAllowed = array(5, 15, 50, 100);
$perPageRaw = isset($_GET['per_page']) ? (string) $_GET['per_page'] : '15';
if ($perPageRaw === 'all') {
    $showAll = true;
    $perPage = 0;
} else {
    $perNum = (int) $perPageRaw;
    if (!in_array($perNum, $perAllowed, true)) {
        $perNum = 15;
    }
    $perPageRaw = (string) $perNum;
    $showAll = false;
    $perPage = $perNum;
}

$hasSortParam = isset($_GET['sort']) && (string) $_GET['sort'] !== '';
$sortKey = $hasSortParam ? (string) $_GET['sort'] : 'active_expire';
$sortDir = isset($_GET['dir']) && strtolower((string) $_GET['dir']) === 'desc' ? 'desc' : 'asc';
$sortMap = array(
    'id' => 'c.sas_user_id',
    'username' => 'c.username',
    'firstname' => 'c.firstname',
    'lastname' => 'c.lastname',
    'name' => 'c.display_name',
    'phone' => 'c.phone',
    'package' => 'c.profile_name',
    'parent' => 'c.parent_name',
    'expire' => 'c.expire_at',
    'month' => 'c.expire_at',
    'days' => 'c.expire_at',
    'debt' => 'debt',
    'rent' => 's.rental_device_id',
    'ip' => 'c.framed_ip',
    'uptime' => 'c.online_since',
    'eth' => 'cpe.eth_mbps',
    'msg' => 'last_msg_at',
    'traf' => function_exists('sas_daily_traffic_order_sql')
        ? sas_daily_traffic_order_sql('c')
        : 'c.daily_traffic',
    'active_expire' => 'c.expire_at',
);
if (!isset($sortMap[$sortKey])) {
    $sortKey = 'active_expire';
}
$orderSql = $sortMap[$sortKey] . ' ' . strtoupper($sortDir);
if ($sortKey === 'name') {
    $orderSql = 'c.display_name ' . strtoupper($sortDir) . ', c.username ASC';
}
if ($sortKey === 'traf') {
    $orderSql = $sortMap['traf'] . ' ' . strtoupper($sortDir) . ', c.username ASC';
}
if ($sortKey === 'uptime') {
    $sinceDir = ($sortDir === 'desc') ? 'ASC' : 'DESC';
    $orderSql = '(c.is_online = 0 OR c.online_since IS NULL) ASC, c.online_since ' . $sinceDir . ', c.username ASC';
}
if ($sortKey === 'eth') {
    $orderSql = '(cpe.eth_mbps IS NULL OR cpe.eth_mbps = 0) ASC, cpe.eth_mbps ' . strtoupper($sortDir) . ', c.username ASC';
}
// افتراضي: الفعّالين أولاً، ثم الأكبر تاريخ انتهاء
if ($sortKey === 'active_expire' || !$hasSortParam) {
    $orderSql = '(CASE WHEN c.enabled = 1 AND (c.expire_at IS NULL OR c.expire_at >= NOW()) THEN 0 ELSE 1 END) ASC, '
        . 'c.expire_at DESC, c.username ASC';
    $sortKey = 'active_expire';
    $sortDir = 'desc';
}
// المنتهين: الأحدث انتهاءً أولاً (قبل شوي → أمس → أقدم)
if ($subFilter === 'expired' && (!$hasSortParam || $sortKey === 'active_expire' || $sortKey === 'expire' || $sortKey === 'days')) {
    $orderSql = '(CASE WHEN c.expire_at IS NOT NULL AND c.expire_at < NOW() THEN 0 ELSE 1 END) ASC, '
        . 'c.expire_at DESC, c.username ASC';
    if (!$hasSortParam || $sortKey === 'active_expire') {
        $sortKey = 'active_expire';
        $sortDir = 'desc';
    }
}

$fromSql = function_exists('sas_cache_list_from_sql')
    ? sas_cache_list_from_sql()
    : ' FROM sas_users_cache c LEFT JOIN subscribers s ON s.id = c.local_subscriber_id';

$canExportExcel = function_exists('sas_may_export_excel') && sas_may_export_excel($pdo);
if (isset($_GET['export']) && (string) $_GET['export'] === 'excel') {
    $missingExport = isset($_GET['missing']) && (string) $_GET['missing'] === '1';
    if (!$canExportExcel && !$missingExport) {
        flash('error', $lang === 'en' ? 'Excel export is not available for this account' : 'تصدير الإكسل غير متاح لهذا الحساب');
        redirect('sas.php');
    }
    if (function_exists('app_session_close')) {
        app_session_close();
    }
    if (function_exists('set_time_limit')) {
        @set_time_limit(120);
    }
    $exportRows = array();
    try {
        $exSql = sas_cache_list_select_sql(true) . $fromSql . '
         WHERE ' . $where . '
         ORDER BY ' . $orderSql . '
         LIMIT 20000';
        $exSt = $pdo->prepare($exSql);
        $exSt->execute($params);
        $exportRows = $exSt->fetchAll();
    } catch (Exception $e) {
        flash('error', $lang === 'en' ? 'Export failed' : 'فشل التصدير');
        redirect('sas.php');
    }
    $enEx = ($lang === 'en');
    $headers = array(
        $enEx ? '#' : '#',
        $enEx ? 'Username' : 'اسم الدخول',
        'IP',
        'MAC',
        $enEx ? 'First name' : 'الاسم الأول',
        $enEx ? 'Last name' : 'الاسم الأخير',
        $enEx ? 'Phone' : 'الهاتف',
        $enEx ? 'Expiration' : 'تاريخ الانتهاء',
        $enEx ? 'Parent' : 'تابع الى',
        $enEx ? 'Profile' : 'الباقة',
        $enEx ? 'Rental' : 'الإيجار',
        $enEx ? 'Debts' : 'الديون',
        $enEx ? 'Online' : 'متصل',
        $enEx ? 'Enabled' : 'مفعّل',
    );
    $out = array();
    $nEx = 1;
    foreach ($exportRows as $er) {
        if (!is_array($er)) {
            continue;
        }
        $rentOn = !empty($er['rental_enabled']) && trim((string) (isset($er['rental_device_id']) ? $er['rental_device_id'] : '')) !== '';
        $out[] = array(
            $nEx++,
            isset($er['username']) ? (string) $er['username'] : '',
            isset($er['framed_ip']) ? (string) $er['framed_ip'] : '',
            isset($er['mac_address']) ? (string) $er['mac_address'] : '',
            isset($er['firstname']) ? (string) $er['firstname'] : '',
            isset($er['lastname']) ? (string) $er['lastname'] : '',
            isset($er['phone']) ? (string) $er['phone'] : (isset($er['local_phone']) ? (string) $er['local_phone'] : ''),
            isset($er['expire_at']) ? (string) $er['expire_at'] : '',
            isset($er['parent_name']) ? (string) $er['parent_name'] : '',
            isset($er['profile_name']) ? (string) $er['profile_name'] : '',
            $rentOn ? (isset($er['rental_device_id']) ? (string) $er['rental_device_id'] : ($enEx ? 'Yes' : 'نعم')) : '',
            isset($er['debt']) ? (string) $er['debt'] : '0',
            !empty($er['is_online']) ? ($enEx ? 'Yes' : 'نعم') : ($enEx ? 'No' : 'لا'),
            (isset($er['enabled']) && (string) $er['enabled'] !== '0' && (string) $er['enabled'] !== '')
                ? ($enEx ? 'Yes' : 'نعم')
                : ($enEx ? 'No' : 'لا'),
        );
    }
    $stamp = date('Y-m-d_H-i');
    $fname = ($enEx ? 'subscribers-' : 'مشتركين-') . $stamp . '.xls';
    if (function_exists('export_excel_html')) {
        export_excel_html($fname, $headers, $out);
    }
    if (function_exists('export_csv')) {
        export_csv(str_replace('.xls', '.csv', $fname), $headers, $out);
    }
    flash('error', $enEx ? 'Export failed' : 'فشل التصدير');
    redirect('sas.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && empty($_GET['ajax']) && function_exists('app_session_close')) {
    app_session_close();
}
try {
    $countSql = 'SELECT COUNT(*)' . $fromSql . ' WHERE ' . $where;
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($params);
    $totalRows = (int) $countStmt->fetchColumn();
} catch (Exception $e) {
    $totalRows = 0;
    if ($pageError === '') {
        $pageError = $e->getMessage();
    }
} catch (Error $e) {
    $totalRows = 0;
    if ($pageError === '') {
        $pageError = $e->getMessage();
    }
}

if ($showAll) {
    $perPage = $totalRows > 0 ? $totalRows : 1;
    $totalPages = 1;
    $page = 1;
    $offset = 0;
} else {
    $totalPages = max(1, (int) ceil(($totalRows > 0 ? $totalRows : 1) / max(1, $perPage)));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;
}

$sql = '';
try {
    // لا ننتظر SAS هنا — الصفحة تفتح من الكاش فوراً، والأونلاين/IP يتحدثون بعد الرسم عبر ajax=live_table
    $sql = sas_cache_list_select_sql(true) . $fromSql . '
     WHERE ' . $where . '
     ORDER BY ' . $orderSql;
    if (!$showAll) {
        $sql .= ' LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    if (function_exists('sas_attach_last_messages')) {
        $rows = sas_attach_last_messages($pdo, $rows);
    }
} catch (Exception $e) {
    $rows = array();
    if ($pageError === '') {
        $pageError = $e->getMessage();
    }
} catch (Error $e) {
    $rows = array();
    if ($pageError === '') {
        $pageError = $e->getMessage();
    }
}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'ping_visible') {
    header('Content-Type: application/json; charset=utf-8');
    if (function_exists('app_session_close')) {
        app_session_close();
    }
    try {
        if (function_exists('sas_ping_mode') && sas_ping_mode($pdo) === 'off') {
            echo json_encode(array('ok' => true));
            exit;
        }
        $rawUsers = isset($_GET['users']) ? (string) $_GET['users'] : '';
        $wantUsers = array();
        foreach (explode(',', $rawUsers) as $oneUser) {
            $oneUser = trim($oneUser);
            if ($oneUser === '' || isset($wantUsers[$oneUser])) {
                continue;
            }
            $wantUsers[$oneUser] = 1;
            if (count($wantUsers) >= 40) {
                break;
            }
        }
        if ($wantUsers && function_exists('sas_fill_online_pings')) {
            $tidLive = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
            if ($tidLive <= 0) {
                $tidLive = 1;
            }
            $ph = array();
            $bind = array(':t' => $tidLive);
            $i = 0;
            foreach (array_keys($wantUsers) as $oneUser) {
                $ph[] = ':u' . $i;
                $bind[':u' . $i] = $oneUser;
                $i++;
            }
            $scope = function_exists('sas_agent_scope_sql') ? sas_agent_scope_sql('c') : '';
            $stPing = $pdo->prepare(
                'SELECT c.username, c.is_online, c.framed_ip, c.mac_address, c.daily_traffic, c.online_ping
                 FROM sas_users_cache c
                 WHERE c.tenant_id = :t AND c.is_online = 1
                   AND c.username IN (' . implode(',', $ph) . ')' . $scope . '
                 LIMIT 40'
            );
            $stPing->execute($bind);
            $pingRows = $stPing->fetchAll();
            if (is_array($pingRows) && $pingRows) {
                $pingRows = sas_fill_online_pings($pdo, $pingRows, 0);
            }
            $outRows = array();
            if (is_array($pingRows)) {
                foreach ($pingRows as $lr) {
                    if (!is_array($lr)) {
                        continue;
                    }
                    $un = isset($lr['username']) ? (string) $lr['username'] : '';
                    if ($un === '') {
                        continue;
                    }
                    $on = !empty($lr['is_online']) ? 1 : 0;
                    $ms = isset($lr['online_ping']) ? (int) $lr['online_ping'] : 0;
                    $outRows[$un] = array(
                        'on' => $on,
                        'ip' => ($on && isset($lr['framed_ip'])) ? trim((string) $lr['framed_ip']) : '',
                        'mac' => isset($lr['mac_address']) ? trim((string) $lr['mac_address']) : '',
                        'traf' => isset($lr['daily_traffic']) ? trim((string) $lr['daily_traffic']) : '',
                        'ping' => ($ms > 0) ? $ms : null,
                        'ping_na' => ($on && (
                            (function_exists('sas_ping_user_is_na') && sas_ping_user_is_na($un))
                            || (isset($lr['online_ping']) && $lr['online_ping'] !== null && $lr['online_ping'] !== '' && (int) $lr['online_ping'] <= 0)
                        )) ? 1 : 0,
                    );
                }
            }
            echo json_encode(array('ok' => true, 'rows' => $outRows));
            exit;
        }
        echo json_encode(array('ok' => true, 'rows' => array()));
    } catch (Exception $e) {
        echo json_encode(array('ok' => false));
    }
    exit;
}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'live_online') {
    header('Content-Type: application/json; charset=utf-8');
    if (function_exists('app_session_close')) {
        app_session_close();
    }
    $liveMap = array();
    try {
        if (function_exists('sas_refresh_online_flags_throttled')) {
            sas_refresh_online_flags_throttled($pdo, $config, 2, true);
        }
        $rawUsers = isset($_GET['users']) ? (string) $_GET['users'] : '';
        $wantUsers = array();
        foreach (explode(',', $rawUsers) as $oneUser) {
            $oneUser = trim($oneUser);
            if ($oneUser === '' || isset($wantUsers[$oneUser])) {
                continue;
            }
            $wantUsers[$oneUser] = 1;
            if (count($wantUsers) >= 200) {
                break;
            }
        }
        if ($wantUsers) {
            $tidLive = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
            if ($tidLive <= 0) {
                $tidLive = 1;
            }
            if (function_exists('sas_refresh_daily_traffic_users')) {
                sas_refresh_daily_traffic_users($pdo, $config, array_keys($wantUsers));
            }
            // دفعة خفيفة مقيّدة بوقت — تكمل ملء استهلاك المتصلين والفاصلين
            if (function_exists('sas_backfill_daily_traffic')) {
                try {
                    sas_backfill_daily_traffic($pdo, $config, 4, false);
                } catch (Exception $eBf) {
                }
            }
            $ph = array();
            $bind = array(':t' => $tidLive);
            $i = 0;
            foreach (array_keys($wantUsers) as $oneUser) {
                $ph[] = ':u' . $i;
                $bind[':u' . $i] = $oneUser;
                $i++;
            }
            $stLive = $pdo->prepare(
                'SELECT username, is_online, framed_ip, mac_address, daily_traffic, online_ping, online_since
                 FROM sas_users_cache
                 WHERE tenant_id = :t AND username IN (' . implode(',', $ph) . ')'
            );
            $stLive->execute($bind);
            $liveRows = $stLive->fetchAll();
            if (is_array($liveRows)) {
                foreach ($liveRows as $lr) {
                    $un = isset($lr['username']) ? (string) $lr['username'] : '';
                    if ($un === '') {
                        continue;
                    }
                    $on = !empty($lr['is_online']) ? 1 : 0;
                    $ip = ($on && isset($lr['framed_ip'])) ? trim((string) $lr['framed_ip']) : '';
                    $mac = isset($lr['mac_address']) ? trim((string) $lr['mac_address']) : '';
                    $traf = isset($lr['daily_traffic']) ? trim((string) $lr['daily_traffic']) : '';
                    $pingKnown = isset($lr['online_ping']) && $lr['online_ping'] !== null && $lr['online_ping'] !== '';
                    $pingMs = $pingKnown ? (int) $lr['online_ping'] : 0;
                    $pingNa = ($on && (
                        (function_exists('sas_ping_user_is_na') && sas_ping_user_is_na($un))
                        || ($pingKnown && $pingMs <= 0)
                    )) ? 1 : 0;
                    $upTxt = '';
                    if ($on && !empty($lr['online_since'])) {
                        $upTxt = function_exists('sas_uptime_label')
                            ? sas_uptime_label($lr['online_since'], (isset($lang) && $lang === 'en'))
                            : (function_exists('sas_ago_label') ? sas_ago_label($lr['online_since'], (isset($lang) && $lang === 'en')) : '');
                    }
                    $liveMap[$un] = array(
                        'on' => $on,
                        'ip' => $ip,
                        'mac' => $mac,
                        'traf' => $traf,
                        'ping' => ($pingMs > 0) ? $pingMs : null,
                        'ping_na' => $pingNa,
                        'up' => $upTxt,
                    );
                }
            }
        }
        echo json_encode(array('ok' => true, 'rows' => $liveMap));
    } catch (Exception $e) {
        echo json_encode(array('ok' => false, 'rows' => array()));
    }
    exit;
}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'live_table') {
    header('Content-Type: application/json; charset=utf-8');
    if (function_exists('app_session_close')) {
        app_session_close();
    }
    if ($sql === '') {
        echo json_encode(array('ok' => false, 'html' => '', 'last_error' => 'query'));
        exit;
    }
    try {
        if (function_exists('sas_refresh_online_flags_throttled')) {
            sas_refresh_online_flags_throttled($pdo, $config, 2, true);
        } elseif (function_exists('sas_refresh_online_flags')) {
            sas_refresh_online_flags($pdo, $config);
        }
        // إيرث: حدّث متصل/فاصل وIP بشكل حي (مو بيانات ميتة)
        if (function_exists('earthlink_refresh_online_for_tenant') && function_exists('current_tenant_id')) {
            try {
                earthlink_refresh_online_for_tenant($pdo, (int) current_tenant_id(), 20);
            } catch (Exception $eElLive) {
            }
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        if (function_exists('sas_attach_last_messages')) {
            $rows = sas_attach_last_messages($pdo, $rows);
        }
        if (function_exists('sas_fill_online_pings')) {
            $rows = sas_fill_online_pings($pdo, $rows);
        }
        $html = '';
        $nLive = $offset + 1;
        foreach ($rows as $liveRow) {
            $html .= sas_render_table_row($liveRow, $nLive++, $config, $lang);
        }
        if ($html === '') {
            $html = '<tr><td colspan="21">' . e($lang === 'en' ? 'No SAS users in cache yet' : 'ماكو مشتركين من الساس بعد') . '</td></tr>';
        }
        echo json_encode(array('ok' => true, 'html' => $html, 'count' => count($rows)));
    } catch (Exception $e) {
        echo json_encode(array('ok' => false, 'html' => '', 'last_error' => $e->getMessage()));
    } catch (Error $e) {
        echo json_encode(array('ok' => false, 'html' => '', 'last_error' => $e->getMessage()));
    }
    exit;
}

function sas_sort_link($key, $label, $currentKey, $currentDir, $q, $perPageRaw, $subFilter)
{
    if ($currentKey === $key) {
        $nextDir = ($currentDir === 'asc') ? 'desc' : 'asc';
    } elseif ($key === 'debt' || $key === 'days' || $key === 'id' || $key === 'rent' || $key === 'traf' || $key === 'uptime') {
        $nextDir = 'desc';
    } else {
        $nextDir = 'asc';
    }
    $qs = array('sort=' . urlencode($key), 'dir=' . $nextDir);
    if ($q !== '') {
        $qs[] = 'q=' . urlencode($q);
    }
    if ($perPageRaw !== '15') {
        $qs[] = 'per_page=' . urlencode($perPageRaw);
    }
    if ($subFilter !== '') {
        $qs[] = 'sub=' . urlencode($subFilter);
    }
    if (!empty($GLOBALS['parentFilter'])) {
        $qs[] = 'parent=' . urlencode((string) $GLOBALS['parentFilter']);
    }
    if (isset($GLOBALS['sasWithSubs']) && $GLOBALS['sasWithSubs'] === false) {
        $qs[] = 'subs=0';
    }
    if (!empty($GLOBALS['sasProfFilter'])) {
        $qs[] = 'prof=' . urlencode((string) $GLOBALS['sasProfFilter']);
    }
    if (!empty($GLOBALS['sasConnFilter'])) {
        $qs[] = 'conn=' . urlencode((string) $GLOBALS['sasConnFilter']);
    }
    if (!empty($GLOBALS['sasRentFilter'])) {
        $qs[] = 'rent=' . urlencode((string) $GLOBALS['sasRentFilter']);
    }
    if (!empty($GLOBALS['sasCompanyFilter'])) {
        $qs[] = 'company=' . (int) $GLOBALS['sasCompanyFilter'];
    }
    $arrow = '';
    if ($currentKey === $key) {
        $arrow = $currentDir === 'asc' ? ' ↑' : ' ↓';
    }
    return '<a class="th-sort' . ($currentKey === $key ? ' on' : '') . '" href="?' . implode('&', $qs) . '">' . e($label) . $arrow . '</a>';
}

$lastOk = !empty($syncMeta['last_ok_at']) ? $syncMeta['last_ok_at'] : '';
$syncHint = $lang === 'en' ? 'SAS subscribers' : 'مشتركين الساس';
if ($lastOk !== '') {
    $syncHint .= ($lang === 'en' ? ' · last sync ' : ' · آخر تحديث ') . $lastOk;
}
$sasLastErr = (!empty($syncMeta['last_error'])) ? (string) $syncMeta['last_error'] : '';
$sasKnownOnline = false;
if ($sasReady && function_exists('sas_connection_status')) {
    try {
        $cst = sas_connection_status($pdo, $config, null, false);
        $sasKnownOnline = is_array($cst) && !empty($cst['ok']);
    } catch (Exception $e) {
        $sasKnownOnline = false;
    }
}
$sasOfflineSnap = $sasReady && $sasLastErr !== '' && !$sasKnownOnline;
$uiPrefs = function_exists('admin_ui_prefs_load') ? admin_ui_prefs_load($pdo) : array();
if (!is_array($uiPrefs)) {
    $uiPrefs = array();
}
$savedCols = (isset($uiPrefs['sas_table_cols']) && is_array($uiPrefs['sas_table_cols'])) ? $uiPrefs['sas_table_cols'] : array();
$savedRefreshSec = isset($uiPrefs['sas_refresh_sec']) ? (int) $uiPrefs['sas_refresh_sec'] : 30;
if ($savedRefreshSec < 0) {
    $savedRefreshSec = 0;
}
$parentNames = array();
$profileNames = array();
try {
    $wideIds = array(function_exists('current_tenant_id') ? (int) current_tenant_id() : 1);
    $wideIn = array();
    foreach ($wideIds as $wid) {
        $wid = (int) $wid;
        if ($wid > 0) {
            $wideIn[$wid] = $wid;
        }
    }
    if (!$wideIn && function_exists('current_tenant_id')) {
        $wideIn[(int) current_tenant_id()] = (int) current_tenant_id();
    }
    $wideSql = implode(',', $wideIn);
    if ($wideSql !== '') {
        $parentNames = $pdo->query(
            'SELECT DISTINCT c.parent_name FROM sas_users_cache c
             WHERE c.tenant_id IN (' . $wideSql . ')
               AND c.parent_name IS NOT NULL AND c.parent_name <> ""
             ORDER BY c.parent_name ASC'
        )->fetchAll(PDO::FETCH_COLUMN);
        $profileNames = $pdo->query(
            'SELECT DISTINCT c.profile_name FROM sas_users_cache c
             WHERE c.tenant_id IN (' . $wideSql . ')
               AND c.profile_name IS NOT NULL AND c.profile_name <> ""
             ORDER BY c.profile_name ASC'
        )->fetchAll(PDO::FETCH_COLUMN);
    }
    if (!is_array($parentNames)) {
        $parentNames = array();
    }
    if (!is_array($profileNames)) {
        $profileNames = array();
    }
    if (function_exists('sas_ownership_index') && function_exists('current_tenant_id')) {
        $ownIdx = sas_ownership_index($pdo, (int) current_tenant_id());
        if (!empty($ownIdx['logins']) && is_array($ownIdx['logins'])) {
            foreach ($ownIdx['logins'] as $loginName => $hid) {
                $loginName = trim((string) $loginName);
                if ($loginName !== '') {
                    $parentNames[] = $loginName;
                }
            }
        }
    }
    $seenParents = array();
    $parentClean = array();
    foreach ($parentNames as $pn) {
        $pn = trim((string) $pn);
        $key = strtolower($pn);
        if ($pn === '' || isset($seenParents[$key])) {
            continue;
        }
        $seenParents[$key] = true;
        $parentClean[] = $pn;
    }
    natcasesort($parentClean);
    $parentNames = array_values($parentClean);
    $selfLab = function_exists('sas_owner_parent_label') ? sas_owner_parent_label($pdo) : '';
    if ($selfLab !== '' && $wideSql !== '') {
        $emptyParents = 0;
        try {
            $emptyParents = (int) $pdo->query(
                'SELECT COUNT(*) FROM sas_users_cache c
                 WHERE c.tenant_id IN (' . $wideSql . ')
                   AND (c.parent_name IS NULL OR c.parent_name = "")'
            )->fetchColumn();
        } catch (Exception $e) {
            $emptyParents = 0;
        }
        if ($emptyParents > 0 && !in_array($selfLab, $parentNames, true)) {
            array_unshift($parentNames, $selfLab);
        }
    }
} catch (Exception $e) {
    $parentNames = array();
} catch (Error $e) {
    $parentNames = array();
}

function sas_filter_href($sub, $parent, $q, $perPageRaw)
{
    $qs = array();
    if ($sub !== '') {
        $qs[] = 'sub=' . urlencode($sub);
    }
    if ($parent !== '') {
        $qs[] = 'parent=' . urlencode($parent);
    }
    if ($q !== '') {
        $qs[] = 'q=' . urlencode($q);
    }
    if ($perPageRaw !== '15') {
        $qs[] = 'per_page=' . urlencode($perPageRaw);
    }
    if (isset($GLOBALS['sasWithSubs']) && $GLOBALS['sasWithSubs'] === false) {
        $qs[] = 'subs=0';
    }
    if (!empty($GLOBALS['sasProfFilter'])) {
        $qs[] = 'prof=' . urlencode((string) $GLOBALS['sasProfFilter']);
    }
    if (!empty($GLOBALS['sasConnFilter'])) {
        $qs[] = 'conn=' . urlencode((string) $GLOBALS['sasConnFilter']);
    }
    if (!empty($GLOBALS['sasRentFilter'])) {
        $qs[] = 'rent=' . urlencode((string) $GLOBALS['sasRentFilter']);
    }
    if (!empty($GLOBALS['sasCompanyFilter'])) {
        $qs[] = 'company=' . (int) $GLOBALS['sasCompanyFilter'];
    }
    return 'sas.php' . (count($qs) ? ('?' . implode('&', $qs)) : '');
}

render_header(t('sas'), 'sas', '');
$maintBlockActivate = function_exists('app_maintenance_blocks') && app_maintenance_blocks('activate', $config);
$maintBlockGiveTest = function_exists('app_maintenance_blocks') && app_maintenance_blocks('give_test', $config);
?>
<style>
.sas-radius-page { font-family: inherit; overflow-anchor: none; }
.sas-radius-page .sas-legend { display: flex; gap: 18px; flex-wrap: wrap; margin: 0 0 12px; font-size: 14px; color: #444; align-items: center; }
.sas-legend-states { display: contents; }
.sas-radius-page .sas-legend > span { display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; flex: 0 0 auto; }
.sas-radius-page .status-sq {
  display: inline-block;
  width: 14px;
  height: 14px;
  border-radius: 2px;
  vertical-align: middle;
  box-sizing: border-box;
  overflow: hidden;
  font-style: normal;
  line-height: 0;
}
.sas-radius-page .status-sq.status-active { background: #00a65a; }
.sas-radius-page .status-sq.status-online { background: #00c0ef; }
.sas-radius-page .status-sq.status-expired { background: #f39c12; }
.sas-radius-page .status-sq.status-left { background: #dd4b39; }
.sas-radius-page .status-sq.status-expired-online {
  background: linear-gradient(to right, #00c0ef 50%, #f39c12 50%);
}
.sas-radius-page .col-exp,
.sas-radius-page .sas-expire-dt {
  direction: ltr;
  unicode-bidi: isolate;
  font-family: inherit;
  font-variant-numeric: tabular-nums;
}
.sas-radius-page #subsTable th.col-exp,
.sas-radius-page #subsTable td.col-exp {
  text-align: left !important;
  vertical-align: middle;
  white-space: nowrap !important;
  padding-left: 6px;
  padding-right: 6px;
}
.sas-radius-page #subsTable th.col-phone,
.sas-radius-page #subsTable td.col-phone,
.sas-radius-page #subsTable td.col-phone .cell-edit {
  text-align: left !important;
  direction: ltr;
  unicode-bidi: isolate;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}
.sas-expire-dt {
  display: inline-flex;
  align-items: baseline;
  gap: 3px;
  direction: ltr;
  width: max-content;
  margin: 0;
  line-height: 1.2;
  text-align: left;
  white-space: nowrap;
  font-family: Consolas, "Courier New", Courier, monospace;
  font-size: 13px;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  font-feature-settings: "tnum" 1;
  letter-spacing: 0;
}
.sas-expire-dt .sas-exp-d,
.sas-expire-dt .sas-exp-t {
  display: inline;
  margin: 0;
  padding: 0;
  text-align: left;
  font: inherit;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}
.sas-radius-page #subsTable th.col-msg,
.sas-radius-page #subsTable td.col-msg,
.sas-radius-page #subsTable td.msg-status-cell {
  width: 1px;
  min-width: 0;
  max-width: none;
  white-space: nowrap;
  padding-left: 6px;
  padding-right: 6px;
}
.sas-radius-page #subsTable .col-msg {
  text-align: center !important;
}
.sas-radius-page #subsTable .msg-status-row {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 4px;
  direction: ltr;
  width: auto;
}
.sas-radius-page #subsTable .msg-retry-slot:empty {
  display: none;
  width: 0;
  height: 0;
  margin: 0;
  padding: 0;
}
.sas-radius-page #subsTable .dot-msg {
  display: block;
  width: 12px;
  height: 12px;
  border-radius: 3px;
  justify-self: center;
}
.sas-radius-page #subsTable .dot-msg.ok { background: #34c759; }
.sas-radius-page #subsTable .dot-msg.fail { background: #ff9f0a; }
.sas-radius-page #subsTable .dot-msg.off { background: #cbd5e1; }
.sas-radius-page #subsTable .msg-nowa {
  display: inline-flex;
  align-items: center;
  grid-column: 1 / -1;
  height: 20px;
  padding: 0 7px;
  border-radius: 999px;
  background: rgba(220, 38, 38, 0.12);
  color: #b91c1c;
  font-size: 11px;
  font-weight: 800;
  white-space: nowrap;
  line-height: 1;
}
.sas-radius-page #subsTable .msg-nowa.msg-nophone {
  background: rgba(245, 158, 11, 0.2);
  color: #b45309;
}
.sas-radius-page #subsTable .msg-retry-btn {
  width: 22px;
  height: 22px;
  border-radius: 999px;
  border: 0;
  background: #fff4e5;
  color: #e67e22;
  box-shadow: 0 1px 0 rgba(230, 126, 34, 0.2);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  padding: 0;
  transition: transform .12s ease, background .12s ease;
}
.sas-radius-page #subsTable .msg-retry-btn:hover {
  background: #ffe0b8;
  color: #d35400;
  transform: rotate(-20deg);
}
#subsTable tbody tr.sas-row-ctx {
  outline: 2px solid #2563eb;
  outline-offset: -2px;
}
#subsTable tbody tr.sas-row-ctx td,
.sas-radius-page #subsTable tbody tr.sas-row-ctx td,
.sas-radius-page #subsTable tbody tr.row-status-expired.sas-row-ctx td,
.sas-radius-page #subsTable tbody tr.row-status-left.sas-row-ctx td,
.sas-radius-page #subsTable tbody tr.row-status-active.sas-row-ctx td,
.sas-radius-page #subsTable tbody tr.row-status-expired.sas-row-ctx:hover td,
.sas-radius-page #subsTable tbody tr.row-status-left.sas-row-ctx:hover td {
  background: #93c5fd !important;
}
.sas-user-copywrap,
.sas-ip-wrap {
  display: inline-flex;
  flex-direction: row;
  align-items: center;
  justify-content: flex-start;
  gap: 4px;
  width: auto;
  max-width: 100%;
  overflow: hidden;
}
.sas-co-logo {
  width: 16px;
  height: 16px;
  object-fit: contain;
  flex: 0 0 auto;
  vertical-align: middle;
  background: transparent;
}
.sas-user-copywrap a.sas-user-text {
  display: inline-block;
  max-width: 25ch;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
  text-align: left;
}
.sas-radius-page #subsTable.names-wide .sas-user-copywrap a.sas-user-text {
  max-width: none;
}
.sas-ip-wrap a,
.sas-ip-wrap span {
  overflow: visible;
  white-space: nowrap;
  min-width: 0;
  text-align: left;
}
.sas-user-copy {
  flex: 0 0 auto;
  border: 0; background: #e8eef3; color: #334155; border-radius: 4px;
  cursor: pointer; padding: 2px 6px; font-size: 12px; line-height: 1.3;
}
.sas-user-copy:hover { background: #d5dee7; }
.sas-card-list { list-style: none; margin: 6px 0 0; padding: 0; max-height: 132px; overflow: auto; border: 1px solid #e5e5e5; border-radius: 4px; }
.sas-card-list li { border-bottom: 1px solid #f0f0f0; }
.sas-card-list label { display: flex; gap: 8px; align-items: center; padding: 5px 8px; cursor: pointer; font-family: Consolas, Monaco, monospace; font-size: 12px; }
.sas-card-list label:hover { background: #eef7fb; }
.sas-card-empty { padding: 10px; text-align: center; color: #dd4b39; font-weight: 700; font-size: 13px; }
.sas-table-card { background: #fff; border: 1px solid #d2d6de; }
.sas-table-card.is-quiet-refresh {
  position: relative;
  pointer-events: none;
}
.sas-table-card.is-quiet-refresh::after {
  content: '';
  position: absolute;
  inset: 0;
  z-index: 8;
  background: rgba(248, 250, 252, 0.28);
  -webkit-backdrop-filter: blur(1.5px);
  backdrop-filter: blur(1.5px);
  pointer-events: none;
}
.sas-table-card.is-quiet-refresh .table-wrap {
  opacity: 0.72;
  transition: opacity .15s ease;
}
.sas-table-headbar {
  background: #eef2f6; color: #1e293b; padding: 6px 10px;
  display: flex; align-items: center; justify-content: flex-start; gap: 8px 10px;
  font-weight: 700; font-size: 14px; flex-wrap: nowrap;
  border-bottom: 1px solid #d2d6de;
}
.sas-table-headbar .sas-found {
  font-weight: 600; opacity: 1; color: #64748b;
  font-size: 11px; line-height: 1.2; white-space: nowrap;
}
.sas-table-headbar .sas-found.is-syncing {
  display: inline-flex; align-items: center; gap: 6px;
  color: #1d4ed8; font-weight: 800; font-variant-numeric: tabular-nums;
}
.sas-found-ring {
  width: 18px; height: 18px; flex: 0 0 auto;
}
.sas-found-ring svg {
  width: 18px; height: 18px; display: block; transform: rotate(-90deg);
}
.sas-found-ring .fr-track { fill: none; stroke: #dbe4f0; stroke-width: 3.5; }
.sas-found-ring .fr-fill {
  fill: none; stroke: #2563eb; stroke-width: 3.5; stroke-linecap: round;
  stroke-dasharray: 100; stroke-dashoffset: 72;
  animation: sasFoundSpin 1.1s linear infinite;
}
.sas-found.is-syncing .fr-fill.is-prog {
  animation: none;
  transition: stroke-dashoffset .35s ease;
}
@keyframes sasFoundSpin {
  to { stroke-dashoffset: -28; }
}
.sas-headbar-lead {
  display: flex; align-items: center; gap: 10px;
  flex: 0 1 auto; min-width: 0;
}
.sas-headbar-title {
  display: flex;
  flex-direction: row;
  flex-wrap: wrap;
  align-items: baseline;
  justify-content: flex-start;
  gap: 6px 10px;
  flex: 0 1 auto;
  min-width: 0;
  line-height: 1.15;
}
.sas-headbar-name { font-weight: 800; font-size: 15px; color: #0f172a; white-space: nowrap; }
.sas-radius-page .sas-table-headbar .ops-top-btn::after { content: none !important; display: none !important; }
.sas-headbar-actions {
  display: flex; align-items: center; gap: 8px; flex: 1 1 auto; min-width: 0;
}
.sas-table-tools {
  display: flex; align-items: center; flex: 0 0 auto; gap: 1px;
  border: 0; background: transparent; overflow: visible;
}
.sas-table-tools .tool-ico {
  appearance: none; border: 0; background: transparent; color: #9aa8b6;
  width: 32px; height: 32px; cursor: pointer; padding: 0;
  display: inline-flex; align-items: center; justify-content: center;
  text-decoration: none; box-sizing: border-box;
  border-radius: 6px;
}
.sas-table-tools .tool-ico:hover { color: #3c8dbc; background: #f3f7fa; }
.sas-table-tools .tool-ico.is-on { color: #3c8dbc; background: transparent; }
.sas-table-tools .tool-ico svg { display: block; }
.sas-table-headbar .sas-search-wrap { flex: 1 1 280px; width: auto; min-width: 180px; max-width: none; align-self: center; }
.sas-table-headbar .sas-search-wrap input {
  height: 40px;
  min-height: 40px;
  font-size: 14px;
  background: #fff;
  border-color: #9aa8b5;
  text-align: center;
  line-height: normal;
  padding-block: 0;
}
.sas-table-headbar .ops-top-btn {
  height: 34px !important; min-height: 34px; min-width: 8.5rem !important;
  padding: 0 16px !important; font-size: 14px !important; line-height: 34px;
  overflow: hidden;
  position: relative;
  z-index: 3;
}
.sas-mode-row {
  display: flex; flex-wrap: wrap; align-items: center; gap: 12px 18px; margin: 10px 0 8px;
}
.sas-mode-row > label {
  display: inline-flex !important; align-items: center; gap: 8px;
  margin: 0; min-height: 0; font-size: 13px; font-weight: 600; color: #333; cursor: pointer;
}
.sas-mode-row input[type="radio"] {
  width: 16px !important; height: 16px !important; min-height: 0 !important;
  padding: 0 !important; margin: 0; flex: 0 0 16px; accent-color: #2b6c9a;
}
.sas-card-list input[type="radio"] {
  width: 16px !important; height: 16px !important; min-height: 0 !important; padding: 0 !important; flex: 0 0 16px;
}
.sas-table-card { padding-bottom: 8px; }
#subsPager {
  margin: 12px 12px 16px !important;
  padding-bottom: 4px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 10px;
  direction: ltr;
}
.subs-pager-pages,
.subs-pager-sizes {
  display: flex;
  flex-wrap: nowrap;
  align-items: center;
  justify-content: center;
  gap: 2px;
  flex: 0 0 auto;
  background: #f7f9fb;
  border: 1px solid #e6edf3;
  border-radius: 10px;
  padding: 3px;
}
.pager-n {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 28px;
  height: 28px;
  padding: 0 7px;
  border-radius: 7px;
  color: #7b8794;
  font-size: 13px;
  font-weight: 400;
  line-height: 1;
  text-decoration: none;
  font-family: "Segoe UI", Tahoma, Arial, sans-serif;
}
.pager-n:hover { color: #334155; background: rgba(255,255,255,.7); }
.pager-n.is-on {
  background: #fff;
  color: #1e293b;
  box-shadow: 0 1px 2px rgba(15, 23, 42, .06);
}
.pager-n.is-off { opacity: .28; pointer-events: none; }
.pager-n.pager-arrow { font-size: 15px; color: #94a3b8; min-width: 26px; }
.sas-row-flash td { background: #fff6d6 !important; }
.sas-act-wa { margin-top: 8px; width: 100%; }
#sasActModal .sas-act-opts {
  display: flex;
  flex-direction: column;
  gap: 0;
  margin: 0;
  padding: 0;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  background: #fff;
  overflow: hidden;
}
#sasActModal .sas-act-opt {
  display: flex;
  width: 100%;
  margin: 0;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  box-sizing: border-box;
  min-height: 40px;
  padding: 8px 12px;
  border-bottom: 1px solid #eef2f7;
}
#sasActModal .sas-act-opt:last-child { border-bottom: 0; }
#sasActModal .sas-act-opt .toggle-ui {
  width: 40px; height: 22px; flex: 0 0 40px;
}
#sasActModal .sas-act-opt .toggle-ui::after {
  width: 16px; height: 16px; top: 3px;
}
#sasActModal .sas-act-opt .toggle-text {
  flex: 1 1 auto;
  order: -1;
  font-size: 13px;
  font-weight: 700;
  color: #1e293b;
  text-align: start;
}
#sasActModal .sas-act-wa .toggle {
  display: flex;
  width: 100%;
  margin: 0;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  box-sizing: border-box;
  min-height: 28px;
}
#sasActModal .sas-act-wa .toggle-ui {
  width: 38px; height: 22px; flex: 0 0 38px;
}
#sasActModal .sas-act-wa .toggle-ui::after {
  width: 16px; height: 16px; top: 3px;
}
#sasActModal .sas-act-wa .toggle-text { font-size: 12px; }
#sasActModal .quick-nested-toggle {
  display: none !important;
}
#sasActModal .sas-act-field {
  display: block;
  margin: 0 0 8px;
  min-height: 0;
  font-size: 12px;
  font-weight: 700;
  color: #64748b;
}
#sasActModal select,
#sasActModal input[type="number"] {
  width: 100%;
  height: 36px;
  margin-top: 4px;
  border-radius: 8px;
  font-size: 13px;
}
#sasActModal .sas-seg {
  display: flex;
  flex-direction: column;
  flex-wrap: nowrap;
  align-items: stretch;
  width: 100%;
  box-sizing: border-box;
  margin: 0 0 8px;
  padding: 0;
  gap: 4px;
  background: transparent;
  border-radius: 0;
}
#sasActModal .sas-seg-opt {
  flex: 0 0 auto;
  display: flex !important;
  align-items: center;
  gap: 8px;
  margin: 0 !important;
  min-width: 0;
  min-height: 28px;
  font-size: inherit;
  font-weight: inherit;
  color: inherit;
  cursor: pointer;
}
#sasActModal .sas-seg-opt input {
  position: static;
  opacity: 1;
  pointer-events: auto;
  width: 16px;
  height: 16px;
  flex: 0 0 16px;
  margin: 0;
  accent-color: #2563eb;
}
#sasActModal .sas-seg-opt span {
  display: inline-flex;
  align-items: center;
  justify-content: flex-start;
  width: auto;
  height: auto;
  min-height: 0;
  padding: 0;
  border-radius: 0;
  font-size: 13px;
  font-weight: 700;
  color: #1e293b;
  text-align: start;
  background: transparent;
  box-shadow: none;
}
#sasActModal .sas-seg-opt input:checked + span {
  background: transparent;
  color: #0f172a;
  box-shadow: none;
}
#sasActModal .pay-mode-box {
  margin: 8px 0 10px;
}
#sasActModal .pay-mode-row {
  margin-top: 6px;
}
#sasActModal #sasActCardBox { margin: 0 0 6px; }
#sasActModal #sasActCardBox select { margin-top: 0; }
#sasActModal .sas-act-below {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin: 0 0 6px;
  min-width: 0;
}
#sasActModal .sas-act-debts {
  margin: 0;
  padding: 0;
  border: 0;
  border-radius: 0;
  background: transparent;
  overflow: visible;
  flex: 1 1 auto;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
#sasActModal .sas-act-ledger {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 6px;
  padding: 0;
  margin: 0;
}
#sasActModal .sas-act-metric {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  justify-content: space-between;
  gap: 6px;
  min-height: 64px;
  padding: 10px 10px 9px;
  border-radius: 14px;
  background:
    linear-gradient(165deg, rgba(255,255,255,0.95) 0%, rgba(248,250,252,0.9) 100%);
  border: 1px solid rgba(226, 232, 240, 0.95);
  box-shadow: 0 1px 0 rgba(255,255,255,0.8) inset;
  overflow: hidden;
}
#sasActModal .sas-act-metric::before {
  content: "";
  position: absolute;
  inset-inline-start: 0;
  top: 10px;
  bottom: 10px;
  width: 3px;
  border-radius: 999px;
  background: #cbd5e1;
}
#sasActModal .sas-act-metric .m-lab {
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.02em;
  color: #64748b;
  line-height: 1.2;
  max-width: 100%;
}
#sasActModal .sas-act-metric .m-val {
  font-size: 13px;
  font-weight: 900;
  color: #0f172a;
  font-variant-numeric: tabular-nums;
  line-height: 1.15;
  word-break: break-word;
}
#sasActModal .sas-act-metric.is-old::before { background: #f59e0b; }
#sasActModal .sas-act-metric.is-old .m-val { color: #b45309; }
#sasActModal .sas-act-metric.is-old.is-zero {
  opacity: 0.55;
}
#sasActModal .sas-act-metric.is-old.is-zero .m-val { color: #94a3b8; }
#sasActModal .sas-act-metric.is-act::before { background: #22c55e; }
#sasActModal .sas-act-metric.is-act .m-val { color: #15803d; }
#sasActModal .sas-act-metric.is-act.is-debt::before { background: #38bdf8; }
#sasActModal .sas-act-metric.is-act.is-debt .m-val { color: #0369a1; }
#sasActModal .sas-act-metric.is-total {
  background:
    linear-gradient(155deg, #0f172a 0%, #1e293b 55%, #0f766e 140%);
  border-color: transparent;
  box-shadow: 0 10px 22px rgba(15, 23, 42, 0.18);
}
#sasActModal .sas-act-metric.is-total::before { background: #5eead4; }
#sasActModal .sas-act-metric.is-total .m-lab { color: rgba(226,232,240,0.78); }
#sasActModal .sas-act-metric.is-total .m-val { color: #f8fafc; font-size: 14px; }
#sasActModal .sas-act-debt-detail {
  display: none;
  margin: 0;
  padding: 0;
}
#sasActModal .sas-act-debt-detail.has-lines {
  display: block;
}
#sasActModal .sas-act-debts .d-empty {
  color: #64748b;
  font-size: 12px;
  margin: 0;
}
#sasActModal .sas-act-debts ul {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 4px;
  max-height: none;
  overflow: visible;
}
#sasActModal .sas-act-debts li {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 10px;
  font-size: 11px;
  padding: 7px 10px;
  color: #475569;
  background: #fff;
  border: 1px solid #e8eef5;
  border-radius: 999px;
}
#sasActModal .sas-act-debts li span {
  flex: 1 1 auto;
  min-width: 0;
  line-height: 1.25;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
#sasActModal .sas-act-debts li strong {
  flex: 0 0 auto;
  color: #0f172a;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}
#sasActModal .sas-act-debts.is-empty {
  display: none !important;
}
#sasActModal #sasActCardHint { font-size: 11px; margin: 4px 0 8px; color: #64748b; }
#sasActModal #sasActCardHint.is-ok { display: block; }
.sas-act-who { margin: 0; display:flex; align-items:center; gap:10px; }
.sas-act-logo { width:36px; height:36px; object-fit:contain; border-radius:8px; background:#fff; flex:0 0 auto; }
.sas-act-logo[hidden] { display:none !important; }
.sas-act-name { font-weight: 800; font-size: 14px; color: #1e293b; line-height: 1.25; }
.sas-act-user {
  display: flex; align-items: center; gap: 6px;
  margin-top: 1px; font-size: 12px; color: #64748b;
  font-family: Consolas, Monaco, monospace;
}
.sas-act-copy {
  border: 0; background: #e2e8f0; color: #334155;
  border-radius: 4px; cursor: pointer; padding: 1px 6px;
  font-size: 11px; line-height: 1.4;
}
.sas-act-copy:hover { background: #cbd5e1; }
.sas-radius-page .ops-top-btn {
  background: #2b6c9a !important; border-color: #245e86 !important; color: #fff !important;
  border-radius: 6px; font-weight: 800; min-width: 8.5rem;
  letter-spacing: 0.01em;
}
#sasActModal:not(.hidden) {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 10px;
  overflow: hidden;
}
#sasActModal .ops-modal-card.sas-act-card,
#sasActModal .ops-modal-card.sas-act-card {
  position: relative;
  display: flex;
  flex-direction: column;
  max-width: min(440px, calc(100vw - 16px));
  width: min(440px, calc(100vw - 16px));
  padding: 10px 12px 0;
  max-height: min(100dvh, 100vh);
  overflow: hidden;
  box-sizing: border-box;
  border-radius: 14px;
}
#sasActModal .ops-modal-head {
  margin-bottom: 6px;
  align-items: flex-start;
  gap: 8px;
}
.sas-act-head-actions {
  display: inline-flex;
  align-items: center;
  flex-direction: row;
  gap: 8px;
  flex: 0 0 auto;
}
.sas-act-ico {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 38px;
  height: 38px;
  min-width: 38px;
  padding: 0;
  border-radius: 999px;
  border: 1px solid #e2e8f0;
  background: #f8fafc;
  color: #334155;
  font-size: 18px;
  font-weight: 800;
  line-height: 1;
  cursor: pointer;
  box-shadow: 0 1px 0 rgba(255,255,255,0.85) inset;
  transition: background .15s ease, transform .12s ease, border-color .15s ease, color .15s ease;
}
.sas-act-ico:hover {
  background: #eef2f7;
  border-color: #cbd5e1;
}
.sas-act-ico:active {
  transform: scale(0.96);
}
.sas-act-ico.is-refresh {
  font-size: 17px;
}
.sas-act-ico.is-close {
  background: #0f172a;
  border-color: #0f172a;
  color: #fff;
  font-size: 22px;
  font-weight: 700;
}
.sas-act-ico.is-close:hover {
  background: #1e293b;
  border-color: #1e293b;
  color: #fff;
}
.sas-act-ico:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}
#sasActModal .ops-modal-head h3 { display: none; }
.sas-act-name { font-weight: 800; font-size: 15px; color: #1e293b; line-height: 1.25; }
#sasActModal.is-ftth .sas-act-field,
#sasActModal.is-ftth .sas-seg,
#sasActModal.is-ftth #sasActCreditBox,
#sasActModal.is-ftth #sasActRewardBox,
#sasActModal.is-ftth .sas-act-debts.is-empty { display: none !important; }
#sasActModal.is-ftth .ops-modal-head {
  position: relative;
  justify-content: center;
  align-items: center;
  text-align: center;
  min-height: 52px;
  margin-bottom: 10px;
  padding: 6px 56px;
  box-sizing: border-box;
}
#sasActModal.is-ftth .ops-modal-head > div:first-child {
  flex: 1 1 auto;
  min-width: 0;
  max-width: 100%;
  overflow: hidden;
}
#sasActModal.is-ftth .sas-act-who { width: 100%; text-align: center; margin: 0; min-width: 0; max-width: 100%; overflow: hidden; }
#sasActModal.is-ftth .sas-act-user { display: none !important; }
#sasActModal.is-ftth .sas-act-name {
  font-size: 22px; text-align: center; width: 100%; max-width: 100%;
  line-height: 1.2; letter-spacing: 0;
  white-space: nowrap; overflow: hidden; text-overflow: clip;
  background: linear-gradient(120deg, #0f172a, #0f766e 55%, #22c55e);
  -webkit-background-clip: text; background-clip: text; color: transparent;
  animation: ftthName 2.8s ease-in-out infinite;
}
#sasActModal.is-ftth .sas-act-head-actions {
  position: static;
  display: contents;
}
#sasActModal.is-ftth .sas-act-ico {
  position: absolute;
  top: 2px;
  width: 42px; height: 42px; min-width: 42px;
  border: 0; border-radius: 14px;
  font-size: 20px; line-height: 1;
  box-shadow: 0 8px 18px rgba(15, 23, 42, 0.10);
  transition: transform .18s ease, box-shadow .18s ease, filter .18s ease;
  overflow: hidden;
  z-index: 2;
}
.sas-act-ico .ico-ftth { display: none; }
.sas-act-ico .ico-old { display: inline-flex; align-items: center; justify-content: center; line-height: 1; }
#sasActModal.is-ftth .sas-act-ico .ico-old { display: none; }
#sasActModal.is-ftth .sas-act-ico .ico-ftth { display: inline-flex; align-items: center; justify-content: center; }
#sasActModal.is-ftth .sas-act-ico .ico-ftth svg { display: block; }
#sasActModal.is-ftth .sas-act-ico.is-refresh {
  inset-inline-start: 2px;
  background: linear-gradient(145deg, #ecfeff, #a5f3fc 55%, #67e8f9);
  color: #0e7490;
  box-shadow: 0 10px 22px rgba(6, 182, 212, 0.22);
}
#sasActModal.is-ftth .sas-act-ico.is-refresh .ico-ftth {
  animation: ftthRefreshIdle 2.2s ease-in-out infinite;
}
#sasActModal.is-ftth .sas-act-ico.is-refresh:hover {
  transform: translateY(-1px) scale(1.05);
  box-shadow: 0 14px 28px rgba(6, 182, 212, 0.3);
}
#sasActModal.is-ftth .sas-act-ico.is-refresh:hover .ico-ftth,
#sasActModal.is-ftth .sas-act-ico.is-refresh.is-spin .ico-ftth {
  animation: ftthRefreshSpin .65s linear infinite;
}
#sasActModal.is-ftth .sas-act-ico.is-close {
  inset-inline-end: 2px;
  background: linear-gradient(145deg, #fff1f2, #fecdd3 50%, #fda4af);
  color: #be123c;
  font-size: 18px;
  box-shadow: 0 10px 22px rgba(244, 63, 94, 0.2);
}
#sasActModal.is-ftth .sas-act-ico.is-close .ico-ftth {
  animation: ftthClosePulse 1.7s ease-in-out infinite;
}
#sasActModal.is-ftth .sas-act-ico.is-close:hover {
  transform: translateY(-1px) scale(1.05);
  box-shadow: 0 14px 28px rgba(244, 63, 94, 0.28);
}
#sasActModal.is-ftth .sas-act-ico.is-close:hover .ico-ftth {
  animation: ftthClosePop .42s ease;
}
#sasActModal.is-ftth .sas-act-ico:disabled {
  opacity: 0.55; filter: grayscale(0.35);
}
@keyframes ftthRefreshIdle {
  0%, 100% { transform: rotate(0deg) scale(1); }
  35% { transform: rotate(-20deg) scale(1.06); }
  65% { transform: rotate(20deg) scale(1.04); }
}
@keyframes ftthRefreshSpin {
  to { transform: rotate(360deg); }
}
@keyframes ftthClosePulse {
  0%, 100% { transform: scale(1); }
  50% { transform: scale(1.12); }
}
@keyframes ftthClosePop {
  0% { transform: scale(1) rotate(0deg); }
  35% { transform: scale(1.28) rotate(-10deg); }
  70% { transform: scale(0.92) rotate(6deg); }
  100% { transform: scale(1) rotate(0deg); }
}
#sasActModal.is-ftth #sasActCardBox select {
  height: 52px; border-radius: 16px; font-weight: 800; font-size: 15px;
  border: 1px solid #99f6e4; background: #f0fdfa;
}
#sasActModal.is-ftth .sas-act-print { display: flex !important; }
#sasActCardManual { display: none; margin-top: 0; }
#sasActModal.is-ftth #sasActCardBox.is-manual #sasActCardSelect { display: none; }
#sasActModal.is-ftth #sasActCardBox.is-manual #sasActCardManual { display: block; }
#sasActModal.is-ftth #sasActCardBox:not(.is-manual) #sasActCardManual { display: none; }
#sasActCardSwap {
  display: none;
  align-items: center;
  justify-content: center;
  gap: 4px;
  height: 28px;
  padding: 0 10px;
  margin: 0 0 6px auto;
  border: 1px solid #99f6e4;
  border-radius: 999px;
  background: #fff;
  color: #0f766e;
  font-size: 12px;
  font-weight: 800;
  cursor: pointer;
  box-shadow: 0 4px 12px rgba(15, 118, 110, 0.08);
  transition: transform .15s ease, background .15s ease, box-shadow .15s ease;
}
#sasActModal.is-ftth #sasActCardSwap { display: inline-flex; }
#sasActCardSwap .emo { font-size: 13px; line-height: 1; }
#sasActCardSwap:hover {
  transform: translateY(-1px);
  background: #f0fdfa;
  box-shadow: 0 8px 16px rgba(15, 118, 110, 0.14);
}
#sasActCardSwap.is-forced {
  opacity: 0.72;
  cursor: default;
  pointer-events: none;
  background: #f8fafc;
  border-color: #e2e8f0;
  color: #64748b;
  box-shadow: none;
}
#sasActModal.is-ftth #sasActCardBox {
  display: flex;
  flex-direction: column;
  align-items: stretch;
}
#sasActModal.is-ftth #sasActCardHint {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin: 6px 0 0;
}
#sasActModal.is-ftth #sasActCardHint .sas-act-hint-txt { flex: 1; min-width: 0; }
.sas-act-pin-wrap {
  position: relative; display: flex; align-items: center; gap: 10px;
  max-width: 100%; min-width: 0;
}
.sas-act-pin-wrap input {
  flex: 1; width: 100%; min-width: 0; max-width: 100%; height: 52px; border-radius: 16px; font-weight: 800; font-size: 18px;
  letter-spacing: 0.04em; text-align: center; direction: ltr;
  border: 1px solid #99f6e4; background: #f0fdfa; color: #0f172a;
  box-sizing: border-box; padding: 0 14px;
}
.sas-act-pin-wrap input:focus {
  outline: none; border-color: #14b8a6; box-shadow: 0 0 0 3px rgba(20, 184, 166, 0.18);
}
.sas-act-pin-wrap input.is-bad {
  border-color: #f87171; background: #fef2f2; color: #991b1b;
}
.sas-act-pin-wrap input.is-ok {
  border-color: #4ade80; background: #f0fdf4; color: #166534;
}
.sas-act-pin-status {
  flex: 0 0 42px; width: 42px; height: 42px; border-radius: 999px;
  display: none; align-items: center; justify-content: center;
  font-size: 20px; font-weight: 900; box-sizing: border-box;
}
.sas-act-pin-status.is-wait,
.sas-act-pin-status.is-ok,
.sas-act-pin-status.is-bad { display: inline-flex; }
.sas-act-pin-status.is-wait {
  border: 3px solid rgba(22, 163, 74, 0.22);
  border-top-color: #16a34a;
  animation: sasActSpin .7s linear infinite;
  background: #ecfdf5;
}
.sas-act-pin-status.is-ok {
  background: #16a34a; color: #fff; box-shadow: 0 8px 18px rgba(22, 163, 74, 0.28);
}
.sas-act-pin-status.is-bad {
  background: #dc2626; color: #fff; box-shadow: 0 8px 18px rgba(220, 38, 38, 0.28);
}
#sasActCardManual .sas-act-pin-lab {
  display: block; margin: 0 0 8px; font-size: 13px; font-weight: 800; color: #0f766e;
}
.sas-act-print { display: none; }
@keyframes ftthName {
  0%, 100% { filter: drop-shadow(0 0 0 rgba(34,197,94,0)); }
  50% { filter: drop-shadow(0 6px 12px rgba(15,118,110,.25)); }
}
#sasActModal .sas-act-body {
  flex: 1 1 auto;
  min-height: 0;
  min-width: 0;
  max-width: 100%;
  overflow-x: hidden;
  overflow-y: auto;
  -webkit-overflow-scrolling: touch;
  padding-bottom: 4px;
  scrollbar-width: none;
  -ms-overflow-style: none;
}
#sasActModal .sas-act-body::-webkit-scrollbar {
  width: 0;
  height: 0;
  display: none;
}
#sasActModal .sas-act-body > * {
  max-width: 100%;
  min-width: 0;
  box-sizing: border-box;
}
#sasActModal .sas-act-field { margin: 0 0 6px; }
#sasActModal .sas-seg { margin: 0 0 6px; }
#sasActModal .pay-mode-box { margin: 0 0 10px; }
#sasActModal .sas-act-below { margin: 0 0 4px; }
#sasActModal .sas-act-debts { margin: 0; }
#sasActModal .sas-act-wa {
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
  width: 100%;
  padding: 8px 10px;
  border: 1px solid #dbe4ee;
  border-radius: 8px;
  background: #fff;
  box-sizing: border-box;
}
#sasActModal .sas-act-wa .toggle {
  display: flex;
  width: 100%;
  margin: 0;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  box-sizing: border-box;
  min-height: 28px;
}
#sasActModal .sas-act-foot,
#sasActModal .sas-act-foot {
  flex: 0 0 auto;
  position: sticky;
  bottom: 0;
  z-index: 5;
  display: flex !important;
  flex-direction: column !important;
  align-items: stretch !important;
  justify-content: center;
  align-self: stretch !important;
  width: 100% !important;
  max-width: none !important;
  margin: 0 !important;
  padding: 10px 0 12px;
  box-sizing: border-box;
  border-top: 0 !important;
  background: transparent !important;
  box-shadow: none !important;
}
#sasActModal .sas-act-foot .btn,
#sasActModal #sasActSubmit,
#sasActModal .sas-act-main-btn,
#sasActModal .sas-act-foot .btn,
#sasActModal #sasActSubmit,
#sasActModal .sas-act-main-btn {
  position: relative !important;
  overflow: hidden !important;
  display: flex !important;
  align-items: center !important;
  justify-content: center !important;
  align-self: stretch !important;
  flex: 0 0 auto !important;
  float: none !important;
  width: 100% !important;
  max-width: none !important;
  min-width: 100% !important;
  margin: 0 !important;
  padding: 0 16px !important;
  height: 68px !important;
  min-height: 68px !important;
  border-radius: 18px !important;
  font-weight: 800 !important;
  font-size: 21px !important;
  letter-spacing: 0.02em !important;
  line-height: 1.2 !important;
  background: linear-gradient(135deg, #16a34a 0%, #22c55e 55%, #4ade80 100%) !important;
  color: #fff !important;
  border: 0 !important;
  box-shadow: 0 14px 32px rgba(22, 163, 74, 0.35), 0 0 0 0 rgba(74, 222, 128, 0.4) !important;
  text-align: center !important;
  box-sizing: border-box !important;
  animation: none !important;
  cursor: pointer !important;
  transform-origin: center;
}
#sasActModal #sasActSubmit::before,
#sasActModal .sas-act-main-btn::before {
  content: none;
  animation: none;
}
.sas-act-confirm-layer {
  position: fixed;
  inset: 0;
  z-index: 100020;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
  background: rgba(15, 23, 42, 0.45);
  box-sizing: border-box;
}
.sas-act-confirm-layer.hidden,
.sas-act-confirm-layer[hidden] {
  display: none !important;
}
.sas-act-confirm-layer .sas-act-fab-confirm {
  position: relative;
  overflow: hidden;
  min-width: min(280px, 86vw);
  height: 68px;
  padding: 0 28px;
  border: 0;
  border-radius: 20px;
  background: linear-gradient(135deg, #16a34a 0%, #22c55e 55%, #4ade80 100%);
  color: #fff;
  font-weight: 800;
  font-size: 21px;
  letter-spacing: 0.02em;
  cursor: pointer;
  box-shadow: 0 16px 40px rgba(22, 163, 74, 0.38), 0 0 0 0 rgba(74, 222, 128, 0.45);
  transform-origin: center;
}
.sas-act-confirm-layer .sas-act-fab-confirm.is-emo {
  animation: none;
}
.sas-act-confirm-layer .sas-act-fab-confirm::before {
  content: none;
  animation: none;
}
.sas-act-confirm-layer .sas-act-fab-confirm:hover {
  filter: brightness(1.05);
}
.sas-act-confirm-layer .sas-act-fab-confirm:active {
  transform: scale(0.97);
}
@keyframes sasFabPop {
  0% { transform: scale(0.72); opacity: 0; }
  70% { transform: scale(1.06); opacity: 1; }
  100% { transform: scale(1); }
}
@keyframes sasFabPulse {
  0%, 100% { box-shadow: 0 16px 40px rgba(22, 163, 74, 0.38), 0 0 0 0 rgba(74, 222, 128, 0.4); }
  50% { box-shadow: 0 18px 44px rgba(22, 163, 74, 0.45), 0 0 0 12px rgba(74, 222, 128, 0); }
}
@keyframes sasFabShine {
  0% { left: -40%; opacity: 0; }
  30% { opacity: 1; }
  100% { left: 120%; opacity: 0; }
}
#sasAskModal.is-emotion #sasAskYes {
  position: relative;
  overflow: hidden;
  background: linear-gradient(135deg, #16a34a 0%, #22c55e 55%, #4ade80 100%) !important;
  border: 0 !important;
  box-shadow: 0 12px 28px rgba(22, 163, 74, 0.35);
  animation: none;
}
#sasAskModal.is-emotion #sasAskYes::before {
  content: none;
  animation: none;
}
/* قديم: لا تخفي طبقة التأكيد الحالية (.sas-act-confirm-layer) */
.sas-act-confirm:not(.sas-act-confirm-layer) { display: none !important; }
.sas-act-pts {
  display: inline-block;
  margin-inline-start: 4px;
  font-size: 11px;
  font-weight: 700;
  color: #0369a1;
  opacity: .95;
}
.sas-act-bal-box {
  margin: 8px 0 2px;
  padding: 10px 12px;
  border-radius: 12px;
  background: linear-gradient(180deg, #f8fafc, #eef2ff);
  border: 1px solid #dbe3f0;
}
.sas-act-bal-box.is-reward {
  background: linear-gradient(180deg, #f7fee7, #ecfccb);
  border-color: #d9f99d;
}
.sas-act-bal-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  font-size: 13px;
  color: #334155;
}
.sas-act-bal-row + .sas-act-bal-row { margin-top: 6px; }
.sas-act-bal-row strong {
  font-size: 15px;
  font-weight: 800;
  color: #0f172a;
  direction: ltr;
}
#sasActCardsLoad {
  display: none;
  position: absolute;
  left: 0;
  right: 0;
  top: 0;
  bottom: 0;
  z-index: 70;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 14px;
  background: rgba(248, 250, 252, 0.42);
  -webkit-backdrop-filter: blur(10px);
  backdrop-filter: blur(10px);
  border-radius: inherit;
  pointer-events: auto;
}
#sasActCardsLoad[hidden] { display: none !important; }
#sasActModal.is-cards-loading #sasActCardsLoad {
  display: flex;
}
#sasActCardsLoad .sas-act-cards-spin {
  width: 46px;
  height: 46px;
  border: 4px solid rgba(15, 23, 42, 0.14);
  border-top-color: #0f172a;
  border-radius: 50%;
  animation: sasActSpin .7s linear infinite;
  box-shadow: 0 8px 24px rgba(15, 23, 42, 0.12);
}
#sasActCardsLoad .sas-act-cards-txt {
  color: #0f172a;
  font-size: 15px;
  font-weight: 800;
}
#sasActLock {
  display: none !important;
  position: absolute;
  left: 0;
  right: 0;
  top: 0;
  bottom: 0;
  z-index: 80;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 12px;
  background: rgba(15, 23, 42, 0.55);
  border-radius: inherit;
  pointer-events: auto;
}
#sasActModal.is-locking #sasActLock {
  display: flex !important;
}
#sasActModal.is-locking .sas-act-card > *:not(#sasActLock) {
  pointer-events: none !important;
}
#sasActLock .sas-act-lock-spin {
  width: 38px;
  height: 38px;
  border: 3px solid rgba(255,255,255,0.35);
  border-top-color: #fff;
  border-radius: 50%;
  animation: sasActSpin .7s linear infinite;
}
#sasActLock .sas-act-lock-txt {
  color: #fff;
  font-size: 15px;
  font-weight: 800;
}
@keyframes sasActSpin {
  to { transform: rotate(360deg); }
}
#sasActModal #sasActSubmit:hover:not(:disabled):not(.is-busy) {
  filter: brightness(1.06);
  background: linear-gradient(135deg, #16a34a 0%, #22c55e 55%, #4ade80 100%) !important;
}
#sasActModal #sasActSubmit:active,
#sasActModal #sasActSubmit.is-pressed,
#sasActModal #sasActSubmit.is-busy,
#sasActModal #sasActSubmit:disabled {
  background: linear-gradient(135deg, #15803d 0%, #16a34a 60%, #22c55e 100%) !important;
  color: #fff !important;
  opacity: 1;
  transform: scale(0.985);
  box-shadow: 0 8px 20px rgba(22, 163, 74, 0.3) !important;
  filter: none;
}
#sasActModal .sas-modal-err:empty { display: none; margin: 0; }
.sas-radius-page #sasActResultModal {
  z-index: 120;
}
.sas-radius-page #sasActResultModal .sas-act-result-card {
  width: min(400px, 100%);
  text-align: center;
  padding: 22px 20px 18px;
}
.sas-radius-page #sasActResultModal .sas-act-result-card.is-ok h3 { color: #166534; }
.sas-radius-page #sasActResultModal .sas-act-result-card.is-error h3 { color: #b91c1c; }
.sas-radius-page #sasActResultModal .sas-act-result-ico {
  width: 52px;
  height: 52px;
  margin: 0 auto 10px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 28px;
  font-weight: 800;
  line-height: 1;
}
.sas-radius-page #sasActResultModal .sas-act-result-card.is-ok .sas-act-result-ico {
  background: #dcfce7;
  color: #166534;
}
.sas-radius-page #sasActResultModal .sas-act-result-card.is-error .sas-act-result-ico {
  background: #fee2e2;
  color: #b91c1c;
}
.sas-radius-page #sasActResultModal h3 {
  margin: 0 0 8px;
  font-size: 20px;
}
.sas-radius-page #sasActResultModal p {
  margin: 0 0 16px;
  font-size: 14px;
  font-weight: 600;
  color: #334155;
  line-height: 1.55;
  white-space: pre-wrap;
}
.sas-radius-page #sasActResultModal .btn {
  width: 100%;
  height: 42px;
  font-weight: 800;
}
.sas-radius-page #sasProfModal .ops-modal-card {
  max-width: 360px;
  width: calc(100% - 32px);
  padding: 12px 14px;
  max-height: 92vh;
  overflow: auto;
  box-sizing: border-box;
}
#sasActModal.modal-backdrop, .sas-radius-page .modal-backdrop {
  z-index: 100010;
}
body:has(#sasActModal:not(.hidden)) .main-top,
body:has(#sasActModal:not(.hidden)) .fab-menu,
body:has(#sasActModal:not(.hidden)) .sidebar-toggle,
body:has(#sasActModal:not(.hidden)) .sidebar-toggle-bar {
  visibility: hidden !important;
  pointer-events: none !important;
}
#sasActModal.modal-backdrop {
  position: fixed !important;
  inset: 0 !important;
  z-index: 100010 !important;
}
@media (max-width: 560px) {
  #sasActModal:not(.hidden) {
    padding: 0 !important;
    align-items: stretch !important;
    justify-content: stretch !important;
    inset: 0 !important;
    top: 0 !important;
    right: 0 !important;
    bottom: 0 !important;
    left: 0 !important;
    width: 100% !important;
    height: 100% !important;
    height: 100dvh !important;
    max-height: 100dvh !important;
    overflow: hidden !important;
    background: #0b1220 !important;
    margin: 0 !important;
  }
  body:has(#sasActModal:not(.hidden)) {
    overflow: hidden !important;
    overscroll-behavior: none;
  }
  .sas-radius-page #sasProfModal {
    padding: 8px;
    align-items: flex-end;
  }
  #sasActModal .sas-seg {
    flex-direction: column !important;
    flex-wrap: nowrap !important;
    gap: 2px !important;
    margin: 0 0 4px !important;
  }
  #sasActModal .sas-seg-opt {
    min-height: 24px !important;
  }
  #sasActModal .sas-seg-opt span {
    font-size: 12.5px;
    height: auto;
    min-height: 0;
  }
  #sasActModal .ops-modal-card.sas-act-card {
    max-width: 100% !important;
    width: 100% !important;
    height: 100% !important;
    height: 100dvh !important;
    max-height: 100% !important;
    max-height: 100dvh !important;
    margin: 0 !important;
    padding: calc(6px + env(safe-area-inset-top, 0px)) 12px 0 !important;
    border-radius: 0 !important;
    border: 0 !important;
    box-shadow: none !important;
  }
  #sasActModal .ops-modal-head {
    margin-bottom: 4px !important;
  }
  #sasActModal .sas-act-body {
    overflow-x: hidden !important;
    overflow-y: auto !important;
    scrollbar-width: none;
    -ms-overflow-style: none;
    -webkit-overflow-scrolling: touch;
    overscroll-behavior: contain;
    display: flex;
    flex-direction: column;
    gap: 0;
  }
  #sasActModal .sas-act-field {
    margin: 0 0 4px !important;
  }
  #sasActModal select,
  #sasActModal input[type="number"] {
    height: 34px !important;
    margin-top: 2px !important;
  }
  #sasActModal .pay-mode-box {
    margin: 4px 0 6px !important;
  }
  #sasActModal .pay-mode-row {
    margin-top: 4px !important;
    gap: 6px !important;
  }
  #sasActModal .pay-mode-card {
    padding: 8px 8px !important;
    min-height: 0 !important;
  }
  #sasActModal .pay-mode-card small {
    font-size: 10px !important;
    line-height: 1.25 !important;
  }
  #sasActModal .sas-act-below {
    gap: 6px !important;
    margin: 0 !important;
    flex: 1 1 auto;
    min-height: 0;
  }
  #sasActModal .sas-act-opts {
    border-radius: 12px !important;
  }
  #sasActModal .sas-act-opt {
    min-height: 34px !important;
    padding: 6px 10px !important;
  }
  #sasActModal .sas-act-ledger {
    gap: 5px !important;
  }
  #sasActModal .sas-act-metric {
    min-height: 58px !important;
    padding: 8px 8px 7px !important;
    border-radius: 12px !important;
  }
  #sasActModal .sas-act-metric .m-lab {
    font-size: 9.5px !important;
  }
  #sasActModal .sas-act-metric .m-val {
    font-size: 12px !important;
  }
  #sasActModal .sas-act-metric.is-total .m-val {
    font-size: 13px !important;
  }
  #sasActModal .sas-act-debts ul {
    max-height: none !important;
    overflow: visible !important;
  }
  #sasActModal #sasActCardHint {
    margin: 2px 0 4px !important;
    font-size: 10.5px !important;
  }
  #sasActModal .sas-act-foot,
  #sasActModal .sas-act-foot {
    margin: 0 !important;
    width: 100% !important;
    align-items: stretch !important;
    padding: 8px 0 calc(10px + env(safe-area-inset-bottom, 0px)) !important;
  }
  #sasActModal #sasActSubmit,
  #sasActModal .sas-act-main-btn,
  #sasActModal #sasActSubmit,
  #sasActModal .sas-act-main-btn {
    width: 100% !important;
    min-width: 100% !important;
    max-width: none !important;
    border-radius: 14px !important;
    height: 56px !important;
    min-height: 56px !important;
    font-size: 18px !important;
  }
  .sas-radius-page #sasProfModal .ops-modal-card {
    max-width: 100%;
    width: 100%;
    padding: 12px;
    border-radius: 16px 16px 12px 12px;
  }
}
.sas-refresh-hint { font-size: 11px; font-weight: 600; color: #475569; padding: 0 12px; min-height: 0; }
.sas-refresh-hint:empty { display: none; padding: 0; }
.sas-search-wrap {
  position: relative;
  display: flex;
  align-items: center;
}
.sas-search-wrap .sas-search-ico {
  position: absolute;
  inset-inline-start: 8px;
  top: 50%;
  transform: translateY(-50%);
  display: flex;
  align-items: center;
  justify-content: center;
  width: 16px;
  height: 16px;
  color: #64748b;
  pointer-events: none;
}
.sas-search-wrap .sas-search-ico svg { display: block; }
.sas-search-wrap input {
  width: 100%; min-width: 0; height: 40px;
  padding-block: 0; padding-inline: 32px 30px;
  border: 1px solid #c5d0da; border-radius: 3px;
  font-size: 14px; font-family: inherit; background: #fff;
  text-align: center;
  line-height: normal;
  box-sizing: border-box;
}
.sas-search-wrap input:focus {
  outline: 0; border-color: #2b6c9a; box-shadow: 0 0 0 2px rgba(43,108,154,.18);
}
.sas-search-wrap .sas-search-clear {
  position: absolute; inset-inline-end: 6px; top: 50%; transform: translateY(-50%);
  width: 18px; height: 18px; line-height: 16px; text-align: center;
  border-radius: 50%; background: #e2e8f0; color: #334155;
  font-size: 14px; font-weight: 700; text-decoration: none;
}
.sas-radius-page .ops-dropdown { min-width: 188px; font-size: 13px; }
#colsDropdown { min-width: 260px; max-height: min(72vh, 520px); overflow: auto; }
#colsDropdown .cols-check {
  display: flex !important;
  align-items: center;
  gap: 6px;
  cursor: default;
  padding: 4px 6px;
}
#colsDropdown .cols-check > label {
  flex: 1 1 auto;
  min-width: 0;
  margin: 0;
  display: flex !important;
  align-items: center;
  gap: 8px;
  cursor: pointer;
  min-height: 0;
}
#colsDropdown .cols-handle,
#colsDropdown .cols-shift {
  flex: 0 0 auto;
  border: 0;
  background: #eef2f7;
  color: #334155;
  width: 26px;
  height: 26px;
  border-radius: 4px;
  padding: 0;
  font-size: 11px;
  line-height: 26px;
  cursor: pointer;
}
#colsDropdown .cols-handle { cursor: grab; letter-spacing: -1px; font-weight: 800; }
#colsDropdown .cols-check.is-drag { opacity: .45; }
#colsDropdown .cols-check.is-over { outline: 1px dashed #2b6c9a; }
@media (max-width: 860px) {
  .sas-radius-page #subsTable .col-num:not(.col-off) { display: table-cell !important; }
}
.sas-radius-page #subsTable .col-num,
.sas-radius-page #subsTable .sub-check-cell,
.sas-radius-page #subsTable td.status-cell,
.sas-radius-page #subsTable th.status-cell {
  white-space: nowrap;
  text-align: center !important;
  vertical-align: middle;
  color: #334155;
  box-sizing: border-box;
}
.sas-radius-page #subsTable .sub-check-cell {
  width: 22px;
  min-width: 22px;
  max-width: 26px;
  padding: 4px 0 !important;
}
.sas-radius-page #subsTable .col-num {
  width: 22px;
  min-width: 22px;
  max-width: 32px;
  padding: 4px 2px !important;
}
.sas-radius-page #subsTable td.status-cell,
.sas-radius-page #subsTable th.status-cell {
  width: 22px !important;
  min-width: 22px !important;
  max-width: 22px !important;
  padding: 4px 2px !important;
  text-align: center !important;
  box-sizing: border-box;
  overflow: hidden;
}
.sas-radius-page #subsTable td.status-cell { position: relative; }
.sas-radius-page #subsTable td.status-cell .sub-act-mark {
  position: absolute;
  left: 50%;
  top: 50%;
  margin: 0;
  transform: translate(-50%, -50%);
  z-index: 3;
  background: #fff;
  border-radius: 50%;
}
.sas-radius-page #subsTable th.status-cell .sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  padding: 0;
  margin: -1px;
  overflow: hidden;
  clip: rect(0, 0, 0, 0);
  border: 0;
}
.sas-radius-page #subsTable th.status-cell .status-col-ico {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 14px;
  height: 14px;
  color: #64748b;
  vertical-align: middle;
}
.sas-radius-page #subsTable th.status-cell .status-col-ico svg {
  display: block;
  width: 14px;
  height: 14px;
}
.sas-radius-page .table-wrap { width: 100%; overflow: auto; max-width: 100%; overflow-anchor: none; }
.sas-radius-page #subsTable {
  width: 100%;
  min-width: 100%;
  border-collapse: collapse;
  table-layout: auto;
}
.sas-radius-page #subsTable th,
.sas-radius-page #subsTable td {
  text-align: center;
  vertical-align: middle;
  overflow: hidden;
  white-space: nowrap;
  font-family: var(--font, "Tajawal", "Segoe UI", Tahoma, Arial, sans-serif);
}
.sas-radius-page #subsTable th {
  background: #f4f4f4; color: #475569;
  font-size: 13px; font-weight: 600;
  padding: 5px 6px; border-bottom: 1px solid #e5e5e5;
  line-height: 1.3;
}
.sas-radius-page #subsTable th .th-sort {
  display: inline;
  white-space: nowrap;
  font-family: inherit;
  font-weight: inherit;
}
.sas-radius-page #subsTable td {
  padding: 4px 6px;
  font-size: 13px; font-weight: 500;
  color: #334155;
  border-bottom: 1px solid #ececec;
}
.sas-radius-page #subsTable td a,
.sas-radius-page #subsTable td .cell-edit,
.sas-radius-page #subsTable td .sub-ping,
.sas-radius-page #subsTable td .sub-ago,
.sas-radius-page #subsTable td strong {
  font-family: inherit;
  font-weight: 500;
  font-size: 13px;
}
/* يسار: بيانات لاتينية/أرقام */
.sas-radius-page #subsTable th.col-user,
.sas-radius-page #subsTable td.col-user,
.sas-radius-page #subsTable th.col-ip,
.sas-radius-page #subsTable td.col-ip,
.sas-radius-page #subsTable th.col-mac,
.sas-radius-page #subsTable td.col-mac,
.sas-radius-page #subsTable th.col-phone,
.sas-radius-page #subsTable td.col-phone,
.sas-radius-page #subsTable th.col-exp,
.sas-radius-page #subsTable td.col-exp,
.sas-radius-page #subsTable th.col-traf,
.sas-radius-page #subsTable td.col-traf,
.sas-radius-page #subsTable th.col-grace,
.sas-radius-page #subsTable td.col-grace,
.sas-radius-page #subsTable th.col-num,
.sas-radius-page #subsTable td.col-num {
  text-align: left !important;
  direction: ltr;
  unicode-bidi: isolate;
}
.sas-radius-page #subsTable th.col-days,
.sas-radius-page #subsTable td.col-days {
  text-align: center !important;
  direction: ltr;
  unicode-bidi: isolate;
  width: 1%;
  min-width: 0;
  padding-left: 4px !important;
  padding-right: 4px !important;
  white-space: nowrap;
}
/* يمين: أسماء ونصوص عربية */
.sas-radius-page #subsTable th.col-fn,
.sas-radius-page #subsTable td.col-fn,
.sas-radius-page #subsTable th.col-ln,
.sas-radius-page #subsTable td.col-ln,
.sas-radius-page #subsTable th.col-parent,
.sas-radius-page #subsTable td.col-parent,
.sas-radius-page #subsTable th.col-pkg,
.sas-radius-page #subsTable td.col-pkg,
.sas-radius-page #subsTable th.col-rent,
.sas-radius-page #subsTable td.col-rent,
.sas-radius-page #subsTable th.col-debt,
.sas-radius-page #subsTable td.col-debt {
  text-align: right !important;
  direction: rtl;
  unicode-bidi: isolate;
}
.sas-radius-page #subsTable td.col-user,
.sas-radius-page #subsTable th.col-user {
  max-width: 14rem;
}
.sas-radius-page #subsTable td.col-ip,
.sas-radius-page #subsTable th.col-ip,
.sas-radius-page #subsTable td.col-phone,
.sas-radius-page #subsTable th.col-phone,
.sas-radius-page #subsTable td.col-pkg,
.sas-radius-page #subsTable th.col-pkg,
.sas-radius-page #subsTable td.col-debt,
.sas-radius-page #subsTable th.col-debt,
.sas-radius-page #subsTable .col-pkg,
.sas-radius-page #subsTable .col-parent {
  max-width: 11rem;
}
.sas-radius-page #subsTable .col-rent { min-width: 0 !important; }
.sas-radius-page #subsTable .cell-edit,
.sas-radius-page #subsTable .sas-link,
.sas-radius-page #subsTable .debt-amt,
.sas-radius-page #subsTable .rent-cell-edit {
  text-align: inherit !important;
  font-family: inherit;
}
.sas-radius-page #subsTable .cell-edit {
  display: inline-block;
  max-width: 100%;
}
.sas-radius-page #subsTable th.col-fn .th-sort,
.sas-radius-page #subsTable td.col-fn .sas-fn-link,
.sas-radius-page #subsTable th.col-ln .th-sort {
  direction: rtl;
  text-align: right !important;
  unicode-bidi: isolate;
  font-family: inherit;
}
.sas-radius-page #subsTable td.col-ip .sas-ip-wrap {
  display: inline-flex;
  justify-content: flex-start;
  width: auto;
  max-width: 100%;
}
.sas-radius-page #subsTable th.col-mac,
.sas-radius-page #subsTable td.col-mac {
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
}
.sas-radius-page #subsTable th.col-ping,
.sas-radius-page #subsTable td.col-ping {
  white-space: nowrap;
  text-align: center !important;
  width: 40px !important;
  min-width: 40px !important;
  max-width: 40px !important;
  padding: 4px 2px !important;
  box-sizing: border-box;
  overflow: hidden;
}
.sas-radius-page #subsTable .sub-ping {
  display: inline-flex;
  align-items: baseline;
  justify-content: center;
  gap: 1px;
  direction: ltr;
  box-sizing: border-box;
  min-width: 34px;
  max-width: 100%;
  font-size: 11px;
  font-weight: 800;
  line-height: 1.3;
  color: #0f766e;
  background: #ecfdf5;
  border-radius: 999px;
  padding: 1px 3px;
  font-variant-numeric: tabular-nums;
  font-feature-settings: "tnum" 1;
}
.sas-radius-page #subsTable .sub-ping small {
  font-size: 9px;
  font-weight: 700;
  opacity: .7;
}
.sas-radius-page #subsTable .sub-ping.is-mid { color: #b45309; background: #fffbeb; }
.sas-radius-page #subsTable .sub-ping.is-slow { color: #be123c; background: #fff1f2; }
.sas-radius-page #subsTable .sub-ago,
.sas-radius-page #subsTable .sub-ping-na {
  display: inline-block;
  min-width: 34px;
  max-width: 100%;
  text-align: center;
  box-sizing: border-box;
  overflow: hidden;
  text-overflow: ellipsis;
}
.sas-radius-page #subsTable .sub-ago {
  font-size: 12px;
  font-weight: 800;
  color: #64748b;
  letter-spacing: 0;
}
.sas-radius-page #subsTable th.col-fn,
.sas-radius-page #subsTable td.col-fn {
  white-space: nowrap;
  padding-left: 6px;
  padding-right: 6px;
  max-width: 12rem;
}
.sas-radius-page #subsTable th.col-ln,
.sas-radius-page #subsTable td.col-ln {
  white-space: nowrap;
  padding-left: 6px;
  padding-right: 6px;
  max-width: 8rem;
}
.sas-radius-page #subsTable th.col-fn .th-sort {
  display: inline;
  width: auto;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  vertical-align: bottom;
}
.sas-radius-page #subsTable .sas-fn-wrap {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  width: auto;
  max-width: 100%;
  vertical-align: middle;
  overflow: hidden;
}
.sas-radius-page #subsTable .sas-fn-link {
  display: inline-block;
  max-width: 25ch;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  line-height: 1.35;
  vertical-align: bottom;
}
.sas-radius-page #subsTable .sas-fn-text,
.sas-radius-page #subsTable .sas-fn-rest {
  white-space: nowrap;
}
.sas-radius-page #subsTable td.col-ln .cell-edit {
  display: inline-block;
  max-width: 12ch;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  vertical-align: bottom;
}
.sas-radius-page #subsTable.names-wide td.col-fn,
.sas-radius-page #subsTable.names-wide .sas-fn-link {
  max-width: none;
}
.sas-radius-page #subsTable.names-wide td.col-ln,
.sas-radius-page #subsTable.names-wide td.col-ln .cell-edit {
  max-width: none;
}
.sas-radius-page #subsTable .sas-fn-rest { display: none; }
html.sas-ln-off .sas-radius-page #subsTable .sas-fn-rest,
.sas-radius-page #subsTable.ln-off .sas-fn-rest { display: inline; }
.sas-radius-page #subsTable th.col-uptime,
.sas-radius-page #subsTable td.col-uptime {
  white-space: nowrap;
  text-align: center !important;
  width: 52px !important;
  min-width: 52px !important;
  max-width: 64px !important;
  padding: 4px 2px !important;
  font-size: 11px;
  font-weight: 800;
  font-variant-numeric: tabular-nums;
}
.sas-radius-page #subsTable th.col-eth,
.sas-radius-page #subsTable td.col-eth {
  white-space: nowrap;
  text-align: center !important;
  width: 52px !important;
  min-width: 52px !important;
  max-width: 64px !important;
  padding: 4px 4px !important;
  font-size: 11px;
  font-weight: 800;
  font-variant-numeric: tabular-nums;
}
.sas-radius-page #subsTable .cpe-eth-num { color: #0f172a; }
.sas-radius-page #subsTable .cpe-eth-num.is-back { color: #ea580c; }
.sas-radius-page #subsTable .cpe-eth-num.is-10 { color: #b91c1c; }
.sas-radius-page #subsTable .cpe-eth-cell {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
}
.sas-radius-page #subsTable .cpe-fix-dot {
  width: 14px;
  height: 14px;
  border: 0;
  border-radius: 50%;
  padding: 0;
  cursor: pointer;
  background: #2563eb;
  box-shadow: 0 0 0 2px rgba(37, 99, 235, .28);
  flex: 0 0 auto;
}
.sas-radius-page #subsTable .cpe-fix-dot:hover { background: #1d4ed8; }
.sas-radius-page #subsTable .cpe-fix-dot:disabled { opacity: .55; cursor: wait; }
.sas-radius-page #subsTable .sas-rent-mini {
  position: static;
  flex: 0 0 auto;
  line-height: 0;
}
.sas-radius-page #subsTable .sub-ping-na {
  font-size: 11px;
  font-weight: 800;
  color: #94a3b8;
  letter-spacing: 0.02em;
}
.sas-radius-page #subsTable .sub-ping-wait {
  display: inline-block;
  width: 12px;
  height: 12px;
  border: 2px solid #dbe4ee;
  border-top-color: #2563eb;
  border-radius: 50%;
  animation: subPingSpin .7s linear infinite;
  vertical-align: middle;
}
.sas-radius-page #subsTable .sub-act-mark {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  margin-inline-start: 8px;
  font-size: 12px;
  font-weight: 800;
  color: #0f766e;
  white-space: nowrap;
  vertical-align: middle;
}
.sas-radius-page #subsTable .sub-act-spin {
  width: 18px;
  height: 18px;
  box-sizing: border-box;
  border-radius: 50%;
  background: conic-gradient(from 20deg, #38bdf8, #22c55e 55%, #e2e8f0 56% 100%);
  -webkit-mask: radial-gradient(farthest-side, transparent 58%, #000 59%);
  mask: radial-gradient(farthest-side, transparent 58%, #000 59%);
  animation: subActSpin .85s linear infinite;
  flex: 0 0 auto;
  box-shadow: 0 0 0 3px rgba(56, 189, 248, .12);
}
.sas-radius-page #subsTable .sub-act-check {
  width: 18px;
  height: 18px;
  border-radius: 50%;
  background: #16a34a;
  color: #fff;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 12px;
  line-height: 1;
  font-weight: 900;
  flex: 0 0 auto;
}
.sas-radius-page #subsTable tr.is-act-bye td {
  background: #dcfce7 !important;
  transition: background .25s ease;
}
.sas-radius-page #subsTable tr.is-act-out {
  animation: sasActRowBye .52s ease forwards;
  pointer-events: none;
}
@keyframes sasActRowBye {
  0% { opacity: 1; transform: translateX(0) scale(1); }
  100% { opacity: 0; transform: translateX(28px) scale(.98); }
}
@keyframes subPingSpin { to { transform: rotate(360deg); } }
@keyframes subActSpin { to { transform: rotate(360deg); } }
.sas-radius-page #subsTable .sas-rent-mini .rent-badge {
  width: 24px;
  height: 24px;
  min-width: 24px;
  font-size: 10px;
  line-height: 1;
  border-radius: 7px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  margin: 0;
  flex: 0 0 auto;
  color: #0f172a;
}
.sas-radius-page #subsTable .sas-rent-mini .rent-badge .rent-glyph {
  width: 16px;
  height: 16px;
}
.sas-radius-page #subsTable th.col-rent.col-off,
.sas-radius-page #subsTable td.col-rent.col-off { display: none !important; }
.sas-radius-page #subsTable th.col-off,
.sas-radius-page #subsTable td.col-off { display: none !important; }
/* البنك طافي — اخفِ عمود PING من الجدول وقائمة الأعمدة */
body.sub-ping-off #subsTable th.col-ping,
body.sub-ping-off #subsTable td.col-ping { display: none !important; }
body.sub-ping-off #colsDropdown [data-col-row="ping"] { display: none !important; }
.sas-filter-label {
  font-size: 11px; font-weight: 800; color: #64748b;
  padding: 8px 10px 4px; letter-spacing: .02em;
}
.sas-filter-parents { max-height: 200px; overflow-y: auto; }
#filterDropdown { min-width: min(340px, calc(100vw - 16px)); max-width: calc(100vw - 16px); overflow: auto; background: #fff; }
#filterDropdown .sas-adv-actions { position: sticky; bottom: 0; background: #fff; padding-top: 8px; z-index: 2; }
.sas-adv-filter { display: flex; flex-direction: column; gap: 8px; padding: 10px; }
.sas-adv-filter label { display: flex; flex-direction: column; gap: 4px; font-size: 12px; font-weight: 800; color: #475569; }
.sas-adv-filter select,
.sas-adv-filter input[type="search"],
.sas-adv-filter input[type="text"] {
  width: 100%; min-height: 36px; border: 1px solid #d8dee8; border-radius: 8px;
  padding: 6px 8px; font: inherit; font-weight: 700; background: #fff;
}
.sas-adv-row { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.sas-adv-actions { display: flex; gap: 8px; }
.sas-radius-page #subsTable .rent-cell-empty {
  min-height: 26px;
  min-width: 22px;
  opacity: 0.35;
}
.sas-offline-banner {
  border-radius: 6px; padding: 10px 14px; font-weight: 700; margin: 0 0 12px;
  background: #fff7ed; color: #9a3412; border: 1px solid #fdba74;
}
#sasSyncOkBanner {
  position: fixed !important;
  top: 8px !important;
  bottom: auto !important;
  left: 50% !important;
  right: auto !important;
  inset-inline-start: auto !important;
  inset-inline-end: auto !important;
  z-index: 100050 !important;
  cursor: pointer;
  max-height: 140px;
  overflow: hidden;
  width: min(420px, calc(100vw - 24px)) !important;
  max-width: min(420px, calc(100vw - 24px)) !important;
  text-align: center !important;
  opacity: 1;
  transform: translateX(-50%);
  transition: opacity .7s ease, transform .7s ease;
}
#sasSyncOkBanner.is-out {
  opacity: 0 !important;
  transform: translateX(-50%) translateY(-56px) !important;
}
@media (max-width: 640px) {
  #sasSyncOkBanner {
    top: 10px !important;
    bottom: auto !important;
    left: 50% !important;
    right: auto !important;
    width: calc(100vw - 24px) !important;
    max-width: calc(100vw - 24px) !important;
    transform: translateX(-50%) !important;
  }
}
#sasSyncOkBanner.is-ok { background: #146c43; color: #fff; }
#sasSyncOkBanner.is-error { background: #9b2331; color: #fff; }
.sas-radius-page #subsTable tbody tr:nth-child(even) td { background: #fcfcfc; }
.sas-radius-page #subsTable tbody tr:hover td { background: #eef7fb; }
.sas-radius-page #subsTable tbody tr.row-status-expired td { background: #fff8dc !important; }
.sas-radius-page #subsTable tbody tr.row-status-expired:hover td { background: #fff3c4 !important; }
.sas-radius-page #subsTable tbody tr.row-status-left td { background: #fde8e8 !important; }
.sas-radius-page #subsTable tbody tr.row-status-left:hover td { background: #fbd5d5 !important; }
.sas-radius-page a.sas-link { color: #3c8dbc; text-decoration: none; font-weight: 600; }
.sas-radius-page a.sas-link:hover { text-decoration: underline; }
.sas-radius-page a.sas-ip-link {
  color: #3c8dbc !important;
  text-decoration: none;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}
.sas-radius-page a.sas-ip-link:hover { text-decoration: underline; }
.sas-radius-page .th-sort { color: inherit; text-decoration: none; }
.ops-item.is-on { background: rgba(60, 141, 188, 0.12); font-weight: 800; }
#autoRefreshDropdown .sas-refresh-live {
  color: #15803d;
  font-weight: 800;
}
#autoRefreshDropdown .sas-refresh-live.is-on,
#autoRefreshBtn.is-live {
  background: #16a34a;
  color: #fff;
}
#subsTable .debt-amt {
  display: inline !important;
  padding: 0 !important;
  margin: 0 !important;
  border: 0 !important;
  background: transparent !important;
  font-size: inherit !important;
  font-weight: 700 !important;
  text-decoration: none;
}
#subsTable .debt-amt.debt-due { color: #b86a00 !important; }
#subsTable .debt-amt.debt-zero { color: #15803d !important; }
#subsTable .debt-edit-btn { cursor: pointer; }
#subsTable .debt-edit-btn:hover { text-decoration: underline; }
#subsTable .debt-edit-btn.editing {
  border: 1px solid #94a3b8 !important;
  background: #fff !important;
  padding: 2px 6px !important;
  min-width: 4.5rem;
  border-radius: 4px;
  text-decoration: none !important;
  outline: none;
}
#subsTable .cell-edit { cursor: text; }
#subsTable .cell-edit:hover { background: rgba(37, 99, 235, 0.08); border-radius: 4px; }
#subsTable .cell-edit.editing {
  display: inline-block;
  min-width: 7rem;
  padding: 2px 6px;
  border: 1px solid #94a3b8;
  border-radius: 4px;
  background: #fff;
}
@media (max-width: 760px) {
  .sas-radius-page .sas-legend {
    flex-wrap: wrap;
    overflow: visible;
    gap: 8px 12px;
    font-size: 12px;
    margin-bottom: 8px;
    justify-content: center;
  }
  .sas-legend-states {
    display: flex;
    flex-wrap: nowrap;
    overflow-x: auto;
    gap: 10px 14px;
    width: 100%;
    -webkit-overflow-scrolling: touch;
  }
  .sas-table-headbar {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    grid-template-areas:
      "title tools"
      "ops ops"
      "search search";
    align-items: center;
    padding: 8px;
    gap: 8px;
  }
  .sas-headbar-lead {
    display: contents;
  }
  .sas-headbar-title {
    grid-area: title;
    display: flex;
    flex-direction: row;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: flex-start;
    gap: 4px 8px;
    overflow: hidden;
    min-width: 0;
    max-width: none;
  }
  .sas-headbar-name {
    display: inline;
    font-size: 15px;
    white-space: nowrap;
  }
  .sas-headbar-title .sas-found {
    display: inline;
    font-size: 11px;
    font-weight: 600;
    color: #64748b;
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
  .sas-headbar-lead .subs-ops-side,
  .sas-headbar-lead .subs-ops-anchor {
    grid-area: ops;
    flex: 1 1 auto;
    min-width: 0;
    display: flex !important;
    width: 100%;
  }
  .sas-headbar-lead .ops-top-btn {
    flex: 1 1 auto;
    width: 100%;
    min-width: 0 !important;
    display: inline-flex !important;
    align-items: center;
    justify-content: center;
    overflow: hidden !important;
    height: 42px !important;
    min-height: 42px;
    line-height: 1.2 !important;
    padding: 0 14px !important;
    font-size: 15px !important;
  }
  .sas-table-headbar .sas-search-wrap {
    grid-area: search;
    flex: 1 1 auto;
    min-width: 0;
    width: 100%;
    order: unset;
  }
  .sas-table-tools {
    grid-area: tools;
    margin-inline-start: 0;
  }
  .sas-search-wrap input {
    height: 52px;
    min-height: 52px;
    font-size: 16px;
    text-align: center;
    line-height: normal;
    padding-block: 0;
    padding-inline: 36px 32px;
  }
  .sas-radius-page .table-wrap {
    overflow-x: auto;
    overflow-y: visible;
    max-height: none;
    -webkit-overflow-scrolling: touch;
  }
  body.top-away .sas-table-card {
    max-height: none !important;
  }
  #subsPager {
    margin: 10px 8px 0 !important;
    padding: 8px 8px calc(76px + env(safe-area-inset-bottom)) !important;
    justify-content: center;
  }
  .sas-radius-page #subsTable td,
  .sas-radius-page #subsTable td a,
  .sas-radius-page #subsTable td .sub-ping {
    font-weight: 400;
    font-size: 13px;
  }
  body:has(.sas-radius-page) .container {
    margin-bottom: calc(96px + env(safe-area-inset-bottom));
  }
  body:has(.sas-radius-page) .footer { display: none; }
  .sas-radius-page #subsTable { min-width: 100%; width: 100%; table-layout: auto; }
  .sas-radius-page #subsTable th.col-fn,
  .sas-radius-page #subsTable td.col-fn { max-width: 10rem; }
  .sas-radius-page #subsTable th.col-ln,
  .sas-radius-page #subsTable td.col-ln { max-width: 7rem; }
  .sas-radius-page #subsTable th.col-ping,
  .sas-radius-page #subsTable td.col-ping {
    width: 40px !important;
    min-width: 40px !important;
    max-width: 40px !important;
  }
  .sas-radius-page #subsTable th.status-cell,
  .sas-radius-page #subsTable td.status-cell {
    width: 22px !important;
    min-width: 22px !important;
    max-width: 22px !important;
  }
  .sas-radius-page #subsTable .sas-fn-link,
  .sas-radius-page #subsTable .sas-fn-text,
  .sas-radius-page #subsTable .sas-fn-rest,
  .sas-radius-page #subsTable td.col-ln .cell-edit { white-space: nowrap; }
  .sas-radius-page #subsTable th,
  .sas-radius-page #subsTable td {
    padding: 4px 4px;
    font-size: 13px;
  }
  .sas-expire-dt,
  .sas-expire-dt .sas-exp-d,
  .sas-expire-dt .sas-exp-t {
    font-size: 13px;
  }
}
@media (max-width: 480px) {
  .sas-headbar-title { font-size: 12px; }
  .sas-table-tools .tool-ico { width: 32px; height: 32px; }
}
@media (min-width: 761px) {
  body:has(.sas-radius-page) .footer { display: none; }
  body:has(.sas-radius-page) .sidebar {
    overflow: hidden;
    scrollbar-width: none;
  }
  body:has(.sas-radius-page) .sidebar::-webkit-scrollbar {
    width: 0;
    height: 0;
    display: none;
  }
  body:has(.sas-radius-page) .main {
    min-width: 0;
    overflow: visible;
  }
  body:has(.sas-radius-page) .container {
    width: auto;
    max-width: none;
    min-width: 0;
    margin: 8px 10px 16px;
    overflow: visible;
  }
  .sas-radius-page,
  .sas-table-card,
  body.top-away:has(.sas-radius-page) .sas-table-card {
    max-height: none;
    height: auto;
    overflow: visible;
  }
  .sas-radius-page .table-wrap {
    max-height: none;
    overflow-x: auto;
    overflow-y: visible;
  }
  .sas-radius-page #subsTable thead th {
    position: static;
  }
}
.bulk-act-card, .bulk-act-people, .bulk-act-person { max-width: 100%; }
.bulk-act-person header { flex-wrap: wrap; align-items: center; }
.bulk-who { min-width: 0; flex: 1 1 140px; }
.bulk-who strong, .bulk-who span { display: block; overflow-wrap: anywhere; }
.bulk-pay { display: inline-flex; border: 1px solid #cbd5e1; border-radius: 999px; overflow: hidden; flex: 0 0 auto; }
.bulk-pay label { margin: 0; position: relative; }
.bulk-pay input { position: absolute; opacity: 0; width: 1px; height: 1px; }
.bulk-pay span { display: block; padding: 3px 10px; font-size: 12px; font-weight: 800; line-height: 1.5; color: #475569; }
.bulk-pay input:checked + span { background: #0f172a; color: #fff; }
</style>
<script>
(function () {
  try {
    if (!localStorage.getItem('sas_rent_col_restore_v1')) {
      var rawFix = localStorage.getItem('sas_table_cols_v1');
      if (rawFix) {
        var ofix = JSON.parse(rawFix);
        if (ofix && typeof ofix === 'object' && ofix.rent === false) {
          delete ofix.rent;
          localStorage.setItem('sas_table_cols_v1', JSON.stringify(ofix));
        }
      }
      localStorage.setItem('sas_rent_col_restore_v1', '1');
    }
    var o = JSON.parse(localStorage.getItem('sas_table_cols_v1') || '{}');
    if (!o || typeof o !== 'object') return;
    var parts = [];
    for (var k in o) {
      if (Object.prototype.hasOwnProperty.call(o, k) && !o[k]) {
        parts.push('#subsTable .col-' + k + '{display:none!important}');
      }
    }
    if (o.ln === false) {
      document.documentElement.classList.add('sas-ln-off');
    }
    if (!parts.length && o.ln !== false) return;
    var s = document.createElement('style');
    s.id = 'sasColsBoot';
    s.appendChild(document.createTextNode(parts.join('') + (o.ln === false ? '#subsTable.ln-off .sas-fn-rest{display:inline}' : '')));
    document.head.appendChild(s);
  } catch (e) {}
})();
</script>
<?php
$pingAccountIdNow = 0;
$pingHasReseller = false;
$pingTidUi = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
if ($pingTidUi > 1 && function_exists('tenant_sas_accounts_list')) {
    $pingAccList = tenant_sas_accounts_list($pdo, $pingTidUi);
    $pingHasReseller = !empty($pingAccList);
    if ($pingHasReseller) {
        if ($companyFilter > 0) {
            foreach ($pingAccList as $accRow) {
                if ((int) (isset($accRow['company_id']) ? $accRow['company_id'] : 0) === $companyFilter) {
                    $pingAccountIdNow = (int) $accRow['id'];
                    break;
                }
            }
        }
        if ($pingAccountIdNow <= 0) {
            foreach ($pingAccList as $accRow) {
                if (!empty($accRow['is_default'])) {
                    $pingAccountIdNow = (int) $accRow['id'];
                    break;
                }
            }
        }
        if ($pingAccountIdNow <= 0) {
            $pingAccountIdNow = (int) $pingAccList[0]['id'];
        }
    }
}
$pingModeNow = ($pingHasReseller && function_exists('sas_ping_mode_for_account'))
    ? sas_ping_mode_for_account($pdo, $pingAccountIdNow)
    : 'off';
?>
<?php if ($pingModeNow === 'off'): ?>
<script>try{document.body.classList.add('sub-ping-off');}catch(e){}</script>
<?php endif; ?>
<div class="sas-radius-page">
    <?php if ($sasOfflineSnap): ?>
        <div class="sas-offline-banner" id="sasOfflineBanner" role="status">
            <?php echo e($lang === 'en'
                ? 'No connection to SAS — showing stored offline snapshot. Sync will resume automatically when SAS is back.'
                : 'ماكو اتصال بالساس — البيانات مخزّنة أوف لاين (لقطة محلية). عند رجوع الساس تبدأ المزامنة تلقائياً.'); ?>
        </div>
    <?php else: ?>
        <div class="sas-offline-banner" id="sasOfflineBanner" role="status" hidden></div>
    <?php endif; ?>
    <div class="sas-toast" id="sasSyncOkBanner" role="status" hidden></div>
    <?php if ($pageError !== ''): ?>
        <p style="color:#dd4b39;font-weight:700"><?php echo e($pageError); ?></p>
    <?php endif; ?>
    <?php if (!$sasReady): ?>
        <?php
        $tidUi = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
        ?>
        <div class="alert alert-error" style="margin:10px 0;font-weight:700">
            <?php if ($tidUi > 1): ?>
                <?php echo e($lang === 'en'
                    ? 'To manage your subscribers, add your reseller account'
                    : 'لادارة مشتركيك قم باضافه حساب الرسلر الخاص بك'); ?>
                <a href="settings.php?tab=sas"><?php echo e($lang === 'en' ? 'from here' : 'من هنا'); ?></a>
            <?php else: ?>
                <?php echo e($lang === 'en' ? 'Enable SAS in settings first.' : 'فعّل ربط SAS من الإعدادات أولاً.'); ?>
                <a href="settings.php?tab=sas"><?php echo e($lang === 'en' ? 'SAS settings' : 'إعدادات SAS'); ?></a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="sas-legend">
        <div class="sas-legend-states">
        <span><i class="status-sq status-online"></i> <?php echo e($lang === 'en' ? 'Active + connected' : 'فعال ومتصل'); ?></span>
        <span><i class="status-sq status-active"></i> <?php echo e($lang === 'en' ? 'Active' : 'فعال غير متصل'); ?></span>
        <span><i class="status-sq status-expired"></i> <?php echo e($lang === 'en' ? 'Expired' : 'منتهي'); ?></span>
        <span><i class="status-sq status-expired-online"></i> <?php echo e($lang === 'en' ? 'Expired + connected' : 'منتهي ومتصل'); ?></span>
        <span><i class="status-sq status-left"></i> <?php echo e($lang === 'en' ? 'Disabled' : 'معطل'); ?></span>
        </div>
    </div>

    <div class="sas-table-card">
        <div class="sas-table-headbar">
            <div class="sas-headbar-lead">
            <div class="sas-headbar-title">
                <span class="sas-headbar-name"><?php echo e($lang === 'en' ? 'Subscribers' : 'المشتركين'); ?></span>
                <span class="sas-found" id="sasFoundLabel">
                    <span class="sas-found-ring" id="sasFoundRing" hidden aria-hidden="true">
                        <svg viewBox="0 0 36 36">
                            <circle class="fr-track" cx="18" cy="18" r="15" pathLength="100"></circle>
                            <circle class="fr-fill" id="sasFoundRingFill" cx="18" cy="18" r="15" pathLength="100"></circle>
                        </svg>
                    </span>
                    <span class="sas-found-txt" id="sasFoundTxt"><?php echo $lang === 'en'
                        ? ('Found ' . (int) $totalRows . ' record(s)')
                        : ('عُثر على ' . (int) $totalRows . ' قيد'); ?></span>
                </span>
            </div>
            <div class="subs-ops-side" style="display:flex;align-items:center;gap:8px">
                <div class="subs-ops-anchor" id="opsAnchor">
                    <button type="button" class="btn ops-top-btn" id="openOpsBtn" aria-haspopup="true" aria-expanded="false"><?php echo e($lang === 'en' ? 'Actions' : 'العمليات'); ?></button>
                </div>
            </div>
            </div>
            <form method="get" action="sas.php" id="subsSearchForm" class="sas-search-wrap" autocomplete="off">
                <?php if ($perPageRaw !== '15'): ?>
                    <input type="hidden" name="per_page" value="<?php echo e($perPageRaw); ?>">
                <?php endif; ?>
                <?php if ($subFilter !== ''): ?>
                    <input type="hidden" name="sub" value="<?php echo e($subFilter); ?>">
                <?php endif; ?>
                <?php if ($parentFilter !== ''): ?>
                    <input type="hidden" name="parent" value="<?php echo e($parentFilter); ?>">
                <?php endif; ?>
                <span class="sas-search-ico" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="15" height="15"><path fill="currentColor" d="M15.5 14h-.79l-.28-.27A6.47 6.47 0 0 0 16 9.5 6.5 6.5 0 1 0 9.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/></svg>
                </span>
                <input id="filterInput" name="q" value="<?php echo e($q); ?>" placeholder="<?php echo e($lang === 'en' ? 'Search username, name, or number…' : 'اسم الدخول أو الاسم أو الرقم'); ?>" autocomplete="off">
                <?php if ($q !== ''): ?>
                    <a class="sas-search-clear" href="<?php echo e(sas_filter_href($subFilter, $parentFilter, '', $perPageRaw)); ?>" title="<?php echo e($lang === 'en' ? 'Clear' : 'مسح'); ?>">×</a>
                <?php endif; ?>
            </form>
            <div class="sas-table-tools">
                <?php if (!empty($canExportExcel)):
                    $exQs = array('export' => 'excel');
                    if ($q !== '') {
                        $exQs['q'] = $q;
                    }
                    if ($subFilter !== '') {
                        $exQs['sub'] = $subFilter;
                    }
                    if ($parentFilter !== '') {
                        $exQs['parent'] = $parentFilter;
                    }
                    if ($sortKey !== '' && $sortKey !== 'name') {
                        $exQs['sort'] = $sortKey;
                    }
                    if ($sortDir === 'desc') {
                        $exQs['dir'] = 'desc';
                    }
                    $exportExcelHref = 'sas.php?' . http_build_query($exQs);
                    ?>
                <a class="tool-ico" id="exportExcelBtn" href="<?php echo e($exportExcelHref); ?>" title="<?php echo e($lang === 'en' ? 'Export Excel' : 'تصدير إكسل'); ?>">
                    <svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true"><path fill="currentColor" d="M5 3h9l5 5v13a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1zm8 1.5V9h4.5L13 4.5zM8 12h2.2l.9 2.4L12.1 12H14l-1.7 4L14 20h-2.1l-1-2.5-.9 2.5H8l1.7-4L8 12z"/></svg>
                </a>
                <?php endif; ?>
                <button type="button" class="tool-ico" id="colsToggleBtn" title="<?php echo e($lang === 'en' ? 'Columns' : 'الأعمدة'); ?>">
                    <svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true"><path fill="currentColor" d="M4 5h4v14H4zm6 0h4v14h-4zm6 0h4v14h-4z"/></svg>
                </button>
                <button type="button" class="tool-ico" id="autoRefreshBtn" title="<?php echo e($lang === 'en' ? 'Auto refresh' : 'تحديث تلقائي'); ?>">
                    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path fill="currentColor" d="M6 6h2.4v12H6zm3.6 0H12v12H9.6zM14 12a5 5 0 1 1 1.5 3.5L14 14.2V12zm2 0a3 3 0 1 0 2.1 1.2L16.8 12H16z"/></svg>
                </button>
                <button type="button" class="tool-ico" id="filterToggleBtn" title="<?php echo e($lang === 'en' ? 'Filter' : 'فلترة'); ?>">
                    <svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true"><path fill="currentColor" d="M3 5h18l-7 8v5l-4 2v-7z"/></svg>
                </button>
                <button type="button" class="tool-ico<?php echo ($pingModeNow !== 'off') ? ' is-on' : ''; ?>" id="pingModeBtn" title="<?php echo e($pingModeNow === 'sas' ? ($lang === 'en' ? 'Ping via SAS' : 'البنك من خلال الساس') : ($pingModeNow === 'portal' ? ($lang === 'en' ? 'Ping via portal' : 'البنك من خلال البوابة') : ($lang === 'en' ? 'Ping off' : 'البنك طافي'))); ?>">
                    <svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true"><path fill="currentColor" d="M12 14.2a2.2 2.2 0 1 0 0-4.4 2.2 2.2 0 0 0 0 4.4zM7.1 16.9a6.9 6.9 0 0 1 0-9.8l1.4 1.4a4.9 4.9 0 0 0 0 7l-1.4 1.4zm9.8 0-1.4-1.4a4.9 4.9 0 0 0 0-7l1.4-1.4a6.9 6.9 0 0 1 0 9.8z"/></svg>
                </button>
                <button type="button" class="tool-ico" id="refreshTableBtn" title="<?php echo e($lang === 'en' ? 'Refresh from SAS' : 'تحديث من الساس'); ?>">
                    <svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true"><path fill="currentColor" d="M12 6V3L8 7l4 4V8a4 4 0 1 1-4 4H6a6 6 0 1 0 6-6z"/></svg>
                </button>
            </div>
        </div>
        <div class="sas-refresh-hint" id="sasRefreshHint"></div>
        <?php
        $missingN = 0;
        try {
            $missTid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
            $missScope = function_exists('sas_agent_scope_sql') ? sas_agent_scope_sql('c', false) : '';
            $missingN = (int) $pdo->query(
                'SELECT COUNT(*) FROM sas_users_cache c WHERE c.tenant_id = ' . (int) $missTid
                . ' AND c.sas_missing = 1' . $missScope
            )->fetchColumn();
        } catch (Exception $eMiss) {
            $missingN = 0;
        }
        if ($missingN > 0):
            $missExcel = 'sas.php?export=excel&missing=1';
        ?>
        <div class="sas-missing-bar">
            <b><?php echo (int) $missingN; ?></b>
            <a class="btn ghost sm" href="<?php echo e($missExcel); ?>">Excel</a>
            <form method="post" action="sas.php">
                <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="action" value="sas_missing_drop">
                <button class="btn danger sm" type="submit"><?php echo e($lang === 'en' ? 'Delete' : 'مسح'); ?></button>
            </form>
        </div>
        <style>
        .sas-missing-bar { display:flex; align-items:center; gap:8px; margin:8px 0; }
        .sas-missing-bar form { margin:0; }
        .sas-missing-bar b { font-size:16px; }
        </style>
        <?php endif; ?>

    <div class="table-wrap">
        <table id="subsTable" class="data-table">
            <thead>
            <tr>
                <th class="sub-check-cell"><label class="th-check-only"><input type="checkbox" id="subCheckAll"></label></th>
                <th class="col-num">#</th>
                <th class="status-cell col-status" title="<?php echo e($lang === 'en' ? 'Status' : 'الحالة'); ?>"><span class="status-col-ico" aria-hidden="true"><svg viewBox="0 0 16 16" focusable="false"><circle cx="8" cy="8" r="6.2" fill="none" stroke="currentColor" stroke-width="1.4"/><circle cx="8" cy="8" r="3.4" fill="none" stroke="currentColor" stroke-width="1.3"/><circle cx="8" cy="8" r="1.35" fill="currentColor"/></svg></span><span class="sr-only"><?php echo e($lang === 'en' ? 'Status' : 'الحالة'); ?></span></th>
                <th class="col-ping" title="<?php echo e($lang === 'en' ? 'Ping while online, last connection while offline' : 'البنك للمتصل، وآخر اتصال للفاصل'); ?>">ms</th>
                <th class="col-uptime" title="<?php echo e($lang === 'en' ? 'Uptime since connect' : 'مدة الاتصال'); ?>"><?php echo sas_sort_link('uptime', $lang === 'en' ? 'Up' : 'ابتايم', $sortKey, $sortDir, $q, $perPageRaw, $subFilter); ?></th>
                <th class="col-eth" title="<?php echo e($lang === 'en' ? 'Ethernet speed' : 'سرعة الإيثرنت'); ?>"><?php echo sas_sort_link('eth', 'Eth', $sortKey, $sortDir, $q, $perPageRaw, $subFilter); ?></th>
                <th class="col-user"><?php echo sas_sort_link('username', $lang === 'en' ? 'Username' : 'اسم الدخول', $sortKey, $sortDir, $q, $perPageRaw, $subFilter); ?></th>
                <th class="col-ip"><?php echo sas_sort_link('ip', 'IP Address', $sortKey, $sortDir, $q, $perPageRaw, $subFilter); ?></th>
                <th class="col-mac" title="<?php echo e($lang === 'en' ? 'MAC while online, last MAC while offline' : 'الماك للمتصل، وآخر ماك للفاصل'); ?>">MAC</th>
                <th class="col-fn"><?php echo sas_sort_link('firstname', $lang === 'en' ? 'First Name' : 'الاسم الأول', $sortKey, $sortDir, $q, $perPageRaw, $subFilter); ?></th>
                <th class="col-ln"><?php echo sas_sort_link('lastname', $lang === 'en' ? 'Last Name' : 'الاسم الأخير', $sortKey, $sortDir, $q, $perPageRaw, $subFilter); ?></th>
                <th class="col-phone"><?php echo e($lang === 'en' ? 'Phone' : 'الهاتف'); ?></th>
                <th class="col-exp"><?php echo sas_sort_link('expire', $lang === 'en' ? 'Expiration' : 'تاريخ الانتهاء', $sortKey, $sortDir, $q, $perPageRaw, $subFilter); ?></th>
                <th class="col-parent"><?php echo sas_sort_link('parent', $lang === 'en' ? 'Parent' : 'تابع الى', $sortKey, $sortDir, $q, $perPageRaw, $subFilter); ?></th>
                <th class="col-pkg"><?php echo sas_sort_link('package', $lang === 'en' ? 'Profile' : 'الباقة', $sortKey, $sortDir, $q, $perPageRaw, $subFilter); ?></th>
                <th class="col-rent"><?php echo sas_sort_link('rent', $lang === 'en' ? 'Rental' : 'الإيجار', $sortKey, $sortDir, $q, $perPageRaw, $subFilter); ?></th>
                <th class="col-debt"><?php echo sas_sort_link('debt', $lang === 'en' ? 'Debts' : 'الديون', $sortKey, $sortDir, $q, $perPageRaw, $subFilter); ?></th>
                <th class="col-traf" title="<?php echo e($lang === 'en' ? 'Daily traffic' : 'الاستهلاك اليومي'); ?>"><?php echo sas_sort_link('traf', $lang === 'en' ? 'Daily' : 'الاستهلاك', $sortKey, $sortDir, $q, $perPageRaw, $subFilter); ?></th>
                <th class="col-grace" title="<?php echo e($lang === 'en' ? 'Grace days' : 'أيام السماح'); ?>"><?php echo e($lang === 'en' ? 'Grace' : 'السماح'); ?></th>
                <th class="col-days" title="<?php echo e($lang === 'en' ? 'Remaining days' : 'الأيام المتبقية'); ?>"><?php echo sas_sort_link('days', $lang === 'en' ? 'Days left' : 'المتبقي', $sortKey, $sortDir, $q, $perPageRaw, $subFilter); ?></th>
                <th class="col-msg" title="<?php echo e($lang === 'en' ? 'Last notice' : 'آخر إشعار'); ?>"><?php echo e($lang === 'en' ? 'Notice' : 'الاشعار'); ?></th>
            </tr>
            </thead>
            <tbody id="subsTableBody">
            <?php
            $n = $offset + 1;
            if (!$rows) {
                $tidUi2 = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
                if (!$sasReady && $tidUi2 > 1) {
                    $emptyMsg = ($lang === 'en')
                        ? 'To manage your subscribers, add your reseller account from here.'
                        : 'لادارة مشتركيك قم باضافه حساب الرسلر الخاص بك من هنا.';
                } elseif ($sasReady && $cacheCount <= 0) {
                    $emptyMsg = ($lang === 'en') ? 'Loading users from SAS…' : 'جاري جلب المشتركين من الساس…';
                } else {
                    $emptyMsg = ($lang === 'en') ? 'No SAS users in cache yet' : 'ماكو مشتركين من الساس بعد';
                }
                echo '<tr><td colspan="21">' . e($emptyMsg) . '</td></tr>';
            }
            if (function_exists('phones_known_register_from_rows')) {
                phones_known_register_from_rows($rows, $pdo);
            }
            foreach ($rows as $row) {
                echo sas_render_table_row($row, $n++, $config, $lang);
            }
            ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalRows > 0): ?>
        <div class="actions" id="subsPager" style="margin-top:14px">
            <?php
            $keepQs = array();
            if ($q !== '') {
                $keepQs[] = 'q=' . urlencode($q);
            }
            if ($subFilter !== '') {
                $keepQs[] = 'sub=' . urlencode($subFilter);
            }
            if ($parentFilter !== '') {
                $keepQs[] = 'parent=' . urlencode($parentFilter);
            }
            if (!$withSubs) {
                $keepQs[] = 'subs=0';
            }
            if ($profFilter !== '') {
                $keepQs[] = 'prof=' . urlencode($profFilter);
            }
            if ($connFilter !== '') {
                $keepQs[] = 'conn=' . urlencode($connFilter);
            }
            if ($rentFilter !== '') {
                $keepQs[] = 'rent=' . urlencode($rentFilter);
            }
            if ($companyFilter > 0) {
                $keepQs[] = 'company=' . (int) $companyFilter;
            }
            $keepStr = count($keepQs) ? '&' . implode('&', $keepQs) : '';
            $baseQs = $keepQs;
            if ($perPageRaw !== '15') {
                $baseQs[] = 'per_page=' . urlencode($perPageRaw);
            }
            $baseStr = count($baseQs) ? '&' . implode('&', $baseQs) : '';
            $extraQs = $keepStr;
            $window = 3;
            if ($totalPages <= $window) {
                $winStart = 1;
                $winEnd = $totalPages;
            } else {
                $winStart = $page - 1;
                if ($winStart < 1) {
                    $winStart = 1;
                }
                $winEnd = $winStart + $window - 1;
                if ($winEnd > $totalPages) {
                    $winEnd = $totalPages;
                    $winStart = $winEnd - $window + 1;
                }
            }
            $prevPage = $page - 1;
            if ($prevPage < 1) {
                $prevPage = 1;
            }
            $nextPage = $page + 1;
            if ($nextPage > $totalPages) {
                $nextPage = $totalPages;
            }
            ?>
            <div class="subs-pager-sizes">
            <?php foreach (array(5, 15, 50, 100) as $perChoice): ?>
                <a class="pager-n<?php echo (!$showAll && (int) $perPageRaw === $perChoice) ? ' is-on' : ''; ?>" href="?per_page=<?php echo (int) $perChoice . $extraQs; ?>"><?php echo (int) $perChoice; ?></a>
            <?php endforeach; ?>
            <?php if (!$showAll): ?>
                <a class="pager-n" href="?per_page=all<?php echo $extraQs; ?>"><?php echo e(t('show_all')); ?></a>
            <?php else: ?>
                <a class="pager-n is-on" href="?per_page=15<?php echo $extraQs; ?>">15</a>
            <?php endif; ?>
            </div>
            <?php if ($totalPages > 1): ?>
            <div class="subs-pager-pages">
            <?php if ($page > 1): ?>
                <a class="pager-n pager-arrow" href="?page=1<?php echo $baseStr; ?>" aria-label="first">&laquo;</a>
                <a class="pager-n pager-arrow" href="?page=<?php echo $prevPage . $baseStr; ?>" aria-label="prev">&lsaquo;</a>
            <?php else: ?>
                <span class="pager-n pager-arrow is-off" aria-hidden="true">&laquo;</span>
                <span class="pager-n pager-arrow is-off" aria-hidden="true">&lsaquo;</span>
            <?php endif; ?>
            <?php for ($p = $winStart; $p <= $winEnd; $p++): ?>
                <a class="pager-n<?php echo $p === $page ? ' is-on' : ''; ?>" href="?page=<?php echo $p . $baseStr; ?>"><?php echo $p; ?></a>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?>
                <a class="pager-n pager-arrow" href="?page=<?php echo $nextPage . $baseStr; ?>" aria-label="next">&rsaquo;</a>
                <a class="pager-n pager-arrow" href="?page=<?php echo (int) $totalPages . $baseStr; ?>" aria-label="last">&raquo;</a>
            <?php else: ?>
                <span class="pager-n pager-arrow is-off" aria-hidden="true">&rsaquo;</span>
                <span class="pager-n pager-arrow is-off" aria-hidden="true">&raquo;</span>
            <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    </div>
</div>

<div class="ops-dropdown hidden" id="opsDropdown" role="menu">
    <a class="ops-item" href="sas_user.php?new=1" id="opsAddLink"><?php echo e($lang === 'en' ? 'Add subscriber' : 'إضافة مشترك جديد'); ?></a>
    <div class="ops-sep" id="opsSep" hidden></div>
    <div class="ops-item" id="opsItemHint" style="cursor:default;color:#64748b"><?php echo e($lang === 'en' ? 'Select a subscriber first' : 'حدد مشتركاً من الجدول أولاً'); ?></div>
    <button type="button" class="ops-item" data-ops="open" id="opsItemOpen" hidden><?php echo e($lang === 'en' ? 'Edit' : 'تعديل'); ?></button>
    <button type="button" class="ops-item" data-ops="profile" id="opsItemProfile" hidden><?php echo e($lang === 'en' ? 'Change package' : 'تغيير الباقة'); ?></button>
    <button type="button" class="ops-item" data-ops="pay" id="opsItemPay" hidden><?php echo e(t('pay_debts')); ?></button>
    <button type="button" class="ops-item" data-ops="activate" id="opsItemActivate" hidden><?php echo e(t('activate')); ?></button>
    <button type="button" class="ops-item" data-ops="give_test" id="opsItemGiveTest" hidden data-profile-id="0"><?php echo e(t('give_test')); ?></button>
    <div id="opsExtendMore"></div>
    <button type="button" class="ops-item" data-ops="disable" id="opsItemDisable" hidden><?php echo e($lang === 'en' ? 'Disable' : 'تعطيل'); ?></button>
    <button type="button" class="ops-item" data-ops="enable" id="opsItemEnable" hidden><?php echo e($lang === 'en' ? 'Enable' : 'تشغيل'); ?></button>
    <button type="button" class="ops-item" data-ops="disconnect" id="opsItemDisconnect" hidden><?php echo e($lang === 'en' ? 'Disconnect' : 'قطع الاتصال'); ?></button>
    <button type="button" class="ops-item" data-ops="retry" id="opsItemRetry" hidden><?php echo e(t('retry_send')); ?></button>
    <button type="button" class="ops-item" data-ops="remind_debt" id="opsItemRemind" hidden><?php echo e($lang === 'en' ? 'Send debt notice' : 'إرسال رسالة بالدين'); ?></button>
    <button type="button" class="ops-item" data-ops="remind_days" id="opsItemDays" hidden><?php echo e($lang === 'en' ? 'Send days left' : 'إرسال رسالة بالأيام المتبقية'); ?></button>
    <button type="button" class="ops-item" data-ops="add_debt" id="opsItemAddDebt" hidden><?php echo e($lang === 'en' ? 'Add debt' : 'إضافة دين'); ?></button>
    <button type="button" class="ops-item" data-ops="transfer_co" id="opsItemTransferCo" hidden><?php echo e($lang === 'en' ? 'Transfer to another company' : 'نقل إلى شركة أخرى'); ?></button>
    <button type="button" class="ops-item" data-ops="bulk_activate" id="opsItemBulkActivate" hidden><?php echo e(t('bulk_activate')); ?></button>
    <button type="button" class="ops-item" data-ops="bulk_disconnect" id="opsItemBulkDisconnect" hidden><?php echo e($lang === 'en' ? 'Disconnect selected' : 'قطع اتصال المحددين'); ?></button>
</div>
<div class="ops-dropdown cols-dropdown hidden" id="colsDropdown">
    <div class="sas-filter-label"><?php echo e($lang === 'en' ? 'Show / reorder columns' : 'إظهار وترتيب الأعمدة'); ?></div>
    <div class="cols-check ops-item" data-col-row="num">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="num" checked> #</label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="status">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="status" checked> <?php echo e($lang === 'en' ? 'Status' : 'الحالة'); ?></label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="ping">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="ping" checked> PING</label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="uptime">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="uptime" checked><?php echo e($lang === 'en' ? 'Uptime' : 'ابتايم'); ?></label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="eth">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="eth" checked>Eth</label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="user">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="user" checked> <?php echo e($lang === 'en' ? 'Username' : 'اسم الدخول'); ?></label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="ip">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="ip" checked> IP Address</label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="mac">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="mac" checked> MAC</label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="fn">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="fn" checked> <?php echo e($lang === 'en' ? 'First Name' : 'الاسم الأول'); ?></label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="ln">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="ln" checked> <?php echo e($lang === 'en' ? 'Last Name' : 'الاسم الأخير'); ?></label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="phone">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="phone" checked> <?php echo e($lang === 'en' ? 'Phone' : 'الهاتف'); ?></label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="exp">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="exp" checked> <?php echo e($lang === 'en' ? 'Expiration' : 'الانتهاء'); ?></label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="parent">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="parent" checked> <?php echo e($lang === 'en' ? 'Parent' : 'تابع الى'); ?></label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="pkg">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="pkg" checked> <?php echo e($lang === 'en' ? 'Profile' : 'البروفايل'); ?></label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="rent">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="rent" checked> <?php echo e($lang === 'en' ? 'Rental' : 'الإيجار'); ?></label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="debt">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="debt" checked> <?php echo e($lang === 'en' ? 'Debts' : 'الديون'); ?></label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="traf">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="traf" checked> <?php echo e($lang === 'en' ? 'Daily Traffic' : 'الترافيك اليومي'); ?></label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="grace">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="grace" checked> <?php echo e($lang === 'en' ? 'Grace days' : 'أيام السماح'); ?></label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="days">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="days" checked> <?php echo e($lang === 'en' ? 'Remaining Days' : 'الأيام المتبقية'); ?></label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
    <div class="cols-check ops-item" data-col-row="msg">
        <span class="cols-handle" draggable="true" title="<?php echo e($lang === 'en' ? 'Drag to reorder' : 'اسحب للترتيب'); ?>">⋮⋮</span>
        <label><input type="checkbox" data-col="msg" checked> <?php echo e($lang === 'en' ? 'Notice' : 'الاشعار'); ?></label>
        <button type="button" class="cols-shift" data-dir="-1" aria-label="up">▲</button>
        <button type="button" class="cols-shift" data-dir="1" aria-label="down">▼</button>
    </div>
</div>
<div class="ops-dropdown hidden" id="filterDropdown">
    <form method="get" action="sas.php" class="sas-adv-filter" id="sasAdvFilter">
        <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?php echo e($q); ?>"><?php endif; ?>
        <?php if ($perPageRaw !== '15'): ?><input type="hidden" name="per_page" value="<?php echo e($perPageRaw); ?>"><?php endif; ?>
        <label><?php echo e($lang === 'en' ? 'Status' : 'الحالة'); ?>
            <select name="sub">
                <option value=""><?php echo e($lang === 'en' ? 'Any' : 'الكل'); ?></option>
                <option value="active"<?php echo $subFilter === 'active' ? ' selected' : ''; ?>><?php echo e($lang === 'en' ? 'Active' : 'فعال'); ?></option>
                <option value="offline"<?php echo $subFilter === 'offline' ? ' selected' : ''; ?>><?php echo e($lang === 'en' ? 'Active offline' : 'فعال وغير متصل'); ?></option>
                <option value="expired"<?php echo $subFilter === 'expired' ? ' selected' : ''; ?>><?php echo e($lang === 'en' ? 'Expired' : 'منتهي'); ?></option>
                <option value="disabled"<?php echo $subFilter === 'disabled' ? ' selected' : ''; ?>><?php echo e($lang === 'en' ? 'Disabled' : 'معطل'); ?></option>
                <option value="soon"<?php echo $subFilter === 'soon' ? ' selected' : ''; ?>><?php echo e($lang === 'en' ? 'Expiring soon' : 'قرب ينتهي'); ?></option>
                <option value="today"<?php echo $subFilter === 'today' ? ' selected' : ''; ?>><?php echo e($lang === 'en' ? 'Ends today' : 'ينتهي اليوم'); ?></option>
                <option value="debt"<?php echo $subFilter === 'debt' ? ' selected' : ''; ?>><?php echo e($lang === 'en' ? 'Has debt' : 'عليهم دين'); ?></option>
            </select>
        </label>
        <label><?php echo e($lang === 'en' ? 'Connection' : 'الاتصال'); ?>
            <select name="conn">
                <option value=""><?php echo e($lang === 'en' ? 'Any' : 'الكل'); ?></option>
                <option value="online"<?php echo $connFilter === 'online' ? ' selected' : ''; ?>><?php echo e($lang === 'en' ? 'Online' : 'متصل'); ?></option>
                <option value="offline"<?php echo $connFilter === 'offline' ? ' selected' : ''; ?>><?php echo e($lang === 'en' ? 'Offline' : 'غير متصل'); ?></option>
            </select>
        </label>
        <label><?php echo e($lang === 'en' ? 'Profile' : 'الباقة'); ?>
            <select name="prof">
                <option value=""><?php echo e($lang === 'en' ? 'Any' : 'الكل'); ?></option>
                <?php foreach ($profileNames as $prName): ?>
                    <option value="<?php echo e((string) $prName); ?>"<?php echo $profFilter === (string) $prName ? ' selected' : ''; ?>><?php echo e((string) $prName); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label><?php echo e($lang === 'en' ? 'Parent' : 'تابع إلى'); ?>
            <select name="parent">
                <option value=""><?php echo e($lang === 'en' ? 'Any' : 'الكل'); ?></option>
                <?php foreach ($parentNames as $pn): ?>
                    <option value="<?php echo e((string) $pn); ?>"<?php echo strtolower($parentFilter) === strtolower((string) $pn) ? ' selected' : ''; ?>><?php echo e((string) $pn); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label><?php echo e($lang === 'en' ? 'Rental' : 'الإيجار'); ?>
            <select name="rent">
                <option value=""><?php echo e($lang === 'en' ? 'Any' : 'الكل'); ?></option>
                <option value="1"<?php echo $rentFilter === '1' ? ' selected' : ''; ?>><?php echo e($lang === 'en' ? 'Has rental' : 'عندهم إيجار'); ?></option>
                <option value="0"<?php echo $rentFilter === '0' ? ' selected' : ''; ?>><?php echo e($lang === 'en' ? 'No rental' : 'بدون إيجار'); ?></option>
            </select>
        </label>
        <?php if (count($companyFilterOptions) >= 1): ?>
        <label><?php echo e($lang === 'en' ? 'Company' : 'الشركة'); ?>
            <select name="company">
                <option value=""><?php echo e($lang === 'en' ? 'All' : 'الكل'); ?></option>
                <?php foreach ($companyFilterOptions as $coOpt): ?>
                    <option value="<?php echo (int) $coOpt['id']; ?>"<?php echo $companyFilter === (int) $coOpt['id'] ? ' selected' : ''; ?>>
                        <?php echo e($coOpt['name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php endif; ?>
        <div class="sas-adv-row">
            <span><?php echo e($lang === 'en' ? 'Include agency subscribers' : 'تابعين الوكالات'); ?></span>
            <input type="hidden" name="subs" value="0">
            <input type="checkbox" name="subs" value="1" <?php echo $withSubs ? 'checked' : ''; ?>>
        </div>
        <div class="sas-adv-actions">
            <button class="btn" type="submit"><?php echo e($lang === 'en' ? 'Apply' : 'تطبيق'); ?></button>
            <a class="btn ghost" href="sas.php"><?php echo e($lang === 'en' ? 'Clear' : 'مسح'); ?></a>
        </div>
    </form>
</div>
<div class="ops-dropdown hidden" id="pingModeDropdown">
    <div id="subPingMode" data-mode="<?php echo e($pingModeNow); ?>" data-account-id="<?php echo (int) $pingAccountIdNow; ?>"<?php echo !$pingHasReseller ? ' data-locked="1"' : ''; ?>>
        <?php if (!$pingHasReseller): ?>
        <div class="ops-item" style="opacity:.65;pointer-events:none"><?php echo e($lang === 'en' ? 'Add a reseller first' : 'أضف رسلر أولاً'); ?></div>
        <?php endif; ?>
        <button type="button" class="ops-item<?php echo $pingModeNow === 'portal' ? ' is-on' : ''; ?>" data-ping-mode="portal"<?php echo !$pingHasReseller ? ' disabled' : ''; ?>><?php echo e($lang === 'en' ? 'Ping via portal' : 'البنك من خلال البوابة'); ?></button>
        <button type="button" class="ops-item<?php echo $pingModeNow === 'off' ? ' is-on' : ''; ?>" data-ping-mode="off"<?php echo !$pingHasReseller ? ' disabled' : ''; ?>><?php echo e($lang === 'en' ? 'Off' : 'طافي'); ?></button>
        <button type="button" class="ops-item<?php echo $pingModeNow === 'sas' ? ' is-on' : ''; ?>" data-ping-mode="sas"<?php echo !$pingHasReseller ? ' disabled' : ''; ?>><?php echo e($lang === 'en' ? 'Ping via SAS' : 'البنك من خلال الساس'); ?></button>
    </div>
</div>
<div class="ops-dropdown hidden" id="autoRefreshDropdown">
    <button type="button" class="ops-item sas-refresh-live" data-refresh="2">Live</button>
    <button type="button" class="ops-item" data-refresh="0"><?php echo e($lang === 'en' ? 'Off' : 'إيقاف'); ?></button>
    <button type="button" class="ops-item" data-refresh="30"><?php echo e($lang === 'en' ? 'Every 30s' : 'كل 30 ثانية'); ?></button>
    <button type="button" class="ops-item" data-refresh="60"><?php echo e($lang === 'en' ? 'Every 1 min' : 'كل دقيقة'); ?></button>
    <button type="button" class="ops-item" data-refresh="180"><?php echo e($lang === 'en' ? 'Every 3 min' : 'كل 3 دقائق'); ?></button>
    <button type="button" class="ops-item" data-refresh="300"><?php echo e($lang === 'en' ? 'Every 5 min' : 'كل 5 دقائق'); ?></button>
</div>

<div class="modal-backdrop hidden" id="opsBulkModal">
    <div class="modal-card ops-modal-card bulk-act-card">
        <div class="ops-modal-head">
            <h3><?php echo e(t('bulk_activate')); ?></h3>
            <button type="button" class="btn ghost sm" id="opsBulkModalClose">×</button>
        </div>
        <div class="bulk-act-people" id="opsBulkPeople"></div>
        <div class="bulk-act-grand" id="opsBulkGrand"></div>
        <div class="ops-section">
            <div class="pay-mode-label" id="opsPayModeLabel"><?php echo e(t('pay_mode')); ?></div>
            <div class="pay-mode-row" id="opsPayModeRow">
                <label class="pay-mode-option">
                    <input type="radio" name="pay_mode" value="cash" form="opsBulkActivateForm" checked>
                    <span class="pay-mode-card cash"><strong><?php echo e(t('pay_cash')); ?></strong></span>
                </label>
                <label class="pay-mode-option">
                    <input type="radio" name="pay_mode" value="credit" form="opsBulkActivateForm">
                    <span class="pay-mode-card credit"><strong><?php echo e(t('pay_credit')); ?></strong></span>
                </label>
            </div>
            <form method="post" id="opsBulkActivateForm" class="ops-activate-form" data-no-wait="1">
                <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="action" value="bulk_activate">
                <label class="toggle" style="margin:12px 0">
                    <input type="checkbox" name="send_whatsapp" value="1" checked>
                    <span class="toggle-ui"></span>
                    <span class="toggle-text"><?php echo e(t('send_message')); ?></span>
                </label>
                <label class="toggle" style="margin:0 0 12px">
                    <input type="checkbox" name="send_old_debts" value="1" checked>
                    <span class="toggle-ui"></span>
                    <span class="toggle-text"><?php echo e($lang === 'en' ? 'Include each person\'s old debts in the message' : 'أرفق ديون كل شخص برسالته'); ?></span>
                </label>
                <button class="btn" type="submit" style="width:100%"><?php echo e(t('bulk_activate')); ?></button>
            </form>
        </div>
    </div>
</div>

<form method="post" id="opsRemindOneForm" class="hidden" hidden>
    <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="action" value="remind_debt">
    <input type="hidden" name="id" value="">
</form>
<form method="post" id="opsBulkRemindForm" class="hidden" hidden>
    <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="action" value="bulk_remind_debt">
</form>
<form method="post" id="opsDaysForm" class="hidden" hidden>
    <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="action" value="remind_days">
    <input type="hidden" name="id" value="">
</form>
<form method="post" id="opsRetryForm" class="hidden" hidden data-no-wait="1">
    <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="action" value="retry_message">
    <input type="hidden" name="id" value="">
    <input type="hidden" name="log_id" value="">
</form>
<form method="post" id="opsGiveTestForm" class="hidden" hidden>
    <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="action" value="give_test">
    <input type="hidden" name="id" value="">
</form>

<div class="modal-backdrop hidden" id="sasActModal">
    <div class="modal-card ops-modal-card sas-act-card">
        <div class="ops-modal-head">
            <div>
                <div class="sas-act-who" id="sasActWho">
                    <img class="sas-act-logo" id="sasActLogo" alt="" hidden>
                    <div>
                    <div class="sas-act-name" id="sasActName"></div>
                    <div class="sas-act-user">
                        <span id="sasActUser"></span>
                        <button type="button" class="sas-act-copy" id="sasActCopy" title="<?php echo e($lang === 'en' ? 'Copy username' : 'نسخ اسم الدخول'); ?>">⧉</button>
                    </div>
                    </div>
                </div>
            </div>
            <div class="sas-act-head-actions">
                <button type="button" class="sas-act-ico is-refresh" id="sasActRefresh" title="<?php echo e($lang === 'en' ? 'Refresh cards' : 'تحديث الكروت'); ?>" aria-label="<?php echo e($lang === 'en' ? 'Refresh cards' : 'تحديث الكروت'); ?>"><span class="ico-old" aria-hidden="true">↻</span><span class="ico-ftth" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 0 1-15.5 6.2L3 16"/><path d="M3 21v-5h5"/><path d="M3 12a9 9 0 0 1 15.5-6.2L21 8"/><path d="M21 3v5h-5"/></svg></span></button>
                <button type="button" class="sas-act-ico is-close" id="sasActClose" title="<?php echo e($lang === 'en' ? 'Close' : 'إغلاق'); ?>" aria-label="<?php echo e($lang === 'en' ? 'Close' : 'إغلاق'); ?>"><span class="ico-old" aria-hidden="true">×</span><span class="ico-ftth" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></span></button>
            </div>
        </div>
        <div class="sas-act-body">
        <label class="sas-act-field"><?php echo e($lang === 'en' ? 'Package' : 'نوع الاشتراك'); ?>
            <select id="sasActProfile"></select>
        </label>
        <label class="sas-act-field" id="sasActPriceBox" hidden>
            <?php echo e($lang === 'en' ? 'Price' : 'السعر'); ?>
            <input type="number" id="sasActPrice" min="0" step="1" inputmode="numeric" value="">
        </label>
        <div class="sas-seg" role="radiogroup" aria-label="<?php echo e($lang === 'en' ? 'Activation source' : 'مصدر التفعيل'); ?>">
            <label class="sas-seg-opt">
                <input type="radio" name="sas_act_mode" value="card" checked>
                <span><?php echo e($lang === 'en' ? 'By card' : 'تفعيل بالبطاقة'); ?></span>
            </label>
            <label class="sas-seg-opt">
                <input type="radio" name="sas_act_mode" value="credit">
                <span><?php echo e($lang === 'en' ? 'By balance' : 'تفعيل بالرصيد'); ?></span>
            </label>
            <label class="sas-seg-opt">
                <input type="radio" name="sas_act_mode" value="reward">
                <span><?php echo e($lang === 'en' ? 'By reward points' : 'تفعيل بالنقاط التشجيعية'); ?><span class="sas-act-pts" id="sasActPtsHint"></span></span>
            </label>
        </div>
        <div id="sasActCardBox">
            <button type="button" id="sasActCardSwap" hidden aria-pressed="false" title="<?php echo e($lang === 'en' ? 'Switch card entry' : 'تبديل طريقة البطاقة'); ?>">
                <span class="emo" aria-hidden="true">⌨️</span>
                <span class="sas-act-swap-txt"><?php echo e($lang === 'en' ? 'Type card' : 'إدخال بطاقة'); ?></span>
            </button>
            <select id="sasActCardSelect"></select>
            <div id="sasActCardManual" hidden>
                <label class="sas-act-pin-lab" for="sasActCardPin"><?php echo e($lang === 'en' ? 'Enter card number' : 'ادخل رقم البطاقة'); ?></label>
                <div class="sas-act-pin-wrap">
                    <input type="text" id="sasActCardPin" inputmode="numeric" autocomplete="off" spellcheck="false" maxlength="24" placeholder="<?php echo e($lang === 'en' ? 'Card PIN' : 'رقم البطاقة'); ?>">
                    <span class="sas-act-pin-status" id="sasActPinStatus" aria-hidden="true"></span>
                </div>
            </div>
            <div class="sas-sync-note" id="sasActCardHint"><span class="sas-act-hint-txt"><?php echo e($lang === 'en' ? 'Unused cards' : 'الكروت الشاغرة'); ?></span></div>
        </div>
        <div id="sasActCreditBox" class="hidden">
            <input type="hidden" id="sasActUnits" value="1">
            <div class="sas-act-bal-box" id="sasActBalBox">
                <div class="sas-act-bal-row">
                    <span><?php echo e($lang === 'en' ? 'Available balance' : 'الرصيد المتوفر'); ?></span>
                    <strong id="sasActBalAvail">—</strong>
                </div>
                <div class="sas-act-bal-row">
                    <span><?php echo e($lang === 'en' ? 'Required for activation' : 'الرصيد المطلوب للتفعيل'); ?></span>
                    <strong id="sasActBalNeed">—</strong>
                </div>
            </div>
        </div>
        <div id="sasActRewardBox" class="hidden">
            <div class="sas-act-bal-box is-reward" id="sasActRewardBalBox">
                <div class="sas-act-bal-row">
                    <span><?php echo e($lang === 'en' ? 'Available points' : 'النقاط المتوفرة'); ?></span>
                    <strong id="sasActPtsAvail">—</strong>
                </div>
                <div class="sas-act-bal-row">
                    <span><?php echo e($lang === 'en' ? 'Points required' : 'النقاط المطلوبة'); ?></span>
                    <strong id="sasActPtsNeed">—</strong>
                </div>
            </div>
        </div>
        <div class="pay-mode-box">
            <div class="pay-mode-label"><?php echo e(t('pay_mode')); ?></div>
            <div class="pay-mode-row">
                <label class="pay-mode-option">
                    <input type="radio" name="sas_pay_mode" value="cash" checked>
                    <span class="pay-mode-card cash">
                        <strong><?php echo e(t('pay_cash')); ?></strong>
                        <small><?php echo e(t('pay_cash_hint')); ?></small>
                    </span>
                </label>
                <label class="pay-mode-option">
                    <input type="radio" name="sas_pay_mode" value="credit">
                    <span class="pay-mode-card credit">
                        <strong><?php echo e(t('pay_credit')); ?></strong>
                        <small><?php echo e(t('pay_credit_hint')); ?></small>
                    </span>
                </label>
            </div>
        </div>
        <div class="sas-act-below">
            <div class="sas-act-opts">
                <label class="toggle sas-act-opt sas-act-print">
                    <input type="checkbox" id="sasActPrint" value="1" checked>
                    <span class="toggle-ui"></span>
                    <span class="toggle-text"><?php echo e($lang === 'en' ? 'Print invoice' : 'طباعة الفاتورة'); ?></span>
                </label>
                <label class="toggle sas-act-opt">
                    <input type="checkbox" id="sasActSendWa" value="1" checked>
                    <span class="toggle-ui"></span>
                    <span class="toggle-text"><?php echo e(t('send_wa_notice')); ?></span>
                </label>
                <label class="toggle sas-act-opt" id="sasActOldDebtsBox" style="display:none">
                    <input type="checkbox" id="sasActOldDebts" value="1" checked>
                    <span class="toggle-ui"></span>
                    <span class="toggle-text"><?php echo e(t('include_old_debts')); ?></span>
                </label>
            </div>
            <div class="sas-act-debts is-empty" id="sasActDebtsBox">
                <div class="sas-act-ledger" aria-label="<?php echo e($lang === 'en' ? 'Activation summary' : 'ملخص التفعيل'); ?>">
                    <div class="sas-act-metric is-old" id="sasActOldMetric">
                        <span class="m-lab"><?php echo e(t('old_debts')); ?></span>
                        <strong class="m-val" id="sasActOldSum">—</strong>
                    </div>
                    <div class="sas-act-metric is-act" id="sasActNewRow">
                        <span class="m-lab" id="sasActNewLab"><?php echo e(t('this_activation')); ?></span>
                        <strong class="m-val" id="sasActNewAmt">—</strong>
                    </div>
                    <div class="sas-act-metric is-total" id="sasActGrandRow">
                        <span class="m-lab" id="sasActGrandLab"><?php echo e(t('after_activate')); ?></span>
                        <strong class="m-val" id="sasActGrandAmt">—</strong>
                    </div>
                </div>
                <div class="sas-act-debt-detail" id="sasActDebtDetail">
                    <p class="d-empty" id="sasActNoDebt"><?php echo e(t('no_old_debts')); ?></p>
                    <ul id="sasActDebtList"></ul>
                </div>
            </div>
        </div>
        <p class="sas-modal-err" id="sasActErr"></p>
        </div>
        <div class="sas-act-foot" style="display:flex;flex-direction:column;align-items:stretch;width:100%;margin:0;padding:10px 0 12px;box-sizing:border-box;border-top:0;background:transparent">
            <button type="button" class="btn sas-act-main-btn is-emo" id="sasActSubmit"><?php echo e($lang === 'en' ? 'Activate' : 'تفعيل'); ?></button>
        </div>
        <div class="sas-act-cards-load" id="sasActCardsLoad" hidden aria-hidden="true">
            <div class="sas-act-cards-spin"></div>
            <div class="sas-act-cards-txt"><?php echo e($lang === 'en' ? 'Updating cards…' : 'جاري تحديث الكروت'); ?></div>
        </div>
        <div class="sas-act-lock hidden" id="sasActLock" aria-hidden="true">
            <div class="sas-act-lock-spin"></div>
            <div class="sas-act-lock-txt"><?php echo e($lang === 'en' ? 'Activating…' : 'جاري التفعيل...'); ?></div>
        </div>
    </div>
</div>
<script>
(function () {
  try {
    var raw = window.location.search || '';
    if (raw.indexOf('act=') < 0) return;
    var sp = {};
    raw.replace(/^\?/, '').split('&').forEach(function (part) {
      if (!part) return;
      var i = part.indexOf('=');
      var k = decodeURIComponent((i < 0 ? part : part.slice(0, i)).replace(/\+/g, ' '));
      var v = i < 0 ? '' : decodeURIComponent(part.slice(i + 1).replace(/\+/g, ' '));
      sp[k] = v;
    });
    var act = sp.act || '';
    var want = (act === '1') ? (sp.q || '') : act;
    want = String(want || '').replace(/^\s+|\s+$/g, '');
    if (!want) return;
    var m = document.getElementById('sasActModal');
    if (!m) return;
    if (m.parentNode !== document.body) document.body.appendChild(m);
    m.classList.remove('hidden');
    var nameEl = document.getElementById('sasActName');
    var userEl = document.getElementById('sasActUser');
    if (nameEl) nameEl.textContent = sp.fn || sp.nm || want;
    if (userEl) userEl.textContent = want;
    window.__sasActFromIdentity = want;
    window.__sasActBoot = {
      id: want,
      username: want,
      sasId: sp.sid || '0',
      profileId: sp.pid || '0',
      profileName: sp.pn || '',
      provider: sp.prov || 'sas',
      companyId: sp.co || '0',
      enabled: true,
      firstname: sp.fn || sp.nm || '',
      name: sp.nm || sp.fn || want
    };
  } catch (eBoot) {}
})();
</script>
<div class="sas-act-confirm-layer hidden" id="sasActFab" aria-hidden="true" hidden>
    <button type="button" class="sas-act-fab-confirm" id="sasActFabConfirm"><?php echo e($lang === 'en' ? 'Confirm' : 'تأكيد'); ?></button>
</div>
<div class="modal-backdrop hidden" id="sasProfModal">
    <div class="modal-card ops-modal-card">
        <div class="ops-modal-head">
            <h3><?php echo e($lang === 'en' ? 'Change package' : 'تغيير نوع الاشتراك'); ?></h3>
            <button type="button" class="btn ghost sm" id="sasProfClose">×</button>
        </div>
        <p class="sas-sync-note" id="sasProfWho"></p>
        <p class="sas-sync-note" id="sasProfCurrent" style="font-weight:700;color:#333"></p>
        <label><?php echo e($lang === 'en' ? 'New package' : 'الاشتراك الجديد'); ?>
            <select id="sasProfSelect" style="width:100%;margin-top:4px"></select>
        </label>
        <p class="sas-modal-err" id="sasProfErr"></p>
        <div style="display:flex;gap:8px;margin-top:12px">
            <button type="button" class="btn" id="sasProfSubmit" style="flex:1"><?php echo e($lang === 'en' ? 'Save' : 'حفظ'); ?></button>
            <button type="button" class="btn ghost" id="sasProfCancel" style="flex:1"><?php echo e($lang === 'en' ? 'Cancel' : 'إلغاء'); ?></button>
        </div>
    </div>
</div>

<div class="modal-backdrop hidden" id="sasDebtAddModal">
    <div class="modal-card ops-modal-card">
        <div class="ops-modal-head">
            <h3><?php echo e($lang === 'en' ? 'Add debt' : 'إضافة دين'); ?></h3>
            <button type="button" class="btn ghost sm" id="sasDebtAddClose">×</button>
        </div>
        <p class="sas-sync-note" id="sasDebtAddWho"></p>
        <label><?php echo e($lang === 'en' ? 'Debt type' : 'نوع الدين'); ?>
            <select id="sasDebtKind" style="width:100%;margin-top:4px">
                <option value="month"><?php echo e(t('debt_type_month')); ?></option>
                <option value="item"><?php echo e(t('debt_type_item')); ?></option>
                <option value="month_rent"><?php echo e(t('debt_type_month_rent')); ?></option>
            </select>
        </label>
        <label id="sasDebtMonthWrap" style="display:block;margin-top:8px"><?php echo e($lang === 'en' ? 'Month (YYYY-MM)' : 'الشهر (YYYY-MM)'); ?>
            <input id="sasDebtMonth" value="<?php echo e(date('Y-m')); ?>" style="width:100%;margin-top:4px">
        </label>
        <label style="display:block;margin-top:8px"><?php echo e($lang === 'en' ? 'Amount' : 'المبلغ'); ?>
            <input type="number" id="sasDebtAmount" min="1" step="1" style="width:100%;margin-top:4px">
        </label>
        <label style="display:block;margin-top:8px"><?php echo e(t('debt_notes')); ?>
            <input id="sasDebtNotes" placeholder="<?php echo e($lang === 'en' ? 'e.g. router on credit' : 'مثال: راوتر بالدين'); ?>" style="width:100%;margin-top:4px">
        </label>
        <label class="toggle" style="margin-top:12px;display:inline-flex;align-items:center;gap:8px">
            <input type="checkbox" id="sasDebtSendWa" value="1" checked>
            <span class="toggle-ui"></span>
            <span class="toggle-text"><?php echo e($lang === 'en' ? 'Notify subscriber (WhatsApp)' : 'إشعار المشترك بهذا الدين (واتساب)'); ?></span>
        </label>
        <p class="sas-modal-err" id="sasDebtAddErr"></p>
        <div style="display:flex;gap:8px;margin-top:12px">
            <button type="button" class="btn" id="sasDebtAddSubmit" style="flex:1"><?php echo e($lang === 'en' ? 'Save debt' : 'حفظ الدين'); ?></button>
            <button type="button" class="btn ghost" id="sasDebtAddCancel" style="flex:1"><?php echo e($lang === 'en' ? 'Cancel' : 'إلغاء'); ?></button>
        </div>
    </div>
</div>

<div class="modal-backdrop hidden" id="sasDebtDelModal">
    <div class="modal-card ops-modal-card">
        <div class="ops-modal-head">
            <h3><?php echo e($lang === 'en' ? 'Delete debt' : 'حذف دين'); ?></h3>
            <button type="button" class="btn ghost sm" id="sasDebtDelClose">×</button>
        </div>
        <p class="sas-sync-note" id="sasDebtDelWho"></p>
        <p class="sas-sync-note" id="sasDebtDelHint"><?php echo e($lang === 'en' ? 'Deleting removes the debt from totals; the action is kept in the activity log.' : 'الحذف يشيل الدين من مجموع الحسابات، والحركة تنحفظ بالسجل.'); ?></p>
        <div id="sasDebtDelList" style="max-height:280px;overflow:auto;margin-top:8px"></div>
        <p class="sas-modal-err" id="sasDebtDelErr"></p>
        <div style="display:flex;gap:8px;margin-top:12px">
            <button type="button" class="btn ghost" id="sasDebtDelCancel" style="flex:1"><?php echo e($lang === 'en' ? 'Close' : 'إغلاق'); ?></button>
        </div>
    </div>
</div>

<div class="modal-backdrop hidden" id="sasTransferModal">
    <div class="modal-card ops-modal-card">
        <div class="ops-modal-head">
            <h3><?php echo e($lang === 'en' ? 'Transfer to another company' : 'نقل إلى شركة أخرى'); ?></h3>
            <button type="button" class="btn ghost sm" id="sasTransferClose">×</button>
        </div>
        <p class="sas-sync-note" id="sasTransferWho"></p>
        <label><?php echo e($lang === 'en' ? 'Target company' : 'الشركة الهدف'); ?>
            <select id="sasTransferTarget" style="width:100%;margin-top:4px"></select>
        </label>
        <p class="sas-modal-err" id="sasTransferErr"></p>
        <div style="display:flex;gap:8px;margin-top:12px">
            <button type="button" class="btn sas-act-fab-confirm" id="sasTransferSubmit" style="flex:1;height:52px;border-radius:14px"><?php echo e($lang === 'en' ? 'Transfer' : 'نقل'); ?></button>
            <button type="button" class="btn ghost" id="sasTransferCancel" style="flex:1"><?php echo e($lang === 'en' ? 'Cancel' : 'إلغاء'); ?></button>
        </div>
    </div>
</div>
<div class="modal-backdrop hidden" id="sasAskModal" role="dialog" aria-modal="true" style="z-index:100070">
    <div class="modal-card">
        <h3 id="sasAskTitle"></h3>
        <p class="meta" id="sasAskText" style="margin:0 0 14px"></p>
        <div style="display:flex;gap:8px">
            <button type="button" class="btn ghost" id="sasAskNo" style="flex:1"><?php echo e($lang === 'en' ? 'Cancel' : 'إلغاء'); ?></button>
            <button type="button" class="btn" id="sasAskYes" style="flex:1;background:#0f172a;color:#fff;border:0"><?php echo e($lang === 'en' ? 'Disconnect' : 'فصل'); ?></button>
        </div>
    </div>
</div>

<div class="modal-backdrop hidden" id="sasRentConfirmModal" role="dialog" aria-modal="true" style="z-index:12000">
    <div class="modal-card ops-modal-card">
        <h3 id="sasRentConfirmTitle"><?php echo e($lang === 'en' ? 'Rental' : 'الإيجار'); ?></h3>
        <p class="meta" id="sasRentConfirmText" style="margin:0 0 14px"></p>
        <div style="display:flex;flex-wrap:wrap;gap:8px">
            <button type="button" class="btn" id="sasRentConfirmYes"><?php echo e($lang === 'en' ? 'Yes, apply' : 'نعم، نفّذ'); ?></button>
            <button type="button" class="btn secondary" id="sasRentConfirmNo"><?php echo e($lang === 'en' ? 'Save without amount' : 'حفظ بدون مبلغ'); ?></button>
            <button type="button" class="btn ghost" id="sasRentConfirmCancel"><?php echo e($lang === 'en' ? 'Cancel' : 'إلغاء'); ?></button>
        </div>
    </div>
</div>

<script>
(function () {
  var filter = document.getElementById('filterInput');
  var searchForm = document.getElementById('subsSearchForm');
  var tbody = document.getElementById('subsTableBody');
  var pager = document.getElementById('subsPager');
  var liveTimer = null;
  var liveSearchSeq = 0;
  var liveSearchAbort = null;
  var liveSearchBusy = false;
  var originalHtml = tbody ? tbody.innerHTML : '';
  var foundLabel = document.getElementById('sasFoundLabel');
  var foundTxt = document.getElementById('sasFoundTxt');
  var foundRing = document.getElementById('sasFoundRing');
  var foundRingFill = document.getElementById('sasFoundRingFill');
  var foundLabelBase = foundTxt ? foundTxt.textContent : (foundLabel ? foundLabel.textContent : '');
  var foundLabelTpl = <?php echo json_encode($lang === 'en' ? 'Found {n} record(s)' : 'عُثر على {n} قيد'); ?>;
  var searchingLabel = <?php echo json_encode($lang === 'en' ? 'Searching…' : 'جاري البحث…'); ?>;
  var noMatchLabel = <?php echo json_encode($lang === 'en' ? 'No matches' : 'ماكو نتيجة'); ?>;
  var syncUiOn = false;
  var actBill = { old_sum: 0, old_lines: [], charge: 0, currency: <?php echo json_encode(isset($config['currency']) ? $config['currency'] : 'د.ع'); ?> };
  var checkAll = document.getElementById('subCheckAll');
  var opsBtn = document.getElementById('openOpsBtn');
  var opsDrop = document.getElementById('opsDropdown');
  var bulkCount = document.getElementById('bulkSelectedCount');
  var bulkModal = document.getElementById('opsBulkModal');
  var countLabel = <?php echo json_encode($lang === 'en' ? 'selected' : 'محدد'); ?>;
  var totalCount = <?php echo (int) $totalRows; ?>;
  var canEditDebts = <?php echo json_encode(function_exists('user_can_edit_debts') && user_can_edit_debts()); ?>;
  syncBulk();
  var confirmTest = <?php echo json_encode(t('confirm_give_test')); ?>;
  var maintBlockActivate = <?php echo !empty($maintBlockActivate) ? 'true' : 'false'; ?>;
  var maintBlockGiveTest = <?php echo !empty($maintBlockGiveTest) ? 'true' : 'false'; ?>;
  var stale = <?php echo json_encode($syncMode === 'stale'); ?>;
  var sasReadyJs = <?php echo json_encode(!empty($sasReady)); ?>;
  var refreshSec = <?php echo (int) $savedRefreshSec; ?>;
  try {
    var rs = localStorage.getItem('sas_refresh_sec_v1');
    if (rs !== null) {
      var rn = parseInt(rs, 10);
      if (!isNaN(rn) && rn >= 0) refreshSec = rn;
    }
  } catch (e) {}
  var refreshTimer = null;
  var liveBusy = false;
  var COLS_KEY = 'sas_table_cols_v1';
  var ORDER_KEY = 'sas_table_col_order_v1';
  var DEFAULT_COL_ORDER = ['num','status','ping','uptime','eth','user','ip','mac','fn','ln','phone','exp','parent','pkg','rent','debt','traf','grace','days','msg'];
  function loadLocalCols() {
    try {
      var raw = localStorage.getItem(COLS_KEY);
      if (!raw) return {};
      var o = JSON.parse(raw);
      return (o && typeof o === 'object' && !Array.isArray(o)) ? o : {};
    } catch (e) { return {}; }
  }
  function saveLocalCols() {
    try { localStorage.setItem(COLS_KEY, JSON.stringify(savedCols || {})); } catch (e) {}
  }
  function mergeColOrder(saved) {
    var seen = {};
    var out = [];
    if (saved && saved.length) {
      saved.forEach(function (k) {
        if (DEFAULT_COL_ORDER.indexOf(k) !== -1 && !seen[k]) {
          seen[k] = 1;
          out.push(k);
        }
      });
    }
    DEFAULT_COL_ORDER.forEach(function (k, idx) {
      if (seen[k]) return;
      var at = out.length;
      var p;
      for (p = idx - 1; p >= 0; p--) {
        var prev = out.indexOf(DEFAULT_COL_ORDER[p]);
        if (prev !== -1) { at = prev + 1; break; }
      }
      out.splice(at, 0, k);
      seen[k] = 1;
    });
    return out;
  }
  function loadColOrder() {
    try {
      var a = JSON.parse(localStorage.getItem(ORDER_KEY) || '[]');
      return mergeColOrder(Array.isArray(a) ? a : []);
    } catch (e) { return DEFAULT_COL_ORDER.slice(); }
  }
  function saveColOrder() {
    try { localStorage.setItem(ORDER_KEY, JSON.stringify(colOrder || [])); } catch (e) {}
  }
  var savedCols = loadLocalCols();
  var colOrder = loadColOrder();
  var liveQs = <?php echo json_encode(array(
      'q' => $q,
      'sub' => $subFilter,
      'parent' => $parentFilter,
      'prof' => $profFilter,
      'conn' => $connFilter,
      'rent' => $rentFilter,
      'company' => $companyFilter > 0 ? (string) $companyFilter : '',
      'sort' => $sortKey,
      'dir' => $sortDir,
      'page' => (string) $page,
      'per_page' => $perPageRaw,
  )); ?>;
  var csrf = <?php echo json_encode(csrf_token()); ?>;
  if (tbody) {
    tbody.addEventListener('click', function (e) {
      var btn = e.target && e.target.closest ? e.target.closest('.cpe-fix-dot') : null;
      if (!btn) return;
      e.preventDefault();
      e.stopPropagation();
      var user = btn.getAttribute('data-cpe-fix') || '';
      if (!user || btn.disabled) return;
      var keep = btn.getAttribute('data-cpe-10') === '1';
      btn.disabled = true;
      var fd = new FormData();
      fd.set('csrf', csrf);
      fd.set('action', 'fix_gap');
      fd.set('ajax', '1');
      fd.set('username', user);
      fetch('cpe_watch.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (j && j.ok) {
            if (!keep && btn.parentNode) btn.parentNode.removeChild(btn);
            else btn.disabled = false;
            if (window.showCornerToast) {
              window.showCornerToast(<?php echo json_encode($lang === 'en' ? 'Reboot sent' : 'تم إرسال الريبوت'); ?>, 'success');
            }
          } else {
            btn.disabled = false;
            if (window.showCornerToast) {
              window.showCornerToast(<?php echo json_encode($lang === 'en' ? 'Reboot failed' : 'فشل الريبوت'); ?>, 'error');
            }
          }
        })
        .catch(function () {
          btn.disabled = false;
          if (window.showCornerToast) {
            window.showCornerToast(<?php echo json_encode($lang === 'en' ? 'Request failed' : 'فشل الطلب'); ?>, 'error');
          }
        });
    });
  }
  var rentalDevices = <?php
    $rentUiOn = !function_exists('rental_system_is_on') || rental_system_is_on();
    echo json_encode(($rentUiOn && function_exists('rental_devices_list')) ? rental_devices_list() : array());
  ?>;
  var rentNoneLabel = <?php echo json_encode($lang === 'en' ? 'No rental' : 'بدون إيجار'); ?>;
  var rentFeeTxt = <?php echo json_encode(function_exists('rental_fee_amount') && function_exists('money_format_iqd')
    ? money_format_iqd(rental_fee_amount(), isset($config['currency']) ? $config['currency'] : 'د.ع')
    : ''); ?>;
  var actUser = null;
  var profilesCache = null;
  var companyBrand = <?php
    $brandMap = array();
    if (isset($pdo) && function_exists('platform_companies_list')) {
        foreach (platform_companies_list($pdo, false) as $brandCo) {
            $bid = isset($brandCo['id']) ? (int) $brandCo['id'] : 0;
            if ($bid <= 0) {
                continue;
            }
            $brandMap[(string) $bid] = array(
                'name' => isset($brandCo['name']) ? (string) $brandCo['name'] : '',
                'logo' => function_exists('platform_company_logo_url') ? platform_company_logo_url($brandCo) : '',
                'provider' => function_exists('platform_company_normalize_provider')
                    ? platform_company_normalize_provider(isset($brandCo['provider_type']) ? $brandCo['provider_type'] : 'sas')
                    : 'sas',
            );
        }
    }
    echo json_encode($brandMap);
  ?>;
  var cardsCacheAll = <?php
    $seedActCards = array();
    $hideWarehouseCards = function_exists('sas_viewer_uses_agent_card_stock')
        ? sas_viewer_uses_agent_card_stock()
        : (!empty($_SESSION['admin_sas_shadow']) || (function_exists('is_agent_user') && is_agent_user()));
    if ($hideWarehouseCards) {
        // بذرة من كاش كروت الوكيل فقط — الجلب الحي يصير بـ ajax=cards
        $seedMe = function_exists('current_admin') ? current_admin() : null;
        $seedAid = $seedMe ? (int) $seedMe['id'] : 0;
        if ($seedAid > 0 && function_exists('sas_agent_pins_session_keys')) {
            list($seedK, $seedAtK) = sas_agent_pins_session_keys($seedAid);
            if (!empty($_SESSION[$seedK]) && is_array($_SESSION[$seedK])) {
                $seedActCards = $_SESSION[$seedK];
            }
        }
    } elseif (function_exists('sas_unused_pins_from_inventory_cache')) {
        $tmpSeed = sas_unused_pins_from_inventory_cache();
        if (is_array($tmpSeed)) {
            $seedActCards = $tmpSeed;
        }
    }
    if (!$hideWarehouseCards && !$seedActCards && !empty($_SESSION['sas_unused_ui_v6']) && is_array($_SESSION['sas_unused_ui_v6'])) {
        $seedActCards = $_SESSION['sas_unused_ui_v6'];
    }
    echo json_encode($seedActCards);
  ?>;
  var actWaDefaultOn = <?php echo (function_exists('whatsapp_notifications_enabled') && isset($pdo) && whatsapp_notifications_enabled($pdo)) ? 'true' : 'false'; ?>;
  var actTenantFtth = <?php
    $actFtth = function_exists('tenant_is_ftth') && tenant_is_ftth($pdo, $config);
    if (!$actFtth && isset($pdo) && function_exists('tenant_sas_accounts_list') && function_exists('current_tenant_id')) {
        $actTid = (int) current_tenant_id();
        if ($actTid > 0) {
            foreach (tenant_sas_accounts_list($pdo, $actTid) as $actAcc) {
                $actBlob = strtolower(trim(
                    (isset($actAcc['label']) ? (string) $actAcc['label'] : '')
                    . ' '
                    . (isset($actAcc['sas_host']) ? (string) $actAcc['sas_host'] : '')
                ));
                $actCid = !empty($actAcc['company_id']) ? (int) $actAcc['company_id'] : 0;
                if (strpos($actBlob, 'ftth') !== false) {
                    $actFtth = true;
                    break;
                }
                if ($actCid > 0 && isset($pdo)) {
                    try {
                        $actCo = $pdo->prepare('SELECT name, sas_host FROM platform_companies WHERE id = :id LIMIT 1');
                        $actCo->execute(array(':id' => $actCid));
                        $actCoRow = $actCo->fetch(PDO::FETCH_ASSOC);
                        if ($actCoRow) {
                            $actCoBlob = strtolower(trim((string) $actCoRow['name'] . ' ' . (string) $actCoRow['sas_host']));
                            if (strpos($actCoBlob, 'ftth') !== false) {
                                $actFtth = true;
                                break;
                            }
                        }
                    } catch (Exception $eActFtth) {
                    }
                }
            }
        }
    }
    echo $actFtth ? 'true' : 'false';
  ?>;
  var ftthCompanyIds = <?php
    $ftthIds = array();
    try {
        if (isset($pdo)) {
            $ftthRows = $pdo->query('SELECT id, name, sas_host FROM platform_companies')->fetchAll();
            if (is_array($ftthRows)) {
                foreach ($ftthRows as $fr) {
                    $blob = strtolower((isset($fr['name']) ? $fr['name'] : '') . ' ' . (isset($fr['sas_host']) ? $fr['sas_host'] : ''));
                    if (strpos($blob, 'ftth') !== false) {
                        $ftthIds[] = (int) $fr['id'];
                    }
                }
            }
        }
    } catch (Exception $eFtth) {
    }
    echo json_encode($ftthIds);
  ?>;
  var cardsPrefetch = null;
  var rewardPtsDisp = <?php
    $rpShow = '';
    if (isset($_SESSION['sas_rp_val']) && $_SESSION['sas_rp_val'] !== null) {
        $rpShow = ((float) $_SESSION['sas_rp_val'] == (int) $_SESSION['sas_rp_val'])
            ? number_format((int) $_SESSION['sas_rp_val'])
            : number_format((float) $_SESSION['sas_rp_val'], 2);
    }
    echo json_encode($rpShow);
  ?>;
  var transferTargets = <?php echo json_encode($transferCompanyTargets); ?>;
  var canTransferCo = Array.isArray(transferTargets) && transferTargets.length > 1;

  function paintRewardPts(val) {
    var el = document.getElementById('sasActPtsHint');
    if (!el) return;
    if (val === null || val === undefined || val === '') {
      el.textContent = rewardPtsDisp ? (' (' + rewardPtsDisp + ')') : '';
      return;
    }
    rewardPtsDisp = String(val);
    el.textContent = ' (' + rewardPtsDisp + ')';
  }
  paintRewardPts(rewardPtsDisp);

  function actModalOpen() {
    var m = document.getElementById('sasActModal');
    var p = document.getElementById('sasProfModal');
    return (m && !m.classList.contains('hidden')) || (p && !p.classList.contains('hidden'));
  }
  function reloadIfIdle() {
    if (actModalOpen()) return false;
    refreshTableLive();
    return true;
  }

  function visibleChecks() {
    return tbody ? Array.prototype.slice.call(tbody.querySelectorAll('input.sub-check')) : [];
  }
  function selectedRows() {
    var out = [];
    visibleChecks().forEach(function (c) {
      if (!c.checked) return;
      var tr = c.closest('tr');
      if (!tr) return;
      out.push({
        id: tr.getAttribute('data-username') || tr.getAttribute('data-id') || '',
        sasId: tr.getAttribute('data-sas-id') || '0',
        accountId: tr.getAttribute('data-account-id') || '0',
        profileId: tr.getAttribute('data-profile-id') || '0',
        profileName: tr.getAttribute('data-profile-name') || '',
        provider: tr.getAttribute('data-provider') || 'sas',
        companyId: tr.getAttribute('data-company-id') || '0',
        enabled: tr.getAttribute('data-enabled') === '1',
        localId: tr.getAttribute('data-local-id') || '0',
        name: tr.getAttribute('data-name') || '',
        firstname: tr.getAttribute('data-firstname') || '',
        lastname: tr.getAttribute('data-lastname') || '',
        phone: tr.getAttribute('data-phone') || '',
        username: tr.getAttribute('data-username') || tr.getAttribute('data-id') || '',
        debt: tr.getAttribute('data-debt') === '1',
        hasDays: tr.getAttribute('data-has-days') === '1',
        msgFail: tr.getAttribute('data-msg-fail') === '1',
        online: tr.getAttribute('data-online') === '1',
        logId: tr.getAttribute('data-log-id') || '0',
        tr: tr
      });
    });
    return out;
  }
  function syncBulk() {
    var list = visibleChecks();
    var n = 0;
    list.forEach(function (c) { if (c.checked) n++; });
    if (bulkCount) bulkCount.textContent = n > 0 ? (n + ' ' + countLabel) : String(totalCount);
    if (checkAll && list.length) {
      checkAll.checked = n > 0 && n === list.length;
      checkAll.indeterminate = n > 0 && n < list.length;
    }
  }
  var bulkQuotes = [];
  function escBulk(s) {
    return String(s || '').replace(/[&<>"']/g, function (ch) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
    });
  }
  function bulkMoney(n) {
    var v = Math.round(Number(n) || 0);
    return String(v).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  }
  function bulkIsCredit() {
    var on = document.querySelector('#opsBulkModal input[name="pay_mode"]:checked');
    return !!(on && on.value === 'credit');
  }
  function bulkPersonCredit(q) {
    if (bulkQuotes.length > 1) return q.pay === 'credit';
    return bulkIsCredit();
  }
  function syncBulkPayChrome() {
    var multi = bulkQuotes.length > 1;
    var row = document.getElementById('opsPayModeRow');
    var lab = document.getElementById('opsPayModeLabel');
    if (row) row.style.display = multi ? 'none' : '';
    if (lab) lab.style.display = multi ? 'none' : '';
  }
  function paintBulkPeople() {
    var box = document.getElementById('opsBulkPeople');
    var grand = document.getElementById('opsBulkGrand');
    if (!box) return;
    syncBulkPayChrome();
    var multi = bulkQuotes.length > 1;
    var sumOld = 0;
    var sumNew = 0;
    var sumLeft = 0;
    var html = '';
    bulkQuotes.forEach(function (q) {
      var lines = '';
      var oldSum = Number(q.old_sum) || 0;
      var charge = Number(q.charge) || 0;
      var credit = bulkPersonCredit(q);
      sumOld += oldSum;
      sumNew += charge;
      if (q.profile) {
        lines += '<div class="bulk-act-line"><span>الباقة</span><span>' + escBulk(q.profile) + '</span></div>';
      }
      if (q.lines && q.lines.length) {
        q.lines.forEach(function (ln) {
          var lab = ln.label || '';
          if (ln.notes) lab += (lab ? ' — ' : '') + ln.notes;
          lines += '<div class="bulk-act-line debt"><span>' + escBulk(lab || 'دين سابق') + '</span><span>' + bulkMoney(ln.amount) + '</span></div>';
        });
      } else if (!q.loading) {
        lines += '<div class="bulk-act-line"><span>ديون سابقة</span><span>ماكو</span></div>';
      }
      lines += '<div class="bulk-act-line"><span>هذا التفعيل</span><span>' + (q.loading ? '…' : bulkMoney(charge)) + '</span></div>';
      var after = credit ? (oldSum + charge) : oldSum;
      sumLeft += after;
      lines += '<div class="bulk-act-line total"><span>' + (credit ? 'بعد التفعيل بالآجل' : 'يبقى عليه') + '</span><span>' + (q.loading ? '…' : bulkMoney(after)) + '</span></div>';
      var payUi = '';
      if (multi) {
        var cashOn = q.pay !== 'credit';
        var pid = escBulk(q.id);
        payUi = '<div class="bulk-pay">'
          + '<label><input type="radio" name="bpay_' + pid + '" data-id="' + pid + '" value="cash"' + (cashOn ? ' checked' : '') + '><span>نقد</span></label>'
          + '<label><input type="radio" name="bpay_' + pid + '" data-id="' + pid + '" value="credit"' + (cashOn ? '' : ' checked') + '><span>آجل</span></label>'
          + '</div>';
      }
      html += '<article class="bulk-act-person"><header><div class="bulk-who"><strong>' + escBulk(q.name) + '</strong><span>' + escBulk(q.username) + '</span></div>' + payUi + '</header>' + lines + '</article>';
    });
    box.innerHTML = html;
    if (grand) {
      grand.innerHTML = '<span>المجموع</span><span>ديون ' + bulkMoney(sumOld) + ' · تفعيل ' + bulkMoney(sumNew) + ' · يبقى ' + bulkMoney(sumLeft) + '</span>';
    }
  }
  function openBulkActivateModal(rows) {
    if (!rows || !rows.length || !bulkModal) return;
    bulkQuotes = rows.map(function (r) {
      return {
        id: r.id,
        name: r.name || r.username || r.id,
        username: r.username || r.id,
        profile: r.profileName || '',
        profileId: r.profileId || '0',
        pay: 'cash',
        old_sum: 0,
        charge: 0,
        lines: [],
        loading: true
      };
    });
    paintBulkPeople();
    fillHiddenIds(document.getElementById('opsBulkActivateForm'));
    bulkModal.classList.remove('hidden');
    bulkQuotes.forEach(function (q, i) {
      var url = 'sas.php?ajax=quote&username=' + encodeURIComponent(q.id) + '&profile_id=' + encodeURIComponent(q.profileId || '0') + '&profile_name=' + encodeURIComponent(q.profile || '');
      fetch(url, { credentials: 'same-origin' })
        .then(function (res) { return res.json(); })
        .then(function (d) {
          if (!bulkQuotes[i]) return;
          bulkQuotes[i].loading = false;
          bulkQuotes[i].old_sum = d && d.old_sum ? d.old_sum : 0;
          bulkQuotes[i].charge = d && d.charge ? d.charge : 0;
          bulkQuotes[i].lines = (d && d.old_lines) ? d.old_lines : [];
          paintBulkPeople();
        })
        .catch(function () {
          if (!bulkQuotes[i]) return;
          bulkQuotes[i].loading = false;
          paintBulkPeople();
        });
    });
  }
  document.querySelectorAll('#opsBulkModal input[name="pay_mode"]').forEach(function (el) {
    el.addEventListener('change', paintBulkPeople);
  });
  var bulkPeopleBox = document.getElementById('opsBulkPeople');
  if (bulkPeopleBox) {
    bulkPeopleBox.addEventListener('change', function (e) {
      var inp = e.target;
      if (!inp || !inp.getAttribute) return;
      var id = inp.getAttribute('data-id');
      if (!id) return;
      var i;
      for (i = 0; i < bulkQuotes.length; i++) {
        if (String(bulkQuotes[i].id) === String(id)) {
          bulkQuotes[i].pay = inp.value === 'credit' ? 'credit' : 'cash';
        }
      }
      paintBulkPeople();
    });
  }
  var bulkActForm = document.getElementById('opsBulkActivateForm');
  if (bulkActForm) {
    bulkActForm.addEventListener('submit', function () {
      Array.prototype.slice.call(bulkActForm.querySelectorAll('input.ops-pay-dyn')).forEach(function (el) {
        if (el.parentNode) el.parentNode.removeChild(el);
      });
      if (bulkQuotes.length < 2) return;
      bulkQuotes.forEach(function (q) {
        var inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = 'pay_for[' + q.id + ']';
        inp.value = q.pay === 'credit' ? 'credit' : 'cash';
        inp.className = 'ops-pay-dyn';
        bulkActForm.appendChild(inp);
      });
    });
  }
  function fillHiddenIds(form) {
    if (!form) return;
    Array.prototype.slice.call(form.querySelectorAll('input.ops-id-dyn')).forEach(function (el) {
      el.parentNode.removeChild(el);
    });
    selectedRows().forEach(function (r) {
      var inp = document.createElement('input');
      inp.type = 'hidden';
      inp.name = 'ids[]';
      inp.value = r.id;
      inp.className = 'ops-id-dyn';
      form.appendChild(inp);
    });
  }
  function showEl(el, on) {
    if (!el) return;
    if (on) {
      el.hidden = false;
      el.removeAttribute('hidden');
      el.style.display = 'block';
    } else {
      el.hidden = true;
      el.setAttribute('hidden', 'hidden');
      el.style.display = 'none';
    }
  }
  var opsIgnoreCloseUntil = 0;
  function closeMenus() {
    document.querySelectorAll('.ops-dropdown').forEach(function (d) {
      d.classList.add('hidden');
      d.classList.remove('ops-float');
      d.style.left = '';
      d.style.top = '';
      d.style.visibility = '';
    });
    if (opsBtn) opsBtn.setAttribute('aria-expanded', 'false');
    // لا تمسح تظليل السطر هنا — كان هذا سبب اختفاء التضليل بعد كل كلك
  }
  function markSasRowCtx(tr) {
    if (!tbody) return;
    tbody.querySelectorAll('tr.sas-row-ctx').forEach(function (r) { r.classList.remove('sas-row-ctx'); });
    if (tr) tr.classList.add('sas-row-ctx');
  }
  function placeMenu(drop, anchor) {
    if (!drop || !anchor) return;
    drop.classList.remove('hidden');
    drop.style.position = 'fixed';
    drop.style.right = 'auto';
    drop.style.maxHeight = '';
    drop.style.overflowY = '';
    drop.style.visibility = 'hidden';
    drop.style.left = '0px';
    drop.style.top = '0px';
    var r = anchor.getBoundingClientRect();
    var w = drop.offsetWidth || 280;
    var h = drop.offsetHeight || 240;
    var x = r.left;
    if (x + w > window.innerWidth - 8) x = r.right - w;
    if (x < 8) x = 8;
    if (x + w > window.innerWidth - 8) x = Math.max(8, window.innerWidth - w - 8);
    var y = Math.round(r.bottom + 6);
    var room = window.innerHeight - y - 8;
    if (h > room && r.top > room + 40) {
      y = Math.max(8, Math.round(r.top - Math.min(h, r.top - 8) - 6));
      room = window.innerHeight - y - 8;
    }
    if (h > room) {
      drop.style.maxHeight = Math.max(180, Math.round(room)) + 'px';
      drop.style.overflowY = 'auto';
    }
    drop.style.left = Math.round(x) + 'px';
    drop.style.top = y + 'px';
    drop.style.visibility = 'visible';
  }
  function placeMenuAt(el, clientX, clientY, anchorBtn) {
    if (!el) return;
    if (el.parentNode !== document.body) document.body.appendChild(el);
    el.classList.add('ops-float');
    el.classList.remove('hidden');
    el.style.position = 'fixed';
    el.style.visibility = 'hidden';
    el.style.left = '0px';
    el.style.top = '0px';
    el.style.right = 'auto';
    var w = el.offsetWidth || 220;
    var h = el.offsetHeight || 260;
    var x, y;
    if (typeof clientX === 'number' && typeof clientY === 'number') {
      x = clientX;
      y = clientY;
      if (x + w > window.innerWidth - 12) x = clientX - w;
      if (x < 8) x = 8;
      if (y + h > window.innerHeight - 8) y = window.innerHeight - h - 8;
      if (y < 8) y = 8;
    } else if (anchorBtn) {
      var r = anchorBtn.getBoundingClientRect();
      x = r.left;
      y = r.bottom + 6;
      if (document.documentElement.dir === 'rtl') x = r.right - w;
      if (x < 8) x = 8;
      if (x + w > window.innerWidth - 8) x = window.innerWidth - w - 8;
      if (y + h > window.innerHeight - 8) y = Math.max(8, r.top - h - 6);
    } else {
      x = 24;
      y = 80;
    }
    el.style.left = Math.round(x) + 'px';
    el.style.top = Math.round(y) + 'px';
    el.style.visibility = 'visible';
  }
  function selectOnlyRow(tr) {
    if (!tr) return;
    visibleChecks().forEach(function (c) { c.checked = false; });
    var chk = tr.querySelector('input.sub-check');
    if (chk) chk.checked = true;
    syncBulk();
  }
  function openOpsMenu(clientX, clientY) {
    if (!opsDrop) return;
    opsIgnoreCloseUntil = Date.now() + 450;
    updateOps();
    placeMenuAt(opsDrop, clientX, clientY, opsBtn);
    if (opsBtn) opsBtn.setAttribute('aria-expanded', 'true');
  }
  var extCache = {};
  var extLoadSeq = 0;
  function clearExtendExtras() {
    var more = document.getElementById('opsExtendMore');
    if (more) more.innerHTML = '';
    var gt = document.getElementById('opsItemGiveTest');
    if (gt) {
      gt.setAttribute('data-profile-id', '0');
      gt.setAttribute('data-ext-days', '0');
      gt.textContent = <?php echo json_encode(t('give_test')); ?>;
    }
  }
  function paintExtendItems(list) {
    var gt = document.getElementById('opsItemGiveTest');
    var more = document.getElementById('opsExtendMore');
    clearExtendExtras();
    if (!list || !list.length || !gt) {
      showEl(gt, false);
      return;
    }
    var first = list[0];
    gt.setAttribute('data-profile-id', String(first.id || 0));
    gt.setAttribute('data-ext-days', String(first.days || 0));
    gt.textContent = first.label || <?php echo json_encode(t('give_test')); ?>;
    showEl(gt, true);
    if (!more || list.length < 2) return;
    for (var i = 1; i < list.length; i++) {
      var ex = list[i];
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'ops-item';
      btn.setAttribute('data-ops', 'give_test');
      btn.setAttribute('data-profile-id', String(ex.id || 0));
      btn.setAttribute('data-ext-days', String(ex.days || 0));
      btn.textContent = ex.label || ('#' + (ex.id || ''));
      more.appendChild(btn);
    }
  }
  function loadExtendOptions(one) {
    if (!one || maintBlockGiveTest) {
      clearExtendExtras();
      showEl(document.getElementById('opsItemGiveTest'), false);
      return;
    }
    if (one.provider === 'earthlink') {
      clearExtendExtras();
      showEl(document.getElementById('opsItemGiveTest'), false);
      return;
    }
    var key = String(one.username || one.id || '') + '|' + String(one.profileId || '0');
    if (extCache[key]) {
      paintExtendItems(extCache[key]);
      return;
    }
    var gt = document.getElementById('opsItemGiveTest');
    clearExtendExtras();
    if (gt) {
      gt.textContent = <?php echo json_encode($lang === 'en' ? 'Loading extensions…' : 'جاري تحميل التمديد…'); ?>;
      showEl(gt, true);
    }
    var seq = ++extLoadSeq;
    var url = 'sas.php?ajax=extensions&u=' + encodeURIComponent(one.username || one.id || '');
    fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (seq !== extLoadSeq) return;
        var list = (d && d.ok && d.extensions && d.extensions.length) ? d.extensions : [];
        extCache[key] = list;
        var cur = selectedRows();
        var still = cur.length === 1 && (cur[0].username || cur[0].id) === (one.username || one.id);
        if (!still) return;
        paintExtendItems(list);
      })
      .catch(function () {
        if (seq !== extLoadSeq) return;
        clearExtendExtras();
        showEl(document.getElementById('opsItemGiveTest'), false);
      });
  }
  function updateOps() {
    var rows = selectedRows();
    var n = rows.length;
    var one = n === 1 ? rows[0] : null;
    var anyDebt = rows.some(function (r) { return r.debt; });
    var waOn = !!actWaDefaultOn;
    showEl(document.getElementById('opsSep'), n > 0);
    showEl(document.getElementById('opsItemHint'), n === 0);
    showEl(document.getElementById('opsItemOpen'), !!one);
    showEl(document.getElementById('opsItemProfile'), !!one);
    showEl(document.getElementById('opsItemPay'), anyDebt);
    showEl(document.getElementById('opsItemActivate'), !!one && !maintBlockActivate);
    showEl(document.getElementById('opsItemEnable'), !!(one && !one.enabled));
    showEl(document.getElementById('opsItemDisable'), !!(one && one.enabled));
    showEl(document.getElementById('opsItemDisconnect'), !!(one && one.online));
    showEl(document.getElementById('opsItemBulkActivate'), n > 1 && !maintBlockActivate);
    showEl(document.getElementById('opsItemBulkDisconnect'), n > 1 && rows.some(function (r) { return r.online; }));
    showEl(document.getElementById('opsItemAddDebt'), !!(one && canEditDebts));
    showEl(document.getElementById('opsItemRemind'), !!(waOn && one && one.debt));
    showEl(document.getElementById('opsItemDays'), !!(waOn && one && one.hasDays));
    showEl(document.getElementById('opsItemRetry'), !!(one && one.msgFail));
    showEl(document.getElementById('opsItemTransferCo'), !!(one && canTransferCo));
    if (one && !maintBlockGiveTest) loadExtendOptions(one);
    else {
      clearExtendExtras();
      showEl(document.getElementById('opsItemGiveTest'), false);
    }
  }
  var askRun = null;
  function closeAsk() {
    var m = document.getElementById('sasAskModal');
    if (m) {
      m.classList.add('hidden');
      m.classList.remove('is-emotion');
    }
    askRun = null;
  }
  var askYesDefault = <?php echo json_encode($lang === 'en' ? 'Disconnect' : 'فصل'); ?>;
  function openAsk(title, text, onYes, yesLabel, emotion) {
    var m = document.getElementById('sasAskModal');
    var h = document.getElementById('sasAskTitle');
    var p = document.getElementById('sasAskText');
    var yes = document.getElementById('sasAskYes');
    if (!m || !h || !p) {
      if (onYes) onYes();
      return;
    }
    if (m.parentNode !== document.body) document.body.appendChild(m);
    h.textContent = title || '';
    p.textContent = text || '';
    if (yes) yes.textContent = yesLabel || askYesDefault;
    m.classList.remove('is-emotion');
    if (emotion) {
      void m.offsetWidth;
      m.classList.add('is-emotion');
      if (yes) {
        yes.classList.remove('is-emo');
        void yes.offsetWidth;
        yes.classList.add('is-emo');
      }
    }
    askRun = onYes || null;
    m.classList.remove('hidden');
  }
  function runDisconnect(one) {
    if (!one) return;
    postSas('sas_disconnect', { id: one.id }).then(function (d) {
      if (d && d.ok) {
        rememberActFlash((d && d.message) || <?php echo json_encode($lang === 'en' ? 'Disconnected' : 'تم قطع الاتصال'); ?>, 'ok');
        if (one.tr) {
          one.tr.setAttribute('data-online', '0');
          var ipCell = one.tr.querySelector('.col-ip');
          if (ipCell) ipCell.textContent = '-';
          var macCell = one.tr.querySelector('.col-mac');
          if (macCell) macCell.title = <?php echo json_encode($lang === 'en' ? 'Last MAC' : 'آخر ماك'); ?>;
        }
        showAppToast((d && d.message) || <?php echo json_encode($lang === 'en' ? 'Disconnected' : 'تم قطع الاتصال'); ?>, 'ok');
        chaseOnline();
      } else {
        showAppToast((d && d.message) || <?php echo json_encode($lang === 'en' ? 'Failed' : 'فشل'); ?>, 'error');
      }
    }).catch(function () {
      showAppToast(<?php echo json_encode($lang === 'en' ? 'Network error' : 'فشل الاتصال'); ?>, 'error');
    });
  }
  function runBulkDisconnect(onlineRows) {
    if (!onlineRows || !onlineRows.length) return;
    var body = new FormData();
    body.append('csrf', csrf);
    body.append('action', 'bulk_disconnect');
    onlineRows.forEach(function (r) { body.append('ids[]', r.id); });
    fetch('sas.php', { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        rememberActFlash((d && d.message) || '', d && d.ok ? 'ok' : 'error');
        window.location.reload();
      })
      .catch(function () {
        showAppToast(<?php echo json_encode($lang === 'en' ? 'Network error' : 'فشل الاتصال'); ?>, 'error');
      });
  }
  (function bindAsk() {
    var yes = document.getElementById('sasAskYes');
    var no = document.getElementById('sasAskNo');
    var m = document.getElementById('sasAskModal');
    if (yes) yes.addEventListener('click', function () {
      var fn = askRun;
      closeAsk();
      if (fn) fn();
    });
    if (no) no.addEventListener('click', closeAsk);
    if (m) m.addEventListener('click', function (e) {
      if (e.target === m) closeAsk();
    });
  })();
  function runOps(action) {
    var rows = selectedRows();
    var one = rows.length === 1 ? rows[0] : null;
    closeMenus();
    if (action === 'open' && one) {
      window.location.href = (window.sasUserHref ? window.sasUserHref(one.id) : ('sas_user.php?u=' + encodeURIComponent(one.id)));
      return;
    }
    if (action === 'profile' && one) {
      openProfModal(one);
      return;
    }
    if (action === 'activate' && one) {
      openActModal(one);
      return;
    }
    if ((action === 'enable' || action === 'disable') && one) {
      setEnabled(one, action === 'enable');
      return;
    }
    if (action === 'disconnect' && one) {
      openAsk(
        <?php echo json_encode($lang === 'en' ? 'Disconnect' : 'فصل الاتصال'); ?>,
        (one.username || one.id || '') + ' — ' + <?php echo json_encode($lang === 'en' ? 'Cut this online session?' : 'تقطع اتصال هذا المشترك؟'); ?>,
        function () { runDisconnect(one); }
      );
      return;
    }
    if (action === 'bulk_disconnect') {
      var onlineRows = rows.filter(function (r) { return r.online; });
      if (!onlineRows.length) {
        showAppToast(<?php echo json_encode($lang === 'en' ? 'No online users selected' : 'ماكو مشتركين أونلاين محددين'); ?>, 'error');
        return;
      }
      openAsk(
        <?php echo json_encode($lang === 'en' ? 'Disconnect' : 'فصل الاتصال'); ?>,
        <?php echo json_encode($lang === 'en' ? 'Cut the selected online sessions?' : 'تقطع اتصال المحددين الأونلاين؟'); ?> + ' (' + onlineRows.length + ')',
        function () { runBulkDisconnect(onlineRows); }
      );
      return;
    }
    if (action === 'give_test' && one) {
      var who = one.name || one.username || one.id || '';
      var srcBtn = (window._opsClickEl && window._opsClickEl.getAttribute)
        ? window._opsClickEl
        : document.getElementById('opsItemGiveTest');
      var extPid = srcBtn ? parseInt(srcBtn.getAttribute('data-profile-id') || '0', 10) : 0;
      var extDays = srcBtn ? parseInt(srcBtn.getAttribute('data-ext-days') || '0', 10) : 0;
      var extTitle = (srcBtn && srcBtn.textContent) ? String(srcBtn.textContent).trim() : <?php echo json_encode(t('give_test')); ?>;
      var extConfirm = confirmTest;
      if (extDays > 1) {
        extConfirm = <?php echo json_encode($lang === 'en' ? 'Extend this subscriber using reward points?' : 'تمديد هذا المشترك عبر النقاط التشجيعية؟'); ?>;
      } else if (extDays === 1) {
        extConfirm = confirmTest;
      }
      var yesLab = extDays > 1
        ? (<?php echo json_encode($lang === 'en' ? 'Extend ' : 'تمديد '); ?> + extDays + <?php echo json_encode($lang === 'en' ? ' days' : ' يوم'); ?>)
        : <?php echo json_encode($lang === 'en' ? 'Add the day' : 'إضافة اليوم'); ?>;
      openAsk(
        extTitle || <?php echo json_encode(t('give_test')); ?>,
        (who ? who + ' — ' : '') + extConfirm,
        function () {
          if (window.appBusySet) window.appBusySet({ force: true });
          var payload = { id: one.id };
          if (extPid > 0) payload.profile_id = String(extPid);
          postSas('give_test', payload).then(function (d) {
            if (window.appBusyDone) window.appBusyDone();
            if (d && d.ok) {
              rememberActFlash((d && d.message) || <?php echo json_encode($lang === 'en' ? 'Extended' : 'تم التمديد'); ?>, 'ok');
              window.location.reload();
            } else {
              showAppToast((d && d.message) || <?php echo json_encode($lang === 'en' ? 'Request failed' : 'فشل الطلب'); ?>, 'error');
            }
          }).catch(function () {
            if (window.appBusyDone) window.appBusyDone();
            showAppToast(<?php echo json_encode($lang === 'en' ? 'Network error' : 'فشل الاتصال'); ?>, 'error');
          });
        },
        yesLab,
        true
      );
      return;
    }
    if (action === 'transfer_co' && one) {
      openTransferModal(one);
      return;
    }
    if (action === 'bulk_activate') {
      openBulkActivateModal(rows);
      return;
    }
    if (action === 'pay') {
      if (one && one.localId && one.localId !== '0') {
        window.location.href = 'debts.php?status=unpaid&subscriber_id=' + encodeURIComponent(one.localId);
      } else if (one) {
        window.location.href = 'debts.php?sas_user=' + encodeURIComponent(one.id);
      }
      return;
    }
    if (action === 'add_debt' && one) {
      openDebtAddModal(one);
      return;
    }
    if (action === 'remind_debt') {
      if (one) {
        var f1 = document.getElementById('opsRemindOneForm');
        var id1 = f1 && f1.querySelector('input[name="id"]');
        if (id1) id1.value = one.id;
        if (f1) f1.submit();
      } else {
        var fb = document.getElementById('opsBulkRemindForm');
        fillHiddenIds(fb);
        if (fb) fb.submit();
      }
      return;
    }
    if (action === 'remind_days' && one) {
      var fd = document.getElementById('opsDaysForm');
      var idd = fd && fd.querySelector('input[name="id"]');
      if (idd) idd.value = one.id;
      if (fd) fd.submit();
      return;
    }
    if (action === 'retry' && one) {
      var fr = document.getElementById('opsRetryForm');
      var rid = fr && fr.querySelector('input[name="id"]');
      var lid = fr && fr.querySelector('input[name="log_id"]');
      if (rid) rid.value = one.id;
      if (lid) lid.value = one.logId;
      if (fr) fr.submit();
    }
  }

  if (checkAll) {
    checkAll.addEventListener('change', function () {
      visibleChecks().forEach(function (c) { c.checked = !!checkAll.checked; });
      syncBulk();
    });
  }
  if (tbody) {
    tbody.addEventListener('change', function (e) {
      if (e.target && e.target.classList.contains('sub-check')) syncBulk();
    });
    // كلك يسار: تظليل/تحديد السطر فقط — القائمة العائمة بالكلك اليمين
    tbody.addEventListener('click', function (e) {
      var retry = e.target && e.target.closest ? e.target.closest('.msg-retry-btn') : null;
      if (retry && tbody.contains(retry)) {
        e.preventDefault();
        e.stopPropagation();
        var fr = document.getElementById('opsRetryForm');
        var rid = fr && fr.querySelector('input[name="id"]');
        var lid = fr && fr.querySelector('input[name="log_id"]');
        if (rid) rid.value = retry.getAttribute('data-id') || '';
        if (lid) lid.value = retry.getAttribute('data-log-id') || '';
        if (fr) fr.submit();
        return;
      }
      var tr = e.target && e.target.closest ? e.target.closest('tr[data-id]') : null;
      if (!tr || !tbody.contains(tr)) return;
      if (e.target.closest('a,button,input,label,select,textarea')) return;
      markSasRowCtx(tr);
      selectOnlyRow(tr);
    });
    function openRowOpsMenu(e, tr) {
      if (!tr || !tbody.contains(tr)) return;
      e.preventDefault();
      e.stopPropagation();
      markSasRowCtx(tr);
      selectOnlyRow(tr);
      opsIgnoreCloseUntil = Date.now() + 900;
      openOpsMenu(e.clientX, e.clientY);
    }
    tbody.addEventListener('contextmenu', function (e) {
      var tr = e.target && e.target.closest ? e.target.closest('tr[data-id]') : null;
      if (!tr || !tbody.contains(tr)) return;
      // حتى على الرابط/الخلية: كلك يمين = القائمة العائمة (مو قائمة المتصفح)
      openRowOpsMenu(e, tr);
    });
    // احتياط لبعض المتصفحات/اللمس التي ما تمرّر contextmenu بشكل ثابت
    tbody.addEventListener('mouseup', function (e) {
      if (!e || e.button !== 2) return;
      var tr = e.target && e.target.closest ? e.target.closest('tr[data-id]') : null;
      if (!tr || !tbody.contains(tr)) return;
      if (opsDrop && !opsDrop.classList.contains('hidden') && opsDrop.classList.contains('ops-float')) return;
      openRowOpsMenu(e, tr);
    });
    var lpTimer = null;
    var lpStart = null;
    tbody.addEventListener('touchstart', function (e) {
      var tr = e.target && e.target.closest ? e.target.closest('tr[data-id]') : null;
      if (!tr || !e.touches || !e.touches[0]) return;
      if (e.target.closest('a,button,input,label')) return;
      lpStart = { tr: tr, x: e.touches[0].clientX, y: e.touches[0].clientY };
      clearTimeout(lpTimer);
      lpTimer = setTimeout(function () {
        if (!lpStart) return;
        markSasRowCtx(lpStart.tr);
        selectOnlyRow(lpStart.tr);
        openOpsMenu(lpStart.x, lpStart.y);
        lpStart = null;
      }, 520);
    }, { passive: true });
    tbody.addEventListener('touchmove', function () {
      clearTimeout(lpTimer);
      lpStart = null;
    }, { passive: true });
    tbody.addEventListener('touchend', function () {
      clearTimeout(lpTimer);
      lpStart = null;
    });
    tbody.addEventListener('touchcancel', function () {
      clearTimeout(lpTimer);
      lpStart = null;
    });
  }
  if (opsBtn && opsDrop) {
    opsBtn.addEventListener('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      var open = opsDrop.classList.contains('hidden');
      closeMenus();
      if (open) {
        if (selectedRows().length === 0 && tbody) {
          var ctx = tbody.querySelector('tr.sas-row-ctx');
          if (ctx) selectOnlyRow(ctx);
        }
        openOpsMenu();
      }
    });
  }
  if (opsDrop) {
    opsDrop.addEventListener('click', function (e) {
      var btn = e.target.closest('[data-ops]');
      if (btn) {
        window._opsClickEl = btn;
        runOps(btn.getAttribute('data-ops'));
        window._opsClickEl = null;
      }
    });
  }
  var bulkClose = document.getElementById('opsBulkModalClose');
  if (bulkClose) bulkClose.addEventListener('click', function () {
    if (bulkModal) bulkModal.classList.add('hidden');
  });

  function showAppToast(msg, kind) {
    var text = String(msg || '').replace(/\s+/g, ' ').replace(/^\s+|\s+$/g, '');
    if (text.length > 280) text = text.slice(0, 277) + '…';
    if (!text) return;
    if (window.showCornerToast) {
      window.showCornerToast(text, kind === 'error' ? 'error' : 'ok');
      return;
    }
    var b = document.createElement('div');
    b.className = 'sas-toast sas-toast-mid ' + (kind === 'error' ? 'sas-toast-error' : 'sas-toast-success');
    b.setAttribute('role', 'status');
    b.textContent = text;
    document.body.appendChild(b);
    if (window.placeCornerToast) window.placeCornerToast(b);
    setTimeout(function () {
      b.classList.add('is-out');
      setTimeout(function () {
        if (b.parentNode) b.parentNode.removeChild(b);
        if (window.stackCornerToasts) window.stackCornerToasts();
      }, 560);
    }, 3000);
  }
  function rememberActFlash(msg, kind) {
    try {
      sessionStorage.setItem('sas_flash', JSON.stringify({
        t: String(msg || ''),
        k: kind === 'error' ? 'error' : 'ok'
      }));
    } catch (e) {}
  }
  function postSas(action, fields, timeoutMs, keepalive) {
    var body = new FormData();
    body.append('csrf', csrf);
    body.append('action', action);
    Object.keys(fields || {}).forEach(function (k) { body.append(k, fields[k]); });
    var opts = { method: 'POST', body: body, credentials: 'same-origin' };
    if (keepalive) opts.keepalive = true;
    var timer = null;
    if (timeoutMs && typeof AbortController !== 'undefined') {
      var ctrl = new AbortController();
      opts.signal = ctrl.signal;
      timer = setTimeout(function () {
        try { ctrl.abort(); } catch (e) {}
      }, timeoutMs);
    }
    return fetch('sas.php', opts)
      .then(function (r) {
        return r.text().then(function (t) {
          var raw = String(t || '');
          try {
            return JSON.parse(raw);
          } catch (e1) {
            // بعض استجابات PHP تسبق JSON بتحذير — التقط أول كائن JSON
            var i = raw.indexOf('{');
            var j = raw.lastIndexOf('}');
            if (i >= 0 && j > i) {
              try {
                return JSON.parse(raw.slice(i, j + 1));
              } catch (e2) {}
            }
            return { ok: false, message: raw.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').substring(0, 200) || 'Invalid response' };
          }
        });
      })
      .then(function (d) {
        if (timer) clearTimeout(timer);
        return d;
      }, function (err) {
        if (timer) clearTimeout(timer);
        throw err;
      });
  }
  function fillSelect(sel, items, selected, selectedName) {
    if (!sel) return;
    sel.innerHTML = '';
    var hit = false;
    (items || []).forEach(function (p) {
      var o = document.createElement('option');
      o.value = String(p.id);
      o.textContent = p.name || ('#' + p.id);
      if (String(p.id) === String(selected) || (selectedName && String(p.name || '') === String(selectedName))) {
        o.selected = true;
        hit = true;
      }
      sel.appendChild(o);
    });
    if (!hit && selectedName) {
      Array.prototype.forEach.call(sel.options, function (o) {
        if (o.textContent === selectedName) o.selected = true;
      });
    }
  }
  function paintActCompany(row) {
    var logo = document.getElementById('sasActLogo');
    if (!logo) return;
    var coId = row && row.companyId ? String(row.companyId) : '0';
    var brand = (companyBrand && companyBrand[coId]) ? companyBrand[coId] : null;
    if (!brand && row && row.provider === 'earthlink' && companyBrand) {
      Object.keys(companyBrand).forEach(function (k) {
        if (!brand && companyBrand[k] && companyBrand[k].provider === 'earthlink') brand = companyBrand[k];
      });
    }
    if (brand && brand.logo) {
      logo.src = brand.logo;
      logo.alt = brand.name || '';
      logo.hidden = false;
    } else {
      logo.removeAttribute('src');
      logo.alt = '';
      logo.hidden = true;
    }
  }
  function loadProfiles(provider, companyId) {
    provider = provider || 'sas';
    companyId = companyId || 0;
    var key = provider + ':' + String(companyId || 0);
    if (!loadProfiles._map) loadProfiles._map = {};
    if (loadProfiles._map[key]) return Promise.resolve(loadProfiles._map[key]);
    if (!loadProfiles._inflight) loadProfiles._inflight = {};
    if (loadProfiles._inflight[key]) return loadProfiles._inflight[key];
    var url = 'sas.php?ajax=profiles';
    if (provider === 'earthlink') {
      url += '&provider=earthlink&company=' + encodeURIComponent(companyId || 0);
    }
    loadProfiles._inflight[key] = fetch(url, { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        var rows = (d && d.profiles) ? d.profiles : [];
        loadProfiles._map[key] = rows;
        if (provider !== 'earthlink') profilesCache = rows;
        delete loadProfiles._inflight[key];
        return rows;
      })
      .catch(function () {
        delete loadProfiles._inflight[key];
        loadProfiles._map[key] = loadProfiles._map[key] || [];
        return loadProfiles._map[key];
      });
    return loadProfiles._inflight[key];
  }
  function applyQuote(d) {
    actBill = {
      old_sum: d && d.old_sum ? Number(d.old_sum) : 0,
      old_lines: (d && d.old_lines) ? d.old_lines : [],
      charge: d && d.charge ? Number(d.charge) : 0,
      currency: (d && d.currency) ? d.currency : actBill.currency
    };
    if (actBill.charge > 0) {
      actWallet.balance_need = String(Math.round(actBill.charge)).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
      actWallet.currency = actBill.currency || actWallet.currency || '';
      paintActWalletHints();
    }
    renderActDebts();
  }
  function loadQuote(username, profileId, profileName) {
    return fetch('sas.php?ajax=quote&username=' + encodeURIComponent(username || '') + '&profile_id=' + encodeURIComponent(profileId || '0') + '&profile_name=' + encodeURIComponent(profileName || ''), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) { applyQuote(d); return d; })
      .catch(function () { return null; });
  }
  function prefetchCards(force) {
    if (!force && cardsPrefetch) return cardsPrefetch;
    if (!force && cardsCacheAll && cardsCacheAll.length) {
      return Promise.resolve(cardsCacheAll);
    }
    // بدون force: كاش الجرد فقط — لا refresh=1 (كان يفرّغ ثم يضخّم العدد)
    var url = 'sas.php?ajax=cards&preload=1' + (force ? '&refresh=1' : '');
    cardsPrefetch = fetch(url, { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        cardsCacheAll = (d && d.cards) ? d.cards : [];
        cardsPrefetch = null;
        return cardsCacheAll;
      })
      .catch(function () {
        cardsPrefetch = null;
        if (!Array.isArray(cardsCacheAll)) cardsCacheAll = [];
        return cardsCacheAll;
      });
    return cardsPrefetch;
  }
  function softRefreshCards(force) {
    var url = 'sas.php?ajax=cards&preload=1' + (force ? '&refresh=1' : '');
    return fetch(url, { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d && d.cards) cardsCacheAll = d.cards;
        else if (!Array.isArray(cardsCacheAll)) cardsCacheAll = [];
        return cardsCacheAll;
      })
      .catch(function () { return Array.isArray(cardsCacheAll) ? cardsCacheAll : []; });
  }
  function refreshActCardsIfOpen() {
    var modal = document.getElementById('sasActModal');
    if (!modal || modal.classList.contains('hidden') || !actUser) return;
    var sel = document.getElementById('sasActProfile');
    var pid = sel ? sel.value : actUser.profileId;
    var pname = selectedProfileName(sel) || actUser.profileName || '';
    renderCards(cardsForProfile(pid, pname));
  }
  function normProf(s) {
    return String(s || '').toLowerCase().replace(/[\s_\-]+/g, '').replace(/msl$/, '');
  }
  function cardsForProfile(profileId, profileName) {
    var all = Array.isArray(cardsCacheAll) ? cardsCacheAll : [];
    if (!all.length) return [];
    var pid = String(profileId || '0');
    var pn = normProf(profileName);
    var byId = [];
    var byName = [];
    var seen = {};
    all.forEach(function (c) {
      var pin = String(c.pin || '');
      if (!pin || seen[pin]) return;
      var cid = String(c.profile_id || '0');
      var cn = normProf(c.profile_name);
      if (pid !== '0' && cid === pid) {
        seen[pin] = 1;
        byId.push(c);
      } else if (pn && cn && cn === pn) {
        seen[pin] = 1;
        byName.push(c);
      }
    });
    // تطابق صارم فقط — بدون indexOf (كان يضمّ كروت فئات أخرى)
    return byId.length ? byId : byName;
  }
  function loadCards(username, profileId, profileName) {
    loadQuote(username, profileId, profileName);
    var pick = function () { return cardsForProfile(profileId, profileName); };
    var hit = (Array.isArray(cardsCacheAll) && cardsCacheAll.length) ? pick() : [];
    if (hit.length) return Promise.resolve(hit);
    return softRefreshCards(true).then(pick);
  }
  if (document.querySelector('[data-card-seen="1"]')) {
    softRefreshCards(true).then(function () { refreshActCardsIfOpen(); });
  }
  function moneyAct(n) {
    var cur = actBill.currency || '';
    try { return Math.round(Number(n) || 0).toLocaleString('en-US') + ' ' + cur; }
    catch (e) { return Math.round(Number(n) || 0) + ' ' + cur; }
  }
  function currentPayMode() {
    var el = document.querySelector('#sasActModal input[name="sas_pay_mode"]:checked');
    return (el && el.value === 'credit') ? 'credit' : 'cash';
  }
  function renderActDebts() {
    var empty = document.getElementById('sasActNoDebt');
    var list = document.getElementById('sasActDebtList');
    var detail = document.getElementById('sasActDebtDetail');
    var oldSumEl = document.getElementById('sasActOldSum');
    var oldMetric = document.getElementById('sasActOldMetric');
    var newAmt = document.getElementById('sasActNewAmt');
    var grandAmt = document.getElementById('sasActGrandAmt');
    var newRow = document.getElementById('sasActNewRow');
    var grandRow = document.getElementById('sasActGrandRow');
    var newLab = document.getElementById('sasActNewLab');
    var gLab = document.getElementById('sasActGrandLab');
    var oldSum = actBill.old_sum || 0;
    var charge = actBill.charge || 0;
    var lines = actBill.old_lines || [];
    var isCredit = currentPayMode() === 'credit';
    // نقد = المبلغ ما ينضاف دين ولا يدخل بتوتل الديون بعد التفعيل
    var debtFromThis = isCredit ? charge : 0;
    if (oldSumEl) oldSumEl.textContent = oldSum > 0 ? moneyAct(oldSum) : '—';
    if (oldMetric) {
      if (oldSum > 0) oldMetric.classList.remove('is-zero');
      else oldMetric.classList.add('is-zero');
    }
    if (list) {
      list.innerHTML = '';
      lines.forEach(function (od) {
        var li = document.createElement('li');
        var lab = (od.label || '') + (od.notes ? (' — ' + od.notes) : '');
        li.innerHTML = '<span></span><strong></strong>';
        li.querySelector('span').textContent = lab;
        li.querySelector('strong').textContent = moneyAct(od.amount);
        list.appendChild(li);
      });
    }
    if (empty) empty.style.display = oldSum > 0 ? 'none' : 'block';
    if (list) list.style.display = oldSum > 0 ? 'block' : 'none';
    if (detail) {
      if (oldSum > 0 && lines.length) detail.classList.add('has-lines');
      else detail.classList.remove('has-lines');
    }
    if (newAmt) newAmt.textContent = moneyAct(charge);
    if (newRow) newRow.style.display = '';
    if (newLab) {
      newLab.textContent = isCredit
        ? <?php echo json_encode(t('this_activation')); ?>
        : <?php echo json_encode(($lang === 'en') ? 'This activation' : 'هذا التفعيل'); ?>;
    }
    if (newRow) {
      if (isCredit) newRow.classList.add('is-debt');
      else newRow.classList.remove('is-debt');
    }
    if (grandAmt) grandAmt.textContent = moneyAct(oldSum + debtFromThis);
    if (grandRow) {
      grandRow.style.display = (oldSum > 0 || isCredit) ? '' : 'none';
    }
    if (gLab) {
      gLab.textContent = isCredit
        ? <?php echo json_encode(t('after_activate')); ?>
        : <?php echo json_encode(($lang === 'en') ? 'Remaining' : 'المتبقي'); ?>;
    }
    var debtsBox = document.getElementById('sasActDebtsBox');
    if (debtsBox) {
      var ftth = document.getElementById('sasActModal');
      var ftthOn = ftth && ftth.classList.contains('is-ftth');
      if (oldSum > 0 || (isCredit && !ftthOn)) debtsBox.classList.remove('is-empty');
      else debtsBox.classList.add('is-empty');
    }
    syncActWa();
  }
  function selectedProfileName(sel) {
    if (!sel || !sel.options || sel.selectedIndex < 0) return '';
    var opt = sel.options[sel.selectedIndex];
    return opt ? String(opt.textContent || '').replace(/^\s+|\s+$/g, '') : '';
  }
  function syncActWa() {
    var wa = document.getElementById('sasActSendWa');
    var box = document.getElementById('sasActOldDebtsBox');
    var inp = document.getElementById('sasActOldDebts');
    if (!wa || !box) return;
    var hasOld = !!(actBill && actBill.old_sum > 0);
    var on = !!wa.checked && hasOld;
    box.style.display = on ? 'flex' : 'none';
    if (!inp) return;
    inp.disabled = !on;
    if (!on) inp.checked = false;
    else if (!inp.dataset.userTouched) inp.checked = true;
  }
  /** مفتاح تخزين منفصل لكل صفحة (مسار + شركة) لزر طباعة الفاتورة */
  function actPrintStorageKey() {
    var path = '';
    try {
      path = String(location.pathname || '').split('/').pop() || 'sas.php';
    } catch (ePath) {
      path = 'sas.php';
    }
    var co = '';
    try {
      if (liveQs && liveQs.company) co = String(liveQs.company);
    } catch (eCo) {}
    return 'sas_act_print_v1:' + path + (co ? (':c' + co) : '');
  }
  function loadActPrintPref() {
    try {
      var v = localStorage.getItem(actPrintStorageKey());
      if (v === '0' || v === 'off' || v === 'false') return false;
      if (v === '1' || v === 'on' || v === 'true') return true;
    } catch (eLoad) {}
    return true;
  }
  function saveActPrintPref(on) {
    try {
      localStorage.setItem(actPrintStorageKey(), on ? '1' : '0');
    } catch (eSave) {}
  }
  function applyActPrintPref() {
    var prEl = document.getElementById('sasActPrint');
    if (!prEl) return;
    prEl.checked = !!loadActPrintPref();
  }
  function isFtthActModal() {
    var modal = document.getElementById('sasActModal');
    return !!(modal && modal.classList.contains('is-ftth'));
  }
  function fitFtthActName() {
    var nameEl = document.getElementById('sasActName');
    var head = document.querySelector('#sasActModal.is-ftth .ops-modal-head');
    if (!nameEl || !head) return;
    var maxPx = 24;
    var minPx = 11;
    nameEl.style.fontSize = maxPx + 'px';
    var guard = 0;
    while (guard < 40 && nameEl.scrollWidth > nameEl.clientWidth + 1 && maxPx > minPx) {
      maxPx -= 1;
      nameEl.style.fontSize = maxPx + 'px';
      guard++;
    }
  }
  function expectedCardPinLen() {
    var lens = {};
    var best = 0;
    var bestN = 0;
    var all = Array.isArray(cardsCacheAll) ? cardsCacheAll : [];
    for (var i = 0; i < all.length; i++) {
      var p = String((all[i] && all[i].pin) || '').replace(/\D+/g, '');
      if (p.length < 6) continue;
      lens[p.length] = (lens[p.length] || 0) + 1;
      if (lens[p.length] > bestN) {
        bestN = lens[p.length];
        best = p.length;
      }
    }
    return best >= 6 ? best : 14;
  }
  var ftthPreferManual = false;
  var ftthHasStockCards = false;
  function setCardHintText(msg, ok) {
    var hint = document.getElementById('sasActCardHint');
    if (!hint) return;
    hint.className = 'sas-sync-note' + (ok ? ' is-ok' : '');
    var txt = hint.querySelector('.sas-act-hint-txt');
    if (!txt) {
      txt = document.createElement('span');
      txt.className = 'sas-act-hint-txt';
      hint.insertBefore(txt, hint.firstChild);
    }
    txt.textContent = msg || '';
  }
  function syncFtthCardSwap(forced) {
    var swap = document.getElementById('sasActCardSwap');
    var box = document.getElementById('sasActCardBox');
    if (!swap) return;
    var ftth = isFtthActModal();
    if (!ftth) {
      swap.hidden = true;
      swap.setAttribute('hidden', 'hidden');
      return;
    }
    swap.hidden = false;
    swap.removeAttribute('hidden');
    var manual = !!(box && box.classList.contains('is-manual'));
    swap.classList.toggle('is-forced', !!forced);
    swap.setAttribute('aria-pressed', manual ? 'true' : 'false');
    var emo = swap.querySelector('.emo');
    var lab = swap.querySelector('.sas-act-swap-txt');
    if (forced) {
      if (emo) emo.textContent = '⌨️';
      if (lab) lab.textContent = <?php echo json_encode($lang === 'en' ? 'Type card' : 'إدخال بطاقة'); ?>;
      swap.title = <?php echo json_encode($lang === 'en' ? 'No stock cards' : 'لا يوجد كروت بالمخزن'); ?>;
      return;
    }
    if (manual) {
      if (emo) emo.textContent = '📇';
      if (lab) lab.textContent = <?php echo json_encode($lang === 'en' ? 'Pick card' : 'اختيار كرت'); ?>;
      swap.title = <?php echo json_encode($lang === 'en' ? 'Use stock cards' : 'الرجوع لكروت المخزن'); ?>;
    } else {
      if (emo) emo.textContent = '⌨️';
      if (lab) lab.textContent = <?php echo json_encode($lang === 'en' ? 'Type card' : 'إدخال بطاقة'); ?>;
      swap.title = <?php echo json_encode($lang === 'en' ? 'Enter card number' : 'تفعيل بإدخال رقم البطاقة'); ?>;
    }
  }
  function setFtthCardMode(manual, opts) {
    opts = opts || {};
    var box = document.getElementById('sasActCardBox');
    var man = document.getElementById('sasActCardManual');
    var pin = document.getElementById('sasActCardPin');
    if (!box) return;
    if (manual) {
      box.classList.add('is-manual');
      if (man) {
        man.hidden = false;
        man.removeAttribute('hidden');
      }
      if (pin && !pin.dataset.keep && !opts.keepPin) {
        pin.value = '';
        pin.classList.remove('is-ok', 'is-bad');
        pin.readOnly = false;
      }
      setFtthPinStatus('');
      if (!opts.silent) {
        setTimeout(function () {
          try { if (pin && !pin.hidden) pin.focus(); } catch (eF) {}
        }, 80);
      }
    } else {
      box.classList.remove('is-manual');
      if (man) {
        man.hidden = true;
        man.setAttribute('hidden', 'hidden');
      }
      if (pin) {
        delete pin.dataset.keep;
        pin.readOnly = false;
        pin.classList.remove('is-ok', 'is-bad');
      }
      setFtthPinStatus('');
    }
    syncFtthCardSwap(!!opts.forced);
  }
  function setFtthPinStatus(state, msg) {
    var st = document.getElementById('sasActPinStatus');
    var pin = document.getElementById('sasActCardPin');
    var err = document.getElementById('sasActErr');
    if (st) {
      st.className = 'sas-act-pin-status' + (state ? (' is-' + state) : '');
      st.textContent = state === 'ok' ? '✓' : (state === 'bad' ? '✕' : '');
      st.setAttribute('aria-hidden', state ? 'false' : 'true');
    }
    if (pin) {
      pin.classList.toggle('is-ok', state === 'ok');
      pin.classList.toggle('is-bad', state === 'bad');
      pin.readOnly = state === 'wait' || state === 'ok';
    }
    if (msg) setCardHintText(msg, state === 'ok');
    if (err && (state === 'bad' || state === '')) err.textContent = state === 'bad' ? (msg || '') : '';
  }
  function renderCards(cards) {
    var sel = document.getElementById('sasActCardSelect');
    var ftth = isFtthActModal();
    if (!sel) return;
    if ((!cards || !cards.length) && window.sasCardsLoading) {
      ftthHasStockCards = false;
      if (ftth) {
        var pinWait = document.getElementById('sasActCardPin');
        var typedWait = pinWait && String(pinWait.value || '').replace(/\D+/g, '') !== '';
        var boxWait = document.getElementById('sasActCardBox');
        var alreadyManual = !!(boxWait && boxWait.classList.contains('is-manual'));
        if (typedWait) ftthPreferManual = true;
        setFtthCardMode(true, { silent: alreadyManual, keepPin: true, forced: false });
        sel.disabled = true;
        setCardHintText(typedWait
          ? <?php echo json_encode($lang === 'en' ? 'Enter card number' : 'ادخل رقم البطاقة'); ?>
          : <?php echo json_encode($lang === 'en' ? 'Cards are still loading — you can type the number now' : 'جاري جلب الكروت… تقدر تدخل رقم البطاقة الآن'); ?>);
        return;
      }
      setFtthCardMode(false, { silent: true, forced: false });
      sel.innerHTML = '';
      var waitOpt = document.createElement('option');
      waitOpt.value = '';
      waitOpt.textContent = <?php echo json_encode($lang === 'en' ? 'Loading unused cards…' : 'جاري جلب الكروت الشاغرة…'); ?>;
      sel.appendChild(waitOpt);
      sel.disabled = true;
      setCardHintText(<?php echo json_encode($lang === 'en' ? 'Loading unused cards…' : 'جاري جلب الكروت الشاغرة…'); ?>);
      syncFtthCardSwap(false);
      return;
    }
    sel.innerHTML = '';
    if (!cards.length) {
      ftthHasStockCards = false;
      if (ftth) {
        ftthPreferManual = true;
        setFtthCardMode(true, { forced: true, silent: true, keepPin: true });
        sel.disabled = true;
        setCardHintText(<?php echo json_encode($lang === 'en' ? 'No stock cards — enter the card number' : 'لا يوجد كروت بالمخزن — ادخل رقم البطاقة'); ?>);
        return;
      }
      setFtthCardMode(false, { silent: true });
      var empty = document.createElement('option');
      empty.value = '';
      empty.textContent = <?php echo json_encode($lang === 'en' ? 'No unused cards' : 'لا يوجد كروت شاغرة'); ?>;
      sel.appendChild(empty);
      sel.disabled = true;
      setCardHintText(<?php echo json_encode($lang === 'en' ? 'No unused cards for this profile' : 'لا يوجد كروت شاغرة لهذه الفئة'); ?>);
      return;
    }
    ftthHasStockCards = true;
    sel.disabled = false;
    cards.forEach(function (c, i) {
      var o = document.createElement('option');
      o.value = String(c.pin || '');
      o.setAttribute('data-card-id', String(c.id || 0));
      o.setAttribute('data-profile-id', String(c.profile_id || 0));
      o.textContent = (c.pin || c.label || '') + (c.profile_name ? (' — ' + c.profile_name) : '');
      if (i === 0) o.selected = true;
      sel.appendChild(o);
    });
    var pinTyped = document.getElementById('sasActCardPin');
    if (pinTyped && String(pinTyped.value || '').replace(/\D+/g, '') !== '') ftthPreferManual = true;
    if (ftth && ftthPreferManual) {
      setFtthCardMode(true, { silent: true, keepPin: true, forced: false });
      setCardHintText(<?php echo json_encode($lang === 'en' ? 'Enter card number' : 'ادخل رقم البطاقة'); ?>);
    } else {
      setFtthCardMode(false, { silent: true, forced: false });
      setCardHintText(cards.length + ' ' + <?php echo json_encode($lang === 'en' ? 'unused cards' : 'كروت متوفرة'); ?>);
    }
  }
  function readActCardPin() {
    var box = document.getElementById('sasActCardBox');
    var pinEl = document.getElementById('sasActCardPin');
    if (box && box.classList.contains('is-manual') && pinEl) {
      return String(pinEl.value || '').replace(/\D+/g, '');
    }
    var cardSel = document.getElementById('sasActCardSelect');
    return cardSel ? String(cardSel.value || '') : '';
  }
  function readActCardMeta() {
    var box = document.getElementById('sasActCardBox');
    if (box && box.classList.contains('is-manual')) {
      return { pin: readActCardPin(), cardId: '0', cardProfileId: '0' };
    }
    var cardSel = document.getElementById('sasActCardSelect');
    var pin = cardSel ? String(cardSel.value || '') : '';
    var cardId = '0';
    var cardProfileId = '0';
    if (cardSel && cardSel.selectedIndex >= 0 && cardSel.options[cardSel.selectedIndex]) {
      var opt = cardSel.options[cardSel.selectedIndex];
      cardId = opt.getAttribute('data-card-id') || '0';
      cardProfileId = opt.getAttribute('data-profile-id') || '0';
    }
    return { pin: pin, cardId: cardId, cardProfileId: cardProfileId };
  }
  function currentActMode() {
    var on = document.querySelector('#sasActModal input[name="sas_act_mode"]:checked');
    var v = on ? on.value : 'card';
    if (v === 'credit' || v === 'reward') return v;
    return 'card';
  }
  function setActMode(mode) {
    var want = (mode === 'credit' || mode === 'reward') ? mode : 'card';
    document.querySelectorAll('#sasActModal input[name="sas_act_mode"]').forEach(function (el) {
      el.checked = el.value === want;
    });
    toggleActMode();
  }
  function toggleActMode() {
    var mode = currentActMode();
    var boxC = document.getElementById('sasActCardBox');
    var boxCredit = document.getElementById('sasActCreditBox');
    var boxReward = document.getElementById('sasActRewardBox');
    if (boxC) boxC.classList.toggle('hidden', mode !== 'card');
    if (boxCredit) boxCredit.classList.toggle('hidden', mode !== 'credit');
    if (boxReward) boxReward.classList.toggle('hidden', mode !== 'reward');
    paintActWalletHints();
  }
  var actWallet = { balance: '', balance_need: '', points: '', points_need: '', currency: '' };
  function paintActWalletHints() {
    var avail = document.getElementById('sasActBalAvail');
    var need = document.getElementById('sasActBalNeed');
    var ptsA = document.getElementById('sasActPtsAvail');
    var ptsN = document.getElementById('sasActPtsNeed');
    var cur = actWallet.currency || '';
    if (avail) avail.textContent = actWallet.balance !== '' && actWallet.balance != null
      ? (String(actWallet.balance) + (cur ? (' ' + cur) : ''))
      : '—';
    if (need) need.textContent = actWallet.balance_need !== '' && actWallet.balance_need != null
      ? (String(actWallet.balance_need) + (cur ? (' ' + cur) : ''))
      : '—';
    if (ptsA) ptsA.textContent = actWallet.points !== '' && actWallet.points != null ? String(actWallet.points) : (rewardPtsDisp || '—');
    if (ptsN) ptsN.textContent = actWallet.points_need !== '' && actWallet.points_need != null ? String(actWallet.points_need) : '—';
    paintRewardPts(actWallet.points !== '' && actWallet.points != null ? actWallet.points : rewardPtsDisp);
  }
  function loadActWallet(row) {
    if (!row) return Promise.resolve(null);
    var url = 'sas.php?ajax=act_wallet&username=' + encodeURIComponent(row.id || '')
      + '&provider=' + encodeURIComponent(row.provider || 'sas')
      + '&company=' + encodeURIComponent(row.companyId || '0')
      + '&profile_id=' + encodeURIComponent(row.profileId || '0')
      + '&profile_name=' + encodeURIComponent(row.profileName || '');
    return fetch(url, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) return d;
        actWallet.balance = d.balance_disp != null ? d.balance_disp : '';
        actWallet.balance_need = d.balance_need_disp != null ? d.balance_need_disp : '';
        actWallet.points = d.points_disp != null ? d.points_disp : '';
        actWallet.points_need = d.points_need_disp != null ? d.points_need_disp : '';
        actWallet.currency = d.currency || '';
        if (d.points_disp) rewardPtsDisp = String(d.points_disp);
        paintActWalletHints();
        return d;
      })
      .catch(function () { return null; });
  }
  function openActModal(row) {
    actUser = row;
    var modal = document.getElementById('sasActModal');
    var nameEl = document.getElementById('sasActName');
    var userEl = document.getElementById('sasActUser');
    var err = document.getElementById('sasActErr');
    var hint = document.getElementById('sasActCardHint');
    var cardSel = document.getElementById('sasActCardSelect');
    if (nameEl) {
      var fullNm = String(row.name || row.display_name || '').replace(/^\s+|\s+$/g, '');
      if (!fullNm) {
        var fn = String(row.firstname || row.fn || '').replace(/^\s+|\s+$/g, '');
        var ln = String(row.lastname || row.ln || '').replace(/^\s+|\s+$/g, '');
        fullNm = (fn && ln) ? (fn + ' ' + ln) : (fn || ln || row.id || '');
      }
      nameEl.textContent = fullNm;
      nameEl.style.fontSize = '';
    }
    if (userEl) userEl.textContent = row.username || row.id || '';
    paintActCompany(row);
    if (err) err.textContent = '';
    ftthPreferManual = false;
    ftthHasStockCards = false;
    var pinOpen = document.getElementById('sasActCardPin');
    if (pinOpen) {
      delete pinOpen.dataset.keep;
      pinOpen.value = '';
      pinOpen.readOnly = false;
      pinOpen.classList.remove('is-ok', 'is-bad');
    }
    setFtthPinStatus('');
    syncFtthCardSwap(false);
    if (modal) {
      // خارج .main حتى position:fixed يغطي الشاشة كاملة (مو فراغ فوق بسبب transform/filter)
      if (modal.parentNode !== document.body) document.body.appendChild(modal);
      modal.classList.remove('hidden', 'is-locking');
      var coId = parseInt(row.companyId || '0', 10) || 0;
      var pageCo = parseInt((liveQs && liveQs.company) || '0', 10) || 0;
      var isFtth = !!actTenantFtth || ftthCompanyIds.indexOf(coId) >= 0 || ftthCompanyIds.indexOf(pageCo) >= 0;
      modal.classList.toggle('is-ftth', isFtth);
    }
    var lockEl = document.getElementById('sasActLock');
    if (lockEl) {
      lockEl.classList.add('hidden');
      lockEl.setAttribute('aria-hidden', 'true');
    }
    setActMode((row.provider === 'earthlink') ? 'credit' : 'card');
    if (modal && modal.classList.contains('is-ftth')) {
      setActMode('card');
      var waEl = document.getElementById('sasActSendWa');
      if (waEl && !waEl.dataset.userTouched) waEl.checked = !!actWaDefaultOn;
      applyActPrintPref();
      requestAnimationFrame(function () {
        fitFtthActName();
        requestAnimationFrame(fitFtthActName);
      });
    }
    paintRewardPts(rewardPtsDisp);
    actWallet = { balance: '', balance_need: '', points: '', points_need: '', currency: '' };
    paintActWalletHints();
    loadActWallet(row);
    loadQuote(row.id, row.profileId, row.profileName);
    // إيرث: تفعيل بالرصيد أو بالنقاط (+ كرت إن وجد)
    try {
      var rewardOpt = document.querySelector('#sasActModal input[name="sas_act_mode"][value="reward"]');
      var cardOpt = document.querySelector('#sasActModal input[name="sas_act_mode"][value="card"]');
      var creditOpt = document.querySelector('#sasActModal input[name="sas_act_mode"][value="credit"]');
      var rewardLab = rewardOpt ? rewardOpt.closest('label') : null;
      var cardLab = cardOpt ? cardOpt.closest('label') : null;
      var creditLab = creditOpt ? creditOpt.closest('label') : null;
      if (rewardLab) rewardLab.classList.remove('hidden');
      if (creditLab) creditLab.classList.remove('hidden');
      if (cardLab) {
        if (row.provider === 'earthlink') cardLab.classList.add('hidden');
        else cardLab.classList.remove('hidden');
      }
    } catch (eElMode) {}
    // اعرض كروت الجرد فوراً (نفس صفحة الكروت) — بدون تفريغ القائمة
    var cardsReady = Array.isArray(cardsCacheAll) && cardsCacheAll.length;
    window.sasCardsLoading = !cardsReady;
    renderCards(cardsForProfile(row.profileId, row.profileName));
    loadProfiles(row.provider || 'sas', row.companyId || 0).then(function (ps) {
      fillSelect(document.getElementById('sasActProfile'), ps, row.profileId, row.profileName || '');
      var sel = document.getElementById('sasActProfile');
      renderCards(cardsForProfile(sel ? sel.value : row.profileId, selectedProfileName(sel) || row.profileName || ''));
      loadActWallet(row);
      if (window.syncActPriceAsk) window.syncActPriceAsk();
    }).catch(function () {
      renderCards(cardsForProfile(row.profileId, row.profileName));
    });
    // كل فتح: اجلب الكروت الحية حتى لو الكاش ناقص (كرت واحد والجرد أكثر)
    softRefreshCards(true).then(function () {
      window.sasCardsLoading = false;
      refreshActCardsIfOpen();
    }).catch(function () {
      window.sasCardsLoading = false;
      refreshActCardsIfOpen();
    });
    syncActWa();
  }
  function paintRowStatus(tr, d) {
    if (!tr || !d) return;
    var on = String(d.enabled) === '1' || d.enabled === 1;
    var online = String(d.is_online) === '1' || d.is_online === 1;
    var active = String(d.is_active) === '1' || d.is_active === 1;
    tr.setAttribute('data-enabled', on ? '1' : '0');
    tr.className = (tr.className || '').replace(/row-status-\S+/g, '');
    var cell = tr.querySelector('.status-cell');
    var html = '';
    var title = '';
    if (!on) {
      tr.classList.add('row-status-left');
      html = '<span class="status-sq status-left"></span>';
      title = <?php echo json_encode($lang === 'en' ? 'Disabled' : 'معطل'); ?>;
    } else if (online && active) {
      tr.classList.add('row-status-active');
      html = '<span class="status-sq status-online"></span>';
      title = <?php echo json_encode($lang === 'en' ? 'Active + connected' : 'فعال ومتصل'); ?>;
    } else if (online) {
      tr.classList.add('row-status-expired');
      html = '<span class="status-sq status-expired-online"></span>';
      title = <?php echo json_encode($lang === 'en' ? 'Expired + connected' : 'منتهي ومتصل'); ?>;
    } else if (active) {
      tr.classList.add('row-status-active');
      html = '<span class="status-sq status-active"></span>';
      title = <?php echo json_encode($lang === 'en' ? 'Active' : 'فعال'); ?>;
    } else {
      tr.classList.add('row-status-expired');
      html = '<span class="status-sq status-expired"></span>';
      title = <?php echo json_encode($lang === 'en' ? 'Expired' : 'منتهي'); ?>;
    }
    if (cell) {
      cell.innerHTML = html;
      cell.setAttribute('title', title);
    }
  }
  function setEnabled(row, on) {
    var msg = on
      ? <?php echo json_encode($lang === 'en' ? 'Enable this user on SAS?' : 'تشغيل هذا المشترك بالساس؟'); ?>
      : <?php echo json_encode($lang === 'en' ? 'Disable this user on SAS?' : 'إيقاف هذا المشترك بالساس؟'); ?>;
    if (!window.confirm(msg)) return;
    postSas('sas_enable', { id: row.id, enabled: on ? '1' : '0' }).then(function (d) {
      if (!d || !d.ok) {
        showAppToast((d && d.message) || <?php echo json_encode($lang === 'en' ? 'SAS update failed' : 'فشل التعديل بالساس'); ?>, 'error');
        return;
      }
      paintRowStatus(row.tr, d);
    }).catch(function () { showAppToast(<?php echo json_encode($lang === 'en' ? 'Network error' : 'فشل الاتصال'); ?>, 'error'); });
  }
  function openTransferModal(row) {
    actUser = row;
    var modal = document.getElementById('sasTransferModal');
    var who = document.getElementById('sasTransferWho');
    var sel = document.getElementById('sasTransferTarget');
    var err = document.getElementById('sasTransferErr');
    if (who) who.textContent = (row.firstname || row.name || row.id || '') + ' · ' + (row.username || row.id || '');
    if (err) err.textContent = '';
    if (sel) {
      sel.innerHTML = '';
      var srcCo = String(row.companyId || '0');
      (transferTargets || []).forEach(function (t) {
        if (String(t.company_id || '0') === srcCo && srcCo !== '0') return;
        var o = document.createElement('option');
        o.value = String(t.account_id || 0);
        o.setAttribute('data-company-id', String(t.company_id || 0));
        o.setAttribute('data-provider', String(t.provider || 'sas'));
        o.textContent = (t.name || '') + (t.provider === 'earthlink' ? ' (Earthlink)' : ' (SAS)');
        sel.appendChild(o);
      });
      if (!sel.options.length) {
        var empty = document.createElement('option');
        empty.value = '';
        empty.textContent = <?php echo json_encode($lang === 'en' ? 'No other company' : 'ماكو شركة ثانية'); ?>;
        sel.appendChild(empty);
      }
    }
    if (modal) modal.classList.remove('hidden');
  }
  function closeTransferModal() {
    var modal = document.getElementById('sasTransferModal');
    if (modal) modal.classList.add('hidden');
  }
  (function bindTransferModal() {
    var closeBtn = document.getElementById('sasTransferClose');
    var cancelBtn = document.getElementById('sasTransferCancel');
    var submitBtn = document.getElementById('sasTransferSubmit');
    var modal = document.getElementById('sasTransferModal');
    if (closeBtn) closeBtn.addEventListener('click', closeTransferModal);
    if (cancelBtn) cancelBtn.addEventListener('click', closeTransferModal);
    if (modal) modal.addEventListener('click', function (e) {
      if (e.target === modal) closeTransferModal();
    });
    if (submitBtn) submitBtn.addEventListener('click', function () {
      if (!actUser) return;
      var sel = document.getElementById('sasTransferTarget');
      var err = document.getElementById('sasTransferErr');
      if (!sel || !sel.value) {
        if (err) err.textContent = <?php echo json_encode($lang === 'en' ? 'Pick a company' : 'اختر شركة'); ?>;
        return;
      }
      var opt = sel.options[sel.selectedIndex];
      var body = {
        id: actUser.username || actUser.id,
        source_account_id: actUser.accountId || '0',
        target_account_id: sel.value,
        target_company_id: opt ? (opt.getAttribute('data-company-id') || '0') : '0'
      };
      if (err) err.textContent = '';
      if (window.appBusySet) window.appBusySet({ force: true });
      postSas('sas_transfer_company', body, 90000).then(function (d) {
        if (window.appBusyDone) window.appBusyDone();
        if (!d || !d.ok) {
          var msg = (d && d.message) || <?php echo json_encode($lang === 'en' ? 'Transfer failed' : 'فشل النقل'); ?>;
          if (err) err.textContent = msg;
          if (window.showCornerToast) window.showCornerToast(msg, 'error');
          else showAppToast(msg, 'error');
          return;
        }
        closeTransferModal();
        var okMsg = (d && d.message) || <?php echo json_encode($lang === 'en' ? 'User pulled' : 'تم سحب اليوزر'); ?>;
        rememberActFlash(okMsg, 'ok');
        if (window.showCornerToast) window.showCornerToast(okMsg, 'ok');
        else showAppToast(okMsg, 'ok');
        // أخّر تحديث الجدول قليلاً حتى يبقى التوست ظاهراً
        setTimeout(function () { refreshTableLive(); }, 400);
      }).catch(function () {
        if (window.appBusyDone) window.appBusyDone();
        var net = <?php echo json_encode($lang === 'en' ? 'Network error' : 'فشل الاتصال'); ?>;
        if (err) err.textContent = net;
        if (window.showCornerToast) window.showCornerToast(net, 'error');
        else showAppToast(net, 'error');
      });
    });
  })();
  function openProfModal(row) {
    actUser = row;
    var modal = document.getElementById('sasProfModal');
    var who = document.getElementById('sasProfWho');
    var current = document.getElementById('sasProfCurrent');
    var err = document.getElementById('sasProfErr');
    if (who) who.textContent = (row.name || row.id) + ' · ' + row.id;
    if (current) current.textContent = <?php echo json_encode($lang === 'en' ? 'Current: ' : 'الاشتراك الحالي: '); ?> + (row.profileName || '-');
    if (err) err.textContent = '';
    if (modal) modal.classList.remove('hidden');
    loadProfiles(row.provider || 'sas', row.companyId || 0).then(function (ps) {
      var sel = document.getElementById('sasProfSelect');
      fillSelect(sel, ps, row.profileId, row.profileName || '');
      if (sel && row.profileName) {
        var matched = false;
        Array.prototype.forEach.call(sel.options, function (o) {
          if (String(o.value) === String(row.profileId) || o.textContent === row.profileName) {
            o.selected = true;
            matched = true;
          }
        });
        if (!matched) {
          Array.prototype.forEach.call(sel.options, function (o) {
            if (o.textContent === row.profileName) o.selected = true;
          });
        }
      }
    });
  }
  function paintRowDebtTotal(tr, debt, debtText, localId) {
    if (!tr) return;
    var n = Number(debt) || 0;
    tr.setAttribute('data-debt', n > 0 ? '1' : '0');
    if (localId) tr.setAttribute('data-local-id', String(localId));
    var btn = tr.querySelector('.debt-edit-btn');
    if (btn) {
      btn.textContent = debtText || String(Math.round(n));
      btn.setAttribute('data-amount', String(Math.round(n)));
      btn.className = (n > 0 ? 'debt-amt debt-due' : 'debt-amt debt-zero') + ' debt-edit-btn';
      return;
    }
    var cell = tr.querySelector('.col-debt');
    if (cell) {
      var el = cell.querySelector('.debt-amt');
      if (el) el.textContent = debtText || String(Math.round(n));
    }
  }
  function syncDebtKindUi() {
    var kind = document.getElementById('sasDebtKind');
    var wrap = document.getElementById('sasDebtMonthWrap');
    if (!kind || !wrap) return;
    wrap.style.display = (kind.value === 'item') ? 'none' : 'block';
  }
  function openDebtAddModal(row) {
    actUser = row;
    var modal = document.getElementById('sasDebtAddModal');
    var who = document.getElementById('sasDebtAddWho');
    var err = document.getElementById('sasDebtAddErr');
    var amt = document.getElementById('sasDebtAmount');
    var notes = document.getElementById('sasDebtNotes');
    var month = document.getElementById('sasDebtMonth');
    var kind = document.getElementById('sasDebtKind');
    var wa = document.getElementById('sasDebtSendWa');
    if (who) who.textContent = (row.name || row.id) + ' · ' + row.id;
    if (err) err.textContent = '';
    if (amt) amt.value = '';
    if (notes) notes.value = '';
    if (month) month.value = <?php echo json_encode(date('Y-m')); ?>;
    if (kind) kind.value = 'month';
    if (wa) wa.checked = true;
    syncDebtKindUi();
    if (modal) modal.classList.remove('hidden');
    if (amt) setTimeout(function () { amt.focus(); }, 50);
  }
  function closeDebtAddModal() {
    var m = document.getElementById('sasDebtAddModal');
    if (m) m.classList.add('hidden');
  }
  function openDebtDelModal(row) {
    actUser = row;
    var modal = document.getElementById('sasDebtDelModal');
    var who = document.getElementById('sasDebtDelWho');
    var err = document.getElementById('sasDebtDelErr');
    var list = document.getElementById('sasDebtDelList');
    if (who) who.textContent = (row.name || row.id) + ' · ' + row.id;
    if (err) err.textContent = '';
    if (list) list.innerHTML = '<p class="sas-sync-note">' + <?php echo json_encode($lang === 'en' ? 'Loading…' : 'جاري التحميل…'); ?> + '</p>';
    if (modal) modal.classList.remove('hidden');
    postSas('sas_list_debts', { id: row.id }).then(function (d) {
      if (!list) return;
      if (!d || !d.ok) {
        list.innerHTML = '';
        if (err) err.textContent = (d && d.message) || <?php echo json_encode($lang === 'en' ? 'Failed' : 'فشل'); ?>;
        return;
      }
      if (d.local_id && row.tr) row.tr.setAttribute('data-local-id', String(d.local_id));
      paintRowDebtTotal(row.tr, d.debt, d.debt_text, d.local_id);
      var debts = (d && d.debts) ? d.debts : [];
      if (!debts.length) {
        list.innerHTML = '<p class="sas-sync-note">' + <?php echo json_encode($lang === 'en' ? 'No unpaid debts' : 'ماكو ديون غير مسددة'); ?> + '</p>';
        return;
      }
      list.innerHTML = '';
      debts.forEach(function (inv) {
        var rowEl = document.createElement('div');
        rowEl.style.cssText = 'display:flex;align-items:center;gap:8px;justify-content:space-between;padding:8px 0;border-bottom:1px solid #e2e8f0';
        var info = document.createElement('div');
        info.style.cssText = 'flex:1;min-width:0';
        info.innerHTML = '<strong></strong><div class="sas-sync-note" style="margin:2px 0 0"></div>';
        info.querySelector('strong').textContent = (inv.month_text || inv.month_label || '') + ' — ' + (inv.amount_text || inv.amount);
        info.querySelector('div').textContent = inv.notes || '';
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn ghost sm';
        btn.textContent = <?php echo json_encode($lang === 'en' ? 'Delete' : 'حذف'); ?>;
        btn.addEventListener('click', function () {
          if (!window.confirm(<?php echo json_encode($lang === 'en' ? 'Delete this debt? Logged in activity log.' : 'تحذف هذا الدين؟ الحركة تنحفظ بالسجل.'); ?>)) return;
          btn.disabled = true;
          postSas('sas_delete_debt', { id: row.id, invoice_id: String(inv.id) }).then(function (res) {
            if (!res || !res.ok) {
              btn.disabled = false;
              if (err) err.textContent = (res && res.message) || <?php echo json_encode($lang === 'en' ? 'Delete failed' : 'فشل الحذف'); ?>;
              return;
            }
            showAppToast((res && res.message) || <?php echo json_encode($lang === 'en' ? 'Debt deleted' : 'تم حذف الدين'); ?>, 'ok');
            paintRowDebtTotal(row.tr, res.debt, res.debt_text, res.local_id);
            openDebtDelModal(row);
          }).catch(function () {
            btn.disabled = false;
            if (err) err.textContent = <?php echo json_encode($lang === 'en' ? 'Network error' : 'فشل الاتصال'); ?>;
          });
        });
        rowEl.appendChild(info);
        rowEl.appendChild(btn);
        list.appendChild(rowEl);
      });
    }).catch(function () {
      if (list) list.innerHTML = '';
      if (err) err.textContent = <?php echo json_encode($lang === 'en' ? 'Network error' : 'فشل الاتصال'); ?>;
    });
  }
  function closeDebtDelModal() {
    var m = document.getElementById('sasDebtDelModal');
    if (m) m.classList.add('hidden');
  }
  document.querySelectorAll('#sasActModal input[name="sas_act_mode"]').forEach(function (el) {
    el.addEventListener('change', toggleActMode);
  });
  document.querySelectorAll('#sasActModal input[name="sas_pay_mode"]').forEach(function (el) {
    el.addEventListener('change', renderActDebts);
  });
  var actProf = document.getElementById('sasActProfile');
  if (actProf) {
    actProf.addEventListener('change', function () {
      if (!actUser) return;
      loadCards(actUser.id, actProf.value, selectedProfileName(actProf)).then(renderCards);
      if (window.syncActPriceAsk) window.syncActPriceAsk();
    });
  }
  var actWa = document.getElementById('sasActSendWa');
  if (actWa) {
    actWa.addEventListener('change', function () {
      actWa.dataset.userTouched = '1';
      syncActWa();
    });
  }
  var actPrint = document.getElementById('sasActPrint');
  if (actPrint) {
    applyActPrintPref();
    actPrint.addEventListener('change', function () {
      actPrint.dataset.userTouched = '1';
      saveActPrintPref(!!actPrint.checked);
    });
  }
  var actOld = document.getElementById('sasActOldDebts');
  if (actOld) {
    actOld.addEventListener('change', function () { actOld.dataset.userTouched = '1'; });
  }
  var actClose = document.getElementById('sasActClose');
  function closeActModal() {
    var m = document.getElementById('sasActModal');
    if (m && m.classList.contains('is-locking')) return;
    if (m) m.classList.add('hidden');
    if (typeof window.hideActFab === 'function') window.hideActFab();
  }
  if (actClose) actClose.addEventListener('click', closeActModal);
  var actModalEl = document.getElementById('sasActModal');
  if (actModalEl) {
    actModalEl.addEventListener('click', function (e) {
      if (e.target === actModalEl) closeActModal();
    });
  }
  var actCopy = document.getElementById('sasActCopy');
  if (actCopy) {
    actCopy.addEventListener('click', function () {
      var u = document.getElementById('sasActUser');
      var t = u ? String(u.textContent || '').replace(/^\s+|\s+$/g, '') : '';
      if (!t) return;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(t).then(function () {
          actCopy.textContent = '✓';
          setTimeout(function () { actCopy.textContent = '⧉'; }, 900);
        }).catch(function () {});
      } else {
        var ta = document.createElement('textarea');
        ta.value = t;
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); } catch (err) {}
        document.body.removeChild(ta);
        actCopy.textContent = '✓';
        setTimeout(function () { actCopy.textContent = '⧉'; }, 900);
      }
    });
  }
  var profClose = document.getElementById('sasProfClose');
  var profCancel = document.getElementById('sasProfCancel');
  function closeProfModal() {
    var m = document.getElementById('sasProfModal');
    if (m) m.classList.add('hidden');
  }
  if (profClose) profClose.addEventListener('click', closeProfModal);
  if (profCancel) profCancel.addEventListener('click', closeProfModal);
  var debtKindSel = document.getElementById('sasDebtKind');
  if (debtKindSel) debtKindSel.addEventListener('change', syncDebtKindUi);
  var debtAddClose = document.getElementById('sasDebtAddClose');
  var debtAddCancel = document.getElementById('sasDebtAddCancel');
  if (debtAddClose) debtAddClose.addEventListener('click', closeDebtAddModal);
  if (debtAddCancel) debtAddCancel.addEventListener('click', closeDebtAddModal);
  var debtAddModal = document.getElementById('sasDebtAddModal');
  if (debtAddModal) {
    debtAddModal.addEventListener('click', function (e) {
      if (e.target === debtAddModal) closeDebtAddModal();
    });
  }
  var debtAddSubmit = document.getElementById('sasDebtAddSubmit');
  if (debtAddSubmit) {
    debtAddSubmit.addEventListener('click', function () {
      if (!actUser) return;
      var err = document.getElementById('sasDebtAddErr');
      var kind = document.getElementById('sasDebtKind');
      var amount = document.getElementById('sasDebtAmount');
      var month = document.getElementById('sasDebtMonth');
      var notes = document.getElementById('sasDebtNotes');
      var wa = document.getElementById('sasDebtSendWa');
      if (err) err.textContent = '';
      var amt = amount ? Number(amount.value) : 0;
      if (!(amt > 0)) {
        if (err) err.textContent = <?php echo json_encode($lang === 'en' ? 'Enter amount' : 'أدخل المبلغ'); ?>;
        return;
      }
      debtAddSubmit.disabled = true;
      postSas('sas_add_debt', {
        id: actUser.id,
        debt_kind: kind ? kind.value : 'month',
        amount: String(amt),
        month_label: month ? month.value : '',
        notes: notes ? notes.value : '',
        send_whatsapp: (wa && wa.checked) ? '1' : '0'
      }).then(function (d) {
        debtAddSubmit.disabled = false;
        if (!d || !d.ok) {
          if (err) err.textContent = (d && d.message) || <?php echo json_encode($lang === 'en' ? 'Failed' : 'فشل'); ?>;
          return;
        }
        paintRowDebtTotal(actUser.tr, d.debt, d.debt_text, d.local_id);
        showAppToast((d && d.message) || <?php echo json_encode($lang === 'en' ? 'Debt added' : 'تمت إضافة الدين'); ?>, 'ok');
        closeDebtAddModal();
      }).catch(function () {
        debtAddSubmit.disabled = false;
        if (err) err.textContent = <?php echo json_encode($lang === 'en' ? 'Network error' : 'فشل الاتصال'); ?>;
      });
    });
  }
  var debtDelClose = document.getElementById('sasDebtDelClose');
  var debtDelCancel = document.getElementById('sasDebtDelCancel');
  if (debtDelClose) debtDelClose.addEventListener('click', closeDebtDelModal);
  if (debtDelCancel) debtDelCancel.addEventListener('click', closeDebtDelModal);
  var debtDelModal = document.getElementById('sasDebtDelModal');
  if (debtDelModal) {
    debtDelModal.addEventListener('click', function (e) {
      if (e.target === debtDelModal) closeDebtDelModal();
    });
  }
  var actSubmit = document.getElementById('sasActSubmit');
  if (actSubmit) {
    var actSubmitLabel = actSubmit.textContent;
    var actBusyText = <?php echo json_encode($lang === 'en' ? 'Activating…' : 'جاري التفعيل...'); ?>;
    function setActBusy(on) {
      var modal = document.getElementById('sasActModal');
      var lock = document.getElementById('sasActLock');
      on = !!on;
      if (modal) {
        if (on) modal.classList.add('is-locking');
        else modal.classList.remove('is-locking');
        modal.querySelectorAll('input, select, textarea, button').forEach(function (el) {
          el.disabled = on;
        });
      }
      actSubmit.disabled = on;
      if (actClose) actClose.disabled = on;
      if (on) {
        actSubmit.classList.add('is-busy', 'is-pressed');
        actSubmit.textContent = actSubmitLabel;
        if (lock) {
          lock.classList.remove('hidden');
          lock.setAttribute('aria-hidden', 'false');
        }
      } else {
        actSubmit.classList.remove('is-busy', 'is-pressed');
        actSubmit.textContent = actSubmitLabel;
        if (lock) {
          lock.classList.add('hidden');
          lock.setAttribute('aria-hidden', 'true');
        }
      }
    }
    function markActPressed() {
      actSubmit.classList.add('is-pressed');
    }
    function clearActPressed() {
      if (!actSubmit.classList.contains('is-busy')) {
        actSubmit.classList.remove('is-pressed');
      }
    }
    actSubmit.addEventListener('pointerdown', markActPressed);
    actSubmit.addEventListener('mousedown', markActPressed);
    actSubmit.addEventListener('pointerup', clearActPressed);
    actSubmit.addEventListener('mouseup', clearActPressed);
    actSubmit.addEventListener('pointerleave', clearActPressed);
    actSubmit.addEventListener('mouseleave', clearActPressed);
    var actFab = document.getElementById('sasActFab');
    var actFabConfirm = document.getElementById('sasActFabConfirm');
    function showActFab() {
      if (!actFab) return;
      // فوق نافذة التفعيل (النافذة على body بـ z-index أعلى من الطبقة القديمة)
      if (actFab.parentNode !== document.body) document.body.appendChild(actFab);
      actFab.hidden = false;
      actFab.removeAttribute('hidden');
      actFab.classList.remove('hidden');
      actFab.classList.add('is-on');
      actFab.setAttribute('aria-hidden', 'false');
      actFab.style.zIndex = '100020';
      // أعد تشغيل الأنيميشن كل مرة (إيموشن)
      if (actFabConfirm) {
        actFabConfirm.classList.remove('is-emo');
        void actFabConfirm.offsetWidth;
        actFabConfirm.classList.add('is-emo');
      }
    }
    function hideActFab() {
      if (!actFab) return;
      actFab.hidden = true;
      actFab.classList.add('hidden');
      actFab.classList.remove('is-on');
      actFab.setAttribute('aria-hidden', 'true');
    }
    window.hideActFab = hideActFab;
    if (actFab) {
      actFab.addEventListener('click', function (e) {
        if (e.target === actFab) hideActFab();
      });
    }
    function syncActPriceAsk() {
      var box = document.getElementById('sasActPriceBox');
      var inp = document.getElementById('sasActPrice');
      var sel = document.getElementById('sasActProfile');
      if (!box || !sel) return;
      box.hidden = true;
      if (inp) inp.value = '';
      var pid = sel.value || '0';
      var pname = selectedProfileName(sel) || '';
      if (!pname) return;
      fetch('sas.php?ajax=act_price&profile_id=' + encodeURIComponent(pid) + '&profile_name=' + encodeURIComponent(pname), { credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d || !d.ok || !d.ask) return;
          box.hidden = false;
        })
        .catch(function () {});
    }
    window.syncActPriceAsk = syncActPriceAsk;
    var actPriceSaved = false;
    function runActivateNow() {
      if (!actUser) return;
      var priceBox = document.getElementById('sasActPriceBox');
      var priceInp = document.getElementById('sasActPrice');
      var priceVal = priceInp ? parseFloat(priceInp.value) : 0;
      if (!actPriceSaved && priceBox && !priceBox.hidden && priceVal > 0) {
        var profileSel0 = document.getElementById('sasActProfile');
        actPriceSaved = true;
        postSas('sas_save_act_price', {
          profile_id: profileSel0 ? profileSel0.value : '0',
          profile_name: selectedProfileName(profileSel0),
          price: String(Math.round(priceVal))
        }).then(function () {
          actPriceSaved = false;
          runActivateNow();
        }).catch(function () {
          actPriceSaved = false;
          runActivateNow();
        });
        return;
      }
      actPriceSaved = false;
      hideActFab();
      var err = document.getElementById('sasActErr');
      if (err) err.textContent = '';
      var profileSel = document.getElementById('sasActProfile');
      var profileId = profileSel ? profileSel.value : actUser.profileId;
      var profileName = selectedProfileName(profileSel);
      var sendWa = document.getElementById('sasActSendWa');
      var sendOld = document.getElementById('sasActOldDebts');
      var payModeEl = document.querySelector('#sasActModal input[name="sas_pay_mode"]:checked');
      var actAmountNow = Math.round(Number(actBill.charge) || 0);
      var waFields = {
        send_whatsapp: (sendWa && sendWa.checked) ? '1' : '0',
        send_old_debts: (sendWa && sendWa.checked && sendOld && sendOld.checked) ? '1' : '0',
        pay_mode: (payModeEl && payModeEl.value === 'credit') ? 'credit' : 'cash'
      };
      var req;
      var pin = '';
      var actModeNow = currentActMode();
      var actName = actUser.username || actUser.id || '';
      hideActFab();
      var actModal = document.getElementById('sasActModal');
      var manualStart = !!(document.getElementById('sasActCardBox') && document.getElementById('sasActCardBox').classList.contains('is-manual') && actModeNow === 'card');
      if (actModal) {
        actModal.classList.remove('is-locking');
        if (!manualStart) actModal.classList.add('hidden');
      }
      paintActMark(actName, 'wait');
      if (actModeNow === 'credit' || actModeNow === 'reward') {
        var units = document.getElementById('sasActUnits');
        req = postSas(actModeNow === 'reward' ? 'sas_activate_reward' : 'sas_activate_credit', {
          id: actUser.id,
          profile_id: profileId,
          profile_name: profileName,
          units: units ? units.value : '1',
          send_whatsapp: waFields.send_whatsapp,
          send_old_debts: waFields.send_old_debts,
          pay_mode: waFields.pay_mode
        }, 120000, true);
      } else {
        var cardMeta = readActCardMeta();
        pin = cardMeta.pin;
        var cardId = cardMeta.cardId;
        var cardProfileId = cardMeta.cardProfileId;
        var manualPin = !!manualStart;
        if (!pin) {
          paintActMark(actName, '');
          if (actModal) actModal.classList.remove('hidden');
          if (manualPin) {
            setFtthPinStatus('bad', <?php echo json_encode($lang === 'en' ? 'Enter the card number' : 'ادخل رقم البطاقة'); ?>);
          }
          if (err) err.textContent = manualPin
            ? <?php echo json_encode($lang === 'en' ? 'Enter the card number' : 'ادخل رقم البطاقة'); ?>
            : <?php echo json_encode($lang === 'en' ? 'No unused cards' : 'لا يوجد كروت شاغرة'); ?>;
          return;
        }
        if (manualPin) {
          setFtthPinStatus('wait', <?php echo json_encode($lang === 'en' ? 'Checking card…' : 'جاري فحص البطاقة…'); ?>);
        }
        req = postSas('sas_activate_card', {
          id: actUser.id,
          pin: pin,
          card_id: cardId,
          profile_id: (cardProfileId && cardProfileId !== '0') ? cardProfileId : profileId,
          profile_name: profileName,
          send_whatsapp: waFields.send_whatsapp,
          send_old_debts: waFields.send_old_debts,
          pay_mode: waFields.pay_mode,
          ftth: (typeof isFtthActModal === 'function' && isFtthActModal()) ? '1' : '0'
        }, (typeof isFtthActModal === 'function' && isFtthActModal()) ? 120000 : 90000, true);
      }
      req.then(function (d) {
        if (d && Array.isArray(d.cards)) {
          cardsCacheAll = d.cards;
        }
        var manualPin = !!(document.getElementById('sasActCardBox') && document.getElementById('sasActCardBox').classList.contains('is-manual'));
        var ftthOn = isFtthActModal();
        if (!d || !d.ok) {
          paintActMark(actName, '');
          var failMsg = (d && d.message) || <?php echo json_encode($lang === 'en' ? 'Activate failed' : 'فشل التفعيل'); ?>;
          var lm = String(failMsg).toLowerCase();
          var kind = 'other';
          if (/403|401|forbidden|unauthorized|permission|صلاحية/.test(lm) || failMsg.indexOf('صلاحية') !== -1) kind = 'perm';
          else if (/already used|card used|used card|voucher used|pin used|كرت مستخدم|مستخدم مسبقا|البطاقة مستخدمة|الرقم مستخدم|مستعملة|تم استخدام/.test(lm)
            || /كرت مستخدم|مستخدم مسبقا|البطاقة مستخدمة|الرقم مستخدم|مستعملة|تم استخدام/.test(failMsg)) kind = 'used';
          else if (/invalid pin|wrong pin|pin invalid|غير صحيح|الرقم خطأ/.test(lm) || failMsg.indexOf('غير صحيح') !== -1 || failMsg.indexOf('الرقم خطأ') !== -1) kind = 'wrong';
          else if (lm.indexOf('invalid_profile') !== -1 || failMsg.indexOf('رفض باقة') !== -1) kind = 'profile';
          if (actModeNow === 'card' && pin && kind === 'used') {
            cardsCacheAll = (Array.isArray(cardsCacheAll) ? cardsCacheAll : []).filter(function (c) {
              return String((c && c.pin) || '') !== String(pin);
            });
            var profileSel2 = document.getElementById('sasActProfile');
            var pid2 = profileSel2 ? profileSel2.value : (actUser ? actUser.profileId : '0');
            var pname2 = selectedProfileName(profileSel2) || (actUser ? actUser.profileName : '') || '';
            if (!manualPin) renderCards(cardsForProfile(pid2, pname2));
          }
          if (manualPin) {
            failMsg = String(failMsg || '').replace(/ماكو/g, 'لا يوجد');
            if (kind === 'used') {
              failMsg = <?php echo json_encode($lang === 'en' ? 'Card already used' : 'الرقم مستخدم'); ?>;
            } else if (kind === 'wrong') {
              failMsg = <?php echo json_encode($lang === 'en' ? 'Wrong card number' : 'الرقم خطأ'); ?>;
            } else if (kind === 'perm') {
              failMsg = <?php echo json_encode($lang === 'en' ? 'This SAS account cannot activate cards' : 'لا يوجد صلاحية تفعيل في حساب SAS'); ?>;
            }
            var pinKeep = document.getElementById('sasActCardPin');
            if (kind === 'used' || kind === 'wrong') setFtthPinStatus('bad', '');
            else setFtthPinStatus('');
            setCardHintText('');
            if (pinKeep) {
              pinKeep.dataset.keep = '1';
              pinKeep.readOnly = false;
              pinKeep.classList.remove('is-ok');
              if (kind === 'used' || kind === 'wrong') pinKeep.classList.add('is-bad');
              else pinKeep.classList.remove('is-bad');
              setTimeout(function () {
                try {
                  pinKeep.focus();
                  if (kind === 'used' || kind === 'wrong') pinKeep.select();
                } catch (e1) {}
              }, 30);
            }
            if (actModal) actModal.classList.remove('hidden');
          } else if (kind === 'used') {
            failMsg = <?php echo json_encode($lang === 'en'
              ? 'That card was already used — next unused card selected. Try again.'
              : 'هذا الكرت صار مستخدم — تم اختيار الكرت التالي. حاول مرة ثانية.'); ?>;
          }
          if (err) err.textContent = '';
          showAppToast(failMsg, 'error');
          return;
        }
        if (manualPin) {
          setFtthPinStatus('ok', <?php echo json_encode($lang === 'en' ? 'Card accepted — activating' : 'البطاقة صحيحة — تم التفعيل'); ?>);
          setTimeout(function () {
            if (actModal) actModal.classList.add('hidden');
          }, 650);
        }
        var fromIdentity = String(window.__sasActFromIdentity || '');
        var printBox = document.getElementById('sasActPrint');
        var goDash = <?php echo json_encode(!isset($config['activate_after']) || $config['activate_after'] !== 'stay'); ?>;
        function absSlipUrl(url) {
          var s = String(url || '');
          if (/^https?:\/\//i.test(s)) return s;
          var base = location.href.replace(/[^\/]*$/, '');
          return base + s.replace(/^\//, '');
        }
        function silentPrintOnce(url) {
          if (!url || window.__slipPrinting) return;
          window.__slipPrinting = true;
          var iframe = document.createElement('iframe');
          iframe.setAttribute('aria-hidden', 'true');
          iframe.style.cssText = 'position:fixed;width:90mm;height:220mm;border:0;opacity:0.01;pointer-events:none;left:-4000px;top:0;background:#fff';
          var src = String(url);
          src += (src.indexOf('?') >= 0 ? '&' : '?') + 'print=1&once=1';
          iframe.src = src;
          document.body.appendChild(iframe);
          setTimeout(function () {
            try { if (iframe.parentNode) iframe.parentNode.removeChild(iframe); } catch (eRm) {}
            window.__slipPrinting = false;
          }, 12000);
        }
        function printSlipOnce(token, url) {
          if (!token && !url) return Promise.resolve('none');
          var rel = url || ('slip.php?k=' + encodeURIComponent(token || ''));
          var abs = absSlipUrl(rel);
          if (abs.indexOf('print=') < 0) {
            abs += (abs.indexOf('?') >= 0 ? '&' : '?') + 'print=1&agent=1';
          } else if (abs.indexOf('agent=1') < 0) {
            abs += '&agent=1';
          }
          return fetch('http://127.0.0.1:9240/print', {
            method: 'POST',
            mode: 'cors',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ url: abs })
          }).then(function (r) { return r.json(); }).then(function (j) {
            if (j && j.ok) {
              if (window.showCornerToast) {
                window.showCornerToast(<?php echo json_encode($lang === 'en' ? 'Printing on this computer' : 'تنطبع على طابعة هذا الجهاز'); ?>, 'ok');
              }
              return 'agent';
            }
            silentPrintOnce(rel);
            return 'browser';
          }).catch(function () {
            silentPrintOnce(rel);
            return 'browser';
          });
        }
        function goAfterAct(slipUrl, alreadyPrinted) {
          releaseActivatedRow(actName);
          if (fromIdentity && fromIdentity.toLowerCase() === String(actName || '').toLowerCase()) {
            window.__sasActFromIdentity = '';
            window.location.href = (window.sasUserHref ? window.sasUserHref(fromIdentity) : ('sas_user.php?u=' + encodeURIComponent(fromIdentity)));
            return;
          }
          var msg = alreadyPrinted
            ? <?php echo json_encode($lang === 'en' ? 'Activated' : 'تم التفعيل'); ?>
            : (slipUrl
              ? <?php echo json_encode($lang === 'en' ? 'Activated' : 'تم التفعيل'); ?>
              : <?php echo json_encode($lang === 'en' ? 'Activated' : 'تم التفعيل'); ?>);
          if (goDash) {
            var dest = 'index.php?activated=1';
            if (slipUrl && !alreadyPrinted) dest += '&slip=' + encodeURIComponent(slipUrl);
            setTimeout(function () { window.location.href = dest; }, 700);
            return;
          }
          if (window.showCornerToast) window.showCornerToast(msg, 'ok', (!alreadyPrinted && slipUrl) ? slipUrl : '');
        }
        var wantPrint = !!(printBox && printBox.checked);
        var wantSlip = ftthOn || wantPrint;
        if (wantSlip) {
          var fd = new FormData();
          fd.append('csrf', csrf);
          fd.append('action', 'issue');
          fd.append('username', (actUser && (actUser.username || actUser.id)) || actName);
          fd.append('name', (actUser && (actUser.name || actUser.display_name || actUser.fn || actUser.firstname)) || '');
          fd.append('phone', (actUser && actUser.phone) || '');
          fd.append('package', profileName || (actUser && actUser.profileName) || '');
          fd.append('amount', String(actAmountNow));
          fd.append('title', 'تفعيل');
          fetch('slip.php', { method: 'POST', credentials: 'same-origin', body: fd }).then(function (r) { return r.json(); }).then(function (j) {
            var slipUrl = (j && j.url) ? String(j.url) : '';
            var slipMatch = slipUrl.match(/slip\.php\?k=[a-f0-9]{16,64}/);
            var token = (j && j.token) ? String(j.token) : '';
            var href = slipMatch ? slipMatch[0] : '';
            if (wantPrint && (token || href)) {
              printSlipOnce(token, href).then(function (how) {
                if (how === 'browser') {
                  setTimeout(function () { goAfterAct(href, true); }, 2800);
                  return;
                }
                goAfterAct(href, true);
              });
              return;
            }
            goAfterAct(href, false);
          }).catch(function () { goAfterAct(''); });
          return;
        }
        goAfterAct('');
      }).catch(function () {
        var tries = 0;
        function failAct() {
          paintActMark(actName, '');
          var manualPin2 = !!(document.getElementById('sasActCardBox') && document.getElementById('sasActCardBox').classList.contains('is-manual'));
          var netMsg = <?php echo json_encode($lang === 'en' ? 'Activation timed out or network error — check SAS, money was NOT recorded if activate failed' : 'انتهت مهلة التفعيل أو فشل الاتصال — تحقق من الساس؛ المبلغ ما ينسجل إذا التفعيل فشل'); ?>;
          if (manualPin2) {
            setFtthPinStatus('');
            setCardHintText('');
            var pinEl2 = document.getElementById('sasActCardPin');
            if (pinEl2) pinEl2.readOnly = false;
            if (actModal) actModal.classList.remove('hidden');
          }
          if (err) err.textContent = '';
          showAppToast(netMsg, 'error');
        }
        function pollAct() {
          tries++;
          postSas('sas_activate_status', { id: actName }, 10000).then(function (st) {
            if (st && st.done) {
              paintActMark(actName, 'ok');
              showAppToast(<?php echo json_encode($lang === 'en' ? 'Activated' : 'تم التفعيل'); ?>, 'ok');
              return;
            }
            if (tries < 8) {
              setTimeout(pollAct, 1500);
              return;
            }
            failAct();
          }).catch(function () {
            if (tries < 8) {
              setTimeout(pollAct, 1500);
              return;
            }
            failAct();
          });
        }
        pollAct();
      });
    }
    actSubmit.addEventListener('click', function () {
      if (!actUser) return;
      var err = document.getElementById('sasActErr');
      if (err) err.textContent = '';
      if (currentActMode() === 'card') {
        var pinNow = readActCardPin();
        var box = document.getElementById('sasActCardBox');
        var manual = !!(box && box.classList.contains('is-manual'));
        if (!pinNow) {
          if (err) err.textContent = manual
            ? <?php echo json_encode($lang === 'en' ? 'Enter the card number' : 'ادخل رقم البطاقة'); ?>
            : <?php echo json_encode($lang === 'en' ? 'No unused cards' : 'لا يوجد كروت شاغرة'); ?>;
          if (manual) setFtthPinStatus('bad', err.textContent);
          return;
        }
        if (manual && isFtthActModal()) {
          runActivateNow();
          return;
        }
      }
      showActFab();
    });
    if (actFabConfirm) actFabConfirm.addEventListener('click', function (e) {
      e.stopPropagation();
      runActivateNow();
    });
    var actCardSwap = document.getElementById('sasActCardSwap');
    if (actCardSwap) {
      actCardSwap.addEventListener('click', function () {
        if (!isFtthActModal() || actCardSwap.classList.contains('is-forced')) return;
        ftthPreferManual = !ftthPreferManual;
        if (ftthPreferManual) {
          setFtthCardMode(true, { forced: false });
          setCardHintText(<?php echo json_encode($lang === 'en' ? 'Enter card number' : 'ادخل رقم البطاقة'); ?>);
        } else {
          setFtthCardMode(false, { forced: false });
          var n = 0;
          var selNow = document.getElementById('sasActCardSelect');
          if (selNow && selNow.options) n = selNow.options.length;
          setCardHintText(n + ' ' + <?php echo json_encode($lang === 'en' ? 'unused cards' : 'كروت متوفرة'); ?>);
        }
      });
    }
    var actPinEl = document.getElementById('sasActCardPin');
    var ftthPinTimer = null;
    var ftthPinBusy = false;
    function maybeAutoFtthPin() {
      if (!actUser || !isFtthActModal() || ftthPinBusy) return;
      var box = document.getElementById('sasActCardBox');
      if (!box || !box.classList.contains('is-manual') || !actPinEl) return;
      if (currentActMode() !== 'card') return;
      if (actPinEl.readOnly) return;
      var digits = String(actPinEl.value || '').replace(/\D+/g, '');
      if (digits !== actPinEl.value) actPinEl.value = digits;
      var need = expectedCardPinLen();
      if (digits.length < need) {
        setFtthPinStatus('');
        return;
      }
      if (digits.length > need) {
        actPinEl.value = digits.slice(0, need);
        digits = actPinEl.value;
      }
      ftthPinBusy = true;
      setFtthPinStatus('wait', <?php echo json_encode($lang === 'en' ? 'Checking card…' : 'جاري فحص البطاقة…'); ?>);
      try { runActivateNow(); } finally {
        setTimeout(function () { ftthPinBusy = false; }, 1800);
      }
    }
    if (actPinEl) {
      actPinEl.addEventListener('input', function () {
        delete actPinEl.dataset.keep;
        actPinEl.classList.remove('is-ok', 'is-bad');
        var digits = String(actPinEl.value || '').replace(/\D+/g, '');
        if (digits !== actPinEl.value) actPinEl.value = digits;
        if (ftthPinTimer) clearTimeout(ftthPinTimer);
        ftthPinTimer = setTimeout(maybeAutoFtthPin, 280);
      });
      actPinEl.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
          e.preventDefault();
          if (ftthPinTimer) clearTimeout(ftthPinTimer);
          maybeAutoFtthPin();
        }
      });
    }
    var actRefresh = document.getElementById('sasActRefresh');
    function setCardsLoad(on) {
      var modal = document.getElementById('sasActModal');
      var layer = document.getElementById('sasActCardsLoad');
      on = !!on;
      if (modal) modal.classList.toggle('is-cards-loading', on);
      if (layer) {
        if (on) {
          layer.removeAttribute('hidden');
          layer.setAttribute('aria-hidden', 'false');
        } else {
          layer.setAttribute('hidden', 'hidden');
          layer.setAttribute('aria-hidden', 'true');
        }
      }
      if (actRefresh) {
        actRefresh.disabled = on;
        actRefresh.classList.toggle('is-spin', on);
      }
    }
    if (actRefresh) {
      actRefresh.addEventListener('click', function () {
        if (!actUser || actRefresh.disabled) return;
        setCardsLoad(true);
        softRefreshCards(true).then(function () {
          return loadProfiles(actUser.provider || 'sas', actUser.companyId || 0);
        }).then(function (ps) {
          fillSelect(document.getElementById('sasActProfile'), ps, actUser.profileId, actUser.profileName || '');
          refreshActCardsIfOpen();
          setCardsLoad(false);
        }).catch(function () {
          refreshActCardsIfOpen();
          setCardsLoad(false);
        });
      });
    }
  }
  var profSubmit = document.getElementById('sasProfSubmit');
  if (profSubmit) {
    profSubmit.addEventListener('click', function () {
      if (!actUser) return;
      var sel = document.getElementById('sasProfSelect');
      var err = document.getElementById('sasProfErr');
      if (!sel || !sel.value) {
        if (err) err.textContent = <?php echo json_encode($lang === 'en' ? 'Select a profile' : 'اختر نوع الاشتراك'); ?>;
        return;
      }
      if (err) err.textContent = '';
      var idleLabel = profSubmit.textContent;
      profSubmit.disabled = true;
      profSubmit.setAttribute('aria-busy', 'true');
      profSubmit.textContent = <?php echo json_encode($lang === 'en' ? 'Saving…' : 'جاري التغيير…'); ?>;
      postSas('sas_change_profile', {
        id: actUser.id,
        profile_id: sel.value,
        profile_name: sel.selectedOptions[0] ? sel.selectedOptions[0].textContent : ''
      }).then(function (d) {
        if (!d || !d.ok) {
          profSubmit.disabled = false;
          profSubmit.removeAttribute('aria-busy');
          profSubmit.textContent = idleLabel;
          if (err) err.textContent = (d && d.message) || <?php echo json_encode($lang === 'en' ? 'Update failed' : 'فشل التغيير'); ?>;
          if (window.showCornerToast) {
            window.showCornerToast((d && d.message) || <?php echo json_encode($lang === 'en' ? 'Update failed' : 'فشل التغيير'); ?>, 'error');
          }
          return;
        }
        if (window.showCornerToast) {
          window.showCornerToast(<?php echo json_encode($lang === 'en' ? 'Package changed' : 'تم تغيير الباقة'); ?>, 'success');
        }
        var pkgName = sel.selectedOptions[0] ? sel.selectedOptions[0].textContent : '';
        var row = actUser && actUser.id ? document.querySelector('tr[data-id="' + String(actUser.id).replace(/"/g, '') + '"] .sas-pkg-open') : null;
        if (row && pkgName) row.textContent = pkgName;
        var closeBtn = document.getElementById('sasProfClose');
        if (closeBtn) closeBtn.click();
        setTimeout(function () { window.location.reload(); }, 700);
      }).catch(function () {
        profSubmit.disabled = false;
        profSubmit.removeAttribute('aria-busy');
        profSubmit.textContent = idleLabel;
        if (err) err.textContent = <?php echo json_encode($lang === 'en' ? 'Network error' : 'فشل الاتصال'); ?>;
        if (window.showCornerToast) {
          window.showCornerToast(<?php echo json_encode($lang === 'en' ? 'Network error' : 'فشل الاتصال'); ?>, 'error');
        }
      });
    });
  }
  function bindDrop(btnId, dropId) {
    var b = document.getElementById(btnId);
    var d = document.getElementById(dropId);
    if (!b || !d) return;
    b.addEventListener('click', function (e) {
      e.preventDefault();
      var open = d.classList.contains('hidden');
      closeMenus();
      if (open) placeMenu(d, b);
    });
  }
  bindDrop('colsToggleBtn', 'colsDropdown');
  bindDrop('filterToggleBtn', 'filterDropdown');
  bindDrop('pingModeBtn', 'pingModeDropdown');
  bindDrop('autoRefreshBtn', 'autoRefreshDropdown');
  document.addEventListener('click', function (e) {
    if (Date.now() < opsIgnoreCloseUntil) return;
    if (e.target.closest('.ops-dropdown') || e.target.closest('.tool-ico') || e.target.closest('#openOpsBtn')) return;
    closeMenus();
  });
  // بعد كلك يمين لا تغلق القائمة فوراً بأي حدث إغلاق متزامن
  document.addEventListener('contextmenu', function (e) {
    if (Date.now() < opsIgnoreCloseUntil) {
      if (e.target && e.target.closest && e.target.closest('#opsDropdown, .ops-dropdown')) {
        e.preventDefault();
      }
    }
  });

  var colsDrop = document.getElementById('colsDropdown');
  var colsSkipUntil = 0;
  var colsReady = false;
  function applyOrder() {
    var table = document.getElementById('subsTable');
    if (!table || !colOrder || !colOrder.length) return;
    var def = DEFAULT_COL_ORDER.join(',');
    if (colOrder.join(',') === def) return;
    var rows = table.querySelectorAll('tr');
    for (var i = 0; i < rows.length; i++) {
      var row = rows[i];
      if (!row.querySelector('.col-user') && !row.querySelector('.col-num')) continue;
      colOrder.forEach(function (col) {
        var cell = row.querySelector('.col-' + col);
        if (cell) row.appendChild(cell);
      });
    }
  }
  function syncMenuToOrder() {
    if (!colsDrop) return;
    colOrder.forEach(function (k) {
      var row = colsDrop.querySelector('[data-col-row="' + k + '"]');
      if (row) colsDrop.appendChild(row);
    });
  }
  function applyCols(skipOrder) {
    if (!colsDrop) return;
    if (!savedCols || typeof savedCols !== 'object') savedCols = {};
    var style = document.getElementById('sasColsStyle');
    if (!style) {
      style = document.createElement('style');
      style.id = 'sasColsStyle';
      document.head.appendChild(style);
    }
    var css = [];
    colsDrop.querySelectorAll('input[data-col]').forEach(function (inp) {
      var col = inp.getAttribute('data-col');
      if (!col) return;
      if (!colsReady && Object.prototype.hasOwnProperty.call(savedCols, col)) {
        inp.checked = !!savedCols[col];
      }
      var on = !!inp.checked;
      savedCols[col] = on;
      if (!on) {
        css.push('#subsTable .col-' + col + '{display:none!important}');
      }
    });
    style.textContent = css.join('');
    var subs = document.getElementById('subsTable');
    if (subs) subs.classList.toggle('ln-off', savedCols.ln === false);
    if (!skipOrder) applyOrder();
    if (typeof scheduleFitNames === 'function') scheduleFitNames();
    else if (typeof fitNameColumns === 'function') fitNameColumns();
  }
  function persistCols() {
    saveLocalCols();
    saveColOrder();
    try { localStorage.setItem('sas_refresh_sec_v1', String(refreshSec || 0)); } catch (e) {}
  }
  function moveCol(key, dir) {
    var i = colOrder.indexOf(key);
    if (i < 0) return;
    var j = i + dir;
    if (j < 0 || j >= colOrder.length) return;
    var tmp = colOrder[i];
    colOrder[i] = colOrder[j];
    colOrder[j] = tmp;
    syncMenuToOrder();
    applyOrder();
    persistCols();
  }
  if (colsDrop) {
    colsDrop.addEventListener('change', function (e) {
      var inp = e.target && e.target.closest ? e.target.closest('input[data-col]') : null;
      if (!inp) return;
      colsSkipUntil = Date.now() + 8000;
      applyCols(true);
      persistCols();
    });
    colsDrop.addEventListener('click', function (e) {
      var btn = e.target && e.target.closest ? e.target.closest('.cols-shift') : null;
      if (!btn) return;
      e.preventDefault();
      e.stopPropagation();
      var row = btn.closest('[data-col-row]');
      if (!row) return;
      moveCol(row.getAttribute('data-col-row'), parseInt(btn.getAttribute('data-dir'), 10) || 0);
    });
    var dragKey = '';
    colsDrop.addEventListener('dragstart', function (e) {
      var h = e.target && e.target.closest ? e.target.closest('.cols-handle') : null;
      if (!h) { e.preventDefault(); return; }
      var row = h.closest('[data-col-row]');
      if (!row) return;
      dragKey = row.getAttribute('data-col-row') || '';
      row.classList.add('is-drag');
      try { e.dataTransfer.setData('text/plain', dragKey); e.dataTransfer.effectAllowed = 'move'; } catch (err) {}
    });
    colsDrop.addEventListener('dragend', function () {
      colsDrop.querySelectorAll('.is-drag,.is-over').forEach(function (el) {
        el.classList.remove('is-drag');
        el.classList.remove('is-over');
      });
      dragKey = '';
    });
    colsDrop.addEventListener('dragover', function (e) {
      if (!dragKey) return;
      e.preventDefault();
      var row = e.target && e.target.closest ? e.target.closest('[data-col-row]') : null;
      colsDrop.querySelectorAll('.is-over').forEach(function (el) { el.classList.remove('is-over'); });
      if (row) row.classList.add('is-over');
    });
    colsDrop.addEventListener('drop', function (e) {
      e.preventDefault();
      var row = e.target && e.target.closest ? e.target.closest('[data-col-row]') : null;
      var from = dragKey;
      var to = row ? row.getAttribute('data-col-row') : '';
      colsDrop.querySelectorAll('.is-drag,.is-over').forEach(function (el) {
        el.classList.remove('is-drag');
        el.classList.remove('is-over');
      });
      dragKey = '';
      if (!from || !to || from === to) return;
      var fi = colOrder.indexOf(from);
      var ti = colOrder.indexOf(to);
      if (fi < 0 || ti < 0) return;
      colOrder.splice(fi, 1);
      colOrder.splice(ti, 0, from);
      colOrder = mergeColOrder(colOrder);
      syncMenuToOrder();
      applyOrder();
      persistCols();
    });
  }
  function tableIsBusy() {
    if (actModalOpen()) return true;
    if (!tbody) return false;
    return !!(tbody.querySelector('.editing') || tbody.querySelector('select') || tbody.querySelector('[contenteditable="true"]'));
  }
  function liveTableUrl() {
    var p = liveQs || {};
    var url = 'sas.php?ajax=live_table'
      + '&q=' + encodeURIComponent(p.q || '')
      + '&sub=' + encodeURIComponent(p.sub || '')
      + '&parent=' + encodeURIComponent(p.parent || '')
      + '&prof=' + encodeURIComponent(p.prof || '')
      + '&conn=' + encodeURIComponent(p.conn || '')
      + '&rent=' + encodeURIComponent(p.rent || '')
      + '&sort=' + encodeURIComponent(p.sort || 'name')
      + '&dir=' + encodeURIComponent(p.dir || 'asc')
      + '&page=' + encodeURIComponent(p.page || '1')
      + '&per_page=' + encodeURIComponent(p.per_page || '15');
    if (p.company) url += '&company=' + encodeURIComponent(p.company);
    return url;
  }
  function replaceTableHtml(html) {
    if (!tbody || !html) return;
    var wrap = document.querySelector('.sas-table-card .table-wrap');
    var y = window.pageYOffset || document.documentElement.scrollTop;
    var wrapTop = wrap ? wrap.scrollTop : 0;
    var wrapLeft = wrap ? wrap.scrollLeft : 0;
    var kept = {};
    var focusId = '';
    visibleChecks().forEach(function (c) {
      if (c.checked) kept[c.value] = 1;
    });
    var selRow = tbody.querySelector('tr.is-selected[data-id], tr[data-id] .sub-check:checked');
    if (selRow) {
      var trSel = selRow.closest ? selRow.closest('tr') : selRow;
      if (trSel && trSel.getAttribute) focusId = trSel.getAttribute('data-id') || '';
    }
    if (!focusId) {
      var firstChecked = tbody.querySelector('.sub-check:checked');
      if (firstChecked) focusId = firstChecked.value || '';
    }
    tbody.innerHTML = html;
    originalHtml = html;
    visibleChecks().forEach(function (c) { if (kept[c.value]) c.checked = true; });
    applyCols();
    fitNameColumns();
    syncBulk();
    if (wrap) {
      wrap.scrollTop = wrapTop;
      wrap.scrollLeft = wrapLeft;
    }
    if (window.scrollTo) window.scrollTo(0, y);
    if (focusId) {
      var keepTr = null;
      var allTr = tbody.querySelectorAll('tr[data-id]');
      for (var ki = 0; ki < allTr.length; ki++) {
        if (allTr[ki].getAttribute('data-id') === focusId) { keepTr = allTr[ki]; break; }
      }
      if (keepTr) keepTr.classList.add('is-selected');
    }
    repaintActMarks();
  }
  function setTableQuietBusy(on) {
    var card = document.querySelector('.sas-table-card');
    if (!card) return;
    if (on) card.classList.add('is-quiet-refresh');
    else card.classList.remove('is-quiet-refresh');
  }
  function setPingColumnByMode(mode) {
    var off = mode === 'off';
    try {
      if (off) document.body.classList.add('sub-ping-off');
      else document.body.classList.remove('sub-ping-off');
    } catch (ePing) {}
    // عند تشغيل البنك: أظهر عمود PING حتى لو كان مطفي بخيارات الأعمدة
    if (!off) {
      if (!savedCols || typeof savedCols !== 'object') savedCols = {};
      savedCols.ping = true;
      var pingInp = colsDrop ? colsDrop.querySelector('input[data-col="ping"]') : null;
      if (pingInp) pingInp.checked = true;
    }
    if (typeof applyCols === 'function') {
      try { applyCols(true); } catch (eCol) {}
    }
    if (!off) {
      try { persistCols(); } catch (ePersist) {}
    }
  }
  setPingColumnByMode(<?php echo json_encode($pingModeNow); ?>);
  var pingModeBox = document.getElementById('subPingMode');
  if (pingModeBox) {
    pingModeBox.addEventListener('click', function (e) {
      var btn = e.target && e.target.closest ? e.target.closest('[data-ping-mode]') : null;
      if (!btn || !pingModeBox.contains(btn)) return;
      var mode = btn.getAttribute('data-ping-mode') || 'off';
      e.preventDefault();
      e.stopPropagation();
      closeMenus();
      if (pingModeBox.getAttribute('data-locked') === '1' || btn.disabled) {
        if (window.showCornerToast) {
          window.showCornerToast(<?php echo json_encode($lang === 'en' ? 'Add a reseller first' : 'أضف رسلر أولاً'); ?>, 'error');
        }
        return;
      }
      if (pingModeBox.getAttribute('data-mode') === mode) {
        // حتى لو نفس الخيار: أعد الإظهار لأن لايف/الأعمدة قد تخفيه
        setPingColumnByMode(mode);
        return;
      }
      var prevMode = pingModeBox.getAttribute('data-mode') || 'off';
      var all = pingModeBox.querySelectorAll('[data-ping-mode]');
      for (var i = 0; i < all.length; i++) all[i].classList.remove('is-on');
      btn.classList.add('is-on');
      pingModeBox.setAttribute('data-mode', mode);
      setPingColumnByMode(mode);
      var pingIco = document.getElementById('pingModeBtn');
      if (pingIco) {
        if (mode === 'off') pingIco.classList.remove('is-on');
        else pingIco.classList.add('is-on');
        pingIco.title = (btn.textContent || '').replace(/\s+/g, ' ').trim();
      }
      var body = new FormData();
      body.append('csrf', csrf);
      body.append('action', 'sas_ping_mode');
      body.append('sub_ping_mode', mode);
      body.append('account_id', pingModeBox.getAttribute('data-account-id') || '0');
      body.append('company_id', <?php echo (int) $companyFilter; ?>);
      fetch('sas.php', { method: 'POST', credentials: 'same-origin', body: body })
        .then(function (r) { return r.json().catch(function () { return { ok: true }; }); })
        .then(function (d) {
          if (d && d.ok === false) {
            pingModeBox.setAttribute('data-mode', prevMode);
            setPingColumnByMode(prevMode);
            var prevBtn = pingModeBox.querySelector('[data-ping-mode="' + prevMode + '"]');
            var allB = pingModeBox.querySelectorAll('[data-ping-mode]');
            for (var j = 0; j < allB.length; j++) allB[j].classList.remove('is-on');
            if (prevBtn) prevBtn.classList.add('is-on');
            if (window.showCornerToast) {
              window.showCornerToast((d && d.message) || <?php echo json_encode($lang === 'en' ? 'Could not save ping mode' : 'ما انحفظ وضع البنك'); ?>, 'error');
            }
            if (window.appBusyDone) window.appBusyDone();
            return;
          }
          setPingColumnByMode(mode);
          // لايف: عبّئ البنك فوراً بدون انتظار رفرش الجدول
          try { if (typeof paintLiveOnline === 'function') paintLiveOnline(); } catch (e1) {}
          try { if (typeof pingVisibleNow === 'function') pingVisibleNow(); } catch (e2) {}
          function go(left) {
            if (liveBusy && left > 0) {
              setTimeout(function () { go(left - 1); }, 250);
              return;
            }
            refreshTableLive().then(function () {
              setPingColumnByMode(mode);
              try { if (typeof pingVisibleNow === 'function') pingVisibleNow(); } catch (e3) {}
              if (window.appBusyDone) window.appBusyDone();
            });
          }
          go(16);
        })
        .catch(function () { if (window.appBusyDone) window.appBusyDone(); });
    });
  }
  function chaseOnline() {
    [800, 2000, 4000, 7000].forEach(function (ms) {
      setTimeout(function () { paintLiveOnline(); }, ms);
    });
  }
  function visibleLiveNames() {
    var out = [];
    if (!tbody) return out;
    var rows = tbody.querySelectorAll('tr[data-id]');
    for (var i = 0; i < rows.length && out.length < 200; i++) {
      var id = rows[i].getAttribute('data-id') || '';
      if (id) out.push(id);
    }
    return out;
  }
  function escLive(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c];
    });
  }
  function paintIpCell(td, ip) {
    if (!td) return;
    var prev = td.getAttribute('data-ip') || '';
    if (prev === (ip || '') && td.getAttribute('data-ip') !== null) return;
    td.setAttribute('data-ip', ip || '');
    if (!ip) {
      td.textContent = '-';
      return;
    }
    var href = 'http://' + ip + '/';
    if (ip.indexOf(':') >= 0) href = 'http://[' + ip + ']/';
    td.innerHTML = '<span class="sas-ip-wrap"><button type="button" class="sas-user-copy" data-copy="'
      + escLive(ip) + '" title="IP">⧉</button><a class="sas-link sas-ip-link" href="'
      + escLive(href) + '" target="_blank" rel="noopener noreferrer">' + escLive(ip) + '</a></span>';
  }
  function paintStatusSquare(tr, on) {
    var sq = tr.querySelector('.status-sq');
    if (!sq) return;
    var enabled = tr.getAttribute('data-enabled') === '1';
    var active = tr.getAttribute('data-active') === '1';
    var cls = 'status-sq ';
    if (!enabled) cls += 'status-left';
    else if (on && active) cls += 'status-online';
    else if (on) cls += 'status-expired-online';
    else if (active) cls += 'status-active';
    else cls += 'status-expired';
    sq.className = cls;
  }
  var liveOnlineBusy = false;
  function paintLiveOnline() {
    if (liveOnlineBusy || tableIsBusy() || document.hidden) return;
    var names = visibleLiveNames();
    if (!names.length) return;
    liveOnlineBusy = true;
    fetch('sas.php?ajax=live_online&users=' + encodeURIComponent(names.join(',')), {
      credentials: 'same-origin',
      cache: 'no-store'
    })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        liveOnlineBusy = false;
        if (!d || !d.ok || !d.rows || tableIsBusy()) return;
        Object.keys(d.rows).forEach(function (name) {
          var info = d.rows[name] || {};
          var tr = null;
          var all = tbody.querySelectorAll('tr[data-id]');
          for (var ri = 0; ri < all.length; ri++) {
            if (all[ri].getAttribute('data-id') === name) { tr = all[ri]; break; }
          }
          if (!tr || tr.querySelector('.editing') || tr.querySelector('[contenteditable="true"]')) return;
          var on = info.on ? '1' : '0';
          tr.setAttribute('data-online', on);
          paintStatusSquare(tr, info.on ? 1 : 0);
          paintIpCell(tr.querySelector('.col-ip'), info.ip || '');
          var macCell = tr.querySelector('.col-mac');
          if (macCell) {
            var mac = info.mac || '';
            if ((macCell.getAttribute('data-mac') || '') !== mac) {
              macCell.setAttribute('data-mac', mac);
              macCell.textContent = mac || '—';
            }
            macCell.title = info.on
              ? <?php echo json_encode($lang === 'en' ? 'Connected MAC' : 'ماك الاتصال الحالي'); ?>
              : <?php echo json_encode($lang === 'en' ? 'Last MAC' : 'آخر ماك'); ?>;
          }
          var trafCell = tr.querySelector('.col-traf');
          if (trafCell && info.traf && trafCell.textContent !== info.traf) trafCell.textContent = info.traf;
          paintPingCell(tr, info);
          paintUptime(tr, info);
        });
      })
      .catch(function () { liveOnlineBusy = false; });
  }
  function paintUptime(tr, info) {
    if (!tr) return;
    var cell = tr.querySelector('.col-uptime');
    if (!cell) return;
    var txt = (info && info.on && info.up) ? String(info.up) : '—';
    if (cell.textContent !== txt) cell.textContent = txt;
  }
  function paintPingCell(tr, info) {
    if (!tr || !info || !info.on) return;
    var cell = tr.querySelector('.col-ping');
    if (!cell) return;
    if (info.ping_na) {
      if (cell.getAttribute('data-ping') === 'na') return;
      cell.setAttribute('data-ping', 'na');
      cell.innerHTML = '<span class="sub-ping-na" dir="ltr">N/A</span>';
      return;
    }
    var ms = parseInt(info.ping, 10) || 0;
    if (ms <= 0) return;
    if (cell.getAttribute('data-ping') === String(ms)) return;
    var tone = ms <= 80 ? '' : (ms <= 180 ? ' is-mid' : ' is-slow');
    cell.setAttribute('data-ping', String(ms));
    cell.innerHTML = '<span class="sub-ping' + tone + '" dir="ltr">' + ms + '<small>ms</small></span>';
  }
  function refreshTableLive() {
    if (liveBusy || liveSearchBusy || tableIsBusy() || document.hidden) return Promise.resolve(null);
    if (Date.now() < colsSkipUntil) return Promise.resolve(null);
    var typed = filter ? filter.value.trim() : '';
    var locked = String((liveQs && liveQs.q) || '');
    // أثناء الكتابة بالبحث الحي لا تستبدل الجدول بتحديث الأونلاين
    if (typed !== locked) return Promise.resolve(null);
    liveBusy = true;
    return fetch(liveTableUrl(), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        liveBusy = false;
        if (filter && filter.value.trim() !== String((liveQs && liveQs.q) || '')) return null;
        if (d && d.ok && d.html && !tableIsBusy()) replaceTableHtml(d.html);
        return d;
      })
      .catch(function () { liveBusy = false; return null; });
  }
  function applyAutoRefresh(sec, skipSave) {
    refreshSec = parseInt(sec, 10);
    if (isNaN(refreshSec) || refreshSec < 0) refreshSec = 0;
    var isLive = refreshSec === 2;
    if (refreshTimer) { clearInterval(refreshTimer); refreshTimer = null; }
    var autoBtn = document.getElementById('autoRefreshBtn');
    if (autoBtn) {
      autoBtn.classList.toggle('is-on', refreshSec > 0);
      autoBtn.classList.toggle('is-live', isLive);
    }
    var autoDrop = document.getElementById('autoRefreshDropdown');
    if (autoDrop) {
      Array.prototype.slice.call(autoDrop.querySelectorAll('[data-refresh]')).forEach(function (b) {
        b.classList.toggle('is-on', String(b.getAttribute('data-refresh')) === String(refreshSec));
      });
    }
    // لايف (2ث): حدّث الجدول كل ثانيتين + البنك للأونلاين
    if (refreshSec === 2) {
      refreshTimer = setInterval(function () {
        refreshTableLive();
        try { if (typeof paintLiveOnline === 'function') paintLiveOnline(); } catch (eL) {}
        try { if (typeof pingVisibleNow === 'function') pingVisibleNow(); } catch (eP) {}
      }, 2000);
    } else if (refreshSec > 2) {
      refreshTimer = setInterval(refreshTableLive, refreshSec * 1000);
    }
    if (!skipSave) {
      persistCols();
      // احفظ على السيرفر حتى يثبت لايف بعد الرفرش
      try {
        var body = new FormData();
        body.append('csrf', csrf);
        body.append('action', 'sas_save_cols');
        body.append('cols', JSON.stringify(savedCols || {}));
        body.append('refresh_sec', String(refreshSec));
        fetch('sas.php', { method: 'POST', credentials: 'same-origin', body: body }).catch(function () {});
      } catch (eSave) {}
    }
  }
  function nameLen(s) {
    s = String(s || '');
    return (typeof Array.from === 'function') ? Array.from(s).length : s.length;
  }
  function nameSlice(s, n) {
    s = String(s || '');
    if (typeof Array.from === 'function') {
      var a = Array.from(s);
      return a.length <= n ? s : a.slice(0, n).join('');
    }
    return s.length <= n ? s : s.slice(0, n);
  }
  function tableOverflows() {
    var wrap = document.querySelector('.sas-radius-page .table-wrap');
    var table = document.getElementById('subsTable');
    if (!wrap || !table) return false;
    return table.scrollWidth > (wrap.clientWidth + 2);
  }
  function fitNameColumns() {
    var table = document.getElementById('subsTable');
    if (!table) return;
    var fnNodes = table.querySelectorAll('td.col-fn .sas-fn-text');
    var fnRest = table.querySelectorAll('td.col-fn .sas-fn-rest');
    var lnNodes = table.querySelectorAll('td.col-ln .cell-edit');
    var userNodes = table.querySelectorAll('td.col-user a.sas-user-text');
    function fullOf(el) {
      var full = el.getAttribute('data-full');
      if (full == null || full === '') {
        full = (el.textContent || '').replace(/^\s+/, '');
        el.setAttribute('data-full', full);
      }
      return full;
    }
    function applyCompact() {
      table.classList.remove('names-wide');
      var i, full;
      for (i = 0; i < lnNodes.length; i++) {
        full = fullOf(lnNodes[i]);
        if (full === '' || full === '-') { lnNodes[i].textContent = full || '-'; continue; }
        lnNodes[i].textContent = nameLen(full) > 10 ? nameSlice(full, 10) : full;
      }
      for (i = 0; i < fnRest.length; i++) {
        full = fullOf(fnRest[i]);
        fnRest[i].textContent = full ? (' ' + (nameLen(full) > 10 ? nameSlice(full, 10) : full)) : '';
      }
      for (i = 0; i < fnNodes.length; i++) {
        full = fullOf(fnNodes[i]);
        if (full === '' || full === '-') { fnNodes[i].textContent = full || '-'; continue; }
        fnNodes[i].textContent = nameLen(full) > 25 ? nameSlice(full, 25) : full;
      }
      for (i = 0; i < userNodes.length; i++) {
        full = fullOf(userNodes[i]);
        if (full === '') continue;
        userNodes[i].textContent = nameLen(full) > 25 ? nameSlice(full, 25) : full;
      }
    }
    function applyWide() {
      var i, full;
      for (i = 0; i < fnNodes.length; i++) {
        full = fullOf(fnNodes[i]);
        fnNodes[i].textContent = full;
      }
      for (i = 0; i < fnRest.length; i++) {
        full = fullOf(fnRest[i]);
        fnRest[i].textContent = full ? (' ' + full) : '';
      }
      for (i = 0; i < lnNodes.length; i++) {
        full = fullOf(lnNodes[i]);
        lnNodes[i].textContent = full || '-';
      }
      for (i = 0; i < userNodes.length; i++) {
        full = fullOf(userNodes[i]);
        userNodes[i].textContent = full;
      }
      table.classList.add('names-wide');
    }
    applyCompact();
    applyWide();
    if (tableOverflows()) {
      applyCompact();
    }
  }
  var fitNameTimer = null;
  function scheduleFitNames() {
    if (fitNameTimer) clearTimeout(fitNameTimer);
    fitNameTimer = setTimeout(function () { fitNameColumns(); }, 60);
  }
  window.addEventListener('resize', scheduleFitNames);
  syncMenuToOrder();
  applyCols();
  fitNameColumns();
  colsReady = true;
  persistCols();
  var autoRefreshDrop = document.getElementById('autoRefreshDropdown');
  if (autoRefreshDrop) {
    autoRefreshDrop.addEventListener('click', function (e) {
      var b = e.target && e.target.closest ? e.target.closest('[data-refresh]') : null;
      if (!b) return;
      e.preventDefault();
      applyAutoRefresh(b.getAttribute('data-refresh'));
      closeMenus();
    });
  }
  applyAutoRefresh(refreshSec, true);
  // أول رسم من الكاش، وبعدها الاتصال والايبي والماك يتحدثون بصمت بدون سبنر وبدون ضباب
  setTimeout(function () { paintLiveOnline(); }, 400);
  setInterval(function () { paintLiveOnline(); }, 2000);
  var pingVisibleBusy = false;
  function pingVisibleNow() {
    if (pingVisibleBusy || document.hidden || tableIsBusy()) return;
    var names = [];
    var rows = document.querySelectorAll('#subsTable tbody tr[data-online="1"]');
    for (var i = 0; i < rows.length && names.length < 40; i++) {
      var id = rows[i].getAttribute('data-id') || '';
      if (id) names.push(id);
    }
    if (!names.length) return;
    pingVisibleBusy = true;
    fetch('sas.php?ajax=ping_visible&users=' + encodeURIComponent(names.join(',')), {
      credentials: 'same-origin',
      cache: 'no-store'
    })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        pingVisibleBusy = false;
        if (!d || !d.ok || !d.rows || tableIsBusy()) return;
        Object.keys(d.rows).forEach(function (name) {
          var info = d.rows[name] || {};
          var tr = null;
          var all = tbody.querySelectorAll('tr[data-id]');
          for (var ri = 0; ri < all.length; ri++) {
            if (all[ri].getAttribute('data-id') === name) { tr = all[ri]; break; }
          }
          if (!tr || tr.querySelector('.editing') || tr.querySelector('[contenteditable="true"]')) return;
          var on = info.on ? '1' : '0';
          tr.setAttribute('data-online', on);
          paintStatusSquare(tr, info.on ? 1 : 0);
          paintIpCell(tr.querySelector('.col-ip'), info.ip || '');
          var macCell = tr.querySelector('.col-mac');
          if (macCell) {
            var mac = info.mac || '';
            if ((macCell.getAttribute('data-mac') || '') !== mac) {
              macCell.setAttribute('data-mac', mac);
              macCell.textContent = mac || '—';
            }
          }
          var trafCell = tr.querySelector('.col-traf');
          if (trafCell && info.traf && trafCell.textContent !== info.traf) trafCell.textContent = info.traf;
          var pingCell = tr.querySelector('.col-ping');
          if (pingCell) pingCell.removeAttribute('data-ping');
          paintPingCell(tr, info);
        });
      })
      .catch(function () { pingVisibleBusy = false; });
  }
  setTimeout(pingVisibleNow, 800);
  setInterval(pingVisibleNow, 3000);

  function setFoundCount(n, searching) {
    if (!foundLabel || !foundTxt) return;
    if (syncUiOn) return;
    if (foundRing) foundRing.hidden = true;
    foundLabel.classList.remove('is-syncing');
    if (searching) {
      foundTxt.textContent = searchingLabel;
      return;
    }
    if (n === null || n === undefined) {
      foundTxt.textContent = foundLabelBase;
      return;
    }
    foundTxt.textContent = String(foundLabelTpl).replace('{n}', String(n));
    foundLabelBase = foundTxt.textContent;
    totalCount = parseInt(n, 10) || totalCount;
  }
  function showSyncRing(cur, all) {
    syncUiOn = true;
    if (foundLabel) foundLabel.classList.add('is-syncing');
    if (foundRing) foundRing.hidden = false;
    if (foundTxt) foundTxt.textContent = String(cur || 0);
    if (foundRingFill) {
      var pct = (all > 0) ? Math.max(4, Math.min(96, Math.round((cur / all) * 100))) : 0;
      if (all > 0) {
        foundRingFill.classList.add('is-prog');
        foundRingFill.style.strokeDashoffset = String(100 - pct);
      } else {
        foundRingFill.classList.remove('is-prog');
        foundRingFill.style.strokeDashoffset = '';
      }
    }
  }
  function hideSyncRing(finalCount) {
    syncUiOn = false;
    if (foundLabel) foundLabel.classList.remove('is-syncing');
    if (foundRing) foundRing.hidden = true;
    if (foundRingFill) {
      foundRingFill.classList.remove('is-prog');
      foundRingFill.style.strokeDashoffset = '';
    }
    if (finalCount != null && finalCount !== '') {
      setFoundCount(finalCount, false);
    } else if (foundTxt) {
      foundTxt.textContent = foundLabelBase || String(foundLabelTpl).replace('{n}', String(totalCount || 0));
    }
  }

  var actMarks = {};
  var actWaitLabel = <?php echo json_encode($lang === 'en' ? 'Activating…' : 'جاري التفعيل'); ?>;
  function rowByUser(username) {
    if (!tbody || !username) return null;
    var want = String(username || '').toLowerCase();
    var rows = tbody.querySelectorAll('tr[data-id]');
    for (var i = 0; i < rows.length; i++) {
      var id = String(rows[i].getAttribute('data-id') || '').toLowerCase();
      var un = String(rows[i].getAttribute('data-username') || '').toLowerCase();
      if (id === want || un === want) return rows[i];
    }
    return null;
  }
  function paintActMark(username, state) {
    username = String(username || '');
    if (!username) return;
    if (state) actMarks[username] = state;
    else delete actMarks[username];
    var tr = rowByUser(username);
    if (!tr) return;
    var host = tr.querySelector('.status-cell') || tr.querySelector('.sas-fn-wrap') || tr.querySelector('.col-user');
    if (!host) return;
    try { tr.scrollIntoView({ block: 'center' }); } catch (eScroll) {}
    var mark = host.querySelector('.sub-act-mark');
    if (!state) {
      if (mark && mark.parentNode) mark.parentNode.removeChild(mark);
      return;
    }
    if (!mark) {
      mark = document.createElement('span');
      host.appendChild(mark);
    }
    if (state === 'ok') {
      mark.className = 'sub-act-mark is-ok';
      mark.innerHTML = '<span class="sub-act-check" aria-hidden="true">✓</span>';
      return;
    }
    mark.className = 'sub-act-mark is-wait';
    mark.innerHTML = '<span class="sub-act-spin"></span>';
  }
  function releaseActivatedRow(username) {
    var tr = rowByUser(username);
    var onExpired = String((liveQs && liveQs.sub) || '') === 'expired';
    paintActMark(username, 'ok');
    if (onExpired && tr) {
      tr.classList.add('is-act-bye');
      setTimeout(function () {
        tr.classList.add('is-act-out');
        setTimeout(function () {
          if (tr.parentNode) tr.parentNode.removeChild(tr);
          delete actMarks[username];
          refreshTableLive();
        }, 540);
      }, 380);
      return;
    }
    setTimeout(function () { refreshTableLive(); }, 500);
  }
  function repaintActMarks() {
    Object.keys(actMarks).forEach(function (username) {
      paintActMark(username, actMarks[username]);
    });
  }
  function applyLiveRows(html, count) {
    if (!tbody || html == null || html === '') return;
    tbody.innerHTML = html;
    syncBulk();
    applyCols(true);
    if (colOrder.join(',') !== DEFAULT_COL_ORDER.join(',')) {
      if (window.requestAnimationFrame) {
        window.requestAnimationFrame(function () { applyOrder(); });
      } else {
        applyOrder();
      }
    }
    setFoundCount(typeof count === 'number' ? count : null, false);
    repaintActMarks();
  }

  function liveSearch(force) {
    if (!filter || !tbody) return;
    var q = filter.value.trim();
    if (liveSearchAbort && liveSearchAbort.abort) {
      try { liveSearchAbort.abort(); } catch (e) {}
    }
    if (q === '') {
      liveSearchBusy = false;
      if (pager) pager.style.display = '';
      setFoundCount(null, false);
      // أعد الجدول من السيرفر (مو من لقطة قديمة)
      if (liveQs) liveQs.q = '';
      refreshTableLive();
      return;
    }
    if (pager) pager.style.display = 'none';
    liveSearchBusy = true;
    setFoundCount(0, true);
    var seq = ++liveSearchSeq;
    var ctrl = null;
    if (typeof AbortController !== 'undefined') {
      ctrl = new AbortController();
      liveSearchAbort = ctrl;
    }
    var url = 'sas.php?live=1&q=' + encodeURIComponent(q)
      + '&sub=' + encodeURIComponent(<?php echo json_encode($subFilter); ?>)
      + '&parent=' + encodeURIComponent(<?php echo json_encode($parentFilter); ?>)
      + '&subs=' + encodeURIComponent(<?php echo $withSubs ? '1' : '0'; ?>)
      + '&prof=' + encodeURIComponent(<?php echo json_encode($profFilter); ?>)
      + '&conn=' + encodeURIComponent(<?php echo json_encode($connFilter); ?>)
      + '&rent=' + encodeURIComponent(<?php echo json_encode($rentFilter); ?>);
    <?php if ($companyFilter > 0): ?>
    url += '&company=' + encodeURIComponent(<?php echo json_encode((string) $companyFilter); ?>);
    <?php endif; ?>
    fetch(url, {
      credentials: 'same-origin',
      signal: ctrl ? ctrl.signal : undefined,
      cache: 'no-store'
    })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (seq !== liveSearchSeq) return;
        if (filter && filter.value.trim() !== q) return;
        liveSearchBusy = false;
        if (d && typeof d.html === 'string') {
          applyLiveRows(d.html, typeof d.count === 'number' ? d.count : null);
        } else if (force) {
          applyLiveRows('<tr><td colspan="21">' + noMatchLabel + '</td></tr>', 0);
        }
      })
      .catch(function (err) {
        if (err && err.name === 'AbortError') return;
        if (seq !== liveSearchSeq) return;
        liveSearchBusy = false;
        setFoundCount(null, false);
      });
  }

  function scheduleLiveSearch() {
    clearTimeout(liveTimer);
    liveTimer = setTimeout(function () { liveSearch(false); }, 70);
  }

  if (filter) {
    filter.addEventListener('input', scheduleLiveSearch);
    filter.addEventListener('keyup', function (e) {
      if (e.key === 'Enter') return;
      scheduleLiveSearch();
    });
    filter.addEventListener('search', function () { liveSearch(true); });
    filter.addEventListener('compositionend', scheduleLiveSearch);
  }
  if (searchForm) {
    searchForm.addEventListener('submit', function (e) {
      e.preventDefault();
      clearTimeout(liveTimer);
      liveSearch(true);
    });
  }

  function showSyncNote(text) {
    var btn = document.getElementById('refreshTableBtn');
    var hint = document.getElementById('sasRefreshHint');
    if (btn && text) btn.title = text;
    if (hint) hint.textContent = '';
    if (text && !syncUiOn && window.showCornerToast) {
      var isProg = text.indexOf('جاري') === 0 || text.indexOf('Loading') === 0;
      if (!isProg) window.showCornerToast(text, 'error');
    }
  }
  var offlineBannerText = <?php echo json_encode($lang === 'en'
      ? 'No connection to SAS — showing stored offline snapshot. Sync will resume automatically when SAS is back.'
      : 'ماكو اتصال بالساس — البيانات مخزّنة أوف لاين (لقطة محلية). عند رجوع الساس تبدأ المزامنة تلقائياً.'); ?>;
  var sasKnownOnline = <?php echo !empty($sasKnownOnline) ? 'true' : 'false'; ?>;
  function setOfflineBanner(on) {
    // بانر الصفحة مكرر مع توست الساس اللاصق — لا نظهره من الرفرش
    var b = document.getElementById('sasOfflineBanner');
    if (!b) return;
    b.hidden = true;
  }
  function showSyncOkBanner() {
    // المزامنة تتم بالخفاء — بدون توست «تمت المزامنة بنجاح»
    if (!sasReadyJs) return;
    setOfflineBanner(false);
  }
  var toastEl = document.getElementById('sasSyncOkBanner');
  if (toastEl) {
    toastEl.hidden = true;
    toastEl.addEventListener('click', function () {
      toastEl.hidden = true;
      if (window._sasToastT) clearTimeout(window._sasToastT);
    });
  }
  try {
    var flashRaw = sessionStorage.getItem('sas_flash');
    if (flashRaw) {
      sessionStorage.removeItem('sas_flash');
      var flashObj = JSON.parse(flashRaw);
      if (flashObj && flashObj.t) {
        showAppToast(flashObj.t, flashObj.k === 'error' ? 'error' : 'ok');
      }
    }
    sessionStorage.removeItem('sas_sync_ok');
  } catch (e) {}
  function markSyncOkAndReload() {
    showSyncOkBanner();
    liveBusy = false;
    liveSearchBusy = false;
    refreshTableLive().then(function (d) {
      if (!d || !d.html) {
        try { window.location.reload(); } catch (eR) {}
      }
    });
  }
  function parseSyncRes(r) {
    return r.text().then(function (t) {
      try {
        return JSON.parse(t);
      } catch (err) {
        return { ok: false, mode: 'error', last_error: (t || ('HTTP ' + r.status)).replace(/<[^>]+>/g, ' ').substring(0, 240) };
      }
    });
  }
  function visibleUserNames(expiredFirst) {
    var yellow = [];
    var rest = [];
    var rows = document.querySelectorAll('#subsTable tbody tr[data-id]');
    Array.prototype.forEach.call(rows, function (tr) {
      var id = (tr.getAttribute('data-id') || '').trim();
      if (!id) return;
      if (tr.classList.contains('row-status-expired')) yellow.push(id);
      else rest.push(id);
    });
    var list = expiredFirst ? yellow.concat(rest) : rest.concat(yellow);
    return list.slice(0, 25).join(',');
  }
  var outsideBusy = false;
  function pullOutsideExpire() {
    if (!sasReadyJs || outsideBusy || tableIsBusy()) return;
    var names = visibleUserNames(true);
    if (!names) return;
    var yellowOnly = [];
    document.querySelectorAll('#subsTable tbody tr.row-status-expired[data-id]').forEach(function (tr) {
      var id = (tr.getAttribute('data-id') || '').trim();
      if (id) yellowOnly.push(id);
    });
    if (!yellowOnly.length) return;
    outsideBusy = true;
    fetch('sas.php?ajax=refresh_now&users=' + encodeURIComponent(yellowOnly.slice(0, 25).join(',')), { credentials: 'same-origin' })
      .then(parseSyncRes)
      .then(function (d) {
        outsideBusy = false;
        if (d && d.ok) refreshTableLive();
      })
      .catch(function () { outsideBusy = false; });
  }
  setInterval(pullOutsideExpire, 120000);
  setTimeout(pullOutsideExpire, 20000);
  function runQuickRefresh() {
    var q = filter ? filter.value.trim() : '';
    var names = visibleUserNames(true);
    setTableQuietBusy(true);
    liveBusy = false;
    liveSearchBusy = false;
    // سحب هادئ: حتى لو الساس فشل نحدّث الجدول من الكاش المحلي بدون بنرات/توست
    var pull = sasReadyJs
      ? fetch('sas.php?ajax=refresh_now&quiet=1&q=' + encodeURIComponent(q) + '&users=' + encodeURIComponent(names), { credentials: 'same-origin' })
          .then(parseSyncRes)
          .catch(function () { return { ok: true, mode: 'local' }; })
      : Promise.resolve({ ok: true, mode: 'local' });
    return pull.then(function () {
      return refreshTableLive().then(function (live) {
        setTableQuietBusy(false);
        return live;
      }).catch(function () {
        setTableQuietBusy(false);
        return null;
      });
    });
  }
  var syncQuiet = false;
  var autoSyncBusy = false;
  function toastWithdrawn(d) {
    var list = (d && d.withdrawn && d.withdrawn.length) ? d.withdrawn : [];
    if (!list.length) return;
    var msg;
    if (list.length === 1) {
      msg = list[0].summary || (<?php echo json_encode($lang === 'en' ? 'User was pulled: ' : 'تم سحب اليوزر: '); ?> + (list[0].username || ''));
    } else {
      msg = <?php echo json_encode($lang === 'en' ? 'Pulled users: ' : 'تم سحب مشتركين: '); ?>
        + list.length
        + ' — '
        + (list[0].username || '');
    }
    rememberActFlash(msg, 'ok');
    if (window.showCornerToast) window.showCornerToast(msg, 'ok');
    else showAppToast(msg, 'ok');
  }
  function runSync(reset) {
    var url = 'sas.php?ajax=pull&force=1' + (reset ? '&reset=1' : '');
    return fetch(url, { credentials: 'same-origin' }).then(parseSyncRes).then(function (d) {
      if (!d) return d;
      if (d.last_error && !d.ok) {
        setOfflineBanner(true);
        hideSyncRing(null);
        if (!syncQuiet) showSyncNote(d.last_error);
        if (window.appBusyDone) window.appBusyDone('sync');
        return d;
      }
      if (d.mode === 'progress') {
        if (!syncQuiet) showSyncRing(d.count || 0, d.expected || 0);
        return runSync(false);
      }
      // حتى بالمزامنة الهادئة: أظهر توست إذا انسحب يوزر
      toastWithdrawn(d);
      if (sasReadyJs && d.ok && (d.mode === 'synced' || d.mode === 'cache') && (d.count > 0 || d.mode === 'cache')) {
        hideSyncRing(d.count || totalCount);
        if (syncQuiet) {
          refreshTableLive();
        } else {
          markSyncOkAndReload();
        }
      } else if (sasReadyJs && d.ok && d.mode === 'synced' && d.count === 0) {
        hideSyncRing(0);
        if (!syncQuiet) {
          showSyncNote(<?php echo json_encode($lang === 'en' ? 'Connected — no users on this reseller' : 'متصل — ماكو يوزرات بهالحساب'); ?>);
        }
        refreshTableLive();
      } else {
        hideSyncRing(d && d.count ? d.count : null);
      }
      return d;
    }).catch(function (err) {
      setOfflineBanner(true);
      hideSyncRing(null);
      showSyncNote(err && err.message ? err.message : 'فشل الاتصال بالصفحة');
      if (window.appBusyDone) window.appBusyDone('sync');
      return null;
    });
  }
  function runDiagThenSync() {
    return runSync(false);
  }
  var refreshBtn = document.getElementById('refreshTableBtn');
  function autoSyncSubscribers() {
    if (!sasReadyJs || autoSyncBusy) return;
    autoSyncBusy = true;
    syncQuiet = true;
    runSync(false).then(function () {
      autoSyncBusy = false;
      syncQuiet = false;
    }, function () {
      autoSyncBusy = false;
      syncQuiet = false;
    });
  }
  setTimeout(autoSyncSubscribers, 700);
  setInterval(autoSyncSubscribers, 60000);
  if (refreshBtn) {
    refreshBtn.addEventListener('click', function () {
      if (refreshBtn.getAttribute('data-busy') === '1') return;
      refreshBtn.setAttribute('data-busy', '1');
      refreshBtn.classList.add('is-on');
      syncQuiet = true;
      showSyncRing(0, 0);
      runSync(true).then(function () {
        refreshBtn.classList.remove('is-on');
        refreshBtn.removeAttribute('data-busy');
        syncQuiet = false;
      });
    });
  }

  (function setupInlineEdit() {
    var saving = false;
    function clearPhoneWaMarks(el) {
      var td = el && el.closest ? el.closest('td') : null;
      if (!td) return null;
      var old = td.querySelectorAll('.wa-miss, .wa-check-spin, .wa-box-note, .wa-phone-ok');
      for (var i = 0; i < old.length; i++) {
        if (old[i].parentNode) old[i].parentNode.removeChild(old[i]);
      }
      if (el && el.classList) el.classList.remove('wa-box', 'is-checking', 'is-ok', 'is-bad');
      return td;
    }
    function paintPhoneBox(el, state) {
      if (!el) return;
      el.classList.add('wa-box');
      el.classList.remove('is-checking', 'is-ok', 'is-bad');
      if (state) el.classList.add(state);
    }
    function runPhoneWaCheck(el, phone, id) {
      var td = clearPhoneWaMarks(el);
      if (!td) return;
      var digits = String(phone || '').replace(/\D/g, '');
      if (digits.length < 10) return;
      paintPhoneBox(el, 'is-checking');
      var url = 'wa_proxy.php?action=check&phone=' + encodeURIComponent(digits)
        + '&sub=' + encodeURIComponent(id || '')
        + '&_=' + Date.now();
      var noWaTxt = <?php echo json_encode($lang === 'en' ? 'WhatsApp is not available on this number' : 'لا يتوفر واتساب بهذا الرقم'); ?>;
      fetch(url, { credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data || !data.success) {
            if (el.classList) el.classList.remove('wa-box', 'is-checking');
            return;
          }
          if (data.exists === false) {
            paintPhoneBox(el, 'is-bad');
            var note = document.createElement('span');
            note.className = 'wa-box-note';
            note.textContent = noWaTxt;
            td.appendChild(note);
            if (window.showAppToast) window.showAppToast(noWaTxt, 'error');
            else if (window.showCornerToast) window.showCornerToast(noWaTxt, 'error');
            return;
          }
          if (el.classList) el.classList.remove('wa-box', 'is-checking', 'is-ok', 'is-bad');
          var okMark = document.createElement('span');
          okMark.className = 'wa-phone-ok';
          okMark.textContent = '✓';
          td.appendChild(okMark);
        })
        .catch(function () {
          if (el.classList) el.classList.remove('wa-box', 'is-checking');
        });
    }
    function saveField(el, field, id, value) {
      if (saving) return;
      saving = true;
      var body = new FormData();
      body.append('csrf', csrf);
      body.append('action', field === 'grace_days' ? 'sas_update_grace' : 'sas_inline');
      body.append('id', id);
      body.append('field', field);
      body.append('value', value);
      fetch('sas.php', { method: 'POST', body: body, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          saving = false;
          if (!data || !data.ok) {
            showAppToast((data && data.message) ? data.message : <?php echo json_encode($lang === 'en' ? 'Could not save' : 'تعذر الحفظ'); ?>, 'error');
            el.textContent = el.getAttribute('data-display') || el.getAttribute('data-value') || '';
            return;
          }
          var shown = data.value || value;
          el.textContent = shown !== '' ? shown : '-';
          el.setAttribute('data-value', data.raw || value);
          el.setAttribute('data-display', shown);
          if (field === 'username' && data.username) {
            el.setAttribute('data-id', data.username);
            el.setAttribute('href', window.sasUserHref ? window.sasUserHref(data.username) : ('sas_user.php?u=' + encodeURIComponent(data.username)));
            var tr = el.closest('tr');
            if (tr) tr.setAttribute('data-id', data.username);
          }
          if (field === 'phone') {
            runPhoneWaCheck(el, data.raw || value || shown, id);
          }
        })
        .catch(function () {
          saving = false;
          showAppToast(<?php echo json_encode($lang === 'en' ? 'Could not save' : 'تعذر الحفظ'); ?>, 'error');
        });
    }
    function beginEdit(el) {
      if (!el || el.classList.contains('editing')) return;
      var field = el.getAttribute('data-edit');
      var id = el.getAttribute('data-id');
      if (!field || !id) return;
      var current = el.getAttribute('data-value') || el.textContent.trim();
      if (current === '-') current = '';
      el.setAttribute('data-display', el.textContent.trim());
      el.classList.add('editing');
      el.contentEditable = 'true';
      if (field === 'grace_days') {
        el.textContent = (current === 'system' || current === '') ? '' : current;
      }
      if (field === 'phone') {
        clearPhoneWaMarks(el);
        var startDigits = String(current).replace(/\D/g, '');
        if (startDigits.indexOf('964') === 0 && startDigits.length >= 12) {
          startDigits = '0' + startDigits.slice(3);
        }
        el.textContent = startDigits.replace(/\D/g, '').slice(0, 11);
        if (!el._phoneCap) {
        el._phoneCap = function () {
          if (!el.classList.contains('editing')) return;
          var digits = String(el.textContent || '').replace(/\D/g, '').slice(0, 11);
          if (el.textContent !== digits) {
            el.textContent = digits;
            try {
              var r2 = document.createRange();
              r2.selectNodeContents(el);
              r2.collapse(false);
              var s2 = window.getSelection();
              s2.removeAllRanges();
              s2.addRange(r2);
            } catch (err2) {}
          }
        };
        el.addEventListener('input', el._phoneCap);
        }
      }
      el.focus();
      try {
        var range = document.createRange();
        range.selectNodeContents(el);
        var sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
      } catch (err) {}
      function finish(ok) {
        if (!el.classList.contains('editing')) return;
        el.classList.remove('editing');
        el.contentEditable = 'false';
        var val = el.textContent.trim();
        var allowEmpty = el.getAttribute('data-allow-empty') === '1';
        if (val === '-') val = '';
        if (!ok) {
          el.textContent = el.getAttribute('data-display') || current || '-';
          return;
        }
        if (field === 'phone') {
          var phoneDigits = String(val).replace(/\D/g, '');
          if (phoneDigits.length !== 11) {
            showAppToast(<?php echo json_encode($lang === 'en' ? 'Phone must be 11 digits' : 'رقم الهاتف لازم يكون 11 رقم'); ?>, 'error');
            el.textContent = el.getAttribute('data-display') || current || '-';
            return;
          }
          var curDigits = String(current).replace(/\D/g, '');
          if (curDigits.indexOf('964') === 0 && curDigits.length >= 12) {
            curDigits = '0' + curDigits.slice(3);
          }
          if (phoneDigits === curDigits) {
            el.textContent = el.getAttribute('data-display') || current || '-';
            return;
          }
          val = phoneDigits;
        }
        if (!allowEmpty && val === '') {
          el.textContent = el.getAttribute('data-display') || current || '-';
          return;
        }
        if (field === 'grace_days') {
          var wantSys = (val === '' || /^system$/i.test(val) || /^default\b/i.test(val)
            || val.indexOf('حسب النظام') === 0 || val.indexOf('افتراضي') === 0);
          var wasSys = (current === 'system' || current === '');
          if (wantSys && wasSys) {
            el.textContent = el.getAttribute('data-display') || '';
            return;
          }
          if (!wantSys && val === current) {
            el.textContent = el.getAttribute('data-display') || val;
            return;
          }
          if (wantSys) val = 'system';
        } else if (val === current) {
          el.textContent = current !== '' ? current : '-';
          return;
        }
        saveField(el, field, id, val);
      }
      el.onkeydown = function (ev) {
        if (ev.key === 'Enter') { ev.preventDefault(); finish(true); }
        if (ev.key === 'Escape') { ev.preventDefault(); finish(false); }
      };
      el.onblur = function () { finish(true); };
    }
    function beginDebtEdit(btn) {
      if (!btn || btn.classList.contains('editing')) return;
      var current = btn.getAttribute('data-amount') || '0';
      var snap = btn.textContent;
      btn.classList.add('editing');
      btn.contentEditable = 'true';
      btn.textContent = current;
      btn.focus();
      try {
        var range = document.createRange();
        range.selectNodeContents(btn);
        var sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
      } catch (err) {}
      var done = false;
      function finish(ok) {
        if (done || !btn.classList.contains('editing')) return;
        done = true;
        btn.classList.remove('editing');
        btn.contentEditable = 'false';
        var raw = String(btn.textContent || '').replace(/[^\d]/g, '');
        var n = parseInt(raw, 10);
        if (!ok || raw === '') {
          btn.textContent = snap;
          return;
        }
        if (isNaN(n) || n < 0) {
          showAppToast(<?php echo json_encode($lang === 'en' ? 'Enter a valid amount' : 'أدخل مبلغ صحيح'); ?>, 'error');
          btn.textContent = snap;
          return;
        }
        if (String(n) === String(current)) {
          btn.textContent = snap;
          return;
        }
        var tr = btn.closest('tr');
        var username = btn.getAttribute('data-username') || (tr ? tr.getAttribute('data-id') : '') || '';
        var body = new FormData();
        body.append('csrf', csrf);
        body.append('action', 'sas_update_debt');
        body.append('id', username);
        body.append('amount', String(n));
        fetch('sas.php', { method: 'POST', body: body, credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (data) {
            if (!data || !data.ok) {
              showAppToast((data && data.message) ? data.message : <?php echo json_encode($lang === 'en' ? 'Could not save' : 'تعذر الحفظ'); ?>, 'error');
              btn.textContent = snap;
              return;
            }
            btn.textContent = data.debt_text || String(n);
            btn.setAttribute('data-amount', String(Math.round(Number(data.debt) || n)));
            btn.className = (Number(data.debt) > 0 ? 'debt-amt debt-due' : 'debt-amt debt-zero') + ' debt-edit-btn';
            if (tr) {
              tr.setAttribute('data-debt', Number(data.debt) > 0 ? '1' : '0');
              if (data.local_id) tr.setAttribute('data-local-id', String(data.local_id));
            }
            if (data.message) showAppToast(data.message, 'ok');
          })
          .catch(function () {
            showAppToast(<?php echo json_encode($lang === 'en' ? 'Could not save' : 'تعذر الحفظ'); ?>, 'error');
            btn.textContent = snap;
          });
      }
      btn.onkeydown = function (ev) {
        if (ev.key === 'Enter') { ev.preventDefault(); finish(true); }
        if (ev.key === 'Escape') { ev.preventDefault(); finish(false); }
      };
      btn.onblur = function () { finish(true); };
    }
    var rentModal = document.getElementById('sasRentConfirmModal');
    var rentTitle = document.getElementById('sasRentConfirmTitle');
    var rentText = document.getElementById('sasRentConfirmText');
    var rentPending = null;
    function openSasRentModal(mode, saveCtx, val) {
      rentPending = { mode: mode, saveCtx: saveCtx, val: val };
      if (rentTitle) {
        rentTitle.textContent = mode === 'on'
          ? <?php echo json_encode($lang === 'en' ? 'Add rental fee?' : 'إضافة أجور الإيجار؟'); ?>
          : <?php echo json_encode($lang === 'en' ? 'Remove rental fee?' : 'خصم مبلغ الإيجار؟'); ?>;
      }
      if (rentText) {
        rentText.textContent = mode === 'on'
          ? <?php echo json_encode($lang === 'en'
            ? 'Add rental fee to this subscriber account?'
            : 'إضافة أجور الإيجار إلى حساب المشترك؟'); ?> + (rentFeeTxt ? ' (' + rentFeeTxt + ')' : '')
          : <?php echo json_encode($lang === 'en'
            ? 'Deduct rental amount from unpaid debts?'
            : 'خصم مبلغ الإيجار من ديون المشترك غير المسددة؟'); ?> + (rentFeeTxt ? ' (' + rentFeeTxt + ')' : '');
      }
      var yesBtn = document.getElementById('sasRentConfirmYes');
      var noBtn = document.getElementById('sasRentConfirmNo');
      if (yesBtn) yesBtn.textContent = mode === 'on'
        ? <?php echo json_encode($lang === 'en' ? 'Add fee' : 'إضافة'); ?>
        : <?php echo json_encode($lang === 'en' ? 'Deduct' : 'خصم'); ?>;
      if (noBtn) noBtn.textContent = mode === 'on'
        ? <?php echo json_encode($lang === 'en' ? 'Without fee' : 'بدون إضافة'); ?>
        : <?php echo json_encode($lang === 'en' ? 'Without deduct' : 'بدون خصم'); ?>;
      if (rentModal) {
        if (rentModal.parentNode !== document.body) document.body.appendChild(rentModal);
        rentModal.classList.remove('hidden');
        rentModal.style.display = 'flex';
        rentModal.style.zIndex = '12000';
      }
    }
    function closeSasRentModal() {
      if (rentModal) {
        rentModal.classList.add('hidden');
        rentModal.style.display = '';
      }
      rentPending = null;
    }
    function applyRentSave(ctx, val, charge, refund) {
      var body = new FormData();
      body.append('csrf', csrf);
      body.append('action', 'sas_update_rental');
      body.append('id', ctx.id);
      body.append('device_id', val);
      body.append('charge_rent', charge ? '1' : '0');
      body.append('refund_rent', refund ? '1' : '0');
      fetch('sas.php', { method: 'POST', body: body, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data || !data.ok) {
            showAppToast((data && data.message) ? data.message : <?php echo json_encode($lang === 'en' ? 'Could not save' : 'تعذر الحفظ'); ?>, 'error');
            ctx.restore();
            return;
          }
          if (ctx.td && data.cell_html) ctx.td.innerHTML = data.cell_html;
          var tr = ctx.td ? ctx.td.closest('tr') : null;
          if (tr) {
            tr.setAttribute('data-rental', data.rental_device_id || '');
            if (data.local_id) tr.setAttribute('data-local-id', String(data.local_id));
            var debtEl = tr.querySelector('.col-debt .debt-amt');
            if (debtEl && data.debt_text) {
              debtEl.textContent = data.debt_text;
              var due = Number(data.debt) > 0;
              var extra = debtEl.classList.contains('debt-edit-btn') ? ' debt-edit-btn' : '';
              debtEl.className = (due ? 'debt-amt debt-due' : 'debt-amt debt-zero') + extra;
              if (debtEl.classList.contains('debt-edit-btn')) {
                debtEl.setAttribute('data-amount', String(Math.round(Number(data.debt) || 0)));
              }
              tr.setAttribute('data-debt', due ? '1' : '0');
            }
          }
          if (data.message) showAppToast(data.message, 'ok');
        })
        .catch(function () {
          showAppToast(<?php echo json_encode($lang === 'en' ? 'Could not save' : 'تعذر الحفظ'); ?>, 'error');
          ctx.restore();
        });
    }
    function beginRentEdit(btn) {
      if (!btn || btn.classList.contains('editing')) return;
      var id = btn.getAttribute('data-id');
      var current = btn.getAttribute('data-device') || '';
      var td = btn.parentNode;
      var snap = btn.outerHTML;
      btn.classList.add('editing');
      var sel = document.createElement('select');
      sel.className = 'rent-cell-select';
      var none = document.createElement('option');
      none.value = '';
      none.textContent = rentNoneLabel;
      if (current === '') none.selected = true;
      sel.appendChild(none);
      (rentalDevices || []).forEach(function (d) {
        var o = document.createElement('option');
        o.value = d.id;
        o.textContent = d.name;
        if (d.id === current) o.selected = true;
        sel.appendChild(o);
      });
      btn.innerHTML = '';
      btn.appendChild(sel);
      sel.focus();
      var done = false;
      function restore() {
        if (td) td.innerHTML = snap;
      }
      function saveRent(val) {
        if (done) return;
        if (val === current) {
          done = true;
          restore();
          return;
        }
        var wasOn = current !== '';
        var nowOn = val !== '';
        var ctx = { id: id, td: td, restore: restore };
        // تفعيل جديد أو إيقاف: نافذة تأكيد المبلغ
        if (nowOn && !wasOn) {
          done = true;
          openSasRentModal('on', ctx, val);
          return;
        }
        if (!nowOn && wasOn) {
          done = true;
          openSasRentModal('off', ctx, val);
          return;
        }
        // تغيير نوع الجهاز فقط — بدون مبلغ
        done = true;
        applyRentSave(ctx, val, false, false);
      }
      sel.addEventListener('click', function (ev) { ev.stopPropagation(); });
      sel.addEventListener('mousedown', function (ev) { ev.stopPropagation(); });
      sel.addEventListener('change', function () { saveRent(sel.value); });
      sel.addEventListener('blur', function () {
        setTimeout(function () {
          if (!done) saveRent(sel.value);
        }, 120);
      });
    }
    var rentYes = document.getElementById('sasRentConfirmYes');
    var rentNo = document.getElementById('sasRentConfirmNo');
    var rentCancel = document.getElementById('sasRentConfirmCancel');
    if (rentYes) rentYes.addEventListener('click', function () {
      if (!rentPending) return;
      var p = rentPending;
      closeSasRentModal();
      applyRentSave(p.saveCtx, p.val, p.mode === 'on', p.mode === 'off');
    });
    if (rentNo) rentNo.addEventListener('click', function () {
      if (!rentPending) return;
      var p = rentPending;
      closeSasRentModal();
      applyRentSave(p.saveCtx, p.val, false, false);
    });
    if (rentCancel) rentCancel.addEventListener('click', function () {
      if (rentPending && rentPending.saveCtx) rentPending.saveCtx.restore();
      closeSasRentModal();
    });
    if (rentModal) {
      rentModal.addEventListener('click', function (e) {
        if (e.target !== rentModal) return;
        if (rentPending && rentPending.saveCtx) rentPending.saveCtx.restore();
        closeSasRentModal();
      });
    }
    if (tbody) {
      tbody.addEventListener('click', function (e) {
        var debtBtn = e.target && e.target.closest ? e.target.closest('.debt-edit-btn') : null;
        if (debtBtn && tbody.contains(debtBtn) && !debtBtn.classList.contains('editing')) {
          e.preventDefault();
          e.stopPropagation();
          beginDebtEdit(debtBtn);
          return;
        }
        var rentBtn = e.target && e.target.closest ? e.target.closest('.rent-cell-edit') : null;
        if (rentBtn && tbody.contains(rentBtn) && !rentBtn.querySelector('select')) {
          e.preventDefault();
          e.stopPropagation();
          beginRentEdit(rentBtn);
          return;
        }
        var copyBtn = e.target && e.target.closest ? e.target.closest('.sas-user-copy') : null;
        if (copyBtn && tbody.contains(copyBtn)) {
          e.preventDefault();
          e.stopPropagation();
          var txt = copyBtn.getAttribute('data-copy') || '';
          if (!txt) return;
          var done = function () {
            copyBtn.textContent = '✓';
            setTimeout(function () { copyBtn.textContent = '⧉'; }, 900);
          };
          if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(txt).then(done).catch(function () {});
          } else {
            var ta = document.createElement('textarea');
            ta.value = txt;
            document.body.appendChild(ta);
            ta.select();
            try { document.execCommand('copy'); } catch (err) {}
            document.body.removeChild(ta);
            done();
          }
          return;
        }
        var pkg = e.target && e.target.closest ? e.target.closest('.sas-pkg-open') : null;
        if (pkg && tbody.contains(pkg)) {
          e.preventDefault();
          e.stopPropagation();
          var tr = pkg.closest('tr');
          if (tr) {
            selectOnlyRow(tr);
            var rows = selectedRows();
            if (rows[0]) openProfModal(rows[0]);
          }
          return;
        }
        var el = e.target && e.target.closest ? e.target.closest('.cell-edit') : null;
        if (!el || !tbody.contains(el)) return;
        e.preventDefault();
        e.stopPropagation();
        beginEdit(el);
      });
    }
  })();

  function paintEthCell(tr, row) {
    var cell = tr ? tr.querySelector('.col-eth') : null;
    if (!cell || !row) return;
    var txt = row.eth_txt || '';
    if (!txt || txt === '—' || txt === '-') return;
    var tone = row.eth_tone === '10' ? ' is-10' : (row.eth_tone === 'back' ? ' is-back' : '');
    cell.innerHTML = '<span class="cpe-eth-cell"><span class="cpe-eth-num' + tone + '">' + txt + '</span></span>';
  }
  function fillMissingEth() {
    if (!tbody) return;
    var rows = tbody.querySelectorAll('tr[data-online="1"]');
    var queue = [];
    for (var i = 0; i < rows.length; i++) {
      var cell = rows[i].querySelector('.col-eth');
      if (!cell) continue;
      var t = String(cell.textContent || '').replace(/\s/g, '');
      if (t !== '—' && t !== '-' && t !== '') continue;
      var u = rows[i].getAttribute('data-username') || '';
      if (u) queue.push(u);
    }
    var flying = 0;
    function pump() {
      while (flying < 3 && queue.length) {
        (function (user) {
          flying++;
          var fd = new FormData();
          fd.set('csrf', csrf);
          fd.set('action', 'scan_one');
          fd.set('ajax', '1');
          fd.set('username', user);
          fetch('cpe_watch.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) {
              flying--;
              if (j && j.row) paintEthCell(rowByUser(user), j.row);
              pump();
            })
            .catch(function () { flying--; pump(); });
        })(queue.shift());
      }
    }
    pump();
  }
  setTimeout(fillMissingEth, 800);
  setTimeout(function () { loadProfiles(); }, 8000);
  setInterval(function () {
    softRefreshCards(true).then(function () { refreshActCardsIfOpen(); });
  }, 90000);
  if (window.location.hash) {
    var hid = window.location.hash.replace(/^#/, '');
    var rowEl = hid ? document.getElementById(hid) : null;
    if (rowEl) {
      try { rowEl.scrollIntoView({ block: 'center' }); } catch (e) { rowEl.scrollIntoView(true); }
      rowEl.classList.add('sas-row-flash');
      setTimeout(function () { rowEl.classList.remove('sas-row-flash'); }, 2600);
    }
  }
  // من هوية المشترك: sas.php?q=USER&act=1 → افتح نفس نافذة التفعيل
  (function autoOpenActFromIdentity() {
    try {
      var sp = new URLSearchParams(window.location.search || '');
      var actRaw = sp.get('act') || '';
      if (!actRaw) return;
      var want = (actRaw === '1') ? (sp.get('q') || '') : actRaw;
      want = String(want || '').trim();
      if (!want) return;
      var wantLc = want.toLowerCase();
      function findTr() {
        var tbody = document.querySelector('#subsTable tbody');
        if (!tbody) return null;
        var rows = tbody.querySelectorAll('tr[data-id]');
        var i, tr, id, un;
        for (i = 0; i < rows.length; i++) {
          tr = rows[i];
          id = String(tr.getAttribute('data-id') || '').toLowerCase();
          un = String(tr.getAttribute('data-username') || '').toLowerCase();
          if (id === wantLc || un === wantLc) return tr;
        }
        return null;
      }
      function rowOf(tr) {
        return {
          id: tr.getAttribute('data-id'),
          sasId: tr.getAttribute('data-sas-id') || '0',
          profileId: tr.getAttribute('data-profile-id') || '0',
          profileName: tr.getAttribute('data-profile-name') || '',
          provider: tr.getAttribute('data-provider') || 'sas',
          companyId: tr.getAttribute('data-company-id') || '0',
          enabled: tr.getAttribute('data-enabled') === '1',
          localId: tr.getAttribute('data-local-id') || '0',
          name: tr.getAttribute('data-name') || '',
          firstname: tr.getAttribute('data-firstname') || '',
          lastname: tr.getAttribute('data-lastname') || '',
          username: tr.getAttribute('data-username') || tr.getAttribute('data-id') || '',
          debt: tr.getAttribute('data-debt') === '1',
          hasDays: tr.getAttribute('data-has-days') === '1',
          msgFail: tr.getAttribute('data-msg-fail') === '1',
          online: tr.getAttribute('data-online') === '1',
          logId: tr.getAttribute('data-log-id') || '0',
          tr: tr
        };
      }
      function rowFromQuery() {
        return {
          id: want,
          sasId: sp.get('sid') || '0',
          profileId: sp.get('pid') || '0',
          profileName: sp.get('pn') || '',
          provider: sp.get('prov') || 'sas',
          companyId: sp.get('co') || '0',
          enabled: true,
          localId: '0',
          name: sp.get('nm') || '',
          firstname: sp.get('fn') || sp.get('nm') || '',
          lastname: sp.get('ln') || '',
          username: want,
          debt: false,
          hasDays: false,
          msgFail: false,
          online: false,
          logId: '0',
          tr: null
        };
      }
      function cleanUrl() {
        try {
          ['act', 'pid', 'pn', 'sid', 'prov', 'co', 'fn', 'nm'].forEach(function (k) { sp.delete(k); });
          var qs = sp.toString();
          var next = window.location.pathname + (qs ? ('?' + qs) : '') + (window.location.hash || '');
          history.replaceState(null, '', next);
        } catch (eClean) {}
      }
      function tryOpen() {
        var boot = window.__sasActBoot;
        var tr = findTr();
        var row = tr ? rowOf(tr) : (boot || rowFromQuery());
        openActModal(row);
        if (tr && typeof selectOnlyRow === 'function') {
          try { selectOnlyRow(tr); } catch (eSel) {}
        }
        cleanUrl();
        window.__sasActBoot = null;
      }
      tryOpen();
    } catch (eAct) {}
  })();
})();
</script>
<?php
render_footer();
