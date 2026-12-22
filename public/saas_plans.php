<?php

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login();

if (!function_exists('is_super_admin_user') || !is_super_admin_user()) {
    flash('error', ($lang === 'en') ? 'Super admin only' : 'للمدير العام فقط');
    redirect('index.php');
}

$isEn = ($lang === 'en');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf(post('csrf'))) {
        flash('error', $isEn ? 'Invalid request' : 'طلب غير صالح');
        redirect('saas_plans.php');
    }
    $action = post('action');
    $curPlans = (isset($settings['saas_plans']) && is_array($settings['saas_plans']))
        ? $settings['saas_plans']
        : array();
    $code = strtolower(trim((string) post('plan_code', '')));
    $code = preg_replace('/[^a-z0-9_]+/', '_', $code);
    $code = trim((string) $code, '_');

    if ($action === 'auto_save') {
        $on = post('auto_on') === '1' ? 1 : 0;
        $planSave = strtolower(trim((string) post('auto_plan', '')));
        $planSave = preg_replace('/[^a-z0-9_]+/', '_', $planSave);
        $planSave = trim((string) $planSave, '_');
        if ($on && ($planSave === '' || !isset($curPlans[$planSave]))) {
            flash('error', $isEn ? 'Choose the package for automatic approval' : 'اختار باقة الموافقة التلقائية');
            redirect('saas_plans.php');
        }
        $saveAuto = array('saas_auto_approve' => $on);
        if ($planSave !== '' && isset($curPlans[$planSave])) {
            $saveAuto['saas_default_plan'] = $planSave;
        }
        settings_save($saveAuto);
        flash('success', $on
            ? ($isEn ? 'New registrations are approved automatically' : 'طلبات التسجيل الجديدة تتوافق تلقائياً')
            : ($isEn ? 'New registrations wait for manual approval' : 'طلبات التسجيل تنتظر موافقة يدوية'));
        redirect('saas_plans.php');
    }

    if ($action === 'set_default') {
        if ($code === '' || !isset($curPlans[$code])) {
            flash('error', $isEn ? 'Package not found' : 'الباقة مو موجودة');
        } else {
            settings_save(array('saas_default_plan' => $code));
            flash('success', $isEn ? 'Automatic-approval package saved' : 'تم تعيين باقة الموافقة التلقائية');
        }
        redirect('saas_plans.php');
    }

    if ($action === 'delete') {
        if ($code === '' || !isset($curPlans[$code])) {
            flash('error', $isEn ? 'Package not found' : 'الباقة مو موجودة');
        } else {
            unset($curPlans[$code]);
            $save = array('saas_plans' => $curPlans);
            if (isset($settings['saas_default_plan']) && (string) $settings['saas_default_plan'] === $code) {
                $save['saas_default_plan'] = '';
                $save['saas_auto_approve'] = 0;
            }
            settings_save($save);
            flash('success', $isEn ? 'Package deleted' : 'تم حذف الباقة');
        }
        redirect('saas_plans.php');
    }

    if ($action === 'save') {
        $label = trim((string) post('plan_label', ''));
        $days = max(1, (int) post('plan_days', '30'));
        $price = max(0, (float) post('plan_amount', '0'));
        $discount = max(0, (float) post('plan_discount', '0'));
        if ($discount > $price) {
            $discount = $price;
        }
        if ($label === '') {
            flash('error', $isEn ? 'Package name is required' : 'اسم الباقة مطلوب');
            redirect('saas_plans.php');
        }
        if ($code === '') {
            $code = 'plan_' . substr(md5($label . '|' . microtime(true)), 0, 8);
        }
        $curPlans[$code] = array(
            'label' => $label,
            'days' => $days,
            'amount' => $price,
            'discount' => $discount,
        );
        settings_save(array('saas_plans' => $curPlans));
        flash('success', $isEn ? 'Package saved' : 'تم حفظ الباقة');
        redirect('saas_plans.php');
    }

    redirect('saas_plans.php');
}

$plansUi = (isset($settings['saas_plans']) && is_array($settings['saas_plans'])) ? $settings['saas_plans'] : array();
$defaultCode = isset($settings['saas_default_plan']) ? trim((string) $settings['saas_default_plan']) : '';
$autoOn = !empty($settings['saas_auto_approve']);
if ($defaultCode !== '' && !isset($plansUi[$defaultCode])) {
    $defaultCode = '';
    $autoOn = false;
}
$editPlan = isset($_GET['plan']) ? strtolower(trim((string) $_GET['plan'])) : '';
$editPlanRow = ($editPlan !== '' && isset($plansUi[$editPlan]) && is_array($plansUi[$editPlan])) ? $plansUi[$editPlan] : null;

render_header($isEn ? 'Packages' : 'الباقات', 'saas_plans');
?>
<div class="panel">
    <h2><?php echo e($isEn ? 'Packages' : 'الباقات'); ?></h2>
    <form method="post" class="plan-auto-card" id="planAutoForm">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="auto_save">
        <div class="plan-auto-head">
            <div>
                <b><?php echo e($isEn ? 'Automatic approval' : 'الموافقة التلقائية'); ?></b>
                <small id="planAutoNote"><?php echo e($autoOn
                    ? ($isEn ? 'A new registration is approved immediately on the package you choose.' : 'طلب التسجيل الجديد يتوافق مباشرة على الباقة اللي تختارها.')
                    : ($isEn ? 'Off. Each request waits for manual approval and a package.' : 'متوقفة. كل طلب ينتظر موافقة يدوية واختيار باقة.')); ?></small>
            </div>
            <label class="plan-auto-switch" title="<?php echo e($isEn ? 'Automatic approval' : 'الموافقة التلقائية'); ?>">
                <input type="checkbox" name="auto_on" value="1" id="planAutoOn" <?php echo $autoOn ? 'checked' : ''; ?>>
                <i></i>
            </label>
        </div>
        <div class="plan-auto-pick" id="planAutoPick" <?php echo $autoOn ? '' : 'hidden'; ?>>
            <label for="planAutoPack"><?php echo e($isEn ? 'Package for new registrations' : 'باقة طلبات التسجيل الجديدة'); ?></label>
            <select name="auto_plan" id="planAutoPack" <?php echo $autoOn ? 'required' : 'disabled'; ?>>
                <option value=""><?php echo e($isEn ? 'Choose package' : 'اختار الباقة'); ?></option>
                <?php foreach ($plansUi as $autoCode => $autoRow):
                    if (!is_array($autoRow)) {
                        continue;
                    }
                    $autoLabel = isset($autoRow['label']) ? (string) $autoRow['label'] : (string) $autoCode;
                    $autoDays = isset($autoRow['days']) ? (int) $autoRow['days'] : 0;
                ?>
                <option value="<?php echo e($autoCode); ?>"<?php echo ($autoOn && (string) $autoCode === $defaultCode) ? ' selected' : ''; ?>><?php echo e($autoLabel . ($autoDays > 0 ? (' — ' . $autoDays . ($isEn ? ' days' : ' يوم')) : '')); ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn" type="submit"><?php echo e($isEn ? 'Save' : 'حفظ'); ?></button>
        </div>
        <div class="plan-auto-off" id="planAutoOff" <?php echo $autoOn ? 'hidden' : ''; ?>>
            <button class="btn ghost" type="submit"><?php echo e($isEn ? 'Save' : 'حفظ'); ?></button>
        </div>
    </form>
    <div class="table-wrap">
        <table class="table-compact">
            <thead>
            <tr>
                <th><?php echo e($isEn ? 'Name' : 'الاسم'); ?></th>
                <th><?php echo e($isEn ? 'Days' : 'الأيام'); ?></th>
                <th><?php echo e($isEn ? 'Price' : 'السعر'); ?></th>
                <th><?php echo e($isEn ? 'Discount' : 'الخصم'); ?></th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$plansUi): ?>
                <tr><td colspan="5" class="msg-empty"><?php echo e($isEn ? 'No packages yet' : 'ماكو باقات بعد'); ?></td></tr>
            <?php endif; ?>
            <?php foreach ($plansUi as $pCode => $pRow):
                if (!is_array($pRow)) {
                    continue;
                }
            ?>
                <tr>
                    <td><?php echo e(isset($pRow['label']) ? $pRow['label'] : $pCode); ?></td>
                    <td class="ltr"><?php echo (int) (isset($pRow['days']) ? $pRow['days'] : 0); ?></td>
                    <td class="ltr"><?php echo (int) (isset($pRow['amount']) ? $pRow['amount'] : 0); ?></td>
                    <td class="ltr"><?php echo (int) (isset($pRow['discount']) ? $pRow['discount'] : 0); ?></td>
                    <td>
                        <a class="btn sm" href="saas_plans.php?plan=<?php echo e(rawurlencode($pCode)); ?>"><?php echo e($isEn ? 'Edit' : 'تعديل'); ?></a>
                        <form method="post" style="display:inline" onsubmit="return confirm(<?php echo json_encode($isEn ? 'Delete this package?' : 'حذف هذه الباقة؟'); ?>);">
                            <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="plan_code" value="<?php echo e($pCode); ?>">
                            <button class="btn sm danger" type="submit"><?php echo e($isEn ? 'Delete' : 'حذف'); ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <h3 style="font-size:15px;margin:16px 0 8px"><?php echo e($editPlanRow ? ($isEn ? 'Edit package' : 'تعديل الباقة') : ($isEn ? 'Add package' : 'إضافة باقة')); ?></h3>
    <form method="post">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="plan_code" value="<?php echo e($editPlanRow ? $editPlan : ''); ?>">
        <div class="form-grid cols-4">
            <div>
                <label><?php echo e($isEn ? 'Name' : 'الاسم'); ?></label>
                <input name="plan_label" required value="<?php echo e($editPlanRow && isset($editPlanRow['label']) ? $editPlanRow['label'] : ''); ?>">
            </div>
            <div>
                <label><?php echo e($isEn ? 'Days' : 'الأيام'); ?></label>
                <input class="ltr" type="number" min="1" name="plan_days" value="<?php echo e($editPlanRow && isset($editPlanRow['days']) ? (int) $editPlanRow['days'] : 30); ?>">
            </div>
            <div>
                <label><?php echo e($isEn ? 'Price' : 'السعر'); ?></label>
                <input class="ltr" type="number" min="0" step="1" name="plan_amount" value="<?php echo e($editPlanRow && isset($editPlanRow['amount']) ? (int) $editPlanRow['amount'] : 0); ?>">
            </div>
            <div>
                <label><?php echo e($isEn ? 'Discount' : 'الخصم'); ?></label>
                <input class="ltr" type="number" min="0" step="1" name="plan_discount" value="<?php echo e($editPlanRow && isset($editPlanRow['discount']) ? (int) $editPlanRow['discount'] : 0); ?>">
            </div>
        </div>
        <div class="actions" style="margin-top:12px">
            <button class="btn" type="submit"><?php echo e($editPlanRow ? ($isEn ? 'Save' : 'حفظ') : ($isEn ? 'Add' : 'إضافة')); ?></button>
            <?php if ($editPlanRow): ?>
                <a class="btn ghost" href="saas_plans.php"><?php echo e($isEn ? 'Cancel' : 'إلغاء'); ?></a>
            <?php endif; ?>
        </div>
    </form>
</div>
<style>
.plan-auto-card { margin: 0 0 16px; padding: 16px; border: 1px solid #e2e8f0; border-radius: 16px; background: #f8fafc; }
.plan-auto-head { display: flex; align-items: center; justify-content: space-between; gap: 14px; }
.plan-auto-head b { display: block; font-size: 15px; }
.plan-auto-head small { display: block; margin-top: 4px; color: #64748b; font-weight: 700; line-height: 1.45; }
.plan-auto-switch { position: relative; display: inline-flex; margin: 0; cursor: pointer; flex: 0 0 auto; }
.plan-auto-switch input { position: absolute; opacity: 0; width: 1px; height: 1px; }
.plan-auto-switch i { width: 46px; height: 26px; border-radius: 999px; background: #cbd5e1; display: inline-block; position: relative; transition: background .15s; }
.plan-auto-switch i::after { content: ""; position: absolute; top: 3px; inset-inline-start: 3px; width: 20px; height: 20px; border-radius: 50%; background: #fff; box-shadow: 0 1px 3px rgba(15,23,42,.2); transition: inset-inline-start .15s; }
.plan-auto-switch input:checked + i { background: #16a34a; }
.plan-auto-switch input:checked + i::after { inset-inline-start: 23px; }
.plan-auto-switch input:focus + i { box-shadow: 0 0 0 3px rgba(22,163,74,.18); }
.plan-auto-pick, .plan-auto-off { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-top: 14px; }
.plan-auto-pick[hidden], .plan-auto-off[hidden] { display: none !important; }
.plan-auto-pick label { font-weight: 800; }
.plan-auto-pick select { height: 40px; min-width: 220px; font: inherit; font-weight: 700; border: 1px solid #cbd5e1; border-radius: 12px; padding: 0 10px; background: #fff; }
</style>
<script>
(function () {
  var box = document.getElementById('planAutoOn');
  var pick = document.getElementById('planAutoPick');
  var off = document.getElementById('planAutoOff');
  var sel = document.getElementById('planAutoPack');
  var note = document.getElementById('planAutoNote');
  if (!box || !pick || !sel) return;
  var onText = <?php echo json_encode($isEn ? 'A new registration is approved immediately on the package you choose.' : 'طلب التسجيل الجديد يتوافق مباشرة على الباقة اللي تختارها.'); ?>;
  var offText = <?php echo json_encode($isEn ? 'Off. Each request waits for manual approval and a package.' : 'متوقفة. كل طلب ينتظر موافقة يدوية واختيار باقة.'); ?>;
  function syncAuto() {
    var on = !!box.checked;
    pick.hidden = !on;
    if (off) off.hidden = on;
    sel.disabled = !on;
    sel.required = on;
    if (!on) sel.value = '';
    if (note) note.textContent = on ? onText : offText;
  }
  box.addEventListener('change', syncAuto);
  syncAuto();
})();
</script>
<?php render_footer(); ?>
