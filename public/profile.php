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
        flash('success', $lang === 'en' ? 'Password updated' : 'تم تغيير الرمز');
        redirect('profile.php');
    }

    redirect('profile.php');
}

$role = normalize_admin_role(isset($row['role']) ? $row['role'] : $me['role']);
render_header($lang === 'en' ? 'My profile' : 'بروفايلي', 'profile');
?>
<div class="panel panel-compact profile-card">
    <h2><?php echo e($lang === 'en' ? 'My profile' : 'بروفايلي'); ?></h2>
    <div class="profile-summary">
        <div class="profile-avatar"><?php
            if (!empty($row['avatar_path'])):
                ?><img src="<?php echo e($row['avatar_path']); ?>" alt="" style="width:72px;height:72px;border-radius:50%;object-fit:cover"><?php
            else:
            $dn = (string) $row['display_name'];
            if (function_exists('mb_substr')) {
                echo e(mb_substr($dn, 0, 1, 'UTF-8'));
            } else {
                echo e(substr($dn, 0, 1));
            }
            endif;
        ?></div>
        <div>
            <div class="profile-name"><?php echo e($row['display_name']); ?></div>
            <div class="meta">@<?php echo e($row['username']); ?> —
                <span class="badge active"><?php echo e(admin_role_label($role, $lang)); ?></span>
            </div>
            <p class="meta" style="margin:6px 0 0"><?php echo e(admin_role_hint($role, $lang)); ?></p>
        </div>
    </div>
</div>

<?php
$setupInfo = function_exists('portal_setup_row') ? portal_setup_row($pdo, (int) $me['id']) : array();
$setupBrand = isset($setupInfo['brand_name']) ? trim((string) $setupInfo['brand_name']) : '';
$setupActivity = isset($setupInfo['activity_name']) ? trim((string) $setupInfo['activity_name']) : '';
$setupHolder = isset($setupInfo['master_holder']) ? trim((string) $setupInfo['master_holder']) : '';
$setupPan = isset($setupInfo['master_pan']) ? trim((string) $setupInfo['master_pan']) : '';
$setupMasterOn = !empty($setupInfo['master_on']) && $setupPan !== '' && $setupHolder !== '';
$infoBlank = '******';
?>
<div class="panel panel-compact">
    <h2><?php echo e($lang === 'en' ? 'Edit details' : 'تعديل المعلومات'); ?></h2>
    <p class="meta" style="margin-top:-4px">
        <?php echo e($lang === 'en'
            ? 'Office name and master card used in your messages.'
            : 'اسم المكتب وبطاقة الماستر اللي تنزل بالرسائل.'); ?>
    </p>
    <div class="form-grid cols-2">
        <div>
            <label><?php echo e($lang === 'en' ? 'Office or company' : 'اسم المكتب أو الشركة'); ?></label>
            <input value="<?php echo e($setupBrand !== '' ? $setupBrand : $infoBlank); ?>" disabled>
        </div>
        <div>
            <label><?php echo e($lang === 'en' ? 'Activity' : 'نشاط المكتب'); ?></label>
            <input value="<?php echo e($setupActivity !== '' ? $setupActivity : $infoBlank); ?>" disabled>
        </div>
        <div>
            <label><?php echo e($lang === 'en' ? 'Master card' : 'حساب الماستر'); ?></label>
            <?php
            $masterColor = $setupMasterOn ? '#16a34a' : '#dc2626';
            $masterText = $setupMasterOn
                ? (($lang === 'en' ? 'On' : 'مفعّل') . ' — ' . $setupPan . ' — ' . $setupHolder)
                : $infoBlank;
            ?>
            <input value="<?php echo e($masterText); ?>" disabled style="color:<?php echo $masterColor; ?>;-webkit-text-fill-color:<?php echo $masterColor; ?>;font-weight:800;opacity:1">
        </div>
    </div>
    <div class="actions">
        <a class="btn" href="profile.php?setup=1"><?php echo e($lang === 'en' ? 'Edit details' : 'تعديل المعلومات'); ?></a>
    </div>
</div>

<div class="panel panel-compact">
    <h2><?php echo e($lang === 'en' ? 'Edit profile' : 'تعديل البروفايل'); ?></h2>
    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="profile">
        <div class="form-grid cols-2">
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
            <div>
                <label><?php echo e($lang === 'en' ? 'Photo' : 'الصورة'); ?></label>
                <input type="file" name="avatar" accept="image/*">
            </div>
        </div>
        <div class="actions">
            <button class="btn" type="submit"><?php echo e($lang === 'en' ? 'Save profile' : 'حفظ البروفايل'); ?></button>
        </div>
    </form>
</div>

<div class="panel panel-compact">
    <h2><?php echo e($lang === 'en' ? 'Change password' : 'تغيير الرمز'); ?></h2>
    <form method="post">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="password">
        <div class="form-grid cols-2">
            <div>
                <label><?php echo e($lang === 'en' ? 'New password' : 'الرمز الجديد'); ?></label>
                <input type="password" name="new_password" required minlength="4" autocomplete="new-password">
            </div>
            <div>
                <label><?php echo e($lang === 'en' ? 'Confirm' : 'تأكيد الرمز'); ?></label>
                <input type="password" name="new_password2" required minlength="4" autocomplete="new-password">
            </div>
        </div>
        <div class="actions">
            <button class="btn" type="submit"><?php echo e($lang === 'en' ? 'Update password' : 'حفظ الرمز'); ?></button>
        </div>
    </form>
</div>

<?php if (function_exists('is_agent_user') && is_agent_user()): ?>
<div class="panel panel-compact">
    <h2><?php echo e($lang === 'en' ? 'My WhatsApp number' : 'رقم واتسابي'); ?></h2>
    <p class="meta" style="margin-top:-4px">
        <?php echo e($lang === 'en'
            ? 'Link your own WhatsApp on the shared gateway — scan QR once from Settings.'
            : 'اربط رقم واتسابك على البوابة المشتركة — امسح QR مرة واحدة من الإعدادات.'); ?>
    </p>
    <div class="actions">
        <a class="btn" href="settings.php?tab=whatsapp"><?php echo e($lang === 'en' ? 'Open WhatsApp QR' : 'فتح QR واتساب'); ?></a>
    </div>
</div>
<?php endif; ?>
<?php render_footer(); ?>
