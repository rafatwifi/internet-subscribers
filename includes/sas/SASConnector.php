<?php

$aesFile = __DIR__ . '/aes.php';
if (is_file($aesFile)) {
    require_once $aesFile;
}

if (!class_exists('SASConnector')) {
class SASConnector
{
    private $host;
    private $username;
    private $password;
    private $portal;
    private $base_url;
    private $aes;
    private $token;
    private $loginUser = null;
    private $timeout = 45;
    private $lastError = '';
    private $lastDebug = array();
    public $lastOnlineListOk = false;
    public $lastOnlineComplete = false;
    public $lastOnlineTotal = -1;
    public $lastSessionListOk = false;

    private $secretKey = 'abcdefghijuklmno0123456789012345';
    private $reclaimUser = '';
    private $reclaimPass = '';

    public function __construct($host, $username, $password, $portal = 'acp')
    {
        $this->aes = new AESController();
        $this->username = $username;
        $this->password = $password;
        $this->host = $this->normalizeHost($host);
        $this->portal = $portal;

        $p = ($portal === 'ucp') ? 'user' : 'admin';
        $this->base_url = 'https://' . $this->host . '/' . $p . '/api/index.php/api/';
    }

    private function normalizeHost($host)
    {
        $host = trim((string) $host);
        $host = preg_replace('#^https?://#i', '', $host);
        $host = preg_replace('#/.*$#', '', $host);
        return rtrim($host, '/');
    }

    public function getLastError()
    {
        return $this->lastError;
    }

    public function getLastDebug()
    {
        return $this->lastDebug;
    }

    public function getBaseUrl()
    {
        return $this->base_url;
    }

    public function post($route, $payload, $withAuth = true, $httpMethod = 'POST')
    {
        $json = json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        if ($json === false) {
            return array(
                '__json_error' => true,
                'message' => json_last_error_msg(),
            );
        }

        $e_json = $this->aes->encrypt($json, $this->secretKey);
        $origin = 'https://' . $this->host;

        $headers = array(
            'Accept: application/json, text/plain, */*',
            'Content-Type: application/json',
            'Accept-Language: en-US,en;q=0.9',
            'Origin: ' . $origin,
            'Referer: ' . $origin . '/',
            'User-Agent: Mozilla/5.0 (compatible; WiFi-Net-SALES/1.0)',
        );

        if ($withAuth) {
            if (!$this->token && !$this->login()) {
                return array(
                    '__auth_error' => true,
                    'message' => 'SAS login failed',
                );
            }
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }

        $bodyJson = json_encode(array('payload' => $e_json));
        $res = $this->curlRequest($httpMethod, $this->base_url . $route, $bodyJson, $headers);

        if (isset($res['__curl_error'])) {
            return $res;
        }

        if ($withAuth && isset($res['status']) && (int) $res['status'] === 401) {
            $this->token = '';
            $this->clearTokenCache();
        }

        if ($res['status'] >= 200 && $res['status'] < 400) {
            return $res['body'];
        }

        return array(
            '__http_error' => true,
            'status' => $res['status'],
            'body' => $res['body'],
            'route' => $route,
            'payload_sent' => $payload,
        );
    }

    public function get($route, $withAuth = true)
    {
        $origin = 'https://' . $this->host;
        $headers = array(
            'Accept: application/json, text/plain, */*',
            'Accept-Language: en-US,en;q=0.9',
            'Origin: ' . $origin,
            'Referer: ' . $origin . '/',
            'User-Agent: Mozilla/5.0 (compatible; WiFi-Net-SALES/1.0)',
        );

        if ($withAuth) {
            if (!$this->token && !$this->login()) {
                return array(
                    '__auth_error' => true,
                    'message' => 'SAS login failed',
                );
            }
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }

        $res = $this->curlRequest('GET', $this->base_url . $route, null, $headers);

        if (isset($res['__curl_error'])) {
            return $res;
        }

        if ($withAuth && isset($res['status']) && (int) $res['status'] === 401) {
            $this->token = '';
            $this->clearTokenCache();
        }

        if ($res['status'] >= 200 && $res['status'] < 400) {
            return $res['body'];
        }

        return array(
            '__http_error' => true,
            'status' => $res['status'],
            'body' => $res['body'],
        );
    }

    private function curlRequest($method, $url, $body, $headers)
    {
        if (!function_exists('curl_init')) {
            return array(
                '__curl_error' => true,
                'message' => 'PHP cURL extension is required',
            );
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $timeout = isset($this->timeout) ? (int) $this->timeout : 45;
        if ($timeout < 3) {
            $timeout = 3;
        }
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(15, $timeout));
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
        if (defined('CURL_SSLVERSION_TLSv1_2')) {
            curl_setopt($ch, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $methodUp = strtoupper((string) $method);
        if ($methodUp === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        } elseif ($methodUp === 'PUT' || $methodUp === 'PATCH') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $methodUp);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $responseBody = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($responseBody === false) {
            return array(
                '__curl_error' => true,
                'message' => $err !== '' ? $err : 'cURL request failed',
            );
        }

        return array(
            'status' => $status,
            'body' => $responseBody,
        );
    }

    public function login($otp = '')
    {
        $this->lastError = '';
        $this->lastDebug = array(
            'url' => $this->base_url . (($this->portal === 'ucp') ? 'auth/login' : 'login'),
            'host' => $this->host,
            'username' => $this->username,
        );

        $payload = array(
            'username' => $this->username,
            'password' => $this->password,
        );
        if ($this->portal === 'ucp') {
            $payload['language'] = 'ar';
        }
        $otp = trim((string) $otp);
        if ($otp === '') {
            $cached = $this->readTokenCache();
            if ($cached !== '') {
                $this->token = $cached;
                return true;
            }
        }
        if ($otp !== '') {
            $payload['code'] = $otp;
            $payload['otp'] = $otp;
            $payload['one_time_password'] = $otp;
            $payload['google2fa'] = $otp;
            $payload['google2fa_code'] = $otp;
        }

        $route = ($this->portal === 'ucp') ? 'auth/login' : 'login';
        $res = $this->post($route, $payload, false);

        if (is_array($res)) {
            $rawBody = isset($res['body']) ? (string) $res['body'] : '';
            $parsed = $this->decodeLoginBody($rawBody);
            if ($this->loginBodyNeedsOtp($parsed, $rawBody)) {
                $this->lastError = ($otp !== '') ? 'OTP_INVALID' : 'OTP_REQUIRED';
                $this->lastDebug['response_type'] = 'otp';
                return false;
            }
            $this->lastError = $this->describeErrorArray($res);
            $this->lastDebug['response_type'] = 'error_array';
            $this->lastDebug['http_status'] = isset($res['status']) ? $res['status'] : null;
            $this->lastDebug['body_snippet'] = $this->snippet(isset($res['body']) ? $res['body'] : (isset($res['message']) ? $res['message'] : ''));
            return false;
        }

        if (!is_string($res) || trim($res) === '') {
            $this->lastError = 'SAS رجع رد فارغ من مسار الدخول';
            $this->lastDebug['response_type'] = 'empty';
            return false;
        }

        $this->lastDebug['body_snippet'] = $this->snippet($res);
        $t = json_decode($res, true);
        if (!is_array($t)) {
            $this->lastError = 'رد الدخول ليس JSON صالح';
            $this->lastDebug['json_error'] = json_last_error_msg();
            return false;
        }

        if (!empty($t['payload'])) {
            try {
                $decrypted = $this->aes->decrypt($t['payload'], $this->secretKey);
                $decoded = json_decode($decrypted, true);
                if (is_array($decoded)) {
                    $t = $decoded;
                    $this->lastDebug['decrypted_keys'] = array_keys($t);
                } else {
                    $this->lastError = 'فشل فك تشفير رد الدخول';
                    return false;
                }
            } catch (Exception $e) {
                $this->lastError = 'فشل فك التشفير: ' . $e->getMessage();
                return false;
            }
        } else {
            $this->lastDebug['response_keys'] = array_keys($t);
        }

        $token = $this->extractToken($t);
        if ($this->loginBodyNeedsOtp($t, '') && $token === '') {
            $this->lastError = ($otp !== '') ? 'OTP_INVALID' : 'OTP_REQUIRED';
            $this->lastDebug['response_type'] = 'otp';
            return false;
        }
        if ($token !== '') {
            $this->token = $token;
            $this->writeTokenCache($token);
            if (isset($t['user']) && is_array($t['user'])) {
                $this->loginUser = $t['user'];
            } elseif (isset($t['manager']) && is_array($t['manager'])) {
                $this->loginUser = $t['manager'];
            } elseif (isset($t['data']) && is_array($t['data']) && !isset($t['data'][0])) {
                $this->loginUser = $t['data'];
            } else {
                $this->loginUser = $t;
            }
            return true;
        }

        $msg = '';
        if (!empty($t['message'])) {
            $msg = is_string($t['message']) ? $t['message'] : json_encode($t['message']);
        } elseif (!empty($t['error'])) {
            $msg = is_string($t['error']) ? $t['error'] : json_encode($t['error']);
        } elseif (!empty($t['status'])) {
            $msg = 'status=' . $t['status'];
        }
        $this->lastError = $msg !== ''
            ? ('SAS رفض الدخول: ' . $msg)
            : 'SAS رد بدون token — غالباً يوزر/باسورد غلط';
        return false;
    }

    private function decodeLoginBody($raw)
    {
        $raw = (string) $raw;
        if ($raw === '') {
            return null;
        }
        $t = json_decode($raw, true);
        if (!is_array($t)) {
            return null;
        }
        if (!empty($t['payload']) && is_string($t['payload'])) {
            try {
                $decrypted = $this->aes->decrypt($t['payload'], $this->secretKey);
                $decoded = json_decode($decrypted, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            } catch (Exception $e) {
            }
        }
        return $t;
    }

    private function loginBodyNeedsOtp($t, $rawText)
    {
        $blob = strtolower(trim((string) $rawText));
        if (is_array($t)) {
            $flags = array('requires_2fa', 'require_2fa', 'two_factor', 'otp_required', 'google2fa', 'google2fa_enabled');
            foreach ($flags as $k) {
                if (!empty($t[$k]) && $t[$k] !== '0' && $t[$k] !== 0 && $t[$k] !== false) {
                    return true;
                }
            }
            if (isset($t['status']) && in_array((int) $t['status'], array(202, 428), true) && $this->extractToken($t) === '') {
                $msg = '';
                if (!empty($t['message']) && is_string($t['message'])) {
                    $msg = strtolower($t['message']);
                }
                if ($msg === '' || strpos($msg, 'otp') !== false || strpos($msg, '2fa') !== false || strpos($msg, 'code') !== false) {
                    return true;
                }
            }
            $blob .= ' ' . strtolower(json_encode($t));
        }
        if ($blob === '') {
            return false;
        }
        $needles = array(
            '2fa', 'two factor', 'two_factor', 'twofactor', 'otp', 'totp',
            'authenticator', 'google auth', 'google2fa', 'one_time',
            'verification code', 'enter the code', 'مصادقة', 'رمز التحقق',
        );
        foreach ($needles as $n) {
            if (strpos($blob, $n) !== false) {
                return true;
            }
        }
        return false;
    }

    private function tokenCachePath()
    {
        $dir = dirname(__DIR__, 2) . '/storage/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir . '/sas_jwt_' . md5(strtolower($this->host . '|' . $this->username)) . '.json';
    }

    private function readTokenCache()
    {
        $path = $this->tokenCachePath();
        if (!is_file($path)) {
            return '';
        }
        $j = json_decode((string) @file_get_contents($path), true);
        if (!is_array($j) || empty($j['token']) || !is_string($j['token'])) {
            return '';
        }
        if ($this->jwtStillValid($j['token'])) {
            return $j['token'];
        }
        $exp = $this->jwtExpiry($j['token']);
        if ($exp <= 0 && (time() - (int) @filemtime($path)) <= 21600) {
            return $j['token'];
        }
        return '';
    }

    private function jwtExpiry($token)
    {
        $parts = explode('.', (string) $token);
        if (count($parts) < 2) {
            return 0;
        }
        $pad = strtr($parts[1], '-_', '+/');
        $mod = strlen($pad) % 4;
        if ($mod) {
            $pad .= str_repeat('=', 4 - $mod);
        }
        $p = json_decode((string) base64_decode($pad), true);
        if (!is_array($p) || empty($p['exp'])) {
            return 0;
        }
        return (int) $p['exp'];
    }

    private function jwtStillValid($token)
    {
        $exp = $this->jwtExpiry($token);
        return $exp > (time() + 45);
    }

    private function clearTokenCache()
    {
        $path = $this->tokenCachePath();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /** امسح الجلسة المخزّنة محلياً (قطع ربط الريسيلر من الإعدادات) */
    public function forgetCachedSession()
    {
        $this->token = '';
        $this->clearTokenCache();
    }

    private function writeTokenCache($token)
    {
        $token = (string) $token;
        if ($token === '') {
            return;
        }
        @file_put_contents($this->tokenCachePath(), json_encode(array('token' => $token, 'at' => time())), LOCK_EX);
    }

    private function extractToken($t)
    {
        if (!is_array($t)) {
            return '';
        }
        $keys = array('token', 'Token', 'access_token', 'accessToken', 'jwt');
        foreach ($keys as $k) {
            if (!empty($t[$k]) && is_string($t[$k])) {
                return $t[$k];
            }
        }
        if (isset($t['data']) && is_array($t['data'])) {
            return $this->extractToken($t['data']);
        }
        if (isset($t['user']) && is_array($t['user'])) {
            return $this->extractToken($t['user']);
        }
        return '';
    }

    private function describeErrorArray($res)
    {
        if (isset($res['__curl_error'])) {
            return 'cURL: ' . (isset($res['message']) ? $res['message'] : 'request failed');
        }
        if (isset($res['__http_error'])) {
            $st = isset($res['status']) ? (int) $res['status'] : 0;
            $body = $this->snippet(isset($res['body']) ? $res['body'] : '');
            return 'HTTP ' . $st . ($body !== '' ? (' — ' . $body) : '');
        }
        if (isset($res['__auth_error']) || isset($res['__json_error']) || isset($res['__exception'])) {
            return isset($res['message']) ? (string) $res['message'] : 'SAS request error';
        }
        return 'خطأ SAS غير معروف';
    }

    private function snippet($text)
    {
        $text = trim(preg_replace('/\s+/', ' ', (string) $text));
        if (strlen($text) > 240) {
            $text = substr($text, 0, 240) . '…';
        }
        return $text;
    }

    public function getProfiles()
    {
        if (!$this->token && !$this->login()) {
            return array();
        }
        return $this->parseApiResponse($this->get('list/profile/0', true));
    }

    public function getManagers($start = 0, $length = 1000)
    {
        if (!$this->token && !$this->login()) {
            return array();
        }
        $start = (int) $start;
        if ($start < 0) {
            $start = 0;
        }
        $length = (int) $length;
        if ($length < 1) {
            $length = 1000;
        }
        if ($length > 1000) {
            $length = 1000;
        }

        $dtParams = array(
            'draw' => 1,
            'start' => $start,
            'length' => $length,
            'search' => array('value' => '', 'regex' => false),
        );

        $res = $this->post('index/manager', $dtParams, true);
        if (is_string($res) && $res !== '') {
            $data = $this->parseApiResponse($res);
            if (!empty($data)) {
                return $data;
            }
        }

        $fallback = $this->parseApiResponse($this->get('index/manager?page=1&limit=1000', true));
        $rows = $this->normalizeUserList(is_array($fallback) ? $fallback : array());
        if ($rows) {
            return $rows;
        }
        foreach (array('index/managers', 'manager/index', 'index/agent', 'index/reseller') as $route) {
            $try = $this->parseApiResponse($this->post($route, $dtParams, true));
            $rows = $this->normalizeUserList(is_array($try) ? $try : array());
            if ($rows) {
                return $rows;
            }
        }
        return is_array($fallback) ? $fallback : array();
    }

    private function liftOnlineUsername(&$row)
    {
        if (!is_array($row)) {
            return '';
        }
        $keys = array('username', 'user_name', 'login');
        foreach ($keys as $k) {
            if (!empty($row[$k]) && !is_array($row[$k])) {
                $v = trim((string) $row[$k]);
                if ($v !== '') {
                    $row['username'] = $v;
                    return strtolower($v);
                }
            }
        }
        foreach (array('user', 'subscriber', 'customer', 'account') as $nest) {
            if (!isset($row[$nest]) || !is_array($row[$nest])) {
                continue;
            }
            foreach ($keys as $k) {
                if (empty($row[$nest][$k]) || is_array($row[$nest][$k])) {
                    continue;
                }
                $v = trim((string) $row[$nest][$k]);
                if ($v !== '') {
                    $row['username'] = $v;
                    return strtolower($v);
                }
            }
        }
        return '';
    }

    public function getManagerById($id)
    {
        $id = (int) $id;
        if ($id <= 0) {
            return array();
        }
        if (!$this->token && !$this->login()) {
            return array();
        }
        return $this->parseApiResponse($this->get('manager/' . $id, true));
    }

    public function createUser($payload)
    {
        if (!$this->token && !$this->login()) {
            return array('__auth_error' => true, 'message' => 'SAS login failed');
        }
        return $this->parseApiResponse($this->post('user', $payload, true));
    }

    public function activateUserReward($username, $profileId, $units = 1, $userId = 0)
    {
        return $this->activateUserCredit($username, $profileId, $units, $userId, 'reward_points');
    }

    /**
     * تست يوم/أيام بنقاط تشجيعية فقط، بدون مسار تفعيل الكاش أو الآجل.
     */
    public function giveRewardTest($username, $profileId, $userId = 0)
    {
        if (!$this->token && !$this->login()) {
            return array('success' => false, 'message' => 'فشل تسجيل الدخول للساس');
        }
        $username = (string) $username;
        $profileId = (int) $profileId;
        $userId = (int) $userId;
        $looked = $this->findUserByUsername($username);
        $liveId = $this->connectorUserId($looked);
        if ($liveId > 0) {
            $userId = $liveId;
        } elseif ($userId <= 0) {
            return array('success' => false, 'message' => 'رقم المستخدم بالساس غير موجود');
        }
        if ($userId > 0 && method_exists($this, 'getActivationData')) {
            $this->getActivationData($userId);
        }
        $beforeTs = $this->liveExpireTs($userId, $username);
        $payloads = array(
            array(
                'user_id' => $userId,
                'id' => $userId,
                'username' => $username,
                'profile_id' => $profileId,
                'method' => 'reward_points',
                'units' => 1,
                'user_price' => 0,
                'transaction_id' => '',
                'comments' => '',
            ),
        );
        $routes = array('user/extend');
        $reason = '';
        foreach ($routes as $route) {
            foreach ($payloads as $payload) {
                $last = $this->postActivate($route, $payload);
                if ($this->isRouteMissing($last) || $this->isMethodNotAllowed($last)) {
                    break;
                }
                if ($this->isProfileStillActiveRes($last)) {
                    continue;
                }
                $afterTs = $this->liveExpireTs($userId, $username);
                if ($afterTs > $beforeTs && ($afterTs - $beforeTs) >= 3600) {
                    $last['_verified'] = 1;
                    $last['success'] = true;
                    $last['message'] = '';
                    return $last;
                }
                $hint = $this->rewardTestReason($last);
                if ($hint !== '') {
                    $reason = $hint;
                }
            }
        }
        return array('success' => false, 'message' => $reason !== '' ? $reason : 'فشل');
    }

    private function rewardTestReason($res)
    {
        if (!is_array($res)) {
            return '';
        }
        $msg = isset($res['message']) ? trim((string) $res['message']) : '';
        $low = strtolower($msg);
        if ($low === '' || strpos($low, '404') !== false || strpos($low, 'not found') !== false
            || strpos($msg, 'المسار غير موجود') !== false) {
            return '';
        }
        if (strpos($low, 'still_active') !== false || strpos($low, 'still active') !== false) {
            return '';
        }
        if (strpos($low, 'insufficient') !== false || strpos($low, 'not enough') !== false
            || (strpos($low, 'reward') !== false && strpos($low, 'point') !== false)) {
            return 'النقاط التشجيعية غير كافية';
        }
        if (strpos($low, 'server error') !== false) {
            return '';
        }
        if (strpos($low, 'invalid_user') !== false || strpos($low, 'invalid user') !== false) {
            return 'رقم المستخدم بالساس غير صحيح';
        }
        if (strpos($low, 'invalid_profile') !== false || strpos($low, 'invalid profile') !== false) {
            return 'باقة التست غير متاحة';
        }
        if (function_exists('mb_strlen') && mb_strlen($msg, 'UTF-8') > 90) {
            return '';
        }
        return $msg;
    }

    public function activateUserCredit($username, $profileId, $units = 1, $userId = 0, $payMethod = 'credit')
    {
        if (!$this->token && !$this->login()) {
            return array('__auth_error' => true, 'message' => 'SAS login failed');
        }

        $payMethod = ($payMethod === 'reward_points') ? 'reward_points' : 'credit';
        $username = (string) $username;
        $profileId = (int) $profileId;
        $units = max(1, (int) $units);
        $userId = (int) $userId;
        if ($userId <= 0) {
            $userId = $this->connectorUserId($this->findUserByUsername($username));
        }

        $beforeTs = $this->liveExpireTs($userId, $username);
        if ($userId > 0 && method_exists($this, 'getActivationData')) {
            $this->getActivationData($userId);
        }
        $stillRunning = ($beforeTs > time());
        $fromNow = $stillRunning ? 1 : 0;
        $fromNext = $stillRunning ? 0 : 1;
        $payloads = array();
        if ($userId > 0) {
            $payloads[] = array(
                'id' => $userId,
                'user_id' => $userId,
                'username' => $username,
                'profile_id' => $profileId,
                'units' => $units,
                'from_expiration' => $fromNow,
                'from_expire' => $fromNow,
                'method' => $payMethod,
            );
            $payloads[] = array(
                'id' => $userId,
                'user_id' => $userId,
                'username' => $username,
                'profile_id' => $profileId,
                'units' => $units,
                'from_expiration' => $fromNext,
                'from_expire' => $fromNext,
                'method' => $payMethod,
            );
            if ($payMethod !== 'reward_points') {
                $payloads[] = array(
                    'id' => $userId,
                    'user_id' => $userId,
                    'username' => $username,
                    'profile_id' => $profileId,
                    'units' => $units,
                    'from_expiration' => 1,
                    'method' => 'manager_balance',
                );
            }
            $payloads[] = array(
                'id' => $userId,
                'user_id' => $userId,
                'username' => $username,
                'profile_id' => $profileId,
                'units' => $units,
            );
            $payloads[] = array(
                'user_id' => $userId,
                'profile_id' => $profileId,
                'units' => $units,
                'from_expiration' => 1,
            );
            $payloads[] = array(
                'id' => $userId,
                'profile_id' => $profileId,
                'units' => $units,
            );
        }
        $payloads[] = array(
            'username' => $username,
            'profile_id' => $profileId,
            'units' => $units,
            'from_expiration' => 1,
        );
        $payloads[] = array(
            'username' => $username,
            'profile_id' => $profileId,
            'units' => $units,
        );

        if ($payMethod === 'reward_points') {
            $routes = array(
                'user/activate/test',
                'user/extension',
                'user/activate',
                'user/activate/reward_points',
                'user/activate/rewardPoints',
                'user/activate/points',
            );
            if ($userId > 0) {
                $routes[] = 'user/' . $userId . '/activate/reward_points';
            }
        } else {
            $routes = array(
                'user/activate',
                'user/activate/credit',
                'user/activate/managerBalance',
                'user/activate/manager_balance',
                'user/purchase',
            );
            if ($userId > 0) {
                $routes[] = 'user/' . $userId . '/activate/credit';
                $routes[] = 'user/' . $userId . '/renew';
            }
        }

        $last = array();
        foreach ($routes as $route) {
            foreach ($payloads as $payload) {
                $last = $this->postActivate($route, $payload);
                if ($this->isRouteMissing($last) || $this->isMethodNotAllowed($last)) {
                    break;
                }
                if ($this->isProfileStillActiveRes($last)) {
                    continue;
                }
                if ($this->isHardActivateFail($last)) {
                    return $last;
                }
                if ($this->isActivateOk($last)) {
                    $afterTs = $this->liveExpireTs($userId, $username);
                    $delta = abs((int) $afterTs - (int) $beforeTs);
                    if ($this->expireMoved($beforeTs, $afterTs) || ($afterTs > $beforeTs && ($afterTs - $beforeTs) >= 3600) || ($payMethod === 'reward_points' && $afterTs > time() && $delta >= 60)) {
                        $last['_verified'] = 1;
                        $last['success'] = true;
                        $last['message'] = '';
                        return $last;
                    }
                    if ($payMethod === 'reward_points') {
                        $explicit = isset($last['success']) && ($last['success'] === true || $last['success'] === 1 || $last['success'] === '1' || $last['success'] === 'true');
                        $statusOk = isset($last['status']) && (int) $last['status'] === 200;
                        if (($explicit || $statusOk) && !$this->isHardActivateFail($last)) {
                            $last['_api_ok'] = 1;
                            $last['success'] = true;
                            return $last;
                        }
                    }
                    continue;
                }
                $msg = isset($last['message']) ? strtolower((string) $last['message']) : '';
                if ($msg !== '' && strpos($msg, 'missing') === false && strpos($msg, 'required') === false
                    && strpos($msg, 'ناقص') === false) {
                    continue;
                }
            }
        }
        if (!is_array($last) || count($last) === 0) {
            $last = array();
        }
        $last['success'] = false;
        $hint = isset($last['message']) ? trim((string) $last['message']) : '';
        if (strpos($hint, '404') !== false || strpos($hint, 'المسار غير موجود') !== false) {
            $hint = '';
        }
        $last['message'] = ($hint !== '' ? ($hint . ' — ') : '')
            . 'الساس ما غيّر تاريخ الانتهاء بعد طلب التفعيل';
        return $last;
    }

    public function setTimeout($seconds)
    {
        $this->timeout = max(3, (int) $seconds);
    }

    public function setReclaimAccount($username, $password)
    {
        $this->reclaimUser = trim((string) $username);
        $this->reclaimPass = (string) $password;
    }

    public function getLoginUser()
    {
        if (!$this->token && !$this->login()) {
            return null;
        }
        return is_array($this->loginUser) ? $this->loginUser : null;
    }

    public function getJwtPayload()
    {
        if (!$this->token && !$this->login()) {
            return null;
        }
        $parts = explode('.', (string) $this->token);
        if (count($parts) < 2) {
            return null;
        }
        $b64 = strtr($parts[1], '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        $json = base64_decode($b64);
        $data = json_decode($json, true);
        return is_array($data) ? $data : null;
    }

    public function getUserById($id)
    {
        $id = (int) $id;
        if ($id <= 0) {
            return array();
        }
        if (!$this->token && !$this->login()) {
            return array();
        }
        return $this->parseApiResponse($this->get('user/' . $id, true));
    }

    public function listActivationsPage($page, $count)
    {
        if (!$this->token && !$this->login()) {
            return array();
        }
        $page = (int) $page;
        if ($page < 1) {
            $page = 1;
        }
        $count = (int) $count;
        if ($count < 1) {
            $count = 100;
        }
        if ($count > 200) {
            $count = 200;
        }
        $payload = array(
            'page' => $page,
            'count' => $count,
            'search' => '',
            'sortBy' => 'id',
            'direction' => 'desc',
        );
        $rows = $this->parseApiResponse($this->post('index/activations', $payload, true));
        if (!is_array($rows)) {
            return array();
        }
        if (isset($rows['data']) && is_array($rows['data'])) {
            $rows = $rows['data'];
        }
        if (!isset($rows[0]) || !is_array($rows[0])) {
            return array();
        }
        return $rows;
    }

    public function getAllowedExtensions($profileId)
    {
        $profileId = (int) $profileId;
        if ($profileId <= 0) {
            return array();
        }
        if (!$this->token && !$this->login()) {
            return array();
        }
        return $this->normalizeUserList(
            $this->parseApiResponse($this->get('allowedExtensions/' . $profileId, true))
        );
    }

    public function getExtensionData($userId)
    {
        $userId = (int) $userId;
        if ($userId <= 0) {
            return array();
        }
        if (!$this->token && !$this->login()) {
            return array();
        }
        return $this->parseApiResponse($this->get('user/extensionData/' . $userId, true));
    }

    public function getActivationData($userId)
    {
        $userId = (int) $userId;
        if ($userId < 0) {
            return array();
        }
        if (!$this->token && !$this->login()) {
            return array();
        }
        return $this->parseApiResponse($this->get('user/activationData/' . $userId, true));
    }

    public function getDashboardManager()
    {
        if (!$this->token && !$this->login()) {
            return array();
        }
        return $this->parseApiResponse($this->post('dashboardManager', array(), true));
    }

    public function getFinanceDashboard()
    {
        if (!$this->token && !$this->login()) {
            return array();
        }
        foreach (array('advancedDashboard/finance', 'advancedDashboard/Finance') as $route) {
            foreach (array('get', 'post') as $how) {
                if ($how === 'get') {
                    $full = $this->decodeApiBody($this->get($route, true), false);
                } else {
                    $full = $this->decodeApiBody($this->post($route, array(), true), false);
                }
                if (!is_array($full) || isset($full['__http_error']) || isset($full['__auth_error'])
                    || isset($full['__curl_error'])) {
                    continue;
                }
                return $full;
            }
        }
        return array();
    }

    public function getCurrentManagerLive()
    {
        if (!$this->token && !$this->login()) {
            return array();
        }
        $login = is_array($this->loginUser) ? $this->loginUser : array();
        if (isset($login['user']) && is_array($login['user'])) {
            $login = $login['user'];
        } elseif (isset($login['manager']) && is_array($login['manager'])) {
            $login = $login['manager'];
        }
        $mid = 0;
        if (isset($login['id']) && is_numeric($login['id'])) {
            $mid = (int) $login['id'];
        }
        $uname = '';
        if (!empty($login['username'])) {
            $uname = trim((string) $login['username']);
        }
        if ($uname === '') {
            $uname = trim((string) $this->username);
        }
        $out = array();
        $want = strtolower($uname);

        if (method_exists($this, 'getFinanceDashboard')) {
            $fin = $this->getFinanceDashboard();
            if (is_array($fin) && $fin) {
                array_unshift($out, $fin);
                if (isset($fin['data']) && is_array($fin['data']) && !isset($fin['data'][0])) {
                    array_unshift($out, $fin['data']);
                }
            }
        }

        $push = function ($full) use (&$out) {
            if (!is_array($full) || isset($full['__http_error']) || isset($full['__auth_error'])
                || isset($full['__curl_error'])) {
                return;
            }
            $out[] = $full;
            if (isset($full['data']) && is_array($full['data'])) {
                if (!isset($full['data'][0])) {
                    $out[] = $full['data'];
                } elseif (is_array($full['data'][0])) {
                    $out[] = $full['data'][0];
                }
            }
            if (isset($full['manager']) && is_array($full['manager'])) {
                $out[] = $full['manager'];
            }
            if (isset($full['user']) && is_array($full['user']) && !isset($full['user'][0])) {
                $out[] = $full['user'];
            }
            if (isset($full['data']['manager']) && is_array($full['data']['manager'])) {
                $out[] = $full['data']['manager'];
            }
        };

        if ($mid > 0) {
            foreach (array('manager/' . $mid, 'manager/overview/' . $mid, 'manager/show/' . $mid) as $route) {
                $push($this->decodeApiBody($this->get($route, true), false));
                $push($this->decodeApiBody($this->post($route, array(), true), false));
            }
        }

        $payload = array(
            'page' => 1,
            'count' => 50,
            'sortBy' => 'username',
            'direction' => 'asc',
            'search' => $uname,
        );
        $idx = $this->decodeApiBody($this->post('index/manager', $payload, true), false);
        $rows = $this->normalizeUserList($idx);
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $u = isset($row['username']) ? strtolower(trim((string) $row['username'])) : '';
            $rid = (isset($row['id']) && is_numeric($row['id'])) ? (int) $row['id'] : 0;
            if (($want !== '' && $u === $want) || ($mid > 0 && $rid === $mid)) {
                $out[] = $row;
            }
        }

        $dash = $this->decodeApiBody($this->post('dashboardManager', array(), true), false);
        $push($dash);

        return $out;
    }

    public function getFirstUser()
    {
        $page = $this->listUsersPage(0, 1, '');
        if (!empty($page['ok']) && isset($page['rows'][0]) && is_array($page['rows'][0])) {
            return $page['rows'][0];
        }
        return null;
    }

    /**
     * قائمة المستخدمين — صيغة SAS الرسمية: page / count / sortBy
     */
    public function listUsersPage($start, $length, $search = '', $parentId = 0, $extra = null)
    {
        if (!$this->token && !$this->login()) {
            return array(
                'ok' => false,
                'rows' => array(),
                'total' => 0,
                'filtered' => 0,
                'complete' => false,
                'via' => '',
                'message' => $this->lastError !== '' ? $this->lastError : 'SAS login failed',
            );
        }

        $length = max(10, (int) $length);
        $page = (int) floor(max(0, (int) $start) / $length) + 1;
        $payload = array(
            'page' => $page,
            'count' => $length,
            'sortBy' => 'username',
            'direction' => 'asc',
            'search' => (string) $search,
            'status' => '',
            'with_traffic' => 1,
        );
        $parentId = (int) $parentId;
        if ($parentId > 0) {
            $payload['parent_id'] = $parentId;
            $payload['manager_id'] = $parentId;
        }
        if (is_array($extra)) {
            if (array_key_exists('status', $extra)) {
                $payload['status'] = $extra['status'];
            }
            if (array_key_exists('connection', $extra)) {
                $payload['connection'] = $extra['connection'];
            }
        }
        $full = $this->decodeApiBody($this->post('index/user', $payload, true), false);
        if (isset($full['__http_error']) || isset($full['__auth_error']) || isset($full['__curl_error'])
            || isset($full['__decrypt_error']) || isset($full['__exception']) || isset($full['__json_error'])) {
            return array(
                'ok' => false,
                'rows' => array(),
                'total' => 0,
                'filtered' => 0,
                'complete' => false,
                'via' => 'post:index/user',
                'message' => isset($full['message']) ? (string) $full['message'] : 'SAS list failed',
            );
        }

        $rows = $this->normalizeUserList($full);
        $meta = $full;
        if (isset($full['meta']) && is_array($full['meta'])) {
            $meta = array_merge($full, $full['meta']);
        }
        $total = 0;
        foreach (array('total', 'recordsTotal', 'recordsFiltered') as $k) {
            if (isset($meta[$k]) && is_numeric($meta[$k])) {
                $total = (int) $meta[$k];
                break;
            }
        }
        $lastPage = isset($meta['last_page']) ? (int) $meta['last_page'] : 0;
        $current = isset($meta['current_page']) ? (int) $meta['current_page'] : $page;
        $perPage = isset($meta['per_page']) ? (int) $meta['per_page'] : 0;
        if ($perPage <= 0) {
            $perPage = count($rows) > 0 ? count($rows) : $length;
        }
        if ($total <= 0) {
            $total = ($lastPage > 0) ? ($lastPage * $perPage) : count($rows);
        }
        if ($lastPage > 1) {
            $complete = $current >= $lastPage;
        } elseif ($lastPage === 1) {
            $complete = true;
        } elseif ($total > $perPage) {
            $complete = (($current - 1) * $perPage + count($rows)) >= $total;
        } else {
            $complete = count($rows) === 0 || count($rows) < $perPage;
        }
        if ($current <= 1 && count($rows) >= $perPage && $lastPage <= 1 && $total <= count($rows)) {
            $complete = false;
        }

        return array(
            'ok' => true,
            'rows' => $rows,
            'total' => $total,
            'filtered' => $total,
            'complete' => $complete,
            'page' => $current,
            'per_page' => $perPage,
            'last_page' => $lastPage,
            'via' => 'post:index/user page=' . $current,
            'message' => '',
        );
    }

    public function updateUser($userId, $fields)
    {
        $userId = (int) $userId;
        if ($userId <= 0 || (!$this->token && !$this->login())) {
            return array('message' => 'SAS user update failed', 'status' => -1);
        }
        if (!is_array($fields)) {
            $fields = array();
        }
        $current = $this->getUserById($userId);
        if (is_array($current) && !isset($current['__http_error']) && !isset($current['__auth_error'])) {
            if (isset($current['data']) && is_array($current['data']) && !isset($current['username'])) {
                $current = $current['data'];
            }
            $keep = array(
                'username', 'firstname', 'lastname', 'phone', 'email', 'city', 'company',
                'enabled', 'profile_id', 'parent_id',
            );
            foreach ($keep as $k) {
                if (!array_key_exists($k, $fields) && isset($current[$k]) && !is_array($current[$k])) {
                    $fields[$k] = $current[$k];
                }
            }
        }
        $fields['id'] = $userId;
        $fields['user_id'] = $userId;
        $last = array();
        $tries = array(
            array('user/' . $userId, 'PUT'),
            array('user/' . $userId, 'POST'),
            array('user/update', 'POST'),
            array('user/edit', 'POST'),
            array('user/' . $userId . '/edit', 'POST'),
            array('user', 'POST'),
        );
        foreach ($tries as $t) {
            $payload = $fields;
            if ($t[1] === 'POST' && strpos($t[0], 'user/') === 0) {
                $payload['_method'] = 'PUT';
            }
            $last = $this->parseApiResponse($this->post($t[0], $payload, true, $t[1]));
            if ($this->isActivateOk($last)) {
                return $last;
            }
        }
        return $last;
    }

    public function setUserExpiration($userId, $expireSql, $profileId = 0)
    {
        $userId = (int) $userId;
        $expireSql = trim((string) $expireSql);
        $profileId = (int) $profileId;
        if ($userId <= 0 || $expireSql === '') {
            return array('success' => false, 'message' => 'ماكو تاريخ تفعيل');
        }
        $beforeTs = $this->liveExpireTs($userId, '');
        $wantTs = strtotime($expireSql);
        $dateOnly = substr($expireSql, 0, 10);
        $ts = $wantTs ? $wantTs : 0;
        $payloads = array(
            array(
                'id' => $userId,
                'user_id' => $userId,
                'expiration' => $expireSql,
                'enabled' => 1,
            ),
            array(
                'id' => $userId,
                'user_id' => $userId,
                'expiration' => $dateOnly,
                'enabled' => 1,
            ),
            array(
                'id' => $userId,
                'expiration' => $expireSql,
                'expire_at' => $expireSql,
                'expiry' => $expireSql,
                'expiration_date' => $dateOnly,
                'acctexpiration' => $expireSql,
                'enabled' => 1,
            ),
        );
        if ($ts) {
            $payloads[] = array(
                'id' => $userId,
                'user_id' => $userId,
                'expiration' => $ts,
                'enabled' => 1,
            );
        }
        if ($profileId > 0) {
            $withProfile = array();
            foreach ($payloads as $p) {
                $p['profile_id'] = $profileId;
                $withProfile[] = $p;
            }
            $payloads = array_merge($withProfile, $payloads);
        }
        $routes = array(
            array('user/' . $userId, 'PUT'),
            array('user/' . $userId, 'PATCH'),
            array('user/update', 'POST'),
            array('user/' . $userId . '/expiration', 'PUT'),
            array('user/expiration', 'POST'),
            array('user/changeExpiration', 'POST'),
            array('user/setExpiration', 'POST'),
        );
        $last = array();
        foreach ($routes as $t) {
            foreach ($payloads as $payload) {
                $last = $this->parseApiResponse($this->post($t[0], $payload, true, $t[1]));
                if ($this->isRouteMissing($last) || $this->isMethodNotAllowed($last)) {
                    break;
                }
                $afterTs = $this->liveExpireTs($userId, '');
                if ($this->expireMoved($beforeTs, $afterTs)
                    || ($wantTs && $afterTs > 0 && abs($afterTs - $wantTs) < 120)) {
                    if (!is_array($last)) {
                        $last = array();
                    }
                    $last['_verified'] = 1;
                    return $last;
                }
            }
        }
        $merged = $this->updateUser($userId, array(
            'expiration' => $expireSql,
            'enabled' => 1,
            'profile_id' => $profileId,
        ));
        $afterTs = $this->liveExpireTs($userId, '');
        if ($this->expireMoved($beforeTs, $afterTs)
            || ($wantTs && $afterTs > 0 && abs($afterTs - $wantTs) < 120)) {
            if (!is_array($merged)) {
                $merged = array();
            }
            $merged['_verified'] = 1;
            return $merged;
        }
        return array(
            'success' => false,
            'message' => 'تعديل تاريخ الانتهاء بالساس ما نجح',
            'status' => -1,
        );
    }

    public function renameUser($userId, $oldUsername, $newUsername)
    {
        $userId = (int) $userId;
        $oldUsername = trim((string) $oldUsername);
        $newUsername = trim((string) $newUsername);
        if ($userId <= 0 || $newUsername === '' || (!$this->token && !$this->login())) {
            return array('message' => 'SAS rename failed', 'status' => -1);
        }
        if ($oldUsername === $newUsername || $oldUsername === '') {
            return array('success' => true);
        }
        $payload = array(
            'id' => $userId,
            'user_id' => $userId,
            'username' => $oldUsername,
            'old_username' => $oldUsername,
            'new_username' => $newUsername,
            'newUsername' => $newUsername,
        );
        $last = array();
        foreach (array('user/rename', 'user/changeUsername', 'user/' . $userId . '/rename') as $route) {
            $last = $this->parseApiResponse($this->post($route, $payload, true));
            if ($this->isActivateOk($last)) {
                return $last;
            }
        }
        return $this->updateUser($userId, array('username' => $newUsername));
    }

    public function setUserEnabled($userId, $enabled)
    {
        $userId = (int) $userId;
        $on = $enabled ? 1 : 0;
        $action = $on ? 'enable' : 'disable';
        $tries = array(
            array('user/' . $action, array('id' => $userId, 'user_id' => $userId, 'enabled' => $on)),
            array('user/' . $userId, array('id' => $userId, 'enabled' => $on)),
        );
        $last = array();
        foreach ($tries as $t) {
            $last = $this->parseApiResponse($this->post($t[0], $t[1], true));
            if ($this->isActivateOk($last)) {
                return $last;
            }
        }
        return $this->updateUser($userId, array('enabled' => $on));
    }

    /**
     * قطع جلسة المشترك الأونلاين (Disconnect) — يرجع يتصل لحاله.
     */
    public function disconnectUser($userId, $username = '')
    {
        $userId = (int) $userId;
        $username = trim((string) $username);
        if (!$this->token && !$this->login()) {
            return array('__auth_error' => true, 'message' => 'SAS login failed');
        }
        $payloads = array(
            array('user/disconnect', array('id' => $userId, 'user_id' => $userId, 'username' => $username)),
            array('user/kick', array('id' => $userId, 'user_id' => $userId, 'username' => $username)),
            array('user/drop', array('id' => $userId, 'user_id' => $userId, 'username' => $username)),
            array('user/' . $userId . '/disconnect', array('id' => $userId, 'username' => $username)),
            array('online/disconnect', array('id' => $userId, 'user_id' => $userId, 'username' => $username)),
            array('index/disconnect', array('id' => $userId, 'username' => $username)),
            array('index/disconnectUser', array('id' => $userId, 'username' => $username)),
            array('user/dropSession', array('id' => $userId, 'username' => $username)),
        );
        $last = array();
        foreach ($payloads as $t) {
            $last = $this->parseApiResponse($this->post($t[0], $t[1], true));
            if ($this->isActivateOk($last)) {
                return $last;
            }
        }
        return is_array($last) ? $last : array('message' => 'disconnect failed', 'status' => -1);
    }

    /**
     * بينغ جلسة أونلاين من سيرفر الساس (نفس زر Ping في لوحة الساس).
     * $pairs: قائمة من array('username','radacctid') — يرجع username الصغير => ملي ثانية.
     */
    public function pingOnlineUsers($pairs)
    {
        $out = array();
        if (!is_array($pairs) || !$pairs) {
            return $out;
        }
        if (!$this->token && !$this->login()) {
            return $out;
        }
        if (!function_exists('curl_multi_init') || !function_exists('curl_init')) {
            return $out;
        }
        $origin = 'https://' . $this->host;
        $headers = array(
            'Accept: application/json, text/plain, */*',
            'Content-Type: application/json',
            'Accept-Language: en-US,en;q=0.9',
            'Origin: ' . $origin,
            'Referer: ' . $origin . '/',
            'User-Agent: Mozilla/5.0 (compatible; WiFi-Net-SALES/1.0)',
            'Authorization: Bearer ' . $this->token,
        );
        $mh = curl_multi_init();
        $handles = array();
        $n = 0;
        foreach ($pairs as $pair) {
            if ($n >= 40) {
                break;
            }
            if (!is_array($pair)) {
                continue;
            }
            $username = isset($pair['username']) ? trim((string) $pair['username']) : '';
            $rad = isset($pair['radacctid']) ? trim((string) $pair['radacctid']) : '';
            if ($username === '' || $rad === '' || $rad === '0') {
                continue;
            }
            $json = json_encode(
                array('username' => $username, 'radacctid' => $rad),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            );
            if ($json === false) {
                continue;
            }
            $enc = $this->aes->encrypt($json, $this->secretKey);
            $body = json_encode(array('payload' => $enc));
            $ch = curl_init($this->base_url . 'user/ping');
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
            curl_setopt($ch, CURLOPT_TIMEOUT, 8);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            curl_multi_add_handle($mh, $ch);
            $handles[] = array('ch' => $ch, 'user' => strtolower($username));
            $n++;
        }
        $deadline = microtime(true) + 12;
        $active = null;
        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 0.2);
            }
        } while ($active && $status === CURLM_OK && microtime(true) < $deadline);
        foreach ($handles as $h) {
            $body = curl_multi_getcontent($h['ch']);
            $code = (int) curl_getinfo($h['ch'], CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($mh, $h['ch']);
            curl_close($h['ch']);
            if ($code < 200 || $code >= 400 || !is_string($body) || $body === '') {
                continue;
            }
            $decoded = $this->decodeApiBody($body, false);
            $ms = $this->pingMsFromApi($decoded);
            if ($ms !== null) {
                $out[$h['user']] = $ms;
            }
        }
        curl_multi_close($mh);
        return $out;
    }

    private function pingMsFromApi($decoded)
    {
        if (!is_array($decoded) || isset($decoded['__http_error']) || isset($decoded['__auth_error'])
            || isset($decoded['__curl_error']) || isset($decoded['__decrypt_error'])) {
            return null;
        }
        if (isset($decoded['status']) && is_numeric($decoded['status']) && (int) $decoded['status'] !== 200) {
            return null;
        }
        $block = $decoded;
        if (isset($decoded['data']) && is_array($decoded['data'])) {
            $block = $decoded['data'];
        }
        foreach (array('avg', 'min-rtt', 'max-rtt') as $k) {
            if (!isset($block[$k]) || is_array($block[$k])) {
                continue;
            }
            if (function_exists('sas_cache_ping_number')) {
                $n = sas_cache_ping_number($block[$k]);
                if ($n !== null) {
                    return $n;
                }
            }
        }
        $fromText = $this->pingMsFromText($decoded);
        if ($fromText !== null && $fromText > 0) {
            return $fromText;
        }
        if (isset($block['packet-loss'])) {
            $loss = (int) preg_replace('/\D+/', '', (string) $block['packet-loss']);
            if ($loss >= 100) {
                return 0;
            }
        }
        return null;
    }

    private function pingMsFromText($node)
    {
        if (is_string($node)) {
            if (preg_match('/time[=<]\s*([\d.]+)\s*ms/i', $node, $m)) {
                $n = (int) round((float) $m[1]);
                if ($n > 0 && $n < 10000) {
                    return $n;
                }
            }
            if (preg_match('/=\s*([\d.]+)\/([\d.]+)\/([\d.]+)\s*ms/i', $node, $m)) {
                $n = (int) round((float) $m[2]);
                if ($n > 0 && $n < 10000) {
                    return $n;
                }
            }
            return null;
        }
        if (!is_array($node)) {
            return null;
        }
        foreach ($node as $v) {
            $n = $this->pingMsFromText($v);
            if ($n !== null && $n > 0) {
                return $n;
            }
        }
        return null;
    }

    public function changeUserProfile($userId, $profileId, $username = '')
    {
        $userId = (int) $userId;
        $profileId = (int) $profileId;
        $username = trim((string) $username);
        if ($userId <= 0 || $profileId <= 0) {
            return array('status' => -1, 'message' => 'invalid_profile_change', 'success' => false);
        }
        $routes = array('user/changeProfile', 'user/change-profile');
        $whenList = array('immediate', 'expire', 'on_expire');
        $last = array('status' => -1, 'message' => 'change_profile_failed', 'success' => false);
        $sawStillActive = false;
        foreach ($whenList as $when) {
            $payload = array(
                'id' => $userId,
                'user_id' => $userId,
                'profile_id' => $profileId,
                'when' => $when,
            );
            foreach ($routes as $route) {
                $last = $this->parseApiResponse($this->post($route, $payload, true));
                if ($this->isProfileStillActiveRes($last)) {
                    $sawStillActive = true;
                }
                if ($this->isProfileChangeAccepted($last) && $this->liveProfileMatches($userId, $profileId, $when)) {
                    return $last;
                }
                if ($this->isProfileChangeAccepted($last)
                    && ($when === 'expire' || $when === 'on_expire')
                    && $this->liveProfileChangeQueued($userId, $profileId)
                ) {
                    $last['_scheduled'] = 1;
                    return $last;
                }
            }
        }
        // بعض نسخ الساس ترفض التغيير والمشترك فعّال/متصل — قطع ثم أعد فوراً
        if (method_exists($this, 'disconnectUser')) {
            $this->disconnectUser($userId, $username);
            usleep(350000);
            $payload = array(
                'id' => $userId,
                'user_id' => $userId,
                'profile_id' => $profileId,
                'when' => 'immediate',
            );
            foreach ($routes as $route) {
                $last = $this->parseApiResponse($this->post($route, $payload, true));
                if ($this->isProfileStillActiveRes($last)) {
                    $sawStillActive = true;
                }
                if ($this->isProfileChangeAccepted($last) && $this->liveProfileMatches($userId, $profileId, 'immediate')) {
                    $last['_disconnected_first'] = 1;
                    return $last;
                }
            }
        }
        // لا تعتمد على updateUser status=200 — غالباً يتجاهل profile_id بدون خطأ
        $upd = $this->updateUser($userId, array('profile_id' => $profileId));
        if ($this->isProfileStillActiveRes($upd)) {
            $sawStillActive = true;
        }
        if ($this->liveProfileMatches($userId, $profileId, 'immediate')) {
            if (!is_array($upd)) {
                $upd = array();
            }
            $upd['success'] = true;
            $upd['_verified'] = 1;
            return $upd;
        }
        // لا تعتبر still_active نجاحاً — ولا تضيّعها برد 404 لمسار بديل
        if ($sawStillActive || $this->isProfileStillActiveRes($last) || $this->isProfileStillActiveRes($upd)) {
            return array(
                'status' => -1,
                'success' => false,
                'message' => 'rsp_user_still_active',
                '_profile_blocked' => 1,
            );
        }
        // إن مدة الاشتراك ما زالت شغّالة على الساس — نفس القيد حتى لو الرد مو واضح
        if ($this->liveSubscriptionStillActive($userId)) {
            return array(
                'status' => -1,
                'success' => false,
                'message' => 'rsp_user_still_active',
                '_profile_blocked' => 1,
            );
        }
        return array(
            'status' => -1,
            'success' => false,
            'message' => is_array($last) && !empty($last['message'])
                ? (string) $last['message']
                : 'change_profile_failed',
        );
    }

    private function liveSubscriptionStillActive($userId)
    {
        $userId = (int) $userId;
        if ($userId <= 0 || !method_exists($this, 'getUserById')) {
            return false;
        }
        $live = $this->getUserById($userId);
        if (!is_array($live)) {
            return false;
        }
        if (isset($live['data']) && is_array($live['data']) && !isset($live['status'])) {
            $live = $live['data'];
        }
        if (isset($live['status']) && is_array($live['status']) && array_key_exists('expiration', $live['status'])) {
            return !empty($live['status']['expiration']);
        }
        if (!empty($live['expiration'])) {
            $ts = strtotime((string) $live['expiration']);
            return ($ts && $ts > time());
        }
        return false;
    }

    private function liveProfileId($userId)
    {
        $userId = (int) $userId;
        if ($userId <= 0 || !method_exists($this, 'getUserById')) {
            return 0;
        }
        $live = $this->getUserById($userId);
        if (!is_array($live)) {
            return 0;
        }
        if (isset($live['data']) && is_array($live['data']) && !isset($live['profile_id'])) {
            $live = $live['data'];
        }
        if (isset($live['profile_id']) && is_numeric($live['profile_id'])) {
            return (int) $live['profile_id'];
        }
        return 0;
    }

    private function liveProfileMatches($userId, $profileId, $when = 'immediate')
    {
        $profileId = (int) $profileId;
        if ($profileId <= 0) {
            return false;
        }
        // التغيير المجدول عند الانتهاء ما يبدّل profile_id فوراً
        if ($when === 'expire' || $when === 'on_expire') {
            return false;
        }
        return $this->liveProfileId($userId) === $profileId;
    }

    private function liveProfileChangeQueued($userId, $profileId)
    {
        $userId = (int) $userId;
        $profileId = (int) $profileId;
        if ($userId <= 0 || $profileId <= 0 || !method_exists($this, 'getUserById')) {
            return false;
        }
        $live = $this->getUserById($userId);
        if (!is_array($live)) {
            return false;
        }
        if (isset($live['data']) && is_array($live['data']) && !isset($live['profileChange'])) {
            $live = $live['data'];
        }
        $pc = isset($live['profileChange']) ? $live['profileChange'] : null;
        if ($pc === false || $pc === null || $pc === '' || $pc === 0) {
            return false;
        }
        if (is_array($pc)) {
            foreach (array('profile_id', 'profileId', 'id', 'new_profile_id') as $k) {
                if (isset($pc[$k]) && is_numeric($pc[$k]) && (int) $pc[$k] === $profileId) {
                    return true;
                }
            }
            return !empty($pc);
        }
        return true;
    }

    private function isProfileStillActiveRes($res)
    {
        if (!is_array($res)) {
            return false;
        }
        $msg = isset($res['message']) ? strtolower((string) $res['message']) : '';
        return ($msg !== '' && (
            strpos($msg, 'still_active') !== false
            || strpos($msg, 'user_still_active') !== false
            || strpos($msg, 'rsp_user_still_active') !== false
        ));
    }

    private function isProfileChangeAccepted($res)
    {
        if (!is_array($res) || $this->isProfileStillActiveRes($res)) {
            return false;
        }
        if (isset($res['success']) && ($res['success'] === false || $res['success'] === 0 || $res['success'] === '0')) {
            return false;
        }
        $msg = isset($res['message']) ? strtolower((string) $res['message']) : '';
        // فقط ردود تثبت تغيير البروفايل — لا تأخذ status=200 الفارغ (updateUser يرجّعه بدون تغيير)
        if ($msg !== '' && (
            strpos($msg, 'rsp_profile_changed') !== false
            || strpos($msg, 'profile_changed') !== false
        )) {
            return true;
        }
        return false;
    }

    private function sasCardPinValue($row)
    {
        if (!is_array($row)) {
            return '';
        }
        foreach (array('pin', 'pincode', 'pin_code', 'card_number', 'serialnumber', 'serial_number', 'card_pin') as $k) {
            if (!empty($row[$k]) && !is_array($row[$k])) {
                $v = trim((string) $row[$k]);
                if ($v === '' || strpos($v, '-') !== false) {
                    continue;
                }
                if (preg_match('/^\d{6,16}$/', $v) || ($k === 'pin' && preg_match('/^[A-Za-z0-9]{6,20}$/', $v))) {
                    return $v;
                }
            }
        }
        return '';
    }

    private function sasCardLooksLikeSeries($row)
    {
        if (!is_array($row)) {
            return false;
        }
        if (isset($row['quantity']) || isset($row['qty']) || isset($row['unused_count']) || isset($row['count_unused'])) {
            return true;
        }
        $pin = $this->sasCardPinValue($row);
        if ($pin === '' && (!empty($row['name']) || !empty($row['title']))) {
            return true;
        }
        return false;
    }

    private function sasLooksLikeRecordRow($row)
    {
        if (!is_array($row) || isset($row[0]) || isset($row['current_page']) || isset($row['last_page'])
            || isset($row['recordsTotal']) || isset($row['per_page'])) {
            return false;
        }
        return isset($row['id']) || isset($row['pin']) || isset($row['username'])
            || isset($row['quantity']) || isset($row['series']);
    }

    private function sasCardRowsFromDecoded($full)
    {
        if (!is_array($full) || isset($full['__http_error']) || isset($full['__auth_error'])
            || isset($full['__curl_error'])) {
            return array();
        }
        foreach (array('pins', 'cards', 'unused', 'items') as $k) {
            if (isset($full[$k]) && is_array($full[$k]) && isset($full[$k][0])) {
                return $full[$k];
            }
        }
        $got = $this->normalizeUserList($full);
        if ($got) {
            return $got;
        }
        if ($this->sasCardPinValue($full) !== '' || $this->sasLooksLikeRecordRow($full)) {
            return array($full);
        }
        return array();
    }

    private function sasCardIsUsed($row)
    {
        if (!is_array($row)) {
            return true;
        }
        if (!empty($row['qty']) || !empty($row['quantity'])) {
            return false;
        }
        if (isset($row['used']) && is_array($row['used']) && $row['used']) {
            return true;
        }
        if (isset($row['used']) && !is_array($row['used']) && $row['used'] !== '' && $row['used'] !== null) {
            if ($row['used'] === 1 || $row['used'] === '1' || $row['used'] === true) {
                return true;
            }
            if (is_numeric($row['used']) && (int) $row['used'] > 0) {
                return true;
            }
            if (!is_numeric($row['used']) && $row['used'] !== '0' && $row['used'] !== false) {
                return true;
            }
        }
        if (isset($row['is_used']) && ($row['is_used'] === 1 || $row['is_used'] === '1' || $row['is_used'] === true)) {
            return true;
        }
        foreach (array('used_at', 'usedAt', 'used_date', 'date_used', 'activated_at', 'used_time') as $k) {
            if (empty($row[$k]) || is_array($row[$k])) {
                continue;
            }
            $usedAt = trim((string) $row[$k]);
            if ($usedAt !== '' && $usedAt !== '0' && $usedAt !== '0000-00-00' && $usedAt !== '0000-00-00 00:00:00') {
                return true;
            }
        }
        foreach (array('used_by', 'usedBy', 'used_username', 'used_user') as $k) {
            if (!empty($row[$k]) && !is_array($row[$k])) {
                return true;
            }
        }
        if (isset($row['user_details']) && is_array($row['user_details'])) {
            if (!empty($row['user_details']['username']) && !is_array($row['user_details']['username'])) {
                return true;
            }
            if (isset($row['user_details']['id']) && is_numeric($row['user_details']['id'])
                && (int) $row['user_details']['id'] > 0) {
                return true;
            }
        }
        if (isset($row['user']) && is_array($row['user']) && !empty($row['user']['username'])
            && !is_array($row['user']['username'])) {
            return true;
        }
        if (!empty($row['username']) && !is_array($row['username'])) {
            $u = trim((string) $row['username']);
            if ($u !== '' && strpos($u, '@') === false) {
                return true;
            }
        }
        return false;
    }

    private function sasCardFetchList($routes, $payload)
    {
        $rows = array();
        foreach ($routes as $route) {
            $full = $this->decodeApiBody($this->post($route, $payload, true), false);
            if (isset($full['__http_error']) || isset($full['__auth_error']) || isset($full['__curl_error'])) {
                continue;
            }
            $got = $this->sasCardRowsFromDecoded($full);
            if ($got) {
                return $got;
            }
        }
        return $rows;
    }

    private function sasCardListMeta($full)
    {
        $meta = is_array($full) ? $full : array();
        if (isset($full['meta']) && is_array($full['meta'])) {
            $meta = array_merge($meta, $full['meta']);
        }
        if (isset($full['data']) && is_array($full['data']) && !isset($full['data'][0])
            && (isset($full['data']['current_page']) || isset($full['data']['last_page']) || isset($full['data']['total']))) {
            $meta = array_merge($meta, $full['data']);
        }
        return $meta;
    }

    private function sasCardFetchPaged($routes, $payload, $maxPages = 20, $stopAfter = 0)
    {
        $all = array();
        if (!is_array($payload)) {
            $payload = array();
        }
        if (!isset($payload['count'])) {
            $payload['count'] = 100;
        }
        $maxPages = max(1, (int) $maxPages);
        foreach ($routes as $route) {
            $payload['page'] = 1;
            $full = $this->decodeApiBody($this->post($route, $payload, true), false);
            if (isset($full['__http_error']) || isset($full['__auth_error']) || isset($full['__curl_error'])) {
                continue;
            }
            $got = $this->sasCardRowsFromDecoded($full);
            if (!$got) {
                continue;
            }
            $all = $got;
            $stopAfter = (int) $stopAfter;
            if ($stopAfter > 0 && count($all) >= $stopAfter) {
                return array_slice($all, 0, $stopAfter);
            }
            $meta = $this->sasCardListMeta($full);
            $total = 0;
            foreach (array('total', 'recordsTotal', 'recordsFiltered') as $k) {
                if (isset($meta[$k]) && is_numeric($meta[$k])) {
                    $total = (int) $meta[$k];
                    break;
                }
            }
            $lastPage = isset($meta['last_page']) ? (int) $meta['last_page'] : 0;
            $perPage = isset($meta['per_page']) ? (int) $meta['per_page'] : 0;
            if ($perPage <= 0) {
                $perPage = count($got) > 0 ? count($got) : (int) $payload['count'];
            }
            if ($lastPage < 1 && $total > 0 && $perPage > 0) {
                $lastPage = (int) ceil($total / $perPage);
            }
            $page = 2;
            while ($page <= $maxPages) {
                if ($lastPage > 0 && $page > $lastPage) {
                    break;
                }
                if ($total > 0 && count($all) >= $total) {
                    break;
                }
                if ($lastPage < 2 && $total <= count($all) && count($got) < $perPage) {
                    break;
                }
                $payload['page'] = $page;
                $full2 = $this->decodeApiBody($this->post($route, $payload, true), false);
                $got2 = $this->sasCardRowsFromDecoded($full2);
                if (!$got2) {
                    break;
                }
                $all = array_merge($all, $got2);
                if ($stopAfter > 0 && count($all) >= $stopAfter) {
                    return array_slice($all, 0, $stopAfter);
                }
                if (count($got2) < $perPage) {
                    break;
                }
                $page++;
            }
            if ($all) {
                return $all;
            }
        }
        return $all;
    }

    private function sasCardPinsFromSeries($seriesId, $profileId = 0, $seriesCode = '', $unusedOnly = true)
    {
        $seriesId = (int) $seriesId;
        $seriesCode = trim((string) $seriesCode);
        if ($seriesId <= 0 && $seriesCode === '') {
            return array();
        }
        $page = array(
            'page' => 1,
            'count' => $unusedOnly ? 100 : 120,
            'sortBy' => 'id',
            'direction' => 'desc',
            'search' => '',
        );
        $pageUnused = $page;
        $pageUnused['used'] = 0;
        $pageUsed = $page;
        $pageUsed['used'] = 1;
        $routes = array();
        if ($seriesCode !== '' && $this->sasLooksLikeSeriesCode($seriesCode)) {
            $routes[] = 'index/card/' . $seriesCode;
        }
        if ($seriesId > 0) {
            $routes[] = 'index/card/' . $seriesId;
        }
        $payloads = $unusedOnly ? array($pageUnused) : array($page, $pageUnused, $pageUsed);
        foreach ($payloads as $payload) {
            if ($routes) {
                $paged = $this->sasCardFetchPaged($routes, $payload, $unusedOnly ? 8 : 3);
                if ($this->sasCardListHasPin($paged)) {
                    // عند unusedOnly: لا نرجع قائمة عامة قد تخلط المستخدم مع الشاغر
                    if ($unusedOnly) {
                        $clean = array();
                        foreach ($paged as $pr) {
                            if (is_array($pr) && !$this->sasCardLooksLikeSeries($pr)
                                && $this->sasCardPinValue($pr) !== '' && !$this->sasCardIsUsed($pr)) {
                                $clean[] = $pr;
                            }
                        }
                        return $clean;
                    }
                    return $paged;
                }
            }
        }
        if ($unusedOnly) {
            return array();
        }
        $tries = array();
        if ($seriesCode !== '' && $this->sasLooksLikeSeriesCode($seriesCode)) {
            $tries[] = array('index/card/' . $seriesCode, $page);
        }
        if ($seriesId > 0) {
            $tries[] = array('index/card/' . $seriesId, $page);
            $tries[] = array('list/card/' . $seriesId, $page);
        }
        foreach ($tries as $t) {
            $full = $this->decodeApiBody($this->post($t[0], $t[1], true), false);
            $got = $this->sasCardRowsFromDecoded($full);
            if ($this->sasCardListHasPin($got)) {
                return $got;
            }
        }
        return array();
    }

    private function sasCardListHasPin($rows)
    {
        if (!is_array($rows) || !$rows) {
            return false;
        }
        foreach ($rows as $row) {
            if (is_array($row) && $this->sasCardPinValue($row) !== '') {
                return true;
            }
        }
        return false;
    }

    private function sasCardSeriesProfileId($row)
    {
        if (!is_array($row)) {
            return 0;
        }
        if (isset($row['profile_id']) && is_numeric($row['profile_id'])) {
            return (int) $row['profile_id'];
        }
        if (isset($row['profile_details']['id']) && is_numeric($row['profile_details']['id'])) {
            return (int) $row['profile_details']['id'];
        }
        if (isset($row['profile']) && is_numeric($row['profile']) && !is_array($row['profile'])) {
            return (int) $row['profile'];
        }
        if (isset($row['profile']['id']) && is_numeric($row['profile']['id'])) {
            return (int) $row['profile']['id'];
        }
        return 0;
    }

    private function sasCardSeriesName($row)
    {
        return $this->sasRowProfileName($row);
    }

    private function sasRowProfileName($row)
    {
        if (!is_array($row)) {
            return '';
        }
        foreach (array('profile_name', 'profileName', 'tariff_name', 'package_name') as $k) {
            if (!empty($row[$k]) && !is_array($row[$k])) {
                $v = trim((string) $row[$k]);
                if ($v !== '') {
                    return $v;
                }
            }
        }
        if (isset($row['profile_details']) && is_array($row['profile_details'])) {
            if (!empty($row['profile_details']['name']) && !is_array($row['profile_details']['name'])) {
                return trim((string) $row['profile_details']['name']);
            }
        }
        if (isset($row['profile'])) {
            if (is_array($row['profile']) && !empty($row['profile']['name']) && !is_array($row['profile']['name'])) {
                return trim((string) $row['profile']['name']);
            }
            if (!is_array($row['profile'])) {
                $v = trim((string) $row['profile']);
                if ($v !== '' && !is_numeric($v)) {
                    return $v;
                }
            }
        }
        return '';
    }

    private function sasLooksLikeSeriesCode($v)
    {
        $v = trim((string) $v);
        if ($v === '' || strpos($v, ' ') !== false) {
            return false;
        }
        if (preg_match('/^\d{4}-\d+$/', $v) || preg_match('/^\d+$/', $v)) {
            return true;
        }
        if (preg_match('/^[A-Za-z0-9._-]+-\d+$/', $v) && strlen($v) <= 40) {
            return true;
        }
        return false;
    }

    private function sasCardSeriesCode($row)
    {
        if (!is_array($row)) {
            return '';
        }
        foreach (array('series', 'series_name', 'series_code', 'seriesCode') as $k) {
            if (!empty($row[$k]) && !is_array($row[$k])) {
                $v = trim((string) $row[$k]);
                if ($this->sasLooksLikeSeriesCode($v)) {
                    return $v;
                }
            }
        }
        return '';
    }

    private function sasCardSeriesUnusedCount($row)
    {
        if (!is_array($row)) {
            return -1;
        }
        $total = null;
        $used = null;
        if (isset($row['qty']) && is_numeric($row['qty'])) {
            $total = (int) $row['qty'];
        } elseif (isset($row['quantity']) && is_numeric($row['quantity'])) {
            $total = (int) $row['quantity'];
        }
        if (array_key_exists('used', $row)) {
            if ($row['used'] === '' || $row['used'] === null || $row['used'] === false) {
                $used = 0;
            } elseif (is_numeric($row['used'])) {
                $used = (int) $row['used'];
            } elseif (is_array($row['used']) && !$row['used']) {
                $used = 0;
            }
        } elseif (isset($row['used_count']) && is_numeric($row['used_count'])) {
            $used = (int) $row['used_count'];
        }
        if ($total !== null && $used !== null) {
            return max(0, $total - $used);
        }
        return -1;
    }

    private function sasSeriesMatchesProfile($row, $profileId, $profileName)
    {
        $profileId = (int) $profileId;
        $profileName = trim((string) $profileName);
        if ($profileId <= 0 && $profileName === '') {
            return true;
        }
        $sPid = $this->sasCardSeriesProfileId($row);
        if ($profileId > 0 && $sPid > 0 && $sPid === $profileId) {
            return true;
        }
        if ($profileName === '') {
            return $profileId > 0 ? false : true;
        }
        $pn = $this->sasRowProfileName($row);
        if ($pn === '') {
            return false;
        }
        $norm = function ($s) {
            $s = strtolower(trim((string) $s));
            $s = preg_replace('/[\s_\-]+/', '', $s);
            $s = preg_replace('/msl$/', '', $s);
            return $s;
        };
        return $norm($pn) === $norm($profileName);
    }

    public function listUnusedCards($profileId = 0, $profileName = '')
    {
        if (!$this->token && !$this->login()) {
            return array();
        }
        $profileId = (int) $profileId;
        $profileName = trim((string) $profileName);
        $hasFilter = ($profileId > 0 || $profileName !== '');
        $routes = array('index/series');
        $payload = array(
            'page' => 1,
            'count' => 200,
            'sortBy' => 'series_date',
            'direction' => 'desc',
            'search' => '',
        );
        $series = $this->sasCardFetchPaged($routes, $payload, 8);

        $unused = array();
        foreach ($series as $srow) {
            if (!is_array($srow)) {
                continue;
            }
            if (!empty($srow['suspended']) && (string) $srow['suspended'] === '1') {
                continue;
            }
            $unusedHint = $this->sasCardSeriesUnusedCount($srow);
            if ($unusedHint === 0) {
                continue;
            }
            // بدون عدّاد واضح نجلب pins فعلياً بدون تضخيم وهمي
            if ($unusedHint < 0) {
                $unusedHint = 0;
            }
            $srow['_unused_hint'] = $unusedHint;
            $unused[] = $srow;
        }
        $prefer = array();
        $rest = array();
        foreach ($unused as $srow) {
            if ($this->sasSeriesMatchesProfile($srow, $profileId, $profileName)) {
                $prefer[] = $srow;
            } else {
                $rest[] = $srow;
            }
        }
        $ordered = $hasFilter ? ($prefer ? $prefer : array()) : array_merge($prefer, $rest);
        usort($ordered, function ($a, $b) {
            $ua = isset($a['_unused_hint']) ? (int) $a['_unused_hint'] : 0;
            $ub = isset($b['_unused_hint']) ? (int) $b['_unused_hint'] : 0;
            if ($ua !== $ub) {
                return ($ua > $ub) ? -1 : 1;
            }
            return 0;
        });

        $rows = array();
        $seriesTried = 0;
        foreach ($ordered as $srow) {
            $sPid = $this->sasCardSeriesProfileId($srow);
            $sName = $this->sasRowProfileName($srow);
            if ($sName === '' && $profileName !== '') {
                $sName = $profileName;
            }
            $sid = (isset($srow['id']) && is_numeric($srow['id'])) ? (int) $srow['id'] : 0;
            $scode = $this->sasCardSeriesCode($srow);
            $nested = array();
            // نجلب كل الـ pins ونصفّي الشاغر محلياً — فلتر used=0 من الساس يخلط المستخدمة
            if (($sid > 0 || $scode !== '') && $seriesTried < 40) {
                $seriesTried++;
                $nested = $this->sasCardPinsFromSeries($sid, $sPid > 0 ? $sPid : $profileId, $scode, false);
            }
            foreach ($nested as $pinRow) {
                if (!is_array($pinRow) || $this->sasCardLooksLikeSeries($pinRow)) {
                    continue;
                }
                $pin = $this->sasCardPinValue($pinRow);
                if ($pin === '' || strlen($pin) < 6 || $this->sasCardIsUsed($pinRow)) {
                    continue;
                }
                if (empty($pinRow['profile_name']) && $sName !== '') {
                    $pinRow['profile_name'] = $sName;
                }
                if ((empty($pinRow['profile_id']) || !is_numeric($pinRow['profile_id'])) && $sPid > 0) {
                    $pinRow['profile_id'] = $sPid;
                }
                $pinRow['_from_matched_series'] = 1;
                $rows[] = $pinRow;
            }
        }

        $out = array();
        $seen = array();
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (!empty($row['qty']) || !empty($row['quantity']) || $this->sasCardLooksLikeSeries($row)) {
                continue;
            }
            $pin = $this->sasCardPinValue($row);
            if ($pin === '' || strlen($pin) < 6 || $this->sasCardIsUsed($row)) {
                continue;
            }
            $fromMatched = !empty($row['_from_matched_series']);
            if ($hasFilter && !$fromMatched && !$this->sasSeriesMatchesProfile($row, $profileId, $profileName)) {
                continue;
            }
            $key = strtolower($pin);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = 1;
            $out[] = $row;
        }
        usort($out, function ($a, $b) {
            $ia = isset($a['id']) ? (int) $a['id'] : 0;
            $ib = isset($b['id']) ? (int) $b['id'] : 0;
            if ($ia === $ib) {
                return 0;
            }
            return ($ia > $ib) ? -1 : 1;
        });
        return $out;
    }

    /**
     * عدّاد ويدجت الداشبورد: كروت شاغرة فقط، مجمّعة بالفئة.
     * يعتمد pins حقيقية (مو qty الوصفي) ويمر على أكبر السلاسل أولاً.
     */
    public function listDashUnusedCardGroups($maxSeries = 40)
    {
        if (!$this->token && !$this->login()) {
            return array();
        }
        $maxSeries = max(8, min(60, (int) $maxSeries));
        $payload = array(
            'page' => 1,
            'count' => 200,
            'sortBy' => 'series_date',
            'direction' => 'desc',
            'search' => '',
        );
        $series = $this->sasCardFetchPaged(array('index/series', 'index/card', 'index/cards', 'index/cardSeries'), $payload, 12);
        $me = $this->loggedManagerId();
        $candidates = array();
        foreach ($series as $srow) {
            if (!is_array($srow)) {
                continue;
            }
            if (!empty($srow['suspended']) && (string) $srow['suspended'] === '1') {
                continue;
            }
            $owner = $this->sasSeriesOwnerId($srow);
            if ($me <= 0 || $owner !== $me) {
                continue;
            }
            $hint = $this->sasCardSeriesUnusedCount($srow);
            if ($hint === 0) {
                continue;
            }
            $srow['_unused_hint'] = ($hint > 0) ? $hint : 0;
            $candidates[] = $srow;
        }
        usort($candidates, function ($a, $b) {
            $ua = isset($a['_unused_hint']) ? (int) $a['_unused_hint'] : 0;
            $ub = isset($b['_unused_hint']) ? (int) $b['_unused_hint'] : 0;
            if ($ua !== $ub) {
                return ($ua > $ub) ? -1 : 1;
            }
            return 0;
        });

        $groups = array();
        $seenPin = array();
        $tried = 0;
        foreach ($candidates as $srow) {
            if ($tried >= $maxSeries) {
                break;
            }
            $sid = (isset($srow['id']) && is_numeric($srow['id'])) ? (int) $srow['id'] : 0;
            $scode = $this->sasCardSeriesCode($srow);
            if ($sid <= 0 && $scode === '') {
                continue;
            }
            $tried++;
            $sPid = $this->sasCardSeriesProfileId($srow);
            $sName = $this->sasRowProfileName($srow);
            if ($sName === '') {
                $sName = $sPid > 0 ? ('#' . $sPid) : ($scode !== '' ? $scode : 'كروت');
            }
            // نفس منطق صفحة الكروت: نجلب كل الـ pins ونصفّي الشاغر محلياً
            // (فلتر used=0 من الساس أحياناً يرجع مستخدمة → رقم وهمي مثل 7 بدل 2)
            $pins = $this->sasCardPinsFromSeries($sid, $sPid, $scode, false);
            $n = 0;
            foreach ($pins as $pinRow) {
                if (!is_array($pinRow) || $this->sasCardLooksLikeSeries($pinRow)) {
                    continue;
                }
                $pin = $this->sasCardPinValue($pinRow);
                if ($pin === '' || strlen($pin) < 6) {
                    continue;
                }
                if ($this->sasCardIsUsed($pinRow)) {
                    continue;
                }
                $pkey = strtolower($pin);
                if (isset($seenPin[$pkey])) {
                    continue;
                }
                $seenPin[$pkey] = 1;
                $n++;
            }
            if ($n <= 0) {
                continue;
            }
            $key = strtolower($sName);
            if (!isset($groups[$key])) {
                $groups[$key] = array(
                    'profile_id' => $sPid,
                    'name' => $sName,
                    'count' => 0,
                );
            }
            $groups[$key]['count'] += $n;
            if ($groups[$key]['profile_id'] <= 0 && $sPid > 0) {
                $groups[$key]['profile_id'] = $sPid;
            }
        }

        $out = array_values($groups);
        usort($out, function ($a, $b) {
            if ($a['count'] === $b['count']) {
                return strcasecmp($a['name'], $b['name']);
            }
            return ($a['count'] > $b['count']) ? -1 : 1;
        });
        return $out;
    }

    public function listCardSeriesSummary()
    {
        if (!$this->token && !$this->login()) {
            return array();
        }
        $payload = array(
            'page' => 1,
            'count' => 100,
            'sortBy' => 'series_date',
            'direction' => 'desc',
            'search' => '',
        );
        $series = $this->sasCardFetchPaged(array('index/series', 'index/card', 'index/cards', 'index/cardSeries'), $payload, 20);
        $grouped = array();
        foreach ($series as $srow) {
            if (!is_array($srow)) {
                continue;
            }
            $name = $this->sasRowProfileName($srow);
            if ($name === '' && !empty($srow['profile']['name']) && !is_array($srow['profile']['name'])) {
                $name = trim((string) $srow['profile']['name']);
            }
            if ($name === '') {
                $pid = $this->sasCardSeriesProfileId($srow);
                $name = $pid > 0 ? ('#' . $pid) : '';
            }
            if ($name === '') {
                $name = $this->sasCardSeriesCode($srow);
            }
            if ($name === '') {
                $name = 'كروت';
            }
            if (!empty($srow['suspended']) && (string) $srow['suspended'] === '1') {
                continue;
            }
            $count = $this->sasCardSeriesUnusedCount($srow);
            if ($count <= 0) {
                continue;
            }
            $key = strtolower($name);
            if (!isset($grouped[$key])) {
                $grouped[$key] = array(
                    'name' => $name,
                    'count' => 0,
                    'profile_id' => $this->sasCardSeriesProfileId($srow),
                );
            }
            $grouped[$key]['count'] += $count;
        }
        $out = array_values($grouped);
        usort($out, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });
        return $out;
    }

    /**
     * جرد الكروت حسب الفئة: كل كارت مع حالة مستخدم/شاغر.
     */
    public function listCardsInventory($maxSeries = 14, $month = '')
    {
        if (!$this->token && !$this->login()) {
            return array();
        }
        $maxSeries = max(1, min(30, (int) $maxSeries));
        $month = trim((string) $month);
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = date('Y-m');
        }
        // كل سلاسل المالك ضمن الصفحات، مو أول $maxSeries فقط
        $groups = array();

        $payload = array(
            'page' => 1,
            'count' => 100,
            'sortBy' => 'series_date',
            'direction' => 'desc',
            'search' => '',
        );
        $pages = max(1, (int) ceil($maxSeries / 5));
        if ($pages > 6) {
            $pages = 6;
        }
        $series = $this->sasCardFetchPaged(array('index/series', 'index/card', 'index/cards', 'index/cardSeries'), $payload, $pages);
        $me = $this->loggedManagerId();
        foreach ($series as $srow) {
            if (!is_array($srow)) {
                continue;
            }
            if (!empty($srow['suspended']) && (string) $srow['suspended'] === '1') {
                continue;
            }
            $owner = $this->sasSeriesOwnerId($srow);
            if ($me <= 0 || $owner !== $me) {
                continue;
            }
            $name = $this->sasRowProfileName($srow);
            if ($name === '' && !empty($srow['profile']['name']) && !is_array($srow['profile']['name'])) {
                $name = trim((string) $srow['profile']['name']);
            }
            if ($name === '') {
                $pidTmp = $this->sasCardSeriesProfileId($srow);
                $name = $pidTmp > 0 ? ('#' . $pidTmp) : $this->sasCardSeriesCode($srow);
            }
            if ($name === '') {
                $name = 'كروت';
            }
            $hint = $this->sasCardSeriesUnusedCount($srow);
            if ($hint < 0) {
                $hint = 0;
            }
            $sPid = $this->sasCardSeriesProfileId($srow);
            $usedN = (isset($srow['used']) && is_numeric($srow['used'])) ? (int) $srow['used'] : 0;
            $seriesDate = '';
            if (!empty($srow['series_date']) && !is_array($srow['series_date'])) {
                $seriesDate = (string) $srow['series_date'];
            }
            if ($seriesDate === '' || strpos($seriesDate, $month) !== 0) {
                $usedN = 0;
            }
            $key = strtolower($name);
            if (!isset($groups[$key])) {
                $groups[$key] = array(
                    'name' => $name,
                    'profile_id' => $sPid,
                    'total' => 0,
                    'used' => 0,
                    'unused' => 0,
                    'cards' => array(),
                );
            }
            if (!isset($groups[$key]['_nu'])) {
                $groups[$key]['_nu'] = 0;
                $groups[$key]['_u'] = 0;
            }
            $groups[$key]['_nu'] += $hint;
            $groups[$key]['_u'] += $usedN;
            if ($sPid > 0 && empty($groups[$key]['profile_id'])) {
                $groups[$key]['profile_id'] = $sPid;
            }
        }
        foreach ($groups as &$g) {
            if (isset($g['_nu'])) {
                $g['unused'] = (int) $g['_nu'];
                $g['used'] = (int) $g['_u'];
                $g['total'] = $g['unused'] + $g['used'];
                $g['counts_only'] = 1;
                unset($g['_nu'], $g['_u']);
                continue;
            }
            $u = 0;
            $nu = 0;
            foreach ($g['cards'] as $c) {
                if (!empty($c['used'])) {
                    $u++;
                } else {
                    $nu++;
                }
            }
            $g['used'] = $u;
            $g['unused'] = $nu;
            $g['total'] = $u + $nu;
            usort($g['cards'], function ($a, $b) {
                if ((int) $a['used'] !== (int) $b['used']) {
                    return ((int) $a['used'] < (int) $b['used']) ? -1 : 1;
                }
                return strcmp($a['pin'], $b['pin']);
            });
        }
        unset($g);
        $out = array();
        foreach ($groups as $g) {
            if (!is_array($g)) {
                continue;
            }
            $tot = isset($g['total']) ? (int) $g['total'] : 0;
            $nu = isset($g['unused']) ? (int) $g['unused'] : 0;
            if ($tot <= 0 && $nu <= 0) {
                continue;
            }
            $out[] = $g;
        }
        usort($out, function ($a, $b) {
            if ($a['total'] !== $b['total']) {
                return ($a['total'] > $b['total']) ? -1 : 1;
            }
            return strcasecmp($a['name'], $b['name']);
        });
        return $out;
    }

    /**
     * أرقام الكروت الشاغرة لمالك الجلسة، بعدد لا يتجاوز عدّاد السلسلة.
     */
    public function listOwnedFreePins($maxPins = 20)
    {
        return $this->listOwnedFreePinsForOwner($this->loggedManagerId(), $maxPins);
    }

    /** كروت شاغرة لمالك ساس محدد (وكيل بعد التحويل) — مو بس حساب الدخول. */
    public function listOwnedFreePinsForOwner($ownerId, $maxPins = 20)
    {
        if (!$this->token && !$this->login()) {
            return array();
        }
        $ownerId = (int) $ownerId;
        if ($ownerId <= 0) {
            return array();
        }
        $maxPins = max(1, min(80, (int) $maxPins));
        $payload = array(
            'page' => 1,
            'count' => 100,
            'sortBy' => 'series_date',
            'direction' => 'desc',
            'search' => '',
        );
        $series = $this->sasCardFetchPaged(array('index/series'), $payload, 1);
        $jobs = array();
        foreach ($series as $srow) {
            if (!is_array($srow)) {
                continue;
            }
            if (!empty($srow['suspended']) && (string) $srow['suspended'] === '1') {
                continue;
            }
            $owner = $this->sasSeriesOwnerId($srow);
            if ($owner !== $ownerId) {
                continue;
            }
            $hint = $this->sasCardSeriesUnusedCount($srow);
            if ($hint <= 0) {
                continue;
            }
            $jobs[] = array(
                'id' => (isset($srow['id']) && is_numeric($srow['id'])) ? (int) $srow['id'] : 0,
                'code' => $this->sasCardSeriesCode($srow),
                'pid' => $this->sasCardSeriesProfileId($srow),
                'name' => $this->sasRowProfileName($srow),
                'hint' => $hint,
            );
        }
        usort($jobs, function ($a, $b) {
            if ($a['hint'] === $b['hint']) {
                return 0;
            }
            return ($a['hint'] > $b['hint']) ? -1 : 1;
        });
        $out = array();
        $seen = array();
        $tried = 0;
        foreach ($jobs as $job) {
            if (count($out) >= $maxPins || $tried >= 12) {
                break;
            }
            $tried++;
            $nested = $this->sasCardPinsFromSeries($job['id'], $job['pid'], $job['code'], false);
            $kept = 0;
            foreach ($nested as $pinRow) {
                if (!is_array($pinRow) || $this->sasCardLooksLikeSeries($pinRow) || $this->sasCardIsUsed($pinRow)) {
                    continue;
                }
                $pin = $this->sasCardPinValue($pinRow);
                if ($pin === '' || strlen($pin) < 6 || isset($seen[strtolower($pin)])) {
                    continue;
                }
                $seen[strtolower($pin)] = 1;
                if ($job['name'] !== '' && empty($pinRow['profile_name'])) {
                    $pinRow['profile_name'] = $job['name'];
                }
                if ($job['pid'] > 0 && (empty($pinRow['profile_id']) || !is_numeric($pinRow['profile_id']))) {
                    $pinRow['profile_id'] = $job['pid'];
                }
                $out[] = $pinRow;
                $kept++;
                if ($kept >= $job['hint'] || count($out) >= $maxPins) {
                    break;
                }
            }
        }
        return $out;
    }

    private function sasCardUsedBy($row)
    {
        if (!is_array($row)) {
            return '';
        }
        foreach (array('used_by', 'usedBy', 'used_username', 'used_user', 'username', 'user_name') as $k) {
            if (!empty($row[$k]) && !is_array($row[$k])) {
                $v = trim((string) $row[$k]);
                if ($v !== '' && strpos($v, '@') === false) {
                    return $v;
                }
            }
        }
        if (isset($row['user_details']) && is_array($row['user_details'])
            && !empty($row['user_details']['username']) && !is_array($row['user_details']['username'])) {
            return trim((string) $row['user_details']['username']);
        }
        if (isset($row['user']) && is_array($row['user'])
            && !empty($row['user']['username']) && !is_array($row['user']['username'])) {
            return trim((string) $row['user']['username']);
        }
        return '';
    }

    private function sasCardUsedAt($row)
    {
        if (!is_array($row)) {
            return '';
        }
        foreach (array('used_at', 'usedAt', 'used_date', 'date_used', 'activated_at', 'used_time', 'use_date') as $k) {
            if (empty($row[$k]) || is_array($row[$k])) {
                continue;
            }
            $v = trim((string) $row[$k]);
            if ($v === '' || $v === '0' || $v === '0000-00-00' || $v === '0000-00-00 00:00:00') {
                continue;
            }
            $ts = strtotime($v);
            if ($ts > 0) {
                return date('Y-m-d H:i', $ts);
            }
            return $v;
        }
        return '';
    }

    public function loggedManagerId()
    {
        if (!$this->token && !$this->login()) {
            return 0;
        }
        $id = $this->sasLoginManagerId(is_array($this->loginUser) ? $this->loginUser : array());
        if ($id > 0) {
            return $id;
        }
        $id = $this->sasManagerIdByUsername($this->username);
        if ($id > 0) {
            return $id;
        }
        $jwt = $this->getJwtPayload();
        if (is_array($jwt) && isset($jwt['sub']) && is_numeric($jwt['sub']) && (int) $jwt['sub'] > 0) {
            return (int) $jwt['sub'];
        }
        return 0;
    }

    private function sasManagerIdByUsername($username)
    {
        $username = strtolower(trim((string) $username));
        if ($username === '') {
            return 0;
        }
        $payload = array(
            'page' => 1,
            'count' => 20,
            'sortBy' => 'username',
            'direction' => 'asc',
            'search' => $username,
        );
        $full = $this->decodeApiBody($this->post('index/manager', $payload, true), false);
        $data = (is_array($full) && isset($full['data']) && is_array($full['data'])) ? $full['data'] : array();
        foreach ($data as $row) {
            if (!is_array($row) || empty($row['username']) || !isset($row['id']) || !is_numeric($row['id'])) {
                continue;
            }
            if (strtolower(trim((string) $row['username'])) === $username && (int) $row['id'] > 0) {
                return (int) $row['id'];
            }
        }
        return 0;
    }

    /**
     * رقم مدير الساس من اسم الدخول أو الاسم الظاهر. تطابق واحد فقط، بدون تخمين.
     */
    public function findManagerIdByNames($names)
    {
        if (!$this->token && !$this->login()) {
            return 0;
        }
        $exact = array();
        $norm = array();
        if (!is_array($names)) {
            $names = array($names);
        }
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
        foreach (array_keys($exact) as $key) {
            $payload = array(
                'page' => 1,
                'count' => 30,
                'sortBy' => 'username',
                'direction' => 'asc',
                'search' => $key,
            );
            $full = $this->decodeApiBody($this->post('index/manager', $payload, true), false);
            $data = (is_array($full) && isset($full['data']) && is_array($full['data'])) ? $full['data'] : array();
            if (isset($data['data']) && is_array($data['data'])) {
                $data = $data['data'];
            }
            foreach ($data as $row) {
                if (!is_array($row) || empty($row['username']) || !isset($row['id']) || !is_numeric($row['id'])) {
                    continue;
                }
                $id = (int) $row['id'];
                if ($id <= 0) {
                    continue;
                }
                $uname = strtolower(trim((string) $row['username']));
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
        }
        if ($tie || $bestId <= 0) {
            return 0;
        }
        return $bestId;
    }

    private function sasLoginManagerId($row)
    {
        if (!is_array($row)) {
            return 0;
        }
        if (isset($row['manager_id']) && is_numeric($row['manager_id']) && (int) $row['manager_id'] > 0) {
            return (int) $row['manager_id'];
        }
        if (isset($row['id']) && is_numeric($row['id']) && (int) $row['id'] > 0) {
            return (int) $row['id'];
        }
        if (isset($row['user']) && is_array($row['user'])) {
            return $this->sasLoginManagerId($row['user']);
        }
        return 0;
    }

    private function sasSeriesOwnerId($row)
    {
        if (!is_array($row)) {
            return 0;
        }
        foreach (array('owner', 'owner_id', 'manager_id') as $k) {
            if (isset($row[$k]) && is_numeric($row[$k]) && (int) $row[$k] > 0) {
                return (int) $row[$k];
            }
        }
        if (isset($row['owner_details']) && is_array($row['owner_details'])
            && isset($row['owner_details']['id']) && is_numeric($row['owner_details']['id'])) {
            return (int) $row['owner_details']['id'];
        }
        return 0;
    }

    private function sasNameKey($name)
    {
        $s = strtolower(trim((string) $name));
        $s = str_replace(array('_', '–', '—', ' '), '-', $s);
        $s = preg_replace('/-+/', '-', $s);
        return trim((string) $s, '-');
    }

    /**
     * سلاسل الكروت كما يراها دخول الساس: المالك، الفئة، الشاغر (qty - used).
     * null إذا الدخول فشل.
     */
    public function listSeriesStock($maxPages = 20)
    {
        if (!$this->token && !$this->login()) {
            return null;
        }
        $payload = array(
            'page' => 1,
            'count' => 100,
            'sortBy' => 'series_date',
            'direction' => 'desc',
            'search' => '',
        );
        $maxPages = max(1, (int) $maxPages);
        $series = $this->sasCardFetchPaged(array('index/series'), $payload, $maxPages);
        $me = $this->loggedManagerId();
        $out = array();
        $seenSeries = array();
        foreach ($series as $srow) {
            if (!is_array($srow)) {
                continue;
            }
            if (!empty($srow['suspended']) && (string) $srow['suspended'] === '1') {
                continue;
            }
            $unused = $this->sasCardSeriesUnusedCount($srow);
            if ($unused < 0) {
                $unused = 0;
            }
            $seriesKey = '';
            if (!empty($srow['series']) && !is_array($srow['series'])) {
                $seriesKey = trim((string) $srow['series']);
            }
            if ($seriesKey === '') {
                $seriesKey = $this->sasCardSeriesCode($srow);
            }
            if ($seriesKey === '') {
                continue;
            }
            if (!empty($seenSeries[$seriesKey])) {
                continue;
            }
            $seenSeries[$seriesKey] = true;
            $owner = $this->sasSeriesOwnerId($srow);
            $name = $this->sasRowProfileName($srow);
            if ($name === '' && !empty($srow['profile']['name']) && !is_array($srow['profile']['name'])) {
                $name = trim((string) $srow['profile']['name']);
            }
            $used = 0;
            if (isset($srow['used']) && is_numeric($srow['used'])) {
                $used = (int) $srow['used'];
            }
            $out[] = array(
                'series' => $seriesKey,
                'owner' => (int) $owner,
                'name' => $name,
                'profile_id' => $this->sasCardSeriesProfileId($srow),
                'unused' => (int) $unused,
                'used' => $used,
            );
        }
        return $out;
    }

    /**
     * سلاسل الوكيل ما تظهر بقائمة الأوفيس. آخر نقل بالساس يحدد مالكها.
     */
    public function listPinlessOwnerSeries($ownerId)
    {
        $ownerId = (int) $ownerId;
        if ($ownerId <= 0) {
            return array();
        }
        if (!$this->token && !$this->login()) {
            return array();
        }
        $payload = array(
            'page' => 1,
            'count' => 40,
            'sortBy' => 'id',
            'direction' => 'desc',
            'search' => '',
            'new_owner_id' => $ownerId,
        );
        $full = $this->decodeApiBody($this->post('index/cardsTransferLog', $payload, true), false);
        $rows = (is_array($full) && isset($full['data']) && is_array($full['data'])) ? $full['data'] : array();
        $out = array();
        $seen = array();
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $series = isset($row['series']) ? trim((string) $row['series']) : '';
            if ($series === '' || isset($seen[$series])) {
                continue;
            }
            $seen[$series] = true;
            if ($this->sasLatestSeriesOwner($series) !== $ownerId) {
                continue;
            }
            $info = $this->sasSeriesRangeInfo($series);
            $len = isset($info['length']) ? (int) $info['length'] : 0;
            $start = isset($info['start']) ? (int) $info['start'] : 0;
            $end = isset($info['end']) ? (int) $info['end'] : 0;
            if ($len < 1 || $start <= 0) {
                continue;
            }
            $name = '';
            if (isset($row['profile_details']) && is_array($row['profile_details']) && !empty($row['profile_details']['name'])) {
                $name = trim((string) $row['profile_details']['name']);
            }
            $pid = (isset($row['profile_id']) && is_numeric($row['profile_id'])) ? (int) $row['profile_id'] : 0;
            $out[] = array(
                'series' => $series,
                'owner' => $ownerId,
                'name' => $name,
                'profile_id' => $pid,
                'unused' => $len,
                'used' => 0,
                'pinless' => 1,
                'range_start' => $start,
                'range_end' => $end > 0 ? $end : $start,
            );
            if (count($out) >= 20) {
                break;
            }
        }
        return $out;
    }

    private function sasLatestSeriesOwner($series)
    {
        $series = trim((string) $series);
        if ($series === '') {
            return 0;
        }
        $page = 1;
        while ($page <= 4) {
            $payload = array(
                'page' => $page,
                'count' => 50,
                'sortBy' => 'id',
                'direction' => 'desc',
                'search' => $series,
            );
            $full = $this->decodeApiBody($this->post('index/cardsTransferLog', $payload, true), false);
            $rows = (is_array($full) && isset($full['data']) && is_array($full['data'])) ? $full['data'] : array();
            if (!$rows) {
                return 0;
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $code = isset($row['series']) ? trim((string) $row['series']) : '';
                if ($code !== $series) {
                    continue;
                }
                return (isset($row['new_owner_id']) && is_numeric($row['new_owner_id'])) ? (int) $row['new_owner_id'] : 0;
            }
            $total = (is_array($full) && isset($full['total']) && is_numeric($full['total'])) ? (int) $full['total'] : 0;
            if (count($rows) < 50 || ($total > 0 && ($page * 50) >= $total)) {
                return 0;
            }
            $page++;
        }
        return 0;
    }

    private function sasSeriesRangeInfo($series)
    {
        $series = trim((string) $series);
        $empty = array('start' => 0, 'end' => 0, 'length' => 0);
        if ($series === '') {
            return $empty;
        }
        $full = $this->decodeApiBody($this->get('series/rangeInfo/' . rawurlencode($series), true), false);
        $data = (is_array($full) && isset($full['data']) && is_array($full['data'])) ? $full['data'] : $full;
        if (!is_array($data)) {
            return $empty;
        }
        $start = (isset($data['range_start']) && is_numeric($data['range_start'])) ? (int) $data['range_start'] : 0;
        $end = (isset($data['range_end']) && is_numeric($data['range_end'])) ? (int) $data['range_end'] : 0;
        $len = (isset($data['range_length']) && is_numeric($data['range_length'])) ? (int) $data['range_length'] : 0;
        if ($len < 1 && $start > 0 && $end >= $start) {
            $len = $end - $start + 1;
        }
        return array('start' => $start, 'end' => $end, 'length' => $len);
    }

    private function sasCardPinIsFree($row)
    {
        if (!is_array($row)) {
            return false;
        }
        if (isset($row['used']) && !is_array($row['used']) && ($row['used'] === 1 || $row['used'] === '1' || $row['used'] === true)) {
            return false;
        }
        foreach (array('used_at', 'usedAt', 'used_date', 'date_used', 'activated_at') as $k) {
            if (empty($row[$k]) || is_array($row[$k])) {
                continue;
            }
            $v = trim((string) $row[$k]);
            if ($v !== '' && $v !== '0' && $v !== '0000-00-00' && $v !== '0000-00-00 00:00:00') {
                return false;
            }
        }
        if (isset($row['user_details']) && is_array($row['user_details'])) {
            if (!empty($row['user_details']['username']) && !is_array($row['user_details']['username'])) {
                return false;
            }
            if (isset($row['user_details']['id']) && is_numeric($row['user_details']['id']) && (int) $row['user_details']['id'] > 0) {
                return false;
            }
        }
        return true;
    }

    private function sasFreeCardIds($seriesCode, $need = 0, $seriesId = 0)
    {
        $seriesCode = trim((string) $seriesCode);
        $seriesId = (int) $seriesId;
        $need = (int) $need;
        if ($seriesCode === '' && $seriesId <= 0) {
            return array('ok' => false, 'ids' => array(), 'first_id' => 0);
        }
        $routes = array();
        if ($seriesId > 0) {
            $routes[] = 'index/card/' . $seriesId;
        }
        if ($seriesCode !== '' && $this->sasLooksLikeSeriesCode($seriesCode)) {
            $routes[] = 'index/card/' . $seriesCode;
        }
        if (!$routes && $seriesCode !== '') {
            $routes[] = 'index/card/' . $seriesCode;
        }
        $base = array(
            'page' => 1,
            'count' => 100,
            'sortBy' => 'id',
            'direction' => 'asc',
            'search' => '',
        );
        $pages = ($need > 0) ? 1 : 2;
        $rows = $this->sasCardFetchPaged($routes, $base, $pages, 0);
        if (!$rows) {
            $filtered = $base;
            $filtered['used'] = 0;
            $rows = $this->sasCardFetchPaged($routes, $filtered, $pages, $need > 0 ? ($need + 1) : 0);
        }
        if (!$rows && $seriesCode !== '') {
            $rows = $this->sasCardPinsFromSeries($seriesId, 0, $seriesCode, false);
        }
        if (!$rows) {
            return array('ok' => false, 'ids' => array(), 'first_id' => 0);
        }
        $ids = array();
        $firstId = 0;
        $saw = false;
        foreach ($rows as $row) {
            if (!is_array($row) || $this->sasCardLooksLikeSeries($row)) {
                continue;
            }
            $id = 0;
            if (isset($row['id']) && is_numeric($row['id'])) {
                $id = (int) $row['id'];
            } elseif (isset($row['card_id']) && is_numeric($row['card_id'])) {
                $id = (int) $row['card_id'];
            }
            if ($id <= 0) {
                continue;
            }
            $saw = true;
            if ($firstId <= 0 || $id < $firstId) {
                $firstId = $id;
            }
            if (!$this->sasCardIsUsed($row)) {
                $ids[$id] = $id;
            }
        }
        $list = array_values($ids);
        sort($list);
        return array('ok' => $saw || $list, 'ids' => $list, 'first_id' => $firstId);
    }

    private function sasContiguousIdChunks($ids)
    {
        $chunks = array();
        if (!is_array($ids) || !$ids) {
            return $chunks;
        }
        $start = (int) $ids[0];
        $prev = $start;
        $n = count($ids);
        for ($i = 1; $i < $n; $i++) {
            $id = (int) $ids[$i];
            if ($id === $prev + 1) {
                $prev = $id;
                continue;
            }
            $chunks[] = array($start, $prev);
            $start = $id;
            $prev = $id;
        }
        $chunks[] = array($start, $prev);
        return $chunks;
    }

    private function sasSeriesRangeStart($series)
    {
        $series = trim((string) $series);
        if ($series === '') {
            return 0;
        }
        $full = $this->decodeApiBody($this->get('series/rangeInfo/' . rawurlencode($series), true), false);
        $data = (is_array($full) && isset($full['data']) && is_array($full['data'])) ? $full['data'] : $full;
        if (!is_array($data)) {
            return 0;
        }
        foreach (array('range_start', 'start', 'from_id', 'first_id') as $k) {
            if (isset($data[$k]) && is_numeric($data[$k]) && (int) $data[$k] > 0) {
                return (int) $data[$k];
            }
        }
        return 0;
    }

    private function sasWriteSucceeded($decoded)
    {
        if (!is_array($decoded) || !$decoded) {
            return false;
        }
        foreach (array('__http_error', '__auth_error', '__curl_error', '__decrypt_error', '__json_error') as $k) {
            if (!empty($decoded[$k])) {
                return false;
            }
        }
        if (isset($decoded['status']) && is_numeric($decoded['status']) && (int) $decoded['status'] !== 200) {
            return false;
        }
        if (isset($decoded['success']) && ($decoded['success'] === false || $decoded['success'] === 0 || $decoded['success'] === '0')) {
            return false;
        }
        return true;
    }

    private function sasWriteErrorText($decoded)
    {
        if (!is_array($decoded)) {
            return '';
        }
        if (!empty($decoded['message']) && !is_array($decoded['message'])) {
            return trim((string) $decoded['message']);
        }
        if (isset($decoded['status']) && is_numeric($decoded['status'])) {
            return 'HTTP ' . (int) $decoded['status'];
        }
        return '';
    }

    private function sasPostWrite($route, $payload)
    {
        $raw = $this->post($route, $payload, true);
        $decoded = $this->decodeApiBody($raw, false);
        if ($this->sasWriteSucceeded($decoded)) {
            return array(true, '');
        }
        $msg = $this->sasWriteErrorText($decoded);
        return array(false, $msg);
    }

    private function sasOwnerIs($series, $ownerId)
    {
        $ownerId = (int) $ownerId;
        if ($this->sasLatestSeriesOwner($series) === $ownerId) {
            return true;
        }
        sleep(1);
        return $this->sasLatestSeriesOwner($series) === $ownerId;
    }

    /**
     * نقل سلسلة كاملة. إذا حساب الوكالة رجع 403 لأن السلسلة عند وكيل تحته،
     * نسحبها لحساب الوكالة فقط عبر حساب الريسيلر الأعلى على نفس السيرفر.
     * @return array(bool, string)
     */
    private function sasReclaimSeries($series, $toOwnerId, $currentOwnerId)
    {
        $series = trim((string) $series);
        $toOwnerId = (int) $toOwnerId;
        $currentOwnerId = (int) $currentOwnerId;
        if ($series === '' || $toOwnerId <= 0) {
            return array(false, 'sas');
        }
        list($ok, $msg) = $this->sasPostWrite('series/changeOwner', array(
            'series' => array($series),
            'owner' => $toOwnerId,
        ));
        if ($ok && $this->sasOwnerIs($series, $toOwnerId)) {
            return array(true, '');
        }
        if ($ok) {
            return array(false, 'sas');
        }
        $denied = (strpos((string) $msg, '403') !== false);
        if ($denied) {
            list($okC, $msgC) = $this->sasReclaimByCount($series, $toOwnerId);
            if ($okC) {
                return array(true, '');
            }
            if ($msgC !== '' && strpos($msgC, '403') === false) {
                return array(false, $msgC);
            }
        }
        if (!$denied || $this->reclaimUser === '' || $this->reclaimPass === '') {
            return array(false, $msg !== '' ? $msg : 'sas');
        }
        $lift = new self($this->host, $this->reclaimUser, $this->reclaimPass, $this->portal);
        $lift->setTimeout($this->timeout);
        if (!$lift->login()) {
            return array(false, $msg);
        }
        $before = (int) $lift->sasLatestSeriesOwner($series);
        if ($before === $toOwnerId) {
            return array(true, '');
        }
        if ($before > 0 && $currentOwnerId > 0 && $before !== $currentOwnerId) {
            return array(false, $msg);
        }
        list($ok2, $msg2) = $lift->sasPostWrite('series/changeOwner', array(
            'series' => array($series),
            'owner' => $toOwnerId,
        ));
        if ($lift->sasOwnerIs($series, $toOwnerId)) {
            return array(true, '');
        }
        if ($ok2) {
            return array(false, 'sas');
        }
        return array(false, $msg2 !== '' ? $msg2 : $msg);
    }

    /**
     * نقل السلسلة كاملة بالعدد. changeOwner يرفض سلسلة الوكيل، والعدّ يقبله.
     * @return array(bool, string)
     */
    private function sasReclaimByCount($series, $toOwnerId)
    {
        $series = trim((string) $series);
        $toOwnerId = (int) $toOwnerId;
        $info = $this->sasSeriesRangeInfo($series);
        $start = (int) $info['start'];
        $len = (int) $info['length'];
        if ($series === '' || $toOwnerId <= 0 || $start <= 0 || $len < 1 || $len > 500) {
            return array(false, 'pins');
        }
        list($ok, $msg) = $this->sasPostWrite('series/changeOwnerCount', array(
            'series' => $series,
            'selected_owner' => $toOwnerId,
            'count' => $len,
            'from_id' => $start,
            'to_id' => $start + $len - 1,
        ));
        if (!$ok) {
            return array(false, $msg !== '' ? $msg : 'sas');
        }
        $after = $this->sasSeriesRangeInfo($series);
        $left = (int) $after['length'];
        $afterStart = (int) $after['start'];
        if ($left === 0 || ($afterStart > 0 && $afterStart !== $start)) {
            return array(true, '');
        }
        if ($left < $len) {
            return array(false, 'undone');
        }
        return array(false, 'sas');
    }

    private function sasPrefixSnapshot($series, $need = 0, $seriesId = 0)
    {
        $series = trim((string) $series);
        $need = (int) $need;
        $seriesId = (int) $seriesId;
        $idsPack = $this->sasFreeCardIds($series, $need > 0 ? ($need + 1) : 0, $seriesId);
        $ids = (is_array($idsPack) && !empty($idsPack['ids']) && is_array($idsPack['ids'])) ? $idsPack['ids'] : array();
        $rangeStart = $this->sasSeriesRangeStart($series);
        $firstId = (is_array($idsPack) && isset($idsPack['first_id'])) ? (int) $idsPack['first_id'] : 0;
        $start = $rangeStart;
        if ($start <= 0 && $firstId > 0 && $ids && (int) $ids[0] === $firstId) {
            $start = $firstId;
        }
        if ($series === '' || !$ids || ($start <= 0 && (int) $ids[0] <= 0)) {
            return array('ok' => false, 'message' => 'pins');
        }
        $mid = false;
        if ($start > 0 && (int) $ids[0] !== $start) {
            $mid = true;
            $start = (int) $ids[0];
        }
        if ($start <= 0) {
            return array('ok' => false, 'message' => 'pins');
        }
        return array(
            'ok' => true,
            'message' => '',
            'start' => (int) $start,
            'ids' => $ids,
            'mid' => $mid,
            'range_start' => (int) $rangeStart,
        );
    }

    private function sasSeriesOwnerNow($series)
    {
        $series = trim((string) $series);
        $rows = $this->listSeriesStock(1);
        if (!is_array($rows)) {
            return -1;
        }
        foreach ($rows as $s) {
            if (!is_array($s) || empty($s['series'])) {
                continue;
            }
            if (trim((string) $s['series']) === $series) {
                return (int) $s['owner'];
            }
        }
        return 0;
    }

    private function sasFindSeriesStartingAt($cardId, $prefer)
    {
        $cardId = (int) $cardId;
        if ($cardId <= 0) {
            return '';
        }
        $prefer = trim((string) $prefer);
        if ($prefer !== '' && $this->sasSeriesRangeStart($prefer) === $cardId) {
            return $prefer;
        }
        $rows = $this->listSeriesStock(1);
        if (!is_array($rows)) {
            return '';
        }
        $n = 0;
        foreach ($rows as $s) {
            if ($n >= 40) {
                break;
            }
            if (!is_array($s) || empty($s['series'])) {
                continue;
            }
            $code = trim((string) $s['series']);
            if ($code === '' || $code === $prefer) {
                continue;
            }
            $n++;
            if ($this->sasSeriesRangeStart($code) === $cardId) {
                return $code;
            }
        }
        return '';
    }

    /**
     * exact = انقص العدد المطلوب وصار أول الباقي هو الكارت التالي.
     * wrong = اننقل عدد غير المطلوب أو تبدل مالك السلسلة كلها.
     * unchanged = البداية والمالك ما تغيروا.
     */
    private function sasPrefixJudge($series, $snap, $count, $newOwner, $backOwner)
    {
        $count = (int) $count;
        $ids = $snap['ids'];
        $start = (int) $snap['start'];
        $info = $this->sasSeriesRangeInfo($series);
        $newStart = (int) $info['start'];
        $keep = (count($ids) > $count) ? (int) $ids[$count] : 0;
        if ($newStart <= 0) {
            return 'unchanged';
        }
        if ($keep > 0 && $newStart === $keep) {
            return 'exact';
        }
        if ($keep === 0 && $count === count($ids) && $newStart !== $start) {
            return 'exact';
        }
        if ($newStart === $start) {
            return 'unchanged';
        }
        return 'wrong';
    }

    private function sasUndoPrefix($startId, $backOwner, $hint)
    {
        $startId = (int) $startId;
        $backOwner = (int) $backOwner;
        if ($startId <= 0 || $backOwner <= 0) {
            return false;
        }
        $found = $this->sasFindSeriesStartingAt($startId, $hint);
        if ($found === '') {
            return false;
        }
        list($ok,) = $this->sasPostWrite('series/changeOwner', array(
            'series' => array($found),
            'owner' => $backOwner,
        ));
        if ($ok) {
            return true;
        }
        $info = $this->sasSeriesRangeInfo($found);
        $start = (int) $info['start'];
        $len = (int) $info['length'];
        if ($start <= 0 || $len < 1 || $len > 500) {
            return false;
        }
        list($okCount,) = $this->sasPostWrite('series/changeOwnerCount', array(
            'series' => $found,
            'selected_owner' => $backOwner,
            'count' => $len,
            'from_id' => $start,
            'to_id' => $start + $len - 1,
        ));
        return $okCount ? true : false;
    }

    /**
     * ينقل أول N كارت شاغر ويقارن بداية السلسلة بعد الطلب.
     * إذا الساس نقل عدد ثاني نرجّع السلسلة المنفصلة كاملة ونتوقف.
     * @return array(bool, string, int fromId, int toId, string movedSeries)
     */
    private function sasMovePrefixExact($series, $count, $newOwner, $backOwner, $seriesId = 0)
    {
        $series = trim((string) $series);
        $count = (int) $count;
        $newOwner = (int) $newOwner;
        $backOwner = (int) $backOwner;
        $seriesId = (int) $seriesId;
        $fail = array(false, 'range', 0, 0, '');
        if ($series === '' || $count < 1 || $newOwner <= 0 || $backOwner <= 0) {
            return $fail;
        }
        $snap = $this->sasPrefixSnapshot($series, $count, $seriesId);
        if (empty($snap['ok'])) {
            $fail[1] = !empty($snap['message']) ? $snap['message'] : 'pins';
            return $fail;
        }
        if (count($snap['ids']) < $count) {
            $fail[1] = 'short:' . count($snap['ids']);
            return $fail;
        }
        $i = 1;
        while ($i < $count) {
            if (!isset($snap['ids'][$i]) || (int) $snap['ids'][$i] !== (int) $snap['start'] + $i) {
                $fail[1] = 'not_first';
                return $fail;
            }
            $i++;
        }
        $routes = array(
            array('series/changeOwnerCount', $count),
        );
        $seriesNow = $series;
        $snapNow = $snap;
        $lastMsg = 'sas';
        foreach ($routes as $route) {
            $attempt = $this->sasPrefixAttempt($seriesNow, $snapNow, $count, $newOwner, $backOwner, $route[0], $route[1]);
            if (!empty($attempt['exact'])) {
                $movedName = !empty($attempt['moved_series']) ? $attempt['moved_series'] : $seriesNow;
                return array(true, '', (int) $snapNow['start'], (int) $snapNow['ids'][$count - 1], $movedName);
            }
            if (!empty($attempt['message'])) {
                $lastMsg = $attempt['message'];
            }
            if (!empty($attempt['message']) && $attempt['message'] === 'head') {
                $backAt = !empty($snapNow['range_start']) ? (int) $snapNow['range_start'] : (int) $snapNow['start'];
                if (!$this->sasUndoPrefix($backAt, $backOwner, $seriesNow)) {
                    $fail[1] = 'stuck';
                    return $fail;
                }
                $fail[1] = 'undone';
                return $fail;
            }
            if (empty($attempt['wrote']) || !empty($attempt['unchanged'])) {
                continue;
            }
            if (!$this->sasUndoPrefix((int) $snapNow['start'], $backOwner, $attempt['moved_series'])) {
                $fail[1] = 'stuck';
                return $fail;
            }
            $series2 = $this->sasFindSeriesStartingAt((int) $snapNow['start'], '');
            if ($series2 === '') {
                $series2 = $seriesNow;
            }
            $snap2 = $this->sasPrefixSnapshot($series2);
            if (empty($snap2['ok']) || (int) $snap2['start'] !== (int) $snap['start'] || count($snap2['ids']) < $count) {
                $fail[1] = 'undone';
                return $fail;
            }
            $seriesNow = $series2;
            $snapNow = $snap2;
        }
        $fail[1] = $lastMsg !== '' ? $lastMsg : 'undone';
        return $fail;
    }

    /**
     * بعد نجاح الطلب: هل الكروت المطلوبة غابت عن سلسلة المصدر.
     * exact = غاب العدد المطلوب فقط. wrong = غاب عدد أكبر. unchanged = لسا موجودة.
     */
    private function sasPrefixGone($series, $snap, $count)
    {
        $count = (int) $count;
        $ids = (isset($snap['ids']) && is_array($snap['ids'])) ? $snap['ids'] : array();
        if ($count < 1 || count($ids) < $count) {
            return '';
        }
        $pack = $this->sasFreeCardIds($series, 0, 0);
        if (!is_array($pack) || empty($pack['ok'])) {
            $info = $this->sasSeriesRangeInfo($series);
            $start = isset($info['start']) ? (int) $info['start'] : 0;
            $len = isset($info['length']) ? (int) $info['length'] : 0;
            if ($len === 0 || $start <= 0) {
                return (count($ids) === $count) ? 'exact' : '';
            }
            return '';
        }
        $left = array();
        if (!empty($pack['ids']) && is_array($pack['ids'])) {
            foreach ($pack['ids'] as $id) {
                $left[(int) $id] = 1;
            }
        }
        $gone = 0;
        $i = 0;
        while ($i < $count) {
            if (!isset($left[(int) $ids[$i]])) {
                $gone++;
            }
            $i++;
        }
        $extra = 0;
        $n = count($ids);
        $j = $count;
        while ($j < $n) {
            if (!isset($left[(int) $ids[$j]])) {
                $extra++;
            }
            $j++;
        }
        if ($gone === $count && $extra === 0) {
            return 'exact';
        }
        if ($gone > 0 || $extra > 0) {
            return 'wrong';
        }
        return 'unchanged';
    }

    private function sasPrefixConfirmGone($series, $snap, $count)
    {
        $gone = $this->sasPrefixGone($series, $snap, $count);
        if ($gone === 'exact' || $gone === 'wrong') {
            return $gone;
        }
        sleep(1);
        return $this->sasPrefixGone($series, $snap, $count);
    }

    private function sasRecentSeriesForOwner($ownerId, $cardId)
    {
        $ownerId = (int) $ownerId;
        $cardId = (int) $cardId;
        if ($ownerId <= 0 || $cardId <= 0) {
            return '';
        }
        $payload = array(
            'page' => 1,
            'count' => 20,
            'sortBy' => 'id',
            'direction' => 'desc',
            'search' => '',
            'new_owner_id' => $ownerId,
        );
        $full = $this->decodeApiBody($this->post('index/cardsTransferLog', $payload, true), false);
        $rows = (is_array($full) && isset($full['data']) && is_array($full['data'])) ? $full['data'] : array();
        $checked = 0;
        foreach ($rows as $row) {
            if ($checked >= 8) {
                break;
            }
            if (!is_array($row)) {
                continue;
            }
            $newOwner = (isset($row['new_owner_id']) && is_numeric($row['new_owner_id'])) ? (int) $row['new_owner_id'] : 0;
            $series = isset($row['series']) ? trim((string) $row['series']) : '';
            if ($newOwner !== $ownerId || $series === '') {
                continue;
            }
            $checked++;
            if ($this->sasSeriesRangeStart($series) === $cardId) {
                return $series;
            }
        }
        return '';
    }

    private function sasPrefixAttempt($series, $snap, $count, $newOwner, $backOwner, $route, $payloadCount)
    {
        $start = (int) $snap['start'];
        $payload = array(
            'series' => $series,
            'selected_owner' => (int) $newOwner,
            'from_id' => $start,
            'to_id' => (int) $snap['ids'][$count - 1],
            'count' => (int) $payloadCount,
        );
        list($ok, $msg) = $this->sasPostWrite($route, $payload);
        $out = array(
            'wrote' => $ok ? true : false,
            'unchanged' => false,
            'exact' => false,
            'message' => $msg,
            'moved_series' => '',
        );
        if (!$ok) {
            return $out;
        }
        if (!empty($snap['mid'])) {
            $head = $this->sasSeriesRangeStart($series);
            $rangeStart = isset($snap['range_start']) ? (int) $snap['range_start'] : 0;
            if ($rangeStart > 0 && $head > 0 && $head !== $rangeStart) {
                $out['message'] = 'head';
                $out['moved_series'] = $series;
                return $out;
            }
            $found = $this->sasFindSeriesStartingAt($start, '');
            if ($found !== '' && $this->sasSeriesOwnerNow($found) === (int) $newOwner) {
                $out['exact'] = true;
                $out['moved_series'] = $found;
                return $out;
            }
            $gone = $this->sasPrefixConfirmGone($series, $snap, $count);
            if ($gone === 'exact') {
                $moved = $this->sasRecentSeriesForOwner((int) $newOwner, $start);
                $out['exact'] = true;
                $out['moved_series'] = $moved !== '' ? $moved : $series;
                return $out;
            }
            if ($gone === 'wrong') {
                $out['message'] = 'wrong';
                $out['moved_series'] = $series;
                return $out;
            }
            $out['unchanged'] = true;
            $out['message'] = $msg !== '' ? $msg : 'sas';
            return $out;
        }
        $judge = $this->sasPrefixJudge($series, $snap, $count, $newOwner, $backOwner);
        if ($judge === 'unchanged') {
            $gone = $this->sasPrefixConfirmGone($series, $snap, $count);
            if ($gone === 'exact') {
                $moved = $this->sasRecentSeriesForOwner((int) $newOwner, $start);
                $out['exact'] = true;
                $out['moved_series'] = $moved !== '' ? $moved : $series;
                return $out;
            }
            if ($gone === 'wrong') {
                $out['message'] = 'wrong';
                return $out;
            }
            $out['unchanged'] = true;
            $out['message'] = $msg !== '' ? $msg : 'sas';
            return $out;
        }
        if ($judge === 'exact') {
            $out['exact'] = true;
            $out['moved_series'] = $series;
            return $out;
        }
        $moved = $this->sasFindSeriesStartingAt($start, $series);
        if ($moved === '' && $this->sasSeriesRangeStart($series) === $start) {
            $moved = $series;
        }
        $out['moved_series'] = $moved;
        return $out;
    }

    private function sasChangeOwnerRange($series, $fromId, $toId, $newOwner)
    {
        $fromId = (int) $fromId;
        $toId = (int) $toId;
        $count = $toId - $fromId + 1;
        if ($series === '' || $count < 1 || (int) $newOwner <= 0) {
            return array(false, 'range');
        }
        $payload = array(
            'series' => (string) $series,
            'selected_owner' => (int) $newOwner,
            'from_id' => $fromId,
            'to_id' => $toId,
            'count' => $count,
        );
        $raw = $this->post('series/changeOwnerRange', $payload, true);
        $decoded = $this->decodeApiBody($raw, false);
        if ($this->sasWriteSucceeded($decoded)) {
            return array(true, '');
        }
        $st = (is_array($decoded) && isset($decoded['status'])) ? (int) $decoded['status'] : 0;
        $msg = $this->sasWriteErrorText($decoded);
        if ($st === 404 || $st === 405) {
            $raw2 = $this->post('series/changeOwnerCount', $payload, true);
            $decoded2 = $this->decodeApiBody($raw2, false);
            if ($this->sasWriteSucceeded($decoded2)) {
                return array(true, '');
            }
            $msg2 = $this->sasWriteErrorText($decoded2);
            if ($msg2 !== '') {
                $msg = $msg2;
            }
        }
        return array(false, $msg !== '' ? $msg : 'sas');
    }

    /**
     * سلاسل مالك واحد وفئة واحدة، ويتوقف أول ما يلقى العدد المطلوب.
     * null إذا تعذر الاتصال.
     */
    private function sasCollectOwnerSeries($ownerId, $profileId, $profileName, $needQty)
    {
        $ownerId = (int) $ownerId;
        $profileId = (int) $profileId;
        $needQty = (int) $needQty;
        $wantKey = $this->sasNameKey($profileName);
        $out = array();
        $have = 0;
        $seen = array();
        if ($ownerId <= 0) {
            return $out;
        }
        $payload = array(
            'page' => 1,
            'count' => 100,
            'sortBy' => 'series_date',
            'direction' => 'desc',
            'search' => '',
        );
        $page = 1;
        while ($page <= 2 && count($out) < 4) {
            $payload['page'] = $page;
            $full = $this->decodeApiBody($this->post('index/series', $payload, true), false);
            if (!is_array($full) || isset($full['__http_error']) || isset($full['__auth_error']) || isset($full['__curl_error'])) {
                return ($page === 1 && !$out) ? null : $out;
            }
            $rows = $this->sasCardRowsFromDecoded($full);
            if (!$rows) {
                break;
            }
            foreach ($rows as $srow) {
                if (!is_array($srow)) {
                    continue;
                }
                if (!empty($srow['suspended']) && (string) $srow['suspended'] === '1') {
                    continue;
                }
                if ($this->sasSeriesOwnerId($srow) !== $ownerId) {
                    continue;
                }
                $seriesKey = '';
                if (!empty($srow['series']) && !is_array($srow['series'])) {
                    $seriesKey = trim((string) $srow['series']);
                }
                if ($seriesKey === '') {
                    $seriesKey = $this->sasCardSeriesCode($srow);
                }
                if ($seriesKey === '' || isset($seen[$seriesKey])) {
                    continue;
                }
                $name = $this->sasRowProfileName($srow);
                if ($name === '' && !empty($srow['profile']['name']) && !is_array($srow['profile']['name'])) {
                    $name = trim((string) $srow['profile']['name']);
                }
                $pid = $this->sasCardSeriesProfileId($srow);
                $nameOk = ($wantKey !== '' && $this->sasNameKey($name) === $wantKey);
                $idOk = ($profileId > 0 && $pid > 0 && $pid === $profileId);
                if (!$nameOk && !$idOk) {
                    continue;
                }
                $unused = $this->sasCardSeriesUnusedCount($srow);
                if ($unused <= 0) {
                    continue;
                }
                $seen[$seriesKey] = true;
                $seriesNum = (isset($srow['id']) && is_numeric($srow['id'])) ? (int) $srow['id'] : 0;
                $out[] = array(
                    'series' => $seriesKey,
                    'series_id' => $seriesNum,
                    'owner' => $ownerId,
                    'name' => $name,
                    'profile_id' => $pid,
                    'unused' => (int) $unused,
                    'used' => 0,
                );
                $have += (int) $unused;
                if ($needQty > 0 && $have >= $needQty) {
                    return $out;
                }
                if (count($out) >= 4) {
                    return $out;
                }
            }
            if (count($rows) < 100) {
                break;
            }
            $page++;
        }
        return $out;
    }

    /**
     * ينقل كروت شاغرة من مالك واحد فقط. ما يسحب من صفحة أو وكيل ثاني.
     * @return array ok, message, moved, ranges
     */
    public function moveUnusedCardsToOwner($profileId, $profileName, $qty, $toOwnerId, $fromOwnerId, $foreignOwnerIds = array())
    {
        $qty = (int) $qty;
        $toOwnerId = (int) $toOwnerId;
        $fromOwnerId = (int) $fromOwnerId;
        $profileId = (int) $profileId;
        $empty = array('ok' => false, 'message' => 'qty', 'moved' => 0, 'ranges' => array());
        if ($qty <= 0 || $toOwnerId <= 0) {
            return $empty;
        }
        if (!$this->token && !$this->login()) {
            $empty['message'] = 'login';
            return $empty;
        }
        $me = $this->loggedManagerId();
        if ($fromOwnerId <= 0) {
            $fromOwnerId = $me;
        }
        if ($fromOwnerId <= 0) {
            $empty['message'] = 'login';
            return $empty;
        }
        $picked = $this->sasCollectOwnerSeries($fromOwnerId, $profileId, $profileName, $qty);
        if ($picked === null) {
            $empty['message'] = 'login';
            return $empty;
        }
        $have = 0;
        foreach ($picked as $s) {
            $have += isset($s['unused']) ? (int) $s['unused'] : 0;
        }
        if ($have < $qty && $fromOwnerId !== $me) {
            $pinlessRows = $this->listPinlessOwnerSeries($fromOwnerId);
            $wantKey = $this->sasNameKey($profileName);
            foreach ($pinlessRows as $s) {
                if (!is_array($s) || empty($s['series']) || (int) $s['owner'] !== $fromOwnerId) {
                    continue;
                }
                $nameOk = ($wantKey !== '' && $this->sasNameKey(isset($s['name']) ? $s['name'] : '') === $wantKey);
                $idOk = ($profileId > 0 && (int) $s['profile_id'] > 0 && (int) $s['profile_id'] === $profileId);
                if (!$nameOk && !$idOk) {
                    continue;
                }
                $dup = false;
                foreach ($picked as $already) {
                    if ($already['series'] === $s['series']) {
                        $dup = true;
                        break;
                    }
                }
                if ($dup || (int) $s['unused'] <= 0) {
                    continue;
                }
                $picked[] = $s;
                $have += (int) $s['unused'];
                if ($have >= $qty) {
                    break;
                }
            }
        }
        if ($have < $qty) {
            $empty['message'] = ($have <= 0) ? 'unavailable' : ('short:' . $have);
            return $empty;
        }
        $need = $qty;
        $ranges = array();
        $unreadable = false;
        $unreadKind = '';
        foreach ($picked as $s) {
            if ($need <= 0) {
                break;
            }
            $owner = (int) $s['owner'];
            if ($owner !== $fromOwnerId) {
                continue;
            }
            $take = min($need, (int) $s['unused']);
            if ($take < 1) {
                continue;
            }
            $backOwner = $fromOwnerId;
            if (!empty($s['pinless'])) {
                if ($take !== (int) $s['unused']) {
                    continue;
                }
                list($okW, $msgW) = $this->sasReclaimSeries((string) $s['series'], $toOwnerId, $backOwner);
                if (!$okW) {
                    $this->restoreCardRanges($ranges, $fromOwnerId);
                    $empty['message'] = ($msgW !== '') ? $msgW : 'sas';
                    return $empty;
                }
                $fromCard = isset($s['range_start']) ? (int) $s['range_start'] : 0;
                $toCard = isset($s['range_end']) ? (int) $s['range_end'] : $fromCard;
                $movedSeries = (string) $s['series'];
            } else {
                $seriesNum = isset($s['series_id']) ? (int) $s['series_id'] : 0;
                list($okM, $msgM, $fromCard, $toCard, $movedSeries) = $this->sasMovePrefixExact($s['series'], $take, $toOwnerId, $backOwner, $seriesNum);
                if (!$okM && ($msgM === 'pins' || $msgM === 'not_first')) {
                    $unreadable = true;
                    if ($msgM === 'pins') {
                        $unreadKind = 'pins';
                    } elseif ($unreadKind !== 'pins') {
                        $unreadKind = 'not_first';
                    }
                    continue;
                }
                if (!$okM) {
                    $this->restoreCardRanges($ranges, $fromOwnerId);
                    $empty['message'] = $msgM;
                    return $empty;
                }
            }
            $ranges[] = array(
                'series' => (string) $s['series'],
                'moved_series' => (string) $movedSeries,
                'from_id' => (int) $fromCard,
                'to_id' => (int) $toCard,
                'owner' => $backOwner,
            );
            $need -= $take;
        }
        if ($need > 0) {
            $this->restoreCardRanges($ranges, $fromOwnerId);
            if ($unreadable && !$ranges) {
                $empty['message'] = ($unreadKind !== '') ? $unreadKind : 'pins';
            } else {
                $empty['message'] = ($have >= $qty) ? 'sas' : ('short:' . $have);
            }
            return $empty;
        }
        return array('ok' => true, 'message' => '', 'moved' => $qty, 'ranges' => $ranges);
    }

    public function restoreCardRanges($ranges, $ownerId, $forceOwner = 0)
    {
        $ownerId = (int) $ownerId;
        $forceOwner = (int) $forceOwner;
        $this->lastError = '';
        if (!is_array($ranges) || !$ranges) {
            $this->lastError = 'prefix';
            return false;
        }
        if (!$this->token && !$this->login()) {
            $this->lastError = 'login';
            return false;
        }
        $movedAny = false;
        foreach ($ranges as $r) {
            if (!is_array($r)) {
                $this->lastError = 'prefix';
                return false;
            }
            $from = isset($r['from_id']) ? (int) $r['from_id'] : 0;
            $to = isset($r['to_id']) ? (int) $r['to_id'] : 0;
            $back = $forceOwner > 0 ? $forceOwner : ((isset($r['owner']) && (int) $r['owner'] > 0) ? (int) $r['owner'] : $ownerId);
            $count = ($to >= $from && $from > 0) ? ($to - $from + 1) : 0;
            $prefer = !empty($r['moved_series']) ? trim((string) $r['moved_series']) : '';
            $hint = isset($r['series']) ? trim((string) $r['series']) : '';
            if ($from <= 0 || $count < 1 || $back <= 0) {
                $this->lastError = 'prefix';
                return false;
            }
            $found = $this->sasFindSeriesStartingAt($from, $prefer);
            if ($found === '' && $hint !== '') {
                $found = $this->sasFindSeriesStartingAt($from, $hint);
            }
            if ($found === '') {
                $this->lastError = 'prefix';
                return false;
            }
            $pins = $this->sasFreeCardIds($found);
            $ids = (is_array($pins) && !empty($pins['ids']) && is_array($pins['ids'])) ? $pins['ids'] : array();
            $n = count($ids);
            $maxBack = ($prefer === '') ? ($count + 1) : $count;
            if ($n < 1 || (int) $ids[0] !== $from || $n > $maxBack) {
                $this->lastError = 'prefix';
                return false;
            }
            for ($i = 0; $i < $n; $i++) {
                if ((int) $ids[$i] !== $from + $i) {
                    $this->lastError = 'prefix';
                    return false;
                }
            }
            $ownerNow = $this->sasSeriesOwnerNow($found);
            if ($ownerNow <= 0) {
                $this->lastError = 'prefix';
                return false;
            }
            if ($ownerNow === $back) {
                continue;
            }
            list($one, $msgW) = $this->sasReclaimSeries($found, $back, $ownerNow);
            if (!$one) {
                $this->lastError = $msgW !== '' ? $msgW : 'sas';
                return false;
            }
            $movedAny = true;
        }
        if (!$movedAny) {
            $this->lastError = 'already_home';
        }
        return true;
    }

    public function postMany($jobs)
    {
        if (!$this->token && !$this->login()) {
            return array();
        }
        if (!is_array($jobs) || !$jobs || !function_exists('curl_multi_init')) {
            $out = array();
            foreach ($jobs as $key => $job) {
                $route = isset($job[0]) ? $job[0] : '';
                $payload = isset($job[1]) && is_array($job[1]) ? $job[1] : array();
                $out[$key] = $this->post($route, $payload, true);
            }
            return $out;
        }
        $mh = curl_multi_init();
        $handles = array();
        $origin = 'https://' . $this->host;
        $timeout = isset($this->timeout) ? (int) $this->timeout : 8;
        if ($timeout < 3) {
            $timeout = 3;
        }
        foreach ($jobs as $key => $job) {
            $route = isset($job[0]) ? (string) $job[0] : '';
            $payload = isset($job[1]) && is_array($job[1]) ? $job[1] : array();
            $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                continue;
            }
            $e_json = $this->aes->encrypt($json, $this->secretKey);
            $bodyJson = json_encode(array('payload' => $e_json));
            $headers = array(
                'Accept: application/json, text/plain, */*',
                'Content-Type: application/json',
                'Accept-Language: en-US,en;q=0.9',
                'Origin: ' . $origin,
                'Referer: ' . $origin . '/',
                'User-Agent: Mozilla/5.0 (compatible; WiFi-Net-SALES/1.0)',
                'Authorization: Bearer ' . $this->token,
            );
            $ch = curl_init($this->base_url . $route);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(8, $timeout));
            curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
            if (defined('CURL_SSLVERSION_TLSv1_2')) {
                curl_setopt($ch, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $bodyJson);
            curl_multi_add_handle($mh, $ch);
            $handles[$key] = $ch;
        }
        $running = null;
        do {
            $stat = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $stat === CURLM_OK);
        $out = array();
        foreach ($handles as $key => $ch) {
            $body = curl_multi_getcontent($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            if ($body === false || $body === null || $body === '') {
                $out[$key] = array('__curl_error' => true, 'message' => 'empty');
            } elseif ($status >= 200 && $status < 400) {
                $out[$key] = $body;
            } else {
                $out[$key] = array('__http_error' => true, 'status' => $status, 'body' => $body);
            }
        }
        curl_multi_close($mh);
        return $out;
    }

    public function dashboardCounts($withSoon = true)
    {
        if (!$this->token && !$this->login()) {
            return null;
        }
        $base = array(
            'page' => 1,
            'count' => 1,
            'sortBy' => 'username',
            'direction' => 'asc',
            'search' => '',
            'sub_users' => 1,
        );
        $active = $base;
        $active['status'] = 1;
        $expired = $base;
        $expired['status'] = 2;
        $today = $base;
        $today['status'] = 5;
        $jobs = array(
            'total' => array('index/user', $base),
            'active' => array('index/user', $active),
            'expired' => array('index/user', $expired),
            'today' => array('index/user', $today),
            'online' => array('index/online', array(
                'page' => 1,
                'count' => 1,
                'sortBy' => 'username',
                'direction' => 'asc',
                'search' => '',
            )),
        );
        if ($withSoon) {
            $soonPayload = $base;
            $soonPayload['count'] = 200;
            $soonPayload['status'] = 4;
            $soonPayload['sortBy'] = 'expiration';
            $jobs['soon'] = array('index/user', $soonPayload);
        }
        $raws = $this->postMany($jobs);
        $total = $this->responseTotal(isset($raws['total']) ? $raws['total'] : null);
        $activeN = $this->responseTotal(isset($raws['active']) ? $raws['active'] : null);
        $expiredN = $this->responseTotal(isset($raws['expired']) ? $raws['expired'] : null);
        $todayN = $this->responseTotal(isset($raws['today']) ? $raws['today'] : null);
        $onlineN = $this->responseTotal(isset($raws['online']) ? $raws['online'] : null);
        if ($total <= 0 || $activeN < 0 || $expiredN < 0) {
            return null;
        }
        $soon = null;
        if ($withSoon) {
            $soon = 0;
            $todayDate = date('Y-m-d');
            $soonLimit = date('Y-m-d', strtotime('+3 day'));
            $soonFull = $this->decodeApiBody(isset($raws['soon']) ? $raws['soon'] : null, false);
            $soonRows = $this->normalizeUserList($soonFull);
            if (is_array($soonRows)) {
                foreach ($soonRows as $row) {
                    if (!is_array($row) || empty($row['expiration'])) {
                        continue;
                    }
                    $exp = substr((string) $row['expiration'], 0, 10);
                    if ($exp > $todayDate && $exp <= $soonLimit) {
                        $soon++;
                    }
                }
            }
        }
        return array(
            'total' => $total,
            'active' => $activeN,
            'expired' => $expiredN,
            'online' => $onlineN >= 0 ? $onlineN : 0,
            'today' => $todayN >= 0 ? $todayN : 0,
            'soon' => $soon,
        );
    }

    private function responseTotal($raw)
    {
        $full = $this->decodeApiBody($raw, false);
        if (!is_array($full) || isset($full['__http_error']) || isset($full['__auth_error']) || isset($full['__curl_error'])) {
            return -1;
        }
        if (isset($full['total']) && is_numeric($full['total'])) {
            return (int) $full['total'];
        }
        if (isset($full['meta']['total']) && is_numeric($full['meta']['total'])) {
            return (int) $full['meta']['total'];
        }
        return -1;
    }

    public function countOnlineUsers()
    {
        if (!$this->token && !$this->login()) {
            return -1;
        }
        $full = $this->decodeApiBody($this->post('index/online', array(
            'page' => 1,
            'count' => 1,
            'sortBy' => 'username',
            'direction' => 'asc',
            'search' => '',
        ), true), false);
        if (!is_array($full) || isset($full['__http_error']) || isset($full['__auth_error']) || isset($full['__curl_error'])) {
            return -1;
        }
        if (isset($full['total']) && is_numeric($full['total'])) {
            return (int) $full['total'];
        }
        if (isset($full['meta']['total']) && is_numeric($full['meta']['total'])) {
            return (int) $full['meta']['total'];
        }
        return -1;
    }

    public function listOnlineUsers()
    {
        if (!$this->token && !$this->login()) {
            return array();
        }
        $all = array();
        $seen = array();
        $this->lastOnlineListOk = false;
        $this->lastOnlineComplete = false;
        $this->lastOnlineTotal = -1;
        foreach (array('index/online', 'index/onlineUser', 'index/session', 'online/index', 'radius/online') as $route) {
            $page = 1;
            $gotAny = false;
            $emptyKnown = false;
            $failed = false;
            $knownLast = 0;
            while ($page <= 20) {
                $payload = array(
                    'page' => $page,
                    'count' => 800,
                    'sortBy' => 'username',
                    'direction' => 'asc',
                    'search' => '',
                    'with_traffic' => 1,
                );
                $full = $this->decodeApiBody($this->post($route, $payload, true), false);
                if (!is_array($full) || isset($full['__http_error']) || isset($full['__auth_error']) || isset($full['__curl_error'])) {
                    $failed = true;
                    break;
                }
                if ($page === 1) {
                    if (isset($full['total']) && is_numeric($full['total'])) {
                        $this->lastOnlineTotal = (int) $full['total'];
                    } elseif (isset($full['meta']['total']) && is_numeric($full['meta']['total'])) {
                        $this->lastOnlineTotal = (int) $full['meta']['total'];
                    }
                }
                $batch = $this->normalizeUserList($full);
                if (!is_array($batch) || !$batch) {
                    $totalKnown = (isset($full['total']) && is_numeric($full['total']))
                        || (isset($full['meta']['total']) && is_numeric($full['meta']['total']));
                    if ($page === 1 && $totalKnown) {
                        $emptyKnown = true;
                        $this->lastOnlineListOk = true;
                        $this->lastOnlineComplete = true;
                    } else {
                        $failed = true;
                    }
                    break;
                }
                $this->lastOnlineListOk = true;
                $gotAny = true;
                if ($page === 1) {
                    $pageSize = count($batch);
                    if ($pageSize < 1) {
                        $pageSize = 800;
                    }
                    $reportedLast = (isset($full['last_page']) && is_numeric($full['last_page'])) ? (int) $full['last_page'] : 0;
                    $bySize = ($this->lastOnlineTotal > 0) ? (int) ceil($this->lastOnlineTotal / $pageSize) : 0;
                    if ($bySize > 0) {
                        $knownLast = $bySize;
                    } elseif ($reportedLast > 0 && $reportedLast <= 40) {
                        $knownLast = $reportedLast;
                    }
                    if ($knownLast > 20) {
                        $knownLast = 20;
                    }
                }
                foreach ($batch as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $u = $this->liftOnlineUsername($row);
                    if ($u === '' || isset($seen[$u])) {
                        continue;
                    }
                    $seen[$u] = 1;
                    $all[] = $row;
                }
                if (count($batch) < 800 || ($knownLast > 0 && $page >= $knownLast)) {
                    $this->lastOnlineComplete = true;
                    break;
                }
                if ($knownLast === 0 && $page >= 8) {
                    break;
                }
                $page++;
            }
            if ($failed) {
                $this->lastOnlineComplete = false;
            }
            if ($gotAny || $emptyKnown) {
                break;
            }
        }
        return $all;
    }

    /**
     * جلسات المشترك من الساس (Session). يرجّع صفوف الجلسة كما جاءت.
     */
    public function listUserSessions($username, $userId = 0)
    {
        $username = trim((string) $username);
        $userId = (int) $userId;
        $this->lastSessionListOk = false;
        if ($username === '' && $userId <= 0) {
            return array();
        }
        if (!$this->token && !$this->login()) {
            return array();
        }
        $payload = array(
            'page' => 1,
            'count' => 80,
            'search' => $username,
            'username' => $username,
            'user_id' => $userId,
            'id' => $userId,
            'sortBy' => 'username',
            'direction' => 'asc',
        );
        $routes = array(
            'index/online',
            'index/onlineUser',
            'index/session',
            'index/radacct',
            'index/userSessions',
            'index/userSession',
            'user/sessions',
            'user/session',
        );
        if ($userId > 0) {
            $routes[] = 'user/' . $userId . '/sessions';
            $routes[] = 'user/' . $userId . '/session';
        }
        $routes[] = 'index/session';
        $want = strtolower($username);
        foreach ($routes as $route) {
            $payload['page'] = 1;
            $full = $this->decodeApiBody($this->post($route, $payload, true), false);
            if (!is_array($full) || isset($full['__http_error']) || isset($full['__auth_error']) || isset($full['__curl_error'])) {
                continue;
            }
            $this->lastSessionListOk = true;
            $batch = $this->normalizeUserList($full);
            if (!is_array($batch) || !$batch) {
                $batch = array();
                foreach (array('sessions', 'session', 'radacct', 'acct') as $sk) {
                    $chunk = null;
                    if (isset($full[$sk]) && is_array($full[$sk])) {
                        $chunk = $full[$sk];
                    } elseif (isset($full['data'][$sk]) && is_array($full['data'][$sk])) {
                        $chunk = $full['data'][$sk];
                    }
                    if ($chunk === null) {
                        continue;
                    }
                    $try = $this->normalizeUserList($chunk);
                    if (is_array($try) && $try) {
                        $batch = $try;
                        break;
                    }
                }
            }
            $mine = array();
            $global = ($route === 'index/session');
            foreach ($batch as $row) {
                if (!is_array($row) || !$this->sasLooksLikeSessionRow($row)) {
                    continue;
                }
                $u = isset($row['username']) ? strtolower(trim((string) $row['username'])) : '';
                $rid = 0;
                if (isset($row['user_id']) && !is_array($row['user_id'])) {
                    $rid = (int) $row['user_id'];
                } elseif (isset($row['id']) && !is_array($row['id']) && $global) {
                    $rid = (int) $row['id'];
                }
                if ($global) {
                    if ($want !== '' && $u !== '' && $u !== $want) {
                        continue;
                    }
                    if ($u === '' && ($userId <= 0 || $rid !== $userId)) {
                        continue;
                    }
                } elseif ($u !== '' && $want !== '' && $u !== $want && ($userId <= 0 || $rid !== $userId)) {
                    continue;
                }
                $mine[] = $row;
            }
            $globalRoute = ($route === 'index/session');
            if ($mine && !$globalRoute && count($batch) >= 80) {
                $page = 2;
                while ($page <= 3) {
                    $payload['page'] = $page;
                    $more = $this->decodeApiBody($this->post($route, $payload, true), false);
                    if (!is_array($more) || isset($more['__http_error']) || isset($more['__auth_error']) || isset($more['__curl_error'])) {
                        break;
                    }
                    $moreBatch = $this->normalizeUserList($more);
                    if (!is_array($moreBatch) || !$moreBatch) {
                        break;
                    }
                    foreach ($moreBatch as $row) {
                        if (!is_array($row) || !$this->sasLooksLikeSessionRow($row)) {
                            continue;
                        }
                        $u = isset($row['username']) ? strtolower(trim((string) $row['username'])) : '';
                        $rid = 0;
                        if (isset($row['user_id']) && !is_array($row['user_id'])) {
                            $rid = (int) $row['user_id'];
                        }
                        if ($u !== '' && $want !== '' && $u !== $want && ($userId <= 0 || $rid !== $userId)) {
                            continue;
                        }
                        $mine[] = $row;
                    }
                    if (count($moreBatch) < 80) {
                        break;
                    }
                    $page++;
                }
            }
            if ($mine) {
                return $mine;
            }
        }
        return array();
    }

    private function sasLooksLikeSessionRow($row)
    {
        if (!is_array($row)) {
            return false;
        }
        foreach (array('acctstarttime', 'acctsessionid', 'callingstationid', 'radacctid', 'acctstoptime', 'acct_session_id', 'mac', 'mac_address', 'framedipaddress', 'framed_ip') as $k) {
            if (isset($row[$k]) && !is_array($row[$k]) && trim((string) $row[$k]) !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * تفعيل كرت FTTH فقط. حساب الفايبر يرفض حقل user_id بـ 403،
     * ويرفض الكرت إذا باقته غير باقة المشترك. مسار الواي فاي ما يمر من هنا.
     */
    public function activateUserCardFtth($username, $pin, $userId = 0)
    {
        if (!$this->token && !$this->login()) {
            return array('__auth_error' => true, 'message' => 'SAS login failed');
        }
        $pin = trim((string) $pin);
        $username = trim((string) $username);
        $userId = (int) $userId;
        if ($pin === '') {
            return array('message' => 'ماكو رقم كرت', 'status' => -1, 'success' => false);
        }
        if ($userId <= 0) {
            $userId = $this->connectorUserId($this->findUserByUsername($username));
        }
        $beforeTs = $this->liveExpireTs($userId, $username);
        $oldTimeout = $this->timeout;
        $this->setTimeout(12);
        $payload = array(
            'user_id' => $userId,
            'username' => $username,
            'pin' => $pin,
            'method' => 'card',
            'units' => 1,
            'comments' => '',
        );
        $last = $this->postActivateOnce('user/activate', $payload);
        $this->setTimeout($oldTimeout);
        $st = (is_array($last) && isset($last['status'])) ? (int) $last['status'] : 0;
        $msg = (is_array($last) && isset($last['message'])) ? strtolower((string) $last['message']) : '';
        if ($st === 403 || strpos($msg, 'http 403') !== false || strpos($msg, 'forbidden') !== false) {
            return array(
                'success' => false,
                'message' => 'الساس رفض التفعيل: هذا المشترك تابع لمدير غير حساب الدخول. الصلاحية موجودة، بس مو على مشتركي مدير ثاني',
            );
        }
        if ($this->isActivateOkStrict($last)) {
            $afterTs = $this->liveExpireTs($userId, $username);
            if ($this->expireMoved($beforeTs, $afterTs)) {
                $last['_verified'] = 1;
            } else {
                $last['_api_ok'] = 1;
            }
            return $last;
        }
        if (!is_array($last)) {
            $last = array('success' => false, 'message' => 'فشل تفعيل الكرت');
        }
        $last['success'] = false;
        return $last;
    }

    public function activateUserCard($username, $pin, $userId = 0, $cardId = 0, $profileId = 0)
    {
        if (!$this->token && !$this->login()) {
            return array('__auth_error' => true, 'message' => 'SAS login failed');
        }
        $pin = trim((string) $pin);
        $username = trim((string) $username);
        $userId = (int) $userId;
        $cardId = (int) $cardId;
        $profileId = (int) $profileId;
        if ($pin === '' && $cardId > 0) {
            $pin = (string) $cardId;
        }
        if ($pin === '') {
            return array('message' => 'ماكو رقم كرت', 'status' => -1, 'success' => false);
        }
        if ($userId <= 0) {
            $userId = $this->connectorUserId($this->findUserByUsername($username));
        }
        if ($userId > 0 && method_exists($this, 'getActivationData')) {
            $this->getActivationData($userId);
        }

        // باقة الكرت إن لزم — بدون إرسال profile غلط مع كل طلب
        if ($profileId > 0 && $userId > 0) {
            $cur = $this->getUserById($userId);
            $curPid = 0;
            if (is_array($cur)) {
                if (isset($cur['profile_id']) && is_numeric($cur['profile_id'])) {
                    $curPid = (int) $cur['profile_id'];
                } elseif (isset($cur['profile']['id']) && is_numeric($cur['profile']['id'])) {
                    $curPid = (int) $cur['profile']['id'];
                }
            }
            if ($curPid !== $profileId) {
                $ch = $this->changeUserProfile($userId, $profileId);
                if ($this->isInvalidProfileRes($ch)) {
                    return array(
                        'success' => false,
                        'message' => 'rsp_invalid_profile — ما قدرنا نحوّل المشترك لباقة الكرت',
                    );
                }
            }
        }

        $beforeTs = $this->liveExpireTs($userId, $username);
        $oldTimeout = $this->timeout;
        $this->setTimeout(5);

        // المسار الشائع على NBTel/SAS: user/activate + method=card (مو /pin اللي يرجّع 404)
        $attempts = array();
        if ($userId > 0) {
            $attempts[] = array('user/activate', array(
                'id' => $userId,
                'user_id' => $userId,
                'username' => $username,
                'pin' => $pin,
                'method' => 'card',
                'units' => 1,
            ));
            $attempts[] = array('user/activate', array(
                'id' => $userId,
                'user_id' => $userId,
                'username' => $username,
                'pin' => $pin,
                'method' => 'voucher',
                'units' => 1,
            ));
            if ($profileId > 0) {
                $attempts[] = array('user/activate', array(
                    'id' => $userId,
                    'user_id' => $userId,
                    'username' => $username,
                    'pin' => $pin,
                    'method' => 'card',
                    'profile_id' => $profileId,
                    'units' => 1,
                ));
            }
            $attempts[] = array('user/activateCard', array('id' => $userId, 'pin' => $pin));
            $attempts[] = array('user/usePin', array('id' => $userId, 'pin' => $pin, 'username' => $username));
        }
        $attempts[] = array('user/activate', array(
            'username' => $username,
            'pin' => $pin,
            'method' => 'card',
            'units' => 1,
        ));
        $attempts[] = array('user/useCard', array('username' => $username, 'pin' => $pin));
        if ($userId > 0) {
            $attempts[] = array('user/activate/pin', array('id' => $userId, 'pin' => $pin));
        }

        $last = array('success' => false, 'message' => 'فشل تفعيل الكرت');
        $deadRoutes = array();
        foreach ($attempts as $pair) {
            $route = $pair[0];
            $payload = $pair[1];
            if (isset($deadRoutes[$route])) {
                continue;
            }
            $last = $this->postActivateOnce($route, $payload);

            if ($this->isRouteMissing($last) || $this->isMethodNotAllowed($last)) {
                $deadRoutes[$route] = 1;
                continue;
            }
            if ($this->isInvalidProfileRes($last)) {
                // جرّب بدون profile_id إن كان موجود
                if (!empty($payload['profile_id'])) {
                    continue;
                }
                $this->setTimeout($oldTimeout);
                $last['success'] = false;
                $last['message'] = 'rsp_invalid_profile — الساس رفض باقة هذا الكرت/المشترك';
                return $last;
            }
            if ($this->isHardActivateFail($last)) {
                $this->setTimeout($oldTimeout);
                $last['success'] = false;
                return $last;
            }
            if (!$this->isActivateOkStrict($last)) {
                continue;
            }
            $afterTs = $this->liveExpireTs($userId, $username);
            if ($this->expireMoved($beforeTs, $afterTs)) {
                $this->setTimeout($oldTimeout);
                $last['_verified'] = 1;
                return $last;
            }
            $this->setTimeout($oldTimeout);
            $last['_verified'] = 0;
            $last['_api_ok'] = 1;
            return $last;
        }

        $this->setTimeout($oldTimeout);
        if (!is_array($last)) {
            $last = array();
        }
        $last['success'] = false;
        $hint = isset($last['message']) ? trim((string) $last['message']) : '';
        // لا ترجع 404 كسبب نهائي إذا جرّبنا مسارات ثانية
        if (strpos($hint, '404') !== false || strpos($hint, 'المسار غير موجود') !== false) {
            $hint = 'ماكو مسار تفعيل كرت شغّال على هذا الساس';
        }
        $last['message'] = ($hint !== '' ? ($hint . ' — ') : '')
            . 'تفعيل الكرت ما غيّر تاريخ الانتهاء على الساس';
        return $last;
    }

    /**
     * يفك التشفير ويبقي غلاف DataTables (recordsTotal + data)
     */
    private function parseApiEnvelope($response)
    {
        return $this->decodeApiBody($response, false);
    }

    /**
     * تمديد عبر نقاط تشجيعية أو رصيد المدير — بروفايل Extension فقط
     */
    public function extendUserService($userId, $extendProfileId, $method)
    {
        if (!$this->token && !$this->login()) {
            return array('__auth_error' => true, 'message' => 'SAS login failed');
        }

        $method = ($method === 'credit') ? 'credit' : 'reward_points';
        $userId = (int) $userId;
        $extendProfileId = (int) $extendProfileId;
        if ($userId <= 0) {
            return array('message' => 'ماكو user_id في SAS', 'status' => -1);
        }
        if ($extendProfileId <= 0) {
            return array('message' => 'ماكو بروفايل تمديد (Extension) في SAS', 'status' => -12);
        }

        $payloads = array(
            array(
                'user_id' => $userId,
                'id' => $userId,
                'profile_id' => $extendProfileId,
                'method' => $method,
                'activation_method' => $method,
                'units' => 1,
                'from_expiration' => 1,
            ),
            array(
                'user_id' => $userId,
                'profile_id' => $extendProfileId,
                'method' => $method,
                'units' => 1,
            ),
        );
        $routes = array(
            'user/extension',
            'user/' . $userId . '/extension',
            'user/activate',
            'user/extend',
            'user/activate/reward_points',
            'user/activate/test',
        );
        $last = array();
        foreach ($routes as $route) {
            foreach ($payloads as $payload) {
                $last = $this->postActivate($route, $payload);
                if ($this->isRouteMissing($last) || $this->isMethodNotAllowed($last)) {
                    break;
                }
                if ($this->isActivateOk($last)) {
                    return $last;
                }
            }
        }
        if (!is_array($last)) {
            $last = array();
        }
        $last['success'] = false;
        $hint = isset($last['message']) ? trim((string) $last['message']) : '';
        if ($hint !== '' && (strpos($hint, '404') !== false || strpos($hint, 'المسار غير موجود') !== false)) {
            $hint = '';
        }
        $last['message'] = ($hint !== '' ? ($hint . ' — ') : '')
            . 'التمديد ما غيّر تاريخ الانتهاء';
        return $last;
    }

    private function httpTag($raw, $res)
    {
        if (is_array($raw) && isset($raw['status'])) {
            return ' HTTP ' . (int) $raw['status'];
        }
        if (is_array($res) && isset($res['status']) && is_numeric($res['status'])) {
            return ' status=' . (int) $res['status'];
        }
        return '';
    }

    private function isMethodNotAllowed($res)
    {
        if (!is_array($res)) {
            return false;
        }
        $st = isset($res['status']) ? (int) $res['status'] : 0;
        if ($st === 405) {
            return true;
        }
        $msg = isset($res['message']) ? strtolower((string) $res['message']) : '';
        if ($msg === '') {
            return false;
        }
        return (strpos($msg, 'method is not supported') !== false
            || strpos($msg, 'supported methods') !== false
            || strpos($msg, 'method not allowed') !== false);
    }

    private function postActivate($route, $payload)
    {
        $payload = is_array($payload) ? $payload : array();
        $last = $this->parseApiResponse($this->post($route, $payload, true, 'POST'));
        if ($this->isActivateOk($last) || !$this->isMethodNotAllowed($last)) {
            return $last;
        }
        foreach (array('PUT', 'PATCH') as $m) {
            $last = $this->parseApiResponse($this->post($route, $payload, true, $m));
            if ($this->isActivateOk($last) || !$this->isMethodNotAllowed($last)) {
                return $last;
            }
        }
        return $this->parseApiResponse(
            $this->post($route, array_merge($payload, array('_method' => 'PUT')), true, 'POST')
        );
    }

    /** POST مرة واحدة — أسرع لتفعيل الكرت */
    private function postActivateOnce($route, $payload)
    {
        $payload = is_array($payload) ? $payload : array();
        return $this->parseApiResponse($this->post($route, $payload, true, 'POST'));
    }

    private function isRouteMissing($res)
    {
        if (!is_array($res)) {
            return false;
        }
        if (!empty($res['__http_error'])) {
            $st = isset($res['status']) ? (int) $res['status'] : 0;
            if ($st === 404 || $st === 405) {
                return true;
            }
        }
        $msg = isset($res['message']) ? strtolower((string) $res['message']) : '';
        if ($msg === '') {
            return false;
        }
        return (strpos($msg, 'http 404') !== false
            || strpos($msg, 'المسار غير موجود') !== false
            || strpos($msg, 'not found') !== false);
    }

    private function isActivateOk($res)
    {
        if (!is_array($res) || count($res) === 0) {
            return false;
        }
        if (isset($res['__http_error']) || isset($res['__exception']) || isset($res['__auth_error'])
            || isset($res['__curl_error']) || isset($res['__decrypt_error'])) {
            return false;
        }
        if (isset($res['success']) && ($res['success'] === false || $res['success'] === 0 || $res['success'] === '0')) {
            return false;
        }
        if (isset($res['status'])) {
            $st = $res['status'];
            if (is_numeric($st)) {
                $n = (int) $st;
                if ($n >= 100 && $n !== 200) {
                    return false;
                }
            } elseif (in_array(strtolower((string) $st), array('error', 'fail', 'failed'), true)) {
                return false;
            }
        }
        $msg = isset($res['message']) ? strtolower((string) $res['message']) : '';
        if ($msg !== '' && (strpos($msg, 'invalid_profile') !== false || strpos($msg, 'rsp_invalid_profile') !== false)) {
            return false;
        }
        if ($msg !== '' && (
            strpos($msg, 'still_active') !== false
            || strpos($msg, 'rsp_user_still_active') !== false
        )) {
            return false;
        }
        if ($msg !== '' && $this->isHardActivateFail($res)) {
            return false;
        }
        return true;
    }

    /** نجاح أوضح لتفعيل الكرت — يقلل القبول الوهمي */
    private function isActivateOkStrict($res)
    {
        if ($this->isInvalidProfileRes($res)) {
            return false;
        }
        if (!$this->isActivateOk($res)) {
            return false;
        }
        if ($this->isHardActivateFail($res)) {
            return false;
        }
        if (isset($res['success']) && ($res['success'] === true || $res['success'] === 1 || $res['success'] === '1')) {
            return true;
        }
        if (isset($res['status']) && is_numeric($res['status'])) {
            $n = (int) $res['status'];
            if ($n === 200 || $n === 1) {
                return true;
            }
        }
        $msg = isset($res['message']) ? strtolower(trim((string) $res['message'])) : '';
        if ($msg !== '' && (
            strpos($msg, 'success') !== false
            || strpos($msg, 'activat') !== false
            || strpos($msg, 'تم') !== false
            || strpos($msg, 'ok') === 0
        )) {
            return true;
        }
        // بعض نسخ الساس ترجع data بدون success صريح بعد تفعيل ناجح
        if (isset($res['data']) && (is_array($res['data']) || $res['data'] === true || $res['data'] === 1)) {
            return true;
        }
        return false;
    }

    private function isInvalidProfileRes($res)
    {
        if (!is_array($res)) {
            return false;
        }
        $msg = isset($res['message']) ? strtolower((string) $res['message']) : '';
        if ($msg === '') {
            return false;
        }
        return (strpos($msg, 'invalid_profile') !== false
            || strpos($msg, 'rsp_invalid_profile') !== false
            || strpos($msg, 'invalid profile') !== false);
    }

    private function isHardActivateFail($res)
    {
        if (!is_array($res)) {
            return false;
        }
        if ($this->isInvalidProfileRes($res)) {
            return false; // يُعالج بمسار pin بدون profile_id
        }
        $msg = isset($res['message']) ? strtolower((string) $res['message']) : '';
        if ($msg === '') {
            return false;
        }
        $needles = array(
            'insufficient', 'not enough', 'no balance', 'no credit',
            'permission', 'forbidden', 'unauthorized',
            'invalid pin', 'wrong pin', 'already used', 'used card', 'card used',
            'ماكو رصيد', 'رصيد غير', 'غير كاف', 'ماكو صلاح',
            'كرت مستخدم', 'مستخدم مسبقا', 'غير صالح',
        );
        foreach ($needles as $n) {
            if (strpos($msg, $n) !== false) {
                return true;
            }
        }
        return false;
    }

    private function connectorUserId($row)
    {
        if (function_exists('sas_extract_user_id')) {
            return (int) sas_extract_user_id($row);
        }
        if (!is_array($row)) {
            return 0;
        }
        foreach (array('id', 'user_id', 'userid', 'userId') as $k) {
            if (isset($row[$k]) && is_numeric($row[$k]) && (int) $row[$k] > 0) {
                return (int) $row[$k];
            }
        }
        return 0;
    }

    private function expireTsFromRow($row)
    {
        if (function_exists('sas_unwrap_user_row')) {
            $inner = sas_unwrap_user_row($row);
            if (is_array($inner)) {
                $row = $inner;
            }
        }
        if (function_exists('sas_row_expire_ts')) {
            return (int) sas_row_expire_ts($row);
        }
        if (function_exists('sas_cache_expire_at')) {
            $sql = sas_cache_expire_at($row);
            if ($sql) {
                $ts = strtotime((string) $sql);
                return $ts ? (int) $ts : 0;
            }
        }
        return 0;
    }

    private function liveExpireTs($userId, $username)
    {
        $userId = (int) $userId;
        if ($userId > 0) {
            $ts = $this->expireTsFromRow($this->getUserById($userId));
            if ($ts > 0) {
                return $ts;
            }
        }
        $username = trim((string) $username);
        if ($username !== '') {
            return $this->expireTsFromRow($this->findUserByUsername($username));
        }
        return 0;
    }

    private function expireMoved($beforeTs, $afterTs)
    {
        $afterTs = (int) $afterTs;
        if ($afterTs <= 0) {
            return false;
        }
        $beforeTs = (int) $beforeTs;
        $now = time();
        if ($beforeTs <= 0) {
            return $afterTs > ($now - 3600);
        }
        if (($afterTs - $beforeTs) >= 3600) {
            return true;
        }
        if ($beforeTs < ($now - 60) && $afterTs > ($now + 3600)) {
            return true;
        }
        return false;
    }

    public function findUserByUsername($username)
    {
        if (!$this->token && !$this->login()) {
            return null;
        }

        $username = (string) $username;
        $payload = array(
            'page' => 1,
            'count' => 50,
            'sortBy' => 'username',
            'direction' => 'asc',
            'search' => $username,
        );

        $rows = $this->normalizeUserList($this->decodeApiBody($this->post('index/user', $payload, true), false));
        $found = $this->matchUserRow($rows, $username);
        if ($found) {
            return $found;
        }

        $digits = preg_replace('/\D+/', '', $username);
        if ($digits !== '' && $digits !== $username) {
            $payload['search'] = $digits;
            $rows = $this->normalizeUserList($this->decodeApiBody($this->post('index/user', $payload, true), false));
            $found = $this->matchUserRow($rows, $username);
            if ($found) {
                return $found;
            }
        }

        return null;
    }

    private function normalizeUserList($rows, $depth = 0)
    {
        if ($depth > 6 || !is_array($rows) || isset($rows['__http_error']) || isset($rows['__exception'])
            || isset($rows['__auth_error']) || isset($rows['__curl_error'])) {
            return array();
        }
        if (isset($rows[0]) && is_array($rows[0])) {
            return $rows;
        }
        foreach (array('data', 'aaData', 'rows', 'users', 'online', 'online_users', 'onlineUsers', 'sessions', 'radacct', 'managers', 'agents', 'extensions', 'profiles', 'allowedExtensions', 'items', 'cards', 'pins', 'series', 'list', 'result', 'records') as $k) {
            if (isset($rows[$k]) && is_array($rows[$k])) {
                return $this->normalizeUserList($rows[$k], $depth + 1);
            }
        }
        if ($this->sasLooksLikeRecordRow($rows)) {
            return array($rows);
        }
        return array();
    }

    private function matchUserRow($rows, $username)
    {
        $want = strtolower(trim((string) $username));
        $wantDigits = preg_replace('/\D+/', '', $want);
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $u = isset($row['username']) ? strtolower(trim((string) $row['username'])) : '';
            if ($u === '') {
                continue;
            }
            if ($u === $want) {
                return $row;
            }
            $uDigits = preg_replace('/\D+/', '', $u);
            if ($wantDigits !== '' && $uDigits !== '' && $uDigits === $wantDigits) {
                return $row;
            }
        }
        return null;
    }

    private function parseApiResponse($response)
    {
        return $this->decodeApiBody($response, true);
    }

    private function decodeApiBody($response, $unwrapList)
    {
        if (is_array($response)) {
            if (isset($response['__http_error'])) {
                $body = isset($response['body']) ? $response['body'] : '';
                $decoded = is_string($body) ? json_decode($body, true) : null;
                if (is_array($decoded) && !empty($decoded['payload'])) {
                    try {
                        $decrypted = $this->aes->decrypt($decoded['payload'], $this->secretKey);
                        $inner = json_decode($decrypted, true);
                        if (is_array($inner) && isset($inner['message']) && (string) $inner['message'] !== '') {
                            $response['message'] = (string) $inner['message'];
                        }
                    } catch (Exception $e) {
                        // تجاهل
                    }
                } elseif (is_array($decoded) && isset($decoded['message']) && (string) $decoded['message'] !== '') {
                    $response['message'] = is_string($decoded['message'])
                        ? $decoded['message']
                        : json_encode($decoded['message']);
                }
                if (!isset($response['message']) || (string) $response['message'] === '') {
                    $st = isset($response['status']) ? (int) $response['status'] : 0;
                    $route = isset($response['route']) ? (string) $response['route'] : '';
                    $hint = 'HTTP ' . $st;
                    if ($route !== '') {
                        $hint .= ' (' . $route . ')';
                    }
                    if ($st === 403) {
                        if (strpos($route, 'series/changeOwner') === 0) {
                            $hint .= ' — حساب SAS هذا ما يقدر يغيّر مالك السلسلة';
                        } elseif (strpos($route, 'user/activate') === 0) {
                            $hint .= ' — لا يوجد صلاحية تفعيل في حساب SAS';
                        } elseif (strpos($route, 'extend') !== false || strpos($route, 'test') !== false) {
                            $hint .= ' — لا يوجد صلاحية تست في حساب SAS';
                        } else {
                            $hint .= ' — لا يوجد صلاحية في حساب SAS';
                        }
                    } elseif ($st === 404) {
                        $hint .= ' — المسار غير موجود';
                    } elseif ($st === 405) {
                        $hint .= ' — التمديد غير مسموح أو النقاط غير كافية';
                    } elseif ($st === 400 || $st === 422) {
                        $hint .= ' — طلب مرفوض (رصيد تست صفر أو بيانات ناقصة)';
                    }
                    $response['message'] = $hint;
                }
                return $response;
            }
            if (isset($response['__exception']) || isset($response['__auth_error']) || isset($response['__curl_error'])) {
                return $response;
            }
            $data = $response;
        } else {
            if (!is_string($response) || trim($response) === '') {
                return array();
            }
            $data = json_decode($response, true);
        }

        if (is_array($data) && !empty($data['payload'])) {
            try {
                $decrypted = $this->aes->decrypt($data['payload'], $this->secretKey);
                if ($decrypted !== false && $decrypted !== null) {
                    $decoded = json_decode($decrypted, true);
                    if (is_array($decoded)) {
                        $data = $decoded;
                    }
                }
            } catch (Exception $e) {
                return array(
                    '__decrypt_error' => true,
                    'message' => $e->getMessage(),
                );
            }
        }

        if (!is_array($data)) {
            return array();
        }

        if (isset($data['status']) && is_numeric($data['status']) && (int) $data['status'] !== 200) {
            return $data;
        }

        if (isset($data['success']) && ($data['success'] === false || $data['success'] === 0 || $data['success'] === '0')) {
            return $data;
        }

        if (!$unwrapList) {
            return $data;
        }

        if (isset($data['data']) && is_array($data['data'])) {
            return $data['data'];
        }
        if (isset($data['aaData']) && is_array($data['aaData'])) {
            return $data['aaData'];
        }
        if (isset($data['rows']) && is_array($data['rows'])) {
            return $data['rows'];
        }

        return $data;
    }

    /**
     * تفعيل كرت من بوابة المشترك (/user) ثم تسجيل الخروج.
     * @return array(bool ok, string message)
     */
    public function redeemSubscriberCard($pin)
    {
        $pin = trim((string) $pin);
        if ($pin === '' || $this->portal !== 'ucp') {
            return array(false, 'تعذر دخول بوابة المشترك');
        }
        if (!$this->login()) {
            return array(false, 'تعذر دخول بوابة المشترك');
        }
        $res = $this->decodeApiBody($this->post('redeem', array('pin' => $pin), true, 'POST'), false);
        $this->post('auth/logout', array(), true, 'POST');
        $this->token = '';
        $this->clearTokenCache();
        if ($this->isActivateOkStrict($res)) {
            return array(true, 'تم تفعيل الكرت من بوابة المشترك');
        }
        $msg = (is_array($res) && isset($res['message'])) ? trim((string) $res['message']) : '';
        if ($msg === '') {
            $msg = 'فشل تفعيل الكرت من بوابة المشترك';
        }
        return array(false, $msg);
    }
}
}
