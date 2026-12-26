<?php

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login();

$me = current_admin();
if (!$me || $me['id'] <= 0) {
    flash('error', $lang === 'en' ? 'Re-login required' : 'سجّل دخول من جديد');
    redirect('login.php');
}

$row = get_admin_user($pdo, $me['id']);
if (!$row) {
    flash('error', $lang === 'en' ? 'User not found' : 'المستخدم مو موجود');
    redirect('index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['setup_wizard'])) {
    if (!verify_csrf(post('csrf'))) {
        if (post('ajax') === '1') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array('ok' => false, 'error' => 'csrf'));
            exit;
        }
        flash('error', $lang === 'en' ? 'Invalid request' : 'طلب غير صالح');
        redirect('profile.php');
    }
    $action = post('action');

    if ($action === 'profile') {
        $display = trim((string) post('display_name', ''));
        $phone = trim((string) post('phone', ''));
        if ($display === '') {
            flash('error', $lang === 'en' ? 'Name required' : 'الاسم مطلوب');
            redirect('profile.php');
        }
        update_admin_user_meta($pdo, $me['id'], $display, null);
        $_SESSION['admin_display_name'] = $display;
        $avatar = isset($row['avatar_path']) ? (string) $row['avatar_path'] : '';
        if (!empty($_FILES['avatar']['tmp_name']) && is_uploaded_file($_FILES['avatar']['tmp_name'])) {
            $ext = strtolower(pathinfo($_FILES['avatar']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, array('png', 'jpg', 'jpeg', 'webp', 'gif'), true)) {
                $dir = dirname(__DIR__) . '/public/uploads/avatars';
                if (!is_dir($dir)) {
                    @mkdir($dir, 0755, true);
                }
                $fname = 'u' . (int) $me['id'] . '_' . time() . '.' . $ext;
                if (@move_uploaded_file($_FILES['avatar']['tmp_name'], $dir . '/' . $fname)) {
                    $avatar = 'uploads/avatars/' . $fname;
                }
            }
        }
        try {
            $pdo->prepare('UPDATE admin_users SET phone = :p, avatar_path = :a WHERE id = :id')
                ->execute(array(
                    ':p' => $phone !== '' ? $phone : null,
                    ':a' => $avatar !== '' ? $avatar : null,
                    ':id' => (int) $me['id'],
                ));
        } catch (Exception $e) {
        }
        activity_log($pdo, null, 'system', $me['id'], 'profile_update', 'تحديث البروفايل', $display);
        flash('success', $lang === 'en' ? 'Profile saved' : 'تم حفظ البروفايل');
        redirect('profile.php');
    }

    if ($action === 'password') {
        $new = (string) post('new_password', '');
        $new2 = (string) post('new_password2', '');
        if (strlen($new) < 4) {
            flash('error', $lang === 'en' ? 'Password too short (min 4)' : 'الرمز قصير (أقل شي 4)');
            redirect('profile.php');
        }
        if ($new !== $new2) {
            flash('error', $lang === 'en' ? 'Passwords do not match' : 'الرمزين مو متطابقين');
            redirect('profile.php');
        }
        change_user_password($pdo, $me['id'], $new);
        activity_log($pdo, null, 'system', $me['id'], 'password_change', 'تغيير رمز الدخول من البروفايل', $me['username']);
        flash('success', $lang === 'en' ? 'Password updated' : 'تم تغيير كلمة المرور');
        redirect('profile.php');
    }

    if ($action === 'tower_watch') {
        $cpeFile = __DIR__ . '/../includes/cpe_check.php';
        if (is_file($cpeFile)) {
            require_once $cpeFile;
        }
        $cpeTid = !empty($me['tenant_id']) ? (int) $me['tenant_id'] : 1;
        $on = post('on') === '1';
        $okSet = $cpeTid > 1 && function_exists('cpe_watch_set') && cpe_watch_set($pdo, $cpeTid, $on);
        if (post('ajax') === '1') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array('ok' => (bool) $okSet, 'on' => $on ? 1 : 0));
            exit;
        }
        flash($okSet ? 'success' : 'error', $okSet
            ? ($on
                ? ($lang === 'en' ? 'Subscriber watch is on' : 'تم تفعيل متابعة المشتركين')
                : ($lang === 'en' ? 'Subscriber watch is off' : 'تم إيقاف متابعة المشتركين'))
            : ($lang === 'en' ? 'Save failed' : 'فشل الحفظ'));
        redirect('profile.php');
    }

    if ($action === 'tower') {
        $cpeFile = __DIR__ . '/../includes/cpe_check.php';
        if (is_file($cpeFile)) {
            require_once $cpeFile;
        }
        $cpeTid = !empty($me['tenant_id']) ? (int) $me['tenant_id'] : 1;
        if ($cpeTid <= 1) {
            flash('error', $lang === 'en' ? 'Tower login belongs to the agency only' : 'باسورد البرج يخص الوكالة فقط');
            redirect('profile.php');
        }
        $watchOnSave = post('cpe_watch_on') === '1';
        if (!$watchOnSave) {
            $okOff = function_exists('cpe_watch_set') && cpe_watch_set($pdo, $cpeTid, false);
            flash($okOff ? 'success' : 'error', $okOff
                ? ($lang === 'en' ? 'Subscriber watch is off' : 'تم إيقاف متابعة المشتركين')
                : ($lang === 'en' ? 'Save failed' : 'فشل الحفظ'));
            redirect('profile.php');
        }
        $cpeUser = trim((string) post('cpe_user', ''));
        $cpePass = (string) post('cpe_pass', '');
        if (trim($cpePass) === '') {
            flash('error', $lang === 'en' ? 'Tower password is required' : 'باسورد البرج مطلوب');
            redirect('profile.php');
        }
        if ($cpeUser === '') {
            $cpeUser = 'ubnt';
        }
        $okTower = function_exists('cpe_agency_creds_save') && cpe_agency_creds_save($pdo, $cpeTid, $cpeUser, $cpePass);
        if ($okTower && function_exists('cpe_agency_pass_extra_save')) {
            $extraSave = isset($_POST['cpe_pass_extra']) && is_array($_POST['cpe_pass_extra']) ? $_POST['cpe_pass_extra'] : array();
            cpe_agency_pass_extra_save($pdo, $cpeTid, $extraSave);
        }
        if ($okTower && function_exists('cpe_agency_user_extra_save')) {
            $extraUsers = isset($_POST['cpe_user_extra']) && is_array($_POST['cpe_user_extra']) ? $_POST['cpe_user_extra'] : array();
            cpe_agency_user_extra_save($pdo, $cpeTid, $extraUsers);
        }
        if ($okTower && function_exists('cpe_watch_set')) {
            cpe_watch_set($pdo, $cpeTid, true);
        }
        flash($okTower ? 'success' : 'error', $okTower
            ? ($lang === 'en' ? 'Tower login saved' : 'تم حفظ يوزر وباسورد البرج')
            : ($lang === 'en' ? 'Save failed' : 'فشل الحفظ'));
        redirect('profile.php');
    }

    redirect('profile.php');
}

$role = normalize_admin_role(isset($row['role']) ? $row['role'] : $me['role']);
$cpeUserNow = 'ubnt';
$cpePassNow = '';
$cpeExtraNow = array();
$cpeUserExtraNow = array();
$cpeWatchOnNow = false;
$cpeFileView = __DIR__ . '/../includes/cpe_check.php';
if (is_file($cpeFileView)) {
    require_once $cpeFileView;
    $cpeTidView = !empty($me['tenant_id']) ? (int) $me['tenant_id'] : 1;
    if ($cpeTidView > 1 && function_exists('cpe_agency_creds')) {
        list($cpeUserNow, $cpePassNow) = cpe_agency_creds($pdo, $cpeTidView, isset($config) ? $config : null);
    }
    if ($cpeTidView > 1 && function_exists('cpe_agency_pass_extra')) {
        $cpeExtraNow = cpe_agency_pass_extra($pdo, $cpeTidView);
    }
    if ($cpeTidView > 1 && function_exists('cpe_agency_user_extra')) {
        $cpeUserExtraNow = cpe_agency_user_extra($pdo, $cpeTidView);
    }
    if ($cpeTidView > 1 && function_exists('cpe_watch_flag')) {
        $cpeWatchOnNow = cpe_watch_flag($pdo, $cpeTidView);
    }
}
$waveOuter = '';
$waveInner = '';
for ($wi = 0; $wi <= 160; $wi++) {
    $ang = ($wi / 160) * 6.28318530718;
    $ro = 92 + 8 * sin(13 * $ang);
    $ri = 78 + 5 * sin(13 * $ang + 0.4);
    $waveOuter .= ($wi === 0 ? 'M' : 'L') . round(110 + $ro * cos($ang), 1) . ' ' . round(110 + $ro * sin($ang), 1) . ' ';
    $waveInner .= ($wi === 0 ? 'M' : 'L') . round(110 + $ri * cos($ang), 1) . ' ' . round(110 + $ri * sin($ang), 1) . ' ';
}
$waveOuter .= 'Z';
$waveInner .= 'Z';
$avatarLetter = function_exists('mb_substr')
    ? mb_substr((string) $row['display_name'], 0, 1, 'UTF-8')
    : substr((string) $row['display_name'], 0, 1);
render_header($lang === 'en' ? 'My profile' : 'بروفايلي', 'profile');
?>
<style>
.me-page { display:flex; flex-direction:column; gap:16px; }
.me-hero, .me-edit {
  background:#fff;
  border:1px solid #e2e8f0;
  border-radius:22px;
  box-shadow:0 10px 30px rgba(15,23,42,.06);
}
.me-hero {
  display:grid;
  grid-template-columns:220px minmax(0,1fr);
  gap:18px 28px;
  align-items:center;
  padding:22px;
}
.me-portrait { display:flex; flex-direction:column; align-items:center; gap:10px; }
.me-frame { position:relative; width:168px; height:168px; }
.me-wave { position:absolute; inset:0; width:100%; height:100%; }
.me-photo {
  position:absolute;
  left:50%; top:50%;
  width:112px; height:112px;
  transform:translate(-50%,-50%);
  border-radius:50%;
  overflow:hidden;
  display:flex; align-items:center; justify-content:center;
  background:linear-gradient(160deg,#dbeafe,#eff6ff);
  color:#1d4ed8;
  font-size:42px; font-weight:800;
  box-shadow:0 0 0 4px #fff;
}
.me-photo img { width:100%; height:100%; object-fit:cover; display:block; }
.me-upload {
  position:relative;
  display:inline-flex; align-items:center; gap:8px;
  min-height:40px; padding:0 14px;
  border-radius:999px;
  background:#0f172a; color:#fff;
  font-weight:800; font-size:13px;
  cursor:pointer;
}
.me-upload input { position:absolute; width:1px; height:1px; opacity:0; }
.me-file { min-height:16px; margin:0; color:#64748b; font-size:12px; font-weight:700; text-align:center; }
.me-fields { display:grid; grid-template-columns:1fr 1fr; gap:12px; min-width:0; }
.me-fields .me-wide { grid-column:1 / -1; }
.me-kicker { margin:0; color:#64748b; font-weight:800; font-size:13px; }
.me-title { margin:2px 0 0; font-size:26px; line-height:1.2; }
.me-actions { display:flex; justify-content:flex-end; gap:8px; flex-wrap:wrap; }
.me-edit { padding:18px; }
.me-edit h2 { margin:0 0 4px; }
.me-edit-grid {
  display:grid;
  grid-template-columns:1.1fr .9fr .9fr;
  gap:14px;
  margin-top:14px;
}
.me-box {
  border:1px solid #e2e8f0;
  background:#f8fafc;
  border-radius:16px;
  padding:14px;
  min-width:0;
  display:flex;
  flex-direction:column;
  gap:8px;
}
.me-box h3 { margin:0; font-size:15px; }
.me-box p { margin:0; color:#64748b; font-size:13px; font-weight:700; }
.me-box label { font-weight:800; font-size:13px; }
.me-box input { width:100%; box-sizing:border-box; }
.me-box .toggle { margin:2px 0 4px; }
.me-box .toggle input { width:1px; height:1px; }
.me-tower-cred[hidden], .me-pass[hidden] { display:none !important; }
@media (max-width:980px) {
  .me-edit-grid { grid-template-columns:1fr 1fr; }
}
@media (max-width:720px) {
  .me-hero, .me-fields, .me-edit-grid { grid-template-columns:1fr; }
  .me-hero { padding:16px; }
  .me-title { font-size:22px; }
  .me-actions { justify-content:stretch; }
  .me-actions .btn { width:100%; }
}
</style>
<div class="me-page">
<form class="me-hero" method="post" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="action" value="profile">
    <div class="me-portrait">
        <div class="me-frame">
            <svg class="me-wave" viewBox="0 0 220 220" aria-hidden="true">
                <path d="<?php echo e($waveOuter); ?>" fill="none" stroke="#1d4ed8" stroke-width="2.4"></path>
                <path d="<?php echo e($waveInner); ?>" fill="none" stroke="#93c5fd" stroke-width="1.6"></path>
            </svg>
            <div class="me-photo"><?php
                if (!empty($row['avatar_path'])):
                    ?><img src="<?php echo e($row['avatar_path']); ?>" alt=""><?php
                else:
                    echo e($avatarLetter);
                endif;
            ?></div>
        </div>
        <label class="me-upload">
            <input type="file" name="avatar" accept="image/*" id="meAvatar">
            <span><?php echo e($lang === 'en' ? 'Upload photo' : 'رفع الصورة'); ?></span>
        </label>
        <p class="me-file" id="meFileName"></p>
    </div>
    <div>
        <p class="me-kicker">@<?php echo e($row['username']); ?> · <?php echo e(admin_role_label($role, $lang)); ?></p>
        <h2 class="me-title"><?php echo e($row['display_name']); ?></h2>
        <div class="me-fields" style="margin-top:14px">
            <div>
                <label><?php echo e($lang === 'en' ? 'Login username' : 'اسم الدخول'); ?></label>
                <input value="<?php echo e($row['username']); ?>" disabled>
            </div>
            <div>
                <label><?php echo e($lang === 'en' ? 'Display name' : 'الاسم الظاهر'); ?></label>
                <input name="display_name" value="<?php echo e($row['display_name']); ?>" required>
            </div>
            <div>
                <label><?php echo e($lang === 'en' ? 'Phone' : 'رقم الهاتف'); ?></label>
                <input class="ltr" name="phone" value="<?php echo e(isset($row['phone']) ? $row['phone'] : ''); ?>">
            </div>
            <div class="me-actions me-wide">
                <button class="btn" type="submit"><?php echo e($lang === 'en' ? 'Save profile' : 'حفظ البروفايل'); ?></button>
            </div>
        </div>
    </div>
</form>
<?php
$setupInfo = function_exists('portal_setup_row') ? portal_setup_row($pdo, (int) $me['id']) : array();
$setupBrand = isset($setupInfo['brand_name']) ? trim((string) $setupInfo['brand_name']) : '';
$setupActivity = isset($setupInfo['activity_name']) ? trim((string) $setupInfo['activity_name']) : '';
$setupHolder = isset($setupInfo['master_holder']) ? trim((string) $setupInfo['master_holder']) : '';
$setupPan = isset($setupInfo['master_pan']) ? trim((string) $setupInfo['master_pan']) : '';
$setupMasterOn = !empty($setupInfo['master_on']) && $setupPan !== '' && $setupHolder !== '';
$infoBlank = '******';
?>
<section class="me-edit">
    <h2><?php echo e($lang === 'en' ? 'Edit details' : 'تعديل المعلومات'); ?></h2>
    <p class="me-kicker"><?php echo e($lang === 'en' ? 'Office, your password, and the tower login for subscriber radios.' : 'المكتب، كلمة مرورك، ودخول البرج لأجهزة المشتركين.'); ?></p>
    <div class="me-edit-grid">
        <div class="me-box">
            <h3><?php echo e($lang === 'en' ? 'Office' : 'المكتب'); ?></h3>
            <label><?php echo e($lang === 'en' ? 'Office or company' : 'اسم المكتب أو الشركة'); ?></label>
            <input value="<?php echo e($setupBrand !== '' ? $setupBrand : $infoBlank); ?>" disabled>
            <label><?php echo e($lang === 'en' ? 'Activity' : 'نشاط المكتب'); ?></label>
            <input value="<?php echo e($setupActivity !== '' ? $setupActivity : $infoBlank); ?>" disabled>
            <label><?php echo e($lang === 'en' ? 'Master card' : 'حساب الماستر'); ?></label>
            <?php
            $masterColor = $setupMasterOn ? '#16a34a' : '#dc2626';
            $masterText = $setupMasterOn
                ? (($lang === 'en' ? 'On' : 'مفعّل') . ' — ' . $setupPan . ' — ' . $setupHolder)
                : $infoBlank;
            ?>
            <input value="<?php echo e($masterText); ?>" disabled style="color:<?php echo $masterColor; ?>;-webkit-text-fill-color:<?php echo $masterColor; ?>;font-weight:800;opacity:1">
            <div class="me-actions">
                <a class="btn" href="profile.php?setup=1"><?php echo e($lang === 'en' ? 'Edit office' : 'تعديل المكتب'); ?></a>
            </div>
        </div>
        <?php if (!empty($cpeTidView) && (int) $cpeTidView > 1): ?>
        <form class="me-box" method="post">
            <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="tower">
            <h3><?php echo e($lang === 'en' ? 'Tower login' : 'باسورد البرج'); ?></h3>
            <p><?php echo e($lang === 'en' ? 'Turn watch on, then enter the shared user and password for subscriber radios.' : 'فعّل المتابعة، ثم أدخل اليوزر والباسورد الموحّد لأجهزة المشتركين.'); ?></p>
            <label class="toggle" for="meTowerWatch">
                <input type="checkbox" name="cpe_watch_on" id="meTowerWatch" value="1" <?php echo $cpeWatchOnNow ? 'checked' : ''; ?>>
                <span class="toggle-ui" aria-hidden="true"></span>
                <span class="toggle-text"><?php echo e($lang === 'en' ? 'Watch subscribers' : 'تفعيل متابعة المشتركين'); ?></span>
            </label>
            <div class="me-tower-cred" id="meTowerCred" <?php echo $cpeWatchOnNow ? '' : 'hidden'; ?>>
                <label><?php echo e($lang === 'en' ? 'User' : 'اليوزر'); ?></label>
                <input class="ltr" name="cpe_user" value="<?php echo e($cpeUserNow !== '' ? $cpeUserNow : 'ubnt'); ?>" autocomplete="off">
                <div id="meTowerUserExtra">
                    <?php
                    if (!$cpeUserExtraNow) {
                        $cpeUserExtraNow = array('');
                    }
                    foreach ($cpeUserExtraNow as $cpeUserExtraOne):
                    ?>
                    <label><?php echo e($lang === 'en' ? 'Another user' : 'يوزر ثاني'); ?></label>
                    <input class="ltr" name="cpe_user_extra[]" value="<?php echo e($cpeUserExtraOne); ?>" autocomplete="off">
                    <?php endforeach; ?>
                </div>
                <label><?php echo e($lang === 'en' ? 'Password' : 'الباسورد'); ?></label>
                <input class="ltr" name="cpe_pass" value="<?php echo e($cpePassNow); ?>" autocomplete="off">
                <div id="meTowerExtra">
                    <?php
                    if (!$cpeExtraNow) {
                        $cpeExtraNow = array('');
                    }
                    foreach ($cpeExtraNow as $cpeExtraOne):
                    ?>
                    <label><?php echo e($lang === 'en' ? 'Another password' : 'باسورد ثاني'); ?></label>
                    <input class="ltr" name="cpe_pass_extra[]" value="<?php echo e($cpeExtraOne); ?>" autocomplete="off">
                    <?php endforeach; ?>
                </div>
                <div class="me-actions">
                    <button class="btn ghost" type="button" id="meTowerAddUser">+</button>
                    <button class="btn ghost" type="button" id="meTowerAddPass">+</button>
                    <button class="btn" type="submit"><?php echo e($lang === 'en' ? 'Save tower login' : 'حفظ باسورد البرج'); ?></button>
                </div>
            </div>
        </form>
        <?php endif; ?>
        <div class="me-box">
            <h3><?php echo e($lang === 'en' ? 'Password' : 'كلمة المرور'); ?></h3>
            <p><?php echo e($lang === 'en' ? 'Open the fields only when you want a new password.' : 'الحقول تنفتح بس لما تريد كلمة مرور جديدة.'); ?></p>
            <button class="btn" type="button" id="mePassBtn"><?php echo e($lang === 'en' ? 'Change password' : 'تغيير كلمة المرور'); ?></button>
            <form method="post" id="mePassForm" class="me-pass" hidden>
                <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="action" value="password">
                <label><?php echo e($lang === 'en' ? 'New password' : 'كلمة المرور الجديدة'); ?></label>
                <input type="password" name="new_password" required minlength="4" autocomplete="new-password">
                <label><?php echo e($lang === 'en' ? 'Confirm' : 'تأكيد كلمة المرور'); ?></label>
                <input type="password" name="new_password2" required minlength="4" autocomplete="new-password">
                <div class="me-actions">
                    <button class="btn" type="submit"><?php echo e($lang === 'en' ? 'Update password' : 'حفظ كلمة المرور'); ?></button>
                </div>
            </form>
        </div>
    </div>
</section>
<?php if (function_exists('is_agent_user') && is_agent_user()): ?>
<section class="me-edit">
    <h2><?php echo e($lang === 'en' ? 'My WhatsApp number' : 'رقم واتسابي'); ?></h2>
    <p class="me-kicker"><?php echo e($lang === 'en'
        ? 'Link your own WhatsApp on the shared gateway — scan QR once from Settings.'
        : 'اربط رقم واتسابك على البوابة المشتركة — امسح QR مرة واحدة من الإعدادات.'); ?></p>
    <div class="me-actions" style="margin-top:12px">
        <a class="btn" href="settings.php?tab=whatsapp"><?php echo e($lang === 'en' ? 'Open WhatsApp QR' : 'فتح QR واتساب'); ?></a>
    </div>
</section>
<?php endif; ?>
</div>
<script>
(function () {
  var file = document.getElementById('meAvatar');
  var name = document.getElementById('meFileName');
  if (file && name) {
    file.addEventListener('change', function () {
      name.textContent = (file.files && file.files[0]) ? file.files[0].name : '';
    });
  }
  var addUser = document.getElementById('meTowerAddUser');
  var userExtraBox = document.getElementById('meTowerUserExtra');
  if (addUser && userExtraBox) {
    addUser.addEventListener('click', function () {
      var lab = document.createElement('label');
      lab.textContent = <?php echo json_encode($lang === 'en' ? 'Another user' : 'يوزر ثاني'); ?>;
      var inp = document.createElement('input');
      inp.className = 'ltr';
      inp.name = 'cpe_user_extra[]';
      inp.autocomplete = 'off';
      userExtraBox.appendChild(lab);
      userExtraBox.appendChild(inp);
      inp.focus();
    });
  }
  var addPass = document.getElementById('meTowerAddPass');
  var extraBox = document.getElementById('meTowerExtra');
  if (addPass && extraBox) {
    addPass.addEventListener('click', function () {
      var lab = document.createElement('label');
      lab.textContent = <?php echo json_encode($lang === 'en' ? 'Another password' : 'باسورد ثاني'); ?>;
      var inp = document.createElement('input');
      inp.className = 'ltr';
      inp.name = 'cpe_pass_extra[]';
      inp.autocomplete = 'off';
      extraBox.appendChild(lab);
      extraBox.appendChild(inp);
      inp.focus();
    });
  }
  var towerWatch = document.getElementById('meTowerWatch');
  var towerCred = document.getElementById('meTowerCred');
  var towerForm = towerWatch ? towerWatch.form : null;
  function paintTowerWatch(on) {
    if (towerCred) towerCred.hidden = !on;
  }
  if (towerWatch) {
    paintTowerWatch(!!towerWatch.checked);
    towerWatch.addEventListener('change', function () {
      var on = !!towerWatch.checked;
      paintTowerWatch(on);
      var fd = new FormData();
      var csrfInp = towerForm ? towerForm.querySelector('input[name="csrf"]') : null;
      fd.set('csrf', csrfInp ? csrfInp.value : '');
      fd.set('action', 'tower_watch');
      fd.set('on', on ? '1' : '0');
      fd.set('ajax', '1');
      fetch('profile.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j || !j.ok) {
            towerWatch.checked = !on;
            paintTowerWatch(!on);
            return;
          }
          if (window.showCornerToast) {
            window.showCornerToast(
              on
                ? <?php echo json_encode($lang === 'en' ? 'Watch is on' : 'تم تفعيل المتابعة'); ?>
                : <?php echo json_encode($lang === 'en' ? 'Watch is off' : 'توقفت المتابعة'); ?>,
              on ? 'info' : 'success'
            );
          }
        })
        .catch(function () {
          towerWatch.checked = !on;
          paintTowerWatch(!on);
        });
    });
  }
  var btn = document.getElementById('mePassBtn');
  var form = document.getElementById('mePassForm');
  if (btn && form) {
    btn.addEventListener('click', function () {
      form.hidden = !form.hidden;
      if (!form.hidden) {
        var inp = form.querySelector('input[type="password"]');
        if (inp) inp.focus();
      }
    });
  }
})();
</script>
<?php render_footer(); ?>
