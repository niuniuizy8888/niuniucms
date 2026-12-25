<?php
/**
 * NiuNiuCMS 历史缺陷与隐藏前提属性测试套件（Property-Based Self-Test）
 *
 * 覆盖全仓 49 次提交、3 轮深度代码审查以及 H1~H17 隐藏前提审计中的每一类历史缺陷：
 * 确定性伪随机生成（默认每属性 100 组随机/边界样本，共 16 类属性 ~1,800+ 次断言），
 * 任意失败均打印可复现 `--seed=N` 与精确反例输入；纯离线运行，无需数据库。
 *
 * 用法：
 *   php tools/property_selftest.php
 *   php tools/property_selftest.php --seed=12345 --trials=200 --verbose
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$ROOT = dirname(__DIR__);
$seed = 20261211;
$trials = 100;
$verbose = false;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--seed=')) $seed = max(1, (int)substr($arg, 7));
    elseif (str_starts_with($arg, '--trials=')) $trials = max(10, (int)substr($arg, 9));
    elseif ($arg === '--verbose' || $arg === '-v') $verbose = true;
}

// ---------- 最小离线引导（零 DB 依赖） ----------
define('APP_PATH', $ROOT . DIRECTORY_SEPARATOR);
define('CORE_PATH', $ROOT . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR);
define('DEBUG', 0);
define('IN_CMD', true);
define('SKIP_ROUTE', true);
define('NIUNIUCMS_ROOT', $ROOT);

$conf = include $ROOT . '/core/config/config.default.php';
$conf['auth_key'] = str_repeat('a1b2c3d4', 8);
$conf['site_host'] = 'site.example.com';
$conf['allowed_hosts'] = 'site.example.com,cdn.example.com';
$conf['url_rewrite_on'] = 0;
$conf['path'] = './';
$conf['route'] = array('play' => 'plays', 'list' => 'lists', 'cate' => 'cates', 'type' => 'types', 'vod' => 'vods', 'art' => 'arts', 'search' => 'search');
$conf['vodplayer'] = array('mockm3u8' => array('status' => '1', 'from' => 'mockm3u8', 'show' => '测试源', 'parse' => '', 'sort' => 100));
$conf['tag_num'] = 5;
$_SERVER['conf'] = $conf;
$_SERVER['time'] = time();
$_SERVER['HTTP_HOST'] = 'site.example.com';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$GLOBALS['conf'] = $conf;
$GLOBALS['time'] = $_SERVER['time'];
$GLOBALS['gid'] = 0;
$GLOBALS['uid'] = 0;
$GLOBALS['catelist'] = array();
$GLOBALS['catelist_show'] = array();

require_once $ROOT . '/core/App.php';
App::set('conf', $conf);
App::set('time', $_SERVER['time']);

spl_autoload_register(static function ($class) use ($ROOT) {
    if (str_starts_with($class, 'App\\')) {
        $f = $ROOT . '/core/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($f)) require_once $f;
    } elseif (str_starts_with($class, 'Psr\\')) {
        $f = $ROOT . '/core/psr/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($f)) require_once $f;
    }
});

// 加载纯函数层 + 缓存接口 + QueryBuilder（全部无 DB 副作用）
foreach (array(
    'core/paths.php',
    'core/func/globals.php',
    'core/func/polyfill.php',
    'core/func/array.php',
    'core/func/validate.php',
    'core/func/security.php',
    'core/func/ip.php',
    'core/func/http.php',
    'core/func/url.php',
    'core/func/param.php',
    'core/func/misc.php',
    'core/func/static.php',
    'core/lib/encrypt.php',
    'core/lib/core.php',
    'core/cache/CacheInterface.php',
    'core/cache/StaticCache.php',
    'core/cache/MultiLayerCache.php',
    'core/cache/cache.php',
    'core/db/PdoDriver.php',
    'core/db/QueryBuilder.php',
    'core/model/phpanalysis.php',
    'core/model/phpanalys.php',
) as $rel) {
    require_once $ROOT . '/' . $rel;
}

// 绑定纯内存 MultiLayerCache（无 Redis/MySQL）+ 离线 user_read 桩（供 bull_token 密码指纹属性测试）
$GLOBALS['g_multi_cache'] = new MultiLayerCache(array(array('driver' => 'static')));
if (!function_exists('user_read')) {
    function user_read($uid) {
        return array('uid' => (int)$uid, 'password' => 'pwd_hash_' . (int)$uid);
    }
}

// ---------- 确定性伪随机生成器（xorshift64） ----------
class PropRng
{
    private int $state;

    public function __construct(int $seed)
    {
        $this->state = $seed !== 0 ? $seed : 88172645463325252;
    }

    public function nextInt(): int
    {
        $x = $this->state;
        $x ^= ($x << 13);
        $x ^= (($x >> 7) & 0x01FFFFFFFFFFFFFF);
        $x ^= ($x << 17);
        $this->state = $x;
        return $x & 0x7FFFFFFF;
    }

    public function range(int $min, int $max): int
    {
        if ($max <= $min) return $min;
        return $min + ($this->nextInt() % ($max - $min + 1));
    }

    public function pick(array $items)
    {
        return $items[$this->range(0, count($items) - 1)];
    }

    public function bool(): bool
    {
        return ($this->nextInt() & 1) === 1;
    }

    public function str(int $minLen, int $maxLen, string $alphabet): string
    {
        $len = $this->range($minLen, $maxLen);
        $maxIdx = strlen($alphabet) - 1;
        $out = '';
        for ($i = 0; $i < $len; $i++) {
            $out .= $alphabet[$this->range(0, $maxIdx)];
        }
        return $out;
    }

    public function utf8Chunks(int $minChunks, int $maxChunks, array $pool): string
    {
        $n = $this->range($minChunks, $maxChunks);
        $out = '';
        for ($i = 0; $i < $n; $i++) $out .= $this->pick($pool);
        return $out;
    }
}

$rng = new PropRng($seed);
$totalProps = 0;
$passedProps = 0;
$totalAssertions = 0;
$failures = array();

function runProperty(string $id, string $title, int $n, callable $body): void
{
    global $totalProps, $passedProps, $totalAssertions, $failures, $rng, $seed, $verbose;
    $totalProps++;
    $ok = true;
    for ($t = 1; $t <= $n; $t++) {
        try {
            $body($rng, $t);
            $totalAssertions++;
        } catch (\Throwable $e) {
            $ok = false;
            $failures[] = sprintf("[%s] %s FAILED at trial #%d (repro: php tools/property_selftest.php --seed=%d): %s", $id, $title, $t, $seed, $e->getMessage());
            break;
        }
    }
    if ($ok) {
        $passedProps++;
        echo sprintf("  [PASS] %-4s %-56s (%d trials)\n", $id, $title, $n);
    } else {
        echo sprintf("  [FAIL] %-4s %-56s\n", $id, $title);
    }
}

function propAssert(bool $cond, string $msg): void
{
    if (!$cond) throw new \RuntimeException($msg);
}

echo sprintf("=== NiuNiuCMS Property-Based Self-Test (seed=%d, base_trials=%d) ===\n", $seed, $trials);

// =========================================================================
// P1: 模板词法安全扫描（防模板沙箱逃逸 / 反引号 / 动态函数 / 注释走私）
// =========================================================================
runProperty('P1', 'LexicalSafetyService rejects obfuscated dangerous PHP & allows benign expr', $trials, static function (PropRng $r, int $t) {
    $dangerFns = array('eval', 'system', 'exec', 'passthru', 'shell_exec', 'proc_open', 'popen', 'assert', 'call_user_func', 'call_user_func_array', 'file_put_contents', 'unlink', 'include', 'require', 'include_once', 'require_once', 'create_function', 'preg_replace');
    $fn = $r->pick($dangerFns);
    // 随机大小写 + 空白/注释混淆
    $obf = '';
    for ($i = 0; $i < strlen($fn); $i++) {
        $obf .= $r->bool() ? strtoupper($fn[$i]) : strtolower($fn[$i]);
    }
    $gap = $r->pick(array('', ' ', "\t", '/*x*/', "\n "));
    $kind = $r->range(0, 3);
    if ($kind === 0) {
        $bad = $obf . $gap . '("id")';
    } elseif ($kind === 1) {
        $bad = '`' . $r->str(2, 6, 'abcdef') . '`';
    } elseif ($kind === 2) {
        $bad = '$_' . $r->str(2, 5, 'abc') . '(' . $r->pick(array('$x', '"ls"')) . ')';
    } else {
        $bad = '($_GET["a"])("id")';
    }
    $errs = \App\Service\System\LexicalSafetyService::scanExpression($bad, true);
    propAssert(!empty($errs), "Dangerous expr escaped scanExpression: {$bad}");

    // 未登记变量根 / 超全局 / 机密键也必须被拦截
    $secretBad = $r->pick(array('$_GET["x"]', '$GLOBALS["conf"]', '$conf["auth_key"]', '$conf["db"]', '$password', '$v_' . $r->str(4, 6, 'abcdef')));
    $secretErrs = \App\Service\System\LexicalSafetyService::scanExpression($secretBad, true);
    propAssert(!empty($secretErrs), "Disallowed root/secret escaped scanExpression: {$secretBad}");

    // 合法白名单变量根 + 白名单函数应放行
    $var = $r->pick(array('$video', '$cate', '$v', '$item', '$page'));
    $benign = $r->pick(array(
        $var,
        $var . "['name']",
        'intval(' . $var . ')',
        'count(' . $var . ') > 0',
        "isset(" . $var . "['url']) ? " . $var . "['url'] : ''",
    ));
    $okErrs = \App\Service\System\LexicalSafetyService::scanExpression($benign, true);
    propAssert(empty($okErrs), "Benign expr rejected: {$benign} => " . json_encode($okErrs, JSON_UNESCAPED_UNICODE));
});

// =========================================================================
// P2: 搜索关键词解码与 XSS 边界（单/双/三层编码、数组参数、无双转义）
// =========================================================================
runProperty('P2', 'SearchService::resolveKeyword neutralizes XSS & array params without double-escaping', $trials, static function (PropRng $r, int $t) {
    $backupGet = $_GET;
    $backupReq = $_REQUEST;
    try {
        if ($t % 5 === 0) {
            // 恶意数组参数 ?keyword[]=evil
            $_GET['keyword'] = $_REQUEST['keyword'] = array('<script>alert(1)</script>');
            $kw = \App\Service\Front\SearchService::resolveKeyword();
            propAssert(is_string($kw) && $kw === '', "Array keyword did not normalize to '': " . var_export($kw, true));
            return;
        }
        $pool = array('<script>', '</script>', '<img onerror=alert(1)>', '"', "'", '&', '星际', '复仇者', '2026', ' ', "\0", 'a&b');
        $raw = $r->utf8Chunks(2, 6, $pool);
        $layers = $r->range(0, 3);
        $enc = $raw;
        for ($l = 0; $l < $layers; $l++) $enc = rawurlencode($enc);
        $_GET = array('keyword' => $enc);
        $_REQUEST = array('keyword' => $enc);
        $out = \App\Service\Front\SearchService::resolveKeyword();
        propAssert(is_string($out), 'resolveKeyword must return string');
        propAssert(!str_contains($out, '<') && !str_contains($out, '>') && !str_contains($out, '"') && !str_contains($out, "'") && !str_contains($out, "\0"),
            "Raw HTML metachar leaked in resolveKeyword({$enc}) => {$out}");

        // 纯中文关键词无额外编码
        $cn = $r->utf8Chunks(2, 4, array('星际', '穿越', '功夫', '英雄', '神话'));
        $_GET = $_REQUEST = array('keyword' => rawurlencode($cn));
        $cnOut = \App\Service\Front\SearchService::resolveKeyword();
        propAssert($cnOut === $cn, "Clean CJK keyword altered: in={$cn} out={$cnOut}");
    } finally {
        $_GET = $backupGet;
        $_REQUEST = $backupReq;
    }
});

// =========================================================================
// P3: 开放重定向与同站 Referer 校验（协议相对、反斜杠、userinfo、CRLF）
// =========================================================================
runProperty('P3', 'UserAuthService::refererIsSameSite & UrlSafetyService::isExternal block open redirects', $trials, static function (PropRng $r, int $t) {
    $_SERVER['HTTP_HOST'] = 'site.example.com';
    $evilHost = $r->str(3, 8, 'abcdefghijklmnopqrstuvwxyz') . '.evil.test';
    $badUrl = $r->pick(array(
        '//' . $evilHost . '/path',
        '/\\' . $evilHost,
        '\\\\' . $evilHost,
        '///' . $evilHost,
        'http://site.example.com.' . $evilHost . '/',
        'https://site.example.com@' . $evilHost . '/login',
        'https://' . $evilHost . '\\@site.example.com/pwn',
        'https:/\\' . $evilHost . '/pwn',
        'http:' . $evilHost . '/pwn',
        "http://site.example.com/\r\nLocation: http://{$evilHost}",
        'javascript://site.example.com/%0aalert(1)',
        'data:text/html,<script>alert(1)</script>',
        'http://' . $evilHost . '/?next=http://site.example.com',
    ));
    propAssert(!\App\Service\Account\UserAuthService::refererIsSameSite($badUrl), "refererIsSameSite allowed evil URL: {$badUrl}");
    // 同步校验 UrlSafetyService::isExternal 与 http_referer 阻断反斜杠 userinfo 与无 // 畸形 scheme
    propAssert(\App\Service\System\UrlSafetyService::isExternal('https://' . $evilHost . '\\@site.example.com/pwn') === true, 'isExternal missed backslash-userinfo bypass');
    propAssert(\App\Service\System\UrlSafetyService::isExternal('https:/\\' . $evilHost . '/pwn') === true, 'isExternal missed malformed scheme backslash bypass');
    propAssert(\App\Service\System\UrlSafetyService::isExternal('http:' . $evilHost . '/pwn') === true, 'isExternal missed schemeless-slash bypass');
    $_GET['referer'] = $_REQUEST['referer'] = 'https://' . $evilHost . '\\@site.example.com/pwn';
    propAssert(http_referer() === './', 'http_referer allowed backslash-userinfo bypass');
    unset($_GET['referer'], $_REQUEST['referer']);

    $isHttps = $r->bool();
    if ($isHttps) $_SERVER['HTTPS'] = 'on'; else unset($_SERVER['HTTPS']);
    $goodPath = '/' . $r->str(1, 10, 'abcdef0123_-') . '.html?p=' . $r->range(1, 99);
    $goodUrl = ($isHttps ? 'https://' : 'http://') . 'site.example.com' . $goodPath;
    propAssert(\App\Service\Account\UserAuthService::refererIsSameSite($goodUrl), "refererIsSameSite rejected valid same-site URL: {$goodUrl}");
    propAssert(!\App\Service\System\UrlSafetyService::isExternal($goodUrl), "isExternal flagged same-site URL as external: {$goodUrl}");
    propAssert(\App\Service\System\UrlSafetyService::isExternal('https://' . $evilHost . '/x'), "isExternal missed external host: {$evilHost}");
    unset($_SERVER['HTTPS']);
});

// =========================================================================
// P4: SSRF 出站 IP / CIDR 守卫（私网/回环/CGNAT/链路本地/IPv6 映射）
// =========================================================================
runProperty('P4', 'outbound_ipv4_safe & outbound_ipv6_safe block all private/internal/mapped ranges', $trials, static function (PropRng $r, int $t) {
    $a = $r->range(0, 255); $b = $r->range(0, 255); $c = $r->range(0, 255);
    $privateV4 = $r->pick(array(
        "127.{$a}.{$b}.{$c}",
        "10.{$a}.{$b}.{$c}",
        '172.' . $r->range(16, 31) . ".{$b}.{$c}",
        "192.168.{$b}.{$c}",
        "192.0.0.{$c}",
        "169.254.{$b}.{$c}",
        '100.' . $r->range(64, 127) . ".{$b}.{$c}",
        "0.{$a}.{$b}.{$c}",
        '224.' . $r->range(0, 255) . ".{$b}.{$c}",
        '240.' . $r->range(0, 255) . ".{$b}.{$c}",
    ));
    propAssert(!outbound_ipv4_safe($privateV4), "Private IPv4 bypassed SSRF guard: {$privateV4}");

    // IPv6 内部 + IPv4 映射地址
    $privateV6 = $r->pick(array(
        '::1',
        '::',
        '::ffff:' . $privateV4,
        sprintf('fc%02x:%x::1', $r->range(0, 255), $r->range(1, 65535)),
        sprintf('fd%02x:%x::1', $r->range(0, 255), $r->range(1, 65535)),
        sprintf('fe80::%x:%x', $r->range(1, 65535), $r->range(1, 65535)),
        sprintf('ff02::%x', $r->range(1, 65535)),
    ));
    propAssert(!outbound_ipv6_safe($privateV6), "Private/mapped IPv6 bypassed SSRF guard: {$privateV6}");

    // 真实公网 IPv4（如 1.x / 8.x / 93.x）必须放行
    $pubLead = $r->pick(array(1, 8, 23, 45, 93, 104, 151, 203));
    $pubV4 = "{$pubLead}." . $r->range(1, 254) . '.' . $r->range(1, 254) . '.' . $r->range(1, 254);
    propAssert(outbound_ipv4_safe($pubV4), "Public IPv4 falsely blocked: {$pubV4}");
});

// =========================================================================
// P5: Cloudflare / CDN 网段与双栈子网绑定 + 伪造头拒绝
// =========================================================================
runProperty('P5', 'ip_bind_subnet dual-stack /24 & /64 equivalence + forged header rejection from untrusted peer', $trials, static function (PropRng $r, int $t) {
    // IPv4 /24 同网段一致、跨网段不同
    $o1 = $r->range(1, 223); $o2 = $r->range(0, 255); $o3 = $r->range(0, 254);
    $v4a = "{$o1}.{$o2}.{$o3}." . $r->range(1, 120);
    $v4b = "{$o1}.{$o2}.{$o3}." . $r->range(121, 254);
    $v4c = "{$o1}.{$o2}." . ($o3 + 1) . '.10';
    propAssert(ip_bind_subnet($v4a, false) === ip_bind_subnet($v4b, false), "Same /24 differed: {$v4a} vs {$v4b}");
    propAssert(ip_bind_subnet($v4a, false) !== ip_bind_subnet($v4c, false), "Different /24 collided: {$v4a} vs {$v4c}");
    propAssert(ip_bind_subnet($v4a, true) !== ip_bind_subnet($v4b, true), "Exact mode collapsed distinct IPs: {$v4a} vs {$v4b}");

    // IPv6 /64 同前缀一致、跨前缀不同
    $p1 = dechex($r->range(0x2001, 0x2fff));
    $p2 = dechex($r->range(1, 0xfffe));
    $p3 = dechex($r->range(1, 0xfffe));
    $p4 = dechex($r->range(1, 0xfffe));
    $v6a = "{$p1}:{$p2}:{$p3}:{$p4}::" . dechex($r->range(1, 0x7fff));
    $v6b = "{$p1}:{$p2}:{$p3}:{$p4}:" . dechex($r->range(1, 0xffff)) . '::' . dechex($r->range(0x8000, 0xffff));
    $v6c = "{$p1}:{$p2}:{$p3}:" . dechex(hexdec($p4) + 1) . '::1';
    propAssert(ip_bind_subnet($v6a, false) === ip_bind_subnet($v6b, false), "Same /64 differed: {$v6a} vs {$v6b}");
    propAssert(ip_bind_subnet($v6a, false) !== ip_bind_subnet($v6c, false), "Different /64 collided: {$v6a} vs {$v6c}");

    // 非受信 REMOTE_ADDR 伪造 CF-Connecting-IP / X-Forwarded-For 必须被忽略
    $untrustedPeer = '203.0.113.' . $r->range(1, 254);
    $spoofed = '8.8.' . $r->range(1, 254) . '.' . $r->range(1, 254);
    $bk = array($_SERVER['REMOTE_ADDR'] ?? null, $_SERVER['HTTP_CF_CONNECTING_IP'] ?? null, $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null);
    $_SERVER['REMOTE_ADDR'] = $untrustedPeer;
    $_SERVER['HTTP_CF_CONNECTING_IP'] = $spoofed;
    $_SERVER['HTTP_X_FORWARDED_FOR'] = $spoofed;
    $_SERVER['conf']['cdn_on'] = 1;
    $_SERVER['conf']['trusted_proxies'] = '';
    try {
        $got = ip();
        propAssert($got === $untrustedPeer, "Untrusted peer spoofed IP via headers: got={$got}, peer={$untrustedPeer}");
    } finally {
        $_SERVER['REMOTE_ADDR'] = $bk[0];
        if ($bk[1] === null) unset($_SERVER['HTTP_CF_CONNECTING_IP']); else $_SERVER['HTTP_CF_CONNECTING_IP'] = $bk[1];
        if ($bk[2] === null) unset($_SERVER['HTTP_X_FORWARDED_FOR']); else $_SERVER['HTTP_X_FORWARDED_FOR'] = $bk[2];
    }
});

// =========================================================================
// P6: IPv6 128 位双向无损转换 + 越界防护（H1 / H1b）
// =========================================================================
runProperty('P6', 'ip2long_v6 <-> long2ip_v6 bijection + overflow/malformed safety (H1)', $trials, static function (PropRng $r, int $t) {
    $groups = array();
    for ($g = 0; $g < 8; $g++) $groups[] = dechex($r->bool() ? 0 : $r->range(0, 0xffff));
    $raw = implode(':', $groups);
    $canon = (string)inet_ntop(inet_pton($raw));
    $dec = ip2long_v6($canon);
    $back = long2ip_v6($dec);
    propAssert($back === $canon, "IPv6 round-trip failed: canon={$canon} -> dec={$dec} -> back={$back}");

    // 越界(>2^128-1) / 负数 / 垃圾串必须安全返回 0.0.0.0，绝不抛错或伪造 IPv6
    $junk = $r->pick(array(
        '340282366920938463463374607431768211456', // 2^128 刚好越界
        str_repeat('9', $r->range(40, 60)),
        '-' . $r->range(1, 999999),
        'not_a_number_' . $r->str(2, 5, 'xyz'),
    ));
    $safe = long2ip_v6($junk);
    propAssert($safe === '0.0.0.0', "Overflow/junk input fabricated IP: in={$junk} => {$safe}");
});

// =========================================================================
// P7: CSRF 令牌环跨场景/跨用户/单字节篡改隔离
// =========================================================================
runProperty('P7', 'bull_token_set/verify isolates uid, scene, and rejects single-byte mutations', $trials, static function (PropRng $r, int $t) {
    $_SESSION = array();
    $uid = $r->range(1, 9999);
    $scene = 'sc_' . $r->str(3, 8, 'abcdef0123');
    $otherScene = 'sc_other_' . $r->str(3, 6, 'xyz');
    $tok = bull_token_set($uid, $scene);
    propAssert(is_string($tok) && strlen($tok) >= 16, 'Token too short');
    propAssert(bull_token_verify($uid, $tok, $scene), "Valid token failed verification (uid={$uid}, scene={$scene})");
    propAssert(!bull_token_verify($uid + 1, $tok, $scene), "Token accepted wrong uid!");
    propAssert(!bull_token_verify($uid, $tok, $otherScene), "Token accepted wrong scene!");
    // 单字节翻转篡改
    $pos = $r->range(0, strlen($tok) - 1);
    $mut = $tok;
    $mut[$pos] = ($mut[$pos] === 'a') ? 'b' : 'a';
    propAssert(!bull_token_verify($uid, $mut, $scene), "Mutated token accepted: {$mut}");
});

// =========================================================================
// P8: Session 序列化往返 + unset 键绝不复活
// =========================================================================
runProperty('P8', 'SessionService::parseSessionData/buildSessionData lossless round-trip & unset safety', $trials, static function (PropRng $r, int $t) {
    $data = array();
    $keys = array('uid', 'admin_token', 'k_' . $r->str(2, 5, 'abc'), 'utf8_key');
    foreach ($keys as $k) {
        $kind = $r->range(0, 5);
        if ($kind === 0) $data[$k] = $r->range(-1000, 100000);
        elseif ($kind === 1) $data[$k] = $r->bool();
        elseif ($kind === 2) $data[$k] = $r->utf8Chunks(1, 4, array('a|b', 'x;y', '"q"', '中文', '', 'hello'));
        elseif ($kind === 3) $data[$k] = array('sub' => $r->str(1, 6, 'abc|;"'), 'n' => $r->range(0, 99));
        elseif ($kind === 4) $data[$k] = null;
        else $data[$k] = '';
    }
    $encoded = \App\Service\Account\SessionService::buildSessionData($data);
    $decoded = \App\Service\Account\SessionService::parseSessionData($encoded);
    propAssert($decoded === $data, 'Session round-trip mismatch: ' . json_encode($data) . ' vs ' . json_encode($decoded));

    // 删除键后重新序列化不得复活
    unset($data['admin_token']);
    $decoded2 = \App\Service\Account\SessionService::parseSessionData(\App\Service\Account\SessionService::buildSessionData($data));
    propAssert(!array_key_exists('admin_token', $decoded2), 'Unset session key resurrected!');
});

// =========================================================================
// P9: VideoService::fitText 列宽截断 & 无残缺 HTML 实体（H8）
// =========================================================================
runProperty('P9', 'VideoService::fitText enforces max UTF-8 length & never leaves broken HTML entity (H8)', $trials * 2, static function (PropRng $r, int $t) {
    $pool = array('"', "'", '&', '<', '>', '星际', '英雄传', '🎬', 'A', ' ', '&amp;', '测试');
    $raw = $r->utf8Chunks(15, 90, $pool);
    $escaped = htmlspecialchars($raw, ENT_QUOTES, 'UTF-8');
    $max = $r->range(10, 255);
    $fit = \App\Service\Content\VideoService::fitText($escaped, $max);
    propAssert(mb_check_encoding($fit, 'UTF-8'), "Invalid UTF-8 after fitText(max={$max})");
    propAssert(mb_strlen($fit, 'UTF-8') <= $max, "fitText exceeded max={$max}: len=" . mb_strlen($fit, 'UTF-8'));
    propAssert(!preg_match('/&#?[A-Za-z0-9]{1,8}$/', $fit), "fitText left broken trailing HTML entity: tail=" . substr($fit, -16));
});

// =========================================================================
// P10: 播放地址解析与协议闸（集名含 '$' 保真 + 拦截 javascript:/data:）（H9）
// =========================================================================
runProperty('P10', 'VideoService::playData preserves "$" in episode titles & strips quotes/dangerous chars (H9)', $trials, static function (PropRng $r, int $t) {
    $title1 = '第1集$' . $r->range(10, 999) . '元特辑';
    $url1 = 'https://cdn.example.com/hls/' . $r->str(4, 10, 'abcdef0123') . '/index.m3u8';
    $title2 = '第2集';
    $url2 = 'http://cdn2.example.com/v.mp4?k=' . $r->str(3, 6, 'abcdef') . '&t=$1';
    $playStr = $title1 . '$' . $url1 . '#' . $title2 . '$' . $url2;
    $pd = \App\Service\Content\VideoService::playData('mockm3u8', $playStr, 'al1', 1);
    $info = $pd[0]['info'] ?? array();
    propAssert(count($info) === 2, 'Expected 2 episodes, got ' . count($info));
    propAssert($info[0]['name'] === htmlspecialchars($title1, ENT_QUOTES, 'UTF-8') && $info[0]['play_url'] === $url1,
        'Title with $ broken: ' . json_encode($info[0], JSON_UNESCAPED_UNICODE));
    propAssert($info[1]['name'] === $title2 && $info[1]['play_url'] === $url2,
        'URL with $ broken: ' . json_encode($info[1], JSON_UNESCAPED_UNICODE));

    // xn_url_strip 必须剥除引号/尖括号/控制字符，防 iframe src 属性逃逸
    $dirty = 'https://cdn.example.com/' . $r->pick(array('"><script>', "' onclick=1", "\r\nEvil", '<svg>'));
    $clean = xn_url_strip($dirty);
    propAssert(!preg_match('/["\'<>\x00-\x1F\x7F]/', $clean), "xn_url_strip leaked dangerous char: {$clean}");
});

// =========================================================================
// P11: 富文本 XSS 消毒（xn_html_safe）
// =========================================================================
runProperty('P11', 'xn_html_safe strips script/event handlers/javascript:/iframe across randomized XSS payloads', $trials, static function (PropRng $r, int $t) {
    $ev = $r->pick(array('onerror', 'onload', 'onclick', 'onmouseover', 'onfocus'));
    $tag = $r->pick(array('SCRIPT', 'ScRiPt', 'script', 'iframe', 'object', 'embed'));
    $payload = $r->pick(array(
        "<{$tag}>alert(1)</{$tag}>",
        "<img src=x {$ev}=alert(1)>",
        "<svg {$ev}=\"alert(1)\">",
        "<a href=\"java\tscript:alert(1)\">click</a>",
        '<a href="javascript:alert(1)">click</a>',
        '<a href="vbscript:msgbox(1)">x</a>',
        '<div style="width:expression(alert(1))">hi</div>',
        '<p>安全段落' . $r->range(1, 99) . '</p>',
    ));
    $safe = xn_html_safe($payload);
    propAssert(!preg_match('#<\s*(script|iframe|object|embed)\b#i', $safe), "Dangerous tag survived xn_html_safe: {$payload} => {$safe}");
    propAssert(!preg_match('#\bon[a-z]+\s*=#i', $safe), "Event handler survived xn_html_safe: {$payload} => {$safe}");
    propAssert(!preg_match('#(?:java|vb)script\s*:#i', preg_replace('/[\x00-\x20]/', '', $safe)), "JS/VB scheme survived xn_html_safe: {$payload} => {$safe}");
});

// =========================================================================
// P12: QueryBuilder 操作符/列名防注入与 bulkUpdate 参数对齐（H15）
// =========================================================================
runProperty('P12', 'QueryBuilder rejects invalid columns/operators (H15) & aligns bulkUpdate params', $trials, static function (PropRng $r, int $t) {
    $dummyDb = new PdoDriver(array('type' => 'mysql', 'master' => array('tablepre' => 'nncms_')));
    // 1. 非法操作符必须抛 InvalidArgumentException（不再静默降级为 '='）
    $badOp = $r->pick(array('NOT_IN', 'ILIKE', 'REGEXP', 'OR 1=1', '= 1; DROP TABLE', '!= 0 --', 'MATCH'));
    $threw = false;
    try {
        (new QueryBuilder($dummyDb, 'nncms_vod'))->where('cid', $badOp, 1);
    } catch (\InvalidArgumentException $e) {
        $threw = true;
    }
    propAssert($threw, "QueryBuilder::where silently accepted invalid operator: {$badOp}");

    // 2. 非法列名必须抛 InvalidArgumentException
    $badCol = $r->pick(array('cid;DROP', '1=1', 'a`b', 'vid OR 1', 'name--', ''));
    $threwCol = false;
    try {
        (new QueryBuilder($dummyDb, 'nncms_vod'))->where($badCol, '=', 1);
    } catch (\InvalidArgumentException $e) {
        $threwCol = true;
    }
    propAssert($threwCol, "QueryBuilder::where silently accepted invalid column: {$badCol}");

    // 3. 合法条件 + IN 参数数量与 '?' 占位符严格一致
    $qb = (new QueryBuilder($dummyDb, 'nncms_vod'))
        ->select(array('vid', 'name'))
        ->where('status', '=', 0)
        ->whereIn('cid', array($r->range(1, 5), $r->range(6, 10), $r->range(11, 20)))
        ->orderBy('vid', 'DESC')
        ->limit(20, $r->range(0, 500));
    $sql = $qb->toSql();
    $params = $qb->getParams();
    propAssert(substr_count($sql, '?') === count($params), "SQL placeholder count != params count: {$sql}");
});

// =========================================================================
// P13: CateService 树构造新鲜度 & deleteCache 连续失效（H2 / H3 / H17）
// =========================================================================
runProperty('P13', 'CateService::categoryTree/categoryList always reflect current input & deleteCache resets cleanly (H2/H3)', $trials, static function (PropRng $r, int $t) {
    $nParents = $r->range(1, 4);
    $list = array();
    $cid = 100 * $t;
    $pIds = array();
    for ($p = 0; $p < $nParents; $p++) {
        $cid++;
        $pIds[] = $cid;
        $list[$cid] = array('cid' => $cid, 'cup' => 0, 'name' => 'P' . $cid, 'type' => 1, 'model' => 0, 'category' => 1, 'display' => 1, 'rank' => $r->range(1, 100));
    }
    $nKids = $r->range(1, 6);
    for ($k = 0; $k < $nKids; $k++) {
        $cid++;
        $parent = $r->pick($pIds);
        $list[$cid] = array('cid' => $cid, 'cup' => $parent, 'name' => 'K' . $cid, 'type' => 1, 'model' => 0, 'category' => 0, 'display' => $r->range(0, 1), 'rank' => $r->range(1, 100));
    }
    $tree = \App\Service\Content\CateService::categoryTree($list);
    propAssert(is_array($tree) && count($tree) === $nParents, "categoryTree stale or wrong root count: expected {$nParents}, got " . count((array)$tree));
    foreach ($pIds as $pid) {
        propAssert(isset($tree[$pid]), "categoryTree missed freshly passed parent cid={$pid}");
    }
    // 连续两次 deleteCache 都必须真正删除 catelist（无一次性 static $deleted 陷阱）
    cache_set('catelist', array('stale' => $t), 60);
    \App\Service\Content\CateService::deleteCache();
    propAssert(cache_get('catelist') === null, "deleteCache() failed to clear catelist on trial #{$t}");
});

// =========================================================================
// P14: MultiLayerCache 假值保真、长键与 deleteMultiple 批量清除（H6 / H7）
// =========================================================================
runProperty('P14', 'MultiLayerCache preserves falsy values (false/0/""/[]) & deleteMultiple clears all keys (H6)', $trials, static function (PropRng $r, int $t) {
    $mc = $GLOBALS['g_multi_cache'];
    $prefix = 'p14_' . $t . '_' . str_repeat('x', $r->range(0, 45));
    $cases = array(
        $prefix . '_false' => false,
        $prefix . '_zero'  => 0,
        $prefix . '_empty' => '',
        $prefix . '_arr'   => array(),
        $prefix . '_deep'  => array('a' => $r->range(1, 999), 'b' => array(false, '', 0)),
    );
    foreach ($cases as $k => $v) {
        propAssert($mc->set($k, $v, 60) === true, "set failed for {$k}");
        $got = $mc->get($k);
        propAssert($got === $v, "Value corrupted for {$k}: want=" . var_export($v, true) . " got=" . var_export($got, true));
    }
    $mc->deleteMultiple(array_keys($cases));
    foreach (array_keys($cases) as $k) {
        propAssert($mc->get($k) === null, "Key survived deleteMultiple: {$k}");
    }
});

// =========================================================================
// P15: get_tag() 显式 $num 上限 & Emoji/非法 UTF-8 安全（H14）
// =========================================================================
runProperty('P15', 'get_tag($text, $num) honors explicit $num cap & survives Emoji/invalid UTF-8 (H14)', min(50, $trials), static function (PropRng $r, int $t) {
    $words = array('星际', '风暴', '复仇', '英雄', '神话', '都市', '谍战', '古装', '武侠', '悬疑', '科幻', '冒险', '喜剧', '爱情', '奇幻', '末日', '王朝', '江湖');
    $text = $r->utf8Chunks(6, 14, $words);
    if ($r->bool()) $text = '🚀' . $text . '🎬' . "\xFF\xFE";
    $num = $r->range(1, 8);
    $res = get_tag($text, $num);
    propAssert(is_string($res) && mb_check_encoding($res, 'UTF-8'), 'get_tag produced invalid UTF-8');
    $parts = $res === '' ? array() : explode(',', $res);
    propAssert(count($parts) <= $num, "get_tag(num={$num}) exceeded cap: got " . count($parts) . " ({$res})");
});

// =========================================================================
// P16: ApiBatchItemService::matchesFilters 与 exportRows 语义不变量
// =========================================================================
runProperty('P16', 'ApiBatchItemService::matchesFilters status/group/keyword invariants', $trials, static function (PropRng $r, int $t) {
    $status = $r->pick(array('create', 'update', 'unchanged', 'skipped_update', 'unbound'));
    $isSkip = in_array($status, array('unchanged', 'skipped_update', 'unbound'), true);
    $diffFields = $status === 'update' ? array($r->pick(array('播放地址', '封面', '地区'))) : array();
    $name = '测试片_' . $r->str(3, 8, 'AbCdEf0123');
    $item = array(
        'vid' => $t, 'cid' => 1, 'vod_name' => $name,
        'action_type' => $isSkip ? 'skip' : $status,
        'result_status' => $status,
        'action_type_label' => \App\Service\Collection\ApiBatchItemService::actionLabel($status),
        'diff_fields_arr' => $diffFields,
        'diff_snapshot_arr' => array(),
        'update_scope' => 'all',
        'create_date' => time(),
    );
    // all 必须恒命中
    propAssert(\App\Service\Collection\ApiBatchItemService::matchesFilters($item, array('action_type' => 'all', 'field_group' => 'all', 'keyword' => '')), 'all filter missed item');
    // skip 聚合语义与三细分状态等价
    $skipHit = \App\Service\Collection\ApiBatchItemService::matchesFilters($item, array('action_type' => 'skip'));
    propAssert($skipHit === $isSkip, "skip filter mismatch for status={$status}");
    // keyword 大小写无关自反性
    $sub = strtolower(substr($name, -4));
    propAssert(\App\Service\Collection\ApiBatchItemService::matchesFilters($item, array('keyword' => $sub)), "Case-insensitive keyword failed: {$sub} in {$name}");
    // exportRows 结构完整
    $exported = \App\Service\Collection\ApiBatchItemService::exportRows(array($item));
    propAssert(count($exported) === 1 && $exported[0]['VID'] === $t && $exported[0]['名称'] === $name, 'exportRows corrupted row');
});

// =========================================================================
// P17: 宿主机头信任边界与页面缓存键隔离（H2 / M4 / M5）
// =========================================================================
runProperty('P17', 'Host trust & page cache enforce GET-only, fail-closed wildcard SERVER_NAME, and device bucket (H2/M4/M5)', $trials, static function (PropRng $r, int $t) {
    $bkServer = $_SERVER;
    $bkConf = $GLOBALS['conf'] ?? array();
    $bkDomain = $GLOBALS['domain'] ?? array();
    $bkConfig = $GLOBALS['config'] ?? array();
    try {
        // M4: 通配 SERVER_NAME ('_', '*', '0.0.0.0', '') 未配置 site_host/domain['site'] 时必须 fail-closed
        $GLOBALS['conf']['site_host'] = '';
        $GLOBALS['conf']['allowed_hosts'] = '';
        $_SERVER['conf'] = $GLOBALS['conf'];
        App::set('conf', $GLOBALS['conf']);
        $GLOBALS['domain'] = array('site' => array());
        $evilHost = $r->str(4, 8, 'abcdefghijklmnopqrstuvwxyz') . '.evil.test';
        $_SERVER['HTTP_HOST'] = $evilHost;
        $_SERVER['SERVER_NAME'] = $r->pick(array('_', '*', '0.0.0.0', '::', ''));
        propAssert(page_cache_host_cacheable() === false, "Wildcard SERVER_NAME allowed caching for {$evilHost}");

        // M4: 具体 SERVER_NAME（含 localhost/127.0.0.1）须与 HTTP_HOST 严格匹配
        $_SERVER['SERVER_NAME'] = $r->pick(array('localhost', '127.0.0.1', 'trusted.example.com'));
        $_SERVER['HTTP_HOST'] = $evilHost;
        propAssert(page_cache_host_cacheable() === false, "Mismatched HTTP_HOST cached against SERVER_NAME={$_SERVER['SERVER_NAME']}");
        $_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'];
        propAssert(page_cache_host_cacheable() === true, "Matching HTTP_HOST/SERVER_NAME rejected");

        // M4: 配置 site_host 后，伪造的 HTTP_HOST 与未配置 cookie_domain 时的任意子域均须拒绝
        $GLOBALS['conf']['site_host'] = 'real.example.com';
        $GLOBALS['conf']['cookie_domain'] = '';
        $_SERVER['conf'] = $GLOBALS['conf'];
        App::set('conf', $GLOBALS['conf']);
        $_SERVER['HTTP_HOST'] = $evilHost;
        propAssert(\App\Service\Account\UserAuthService::refererIsSameSite('https://' . $evilHost . '/a') === false, "refererIsSameSite trusted forged Host {$evilHost}");
        propAssert(\App\Service\System\UrlSafetyService::isExternal('https://' . $evilHost . '/a') === true, "isExternal treated forged Host {$evilHost} as internal");
        $randSub = $r->str(4, 7, 'abcdef0123') . '.real.example.com';
        propAssert(http_host_allowed($randSub) === false, "http_host_allowed widened site_host to arbitrary subdomain {$randSub}");
        // 显式配置 cookie_domain 时才放行对应子域
        $GLOBALS['conf']['cookie_domain'] = '.real.example.com';
        $_SERVER['conf'] = $GLOBALS['conf'];
        App::set('conf', $GLOBALS['conf']);
        propAssert(http_host_allowed($randSub) === true, "http_host_allowed rejected valid cookie_domain subdomain {$randSub}");
        $GLOBALS['conf']['cookie_domain'] = '';
        $_SERVER['conf'] = $GLOBALS['conf'];
        App::set('conf', $GLOBALS['conf']);

        // M4 (R2): 伪造端口 (:1337) 与尾点 (real.example.com.) 不得命中/污染页缓存，且 http_url_path 剥离之
        $_SERVER['SERVER_PORT'] = 80;
        $_SERVER['HTTP_HOST'] = 'real.example.com:1337';
        propAssert(page_cache_host_cacheable() === false, 'page_cache_host_cacheable accepted spoofed port :1337');
        $uPort = http_url_path();
        propAssert(!str_contains($uPort, ':1337'), "http_url_path reflected spoofed port: {$uPort}");
        $_SERVER['HTTP_HOST'] = 'real.example.com.';
        propAssert(page_cache_host_cacheable() === false, 'page_cache_host_cacheable accepted trailing-dot host');
        $uDot = http_url_path();
        propAssert(!str_contains($uDot, 'real.example.com.'), "http_url_path reflected trailing dot: {$uDot}");

        // M4 (R2): 裸 IPv6 SERVER_NAME = '::1' 与 [::1]:8080 端口匹配不误杀
        $GLOBALS['conf']['site_host'] = '';
        $_SERVER['conf'] = $GLOBALS['conf'];
        App::set('conf', $GLOBALS['conf']);
        $_SERVER['SERVER_NAME'] = '::1';
        $_SERVER['SERVER_PORT'] = 8080;
        $_SERVER['HTTP_HOST'] = '[::1]:8080';
        propAssert(page_cache_host_cacheable() === true, 'page_cache_host_cacheable broke on bare IPv6 ::1');

        // H2: POST 请求严禁读写页面缓存
        $GLOBALS['conf']['site_host'] = 'real.example.com';
        $_SERVER['conf'] = $GLOBALS['conf'];
        App::set('conf', $GLOBALS['conf']);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_HOST'] = 'real.example.com';
        $_SERVER['SERVER_NAME'] = 'real.example.com';
        $_SERVER['SERVER_PORT'] = 80;
        $GLOBALS['conf']['page_cache_on'] = 1;
        $_SERVER['conf'] = $GLOBALS['conf'];
        App::set('conf', $GLOBALS['conf']);
        propAssert(page_cache_start('home') === false, 'page_cache_start ran on POST request');

        // M5: tpl_mode > 0 时移动端与桌面端缓存键必须隔离
        $GLOBALS['config']['setting']['tpl_mode'] = 1;
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)';
        $kPc = page_cache_vkey('home_p17');
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile/15E148';
        $kMob = page_cache_vkey('home_p17');
        propAssert($kPc !== $kMob && str_contains($kPc, '_dpc') && str_contains($kMob, '_dm'), "tpl_mode=1 failed to split device cache keys: pc={$kPc} mob={$kMob}");
    } finally {
        $_SERVER = $bkServer;
        $GLOBALS['conf'] = $bkConf;
        App::set('conf', $bkConf);
        $GLOBALS['domain'] = $bkDomain;
        $GLOBALS['config'] = $bkConfig;
    }
});

// =========================================================================
// P18: CSV 公式中和、jump() 防嵌套注入、弹幕 XML 与 Header CRLF 过滤（M7/L2/L5）
// =========================================================================
runProperty('P18', 'CSV sanitizer, jump() metadata/escaping, Danmu XML C0 strip & Request header CRLF guard (M7/L2/L5)', $trials, static function (PropRng $r, int $t) {
    // M7: CSV 公式注入（含前导空白/换行/制表/竖线）
    $lead = $r->pick(array('', ' ', '  ', "\t", "\n", "\r", " \t "));
    $op = $r->pick(array('=', '+', '-', '@', '|'));
    $formula = $lead . $op . 'CMD|' . $r->str(3, 6, 'ABC123');
    $safeCell = \App\Service\Collection\ApiBatchService::sanitizeCsvCell($formula);
    propAssert(str_starts_with($safeCell, "'"), "CSV formula not neutralized: " . json_encode($formula) . " => " . json_encode($safeCell));
    $benignCell = 'Normal_' . $r->str(3, 6, 'abc123');
    propAssert(\App\Service\Collection\ApiBatchService::sanitizeCsvCell($benignCell) === $benignCell, "Benign CSV cell altered: {$benignCell}");

    // L2: jump() 转义 HTML/JS 载荷并写入结构化元数据（而非由 message() 从 HTML 正则解析）
    $evilMsg = '<img src=x onerror=alert(1)><script>setTimeout(function(){window.location="https://evil.test";},100);</script>';
    $targetUrl = '/?vod-1.html';
    $out = jump($evilMsg, $targetUrl, 2);
    propAssert(!str_contains($out, '<img ') && !str_contains($out, '<script>setTimeout(function(){window.location="https://evil.test"') && str_contains($out, '&lt;img src=x'), "jump() leaked raw HTML in message: {$out}");
    propAssert(is_array($GLOBALS['_nncms_jump_meta'] ?? null) && $GLOBALS['_nncms_jump_meta']['url'] === $targetUrl && $GLOBALS['_nncms_jump_meta']['delay'] === 2, 'jump() did not set trusted _nncms_jump_meta');

    // L5: DanmuService::formatXml 剥离 XML 1.0 非法 C0 控制字符并产出良构 XML
    $ctrl = chr($r->pick(array(0, 1, 7, 8, 11, 12, 27, 31)));
    $xml = \App\Service\Content\DanmuService::formatXml(array(array(
        'text' => "弹幕{$ctrl}<tag>&\"'测试",
        'color' => '#ffffff',
        'mode' => 0,
        'time' => 1.5,
        'username' => 'tester',
    )), 42);
    propAssert(!str_contains($xml, $ctrl), 'Danmu XML retained illegal C0 control char');
    $parsed = @simplexml_load_string($xml);
    propAssert($parsed !== false, 'Danmu XML failed simplexml_load_string');

    // L5: Request::withHeader 剥离 CR/LF/NUL 并拒绝含 CRLF 的非法头名
    $req = new \App\Request();
    $req2 = $req->withHeader('X-Test', "ok\r\nSet-Cookie: evil=1\0");
    propAssert($req2->getHeader('X-Test') === array('okSet-Cookie: evil=1'), 'Request::withHeader failed to strip CRLF/NUL');
    $threw = false;
    try {
        $req->withHeader("Bad\r\nHeader", 'val');
    } catch (\InvalidArgumentException $e) {
        $threw = true;
    }
    propAssert($threw, 'Request::withHeader accepted CRLF in header name');
});

// =========================================================================
// P19: 历史列宽防 1406/1264、标签 JSON 合法裁剪、分页防双重编码与服务无退出校验
// =========================================================================
runProperty('P19', 'TagFlowService normalizeName/fitTagJson, schema width caps, pagination single-encoding & non-exiting PlayerConfigService', $trials, static function (PropRng $r, int $t) {
    // 1. TagFlowService::normalizeName 始终 <= 64 UTF-8 字符、合法 UTF-8 且不留半截 HTML 实体
    $rawTag = $r->utf8Chunks(4, 18, array('动作"', "科幻'", '悬疑片', '纪录片', '测试标签', 'Movie&Co', '<b>黑客</b>', '2026高清版'))
        . str_repeat('"', $r->range(0, 12));
    $norm = \App\Service\Content\TagFlowService::normalizeName($rawTag);
    propAssert(mb_check_encoding($norm, 'UTF-8'), 'normalizeName produced invalid UTF-8');
    propAssert(mb_strlen($norm, 'UTF-8') <= 64, "normalizeName exceeded 64 chars: len=" . mb_strlen($norm, 'UTF-8'));
    propAssert(!preg_match('/&[a-zA-Z0-9#]{0,10}$/', $norm), "normalizeName left truncated entity: {$norm}");

    // 2. TagFlowService::fitTagJson 始终返回 '' 或 <= maxLen 的合法 JSON 对象/数组
    $map = array();
    $nTags = $r->range(1, 20);
    for ($i = 1; $i <= $nTags; $i++) {
        $map[$t * 100 + $i] = $r->utf8Chunks(2, 6, array('科幻', '古装', '纪录', '电影', '悬疑', '剧集')) . '_' . $i;
    }
    $rawJson = (string)xn_json_encode($map);
    $cap = $r->pick(array(64, 120, 255));
    $fitted = \App\Service\Content\TagFlowService::fitTagJson($rawJson, $cap);
    if ($fitted !== '') {
        propAssert(mb_strlen($fitted, 'UTF-8') <= $cap, "fitTagJson exceeded cap={$cap}: len=" . mb_strlen($fitted, 'UTF-8'));
        $decoded = xn_json_decode($fitted);
        propAssert(is_array($decoded) && !empty($decoded), "fitTagJson produced invalid JSON: {$fitted}");
        if (mb_strlen($rawJson, 'UTF-8') <= $cap) {
            propAssert($fitted === $rawJson, 'fitTagJson mutated already-fitting JSON');
        }
    }
    propAssert(\App\Service\Content\TagFlowService::fitTagJson('not-json-{broken', 255) === '', 'fitTagJson accepted malformed JSON');

    // 3. 分类/弹幕列宽安全截断（cate.name <= 60, danmu.username <= 30, danmu.text <= 255）
    $dirty = str_repeat($r->pick(array('中文"', "测试'", '<tag>&', 'ABC123')), $r->range(8, 35));
    foreach (array(30, 60, 255) as $lim) {
        $esc = \App\Service\Content\VideoService::fitText(htmlspecialchars($dirty, ENT_QUOTES, 'UTF-8'), $lim);
        propAssert(mb_strlen($esc, 'UTF-8') <= $lim, "fitText exceeded {$lim}");
        propAssert(!preg_match('/&[a-zA-Z0-9#]{0,10}$/', $esc), "fitText broke entity at {$lim}: {$esc}");
    }

    // 4. 分页 URL 传入原文关键词不产生双重编码（%25）
    $kw = $r->pick(array('a@b.com', '测试 关键词', 'foo+bar', 'hello&world', '电影/电视剧'));
    $u = url('user-list', array('page' => '{page}', 'keyword' => $kw), TRUE);
    $html = pagination($u, 100, 1, 20);
    propAssert(!str_contains($html, '%25'), "pagination double-encoded keyword={$kw}: {$html}");

    // 5. PlayerConfigService 空参校验返回结构化失败而非 message() 硬退出
    $r1 = \App\Service\Admin\PlayerConfigService::add('', '测试播放器', '');
    $r2 = \App\Service\Admin\PlayerConfigService::add('testcode', '', '');
    $r3 = \App\Service\Admin\PlayerConfigService::sort(array());
    propAssert($r1['success'] === false && $r2['success'] === false && $r3['success'] === false, 'PlayerConfigService validation did not return success=false');
});

// =========================================================================
// P20: Round 4 核心不变量（array2_sort_key 不回插越权项 / playData 连续集号 /
//      SessionService 精确字节扫描 / http_is_https 反代头防伪造 / 设备模板前缀 /
//      TypeService 实体 URL / QueryBuilder::having 运算符白名单 / _include 稳态命中）
// =========================================================================
runProperty('P20', 'Round 4 invariants (array2_sort_key, playData, SessionService scanner, http_is_https, devicePrefixedViewFile, TypeService::url, having, _include cache)', $trials, static function (PropRng $r, int $t) {
    // 1. H-04: array2_sort_key 绝不回插已被权限/状态过滤掉的索引占位行，且严格按 $array2 排序
    $allIds = array();
    $nTotal = $r->range(4, 15);
    for ($i = 1; $i <= $nTotal; $i++) $allIds[] = $i * 10 + $r->range(1, 9);
    $allIds = array_values(array_unique($allIds));
    $indexStubs = array();
    $visibleMap = array();
    foreach ($allIds as $id) {
        $indexStubs[$id] = array('vid' => $id, 'cid' => 1);
        if ($r->range(0, 1) === 1) {
            $visibleMap[$id] = array('vid' => $id, 'cid' => 1, 'name' => 'V_' . $id);
        }
    }
    $sorted = array2_sort_key($visibleMap, $indexStubs, 'vid');
    propAssert(count($sorted) === count($visibleMap), 'array2_sort_key leaked filtered/orphan rows');
    $prevIdx = -1;
    foreach ($sorted as $row) {
        propAssert(isset($row['name']) && isset($visibleMap[$row['vid']]), 'array2_sort_key injected index stub');
        $pos = array_search($row['vid'], $allIds, true);
        propAssert($pos !== false && $pos > $prevIdx, 'array2_sort_key broke $array2 order');
        $prevIdx = $pos;
    }

    // 2. H-13: playData 遇到空 # / ## / 无 $ 坏段时，返回集号必须严格连续 1..k 且与 URL 尾段一致
    $segs = array();
    $validExpected = 0;
    $nSeg = $r->range(2, 12);
    for ($i = 1; $i <= $nSeg; $i++) {
        $kind = $r->range(0, 3);
        if ($kind === 0) {
            $segs[] = '';
        } elseif ($kind === 1) {
            $segs[] = 'badsegment_no_dollar_' . $i;
        } else {
            $validExpected++;
            $segs[] = '第' . $validExpected . '集$https://cdn.example.com/v/' . $i . '.m3u8';
        }
    }
    $pd = \App\Service\Content\VideoService::playData('m3u8', implode('#', $segs), '', 99);
    if ($validExpected > 0) {
        propAssert(isset($pd[0]['info']) && count($pd[0]['info']) === $validExpected, 'playData valid episode count mismatch');
        foreach ($pd[0]['info'] as $idx => $epRow) {
            $wantN = $idx + 1;
            propAssert(intval($epRow['n']) === $wantN, "playData episode n drift: got {$epRow['n']} want {$wantN}");
            propAssert(str_contains((string)$epRow['url'], '-99-1-' . $wantN), "playData url episode drift: {$epRow['url']}");
        }
    } else {
        propAssert(empty($pd[0]['info'] ?? array()), 'playData returned episodes for all-invalid play_url');
    }

    // 3. M-02: SessionService::parseSessionData 精确字节扫描（含 | ; } 浮点/嵌套数组/多字节 UTF-8）
    $sessOrig = array(
        'uid' => $r->range(0, 99999),
        'ratio' => (float)($r->range(1, 999) / 100.0),
        'flag' => ($r->range(0, 1) === 1),
        'empty' => null,
        'trick' => 'a|b;c}s:3:"foo";' . $r->utf8Chunks(1, 4, array('中文|分隔', '测试;分号', '右括号}')),
        'nested' => array('k1' => array('deep' => 'x|y;z'), 'k2' => $r->range(-50, 50)),
    );
    $encoded = '';
    foreach ($sessOrig as $k => $v) {
        $encoded .= $k . '|' . serialize($v);
    }
    $decoded = \App\Service\Account\SessionService::parseSessionData($encoded);
    propAssert($decoded === $sessOrig, 'SessionService::parseSessionData failed exact round-trip');

    // 4. M-03: http_is_https 取 X-Forwarded-Proto 最右值，且本机反代未开 cdn_on 不信 CF-Visitor
    $bkSrv = array(
        'HTTPS' => $_SERVER['HTTPS'] ?? null,
        'REQUEST_SCHEME' => $_SERVER['REQUEST_SCHEME'] ?? null,
        'SERVER_PORT' => $_SERVER['SERVER_PORT'] ?? null,
        'REMOTE_ADDR' => $_SERVER['REMOTE_ADDR'] ?? null,
        'HTTP_X_FORWARDED_PROTO' => $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null,
        'HTTP_CF_VISITOR' => $_SERVER['HTTP_CF_VISITOR'] ?? null,
    );
    try {
        $_SERVER['HTTPS'] = 'off';
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['SERVER_PORT'] = 80;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https, http';
        $_SERVER['HTTP_CF_VISITOR'] = '';
        propAssert(http_is_https(array('cdn_on' => 0)) === false, 'http_is_https trusted leftmost spoofed X-Forwarded-Proto');

        $_SERVER['HTTP_X_FORWARDED_PROTO'] = '';
        $_SERVER['HTTP_CF_VISITOR'] = '{"scheme":"https"}';
        propAssert(http_is_https(array('cdn_on' => 0)) === false, 'http_is_https trusted spoofed CF-Visitor on loopback with cdn_on=0');

        $_SERVER['REMOTE_ADDR'] = '173.245.48.1';
        propAssert(http_is_https(array('cdn_on' => 0)) === true, 'http_is_https rejected real Cloudflare CF-Visitor https');
    } finally {
        foreach ($bkSrv as $k => $v) {
            if ($v === null) unset($_SERVER[$k]); else $_SERVER[$k] = $v;
        }
    }

    // 5. M-09: devicePrefixedViewFile 子目录模板前缀落在文件名而非目录名上
    propAssert(\App\Service\System\TemplateService::devicePrefixedViewFile('user/login.html', 1, 3) === 'user/m.login.html', 'devicePrefixedViewFile broke subdir m. prefix');
    propAssert(\App\Service\System\TemplateService::devicePrefixedViewFile('user/login.html', 2, 2) === 'user/pad.login.html', 'devicePrefixedViewFile broke subdir pad. prefix');
    propAssert(\App\Service\System\TemplateService::devicePrefixedViewFile('video.html', 1, 3) === 'm.video.html', 'devicePrefixedViewFile broke root m. prefix');
    propAssert(\App\Service\System\TemplateService::devicePrefixedViewFile('user/login.html', 0, 3) === 'user/login.html', 'devicePrefixedViewFile modified tplMode=0');

    // 6. H-14: TypeService::url 对已转义的地区/语言先实体解码再 rawurlencode，避免 %26amp%3B 双重编码
    $tu = \App\Service\Front\TypeService::url('types', 1, 'UK &amp; US', '', 'O&#039;Lang', '');
    propAssert(!str_contains($tu, '%26amp%3B') && !str_contains($tu, '%26%23039%3B'), "TypeService::url double-encoded entities: {$tu}");
    propAssert(str_contains($tu, 'UK%20%26%20US'), "TypeService::url did not cleanly encode ampersand: {$tu}");

    // 7. L-4: QueryBuilder::having 拒绝 IN / NOT IN 非法运算符
    $dummyDb = new \PdoDriver(array('type' => 'mysql', 'master' => array('tablepre' => 'nncms_')));
    $qb = new \QueryBuilder($dummyDb, 'nncms_vod');
    $badOp = $r->pick(array('IN', 'NOT IN', 'REGEXP', 'DROP'));
    $rejected = false;
    try {
        $qb->having('cnt', $badOp, 1);
    } catch (\InvalidArgumentException $e) {
        $rejected = true;
    }
    propAssert($rejected, "QueryBuilder::having accepted invalid operator: {$badOp}");
    $qb->having('cnt', '>', 1);

    // 8. H-01: AddonService::includeFile 在 DEBUG=0 稳态下（srcMtime < tmpMtime）命中缓存不重编译（仅首轮做磁盘 I/O）
    if ($t === 1) {
        $tmpDir = sys_get_temp_dir() . '/nncms_p20_inc_' . getmypid();
        @mkdir($tmpDir . '/cache', 0755, true);
        $src = $tmpDir . '/sample.php';
        file_put_contents($src, "<?php\n// sample\nreturn 1;\n");
        touch($src, time() - 60);
        $bkConf = $_SERVER['conf'] ?? null;
        $confTmp = is_array($bkConf) ? $bkConf : array();
        $confTmp['cache_path'] = $tmpDir . '/cache/';
        $_SERVER['conf'] = $confTmp;
        $GLOBALS['conf'] = $confTmp;
        \App\Service\System\AddonService::resetRuntimeCache();
        try {
            $out1 = \App\Service\System\AddonService::includeFile($src);
            propAssert(is_file($out1), 'AddonService::includeFile did not emit compiled cache file');
            $past = time() - 20;
            touch($out1, $past);
            clearstatcache(true, $out1);
            $out2 = \App\Service\System\AddonService::includeFile($src);
            clearstatcache(true, $out2);
            propAssert($out2 === $out1 && filemtime($out2) === $past, 'AddonService::includeFile recompiled unchanged file when srcMtime < tmpMtime (H-01 regression)');
        } finally {
            \App\Service\System\AddonService::resetRuntimeCache();
            if ($bkConf !== null) {
                $_SERVER['conf'] = $bkConf;
                $GLOBALS['conf'] = $bkConf;
            }
            @unlink($src);
            foreach ((array)@scandir($tmpDir . '/cache') as $f) {
                if ($f === '.' || $f === '..') continue;
                @unlink($tmpDir . '/cache/' . $f);
            }
            @rmdir($tmpDir . '/cache');
            @rmdir($tmpDir);
        }
    }
});

// =========================================================================
// P21: 架构增强回归（#1 cache_remember 防击穿 / #2 AddonService 编译清单+代际号 / #3 UpgradeDeployService 事务回滚）
// =========================================================================
runProperty('P21', 'Singleflight cache_remember, O(1) compile manifest/epoch & transactional upgrade rollback', 25, static function (PropRng $r, int $t) {
    $alnum = 'abcdefghijklmnopqrstuvwxyz0123456789';
    // 1. #1 cache_remember：合法 falsy 与随机结构无损往返且仅回源一次 + 跨键嵌套无串扰
    $k = 'p21_sf_' . $t . '_' . $r->str(6, 6, $alnum);
    $vals = array(false, 0, '', array(), $r->range(-9999, 9999), array('k' => '中文_' . $r->str(5, 5, $alnum), 'n' => $r->range(1, 50)));
    $expected = $r->pick($vals);
    $calls = 0;
    $v1 = cache_remember($k, 60, static function () use (&$calls, $expected) {
        ++$calls;
        return $expected;
    });
    $v2 = cache_remember($k, 60, static function () use (&$calls) {
        ++$calls;
        return 'should_not_run';
    });
    propAssert($v1 === $expected && $v2 === $expected && $calls === 1, "cache_remember failed roundtrip/single-load for key {$k}");
    cache_delete($k);

    // 2. #2 AddonService O(1) 编译清单与显式代际号（在隔离临时目录执行，绝不碰仓库 plugins/）
    $tmpRoot = sys_get_temp_dir() . '/nncms_p21_mf_' . getmypid() . '_' . $t;
    $tmpCache = $tmpRoot . '/cache/';
    $rmTree = static function (string $dir): void {
        if (!is_dir($dir)) return;
        $stack = array(array($dir, false));
        while ($stack) {
            list($cur, $vis) = array_pop($stack);
            if ($vis) { @rmdir($cur); continue; }
            $stack[] = array($cur, true);
            foreach ((array)@scandir($cur) as $e) {
                if ($e === '.' || $e === '..') continue;
                $p = $cur . '/' . $e;
                if (is_link($p) || !is_dir($p)) @unlink($p);
                else $stack[] = array($p, false);
            }
        }
    };
    $rmTree($tmpRoot);
    @mkdir($tmpCache, 0755, true);
    $rankA = $r->range(1, 20);
    $rankB = $rankA + $r->range(1, 20);
    @mkdir($tmpRoot . '/plugins/alpha/hook', 0755, true);
    @mkdir($tmpRoot . '/plugins/alpha/overwrite/route', 0755, true);
    @mkdir($tmpRoot . '/plugins/alpha/overwrite/core/config', 0755, true);
    @mkdir($tmpRoot . '/plugins/beta/hook', 0755, true);
    @mkdir($tmpRoot . '/plugins/beta/overwrite/route', 0755, true);
    @mkdir($tmpRoot . '/plugins/off/hook', 0755, true);
    file_put_contents($tmpRoot . '/plugins/alpha/conf.json', json_encode(array('installed' => 1, 'enable' => 1, 'hooks_rank' => array('nav.php' => $rankA), 'overwrites_rank' => array('demo.php' => $rankA))));
    file_put_contents($tmpRoot . '/plugins/beta/conf.json', json_encode(array('installed' => 1, 'enable' => 1, 'hooks_rank' => array('nav.php' => $rankB), 'overwrites_rank' => array('demo.php' => $rankB))));
    file_put_contents($tmpRoot . '/plugins/off/conf.json', json_encode(array('installed' => 1, 'enable' => 0)));
    file_put_contents($tmpRoot . '/plugins/alpha/hook/nav.php', "<?php exit;\n\$a=1;\n");
    file_put_contents($tmpRoot . '/plugins/beta/hook/nav.php', "<?php exit;\n\$b=2;\n");
    file_put_contents($tmpRoot . '/plugins/off/hook/nav.php', "<?php exit;\n\$c=3;\n");
    file_put_contents($tmpRoot . '/plugins/alpha/overwrite/route/demo.php', "<?php // alpha\n");
    file_put_contents($tmpRoot . '/plugins/beta/overwrite/route/demo.php', "<?php // beta\n");
    file_put_contents($tmpRoot . '/plugins/alpha/overwrite/core/config/evil.php', "<?php // disallowed\n");

    try {
        \App\Service\System\AddonService::resetRuntimeCache();
        $m1 = \App\Service\System\AddonService::loadManifest($tmpCache, $tmpRoot);
        propAssert(is_file($tmpCache . '.addon_manifest.php') && is_file($tmpCache . '.addon_epoch'), 'manifest or epoch file not created');
        propAssert(count($m1['enabled_paths']) === 2, 'enabled_paths should exclude disabled plugin');
        $navHooks = $m1['hooks']['nav.php'] ?? array();
        propAssert(count($navHooks) === 2 && str_contains($navHooks[0], '/plugins/beta/') && str_contains($navHooks[1], '/plugins/alpha/'), 'hooks_rank DESC ordering mismatch');
        propAssert(isset($m1['overwrites']['route/demo.php']) && str_contains($m1['overwrites']['route/demo.php'], '/plugins/beta/'), 'overwrites_rank winner mismatch');
        propAssert(!isset($m1['overwrites']['core/config/evil.php']), 'disallowed overwrite root leaked into manifest');

        // 稳态 O(1) 验证：直接新增磁盘 hook 但不推进代际号，复位内存缓存后仍命中旧清单（不扫盘）
        file_put_contents($tmpRoot . '/plugins/alpha/hook/extra.php', "<?php exit;\n\$x=1;\n");
        \App\Service\System\AddonService::resetRuntimeCache();
        $m2 = \App\Service\System\AddonService::loadManifest($tmpCache, $tmpRoot);
        propAssert($m2['epoch'] === $m1['epoch'] && !isset($m2['hooks']['extra.php']), 'production manifest did not serve O(1) cached snapshot');

        // 推进代际号后立即重建并感知新 hook
        $ep2 = \App\Service\System\AddonService::bumpEpoch($tmpCache);
        propAssert($ep2 !== $m1['epoch'], 'bumpEpoch did not advance epoch');
        $m3 = \App\Service\System\AddonService::loadManifest($tmpCache, $tmpRoot);
        propAssert($m3['epoch'] === $ep2 && isset($m3['hooks']['extra.php']) && $m3['hooks_sig'] !== $m1['hooks_sig'], 'bumpEpoch failed to rebuild manifest with updated hooks');
    } finally {
        \App\Service\System\AddonService::resetRuntimeCache();
        $rmTree($tmpRoot);
    }

    // 3. #3 UpgradeDeployService：随机文件树事务发布、中途注入故障字节级回滚、预检拒软链与目录冲突
    $upgBase = sys_get_temp_dir() . '/nncms_p21_upg_' . getmypid() . '_' . $t;
    $stageDir = $upgBase . '/stage';
    $destDir = $upgBase . '/dest';
    $rmTree($upgBase);
    @mkdir($stageDir . '/core/sub', 0755, true);
    @mkdir($stageDir . '/brand_new/deep', 0755, true);
    @mkdir($stageDir . '/data', 0755, true);
    @mkdir($destDir . '/core/sub', 0755, true);
    @mkdir($destDir . '/data', 0755, true);
    @mkdir($destDir . '/runtime/backup', 0755, true);

    $origFiles = array(
        'core/a.php' => "<?php // old A {$t} " . $r->str(12, 12, $alnum),
        'core/sub/b.php' => "<?php // old B {$t} " . $r->str(18, 18, $alnum),
        'core/untouched.php' => "<?php // keep untouched " . $r->str(10, 10, $alnum),
        'data/config.php' => "<?php // live secret config " . $r->str(16, 16, $alnum),
    );
    foreach ($origFiles as $rel => $body) {
        file_put_contents($destDir . '/' . $rel, $body);
    }
    $stageFiles = array(
        'core/a.php' => "<?php // NEW A {$t} " . $r->str(20, 20, $alnum),
        'core/sub/b.php' => "<?php // NEW B {$t} " . $r->str(24, 24, $alnum),
        'core/new_c.php' => "<?php // BRAND NEW C " . $r->str(14, 14, $alnum),
        'brand_new/deep/d.php' => "<?php // DEEP NEW D " . $r->str(16, 16, $alnum),
        'data/config.php' => "<?php // SHOULD BE EXCLUDED",
    );
    foreach ($stageFiles as $rel => $body) {
        file_put_contents($stageDir . '/' . $rel, $body);
    }

    $snapshotTree = static function (string $root): array {
        $snap = array();
        $stack = array('');
        while ($stack) {
            $sub = array_pop($stack);
            $abs = $sub === '' ? $root : $root . '/' . $sub;
            foreach ((array)@scandir($abs) as $e) {
                if ($e === '.' || $e === '..') continue;
                $rel = $sub === '' ? $e : $sub . '/' . $e;
                $p = $root . '/' . $rel;
                if (is_dir($p)) {
                    $snap['D:' . $rel] = 'DIR';
                    $stack[] = $rel;
                } else {
                    $snap['F:' . $rel] = (string)file_get_contents($p);
                }
            }
        }
        ksort($snap);
        return $snap;
    };

    try {
        $beforeSnap = $snapshotTree($destDir);
        // 3a. 中途第 k 个文件注入失败 → 全量逆序回滚，目标目录树与升级前字节级完全一致
        $failAt = $r->range(1, 3);
        $rbRes = \App\Service\System\UpgradeDeployService::applyDirectory($stageDir, $destDir, array(
            'exclude_prefixes' => array('data/', 'runtime/backup/'),
            'before_write' => static function (string $rel, int $idx) use ($failAt): void {
                if ($idx === $failAt) {
                    throw new \RuntimeException('simulated disk full at ' . $rel);
                }
            },
        ));
        propAssert($rbRes['ok'] === false && $rbRes['stage'] === 'apply', 'injected failure must fail in apply stage');
        propAssert((int)$rbRes['rolled_back'] === $failAt && empty($rbRes['rollback_errors']), 'rollback count/errors mismatch');
        propAssert(($rbRes['backup_dir'] ?? '') === '', 'clean rollback must remove temp backup dir');
        $afterRbSnap = $snapshotTree($destDir);
        propAssert($afterRbSnap === $beforeSnap, 'destination tree after rollback is not byte-identical to pre-upgrade snapshot');

        // 3b. 预检拦截目标目录冲突与暂存符号链接（零目标改动）
        if ($t === 1) {
            @mkdir($destDir . '/core/new_c.php', 0755, true);
            $preFail = \App\Service\System\UpgradeDeployService::applyDirectory($stageDir, $destDir, array(
                'exclude_prefixes' => array('data/', 'runtime/backup/'),
            ));
            propAssert($preFail['ok'] === false && $preFail['stage'] === 'preflight', 'preflight must reject file-over-dir collision');
            @rmdir($destDir . '/core/new_c.php');
            propAssert($snapshotTree($destDir) === $beforeSnap, 'preflight failure must not touch destination');

            if (DIRECTORY_SEPARATOR === '/' && function_exists('symlink')) {
                @symlink('/etc/hosts', $stageDir . '/evil_link');
                $symFail = \App\Service\System\UpgradeDeployService::applyDirectory($stageDir, $destDir, array(
                    'exclude_prefixes' => array('data/', 'runtime/backup/'),
                ));
                @unlink($stageDir . '/evil_link');
                propAssert($symFail['ok'] === false && $symFail['stage'] === 'collect', 'stage symlink must be rejected before apply');
                propAssert($snapshotTree($destDir) === $beforeSnap, 'symlink rejection must not touch destination');
            }
        }

        // 3c. 完整事务提交：所有允许文件落盘、受保护文件与无关文件保留、备份目录自动清理
        $okRes = \App\Service\System\UpgradeDeployService::applyDirectory($stageDir, $destDir, array(
            'exclude_prefixes' => array('data/', 'runtime/backup/'),
        ));
        propAssert($okRes['ok'] === true && $okRes['stage'] === 'committed' && (int)$okRes['files'] === 4, 'commit result mismatch');
        propAssert(($okRes['backup_dir'] ?? '') === '', 'commit must clean up backup dir by default');
        propAssert(file_get_contents($destDir . '/core/a.php') === $stageFiles['core/a.php'], 'updated file a.php content mismatch');
        propAssert(file_get_contents($destDir . '/core/sub/b.php') === $stageFiles['core/sub/b.php'], 'updated file b.php content mismatch');
        propAssert(file_get_contents($destDir . '/core/new_c.php') === $stageFiles['core/new_c.php'], 'new file new_c.php content mismatch');
        propAssert(file_get_contents($destDir . '/brand_new/deep/d.php') === $stageFiles['brand_new/deep/d.php'], 'deep new file d.php content mismatch');
        propAssert(file_get_contents($destDir . '/core/untouched.php') === $origFiles['core/untouched.php'], 'untouched file altered');
        propAssert(file_get_contents($destDir . '/data/config.php') === $origFiles['data/config.php'], 'excluded data/config.php was overwritten');
    } finally {
        $rmTree($upgBase);
    }
});

// =========================================================================
// P22: 外部审计加固回归（IPv6 /64 限流归并、搜索词长度上限、Session 安全解码、CIDR 过宽拦截、静态目录软链逃逸）
// =========================================================================
runProperty('P22', 'Security hardening: IPv6 /64 rate bucket, search keyword length cap, safe session parse, overbroad CIDR block', min(50, $trials), static function (PropRng $r, int $t) {
    // 1. ip_rate_bucket: 同 /64 IPv6 归并一致、跨 /64 不同、::ffff:v4 还原 IPv4、普通 IPv4 精确保持
    $p1 = dechex($r->range(0x2001, 0x2fff));
    $p2 = dechex($r->range(1, 0xfffe));
    $p3 = dechex($r->range(1, 0xfffe));
    $p4 = dechex($r->range(1, 0xfffe));
    $v6a = "{$p1}:{$p2}:{$p3}:{$p4}::" . dechex($r->range(1, 0xffff));
    $v6b = "{$p1}:{$p2}:{$p3}:{$p4}:" . dechex($r->range(1, 0xffff)) . ':' . dechex($r->range(1, 0xffff)) . ':1:2';
    $v6c = "{$p1}:{$p2}:{$p3}:" . dechex(($r->range(1, 0xfffe) === hexdec($p4) ? hexdec($p4) + 1 : $r->range(1, 0xfffe))) . '::1';
    propAssert(ip_rate_bucket($v6a) === ip_rate_bucket($v6b), "Same /64 IPv6 got distinct rate buckets: {$v6a} vs {$v6b}");
    propAssert(str_ends_with(ip_rate_bucket($v6a), '/64'), 'IPv6 rate bucket must end with /64');
    if (ip_bind_subnet($v6a, false) !== ip_bind_subnet($v6c, false)) {
        propAssert(ip_rate_bucket($v6a) !== ip_rate_bucket($v6c), "Distinct /64 IPv6 collided: {$v6a} vs {$v6c}");
    }
    $v4 = $r->range(1, 223) . '.' . $r->range(0, 255) . '.' . $r->range(0, 255) . '.' . $r->range(1, 254);
    propAssert(ip_rate_bucket($v4) === $v4, "IPv4 altered by ip_rate_bucket: {$v4}");
    propAssert(ip_rate_bucket('::ffff:' . $v4) === $v4, "IPv4-mapped IPv6 not unwrapped to IPv4: ::ffff:{$v4}");

    // 2. SearchService::resolveKeyword 长度硬上限（<= 64 字符，中英文均成立）
    $bkGet = $_GET;
    $bkReq = $_REQUEST;
    try {
        $longRaw = str_repeat($r->pick(array('A', '星', '影', 'x')), $r->range(65, 220));
        $_GET = $_REQUEST = array('keyword' => $longRaw);
        $resolved = \App\Service\Front\SearchService::resolveKeyword();
        $len = mb_strlen(html_entity_decode($resolved, ENT_QUOTES, 'UTF-8'), 'UTF-8');
        propAssert($len <= \App\Service\Front\SearchService::MAX_KEYWORD_LENGTH, "Search keyword exceeded cap: len={$len}");
    } finally {
        $_GET = $bkGet;
        $_REQUEST = $bkReq;
    }

    // 3. SessionService::parseSessionData 禁止反序列化任意对象（allowed_classes => false）
    $evilPayload = 'pwn|O:8:"stdClass":1:{s:1:"a";s:1:"b";}ok|i:42;';
    $parsed = \App\Service\Account\SessionService::parseSessionData($evilPayload);
    propAssert(($parsed['ok'] ?? null) === 42, 'parseSessionData failed to parse scalar key');
    propAssert(isset($parsed['pwn']) && ($parsed['pwn'] instanceof \__PHP_Incomplete_Class), 'parseSessionData instantiated stdClass instead of __PHP_Incomplete_Class');

    // 4. SSRF 192.0.0.0/24 全段拒绝
    $oct = $r->range(0, 255);
    propAssert(outbound_ipv4_safe('192.0.0.' . $oct) === false, "192.0.0.{$oct} bypassed SSRF guard");
});

// =========================================================================
// P23: 深度安全加固回归（反代 IP:port fail-closed、非标 IPv4 SSRF、CSS 引号注释失步、模板 loop 保护变量、uptime 转义、noopener）
// =========================================================================
runProperty('P23', 'Deep security audit: proxy IP:port fail-closed, octal/hex IPv4 SSRF, CSS comment desync, loop var guard', min(40, $trials), static function (PropRng $r, int $t) {
    $bkServer = $_SERVER;
    $bkConf = $GLOBALS['conf'] ?? array();
    try {
        // 1. ip_strip_optional_port & ip() fail-closed on port-suffixed/malformed XFF & X-Real-IP priority
        $realPub = '198.51.100.' . $r->range(2, 250);
        $spoofPub = '203.0.113.' . $r->range(2, 250);
        $port = $r->range(1024, 65000);
        propAssert(ip_strip_optional_port("{$realPub}:{$port}") === $realPub, 'ip_strip_optional_port failed on IPv4:port');
        propAssert(ip_strip_optional_port("[2606:4700:4700::1111]:{$port}") === '2606:4700:4700::1111', 'ip_strip_optional_port failed on [IPv6]:port');
        propAssert(ip_strip_optional_port('bad_token') === '', 'ip_strip_optional_port accepted garbage');

        $c = $bkConf;
        $c['cdn_on'] = 1;
        $c['cdn_trusted_ips'] = array('127.0.0.0/8');
        $GLOBALS['conf'] = $_SERVER['conf'] = $c;
        App::set('conf', $c);
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        unset($_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_REAL_IP']);
        // 反代追加带端口真实 IP 时不得向左穿透到伪造段
        $_SERVER['HTTP_X_FORWARDED_FOR'] = "{$spoofPub}, {$realPub}:{$port}";
        propAssert(ip() === $realPub, 'ip() penetrated leftward past port-suffixed proxy hop: got ' . ip());
        // 右侧非法段必须立即 break fail-closed 回退 REMOTE_ADDR
        $_SERVER['HTTP_X_FORWARDED_FOR'] = "{$spoofPub}, malformed_hop";
        propAssert(ip() === '127.0.0.1', 'ip() failed open past malformed rightmost XFF hop: got ' . ip());
        // 回环反代显式 X-Real-IP 优先于未清理的客户端伪造 XFF
        $_SERVER['HTTP_X_REAL_IP'] = $realPub;
        $_SERVER['HTTP_X_FORWARDED_FOR'] = $spoofPub;
        propAssert(ip() === $realPub, 'ip() allowed forged XFF to override loopback X-Real-IP: got ' . ip());

        // 2. 非标准八进制/十六进制/十进制整数/简写 IPv4 均被 outbound_host_ips 拒绝，公网 IPv6 字面量不产出损坏的 CURLOPT_RESOLVE
        $nonCanon = $r->pick(array('0177.0.0.1', '0x7f000001', '2130706433', '127.1', '0x7f.0.0.1', '0300.0250.0.1'));
        propAssert(outbound_host_ips($nonCanon) === false, "Non-canonical IPv4 literal bypassed outbound_host_ips: {$nonCanon}");
        $pinnedV6 = array();
        propAssert(outbound_url_safe('https://[2606:4700:4700::1111]/test', true, $pinnedV6) === true, 'Public IPv6 literal falsely blocked');
        propAssert(empty($pinnedV6), 'IPv6 literal must not emit unbracketed colon CURLOPT_RESOLVE entry');

        // 3. 采集文章 CSS 引号注释词法失步绕过拦截 & DOM Clobbering id 剥离
        $desyncHtml = '<div id="searchInput" style=\'--a:"/*"; position: fixed; inset: 0; z-index: 99999; background: url(https://evil.test/x); color: #333; --b:"*/"\'>正文</div>';
        $cleanArt = \App\Service\Collection\ApiExecutionService::sanitizeImportedArtContent($desyncHtml);
        propAssert(!str_contains($cleanArt, 'id='), 'Imported article retained DOM-clobbering id attribute: ' . $cleanArt);
        propAssert(!str_contains(strtolower($cleanArt), 'position') && !str_contains(strtolower($cleanArt), 'z-index') && !str_contains(strtolower($cleanArt), 'url('),
            'CSS quoted-comment desync bypassed auditImportedArtInlineStyle: ' . $cleanArt);
        $goodArt = \App\Service\Collection\ApiExecutionService::sanitizeImportedArtContent('<p style="color: #333333; text-align: center; font-weight: bold">段落</p>');
        propAssert(str_contains($goodArt, 'color: #333333') && str_contains($goodArt, 'text-align: center'), 'Safe article formatting style stripped: ' . $goodArt);

        // 4. 极速采集 vod_time -> uptime 转义
        $vodRow = \App\Service\Collection\ApiImportService::fastDbBuildVodRow(array(
            'vod_name' => 'Test',
            'vod_time' => '<script src=//x.cn></script>',
        ), 1);
        propAssert(!str_contains((string)$vodRow['uptime'], '<') && str_contains((string)$vodRow['uptime'], '&lt;script'),
            'fastDbBuildVodRow left raw HTML in uptime: ' . $vodRow['uptime']);

        // 5. 模板 {loop:...} 禁止覆盖全局安全变量
        $badLoopVar = $r->pick(array('$uid', '$gid', '$user', '$conf', '$safe_token', '$admin_entry'));
        $loopFindings = \App\Service\System\LexicalSafetyService::scanTemplate('{loop:$catelist ' . $badLoopVar . '}{$v}{/loop}');
        propAssert(!empty($loopFindings), "scanTemplate allowed clobbering security global {$badLoopVar} in {loop}");

        // 6. xn_html_safe 剥除外链 background url() 信标并给 target="_blank" 自动补 rel="noopener noreferrer"
        $rich = xn_html_safe('<div style="background:url(https://evil.test/track.gif);color:#123456"><a href="https://example.com" target="_blank">link</a></div>');
        propAssert(!str_contains(strtolower($rich), 'evil.test'), 'xn_html_safe allowed external CSS background beacon: ' . $rich);
        propAssert(str_contains($rich, 'rel="noopener noreferrer"'), 'xn_html_safe missed rel="noopener noreferrer" on target="_blank": ' . $rich);

        // 7. AttachmentStorage::localPath 拒绝协议相对 //upload/...
        propAssert(\App\Service\System\AttachmentStorage::localPath('//upload/evil.jpg') === '', 'localPath accepted protocol-relative //upload/');
    } finally {
        $_SERVER = $bkServer;
        $GLOBALS['conf'] = $bkConf;
        App::set('conf', $bkConf);
    }
});

// =========================================================================
// P24: 全仓巡查修复不变量（tokenGeneration DB故障闭锁、极速采集字段对齐、事务式升级 delete_files 回滚、
//      AddonService 编译清单签名、file_name 裸文件名、QueryBuilder limit(0)、cache_new 缺子数组与显式 $c）
// =========================================================================
runProperty('P24', 'Whole-repo audit invariants: tokenGeneration fail-closed, fastDb parity, transactional delete_files rollback, compile_manifest sigs, file_name, limit(0), explicit cache handle', 10, static function (PropRng $r, int $t) {
    // 1. file_name() 对无斜杠裸文件名原样返回，对带路径文件名取末尾段
    $bare = 'sample_' . $r->str(4, 8, 'abcdef012345') . '.php';
    propAssert(file_name($bare) === $bare, "file_name corrupted bare filename {$bare}: got " . file_name($bare));
    propAssert(file_name('/var/www/app/' . $bare) === $bare, 'file_name failed on slash path');

    // 2. QueryBuilder limit(0) 不得产出恒空的 `LIMIT 0`（覆盖 mysql / sqlite / pgsql 三种方言）
    foreach (array('mysql', 'sqlite', 'pgsql') as $dialect) {
        $dummyDb = new \PdoDriver(array('type' => $dialect, 'master' => array('tablepre' => 'nncms_')));
        $qb = new \QueryBuilder($dummyDb, 'nncms_vod');
        $sqlOff = $qb->select(array('vid'))->limit(0, 5)->toSql();
        propAssert(!preg_match('/\bLIMIT\s+0\b/i', $sqlOff) && str_contains(strtoupper($sqlOff), 'OFFSET 5'),
            "QueryBuilder({$dialect}) limit(0, 5) emitted broken LIMIT 0: {$sqlOff}");
    }

    // 3. cache_new 缺省驱动子配置不抛 TypeError，且 cache_get/cache_set 尊重显式传入的 $c 实例
    $nullCache = cache_new(array('enable' => 0, 'type' => 'apcu'));
    propAssert($nullCache === null, 'cache_new(enable=0) without sub-array should return null cleanly');
    $explicitStub = new class {
        public $map = array();
        public function get($k) { return $this->map[$k] ?? null; }
        public function set($k, $v, $life = 0) { $this->map[$k] = $v; return true; }
        public function delete($k) { unset($this->map[$k]); return true; }
        public function truncate() { $this->map = array(); return true; }
    };
    propAssert(cache_set('exp_k', 'exp_v', 30, $explicitStub) === true, 'cache_set ignored explicit $c');
    propAssert(($explicitStub->map['exp_k'] ?? null) === 'exp_v' && cache_get('exp_k', $explicitStub) === 'exp_v',
        'cache_get/cache_set routed explicit $c to global multi-cache instead of $c');

    // 4. UserAuthService::tokenGeneration 在 DB 查询失败（prepare_execute 返回 false）时必须 fail-closed 返回 null 且不污染缓存
    $bkDb = $GLOBALS['db'] ?? null;
    $bkAppDb = \App::has('db') ? \App::get('db') : null;
    $testUid = 987650 + $t;
    cache_delete('user_tok_gen_' . $testUid);
    $failingDb = new class(array('type' => 'mysql', 'master' => array('tablepre' => 'niuniucms_'))) extends \PdoDriver {
        public function prepare_execute($sql, $params = array()) { return false; }
    };
    try {
        $GLOBALS['db'] = $failingDb;
        \App::set('db', $failingDb);
        $gen = \App\Service\Account\UserAuthService::tokenGeneration($testUid);
        propAssert($gen === null, 'tokenGeneration failed open to 0 on DB error: ' . var_export($gen, true));
        propAssert(cache_get('user_tok_gen_' . $testUid) === null, 'tokenGeneration poisoned cache on DB error');
    } finally {
        $GLOBALS['db'] = $bkDb;
        if ($bkAppDb !== null) \App::set('db', $bkAppDb);
        cache_delete('user_tok_gen_' . $testUid);
    }

    // 5. 极速采集 fastDbBuildVodRow：content 保留安全富文本并剥除 <script>，letter 对中文/引号/实体标题产出合法单字符首字母
    $fastRow = \App\Service\Collection\ApiImportService::fastDbBuildVodRow(array(
        'vod_name' => '  "流浪地球2"  ',
        'vod_en' => '"liulangdiqiu2"',
        'vod_content' => '<p>安全剧情介绍</p><script>alert(1)</script>',
        'vod_actor' => '吴京 / 刘德华',
    ), 2);
    propAssert($fastRow['name'] === '&quot;流浪地球2&quot;', 'fastDbBuildVodRow name escaping mismatch: ' . $fastRow['name']);
    propAssert(str_contains((string)$fastRow['content'], '<p>安全剧情介绍</p>') && !str_contains(strtolower((string)$fastRow['content']), '<script'),
        'fastDbBuildVodRow content must use xn_html_safe: ' . $fastRow['content']);
    propAssert((string)$fastRow['letter'] === 'L',
        'fastDbBuildVodRow letter broken by leading quote/entity: ' . var_export($fastRow['letter'], true));
    // 纯文本字段去 HTML 标签（含源站已转义的标签）；备注保留斜杠；单独的 < 不当标签删
    $plainRow = \App\Service\Collection\ApiImportService::fastDbBuildVodRow(array(
        'vod_name' => 'x', 'vod_remarks' => '<b>HD</b>/中字<script>x</script>', 'vod_area' => '&lt;i&gt;大陆&lt;/i&gt;', 'vod_blurb' => '评分<8',
    ), 2);
    propAssert($plainRow['remarks'] === 'HD/中字', 'remarks must drop tags and keep slash: ' . $plainRow['remarks']);
    propAssert($plainRow['area'] === '大陆', 'escaped tags in area must be dropped: ' . $plainRow['area']);
    propAssert($plainRow['blurb'] === '评分&lt;8', 'a lone < must be kept as text: ' . $plainRow['blurb']);

    // 6. UpgradeDeployService::applyDirectory 支持事务式 delete_files（提交删除 + 空父目录回收 + 故障回滚完整恢复 + Windows 只读覆盖）
    if ($t === 1) {
        $tmpBase = sys_get_temp_dir() . '/nncms_upg_prop_' . bin2hex(random_bytes(5));
        $stageDir = $tmpBase . '/stage';
        $targetDir = $tmpBase . '/target';
        $backupDir = $tmpBase . '/backup';
        $backupDir2 = $tmpBase . '/backup2';
        @mkdir($stageDir . '/core', 0700, true);
        @mkdir($targetDir . '/core', 0700, true);
        @mkdir($targetDir . '/plugins/retired_demo', 0700, true);
        try {
            file_put_contents($targetDir . '/core/keep.php', "<?php return 'v1';\n");
            @chmod($targetDir . '/core/keep.php', 0444); // 模拟只读目标文件
            file_put_contents($targetDir . '/plugins/retired_demo/conf.json', '{"enable":1}');
            file_put_contents($stageDir . '/core/keep.php', "<?php return 'v2';\n");

            // (a) 删除完 retired 文件后注入异常触发 rollback：已删除的 retired 文件与只读旧文件均须原样恢复
            file_put_contents($targetDir . '/plugins/retired_demo/second.php', "<?php return 1;\n");
            $resFail = \App\Service\System\UpgradeDeployService::applyDirectory(
                $stageDir,
                $targetDir,
                array(
                    'backup_dir' => $backupDir,
                    'min_free_multiplier' => 0,
                    'delete_files' => array('plugins/retired_demo/conf.json', 'plugins/retired_demo/second.php'),
                    'before_write' => static function (string $rel) {
                        if ($rel === 'plugins/retired_demo/second.php') {
                            throw new \RuntimeException('injected failure after first retired unlink');
                        }
                    },
                )
            );
            propAssert($resFail['ok'] === false && (int)($resFail['rolled_back'] ?? 0) >= 2,
                'UpgradeDeployService did not rollback on apply failure: ' . json_encode($resFail));
            propAssert(is_file($targetDir . '/plugins/retired_demo/conf.json') && file_get_contents($targetDir . '/plugins/retired_demo/conf.json') === '{"enable":1}',
                'UpgradeDeployService rollback failed to restore deleted retired file');
            propAssert(str_contains((string)file_get_contents($targetDir . '/core/keep.php'), 'v1'),
                'UpgradeDeployService rollback failed to restore read-only replaced file');

            // (b) 正常提交：只读文件成功替换为 v2，retired 文件及空插件子目录一并清理，备份落盘
            $resOk = \App\Service\System\UpgradeDeployService::applyDirectory(
                $stageDir,
                $targetDir,
                array(
                    'backup_dir' => $backupDir2,
                    'keep_backup' => true,
                    'min_free_multiplier' => 0,
                    'delete_files' => array('plugins/retired_demo/conf.json', 'plugins/retired_demo/second.php'),
                )
            );
            propAssert($resOk['ok'] === true && ($resOk['deleted'] ?? 0) === 2, 'UpgradeDeployService commit failed to delete retired files');
            propAssert(!is_file($targetDir . '/plugins/retired_demo/conf.json')
                && !is_dir($targetDir . '/plugins/retired_demo')
                && is_file($backupDir2 . '/files/plugins/retired_demo/conf.json'),
                'UpgradeDeployService did not remove retired file/empty dir or save its backup');
            propAssert(str_contains((string)file_get_contents($targetDir . '/core/keep.php'), 'v2'),
                'UpgradeDeployService failed to overwrite read-only file');
        } finally {
            $cleanup = static function (string $dir) use (&$cleanup): void {
                if (!is_dir($dir)) return;
                foreach (scandir($dir) ?: array() as $e) {
                    if ($e === '.' || $e === '..') continue;
                    $p = $dir . '/' . $e;
                    if (is_dir($p) && !is_link($p)) {
                        $cleanup($p);
                    } else {
                        @chmod($p, 0666);
                        @unlink($p);
                    }
                }
                @rmdir($dir);
            };
            $cleanup($tmpBase);
        }
    }
});

// =========================================================================
// P25: 采集入库状态口径（源站 vod_status=1 表示「已发布」，本站 1=待审核；前台只放行 status=0）
// =========================================================================
runProperty('P25', 'Collected video row is always stored as published (status=0) whatever vod_status the source sends', 10, static function (PropRng $r, int $t) {
    $m = new \ReflectionMethod(\App\Service\Collection\ApiExecutionService::class, 'videoRowPayload');
    if (PHP_VERSION_ID < 80100) $m->setAccessible(true);
    $row = array(
        'vod_id' => '7', 'vod_name' => '测试影片' . $t, 'type_name' => '电影', 'vod_area' => '大陆', 'vod_lang' => '国语', 'vod_year' => '2024',
        'vod_pic' => '', 'vod_play_from' => 'mockm3u8', 'vod_play_url' => '第1集$https://v.example.com/1.m3u8',
    );
    foreach (array(null, '0', '1', 1, '2', '9') as $sourceStatus) {
        if ($sourceStatus !== null) $row['vod_status'] = $sourceStatus;
        $payload = $m->invoke(null, $row, 3, array('mockm3u8' => array('status' => '1')), array('filter' => 0));
        propAssert($payload['arr']['status'] === 0, 'source vod_status=' . var_export($sourceStatus, true) . ' stored as status=' . var_export($payload['arr']['status'], true));
    }
});

// =========================================================================
// P26: Host 白名单的 www / 裸域配对（不放宽到其他子域）
// =========================================================================
runProperty('P26', 'http_host_allowed pairs www with apex for configured hosts and nothing else', $trials, static function (PropRng $r, int $t) {
    $apex = $r->str(4, 8, 'abcdefghijk') . '.example.com';
    $siteKey = $r->str(4, 8, 'lmnopqrstuv') . '.example.org';
    $domain = array('site' => array($siteKey => array()));
    $conf = array('site_host' => $apex, 'allowed_hosts' => '', 'cookie_domain' => '');
    propAssert(http_host_allowed('www.' . $apex, $domain, $conf) === true, "www.{$apex} rejected while site_host={$apex}");
    propAssert(http_host_allowed('www.' . $apex . ':8443', $domain, $conf) === true, "www.{$apex}:8443 rejected");
    propAssert(http_host_allowed('www.' . $siteKey, $domain, $conf) === true, "www.{$siteKey} rejected while registered as a site");
    propAssert(http_host_allowed($apex, $domain, array('site_host' => 'www.' . $apex) + $conf) === true, "apex {$apex} rejected while site_host=www.{$apex}");
    foreach (array('m.' . $apex, 'www.m.' . $apex, 'www.www.' . $apex, 'www' . $apex, 'www.' . $apex . '.evil.test', 'www.evil.test') as $bad) {
        propAssert(http_host_allowed($bad, $domain, $conf) === false, "unrelated host accepted: {$bad}");
    }
    propAssert(http_host_allowed('com', array(), array('site_host' => 'www.com')) === false, 'bare public suffix accepted through www pairing');
    propAssert(http_host_allowed('www.10.0.0.1', array(), array('site_host' => '10.0.0.1')) === false, 'www pairing applied to an IP literal');
});

// =========================================================================
// P27: 附件设置表单（浏览器不提交未勾选的复选框）
// =========================================================================
runProperty('P27', 'AttachmentStorage::fromForm treats an unchecked checkbox as off and keeps checked ones', 8, static function (PropRng $r, int $t) {
    $form = array('backend' => 'ftp', 'host' => 'ftp.example.com');
    $expect = array();
    foreach (array('passive', 'tls', 'keep_local') as $bit => $name) {
        $checked = (bool)(($t >> $bit) & 1);
        if ($checked) $form[$name] = '1';
        $expect[$name] = $checked;
    }
    $input = \App\Service\System\AttachmentStorage::fromForm($form);
    foreach ($expect as $name => $checked) {
        propAssert(array_key_exists($name, $input) && !empty($input[$name]) === $checked, "{$name} should be " . ($checked ? 'on' : 'off'));
    }
    propAssert($input['host'] === 'ftp.example.com' && $input['backend'] === 'ftp', 'fromForm altered unrelated fields');
});

// =========================================================================
// P28: 升级收尾顺序：先迁移、再清编译缓存、最后写版本号；失败必须可重试
// =========================================================================
runProperty('P28', 'CloudOpsService::finalizeUpgrade migrates before bumping version and stays retryable on failure', 4, static function (PropRng $r, int $t) {
    $base = str_replace('\\', '/', sys_get_temp_dir()) . '/nncms_fin_' . getmypid() . '_' . $t . '_' . bin2hex(random_bytes(3));
    mkdir($base . '/cache', 0755, true);
    $bkConf = $_SERVER['conf'];
    $bkConfig = $GLOBALS['config'] ?? null;
    $cfg = $base . '/config.php';
    $mig = $base . '/upgrade_sql.php';
    $stale = $base . '/cache/core_stale.php';
    $reset = static function (string $body) use ($cfg, $mig, $stale): void {
        file_put_contents($cfg, "<?php\nreturn array('version' => '1.0.0', 'auth_key' => 'keep-me');\n");
        file_put_contents($mig, "<?php\n" . $body . "\n");
        file_put_contents($stale, "<?php\n// stale\n");
        $GLOBALS['p28_seen'] = null;
        \App\Service\System\AddonService::clearTmpDir(dirname($stale) . '/');
        file_put_contents($stale, "<?php\n// stale\n");
    };
    $version = static function () use ($cfg): string {
        preg_match("/'version' => '([^']+)'/", (string)file_get_contents($cfg), $m);
        return $m[1] ?? '';
    };
    try {
        $_SERVER['conf']['cache_path'] = $base . '/cache/';
        App::set('conf', $_SERVER['conf']);
        $seen = '$GLOBALS["p28_seen"] = (string)file_get_contents(' . var_export($cfg, true) . ');';
        if ($t === 1) {
            $reset($seen . ' $GLOBALS["p28_scope"] = array($conf["cache_path"] ?? null, $config["probe"] ?? null);');
            $GLOBALS['config'] = array('probe' => 'cfg');
            $err = \App\Service\System\CloudOpsService::finalizeUpgrade('2.0.0', $cfg, $mig, $base . '/cache/');
            propAssert($err === '', 'successful finalize reported: ' . $err);
            propAssert(str_contains((string)$GLOBALS['p28_seen'], '1.0.0'), 'migration did not run before the version bump');
            propAssert($version() === '2.0.0' && str_contains((string)file_get_contents($cfg), 'keep-me'), 'version not written or config keys lost');
            propAssert($GLOBALS['p28_scope'] === array($base . '/cache/', 'cfg'), 'migration script lost access to $conf / $config');
            $before = array('version' => '1.0.0', 'kept' => 'a');
            $live = array('version' => '1.0.0', 'kept' => 'live');
            $same = \App\Service\System\CloudOpsService::settingsAfterUpgrade($live, $before, $before, '2.0.0');
            propAssert($same['kept'] === 'live' && $same['version'] === '2.0.0' && $same['upgrade'] === 0, 'settings not stamped with the new version');
            $migrated = \App\Service\System\CloudOpsService::settingsAfterUpgrade($live, $before, array('kept' => 'migrated') + $before, '2.0.0');
            propAssert($migrated['kept'] === 'migrated' && $migrated['version'] === '2.0.0', 'settings written by the migration were overwritten');
            propAssert(!is_file($mig) && !is_file($stale), 'migration script or stale compiled cache left behind');
        } elseif ($t === 2) {
            $reset('throw new \RuntimeException("boom");');
            $err = \App\Service\System\CloudOpsService::finalizeUpgrade('2.0.0', $cfg, $mig, $base . '/cache/');
            propAssert($err !== '' && $version() === '1.0.0', 'failed migration still bumped the version');
            propAssert(is_file($mig) && !is_file($stale), 'failed migration lost its script or kept stale compiled cache');
        } elseif ($t === 3) {
            $reset('return false;');
            $err = \App\Service\System\CloudOpsService::finalizeUpgrade('2.0.0', $cfg, $mig, $base . '/cache/');
            propAssert($err !== '' && $version() === '1.0.0' && is_file($mig), 'migration returning false treated as success');
        } else {
            $reset($seen);
            propAssert(\App\Service\System\CloudOpsService::upgradeConfigError($cfg) === '', 'writable config rejected');
            unlink($cfg);
            propAssert(\App\Service\System\CloudOpsService::upgradeConfigError($cfg) !== '', 'missing config passed the pre-deploy check');
            $GLOBALS['p28_ran'] = 0;
            file_put_contents($mig, "<?php\n\$GLOBALS['p28_ran']++;\n");
            $err = \App\Service\System\CloudOpsService::finalizeUpgrade('2.0.0', $cfg, $mig, $base . '/cache/');
            propAssert($err !== '' && $GLOBALS['p28_ran'] === 1, 'version write failure skipped the migration');
            propAssert(!is_file($stale), 'version write failure kept stale compiled cache');
        }
    } finally {
        $_SERVER['conf'] = $bkConf;
        App::set('conf', $bkConf);
        $GLOBALS['config'] = $bkConfig;
        unset($GLOBALS['p28_seen'], $GLOBALS['p28_ran'], $GLOBALS['p28_scope']);
        foreach (array_merge((array)glob($base . '/cache/{,.}*', GLOB_BRACE), (array)glob($base . '/*')) as $f) {
            if (is_file($f)) @unlink($f);
        }
        @rmdir($base . '/cache');
        @rmdir($base);
    }
});

// =========================================================================
// P29: 站群主域名覆盖其子域（与后台「填 a.com 作用于其所有未单独登记的子域名」一致），且不放宽其他口径
// =========================================================================
runProperty('P29', 'Registered site-group apex admits its subdomains without caching them; other hosts stay strict', 50, static function (PropRng $r, int $t) {
    $apex = $r->str(4, 8, 'abcdefghijk') . '.com';
    $sub = $r->str(3, 6, 'lmnopqrst') . '.' . $apex;
    $domain = array('site' => array($apex => array(), 'm.single.net' => array()));
    $conf = array('site_host' => 'main.org', 'allowed_hosts' => '', 'cookie_domain' => '');
    propAssert(http_host_allowed($sub, $domain, $conf) === true, "subdomain {$sub} of registered site {$apex} rejected");
    propAssert(http_host_allowed('a.b.' . $apex, $domain, $conf) === true, 'nested subdomain of a registered site rejected');
    foreach (array('x.m.single.net', 'other.single.net', 'single.net', 'x.main.org', 'evil' . $apex, $apex . '.evil.test') as $bad) {
        propAssert(http_host_allowed($bad, $domain, $conf) === false, "host outside the registered scope accepted: {$bad}");
    }
    $bk = array($_SERVER, $GLOBALS['conf'], $GLOBALS['domain'] ?? null);
    try {
        $GLOBALS['conf'] = array_merge($GLOBALS['conf'], $conf);
        $_SERVER['conf'] = $GLOBALS['conf'];
        App::set('conf', $GLOBALS['conf']);
        $GLOBALS['domain'] = $domain;
        unset($_SERVER['SERVER_PORT']);
        $_SERVER['HTTP_HOST'] = $sub;
        propAssert(page_cache_host_cacheable() === false, "unregistered subdomain {$sub} can fill the page cache");
        foreach (array($apex, 'www.' . $apex, 'm.single.net', 'main.org') as $ok) {
            $_SERVER['HTTP_HOST'] = $ok;
            propAssert(page_cache_host_cacheable() === true, "registered host {$ok} lost page caching");
        }
    } finally {
        $_SERVER = $bk[0];
        $GLOBALS['conf'] = $bk[1];
        $GLOBALS['domain'] = $bk[2];
        App::set('conf', $bk[1]);
    }
});

// =========================================================================
// P30: 站群配置匹配与 Host 放行口径一致（www/裸域配对不得落到主站，也不得抢走主站域名）
// =========================================================================
runProperty('P30', 'site_group_key resolves exact host, then www pair, then registrable domain', 1, static function (PropRng $r, int $t) {
    $domain = array('site' => array('www.shop.com' => array(), 'blog.net' => array(), 'm.a.com' => array()));
    $conf = array('site_host' => 'main.org', 'allowed_hosts' => '');
    foreach (array(
        'www.shop.com' => 'www.shop.com', 'shop.com' => 'www.shop.com', 'SHOP.com:8080' => 'www.shop.com',
        'blog.net' => 'blog.net', 'www.blog.net' => 'blog.net', 'x.blog.net' => 'blog.net',
        'm.a.com' => 'm.a.com', 'www.m.a.com' => 'm.a.com', 'main.org' => '', 'www.main.org' => '', '10.0.0.1' => '',
    ) as $host => $key) {
        $got = site_group_key($domain, $conf, (string)$host);
        propAssert($got === $key, "{$host} resolved to '{$got}', expected '{$key}'");
    }
    $both = array('site' => array('shop.com' => array(), 'www.shop.com' => array()));
    propAssert(site_group_key($both, $conf, 'shop.com') === 'shop.com' && site_group_key($both, $conf, 'www.shop.com') === 'www.shop.com', 'separately registered www/apex mixed up');
    propAssert(site_group_key($domain, array('site_host' => 'shop.com'), 'shop.com') === '', 'www pairing hijacked the main site_host');
    propAssert(site_group_key($domain, array('site_host' => 'main.org', 'allowed_hosts' => 'x.org, shop.com'), 'shop.com') === '', 'www pairing hijacked an allowed main host');
    propAssert(site_group_key($domain, array(), 'shop.com') === '', 'www pairing applied although the main host is unknown');
    $apex = array('site' => array('example.com' => array()));
    propAssert(site_group_key($apex, array('site_host' => 'www.example.com'), 'www.example.com') === '', 'registrable-domain fallback hijacked the main site_host');
    propAssert(site_group_key($apex, array('site_host' => 'main.example.com'), 'main.example.com') === '', 'registrable-domain fallback hijacked a main subdomain');
    propAssert(site_group_key($apex, array('site_host' => 'www.example.com'), 'm.example.com') === 'example.com', 'other subdomains must still fall back to the registered apex');
});

// =========================================================================
// P31: 升级收尾失败（新文件已就位）必须清数据缓存；部署前失败不动缓存
// =========================================================================
runProperty('P31', 'Upgrade failure after deployment drops stale data cache, failure before deployment keeps it', 1, static function (PropRng $r, int $t) {
    cache_set('p31_probe', 'old', 60);
    $res = \App\Service\Admin\SystemMaintenanceService::upgradeFailure('');
    propAssert($res['success'] === false && $res['msg'] !== '' && cache_get('p31_probe') === 'old', 'pre-deploy failure should leave the cache alone');
    $res = \App\Service\Admin\SystemMaintenanceService::upgradeFailure('迁移未完成');
    propAssert($res['success'] === false && $res['msg'] === '迁移未完成', 'finish error message lost');
    propAssert(cache_get('p31_probe') === null, 'stale data cache survived a half-finished upgrade');
});

// =========================================================================
// P32: 采集令牌只输出给超级管理员（撤权后的子管理员仍可凭抄下的令牌调用 api.php）
// =========================================================================
runProperty('P32', 'Collection schedule modal exposes the collect token to super admins only', 1, static function (PropRng $r, int $t) {
    $render = static function (array $vars): string {
        extract($vars);
        ob_start();
        include APP_PATH . 'core/admin/html/collection_schedule.html';
        return (string)ob_get_clean();
    };
    $token = (string)api_wire_token('collect');
    propAssert($token !== '', 'test setup: collect token is empty');
    propAssert(str_contains($render(array('gid' => 1)), $token), 'super admin lost the schedule command');
    foreach (array(array('gid' => 2), array('gid' => '3'), array('gid' => 0), array()) as $vars) {
        $html = $render($vars);
        propAssert(!str_contains($html, $token) && !str_contains($html, 'scheduleModal'), 'collect token or modal rendered for gid=' . var_export($vars['gid'] ?? null, true));
    }
});

// =========================================================================
// P33: 不带 User-Agent 的请求写会话时，非空列不得收到 NULL（否则 1048，会话写不进且每次刷错误日志）
// =========================================================================
runProperty('P33', 'Session rows never carry NULL into NOT NULL text columns', 1, static function (PropRng $r, int $t) {
    $fit = static fn(array $row): array => \App\Service\Account\SessionService::fitColumns($row, array('url' => 10, 'useragent' => 10));
    propAssert($fit(array('url' => null, 'useragent' => null, 'uid' => 1)) === array('url' => '', 'useragent' => '', 'uid' => 1), 'NULL url/useragent was kept');
    propAssert($fit(array('uid' => 1)) === array('uid' => 1), 'absent columns must stay absent in delayed updates');
    propAssert($fit(array('useragent' => 'abcdefghijkl'))['useragent'] === 'abcdefghij', 'column width truncation regressed');
});

// =========================================================================
// P34: 站点根目录没有自定义 404.html 时先用当前主题的 404 页，再用内置页，不再输出空白 404；自定义页优先
// =========================================================================
runProperty('P34', 'Missing root 404.html falls back to the built-in page; other missing files do not', 1, static function (PropRng $r, int $t) {
    $root = APP_PATH . '404.html';
    $got = \App\Service\System\AddonService::fallbackSource($root);
    $theme404 = APP_PATH . 'template/' . (function_exists('setting_get') ? \App\Service\System\TemplateService::currentTheme() : 'default') . '/html/404.html';
    $want = is_file($root) ? $root : (is_file($theme404) ? $theme404 : APP_PATH . 'core/html/404.html');
    propAssert($got === $want, '404 resolved to ' . $got);
    propAssert(str_contains((string)file_get_contents(APP_PATH . 'core/html/404.html'), '404'), 'built-in 404 page is empty');
    foreach (array(APP_PATH . 'route/vod.php', APP_PATH . 'template/x/404.html', APP_PATH . 'no-such.html') as $f) {
        propAssert(\App\Service\System\AddonService::fallbackSource($f) === $f, 'unrelated path was redirected: ' . $f);
    }
});

// =========================================================================
// P35: 采集跳过必须有原因：绑定待确认与主动不绑定要分开，完成文案不得掩盖整页未入库
// =========================================================================
runProperty('P35', 'Collection reports skipped items and tells pending bindings from unbound ones', 1, static function (PropRng $r, int $t) {
    $cat = \App\Service\Collection\CollectionCategoryService::class;
    $index = array('ids' => array(5 => 1), 'names' => array(), 'legacy' => array(), 'pending' => array('电影' => 1), 'pendingIds' => array(7 => '旧名'));
    propAssert($cat::bindingPending($index, array('type_id' => 1, 'type_name' => '电影')), 'pending by name missed');
    propAssert($cat::bindingPending($index, array('type_id' => '7', 'type_name' => '新名')), 'pending by source id missed');
    propAssert(!$cat::bindingPending($index, array('type_id' => 9, 'type_name' => '综艺')), 'deliberately unbound category reported as pending');
    propAssert(!$cat::bindingPending($index, array('type_id' => array(), 'type_name' => null)), 'malformed source row must not be pending');

    $svc = \App\Service\Collection\CollectionScheduleService::class;
    $p = $svc::addSkipped(array('done' => 1), array('confirm' => 3));
    $p = $svc::addSkipped($p, array('confirm' => 2, 'unbound' => 4, 'origin' => 1, 'player' => 6));
    propAssert($p['skipped'] === array('confirm' => 5, 'origin' => 1, 'unbound' => 4, 'player' => 6) && $p['done'] === 1, 'skipped counts not accumulated across pages');
    $text = $svc::skipText($p);
    // player：源站线路在本站没有对应播放器的新片不入库，完成提示必须说出来
    foreach (array('5 条', '4 条', '1 条', '6 条', '待确认', '未绑定', '播放器') as $part) propAssert(str_contains($text, $part), "skip text lost '{$part}': {$text}");
    propAssert($svc::skipText(array()) === '' && $svc::skipText(array('skipped' => array('confirm' => 0))) === '', 'skip text shown although nothing was skipped');
});

// =========================================================================
// P36: 附件按分类筛选：视频和文章挂在子分类上，选父级必须覆盖全部下级，选子分类不得扩大
// =========================================================================
runProperty('P36', 'Attachment jobs filtered by a parent category cover its descendants', 1, static function (PropRng $r, int $t) {
    $rows = array();
    foreach (array(1 => 0, 2 => 0, 4 => 1, 5 => 1, 8 => 4, 9 => 2) as $cid => $cup) $rows[$cid] = array('cid' => (string)$cid, 'cup' => (string)$cup);
    $bk = array($GLOBALS['domain'] ?? null, $GLOBALS['catelist'] ?? null);
    $where = new ReflectionMethod(\App\Service\System\AttachmentJobService::class, 'where');
    if (PHP_VERSION_ID < 80100) $where->setAccessible(true);
    try {
        // 站群模式下 listCache() 直接使用全局分类表，测试不依赖数据库
        $GLOBALS['domain'] = array('site' => array('a.test' => array()));
        $build = static function (int $cid, array $catelist) use ($where): array {
            \App\Service\Content\CateService::deleteCache();
            $GLOBALS['catelist'] = $catelist;
            list($sql, $args) = $where->invoke(null, array('cid' => $cid, 'since' => 0, 'ids' => array()), 'vod', 0, 100);
            propAssert(substr_count($sql, '?') === count($args), "placeholders do not match arguments: {$sql}");
            $cids = array_slice($args, 2);
            sort($cids);
            return $cids;
        };
        propAssert($build(1, $rows) === array(1, 4, 5, 8), 'parent category missed its descendants');
        propAssert($build(4, $rows) === array(4, 8), 'middle category has the wrong scope');
        propAssert($build(5, $rows) === array(5), 'leaf category was widened');
        propAssert($build(77, $rows) === array(77), 'unknown category must not fall back to the whole site');
        propAssert($build(0, $rows) === array(), 'no category must mean no restriction');
        propAssert($build(1, array(1 => array('cid' => 1, 'cup' => 4), 4 => array('cid' => 4, 'cup' => 1))) === array(1, 4), 'circular parents must terminate');
    } finally {
        list($GLOBALS['domain'], $GLOBALS['catelist']) = $bk;
        \App\Service\Content\CateService::deleteCache();
    }
});

// =========================================================================
// P37: 友情链接在默认主题首页输出（转义、跳过无地址），增删后整页缓存立即失效
// =========================================================================
runProperty('P37', 'Friend links render escaped on the default home page and drop cached pages on change', 1, static function (PropRng $r, int $t) {
    $base = APP_PATH . 'template/default/html/';
    propAssert(str_contains((string)file_get_contents($base . 'index.html'), '{inc:public/link.html}'), 'home page does not include the friend links');
    $src = $base . 'public/link.html';
    propAssert(is_file($src), 'friend link partial is missing');
    require_once APP_PATH . 'core/model/view.php';
    $render = static function (array $vars) use ($src): string {
        extract($vars);
        ob_start();
        include _file($src);
        return (string)ob_get_clean();
    };
    // 后台列表要保留未填地址的友链（否则加得进、删不掉），只有前台跳过；预置缓存避免依赖数据库
    $ver = (int)cache_shared_get('link_cache_ver');
    $stored = array(array('id' => 1, 'name' => '没有地址', 'url' => ''), array('id' => 2, 'name' => 'A', 'url' => 'https://a.test/'));
    cache_set("friends_link_{$ver}_1_20", $stored, 60);
    propAssert(array_column(\App\Service\Content\LinkService::listCache(1, 20), 'id') === array(1, 2), 'admin list lost a link without an address');
    propAssert(array_column(\App\Service\Content\LinkService::frontList(1, 20), 'id') === array(2), 'front list kept a link without an address');
    $show = static function (array $rows): array {
        $ver = (int)cache_shared_get('link_cache_ver');
        cache_set("friends_link_{$ver}_1_50", $rows, 60);
        return array('linklist' => \App\Service\Content\LinkService::frontList(1, 50));
    };
    $html = $render($show(array(
        array('name' => 'A&B <b>"x"', 'url' => 'https://a.test/?x=1&y=2'),
        array('name' => '没有地址', 'url' => ''),
    )));
    propAssert(str_contains($html, 'href="https://a.test/?x=1&amp;y=2"') && str_contains($html, 'A&amp;B &lt;b&gt;&quot;x&quot;'), 'link is missing or not escaped: ' . $html);
    propAssert(!str_contains($html, '没有地址') && substr_count($html, '<a ') === 1, 'link without an address was rendered');
    foreach (array($show(array()), array(), $show(array(array('name' => 'x', 'url' => '')))) as $vars) {
        propAssert(trim($render($vars)) === '', 'empty friend link section was rendered');
    }
    $before = cache_get('page_content_ver');
    \App\Service\Content\LinkService::deleteCache();
    propAssert(cache_get('page_content_ver') !== $before, 'cached home page survives a friend link change');
});

// =========================================================================
// P38: 安装页「已安装」提示必须指向安装程序实际写入的位置（data/），否则照着做找不到文件
// =========================================================================
runProperty('P38', 'Already-installed hints name the files the installer actually writes', 1, static function (PropRng $r, int $t) {
    foreach (array('zh_cn', 'en_us') as $name) {
        $lang = include APP_PATH . 'core/lang/' . $name . '.php';
        foreach (array('already_installed' => 'install.lock', 'installed_tips' => 'config.php') as $key => $file) {
            propAssert(str_contains($lang[$key], 'data/' . $file), "{$name}.{$key} does not mention data/{$file}");
            propAssert(str_contains($lang[$key], 'core/config/' . $file), "{$name}.{$key} lost the older location core/config/{$file}");
        }
    }
});

// =========================================================================
// P39: 目录搬移必须能跨文件系统（Docker 里 runtime/plugins/template 是各自独立的卷，rename 目录必失败）
// =========================================================================
runProperty('P39', 'Moving a directory works across filesystems and leaves both sides clean on failure', 1, static function (PropRng $r, int $t) {
    $tree = static function (string $dir): array {
        $out = array();
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) $out[str_replace('\\', '/', substr($f->getPathname(), strlen($dir)))] = file_get_contents($f->getPathname());
        ksort($out);
        return $out;
    };
    $bases = array();
    foreach (array($GLOBALS['conf']['cache_path'] ?? '', APP_PATH . 'runtime/cache', sys_get_temp_dir(), '/dev/shm') as $base) {
        if ('' === $base || !is_dir($base) || !is_writable($base)) continue;
        $bases[(int)stat($base)['dev']] = rtrim($base, '/\\');
    }
    $bases = array_values($bases);
    $id = 'p39_' . getmypid() . '_' . bin2hex(random_bytes(3));
    foreach ($bases as $from) foreach ($bases as $to) {
        $a = $from . '/' . $id . '_a';
        $b = $to . '/' . $id . '_b';
        try {
            mkdir($a . '/x/sub', 0755, true);
            mkdir($b, 0755, true);
            file_put_contents($a . '/x/conf.json', '{"v":1}');
            file_put_contents($a . '/x/.htaccess', 'deny');
            file_put_contents($a . '/x/sub/empty.txt', '');
            $want = $tree($a . '/x');
            propAssert(true === xn_move_dir($a . '/x', $b . '/y'), "move {$from} -> {$to} failed");
            propAssert($tree($b . '/y') === $want && count($want) === 3, 'moved tree differs from the source');
            propAssert(array_diff(scandir($a), array('.', '..')) === array(), 'source left files behind');
            propAssert(array_values(array_diff(scandir($b), array('.', '..'))) === array('y'), 'target left temporary files behind');
            // 目标已存在、目标父目录不存在：拒绝，且源目录原样保留
            mkdir($a . '/x');
            file_put_contents($a . '/x/new.txt', 'n');
            propAssert(false === xn_move_dir($a . '/x', $b . '/y') && $tree($b . '/y') === $want, 'existing target was overwritten');
            propAssert(false === xn_move_dir($a . '/x', $b . '/missing/y'), 'move into a missing parent reported success');
            propAssert($tree($a . '/x') === array('/new.txt' => 'n'), 'source was damaged by a failed move');
        } finally {
            rmdir_recusive($a);
            rmdir_recusive($b);
        }
    }
});

// 测试用：把指定钩子/覆盖文件注入编译清单，走真实编译流程
$withAddonManifest = static function (array $hooks, array $overwrites, callable $fn) {
    $class = \App\Service\System\AddonService::class;
    $m = $class::loadManifest();
    $prop = new ReflectionProperty($class, 'manifestCache');
    if (PHP_VERSION_ID < 80100) $prop->setAccessible(true);
    $prop->setValue(null, array_merge($m, array(
        'hooks_sig' => md5(serialize(array($hooks, $overwrites))),
        'enabled_paths' => array('selftest' => array('enable' => 1, 'installed' => 1)),
        'hooks' => $hooks,
        'overwrites' => $overwrites,
    )));
    try {
        return $fn();
    } finally {
        $prop->setValue(null, $m);
    }
};

// =========================================================================
// P40: 模板位钩子：纯 HTML 原样输出；单个钩子写坏只跳过它，不得让整页变空白
// =========================================================================
runProperty('P40', 'Template hooks accept plain HTML and a broken hook never blanks the page', 1, static function (PropRng $r, int $t) use ($withAddonManifest) {
    require_once APP_PATH . 'core/model/view.php';
    $dir = sys_get_temp_dir() . '/p40_' . getmypid() . '_' . bin2hex(random_bytes(3));
    mkdir($dir, 0755, true);
    $render = static function (array $bodies) use ($dir, $withAddonManifest): string {
        static $n = 0;
        $n++;
        $paths = array();
        foreach ($bodies as $i => $body) {
            file_put_contents($paths[] = "{$dir}/h{$n}_{$i}.php", $body);
        }
        $src = "{$dir}/page{$n}.html";
        file_put_contents($src, 'HEAD<!--{hook p40_test.php}-->TAIL');
        return $withAddonManifest(array('p40_test.php' => $paths), array(), static function () use ($src): string {
            $tmp = _file($src);
            try {
                ob_start();
                include $tmp;
                return (string)preg_replace('#\s+#', ' ', (string)ob_get_clean());
            } finally {
                @unlink($tmp);
                @unlink($tmp . '.meta');
            }
        });
    };
    try {
        foreach (array(
            'plain html' => array("<?php exit;?><i>x</i>", '<i>x</i>'),
            'html then php' => array("<?php exit;?>\n<b><?php echo 1+1; ?></b>", '<b>2</b>'),
            'plain text' => array("<?php exit;?>hello", 'hello'),
            'wrapped php' => array("<?php exit;?><?php echo 'w'; ?>", 'w'),
            'bare php' => array("<?php exit;\necho 'b';", 'b'),
            'bare php with closing tag' => array("<?php exit; echo 'c' ?>", 'c'),
            'bare php after a closed header' => array("<?php exit;?>\nif (1) { echo 'd'; }", 'd'),
            'bare php after a closed header, closing tag' => array("<?php exit;?>\nif (1) { ?><b>f</b><?php } ?>", '<b>f</b>'),
            'bare php ending in a comment' => array("<?php exit;\necho 'e'; // note", 'e'),
        ) as $label => $case) {
            $out = $render(array($case[0]));
            propAssert(trim((string)preg_replace('#^HEAD|TAIL$#', '', $out)) === $case[1] && str_starts_with($out, 'HEAD') && str_ends_with($out, 'TAIL'), "{$label}: got " . $out);
        }
        $out = $render(array("<?php exit;?><?php if (", "<?php exit;?><u>ok</u>"));
        propAssert(str_starts_with($out, 'HEAD') && str_ends_with($out, 'TAIL'), 'a broken hook blanked the page: ' . $out);
        propAssert(str_contains($out, '<u>ok</u>') && !str_contains($out, 'if ('), 'broken hook leaked, or took a healthy hook down with it: ' . $out);
        // 单独合法、拼接后才坏（字符串里含标签字面量，计数失衡）：同样不得空白
        $out = $render(array("<?php exit;?><?php echo strlen('<?php <?php'); "));
        propAssert(str_starts_with($out, 'HEAD') && str_ends_with($out, 'TAIL'), 'an unbalanced hook blanked the page: ' . $out);
    } finally {
        rmdir_recusive($dir);
    }
});

// =========================================================================
// P41: 插件 overwrite 对被 {inc:} / <template include> 引入的子模板同样生效
// =========================================================================
runProperty('P41', 'Plugin overwrites apply to included sub-templates', 1, static function (PropRng $r, int $t) use ($withAddonManifest) {
    require_once APP_PATH . 'core/model/view.php';
    $rel = 'template/default/html/public/link.html';
    $ow = sys_get_temp_dir() . '/p41_' . getmypid() . '_' . bin2hex(random_bytes(3)) . '.html';
    file_put_contents($ow, '<i>P41</i><?php echo "raw"; ?>');
    try {
        $inc = static function () use ($rel): array {
            $deps = array();
            $html = process_inc(array('', 'public/link.html'), APP_PATH . 'template/default/html', true, $deps);
            $tpl = \App\Service\System\AddonService::includeTemplateCallback(array('', $rel, ''));
            return array($html, $tpl, array_keys($deps));
        };
        list($html, $tpl, $deps) = $withAddonManifest(array(), array($rel => $ow), $inc);
        propAssert(trim($html) === '<i>P41</i>', '{inc:} ignored the overwrite or kept raw PHP: ' . $html);
        propAssert(trim($tpl) === '<i>P41</i>', '<template include> ignored the overwrite or kept raw PHP: ' . $tpl);
        propAssert($deps === array($ow), 'the overwrite is not tracked as a dependency');
        list($html, $tpl, $deps) = $withAddonManifest(array(), array(), $inc);
        propAssert(str_contains($html, 'linklist') && str_contains($tpl, 'linklist'), 'original sub-template is gone without an overwrite');
    } finally {
        @unlink($ow);
    }
});

// =========================================================================
// P42: 升级清理清单不得删除站长正在使用的插件
// =========================================================================
runProperty('P42', 'Upgrade cleanup keeps files of installed plugins', 1, static function (PropRng $r, int $t) {
    $list = include APP_PATH . 'core/config/upgrade_deleted.php';
    // 插件本体和它放在 static/ 下的配套文件同进退
    $plugin = array_values(array_filter($list, static function ($f) { return str_starts_with($f, 'plugins/live/') || str_starts_with($f, 'static/live/'); }));
    propAssert(count($plugin) > 0, 'the list no longer mentions the retired plugin');
    $keep = static function (array $state) use ($list): array {
        return \App\Service\System\CloudOpsService::retiredFilesToDelete($list, $state);
    };
    foreach (array(array('installed' => 1, 'enable' => 1), array('installed' => 1, 'enable' => 0)) as $flags) {
        propAssert(array_values(array_diff($list, $keep(array('live' => $flags)))) === $plugin, 'an installed plugin would lose files, or other retired files are kept');
    }
    foreach (array(array(), array('live' => array('installed' => 0, 'enable' => 0)), array('live2' => array('installed' => 1, 'enable' => 1))) as $state) {
        propAssert($keep($state) === $list, 'files of a plugin that is not installed must still be cleaned up');
    }
});

// =========================================================================
// P43: 后台文本参数按字符截断（与 varchar(N) 同口径），不得把中文按字节砍短
// =========================================================================
runProperty('P43', 'Admin text parameters are limited in characters, not bytes', 1, static function (PropRng $r, int $t) {
    global $conf;
    require_once APP_PATH . 'core/admin/admin.func.php';
    $bk = array($_GET, $_POST, $_REQUEST);
    try {
        $_GET = $_REQUEST = array('area' => '中国大陆香港台湾', 'name' => str_repeat('长', 40), 'ctl' => " a\r\nb\0 ");
        propAssert(admin_param_text('area', '', 20) === '中国大陆香港台湾', 'an 8-character value was cut by a 20-character limit');
        propAssert(admin_param_text('name', '', 24) === str_repeat('长', 24), 'the limit is not counted in characters');
        propAssert(admin_param_text('ctl', '', 0) === 'ab', 'control characters must still be removed');
    } finally {
        list($_GET, $_POST, $_REQUEST) = $bk;
    }
});

// =========================================================================
// P44: 快速入库「更新」不得用来源缺失的资料清空本地内容，也不得把本地海报换成外链
// =========================================================================
runProperty('P44', 'Fast import updates never blank local metadata', 1, static function (PropRng $r, int $t) {
    // 用真实的 KV 读取函数，存储设置直接放进请求内缓存，不碰数据库
    function_exists('kv_get') || require_once APP_PATH . 'core/model/kv.php';
    $kv =& kv_request_cache();
    $kv['attachment_storage'] = array('backend' => 'ftp', 'public_url' => 'https://ftp.example.com/img');
    try {
    $m = new \ReflectionMethod(\App\Service\Collection\ApiExecutionService::class, 'fastVideoUpdate');
    PHP_VERSION_ID < 80100 and $m->setAccessible(true);
    $info = array('vid' => 1, 'cid' => 4, 'name' => 'A', 'pic' => 'upload/a.jpg', 'actor' => '甲', 'director' => '乙', 'writer' => '丙', 'blurb' => '简介', 'content' => '<p>正文</p>',
        'remarks' => '更新至3集', 'area' => '大陆', 'lang' => '国语', 'year' => '2020', 'douban_id' => 9, 'douban_score' => '8.1', 'en' => 'a', 'letter' => 'A', 'uptime' => '2024-01-01', 'vod_id' => 5);
    $run = static function (array $source, string $scope, array $row) use ($m): array {
        $source += array_fill_keys(explode(',', 'type_name,vod_id,vod_name,vod_en,vod_sub,vod_letter,vod_status,vod_hits,vod_total,vod_serial,vod_actor,vod_director,vod_writer,vod_blurb,vod_remarks,vod_area,vod_lang,vod_year,vod_douban_id,vod_douban_score,vod_content,vod_pic,vod_play_from,vod_play_url,vod_play_server,vod_play_note'), '');
        $state = array();
        return $m->invokeArgs(null, array($source, array('arr' => array('cid' => 4)), $row, $scope, array(), 'x', &$state));
    };
    foreach (array('content', 'meta') as $scope) {
        $u = $run(array('vod_name' => 'A', 'vod_id' => 5), $scope, $info);
        propAssert($u === array(), "scope {$scope} blanked: " . implode(',', array_keys($u)));
    }
    $u = $run(array('vod_name' => 'A', 'vod_id' => 5, 'vod_pic' => 'https://img.example.com/x.jpg', 'vod_actor' => '丁'), 'content', $info);
    propAssert(!isset($u['pic']) && ($u['actor'] ?? '') === '丁', 'a stored poster was replaced, or a real change was dropped');
    $u = $run(array('vod_name' => 'A', 'vod_id' => 5, 'vod_pic' => 'https://img.example.com/x.jpg'), 'content', array('pic' => 'https://old.example.com/o.jpg') + $info);
    propAssert(($u['pic'] ?? '') === 'https://img.example.com/x.jpg', 'a remote poster can no longer be refreshed');
    $u = $run(array('vod_name' => 'A', 'vod_id' => 5, 'vod_pic' => 'https://img.example.com/x.jpg'), 'content', array('pic' => 'https://ftp.example.com/img/o.jpg') + $info);
    propAssert(!isset($u['pic']), 'a poster already stored on our FTP was replaced');
    } finally {
        // 还原请求内缓存，不影响后面的用例
        unset($kv['attachment_storage']);
    }
});

// =========================================================================
// P45: 已确认来源的影片改了年份/豆瓣编号仍应继续更新；换成另一部影片仍须停下
// =========================================================================
runProperty('P45', 'A verified source keeps updating after its year or Douban id changes', 1, static function (PropRng $r, int $t) {
    $row = array('vid' => 7, 'name' => '甲片', 'year' => '2023', 'douban_id' => 100, 'play_from' => '', 'play_url' => '', '_manual_cid' => 0);
    $ctx = array('known' => array(5 => array(7 => 7)), 'pending' => array(), 'review' => array(), 'excluded' => array(), 'evidence' => array(5 => array('vod_year' => '2023', 'vod_douban_id' => 100)), 'rows' => array(7 => $row), 'byName' => array('甲片' => array(7 => 7)));
    $resolve = static function (array $item, array $c): array { return \App\Service\Collection\VideoOriginService::resolve($item + array('vod_id' => 5), $c); };
    foreach (array(array('vod_year' => '2024', 'vod_douban_id' => 100), array('vod_year' => '2023', 'vod_douban_id' => 200), array('vod_year' => '2024', 'vod_douban_id' => 200)) as $i => $change) {
        foreach (array($ctx, array('pending' => array(5 => array(7 => 7))) + $ctx) as $j => $c) {
            $o = $resolve(array('vod_name' => '甲片') + $change, $c);
            propAssert(($o['row']['vid'] ?? 0) === 7 && !$o['blocked'], "change {$i}/{$j} stopped updates");
        }
    }
    $o = $resolve(array('vod_name' => '乙片', 'vod_year' => '2024', 'vod_douban_id' => 200), $ctx);
    propAssert($o['row'] === null && $o['blocked'], 'a different film under the same id must be held back');
    // 站长改过片名的影片：片名对不上，但播放地址仍是同一批，也算同一部
    $same = array('rows' => array(7 => array('name' => '站长起的名', 'play_from' => 'm3u8', 'play_url' => '第1集$https://a.test/1.m3u8') + $row)) + $ctx;
    $o = $resolve(array('vod_name' => '甲片', 'vod_year' => '2024', 'vod_play_from' => 'm3u8', 'vod_play_url' => '第1集$https://a.test/1.m3u8#第2集$https://a.test/2.m3u8'), $same);
    propAssert(($o['row']['vid'] ?? 0) === 7 && !$o['blocked'], 'a renamed film sharing play addresses stopped updates');
    $o = $resolve(array('vod_name' => '乙片', 'vod_year' => '2024', 'vod_play_from' => 'm3u8', 'vod_play_url' => '第1集$https://a.test/9.m3u8'), $same);
    propAssert($o['row'] === null && $o['blocked'], 'no shared address and another name must be held back');
    $o = $resolve(array('vod_name' => '甲片', 'vod_year' => '2024'), array('pending' => array(5 => array(7 => 7)), 'review' => array(5 => array(7 => 7))) + $ctx);
    propAssert($o['blocked'], 'a category awaiting review must stay blocked');
});

// =========================================================================
// P46: 源站一条坏数据（非对象、字段为数组）不得拖垮整页
// =========================================================================
runProperty('P46', 'Malformed collection items are dropped or flattened, not fatal', 1, static function (PropRng $r, int $t) {
    $rows = \App\Service\Collection\ApiExecutionService::normalizeSourceRows(array(
        null, 'oops', 3, array('vod_id' => 1, 'vod_name' => '甲', 'vod_area' => array('大陆', '香港'), 'vod_year' => null, 'vod_content' => array('a' => array('x')), 'vod_lang' => true),
        array('vod_id' => 2, 'vod_name' => '乙', 'dl' => array('m3u8' => '第1集$https://a.test/1.m3u8', 'bad' => array('x'))),
    ), 'videolist');
    propAssert(count($rows) === 2 && array_keys($rows) === array(0, 1), 'non-object items must be dropped');
    propAssert($rows[0]['vod_area'] === '大陆,香港' && $rows[0]['vod_year'] === '' && $rows[0]['vod_content'] === '' && $rows[0]['vod_lang'] === '1', 'fields must be flattened to text: ' . json_encode($rows[0], JSON_UNESCAPED_UNICODE));
    propAssert($rows[0]['type_name'] === '', 'a missing category name must not be undefined');
    propAssert($rows[1]['vod_play_from'] === 'm3u8' && $rows[1]['vod_play_url'] === '第1集$https://a.test/1.m3u8', 'dl groups are expanded without the broken one');
});

// =========================================================================
// P47: 没写「名称$」的裸播放地址也要能播放，集号保持连续
// =========================================================================
runProperty('P47', 'Bare play addresses without an episode name stay playable', 1, static function (PropRng $r, int $t) {
    $data = \App\Service\Content\VideoService::playData('mockm3u8', 'https://a.test/1.m3u8#第2集$https://a.test/2.m3u8##https://a.test/3.mp4?t=a$b', '', 9);
    $info = $data[0]['info'];
    propAssert(array_column($info, 'play_url') === array('https://a.test/1.m3u8', 'https://a.test/2.m3u8', 'https://a.test/3.mp4?t=a$b'), 'addresses: ' . json_encode(array_column($info, 'play_url')));
    propAssert(array_column($info, 'name') === array('第1集', '第2集', '第3集') && array_column($info, 'n') === array(1, 2, 3), 'names: ' . json_encode(array_column($info, 'name'), JSON_UNESCAPED_UNICODE));
});

// =========================================================================
// P48: 登录失败计数的「账号名」与「用户编号」两组键不得互相冒充
// =========================================================================
runProperty('P48', 'A user name cannot occupy another account uid throttle key', 1, static function (PropRng $r, int $t) {
    foreach (array('', 'admin_') as $scope) {
        foreach (array('uid_1', 'uid_7', 'name_uid_1', '1') as $name) {
            propAssert(login_account_key($scope, $name) !== login_uid_key($scope, (int)preg_replace('/\D/', '', $name)), "{$scope}{$name} collides");
        }
        propAssert(strpos(login_account_key($scope, 'x'), login_uid_key($scope, 0)) === false, 'prefixes overlap');
    }
    propAssert(login_account_key('', 'a') !== login_account_key('admin_', 'a'), 'front and admin counters must stay separate');
});

// =========================================================================
// P49: 越界页码判定
// =========================================================================
runProperty('P49', 'Pages past the last one are recognised as missing', 1, static function (PropRng $r, int $t) {
    foreach (array(array(1, 0, 20, false), array(2, 0, 20, true), array(1, 5, 20, false), array(2, 20, 20, true), array(2, 21, 20, false), array(3, 21, 20, true), array(2, 5, 0, false)) as $c) {
        propAssert(page_out_of_range($c[0], $c[1], $c[2]) === $c[3], json_encode($c));
    }
});

// =========================================================================
// P50: 安装器允许的管理员名，后台编辑时必须同样合法
// =========================================================================
runProperty('P50', 'Installer admin names pass the normal user name check', 1, static function (PropRng $r, int $t) {
    $src = (string)file_get_contents(APP_PATH . 'core/install/index.php');
    propAssert(preg_match('/preg_match\(\'(#\^\[[^\']+\{2,(\d+)\}\$#D?)\', \$adminuser/', $src, $mm) === 1, 'installer name rule not found');
    for ($n = 2; $n <= 40; $n++) {
        $name = str_repeat('a', $n);
        propAssert(preg_match($mm[1], $name) === 0 || is_username($name), "installer accepts a {$n}-character name that cannot be edited later");
    }
});

// =========================================================================
// P51: 弹幕按集区分；旧弹幕（没有集号）只归第 1 集
// =========================================================================
runProperty('P51', 'Danmaku are selected per episode', 1, static function (PropRng $r, int $t) {
    $cond = static function (int $ep, bool $ready): array { return \App\Service\Content\DanmuService::listCondition(9, $ep, $ready); };
    propAssert($cond(3, true) === array('vid' => 9, 'status' => 1, 'ep' => 3), 'episode filter missing');
    propAssert($cond(1, true) === array('vid' => 9, 'status' => 1, 'ep' => array(0, 1)), 'legacy rows belong to episode 1');
    propAssert($cond(3, false) === array('vid' => 9, 'status' => 1), 'sites not upgraded yet must keep working');
    propAssert($cond(0, true) === array('vid' => 9, 'status' => 1), 'old cached player pages send no episode');
});

// =========================================================================
// P52: 出站跳转 301/302/303 后必须是真正的 GET
// =========================================================================
runProperty('P52', 'Redirected requests are sent as GET without a body', 1, static function (PropRng $r, int $t) {
    $src = (string)file_get_contents(APP_PATH . 'core/func/http.php');
    $start = strpos($src, 'function outbound_curl_exec');
    $body = substr($src, (int)$start, strpos($src, "\n}", (int)$start) - (int)$start);
    // POSTFIELDS 会把 cURL 重新切回 POST，因此 HTTPGET 必须是每一处清空载荷的最后一步
    $opts = array();
    if (preg_match_all('/curl_setopt\(\$ch, CURLOPT_(POSTFIELDS|HTTPGET)\b/', $body, $mm)) $opts = $mm[1];
    propAssert($opts !== array() && end($opts) === 'HTTPGET', 'the payload is cleared after switching to GET');
    foreach ($opts as $i => $o) propAssert($o !== 'POSTFIELDS' || ($opts[$i + 1] ?? '') === 'HTTPGET', 'POSTFIELDS is not followed by HTTPGET');
});

// =========================================================================
// P53: 内网 ES 只对配置文件登记的那一个地址放行，且页面能说清为什么连不上
// =========================================================================
runProperty('P53', 'A private ES host is reachable only when its exact origin is configured', 1, static function (PropRng $r, int $t) {
    $old = App::get('conf');
    $set = static function (array $add) use ($old) { $c = $add + $old; App::set('conf', $c); $_SERVER['conf'] = $c; return $c; };
    try {
        $c = $set(array('es' => array('host' => 'http://127.0.0.1:9200')));
        $p = null;
        propAssert(!outbound_url_safe('http://127.0.0.1:9200/_bulk', true, $p, 'es'), 'private hosts stay blocked by default');
        propAssert(str_contains(\App\Service\System\ElasticService::blockedHint($c), "'es_private_origin' => 'http://127.0.0.1:9200'"), 'the settings page must name the line to add');
        $c = $set(array('es' => array('host' => 'http://127.0.0.1:9200'), 'es_private_origin' => 'http://127.0.0.1:9200/'));
        propAssert(outbound_url_safe('http://127.0.0.1:9200/_bulk', true, $p, 'es'), 'the configured origin is still blocked');
        propAssert(\App\Service\System\ElasticService::blockedHint($c) === '', 'no hint once it is reachable');
        foreach (array(array('http://127.0.0.1:9201/', 'es'), array('https://127.0.0.1:9200/', 'es'), array('http://127.0.0.1:9200/', ''), array('http://127.0.0.1:9200/', 'cloud'), array('http://10.0.0.1:9200/', 'es')) as $x) {
            propAssert(!outbound_url_safe($x[0], true, $p, $x[1]), "{$x[0]} with context '{$x[1]}' must stay blocked");
        }
    } finally {
        App::set('conf', $old); $_SERVER['conf'] = $old;
    }
});

// =========================================================================
// P54: SQL 写进日志时不带口令散列（安装阶段的 db_exec、线上恒写的 db_error 同一出口）
// =========================================================================
runProperty('P54', 'SQL written to the log never carries a password hash', 1, static function (PropRng $r, int $t) {
    $old = App::get('conf');
    $dir = sys_get_temp_dir() . '/nncms_p54_' . getmypid() . '_' . mt_rand();
    mkdir($dir, 0700);
    App::set('conf', array('log_path' => $dir . '/') + $old);
    $bcrypt = password_hash('E2e-Passw0rd', PASSWORD_BCRYPT, array('cost' => 4));
    $md5 = md5('legacy');
    $tail = ", `email`='a@example.com' WHERE `uid`='1'";
    try {
        foreach (array(
            "UPDATE nncms_user SET `username`='it\\'s', `password`='$bcrypt', `salt`='s4ltvalue'" . $tail,
            "UPDATE nncms_user SET password = '$md5', salt='s4ltvalue'" . $tail,
            "UPDATE nncms_user SET `password`='a\\'s4ltvalue''$md5'" . $tail,
            "INSERT INTO `nncms_user` (`gid`,`password`,`email`) VALUES ('1','$bcrypt','a@example.com')",
        ) as $i => $sql) {
            foreach (glob($dir . '/*/*.php') as $f) unlink($f);
            xn_log('SQL:' . $sql . "\r\nerrno: 1062, errstr: Duplicate entry", 'db_error');
            $log = implode('', array_map('file_get_contents', glob($dir . '/*/db_error.php')));
            propAssert(str_contains($log, 'nncms_user'), "#$i was not logged at all");
            foreach (array($bcrypt, substr($bcrypt, 8), $md5, 's4ltvalue') as $secret) propAssert(!str_contains($log, $secret), "#$i still carries a secret: $log");
            propAssert(str_contains($log, 'a@example.com') && str_contains($log, 'errno: 1062'), "#$i lost the rest of the statement: $log");
        }
        foreach (glob($dir . '/*/*.php') as $f) unlink($f);
        $plain = "UPDATE nncms_vod SET `name`='the password story', `pic`='\$2y.jpg' WHERE `vid`='7'";
        xn_log($plain, 'db_error');
        propAssert(str_contains(implode('', array_map('file_get_contents', glob($dir . '/*/db_error.php'))), $plain), 'ordinary SQL must stay readable');
    } finally {
        App::set('conf', $old);
        foreach (array_merge(glob($dir . '/*/*') ?: array(), glob($dir . '/{*,.htaccess}', GLOB_BRACE) ?: array()) as $f) is_dir($f) ? @rmdir($f) : @unlink($f);
        @rmdir($dir);
    }
});

// =========================================================================
// P55: 1.0.4 的采集片照抄源站 vod_status=1；内容升级完成前前台照常显示，完成后只放行「通过」
// =========================================================================
runProperty('P55', 'Videos collected by 1.0.4 stay visible until the content upgrade has run', 1, static function (PropRng $r, int $t) {
    $kv =& kv_request_cache();
    $old = $kv;
    $GLOBALS['catelist'] = array(4 => array('cid' => 4));
    $oldGroups = $GLOBALS['grouplist'] ?? null;
    $GLOBALS['grouplist'] = array(0 => array('allowread' => 1));
    $rows = array(1 => array('cid' => 4, 'status' => '0'), 2 => array('cid' => 4, 'status' => '1'), 3 => array('cid' => 4, 'status' => '2'), 4 => array('cid' => 4));
    try {
        foreach (array(array(null, array(0, 1), array(1, 2, 4)), array(1, array(0), array(1, 4))) as $case) {
            $kv['content_schema_v1'] = $case[0];
            $name = $case[0] ? 'upgraded' : 'not upgraded';
            propAssert(\App\Service\Content\ContentVisibilityService::videoStatuses() === $case[1], "$name: wrong status list");
            $seen = array_keys(array_filter($rows, array(\App\Service\Content\ContentVisibilityService::class, 'videoVisible')));
            propAssert($seen === $case[2], "$name: visible rows are " . implode(',', $seen));
            $list = $rows;
            \App\Service\Content\VideoService::listAccessFilter($list, 0);
            propAssert(array_keys($list) === $case[2], "$name: list filter kept " . implode(',', array_keys($list)));
            propAssert(array_keys(\App\Service\Content\ContentVisibilityService::filter($rows)) === $case[2], "$name: block filter disagrees");
        }
    } finally {
        $kv = $old;
        $GLOBALS['catelist'] = array();
        $GLOBALS['grouplist'] = $oldGroups;
    }
});

runProperty('P56', 'Category dropdowns list channels and lists of one model only, losing none', 1, static function (PropRng $r, int $t) {
    $row = static fn($cid, $cup, $model, $category) => array('cid' => $cid, 'cup' => $cup, 'model' => $model, 'category' => $category, 'name' => 'c' . $cid);
    $cates = array(1 => $row(1, 0, 0, 1), 2 => $row(2, 1, 0, 0), 3 => $row(3, 0, 1, 1), 4 => $row(4, 0, 0, 2), 5 => $row(5, 99, 0, 0), 6 => $row(6, 7, 0, 0), 7 => $row(7, 6, 0, 0));
    $ids = static fn(int $model) => array_map('intval', array_column(\App\Service\Content\CateService::contentOptions($cates, $model), 'cid'));
    $video = $ids(0);
    propAssert(array_slice($video, 0, 2) === array(1, 2), 'a child must follow its channel: ' . implode(',', $video));
    sort($video);
    propAssert($video === array(1, 2, 5, 6, 7), 'video options are ' . implode(',', $video));
    propAssert($ids(1) === array(3), 'article options are ' . implode(',', $ids(1)));
});

runProperty('P57', 'Summaries drop tags before cutting and never end in half an entity', 1, static function (PropRng $r, int $t) {
    propAssert(content_summary('<p><img src="/' . str_repeat('a', 200) . '.jpg"></p><p>正文</p>') === '正文', 'a leading image hides the text');
    propAssert(content_summary('<script>var a=1;</script>正文') === '正文', 'script code leaks into the summary');
    for ($n = 110; $n <= 122; $n++) {
        $cut = content_summary(str_repeat('字', $n) . '&quot;后面还有很多字后面还有很多字');
        propAssert(!preg_match('/&[^;]*$/', $cut) && mb_strlen($cut, 'UTF-8') <= 120, "half an entity after $n characters");
    }
    propAssert(content_summary('Q&A') === 'Q&A', 'a short text must stay as it is');
});

runProperty('P58', 'Every template of the default theme passes the template content gate', 1, static function (PropRng $r, int $t) {
    $root = dirname(__DIR__) . '/template/default/html';
    $files = array_merge(glob($root . '/*.html'), glob($root . '/public/*.html'));
    propAssert(count($files) > 20, 'theme files not found');
    foreach ($files as $f) {
        $found = \App\Service\System\LexicalSafetyService::scanTemplate((string)preg_replace('#<!--(?!\{hook\b)[\s\S]*?-->#', ' ', (string)file_get_contents($f)));
        propAssert(empty($found), basename($f) . ' would be dropped: ' . json_encode($found[0] ?? null));
    }
});

// =========================================================================
// P59: 出站主机名只认 ASCII 字面形态；curl 会改写的写法（%xx、非 ASCII）不得放行
// =========================================================================
runProperty('P59', 'Outbound hosts that cURL would rewrite are refused before DNS', 1, static function (PropRng $r, int $t) {
    foreach (array('http://a%62.evil.example/x', "http://\u{fc}.evil.example/", "http://evil\u{3002}example/", 'http://[fe80::1%25eth0]/', "https://\u{4e2d}\u{6587}.example/", 'http://a%2eb.example:8080/', 'http://a,b.example/') as $u) {
        propAssert(!outbound_url_safe($u, false), 'accepted ' . $u);
    }
    foreach (array('http://example.com/', 'https://cdn_1.example.com:8443/a?b=%20c', 'http://xn--tda.example/', 'http://example.com./', 'http://93.184.216.34/', 'https://[2606:4700:4700::1111]/', "https://example.com/\u{5c01}\u{9762}.jpg", 'http://example.com/%E5%B0%81.jpg') as $u) {
        propAssert(outbound_url_safe($u, false), 'refused ' . $u);
    }
});

// =========================================================================
// P60: 主题包内容闸按落盘后的真实字节判定；zip 目录里声明的大小不可信
// =========================================================================
runProperty('P60', 'A theme package is judged by the bytes that reach the disk', 1, static function (PropRng $r, int $t) {
    if (!class_exists('ZipArchive')) return;
    $base = sys_get_temp_dir() . '/p60_' . getmypid() . '_' . bin2hex(random_bytes(3));
    mkdir($base, 0755, true);
    // 返回 [压缩包内读到的内容, 解压后的闸结论]；$declared 是目录里声明的未压缩大小（NULL=如实声明）
    $try = static function (string $entry, string $body, ?int $declared) use ($base): array {
        static $n = 0;
        $n++;
        $zipFile = "{$base}/{$n}.zip";
        $files = $central = '';
        foreach (array(array('demo/conf.json', '{"name":"demo"}', null), array($entry, $body, $declared)) as $e) {
            $data = (string)gzdeflate($e[1]);
            $meta = pack('vvvvvVVVvv', 20, 0, 8, 0, 0x5a21, crc32($e[1]), strlen($data), $e[2] ?? strlen($e[1]), strlen($e[0]), 0);
            $central .= "PK\x01\x02" . pack('v', 0x031e) . $meta . pack('vvvVV', 0, 0, 0, 0100644 << 16, strlen($files)) . $e[0];
            $files .= "PK\x03\x04" . $meta . $e[0] . $data;
        }
        file_put_contents($zipFile, $files . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, 2, 2, strlen($central), strlen($files), 0));
        $zip = new ZipArchive();
        propAssert(true === $zip->open($zipFile), 'package does not open');
        $seen = $zip->getFromName($entry);
        mkdir($stage = "{$base}/s{$n}", 0755, true);
        propAssert($zip->extractTo($stage), 'package does not extract');
        $zip->close();
        return array($seen, \App\Service\System\TemplateService::extractedThemeError($stage, 'demo'));
    };
    try {
        $evil = "<h1>404</h1><?php echo 'MARK-'.(6*7);?>";
        list($seen, $why) = $try('demo/html/404.html', $evil, 0);
        propAssert('' === (string)$seen, 'the forged size no longer hides the content, the test proves nothing');
        propAssert('' !== $why, 'PHP hidden behind a forged size reached the theme directory');
        propAssert('' !== $try('demo/html/index.html', $evil, 12)[1], 'a truncated read hid the PHP part');
        propAssert('' !== $try('demo/html/index.html', '{if:system("id")}x{/if}', null)[1], 'a dangerous directive passed');
        propAssert('' !== $try('demo/js/x.php', '<?php echo 1;', null)[1], 'a php file passed');
        propAssert('' !== $try('demo/uninstall.php', '<?php system("id");', 0)[1], 'an unsafe lifecycle hook passed');
        propAssert('' === $try('demo/html/index.html', '<p>{h:$nncms.path}</p>', null)[1], 'a normal template was refused');
        propAssert('' === $try('demo/html/empty.html', '', null)[1], 'an empty template was refused');
        propAssert('' === $try('demo/css/a.css', 'a{color:red}', null)[1], 'a stylesheet was refused');
    } finally {
        rmdir_recusive($base);
    }
});

// =========================================================================
// P61: 主题自带的 404 页走模板管线：PHP 不执行，模板标签要编译
// =========================================================================
runProperty('P61', 'The theme 404 page is compiled as a template and never runs PHP', 1, static function (PropRng $r, int $t) use ($withAddonManifest) {
    if (is_file(APP_PATH . '404.html')) return; // 站长自定义页归站长，不受限制
    require_once APP_PATH . 'core/model/view.php';
    $page = sys_get_temp_dir() . '/p61_' . getmypid() . '_' . bin2hex(random_bytes(3)) . '.html';
    file_put_contents($page, "<h1>x404</h1><?php echo 'MARK-'.(6*7);?><a href=\"{h:\$nncms.path}\">home</a>");
    try {
        $out = $withAddonManifest(array(), array('template/default/html/404.html' => $page), static function (): string {
            $nncms = array('path' => '/sub/');
            $file = \App\Service\System\AddonService::includeFile(APP_PATH . '404.html');
            try {
                ob_start();
                include $file;
                return (string)ob_get_clean();
            } finally {
                if (!str_starts_with($file, APP_PATH . 'template/')) @unlink($file);
                @unlink($file . '.meta');
            }
        });
        propAssert(!str_contains($out, 'MARK-42'), 'PHP inside the theme 404 page was executed');
        propAssert(str_contains($out, '<h1>x404</h1>'), 'the theme 404 page is missing: ' . $out);
        propAssert(str_contains($out, 'href="/sub/"'), 'template tags are printed as text: ' . $out);
        propAssert(($GLOBALS['seo']['t'] ?? '') !== '', 'the theme 404 page has no title');
        // 默认主题：标题和栏目名必须转义输出（采集库里的存量数据未必转义过）
        foreach (array('art.html', 'public/vod_cid.html', 'public/vod_cate.html') as $f) {
            $src = (string)file_get_contents(APP_PATH . 'template/default/html/' . $f);
            propAssert(!preg_match('/\{\$(?:art\.name|data\[[^}]*name[^}]*)\}/', $src), 'raw name in ' . $f);
        }
    } finally {
        @unlink($page);
    }
});

// =========================================================================
// P62: 文章正文输出前再净化一次：存量脏数据不执行，正常正文原样保留
// =========================================================================
runProperty('P62', 'Article bodies are cleaned again on output without changing clean ones', 1, static function (PropRng $r, int $t) {
    $safe = static fn(string $s): string => \App\Service\Content\ArtService::safeContent($s);
    $bad = $safe('<p onclick="x()">a</p><svg onload=xss()></svg><script>xss()</script><a href="javascript:xss()">b</a><img src=x onerror=xss()>');
    propAssert(!preg_match('/onclick|onload|onerror|<svg|<script|javascript:/i', $bad) && str_contains($bad, 'a</p>'), 'stored markup still runs: ' . $bad);
    foreach (array(
        '<figure><img src="/upload/images/a.jpg" alt="t"><figcaption>图</figcaption></figure>',
        '<section><h2>标题</h2><p>正文 &amp; 更多</p><table><tbody><tr><td>1</td></tr></tbody></table></section>',
        '<pre><code>&lt;script&gt;alert(1)&lt;/script&gt;</code></pre>',
        '<p>1 &lt; 2 &amp;lt;b&amp;gt;</p>',
    ) as $ok) {
        propAssert($safe($ok) === $ok, 'clean body changed: ' . $ok . ' => ' . $safe($ok));
    }
    propAssert($safe('') === '', 'an empty body must stay empty');
});

// =========================================================================
// P63: 条件数组里的非法列名必须报错，不能悄悄丢掉使范围变宽；写语句不得没有条件
// =========================================================================
runProperty('P63', 'Invalid condition columns fail instead of widening the query', 1, static function (PropRng $r, int $t) {
    require_once APP_PATH . 'core/db/db.php';
    $db = new class(array('type' => 'mysql', 'master' => array('tablepre' => 'nncms_'))) extends PdoDriver {
        public array $ran = array();
        public function quote(string $val) { return "'" . addslashes($val) . "'"; }
        public function exec($sql) { $this->ran[] = $sql; return 1; }
    };
    $threw = static function (callable $fn): bool {
        try { $fn(); } catch (\InvalidArgumentException $e) { return true; }
        return false;
    };
    foreach (array('a b', 'uid`', "uid\n", 'v.uid', '1x', '', 0) as $bad) {
        $label = json_encode($bad);
        propAssert($threw(static fn() => (new QueryBuilder($db, 'nncms_vod'))->applyCond(array('cid' => 1, $bad => 2))), "applyCond dropped {$label}");
        propAssert($threw(static fn() => db_cond_to_sqladd(array('cid' => 1, $bad => 2), $db)), "db_cond_to_sqladd dropped {$label}");
        propAssert($threw(static fn() => db_delete('vod', array($bad => 2), $db)), "db_delete ran without {$label}");
        propAssert($threw(static fn() => db_update('vod', array($bad => 2), array('name' => 'x'), $db)), "db_update ran without {$label}");
    }
    propAssert($threw(static fn() => db_delete('vod', array(), $db)), 'db_delete accepted an empty condition');
    propAssert($threw(static fn() => db_update('vod', array(), array('name' => 'x'), $db)), 'db_update accepted an empty condition');
    propAssert($db->ran === array(), 'a refused statement reached the database: ' . implode(' | ', $db->ran));
    propAssert(!_db_is_valid_ident("uid\n") && _db_is_valid_ident('uid'), 'identifier check accepts a trailing newline');
    propAssert(db_cond_to_sqladd(array('uid' => 1, 'cid' => array(1, 2)), $db) === ' WHERE `uid`=1 AND `cid` IN (1,2)', 'valid conditions changed');
    propAssert(db_cond_to_sqladd(array(), $db) === '', 'an empty read condition must stay allowed');
    db_delete('kv', array('k' => 'a'), $db);
    propAssert(count($db->ran) === 1 && str_contains($db->ran[0], "WHERE `k`='a'"), 'a normal delete no longer runs');
});

// =========================================================================
// P64: 商店包签名必须绑定类型、目录和版本；只签摘要的旧签名不再接受（向量取自官方商店）
// =========================================================================
runProperty('P64', 'Store packages need a signature bound to type, name and version', 1, static function (PropRng $r, int $t) {
    if (!function_exists('sodium_crypto_sign_verify_detached')) return;
    defined('NNCMS_STORE_SIGN_PUBKEY') or define('NNCMS_STORE_SIGN_PUBKEY', 'hla6Qgn1BY8Jh0/8sqUvkPeRdQQE5vCwWUldmndhPjk=');
    $sha = 'f374037701da65ce52d5d5c87ff37e37efa779909d9d683c2dfe2baddfc111c8';
    $bare = 'dxGvcct5R7eAmnuXJYIqC97HmoIRcyLk3eGOasdA2+zEwxOHC92RzCZ/vbm9BeXtV7+pbhAzUJ3RzQMSJLQeAw==';
    $bound = 'h5fBCoXtZ0gFfG0F663r4bhMAB59d6HAudk+5auh6T8K2iNZ4fb7zB6BJReKjv/SDwkBgR/eOlEuwlsUny4lBA==';
    $chk = static fn(string $type, string $name, string $ver, string $sig, string $manifest): bool => \App\Service\System\CloudOpsService::verifyStorePackageSignature($type, $name, $ver, $sha, $sig, 0, $manifest)['ok'];
    propAssert($chk('plugin', 'sitenotice', '1.0.0', $bare, $bound), 'the official package is refused');
    propAssert($chk('plugin', 'sitenotice', '1.0.0', $bound, ''), 'a bound signature in the plain header is refused');
    propAssert(!$chk('plugin', 'sitenotice', '1.0.0', $bare, ''), 'a digest-only signature is accepted once the bound one is stripped');
    propAssert(!$chk('theme', 'stui', '', $bare, ''), 'a plugin package can be replayed as a theme');
    propAssert(!$chk('plugin', 'sitenotice', '0.9.0', $bare, $bound), 'the version is not bound');
});

// =========================================================================
// P65: 站点联系方式/Logo 与后台图片链接只允许安全协议
// =========================================================================
runProperty('P65', 'Links typed by editors cannot carry a script scheme', 1, static function (PropRng $r, int $t) {
    require_once APP_PATH . 'core/admin/admin.func.php';
    foreach (array('javascript:alert(1)', " JaVaScRiPt:alert(1)", "java\tscript:alert(1)", 'data:text/html,x', 'vbscript:x', "\x01javascript:x", 'file:///etc/passwd') as $u) {
        propAssert(!xn_url_scheme_ok($u), 'scheme accepted: ' . json_encode($u));
        propAssert(admin_link_url($u) === '', 'admin link kept ' . json_encode($u));
    }
    foreach (array('', '/upload/a.png', 'upload/a.png', 'https://a.example/x.png?u=a:b', 'HTTP://a.example/', '//cdn.example/x.png', './x.png', '#', '?a=b:c', 'tg') as $u) {
        propAssert(xn_url_scheme_ok($u), 'refused ' . $u);
        propAssert(admin_link_url($u) === $u, 'admin link changed ' . $u);
    }
    propAssert(xn_url_scheme_ok('tg://resolve?domain=x', array('http', 'https', 'tg')), 'an extra scheme cannot be allowed');
    foreach (array(array('logo' => 'javascript:alert(1)'), array('logo' => 'data:text/html,x'), array('tg' => 'javascript:alert(1)'), array('email' => 'javascript:alert(1)'), array('email' => 'not an address')) as $p) {
        $res = \App\Service\Admin\ConfigRuntimeService::saveWebsiteSettings($p, array());
        propAssert($res['success'] === false && $res['msg'] !== '', 'saved ' . json_encode($p));
    }
});

// =========================================================================
// P66: 播放线路代码写入前去掉 HTML 字符，读出时再过一次
// =========================================================================
runProperty('P66', 'Player codes leave the service without HTML characters', 1, static function (PropRng $r, int $t) {
    $rows = \App\Service\Content\VideoService::playData('m3u8"><svg onload=x()>$$$mockm3u8', '1$https://a.example/1.m3u8$$$1$https://a.example/2.m3u8', '', 7);
    propAssert(count($rows) === 2, 'lines lost');
    propAssert(!preg_match('/[<>"\'`]/', $rows[0]['from']), 'raw markup in the line code: ' . $rows[0]['from']);
    propAssert($rows[1]['from'] === 'mockm3u8' && $rows[1]['name'] === '测试源', 'a normal line code changed');
});

// =========================================================================
// P67: 反代/强制 HTTPS 下不把容器内部 SERVER_PORT 拼入公网 URL 或整页缓存，且缓存后缀与基址一一对应
// =========================================================================
runProperty('P67', 'Proxied HTTPS never leaks internal SERVER_PORT into URLs or shared page cache', 1, static function (PropRng $r, int $t) {
    $bakSrv = $_SERVER;
    $bakConf = $GLOBALS['conf'] ?? null;
    $bakAppConf = App::get('conf');
    try {
        $conf = array('site_host' => 'example.test', 'allowed_hosts' => 'example.test, example.test:8443', 'force_https' => 1, 'url_rewrite_on' => 0);
        $GLOBALS['conf'] = $conf;
        $_SERVER['conf'] = $conf;
        App::set('conf', $conf);
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['SERVER_NAME'] = 'example.test';
        $_SERVER['SERVER_PORT'] = 80;
        $_SERVER['HTTPS'] = 'off';

        $_SERVER['HTTP_HOST'] = 'example.test:80';
        $u80 = http_url_path();
        $c80 = page_cache_host_cacheable();
        propAssert($u80 === 'https://example.test/', 'internal :80 leaked into https URL: ' . $u80);
        propAssert($c80 === false, 'Host with internal :80 under forced https must not be cached');

        $_SERVER['HTTP_HOST'] = 'example.test';
        $uStd = http_url_path();
        $kStd = page_cache_site_suffix();

        $_SERVER['HTTP_HOST'] = 'example.test:8443';
        $u8443 = http_url_path();
        $k8443 = page_cache_site_suffix();
        propAssert($u8443 === 'https://example.test:8443/', 'explicitly allowed port 8443 lost: ' . $u8443);
        propAssert($uStd === 'https://example.test/' && $kStd !== $k8443, 'distinct ports shared the same page cache suffix');
    } finally {
        $_SERVER = $bakSrv;
        if ($bakConf !== null) $GLOBALS['conf'] = $bakConf;
        App::set('conf', $bakAppConf);
    }
});

// =========================================================================
// P68: xn_url_scheme_ok 解码字符实体后再判协议，防 &#106;avascript: 借 {h:...} 不二次编码穿透
// =========================================================================
runProperty('P68', 'HTML-entity-encoded script schemes are rejected while valid relative and CDN URLs pass', 1, static function (PropRng $r, int $t) {
    require_once APP_PATH . 'core/admin/admin.func.php';
    foreach (array(
        '&#106;avascript:alert(1)',
        '&#x6a;avascript:alert(1)',
        '&#106avascript:alert(1)',
        'javascript&colon;alert(1)',
        'java&#9;script:alert(1)',
        'j&#0;avascript:alert(1)',
        'data&#58;text/html,x',
        'vbscript&colon;x',
    ) as $bad) {
        propAssert(!xn_url_scheme_ok($bad), 'entity-encoded scheme accepted: ' . $bad);
        propAssert(admin_link_url($bad) === '', 'admin_link_url accepted entity scheme: ' . $bad);
        $res = \App\Service\Admin\ConfigRuntimeService::saveWebsiteSettings(array('tg' => $bad), array());
        propAssert($res['success'] === false, 'saveWebsiteSettings accepted entity scheme in tg: ' . $bad);
    }
    foreach (array('', '/upload/a.png', '//cdn.example/a.png', '?a=b:c', 'https://a.example/x?u=a:b', '@niuniu_channel') as $ok) {
        propAssert(xn_url_scheme_ok($ok, array('http', 'https', 'tg')), 'refused valid url: ' . $ok);
    }
});

// =========================================================================
// P69: 静态文件路由先归一化 // 与 \ 并拦截任意深度的点文件/受保护模板源目录
// =========================================================================
runProperty('P69', 'Static path check normalizes duplicate slashes, backslashes, and nested dotfiles', 1, static function (PropRng $r, int $t) {
    propAssert(function_exists('static_path_is_blocked'), 'static_path_is_blocked helper missing');
    if (!function_exists('static_path_is_blocked')) return;
    foreach (array(
        '/template/default//html/index.html',
        '/template/default\\html\\index.html',
        '/template/niuniucms_template1///html/video.html',
        '/plugins/demo//template/view.html',
        '/plugins/demo\\template\\view.html',
        '/upload/.hidden/a.jpg',
        '/static/js/.env',
        '/.env',
        '/core//core.php',
        '/runtime\\log\\a.php',
    ) as $blockedPath) {
        propAssert(static_path_is_blocked($blockedPath) === true, 'failed to block ' . $blockedPath);
    }
    foreach (array(
        '/static/js/app.js',
        '/template/default/css/style.css',
        '/template/niuniucms_template1/images/logo.svg',
        '/upload/vod/202612/a.jpg',
        '/favicon.ico',
        '/robots.txt',
    ) as $allowedPath) {
        propAssert(static_path_is_blocked($allowedPath) === false, 'wrongly blocked ' . $allowedPath);
    }
});

// =========================================================================
// P70: 模板保存期词法闸拦截 const.IDENT、param() 直读请求参数与多点号内层 .php 文件名
// =========================================================================
runProperty('P70', 'Template save gate blocks const.IDENT dot chains, param() calls, and inner .php filenames', 1, static function (PropRng $r, int $t) {
    foreach (array(
        '{if:true.APP_PATH}x{/if}',
        '{if:false.CORE_PATH}x{/if}',
        '{if:null.NNCMS_STORE_SIGN_PUBKEY}x{/if}',
        '{if:DEBUG.APP_PATH}x{/if}',
        '{if:param("x")}x{/if}',
    ) as $badTpl) {
        $found = \App\Service\System\LexicalSafetyService::scanTemplate($badTpl);
        propAssert(!empty($found), 'scanTemplate accepted ' . $badTpl);
    }
    foreach (array(
        '{if:!empty($video.name)}x{/if}',
        '{if:$nncms.path !== ""}x{/if}',
        '{if:DEBUG}x{/if}',
    ) as $goodTpl) {
        $found = \App\Service\System\LexicalSafetyService::scanTemplate($goodTpl);
        propAssert(empty($found), 'scanTemplate refused ' . $goodTpl . ': ' . json_encode($found));
    }
    $base = sys_get_temp_dir() . '/p70_' . getmypid() . '_' . bin2hex(random_bytes(3));
    mkdir($base . '/demo/images', 0755, true);
    file_put_contents($base . '/demo/conf.json', '{"name":"demo"}');
    file_put_contents($base . '/demo/images/shell.php.png', 'x');
    try {
        $err = \App\Service\System\TemplateService::extractedThemeError($base, 'demo');
        propAssert($err !== '', 'multi-dot inner .php.png filename passed extractedThemeError');
    } finally {
        rmdir_recusive($base);
    }
});

// =========================================================================
// P71: 富文本、后台图片、播放器解析与默认主题 iframe 统一拦截 // 与 /\ 协议相对逃逸
// =========================================================================
runProperty('P71', 'Rich text, media inputs, and player builder block // and /\\ protocol-relative URLs', 1, static function (PropRng $r, int $t) {
    $cleaned = xn_html_safe('<a href="//evil.example/a">1</a><img src="//evil.example/b.png"><a href="/vod-1.html">2</a><img src="/upload/ok.jpg">');
    propAssert(!str_contains($cleaned, '//evil.example'), 'xn_html_safe kept protocol-relative URL: ' . $cleaned);
    propAssert(str_contains($cleaned, '/vod-1.html') && str_contains($cleaned, '/upload/ok.jpg'), 'xn_html_safe dropped valid site-relative URL: ' . $cleaned);

    $built = player_parse_build('/{url}', 1, 1, 1, '/evil.example/frame');
    propAssert(!preg_match('#^[/\\\\]{2}#', $built), 'player_parse_build produced protocol-relative iframe URL: ' . $built);

    $defPlayer = (string)file_get_contents(APP_PATH . 'template/default/html/player.html');
    propAssert(!str_contains($defPlayer, 'src="{$player}"') && str_contains($defPlayer, 'src="{h:$player}"'), 'default player.html still outputs raw {$player} in iframe src');

    $defMsg = (string)file_get_contents(APP_PATH . 'template/default/html/message.html');
    propAssert(!str_contains($defMsg, '{$msg}') && str_contains($defMsg, '{h:$msg}'), 'default message.html still outputs raw {$msg}');
    for ($i = 1; $i <= 10; $i++) {
        $tDir = APP_PATH . 'template/niuniucms_template' . $i;
        if (!is_dir($tDir)) continue;
        $tMsg = (string)file_get_contents($tDir . '/html/message.html');
        propAssert(!str_contains($tMsg, '{$msg}') && str_contains($tMsg, '{h:$msg}'), "template{$i} message.html still outputs raw {\$msg}");
        $tPage = (string)file_get_contents($tDir . '/html/page.html');
        propAssert(!str_contains($tPage, '$cate.seo_des'), "template{$i} page.html still leaks \$cate.seo_des on empty content");
        $tJs = (string)file_get_contents($tDir . '/js/theme.js');
        propAssert(str_contains($tJs, '(?![\/\\\\])'), "template{$i} theme.js missing /\\ protocol-relative URL guard");
    }
});

// =========================================================================
// P72: Zip 流式解压按真实写出字节限流（防伪造 size=0 炸弹）；库名校验与旧 DB 辅助层不丢连接/不接受尾部换行
// =========================================================================
runProperty('P72', 'Bounded Zip extraction enforces real written bytes and DB helpers enforce /D and connection propagation', 1, static function (PropRng $r, int $t) {
    propAssert(method_exists(\App\Service\System\CloudOpsService::class, 'extractZipBounded'), 'extractZipBounded missing');
    if (class_exists('ZipArchive') && method_exists(\App\Service\System\CloudOpsService::class, 'extractZipBounded')) {
        $base = sys_get_temp_dir() . '/p72_' . getmypid() . '_' . bin2hex(random_bytes(3));
        mkdir($base, 0755, true);
        try {
            $payload = str_repeat('A', 4096);
            $name = 'demo/big.txt';
            $data = (string)gzdeflate($payload);
            // 伪造中央目录与本地头未压缩体积为 0
            $meta = pack('vvvvvVVVvv', 20, 0, 8, 0, 0x5a21, crc32($payload), strlen($data), 0, strlen($name), 0);
            $central = "PK\x01\x02" . pack('v', 0x031e) . $meta . pack('vvvVV', 0, 0, 0, 0100644 << 16, 0) . $name;
            $files = "PK\x03\x04" . $meta . $name . $data;
            $zipFile = $base . '/bomb.zip';
            file_put_contents($zipFile, $files . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, 1, 1, strlen($central), strlen($files), 0));

            $zip = new ZipArchive();
            propAssert(true === $zip->open($zipFile), 'test zip open failed');
            mkdir($outSmall = $base . '/small', 0755, true);
            $okSmall = \App\Service\System\CloudOpsService::extractZipBounded($zip, $outSmall, 1024);
            propAssert($okSmall === false, 'forged size=0 zip bypassed 1024-byte real extraction cap');

            mkdir($outEnough = $base . '/enough', 0755, true);
            $okEnough = \App\Service\System\CloudOpsService::extractZipBounded($zip, $outEnough, 8192);
            $zip->close();
            propAssert($okEnough === true && file_get_contents($outEnough . '/demo/big.txt') === $payload, 'bounded extraction broke valid archive within limit');
        } finally {
            rmdir_recusive($base);
        }
    }

    require_once APP_PATH . 'core/db/db.php';
    $bakDb = $_SERVER['db'] ?? null;
    $_SERVER['db'] = null;
    try {
        $isolated = new class(array('type' => 'sqlite', 'master' => array('tablepre' => 'nn_'))) extends PdoDriver {
            public int $quoteCalls = 0;
            public string $lastSql = '';
            public function quote(string $val) { $this->quoteCalls++; return "'" . str_replace("'", "''", $val) . "'"; }
            public function sql_find_one($sql) { $this->lastSql = (string)$sql; return array('k' => 'ok'); }
        };
        $isolated->find_one('kv', array('k' => "a'b"));
        propAssert($isolated->quoteCalls === 1 && str_contains($isolated->lastSql, "'a''b'"), 'PdoDriver::find_one failed to forward $this to db_cond_to_sqladd: ' . $isolated->lastSql);

        $repoNl = \App\Repository\RepositoryFactory::table("vod\n", 'id');
        $rp = new \ReflectionProperty($repoNl, 'table');
        propAssert($rp->getValue($repoNl) === '', 'RepositoryFactory::table accepted table identifier with trailing newline');
        propAssert(_db_is_valid_ident("vod\n") === false, '_db_is_valid_ident accepted trailing newline');
        propAssert(db_column_type("vod\n", 'vod_name') === false, 'db_column_type accepted table identifier with trailing newline');
    } finally {
        $_SERVER['db'] = $bakDb;
    }
});

// =========================================================================
// P73: 域名替换支持 *.old_domain 子域名边缘节点映射（如 v2.ppqrrs.com -> v2.gghhij.com）与 ?macapi img 类型归一，且不误伤同后缀非子域
// =========================================================================
runProperty('P73', 'DomainReplaceService maps *.old_domain CDN subdomains and normalizes macapi img type', 1, static function (PropRng $r, int $t) {
    $playSample = '第01集$https://v2.ppqrrs.com/wjv2/a/index.m3u8#第02集$https://v11.ppqrrs.com:8443/wjv11/b/index.m3u8#第03集$https://ppqrrs.com/c.m3u8$$$备用$https://notppqrrs.com/keep.m3u8';
    $outPlay = \App\Service\Content\DomainReplaceService::replaceFieldValue($playSample, 'play', 'ppqrrs.com', 'gghhij.com');
    $expectedPlay = '第01集$https://v2.gghhij.com/wjv2/a/index.m3u8#第02集$https://v11.gghhij.com:8443/wjv11/b/index.m3u8#第03集$https://gghhij.com/c.m3u8$$$备用$https://notppqrrs.com/keep.m3u8';
    propAssert($outPlay === $expectedPlay, 'subdomain play_url replacement mismatch: ' . $outPlay);

    $outPic = \App\Service\Content\DomainReplaceService::replaceFieldValue('https://pic.youkupic.com/upload/vod/1.jpg', 'pic', 'pic.youkupic.com', 'pic.wujintupian.com');
    propAssert($outPic === 'https://pic.wujintupian.com/upload/vod/1.jpg', 'pic replacement mismatch: ' . $outPic);

    // 验证 run() 将 ?macapi 的 type=img 归一到 pic 列而非 play_url 列
    $bakDb = $_SERVER['db'] ?? null;
    $bakAppDb = App::get('db');
    $mockDb = new class(array('type' => 'sqlite', 'master' => array('tablepre' => 'nn_'))) extends PdoDriver {
        public array $queries = array();
        public function connect(): ?\PDO { return null; }
        public function prepare_execute(string $sql, array $params = array()) {
            $this->queries[] = $sql;
            return new class {
                public function fetchAll($mode = null): array { return array(); }
            };
        }
    };
    $_SERVER['db'] = $mockDb;
    App::set('db', $mockDb);
    try {
        $resImg = \App\Service\Content\DomainReplaceService::run(array(
            'type' => 'img',
            'old_domain' => 'pic.youkupic.com',
            'new_domain' => 'pic.wujintupian.com',
        ));
        propAssert($resImg['code'] === 0 && $resImg['col'] === 'pic' && str_contains($mockDb->queries[0] ?? '', '`pic`'), 'type=img was not normalized to pic column: ' . json_encode($resImg));
    } finally {
        $_SERVER['db'] = $bakDb;
        App::set('db', $bakAppDb);
    }
});

echo "\n";
if (!empty($failures)) {
    foreach ($failures as $f) echo "  " . $f . "\n";
    echo sprintf("property_selftest: FAILED (%d/%d properties passed, %d assertions)\n", $passedProps, $totalProps, $totalAssertions);
    exit(1);
}
echo sprintf("property_selftest: OK (%d/%d properties passed, %d assertions, seed=%d)\n", $passedProps, $totalProps, $totalAssertions, $seed);
exit(0);
