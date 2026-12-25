<?php

/**
 * محاسبة كروت الوكلاء: مخزون، تحويلات، دفعات.
 */

function ensure_card_accounting_tables($pdo)
{
    static $ready = false;
    if ($ready) {
        return;
    }
    if (function_exists('app_schema_fresh') && app_schema_fresh('card_acc_v2')) {
        $ready = true;
        return;
    }
    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS agent_card_stock (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                agent_user_id INT UNSIGNED NOT NULL,
                profile_id INT UNSIGNED NOT NULL DEFAULT 0,
                profile_name VARCHAR(120) NOT NULL DEFAULT "",
                qty INT NOT NULL DEFAULT 0,
                wholesale_price DECIMAL(12,2) NOT NULL DEFAULT 0,
                agent_price DECIMAL(12,2) NOT NULL DEFAULT 0,
                updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_agent_profile (agent_user_id, profile_id, profile_name(60)),
                KEY idx_stock_agent (agent_user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS agent_card_transfers (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                from_agent_id INT UNSIGNED NULL DEFAULT NULL,
                to_agent_id INT UNSIGNED NOT NULL,
                profile_id INT UNSIGNED NOT NULL DEFAULT 0,
                profile_name VARCHAR(120) NOT NULL DEFAULT "",
                qty INT NOT NULL DEFAULT 0,
                wholesale_price DECIMAL(12,2) NOT NULL DEFAULT 0,
                agent_price DECIMAL(12,2) NOT NULL DEFAULT 0,
                note VARCHAR(255) NULL DEFAULT NULL,
                created_by INT UNSIGNED NULL DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                return_of_id INT UNSIGNED NULL DEFAULT NULL,
                xfer_state VARCHAR(12) NOT NULL DEFAULT "done",
                KEY idx_xfer_to (to_agent_id),
                KEY idx_xfer_from (from_agent_id),
                KEY idx_xfer_at (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS agent_card_payments (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                agent_user_id INT UNSIGNED NOT NULL,
                amount DECIMAL(12,2) NOT NULL DEFAULT 0,
                note VARCHAR(255) NULL DEFAULT NULL,
                created_by INT UNSIGNED NULL DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY idx_pay_agent (agent_user_id),
                KEY idx_pay_at (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );

        if (function_exists('tenants_ensure_column')) {
            tenants_ensure_column($pdo, 'agent_card_transfers', 'return_of_id', 'INT UNSIGNED NULL DEFAULT NULL');
            tenants_ensure_column($pdo, 'agent_card_transfers', 'tenant_id', 'INT UNSIGNED NOT NULL DEFAULT 1');
            tenants_ensure_column($pdo, 'agent_card_transfers', 'sas_ranges', 'TEXT NULL');
            tenants_ensure_column($pdo, 'agent_card_transfers', 'xfer_state', 'VARCHAR(12) NOT NULL DEFAULT \'done\'');
            tenants_ensure_column($pdo, 'agent_card_transfers', 'in_seen_at', 'DATETIME NULL DEFAULT NULL');
            $seenMark = dirname(__DIR__) . '/storage/cache/schema_card_in_seen.txt';
            if (!is_file($seenMark)) {
                try {
                    $pdo->exec('UPDATE agent_card_transfers SET in_seen_at = created_at WHERE in_seen_at IS NULL');
                } catch (Exception $eSeen) {
                }
                if (function_exists('app_schema_touch')) {
                    app_schema_touch('card_in_seen');
                }
            }
        }

        $ready = true;
        if (function_exists('app_schema_touch')) {
            app_schema_touch('card_acc_v2');
        }
    } catch (Exception $e) {
        $ready = false;
        throw $e;
    }
}

function card_transfer_profit($wholesalePrice, $agentPrice, $qty)
{
    $w = (float) $wholesalePrice;
    $a = (float) $agentPrice;
    $q = (int) $qty;
    return ($a - $w) * $q;
}

/** تكلفة صاحب الصفحة لهذه الفئة: السعر اللي يدفعه هو، مو سعر البيع. */
function card_sender_package_cost($pdo, $userId, $profileName, $profileId = 0)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo || !function_exists('account_package_rates')) {
        return 0.0;
    }
    $rates = account_package_rates($pdo, $userId, $profileName, (int) $profileId);
    if (!empty($rates['found']) && (float) $rates['cost'] > 0) {
        return (float) $rates['cost'];
    }
    if (!function_exists('agent_card_prices_list')) {
        return 0.0;
    }
    $want = function_exists('card_price_soft_key') ? card_price_soft_key($profileName) : strtolower(trim((string) $profileName));
    $pid = (int) $profileId;
    foreach (agent_card_prices_list($pdo, $userId) as $row) {
        $rowName = isset($row['profile_name']) ? (string) $row['profile_name'] : '';
        $soft = function_exists('card_price_soft_key') ? card_price_soft_key($rowName) : strtolower(trim($rowName));
        $rowPid = isset($row['profile_id']) ? (int) $row['profile_id'] : 0;
        if ($want === '' || ($soft !== $want && !($pid > 0 && $rowPid === $pid))) {
            continue;
        }
        $w = isset($row['wholesale_price']) ? (float) $row['wholesale_price'] : 0;
        if ($w > 0) {
            return $w;
        }
    }
    return 0.0;
}

/** ربح التحويل = سعر البيع ناقص تكلفة المرسل. إذا السعر القديم انحفظ مساوي للتكلفة الغلط، نرجّع الفرق الصح. */
function card_transfer_show_profit($pdo, $row)
{
    if (!is_array($row)) {
        return 0.0;
    }
    $qty = isset($row['qty']) ? (int) $row['qty'] : 0;
    $sell = isset($row['agent_price']) ? (float) $row['agent_price'] : 0;
    $storedW = isset($row['wholesale_price']) ? (float) $row['wholesale_price'] : 0;
    $fromId = isset($row['from_agent_id']) ? (int) $row['from_agent_id'] : 0;
    $name = isset($row['profile_name']) ? (string) $row['profile_name'] : '';
    $pid = isset($row['profile_id']) ? (int) $row['profile_id'] : 0;
    $cost = card_sender_package_cost($pdo, $fromId, $name, $pid);
    if ($cost > 0 && $sell > $cost) {
        return ($sell - $cost) * $qty;
    }
    return ($sell - $storedW) * $qty;
}

function card_outgoing_profit_total($pdo, $userId, $since = '')
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return 0.0;
    }
    ensure_card_accounting_tables($pdo);
    $since = trim((string) $since);
    $sinceSql = '';
    $bind = array(':a' => $userId, ':b' => $userId);
    if ($since !== '') {
        $sinceSql = ' AND created_at >= :since';
        $bind[':since'] = $since;
    }
    try {
        $st = $pdo->prepare(
            'SELECT from_agent_id, to_agent_id, profile_id, profile_name, qty, wholesale_price, agent_price, return_of_id
             FROM agent_card_transfers
             WHERE (from_agent_id = :a OR to_agent_id = :b)
               AND (xfer_state IS NULL OR xfer_state = "" OR xfer_state = "done")' . $sinceSql
        );
        $st->execute($bind);
        $rows = $st->fetchAll();
    } catch (Exception $e) {
        return 0.0;
    }
    $sum = 0.0;
    foreach ($rows as $row) {
        $profit = card_transfer_show_profit($pdo, $row);
        $ret = !empty($row['return_of_id']);
        $fromId = isset($row['from_agent_id']) ? (int) $row['from_agent_id'] : 0;
        $toId = isset($row['to_agent_id']) ? (int) $row['to_agent_id'] : 0;
        if (!$ret && $fromId === $userId) {
            $sum += $profit;
        } elseif ($ret && $toId === $userId) {
            $sum -= $profit;
        }
    }
    return $sum;
}

/** سعر الجملة لهذه الصفحة وسعر البيع للمشترك، والفرق. */
function portal_price_margin($pdo, $userId, $serviceName, $sasId, $sellStored, $costStored)
{
    $userId = (int) $userId;
    $sasId = (int) $sasId;
    $sell = (float) $sellStored;
    $cost = 0.0;
    if ($userId > 0 && function_exists('account_package_rates')) {
        $rates = account_package_rates($pdo, $userId, (string) $serviceName, $sasId);
        if (!empty($rates['found']) && (float) $rates['cost'] > 0) {
            $cost = (float) $rates['cost'];
        }
    }
    if ($cost <= 0) {
        $cost = (float) $costStored;
    }
    $sheetSell = 0.0;
    if ($userId > 0 && function_exists('account_customer_sell_price')) {
        $sheetSell = (float) account_customer_sell_price($pdo, (string) $serviceName, $sasId, $userId);
    }
    if ($sheetSell > $sell) {
        $sell = $sheetSell;
    }
    $gain = $sell - $cost;
    if ($gain < 0) {
        $gain = 0.0;
    }
    return array('sell' => $sell, 'cost' => $cost, 'profit' => $gain);
}

function account_profit_user_label($pdo, $userId)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return '';
    }
    try {
        $st = $pdo->prepare('SELECT username, display_name FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $userId));
        $row = $st->fetch();
    } catch (Exception $e) {
        return '';
    }
    if (!$row) {
        return '';
    }
    $display = isset($row['display_name']) ? trim((string) $row['display_name']) : '';
    if ($display !== '') {
        return $display;
    }
    return isset($row['username']) ? trim((string) $row['username']) : '';
}

function account_profit_chain_ids($pdo, $leafId)
{
    $ids = array();
    $cur = (int) $leafId;
    $guard = 0;
    while ($cur > 0 && $guard < 24) {
        $guard++;
        if (in_array($cur, $ids, true)) {
            break;
        }
        $ids[] = $cur;
        $cur = function_exists('account_user_boss_id') ? (int) account_user_boss_id($pdo, $cur) : 0;
    }
    return $ids;
}

function account_profit_page_cost($pdo, $userId, $name, $sasId)
{
    $paid = function_exists('account_saved_purchase_price')
        ? (float) account_saved_purchase_price($pdo, $userId, $name, $sasId)
        : 0;
    return $paid > 0 ? $paid : 0;
}

function ensure_activation_profit_table($pdo)
{
    static $ready = false;
    if ($ready || !$pdo) {
        return;
    }
    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS activation_profit_ledger (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                subscription_id INT UNSIGNED NOT NULL,
                subscriber_id INT UNSIGNED NOT NULL,
                beneficiary_user_id INT UNSIGNED NOT NULL,
                agency_user_id INT UNSIGNED NOT NULL DEFAULT 0,
                profile_name VARCHAR(190) NOT NULL DEFAULT "",
                cost_price DECIMAL(12,2) NOT NULL DEFAULT 0,
                sell_price DECIMAL(12,2) NOT NULL DEFAULT 0,
                profit DECIMAL(12,2) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                UNIQUE KEY uq_profit_hop (subscription_id, beneficiary_user_id),
                KEY idx_profit_user (beneficiary_user_id, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $ready = true;
    } catch (Exception $e) {
        $ready = false;
    }
}

function account_record_activation_profit($pdo, $subscriptionId, $subscriberId, $serviceName, $sasId, $sellPrice, $when = '')
{
    $subscriptionId = (int) $subscriptionId;
    $subscriberId = (int) $subscriberId;
    $sellPrice = (float) $sellPrice;
    $serviceName = trim((string) $serviceName);
    if ($subscriptionId <= 0 || $subscriberId <= 0 || $serviceName === '' || $sellPrice <= 0 || !$pdo) {
        return 0;
    }
    ensure_activation_profit_table($pdo);
    $leafId = 0;
    try {
        $st = $pdo->prepare('SELECT agent_user_id FROM subscribers WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $subscriberId));
        $leafId = (int) $st->fetchColumn();
    } catch (Exception $e) {
        $leafId = 0;
    }
    if ($leafId <= 0 && function_exists('current_admin')) {
        $me = current_admin();
        $leafId = $me ? (int) $me['id'] : 0;
    }
    if ($leafId <= 0) {
        return 0;
    }
    $chain = account_profit_chain_ids($pdo, $leafId);
    if (!$chain) {
        return 0;
    }
    if ($when === '') {
        $when = date('Y-m-d H:i:s');
    }
    $wrote = 0;
    $count = count($chain);
    for ($i = 0; $i < $count; $i++) {
        $uid = (int) $chain[$i];
        $cost = account_profit_page_cost($pdo, $uid, $serviceName, $sasId);
        if ($i === 0) {
            $sell = $sellPrice;
            $agencyId = $uid;
        } else {
            $childId = (int) $chain[$i - 1];
            $sell = account_profit_page_cost($pdo, $childId, $serviceName, $sasId);
            $agencyId = $childId;
        }
        $profit = $sell - $cost;
        if ($profit < 0) {
            $profit = 0;
        }
        try {
            $ins = $pdo->prepare(
                'INSERT INTO activation_profit_ledger
                    (subscription_id, subscriber_id, beneficiary_user_id, agency_user_id, profile_name, cost_price, sell_price, profit, created_at)
                 VALUES (:sub, :sid, :ben, :ag, :pkg, :cost, :sell, :profit, :at)
                 ON DUPLICATE KEY UPDATE
                    agency_user_id = VALUES(agency_user_id),
                    profile_name = VALUES(profile_name),
                    cost_price = VALUES(cost_price),
                    sell_price = VALUES(sell_price),
                    profit = VALUES(profit)'
            );
            $ins->execute(array(
                ':sub' => $subscriptionId,
                ':sid' => $subscriberId,
                ':ben' => $uid,
                ':ag' => $agencyId,
                ':pkg' => $serviceName,
                ':cost' => $cost,
                ':sell' => $sell,
                ':profit' => $profit,
                ':at' => $when,
            ));
            $wrote++;
        } catch (Exception $eIns) {
        }
    }
    return $wrote;
}

function account_profit_backfill_month($pdo, $since, $until)
{
    if (!$pdo) {
        return;
    }
    ensure_activation_profit_table($pdo);
    $sql = 'SELECT sub.id, sub.subscriber_id, sub.service_name, sub.monthly_price, sub.created_at, s.agent_user_id
            FROM subscriptions sub
            JOIN subscribers s ON s.id = sub.subscriber_id
            WHERE sub.monthly_price > 0';
    $bind = array();
    if (trim((string) $since) !== '') {
        $sql .= ' AND sub.created_at >= :a';
        $bind[':a'] = $since;
    }
    if (trim((string) $until) !== '') {
        $sql .= ' AND sub.created_at < :b';
        $bind[':b'] = $until;
    }
    $sql .= ' ORDER BY sub.id DESC LIMIT 400';
    try {
        $st = $pdo->prepare($sql);
        $st->execute($bind);
        $rows = $st->fetchAll();
    } catch (Exception $e) {
        return;
    }
    foreach ($rows as $row) {
        $subId = (int) $row['id'];
        try {
            $chk = $pdo->prepare('SELECT id FROM activation_profit_ledger WHERE subscription_id = :id LIMIT 1');
            $chk->execute(array(':id' => $subId));
            if ($chk->fetchColumn()) {
                continue;
            }
        } catch (Exception $eChk) {
            continue;
        }
        account_record_activation_profit(
            $pdo,
            $subId,
            (int) $row['subscriber_id'],
            (string) $row['service_name'],
            0,
            (float) $row['monthly_price'],
            (string) $row['created_at']
        );
    }
}

function portal_subscriber_profit_rows($pdo, $since, $until)
{
    $out = array('rows' => array(), 'total' => 0.0);
    if (!$pdo) {
        return $out;
    }
    $me = function_exists('current_admin') ? current_admin() : null;
    $uid = $me ? (int) $me['id'] : 0;
    if ($uid <= 0) {
        return $out;
    }
    ensure_activation_profit_table($pdo);
    $sql = 'SELECT l.created_at, l.profile_name, l.cost_price, l.sell_price, l.profit,
                   l.agency_user_id, s.name, s.phone, s.sas_username
            FROM activation_profit_ledger l
            JOIN subscribers s ON s.id = l.subscriber_id
            WHERE l.beneficiary_user_id = :uid';
    $bind = array(':uid' => $uid);
    $since = trim((string) $since);
    $until = trim((string) $until);
    if ($since !== '') {
        $sql .= ' AND l.created_at >= :a';
        $bind[':a'] = $since;
    }
    if ($until !== '') {
        $sql .= ' AND l.created_at < :b';
        $bind[':b'] = $until;
    }
    $sql .= ' ORDER BY l.id DESC LIMIT 400';
    try {
        $st = $pdo->prepare($sql);
        $st->execute($bind);
        $raw = $st->fetchAll();
    } catch (Exception $e) {
        $raw = array();
    }
    foreach ($raw as $ar) {
        $profit = isset($ar['profit']) ? (float) $ar['profit'] : 0;
        $out['total'] += $profit;
        $who = isset($ar['name']) ? trim((string) $ar['name']) : '';
        if ($who === '' && !empty($ar['sas_username'])) {
            $who = (string) $ar['sas_username'];
        }
        $agencyId = isset($ar['agency_user_id']) ? (int) $ar['agency_user_id'] : 0;
        $agency = function_exists('account_profit_user_label') ? account_profit_user_label($pdo, $agencyId) : '';
        $out['rows'][] = array(
            'when' => isset($ar['created_at']) ? (string) $ar['created_at'] : '',
            'name' => $who,
            'phone' => isset($ar['phone']) ? (string) $ar['phone'] : '',
            'pkg' => isset($ar['profile_name']) ? (string) $ar['profile_name'] : '',
            'sell' => isset($ar['sell_price']) ? (float) $ar['sell_price'] : 0,
            'cost' => isset($ar['cost_price']) ? (float) $ar['cost_price'] : 0,
            'profit' => $profit,
            'agency' => $agency,
            'user' => !empty($ar['sas_username']) ? (string) $ar['sas_username'] : $who,
        );
    }
    return $out;
}

function portal_card_profit_rows($pdo, $userId, $since, $until)
{
    $out = array('rows' => array(), 'total' => 0.0);
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return $out;
    }
    if (function_exists('ensure_card_accounting_tables')) {
        ensure_card_accounting_tables($pdo);
    }
    $sql = 'SELECT t.created_at, t.from_agent_id, t.to_agent_id, t.profile_id, t.profile_name, t.qty,
                   t.wholesale_price, t.agent_price, t.return_of_id, u.display_name AS to_name, u.username AS to_user
            FROM agent_card_transfers t
            LEFT JOIN admin_users u ON u.id = t.to_agent_id
            WHERE (t.from_agent_id = :a OR t.to_agent_id = :b)
              AND (t.xfer_state IS NULL OR t.xfer_state = "" OR t.xfer_state = "done")';
    $bind = array(':a' => $userId, ':b' => $userId);
    $since = trim((string) $since);
    $until = trim((string) $until);
    if ($since !== '') {
        $sql .= ' AND t.created_at >= :s';
        $bind[':s'] = $since;
    }
    if ($until !== '') {
        $sql .= ' AND t.created_at < :u';
        $bind[':u'] = $until;
    }
    $sql .= ' ORDER BY t.id DESC LIMIT 400';
    try {
        $st = $pdo->prepare($sql);
        $st->execute($bind);
        $raw = $st->fetchAll();
    } catch (Exception $e) {
        return $out;
    }
    foreach ($raw as $row) {
        $profit = function_exists('card_transfer_show_profit') ? (float) card_transfer_show_profit($pdo, $row) : 0.0;
        $ret = !empty($row['return_of_id']);
        $fromId = isset($row['from_agent_id']) ? (int) $row['from_agent_id'] : 0;
        $toId = isset($row['to_agent_id']) ? (int) $row['to_agent_id'] : 0;
        $sign = 0;
        if (!$ret && $fromId === $userId) {
            $sign = 1;
        } elseif ($ret && $toId === $userId) {
            $sign = -1;
        }
        if ($sign === 0) {
            continue;
        }
        $gain = $profit * $sign;
        $out['total'] += $gain;
        $to = isset($row['to_name']) ? trim((string) $row['to_name']) : '';
        if ($to === '' && !empty($row['to_user'])) {
            $to = (string) $row['to_user'];
        }
        $cost = 0.0;
        if (function_exists('card_sender_package_cost')) {
            $cost = (float) card_sender_package_cost(
                $pdo,
                $fromId,
                isset($row['profile_name']) ? $row['profile_name'] : '',
                isset($row['profile_id']) ? $row['profile_id'] : 0
            );
        }
        if ($cost <= 0 && isset($row['wholesale_price'])) {
            $cost = (float) $row['wholesale_price'];
        }
        $out['rows'][] = array(
            'when' => isset($row['created_at']) ? (string) $row['created_at'] : '',
            'kind' => $ret ? 'return' : 'transfer',
            'to' => $to,
            'pkg' => isset($row['profile_name']) ? (string) $row['profile_name'] : '',
            'qty' => ((isset($row['qty']) ? (int) $row['qty'] : 0) * $sign),
            'cost' => $cost,
            'sell' => isset($row['agent_price']) ? (float) $row['agent_price'] : 0.0,
            'profit' => $gain,
        );
    }
    return $out;
}

function card_stock_row_key($profileId, $profileName)
{
    $profileId = (int) $profileId;
    $profileName = trim((string) $profileName);
    if ($profileName === '') {
        $profileName = '—';
    }
    return array($profileId, $profileName);
}

function card_stock_adjust($pdo, $agentUserId, $profileId, $profileName, $qtyDelta, $wholesalePrice, $agentPrice)
{
    $agentUserId = (int) $agentUserId;
    if ($agentUserId <= 0) {
        return false;
    }
    list($profileId, $profileName) = card_stock_row_key($profileId, $profileName);
    $qtyDelta = (int) $qtyDelta;
    if ($qtyDelta === 0) {
        return true;
    }

    $st = $pdo->prepare(
        'SELECT id, qty FROM agent_card_stock
         WHERE agent_user_id = :a AND profile_id = :p AND profile_name = :n LIMIT 1'
    );
    $st->execute(array(':a' => $agentUserId, ':p' => $profileId, ':n' => $profileName));
    $row = $st->fetch();

    if ($row) {
        $newQty = (int) $row['qty'] + $qtyDelta;
        if ($newQty < 0) {
            return false;
        }
        if ($newQty === 0) {
            $pdo->prepare('DELETE FROM agent_card_stock WHERE id = :id')->execute(array(':id' => (int) $row['id']));
            return true;
        }
        $pdo->prepare(
            'UPDATE agent_card_stock SET qty = :q, wholesale_price = :w, agent_price = :ap, updated_at = NOW()
             WHERE id = :id'
        )->execute(array(
            ':q' => $newQty,
            ':w' => (float) $wholesalePrice,
            ':ap' => (float) $agentPrice,
            ':id' => (int) $row['id'],
        ));
        return true;
    }

    if ($qtyDelta < 0) {
        return false;
    }

    $pdo->prepare(
        'INSERT INTO agent_card_stock (agent_user_id, profile_id, profile_name, qty, wholesale_price, agent_price)
         VALUES (:a, :p, :n, :q, :w, :ap)'
    )->execute(array(
        ':a' => $agentUserId,
        ':p' => $profileId,
        ':n' => $profileName,
        ':q' => $qtyDelta,
        ':w' => (float) $wholesalePrice,
        ':ap' => (float) $agentPrice,
    ));
    return true;
}

function card_agent_category_lines($bag, $priceRows)
{
    $byKey = array();
    $bySoft = array();
    if (is_array($priceRows)) {
        foreach ($priceRows as $pr) {
            if (!is_array($pr)) {
                continue;
            }
            $k = card_name_key(isset($pr['profile_name']) ? $pr['profile_name'] : '');
            if ($k === '') {
                continue;
            }
            $byKey[$k] = $pr;
            $soft = card_price_soft_key(isset($pr['profile_name']) ? $pr['profile_name'] : '');
            if ($soft !== '' && !isset($bySoft[$soft])) {
                $bySoft[$soft] = $pr;
            }
        }
    }
    $lines = array();
    if (!is_array($bag)) {
        return $lines;
    }
    foreach ($bag as $name => $qty) {
        $qty = (int) $qty;
        $name = trim((string) $name);
        if ($qty <= 0 || $name === '') {
            continue;
        }
        $k = card_name_key($name);
        $pr = ($k !== '' && isset($byKey[$k])) ? $byKey[$k] : null;
        if (!$pr) {
            $soft = card_price_soft_key($name);
            if ($soft !== '' && isset($bySoft[$soft])) {
                $pr = $bySoft[$soft];
            }
        }
        $pid = ($pr && isset($pr['profile_id'])) ? (int) $pr['profile_id'] : 0;
        $unit = 0.0;
        if ($pr) {
            $unit = isset($pr['agent_price']) ? (float) $pr['agent_price'] : 0.0;
            if ($unit <= 0 && isset($pr['wholesale_price'])) {
                $unit = (float) $pr['wholesale_price'];
            }
        }
        $lines[] = array(
            'name' => $name,
            'profile_id' => $pid,
            'qty' => $qty,
            'unit' => $unit,
            'amount' => $unit * $qty,
        );
    }
    return $lines;
}

function card_name_key($name)
{
    $s = strtolower(trim((string) $name));
    $s = str_replace(array('_', '–', '—', ' '), '-', $s);
    $s = preg_replace('/-+/', '-', $s);
    return trim((string) $s, '-');
}

function card_price_soft_key($name)
{
    $s = card_name_key($name);
    $s = preg_replace('/-?msl$/', '', $s);
    $s = str_replace('-', '', $s);
    return $s;
}

function card_stock_match($pdo, $agentUserId, $profileId, $profileName)
{
    $agentUserId = (int) $agentUserId;
    list($profileId, $profileName) = card_stock_row_key($profileId, $profileName);
    if ($agentUserId <= 0) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT id, profile_id, profile_name, qty FROM agent_card_stock
         WHERE agent_user_id = :a AND qty > 0'
    );
    $st->execute(array(':a' => $agentUserId));
    $rows = $st->fetchAll();
    $want = card_name_key($profileName);
    $exact = null;
    $byName = null;
    $byPid = null;
    foreach ($rows as $r) {
        $rn = card_name_key($r['profile_name']);
        $rp = (int) $r['profile_id'];
        if ($rp === (int) $profileId && $rn === $want) {
            $exact = $r;
            break;
        }
        if ($want !== '' && $rn === $want) {
            if (!$byName || (int) $r['qty'] > (int) $byName['qty']) {
                $byName = $r;
            }
        }
        if ((int) $profileId > 0 && $rp === (int) $profileId) {
            if (!$byPid || (int) $r['qty'] > (int) $byPid['qty']) {
                $byPid = $r;
            }
        }
    }
    if ($exact) {
        return $exact;
    }
    if ($byName) {
        return $byName;
    }
    if ($byPid) {
        return $byPid;
    }
    return null;
}

/**
 * @return array(bool ok, string message, int transfer_id)
 */
/** نفس السجل، أو وكالة بوابتها تحت الحساب الحالي بشجرة الساس */
function card_transfer_party_allowed($pdo, $userId)
{
    $userId = (int) $userId;
    if ($userId <= 0) {
        return false;
    }
    if (function_exists('admin_user_same_tenant') && admin_user_same_tenant($pdo, $userId)) {
        return true;
    }
    if (!function_exists('get_admin_user') || !function_exists('portal_agency_reports_to_me')) {
        return false;
    }
    $row = get_admin_user($pdo, $userId);
    return $row && portal_agency_reports_to_me($pdo, $row);
}

function transfer_cards($pdo, $fromAgentId, $toAgentId, $profileId, $profileName, $qty, $wholesalePrice, $agentPrice, $note, $createdBy, $skipSourceDeduct = false, $sasRanges = null)
{
    ensure_card_accounting_tables($pdo);

    $fromAgentId = (int) $fromAgentId;
    $toAgentId = (int) $toAgentId;
    $qty = (int) $qty;
    list($profileId, $profileName) = card_stock_row_key($profileId, $profileName);
    $note = trim((string) $note);
    $createdBy = (int) $createdBy;

    if ($toAgentId <= 0) {
        return array(false, 'to_agent_required', 0);
    }
    if ($qty <= 0) {
        return array(false, 'qty_invalid', 0);
    }
    $rangesJson = '';
    if (is_array($sasRanges)) {
        $rangesJson = json_encode(array_values($sasRanges));
    } elseif (is_string($sasRanges)) {
        $rangesJson = trim($sasRanges);
    }
    $sasBacked = ($rangesJson !== '' && $rangesJson !== '[]' && $rangesJson !== 'null');
    if (!$sasBacked && function_exists('agent_card_prices_list')) {
        $priced = agent_card_prices_list($pdo, $toAgentId);
        if (!$priced) {
            return array(false, 'price_required', 0);
        }
    }
    if ($fromAgentId > 0 && $fromAgentId === $toAgentId) {
        return array(false, 'same_agent', 0);
    }
    if (!card_transfer_party_allowed($pdo, $toAgentId)) {
        return array(false, 'to_agent_required', 0);
    }
    if ($fromAgentId > 0 && !card_transfer_party_allowed($pdo, $fromAgentId)) {
        return array(false, 'to_agent_required', 0);
    }

    try {
        if ($fromAgentId > 0 && !$skipSourceDeduct && !$sasBacked) {
            $src = card_stock_match($pdo, $fromAgentId, $profileId, $profileName);
            if (!$src || (int) $src['qty'] < $qty) {
                return array(false, 'insufficient_stock', 0);
            }
            $profileId = (int) $src['profile_id'];
            $profileName = (string) $src['profile_name'];
        }

        $pdo->beginTransaction();

        if ($fromAgentId > 0 && !$skipSourceDeduct) {
            $srcNow = card_stock_match($pdo, $fromAgentId, $profileId, $profileName);
            if ($srcNow && (int) $srcNow['qty'] >= $qty) {
                $profileId = (int) $srcNow['profile_id'];
                $profileName = (string) $srcNow['profile_name'];
            $ok = card_stock_adjust($pdo, $fromAgentId, $profileId, $profileName, -$qty, $wholesalePrice, $agentPrice);
                if (!$ok && !$sasBacked) {
                    $pdo->rollBack();
                    return array(false, 'insufficient_stock', 0);
                }
            } elseif (!$sasBacked) {
                $pdo->rollBack();
                return array(false, 'insufficient_stock', 0);
            }
        }

        $ok = card_stock_adjust($pdo, $toAgentId, $profileId, $profileName, $qty, $wholesalePrice, $agentPrice);
        if (!$ok) {
            $pdo->rollBack();
            return array(false, 'stock_update_failed', 0);
        }

        $tenantId = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
        try {
            $stT = $pdo->prepare('SELECT tenant_id FROM admin_users WHERE id = :id LIMIT 1');
            $stT->execute(array(':id' => $toAgentId));
            $t = (int) $stT->fetchColumn();
            if ($t > 0) {
                $tenantId = $t;
            }
        } catch (Exception $e) {
        }

        $insParams = array(
            ':f' => $fromAgentId > 0 ? $fromAgentId : null,
            ':t' => $toAgentId,
            ':p' => $profileId,
            ':n' => $profileName,
            ':q' => $qty,
            ':w' => (float) $wholesalePrice,
            ':ap' => (float) $agentPrice,
            ':note' => $note !== '' ? $note : null,
            ':by' => $createdBy > 0 ? $createdBy : null,
        );
        try {
            $ins = $pdo->prepare(
                'INSERT INTO agent_card_transfers
                 (from_agent_id, to_agent_id, profile_id, profile_name, qty, wholesale_price, agent_price, note, created_by, tenant_id, sas_ranges)
                 VALUES (:f, :t, :p, :n, :q, :w, :ap, :note, :by, :tid, :sas)'
            );
            $insParams[':tid'] = $tenantId;
            $insParams[':sas'] = $sasBacked ? $rangesJson : null;
            $ins->execute($insParams);
        } catch (Exception $e) {
        $ins = $pdo->prepare(
            'INSERT INTO agent_card_transfers
             (from_agent_id, to_agent_id, profile_id, profile_name, qty, wholesale_price, agent_price, note, created_by)
             VALUES (:f, :t, :p, :n, :q, :w, :ap, :note, :by)'
        );
        $ins->execute(array(
            ':f' => $fromAgentId > 0 ? $fromAgentId : null,
            ':t' => $toAgentId,
            ':p' => $profileId,
            ':n' => $profileName,
            ':q' => $qty,
            ':w' => (float) $wholesalePrice,
            ':ap' => (float) $agentPrice,
            ':note' => $note !== '' ? $note : null,
            ':by' => $createdBy > 0 ? $createdBy : null,
        ));
        }
        $xferId = (int) $pdo->lastInsertId();
        $pdo->commit();
        return array(true, 'ok', $xferId);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return array(false, $e->getMessage(), 0);
    }
}

function card_agent_stock_summary($pdo, $agentUserId)
{
    ensure_card_accounting_tables($pdo);
    $agentUserId = (int) $agentUserId;
    if ($agentUserId <= 0) {
        return array('rows' => array(), 'total_qty' => 0);
    }
    $st = $pdo->prepare(
        'SELECT profile_id, profile_name, qty, wholesale_price, agent_price
         FROM agent_card_stock
         WHERE agent_user_id = :a AND qty > 0
         ORDER BY profile_name ASC, profile_id ASC'
    );
    $st->execute(array(':a' => $agentUserId));
    $rows = $st->fetchAll();
    $total = 0;
    foreach ($rows as $r) {
        $total += (int) $r['qty'];
    }
    return array('rows' => $rows, 'total_qty' => $total);
}

function card_agent_transfers_incoming($pdo, $agentUserId)
{
    ensure_card_accounting_tables($pdo);
    $agentUserId = (int) $agentUserId;
    if ($agentUserId <= 0) {
        return array('count' => 0, 'qty' => 0, 'sale_total' => 0.0, 'profit_total' => 0.0);
    }
    $st = $pdo->prepare(
        'SELECT COALESCE(COUNT(*),0) AS c,
                COALESCE(SUM(qty),0) AS q,
                COALESCE(SUM(agent_price * qty),0) AS sale,
                COALESCE(SUM((agent_price - wholesale_price) * qty),0) AS profit
         FROM agent_card_transfers WHERE to_agent_id = :a'
    );
    $st->execute(array(':a' => $agentUserId));
    $row = $st->fetch();
    $qty = $row ? (int) $row['q'] : 0;
    $sale = $row ? (float) $row['sale'] : 0.0;
    $profit = $row ? (float) $row['profit'] : 0.0;
    $count = $row ? (int) $row['c'] : 0;
    try {
        $stBack = $pdo->prepare(
            'SELECT COALESCE(SUM(qty),0) AS q,
                    COALESCE(SUM(agent_price * qty),0) AS sale,
                    COALESCE(SUM((agent_price - wholesale_price) * qty),0) AS profit
             FROM agent_card_transfers
             WHERE from_agent_id = :a AND return_of_id IS NOT NULL'
        );
        $stBack->execute(array(':a' => $agentUserId));
        $back = $stBack->fetch();
        if ($back) {
            $qty -= (int) $back['q'];
            $sale -= (float) $back['sale'];
            $profit -= (float) $back['profit'];
        }
    } catch (Exception $e) {
    }
    return array(
        'count' => $count,
        'qty' => $qty,
        'sale_total' => $sale,
        'profit_total' => $profit,
    );
}

function card_agent_payments_total($pdo, $agentUserId)
{
    ensure_card_accounting_tables($pdo);
    $agentUserId = (int) $agentUserId;
    if ($agentUserId <= 0) {
        return 0.0;
    }
    $st = $pdo->prepare(
        'SELECT COALESCE(SUM(amount),0) FROM agent_card_payments WHERE agent_user_id = :a'
    );
    $st->execute(array(':a' => $agentUserId));
    return (float) $st->fetchColumn();
}

function card_agent_remaining_balance($pdo, $agentUserId)
{
    $incoming = card_agent_transfers_incoming($pdo, $agentUserId);
    $paid = card_agent_payments_total($pdo, $agentUserId);
    return (float) $incoming['sale_total'] - $paid;
}

function card_agent_running_debt($pdo, $agentUserId)
{
    $agentUserId = (int) $agentUserId;
    $base = card_agent_remaining_balance($pdo, $agentUserId);
    if ($agentUserId <= 0 || !$pdo) {
        return $base;
    }
    $parentId = 0;
    try {
        $stP = $pdo->prepare('SELECT reports_to_user_id FROM admin_users WHERE id = :id LIMIT 1');
        $stP->execute(array(':id' => $agentUserId));
        $parentId = (int) $stP->fetchColumn();
    } catch (Exception $e) {
        $parentId = 0;
    }
    if ($parentId <= 0) {
        return $base;
    }
    try {
        $st = $pdo->prepare(
            'SELECT COALESCE(SUM(agent_price * qty),0)
             FROM agent_card_transfers
             WHERE from_agent_id = :a AND to_agent_id = :p
               AND (return_of_id IS NULL OR return_of_id = 0)
               AND (xfer_state IS NULL OR xfer_state = \'\' OR xfer_state = \'done\')'
        );
        $st->execute(array(':a' => $agentUserId, ':p' => $parentId));
        $base -= (float) $st->fetchColumn();
    } catch (Exception $e) {
    }
    return $base;
}

function card_child_sas_manager_ids($pdo, $homeId)
{
    $homeId = (int) $homeId;
    $ids = array();
    try {
        $st = $pdo->query(
            'SELECT id, sas_manager_id FROM admin_users
             WHERE sas_manager_id IS NOT NULL AND sas_manager_id > 0'
        );
        foreach ($st->fetchAll() as $u) {
            if ((int) $u['id'] === $homeId) {
                continue;
            }
            $mid = (int) $u['sas_manager_id'];
            if ($mid > 0) {
                $ids[$mid] = $mid;
            }
        }
    } catch (Exception $e) {
    }
    return array_values($ids);
}

function card_sas_id_from_tree_names($names)
{
    if (!function_exists('portal_sas_manager_tree_file')) {
        return 0;
    }
    $file = portal_sas_manager_tree_file();
    if (!is_file($file)) {
        return 0;
    }
    $raw = json_decode((string) @file_get_contents($file), true);
    $rows = (is_array($raw) && isset($raw['rows']) && is_array($raw['rows'])) ? $raw['rows'] : array();
    if (!$rows) {
        return 0;
    }
    $exact = array();
    $norm = array();
    foreach ($names as $name) {
        $key = strtolower(trim((string) $name));
        if ($key === '') {
            continue;
        }
        $exact[$key] = true;
        $n = preg_replace('/[^a-z0-9]/', '', $key);
        if ($n !== '') {
            $norm[$n] = true;
        }
    }
    if (!$exact) {
        return 0;
    }
    $bestId = 0;
    $bestScore = 0;
    $tie = false;
    foreach ($rows as $node) {
        if (!is_array($node) || empty($node['id']) || !is_numeric($node['id'])) {
            continue;
        }
        $id = (int) $node['id'];
        $uname = isset($node['username']) ? strtolower(trim((string) $node['username'])) : '';
        if ($id <= 0 || $uname === '') {
            continue;
        }
        $score = 0;
        if (isset($exact[$uname])) {
            $score = 3;
        } else {
            $un = preg_replace('/[^a-z0-9]/', '', $uname);
            if ($un !== '' && isset($norm[$un])) {
                $score = 2;
            }
        }
        if ($score < 2 || $score < $bestScore) {
            continue;
        }
        if ($score === $bestScore && $bestId > 0 && $bestId !== $id) {
            $tie = true;
            continue;
        }
        if ($score > $bestScore) {
            $tie = false;
            $bestId = $id;
            $bestScore = $score;
        }
    }
    if ($tie || $bestId <= 0) {
        return 0;
    }
    return $bestId;
}

function card_user_sas_manager_id($pdo, $userId, $homeId, $api)
{
    $userId = (int) $userId;
    $homeId = (int) $homeId;
    if ($userId <= 0) {
        return 0;
    }
    if ($userId === $homeId) {
        if ($api && method_exists($api, 'loggedManagerId')) {
            return (int) $api->loggedManagerId();
        }
        return 0;
    }
    if (!function_exists('get_admin_user')) {
        return 0;
    }
    $row = get_admin_user($pdo, $userId);
    if (!$row) {
        return 0;
    }
    if (!empty($row['sas_manager_id'])) {
        return (int) $row['sas_manager_id'];
    }
    $names = array();
    if (!empty($row['username'])) {
        $names[] = (string) $row['username'];
    }
    if (!empty($row['display_name'])) {
        $names[] = (string) $row['display_name'];
    }
    $found = card_sas_id_from_tree_names($names);
    if ($found > 0) {
        return $found;
    }
    if ($api && method_exists($api, 'findManagerIdByNames')) {
        $found = (int) $api->findManagerIdByNames($names);
        if ($found > 0) {
            return $found;
        }
    }
    return 0;
}

function card_sas_stock_forget()
{
    unset($_SESSION['card_sas_stock_map_v1'], $_SESSION['card_sas_stock_map_v1_at']);
    if (function_exists('sas_cards_inventory_forget')) {
        sas_cards_inventory_forget();
    }
}

function card_sas_stock_file($homeId)
{
    $dir = dirname(__DIR__) . '/storage/cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return $dir . '/card_stock_recent_h' . (int) $homeId . '.json';
}

function card_sas_stock_read($homeId)
{
    $path = card_sas_stock_file($homeId);
    if (!is_file($path)) {
        return null;
    }
    $j = @json_decode((string) @file_get_contents($path), true);
    if (!is_array($j) || !isset($j['map']) || !is_array($j['map'])) {
        return null;
    }
    return array(
        'at' => isset($j['at']) ? (int) $j['at'] : 0,
        'map' => $j['map'],
    );
}

function card_sas_stock_remember($homeId, $userId, $bag)
{
    $homeId = (int) $homeId;
    $userId = (int) $userId;
    if ($homeId <= 0 || $userId <= 0 || !is_array($bag)) {
        return;
    }
    $hit = card_sas_stock_read($homeId);
    $map = ($hit && isset($hit['map']) && is_array($hit['map'])) ? $hit['map'] : array();
    $map[$userId] = $bag;
    @file_put_contents(card_sas_stock_file($homeId), json_encode(array('at' => time(), 'map' => $map)));
}

function card_bag_unused_sum($bag)
{
    $n = 0;
    if (!is_array($bag)) {
        return 0;
    }
    foreach ($bag as $q) {
        $n += (int) $q;
    }
    return $n;
}

function card_bag_take_higher($base, $extra)
{
    if (!is_array($base)) {
        $base = array();
    }
    if (!is_array($extra)) {
        return $base;
    }
    foreach ($extra as $nm => $q) {
        $q = (int) $q;
        $nm = trim((string) $nm);
        if ($nm === '' || $q < 1) {
            continue;
        }
        $hit = null;
        $soft = function_exists('card_price_soft_key') ? card_price_soft_key($nm) : '';
        foreach ($base as $bn => $bq) {
            if ((string) $bn === $nm) {
                $hit = (string) $bn;
                break;
            }
            if ($soft !== '' && function_exists('card_price_soft_key') && card_price_soft_key($bn) === $soft) {
                $hit = (string) $bn;
                break;
            }
        }
        if ($hit === null) {
            $base[$nm] = $q;
            continue;
        }
        if ($q > (int) $base[$hit]) {
            $base[$hit] = $q;
        }
    }
    return $base;
}

/** جرد وكالة ثانية (مثل wifi@office) عندما سلسلة الأب ما تعرض كروتها. */
function card_portal_admin_unused_bag($pdo, $userId, $homeId)
{
    $userId = (int) $userId;
    $homeId = (int) $homeId;
    if (!$pdo || $userId <= 0 || $userId === $homeId) {
        return null;
    }
    static $memo = array();
    $mk = $userId . ':' . $homeId;
    if (array_key_exists($mk, $memo)) {
        return $memo[$mk];
    }
    $memo[$mk] = null;
    $tid = 0;
    try {
        $st = $pdo->prepare('SELECT tenant_id, role FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $userId));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $tid = isset($row['tenant_id']) ? (int) $row['tenant_id'] : 0;
        $role = function_exists('normalize_admin_role')
            ? normalize_admin_role(isset($row['role']) ? $row['role'] : '')
            : (string) $row['role'];
        if ($tid <= 1 || $role !== 'admin') {
            return null;
        }
        $homeTid = 0;
        if ($homeId > 0) {
            $st = $pdo->prepare('SELECT tenant_id FROM admin_users WHERE id = :id LIMIT 1');
            $st->execute(array(':id' => $homeId));
            $homeTid = (int) $st->fetchColumn();
        }
        if ($homeTid > 0 && $homeTid === $tid) {
            return null;
        }
    } catch (Exception $e) {
        return null;
    }
    $path = dirname(__DIR__) . '/storage/cache/cards_inventory_own_t' . $tid . '.json';
    if (!is_file($path)) {
        return null;
    }
    $j = @json_decode((string) @file_get_contents($path), true);
    if (!is_array($j) || empty($j['groups']) || !is_array($j['groups'])) {
        return null;
    }
    $bag = array();
    foreach ($j['groups'] as $g) {
        if (!is_array($g)) {
            continue;
        }
        $name = isset($g['name']) ? trim((string) $g['name']) : '';
        $q = isset($g['unused']) ? (int) $g['unused'] : 0;
        if ($name === '' || $q <= 0) {
            continue;
        }
        if (!isset($bag[$name])) {
            $bag[$name] = 0;
        }
        $bag[$name] += $q;
    }
    if (!$bag) {
        return null;
    }
    $memo[$mk] = $bag;
    return $bag;
}

/** عدد الشاغر المحفوظ، أو قراءة صفحة واحدة من الساس إذا الناقص هذا الوكيل فقط */
function card_sas_stock_owner_bag($pdo, $config, $homeId, $agentId)
{
    $homeId = (int) $homeId;
    $agentId = (int) $agentId;
    if ($homeId <= 0 || $agentId <= 0) {
        return null;
    }
    $hit = card_sas_stock_read($homeId);
    if ($hit && isset($hit['map'][$agentId]) && is_array($hit['map'][$agentId])) {
        $bag = $hit['map'][$agentId];
        $ownBag = card_portal_admin_unused_bag($pdo, $agentId, $homeId);
        if (is_array($ownBag)) {
            $bag = card_bag_take_higher($bag, $ownBag);
        }
        if (card_bag_unused_sum($bag) > 0) {
            return $bag;
        }
        return $hit['map'][$agentId];
    }
    if ($agentId === $homeId) {
        return array();
    }
    $ownBag = card_portal_admin_unused_bag($pdo, $agentId, $homeId);
    if (is_array($ownBag) && card_bag_unused_sum($ownBag) > 0) {
        return $ownBag;
    }
    if (!function_exists('sas_make_connector') || !function_exists('sas_is_ready') || !sas_is_ready($config)) {
        return null;
    }
    $api = sas_make_connector($config);
    if (!$api || !method_exists($api, 'listSeriesStock')) {
        return null;
    }
    if (method_exists($api, 'setTimeout')) {
        $api->setTimeout(12);
    }
    if (function_exists('app_session_close')) {
        app_session_close();
    }
    $mid = function_exists('card_user_sas_manager_id') ? (int) card_user_sas_manager_id($pdo, $agentId, $homeId, $api) : 0;
    if ($mid <= 0) {
        $ownBag = card_portal_admin_unused_bag($pdo, $agentId, $homeId);
        if (is_array($ownBag) && card_bag_unused_sum($ownBag) > 0) {
            return $ownBag;
        }
        card_sas_stock_remember($homeId, $agentId, array());
        return array();
    }
    $rows = $api->listSeriesStock(1);
    if (!is_array($rows)) {
        return null;
    }
    $bag = array();
    $seen = 0;
    foreach ($rows as $r) {
        if (!is_array($r)) {
            continue;
        }
        if (!isset($r['owner']) || (int) $r['owner'] !== $mid) {
            continue;
        }
        if ($seen >= 14) {
            break;
        }
        $seen++;
        $name = isset($r['name']) ? trim((string) $r['name']) : '';
        if ($name === '') {
            continue;
        }
        if (!isset($bag[$name])) {
            $bag[$name] = 0;
        }
        $bag[$name] += isset($r['unused']) ? (int) $r['unused'] : 0;
    }
    $ownBag = card_portal_admin_unused_bag($pdo, $agentId, $homeId);
    if (is_array($ownBag)) {
        $bag = card_bag_take_higher($bag, $ownBag);
    }
    card_sas_stock_remember($homeId, $agentId, $bag);
    return $bag;
}

function card_sas_stock_users_missing($map, $users, $homeId)
{
    $missing = array();
    if (!is_array($users)) {
        return $missing;
    }
    if (!is_array($map)) {
        $map = array();
    }
    $homeId = (int) $homeId;
    foreach ($users as $u) {
        if (!is_array($u)) {
            continue;
        }
        $id = isset($u['id']) ? (int) $u['id'] : 0;
        if ($id <= 0 || $id === $homeId || (isset($map[$id]) && is_array($map[$id]))) {
            continue;
        }
        $missing[] = $u;
    }
    return $missing;
}

function card_sas_stock_map($pdo, $config, $homeId, $allowLive = true, $alsoUsers = array())
{
    $homeId = (int) $homeId;
    $ck = 'card_sas_stock_map_v5';
    $cached = null;
    $cachedAt = 0;
    if (!empty($_SESSION[$ck]) && is_array($_SESSION[$ck]) && !empty($_SESSION[$ck . '_at'])) {
        $cached = $_SESSION[$ck];
        $cachedAt = (int) $_SESSION[$ck . '_at'];
    }
    $fileHit = card_sas_stock_read($homeId);
    if ($fileHit && (int) $fileHit['at'] >= $cachedAt) {
        $cached = $fileHit['map'];
        $cachedAt = (int) $fileHit['at'];
    }
    $fresh = ($cached !== null && $cachedAt > 0 && (time() - $cachedAt) < 180);
    $missingUsers = card_sas_stock_users_missing($cached, $alsoUsers, $homeId);
    if ($cached !== null && ($fresh || !$allowLive) && !$missingUsers) {
        return $cached;
    }
    if (!$allowLive) {
        return array();
    }
    $map = array();
    if (!function_exists('sas_make_connector') || !function_exists('sas_is_ready') || !sas_is_ready($config)) {
        return $map;
    }
    $api = sas_make_connector($config);
    if (!$api || !method_exists($api, 'listSeriesStock')) {
        return $map;
    }
    if (method_exists($api, 'setTimeout')) {
        $api->setTimeout(20);
    }
    if (function_exists('app_session_close')) {
        app_session_close();
    }
    $rows = $api->listSeriesStock(1);
    if (!is_array($rows)) {
        return $map;
    }
    $byOwner = array();
    $seenOwner = array();
    foreach ($rows as $r) {
        if (!is_array($r)) {
            continue;
        }
        $owner = isset($r['owner']) ? (int) $r['owner'] : 0;
        $name = isset($r['name']) ? trim((string) $r['name']) : '';
        if ($name === '') {
            continue;
        }
        if (!isset($seenOwner[$owner])) {
            $seenOwner[$owner] = 0;
        }
        if ($seenOwner[$owner] >= 14) {
            continue;
        }
        $seenOwner[$owner]++;
        if (!isset($byOwner[$owner])) {
            $byOwner[$owner] = array();
        }
        if (!isset($byOwner[$owner][$name])) {
            $byOwner[$owner][$name] = 0;
        }
        $byOwner[$owner][$name] += isset($r['unused']) ? (int) $r['unused'] : 0;
    }
    $portalByManager = array();
    $pinlessDone = array();
    $pinlessLeft = 2;
    $homeTenant = 0;
    $sameTenant = array();
    try {
        $st = $pdo->prepare('SELECT tenant_id FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $homeId));
        $homeTenant = (int) $st->fetchColumn();
        $st = $pdo->query(
            'SELECT id, sas_manager_id, tenant_id FROM admin_users
             WHERE sas_manager_id IS NOT NULL AND sas_manager_id > 0'
        );
        foreach ($st->fetchAll() as $u) {
            $uid = (int) $u['id'];
            $mid = (int) $u['sas_manager_id'];
            $rowTenant = isset($u['tenant_id']) ? (int) $u['tenant_id'] : 0;
            if ($homeTenant > 0 && $rowTenant === $homeTenant) {
                $sameTenant[$uid] = true;
            }
            if ($uid <= 0 || $uid === $homeId || $mid <= 0) {
                continue;
            }
            if ($pinlessLeft > 0 && empty($byOwner[$mid]) && empty($pinlessDone[$mid]) && $homeTenant > 0 && isset($sameTenant[$uid])
                && method_exists($api, 'listPinlessOwnerSeries')) {
                $pinlessDone[$mid] = true;
                $pinlessLeft--;
                $extra = $api->listPinlessOwnerSeries($mid);
                if (is_array($extra)) {
                    foreach ($extra as $er) {
                        if (!is_array($er)) {
                            continue;
                        }
                        $nm = isset($er['name']) ? trim((string) $er['name']) : '';
                        $q = isset($er['unused']) ? (int) $er['unused'] : 0;
                        if ($nm === '' || $q <= 0) {
                            continue;
                        }
                        if (!isset($byOwner[$mid])) {
                            $byOwner[$mid] = array();
                        }
                        if (!isset($byOwner[$mid][$nm])) {
                            $byOwner[$mid][$nm] = 0;
                        }
                        $byOwner[$mid][$nm] += $q;
                    }
                }
            }
            $portalByManager[$mid] = $uid;
            $map[$uid] = isset($byOwner[$mid]) ? $byOwner[$mid] : array();
        }
        $stOpen = $pdo->query(
            'SELECT id, username, display_name FROM admin_users
             WHERE sas_manager_id IS NULL OR sas_manager_id = 0'
        );
        foreach ($stOpen->fetchAll() as $uOpen) {
            $uidOpen = (int) $uOpen['id'];
            if ($uidOpen <= 0 || $uidOpen === $homeId || isset($map[$uidOpen])) {
                continue;
            }
            $openNames = array();
            if (!empty($uOpen['username'])) {
                $openNames[] = (string) $uOpen['username'];
            }
            if (!empty($uOpen['display_name'])) {
                $openNames[] = (string) $uOpen['display_name'];
            }
            $openMid = card_sas_id_from_tree_names($openNames);
            if ($openMid <= 0 || empty($byOwner[$openMid]) || !is_array($byOwner[$openMid])) {
                continue;
            }
            $map[$uidOpen] = $byOwner[$openMid];
        }
        $leftAlso = 6;
        if (is_array($alsoUsers)) {
            foreach ($alsoUsers as $au) {
                if ($leftAlso <= 0) {
                    break;
                }
                if (!is_array($au)) {
                    continue;
                }
                $aidAlso = isset($au['id']) ? (int) $au['id'] : 0;
                if ($aidAlso <= 0 || $aidAlso === $homeId || isset($map[$aidAlso])) {
                    continue;
                }
                $leftAlso--;
                $midAlso = card_user_sas_manager_id($pdo, $aidAlso, $homeId, $api);
                if ($midAlso <= 0) {
                    continue;
                }
                $map[$aidAlso] = (isset($byOwner[$midAlso]) && is_array($byOwner[$midAlso])) ? $byOwner[$midAlso] : array();
            }
        }
    } catch (Exception $e) {
    }
    if ($homeId > 0) {
        $meManager = ($api && method_exists($api, 'loggedManagerId')) ? (int) $api->loggedManagerId() : 0;
        $map[$homeId] = ($meManager > 0 && isset($byOwner[$meManager])) ? $byOwner[$meManager] : array();
    }
    $savedAt = time();
    @file_put_contents(card_sas_stock_file($homeId), json_encode(array('at' => $savedAt, 'map' => $map)));
    if (session_status() !== PHP_SESSION_ACTIVE && function_exists('app_session_reopen')) {
        app_session_reopen();
    } elseif (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }
    $_SESSION[$ck] = $map;
    $_SESSION[$ck . '_at'] = $savedAt;
    if (function_exists('app_session_close')) {
        app_session_close();
    }
    return $map;
}

function card_sas_move_error($move, $lang)
{
    $isEn = ($lang === 'en');
    $msg = (is_array($move) && isset($move['message'])) ? trim((string) $move['message']) : '';
    if ($msg === 'unavailable') {
        return $isEn ? 'Not available on this page' : 'غير متوفر';
    }
    if (strpos($msg, 'short:') === 0) {
        $n = (int) substr($msg, 6);
        if ($n <= 0) {
            return $isEn ? 'Not available on this page' : 'غير متوفر';
        }
        return $isEn
            ? ('Not available. This page only has ' . $n)
            : ('غير متوفر. المتوفر في هذه الصفحة ' . $n . ' فقط');
    }
    if ($msg === 'login') {
        return $isEn ? 'Could not sign in to SAS' : 'تعذر الدخول إلى الساس';
    }
    if ($msg === 'not_first') {
        return $isEn ? 'The first card in the series is not free, so nothing was moved' : 'أول كارت بالسلسلة مو شاغر، ما اننقل شي حتى ما نمس كارت مستخدم';
    }
    if ($msg === 'pins') {
        return $isEn ? 'Could not read the series cards, so nothing was moved' : 'ما قدرنا نقرأ كروت السلسلة، ما اننقل شي';
    }
    if ($msg === 'undone') {
        return $isEn ? 'SAS moved a different count, the cards were put back, and the transfer was not saved' : 'الساس نقل عدد غير المطلوب، رجعنا الكروت وما انحفظ التحويل';
    }
    if ($msg === 'stuck') {
        return $isEn ? 'SAS moved extra cards and they could not be put back. Do not press return. Check the agent series in SAS' : 'الساس نقل كروت زيادة وما لقيناها حتى نرجعها. لا تدوس استرجاع، شوف سلسلة الوكيل بالساس';
    }
    if ($msg !== '' && $msg !== 'sas' && $msg !== 'qty' && $msg !== 'range') {
        return $isEn ? ('SAS refused the move: ' . $msg) : ('الساس رفض النقل: ' . $msg);
    }
    return $isEn ? 'SAS did not move the cards' : 'الساس ما نقل الكروت';
}

function card_transfer_return($pdo, $transferId, $homeId, $createdBy, $config = null)
{
    ensure_card_accounting_tables($pdo);
    $transferId = (int) $transferId;
    $homeId = (int) $homeId;
    $createdBy = (int) $createdBy;
    if ($transferId <= 0 || $homeId <= 0) {
        return array(false, 'not_returnable');
    }
    $st = $pdo->prepare('SELECT * FROM agent_card_transfers WHERE id = :id LIMIT 1');
    $st->execute(array(':id' => $transferId));
    $row = $st->fetch();
    if (!$row) {
        return array(false, 'not_returnable');
    }
    if (!empty($row['return_of_id'])) {
        return array(false, 'already_returned');
    }
    $chk = $pdo->prepare('SELECT id FROM agent_card_transfers WHERE return_of_id = :id LIMIT 1');
    $chk->execute(array(':id' => $transferId));
    if ($chk->fetch()) {
        return array(false, 'already_returned');
    }
    $toId = (int) $row['to_agent_id'];
    $fromId = isset($row['from_agent_id']) ? (int) $row['from_agent_id'] : 0;
    if ($toId <= 0 || $toId === $homeId) {
        return array(false, 'not_returnable');
    }
    if ($fromId > 0 && $fromId !== $homeId) {
        return array(false, 'not_returnable');
    }
    if (!card_transfer_party_allowed($pdo, $toId) || !card_transfer_party_allowed($pdo, $homeId)) {
        return array(false, 'not_returnable');
    }
    $qty = (int) $row['qty'];
    if ($qty <= 0) {
        return array(false, 'qty_invalid');
    }
    $pid = isset($row['profile_id']) ? (int) $row['profile_id'] : 0;
    $pname = isset($row['profile_name']) ? (string) $row['profile_name'] : '';
    $rangesRaw = isset($row['sas_ranges']) ? trim((string) $row['sas_ranges']) : '';
    $ranges = ($rangesRaw !== '') ? json_decode($rangesRaw, true) : null;
    if (!is_array($ranges) || !$ranges) {
        return array(false, 'sas_not_recorded');
    }
    if (!$config || !function_exists('sas_make_connector') || !function_exists('sas_is_ready') || !sas_is_ready($config)) {
        return array(false, 'sas_not_ready');
    }
    $api = sas_make_connector($config);
    if (!$api || !method_exists($api, 'restoreCardRanges')) {
        return array(false, 'sas_not_ready');
    }
    if (method_exists($api, 'setTimeout')) {
        $api->setTimeout(50);
    }
    $homeMid = card_user_sas_manager_id($pdo, $homeId, $homeId, $api);
    $childMid = card_user_sas_manager_id($pdo, $toId, $homeId, $api);
    if ($homeMid <= 0) {
        $rangeOwner = 0;
        foreach ($ranges as $rOwner) {
            if (is_array($rOwner) && !empty($rOwner['owner'])) {
                $rangeOwner = (int) $rOwner['owner'];
                break;
            }
        }
        if ($rangeOwner <= 0) {
            return array(false, 'sas_home_missing');
        }
    }
    if ($childMid <= 0) {
        return array(false, 'sas_manager_missing');
    }
    if (!$api->restoreCardRanges($ranges, $homeMid)) {
        $err = method_exists($api, 'getLastError') ? trim((string) $api->getLastError()) : '';
        if ($err === 'prefix') {
            return array(false, 'sas_prefix_lost');
        }
        return array(false, 'sas_move_failed');
    }
    $tail = method_exists($api, 'getLastError') ? trim((string) $api->getLastError()) : '';
    if ($tail === 'already_home') {
        return array(false, 'already_home');
    }
    $src = card_stock_match($pdo, $toId, $pid, $pname);
    if ($src) {
        $pid = (int) $src['profile_id'];
        $pname = (string) $src['profile_name'];
    }
    $w = (float) $row['wholesale_price'];
    $ap = (float) $row['agent_price'];
    $tenantId = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    try {
        $pdo->beginTransaction();
        if ($src && (int) $src['qty'] >= $qty) {
            if (!card_stock_adjust($pdo, $toId, $pid, $pname, -$qty, $w, $ap)) {
                $pdo->rollBack();
                $api->restoreCardRanges($ranges, $childMid, $childMid);
                return array(false, 'stock_update_failed');
            }
        }
        card_stock_adjust($pdo, $homeId, $pid, $pname, $qty, $w, $ap);
        try {
            $ins = $pdo->prepare(
                'INSERT INTO agent_card_transfers
                 (from_agent_id, to_agent_id, profile_id, profile_name, qty, wholesale_price, agent_price, note, created_by, tenant_id, return_of_id)
                 VALUES (:f, :t, :p, :n, :q, :w, :ap, :note, :by, :tid, :ret)'
            );
            $ins->execute(array(
                ':f' => $toId,
                ':t' => $homeId,
                ':p' => $pid,
                ':n' => $pname,
                ':q' => $qty,
                ':w' => $w,
                ':ap' => $ap,
                ':note' => 'استرجاع',
                ':by' => $createdBy > 0 ? $createdBy : null,
                ':tid' => $tenantId,
                ':ret' => $transferId,
            ));
        } catch (Exception $e) {
            $ins = $pdo->prepare(
                'INSERT INTO agent_card_transfers
                 (from_agent_id, to_agent_id, profile_id, profile_name, qty, wholesale_price, agent_price, note, created_by, return_of_id)
                 VALUES (:f, :t, :p, :n, :q, :w, :ap, :note, :by, :ret)'
            );
            $ins->execute(array(
                ':f' => $toId,
                ':t' => $homeId,
                ':p' => $pid,
                ':n' => $pname,
                ':q' => $qty,
                ':w' => $w,
                ':ap' => $ap,
                ':note' => 'استرجاع',
                ':by' => $createdBy > 0 ? $createdBy : null,
                ':ret' => $transferId,
            ));
        }
        $pdo->commit();
        card_sas_stock_forget();
        return array(true, 'ok', $pname, $qty, $toId);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $api->restoreCardRanges($ranges, $childMid, $childMid);
        return array(false, 'stock_update_failed');
    }
}

function card_transfer_recover_prefix($pdo, $transferId, $homeId, $config = null)
{
    ensure_card_accounting_tables($pdo);
    $transferId = (int) $transferId;
    $homeId = (int) $homeId;
    if ($transferId <= 0 || $homeId <= 0) {
        return array(false, 'not_returnable');
    }
    $st = $pdo->prepare('SELECT * FROM agent_card_transfers WHERE id = :id LIMIT 1');
    $st->execute(array(':id' => $transferId));
    $row = $st->fetch();
    if (!$row || !empty($row['return_of_id'])) {
        return array(false, 'not_returnable');
    }
    $chk = $pdo->prepare('SELECT id FROM agent_card_transfers WHERE return_of_id = :id LIMIT 1');
    $chk->execute(array(':id' => $transferId));
    if (!$chk->fetch()) {
        return array(false, 'not_returnable');
    }
    $toId = (int) $row['to_agent_id'];
    $fromId = isset($row['from_agent_id']) ? (int) $row['from_agent_id'] : 0;
    if ($toId <= 0 || $toId === $homeId || ($fromId > 0 && $fromId !== $homeId)) {
        return array(false, 'not_returnable');
    }
    if (!card_transfer_party_allowed($pdo, $toId) || !card_transfer_party_allowed($pdo, $homeId)) {
        return array(false, 'not_returnable');
    }
    $rangesRaw = isset($row['sas_ranges']) ? trim((string) $row['sas_ranges']) : '';
    $ranges = ($rangesRaw !== '') ? json_decode($rangesRaw, true) : null;
    if (!is_array($ranges) || !$ranges) {
        return array(false, 'sas_not_recorded');
    }
    if (!$config || !function_exists('sas_make_connector') || !function_exists('sas_is_ready') || !sas_is_ready($config)) {
        return array(false, 'sas_not_ready');
    }
    $api = sas_make_connector($config);
    if (!$api || !method_exists($api, 'restoreCardRanges')) {
        return array(false, 'sas_not_ready');
    }
    if (method_exists($api, 'setTimeout')) {
        $api->setTimeout(50);
    }
    $homeMid = card_user_sas_manager_id($pdo, $homeId, $homeId, $api);
    if ($homeMid <= 0) {
        return array(false, 'sas_home_missing');
    }
    if (!$api->restoreCardRanges($ranges, $homeMid)) {
        $err = method_exists($api, 'getLastError') ? trim((string) $api->getLastError()) : '';
        if ($err === 'prefix') {
            return array(false, 'sas_prefix_lost');
        }
        return array(false, 'sas_move_failed');
    }
    card_sas_stock_forget();
    $tail = method_exists($api, 'getLastError') ? trim((string) $api->getLastError()) : '';
    if ($tail === 'already_home') {
        return array(false, 'already_home');
    }
    return array(true, 'ok');
}

function card_transfer_history_clear($pdo, $tenantId, $createdBy = null)
{
    ensure_card_accounting_tables($pdo);
    $tenantId = (int) $tenantId;
    if ($tenantId <= 0) {
        return 0;
    }
    $ids = array();
    try {
        $stU = $pdo->prepare('SELECT id FROM admin_users WHERE tenant_id = :t');
        $stU->execute(array(':t' => $tenantId));
        foreach ($stU->fetchAll() as $u) {
            $uid = (int) $u['id'];
            if ($uid > 0) {
                $ids[$uid] = $uid;
            }
        }
    } catch (Exception $e) {
    }
    $in = $ids ? implode(',', $ids) : '0';
    $sql = 'DELETE FROM agent_card_transfers WHERE (tenant_id = :tid OR from_agent_id IN (' . $in . ') OR to_agent_id IN (' . $in . '))';
    $params = array(':tid' => $tenantId);
    if ($createdBy !== null && (int) $createdBy > 0) {
        $sql .= ' AND created_by = :by';
        $params[':by'] = (int) $createdBy;
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return (int) $st->rowCount();
}

function card_transfer_begin($pdo, $fromAgentId, $toAgentId, $profileId, $profileName, $qty, $wholesalePrice, $agentPrice, $note, $createdBy, $returnOfId = 0)
{
    ensure_card_accounting_tables($pdo);
    $fromAgentId = (int) $fromAgentId;
    $toAgentId = (int) $toAgentId;
    $qty = (int) $qty;
    list($profileId, $profileName) = card_stock_row_key($profileId, $profileName);
    $note = trim((string) $note);
    $createdBy = (int) $createdBy;
    $returnOfId = (int) $returnOfId;
    if ($toAgentId <= 0 || $qty <= 0) {
        return 0;
    }
    $tenantId = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    try {
        $ins = $pdo->prepare(
            'INSERT INTO agent_card_transfers
             (from_agent_id, to_agent_id, profile_id, profile_name, qty, wholesale_price, agent_price, note, created_by, tenant_id, return_of_id, xfer_state)
             VALUES (:f, :t, :p, :n, :q, :w, :ap, :note, :by, :tid, :ret, :st)'
        );
        $ins->execute(array(
            ':f' => $fromAgentId > 0 ? $fromAgentId : null,
            ':t' => $toAgentId,
            ':p' => $profileId,
            ':n' => $profileName,
            ':q' => $qty,
            ':w' => (float) $wholesalePrice,
            ':ap' => (float) $agentPrice,
            ':note' => $note !== '' ? $note : null,
            ':by' => $createdBy > 0 ? $createdBy : null,
            ':tid' => $tenantId,
            ':ret' => $returnOfId > 0 ? $returnOfId : null,
            ':st' => 'pending',
        ));
        return (int) $pdo->lastInsertId();
    } catch (Exception $e) {
        return 0;
    }
}

function card_transfer_fail($pdo, $id, $reason)
{
    $id = (int) $id;
    if ($id <= 0) {
        return;
    }
    $reason = trim((string) $reason);
    if (function_exists('mb_substr')) {
        $reason = mb_substr($reason, 0, 180, 'UTF-8');
    } elseif (strlen($reason) > 180) {
        $reason = substr($reason, 0, 180);
    }
    try {
        $st = $pdo->prepare('SELECT note FROM agent_card_transfers WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $id));
        $cur = trim((string) $st->fetchColumn());
        if ($cur === 'استرجاع') {
            $cur = '';
        }
        $note = $reason;
        if ($cur !== '' && $reason !== '' && $cur !== $reason) {
            $note = $cur . ' — ' . $reason;
        } elseif ($reason === '') {
            $note = $cur;
        }
        $up = $pdo->prepare('UPDATE agent_card_transfers SET xfer_state = :st, note = :n WHERE id = :id AND xfer_state = :p');
        $up->execute(array(
            ':st' => 'failed',
            ':n' => $note !== '' ? $note : null,
            ':id' => $id,
            ':p' => 'pending',
        ));
    } catch (Exception $e) {
    }
}

function card_transfer_finish($pdo, $id, $sasRanges = null)
{
    ensure_card_accounting_tables($pdo);
    $id = (int) $id;
    if ($id <= 0) {
        return array(false, 'not_returnable');
    }
    $st = $pdo->prepare('SELECT * FROM agent_card_transfers WHERE id = :id LIMIT 1');
    $st->execute(array(':id' => $id));
    $row = $st->fetch();
    if (!$row || (isset($row['xfer_state']) && (string) $row['xfer_state'] !== 'pending') || !empty($row['return_of_id'])) {
        return array(false, 'not_returnable');
    }
    $fromAgentId = isset($row['from_agent_id']) ? (int) $row['from_agent_id'] : 0;
    $toAgentId = (int) $row['to_agent_id'];
    $qty = (int) $row['qty'];
    $profileId = (int) $row['profile_id'];
    $profileName = (string) $row['profile_name'];
    $wholesalePrice = (float) $row['wholesale_price'];
    $agentPrice = (float) $row['agent_price'];
    $rangesJson = '';
    if (is_array($sasRanges)) {
        $rangesJson = json_encode(array_values($sasRanges));
    }
    $sasBacked = ($rangesJson !== '' && $rangesJson !== '[]' && $rangesJson !== 'null');
    try {
        $pdo->beginTransaction();
        if ($fromAgentId > 0) {
            $srcNow = card_stock_match($pdo, $fromAgentId, $profileId, $profileName);
            if ($srcNow && (int) $srcNow['qty'] >= $qty) {
                $profileId = (int) $srcNow['profile_id'];
                $profileName = (string) $srcNow['profile_name'];
                $ok = card_stock_adjust($pdo, $fromAgentId, $profileId, $profileName, -$qty, $wholesalePrice, $agentPrice);
                if (!$ok && !$sasBacked) {
                    $pdo->rollBack();
                    return array(false, 'insufficient_stock');
                }
            } elseif (!$sasBacked) {
                $pdo->rollBack();
                return array(false, 'insufficient_stock');
            }
        }
        $okTo = card_stock_adjust($pdo, $toAgentId, $profileId, $profileName, $qty, $wholesalePrice, $agentPrice);
        if (!$okTo) {
            $pdo->rollBack();
            return array(false, 'stock_update_failed');
        }
        $up = $pdo->prepare(
            'UPDATE agent_card_transfers
             SET xfer_state = :st, sas_ranges = :sas, profile_id = :p, profile_name = :n
             WHERE id = :id AND xfer_state = :pend'
        );
        $up->execute(array(
            ':st' => 'done',
            ':sas' => $sasBacked ? $rangesJson : null,
            ':p' => $profileId,
            ':n' => $profileName,
            ':id' => $id,
            ':pend' => 'pending',
        ));
        $pdo->commit();
        if (function_exists('card_sas_stock_forget')) {
            card_sas_stock_forget();
        }
        return array(true, 'ok');
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return array(false, 'stock_update_failed');
    }
}

function card_transfer_begin_return($pdo, $transferId, $homeId, $createdBy)
{
    ensure_card_accounting_tables($pdo);
    $transferId = (int) $transferId;
    $homeId = (int) $homeId;
    $createdBy = (int) $createdBy;
    if ($transferId <= 0 || $homeId <= 0) {
        return array(false, 'not_returnable', 0);
    }
    $st = $pdo->prepare('SELECT * FROM agent_card_transfers WHERE id = :id LIMIT 1');
    $st->execute(array(':id' => $transferId));
    $row = $st->fetch();
    if (!$row || !empty($row['return_of_id'])) {
        return array(false, 'not_returnable', 0);
    }
    if (isset($row['xfer_state']) && (string) $row['xfer_state'] === 'pending') {
        return array(false, 'not_returnable', 0);
    }
    $chk = $pdo->prepare(
        'SELECT id, xfer_state FROM agent_card_transfers WHERE return_of_id = :id'
    );
    $chk->execute(array(':id' => $transferId));
    foreach ($chk->fetchAll() as $old) {
        $stOld = isset($old['xfer_state']) ? (string) $old['xfer_state'] : 'done';
        if ($stOld === '' || $stOld === 'done' || $stOld === 'pending') {
            return array(false, 'already_returned', 0);
        }
    }
    $toId = (int) $row['to_agent_id'];
    $fromId = isset($row['from_agent_id']) ? (int) $row['from_agent_id'] : 0;
    if ($toId <= 0 || $toId === $homeId || ($fromId > 0 && $fromId !== $homeId)) {
        return array(false, 'not_returnable', 0);
    }
    if (!card_transfer_party_allowed($pdo, $toId) || !card_transfer_party_allowed($pdo, $homeId)) {
        return array(false, 'not_returnable', 0);
    }
    $rangesRaw = isset($row['sas_ranges']) ? trim((string) $row['sas_ranges']) : '';
    $ranges = ($rangesRaw !== '') ? json_decode($rangesRaw, true) : null;
    if (!is_array($ranges) || !$ranges) {
        return array(false, 'sas_not_recorded', 0);
    }
    $newId = card_transfer_begin(
        $pdo,
        $toId,
        $homeId,
        isset($row['profile_id']) ? (int) $row['profile_id'] : 0,
        isset($row['profile_name']) ? (string) $row['profile_name'] : '',
        (int) $row['qty'],
        (float) $row['wholesale_price'],
        (float) $row['agent_price'],
        'استرجاع',
        $createdBy,
        $transferId
    );
    if ($newId <= 0) {
        return array(false, 'stock_update_failed', 0);
    }
    return array(true, 'ok', $newId);
}

function card_transfer_finish_return($pdo, $pendingId, $homeId, $config = null)
{
    ensure_card_accounting_tables($pdo);
    $pendingId = (int) $pendingId;
    $homeId = (int) $homeId;
    if ($pendingId <= 0 || $homeId <= 0) {
        return array(false, 'not_returnable');
    }
    $stP = $pdo->prepare('SELECT * FROM agent_card_transfers WHERE id = :id LIMIT 1');
    $stP->execute(array(':id' => $pendingId));
    $pending = $stP->fetch();
    if (!$pending || (string) $pending['xfer_state'] !== 'pending' || empty($pending['return_of_id'])) {
        return array(false, 'not_returnable');
    }
    $transferId = (int) $pending['return_of_id'];
    $st = $pdo->prepare('SELECT * FROM agent_card_transfers WHERE id = :id LIMIT 1');
    $st->execute(array(':id' => $transferId));
    $row = $st->fetch();
    if (!$row) {
        card_transfer_fail($pdo, $pendingId, 'ما رجع');
        return array(false, 'not_returnable');
    }
    $toId = (int) $row['to_agent_id'];
    $qty = (int) $row['qty'];
    $pid = isset($row['profile_id']) ? (int) $row['profile_id'] : 0;
    $pname = isset($row['profile_name']) ? (string) $row['profile_name'] : '';
    $rangesRaw = isset($row['sas_ranges']) ? trim((string) $row['sas_ranges']) : '';
    $ranges = ($rangesRaw !== '') ? json_decode($rangesRaw, true) : null;
    if (!is_array($ranges) || !$ranges) {
        card_transfer_fail($pdo, $pendingId, 'ما انسجل النقل');
        return array(false, 'sas_not_recorded');
    }
    if (!$config || !function_exists('sas_make_connector') || !function_exists('sas_is_ready') || !sas_is_ready($config)) {
        card_transfer_fail($pdo, $pendingId, 'الساس مو جاهز');
        return array(false, 'sas_not_ready');
    }
    $api = sas_make_connector($config);
    if (!$api || !method_exists($api, 'restoreCardRanges')) {
        card_transfer_fail($pdo, $pendingId, 'الساس مو جاهز');
        return array(false, 'sas_not_ready');
    }
    if (method_exists($api, 'setTimeout')) {
        $api->setTimeout(50);
    }
    $homeMid = card_user_sas_manager_id($pdo, $homeId, $homeId, $api);
    $childMid = card_user_sas_manager_id($pdo, $toId, $homeId, $api);
    if ($homeMid <= 0) {
        $rangeOwner = 0;
        foreach ($ranges as $rOwner) {
            if (is_array($rOwner) && !empty($rOwner['owner'])) {
                $rangeOwner = (int) $rOwner['owner'];
                break;
            }
        }
        if ($rangeOwner <= 0) {
            card_transfer_fail($pdo, $pendingId, 'ما لقى وكالتك بالساس');
            return array(false, 'sas_home_missing');
        }
    }
    if ($childMid <= 0) {
        card_transfer_fail($pdo, $pendingId, 'ما لقى الوكيل بالساس');
        return array(false, 'sas_manager_missing');
    }
    if (!$api->restoreCardRanges($ranges, $homeMid)) {
        $err = method_exists($api, 'getLastError') ? trim((string) $api->getLastError()) : '';
        if ($err === 'prefix') {
            card_transfer_fail($pdo, $pendingId, 'السلسلة ما بقت تبدأ بأول كارت');
            return array(false, 'sas_prefix_lost');
        }
        card_transfer_fail($pdo, $pendingId, 'الساس ما رجّع الكروت');
        return array(false, 'sas_move_failed');
    }
    $tail = method_exists($api, 'getLastError') ? trim((string) $api->getLastError()) : '';
    if ($tail === 'already_home') {
        card_transfer_fail($pdo, $pendingId, 'الكروت أصلاً عند وكالتك');
        return array(false, 'already_home');
    }
    $src = card_stock_match($pdo, $toId, $pid, $pname);
    if ($src) {
        $pid = (int) $src['profile_id'];
        $pname = (string) $src['profile_name'];
    }
    $w = (float) $row['wholesale_price'];
    $ap = (float) $row['agent_price'];
    try {
        $pdo->beginTransaction();
        if ($src && (int) $src['qty'] >= $qty) {
            if (!card_stock_adjust($pdo, $toId, $pid, $pname, -$qty, $w, $ap)) {
                $pdo->rollBack();
                $api->restoreCardRanges($ranges, $childMid, $childMid);
                card_transfer_fail($pdo, $pendingId, 'ما تحدث المخزون');
                return array(false, 'stock_update_failed');
            }
        }
        card_stock_adjust($pdo, $homeId, $pid, $pname, $qty, $w, $ap);
        $up = $pdo->prepare(
            'UPDATE agent_card_transfers
             SET xfer_state = :st, profile_id = :p, profile_name = :n, note = :note
             WHERE id = :id AND xfer_state = :pend'
        );
        $up->execute(array(
            ':st' => 'done',
            ':p' => $pid,
            ':n' => $pname,
            ':note' => 'استرجاع',
            ':id' => $pendingId,
            ':pend' => 'pending',
        ));
        $pdo->commit();
        if (function_exists('card_sas_stock_forget')) {
            card_sas_stock_forget();
        }
        return array(true, 'ok', $pname, $qty, $toId);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $api->restoreCardRanges($ranges, $childMid, $childMid);
        card_transfer_fail($pdo, $pendingId, 'ما تحدث المخزون');
        return array(false, 'stock_update_failed');
    }
}

function card_transfer_where($agentUserId, $createdBy, &$params, $box = '', $partyId = 0, $actorId = 0)
{
    $where = array();
    $params = array();
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
    if ($tid > 0) {
        $where[] = '(t.tenant_id = :tid OR t.from_agent_id IN (SELECT id FROM admin_users WHERE tenant_id = :tidf) OR t.to_agent_id IN (SELECT id FROM admin_users WHERE tenant_id = :tidt))';
        $params[':tid'] = $tid;
        $params[':tidf'] = $tid;
        $params[':tidt'] = $tid;
    }
    if ($agentUserId !== null && (int) $agentUserId > 0) {
        $where[] = '(t.to_agent_id = :a OR t.from_agent_id = :a2)';
        $params[':a'] = (int) $agentUserId;
        $params[':a2'] = (int) $agentUserId;
    }
    if ($createdBy !== null && (int) $createdBy > 0) {
        $where[] = 't.created_by = :by';
        $params[':by'] = (int) $createdBy;
    }
    $partyId = (int) $partyId;
    $actorId = (int) $actorId;
    if ($partyId > 0 && $box === 'out') {
        $where[] = 't.from_agent_id = :boxfrom';
        $where[] = 't.to_agent_id <> :boxnot';
        $params[':boxfrom'] = $partyId;
        $params[':boxnot'] = $partyId;
        $senders = array();
        if ($partyId > 0) {
            $senders[$partyId] = $partyId;
        }
        if ($actorId > 0) {
            $senders[$actorId] = $actorId;
        }
        $or = array();
        $n = 0;
        foreach ($senders as $sid) {
            $key = ':boxby' . $n;
            $or[] = 't.created_by = ' . $key;
            $params[$key] = (int) $sid;
            $n++;
        }
        if ($or) {
            $where[] = '(' . implode(' OR ', $or) . ')';
        }
    } elseif ($partyId > 0 && $box === 'in') {
        $where[] = 't.to_agent_id = :boxto';
        $where[] = '(t.from_agent_id IS NULL OR t.from_agent_id <> :boxfromin)';
        $params[':boxto'] = $partyId;
        $params[':boxfromin'] = $partyId;
    }
    return $where;
}

function card_incoming_line($row, $en = false)
{
    $qty = is_array($row) && isset($row['qty']) ? (int) $row['qty'] : 0;
    $pack = is_array($row) && isset($row['profile_name']) ? trim((string) $row['profile_name']) : '';
    $from = '';
    if (is_array($row)) {
        if (!empty($row['from_name'])) {
            $from = trim((string) $row['from_name']);
        } elseif (!empty($row['from_username'])) {
            $from = trim((string) $row['from_username']);
        }
    }
    if ($from === '') {
        $from = $en ? 'the office' : 'المكتب';
    }
    if ($en) {
        return 'You received ' . $qty . ' cards (' . $pack . ') from ' . $from;
    }
    return 'وصلك ' . $qty . ' كارت (' . $pack . ') من ' . $from;
}

function card_incoming_unseen($pdo, $userId, $limit = 5)
{
    $empty = array('count' => 0, 'rows' => array());
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return $empty;
    }
    ensure_card_accounting_tables($pdo);
    $limit = max(1, min(20, (int) $limit));
    try {
        $stc = $pdo->prepare(
            'SELECT COUNT(*) FROM agent_card_transfers
             WHERE to_agent_id = :u AND from_agent_id <> :u2
               AND (xfer_state IS NULL OR xfer_state = \'\' OR xfer_state = \'done\')
               AND in_seen_at IS NULL
               AND (return_of_id IS NULL OR return_of_id = 0)'
        );
        $stc->execute(array(':u' => $userId, ':u2' => $userId));
        $count = (int) $stc->fetchColumn();
        if ($count < 1) {
            return $empty;
        }
        $st = $pdo->prepare(
            'SELECT t.id, t.qty, t.profile_name, t.created_at,
                    COALESCE(NULLIF(fa.display_name, \'\'), fa.username, \'\') AS from_name
             FROM agent_card_transfers t
             LEFT JOIN admin_users fa ON fa.id = t.from_agent_id
             WHERE t.to_agent_id = :u AND t.from_agent_id <> :u2
               AND (t.xfer_state IS NULL OR t.xfer_state = \'\' OR t.xfer_state = \'done\')
               AND t.in_seen_at IS NULL
               AND (t.return_of_id IS NULL OR t.return_of_id = 0)
             ORDER BY t.id DESC
             LIMIT ' . $limit
        );
        $st->execute(array(':u' => $userId, ':u2' => $userId));
        $rows = $st->fetchAll();
        return array('count' => $count, 'rows' => is_array($rows) ? $rows : array());
    } catch (Exception $e) {
        return $empty;
    }
}

function card_incoming_mark_seen($pdo, $userId)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return;
    }
    ensure_card_accounting_tables($pdo);
    try {
        $st = $pdo->prepare(
            'UPDATE agent_card_transfers SET in_seen_at = NOW()
             WHERE to_agent_id = :u AND in_seen_at IS NULL'
        );
        $st->execute(array(':u' => $userId));
    } catch (Exception $e) {
    }
}

function count_card_transfers($pdo, $agentUserId = null, $createdBy = null, $box = '', $partyId = 0, $actorId = 0)
{
    ensure_card_accounting_tables($pdo);
    $params = array();
    $where = card_transfer_where($agentUserId, $createdBy, $params, $box, $partyId, $actorId);
    $sql = 'SELECT COUNT(*) FROM agent_card_transfers t';
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return (int) $st->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

function card_transfer_return_flags($pdo, $ids)
{
    $done = array();
    $pending = array();
    $clean = array();
    if (!is_array($ids)) {
        return array($done, $pending);
    }
    foreach ($ids as $id) {
        $id = (int) $id;
        if ($id > 0) {
            $clean[$id] = $id;
        }
    }
    if (!$clean) {
        return array($done, $pending);
    }
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
    $sql = 'SELECT return_of_id, xfer_state FROM agent_card_transfers WHERE return_of_id IN (' . implode(',', $clean) . ')';
    if ($tid > 0) {
        $sql .= ' AND tenant_id = ' . $tid;
    }
    try {
        foreach ($pdo->query($sql)->fetchAll() as $r) {
            $oid = isset($r['return_of_id']) ? (int) $r['return_of_id'] : 0;
            if ($oid <= 0) {
                continue;
            }
            $st = isset($r['xfer_state']) ? (string) $r['xfer_state'] : 'done';
            if ($st === 'pending') {
                $pending[$oid] = true;
            } elseif ($st === '' || $st === 'done') {
                $done[$oid] = true;
            }
        }
    } catch (Exception $e) {
    }
    return array($done, $pending);
}

function list_card_transfers_by_ids($pdo, $ids, $createdBy = null)
{
    ensure_card_accounting_tables($pdo);
    $clean = array();
    if (!is_array($ids)) {
        return array();
    }
    foreach ($ids as $id) {
        $id = (int) $id;
        if ($id > 0) {
            $clean[$id] = $id;
        }
        if (count($clean) >= 120) {
            break;
        }
    }
    if (!$clean) {
        return array();
    }
    $params = array();
    $where = card_transfer_where(null, $createdBy, $params);
    $where[] = 't.id IN (' . implode(',', $clean) . ')';
    $sql = 'SELECT t.*,
                   fa.display_name AS from_name, fa.username AS from_username,
                   ta.display_name AS to_name, ta.username AS to_username,
                   cb.display_name AS created_by_name
            FROM agent_card_transfers t
            LEFT JOIN admin_users fa ON fa.id = t.from_agent_id
            JOIN admin_users ta ON ta.id = t.to_agent_id
            LEFT JOIN admin_users cb ON cb.id = t.created_by
            WHERE ' . implode(' AND ', $where);
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    } catch (Exception $e) {
        return array();
    }
}

function list_recent_card_transfers($pdo, $limit = 30, $agentUserId = null, $createdBy = null, $offset = 0, $box = '', $partyId = 0, $actorId = 0)
{
    ensure_card_accounting_tables($pdo);
    $limit = max(1, min(200, (int) $limit));
    $offset = max(0, (int) $offset);
    $sql = 'SELECT t.*,
                   fa.display_name AS from_name, fa.username AS from_username,
                   ta.display_name AS to_name, ta.username AS to_username,
                   cb.display_name AS created_by_name
            FROM agent_card_transfers t
            LEFT JOIN admin_users fa ON fa.id = t.from_agent_id
            JOIN admin_users ta ON ta.id = t.to_agent_id
            LEFT JOIN admin_users cb ON cb.id = t.created_by';
    $params = array();
    $where = card_transfer_where($agentUserId, $createdBy, $params, $box, $partyId, $actorId);
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY t.created_at DESC, t.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;
    try {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
    } catch (Exception $e) {
        return array();
    }
}

function list_recent_card_payments($pdo, $agentUserId, $limit = 20)
{
    ensure_card_accounting_tables($pdo);
    $agentUserId = (int) $agentUserId;
    $limit = max(1, min(100, (int) $limit));
    if ($agentUserId <= 0) {
        return array();
    }
    $st = $pdo->prepare(
        'SELECT p.*, cb.display_name AS created_by_name
         FROM agent_card_payments p
         LEFT JOIN admin_users cb ON cb.id = p.created_by
         WHERE p.agent_user_id = :a
         ORDER BY p.created_at DESC, p.id DESC
         LIMIT ' . $limit
    );
    $st->execute(array(':a' => $agentUserId));
    return $st->fetchAll();
}

/**
 * @return array(bool ok, string message, int payment_id)
 */
function record_card_payment($pdo, $agentUserId, $amount, $note, $createdBy)
{
    ensure_card_accounting_tables($pdo);
    $agentUserId = (int) $agentUserId;
    $amount = (float) $amount;
    $note = trim((string) $note);
    $createdBy = (int) $createdBy;

    if ($agentUserId <= 0) {
        return array(false, 'agent_required', 0);
    }
    if ($amount <= 0) {
        return array(false, 'amount_invalid', 0);
    }
    $remaining = card_agent_remaining_balance($pdo, $agentUserId);
    if ($remaining <= 0) {
        return array(false, 'no_balance', 0);
    }
    if ($amount > $remaining + 0.009) {
        $amount = round($remaining, 2);
    }

    $tenantId = 1;
    try {
        $stT = $pdo->prepare('SELECT tenant_id FROM admin_users WHERE id = :id LIMIT 1');
        $stT->execute(array(':id' => $agentUserId));
        $tenantId = max(1, (int) $stT->fetchColumn());
    } catch (Exception $e) {
        $tenantId = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    }

    try {
        $pdo->prepare(
            'INSERT INTO agent_card_payments (agent_user_id, amount, note, created_by, tenant_id)
             VALUES (:a, :m, :n, :by, :tid)'
        )->execute(array(
            ':a' => $agentUserId,
            ':m' => $amount,
            ':n' => $note !== '' ? $note : null,
            ':by' => $createdBy > 0 ? $createdBy : null,
            ':tid' => $tenantId,
        ));
        return array(true, 'ok', (int) $pdo->lastInsertId());
    } catch (Exception $e) {
        // بدون عمود tenant_id
    try {
        $pdo->prepare(
            'INSERT INTO agent_card_payments (agent_user_id, amount, note, created_by)
             VALUES (:a, :m, :n, :by)'
        )->execute(array(
            ':a' => $agentUserId,
            ':m' => $amount,
            ':n' => $note !== '' ? $note : null,
            ':by' => $createdBy > 0 ? $createdBy : null,
        ));
        return array(true, 'ok', (int) $pdo->lastInsertId());
        } catch (Exception $e2) {
            return array(false, $e2->getMessage(), 0);
        }
    }
}

function card_accounting_dashboard($pdo, $agentUserId)
{
    $stock = card_agent_stock_summary($pdo, $agentUserId);
    $incoming = card_agent_transfers_incoming($pdo, $agentUserId);
    $paid = card_agent_payments_total($pdo, $agentUserId);
    $remaining = (float) $incoming['sale_total'] - $paid;
    return array(
        'stock' => $stock,
        'transfers' => $incoming,
        'payments_total' => $paid,
        'profit_total' => card_outgoing_profit_total($pdo, $agentUserId),
        'remaining' => $remaining,
    );
}

function list_accountant_users($pdo, $activeOnly = true)
{
    try {
        ensure_admin_users_table($pdo);
        $tenantSql = '';
        if (function_exists('current_tenant_id')) {
            $tenantSql = ' AND tenant_id = ' . (int) current_tenant_id();
        }
        $sql = 'SELECT id, username, display_name, role, is_active, linked_agent_id, created_at, tenant_id, can_activate, can_transfer_cards, can_price_cards
                FROM admin_users WHERE role = "accountant"' . $tenantSql;
        if ($activeOnly) {
            $sql .= ' AND is_active = 1';
        }
        $sql .= ' ORDER BY display_name ASC, id ASC';
        return $pdo->query($sql)->fetchAll();
    } catch (Exception $e) {
        return array();
    }
}

function card_transfer_error_message($code, $lang = 'ar')
{
    $isEn = ($lang === 'en');
    $map = array(
        'to_agent_required' => $isEn ? 'Select destination agent' : 'اختر الوكيل المستلم',
        'qty_invalid' => $isEn ? 'Quantity must be greater than zero' : 'الكمية لازم أكبر من صفر',
        'price_required' => $isEn ? 'Set card/package prices for this agent first' : 'لازم تسعر الباقات/الكروت لهذا الوكيل أولاً',
        'same_agent' => $isEn ? 'Source and destination must differ' : 'المصدر والوجهة لازم يختلفون',
        'insufficient_stock' => $isEn ? 'Insufficient stock at source agent' : 'المخزون غير كافٍ عند الوكيل المصدر',
        'stock_update_failed' => $isEn ? 'Could not update stock' : 'تعذر تحديث المخزون',
        'already_returned' => $isEn ? 'These cards were already returned' : 'هذي الكروت مسترجعة من قبل',
        'not_returnable' => $isEn ? 'This line cannot be returned' : 'ما ينرجع هذا السطر',
        'sas_not_recorded' => $isEn ? 'This transfer never moved cards in SAS' : 'هذا التحويل ما اننقل بالساس، ما ينرجع',
        'sas_not_ready' => $isEn ? 'SAS is not ready' : 'الساس غير جاهز',
        'sas_home_missing' => $isEn ? 'Could not read this agency SAS account' : 'تعذر معرفة حساب الساس لهذه الوكالة',
        'sas_manager_missing' => $isEn ? 'This agent is not linked to a SAS manager' : 'الوكيل غير مربوط بمدير ساس',
        'sas_move_failed' => $isEn ? 'SAS did not move the cards' : 'الساس ما نقل الكروت',
        'sas_prefix_lost' => $isEn
            ? 'Return stopped. The first card of that series changed, so the remaining card was left untouched. Check the agent series in SAS'
            : 'الاسترجاع توقف. أول كارت بالسلسلة تبدل، فتركنا الكرت الباقي بمكانه. شوف سلسلة الوكيل بالساس',
        'already_home' => $isEn
            ? 'No missing cards were found on the agent. The remaining card was left as it is'
            : 'ما لقينا كروت ناقصة عند الوكيل. الكرت الباقي ما انلمس',
        'sas_same_owner' => $isEn ? 'Source and destination are the same SAS account' : 'المصدر والوجهة نفس حساب الساس',
        'agent_required' => $isEn ? 'Agent required' : 'الوكيل مطلوب',
        'amount_invalid' => $isEn ? 'Amount must be greater than zero' : 'المبلغ لازم أكبر من صفر',
        'no_balance' => $isEn ? 'No remaining balance' : 'ماكو رصيد متبقٍ',
    );
    if (isset($map[$code])) {
        return $map[$code];
    }
    return $code;
}

function ensure_agent_card_prices_table($pdo)
{
    if (function_exists('app_schema_fresh') && app_schema_fresh('agent_prices_v3')) {
        return;
    }
    if (function_exists('ensure_tenants_schema')) {
        try {
            ensure_tenants_schema($pdo);
        } catch (Exception $e) {
        }
    }
    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS agent_card_prices (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT UNSIGNED NOT NULL DEFAULT 1,
                agent_user_id INT UNSIGNED NOT NULL,
                profile_id INT UNSIGNED NOT NULL DEFAULT 0,
                profile_name VARCHAR(120) NOT NULL DEFAULT "",
                wholesale_price DECIMAL(12,2) NOT NULL DEFAULT 0,
                agent_price DECIMAL(12,2) NOT NULL DEFAULT 0,
                updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_agent_price (agent_user_id, profile_id, profile_name(60)),
                KEY idx_price_tenant (tenant_id),
                KEY idx_price_agent (agent_user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        if (function_exists('tenants_ensure_column')) {
            tenants_ensure_column($pdo, 'agent_card_prices', 'retail_price', 'DECIMAL(12,2) NOT NULL DEFAULT 0');
            tenants_ensure_column($pdo, 'agent_card_prices', 'subagent_price', 'DECIMAL(12,2) NOT NULL DEFAULT 0');
            tenants_ensure_column($pdo, 'agent_card_prices', 'price_by_agent', 'TINYINT(1) NOT NULL DEFAULT 0');
            tenants_ensure_column($pdo, 'admin_users', 'agent_price_self', 'TINYINT(1) NOT NULL DEFAULT 1');
        }
        try {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS agent_company_price_self (
                    agent_user_id INT UNSIGNED NOT NULL,
                    company_id INT UNSIGNED NOT NULL,
                    price_self TINYINT(1) NOT NULL DEFAULT 1,
                    PRIMARY KEY (agent_user_id, company_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
        } catch (Exception $eCoSelf) {
        }
        if (function_exists('app_schema_touch')) {
            app_schema_touch('agent_prices_v3');
        }
    } catch (Exception $e) {
    }
}

function agent_card_price_get($pdo, $agentUserId, $profileId, $profileName)
{
    ensure_agent_card_prices_table($pdo);
    $agentUserId = (int) $agentUserId;
    list($profileId, $profileName) = card_stock_row_key($profileId, $profileName);
    if ($agentUserId <= 0) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT * FROM agent_card_prices
         WHERE agent_user_id = :a AND profile_id = :p AND profile_name = :n LIMIT 1'
    );
    $st->execute(array(':a' => $agentUserId, ':p' => $profileId, ':n' => $profileName));
    $row = $st->fetch();
    return $row ? $row : null;
}

function agent_card_prices_list($pdo, $agentUserId)
{
    ensure_agent_card_prices_table($pdo);
    $agentUserId = (int) $agentUserId;
    if ($agentUserId <= 0) {
        return array();
    }
    $st = $pdo->prepare(
        'SELECT * FROM agent_card_prices WHERE agent_user_id = :a ORDER BY profile_name ASC, profile_id ASC'
    );
    $st->execute(array(':a' => $agentUserId));
    return $st->fetchAll();
}

/**
 * سعر الحساب المحفوظ له من الصفحة اللي فوقه.
 * cost = سعر الوكيل (اللي يدفعه هذا الحساب). retail = سعر المشترك إن وُجد.
 * ما يرجع سعر الوكالة الرئيسية من جدول الباقات.
 */
function account_package_rates($pdo, $userId, $serviceName, $sasProfileId = 0)
{
    static $cache = array();
    $userId = (int) $userId;
    $out = array('found' => false, 'cost' => 0.0, 'retail' => 0.0, 'subagent' => 0.0);
    if ($userId <= 0 || !$pdo) {
        return $out;
    }
    if (!isset($cache[$userId])) {
        $cache[$userId] = agent_card_prices_list($pdo, $userId);
    }
    $want = strtolower(trim((string) $serviceName));
    $wantSoft = function_exists('card_price_soft_key') ? card_price_soft_key($serviceName) : '';
    $sasProfileId = (int) $sasProfileId;
    foreach ($cache[$userId] as $row) {
        $rowName = isset($row['profile_name']) ? (string) $row['profile_name'] : '';
        $hit = ($want !== '' && strtolower(trim($rowName)) === $want);
        if (!$hit && $sasProfileId > 0 && isset($row['profile_id']) && (int) $row['profile_id'] === $sasProfileId) {
            $hit = true;
        }
        if (!$hit && $wantSoft !== '' && function_exists('card_price_soft_key') && card_price_soft_key($rowName) === $wantSoft) {
            $hit = true;
        }
        if (!$hit) {
            continue;
        }
        $cost = isset($row['agent_price']) ? (float) $row['agent_price'] : 0;
        $subagent = isset($row['subagent_price']) ? (float) $row['subagent_price'] : 0;
        if ($cost <= 0 && $subagent <= 0) {
            continue;
        }
        $retail = isset($row['retail_price']) ? (float) $row['retail_price'] : 0;
        $out['found'] = true;
        $out['cost'] = $cost;
        $out['subagent'] = $subagent;
        $out['retail'] = $retail > 0 ? $retail : ($cost > 0 ? $cost : $subagent);
        return $out;
    }
    return $out;
}

function account_user_is_open($pdo, $userId)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return false;
    }
    try {
        $st = $pdo->prepare('SELECT reports_to_user_id, tenant_id FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $userId));
        $row = $st->fetch();
    } catch (Exception $e) {
        return false;
    }
    if (!$row) {
        return false;
    }
    $tid = isset($row['tenant_id']) ? (int) $row['tenant_id'] : 1;
    $parent = isset($row['reports_to_user_id']) ? (int) $row['reports_to_user_id'] : 0;
    if ($parent <= 0 && function_exists('account_user_boss_id')) {
        $parent = (int) account_user_boss_id($pdo, $userId);
    }
    return ($tid > 1 && $parent <= 0);
}

function account_user_price_positive($pdo, $userId, $profileId, $profileName)
{
    $userId = (int) $userId;
    $profileId = (int) $profileId;
    $profileName = strtolower(trim((string) $profileName));
    if ($userId <= 0 || !$pdo || !function_exists('agent_card_prices_list')) {
        return false;
    }
    $any = ($profileId <= 0 && $profileName === '');
    foreach (agent_card_prices_list($pdo, $userId) as $row) {
        $hit = $any;
        if (!$hit && $profileId > 0 && isset($row['profile_id']) && (int) $row['profile_id'] === $profileId) {
            $hit = true;
        }
        if (!$hit && $profileName !== '') {
            $rowName = strtolower(trim(isset($row['profile_name']) ? (string) $row['profile_name'] : ''));
            if ($rowName === $profileName) {
                $hit = true;
            }
        }
        if (!$hit) {
            continue;
        }
        $vals = array(
            isset($row['wholesale_price']) ? (float) $row['wholesale_price'] : 0,
            isset($row['agent_price']) ? (float) $row['agent_price'] : 0,
            isset($row['retail_price']) ? (float) $row['retail_price'] : 0,
            isset($row['subagent_price']) ? (float) $row['subagent_price'] : 0,
        );
        foreach ($vals as $v) {
            if ($v > 0) {
                return true;
            }
        }
        if (!$any) {
            return false;
        }
    }
    return false;
}

function account_open_price_block($pdo, $profileId, $profileName)
{
    return '';
}

function account_agent_price_self_flag($pdo, $userId)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return true;
    }
    if (function_exists('tenants_ensure_column')) {
        tenants_ensure_column($pdo, 'admin_users', 'agent_price_self', 'TINYINT(1) NOT NULL DEFAULT 1');
    }
    try {
        $st = $pdo->prepare('SELECT agent_price_self FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $userId));
        $v = $st->fetchColumn();
        if ($v === false || $v === null) {
            return true;
        }
        return ((int) $v) === 1;
    } catch (Exception $e) {
        return true;
    }
}

function account_viewer_may_open_prices($pdo)
{
    $me = function_exists('current_admin') ? current_admin() : null;
    if (!$me || !$pdo) {
        return false;
    }
    $uid = (int) $me['id'];
    $boss = function_exists('account_user_boss_id') ? (int) account_user_boss_id($pdo, $uid) : 0;
    if ($boss > 0) {
        return function_exists('account_viewer_price_granted') && account_viewer_price_granted($pdo, $uid, 0);
    }
    $isAgent = function_exists('is_agent_user') && is_agent_user($me);
    $leaf = function_exists('account_viewer_is_leaf_child') && account_viewer_is_leaf_child($pdo);
    if ($isAgent || $leaf) {
        $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
        $seen = false;
        if ($tid > 1 && function_exists('tenant_sas_accounts_list')) {
            foreach (tenant_sas_accounts_list($pdo, $tid) as $acc) {
                $cid = !empty($acc['company_id']) ? (int) $acc['company_id'] : 0;
                if ($cid <= 0) {
                    continue;
                }
                $seen = true;
                if (function_exists('account_agent_company_price_self_on') && account_agent_company_price_self_on($pdo, $uid, $cid)) {
                    return true;
                }
            }
        }
        if ($seen) {
            return false;
        }
        return !function_exists('account_agent_price_self_on') || account_agent_price_self_on($pdo, $uid);
    }
    if (function_exists('is_accountant_user') && is_accountant_user($me)) {
        return function_exists('user_may_price_cards') && user_may_price_cards($pdo);
    }
    if (function_exists('is_admin_user') && is_admin_user($me)) {
        return true;
    }
    if (function_exists('is_group_manager_user') && is_group_manager_user($me)) {
        return true;
    }
    return false;
}

function account_price_company_explicit($pdo, $userId, $companyId)
{
    $userId = (int) $userId;
    $companyId = (int) $companyId;
    if ($userId <= 0 || $companyId <= 0 || !$pdo) {
        return null;
    }
    if (function_exists('ensure_agent_card_prices_table')) {
        ensure_agent_card_prices_table($pdo);
    }
    try {
        $st = $pdo->prepare(
            'SELECT price_self FROM agent_company_price_self
             WHERE agent_user_id = :a AND company_id = :c LIMIT 1'
        );
        $st->execute(array(':a' => $userId, ':c' => $companyId));
        $v = $st->fetchColumn();
        if ($v === false || $v === null) {
            return null;
        }
        return ((int) $v) === 1;
    } catch (Exception $e) {
        return null;
    }
}

function account_agent_company_price_self_flag($pdo, $userId, $companyId)
{
    if (!isset($GLOBALS['account_price_flag_memo']) || !is_array($GLOBALS['account_price_flag_memo'])) {
        $GLOBALS['account_price_flag_memo'] = array();
    }
    if (!isset($GLOBALS['account_price_flag_walk']) || !is_array($GLOBALS['account_price_flag_walk'])) {
        $GLOBALS['account_price_flag_walk'] = array();
    }
    $userId = (int) $userId;
    $companyId = (int) $companyId;
    if ($userId <= 0 || !$pdo) {
        return true;
    }
    if ($companyId <= 0) {
        return account_agent_price_self_flag($pdo, $userId);
    }
    $memoKey = $userId . ':' . $companyId;
    if (isset($GLOBALS['account_price_flag_memo'][$memoKey])) {
        return $GLOBALS['account_price_flag_memo'][$memoKey];
    }
    if (!empty($GLOBALS['account_price_flag_walk'][$memoKey])) {
        return false;
    }
    $GLOBALS['account_price_flag_walk'][$memoKey] = true;
    $explicit = account_price_company_explicit($pdo, $userId, $companyId);
    $boss = function_exists('account_user_boss_id') ? (int) account_user_boss_id($pdo, $userId) : 0;
    $ok = false;
    if ($boss <= 0) {
        $ok = ($explicit === null) ? true : (bool) $explicit;
    } else {
        $parentOk = account_agent_company_price_self_flag($pdo, $boss, $companyId);
        if (!$parentOk) {
            $ok = false;
        } elseif ($explicit !== null) {
            $ok = (bool) $explicit;
        } else {
            $parentBoss = function_exists('account_user_boss_id') ? (int) account_user_boss_id($pdo, $boss) : 0;
            $ok = ($parentBoss > 0);
        }
    }
    unset($GLOBALS['account_price_flag_walk'][$memoKey]);
    $GLOBALS['account_price_flag_memo'][$memoKey] = $ok;
    return $ok;
}

function account_price_user_company_ids($pdo, $userId)
{
    $ids = array();
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return $ids;
    }
    $tid = 0;
    try {
        $st = $pdo->prepare('SELECT tenant_id FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $userId));
        $tid = (int) $st->fetchColumn();
    } catch (Exception $eTid) {
        $tid = 0;
    }
    if ($tid > 1 && function_exists('tenant_sas_accounts_list')) {
        foreach (tenant_sas_accounts_list($pdo, $tid) as $acc) {
            $cid = !empty($acc['company_id']) ? (int) $acc['company_id'] : 0;
            if ($cid > 0) {
                $ids[$cid] = true;
            }
        }
    }
    return array_keys($ids);
}

function account_price_page_granted($pdo, $userId)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return false;
    }
    $boss = function_exists('account_user_boss_id') ? (int) account_user_boss_id($pdo, $userId) : 0;
    if ($boss <= 0) {
        return true;
    }
    $cos = account_price_user_company_ids($pdo, $userId);
    if (!$cos) {
        return account_agent_company_price_self_flag($pdo, $userId, 1);
    }
    foreach ($cos as $cid) {
        if (account_agent_company_price_self_flag($pdo, $userId, (int) $cid)) {
            return true;
        }
    }
    return false;
}

function account_price_page_grant_set($pdo, $userId, $on)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo || !function_exists('account_agent_company_price_self_set')) {
        return false;
    }
    $cos = account_price_user_company_ids($pdo, $userId);
    if (!$cos) {
        $cos = array(1);
    }
    $ok = true;
    foreach ($cos as $cid) {
        if (!account_agent_company_price_self_set($pdo, $userId, (int) $cid, $on)) {
            $ok = false;
        }
    }
    if (function_exists('account_viewer_twin_agent_id')) {
        $twin = (int) account_viewer_twin_agent_id($pdo, $userId);
        if ($twin > 0 && $twin !== $userId) {
            foreach ($cos as $cid) {
                account_agent_company_price_self_set($pdo, $twin, (int) $cid, $on);
            }
        }
    }
    return $ok;
}

function account_price_direct_children($pdo, $userId)
{
    $out = array();
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo || !function_exists('account_user_boss_id')) {
        return $out;
    }
    try {
        $rows = $pdo->query(
            'SELECT id, username, display_name, role, tenant_id
             FROM admin_users
             WHERE is_active = 1 AND role IN ("admin", "agent", "group_manager")
             ORDER BY username ASC'
        )->fetchAll();
    } catch (Exception $e) {
        return $out;
    }
    foreach ($rows as $row) {
        $id = isset($row['id']) ? (int) $row['id'] : 0;
        if ($id <= 0 || $id === $userId) {
            continue;
        }
        if ((int) account_user_boss_id($pdo, $id) === $userId) {
            $out[] = $row;
        }
    }
    return $out;
}

function account_viewer_price_granted($pdo, $userId, $companyId = 0)
{
    $userId = (int) $userId;
    $companyId = (int) $companyId;
    if ($userId <= 0 || !$pdo) {
        return false;
    }
    $boss = function_exists('account_user_boss_id') ? (int) account_user_boss_id($pdo, $userId) : 0;
    if ($boss <= 0) {
        return true;
    }
    if ($companyId > 0) {
        return account_agent_company_price_self_on($pdo, $userId, $companyId);
    }
    $tid = 0;
    try {
        $st = $pdo->prepare('SELECT tenant_id FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $userId));
        $tid = (int) $st->fetchColumn();
    } catch (Exception $eTid) {
        $tid = 0;
    }
    if ($tid > 1 && function_exists('tenant_sas_accounts_list')) {
        $seen = false;
        foreach (tenant_sas_accounts_list($pdo, $tid) as $acc) {
            $cid = !empty($acc['company_id']) ? (int) $acc['company_id'] : 0;
            if ($cid <= 0) {
                continue;
            }
            $seen = true;
            if (account_agent_company_price_self_on($pdo, $userId, $cid)) {
                return true;
            }
        }
        if ($seen) {
            return false;
        }
    }
    return account_agent_price_self_on($pdo, $userId);
}

function account_agent_company_price_self_on($pdo, $userId, $companyId)
{
    $userId = (int) $userId;
    $companyId = (int) $companyId;
    if (!account_agent_company_price_self_flag($pdo, $userId, $companyId)) {
        return false;
    }
    if (function_exists('account_viewer_twin_agent_id')) {
        $twinId = (int) account_viewer_twin_agent_id($pdo, $userId);
        if ($twinId > 0 && $twinId !== $userId && !account_agent_company_price_self_flag($pdo, $twinId, $companyId)) {
            return false;
        }
    }
    return true;
}

function account_agent_company_price_self_set($pdo, $userId, $companyId, $on)
{
    $userId = (int) $userId;
    $companyId = (int) $companyId;
    if ($userId <= 0 || $companyId <= 0 || !$pdo) {
        return false;
    }
    if (function_exists('ensure_agent_card_prices_table')) {
        ensure_agent_card_prices_table($pdo);
    }
    try {
        $st = $pdo->prepare(
            'INSERT INTO agent_company_price_self (agent_user_id, company_id, price_self)
             VALUES (:a, :c, :v)
             ON DUPLICATE KEY UPDATE price_self = VALUES(price_self)'
        );
        $st->execute(array(':a' => $userId, ':c' => $companyId, ':v' => $on ? 1 : 0));
        $GLOBALS['account_price_flag_memo'] = array();
        return true;
    } catch (Exception $e) {
        return false;
    }
}

function account_agent_price_self_on($pdo, $userId)
{
    $userId = (int) $userId;
    if (!account_agent_price_self_flag($pdo, $userId)) {
        return false;
    }
    if (function_exists('account_viewer_twin_agent_id')) {
        $twinId = (int) account_viewer_twin_agent_id($pdo, $userId);
        if ($twinId > 0 && $twinId !== $userId && !account_agent_price_self_flag($pdo, $twinId)) {
            return false;
        }
    }
    return true;
}

function account_agent_price_self_set($pdo, $userId, $on)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return false;
    }
    if (function_exists('tenants_ensure_column')) {
        tenants_ensure_column($pdo, 'admin_users', 'agent_price_self', 'TINYINT(1) NOT NULL DEFAULT 1');
    }
    try {
        $st = $pdo->prepare('UPDATE admin_users SET agent_price_self = :v WHERE id = :id');
        $st->execute(array(':v' => $on ? 1 : 0, ':id' => $userId));
        return true;
    } catch (Exception $e) {
        return false;
    }
}

function account_parent_assigned_price($pdo, $userId, $name, $sasId)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return 0;
    }
    $companyId = function_exists('account_package_company_id')
        ? (int) account_package_company_id($pdo, $name, $sasId)
        : 0;
    $selfOn = ($companyId > 0 && function_exists('account_agent_company_price_self_on'))
        ? account_agent_company_price_self_on($pdo, $userId, $companyId)
        : (!function_exists('account_agent_price_self_on') || account_agent_price_self_on($pdo, $userId));
    if ($selfOn) {
        return 0;
    }
    $forced = account_saved_purchase_price($pdo, $userId, $name, $sasId);
    if ($forced > 0) {
        return $forced;
    }
    if (function_exists('account_viewer_twin_agent_id')) {
        $twinForce = (int) account_viewer_twin_agent_id($pdo, $userId);
        if ($twinForce > 0) {
            $forcedTwin = account_saved_purchase_price($pdo, $twinForce, $name, $sasId);
            if ($forcedTwin > 0) {
                return $forcedTwin;
            }
        }
    }
    return 0;
}

function account_viewer_parent_id($pdo)
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $cached = 0;
    $me = function_exists('current_admin') ? current_admin() : null;
    $uid = $me ? (int) $me['id'] : 0;
    if ($uid <= 0 || !$pdo) {
        return 0;
    }
    try {
        $st = $pdo->prepare('SELECT reports_to_user_id FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $uid));
        $cached = (int) $st->fetchColumn();
    } catch (Exception $e) {
        $cached = 0;
    }
    return $cached;
}

function account_manager_parent_user_id($pdo, $sasName, $selfId)
{
    $sasName = strtolower(trim((string) $sasName));
    $selfId = (int) $selfId;
    if ($sasName === '' || !$pdo) {
        return 0;
    }
    $dir = dirname(__DIR__) . '/storage/cache';
    $files = glob($dir . '/sas_managers_t*.json');
    if (!is_array($files)) {
        return 0;
    }
    $mgrId = 0;
    $ownerTid = 0;
    foreach ($files as $file) {
        if (!preg_match('/sas_managers_t(\d+)\.json$/', basename($file), $m)) {
            continue;
        }
        $list = json_decode((string) @file_get_contents($file), true);
        if (!is_array($list)) {
            continue;
        }
        foreach ($list as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = isset($item['name']) ? strtolower(trim((string) $item['name'])) : '';
            if ($name !== $sasName) {
                continue;
            }
            $mgrId = isset($item['id']) ? (int) $item['id'] : 0;
            $ownerTid = (int) $m[1];
            break 2;
        }
    }
    if ($mgrId <= 0 || $ownerTid <= 0) {
        return 0;
    }
    $memo = $dir . '/mgr_parent_' . $mgrId . '.txt';
    $parentSas = 0;
    if (is_file($memo) && (time() - (int) @filemtime($memo)) < 3600) {
        $parentSas = (int) trim((string) @file_get_contents($memo));
    }
    if ($parentSas <= 0 && function_exists('sas_make_connector_for_tenant')) {
        global $config;
        $api = sas_make_connector_for_tenant($pdo, isset($config) ? $config : array(), $ownerTid);
        if ($api && method_exists($api, 'getManagerById')) {
            $one = $api->getManagerById($mgrId);
            if (is_array($one) && isset($one['parent_id'])) {
                $parentSas = (int) $one['parent_id'];
            }
            if ($parentSas > 0) {
                @file_put_contents($memo, (string) $parentSas);
            }
        }
    }
    if ($parentSas <= 0) {
        return 0;
    }
    try {
        $st = $pdo->prepare('SELECT id FROM admin_users WHERE sas_manager_id = :m AND id <> :me AND role IN ("agent","admin","group_manager") ORDER BY id ASC LIMIT 1');
        $st->execute(array(':m' => $parentSas, ':me' => $selfId));
        return (int) $st->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

function account_user_boss_id($pdo, $userId)
{
    static $memoBoss = array();
    $userId = (int) $userId;
    if (isset($memoBoss[$userId])) {
        return $memoBoss[$userId];
    }
    if ($userId <= 0 || !$pdo) {
        $memoBoss[$userId] = 0;
        return 0;
    }
    $row = null;
    try {
        $st = $pdo->prepare('SELECT id, username, display_name, role, tenant_id, reports_to_user_id, created_by_user_id FROM admin_users WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $userId));
        $row = $st->fetch();
    } catch (Exception $e) {
        $row = null;
    }
    if (!$row) {
        $memoBoss[$userId] = 0;
        return 0;
    }
    $rep = isset($row['reports_to_user_id']) ? (int) $row['reports_to_user_id'] : 0;
    if ($rep > 0 && $rep !== $userId) {
        $memoBoss[$userId] = $rep;
        return $rep;
    }
    $sasName = '';
    $tid = isset($row['tenant_id']) ? (int) $row['tenant_id'] : 0;
    if ($tid > 1) {
        try {
            $stT = $pdo->prepare('SELECT sas_username FROM tenants WHERE id = :id LIMIT 1');
            $stT->execute(array(':id' => $tid));
            $sasName = trim((string) $stT->fetchColumn());
        } catch (Exception $e) {
            $sasName = '';
        }
    }
    if ($sasName === '' && !empty($row['username'])) {
        $sasName = trim((string) $row['username']);
    }
    $boss = account_manager_parent_user_id($pdo, $sasName, $userId);
    if ($boss > 0 && $boss !== $userId) {
        $memoBoss[$userId] = $boss;
        return $boss;
    }
    $by = isset($row['created_by_user_id']) ? (int) $row['created_by_user_id'] : 0;
    if ($by > 0 && $by !== $userId) {
        $memoBoss[$userId] = $by;
        return $by;
    }
    $memoBoss[$userId] = 0;
    return 0;
}

function account_has_card_downline($pdo, $userId)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return false;
    }
    try {
        $st = $pdo->prepare('SELECT id FROM admin_users WHERE reports_to_user_id = :id AND role IN ("agent","group_manager","admin") LIMIT 1');
        $st->execute(array(':id' => $userId));
        return (int) $st->fetchColumn() > 0;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * أسعار SAS الوهمية (مثل 999999999) = صفر — مو سعر حقيقي.
 */
function sas_sanitize_money_price($v)
{
    $n = is_numeric($v) ? (float) $v : 0.0;
    if ($n <= 0) {
        return 0.0;
    }
    // عتبة فوق أي سعر باقة عراقي منطقي + القيمة الشائعة من قائمة الساس بلا تسعير
    if ($n >= 100000000 || abs($n - 999999999) < 0.5) {
        return 0.0;
    }
    return $n;
}

function account_sas_list_price($name, $sasId)
{
    $sasId = (int) $sasId;
    $want = strtolower(trim((string) $name));
    $soft = function_exists('card_price_soft_key') ? card_price_soft_key($name) : '';
    $rows = (isset($_SESSION['sas_profiles_ui']) && is_array($_SESSION['sas_profiles_ui']))
        ? $_SESSION['sas_profiles_ui']
        : array();
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $price = isset($row['price']) ? (float) $row['price'] : 0;
        if (function_exists('sas_sanitize_money_price')) {
            $price = sas_sanitize_money_price($price);
        } elseif ($price >= 100000000) {
            $price = 0;
        }
        if ($price <= 0) {
            continue;
        }
        $id = isset($row['id']) ? (int) $row['id'] : 0;
        $nm = isset($row['name']) ? (string) $row['name'] : '';
        if ($sasId > 0 && $id === $sasId) {
            return $price;
        }
        if ($want !== '' && strtolower(trim($nm)) === $want) {
            return $price;
        }
        if ($soft !== '' && function_exists('card_price_soft_key') && card_price_soft_key($nm) === $soft) {
            return $price;
        }
    }
    return 0;
}

function account_viewer_has_downline($pdo, $userId)
{
    static $cache = array();
    $userId = (int) $userId;
    if (isset($cache[$userId])) {
        return $cache[$userId];
    }
    $cache[$userId] = false;
    if ($userId <= 0 || !$pdo) {
        return false;
    }
    try {
        $st = $pdo->prepare('SELECT id FROM admin_users WHERE reports_to_user_id = :id LIMIT 1');
        $st->execute(array(':id' => $userId));
        $cache[$userId] = ((int) $st->fetchColumn() > 0);
    } catch (Exception $e) {
        $cache[$userId] = false;
    }
    return $cache[$userId];
}

function account_price_keys($name)
{
    $n = strtolower(trim((string) $name));
    if (strpos($n, 'wifi@') === 0) {
        $n = substr($n, 5);
    } elseif (strpos($n, 'wifi') === 0) {
        $n = substr($n, 4);
    }
    $n = preg_replace('/[^a-z0-9]+/', '', $n);
    $exact = array();
    $loose = array();
    if ($n !== '' && strlen($n) >= 3) {
        $exact[$n] = true;
        $noy = str_replace('y', '', $n);
        if ($noy !== '' && strlen($noy) >= 4) {
            $loose[$noy] = true;
        }
    }
    return array($exact, $loose);
}

function account_viewer_twin_agent_id($pdo, $userId)
{
    static $cands = null;
    static $found = array();
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo) {
        return 0;
    }
    if (isset($found[$userId])) {
        return $found[$userId];
    }
    $found[$userId] = 0;
    $me = function_exists('current_admin') ? current_admin() : null;
    $bag = array();
    if ($me && !empty($me['username'])) {
        $bag[] = (string) $me['username'];
    }
    if ($me && !empty($me['display_name'])) {
        $bag[] = (string) $me['display_name'];
    }
    $tid = ($me && isset($me['tenant_id'])) ? (int) $me['tenant_id'] : 0;
    if ($tid > 0) {
        try {
            $stT = $pdo->prepare('SELECT name, sas_username FROM tenants WHERE id = :id LIMIT 1');
            $stT->execute(array(':id' => $tid));
            $tn = $stT->fetch();
            if ($tn && !empty($tn['name'])) {
                $bag[] = (string) $tn['name'];
            }
            if ($tn && !empty($tn['sas_username'])) {
                $bag[] = (string) $tn['sas_username'];
            }
        } catch (Exception $e) {
        }
    }
    $exact = array();
    $loose = array();
    foreach ($bag as $nm) {
        list($ex, $lo) = account_price_keys($nm);
        foreach ($ex as $k => $yes) {
            $exact[$k] = true;
        }
        foreach ($lo as $k => $yes) {
            $loose[$k] = true;
        }
    }
    if (!$exact && !$loose) {
        return 0;
    }
    if ($cands === null) {
        $cands = array();
        try {
            $st = $pdo->query(
                'SELECT id, username, display_name, sas_manager_id FROM admin_users
                 WHERE is_active = 1 AND role IN ("agent", "group_manager") AND reports_to_user_id > 0'
            );
            $rows = $st->fetchAll();
            if (is_array($rows)) {
                $cands = $rows;
            }
        } catch (Exception $e) {
            $cands = array();
        }
    }
    $bestId = 0;
    $bestScore = 0;
    foreach ($cands as $c) {
        $cid = isset($c['id']) ? (int) $c['id'] : 0;
        if ($cid <= 0 || $cid === $userId) {
            continue;
        }
        $score = 0;
        $names = array(
            isset($c['username']) ? (string) $c['username'] : '',
            isset($c['display_name']) ? (string) $c['display_name'] : '',
        );
        foreach ($names as $nm) {
            list($ex, $lo) = account_price_keys($nm);
            foreach ($ex as $k => $yes) {
                if (isset($exact[$k])) {
                    $score = 3;
                } elseif (isset($loose[$k]) && $score < 2) {
                    $score = 2;
                }
            }
            if ($score < 3) {
                foreach ($lo as $k => $yes) {
                    if (isset($exact[$k]) || isset($loose[$k])) {
                        if ($score < 2) {
                            $score = 2;
                        }
                    }
                }
            }
        }
        if ($score > $bestScore) {
            $bestScore = $score;
            $bestId = $cid;
        }
    }
    if ($bestScore < 2) {
        $bestId = 0;
    }
    $found[$userId] = $bestId;
    return $bestId;
}

/** وكالة بدون وكلاء تحتها، وأبوها مسعّرها. مو وكالة رئيسية. */
function account_viewer_is_leaf_child($pdo)
{
    static $v = null;
    if ($v !== null) {
        return $v;
    }
    $v = false;
    $me = function_exists('current_admin') ? current_admin() : null;
    if (!$me || !$pdo) {
        return false;
    }
    $role = isset($me['role']) ? (string) $me['role'] : '';
    if ($role !== 'admin') {
        return false;
    }
    $uid = (int) $me['id'];
    if ($uid <= 0 || account_viewer_has_downline($pdo, $uid)) {
        return false;
    }
    if (account_viewer_parent_id($pdo) > 0) {
        $v = true;
        return true;
    }
    $twin = account_viewer_twin_agent_id($pdo, $uid);
    if ($twin <= 0) {
        return false;
    }
    try {
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM agent_card_prices
             WHERE agent_user_id = :a AND agent_price > 0 AND agent_price > wholesale_price'
        );
        $st->execute(array(':a' => $twin));
        $v = ((int) $st->fetchColumn()) > 0;
    } catch (Exception $e) {
        $v = false;
    }
    return $v;
}

function account_viewer_sas_scope_id($pdo)
{
    static $id = null;
    if ($id !== null) {
        return $id;
    }
    $id = 0;
    $me = function_exists('current_admin') ? current_admin() : null;
    $uid = $me ? (int) $me['id'] : 0;
    if ($me && !empty($me['sas_manager_id'])) {
        $id = (int) $me['sas_manager_id'];
    }
    if ($id <= 0 && $uid > 0 && $pdo) {
        try {
            $st = $pdo->prepare('SELECT sas_manager_id FROM admin_users WHERE id = :id LIMIT 1');
            $st->execute(array(':id' => $uid));
            $id = (int) $st->fetchColumn();
        } catch (Exception $e) {
            $id = 0;
        }
    }
    if ($id <= 0 && $uid > 0) {
        $twin = account_viewer_twin_agent_id($pdo, $uid);
        if ($twin > 0) {
            try {
                $st = $pdo->prepare('SELECT sas_manager_id FROM admin_users WHERE id = :id LIMIT 1');
                $st->execute(array(':id' => $twin));
                $id = (int) $st->fetchColumn();
            } catch (Exception $e) {
                $id = 0;
            }
        }
    }
    return $id;
}

/**
 * سعر الأب المحفوظ على سجل الوكيل المطابق لحساب الوكالة، إذا الباقات انفتحت من حساب ثاني لنفس الشخص.
 */
function account_twin_parent_price($pdo, $userId, $name, $sasId)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo || !function_exists('account_package_rates')) {
        return 0;
    }
    $bestId = account_viewer_twin_agent_id($pdo, $userId);
    if ($bestId <= 0) {
        return 0;
    }
    $rates = account_package_rates($pdo, $bestId, $name, (int) $sasId);
    if (!empty($rates['found']) && (float) $rates['cost'] > 0) {
        return (float) $rates['cost'];
    }
    return 0;
}

function account_package_is_earthlink($pdo, $name, $sasId = 0)
{
    $sasIdRaw = $sasId;
    if (is_string($sasIdRaw) && stripos($sasIdRaw, 'el:') === 0) {
        return true;
    }
    $cid = 0;
    if (function_exists('account_package_company_id')) {
        $cid = (int) account_package_company_id($pdo, $name, (int) $sasId);
    }
    if ($cid > 0 && function_exists('platform_company_row')) {
        $co = platform_company_row($pdo, $cid);
        if ($co && function_exists('platform_company_normalize_provider')) {
            return platform_company_normalize_provider(isset($co['provider_type']) ? $co['provider_type'] : 'sas') === 'earthlink';
        }
    }
    return false;
}

function account_earthlink_default_price($pdo, $name, $sasId = 0)
{
    $name = trim((string) $name);
    if ($name === '' && is_string($sasId) && function_exists('earthlink_package_name_from_ui_id')) {
        $name = earthlink_package_name_from_ui_id($sasId);
    }
    if ($name === '' || !function_exists('earthlink_catalog_price_cached')) {
        return 0.0;
    }
    if (!account_package_is_earthlink($pdo, $name, $sasId)) {
        $probe = (float) earthlink_catalog_price_cached($name, 0);
        if ($probe <= 0) {
            return 0.0;
        }
    }
    $cid = 0;
    if (function_exists('account_package_company_id')) {
        $cid = (int) account_package_company_id($pdo, $name, (int) $sasId);
    }
    $price = (float) earthlink_catalog_price_cached($name, $cid);
    if ($price <= 0 && $cid > 0) {
        $price = (float) earthlink_catalog_price_cached($name, 0);
    }
    return $price > 0 ? $price : 0.0;
}

function account_viewer_package_retail($pdo, $name, $sasId, $monthly)
{
    $monthly = (float) $monthly;
    $me = function_exists('current_admin') ? current_admin() : null;
    $uid = $me ? (int) $me['id'] : 0;
    if ($uid > 0 && function_exists('account_package_rates')) {
        $rates = account_package_rates($pdo, $uid, $name, (int) $sasId);
        if (!empty($rates['found']) && (float) $rates['retail'] > 0) {
            return (float) $rates['retail'];
        }
        $twin = account_viewer_twin_agent_id($pdo, $uid);
        if ($twin > 0) {
            $rates = account_package_rates($pdo, $twin, $name, (int) $sasId);
            if (!empty($rates['found']) && (float) $rates['retail'] > 0) {
                return (float) $rates['retail'];
            }
        }
    }
    if ($monthly <= 0) {
        $el = account_earthlink_default_price($pdo, $name, $sasId);
        if ($el > 0) {
            return $el;
        }
    }
    return $monthly;
}

/** أعلى سعر محفوظ للحساب: سعر الوكيل أو سعر البيع للوكيل الفرعي. */
function account_priced_charge($rates)
{
    $cost = (is_array($rates) && isset($rates['cost'])) ? (float) $rates['cost'] : 0;
    $sub = (is_array($rates) && isset($rates['subagent'])) ? (float) $rates['subagent'] : 0;
    if ($sub > $cost) {
        return $sub;
    }
    return $cost > 0 ? $cost : 0;
}

function account_saved_purchase_price($pdo, $userId, $name, $sasId)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo || !function_exists('agent_card_prices_list')) {
        return 0;
    }
    $want = strtolower(trim((string) $name));
    $wantSoft = function_exists('card_price_soft_key') ? card_price_soft_key($name) : '';
    $sasId = (int) $sasId;
    foreach (agent_card_prices_list($pdo, $userId) as $row) {
        $rowName = isset($row['profile_name']) ? (string) $row['profile_name'] : '';
        $hit = ($want !== '' && strtolower(trim($rowName)) === $want);
        if (!$hit && $sasId > 0 && isset($row['profile_id']) && (int) $row['profile_id'] === $sasId) {
            $hit = true;
        }
        if (!$hit && $wantSoft !== '' && function_exists('card_price_soft_key') && card_price_soft_key($rowName) === $wantSoft) {
            $hit = true;
        }
        if (!$hit) {
            continue;
        }
        $paid = isset($row['wholesale_price']) ? (float) $row['wholesale_price'] : 0;
        if ($paid > 0) {
            return $paid;
        }
        $agent = isset($row['agent_price']) ? (float) $row['agent_price'] : 0;
        return $agent > 0 ? $agent : 0;
    }
    return 0;
}

function account_parent_charge_price($pdo, $parentId, $name, $sasId)
{
    $parentId = (int) $parentId;
    if ($parentId <= 0 || !$pdo || !function_exists('account_package_rates')) {
        return 0;
    }
    $rates = account_package_rates($pdo, $parentId, $name, (int) $sasId);
    return function_exists('account_priced_charge') ? (float) account_priced_charge($rates) : 0;
}

/**
 * سعر التكلفة الظاهر للحساب الحالي.
 * المستقل يسعّر لنفسه. الابن يتبع سعر الأب، وإذا الأب ما سعّر تظهر 0 بدون كشف سعر الجملة.
 */
function account_viewer_package_price($pdo, $name, $sasId, $catalogCost)
{
    $catalogCost = (float) $catalogCost;
    $me = function_exists('current_admin') ? current_admin() : null;
    $uid = $me ? (int) $me['id'] : 0;
    $role = ($me && isset($me['role'])) ? (string) $me['role'] : '';
    $parentId = account_viewer_parent_id($pdo);
    if ($parentId <= 0 && $uid > 0 && function_exists('account_user_boss_id')) {
        $parentId = (int) account_user_boss_id($pdo, $uid);
    }
    $rates = ($uid > 0 && function_exists('account_package_rates'))
        ? account_package_rates($pdo, $uid, $name, (int) $sasId)
        : array('found' => false, 'cost' => 0);
    $own = (!empty($rates['found']) && (float) $rates['cost'] > 0) ? (float) $rates['cost'] : 0;
    $ownPaid = ($uid > 0) ? account_saved_purchase_price($pdo, $uid, $name, $sasId) : 0;
    $ownIsList = ($own > 0 && abs($own - $catalogCost) < 0.5);
    $tid = ($me && isset($me['tenant_id'])) ? (int) $me['tenant_id'] : 1;

    $assigned = ($uid > 0) ? account_parent_assigned_price($pdo, $uid, $name, $sasId) : 0;
    if ($assigned > 0) {
        return $assigned;
    }

    if ($tid > 1 || $role === 'agent' || $role === 'group_manager' || $parentId > 0) {
        if ($ownPaid > 0) {
            return $ownPaid;
        }
        if ($own > 0) {
            return $own;
        }
        $elDefault = account_earthlink_default_price($pdo, $name, $sasId);
        if ($elDefault > 0) {
            return $elDefault;
        }
        if ($catalogCost > 0 && account_package_is_earthlink($pdo, $name, $sasId)) {
            return $catalogCost;
        }
        return 0;
    }

    if ($role !== 'agent' && $role !== 'group_manager' && account_viewer_has_downline($pdo, $uid)) {
        $mine = account_priced_charge($rates);
        if ($mine > $catalogCost + 0.5) {
            return $mine;
        }
        return $catalogCost;
    }

    if ($own > 0 && !$ownIsList) {
        return $own;
    }

    $twin = account_twin_parent_price($pdo, $uid, $name, $sasId);
    if ($twin > 0) {
        return $twin;
    }

    if ($own > 0 && ($role === 'agent' || $role === 'group_manager')) {
        return $own;
    }

    $sas = account_sas_list_price($name, $sasId);
    if ($sas > 0) {
        return $sas;
    }
    $elDefault = account_earthlink_default_price($pdo, $name, $sasId);
    if ($elDefault > 0) {
        return $elDefault;
    }
    return $catalogCost;
}

/** السعر الظاهر للباقة على صفحات الحساب: سعره المحفوظ، مو سعر الوكالة الرئيسية. */
function account_plan_money($pdo, $plan)
{
    $monthly = (is_array($plan) && isset($plan['monthly_price'])) ? (float) $plan['monthly_price'] : 0;
    $name = (is_array($plan) && isset($plan['name'])) ? (string) $plan['name'] : '';
    $sas = (is_array($plan) && isset($plan['sas_profile_id'])) ? (int) $plan['sas_profile_id'] : 0;
    $me = function_exists('current_admin') ? current_admin() : null;
    $uid = $me ? (int) $me['id'] : 0;
    if ($uid > 0 && function_exists('account_package_rates')) {
        $rates = account_package_rates($pdo, $uid, $name, $sas);
        if (!empty($rates['found'])) {
            if ((float) $rates['retail'] > 0) {
                return (float) $rates['retail'];
            }
            if ((float) $rates['cost'] > 0) {
                return (float) $rates['cost'];
            }
        }
    }
    return $monthly;
}

/** سعر المشترك النهائي فقط. لا يرجع سعر الجملة ولا سعر الوكيل. */
/**
 * سعر بيع الباقة للعرض في التقارير/الحركات — من تسعير الوكيل ثم service_plans.
 */
function report_customer_price_from_rows($rows, $serviceName, $sasProfileId = 0)
{
    $want = strtolower(trim((string) $serviceName));
    $wantSoft = function_exists('card_price_soft_key') ? card_price_soft_key($serviceName) : '';
    $sasProfileId = (int) $sasProfileId;
    $exactRetail = 0.0;
    $exactWhole = 0.0;
    $bestRetail = 0.0;
    if (!is_array($rows)) {
        return 0.0;
    }
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $retail = isset($row['retail_price']) ? (float) $row['retail_price'] : 0;
        $whole = isset($row['wholesale_price']) ? (float) $row['wholesale_price'] : 0;
        if ($whole <= 0 && isset($row['agent_price'])) {
            $whole = (float) $row['agent_price'];
        }
        $rowName = isset($row['profile_name']) ? (string) $row['profile_name'] : '';
        $nameHit = ($want !== '' && strtolower(trim($rowName)) === $want);
        if (!$nameHit && $wantSoft !== '' && function_exists('card_price_soft_key') && card_price_soft_key($rowName) === $wantSoft) {
            $nameHit = true;
        }
        $pidHit = ($sasProfileId > 0 && isset($row['profile_id']) && (int) $row['profile_id'] === $sasProfileId);
        if ($pidHit && $retail > $bestRetail) {
            $bestRetail = $retail;
        }
        if ($nameHit && $retail > 0 && ($exactRetail <= 0 || $retail > $exactRetail)) {
            $exactRetail = $retail;
            $exactWhole = $whole;
        }
    }
    if ($exactRetail > $exactWhole && $exactRetail > 0) {
        return $exactRetail;
    }
    if ($bestRetail > $exactRetail && $bestRetail > 0) {
        return $bestRetail;
    }
    if ($exactRetail > 0) {
        return $exactRetail;
    }
    return $bestRetail;
}

function report_resolve_sell_price($pdo, $serviceName, $sasProfileId = 0)
{
    $serviceName = trim((string) $serviceName);
    $sasProfileId = (int) $sasProfileId;
    if ($pdo && function_exists('agent_card_prices_list') && function_exists('current_admin')) {
        $me = current_admin();
        $uid = $me ? (int) $me['id'] : 0;
        if ($uid > 0) {
            $picked = report_customer_price_from_rows(agent_card_prices_list($pdo, $uid), $serviceName, $sasProfileId);
            if ($picked > 0) {
                return $picked;
            }
        }
    }
    if ($pdo && function_exists('account_customer_sell_price')) {
        $sell = (float) account_customer_sell_price($pdo, $serviceName, $sasProfileId);
        if ($sell > 0) {
            return $sell;
        }
    }
    if (!$pdo || $serviceName === '') {
        return 0.0;
    }
    $want = strtolower($serviceName);
    $softWant = function_exists('card_price_soft_key') ? card_price_soft_key($serviceName) : '';
    // تسعير الوكالة من agent_card_prices (مثل Bronze = 35000)
    try {
        $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
        $sql = 'SELECT profile_name, profile_id, retail_price, agent_price FROM agent_card_prices WHERE retail_price > 0';
        if ($tid > 1) {
            $sql .= ' AND tenant_id = ' . $tid;
        }
        $sql .= ' ORDER BY updated_at DESC';
        $st = $pdo->query($sql);
        $exact = 0.0;
        $soft = 0.0;
        $byPid = 0.0;
        if ($st) {
            while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                $retail = isset($row['retail_price']) ? (float) $row['retail_price'] : 0;
                if ($retail <= 0) {
                    continue;
                }
                $rowName = isset($row['profile_name']) ? (string) $row['profile_name'] : '';
                if ($want !== '' && strtolower(trim($rowName)) === $want) {
                    $exact = $retail;
                    break;
                }
                if ($soft <= 0 && $softWant !== '' && function_exists('card_price_soft_key')
                    && card_price_soft_key($rowName) === $softWant) {
                    $soft = $retail;
                }
                if ($byPid <= 0 && $sasProfileId > 0 && (int) $row['profile_id'] === $sasProfileId) {
                    $byPid = $retail;
                }
            }
        }
        if ($exact > 0) {
            return $exact;
        }
        if ($soft > 0) {
            return $soft;
        }
        if ($byPid > 0) {
            return $byPid;
        }
    } catch (Exception $e) {
    }
    try {
        $st = $pdo->query(
            'SELECT monthly_price, sas_profile_id, name FROM service_plans
             WHERE is_active = 1 OR is_active IS NULL OR is_active = "1"'
        );
        $byName = 0.0;
        $bySoft = 0.0;
        $byPid = 0.0;
        if ($st) {
            while ($pl = $st->fetch(PDO::FETCH_ASSOC)) {
                $price = isset($pl['monthly_price']) ? (float) $pl['monthly_price'] : 0;
                if ($price <= 0) {
                    continue;
                }
                $nm = strtolower(trim((string) $pl['name']));
                if ($nm === $want) {
                    $byName = $price;
                } elseif ($softWant !== '' && function_exists('card_price_soft_key')
                    && card_price_soft_key($pl['name']) === $softWant && $bySoft <= 0) {
                    $bySoft = $price;
                }
                if ($sasProfileId > 0 && (int) $pl['sas_profile_id'] === $sasProfileId && $byPid <= 0) {
                    $byPid = $price;
                }
            }
        }
        if ($byName > 0) {
            return $byName;
        }
        if ($bySoft > 0) {
            return $bySoft;
        }
        if ($byPid > 0) {
            return $byPid;
        }
    } catch (Exception $e) {
    }
    return 0.0;
}

function account_customer_sell_price($pdo, $serviceName, $sasProfileId = 0, $userId = 0)
{
    $userId = (int) $userId;
    if ($userId <= 0 && function_exists('current_admin')) {
        $me = current_admin();
        $userId = $me ? (int) $me['id'] : 0;
    }
    if ($userId <= 0 || !$pdo || !function_exists('agent_card_prices_list')) {
        $elDefault = function_exists('account_earthlink_default_price')
            ? account_earthlink_default_price($pdo, $serviceName, $sasProfileId)
            : 0;
        return $elDefault > 0 ? (float) $elDefault : 0.0;
    }
    $want = strtolower(trim((string) $serviceName));
    $wantSoft = function_exists('card_price_soft_key') ? card_price_soft_key($serviceName) : '';
    $sasProfileId = (int) $sasProfileId;
    $exact = 0.0;
    $soft = 0.0;
    $byPid = 0.0;
    foreach (agent_card_prices_list($pdo, $userId) as $row) {
        $rowName = isset($row['profile_name']) ? (string) $row['profile_name'] : '';
        $retail = isset($row['retail_price']) ? (float) $row['retail_price'] : 0;
        if ($retail <= 0) {
            continue;
        }
        $nameHit = ($want !== '' && strtolower(trim($rowName)) === $want);
        $softHit = (!$nameHit && $wantSoft !== '' && function_exists('card_price_soft_key') && card_price_soft_key($rowName) === $wantSoft);
        $pidHit = ($sasProfileId > 0 && isset($row['profile_id']) && (int) $row['profile_id'] === $sasProfileId);
        if ($nameHit) {
            $exact = $retail;
        } elseif ($softHit && $soft <= 0) {
            $soft = $retail;
        }
        if ($pidHit && $byPid <= 0) {
            $byPid = $retail;
        }
    }
    if ($exact > 0) {
        return $exact;
    }
    if ($soft > 0) {
        return $soft;
    }
    if ($byPid > 0) {
        return $byPid;
    }
    $elDefault = account_earthlink_default_price($pdo, $serviceName, $sasProfileId);
    return $elDefault > 0 ? $elDefault : 0.0;
}

function agent_card_price_save($pdo, $agentUserId, $profileId, $profileName, $wholesale, $agentPrice, $retailPrice = null, $subagentPrice = null)
{
    ensure_agent_card_prices_table($pdo);
    $agentUserId = (int) $agentUserId;
    list($profileId, $profileName) = card_stock_row_key($profileId, $profileName);
    if ($agentUserId <= 0) {
        return false;
    }
    $tenantId = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    try {
        $stT = $pdo->prepare('SELECT tenant_id FROM admin_users WHERE id = :id LIMIT 1');
        $stT->execute(array(':id' => $agentUserId));
        $t = (int) $stT->fetchColumn();
        if ($t > 0) {
            $tenantId = $t;
        }
    } catch (Exception $e) {
    }
    $oldRetail = null;
    if ($retailPrice === null || $subagentPrice === null) {
        $oldRetail = agent_card_price_get($pdo, $agentUserId, $profileId, $profileName);
    }
    if ($retailPrice === null) {
        $retailPrice = $oldRetail && isset($oldRetail['retail_price']) ? (float) $oldRetail['retail_price'] : (float) $agentPrice;
    }
    if ($subagentPrice === null) {
        $subagentPrice = $oldRetail && isset($oldRetail['subagent_price']) ? (float) $oldRetail['subagent_price'] : 0;
    }
    $pdo->prepare(
        'INSERT INTO agent_card_prices
            (tenant_id, agent_user_id, profile_id, profile_name, wholesale_price, agent_price, retail_price, subagent_price, updated_at)
         VALUES (:tid, :a, :p, :n, :w, :ap, :rp, :sp, NOW())
         ON DUPLICATE KEY UPDATE
            wholesale_price = VALUES(wholesale_price),
            agent_price = VALUES(agent_price),
            retail_price = VALUES(retail_price),
            subagent_price = VALUES(subagent_price),
            updated_at = NOW()'
    )->execute(array(
        ':tid' => $tenantId,
        ':a' => $agentUserId,
        ':p' => $profileId,
        ':n' => $profileName,
        ':w' => (float) $wholesale,
        ':ap' => (float) $agentPrice,
        ':rp' => (float) $retailPrice,
        ':sp' => (float) $subagentPrice,
    ));
    return true;
}

function agent_card_price_delete($pdo, $priceId, $agentUserId)
{
    ensure_agent_card_prices_table($pdo);
    $pdo->prepare('DELETE FROM agent_card_prices WHERE id = :id AND agent_user_id = :a')
        ->execute(array(':id' => (int) $priceId, ':a' => (int) $agentUserId));
    return true;
}

/** سجل تحويلات مفصّل للمحاسب */
function card_agent_transfers_ledger($pdo, $agentUserId, $limit = 100)
{
    ensure_card_accounting_tables($pdo);
    $agentUserId = (int) $agentUserId;
    $limit = max(1, min(500, (int) $limit));
    if ($agentUserId <= 0) {
        return array();
    }
    $st = $pdo->prepare(
        'SELECT t.*, fa.display_name AS from_name
         FROM agent_card_transfers t
         LEFT JOIN admin_users fa ON fa.id = t.from_agent_id
         WHERE t.to_agent_id = :a
         ORDER BY t.created_at DESC, t.id DESC
         LIMIT ' . $limit
    );
    $st->execute(array(':a' => $agentUserId));
    return $st->fetchAll();
}

/**
 * تعطيل ساس الوكيل (مدير + يوزرات تحته) — بدون حذف ديون/كاش محلي
 * @return array(bool, string message)
 */
function disable_agent_sas($pdo, $config, $agentUserId, $actorUserId = 0)
{
    $agentUserId = (int) $agentUserId;
    if ($agentUserId <= 0) {
        return array(false, 'وكيل غير محدد');
    }
    if (!function_exists('sas_write_user') || !function_exists('sas_is_ready') || !sas_is_ready($config)) {
        return array(false, 'الساس غير جاهز');
    }
    try {
        $st = $pdo->prepare(
            'SELECT id, display_name, sas_manager_id, tenant_id FROM admin_users
             WHERE id = :id AND role = "agent" LIMIT 1'
        );
        $st->execute(array(':id' => $agentUserId));
        $agent = $st->fetch();
    } catch (Exception $e) {
        return array(false, 'تعذر قراءة الوكيل');
    }
    if (!$agent) {
        return array(false, 'الوكيل غير موجود');
    }
    $mid = isset($agent['sas_manager_id']) ? (int) $agent['sas_manager_id'] : 0;
    if ($mid <= 0) {
        return array(false, 'الوكيل غير مربوط بمدير ساس');
    }

    $okN = 0;
    $failN = 0;
    $usernames = array();
    try {
        $tid = isset($agent['tenant_id']) ? (int) $agent['tenant_id'] : (function_exists('current_tenant_id') ? current_tenant_id() : 1);
        $q = $pdo->prepare(
            'SELECT username FROM sas_users_cache
             WHERE parent_id = :m AND enabled = 1' . ($tid > 0 ? ' AND tenant_id = ' . (int) $tid : '') . '
             LIMIT 500'
        );
        $q->execute(array(':m' => $mid));
        $usernames = $q->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        $usernames = array();
    }

    foreach ($usernames as $u) {
        $u = trim((string) $u);
        if ($u === '') {
            continue;
        }
        list($okDis, $msgDis) = sas_write_user($pdo, $config, 'sas_enable', $u, array('enabled' => '0'));
        if ($okDis) {
            $okN++;
        } else {
            $failN++;
        }
        usleep(80000);
    }

    if (function_exists('activity_log')) {
        try {
            activity_log(
                $pdo,
                0,
                'admin_user',
                $agentUserId,
                'agent_sas_disable',
                'تعطيل ساس وكيل ' . $agent['display_name'] . ' — نجح ' . $okN . ' / فشل ' . $failN,
                'actor=' . (int) $actorUserId
            );
        } catch (Exception $e) {
        }
    }

    $msg = 'تم تعطيل ' . $okN . ' يوزر على الساس';
    if ($failN > 0) {
        $msg .= ' (فشل ' . $failN . ')';
    }
    if ($okN === 0 && $failN === 0) {
        return array(false, 'ماكو يوزرات مفعّلة تحت هذا المدير بالكاش');
    }
    return array($okN > 0, $msg);
}

/**
 * تذكير واتساب بتسديد كروت الوكيل (جزئي/متأخر)
 * @return array(bool, string)
 */
function card_agent_payment_remind($pdo, $config, $agentUserId, $lang = 'ar')
{
    $agentUserId = (int) $agentUserId;
    $isEn = ($lang === 'en');
    if ($agentUserId <= 0) {
        return array(false, $isEn ? 'Agent required' : 'الوكيل مطلوب');
    }
    $remaining = card_agent_remaining_balance($pdo, $agentUserId);
    if ($remaining <= 0) {
        return array(false, $isEn ? 'No remaining balance' : 'ماكو رصيد متبقٍ');
    }
    $agent = function_exists('get_admin_user') ? get_admin_user($pdo, $agentUserId) : null;
    if (!$agent) {
        return array(false, $isEn ? 'Agent not found' : 'الوكيل غير موجود');
    }
    $phone = '';
    if (!empty($agent['phone'])) {
        $phone = trim((string) $agent['phone']);
    }
    if ($phone === '') {
        return array(false, $isEn ? 'Set agent phone first' : 'أضف رقم هاتف الوكيل أولاً');
    }
    $name = !empty($agent['display_name']) ? $agent['display_name'] : $agent['username'];
    $currency = isset($config['currency']) ? $config['currency'] : 'IQD';
    $amt = function_exists('money_format_iqd')
        ? money_format_iqd($remaining, $currency)
        : (string) (int) $remaining;
    $msg = $isEn
        ? ('Hello ' . $name . ', please settle remaining card balance: ' . $amt)
        : ('السلام عليكم ' . $name . ' يرجى تسديد متبقي كروت بقيمة ' . $amt);
    if (!function_exists('whatsapp_send')) {
        return array(false, $isEn ? 'WhatsApp not available' : 'واتساب غير متاح');
    }
    $waSession = function_exists('whatsapp_session_id') ? whatsapp_session_id() : '';
    if ($waSession === '' || $waSession === 'default') {
        $waSession = function_exists('whatsapp_agency_sender_session')
            ? whatsapp_agency_sender_session($pdo, $agent)
            : '';
    }
    if ($waSession === '' || $waSession === 'default') {
        return array(false, $isEn ? 'Link this agency WhatsApp first' : 'اربط واتساب هذه الوكالة أولاً');
    }
    $senderId = function_exists('whatsapp_session_user_id') ? whatsapp_session_user_id($waSession) : 0;
    if ($senderId <= 0 && function_exists('current_admin')) {
        $meRemind = current_admin();
        $senderId = $meRemind ? (int) $meRemind['id'] : 0;
    }
    if (!function_exists('whatsapp_agent_notice_allowed') || !whatsapp_agent_notice_allowed($pdo, $senderId, $agentUserId)) {
        return array(false, $isEn ? 'This number is not set to message this agent' : 'هذا الرقم مو مخصص لإشعار هذا الوكيل');
    }
    $result = whatsapp_send($config, $phone, $msg, 'card_debt_remind', $waSession);
    $ok = is_array($result) ? !empty($result['success']) : (bool) $result;
    return array($ok, $ok
        ? ($isEn ? 'Reminder sent' : 'تم إرسال التذكير')
        : ($isEn ? 'Send failed' : 'فشل الإرسال'));
}

/**
 * تذكير جماعي لوكلاء لديهم متبقي كروت (للجدول الدوري)
 * @return array
 */
function run_card_debt_reminders($pdo, $config, $limit = 40)
{
    ensure_card_accounting_tables($pdo);
    $limit = max(1, min(200, (int) $limit));
    $out = array('checked' => 0, 'sent' => 0, 'failed' => 0);
    if (empty($GLOBALS['card_debt_remind_manual'])) {
        return $out;
    }
    try {
        $rows = $pdo->query(
            'SELECT t.to_agent_id AS agent_id,
                    COALESCE(SUM(t.qty * t.agent_price),0) AS sale_total
             FROM agent_card_transfers t
             GROUP BY t.to_agent_id
             HAVING sale_total > 0
             LIMIT ' . $limit
        )->fetchAll();
    } catch (Exception $e) {
        return $out;
    }
    $lang = isset($GLOBALS['lang']) ? $GLOBALS['lang'] : 'ar';
    foreach ($rows as $r) {
        $aid = (int) $r['agent_id'];
        if ($aid <= 0) {
            continue;
        }
        $out['checked']++;
        $remaining = card_agent_remaining_balance($pdo, $aid);
        if ($remaining <= 0) {
            continue;
        }
        list($ok) = card_agent_payment_remind($pdo, $config, $aid, $lang);
        if ($ok) {
            $out['sent']++;
        } else {
            $out['failed']++;
        }
        usleep(120000);
    }
    return $out;
}

function account_price_row_charge($row)
{
    if (!is_array($row)) {
        return 0.0;
    }
    $sub = isset($row['subagent_price']) ? (float) $row['subagent_price'] : 0;
    $agent = isset($row['agent_price']) ? (float) $row['agent_price'] : 0;
    $wholesale = isset($row['wholesale_price']) ? (float) $row['wholesale_price'] : 0;
    if ($sub > $agent && $sub > $wholesale) {
        return $sub;
    }
    if ($agent > 0) {
        return $agent;
    }
    if ($sub > 0) {
        return $sub;
    }
    return $wholesale > 0 ? $wholesale : 0.0;
}

function account_price_boss_map($pdo)
{
    static $map = null;
    if (is_array($map)) {
        return $map;
    }
    $map = array();
    if (!$pdo) {
        return $map;
    }
    try {
        $rows = $pdo->query(
            'SELECT id, reports_to_user_id FROM admin_users
             WHERE role IN ("admin", "agent", "group_manager")'
        )->fetchAll();
    } catch (Exception $e) {
        return $map;
    }
    foreach ($rows as $row) {
        $id = isset($row['id']) ? (int) $row['id'] : 0;
        if ($id <= 0) {
            continue;
        }
        $rep = isset($row['reports_to_user_id']) ? (int) $row['reports_to_user_id'] : 0;
        if ($rep > 0 && $rep !== $id) {
            $map[$id] = $rep;
        } elseif (function_exists('account_user_boss_id')) {
            $map[$id] = (int) account_user_boss_id($pdo, $id);
        } else {
            $map[$id] = 0;
        }
    }
    return $map;
}

function account_price_descendant_ids($pdo, $rootId)
{
    $rootId = (int) $rootId;
    $out = array();
    if ($rootId <= 0 || !$pdo) {
        return $out;
    }
    $bossMap = account_price_boss_map($pdo);
    foreach ($bossMap as $id => $unusedBoss) {
        $id = (int) $id;
        if ($id <= 0 || $id === $rootId) {
            continue;
        }
        $cur = $id;
        $seen = array();
        for ($hop = 0; $hop < 24; $hop++) {
            if (isset($seen[$cur])) {
                break;
            }
            $seen[$cur] = true;
            $boss = isset($bossMap[$cur]) ? (int) $bossMap[$cur] : 0;
            if ($boss === $rootId) {
                $out[] = $id;
                break;
            }
            if ($boss <= 0 || $boss === $cur) {
                break;
            }
            $cur = $boss;
        }
    }
    return $out;
}

function account_price_follow_value($oldVal, $was, $price)
{
    $oldVal = (float) $oldVal;
    $was = (float) $was;
    $price = (float) $price;
    if ($price <= 0) {
        return $oldVal > 0 ? $oldVal : 0.0;
    }
    if ($oldVal <= 0) {
        return $price;
    }
    if ($was > 0 && abs($oldVal - $was) < 0.009) {
        return $price;
    }
    if ($oldVal < $price) {
        return $price;
    }
    return $oldVal;
}

function account_price_parent_floor($pdo, $userId, $profileName, $profileId)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo || !function_exists('account_user_boss_id')) {
        return 0.0;
    }
    $boss = (int) account_user_boss_id($pdo, $userId);
    if ($boss <= 0 || !function_exists('agent_card_price_get')) {
        return 0.0;
    }
    $row = agent_card_price_get($pdo, $boss, (int) $profileId, (string) $profileName);
    return account_price_row_charge($row);
}

function account_price_parent_retail($pdo, $userId, $profileName, $profileId)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !$pdo || !function_exists('account_user_boss_id')) {
        return 0.0;
    }
    $boss = (int) account_user_boss_id($pdo, $userId);
    if ($boss <= 0 || !function_exists('agent_card_price_get')) {
        return 0.0;
    }
    $row = agent_card_price_get($pdo, $boss, (int) $profileId, (string) $profileName);
    if (!is_array($row) || !isset($row['retail_price'])) {
        return 0.0;
    }
    $retail = (float) $row['retail_price'];
    return $retail > 0 ? $retail : 0.0;
}

function account_price_copy_same_down($pdo, $rootId, $lines)
{
    $rootId = (int) $rootId;
    if ($rootId <= 0 || !$pdo || !is_array($lines)) {
        return 0;
    }
    $ids = account_price_descendant_ids($pdo, $rootId);
    if (!$ids) {
        return 0;
    }
    $clean = array();
    foreach ($lines as $line) {
        if (!is_array($line)) {
            continue;
        }
        $name = isset($line['name']) ? trim((string) $line['name']) : '';
        $price = isset($line['price']) ? (float) $line['price'] : 0;
        if ($name === '' || $price <= 0) {
            continue;
        }
        $retail = isset($line['retail']) ? (float) $line['retail'] : 0;
        if ($retail < $price) {
            $retail = $price;
        }
        $clean[] = array(
            'pid' => isset($line['pid']) ? (int) $line['pid'] : 0,
            'name' => $name,
            'key' => strtolower($name),
            'price' => $price,
            'was' => isset($line['was']) ? (float) $line['was'] : 0,
            'retail' => $retail,
            'was_retail' => isset($line['was_retail']) ? (float) $line['was_retail'] : 0,
        );
    }
    if (!$clean) {
        return 0;
    }
    $idList = array();
    foreach ($ids as $uid) {
        $uid = (int) $uid;
        if ($uid > 0) {
            $idList[$uid] = $uid;
        }
    }
    if (!$idList) {
        return 0;
    }
    $in = implode(',', $idList);
    $tenantOf = array();
    try {
        foreach ($pdo->query('SELECT id, tenant_id FROM admin_users WHERE id IN (' . $in . ')') as $tr) {
            $tenantOf[(int) $tr['id']] = (int) $tr['tenant_id'];
        }
    } catch (Exception $eTen) {
        $tenantOf = array();
    }
    $have = array();
    try {
        foreach ($pdo->query(
            'SELECT agent_user_id, profile_id, profile_name, wholesale_price, agent_price, retail_price, subagent_price
             FROM agent_card_prices WHERE agent_user_id IN (' . $in . ')'
        ) as $pr) {
            $uid = (int) $pr['agent_user_id'];
            $key = strtolower(trim((string) $pr['profile_name']));
            if ($uid <= 0 || $key === '') {
                continue;
            }
            if (!isset($have[$uid])) {
                $have[$uid] = array();
            }
            $have[$uid][$key] = $pr;
        }
    } catch (Exception $eHave) {
        $have = array();
    }
    $sql = 'INSERT INTO agent_card_prices
            (tenant_id, agent_user_id, profile_id, profile_name, wholesale_price, agent_price, retail_price, subagent_price, updated_at)
         VALUES (:tid, :a, :p, :n, :w, :ap, :rp, :sp, NOW())
         ON DUPLICATE KEY UPDATE
            wholesale_price = VALUES(wholesale_price),
            agent_price = VALUES(agent_price),
            retail_price = VALUES(retail_price),
            subagent_price = VALUES(subagent_price),
            updated_at = NOW()';
    try {
        $st = $pdo->prepare($sql);
    } catch (Exception $ePrep) {
        return 0;
    }
    $nUsers = 0;
    $ownTx = false;
    try {
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $ownTx = true;
        }
    } catch (Exception $eTx) {
        $ownTx = false;
    }
    foreach ($idList as $uid) {
        $wrote = false;
        $tid = isset($tenantOf[$uid]) && (int) $tenantOf[$uid] > 0 ? (int) $tenantOf[$uid] : 1;
        foreach ($clean as $line) {
            $old = (isset($have[$uid]) && isset($have[$uid][$line['key']])) ? $have[$uid][$line['key']] : null;
            $pid = $line['pid'];
            if ($pid <= 0 && $old && isset($old['profile_id'])) {
                $pid = (int) $old['profile_id'];
            }
            $oldA = $old && isset($old['agent_price']) ? (float) $old['agent_price'] : 0;
            $oldR = $old && isset($old['retail_price']) ? (float) $old['retail_price'] : 0;
            $oldS = $old && isset($old['subagent_price']) ? (float) $old['subagent_price'] : 0;
            $newA = account_price_follow_value($oldA, $line['was'], $line['price']);
            $newS = account_price_follow_value($oldS, $line['was'], $line['price']);
            $newR = account_price_follow_value($oldR, $line['was_retail'], $line['retail']);
            if ($newR < $line['price']) {
                $newR = $line['price'];
            }
            if ($newR < $line['retail']) {
                $newR = $line['retail'];
            }
            try {
                $st->execute(array(
                    ':tid' => $tid,
                    ':a' => $uid,
                    ':p' => $pid,
                    ':n' => $line['name'],
                    ':w' => $line['price'],
                    ':ap' => $newA,
                    ':rp' => $newR,
                    ':sp' => $newS,
                ));
                $wrote = true;
            } catch (Exception $eSave) {
            }
        }
        if ($wrote) {
            $nUsers++;
        }
    }
    if ($ownTx) {
        try {
            $pdo->commit();
        } catch (Exception $eCommit) {
            try {
                $pdo->rollBack();
            } catch (Exception $eRb) {
            }
            return 0;
        }
    }
    return $nUsers;
}
