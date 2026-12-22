<?php

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/settings_tabs.php';
require_login();
require_perm('backup');
if (!function_exists('is_super_admin_user') || !is_super_admin_user()) {
    flash('error', 'النسخة الاحتياطية لأدمن البوابة فقط');
    redirect('index.php');
}

$isEn = ($lang === 'en');

if (isset($_GET['gdrive']) && $_GET['gdrive'] === 'connect') {
    if (!function_exists('gdrive_auth_url')) {
        flash('error', 'ربط كوكل غير متوفر');
        redirect('backup.php');
    }
    $g = gdrive_settings();
    if ($g['client_id'] === '' || $g['client_secret'] === '') {
        flash('error', 'احفظ Client ID و Secret أولاً');
        redirect('backup.php');
    }
    header('Location: ' . gdrive_auth_url());
    exit;
}

if (isset($_GET['download']) && $_GET['download'] === 'saved' && function_exists('portal_backup_file')) {
    $path = portal_backup_file(isset($_GET['name']) ? $_GET['name'] : '');
    if ($path === '') {
        flash('error', 'الملف مو موجود');
        redirect('backup.php');
    }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . basename($path) . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'save_gdrive') {
    if (!verify_csrf(post('csrf'))) {
        flash('error', 'طلب غير صالح');
        redirect('backup.php');
    }
    settings_save(array(
        'gdrive_client_id' => trim((string) post('gdrive_client_id')),
        'gdrive_client_secret' => trim((string) post('gdrive_client_secret')),
        'gdrive_folder_id' => trim((string) post('gdrive_folder_id')),
    ));
    flash('success', 'انحفظت إعدادات كوكل درايف');
    redirect('backup.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'save_backup_auto') {
    if (!verify_csrf(post('csrf')) || !function_exists('backup_prefs_set')) {
        flash('error', 'طلب غير صالح');
        redirect('backup.php');
    }
    backup_prefs_set('system', (int) post('backup_hours', '0'), (int) post('backup_max', '7'));
    flash('success', 'انحفظ النسخ التلقائي');
    redirect('backup.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'backup_now') {
    if (!verify_csrf(post('csrf')) || !function_exists('portal_backup_store_and_drive')) {
        flash('error', 'طلب غير صالح');
        redirect('backup.php');
    }
    list($ok, $path, $msg) = portal_backup_store_and_drive($pdo, 'manual');
    flash($ok ? 'success' : 'error', $msg);
    redirect('backup.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'restore') {
    if (!verify_csrf(post('csrf'))) {
        flash('error', 'طلب غير صالح');
        redirect('backup.php');
    }
    if (empty($_FILES['backup_file']['tmp_name']) || !function_exists('portal_backup_restore_zip')) {
        flash('error', 'اختار ملف النسخة الاحتياطية');
        redirect('backup.php');
    }
    list($ok, $msg) = portal_backup_restore_zip($pdo, $_FILES['backup_file']['tmp_name']);
    flash($ok ? 'success' : 'error', $msg);
    redirect('backup.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'restore_drive') {
    if (!verify_csrf(post('csrf')) || !function_exists('gdrive_download_file') || !function_exists('portal_backup_restore_zip')) {
        flash('error', 'طلب غير صالح');
        redirect('backup.php');
    }
    $fileId = trim((string) post('drive_id', ''));
    $dest = portal_backup_dir() . '/drive-restore-' . date('Ymd-His') . '.zip';
    list($dlOk, $dlMsg) = gdrive_download_file($fileId, $dest);
    if (!$dlOk) {
        flash('error', $dlMsg);
        redirect('backup.php');
    }
    list($ok, $msg) = portal_backup_restore_zip($pdo, $dest);
    flash($ok ? 'success' : 'error', $msg);
    redirect('backup.php');
}

$prefs = function_exists('backup_prefs_get') ? backup_prefs_get('system') : array('hours' => 0, 'max' => 7, 'last' => '');
$files = function_exists('portal_backup_list') ? portal_backup_list() : array();
$g = function_exists('gdrive_settings') ? gdrive_settings() : array('client_id' => '', 'client_secret' => '', 'folder_id' => '', 'refresh_token' => '');
$ready = function_exists('gdrive_is_ready') && gdrive_is_ready();
$redir = function_exists('gdrive_redirect_uri') ? gdrive_redirect_uri() : '';
$driveFiles = ($ready && function_exists('gdrive_list_backups')) ? gdrive_list_backups() : array();

render_header($isEn ? 'Backup' : 'نسخة احتياطية', 'backup');
render_settings_tabs('backup');
?>
<div class="panel bk-hero">
    <h2><?php echo e($isEn ? 'Backup' : 'نسخة احتياطية'); ?></h2>
    <p class="meta"><?php echo e($isEn
        ? 'One file keeps the portal data as it is: accounts, passwords, subscribers, debts, settings, and uploads. WhatsApp sessions stay out and need a new link after restore.'
        : 'ملف واحد يحفظ بيانات البوابة كما هي: الحسابات وكلمات المرور والمشتركين والديون والإعدادات والصور والفواتير. جلسة واتساب ما تدخل، وبعد الاسترجاع تربط الرقم من جديد. نزّل الملف أو اربطه بكوكل درايف، لأن النسخة اللي تبقى على نفس السيرفر تضيع إذا تلف السيرفر.'); ?></p>
    <form method="post">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="backup_now">
        <button class="btn" type="submit"><?php echo e($isEn ? 'Create backup now' : 'إنشاء نسخة الآن'); ?></button>
    </form>
    <?php if (!empty($prefs['last'])): ?>
        <p class="meta"><?php echo e(($isEn ? 'Last copy: ' : 'آخر نسخة: ') . $prefs['last']); ?></p>
    <?php endif; ?>
</div>

<div class="panel">
    <h2><?php echo e($isEn ? 'Saved copies' : 'النسخ المحفوظة'); ?></h2>
    <?php if (!$files): ?>
        <p class="meta"><?php echo e($isEn ? 'No backup yet.' : 'ماكو نسخة بعد.'); ?></p>
    <?php else: ?>
        <ul class="bk-list">
            <?php foreach ($files as $bf): ?>
                <li>
                    <a href="backup.php?download=saved&amp;name=<?php echo e(basename($bf)); ?>"><?php echo e(basename($bf)); ?></a>
                    <span><?php echo e(date('Y-m-d H:i', filemtime($bf))); ?> · <?php echo e(number_format(filesize($bf) / 1048576, 1)); ?> MB</span>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>

<div class="panel">
    <h2><?php echo e($isEn ? 'Automatic copies' : 'نسخ تلقائي'); ?></h2>
    <form method="post">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="save_backup_auto">
        <div class="form-grid" style="max-width:520px">
            <div>
                <label><?php echo e($isEn ? 'Every (hours, 0 = off)' : 'كل كم ساعة (0 = إيقاف)'); ?></label>
                <input type="number" name="backup_hours" min="0" max="720" value="<?php echo (int) $prefs['hours']; ?>">
            </div>
            <div>
                <label><?php echo e($isEn ? 'Keep copies' : 'عدد النسخ المحفوظة'); ?></label>
                <input type="number" name="backup_max" min="1" max="60" value="<?php echo (int) $prefs['max']; ?>">
            </div>
        </div>
        <div class="actions"><button class="btn" type="submit"><?php echo e($isEn ? 'Save' : 'حفظ'); ?></button></div>
    </form>
</div>

<div class="panel">
    <h2><?php echo e($isEn ? 'Google Drive' : 'كوكل درايف'); ?></h2>
    <p class="meta"><?php echo e($ready
        ? ($isEn ? 'Connected. New backups upload here automatically.' : 'مربوط. النسخ الجديدة تنرفع هنا تلقائياً.')
        : ($isEn ? 'Not connected yet. Save the Google keys, then connect.' : 'بعده مو مربوط. احفظ مفاتيح كوكل ثم اضغط ربط.')); ?></p>
    <p class="meta"><?php echo e(($isEn ? 'Redirect URI: ' : 'رابط الرجوع في Google Cloud: ') . $redir); ?></p>
    <form method="post">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="save_gdrive">
        <div class="form-grid">
            <div>
                <label>Client ID</label>
                <input name="gdrive_client_id" value="<?php echo e($g['client_id']); ?>" autocomplete="off">
            </div>
            <div>
                <label>Client Secret</label>
                <input name="gdrive_client_secret" value="<?php echo e($g['client_secret']); ?>" autocomplete="off">
            </div>
            <div>
                <label><?php echo e($isEn ? 'Folder ID' : 'رقم المجلد'); ?></label>
                <input name="gdrive_folder_id" value="<?php echo e($g['folder_id']); ?>" placeholder="<?php echo e($isEn ? 'Optional' : 'اختياري'); ?>">
            </div>
        </div>
        <div class="actions">
            <button class="btn" type="submit"><?php echo e($isEn ? 'Save' : 'حفظ'); ?></button>
            <a class="btn secondary" href="backup.php?gdrive=connect"><?php echo e($isEn ? 'Connect Google' : 'ربط كوكل'); ?></a>
        </div>
    </form>
    <?php if ($driveFiles): ?>
        <ul class="bk-list">
            <?php foreach ($driveFiles as $df): ?>
                <li>
                    <span><?php echo e(isset($df['name']) ? $df['name'] : ''); ?></span>
                    <form method="post" onsubmit="return confirm(<?php echo json_encode($isEn ? 'Restore this Drive copy?' : 'استرجاع هذه النسخة من كوكل؟'); ?>);">
                        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                        <input type="hidden" name="action" value="restore_drive">
                        <input type="hidden" name="drive_id" value="<?php echo e(isset($df['id']) ? $df['id'] : ''); ?>">
                        <button class="btn sm danger" type="submit"><?php echo e($isEn ? 'Restore' : 'استرجاع'); ?></button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>

<div class="panel">
    <h2><?php echo e($isEn ? 'Restore' : 'استرجاع'); ?></h2>
    <p class="meta"><?php echo e($isEn
        ? 'After a new Ubuntu install, upload the portal files, then restore this zip. A safety copy is saved first.'
        : 'بعد تنصيب أوبنتو جديد، ارفع ملفات البوابة ثم استرجع هذا الملف. قبل الاسترجاع تنحفظ نسخة أمان.'); ?></p>
    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="restore">
        <input type="file" name="backup_file" accept=".zip,application/zip" required>
        <div class="actions">
            <button class="btn danger" type="submit" onclick="return confirm(<?php echo json_encode($isEn ? 'Restore will replace current portal data. Continue?' : 'الاسترجاع يرجع بيانات البوابة من النسخة. نكمّل؟'); ?>);"><?php echo e($isEn ? 'Restore' : 'استرجاع'); ?></button>
        </div>
    </form>
</div>
<style>
.bk-hero .btn { min-width: 180px; }
.bk-list { list-style: none; margin: 10px 0 0; padding: 0; }
.bk-list li { display: flex; justify-content: space-between; gap: 12px; align-items: center; padding: 10px 0; border-bottom: 1px solid #e2e8f0; }
.bk-list span { color: #64748b; font-weight: 700; font-size: 12px; }
</style>
<?php render_footer(); ?>
