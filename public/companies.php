<?php

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login();

if (!function_exists('is_super_admin_user') || !is_super_admin_user()) {
    flash('error', ($lang === 'en') ? 'Super admin only' : 'للمدير العام فقط');
    redirect('index.php');
}

$isEn = ($lang === 'en');
if (function_exists('ensure_platform_companies_schema')) {
    ensure_platform_companies_schema($pdo);
}
if (function_exists('ensure_tenant_sas_accounts_schema')) {
    ensure_tenant_sas_accounts_schema($pdo);
}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'earthlink_vpn_status') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(function_exists('earthlink_vpn_status') ? earthlink_vpn_status() : array('ok' => false, 'connected' => false));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf(post('csrf'))) {
        flash('error', $isEn ? 'Invalid request' : 'طلب غير صالح');
        redirect('companies.php');
    }
    $action = post('action');
    if ($action === 'earthlink_vpn') {
        $back = function_exists('earthlink_vpn_companies_url')
            ? earthlink_vpn_companies_url($pdo)
            : 'companies.php';
        $vpnAction = (string) post('vpn_action', 'save');
        if (!empty($_FILES['ovpn_file']['tmp_name'])) {
            list($upOk, $upErr) = earthlink_vpn_save_upload($_FILES['ovpn_file']['tmp_name']);
            if (!$upOk) {
                flash('error', $upErr !== '' ? $upErr : ($isEn ? 'Upload failed' : 'فشل رفع الملف'));
                redirect($back);
            }
        }
        $vpnUser = trim((string) post('vpn_username', ''));
        $vpnPass = (string) post('vpn_password', '');
        if ($vpnUser !== '' && $vpnPass !== '') {
            earthlink_vpn_save_auth($vpnUser, $vpnPass);
        } elseif ($vpnUser !== '' && function_exists('earthlink_vpn_username')) {
            $meta = earthlink_vpn_read_meta();
            $meta['username'] = $vpnUser;
            earthlink_vpn_write_meta($meta);
        }
        if ($vpnAction === 'connect') {
            $stVpn = earthlink_vpn_helper('start');
            if (!empty($stVpn['connected'])) {
                flash('success', $isEn ? 'Earthlink VPN connected' : 'تم الاتصال بشبكة إيرثلنك');
            } else {
                $errVpn = isset($stVpn['error']) ? (string) $stVpn['error'] : '';
                flash('error', $errVpn === 'auth_failed'
                    ? ($isEn ? 'VPN username or password was rejected' : 'يوزر أو باسورد الـ VPN مرفوض')
                    : ($isEn ? 'VPN connection failed' : 'فشل الاتصال بشبكة إيرثلنك'));
            }
        } elseif ($vpnAction === 'disconnect') {
            earthlink_vpn_helper('stop');
            flash('success', $isEn ? 'Earthlink VPN disconnected' : 'تم قطع اتصال إيرثلنك');
        } else {
            flash('success', $isEn ? 'Saved' : 'تم الحفظ');
        }
        redirect($back);
    }
    if ($action === 'create' || $action === 'save') {
        $id = $action === 'save' ? (int) post('id', '0') : 0;
        $provider = post('provider_type', 'sas');
        list($ok, $msg, $newId) = platform_company_save(
            $pdo,
            $id,
            post('name', ''),
            post('sas_host', ''),
            post('is_active', '1') === '1' || $action === 'create',
            $provider,
            null,
            post('api_alt_host', '')
        );
        $cid = $ok ? ($id > 0 ? $id : (int) $newId) : 0;
        if ($ok && $cid > 0 && !empty($_FILES['logo_file']['tmp_name']) && function_exists('platform_company_store_logo_upload')) {
            $fail = '';
            $saved = platform_company_store_logo_upload($_FILES['logo_file'], $cid, $fail);
            if ($saved) {
                platform_company_save(
                    $pdo,
                    $cid,
                    post('name', ''),
                    post('sas_host', ''),
                    post('is_active', '1') === '1' || $action === 'create',
                    $provider,
                    $saved,
                    post('api_alt_host', '')
                );
            } else {
                $msg .= $isEn ? ' (logo not saved)' : ' (اللوكو ما انحفظ)';
            }
        }
        flash($ok ? 'success' : 'error', $msg);
        if ($ok && $cid > 0) {
            $kind = post('service_kind') === 'ftth' ? 'ftth' : 'wireless';
            try {
                $pdo->prepare('UPDATE platform_companies SET service_kind = :k WHERE id = :id')
                    ->execute(array(':k' => $kind, ':id' => $cid));
            } catch (Exception $eKind) {
            }
        }
        redirect($ok && $cid > 0 ? ('companies.php?id=' . (int) $cid) : 'companies.php');
    }
    if ($action === 'delete') {
        $id = (int) post('id', '0');
        flash(platform_company_delete($pdo, $id) ? 'success' : 'error',
            $isEn ? 'Deleted' : 'تم الحذف');
        redirect('companies.php');
    }
}

$editId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$list = platform_companies_list($pdo, false);
$edit = $editId > 0 ? platform_company_row($pdo, $editId) : null;
$editProvider = $edit && !empty($edit['provider_type'])
    ? platform_company_normalize_provider($edit['provider_type'])
    : 'sas';
$editKind = ($edit && isset($edit['service_kind']) && $edit['service_kind'] === 'ftth') ? 'ftth' : 'wireless';
$actNotes = array();
try {
    $noteRows = $pdo->query(
        "SELECT company_id, label, sas_username, act_note
         FROM tenant_sas_accounts
         WHERE act_via = 'user'"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (is_array($noteRows)) {
        foreach ($noteRows as $nr) {
            $ncid = (int) $nr['company_id'];
            if (!isset($actNotes[$ncid])) {
                $actNotes[$ncid] = array();
            }
            $actNotes[$ncid][] = $nr;
        }
    }
} catch (Exception $eNotes) {
}

$pingById = array();
if (function_exists('dash_platform_company_pings')) {
    $pingPack = dash_platform_company_pings(false);
    if (is_array($pingPack) && !empty($pingPack['rows']) && is_array($pingPack['rows'])) {
        foreach ($pingPack['rows'] as $pr) {
            if (is_array($pr) && isset($pr['id'])) {
                $pingById[(int) $pr['id']] = $pr;
            }
        }
    }
}
$subsByCompany = function_exists('platform_company_subscriber_counts')
    ? platform_company_subscriber_counts($pdo)
    : array();
$vpnSt = function_exists('earthlink_vpn_status') ? earthlink_vpn_status() : array();
$vpnOn = !empty($vpnSt['connected']);
$vpnErr = isset($vpnSt['error']) ? (string) $vpnSt['error'] : '';
$vpnIp = isset($vpnSt['tun_ip']) ? (string) $vpnSt['tun_ip'] : '';
$vpnUserNow = isset($vpnSt['username']) ? (string) $vpnSt['username'] : '';
$hasEarthlinkCo = false;
foreach ($list as $coRow) {
    if (platform_company_normalize_provider(isset($coRow['provider_type']) ? $coRow['provider_type'] : 'sas') === 'earthlink') {
        $hasEarthlinkCo = true;
        break;
    }
}

render_header($isEn ? 'Companies' : 'الشركات', 'companies');
?>
<div class="panel">
    <h2><?php echo e($isEn ? 'Companies' : 'الشركات'); ?></h2>

    <div class="table-wrap" style="margin-bottom:16px">
        <table class="table-compact">
            <thead>
            <tr>
                <th>#</th>
                <th><?php echo e($isEn ? 'Logo' : 'اللوكو'); ?></th>
                <th><?php echo e($isEn ? 'Company name' : 'اسم الشركة'); ?></th>
                <th><?php echo e($isEn ? 'Users' : 'اليوزرات'); ?></th>
                <th><?php echo e($isEn ? 'Type' : 'النوع'); ?></th>
                <th><?php echo e($isEn ? 'Host' : 'الهوست'); ?></th>
                <th><?php echo e($isEn ? 'Ping' : 'البنك'); ?></th>
                <th><?php echo e($isEn ? 'Status' : 'الحالة'); ?></th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$list): ?>
                <tr><td colspan="9" class="msg-empty"><?php echo e($isEn ? 'No companies yet' : 'ماكو شركات بعد'); ?></td></tr>
            <?php endif; ?>
            <?php foreach ($list as $t):
                $prov = platform_company_normalize_provider(isset($t['provider_type']) ? $t['provider_type'] : 'sas');
                $logoUrl = function_exists('platform_company_logo_url') ? platform_company_logo_url($t) : '';
                $cid = (int) $t['id'];
                $userN = isset($subsByCompany[$cid]) ? (int) $subsByCompany[$cid] : 0;
                $pingMs = null;
                if (isset($pingById[$cid]['ms']) && $pingById[$cid]['ms'] !== null && $pingById[$cid]['ms'] !== '') {
                    $pingMs = (float) $pingById[$cid]['ms'];
                }
                $pingTone = 'bad';
                if ($pingMs !== null) {
                    $pingTone = ($pingMs <= 100) ? 'ok' : 'warn';
                }
                $pingText = $pingMs === null ? '—' : (number_format($pingMs, 0) . ' ms');
                ?>
                <tr>
                    <td><?php echo $cid; ?></td>
                    <td>
                        <?php if ($logoUrl !== ''): ?>
                            <img class="co-logo" src="<?php echo e($logoUrl); ?>" alt="">
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>
                    <td>
                        <strong><?php echo e($t['name']); ?></strong>
                        <div style="color:#64748b;font-size:12px;margin-top:2px"><?php echo (isset($t['service_kind']) && $t['service_kind'] === 'ftth') ? 'FTTH' : 'Wireless'; ?></div>
                        <?php if (!empty($actNotes[$cid])): ?>
                            <div style="color:#9a3412;font-size:12px;font-weight:700;margin-top:4px">
                                <?php echo e($isEn
                                    ? 'Activation was found disabled by reseller management; a second activation method will be used.'
                                    : 'تم الكشف عن وجود تعطيل في خاصية التفعيل من قبل ادارة الرسلر , سيتم اعتماد طريقة تفعيل ثانية'); ?>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td class="ltr" style="font-weight:800"><?php echo number_format($userN); ?></td>
                    <td>
                        <?php echo e($prov === 'earthlink' ? 'Earthlink' : 'SAS'); ?>
                        <?php if ($prov === 'earthlink'): ?>
                            <div id="earthlinkVpnRow" style="font-size:12px;font-weight:800;margin-top:2px;color:<?php echo $vpnOn ? '#15803d' : '#b91c1c'; ?>">
                                <?php echo e($vpnOn
                                    ? (($isEn ? 'VPN connected' : 'VPN متصل') . ($vpnIp !== '' ? ' — ' . $vpnIp : ''))
                                    : ($isEn ? 'VPN disconnected' : 'VPN غير متصل')); ?>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td class="ltr"><?php echo e($t['sas_host']); ?></td>
                    <td>
                        <span class="co-ping <?php echo e($pingTone); ?>" data-co-ping="<?php echo $cid; ?>">
                            <span class="ltr"><?php echo e($pingText); ?></span>
                        </span>
                    </td>
                    <td><?php echo !empty($t['is_active']) ? e($isEn ? 'Active' : 'نشطة') : e($isEn ? 'Off' : 'موقوفة'); ?></td>
                    <td class="actions" style="gap:6px">
                        <a class="co-btn edit" href="companies.php?id=<?php echo $cid; ?>"><?php echo e($isEn ? 'Edit' : 'تعديل'); ?></a>
                        <form method="post" class="inline-form" onsubmit="return confirm(<?php echo json_encode($isEn ? 'Delete company?' : 'حذف الشركة؟'); ?>);">
                            <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?php echo $cid; ?>">
                            <button class="co-btn del" type="submit"><?php echo e($isEn ? 'Delete' : 'حذف'); ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <button class="btn" type="button" id="coAddToggle"><?php echo e($edit ? ($isEn ? 'Edit company' : 'تعديل شركة') : ($isEn ? 'Add company' : 'إضافة شركة')); ?></button>
    <form method="post" id="coAddBox" class="panel" style="padding:14px;max-width:560px;margin-top:12px" enctype="multipart/form-data" <?php echo $edit ? '' : 'hidden'; ?>>
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="<?php echo $edit ? 'save' : 'create'; ?>">
        <?php if ($edit): ?>
            <input type="hidden" name="id" value="<?php echo (int) $edit['id']; ?>">
        <?php endif; ?>
        <div class="form-grid cols-2">
            <div>
                <label><?php echo e($isEn ? 'Company name' : 'اسم الشركة'); ?></label>
                <input name="name" required value="<?php echo e($edit ? $edit['name'] : ''); ?>">
            </div>
            <div>
                <label><?php echo e($isEn ? 'Type' : 'النوع'); ?></label>
                <select name="provider_type" id="coProviderType">
                    <option value="sas" <?php echo $editProvider === 'sas' ? 'selected' : ''; ?>>SAS</option>
                    <option value="earthlink" <?php echo $editProvider === 'earthlink' ? 'selected' : ''; ?>>Earthlink</option>
                </select>
            </div>
            <div>
                <label><?php echo e($isEn ? 'Service' : 'خدماته'); ?></label>
                <select name="service_kind">
                    <option value="wireless" <?php echo $editKind !== 'ftth' ? 'selected' : ''; ?>>Wireless</option>
                    <option value="ftth" <?php echo $editKind === 'ftth' ? 'selected' : ''; ?>>FTTH</option>
                </select>
            </div>
            <div style="grid-column:1/-1">
                <label id="coPrimaryApiLabel"><?php echo e($editProvider === 'earthlink'
                    ? ($isEn ? 'Primary API (via VPN)' : 'API الأساسي (عبر VPN)')
                    : ($isEn ? 'Primary API' : 'API الأساسي')); ?></label>
                <input class="ltr" name="sas_host" id="coPrimaryApi" required
                       value="<?php echo e($edit ? $edit['sas_host'] : ''); ?>"
                       placeholder="<?php echo e($editProvider === 'earthlink' ? 'admin.earthlink.iq' : 'net.reseller.com'); ?>">
            </div>
            <div style="grid-column:1/-1" id="coAltHostWrap">
                <label id="coAltApiLabel"><?php echo e($editProvider === 'earthlink'
                    ? ($isEn ? 'Backup API (optional)' : 'API الاحتياطي (اختياري)')
                    : ($isEn ? 'Backup API (optional)' : 'API الاحتياطي (اختياري)')); ?></label>
                <input class="ltr" name="api_alt_host" id="coAltApi"
                       value="<?php echo e($edit && !empty($edit['api_alt_host']) ? $edit['api_alt_host'] : ''); ?>"
                       placeholder="<?php echo e($editProvider === 'earthlink' ? 'api.spicywifi-iq.com/earthlink-api' : 'net.reseller.com'); ?>">
            </div>
            <div style="grid-column:1/-1">
                <label><?php echo e($isEn ? 'Company logo (optional)' : 'لوكو الشركة (اختياري)'); ?></label>
                <input type="file" name="logo_file" accept="image/png,image/jpeg,image/gif,image/webp">
                <?php
                $editLogo = $edit && function_exists('platform_company_logo_url') ? platform_company_logo_url($edit) : '';
                if ($editLogo !== ''): ?>
                    <div style="margin-top:8px"><img class="co-logo co-logo-lg" src="<?php echo e($editLogo); ?>" alt=""></div>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($edit): ?>
        <label class="toggle" style="display:flex;gap:8px;align-items:center;margin:10px 0">
            <input type="checkbox" name="is_active" value="1"<?php echo !empty($edit['is_active']) ? ' checked' : ''; ?>>
            <span><?php echo e($isEn ? 'Active' : 'نشطة'); ?></span>
        </label>
        <?php endif; ?>
        <div class="actions" style="margin-top:12px">
            <button class="btn" type="submit"><?php echo e($edit ? t('save') : ($isEn ? 'Add' : 'إضافة')); ?></button>
            <?php if ($edit): ?>
                <a class="btn ghost" href="companies.php"><?php echo e($isEn ? 'Cancel' : 'إلغاء'); ?></a>
            <?php endif; ?>
        </div>
    </form>

    <?php if ($hasEarthlinkCo || $editProvider === 'earthlink'): ?>
    <div class="panel" id="earthlinkVpnBox" style="padding:14px;max-width:560px;margin-top:16px">
        <h3 style="margin:0 0 6px"><?php echo e($isEn ? 'Earthlink network' : 'شبكة إيرثلنك'); ?></h3>
        <p class="meta" style="margin-top:0">
            <?php echo e($isEn
                ? 'Connect the Earthlink VPN so the portal can use admin.earthlink.iq and reach subscriber radios.'
                : 'اتصل بشبكة إيرثلنك حتى تستخدم البوابة admin.earthlink.iq وتصل لراديوات المشتركين.'); ?>
        </p>
        <p id="earthlinkVpnState" style="font-weight:800;margin:10px 0;color:<?php echo $vpnOn ? '#15803d' : '#b91c1c'; ?>">
            <?php
            if ($vpnOn) {
                echo e(($isEn ? 'Connected' : 'متصل') . ($vpnIp !== '' ? ' — ' . $vpnIp : ''));
            } else {
                echo e($isEn ? 'Disconnected' : 'غير متصل');
                if ($vpnErr === 'auth_failed') {
                    echo e($isEn ? ' — login rejected' : ' — اليوزر أو الباسورد مرفوض');
                }
            }
            ?>
        </p>
        <p class="meta">
            <?php echo e(!empty($vpnSt['has_config'])
                ? ($isEn ? 'OVPN file is saved.' : 'ملف OVPN محفوظ.')
                : ($isEn ? 'No OVPN file yet.' : 'ماكو ملف OVPN بعد.')); ?>
            <?php if (!empty($vpnSt['config_at'])): ?>
                <?php echo e(' — ' . $vpnSt['config_at']); ?>
            <?php endif; ?>
        </p>
        <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="earthlink_vpn">
            <div class="form-grid cols-2">
                <div>
                    <label><?php echo e($isEn ? 'VPN username' : 'يوزر OVPN'); ?></label>
                    <input class="ltr" name="vpn_username" value="<?php echo e($vpnUserNow); ?>" autocomplete="off">
                </div>
                <div>
                    <label><?php echo e($isEn ? 'VPN password' : 'باسورد OVPN'); ?></label>
                    <input class="ltr" type="password" name="vpn_password" value="" autocomplete="new-password" placeholder="<?php echo e(!empty($vpnSt['has_auth']) ? ($isEn ? 'Leave blank to keep' : 'اتركه فارغ للإبقاء') : ''); ?>">
                </div>
            </div>
            <label style="display:block;margin-top:10px"><?php echo e($isEn ? 'OVPN file' : 'ملف OVPN'); ?>
                <input type="file" name="ovpn_file" accept=".ovpn,.conf,application/x-openvpn-profile">
            </label>
            <div class="actions" style="margin-top:12px">
                <button class="btn" type="submit" name="vpn_action" value="save"><?php echo e($isEn ? 'Save' : 'حفظ'); ?></button>
                <button class="btn" type="submit" name="vpn_action" value="connect"><?php echo e($isEn ? 'Connect' : 'اتصال'); ?></button>
                <button class="btn ghost" type="submit" name="vpn_action" value="disconnect"><?php echo e($isEn ? 'Disconnect' : 'قطع الاتصال'); ?></button>
            </div>
        </form>
    </div>
    <?php endif; ?>
</div>
<style>
.co-logo { width:28px; height:28px; object-fit:contain; vertical-align:middle; background:transparent; }
.co-logo-lg { width:56px; height:56px; }
.co-ping { display:inline-flex; align-items:center; gap:8px; font-weight:800; }
.co-ping.ok { color:#15803d; }
.co-ping.warn { color:#a16207; }
.co-ping.bad { color:#b91c1c; }
.co-btn { display:inline-flex; align-items:center; height:32px; padding:0 12px; border-radius:10px; font-weight:800; font-size:13px; text-decoration:none; border:0; cursor:pointer; }
.co-btn.edit { background:#dcfce7; color:#166534; }
.co-btn.del { background:#fee2e2; color:#991b1b; }
</style>
<script>
(function () {
  var btn = document.getElementById('coAddToggle');
  var box = document.getElementById('coAddBox');
  if (btn && box) {
    btn.addEventListener('click', function () {
      box.hidden = !box.hidden;
      if (!box.hidden) {
        var first = box.querySelector('input[name="name"]');
        if (first) first.focus();
      }
    });
  }
  function paintPing(el, ms) {
    if (!el) return;
    el.classList.remove('ok', 'warn', 'bad');
    var span = el.querySelector('.ltr') || el;
    if (ms === null || ms === undefined || ms === '') {
      el.classList.add('bad');
      span.textContent = '—';
      return;
    }
    var n = Math.round(Number(ms));
    el.classList.add(n <= 100 ? 'ok' : 'warn');
    span.textContent = n + ' ms';
  }
  fetch('index.php?ajax=dash_company_pings', { credentials: 'same-origin', cache: 'no-store' })
    .then(function (r) { return r.json(); })
    .then(function (data) {
      if (!data || !data.rows) return;
      data.rows.forEach(function (row) {
        if (!row || !row.id) return;
        paintPing(document.querySelector('[data-co-ping="' + row.id + '"]'), row.ms);
      });
    })
    .catch(function () {});
  var prov = document.getElementById('coProviderType');
  var primary = document.getElementById('coPrimaryApi');
  var alt = document.getElementById('coAltApi');
  var primaryLbl = document.getElementById('coPrimaryApiLabel');
  function paintApiFields() {
    if (!prov || !primary) return;
    var el = prov.value === 'earthlink';
    primary.placeholder = el ? 'admin.earthlink.iq' : 'net.reseller.com';
    if (alt) alt.placeholder = el ? 'api.spicywifi-iq.com/earthlink-api' : 'net.reseller.com';
    if (primaryLbl) primaryLbl.textContent = el
      ? <?php echo json_encode($isEn ? 'Primary API (via VPN)' : 'API الأساسي (عبر VPN)'); ?>
      : <?php echo json_encode($isEn ? 'Primary API' : 'API الأساسي'); ?>;
    if (el && !primary.value) primary.value = 'admin.earthlink.iq';
    if (el && alt && !alt.value) alt.value = 'api.spicywifi-iq.com/earthlink-api';
  }
  if (prov) {
    prov.addEventListener('change', paintApiFields);
  }
  var vpnBox = document.getElementById('earthlinkVpnState');
  var vpnRow = document.getElementById('earthlinkVpnRow');
  if (vpnBox || vpnRow) {
    setInterval(function () {
      fetch('companies.php?ajax=earthlink_vpn_status', { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j) return;
          var on = !!j.connected;
          var ip = j.tun_ip ? (' — ' + j.tun_ip) : '';
          if (vpnBox) {
            vpnBox.style.color = on ? '#15803d' : '#b91c1c';
            vpnBox.textContent = (on
              ? <?php echo json_encode($isEn ? 'Connected' : 'متصل'); ?>
              : <?php echo json_encode($isEn ? 'Disconnected' : 'غير متصل'); ?>) + (on ? ip : '');
          }
          if (vpnRow) {
            vpnRow.style.color = on ? '#15803d' : '#b91c1c';
            vpnRow.textContent = (on
              ? <?php echo json_encode($isEn ? 'VPN connected' : 'VPN متصل'); ?>
              : <?php echo json_encode($isEn ? 'VPN disconnected' : 'VPN غير متصل'); ?>) + (on ? ip : '');
          }
        })
        .catch(function () {});
    }, 5000);
  }
})();
</script>
<?php render_footer(); ?>
