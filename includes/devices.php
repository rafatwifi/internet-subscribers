<?php

/**
 * أجهزة الشبكة: جرد، مراقبة، ربط بالماك، استيراد/نقل.
 */

function devices_system_is_on($settings = null)
{
    if ($settings === null) {
        $settings = function_exists('settings_load') ? settings_load() : array();
    }
    if (!is_array($settings)) {
        return true;
    }
    if (!array_key_exists('devices_system_enabled', $settings)) {
        return true;
    }
    return !empty($settings['devices_system_enabled']);
}

function devices_types()
{
    return array(
        'mimosa' => array('ar' => 'Mimosa', 'en' => 'Mimosa'),
        'ubiquiti' => array('ar' => 'Ubiquiti', 'en' => 'Ubiquiti'),
        'mikrotik' => array('ar' => 'Mikrotik', 'en' => 'Mikrotik'),
    );
}

function devices_canonical_type($type)
{
    $type = strtolower(trim((string) $type));
    if (in_array($type, array('powerbeam', 'litebeam', 'nanostation', 'ubiquiti'), true)) {
        return 'ubiquiti';
    }
    if ($type === 'mimosa' || $type === 'mikrotik') {
        return $type;
    }
    return '';
}

function devices_roles()
{
    return array(
        'switch' => array('ar' => 'سويتش', 'en' => 'Switch'),
        'ap' => array('ar' => 'مرسلة / AP', 'en' => 'Access point'),
        'link' => array('ar' => 'لنك', 'en' => 'Link'),
    );
}

function devices_statuses()
{
    return array(
        'ok' => array('ar' => 'سليم', 'en' => 'OK'),
        'full_load' => array('ar' => 'فول لود', 'en' => 'Full load'),
        'timeout' => array('ar' => 'تايم أوت', 'en' => 'Timeout'),
        'offline' => array('ar' => 'طافي', 'en' => 'Offline'),
        'unknown' => array('ar' => 'غير معروف', 'en' => 'Unknown'),
    );
}

function devices_type_label($id, $useLang = null)
{
    if ($useLang === null) {
        global $lang;
        $useLang = isset($lang) ? $lang : 'ar';
    }
    $all = devices_types();
    $canon = devices_canonical_type($id);
    if ($canon !== '' && isset($all[$canon])) {
        $id = $canon;
    }
    if (!isset($all[$id])) {
        return (string) $id;
    }
    return ($useLang === 'en') ? $all[$id]['en'] : $all[$id]['ar'];
}

function devices_role_label($id, $useLang = null)
{
    if ($useLang === null) {
        global $lang;
        $useLang = isset($lang) ? $lang : 'ar';
    }
    $all = devices_roles();
    if (!isset($all[$id])) {
        return (string) $id;
    }
    return ($useLang === 'en') ? $all[$id]['en'] : $all[$id]['ar'];
}

function devices_topo_kinds()
{
    return array(
        'gateway' => array('ar' => 'كيتوي', 'en' => 'Gateway'),
        'hub' => array('ar' => 'هب', 'en' => 'Hub'),
        'switch' => array('ar' => 'سويج', 'en' => 'Switch'),
        'link' => array('ar' => 'لنك', 'en' => 'Link'),
    );
}

function devices_topo_get($pdo)
{
    $out = array('kind' => 'switch', 'link_id' => 0, 'label' => 'سويج');
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    if (!$pdo || $tid <= 0) {
        return $out;
    }
    if (function_exists('tenants_ensure_column')) {
        tenants_ensure_column($pdo, 'tenants', 'devices_topo_kind', "VARCHAR(20) NOT NULL DEFAULT 'switch'");
        tenants_ensure_column($pdo, 'tenants', 'devices_topo_link', 'INT UNSIGNED NOT NULL DEFAULT 0');
    }
    try {
        $st = $pdo->prepare('SELECT devices_topo_kind, devices_topo_link FROM tenants WHERE id = :id LIMIT 1');
        $st->execute(array(':id' => $tid));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $kind = isset($row['devices_topo_kind']) ? (string) $row['devices_topo_kind'] : 'switch';
            $kinds = devices_topo_kinds();
            if (!isset($kinds[$kind])) {
                $kind = 'switch';
            }
            $out['kind'] = $kind;
            $out['link_id'] = isset($row['devices_topo_link']) ? (int) $row['devices_topo_link'] : 0;
            $out['label'] = $kinds[$kind]['ar'];
        }
    } catch (Exception $e) {
    }
    return $out;
}

function devices_topo_save($pdo, $kind, $linkId)
{
    $kinds = devices_topo_kinds();
    $kind = (string) $kind;
    if (!isset($kinds[$kind])) {
        $kind = 'switch';
    }
    $linkId = (int) $linkId;
    if ($kind !== 'link') {
        $linkId = 0;
    }
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    if (!$pdo || $tid <= 0) {
        return false;
    }
    devices_topo_get($pdo);
    try {
        $prev = devices_topo_get($pdo);
        $pdo->prepare('UPDATE tenants SET devices_topo_kind = :k, devices_topo_link = :l WHERE id = :id')
            ->execute(array(':k' => $kind, ':l' => $linkId, ':id' => $tid));
        $prevLink = isset($prev['link_id']) ? (int) $prev['link_id'] : 0;
        if ($kind === 'link' && $linkId > 0) {
            $pdo->prepare('UPDATE network_devices SET uplink_id = :l WHERE tenant_id = :t AND id <> :l2 AND (uplink_id = 0 OR uplink_id = :old)')
                ->execute(array(':l' => $linkId, ':t' => $tid, ':l2' => $linkId, ':old' => $prevLink));
        } elseif ($prevLink > 0) {
            $pdo->prepare('UPDATE network_devices SET uplink_id = 0 WHERE tenant_id = :t AND uplink_id = :old')
                ->execute(array(':t' => $tid, ':old' => $prevLink));
        }
        return true;
    } catch (Exception $e) {
        return false;
    }
}

function devices_status_label($id, $useLang = null)
{
    if ($useLang === null) {
        global $lang;
        $useLang = isset($lang) ? $lang : 'ar';
    }
    $all = devices_statuses();
    if (!isset($all[$id])) {
        return (string) $id;
    }
    return ($useLang === 'en') ? $all[$id]['en'] : $all[$id]['ar'];
}

function devices_login_label($val, $useLang = null)
{
    if ($useLang === null) {
        global $lang;
        $useLang = isset($lang) ? $lang : 'ar';
    }
    if ($val === null || $val === '') {
        return $useLang === 'en' ? 'Not checked' : 'ما انفحص';
    }
    if ((int) $val === 1) {
        return $useLang === 'en' ? 'Logged in' : 'تم الدخول';
    }
    return $useLang === 'en' ? 'Login failed' : 'فشل الدخول';
}

function devices_poll_flash_extra($row, $meta, $isEn)
{
    $parts = array();
    $ping = null;
    if (is_array($meta) && array_key_exists('ping_ms', $meta)) {
        $ping = $meta['ping_ms'];
    } elseif (is_array($row) && array_key_exists('ping_ms', $row)) {
        $ping = $row['ping_ms'];
    }
    if ($ping !== null && $ping !== '') {
        $parts[] = ($isEn ? 'ping ' : 'بنق ') . round((float) $ping, 1) . ' ms';
    } else {
        $parts[] = $isEn ? 'no ping' : 'ماكو بنق';
    }
    $login = null;
    if (is_array($meta) && array_key_exists('login_ok', $meta)) {
        $login = $meta['login_ok'];
    } elseif (is_array($row) && array_key_exists('login_ok', $row)) {
        $login = $row['login_ok'];
    }
    if ($login !== null && $login !== '') {
        if ((int) $login === 1) {
            $parts[] = $isEn ? 'login OK' : 'دخول ناجح';
        } else {
            $err = '';
            if (is_array($meta) && !empty($meta['error'])) {
                $err = (string) $meta['error'];
            } elseif (is_array($row) && !empty($row['last_error'])) {
                $err = (string) $row['last_error'];
            }
            if ($err === 'rest_disabled' || $err === 'api_unreachable') {
                $parts[] = $isEn ? 'reachable · API/REST closed' : 'حي · API/REST مطفي';
            } else {
                $parts[] = $isEn ? 'login failed' : 'فشل الدخول';
            }
        }
    }
    $staN = 0;
    if (is_array($meta) && !empty($meta['stations']) && is_array($meta['stations'])) {
        $staN = count($meta['stations']);
    } elseif (is_array($row) && !empty($row['station_macs'])) {
        $staN = count(devices_normalize_stations(json_decode($row['station_macs'], true)));
    }
    if ($staN > 0) {
        $parts[] = ($isEn ? 'stations ' : 'محطات ') . $staN;
    }
    if (!$parts) {
        return '';
    }
    return ' · ' . implode(' · ', $parts);
}

function ensure_network_devices_schema($pdo)
{
    if (!$pdo) {
        return;
    }
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS network_devices (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT UNSIGNED NOT NULL,
                agent_user_id INT UNSIGNED NULL DEFAULT NULL,
                name VARCHAR(160) NOT NULL DEFAULT "",
                device_type VARCHAR(40) NOT NULL DEFAULT "nanostation",
                device_role VARCHAR(20) NOT NULL DEFAULT "ap",
                mgmt_ip VARCHAR(45) NOT NULL DEFAULT "",
                username VARCHAR(120) NOT NULL DEFAULT "",
                password VARCHAR(255) NOT NULL DEFAULT "",
                mac VARCHAR(32) NULL DEFAULT NULL,
                notes VARCHAR(255) NOT NULL DEFAULT "",
                status VARCHAR(20) NOT NULL DEFAULT "unknown",
                last_seen_at DATETIME NULL DEFAULT NULL,
                last_error VARCHAR(255) NULL DEFAULT NULL,
                signal_dbm DECIMAL(8,2) NULL DEFAULT NULL,
                noise_dbm DECIMAL(8,2) NULL DEFAULT NULL,
                load_pct DECIMAL(8,2) NULL DEFAULT NULL,
                tx_rate VARCHAR(40) NULL DEFAULT NULL,
                rx_rate VARCHAR(40) NULL DEFAULT NULL,
                freq_mhz DECIMAL(10,2) NULL DEFAULT NULL,
                best_freq_mhz DECIMAL(10,2) NULL DEFAULT NULL,
                station_macs TEXT NULL,
                polled_at DATETIME NULL DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NULL DEFAULT NULL,
                INDEX idx_nd_tenant (tenant_id),
                INDEX idx_nd_agent (agent_user_id),
                INDEX idx_nd_mac (mac),
                INDEX idx_nd_status (status),
                INDEX idx_nd_ip (mgmt_ip)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    } catch (Exception $e) {
    }
    devices_add_column($pdo, 'network_devices', 'ping_ms', 'ALTER TABLE network_devices ADD COLUMN ping_ms DECIMAL(10,1) NULL DEFAULT NULL AFTER status');
    devices_add_column($pdo, 'network_devices', 'login_ok', 'ALTER TABLE network_devices ADD COLUMN login_ok TINYINT(1) NULL DEFAULT NULL AFTER ping_ms');
    devices_add_column($pdo, 'network_devices', 'mgmt_port', 'ALTER TABLE network_devices ADD COLUMN mgmt_port INT UNSIGNED NOT NULL DEFAULT 0 AFTER mgmt_ip');
    devices_add_column($pdo, 'network_devices', 'site', 'ALTER TABLE network_devices ADD COLUMN site VARCHAR(120) NOT NULL DEFAULT "" AFTER name');
    devices_add_column($pdo, 'network_devices', 'live_snap', 'ALTER TABLE network_devices ADD COLUMN live_snap TEXT NULL DEFAULT NULL AFTER station_macs');
    devices_add_column($pdo, 'network_devices', 'uplink_id', 'ALTER TABLE network_devices ADD COLUMN uplink_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER site');
    if (function_exists('tenants_ensure_column')) {
        tenants_ensure_column($pdo, 'tenants', 'devices_topo_kind', "VARCHAR(20) NOT NULL DEFAULT 'switch'");
        tenants_ensure_column($pdo, 'tenants', 'devices_topo_link', 'INT UNSIGNED NOT NULL DEFAULT 0');
    }
    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS network_device_clients (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT UNSIGNED NOT NULL,
                device_id INT UNSIGNED NOT NULL,
                mac VARCHAR(32) NOT NULL,
                sta_name VARCHAR(160) NOT NULL DEFAULT "",
                signal_dbm DECIMAL(8,2) NULL DEFAULT NULL,
                ccq DECIMAL(6,1) NULL DEFAULT NULL,
                sinr DECIMAL(6,1) NULL DEFAULT NULL,
                tx_rate VARCHAR(40) NOT NULL DEFAULT "",
                rx_rate VARCHAR(40) NOT NULL DEFAULT "",
                uptime_txt VARCHAR(40) NOT NULL DEFAULT "",
                online TINYINT(1) NOT NULL DEFAULT 0,
                last_seen_at DATETIME NULL DEFAULT NULL,
                UNIQUE KEY uq_ndc_mac (device_id, mac),
                INDEX idx_ndc_tenant (tenant_id),
                INDEX idx_ndc_online (device_id, online)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    } catch (Exception $e) {
    }
    devices_add_column($pdo, 'network_device_clients', 'tx_rate', 'ALTER TABLE network_device_clients ADD COLUMN tx_rate VARCHAR(40) NOT NULL DEFAULT "" AFTER sinr');
    devices_add_column($pdo, 'network_device_clients', 'rx_rate', 'ALTER TABLE network_device_clients ADD COLUMN rx_rate VARCHAR(40) NOT NULL DEFAULT "" AFTER tx_rate');
    devices_add_column($pdo, 'network_device_clients', 'signal_remote_dbm', 'ALTER TABLE network_device_clients ADD COLUMN signal_remote_dbm DECIMAL(8,2) NULL DEFAULT NULL AFTER signal_dbm');
    devices_add_column($pdo, 'network_device_clients', 'uptime_sec', 'ALTER TABLE network_device_clients ADD COLUMN uptime_sec INT UNSIGNED NULL DEFAULT NULL AFTER uptime_txt');
    devices_add_column($pdo, 'network_device_clients', 'latency_ms', 'ALTER TABLE network_device_clients ADD COLUMN latency_ms DECIMAL(8,1) NULL DEFAULT NULL AFTER uptime_sec');
    try {
        $pdo->exec("UPDATE network_devices SET device_type = 'ubiquiti' WHERE device_type IN ('nanostation','powerbeam','litebeam')");
    } catch (Exception $e) {
    }
}

function devices_port($device)
{
    $p = (is_array($device) && isset($device['mgmt_port'])) ? (int) $device['mgmt_port'] : 0;
    if ($p > 0 && $p < 65536) {
        return $p;
    }
    $type = devices_canonical_type(isset($device['device_type']) ? $device['device_type'] : '');
    if ($type === 'ubiquiti') {
        return 443;
    }
    return 80;
}

function devices_host($device)
{
    $ip = trim((string) (isset($device['mgmt_ip']) ? $device['mgmt_ip'] : ''));
    $port = devices_port($device);
    $type = devices_canonical_type(isset($device['device_type']) ? $device['device_type'] : '');
    $https = ($type === 'ubiquiti' && $port === 443) || $port === 443;
    $scheme = $https ? 'https' : 'http';
    $showPort = !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80));
    return $scheme . '://' . $ip . ($showPort ? (':' . $port) : '');
}

function devices_add_column($pdo, $table, $column, $ddl)
{
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $table);
    $column = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $column);
    if ($table === '' || $column === '' || !$pdo) {
        return;
    }
    try {
        $col = $pdo->query('SHOW COLUMNS FROM ' . $table . ' LIKE ' . $pdo->quote($column))->fetch();
        if (!$col) {
            $pdo->exec($ddl);
        }
    } catch (Exception $e) {
    }
}

function devices_normalize_mac($mac)
{
    $mac = strtoupper(trim((string) $mac));
    $mac = preg_replace('/[^0-9A-F]/', '', $mac);
    if (strlen($mac) !== 12) {
        return '';
    }
    return implode(':', str_split($mac, 2));
}

function devices_mac_fold($mac)
{
    return strtolower(preg_replace('/[^0-9a-f]/i', '', (string) $mac));
}

function devices_agent_scope_sql($alias = 'd')
{
    $a = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $alias);
    if ($a === '') {
        $a = 'd';
    }
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    if ($tid <= 0) {
        $tid = 1;
    }
    $sql = ' AND ' . $a . '.tenant_id = ' . $tid;
    if (function_exists('is_super_admin_user') && is_super_admin_user()
        && !(function_exists('is_impersonating') && is_impersonating())) {
        return '';
    }
    if (function_exists('is_agent_user') && is_agent_user() && function_exists('current_admin')) {
        $me = current_admin();
        $id = $me ? (int) $me['id'] : 0;
        $ids = array();
        if ($id > 0) {
            $ids[] = $id;
        }
        if ($id > 0 && isset($GLOBALS['pdo'])) {
            try {
                $stKids = $GLOBALS['pdo']->prepare('SELECT id FROM admin_users WHERE reports_to_user_id = :id');
                $stKids->execute(array(':id' => $id));
                foreach ($stKids->fetchAll(PDO::FETCH_COLUMN) as $kid) {
                    $ids[] = (int) $kid;
                }
            } catch (Exception $e) {
            }
        }
        if ($ids) {
            $sql .= ' AND ' . $a . '.agent_user_id IN (' . implode(',', array_map('intval', $ids)) . ')';
        }
    } elseif (function_exists('is_group_manager_user') && is_group_manager_user() && function_exists('group_manager_team_ids') && isset($GLOBALS['pdo'])) {
        $ids = group_manager_team_ids($GLOBALS['pdo']);
        if ($ids) {
            $sql .= ' AND (' . $a . '.agent_user_id IN (' . implode(',', array_map('intval', $ids)) . ') OR ' . $a . '.agent_user_id IS NULL)';
        }
    }
    return $sql;
}

function devices_can_access($pdo, $row)
{
    if (!$row || !is_array($row)) {
        return false;
    }
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    if ((int) $row['tenant_id'] !== $tid
        && !(function_exists('is_super_admin_user') && is_super_admin_user() && !(function_exists('is_impersonating') && is_impersonating()))) {
        return false;
    }
    if (function_exists('is_agent_user') && is_agent_user() && function_exists('current_admin')) {
        $me = current_admin();
        $id = $me ? (int) $me['id'] : 0;
        $aid = isset($row['agent_user_id']) ? (int) $row['agent_user_id'] : 0;
        if ($aid === $id) {
            return true;
        }
        if ($id > 0 && $aid > 0) {
            try {
                $st = $pdo->prepare('SELECT reports_to_user_id FROM admin_users WHERE id = :id LIMIT 1');
                $st->execute(array(':id' => $aid));
                return (int) $st->fetchColumn() === $id;
            } catch (Exception $e) {
            }
        }
        return false;
    }
    if (function_exists('is_group_manager_user') && is_group_manager_user() && function_exists('group_manager_team_ids')) {
        $ids = group_manager_team_ids($pdo);
        $aid = isset($row['agent_user_id']) ? (int) $row['agent_user_id'] : 0;
        return $aid <= 0 || in_array($aid, $ids, true);
    }
    return true;
}

function devices_get($pdo, $id)
{
    ensure_network_devices_schema($pdo);
    $id = (int) $id;
    if ($id <= 0) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM network_devices WHERE id = :id LIMIT 1');
    $st->execute(array(':id' => $id));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || !devices_can_access($pdo, $row)) {
        return null;
    }
    return $row;
}

function devices_list($pdo, $filters = array())
{
    ensure_network_devices_schema($pdo);
    $where = '1=1' . devices_agent_scope_sql('d');
    $params = array();
    $q = isset($filters['q']) ? trim((string) $filters['q']) : '';
    if ($q !== '') {
        $where .= ' AND (d.name LIKE :q OR d.site LIKE :q OR d.mgmt_ip LIKE :q OR d.mac LIKE :q OR d.notes LIKE :q'
            . ' OR d.id IN (SELECT device_id FROM network_device_clients WHERE sta_name LIKE :q OR mac LIKE :q))';
        $params[':q'] = '%' . $q . '%';
    }
    if (!empty($filters['type'])) {
        $where .= ' AND d.device_type = :type';
        $params[':type'] = (string) $filters['type'];
    }
    if (!empty($filters['role'])) {
        $where .= ' AND d.device_role = :role';
        $params[':role'] = (string) $filters['role'];
    }
    if (!empty($filters['status'])) {
        $where .= ' AND d.status = :status';
        $params[':status'] = (string) $filters['status'];
    }
    if (isset($filters['agent']) && $filters['agent'] !== '' && $filters['agent'] !== null) {
        $where .= ' AND d.agent_user_id = :agent';
        $params[':agent'] = (int) $filters['agent'];
    }
    $sql = 'SELECT d.*, a.username AS agent_username, a.display_name AS agent_display
            FROM network_devices d
            LEFT JOIN admin_users a ON a.id = d.agent_user_id
            WHERE ' . $where . '
            ORDER BY (d.site = "") ASC, d.site ASC, d.name ASC, d.id ASC';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    return is_array($rows) ? $rows : array();
}

function devices_count_by_status($pdo)
{
    ensure_network_devices_schema($pdo);
    $out = array('ok' => 0, 'full_load' => 0, 'timeout' => 0, 'offline' => 0, 'unknown' => 0, 'total' => 0);
    $sql = 'SELECT status, COUNT(*) AS c FROM network_devices d WHERE 1=1' . devices_agent_scope_sql('d') . ' GROUP BY status';
    try {
        foreach ($pdo->query($sql) as $r) {
            $s = isset($r['status']) ? (string) $r['status'] : 'unknown';
            $c = (int) $r['c'];
            if (!isset($out[$s])) {
                $out[$s] = 0;
            }
            $out[$s] += $c;
            $out['total'] += $c;
        }
    } catch (Exception $e) {
    }
    return $out;
}

function devices_validate_fields($fields)
{
    $types = devices_types();
    $roles = devices_roles();
    $type = isset($fields['device_type']) ? (string) $fields['device_type'] : '';
    $role = isset($fields['device_role']) ? (string) $fields['device_role'] : '';
    $ip = isset($fields['mgmt_ip']) ? trim((string) $fields['mgmt_ip']) : '';
    $name = isset($fields['name']) ? trim((string) $fields['name']) : '';
    if ($name === '') {
        return array(false, 'name');
    }
    if (!isset($types[$type])) {
        return array(false, 'type');
    }
    if (!isset($roles[$role])) {
        return array(false, 'role');
    }
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
        return array(false, 'ip');
    }
    return array(true, '');
}

function devices_save($pdo, $id, $fields)
{
    ensure_network_devices_schema($pdo);
    list($ok, $err) = devices_validate_fields($fields);
    if (!$ok) {
        return array(false, $err, 0);
    }
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    $mac = devices_normalize_mac(isset($fields['mac']) ? $fields['mac'] : '');
    $agentId = isset($fields['agent_user_id']) ? (int) $fields['agent_user_id'] : 0;
    if ($agentId <= 0 && function_exists('is_agent_user') && is_agent_user() && function_exists('current_admin')) {
        $me = current_admin();
        $agentId = $me ? (int) $me['id'] : 0;
    }
    if ($agentId <= 0) {
        $agentId = null;
    }
    $now = date('Y-m-d H:i:s');
    $params = array(
        ':name' => trim((string) $fields['name']),
        ':site' => isset($fields['site']) ? trim((string) $fields['site']) : '',
        ':device_type' => (string) $fields['device_type'],
        ':device_role' => (string) $fields['device_role'],
        ':mgmt_ip' => trim((string) $fields['mgmt_ip']),
        ':mgmt_port' => (isset($fields['mgmt_port']) && (int) $fields['mgmt_port'] > 0 && (int) $fields['mgmt_port'] < 65536) ? (int) $fields['mgmt_port'] : 0,
        ':username' => ((string) $fields['device_type'] === 'mimosa')
            ? ''
            : (isset($fields['username']) ? trim((string) $fields['username']) : ''),
        ':notes' => isset($fields['notes']) ? trim((string) $fields['notes']) : '',
        ':agent_user_id' => $agentId,
        ':uplink_id' => isset($fields['uplink_id']) ? max(0, (int) $fields['uplink_id']) : 0,
    );
    $id = (int) $id;
    if (!empty($params[':uplink_id']) && (int) $params[':uplink_id'] === $id) {
        $params[':uplink_id'] = 0;
    }
    if ($id > 0) {
        $cur = devices_get($pdo, $id);
        if (!$cur) {
            return array(false, 'missing', 0);
        }
        $pass = isset($fields['password']) ? (string) $fields['password'] : '';
        if ($pass === '') {
            $pass = isset($cur['password']) ? (string) $cur['password'] : '';
        }
        $params[':password'] = $pass;
        $params[':id'] = $id;
        $params[':updated_at'] = $now;
        // الماك ما يُطلب يدوياً — يبقى من فحص المرسلة (station list)
        $pdo->prepare(
            'UPDATE network_devices SET
                name = :name, site = :site, uplink_id = :uplink_id, device_type = :device_type, device_role = :device_role,
                mgmt_ip = :mgmt_ip, mgmt_port = :mgmt_port, username = :username, password = :password,
                notes = :notes, agent_user_id = :agent_user_id,
                updated_at = :updated_at
             WHERE id = :id'
        )->execute($params);
        return array(true, '', $id);
    }
    $params[':mac'] = $mac !== '' ? $mac : null;
    $params[':password'] = isset($fields['password']) ? (string) $fields['password'] : '';
    $params[':tenant_id'] = $tid;
    $params[':created_at'] = $now;
    $pdo->prepare(
        'INSERT INTO network_devices
            (tenant_id, agent_user_id, name, site, uplink_id, device_type, device_role, mgmt_ip, mgmt_port, username, password, mac, notes, status, created_at)
         VALUES
            (:tenant_id, :agent_user_id, :name, :site, :uplink_id, :device_type, :device_role, :mgmt_ip, :mgmt_port, :username, :password, :mac, :notes, "unknown", :created_at)'
    )->execute($params);
    return array(true, '', (int) $pdo->lastInsertId());
}

function devices_delete($pdo, $id)
{
    $row = devices_get($pdo, $id);
    if (!$row) {
        return false;
    }
    $pdo->prepare('DELETE FROM network_devices WHERE id = :id')->execute(array(':id' => (int) $id));
    return true;
}

function devices_transfer($pdo, $id, $toAgentId)
{
    $row = devices_get($pdo, $id);
    if (!$row) {
        return false;
    }
    $toAgentId = (int) $toAgentId;
    if ($toAgentId <= 0) {
        return false;
    }
    $tid = (int) $row['tenant_id'];
    $chk = $pdo->prepare('SELECT id FROM admin_users WHERE id = :id AND tenant_id = :t LIMIT 1');
    $chk->execute(array(':id' => $toAgentId, ':t' => $tid));
    if (!$chk->fetchColumn()) {
        return false;
    }
    $pdo->prepare(
        'UPDATE network_devices SET agent_user_id = :a, updated_at = :u WHERE id = :id'
    )->execute(array(
        ':a' => $toAgentId,
        ':u' => date('Y-m-d H:i:s'),
        ':id' => (int) $id,
    ));
    return true;
}

function devices_agent_picker($agents, $selectedId, $isEn)
{
    $selectedId = (int) $selectedId;
    $none = $isEn ? '— none —' : '— بدون —';
    $chosen = $none;
    $agentBtns = '';
    $agencyBtns = '';
    foreach ($agents as $ag) {
        $id = (int) $ag['id'];
        $name = trim((string) $ag['display_name']);
        if ($name === '') {
            $name = (string) $ag['username'];
        }
        $user = isset($ag['username']) ? (string) $ag['username'] : '';
        $off = isset($ag['is_active']) && !(int) $ag['is_active'];
        $label = $name;
        if ($user !== '' && strcasecmp($name, $user) !== 0) {
            $label .= ' — ' . $user;
        }
        if ($off) {
            $label .= $isEn ? ' (off)' : ' (متوقف)';
        }
        if ($id === $selectedId) {
            $chosen = $label;
        }
        $kind = (isset($ag['kind']) && $ag['kind'] === 'agency') ? 'agency' : 'agent';
        $btn = '<button type="button" data-id="' . $id . '" data-kind="' . $kind . '" data-label="' . e($label) . '" data-find="' . e($name . ' ' . $user) . '"'
            . ($id === $selectedId ? ' class="is-on"' : '') . '>'
            . '<span>' . e($name) . ($off ? e($isEn ? ' (off)' : ' (متوقف)') : '') . '</span>';
        if ($user !== '' && strcasecmp($name, $user) !== 0) {
            $btn .= '<small class="ltr">' . e($user) . '</small>';
        }
        $btn .= '</button>';
        if ($kind === 'agency') {
            $agencyBtns .= $btn;
        } else {
            $agentBtns .= $btn;
        }
    }
    $html = '<div class="dev-agent">'
        . '<input type="hidden" name="agent_user_id" value="' . $selectedId . '">'
        . '<button type="button" class="dev-agent-btn"><span>' . e($chosen) . '</span></button>'
        . '<div class="dev-agent-pop" hidden>'
        . '<input type="search" class="dev-agent-q" placeholder="' . e($isEn ? 'Search' : 'بحث') . '" autocomplete="off">'
        . '<div class="dev-agent-list">'
        . '<button type="button" data-id="0" data-kind="none" data-label="' . e($none) . '" data-find="' . e($none) . '"'
        . ($selectedId === 0 ? ' class="is-on"' : '') . '>' . e($none) . '</button>';
    if ($agentBtns !== '') {
        $html .= '<div class="dev-agent-h" data-h="agent">' . e($isEn ? 'Agents' : 'الوكلاء') . '</div>' . $agentBtns;
    }
    if ($agencyBtns !== '') {
        $html .= '<div class="dev-agent-h" data-h="agency">' . e($isEn ? 'Agencies' : 'الوكالات') . '</div>' . $agencyBtns;
    }
    $html .= '</div></div></div>';
    return $html;
}

function devices_sas_agencies_for_select($pdo, $tid, $seen)
{
    $tid = (int) $tid;
    $file = dirname(__DIR__) . '/storage/cache/sas_managers_t' . $tid . '.json';
    if ($tid <= 0 || !is_file($file)) {
        return array();
    }
    $list = json_decode((string) @file_get_contents($file), true);
    if (!is_array($list) || !$list) {
        return array();
    }
    $me = function_exists('current_admin') ? current_admin() : null;
    $myId = $me ? (int) $me['id'] : 0;
    $skip = array();
    if ($me) {
        if (!empty($me['username'])) {
            $skip[strtolower(trim((string) $me['username']))] = true;
        }
        if (!empty($me['display_name'])) {
            $skip[strtolower(trim((string) $me['display_name']))] = true;
        }
    }
    try {
        $tn = $pdo->prepare('SELECT sas_username, name FROM tenants WHERE id = :id LIMIT 1');
        $tn->execute(array(':id' => $tid));
        $trow = $tn->fetch(PDO::FETCH_ASSOC);
        if ($trow) {
            if (!empty($trow['sas_username'])) {
                $skip[strtolower(trim((string) $trow['sas_username']))] = true;
            }
            if (!empty($trow['name'])) {
                $skip[strtolower(trim((string) $trow['name']))] = true;
            }
        }
    } catch (Exception $e) {
    }
    try {
        $all = $pdo->query(
            'SELECT id, username, display_name, role, is_active, tenant_id, sas_manager_id
             FROM admin_users ORDER BY id ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        try {
            $all = $pdo->query(
                'SELECT id, username, display_name, role, is_active, tenant_id
                 FROM admin_users ORDER BY id ASC'
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e2) {
            return array();
        }
    }
    $bySas = array();
    $byUser = array();
    $byDisp = array();
    foreach ($all as $u) {
        $uid = (int) $u['id'];
        if (!empty($u['sas_manager_id']) && !isset($bySas[(int) $u['sas_manager_id']])) {
            $bySas[(int) $u['sas_manager_id']] = $u;
        }
        $uk = strtolower(trim((string) $u['username']));
        if ($uk !== '' && !isset($byUser[$uk])) {
            $byUser[$uk] = $u;
        }
        $dk = strtolower(trim((string) $u['display_name']));
        if ($dk !== '' && !isset($byDisp[$dk])) {
            $byDisp[$dk] = $u;
        }
        if ($uid === $myId) {
            $seen[$uid] = true;
        }
    }
    $out = array();
    foreach ($list as $m) {
        if (!is_array($m)) {
            continue;
        }
        $sid = isset($m['id']) ? (int) $m['id'] : 0;
        $name = isset($m['name']) ? trim((string) $m['name']) : '';
        $key = strtolower($name);
        if ($sid <= 0 || $name === '' || $name[0] === '#' || isset($skip[$key])) {
            continue;
        }
        $hit = null;
        if (isset($bySas[$sid])) {
            $hit = $bySas[$sid];
        } elseif (isset($byUser[$key])) {
            $hit = $byUser[$key];
        } elseif (isset($byDisp[$key])) {
            $hit = $byDisp[$key];
        }
        if (!$hit && function_exists('create_admin_user')) {
            $username = preg_replace('/[^A-Za-z0-9._@\-]/', '', $name);
            if (strlen($username) > 60) {
                $username = substr($username, 0, 60);
            }
            if (strlen($username) >= 2 && !isset($byUser[strtolower($username)])) {
                $pass = substr(md5(uniqid((string) $sid, true)), 0, 12);
                $res = 'fail';
                try {
                    $res = create_admin_user($pdo, $username, $name, $pass, 'agent');
                } catch (Exception $e) {
                    $res = 'fail';
                }
                $newId = ($res === 'ok') ? (int) $pdo->lastInsertId() : 0;
                if ($newId <= 0) {
                    try {
                        $ex = $pdo->prepare('SELECT id FROM admin_users WHERE username = :u LIMIT 1');
                        $ex->execute(array(':u' => $username));
                        $newId = (int) $ex->fetchColumn();
                    } catch (Exception $e) {
                        $newId = 0;
                    }
                }
                if ($newId > 0) {
                    try {
                        $pdo->prepare('UPDATE admin_users SET sas_manager_id = :m WHERE id = :id AND (sas_manager_id IS NULL OR sas_manager_id = 0)')
                            ->execute(array(':m' => $sid, ':id' => $newId));
                    } catch (Exception $e) {
                    }
                    $hit = array(
                        'id' => $newId,
                        'username' => $username,
                        'display_name' => $name,
                        'role' => 'agent',
                        'is_active' => 1,
                        'tenant_id' => $tid,
                        'sas_manager_id' => $sid,
                    );
                    $byUser[strtolower($username)] = $hit;
                    $bySas[$sid] = $hit;
                }
            }
        }
        if (!$hit) {
            continue;
        }
        $hid = (int) $hit['id'];
        if ($hid <= 0 || isset($seen[$hid]) || $hid === $myId) {
            continue;
        }
        $hit['kind'] = 'agency';
        $out[] = $hit;
        $seen[$hid] = true;
    }
    return $out;
}

function devices_agents_for_select($pdo)
{
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    $rows = array();
    try {
        $st = $pdo->prepare(
            'SELECT id, username, display_name, role, is_active, tenant_id FROM admin_users
             WHERE tenant_id = :t AND role IN ("agent", "group_manager")
             ORDER BY is_active DESC, display_name, username'
        );
        $st->execute(array(':t' => $tid));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $rows = array();
    }
    if (!is_array($rows)) {
        $rows = array();
    }
    if (function_exists('is_agent_user') && is_agent_user() && function_exists('current_admin')) {
        $me = current_admin();
        $mid = $me ? (int) $me['id'] : 0;
        $out = array();
        foreach ($rows as $r) {
            if ((int) $r['id'] === $mid) {
                $r['kind'] = 'agent';
                $out[] = $r;
            }
        }
        return $out;
    }
    if (function_exists('is_group_manager_user') && is_group_manager_user() && function_exists('group_manager_team_ids')) {
        $ids = group_manager_team_ids($pdo);
        $out = array();
        foreach ($rows as $r) {
            if (in_array((int) $r['id'], $ids, true)) {
                $r['kind'] = 'agent';
                $out[] = $r;
            }
        }
        return $out;
    }
    $seen = array();
    $out = array();
    foreach ($rows as $r) {
        $r['kind'] = 'agent';
        $out[] = $r;
        $seen[(int) $r['id']] = true;
    }
    if (function_exists('is_admin_user') && is_admin_user()) {
        foreach (devices_sas_agencies_for_select($pdo, $tid, $seen) as $r) {
            $out[] = $r;
            $seen[(int) $r['id']] = true;
        }
        if (function_exists('portal_agencies_under_current')) {
            foreach (portal_agencies_under_current($pdo, '') as $r) {
                $id = (int) $r['id'];
                if ($id <= 0 || isset($seen[$id])) {
                    continue;
                }
                $r['kind'] = 'agency';
                $out[] = $r;
                $seen[$id] = true;
            }
        }
    }
    usort($out, function ($a, $b) {
        $ka = (isset($a['kind']) && $a['kind'] === 'agency') ? 1 : 0;
        $kb = (isset($b['kind']) && $b['kind'] === 'agency') ? 1 : 0;
        if ($ka !== $kb) {
            return $ka - $kb;
        }
        $aa = isset($a['is_active']) ? (int) $a['is_active'] : 1;
        $bb = isset($b['is_active']) ? (int) $b['is_active'] : 1;
        if ($aa !== $bb) {
            return $bb - $aa;
        }
        $na = trim((string) (isset($a['display_name']) ? $a['display_name'] : ''));
        $nb = trim((string) (isset($b['display_name']) ? $b['display_name'] : ''));
        if ($na === '') {
            $na = (string) $a['username'];
        }
        if ($nb === '') {
            $nb = (string) $b['username'];
        }
        return strcasecmp($na, $nb);
    });
    return $out;
}

function devices_export_csv($pdo, $filters = array())
{
    $rows = devices_list($pdo, $filters);
    $fh = fopen('php://temp', 'r+');
    fputcsv($fh, array(
        'name', 'device_type', 'device_role', 'mgmt_ip', 'username', 'password', 'mac', 'notes', 'agent_user_id', 'status',
        'signal_dbm', 'noise_dbm', 'load_pct', 'tx_rate', 'rx_rate', 'freq_mhz', 'best_freq_mhz',
    ));
    foreach ($rows as $r) {
        fputcsv($fh, array(
            $r['name'], $r['device_type'], $r['device_role'], $r['mgmt_ip'], $r['username'], $r['password'],
            $r['mac'], $r['notes'], $r['agent_user_id'], $r['status'],
            $r['signal_dbm'], $r['noise_dbm'], $r['load_pct'], $r['tx_rate'], $r['rx_rate'], $r['freq_mhz'], $r['best_freq_mhz'],
        ));
    }
    rewind($fh);
    $csv = stream_get_contents($fh);
    fclose($fh);
    return $csv;
}

function devices_import_csv($pdo, $csvText)
{
    $lines = preg_split('/\r\n|\r|\n/', (string) $csvText);
    if (!$lines) {
        return array(0, 0, 'empty');
    }
    $header = null;
    $ok = 0;
    $fail = 0;
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $cols = str_getcsv($line);
        if ($header === null) {
            $header = array();
            foreach ($cols as $i => $h) {
                $header[strtolower(trim((string) $h))] = $i;
            }
            if (!isset($header['name']) || !isset($header['mgmt_ip'])) {
                return array(0, 0, 'header');
            }
            continue;
        }
        $get = function ($key) use ($cols, $header) {
            if (!isset($header[$key])) {
                return '';
            }
            $i = (int) $header[$key];
            return isset($cols[$i]) ? trim((string) $cols[$i]) : '';
        };
        $fields = array(
            'name' => $get('name'),
            'device_type' => $get('device_type') !== '' ? $get('device_type') : 'nanostation',
            'device_role' => $get('device_role') !== '' ? $get('device_role') : 'ap',
            'mgmt_ip' => $get('mgmt_ip'),
            'username' => $get('username'),
            'password' => $get('password'),
            'mac' => $get('mac'),
            'notes' => $get('notes'),
            'agent_user_id' => $get('agent_user_id') !== '' ? (int) $get('agent_user_id') : 0,
        );
        list($saved) = devices_save($pdo, 0, $fields);
        if ($saved) {
            $ok++;
        } else {
            $fail++;
        }
    }
    return array($ok, $fail, '');
}

function devices_http_request($url, $opts = array())
{
    $timeout = isset($opts['timeout']) ? (float) $opts['timeout'] : 4;
    $method = isset($opts['method']) ? strtoupper((string) $opts['method']) : 'GET';
    $body = isset($opts['body']) ? $opts['body'] : null;
    $headers = isset($opts['headers']) && is_array($opts['headers']) ? $opts['headers'] : array();
    $user = isset($opts['user']) ? (string) $opts['user'] : '';
    $pass = isset($opts['pass']) ? (string) $opts['pass'] : '';
    $cookie = isset($opts['cookie']) ? (string) $opts['cookie'] : '';
    $useAuth = !empty($opts['auth']) || $user !== '' || (isset($opts['pass_only']) && $opts['pass_only'] && $pass !== '');
    if (!function_exists('curl_init')) {
        return array('ok' => false, 'code' => 0, 'body' => '', 'error' => 'curl', 'cookie' => '', 'ms' => null);
    }
    $follow = !isset($opts['follow']) || !empty($opts['follow']);
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, $follow ? true : false);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, max(1, (int) $timeout));
    curl_setopt($ch, CURLOPT_TIMEOUT, max(2, (int) ceil($timeout)));
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_USERAGENT, 'ISP-Portal-Devices/1.0');
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
    } elseif ($method !== 'GET') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
    }
    if ($useAuth) {
        curl_setopt($ch, CURLOPT_USERPWD, $user . ':' . $pass);
        curl_setopt($ch, CURLOPT_HTTPAUTH, !empty($opts['auth_basic']) ? CURLAUTH_BASIC : CURLAUTH_ANY);
    }
    if ($cookie !== '') {
        $headers[] = 'Cookie: ' . $cookie;
    }
    if ($headers) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }
    $t0 = microtime(true);
    $raw = curl_exec($ch);
    $ms = round((microtime(true) - $t0) * 1000, 1);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $err = curl_error($ch);
    curl_close($ch);
    $hdr = '';
    $resp = '';
    if (is_string($raw)) {
        $hdr = substr($raw, 0, $headerSize);
        $resp = substr($raw, $headerSize);
    }
    $cookieOut = '';
    if ($hdr !== '' && preg_match_all('/^Set-Cookie:\s*([^;\r\n]+)/mi', $hdr, $mm)) {
        $cookieOut = implode('; ', $mm[1]);
    }
    return array(
        'ok' => ($raw !== false && $code >= 200 && $code < 400),
        'code' => $code,
        'body' => is_string($resp) ? $resp : '',
        'error' => $err,
        'cookie' => $cookieOut,
        'headers_raw' => $hdr,
        'ms' => $ms,
    );
}

/**
 * بنق من البوابة إلى آيبي الجهاز — يرجع ملي ثانية أو null.
 */
function devices_ping_ms($ip)
{
    $ip = trim((string) $ip);
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
        return null;
    }
    if (function_exists('system_icmp_ping_ms')) {
        $p = system_icmp_ping_ms($ip, 2);
        if (is_array($p) && !empty($p['ok']) && isset($p['ms']) && $p['ms'] !== null) {
            return round((float) $p['ms'], 1);
        }
    }
    if (function_exists('sas_icmp_many')) {
        $map = sas_icmp_many(array($ip));
        if (isset($map[$ip]) && $map[$ip] !== null && $map[$ip] !== false && $map[$ip] !== '') {
            return round((float) $map[$ip], 1);
        }
    }
    $ports = array(443, 80, 22);
    foreach ($ports as $port) {
        $errno = 0;
        $errstr = '';
        $t0 = microtime(true);
        $fp = @fsockopen($ip, $port, $errno, $errstr, 1.5);
        if (is_resource($fp)) {
            fclose($fp);
            return round((microtime(true) - $t0) * 1000, 1);
        }
    }
    return null;
}

function devices_ping_status($ip)
{
    $ms = devices_ping_ms($ip);
    if ($ms === null) {
        return 'offline';
    }
    if ((float) $ms > 900) {
        return 'timeout';
    }
    return 'ok';
}

function devices_cache_dir()
{
    $dir = dirname(__DIR__) . '/storage/cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function devices_ubnt_cookie_path($ip)
{
    return devices_cache_dir() . '/ubntck_' . md5((string) $ip) . '.json';
}

function devices_ubnt_cookie_load($ip)
{
    $path = devices_ubnt_cookie_path($ip);
    if (!is_file($path)) {
        return '';
    }
    $raw = @file_get_contents($path);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($j) || empty($j['cookie']) || empty($j['at'])) {
        return '';
    }
    if ((time() - (int) $j['at']) > 900) {
        return '';
    }
    return (string) $j['cookie'];
}

function devices_ubnt_cookie_save($ip, $cookie, $base = '')
{
    $cookie = trim((string) $cookie);
    if ($cookie === '') {
        return;
    }
    $payload = json_encode(array(
        'cookie' => $cookie,
        'base' => (string) $base,
        'at' => time(),
    ));
    if ($payload) {
        @file_put_contents(devices_ubnt_cookie_path($ip), $payload, LOCK_EX);
    }
}

function devices_ubnt_cookie_base($ip)
{
    $path = devices_ubnt_cookie_path($ip);
    if (!is_file($path)) {
        return '';
    }
    $raw = @file_get_contents($path);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($j) || empty($j['base'])) {
        return '';
    }
    return (string) $j['base'];
}

function devices_poll_lock_handle($id)
{
    $path = devices_cache_dir() . '/devpoll_' . (int) $id . '.lock';
    $fp = @fopen($path, 'c');
    if (!$fp) {
        return null;
    }
    if (!flock($fp, LOCK_EX | LOCK_NB)) {
        fclose($fp);
        return false;
    }
    return $fp;
}

function devices_poll_unlock($fp)
{
    if (is_resource($fp)) {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function devices_poll_cached_result($device)
{
    $status = (is_array($device) && isset($device['status']) && $device['status'] !== '')
        ? (string) $device['status']
        : 'unknown';
    $meta = array(
        'skipped' => 1,
        'ping_ms' => (is_array($device) && isset($device['ping_ms'])) ? $device['ping_ms'] : null,
        'login_ok' => (is_array($device) && array_key_exists('login_ok', $device)) ? $device['login_ok'] : null,
        'stations' => array(),
        'error' => (is_array($device) && isset($device['last_error'])) ? $device['last_error'] : null,
    );
    if (is_array($device) && !empty($device['live_snap'])) {
        $snap = json_decode((string) $device['live_snap'], true);
        if (is_array($snap)) {
            $meta['live'] = $snap;
        }
    }
    return array(true, $status, $meta);
}

function devices_ubiquiti_login($base, $user, $pass)
{
    $base = rtrim((string) $base, '/');
    $user = trim((string) $user);
    $pass = (string) $pass;
    if ($user === '') {
        $user = 'ubnt';
    }
    static $httpsHop = 0;
    // AirOS: لا نتابع التحويلات حتى ما نضيع Set-Cookie
    $seed = devices_http_request($base . '/', array(
        'timeout' => 2,
        'follow' => false,
    ));
    $seedCode = isset($seed['code']) ? (int) $seed['code'] : 0;
    // الجهاز ما رد أصلاً — لا تحرق ثواني على محاولات لوجين
    if ($seedCode <= 0) {
        return array('ok' => false, 'cookie' => '', 'base' => $base, 'reject' => 0);
    }
    // كثير أجهزة AirOS: HTTP 302 → https://IP/… — لازم ندخل على HTTPS مو نعدّه رفض باسورد
    $seedLoc = '';
    if (!empty($seed['headers_raw']) && preg_match('/^Location:\s*([^\r\n]+)/mi', (string) $seed['headers_raw'], $sm)) {
        $seedLoc = trim($sm[1]);
    }
    if ($httpsHop < 1 && $seedLoc !== '' && preg_match('#^https://#i', $seedLoc)
        && preg_match('#^https://([^/]+)#i', $seedLoc, $hm)) {
        $host = $hm[1];
        $curHost = preg_replace('#^https?://#i', '', $base);
        if (strcasecmp($host, $curHost) === 0 || strcasecmp($host, explode(':', $curHost)[0]) === 0) {
            $httpsHop++;
            $res = devices_ubiquiti_login('https://' . $host, $user, $pass);
            $httpsHop--;
            return $res;
        }
    }
    $seedCookie = !empty($seed['cookie']) ? (string) $seed['cookie'] : '';
    if ($seedCookie !== '' && $seedLoc !== '' && strpos(strtolower($seedLoc), 'cookiechecker') !== false) {
        $hop = devices_http_request($base . (strpos($seedLoc, '/') === 0 ? $seedLoc : '/' . $seedLoc), array(
            'timeout' => 3,
            'follow' => false,
            'cookie' => $seedCookie,
        ));
        if (!empty($hop['cookie'])) {
            $seedCookie = (string) $hop['cookie'];
        }
    }
    $boundary = '----IspUbnt' . mt_rand(10000, 99999);
    $multi = '';
    foreach (array('username' => $user, 'password' => $pass, 'uri' => '/index.cgi') as $fk => $fv) {
        $multi .= '--' . $boundary . "\r\n";
        $multi .= 'Content-Disposition: form-data; name="' . $fk . "\"\r\n\r\n";
        $multi .= $fv . "\r\n";
    }
    $multi .= '--' . $boundary . "--\r\n";
    // AirOS يعرض النموذج multipart و uri=/index.cgi. بعدها المسار القديم ثم api/auth
    $tries = array(
        array(
            'path' => '/login.cgi',
            'body' => $multi,
            'headers' => array('Content-Type: multipart/form-data; boundary=' . $boundary),
        ),
        array(
            'path' => '/login.cgi',
            'body' => http_build_query(array('username' => $user, 'password' => $pass, 'uri' => '/index.cgi')),
            'headers' => array('Content-Type: application/x-www-form-urlencoded'),
        ),
        array(
            'path' => '/api/auth',
            'body' => json_encode(array('username' => $user, 'password' => $pass)),
            'headers' => array('Content-Type: application/json', 'Accept: application/json'),
        ),
    );
    $sawDevice = (!empty($seed['code']) && (int) $seed['code'] > 0);
    $reject = false;
    foreach ($tries as $try) {
        $opts = array(
            'method' => 'POST',
            'body' => $try['body'],
            'headers' => array_merge($try['headers'], array('Referer: ' . $base . '/login.cgi')),
            'timeout' => 4,
            'follow' => false,
        );
        if ($seedCookie !== '') {
            $opts['cookie'] = $seedCookie;
        }
        $r = devices_http_request($base . $try['path'], $opts);
        $cookie = !empty($r['cookie']) ? (string) $r['cookie'] : '';
        if ($cookie === '') {
            $cookie = $seedCookie;
        } elseif ($seedCookie !== '' && stripos($cookie, 'AIROS_') === false && stripos($seedCookie, 'AIROS_') !== false) {
            $cookie = $seedCookie . '; ' . $cookie;
        }
        $code = isset($r['code']) ? (int) $r['code'] : 0;
        if ($code > 0) {
            $sawDevice = true;
        }
        $loc = '';
        if (!empty($r['headers_raw']) && preg_match('/^Location:\s*([^\r\n]+)/mi', (string) $r['headers_raw'], $lm)) {
            $loc = strtolower(trim($lm[1]));
        }
        $hasSession = ($cookie !== '' && (stripos($cookie, 'AIROS_') !== false || stripos($cookie, 'session') !== false));
        if ($code < 200 || $code >= 400) {
            continue;
        }
        $bodyLow = strtolower(isset($r['body']) ? (string) $r['body'] : '');
        $loginPage = ($bodyLow !== '' && (strpos($bodyLow, '<title>login</title>') !== false
            || strpos($bodyLow, 'name="password"') !== false
            || strpos($bodyLow, "name='password'") !== false));
        if ($loc !== '' && strpos($loc, 'login') !== false) {
            $reject = true;
            continue;
        }
        if ($loginPage) {
            $reject = true;
            continue;
        }
        // 302 إلى / أو index.cgi أو status = دخل. cookiechecker مو نجاح
        if ($code >= 300 && $loc !== '' && strpos($loc, 'cookiechecker') === false) {
            return array('ok' => true, 'cookie' => $cookie, 'base' => $base);
        }
        if ($try['path'] === '/login.cgi') {
            if ($hasSession && $loc === '' && !$loginPage && $code >= 300) {
                return array('ok' => true, 'cookie' => $cookie, 'base' => $base);
            }
            continue;
        }
        $apiBody = isset($r['body']) ? (string) $r['body'] : '';
        if (($code === 200 && $apiBody !== '' && $apiBody[0] === '{')
            || strpos($loc, 'index') !== false
            || strpos($loc, 'status') !== false
        ) {
            return array('ok' => true, 'cookie' => $cookie, 'base' => $base);
        }
    }
    return array(
        'ok' => false,
        'cookie' => '',
        'base' => $base,
        'reject' => ($reject || $sawDevice) ? 1 : 0,
    );
}

function devices_ubiquiti_host_uptime($j)
{
    if (!is_array($j)) {
        return null;
    }
    if (function_exists('cpe_uptime_sec')) {
        $sec = cpe_uptime_sec($j);
        if ($sec !== null) {
            return (int) $sec;
        }
    }
    if (isset($j['host']) && is_array($j['host']) && isset($j['host']['uptime']) && is_numeric($j['host']['uptime'])) {
        return (int) $j['host']['uptime'];
    }
    if (isset($j['uptime']) && is_numeric($j['uptime'])) {
        return (int) $j['uptime'];
    }
    return null;
}

function devices_ubiquiti_reply_is_login($r)
{
    $loc = '';
    if (!empty($r['headers_raw']) && preg_match('/^Location:\s*([^\r\n]+)/mi', (string) $r['headers_raw'], $lm)) {
        $loc = strtolower(trim($lm[1]));
    }
    if ($loc !== '' && strpos($loc, 'login') !== false) {
        return true;
    }
    $body = strtolower(isset($r['body']) ? (string) $r['body'] : '');
    if ($body === '') {
        return false;
    }
    if (strpos($body, '<title>login</title>') !== false) {
        return true;
    }
    if (strpos($body, 'name="password"') !== false || strpos($body, "name='password'") !== false) {
        return true;
    }
    return false;
}

function devices_ubiquiti_reboot_accepted($r)
{
    if (devices_ubiquiti_reply_is_login($r)) {
        return false;
    }
    $code = isset($r['code']) ? (int) $r['code'] : 0;
    if ($code === 401 || $code === 403 || $code === 404) {
        return false;
    }
    $err = strtolower(isset($r['error']) ? (string) $r['error'] : '');
    if ($code === 0 && $err !== '' && (
        strpos($err, 'reset') !== false
        || strpos($err, 'empty reply') !== false
        || strpos($err, 'timed out') !== false
        || strpos($err, 'timeout') !== false
        || strpos($err, 'closed') !== false
    )) {
        return true;
    }
    if ($code === 204 || $code === 202) {
        return true;
    }
    $body = strtolower(isset($r['body']) ? (string) $r['body'] : '');
    if ($body !== '' && (
        strpos($body, 'rebooting') !== false
        || strpos($body, 'going down') !== false
        || strpos($body, 'system is rebooting') !== false
    )) {
        return true;
    }
    return false;
}

function devices_ubiquiti_reboot($base, $user, $pass, $cookie = '')
{
    $base = rtrim((string) $base, '/');
    if ($base === '' || !function_exists('devices_http_request')) {
        return array('ok' => false, 'error' => 'no_base');
    }
    $cookie = (string) $cookie;
    if ($cookie === '') {
        $auth = devices_ubiquiti_login($base, $user, $pass);
        if (empty($auth['ok'])) {
            return array('ok' => false, 'error' => 'auth');
        }
        $cookie = !empty($auth['cookie']) ? (string) $auth['cookie'] : '';
        if (!empty($auth['base'])) {
            $base = rtrim((string) $auth['base'], '/');
        }
    }
    $before = devices_ubiquiti_status($base, $user, $pass, $cookie);
    $beforeUp = devices_ubiquiti_host_uptime($before);
    $tries = array(
        array('path' => '/reboot.cgi', 'body' => 'reboot=Reboot', 'headers' => array('Content-Type: application/x-www-form-urlencoded')),
        array('path' => '/reboot.cgi', 'body' => http_build_query(array('reboot' => 'yes')), 'headers' => array('Content-Type: application/x-www-form-urlencoded')),
        array('path' => '/api/system/reboot', 'body' => '{}', 'headers' => array('Content-Type: application/json', 'Accept: application/json')),
        array('path' => '/api/system.reboot', 'body' => '{}', 'headers' => array('Content-Type: application/json', 'Accept: application/json')),
    );
    foreach ($tries as $try) {
        $opts = array(
            'method' => 'POST',
            'body' => $try['body'],
            'headers' => array_merge($try['headers'], array('Referer: ' . $base . '/index.cgi')),
            'timeout' => 5,
            'follow' => false,
        );
        if ($cookie !== '') {
            $opts['cookie'] = $cookie;
        }
        $r = devices_http_request($base . $try['path'], $opts);
        $code = isset($r['code']) ? (int) $r['code'] : 0;
        $body = trim(isset($r['body']) ? (string) $r['body'] : '');
        $worthCheck = devices_ubiquiti_reboot_accepted($r) || ($code === 200 && $body === '');
        if (!$worthCheck) {
            continue;
        }
        $gone = false;
        $i = 0;
        while ($i < 2) {
            sleep(3);
            $after = devices_ubiquiti_status($base, $user, $pass, $cookie);
            $afterUp = devices_ubiquiti_host_uptime($after);
            if (!is_array($after) || $afterUp === null) {
                $gone = true;
                break;
            }
            if ($beforeUp !== null && ($afterUp + 20) < $beforeUp) {
                $gone = true;
                break;
            }
            $i++;
        }
        if ($gone) {
            return array('ok' => true, 'base' => $base);
        }
    }
    return array('ok' => false, 'error' => 'still_up');
}

function devices_ubiquiti_status($base, $user, $pass, $cookie)
{
    // مع كوكي الجلسة: لا ترسل Basic Auth — بعض أجهزة AirOS ترفض المزج وترجع فشل وهمي
    $attempts = array();
    if (trim((string) $cookie) !== '') {
        $attempts[] = array(
            'timeout' => 3,
            'cookie' => (string) $cookie,
            'headers' => array('Accept: application/json'),
        );
    }
    $attempts[] = array(
        'user' => $user,
        'pass' => $pass,
        'timeout' => 3,
        'cookie' => (string) $cookie,
        'headers' => array('Accept: application/json'),
    );
    foreach (array('/status.cgi', '/api/status') as $path) {
        foreach ($attempts as $opts) {
            $st = devices_http_request(rtrim($base, '/') . $path, $opts);
            if (!empty($st['ok']) && $st['body'] !== '' && isset($st['body'][0]) && $st['body'][0] === '{') {
                $j = json_decode($st['body'], true);
                if (is_array($j)) {
                    return $j;
                }
            }
        }
    }
    return null;
}

function devices_poll_ubiquiti($device)
{
    $ip = trim((string) $device['mgmt_ip']);
    $user = trim((string) $device['username']);
    $pass = (string) $device['password'];
    if ($user === '') {
        $user = 'ubnt';
    }
    $base = devices_host($device);
    $cachedBase = devices_ubnt_cookie_base($ip);
    if ($cachedBase !== '') {
        $base = $cachedBase;
    }
    $cookie = devices_ubnt_cookie_load($ip);
    $j = null;
    if ($cookie !== '') {
        $j = devices_ubiquiti_status($base, $user, $pass, $cookie);
    }
    if (!is_array($j)) {
        $auth = devices_ubiquiti_login($base, $user, $pass);
        if (empty($auth['ok'])) {
            $alt = (strpos($base, 'https://') === 0)
                ? ('http://' . $ip)
                : ('https://' . $ip);
            $auth = devices_ubiquiti_login($alt, $user, $pass);
            if (!empty($auth['ok'])) {
                $base = $alt;
            }
        }
        $cookie = !empty($auth['cookie']) ? (string) $auth['cookie'] : '';
        $j = devices_ubiquiti_status($base, $user, $pass, $cookie);
        if (is_array($j) && $cookie !== '') {
            devices_ubnt_cookie_save($ip, $cookie, $base);
        }
    }
    $st = array('ok' => is_array($j), 'body' => is_array($j) ? json_encode($j) : '');
    if (empty($st['ok']) || $st['body'] === '') {
        return array('ok' => false, 'login_ok' => 0, 'error' => 'auth_or_status');
    }
    $j = json_decode($st['body'], true);
    if (!is_array($j)) {
        return array('ok' => false, 'login_ok' => 1, 'error' => 'bad_json');
    }
    $signal = null;
    $noise = null;
    $tx = null;
    $rx = null;
    $freq = null;
    $load = null;
    $stations = array();
    if (isset($j['wireless']['signal'])) {
        $signal = devices_norm_dbm($j['wireless']['signal'], false);
    } elseif (isset($j['signal'])) {
        $signal = devices_norm_dbm($j['signal'], false);
    }
    $noiseBags = array();
    if (isset($j['wireless']) && is_array($j['wireless'])) {
        $noiseBags[] = $j['wireless'];
    }
    $noiseBags[] = $j;
    foreach ($noiseBags as $nBag) {
        if ($noise !== null) {
            break;
        }
        foreach (array('noisefloor', 'noisef', 'noise_floor', 'noise', 'nf') as $nk) {
            if (isset($nBag[$nk])) {
                $noise = devices_norm_dbm($nBag[$nk], true);
                if ($noise !== null) {
                    break;
                }
            }
        }
    }
    if ($noise === null && $signal !== null) {
        $snrTry = null;
        foreach (array($j['wireless'], $j) as $bag) {
            if (!is_array($bag)) {
                continue;
            }
            foreach (array('snr', 'cinr', 'signal_to_noise') as $sk) {
                if (isset($bag[$sk]) && is_numeric($bag[$sk]) && (float) $bag[$sk] > 0 && (float) $bag[$sk] < 80) {
                    $snrTry = (float) $bag[$sk];
                    break 2;
                }
            }
        }
        if ($snrTry !== null) {
            $noise = devices_norm_dbm($signal - $snrTry, true);
        }
    }
    if ($noise !== null && $signal !== null && $noise > $signal) {
        // انقلب النويز مع الإشارة — صحّحه
        $tmp = $noise;
        $noise = devices_norm_dbm($signal - 25, true);
        if ($noise === null) {
            $noise = $signal - 25;
        }
        unset($tmp);
    }
    if (isset($j['wireless']['txrate'])) {
        $tx = (string) $j['wireless']['txrate'];
    }
    if (isset($j['wireless']['rxrate'])) {
        $rx = (string) $j['wireless']['rxrate'];
    }
    $acBw = 20;
    if (isset($j['wireless']['chanbw']) && is_numeric($j['wireless']['chanbw'])) {
        $acBw = (int) $j['wireless']['chanbw'];
    }
    if (($tx === null || $tx === '') && isset($j['wireless']['tx_idx'])) {
        $tx = devices_phy_rate_from_idx(
            $j['wireless']['tx_idx'],
            isset($j['wireless']['tx_nss']) ? $j['wireless']['tx_nss'] : 1,
            $acBw
        );
    }
    if (($rx === null || $rx === '') && isset($j['wireless']['rx_idx'])) {
        $rx = devices_phy_rate_from_idx(
            $j['wireless']['rx_idx'],
            isset($j['wireless']['rx_nss']) ? $j['wireless']['rx_nss'] : 1,
            $acBw
        );
    }
    if (isset($j['wireless']['frequency'])) {
        $freq = (float) $j['wireless']['frequency'];
    } elseif (isset($j['frequency'])) {
        $freq = (float) $j['frequency'];
    }
    $staList = array();
    if (!empty($j['wireless']['sta']) && is_array($j['wireless']['sta'])) {
        $staList = $j['wireless']['sta'];
    }
    if (!$staList) {
        $staFetch = devices_http_request(rtrim($base, '/') . '/sta.cgi', array(
            'user' => $user,
            'pass' => $pass,
            'cookie' => $cookie,
            'timeout' => 5,
            'headers' => array('Accept: application/json'),
        ));
        $staBody = isset($staFetch['body']) ? (string) $staFetch['body'] : '';
        if ($staBody !== '' && isset($staBody[0]) && $staBody[0] === '[') {
            $staDecoded = json_decode($staBody, true);
            if (is_array($staDecoded)) {
                $staList = $staDecoded;
            }
        }
    }
    if ($staList) {
        foreach ($staList as $sta) {
            if (!is_array($sta) || empty($sta['mac'])) {
                continue;
            }
            $sinr = null;
            if (isset($sta['cinr']) && is_numeric($sta['cinr'])) {
                $sinr = (float) $sta['cinr'];
            } elseif (isset($sta['snr']) && is_numeric($sta['snr'])) {
                $sinr = (float) $sta['snr'];
            }
            $staName = '';
            if (!empty($sta['remote']['hostname'])) {
                $staName = trim((string) $sta['remote']['hostname']);
            } elseif (!empty($sta['name'])) {
                $staName = trim((string) $sta['name']);
            }
            $txR = '';
            $rxR = '';
            foreach (array('tx', 'txrate', 'tx_rate', 'txRate') as $trk) {
                if (isset($sta[$trk]) && !is_array($sta[$trk]) && (string) $sta[$trk] !== '') {
                    $txR = devices_rate_txt($sta[$trk]);
                    break;
                }
            }
            if ($txR === '' && !empty($sta['remote']['tx']) && !is_array($sta['remote']['tx'])) {
                $txR = devices_rate_txt($sta['remote']['tx']);
            }
            foreach (array('rx', 'rxrate', 'rx_rate', 'rxRate') as $rrk) {
                if (isset($sta[$rrk]) && !is_array($sta[$rrk]) && (string) $sta[$rrk] !== '') {
                    $rxR = devices_rate_txt($sta[$rrk]);
                    break;
                }
            }
            if ($rxR === '' && !empty($sta['remote']['rx']) && !is_array($sta['remote']['rx'])) {
                $rxR = devices_rate_txt($sta['remote']['rx']);
            }
            if ($txR === '' && isset($sta['tx_idx'])) {
                $txR = devices_phy_rate_from_idx(
                    $sta['tx_idx'],
                    isset($sta['tx_nss']) ? $sta['tx_nss'] : 1,
                    $acBw
                );
            }
            if ($rxR === '' && isset($sta['rx_idx'])) {
                $rxR = devices_phy_rate_from_idx(
                    $sta['rx_idx'],
                    isset($sta['rx_nss']) ? $sta['rx_nss'] : 1,
                    $acBw
                );
            }
            $ccqSta = null;
            if (isset($sta['ccq']) && is_numeric($sta['ccq'])) {
                $ccqSta = (float) $sta['ccq'];
                if ($ccqSta > 100) {
                    $ccqSta = round($ccqSta / 10, 1);
                }
            }
            $sigRemote = null;
            if (isset($sta['remote']['signal']) && is_numeric($sta['remote']['signal'])) {
                $sigRemote = devices_norm_dbm($sta['remote']['signal'], false);
            } elseif (isset($sta['remote_signal']) && is_numeric($sta['remote_signal'])) {
                $sigRemote = devices_norm_dbm($sta['remote_signal'], false);
            }
            $stations[] = array(
                'mac' => devices_normalize_mac($sta['mac']),
                'signal' => isset($sta['signal']) && is_numeric($sta['signal']) ? devices_norm_dbm($sta['signal'], false) : null,
                'signal_remote' => $sigRemote,
                'name' => $staName,
                'ccq' => $ccqSta,
                'sinr' => $sinr,
                'latency' => devices_sta_latency($sta),
                'tx_rate' => $txR,
                'rx_rate' => $rxR,
                'uptime' => isset($sta['uptime']) && is_numeric($sta['uptime']) ? (int) round((float) $sta['uptime']) : null,
            );
        }
    }
    $uptime = '';
    if (isset($j['host']['uptime'])) {
        $uptime = (string) $j['host']['uptime'];
    } elseif (isset($j['uptime'])) {
        $uptime = (string) $j['uptime'];
    }
    $ethernet = array();
    $ifList = array();
    if (!empty($j['interfaces']) && is_array($j['interfaces'])) {
        $ifList = $j['interfaces'];
    } elseif (!empty($j['iflist']) && is_array($j['iflist'])) {
        $ifList = $j['iflist'];
    }
    foreach ($ifList as $ifKey => $if) {
        if (!is_array($if)) {
            continue;
        }
        $nm = '';
        foreach (array('ifname', 'name', 'devname') as $nk) {
            if (!empty($if[$nk]) && !is_array($if[$nk])) {
                $nm = (string) $if[$nk];
                break;
            }
        }
        if ($nm === '' && is_string($ifKey) && $ifKey !== '') {
            $nm = $ifKey;
        }
        if ($nm === '') {
            continue;
        }
        $low = strtolower($nm);
        if ($low === 'lo' || strpos($low, 'ath') !== false || strpos($low, 'wifi') !== false || strpos($low, 'wlan') !== false || strpos($low, 'br') === 0) {
            continue;
        }
        $stIf = (isset($if['status']) && is_array($if['status'])) ? $if['status'] : array();
        $errN = 0;
        foreach (array('rx_errors', 'tx_errors', 'errors', 'rx_dropped', 'tx_dropped') as $ek) {
            if (isset($if[$ek]) && is_numeric($if[$ek])) {
                $errN += (int) $if[$ek];
            }
        }
        $sp = '';
        foreach (array($if, $stIf) as $bag) {
            foreach (array('speed', 'link_speed', 'negotiated', 'rate') as $sk) {
                if (isset($bag[$sk]) && $bag[$sk] !== '' && !is_array($bag[$sk]) && (string) $bag[$sk] !== '0') {
                    $sp = (string) $bag[$sk];
                    break 2;
                }
            }
        }
        $plugged = !empty($if['up']) || !empty($if['plugged']) || !empty($stIf['plugged']);
        $ethernet[] = array(
            'name' => $nm,
            'up' => $plugged ? 1 : 0,
            'speed' => $sp,
            'errors' => $errN,
        );
    }
    if (!$ethernet) {
        $lanBags = array();
        if (!empty($j['lan']) && is_array($j['lan'])) {
            $lanBags[] = $j['lan'];
        }
        if (!empty($j['wired']) && is_array($j['wired'])) {
            $lanBags[] = $j['wired'];
        }
        foreach ($lanBags as $lan) {
            $sp = '';
            foreach (array('speed', 'link_speed', 'negotiated', 'rate') as $sk) {
                if (isset($lan[$sk]) && $lan[$sk] !== '' && !is_array($lan[$sk])) {
                    $sp = (string) $lan[$sk];
                    break;
                }
            }
            if ($sp === '' && !empty($lan['eth0']) && is_array($lan['eth0'])) {
                foreach (array('speed', 'link_speed', 'negotiated') as $sk) {
                    if (isset($lan['eth0'][$sk]) && $lan['eth0'][$sk] !== '' && !is_array($lan['eth0'][$sk])) {
                        $sp = (string) $lan['eth0'][$sk];
                        break;
                    }
                }
            }
            $ethernet[] = array(
                'name' => 'LAN',
                'up' => !empty($lan['plugged']) || !empty($lan['up']) || $sp !== '' ? 1 : 0,
                'speed' => $sp,
                'errors' => 0,
            );
            break;
        }
    }
    $host = (isset($j['host']) && is_array($j['host'])) ? $j['host'] : array();
    $wl = (isset($j['wireless']) && is_array($j['wireless'])) ? $j['wireless'] : array();
    $cpu = null;
    foreach (array($host, $j, $wl) as $bag) {
        if (!is_array($bag)) {
            continue;
        }
        foreach (array('cpuload', 'cpu', 'cpu_load') as $ck) {
            if (isset($bag[$ck]) && is_numeric($bag[$ck])) {
                $cpu = (float) $bag[$ck];
                break 2;
            }
        }
    }
    $ram = null;
    $tot = null;
    $free = null;
    foreach (array('totalram', 'memtotal', 'totalmem') as $tk) {
        if (isset($host[$tk]) && is_numeric($host[$tk]) && (float) $host[$tk] > 0) {
            $tot = (float) $host[$tk];
            break;
        }
    }
    foreach (array('freeram', 'memfree', 'freemem') as $fk) {
        if (isset($host[$fk]) && is_numeric($host[$fk])) {
            $free = (float) $host[$fk];
            break;
        }
    }
    if ($tot !== null && $free !== null && $tot > 0) {
        $ram = round((($tot - $free) / $tot) * 100, 1);
    }
    $cpu = devices_cpu_pct($cpu);
    if ($cpu !== null) {
        $load = $cpu;
    }
    $bw = '';
    foreach (array('chanbw', 'chwidth', 'bandwidth', 'channelwidth') as $bk) {
        if (isset($wl[$bk]) && $wl[$bk] !== '' && !is_array($wl[$bk])) {
            $bw = trim((string) $wl[$bk]);
            break;
        }
    }
    if ($bw !== '' && stripos($bw, 'm') === false) {
        $bw .= ' MHz';
    }
    $ssid = '';
    foreach (array('essid', 'ssid', 'apname') as $sk) {
        if (!empty($wl[$sk]) && !is_array($wl[$sk])) {
            $ssid = trim((string) $wl[$sk]);
            break;
        }
    }
    $identity = '';
    foreach (array('hostname', 'devicename', 'device_name') as $hk) {
        if (!empty($host[$hk]) && !is_array($host[$hk])) {
            $identity = trim((string) $host[$hk]);
            break;
        }
    }
    if ($identity === '' && $ssid !== '') {
        $identity = $ssid;
    }
    $linkName = $ssid;
    $connected = (count($stations) > 0) || ($signal !== null && $signal > -95);
    $spectrum = devices_ubiquiti_spectrum($base, $user, $pass, $cookie, $freq, $noise, $bw);
    $bestFromSpec = devices_spectrum_best($spectrum, $freq);
    return array(
        'ok' => true,
        'login_ok' => 1,
        'signal_dbm' => $signal,
        'noise_dbm' => $noise,
        'load_pct' => $load,
        'tx_rate' => $tx,
        'rx_rate' => $rx,
        'freq_mhz' => $freq,
        'best_freq_mhz' => $bestFromSpec,
        'stations' => $stations,
        'live' => array(
            'uptime' => $uptime,
            'freq' => $freq,
            'ethernet' => $ethernet,
            'cpu' => $cpu,
            'ram' => $ram,
            'bandwidth' => $bw,
            'ssid' => $ssid,
            'identity' => $identity,
            'model' => (isset($j['host']['devmodel']) && !is_array($j['host']['devmodel'])) ? trim((string) $j['host']['devmodel']) : ((isset($j['host']['model']) && !is_array($j['host']['model'])) ? trim((string) $j['host']['model']) : ''),
            'link_name' => $linkName,
            'connected' => $connected,
            'spectrum' => $spectrum,
        ),
        'station_macs' => array_map(function ($s) {
            return is_array($s) ? (isset($s['mac']) ? $s['mac'] : '') : (string) $s;
        }, $stations),
    );
}

/**
 * تطبيع قائمة المحطات إلى [{mac,signal,name},…] سواء أتت كسلاسل أو كائنات.
 */
function devices_normalize_stations($list)
{
    $out = array();
    $seen = array();
    if (!is_array($list)) {
        return $out;
    }
    foreach ($list as $item) {
        $mac = '';
        $sig = null;
        $name = '';
        $ccq = null;
        $sinr = null;
        $latency = null;
        $upSec = null;
        if (is_array($item)) {
            $mac = devices_normalize_mac(isset($item['mac']) ? (string) $item['mac'] : '');
            if (isset($item['signal']) && is_numeric($item['signal'])) {
                $sig = (float) $item['signal'];
            }
            $name = isset($item['name']) ? trim((string) $item['name']) : '';
            if (isset($item['ccq']) && is_numeric($item['ccq'])) {
                $ccq = (float) $item['ccq'];
            }
            if (isset($item['sinr']) && is_numeric($item['sinr'])) {
                $sinr = (float) $item['sinr'];
            }
            if (isset($item['latency']) && $item['latency'] !== null && $item['latency'] !== '' && is_numeric($item['latency'])) {
                $latency = (float) $item['latency'];
            }
            if (isset($item['uptime']) && $item['uptime'] !== '' && $item['uptime'] !== null) {
                $upSec = is_numeric($item['uptime']) ? (int) $item['uptime'] : trim((string) $item['uptime']);
            }
        } else {
            $mac = devices_normalize_mac((string) $item);
        }
        $fold = devices_mac_fold($mac);
        if ($fold === '' || isset($seen[$fold])) {
            continue;
        }
        $seen[$fold] = true;
        $txR = '';
        $rxR = '';
        if (is_array($item)) {
            if (!empty($item['tx_rate'])) {
                $txR = devices_rate_txt($item['tx_rate']);
            } elseif (!empty($item['tx'])) {
                $txR = devices_rate_txt($item['tx']);
            }
            if (!empty($item['rx_rate'])) {
                $rxR = devices_rate_txt($item['rx_rate']);
            } elseif (!empty($item['rx'])) {
                $rxR = devices_rate_txt($item['rx']);
            }
        }
        $sigRemote = null;
        if (is_array($item) && isset($item['signal_remote']) && $item['signal_remote'] !== null && $item['signal_remote'] !== '' && is_numeric($item['signal_remote'])) {
            $sigRemote = (float) $item['signal_remote'];
        }
        $out[] = array(
            'mac' => $mac,
            'signal' => $sig,
            'signal_remote' => $sigRemote,
            'name' => $name,
            'ccq' => $ccq,
            'sinr' => $sinr,
            'latency' => $latency,
            'tx_rate' => $txR,
            'rx_rate' => $rxR,
            'rates' => devices_rates_pair($txR, $rxR),
            'uptime' => $upSec,
        );
    }
    return $out;
}

function devices_station_mac_list($deviceOrJson)
{
    $list = array();
    if (is_array($deviceOrJson) && isset($deviceOrJson['station_macs'])) {
        $decoded = $deviceOrJson['station_macs'];
        if (is_string($decoded)) {
            $decoded = json_decode($decoded, true);
        }
        $list = is_array($decoded) ? $decoded : array();
    } elseif (is_string($deviceOrJson)) {
        $decoded = json_decode($deviceOrJson, true);
        $list = is_array($decoded) ? $decoded : array();
    } elseif (is_array($deviceOrJson)) {
        $list = $deviceOrJson;
    }
    $macs = array();
    foreach (devices_normalize_stations($list) as $s) {
        if (!empty($s['mac'])) {
            $macs[] = $s['mac'];
        }
    }
    return $macs;
}

function devices_mimosa_parse_phy($getPhy)
{
    $out = array(
        'signal_dbm' => null,
        'noise_dbm' => null,
        'tx_rate' => null,
        'rx_rate' => null,
    );
    if (!is_string($getPhy) || $getPhy === '') {
        return $out;
    }
    $parts = array();
    parse_str($getPhy, $parts);
    if (isset($parts['rssi_average']) && is_numeric($parts['rssi_average'])) {
        $out['signal_dbm'] = round((float) $parts['rssi_average'], 1);
    }
    if (isset($parts['noise']) && is_numeric($parts['noise'])) {
        $out['noise_dbm'] = round((float) $parts['noise'], 1);
    }
    if (isset($parts['tx_phy_rate']) && $parts['tx_phy_rate'] !== '') {
        $out['tx_rate'] = (string) $parts['tx_phy_rate'];
    }
    if (isset($parts['rx_phy_rate']) && $parts['rx_phy_rate'] !== '') {
        $out['rx_rate'] = (string) $parts['rx_phy_rate'];
    }
    return $out;
}

function devices_mimosa_ethernet($dev)
{
    $out = array();
    if (!is_array($dev)) {
        return $out;
    }
    $speed = '';
    foreach ($dev as $k => $v) {
        if (is_array($v) || $v === null || $v === '') {
            continue;
        }
        $key = strtolower((string) $k);
        if (strpos($key, 'eth') !== false && (strpos($key, 'speed') !== false || strpos($key, 'rate') !== false)) {
            $speed = (string) $v;
            break;
        }
    }
    if ($speed === '' && !empty($dev['EthernetSpeed'])) {
        $speed = (string) $dev['EthernetSpeed'];
    }
    if ($speed === '') {
        return $out;
    }
    $out[] = array('name' => 'Ethernet', 'up' => 1, 'speed' => $speed, 'errors' => 0);
    return $out;
}

function devices_mimosa_merge_cookie($a, $b)
{
    $map = array();
    foreach (array($a, $b) as $blob) {
        foreach (explode(';', (string) $blob) as $part) {
            $part = trim($part);
            if ($part === '' || strpos($part, '=') === false) {
                continue;
            }
            list($k, $v) = explode('=', $part, 2);
            $k = trim($k);
            if ($k === '') {
                continue;
            }
            $map[$k] = $v;
        }
    }
    $parts = array();
    foreach ($map as $k => $v) {
        $parts[] = $k . '=' . $v;
    }
    return implode('; ', $parts);
}

function devices_poll_mimosa($device)
{
    $ip = trim((string) $device['mgmt_ip']);
    $pass = (string) $device['password'];
    if ($pass === '') {
        return array('ok' => false, 'login_ok' => 0, 'error' => 'no_password');
    }

    $user = trim((string) (isset($device['username']) ? $device['username'] : ''));
    if ($user === '') {
        $user = 'configure';
    }
    $users = array($user);
    if ($user !== 'configure') {
        $users[] = 'configure';
    }
    if (!in_array('admin', $users, true)) {
        $users[] = 'admin';
    }

    $port = devices_port($device);
    $bases = array();
    // ميموسا C5 الحديثة: HTTP فقط عادة؛ HTTPS يعلّق ويفشل الدخول خطأً
    if ($port === 443) {
        $bases[] = 'https://' . $ip;
        $bases[] = 'http://' . $ip;
    } else {
        $bases[] = 'http://' . $ip . (($port > 0 && $port !== 80) ? (':' . $port) : '');
    }
    $bases = array_values(array_unique($bases));

    $sawAuthFail = false;
    $lastLoginErr = '';
    foreach ($bases as $base) {
        $seed = devices_http_request($base . '/', array('timeout' => 4));
        if ((int) $seed['code'] === 0 && $seed['body'] === '') {
            continue;
        }
        $cookie = !empty($seed['cookie']) ? (string) $seed['cookie'] : '';
        $loginOk = false;
        $loginJson = null;

        foreach ($users as $tryUser) {
            $loginPaths = array(
                '/?q=index.login&mimosa_ajax=1',
                '/index.php?q=index.login&mimosa_ajax=1',
                '/login.php',
            );
            foreach ($loginPaths as $loginPath) {
                $login = devices_http_request($base . $loginPath, array(
                    'method' => 'POST',
                    'body' => http_build_query(array(
                        'username' => $tryUser,
                        'password' => $pass,
                    )),
                    'headers' => array(
                        'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
                        'X-Requested-With: XMLHttpRequest',
                        'Accept: application/json, text/javascript, */*; q=0.01',
                        'Referer: ' . $base . '/',
                        'Origin: ' . $base,
                    ),
                    'cookie' => $cookie,
                    'timeout' => 6,
                ));
                if ((int) $login['code'] === 404) {
                    continue;
                }
                if (!empty($login['cookie'])) {
                    $cookie = devices_mimosa_merge_cookie($cookie, $login['cookie']);
                }
                $loginJson = json_decode(isset($login['body']) ? $login['body'] : '', true);
                $role = (is_array($loginJson) && isset($loginJson['role'])) ? (int) $loginJson['role'] : 0;
                if ($role > 0) {
                    $loginOk = true;
                    break 2;
                }
                if (is_array($loginJson) && isset($loginJson['error']) && (string) $loginJson['error'] !== '') {
                    $sawAuthFail = true;
                    $lastLoginErr = (string) $loginJson['error'];
                } elseif ((int) $login['code'] >= 200 && (int) $login['code'] < 500 && $loginPath !== '/login.php') {
                    // endpoint موجود لكن الباسورد مرفوض
                    $sawAuthFail = true;
                }
            }
        }

        if (!$loginOk) {
            continue;
        }

        $dash = devices_http_request($base . '/cgi/dashboard.php', array(
            'cookie' => $cookie,
            'headers' => array(
                'X-Requested-With: XMLHttpRequest',
                'Accept: application/json, text/javascript, */*; q=0.01',
                'Referer: ' . $base . '/',
            ),
            'timeout' => 8,
        ));
        if ((int) $dash['code'] === 401 || trim((string) $dash['body']) === '{"role":0}') {
            return array('ok' => false, 'login_ok' => 0, 'error' => 'session_expired');
        }
        $j = json_decode(isset($dash['body']) ? $dash['body'] : '', true);
        if (!is_array($j) || empty($j['realtime']) || !is_array($j['realtime'])) {
            return array(
                'ok' => true,
                'login_ok' => 1,
                'signal_dbm' => null,
                'noise_dbm' => null,
                'load_pct' => null,
                'tx_rate' => null,
                'rx_rate' => null,
                'freq_mhz' => null,
                'best_freq_mhz' => null,
                'stations' => array(),
                'device_mac' => null,
                'error' => 'dashboard_empty',
            );
        }

        $rt = $j['realtime'];
        $sm = isset($rt['signalmeter']) && is_array($rt['signalmeter']) ? $rt['signalmeter'] : array();
        $conn = isset($rt['connection']) && is_array($rt['connection']) ? $rt['connection'] : array();
        $dev = isset($rt['device_info']) && is_array($rt['device_info']) ? $rt['device_info'] : array();
        $remote = isset($rt['remote_info']) && is_array($rt['remote_info']) ? $rt['remote_info'] : array();

        $phy = devices_mimosa_parse_phy(isset($sm['get_phy']) ? (string) $sm['get_phy'] : '');
        $signal = $phy['signal_dbm'];
        $noise = $phy['noise_dbm'];
        if ($noise === null && isset($sm['noise']) && is_numeric($sm['noise'])) {
            $noise = round((float) $sm['noise'], 1);
        }
        $tx = devices_rate_txt($phy['tx_rate']);
        $rx = devices_rate_txt($phy['rx_rate']);

        $freq = null;
        foreach (array('Chains_1_2', 'Chains_3_4', 'Ext_lo_freq') as $fk) {
            if (empty($sm[$fk])) {
                continue;
            }
            if (preg_match('/(\d+(?:\.\d+)?)\s*MHz/i', (string) $sm[$fk], $mm)) {
                $freq = (float) $mm[1];
                break;
            }
            if (is_numeric($sm[$fk])) {
                $freq = (float) $sm[$fk];
                break;
            }
        }

        $deviceMac = '';
        if (!empty($dev['MacEther'])) {
            $deviceMac = devices_normalize_mac((string) $dev['MacEther']);
        } elseif (!empty($dev['Mac5_0'])) {
            $deviceMac = devices_normalize_mac((string) $dev['Mac5_0']);
        }

        $stations = array();
        $remoteMac = '';
        if (!empty($remote['remote_mac'])) {
            $remoteMac = devices_normalize_mac((string) $remote['remote_mac']);
        } elseif (!empty($remote['Mac5_0'])) {
            $remoteMac = devices_normalize_mac((string) $remote['Mac5_0']);
        } elseif (!empty($remote['MacEther'])) {
            $remoteMac = devices_normalize_mac((string) $remote['MacEther']);
        }
        if ($remoteMac !== '') {
            $rName = '';
            if (!empty($remote['DeviceName'])) {
                $rName = trim((string) $remote['DeviceName']);
            } elseif (!empty($remote['friendlyname'])) {
                $rName = trim((string) $remote['friendlyname']);
            }
            if ($rName === '' && !empty($conn['linkName'])) {
                $rName = trim((string) $conn['linkName']);
            }
            $ccq = null;
            foreach (array('ccq', 'CCQ', 'tx_ccq') as $cq) {
                if (isset($sm[$cq]) && is_numeric($sm[$cq])) {
                    $ccq = (float) $sm[$cq];
                    break;
                }
            }
            $sinr = null;
            foreach (array('snr', 'sinr', 'SNR') as $sq) {
                if (isset($sm[$sq]) && is_numeric($sm[$sq])) {
                    $sinr = (float) $sm[$sq];
                    break;
                }
            }
            $upSec = isset($conn['ConnectingUptime']) && is_numeric($conn['ConnectingUptime']) ? (int) round((float) $conn['ConnectingUptime']) : null;
            $stations[] = array(
                'mac' => $remoteMac,
                'signal' => $signal,
                'name' => $rName,
                'ccq' => $ccq,
                'sinr' => $sinr,
                'latency' => devices_sta_latency($sm),
                'tx_rate' => devices_rate_txt($tx),
                'rx_rate' => devices_rate_txt($rx),
                'uptime' => $upSec,
            );
        }

        $load = null;
        if (!empty($conn['connected']) && (string) $conn['connected'] === '1') {
            $load = $stations ? 8.0 : 0.0;
        }
        if (isset($conn['availability']) && is_numeric($conn['availability'])) {
            // availability عالية = لنك مستقر؛ مو حمل
        }

        $bw = isset($sm['BandWidth']) ? (string) $sm['BandWidth'] : '';
        $txPower = null;
        if (isset($sm['ActualTotalTxPower']) && is_numeric($sm['ActualTotalTxPower'])) {
            $txPower = (float) $sm['ActualTotalTxPower'];
        } elseif (isset($sm['ChannelPower']) && is_numeric($sm['ChannelPower'])) {
            $txPower = (float) $sm['ChannelPower'];
        }

        return array(
            'ok' => true,
            'login_ok' => 1,
            'signal_dbm' => $signal,
            'noise_dbm' => $noise,
            'load_pct' => $load,
            'tx_rate' => $tx,
            'rx_rate' => $rx,
            'freq_mhz' => $freq,
            'best_freq_mhz' => $freq,
            'stations' => $stations,
            'device_mac' => $deviceMac !== '' ? $deviceMac : null,
            'live' => array(
                'bandwidth' => $bw,
                'ssid' => isset($conn['SSID']) ? (string) $conn['SSID'] : '',
                'link_name' => isset($conn['linkName']) ? (string) $conn['linkName'] : '',
                'connected' => !empty($conn['connected']) && (string) $conn['connected'] === '1',
                'distance_m' => isset($conn['distance']) && is_numeric($conn['distance']) ? (float) $conn['distance'] : null,
                'availability' => isset($conn['availability']) && is_numeric($conn['availability']) ? (float) $conn['availability'] : null,
                'uptime_sec' => isset($conn['ConnectingUptime']) && is_numeric($conn['ConnectingUptime']) ? (int) round((float) $conn['ConnectingUptime']) : null,
                'uptime' => '',
                'freq' => $freq,
                'ethernet' => devices_mimosa_ethernet($dev),
                'cpu' => devices_cpu_pct(isset($dev['CPU']) ? $dev['CPU'] : null),
                'ram' => (isset($dev['MemUsed']) && is_numeric($dev['MemUsed'])) ? (float) $dev['MemUsed'] : null,
                'device_mode' => isset($dev['DeviceMode']) ? (string) $dev['DeviceMode'] : '',
                'device_name' => isset($dev['DeviceName']) ? (string) $dev['DeviceName'] : '',
                'model' => isset($dev['Model']) ? (string) $dev['Model'] : '',
                'version' => isset($dev['Version']) ? (string) $dev['Version'] : '',
                'temp_c' => isset($dev['Temperature']) && is_numeric($dev['Temperature']) ? (float) $dev['Temperature'] : null,
                'tx_power' => $txPower,
                'remote_name' => !empty($remote['DeviceName']) ? (string) $remote['DeviceName'] : '',
                'remote_ip' => !empty($remote['IPAddress']) ? (string) $remote['IPAddress'] : '',
                'remote_mac' => $remoteMac,
            ),
            'error' => '',
        );
    }

    if ($sawAuthFail) {
        return array(
            'ok' => false,
            'login_ok' => 0,
            'error' => 'login_failed',
            'login_error' => $lastLoginErr,
        );
    }
    return array('ok' => false, 'login_ok' => 0, 'error' => 'mimosa_unreachable');
}

function devices_row_public($row)
{
    if (!is_array($row)) {
        return null;
    }
    $stations = array();
    if (!empty($row['station_macs'])) {
        $stations = devices_normalize_stations(json_decode($row['station_macs'], true));
    }
    $snap = array();
    if (!empty($row['live_snap'])) {
        $decoded = json_decode((string) $row['live_snap'], true);
        if (is_array($decoded)) {
            $snap = $decoded;
        }
    }
    return array(
        'id' => (int) $row['id'],
        'name' => (string) $row['name'],
        'device_type' => (string) $row['device_type'],
        'device_role' => (string) $row['device_role'],
        'mgmt_ip' => (string) $row['mgmt_ip'],
        'mac' => isset($row['mac']) ? (string) $row['mac'] : '',
        'status' => isset($row['status']) ? (string) $row['status'] : 'unknown',
        'ping_ms' => isset($row['ping_ms']) && $row['ping_ms'] !== null && $row['ping_ms'] !== '' ? (float) $row['ping_ms'] : null,
        'login_ok' => array_key_exists('login_ok', $row) && $row['login_ok'] !== null && $row['login_ok'] !== '' ? (int) $row['login_ok'] : null,
        'signal_dbm' => isset($row['signal_dbm']) && $row['signal_dbm'] !== null && $row['signal_dbm'] !== '' ? (float) $row['signal_dbm'] : null,
        'noise_dbm' => isset($row['noise_dbm']) && $row['noise_dbm'] !== null && $row['noise_dbm'] !== '' ? (float) $row['noise_dbm'] : null,
        'load_pct' => isset($row['load_pct']) && $row['load_pct'] !== null && $row['load_pct'] !== '' ? (float) $row['load_pct'] : null,
        'tx_rate' => isset($row['tx_rate']) ? devices_rate_txt($row['tx_rate']) : '',
        'rx_rate' => isset($row['rx_rate']) ? devices_rate_txt($row['rx_rate']) : '',
        'rates' => devices_rates_pair(isset($row['tx_rate']) ? $row['tx_rate'] : '', isset($row['rx_rate']) ? $row['rx_rate'] : ''),
        'freq_mhz' => isset($row['freq_mhz']) && $row['freq_mhz'] !== null && $row['freq_mhz'] !== '' ? (float) $row['freq_mhz'] : null,
        'best_freq_mhz' => isset($row['best_freq_mhz']) && $row['best_freq_mhz'] !== null && $row['best_freq_mhz'] !== '' ? (float) $row['best_freq_mhz'] : null,
        'polled_at' => isset($row['polled_at']) ? (string) $row['polled_at'] : '',
        'last_error' => isset($row['last_error']) ? (string) $row['last_error'] : '',
        'stations' => $stations,
        'cpu' => (isset($snap['cpu']) && $snap['cpu'] !== null && $snap['cpu'] !== '')
            ? $snap['cpu']
            : (isset($row['load_pct']) && $row['load_pct'] !== null && $row['load_pct'] !== '' ? $row['load_pct'] : null),
        'ram' => isset($snap['ram']) && $snap['ram'] !== null && $snap['ram'] !== '' ? $snap['ram'] : null,
        'bandwidth' => isset($snap['bandwidth']) ? (string) $snap['bandwidth'] : '',
        'ssid' => isset($snap['ssid']) ? (string) $snap['ssid'] : '',
        'identity' => isset($snap['identity']) ? (string) $snap['identity'] : '',
        'model' => isset($snap['model']) ? (string) $snap['model'] : '',
        'link_name' => isset($snap['link_name']) ? (string) $snap['link_name'] : '',
        'connected' => array_key_exists('connected', $snap) ? $snap['connected'] : null,
        'uptime' => isset($snap['uptime']) ? (string) $snap['uptime'] : '',
        'eth_speed' => isset($snap['eth_speed']) ? (string) $snap['eth_speed'] : '',
        'eth_error' => isset($snap['eth_error']) ? (string) $snap['eth_error'] : '',
        'clients' => isset($snap['clients']) ? (int) $snap['clients'] : count($stations),
        'spectrum' => (!empty($snap['spectrum']) && is_array($snap['spectrum'])) ? $snap['spectrum'] : array(),
        'agent_display' => isset($row['agent_display']) ? (string) $row['agent_display'] : (isset($row['agent_username']) ? (string) $row['agent_username'] : ''),
    );
}

function devices_ros_len_encode($n)
{
    $n = (int) $n;
    if ($n < 0x80) {
        return chr($n);
    }
    if ($n < 0x4000) {
        return chr((($n >> 8) & 0x3F) | 0x80) . chr($n & 0xFF);
    }
    if ($n < 0x200000) {
        return chr((($n >> 16) & 0x1F) | 0xC0) . chr(($n >> 8) & 0xFF) . chr($n & 0xFF);
    }
    if ($n < 0x10000000) {
        return chr((($n >> 24) & 0x0F) | 0xE0) . chr(($n >> 16) & 0xFF) . chr(($n >> 8) & 0xFF) . chr($n & 0xFF);
    }
    return chr(0xF0) . chr(($n >> 24) & 0xFF) . chr(($n >> 16) & 0xFF) . chr(($n >> 8) & 0xFF) . chr($n & 0xFF);
}

function devices_ros_write($fp, $words)
{
    if (!is_resource($fp) || !is_array($words)) {
        return false;
    }
    $buf = '';
    foreach ($words as $w) {
        $w = (string) $w;
        $buf .= devices_ros_len_encode(strlen($w)) . $w;
    }
    $buf .= chr(0);
    $n = fwrite($fp, $buf);
    return ($n !== false);
}

function devices_ros_read_len($fp)
{
    $c = fread($fp, 1);
    if ($c === false || $c === '') {
        return null;
    }
    $b = ord($c);
    if (($b & 0x80) === 0) {
        return $b;
    }
    if (($b & 0xC0) === 0x80) {
        $c2 = fread($fp, 1);
        if ($c2 === false || $c2 === '') {
            return null;
        }
        return (($b & 0x3F) << 8) + ord($c2);
    }
    if (($b & 0xE0) === 0xC0) {
        $rest = fread($fp, 2);
        if ($rest === false || strlen($rest) < 2) {
            return null;
        }
        return (($b & 0x1F) << 16) + (ord($rest[0]) << 8) + ord($rest[1]);
    }
    if (($b & 0xF0) === 0xE0) {
        $rest = fread($fp, 3);
        if ($rest === false || strlen($rest) < 3) {
            return null;
        }
        return (($b & 0x0F) << 24) + (ord($rest[0]) << 16) + (ord($rest[1]) << 8) + ord($rest[2]);
    }
    $rest = fread($fp, 4);
    if ($rest === false || strlen($rest) < 4) {
        return null;
    }
    return (ord($rest[0]) << 24) + (ord($rest[1]) << 16) + (ord($rest[2]) << 8) + ord($rest[3]);
}

function devices_ros_read_sentence($fp)
{
    $words = array();
    while (true) {
        $len = devices_ros_read_len($fp);
        if ($len === null) {
            return null;
        }
        if ($len === 0) {
            break;
        }
        $data = '';
        $left = $len;
        while ($left > 0) {
            $chunk = fread($fp, $left);
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $data .= $chunk;
            $left -= strlen($chunk);
        }
        $words[] = $data;
    }
    return $words;
}

function devices_ros_attrs($words)
{
    $out = array();
    if (!is_array($words)) {
        return $out;
    }
    foreach ($words as $w) {
        if (!is_string($w) || $w === '' || $w[0] !== '=') {
            continue;
        }
        $eq = strpos($w, '=', 1);
        if ($eq === false) {
            continue;
        }
        $out[substr($w, 1, $eq - 1)] = substr($w, $eq + 1);
    }
    return $out;
}

function devices_ros_query($fp, $words)
{
    if (!devices_ros_write($fp, $words)) {
        return array();
    }
    $rows = array();
    $deadline = microtime(true) + 4.5;
    while (microtime(true) < $deadline) {
        stream_set_timeout($fp, max(1, (int) ceil($deadline - microtime(true))));
        $sent = devices_ros_read_sentence($fp);
        if ($sent === null) {
            break;
        }
        if (!$sent) {
            continue;
        }
        $tag = isset($sent[0]) ? (string) $sent[0] : '';
        if ($tag === '!done' || $tag === '!fatal' || $tag === '!trap') {
            break;
        }
        if ($tag === '!re') {
            $rows[] = devices_ros_attrs($sent);
        }
    }
    return $rows;
}

function devices_ros_login($fp, $user, $pass)
{
    if (!devices_ros_write($fp, array('/login', '=name=' . $user, '=password=' . $pass))) {
        return false;
    }
    $sent = devices_ros_read_sentence($fp);
    if ($sent === null) {
        return false;
    }
    $tag = isset($sent[0]) ? (string) $sent[0] : '';
    if ($tag === '!done') {
        $attrs = devices_ros_attrs($sent);
        if (empty($attrs['ret'])) {
            return true;
        }
        $chal = (string) $attrs['ret'];
        $bin = @pack('H*', $chal);
        if ($bin === false || $bin === '') {
            return false;
        }
        $resp = '00' . md5(chr(0) . $pass . $bin);
        if (!devices_ros_write($fp, array('/login', '=name=' . $user, '=response=' . $resp))) {
            return false;
        }
        $sent2 = devices_ros_read_sentence($fp);
        return is_array($sent2) && isset($sent2[0]) && (string) $sent2[0] === '!done';
    }
    return false;
}

function devices_mikrotik_parse_poll($resource, $ifRows, $ethRows, $regRows, $wlRows, $idRows)
{
    $resource = is_array($resource) ? $resource : array();
    $uptime = isset($resource['uptime']) ? (string) $resource['uptime'] : '';
    $cpu = (isset($resource['cpu-load']) && is_numeric($resource['cpu-load'])) ? devices_cpu_pct($resource['cpu-load']) : null;
    $ram = null;
    if (isset($resource['total-memory']) && is_numeric($resource['total-memory']) && (float) $resource['total-memory'] > 0
        && isset($resource['free-memory']) && is_numeric($resource['free-memory'])) {
        $ram = round(((float) $resource['total-memory'] - (float) $resource['free-memory']) / (float) $resource['total-memory'] * 100, 1);
    }
    $ethernet = array();
    $speedMap = array();
    if (is_array($ethRows)) {
        foreach ($ethRows as $er) {
            if (!is_array($er) || empty($er['name'])) {
                continue;
            }
            $sp = '';
            foreach (array('speed', 'rate', 'sfp-rate', 'advertising') as $sk) {
                if (!empty($er[$sk])) {
                    $sp = (string) $er[$sk];
                    break;
                }
            }
            $speedMap[(string) $er['name']] = $sp;
        }
    }
    if (is_array($ifRows)) {
        foreach ($ifRows as $if) {
            if (!is_array($if)) {
                continue;
            }
            $kind = isset($if['type']) ? strtolower((string) $if['type']) : '';
            $nm = isset($if['name']) ? (string) $if['name'] : '';
            if ($nm === '') {
                continue;
            }
            $isEther = ($kind === 'ether' || strpos($kind, 'ether') !== false || stripos($nm, 'ether') !== false || preg_match('/^ether\d+/i', $nm));
            if ($kind !== '' && !$isEther) {
                continue;
            }
            if ($kind === '' && !$isEther && stripos($nm, 'sfp') === false) {
                continue;
            }
            $errN = 0;
            foreach (array('rx-error', 'tx-error', 'rx-drop', 'tx-drop', 'rx-errors', 'tx-errors') as $ek) {
                if (isset($if[$ek]) && is_numeric($if[$ek])) {
                    $errN += (int) $if[$ek];
                }
            }
            $sp = isset($speedMap[$nm]) ? $speedMap[$nm] : '';
            if ($sp === '') {
                foreach (array('speed', 'rate', 'actual-mtu') as $sk) {
                    if (!empty($if[$sk]) && preg_match('/\d/', (string) $if[$sk])) {
                        $cand = (string) $if[$sk];
                        if (stripos($cand, 'bps') !== false || stripos($cand, 'g') !== false || is_numeric($cand)) {
                            $sp = $cand;
                            break;
                        }
                    }
                }
            }
            $ethernet[] = array(
                'name' => $nm,
                'up' => (isset($if['running']) && ($if['running'] === true || $if['running'] === 'true' || $if['running'] === 'yes')) ? 1 : 0,
                'speed' => $sp,
                'errors' => $errN,
            );
        }
    }
    if (!$ethernet && $speedMap) {
        foreach ($speedMap as $nm => $sp) {
            $ethernet[] = array('name' => $nm, 'up' => 1, 'speed' => $sp, 'errors' => 0);
        }
    }
    $stations = array();
    $bestSig = null;
    $noise = null;
    if (is_array($regRows)) {
        foreach ($regRows as $st) {
            if (!is_array($st)) {
                continue;
            }
            $mac = '';
            foreach (array('mac-address', 'mac_address', 'mac') as $mk) {
                if (!empty($st[$mk])) {
                    $mac = devices_normalize_mac((string) $st[$mk]);
                    break;
                }
            }
            if ($mac === '') {
                continue;
            }
            $sig = null;
            foreach (array('signal-strength', 'signal', 'rssi') as $sk) {
                if (isset($st[$sk]) && preg_match('/-?\d+/', (string) $st[$sk], $sm)) {
                    $sig = (float) $sm[0];
                    break;
                }
            }
            if ($sig !== null && ($bestSig === null || $sig > $bestSig)) {
                $bestSig = $sig;
            }
            if ($noise === null && isset($st['signal-to-noise']) && preg_match('/-?\d+/', (string) $st['signal-to-noise'], $nm)) {
                // RouterOS often stores SNR here; keep as noise floor estimate only if absolute
            }
            foreach (array('noise-floor', 'noisefloor', 'noise') as $nk) {
                if (isset($st[$nk]) && preg_match('/-?\d+/', (string) $st[$nk], $nm2)) {
                    $noise = (float) $nm2[0];
                    break;
                }
            }
            $ccq = null;
            foreach (array('tx-ccq', 'rx-ccq', 'ccq') as $cq) {
                if (isset($st[$cq]) && is_numeric($st[$cq])) {
                    $ccq = (float) $st[$cq];
                    break;
                }
            }
            $snr = null;
            if (isset($st['signal-to-noise']) && is_numeric($st['signal-to-noise'])) {
                $snr = (float) $st['signal-to-noise'];
            } elseif (isset($st['snr']) && is_numeric($st['snr'])) {
                $snr = (float) $st['snr'];
            }
            $txR = '';
            $rxR = '';
            foreach (array('tx-rate', 'tx_rate', 'tx-rate-at') as $trk) {
                if (!empty($st[$trk])) {
                    $txR = devices_rate_txt($st[$trk]);
                    break;
                }
            }
            foreach (array('rx-rate', 'rx_rate', 'rx-rate-at') as $rrk) {
                if (!empty($st[$rrk])) {
                    $rxR = devices_rate_txt($st[$rrk]);
                    break;
                }
            }
            $stations[] = array(
                'mac' => $mac,
                'signal' => $sig !== null ? devices_norm_dbm($sig, false) : null,
                'name' => isset($st['comment']) ? trim((string) $st['comment']) : (isset($st['last-ip']) ? trim((string) $st['last-ip']) : ''),
                'ccq' => $ccq,
                'sinr' => $snr,
                'latency' => devices_sta_latency($st),
                'tx_rate' => $txR,
                'rx_rate' => $rxR,
                'uptime' => isset($st['uptime']) ? (string) $st['uptime'] : null,
            );
        }
    }
    $freq = null;
    $tx = null;
    $bw = '';
    $ssid = '';
    $nf = null;
    if (is_array($wlRows)) {
        foreach ($wlRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (isset($row['frequency']) && is_numeric($row['frequency'])) {
                $freq = (float) $row['frequency'];
            } elseif (isset($row['channel']) && preg_match('/(\d{3,5})/', (string) $row['channel'], $cm)) {
                $freq = (float) $cm[1];
            }
            if (isset($row['tx-power'])) {
                $tx = (string) $row['tx-power'];
            }
            foreach (array('channel-width', 'channel_width', 'bandwidth') as $bk) {
                if (!empty($row[$bk])) {
                    $bw = trim((string) $row[$bk]);
                    break;
                }
            }
            foreach (array('ssid', 'configuration') as $sk) {
                if (!empty($row[$sk]) && !is_array($row[$sk])) {
                    $ssid = trim((string) $row[$sk]);
                    break;
                }
            }
            foreach (array('noise-floor', 'noisefloor', 'noise') as $nk) {
                if (isset($row[$nk]) && preg_match('/-?\d+/', (string) $row[$nk], $nm3)) {
                    $nf = devices_norm_dbm($nm3[0], true);
                    break;
                }
            }
            if ($freq !== null) {
                break;
            }
        }
    }
    if ($noise === null && $nf !== null) {
        $noise = $nf;
    }
    $noise = devices_norm_dbm($noise, true);
    if ($noise !== null && $bestSig !== null && $noise > $bestSig) {
        $noise = devices_norm_dbm($bestSig - 25, true);
    }
    $identity = '';
    if (is_array($idRows)) {
        foreach ($idRows as $idRow) {
            if (is_array($idRow) && !empty($idRow['name'])) {
                $identity = trim((string) $idRow['name']);
                break;
            }
        }
    }
    $spectrum = devices_spectrum_empty($freq, $noise);
    if ($freq !== null && $noise !== null) {
        list($lo, $hi, $step) = devices_spectrum_band($freq);
        foreach ($spectrum as $i => $b) {
            if (abs((float) $b['f'] - (float) $freq) <= $step) {
                $spectrum[$i]['db'] = round((float) $noise, 1);
            }
        }
        // محطات متصلة على نفس التردد ترفع الانشغال المرئي حول قناتك فقط
        foreach ($stations as $st) {
            if (!is_array($st) || !isset($st['signal']) || $st['signal'] === null) {
                continue;
            }
            devices_spectrum_apply_hit($spectrum, $freq, (float) $st['signal'] - 10, 40, $lo, $hi, $step);
        }
    }
    $best = devices_spectrum_best($spectrum, $freq);
    if ($best === null && $freq !== null && $noise !== null && $noise > -85) {
        $best = $freq + (($freq < 3000) ? 5 : 20);
    }
    return array(
        'ok' => true,
        'login_ok' => 1,
        'signal_dbm' => $bestSig,
        'noise_dbm' => $noise,
        'load_pct' => $cpu,
        'tx_rate' => $tx,
        'rx_rate' => null,
        'freq_mhz' => $freq,
        'best_freq_mhz' => $best,
        'stations' => $stations,
        'station_macs' => array(),
        'live' => array(
            'uptime' => $uptime,
            'freq' => $freq,
            'ethernet' => $ethernet,
            'cpu' => $cpu,
            'ram' => $ram,
            'bandwidth' => $bw,
            'ssid' => $ssid,
            'identity' => $identity,
            'connected' => count($stations) > 0 ? 1 : 0,
            'spectrum' => $spectrum,
        ),
    );
}

function devices_mikrotik_rest_json($base, $path, $opt)
{
    $res = devices_http_request(rtrim($base, '/') . $path, $opt);
    if (empty($res['ok']) || $res['body'] === '') {
        return array(null, isset($res['code']) ? (int) $res['code'] : 0);
    }
    $body = trim((string) $res['body']);
    if ($body === '' || $body[0] === '<' || stripos($body, '<html') !== false) {
        return array(null, isset($res['code']) ? (int) $res['code'] : 0);
    }
    $j = json_decode($body, true);
    if (!is_array($j)) {
        return array(null, isset($res['code']) ? (int) $res['code'] : 0);
    }
    return array($j, isset($res['code']) ? (int) $res['code'] : 200);
}

function devices_mikrotik_bases($device)
{
    $ip = trim((string) (isset($device['mgmt_ip']) ? $device['mgmt_ip'] : ''));
    $port = devices_port($device);
    $bases = array();
    $push = function ($scheme, $p) use (&$bases, $ip) {
        if ($ip === '' || $p < 1 || $p > 65535) {
            return;
        }
        $show = !(($scheme === 'https' && $p === 443) || ($scheme === 'http' && $p === 80));
        $bases[] = $scheme . '://' . $ip . ($show ? (':' . $p) : '');
    };
    $push(($port === 443) ? 'https' : 'http', $port);
    if ($port !== 443) {
        $push('https', $port);
    }
    if ($port !== 80) {
        $push('http', 80);
    }
    if ($port !== 443) {
        $push('https', 443);
    }
    return array_values(array_unique($bases));
}

function devices_poll_mikrotik_rest($device, $user, $pass)
{
    $opt = array(
        'user' => $user,
        'pass' => $pass,
        'timeout' => 4,
        'headers' => array('Accept: application/json'),
        'auth_basic' => 1,
    );
    $authFail = false;
    $sawHttp = false;
    foreach (devices_mikrotik_bases($device) as $base) {
        list($resource, $code) = devices_mikrotik_rest_json($base, '/rest/system/resource', $opt);
        if ($code === 401 || $code === 403) {
            $authFail = true;
            $sawHttp = true;
            continue;
        }
        if ($code > 0) {
            $sawHttp = true;
        }
        if (!is_array($resource)) {
            // بعض الأجهزة ترجع مصفوفة عنصر واحد
            continue;
        }
        if (isset($resource[0]) && is_array($resource[0]) && !isset($resource['uptime']) && !isset($resource['cpu-load'])) {
            $resource = $resource[0];
        }
        if (!isset($resource['uptime']) && !isset($resource['cpu-load']) && !isset($resource['version'])) {
            continue;
        }
        list($ifj) = devices_mikrotik_rest_json($base, '/rest/interface', $opt);
        list($ethJ) = devices_mikrotik_rest_json($base, '/rest/interface/ethernet', $opt);
        list($regJ) = devices_mikrotik_rest_json($base, '/rest/interface/wireless/registration-table', $opt);
        if (!is_array($regJ)) {
            list($regJ) = devices_mikrotik_rest_json($base, '/rest/interface/wifi/registration-table', $opt);
        }
        $wl = array();
        foreach (array('/rest/interface/wireless', '/rest/interface/wifi', '/rest/interface/wifiwave2') as $path) {
            list($wj) = devices_mikrotik_rest_json($base, $path, $opt);
            if (is_array($wj)) {
                $wl = isset($wj[0]) ? $wj : array($wj);
                break;
            }
        }
        list($idJ) = devices_mikrotik_rest_json($base, '/rest/system/identity', $opt);
        $idRows = array();
        if (is_array($idJ)) {
            $idRows = isset($idJ['name']) ? array($idJ) : (isset($idJ[0]) ? $idJ : array($idJ));
        }
        $ifRows = is_array($ifj) ? $ifj : array();
        $ethRows = is_array($ethJ) ? $ethJ : array();
        $regRows = is_array($regJ) ? $regJ : array();
        return devices_mikrotik_parse_poll($resource, $ifRows, $ethRows, $regRows, $wl, $idRows);
    }
    if ($authFail) {
        return array('ok' => false, 'login_ok' => 0, 'error' => 'login_failed');
    }
    if ($sawHttp) {
        return array('ok' => false, 'login_ok' => 0, 'error' => 'rest_disabled');
    }
    return array('ok' => false, 'login_ok' => 0, 'error' => 'mikrotik_unreachable');
}

function devices_poll_mikrotik_api($device, $user, $pass)
{
    $ip = trim((string) (isset($device['mgmt_ip']) ? $device['mgmt_ip'] : ''));
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
        return array('ok' => false, 'login_ok' => 0, 'error' => 'bad_ip');
    }
    $cfgPort = isset($device['mgmt_port']) ? (int) $device['mgmt_port'] : 0;
    $ports = array();
    if ($cfgPort === 8728 || $cfgPort === 8729) {
        $ports[] = $cfgPort;
    }
    $ports[] = 8728;
    $ports = array_values(array_unique($ports));
    $lastErr = 'api_unreachable';
    foreach ($ports as $port) {
        $errno = 0;
        $errstr = '';
        $fp = @fsockopen($ip, $port, $errno, $errstr, 3);
        if (!is_resource($fp)) {
            $lastErr = 'api_unreachable';
            continue;
        }
        stream_set_timeout($fp, 5);
        if (!devices_ros_login($fp, $user, $pass)) {
            fclose($fp);
            $lastErr = 'login_failed';
            continue;
        }
        $resRows = devices_ros_query($fp, array('/system/resource/print'));
        $resource = isset($resRows[0]) && is_array($resRows[0]) ? $resRows[0] : array();
        if (!$resource) {
            fclose($fp);
            $lastErr = 'login_failed';
            continue;
        }
        $ifRows = devices_ros_query($fp, array('/interface/print', '=.proplist=name,type,running,rx-error,tx-error,rx-drop,tx-drop'));
        $ethRows = devices_ros_query($fp, array('/interface/ethernet/print', '=.proplist=name,speed,rate,sfp-rate'));
        $regRows = devices_ros_query($fp, array('/interface/wireless/registration-table/print'));
        if (!$regRows) {
            $regRows = devices_ros_query($fp, array('/interface/wifi/registration-table/print'));
        }
        $wlRows = devices_ros_query($fp, array('/interface/wireless/print'));
        if (!$wlRows) {
            $wlRows = devices_ros_query($fp, array('/interface/wifi/print'));
        }
        $idRows = devices_ros_query($fp, array('/system/identity/print'));
        fclose($fp);
        return devices_mikrotik_parse_poll($resource, $ifRows, $ethRows, $regRows, $wlRows, $idRows);
    }
    return array('ok' => false, 'login_ok' => 0, 'error' => $lastErr);
}

function devices_poll_mikrotik($device)
{
    $user = trim((string) $device['username']);
    $pass = (string) $device['password'];
    if ($user === '') {
        $user = 'admin';
    }
    $rest = devices_poll_mikrotik_rest($device, $user, $pass);
    if (!empty($rest['ok'])) {
        $rest['via'] = 'rest';
        return $rest;
    }
    $api = devices_poll_mikrotik_api($device, $user, $pass);
    if (!empty($api['ok'])) {
        $api['via'] = 'api';
        return $api;
    }
    // إذا الـ API رفض الباسورد فهو فشل دخول حقيقي؛ غير ذلك غالباً REST مطفي والجهاز حي بالبنق فقط
    if (isset($api['error']) && $api['error'] === 'login_failed') {
        return $api;
    }
    if (isset($rest['error']) && $rest['error'] === 'login_failed') {
        return $rest;
    }
    return array(
        'ok' => false,
        'login_ok' => 0,
        'error' => isset($rest['error']) ? $rest['error'] : (isset($api['error']) ? $api['error'] : 'mikrotik_unreachable'),
    );
}

function devices_spectrum_band($freq)
{
    $freq = ($freq !== null && $freq !== '') ? (float) $freq : 5500;
    if ($freq < 3000) {
        return array(2412, 2484, 5);
    }
    return array(4920, 6200, 20);
}

function devices_spectrum_empty($freq, $noise)
{
    list($lo, $hi, $step) = devices_spectrum_band($freq);
    $floor = ($noise !== null && $noise !== '') ? (float) $noise : -98;
    $bins = array();
    for ($f = $lo; $f <= $hi; $f += $step) {
        $bins[] = array('f' => (int) $f, 'db' => round($floor, 1));
    }
    return $bins;
}

function devices_spectrum_apply_hit(&$bins, $freq, $db, $width, $lo, $hi, $step)
{
    if ($freq === null || $db === null) {
        return;
    }
    $freq = (float) $freq;
    $db = (float) $db;
    $width = max($step, (float) $width);
    foreach ($bins as $i => $b) {
        $f = (float) $b['f'];
        if ($f < $lo || $f > $hi) {
            continue;
        }
        $dist = abs($f - $freq);
        if ($dist > $width) {
            continue;
        }
        $boost = max(0, $db - (float) $bins[$i]['db']) * exp(-($dist * $dist) / (2 * ($width * 0.35) * ($width * 0.35)));
        if ($boost > 0.2) {
            $bins[$i]['db'] = round((float) $bins[$i]['db'] + $boost, 1);
        }
    }
}

function devices_spectrum_best($bins, $fallback)
{
    if (!is_array($bins) || !$bins) {
        return $fallback;
    }
    $bestF = null;
    $bestDb = 100;
    foreach ($bins as $b) {
        if (!is_array($b) || !isset($b['f']) || !isset($b['db'])) {
            continue;
        }
        $db = (float) $b['db'];
        if ($db < $bestDb) {
            $bestDb = $db;
            $bestF = (float) $b['f'];
        }
    }
    return $bestF !== null ? $bestF : $fallback;
}

function devices_ubiquiti_spectrum($base, $user, $pass, $cookie, $freq, $noise, $bw)
{
    // لا نستدعي survey.cgi / survey.json.cgi: على أجهزة M تعمل مسح قنوات
    // وتفصل كل المشتركين وتوقف قراءة النويز حتى الريموت.
    unset($base, $user, $pass, $cookie, $bw);
    $bins = devices_spectrum_empty($freq, $noise);
    if ($freq !== null && $noise !== null) {
        list($lo, $hi, $step) = devices_spectrum_band($freq);
        foreach ($bins as $i => $b) {
            if (abs((float) $b['f'] - (float) $freq) <= $step) {
                $bins[$i]['db'] = round((float) $noise, 1);
            }
        }
        unset($lo, $hi);
    }
    return $bins;
}

function devices_suggest_best_freq($poll)
{
    if (!is_array($poll)) {
        return null;
    }
    if (!empty($poll['live']['spectrum']) && is_array($poll['live']['spectrum'])) {
        $fromBins = devices_spectrum_best($poll['live']['spectrum'], null);
        if ($fromBins !== null) {
            return (float) $fromBins;
        }
    }
    if (isset($poll['best_freq_mhz']) && $poll['best_freq_mhz'] !== null && $poll['best_freq_mhz'] !== '') {
        return (float) $poll['best_freq_mhz'];
    }
    if (isset($poll['freq_mhz']) && $poll['freq_mhz'] !== null && $poll['freq_mhz'] !== '') {
        $freq = (float) $poll['freq_mhz'];
        $noise = isset($poll['noise_dbm']) ? (float) $poll['noise_dbm'] : null;
        $sig = isset($poll['signal_dbm']) ? (float) $poll['signal_dbm'] : null;
        $step = ($freq < 3000) ? 5 : 20;
        if ($noise !== null && $noise > -82) {
            return $freq + $step;
        }
        if ($sig !== null && $noise !== null) {
            $snr = $sig - $noise;
            if ($snr < 18) {
                return $freq + $step;
            }
        }
        return $freq;
    }
    return null;
}

function devices_scan_range($pdo, $type, $from, $to, $user, $pass, $port)
{
    $type = devices_canonical_type($type);
    if ($type === '') {
        return array(array(), 'type');
    }
    $a = ip2long(trim((string) $from));
    $b = ip2long(trim((string) $to));
    if ($a === false || $b === false) {
        return array(array(), 'ip');
    }
    if ($b < $a) {
        $tmp = $a;
        $a = $b;
        $b = $tmp;
    }
    if (($b - $a) > 31) {
        $b = $a + 31;
    }
    $port = (int) $port;
    $probe = $port > 0 ? $port : ($type === 'ubiquiti' ? 443 : 80);
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 1;
    $hits = array();
    $polled = 0;
    for ($i = $a; $i <= $b; $i++) {
        $ip = long2ip($i);
        $exists = 0;
        try {
            $ex = $pdo->prepare('SELECT id FROM network_devices WHERE tenant_id = :t AND mgmt_ip = :ip LIMIT 1');
            $ex->execute(array(':t' => $tid, ':ip' => $ip));
            if ($ex->fetchColumn()) {
                $exists = 1;
            }
        } catch (Exception $e) {
        }
        $errno = 0;
        $errstr = '';
        $fp = @fsockopen($ip, $probe, $errno, $errstr, 0.35);
        if (!is_resource($fp)) {
            continue;
        }
        fclose($fp);
        $login = null;
        $freq = null;
        if ($polled < 12) {
            $fake = array(
                'mgmt_ip' => $ip,
                'mgmt_port' => $port,
                'device_type' => $type,
                'username' => $user,
                'password' => $pass,
            );
            if ($type === 'ubiquiti') {
                $poll = devices_poll_ubiquiti($fake);
            } elseif ($type === 'mikrotik') {
                $poll = devices_poll_mikrotik($fake);
            } else {
                $poll = devices_poll_mimosa($fake);
            }
            $polled++;
            if (!empty($poll['ok'])) {
                $login = 1;
                if (isset($poll['freq_mhz']) && $poll['freq_mhz'] !== null && $poll['freq_mhz'] !== '') {
                    $freq = $poll['freq_mhz'];
                }
            } elseif (isset($poll['login_ok'])) {
                $login = (int) $poll['login_ok'];
            } else {
                $login = 0;
            }
        }
        $hits[] = array(
            'ip' => $ip,
            'port' => $port,
            'type' => $type,
            'login_ok' => $login,
            'freq' => $freq,
            'exists' => $exists,
        );
        if (count($hits) >= 16) {
            break;
        }
    }
    return array($hits, '');
}

function devices_fmt_dur($sec)
{
    $sec = (int) $sec;
    if ($sec < 0) {
        $sec = 0;
    }
    $d = (int) floor($sec / 86400);
    $h = (int) floor(($sec % 86400) / 3600);
    $m = (int) floor(($sec % 3600) / 60);
    $parts = array();
    if ($d > 0) {
        $parts[] = $d . ' يوم';
    }
    if ($h > 0) {
        $parts[] = $h . ' ساعات';
    }
    if ($m > 0 || !$parts) {
        $parts[] = $m . ' د';
    }
    return implode(' ', $parts);
}

function devices_uptime_seconds($raw)
{
    if ($raw === null || $raw === '') {
        return null;
    }
    if (is_numeric($raw)) {
        return max(0, (int) $raw);
    }
    $s = trim((string) $raw);
    if (preg_match('/^(\d+)\s*D\s+(\d{1,2}):(\d{2}):(\d{2})$/i', $s, $m)) {
        return ((int) $m[1] * 86400) + ((int) $m[2] * 3600) + ((int) $m[3] * 60) + (int) $m[4];
    }
    $sec = 0;
    $hit = false;
    if (preg_match('/(\d+)\s*يوم/u', $s, $m)) {
        $sec += ((int) $m[1]) * 86400;
        $hit = true;
    }
    if (preg_match('/(\d+)\s*ساع/u', $s, $m)) {
        $sec += ((int) $m[1]) * 3600;
        $hit = true;
    }
    if (preg_match('/(\d+)\s*د/u', $s, $m)) {
        $sec += ((int) $m[1]) * 60;
        $hit = true;
    }
    return $hit ? $sec : null;
}

function devices_uptime_clock($raw)
{
    $sec = devices_uptime_seconds($raw);
    if ($sec === null) {
        return '—';
    }
    $d = (int) floor($sec / 86400);
    $h = (int) floor(($sec % 86400) / 3600);
    $m = (int) floor(($sec % 3600) / 60);
    $s = (int) ($sec % 60);
    $clock = sprintf('%02d:%02d:%02d', $h, $m, $s);
    if ($d > 0) {
        return $d . 'D ' . $clock;
    }
    return $clock;
}

function devices_rate_m($v)
{
    $t = devices_rate_txt($v);
    if ($t === '') {
        return '—';
    }
    if (preg_match('/[GM]$/i', $t)) {
        return strtoupper($t);
    }
    return $t . 'M';
}

function devices_signal_pair($local, $remote)
{
    $a = ($local !== null && $local !== '' && is_numeric($local)) ? (string) ((int) round((float) $local)) : '';
    $b = ($remote !== null && $remote !== '' && is_numeric($remote)) ? (string) ((int) round((float) $remote)) : '';
    if ($a === '' && $b === '') {
        return '—';
    }
    if ($b === '') {
        return $a;
    }
    if ($a === '') {
        return $b;
    }
    return $a . '/' . $b;
}

function devices_dur_text($raw)
{
    if ($raw === null || $raw === '') {
        return '—';
    }
    if (is_numeric($raw)) {
        return devices_fmt_dur((int) $raw);
    }
    $s = trim((string) $raw);
    if (preg_match('/^(\d+)\s*s?$/i', $s, $m)) {
        return devices_fmt_dur((int) $m[1]);
    }
    return $s;
}

function devices_cpu_pct($v)
{
    if ($v === null || $v === '' || !is_numeric($v)) {
        return null;
    }
    $n = (float) $v;
    if ($n > 0 && $n <= 1) {
        $n = $n * 100;
    }
    if ($n < 0 || $n > 100) {
        return null;
    }
    return (int) round($n);
}

/**
 * تطبيع dBm: القيم الموجبة الشائعة (مثل 95) تصير -95، والنويز لازم يكون أوطأ من الإشارة.
 */
function devices_norm_dbm($v, $asNoise = false)
{
    if ($v === null || $v === '') {
        return null;
    }
    if (!is_numeric($v) && is_string($v) && preg_match('/-?\d+(?:\.\d+)?/', $v, $nm)) {
        $v = $nm[0];
    }
    if (!is_numeric($v)) {
        return null;
    }
    $n = (float) $v;
    if ($n > 0 && $n <= 120) {
        $n = -$n;
    }
    if ($n > 0 || $n < -120) {
        return null;
    }
    if ($asNoise && $n > -40) {
        // نويز أعلى من -40 غير منطقي لراديو خارجي — غالباً حقل غلط
        return null;
    }
    return round($n, 1);
}

function devices_phy_rate_from_idx($idx, $nss, $bwMhz)
{
    if (!is_numeric($idx) || !is_numeric($nss)) {
        return '';
    }
    $idx = (int) $idx;
    $nss = (int) $nss;
    if ($nss < 1) {
        $nss = 1;
    }
    $bw = is_numeric($bwMhz) ? (int) $bwMhz : 20;
    if ($bw <= 0) {
        $bw = 20;
    }
    $base = null;
    if ($idx >= 0 && $idx <= 9) {
        $vht20 = array(6.5, 13, 19.5, 26, 39, 52, 58.5, 65, 78, null);
        $vht40 = array(13.5, 27, 40.5, 54, 81, 108, 121.5, 135, 162, 180);
        $vht80 = array(29.3, 58.5, 87.8, 117, 175.5, 234, 263.3, 292.5, 351, 390);
        if ($bw >= 80) {
            $base = $vht80[$idx];
        } elseif ($bw >= 40) {
            $base = $vht40[$idx];
        } else {
            $base = $vht20[$idx];
        }
        if ($base === null) {
            return '';
        }
        $base = $base * $nss;
    } elseif ($idx >= 0 && $idx <= 31) {
        $htNss = (int) floor($idx / 8) + 1;
        $htMcs = $idx % 8;
        $ht20 = array(6.5, 13, 19.5, 26, 39, 52, 58.5, 65);
        $ht40 = array(13.5, 27, 40.5, 54, 81, 108, 121.5, 135);
        $one = ($bw >= 40) ? $ht40[$htMcs] : $ht20[$htMcs];
        $base = $one * $htNss;
    }
    if ($base === null || $base <= 0) {
        return '';
    }
    // Short GI مثل واجهة AirOS: 65 تصير 72.2 و 130 تصير 144.4
    $rate = $base * 10 / 9;
    return devices_rate_txt($rate);
}

function devices_sta_latency($sta)
{
    if (!is_array($sta)) {
        return null;
    }
    foreach (array('tx_latency', 'latency', 'rx_latency', 'tx-latency') as $lk) {
        if (isset($sta[$lk]) && is_numeric($sta[$lk])) {
            return round((float) $sta[$lk], 1);
        }
    }
    if (!empty($sta['remote']) && is_array($sta['remote'])) {
        foreach (array('tx_latency', 'latency', 'rx_latency') as $lk) {
            if (isset($sta['remote'][$lk]) && is_numeric($sta['remote'][$lk])) {
                return round((float) $sta['remote'][$lk], 1);
            }
        }
    }
    return null;
}

function devices_latency_tone($v)
{
    if ($v === null || $v === '' || !is_numeric($v)) {
        return '';
    }
    $n = (float) $v;
    if ($n <= 3) {
        return 'ok';
    }
    if ($n <= 6) {
        return 'mid';
    }
    return 'bad';
}

function devices_rate_txt($v)
{
    if ($v === null || $v === '' || is_array($v)) {
        return '';
    }
    $s = trim((string) $v);
    if ($s === '' || $s === '0' || strtolower($s) === 'null') {
        return '';
    }
    // رقم الريت فقط (مثل 72 أو 1.2G) — بدون MCS / 20 / 40 / SI / MHz
    if (preg_match('/(\d+(?:\.\d+)?)\s*(gbps|gb\/s|gbit|gb)\b/i', $s, $m)) {
        $n = (float) $m[1];
        if ($n == (int) $n) {
            return ((int) $n) . 'G';
        }
        return rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.') . 'G';
    }
    if (preg_match('/(\d+(?:\.\d+)?)\s*(mbps|mb\/s|mbit|mb)\b/i', $s, $m)) {
        $n = (float) $m[1];
        if ($n >= 1000) {
            $g = $n / 1000;
            if ($g == (int) $g) {
                return ((int) $g) . 'G';
            }
            return rtrim(rtrim(number_format($g, 1, '.', ''), '0'), '.') . 'G';
        }
        if ($n == (int) $n) {
            return (string) ((int) $n);
        }
        return rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.');
    }
    $s = preg_replace('/\b(mcs|ht|vht|he|eht)\s*-?\s*\d+(\.\d+)?/i', ' ', $s);
    $s = preg_replace('/\b(si|gi|sgi)\b/i', ' ', $s);
    $s = preg_replace('/\b(20|40|80|160)\s*m?hz?\b/i', ' ', $s);
    $s = preg_replace('/\bmhz\b/i', ' ', $s);
    $s = trim(preg_replace('/\s+/', ' ', $s));
    if (preg_match('/(\d+(?:\.\d+)?)/', $s, $m)) {
        $n = (float) $m[1];
        if ($n <= 0) {
            return '';
        }
        if ($n >= 1000) {
            $g = $n / 1000;
            if ($g == (int) $g) {
                return ((int) $g) . 'G';
            }
            return rtrim(rtrim(number_format($g, 1, '.', ''), '0'), '.') . 'G';
        }
        if ($n == (int) $n) {
            return (string) ((int) $n);
        }
        return rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.');
    }
    return '';
}

function devices_rates_pair($tx, $rx)
{
    $a = devices_rate_txt($tx);
    $b = devices_rate_txt($rx);
    if ($a === '' && $b === '') {
        return '';
    }
    return ($a !== '' ? $a : '—') . '/' . ($b !== '' ? $b : '—');
}

function devices_eth_label($speed)
{
    $s = strtolower(trim((string) $speed));
    if ($s === '' || $s === '0' || $s === '-' || $s === 'unknown') {
        return '';
    }
    if (preg_match('/(\d+(?:\.\d+)?)\s*(gbps|gb|g|mbps|mb|m)?/i', $s, $m)) {
        $n = (float) $m[1];
        $u = isset($m[2]) ? strtolower($m[2]) : '';
        if ($u === 'g' || $u === 'gb' || $u === 'gbps' || $n >= 1000) {
            $g = ($u === 'g' || $u === 'gb' || $u === 'gbps') ? $n : ($n / 1000);
            $g = (int) round($g);
            if ($g < 1) {
                $g = 1;
            }
            return $g . 'G';
        }
        return (int) round($n) . 'M';
    }
    return strtoupper($s);
}

function devices_snap_from_poll($poll, $stations)
{
    $live = (isset($poll['live']) && is_array($poll['live'])) ? $poll['live'] : array();
    $speed = '';
    $errTxt = '';
    $eth = isset($live['ethernet']) && is_array($live['ethernet']) ? $live['ethernet'] : array();
    foreach ($eth as $if) {
        if (!is_array($if)) {
            continue;
        }
        $sp = isset($if['speed']) ? trim((string) $if['speed']) : '';
        if ($sp !== '' && $sp !== '0') {
            $nmEth = isset($if['name']) ? strtolower((string) $if['name']) : '';
            if ($speed === '' || strpos($nmEth, 'eth') !== false || $nmEth === 'lan' || $nmEth === 'ethernet') {
                $speed = $sp;
            }
        }
        $en = isset($if['errors']) ? (int) $if['errors'] : 0;
        $down = isset($if['up']) && !(int) $if['up'];
        if ($en > 0 || $down) {
            $nm = isset($if['name']) ? (string) $if['name'] : '';
            $errTxt = trim($nm . ($en > 0 ? (' ' . $en) : '') . ($down ? ' down' : ''));
        }
    }
    $onlineN = 0;
    if (is_array($stations)) {
        $onlineN = count($stations);
    }
    $ethOut = array();
    foreach ($eth as $if) {
        if (!is_array($if)) {
            continue;
        }
        $ethOut[] = array(
            'name' => isset($if['name']) ? (string) $if['name'] : '',
            'up' => !empty($if['up']) ? 1 : 0,
            'speed' => devices_eth_label(isset($if['speed']) ? $if['speed'] : ''),
            'errors' => isset($if['errors']) ? (int) $if['errors'] : 0,
        );
    }
    return array(
        'cpu' => devices_cpu_pct(isset($live['cpu']) ? $live['cpu'] : null),
        'ram' => isset($live['ram']) && $live['ram'] !== null && $live['ram'] !== '' ? (int) round((float) $live['ram']) : null,
        'uptime' => devices_dur_text(isset($live['uptime_sec']) ? $live['uptime_sec'] : (isset($live['uptime']) ? $live['uptime'] : '')),
        'eth_speed' => devices_eth_label($speed),
        'ethernet' => $ethOut,
        'ssid' => isset($live['ssid']) ? (string) $live['ssid'] : '',
        'bandwidth' => isset($live['bandwidth']) ? (string) $live['bandwidth'] : '',
        'identity' => isset($live['identity']) ? (string) $live['identity'] : '',
        'link_name' => isset($live['link_name']) ? (string) $live['link_name'] : '',
        'connected' => array_key_exists('connected', $live) ? (!empty($live['connected']) ? 1 : 0) : null,
        'eth_error' => $errTxt,
        'clients' => $onlineN,
        'spectrum' => (!empty($live['spectrum']) && is_array($live['spectrum'])) ? $live['spectrum'] : array(),
    );
}

function devices_ccq_cache_path($tenantId, $mac)
{
    return devices_cache_dir() . '/cpeccq_' . (int) $tenantId . '_' . devices_mac_fold($mac) . '.json';
}

function devices_ccq_cache_get($tenantId, $mac)
{
    $path = devices_ccq_cache_path($tenantId, $mac);
    if (!is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($j) || empty($j['at'])) {
        return null;
    }
    $ttl = !empty($j['ok']) ? 90 : 60;
    if ((time() - (int) $j['at']) > $ttl) {
        return null;
    }
    return $j;
}

function devices_ccq_cache_set($tenantId, $mac, $ok, $ccq)
{
    $payload = json_encode(array(
        'ok' => $ok ? 1 : 0,
        'ccq' => $ccq,
        'at' => time(),
    ));
    if ($payload) {
        @file_put_contents(devices_ccq_cache_path($tenantId, $mac), $payload, LOCK_EX);
    }
}

function devices_ccq_norm($v)
{
    if ($v === null || $v === '' || !is_numeric($v)) {
        return null;
    }
    $n = (float) $v;
    if ($n > 100) {
        $n = $n / 10;
    }
    if ($n < 0 || $n > 100) {
        return null;
    }
    return round($n, 1);
}

function devices_cpe_read_ccq($ip, $user, $passwords)
{
    $ip = trim((string) $ip);
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP) || !is_array($passwords) || !$passwords) {
        return null;
    }
    if ($user === '') {
        $user = 'ubnt';
    }
    foreach ($passwords as $pass) {
        $pass = (string) $pass;
        if ($pass === '') {
            continue;
        }
        $base = 'http://' . $ip;
        $auth = devices_ubiquiti_login($base, $user, $pass);
        if (empty($auth['ok'])) {
            $base = 'https://' . $ip;
            $auth = devices_ubiquiti_login($base, $user, $pass);
        }
        if (empty($auth['ok'])) {
            continue;
        }
        $cookie = !empty($auth['cookie']) ? (string) $auth['cookie'] : '';
        if (!empty($auth['base'])) {
            $base = rtrim((string) $auth['base'], '/');
        }
        $j = devices_ubiquiti_status($base, $user, $pass, $cookie);
        if (!is_array($j)) {
            continue;
        }
        if (isset($j['wireless']['ccq'])) {
            return devices_ccq_norm($j['wireless']['ccq']);
        }
        if (isset($j['wireless']['polling']['quality'])) {
            return devices_ccq_norm($j['wireless']['polling']['quality']);
        }
        return null;
    }
    return null;
}

function devices_fill_missing_ccq($pdo, $device, &$stations)
{
    if (!$pdo || !is_array($device) || !is_array($stations) || !$stations) {
        return;
    }
    $need = false;
    foreach ($stations as $s) {
        if (is_array($s) && (!isset($s['ccq']) || $s['ccq'] === null || $s['ccq'] === '')) {
            $need = true;
            break;
        }
    }
    if (!$need) {
        return;
    }
    $tid = isset($device['tenant_id']) ? (int) $device['tenant_id'] : 0;
    if ($tid <= 0) {
        return;
    }
    if (!function_exists('cpe_agency_pass_list')) {
        $cpeFile = __DIR__ . '/cpe_check.php';
        if (is_file($cpeFile)) {
            require_once $cpeFile;
        }
    }
    $byMac = array();
    try {
        $st = $pdo->query('SELECT tenant_id, username, mac_address, framed_ip FROM sas_users_cache WHERE mac_address IS NOT NULL AND mac_address <> "" AND framed_ip IS NOT NULL AND framed_ip <> ""');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $sr) {
            $fold = devices_mac_fold($sr['mac_address']);
            if ($fold === '') {
                continue;
            }
            if (!isset($byMac[$fold])) {
                $byMac[$fold] = array();
            }
            $byMac[$fold][] = $sr;
        }
    } catch (Exception $e) {
        return;
    }
    $cpeUser = 'ubnt';
    if (function_exists('cpe_agency_creds')) {
        list($cpeUser) = cpe_agency_creds($pdo, $tid);
        if ($cpeUser === '') {
            $cpeUser = 'ubnt';
        }
    }
    $fetched = 0;
    foreach ($stations as $i => $s) {
        if (!is_array($s) || (isset($s['ccq']) && $s['ccq'] !== null && $s['ccq'] !== '')) {
            continue;
        }
        $mac = isset($s['mac']) ? (string) $s['mac'] : '';
        $fold = devices_mac_fold($mac);
        if ($fold === '') {
            continue;
        }
        $cached = devices_ccq_cache_get($tid, $mac);
        if (is_array($cached)) {
            if (!empty($cached['ok']) && isset($cached['ccq']) && $cached['ccq'] !== null && $cached['ccq'] !== '') {
                $stations[$i]['ccq'] = $cached['ccq'];
            }
            continue;
        }
        if ($fetched >= 8) {
            continue;
        }
        $cands = isset($byMac[$fold]) && is_array($byMac[$fold]) ? $byMac[$fold] : array();
        if (!$cands) {
            devices_ccq_cache_set($tid, $mac, false, null);
            continue;
        }
        usort($cands, function ($a, $b) use ($tid) {
            $as = ((int) $a['tenant_id'] === $tid) ? 0 : 1;
            $bs = ((int) $b['tenant_id'] === $tid) ? 0 : 1;
            if ($as === $bs) {
                return 0;
            }
            return ($as < $bs) ? -1 : 1;
        });
        $fetched++;
        $ccq = null;
        $triedIp = array();
        foreach ($cands as $sub) {
            $ip = !empty($sub['framed_ip']) ? trim((string) $sub['framed_ip']) : '';
            if ($ip === '' || isset($triedIp[$ip])) {
                continue;
            }
            $triedIp[$ip] = 1;
            $passes = array();
            $rowCpe = null;
            $subTid = !empty($sub['tenant_id']) ? (int) $sub['tenant_id'] : $tid;
            if (!empty($sub['username'])) {
                try {
                    $stC = $pdo->prepare('SELECT * FROM subscriber_cpe WHERE tenant_id = :t AND username = :u LIMIT 1');
                    $stC->execute(array(':t' => $subTid, ':u' => (string) $sub['username']));
                    $rowCpe = $stC->fetch(PDO::FETCH_ASSOC);
                } catch (Exception $eC) {
                    $rowCpe = null;
                }
            }
            if (is_array($rowCpe) && !empty($rowCpe['pass_custom'])) {
                $passes[] = (string) $rowCpe['pass_custom'];
            }
            if (function_exists('cpe_sub_pass_extra') && is_array($rowCpe)) {
                foreach (cpe_sub_pass_extra($rowCpe) as $extra) {
                    if ($extra !== '' && !in_array($extra, $passes, true)) {
                        $passes[] = $extra;
                    }
                }
            }
            if (function_exists('cpe_agency_pass_list')) {
                foreach (cpe_agency_pass_list($pdo, $subTid) as $agencyPass) {
                    if ($agencyPass !== '' && !in_array($agencyPass, $passes, true)) {
                        $passes[] = $agencyPass;
                    }
                }
                if ($subTid !== $tid) {
                    foreach (cpe_agency_pass_list($pdo, $tid) as $agencyPass) {
                        if ($agencyPass !== '' && !in_array($agencyPass, $passes, true)) {
                            $passes[] = $agencyPass;
                        }
                    }
                }
            }
            if (!$passes) {
                continue;
            }
            $tryUser = $cpeUser;
            if (function_exists('cpe_agency_creds')) {
                list($tryUser) = cpe_agency_creds($pdo, $subTid);
                if ($tryUser === '') {
                    $tryUser = $cpeUser !== '' ? $cpeUser : 'ubnt';
                }
            }
            $ccq = devices_cpe_read_ccq($ip, $tryUser, $passes);
            if ($ccq !== null) {
                break;
            }
        }
        if ($ccq !== null) {
            $stations[$i]['ccq'] = $ccq;
            devices_ccq_cache_set($tid, $mac, true, $ccq);
        } else {
            devices_ccq_cache_set($tid, $mac, false, null);
        }
    }
}

function devices_sync_clients($pdo, $device, $stations)
{
    if (!$pdo || !is_array($device) || empty($device['id'])) {
        return;
    }
    $deviceId = (int) $device['id'];
    $tid = isset($device['tenant_id']) ? (int) $device['tenant_id'] : (function_exists('current_tenant_id') ? (int) current_tenant_id() : 1);
    $now = date('Y-m-d H:i:s');
    $seen = array();
    if (!is_array($stations)) {
        $stations = array();
    }
    foreach ($stations as $s) {
        if (!is_array($s) || empty($s['mac'])) {
            continue;
        }
        $mac = devices_normalize_mac((string) $s['mac']);
        if ($mac === '') {
            continue;
        }
        $seen[] = $mac;
        $up = '';
        $upSec = null;
        if (isset($s['uptime']) && $s['uptime'] !== null && $s['uptime'] !== '') {
            if (is_numeric($s['uptime'])) {
                $upSec = (int) $s['uptime'];
                $up = devices_fmt_dur($upSec);
            } else {
                $up = (string) $s['uptime'];
                $upSec = devices_uptime_seconds($up);
            }
        }
        $name = isset($s['name']) ? trim((string) $s['name']) : '';
        try {
            $txR = isset($s['tx_rate']) ? devices_rate_txt($s['tx_rate']) : '';
            $rxR = isset($s['rx_rate']) ? devices_rate_txt($s['rx_rate']) : '';
            $pdo->prepare(
                'INSERT INTO network_device_clients
                    (tenant_id, device_id, mac, sta_name, signal_dbm, signal_remote_dbm, ccq, sinr, latency_ms, tx_rate, rx_rate, uptime_txt, uptime_sec, online, last_seen_at)
                 VALUES
                    (:t, :d, :m, :n, :sig, :sigr, :ccq, :sinr, :lat, :tx, :rx, :up, :ups, 1, :seen)
                 ON DUPLICATE KEY UPDATE
                    sta_name = IF(VALUES(sta_name) = "", sta_name, VALUES(sta_name)),
                    signal_dbm = VALUES(signal_dbm),
                    signal_remote_dbm = VALUES(signal_remote_dbm),
                    ccq = IF(VALUES(ccq) IS NULL, ccq, VALUES(ccq)),
                    sinr = VALUES(sinr),
                    latency_ms = IF(VALUES(latency_ms) IS NULL, latency_ms, VALUES(latency_ms)),
                    tx_rate = IF(VALUES(tx_rate) = "", tx_rate, VALUES(tx_rate)),
                    rx_rate = IF(VALUES(rx_rate) = "", rx_rate, VALUES(rx_rate)),
                    uptime_txt = VALUES(uptime_txt),
                    uptime_sec = VALUES(uptime_sec),
                    online = 1,
                    last_seen_at = VALUES(last_seen_at)'
            )->execute(array(
                ':t' => $tid,
                ':d' => $deviceId,
                ':m' => $mac,
                ':n' => $name,
                ':sig' => isset($s['signal']) && $s['signal'] !== null && $s['signal'] !== '' ? $s['signal'] : null,
                ':sigr' => isset($s['signal_remote']) && $s['signal_remote'] !== null && $s['signal_remote'] !== '' ? $s['signal_remote'] : null,
                ':ccq' => isset($s['ccq']) && $s['ccq'] !== null && $s['ccq'] !== '' ? $s['ccq'] : null,
                ':sinr' => isset($s['sinr']) && $s['sinr'] !== null && $s['sinr'] !== '' ? $s['sinr'] : null,
                ':lat' => isset($s['latency']) && $s['latency'] !== null && $s['latency'] !== '' ? $s['latency'] : null,
                ':tx' => $txR,
                ':rx' => $rxR,
                ':up' => $up,
                ':ups' => $upSec,
                ':seen' => $now,
            ));
        } catch (Exception $e) {
        }
    }
    try {
        if ($seen) {
            $ph = array();
            $bind = array(':d' => $deviceId);
            foreach ($seen as $i => $mac) {
                $ph[] = ':m' . $i;
                $bind[':m' . $i] = $mac;
            }
            $pdo->prepare(
                'UPDATE network_device_clients SET online = 0
                 WHERE device_id = :d AND mac NOT IN (' . implode(',', $ph) . ')'
            )->execute($bind);
        } else {
            $pdo->prepare('UPDATE network_device_clients SET online = 0 WHERE device_id = :d')->execute(array(':d' => $deviceId));
        }
    } catch (Exception $e) {
    }
}

function devices_tree_clients($pdo, $deviceId)
{
    $rows = devices_clients_for($pdo, $deviceId, false);
    $online = array();
    $recent = array();
    $now = time();
    foreach ($rows as $r) {
        if (!empty($r['online'])) {
            $online[] = $r;
            continue;
        }
        $seen = !empty($r['last_seen_at']) ? strtotime((string) $r['last_seen_at']) : 0;
        if ($seen && ($now - $seen) <= 900) {
            $recent[] = $r;
        }
    }
    return $online ? $online : $recent;
}

function devices_tree_client_view($row, $sub, $no)
{
    $user = '';
    $who = isset($row['sta_name']) ? trim((string) $row['sta_name']) : '';
    if (is_array($sub)) {
        $user = isset($sub['username']) ? (string) $sub['username'] : '';
        if ($who === '') {
            $who = trim((string) (isset($sub['display_name']) ? $sub['display_name'] : ''));
        }
        if ($who === '') {
            $who = $user;
        }
    }
    if ($who === '') {
        $who = isset($row['mac']) && $row['mac'] !== '' ? (string) $row['mac'] : '—';
    }
    $upRaw = '';
    if (isset($row['uptime_sec']) && $row['uptime_sec'] !== null && $row['uptime_sec'] !== '') {
        $upRaw = $row['uptime_sec'];
    } elseif (isset($row['uptime_txt'])) {
        $upRaw = $row['uptime_txt'];
    }
    $ccq = '—';
    if (isset($row['ccq']) && $row['ccq'] !== null && $row['ccq'] !== '' && is_numeric($row['ccq'])) {
        $ccqN = (float) $row['ccq'];
        $ccq = ($ccqN == (int) $ccqN) ? (string) ((int) $ccqN) : (string) round($ccqN, 1);
    }
    $lat = '—';
    $latTone = '';
    if (isset($row['latency_ms']) && $row['latency_ms'] !== null && $row['latency_ms'] !== '' && is_numeric($row['latency_ms'])) {
        $latN = (float) $row['latency_ms'];
        $lat = ($latN == (int) $latN) ? (string) ((int) $latN) : (string) round($latN, 1);
        $latTone = devices_latency_tone($latN);
    }
    return array(
        'no' => (int) $no,
        'name' => $who,
        'user' => $user,
        'mac' => isset($row['mac']) ? (string) $row['mac'] : '',
        'ip' => (is_array($sub) && !empty($sub['framed_ip'])) ? (string) $sub['framed_ip'] : '',
        'signal' => devices_signal_pair(
            isset($row['signal_dbm']) ? $row['signal_dbm'] : null,
            isset($row['signal_remote_dbm']) ? $row['signal_remote_dbm'] : null
        ),
        'signal_n' => (isset($row['signal_dbm']) && $row['signal_dbm'] !== null && $row['signal_dbm'] !== '' && is_numeric($row['signal_dbm'])) ? (float) $row['signal_dbm'] : null,
        'signal_r' => (isset($row['signal_remote_dbm']) && $row['signal_remote_dbm'] !== null && $row['signal_remote_dbm'] !== '' && is_numeric($row['signal_remote_dbm'])) ? (float) $row['signal_remote_dbm'] : null,
        'ccq' => $ccq,
        'latency' => $lat,
        'latency_tone' => $latTone,
        'uptime' => devices_uptime_clock($upRaw),
        'rates' => devices_rate_m(isset($row['tx_rate']) ? $row['tx_rate'] : '') . ' / ' . devices_rate_m(isset($row['rx_rate']) ? $row['rx_rate'] : ''),
        'online' => !empty($row['online']) ? 1 : 0,
    );
}

function devices_tree_image_key($type, $role, $model, $identity, $name)
{
    $hay = strtolower(trim((string) $model . ' ' . (string) $identity . ' ' . (string) $name));
    if ((string) $type === 'mimosa' || (string) $role === 'link') {
        return 'mimosa';
    }
    if ((string) $type === 'mikrotik') {
        return 'mikrotik';
    }
    if (strpos($hay, 'powerbeam') !== false || strpos($hay, 'litebeam') !== false || strpos($hay, 'nanobeam') !== false) {
        return 'powerbeam';
    }
    return 'sector';
}

function devices_clients_for($pdo, $deviceId, $onlyOnline = false)
{
    ensure_network_devices_schema($pdo);
    $device = devices_get($pdo, (int) $deviceId);
    if (!$device) {
        return array();
    }
    $sql = 'SELECT * FROM network_device_clients WHERE device_id = :d';
    if ($onlyOnline) {
        $sql .= ' AND online = 1';
    }
    $sql .= ' ORDER BY online DESC, sta_name ASC, mac ASC';
    try {
        $st = $pdo->prepare($sql);
        $st->execute(array(':d' => (int) $device['id']));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        return is_array($rows) ? $rows : array();
    } catch (Exception $e) {
        return array();
    }
}

function devices_client_search($pdo, $q)
{
    ensure_network_devices_schema($pdo);
    $q = trim((string) $q);
    if ($q === '') {
        return array();
    }
    $scope = devices_agent_scope_sql('d');
    try {
        $st = $pdo->prepare(
            'SELECT c.*, d.name AS radio_name, d.mgmt_ip
             FROM network_device_clients c
             INNER JOIN network_devices d ON d.id = c.device_id
             WHERE (c.sta_name LIKE :q OR c.mac LIKE :q OR d.name LIKE :q OR d.mgmt_ip LIKE :q)' . $scope . '
             ORDER BY c.online DESC, c.last_seen_at DESC
             LIMIT 40'
        );
        $st->execute(array(':q' => '%' . $q . '%'));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        return is_array($rows) ? $rows : array();
    } catch (Exception $e) {
        return array();
    }
}

function devices_poll($pdo, $device, $force = false)
{
    if (!is_array($device) || empty($device['id'])) {
        return array(false, 'missing');
    }
    $force = !empty($force);
    $polledAt = !empty($device['polled_at']) ? strtotime((string) $device['polled_at']) : 0;
    if (!$force && $polledAt && (time() - $polledAt) < 45) {
        return devices_poll_cached_result($device);
    }
    $lock = devices_poll_lock_handle((int) $device['id']);
    if ($lock === false) {
        return devices_poll_cached_result($device);
    }
    $ip = trim((string) $device['mgmt_ip']);
    $pingMs = devices_ping_ms($ip);
    $ping = ($pingMs === null) ? 'offline' : (((float) $pingMs > 900) ? 'timeout' : 'ok');
    $now = date('Y-m-d H:i:s');
    $type = isset($device['device_type']) ? (string) $device['device_type'] : '';
    $poll = array('ok' => false, 'login_ok' => null);
    if ($ping === 'ok' || $ping === 'timeout') {
        if (devices_canonical_type($type) === 'ubiquiti') {
            $poll = devices_poll_ubiquiti($device);
        } elseif ($type === 'mimosa') {
            $poll = devices_poll_mimosa($device);
        } elseif ($type === 'mikrotik') {
            $poll = devices_poll_mikrotik($device);
        }
    }
    $status = $ping;
    $err = null;
    $loginOk = null;
    if (array_key_exists('login_ok', $poll) && $poll['login_ok'] !== null) {
        $loginOk = (int) $poll['login_ok'];
    }
    if ($ping === 'offline') {
        $status = 'offline';
        $err = 'unreachable';
        $loginOk = null;
    } elseif ($ping === 'timeout') {
        $status = 'timeout';
        $err = 'ping_timeout';
    } elseif (!empty($poll['ok'])) {
        $status = 'ok';
        if ($loginOk === null) {
            $loginOk = 1;
        }
        if (isset($poll['load_pct']) && $poll['load_pct'] !== null && (float) $poll['load_pct'] >= 85) {
            $status = 'full_load';
        }
    } else {
        $status = ($ping === 'ok') ? 'ok' : $ping;
        if ($loginOk === null && isset($poll['error'])) {
            $loginOk = 0;
        }
        if (empty($poll['ok']) && isset($poll['error'])) {
            $err = (string) $poll['error'];
        }
    }
    $best = devices_suggest_best_freq($poll);
    if (!empty($poll['ok']) && !empty($poll['stations']) && is_array($poll['stations'])) {
        devices_fill_missing_ccq($pdo, $device, $poll['stations']);
    }
    $stations = array();
    if (!empty($poll['stations']) && is_array($poll['stations'])) {
        $stations = devices_normalize_stations($poll['stations']);
    } elseif (!empty($poll['station_macs']) && is_array($poll['station_macs'])) {
        $stations = devices_normalize_stations($poll['station_macs']);
    }
    $stationJson = $stations ? json_encode($stations) : null;
    $snap = devices_snap_from_poll($poll, $stations);
    $snapJson = json_encode($snap);
    $macUpdate = null;
    if (!empty($poll['device_mac'])) {
        $macUpdate = devices_normalize_mac((string) $poll['device_mac']);
    }
    $sql = 'UPDATE network_devices SET
            status = :status,
            ping_ms = :ping,
            login_ok = :login,
            last_seen_at = :seen,
            last_error = :err,
            signal_dbm = :sig,
            noise_dbm = :noise,
            load_pct = :load,
            tx_rate = :tx,
            rx_rate = :rx,
            freq_mhz = :freq,
            best_freq_mhz = :best,
            station_macs = :stas,
            live_snap = :snap,
            polled_at = :polled,
            updated_at = :upd';
    $params = array(
        ':status' => $status,
        ':ping' => $pingMs,
        ':login' => $loginOk,
        ':seen' => ($status === 'offline') ? (isset($device['last_seen_at']) ? $device['last_seen_at'] : null) : $now,
        ':err' => $err,
        ':sig' => isset($poll['signal_dbm']) ? $poll['signal_dbm'] : null,
        ':noise' => isset($poll['noise_dbm']) ? $poll['noise_dbm'] : null,
        ':load' => isset($poll['load_pct']) ? $poll['load_pct'] : null,
        ':tx' => isset($poll['tx_rate']) ? $poll['tx_rate'] : null,
        ':rx' => isset($poll['rx_rate']) ? $poll['rx_rate'] : null,
        ':freq' => isset($poll['freq_mhz']) ? $poll['freq_mhz'] : null,
        ':best' => $best,
        ':stas' => $stationJson,
        ':snap' => $snapJson,
        ':polled' => $now,
        ':upd' => $now,
        ':id' => (int) $device['id'],
    );
    if ($macUpdate) {
        $sql .= ', mac = :mac';
        $params[':mac'] = $macUpdate;
    }
    $sql .= ' WHERE id = :id';
    $pdo->prepare($sql)->execute($params);
    if (!empty($poll['ok'])) {
        devices_sync_clients($pdo, $device, $stations);
    }
    $meta = array(
        'ping_ms' => $pingMs,
        'login_ok' => $loginOk,
        'stations' => $stations,
        'error' => $err,
    );
    if (!empty($poll['live']) && is_array($poll['live'])) {
        $meta['live'] = $poll['live'];
    }
    if (!empty($poll['via'])) {
        $meta['via'] = (string) $poll['via'];
    }
    devices_poll_unlock($lock);
    return array(true, $status, $meta);
}

function devices_apply_best_freq($pdo, $device)
{
    $device = is_array($device) ? $device : devices_get($pdo, (int) $device);
    if (!$device) {
        return array(false, 'missing');
    }
    $best = isset($device['best_freq_mhz']) ? $device['best_freq_mhz'] : null;
    if ($best === null || $best === '') {
        list($okPoll) = devices_poll($pdo, $device);
        $device = devices_get($pdo, (int) $device['id']);
        $best = isset($device['best_freq_mhz']) ? $device['best_freq_mhz'] : null;
    }
    if ($best === null || $best === '') {
        return array(false, 'no_freq');
    }
    $type = (string) $device['device_type'];
    $ip = trim((string) $device['mgmt_ip']);
    $user = trim((string) $device['username']);
    $pass = (string) $device['password'];
    $applied = false;
    $err = 'unsupported';
    if (in_array($type, array('powerbeam', 'litebeam', 'nanostation'), true)) {
        if ($user === '') {
            $user = 'ubnt';
        }
        $base = 'https://' . $ip;
        $r = devices_http_request($base . '/api/system.channel', array(
            'method' => 'POST',
            'user' => $user,
            'pass' => $pass,
            'body' => http_build_query(array('frequency' => (string) $best)),
            'headers' => array('Content-Type: application/x-www-form-urlencoded'),
            'timeout' => 6,
        ));
        if (empty($r['ok'])) {
            $r = devices_http_request($base . '/status.cgi', array(
                'method' => 'POST',
                'user' => $user,
                'pass' => $pass,
                'body' => http_build_query(array('freq' => (string) $best, 'frequency' => (string) $best)),
                'timeout' => 6,
            ));
        }
        $applied = !empty($r['ok']);
        $err = $applied ? '' : 'ubiquiti_write_failed';
    } elseif ($type === 'mikrotik') {
        if ($user === '') {
            $user = 'admin';
        }
        $r = devices_http_request('https://' . $ip . '/rest/interface/wireless/set', array(
            'method' => 'POST',
            'user' => $user,
            'pass' => $pass,
            'body' => json_encode(array('frequency' => (string) ((int) $best))),
            'headers' => array('Content-Type: application/json', 'Accept: application/json'),
            'timeout' => 6,
        ));
        $applied = !empty($r['ok']);
        $err = $applied ? '' : 'mikrotik_write_failed';
    } elseif ($type === 'mimosa') {
        $r = devices_http_request('https://' . $ip . '/api/v1/radio/frequency', array(
            'method' => 'POST',
            'user' => '',
            'pass' => $pass,
            'body' => json_encode(array('frequency' => (float) $best)),
            'headers' => array('Content-Type: application/json'),
            'timeout' => 6,
        ));
        $applied = !empty($r['ok']);
        $err = $applied ? '' : 'mimosa_write_failed';
    }
    if ($applied) {
        $pdo->prepare(
            'UPDATE network_devices SET freq_mhz = :f, updated_at = :u, last_error = NULL WHERE id = :id'
        )->execute(array(
            ':f' => (float) $best,
            ':u' => date('Y-m-d H:i:s'),
            ':id' => (int) $device['id'],
        ));
        if (function_exists('activity_log')) {
            activity_log(
                $pdo,
                0,
                'network_device',
                (int) $device['id'],
                'device_set_freq',
                'ضبط تردد جهاز: ' . $device['name'],
                'freq=' . $best
            );
        }
        return array(true, '');
    }
    return array(false, $err);
}

function devices_find_by_subscriber_mac($pdo, $mac)
{
    $fold = devices_mac_fold($mac);
    if ($fold === '' || strlen($fold) < 12) {
        return null;
    }
    ensure_network_devices_schema($pdo);
    $rows = devices_list($pdo, array());
    foreach ($rows as $d) {
        $dm = devices_mac_fold(isset($d['mac']) ? $d['mac'] : '');
        if ($dm !== '' && $dm === $fold) {
            return $d;
        }
        foreach (devices_station_mac_list($d) as $sm) {
            if (devices_mac_fold($sm) === $fold) {
                return $d;
            }
        }
    }
    try {
        $norm = devices_normalize_mac($mac);
        if ($norm !== '') {
            $st = $pdo->prepare(
                'SELECT d.* FROM network_device_clients c
                 INNER JOIN network_devices d ON d.id = c.device_id
                 WHERE c.mac = :m
                 ORDER BY c.online DESC, c.last_seen_at DESC
                 LIMIT 1'
            );
            $st->execute(array(':m' => $norm));
            $hit = $st->fetch(PDO::FETCH_ASSOC);
            if ($hit) {
                return $hit;
            }
        }
    } catch (Exception $e) {
    }
    return null;
}

function devices_subscribers_for_device($pdo, $device)
{
    if (!$pdo || !is_array($device)) {
        return array();
    }
    $macs = array();
    $own = devices_mac_fold(isset($device['mac']) ? $device['mac'] : '');
    if ($own !== '') {
        $macs[$own] = true;
    }
    foreach (devices_station_mac_list($device) as $sm) {
        $f = devices_mac_fold($sm);
        if ($f !== '') {
            $macs[$f] = true;
        }
    }
    if (!$macs) {
        return array();
    }
    $tid = (int) $device['tenant_id'];
    $out = array();
    try {
        $st = $pdo->prepare(
            'SELECT username, display_name, firstname, mac_address, framed_ip, local_subscriber_id
             FROM sas_users_cache
             WHERE tenant_id = :t AND mac_address IS NOT NULL AND mac_address <> ""'
        );
        $st->execute(array(':t' => $tid));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $f = devices_mac_fold($r['mac_address']);
            if ($f !== '' && isset($macs[$f])) {
                $out[] = $r;
            }
        }
    } catch (Exception $e) {
    }
    return $out;
}
