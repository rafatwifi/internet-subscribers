<?php

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/cpe_check.php';
require_once __DIR__ . '/../includes/devices.php';
require_login();

$isEn = ($lang === 'en');
if (!function_exists('user_can') || (!user_can('subscribers') && !user_can('devices'))) {
    flash('error', $isEn ? 'Not allowed' : 'ما عندك صلاحية');
    redirect('index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf(post('csrf'))) {
        if (post('ajax') === '1') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array('ok' => false, 'error' => 'csrf'));
            exit;
        }
        flash('error', $isEn ? 'Invalid request' : 'طلب غير صالح');
        redirect('cpe_watch.php');
    }
    $action = post('action');
    if ($action === 'watch_set') {
        $tidSave = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
        $on = post('on') === '1';
        $okSet = function_exists('cpe_watch_set') && cpe_watch_set($pdo, $tidSave, $on);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('ok' => (bool) $okSet, 'on' => $on ? 1 : 0));
        exit;
    }
    if ($action === 'save_pass') {
        $tidSave = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
        if ($tidSave <= 1) {
            flash('error', $isEn ? 'Tower login belongs to the agency only' : 'باسورد البرج يخص الوكالة فقط');
            redirect('cpe_watch.php');
        }
        $passSave = (string) post('cpe_http_pass', '');
        $okSave = trim($passSave) !== '' && function_exists('cpe_agency_creds_save')
            && cpe_agency_creds_save(
                $pdo,
                $tidSave,
                trim((string) post('cpe_http_user', 'ubnt')),
                $passSave
            );
        if ($okSave && function_exists('cpe_agency_pass_extra_save')) {
            $extraSave = isset($_POST['cpe_http_pass_extra']) && is_array($_POST['cpe_http_pass_extra'])
                ? $_POST['cpe_http_pass_extra'] : array();
            cpe_agency_pass_extra_save($pdo, $tidSave, $extraSave);
        }
        if ($okSave && function_exists('cpe_agency_user_extra_save')) {
            $extraUsers = isset($_POST['cpe_http_user_extra']) && is_array($_POST['cpe_http_user_extra'])
                ? $_POST['cpe_http_user_extra'] : array();
            cpe_agency_user_extra_save($pdo, $tidSave, $extraUsers);
        }
        if ($okSave && trim((string) post('cpe_http_pass', '')) !== '' && function_exists('cpe_watch_set')) {
            cpe_watch_set($pdo, $tidSave, true);
        }
        if (post('ajax') === '1') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array('ok' => (bool) $okSave));
            exit;
        }
        flash($okSave ? 'success' : 'error', $okSave
            ? ($isEn ? 'Saved for this agency' : 'تم الحفظ لهذه الوكالة')
            : ($isEn ? 'Save failed' : 'فشل الحفظ'));
        redirect('cpe_watch.php');
    }
    if ($action === 'fix_gap') {
        if (function_exists('app_session_close')) {
            app_session_close();
        }
        @set_time_limit(45);
        $wantUser = trim((string) post('username', ''));
        $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
        $res = cpe_fix_gap_reboot($pdo, $config, $wantUser, $tid, $isEn);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($res);
        exit;
    }
    if ($action === 'save_cred') {
        $wantUser = trim((string) post('username', ''));
        $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
        $scope = cpe_scope_sql('c');
        if ($scope === '' && $tid > 0) {
            $scope = ' AND c.tenant_id = ' . (int) $tid;
        }
        $rowTid = $tid > 0 ? $tid : 1;
        try {
            $st = $pdo->prepare(
                'SELECT c.tenant_id FROM sas_users_cache c
                 WHERE c.username = :u ' . $scope . ' LIMIT 1'
            );
            $st->execute(array(':u' => $wantUser));
            $foundTid = (int) $st->fetchColumn();
            if ($foundTid > 0) {
                $rowTid = $foundTid;
            }
        } catch (Exception $e) {
        }
        $kindSave = cpe_check_kind(post('cpe_kind', 'ubnt'));
        $userSave = trim((string) post('cpe_user', ''));
        if ($userSave === '' && $kindSave !== 'tplink') {
            $userSave = ($kindSave === 'tenda') ? 'admin' : 'ubnt';
        }
        $okSave = cpe_check_save_setup(
            $pdo,
            $rowTid,
            $wantUser,
            $kindSave,
            post('cpe_pass', ''),
            $userSave
        );
        if ($okSave) {
            try {
                $stSess = $pdo->prepare('SELECT online_since FROM sas_users_cache WHERE tenant_id = :t AND username = :u LIMIT 1');
                $stSess->execute(array(':t' => $rowTid, ':u' => $wantUser));
                $sessSave = trim((string) $stSess->fetchColumn());
                $pdo->prepare('UPDATE subscriber_cpe SET kind_session = :s WHERE tenant_id = :t AND username = :u')
                    ->execute(array(':s' => $sessSave, ':t' => $rowTid, ':u' => $wantUser));
            } catch (Exception $eSess) {
            }
        }
        if (function_exists('app_session_close')) {
            app_session_close();
        }
        @set_time_limit(60);
        $full = $okSave ? cpe_check_named($pdo, $config, $wantUser, $rowTid) : null;
        header('Content-Type: application/json; charset=utf-8');
        if (!$okSave || !$full) {
            echo json_encode(array(
                'ok' => false,
                'error' => $okSave ? 'probe' : 'save',
                'row' => $full ? cpe_row_view($full, $isEn) : null,
            ));
            exit;
        }
        $view = cpe_row_view($full, $isEn);
        echo json_encode(array(
            'ok' => true,
            'login_ok' => !empty($view['state']) && $view['state'] !== 'auth' ? 1 : 0,
            'row' => $view,
        ));
        exit;
    }
    if ($action === 'sync_ips') {
        $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
        if (function_exists('app_session_close')) {
            app_session_close();
        }
        @set_time_limit(45);
        $forceIps = post('force') === '1';
        $tidSync = $tid > 0 ? $tid : 1;
        if (!function_exists('cpe_watch_flag') || !cpe_watch_flag($pdo, $tidSync)) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array('ok' => true, 'ips' => array(), 'at' => time(), 'off' => 1));
            exit;
        }
        cpe_refresh_live_ips($pdo, $config, $forceIps, $forceIps ? 0 : 10);
        $want = post('users', '');
        $list = array();
        if (is_string($want) && $want !== '') {
            $list = preg_split('/\s*,\s*/', $want);
        }
        $map = cpe_ip_snapshot($pdo, $tid, $list ? $list : null);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('ok' => true, 'ips' => $map, 'at' => time()));
        exit;
    }
    if ($action === 'scan_arm' || $action === 'scan_one') {
        $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
        $scope = cpe_scope_sql('c');
        if ($tid > 0 && $scope === '') {
            $scope = ' AND c.tenant_id = ' . $tid;
        }
        if (function_exists('app_session_close')) {
            app_session_close();
        }
        $tidWatch = $tid > 0 ? $tid : (function_exists('current_tenant_id') ? (int) current_tenant_id() : 1);
        if (!function_exists('cpe_watch_is_on') || !cpe_watch_is_on($pdo, $tidWatch)) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array('ok' => false, 'error' => 'off'));
            exit;
        }
        if ($action === 'scan_arm') {
            @set_time_limit(70);
            cpe_refresh_live_ips($pdo, $config, false, 12);
            $queue = cpe_queue_rows($pdo, $tid, $isEn, true);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array(
                'ok' => true,
                'queue' => $queue,
                'count' => count($queue),
                'ips' => cpe_ip_snapshot($pdo, $tid, null),
            ));
            exit;
        }
        @set_time_limit(60);
        $wantUser = trim((string) post('username', ''));
        $full = null;
        if ($wantUser !== '') {
            $full = cpe_check_named($pdo, $config, $wantUser, $tid, false);
        } else {
            $full = cpe_check_next($pdo, $config, true, $tid);
        }
        header('Content-Type: application/json; charset=utf-8');
        if (!$full) {
            echo json_encode(array('ok' => true, 'done' => true));
            exit;
        }
        echo json_encode(array(
            'ok' => true,
            'done' => false,
            'row' => cpe_row_view($full, $isEn),
        ));
        exit;
    }
}

$tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
$watchTid = $tid > 0 ? $tid : 1;
$watchOn = function_exists('cpe_watch_flag') && cpe_watch_flag($pdo, $watchTid);
$watchReady = function_exists('cpe_watch_is_on') && cpe_watch_is_on($pdo, $watchTid);
$rows = ($watchOn && $tid > 0) ? cpe_status_rows($pdo, $tid, false, true) : array();
list($cpeUser, $cpePass) = function_exists('cpe_agency_creds')
    ? cpe_agency_creds($pdo, $tid > 0 ? $tid : 1, isset($config) ? $config : null)
    : array('', '');
if ($cpeUser === '') {
    $cpeUser = 'ubnt';
}
$agencyLabel = '';
if ($tid > 0 && function_exists('tenant_row')) {
    $tRow = tenant_row($pdo, $tid);
    if ($tRow && !empty($tRow['name'])) {
        $agencyLabel = (string) $tRow['name'];
    }
}
$csrf = csrf_token();
render_header($isEn ? 'Subscriber radios' : 'أجهزة المشتركين', 'cpe_watch');

function cpe_state_icon($state)
{
    if ($state === 'bad') {
        return '<i class="status-sq status-left" title="10M"></i>';
    }
    if ($state === 'auth') {
        return '<i class="status-sq status-expired" title="فشل الدخول"></i>';
    }
    if ($state === 'gap') {
        return '<i class="status-sq status-online" title="فرق الابتائم"></i>';
    }
    if ($state === 'fixed') {
        return '<span class="cpe-tri" title="تمت معالجته">▲</span>';
    }
    if ($state === 'ok') {
        return '<i class="status-sq status-active" title="سليم"></i>';
    }
    return '<i class="status-sq status-online" title="…"></i>';
}

function cpe_row_class($state, $isOnline = true)
{
    $cls = '';
    if ($state === 'bad') {
        $cls = 'cpe-row-bad';
    } elseif ($state === 'auth') {
        $cls = 'cpe-row-auth';
    } elseif ($state === 'gap') {
        $cls = 'cpe-row-gap';
    } elseif ($state === 'fixed') {
        $cls = 'cpe-row-fixed';
    }
    if (!$isOnline) {
        $cls = trim($cls . ' cpe-row-off');
    }
    return $cls;
}
?>
<style>
.cpe-head {
  display:flex; gap:10px; flex-wrap:wrap; align-items:center; justify-content:space-between;
  margin:0 0 10px;
}
.cpe-head h2 { margin:0; font-size:1.15rem; }
.cpe-watch-bar {
  display:flex; align-items:center; gap:12px; flex-wrap:wrap;
  margin:0 0 12px; padding:10px 12px; border-radius:14px;
  background:#f8fafc; border:1px solid #e8eef5;
}
.cpe-watch-state { font-weight:800; font-size:13px; color:#64748b; }
.cpe-watch-bar.is-on .cpe-watch-state { color:#15803d; }
.cpe-watch-side { display:flex; align-items:center; gap:8px; margin-inline-start:auto; position:relative; }
.cpe-key-wrap { position:relative; display:inline-flex; }
.cpe-key-wrap[hidden], #cpeScanBtn[hidden] { display:none !important; }
.cpe-key-veil {
  display:none; position:fixed; inset:0; z-index:100040;
  background:rgba(15,23,42,.45);
}
.cpe-key-veil.is-open { display:block; }
.cpe-actions {
  display:flex; gap:8px; align-items:center; margin:0; position:relative;
}
.cpe-key-btn {
  width:36px; height:36px; padding:0; border-radius:10px; border:1px solid rgba(15,23,42,.14);
  background:#fff; color:#334155; display:inline-flex; align-items:center; justify-content:center;
  cursor:pointer;
}
.cpe-key-btn:hover, .cpe-key-btn.is-open { background:#f1f5f9; color:#0f172a; }
.cpe-key-pop {
  display:none; position:fixed; z-index:100045;
  left:50%; top:50%; transform:translate(-50%, -50%);
  width:min(340px, calc(100vw - 28px));
  max-height:min(90vh, 560px); overflow:auto;
  background:#fff !important; color:#0f172a;
  border:1px solid rgba(15,23,42,.12); border-radius:14px;
  box-shadow:0 18px 40px rgba(15,23,42,.22); padding:14px 14px 12px;
  box-sizing:border-box;
}
.cpe-key-pop.is-open { display:block; }
.cpe-key-pop .cpe-key-head {
  display:flex; align-items:center; justify-content:space-between; gap:8px;
  margin:0 0 10px;
}
.cpe-key-pop .cpe-key-title { font-size:14px; font-weight:800; color:#0f172a; }
.cpe-key-pop .cpe-key-close {
  width:32px; height:32px; border:0; border-radius:8px; background:#f1f5f9;
  color:#334155; font-size:20px; line-height:1; cursor:pointer;
}
.cpe-key-pop label {
  display:block; font-size:12px; font-weight:800; color:#334155; margin:0 0 4px;
}
.cpe-key-pop input {
  width:100%; box-sizing:border-box; margin:0 0 10px; padding:9px 10px; font-size:14px;
  height:40px; border-radius:10px; border:1px solid #cbd5e1;
  background:#fff !important; color:#0f172a !important; font-weight:800;
}
.cpe-key-pop .btn { width:100%; margin-top:4px; }
body.theme-glass .cpe-key-pop,
body.theme-glass .cpe-cred-pop {
  background:#fff !important;
  backdrop-filter:none !important;
  -webkit-backdrop-filter:none !important;
  color:#0f172a !important;
}
body.theme-glass .cpe-key-pop input,
body.theme-glass .cpe-cred-pop input,
body.theme-glass .cpe-cred-pop select {
  background:#fff !important;
  color:#0f172a !important;
}
.cpe-legend {
  display:flex; flex-wrap:wrap; gap:12px 16px; align-items:center;
  margin:0 0 12px; font-size:12px; font-weight:700; color:#334155;
}
.cpe-legend span { display:inline-flex; align-items:center; gap:6px; }
.cpe-search {
  display:flex; align-items:center; gap:8px;
  margin:0 0 12px; padding:0 12px;
  height:44px; border-radius:14px;
  background:linear-gradient(180deg, #ffffff 0%, #f8fafc 100%);
  border:1px solid rgba(15,23,42,.10);
  box-shadow:0 1px 0 rgba(255,255,255,.8) inset, 0 8px 20px rgba(15,23,42,.04);
  transition:border-color .15s ease, box-shadow .15s ease;
}
.cpe-search:focus-within {
  border-color:rgba(14,165,233,.45);
  box-shadow:0 0 0 3px rgba(14,165,233,.14), 0 8px 20px rgba(15,23,42,.06);
}
.cpe-search-ico {
  flex:0 0 auto; color:#94a3b8; display:inline-flex;
}
.cpe-search input {
  flex:1 1 auto; min-width:0; border:0; outline:0; background:transparent;
  font-size:15px; font-weight:650; color:#0f172a; padding:0;
  -webkit-appearance:none;
}
.cpe-search input::placeholder { color:#94a3b8; font-weight:600; }
.cpe-search-clear {
  flex:0 0 auto; width:28px; height:28px; border:0; border-radius:999px;
  background:transparent; color:#94a3b8; cursor:pointer;
  display:none; align-items:center; justify-content:center; padding:0;
}
.cpe-search-clear.is-on { display:inline-flex; }
.cpe-search-clear:hover { background:#f1f5f9; color:#334155; }
.cpe-search-meta {
  flex:0 0 auto; font-size:11px; font-weight:800; color:#64748b;
  font-variant-numeric:tabular-nums; min-width:2.5em; text-align:end;
}
tr.cpe-row-hide { display:none !important; }
tr.cpe-row-off {
  opacity: .48;
  filter: grayscale(.25);
  color: #64748b;
}
tr.cpe-row-off a { color: #64748b; }
tr.cpe-row-off .cpe-cred-btn,
tr.cpe-row-off .cpe-fix-btn { display:none !important; }
tr.cpe-row-off td.cpe-ip a {
  pointer-events: none;
  text-decoration: none;
  cursor: default;
}
.cpe-pager {
  margin: 12px 0 4px;
  padding-bottom: 4px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 10px;
  direction: ltr;
}
.cpe-pager .subs-pager-pages,
.cpe-pager .subs-pager-sizes {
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
.cpe-pager .pager-n {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 28px;
  height: 28px;
  padding: 0 7px;
  border: 0;
  border-radius: 7px;
  background: transparent;
  color: #7b8794;
  font-size: 13px;
  font-weight: 400;
  line-height: 1;
  text-decoration: none;
  cursor: pointer;
  font-family: "Segoe UI", Tahoma, Arial, sans-serif;
}
.cpe-pager .pager-n:hover { color: #334155; background: rgba(255,255,255,.7); }
.cpe-pager .pager-n.is-on {
  background: #fff;
  color: #1e293b;
  box-shadow: 0 1px 2px rgba(15, 23, 42, .06);
}
.cpe-pager .pager-n.is-off { opacity: .28; pointer-events: none; }
.cpe-pager .pager-n.pager-arrow { font-size: 15px; color: #94a3b8; min-width: 26px; }
.status-sq {
  display:inline-block; width:12px; height:12px; border-radius:2px; vertical-align:middle;
}
.status-sq.status-active { background:#00a65a; }
.status-sq.status-online { background:#00c0ef; }
.status-sq.status-left { background:#dd4b39; }
.status-sq.status-expired { background:#f39c12; }
.cpe-tri {
  display:inline-flex; align-items:center; justify-content:center;
  color:#f39c12; font-size:13px; font-weight:900; line-height:1;
}
.cpe-mark {
  display:inline-flex; align-items:center; gap:6px;
}
.cpe-check {
  color:#00a65a; font-weight:900; font-size:14px;
}
tr.cpe-row-bad td { background:#fef2f2; color:#b91c1c; font-weight:700; }
tr.cpe-row-bad a { color:#b91c1c; font-weight:800; }
tr.cpe-row-auth td { background:#fff7ed; color:#c2410c; font-weight:700; }
tr.cpe-row-auth a { color:#c2410c; font-weight:800; }
tr.cpe-row-gap td { background:#ecfeff; color:#0369a1; font-weight:700; }
tr.cpe-row-gap a { color:#0369a1; font-weight:800; }
tr.cpe-row-fixed td { background:#fff8dc; }
.cpe-eth-10 { color:#b91c1c; font-weight:900; }
.cpe-eth-back { color:#ea580c; font-weight:900; }
.cpe-eth-ok { color:#0f172a; font-weight:700; }
.cpe-gap-val { font-variant-numeric: tabular-nums; font-weight:800; }
tr.cpe-flash td { animation: cpeIn .45s ease; }
@keyframes cpeIn {
  from { background:#ecfeff; }
  to { background:transparent; }
}
#cpeScanBtn.is-busy { opacity:.85; }
.cpe-num { width:42px; text-align:center; color:#64748b; font-weight:800; }
.cpe-user-cell {
  display:flex; align-items:center; gap:8px;
  direction:ltr; text-align:left; justify-content:flex-start;
}
.cpe-user-cell a { direction:ltr; unicode-bidi:plaintext; }
td.cpe-ip, th.cpe-ip {
  direction:ltr; text-align:left; unicode-bidi:plaintext;
  font-variant-numeric: tabular-nums;
}
.cpe-ip-plain { color:#64748b; font-weight:700; }
.cpe-note-cell { display:flex; flex-wrap:wrap; align-items:center; gap:8px; }
.cpe-fix-btn, .cpe-cred-btn {
  border:0; cursor:pointer; border-radius:8px; padding:5px 10px;
  background:#0369a1; color:#fff; font-size:12px; font-weight:800;
  white-space:nowrap;
}
.cpe-cred-btn { background:#c2410c; }
.cpe-fix-btn:disabled, .cpe-cred-btn:disabled { opacity:.6; cursor:wait; }
.cpe-note-wrap { position:relative; display:inline-flex; flex-wrap:wrap; align-items:center; gap:8px; width:100%; }
.cpe-cred-veil {
  position:fixed; inset:0; z-index:100040;
  background:rgba(15,23,42,.45);
}
.cpe-cred-pop {
  position:fixed; z-index:100045;
  left:50%; top:50%; transform:translate(-50%, -50%);
  width:min(320px, calc(100vw - 28px));
  max-height:min(90vh, 520px); overflow:auto;
  background:#fff !important; border:1px solid rgba(15,23,42,.12); border-radius:14px;
  box-shadow:0 18px 40px rgba(15,23,42,.22); padding:14px 14px 12px;
  color:#0f172a; font-weight:600; box-sizing:border-box;
}
.cpe-cred-pop .cpe-cred-title {
  font-size:13px; font-weight:800; margin:0 0 10px; color:#334155;
  direction:ltr; text-align:left; word-break:break-all;
}
.cpe-cred-pop label { display:block; font-size:12px; font-weight:800; margin:0 0 3px; color:#334155; }
.cpe-cred-pop input, .cpe-cred-pop select {
  width:100%; box-sizing:border-box; margin:0 0 8px; padding:9px 10px; font-size:14px;
  border:1px solid rgba(15,23,42,.14); border-radius:8px;
  background:#fff !important; color:#0f172a !important;
}
.cpe-cred-pop .cpe-cred-acts { display:flex; gap:8px; margin-top:4px; }
.cpe-cred-pop .cpe-cred-acts .btn { flex:1; }
.cpe-cred-pop .cpe-cred-cancel {
  border:1px solid rgba(15,23,42,.14); background:#f8fafc; color:#334155;
  border-radius:8px; padding:8px 10px; font-weight:800; cursor:pointer;
}
@media (max-width: 720px) {
  .panel { max-width:100% !important; margin:0 !important; padding:10px !important; }
  .cpe-head { flex-wrap:wrap; gap:8px; }
  .cpe-search { height:42px; border-radius:12px; padding:0 10px; margin-bottom:10px; }
  .cpe-search input { font-size:16px; } /* يمنع زوم iOS */
  .cpe-legend { gap:8px 12px; font-size:11px; }
  .table-wrap { overflow:visible; }
  #cpeTable, #cpeTable thead, #cpeTable tbody, #cpeTable th, #cpeTable td, #cpeTable tr {
    display:block; width:100%;
  }
  #cpeTable thead { display:none; }
  #cpeTable tr[data-user] {
    margin:0 0 10px; border:1px solid rgba(15,23,42,.1); border-radius:12px;
    padding:10px 12px; background:#fff; box-sizing:border-box;
  }
  #cpeTable td {
    border:0 !important; padding:4px 0 !important;
    display:flex; justify-content:space-between; align-items:center; gap:10px;
    text-align:start !important;
  }
  #cpeTable td.cpe-num {
    justify-content:flex-start; color:#94a3b8; font-size:12px; padding-bottom:6px !important;
  }
  #cpeTable td.cpe-num::before { content:none; }
  #cpeTable td::before {
    content: attr(data-label);
    font-size:11px; font-weight:800; color:#64748b; flex:0 0 auto;
  }
  #cpeTable td.cpe-ip { direction:ltr; }
  #cpeTable td.cpe-ip .cpe-user-cell { width:100%; justify-content:flex-end; }
  #cpeTable .cpe-note-cell { width:100%; justify-content:flex-end; }
}
</style>
<div class="panel" style="max-width:1100px;margin:0 auto">
    <div class="cpe-watch-bar<?php echo $watchOn ? ' is-on' : ''; ?>" id="cpeWatchBar">
        <label class="toggle" for="cpeWatchOn">
            <input type="checkbox" id="cpeWatchOn" <?php echo $watchOn ? 'checked' : ''; ?>>
            <span class="toggle-ui" aria-hidden="true"></span>
            <span class="toggle-text"><?php echo e($isEn ? 'Watch subscribers' : 'تفعيل متابعة المشتركين'); ?></span>
        </label>
        <span class="cpe-watch-state" id="cpeWatchState"><?php echo e($watchOn ? ($isEn ? 'On' : 'تشغيل') : ($isEn ? 'Off' : 'إيقاف')); ?></span>
        <div class="cpe-watch-side">
            <button type="button" class="btn sm" id="cpeScanBtn" <?php echo $watchReady ? '' : 'hidden'; ?>><?php echo e($isEn ? 'Scan now' : 'افحص الآن'); ?></button>
            <?php if ($watchTid > 1): ?>
            <span class="cpe-key-wrap" id="cpeKeyWrap" <?php echo $watchOn ? '' : 'hidden'; ?>>
                <button type="button" class="cpe-key-btn" id="cpeKeyBtn" title="<?php echo e($isEn ? 'Shared login' : 'اليوزر والباسورد الموحّد'); ?>" aria-label="<?php echo e($isEn ? 'Shared login' : 'اليوزر والباسورد الموحّد'); ?>">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.78 7.78 5.5 5.5 0 0 1 7.78-7.78zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"/>
                    </svg>
                </button>
                <div class="cpe-key-veil" id="cpeKeyVeil"></div>
                <div class="cpe-key-pop" id="cpeKeyPop" role="dialog" aria-modal="true">
                    <div class="cpe-key-head">
                        <div class="cpe-key-title"><?php echo e($isEn ? 'Shared radio login' : 'اليوزر والباسورد الموحّد'); ?></div>
                        <button type="button" class="cpe-key-close" id="cpeKeyClose" aria-label="<?php echo e($isEn ? 'Close' : 'إغلاق'); ?>">×</button>
                    </div>
                    <form method="post" id="cpeCredForm">
                        <input type="hidden" name="csrf" value="<?php echo e($csrf); ?>">
                        <input type="hidden" name="action" value="save_pass">
                        <label><?php echo e($isEn ? 'Shared user' : 'اليوزر الموحّد'); ?></label>
                        <input class="ltr" name="cpe_http_user" value="<?php echo e($cpeUser); ?>" autocomplete="off">
                        <div id="cpeExtraUserBox">
                            <?php
                            $cpeExtraUsers = function_exists('cpe_agency_user_extra')
                                ? cpe_agency_user_extra($pdo, function_exists('current_tenant_id') ? (int) current_tenant_id() : 1)
                                : array();
                            if (!$cpeExtraUsers) {
                                $cpeExtraUsers = array('');
                            }
                            foreach ($cpeExtraUsers as $cpeExtraUserOne):
                            ?>
                            <label><?php echo e($isEn ? 'Another user' : 'يوزر ثاني'); ?></label>
                            <input class="ltr" name="cpe_http_user_extra[]" type="text" value="<?php echo e($cpeExtraUserOne); ?>" autocomplete="off">
                            <?php endforeach; ?>
                        </div>
                        <button class="btn ghost sm" type="button" id="cpeAddUser">+</button>
                        <label><?php echo e($isEn ? 'Shared password' : 'الباسورد الموحّد'); ?></label>
                        <input class="ltr" name="cpe_http_pass" type="text" value="<?php echo e($cpePass); ?>" autocomplete="off">
                        <div id="cpeExtraPassBox">
                            <?php
                            $cpeExtra = function_exists('cpe_agency_pass_extra')
                                ? cpe_agency_pass_extra($pdo, function_exists('current_tenant_id') ? (int) current_tenant_id() : 1)
                                : array();
                            if (!$cpeExtra) {
                                $cpeExtra = array('');
                            }
                            foreach ($cpeExtra as $cpeExtraOne):
                            ?>
                            <label><?php echo e($isEn ? 'Another password' : 'باسورد ثاني'); ?></label>
                            <input class="ltr" name="cpe_http_pass_extra[]" type="text" value="<?php echo e($cpeExtraOne); ?>" autocomplete="off">
                            <?php endforeach; ?>
                        </div>
                        <button class="btn ghost sm" type="button" id="cpeAddPass">+</button>
                        <button class="btn sm" type="submit"><?php echo e(t('save')); ?></button>
                    </form>
                </div>
            </span>
            <?php endif; ?>
        </div>
    </div>
    <div class="cpe-head">
        <h2><?php echo e($isEn ? 'Alerts' : 'التنبيهات'); ?></h2>
    </div>
    <div class="cpe-legend">
        <span><i class="status-sq status-active"></i> <?php echo e($isEn ? 'OK' : 'سليم'); ?></span>
        <span><i class="status-sq status-left"></i> <?php echo e($isEn ? '10M' : '10M'); ?></span>
        <span><i class="status-sq status-expired"></i> <?php echo e($isEn ? 'Login failed' : 'فشل الدخول'); ?></span>
        <span><i class="status-sq status-online"></i> <?php echo e($isEn ? 'Uptime gap' : 'فرق الابتائم'); ?></span>
    </div>
    <div class="cpe-search" id="cpeSearchBox">
        <span class="cpe-search-ico" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
        </span>
        <input type="search" id="cpeSearch" enterkeyhint="search" autocomplete="off" spellcheck="false"
               placeholder="<?php echo e($isEn ? 'Search user, IP, type, status…' : 'بحث باليوزر أو الآيبي أو النوع أو الحالة…'); ?>"
               aria-label="<?php echo e($isEn ? 'Search' : 'بحث'); ?>">
        <button type="button" class="cpe-search-clear" id="cpeSearchClear" title="<?php echo e($isEn ? 'Clear' : 'مسح'); ?>" aria-label="<?php echo e($isEn ? 'Clear' : 'مسح'); ?>">
            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg>
        </button>
        <span class="cpe-search-meta" id="cpeSearchMeta" hidden></span>
    </div>
    <div class="table-wrap">
        <table class="table-compact" id="cpeTable">
            <thead>
            <tr>
                <th class="cpe-num">#</th>
                <th class="cpe-ip"><?php echo e($isEn ? 'User' : 'اليوزر'); ?></th>
                <th class="cpe-ip"><?php echo e($isEn ? 'IP' : 'الآيبي'); ?></th>
                <th><?php echo e($isEn ? 'Type' : 'النوع'); ?></th>
                <th><?php echo e($isEn ? 'Ethernet' : 'الإيثرنت'); ?></th>
                <th><?php echo e($isEn ? 'Uptime gap' : 'فرق الابتائم'); ?></th>
                <th><?php echo e($isEn ? 'Note' : 'الحالة'); ?></th>
            </tr>
            </thead>
            <tbody id="cpeBody">
            <?php if (!$rows): ?>
                <tr id="cpeEmpty"><td colspan="7"><?php echo e($isEn ? '—' : '—'); ?></td></tr>
            <?php endif; ?>
            <?php $n = 0; foreach ($rows as $row): ?>
                <?php
                $v = cpe_row_view($row, $isEn);
                $n++;
                $online = !empty($v['is_online']);
                $cls = cpe_row_class($v['state'], $online);
                if ($n > 15) {
                    $cls = trim($cls . ' cpe-row-hide');
                }
                $stateQ = $v['state'];
                if ($v['state'] === 'ok') {
                    $stateQ .= ' سليم';
                } elseif ($v['state'] === 'bad') {
                    $stateQ .= ' 10m';
                } elseif ($v['state'] === 'auth') {
                    $stateQ .= ' ' . $v['note'];
                } elseif ($v['state'] === 'gap') {
                    $stateQ .= ' فرق الابتائم';
                } elseif ($v['state'] === 'fixed') {
                    $stateQ .= ' تمت معالجته';
                }
                if (!$online) {
                    $stateQ .= ' طافي offline';
                }
                $qBlob = strtolower(
                    $v['username'] . ' ' . $v['framed_ip'] . ' ' . $v['kind'] . ' '
                    . (isset($v['kind_code']) ? $v['kind_code'] : '') . ' '
                    . $v['note'] . ' ' . $stateQ . ' ' . $v['eth_txt']
                );
                ?>
                <tr data-user="<?php echo e($v['username']); ?>" data-state="<?php echo e($v['state']); ?>" data-online="<?php echo $online ? '1' : '0'; ?>" data-ip="<?php echo e($v['framed_ip']); ?>" data-q="<?php echo e($qBlob); ?>"<?php echo $cls !== '' ? ' class="' . e($cls) . '"' : ''; ?>>
                    <td class="cpe-num" data-label="#"><?php echo (int) $n; ?></td>
                    <td class="cpe-ip" data-label="<?php echo e($isEn ? 'User' : 'اليوزر'); ?>">
                        <div class="cpe-user-cell">
                            <span class="cpe-mark"><?php echo cpe_state_icon($v['state']); ?><?php if ($v['state'] === 'ok'): ?><span class="cpe-check">✓</span><?php endif; ?></span>
                            <a href="<?php echo e($v['url']); ?>"><?php echo e($v['username']); ?></a>
                        </div>
                    </td>
                    <td class="cpe-ip" data-label="<?php echo e($isEn ? 'IP' : 'الآيبي'); ?>"><?php if ($v['framed_ip'] !== '' && $v['ip_url'] !== ''): ?><a href="<?php echo e($v['ip_url']); ?>" target="_blank" rel="noopener"><?php echo e($v['framed_ip']); ?></a><?php elseif ($v['framed_ip'] !== ''): ?><?php echo e($v['framed_ip']); ?><?php else: ?>—<?php endif; ?></td>
                    <td data-label="<?php echo e($isEn ? 'Type' : 'النوع'); ?>"><?php echo e($v['kind']); ?></td>
                    <td class="<?php echo (isset($v['eth_tone']) && $v['eth_tone'] === '10') ? 'cpe-eth-10' : ((isset($v['eth_tone']) && $v['eth_tone'] === 'back') ? 'cpe-eth-back' : 'cpe-eth-ok'); ?>" data-label="<?php echo e($isEn ? 'Ethernet' : 'الإيثرنت'); ?>"><?php echo e($v['eth_txt']); ?></td>
                    <td class="ltr cpe-gap-val" data-label="<?php echo e($isEn ? 'Uptime gap' : 'فرق الابتائم'); ?>"><?php echo e($v['gap_txt']); ?></td>
                    <td data-label="<?php echo e($isEn ? 'Note' : 'الحالة'); ?>">
                        <div class="cpe-note-wrap">
                            <div class="cpe-note-cell">
                                <span><?php echo e($v['note']); ?></span>
                                <?php if (!empty($v['can_cred'])): ?>
                                <button type="button" class="cpe-cred-btn" data-cred-user="<?php echo e($v['username']); ?>" data-kind="<?php echo e(isset($v['kind_code']) ? $v['kind_code'] : 'ubnt'); ?>" data-cpe-user="<?php echo e(isset($v['cpe_user']) ? $v['cpe_user'] : ''); ?>"><?php echo e($isEn ? 'Login' : 'إدخال'); ?></button>
                                <?php endif; ?>
                                <?php if (!empty($v['can_fix'])): ?>
                                <button type="button" class="cpe-fix-btn" data-fix-user="<?php echo e($v['username']); ?>"><?php echo e($isEn ? 'Fix / reboot' : 'معالجة'); ?></button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="cpe-pager" id="cpePager">
        <div class="subs-pager-sizes" id="cpePagerSizes">
            <?php foreach (array(5, 15, 50, 100) as $perChoice): ?>
            <button type="button" class="pager-n<?php echo $perChoice === 15 ? ' is-on' : ''; ?>" data-per="<?php echo (int) $perChoice; ?>"><?php echo (int) $perChoice; ?></button>
            <?php endforeach; ?>
            <button type="button" class="pager-n" data-per="all"><?php echo e($isEn ? 'All' : 'الكل'); ?></button>
        </div>
        <div class="subs-pager-pages" id="cpePagerPages" hidden></div>
    </div>
</div>
<script>
(function () {
  var csrf = <?php echo json_encode($csrf); ?>;
  var scanLabel = <?php echo json_encode($isEn ? 'Scan now' : 'افحص الآن'); ?>;
  var scanningLabel = <?php echo json_encode($isEn ? 'Scanning…' : 'جاري الفحص…'); ?>;
  var fixLabel = <?php echo json_encode($isEn ? 'Fix / reboot' : 'معالجة'); ?>;
  var fixingLabel = <?php echo json_encode($isEn ? 'Rebooting…' : 'جاري الريبوت…'); ?>;
  var credLabel = <?php echo json_encode($isEn ? 'Login' : 'إدخال'); ?>;
  var lblUser = <?php echo json_encode($isEn ? 'User' : 'اليوزر'); ?>;
  var lblIp = <?php echo json_encode($isEn ? 'IP' : 'الآيبي'); ?>;
  var lblType = <?php echo json_encode($isEn ? 'Type' : 'النوع'); ?>;
  var lblEth = <?php echo json_encode($isEn ? 'Ethernet' : 'الإيثرنت'); ?>;
  var lblGap = <?php echo json_encode($isEn ? 'Uptime gap' : 'فرق الابتائم'); ?>;
  var lblNote = <?php echo json_encode($isEn ? 'Note' : 'الحالة'); ?>;
  var lblDevUser = <?php echo json_encode($isEn ? 'Device user' : 'يوزر الجهاز'); ?>;
  var lblDevPass = <?php echo json_encode($isEn ? 'Device password' : 'باسورد الجهاز'); ?>;
  var lblDevKind = <?php echo json_encode($isEn ? 'Device type' : 'نوع الجهاز'); ?>;
  var lblSave = <?php echo json_encode($isEn ? 'Save' : 'حفظ'); ?>;
  var phDevUserTpl = <?php echo json_encode($isEn ? 'Optional for TP-Link only' : 'اختياري لـ TP-Link فقط'); ?>;
  var phDevUserDef = <?php echo json_encode($isEn ? 'ubnt / admin' : 'ubnt / admin'); ?>;
  var scanBtn = document.getElementById('cpeScanBtn');
  var watchOn = document.getElementById('cpeWatchOn');
  var watchBar = document.getElementById('cpeWatchBar');
  var watchState = document.getElementById('cpeWatchState');
  var body = document.getElementById('cpeBody');
  var busy = false;
  var stop = false;

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function stateIcon(state) {
    if (state === 'bad') return '<i class="status-sq status-left" title="10M"></i>';
    if (state === 'auth') return '<i class="status-sq status-expired" title="فشل الدخول"></i>';
    if (state === 'gap') return '<i class="status-sq status-online" title="فرق الابتائم"></i>';
    if (state === 'fixed') return '<span class="cpe-tri" title="تمت معالجته">▲</span>';
    if (state === 'ok') return '<i class="status-sq status-active" title="سليم"></i><span class="cpe-check">✓</span>';
    return '<i class="status-sq status-online" title="…"></i>';
  }

  function rowClass(state, online) {
    var cls = '';
    if (state === 'bad') cls = 'cpe-row-bad';
    else if (state === 'auth') cls = 'cpe-row-auth';
    else if (state === 'gap') cls = 'cpe-row-gap';
    else if (state === 'fixed') cls = 'cpe-row-fixed';
    if (online === 0 || online === false || online === '0') cls = (cls + ' cpe-row-off').replace(/^\s+/, '');
    return cls;
  }

  var keyBtn = document.getElementById('cpeKeyBtn');
  var keyPop = document.getElementById('cpeKeyPop');
  var keyVeil = document.getElementById('cpeKeyVeil');
  var keyClose = document.getElementById('cpeKeyClose');
  var keyWrap = document.getElementById('cpeKeyWrap');
  var credForm = document.getElementById('cpeCredForm');
  var watchReady = <?php echo !empty($watchReady) ? 'true' : 'false'; ?>;
  function closeKeyPop() {
    if (keyPop) keyPop.classList.remove('is-open');
    if (keyVeil) keyVeil.classList.remove('is-open');
    if (keyBtn) keyBtn.classList.remove('is-open');
  }
  function openKeyPop() {
    if (!keyPop) return;
    if (keyVeil && keyVeil.parentNode !== document.body) document.body.appendChild(keyVeil);
    if (keyPop.parentNode !== document.body) document.body.appendChild(keyPop);
    if (keyVeil) keyVeil.classList.add('is-open');
    keyPop.classList.add('is-open');
    if (keyBtn) keyBtn.classList.add('is-open');
  }
  function paintWatch(on) {
    if (scanBtn) scanBtn.hidden = !on || !watchReady;
    if (keyWrap) keyWrap.hidden = !on;
    if (!on) closeKeyPop();
    if (watchBar) watchBar.classList.toggle('is-on', !!on);
    if (watchState) watchState.textContent = on
      ? <?php echo json_encode($isEn ? 'On' : 'تشغيل'); ?>
      : <?php echo json_encode($isEn ? 'Off' : 'إيقاف'); ?>;
  }
  if (keyBtn && keyPop) {
    keyBtn.addEventListener('click', function (e) {
      e.stopPropagation();
      if (keyPop.classList.contains('is-open')) closeKeyPop();
      else openKeyPop();
    });
    if (keyClose) keyClose.addEventListener('click', closeKeyPop);
    if (keyVeil) keyVeil.addEventListener('click', closeKeyPop);
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') closeKeyPop();
    });
  }
  function startScan() {
    if (scanBtn && !scanBtn.hidden && !busy) scanBtn.click();
  }
  if (watchOn) {
    watchOn.addEventListener('change', function () {
      var on = !!watchOn.checked;
      paintWatch(on);
      var fd = new FormData();
      fd.set('csrf', csrf);
      fd.set('action', 'watch_set');
      fd.set('on', on ? '1' : '0');
      fd.set('ajax', '1');
      fetch('cpe_watch.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j || !j.ok) {
            watchOn.checked = !on;
            paintWatch(!on);
            return;
          }
          if (window.showCornerToast) {
            var msg = on
              ? (watchReady
                ? <?php echo json_encode($isEn ? 'Watching started' : 'بدأت المتابعة'); ?>
                : <?php echo json_encode($isEn ? 'Enter the shared user and password' : 'أدخل اليوزر والباسورد الموحّد'); ?>)
              : <?php echo json_encode($isEn ? 'Watching stopped' : 'توقفت المتابعة'); ?>;
            window.showCornerToast(msg, on ? 'info' : 'success');
          }
          if (on && !watchReady && keyPop) {
            openKeyPop();
          }
          if (on && watchReady) startScan();
          if (!on) window.location.reload();
        })
        .catch(function () {
          watchOn.checked = !on;
          paintWatch(!on);
        });
    });
  }
  if (credForm) {
    credForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var fd = new FormData(credForm);
      fd.set('ajax', '1');
      fetch('cpe_watch.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (window.showCornerToast) {
            window.showCornerToast(j && j.ok ? <?php echo json_encode($isEn ? 'Saved. Checking started' : 'تم الحفظ، وبدأ الفحص'); ?> : <?php echo json_encode($isEn ? 'Save failed' : 'فشل الحفظ'); ?>, j && j.ok ? 'success' : 'error');
          }
          if (j && j.ok) {
            watchReady = true;
            if (watchOn) watchOn.checked = true;
            paintWatch(true);
            window.location.reload();
          }
        })
        .catch(function () {});
    });
  }
  var cpeAddUser = document.getElementById('cpeAddUser');
  var cpeExtraUserBox = document.getElementById('cpeExtraUserBox');
  if (cpeAddUser && cpeExtraUserBox) {
    cpeAddUser.addEventListener('click', function () {
      var lab = document.createElement('label');
      lab.textContent = <?php echo json_encode($isEn ? 'Another user' : 'يوزر ثاني'); ?>;
      var inp = document.createElement('input');
      inp.className = 'ltr';
      inp.name = 'cpe_http_user_extra[]';
      inp.type = 'text';
      inp.autocomplete = 'off';
      cpeExtraUserBox.appendChild(lab);
      cpeExtraUserBox.appendChild(inp);
      inp.focus();
    });
  }
  var cpeAddPass = document.getElementById('cpeAddPass');
  var cpeExtraBox = document.getElementById('cpeExtraPassBox');
  if (cpeAddPass && cpeExtraBox) {
    cpeAddPass.addEventListener('click', function () {
      var lab = document.createElement('label');
      lab.textContent = <?php echo json_encode($isEn ? 'Another password' : 'باسورد ثاني'); ?>;
      var inp = document.createElement('input');
      inp.className = 'ltr';
      inp.name = 'cpe_http_pass_extra[]';
      inp.type = 'text';
      inp.autocomplete = 'off';
      cpeExtraBox.appendChild(lab);
      cpeExtraBox.appendChild(inp);
      inp.focus();
    });
  }

  function findRow(user) {
    var list = body.querySelectorAll('tr[data-user]');
    for (var i = 0; i < list.length; i++) {
      if (list[i].getAttribute('data-user') === user) return list[i];
    }
    return null;
  }

  var searchInp = document.getElementById('cpeSearch');
  var searchClear = document.getElementById('cpeSearchClear');
  var searchMeta = document.getElementById('cpeSearchMeta');
  var pagerSizes = document.getElementById('cpePagerSizes');
  var pagerPages = document.getElementById('cpePagerPages');
  var searchQ = '';
  var searchRaf = 0;
  var perPage = 15;
  var pageNum = 1;
  try {
    var savedPer = localStorage.getItem('cpeWatchPer');
    if (savedPer === 'all') perPage = 0;
    else if (savedPer && /^(5|15|50|100)$/.test(savedPer)) perPage = parseInt(savedPer, 10);
  } catch (e) {}

  function rowSearchBlob(row) {
    var state = row.state || '';
    var stateAr = '';
    if (state === 'ok') stateAr = 'سليم ok';
    else if (state === 'bad') stateAr = '10m bad';
    else if (state === 'auth') stateAr = String(row.note || 'فشل الدخول') + ' auth';
    else if (state === 'gap') stateAr = 'فرق الابتائم gap';
    else if (state === 'fixed') stateAr = 'تمت معالجته fixed';
    var on = (row.is_online === 0 || row.is_online === '0' || row.is_online === false) ? 'طافي offline' : 'online متصل';
    return String(
      (row.username || '') + ' ' +
      (row.framed_ip || '') + ' ' +
      (row.kind || '') + ' ' +
      (row.kind_code || '') + ' ' +
      (row.note || '') + ' ' +
      state + ' ' + stateAr + ' ' + on + ' ' +
      (row.eth_txt || '')
    ).toLowerCase();
  }

  function syncPerButtons() {
    if (!pagerSizes) return;
    var btns = pagerSizes.querySelectorAll('[data-per]');
    for (var i = 0; i < btns.length; i++) {
      var v = btns[i].getAttribute('data-per');
      var on = (perPage === 0 && v === 'all') || (perPage > 0 && String(perPage) === v);
      btns[i].classList.toggle('is-on', on);
    }
  }

  function renderPagerPages(matchCount) {
    if (!pagerPages) return;
    var pages = perPage > 0 ? Math.max(1, Math.ceil(matchCount / perPage)) : 1;
    if (pageNum > pages) pageNum = pages;
    if (pages <= 1) {
      pagerPages.hidden = true;
      pagerPages.innerHTML = '';
      return;
    }
    pagerPages.hidden = false;
    var html = '';
    html += '<button type="button" class="pager-n pager-arrow' + (pageNum <= 1 ? ' is-off' : '') + '" data-page="1" aria-label="first">&laquo;</button>';
    html += '<button type="button" class="pager-n pager-arrow' + (pageNum <= 1 ? ' is-off' : '') + '" data-page="' + Math.max(1, pageNum - 1) + '" aria-label="prev">&lsaquo;</button>';
    var win = 5;
    var start = Math.max(1, pageNum - 2);
    var end = Math.min(pages, start + win - 1);
    start = Math.max(1, end - win + 1);
    for (var p = start; p <= end; p++) {
      html += '<button type="button" class="pager-n' + (p === pageNum ? ' is-on' : '') + '" data-page="' + p + '">' + p + '</button>';
    }
    html += '<button type="button" class="pager-n pager-arrow' + (pageNum >= pages ? ' is-off' : '') + '" data-page="' + Math.min(pages, pageNum + 1) + '" aria-label="next">&rsaquo;</button>';
    html += '<button type="button" class="pager-n pager-arrow' + (pageNum >= pages ? ' is-off' : '') + '" data-page="' + pages + '" aria-label="last">&raquo;</button>';
    pagerPages.innerHTML = html;
  }

  function applySearch() {
    if (!body) return;
    var q = searchQ;
    var list = body.querySelectorAll('tr[data-user]');
    var matches = [];
    var total = list.length;
    var i;
    for (i = 0; i < total; i++) {
      var tr = list[i];
      var blob = tr.getAttribute('data-q') || '';
      var match = !q || blob.indexOf(q) !== -1;
      if (match) matches.push(tr);
      else tr.classList.add('cpe-row-hide');
    }
    var matchCount = matches.length;
    var pages = perPage > 0 ? Math.max(1, Math.ceil(matchCount / perPage)) : 1;
    if (pageNum > pages) pageNum = pages;
    if (pageNum < 1) pageNum = 1;
    var start = perPage > 0 ? (pageNum - 1) * perPage : 0;
    var end = perPage > 0 ? start + perPage : matchCount;
    var shown = 0;
    for (i = 0; i < matchCount; i++) {
      if (i >= start && i < end) {
        matches[i].classList.remove('cpe-row-hide');
        shown++;
        var td = matches[i].querySelector('.cpe-num');
        if (td) td.textContent = String(i + 1);
      } else {
        matches[i].classList.add('cpe-row-hide');
      }
    }
    if (searchClear) searchClear.classList.toggle('is-on', !!q);
    if (searchMeta) {
      if (q || perPage > 0) {
        searchMeta.hidden = false;
        searchMeta.textContent = (perPage > 0 ? shown + '/' : '') + matchCount;
      } else {
        searchMeta.hidden = true;
        searchMeta.textContent = '';
      }
    }
    syncPerButtons();
    renderPagerPages(matchCount);
  }

  function scheduleSearch() {
    if (searchRaf) cancelAnimationFrame(searchRaf);
    searchRaf = requestAnimationFrame(function () {
      searchRaf = 0;
      applySearch();
    });
  }

  if (searchInp) {
    searchInp.addEventListener('input', function () {
      searchQ = String(searchInp.value || '').toLowerCase().replace(/^\s+|\s+$/g, '');
      pageNum = 1;
      scheduleSearch();
    });
    searchInp.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        searchInp.value = '';
        searchQ = '';
        pageNum = 1;
        scheduleSearch();
      }
    });
  }
  if (searchClear) {
    searchClear.addEventListener('click', function () {
      if (searchInp) {
        searchInp.value = '';
        searchInp.focus();
      }
      searchQ = '';
      pageNum = 1;
      scheduleSearch();
    });
  }
  if (pagerSizes) {
    syncPerButtons();
    pagerSizes.addEventListener('click', function (e) {
      var btn = e.target.closest ? e.target.closest('[data-per]') : null;
      if (!btn) return;
      var v = btn.getAttribute('data-per');
      perPage = v === 'all' ? 0 : parseInt(v, 10) || 15;
      pageNum = 1;
      try { localStorage.setItem('cpeWatchPer', v); } catch (err) {}
      applySearch();
    });
  }
  if (pagerPages) {
    pagerPages.addEventListener('click', function (e) {
      var btn = e.target.closest ? e.target.closest('[data-page]') : null;
      if (!btn || btn.classList.contains('is-off')) return;
      var p = parseInt(btn.getAttribute('data-page'), 10) || 1;
      if (p === pageNum) return;
      pageNum = p;
      applySearch();
    });
  }

  function sortBody() {
    var rows = Array.prototype.slice.call(body.querySelectorAll('tr[data-user]'));
    rows.sort(function (a, b) {
      var oa = a.getAttribute('data-online') === '0' ? 1 : 0;
      var ob = b.getAttribute('data-online') === '0' ? 1 : 0;
      if (oa !== ob) return oa - ob;
      var sa = a.getAttribute('data-state') || '';
      var sb = b.getAttribute('data-state') || '';
      var rank = { bad: 0, auth: 1, gap: 2, fixed: 3, pending: 4, ok: 5 };
      var ra = rank.hasOwnProperty(sa) ? rank[sa] : 9;
      var rb = rank.hasOwnProperty(sb) ? rank[sb] : 9;
      if (ra !== rb) return ra - rb;
      var ua = a.getAttribute('data-user') || '';
      var ub = b.getAttribute('data-user') || '';
      return ua < ub ? -1 : (ua > ub ? 1 : 0);
    });
    for (var i = 0; i < rows.length; i++) body.appendChild(rows[i]);
    applySearch();
  }

  function renderRow(row, flash) {
    if (!row || !row.username) return;
    var empty = document.getElementById('cpeEmpty');
    if (empty) empty.parentNode.removeChild(empty);
    var old = findRow(row.username);
    var tr = document.createElement('tr');
    var state = row.state || 'pending';
    var online = !(row.is_online === 0 || row.is_online === '0' || row.is_online === false);
    tr.setAttribute('data-user', row.username);
    tr.setAttribute('data-state', state);
    tr.setAttribute('data-online', online ? '1' : '0');
    tr.setAttribute('data-ip', row.framed_ip || '');
    tr.setAttribute('data-q', rowSearchBlob(row));
    tr.className = (rowClass(state, online) + (flash ? ' cpe-flash' : '')).replace(/^\s+|\s+$/g, '');
    var ipHtml = '—';
    if (row.framed_ip) {
      ipHtml = (online && row.ip_url)
        ? '<a href="' + esc(row.ip_url) + '" target="_blank" rel="noopener">' + esc(row.framed_ip) + '</a>'
        : esc(row.framed_ip);
    }
    var noteHtml = '<div class="cpe-note-wrap"><div class="cpe-note-cell"><span>' + esc(row.note || '') + '</span>';
    if (online && row.can_cred) {
      noteHtml += '<button type="button" class="cpe-cred-btn" data-cred-user="' + esc(row.username) + '" data-kind="' + esc(row.kind_code || 'ubnt') + '" data-cpe-user="' + esc(row.cpe_user || '') + '">' + esc(credLabel) + '</button>';
    }
    if (online && row.can_fix) {
      noteHtml += '<button type="button" class="cpe-fix-btn" data-fix-user="' + esc(row.username) + '">' + esc(fixLabel) + '</button>';
    }
    noteHtml += '</div></div>';
    tr.innerHTML =
      '<td class="cpe-num" data-label="#">0</td>' +
      '<td class="cpe-ip" data-label="' + esc(lblUser) + '"><div class="cpe-user-cell"><span class="cpe-mark">' + stateIcon(state) + '</span><a href="' + esc(row.url) + '">' + esc(row.username) + '</a></div></td>' +
      '<td class="cpe-ip" data-label="' + esc(lblIp) + '">' + ipHtml + '</td>' +
      '<td data-label="' + esc(lblType) + '">' + esc(row.kind || 'Ubiquiti') + '</td>' +
      '<td class="' + (row.eth_tone === '10' ? 'cpe-eth-10' : (row.eth_tone === 'back' ? 'cpe-eth-back' : 'cpe-eth-ok')) + '" data-label="' + esc(lblEth) + '">' + esc(row.eth_txt || '—') + '</td>' +
      '<td class="ltr cpe-gap-val" data-label="' + esc(lblGap) + '">' + esc(row.gap_txt || '—') + '</td>' +
      '<td data-label="' + esc(lblNote) + '">' + noteHtml + '</td>';
    if (old) old.parentNode.replaceChild(tr, old);
    else body.appendChild(tr);
  }

  var openCredPop = null;
  var openCredVeil = null;
  function closeCredPop() {
    if (openCredPop && openCredPop.parentNode) openCredPop.parentNode.removeChild(openCredPop);
    if (openCredVeil && openCredVeil.parentNode) openCredVeil.parentNode.removeChild(openCredVeil);
    openCredPop = null;
    openCredVeil = null;
  }
  function openCredForm(btn) {
    closeCredPop();
    var user = btn.getAttribute('data-cred-user') || '';
    if (!user) return;
    var veil = document.createElement('div');
    veil.className = 'cpe-cred-veil';
    veil.addEventListener('click', closeCredPop);
    var pop = document.createElement('div');
    pop.className = 'cpe-cred-pop';
    pop.setAttribute('role', 'dialog');
    var savedUser = btn.getAttribute('data-cpe-user') || '';
    var kind = btn.getAttribute('data-kind') || 'ubnt';
    pop.innerHTML =
      '<div class="cpe-cred-title ltr">' + esc(user) + '</div>' +
      '<form data-no-wait="1">' +
      '<label>' + esc(lblDevUser) + '</label>' +
      '<input class="ltr" name="cpe_user" value="" autocomplete="username">' +
      '<label>' + esc(lblDevPass) + '</label>' +
      '<input class="ltr" name="cpe_pass" type="password" value="" placeholder="••••" autocomplete="current-password" required>' +
      '<label>' + esc(lblDevKind) + '</label>' +
      '<select name="cpe_kind">' +
      '<option value="ubnt">Ubiquiti</option>' +
      '<option value="tplink">TP-Link</option>' +
      '<option value="tenda">Tenda</option>' +
      '</select>' +
      '<div class="cpe-cred-acts">' +
      '<button type="button" class="cpe-cred-cancel">' + esc(<?php echo json_encode($isEn ? 'Cancel' : 'إلغاء'); ?>) + '</button>' +
      '<button class="btn sm" type="submit">' + esc(lblSave) + '</button>' +
      '</div>' +
      '</form>';
    var sel = pop.querySelector('select[name="cpe_kind"]');
    var userInp = pop.querySelector('input[name="cpe_user"]');
    function syncUserField() {
      var k = sel ? sel.value : 'ubnt';
      if (!userInp) return;
      if (k === 'tplink') {
        userInp.required = false;
        userInp.placeholder = phDevUserTpl;
        if (userInp.value === 'ubnt' || userInp.value === 'admin') userInp.value = savedUser || '';
      } else {
        userInp.required = true;
        userInp.placeholder = phDevUserDef;
        if (!userInp.value) {
          userInp.value = savedUser || (k === 'tenda' ? 'admin' : 'ubnt');
        }
      }
    }
    if (sel) {
      sel.value = kind;
      sel.addEventListener('change', syncUserField);
    }
    if (userInp) userInp.value = savedUser || (kind === 'tplink' ? '' : (kind === 'tenda' ? 'admin' : 'ubnt'));
    syncUserField();
    document.body.appendChild(veil);
    document.body.appendChild(pop);
    openCredVeil = veil;
    openCredPop = pop;
    var cancel = pop.querySelector('.cpe-cred-cancel');
    if (cancel) cancel.addEventListener('click', closeCredPop);
    var passInp = pop.querySelector('input[name="cpe_pass"]');
    if (passInp) setTimeout(function () { passInp.focus(); }, 30);
    var form = pop.querySelector('form');
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var fd = new FormData(form);
      fd.set('csrf', csrf);
      fd.set('action', 'save_cred');
      fd.set('ajax', '1');
      fd.set('username', user);
      closeCredPop();
      if (window.appBusySet) window.appBusySet({ force: true });
      fetch('cpe_watch.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (window.appBusyDone) window.appBusyDone();
          if (j && j.ok && j.row) {
            upsertRow(j.row);
            if (window.showCornerToast) {
              window.showCornerToast(
                j.login_ok
                  ? <?php echo json_encode($isEn ? 'Saved on subscriber + login OK' : 'انحفظ بهوية المشترك — سليم'); ?>
                  : <?php echo json_encode($isEn ? 'Saved on subscriber, login still failed' : 'انحفظ بهوية المشترك لكن الدخول فشل'); ?>,
                j.login_ok ? 'success' : 'error'
              );
            }
          } else {
            if (j && j.row) upsertRow(j.row);
            if (window.showCornerToast) {
              window.showCornerToast(<?php echo json_encode($isEn ? 'Login failed' : 'فشل الدخول'); ?>, 'error');
            }
          }
        })
        .catch(function () {
          if (window.appBusyDone) window.appBusyDone();
          if (window.showCornerToast) {
            window.showCornerToast(<?php echo json_encode($isEn ? 'Request failed' : 'فشل الطلب'); ?>, 'error');
          }
        });
    });
  }

  if (body) {
    body.addEventListener('click', function (e) {
      var credBtn = e.target.closest ? e.target.closest('[data-cred-user]') : null;
      if (credBtn) {
        e.preventDefault();
        e.stopPropagation();
        openCredForm(credBtn);
        return;
      }
      var btn = e.target.closest ? e.target.closest('[data-fix-user]') : null;
      if (!btn) return;
      e.preventDefault();
      var user = btn.getAttribute('data-fix-user') || '';
      if (!user || btn.disabled) return;
      btn.disabled = true;
      btn.textContent = fixingLabel;
      var fd = new FormData();
      fd.set('csrf', csrf);
      fd.set('action', 'fix_gap');
      fd.set('ajax', '1');
      fd.set('username', user);
      fetch('cpe_watch.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (j && j.ok && j.row) {
            upsertRow(j.row);
            if (window.showCornerToast) {
              window.showCornerToast(<?php echo json_encode($isEn ? 'Reboot sent' : 'تم إرسال الريبوت'); ?>, 'success');
            }
          } else {
            btn.disabled = false;
            btn.textContent = fixLabel;
            if (window.showCornerToast) {
              window.showCornerToast(<?php echo json_encode($isEn ? 'Reboot failed' : 'فشل الريبوت'); ?>, 'error');
            }
          }
        })
        .catch(function () {
          btn.disabled = false;
          btn.textContent = fixLabel;
        });
    });
  }

  function seedQueue(queue) {
    if (!queue || !queue.length) return;
    for (var i = 0; i < queue.length; i++) {
      var q = queue[i];
      if (!findRow(q.username)) renderRow(q, false);
    }
    sortBody();
  }

  function upsertRow(row) {
    renderRow(row, true);
    sortBody();
  }

  var scanQueue = [];
  var scanInFlight = 0;
  var SCAN_PARALLEL = 8;

  function finishScan() {
    busy = false;
    stop = false;
    scanQueue = [];
    scanInFlight = 0;
    scanBtn.classList.remove('is-busy');
    scanBtn.textContent = scanLabel;
    applySearch();
    syncIps(true);
  }

  function setRowIp(tr, ip, ipUrl) {
    if (!tr) return;
    ip = String(ip || '');
    ipUrl = String(ipUrl || '');
    tr.setAttribute('data-ip', ip);
    var cells = tr.querySelectorAll('td.cpe-ip');
    var cell = cells.length > 1 ? cells[1] : null;
    if (cell) {
      if (ip && ipUrl) {
        cell.innerHTML = '<a href="' + esc(ipUrl) + '" target="_blank" rel="noopener">' + esc(ip) + '</a>';
      } else if (ip) {
        cell.textContent = ip;
      } else {
        cell.textContent = '—';
      }
    }
    var q = tr.getAttribute('data-q') || '';
    var oldIp = '';
    var m = q.match(/\b(?:\d{1,3}\.){3}\d{1,3}\b/);
    if (m) oldIp = m[0];
    if (oldIp && ip && oldIp !== ip) {
      tr.setAttribute('data-q', q.split(oldIp).join(ip));
    } else if (ip && q.indexOf(ip.toLowerCase()) === -1) {
      tr.setAttribute('data-q', (q + ' ' + ip).toLowerCase());
    }
  }

  function applyIpMap(map) {
    if (!map || !body) return;
    var list = body.querySelectorAll('tr[data-user]');
    var changed = false;
    for (var i = 0; i < list.length; i++) {
      var tr = list[i];
      var user = tr.getAttribute('data-user') || '';
      if (!user || !map[user]) continue;
      var info = map[user];
      var ip = info.framed_ip || '';
      var online = info.is_online ? 1 : 0;
      var curOnline = tr.getAttribute('data-online') === '1' ? 1 : 0;
      if (online !== curOnline) {
        tr.setAttribute('data-online', String(online));
        tr.classList.toggle('cpe-row-off', !online);
        var q = tr.getAttribute('data-q') || '';
        if (!online && q.indexOf('طافي') === -1) {
          tr.setAttribute('data-q', (q + ' طافي offline').toLowerCase());
        }
        var noteSpan = tr.querySelector('.cpe-note-cell > span');
        if (noteSpan) {
          var noteTxt = noteSpan.textContent || '';
          if (!online && noteTxt.indexOf('طافي') !== 0 && noteTxt.indexOf('Offline') !== 0) {
            noteSpan.textContent = (<?php echo json_encode($isEn ? 'Offline · ' : 'طافي · '); ?>) + noteTxt.replace(/^(طافي|Offline)\s*[·•\-]\s*/i, '');
          } else if (online) {
            noteSpan.textContent = noteTxt.replace(/^(طافي|Offline)\s*[·•\-]\s*/i, '');
          }
        }
        if (!online) {
          var acts = tr.querySelectorAll('.cpe-cred-btn, .cpe-fix-btn');
          for (var a = 0; a < acts.length; a++) {
            if (acts[a].parentNode) acts[a].parentNode.removeChild(acts[a]);
          }
        }
        changed = true;
      }
      var cur = tr.getAttribute('data-ip') || '';
      if (ip !== cur) {
        setRowIp(tr, ip, online ? (info.ip_url || '') : '');
        changed = true;
      } else if (!online) {
        setRowIp(tr, ip, '');
      }
    }
    if (changed && searchQ) scheduleSearch();
  }

  var ipsBusy = false;
  function syncIps(force, done) {
    if (!watchOn || !watchOn.checked) {
      if (typeof done === 'function') done();
      return;
    }
    if (ipsBusy) {
      if (typeof done === 'function') done();
      return;
    }
    ipsBusy = true;
    var users = [];
    if (body) {
      var rows = body.querySelectorAll('tr[data-user]');
      for (var i = 0; i < rows.length; i++) {
        var u = rows[i].getAttribute('data-user');
        if (u) users.push(u);
      }
    }
    var fd = new FormData();
    fd.set('csrf', csrf);
    fd.set('action', 'sync_ips');
    fd.set('ajax', '1');
    if (users.length) fd.set('users', users.join(','));
    if (force) fd.set('force', '1');
    fetch('cpe_watch.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        ipsBusy = false;
        if (j && j.ok && j.ips) {
          applyIpMap(j.ips);
          if (searchQ) scheduleSearch();
        }
        if (typeof done === 'function') done();
      })
      .catch(function () {
        ipsBusy = false;
        if (typeof done === 'function') done();
      });
  }

  function fetchScan(fd, ms) {
    var ctrl = window.AbortController ? new AbortController() : null;
    var timer = setTimeout(function () {
      if (ctrl) ctrl.abort();
    }, ms || 25000);
    var opts = { method: 'POST', body: fd, credentials: 'same-origin' };
    if (ctrl) opts.signal = ctrl.signal;
    return fetch('cpe_watch.php', opts).then(function (r) {
      clearTimeout(timer);
      return r.json();
    }, function (err) {
      clearTimeout(timer);
      throw err;
    });
  }

  function scanPump() {
    if (stop) {
      if (scanInFlight <= 0) finishScan();
      return;
    }
    while (scanInFlight < SCAN_PARALLEL && scanQueue.length) {
      (function (next) {
        scanInFlight++;
        var fd = new FormData();
        fd.set('csrf', csrf);
        fd.set('action', 'scan_one');
        fd.set('ajax', '1');
        fd.set('username', next);
        fetchScan(fd, 25000)
          .then(function (j) {
            scanInFlight--;
            if (j && j.ok && j.row) upsertRow(j.row);
            if (stop) {
              if (scanInFlight <= 0) finishScan();
              return;
            }
            if (!scanQueue.length && scanInFlight <= 0) {
              finishScan();
              return;
            }
            scanPump();
          })
          .catch(function () {
            scanInFlight--;
            if (scanInFlight <= 0 && (!scanQueue.length || stop)) finishScan();
            else scanPump();
          });
      })(scanQueue.shift());
    }
    if (!scanQueue.length && scanInFlight <= 0) {
      finishScan();
    }
  }

  if (scanBtn) {
    scanBtn.addEventListener('click', function () {
      if (busy) {
        stop = true;
        return;
      }
      stop = false;
      busy = true;
      scanInFlight = 0;
      scanBtn.classList.add('is-busy');
      scanBtn.textContent = scanningLabel;
      var fd = new FormData();
      fd.set('csrf', csrf);
      fd.set('action', 'scan_arm');
      fd.set('ajax', '1');
      fetchScan(fd, 40000)
        .then(function (j) {
          scanQueue = [];
          if (j && j.ips) applyIpMap(j.ips);
          if (j && j.queue && j.queue.length) {
            seedQueue(j.queue);
            for (var i = 0; i < j.queue.length; i++) {
              if (j.queue[i].username) scanQueue.push(j.queue[i].username);
            }
          }
          if (!scanQueue.length) {
            finishScan();
            return;
          }
          scanPump();
        })
        .catch(function () { finishScan(); });
    });
  }

  // رقم الصف من الـ PHP قد يتجاوز 15 — طبّق العرض الافتراضي فور التحميل
  applySearch();
  syncIps(false, function () {
    if (watchReady) startScan();
  });
  setInterval(function () { syncIps(false); }, 15000);
})();
</script>
<?php render_footer(); ?>
