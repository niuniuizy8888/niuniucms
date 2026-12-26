<?php
namespace App\Service\Account;

class UserAuthService
{
    /** 读取当前登录用户；会话 uid 为空时尝试 remember-me 令牌续登并轮换会话 ID 防会话固定 */
    public static function rest(): array
    {
        $uid = intval(_SESSION('uid'));
        if (empty($uid)) {
            $fromToken = self::tokenGet();
            if (!empty($fromToken)) {
                $_SESSION['uid'] = $fromToken;
                if (PHP_SESSION_ACTIVE === session_status()) {
                    @session_regenerate_id(true);
                }
                $uid = intval($fromToken);
            }
        }
        return \App\Service\Account\UserService::read($uid);
    }

    /** @return string|false 通过返回 uid 字符串，失败清除 Cookie 并返回 FALSE */
    public static function tokenGet()
    {
        $conf = _SERVER('conf');
        $rawCookie = _COOKIE(($conf['cookie_pre'] ?? '') . 'token');
        if (empty($rawCookie)) return FALSE;
        $_uid = self::tokenGetDo();
        empty($_uid) and self::tokenClear();
        return $_uid;
    }

    /**
     * 解密并校验免登录令牌（fail-closed）：强制 30 天服务端硬时效、密码指纹恒时比对与可选 IP/UA/单设备绑定。
     *
     * @return string|false
     */
    public static function tokenGetDo()
    {
        $conf = _SERVER('conf');         $ip = _SERVER('ip');         $useragent = _SERVER('useragent');         $time = _SERVER('time');
        $token = _COOKIE($conf['cookie_pre'] . 'token');
        if (empty($token)) return FALSE;
        $tokenkey = md5(xn_key());
        $s = xn_decrypt($token, $tokenkey);
        if (empty($s)) return FALSE;
        $arr = explode("\t", $s);
        if (count($arr) !== 5 && count($arr) !== 6) {
            // 兼容旧版空格分隔存量 token
            $arr = preg_split('/\s+/', trim($s));
        }
        if (count($arr) !== 5 && count($arr) !== 6) return FALSE;
        $_ip = $arr[0];
        $_time = $arr[1];
        $_uid = $arr[2];
        $_pwd = $arr[3];
        $ua_md5 = $arr[4];
        $_gen = count($arr) === 6 ? (string)$arr[5] : '';
        if (!ctype_digit((string)$_time) || $_time > $time || $time - $_time > 2592000) return FALSE;
        if (!empty($conf['login_ip']) && $ip != $_ip) return FALSE;
        if (!empty($conf['login_ua']) && !hash_equals(md5((string)$useragent), (string)$ua_md5)) return FALSE;
        $_user = \App\Service\Account\UserService::read($_uid);
        if (empty($_user)) return FALSE;
        if (!empty($conf['login_only']) && $_user['login_date'] != $_time) return FALSE;
        if (!hash_equals(md5((string)$_user['password']), (string)$_pwd)) return FALSE;
        $expectedGen = self::tokenGeneration(intval($_uid));
        if ($expectedGen === null) return FALSE;
        if ($expectedGen !== '' && !hash_equals($expectedGen, $_gen)) return FALSE;
        return $_uid;
    }

    /**
     * 读取用户免登录令牌的当前代数（空串表示尚未撤销过，兼容升级前的 5 段旧令牌；
     * 服务端存储异常时返回 null 以便调用方 fail-closed 拒绝自动续登）。
     */
    public static function tokenGeneration(int $uid): ?string
    {
        if ($uid <= 0) return '';
        $k = 'utok_gen_' . $uid;
        if (function_exists('cache_get')) {
            try {
                $cached = cache_get($k);
                if (is_string($cached)) return $cached;
            } catch (\Throwable $e) {}
        }
        try {
            $rows = \App\Repository\RepositoryFactory::table('kv', 'k')
                ->builder()
                ->select(array('k', 'v'))
                ->where('k', '=', $k)
                ->limit(1)
                ->get();
            if ($rows === false) {
                if (function_exists('xn_log')) xn_log('tokenGeneration query returned false uid=' . $uid, 'auth_error');
                return null;
            }
            $row = is_array($rows) && isset($rows[0]) ? $rows[0] : null;
            $val = '';
            if (is_array($row) && isset($row['v'])) {
                $decoded = xn_json_decode((string)$row['v']);
                $val = is_string($decoded) ? $decoded : (string)$row['v'];
            }
            if (function_exists('cache_set')) {
                try { cache_set($k, $val, 2592000); } catch (\Throwable $e) {}
            }
            return $val;
        } catch (\Throwable $e) {
            if (function_exists('xn_log')) xn_log('tokenGeneration read failed uid=' . $uid . ': ' . $e->getMessage(), 'auth_error');
            return null;
        }
    }

    /**
     * 服务端撤销指定用户的全部存量免登录令牌（登出/改密调用）：
     * 轮换随机代数并持久化到 kv 表 + 缓存，即使在同秒内立即重登也不会误伤新签发令牌。
     */
    public static function revokeTokens(int $uid): string
    {
        if ($uid <= 0) return '';
        $k = 'utok_gen_' . $uid;
        $gen = bin2hex(random_bytes(8));
        $persisted = false;
        try {
            $r = \App\Repository\RepositoryFactory::table('kv', 'k')->replace(array(
                'k' => $k,
                'v' => (string)xn_json_encode($gen),
            ));
            $persisted = ($r !== false);
        } catch (\Throwable $e) {
            if (function_exists('xn_log')) xn_log('revokeTokens persist failed uid=' . $uid . ': ' . $e->getMessage(), 'auth_error');
        }
        if ($persisted) {
            if (function_exists('cache_set')) {
                try { cache_set($k, $gen, 2592000); } catch (\Throwable $e) {}
            }
            return $gen;
        }
        if (function_exists('cache_delete')) {
            try { cache_delete($k); } catch (\Throwable $e) {}
        }
        return '';
    }

    public static function tokenSet($uid): string
    {
        $conf = _SERVER('conf');         $time = _SERVER('time');
        if (empty($uid)) return '';
        $token = self::tokenGen($uid);
        if ('' === $token) return '';
        $opt = \App\Service\Account\SessionService::cookieOptions($time + 2592000, is_array($conf) ? $conf : null);
        setcookie($conf['cookie_pre'] . 'token', $token, $opt);
        return $token;
    }

    public static function tokenClear(): void
    {
        $conf = _SERVER('conf');         $time = _SERVER('time');
        $opt = \App\Service\Account\SessionService::cookieOptions($time - 8640000, is_array($conf) ? $conf : null);
        setcookie($conf['cookie_pre'] . 'token', '', $opt);
        if (($opt['path'] ?? '') !== '/') {
            $rootOpt = $opt;
            $rootOpt['path'] = '/';
            setcookie($conf['cookie_pre'] . 'token', '', $rootOpt);
        }
    }

    public static function tokenGen($uid): string
    {
        $time = _SERVER('time');         $ip = _SERVER('ip');         $useragent = _SERVER('useragent');
        $gen = self::tokenGeneration(intval($uid));
        if ($gen === null) return '';
        $key = 'user_token_' . $uid . '_' . $gen;
        static $cache = array();
        if (isset($cache[$key])) return $cache[$key];
        $user = \App\Service\Account\UserService::read($uid);
        if (empty($user) || empty($user['password'])) return '';
        $pwd = md5($user['password']);
        $ua_md5 = md5((string)$useragent);
        $tokenkey = md5(xn_key());
        $cache[$key] = (string)xn_encrypt("$ip\t$time\t$uid\t$pwd\t$ua_md5\t$gen", $tokenkey);
        return $cache[$key];
    }

    public static function loginCheck(): void
    {
        global $user;
        if (empty($user) || empty($user['uid'])) {
            http_location(url('user-login'));
            exit;
        }
    }

    /** 清洗登录后回跳地址：仅放行同站非认证环路路径，否则回落站点根 */
    public static function httpReferer(): string
    {
        $conf = _SERVER('conf');
        $referer = (string)param('referer', '', FALSE);
        if ('' === $referer) {
            $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
        }
        $referer = str_replace('&amp;', '&', $referer);
        $referer = str_replace(array('\"', '"', "'", '<', '>', ' ', '*', "\t", "\r", "\n", "\0"), '', $referer);
        if (
            !self::refererIsSameSite($referer)
            || FALSE !== strpos($referer, url('user-login'))
            || FALSE !== strpos($referer, url('user-logout'))
            || FALSE !== strpos($referer, url('user-create'))
            || FALSE !== strpos($referer, url('user-setpw'))
            || FALSE !== strpos($referer, url('user-resetpw_complete'))
        ) {
            $referer = (is_string($conf['path'] ?? null) && str_starts_with($conf['path'], '/')) ? $conf['path'] : '/';
        }
        return $referer;
    }

    /** 仅放行单斜杠站内路径（排除 // 与 /\ 协议相对路径）或与 HTTP_HOST 完全一致的 http(s) 地址 */
    public static function refererIsSameSite($referer): bool
    {
        $referer = (string)$referer;
        if ('' === $referer) return FALSE;
        if (preg_match('#^/(?![/\\\\])[\w\-=/.%\#?&]*$#', $referer)) return TRUE;
        if (!preg_match('#^https?://([\w\-.]+(?::\d{1,5})?)(?:/[\w\-=/.%\#?&]*)?$#i', $referer, $m)) return FALSE;
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ('' === $host) return FALSE;
        if (function_exists('http_host_allowed') && !http_host_allowed($host)) return FALSE;
        return strtolower($m[1]) === $host;
    }
}
