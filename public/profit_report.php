<?php

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login();
if (!user_can('reports') && !user_can('agents') && !user_can('card_accounting')) {
    require_perm('reports');
}
if (function_exists('ensure_card_accounting_tables')) {
    ensure_card_accounting_tables($pdo);
}

$isEn = ($lang === 'en');
$tab = isset($_GET['tab']) && (string) $_GET['tab'] === 'cards' ? 'cards' : 'subs';
$monthStart = date('Y-m-01 00:00:00');
$monthEnd = date('Y-m-01 00:00:00', strtotime(date('Y-m-01') . ' +1 month'));
$me = function_exists('current_admin') ? current_admin() : null;
$meId = $me ? (int) $me['id'] : 0;
if (function_exists('account_profit_backfill_month')) {
    account_profit_backfill_month($pdo, $monthStart, $monthEnd);
}
$subsPack = function_exists('portal_subscriber_profit_rows')
    ? portal_subscriber_profit_rows($pdo, $monthStart, $monthEnd)
    : array('rows' => array(), 'total' => 0.0);
$cardPack = function_exists('portal_card_profit_rows')
    ? portal_card_profit_rows($pdo, $meId, $monthStart, $monthEnd)
    : array('rows' => array(), 'total' => 0.0);
$subRows = isset($subsPack['rows']) ? $subsPack['rows'] : array();
$subShown = 0;
foreach ($subRows as $subOne) {
    if (isset($subOne['profit']) && (float) $subOne['profit'] > 0) {
        $subShown++;
    }
}
$cardRows = isset($cardPack['rows']) ? $cardPack['rows'] : array();
$subTotal = isset($subsPack['total']) ? (float) $subsPack['total'] : 0.0;
$cardTotal = isset($cardPack['total']) ? (float) $cardPack['total'] : 0.0;
$currency = isset($config['currency']) ? $config['currency'] : 'د.ع';

render_header($isEn ? 'Profits' : 'الأرباح', 'profit');
?>
<style>
.profit-tabs { display:flex; gap:8px; flex-wrap:wrap; margin:0 0 14px; }
.profit-tabs a {
  display:inline-flex; align-items:center; min-height:40px; padding:0 16px;
  border-radius:999px; border:1px solid #e2e8f0; background:#fff;
  font-weight:800; text-decoration:none; color:#0f172a;
}
.profit-tabs a.is-on { background:#0f172a; color:#fff; border-color:#0f172a; }
.profit-sum { display:flex; gap:10px; flex-wrap:wrap; margin-bottom:14px; }
.profit-sum .card-stat { flex:1 1 180px; }
@media (max-width:640px) {
  .profit-tabs a { flex:1 1 140px; justify-content:center; }
}
</style>
<div class="profit-tabs">
    <a class="<?php echo $tab === 'subs' ? 'is-on' : ''; ?>" href="profit_report.php"><?php echo e($isEn ? 'Subscribers' : 'المشتركين'); ?></a>
    <a class="<?php echo $tab === 'cards' ? 'is-on' : ''; ?>" href="profit_report.php?tab=cards"><?php echo e($isEn ? 'Cards' : 'الكروت'); ?></a>
</div>
<div class="profit-sum">
    <div class="card-stat green">
        <div class="label"><?php echo e($isEn ? 'Subscriber profit' : 'ربح المشتركين'); ?></div>
        <div class="value"><?php echo e(money_format_iqd($subTotal, $currency)); ?></div>
    </div>
    <div class="card-stat cyan">
        <div class="label"><?php echo e($isEn ? 'Card profit' : 'ربح الكروت'); ?></div>
        <div class="value"><?php echo e(money_format_iqd($cardTotal, $currency)); ?></div>
    </div>
    <div class="card-stat purple">
        <div class="label"><?php echo e($isEn ? 'This month' : 'هذا الشهر'); ?></div>
        <div class="value"><?php echo e(money_format_iqd($subTotal + $cardTotal, $currency)); ?></div>
    </div>
</div>
<?php if ($tab === 'subs'): ?>
<div class="panel">
    <h2><?php echo e($isEn ? 'Subscriber activations' : 'تفعيلات المشتركين'); ?></h2>
    <p class="meta"><?php echo e($isEn
        ? 'Profit is the sell price minus this page’s wholesale price.'
        : 'كل صفحة تشوف ربحها فقط: الفرق بين سعرها وسعر الصفحة اللي تحتها، أو سعر بيع المشترك إذا التفعيل على نفس الصفحة.'); ?></p>
    <div class="table-wrap">
        <table class="table-compact">
            <thead>
            <tr>
                <th><?php echo e($isEn ? 'Activated' : 'وقت التفعيل'); ?></th>
                <th><?php echo e($isEn ? 'Subscriber' : 'المشترك'); ?></th>
                <th><?php echo e($isEn ? 'Agency' : 'الوكالة'); ?></th>
                <th><?php echo e($isEn ? 'Package' : 'الباقة'); ?></th>
                <th><?php echo e($isEn ? 'Profit' : 'الربح'); ?></th>
                <th><?php echo e($isEn ? 'Note' : 'البيان'); ?></th>
            </tr>
            </thead>
            <tbody>
            <?php if ($subShown <= 0): ?>
                <tr><td colspan="6"><?php echo e($isEn ? 'No activations this month.' : 'ماكو تفعيلات هذا الشهر.'); ?></td></tr>
            <?php endif; ?>
            <?php foreach ($subRows as $ln): ?>
                <?php if ((float) $ln['profit'] <= 0) { continue; } ?>
                <?php
                $profitUser = !empty($ln['user']) ? $ln['user'] : $ln['name'];
                $profitAgency = !empty($ln['agency']) ? $ln['agency'] : '';
                $profitNote = $isEn
                    ? (money_format_iqd($ln['profit'], $currency) . ' profit returned for user ' . $profitUser . ($profitAgency !== '' ? (' at agency ' . $profitAgency) : ''))
                    : (money_format_iqd($ln['profit'], $currency) . ' راجع ربح عن يوزر ' . $profitUser . ($profitAgency !== '' ? (' للوكالة ' . $profitAgency) : ''));
                ?>
                <tr>
                    <td class="ltr"><?php echo e($ln['when']); ?></td>
                    <td><?php echo e($ln['name']); ?><?php if ($ln['phone'] !== ''): ?><br><small><?php echo e(function_exists('format_phone_display') ? format_phone_display($ln['phone']) : $ln['phone']); ?></small><?php endif; ?></td>
                    <td><?php echo e($profitAgency); ?></td>
                    <td><?php echo e($ln['pkg']); ?></td>
                    <td><?php echo e(money_format_iqd($ln['profit'], $currency)); ?></td>
                    <td><?php echo e($profitNote); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php else: ?>
<div class="panel">
    <h2><?php echo e($isEn ? 'Card transfers' : 'تحويلات الكروت'); ?></h2>
    <p class="meta"><?php echo e($isEn
        ? 'Profit is the price you set for the agent minus the card price on this page.'
        : 'الربح هو السعر اللي سعّرته للوكيل تحتك ناقص سعر الكرت على هذه الصفحة. مثال: الصفحة 10,000 والوكيل 15,000، الربح 5,000 عن كل كرت.'); ?></p>
    <div class="table-wrap">
        <table class="table-compact">
            <thead>
            <tr>
                <th><?php echo e($isEn ? 'When' : 'الوقت'); ?></th>
                <th><?php echo e($isEn ? 'Type' : 'النوع'); ?></th>
                <th><?php echo e($isEn ? 'To' : 'إلى'); ?></th>
                <th><?php echo e($isEn ? 'Package' : 'الفئة'); ?></th>
                <th><?php echo e($isEn ? 'Qty' : 'العدد'); ?></th>
                <th><?php echo e($isEn ? 'Page price' : 'سعر الصفحة'); ?></th>
                <th><?php echo e($isEn ? 'Agent price' : 'سعر الوكيل'); ?></th>
                <th><?php echo e($isEn ? 'Profit' : 'الربح'); ?></th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$cardRows): ?>
                <tr><td colspan="8"><?php echo e($isEn ? 'No card transfers this month.' : 'ماكو تحويلات كروت هذا الشهر.'); ?></td></tr>
            <?php endif; ?>
            <?php foreach ($cardRows as $ln): ?>
                <tr>
                    <td class="ltr"><?php echo e($ln['when']); ?></td>
                    <td><?php echo e($ln['kind'] === 'return' ? ($isEn ? 'Return' : 'استرجاع') : ($isEn ? 'Transfer' : 'تحويل')); ?></td>
                    <td><?php echo e($ln['to']); ?></td>
                    <td><?php echo e($ln['pkg']); ?></td>
                    <td><?php echo (int) $ln['qty']; ?></td>
                    <td><?php echo e(money_format_iqd($ln['cost'], $currency)); ?></td>
                    <td><?php echo e(money_format_iqd($ln['sell'], $currency)); ?></td>
                    <td><?php echo e(money_format_iqd($ln['profit'], $currency)); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
<?php render_footer(); ?>
