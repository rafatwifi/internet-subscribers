<?php

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login();
$plansAgentViewer = (function_exists('is_agent_user') && is_agent_user())
    || (function_exists('is_group_manager_user') && is_group_manager_user());
if (!$plansAgentViewer) {
    require_perm('plans');
}
$plansFtth = function_exists('tenant_is_ftth') && tenant_is_ftth($pdo, isset($config) ? $config : null);
if (!$plansFtth && (!isset($_SERVER['REQUEST_METHOD']) || strtoupper((string) $_SERVER['REQUEST_METHOD']) === 'GET')) {
    $plansGo = 'agent_prices.php';
    if (!empty($_GET['agent'])) {
        $plansGo .= '?agent=' . (int) $_GET['agent'];
    }
    redirect($plansGo);
}
$plansLeaf = (function_exists('account_viewer_is_leaf_child') && account_viewer_is_leaf_child($pdo))
    || (function_exists('is_agent_user') && is_agent_user());
$plansMayPrice = function_exists('account_viewer_may_open_prices') && account_viewer_may_open_prices($pdo);
$plansMe = function_exists('current_admin') ? current_admin() : null;
$plansParent = ($plansMe && function_exists('account_user_boss_id')) ? (int) account_user_boss_id($pdo, (int) $plansMe['id']) : 0;
if ($plansParent <= 0 && function_exists('account_viewer_parent_id')) {
    $plansParent = (int) account_viewer_parent_id($pdo);
}
$plansCanToggle = ($plansParent <= 0) && !$plansFtth;
if ($plansFtth && $_SERVER['REQUEST_METHOD'] === 'POST') {
    flash('error', (isset($lang) && $lang === 'en')
        ? 'FTTH packages come from this company SAS only — not the shared WiFi plan table'
        : 'باقات FTTH تنزل من ساس هالشركة فقط — مو من جدول باقات الواي فاي');
    redirect('plans.php');
}

function plans_priced_user_id($pdo)
{
    $me = function_exists('current_admin') ? current_admin() : null;
    if (!$me) {
        return 0;
    }
    $uid = (int) $me['id'];
    $role = isset($me['role']) ? (string) $me['role'] : '';
    if ($role === 'admin') {
        return $uid;
    }
    $tid = isset($me['tenant_id']) ? (int) $me['tenant_id'] : 0;
    if ($tid <= 0 || !$pdo) {
        return $uid;
    }
    try {
        $st = $pdo->prepare('SELECT id FROM admin_users WHERE role = "admin" AND tenant_id = :t ORDER BY id ASC LIMIT 1');
        $st->execute(array(':t' => $tid));
        $id = (int) $st->fetchColumn();
        if ($id > 0) {
            return $id;
        }
    } catch (Exception $e) {
    }
    return $uid;
}

function plans_price_floors($pdo)
{
    $byName = array();
    $byPid = array();
    // أعلى حساب بالبوابة ما فوقه أحد: يسعّر لنفسه وينزل بالسعر. الحد للأدنى يطبق على من أبوه مسعّره.
    $floorParent = (function_exists('account_viewer_parent_id')) ? (int) account_viewer_parent_id($pdo) : 0;
    if ($floorParent <= 0 && function_exists('current_admin') && function_exists('account_user_boss_id')) {
        $floorMe = current_admin();
        if ($floorMe) {
            $floorParent = (int) account_user_boss_id($pdo, (int) $floorMe['id']);
        }
    }
    if ($floorParent <= 0) {
        return array($byName, $byPid);
    }
    $uid = plans_priced_user_id($pdo);
    if ($uid <= 0 || !$pdo || !function_exists('agent_card_prices_list')) {
        return array($byName, $byPid);
    }
    foreach (agent_card_prices_list($pdo, $uid) as $row) {
        $v = isset($row['agent_price']) ? (float) $row['agent_price'] : 0;
        if ($v <= 0 && isset($row['wholesale_price'])) {
            $v = (float) $row['wholesale_price'];
        }
        if ($v <= 0) {
            continue;
        }
        $nk = strtolower(trim((string) $row['profile_name']));
        if ($nk !== '' && (!isset($byName[$nk]) || $byName[$nk] < $v)) {
            $byName[$nk] = $v;
        }
        $pid = isset($row['profile_id']) ? (int) $row['profile_id'] : 0;
        if ($pid > 0 && (!isset($byPid[$pid]) || $byPid[$pid] < $v)) {
            $byPid[$pid] = $v;
        }
    }
    return array($byName, $byPid);
}

function plans_account_book($pdo)
{
    $byName = array();
    $bySoft = array();
    $byPid = array();
    $me = function_exists('current_admin') ? current_admin() : null;
    $uid = $me ? (int) $me['id'] : 0;
    if ($uid > 0 && $pdo && function_exists('agent_card_prices_list')) {
        foreach (agent_card_prices_list($pdo, $uid) as $row) {
            // سعر الأب لهذا الحساب فقط. سعر التكلفة المنسوخ من الساس ما ينحسب تسعيرة.
            $v = isset($row['agent_price']) ? (float) $row['agent_price'] : 0;
            if ($v <= 0) {
                continue;
            }
            $name = isset($row['profile_name']) ? (string) $row['profile_name'] : '';
            $nk = strtolower(trim($name));
            if ($nk !== '' && !isset($byName[$nk])) {
                $byName[$nk] = $v;
            }
            if ($nk !== '' && function_exists('card_price_soft_key')) {
                $sk = card_price_soft_key($name);
                if ($sk !== '' && !isset($bySoft[$sk])) {
                    $bySoft[$sk] = $v;
                }
            }
            $pid = isset($row['profile_id']) ? (int) $row['profile_id'] : 0;
            if ($pid > 0 && !isset($byPid[$pid])) {
                $byPid[$pid] = $v;
            }
        }
    }
    $has = ($byName || $bySoft || $byPid);
    $role = ($me && isset($me['role'])) ? (string) $me['role'] : '';
    $parentId = 0;
    if ($uid > 0 && $pdo) {
        try {
            $stP = $pdo->prepare('SELECT reports_to_user_id FROM admin_users WHERE id = :id LIMIT 1');
            $stP->execute(array(':id' => $uid));
            $parentId = (int) $stP->fetchColumn();
        } catch (Exception $e) {
            $parentId = 0;
        }
    }
    $child = ($parentId > 0 || $role === 'agent' || $role === 'group_manager');
    // الابن ما يكتب فوق سعر الساس العام. الباقة اللي الأب ما مسعّرها تبقى على سعر الساس بالعرض.
    $shareCatalog = !$child;
    return array($uid, $has, $shareCatalog, $byName, $bySoft, $byPid);
}

function plans_account_price($book, $name, $sasId)
{
    $byName = $book[3];
    $bySoft = $book[4];
    $byPid = $book[5];
    $nk = strtolower(trim((string) $name));
    if ($nk !== '' && isset($byName[$nk])) {
        return (float) $byName[$nk];
    }
    $sasId = (int) $sasId;
    if ($sasId > 0 && isset($byPid[$sasId])) {
        return (float) $byPid[$sasId];
    }
    if ($nk !== '' && function_exists('card_price_soft_key')) {
        $sk = card_price_soft_key($name);
        if ($sk !== '' && isset($bySoft[$sk])) {
            return (float) $bySoft[$sk];
        }
    }
    return null;
}

function plans_floor_for($byName, $byPid, $name, $sasId)
{
    $floor = 0;
    $nk = strtolower(trim((string) $name));
    if ($nk !== '' && isset($byName[$nk]) && (float) $byName[$nk] > $floor) {
        $floor = (float) $byName[$nk];
    }
    $sasId = (int) $sasId;
    if ($sasId > 0 && isset($byPid[$sasId]) && (float) $byPid[$sasId] > $floor) {
        $floor = (float) $byPid[$sasId];
    }
    return $floor;
}

$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$editPlan = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $plansPostAction = post('action');
    if ($plansPostAction === 'grant_price') {
        if (!verify_csrf(post('csrf'))) {
            flash('error', 'طلب غير صالح');
            redirect('plans.php');
        }
        $grantMe = function_exists('current_admin') ? current_admin() : null;
        $grantUid = $grantMe ? (int) $grantMe['id'] : 0;
        $grantChild = (int) post('child_id', '0');
        $grantOn = post('grant_on', '0') === '1';
        $grantBoss = ($grantChild > 0 && function_exists('account_user_boss_id')) ? (int) account_user_boss_id($pdo, $grantChild) : 0;
        $grantAllowed = $grantUid > 0 && $grantChild > 0 && $grantBoss === $grantUid
            && function_exists('account_price_page_granted') && account_price_page_granted($pdo, $grantUid);
        if ($grantAllowed && function_exists('account_price_page_grant_set')) {
            account_price_page_grant_set($pdo, $grantChild, $grantOn);
        }
        redirect('plans.php');
    }
    if ($plansPostAction === 'save_prices') {
        if (!verify_csrf(post('csrf'))) {
            flash('error', 'طلب غير صالح');
            redirect('plans.php');
        }
        $meSave = function_exists('current_admin') ? current_admin() : null;
        $uidSave = $meSave ? (int) $meSave['id'] : 0;
        $rowsIn = isset($_POST['rows']) && is_array($_POST['rows']) ? $_POST['rows'] : array();
        $nSave = 0;
        $byAgent = (function_exists('is_agent_user') && is_agent_user())
            || (function_exists('account_viewer_is_leaf_child') && account_viewer_is_leaf_child($pdo));
        foreach ($rowsIn as $row) {
            if (!is_array($row) || $uidSave <= 0) {
                continue;
            }
            $profileName = isset($row['profile_name']) ? trim((string) $row['profile_name']) : '';
            if ($profileName === '') {
                continue;
            }
            $profileId = isset($row['profile_id']) ? (int) $row['profile_id'] : 0;
            $companyId = isset($row['company_id']) ? (int) $row['company_id'] : 0;
            if ($companyId <= 0 && function_exists('account_package_company_id')) {
                $companyId = (int) account_package_company_id($pdo, $profileName, $profileId);
            }
            $selfOn = ($companyId > 0 && function_exists('account_agent_company_price_self_on'))
                ? account_agent_company_price_self_on($pdo, $uidSave, $companyId)
                : true;
            $topAdmin = function_exists('is_admin_user') && is_admin_user()
                && !(function_exists('account_viewer_is_leaf_child') && account_viewer_is_leaf_child($pdo))
                && !(function_exists('is_agent_user') && is_agent_user())
                && $plansParent <= 0;
            if (!$topAdmin && !$selfOn) {
                continue;
            }
            $cost = isset($row['wholesale_price']) ? (float) $row['wholesale_price'] : 0;
            $retail = isset($row['retail_price']) ? (float) $row['retail_price'] : $cost;
            $agentP = isset($row['agent_price']) ? (float) $row['agent_price'] : $cost;
            if ($cost < 0) {
                $cost = 0;
            }
            if ($retail < 0) {
                $retail = 0;
            }
            $parentFloor = function_exists('account_price_parent_floor')
                ? (float) account_price_parent_floor($pdo, $uidSave, $profileName, $profileId)
                : 0;
            if ($parentFloor > 0 && (($cost > 0 && $cost < $parentFloor) || ($retail > 0 && $retail < $parentFloor))) {
                flash('error', 'السعر ما ينزل عن سعر الصفحة الأم');
                redirect('plans.php');
            }
            if (function_exists('agent_card_price_save') && agent_card_price_save($pdo, $uidSave, $profileId, $profileName, $cost, $agentP, $retail)) {
                $nSave++;
                try {
                    $pdo->prepare('UPDATE agent_card_prices SET price_by_agent = :b WHERE agent_user_id = :a AND profile_name = :n')
                        ->execute(array(':b' => $byAgent ? 1 : 0, ':a' => $uidSave, ':n' => $profileName));
                } catch (Exception $eBy) {
                }
                $charge = $cost > 0 ? $cost : $agentP;
                if ($charge > 0 && function_exists('account_price_copy_same_down')) {
                    account_price_copy_same_down($pdo, $uidSave, array(array(
                        'pid' => $profileId,
                        'name' => $profileName,
                        'price' => $charge,
                        'retail' => $retail > 0 ? $retail : $charge,
                    )));
                }
            }
        }
        flash('success', $nSave > 0 ? ('تم حفظ أسعار ' . $nSave . ' باقات') : 'ماكو أسعار للحفظ');
        redirect('plans.php');
    }
    if ($plansLeaf) {
        flash('error', 'الباقات للعرض فقط');
        redirect('plans.php');
    }
    if (!verify_csrf(post('csrf'))) {
        flash('error', 'طلب غير صالح');
        redirect('plans.php');
    }

    $action = post('action');

    if ($action === 'create' || $action === 'update') {
        if ($action === 'update' && !$plansCanToggle) {
            flash('error', 'تعديل الباقة من الحساب اللي ما عنده أب');
            redirect('plans.php');
        }
        $id = (int) post('id', '0');
        $name = trim((string) post('name', ''));
        $cost = (float) post('cost_price', '0');
        $sort = (int) post('sort_order', '100');
        $sasProfile = (int) post('sas_profile_id', '0');
        $price = $cost;
        if ($action === 'update' && $id > 0) {
            try {
                $stKeep = $pdo->prepare('SELECT monthly_price FROM service_plans WHERE id = :id LIMIT 1');
                $stKeep->execute(array(':id' => $id));
                $kept = $stKeep->fetchColumn();
                if ($kept !== false && $kept !== null) {
                    $price = (float) $kept;
                }
            } catch (Exception $e) {
            }
        }

        if ($name === '' || $price < 0 || $cost < 0) {
            flash('error', 'اسم الباقة مطلوب والأسعار لا تكون سالبة');
            redirect($action === 'update' ? ('plans.php?edit=' . $id) : 'plans.php');
        }

        $priceBook = plans_account_book($pdo);
        // الحساب الأعلى يكتب السعر على الباقة نفسها. الوكيل اللي فوقه أحد يحفظ سعره عنده وما يغيّر سعر الباقة العام.
        $keepSharedCost = empty($priceBook[2]);
        $globalCost = $cost;
        if ($keepSharedCost && $action === 'update' && $id > 0) {
            try {
                $stGlob = $pdo->prepare('SELECT cost_price FROM service_plans WHERE id = :id LIMIT 1');
                $stGlob->execute(array(':id' => $id));
                $glob = $stGlob->fetchColumn();
                if ($glob !== false && $glob !== null) {
                    $globalCost = (float) $glob;
                }
            } catch (Exception $e) {
            }
        }

        list($floorByName, $floorByPid) = plans_price_floors($pdo);
        $floor = plans_floor_for($floorByName, $floorByPid, $name, $sasProfile);
        if ($action === 'update' && $id > 0) {
            try {
                $stOld = $pdo->prepare('SELECT name, sas_profile_id FROM service_plans WHERE id = :id LIMIT 1');
                $stOld->execute(array(':id' => $id));
                $oldPlan = $stOld->fetch();
                if ($oldPlan) {
                    $oldFloor = plans_floor_for(
                        $floorByName,
                        $floorByPid,
                        isset($oldPlan['name']) ? $oldPlan['name'] : '',
                        isset($oldPlan['sas_profile_id']) ? $oldPlan['sas_profile_id'] : 0
                    );
                    if ($oldFloor > $floor) {
                        $floor = $oldFloor;
                    }
                }
            } catch (Exception $e) {
            }
        }
        if ($floor > 0 && $cost + 0.001 < $floor) {
            flash('error', 'السعر ما ينزل عن ' . (int) $floor . '. الصفحة اللي فوق مسعّرة هذا الوكيل بهذا السعر.');
            redirect($action === 'update' ? ('plans.php?edit=' . $id) : 'plans.php');
        }

        if ($action === 'create') {
            $stmt = $pdo->prepare(
                'INSERT INTO service_plans (name, monthly_price, cost_price, sas_profile_id, sort_order, is_active)
                 VALUES (:name, :price, :cost, :sas_profile, :sort, 1)'
            );
            $stmt->execute(array(
                ':name' => $name,
                ':price' => $price,
                ':cost' => $keepSharedCost ? 0 : $cost,
                ':sas_profile' => $sasProfile > 0 ? $sasProfile : null,
                ':sort' => $sort,
            ));
            if ((int) $priceBook[0] > 0 && function_exists('agent_card_price_save')) {
                agent_card_price_save($pdo, (int) $priceBook[0], $sasProfile, $name, $cost, $cost, $cost);
            }
            flash('success', 'تمت إضافة الباقة');
        } else {
            if ($id <= 0) {
                flash('error', 'باقة غير موجودة');
                redirect('plans.php');
            }
            $stmt = $pdo->prepare(
                'UPDATE service_plans
                 SET name = :name, monthly_price = :price, cost_price = :cost,
                     sas_profile_id = :sas_profile, sort_order = :sort
                 WHERE id = :id'
            );
            $stmt->execute(array(
                ':id' => $id,
                ':name' => $name,
                ':price' => $price,
                ':cost' => $globalCost,
                ':sas_profile' => $sasProfile > 0 ? $sasProfile : null,
                ':sort' => $sort,
            ));
            if ((int) $priceBook[0] > 0 && function_exists('agent_card_price_save')) {
                agent_card_price_save($pdo, (int) $priceBook[0], $sasProfile, $name, $cost, $cost, null);
            }
            flash('success', 'تم تعديل الباقة');
        }
        redirect('plans.php');
    }

    if ($action === 'reorder') {
        $orderRaw = (string) post('order', '');
        $ids = array_filter(array_map('intval', explode(',', $orderRaw)));
        $pos = 1;
        $stmt = $pdo->prepare('UPDATE service_plans SET sort_order = :s WHERE id = :id');
        foreach ($ids as $id) {
            if ($id > 0) {
                $stmt->execute(array(':s' => $pos, ':id' => $id));
                $pos++;
            }
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('success' => true));
        exit;
    }

    if ($action === 'toggle') {
        if (!$plansCanToggle) {
            flash('error', 'التفعيل والإيقاف من الحساب الأعلى');
            redirect('plans.php');
        }
        $id = (int) post('id', '0');
        $pdo->prepare('UPDATE service_plans SET is_active = IF(is_active=1,0,1) WHERE id = :id')
            ->execute(array(':id' => $id));
        flash('success', 'تم تحديث حالة الباقة');
        redirect('plans.php');
    }

    if ($action === 'import_sas') {
        flash('error', 'الاستيراد من الساس مو متاح');
        redirect('plans.php');
    }

    if ($action === 'delete') {
        if (!$plansCanToggle) {
            flash('error', 'حذف الباقة من الحساب اللي ما عنده أب');
            redirect('plans.php');
        }
        $id = (int) post('id', '0');
        if ($id <= 0) {
            flash('error', 'باقة غير موجودة');
            redirect('plans.php');
        }
        $pdo->prepare('DELETE FROM service_plans WHERE id = :id')->execute(array(':id' => $id));
        flash('success', 'تم حذف الباقة');
        redirect('plans.php');
    }
}

if ($editId > 0) {
    $st = $pdo->prepare('SELECT * FROM service_plans WHERE id = :id');
    $st->execute(array(':id' => $editId));
    $editPlan = $st->fetch();
    if (!$editPlan) {
        flash('error', 'الباقة غير موجودة');
        redirect('plans.php');
    }
}

$plans = array();
$ftthPlanRows = array();
$elPlanRows = array();
$plansHasEarthlink = function_exists('tenant_has_earthlink_account')
    && tenant_has_earthlink_account($pdo, function_exists('current_tenant_id') ? (int) current_tenant_id() : 0);
$plansUseGroups = function_exists('agent_price_package_groups');
if (!$plansUseGroups && $plansFtth) {
    $ftthSrc = function_exists('sas_tenant_profile_rows')
        ? sas_tenant_profile_rows($pdo, isset($config) ? $config : null)
        : array();
    foreach ($ftthSrc as $fp) {
        if (!is_array($fp)) {
            continue;
        }
        $ftthPlanRows[] = array(
            'id' => 0,
            'name' => isset($fp['name']) ? (string) $fp['name'] : '',
            'monthly_price' => isset($fp['price']) ? (float) $fp['price'] : 0,
            'cost_price' => isset($fp['price']) ? (float) $fp['price'] : 0,
            'sas_profile_id' => isset($fp['id']) ? (int) $fp['id'] : 0,
            'sort_order' => 0,
            'is_active' => 1,
            'from_ftth_sas' => 1,
        );
    }
} elseif (!$plansUseGroups) {
    $plans = $pdo->query('SELECT * FROM service_plans ORDER BY sort_order ASC, monthly_price ASC, id ASC')->fetchAll();
}
if (!$plansUseGroups && $plansHasEarthlink && function_exists('earthlink_packages_for_ui')) {
    $elSrc = earthlink_packages_for_ui($pdo, isset($config) ? $config : null, 0);
    foreach ($elSrc as $ep) {
        if (!is_array($ep)) {
            continue;
        }
        $elPlanRows[] = array(
            'name' => isset($ep['name']) ? (string) $ep['name'] : '',
            'users' => isset($ep['users']) ? (int) $ep['users'] : 0,
            'id' => isset($ep['id']) ? (string) $ep['id'] : '',
            'price' => isset($ep['price']) ? (float) $ep['price'] : 0,
        );
    }
}
$plansCoSas = null;
$plansCoEl = null;
$plansTid = function_exists('current_tenant_id') ? (int) current_tenant_id() : 0;
if ($plansTid > 0 && function_exists('tenant_sas_accounts_list') && function_exists('platform_company_row')) {
    foreach (tenant_sas_accounts_list($pdo, $plansTid) as $plansAcc) {
        $plansCid = !empty($plansAcc['company_id']) ? (int) $plansAcc['company_id'] : 0;
        if ($plansCid <= 0) {
            continue;
        }
        $plansCo = platform_company_row($pdo, $plansCid);
        if (!$plansCo) {
            continue;
        }
        $plansProv = function_exists('platform_company_normalize_provider')
            ? platform_company_normalize_provider(isset($plansCo['provider_type']) ? $plansCo['provider_type'] : 'sas')
            : 'sas';
        if ($plansProv === 'earthlink' || (function_exists('tenant_sas_account_is_earthlink') && tenant_sas_account_is_earthlink($pdo, $plansAcc))) {
            if (!$plansCoEl) {
                $plansCoEl = $plansCo;
            }
        } elseif (!$plansCoSas) {
            $plansCoSas = $plansCo;
        }
    }
}
$plansPriceEdit = false;
$plansFallback = function_exists('sas_tenant_profile_rows')
    ? sas_tenant_profile_rows($pdo, isset($config) ? $config : null)
    : array();
$plansPriceGroups = function_exists('agent_price_package_groups')
    ? agent_price_package_groups($pdo, isset($config) ? $config : array(), $plansFallback)
    : array();
$plansPriceUid = ($plansMe) ? (int) $plansMe['id'] : 0;
$plansSavedMap = array();
if ($plansPriceUid > 0 && function_exists('agent_card_prices_list')) {
    foreach (agent_card_prices_list($pdo, $plansPriceUid) as $spRow) {
        $nkSp = strtolower(trim(isset($spRow['profile_name']) ? (string) $spRow['profile_name'] : ''));
        if ($nkSp !== '') {
            $plansSavedMap[$nkSp] = $spRow;
        }
    }
}
$priceBook = plans_account_book($pdo);
list($floorByName, $floorByPid) = plans_price_floors($pdo);
$editFloor = 0;
$editCostShown = 0;
if ($editPlan) {
    $editFloor = plans_floor_for(
        $floorByName,
        $floorByPid,
        isset($editPlan['name']) ? $editPlan['name'] : '',
        isset($editPlan['sas_profile_id']) ? $editPlan['sas_profile_id'] : 0
    );
    $editCostShown = (int) account_viewer_package_price(
        $pdo,
        isset($editPlan['name']) ? $editPlan['name'] : '',
        isset($editPlan['sas_profile_id']) ? $editPlan['sas_profile_id'] : 0,
        isset($editPlan['cost_price']) ? $editPlan['cost_price'] : 0
    );
}
$nextSort = 1;
if ($plans) {
    $maxSort = 0;
    foreach ($plans as $p) {
        $maxSort = max($maxSort, (int) $p['sort_order']);
    }
    $nextSort = $maxSort + 1;
}

if (!$plansCanToggle) {
    $editPlan = null;
}
$showAdd = $editPlan || (isset($_GET['add']) && (string) $_GET['add'] === '1');

render_header(t('plans'), 'plans');
?>
<style>
.plans-head {
  display: flex; align-items: center; justify-content: space-between; gap: 12px;
  margin-bottom: 12px; flex-wrap: wrap;
}
.plans-head h2 { margin: 0; }
.plans-add-btn {
  display: inline-flex; align-items: center; justify-content: center;
  width: 40px; height: 40px; border-radius: 10px;
  background: #15803d; color: #fff !important; text-decoration: none !important;
  font-size: 26px; font-weight: 700; line-height: 1;
  box-shadow: 0 4px 0 rgba(21, 128, 61, 0.25);
}
.plans-add-btn:hover { background: #166534; color: #fff !important; }
.plans-add-panel[hidden] { display: none !important; }
.plans-co-head {
  margin: 16px 0 8px;
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 15px;
  font-weight: 800;
  color: #0f172a;
}
.plans-co-head img {
  width: 28px;
  height: 28px;
  object-fit: contain;
}
</style>

<div class="panel">
    <div class="plans-head">
        <div>
            <h2><?php echo e($lang === 'en' ? 'Packages' : 'الباقات'); ?></h2>
            <?php if (!$plansFtth && !$plansLeaf): ?>
            <p style="color:#6b7a88;margin:4px 0 0;font-weight:600"><?php echo e(t('drag_hint')); ?></p>
            <?php endif; ?>
        </div>
        <?php if ((!$plansLeaf && !$plansFtth) || !empty($plansMayPrice)): ?>
        <div class="actions" style="margin:0;gap:8px;align-items:center">
            <?php if (!$plansLeaf && !$plansFtth): ?>
            <a class="plans-add-btn" href="plans.php?add=1" title="<?php echo e($lang === 'en' ? 'Add package' : 'إضافة باقة'); ?>" aria-label="<?php echo e($lang === 'en' ? 'Add package' : 'إضافة باقة'); ?>">+</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <?php
    $plansGrantKids = array();
    $plansCanGrant = $plansMe && function_exists('account_price_page_granted') && account_price_page_granted($pdo, (int) $plansMe['id']);
    if ($plansCanGrant && function_exists('account_price_direct_children')) {
        $plansGrantKids = account_price_direct_children($pdo, (int) $plansMe['id']);
    }
    ?>
    <?php if ($plansGrantKids): ?>
    <style>
    .plans-grant { margin: 0 0 16px; padding: 12px; border: 1px solid #e2e8f0; border-radius: 14px; background: #f8fafc; }
    .plans-grant h3 { margin: 0 0 10px; font-size: 15px; }
    .plans-grant-row { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 8px 0; border-top: 1px solid #e2e8f0; }
    .plans-grant-row:first-of-type { border-top: 0; }
    .plans-grant-row strong { font-size: 14px; }
    </style>
    <div class="plans-grant">
        <h3><?php echo e($lang === 'en' ? 'Grant pricing' : 'منح التسعير'); ?></h3>
        <?php foreach ($plansGrantKids as $grantKid): ?>
            <?php
            $grantKidId = (int) $grantKid['id'];
            $grantKidOn = function_exists('account_price_page_granted') && account_price_page_granted($pdo, $grantKidId);
            $grantKidName = !empty($grantKid['display_name']) ? (string) $grantKid['display_name'] : (string) $grantKid['username'];
            ?>
            <form method="post" class="plans-grant-row js-grant-form">
                <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="action" value="grant_price">
                <input type="hidden" name="child_id" value="<?php echo $grantKidId; ?>">
                <input type="hidden" name="grant_on" class="js-grant-on" value="<?php echo $grantKidOn ? '1' : '0'; ?>">
                <strong><?php echo e($grantKidName); ?></strong>
                <label class="toggle">
                    <input type="checkbox" class="js-grant-chk" <?php echo $grantKidOn ? 'checked' : ''; ?>>
                    <span class="toggle-ui"></span>
                    <span class="toggle-text"><?php echo e($lang === 'en' ? 'Grant pricing' : 'منح التسعير'); ?></span>
                </label>
            </form>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($plansCanGrant && !$plansLeaf): ?>
    <div class="plans-grant" style="margin-bottom:16px">
        <a class="btn" href="agent_prices.php"><?php echo e($lang === 'en' ? 'Price agents' : 'تسعير الوكلاء'); ?></a>
    </div>
    <?php endif; ?>

    <?php if ($plansPriceGroups): ?>
    <style>
    .plans-price-co { margin-top: 16px; }
    .plans-price-co h3 { margin: 0 0 8px; display:flex; align-items:center; gap:8px; font-size:15px; }
    .plans-price-co h3 img { width:28px; height:28px; max-width:28px; max-height:28px; object-fit:contain; }
    .plans-price-table { width:100%; border-collapse:collapse; table-layout:fixed; }
    .plans-price-table th, .plans-price-table td { padding:10px 12px; border-bottom:1px solid #eef2f7; text-align:right; }
    .plans-price-table th:nth-child(2),
    .plans-price-table th:nth-child(3),
    .plans-price-table td:nth-child(2),
    .plans-price-table td:nth-child(3) { width: 28%; }
    .plans-price-table input[type="number"],
    .plans-price-table input.js-plan-input {
      width: 128px;
      max-width: 100%;
      height: 36px;
      display: inline-block;
      text-align: left;
      direction: ltr;
    }
    @media (max-width: 700px) {
      .plans-price-co .table-wrap { overflow-x: hidden; }
      .plans-price-table th, .plans-price-table td { padding: 8px 6px; }
      .plans-price-table input[type="number"],
      .plans-price-table input.js-plan-input {
        width: 100%;
        height: 34px;
        padding: 0 6px;
        font-size: 13px;
      }
    }
    .plans-price-lock { color:#64748b; font-size:12px; font-weight:700; }
    #plansPriceSave[hidden] { display: none !important; }
    </style>
    <form method="post" id="plansPriceForm">
        <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="save_prices">
        <?php $plansRowI = 0; ?>
        <?php foreach ($plansPriceGroups as $grp): ?>
            <?php
            $grpCo = isset($grp['company_id']) ? (int) $grp['company_id'] : 0;
            $grpSelf = ($grpCo > 0 && $plansPriceUid > 0 && function_exists('account_agent_company_price_self_on'))
                ? account_agent_company_price_self_on($pdo, $plansPriceUid, $grpCo)
                : true;
            $grpGranted = ($plansParent <= 0)
                || ($grpCo > 0 && $plansPriceUid > 0 && function_exists('account_viewer_price_granted')
                    && account_viewer_price_granted($pdo, $plansPriceUid, $grpCo));
            $grpCanEdit = !empty($grpGranted) && ($plansParent <= 0 || !empty($plansMayPrice) || $grpSelf);
            if ($plansParent <= 0 && $plansCanToggle && !$plansLeaf) {
                $grpCanEdit = true;
            }
            ?>
            <div class="plans-price-co">
                <h3>
                    <?php if (!empty($grp['logo'])): ?><img src="<?php echo e($grp['logo']); ?>" alt=""><?php endif; ?>
                    <span><?php echo e(!empty($grp['name']) ? $grp['name'] : ($lang === 'en' ? 'Packages' : 'الباقات')); ?></span>
                    <?php if (!$grpSelf && ($plansLeaf || (function_exists('is_agent_user') && is_agent_user()))): ?>
                    <span class="plans-price-lock"><?php echo e($lang === 'en' ? 'Priced by the parent' : 'مسعّرة من الأب'); ?></span>
                    <?php endif; ?>
                </h3>
                <div class="table-wrap">
                    <table class="plans-price-table">
                        <thead>
                        <tr>
                            <th><?php echo e($lang === 'en' ? 'Package' : 'الباقة'); ?></th>
                            <th><?php echo e($lang === 'en' ? 'Cost' : 'التكلفة'); ?></th>
                            <th><?php echo e($lang === 'en' ? 'Final' : 'النهائي'); ?></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($grp['profiles'] as $pf): ?>
                            <?php
                            $pfName = isset($pf['name']) ? (string) $pf['name'] : '';
                            $pfId = isset($pf['id']) ? (int) $pf['id'] : 0;
                            $pfKey = strtolower(trim($pfName));
                            $savedPf = isset($plansSavedMap[$pfKey]) ? $plansSavedMap[$pfKey] : null;
                            $grpProv = isset($grp['provider']) ? (string) $grp['provider'] : '';
                            $elCatalog = ($grpProv === 'earthlink' && isset($pf['price'])) ? (float) $pf['price'] : 0;
                            $costShow = function_exists('account_viewer_package_price')
                                ? (float) account_viewer_package_price($pdo, $pfName, $pfId, isset($pf['price']) ? (float) $pf['price'] : 0)
                                : 0;
                            $retailShow = function_exists('account_viewer_package_retail')
                                ? (float) account_viewer_package_retail($pdo, $pfName, $pfId, $costShow)
                                : $costShow;
                            if ($savedPf && !empty($savedPf['price_by_agent'])) {
                                if (isset($savedPf['wholesale_price']) && (float) $savedPf['wholesale_price'] > 0) {
                                    $costShow = (float) $savedPf['wholesale_price'];
                                }
                                if (isset($savedPf['retail_price']) && (float) $savedPf['retail_price'] > 0) {
                                    $retailShow = (float) $savedPf['retail_price'];
                                }
                            } elseif (($plansLeaf || (function_exists('is_agent_user') && is_agent_user())) && $grpSelf) {
                                $costShow = ($savedPf && !empty($savedPf['price_by_agent']) && isset($savedPf['wholesale_price'])) ? (float) $savedPf['wholesale_price'] : 0;
                                $retailShow = ($savedPf && !empty($savedPf['price_by_agent']) && isset($savedPf['retail_price'])) ? (float) $savedPf['retail_price'] : 0;
                            }
                            if (!$grpSelf && function_exists('account_parent_assigned_price')) {
                                $forcedShow = (float) account_parent_assigned_price($pdo, $plansPriceUid, $pfName, $pfId);
                                if ($forcedShow > 0) {
                                    $costShow = $forcedShow;
                                }
                            }
                            if ($elCatalog > 0) {
                                if ($costShow <= 0) {
                                    $costShow = $elCatalog;
                                }
                                if ($retailShow <= 0) {
                                    $retailShow = $elCatalog;
                                }
                            }
                            ?>
                            <tr>
                                <td>
                                    <strong><?php echo e($pfName); ?></strong>
                                    <?php if ($grpCanEdit): ?>
                                    <input type="hidden" name="rows[<?php echo (int) $plansRowI; ?>][profile_name]" value="<?php echo e($pfName); ?>">
                                    <input type="hidden" name="rows[<?php echo (int) $plansRowI; ?>][profile_id]" value="<?php echo (int) $pfId; ?>">
                                    <input type="hidden" name="rows[<?php echo (int) $plansRowI; ?>][company_id]" value="<?php echo (int) $grpCo; ?>">
                                    <input type="hidden" name="rows[<?php echo (int) $plansRowI; ?>][agent_price]" value="<?php echo (int) $costShow; ?>">
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($grpCanEdit): ?>
                                    <input class="ltr js-plan-input" type="number" min="0" step="1" inputmode="numeric" name="rows[<?php echo (int) $plansRowI; ?>][wholesale_price]" value="<?php echo (int) $costShow; ?>">
                                    <?php else: ?>
                                    <?php echo e(money_format_iqd($costShow, isset($config['currency']) ? $config['currency'] : 'د.ع')); ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($grpCanEdit): ?>
                                    <input class="ltr js-plan-input" type="number" min="0" step="1" inputmode="numeric" name="rows[<?php echo (int) $plansRowI; ?>][retail_price]" value="<?php echo (int) $retailShow; ?>">
                                    <?php else: ?>
                                    <?php echo e(money_format_iqd($retailShow, isset($config['currency']) ? $config['currency'] : 'د.ع')); ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php $plansRowI++; ?>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endforeach; ?>
        <?php if (($plansParent <= 0 && ($plansCanToggle && !$plansLeaf)) || !empty($plansMayPrice)): ?>
        <div class="actions" id="plansPriceSave" style="margin-top:14px">
            <button class="btn" type="submit"><?php echo e($lang === 'en' ? 'Save prices' : 'حفظ الأسعار'); ?></button>
        </div>
        <?php endif; ?>
    </form>
    <?php endif; ?>

    <?php if (!$plansPriceGroups && ($plansFtth || $elPlanRows || $plansHasEarthlink)): ?>
    <style>
    .ftth-plans-wrap {
      margin-top: 10px;
      border: 1px solid #e2e8f0;
      border-radius: 16px;
      overflow: hidden;
      background: #fff;
      box-shadow: 0 10px 24px rgba(15, 23, 42, 0.04);
    }
    .ftth-plans-table {
      width: 100%;
      border-collapse: collapse;
      font-family: var(--font, Tajawal, sans-serif);
    }
    .ftth-plans-table thead th {
      background: linear-gradient(180deg, #f8fafc 0%, #f1f5f9 100%);
      color: #334155;
      font-size: 13px;
      font-weight: 800;
      padding: 12px 16px;
      border-bottom: 1px solid #e2e8f0;
    }
    .ftth-plans-table thead th.col-name { text-align: right; }
    .ftth-plans-table thead th.col-id { text-align: left; width: 140px; }
    .ftth-plans-table tbody td {
      padding: 13px 16px;
      border-bottom: 1px solid #f1f5f9;
      font-size: 14px;
      font-weight: 700;
      color: #0f172a;
      vertical-align: middle;
    }
    .ftth-plans-table tbody tr:last-child td { border-bottom: 0; }
    .ftth-plans-table tbody tr:nth-child(even) td { background: #fafbfc; }
    .ftth-plans-table tbody tr:hover td { background: #f0f9ff; }
    .ftth-plans-table .col-name { text-align: right; }
    .ftth-plans-table .col-id {
      text-align: left;
      direction: ltr;
      unicode-bidi: isolate;
      color: #64748b;
      font-weight: 700;
      font-variant-numeric: tabular-nums;
    }
    .ftth-plans-table .ftth-id-pill {
      display: inline-block;
      min-width: 52px;
      padding: 4px 10px;
      border-radius: 999px;
      background: #e2e8f0;
      color: #334155;
      font-size: 12px;
      font-weight: 800;
    }
    .ftth-plans-empty {
      padding: 22px 16px;
      text-align: center;
      color: #64748b;
      font-weight: 700;
    }
    .el-plans-head {
      margin: 18px 0 8px;
      font-size: 15px;
      font-weight: 800;
      color: #0f172a;
      display: flex;
      align-items: center;
      gap: 8px;
    }
    .el-plans-head img,
    .plans-co-head img {
      width: 28px;
      height: 28px;
      object-fit: contain;
    }
    .plans-co-head {
      margin: 16px 0 8px;
      display: flex;
      align-items: center;
      gap: 8px;
      font-size: 15px;
      font-weight: 800;
      color: #0f172a;
    }
    </style>
    <?php endif; ?>
    <?php if (!$plansPriceGroups && $plansFtth): ?>
    <div class="plans-co-head">
        <?php
        $ftthLogo = ($plansCoSas && function_exists('platform_company_logo_url')) ? platform_company_logo_url($plansCoSas) : '';
        $ftthCoName = ($plansCoSas && !empty($plansCoSas['name'])) ? (string) $plansCoSas['name'] : ($lang === 'en' ? 'Packages' : 'الباقات');
        ?>
        <?php if ($ftthLogo !== ''): ?><img src="<?php echo e($ftthLogo); ?>" alt=""><?php endif; ?>
        <span><?php echo e($ftthCoName); ?></span>
    </div>
    <div class="ftth-plans-wrap">
        <table class="ftth-plans-table">
            <thead>
            <tr>
                <th class="col-name"><?php echo e($lang === 'en' ? 'Package' : 'الباقة'); ?></th>
                <th class="col-id"><?php echo e($lang === 'en' ? 'SAS id' : 'رقم الساس'); ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($ftthPlanRows as $fpRow): ?>
                <tr>
                    <td class="col-name"><?php echo e($fpRow['name']); ?></td>
                    <td class="col-id">
                        <?php if ($fpRow['sas_profile_id'] > 0): ?>
                            <span class="ftth-id-pill">#<?php echo (int) $fpRow['sas_profile_id']; ?></span>
                        <?php else: ?>
                            <span class="ftth-id-pill">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$ftthPlanRows): ?>
                <tr><td class="ftth-plans-empty" colspan="2"><?php echo e($lang === 'en' ? 'Packages did not load from SAS yet' : 'الباقات ما نزلت من الساس بعد'); ?></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <?php if (!$plansPriceGroups && $plansHasEarthlink): ?>
    <div class="el-plans-head">
        <?php
        $elLogo = ($plansCoEl && function_exists('platform_company_logo_url')) ? platform_company_logo_url($plansCoEl) : '';
        $elCoName = ($plansCoEl && !empty($plansCoEl['name'])) ? (string) $plansCoEl['name'] : ($lang === 'en' ? 'Earthlink packages' : 'باقات إيرث لنك');
        ?>
        <?php if ($elLogo !== ''): ?><img src="<?php echo e($elLogo); ?>" alt=""><?php endif; ?>
        <span><?php echo e($elCoName); ?></span>
    </div>
    <div class="ftth-plans-wrap">
        <table class="ftth-plans-table">
            <thead>
            <tr>
                <th class="col-name"><?php echo e($lang === 'en' ? 'Package' : 'الباقة'); ?></th>
                <th class="col-id"><?php echo e($lang === 'en' ? 'Price' : 'السعر'); ?></th>
                <th class="col-id"><?php echo e($lang === 'en' ? 'Subscribers' : 'المشتركين'); ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($elPlanRows as $elRow): ?>
                <?php
                $elPrice = function_exists('account_viewer_package_price')
                    ? (float) account_viewer_package_price($pdo, isset($elRow['name']) ? $elRow['name'] : '', 0, 0)
                    : 0;
                ?>
                <tr>
                    <td class="col-name"><?php echo e($elRow['name']); ?></td>
                    <td class="col-id"><?php echo e(money_format_iqd($elPrice, isset($config['currency']) ? $config['currency'] : 'د.ع')); ?></td>
                    <td class="col-id"><span class="ftth-id-pill"><?php echo (int) $elRow['users']; ?></span></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$elPlanRows): ?>
                <tr><td class="ftth-plans-empty" colspan="3"><?php echo e($lang === 'en' ? 'No Earthlink packages in cache yet — sync subscribers first' : 'ماكو باقات إيرث بالكاش بعد — زامن المشتركين أولاً'); ?></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <?php if (!$plansFtth && !$plansLeaf): ?>
    <div class="plans-add-panel" id="plansAddPanel"<?php echo $showAdd ? '' : ' hidden'; ?>>
        <h2 style="margin-top:0"><?php echo $editPlan ? t('edit') . ' — ' . e($editPlan['name']) : ($lang === 'en' ? 'Add package' : 'إضافة باقة جديدة'); ?></h2>
        <form method="post">
            <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="<?php echo $editPlan ? 'update' : 'create'; ?>">
            <?php if ($editPlan): ?>
                <input type="hidden" name="id" value="<?php echo (int) $editPlan['id']; ?>">
            <?php endif; ?>
            <div class="form-grid cols-4">
                <div>
                    <label>اسم الباقة</label>
                    <input name="name" placeholder="NB-MAX" required
                           value="<?php echo e($editPlan ? $editPlan['name'] : ''); ?>">
                </div>
                <div>
                    <label>السعر</label>
                    <input type="number" name="cost_price" min="<?php echo $editFloor > 0 ? (int) $editFloor : 0; ?>" step="any" required
                           value="<?php echo e($editPlan ? (string) $editCostShown : '0'); ?>">
                </div>
                <div>
                    <label><?php echo e(t('sort_order')); ?></label>
                    <input type="number" name="sort_order" min="1" step="1" required
                           value="<?php echo e($editPlan ? (string) (int) $editPlan['sort_order'] : (string) $nextSort); ?>">
                </div>
                <div>
                    <label>SAS Profile ID</label>
                    <input type="number" name="sas_profile_id" min="0" step="1"
                           value="<?php echo e($editPlan && !empty($editPlan['sas_profile_id']) ? (string) (int) $editPlan['sas_profile_id'] : ''); ?>"
                           placeholder="من sas_setup.php">
                </div>
            </div>
            <div class="actions">
                <button class="btn" type="submit"><?php echo $editPlan ? 'حفظ التعديل' : 'حفظ الباقة'; ?></button>
                <a class="btn ghost" href="plans.php"><?php echo e($lang === 'en' ? 'Cancel' : 'إلغاء'); ?></a>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <?php if (!$plansPriceGroups && !$plansFtth): ?>
    <?php if ($plansCoSas): ?>
    <div class="plans-co-head">
        <?php $sasLogo = function_exists('platform_company_logo_url') ? platform_company_logo_url($plansCoSas) : ''; ?>
        <?php if ($sasLogo !== ''): ?><img src="<?php echo e($sasLogo); ?>" alt=""><?php endif; ?>
        <span><?php echo e(!empty($plansCoSas['name']) ? $plansCoSas['name'] : ($lang === 'en' ? 'Packages' : 'الباقات')); ?></span>
    </div>
    <?php endif; ?>
    <div class="table-wrap" style="margin-top:14px">
        <table>
            <thead>
            <?php if ($plansLeaf): ?>
            <tr>
                <th>الباقة</th>
                <th>التكلفة</th>
                <th>سعر المشترك</th>
            </tr>
            <?php else: ?>
            <tr>
                <th></th>
                <th>#</th>
                <th>التسلسل</th>
                <th>الباقة</th>
                <th>السعر</th>
                <th>SAS</th>
                <th>الحالة</th>
                <?php if ($plansCanToggle): ?><th>إجراءات</th><?php endif; ?>
            </tr>
            <?php endif; ?>
            </thead>
            <tbody id="plansBody">
            <?php if (!$plans): ?>
                <tr><td colspan="<?php echo $plansLeaf ? 3 : ($plansCanToggle ? 8 : 7); ?>"><?php echo e($lang === 'en' ? 'No packages yet' : 'لا توجد باقات بعد'); ?></td></tr>
            <?php endif; ?>
            <?php foreach ($plans as $p): ?>
                <?php
                $cost = function_exists('account_viewer_package_price')
                    ? account_viewer_package_price(
                        $pdo,
                        isset($p['name']) ? $p['name'] : '',
                        isset($p['sas_profile_id']) ? $p['sas_profile_id'] : 0,
                        isset($p['cost_price']) ? $p['cost_price'] : 0
                    )
                    : (isset($p['cost_price']) ? (float) $p['cost_price'] : 0);
                $retailShown = function_exists('account_viewer_package_retail')
                    ? account_viewer_package_retail(
                        $pdo,
                        isset($p['name']) ? $p['name'] : '',
                        isset($p['sas_profile_id']) ? $p['sas_profile_id'] : 0,
                        isset($p['monthly_price']) ? $p['monthly_price'] : 0
                    )
                    : (isset($p['monthly_price']) ? (float) $p['monthly_price'] : 0);
                $unpriced = ($cost <= 0);
                $rowFloor = plans_floor_for(
                    $floorByName,
                    $floorByPid,
                    isset($p['name']) ? $p['name'] : '',
                    isset($p['sas_profile_id']) ? $p['sas_profile_id'] : 0
                );
                ?>
                <?php if ($plansLeaf): ?>
                <tr>
                    <td><strong><?php echo e($p['name']); ?></strong></td>
                    <td><?php echo e(money_format_iqd($cost, $config['currency'])); ?></td>
                    <td><?php echo e(money_format_iqd($retailShown, $config['currency'])); ?></td>
                </tr>
                <?php else: ?>
                <tr draggable="true" data-id="<?php echo (int) $p['id']; ?>">
                    <td class="drag-handle" title="اسحب">☰</td>
                    <td class="row-num"></td>
                    <td><strong><?php echo (int) $p['sort_order']; ?></strong></td>
                    <td><strong><?php echo e($p['name']); ?></strong></td>
                    <td><?php echo e(money_format_iqd($cost, $config['currency'])); ?></td>
                    <td><?php echo !empty($p['sas_profile_id']) ? ('#' . (int) $p['sas_profile_id']) : '—'; ?></td>
                    <td>
                        <span class="badge <?php echo ((int) $p['is_active'] === 1) ? 'active' : 'expired'; ?>">
                            <?php echo ((int) $p['is_active'] === 1) ? 'مفعّلة' : 'موقوفة'; ?>
                        </span>
                    </td>
                    <?php if ($plansCanToggle): ?>
                    <td>
                        <div class="row-actions">
                            <a class="btn sm secondary" href="plans.php?edit=<?php echo (int) $p['id']; ?>">تعديل</a>
                            <form method="post" style="display:inline">
                                <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                                <input type="hidden" name="action" value="toggle">
                                <input type="hidden" name="id" value="<?php echo (int) $p['id']; ?>">
                                <button class="btn sm ghost" type="submit">تفعيل/إيقاف</button>
                            </form>
                            <form method="post" style="display:inline" onsubmit="return confirm('تحذف الباقة؟');">
                                <input type="hidden" name="csrf" value="<?php echo e(csrf_token()); ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?php echo (int) $p['id']; ?>">
                                <button class="btn sm danger" type="submit">حذف</button>
                            </form>
                        </div>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endif; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<script>
(function () {
  var body = document.getElementById('plansBody');
  if (!body) return;
  var dragEl = null;
  var csrf = <?php echo json_encode(csrf_token()); ?>;

  function renumber() {
    var rows = body.querySelectorAll('tr[data-id]');
    for (var i = 0; i < rows.length; i++) {
      var num = rows[i].querySelector('.row-num');
      if (num) num.textContent = String(i + 1);
    }
  }

  function saveOrder() {
    var ids = [];
    var rows = body.querySelectorAll('tr[data-id]');
    for (var i = 0; i < rows.length; i++) ids.push(rows[i].getAttribute('data-id'));
    var fd = new FormData();
    fd.append('csrf', csrf);
    fd.append('action', 'reorder');
    fd.append('order', ids.join(','));
    fetch('plans.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function () {
        for (var i = 0; i < rows.length; i++) {
          var cell = rows[i].children[2];
          if (cell) cell.innerHTML = '<strong>' + (i + 1) + '</strong>';
        }
      })
      .catch(function () {});
  }

  body.addEventListener('dragstart', function (e) {
    var tr = e.target.closest('tr[data-id]');
    if (!tr) return;
    dragEl = tr;
    tr.classList.add('dragging');
    e.dataTransfer.effectAllowed = 'move';
  });
  body.addEventListener('dragend', function () {
    if (dragEl) dragEl.classList.remove('dragging');
    dragEl = null;
    renumber();
    saveOrder();
  });
  body.addEventListener('dragover', function (e) {
    e.preventDefault();
    var tr = e.target.closest('tr[data-id]');
    if (!tr || !dragEl || tr === dragEl) return;
    var rect = tr.getBoundingClientRect();
    var before = (e.clientY - rect.top) < rect.height / 2;
    body.insertBefore(dragEl, before ? tr : tr.nextSibling);
  });

  renumber();
})();
</script>
<script>
(function () {
  var grantForms = document.querySelectorAll('.js-grant-form');
  for (var gi = 0; gi < grantForms.length; gi++) {
    (function (form) {
      var chk = form.querySelector('.js-grant-chk');
      var val = form.querySelector('.js-grant-on');
      if (!chk || !val) return;
      chk.addEventListener('change', function () {
        val.value = chk.checked ? '1' : '0';
        form.submit();
      });
    })(grantForms[gi]);
  }
  var form = document.getElementById('plansPriceForm');
  var save = document.getElementById('plansPriceSave');
  if (!form) return;
  form.addEventListener('input', function (e) {
    var input = e.target;
    if (!input || !input.classList || !input.classList.contains('js-plan-input')) return;
    if (input.name && input.name.indexOf('[wholesale_price]') !== -1) {
      var row = input.closest('tr');
      var agent = row ? row.querySelector('input[name*="[agent_price]"]') : null;
      if (agent) agent.value = input.value;
    }
    if (save) save.hidden = false;
  });
})();
</script>
<?php render_footer(); ?>
