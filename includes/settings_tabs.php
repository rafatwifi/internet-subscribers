<?php

/**
 * تبويبات صفحة الإعدادات (مشتركة مع الباقات وغيرها)
 */
function render_settings_tabs($current = 'general')
{
    global $lang;
    $isEn = (isset($lang) && $lang === 'en');
    $can = function ($p) {
        return function_exists('user_can') ? user_can($p) : true;
    };
    $tidTab = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    $agencySas = ($tidTab > 1);
    $platformTabs = function_exists('is_super_admin_user') && is_super_admin_user();
    ?>
<div class="tabs">
    <a class="<?php echo $current === 'general' ? 'on' : ''; ?>" href="settings.php?tab=general"><?php echo e($isEn ? 'General' : 'عام'); ?></a>
    <a class="<?php echo $current === 'behavior' ? 'on' : ''; ?>" href="settings.php?tab=behavior"><?php echo e($isEn ? 'System behavior' : 'سلوك النظام'); ?></a>
    <a class="<?php echo $current === 'theme' ? 'on' : ''; ?>" href="settings.php?tab=theme"><?php echo e($isEn ? 'Theme' : 'الثيم'); ?></a>
    <a class="<?php echo $current === 'widgets' ? 'on' : ''; ?>" href="settings.php?tab=widgets"><?php echo e($isEn ? 'Widgets' : 'الوجدز'); ?></a>
    <?php if ($platformTabs && $can('users')): ?>
    <a class="<?php echo $current === 'users' ? 'on' : ''; ?>" href="settings.php?tab=users"><?php echo e($isEn ? 'Roles' : 'الأدوار'); ?></a>
    <?php endif; ?>
    <?php if (!$platformTabs && ($can('cards') || $can('agents') || (function_exists('is_agent_user') && is_agent_user()) || (function_exists('is_group_manager_user') && is_group_manager_user()))): ?>
    <a class="<?php echo $current === 'prices' ? 'on' : ''; ?>" href="agent_prices.php"><?php echo e($isEn ? 'Package prices' : 'تسعير الباقات'); ?></a>
    <?php endif; ?>
    <?php if ($can('settings') || $can('devices')): ?>
    <a class="<?php echo $current === 'devices' ? 'on' : ''; ?>" href="settings.php?tab=devices"><?php echo e($isEn ? 'Network devices' : 'أجهزة الشبكة'); ?></a>
    <a class="<?php echo $current === 'watch' ? 'on' : ''; ?>" href="devices.php?tab=watch"><?php echo e($isEn ? 'Watch & alerts' : 'مراقبة الأجهزة والإشعار'); ?></a>
    <?php endif; ?>
    <?php if ($can('settings')): ?>
    <a class="<?php echo $current === 'whatsapp' ? 'on' : ''; ?>" href="settings.php?tab=whatsapp"><?php echo e(t('settings_whatsapp')); ?></a>
    <?php if (function_exists('is_super_admin_user') && is_super_admin_user()): ?>
    <a class="<?php echo $current === 'maintenance' ? 'on' : ''; ?>" href="settings.php?tab=maintenance"><?php echo e($isEn ? 'Maintenance' : 'صيانة النظام'); ?></a>
    <?php endif; ?>
    <?php if ($agencySas): ?>
    <a class="<?php echo $current === 'sas' ? 'on' : ''; ?>" href="settings.php?tab=sas"><?php echo e($isEn ? 'Reseller link' : 'ربط رسلر'); ?></a>
    <?php endif; ?>
    <?php if (function_exists('is_super_admin_user') && is_super_admin_user()): ?>
    <a class="<?php echo $current === 'saas' ? 'on' : ''; ?>" href="settings.php?tab=saas"><?php echo e($isEn ? 'SaaS / ZainCash' : 'الاستضافة / زين كاش'); ?></a>
    <?php endif; ?>
    <?php if (function_exists('is_super_admin_user') && is_super_admin_user()): ?>
    <a class="<?php echo $current === 'update' ? 'on' : ''; ?>" href="settings.php?tab=update"><?php echo e($isEn ? 'System update' : 'تحديث النظام'); ?></a>
    <?php if ($can('clear_data')): ?>
    <a class="<?php echo $current === 'sensitive' ? 'on' : ''; ?>" href="settings.php?tab=sensitive"><?php echo e($isEn ? 'Sensitive data' : 'بيانات حساسة'); ?></a>
    <?php endif; ?>
    <?php endif; ?>
    <?php elseif ($agencySas): ?>
    <a class="<?php echo $current === 'sas' ? 'on' : ''; ?>" href="settings.php?tab=sas"><?php echo e($isEn ? 'Reseller link' : 'ربط رسلر'); ?></a>
    <?php if (function_exists('is_agent_user') && is_agent_user()): ?>
    <a class="<?php echo $current === 'whatsapp' ? 'on' : ''; ?>" href="settings.php?tab=whatsapp"><?php echo e(t('settings_whatsapp')); ?></a>
    <?php endif; ?>
    <?php elseif (function_exists('is_agent_user') && is_agent_user()): ?>
    <a class="<?php echo $current === 'whatsapp' ? 'on' : ''; ?>" href="settings.php?tab=whatsapp"><?php echo e(t('settings_whatsapp')); ?></a>
    <?php endif; ?>
    <?php if ($platformTabs && $can('backup')): ?>
    <a class="<?php echo $current === 'backup' ? 'on' : ''; ?>" href="backup.php"><?php echo e(t('backup')); ?></a>
    <?php endif; ?>
</div>
    <?php
}
