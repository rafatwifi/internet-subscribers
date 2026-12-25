<?php

function agent_price_package_groups($pdo, $config, $fallbackProfiles)
{
    static $memo = array();
    $tid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
    $memoKey = (string) $tid;
    if (isset($memo[$memoKey])) {
        return $memo[$memoKey];
    }
    $cacheFile = dirname(__DIR__) . '/storage/cache/pkg_groups_t' . $tid . '.json';
    if ($tid > 0 && is_file($cacheFile) && (time() - (int) @filemtime($cacheFile)) < 600) {
        $cached = json_decode((string) @file_get_contents($cacheFile), true);
        if (is_array($cached) && $cached) {
            $memo[$memoKey] = $cached;
            return $cached;
        }
    }
    $groups = array();
    $companies = array();
    if ($tid > 1 && $pdo && function_exists('tenant_sas_accounts_list')) {
        foreach (tenant_sas_accounts_list($pdo, $tid) as $acc) {
            $cid = !empty($acc['company_id']) ? (int) $acc['company_id'] : 0;
            if ($cid <= 0 || isset($companies[$cid])) {
                continue;
            }
            $companies[$cid] = $acc;
        }
    }
    if (!$companies && $pdo && function_exists('platform_companies_list')) {
        foreach (platform_companies_list($pdo, true) as $co) {
            $cid = isset($co['id']) ? (int) $co['id'] : 0;
            if ($cid <= 0) {
                continue;
            }
            $companies[$cid] = array('company_id' => $cid);
        }
    }
    foreach ($companies as $cid => $acc) {
        $co = function_exists('platform_company_row') ? platform_company_row($pdo, $cid) : null;
        $prov = 'sas';
        if ($co && function_exists('platform_company_normalize_provider')) {
            $prov = platform_company_normalize_provider(isset($co['provider_type']) ? $co['provider_type'] : 'sas');
        } elseif (!empty($acc['sas_host']) && function_exists('tenant_sas_account_is_earthlink') && tenant_sas_account_is_earthlink($pdo, $acc)) {
            $prov = 'earthlink';
        }
        $rows = array();
        if ($prov === 'earthlink' && function_exists('earthlink_packages_for_ui')) {
            $rows = earthlink_packages_for_ui($pdo, $config, $cid);
            if ((!$rows || !is_array($rows)) && $pdo) {
                try {
                    $any = $pdo->query(
                        'SELECT tenant_id FROM tenant_sas_accounts WHERE company_id = ' . (int) $cid . ' AND sas_enabled = 1 ORDER BY id ASC LIMIT 1'
                    )->fetchColumn();
                    $anyTid = (int) $any;
                    if ($anyTid > 0) {
                        $prev = isset($GLOBALS['portal_warm_tenant_id']) ? $GLOBALS['portal_warm_tenant_id'] : null;
                        $GLOBALS['portal_warm_tenant_id'] = $anyTid;
                        $rows = earthlink_packages_for_ui($pdo, $config, $cid);
                        if ($prev === null) {
                            unset($GLOBALS['portal_warm_tenant_id']);
                        } else {
                            $GLOBALS['portal_warm_tenant_id'] = $prev;
                        }
                    }
                } catch (Exception $eEl) {
                }
            }
            if (function_exists('earthlink_package_prices_for_ui')) {
                $prices = earthlink_package_prices_for_ui($pdo, $cid);
                $have = array();
                if (is_array($rows)) {
                    foreach ($rows as $r0) {
                        $nk = strtolower(trim(isset($r0['name']) ? (string) $r0['name'] : ''));
                        if ($nk !== '') {
                            $have[$nk] = true;
                        }
                    }
                } else {
                    $rows = array();
                }
                foreach ($prices as $pk => $pr) {
                    if (isset($have[$pk])) {
                        continue;
                    }
                    $rows[] = array(
                        'id' => function_exists('earthlink_package_ui_id') ? earthlink_package_ui_id($pr['name']) : 0,
                        'name' => $pr['name'],
                        'price' => isset($pr['price']) ? (float) $pr['price'] : 0,
                        'provider' => 'earthlink',
                        'company_id' => $cid,
                    );
                }
            }
        } else {
            if ($tid > 1 && !empty($acc['id']) && function_exists('sas_make_connector_from_account') && function_exists('sas_profiles_for_ui')) {
                $api = sas_make_connector_from_account($acc);
                if ($api) {
                    $rows = sas_profiles_for_ui($api);
                }
            }
            if (!$rows) {
                $isFtthCo = $co && isset($co['service_kind']) && $co['service_kind'] === 'ftth';
                if (!$isFtthCo) {
                    $rows = is_array($fallbackProfiles) ? $fallbackProfiles : array();
                }
            }
        }
        if (!$rows) {
            continue;
        }
        foreach ($rows as $ri => $rv) {
            $rows[$ri]['company_id'] = $cid;
            $rows[$ri]['provider'] = $prov;
        }
        $groups[] = array(
            'company_id' => $cid,
            'name' => $co && !empty($co['name']) ? (string) $co['name'] : ('#' . $cid),
            'logo' => ($co && function_exists('platform_company_logo_url')) ? platform_company_logo_url($co) : '',
            'provider' => $prov,
            'profiles' => $rows,
        );
    }
    if (!$groups && $fallbackProfiles) {
        $groups[] = array(
            'company_id' => 0,
            'name' => '',
            'logo' => '',
            'provider' => 'sas',
            'profiles' => $fallbackProfiles,
        );
    }
    $memo[$memoKey] = $groups;
    if ($tid > 0 && $groups) {
        $dir = dirname($cacheFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($cacheFile, json_encode($groups));
    }
    return $groups;
}

function account_package_company_id($pdo, $name, $sasId = 0)
{
    static $map = null;
    $name = strtolower(trim((string) $name));
    $sasId = (int) $sasId;
    if ($map === null) {
        $map = array('name' => array(), 'pid' => array());
        $fallback = array();
        if (function_exists('sas_tenant_profile_rows')) {
            $fallback = sas_tenant_profile_rows($pdo, isset($GLOBALS['config']) ? $GLOBALS['config'] : null);
        }
        $groups = agent_price_package_groups($pdo, isset($GLOBALS['config']) ? $GLOBALS['config'] : array(), $fallback);
        foreach ($groups as $grp) {
            $cid = isset($grp['company_id']) ? (int) $grp['company_id'] : 0;
            if (empty($grp['profiles']) || !is_array($grp['profiles'])) {
                continue;
            }
            foreach ($grp['profiles'] as $pf) {
                $nk = strtolower(trim(isset($pf['name']) ? (string) $pf['name'] : ''));
                if ($nk !== '' && !isset($map['name'][$nk])) {
                    $map['name'][$nk] = $cid;
                }
                $pid = isset($pf['id']) ? (int) $pf['id'] : 0;
                if ($pid > 0 && !isset($map['pid'][$pid])) {
                    $map['pid'][$pid] = $cid;
                }
            }
        }
    }
    if ($name !== '' && isset($map['name'][$name])) {
        return (int) $map['name'][$name];
    }
    if ($sasId > 0 && isset($map['pid'][$sasId])) {
        return (int) $map['pid'][$sasId];
    }
    return 0;
}
