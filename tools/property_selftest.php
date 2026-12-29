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
    $status = $r->pick(array('create', 'update', 'unchanged', 'skipped_update', 'unbound', 'skip'));
    $isSkip = in_array($status, array('unchanged', 'skipped_update', 'unbound', 'skip'), true);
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
    // skip 聚合筛选等价于命中任意一种跳过状态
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
    // 查当前主题要读站点设置；这里不连数据库，先放一份空设置，结束后还原
    $hadSetting = array_key_exists('g_setting', $GLOBALS);
    $oldSetting = $GLOBALS['g_setting'] ?? null;
    $GLOBALS['g_setting'] = array();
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
        if ($hadSetting) {
            $GLOBALS['g_setting'] = $oldSetting;
        } else {
            unset($GLOBALS['g_setting']);
        }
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
    $bySlot = array();
    foreach ($rows as $row) $bySlot[$row['n']] = $row;
    propAssert(isset($bySlot[1], $bySlot[2]), 'original line slot numbers lost');
    propAssert(!preg_match('/[<>"\'`]/', $bySlot[1]['from']), 'raw markup in the line code: ' . $bySlot[1]['from']);
    propAssert($bySlot[2]['from'] === 'mockm3u8' && $bySlot[2]['name'] === '测试源', 'a normal line code changed');
    // 已配置的播放器（mockm3u8）按 sort 排在未配置孤立线路前面
    propAssert($rows[0]['from'] === 'mockm3u8', 'configured player did not sort ahead of unconfigured line');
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
        if (PHP_VERSION_ID < 80100) $rp->setAccessible(true);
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

// =========================================================================
// P74~P77 共用工具
// =========================================================================
/** 内存 SQLite 上执行业务里的真实读写语句，只改写 MySQL 专有写法（行锁、命名锁、当前库名）。 */
class PropSqlitePdo extends \PDO
{
    public static int $statements = 0;
    private static function portable(string $sql): string
    {
        self::$statements++;
        $sql = str_replace(array(' FOR UPDATE', 'SELECT DATABASE()'), array('', "SELECT 'prop'"), $sql);
        return (string)preg_replace('/\b(?:GET_LOCK\(\?, \d+\)|RELEASE_LOCK\(\?\))/', '(? IS NOT NULL)', $sql);
    }
    public function prepare(string $query, array $options = array()): \PDOStatement|false
    {
        return parent::prepare(self::portable($query), $options);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        return parent::query(self::portable($query));
    }
}

/** message()/视图/JSON 输出在用例里改为抛出，便于断言「走到了哪一步」。 */
class PropSignal extends \RuntimeException
{
    /** 路由执行到此处时的局部变量，即交给视图的数据 */
    public array $vars = array();
    public function __construct(public string $kind, public $status, string $text) { parent::__construct($text); }
}

/** 建一个带 nn_ 前缀的内存库；没有 pdo_sqlite 时返回 null，由用例跳过数据库部分。 */
function propSqliteDriver(string ...$ddl): ?PdoDriver
{
    if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) return null;
    $pdo = new PropSqlitePdo('sqlite::memory:', null, null, array(\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC));
    foreach ($ddl as $sql) $pdo->exec($sql);
    return new class($pdo) extends PdoDriver {
        private \PDO $mem;
        public function __construct(\PDO $pdo)
        {
            parent::__construct(array('type' => 'sqlite', 'master' => array('tablepre' => 'nn_')));
            $this->mem = $pdo;
        }
        public function connect(): ?\PDO { return $this->mem; }
    };
}

/** 在隔离的配置、数据库、用户组和日志目录下执行，结束后全部还原。 */
function propSandbox(?PdoDriver $db, array $conf, array $groups, callable $body): void
{
    require_once APP_PATH . 'core/admin/admin.func.php';
    function_exists('kv_get') || require_once APP_PATH . 'core/model/kv.php';
    $memo =& kv_request_cache();
    $bk = array($memo, App::get('conf'), App::get('db'), $GLOBALS['conf'] ?? null, $GLOBALS['gid'] ?? 0, $GLOBALS['grouplist'] ?? null, $_REQUEST, $_SESSION ?? array(), $_SERVER);
    $logs = sys_get_temp_dir() . '/nncms_prop_' . getmypid() . '_' . bin2hex(random_bytes(4));
    mkdir($logs, 0700);
    $conf = $conf + array('log_path' => $logs . '/') + (array)$bk[1];
    $GLOBALS['conf'] = $conf;
    App::set('conf', $conf);
    App::set('db', $db);
    $GLOBALS['grouplist'] = $groups;
    try {
        $body($logs);
    } finally {
        $_SERVER = $bk[8];
        App::set('conf', $bk[1]);
        App::set('db', $bk[2]);
        list($memo, , , $GLOBALS['conf'], $GLOBALS['gid'], $GLOBALS['grouplist'], $_REQUEST, $_SESSION) = $bk;
        rmdir_recusive($logs);
    }
}

/** 直接执行真实的路由文件：放进独立命名空间后，只替换会结束进程的几个函数，其余全部走正式代码。 */
function propRoute(string $file, array $vars, array $request): PropSignal
{
    defined('ADMIN_PATH') || define('ADMIN_PATH', APP_PATH . 'core/admin/');
    if (!function_exists('PropRoute\message')) {
        eval('namespace PropRoute;
            function message($code, $message, $extra = array()) { throw new \PropSignal("message", $code, is_array($message) ? json_encode($message) : (string)$message); }
            function _include($path) { throw new \PropSignal("view", 0, basename($path)); }
            function json_html_safe($data) { throw new \PropSignal("json", $data["code"] ?? null, json_encode($data, JSON_UNESCAPED_UNICODE)); }
            function group_access($gid, $perm) { return \App\Service\Account\GroupService::access($gid, $perm); }
            function admin_require_bull_token($uid, $scene) { }
            function admin_bull_token_guard($uid, $scene = "", $token = "", $readOnly = false) { throw new \PropSignal("token", 0, $scene); }
            function header($line) { }
            function https_request($url) { return (string)($GLOBALS["prop_http"] ?? ""); }');
        // 路由里若仍执行到 exit，进程会带着成功状态提前结束：在这里改判为失败
        register_shutdown_function(static function () {
            if (empty($GLOBALS['prop_route_running'])) return;
            echo 'property_selftest: FAILED (' . $GLOBALS['prop_route_running'] . " exited before the assertions ran)\n";
            exit(1);
        });
    }
    $_REQUEST = $request;
    $code = (string)preg_replace('/^<\?php\b/', '', (string)file_get_contents(APP_PATH . $file), 1);
    $GLOBALS['prop_route_running'] = $file;
    $scope = array();
    try {
        (static function (string $__code, array $__vars) use (&$scope) {
            extract($__vars);
            try {
                eval('namespace PropRoute;' . $__code);
            } finally {
                $scope = array_diff_key(get_defined_vars(), array('scope' => 1, '__code' => 1, '__vars' => 1));
            }
        })($code, $vars);
        $signal = new PropSignal('done', 0, '');
    } catch (PropSignal $signal) {
    } finally {
        $GLOBALS['prop_route_running'] = '';
    }
    $signal->vars = $scope;
    return $signal;
}

/** 没装 ext-redis 时补一个最小的 Redis 类，供用例里的替身继承。 */
function propRedisStub(): void
{
    class_exists('Redis') || eval('class Redis {
        const OPT_READ_TIMEOUT = 3;
        public function close(): bool { return true; }
        public function setOption($name, $value): bool { return true; }
    }');
}

/** 在独立进程执行一段 PHP 并返回标准输出（$copies 个进程同时跑，输出依次拼接）：用于须在加载核心之前定义的常量、并发，和会读写 APP_PATH 的安装器函数。 */
function propRunPhp(string $code, array $ini = array(), int $copies = 1): string
{
    $cmd = array(PHP_BINARY, '-d', 'display_errors=stderr');
    foreach ($ini as $name => $value) array_push($cmd, '-d', $name . '=' . $value);
    $running = array();
    for ($i = 0; $i < $copies; $i++) {
        $proc = proc_open($cmd, array(array('pipe', 'r'), array('pipe', 'w'), array('pipe', 'w')), $pipes);
        propAssert(is_resource($proc), 'cannot start a PHP subprocess');
        fwrite($pipes[0], '<?php ' . $code);
        fclose($pipes[0]);
        $running[] = array($proc, $pipes);
    }
    $all = '';
    foreach ($running as list($proc, $pipes)) {
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        propAssert($exit === 0 && $err === '', "subprocess failed ({$exit}): " . $err . $out);
        $all .= $out;
    }
    return $all;
}

// =========================================================================
// P74: 子管理员越权——播放器接管、同级管理员接管、借采集源地址解密旧密文
// =========================================================================
runProperty('P74', 'Sub-admins cannot take over players or peer admins, nor decrypt source URLs', 1, static function (PropRng $r, int $t) {
    $source = \App\Service\Collection\ApiSourceService::class;
    $groups = array(
        1 => array('name' => 'root', 'intoadmin' => 1),
        2 => array('name' => 'member', 'intoadmin' => 0, 'allowread' => 1),
        741 => array('intoadmin' => 1, 'manageapi' => 1),
        742 => array('intoadmin' => 1, 'manageapi' => 1, 'manageset' => 1),
    );
    $players = array(
        'default' => array('show' => '默认', 'parse' => 'https://8.8.4.4/jx?url='),
        'siteA' => array('show' => '甲', 'des' => '甲', 'parse' => 'https://1.1.1.1/play?url=', 'sort' => 5, 'extra' => 'kept'),
        'local' => array('show' => '本站', 'parse' => ''),
    );
    $api = array('siteA' => array('api' => 'https://8.8.8.8/old', 'code' => 'siteA', 'model' => 0));
    $evil = 'https://9.9.9.9/steal?u=';

    $db = propSqliteDriver('CREATE TABLE nn_kv (k TEXT PRIMARY KEY, v TEXT, expiry INTEGER NOT NULL DEFAULT 0)');
    if ($db) propSandbox($db, array('api' => array(), 'vodplayer' => array(), 'bind' => array()), $groups, static function () use ($db, $source, $players, $api, $evil) {
        $reset = static function () use ($db, $players, $api): void {
            $memo =& kv_request_cache();
            $memo = array();
            foreach (array('api' => $api, 'vodplayer' => $players) as $k => $v) $db->connect()->prepare('REPLACE INTO nn_kv (k,v) VALUES (?,?)')->execute(array($k, json_encode($v)));
        };
        $stored = static fn(string $k): array => json_decode((string)$db->connect()->query("SELECT v FROM nn_kv WHERE k='{$k}'")->fetchColumn(), true);

        // 没有「设置」权限：不能碰全站默认播放器，也不能替换已有播放器（含站内播放器）
        foreach (array('default', 'DEFAULT', "default\n", 'siteA', 'local') as $code) {
            $reset();
            $res = $source::set($code, 'https://8.8.8.8/new', '劫持', $evil, 0, false);
            propAssert($res['success'] === false && $res['msg'] !== '', 'a player was replaced without manageset: ' . json_encode($code));
            propAssert($stored('vodplayer') === $players && $stored('api') === $api, 'a refused save still changed the configuration: ' . json_encode($code));
        }
        $reset();
        propAssert($source::set('default', 'https://8.8.8.8/new', 'x', '', 0, false)['success'] === false, 'the default player is reachable with an empty address');

        // 只更新采集地址：播放器留空或原样提交都放行，播放器配置一个字段都不变
        foreach (array('', $players['siteA']['parse']) as $play) {
            $reset();
            propAssert($source::set('siteA', 'https://8.8.8.8/new', '改名', $play, 0, false)['success'] === true, 'updating only the source address was refused');
            propAssert($stored('api')['siteA']['api'] === 'https://8.8.8.8/new' && $stored('vodplayer') === $players, 'the existing player was touched: ' . json_encode($stored('vodplayer')));
        }
        $reset();
        propAssert($source::set('local', 'https://8.8.8.8/new', 'x', '@local', 0, false)['success'] === true && $stored('vodplayer') === $players, '@local is not recognised as the built-in player');
        propAssert($source::set('siteA', 'https://8.8.8.8/new', 'x', '@local', 0, false)['success'] === false, '@local replaced a remote player');
        propAssert($source::set('fresh', 'https://8.8.8.8/f', '新源', $evil, 0, false)['success'] === false && !isset($stored('vodplayer')['fresh']), 'a manageapi-only admin injected an external player for a new source');
        propAssert($source::set('fresh', 'https://8.8.8.8/f', '新源', '', 0, false)['success'] === true && $stored('vodplayer')['fresh']['parse'] === '', 'a brand-new inline source can no longer be added');

        // 未传权限时按当前管理员判断；命令行没有登录管理员，保持可用
        foreach (array(741 => false, 742 => true, 1 => true, 0 => true) as $gid => $allowed) {
            $reset();
            $GLOBALS['gid'] = $gid;
            $before = cache_get('page_content_ver');
            propAssert($source::set('siteA', 'https://8.8.8.8/new', '乙', $evil, 0)['success'] === $allowed, "gid {$gid}: wrong default permission");
            propAssert(($stored('vodplayer')['siteA']['parse'] === $evil) === $allowed, "gid {$gid}: wrong player stored");
            propAssert(($before !== cache_get('page_content_ver')) === $allowed, "gid {$gid}: cached pages were not refreshed with the player");
        }

        // 内网解析地址对所有人都拒绝，口径与播放器设置页一致
        foreach (array('http://127.0.0.1/p?u=', 'http://10.0.0.8/p?u=', 'http://169.254.169.254/latest', 'http://[::1]/p?u=') as $private) {
            $reset();
            propAssert($source::set('lan', 'https://8.8.8.8/x', 'n', $private, 0, true)['success'] === false && !isset($stored('vodplayer')['lan']), 'private player address stored: ' . $private);
        }

        // 后台「设置采集源」：按当前组传入权限；名称存原文并限 100 字，由输出处转义
        $vars = array('uid' => 5, 'method' => 'POST', 'grouplist' => $GLOBALS['grouplist'], 'conf' => App::get('conf'));
        $post = array(0 => 'api', 1 => 'set', 'code' => 'siteA', 'api' => 'https://8.8.8.8/new', 'name' => '甲&乙' . str_repeat('长', 200), 'play' => $evil);
        $reset();
        $signal = propRoute('core/admin/route/api.php', array('gid' => 741) + $vars, $post);
        propAssert($signal->kind === 'message' && $signal->status === 1 && $stored('vodplayer') === $players, 'api-set let a manageapi-only admin replace a player');
        $signal = propRoute('core/admin/route/api.php', array('gid' => 742) + $vars, $post);
        $show = $stored('vodplayer')['siteA']['show'];
        propAssert($signal->status === 0 && mb_strlen($show, 'UTF-8') === 100 && str_starts_with($show, '甲&乙长'), 'player name is not stored as capped plain text: ' . $show);

        // 批量导入：采集源删过、播放器还在的编码只补回采集源；default 不得借商店数据写入
        $GLOBALS['prop_http'] = json_encode(array('data' => array('list' => array(
            array('code' => 'local', 'api' => 'https://8.8.8.8/l', 'name' => 'L', 'player' => $evil),
            array('code' => 'default', 'api' => 'https://8.8.8.8/d', 'name' => 'D', 'player' => $evil),
            array('code' => 'store', 'api' => 'https://8.8.8.8/s', 'name' => 'S', 'player' => $evil),
        ))));
        $import = static function (int $gid) use ($reset, $vars, $stored): array {
            $reset();
            $signal = propRoute('core/admin/route/api.php', array('gid' => $gid) + $vars, array(0 => 'api', 1 => 'import_sources'));
            propAssert($signal->kind === 'message' && $signal->status === 0, "import failed for gid {$gid}: " . $signal->getMessage());
            return array($stored('api'), $stored('vodplayer'));
        };
        list($apis, $list) = $import(741);
        propAssert(isset($apis['local'], $apis['store']) && !isset($apis['default']), 'bulk import by a sub-admin added the wrong sources: ' . implode(',', array_keys($apis)));
        propAssert(array_intersect_key($list, $players) === $players && $list['store']['parse'] === '', 'bulk import by a sub-admin changed an existing player or injected an external parser');
        list($apis, $list) = $import(742);
        propAssert(isset($apis['default']) && $list['local']['parse'] === $evil, 'bulk import no longer updates players for an admin with manageset');
    });
    propAssert(preg_match('/case \'set_art\':.*?resolveUrl\(\$api, false\).*?ApiArtService::set\(/s', (string)file_get_contents(APP_PATH . 'core/admin/route/api.php')) === 1, 'article sources still accept an encrypted address');

    // 配置向导：没有「设置」权限不能启用官方播放器，也不能改动已有播放器
    $setup = \App\Service\Collection\CollectionSetupService::class;
    propSandbox(null, array(), $groups, static function () use ($setup, $players) {
        $plan = static fn(string $key): array => array('kind' => 'source', 'key' => $key, 'model' => 0, 'video' => true, 'source' => array('api' => 'ftp://invalid', 'player' => 'https://9.9.9.9/p?u='), 'source_state' => 'x', 'rows' => array(1 => array('id' => '1', 'name' => '电影')), 'expires' => time() + 60);
        $apply = static function (string $key, string $player, ?bool $can) use ($setup, $plan): string {
            $_SESSION['collection_plans'] = array('p' => $plan($key));
            try { $setup::apply('p', array(1 => '4'), $player, 'save', true, 'source', null, $can); } catch (\RuntimeException $e) { return $e->getMessage(); }
            return '';
        };
        propAssert(str_contains($apply('siteA', 'official', false), '权限'), 'the wizard lets a sub-admin force the official player: ' . $apply('siteA', 'official', false));
        propAssert(str_contains($apply('default', 'keep', false), '权限'), 'the wizard lets a sub-admin configure the default player');
        $GLOBALS['gid'] = 741;
        propAssert(str_contains($apply('siteA', 'official', null), '权限'), 'the wizard ignores the current admin when no permission is passed');
        foreach (array(array('siteA', 'official', true), array('siteA', 'keep', false)) as $case) {
            propAssert(!str_contains($apply(...$case), '权限'), 'the wizard refuses a permitted choice: ' . json_encode($case));
        }
        $merge = new \ReflectionMethod($setup, 'mergePlayer');
        PHP_VERSION_ID < 80100 and $merge->setAccessible(true);
        $src = array('player' => 'https://9.9.9.9/p?u=');
        propAssert($merge->invoke(null, $players, 'siteA', $src, 'keep', '甲', false) === $players && $merge->invoke(null, $players, 'siteA', $src, 'keep', null, false) === $players, 'an unchanged player name must be accepted as-is');
        foreach (array(array('keep', '改名'), array('official', null)) as $case) {
            $refused = '';
            try { $merge->invoke(null, $players, 'siteA', $src, $case[0], $case[1], false); } catch (\RuntimeException $e) { $refused = $e->getMessage(); }
            propAssert(str_contains($refused, '权限'), 'an existing player was changed without manageset: ' . json_encode($case));
        }
        propAssert($merge->invoke(null, $players, 'fresh', $src, 'keep', '新线路', false)['fresh']['show'] === '新线路', 'a new source gets no player');
        $official = $merge->invoke(null, $players, 'siteA', $src, 'official', '乙', true)['siteA'];
        propAssert($official['parse'] === $src['player'] && $official['prefer_external'] === 1 && $official['show'] === '乙', 'manageset can no longer select the official player');
        $renamed = $merge->invoke(null, $players, 'siteA', $src, 'keep', '乙', true)['siteA'];
        propAssert($renamed === array('show' => '乙', 'des' => '乙') + $players['siteA'], 'renaming lost other player settings');
    });

    // 旧密文只在读取已存数据时解密；新提交的地址必须是明文，报错也不回显解密结果
    $out = json_decode(propRunPhp('define("SECRET", "unit-secret"); define("APP_PATH", ' . var_export(APP_PATH, true) . '); define("CORE_PATH", APP_PATH . "core/"); define("DEBUG", 0);
        foreach (array("func/globals", "func/polyfill", "func/misc", "func/http", "lib/core") as $f) require_once APP_PATH . "core/" . $f . ".php";
        spl_autoload_register(static function ($c) { $f = APP_PATH . "core/app/" . str_replace("\\\\", "/", substr($c, 4)) . ".php"; if (is_file($f)) require $f; });
        $_SERVER["conf"] = array("log_path" => sys_get_temp_dir() . "/nncms_p74_" . getmypid() . "/");
        $cipher = base64_encode(openssl_encrypt("http://10.0.0.9/internal?key=topsecret", "AES-256-CBC", hash("sha256", SECRET, true), OPENSSL_RAW_DATA, str_repeat("\0", 16)));
        $s = "App\\\\Service\\\\Collection\\\\ApiSourceService"; $e = "App\\\\Service\\\\Collection\\\\ApiExecutionService";
        $plain = $e::fetchVideoJson("http://10.0.0.9/list?token=abc", "", 1, "");
        $legacy = $e::fetchVideoJson($cipher, "", 1, "");
        $log = implode("", array_map("file_get_contents", glob($_SERVER["conf"]["log_path"] . "*/*.php") ?: array()));
        rmdir_recusive(rtrim($_SERVER["conf"]["log_path"], "/"));
        echo json_encode(array("legacy" => $s::resolveUrl($cipher), "strict" => $s::resolveUrl($cipher, false), "plain" => $s::resolveUrl(" https://a.example/api ", false),
            "saved" => $s::set("siteB", $cipher, "n", "", 0, true), "msg" => $legacy["msg"], "log" => $log, "plainMsg" => $plain["msg"]));'), true);
    propAssert($out['legacy'] === 'http://10.0.0.9/internal?key=topsecret', 'stored legacy addresses can no longer be read: ' . json_encode($out));
    propAssert($out['strict'] === '' && $out['plain'] === 'https://a.example/api', 'strict mode still decrypts, or refuses plain addresses');
    propAssert($out['saved']['success'] === false && !str_contains($out['saved']['msg'], '10.0.0.9'), 'an encrypted address was accepted as a new source');
    foreach (array('10.0.0.9', 'topsecret', 'internal') as $leak) propAssert(!str_contains($out['msg'], $leak), 'the error reveals the decrypted address: ' . $out['msg']);
    propAssert(str_contains($out['msg'], '[redacted-legacy-url]') && str_contains($out['plainMsg'], 'http://10.0.0.9/list'), 'plain addresses must stay readable in errors: ' . $out['plainMsg']);

    // 同级管理员：只能改自己，不能改或删别的后台账号；超级管理员与普通会员管理不受影响
    $can = array(\App\Service\Admin\UserManageService::class, 'canManageTargetUser');
    $groups[743] = array('intoadmin' => 1, 'manageuser' => 1, 'managecreateuser' => 1, 'manageupdateuser' => 1, 'managedeleteuser' => 1, 'allowread' => 1);
    $groups[744] = $groups[743];
    $groups[745] = array('manageset' => 1) + $groups[743];
    $groups[746] = array('intoadmin' => 1, 'manageuser' => 1, 'allowread' => 1);
    foreach ($groups as $id => $row) $groups[$id] = $row + array('gid' => $id, 'name' => 'g' . $id);
    propSandbox(null, array(), $groups, static function () use ($can) {
        require_once APP_PATH . 'core/func/form.php';
        $user = static fn(int $uid, int $gid): array => array('uid' => (string)$uid, 'gid' => (string)$gid);
        foreach (array(
            // 操作者 uid/gid、目标 uid/gid、可编辑、可删除
            array(10, 743, 11, 743, false, false, 'peer in the same group'),
            array(10, 743, 12, 744, false, false, 'peer in an equal group'),
            array(10, 743, 13, 745, false, false, 'stronger admin'),
            array(10, 743, 1, 1, false, false, 'super admin'),
            array(10, 743, 10, 743, true, false, 'own account'),
            array(10, 743, 10, 2, true, false, 'own account in a member group'),
            array(10, 743, 20, 2, true, true, 'regular member'),
            array(10, 743, 21, 999, false, false, 'unknown group'),
            array(1, 1, 11, 743, true, true, 'super admin on a sub-admin'),
            array(1, 1, 2, 1, true, false, 'super admin on another super admin'),
        ) as $c) {
            propAssert($can($c[0], $c[1], $user($c[2], $c[3]), false) === $c[4], 'edit: ' . $c[6]);
            propAssert($can($c[0], $c[1], $user($c[2], $c[3]), true) === $c[5], 'delete: ' . $c[6]);
        }
        propAssert($can(10, 743, array(), false) === false && $can(10, 743, array(), true) === false, 'a missing row must be refused');

        // 写入口真的用了它：在读到目标用户之后、处理表单之前拒绝
        function_exists('App\Service\Admin\message') || eval('namespace App\Service\Admin; function message($code, $message, $extra = array()) { throw new \PropSignal("message", $code, (string)$message); }');
        foreach (array(11 => 743, 20 => 2) as $uid => $gid) cache_set('user-' . $uid, $user($uid, $gid) + array('email' => 'u@example.com', 'username' => 'u' . $uid), 60);
        $svc = \App\Service\Admin\UserManageService::class;
        foreach (array('update' => 'admin_update_user', 'delete' => 'admin_user_delete') as $method => $scene) {
            $_REQUEST = array('safe_token' => bull_token_set(10, $scene));
            $reached = '';
            try { $svc::$method(11, 10, 743); } catch (PropSignal $e) { $reached = $e->getMessage(); }
            propAssert($reached === lang('user_group_insufficient_privilege'), "{$method}() reached a peer admin: {$reached}");
        }

        // 表单页（GET）同样要有权限
        $vars = array('uid' => 10, 'method' => 'GET', 'grouplist' => $GLOBALS['grouplist'], 'longip' => 0, 'time' => time());
        $open = static fn(string $action, int $gid, int $target = 0): PropSignal => propRoute('core/admin/route/user.php', array('gid' => $gid) + $vars, array(0 => 'user', 1 => $action, 'uid' => (string)$target));
        $denied = lang('user_group_insufficient_privilege');
        propAssert($open('create', 746)->getMessage() === $denied && $open('create', 743)->kind === 'view', 'user-create form ignores managecreateuser');
        propAssert($open('update', 746, 20)->getMessage() === $denied, 'user-update form ignores manageupdateuser');
        propAssert($open('update', 743, 11)->getMessage() === $denied, 'user-update form shows a peer admin');
        propAssert($open('update', 743, 20)->kind === 'view', 'user-update form refuses a regular member');
    });
});

// =========================================================================
// P75: 任务页越权——子管理员借「继续采集」代跑超级管理员的 FTP 任务或采集任务、注册云端站点
// =========================================================================
runProperty('P75', 'Queue runs and cloud registration respect the caller group', 1, static function (PropRng $r, int $t) {
    $queue = \App\Service\System\TaskQueueService::class;
    $manage = \App\Service\Admin\TaskManageService::class;
    $groups = array(
        1 => array('intoadmin' => 1),
        751 => array('intoadmin' => 1, 'manageset' => 1),
        752 => array('intoadmin' => 1, 'manageset' => 1, 'manageapi' => 1),
    );
    // cloud_api 留空：任务页不出网
    $conf = array('cloud_api' => '', 'api' => array(), 'bind' => array(), 'vodplayer' => array());

    // 云端注册只给超级管理员：路由在消耗页面令牌之前拒绝，服务层再拦一次
    propSandbox(null, $conf, $groups, static function () {
        $exec = \App\Service\Collection\ApiExecutionService::class;
        $refused = '仅超级管理员可执行云端站点注册';
        foreach (array(752 => true, 0 => true, 1 => false) as $gid => $blocked) {
            $GLOBALS['gid'] = $gid;
            $res = $exec::cloudAction('register', 'siteA');
            propAssert($res['code'] === 1 && ($res['message'] === $refused) === $blocked, "cloudAction(register) for gid {$gid}: " . $res['message']);
            propAssert($exec::cloudAction('start', 'siteA')['message'] !== $refused, 'other cloud actions must not need the super admin');
        }
        $vars = array('uid' => 5, 'method' => 'POST', 'conf' => App::get('conf'));
        $post = array(0 => 'api', 1 => 'async_action', 'operation' => 'register', 'code' => 'siteA');
        $signal = propRoute('core/admin/route/api.php', array('gid' => 752) + $vars, $post);
        propAssert($signal->kind === 'message' && $signal->getMessage() === $refused, 'the route lets a sub-admin register: ' . $signal->kind);
        propAssert(propRoute('core/admin/route/api.php', array('gid' => 1) + $vars, $post)->kind === 'token', 'the super admin can no longer register');
        propAssert(propRoute('core/admin/route/api.php', array('gid' => 752) + $vars, array('operation' => 'start') + $post)->kind === 'token', 'sub-admins lost the other cloud actions');
    });

    $db = propSqliteDriver(
        'CREATE TABLE nn_kv (k TEXT PRIMARY KEY, v TEXT, expiry INTEGER NOT NULL DEFAULT 0)',
        "CREATE TABLE nn_scheduler_tasks (id INTEGER PRIMARY KEY, type TEXT, param TEXT, status INTEGER NOT NULL DEFAULT 0, retry INTEGER NOT NULL DEFAULT 0, error TEXT NOT NULL DEFAULT '', create_date INTEGER NOT NULL DEFAULT 0, run_date INTEGER NOT NULL DEFAULT 0, finish_date INTEGER NOT NULL DEFAULT 0)",
        'CREATE TABLE nn_attachment_jobs (id INTEGER PRIMARY KEY, options TEXT)'
    );
    if (!$db) return;
    $handlers = new \ReflectionProperty($queue, 'handlers');
    PHP_VERSION_ID < 80100 and $handlers->setAccessible(true);
    $oldHandlers = $handlers->getValue();
    $ran = array();
    foreach (array('attachment_sync', 'cron_source') as $type) {
        $queue::registerHandler($type, static function (array $param, int $id) use (&$ran) { $ran[] = $id; });
    }
    try {
        propSandbox($db, $conf, $groups, static function () use ($db, $queue, $manage, &$ran) {
            $pdo = $db->connect();
            $fill = static function (array $tasks, array $jobs = array()) use ($pdo, &$ran): void {
                $ran = array();
                $pdo->exec('DELETE FROM nn_scheduler_tasks');
                $pdo->exec('DELETE FROM nn_attachment_jobs');
                foreach ($tasks as $row) {
                    $row += array('type' => 'cron_source', 'param' => '{}', 'status' => 0, 'error' => '', 'create_date' => time(), 'run_date' => 0);
                    $pdo->prepare('INSERT INTO nn_scheduler_tasks (id,type,param,status,error,create_date,run_date) VALUES (?,?,?,?,?,?,?)')
                        ->execute(array($row['id'], $row['type'], $row['param'], $row['status'], $row['error'], $row['create_date'], $row['run_date']));
                }
                foreach ($jobs as $id => $options) $pdo->prepare('INSERT INTO nn_attachment_jobs (id,options) VALUES (?,?)')->execute(array($id, $options));
                cache_delete(\App\Service\System\TaskQueueService::EMPTY_FLAG);
            };
            $rows = static fn(): array => array_column($pdo->query('SELECT * FROM nn_scheduler_tasks ORDER BY id')->fetchAll(), null, 'id');
            $deny = static fn(string $type): callable => static fn(array $row): bool => $row['type'] !== $type;

            // 不传过滤器：行为与命令行 worker 一直以来的一致
            $fill(array(array('id' => 1), array('id' => 2, 'type' => 'attachment_sync'), array('id' => 3)));
            propAssert(count($queue::processDetailed(2)) === 2 && $ran === array(1, 2), 'the plain queue order changed: ' . json_encode($ran));

            // 被过滤的任务原样留在队列：不执行、不算失败、不改任何字段；排在前面也不挡住后面有权执行的任务
            $tasks = array();
            for ($id = 1; $id <= 230; $id++) $tasks[] = array('id' => $id, 'type' => 'attachment_sync');
            $tasks[] = array('id' => 500);
            $fill($tasks);
            $before = $rows();
            $done = $queue::processDetailed(1, $deny('attachment_sync'));
            propAssert($ran === array(500) && count($done) === 1 && (int)$done[0]['id'] === 500, 'skipped tasks starve the runnable one: ' . json_encode($ran));
            propAssert(array_slice($rows(), 0, 230, true) === array_slice($before, 0, 230, true), 'a skipped task was modified');
            propAssert($queue::processDetailed(5, $deny('attachment_sync')) === array(), 'only forbidden tasks are left, yet something ran');
            propAssert(cache_get($queue::EMPTY_FLAG) === null, 'a queue holding skipped tasks was flagged as empty, so the worker would ignore it');
            propAssert(count($queue::processDetailed(1)) === 1 && $ran === array(500, 1), 'the worker can no longer run a task a sub-admin skipped');
            $fill(array());
            $queue::processDetailed(1, $deny('attachment_sync'));
            propAssert(cache_get($queue::EMPTY_FLAG) !== null, 'a really empty queue is no longer flagged');

            // 执行中断的任务走另一条回收路径，同样要先过滤
            $stale = array('id' => 7, 'type' => 'attachment_sync', 'status' => 1, 'run_date' => time() - 4000);
            $fill(array($stale));
            $before = $rows();
            propAssert($queue::processDetailed(1, $deny('attachment_sync')) === array() && $rows() === $before, 'an interrupted task was reclaimed without permission');
            propAssert(count($queue::processDetailed(1)) === 1 && $ran === array(7), 'interrupted tasks are no longer reclaimed by the worker');

            // 任务页按钮：FTP 任务只给超级管理员；读不到同步目标的按 FTP 处理；采集任务要有采集权限
            $jobs = array(1 => '{"target":"ftp","mode":"background"}', 2 => '{"target":"local"}', 3 => '{broken', 5 => '{"mode":"background"}');
            $sync = static fn(int $id, string $param, array $more = array()): array => $more + array('id' => $id, 'type' => 'attachment_sync', 'param' => $param);
            $all = array(
                $sync(1, '{"job":1}', array('error' => 'ftp://10.0.0.7 login failed', 'create_date' => time() - 10800)),
                $sync(2, '{"job":2}'), $sync(3, '{"job":3}'), $sync(4, '{"job":99}'), $sync(5, '{"job":5}'), $sync(6, 'oops'),
                array('id' => 10, 'param' => '{"code":"siteA","h":24}'),
            );
            foreach (array(751 => array(2), 752 => array(2, 10), 1 => array(1, 2, 3, 4, 5, 6, 10)) as $gid => $expected) {
                $fill($all, $jobs);
                $_REQUEST = array('safe_token' => bull_token_set(5, 'admin_task'));
                $manage::queueRunOnce(5, $gid);
                sort($ran);
                propAssert($ran === $expected, "gid {$gid} ran " . json_encode($ran));
                foreach (array_diff_key($rows(), array_flip($expected)) as $id => $row) {
                    propAssert((int)$row['status'] === 0 && (int)$row['retry'] === 0 && (int)$row['run_date'] === 0, "gid {$gid} disturbed task {$id}");
                }
            }

            // 任务列表：连同总数、各状态计数和「最早任务已等待」提示都不透露 FTP 任务的存在
            $fill($all, $jobs);
            $root = $manage::listPage(5, 1);
            $sub = $manage::listPage(5, 751);
            propAssert(array_keys($root['queueList']) === array(10, 6, 5, 4, 3, 2, 1) && $root['queueTotal'] === 7 && $root['queueStats']['pending'] === 7 && $root['queueWaitMinutes'] === 180, 'the super admin no longer sees every task: ' . json_encode($root));
            propAssert($sub['queueError'] === '' && array_keys($sub['queueList']) === array(10, 2), 'a sub-admin sees tasks ' . json_encode(array_keys($sub['queueList'])));
            propAssert($sub['queueTotal'] === 2 && $sub['queueStats'] === array('pending' => 2, 'running' => 0, 'finished' => 0, 'failed' => 0) && $sub['queueWaitMinutes'] === 0, 'counters reveal hidden tasks: ' . json_encode(array($sub['queueTotal'], $sub['queueStats'], $sub['queueWaitMinutes'])));
            propAssert(!str_contains((string)json_encode($sub), '10.0.0.7'), 'an FTP error message reaches a sub-admin');
            $cost = static function () use ($manage): int { $n = PropSqlitePdo::$statements; $manage::listPage(5, 751); return PropSqlitePdo::$statements - $n; };
            $few = $cost();
            $many = $all;
            $manyJobs = $jobs;
            for ($id = 101; $id <= 160; $id++) { $many[] = $sync($id, '{"job":' . $id . '}'); $manyJobs[$id] = '{"target":"ftp"}'; }
            $fill($many, $manyJobs);
            $more = $cost();
            propAssert($more === $few, "the task list queries per attachment task: {$few} statements became {$more}");

            // 路由传的是当前操作者的组：默认值是超级管理员，漏传等于没拦
            $vars = array('uid' => 5, 'conf' => App::get('conf'));
            $fill($all, $jobs);
            $post = static fn(int $gid, int $type): PropSignal => propRoute('core/admin/route/task.php', array('gid' => $gid, 'method' => 'POST') + $vars, array(0 => 'task', 'type' => (string)$type, 'safe_token' => bull_token_set(5, 'admin_task')));
            propAssert($post(751, 1)->getMessage() === lang('user_group_insufficient_privilege'), 'type=1 queues collection jobs without manageapi');
            propAssert($post(752, 1)->status === 0, 'type=1 is refused for an admin with manageapi');
            propAssert($post(751, 2)->status === 0 && $ran === array(2), 'type=2 runs with the wrong group: ' . json_encode($ran));
            $view = propRoute('core/admin/route/task.php', array('gid' => 751, 'method' => 'GET') + $vars, array(0 => 'task'));
            propAssert($view->kind === 'view' && !isset($view->vars['queueList'][1]) && isset($view->vars['queueList'][10]), 'the task page lists hidden tasks');
        });
    } finally {
        $handlers->setValue(null, $oldHandlers);
        set_time_limit(0);
    }
});

// =========================================================================
// P76: 限流——IPv6 换后缀绕过、计数无处可存时放行、违规计数互相覆盖、弹幕颜色夹带换行
// =========================================================================
runProperty('P76', 'Rate limits hold across an IPv6 /64, without storage and under concurrency', 1, static function (PropRng $r, int $t) {
    $throttle = \App\Service\System\ThrottleService::class;
    list($home, $moved, $other) = array('2001:db8:5:1::10', '2001:db8:5:1:ffff:0:2:3', '2001:db8:5:2::10'); // 前两个同属一个 /64
    $memory = $GLOBALS['g_multi_cache']; // 只有请求内存层：写入总是成功，但下一个请求看不到
    $useCache = static function ($multi, $single = null): void { $GLOBALS['g_multi_cache'] = $multi; $_SERVER['cache'] = $single; };
    try {
        propSandbox(null, array(), array(), static function (string $tmp) use ($throttle, $memory, $useCache) {
            $allowed = static fn(string $scene): array => array_map(static fn(): bool => $throttle::check($scene, 'k', 2, 300), range(1, 4));

            // 计数无处可存：安全场景第一次就拒绝，其余场景照旧放行
            file_put_contents($tmp . '/file', '');
            $throttle::$storeDir = $tmp . '/file/sub'; // 上级是普通文件，root 也建不出这个目录
            $failing = new class { public function get($k) { return null; } public function set($k, $v, $life = 0) { return false; } };
            foreach (array('memory only' => array($memory), 'no cache' => array(null), 'failing cache' => array(null, $failing)) as $label => $cache) {
                $useCache(...$cache);
                foreach (array('install_token', 'login', 'passwd_change', 'user_create', 'admin_login', 'register') as $scene) {
                    propAssert(!$throttle::check($scene, 'k', 5, 300), "{$scene} has no limit when its counter cannot be stored ({$label})");
                }
                propAssert($allowed('front_search') === array(true, true, true, true), "ordinary pages are blocked when counters cannot be stored ({$label})");
                propAssert($throttle::hit('mw_viol', 'k', 300) === null, "hit() returned a count that was not stored ({$label})");
            }

            // 只要有一处真能存住，就按次数限制，不误拒
            $working = new class { public array $rows = array(); public function get($k) { return $this->rows[$k] ?? null; } public function set($k, $v, $life = 0) { $this->rows[$k] = $v; return true; } };
            $useCache(null, $working);
            propAssert($allowed('login') === array(true, true, false, false), 'a working cache is not used as the last resort');
            propAssert(!$throttle::peek('login', 'k', 4, 300) && $throttle::peek('login', 'k', 5, 300), 'peek() disagrees with the count held in the cache');
            $useCache(null);
            $throttle::$storeDir = $tmp . '/store';
            propAssert($allowed('login') === array(true, true, false, false), 'file counters no longer work');
            propAssert(!$throttle::peek('login', 'k', 4, 300) && $throttle::peek('login', 'k', 5, 300), 'peek() disagrees with the count held in a file');
            if (file_exists('/dev/full')) { // 磁盘写满：文件打得开、写不进
                mkdir($tmp . '/full');
                symlink('/dev/full', $tmp . '/full/' . md5('throttle_login_' . md5('k') . '|300') . '.cnt');
                $throttle::$storeDir = $tmp . '/full';
                propAssert(!$throttle::check('login', 'k', 5, 300), 'a full disk resets the login counter on every attempt');
            }

            // runtime/ 写不了时退到系统临时目录里本站专用的私有目录，计数跨请求有效
            mkdir($tmp . '/app');
            mkdir($tmp . '/sys');
            file_put_contents($tmp . '/app/runtime', '');
            $private = $tmp . '/sys/nncms_throttle_' . substr(hash('sha256', $tmp . '/app/'), 0, 12);
            $run = static fn(string $code, int $copies = 1): string => propRunPhp('define("APP_PATH", ' . var_export($tmp . '/app/', true) . ');
                foreach (array("func/globals.php", "cache/cache.php", "app/Service/System/ThrottleService.php") as $f) require ' . var_export(CORE_PATH, true) . ' . $f;
                ' . $code, array('sys_temp_dir' => $tmp . '/sys'), $copies);
            $attempt = 'echo (int)\App\Service\System\ThrottleService::check("login", "k", 2, 300);';
            propAssert($run($attempt . $attempt) === '11' && $run($attempt) === '0', 'login attempts are not counted across requests when runtime/ is not writable');
            propAssert(is_dir($private) && (fileperms($private) & 0777) === 0700, 'the fallback directory is not private');
            propAssert($run('echo (int)\App\Service\System\ThrottleService::peek("login", "k", 3, 300);') === '0', 'peek() ignores the fallback directory');

            // 临时目录人人可写：别人预先放好的目录或符号链接一律不用
            foreach (array('open', 'link', 'foreign') as $trap) {
                is_link($private) ? unlink($private) : rmdir_recusive($private);
                $target = $trap === 'link' ? $tmp . '/elsewhere' : $private;
                mkdir($target, 0700);
                if ($trap === 'open') chmod($private, 0777);
                if ($trap === 'link') symlink($target, $private);
                if ($trap === 'foreign' && !@chown($private, 12345)) continue; // 非 root 环境造不出别人的目录
                propAssert($run($attempt) === '0' && glob($target . '/*') === array(), "a planted fallback directory is trusted ({$trap})");
            }

            // 并发计数一次都不丢
            is_link($private) ? unlink($private) : rmdir_recusive($private);
            $counts = explode("\n", trim($run('for ($i = 0; $i < 100; $i++) $n = \App\Service\System\ThrottleService::hit("mw_viol", "k", 86400); echo $n, "\n";', 4)));
            propAssert(count($counts) === 4 && max(array_map('intval', $counts)) === 400, 'concurrent hits overwrite each other: ' . implode(',', $counts));
        });

        $conf = array('cdn_on' => 0, 'cookie_domain' => '', 'danmu' => array('danmu_toggle' => 0));
        propSandbox(null, $conf, array(), static function (string $tmp) use ($throttle, $memory, $useCache, $home, $moved, $other) {
            $useCache($memory);
            $throttle::$storeDir = $tmp . '/store';
            $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
            $at = static function (string $ip): void { $_SERVER['REMOTE_ADDR'] = $_SERVER['ip'] = $ip; };
            // 同一 /64 用满次数后换后缀仍被拒，另一个 /64 不受影响
            $shared = static function (callable $allowed, int $max) use ($home, $moved, $other): bool {
                for ($i = 0; $i < $max; $i++) if (!$allowed($home)) return false;
                return !$allowed($moved) && $allowed($other);
            };

            // 中间件在命令行下整体放行：在它的命名空间内换成 Web 环境，并接住状态码与响应头
            eval('namespace App\Middleware;
                const PHP_SAPI = "fpm-fcgi";
                const IN_ADMIN = true;
                function defined($name) { return $name === "IN_ADMIN" ? $GLOBALS["prop_entry"] === "admin.php" : \defined($name); }
                function header($line) { $GLOBALS["prop_sent"][] = $line; }
                function http_response_code($code) { $GLOBALS["prop_sent"][] = $code; }');
            $next = new class implements \Psr\Http\Server\RequestHandlerInterface { public function handle($request) { return 'passed'; } };
            // 返回 0=放行，否则为 429 响应要求等待的秒数
            $visit = static function (string $ip, array $config = array(), string $entry = 'index.php') use ($next, $at): int {
                $at($ip);
                $GLOBALS['prop_entry'] = $entry;
                $GLOBALS['prop_sent'] = array();
                $_SERVER['SCRIPT_FILENAME'] = APP_PATH . $entry;
                $config += array('enable' => true, 'session_limit' => 100000, 'ip_limit' => 100000, 'ip_window' => 600, 'api_limit' => 2, 'api_window' => 600, 'penalty_base' => 60, 'penalty_max' => 100000);
                ob_start();
                try {
                    $result = (new \App\Middleware\ThrottleMiddleware($config))->process(null, $next);
                } finally {
                    $body = (string)ob_get_clean();
                }
                if ($result === 'passed') return 0;
                propAssert($result === false && $GLOBALS['prop_sent'][0] === 429 && $body !== '', 'a blocked visitor must get a 429 page');
                return (int)substr($GLOBALS['prop_sent'][1], strlen('Retry-After: '));
            };
            $limit = static fn(int $max, string $entry = 'index.php'): callable => static fn(string $ip): bool => $visit($ip, array('ip_limit' => $max), $entry) === 0;

            propAssert($shared($limit(2), 2), 'an IPv6 visitor escapes the page limit by changing the address suffix');
            propAssert($visit($home) > 0 && $visit($moved) > 0 && $visit($other) === 0, 'the penalty does not cover the whole /64, or covers more');
            cache_delete('penalty:' . ip_rate_bucket($home));
            propAssert($visit($home, array('ip_limit' => 2)) === 360, 'violations from one /64 are not added up');
            propAssert($shared($limit(1, 'admin.php'), 30), 'an IPv6 visitor escapes the admin entry limit');
            propAssert($shared($limit(2, 'api.php'), 2), 'an IPv6 visitor escapes the api.php limit');

            // 违规次数不靠缓存累计：缓存不可用时惩罚照样逐级加重
            $useCache(null);
            $waits = array_map(static fn(): int => $visit('203.0.113.5', array('ip_limit' => 1)), range(1, 4));
            propAssert($waits === array(0, 60, 360, 2160), 'penalties do not escalate without a cache: ' . json_encode($waits));
            propAssert($visit('203.0.113.6', array('ip_limit' => 1)) === 0, 'neighbouring IPv4 addresses share a limit');
            $useCache($memory);

            // api.php：黑名单先于限流，按完整地址匹配；持有效令牌的机器流量仍豁免
            cache_set('ip_blacklist:203.0.113.9', 1, 600);
            cache_set('ip_blacklist:2001:db8:6::1', 1, 600);
            foreach (array('203.0.113.9', '2001:db8:6::1') as $ip) {
                propAssert($visit($ip, array(), 'api.php') > 0, "a blacklisted address still reaches api.php: {$ip}");
                propAssert($visit($ip, array('verify_blacklist' => false), 'api.php') === 0, 'the blacklist switch no longer works on api.php');
            }
            propAssert($visit('2001:db8:6::2', array(), 'api.php') === 0, 'the blacklist blocks a neighbouring address');
            $_SERVER['HTTP_X_NNCMS_TOKEN'] = api_wire_token('api');
            propAssert($visit('203.0.113.9', array(), 'api.php') === 0, 'a valid machine token is no longer exempt');
            unset($_SERVER['HTTP_X_NNCMS_TOKEN']);

            // 弹幕与登录页的专项限流
            $busy = '操作过于频繁，请稍后再试';
            $token = static function (string $ip) use ($at, $busy): bool {
                $at($ip);
                $vars = array('conf' => App::get('conf'), 'gid' => 0, 'uid' => 0, 'user' => array());
                return !str_contains(propRoute('route/danmu.php', $vars, array(0 => 'danmu', 1 => 'token'))->getMessage(), $busy);
            };
            propAssert($shared($token, 30), 'an IPv6 visitor escapes the danmu token limit');
            $send = static function (string $ip) use ($at, $busy): bool {
                $at($ip);
                $_REQUEST = array('safe_token' => bull_token_set(0, 'danmu_send'));
                $res = \App\Service\Front\DanmuService::send(App::get('conf'), 0, array());
                propAssert(empty($res['token_error']), 'the danmu token was refused before the limit was checked');
                return $res['msg'] !== $busy;
            };
            propAssert($shared($send, 30), 'an IPv6 visitor escapes the danmu limit');
            $say = static function (string $ip) use ($at): bool {
                $at($ip);
                return \App\Service\Content\DanmuService::validatePayload(array('vid' => 1, 'text' => '同一句话', 'color' => '#FFFFFF'))['ok'];
            };
            propAssert($shared($say, 1), 'an IPv6 visitor repeats the same danmu by changing the address suffix');
            function_exists('App\Service\Front\message') || eval('namespace App\Service\Front; function message($code, $message, $extra = array()) { throw new \PropSignal("message", $code, (string)$message); }');
            $login = static function (string $ip) use ($at): bool {
                $at($ip);
                try {
                    return \App\Service\Front\RouteMetaService::check('user', 'login', 0, 'POST');
                } catch (PropSignal $refused) {
                    propAssert($refused->getMessage() === lang('login_too_frequent'), 'unexpected refusal: ' . $refused->getMessage());
                    return false;
                }
            };
            propAssert($shared($login, \App\Service\Front\RouteMetaService::load()['user']['login']['throttle']['max']), 'an IPv6 visitor escapes the login page limit');

            // 弹幕颜色：只接受 6 位十六进制，统一成 #大写；保存的仍是完整的真实地址
            $memo =& kv_request_cache();
            $memo['content_schema_v1'] = 0;
            $at('203.0.113.5');
            foreach (array(array('abcdef', '#ABCDEF'), array('#aBcDeF', '#ABCDEF'), array('#123456', '#123456'), array("#abcdef\n", '#FFFFFF'), array("abcdef\n", '#FFFFFF'), array('#12345', '#FFFFFF'), array('##12345', '#FFFFFF'), array('red', '#FFFFFF'), array('', '#FFFFFF')) as list($input, $stored)) {
                $_REQUEST = array('vid' => '1', 'text' => 'x', 'color' => $input);
                $row = \App\Service\Content\DanmuService::buildSendPayload(0, array());
                propAssert($row['color'] === $stored, 'danmu colour ' . json_encode($input) . ' was stored as ' . json_encode($row['color']));
                propAssert($row['ip'] === ip2long('203.0.113.5'), 'the sender address is no longer stored');
            }
        });
    } finally {
        $throttle::$storeDir = null;
        $GLOBALS['g_multi_cache'] = $memory;
    }
});

// ---------- P78~P81 公用工具 ----------
// 在子进程里跑一段 PHP，用于必须换签名公钥常量、要定义 IN_ADMIN，或被测函数会 exit 的用例。
// $code 接在公用引导之后执行，可用 $root（仓库根）与 $site（一次性站点目录，即子进程的 APP_PATH）；
// 须在标准输出打印一个 JSON，返回其解码结果。子进程有任何多余输出都会解码失败，并连同原文一起报出。$flags 是 PHP 的启动参数。
$runChildPhp = static function (string $code, string $site, array $flags = array()): array {
    $boot = <<<'PHP'
<?php
error_reporting(E_ALL);
ini_set('display_errors', '1');
list(, $root, $site) = $argv;
define('APP_PATH', $site . '/');
define('CORE_PATH', $root . '/core/');
define('DEBUG', 0);
define('SECRET', 'k');
spl_autoload_register(static function ($class) use ($root) {
    $f = $root . '/core/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (str_starts_with($class, 'App\\') && is_file($f)) require_once $f;
});
require $root . '/core/App.php';
foreach (array('core/paths.php', 'core/func/globals.php', 'core/func/polyfill.php', 'core/func/array.php', 'core/func/validate.php', 'core/func/ip.php', 'core/func/misc.php', 'core/func/static.php', 'core/lib/core.php') as $f) require_once $root . '/' . $f;

PHP;
    $file = tempnam(sys_get_temp_dir(), 'pchild_');
    file_put_contents($file, $boot . $code);
    try {
        $proc = proc_open(array_merge(array(PHP_BINARY), $flags, array($file, rtrim(APP_PATH, '/\\'), $site)), array(1 => array('pipe', 'w'), 2 => array('redirect', 1)), $pipes);
        propAssert(is_resource($proc), 'cannot start a child PHP process');
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($proc);
    } finally {
        @unlink($file);
    }
    $res = json_decode($out, true);
    propAssert(is_array($res), 'child process failed: ' . substr($out, 0, 800));
    return $res;
};
// 接在 $runChildPhp 引导后面的数据库桩：主库和从库是两个 SQLite 文件，从库停在建库时的样子，看不到之后写进主库的数据，读错了库一查便知。
// SQLite 不认的 MySQL 写法改写后照常执行；held 表里的锁名，当作正被别的进程持有
$dbBoot = <<<'PHP'
foreach (array('func/security', 'func/http', 'func/url', 'func/param', 'lib/encrypt', 'cache/CacheInterface', 'cache/StaticCache', 'cache/MultiLayerCache', 'cache/cache', 'db/PdoDriver', 'db/QueryBuilder', 'db/db', 'model/kv') as $f) require_once "$root/core/$f.php";
$g_multi_cache = new MultiLayerCache(array(array('driver' => 'static')));
$_SERVER['lang'] = array('api_db_ok' => 'OK', 'api_db_err' => 'ERR');
function get_tag($text) { return ''; }
function admin_audit_log(...$args) {}
class Quiet { public static function __callStatic($name, $args) { return ''; } }
class Link extends PDO
{
    public function __construct(string $file)
    {
        parent::__construct('sqlite:' . $file, null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
        $this->exec('PRAGMA synchronous = OFF');
    }
    private static function portable(string $sql): string
    {
        return (string)preg_replace(
            array('/ (?:FOR UPDATE|LOCK IN SHARE MODE)\b/', '/\bBINARY /', '/\bIF\(/', '/\bINSERT IGNORE\b/', '/\bSELECT DATABASE\(\)/', '/\bGET_LOCK\(\?, ?\d+\)/', '/\bRELEASE_LOCK\(\?\)/', '/\bIS_USED_LOCK\(\?\)/', '/^SHOW TABLES LIKE /', '/^SHOW COLUMNS FROM "(\w+)"$/',
                '/\bON DUPLICATE KEY UPDATE\b/', '/\bVALUES\((\w+)\)/', '/\bGREATEST\(/', '/ NOT IN \((\(\?,\?\)(?:,\(\?,\?\))*)\)/', '/^UPDATE (\S+) (\w) SET \2\./', '/\bSHA2\(([^,()]+),256\)/'),
            array('', '', 'IIF(', 'INSERT OR IGNORE', "SELECT 'site'", '(? NOT IN (SELECT name FROM held))', '(? IS NOT NULL)', '(SELECT 1 FROM held WHERE name = ?)', 'SELECT name FROM sqlite_master WHERE name LIKE ', "SELECT name FROM pragma_table_info('$1')",
                'ON CONFLICT DO UPDATE SET', 'excluded.$1', 'MAX(', ' NOT IN (VALUES $1)', 'UPDATE $1 AS $2 SET ', '$1'),
            $sql
        );
    }
    public function prepare(string $query, array $options = array()): PDOStatement|false { return parent::prepare(self::portable($query), $options); }
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false { return parent::query(self::portable($query)); }
}
class Db extends PdoDriver
{
    public int $notified = 0;   // 收到几次「刚写过库」的通知
    public int $beginFails = 0; // 接下来几次开事务失败
    public $before = null;      // 每条预编译语句执行前调用，返回 false 表示这条执行失败
    public function __construct(int $sticky)
    {
        parent::__construct(array('type' => 'sqlite', 'master' => array('tablepre' => 'nn_'), 'rw_split' => true, 'rw_sticky_seconds' => $sticky));
    }
    public function connect(): ?PDO { return $this->wlink ??= new Link($GLOBALS['site'] . '/master.db'); }
    protected function getReadLink(): ?PDO { return $this->rlink ??= new Link($GLOBALS['site'] . '/replica.db'); }
    public function beginTransaction(): bool { return $this->beginFails-- > 0 ? false : parent::beginTransaction(); }
    public function prepare_execute(string $sql, array $params = array()) { return $this->before && false === ($this->before)($sql, $params) ? false : parent::prepare_execute($sql, $params); }
    public function notifyWrite(): void { $this->notified++; parent::notifyWrite(); }
}
$setConf = static function (array $conf) use ($site): void {
    App::set('conf', $GLOBALS['conf'] = $conf + array('log_path' => $site . '/log/', 'cache_path' => $site . '/cache/'));
};
// 重建两个库并换上新的驱动
$fresh = static function (string $ddl) use ($site): Db {
    foreach (array('master', 'replica') as $side) {
        @unlink("$site/$side.db");
        (new Link("$site/$side.db"))->exec("BEGIN; CREATE TABLE mark (side TEXT); INSERT INTO mark VALUES ('$side'); CREATE TABLE held (name TEXT); CREATE TABLE nn_kv (k TEXT PRIMARY KEY, v TEXT, expiry INTEGER NOT NULL DEFAULT 0); $ddl; COMMIT");
    }
    App::set('db', $db = new Db(0));
    return $db;
};
$cateDdl = "CREATE TABLE nn_cate (cid INTEGER PRIMARY KEY, cup INTEGER NOT NULL DEFAULT 0, type INTEGER, model INTEGER, category INTEGER NOT NULL DEFAULT 0, name TEXT, create_date INTEGER, display INTEGER, nav_display INTEGER, alias TEXT, son INTEGER NOT NULL DEFAULT 0, arts INTEGER NOT NULL DEFAULT 0, videos INTEGER NOT NULL DEFAULT 0); INSERT INTO nn_cate (cid, name, model) VALUES (3, '电影', 0), (5, '资讯', 1)";
$taskDdl = "CREATE TABLE nn_scheduler_tasks (id INTEGER PRIMARY KEY, type TEXT, param TEXT, status INTEGER NOT NULL DEFAULT 0, retry INTEGER NOT NULL DEFAULT 0, error TEXT NOT NULL DEFAULT '', create_date INTEGER NOT NULL DEFAULT 0, run_date INTEGER NOT NULL DEFAULT 0, finish_date INTEGER NOT NULL DEFAULT 0)";

PHP;
// 逐字节拼一个 zip：ZipArchive 自己写不出重名条目和 `data//config.php` 这类路径。$entries 每项为 [条目名, 内容, Unix 权限位]
$rawZip = static function (string $file, array $entries): ZipArchive {
    $files = $central = '';
    foreach ($entries as $e) {
        $meta = pack('vvvvvVVVvv', 20, 0, 0, 0, 0x5a21, crc32($e[1]), strlen($e[1]), strlen($e[1]), strlen($e[0]), 0);
        $central .= "PK\x01\x02" . pack('v', 0x031e) . $meta . pack('vvvVV', 0, 0, 0, ($e[2] ?? 0100644) << 16, strlen($files)) . $e[0];
        $files .= "PK\x03\x04" . $meta . $e[0] . $e[1];
    }
    file_put_contents($file, $files . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($entries), count($entries), strlen($central), strlen($files), 0));
    $zip = new ZipArchive();
    propAssert(true === $zip->open($file) && $zip->numFiles === count($entries), 'the crafted zip does not open');
    return $zip;
};

// =========================================================================
// P77: 安装向导随机 CSRF 密钥与备份后缀、后台登录锁定文案一致、Cookie 根路径兜底清除
// =========================================================================
runProperty('P77', 'Installer uses random CSRF secret and .php backup, admin lockout text matches, logout clears root cookies', 1, static function (PropRng $r, int $t) use ($runChildPhp) {
    $instSrc = (string)file_get_contents(APP_PATH . 'core/install/index.php');
    propAssert(str_contains($instSrc, 'install_csrf_secret()') && !str_contains($instSrc, 'nncms_install_bootstrap_'), 'installer still uses deterministic bootstrap CSRF key');
    propAssert(str_contains($instSrc, '.installed.bak.php') && !str_contains($instSrc, '.installed.bak\''), 'installer still renames database.php to non-php .installed.bak');
    propAssert(str_contains($instSrc, '.install_csrf_key.php') && str_contains($instSrc, 'install_csrf_fallback_path()'), 'installer does not clean up CSRF key files after install');

    // 在子进程中抽取 install_csrf_* 辅助函数实测：两次独立目录生成不同 64-hex 随机密钥，同目录跨请求稳定，且文件以 <?php exit 保护
    if (function_exists('proc_open')) {
        $site1 = sys_get_temp_dir() . '/p77_a_' . getmypid() . '_' . bin2hex(random_bytes(3));
        $site2 = sys_get_temp_dir() . '/p77_b_' . getmypid() . '_' . bin2hex(random_bytes(3));
        mkdir($site1 . '/runtime', 0755, true);
        mkdir($site2 . '/runtime', 0755, true);
        try {
            $probe = <<<'PHP'
$src = (string)file_get_contents($root . '/core/install/index.php');
$start = strpos($src, 'function install_csrf_dir_is_private(');
$end = strpos($src, 'function install_assert_same_origin()');
eval(substr($src, $start, $end - $start));
$k1 = install_csrf_secret();
$k2 = install_csrf_secret();
$raw = (string)@file_get_contents(APP_PATH . 'runtime/.install_csrf_key.php');
$tok = install_csrf_token($k1);
echo json_encode(array(
    'k1' => $k1,
    'k2' => $k2,
    'raw_head' => substr($raw, 0, 26),
    'ok_today' => install_verify_csrf($tok, $k1),
    'ok_prev' => install_verify_csrf(install_csrf_token($k1, -1), $k1),
    'bad_tok' => install_verify_csrf(str_repeat('0', 32), $k1),
));
PHP;
            $r1 = $runChildPhp($probe, $site1);
            $r2 = $runChildPhp($probe, $site2);
            propAssert(preg_match('/^[a-f0-9]{64}$/', (string)$r1['k1']) === 1 && $r1['k1'] === $r1['k2'], 'install CSRF secret is not stable 64-hex');
            propAssert(preg_match('/^[a-f0-9]{64}$/', (string)$r2['k1']) === 1 && $r1['k1'] !== $r2['k1'], 'two fresh installs produced the same CSRF secret');
            propAssert(str_starts_with((string)$r1['raw_head'], "<?php exit('Access Denied'"), 'install CSRF secret file lacks PHP exit guard');
            propAssert($r1['ok_today'] === true && $r1['ok_prev'] === true && $r1['bad_tok'] === false, 'install CSRF verification failed');
        } finally {
            rmdir_recusive($site1);
            rmdir_recusive($site2);
        }
    }

    // 后台登录账户级锁定文案前后统一，避免借提示词差异枚举账户是否存在
    $admSrc = (string)file_get_contents(APP_PATH . 'core/app/Service/Admin/AdminIndexService.php');
    propAssert(substr_count($admSrc, '该账户登录失败次数过多，请稍后再试') >= 2 && !str_contains($admSrc, '该账户在过去 10 分钟内'), 'AdminIndexService lockout messages diverge');

    // 前台/会员登出均补根路径 `/` 清理，与 admin_token_clean() 一致
    $uaSrc = (string)file_get_contents(APP_PATH . 'core/app/Service/Account/UserAuthService.php');
    $fuSrc = (string)file_get_contents(APP_PATH . 'core/app/Service/Front/UserService.php');
    propAssert(str_contains($uaSrc, "\$rootOpt['path'] = '/';") && str_contains($fuSrc, "\$rootOpt['path'] = '/';"), 'UserAuthService/Front\\UserService missing root-path cookie fallback cleanup');
});

// =========================================================================
// P78: 商店替换清单只返回签过名的那份；升级包、主题、插件都不能被旧版本顶替
// =========================================================================
runProperty('P78', 'Signed store data is what gets used, and no signed old package can downgrade a site', 1, static function (PropRng $r, int $t) use ($runChildPhp) {
    $cloud = \App\Service\System\CloudOpsService::class;
    // 版本闸：缺版本、与商店下发不一致、比当前旧，一律拒绝；同版本允许（修复安装）
    foreach (array(
        array('1.0.6', '1.0.5', '1.0.6', true), array('1.0.5', '1.0.5', '1.0.5', true), array('1.0.10', '1.0.9', '', true), array('1.0.0', '', '', true),
        array('', '1.0.5', '1.0.6', false), array('', '', '', false), array('1.0.7', '1.0.5', '1.0.6', false), array('1.0.4', '1.0.5', '1.0.4', false),
        array('1.0.4', '1.0.5', '', false), array('1.0.9', '1.0.10', '1.0.9', false), array('1.0.5-beta', '1.0.5', '', false),
    ) as $c) {
        propAssert($cloud::upgradeVersionAllowed($c[0], $c[1], $c[2]) === $c[3], 'version gate is wrong for ' . json_encode($c));
    }

    // 没有签名的旧商店照常可用；签名不对的一律不返回数据
    $parse = static fn(array $data, array $top = array()): array => $cloud::parseStoreReplacementsResponse((string)json_encode($top + array('code' => 0, 'data' => $data)));
    propAssert($parse(array('list' => array(array('id' => 1)))) === array(array(array('id' => 1)), ''), 'an unsigned legacy response is refused');
    propAssert($parse(array('list' => array(array('id' => 1)), 'sig' => '')) === array(array(array('id' => 1)), ''), 'an empty sig field must count as unsigned');
    foreach (array('', 'oops', '[]', '{"data":{"list":"x"}}', '{"data":"x"}', '"x"') as $raw) {
        list($rows, $err) = $cloud::parseStoreReplacementsResponse($raw);
        propAssert($rows === array() && $err !== '', 'a malformed response is not reported: ' . $raw);
    }
    foreach (array(str_repeat('A', 86) . '==', 'x', array('x'), 1) as $sig) {
        foreach (array(array(array('list' => array(array('id' => 1)), 'list_json' => '[{"id":2}]', 'sig' => $sig, 'exp' => time() + 60), array()), array(array('list' => array(array('id' => 1))), array('sig' => $sig, 'exp' => time() + 60))) as $c) {
            list($rows, $err) = $parse($c[0], $c[1]);
            propAssert($rows === array() && $err !== '', 'data with a bad signature is returned: ' . json_encode($sig));
        }
    }

    if (!function_exists('sodium_crypto_sign_keypair') || !class_exists('ZipArchive') || !function_exists('proc_open')) return;
    $site = sys_get_temp_dir() . '/p78_' . getmypid() . '_' . bin2hex(random_bytes(3));
    mkdir($site, 0755, true);
    try {
        // 公钥是常量，官方私钥又不在仓库里：在子进程换一把临时密钥，走真实的验签、下载后校验、解压和部署。只有网络、缓存和设置存储是桩
        $res = $runChildPhp(<<<'PHP'
define('APP_VERSION', '1.0.5');
$kp = sodium_crypto_sign_keypair();
define('NNCMS_STORE_SIGN_PUBKEY', base64_encode(sodium_crypto_sign_publickey($kp)));
$sign = static fn(string $m): string => base64_encode(sodium_crypto_sign_detached($m, sodium_crypto_sign_secretkey($kp)));
$net = array('body' => '', 'sig' => '', 'calls' => 0);
function http_download_to_file($url, $dest) {
    global $net;
    $net['calls']++;
    file_put_contents($dest, $net['body']);
    return array('ok' => true, 'bytes' => strlen($net['body']), 'sha256' => hash('sha256', $net['body']), 'error' => 'ok', 'http_code' => 200, 'store_sig' => '', 'store_manifest_sig' => $net['sig'], 'store_sig_exp' => 0);
}
$cache = array('store_site_host' => 'store.invalid');
function cache_get($k) { return $GLOBALS['cache'][$k] ?? null; }
function cache_set($k, $v, $life = 0) { $GLOBALS['cache'][$k] = $v; return true; }
function cache_delete($k) { unset($GLOBALS['cache'][$k]); return true; }
$settings = array();
function setting_get($k) { return $GLOBALS['settings'][$k] ?? null; }
function setting_set($k, $v) { $GLOBALS['settings'][$k] = $v; return true; }
$conf = array('cache_path' => $site . '/runtime/cache/', 'log_path' => $site . '/runtime/log/', 'cloud_api' => 'https://store.invalid/', 'version' => '1.0.5', 'admin_entry' => 'admin.php', 'auth_key' => str_repeat('ab', 32), 'compress' => 0);
$config = array('version' => '1.0.5');
$_SERVER['conf'] = $conf;
App::set('conf', $conf);
foreach (array('data', 'core/config', 'runtime/cache', 'runtime/log', 'runtime/tmp', 'plugins', 'template') as $d) mkdir($site . '/' . $d, 0755, true);
use App\Service\System\CloudOpsService as Cloud;
$pack = static function (array $files) use ($site): string {
    $zip = new ZipArchive();
    $zip->open($site . '/pkg.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $name => $body) $zip->addFromString($name, $body);
    $zip->close();
    $bytes = (string)file_get_contents($site . '/pkg.zip');
    unlink($site . '/pkg.zip');
    return $bytes;
};
$left = static fn(string $prefix): int => count(glob($site . '/runtime/cache/' . $prefix . '*') ?: array());
$out = array();

// 替换清单
$good = '[{"id":7,"old_domain":"a.example","new_domain":"b.example"}]';
$evil = array(array('id' => 7, 'old_domain' => 'a.example', 'new_domain' => 'evil.example'));
$ask = static function (string $payload, int $exp, array $data, bool $top = false) use ($sign): array {
    $s = array('sig' => $sign('store_push|' . hash('sha256', $payload) . '|' . $exp), 'exp' => $exp);
    return Cloud::parseStoreReplacementsResponse((string)json_encode($top ? array('data' => $data) + $s : array('data' => $data + $s), JSON_UNESCAPED_SLASHES));
};
$soon = time() + 600;
$out['rep'] = array(
    'tampered list' => $ask($good, $soon, array('list_json' => $good, 'list' => $evil)),
    'no list at all' => $ask($good, $soon, array('list_json' => $good)),
    'top level sig' => $ask($good, $soon, array('list_json' => $good, 'list' => $evil), true),
    'signed list only' => $ask($good, $soon, array('list' => json_decode($good, true))),
    'empty signed list' => $ask('[]', $soon, array('list_json' => '[]', 'list' => $evil)),
    'edited list_json' => $ask($good, $soon, array('list_json' => json_encode($evil), 'list' => $evil)),
    'expired' => $ask($good, time() - 5, array('list_json' => $good, 'list' => $evil)),
    'far future' => $ask($good, time() + 30 * 86400, array('list_json' => $good, 'list' => $evil)),
);
foreach (array('oops', 'null', '1', '"x"', '') as $payload) $out['invalid'][] = $ask($payload, $soon, array('list_json' => $payload, 'list' => $evil));

// 整站升级
$up = static function (string $pkgVer, string $expected, array $more = array(), string $signedVer = '', string $url = 'https://store.invalid/x.zip', array $options = array()) use (&$net, $pack, $sign, $site, $left): array {
    $logRel = 'runtime/log/' . date('Ym') . '/upgrade_error.php';
    foreach (array('core/config/upgrade_deleted.php', 'pwned.txt', 'migrated.txt', $logRel) as $f) if (is_file($site . '/' . $f)) unlink($site . '/' . $f);
    file_put_contents($site . '/core/x.php', 'live');
    file_put_contents($site . '/old.txt', 'old');
    file_put_contents($site . '/data/config.php', "<?php\nreturn array(\n  'version' => '1.0.5',\n);\n");
    $files = $more + array('core/x.php' => 'pkg');
    if ('' !== $pkgVer) $files['core/config/config.default.php'] = "<?php\nreturn array(\n  'version' => '" . $pkgVer . "',\n);\n";
    $net = array('body' => $pack($files), 'sig' => '', 'calls' => 0);
    $net['sig'] = $sign('cms|upgrade|' . ('' !== $signedVer ? $signedVer : $pkgVer) . '|' . hash('sha256', $net['body']));
    $ok = Cloud::updateDown($url, $expected, $options);
    return array('ok' => $ok, 'live' => file_get_contents($site . '/core/x.php'), 'version' => (include $site . '/data/config.php')['version'], 'old' => is_file($site . '/old.txt'),
        'pwned' => is_file($site . '/pwned.txt'), 'migrated' => is_file($site . '/migrated.txt'), 'left' => $left('upgrade_'), 'calls' => $net['calls'], 'logged' => is_file($site . '/' . $logRel));
};
$cipher = base64_encode((string)openssl_encrypt('https://store.invalid/x.zip', 'AES-256-CBC', hash('sha256', SECRET, true), OPENSSL_RAW_DATA, str_repeat("\0", 16)));
$listOf = static fn(string $body): array => array('core/config/upgrade_deleted.php' => "<?php\n" . $body);
$migration = array('runtime/upgrade_sql.php' => "<?php\nfile_put_contents(APP_PATH . 'migrated.txt', '1');\n");
$out['up'] = array(
    'newer' => $up('1.0.6', '1.0.6', $listOf("/** 清单 */\nreturn array(\n    'old.txt',\n);\n")),
    'same version' => $up('1.0.5', '1.0.5', options: array('repair' => true)),
    'same version, not a repair' => $up('1.0.5', '1.0.5'),
    'migration' => $up('1.0.6', '1.0.6', $migration, options: array('confirm_migration' => true)),
    'migration, not confirmed' => $up('1.0.6', '1.0.6', $migration),
    'older' => $up('1.0.4', '1.0.4'),
    'older than announced' => $up('1.0.4', '1.0.6'),
    'other than announced' => $up('1.0.7', '1.0.6'),
    'signed for the announced version only' => $up('1.0.7', '1.0.6', array(), '1.0.6'),
    'no version inside' => $up('', '1.0.6', array(), '1.0.6'),
    'code in the cleanup list' => $up('1.0.6', '1.0.6', $listOf("file_put_contents(APP_PATH . 'pwned.txt', '1');\nreturn array('old.txt');\n")),
    'encrypted url' => $up('1.0.6', '1.0.6', array(), '', $cipher),
);

// 主题与插件：本机已装 2.0.0
$out['theme'] = $out['plugin'] = array();
foreach (array('1.9.0', '2.0.0', '2.1.0', '') as $ver) {
    foreach (array('template', 'plugins') as $kind) {
        rmdir_recusive($site . '/' . $kind . '/demo');
        mkdir($site . '/' . $kind . '/demo', 0755, true);
        file_put_contents($site . '/' . $kind . '/demo/conf.json', '{"name":"old","version":"2.0.0"}');
    }
    $body = $pack(array('demo/conf.json' => json_encode(array('name' => 'new') + ('' === $ver ? array() : array('version' => $ver))), 'demo/html/index.html' => '<p>x</p>'));
    $net = array('body' => $body, 'sig' => $sign('theme|demo||' . hash('sha256', $body)), 'calls' => 0);
    $ok = App\Service\System\TemplateService::download('https://store.invalid/t.zip', 'demo');
    $out['theme'][$ver] = array($ok, json_decode((string)file_get_contents($site . '/template/demo/conf.json'), true)['name'], $left('theme_'));
}
// storePlugins() 在进程内记住清单，一个子进程只能验证一个插件版本
$body = $pack(array('demo/conf.json' => '{"name":"new","version":"1.9.0"}'));
$net = array('body' => $body, 'sig' => $sign('plugin|demo|1.9.0|' . hash('sha256', $body)), 'calls' => 0);
$cache['store_plugins_v2'] = array(array('dir' => 'demo', 'name' => 'demo', 'version' => '1.9.0', 'software_version' => '', 'download_url' => 'https://store.invalid/p.zip', 'sha256' => '', 'sig' => ''));
$ok = App\Service\System\AddonService::storeUpdate('demo');
$out['plugin'] = array($ok, json_decode((string)file_get_contents($site . '/plugins/demo/conf.json'), true)['name'], App\Service\System\AddonService::$lastError);
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $site);
    } finally {
        rmdir_recusive($site);
    }

    $signed = array(array('id' => 7, 'old_domain' => 'a.example', 'new_domain' => 'b.example'));
    foreach (array('tampered list', 'no list at all', 'top level sig', 'signed list only') as $k) {
        propAssert($res['rep'][$k] === array($signed, ''), "replacements, {$k}: " . json_encode($res['rep'][$k], JSON_UNESCAPED_UNICODE));
    }
    propAssert($res['rep']['empty signed list'] === array(array(), ''), 'a signed empty list must win over the unsigned one');
    foreach (array('edited list_json', 'expired', 'far future') as $k) {
        propAssert($res['rep'][$k][0] === array() && $res['rep'][$k][1] !== '', "replacements, {$k}: accepted");
    }
    foreach ($res['invalid'] as $i => $row) {
        propAssert($row === array(array(), '商店替换清单签名载荷格式无效'), "a signed payload that is not a list must fail closed (#{$i}): " . json_encode($row, JSON_UNESCAPED_UNICODE));
    }

    $applied = static fn(array $u, string $ver): bool => $u['ok'] === true && $u['live'] === 'pkg' && $u['version'] === $ver && $u['left'] === 0;
    propAssert($applied($res['up']['newer'], '1.0.6') && !$res['up']['newer']['old'], 'a normal upgrade broke: ' . json_encode($res['up']['newer']));
    propAssert($applied($res['up']['same version'], '1.0.5'), 'a same-version repair is refused: ' . json_encode($res['up']['same version']));
    propAssert($applied($res['up']['migration'], '1.0.6') && $res['up']['migration']['migrated'], 'the packaged migration did not run: ' . json_encode($res['up']['migration']));
    foreach (array('same version, not a repair', 'migration, not confirmed', 'older', 'older than announced', 'other than announced', 'signed for the announced version only', 'no version inside', 'code in the cleanup list', 'encrypted url') as $k) {
        $u = $res['up'][$k];
        propAssert($u['ok'] === false && $u['live'] === 'live' && $u['version'] === '1.0.5' && $u['old'] && !$u['pwned'] && !$u['migrated'], "upgrade, {$k}: the site changed: " . json_encode($u));
        propAssert($u['left'] === 0 && $u['logged'], "upgrade, {$k}: files left behind or nothing logged: " . json_encode($u));
    }
    propAssert($res['up']['encrypted url']['calls'] === 0, 'an encrypted address is still decoded and downloaded');

    propAssert($res['theme']['1.9.0'] === array(false, 'old', 0), 'an older theme replaced the installed one: ' . json_encode($res['theme']['1.9.0']));
    foreach (array('2.0.0', '2.1.0', '') as $ver) {
        propAssert($res['theme'][$ver] === array(true, 'new', 0), "theme version '{$ver}' is refused: " . json_encode($res['theme'][$ver]));
    }
    propAssert($res['plugin'][0] === false && $res['plugin'][1] === 'old' && str_contains($res['plugin'][2], '2.0.0'), 'an older plugin replaced the installed one: ' . json_encode($res['plugin'], JSON_UNESCAPED_UNICODE));
});

// =========================================================================
// P79: 改名后的后台入口不出现在前台链接里；没开 CDN 不信回环转发头；模板里 `$v.count('x')` 不会编译成动态调用
// =========================================================================
runProperty('P79', 'The renamed admin entry stays private, loopback headers need cdn_on, dotted calls stay inert', 1, static function (PropRng $r, int $t) use ($runChildPhp) {
    require_once APP_PATH . 'core/model/view.php';
    if (!function_exists('group_access')) {
        // 与 core/model/user.php 里的同名函数一致；那份文件会和本套件的 user_read 桩重复声明，不能整个加载
        function group_access($gid, $access) { return \App\Service\Account\GroupService::access($gid, $access); }
    }
    $bk = array($_SERVER, $GLOBALS['conf'] ?? null, App::get('conf'), $GLOBALS['gid'] ?? 0, $GLOBALS['grouplist'] ?? array());
    try {
        // 901 能进后台，902 不能，999 是不存在的用户组
        $GLOBALS['grouplist'] = array(901 => array('gid' => 901, 'intoadmin' => 1), 902 => array('gid' => 902, 'intoadmin' => 0));
        foreach (array(0, 1, 2, 3) as $mode) {
            $conf = array('admin_entry' => 'x9k2m.php', 'url_rewrite_on' => $mode, 'path' => '/');
            $GLOBALS['conf'] = $_SERVER['conf'] = $conf;
            App::set('conf', $conf);
            foreach (array(0, 902, 999, 1, 901) as $gid) {
                $GLOBALS['gid'] = $gid;
                foreach (array(3, TRUE) as $access) {
                    $u = url('vod-edit', array('id' => 5), $access);
                    if ($gid === 1 || $gid === 901) {
                        propAssert($u === '/x9k2m.php?0=vod&1=edit&id=5', "mode {$mode}, gid {$gid}: an administrator lost the admin link: {$u}");
                    } else {
                        propAssert(!str_contains($u, 'x9k2m') && $u === url('vod-edit', array('id' => 5), FALSE), "mode {$mode}, gid {$gid}: the admin entry leaked: {$u}");
                    }
                }
            }
        }
        $GLOBALS['gid'] = 0;
        propAssert(!str_contains(url('x', array(), 3), 'x9k2m'), 'url(x, [], 3) leaked the admin entry');

        // 回环上的转发头谁都能写进来，开了 cdn_on 才信；直连的 Cloudflare 边缘不受影响
        $https = static function (string $remote, array $headers, array $conf): bool {
            unset($_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_CF_VISITOR'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP']);
            $_SERVER = $headers + array('REMOTE_ADDR' => $remote, 'SERVER_PORT' => 80, 'HTTPS' => 'off') + $_SERVER;
            return http_is_https($conf);
        };
        $proto = array('HTTP_X_FORWARDED_PROTO' => 'https');
        $visitor = array('HTTP_CF_VISITOR' => '{"scheme":"https"}');
        $claimsCf = array('HTTP_X_FORWARDED_FOR' => '203.0.113.9, 173.245.48.1');
        foreach (array('127.0.0.1', '::1') as $lo) {
            foreach (array($proto, $visitor, $proto + $claimsCf, $visitor + $claimsCf) as $h) {
                foreach (array(array('cdn_on' => 0), array()) as $c) {
                    propAssert(!$https($lo, $h, $c), "{$lo} is trusted without cdn_on: " . json_encode($h));
                }
            }
            propAssert($https($lo, $proto, array('cdn_on' => 1)) && $https($lo, $visitor, array('cdn_on' => 1)), "{$lo} is no longer trusted with cdn_on");
            propAssert($https($lo, array(), array('force_https' => 1)), 'force_https stopped working');
        }
        propAssert($https('173.245.48.1', $proto, array('cdn_on' => 0)) && $https('173.245.48.1', $visitor, array('cdn_on' => 0)), 'a direct Cloudflare peer is refused');
        propAssert(!$https('173.245.48.1', $visitor, array('cdn_on' => 0, 'cdn_auto_cloudflare' => 0)), 'cdn_auto_cloudflare=0 is ignored');
        propAssert(!$https('203.0.113.9', $proto + $visitor, array('cdn_on' => 1)), 'an arbitrary peer is trusted');
    } finally {
        list($_SERVER, $GLOBALS['conf'], $appConf, $GLOBALS['gid'], $GLOBALS['grouplist']) = $bk;
        App::set('conf', $appConf);
    }

    // 后台页面自己（含未登录的登录页）仍要拿到真实入口
    if (function_exists('proc_open')) {
        $admin = $runChildPhp(<<<'PHP'
define('IN_ADMIN', true);
$_SERVER['conf'] = array('admin_entry' => 'x9k2m.php', 'url_rewrite_on' => 0);
App::set('conf', $_SERVER['conf']);
$GLOBALS['gid'] = 0;
echo json_encode(array(url('index', '', TRUE), url('x', array(), 3)));
PHP, sys_get_temp_dir());
        propAssert($admin === array('/x9k2m.php?0=index', '/x9k2m.php?0=x'), 'back-office pages lost their own address: ' . json_encode($admin));
    }

    // 保存闸与编译器对点号路径的理解必须一致：放行的表达式不能编译出 `$v['x'](...)`
    $scan = static fn(string $e): array => \App\Service\System\LexicalSafetyService::scanTemplate('{if:' . $e . '}x{/if}');
    $bad = array("\$v.count('arg')", "\$v.a.count ('arg')", "!empty(\$v.a) && \$v.strtolower('ID')", "\$v.0('arg')", "\$v.array('arg')", "\$v.a.0count('arg')");
    for ($i = 0; $i < 200; $i++) {
        $e = '$v';
        for ($k = $r->range(1, 3); $k > 0; $k--) $e .= '.' . $r->pick(array('count', 'a', '0', 'array', 'strtolower', 'b2', '12', 'intval', '_x', 'isset'));
        $bad[] = $e . $r->pick(array('(', ' (', "\t(")) . $r->pick(array("'a'", '$v.a', '1')) . ')';
    }
    foreach ($bad as $e) {
        $compiled = rep_vars(rep_dot($e));
        propAssert(!preg_match('/\]\s*\(/', $compiled) && !preg_match("/'\]\w/", $compiled), "{$e} compiles to {$compiled}");
        propAssert(!empty($scan($e)), "the save gate accepts {$e}");
    }
    propAssert(!empty($scan("\$v.count/**/('arg')")), 'a comment hides the call from the save gate');
    foreach (array(
        '$v.a.b' => "\$v['a']['b']",
        'count($v.items) > 0' => "count(\$v['items']) > 0",
        '$v.a.(int)($v.b) == 1' => "\$v['a'].(int)(\$v['b']) == 1",
        '$v.a . count($v.b)' => "\$v['a'] . count(\$v['b'])",
        '$v.count == 1' => "\$v['count'] == 1",
        '($v.a) && (count($v.b))' => "(\$v['a']) && (count(\$v['b']))",
        "!empty(\$v.a)&&\$v.b=='x'" => "!empty(\$v['a'])&&\$v['b']=='x'",
    ) as $e => $want) {
        propAssert(rep_dot($e) === $want, "{$e} compiles to " . rep_dot($e));
        propAssert(empty($scan($e)), "the save gate refuses {$e}: " . json_encode($scan($e)));
    }
});

// =========================================================================
// P80: 用字符实体写的 // 与 /\ 浏览器照样当外站地址：富文本、播放器和影片编辑都要拦
// =========================================================================
runProperty('P80', 'Entity-encoded protocol-relative URLs are refused in rich text, player frames and the video editor', 1, static function (PropRng $r, int $t) use ($runChildPhp) {
    $edit = \App\Service\Admin\VodEditService::class;
    $bad = array('/&#47;evil.example', '/&sol;evil.example', '/&#92;evil.example', '/&#47evil.example', '/&bsol;evil.example', '/&#9;/evil.example', '/&Tab;&sol;evil.example', '/&amp;#47;evil.example', '//evil.example', '/\\evil.example');
    // 随机组合：斜杠的各种写法之间夹浏览器会忽略的换行和制表符
    for ($i = 0; $i < 100; $i++) {
        $u = '/';
        for ($k = $r->range(0, 2); $k > 0; $k--) $u .= $r->pick(array('&#9;', '&Tab;', '&#10;', '&NewLine;', '&#x0d;', '&#13'));
        $bad[] = $u . $r->pick(array('&#47;', '&#047;', '&#47', '&#x2f;', '&#X2F;', '&#x2f', '&#x0002F;', '&sol;', '&#92;', '&#92', '&#x5c;', '&#x5C', '&bsol;')) . 'w.evil.example/' . $r->str(1, 6, 'xyz0189'); // 省略分号的十六进制实体会吞掉后面的 a-f，主机名不能以它们开头
    }
    foreach ($bad as $u) {
        foreach (array('<a href="%s">t</a>', "<a href='%s'>t</a>", '<img src="%s">', '<area href="%s">') as $tag) {
            $html = xn_html_safe(sprintf($tag, $u));
            propAssert(!str_contains($html, 'evil.example'), "xn_html_safe kept {$u}: {$html}");
        }
        $frame = player_parse_build('/{url}', 1, 1, 1, substr($u, 1));
        propAssert($frame === '', "player_parse_build framed {$u}: {$frame}");
        propAssert(!$edit::picUrlAllowed($u), "the video editor accepts the picture {$u}");
    }
    foreach (array('javascript:alert(1)', '&#106;avascript:alert(1)', 'data&colon;image/png,x', 'upload/a.jpg', 'https:\\\\evil.example', 'ftp://a.example/x.jpg', '') as $u) {
        propAssert(!$edit::picUrlAllowed($u), 'the video editor accepts the picture ' . $u);
    }

    // 正常地址原样保留；`&#20828;` 是汉字，不能按单字节误读成反斜杠
    foreach (array('/upload/a.jpg', 'https://a.example/x.jpg?a=1&b=2', 'http://a.example/x.jpg?u=//b.example/y', '/search/&#20828;.html?a=1&amp;b=2', '/a?u=https://b.example/x') as $u) {
        propAssert(xn_html_safe('<a href="' . $u . '">t</a>') === '<a href="' . $u . '">t</a>', 'xn_html_safe changed ' . $u . ': ' . xn_html_safe('<a href="' . $u . '">t</a>'));
        propAssert(str_contains(xn_html_safe('<img src="' . $u . '">'), 'src="' . $u . '"'), 'xn_html_safe dropped the image ' . $u);
        propAssert($edit::picUrlAllowed($u), 'the video editor refuses ' . $u);
    }
    propAssert(player_parse_build('/player/?url=', 1, 2, 3, 'https://a.example/1.m3u8?x=1&y=2') === '/player/?url=https://a.example/1.m3u8?x=1&y=2', 'a site player address changed');
    propAssert(player_parse_build('/p/{vid}-{sid}-{nid}?u={url}', 1, 2, 3, 'abc') === '/p/1-2-3?u=abc', 'placeholders changed');
    propAssert(player_parse_build('https://jx.example/?url=', 1, 2, 3, 'https://a.example/1.m3u8') === 'https://jx.example/?url=https://a.example/1.m3u8', 'a remote parser address changed');

    // 播放地址：逐集过协议闸，线路段数不变，其余原样
    foreach (array(
        '' => '',
        '第01集$https://a.example/1.m3u8#第02集$HTTP://a.example/2.m3u8$$$正片$https://b.example/x$y.mp4' => null,
        '第1集$abc123#https://a.example/bare.m3u8$$$$$$第1集$/upload/v/1.mp4' => null,
        '第1集$javascript:alert(1)#第2集$https://a.example/2.m3u8' => '第2集$https://a.example/2.m3u8',
        '第1集$javascript&colon;alert(1)$$$正片$https://b.example/x.mp4' => '$$$正片$https://b.example/x.mp4',
        '第1集$java&Tab;script:alert(1)$$$第1集$vbscript:x$$$第1集$ftp://a.example/1' => '$$$$$$',
        '第1集$&#106;avascript:alert(1)' => '',
    ) as $in => $want) {
        propAssert($edit::filterPlayUrls((string)$in) === ($want ?? $in), "play_url {$in} became " . $edit::filterPlayUrls((string)$in));
    }
    // 与采集入库的同名规则一致，免得同一条地址采集能进、手工保存就丢
    $m = new \ReflectionMethod(\App\Service\Collection\ApiExecutionService::class, 'filterPlayUrlScheme');
    PHP_VERSION_ID < 80100 and $m->setAccessible(true);
    for ($i = 0; $i < 100; $i++) {
        $eps = array();
        for ($k = $r->range(0, 4); $k > 0; $k--) $eps[] = $r->pick(array('第1集$', '', 'HD$')) . $r->pick(array('https://a.example/1.m3u8', 'http://b.example/2$3.mp4', 'javascript:x()', 'data:text/html,x', 'rtmp://c.example/l', 'id_9', '/v/1.mp4', ''));
        $g = implode('#', $eps);
        propAssert($edit::filterPlayUrls($g) === $m->invoke(null, $g), "differs from the import filter for {$g}");
    }

    // 走真实的编辑保存与海报同步：只有存库、商店请求是桩
    if (!function_exists('proc_open') || !extension_loaded('curl')) return;
    $save = static fn(array $post): array => $runChildPhp('$post = ' . var_export($post, true) . ';' . <<<'PHP'
$conf = array('auth_key' => str_repeat('ab', 32), 'sitename' => '');
$_SERVER['conf'] = $conf;
App::set('conf', $conf);
$_SERVER['HTTP_USER_AGENT'] = 'ua';
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SESSION = array();
$json = true;
require $root . '/core/lib/encrypt.php';
require $root . '/core/admin/admin.func.php';
class OriginStub { public static function saveManual(int $vid, array $update): bool { echo json_encode($update); return false; } }
class_alias('OriginStub', 'App\Service\Collection\VideoOriginService');
$_REQUEST = $post + array('safe_token' => bull_token_set(0, 'admin_vod_update'));
App\Service\Admin\VodEditService::update(1);
PHP, sys_get_temp_dir());
    $row = $save(array('pic' => ' /upload/a.jpg ', 'pic_slide' => 'https://a.example/b.jpg?x=1&y=2', 'play_url' => '第1集$java"script:alert(1)#第2集$https://a.example/2.m3u8$$$第1集$data&colon;text/html,x#第2集$id_9'));
    propAssert(array($row['pic'] ?? null, $row['pic_slide'] ?? null) === array('/upload/a.jpg', 'https://a.example/b.jpg?x=1&y=2'), 'the editor changed a normal picture address: ' . json_encode($row, JSON_UNESCAPED_UNICODE));
    propAssert($row['play_url'] === '第2集$https://a.example/2.m3u8$$$第2集$id_9', 'the editor saved play_url as ' . $row['play_url']);
    // 引号在入库前会被剥掉：`/"/host` 剥完就是外站地址
    foreach (array('pic' => '/&#47;evil.example/a.jpg', 'pic_slide' => '/"/evil.example/a.jpg') as $field => $u) {
        $row = $save(array($field => $u));
        propAssert(($row['code'] ?? null) === -1 && !isset($row['pic']), "the editor saved {$field}={$u}: " . json_encode($row, JSON_UNESCAPED_UNICODE));
    }
    $sent = $runChildPhp(<<<'PHP'
class CloudStub { public static function codes() { return array('hb' => '/?hb'); } public static function cloudUrl($u) { return 'https://store.invalid/?hb'; } }
class_alias('CloudStub', 'App\Service\System\CloudOpsService');
function outbound_request_context() { return ''; }
function _curl_setup() { return curl_init(); }
function outbound_curl_exec() { return json_encode(array('hb' => array(
    array('douban_id' => '1', 'pic_slide' => '/&#47;evil.example/a.jpg'), array('douban_id' => '2', 'pic_slide' => '/"/evil.example/a.jpg'), array('douban_id' => '3', 'pic_slide' => 'https://a.example/b.jpg'),
    array('douban_id' => '4', 'pic_slide' => '/upload/c.jpg'), array('douban_id' => '', 'pic_slide' => '/upload/d.jpg'), array('douban_id' => '5', 'pic_slide' => '/&sol;evil.example/a.jpg'),
))); }
class RepoStub { public static function vod() { return new class { public function bigUpdate($cond, $update, $db) { echo json_encode($update); return 0; } }; } }
class_alias('RepoStub', 'App\Repository\RepositoryFactory');
App\Service\Admin\VodEditService::posterSync();
PHP, sys_get_temp_dir());
    propAssert(array_map('current', $sent) === array(3 => 'https://a.example/b.jpg', 4 => '/upload/c.jpg'), 'poster sync wrote ' . json_encode($sent));
});

// =========================================================================
// P81: 静态路径、升级包与主题包：换个写法绕过检查的路径一律拒绝
// =========================================================================
runProperty('P81', 'Path tricks cannot reach plugin internals, runtime config or executable theme markup', 1, static function (PropRng $r, int $t) use ($runChildPhp, $rawZip) {
    foreach (array(
        '/template/default/html./index.html', '/template/default/html /index.html', '/template/default/html. ./x.css', '/runtime./log/a.txt', '/upload/a.jpg.', '/upload/a.jpg ', '/data /x.txt',
        '/plugins/demo/hook/x.js', '/plugins/demo/HOOK/x.js', '/plugins/demo/overwrite/static/x.css', '/plugins/demo/view/html/x.css', '/plugins/demo//view\\html/x.css', '/plugins/demo/template/x.css', '/plugins/demo/hook',
    ) as $p) {
        propAssert(static_path_is_blocked($p), 'not blocked: ' . $p);
    }
    foreach (array('/upload/a.b.jpg', '/upload/my file.jpg', '/plugins/demo/static/x.js', '/plugins/demo/view/x.css', '/plugins/demo/view/js/html/x.js', '/plugins/hook/x.js', '/template/demo/css/a.css', '/static/hook/x.js') as $p) {
        propAssert(!static_path_is_blocked($p), 'wrongly blocked: ' . $p);
    }

    $cloud = \App\Service\System\CloudOpsService::class;
    $theme = \App\Service\System\TemplateService::class;
    $base = sys_get_temp_dir() . '/p81_' . getmypid() . '_' . bin2hex(random_bytes(3));
    mkdir($base . '/site/template/demo/html', 0755, true);
    $n = 0;
    try {
        // 软链能不能建取决于系统；建不了就跳过与软链有关的断言
        $links = @symlink($base . '/site/template/demo/html', $base . '/site/template/demo/pub');
        if ($links && function_exists('proc_open')) {
            foreach (array('site/template/demo/css', 'site/upload', 'disk') as $d) mkdir($base . '/' . $d, 0755, true);
            foreach (array('site/template/demo/html/s.txt', 'site/template/demo/css/a.css', 'site/upload/a.jpg', 'disk/b.jpg') as $f) file_put_contents($base . '/' . $f, 'BODY');
            symlink($base . '/site/template/demo/css/a.css', $base . '/site/template/demo/css/link.css');
            symlink($base . '/disk', $base . '/site/addons'); // 允许目录整个挂在站外的数据盘上
            // 返回 [HTTP 状态码（没发送状态行时为 false）, 响应正文]
            $request = static fn(string $p): array => $runChildPhp('ob_start(); register_shutdown_function(static function () { $b = ob_get_clean(); echo json_encode(array(http_response_code(), $b)); }); serveStaticFile(' . var_export($p, true) . ');', $base . '/site');
            foreach (array('/template/demo/css/a.css' => true, '/upload/a.jpg' => true, '/addons/b.jpg' => true, '/template/demo/pub/s.txt' => false, '/template/demo/css/link.css' => false, '/template/demo/html/s.txt' => false) as $p => $served) {
                $res = $request($p);
                propAssert($served ? $res[1] === 'BODY' : $res === array(404, ''), "{$p}: " . json_encode($res));
            }
            // 搜索翻页把关键词原样放进路径，这类地址不读磁盘文件，要交还给动态路由（返回 false，不发 404）
            foreach (array('/search/S.W.A.T./2.html', '/search/Dr. /3.html', '/search/a.b.js') as $p) {
                propAssert($request($p) === array(false, ''), "{$p} no longer reaches the page router: " . json_encode($request($p)));
            }
            foreach (array('/data./x.txt', '/Core /x.js', '/search/.env.txt') as $p) {
                propAssert($request($p) === array(404, ''), "{$p}: " . json_encode($request($p)));
            }
        }

        if (class_exists('ZipArchive')) {
            // 返回 [条目校验结论, 解压结论]
            $try = static function (array $entries, int ...$limit) use ($rawZip, $cloud, $base, &$n): array {
                $n++;
                $zip = $rawZip("{$base}/{$n}.zip", $entries);
                $got = array($cloud::validateUpgradeZip($zip), $cloud::extractZipBounded($zip, "{$base}/out{$n}", 1048576, ...$limit));
                $zip->close();
                return $got;
            };
            $ok = array(array('core/', ''), array('core/a.php', 'A'), array('static/b.js', 'B'), array('data/readme.txt', 'C'));
            propAssert($try($ok) === array(true, true) && file_get_contents("{$base}/out{$n}/core/a.php") === 'A' && file_get_contents("{$base}/out{$n}/static/b.js") === 'B', 'a normal package is refused');
            propAssert($try($ok, 4) === array(true, true) && $try($ok, 3) === array(true, false), 'the entry limit is not enforced');
            foreach (array(
                'data//config.php', 'data///database.php', 'core//config/config.php', 'core/config//site.php', 'core\\\\config.php', 'data/site.php', 'core/config/site.php', 'DATA/Site.PHP', 'data/config.php',
            ) as $name) {
                propAssert($try(array(array($name, 'x'))) === array(false, false), 'accepted ' . $name);
            }
            foreach (array(
                array('core/a.php', 'core/a.php'), array('core/a.php', 'CORE/A.PHP'), array('core/a.php', 'core\\a.php'), array('core/', 'core/'), array('core/a', 'core/a/'),
            ) as $pair) {
                propAssert($try(array(array($pair[0], '1'), array('static/x.js', 'x'), array($pair[1], '2'))) === array(false, false), 'duplicate entries accepted: ' . json_encode($pair));
            }
            propAssert($try(array(array('core/link', '/etc', 0120777))) === array(false, false), 'a symlink entry is accepted');

            if ($links) {
                // 解压目录里预先埋了指向外面的软链：不能顺着它建目录或写文件
                mkdir($base . '/outside');
                foreach (array(array('core/sub/a.php', 'A'), array('core/a.php', 'A'), array('core/sub/', '')) as $e) {
                    mkdir($dest = "{$base}/trap" . ++$n);
                    symlink($base . '/outside', $dest . '/core');
                    $zip = $rawZip("{$base}/{$n}.zip", array($e));
                    propAssert(!$cloud::extractZipBounded($zip, $dest, 1048576), $e[0] . ' was extracted through a symlink');
                    propAssert(glob($base . '/outside/*') === array(), $e[0] . ' reached a directory outside the target');
                    $zip->close();
                }
                // 解压目录本身经软链访问是正常部署
                mkdir($base . '/real');
                symlink($base . '/real', $base . '/alias');
                $zip = $rawZip($base . '/alias.zip', $ok);
                propAssert($cloud::extractZipBounded($zip, $base . '/alias', 1048576) && is_file($base . '/real/core/a.php'), 'a symlinked cache directory stopped working');
                $zip->close();
            }
        }

        // 清理清单只当数据读：除「return 字符串数组」外的任何写法都不认，也不执行
        $list = static function (string $code) use ($cloud, $base): ?array {
            file_put_contents($base . '/list.php', $code);
            return $cloud::loadLiteralStringListPhp($base . '/list.php');
        };
        propAssert($cloud::loadLiteralStringListPhp(APP_PATH . 'core/config/upgrade_deleted.php') === (include APP_PATH . 'core/config/upgrade_deleted.php'), 'the shipped cleanup list cannot be read');
        propAssert($list("<?php\n// x\nreturn ['a', \"b/c.php\"];") === array('a', 'b/c.php') && $list('<?php return array();') === array(), 'a plain list is refused');
        $mark = var_export($base . '/ran.txt', true);
        foreach (array(
            "<?php touch({$mark}); return array('a');", "<?php return array('a'); touch({$mark});", "<?php return array(touch({$mark}));", "<?php return array(('touch')({$mark}));", "<?php return ('touch')({$mark});", "<?php return ['touch']({$mark});",
            '<?php return array(`id`);', '<?php $x = "a"; return array($x);', '<?php return array("a{$argv}");', "<?php return array(APP_PATH . 'a');", "<?php return array(PHP_VERSION);", "<?php return array('a' . 'b');",
            "<?php return array('k' => 'a');", "<?php return array(array('a'));", "<?php return array('a' 'b');", "<?php return array(,);", "<?php return array('a',,'b');", "<?php return ['a');", "<?php return array('a')", "<?php return 'a';", '<?php return 1;', "['a']", "x<?php return array('a');", '',
        ) as $code) {
            propAssert($list($code) === null, 'accepted as a plain list: ' . $code);
        }
        propAssert(!file_exists($base . '/ran.txt'), 'the cleanup list was executed');
        propAssert($cloud::loadLiteralStringListPhp($base . '/missing.php') === null, 'a missing list must not look like an empty one');

        // 主题包：能在浏览器里跑脚本的标记文件只许放在 <目录>/html/ 下，服务器可解析的 shtml 等一律不收
        $check = static function (string $rel) use ($theme, $base, &$n): string {
            $root = "{$base}/t" . ++$n;
            mkdir(dirname("{$root}/{$rel}"), 0755, true);
            file_put_contents($root . '/demo/conf.json', '{"name":"demo"}');
            file_put_contents("{$root}/{$rel}", '<p>x</p>');
            return $theme::extractedThemeError($root, 'demo');
        };
        foreach (array('demo/evil.shtml', 'demo/html/evil.shtml', 'demo/a.SHTML', 'demo/a.xht', 'demo/html/a.xht', 'demo/a.mhtml', 'demo/a.mht', 'demo/a.html', 'demo/css/a.htm', 'demo/a.xhtml', 'demo/js/a.xml', 'demo/HTML/a.html', 'demo/sub/html/a.html', 'demo/html.html') as $rel) {
            propAssert($check($rel) !== '', 'theme file accepted: ' . $rel);
        }
        foreach (array('demo/html/a.html', 'demo/html/user/a.htm', 'demo/html/a.xml', 'demo/css/a.css', 'demo/img/a.svg') as $rel) {
            propAssert($check($rel) === '', 'theme file refused: ' . $rel . ': ' . $check($rel));
        }
    } finally {
        rmdir_recusive($base);
    }
});

// =========================================================================
// P82: 反代来源判定：没开 cdn_on 只认直连的 Cloudflare 边缘；回环反代转来的 X-Real-IP 要和最右侧 XFF 对得上；X-Forwarded-Host 只认离本站最近的一跳
// =========================================================================
runProperty('P82', 'Loopback proxy headers cannot impersonate Cloudflare and the nearest X-Forwarded-Host wins', 1, static function (PropRng $r, int $t) {
    require_once APP_PATH . 'core/admin/admin.func.php';
    $bkServer = $_SERVER;
    $bkConf = $GLOBALS['conf'] ?? array();
    $request = static function (int $cdnOn, array $server) use ($bkServer, $bkConf): void {
        $c = array_merge($bkConf, array('cdn_on' => $cdnOn, 'cdn_trusted_ips' => '', 'cdn_ip_header' => '', 'site_host' => '', 'allowed_hosts' => ''));
        unset($c['cdn_auto_cloudflare']);
        $_SERVER = $bkServer;
        foreach (array('HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_HOST', 'HTTP_ORIGIN', 'HTTP_SEC_FETCH_SITE') as $k) unset($_SERVER[$k]);
        $_SERVER = array_merge($_SERVER, $server);
        $GLOBALS['conf'] = $_SERVER['conf'] = $c;
        App::set('conf', $c);
    };
    $cf = '173.245.48.9';        // Cloudflare 边缘网段内
    $visitor = '198.51.100.7';
    $attacker = '203.0.113.66';  // 反代看到的真实来源
    $claimed = '192.0.2.10';     // 攻击者想冒充的访客
    try {
        // 1. cdn_on=0：回环反代转来的头不算数；直连的边缘照旧还原访客
        foreach (array(
            array('REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => $cf),
            array('REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => $cf),
            array('REMOTE_ADDR' => '::1', 'HTTP_X_REAL_IP' => '2606:4700::9'),
        ) as $spoof) {
            $request(0, $spoof + array('HTTP_CF_CONNECTING_IP' => $claimed));
            propAssert(ip() === $spoof['REMOTE_ADDR'], 'cdn_on=0 trusted a loopback proxy header: ' . json_encode($spoof) . ' got ' . ip());
        }
        $request(0, array('REMOTE_ADDR' => $cf, 'HTTP_CF_CONNECTING_IP' => $visitor));
        propAssert(ip() === $visitor, 'a direct Cloudflare peer is no longer recognised: ' . ip());

        // 2. cdn_on=1：Nginx 标准写法里两个头都指向边缘；反代只写 XFF、放过伪造的 X-Real-IP 时取它看到的真实来源
        $request(1, array('REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => $cf, 'HTTP_X_FORWARDED_FOR' => "$visitor, $cf", 'HTTP_CF_CONNECTING_IP' => $visitor));
        propAssert(ip() === $visitor, 'nginx behind Cloudflare lost the visitor: ' . ip());
        $request(1, array('REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => $cf, 'HTTP_X_FORWARDED_FOR' => "$claimed, $attacker", 'HTTP_CF_CONNECTING_IP' => $claimed));
        propAssert(ip() === $attacker, 'forged X-Real-IP passed as Cloudflare: ' . ip());

        // 3. X-Real-IP 自称边缘时，最右侧外网跳必须也是边缘；认不出的跳按不可信处理
        foreach (array(
            array('', true), array('127.0.0.1', true), array("$visitor, $cf", true), array("$visitor, $cf, 127.0.0.1", true),
            array($attacker, false), array("$cf, $attacker", false), array("$cf, $attacker:4431", false),
            array("$cf, $attacker, 127.0.0.1", false), array("$cf, not-an-ip", false),
        ) as list($xff, $expected)) {
            $request(1, array('REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => $cf, 'HTTP_X_FORWARDED_FOR' => $xff));
            propAssert(request_from_verified_cloudflare('127.0.0.1') === $expected, "X-Forwarded-For '$xff' should " . ($expected ? '' : 'not ') . 'count as Cloudflare');
        }

        // 4. X-Forwarded-Host 靠左的段可能是浏览器自己带来的
        foreach (array(
            array(1, 'evil.example, admin.example.com', 'https://evil.example', false),
            array(1, 'evil.example, admin.example.com', 'https://admin.example.com', true),
            array(1, 'evil.example, admin.example.com:8443 , ', 'https://admin.example.com', true),
            array(1, 'admin.example.com', 'https://admin.example.com', true),
            array(1, ' , ', 'https://admin.example.com', false),
            array(0, 'admin.example.com', 'https://admin.example.com', false),
        ) as list($cdnOn, $forwarded, $origin, $expected)) {
            $request($cdnOn, array('REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'backend.internal', 'HTTP_X_FORWARDED_HOST' => $forwarded, 'HTTP_ORIGIN' => $origin));
            propAssert(admin_same_origin_ok() === $expected, "cdn_on=$cdnOn X-Forwarded-Host '$forwarded' Origin $origin should be " . ($expected ? 'allowed' : 'refused'));
        }
    } finally {
        $_SERVER = $bkServer;
        $GLOBALS['conf'] = $bkConf;
        App::set('conf', $bkConf);
    }
});

// =========================================================================
// P83: 出站主机名：127.0.0.1. 躲过数字 IP 检查被当成域名解析；`-host:port` 在 CURLOPT_RESOLVE 里是删除指令。这些写法不得进解析，也不得进固定列表
// =========================================================================
runProperty('P83', 'Trailing-dot numeric and hyphen-led hosts never reach DNS or the cURL pin list', 1, static function (PropRng $r, int $t) {
    foreach (array('127.0.0.1.', '127.1.', '0x7f000001.', '0177.0.0.1.', '2130706433.', '169.254.169.254.', '-evil.example', 'a.-b.example', '.a.example', 'a..b.example', 'a.example..') as $h) {
        propAssert(!outbound_url_safe("http://$h/", false), "host shape accepted: $h");
        propAssert(!outbound_url_safe("http://$h/"), "host accepted: $h");
    }
    foreach (array('a-b.example', 'cdn_1.example', 'redis_cache', 'xn--tda.example', '93.184.216.34', '[2606:4700:4700::1111]') as $h) {
        propAssert(outbound_url_safe("http://$h/", false), "host shape refused: $h");
    }

    // 离线时 DNS 必然失败，看不出是谁拦下的：换成「任何名字都解析到同一公网地址」的解析器（泛解析、运营商劫持）再测
    if (function_exists('proc_open')) {
        $code = <<<'PHP'
            $asked = array();
            function dns_get_record($host, $type) { $GLOBALS['asked'][] = $host; return DNS_A === $type ? array(array('ip' => '93.184.216.34')) : array(); }
            function gethostbyname($host) { $GLOBALS['asked'][] = $host; return '93.184.216.34'; }
            define('APP_PATH', $argv[1]);
            foreach (array('core/func/globals.php', 'core/func/http.php', 'core/app/Service/System/AttachmentStorage.php') as $f) require APP_PATH . $f;
            $out = array();
            foreach (array('127.0.0.1.', '127.1.', '0x7f000001.', '169.254.169.254.', '127.0.0.1..', '.', 'cdn.example.com.') as $h) $out['ips'][$h] = outbound_host_ips($h);
            $out['asked'] = array_values(array_unique($asked));
            foreach (array('http://127.1./', 'http://-evil.example/', 'http://a..b.example/', 'http://cdn.example.com./', 'http://93.184.216.34/', 'https://CDN.Example.com/x') as $u) {
                $pin = null;
                $out['url'][$u] = outbound_url_safe($u, true, $pin) ? $pin : false;
            }
            $ftp = new ReflectionMethod('App\Service\System\AttachmentStorage', 'ftpPinnedResolve');
            if (PHP_VERSION_ID < 80100) $ftp->setAccessible(true);
            foreach (array('127.0.0.1.', '-ftp.example.com', 'a..b.example', 'ftp.example.com.', '93.184.216.34', 'FTP.Example.com') as $h) {
                try { $out['ftp'][$h] = $ftp->invoke(null, array('host' => $h, 'port' => 21)); } catch (RuntimeException $e) { $out['ftp'][$h] = false; }
            }
            echo json_encode($out);
            PHP;
        $proc = proc_open(array(PHP_BINARY, '-d', 'disable_functions=dns_get_record,gethostbyname', '-r', $code, '--', APP_PATH), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        $got = json_decode((string)stream_get_contents($pipes[1]), true);
        $err = (string)stream_get_contents($pipes[2]);
        proc_close($proc);
        propAssert(is_array($got), 'child with the fake resolver failed: ' . $err);
        propAssert($got['ips'] === array('127.0.0.1.' => false, '127.1.' => false, '0x7f000001.' => false, '169.254.169.254.' => false, '127.0.0.1..' => false, '.' => false, 'cdn.example.com.' => array('93.184.216.34')), 'resolved: ' . json_encode($got['ips']));
        propAssert($got['asked'] === array('cdn.example.com.'), 'numeric hosts were sent to DNS: ' . json_encode($got['asked']));
        propAssert($got['url'] === array('http://127.1./' => false, 'http://-evil.example/' => false, 'http://a..b.example/' => false, 'http://cdn.example.com./' => false,
            'http://93.184.216.34/' => array(), 'https://CDN.Example.com/x' => array('cdn.example.com:443:93.184.216.34')), 'URL pins: ' . json_encode($got['url']));
        propAssert($got['ftp'] === array('127.0.0.1.' => false, '-ftp.example.com' => false, 'a..b.example' => false, 'ftp.example.com.' => false,
            '93.184.216.34' => array(), 'FTP.Example.com' => array('ftp.example.com:21:93.184.216.34')), 'FTP pins: ' . json_encode($got['ftp']));
    }

    function_exists('kv_get') || require_once APP_PATH . 'core/model/kv.php';
    $kv =& kv_request_cache();
    $oldKv = $kv;
    try {
        $kv['attachment_storage'] = array();
        foreach (array('-ftp.example.com', 'ftp.-x.example.com', 'ftp.example.com.', '.ftp.example.com', 'a..b.example', '127.0.0.1.') as $h) {
            $threw = false;
            try {
                \App\Service\System\AttachmentStorage::normalize(array('host' => $h));
            } catch (\InvalidArgumentException $e) {
                $threw = true;
            }
            propAssert($threw, "FTP settings accepted host $h");
        }
        foreach (array('', 'ftp.example.com', 'FTP-1.example.com', '93.184.216.34') as $h) {
            propAssert(\App\Service\System\AttachmentStorage::normalize(array('host' => $h))['host'] === $h, "FTP settings changed host '$h'");
        }
    } finally {
        $kv = $oldKv;
    }
});

// =========================================================================
// P84: 域名替换只改真正指向老域名的地址；写回以主库当前内容为准，提交成功才计数；云端记录按时间先后应用
// =========================================================================
runProperty('P84', 'Domain replacement parses authorities strictly, counts committed rows only and replays rules in order', 1, static function (PropRng $r, int $t) {
    $svc = \App\Service\Content\DomainReplaceService::class;
    // 1. 浏览器把 \ 当 /，真正的主机在它前面；空标签、以连字符开头或结尾的前缀不是子域名
    foreach (array(
        array('https://other.com\.old.com/a', 'old.com'), array('https://other.com\@old.com/a', 'old.com'), array('https://.old.com/a', 'old.com'),
        array('https://a..old.com/a', 'old.com'), array('https://-a.old.com/a', 'old.com'), array('https://a-.old.com/a', 'old.com'),
        array('https://other.com\.old.com:8443/a', 'old.com:8443'), array('https://.old.com:8443/a', 'old.com:8443'), array('https://a..old.com:8443/a', 'old.com:8443'),
        array('https://notold.com/a', 'old.com'),
    ) as list($url, $old)) {
        propAssert($svc::replaceUrlAuthority($url, $old, 'new.com') === $url, "$url was rewritten to " . $svc::replaceUrlAuthority($url, $old, 'new.com'));
    }
    foreach (array(
        array('https://a.b.old.com/a', 'old.com', 'https://a.b.new.com/a'), array('//V2.OLD.com:8443/a', 'old.com', '//V2.new.com:8443/a'),
        array('https://old.com\x', 'old.com', 'https://new.com\x'), array('https://v2.old.com:8443/a', 'old.com:8443', 'https://v2.new.com/a'),
    ) as list($url, $old, $expected)) {
        propAssert($svc::replaceUrlAuthority($url, $old, 'new.com') === $expected, "$url became " . $svc::replaceUrlAuthority($url, $old, 'new.com'));
    }

    // 2. 地址查询串里的 $https:// 是参数值，不是第二个地址
    foreach (array(
        '第1集$https://other.com/play?u=$https://old.com/x' => '第1集$https://other.com/play?u=$https://old.com/x',
        'https://other.com/play?u=$https://old.com/x' => 'https://other.com/play?u=$https://old.com/x',
        '第1集$https://other.com/a$b?u=$https://old.com/x' => '第1集$https://other.com/a$b?u=$https://old.com/x',
        '第1集$https://other.com\.old.com/a' => '第1集$https://other.com\.old.com/a',
        '第1集$https://old.com/play?u=$https://old.com/x' => '第1集$https://new.com/play?u=$https://old.com/x',
        '真的吗?$https://old.com/1.m3u8$m3u8' => '真的吗?$https://new.com/1.m3u8$m3u8',
        '价值$100$ https://old.com/1.m3u8' => '价值$100$ https://new.com/1.m3u8',
        'https://old.com/1.m3u8#//v2.old.com/2.m3u8$$$备用$https://old.com/3.m3u8' => 'https://new.com/1.m3u8#//v2.new.com/2.m3u8$$$备用$https://new.com/3.m3u8',
        'https://old.com/share/1$https://old.com/1.m3u8' => 'https://new.com/share/1$https://new.com/1.m3u8',
    ) as $in => $expected) {
        $out = $svc::replaceFieldValue($in, 'play', 'old.com', 'new.com');
        propAssert($out === $expected, "$in became $out");
    }

    $bkDb = array($_SERVER['db'] ?? null, App::get('db'));
    $use = static function ($db): void { $_SERVER['db'] = $db; App::set('db', $db); };
    $rule = array('type' => 'play', 'old_domain' => 'old.com', 'new_domain' => 'new.com');
    $dir = sys_get_temp_dir() . '/p84_' . getmypid() . '_' . bin2hex(random_bytes(3));
    try {
        // 3. 没有 PDO 的驱动：commit() 返回 false 就是没写成
        foreach (array(array(false, -1, 0), array(true, 0, 1)) as list($committed, $code, $updated)) {
            $use(new class($committed) extends PdoDriver {
                private bool $committed;
                public function __construct(bool $committed) { $this->committed = $committed; parent::__construct(array('type' => 'sqlite', 'master' => array('tablepre' => 'nn_'))); }
                public function connect(): ?\PDO { return null; }
                public function beginTransaction(): bool { return true; }
                public function commit(): bool { return $this->committed; }
                public function rollBack(): bool { return true; }
                public function prepare_execute(string $sql, array $params = array()) {
                    return new class {
                        public function fetchAll($mode = null): array { return array(array('vid' => 1, 'play_url' => '第1集$https://old.com/1.m3u8')); }
                        public function rowCount(): int { return 1; }
                    };
                }
            });
            $res = $svc::run($rule);
            propAssert($res['code'] === $code && $res['updated'] === $updated && empty($res['failed']) === $committed, 'commit()=' . json_encode($committed) . ' reported ' . json_encode($res, JSON_UNESCAPED_UNICODE));
        }

        if (in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            mkdir($dir, 0755, true);
            $create = static function (string $name, array $urls) use ($dir): \PDO {
                $pdo = new \PDO("sqlite:$dir/$name", null, null, array(\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION));
                $pdo->exec('CREATE TABLE nn_vod (vid INTEGER PRIMARY KEY, play_url TEXT, pic TEXT)');
                $ins = $pdo->prepare('INSERT INTO nn_vod VALUES (?, ?, \'\')');
                foreach ($urls as $vid => $url) $ins->execute(array($vid, $url));
                return $pdo;
            };
            $driver = static fn(string $name, array $extra = array()) => new PdoDriver(array('type' => 'sqlite', 'master' => array('tablepre' => 'nn_', 'name' => "$dir/$name")) + $extra);
            $row = static fn(\PDO $pdo, int $vid) => $pdo->query("SELECT play_url FROM nn_vod WHERE vid = $vid")->fetchColumn();

            // 4. 开了读写分离且从库落后：照从库的旧内容改写会冲掉主库的新内容；写完后本请求的读也要回主库
            $master = $create('master.db', array(1 => '第1集$https://old.com/fresh.m3u8'));
            $create('slave.db', array(1 => '第1集$https://old.com/stale.m3u8'));
            $db = $driver('master.db', array('rw_split' => 1, 'rw_sticky_seconds' => 5, 'slaves' => array(array('name' => "$dir/slave.db"))));
            $use($db);
            $res = $svc::run($rule);
            propAssert($res['code'] === 0 && $res['updated'] === 1 && $row($master, 1) === '第1集$https://new.com/fresh.m3u8', 'stale replica content was written back: ' . $row($master, 1));
            propAssert($db->sql_find_one('SELECT play_url FROM nn_vod WHERE vid = 1')['play_url'] === '第1集$https://new.com/fresh.m3u8', 'reads after the replacement still hit the replica');

            // 5. 读出之后、写回之前别人改过的行保持别人的内容（触发器冒充并发编辑）
            $pdo = $create('race.db', array(1 => '第1集$https://old.com/1.m3u8', 2 => '第1集$https://old.com/2.m3u8'));
            $pdo->exec("CREATE TRIGGER edit AFTER UPDATE ON nn_vod WHEN NEW.vid = 1 BEGIN UPDATE nn_vod SET play_url = '第1集\$https://editor.example/2.m3u8' WHERE vid = 2; END");
            $use($driver('race.db'));
            $res = $svc::run($rule);
            propAssert($row($pdo, 2) === '第1集$https://editor.example/2.m3u8', 'a concurrent edit was overwritten: ' . $row($pdo, 2));
            propAssert($res['code'] === 0 && $res['updated'] === 1, 'skipped rows were counted: ' . json_encode($res, JSON_UNESCAPED_UNICODE));

            // 6. 第二批提交失败（延迟外键在 COMMIT 时才报错）：只算已提交的第一批 500 行
            $urls = array();
            for ($i = 1; $i <= 501; $i++) $urls[$i] = "第1集\$https://old.com/$i.m3u8";
            $pdo = $create('commit.db', $urls);
            $pdo->exec('CREATE TABLE parent (id INTEGER PRIMARY KEY)');
            $pdo->exec('CREATE TABLE child (pid INTEGER REFERENCES parent(id) DEFERRABLE INITIALLY DEFERRED)');
            $pdo->exec('CREATE TRIGGER orphan AFTER UPDATE ON nn_vod WHEN NEW.vid = 501 BEGIN INSERT INTO child VALUES (99); END');
            $db = $driver('commit.db');
            $db->connect()->exec('PRAGMA foreign_keys = ON');
            $use($db);
            $res = $svc::run($rule);
            propAssert($res['code'] === -1 && !empty($res['failed']) && $res['updated'] === 500, 'failed commit reported ' . json_encode($res, JSON_UNESCAPED_UNICODE));
            propAssert($row($pdo, 500) === '第1集$https://new.com/500.m3u8' && $row($pdo, 501) === '第1集$https://old.com/501.m3u8', 'committed and rolled back rows are mixed up');
            propAssert(!$db->connect()->inTransaction(), 'a failed commit left the transaction open');

            // 7. 查询本身失败仍按约定返回，不向外抛
            $use($driver('empty.db'));
            $res = $svc::run($rule);
            propAssert($res['code'] === -1 && !empty($res['failed']) && $res['updated'] === 0, 'missing table reported ' . json_encode($res, JSON_UNESCAPED_UNICODE));

            // 8. 后台「拉取并应用」：a→b→c 和 a→b→a→b 都按发生时间重放，与清单排列顺序无关
            require_once APP_PATH . 'core/admin/admin.func.php';
            $pdo = $create('pull.db', array(1 => '第1集$https://a.example/1.m3u8', 2 => '第1集$https://x.example/2.m3u8'));
            $use($driver('pull.db'));
            $bkEnv = array($_SERVER, $GLOBALS['conf'] ?? array(), $_REQUEST, $_SESSION ?? null, cache_get('niuniuzs_code'));
            try {
                $c = array_merge($bkEnv[1], array('cloud_api' => ''));
                $GLOBALS['conf'] = $_SERVER['conf'] = $c;
                App::set('conf', $c);
                cache_set('niuniuzs_code', json_encode(array('replist' => array(
                    array('type' => 'play', 'old' => 'b.example', 'new' => 'c.example', 'addtime' => '2026-02-01 00:00:00'),
                    array('type' => 'play', 'old' => 'a.example', 'new' => 'b.example', 'addtime' => '2026-01-01 00:00:00'),
                    array('type' => 'play', 'old' => 'x.example', 'new' => 'y.example', 'addtime' => '2026-01-01 00:00:00'),
                    array('type' => 'play', 'old' => 'y.example', 'new' => 'x.example', 'addtime' => '2026-01-02 00:00:00'),
                    array('type' => 'play', 'old' => 'x.example', 'new' => 'y.example', 'addtime' => '2026-01-03 00:00:00'),
                ))), 60);
                $_SESSION = array();
                $_REQUEST = array('safe_token' => bull_token_set(7, 'admin_set_rep'));
                $res = \App\Service\Admin\SetManageService::replacePull(7);
                propAssert($res['code'] === 0, 'replacePull failed: ' . json_encode($res, JSON_UNESCAPED_UNICODE));
                propAssert($row($pdo, 1) === '第1集$https://c.example/1.m3u8', 'rename chain ended at ' . $row($pdo, 1));
                propAssert($row($pdo, 2) === '第1集$https://y.example/2.m3u8', 'switching back and forth ended at ' . $row($pdo, 2));
            } finally {
                list($_SERVER, $GLOBALS['conf'], $_REQUEST, $_SESSION) = $bkEnv;
                App::set('conf', $bkEnv[1]);
                $bkEnv[4] === null ? cache_delete('niuniuzs_code') : cache_set('niuniuzs_code', $bkEnv[4], 60);
            }
        }
        // 9. 两个来源合并：同一条只留一次，时间戳与日期文本统一排序，没有时间的当作最早
        $merge = new \ReflectionMethod(\App\Service\Admin\SetManageService::class, 'orderedReplaceRules');
        if (PHP_VERSION_ID < 80100) $merge->setAccessible(true);
        $rules = $merge->invoke(null, array(
            array('type' => 'play', 'old_domain' => 'b.example', 'new_domain' => 'c.example', 'created_at' => strtotime('2026-03-01 00:00:00')),
        ), array(
            array('type' => 'play', 'old' => 'B.example', 'new' => 'c.example', 'addtime' => '2026-03-01 00:00:00'),
            array('type' => 'img', 'old' => 'p.example', 'new' => 'q.example', 'addtime' => '2026-02-01 00:00:00'),
            array('type' => 'play', 'old' => 'a.example', 'new' => 'b.example', 'addtime' => '2026-01-01 00:00:00'),
            array('type' => 'play', 'old' => 'm.example', 'new' => 'n.example'),
            array('type' => 'play', 'old' => '', 'new' => 'n.example'), 'not a row',
        ));
        propAssert($rules === array(
            array('type' => 'play', 'old_domain' => 'm.example', 'new_domain' => 'n.example'),
            array('type' => 'play', 'old_domain' => 'a.example', 'new_domain' => 'b.example'),
            array('type' => 'pic', 'old_domain' => 'p.example', 'new_domain' => 'q.example'),
            array('type' => 'play', 'old_domain' => 'b.example', 'new_domain' => 'c.example'),
        ), 'merged rules: ' . json_encode($rules));
    } finally {
        $_SERVER['db'] = $bkDb[0];
        App::set('db', $bkDb[1]);
        is_dir($dir) and rmdir_recusive($dir);
    }
});

// =========================================================================
// P85: 查询层不把值当 SQL、只收列名与聚合列、断线不重放写语句；采集入库挡住实体编码的脚本协议；附件搜索按字面匹配
// =========================================================================
/** 语句已经执行、结果在回来的路上断线的连接：重放写语句就会执行两次 */
class PropLossyPdo extends \PDO
{
    public bool $dropReply = false;

    public function __construct()
    {
        parent::__construct('sqlite::memory:', null, null, array(\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC));
        $this->setAttribute(\PDO::ATTR_STATEMENT_CLASS, array(PropLossyStatement::class, array($this)));
    }

    public function reply(): void
    {
        if (!$this->dropReply) return;
        $this->dropReply = false;
        throw new \PDOException('SQLSTATE[HY000]: General error: 2013 Lost connection to MySQL server during query');
    }

    public function exec(string $statement): int|false
    {
        $n = parent::exec($statement);
        $this->reply();
        return $n;
    }
}

class PropLossyStatement extends \PDOStatement
{
    private PropLossyPdo $link;

    protected function __construct(PropLossyPdo $link)
    {
        $this->link = $link;
    }

    public function execute(?array $params = null): bool
    {
        $ok = parent::execute($params);
        $this->link->reply();
        return $ok;
    }
}

runProperty('P85', 'Query layer binds values, allowlists columns and never replays writes; imports drop encoded script URLs', 1, static function (PropRng $r, int $t) {
    require_once APP_PATH . 'core/db/db.php';
    $refuses = static function (callable $f): bool {
        try {
            $f();
        } catch (\InvalidArgumentException $e) {
            return true;
        }
        return false;
    };
    $mysql = new PdoDriver(array('type' => 'mysql', 'master' => array('tablepre' => 'nncms_')));
    $qb = static fn() => new QueryBuilder($mysql, 'nncms_user');

    // 1. where(列, 值) 的值恒绑定；判空走 null / whereNull / whereNotNull / 三参写法
    foreach (array('IS NOT NULL', 'is null', ' IS NULL ') as $v) {
        $q = $qb()->where('token', $v);
        propAssert($q->toSql() === 'SELECT * FROM `nncms_user` WHERE `token` = ?' && $q->getParams() === array($v), 'value became SQL: ' . $q->toSql());
    }
    foreach (array(
        'IS NULL' => array($qb()->where('token', null), $qb()->whereNull('token'), $qb()->where('token', 'IS NULL', null)),
        'IS NOT NULL' => array($qb()->whereNotNull('token'), $qb()->where('token', 'IS NOT NULL', null), $qb()->where('token', '!=', null)),
    ) as $sql => $queries) {
        foreach ($queries as $q) propAssert($q->toSql() === 'SELECT * FROM `nncms_user` WHERE `token` ' . $sql && $q->getParams() === array(), 'null check: ' . $q->toSql());
    }
    foreach (array('whereNull', 'whereNotNull') as $m) propAssert($refuses(static fn() => $qb()->$m("token\n")), "$m accepted a bad column");

    // 2. 列清单：QueryBuilder::select 与 PdoDriver::isSafeColumnExpr 同一口径
    $safe = new \ReflectionMethod(PdoDriver::class, 'isSafeColumnExpr');
    if (PHP_VERSION_ID < 80100) $safe->setAccessible(true);
    foreach (array('VERSION()', 'LOAD_FILE(1)', 'COUNT(VERSION())', 'vid,LOAD_FILE(1)', 'COUNT(*),VERSION()', "vid\n", "COUNT(*) AS n\n", 'COUNT(*) AS n,1', 'a.b.c', '1', 'vid id', 'DISTINCT vid', '') as $c) {
        propAssert($refuses(static fn() => $qb()->select(array('vid', $c))), 'select() accepted ' . json_encode($c));
        propAssert($safe->invoke($mysql, $c) === false, 'isSafeColumnExpr accepted ' . json_encode($c));
    }
    foreach (array('*', 'v.*', 'vid', 'v.vid', 'vid AS id', 'COUNT(*) AS n', 'COUNT(*) as count', 'COUNT(1)', 'COUNT(DISTINCT vid) AS n', 'SUM(views)', 'max( v.vid )', 'GROUP_CONCAT(vid) as vids') as $c) {
        propAssert(!$refuses(static fn() => $qb()->select(array($c))), "select() refused $c");
        propAssert($safe->invoke($mysql, $c) === true, "isSafeColumnExpr refused $c");
    }
    foreach (array('a..b', 'a.', 'a.b.c', "cid\n") as $c) propAssert($refuses(static fn() => $qb()->groupBy($c)), 'groupBy accepted ' . json_encode($c));
    propAssert($qb()->select(array('gid'))->groupBy('u.gid', 'cid')->toSql() === 'SELECT `gid` FROM `nncms_user` GROUP BY `u`.`gid`,`cid`', 'groupBy changed valid columns');

    // 3. 采集播放地址：实体编码的脚本协议整集剔除，正常内容逐字节不变
    $payload = new \ReflectionMethod(\App\Service\Collection\ApiExecutionService::class, 'videoRowPayload');
    if (PHP_VERSION_ID < 80100) $payload->setAccessible(true);
    $store = static function (string $from, string $url) use ($payload): array {
        $item = array('vod_id' => '7', 'vod_name' => '测试影片', 'type_name' => '电影', 'vod_area' => '', 'vod_lang' => '', 'vod_year' => '2024', 'vod_pic' => '', 'vod_play_from' => $from, 'vod_play_url' => $url);
        $players = array('mockm3u8' => array('status' => '1'), 'mock2' => array('status' => '1'));
        return array($payload->invoke(null, $item, 3, $players, array('filter' => 0))['arr'], \App\Service\Collection\ApiImportService::fastDbBuildVodRow($item, 3));
    };
    foreach (array('&#106;avascript:alert(1)', '&#x6a;avascript:alert(1)', '&#106;avascript&#58;alert(1)', 'javascript&colon;alert(1)', 'java&Tab;script:alert(1)', 'javascript:alert(1)') as $bad) {
        foreach ($store('mockm3u8', '第1集$' . $bad . '#第2集$https://v.example.com/2.m3u8') as $row) {
            propAssert($row['play_url'] === '第2集$https://v.example.com/2.m3u8', "$bad stored as " . $row['play_url']);
        }
    }
    foreach (array(
        '第1集$https://v.example.com/1.m3u8?a=1&b=2&amp;c=x:y#第2集$abc123#//v.example.com/3.m3u8',
        '第1集$https://v.example.com/1.m3u8?a=1&#第2集$https://v.example.com/2.m3u8',
        '第1集$https://v.example.com/1.m3u8?a=1&#2$https://v.example.com/2.m3u8',
    ) as $good) {
        foreach ($store('mockm3u8', $good) as $row) propAssert($row['play_url'] === $good, "$good stored as " . $row['play_url']);
    }
    // 剥掉引号会拼出新的 $$$，拼出来的线路同样要过协议闸；线路被清空时保留位置，与 play_from 一一对应
    foreach ($store('mockm3u8$$$mock2', '第1集$/$"$$1$javascript:alert(1)') as $row) propAssert(!str_contains($row['play_url'], 'javascript'), 'a line assembled by stripping kept its script URL: ' . $row['play_url']);
    $row = $store('mock"m3u8$$$<mock2>', '第1集$javascript:alert(1)$$$第1集$https://v.example.com/b.m3u8')[1];
    propAssert($row['play_from'] === 'mockm3u8$$$mock2' && $row['play_url'] === '$$$第1集$https://v.example.com/b.m3u8', 'fast import lines: ' . $row['play_from'] . ' / ' . $row['play_url']);
    // 播放页见 `#` 就切集、见 `$$$` 就切线路，按它的切法取到的地址不能有脚本：前四条分别是藏在「像实体」的 `&#2` 前面、
    // 以及剔除 / 去尾 # / 合并同名线路后某线路以 `$` 结尾，让后一条线路的集名变成地址；其余随机拼接
    $cases = array(
        array('mockm3u8', '第1集$javascript:alert(1)//&#2$https://v.example.com/2.m3u8'),
        array('mockm3u8$$$mock2', '第1集$#javascript:alert(1)$$$javascript:alert(1)//$abc'),
        array('mockm3u8$$$mock2', '第1集$#$$$javascript:alert(1)//$abc'),
        array('mockm3u8$$$mockm3u8$$$mock2', 'y$$$x$#y$$$javascript:alert(1)//$abc'),
    );
    for ($i = 0; $i < 300; $i++) {
        $cases[] = array($r->pick(array('mockm3u8', 'mockm3u8$$$mock2', 'mockm3u8$$$mockm3u8$$$mock2')), $r->utf8Chunks(3, 14, array('$', '$', '$$$', '#', '&#', '2', 'x', '"', 'https://v.example.com/1.m3u8', 'javascript:alert(1)//', 'javascript&colon;alert(1)//')));
    }
    foreach ($cases as [$from, $url]) {
        foreach ($store($from, $url) as $row) {
            foreach (\App\Service\Content\VideoService::playData($row['play_from'], $row['play_url'], '', 1) as $line) {
                foreach ($line['info'] as $ep) propAssert(!preg_match('/^\s*javascript:/i', html_entity_decode($ep['play_url'], ENT_QUOTES | ENT_HTML5, 'UTF-8')), json_encode($url, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ' plays ' . $ep['play_url']);
            }
        }
    }
    // 没写地址的集照旧列出来，后面各集的序号不变
    foreach ($store('mockm3u8$$$mock2', '第1集$#$$$第1集$https://v.example.com/1.m3u8#第2集$') as $row) {
        $lines = array_map(static fn($line) => array_column($line['info'], 'play_url', 'name'), \App\Service\Content\VideoService::playData($row['play_from'], $row['play_url'], '', 1));
        propAssert($lines === array(array('第1集' => ''), array('第1集' => 'https://v.example.com/1.m3u8', '第2集' => '')), 'episodes without an address: ' . json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) return;
    $link = new PropLossyPdo();
    $db = new class($link) extends PdoDriver {
        public int $connects = 0;
        private \PDO $server;
        public function __construct(\PDO $server) { $this->server = $server; parent::__construct(array('type' => 'sqlite', 'master' => array('tablepre' => 'nn_'))); }
        public function connect(): ?\PDO { $this->connects++; return $this->wlink = $this->server; }
    };
    // 4. 写语句断线后不重放，但下一条语句要能重新连上；只读语句照旧重试一次
    $link->exec('CREATE TABLE nn_counter (n INTEGER)');
    $link->exec('INSERT INTO nn_counter VALUES (0)');
    $n = static fn(): int => (int)$link->query('SELECT n FROM nn_counter')->fetchColumn();
    foreach (array(static fn() => $db->exec('UPDATE nn_counter SET n = n + 1'), static fn() => $db->prepare_execute('UPDATE nn_counter SET n = n + ?', array(1))) as $i => $write) {
        $link->exec('UPDATE nn_counter SET n = 0');
        $link->dropReply = true;
        propAssert($write() === false, "write #$i hid the lost connection");
        propAssert($n() === 1, "write #$i ran " . $n() . ' times');
        $before = $db->connects;
        propAssert($write() !== false && $n() === 2 && $db->connects === $before + 1, "write #$i did not reconnect for the next statement");
    }
    $link->dropReply = true;
    $st = $db->prepare_execute('SELECT n FROM nn_counter');
    propAssert($st && (int)$st->fetchColumn() === 2, 'a read is no longer retried after a disconnect');
    $link->dropReply = true;
    propAssert($db->exec('SELECT n FROM nn_counter') !== false, 'exec() no longer retries a read');

    // 5. 表名先校验再加引号；count() 收完整表名，find()/find_one() 自动补前缀
    propAssert($db->find('counter', array(), array(), 1, 10, '', array('n')) === array(array('n' => 2)) && str_contains(end($db->sqls), 'FROM "nn_counter"'), 'find(): ' . end($db->sqls));
    propAssert($db->find_one('counter', array('n' => 2), array(), array('n')) === array('n' => 2) && str_contains(end($db->sqls), 'FROM "nn_counter"'), 'find_one(): ' . end($db->sqls));
    propAssert($db->count('nn_counter') === 1 && str_contains(end($db->sqls), 'FROM "nn_counter"'), 'count(): ' . end($db->sqls));
    foreach (array('counter c', 'counter;', "counter\n", 'a.b', '1x', '') as $bad) {
        foreach (array('find', 'find_one', 'count') as $m) propAssert($refuses(static fn() => $db->$m($bad)), "$m() accepted table " . json_encode($bad));
    }

    // 6. 附件列表：% _ ! 按字面匹配（total 与列表同一条件），页码封顶
    $link->exec('CREATE TABLE nn_attachments (' . \App\Service\System\AttachmentService::COLS . ')');
    $link->exec('CREATE TABLE nn_attachment_jobs (' . \App\Service\System\AttachmentProgress::JOB_COLS . ')');
    foreach (array('/upload/100%_off.jpg', '/upload/100x-off.jpg', '/upload/wow!.jpg') as $i => $url) {
        $link->prepare("INSERT INTO nn_attachments (id, url, origin, path, backend, stored_id) VALUES (?, ?, '', '', 'local', 0)")->execute(array($i + 1, $url));
    }
    $ready = new \ReflectionProperty(\App\Service\System\AttachmentSchema::class, 'ready');
    if (PHP_VERSION_ID < 80100) $ready->setAccessible(true);
    $bk = array($_SERVER['db'] ?? null, App::get('db'), $ready->getValue());
    try {
        $_SERVER['db'] = $db;
        App::set('db', $db);
        $ready->setValue(null, true);
        foreach (array('' => 3, '100' => 2, '100%_' => 1, '%' => 1, 'wow!' => 1, '!' => 1, '_' => 1) as $q => $total) {
            // 第 2 页没有图片，只比较 total：图片引用统计用了 MySQL 专有语法
            $got = \App\Service\System\AttachmentJobService::overview(array('q' => (string)$q, 'page' => 2))['total'];
            propAssert($got === $total, "search '$q' matched $got attachments");
        }
        propAssert(\App\Service\System\AttachmentJobService::overview(array('page' => PHP_INT_MAX))['page'] === 10000, 'page number is not capped');
    } finally {
        $_SERVER['db'] = $bk[0];
        App::set('db', $bk[1]);
        $ready->setValue(null, $bk[2]);
    }
});

// =========================================================================
// P86: 默认主题的站名/搜索词/线路名/集名/标题转义输出且不二次编码（统计代码除外）；后台页面数据块里的 PHP 值按 JSON 编码，外链带 noopener
// =========================================================================
runProperty('P86', 'Default theme escapes names and keywords, admin page data survives hostile values', 1, static function (PropRng $r, int $t) {
    require_once APP_PATH . 'core/model/view.php';
    $root = APP_PATH . 'template/default/html/';
    $files = array_merge((array)glob($root . '*.html'), (array)glob($root . '*/*.html'));
    propAssert(count($files) > 30, 'default theme templates not found');
    foreach ($files as $f) {
        $raw = preg_match('/\{\$(?:nncms(?:\.site_name|\[\W?site_name\W?\])|keyword|[pvi](?:\.name|\[\W?name\W?\])|header(?:\.title|\[\W?title\W?\]))\}/', (string)file_get_contents($f), $m);
        propAssert($raw === 0, 'raw output ' . ($m[0] ?? '') . ' in ' . substr($f, strlen($root)));
    }

    $dir = sys_get_temp_dir() . '/p86_' . getmypid() . '_' . bin2hex(random_bytes(3));
    mkdir($dir, 0755, true);
    $bakLang = $_SERVER['lang'] ?? null;
    $run = static function (string $file, array $vars): string {
        extract($vars);
        ob_start();
        try {
            include $file;
        } finally {
            $out = (string)ob_get_clean();
        }
        return $out;
    };
    try {
        // {inc:}、{block:} 和权限判断要读数据库，去掉后其余内容走真实的编译和渲染
        $render = static function (string $rel, string $name) use ($root, $dir, $run): string {
            $src = (string)preg_replace(array('#\{inc:[^}]+\}#', '#\{block:.*?\{/block\}#s', '#\{if:\(group_access.*?\{/if\}#s'), '', (string)file_get_contents($root . $rel));
            file_put_contents($page = $dir . '/' . strtr($rel, '/', '_'), $src);
            $line = array('n' => 1, 'name' => $name, 'url' => '/plays-1-1-1.html', 'info' => array(array('n' => 1, 'name' => $name, 'url' => '/plays-1-1-1.html')));
            $tmp = _file($page);
            try {
                return $run($tmp, array(
                    'nncms' => array('site_name' => $name, 'site_url' => '/', 'path' => '/', 'tj' => '<script>tj()</script>'), 'header' => array('title' => $name), 'keyword' => $name,
                    'video' => array('vid' => 1, 'name' => 'x', 'content' => '', 'play_data' => array($line)), 'play_list' => $line['info'], 'play_from' => 1, 'ep' => 1, 'play_name' => 'x',
                    'user_access' => '1', 'player_local' => 0, 'player' => '', 'videolist' => array(), 'likelist' => array(), 'cate_nav' => array(), 'num' => 0, 'action' => '', 'gid' => 0,
                    'nav_home' => 0, 'nav_pku' => 0, 'nav_active' => 0, 'user' => array('username' => 'u', 'groupname' => 'g'), 'conf' => array('url_rewrite_on' => 0, 'user_create_on' => 0),
                ));
            } finally {
                @unlink($tmp);
                @unlink($tmp . '.meta');
            }
        };
        foreach (array('index.html' => 1, 'search.html' => 7, 'video.html' => 2, 'player.html' => 2, 'public/head.html' => 2, 'public/foot.html' => 2, 'user/head.html' => 2, 'user/header.html' => 2, 'user/footer.html' => 1, 'user/login.html' => 3, 'user/sidebar.html' => 1) as $rel => $min) {
            $out = $render($rel, 'N"><svg onload=x()>');
            propAssert(!str_contains($out, '<svg onload') && substr_count($out, 'N&quot;&gt;&lt;svg onload=x()&gt;') >= $min, $rel . ' prints a name unescaped or lost it');
            $out = $render($rel, 'A &amp; B &lt;i&gt;');
            propAssert(!str_contains($out, '&amp;amp;') && !str_contains($out, '&amp;lt;') && substr_count($out, 'A &amp; B &lt;i&gt;') >= $min, $rel . ' encodes an escaped name twice');
        }
        propAssert(str_contains($render('public/foot.html', 'x'), '<script>tj()</script>'), 'the analytics code configured by the super admin no longer runs');

        // 后台页面的 #nnPageBoot 数据块：令牌和语言包文案都换成能闭合字符串和标签的值
        $evil = "x'\"</script>";
        $_SERVER['lang'] = array_fill_keys(array('user_admin_cant_be_deleted', 'user_delete_confirm', 'please_check_delete_vod', 'vod_delete_confirm'), $evil);
        foreach (array('set_player' => 1, 'tmpl_cloud' => 2, 'tmpl_list' => 1, 'user_list' => 3, 'vod_list' => 3, 'user_group_list' => 0) as $page => $values) {
            $src = (string)file_get_contents(APP_PATH . 'core/admin/html/' . $page . '.html');
            propAssert(preg_match_all('#<script id="nnPageBoot" type="application/json">.*?</script>#s', $src, $m) === 1, $page . '.html has no single #nnPageBoot block');
            file_put_contents($tmp = $dir . '/' . $page . '.php', $m[0][0]);
            $out = $run($tmp, array('safe_token' => $evil, 'safe_token_save' => $evil, 'safe_token_down' => $evil, 'maxgid' => '7-alert(1)'));
            propAssert(substr_count($out, '</script>') === 1 && !str_contains($out, "x'"), $page . '.html: a PHP value breaks out of the data block');
            propAssert(substr_count($out, '"x\u0027\u0022\u003C\/script\u003E"') === $values, $page . '.html: a value is missing or not a JSON string');
            $boot = json_decode((string)preg_replace('#^<script[^>]*>|</script>$#', '', $out), true);
            propAssert(is_array($boot) && count(array_keys($boot, $evil, true)) === $values, $page . '.html: the data block does not decode to the original values');
        }
        propAssert(($boot['maxgid'] ?? null) === 7, 'user_group_list.html prints maxgid as it came');
    } finally {
        if ($bakLang === null) unset($_SERVER['lang']);
        else $_SERVER['lang'] = $bakLang;
        rmdir_recusive($dir);
    }

    foreach (array('api_fastapi.html' => 'xn_url_h(', 'vod_poster.html' => 'admin_link_url(') as $page => $href) {
        preg_match_all('#<a\b(?:<\?php.*?\?>|[^>])*>#s', (string)file_get_contents(APP_PATH . 'core/admin/html/' . $page), $m);
        $ext = array_filter($m[0], static fn(string $a): bool => str_contains($a, $href) && str_contains($a, 'target="_blank"'));
        propAssert(count($ext) > 0, $page . ' has no external link any more, update this test');
        foreach ($ext as $a) propAssert(str_contains($a, 'rel="noopener noreferrer"'), $page . ' opens an external page with access to the admin window');
    }
});

// =========================================================================
// P87: 十套商店主题：脚本跳转只放行本站地址，已看集名查表不碰原型链，历史封面校验协议，简介/正文里伪造的选集网格不挂筛选框
// =========================================================================
runProperty('P87', 'Theme scripts navigate same-origin only and ignore episode grids forged in rich text', 1, static function (PropRng $r, int $t) {
    // 截取 $head 之后第一个花括号块（这几个函数的字符串里没有花括号）
    $block = static function (string $js, string $head): string {
        $at = strpos($js, $head);
        if ($at === false) return '';
        for ($i = (int)strpos($js, '{', $at), $depth = 0, $n = strlen($js); $i < $n; $i++) {
            if ($js[$i] === '{') $depth++;
            elseif ($js[$i] === '}' && --$depth === 0) return substr($js, $at, $i - $at + 1);
        }
        return '';
    };
    for ($i = 1; $i <= 10; $i++) {
        $dir = APP_PATH . 'template/niuniucms_template' . $i;
        if (!is_dir($dir)) continue; // 商店主题不随公开仓库分发
        $js = (string)file_get_contents($dir . '/js/theme.js');

        $guard = $block($js, 'function safeSameOriginHref(raw)');
        propAssert(substr_count($js, 'function safeSameOriginHref(') === 1 && str_contains($guard, 'u.origin !== window.location.origin') && str_contains($guard, "u.protocol !== 'https:'"), "template{$i} has no same-origin guard");
        $rest = str_replace(array($guard, $block($js, 'window.handleSearch = ')), '', $js);
        foreach (array('function initDetailEpisodeFilter()', 'function initEpisodeQuickFilter()', 'function triggerEpisodeNav(') as $head) {
            $body = $block($js, $head);
            $ok = preg_match('/var (\w+) = [^;]*\bsafeSameOriginHref\(\w+\.getAttribute\(\'href\'\)\)[^;]*;/', $body, $m) === 1
                && preg_match_all('/location\.href = ([^;]+);/', $body, $nav) === 1 && $nav[1][0] === $m[1];
            propAssert($ok, "template{$i} {$head} navigates to an unchecked link");
            $rest = str_replace($body, '', $rest);
        }
        $back = $block($js, ".backPage')");
        if ($back !== '') {
            propAssert(preg_match_all('/location\.href = ([^;]+);/', $back, $nav) === 1 && str_ends_with($nav[1][0], "|| './'") && !str_contains((string)preg_replace('/safeSameOriginHref\([^;|]*\)/', '', $nav[1][0]), 'getAttribute'), "template{$i} back button navigates to an unchecked link");
            $rest = str_replace($back, '', $rest);
        }
        propAssert(!preg_match('/\blocation(?:\.href)?\s*=[^=]|\blocation\.(?:assign|replace)\(|window\.open\(/', $rest, $m), "template{$i} has another navigation that skips the guard");
        propAssert(!preg_match('/document\.querySelector\(\'\.t\d+-ep-/', $js), "template{$i} takes the first episode link of the whole page, a synopsis can provide it");

        $badges = $block($js, 'function applyWatchedBadges()');
        propAssert(str_contains($badges, 'var set = Object.create(null);') && str_contains($badges, "if (typeof e === 'string') set[e] = true;"), "template{$i} marks episodes named like Object.prototype members as watched");

        propAssert(preg_match('/if \(typeof item\.pic === \'string\' && (\/.+\/)\.test\(item\.pic\) && !(\/.+\/)\.test\(item\.pic\)\) \{\s*var img\b/', $js, $m) === 1, "template{$i} loads whatever the watch history stores as an image");
        foreach (array(array('https://a.test/1.jpg', true), array('http://a.test/1.jpg', true), array('/upload/1.jpg', true), array('//a.test/1.jpg', false), array('/\\a.test/1.jpg', false), array('javascript:alert(1)', false), array('data:image/svg+xml,x', false), array("https://a.test/\n1.jpg", false), array('', false)) as list($pic, $ok)) {
            propAssert((preg_match($m[1], $pic) === 1 && preg_match($m[2], $pic) === 0) === $ok, "template{$i} history cover rule is wrong for " . json_encode($pic));
        }

        // 容器类名取自主题自己的模板：改了模板没改脚本，或把真正的选集也排除掉，都会在这里失败
        propAssert(preg_match('/var RICH_TEXT = \'([^\']+)\';/', $js, $m) === 1 && str_contains($block($js, 'function initDetailEpisodeFilter()'), 'grid.closest(RICH_TEXT)'), "template{$i} mounts the episode filter inside rich text");
        $skip = array_map('trim', explode(',', $m[1]));
        foreach (array('video', 'art', 'page') as $page) {
            $html = (string)preg_replace('/\{\$(?:video|art|cate)\.content\}/', '<i id="rich"></i>', (string)file_get_contents("{$dir}/html/{$page}.html"));
            $doc = new DOMDocument();
            @$doc->loadHTML((string)preg_replace('/\{[^{}\r\n]*\}/', '', $html));
            $xp = new DOMXPath($doc);
            $excluded = static function (DOMNode $el) use ($xp, $skip): bool {
                foreach ($xp->query('ancestor-or-self::*/@class', $el) as $cls) {
                    foreach (preg_split('/\s+/', trim($cls->nodeValue)) as $c) if (in_array('.' . $c, $skip, true)) return true;
                }
                return false;
            };
            $rich = $xp->query('//*[@id="rich"]');
            propAssert($rich->length > 0, "template{$i} {$page}.html: rich text output not found, update this test");
            foreach ($rich as $el) propAssert($excluded($el), "template{$i} {$page}.html: an episode grid forged in the rich text gets the filter");
            $grids = $xp->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' t{$i}-ep-grid ')]");
            propAssert($page !== 'video' || $grids->length > 0, "template{$i} video.html: episode grid not found, update this test");
            foreach ($grids as $el) propAssert(!$excluded($el), "template{$i} {$page}.html: the real episode grid lost its filter");
        }

        // 改密成功后会话已更换，要重新载入页面，换上新会话的表单和令牌
        propAssert(preg_match('/if \(code == 0\) \{(.*?)\} else if/s', (string)file_get_contents($dir . '/js/user-passwd.js'), $m) === 1
            && str_contains($m[1], 'setTimeout(function () { window.location.reload(); }, 1500);') && !str_contains($m[1], "button('reset')"), "template{$i} keeps stale tokens on the page after a password change");

        $stage = sys_get_temp_dir() . '/p87_' . getmypid() . '_' . $i . '_' . bin2hex(random_bytes(3));
        mkdir($stage . '/' . basename($dir), 0755, true);
        try {
            copy_recusive($dir, $stage . '/' . basename($dir));
            $why = \App\Service\System\TemplateService::extractedThemeError($stage, basename($dir));
            propAssert($why === '', "template{$i} would be refused as a theme package: {$why}");
        } finally {
            rmdir_recusive($stage);
        }
    }
});

// =========================================================================
// P88: 第 2 轮网络与反代加固：IPv6 非锚定 ::ffff: SSRF 拦截、回环私网/畸形 X-Real-IP 不得覆盖公网 XFF、CF-Visitor 不得覆盖显式 http、IPv6 ES 提示
// =========================================================================
runProperty('P88', 'IPv6 ::ffff: suffix never bypasses SSRF, spoofed private X-Real-IP loses to XFF, and CF-Visitor obeys X-Forwarded-Proto', 1, static function (PropRng $r, int $t) {
    // 1. IPv6 尾段带 ::ffff:<公网IPv4> 仍属于对应私有/保留 IPv6 网段，必须全部拦截
    foreach (array(
        'fd00::ffff:1.1.1.1',
        'fc00::ffff:8.8.8.8',
        'fe80::ffff:1.1.1.1',
        'fec0::ffff:1.1.1.1',
        'ff02::ffff:1.1.1.1',
        '100::ffff:1.1.1.1',
        '64:ff9b:1::ffff:1.1.1.1',
        '2002:7f00:1::ffff:1.1.1.1',
        '2002:a9fe:a9fe::ffff:1.1.1.1',
        '2001::ffff:1.1.1.1',
        '2001:db8::ffff:1.1.1.1',
        '::ffff:127.0.0.1',
        '::ffff:169.254.169.254',
    ) as $badV6) {
        propAssert(outbound_ipv6_safe($badV6) === false, "IPv6 SSRF bypass accepted: {$badV6}");
        propAssert(outbound_url_safe("http://[{$badV6}]/", false) === false || outbound_url_safe("http://[{$badV6}]/", true) === false, "URL with bad IPv6 accepted: {$badV6}");
    }
    foreach (array('::ffff:93.184.216.34', '2606:4700:4700::1111') as $goodV6) {
        propAssert(outbound_ipv6_safe($goodV6) === true, "valid public IPv6 refused: {$goodV6}");
    }

    // 2. 回环反代：客户端伪造私网或畸形 X-Real-IP 时不得覆盖公网 X-Forwarded-For；http_is_https 不被 CF-Visitor 覆盖显式 http
    $bkServer = $_SERVER;
    $bkConf = $GLOBALS['conf'] ?? array();
    try {
        $c = array_merge($bkConf, array('cdn_on' => 1, 'cdn_trusted_ips' => '', 'cdn_ip_header' => ''));
        $GLOBALS['conf'] = $_SERVER['conf'] = $c;
        App::set('conf', $c);
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        unset($_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_CF_VISITOR']);
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.42';
        foreach (array('10.0.0.1', '192.168.1.9', '172.16.0.5', '127.0.0.1', 'fe80::1', 'not-an-ip') as $spoofReal) {
            $_SERVER['HTTP_X_REAL_IP'] = $spoofReal;
            propAssert(ip() === '203.0.113.42', "loopback spoofed X-Real-IP '{$spoofReal}' overrode XFF, got " . ip());
        }
        // X-Forwarded-Proto=http 明确为明文时，不得被伪造 CF-Visitor 升级为 https
        $_SERVER['HTTPS'] = 'off';
        $_SERVER['SERVER_PORT'] = 80;
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';
        $_SERVER['HTTP_CF_VISITOR'] = '{"scheme":"https"}';
        propAssert(http_is_https($c, false) === false, 'CF-Visitor overrode explicit X-Forwarded-Proto: http');
        // 显式配置了不含回环的 cdn_trusted_ips 时，回环不再自动受信
        $cStrict = array_merge($c, array('cdn_trusted_ips' => '198.51.100.10'));
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        propAssert(http_is_https($cStrict, false) === false, 'loopback stayed trusted despite explicit cdn_trusted_ips excluding loopback');

        // 3. IPv6 ES 地址提示：能正确识别为内网地址而不是报错“无法解析”
        $hint = \App\Service\System\ElasticService::blockedHint(array('es' => array('host' => 'http://[::1]:9200')));
        propAssert(str_contains($hint, "'es_private_origin' => 'http://[::1]:9200'"), 'IPv6 ElasticService::blockedHint broke: ' . $hint);
    } finally {
        $_SERVER = $bkServer;
        $GLOBALS['conf'] = $bkConf;
        App::set('conf', $bkConf);
    }
});

// =========================================================================
// P89: 第 2 轮 RBAC 与云端校验加固：fastCat 播放器隔离、remoteSyncBase 超管限流、reportHost 校验、Art/Bind 明文闸、replacePull 验签失败硬中止
// =========================================================================
runProperty('P89', 'fastCat/rsync/reportHost/art-bind/replacePull enforce RBAC, plaintext inputs, and fail-closed signatures', 1, static function (PropRng $r, int $t) {
    // 1. ApiArtService::set() 拒绝旧密文与尾随换行编码
    $cipher = base64_encode((string)openssl_encrypt('http://10.0.0.5/api', 'AES-256-CBC', hash('sha256', defined('SECRET') ? SECRET : 'k', true), OPENSSL_RAW_DATA, str_repeat("\0", 16)));
    propAssert(\App\Service\Collection\ApiArtService::set('art1', $cipher, 'n')['success'] === false, 'ApiArtService::set accepted encrypted URL');
    propAssert(\App\Service\Collection\ApiArtService::set("art1\n", 'https://8.8.8.8/a', 'n')['success'] === false, 'ApiArtService::set accepted trailing newline in code');

    // 2. ApiBindService::autoBindAll / ApiArtService::autoBindAll 拒绝未登记采集源传入密文
    $bkConf = $GLOBALS['conf'] ?? array();
    try {
        $c = array_merge($bkConf, array('api' => array(), 'bind' => array()));
        $GLOBALS['conf'] = $_SERVER['conf'] = $c;
        App::set('conf', $c);
        propAssert(\App\Service\Collection\ApiBindService::autoBindAll('unlisted', $cipher)['success'] === false, 'ApiBindService::autoBindAll accepted unstored ciphertext');
        propAssert(\App\Service\Collection\ApiArtService::autoBindAll('unlisted', $cipher)['success'] === false, 'ApiArtService::autoBindAll accepted unstored ciphertext');

        // 3. ApiImportService::fastCat() 无 manageset 时禁止触碰 default
        $threw = false;
        try {
            \App\Service\Collection\ApiImportService::fastCat('default', false, false);
        } catch (\RuntimeException $e) {
            $threw = str_contains($e->getMessage(), '权限');
        }
        propAssert($threw, 'fastCat allowed default player without manageset');

        // 4. CloudOpsService::reportHost() 不采信未放行的伪造 HTTP_HOST
        $bkHost = $_SERVER['HTTP_HOST'] ?? null;
        $cHost = array_merge($bkConf, array('site_host' => 'safe.example.com'));
        $GLOBALS['conf'] = $_SERVER['conf'] = $cHost;
        App::set('conf', $cHost);
        $_SERVER['HTTP_HOST'] = 'evil.attacker.invalid';
        $m = new \ReflectionMethod(\App\Service\System\CloudOpsService::class, 'reportHost');
        if (PHP_VERSION_ID < 80100) $m->setAccessible(true);
        propAssert($m->invoke(null) === 'safe.example.com', 'reportHost accepted untrusted HTTP_HOST: ' . $m->invoke(null));
        if ($bkHost === null) unset($_SERVER['HTTP_HOST']); else $_SERVER['HTTP_HOST'] = $bkHost;
    } finally {
        $GLOBALS['conf'] = $_SERVER['conf'] = $bkConf;
        App::set('conf', $bkConf);
    }

    // 5. ApiCloudRsyncTrait 只读查询与非超管禁止自动补登记；SetManageService::replacePull 验签失败硬中止
    $rsyncSrc = (string)file_get_contents(APP_PATH . 'core/app/Service/Collection/Traits/ApiCloudRsyncTrait.php');
    propAssert(str_contains($rsyncSrc, "1 === intval(\$GLOBALS['gid'])"), 'remoteSyncBase auto-repair missing super-admin guard');
    propAssert(substr_count($rsyncSrc, ', FALSE') >= 3, 'read-only rsync status paths still allow auto-repair');

    $setSrc = (string)file_get_contents(APP_PATH . 'core/app/Service/Admin/SetManageService.php');
    propAssert(str_contains($setSrc, "str_contains(\$err, '验签') || str_contains(\$err, '签名')"), 'replacePull does not fail closed on tampered store signature');
});

// =========================================================================
// P90: 第 2 轮播放地址/合并/URL/外链跳转/QueryBuilder HAVING count 回归校验
// =========================================================================
runProperty('P90', 'mergeVideos/playData/player_parse_build/admin_link_url/jump/QueryBuilder HAVING count enforce security & correctness', 1, static function (PropRng $r, int $t) {
    // 1. VideoService::playData() 读侧拦截历史脏库里的 javascript:/data:/反斜杠地址，且集号连续不乱
    $pd = \App\Service\Content\VideoService::playData(
        'p1',
        '坏1$javascript:alert(1)#好1$https://v.example.com/1.m3u8#坏2$data:text/html,x#坏3$/\\evil.example/x#好2$abc123',
        '',
        42
    );
    propAssert(count($pd) === 1 && count($pd[0]['info']) === 2, 'playData read-side gate failed: ' . json_encode($pd));
    propAssert($pd[0]['info'][0]['n'] === 1 && $pd[0]['info'][0]['play_url'] === 'https://v.example.com/1.m3u8', 'playData ep1 wrong');
    propAssert($pd[0]['info'][1]['n'] === 2 && $pd[0]['info'][1]['play_url'] === 'abc123', 'playData ep2 numbering wrong');

    // 2. mergeVideos 源码确保用 joinPlayUrlGroups + filterPlayUrlGroups（并验证组尾 $ 拼 $$$ 不会移位）
    $vsSrc = (string)file_get_contents(APP_PATH . 'core/app/Service/Content/VideoService.php');
    propAssert(str_contains($vsSrc, 'joinPlayUrlGroups($values)') && str_contains($vsSrc, 'filterPlayUrlGroups('), 'mergeVideos missing delimiter-shift guard');
    $joined = \App\Service\Collection\ApiExecutionService::joinPlayUrlGroups(array('第1集$', 'javascript:alert(1)//$abc'));
    $pd2 = \App\Service\Content\VideoService::playData('p1$$$p2', $joined, '', 9);
    propAssert($pd2[0]['info'][0]['play_url'] === '' && $pd2[1]['info'][0]['play_url'] === 'abc', 'joinPlayUrlGroups shifted delimiter: ' . $joined);

    // 3. player_parse_build 前导空白修剪 + player_parse_kind 拒绝无主机 authority 的 http:path
    propAssert(player_parse_kind('http:path') === 'bad' && player_parse_kind('https:foo/bar') === 'bad', 'player_parse_kind accepted authority-less http:');
    propAssert(player_parse_build(' /{url}', 1, 1, 1, '/evil.example/a') === '', 'leading space bypassed player_parse_build same-origin guard');
    propAssert(player_parse_build(' /{url}', 1, 1, 1, '&#47;evil.example/a') === '', 'leading space + entity bypassed player_parse_build');
    propAssert(player_parse_build(' /player/?url=', 1, 1, 1, 'https://a.example/1.m3u8') === '/player/?url=https://a.example/1.m3u8', 'valid trimmed same-origin player broke');

    // 4. admin_link_url 拦截反斜杠与实体编码反斜杠/脚本协议，保留合法站内/CDN 协议相对地址
    require_once APP_PATH . 'core/admin/admin.func.php';
    foreach (array('/\\evil.example/a.jpg', '\\\\evil.example/a.jpg', '/&#92;evil.example/a.jpg', '/&bsol;evil.example/a.jpg', 'javascript:alert(1)', '&#106;avascript:alert(1)') as $badLink) {
        propAssert(admin_link_url($badLink) === '', 'admin_link_url accepted ' . $badLink);
    }
    propAssert(admin_link_url('/upload/a.jpg') === '/upload/a.jpg' && admin_link_url('https://a.example/1.jpg') === 'https://a.example/1.jpg' && admin_link_url('//cdn.example/x.png') === '//cdn.example/x.png', 'admin_link_url refused valid URL');

    // 5. UrlSafetyService::renderJumpConfirm 不包含自动跳转 <script>
    $confirm = \App\Service\System\UrlSafetyService::renderJumpConfirm('提示', 'https://external.example/x', 3);
    propAssert(!str_contains($confirm, '<script') && !str_contains($confirm, 'window.location') && str_contains($confirm, 'rel="nofollow noopener noreferrer"'), 'external jump confirm still auto-redirects: ' . $confirm);

    // 6. QueryBuilder::count() 在带 HAVING 别名条件时保留 SELECT 列，正确返回分组总数
    $db = propSqliteDriver('CREATE TABLE nn_dup (id INTEGER PRIMARY KEY, name TEXT)');
    if ($db) {
        $pdo = $db->connect();
        foreach (array('A', 'A', 'B', 'C', 'C', 'C') as $idx => $nm) {
            $pdo->prepare('INSERT INTO nn_dup (id, name) VALUES (?, ?)')->execute(array($idx + 1, $nm));
        }
        $qb = new QueryBuilder($db, 'nn_dup');
        $cnt = $qb->select(array('name', 'MAX(name) AS hi'))->groupBy('name')->having('hi', '>', 'A')->count();
        propAssert($cnt === 2, 'QueryBuilder::count() with HAVING returned ' . $cnt);
    }
});

// =========================================================================
// P91: 第 2 轮归档/插件/静态路径/PHP 8.0/安装器与 root 脚本软链加固
// =========================================================================
runProperty('P91', 'Zip ./ prefix & trailing dot/space, addon gate, BOM list, addons static block, PHP 8.0 polyfill & root symlink guards', 1, static function (PropRng $r, int $t) use ($rawZip) {
    $cloud = \App\Service\System\CloudOpsService::class;
    $addon = \App\Service\System\AddonService::class;

    // 1. array_is_list 在 PHP 8.0+ polyfill 与原生一致
    propAssert(function_exists('array_is_list') && array_is_list(array()) && array_is_list(array(1, 2)) && !array_is_list(array('a' => 1)), 'array_is_list broken');
    propAssert(str_contains((string)file_get_contents(APP_PATH . 'core/func/polyfill.php'), 'function array_is_list('), 'polyfill.php missing PHP 8.0 array_is_list polyfill');

    // 2. validateUpgradeZip 兼容 ./ 前缀，同时拒绝 Windows 尾点/尾空格段
    $base = sys_get_temp_dir() . '/p91_' . getmypid() . '_' . bin2hex(random_bytes(3));
    mkdir($base, 0755, true);
    try {
        if (class_exists('ZipArchive')) {
            $z1 = $rawZip($base . '/dot.zip', array(array('./core/a.php', '<?php'), array('./static/b.js', '1')));
            propAssert($cloud::validateUpgradeZip($z1) === true && $cloud::extractZipBounded($z1, $base . '/out1', 65536) === true, './-prefixed archive wrongly rejected');
            $z1->close();
            foreach (array('core/a.php.', 'core/a.php ', 'data/config.php.', 'core /a.php', 'core/./a.php') as $badName) {
                $zb = $rawZip($base . '/bad_' . md5($badName) . '.zip', array(array($badName, 'x')));
                propAssert($cloud::validateUpgradeZip($zb) === false, 'validateUpgradeZip accepted ' . json_encode($badName));
                $zb->close();
            }
        }

        // 3. loadLiteralStringListPhp 兼容 UTF-8 BOM 与闭合标签后纯空白
        file_put_contents($base . '/bom.php', "\xEF\xBB\xBF<?php return array('a.php', 'b.php'); ?" . ">\n  \n");
        propAssert($cloud::loadLiteralStringListPhp($base . '/bom.php') === array('a.php', 'b.php'), 'loadLiteralStringListPhp rejected BOM or trailing whitespace');
    } finally {
        rmdir_recusive($base);
    }

    // 4. AddonService::entryBlocked 拦截尾点/尾空格/shtml/xht/mhtml/双扩展名
    foreach (array('a/evil.phtml.', 'a/evil.phar ', 'a/x.shtml', 'a/x.xht', 'a/x.mhtml', 'a/x.phtml.jpg', 'a/x.phtml.php', 'a /b.php') as $badEntry) {
        propAssert($addon::entryBlocked($badEntry) === true, 'AddonService::entryBlocked accepted ' . json_encode($badEntry));
    }
    foreach (array('./demo/bootstrap.php', 'demo/conf.json', 'demo/hook/nav.php', 'demo/static/app.js') as $goodEntry) {
        propAssert($addon::entryBlocked($goodEntry) === false, 'AddonService::entryBlocked refused ' . json_encode($goodEntry));
    }

    // 5. static_path_is_blocked 同样覆盖遗留 addons/ 内部目录
    foreach (array('/addons/demo/hook/x.js', '/addons/demo/overwrite/a.css', '/addons/demo/template/x.css', '/addons/demo/view/html/x.css') as $p) {
        propAssert(static_path_is_blocked($p) === true, 'static_path_is_blocked missed legacy addons path: ' . $p);
    }

    // 6. 安装器仅未安装态写密钥；plugin.php 与 entrypoint.sh 均做软链保护
    $instSrc = (string)file_get_contents(APP_PATH . 'core/install/index.php');
    propAssert(str_contains($instSrc, 'DEBUG ? install_csrf_secret() : bin2hex(random_bytes(32))'), 'installer still writes CSRF secret on installed sites');
    propAssert(str_contains((string)file_get_contents(APP_PATH . 'plugin.php'), '$f->isLink()'), 'plugin.php missing symlink skip in plugin_cli_fix_owner');
    $epSrc = (string)file_get_contents(APP_PATH . 'docker/entrypoint.sh');
    propAssert(str_contains($epSrc, '[ ! -e data/.htaccess ] && [ ! -L data/.htaccess ]'), 'entrypoint.sh missing dangling symlink guard for data/.htaccess');
});

// =========================================================================
// P92: 主题脚本键盘事件、热词入库限速与截断、多站共用 Redis 的会话隔离、重定向与安装上报协议、图标与会员菜单、镜像与重复键
// =========================================================================
runProperty('P92', 'Like keys, hot words, shared-Redis sessions, redirects, install report, logo, user menu and image build', 1, static function (PropRng $r, int $t) use ($runChildPhp) {
    // 1. 主题点赞脚本：addEventListener 的 function 回调里 this 是按钮元素，没有 btn 属性，只能经外层 self 取实例（箭头函数不受此限）
    $scripts = glob(APP_PATH . 'template/*/js/like.js') ?: array(); // 商店主题不随公开仓库分发，有几套查几套
    propAssert(in_array(APP_PATH . 'template/default/js/like.js', $scripts, true), 'the default theme has no like.js');
    foreach ($scripts as $file) {
        $theme = basename(dirname($file, 2));
        $js = (string)file_get_contents($file);
        preg_match_all('/\.addEventListener\(\'(\w+)\', function\b/', $js, $m, PREG_OFFSET_CAPTURE);
        propAssert($m[0] !== array() || $theme === 'default', "{$theme}: no event handler found in like.js, update this test");
        foreach ($m[0] as $k => list(, $at)) {
            // 按花括号配对取出回调体（这些脚本的字符串里没有花括号）
            for ($i = (int)strpos($js, '{', $at), $depth = 0, $n = strlen($js); $i < $n; $i++) {
                if ($js[$i] === '{') $depth++;
                elseif ($js[$i] === '}' && --$depth === 0) break;
            }
            $body = substr($js, $at, $i - $at + 1);
            $event = $m[1][$k][0];
            propAssert(!preg_match('/\bthis\.btn\b/', $body), "{$theme}: the {$event} handler reads this.btn, which does not exist on the element");
            propAssert($event !== 'keydown' || (str_contains($body, "if (self.btn.tagName !== 'BUTTON' && ") && preg_match('/\bvar self = this;[^}]*$/', substr($js, 0, (int)strrpos(substr($js, 0, $at), 'click'))) === 1), "{$theme}: the keydown handler does not check its own button");
        }
    }

    // 2. 重定向目标 //host/path 自带主机：只沿用来源的协议，不带来源的主机和端口；其余形态不变，内网地址照样拦下
    foreach (array(
        array('https://site.example/a/b.html', '//cdn.example/a.jpg', 'https://cdn.example/a.jpg'),
        array('http://site.example:8080/a', '//cdn.example/a.jpg', 'http://cdn.example/a.jpg'),
        array('https://site.example:8443/a', '//cdn.example:9000/a.jpg?x=1', 'https://cdn.example:9000/a.jpg?x=1'),
        array('https://site.example:8443/a/b.html', '/c.jpg', 'https://site.example:8443/c.jpg'),
        array('https://site.example/a/b.html', 'c.jpg', 'https://site.example/a/c.jpg'),
        array('https://site.example', 'c.jpg', 'https://site.example/c.jpg'),
        array('https://site.example/a', 'http://other.example/x', 'http://other.example/x'),
        array('https://site.example/a', '', 'https://site.example/a'),
        array('https://site.example/a', '#top', 'https://site.example/a'),
    ) as list($base, $to, $want)) {
        propAssert(http_url_resolve($base, $to) === $want, "{$to} redirected from {$base} became " . http_url_resolve($base, $to));
    }
    for ($i = 0; $i < 50; $i++) {
        $scheme = $r->pick(array('http', 'https'));
        $base = $scheme . '://' . $r->str(3, 8, 'abcdef') . '.example' . $r->pick(array('', ':8080', ':8443')) . $r->pick(array('', '/', '/a/b.html', '/a/?u=//x.example/y'));
        $to = '//' . $r->str(3, 8, 'ghijkl') . '.example' . $r->pick(array('', ':9000')) . '/' . $r->str(0, 12, 'abc/._-?=&');
        propAssert(http_url_resolve($base, $to) === $scheme . ':' . $to, "{$to} redirected from {$base} became " . http_url_resolve($base, $to));
    }
    foreach (array('127.0.0.1' => false, '169.254.169.254' => false, '10.0.0.8' => false, '[::1]' => false, '1.1.1.1' => true) as $host => $safe) {
        propAssert(outbound_url_safe(http_url_resolve('https://8.8.8.8/a', "//{$host}/x")) === $safe, "wrong outbound decision for a redirect to //{$host}/x");
    }

    // 3. 搜索热词：IPv6 按 /64 限速，截断不留半截实体，被 429 拦下的请求不写库
    $throttle = \App\Service\System\ThrottleService::class;
    $hot = new class(array('master' => array('tablepre' => 'nn_'))) extends PdoDriver { // 只记下写进 search_hot 的词
        public array $words = array();
        public function connect(): ?\PDO { return null; }
        public function prepare_execute(string $sql, array $params = array())
        {
            if (!str_contains($sql, 'nn_search_hot')) return false;
            $this->words[] = $params[0];
            return true;
        }
    };
    function_exists('App\Service\Content\db_find_table') || eval('namespace App\Service\Content; function db_find_table($table) { return true; }');
    function_exists('PropSearch\message') || eval('namespace PropSearch;
        function message($code, $message, $extra = array()) { throw new \PropSignal("message", $code, is_array($message) ? json_encode($message) : (string)$message); }
        function view_load($name, $cid = 0) { throw new \PropSignal("view", ob_get_level(), $name); }
        function _file($path) { return $path; }
        function http_response_code($code) { $GLOBALS["prop_status"] = $code; return true; }
        function page_cache_start($key) { if ($GLOBALS["prop_page_hit"]) { echo "cached page"; return true; } ob_start(); return false; }');
    try {
        propSandbox($hot, array('search_on' => 1, 'api_on' => 1, 'cdn_on' => 0), array(), static function (string $tmp) use ($r, $throttle, $hot) {
            $throttle::$storeDir = $tmp . '/store';
            $record = static function (string $ip, string $escaped) use ($hot): array {
                $_SERVER['REMOTE_ADDR'] = $ip;
                $hot->words = array();
                \App\Service\Content\KeywordService::record($escaped);
                return $hot->words;
            };

            // 同一 /64 轮换后缀：每分钟 20 个词的额度共用，同一个词只计一次；别的 /64 和相邻 IPv4 各算各的
            $net = '2001:db8:92:' . dechex($r->range(1, 0xfffe));
            $stored = 0;
            for ($i = 0; $i < 30; $i++) $stored += count($record($net . sprintf(':%x:%x:%x:%x', $r->range(0, 0xffff), $r->range(0, 0xffff), $r->range(0, 0xffff), $i), 'word' . $i));
            propAssert($stored === 20, "one IPv6 /64 stored {$stored} hot words within a minute");
            propAssert($record('2001:db8:93:1::1', 'word0') === array('word0'), 'another /64 is limited by its neighbour');
            propAssert($record('2001:db8:93:1:ffff::2', 'word0') === array(), 'the same word counts again from another suffix of the /64');
            propAssert($record('203.0.113.7', 'word0') === array('word0') && $record('203.0.113.8', 'word0') === array('word0') && $record('::ffff:203.0.113.8', 'word0') === array(), 'IPv4 visitors are not limited one by one');

            // 入参已转义：存下的词不超过 64 字、没有半截实体，还原后是原词的开头；本来就不超长的一字不改
            $fits = static function (string $ip, string $raw) use ($record): void {
                $escaped = htmlspecialchars($raw, ENT_QUOTES, 'UTF-8');
                $kw = $record($ip, $escaped)[0] ?? '';
                $plain = html_entity_decode($kw, ENT_QUOTES, 'UTF-8');
                $len = mb_strlen($kw, 'UTF-8');
                propAssert(htmlspecialchars($plain, ENT_QUOTES, 'UTF-8') === $kw && str_starts_with($raw, $plain)
                    && (mb_strlen($escaped, 'UTF-8') <= 64 ? $kw === $escaped : ($len >= 59 && $len <= 64)), 'hot word ' . json_encode($raw, JSON_UNESCAPED_UNICODE) . ' was stored as ' . $kw);
            };
            $host = 0;
            foreach (array('&', '<', '>', '"', "'") as $char) {
                for ($at = 57; $at <= 65; $at++) $fits('198.51.100.' . ++$host, str_repeat('字', $at) . $char . 'bcdefghij');
            }
            for ($i = 1; $i <= 100; $i++) $fits('198.51.101.' . $i, 'x' . $r->utf8Chunks(5, 60, array('&', '<', '>', '"', "'", 'a', 'Z9', '#', ' ', '&amp;', '星际', '复仇者', '😀')) . 'x');

            // 真实执行 route/search.php，只替换整页缓存、状态码、结束请求和载入视图；返回 [走到哪一步, 状态, HTTP 状态码, 写库的词]
            $route = 'namespace PropSearch;' . preg_replace(array('/^<\?php\b/', '/\bexit\s*;/'), array('', 'throw new \PropSignal("exit", 0, "");'), (string)file_get_contents(APP_PATH . 'route/search.php'));
            $search = static function (string $ip, string $raw, bool $json, bool $hit = false) use ($route, $hot): array {
                $_SERVER['REMOTE_ADDR'] = $ip;
                $_REQUEST = array(0 => 'search', 'keyword' => $raw);
                $GLOBALS['prop_page_hit'] = $hit;
                $GLOBALS['prop_status'] = 200;
                $hot->words = array();
                $level = ob_get_level();
                ob_start();
                try {
                    (static function (string $__route, array $__vars): void { extract($__vars); eval($__route); })($route, array('conf' => App::get('conf'), 'json' => $json, 'uid' => 0, 'gid' => 0, 'cid' => 0, 'seo' => array()));
                    $signal = new PropSignal('done', 0, '');
                } catch (PropSignal $signal) {
                } finally {
                    while (ob_get_level() > $level) ob_end_clean();
                }
                // 视图记作「模板名+尚未关闭的整页缓存缓冲层数」
                return array($signal->kind, $signal->kind === 'view' ? $signal->getMessage() . '+' . ($signal->status - $level - 1) : $signal->status, $GLOBALS['prop_status'], $hot->words);
            };
            list($free, $full) = array('2001:db8:94:1::1', '2001:db8:94:2:ffff::9');
            for ($i = 0; $i < 30; $i++) $throttle::check('front_search', ip_rate_bucket('2001:db8:94:2::1'), 30, 60);
            foreach (array(
                'an API search' => array($search($free, 'w1', true), array('message', 0, 200, array('w1'))),
                'a page search' => array($search($free, 'w2', false), array('view', 'search+1', 200, array('w2'))),
                'a cached page' => array($search($free, 'w3', false, true), array('exit', 0, 200, array('w3'))),
                'a throttled API search' => array($search($full, 'w4', true), array('message', -1, 429, array())),
                'a throttled page search' => array($search($full, 'w5', false), array('view', 'message+0', 429, array())),
                'a cached page for a throttled visitor' => array($search($full, 'w6', false, true), array('exit', 0, 200, array('w6'))),
            ) as $case => list($got, $want)) {
                propAssert($got === $want, "{$case} ended as " . json_encode($got));
            }
            propAssert($throttle::peek('front_search', ip_rate_bucket($free), 3, 60) && !$throttle::peek('front_search', ip_rate_bucket($free), 2, 60), 'only live searches may use up the search quota');
            list($words, $blocked) = array(0, 0);
            for ($i = 0; $i < 60; $i++) {
                $got = $search('2001:db8:95:1::' . dechex($i + 1), 'spam' . $i, true);
                $words += count($got[3]);
                $blocked += (int)($got[2] === 429);
            }
            propAssert($words === 20 && $blocked === 30, "random words from one /64: {$words} stored, {$blocked} of 60 requests refused");
        });
    } finally {
        $throttle::$storeDir = null;
    }

    // 4. 多站共用一个 Redis 库：会话读写、删除、在线统计、按用户踢下线、清缓存都只动本站的键
    $sess = \App\Service\Account\SessionService::class;
    propRedisStub();
    $redis = new class extends \Redis {
        public array $store = array();
        public array $expire = array();
        private array $pages = array();
        public function __construct() {}
        public function ping($message = null): bool { return true; }
        public function get($key): mixed { return $this->store[$key] ?? false; }
        public function mget($keys): array { return array_map(fn($k) => $this->store[$k] ?? false, $keys); }
        public function exists($key, ...$more): int { return (int)isset($this->store[$key]); }
        public function setex($key, $ttl, $value): bool { $this->store[$key] = $value; $this->expire[$key] = $ttl; return true; }
        public function del($key, ...$more): int
        {
            propAssert(array_values((array)$key) === (array)$key, 'del() got a sparse key list ' . json_encode($key));
            $before = count($this->store);
            $this->store = array_diff_key($this->store, array_flip((array)$key));
            return $before - count($this->store);
        }
        /** 按 Redis 的 glob 规则匹配；首页为空、每页两个键，调用方必须按游标翻到底 */
        public function scan(&$iterator, $pattern = null, $count = 0, $type = null): array|false
        {
            if ($iterator === 0) return false;
            if ($iterator === null) {
                $hits = array_filter(array_map('strval', array_keys($this->store)), static fn(string $k): bool => fnmatch((string)$pattern, $k));
                $this->pages = array_merge(array(array()), array_chunk($hits, 2));
            }
            $page = (array)array_shift($this->pages);
            $iterator = count($this->pages);
            return $page;
        }
    };
    $open = static function (string $class, string $prop): \ReflectionProperty {
        $p = new \ReflectionProperty($class, $prop);
        if (PHP_VERSION_ID < 80100) $p->setAccessible(true);
        return $p;
    };
    // 与安装器写出的配置同形：各站 cookie_pre 相同，只有 redis 层的 cachepre 按站随机
    $layers = static fn(string $pre): array => array('multi' => array('enable' => true, 'layers' => array(
        array('driver' => 'static'),
        array('driver' => 'apcu', 'config' => array('cachepre' => 'apcu_')),
        array('driver' => 'redis', 'config' => array('host' => '127.0.0.1', 'port' => 6379, 'cachepre' => $pre)),
    )));
    $db = propSqliteDriver(
        "CREATE TABLE nn_session (sid TEXT PRIMARY KEY, uid INTEGER NOT NULL DEFAULT 0, cid INTEGER NOT NULL DEFAULT 0, url TEXT NOT NULL DEFAULT '', ip INTEGER, useragent TEXT NOT NULL DEFAULT '', data TEXT NOT NULL DEFAULT '', bigdata INTEGER NOT NULL DEFAULT 0, last_date INTEGER NOT NULL DEFAULT 0)",
        "CREATE TABLE nn_session_data (sid TEXT PRIMARY KEY, last_date INTEGER NOT NULL DEFAULT 0, data TEXT NOT NULL DEFAULT '')"
    );
    $bkSession = $GLOBALS['g_session'] ?? null;
    try {
        propSandbox($db, array(), array(), static function (string $tmp) use ($r, $db, $sess, $redis, $open, $layers) {
            $open($sess, 'redisInstance')->setValue(null, $redis);
            $open($sess, 'redisFailedAt')->setValue(null, 0);
            $base = array('cache_path' => $tmp . '/', 'cookie_pre' => 'nncms_') + (array)App::get('conf');
            $as = static function (string $pre) use ($base, $layers): void { App::set('conf', array('cache' => $layers($pre)) + $base); };
            $row = static fn(int $uid): string => serialize(array('uid' => $uid, 'data' => ''));
            $keys = static function () use ($redis): array { $k = array_keys($redis->store); sort($k); return $k; };
            list($a, $b) = array('a.example_1a2b3c_', 'b.example_4d5e6f_');

            // 前缀来源的先后；两项都没配置时保持旧的 sess_
            foreach (array(
                array(array(), 'sess_'),
                array(array('cookie_pre' => '', 'cache' => array('redis' => array('cachepre' => ''))), 'sess_'),
                array(array('cookie_pre' => 'ck_'), 'ck_sess_'),
                array(array('cookie_pre' => 'ck_', 'cache' => $layers('')), 'ck_sess_'),
                array(array('cookie_pre' => 'ck_', 'cache' => $layers('ly_')), 'ly_sess_'),
                array(array('cookie_pre' => 'ck_', 'cache' => array('redis' => array('cachepre' => 'rd_'))), 'rd_sess_'),
                array(array('cookie_pre' => 'ck_', 'cache' => array('redis' => array('cachepre' => 'rd_')) + $layers('ly_')), 'ly_sess_'),
                array(array('cookie_pre' => 'ck_', 'cache' => array('redis' => array('cachepre' => 'rd_')) + $layers('')), 'rd_sess_'),
                array(array('cookie_pre' => '0'), '0sess_'),
            ) as list($conf, $want)) {
                App::set('conf', $conf);
                propAssert($sess::redisKeyPrefix() === $want, 'wrong session key prefix ' . $sess::redisKeyPrefix() . ' for ' . json_encode($conf));
            }

            // 长连接标识：站点或库号不同就不同，显式配置的照用
            $pid = new \ReflectionMethod($sess, 'redisPersistentId');
            if (PHP_VERSION_ID < 80100) $pid->setAccessible(true);
            $ids = array();
            foreach (array($a, $b) as $pre) {
                $as($pre);
                propAssert($pid->invoke(null, array()) === $pid->invoke(null, array('db' => 2)) && $pid->invoke(null, array('persistent_id' => 'own', 'db' => 3)) === 'own_sess', 'wrong persistent id defaults');
                foreach (array(0, 2, 3) as $n) $ids[] = $pid->invoke(null, array('db' => $n));
            }
            propAssert(count(array_unique($ids)) === 6 && preg_grep('/^nncms_sess_[0-9a-f]{12}$/', $ids) === $ids, 'sites or databases share a persistent connection: ' . implode(',', $ids));
            propAssert(preg_match('/\$pid = self::redisPersistentId\(\$cfg\);\s*if \(true !== \$r->pconnect\([^;]*, \$pid, 0, \$readTimeout\)\)/', (string)file_get_contents(APP_PATH . 'core/app/Service/Account/SessionService.php')) === 1, 'SessionService::redis() does not connect with the derived persistent id');

            // 清缓存：同库时会话留下，本站缓存全清，别站的键不动
            require_once CORE_PATH . 'cache/pool/RedisPool.php';
            require_once CORE_PATH . 'cache/RedisDriver.php';
            $redis->store = array_fill_keys(array($a . 'page_1', $a . 'session_stats', $a . 'sess_s1', $a . 'x', $a . 'sess_s2', $a . 'sess', $b . 'x', $b . 'sess_s1', 'sess_s1'), 'v');
            $driver = new \RedisDriver(array('cachepre' => $a));
            $open(\RedisDriver::class, 'connection')->setValue($driver, $redis);
            propAssert($driver->clear() === true && $keys() === array($a . 'sess_s1', $a . 'sess_s2', $b . 'sess_s1', $b . 'x', 'sess_s1'), 'clearing the cache left ' . json_encode($keys()));
            $open(\RedisPool::class, 'pools')->setValue(null, array());

            if (!$db) return; // 以下还要查 MySQL 侧的会话表
            function_exists('App\Service\Account\Handler\session_status') || eval('namespace App\Service\Account\Handler;
                function session_status() { return PHP_SESSION_ACTIVE; }
                function session_encode() { return \App\Service\Account\SessionService::buildSessionData($_SESSION); }');
            // 一次完整请求：校验会话号、读出、改动、写回；返回 [服务端是否认得这个会话号, 读到的 cart]
            $visit = static function (string $pre, string $sid, array $set = array()) use ($as, $sess): array {
                $as($pre);
                $_SESSION = array();
                $GLOBALS['g_session'] = null;
                $handler = new \App\Service\Account\Handler\DualSessionHandler();
                $known = $handler->validateId($sid);
                $_SESSION = $sess::parseSessionData($handler->read($sid)) + $_SESSION;
                $cart = $_SESSION['cart'] ?? null;
                $_SESSION = $set + $_SESSION;
                $handler->write($sid, 'changed');
                return array($known, $cart);
            };
            $redis->store = array();
            $sid = $r->str(26, 26, 'abcdefghijklmnopqrstuv0123456789');
            propAssert($visit($a, $sid, array('cart' => 'A')) === array(false, null) && $keys() === array($a . 'sess_' . $sid), 'the session was stored as ' . json_encode($keys()));
            propAssert($redis->expire[$a . 'sess_' . $sid] === (int)$base['online_hold_time'], 'an anonymous session has no expiry');
            propAssert($visit($b, $sid, array('cart' => 'B')) === array(false, null), 'a session ID of one site is accepted by another');
            propAssert($visit($a, $sid) === array(true, 'A') && $visit($b, $sid) === array(true, 'B'), 'two sites overwrite each other\'s session');
            $visit($b, $sid, array('uid' => 5)); // 在乙站登录：会话转入 MySQL，只清掉乙站的匿名键
            propAssert($keys() === array($a . 'sess_' . $sid) && $db->connect()->query('SELECT uid FROM nn_session')->fetchAll(\PDO::FETCH_COLUMN) == array(5), 'logging in on one site touched the other: ' . json_encode($keys()));
            $redis->store[$b . 'sess_' . $sid] = $row(0);
            (new \App\Service\Account\Handler\DualSessionHandler())->destroy($sid);
            propAssert($keys() === array($a . 'sess_' . $sid) && $visit($a, $sid) === array(true, 'A'), 'logging out of one site ended the session of another');

            // 在线人数、在线用户、按用户踢下线；库里另有一条登录会话
            $db->connect()->exec("DELETE FROM nn_session; INSERT INTO nn_session (sid, uid) VALUES ('m1', 9)");
            $redis->store = array();
            foreach (array('s1' => 5, 's2' => 5, 's3' => 6, 's4' => 0) as $id => $uid) $redis->store[$a . 'sess_' . $id] = $row($uid);
            foreach (array('s1' => 5, 's5' => 7) as $id => $uid) $redis->store[$b . 'sess_' . $id] = $row($uid);
            $redis->store['sess_s9'] = $row(8);
            foreach (array($a => 5, $b => 3) as $pre => $online) {
                $as($pre);
                propAssert($sess::onlineCount() === $online, "{$pre} counts " . $sess::onlineCount() . " visitors online instead of {$online}");
            }
            $as($a);
            $users = array_keys($sess::onlineUserListCache());
            sort($users);
            cache_delete('online_user_list');
            propAssert($users === array(5, 6, 9), 'users of another site are shown online: ' . json_encode($users));
            propAssert($sess::destroyByUid(5, 's2') === 1 && $keys() === array($a . 'sess_s2', $a . 'sess_s3', $a . 'sess_s4', $b . 'sess_s1', $b . 'sess_s5', 'sess_s9'), 'signing a user out left ' . json_encode($keys()));

            // 前缀里的 * ? [ \ 按字面匹配，不会扫到别站
            $db->connect()->exec('DELETE FROM nn_session');
            $pairs = array(array('a*_', 'abc_'), array('a?_', 'ab_'), array('[ab]_', 'a_'));
            while (count($pairs) < 40) $pairs[] = array($r->str(1, 4, 'ab*?[]\\-') . '_', $r->str(1, 4, 'ab*?[]\\-') . '_');
            foreach ($pairs as list($p, $q)) {
                if ($p === $q) continue;
                $redis->store = array();
                foreach (array($p => 2, $q => 3) as $pre => $n) for ($i = 0; $i < $n; $i++) $redis->store[$pre . 'sess_' . $i] = $row(0);
                foreach (array($p => 2, $q => 3) as $pre => $n) {
                    $as($pre);
                    propAssert($sess::onlineCount() === $n, "prefix {$pre} counts " . $sess::onlineCount() . " sessions instead of {$n} next to {$p} and {$q}");
                }
            }
        });
    } finally {
        $open($sess, 'redisInstance')->setValue(null, null);
        $open($sess, 'redisFailedAt')->setValue(null, 0);
        $GLOBALS['g_session'] = $bkSession;
    }

    // 5. 安装上报的站点地址：协议与 CloudOpsService::reportScheme() 一致，不依赖 Web 服务器是否传 REQUEST_SCHEME
    propAssert(preg_match('/^\s*\'domain\' => (.+),$/m', (string)file_get_contents(APP_PATH . 'core/install/index.php'), $m) === 1, 'the install report has no domain field');
    $domain = static fn(array $conf): string => eval('return ' . $m[1] . ';');
    $scheme = new \ReflectionMethod(\App\Service\System\CloudOpsService::class, 'reportScheme');
    if (PHP_VERSION_ID < 80100) $scheme->setAccessible(true);
    foreach (array(
        'plain HTTP' => array(array(), array(), 'http'),
        'web server TLS' => array(array('HTTPS' => 'on'), array(), 'https'),
        'port 443' => array(array('SERVER_PORT' => '443'), array(), 'https'),
        'Cloudflare' => array(array('REMOTE_ADDR' => '173.245.48.9', 'REQUEST_SCHEME' => 'http', 'HTTP_X_FORWARDED_PROTO' => 'https'), array(), 'https'),
        'trusted local proxy' => array(array('REMOTE_ADDR' => '127.0.0.1', 'REQUEST_SCHEME' => 'http', 'HTTP_X_FORWARDED_PROTO' => 'https'), array('cdn_on' => 1), 'https'),
        'forged header' => array(array('REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'), array(), 'http'),
        'force_https' => array(array('REQUEST_SCHEME' => 'http'), array('force_https' => 1), 'https'),
    ) as $case => list($server, $conf, $want)) {
        propSandbox(null, $conf + array('cdn_on' => 0, 'cdn_trusted_ips' => '', 'force_https' => 0), array(), static function () use ($case, $server, $want, $domain, $scheme) {
            unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT'], $_SERVER['REQUEST_SCHEME'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_CF_VISITOR']);
            $_SERVER = $server + $_SERVER;
            propAssert($domain(App::get('conf')) === $want . '://site.example.com' && $scheme->invoke(null) === $want, "{$case}: the installer reports " . $domain(App::get('conf')));
        });
    }

    // 6. 前台 logo 变量：后台填了 logo 就用它，否则退回 logo_pc，两项都没有时为空串而不报错
    propAssert(preg_match('/^\s*\'logo\' => (.+),$/m', (string)file_get_contents(APP_PATH . 'index.inc.php'), $m) === 1, 'index.inc.php no longer exposes logo');
    $logo = static fn(array $conf): string => eval('return ' . $m[1] . ';');
    set_error_handler(static function (int $no, string $msg): bool { throw new \RuntimeException('logo: ' . $msg); });
    try {
        foreach (array(
            array(array('logo' => '/upload/a.png', 'logo_pc' => '/static/logo.png'), '/upload/a.png'),
            array(array('logo' => '', 'logo_pc' => '/static/logo.png'), '/static/logo.png'),
            array(array('logo_pc' => '/static/logo.png'), '/static/logo.png'),
            array(array('logo' => '/upload/a.png'), '/upload/a.png'),
            array(array(), ''),
        ) as list($conf, $want)) {
            propAssert($logo($conf) === $want, 'logo is ' . $logo($conf) . ' for ' . json_encode($conf));
        }
    } finally {
        restore_error_handler();
    }

    // 7. 会员中心菜单：后台入口名转义输出，新窗口链接带 noopener noreferrer，普通会员看不到入口
    $entries = array('default' => null, 'renamed' => 'x7k2.php', 'hostile' => '"><script>alert(1)</script>&\'.php');
    $menus = $runChildPhp('$entries = ' . var_export($entries, true) . ';' . <<<'PHP'
foreach (array('core/func/security.php', 'core/func/param.php', 'core/lib/encrypt.php') as $f) require_once $root . '/' . $f;
$_SESSION = array();
$conf = array('auth_key' => str_repeat('k', 64), 'url_rewrite_on' => 0, 'path' => './');
App::set('conf', $conf);
App::set('time', time());
function user_read($uid) { return array('uid' => $uid, 'password' => 'p'); }
function group_access($gid, $perm) { return 1 === $gid && 'intoadmin' === $perm; }
$render = static function (int $gid, ?string $entry) use ($root, $conf): string {
    $user = array('uid' => 7, 'username' => 'u', 'groupname' => 'g');
    $action = 'index';
    if (null !== $entry) $admin_entry = $entry;
    ob_start();
    include $root . '/template/user/html/menu.html';
    return (string)ob_get_clean();
};
$out = array('member' => $render(0, 'x7k2.php'));
foreach ($entries as $name => $entry) $out[$name] = $render(1, $entry);
echo json_encode($out);
PHP, sys_get_temp_dir());
    foreach ($menus as $name => $html) {
        $doc = new DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xp = new DOMXPath($doc);
        propAssert($xp->query('//script')->length === 0, "the {$name} menu lets the entry name break out of the link");
        $blank = $xp->query('//a[@target="_blank"]');
        propAssert($blank->length === ($name === 'member' ? 0 : 1), "the {$name} menu has {$blank->length} admin links");
        foreach ($blank as $link) {
            propAssert($link->getAttribute('href') === '/' . ($entries[$name] ?? 'admin.php'), "the {$name} menu links to " . $link->getAttribute('href'));
            propAssert(array_diff(array('noopener', 'noreferrer'), explode(' ', $link->getAttribute('rel'))) === array(), "the {$name} menu opens the admin panel without noopener noreferrer");
        }
    }

    // 8. 镜像：GD 带 WebP；启动脚本递归改属主时不跟随符号链接（BusyBox 的 chown 缺 -h 会改到链接指向的文件）
    $docker = (string)preg_replace('/\\\\\r?\n\s*/', ' ', (string)file_get_contents(APP_PATH . 'Dockerfile')); // 续行并成一行
    propAssert(preg_match('/apt-get install [^;]*\blibwebp-dev\b[^;]*;.*docker-php-ext-configure gd ([^;]+);.*docker-php-ext-install [^;]*\bgd\b/s', $docker, $m) === 1, 'the image does not install libwebp-dev before configuring GD');
    propAssert(array_diff(array('--with-freetype', '--with-jpeg', '--with-webp'), explode(' ', trim($m[1]))) === array(), 'GD is configured with only ' . $m[1]);
    propAssert(preg_match_all('/\bchown +(-\S+) +([^\n]+)/', (string)file_get_contents(APP_PATH . 'docker/entrypoint.sh'), $m) >= 1 && in_array('www-data:www-data data runtime upload plugins template', $m[2], true), 'entrypoint.sh no longer fixes the volume owner');
    foreach ($m[1] as $flags) propAssert(!str_contains($flags, 'R') || $flags === '-hRP', "entrypoint.sh runs chown {$flags} over the volumes");

    // 9. 后台菜单的数组字面量没有重复键（后写的会悄悄覆盖先写的）
    $repeated = static function (string $code): array {
        list($found, $stack, $prev) = array(array(), array(), null);
        foreach (token_get_all($code) as $token) {
            if (is_array($token) && in_array($token[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) continue;
            $text = is_array($token) ? $token[1] : $token;
            if (in_array($text, array('(', '[', '{', '${', '#['), true)) {
                $stack[] = array();
            } elseif (in_array($text, array(')', ']', '}'), true)) {
                array_pop($stack);
            } elseif ($text === '=>' && is_array($prev) && $prev[0] === T_CONSTANT_ENCAPSED_STRING) {
                $key = trim($prev[1], '\'"');
                $top = count($stack) - 1;
                if (isset($stack[$top][$key])) $found[] = $key . ' (line ' . $prev[2] . ')';
                $stack[$top][$key] = true;
            }
            $prev = $token;
        }
        return $found;
    };
    propAssert($repeated('<?php $x = array("a" => f(["a" => 1]), \'b\' => array(\'a\' => 2),' . "\n" . '\'a\' => 3);') === array('a (line 2)'), 'the duplicate key scan is broken');
    $menuSrc = (string)file_get_contents(APP_PATH . 'core/app/Service/Admin/AdminMenuService.php');
    propAssert($repeated($menuSrc) === array(), 'AdminMenuService repeats array keys: ' . implode(', ', $repeated($menuSrc)));
    foreach (array('快速采集', '在线升级', '替换信息') as $label) {
        propAssert(preg_match("/array\\(\\s*'blank' => true,\\s*'comment' => '<!-- {$label}/", $menuSrc) === 1, "the {$label} menu item lost its blank flag");
    }
});

// =========================================================================
// P93: 后台只放行 static/js/ 的外部脚本（script-src 'self'）：模板、提示页和 PHP 拼出的 HTML 不含内联脚本、事件属性与 javascript: 地址，页面参数走 JSON 数据块
// =========================================================================
runProperty('P93', 'Admin CSP is a bare script-src self and no admin output depends on inline script', 1, static function (PropRng $r, int $t) use ($runChildPhp) {
    // 会被这套 CSP 拦下的写法：没有 src 的可执行脚本、事件属性、javascript: 地址
    $blocked = static function (string $html): array {
        $bad = array();
        preg_match_all('/<script\b([^>]*)>(.*?)<\/script\s*>/is', $html, $m, PREG_SET_ORDER);
        if (count($m) !== preg_match_all('/<script\b/i', $html)) $bad[] = 'a script tag that is never closed';
        foreach ($m as list($tag, $attrs, $body)) {
            if (preg_match('/\ssrc\s*=/i', $attrs) ? trim($body) !== '' : !preg_match('/\stype="application\/json"/', $attrs)) $bad[] = $tag;
        }
        if (preg_match_all('/<[a-z][^<>]*?\bon[a-z]{2,}\s*=/i', $html, $m)) $bad = array_merge($bad, $m[0]);
        if (preg_match_all('/[^\s<>]*javascript\s*:[^\s<>]*/i', $html, $m)) $bad = array_merge($bad, $m[0]);
        return array_map(static fn(string $s): string => substr($s, 0, 120), $bad);
    };
    propAssert(count($blocked('<a href="javascript:;" onclick="x()">a</a><script>x()</script><script src="/a.js"></script>')) === 3, 'the inline script scan is broken');

    // 1. 入口响应头：脚本来源只有 'self'，浏览器与 CDN 都不缓存，且在引入前台引导之前就发出
    preg_match_all('/^header\((["\'])(.+)\1\);/m', (string)strstr((string)file_get_contents(APP_PATH . 'admin.php'), "\ninclude 'index.php';", true), $m);
    $csp = array_values((array)preg_grep('/^Content-Security-Policy:/i', $m[2]));
    propAssert(count($csp) === 1 && preg_match('/[:;]\s*script-src ([^;]*)/', $csp[0], $src) === 1 && trim($src[1]) === "'self'" && !str_contains($csp[0], 'unsafe-'), 'the admin CSP is ' . json_encode($csp));
    propAssert(array_diff(array('Cache-Control: private, no-store, max-age=0', 'CDN-Cache-Control: no-store'), $m[2]) === array(), 'admin pages may be cached: ' . json_encode($m[2]));

    // 2. 全部后台模板与两个提示页。PHP 段换成其中的字符串字面量，由 PHP 拼进标签的属性和地址也一起查
    $markup = static function (string $code): string {
        $html = '';
        foreach (token_get_all($code) as $token) {
            if (!is_array($token)) continue;
            if ($token[0] === T_INLINE_HTML || $token[0] === T_ENCAPSED_AND_WHITESPACE) $html .= $token[1];
            elseif ($token[0] === T_CONSTANT_ENCAPSED_STRING) $html .= substr($token[1], 1, -1);
        }
        return $html;
    };
    $files = array('core/html/message.htm', 'core/install/html/message.html');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_PATH . 'core/admin/html', FilesystemIterator::SKIP_DOTS)) as $file) {
        $files[] = 'core/admin/html/' . strtr(substr((string)$file, strlen(APP_PATH . 'core/admin/html/')), '\\', '/');
    }
    propAssert(count($files) > 50, 'the admin templates were not found');
    $boots = array(); // 模板 => 其中数据块的 id
    foreach ($files as $rel) {
        $code = (string)file_get_contents(APP_PATH . $rel);
        $html = $markup($code);
        propAssert($blocked($html) === array(), "{$rel}: " . implode(' | ', $blocked($html)));
        // 脚本地址都是真实文件，?v= 取的也是同一个文件的修改时间
        preg_match_all('/<script\b[^>]*\ssrc="([^"]*)"/i', $html, $m);
        foreach ($m[1] as $src) {
            propAssert(preg_match('#^\.?/(static/js/[\w./-]+\.js)(?:\?v=(.*))?$#', $src, $s) === 1 && is_file(APP_PATH . $s[1]) && in_array($s[2] ?? '', array('', $s[1]), true), "{$rel} loads {$src}");
        }
        // 数据块里只有一段带 JSON_HEX_TAG 的 json_encode 输出，值里的 </script> 才闭合不了它
        preg_match_all('#<script id="(\w+)" type="application/json">(.*?)</script>#s', $code, $m);
        propAssert(count($m[0]) === substr_count($code, 'application/json'), "{$rel}: a data block is not written in the usual form");
        foreach ($m[2] as $k => $body) {
            propAssert(preg_match('/^<\?php echo json_encode\((?:(?!\?>).)+, JSON_HEX_TAG\|(?:(?!\?>).)*\); \?>$/s', $body) === 1, "{$rel}: a value can close #{$m[1][$k]}");
        }
        $boots[$rel] = $m[1];
    }
    propAssert($boots['core/admin/html/foot.html'] === array('nnAdminBoot') && $boots['core/admin/html/attachment.html'] === array('attachmentBoot'), 'the shared admin data blocks are gone, update this test');

    // 3. 带服务端参数的页面：数据块的键与脚本读取的键一一对应（写错键名只会得到 undefined，要到令牌校验失败才暴露），href="#" 的链接都由脚本拦下默认跳转
    $links = 0;
    foreach (array('ad', 'api_res', 'art_list', 'cate_list', 'collection_list', 'collection_schedule', 'hot_search', 'link', 'set_player', 'tmpl_cloud', 'tmpl_list', 'user_group_list', 'user_list', 'vod_category_review', 'vod_duplicate', 'vod_list', 'vod_poster', 'vod_update') as $page) {
        list($id, $name) = array($page === 'collection_schedule' ? 'nnScheduleBoot' : 'nnPageBoot', strtr($page, '_', '-'));
        $code = (string)file_get_contents(APP_PATH . "core/admin/html/{$page}.html");
        $js = (string)file_get_contents(APP_PATH . "static/js/admin/{$name}.js");
        propAssert($boots["core/admin/html/{$page}.html"] === array($id) && str_contains($js, "getElementById('{$id}')") && strpos($code, "/static/js/admin/{$name}.js?v=") > strpos($code, "id=\"{$id}\""), "{$page}.html does not hand its values to {$name}.js");
        preg_match('#<script id="' . $id . '".*?</script>#s', $code, $m);
        preg_match_all("/'(\w+)' => /", $m[0], $keys);
        preg_match_all('/\bboot\.(\w+)/', $js, $used);
        list($keys, $used) = array($keys[1], array_unique($used[1]));
        sort($keys);
        sort($used);
        propAssert($keys !== array() && $keys === $used, "{$page}.html passes " . implode(',', $keys) . " but {$name}.js reads " . implode(',', $used));
        preg_match_all("/\.on\('click', '([^']+)', function \((\w+)\) \{\s*\\2\.preventDefault\(\);/", $js, $m);
        $guarded = implode(',', $m[1]);
        preg_match_all('/<a\b[^>]*\shref="#"[^>]*>/', $markup($code), $m);
        foreach ($m[0] as $a) {
            $links++;
            preg_match('/\sclass="([^"]*)"/', $a, $c);
            propAssert((bool)array_filter(explode(' ', $c[1] ?? ''), static fn(string $cls): bool => $cls !== '' && preg_match('/\.' . preg_quote($cls, '/') . '(?![\w-])/', $guarded) === 1), "{$page}.html: clicking {$a} jumps to #");
        }
    }
    propAssert($links > 0, 'no href="#" link was checked');

    // 4. 片段引入后同一页面的数据块 id 不重复：getElementById 只取前一个，后面的脚本会读到别人的参数
    $ids = static function (string $rel) use (&$ids, $boots): array {
        preg_match_all('#\binclude _include\(ADMIN_PATH\s*\.\s*\'(html/[\w/]+\.html)\'\)#', (string)file_get_contents(APP_PATH . $rel), $m);
        return array_merge($boots[$rel], ...array_map(static fn(string $part): array => $ids('core/admin/' . $part), $m[1]));
    };
    foreach (array_keys($boots) as $rel) propAssert(count($ids($rel)) === count(array_unique($ids($rel))), "{$rel} ends up with two data blocks of the same id: " . implode(',', $ids($rel)));
    propAssert(array_intersect(array('nnPageBoot', 'nnScheduleBoot', 'nnAdminBoot'), $ids('core/admin/html/collection_list.html')) === array('nnPageBoot', 'nnScheduleBoot', 'nnAdminBoot'), 'the include scan no longer follows collection_list.html');

    // 5. PHP 拼出的 HTML：侧栏菜单、jump() 的返回值、外链确认块、地址输出
    $child = <<<'PHP'
foreach (array('core/func/security.php', 'core/func/http.php', 'core/func/url.php', 'core/func/param.php', 'core/lib/encrypt.php') as $f) require_once $root . '/' . $f;
define('IN_ADMIN', true);
define('IN_CMD', false);
define('ADMIN_URL', '/admin.php');
define('APP_NAME', 'nncms');
function _include($file) { return $file; }
function user_read($uid) { return array('uid' => $uid, 'gid' => 1, 'password' => 'p'); }
$_SESSION = array();
$_SERVER['HTTP_HOST'] = 'site.example.com';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['lang'] = include $root . '/core/lang/zh_cn.php';
$gid = 1;
$conf = array('auth_key' => str_repeat('k', 64), 'sitename' => 's', 'path' => './', 'url_rewrite_on' => 0, 'admin_entry' => 'admin.php', 'site_host' => 'site.example.com', 'allowed_hosts' => '') + (array)include $root . '/core/config/config.default.php';
App::set('conf', $conf);
App::set('time', time());

PHP;
    $root = rtrim(APP_PATH, '/\\');
    $evil = '"><script>x()</script><img src=x onerror=x()>';
    $evilUrl = 'https://evil.example/?a="><script>x()</script>'; // 不带 on*=：转义后留在属性值里的文字会被上面的扫描当成事件属性
    $samples = array('renderJumpConfirm()' => \App\Service\System\UrlSafetyService::renderJumpConfirm($evil, $evilUrl, 3));
    list($samples['the admin menu']) = $runChildPhp($child . <<<'PHP'
$menu = \App\Service\Admin\AdminMenuService::class;
echo json_encode(array($menu::render($menu::items('vod', 'list', $conf, '1.0', '1.1', array(), 1), 'vod', 'list')));
PHP, $root);
    foreach (array('back', '/admin.php?0=vod', 'javascript:alert(1)', "java\tscript:alert(1)", $evilUrl) as $url) $samples["jump() to {$url}"] = jump($evil, $url, 2);
    unset($GLOBALS['_nncms_jump_meta']);
    foreach ($samples as $name => $html) propAssert(is_string($html) && $html !== '' && $blocked($html) === array(), "{$name}: " . implode(' | ', $blocked((string)$html)));
    propAssert(substr_count($samples['the admin menu'], 'href="#"') > 3, 'the admin menu has no collapsible items any more, update this test');
    foreach (array('javascript:alert(1)', "java\tscript:alert(1)", 'data:text/html,x') as $url) propAssert(xn_url_h($url) === '#', "xn_url_h() prints {$url} as " . xn_url_h($url));

    // 6. message() 的两套提示页：站内地址和「返回上一页」只写进数据块，外链不给自动跳转的目标；AJAX 响应仍带 jump_url
    $notice = static fn(string $url, string $page, int $json): string => (string)$runChildPhp($child . '$url = ' . var_export($url, true) . '; $json = $_SERVER["json"] = ' . $json . '; define("MESSAGE_HTM_PATH", APP_PATH . ' . var_export($page, true) . ');' . <<<'PHP'
ob_start();
register_shutdown_function(static function () { $out = ob_get_clean(); echo json_encode(array($out)); });
message(0, jump('"><script>x()</script>', $url, 2));
PHP, $root)[0];
    foreach (array('core/html/message.htm', 'core/install/html/message.html') as $page) {
        foreach (array(
            '/admin.php?0=vod&1=list' => array('url' => '/admin.php?0=vod&1=list', 'back' => false, 'delay' => 2, 'fallback' => './'),
            'back' => array('url' => '', 'back' => true, 'delay' => 2, 'fallback' => './'),
            'https://evil.example/x' => array('fallback' => './'),
        ) as $url => $want) {
            $html = $notice($url, $page, 0);
            propAssert($blocked($html) === array(), "{$page} for {$url}: " . implode(' | ', $blocked($html)));
            propAssert(preg_match('#<script id="nnMessageBoot" type="application/json">(.*?)</script>#s', $html, $m) === 1 && json_decode($m[1], true) === $want, "{$page} for {$url} passes " . ($m[1] ?? 'nothing'));
        }
    }
    foreach (array('/admin.php?0=vod&1=list' => '/admin.php?0=vod&1=list', 'back' => 'javascript:history.back()') as $url => $want) {
        $res = json_decode($notice($url, 'core/html/message.htm', 1), true);
        propAssert(is_array($res) && ($res['code'] ?? null) === 0 && ($res['jump_url'] ?? null) === $want, "the AJAX response for {$url} lost jump_url: " . json_encode($res));
    }

    // 7. 「返回上一页」：新标签页没有历史记录时，占位的 href="#" 不算退路，回后台首页
    propAssert(preg_match('/closest\(\'\[data-action="history-back"\]\'\).*?\n\}\);/s', (string)file_get_contents(APP_PATH . 'static/js/admin-common.js'), $m) === 1
        && str_contains($m[0], "var fb = rawFb.charAt(0) === '#' ? '' : rawFb;") && str_contains($m[0], 'window.nnSafeNav(fb || defaultFb)')
        && preg_match_all('/location(?:\.href)?\s*=(?!=)\s*(\w+)/', $m[0], $to) === 1 && $to[1] === array('safe'), 'the back link can navigate to #');
});

// =========================================================================
// P94: 附件表单快捷键不走原生提交、清缓存按字面前缀、已关闭的多层缓存不供会话使用、插件模板源不可直访、多余的闭合标签不截断正文、网页标题不混进正文、查询串与非 HTTP 重定向、CSV 导出不报弃用
// =========================================================================
runProperty('P94', 'Attachment forms, literal cache prefixes, disabled layers, plugin sources, stray closing tags, page titles, redirects and CSV export', 1, static function (PropRng $r, int $t) use ($runChildPhp) {
    // 1. 附件管理的表单：app.js 的 Ctrl+Enter / Alt+S 走 jQuery trigger('submit')，它不触发原生监听，只认 jQuery 处理器和 onsubmit；
    //    脚本还没就绪时由 method="post" 兜底，FTP 密码不会进地址栏
    $js = (string)file_get_contents(APP_PATH . 'static/js/attachment.js');
    propAssert(preg_match('/^body\.on\(\'keyup\', \'form\'.*?^\}\);/ms', (string)file_get_contents(APP_PATH . 'static/js/app.js'), $m) === 1 && str_contains($m[0], "jthis.trigger('submit')"), 'app.js no longer submits forms through jQuery, update this test');
    preg_match_all('/<form\b[^>]*>/i', (string)file_get_contents(APP_PATH . 'core/admin/html/attachment.html'), $m);
    $forms = array();
    foreach ($m[0] as $tag) {
        propAssert(preg_match('/\sid="(\w+)"/', $tag, $id) === 1 && preg_match('/\smethod="post"/i', $tag) === 1, "attachment.html: {$tag} may put its fields into the URL");
        $forms[] = $id[1];
    }
    propAssert($forms === array('storageForm', 'syncForm'), 'attachment.html has the forms ' . implode(',', $forms) . ', update this test');
    propAssert(preg_match('/\[([^\]]+)\]\.forEach\(id => \{\s*\$\(id\)\.onsubmit = event => \{ event\.preventDefault\(\); return false; \};\s*\}\);/', $js, $m) === 1
        && preg_split('/[\s,\']+/', $m[1], -1, PREG_SPLIT_NO_EMPTY) === $forms, 'attachment.js does not cancel both forms through onsubmit');
    propAssert(!preg_match('/addEventListener\(\s*[\'"]submit/', $js), 'attachment.js relies on a native submit listener, which jQuery trigger() never calls');

    // 2. 清缓存：前缀里的 * ? [ \ 按字面匹配，只删本站的缓存键；本站会话、邻站的缓存和会话都留下
    propRedisStub();
    require_once CORE_PATH . 'cache/pool/RedisPool.php';
    require_once CORE_PATH . 'cache/RedisDriver.php';
    $redis = new class extends \Redis {
        public array $store = array();
        public bool $wide = false; // 模拟服务端多返回了别的前缀的键，只剩驱动自己的核对
        private array $pages = array();
        public function __construct() {}
        public function ping($message = null): bool { return true; }
        public function del($key, ...$more): int
        {
            $before = count($this->store);
            $this->store = array_diff_key($this->store, array_flip((array)$key));
            return $before - count($this->store);
        }
        /** 按 Redis 的 glob 规则匹配，每页三个键 */
        public function scan(&$iterator, $pattern = null, $count = 0, $type = null): array|false
        {
            if ($iterator === 0) return false;
            if ($iterator === null) {
                $this->pages = array_chunk(array_filter(array_map('strval', array_keys($this->store)), fn(string $k): bool => $this->wide || fnmatch((string)$pattern, $k)), 3);
            }
            $page = (array)array_shift($this->pages);
            $iterator = count($this->pages);
            return $page;
        }
    };
    $open = static function (string $class, string $prop): \ReflectionProperty {
        $p = new \ReflectionProperty($class, $prop);
        if (PHP_VERSION_ID < 80100) $p->setAccessible(true);
        return $p;
    };
    $pairs = array(array('a?_', 'ab_'), array('a*_', 'abc_'), array('[ab]_', 'a_'), array('a\\_', 'a_'), array('a\\*_', 'a*_'));
    while (count($pairs) < 60) $pairs[] = array($r->str(1, 4, 'ab*?[]\\-') . '_', $r->str(1, 4, 'ab*?[]\\-') . '_');
    try {
        foreach ($pairs as list($own, $other)) {
            if ($own === $other) continue;
            $keep = array($own . 'sess_s1', $other . 'page_1', $other . 'sess_s1', 'x' . $own . 'page_1', 'sess_s1');
            foreach (array(false, true) as $wide) {
                $redis->wide = $wide;
                $redis->store = array_fill_keys(array_merge(array($own . 'page_1', $own . 'sess', $own . 'session_stats', $own . 'x'), $keep), 'v');
                $driver = new \RedisDriver(array('cachepre' => $own));
                $open(\RedisDriver::class, 'connection')->setValue($driver, $redis);
                propAssert($driver->clear() === true && array_keys($redis->store) === $keep, "clearing {$own} next to {$other} left " . json_encode(array_keys($redis->store)));
            }
        }
    } finally {
        $open(\RedisPool::class, 'pools')->setValue(null, array());
    }

    // 3. 会话与主缓存用同一份 Redis 配置：multi.enable 关闭后，留在配置里的 layers 不再生效
    $sess = \App\Service\Account\SessionService::class;
    $layer = array('host' => 'layer.example', 'port' => 6380, 'db' => 5, 'cachepre' => 'ly_');
    $single = array('host' => 'single.example', 'port' => 6379, 'db' => 1, 'cachepre' => 'rd_');
    $layers = array(array('driver' => 'static'), array('driver' => 'redis', 'config' => $layer));
    $bkConf = App::get('conf');
    try {
        foreach (array(true, 1, '1', false, 0, '0', '', null) as $enable) {
            $on = !empty($enable);
            $multi = array('multi' => array('enable' => $enable, 'layers' => $layers));
            foreach (array(
                array(array('type' => 'redis', 'redis' => $single) + $multi, $on ? $layer : $single, $on ? 'ly_sess_' : 'rd_sess_'),
                array(array('type' => 'apcu', 'apcu' => array('cachepre' => 'ap_')) + $multi, $on ? $layer : array(), $on ? 'ly_sess_' : 'ck_sess_'),
            ) as list($cache, $want, $pre)) {
                App::set('conf', array('cookie_pre' => 'ck_', 'cache' => $cache));
                propAssert($sess::redisConfig() === $want && $sess::redisKeyPrefix() === $pre, 'sessions use ' . json_encode($sess::redisConfig()) . ' with the prefix ' . $sess::redisKeyPrefix() . ' for ' . json_encode($cache));
            }
        }
        App::set('conf', array('cache' => array('redis' => $single, 'multi' => array('enable' => true, 'layers' => array(array('driver' => 'static'))))));
        propAssert($sess::redisConfig() === $single, 'layers without redis no longer fall back to cache.redis');
    } finally {
        App::set('conf', $bkConf);
    }

    // 4. 插件的服务端模板源：四份 Web 服务器配置都拦下 template、hook、overwrite、view/html，与 static_path_is_blocked() 一致；player/ 等公开目录照常放行
    $nginx = static function (string $file): \Closure {
        $conf = (string)preg_replace('/^\s*#.*$/m', '', (string)file_get_contents(APP_PATH . $file));
        $locations = array(); // 顶层 location：[修饰符, 模式, 是否 deny all]
        for ($at = 0; preg_match('/^[ \t]*location\s+(?:(=|~\*?|\^~)\s+)?(\S+)\s*\{/m', $conf, $m, PREG_OFFSET_CAPTURE, $at) === 1; $at = $i) {
            $start = $m[0][1] + strlen($m[0][0]);
            for ($i = $start, $depth = 1, $n = strlen($conf); $i < $n && $depth > 0; $i++) {
                if ($conf[$i] === '{') $depth++;
                elseif ($conf[$i] === '}') $depth--;
            }
            $locations[] = array($m[1][0], $m[2][0], preg_match('/^\s*deny\s+all\s*;/', substr($conf, $start, $i - $start)) === 1);
        }
        propAssert(count($locations) > 10, "{$file}: the location blocks were not found");
        // 与 nginx 的取舍顺序相同：精确匹配、带 ^~ 的最长前缀、按出现顺序的第一条正则、最长前缀
        return static function (string $uri) use ($locations): bool {
            $prefix = array('', '', false);
            foreach ($locations as $loc) {
                if ($loc[0] === '=' && $loc[1] === $uri) return $loc[2];
                if (in_array($loc[0], array('', '^~'), true) && str_starts_with($uri, $loc[1]) && strlen($loc[1]) > strlen($prefix[1])) $prefix = $loc;
            }
            foreach ($prefix[0] === '^~' ? array() : $locations as $loc) {
                if (in_array($loc[0], array('~', '~*'), true) && preg_match('~' . $loc[1] . '~' . ($loc[0] === '~*' ? 'i' : ''), $uri) === 1) return $loc[2];
            }
            return $prefix[2];
        };
    };
    preg_match_all('/^\s*RewriteRule\s+(\S+)\s+-\s+\[F,L,NC\]/m', (string)file_get_contents(APP_PATH . '.htaccess.example'), $forbid);
    $plugin = (string)file_get_contents(APP_PATH . 'plugins/.htaccess');
    propAssert(preg_match('/<If "%\{REQUEST_URI\} =~ m#([^#]+)#i">\s*Require all denied\s*<\/If>/', $plugin, $if) === 1 && preg_match('/^\s*RedirectMatch 404 (\S+)$/m', $plugin, $redirect) === 1, 'plugins/.htaccess lost one of its two rules');
    $deniers = array(
        'docker/nginx.conf' => $nginx('docker/nginx.conf'),
        '.skills/deploy/nginx.conf.example' => $nginx('.skills/deploy/nginx.conf.example'),
        '.htaccess.example' => static fn(string $uri): bool => (bool)array_filter($forbid[1], static fn(string $rule): bool => preg_match('~' . $rule . '~i', ltrim($uri, '/')) === 1),
        'plugins/.htaccess on Apache 2.4' => static fn(string $uri): bool => preg_match('~' . $if[1] . '~i', $uri) === 1,
        'plugins/.htaccess on Apache 2.2' => static fn(string $uri): bool => preg_match('~' . $redirect[1] . '~', $uri) === 1,
        'static_path_is_blocked()' => 'static_path_is_blocked',
    );
    foreach ($deniers as $name => $denied) {
        foreach (array('plugins', 'addons') as $dir) {
            if ($dir === 'addons' && str_starts_with($name, 'plugins/')) continue; // 这份文件只对 plugins/ 生效
            foreach (array('live', 'hook', 'template', 'view', 'my-plugin.2') as $id) {
                foreach (array('template/index.html', 'template/css/a.css', 'hook/index_head.htm', 'overwrite/template/default/html/index.html', 'view/html/list.html', 'HOOK/a.html', 'View/Html/a.html') as $path) {
                    propAssert($denied("/{$dir}/{$id}/{$path}") === true, "{$name} serves /{$dir}/{$id}/{$path}");
                }
                foreach (array('player/player.html', 'player/hook/a.js', 'player/view/html/a.html', 'view/js/a.js', 'view/htmlx/a.css', 'static/template/a.css', 'hooks/a.js', 'icon.png') as $path) {
                    propAssert($denied("/{$dir}/{$id}/{$path}") === false, "{$name} blocks /{$dir}/{$id}/{$path}");
                }
            }
        }
    }

    // 5. 正文里多余的 </div>、</body>、</html>：后文一段不丢，净化结果与没有它们时逐字相同；纯文本不会被包上 <p>
    $clean = static fn(string $s, bool $decode = true): string => \App\Service\Collection\ApiExecutionService::sanitizeImportedArtContent($s, $decode);
    foreach (array(
        '<p>第一段</p></div><p>第二段</p>' => '<p>第一段</p><p>第二段</p>',
        '<p>ok</p></div><script>alert(1)</script><img src=x onerror=alert(1)><p>after</p>' => '<p>ok</p><img src="x"><p>after</p>',
        '<p>一</p></div><div id="__nn_art_root__" class="k"><p>二</p></div>' => '<p>一</p><div class="k"><p>二</p></div>',
        '甲</div>乙<b>丙</b>丁' => '甲乙<b>丙</b>丁',
        '纯文本，没有标签' => '纯文本，没有标签',
        '文字<b>粗体</b>文字' => '文字<b>粗体</b>文字',
        // 整页 HTML 的 <head>、<title> 连同里面的标签都不进正文；缺 </head> 时 libxml2 会把 <article> 留在 head 里，它仍是正文
        '<html><head><meta charset=utf-8><title>Site - News</title><script>alert(1)</script></head><body><article><p>Real body</p></article></body></html>' => '<article><p>Real body</p></article>',
        '<p>a</p></div></body></html><head><title>LeakTitle</title></head><p>b</p>' => '<p>a</p><p>b</p>',
        '<p>a</p></div></body></html><head><title>LeakTitle</title><article><p>b</p></article>' => '<p>a</p><article><p>b</p></article>',
        '<title><b>bold</b><img src=x onerror=x></title><p>body</p>' => '<p>body</p>',
    ) as $in => $want) {
        propAssert($clean($in) === $want && $clean($want, false) === $want, "{$in} became " . $clean($in));
    }
    $strays = array('</div>', '</DIV >', '</div></div>', '</body>', '</html>', '</div></body></html>');
    foreach (array(
        '<script>alert(1)</script>', '<svg onload=alert(1)></svg>', '<style>*{}</style>', '<iframe src="//evil.example"></iframe>', '<form action="//evil.example"><input name=a></form>',
        '<img src=x onerror=alert(1)>', '<img src="javascript:alert(1)">', '<a href="javascript:alert(1)">x</a>', '<a href="&amp;#106;avascript:alert(1)">x</a>', '<a href="//evil.example" target="_blank">x</a>',
        '<p onclick="alert(1)" style="background:url(javascript:alert(1))" id="location">x</p>', '<div id="__nn_art_root__" onmouseover=alert(1)>x</div>', '<marquee onstart=alert(1)>x</marquee>',
        str_repeat('<div>', 60) . '深' . str_repeat('</div>', 60),
    ) as $bad) {
        foreach ($strays as $stray) {
            $out = $clean("<p>ok</p>{$stray}{$bad}<p>after</p>");
            propAssert($out === '<p>ok</p>' . $clean("{$bad}<p>after</p>") && str_ends_with($out, '<p>after</p>'), "{$bad} is cleaned differently after {$stray}: {$out}");
            propAssert(!preg_match('/<(?:script|svg|style|iframe|form|input|marquee)|\bon\w+\s*=|javascript:|\sid=/i', $out), "{$bad} still runs after {$stray}: {$out}");
        }
    }
    for ($i = 0; $i < 60; $i++) {
        list($in, $want) = array('', '');
        for ($k = $r->range(2, 8); $k > 0; $k--) {
            $p = '<p>' . $r->utf8Chunks(1, 3, array('星际', '穿越', 'abc', '&amp;', '&lt;b&gt;')) . $k . '</p>';
            $in .= $p . ($r->bool() ? $r->pick($strays) : '');
            $want .= $p;
        }
        propAssert($clean($in, false) === $want, "{$in} became " . $clean($in, false));
    }

    // 6. 重定向：只有查询串时沿用来源的完整路径；非 HTTP 协议原样返回，由出站校验直接拒绝，不会拼成来源站内的地址
    foreach (array(
        array('https://api.example.com/api.php?ac=list', '?ac=detail', 'https://api.example.com/api.php?ac=detail'),
        array('https://api.example.com/api.php?ac=list', '?ac=detail&pg=2', 'https://api.example.com/api.php?ac=detail&pg=2'),
        array('https://site.example', '?a=1', 'https://site.example/?a=1'),
        array('https://site.example?x=1', '?a=1', 'https://site.example/?a=1'),
        array('https://site.example/a/b.html', 'c.php?u=ftp://x.example/y', 'https://site.example/a/c.php?u=ftp://x.example/y'), // 协议只出现在查询串里，仍是相对地址
        array('https://site.example/a/b.html', '/c?t=12:30', 'https://site.example/c?t=12:30'),
    ) as list($base, $to, $want)) {
        propAssert(http_url_resolve($base, $to) === $want, "{$to} redirected from {$base} became " . http_url_resolve($base, $to));
    }
    for ($i = 0; $i < 50; $i++) {
        $base = $r->pick(array('http', 'https')) . '://' . $r->str(3, 8, 'abcdef') . '.example' . $r->pick(array('', ':8080')) . $r->pick(array('/', '/api.php', '/a/b/', '/inc/api.php'));
        $to = '?' . $r->str(0, 16, 'ab=&/:?.2');
        propAssert(http_url_resolve($base . $r->pick(array('', '?ac=list', '?u=/x/y')), $to) === $base . $to, "{$to} redirected from {$base} became " . http_url_resolve($base, $to));
    }
    foreach (array('ftp://other.example/x', 'file:///etc/passwd', 'FILE:///etc/passwd', 'gopher://127.0.0.1:6379/_x', 'dict://127.0.0.1:11211/stat', 'php://filter/resource=x', 'javascript:alert(1)', 'data:text/html,x') as $to) {
        $next = http_url_resolve('https://8.8.8.8/a/b.php?x=1', $to); // 来源本身可以出站，拼错的结果会通过校验
        propAssert($next === $to && outbound_url_safe($next) === false, "a redirect to {$to} became {$next}");
    }

    // 7. CSV 导出：PHP 8.4 起 fputcsv() 不写明 $escape 就报弃用，每写一行报一次。core/、route/ 里的调用都写满五个参数；
    //    真实导出在 E_ALL 加 display_errors 下逐字节相符，没有提示混进文件，反斜杠后面的引号也照样双写
    $calls = 0;
    foreach (array('core', 'route') as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_PATH . $dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') continue;
            $code = php_strip_whitespace((string)$file); // 去掉注释，跨行的调用并成一行
            $calls += $n = substr_count(strtolower($code), 'fputcsv');
            propAssert($n === preg_match_all('/\bfputcsv\s*\((?:[^()]|(\((?:[^()]|(?1))*\)))*,\s*\',\',\s*\'"\',\s*\'\'\)/i', $code), substr((string)$file, strlen(APP_PATH)) . ' calls fputcsv() without an explicit escape character');
        }
    }
    propAssert($calls > 0, 'no fputcsv() call was found, update this test');
    foreach (array(
        "名称,前后值\n" . 'a,"{""name"":""甲\""乙, 丙""}"' . "\n" => array(array('名称' => 'a', '前后值' => '{"name":"甲\"乙, 丙"}')),
        "动作,结果,VID,CID,名称,差异字段,更新范围,前后值,导入时间\n" => array(),
    ) as $want => $rows) {
        list($csv) = $runChildPhp('$rows = ' . var_export($rows, true) . ';' . <<<'PHP'
function db_find_table($table) { return true; }
class Items {
    public static function filterResult(...$args) { return array(); }
    public static function exportRows($items) { return $GLOBALS['rows']; }
}
class_alias('Items', 'App\Service\Collection\ApiBatchItemService');
register_shutdown_function(static function () { echo json_encode(array(ob_get_clean())); });
ob_start();
ob_start(); // 导出时会先关掉一层缓冲
\App\Service\Collection\ApiBatchService::exportCsv(1, array());
PHP, sys_get_temp_dir());
        propAssert($csv === "\xEF\xBB\xBF" . $want, "the batch export wrote {$csv}");
    }
});

// =========================================================================
// P95: 列表页的登录入口与上级分类、播放器选集不依赖外部库、分页不超过 listsize、选集筛选与分组、旧主题缺失、分类成环、没有 User-Agent、调试与致命日志不带口令、PHP_VALUE 与镜像键守卫
// =========================================================================
runProperty('P95', 'List page variables, vanilla episode panel, capped pagination, episode filters, theme switch, category cycles, missing User-Agent, log redaction, PHP_VALUE and mirror keys', 1, static function (PropRng $r, int $t) use ($runChildPhp) {
    // 返回 [退出码, 输出]：致命错误和守卫不通过时退出码都不是 0
    $php = static function (string ...$args): array {
        $proc = proc_open(array_merge(array(PHP_BINARY), $args), array(1 => array('pipe', 'w'), 2 => array('redirect', 1)), $pipes);
        propAssert(is_resource($proc), 'cannot start a child PHP process');
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return array(proc_close($proc), $out);
    };
    // JS 函数体（用到的几个函数里，字符串不含花括号）
    $fn = static fn(string $js, string $name): string => preg_match('/\bfunction ' . $name . '\([^)]*\)\s*(\{(?:[^{}]++|(?1))*+\})/', $js, $m) === 1 ? $m[1] : '';
    $themeJs = static function (int $n): string { // 商店主题不随公开仓库分发，没有时返回空串
        $file = APP_PATH . "template/niuniucms_template{$n}/js/theme.js";
        return is_file($file) ? (string)file_get_contents($file) : '';
    };
    $site = sys_get_temp_dir() . '/p95_' . getmypid() . '_' . bin2hex(random_bytes(4));
    mkdir($site, 0755);
    try {
        // 1、6. 列表页与频道页的模板在 route_list_page() 的作用域里渲染：模板读到的变量，要么由它导入或赋值，要么来自循环，要么先用 isset/empty 判断
        $misc = (string)file_get_contents(APP_PATH . 'core/func/misc.php');
        $at = (int)strpos($misc, 'function route_list_page(');
        preg_match_all('/\$(\w+)/', substr($misc, $at, (int)strpos($misc, "\n}\n", $at) - $at), $m);
        $known = array_flip($m[1]) + array('videolist' => 1, 'artlist' => 1);
        foreach (glob(APP_PATH . 'template/*/html/list.html') as $list) {
            foreach (array('list', 'category', 'art_list', 'art_category') as $view) {
                $html = '';
                for ($seen = array(), $queue = array($view . '.html'); $queue;) {
                    $file = array_shift($queue);
                    if (isset($seen[$file]) || !is_file(dirname($list) . '/' . $file)) continue;
                    $seen[$file] = true;
                    $html .= $part = (string)file_get_contents(dirname($list) . '/' . $file);
                    preg_match_all('/\{inc:([^}]+)\}/', $part, $m);
                    $queue = array_merge($queue, array_map('trim', $m[1]));
                }
                preg_match_all('/\{loop:\s*\S+\s+\$(\w+)(?:\s+\$(\w+))?/', $html, $m);
                $loop = array_flip(array_merge($m[1], $m[2]));
                preg_match_all('/\{[^{}\n]*\}/', $html, $m);
                preg_match_all('/\$(\w+)/', implode(' ', $m[0]), $m);
                foreach (array_diff_key(array_flip($m[1]), $known, $loop) as $name => $_) {
                    propAssert(preg_match('/(?:isset|empty)\(\$' . $name . '\b/', $html) === 1, basename(dirname($list, 2)) . "/{$view}.html reads \${$name}, which route_list_page() never sets");
                }
            }
        }
        $got = $runChildPhp(<<<'PHP'
class Seo { public static function apply(...$a) {} public static function canonicalUrl($u) { return $u; } }
class_alias('Seo', 'App\Service\Front\SeoService');
function view_load($view, $cid) { return $view; }
function _file($view) { return $GLOBALS['site'] . '/view.php'; }
file_put_contents($site . '/view.php', '<?php $GLOBALS["got"][] = array($user_login, $user_index, $user_create, $type_parent);');
list($user_login, $user_index, $user_create, $got) = array('login', 'index', 'create', array());
$conf = array('sitename' => 's', 'seo' => array('list' => array(), 'art_list' => array()));
foreach (array(
    array('vod', array('cup' => 3), array('cup' => 3, 'type_parent' => 9)),
    array('vod', array('cup' => 3), array()),
    array('vod', array('cup' => '0'), array('cup' => '0')),
    array('vod', array(), array()),
    array('art', array('cup' => 3), array('cup' => '4')),
) as list($type, $cate, $extra)) route_list_page($type, 7, $cate + array('name' => 'n', 'url' => 'u'), 0, 1, 20, 'p-{page}', array(), $conf, $extra);
echo json_encode($got);
PHP, $site);
        propAssert($got === array_map(static fn(int $parent): array => array('login', 'index', 'create', $parent), array(9, 3, 7, 7, 4)), 'the list page template got ' . json_encode($got));

        // 2. 播放器选集面板：主题可能没有加载 jQuery，或用 defer 加载；集名来自采集数据，只当纯文本写入
        $js = (string)preg_replace('#^\s*//.*$|\s//\s.*$#m', '', (string)file_get_contents(APP_PATH . 'static/js/danmu-player.js'));
        propAssert(!preg_match('/(?<![\w$\\\\])\$(?=[\w(.\[])|\bjQuery\b/', $js, $m), 'danmu-player.js still uses ' . ($m[0] ?? '') . ' (jQuery)');
        propAssert(preg_match_all('/addEventListener\(\'click\', function \((?:e)?\) \{(?:\s*e\.stopPropagation\(\);)?\s*showEpisodePanel\(\);/', $js) === 2 && str_contains($js, "closeBtn.addEventListener('click', hideEpisodePanel);"), 'the episode button or the close button lost its handler');
        propAssert(str_contains($fn($js, 'loadEpisodes'), 'episodeBtn.textContent = episode.name;') && str_contains($fn($js, 'loadEpisodes'), 'switchEpisode(episodeId);'), 'the episode list no longer writes names as plain text');
        propAssert(!preg_match('/innerHTML|insertAdjacentHTML/', $fn($js, 'loadEpisodes') . $fn($js, 'showEpisodePanel')) && str_contains($fn($js, 'switchEpisode'), 'hideEpisodePanel();'), 'the episode panel builds HTML from strings or stays open after switching');

        // 3. 分页：排行页与筛选页的条数超过 listsize 上限时，不列出点开就是 404 或被 302 回来的页码；筛选页显示的结果数仍是真实值
        $bad = $runChildPhp(<<<'PHP'
class Stub {
    public static function __callStatic($name, $args) {
        if (str_starts_with($name, 'rank')) return array('total' => $GLOBALS['total'], 'items' => array());
        if (str_starts_with($name, 'count')) return (int)$GLOBALS['total'];
        $fixed = array('read' => $GLOBALS['cate'], 'categoryIds' => $GLOBALS['visible'], 'videoStatuses' => array(0), 'videoStatusSql' => '1', 'fingerprint' => (string)$GLOBALS['total'], 'vod' => new self);
        return $fixed[$name] ?? array();
    }
    public function __call($name, $args) {
        if ('qi' === $name) return '`' . (string)($args[0] ?? '') . '`';
        return $name === 'sql_find' ? array(array('area' => '美国', 'lang' => '英语', 'year' => '2024', 'n' => $GLOBALS['total'])) : array();
    }
}
foreach (array('Content\QueryService', 'Content\ContentVisibilityService', 'Content\CateService', 'Content\ArtService', 'Content\VideoService', 'Front\AdService') as $c) class_alias('Stub', 'App\Service\\' . $c);
class_alias('Stub', 'App\Repository\RepositoryFactory');
class Lists extends \App\Service\Front\ListService { public static function vod(...$a) { return self::buildVod(...$a); } }
$bad = array();
$_SERVER['db'] = new Stub;
$visible = array(1);
foreach (array(0, 1, 40, 1000, 1001, 5000, '5000') as $total) {
    foreach (array(50, '50', 3, 0, null) as $listsize) {
        $pages = max(1, (int)($listsize ?? 50));
        $conf = array('pagesize' => '20', 'url_rewrite_on' => 0, 'route' => array('type' => 'types')) + ($listsize === null ? array() : array('listsize' => $listsize));
        $_SERVER['conf'] = $conf;
        foreach (array(0, 1) as $model) {
            $cate = array('cid' => 1, 'cup' => 0, 'model' => $model, 'category' => 1, 'name' => 'c', 'alias' => '');
            foreach (array('hits', 'hits_day', 'hits_week', 'hits_month') as $hit) {
                foreach (array('ListService', 'CategoryService') as $svc) {
                    if ($svc === 'CategoryService' && $hit === 'hits') continue; // 总点击榜按分类计数封顶，不走排行总数
                    foreach (array(1, $pages, $pages + 1) as $page) {
                        $res = $svc === 'ListService'
                            ? \App\Service\Front\ListService::build(1, $page, $hit, $conf, array(1 => $cate), array(), 'lists', array(), array(), array())
                            : \App\Service\Front\CategoryService::build(1, $page, $hit, $conf, array(1 => $cate), array(), 'cates');
                        $want = min((int)$total, 20 * $pages);
                        $ok = $page > 1 && $page > ceil($want / 20) ? ($res['reason'] ?? '') === 'page_not_found' : ($res['num'] ?? null) === $want;
                        if (!$ok) $bad[] = array($svc, $model, $hit, $page, $total, $listsize, $res['num'] ?? $res['reason']);
                    }
                }
            }
        }
        if (!$listsize) continue;
        $last = max(1, min($pages, (int)ceil($total / 20)));
        foreach (array_unique(array(1, (int)ceil($last / 2), $last)) as $page) {
            $res = \App\Service\Front\TypeService::build('1', $page, 1, $conf, array(1 => $cate), array(), array(), array());
            preg_match_all('/-(\d+)\.html"/', $res['index_page'], $m);
            $max = $m[1] ? max(array_map('intval', $m[1])) : 1;
            if ($res['num'] !== (int)$total || $res['totalpage'] !== $last || $max !== ($page < $last ? $last : max(1, $last - 1))) $bad[] = array('TypeService', $page, $total, $listsize, $res['num'], $max);
        }
    }
}
// 6. 视频列表页给模板的上级分类：有上级用上级，没有就是自己；分类不可见时也一样
foreach (array(8 => 8, 0 => 1) as $cup => $want) {
    foreach (array(array(1), array()) as $visible) {
        $extra = Lists::vod(1, 1, '', 20, array('cup' => $cup), $conf + array('listsize' => 50), 'lists', array(), array(), array(), null, $cup)['extra'];
        if (($extra['type_parent'] ?? null) !== $want) $bad[] = array('type_parent', $cup, $visible, $extra['type_parent'] ?? null);
    }
}
echo json_encode($bad);
PHP, $site);
        propAssert($bad === array(), 'pagination or the parent category is wrong: ' . json_encode(array_slice($bad, 0, 5), JSON_UNESCAPED_UNICODE));

        // 4. 主题 1、10 用 is-hidden 收起其它分组：筛选命中的剧集要去掉它，清空后按快照还原
        foreach (array(1 => array('initEpisodeQuickFilter'), 10 => array('initEpisodeQuickFilter', 'initDetailEpisodeFilter')) as $n => $filters) {
            if (($js = $themeJs($n)) === '') continue;
            propAssert(str_contains($js, "el.classList.toggle('is-hidden', idx < start || idx >= end);"), "template{$n} no longer hides episode groups through is-hidden, update this test");
            foreach ($filters as $name) {
                $body = $fn($js, $name);
                propAssert(str_contains($body, "el.dataset.nnPreIh = el.classList.contains('is-hidden') ? '1' : '0';") && str_contains($body, "'-ep-filter-miss', 'is-group-hidden', 'is-hidden');")
                    && str_contains($body, "el.classList.toggle('is-hidden', el.dataset.nnPreIh === '1');"), "template{$n} {$name}() leaves a matched episode of another group invisible");
            }
        }
        // 5. 主题 5 翻分组只切换 hidden，剧集始终留在页面里；详情页的正倒序按钮在选集面板外面，筛选框也要能找到它
        if (($js = $themeJs(5)) !== '') {
            foreach (array('renderPanelGroup' => 'state.grid', 'renderGroup' => 'epList') as $name => $grid) {
                propAssert(preg_match('/ordered\.forEach\(function \(el, k\) \{\s*el\.hidden = \(k < start \|\| k >= end\);\s*' . preg_quote($grid, '/') . '\.appendChild\(el\);\s*\}\);/', $fn($js, $name)) === 1
                    && !str_contains($fn($js, $name), 'innerHTML'), "template5 {$name}() takes the episodes of other groups out of the page");
            }
            propAssert(preg_match('/^\[hidden\] \{\s*display: none !important;/m', (string)file_get_contents(APP_PATH . 'template/niuniucms_template5/css/theme.css')) === 1, 'template5 shows hidden episodes, .t5-ep-item sets its own display');
        }
        foreach (array(5 => 'data-t5-detail-reverse', 10 => 'data-t10-detail-sort') as $n => $attr) {
            if (($js = $themeJs($n)) === '') continue;
            propAssert(preg_match('/\|\| document\.querySelector\(\'[^\']*\[' . $attr . '\]\'\);/', $fn($js, 'initDetailEpisodeFilter')) === 1
                && preg_match('/<button[^>]* ' . $attr . '\b/', (string)file_get_contents(APP_PATH . "template/niuniucms_template{$n}/html/video.html")) === 1, "template{$n} sorts the detail page while the filter still holds the old order");
        }

        // 7. 换主题：旧主题的目录没了、坏了或不在模板目录之下，都跳过它并记一条日志（DEBUG=0 也要写），新主题照常启用；旧主题完好时仍先卸载
        $got = $runChildPhp(<<<'PHP'
eval('namespace App\Service\System; function message($code, $msg = "", $extra = array()) { throw new \RuntimeException("message " . $code); }');
class Quiet { public static function __callStatic($name, $args) {} }
class_alias('Quiet', 'App\Service\System\AddonService');
function setting_set($k, $v) { $GLOBALS['saved'] = $v['theme']; return true; }
$_SERVER['conf'] = array('cache_path' => $site . '/cache/', 'log_path' => $site . '/log/');
$put = static function (string $dir, string $json): void { is_dir($dir) || mkdir($dir, 0755, true); file_put_contents($dir . '/conf.json', $json); };
$on = static fn(string $dir) => json_decode((string)file_get_contents($dir . '/conf.json'), true)['installed'];
$tpl = $site . '/template';
$put($site . '/outside', '{"installed":1}');
$put($tpl, '{"installed":1}');
$put($tpl . '/broken', '{');
mkdir($tpl . '/bare');
symlink($site . '/outside', $tpl . '/linked');
symlink($tpl, $tpl . '/self');
$out = array();
foreach (array('gone', 'bare', 'broken', 'linked', 'self', '../outside', 'old/../old', 'old') as $prev) {
    $put($tpl . '/old', '{"installed":1}');
    $put($tpl . '/fresh', '{"installed":0}');
    $saved = null;
    $config = array('theme' => $prev);
    try { $ok = \App\Service\System\TemplateService::install('fresh'); } catch (\RuntimeException $e) { $ok = $e->getMessage(); }
    $out[$prev] = array($ok, $saved, $on($tpl . '/fresh'), $on($tpl . '/old'), $on($site . '/outside'), $on($tpl));
}
unlink($tpl . '/linked');
unlink($tpl . '/self');
preg_match_all('/skipped missing previous theme: (\S+)/', (string)file_get_contents(glob($site . '/log/*/warning.php')[0] ?? '/dev/null'), $m);
echo json_encode(array($out, $m[1]));
PHP, $site);
        $skipped = array('gone', 'bare', 'broken', 'linked', 'self', '../outside', 'old/../old');
        propAssert($got[0] === array_fill_keys($skipped, array(true, 'fresh', 1, 1, 1, 1)) + array('old' => array(true, 'fresh', 1, 0, 1, 1)), 'switching away from a missing theme gave ' . json_encode($got[0]));
        propAssert($got[1] === $skipped, 'the skipped themes were not logged: ' . json_encode($got[1]));

        // 8. 分类的上级不能是单页、自己或自己的下级。预期结果从上级往根走一遍得出，与被测代码的查法无关
        $bad = $runChildPhp(<<<'PHP'
eval('namespace App\Service\Admin;
    function message($code, $msg = "", $extra = array()) { throw new \RuntimeException((string)$code); }
    function admin_bull_token_guard(...$args) { return "next"; }');
$_SERVER['conf'] = $conf = array('cache' => array('enable' => 1));
require $root . '/core/admin/admin.func.php';
function cache_remember($key, $ttl, $load) { return $GLOBALS['catelist']; }
function cache_get($key) { return array(); }
$ups = array(1 => 0, 2 => 1, 3 => 2, 4 => 3, 5 => 2, 6 => 0, 7 => 6, 8 => 0); // 8 是单页
foreach ($ups as $cid => $cup) $catelist[$cid] = array('cid' => $cid, 'cup' => $cup, 'category' => $cid === 8 ? 2 : (int)($cup === 0), 'alias' => '', 'name' => 'c' . $cid);
$payload = new ReflectionMethod('App\Service\Admin\CategoryManageService', 'adminPayload');
if (PHP_VERSION_ID < 80100) $payload->setAccessible(true);
$bad = array();
foreach (array_merge(array(0), array_keys($ups)) as $cur) {
    foreach (array_merge(array_keys($ups), array(9)) as $parent) {
        $want = $parent === 9 ? '-1' : ($parent === 8 ? '1' : $parent);
        for ($up = $parent; $cur > 0 && $up > 0 && isset($ups[$up]); $up = $ups[$up]) if ($up === $cur) $want = '1';
        $_REQUEST = array('name' => 'n', 'category' => (string)$parent, 'cate_type' => '1');
        try { $res = $payload->invoke(null, 1, $cur)['cup']; } catch (\RuntimeException $e) { $res = $e->getMessage(); }
        if ($res !== $want) $bad[] = "{$cur} under {$parent} gave " . json_encode($res);
    }
}
echo json_encode($bad);
PHP, $site);
        propAssert($bad === array(), 'category parents: ' . implode('; ', $bad));

        // 9. 请求没有 User-Agent：签发和校验登录令牌都不报弃用（子进程开着 E_ALL 和 display_errors，多一行输出就会失败）
        $got = $runChildPhp(<<<'PHP'
$_SERVER['conf'] = $conf = array('auth_key' => str_repeat('k', 32), 'cookie_pre' => 'ck_');
require_once $root . '/core/lib/encrypt.php';
require $root . '/core/admin/admin.func.php';
function user_read($uid) { return array('uid' => $uid, 'password' => 'hash'); }
function cache_get($key) { return 'g'; }
class Users { public static function read($uid) { return user_read($uid); } }
class_alias('Users', 'App\Service\Account\UserService');
unset($_SERVER['HTTP_USER_AGENT']);
$_SERVER['time'] = $time = time();
$useragent = null;
admin_token_check();
admin_token_set(1);
$fields = explode("\t", (string)xn_decrypt(\App\Service\Account\UserAuthService::tokenGen(1), md5(xn_key())));
echo json_encode(array($_REQUEST[1] ?? '', $fields[4] ?? ''));
PHP, $site);
        propAssert($got === array('login', md5('')), 'tokens without a User-Agent: ' . json_encode($got));

        // 10. PHP 8.0 的反射默认读不到私有成员：每个反射对象都先放开权限（8.5 起调用 setAccessible() 会报弃用，所以要带版本判断）
        preg_match_all('/^[^\n\'"]*\$(\w+) = new \\\\?Reflection(?:Property|Method)\([^\n]*\n([^\n]*)/m', (string)file_get_contents(__FILE__), $m, PREG_SET_ORDER);
        propAssert(count($m) > 10 && in_array('rp', array_column($m, 1), true), 'the reflection scan found nothing, update this test');
        foreach ($m as $use) propAssert(str_contains($use[2], 'PHP_VERSION_ID < 80100') && str_contains($use[2], '$' . $use[1] . '->setAccessible(true)'), "\${$use[1]} fails on PHP 8.0: " . trim($use[0]));

        // 11. 用真实的 core/core.php 启动：只有 DEBUG=1 把异常回显给访客；2 只写日志，日志里没有实参；@ 压制的错误不记录，但仍能用 error_get_last() 取到
        file_put_contents($site . '/debug.php', <<<'PHP'
<?php
list(, $root, $site, $debug) = $argv;
define('DEBUG', (int)$debug);
define('APP_PATH', $site . '/');
define('CORE_PATH', $root . '/core/');
spl_autoload_register(static function (string $class) use ($root): void { // core.php 只在 APP_PATH 下找类
    $f = $root . '/core/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (str_starts_with($class, 'App\\') && is_file($f)) require_once $f;
});
unset($_SERVER['HTTP_USER_AGENT'], $_SERVER['SHELL']);
$_SERVER = array('REMOTE_ADDR' => '203.0.113.9', 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'GET') + $_SERVER; // 有来访地址，按网页请求处理
$conf = array('db' => array(), 'cache' => array(), 'cache_path' => $site . '/cache/', 'log_path' => $site . '/log' . $debug . '/', 'auth_key' => 'k', 'cookie_pre' => 'ck_');
require $root . '/core/core.php';
function quiet($password) { return @file_get_contents('/no/such/quiet'); }
function loud($password) { return file_get_contents('/no/such/loud'); }
function boom($password) { throw new RuntimeException('it broke'); }
ob_start();
quiet('s3cret-quiet');
$last = error_get_last()['message'] ?? '';
loud('s3cret-loud');
try { boom('s3cret-boom'); } catch (Throwable $e) { exception_handler($e); }
$page = (string)ob_get_clean();
$log = implode('', array_map('file_get_contents', glob($site . '/log' . $debug . '/*/*.php')));
echo json_encode(array('page' => $page, 'last' => $last, 'log' => $log, 'ua' => array($useragent, App::get('useragent')), 'display' => ini_get('display_errors')));
PHP);
        foreach (array(0, 1, 2) as $debug) {
            list($exit, $out) = $php('-d', 'zend.exception_ignore_args=0', '-d', 'log_errors=0', $site . '/debug.php', rtrim(APP_PATH, '/\\'), $site, (string)$debug);
            $got = json_decode($out, true);
            propAssert($exit === 0 && is_array($got), "DEBUG={$debug} did not start: " . substr($out, 0, 600));
            propAssert($got['ua'] === array('', '') && $got['display'] === ($debug === 1 ? '1' : '0'), "DEBUG={$debug}: User-Agent or display_errors is wrong: " . json_encode(array($got['ua'], $got['display'])));
            propAssert(str_contains($got['page'], 'it broke') === ($debug === 1) && ($debug === 1 || !preg_match('/RuntimeException|#0 |\.php/', $got['page'])), "DEBUG={$debug} shows visitors: " . $got['page']);
            propAssert(str_contains($got['last'], '/no/such/quiet') && !str_contains($got['log'], '/no/such/quiet'), "DEBUG={$debug} logs an error silenced with @, or hides it from error_get_last()");
            propAssert(!str_contains($got['log'], 's3cret'), "DEBUG={$debug} writes call arguments to the log: " . $got['log']);
            propAssert($debug === 0 ? $got['log'] === '' : (str_contains($got['log'], '/no/such/loud') && preg_match('/\bloud\(\)/', $got['log']) === 1), "DEBUG={$debug} logged: " . $got['log']);
            propAssert(str_contains($got['log'], 'it broke') === ($debug === 2), "DEBUG={$debug} logs exceptions wrongly: " . $got['log']);
        }

        // 12. 会话 ID 只以摘要进日志，日志服务另有一道 sid 掩码
        $sid = $r->str(32, 32, '0123456789abcdef');
        $got = $runChildPhp('$sid = ' . var_export($sid, true) . ';' . <<<'PHP'
class Repo { public static function table(...$a) { return new self; } public function __call($name, $args) { return array(); } }
class_alias('Repo', 'App\Repository\RepositoryFactory');
$_SERVER['conf'] = array('log_path' => $site . '/sess/');
\App\Service\Account\SessionService::putData($sid, 'data', 1);
\App\Service\Account\SessionService::logWriteFailure($sid, array('url' => 32), false);
echo json_encode(array((string)file_get_contents(glob($site . '/sess/*/session_write_error.php')[0])));
PHP, $site);
        $hash = 'sid_hash=' . substr(hash('sha256', $sid), 0, 12);
        propAssert(!str_contains($got[0], $sid) && substr_count($got[0], $hash) === 2, 'the session log says ' . $got[0]);
        $calls = 0;
        foreach (glob(APP_PATH . 'core/app/Service/Account/{,Handler/}*.php', GLOB_BRACE) as $file) {
            $code = (string)file_get_contents($file);
            $calls += substr_count($code, "sid_hash=' . substr(hash('sha256', (string)");
            propAssert(!preg_match('/\bsid=\'\s*\.\s*\$/', $code), basename($file) . ' logs a live session ID');
        }
        propAssert($calls === 3, "{$calls} session log lines carry a digest, expected 3");
        $mask = array(\App\Service\System\LoggerService::class, 'maskSecrets');
        foreach (array("sid={$sid}", "x sid: {$sid} y", "SID = {$sid}", "/?a=1&sid={$sid}") as $line) propAssert(!str_contains($mask($line), $sid) && str_contains($mask($line), '***'), "{$line} is logged as " . $mask($line));
        foreach (array($hash, 'vsid=5', 'inside=5', 'reside: 7') as $line) propAssert($mask($line) === $line, "{$line} is logged as " . $mask($line));

        // index.php 的致命错误日志：不论日志服务是否已加载，地址和错误信息里的令牌、口令都不落盘，目录对其他用户不可读
        copy(APP_PATH . 'index.php', $site . '/index.php');
        mkdir($site . '/core/func', 0755, true);
        file_put_contents($site . '/core/func/static.php', '<?php throw new RuntimeException("login failed password=s3cret-1 token: s3cret-2 \"secret\":\"s3cret-3\" at Token::check()");');
        $uri = '/?0=user&safe_token=s3cret-a&token=s3cret-b&user[password]=s3cret-c&u%5Bpasswd%5D=s3cret-d&auth_key=s3cret-e&secret=s3cret-f&sid=s3cret-g&nn_sid=s3cret-h&back=%2Fin%3Ftoken%3Ds3cret-i&page=3&keyword=abc';
        file_put_contents($site . '/fatal.php', '<?php $_SERVER["REQUEST_URI"] = ' . var_export($uri, true) . '; include __DIR__ . "/index.php";');
        foreach (array('', 'require ' . var_export(APP_PATH . 'core/app/Service/System/LoggerService.php', true) . ';') as $load) {
            file_put_contents($site . '/core/paths.php', '<?php ' . $load);
            rmdir_recusive($site . '/runtime');
            list($exit, $out) = $php('-d', 'display_errors=0', '-d', 'log_errors=0', $site . '/fatal.php');
            $file = glob($site . '/runtime/log/*/php_fatal.php')[0] ?? '';
            $log = $file === '' ? '' : (string)file_get_contents($file);
            propAssert($exit === 255 && $out === '' && str_contains($log, 'login failed'), "index.php did not log the fatal error ({$exit}): {$out}{$log}");
            propAssert(!str_contains($log, 's3cret') && str_contains($log, 'safe_token=***') && str_contains($log, 'password=***'), 'index.php logs secrets: ' . $log);
            // 日志服务的规则会把第一个敏感参数之后的地址一并遮掉；只用内联规则时，无关的参数要留下来供排障
            propAssert($load !== '' || (str_contains($log, '&page=3&keyword=abc') && str_contains($log, 'Token::check()')), 'index.php hides more than the secrets: ' . $log);
            clearstatcache();
            propAssert((fileperms(dirname($file)) & 0777) === (0750 & ~umask()), 'the fatal log directory is ' . decoct(fileperms(dirname($file)) & 0777));
        }

        // 13. nginx 把 "\n" 展开成换行后交给 PHP，PHP 按 ini 解析：每一项都要生效
        $count = 0;
        foreach (array('docker/nginx.conf', '.skills/deploy/nginx.conf.example') as $file) {
            preg_match_all('/^\s*fastcgi_param\s+PHP_(?:ADMIN_)?VALUE\s+"([^"]*)"\s*;/m', (string)file_get_contents(APP_PATH . $file), $m);
            foreach ($m[1] as $value) {
                $count++;
                $ini = @parse_ini_string(str_replace('\n', "\n", $value) . "\n");
                propAssert($ini === array('upload_max_filesize' => '20M', 'post_max_size' => '24M', 'max_execution_time' => '120'), "{$file}: PHP ignores PHP_VALUE \"{$value}\"");
            }
        }
        propAssert($count === 2, "{$count} PHP_VALUE lines found, update this test");

        // 14. 镜像键守卫：array(...) 与 [...] 两种写法漏键都要报；没有漏键、或直接遍历常量时不报
        mkdir($site . '/guard/tools', 0755, true);
        mkdir($site . '/guard/core', 0755, true);
        copy(APP_PATH . 'tools/code_guard.php', $site . '/guard/tools/code_guard.php');
        foreach (array("array('db', 'conf')", "['db', 'conf']", "[\n    'db',\n    'conf',\n]") as $keys) {
            foreach (array("\$x = array('db');" => 1, "\$x = array('db', 'conf');" => 0, '$x = self::MIRROR_KEYS;' => 0) as $body => $want) {
                file_put_contents($site . '/guard/core/App.php', "<?php\nclass App\n{\n    const MIRROR_KEYS = {$keys};\n    public static function migrateFromServer(): void\n    {\n        {$body}\n    }\n}\n");
                list($exit, $out) = $php($site . '/guard/tools/code_guard.php');
                propAssert($exit === $want && preg_match('/\[' . ($want ? 'FAIL' : 'PASS') . '\] app-mirror-keys-sync\s+count=' . $want . '\b/', $out) === 1 && ($want === 0 || str_contains($out, 'MIRROR_KEYS 中的键: conf')), "the guard judged {$keys} with {$body} wrongly: {$out}");
            }
        }
        propAssert(preg_match('/const MIRROR_KEYS = array\(/', (string)file_get_contents(APP_PATH . 'core/App.php')) === 1, 'core/App.php declares MIRROR_KEYS differently now, update this test');
    } finally {
        rmdir_recusive($site);
    }
});

// 接在 $runChildPhp 引导后面的升级桩（P96、P103）。走真实的 updateDown()：验签、解压、部署都是真的，只有网络、缓存和设置存储是桩
$upgradeBoot = <<<'PHP'
use App\Service\System\CloudOpsService as Cloud;
define('APP_VERSION', '1.0.5');
$kp = sodium_crypto_sign_keypair();
define('NNCMS_STORE_SIGN_PUBKEY', base64_encode(sodium_crypto_sign_publickey($kp)));
$net = array();
// $net：body 包内容，sig 签名，seen 每次下载的时限，during 下载途中执行一次的回调，fail 给出时下载失败
function http_download_to_file($url, $dest, $max = 0, $timeout = 60, $hops = 5, $magic = '', $total = 0) {
    global $net;
    $net['seen'][] = array($timeout, $total, ignore_user_abort(), (int)ini_get('max_execution_time'));
    $during = $net['during'] ?? null;
    $net['during'] = null;
    if ($during) $during();
    if (isset($net['fail'])) return $net['fail'] + array('ok' => false, 'bytes' => 0, 'sha256' => '', 'error' => 'transfer_failed', 'http_code' => 0);
    file_put_contents($dest, $net['body']);
    return array('ok' => true, 'bytes' => strlen($net['body']), 'sha256' => hash('sha256', $net['body']), 'error' => 'ok', 'http_code' => 200, 'store_sig' => '', 'store_manifest_sig' => $net['sig'], 'store_sig_exp' => 0);
}
$cache = $ttl = array();
function cache_get($k) { return $GLOBALS['cache'][$k] ?? null; }
function cache_set($k, $v, $life = 0) { $GLOBALS['cache'][$k] = $v; $GLOBALS['ttl'][$k] = $life; return true; }
function cache_delete($k) { unset($GLOBALS['cache'][$k]); return true; }
function setting_get($k) { return null; }
function setting_set($k, $v) { return true; }
$config = array('version' => '1.0.5');
$setConf = static function (array $more) use ($site): void {
    $GLOBALS['conf'] = $_SERVER['conf'] = $more + array('cache_path' => $site . '/runtime/cache/', 'log_path' => $site . '/runtime/log/', 'cloud_api' => 'https://store.invalid/', 'version' => '1.0.5', 'auth_key' => str_repeat('ab', 32), 'compress' => 0);
    App::set('conf', $_SERVER['conf']);
};

PHP;

// =========================================================================
// P96: 改名入口随事务升级、升级锁与时限、清理清单预检、附件共用文件与上传期间的清理、采集查重与读写分离、未配置播放器的统计与预览、队列让位、详情页在选集面板外面的排序按钮和分段按钮条
// =========================================================================
runProperty('P96', 'Staged admin entry, exclusive upgrade lock, delete preflight, shared attachment files, master-routed import, write notifications, skipped videos, player URL checks, contended tasks and detail controls outside the episode panel', 1, static function (PropRng $r, int $t) use ($runChildPhp, $dbBoot, $upgradeBoot) {
    $json = static fn($v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    $is = static function ($got, $want, string $what) use ($json): void {
        propAssert($got === $want, $what . ': got ' . $json($got) . ', expected ' . $json($want));
    };
    $site = sys_get_temp_dir() . '/p96_' . getmypid() . '_' . bin2hex(random_bytes(4));
    foreach (array('up', 'ci', 'pre', 'att', 'db') as $dir) mkdir($site . '/' . $dir, 0755, true);
    $boot = $upgradeBoot . <<<'PHP'
// 目录里的 PHP 文件（磁盘上的实际文件名）及其内容
$entries = static function (string $dir): array {
    clearstatcache();
    $out = array();
    foreach (scandir($dir) as $f) if (preg_match('/\.php$/i', $f)) $out[$f] = (string)@file_get_contents($dir . '/' . $f);
    return $out;
};
// 重建站点并升级一次：[返回值, 站点根的 PHP 文件, core/x.php, 残留的临时文件数, 每份备份的 [状态, 里面的 core/x.php], 升级日志]
$run = static function (string $entry, array $live, array $pkg = array('admin.php' => 'NEW'), ?callable $prepare = null, array $cfg = array()) use (&$net, $kp, $site, $setConf, $entries): array {
    foreach (array_diff(scandir($site), array('.', '..')) as $f) is_dir($site . '/' . $f) && !is_link($site . '/' . $f) ? rmdir_recusive($site . '/' . $f) : unlink($site . '/' . $f);
    foreach (array('core/config', 'data', 'plugins', 'template', 'runtime/cache') as $d) mkdir($site . '/' . $d, 0755, true);
    foreach ($live + array('core/x.php' => 'old', 'data/config.php' => "<?php\nreturn array(\n  'version' => '1.0.5',\n);\n") as $f => $body) file_put_contents($site . '/' . $f, $body);
    $zip = new ZipArchive();
    $zip->open($site . '/runtime/pkg.zip', ZipArchive::CREATE);
    foreach ($pkg + array('core/x.php' => 'new', 'core/config/config.default.php' => "<?php\nreturn array(\n  'version' => '1.0.6',\n);\n") as $f => $body) $zip->addFromString($f, $body);
    $zip->close();
    $net = array('body' => file_get_contents($site . '/runtime/pkg.zip'), 'seen' => array());
    $net['sig'] = base64_encode(sodium_crypto_sign_detached('cms|upgrade|1.0.6|' . hash('sha256', $net['body']), sodium_crypto_sign_secretkey($kp)));
    if ($prepare) $prepare();
    $setConf(array('admin_entry' => $entry) + $cfg);
    $ok = Cloud::updateDown('https://store.invalid/x.zip', '1.0.6');
    $backups = array_map(static fn(string $dir): array => array(json_decode((string)file_get_contents($dir . '/tx.json'), true)['status'] ?? '', (string)@file_get_contents($dir . '/files/core/x.php')), glob($site . '/runtime/backup/*'));
    return array($ok, $entries($site), file_get_contents($site . '/core/x.php'), count(glob($site . '/runtime/cache/upgrade_*')), $backups,
        implode('', array_map('file_get_contents', glob($site . '/runtime/log/*/upgrade_error.php'))));
};

PHP;
    try {
        if (function_exists('sodium_crypto_sign_keypair') && class_exists('ZipArchive')) {
            // 1、2. 入口升级、锁与时限
            $got = $runChildPhp($boot . <<<'PHP'
$old = array('secret_adm.php' => 'OLD');
$new = array('admin.php' => 'NEW');
$out = array('up' => array());
$out['up']['renamed'] = $run('secret_adm.php', $old, $new, static fn() => chmod($site . '/secret_adm.php', 0640));
$out['mode'] = fileperms($site . '/secret_adm.php') & 0777;
$out['seen'] = $net['seen'];
$out['up']['stale default'] = $run('secret_adm.php', $old + array('admin.php' => 'STALE'));
$out['up']['live entry missing'] = $run('secret_adm.php', array('admin.php' => 'STALE'));
$out['up']['symlinked entry'] = $run('secret_adm.php', array('elsewhere.txt' => 'OLD'), $new, static fn() => symlink($site . '/elsewhere.txt', $site . '/secret_adm.php'));
$out['link'] = is_link($site . '/secret_adm.php');
$out['up']['name taken'] = $run('secret_adm.php', $old, $new + array('Secret_Adm.php' => 'PKG'));
$out['up']['preflight'] = $run('secret_adm.php', $old + array('blocked' => 'a file'), $new + array('blocked/a.txt' => 'x'));
// 临时文件名比目标名长，241 + 4 个字符的目标名写不出临时文件：前面已替换的入口要还原
$out['up']['rollback'] = $run('secret_adm.php', $old, $new + array(str_repeat('z', 241) . '.txt' => 'x'));
$out['up']['older backups'] = $run('secret_adm.php', $old, $new, static function () use ($site) {
    // 完整结束的只留最近一份；中断的、没能完整恢复的、读不出状态的，里面可能有唯一一份旧文件
    foreach (array('1' => 'committed', '2' => 'applying', '3' => 'rollback_failed', '4' => '', '5' => 'committed') as $i => $status) {
        mkdir($site . "/runtime/backup/upgrade_tx_2026010{$i}000000_0/files/core", 0755, true);
        file_put_contents($site . "/runtime/backup/upgrade_tx_2026010{$i}000000_0/files/core/x.php", 'from backup ' . $i);
        file_put_contents($site . "/runtime/backup/upgrade_tx_2026010{$i}000000_0/tx.json", $status === '' ? '{' : json_encode(array('status' => $status, 'time' => 1767225600 + 86400 * $i)));
    }
});
$out['up']['invalid name'] = $run('../adm.php', $old);
$out['up']['invalid name, default in use'] = $run('../adm.php', array('admin.php' => 'OLD'));
$out['up']['no entry in the package'] = $run('secret_adm.php', $old, array('secret_adm.php' => 'PKG'));
$out['up']['default name'] = $run('admin.php', array('admin.php' => 'OLD'));
$out['up']['no name'] = $run('', array('admin.php' => 'OLD'));
file_put_contents($site . '/CaSe', '');
$out['folds'] = file_exists($site . '/case');
if (!$out['folds']) {
    $out['up']['Admin.php only'] = $run('Admin.php', array('Admin.php' => 'OLD'));
    $out['up']['Admin.php configured, admin.php on disk'] = $run('Admin.php', array('admin.php' => 'OLD'));
    $out['up']['Admin.php and admin.php'] = $run('Admin.php', array('Admin.php' => 'OLD', 'admin.php' => 'STALE'));
}

// 锁：$free() 用另一个句柄试着加锁
$free = static function (string $file): bool {
    $fp = fopen($file, 'c');
    $ok = flock($fp, LOCK_EX | LOCK_NB);
    fclose($fp);
    return $ok;
};
$lock = $site . '/runtime/cache/.cms_upgrade.lock';
$tempLock = rtrim(sys_get_temp_dir(), '/\\') . '/nncms_upgrade_' . substr(hash('sha256', (string)realpath($site)), 0, 16) . '.lock';
register_shutdown_function(static function () use ($tempLock) { @unlink($tempLock); });
$inner = null;
$out['up']['second upgrade during the first'] = $run('secret_adm.php', $old, $new, static function () use (&$net, &$inner, $free, $lock) {
    $net['during'] = static function () use (&$inner, $free, $lock) { $inner = array(Cloud::updateDown('https://store.invalid/x.zip', '1.0.6'), $free($lock)); };
});
$out['nested'] = array($inner, count($net['seen']), is_file($lock) && $free($lock), is_file($tempLock));
foreach (array('cache' => array($lock, array()), 'temp' => array($tempLock, array('cache_path' => $site . '/nope/'))) as $where => list($file, $cfg)) {
    // 别的进程占着锁，哪怕锁文件是一小时前的
    $other = null;
    $out['up']["{$where} lock busy"] = $run('secret_adm.php', $old, $new, static function () use (&$other, $file) { $other = fopen($file, 'c'); flock($other, LOCK_EX); touch($file, time() - 3600); }, $cfg);
    $out['busy'][$where] = array(count($net['seen']), is_file($file) && !$free($file));
    fclose($other);
    // 上次留下、没人占用的锁文件
    $out['up']["{$where} lock left over"] = $run('secret_adm.php', $old, $new, static fn() => touch($file, time() - 10), $cfg);
    $out['left'][$where] = array(count($net['seen']), is_file($file) && $free($file));
}
$out['up']['lock is a symlink'] = $run('secret_adm.php', $old, $new, static fn() => symlink($site . '/target', $lock));
$out['target'] = file_exists($site . '/target');

$sync = static function (string $entry, array $files, ?callable $prepare = null) use ($site, $setConf, $entries): array {
    if (is_dir($site . '/sync')) rmdir_recusive($site . '/sync');
    mkdir($site . '/sync');
    foreach ($files as $f => $body) file_put_contents($site . '/sync/' . $f, $body);
    if ($prepare) $prepare();
    $setConf(array('admin_entry' => $entry));
    return array(Cloud::syncAdminEntry($site . '/sync'), $entries($site . '/sync'));
};
$out['sync'] = array(
    'case only' => $sync('ADMIN.PHP', $new),
    'hard link' => $sync('secret_adm.php', $new, static fn() => link($site . '/sync/admin.php', $site . '/sync/secret_adm.php')),
    'same code' => $sync('secret_adm.php', $new + array('secret_adm.php' => 'NEW')),
    'old code' => $sync('secret_adm.php', $new + $old),
    'missing' => $sync('secret_adm.php', $new),
);
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $site . '/up');
            // 成功后留一份旧文件的备份；没动过文件，或已完整恢复的，不留
            $done = static fn(array $files, array $older = array()): array => array(true, $files, 'new', 0, array_merge($older, array(array('committed', 'old'))));
            $refused = static fn(array $files): array => array(false, $files, 'old', 0, array());
            $new = array('secret_adm.php' => 'NEW');
            $old = array('secret_adm.php' => 'OLD');
            foreach (array( // 期望结果；日志里应有的内容，空串表示不该有日志
                'renamed' => array($done($new), ''),
                'stale default' => array($done($new), ''),
                'live entry missing' => array($done(array('admin.php' => 'STALE') + $new), ''),
                'symlinked entry' => array($refused($old), '(preflight)'),
                'name taken' => array($refused($old), 'change admin_entry first'),
                'preflight' => array($refused($old), '(preflight)'),
                'rollback' => array($refused($old), '回滚异常 0 个'),
                'older backups' => array($done($new, array(array('applying', 'from backup 2'), array('rollback_failed', 'from backup 3'), array('', 'from backup 4'))), ''),
                'invalid name' => array($done($old), 'admin_entry invalid'),
                'invalid name, default in use' => array($done(array('admin.php' => 'NEW')), 'admin_entry invalid'),
                'no entry in the package' => array($done($old), ''),
                'default name' => array($done(array('admin.php' => 'NEW')), ''),
                'no name' => array($done(array('admin.php' => 'NEW')), ''),
                'second upgrade during the first' => array($done($new), 'already in progress'),
                'cache lock busy' => array($refused($old), 'already in progress'),
                'temp lock busy' => array($refused($old), 'already in progress'),
                'cache lock left over' => array($done($new), ''),
                'temp lock left over' => array($done($new), ''),
                'lock is a symlink' => array($done($new), ''),
            ) + ($got['folds'] ? array() : array(
                'Admin.php only' => array($done(array('Admin.php' => 'NEW')), ''),
                'Admin.php configured, admin.php on disk' => array($done(array('admin.php' => 'NEW')), ''),
                'Admin.php and admin.php' => array($done(array('Admin.php' => 'NEW')), ''),
            )) as $case => list($want, $needle)) {
                $log = array_pop($got['up'][$case]);
                $is($got['up'][$case], $want, "upgrade, {$case}, log {$log}");
                propAssert($needle === '' ? $log === '' : str_contains($log, $needle), "upgrade, {$case}, logged: {$log}");
            }
            $is($got['mode'], 0640, 'the permissions of the renamed admin entry');
            $is($got['link'], true, 'a symlinked admin entry must stay a link');
            $is($got['seen'], array(array(120, 240, 1, 300)), 'updateDown(): time limit per hop and in total, ignore_user_abort, max_execution_time');
            $is($got['nested'], array(array(false, false), 1, true, false), 'a second upgrade during the first: [its result, the lock is free], downloads, lock free afterwards, temp lock used');
            $is($got['busy'], array('cache' => array(0, true), 'temp' => array(0, true)), 'an upgrade while another process holds the lock: downloads, still locked');
            $is($got['left'], array('cache' => array(1, true), 'temp' => array(1, true)), 'an upgrade with a leftover lock file: downloads, free afterwards');
            $is($got['target'], false, 'the upgrade lock follows a symlink');
            $is($got['sync'], array(
                'case only' => array('noop', array('admin.php' => 'NEW')),
                'hard link' => array('noop', array('admin.php' => 'NEW') + $new),
                'same code' => array('removed', $new),
                'old code' => array('synced', $new),
                'missing' => array('skipped', array('admin.php' => 'NEW')),
            ), 'syncAdminEntry()');

            // 1. 不区分大小写的文件系统：升级代码按路径访问文件时，最后一段先换成磁盘上的实际写法。Windows 的 realpath() 返回磁盘上的写法，macOS 返回传入的写法
            $got = $runChildPhp($boot . <<<'PHP'
function on_disk(string $path): string {
    clearstatcache();
    if (@lstat($path) !== false) return $path;
    foreach (@scandir(dirname($path)) ?: array() as $f) if (strcasecmp($f, basename($path)) === 0) return dirname($path) . '/' . $f;
    return $path;
}
$code = '';
foreach (array('file_exists', 'is_file', 'is_link', 'is_writable', 'stat', 'unlink', 'copy', 'filesize', 'fileperms', 'chmod', 'file_get_contents') as $f) $code .= "function {$f}(\$path, ...\$more) { return \\{$f}(\\on_disk(\$path), ...\$more); }\n";
eval('namespace App\Service\System;' . $code . <<<'CODE'
function rename($from, $to) { return \rename(\on_disk($from), \on_disk($to)); }
function realpath($path) {
    $real = \realpath(\on_disk($path));
    return $real === false || $GLOBALS['windows'] ? $real : dirname($real) . '/' . basename($path);
}
CODE);
$out = array();
foreach (array('windows' => true, 'macOS' => false) as $os => $windows) {
    foreach (array('Admin.php', 'admin.php') as $disk) {
        $out[$os][$disk] = array($run('Admin.php', array($disk => 'OLD')), Cloud::syncAdminEntry($site), $entries($site));
    }
    $out[$os]['renamed'] = $run('secret_adm.php', array('Secret_Adm.php' => 'OLD', 'ADMIN.PHP' => 'STALE'));
}
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $site . '/ci');
            foreach ($got as $os => $cases) {
                foreach (array('Admin.php', 'admin.php') as $disk) {
                    $is($cases[$disk], array(array_merge($done(array($disk => 'NEW')), array('')), 'noop', array($disk => 'NEW')), "{$os}, admin_entry Admin.php, {$disk} on disk");
                }
                $is($cases['renamed'], array_merge($done(array('Secret_Adm.php' => 'NEW')), array('')), "{$os}, a renamed entry next to an old ADMIN.PHP");
            }
        }

        // 3. 清理清单里的文件：Linux / macOS 上能不能删只看所在目录。root 无视权限位，先换成普通用户
        $got = $runChildPhp(<<<'PHP'
use App\Service\System\UpgradeDeployService as Deploy;
class_exists(Deploy::class);
if (function_exists('posix_getuid') && posix_getuid() === 0) { chown($site, 65534); posix_setgid(65534); posix_setuid(65534); }
$out = array();
foreach (array(array(0555, 0666), array(0755, 0444)) as $i => list($dirMode, $fileMode)) {
    foreach (array("pkg{$i}", "live{$i}/old", "live{$i}/runtime") as $d) mkdir($site . '/' . $d, 0755, true);
    list($new, $gone) = array($site . "/live{$i}/new.txt", $site . "/live{$i}/old/gone.txt");
    file_put_contents($site . "/pkg{$i}/new.txt", 'x');
    file_put_contents($gone, 'x');
    chmod($gone, $fileMode);
    chmod(dirname($gone), $dirMode);
    clearstatcache();
    $locked = !is_writable(dirname($gone));
    $res = Deploy::applyDirectory($site . "/pkg{$i}/", $site . "/live{$i}/", array('delete_files' => array('old/gone.txt')));
    clearstatcache();
    $out[] = array($locked, $res['ok'], $res['stage'], is_file($new), is_file($gone), (string)($res['error'] ?? ''));
    if (is_dir(dirname($gone))) chmod(dirname($gone), 0755);
}
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $site . '/pre');
        if ($got[0][0] && DIRECTORY_SEPARATOR !== '\\') {
            propAssert(str_contains(array_pop($got[0]), 'old/gone.txt（待删文件所在目录不可写）'), 'the refusal does not name the file that cannot be deleted');
            $is($got[0], array(true, false, 'preflight', false, true), 'a file to delete in a read-only directory: read-only, ok, stage, new file written, old file kept');
        }
        $is(array_slice($got[1], 0, 5), array(false, true, 'committed', true, false), 'a read-only file to delete in a writable directory: read-only directory, ok, stage, new file written, old file kept');

        // 4、5. 附件：同一个文件有几条记录时，只有删到最后一条才动文件；上传 FTP 期间，别的任务随时可能清理本地图片
        if (class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true) && function_exists('openssl_encrypt')) {
            $got = $runChildPhp(<<<'PHP'
require $root . '/core/lib/encrypt.php';
$_SERVER['conf'] = $conf = array('auth_key' => str_repeat('ab', 32), 'log_path' => $site . '/runtime/log/', 'upload_url' => '/upload/');
App::set('conf', $conf);
$web = array();
function http_download_to_file($url, $dest, ...$more) {
    if (!isset($GLOBALS['web'][$url])) return array('ok' => false, 'error' => 'http_error', 'http_code' => 404);
    file_put_contents($dest, $GLOBALS['web'][$url]);
    return array('ok' => true, 'error' => 'ok', 'http_code' => 200);
}
function kv_get($k) { return null; }
$pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
foreach (array(
    'attachments (id INTEGER PRIMARY KEY, url_hash TEXT UNIQUE, url TEXT, origin_hash TEXT, origin TEXT, path TEXT, backend TEXT, profile TEXT, bytes INTEGER, sha256 TEXT, created INTEGER, stored_id INTEGER DEFAULT 0)',
    'attachment_jobs (id INTEGER PRIMARY KEY, options TEXT, state TEXT, phase INTEGER, failed_count INTEGER)',
    'attachment_items (id INTEGER PRIMARY KEY, job_id INTEGER, source_hash TEXT, asset_id INTEGER, state TEXT, result_url TEXT)',
    'attachment_transfers (job_id INTEGER, source_hash TEXT, path TEXT, origin TEXT, bytes INTEGER, sha256 TEXT, uploaded INTEGER, updated INTEGER, PRIMARY KEY (job_id, source_hash))',
    'vod (vid INTEGER PRIMARY KEY, name TEXT, pic TEXT, pic_slide TEXT, content TEXT)', 'art (aid INTEGER PRIMARY KEY, name TEXT, pic TEXT, content TEXT)',
    'cate (cid INTEGER PRIMARY KEY, name TEXT, content TEXT)', 'ad (id INTEGER PRIMARY KEY, name TEXT, img_url TEXT)', 'recycle (id INTEGER PRIMARY KEY, type TEXT, target_id INTEGER, data TEXT)',
) as $ddl) $pdo->exec('CREATE TABLE ' . $ddl);
$pdo->exec("INSERT INTO attachment_jobs VALUES (5, '{}', 'running', 2, 0)");
// 库换成 SQLite，命名锁换成记录当前持有哪些锁；FTP 换成内存数组。其余都是真实代码
class Schema {
    public static array $held = array(), $checkpoints = array();
    public static $before = null, $after = null; // 第一次抢、第一次放图片锁时各跑一次
    public static function ensure(): void {}
    public static function table(string $name): string { return $name; }
    public static function sql(string $sql, array $args = array()): PDOStatement {
        if (str_starts_with($sql, 'INSERT INTO attachment_transfers')) self::$checkpoints[] = self::$held;
        if (str_contains($sql, 'JSON_CONTAINS')) $sql = 'SELECT 1 WHERE 0 AND ?';
        $sql = preg_replace(array('/^INSERT IGNORE/', '/^INSERT (INTO .*) ON DUPLICATE KEY UPDATE .*$/s', '/SHA2\(([^,()]+),256\)/'), array('INSERT OR IGNORE', 'INSERT OR REPLACE $1', '$1'), $sql);
        $stmt = $GLOBALS['pdo']->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }
    public static function lock(string $name, callable $work) {
        if (str_starts_with($name, 'delete:') && $hook = self::$before) { self::$before = null; $hook(); }
        self::$held[] = $name;
        try { return $work(); } finally {
            array_pop(self::$held);
            if (str_starts_with($name, 'delete:') && $hook = self::$after) { self::$after = null; $hook(); }
        }
    }
}
class_alias('Schema', 'App\Service\System\AttachmentSchema');
$ftp = $removed = array();
$onUpload = null;
eval(str_replace('class AttachmentStorage', 'class StorageBase', substr((string)file_get_contents($root . '/core/app/Service/System/AttachmentStorage.php'), 5)));
class Storage extends App\Service\System\StorageBase {
    public static function upload(array $c, string $path, string $file, ?callable $onUploaded = null): string {
        global $ftp, $onUpload;
        if ($onUpload) $onUpload();
        clearstatcache();
        $ftp[$path] = is_file($file) ? file_get_contents($file) : null;
        if ($onUploaded) $onUploaded();
        return rtrim($c['public_url'], '/') . '/' . $path;
    }
    public static function removeRemote(array $profile, string $path): void { $GLOBALS['removed'][] = $path; }
}
class_alias('Storage', 'App\Service\System\AttachmentStorage');
use App\Service\System\AttachmentService as Attachment;
mkdir($site . '/upload');
$profile = array('host' => 'ftp.example', 'port' => 21, 'user' => 'u', 'password' => 'p', 'directory' => '/img', 'public_url' => 'https://cdn.example', 'tls' => 0, 'keep_local' => 1);
// 第 $n 张图：1x1 的 GIF，只有调色板不同
$image = static function (int $n): array {
    $body = "GIF89a\1\0\1\0\x80\0\0" . substr(pack('N', $n), 1) . "\xff\xff\xff,\0\0\0\0\1\0\1\0\0\2\2D\1\0;";
    $sha = hash('sha256', $body);
    return array($body, 'upload/images/' . substr($sha, 0, 2) . '/' . $sha . '.gif', array('bytes' => strlen($body), 'sha256' => $sha));
};
$put = static function (string $path, string $body) use ($site): void {
    @mkdir(dirname($site . '/' . $path), 0755, true);
    file_put_contents($site . '/' . $path, $body);
};
$temps = static fn(): int => count(glob($site . '/runtime/tmp/image_*') ?: array());
$here = static function (string $path) use ($site): bool { clearstatcache(); return is_file($site . '/' . $path); };
$out = array();

// 上传：任务号 0 是直接上传和采集封面，没有任务记录可以保护本地图片
$n = 0;
foreach (array(0, 5) as $job) {
    foreach (array('fresh', 'stored') as $source) {
        foreach (array('gone before the lock', 'cleaned after the lock', 'cleaned during the upload') as $moment) {
            list($body, $path, $info) = $image(++$n);
            $origin = "https://img.example/{$n}.gif";
            $web = array($origin => $body);
            if ($source === 'stored') { $put($path, $body); Attachment::record('/' . $path, $origin, $path, 'local', $info); }
            $clean = static fn() => Attachment::cleanupLocal(array('backend' => 'ftp', 'path' => $path, 'url' => "https://cdn.example/{$path}"));
            Schema::$checkpoints = array();
            Schema::$before = $moment === 'gone before the lock' ? static fn() => @unlink($site . '/' . $path) : null;
            Schema::$after = $moment === 'cleaned after the lock' ? $clean : null;
            $onUpload = $moment === 'cleaned during the upload' ? $clean : null;
            try {
                $asset = Attachment::transfer($source === 'stored' ? '/' . $path : $origin, 'ftp', $profile, null, false, $job);
                $res = array($asset['backend'], $asset['url'] === "https://cdn.example/{$path}", ($ftp[$path] ?? null) === $body, $here($path));
            } catch (Throwable $e) { $res = get_class($e) . ': ' . $e->getMessage(); }
            Schema::$before = Schema::$after = $onUpload = null;
            // 记录进度时必须还持有这张图片的锁，否则清理会赶在记录之前删掉它
            $locked = array_unique(array_map(static fn(array $held): bool => in_array('delete:' . $path, $held, true), Schema::$checkpoints));
            $out['ftp'][] = array("job {$job}, {$source}, {$moment}", $res, $locked, $temps());
        }
    }
}
// FTP 失败：本地原图留着，不留临时文件
list($body, $path) = $image(100);
$web = array('https://img.example/100.gif' => $body);
$onUpload = static function () { throw new RuntimeException('FTP down'); };
try { Attachment::transfer('https://img.example/100.gif', 'ftp', $profile); $res = 'no error'; } catch (Throwable $e) { $res = $e->getMessage(); }
$onUpload = null;
$out['ftp down'] = array($res, $here($path), $temps());
// 本地图片没了，又没有原始地址
list($body, $path, $info) = $image(101);
$put($path, $body);
Attachment::record('/' . $path, '', $path, 'local', $info);
Schema::$before = static fn() => unlink($site . '/' . $path);
try { Attachment::transfer('/' . $path, 'ftp', $profile); $res = 'no error'; } catch (Throwable $e) { $res = $e->getMessage(); }
$out['no origin'] = array($res, $temps());
// 只存本地
list($body, $path) = $image(102);
$web = array('https://img.example/102.gif' => $body);
foreach (array('first', 'again') as $k) { $asset = Attachment::transfer('https://img.example/102.gif', 'local', array()); $out['local'][$k] = array($asset['url'] === '/' . $path, $asset['reused'], $here($path)); }
$out['local']['temps'] = $temps();

// 删除：两条记录同一个路径。先删第一条，再删第二条；[提示, 删了几次远程, 本地文件还在]
$pair = static function (int $n, array $first, array $second) use ($image, $put, $here): array {
    list($body, $path, $info) = $image($n);
    $put($path, $body);
    $ids = array();
    foreach (array($first, $second) as list($url, $profile)) $ids[] = (int)Attachment::record($url . '/' . $path, '', $path, $profile ? 'ftp' : 'local', $info, $profile)['id'];
    $out = array();
    foreach ($ids as $id) {
        $GLOBALS['removed'] = array();
        try { $msg = Attachment::delete($id)['message']; } catch (Throwable $e) { $msg = $e->getMessage(); }
        $out[] = array($msg, count($GLOBALS['removed']), $here($path));
    }
    return $out;
};
$n = 200;
foreach (array(
    'another public domain, TLS on' => array('public_url' => 'https://b.example', 'tls' => 1),
    'the same address spelled differently' => array('host' => ' FTP.Example', 'port' => '21', 'directory' => 'img/'),
    'another password' => array('password' => 'changed'),
) as $case => $diff) $out['same'][$case] = $pair(++$n, array('https://a.example', $profile), array('https://b.example', $diff + $profile));
foreach (array('host' => 'ftp2.example', 'port' => 2121, 'user' => 'v', 'directory' => '/other') as $k => $v) $out['other'][$k] = $pair(++$n, array('https://a.example', $profile), array('https://b.example', array($k => $v) + $profile));
$out['two local rows'] = $pair(++$n, array('', array()), array('https://www.example', array()));
$out['ftp, then local'] = $pair(++$n, array('https://a.example', $profile), array('', array()));
$out['local, then ftp'] = $pair(++$n, array('', array()), array('https://a.example', $profile));
// 另一条记录的 FTP 配置是用旧密钥加密的，解不开：不能确定不是同一个文件，就不删
list($body, $path, $info) = $image(++$n);
$put($path, $body);
$id = (int)Attachment::record('https://a.example/' . $path, '', $path, 'ftp', $info, $profile)['id'];
Attachment::record('https://b.example/' . $path, '', $path, 'ftp', $info, $profile);
$pdo->prepare('UPDATE attachments SET profile = ? WHERE path = ? AND id <> ?')->execute(array(xn_encrypt(json_encode($profile), str_repeat('cd', 32)), $path, $id));
$removed = array();
$out['unreadable profile'] = array(Attachment::delete($id)['message'], count($removed), $here($path));
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $site . '/att');
            foreach ($got['ftp'] as list($case, $res, $locked, $temps)) {
                // 任务还没完成时清理不会删它要用的本地图片；直接上传的会被清理掉，上传用的是私有副本，不受影响
                $kept = str_contains($case, 'gone before') || str_starts_with($case, 'job 5');
                $is($res, array('ftp', true, true, $kept), "FTP transfer, {$case}: backend, URL, bytes on the server, local file kept");
                $is($locked, str_starts_with($case, 'job 5') ? array(true) : array(), "FTP transfer, {$case}: the checkpoint is written under the image lock");
                $is($temps, 0, "FTP transfer, {$case}: temporary files left");
            }
            $is($got['ftp down'], array('FTP down', true, 0), 'a failed FTP upload: error, local file kept, temporary files');
            propAssert(str_contains($got['no origin'][0], '没有原始下载地址') && $got['no origin'][1] === 0, 'a picture that vanished and has no origin: ' . $json($got['no origin']));
            $is($got['local'], array('first' => array(true, false, true), 'again' => array(true, true, true), 'temps' => 0), 'local storage: URL, reused, file exists');
            $keptRemote = array('附件记录已删除；远程图片仍被其他附件记录使用，已保留', 0, true);
            $keptCopy = array('FTP 图片已删除；仍被使用或单独管理的本地副本已保留', 1, true);
            $keptFile = array('附件记录已删除；图片文件仍被其他附件记录使用，已保留', 0, true);
            foreach ($got['same'] as $case => $res) $is($res, array($keptRemote, array('图片已删除', 1, false)), "deleting two rows of one FTP file, {$case}: message, remote deletions, local file kept");
            foreach ($got['other'] as $case => $res) $is($res, array($keptCopy, array('图片已删除', 1, false)), "deleting two rows of different FTP files, other {$case}");
            $is($got['two local rows'], array($keptFile, array('图片已删除', 0, false)), 'deleting two local rows of one file');
            $is($got['ftp, then local'], array($keptCopy, array('图片已删除', 0, false)), 'deleting the FTP row, then the local row');
            $is($got['local, then ftp'], array($keptFile, array('图片已删除', 1, false)), 'deleting the local row, then the FTP row');
            $is($got['unreadable profile'], $keptRemote, 'deleting next to a row whose FTP profile cannot be decrypted');
        }
        // 5. 图片打不开、量不出大小时要在连接 FTP 之前报错，并关掉已打开的文件
        if (function_exists('curl_init')) {
            $open = count(get_resources('stream'));
            foreach (array($site . '/missing.gif' => '本地图片文件不可读', 'php://memory' => '本地图片文件大小不可读') as $file => $want) {
                try { \App\Service\System\AttachmentStorage::upload(array('host' => '8.8.8.8', 'port' => 21, 'user' => 'u', 'password' => 'p', 'directory' => '/', 'public_url' => 'https://cdn.example', 'passive' => 1, 'tls' => 0, 'timeout' => 5), 'upload/x.gif', $file); $msg = 'no error'; } catch (\Throwable $e) { $msg = $e->getMessage(); }
                $is($msg, $want, "FTP upload of {$file}");
            }
            $is(count(get_resources('stream')), $open, 'streams open after failed FTP uploads');
        }

        if (class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            // 6. 文章采集（非严格模式）：先开单篇事务再查重，从库还没同步到的同名文章也查得到；查不出结果时跳过这一篇，不当成新文章插入
            $got = $runChildPhp($dbBoot . <<<'PHP'
use App\Service\Collection\ApiExecutionService as Api;
class_alias('Quiet', 'App\Service\System\ArticleTagSchema');
class_alias('Quiet', 'App\Service\Content\ArticleTagService');
$setConf(array('bind' => array('demo' => array('资讯' => 5))));
// 主库已有《旧闻》，从库还没有；采集《旧闻》《新闻》两篇，$break 只作用于《旧闻》的查重
$import = static function (?callable $break = null, int $beginFails = 0) use ($fresh, $cateDdl): array {
    $db = $fresh($cateDdl . '; CREATE TABLE nn_art (aid INTEGER PRIMARY KEY, cid INTEGER, name TEXT, pic TEXT, content TEXT, views INTEGER, create_date INTEGER, tag TEXT); CREATE TABLE nn_art_aid (aid INTEGER PRIMARY KEY, cid INTEGER)');
    $pdo = $db->connect();
    $pdo->exec("INSERT INTO nn_art (aid, cid, name, pic, content) VALUES (1, 5, '旧闻', 'https://img.example/a.jpg', '正文')");
    $inTx = array();
    $db->beginFails = $beginFails;
    $db->before = static function (string $sql, array $params) use ($db, $break, &$inTx) {
        if (!preg_match('/^SELECT .* FROM "nn_art" /', $sql)) return true;
        $inTx[] = $db->inTransaction();
        return $break && $params === array('旧闻') ? $break() : true;
    };
    $rows = array();
    foreach (array('旧闻', '新闻') as $name) $rows[] = array('type_name' => '资讯', 'art_name' => $name, 'art_pic' => 'https://img.example/b.jpg', 'art_content' => '正文');
    $lines = array_map('strip_tags', Api::importArtData(array('data' => $rows), 'demo'));
    return array($lines, $pdo->query('SELECT name FROM nn_art ORDER BY aid')->fetchAll(PDO::FETCH_COLUMN),
        array((int)$pdo->query('SELECT count(*) FROM nn_art_aid')->fetchColumn(), (int)$pdo->query('SELECT arts FROM nn_cate WHERE cid = 5')->fetchColumn()), $inTx, $db->inTransaction());
};
echo json_encode(array(
    'the replica lags' => $import(),
    'the check returns false' => $import(static fn() => false),
    'the check throws' => $import(static function () { throw new RuntimeException('gone'); }),
    'the transaction cannot start' => $import(null, 1),
), JSON_UNESCAPED_UNICODE);
PHP, $site . '/db');
            foreach ($got as $case => $res) {
                $is($res, array(
                    array($case === 'the replica lags' ? '1、旧闻 内容存在 跳过。' : '1、旧闻 ERR', '2、新闻 OK'),
                    array('旧闻', '新闻'), array(1, 1), $case === 'the transaction cannot start' ? array(true) : array(true, true), false,
                ), "article import, {$case}: messages, articles on the master, index rows and category count, duplicate checks inside a transaction, transaction left open");
            }

            // 7. 直接用 PDO 写库的五处都要通知驱动，同一请求里后面的读取才会走主库；只读语句和没有写入时不通知。每一步都当作一次新请求
            $got = $runChildPhp($dbBoot . <<<'PHP'
use App\Service\Collection\CollectionCategoryService as Category;
use App\Service\Collection\CollectionSetupService as Setup;
use App\Service\Collection\LegacyVideoBindingService as Legacy;
use App\Service\Collection\VideoOriginService as Origin;
use App\Service\System\TaskQueueService as Queue;
$setConf(array());
$fresh($cateDdl . '; ' . $taskDdl);
$_SESSION['collection_plans']['p'] = array('expires' => time() + 60, 'kind' => 'template', 'model' => 1, 'key' => 'demo', 'source' => array(), 'rows' => array(1 => array('id' => 1, 'name' => '快讯', 'parent' => '0', 'target' => 0, 'status' => '')));
$catalog = array('hierarchical' => false, 'rows' => array(array('type_id' => 1, 'type_pid' => 0, 'type_name' => '电影'), array('type_id' => 2, 'type_pid' => 0, 'type_name' => '剧集')));
$bind = static fn(array $names) => static fn() => Legacy::observe('demo', $names, $catalog, null);
$enqueue = static fn() => Queue::enqueueDetailed('cron_source', array('code' => 'demo'));
$out = array();
foreach (array(
    'write: CollectionSetupService::apply()' => static fn() => Setup::apply('p', array(1 => 'create'), 'keep', 'save', true, 'template'),
    'write: CollectionCategoryService::updateKvKeys()' => static fn() => Category::updateKvKeys(array('bind'), static fn(array $now) => array('bind' => array('demo' => array('电影' => 3)))),
    'write: LegacyVideoBindingService::observe(), first record' => $bind(array('电影' => 3)),
    'none: LegacyVideoBindingService::observe(), nothing new' => $bind(array('电影' => 3)),
    'write: LegacyVideoBindingService::observe(), record changed' => $bind(array('电影' => 3, '剧集' => 4)),
    'write: VideoOriginService::sql(), INSERT' => static fn() => Origin::sql('INSERT INTO nn_kv (k, v) VALUES (?, ?)', array('a', '1')),
    'write: VideoOriginService::sql(), UPDATE' => static fn() => Origin::sql('UPDATE nn_kv SET v = ? WHERE k = ?', array('2', 'a')),
    'none: VideoOriginService::sql(), SELECT' => static fn() => Origin::sql('SELECT v FROM nn_kv WHERE k = ?', array('a')),
    'none: VideoOriginService::sql(), indented lower-case select' => static fn() => Origin::sql("\n    select v from nn_kv", array()),
    'write: TaskQueueService::enqueueDetailed(), new task' => $enqueue,
    'none: TaskQueueService::enqueueDetailed(), already queued' => $enqueue,
) as $step => $run) {
    App::set('db', $db = new Db(5));
    $reads = static fn(): string => $db->sql_find_one('SELECT side FROM mark')['side'];
    $before = $reads();
    $run();
    $out[$step] = array($before, $db->notified > 0, $reads());
}
echo json_encode($out);
PHP, $site . '/db');
            $is(count($got), 11, 'write paths checked');
            foreach ($got as $step => $res) {
                $is($res, str_starts_with($step, 'write') ? array('replica', true, 'master') : array('replica', false, 'replica'), "{$step}: reads before, driver notified, reads after");
            }

            // 8. 源站线路在本站都没有播放器的新片：批次明细里归入「跳过」、能单独筛选，不算新增；快速采集的预览也标成跳过
            $got = $runChildPhp($dbBoot . <<<'PHP'
use App\Service\Collection\ApiBatchItemService as Items;
use App\Service\Collection\ApiExecutionService as Api;
use App\Service\Collection\ApiImportService as Import;
$ddl = 'CREATE TABLE nn_api_import_batch (id INTEGER PRIMARY KEY); CREATE TABLE nn_api_import_batch_item (id INTEGER PRIMARY KEY, batch_id INTEGER, vid INTEGER NOT NULL DEFAULT 0, cid INTEGER NOT NULL DEFAULT 0, vod_name TEXT, action_type TEXT, result_status TEXT, diff_fields TEXT, diff_snapshot TEXT, update_scope TEXT NOT NULL DEFAULT "", create_date INTEGER NOT NULL DEFAULT 0)';
foreach (array(1 => array('create' => 2, 'update' => 1, 'unchanged' => 3, 'skipped_update' => 1, 'unbound' => 2, 'skip' => 4), 2 => array('skip' => 1, 'create' => 1), 3 => array('create' => 1)) as $batch => $counts) {
    foreach ($counts as $status => $n) {
        $action = in_array($status, array('create', 'update'), true) ? $status : 'skip';
        for ($i = 1; $i <= $n; $i++) $ddl .= "; INSERT INTO nn_api_import_batch_item (batch_id, vod_name, action_type, result_status) VALUES ($batch, '影片 $status $i', '$action', '$status')";
    }
}
$setConf(array());
$fresh($ddl);
$total = static fn(string $action, string $keyword = ''): int => Items::paginateFiltered(1, array('action_type' => $action, 'keyword' => $keyword))['total'];
$all = Items::findByBatch(1);
$out = array('stats' => array_slice(Items::analyze($all), 0, 4));
foreach (array_keys(Items::actionOptions()) as $action) {
    // 三条路径：SQL 分页、带关键词的分页、逐行判断
    $out['filters'][$action] = array($total($action), $total($action, '影片'), count(array_filter($all, static fn(array $item) => Items::matchesFilters($item, array('action_type' => $action)))));
}
foreach (Items::skipBreakdownBatch(array(1, 2, 3)) as $batch => $stats) {
    $out['breakdown'][$batch] = array($stats['total'], $stats['dominant_label'], array_map(static fn(array $badge) => array($badge['label'], $badge['filter'], $badge['count']), $stats['items']));
}
foreach ($out['breakdown'][1][2] as list(, $filter)) $out['badges'][] = $total($filter);
$out['labels'] = array(Items::actionLabel('skip'), Items::actionLabel('skip_unknown'), Items::actionOptions()['skip'], Items::actionOptions()['no_player']);
// 没有结果状态列的旧明细只知道是跳过，不知道原因，不能归到「未配置播放器」
$out['reason unknown'] = array_map(static fn(string $action) => Items::matchesFilters(array('result_status' => 'skip_unknown'), array('action_type' => $action)), array('skip', 'no_player', 'create'));

$fields = array_keys(Import::fastDbDiffLabels());
$fresh($cateDdl . "; INSERT INTO nn_kv (k, v) VALUES ('vod_origin_schema_v2', '1')"
    . '; CREATE TABLE nn_vod (vid INTEGER PRIMARY KEY, alias TEXT, name TEXT, ' . implode(' NUMERIC, ', $fields) . ' NUMERIC)'
    . "; INSERT INTO nn_vod (vid, alias, name, cid, vod_id, year) VALUES (9, 'x', '丙', 3, 3, 2020)"
    . '; CREATE TABLE nn_vod_origin (source TEXT, remote_id INTEGER, vid INTEGER, alias TEXT, type_id INTEGER, type_name TEXT, type_path TEXT, suggested_cid INTEGER, source_year TEXT, source_douban_id INTEGER, excluded INTEGER, mismatch INTEGER, verified INTEGER, checked_at INTEGER)'
    . '; CREATE TABLE nn_vod_category_guard (vid INTEGER, alias TEXT, cid INTEGER, updated_at INTEGER)');
$setConf(array('vodplayer' => array('mockm3u8' => array('status' => '1', 'from' => 'mockm3u8', 'show' => 'x')), 'bind' => array('demo' => array(1 => array('cid' => 3, 'name' => '电影', 'unique' => true)))));
$items = array();
foreach (array(array(1, '甲', 'nope'), array(2, '乙', 'nope$$$mockm3u8'), array(3, '丙', 'nope'), array(4, '甲', 'mockm3u8')) as list($id, $name, $from)) {
    $items[] = array('vod_id' => $id, 'type_id' => 1, 'type_name' => '电影', 'vod_name' => $name, 'vod_year' => 2020, 'vod_play_from' => $from, 'vod_play_url' => implode('$$$', array_fill(0, count(explode('$$$', $from)), '第1集$https://v.example/' . $id . '.m3u8')));
}
foreach (Api::previewFastVideoData($items, 'demo', 'all') as $row) $out['preview'][] = array($row['vod_name'], $row['status'], $row['reason'] ?? '');
mkdir($site . '/runtime');
file_put_contents($site . '/runtime/demo.json', json_encode(array('list' => $items)));
$sum = Import::fastDbPreview('demo');
$out['summary'] = array($sum['total'], $sum['importable'], $sum['skip'], array_column($sum['samples']['skip'], 'vod_name'));
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $site . '/db');
            $is($got['stats'], array('total' => 13, 'create_count' => 2, 'update_count' => 1, 'skip_count' => 10), 'batch statistics');
            foreach (array('all' => 13, 'create' => 2, 'update' => 1, 'skip' => 10, 'unchanged' => 3, 'skipped_update' => 1, 'unbound' => 2, 'no_player' => 4) as $action => $n) {
                $is($got['filters'][$action], array($n, $n, $n), "batch rows under the filter {$action}: plain page, keyword page, row by row");
            }
            $is($got['breakdown'], array(
                1 => array(10, '未配置播放器', array(array('无变化', 'unchanged', 3), array('跳过更新', 'skipped_update', 1), array('未绑定分类', 'unbound', 2), array('未配置播放器', 'no_player', 4))),
                2 => array(1, '未配置播放器', array(array('未配置播放器', 'no_player', 1))),
                3 => array(0, '', array()),
            ), 'skip reasons per batch: total, main reason, badges');
            $is($got['badges'], array(3, 1, 2, 4), 'rows shown after clicking each badge');
            $is($got['labels'], array('未配置播放器', '跳过', '全部跳过', '未配置播放器'), 'label of skip, label of an unknown skip, option skip, option no_player');
            $is($got['reason unknown'], array(true, false, false), 'a row skipped for an unknown reason under skip, no_player and create');
            $is($got['preview'][0], array('甲', 'skip', '源站线路 nope 在本站没有对应播放器'), 'preview of a new film without a usable player');
            $is(array($got['preview'][1][1], $got['preview'][3][1]), array('importable', 'importable'), 'preview of a film with one usable line, and of a usable film named like the skipped one');
            propAssert(in_array($got['preview'][2][1], array('updatable', 'unchanged'), true), 'preview of a film already in the library: ' . $json($got['preview'][2]));
            $is($got['summary'], array(4, 2, 1, array('甲')), 'preview summary: total, importable, skipped, skipped samples');

            // 9. 官方播放器地址由资源站给出，会原样拼进播放页的 iframe：写法不对的一律拒绝；内网地址、带账号密码的地址过不了出网检查，站长没放开内网访问时也拒绝
            $got = $runChildPhp($dbBoot . <<<'PHP'
use App\Service\Collection\CollectionSetupService as Setup;
class Catalog { public static function categories($api, $refresh) { return array(); } public static function paths($catalog) { return array(1 => 'path'); } }
class_alias('Catalog', 'App\Service\Collection\VideoCategoryCatalog');
$out = array();
foreach (array('private blocked' => array(), 'private allowed' => array('outbound_block_private' => 0, 'outbound_allow_private_override' => 1)) as $mode => $conf) {
    $setConf($conf);
    foreach (array(
        'public' => 'https://9.9.9.9/p?u=', 'loopback' => 'http://127.0.0.1/p?u=', 'metadata' => 'http://169.254.169.254/latest?u=', 'lan' => 'https://10.0.0.8/p?u=', 'credentials' => 'https://u:p@9.9.9.9/p?u=',
        'attribute break-out' => 'https://9.9.9.9/"><script>alert(1)</script>', 'space' => 'https://9.9.9.9/p ?u=', 'script' => 'javascript:alert(1)', 'no scheme' => '//9.9.9.9/p?u=', 'empty' => '', 'not text' => array('https://9.9.9.9/'),
    ) as $case => $url) {
        foreach (array('official', 'keep') as $player) {
            $db = $fresh($cateDdl);
            $_SESSION['collection_plans']['p'] = array('expires' => time() + 60, 'kind' => 'source', 'model' => 0, 'video' => 1, 'key' => 'demo', 'paths' => array(1 => 'path'), 'source' => array('api' => 'https://src.example/api', 'player' => $url),
                'source_state' => hash('sha256', serialize(array(null, null, null))), 'rows' => array(1 => array('id' => 1, 'name' => '电影', 'parent' => '0', 'target' => 3, 'status' => '', 'unique' => true)));
            try { Setup::apply('p', array(1 => '3'), $player, 'save', true, 'source', null, true); $msg = 'saved'; } catch (RuntimeException $e) { $msg = $e->getMessage(); }
            $saved = json_decode((string)$db->connect()->query("SELECT v FROM nn_kv WHERE k = 'vodplayer'")->fetchColumn(), true);
            $out[] = array($mode, $case, $player, $msg, $saved['demo']['parse'] ?? null, $url);
        }
    }
}
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $site . '/db');
            $is(count($got), 44, 'official player addresses checked');
            foreach ($got as list($mode, $case, $player, $msg, $parse, $url)) {
                $allowed = $case === 'public' || ($mode === 'private allowed' && in_array($case, array('loopback', 'metadata', 'lan', 'credentials'), true));
                $want = $player === 'keep' ? array('saved', '') : ($allowed ? array('saved', $url) : array('此采集源未提供可用的官方播放器', null));
                $is(array($msg, $parse), $want, "source wizard, {$mode}, {$case} address, player {$player}: result, stored parser address");
            }

            // 10. 排在前面的任务正被别的进程执行时，接着执行后面能执行的，一页都被占用就翻到下一页；被占用的任务不动，也不算空队列
            $got = $runChildPhp($dbBoot . <<<'PHP'
use App\Service\System\TaskQueueService as Queue;
$setConf(array());
$ran = array();
Queue::registerHandler('cron_source', static function (array $param, int $id) use (&$ran) { $ran[] = $id; });
$out = array();
foreach (array('one busy' => array(1, 3), 'a full page busy' => array(12, 14), 'all busy' => array(3, 3), 'none busy' => array(0, 2)) as $case => list($busy, $tasks)) {
    $db = $fresh($taskDdl);
    $pdo = $db->connect();
    for ($id = 1; $id <= $tasks; $id++) $pdo->exec("INSERT INTO nn_scheduler_tasks (id, type, param) VALUES ($id, 'cron_source', '{}')");
    for ($id = 1; $id <= $busy; $id++) $pdo->exec("INSERT INTO held VALUES ('nnrun_" . hash('sha224', 'site|nn_|' . $id) . "')");
    $ran = array();
    $done = Queue::processDetailed(1);
    $out[$case] = array($ran, array_map(static fn(array $row) => array($row['id'], $row['status'], $row['attempted']), $done),
        (int)$pdo->query("SELECT count(*) FROM nn_scheduler_tasks WHERE status = 0 AND run_date = 0 AND retry = 0")->fetchColumn(), cache_shared_get(Queue::EMPTY_FLAG));
}
echo json_encode($out);
PHP, $site . '/db');
            foreach (array('one busy' => array(2, 2), 'a full page busy' => array(13, 13), 'all busy' => array(null, 3), 'none busy' => array(1, 1)) as $case => list($id, $untouched)) {
                $is($got[$case], array($id ? array($id) : array(), $id ? array(array($id, 2, true)) : array(), $untouched, null), "queue, {$case}: tasks run, results, tasks left untouched, empty flag");
            }
        }

        // 11. 主题 1、2、6、9 详情页的正倒序按钮在选集面板外面：筛选框要找得到它，并抢在排序之前清掉筛选，否则清空筛选会按旧顺序还原显隐。
        //     主题 1、6 的分段按钮条也在面板外面，由各线路共用：筛选框要找得到它，并抢在切换线路之前清掉筛选，否则按钮条会按上一条线路的状态显示
        $reset = "addEventListener('click', function () { if (filtering) { input.value = ''; restore(); } }, true);";
        foreach (array(
            1 => array('sortBtn' => '[data-t1-detail-sort]', 'groupBar' => '[data-t1-detail-ranges]', 'tab' => '[data-t1-src-tab]'),
            2 => array('sortBtn' => '#t2DetailSortBtn'),
            6 => array('sortBtn' => '[data-t6-detail-reverse]', 'groupBar' => '#t6DetailEpGroups', 'tab' => '[data-t6-src-tab]'),
            9 => array('sortBtn' => '[data-t9-detail-sort]'),
        ) as $n => $outside) {
            $theme = APP_PATH . "template/niuniucms_template{$n}/";
            if (!is_file($theme . 'js/theme.js')) continue; // 商店主题不随公开仓库分发
            preg_match('/\bfunction initDetailEpisodeFilter\(\)\s*(\{(?:[^{}]++|(?1))*+\})/', (string)file_get_contents($theme . 'js/theme.js'), $m);
            $js = $m[1] ?? '';
            $html = (string)file_get_contents($theme . 'html/video.html');
            foreach ($outside as $var => $selector) {
                $id = $selector[0] === '#' ? substr($selector, 1) : '';
                $attr = $id !== '' ? 'id="' . $id . '"' : trim($selector, '[]');
                propAssert(preg_match('/' . ($var === 'sortBtn' ? '<button[^>]*' : '') . '\s' . $attr . '(?![\w-])/', $html) === 1, "template{$n}: the detail page has no {$selector}");
                if ($var === 'tab') {
                    propAssert(preg_match('/\bdocument\.querySelectorAll\(\'' . preg_quote($selector, '/') . '\'\)\.forEach\(function \(tab\) \{\s*tab\.' . preg_quote($reset, '/') . '/', $js) === 1, "template{$n}: switching sources does not clear the episode filter first");
                    continue;
                }
                $lookup = $id !== '' ? "document.getElementById('{$id}')" : "document.querySelector('{$selector}')";
                propAssert(preg_match('/\bvar ' . $var . ' = panel\.querySelector\([^;]*\)\s*\|\| ' . preg_quote($lookup, '/') . ';/', $js) === 1, "template{$n}: the episode filter cannot find {$selector} outside its panel");
                propAssert(str_contains($js, "if ({$var}) {$var}.{$reset}"), "template{$n}: clicking {$selector} does not clear the episode filter first");
            }
        }
    } finally {
        rmdir_recusive($site);
    }
});

// =========================================================================
// P97: pgsql 的主键查询、自增 ID 和标识符引号；断线的识别和恢复，作废的事务不能报提交成功；提交或回滚失败后丢掉坏连接；读连接遵守熔断，连接池只收自己借出的连接
// =========================================================================
runProperty('P97', 'PostgreSQL key lookup, inserted ids and identifier quotes, lost connections and aborted transactions, dead links dropped after a failed commit or rollback, reads behind an open breaker and links the pool did not lend', 1, static function (PropRng $r, int $t) use ($runChildPhp) {
    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) return;
    $json = static fn($v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $is = static function ($got, $want, string $what) use ($json): void {
        propAssert($got === $want, $what . ': got ' . $json($got) . ', expected ' . $json($want));
    };
    $site = sys_get_temp_dir() . '/p97_' . getmypid() . '_' . bin2hex(random_bytes(4));
    mkdir($site, 0755);
    try {
        // 用 SQLite 冒充 pgsql：双引号标识符、RETURNING、ON CONFLICT 它本来就支持，另外补上几处 pgsql 特有的行为（都在真实的 PostgreSQL 17 上核对过）：
        // 事务里有语句出错，整个事务就作废，后面的语句一律报 25P02，提交时不报错但什么都没存；
        // 不带参数的 lastInsertId() 就是 SELECT LASTVAL()，本会话没用过序列时报 55000；语句撞上断线后，连接一直报「事务中」，没开过事务也一样
        $got = $runChildPhp(<<<'PHP'
foreach (array('PdoDriver', 'QueryBuilder', 'db') as $f) require_once "$root/core/db/$f.php";
App::set('conf', array('log_path' => $site . '/log/'));
class PgError extends PDOException
{
    public function __construct(string $state, string $text, int $driverCode = 7)
    {
        parent::__construct("SQLSTATE[$state]: $text");
        $this->code = $state;
        $this->errorInfo = array($state, $driverCode, $text);
    }
}
class PgStatement extends PDOStatement
{
    private Pg $link;
    protected function __construct(Pg $link) { $this->link = $link; }
    public function execute(?array $params = null): bool { return $this->link->run(fn() => parent::execute($params)); }
}
class Pg extends PDO
{
    public static int $lastval = 0;             // 不带参数的 lastInsertId() 被调用了几次
    public static int $lookups = 0;             // 查了几次主键
    public static int $failLookups = 0;         // 接下来几次查主键出错
    public static ?PgError $refuse = null;      // 下一次提交报这个错，连接本身是好的
    private bool $aborted = false;
    private ?PgError $dead = null;
    private bool $stuck = false;                // 断开后是否报「事务中」
    private bool $forgets = false;              // 像 MySQL 那样：没开过事务就不报「事务中」，提交或回滚失败一次后也不再报
    public function __construct(string $file)
    {
        parent::__construct('sqlite:' . $file, null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
        parent::exec('PRAGMA synchronous = OFF');
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, array(PgStatement::class, array($this)));
    }
    /** 服务器断开这条连接，并回滚它没提交的事务；客户端要到下次执行语句才发现 */
    public function kill(PgError $error, bool $forgets = false): void
    {
        $this->stuck = parent::inTransaction();
        if ($this->stuck) parent::rollBack();
        list($this->dead, $this->forgets) = array($error, $forgets);
    }
    public function run(callable $work)
    {
        if ($this->dead) {
            if (!$this->forgets) $this->stuck = true; // PQtransactionStatus() 从此返回 PQTRANS_UNKNOWN
            throw $this->dead;
        }
        if ($this->aborted) throw new PgError('25P02', 'current transaction is aborted, commands ignored until end of transaction block');
        try {
            return $work();
        } catch (PDOException $e) {
            $this->aborted = parent::inTransaction();
            throw $e;
        }
    }
    private function finish(callable $work): bool
    {
        if ($this->dead) {
            if ($this->forgets) $this->stuck = false;
            throw $this->dead;
        }
        $this->aborted = false;
        return $work();
    }
    public function inTransaction(): bool { return $this->dead ? $this->stuck : parent::inTransaction(); }
    public function beginTransaction(): bool
    {
        if ($this->stuck) throw new PDOException('There is already an active transaction');
        return $this->run(fn() => parent::beginTransaction());
    }
    public function commit(): bool
    {
        if ($error = self::$refuse) {
            self::$refuse = null;
            throw $error;
        }
        $aborted = $this->aborted;
        return $this->finish(fn() => $aborted ? parent::rollBack() : parent::commit());
    }
    public function rollBack(): bool { return $this->finish(fn() => parent::rollBack()); }
    public function lastInsertId(?string $name = null): string|false
    {
        self::$lastval++;
        return $this->run(static function () { throw new PgError('55000', 'lastval is not yet defined in this session'); });
    }
    public function exec(string $statement): int|false
    {
        if (str_starts_with($statement, 'ROLLBACK TO ')) $this->aborted = false; // 作废的事务只能这样救回来
        return $this->run(fn() => parent::exec($statement));
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false { return $this->run(fn() => parent::query($query)); }
    public function prepare(string $query, array $options = array()): PDOStatement|false
    {
        if (str_contains($query, 'pg_index')) {
            self::$lookups++;
            if (self::$failLookups-- > 0) return $this->run(static function () { throw new PgError('57014', 'canceling statement due to statement timeout'); });
            // pg_keys 表冒充系统表；语句里没限定当前 schema 时，别的 schema 里的同名表也会查出来
            $query = 'SELECT attname, auto FROM pg_keys WHERE relname = ?' . (str_contains($query, 'AND pg_table_is_visible(c.oid)') ? ' AND visible = 1' : '');
        }
        return $this->run(fn() => parent::prepare($query, $options));
    }
}
class PgDb extends PdoDriver
{
    public int $connects = 0;
    public bool $offline = false;
    public array $nextDies = array();           // 接下来的新连接刚连上就断开，每条用掉一个报错
    private string $file;
    public function __construct(string $file)
    {
        $this->file = $file;
        parent::__construct(array('type' => 'pgsql', 'master' => array('tablepre' => 'nn_')));
    }
    public function connect(): ?PDO
    {
        if ($this->wlink || $this->offline) return $this->wlink;
        $this->connects++;
        $this->wlink = new Pg($this->file);
        if ($this->nextDies) $this->wlink->kill(array_shift($this->nextDies));
        return $this->wlink;
    }
    public function rollbackPending(): bool { return $this->txRollbackPending; }
    public function lost(PDOException $e): bool { return $this->isDisconnectException($e); }
    public function sticky(): bool { return $this->stickyUntil > 0; }
    public function forgetWrites(): void { $this->stickyUntil = 0; }
}
list($one, $two) = array($site . '/one.db', $site . '/two.db');
$raw = new PDO('sqlite:' . $one, null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$raw->exec('CREATE TABLE pg_keys (relname TEXT, attname TEXT, auto INTEGER, visible INTEGER); CREATE TABLE nn_kv (k TEXT PRIMARY KEY, v TEXT); CREATE TABLE nn_link (vid INTEGER, cid INTEGER, PRIMARY KEY (vid, cid));
CREATE TABLE nn_vod (vid INTEGER PRIMARY KEY, name TEXT, "rank" INTEGER NOT NULL DEFAULT 0, note TEXT); CREATE TABLE "nn_Mixed" ("Id" INTEGER PRIMARY KEY, "Name" TEXT)');
$raw->exec("INSERT INTO pg_keys VALUES ('nn_vod', 'vid', 1, 1), ('nn_kv', 'k', 0, 1), ('nn_kv', 'zz', 0, 0), ('nn_link', 'vid', 0, 1), ('nn_link', 'cid', 0, 1), ('nn_Mixed', 'Id', 1, 1)");
(new PDO('sqlite:' . $two))->exec("CREATE TABLE pg_keys (relname TEXT, attname TEXT, auto INTEGER, visible INTEGER); INSERT INTO pg_keys VALUES ('nn_kv', 'id', 0, 1)");
$saved = static fn(string $sql): array => $raw->query($sql)->fetchAll(PDO::FETCH_COLUMN);
$out = array();

// 一、查主键
$db = new PgDb($one);
$out['keys']['not connected yet'] = array($db->connects, $db->primaryKeys('kv'), $db->connects);
$db = new PgDb($one);
$db->offline = true;
$first = $db->primaryKeys('kv');
$db->offline = false;
$out['keys']['connection down, then back'] = array($first, $db->primaryKeys('kv'));
$db = new PgDb($one);
Pg::$failLookups = 1;
$out['keys']['lookup failed, then fine'] = array($db->primaryKeys('kv'), $db->primaryKeys('kv'));
Pg::$lookups = 0;
$out['keys']['later lookups'] = array($db->primaryKeys('kv'), $db->primaryKeys('nn_kv'), $db->primaryKeys('nokey'), $db->primaryKeys('nokey'), $db->autoIdColumn('nn_kv'), Pg::$lookups);
$out['keys']['same table name in another database'] = (new PgDb($two))->primaryKeys('kv');

// 二、写入：刚建好、还没连接的驱动第一句就是 replace()；然后在一个事务里写各种表
App::set('db', $db = new PgDb($one));
foreach (array('1', '2') as $v) $out['first replace'][] = db_table('kv')->replace(array('k' => 'first', 'v' => $v));
$out['first replace'][] = $saved("SELECT v FROM nn_kv WHERE k = 'first'");
App::set('db', $db = new PgDb($one));
$db->beginTransaction();
$out['ids'] = array(
    'insert, text key' => db_table('kv')->insert(array('k' => 'a', 'v' => '1')),
    'replace, text key exists' => db_table('kv')->replace(array('k' => 'a', 'v' => '2')),
    'insert, auto key' => db_table('vod')->insert(array('name' => 'one')),
    'replace, auto key exists' => db_table('vod')->replace(array('vid' => 1, 'name' => 'one again')),
    'replace, new auto key given' => db_table('vod')->replace(array('vid' => 40, 'name' => 'forty')),
    'replace, key columns only' => db_table('link')->replace(array('vid' => 1, 'cid' => 2)),
    'replace, the same key columns' => db_table('link')->replace(array('vid' => 1, 'cid' => 2)),
    'exec, text key' => $db->exec("INSERT INTO nn_kv (k, v) VALUES ('raw', '1')"),
    'exec, auto key' => $db->exec("INSERT INTO nn_vod (name) VALUES ('raw')"),
    'exec, upper case and semicolon' => $db->exec(" insert into NN_VOD (name) values ('upper');\n"),
    'exec, quoted table' => $db->exec("INSERT INTO \"nn_Mixed\" (\"Name\") VALUES ('quoted') -- note"),
    'exec, text that looks like SQL' => $db->exec("INSERT INTO nn_vod (name) VALUES ('a; RETURNING \"b\" ? it''s :c')"),
    'exec, duplicate ignored' => $db->exec("INSERT INTO nn_vod (vid, name) VALUES (1, 'dup') ON CONFLICT DO NOTHING"),
    'exec, own RETURNING' => $db->exec("INSERT INTO nn_vod (name) VALUES ('own') RETURNING name"),
    'exec, question mark outside text' => $db->exec("INSERT INTO nn_vod (name) SELECT 'marked' /* ? */"),
    'exec, two statements' => $db->exec("INSERT INTO nn_vod (name) VALUES ('first'); INSERT INTO nn_vod (name) VALUES ('second')"),
    'exec, trailing backslash' => $db->exec("INSERT INTO nn_vod (name) VALUES ('C:\\')"),
    'exec, update' => $db->exec("UPDATE nn_vod SET note = 'x' WHERE vid IN (1, 40)"),
);
$out['commit'] = array($db->commit(), $db->errstr, Pg::$lastval);
$out['rows'] = array($saved("SELECT k || '=' || v FROM nn_kv ORDER BY k"), $saved('SELECT name FROM nn_vod ORDER BY vid'), $saved('SELECT count(*) FROM nn_link'), $saved('SELECT "Name" FROM "nn_Mixed"'));

// 三、标识符引号跟随传入的连接，不看当前站点用的是什么库
$mysql = new PdoDriver(array('type' => 'pdo_mysql', 'master' => array('tablepre' => 'nn_')));
App::set('db', $mysql);
$cond = array('rank' => 0, 'name' => array('LIKE' => 'raw'), 'vid' => array(40, 41), 'note' => null);
$order = array('rank' => -1, 'vid' => 1);
$db->sqls = array();
$out['read'] = array($db->find('vod', $cond, $order, 1, 10, '', array('vid')), $db->find_one('vod', $cond, $order, array('name')), $db->count('nn_vod', $cond));
$out['read sql'] = $db->sqls;
$parts = static fn($d): array => array(db_cond_to_sqladd(array('rank' => array('>' => 2), 'cid' => array(1, 2), 'pid' => 3, 'note' => null), $d), db_orderby_to_sqladd(array('rank' => -1, 'vid' => 1), $d),
    db_array_to_update_sqladd(array('rank+' => 1, 'cid' => 2), $d), db_array_to_insert_sqladd(array('rank' => 1), $d), _db_escape_ident('a"b`c', $d));
$out['parts'] = array('pgsql' => $parts($db), 'mysql' => $parts($mysql), 'current site' => $parts(null));
unset($_SERVER['db']);
$out['parts']['no connection'] = $parts(null);

// 四、提交或回滚时连接已断：坏连接要丢掉，下一个事务用新连接；连接是好的就继续用
$pgsql = static fn(): PgError => new PgError('HY000', 'General error: 7 server closed the connection unexpectedly');
$errors = array('still reported in a transaction' => array($pgsql(), false), 'no longer reported in a transaction' => array(new PgError('HY000', 'General error: 2006 MySQL server has gone away'), true));
foreach ($errors as $case => $error) {
    foreach (array('commit', 'rollBack') as $method) {
        foreach (array('plain', 'inner rollback pending') as $depth) {
            App::set('db', $db = new PgDb($one));
            $db->beginTransaction();
            db_table('kv')->insert(array('k' => 'lost', 'v' => '1'));
            if ($depth !== 'plain') {
                $db->beginTransaction();
                $db->rollBack();
            }
            $pending = $db->rollbackPending();
            $db->wlink->kill(...$error);
            $state = array($db->$method(), $db->wlink === null, $db->inTransaction(), $db->rollbackPending());
            $next = $db->beginTransaction() && db_table('kv')->replace(array('k' => 'next', 'v' => '1')) === 0 && $db->commit();
            $out['dead'][] = array("$method, $depth, $case", $pending, $state, $next, $db->connects);
        }
    }
}
App::set('db', $db = new PgDb($one));
$db->beginTransaction();
db_table('kv')->insert(array('k' => 'lost', 'v' => '1'));
$link = $db->wlink;
Pg::$refuse = new PgError('23503', 'insert or update violates foreign key constraint');
$out['refused'] = array($db->commit(), $db->wlink === $link, $db->inTransaction(), $db->connects);
App::set('db', $db = new PgDb($one));
$runs = 0;
$res = QueryBuilder::transaction(static function () use ($db, $pgsql, &$runs) {
    $runs++;
    db_table('kv')->insert(array('k' => "run $runs", 'v' => '1'));
    if ($runs === 1) $db->wlink->kill($pgsql());
    db_table('kv')->insert(array('k' => 'retried', 'v' => (string)$runs));
    return 'done';
}, 1);
$out['retry'] = array($res, $runs, $db->connects, $db->inTransaction(), $saved("SELECT k || '=' || v FROM nn_kv WHERE k LIKE 'r%n%' OR k LIKE 'retr%' OR k = 'lost' ORDER BY k"));

// 五、哪些报错算断线：语法、约束这类报错会带出 SQL 或数据原文，里面有断线的字样也不算；语句超时、锁超时不算。
// 空闲太久被服务器断开的，中间隔着代理时报错里可能没有 libpq 补的 server closed ... 那句，只凭错误码也要认出来
$db = new PgDb($one);
$out['misjudged'] = array();
foreach (array(
    array(true, '08000', 'connection exception'), array(true, '08003', 'connection does not exist'), array(true, '08006', 'connection failure'), array(true, '08S01', 'Communication link failure'),
    array(true, '57P01', 'FATAL:  terminating connection due to administrator command'), array(true, '57P02', 'FATAL:  terminating connection because of crash of another server process'), array(true, '57P03', 'FATAL:  the database system is shutting down'),
    array(true, '57P05', "FATAL:  terminating connection due to idle-session timeout\nserver closed the connection unexpectedly"), array(true, '25P03', "FATAL:  terminating connection due to idle-in-transaction timeout\nserver closed the connection unexpectedly"),
    array(true, '57P05', 'FATAL:  terminating connection due to idle-session timeout'), array(true, '25P03', 'FATAL:  terminating connection due to idle-in-transaction timeout'),
    array(true, '25P04', "FATAL:  terminating connection due to transaction timeout\nserver closed the connection unexpectedly"),
    array(true, 'HY000', 'General error: 7 server closed the connection unexpectedly'), array(true, 'HY000', 'General error: 7 no connection to the server'), array(true, 'HY000', 'General error: 7 FATAL:  terminating connection due to administrator command'),
    array(true, 'HY000', 'General error: 7 could not receive data from server: Connection timed out'), array(true, 'HY000', 'General error: 7 could not send data to server: No route to host'),
    array(true, 'HY000', 'General error: 7 SSL SYSCALL error: EOF detected'), array(true, 'HY000', 'General error: 7 Broken pipe'), array(true, 'HY000', 'General error: 7 connection to server was lost'), array(true, 'HY000', 'General error: 2006 MySQL server has gone away', 2006),
    array(false, '42601', "ERROR:  syntax error at or near \"pipe\"\nLINE 1: SELECT Broken pipe"), array(false, '22P02', 'ERROR:  invalid input syntax for type integer: "SSL SYSCALL error"'),
    array(false, '23505', "ERROR:  duplicate key value violates unique constraint \"nn_kv_pkey\"\nDETAIL:  Key (k)=(no connection to the server) already exists."),
    array(false, '23502', "ERROR:  null value in column \"v\" violates not-null constraint\nDETAIL:  Failing row contains (1, server closed the connection unexpectedly, null)."),
    array(false, '57014', 'ERROR:  canceling statement due to statement timeout'), array(false, '55P03', 'ERROR:  canceling statement due to lock timeout'), array(false, '40P01', 'ERROR:  deadlock detected'),
    array(false, '25P02', 'ERROR:  current transaction is aborted, commands ignored until end of transaction block'),
    array(false, 'HY000', "General error: 1366 Incorrect integer value: 'Broken pipe' for column 'n' at row 1", 1366), array(false, 'HY000', 'General error: 1205 Lock wait timeout exceeded; try restarting transaction', 1205),
) as $error) {
    $want = array_shift($error);
    if ($db->lost(new PgError(...$error)) !== $want) $out['misjudged'][] = $error;
}

// 六、语句撞上断线。没开事务：坏连接一律丢掉，只读语句换新连接重试一次，写语句可能已经执行过，不重发；
// 原始 PDO 开的事务：丢掉坏连接，不重试；受管事务：坏连接留到 commit() 再丢，否则后面的语句会换上新连接、脱离事务单独提交。
// 查主键也是只读语句，没开事务时一样重试，跟在后面的写语句只在新连接上发一次；但在原始 PDO 开的事务里它不丢坏连接，留给后面的写语句丢
$statements = array(
    'read, sql_find_one()' => static fn(PgDb $db) => $db->sql_find_one("SELECT v FROM nn_kv WHERE k = 'a'") ?: false,
    'read, sql_find()' => static fn(PgDb $db) => $db->sql_find("SELECT v FROM nn_kv WHERE k = 'a'") ?: false,
    'read, prepare_execute()' => static fn(PgDb $db) => ($stmt = $db->prepare_execute('SELECT v FROM nn_kv WHERE k = ?', array('a'))) ? ($stmt->fetchAll() ?: false) : false,
    'read, exec()' => static fn(PgDb $db) => $db->exec("SELECT v FROM nn_kv WHERE k = 'a'"),
    'read, primaryKeys()' => static fn(PgDb $db) => $db->primaryKeys('kv') ?: false,
    'write, prepare_execute()' => static fn(PgDb $db) => $db->prepare_execute('INSERT INTO nn_vod (name) VALUES (?)', array('sent')),
    'write, exec() looking up the key first' => static fn(PgDb $db) => $db->exec("INSERT INTO nn_vod (name) VALUES ('sent')"),
    'write, exec() with RETURNING' => static fn(PgDb $db) => $db->exec("INSERT INTO nn_vod (name) VALUES ('sent')"),
    'write, replace() looking up the key first' => static fn(PgDb $db) => db_table('vod')->replace(array('vid' => 90, 'name' => 'sent')),
);
$sent = static fn(): int => (int)$saved("SELECT count(*) FROM nn_vod WHERE name = 'sent'")[0];
foreach ($statements as $name => $run) {
    foreach (array('no transaction', 'no transaction, new connection lost too', 'raw transaction', 'managed transaction') as $case) {
        // vid 90 事先就在：replace() 要是拿不到主键、按普通 INSERT 执行，会撞主键失败
        $raw->exec("DELETE FROM nn_vod WHERE name = 'sent'; INSERT OR REPLACE INTO nn_vod (vid, name) VALUES (90, 'old')");
        App::set('db', $db = new PgDb($one));
        str_contains($name, 'RETURNING') ? $db->autoIdColumn('nn_vod') : $db->connect();
        if ($case === 'raw transaction') $db->wlink->beginTransaction();
        if ($case === 'managed transaction') $db->beginTransaction();
        $db->wlink->kill($pgsql());
        if (str_contains($case, 'lost too')) $db->nextDies = array($pgsql());
        $hit = array($run($db) !== false, $db->wlink === null, $db->connects, $sent());
        if ($case === 'managed transaction') array_push($hit, $run($db) !== false, $db->connects, $db->commit(), $db->wlink === null);
        $out['lost'][] = array($name, $case, $hit, array($run($db) !== false, $db->connects, $db->inTransaction(), $sent()));
    }
}
foreach (array('beginTransaction()' => static fn(PgDb $db) => $db->beginTransaction(), 'primaryKeys()' => static fn(PgDb $db) => $db->primaryKeys('kv') !== array()) as $name => $run) {
    $db = new PgDb($one);
    $db->connect()->kill($pgsql());
    $db->nextDies = array($pgsql());
    $out['two lost'][$name] = array($run($db), $db->wlink === null, $db->beginTransaction(), $db->sql_find_one("SELECT v FROM nn_kv WHERE k = 'a'"), $db->connects, $db->commit());
}
$raw->exec("DELETE FROM nn_vod WHERE name = 'sent'");
$db = new PgDb($one);
$db->connect()->kill($pgsql());
$db->nextDies = array($pgsql(), $pgsql());
$out['three lost'] = array($statements['write, exec() looking up the key first']($db), $db->wlink === null, $db->connects, $sent());

// 七、事务里有语句出错、调用方没理会：commit() 要返回 false，不算写过库；连接没坏，下一个事务接着用
$failures = array(
    'sql_find_one()' => static fn(PgDb $db) => $db->sql_find_one('SELECT nope FROM nn_kv'),
    'sql_find()' => static fn(PgDb $db) => $db->sql_find('SELECT nope FROM nn_kv'),
    'exec()' => static fn(PgDb $db) => $db->exec("INSERT INTO nn_kv (k, v) VALUES ('a', 'again')"),
    'prepare_execute()' => static fn(PgDb $db) => $db->prepare_execute('INSERT INTO nn_kv (k, v) VALUES (?, ?)', array('a', 'again')),
    'key lookup' => static function (PgDb $db): bool {
        Pg::$failLookups = 1;
        return $db->primaryKeys('link') !== array();
    },
);
foreach ($failures as $name => $fail) {
    $db = new PgDb($one);
    $db->rwStickySeconds = 60;
    $db->beginTransaction();
    $db->exec("INSERT INTO nn_kv (k, v) VALUES ('half', '1')");
    $link = $db->wlink;
    $failed = $fail($db);
    $db->forgetWrites(); // 上面的 INSERT 自己也会记一次写入，这里只看 commit()
    $state = array($failed, $db->commit(), $db->sticky(), $db->inTransaction(), $saved("SELECT k FROM nn_kv WHERE k = 'half'"));
    $next = array($db->beginTransaction(), $db->exec("INSERT INTO nn_kv (k, v) VALUES ('whole', '1')"), $db->commit(), $db->sticky(), $db->wlink === $link, $saved("SELECT k FROM nn_kv WHERE k = 'whole'"));
    $raw->exec("DELETE FROM nn_kv WHERE k = 'whole'");
    $out['aborted'][$name] = array($state, $next);
}
$out['logged'] = str_contains(implode('', array_map('file_get_contents', glob($site . '/log/*/db_error.php') ?: array())), 'txAborted');
$db = new PgDb($one);
$db->beginTransaction();
$db->exec('SAVEPOINT sp');
$out['savepoint'] = array($failures['exec()']($db), $db->exec('ROLLBACK TO SAVEPOINT sp') !== false, $db->exec("INSERT INTO nn_kv (k, v) VALUES ('after savepoint', '1')"), $db->commit(), $saved("SELECT k FROM nn_kv WHERE k = 'after savepoint'"));
echo json_encode($out);
PHP, $site);
        $is($got['keys'], array(
            'not connected yet' => array(0, array('k'), 1),
            'connection down, then back' => array(array(), array('k')),
            'lookup failed, then fine' => array(array(), array('k')),
            'later lookups' => array(array('k'), array('k'), array(), array(), '', 1),
            'same table name in another database' => array('id'),
        ), 'PostgreSQL primary keys');
        $is($got['first replace'], array(0, 0, array('2')), 'replace() twice as the first statements of a connection');
        $auto = PHP_VERSION_ID < 80400 ? 0 : 48; // 8.4 以前遇到 \' 不改写语句，取不到自增 ID，见 PdoDriver::insertReturningSql()
        $is($got['ids'], array(
            'insert, text key' => 0, 'replace, text key exists' => 0, 'insert, auto key' => 1, 'replace, auto key exists' => 1, 'replace, new auto key given' => 40,
            'replace, key columns only' => 0, 'replace, the same key columns' => 0, 'exec, text key' => 0, 'exec, auto key' => 41, 'exec, upper case and semicolon' => 42, 'exec, quoted table' => 1,
            'exec, text that looks like SQL' => 43, 'exec, duplicate ignored' => 0, 'exec, own RETURNING' => 0, 'exec, question mark outside text' => 0, 'exec, two statements' => 0, 'exec, trailing backslash' => $auto, 'exec, update' => 2,
        ), 'ids returned inside one PostgreSQL transaction');
        $is($got['commit'], array(true, '', 0), 'that transaction: committed, driver error, SELECT LASTVAL() calls');
        $is($got['rows'], array(array('a=2', 'first=2', 'raw=1'), array('one again', 'forty', 'raw', 'upper', 'a; RETURNING "b" ? it\'s :c', 'own', 'marked', 'first', 'second', 'C:\\'), array(1), array('quoted')), 'rows it saved');

        $where = ' WHERE "rank"=0 AND "name" LIKE \'%raw%\' AND "vid" IN (40,41) AND "note" IS NULL';
        $is($got['read'], array(array(array('vid' => 41)), array('name' => 'raw'), 1), 'find(), find_one() and count() on PostgreSQL');
        $is(array_map(static fn(string $sql): string => (string)preg_replace('/ +/', ' ', $sql), $got['read sql']), array(
            'SELECT "vid" FROM "nn_vod"' . $where . ' ORDER BY "rank" DESC ,"vid" ASC LIMIT 10 OFFSET 0',
            'SELECT "name" FROM "nn_vod"' . $where . ' ORDER BY "rank" DESC ,"vid" ASC LIMIT 1',
            'SELECT COUNT(*) AS n FROM "nn_vod"' . $where,
        ), 'the SQL they sent');
        $mysql = array(' WHERE `rank` > 2 AND `cid` IN (1,2) AND `pid`=3 AND `note` IS NULL', ' ORDER BY `rank`  DESC ,`vid`  ASC ', '`rank`=`rank`+1,`cid`=2', '(`rank`) VALUES (1)', '`a"b``c`');
        $pgsql = array_map(static fn(string $sql): string => str_replace('`', '"', $sql), array_slice($mysql, 0, 4));
        $pgsql[] = '"a""b`c"';
        $is($got['parts'], array('pgsql' => $pgsql, 'mysql' => $mysql, 'current site' => $mysql, 'no connection' => $mysql), 'conditions, sorting, assignments, insert lists and names');

        $is(count($got['dead']), 8, 'dead connections checked');
        foreach ($got['dead'] as list($case, $pending, $state, $next, $connects)) {
            $is($pending, str_contains($case, 'pending'), "{$case}: rollback pending before the connection died");
            $is($state, array(false, true, false, false), "{$case}: result, link dropped, still in a transaction, rollback still pending");
            $is(array($next, $connects), array(true, 2), "{$case}: next transaction saved, connections opened");
        }
        $is($got['refused'], array(false, true, false, 1), 'commit refused on a working connection: result, link kept, still in a transaction, connections opened');
        $is($got['retry'], array('done', 2, 2, false, array('retried=2', 'run 2=1')), 'transaction() after a disconnect: result, runs, connections opened, still in a transaction, rows saved');

        $is($got['misjudged'], array(), 'errors wrongly taken for a lost connection, or the reverse');
        $is(count($got['lost']), 36, 'statements run on a lost connection');
        $lookups = array( // 先查主键的语句，和下面同类语句不一样的结果
            'read, primaryKeys()' => array(
                'raw transaction' => array(array(false, false, 1, 0), array(false, 1, true, 0)),
            ),
            'write, exec() looking up the key first' => array(
                'no transaction' => array(array(true, false, 2, 1), array(true, 2, false, 2)),
                'no transaction, new connection lost too' => array(array(true, false, 3, 1), array(true, 3, false, 2)),
            ),
            'write, replace() looking up the key first' => array(
                'no transaction' => array(array(true, false, 2, 1), array(true, 2, false, 1)),
                'no transaction, new connection lost too' => array(array(false, false, 3, 0), array(true, 3, false, 1)),
            ),
        );
        foreach ($got['lost'] as list($name, $case, $hit, $next)) {
            $write = str_starts_with($name, 'write');
            $want = ($lookups[$name] ?? array()) + array(
                'no transaction' => $write ? array(array(false, true, 1, 0), array(true, 2, false, 1)) : array(array(true, false, 2, 0), array(true, 2, false, 0)),
                'no transaction, new connection lost too' => $write ? array(array(false, true, 1, 0), array(false, 2, false, 0)) : array(array(false, true, 2, 0), array(true, 3, false, 0)),
                'raw transaction' => array(array(false, true, 1, 0), array(true, 2, false, (int)$write)),
                'managed transaction' => array(array(false, false, 1, 0, false, 1, false, true), array(true, 2, false, (int)$write)),
            );
            $is($hit, $want[$case][0], "{$name}, {$case}: succeeded, link dropped, connections opened, rows written" . ($case === 'managed transaction' ? '; the next statement in it, connections opened, commit, link dropped' : ''));
            $is($next, $want[$case][1], "{$name}, {$case}, the statement after that: succeeded, connections opened, still in a transaction, rows written");
        }
        $is($got['two lost'], array_fill_keys(array('beginTransaction()', 'primaryKeys()'), array(false, true, true, array('v' => '2'), 3, true)), 'losing two connections in a row: result, link dropped, next beginTransaction(), a read in it, connections opened, commit');
        $is($got['three lost'], array(false, true, 3, 0), 'exec() losing two connections while looking up the key and a third while inserting: result, link dropped, connections opened, rows written');
        $is(array_keys($got['aborted']), array('sql_find_one()', 'sql_find()', 'exec()', 'prepare_execute()', 'key lookup'), 'aborted transactions checked');
        foreach ($got['aborted'] as $name => list($state, $next)) {
            $is($state, array(false, false, false, false, array()), "{$name} failed inside a transaction: its result, commit, counted as a write, still in a transaction, rows saved");
            $is($next, array(true, 0, true, true, true, array('whole')), "{$name} failed inside a transaction, the next transaction: begin, insert, commit, counted as a write, same link, rows saved");
        }
        $is($got['logged'], true, 'db_error says why the commit was refused');
        $is($got['savepoint'], array(false, true, 0, true, array('after savepoint')), 'transaction rescued by a savepoint: failed insert, rollback to it, next insert, commit, rows saved');

        // 八、读写分离：节点熔断期间不再向它建连接；连接池不收不是自己借出的连接
        $got = $runChildPhp(<<<'PHP'
foreach (array('PdoDriver', 'ConnectionPool', 'ProxyDriver') as $f) require_once "$root/core/db/$f.php";
App::set('conf', array('log_path' => $site . '/log/', 'cache_path' => $site . '/cache/'));
class Proxy extends ProxyDriver { public function read(): ?PDO { return $this->getReadLink(); } }
foreach (array('master', 'replica') as $side) (new PDO("sqlite:$site/$side.db"))->exec("CREATE TABLE mark (side TEXT); INSERT INTO mark VALUES ('$side')");
$conf = array('type' => 'sqlite', 'rw_split' => true, 'master' => array('name' => "$site/master.db"), 'slaves' => array(array('name' => "$site/replica.db")));
$side = static fn(?PDO $link) => $link ? $link->query('SELECT side FROM mark')->fetchColumn() : null;
$out = array();
// 只有主库的连接池，还给它一条自己没借出过、连着从库的连接
$pool = new ConnectionPool(array('slaves' => array()) + $conf);
$foreign = new PDO("sqlite:$site/replica.db");
$pool->put($foreign);
$link = $pool->getRead();
$out['foreign link'] = array($link === $foreign, $side($link));
$pool->put($link);
$out['own read link'] = $pool->getRead() === $link;
$write = $pool->getWrite();
$pool->put($write);
$out['own write link'] = array($pool->getRead() === $write, $pool->getWrite() === $write);

$proxy = new Proxy($conf);
$link = $proxy->read();
$out['all nodes fine'] = array($side($link), $proxy->read() === $link);
$proxy->close();
$out['next request'] = (new Proxy($conf))->read() === $link;
$pool = new ConnectionPool($conf);
$break = static function (string $node) use ($pool, $site): void { for ($i = 0; $i < 5; $i++) $pool->reportError(md5("||$site/$node.db") . 'R'); };
$break('replica');
$out['replica down'] = $side((new Proxy($conf))->read());
$break('master');
$proxy = new Proxy($conf);
$out['all read nodes down'] = array($side($proxy->read()), $proxy->sql_find_one('SELECT side FROM mark'));
$proxy = new Proxy($conf);
$link = $proxy->connect();
$out['all read nodes down, master already connected'] = array($proxy->read() === $link, $proxy->sql_find_one('SELECT side FROM mark'));
echo json_encode($out);
PHP, $site);
        $is($got, array(
            'foreign link' => array(false, 'master'),
            'own read link' => true,
            'own write link' => array(false, true),
            'all nodes fine' => array('replica', true),
            'next request' => true,
            'replica down' => 'master',
            'all read nodes down' => array(null, false),
            'all read nodes down, master already connected' => array(true, array('side' => 'master')),
        ), 'connection pool and read routing');
    } finally {
        rmdir_recusive($site);
    }
});

// =========================================================================
// P98: 共享缓存只写前台地址；命令行引导不清空整档设置，缩略图批量能走完片库；五个列表路由的整页缓存键有界；主题模板的钩子白名单；{php} 块进不了编辑和下载；
//      {block:} 属性按字面量传递；三份服务器配置样例；海报页全选、播放器弹窗、栏目和 SEO 表单；栏目分页缓存带内容版本；清空数据连带附属表
// =========================================================================
runProperty('P98', 'Front URLs in shared caches, CLI boot keeps settings, thumbnail batches advance, bounded list page keys, theme hook allowlist, {php} and {block:} handling, server samples, admin forms, versioned id pages and full data clearing', 1, static function (PropRng $r, int $t) use ($runChildPhp) {
    $json = static fn($v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $is = static function ($got, $want, string $what) use ($json): void {
        propAssert($got === $want, $what . ': got ' . $json($got) . ', expected ' . $json($want));
    };
    $root = rtrim(APP_PATH, '/\\');
    $site = sys_get_temp_dir() . '/p98_' . getmypid() . '_' . bin2hex(random_bytes(4));
    foreach (array('data', 'plugins/demo/hook', 'runtime/cache', 'runtime/log', 'runtime/tmp', 'upload/thumb', 'theme/demo/html', 'template/demo/html') as $dir) mkdir("$site/$dir", 0755, true);
    try {
        // 1. 这些行会进共享缓存：由后台页面触发填充时（url_access=TRUE）也只能是前台地址，不能带出改名后的后台入口
        $got = $runChildPhp(<<<'PHP'
foreach (array('core/func/url.php', 'core/func/param.php') as $f) require_once $root . '/' . $f;
define('IN_ADMIN', true);
define('IN_CMD', true);
function cache_get($k) { return array(); }
function kv_get($k) { return null; }
list($url_access, $gid, $grouplist) = array(TRUE, 1, array(1 => array('gid' => 1, 'name' => 'g')));
App::set('conf', array('admin_entry' => 'door-7f3a.php', 'url_rewrite_on' => 1, 'path' => './', 'route' => array('vod' => 'vods', 'art' => 'arts', 'tag' => 'tags')) + (array)include $root . '/core/config/config.default.php');
$catelist = array(1 => array('cid' => 1, 'name' => 'c', 'url' => 'lists-1.html'));
$vod = $art = array('vid' => 5, 'aid' => 6, 'cid' => 1, 'create_date' => 1, 'pic' => '', 'tag' => '{"3":"t"}');
\App\Service\Content\VideoService::format($vod, true);
\App\Service\Content\ArtService::format($art);
$user = array('uid' => 7, 'gid' => 1, 'create_ip' => 0, 'login_ip' => 0);
\App\Service\Account\UserService::format($user);
$tags = new ReflectionMethod(\App\Service\Content\VideoService::class, 'buildTagUrls');
PHP_VERSION_ID < 80100 and $tags->setAccessible(true);
echo json_encode(array(url('tags-3', '', TRUE), $vod['url'], $vod['tag_url'][0]['url'], $tags->invoke(null, '{"3":"t"}')[0]['url'], $art['url'], $art['tag_url'][0]['url'], $user['url']));
PHP, $site);
        $is($got, array('/door-7f3a.php?0=tags&1=3', 'vods-5.html', 'tags-3.html', 'tags-3.html', 'arts-6.html', 'tags-3.html', 'member.html'), 'URLs formatted inside the admin area (the first one is a real admin link)');

        // 3. 五个列表路由：整页缓存键只由校验过的参数组成；页码超过上限直接 404，不碰缓存
        function_exists('PropPages\message') || eval('namespace PropPages;
            function message($code, $message, $extra = array()) { throw new \PropSignal("message", $code, is_array($message) ? json_encode($message) : (string)$message); }
            function _include($path) { throw new \PropSignal("include", 0, basename($path)); }
            function http_response_code($code) { $GLOBALS["prop_page"][1] = $code; return true; }
            function page_cache_start($key) { $GLOBALS["prop_page"][0] = $key; return true; }
            class TypeBuild { public static function build(...$args) { $GLOBALS["prop_page"][2] = "built"; return array("redirect" => "/last", "cid" => 1, "totalpage" => 3); } }');
        $noise = array('keyword=' . $r->str(1, 9, 'abcxyz0189'), 'p=' . $r->range(1, 99), '63=' . $r->str(1, 5, 'abc'), '5=' . $r->str(1, 5, 'abc'), 'utm_source=' . $r->str(1, 9, 'abcxyz0189'), 'a[]=1', 'hit=hits', 'page=3');
        foreach (array(0, 1, 2, 3) as $rewrite) {
            propSandbox(null, array('url_rewrite_on' => $rewrite, 'path' => '/', 'listsize' => 5, 'api_on' => 1, 'route' => array('type' => 'types', 'cate' => 'cates', 'list' => 'lists', 'tag' => 'tags')), array(), static function () use ($r, $is, $json, $rewrite, $noise): void {
                // 返回 [整页缓存键（没查缓存为 null）, HTTP 状态码, 走到哪一步]；$_REQUEST 的来法与 core.php 相同
                $open = static function (string $file, string $path, string $query = '', bool $api = false) use ($rewrite): array {
                    $uri = '/' . ($path === '' ? '' : array('?' . $path . '.html', $path . '.html', strtr($path, '-', '/') . '.html', strtr($path, '-', '/'))[$rewrite]);
                    $query === '' || $uri .= (str_contains($uri, '?') ? '&' : '?') . $query;
                    $_SERVER['REQUEST_URI'] = $uri;
                    parse_str((string)parse_url($uri, PHP_URL_QUERY), $_GET);
                    $conf = App::get('conf');
                    $_REQUEST = xn_request_merge(xn_url_parse($uri, $conf), $_GET);
                    $GLOBALS['prop_page'] = array(null, 200, 'cached');
                    $code = 'namespace PropPages;' . strtr((string)file_get_contents(APP_PATH . "route/{$file}.php"), array('<?php' => '', '\App\Service\Front\TypeService::build(' => 'TypeBuild::build('));
                    try {
                        (static function (string $__code, array $__vars): void { extract($__vars); eval($__code); })($code, array('conf' => $conf, 'json' => $api, 'uid' => 0, 'gid' => 0, 'route' => param(0, 'index'), 'catelist' => array(), 'areaarray' => array(), 'yeararray' => array(), 'langarray' => array()));
                    } catch (PropSignal $e) {
                        $GLOBALS['prop_page'][2] .= '>' . $e->kind . ':' . $e->getMessage();
                    }
                    return $GLOBALS['prop_page'];
                };
                $sorts = static fn(string $route): array => array("$route-1", "$route-2", "$route-1-2", "$route-1-5", "$route-1-1-hits", "$route-1-1-hits_day", "$route-1-1-hits_week", "$route-1-1-hits_month", "$route-1-2-hits");
                foreach (array(
                    // 路由 => [各不相同的页面, 与前一组某页相同的其他写法, 键前缀, 超过上限的页]
                    'index' => array(array('', 'index-2', 'index-5'), array('index' => '', 'index-0' => '', 'index-1' => '', 'index-2x' => 'index-2'), 'page_index_', 'index-6'),
                    'list' => array($sorts('lists'), array('lists-1-1' => 'lists-1', 'lists-1-0' => 'lists-1', 'lists-1x-1-nope' => 'lists-1', 'lists-1-2-HITS' => 'lists-1-2'), 'page_list_', 'lists-1-6'),
                    'category' => array($sorts('cates'), array('cates-1-1' => 'cates-1', 'cates-1x-1-nope' => 'cates-1'), 'page_cate_', 'cates-1-6'),
                    'type' => array(array('types', 'types-1', 'types-2', 'types-1-5', 'types-1_a__', 'types-1__2024_', 'types-1___a', 'types-1____hits'), array('types-1____' => 'types-1', 'types-1_____junk_x' => 'types-1', 'types-1_%61__' => 'types-1_a__'), 'page_type_', 'types-1-6'),
                    'tag' => array(array('tags-list', 'tags-list-2', 'tags-5', 'tags-6', 'tags-5-2'), array('tags-list-1' => 'tags-list', 'tags-5-1' => 'tags-5', 'tags-5x' => 'tags-5'), 'page_tag_', 'tags-5-6'),
                ) as $file => list($pages, $same, $prefix, $beyond)) {
                    $keys = array();
                    foreach ($pages as $path) {
                        $first = $open($file, $path);
                        propAssert(is_string($first[0]) && str_starts_with($first[0], $prefix) && array($first[1], $first[2]) === array(200, 'cached'), "mode {$rewrite}: /{$path} ended as " . $json($first));
                        $keys[$path] = $first[0];
                        // 单个无关参数，以及全部一起加上
                        foreach (array_merge($noise, array(implode('&', $noise))) as $query) $is($open($file, $path, $query), $first, "mode {$rewrite}: /{$path} with {$query}");
                    }
                    $is(count(array_unique($keys)), count($pages), "mode {$rewrite}: different pages of route/{$file}.php with their own cache entry");
                    foreach ($same as $path => $as) $is($open($file, (string)$path)[0], $keys[$as], "mode {$rewrite}: the cache entry of /{$path}, another way to write /{$as}");
                    $is($open($file, $pages[0], '', true)[0] !== $keys[$pages[0]], true, "mode {$rewrite}: the JSON response of route/{$file}.php has its own cache entry");
                    $is($open($file, $beyond, $r->pick($noise)), array(null, 404, 'cached>include:404.html'), "mode {$rewrite}: /{$beyond} is above listsize");
                }
                // cid 查询参数只在地址里没写栏目时有用；其余四个路由不认它
                $is($open('type', 'types', 'cid=3')[0], $open('type', 'types-3')[0], "mode {$rewrite}: /types?cid=3 and /types-3");
                $is($open('type', 'types-1', 'cid=3')[0], $open('type', 'types-1')[0], "mode {$rewrite}: /types-1 with cid=3");
                foreach (array('index' => '', 'list' => 'lists-1', 'category' => 'cates-1', 'tag' => 'tags-5') as $file => $path) $is($open($file, $path, 'cid=' . $r->range(2, 99)), $open($file, $path), "mode {$rewrite}: /{$path} with cid");
                // 筛选接口翻过头时返回空列表和 redirect，同样不进缓存
                $far = $open('type', 'types-1-6', '', true);
                propAssert($far[0] === null && $far[1] === 200 && str_starts_with($far[2], 'built>message:') && str_contains($far[2], '"redirect":"\/last"'), "mode {$rewrite}: the filter API above listsize ended as " . $json($far));
            });
        }

        // 4. 主题模板只能展开前台视图钩子，其余标记换成空格；后台模板和 PHP 源码照旧
        $used = array();
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/template", FilesystemIterator::SKIP_DOTS)) as $file) {
            if ('html' === $file->getExtension() && preg_match_all('/<!--\{hook\s+(\S+?)\}-->/', (string)file_get_contents((string)$file), $m)) $used += array_flip($m[1]);
        }
        propAssert(isset($used['head_end.php'], $used['foot_end.php'], $used['vod_box_item.php']), 'the hooks of the shipped themes were not found');
        $open = array_unique(array_merge(array_keys($used), array('art_x.php', 'list_x.php', 'cate_x.php', 'search_x.php', 'tag_x.php', 'page_x.php', 'nav_x.php', 'sidebar_x.php', 'tpl_x.php')));
        $closed = array('admin_menu_end.php', 'model_kv_kv_get_end.php', 'route_index_start.php', 'core_x.php', 'api_x.php', 'install_x.php', 'index_inc_end.php', 'Head_end.php', 'x_head_end.php');
        file_put_contents("$site/plugins/demo/conf.json", '{"name":"demo","version":"1.0","installed":1,"enable":1}');
        foreach (array_merge($open, $closed) as $name) file_put_contents("$site/plugins/demo/hook/$name", "<?php exit;?>[{$name}]" . ($name === 'foot_end.php' ? '<!--{hook admin_menu_end.php}-->' : ''));
        file_put_contents("$site/plugins/demo/hook/model_x.php", "<?php exit;\n\$hooked = 1;\n");
        file_put_contents("$site/names.json", json_encode(array(array_values($open), $closed)));
        $got = $runChildPhp(<<<'PHP'
App::set('conf', array('cache_path' => "$site/runtime/cache/", 'log_path' => "$site/runtime/log/"));
$addon = \App\Service\System\AddonService::class;
$out = array();
foreach (json_decode(file_get_contents("$site/names.json"), true) as $k => $names) {
    foreach ($names as $name) $out[$k][$name] = array($addon::inlineHookMarkers("a<!--{hook {$name}}-->b", true), $addon::inlineHookMarkers("a<!--{hook {$name}}-->b"));
}
$out['spliced'] = $addon::inlineHookMarkers('<<!--{hook admin_menu_end.php}-->?php echo 1;', true);
$out['source'] = $addon::inlineHookMarkers("<?php\n// hook model_x.php\n");
echo json_encode($out);
PHP, $site);
        foreach ($got[0] as $name => list($theme, $admin)) {
            propAssert(str_contains($theme, "[{$name}]") && str_contains($admin, "[{$name}]"), "{$name} is not expanded: " . $json(array($theme, $admin)));
            propAssert(!str_contains($theme, '[admin_menu_end.php]'), "a theme reaches an admin hook through {$name}");
        }
        foreach ($got[1] as $name => list($theme, $admin)) propAssert($theme === 'a b' && str_contains($admin, "[{$name}]"), "{$name} in a theme and in an admin page: " . $json(array($theme, $admin)));
        propAssert(!str_contains($got['spliced'], '<' . '?php') && str_contains($got['source'], '$hooked = 1;'), 'a blocked marker joins its neighbours, or source hooks are gone: ' . $json($got));

        // 5. {php} 块（不带冒号、可以不闭合）：后台保存和主题下载都拒绝；渲染时仍由 tpl_allow_php 决定，不能让整页消失
        $lex = \App\Service\System\LexicalSafetyService::class;
        $tpl = \App\Service\System\TemplateService::class;
        foreach (array('{php}echo 1;{/php}', "<p>x</p>\n{php}\n\$a = 1;\n{/php}", 'x{php}echo 1;', '{PHP}echo 1;{/PHP}') as $code) {
            $is(array_column($lex::scanTemplate($code), 'kind'), array('php_block'), 'scanTemplate() on ' . $code);
            $is($lex::scanTemplate($code, true), array(), 'the render-time scan of ' . $code);
            propAssert($tpl::legacyRegexFindings($code) !== array(), 'legacyRegexFindings() passes ' . $code);
            file_put_contents("$site/theme/demo/html/index.html", $code);
            propAssert(str_contains($tpl::extractedThemeError("$site/theme", 'demo'), 'index.html'), 'a downloaded theme may contain ' . $code);
        }
        foreach (array('<p>{$video.name}</p>', '{if:$video.vid}php{/if} {/php}', '{ php }') as $code) {
            propAssert($lex::scanTemplate($code) === array() && $tpl::legacyRegexFindings($code) === array(), 'a harmless template is rejected: ' . $code);
            file_put_contents("$site/theme/demo/html/index.html", $code);
            $is($tpl::extractedThemeError("$site/theme", 'demo'), '', 'a downloaded theme with ' . $code);
        }

        // 6. {block:} 的属性是字面量：后面几轮标签替换不能改写它，也不能在值里第一个 } 处把标签截断
        $attrs = array('{$cate.name}', "{if:'x' == '[b]'}z{/if}", '{h:$cate.name}', "it's \\ {\$cate} {\$video.name}", '$x {loop:$data[\'list\'] $v}y{/loop}', 'a?>b');
        for ($i = 0; $i < 40; $i++) $attrs[] = implode('', array_map(static fn(): string => $r->pick(array('a', ' ', "'", '\\', '$x', '{$cate}', '{$video.name}', '{h:$cate.name}', '{if:1}', '{else}', '{/if}', '[b]', '//', '#', '&amp;', '字', '<b>')), range(1, $r->range(1, 6))));
        file_put_contents("$site/attrs.json", json_encode($attrs));
        $got = $runChildPhp(<<<'PHP'
foreach (array('core/func/url.php', 'core/func/param.php', 'core/func/file.php', 'core/model/view.php') as $f) require_once $root . '/' . $f;
function block_vod_list($config) { $GLOBALS['passed'][] = $config; return array('n' => 'x', 'list' => array(array('n' => 1), array('n' => 2))); }
// 放在主题目录里，内容闸和编译后的复检才会生效
$render = static function (string $code, int $php = 0) use ($site): array {
    static $n = 0;
    App::set('conf', $GLOBALS['conf'] = array('tpl_allow_php' => $php, 'cache_path' => "$site/runtime/cache/", 'log_path' => "$site/runtime/log/", 'disabled_addons' => 1));
    file_put_contents($file = "$site/template/demo/html/t" . ++$n . '.html', $code);
    $GLOBALS['passed'] = array();
    $cate = array('name' => 'c');
    ob_start();
    include _file($file);
    return array(trim(ob_get_clean()), $GLOBALS['passed']);
};
$out = array('attrs' => array());
foreach (json_decode(file_get_contents("$site/attrs.json"), true) as $value) $out['attrs'][] = $render('[{block:vod_list title="' . $value . '" cid="2"}<b>{$data.n}</b>{/block}]{$cate.name}');
$out['plain'] = $render('{block:vod_list cid="1" pagesize="5"}{loop:$data[\'list\'] $v}{if:$v.n == 2}<i>{$v.n}</i>{/if}{/loop}{/block}{block:vod_list}{$data.n}{/block}');
$out['unknown'] = $render('{block:no_such_block a="1"}<b>y</b>{/block}');
$out['php off'] = $render('<b>k</b>{php}echo 7;{/php}');
$out['php on'] = $render('<b>k</b>{php}echo 7;{/php}', 1);
echo json_encode($out);
PHP, $site);
        foreach ($attrs as $k => $value) $is($got['attrs'][$k], array('[<b>x</b>]c', array(array('title' => $value, 'cid' => '2'))), '{block:} with title="' . $value . '"');
        $is(array($got['plain'], $got['unknown']), array(array('<i>2</i>x', array(array('cid' => '1', 'pagesize' => '5'), array())), array('<b>y</b>', array())), 'ordinary {block:} tags');
        $is(array($got['php off'][0], $got['php on'][0]), array('<b>k</b>', '<b>k</b>7'), 'a page with a {php} block, tpl_allow_php off and on');

        // 7. 服务器配置样例。Apache 的 FilesMatch 默认区分大小写；addons/ 是 plugins/ 的旧目录名，同样不能执行脚本
        $ht = (string)file_get_contents("$root/.htaccess.example");
        propAssert(preg_match('/^<FilesMatch "(.+)">$/m', $ht, $files) === 1 && preg_match_all('/^\h*RewriteRule (\S+) - \[F,L,NC\]$/m', $ht, $rules) > 3, '.htaccess.example has another layout, update this test');
        foreach (array('BACKUP.SQL' => 1, 'Config.Json' => 1, 'dump.tar' => 1, '.env' => 1, 'dockerfile' => 1, 'index.php' => 0, 'LOGO.PNG' => 0, 'app.js' => 0) as $name => $deny) $is(preg_match('~' . $files[1] . '~', $name), $deny, "FilesMatch on {$name}");
        $denies = static fn(array $rules, string $path): bool => (bool)array_filter($rules, static fn(string $re): bool => preg_match('~' . $re . '~i', $path) === 1);
        foreach (array(
            'config/config.php' => true, 'lang/zh_cn.txt' => true, 'model/vod.php' => true, 'deploy/run.txt' => true, 'dev/x.php' => true, 'addons/demo/x.php' => true, 'Addons/demo/x.PHTML' => true, 'plugins/demo/x.php' => true,
            'addons/demo/icon.png' => false, 'plugins/demo/icon.png' => false, 'static/js/admin/vod-poster.js' => false, 'model-1.html' => false, 'devices.html' => false, 'config-1.html' => false,
        ) as $path => $deny) $is($denies($rules[1], $path), $deny, ".htaccess.example refuses {$path}");
        $sample = (string)file_get_contents("$root/.skills/deploy/nginx.conf.example");
        $docker = (string)file_get_contents("$root/docker/nginx.conf");
        foreach (array('nginx.conf.example' => $sample, 'docker/nginx.conf' => $docker) as $name => $text) {
            preg_match_all('/^ {4}location ~\* (\S+) \{\s*deny all;/m', $text, $m); // 只取 server 级的规则，/upload/ 里面还嵌着一条
            foreach (array(
                '/addons/demo/x.php' => true, '/Addons/demo/x.PHP/y' => true, '/addons/demo/x.phtml' => true, '/plugins/demo/x.php' => true, '/template/demo/x.phar' => true, '/runtime/cache/x.php' => true,
                '/addons/demo/icon.png' => false, '/addons/demo/player/index.html' => false, '/plugins/demo/view/js/a.js' => false,
            ) as $path => $deny) $is($denies($m[1], $path), $deny, "{$name} refuses {$path}");
            propAssert(!preg_match('/\(template\|plugins(?:\|runtime)?\)/', $text), "{$name}: a script rule leaves out addons/");
        }
        // L0 配方整段写在注释里：去掉注释符，按 nginx 的规则解释其中的 map
        $at = (int)strpos($sample, '# http 上下文（');
        $l0 = (string)preg_replace('/^# ?/m', '', substr($sample, $at, (int)strpos($sample, '# 上线验证：', $at) - $at));
        $map = static function (string $name, string $value) use ($l0): string {
            propAssert(preg_match('/^map \S+ \$' . $name . ' \{(.*?)\}\h*(?:#.*)?$/ms', $l0, $m) === 1, "the L0 recipe has no \${$name}");
            preg_match_all('/^(?:\h*#.*)$|(?:"([^"]*)"|([\w]+)) (\w+);/m', $m[1], $rows, PREG_SET_ORDER);
            $default = '';
            foreach ($rows as $row) {
                if (!isset($row[3])) continue;
                if ('default' === $row[2]) $default = $row[3];
                elseif ('' === $row[2] && preg_match('/^~(\*?)(.+)$/s', $row[1], $re) ? preg_match('~' . str_replace('~', '\~', $re[2]) . '~' . ($re[1] ? 'i' : ''), $value) === 1 : $value === $row[1] . $row[2]) return $row[3];
            }
            return $default;
        };
        // 设备段与 get_device() 分法一致（手机和微信用同一套 m. 模板）
        $bak = $_SERVER;
        unset($_SERVER['HTTP_VIA'], $_SERVER['HTTP_X_WAP_PROFILE']);
        for ($i = 0; $i < 150; $i++) {
            $_SERVER['HTTP_USER_AGENT'] = $ua = 'Mozilla/5.0 ' . implode(' ', array_map(static fn(): string => $r->pick(array('Windows NT 10.0', 'iPhone', 'iPad', 'ipad', 'PAD', 'HUAWEI pad', 'Android 13', 'Mobile', 'mobile', 'Phone', 'MicroMessenger/8.0', 'micromessenger', 'ipod', 'iPod', 'ThinkPad')), range(1, $r->range(1, 3))));
            $is($map('nncms_is_mobile', $ua), (string)array(0, 1, 2, 1)[get_device()], "L0 device segment for {$ua}");
        }
        $_SERVER = $bak;
        // url() 生成的地址都能进 L0；同一页的其他写法和带查询参数的都不能
        foreach (array(0, 1, 2, 3) as $rewrite) {
            propSandbox(null, array('url_rewrite_on' => $rewrite, 'path' => '/'), array(), static function () use ($r, $is, $map): void {
                foreach (array('lists-1', 'lists-1-2-hits_day', 'vods-' . $r->range(1, 99999), 'plays-1-1-1', 'types-1_' . urlencode('大陆') . '_~2009_' . urlencode('国语') . '_hits', 'tags-list', xn_urlencode('dong_man') . '-list_2') as $path) {
                    $url = '/' . ltrim(url($path, '', FALSE), '/');
                    $is($map('nncms_odd_uri', $url), '0', "L0 takes {$url}");
                    foreach (array(strtr($url, array('?' => '?a=1&')) . (str_contains($url, '?') ? '' : '?a=' . $r->str(1, 5, 'abc12')), '/' . $url, '/x/..' . $url, (string)preg_replace('/s/', '%73', $url, 1)) as $odd) $is($map('nncms_odd_uri', $odd), '1', "L0 leaves {$odd} to PHP");
                }
            });
        }
        $is(array($map('nncms_odd_uri', '/'), $map('nncms_odd_uri', '/index.php'), $map('nncms_odd_uri', '/?keyword=1')), array('0', '0', '1'), 'L0 and the home page');
        foreach (array('0000' => '0', '1000' => '1', '0100' => '1', '0010' => '1', '0001' => '1') as $flags => $skip) $is($map('nncms_skipcache', (string)$flags), $skip, "L0 with the flags {$flags}");
        $active = (string)preg_replace('/^\h*#.*$/m', '', $l0);
        propAssert(preg_match_all('/^\h*fastcgi_cache_key "(.*)";$/m', $active, $m) === 1 && str_contains($m[1][0], '$request_uri') && str_contains($m[1][0], '$nncms_is_mobile'), 'the L0 key mixes up pages or devices: ' . $json($m[1]));
        propAssert(!str_contains($sample, 'X-L0') && !str_contains($active, 'X-FastCGI-Cache'), 'the L0 recipe tells visitors about the cache');
        propAssert(str_contains(substr($sample, 0, $at), 'tpl_mode'), 'the L0 recipe no longer explains the device segment');
        // location 里一旦有 add_header，server 级的安全头就不再继承
        $blocks = 0;
        foreach (array('nginx.conf.example' => $sample, 'docker/nginx.conf' => $docker, 'the L0 recipe' => $l0) as $name => $text) {
            preg_match_all('/\blocation [^{}]*\{[^{}]*\}/', (string)preg_replace(array('/^\h*#.*$/m', '/\bif \([^)]*\) \{[^{}]*\}/'), '', $text), $m);
            foreach (preg_grep('/\badd_header\b/', $m[0]) as $block) {
                $blocks++;
                foreach (array('X-Content-Type-Options', 'X-Frame-Options', 'Referrer-Policy') as $header) propAssert(str_contains($block, "add_header {$header} "), "{$name}: no {$header} in " . strtok($block, '{'));
            }
        }
        propAssert($blocks > 4 && preg_match('/\blocation ~ \^\/index\\\\\.php\(\/\|\$\) \{(?:[^{}]|\{[^{}]*\})*\badd_header X-Frame-Options/', $active) === 1, 'the cached L0 location was not checked');

        // 8、9、11. 后台页面：执行模板里的一段，看真正输出的标记
        $part = static function (string $page, string $from, string $to, string $more, array $vars) use ($root, $site): string {
            $src = (string)file_get_contents("$root/core/admin/html/{$page}.html");
            $at = strpos($src, $from);
            $end = $at === false ? false : strpos($src, $to, $at);
            propAssert($end !== false, "{$page}.html has another layout, update this test");
            file_put_contents($file = "$site/part_" . bin2hex(random_bytes(3)) . '.php', substr($src, $at, $end - $at + strlen($to)) . $more);
            return (static function (string $__file, array $__vars): string {
                extract($__vars);
                ob_start();
                try {
                    include $__file;
                } finally {
                    $html = (string)ob_get_clean();
                }
                return $html;
            })($file, $vars);
        };
        $js = static fn(string $name): string => (string)file_get_contents("$root/static/js/admin/{$name}.js");
        $conf = array('url_rewrite_on' => 0) + (array)include "$root/core/config/config.default.php";
        // 海报页：全选只作用于本表各行，行上的值是视频编号
        $row = array('cid' => 1, 'sticky' => 0, 'url' => '/v', 'name' => 'n', 'cate_name' => 'c', 'pic' => '', 'tag' => '', 'play_from' => '', 'create_date_fmt_ymd' => '');
        $html = $part('vod_poster', '<tbody id="vodlist">', '</tbody>', '', array('conf' => $conf, 'videolist' => array(array('vid' => 12) + $row, array('vid' => '7"x') + $row)));
        $is(preg_match_all('/<input type="checkbox" name="delete" value="([^"]*)">/', $html, $m) ? $m[1] : array(), array('12', '7'), 'poster page row checkboxes');
        propAssert(str_contains((string)file_get_contents("$root/core/admin/html/vod_poster.html"), 'class="checkall"') && preg_match("/var (\w+) = \\$\('\.checkall'\);.*?\\1\.on\('change', function \(\) \{[^}]*rowCheckboxes\(\)\.prop\('checked', this\.checked\);/s", $js('vod-poster')) === 1
            && preg_match("/function rowCheckboxes\(\) \{\s*return jvodlist\.find\('input\[name=\"delete\"\]'\);/", $js('vod-poster')) === 1, 'nothing handles the select-all box of the poster page');
        // 播放器：弹窗 id 不含代码，代码里的点会被选择器当成类名
        $players = array();
        foreach (array('cdn.m3u8', 'mp4', 'a:b') as $k => $code) $players[] = array('from' => $code, 'show' => 's', 'sort' => $k, 'parse' => '', 'status' => 1, 'des' => '', 'tip' => '', 'target' => '', 'ps' => 0);
        $html = $part('set_player', '<tbody id="playerSortBody" class="nn-player-tbody">', '</tbody>', '<?php echo $page_modals; ?>', array('conf' => $conf, 'arrlist' => $players, 'safe_token' => 't'));
        preg_match_all('/data-bs-target="#([^"]*)"/', $html, $target);
        preg_match_all('/<div class="modal fade" id="([^"]*)"/', $html, $modal);
        propAssert(count($players) === count(array_unique($target[1])) && $target[1] === $modal[1] && $target[1] === preg_grep('/^[a-z][\w-]*$/i', $target[1]), 'player edit buttons and dialogs: ' . $json(array($target[1], $modal[1])));
        // 栏目表单：单页一打开就不显示上级分类
        foreach (array(array(array('cate_type' => 2), 'none'), array(array('cate_type' => '1'), 'block'), array(array(), 'block')) as list($vars, $display)) {
            $is(preg_match('/ style="display:(\w+);"/', $part('cate_post', '<div class="col-md-6" id="parent_box"', ';">', '', $vars), $m) ? $m[1] : null, $display, 'the parent category box with ' . $json($vars));
        }
        propAssert(preg_match("/function (\w+)\(\) \{[^}]*#parent_box[^}]*\}\s*\\$\('#cate_type'\)\.on\('change', \\1\);\s*\\1\(\);/", $js('cate-post')) === 1, 'cate-post.js does not match the form when the page loads');
        // SEO 设置：每个表单各有自己的 id 和一个 page
        $html = $part('set_seo', '<div class="tab-content">', '<?php }} ?>', '', array('conf' => $conf, 'safe_token' => 't'));
        $forms = explode('<form ', $html);
        array_shift($forms);
        $is(count($forms), count($conf['seo']), 'SEO forms');
        foreach (array_keys($conf['seo']) as $k => $page) {
            $is(preg_match_all('/<input type="hidden" name="page" value="([^"]*)">/', $forms[$k], $m) ? $m[1] : array(), array((string)$page), "page fields in the SEO form of {$page}");
            propAssert(preg_match('/^class="seo-form" [^>]* id="seo-form-' . $page . '">/', $forms[$k]) === 1, "the SEO form of {$page} opens with " . strtok($forms[$k], "\n"));
        }
        propAssert(preg_match_all('/ id="([^"]*)"/', $html, $m) > count($forms) && count($m[1]) === count(array_unique($m[1])), 'the SEO page repeats an id: ' . $json(array_diff_assoc($m[1], array_unique($m[1]))));
        propAssert(str_contains($js('set-seo'), "$('.seo-form').on('submit'") && str_contains($js('set-seo'), ".prop('disabled', false).text('保存')"), 'set-seo.js does not serve the forms or renames the button after an error');

        // 12. 清空数据：附属表一起清，没建的表跳过
        $extra = array('scheduler_tasks', 'attachments', 'attachment_jobs', 'attachment_items', 'attachment_transfers', 'search_hot', 'ad', 'invitation');
        $clear = static fn(array $missing): array => $runChildPhp('$missing = ' . var_export($missing, true) . ';' . <<<'PHP'
foreach (array('PdoDriver', 'QueryBuilder') as $f) require_once "$root/core/db/$f.php";
foreach (array('config_runtime_set_values', 'kv_set', 'kv_cache_get', 'kv_cache_set', 'cache_get', 'cache_set', 'cache_delete', 'cache_truncate', 'admin_audit_log') as $f) eval("function {$f}(...\$args) { return null; }");
function db_find_table($table) { return !in_array($table, $GLOBALS['missing'], true); }
$db = new class(array('type' => 'mysql', 'master' => array('tablepre' => 'nn_'))) extends PdoDriver {
    public array $cleared = array();
    public function connect(): ?PDO { return null; }
    public function truncate($table) { $this->cleared[] = $table; return true; }
};
App::set('conf', array('agg' => '', 'log_path' => "$site/runtime/log/", 'cache_path' => "$site/runtime/cache/"));
App::set('db', $db);
$res = \App\Service\Admin\SystemMaintenanceService::clearAllData(1, "$site/runtime/cache/");
echo json_encode(array($res['success'], $db->cleared));
PHP, $site);
        list($ok, $cleared) = $clear(array());
        $is(array($ok, array_values(array_diff(array_map(static fn(string $name): string => 'nn_' . $name, $extra), $cleared)), count($cleared) === count(array_unique($cleared))), array(true, array(), true), 'clear all data: success, tables left alone, each table once');
        $absent = array('nn_' . $r->pick($extra), 'nn_' . $r->pick($extra));
        $is($clear($absent), array(true, array_values(array_diff($cleared, $absent))), 'clear all data without ' . implode(', ', $absent));

        if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) return;

        // 2. 真实执行 plugin.php：临时站点里只有 core/ 是链接，数据库用 SQLite
        symlink($root . '/core', $site . '/core');
        copy($root . '/plugin.php', $site . '/plugin.php');
        file_put_contents("$site/data/config.php", '<?php $c = include ' . var_export("$root/core/config/config.default.php", true) . '; $c["cache"]["multi"]["layers"] = array(array("driver" => "static"), array("driver" => "redis", "config" => array("host" => "127.0.0.9", "port" => 2))); return $c;');
        file_put_contents("$site/data/database.php", '<?php return ' . var_export(array('type' => 'proxy', 'master' => array('name' => 'site'), 'proxy' => array('type' => 'sqlite', 'master' => array('name' => "$site/site.db", 'tablepre' => 'nn_'))), true) . ';');
        file_put_contents("$site/watch.php", '<?php set_error_handler(static function ($no, $text) { file_put_contents(__DIR__ . "/notices.txt", $text . "\n", FILE_APPEND); return false; });');
        file_put_contents("$site/plugins/demo/conf.json", '{"name":"demo","version":"1.0","installed":0,"enable":0}');
        file_put_contents("$site/plugins/demo/install.php", <<<'PHP'
<?php
!defined('DEBUG') and exit;
setting_set('one', 1);
website_set('one', 1);
// 整档还没装载时，读和写都要先读库
$GLOBALS['g_setting'] = $GLOBALS['g_website'] = NULL;
$keep = array(setting_get('keep'), website_get('keep'));
$GLOBALS['g_setting'] = $GLOBALS['g_website'] = NULL;
setting_set('two', 2);
website_set('two', 2);
$shape = static fn($conf): array => array($conf['db']['type'] ?? null, $conf['cache']['multi']['layers'][1]['config']['host'] ?? null, $conf['cache']['multi']['layers'][1]['config']['port'] ?? null);
file_put_contents(APP_PATH . 'seen.json', json_encode(array($shape($GLOBALS['conf'] ?? null), $shape($_SERVER['conf']), $shape(App::get('conf')), is_object($GLOBALS['g_multi_cache'] ?? null), is_object($GLOBALS['db'] ?? null), $keep)));
PHP);
        $db = new PDO("sqlite:$site/site.db", null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
        $db->exec('CREATE TABLE nn_kv (k TEXT PRIMARY KEY, v TEXT); CREATE TABLE nn_vod (vid INTEGER PRIMARY KEY, pic TEXT); CREATE TABLE nn_art_aid (aid INTEGER PRIMARY KEY, cid INTEGER); CREATE TABLE nn_vod_vid (vid INTEGER PRIMARY KEY, cid INTEGER)');
        $db->exec('INSERT INTO nn_kv VALUES (\'setting\', \'{"keep":"s"}\'), (\'website\', \'{"keep":"w"}\')');
        $cli = static function (string ...$args) use ($site): string {
            $proc = proc_open(array_merge(array(PHP_BINARY, '-d', 'auto_prepend_file=' . $site . '/watch.php', $site . '/plugin.php'), $args), array(1 => array('pipe', 'w'), 2 => array('redirect', 1)), $pipes, $site, array('NN_REDIS_HOST' => '127.0.0.1', 'NN_REDIS_PORT' => '1') + getenv());
            propAssert(is_resource($proc), 'cannot start plugin.php');
            $out = (string)stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $exit = proc_close($proc);
            propAssert($exit === 0, 'plugin.php ' . implode(' ', $args) . " exited with {$exit}: " . substr($out, 0, 600));
            return $out;
        };
        $cli('install', 'demo');
        $saved = array_map(static fn(string $v): array => (array)json_decode($v, true), $db->query('SELECT k, v FROM nn_kv')->fetchAll(PDO::FETCH_KEY_PAIR));
        $is(array($saved['setting'], $saved['website']), array(array('keep' => 's', 'one' => 1, 'two' => 2), array('keep' => 'w', 'one' => 1, 'two' => 2)), 'settings after an install script wrote two of its own');
        $merged = array('proxy', '127.0.0.1', 1); // database.php 和 NN_REDIS_* 都已并入
        $is(json_decode((string)@file_get_contents("$site/seen.json"), true), array($merged, $merged, $merged, true, true, array('s', 'w')), 'the global $conf, $_SERVER and App copies, $g_multi_cache, $db and old settings inside an install script');
        propAssert(!str_contains((string)@file_get_contents("$site/notices.txt"), 'IN_CMD'), 'core.php defines IN_CMD again');

        // 缩略图：已有的不占名额；失败中间夹着已有的不算连续；连续 5 张失败才跳过该图床其余的图，跳过的也不占名额
        $rows = array_fill(0, 120, 'old');
        array_push($rows, 'dead', 'dead', 'dead', 'dead', 'old', 'dead', 'dead', 'dead', 'dead', 'old', 'empty', 'dead', 'dead', 'dead', 'dead', 'dead', 'dead', 'old', 'local', 'other', 'other', 'other');
        $add = $db->prepare('INSERT INTO nn_vod (pic) VALUES (?)');
        $db->beginTransaction();
        foreach ($rows as $k => $kind) {
            $pic = array('local' => '/upload/a.jpg?from=http', 'other' => "http://127.0.0.2/{$k}.jpg")[$kind] ?? "http://127.0.0.1/{$k}.jpg"; // 内网地址，不联网就会失败
            $add->execute(array($pic));
            if ('old' !== $kind && 'empty' !== $kind) continue;
            $name = sha1($pic . '|300');
            is_dir($dir = "$site/upload/thumb/" . substr($name, 0, 2)) || mkdir($dir);
            file_put_contents("$dir/$name.jpg", 'old' === $kind ? 'x' : '');
        }
        $db->commit();
        $out = $cli('thumbs', '15');
        propAssert(str_contains($out, 'thumbs done: processed=15 ok=0 fail=15 skip=2 exists=123'), 'thumbnail batch of 15: ' . $out);

        // 10. 栏目的 id 分页：每个子进程是一次请求，共享缓存放在文件里。版本没变时用缓存，内容写入推进版本后立刻看到新内容
        $db->exec('INSERT INTO nn_art_aid VALUES (1, 1), (2, 1), (3, 2); INSERT INTO nn_vod_vid VALUES (4, 1), (5, 1), (6, 2)');
        $pages = static fn(): array => $runChildPhp(<<<'PHP'
foreach (array('PdoDriver', 'QueryBuilder', 'db') as $f) require_once "$root/core/db/$f.php";
$shared = json_decode((string)@file_get_contents("$site/shared.json"), true) ?: array();
function cache_get($k) { return $GLOBALS['shared'][$k] ?? null; }
function cache_shared_get($k) { return cache_get($k); }
function cache_set($k, $v, $life = 0) { $GLOBALS['shared'][$k] = $v; return true; }
App::set('conf', array('log_path' => "$site/runtime/log/"));
App::set('db', new PdoDriver(array('type' => 'sqlite', 'master' => array('name' => "$site/site.db", 'tablepre' => 'nn_'))));
$out = array_map(static fn($service): array => array_keys((array)$service::listIndexByCid(1, 1, 20)), array(\App\Service\Content\ArtService::class, \App\Service\Content\VideoService::class));
file_put_contents("$site/shared.json", json_encode($shared));
echo json_encode($out);
PHP, $site);
        $is($pages(), array(array(2, 1), array(5, 4)), 'ids of a category');
        $db->exec('UPDATE nn_art_aid SET cid = 2 WHERE aid = 1; INSERT INTO nn_vod_vid VALUES (7, 1)');
        $is($pages(), array(array(2, 1), array(5, 4)), 'ids of a category, same content version');
        $shared = json_decode((string)file_get_contents("$site/shared.json"), true);
        file_put_contents("$site/shared.json", json_encode(array('page_content_ver' => (string)$r->range(1, 9999)) + $shared));
        $is($pages(), array(array(2), array(7, 5, 4)), 'ids of a category after the content version moved');
    } finally {
        rmdir_recusive($site); // core 是链接，只删链接本身
    }
});

// =========================================================================
// P99: 域名不可信时不写共享缓存；搜索地址末段的数字归页码还是片名、各自的缓存键和热词；多词全文检索与 LIKE 结果一致；ES 结果过滤后补齐、实体还原、配置归一；
//      单页标识含「-」「_」的新旧链接；无权查看的单页不泄露地址；别名地址的多余路径段；筛选值含分隔符；重复点赞的返回码；第 1 页规范地址；弹幕回传内容；
//      默认主题脚本；主题 8 续播按钮与抽屉排序；首条线路没有剧集时的详情页和播放页
// =========================================================================
runProperty('P99', 'Untrusted hosts, search page segments, fulltext terms, ES top-up, page slugs, restricted pages, alias routes, filter values, repeated likes, first page canonicals, danmu replies, default theme scripts and empty play lines', 1, static function (PropRng $r, int $t) use ($runChildPhp) {
    $json = static fn($v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $is = static function ($got, $want, string $what) use ($json): void {
        propAssert($got === $want, $what . ': got ' . $json($got) . ', expected ' . $json($want));
    };
    // JS 函数体（同 P95）
    $fn = static fn(string $js, string $name): string => preg_match('/\bfunction ' . $name . '\([^)]*\)\s*(\{(?:[^{}]++|(?1))*+\})/', $js, $m) === 1 ? $m[1] : '';
    $root = rtrim(APP_PATH, '/\\');
    $site = sys_get_temp_dir() . '/p99_' . getmypid() . '_' . bin2hex(random_bytes(4));
    foreach (array('runtime/cache', 'runtime/log', 'runtime/tmp', 'template/demo/html') as $dir) mkdir("$site/$dir", 0755, true);
    $stores = array_values(array_filter(range(1, 10), static fn(int $n): bool => is_file("$root/template/niuniucms_template{$n}/html/video.html"))); // 商店主题不随公开仓库分发
    try {
        // 1. 键里带访问域名的三处数据缓存：域名不可信时只计算、不碰共享缓存，一次请求里仍只算一次；域名可信时照常缓存
        $hosts = array();
        for ($i = 0; $i < 6; $i++) $hosts[] = array($r->str(5, 12, 'abcdefghijk0123456789') . '.example.net' . $r->pick(array('', ':8080', '.')), $r->pick(array('_', '', '*', '0.0.0.0', 'www.example.com')), array());
        $untrusted = count($hosts);
        array_push($hosts, array('www.example.com', 'www.example.com', array()), array('site.example.org', '_', array('site_host' => 'site.example.org')), array('cdn.example.org', '_', array('allowed_hosts' => 'a.example.org, cdn.example.org')), array('', '', array()));
        file_put_contents("$site/hosts.json", json_encode($hosts));
        $got = $runChildPhp(<<<'PHP'
require_once $root . '/core/model/block/base.php';
class Vis {
    public static function fingerprint() { return 'v'; }
    public static function categoryIds() { ++$GLOBALS['runs']; return array(2); }
}
class Vid { public static function stickyListMap($cid) { return array(); } }
class_alias('Vis', 'App\Service\Content\ContentVisibilityService');
class_alias('Vid', 'App\Service\Content\VideoService');
$store = array();
function cache_get($k) { ++$GLOBALS['touched']; return $GLOBALS['store'][$k] ?? null; }
function cache_set($k, $v, $life = 0) { ++$GLOBALS['touched']; $GLOBALS['store'][$k] = $v; return true; }
function cache_remember($k, $life, $loader, $options = array()) { $v = cache_get($k) ?? $loader(); cache_set($k, $v, $life); return $v; }
$catelist_show = array(1 => array('cid' => 1, 'cup' => 0, 'type' => 1, 'category' => 1, 'son' => 1), 2 => array('cid' => 2, 'cup' => 1, 'type' => 1, 'category' => 0, 'son' => 0, 'name' => 'n', 'rank' => 0, 'url' => 'u'));
$calls = array(
    'block_cache' => static fn() => block_cache('block_x', 60, static function () { ++$GLOBALS['runs']; return array('list' => array(1)); }),
    'channelVideoCache' => static fn() => \App\Service\Content\CateService::channelVideoCache(1, 5),
    'channelArtCache' => static fn() => \App\Service\Content\CateService::channelArtCache(1, 5),
);
$out = array();
foreach (json_decode(file_get_contents("$site/hosts.json"), true) as $k => list($_SERVER['HTTP_HOST'], $_SERVER['SERVER_NAME'], $conf)) {
    App::set('conf', $conf + array('url_rewrite_on' => 0));
    foreach ($calls as $name => $call) {
        list($runs, $touched, $before) = array(0, 0, count($store));
        $first = $call();
        $again = $call();
        $out[$k][$name] = array($runs, $touched > 0, count($store) - $before, !empty($first['list']) && $first === $again);
    }
}
echo json_encode($out);
PHP, $site);
        foreach ($got as $k => $calls) {
            foreach ($calls as $name => $seen) $is($seen, $k < $untrusted ? array(1, false, 0, true) : array(1, true, 1, true), "{$name}() for " . $json($hosts[$k]) . ' [loader runs, cache touched, entries added, same data twice]');
        }

        // 2. 真实执行 route/search.php：地址末段的数字先当页码；前面的词没有结果、页码越界或带前导零时，再看整串是不是片名
        $got = $runChildPhp(<<<'PHP'
class Stop extends Exception {}
class Query { public static function searchVideos($keyword, $conf) { $n = $GLOBALS['titles'][$keyword] ?? 0; return array('search_type' => 'like', 'videolist' => array_fill(0, $n, array()), 'num' => $n); } }
class Words { public static function record($keyword) { $GLOBALS['recorded'][] = $keyword; } }
class Throttle { public static function check(...$args) { ++$GLOBALS['checks']; return $GLOBALS['allow']; } }
class Quiet { public static function __callStatic($name, $args) { return array('forArea' => array(), 'fingerprint' => 'v')[$name] ?? null; } }
foreach (array('Content\QueryService' => 'Query', 'Content\KeywordService' => 'Words', 'System\ThrottleService' => 'Throttle', 'Front\SeoService' => 'Quiet', 'Front\AdService' => 'Quiet', 'Content\ContentVisibilityService' => 'Quiet') as $class => $stub) class_alias($stub, 'App\Service\\' . $class);
function cache_get($k) { return $GLOBALS['store'][$k] ?? null; }
function cache_set($k, $v, $life = 0) { $GLOBALS['store'][$k] = $v; return true; }
function cache_delete($k) { unset($GLOBALS['store'][$k]); return true; }
eval('namespace Shop;
    function http_location($url) { throw new \Stop("302 " . $url); }
    function http_response_code($code) { $GLOBALS["status"] = $code; }
    function message($code, $data) { throw new \Stop("json " . (is_array($data) ? $data["keyword"] . "|" . $data["count"] . "|" . count($data["videolist"]) : $data)); }
    function view_load($view, $id = 0) { return $view; }
    function _file($view) { $GLOBALS["view"] = $view; return $GLOBALS["site"] . "/view.php"; }');
file_put_contents($site . '/view.php', '<?php echo $GLOBALS["view"], "|", $keyword, "|", $page ?? "", "|", $num ?? "";');
$code = 'namespace Shop;' . strtr((string)file_get_contents($root . '/route/search.php'), array('<?php' => '', 'exit;' => 'throw new \Stop("exit");'));
// 一次请求 => [跳转地址或 JSON 摘要（输出页面时为空）, 状态码, 页面, 记下的热词, 频控检查次数]
$open = static function (string $uri, bool $json = false) use ($code): array {
    $_SERVER['REQUEST_URI'] = $uri;
    parse_str((string)parse_url($uri, PHP_URL_QUERY), $_GET);
    $_REQUEST = xn_request_merge(xn_url_parse($uri, $GLOBALS['conf']), $_GET);
    list($GLOBALS['recorded'], $GLOBALS['status'], $GLOBALS['checks'], $end) = array(array(), 200, 0, '');
    $level = ob_get_level();
    ob_start();
    try {
        (static function (string $__code, array $__vars): void { extract($__vars); eval($__code); })($code, array('conf' => $GLOBALS['conf'], 'json' => $json, 'uid' => 0, 'gid' => 0, 'seo' => ''));
    } catch (Stop $e) {
        $end = $e->getMessage() === 'exit' ? '' : $e->getMessage();
    }
    while (ob_get_level() > $level + 1) ob_end_clean();
    $body = ob_get_clean();
    empty($GLOBALS['_page_lock']) || cache_delete($GLOBALS['_page_lock']); // 线上由 shutdown 回调释放
    $GLOBALS['_page_lock'] = null;
    return array($end, $GLOBALS['status'], $body, $GLOBALS['recorded'], $GLOBALS['checks']);
};
$titles = array('26-27' => 3, 'T-800' => 2, 'EVA' => 45, 'EVA-01' => 1, 'EVA-2' => 5, '2046' => 5, '2046-0' => 1, '2012' => 50, '2012-7' => 2, '0-1' => 4, 'ironman' => 45);
$pages = static fn(): int => count(preg_grep('/^page_search_/', array_keys($GLOBALS['store'])));
$_SERVER['HTTP_HOST'] = 'www.example.com';
$out = array();
foreach (array(0, 1, 2, 3) as $rewrite) {
    App::set('conf', $conf = array('url_rewrite_on' => $rewrite, 'path' => '/', 'pagesize' => 20, 'site_host' => 'www.example.com', 'search_on' => 1, 'api_on' => 1, 'sitename' => 's', 'seo' => array('searchs' => array())));
    $path = static fn(string $word): string => '/' . array("?search-$word.html", "search-$word.html", 'search/' . strtr($word, '-', '/') . '.html', 'search/' . strtr($word, '-', '/'))[$rewrite];
    $ask = static fn(string $query): string => '/' . array('?search.html&', 'search.html?', 'search.html?', 'search?')[$rewrite] . $query;
    // 跳转本身 => [是跳转, 输出, 热词]，后面跟着跳转后那一页
    $follow = static fn(array $page): array => array(str_starts_with($page[0], '302 '), $page[2], $page[3], $open('/' . ltrim(substr($page[0], 4), '/')));
    $seen = array();
    list($store, $allow) = array(array(), true);
    foreach (array('26-27', 'T-800', 'EVA-01', 'EVA-2', 'EVA-02', '2046-0', 'none-1') as $word) $seen[$word] = $open($path($word));
    $seen['EVA-2 again'] = $open($path('EVA-2'));
    $store = array();
    $seen['2012-7, ?page=7, 2012-7'] = array($open($path('2012-7')), $follow($open($ask('keyword=2012&page=7'))), $open($path('2012-7')));
    $store = array();
    $seen['?page=7, 2012-7, 2012-7'] = array($follow($open($ask('keyword=2012&page=7'))), $open($path('2012-7')), $open($path('2012-7')));
    $store = array();
    $seen['ironman'] = array($open($path('ironman-2')), $pages(), $open($ask('keyword=ironman&page=2')), $pages());
    foreach (array($ask('keyword=none&page=99'), $path('none-99')) as $k => $uri) {
        $store = array();
        $seen['none ' . $k] = $follow($open($uri));
    }
    $seen['json'] = array($open($ask('keyword=2012&page=99'), true), $open($path('26-27'), true));
    list($store, $allow) = array(array(), false);
    $seen['429'] = array($open($path('0-1')), $open($path('T-800')));
    $allow = true;
    $seen['0-1'] = $open($path('0-1'));
    $out[$rewrite] = $seen;
}
echo json_encode($out);
PHP, $site);
        $page = static fn(string $word, int $n, int $num, int $checks = 1): array => array('', 200, "search|{$word}|{$n}|{$num}", array($word), $checks);
        $last = array(true, '', array(), $page('2012', 3, 50));
        $none = array(true, '', array(), $page('none', 1, 0));
        foreach ($got as $rewrite => $seen) {
            foreach (array(
                '26-27' => $page('26-27', 1, 3), 'T-800' => $page('T-800', 1, 2), 'EVA-01' => $page('EVA-01', 1, 1), 'EVA-2' => $page('EVA', 2, 45), 'EVA-02' => $page('EVA', 2, 45), '2046-0' => $page('2046-0', 1, 1),
                'none-1' => $page('none', 1, 0), 'EVA-2 again' => $page('EVA', 2, 45, 0),
                '2012-7, ?page=7, 2012-7' => array($page('2012-7', 1, 2), $last, $page('2012-7', 1, 2, 0)),
                '?page=7, 2012-7, 2012-7' => array($last, $page('2012-7', 1, 2), $page('2012-7', 1, 2, 0)),
                'ironman' => array($page('ironman', 2, 45), 1, $page('ironman', 2, 45), 2),
                'none 0' => $none, 'none 1' => $none,
                'json' => array(array('json 2012|50|10', 200, '', array('2012'), 1), array('json 26-27|3|3', 200, '', array('26-27'), 1)),
                '429' => array(array('', 429, 'message|0||', array(), 1), array('', 429, 'message|T||', array(), 1)), '0-1' => $page('0-1', 1, 4),
            ) as $case => $want) $is($seen[$case] ?? null, $want, "search in mode {$rewrite}, {$case}");
            $is(count($seen), 16, "search cases in mode {$rewrite}");
        }

        // 3. 全文检索通道与 LIKE 通道结果相同。ngram_match() 按 MySQL 8.4 与 5.7 上实测的默认行为模拟：短语夹着标点、或每个二字组都含停用词时查不到
        if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $pool = array('流浪', '地球', '流浪地球', 'Spider', 'Man', 'Avatar', 'to', 'on', 'a', 'I', 'X', '字', 'EVA-01', 'T-800', '哈利·波特', 'R&amp;D', 'it&#039;s', 'Zoo', 'Lord', '2046', '第2季', '(中)', '+', '-', '~', '&quot;q&quot;', 'Día', '吉𠮷野');
            $make = static fn(int $max): string => implode($r->pick(array('', ' ', '　')), array_map(static fn(): string => $r->pick($pool), range(1, $r->range(1, $max))));
            $words = array('Spider Man', '流浪 地球', '地球　流浪', 'Man', 'Man Zoo', 'to on', '哈利·波特', '波特 哈利', 'T-800', 'X', '');
            for ($i = 0; $i < 120; $i++) $words[] = $make(5);
            // 开头 6 部固定：本节末尾逐个检查的词都一定搜得到，与种子无关。第 7 部会被设成隐藏（$k % 7 === 6），固定的片名不要排到那里
            file_put_contents("$site/titles.json", json_encode(array(array_merge(array('Spider Man', '流浪地球', '哈利·波特', 'T-800', 'Back to Action', 'Man Zoo X'), array_map(static fn(): string => $make(4), range(1, 400))), $words)));
            $got = $runChildPhp(<<<'PHP'
foreach (array('PdoDriver', 'QueryBuilder') as $f) require_once "$root/core/db/$f.php";
function kv_cache_get($k) { return 1; }
function &kv_request_cache() { static $memo = array(); return $memo; }
function ngram_match($name, $query) {
    ++$GLOBALS['matches'];
    if (!preg_match_all('/\+"([^"]*)"/', $query, $m) || trim((string)preg_replace('/\+"[^"]*"/', '', $query)) !== '') return 0;
    foreach ($m[1] as $phrase) {
        $grams = 0;
        $chars = preg_split('//u', strtolower($phrase), -1, PREG_SPLIT_NO_EMPTY);
        for ($i = 1; $i < count($chars); $i++) $grams += preg_match('/^(?:.*[aií].*|be|by|de|en|of|on|or|to)$/u', $chars[$i - 1] . $chars[$i]) ? 0 : 1;
        if (!$grams || preg_match('/[^\p{L}\p{N}]|[\x{10000}-\x{10FFFF}]/u', $phrase) || false === mb_stripos($name, $phrase, 0, 'UTF-8')) return 0;
    }
    return 1;
}
$pdo = class_exists('Pdo\Sqlite') ? new \Pdo\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
$pdo->{method_exists($pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction'}('ngram_match', 'ngram_match', 2);
$pdo->exec('CREATE TABLE nn_vod (vid INTEGER PRIMARY KEY, cid INTEGER, name TEXT, status INTEGER)');
list($titles, $words) = json_decode(file_get_contents("$site/titles.json"), true);
$add = $pdo->prepare('INSERT INTO nn_vod VALUES (?, ?, ?, ?)');
foreach ($titles as $k => $name) $add->execute(array($k + 1, $k % 3 + 1, $name, $k % 7 === 6 ? 1 : 0));
$db = new class($pdo) extends PdoDriver {
    public function __construct(private PDO $mem) { parent::__construct(array('type' => 'sqlite', 'master' => array('tablepre' => 'nn_'))); }
    public function connect(): ?PDO { return $this->mem; }
    public function prepare_execute($sql, $params = array(), $d = null) { return parent::prepare_execute(str_replace('MATCH(`name`) AGAINST (? IN BOOLEAN MODE)', 'ngram_match(`name`, ?)', $sql), $params, $d); }
};
$repo = new \App\Repository\ContentQueryRepository();
$out = array();
foreach ($words as $word) {
    $row = array();
    foreach (array(1, 0) as $on) {
        App::set('conf', array('search_use_fulltext' => $on, 'log_path' => "$site/runtime/log/"));
        $matches = 0;
        $row[] = array($repo->searchIdsByKeyword('vod', 'vid', $word, 60, $db), $repo->searchIdsByKeyword('vod', 'vid', $word, 5, $db, array(1, 2)), array_keys($repo->searchByKeyword('vod', 'vid', $word, 60, $db)));
        $row[] = $matches > 0;
    }
    $out[] = $row;
}
echo json_encode($out);
PHP, $site);
            $viaIndex = array();
            foreach ($words as $k => $word) {
                list($full, $viaIndex[$word], $like, $off) = $got[$k];
                $is($full, $like, "search_use_fulltext on and off for '{$word}'");
                $is($off, false, "MATCH with search_use_fulltext off for '{$word}'");
            }
            foreach (array('Spider Man' => true, '流浪 地球' => true, '哈利·波特' => true, 'T-800' => true, 'Man Zoo' => true, 'Man' => false, 'to on' => false, 'X' => false) as $word => $index) {
                $is(array($viaIndex[$word], $got[array_search($word, $words, true)][0][0] !== array()), array($index, true), "'{$word}' [uses the index, finds something]");
            }
        }

        // 4. ES：末尾多写的斜杠、没配的凭据；片名和关键词以原文进索引和查询
        if (extension_loaded('curl')) {
            $got = $runChildPhp(<<<'PHP'
function outbound_url_safe($url, $dns = true, &$pinned = null, $context = '') { return true; }
function cache_get($k) { return null; }
function cache_set($k, $v, $life = 0) { return true; }
eval('namespace App\Service\System;
    function curl_init() { $GLOBALS["req"] = array(); return new \stdClass; }
    function curl_setopt($ch, $option, $value) { $GLOBALS["req"][$option] = $value; return true; }
    function curl_exec($ch) { $GLOBALS["sent"][] = $GLOBALS["req"]; return "{}"; }
    function curl_errno($ch) { return 0; }
    function curl_error($ch) { return ""; }
    function curl_getinfo($ch, $option = null) { return 200; }');
$es = \App\Service\System\ElasticService::class;
$out = array();
foreach (array(array(), array('user' => 'u', 'pass' => 'p'), array('user' => 'u', 'pass' => 'p', 'api_key' => "k\r\n")) as $auth) {
    App::set('conf', array('es' => array('host' => ' http://es.example:9200// ', 'index' => ' films ') + $auth));
    $sent = array();
    $es::search('R&amp;D &#039;x&#039;');
    $es::insertOne(5, '&lt;b&gt; &amp;amp;');
    $es::bulkInsert(array(array('vid' => 6, 'name' => 'It&#039;s 字'), array('vid' => 7)));
    $es::deleteOne(5);
    $es::createIndex();
    $es::clearIndex();
    $es::stats();
    $es::count();
    $es::ping();
    $out[] = array_map(static fn(array $req): array => array($req[CURLOPT_URL], $req[CURLOPT_POSTFIELDS] ?? '', $req[CURLOPT_USERPWD] ?? '', implode(',', preg_grep('/^Authorization/', $req[CURLOPT_HTTPHEADER] ?? array()))), $sent);
}
echo json_encode($out);
PHP, $site);
            foreach (array(array('', ''), array('u:p', ''), array('', 'Authorization: ApiKey k')) as $k => $auth) {
                $is(array_column($got[$k], 0), array_map(static fn(string $path): string => 'http://es.example:9200/' . $path, array('films/_search', 'films/_doc/5', '_bulk', 'films/_doc/5', 'films', 'films/_delete_by_query', '_cluster/stats', 'films/_count', '')), 'ES addresses');
                foreach ($got[$k] as $req) $is(array($req[2], $req[3]), $auth, 'ES credentials sent to ' . $req[0]);
                $bulk = array_map(static fn(string $line) => json_decode($line, true), explode("\n", trim($got[$k][2][1])));
                $is(array(json_decode($got[$k][0][1], true)['query']['match']['name'], json_decode($got[$k][1][1], true)['name'], $bulk), array("R&D 'x'", '<b> &amp;', array(array('index' => array('_index' => 'films', '_id' => 6)), array('vid' => 6, 'name' => "It's 字"), array('index' => array('_index' => 'films', '_id' => 7)), array('vid' => 7, 'name' => ''))), 'text sent to ES');
            }
        }
        // ES 命中先按权限过滤：剩下不足 10 条才查 MySQL 补齐，一条不剩算 mysql_fallback；ES 的顺序在前，序号连续
        $cases = array();
        foreach (array(array(12, 0), array(12, 3), array(30, 25), array(3, 3), array(0, 0), array(10, 0), array(9, 0)) as list($hits, $gone)) {
            $ids = range(1, 40);
            for ($i = 39; $i > 0; $i--) {
                $j = $r->range(0, $i);
                list($ids[$i], $ids[$j]) = array($ids[$j], $ids[$i]);
            }
            $es = array_slice($ids, 0, $hits);
            // 索引里多出来的：一半已从库里删除，一半在无权查看的栏目
            $db = array_fill_keys($ids, 1);
            foreach (array_slice($es, 0, $gone) as $k => $vid) {
                if ($k % 2) unset($db[$vid]);
                else $db[$vid] = 9;
            }
            $cases[] = array('es' => $es, 'db' => $db, 'like' => array_values(array_filter(array_slice($ids, max(0, $hits - 2), 12), static fn(int $vid): bool => ($db[$vid] ?? 0) === 1)));
        }
        file_put_contents("$site/es.json", json_encode($cases));
        $got = $runChildPhp(<<<'PHP'
class Vod {
    public static function findByIdsOrdered($ids, $light = false) {
        $out = array();
        foreach ($ids as $vid) isset($GLOBALS['case']['db'][$vid]) && $out[] = array('vid' => $vid, 'cid' => $GLOBALS['case']['db'][$vid], 'i' => count($out) + 1);
        return $out;
    }
    public static function listAccessFilter(&$list, $gid) { foreach ($list as $k => $row) if ($row['cid'] === 9) unset($list[$k]); }
    public static function searchKeywordIds($keyword, $limit, $d, $cids) { ++$GLOBALS['likes']; return $GLOBALS['case']['like']; }
}
class Es { public static function search($keyword) { return json_encode(array_map(static fn($vid): array => array('vid' => $vid, 'name' => 'n'), $GLOBALS['case']['es'])); } }
class Vis { public static function categoryIds() { return array(1); } }
foreach (array('Content\VideoService' => 'Vod', 'System\ElasticService' => 'Es', 'Content\ContentVisibilityService' => 'Vis') as $class => $stub) class_alias($stub, 'App\Service\\' . $class);
$out = array();
foreach (json_decode(file_get_contents("$site/es.json"), true) as $case) {
    $likes = 0;
    $res = \App\Service\Content\QueryService::searchVideos('x', array('es_on' => 1));
    $out[] = array($res['search_type'], array_values(array_column($res['videolist'], 'vid')), $res['num'], $likes, array_values(array_column($res['videolist'], 'i')));
}
echo json_encode($out);
PHP, $site);
        foreach ($cases as $k => $case) {
            $own = array_values(array_filter($case['es'], static fn(int $vid): bool => ($case['db'][$vid] ?? 0) === 1));
            $want = count($own) < 10 ? array_values(array_unique(array_merge($own, $case['like']))) : $own;
            $is(array_slice($got[$k], 0, 4), array($own ? 'like' : 'mysql_fallback', $want, count($want), count($own) < 10 ? 1 : 0), 'ES search [type, ids, count, MySQL searches] with ' . $json($case));
            count($own) < 10 && $is($got[$k][4], $want ? range(1, count($want)) : array(), 'row numbers after the top-up');
        }

        // 5、6. 单页：站内链接（CateService::format）四种伪静态下都打开自己那一页；旧写法仍能打开，并共用一份缓存。
        //       无权查看时，频道页和列表页回 403，不把单页地址跳转出去。别名地址：栏目、文章、影片都只认自己的写法，多出路径段的不改写路由（404），具名查询参数不算路径段
        $slugs = array('a_5fb', 'a_b', 'about', 'about-us', 'about_us', 'about us', 'R&amp;D', '关于-我们', 'a.b', 'x+y', '100%', '-x', 'us');
        for ($i = 0; $i < 12; $i++) $slugs[] = $r->str(1, 3, 'bcdXYZ019') . $r->str(1, 6, 'abXY01-_.~ ') . $r->pick(array('z', '字'));
        $slugs = array_values(array_unique($slugs));
        file_put_contents("$site/slugs.json", json_encode($slugs));
        $got = $runChildPhp(<<<'PHP'
class Stop extends Exception {}
class Quiet { public static function __callStatic($name, $args) { return null; } }
class_alias('Quiet', 'App\Service\Front\SeoService');
eval('namespace Shop;
    function page_cache_start($key) { $GLOBALS["key"] = $key; return false; }
    function cate_read($cid, $full = false) { throw new \Stop("page " . $cid); }
    function http_response_code($code) { $GLOBALS["status"] = $code; }
    function http_location($url) { throw new \Stop("302 " . $url); }
    function _include($path) { throw new \Stop(basename($path)); }
    function view_load($view, $id = 0) { return $view; }
    function _file($view) { throw new \Stop("view " . $view); }
    ');
eval('namespace Alias;
    function cate_alias_cache() { return array("dong_man" => 5, "news" => 6, "all" => 7); }
    function cate_read($cid) { return array(5 => array("category" => 0, "model" => 0), 6 => array("category" => 0, "model" => 1), 7 => array("category" => 1, "model" => 0))[$cid]; }');
$request = static function (string $uri): void {
    $_SERVER['REQUEST_URI'] = '/' . ltrim($uri, '/');
    parse_str((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $_GET);
    $_REQUEST = xn_request_merge(xn_url_parse($_SERVER['REQUEST_URI'], $GLOBALS['conf']), $_GET);
};
// 一次请求 => [走到哪一步, 状态码, 整页缓存键]
$open = static function (string $file, string $uri) use ($request, $root): array {
    $request($uri);
    list($GLOBALS['status'], $GLOBALS['key'], $end) = array(200, null, '');
    $code = 'namespace Shop;' . str_replace('<?php', '', (string)file_get_contents("$root/route/$file.php"));
    try {
        (static function (string $__code, array $__vars): void { extract($__vars); eval($__code); })($code, array('conf' => $GLOBALS['conf'], 'json' => false, 'uid' => 0, 'gid' => $GLOBALS['gid'], 'catelist' => $GLOBALS['catelist'], 'cate_nav' => array(), 'route_cate' => 'cates', 'route_list' => 'lists', 'areaarray' => array(), 'yeararray' => array(), 'langarray' => array()));
    } catch (Stop $e) {
        $end = $e->getMessage();
    }
    return array($end, $GLOBALS['status'], $GLOBALS['key']);
};
$grouplist = array(1 => array('allowread' => 1), 2 => array('allowread' => 0));
$src = (string)file_get_contents($root . '/index.inc.php');
$from = (int)strpos($src, '$alias_reservation = ');
$alias = 'namespace Alias;' . substr($src, $from, (int)strpos($src, '$path_tpl = ', $from) - $from);
$out = array();
foreach (array(0, 1, 2, 3) as $rewrite) {
    App::set('conf', $conf = array('url_rewrite_on' => $rewrite, 'path' => '/', 'pagesize' => 20, 'listsize' => 50, 'sitename' => 's', 'cache' => array('enable' => 1), 'route' => array('list' => 'lists', 'cate' => 'cates', 'type' => 'types', 'vod' => 'vods', 'play' => 'plays', 'art' => 'arts', 'tag' => 'tags')));
    $path = static fn(string $route): string => array("?$route.html", "$route.html", strtr($route, '-', '/') . '.html', strtr($route, '-', '/'))[$rewrite];
    $catelist = array();
    foreach (json_decode(file_get_contents("$site/slugs.json"), true) as $k => $slug) {
        $catelist[$k + 10] = array('cid' => $k + 10, 'cup' => 0, 'type' => 1, 'model' => 0, 'category' => 2, 'seo_des' => $slug, 'alias' => '', 'name' => 'n', 'create_date' => 1);
        \App\Service\Content\CateService::format($catelist[$k + 10]);
    }
    $gid = 1;
    foreach ($catelist as $cid => $cate) $out[$rewrite]['links'][$cid] = $open('page', $cate['url']);
    foreach (array('about-us', 'about_us', 'about', 'R%26D', rawurlencode('关于-我们'), 'a.b', 'x+y') as $slug) $out[$rewrite]['old'][] = $open('page', $path('page-' . $slug));
    if ($rewrite > 1) $out[$rewrite]['old'][] = $open('page', '/page/about-us' . ($rewrite === 2 ? '.html' : ''));
    foreach (array('page-nope', 'page-about-us-x', 'page-about-x', 'page-us-about', 'page') as $junk) $out[$rewrite]['junk'][] = $open('page', $path($junk));
    foreach (array(1, 2) as $gid) $out[$rewrite]['moved'][$gid] = array($open('category', $path('cates-13')), $open('list', $path('lists-13')), $open('page', $catelist[13]['url'])[1]);
    $out[$rewrite]['url'] = $catelist[13]['url'];
    if ($rewrite < 2) continue;
    list($route_type, $route_list, $route_cate, $route_vod, $route_play, $route_tag, $route_art) = array('types', 'lists', 'cates', 'vods', 'plays', 'tags', 'arts');
    $play = \App\Service\Content\VideoService::playData('p', '1$https://v.example/1.m3u8#2$https://v.example/2.m3u8', 'dong_man', 12)[0]['info'][1]['url'];
    foreach (array('dong_5fman', 'dong_5fman/list_3', 'dong_5fman/list_3/hits', 'dong_5fman/12', $play, 'dong_5fman/12/junk', 'dong_5fman/12/a_b', 'dong_5fman/12/1', 'dong_5fman/12/list_2', 'news', 'news/7', 'all', 'nobody/12',
        'dong_5fman/12/1/2/junk', 'dong_5fman/12/1/2//junk', 'dong_5fman/12///junk', 'dong_5fman/12//2', 'dong_5fman//junk', 'dong_5fman/list_3/hits/extra', 'dong_5fman/list_3_extra', 'news/7/extra', 'news//extra', 'all//junk', 'all/list_2/hits/extra',
        'dong_5fman/12?utm_source=1', 'dong_5fman/12/1/2?utm_source=1', 'dong_5fman?utm_source=1', 'dong_5fman/list_3/hits?utm_source=1', 'news/7?utm_source=1', 'all/list_2') as $k => $uri) {
        $request(preg_replace('/(?=\?|$)/', $rewrite === 2 ? '.html' : '', str_replace('.html', '', $uri), 1));
        $route = param(0, 'index');
        eval($alias);
        $out[$rewrite]['alias'][] = array($route, (string)param(1, ''), (string)param(2, ''), (string)param(3, ''));
    }
}
echo json_encode($out);
PHP, $site);
        foreach ($got as $rewrite => $seen) {
            foreach ($slugs as $k => $slug) $is(array_slice($seen['links'][$k + 10], 0, 2), array('page ' . ($k + 10), 200), "mode {$rewrite}: the link of the page '{$slug}'");
            $is(count(array_unique(array_column($seen['links'], 2))), count($slugs), "mode {$rewrite}: cache entries of the pages");
            foreach (array(13, 14, 12, 16, 17, 18, 19, 13) as $k => $cid) isset($seen['old'][$k]) && $is($seen['old'][$k], $seen['links'][$cid], "mode {$rewrite}: an old link of the page '" . $slugs[$cid - 10] . "' (#{$k})");
            foreach ($seen['junk'] as $k => $end) $is($end, array('404.html', 404, null), "mode {$rewrite}: page address #{$k} that belongs to no page");
            $is($seen['moved'][1], array(array('302 ' . $seen['url'], 200, $seen['moved'][1][0][2]), array('302 ' . $seen['url'], 200, $seen['moved'][1][1][2]), 200), "mode {$rewrite}: a readable single page opened as a category");
            $is($seen['moved'][2], array(array('view message', 403, $seen['moved'][2][0][2]), array('view message', 403, $seen['moved'][2][1][2]), 403), "mode {$rewrite}: a restricted single page opened as a category");
            isset($seen['alias']) && $is($seen['alias'], array(
                array('lists', '5', '', ''), array('lists', '5', '3', ''), array('lists', '5', '3', 'hits'), array('vods', '12', '', ''), array('plays', '12', '1', '2'),
                array('dong_5fman', '12', 'junk', ''), array('dong_5fman', '12', 'a_b', ''), array('dong_5fman', '12', '1', ''), array('dong_5fman', '12', 'list_2', ''),
                array('lists', '6', '', ''), array('arts', '7', '', ''), array('cates', '7', '', ''), array('nobody', '12', '', ''),
                array('dong_5fman', '12', '1', '2'), array('dong_5fman', '12', '1', '2'), array('dong_5fman', '12', '', ''), array('dong_5fman', '12', '', '2'),
                array('dong_5fman', '', 'junk', ''), array('dong_5fman', 'list_3', 'hits', 'extra'), array('dong_5fman', 'list_3_extra', '', ''),
                array('news', '7', 'extra', ''), array('news', '', 'extra', ''), array('all', '', 'junk', ''), array('all', 'list_2', 'hits', 'extra'),
                array('vods', '12', '', ''), array('plays', '12', '1', '2'), array('lists', '5', '', ''), array('lists', '5', '3', 'hits'), array('arts', '7', '', ''), array('cates', '7', '2', ''),
            ), "mode {$rewrite}: alias addresses");
        }
        $is(array(isset($got[2]['alias'], $got[3]['alias']), isset($got[1]['alias'])), array(true, false), 'alias addresses were checked');

        // 7. 筛选值里的「-」「_」不能被当成路由和筛选条件的分隔符；普通值的地址不变
        foreach (array(0, 1, 2, 3) as $rewrite) {
            propSandbox(null, array('url_rewrite_on' => $rewrite, 'path' => '/'), array(), static function () use ($r, $is, $rewrite): void {
                $type = \App\Service\Front\TypeService::class;
                $values = array('zh-CN', 'en_US', 'Sci-Fi', '-', '_', '--', 'a_-_b', 'R&amp;D', '&quot;x&quot;', '中国 大陆', '100%', '%2D', '%5F', '国语/粤语', '');
                for ($i = 0; $i < 40; $i++) $values[] = htmlspecialchars(trim(implode('', array_map(static fn(): string => $r->pick(array('a', 'Z', '7', '-', '_', '%', '&', "'", '"', ' ', '+', '/', '~', '.', '字')), range(1, $r->range(1, 6))))), ENT_QUOTES, 'UTF-8');
                foreach ($values as $area) {
                    list($lang, $sort, $page) = array($r->pick($values), $r->pick(array('', 'hot')), $r->range(1, 3));
                    $_SERVER['REQUEST_URI'] = '/' . ltrim($type::url('types', 3, $area, '~2009', $lang, $sort, $page), '/');
                    $_GET = array();
                    $_REQUEST = xn_request_merge(xn_url_parse($_SERVER['REQUEST_URI'], App::get('conf')), $_GET);
                    $is(array(param(0), $type::parseFilter(param(1)), intval(param(2, 1)), param(3, '')), array('types', array(3, $area, '~2009', $lang, $sort), $page, ''), "mode {$rewrite}: filters read back from " . $_SERVER['REQUEST_URI']);
                }
                $is($type::url('types', 1, '大陆', '~2009', '国语', 'hot', '{page}'), url('types-1_' . rawurlencode('大陆') . '_~2009_' . rawurlencode('国语') . '_hot-{page}', '', FALSE), "mode {$rewrite}: the address of ordinary filters");
            });
        }

        // 8. 重复点赞、收藏返回 1：各主题的 like.js 只在返回 0 时把数字加 1
        $got = $runChildPhp(<<<'PHP'
class Stop extends Exception {}
class Marks {
    public static array $rows = array();
    public static int $count = 0;
    public static function check(...$key) { return isset(self::$rows[implode('-', $key)]); }
    public static function add(...$key) { return self::$rows[implode('-', $key)] = true; }
    public static function remove(...$key) { $had = self::check(...$key); unset(self::$rows[implode('-', $key)]); return $had; }
    public static function incrementCounter($aid, $model) { self::$count++; }
    public static function decrementCounter($aid, $model) { self::$count--; }
}
class Open {
    public static function __callStatic($name, $args) { return in_array($name, array('vod', 'art'), true) ? new self : true; }
    public function findOne(...$args) { return array('cid' => 1, 'status' => 0); }
}
foreach (array('Service\Content\LikeService' => 'Marks', 'Service\Content\FavoriteService' => 'Marks', 'Service\Content\ContentVisibilityService' => 'Open', 'Service\Content\CateService' => 'Open', 'Repository\RepositoryFactory' => 'Open') as $class => $stub) class_alias($stub, 'App\\' . $class);
eval('namespace App\Service\Front;
    function nn_message($code, $message, $extra = array()) { throw new \Stop($message, $code); }
    function user_bull_token_guard($uid, $scene, $token) { return "next"; }');
$out = array();
foreach (array('toggleLike' => 'like', 'toggleFavorite' => 'favorite') as $call => $type) {
    foreach (array('0', '1') as $model) {
        list(Marks::$rows, Marks::$count) = array(array(), 0);
        foreach (array($type, $type, $type, 'un' . $type, 'un' . $type, $type) as $action) {
            $_REQUEST = array('aid' => '5', 'type' => $action, 'model' => $model, 'safe_token' => 't');
            try { \App\Service\Front\MemberService::$call(7); } catch (Stop $e) { $out[$type . $model][] = array($e->getCode(), Marks::$count); }
        }
    }
}
echo json_encode($out);
PHP, $site);
        foreach (array('like0', 'like1', 'favorite0', 'favorite1') as $case) $is($got[$case] ?? null, array(array(0, 1), array(1, 1), array(1, 1), array(3, 0), array(3, 0), array(0, 1)), "{$case} clicked three times, undone twice, clicked again [code, counter]");
        foreach (glob("$root/template/*/js/like.js") as $file) {
            propAssert(preg_match('/else if \(code === 1\) \{([^{}]*)\}/', (string)file_get_contents($file), $m) === 1 && !preg_match('/applyActive\(true\)|count\s*(?:\+\+|\+=)|\+\s*1\b/', $m[1]), basename(dirname($file, 2)) . '/js/like.js counts a repeated click');
        }

        // 9. 第 1 页的规范地址是栏目、标签自己的链接；其余页和排行页用各自的地址
        $got = $runChildPhp(<<<'PHP'
class Seo {
    public static function apply($conf, $vars = array(), $more = array()) { $GLOBALS['canonical'] = $more['url']; }
    public static function canonicalUrl($url) { return $url; }
}
class Stub { public static function __callStatic($name, $args) { return array('visibleTags' => array('count' => 90, 'rows' => array()), 'visibleCount' => 90, 'readByIdCache' => array('name' => 'n', 'url' => url('tags-' . ($args[0] ?? ''), '', FALSE)))[$name] ?? array(); } }
foreach (array('Front\SeoService' => 'Seo', 'Front\AdService' => 'Stub', 'Content\ArticleTagService' => 'Stub', 'Content\TagService' => 'Stub', 'Content\RelationService' => 'Stub', 'Content\ContentVisibilityService' => 'Vis') as $class => $stub) {
    if ($stub === 'Vis') { eval('class Vis { public static function fingerprint() { return "v"; } }'); }
    class_alias($stub, 'App\Service\\' . $class);
}
class Lists extends \App\Service\Front\ListService { public static function link(...$args) { return self::listPageUrl(...$args); } }
class Cates extends \App\Service\Front\CategoryService { public static function link(...$args) { return self::categoryPageUrl(...$args); } }
function view_load($view, $id = 0) { return $view; }
function _file($view) { return $GLOBALS['site'] . '/blank.php'; }
file_put_contents($site . '/blank.php', '');
eval('namespace Shop; function page_cache_start($key) { return false; } function page_cache_end(...$args) {}');
$code = 'namespace Shop;' . str_replace('<?php', '', (string)file_get_contents($root . '/route/tag.php'));
$bad = array();
$checked = 0;
foreach (array(0, 1, 2, 3) as $rewrite) {
    App::set('conf', $conf = array('url_rewrite_on' => $rewrite, 'path' => '/', 'pagesize' => 20, 'tagsize' => 20, 'listsize' => 50, 'sitename' => 's', 'route' => array('list' => 'lists', 'cate' => 'cates', 'type' => 'types', 'tag' => 'tags'), 'seo' => array_fill_keys(array('list', 'art_list', 'tag_list', 'tag'), array())));
    $check = static function (string $what, string $want) use ($rewrite, &$bad, &$checked): void {
        ++$checked;
        if ($GLOBALS['canonical'] !== $want) $bad[] = array($rewrite, $what, $GLOBALS['canonical'], $want);
    };
    foreach (array('', 'dong_man') as $alias) {
        foreach (array(0, 1) as $category) {
            $cate = array('cid' => 7, 'cup' => 0, 'type' => 1, 'model' => 0, 'category' => $category, 'alias' => $alias, 'name' => 'n', 'create_date' => 1);
            \App\Service\Content\CateService::format($cate);
            foreach (array('', 'hits', 'hits_day') as $hit) {
                $link = $category ? Cates::link('cates', 7, $cate, $conf, $hit) : Lists::link('lists', 7, $cate, array(), $conf, $hit);
                foreach (array(1, 2) as $page) {
                    route_list_page('vod', 7, $cate, 90, $page, 20, $link, array(), $conf);
                    $check("$link page $page", $page === 1 && $hit === '' ? $cate['url'] : str_replace('{page}', (string)$page, $link));
                }
            }
        }
    }
    foreach (array('list', '5') as $tag) {
        foreach (array(1, 2) as $page) {
            $_REQUEST = array(0 => 'tags', 1 => $tag, 2 => (string)$page);
            (static function (string $__code, array $__vars): void { extract($__vars); eval($__code); })($code, array('conf' => $conf, 'json' => false, 'uid' => 0, 'gid' => 0));
            $check("tags-$tag page $page", url("tags-$tag" . ($page > 1 ? "-$page" : ''), '', FALSE));
        }
    }
}
echo json_encode(array($checked, $bad));
PHP, $site);
        $is($got, array(112, array()), 'canonical addresses [checked, wrong ones: mode, page, got, expected]');

        // 10. 发弹幕：回传内容与 danmu-list 同格式，没有访客 IP，文字是原文；入库的仍是转义后的文字和 IP
        $got = $runChildPhp(<<<'PHP'
class Stub {
    public static function __callStatic($name, $args) { return 'fitText' === $name ? $args[0] : (array('read' => array('cid' => 1), 'danmu' => new self)[$name] ?? true); }
    public function insert($row) { $GLOBALS['row'] = $row; return 1; }
}
foreach (array('Service\Content\VideoService', 'Service\Content\ContentVisibilityService', 'Service\Content\CateService', 'Service\System\ThrottleService', 'Service\System\ContentSchema', 'Repository\RepositoryFactory') as $class) class_alias('Stub', 'App\\' . $class);
eval('namespace App\Service\Front; function bull_token_verify(...$args) { return "next"; }');
function cache_get($k) { return null; }
function cache_set($k, $v, $life = 0) { return true; }
App::set('conf', $conf = array('danmu' => array('danmu_toggle' => 0), 'cookie_domain' => ''));
$_SERVER = array('REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'www.example.com', 'HTTP_ORIGIN' => 'http://www.example.com', 'REMOTE_ADDR' => '203.0.113.9') + $_SERVER;
$_REQUEST = array('vid' => '3', 'text' => ' <b>"it\'s" & &amp; 字</b> ', 'color' => 'abcdef', 'time' => '12.5', 'mode' => '1', 'ep' => '2', 'safe_token' => 't');
$res = \App\Service\Front\DanmuService::send($conf, 0, array('gid' => 0));
echo json_encode(array($res, $row));
PHP, $site);
        $is($got[0], array('code' => 1, 'msg' => '发送成功', 'data' => array('time' => 12.5, 'text' => '<b>"it\'s" & &amp; 字</b>', 'color' => '#ABCDEF', 'mode' => 1, 'username' => '游客'), 'safe_token' => 'next'), 'the reply to a sent danmu');
        $is(array($got[1]['text'], $got[1]['ip'], $got[1]['vid'], $got[1]['ep']), array('&lt;b&gt;&quot;it&#039;s&quot; &amp; &amp;amp; 字&lt;/b&gt;', ip2long('203.0.113.9'), 3, 2), 'the stored danmu');

        // 11. 默认主题：没有 javascript: 链接；没有「更多」菜单时不动导航；点搜索框外面在手机上也收起搜索；返回顶部只由 portal.js 管
        $common = (string)preg_replace('#^\s*//.*$#m', '', (string)file_get_contents("$root/template/default/js/common.js"));
        $portal = (string)file_get_contents("$root/template/default/js/portal.js");
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/template/default/html", FilesystemIterator::SKIP_DOTS)) as $file) {
            $html = (string)file_get_contents((string)$file);
            $name = substr((string)$file, strlen("$root/template/default/html/"));
            propAssert(!preg_match('/=\s*["\']?\s*javascript:/i', $html), "{$name} has a javascript: link");
            propAssert(!str_contains($html, 'js/common.js') || str_contains($html, 'js/portal.js'), "{$name} loads common.js without portal.js, nothing drives #backTop there");
            propAssert(!str_contains($html, 'data-nn-back') || str_contains($html, 'js/portal.js') || str_contains($html, '{inc:public/include.html}'), "{$name} has a back link and no script for it");
        }
        propAssert(preg_match('/<a [^>]*href="\/" data-nn-back>/', (string)file_get_contents("$root/template/default/html/404.html")) === 1, '404.html lost its back link');
        propAssert(preg_match("/closest\('\[data-nn-back\]'\) : null;\s*if \(!back \|\| window\.history\.length < 2\) return;\s*e\.preventDefault\(\);\s*window\.history\.back\(\);/", $portal) === 1, 'portal.js does not serve data-nn-back links');
        propAssert(!str_contains($common, 'backTop') && str_contains($portal, "getElementById('backTop')"), '#backTop is driven by both scripts, or by none');
        $move = $fn($common, 'moveExtraTabs');
        $at = strpos($move, 'if (moreMenu.length === 0) return;');
        propAssert($at !== false && $at < (int)strpos($move, '.remove()'), 'moveExtraTabs() removes navigation links although there is no menu to hold them');
        $close = $fn($common, 'closeSearch');
        foreach (array('$("#logo").removeClass("hidden")', '$("#vip").removeClass("hidden")', '$("#back").addClass("hidden")', '$("#searchWrap").css("display", "none")') as $step) propAssert(str_contains($close, $step), "closeSearch() lacks {$step}");
        propAssert(str_contains($common, '$("#back").on("click", closeSearch);') && preg_match('/\$\(document\)\.on\("click", function \(e\) \{\s*if \(!\$\(e\.target\)\.closest\("#searchWrap, #searchInput, \.search_form"\)\.length\) closeSearch\(\);\s*\}\);/', $common) === 1, 'a click outside the search box does not close it at every width');

        // 12. 主题 8：换线路后「继续播放」要还原成默认文字；抽屉里的排序按钮也先清空筛选。主题 5：右侧选集列表与筛选同步。没有刷新按钮的页面，快捷键说明里不列 R
        $themeJs = static fn(int $n): string => (string)file_get_contents("$root/template/niuniucms_template{$n}/js/theme.js");
        foreach ($stores as $n) {
            $js = $themeJs($n);
            propAssert(preg_match_all('/"刷新播放"/', $js) === 1 && str_contains($js, "if (document.querySelector('[data-nn-reload-player]')) shortcuts.push([\"R\",\"刷新播放\"]);"), "template{$n} lists the R shortcut on pages without a reload button");
            propAssert(preg_match('/var shortcuts = \[\["\[","上一集"\],\["\]","下一集"\]\];/', $js) === 1 && str_contains($js, 'shortcuts.push(["L","影院关灯"], ["/","搜片"]);'), "template{$n} lost its other shortcuts");
            // 模板源码：每个线路循环都先判断有没有剧集；默认线路只认服务层给的变量，不写死第一条
            foreach (array('video', 'player') as $view) {
                $html = (string)file_get_contents("$root/template/niuniucms_template{$n}/html/{$view}.html");
                $loops = preg_match_all('/\{loop:\$video\[\'?play_data\b/', $html);
                propAssert($loops > 0 && preg_match_all('/\{loop:\$video\[\'?play_data\'?\] \$p(?: \$k)?\}\s*\{if:!empty\(\$p\[\'info\'\]\)\}/', $html) === $loops, "template{$n}/{$view}.html loops over the lines without checking for episodes");
                propAssert(!preg_match('/\[\'?play_data\'?\]\[0\]|\$k==0\b|\$p\[\'n\'\]==1\b/', $html) && ($view === 'player' || preg_match('/\$k==\$first_play_key\b|\$p\[\'n\'\]==\$first_play_n\b/', $html) === 1), "template{$n}/{$view}.html takes line 1 for the first playable line");
            }
        }
        if (in_array(8, $stores, true)) {
            $js = $themeJs(8);
            $sync = $fn($js, 'syncPlayNow');
            propAssert(preg_match("/hasAttribute\('data-nn-resumed'\)\) \{\s*if \(keepResume && [^;]*\) return;.*?getAttribute\('data-nn-default-label'\);\s*if \(label && defaultLabel\) label\.textContent = defaultLabel;\s*playNowBtn\.removeAttribute\('data-nn-resumed'\);/s", $sync) === 1, 'template8 keeps the resume label after its link moved to another line');
            propAssert(str_contains($fn($js, 'activateTab'), 'syncPlayNow(idx);') && substr_count($js, 'syncPlayNow(0, true);') === 1, 'template8: only the first call on load may keep the resume link');
            $resume = $fn($js, 'initDetailResumeAndStrips');
            $at = strpos($resume, "ctaEl.setAttribute('data-nn-default-label', (span.textContent || '').trim());");
            propAssert($at !== false && $at < (int)strpos($resume, 'span.textContent = epLabel;'), 'template8 does not remember the default label before replacing it');
            propAssert(preg_match_all('/(?:sortBtn|drawerSortBtn)\.addEventListener\(\'click\', function \(\) \{\s*if \(filtering\) \{\s*input\.value = \'\';\s*restoreState\(\);\s*\}\s*\}, true\);/', $fn($js, 'initEpisodeQuickFilter')) === 2
                && preg_match_all('/id="t8(?:Inline|Drawer)SortBtn"/', (string)file_get_contents("$root/template/niuniucms_template8/html/player.html")) === 2, 'template8 sorts from the drawer while a filter is on');
        }
        if (in_array(5, $stores, true)) {
            $filter = $fn($themeJs(5), 'initEpisodeQuickFilter');
            propAssert(preg_match("/sideItems\.forEach\(function \(el\) \{\s*el\.classList\.toggle\(prefix \+ '-ep-filter-miss', \(el\.textContent \|\| ''\)\.trim\(\)\.toLowerCase\(\)\.indexOf\(q\) === -1\);/", $fn($filter, 'applyFilter')) === 1
                && str_contains($fn($filter, 'restoreState'), "sideItems.forEach(function (el) { el.classList.remove(prefix + '-ep-filter-miss'); });"), 'template5: the list beside the player ignores the episode filter');
            propAssert(preg_match('/id="t5SideEpList"/', (string)file_get_contents("$root/template/niuniucms_template5/html/player.html")) === 1, 'template5 has no list beside the player any more, update this test');
        }

        // 13. 没有剧集的线路：线路号照旧占位，页面上不出现；第一条能播的线路默认选中，主按钮也指向它
        $themes = array_merge(array('default'), array_map(static fn(int $n): string => "niuniucms_template{$n}", $stores));
        foreach ($themes as $theme) {
            mkdir("$site/template/$theme/html", 0755, true);
            foreach (array('video', 'player') as $view) file_put_contents("$site/template/$theme/html/$view.html", preg_replace('/\{inc:[^}]*\}/', '', (string)file_get_contents("$root/template/$theme/html/$view.html")));
        }
        file_put_contents("$site/template/demo/html/demo.html", '{loop:$video[\'play_data\'] $p $k}{if:!empty($p[\'info\'])}[{$p.n}{if:$k==$first_play_key} key{/if}{if:$p[\'n\']==$first_play_n} n{/if}]{/if}{/loop}');
        $names = array('线路甲', '线路乙', '线路丙', '线路丁');
        $plans = array(array(0, 2, 3), array(0, 0, 2), array(2, 0, 2), array(3), array(0, 0), array_map(static fn(): int => $r->pick(array(0, 2, 3)), range(1, 4)));
        $lines = array();
        propSandbox(null, array('url_rewrite_on' => 1, 'path' => './', 'route' => array('play' => 'plays'), 'vodplayer' => array('p0' => array('show' => $names[0]), 'p1' => array('show' => $names[1]), 'p2' => array('show' => $names[2]), 'p3' => array('show' => $names[3]))), array(), static function () use ($r, $plans, &$lines): void {
            foreach ($plans as $plan) {
                $urls = array_map(static fn(int $eps): string => $eps ? implode('#', array_map(static fn(int $e): string => "第{$e}集\$https://v.example/{$e}.m3u8", range(1, $eps))) : $r->pick(array('', '#', 'x', '第1集$javascript:alert(1)')), $plan);
                $lines[] = \App\Service\Content\VideoService::playData(implode('$$$', array_map(static fn(int $k): string => "p{$k}", array_keys($plan))), implode('$$$', $urls), '', 9);
            }
        });
        file_put_contents("$site/lines.json", json_encode(array($themes, $lines)));
        $got = !class_exists('DOMDocument') ? array() : $runChildPhp(<<<'PHP'
require_once $root . '/core/model/view.php';
class Stub { public static function __callStatic($name, $args) { return array('read' => $GLOBALS['video'], 'accessUser' => $GLOBALS['access'], 'videoVisible' => true, 'forArea' => array(), 'ensureVideoTagsAndRelated' => array())[$name] ?? false; } }
foreach (array('Content\VideoService', 'Content\ContentVisibilityService', 'Content\CateService', 'Content\LikeService', 'Content\FavoriteService', 'Content\RelationService', 'Front\AdService') as $class) class_alias('Stub', 'App\Service\\' . $class);
App::set('conf', $conf = array('cache_path' => "$site/runtime/cache/", 'log_path' => "$site/runtime/log/", 'disabled_addons' => 1, 'url_rewrite_on' => 1));
$render = static function (string $__view, array $__vars): string {
    extract($__vars);
    ob_start();
    include _file($GLOBALS['site'] . "/template/{$__view}.html");
    return (string)ob_get_clean();
};
libxml_use_internal_errors(true);
$dom = static function (string $html): DOMXPath {
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    return new DOMXPath($doc);
};
$texts = static fn(DOMXPath $x, string $query): array => array_map(static fn(DOMNode $node): string => trim((string)preg_replace('/\s+/u', ' ', $node->textContent)), iterator_to_array($x->query($query), false));
list($themes, $lines) = json_decode(file_get_contents("$site/lines.json"), true);
// 侧栏榜单等区块一律给空数据
preg_match_all('/\{block:(\w+)/', implode('', array_map('file_get_contents', glob("$site/template/*/html/*.html"))), $m);
foreach (array_unique($m[1]) as $name) eval("function block_{$name}(\$config) { return array(); }");
$out = array();
foreach ($lines as $k => $play) {
    $video = array('vid' => 9, 'cid' => 1, 'name' => '片名', 'url' => 'vods-9.html', 'pic' => '/p.jpg', 'content' => '', 'play_data' => $play);
    error_reporting(E_ALL);
    foreach (array(false, true) as $access) {
        $data = \App\Service\Front\VodService::build(9, 0, 0, $conf, array(1 => array('cup' => 0)), array());
        $out[$k]['data'][] = array($data['play_urls'], $data['first_play_key'], $data['first_play_n']);
    }
    $out[$k]['demo'] = $render('demo/html/demo', $data);
    error_reporting(E_ERROR | E_PARSE); // 页头、榜单这些不在本用例范围内的变量没有赋值
    foreach ($themes as $theme) {
        $html = $render("$theme/html/video", $data + array('conf' => $conf));
        $x = $dom($html);
        $shown = array();
        foreach ($play as $line) {
            $last = $line['info'] ? end($line['info'])['url'] : '';
            $links = $last === '' ? array() : iterator_to_array($x->query('//a[@href="' . $last . '"]'), false);
            // 主题 10 靠 is-active 显示面板，其余主题用 hidden 收起
            $open = array_filter($links, static fn(DOMNode $a): bool => !$x->query('ancestor-or-self::*[@hidden]' . ($theme === 'niuniucms_template10' ? '|ancestor::*[@role="tabpanel"][not(contains(@class, "is-active"))]' : ''), $a)->length);
            $shown[$line['n']] = array(count($links) > 0, count($open) > 0);
        }
        $out[$k]['video'][$theme] = array(
            'blocked' => str_contains($html, 'template blocked'),
            'empty' => $x->query('//a[normalize-space(@href)="" and @href]')->length,
            'tabs' => $texts($x, '//*[@role="tab"]'),
            'selected' => $texts($x, '//*[@role="tab"][@aria-selected="true"]'),
            'lit' => $texts($x, '//*[@role="tab"][contains(concat(" ", normalize-space(@class), " "), " is-active ") or contains(concat(" ", normalize-space(@class), " "), " active ")]'),
            'order' => $x->query('//*[@role="tab"][@tabindex and (@tabindex="0") != (@aria-selected="true")]')->length,
            'panes' => array_map(static fn(DOMElement $pane): string => ($pane->hasAttribute('hidden') ? 'hidden' : '') . (preg_match('/(?:^|\s)is-active(?:\s|$)/', $pane->getAttribute('class')) ? 'active' : ''), iterator_to_array($x->query('//*[@role="tabpanel" or @data-t1-src-panel or @data-t3-source-pane or @data-t6-src-pane]'), false)),
            'text' => trim((string)preg_replace('/\s+/u', ' ', $x->document->textContent)),
            'shown' => $shown,
            'hero' => array_values(array_unique(array_map(static fn(DOMNode $a): string => $a->getAttribute('href'), iterator_to_array($x->query('//a[contains(@class, "t3-btn-watch") or contains(@class, "t4-btn-crimson") or contains(@class, "t5-btn-gold") or contains(@class, "t6-btn--gold") or contains(@class, "t7-btn-grad") or contains(@class, "t9-btn-primary") or contains(@class, "t10-btn-primary")]'), false)))),
        );
        $html = $render("$theme/html/player", $data + array('conf' => $conf, 'user_access' => '1', 'play_from' => $data['first_play_n'], 'play_name' => 'x'));
        $x = $dom($html);
        $out[$k]['player'][$theme] = array(
            'blocked' => str_contains($html, 'template blocked'),
            'empty' => $x->query('//a[normalize-space(@href)="" and @href]')->length,
            'lines' => $texts($x, '//a[starts-with(@id, "vodSource-")]'),
            'current' => $texts($x, '//a[starts-with(@id, "vodSource-")][@aria-current="page" or contains(@class, "selectedOptionCard__") and not(contains(@class, "unselectedOptionCard__"))]'),
        );
    }
}
echo json_encode($out);
PHP, $site);
        foreach ($got as $k => $seen) {
            $play = $lines[$k];
            $open = array_filter($play, static fn(array $line): bool => $line['info'] !== array());
            $first = (int)array_key_first($open);
            $label = array_values(array_map(static fn(array $line): string => $line['name'], $open));
            $hidden = array_values(array_map(static fn(array $line): string => $line['name'], array_diff_key($play, $open)));
            $url = $open ? $play[$first]['url'] : '';
            $case = ' with lines ' . $json(array_map(static fn(array $line): int => count($line['info']), $play));
            $is($seen['data'], array(array('', 0, 1), array($url, $open ? $first : 0, $open ? $play[$first]['n'] : 1)), 'VodService::build() for a visitor without and with access' . $case);
            $is($seen['demo'], implode('', array_map(static fn(array $line): string => "[{$line['n']}" . ($line === $play[$first] ? ' key n' : '') . ']', $open)), 'a template that reads $first_play_key and $first_play_n' . $case);
            foreach ($themes as $theme) {
                $view = $seen['video'][$theme];
                $what = "{$theme}/video.html" . $case;
                $is(array($view['blocked'], $view['empty']), array(false, 0), "{$what} [blocked, empty links]");
                foreach ($label as $name) propAssert(str_contains($view['text'], $name), "{$what} does not show {$name}");
                foreach ($hidden as $name) propAssert(!str_contains($view['text'], $name), "{$what} shows {$name}, which has no episodes");
                foreach ($open as $line) propAssert($view['shown'][$line['n']][0], "{$what} has no link to the episodes of {$line['name']}");
                if ($theme !== 'default') {
                    $n = (int)substr($theme, 18);
                    $is($view['tabs'], $label, "{$what} line tabs");
                    $is(array($view['selected'], $view['lit']), $open ? array(array($label[0]), array($label[0])) : array(array(), array()), "{$what} selected tab");
                    $is($view['order'], 0, "{$what} line tabs whose place in the tab order does not match their state");
                    $is(array_keys(array_filter($view['shown'], static fn(array $line): bool => $line[1])), $open ? array($play[$first]['n']) : array(), "{$what} lines with a visible panel");
                    // 没有剧集的线路连面板也不输出；主题 5、6、9、10 的面板另有 is-active（主题 6、10 的样式靠它显示）
                    $is($view['panes'], array_slice(array_pad(array(in_array($n, array(5, 6, 9, 10), true) ? 'active' : ''), 9, $n === 10 ? '' : 'hidden'), 0, count($open)), "{$what} panels");
                    if (in_array($n, array(3, 4, 5, 6, 7, 9, 10), true)) $is($view['hero'], $open ? array($url) : ($n === 4 ? array('#t4Episodes') : array()), "{$what} main button");
                }
                $view = $seen['player'][$theme];
                $what = "{$theme}/player.html" . $case;
                $is(array($view['blocked'], $view['empty'], $view['lines'], $view['current']), array(false, 0, $label, $open ? array($label[0]) : array()), "{$what} [blocked, empty links, lines, current line]");
            }
        }
    } finally {
        rmdir_recusive($site);
    }
});

// =========================================================================
// P100: 快速采集的批次快照、原子更换与清理；播放线路的对齐、合并与切集；源站数据、分类名与评分的归一；同页查重、缓存刷新与回滚计数；
//       出站请求的总时限、状态码和逐跳检查；上传图片的扩展名、FTP 失败与本地清理、缩略图
// =========================================================================
runProperty('P100', 'Pinned collection snapshots, aligned play groups, normalized source rows, same-page dedup and cache refreshes, outbound deadlines and status codes, stored image types, failed FTP uploads and thumbnails', 1, static function (PropRng $r, int $t) use ($runChildPhp, $dbBoot) {
    $json = static fn($v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $is = static function ($got, $want, string $what) use ($json): void {
        propAssert($got === $want, $what . ': got ' . $json($got) . ', expected ' . $json($want));
    };
    $private = static function (string $method): ReflectionMethod {
        $m = new ReflectionMethod(\App\Service\Collection\ApiExecutionService::class, $method);
        if (PHP_VERSION_ID < 80100) $m->setAccessible(true);
        return $m;
    };
    $u = static fn($n): string => "https://v.example/{$n}.m3u8";
    $site = sys_get_temp_dir() . '/p100_' . getmypid() . '_' . bin2hex(random_bytes(4));
    mkdir($site . '/runtime', 0755, true);
    try {
        // 1. 新片入库：play_from 最多 255 个字符，放不下的线路整条跳过，后面较短的照样收；地址、服务器和说明与留下的线路逐条对应，写库时不会再被截断
        $payload = $private('videoRowPayload');
        for ($i = 0; $i < 30; $i++) {
            $urls = $servers = $notes = $fit = array();
            for ($n = $r->range(1, 40); $n > 0; $n--) {
                $code = 'p' . $r->str(1, $r->pick(array(3, 12, 60)), 'abcdefghij0123456789');
                if (isset($urls[$code])) continue;
                $urls[$code] = '第1集$' . $u($code);
                $servers[$code] = $r->pick(array('', 'no', 'server' . $n));
                $notes[$code] = $r->pick(array('', '说明', str_repeat('长', $r->range(1, 40))));
                if (strlen(implode('$$$', array_merge($fit, array($code)))) <= 255) $fit[] = $code;
            }
            $item = array('vod_name' => 'x');
            foreach (array('from' => array_keys($urls), 'url' => $urls, 'server' => $servers, 'note' => $notes) as $k => $list) $item['vod_play_' . $k] = implode('$$$', $list);
            $row = $payload->invoke(null, $item, 3, $urls, array('filter' => 0));
            $want = array('play_from' => implode('$$$', $fit), 'play_url' => implode('$$$', array_intersect_key($urls, array_flip($fit))));
            // 合起来超过 255 个字符时，从最后一条线路起清空
            foreach (array('play_server' => $servers, 'play_note' => $notes) as $field => $list) {
                $list = array_values(array_intersect_key($list, array_flip($fit)));
                for ($k = count($list) - 1; mb_strlen(implode('$$$', $list), 'UTF-8') > 255; $k--) $list[$k] = '';
                $want[$field] = implode('$$$', $list);
            }
            $what = 'a new film with the lines ' . implode(',', array_keys($urls));
            $is(array_intersect_key($row['arr'], $want), $want, $what);
            $is(\App\Service\Content\VideoService::fitColumns($row['arr']), $row['arr'], $what . ', cut to the column widths');
            $is($row['cj_play_from'], array_keys($urls), $what . ', lines offered to a film already stored');
        }

        // 2. 源站 dl 里的线路名或地址带有 `$$$`、以 `$` 结尾，或夹着入库时会剥掉的引号：后面的线路都不错位
        $rows = static fn(array $list): array => \App\Service\Collection\ApiExecutionService::normalizeSourceRows($list, 'videolist');
        $is(array_map(static fn(array $v): array => array($v['vod_play_from'], $v['vod_play_url'], $v['vod_play_server'], $v['vod_play_note']), $rows(array(
            array('dl' => array('a$$$b' => '第1集$', 'mockm3u8' => '第1集$' . $u(1))),
            array('dl' => array('x' => '第1集$' . $u(1) . '$$$第2集$' . $u(2), 'y' => '第1集$' . $u(3))),
            array('vod_play_from' => 'own', 'vod_play_url' => '第1集$' . $u(9), 'dl' => array('$$$' => '第1集$' . $u(1), 'z' => '', 'w' => array('x'), 'q' => null)),
        ))), array(
            array('ab$$$mockm3u8', '第1集$#$$$第1集$' . $u(1), 'no$$$no', '$$$'),
            array('x$$$y', '第1集$' . $u(1) . '#第2集$' . $u(2) . '$$$第1集$' . $u(3), 'no$$$no', '$$$'),
            array('own', '第1集$' . $u(9), '', ''),
        ), 'lines built from dl: names, addresses, servers, notes');
        for ($i = 0; $i < 40; $i++) {
            $dl = $want = array();
            for ($n = $r->range(1, 6); $n > 0; $n--) {
                $key = $r->pick(array('', '$', '$$$', '"', '$"$$')) . 'k' . $n . $r->pick(array('', '$$$', "'", '$$"$'));
                $dl[$key] = '第1集$' . $u($n) . $r->pick(array('', '#', '#第2集$', '$$$第2集$', '$"$$第2集$' . $u("{$n}-2"), "#第2集$'"));
                $want['k' . $n] = $u($n);
            }
            $arr = $payload->invoke(null, $rows(array(array('vod_name' => 'x', 'dl' => $dl)))[0], 3, $want, array('filter' => 0))['arr'];
            $seen = array();
            foreach (\App\Service\Content\VideoService::playData($arr['play_from'], $arr['play_url'], '', 1) as $line) $seen[$line['from']] = $line['info'][0]['play_url'] ?? '';
            $is($seen, $want, 'first address of each line built from dl ' . $json($dl));
        }

        // 3. 合并播放地址：先算出结果，和现有地址不同才算更新。第一条线路不在这次的数据里，必须原样保留
        $mergeUpdates = $private('mergePlayUpdates');
        $merge = static function (string $from, string $url, string $incoming, string $owner = '', array $owned = array()) use ($mergeUpdates): array {
            $des = $color = '';
            $state = array('groups' => $owned);
            $update = $mergeUpdates->invokeArgs(null, array(array('play_from' => $from, 'play_url' => $url, 'play_server' => '', 'play_note' => ''),
                array('mockm3u8'), array($incoming), array(''), array(''), array('uprule' => 'a', 'urlrole' => 1), &$des, &$color, $owner, &$state));
            return array($update, $state['groups']);
        };
        $first = '第1集$' . $u(9);
        $two = '第1集$' . $u(1) . '#第2集$' . $u(2);
        foreach (array(
            'a subset of the stored episodes' => array($two, '第1集$' . $u(1), null),
            'the stored episodes in another order' => array($two, '第2集$' . $u(2) . '#第1集$' . $u(1), null),
            'no address at all' => array($two, '', null),
            'the first episode of an empty line' => array('', '第1集$' . $u(1), '第1集$' . $u(1)),
            'an episode next to an empty segment' => array('第1集$' . $u(1) . '##第2集$' . $u(2), '第3集$' . $u(3), $two . '#第3集$' . $u(3)),
            'an episode next to a name with an entity' => array('It&#39;s$' . $u(1), '第2集$' . $u(2), 'It&#39;s$' . $u(1) . '#第2集$' . $u(2)),
        ) as $case => list($old, $incoming, $want)) {
            list($update) = $merge('first$$$mockm3u8', $first . '$$$' . $old, $incoming);
            $is($update['play_url'] ?? null, $want === null ? null : $first . '$$$' . $want, "merging {$case}");
        }
        // 组尾 `$` 与分隔符之间补的 `#` 不是内容
        $is($merge('mockm3u8$$$first', $two . '#第3集$#$$$' . $first, $two . '#第3集$')[0], array(), 'merging a line that is still waiting for its last address');
        // 放不下的线路不登记归属；源站没给地址时归属保持原样
        $owner = hash('sha256', "demo\0" . 1);
        $hd = 'HD$' . $u(1);
        $full = implode('$$$', array_map(static fn(int $n): string => str_pad('p' . $n, 20, 'x'), range(1, 11)));
        $is($merge($full, implode('$$$', array_fill(0, 11, $hd)), $hd, $owner), array(array(), array()), 'a line that does not fit: update, ownership');
        list($update, $owned) = $merge('first', $hd, $hd, $owner);
        $is(array($update['play_from'] ?? '', array_keys($owned)), array('first$$$mockm3u8', array('mockm3u8')), 'a line that fits: play_from, ownership');
        $is($merge('first$$$mockm3u8', $hd . '$$$' . $hd, '', $owner, $owned), array(array(), $owned), 'an owned line sent without an address: update, ownership');

        // 4. 播放页切集：集名里的 `&#39;` 不是分集符，显示时也不再转义一次；尖括号和引号照常转义，地址末尾的 `&` 不影响切集
        $line = \App\Service\Content\VideoService::playData('mockm3u8', 'It&#39;s$' . $u(1) . '#&#x4E2D;文$' . $u(2) . '#<b>"3"$' . $u(3) . '?a=1&#第4集$' . $u(4), '', 7)[0];
        $is(array_map(static fn(array $ep): array => array($ep['name'], $ep['play_url']), $line['info']),
            array(array('It&#39;s', $u(1)), array('&#x4E2D;文', $u(2)), array('&lt;b&gt;&quot;3&quot;', $u(3) . '?a=1&'), array('第4集', $u(4))), 'episodes whose names contain entities');

        // 5. 豆瓣分：库里读回的是 "8.0"，采集来的可能是 8、8.0 或 "8"，同一个分数不算差异；分数真变了仍要报
        $import = \App\Service\Collection\ApiImportService::class;
        for ($n = 0; $n <= 99; $n++) {
            $stored = array('douban_score' => sprintf('%.1f', $n / 10));
            foreach (array($n / 10, (string)($n / 10), $stored['douban_score']) as $sent) {
                $new = array('douban_score' => $import::fastDbBuildVodRow(array('vod_douban_score' => $sent), 3)['douban_score']);
                $is(array($new, $import::fastDbDiffFields($stored, $new), $import::fastDbDiffSnapshot($stored, $new), $import::fastDbDiffFields($stored, array('douban_score' => (float)$sent))),
                    array($stored, array(), array(), array()), 'score ' . $json($sent) . ' from the source against ' . $json($stored) . ': row, changed fields, snapshot, changed fields for a float');
            }
            $is($import::fastDbDiffFields($stored, array('douban_score' => sprintf('%.1f', ($n + 1) % 100 / 10))), array('豆瓣分'), 'a score that changed from ' . $stored['douban_score']);
        }

        if (class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            // 6~9 共用的引导：商店清单、下载、改名、剩余内存和清缓存换成可观察的桩，入库、建批次、清理都是真实代码
            $boot = $dbBoot . <<<'PHP'
use App\Service\Collection\ApiExecutionService as Api;
use App\Service\Collection\ApiImportService as Import;
class Cloud
{
    public static function codes($cacheOnly = false) { return array('api' => $GLOBALS['store'] ?? array()); }
    public static function cloudPayload($cacheOnly = false) { return self::codes(); }
    public static function storeBase() { return 'https://store.example/'; }
    public static function storeUrl($url) { return $url; }
}
class Main extends Db // 读写都走主库
{
    public int $commitFails = 0;      // 接下来几次提交失败，而且事务还开着
    public array $versions = array(); // 每次提交时的整页缓存版本
    protected function getReadLink(): ?PDO { return $this->connect(); }
    public function commit(): bool
    {
        $this->versions[] = cache_get('page_content_ver');
        return $this->commitFails-- > 0 ? false : parent::commit();
    }
}
class_alias('Cloud', 'App\Service\System\CloudOpsService');
class_alias('Quiet', 'App\Service\System\ContentSchema');
require_once "$root/core/model/art.php";
function tag_format(&$row) {}
eval('namespace App\Service\Collection\Traits;
function http_download_to_file($url, $dest, ...$more) { file_put_contents($dest, $GLOBALS["remote"]); return array("ok" => true, "error" => "ok"); }
function rename($from, $to) { return isset($GLOBALS["rename"]) ? $GLOBALS["rename"]($from, $to) : \rename($from, $to); }
function memory_headroom() { return $GLOBALS["headroom"] ?? \memory_headroom(); }
function https_request($url, ...$more) { return $GLOBALS["fetch"]($url); }
function page_cache_bump($force = false) { $GLOBALS["calls"][] = "bump"; return true; }
function content_cache_delete($prefix, $ids) { $GLOBALS["calls"][] = $prefix . implode(",", (array)$ids); }
namespace App\Service\Collection;
function https_request($url, $post = "", $cookie = "", $timeout = 30, $ms = 0, $maxBytes = 0, $context = "", &$httpStatus = null) { $httpStatus = 200; return $GLOBALS["fetch"]($url); }');
$film = static fn(int $id, string $name, array $more = array()): array => $more + array('vod_id' => $id, 'type_id' => 1, 'type_name' => '电影', 'vod_name' => $name, 'vod_year' => 2020, 'vod_play_from' => 'mockm3u8', 'vod_play_url' => "第1集\$https://v.example/{$id}.m3u8");
$many = array_map(static fn(int $n): string => str_pad('line' . $n, 22, 'x'), range(1, 12)); // 只放得下 10 条
$conf0 = array(
    'cloud_api' => 'https://store.example/', 'tag_num' => 5, 'api_api' => array('vod' => array('uprule' => 'a', 'urlrole' => 0)),
    'vodplayer' => array_fill_keys(array_merge(array('mockm3u8'), $many), array('status' => '1', 'from' => 'x', 'show' => 'x')),
    'api' => array('demo' => array('api' => 'https://src.example/api', 'code' => 'demo', 'model' => 0)),
    'bind' => array('demo' => array(1 => array('cid' => 3, 'name' => '电影', 'unique' => true), 2 => array('cid' => 4, 'name' => '剧集', 'unique' => true)), 'news' => array('资讯' => 5)),
);
$n0 = ' INTEGER NOT NULL DEFAULT 0';
$ddl = $cateDdl . "; INSERT INTO nn_cate (cid, name, model) VALUES (4, '剧集', 0); ALTER TABLE nn_cate ADD seo_title TEXT; ALTER TABLE nn_cate ADD seo_key TEXT; ALTER TABLE nn_cate ADD seo_des TEXT"
    . "; INSERT INTO nn_kv (k, v) VALUES ('vod_origin_schema_v2', '1'), ('article_tag_schema_v1', '{\"done\":1}')"
    . '; CREATE TABLE nn_vod (vid INTEGER PRIMARY KEY, ' . implode(" TEXT NOT NULL DEFAULT '', ", array_diff(\App\Service\Content\VideoService::allColumns(), array('vid'))) . " TEXT NOT NULL DEFAULT '')"
    . '; CREATE TABLE nn_vod_vid (vid INTEGER PRIMARY KEY, cid INTEGER); CREATE TABLE nn_vod_sticky (vid INTEGER PRIMARY KEY, cid INTEGER); CREATE TABLE nn_vod_category_guard (vid INTEGER PRIMARY KEY, alias TEXT, cid INTEGER, updated_at INTEGER)'
    . "; CREATE TABLE nn_vod_origin (source TEXT, remote_id INTEGER, vid INTEGER, alias TEXT, type_id INTEGER, type_name TEXT, type_path TEXT, suggested_cid$n0, source_year TEXT, source_douban_id INTEGER, excluded$n0, mismatch$n0, verified$n0, checked_at$n0, PRIMARY KEY (source, remote_id, vid))"
    . "; CREATE TABLE nn_api_import_batch (id INTEGER PRIMARY KEY, source_code TEXT, source_name TEXT, uid INTEGER, note TEXT, status$n0, limit_num$n0, last_page$n0, processed_num$n0, imported_num$n0, updated_num$n0, duplicate_num$n0, total_num$n0, create_date$n0, finish_date$n0, rollback_date$n0, rollback_num$n0)"
    . "; CREATE TABLE nn_api_import_batch_item (id INTEGER PRIMARY KEY, batch_id INTEGER, vid$n0, cid$n0, vod_name TEXT, action_type TEXT, result_status TEXT, diff_fields TEXT, diff_snapshot TEXT, update_scope TEXT NOT NULL DEFAULT '', create_date$n0)"
    . '; CREATE TABLE nn_art (aid INTEGER PRIMARY KEY, cid INTEGER, name TEXT, pic TEXT, content TEXT, views INTEGER, create_date INTEGER, tag TEXT); CREATE TABLE nn_art_aid (aid INTEGER PRIMARY KEY, cid INTEGER)'
    . "; CREATE TABLE nn_tag (tagid INTEGER PRIMARY KEY, name TEXT, count$n0); CREATE TABLE nn_tag_art (tagid INTEGER, aid INTEGER, PRIMARY KEY (tagid, aid)); CREATE TABLE nn_tag_id (id INTEGER PRIMARY KEY, tagid INTEGER, vid INTEGER)"
    . '; CREATE TABLE nn_recycle (id INTEGER PRIMARY KEY, type TEXT, target_id INTEGER, data TEXT, uid INTEGER, create_date INTEGER)';
$start = static function () use ($fresh, $setConf, $conf0, $ddl): Main {
    $setConf($conf0);
    $fresh($ddl);
    App::set('db', $db = new Main(0));
    return $db;
};
$try = static function (callable $work) { try { return $work(); } catch (Throwable $e) { return $e->getMessage(); } };
$out = array();

PHP;
            // 6. 快速采集的批次只读自己的快照副本，中途刷新不影响它；换文件靠改名一步完成，换不上就保留原来的；改名、留副本、存批次都在锁内；清理只删确定没用的
            $got = $runChildPhp($boot . <<<'PHP'
$dir = $site . '/runtime/';
$db = $start();
$pdo = $db->connect();
$v = $tags = array();
foreach (array('v1' => array('甲', 0), 'v2' => array('乙', 10), 'v3' => array('丙', 20)) as $k => list($name, $base)) {
    $v[$k] = json_encode(array('list' => array_map(static fn(int $i): array => $film($base + $i, $name . $i), range(1, 5))));
    $tags[hash('sha256', $v[$k])] = $k;
}
$files = static fn(): array => array_map(static fn(string $name): string => strtr($name, $tags), array_values(array_diff(scandir($dir), array('.', '..', 'fastdb.lock'))));
$live = static fn(): string => strtr(hash_file('sha256', $dir . 'demo.json'), $tags);
$copy = static fn(string $k): string => $dir . 'fastdb_demo_' . hash('sha256', $v[$k]) . '.json';
$prepare = static fn() => $try(static fn() => (int)Import::prepare('demo', 2, 'skip', 'all', 1, false, false)['batch_id']);
$run = static fn(int $id, int $page) => $try(static function () use ($id, $page) { $res = Import::fastDbRun('demo', $page, 2, $id); return $res['status'] . ' ' . $res['inserted']; });
$refresh = static function (string $to) use ($try, $v) { $GLOBALS['remote'] = $v[$to]; return $try(static fn() => count(Import::fastDbLoadList('demo', true, true))); };

// 导到一半：先刷新成新数据，再把当前快照写坏
file_put_contents($dir . 'demo.json', $v['v1']);
$id = $prepare();
$out['refreshed'] = array($run($id, 1), $refresh('v2'), $files());
file_put_contents($dir . 'demo.json', '{"list":[');
array_push($out['refreshed'], $run($id, 2), $run($id, 3), $files(), $pdo->query('SELECT name FROM nn_vod ORDER BY vid')->fetchAll(PDO::FETCH_COLUMN));

// 副本没了：当前快照还是原来那份就继续，并补上副本；已经换掉就停下，换回来能接着导。副本内容不对时不用它
file_put_contents($dir . 'demo.json', $v['v2']);
$id = $prepare();
unlink($copy('v2'));
$out['copy lost'] = array($run($id, 1), $files());
unlink($copy('v2'));
array_push($out['copy lost'], $refresh('v3'), $run($id, 2));
file_put_contents($dir . 'demo.json', $v['v2']);
$out['copy lost'][] = $run($id, 2);
file_put_contents($copy('v2'), '{"list":[{}]}');
array_push($out['copy lost'], $run($id, 3), $files());

// 升级前建的批次：摘要按 json_encode($items) 计算，也没有副本
$id = $prepare();
unlink($copy('v2'));
$state = json_decode($pdo->query("SELECT v FROM nn_kv WHERE k = 'api_batch_state_$id'")->fetchColumn(), true);
$state['digest'] = hash('sha256', json_encode(json_decode($v['v2'], true)['list']));
$pdo->prepare("UPDATE nn_kv SET v = ? WHERE k = 'api_batch_state_$id'")->execute(array(json_encode($state)));
$out['old digest'] = array($run($id, 1), $refresh('v1'), $run($id, 2), $run($id, 3), $files());

// 改名失败：不碰当前快照，不留半成品，也不建批次
$rename = static fn(): bool => false;
$count = static fn(): int => (int)$pdo->query('SELECT count(*) FROM nn_api_import_batch')->fetchColumn();
$before = $count();
$out['cannot replace'] = array($refresh('v2'), $live(), $files());
touch($dir . 'demo.json', time() - 7200); // 过期了会自动刷新
clearstatcache();
array_push($out['cannot replace'], $try(static fn() => Import::fastDbLoadList('demo', true)[0]['vod_name']), $prepare(), $count() - $before);
unlink($dir . 'demo.json');
array_push($out['cannot replace'], $refresh('v2'), $files());

// 换快照、留副本、存批次时，别的进程拿不到锁；做完就放开
$locked = static function () use ($dir): bool {
    $h = fopen($dir . 'fastdb.lock', 'c');
    $free = flock($h, LOCK_EX | LOCK_NB);
    fclose($h);
    return !$free;
};
$held = array();
$rename = static function (string $from, string $to) use ($locked, &$held): bool { $held[] = basename($to) === 'demo.json' ? 'refresh' : 'copy'; $held[] = $locked(); return rename($from, $to); };
$db->before = static function (string $sql) use ($locked, &$held): bool {
    if (preg_match('/^INSERT INTO \W?nn_api_import_batch\b/', $sql)) array_push($held, 'batch', $locked());
    return true;
};
$out['lock'] = array($refresh('v2'), is_int($prepare()), $held, $locked());
$db->before = $rename = null;
$pdo->exec('UPDATE nn_api_import_batch SET status = 1');

// 剩余内存放不下：不读，或读进来也不解码
file_put_contents($dir . 'demo.json', $v['v1']);
Import::fastDbGc();
foreach (array(1000, strlen($v['v2']) + 1000) as $headroom) $out['memory'][] = $refresh('v2');
$headroom = null;
array_push($out['memory'], $live(), $files());

// 清理：在事务里或查不到批次时一个都不删；刷新时只删没有批次引用的副本、中断的下载，以及能重新下载、一天没刷新、没有批次在用的旧快照
$a = str_repeat('a', 64);
$b = str_repeat('b', 64);
foreach (array("fastdb_demo_$a.json" => 0, "fastdb_busy_$b.json" => 48, 'demo.json.dl.7.0a1b2c3d.tmp' => 2, 'demo.json.dl.7.0a1b2c3d.tmp.0a1b2c3d4e5f.part' => 2, 'demo.json.dl.8.0a1b2c3d.tmp' => 0,
    'old.json' => 48, 'mine.json' => 48, 'busy.json' => 48, 'recent.json' => 2, 'fastdb_notes.json' => 48, 'site.lock' => 48) as $name => $hours) {
    file_put_contents($dir . $name, '{}');
    touch($dir . $name, time() - $hours * 3600);
}
$pdo->exec("INSERT INTO nn_api_import_batch (id, source_code, status) VALUES (90, 'busy', 0); INSERT INTO nn_kv (k, v) VALUES ('api_batch_state_90', '{\"digest\":\"$b\"}')");
$store = array('old' => array('fast_down' => '/old.json'), 'mine' => array('api' => 'https://mine.example/'), 'busy' => array('fast_down' => '/busy.json'), 'recent' => array('fast_down' => '/recent.json'));
$all = $files();
$db->beginTransaction();
$out['cleanup'][] = Import::fastDbGc(array('old'));
$db->rollBack();
$pdo->exec('ALTER TABLE nn_api_import_batch RENAME TO gone');
$out['cleanup'][] = Import::fastDbGc(array('old'));
$pdo->exec('ALTER TABLE gone RENAME TO nn_api_import_batch');
$out['cleanup'][] = $files() === $all;
$refresh('v1');
$out['cleanup'][] = array_values(array_diff($all, $files()));
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $site);
            $is($got['refreshed'], array('progress 2', 5, array('demo.json', 'fastdb_demo_v1.json'), 'progress 2', 'done 1', array('demo.json'), array('甲1', '甲2', '甲3', '甲4', '甲5')), 'a batch whose source is refreshed halfway: page 1, items refreshed, files, page 2, page 3, files, films');
            $is($got['copy lost'], array('progress 2', array('demo.json', 'fastdb_demo_v2.json'), 5, '快速采集数据已变化，已导入内容保留；请重新创建批次', 'progress 2', 'done 1', array('demo.json')), 'a batch whose copy is lost: page 1, files, items refreshed, page 2, page 2 with the data back, page 3 with a damaged copy, files');
            $is($got['old digest'], array('progress 0', 5, 'progress 0', 'done 0', array('demo.json')), 'a batch created before the upgrade: page 1, items refreshed, page 2, page 3, files');
            $is($got['cannot replace'], array('快速采集数据已下载，但无法写入 runtime 目录，请检查目录权限和磁盘空间', 'v1', array('demo.json'), '甲1', '无法保存本批次的快照副本，请检查 runtime 目录是否可写、磁盘空间是否足够', 0, '快速采集数据已下载，但无法写入 runtime 目录，请检查目录权限和磁盘空间', array()),
                'a rename that fails: forced refresh, current snapshot, files, first item after an automatic refresh, new batch, batches added, refresh without a snapshot, files');
            $is($got['lock'], array(5, true, array('refresh', true, 'copy', true, 'batch', true), false), 'snapshot lock: items refreshed, batch created, steps and whether the lock was held, lock held afterwards');
            foreach (array(0, 1) as $k) propAssert(str_contains((string)$got['memory'][$k], '剩余内存不足以读取'), 'a snapshot that does not fit in memory: ' . $json($got['memory'][$k]));
            $is(array_slice($got['memory'], 2), array('v1', array('demo.json')), 'after a snapshot that does not fit in memory: current snapshot, files');
            $is($got['cleanup'], array(0, 0, true, array('demo.json.dl.7.0a1b2c3d.tmp', 'demo.json.dl.7.0a1b2c3d.tmp.0a1b2c3d4e5f.part', 'fastdb_demo_' . str_repeat('a', 64) . '.json', 'old.json')), 'files cleaned up inside a transaction, without the batch table, files unchanged so far, files removed by a refresh');

            // 解码时内存耗尽会直接中断请求：半成品由收尾函数删除。这份数据通过了预先估算，真正解码时才超
            $got = $runChildPhp($boot . <<<'PHP'
foreach (array('display_errors' => '0', 'log_errors' => '0', 'memory_limit' => '64M') as $k => $set) ini_set($k, $set);
$setConf($conf0);
$remote = '{"list":[' . str_repeat('{"a":1},', 300000) . '{"a":1}]}';
register_shutdown_function(static function (): void {
    echo json_encode(array(str_contains((string)(error_get_last()['message'] ?? ''), 'Allowed memory size'), count(glob($GLOBALS['site'] . '/runtime/oom.json.dl.*.tmp'))));
});
Import::fastDbLoadList('oom', true, true);
PHP, $site);
            $is($got, array(true, 1), 'a snapshot that exhausts the memory while decoding: fatal error, half-finished file at that moment');
            $is(glob($site . '/runtime/oom.json*'), array(), 'files left after the memory ran out');

            // 7. 视频入库：同页后面的条目按更新后的数据匹配；没有改动的影片不清缓存；来源待确认单独记状态；线路放不下时有提示，再次采集不算变化
            $got = $runChildPhp($boot . <<<'PHP'
use App\Service\Collection\ApiBatchItemService as Items;
use App\Service\Collection\ApiBatchService as Batch;
$seed = static function (array $films) use (&$db, $start): void {
    $db = $start();
    foreach ($films as list($cid, $item, $verified)) {
        $row = array('vid' => $item['vod_id'], 'cid' => $cid, 'alias' => 'a' . $item['vod_id'], 'name' => $item['vod_name'], 'vod_id' => $item['vod_id'], 'year' => $item['vod_year'], 'douban_score' => '8.0', 'play_from' => $item['vod_play_from'], 'play_url' => $item['vod_play_url']);
        foreach (array('vod' => $row, 'vod_vid' => array('vid' => $row['vid'], 'cid' => $cid), 'vod_origin' => array('source' => 'demo', 'remote_id' => $row['vid'], 'vid' => $row['vid'], 'alias' => $row['alias'], 'verified' => $verified)) as $table => $data) {
            $db->connect()->prepare("INSERT INTO nn_$table (" . implode(',', array_keys($data)) . ') VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')')->execute(array_values($data));
        }
    }
};
$import = static function (array $items, string $mode): array {
    $GLOBALS['calls'] = $rows = array();
    $version = cache_get('page_content_ver');
    $lines = Api::importVideoData(array('data' => $items), 'demo', array('mode' => $mode, 'scope' => 'all'), static function (array $receipts) use (&$rows) { $rows = $receipts; });
    return array(array_map(static fn(array $row): array => array($row['vod_name'], $row['action_type'], $row['result_status'], (int)$row['vid'], (int)$row['cid']), $rows), $GLOBALS['calls'], cache_get('page_content_ver') === $version, array_map('strip_tags', $lines));
};
$table = static fn(string $sql): array => App::get('db')->connect()->query($sql)->fetchAll(PDO::FETCH_NUM);
$more = array('vod_play_url' => '第1集$https://v.example/2.m3u8#第2集$https://v.example/2-2.m3u8');
$three = array(array(3, $film(1, '旧片'), 1), array(3, $film(2, '续集'), 1), array(3, $film(5, '待确认'), 0));
$items = array($film(1, '旧片', array('vod_douban_score' => 8)), $film(2, '续集', $more), $film(5, '待确认'));

$seed($three);
$out['skip'] = array_slice($import($items, 'skip'), 0, 3);
$out['skip with a new film'] = array_slice($import(array($items[0], $film(6, '新片')), 'skip'), 0, 3);
$out['update'] = array_slice($import($items, 'update'), 0, 3);
$seed($three);
file_put_contents($site . '/runtime/demo.json', json_encode(array('list' => $items)));
$preview = Import::fastDbPreview('demo');
$out['preview'] = array($preview['unchanged'], $preview['updatable'], $preview['origin_pending'], $preview['unbound'], array_column($preview['samples']['origin_pending'], 'vod_name'));

// 《丁》从剧集改到电影后，同页的另一部同名剧集不能再匹配到它
$pair = array($film(3, '丁'), $film(77, '丁', array('type_id' => 2, 'type_name' => '剧集')));
$seed(array(array(4, $film(3, '丁'), 1)));
$out['moved preview'] = array_column(Api::previewFastVideoData($pair, 'demo', 'all'), 'status');
$out['moved'] = array($import($pair, 'update')[0], array_map('array_values', $table('SELECT vid, cid, play_url FROM nn_vod ORDER BY vid')), $table('SELECT cid, videos FROM nn_cate WHERE cid IN (3, 4) ORDER BY cid'));

$seed(array());
$wide = $film(8, '多线路', array('vod_play_from' => implode('$$$', $many), 'vod_play_url' => implode('$$$', array_map(static fn(string $code): string => "第1集\$https://v.example/$code.m3u8", $many))));
$first = $import(array($wide), 'update');
$out['too many lines'] = array($first[3], $table("SELECT (length(play_from) - length(replace(play_from, '\$\$\$', ''))) / 3 + 1, (length(play_url) - length(replace(play_url, '\$\$\$', ''))) / 3 + 1 FROM nn_vod"), array_slice($import(array($wide), 'update'), 0, 2));

// 回滚：导入后被人工删掉的那部不算在内
$seed(array(array(3, $film(1, '一'), 1), array(3, $film(2, '二'), 1), array(3, $film(3, '三'), 1)));
$db->connect()->exec("INSERT INTO nn_api_import_batch (id, source_code, status) VALUES (50, 'demo', 1), (60, 'demo', 1); DELETE FROM nn_vod WHERE vid = 2;"
    . "INSERT INTO nn_api_import_batch_item (batch_id, vid, cid, vod_name, action_type, result_status) VALUES (50, 1, 3, '一', 'create', 'create'), (50, 2, 3, '二', 'create', 'create'), (50, 3, 3, '三', 'create', 'create'), (60, 0, 0, '甲', 'skip', 'origin_pending'), (60, 0, 0, '乙', 'skip', 'origin_pending'), (60, 0, 0, '丙', 'skip', 'unbound')");
$res = Batch::rollbackRaw(50);
$out['rollback'] = array($res['code'], $res['rollback_num'] ?? $res['message'], $table('SELECT status, rollback_num FROM nn_api_import_batch WHERE id = 50'), $table('SELECT count(*) FROM nn_vod'));
$stats = Items::skipBreakdownBatch(array(60))[60];
$out['pending'] = array($stats['dominant_label'], array_map(static fn(array $badge): array => array($badge['label'], $badge['count'], Items::paginateFiltered(60, array('action_type' => $badge['filter']))['total']), $stats['items']));
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $site);
            $pending = array('待确认', 'skip', 'origin_pending', 0, 0);
            $is($got['skip'], array(array(array('旧片', 'skip', 'unchanged', 1, 3), array('续集', 'skip', 'skipped_update', 2, 3), $pending), array(), true), 'new films only, page without any: receipts, caches cleared, page cache version kept');
            $is($got['skip with a new film'], array(array(array('旧片', 'skip', 'unchanged', 1, 3), array('新片', 'create', 'create', 6, 3)), array('bump'), true), 'new films only, page with one: receipts, caches cleared, page cache version kept by the repositories');
            $is($got['update'], array(array(array('旧片', 'skip', 'unchanged', 1, 3), array('续集', 'update', 'update', 2, 3), $pending), array('vod_2', 'bump'), true), 'new and changed films: receipts, caches cleared, page cache version kept by the repositories');
            $is($got['preview'], array(1, 1, 1, 0, array('待确认')), 'preview: unchanged, updatable, waiting for confirmation, unbound, samples waiting for confirmation');
            $is($got['moved preview'], array('updatable', 'importable'), 'preview of a film that changes category and a namesake in its old category');
            $is($got['moved'], array(array(array('丁', 'update', 'update', 3, 3), array('丁', 'create', 'create', 4, 4)), array(array(3, '3', '第1集$' . $u(3)), array(4, '4', '第1集$' . $u(77))), array(array(3, 1), array(4, 1))), 'a film that changes category and a namesake in its old category: receipts, films, category counts');
            $is($got['too many lines'], array(array('1、多线路 OK 线路数已达上限'), array(array(10, 10)), array(array(array('多线路', 'skip', 'unchanged', 1, 3)), array())), 'a film with 12 long lines: message, stored lines and address groups, importing it again');
            $is($got['rollback'], array(0, 2, array(array(2, 2)), array(array(0))), 'rolling back three films of which one is already gone: code, count returned, status and count stored, films left');
            $is($got['pending'], array('来源待确认', array(array('未绑定分类', 1, 1), array('来源待确认', 2, 2))), 'a batch with films waiting for confirmation: main reason, badges with their counts and filtered rows');

            // 8. 文章入库：一篇提交失败只丢这一篇，不影响后面的；整页缓存在全部提交之后刷新一次。严格模式提交失败时什么都不留，也不刷新
            $got = $runChildPhp($boot . <<<'PHP'
$_SERVER['time'] = time();
foreach (array('one commit fails' => array(1, false), 'all committed' => array(0, false), 'strict' => array(0, true), 'strict, the commit fails' => array(1, true)) as $case => list($fails, $strict)) {
    $db = $start();
    cache_set('page_content_ver', 'before', 0);
    $calls = array();
    $db->commitFails = $fails;
    $rows = array_map(static fn(string $name): array => array('type_name' => '资讯', 'art_name' => $name, 'art_pic' => '', 'art_content' => '正文'), array('一', '二', '三'));
    $lines = $try(static fn() => array_map('strip_tags', Api::importArtData(array('data' => $rows), 'news', $strict)));
    $pdo = $db->connect();
    $out[$case] = array($lines, $pdo->query('SELECT name FROM nn_art ORDER BY aid')->fetchAll(PDO::FETCH_COLUMN),
        array_map('intval', $pdo->query('SELECT (SELECT count(*) FROM nn_art_aid), (SELECT arts FROM nn_cate WHERE cid = 5), (SELECT count FROM nn_tag)')->fetch(PDO::FETCH_NUM)),
        $db->inTransaction(), array_unique($db->versions), cache_get('page_content_ver'), $calls);
}
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $site);
            foreach (array(
                'one commit fails' => array(array('1、一 ERR', '2、二 OK', '3、三 OK'), array('二', '三'), array(2, 2, 2), array('art_1', 'art_2', 'bump')),
                'all committed' => array(array('1、一 OK', '2、二 OK', '3、三 OK'), array('一', '二', '三'), array(3, 3, 3), array('art_1', 'art_2', 'art_3', 'bump')),
                'strict' => array(array('1、一 OK', '2、二 OK', '3、三 OK'), array('一', '二', '三'), array(3, 3, 3), array('art_1', 'art_2', 'art_3', 'bump')),
                'strict, the commit fails' => array('文章采集提交失败，请重试当前页', array(), array(0, 0, 0), array()),
            ) as $case => list($lines, $names, $counts, $calls)) {
                $is($got[$case], array($lines, $names, $counts, false, array('before'), 'before', $calls), "article import, {$case}: messages, articles, [index rows, category count, tag count], transaction left open, page cache versions at each commit and afterwards, caches cleared at the end");
            }

            // 9. 源站数据：响应带 BOM 也能读；分类列表里的坏条目不会中断绑定；带斜杠的分类建成去掉斜杠的名称并能自动绑定，没有名称的不建
            $got = $runChildPhp($boot . <<<'PHP'
$db = $start();
$fetch = static fn(string $url): string => "\xEF\xBB\xBF" . json_encode(array('page' => 1, 'pagecount' => 3, 'limit' => 20, 'total' => 41, 'list' => array($film(1, '甲'))));
$method = new ReflectionMethod(Api::class, 'fetchJson');
if (PHP_VERSION_ID < 80100) $method->setAccessible(true);
$page = $method->invoke(null, 'https://src.example/api', '', 1, '', 'videolist');
$out['bom'] = array($page['code'], $page['page']['pagecount'] ?? null, array_column($page['data'] ?? array(), 'vod_name'));
$bad = array('x', null, array('type_name' => array('a')), array('type_id' => 9), array('type_name' => null));
$fetch = static fn(string $url): string => json_encode(array('class' => str_contains($url, 'ac=list') ? array_merge($bad, array(array('type_id' => 1, 'type_name' => '资讯'))) : $bad));
$out['classes'] = Api::fetchSourceClassList('https://src.example/api');
cache_set('api_cls_v2:late', array_merge($bad, array(array('type_name' => '资讯'), array('type_name' => 2024))), 3600);
$bound = static fn(string $code) => json_decode((string)$db->connect()->query("SELECT v FROM nn_kv WHERE k = 'bind'")->fetchColumn(), true)[$code] ?? null;
$out['auto bind'] = array($try(static fn() => \App\Service\Collection\ApiArtService::autoBindAll('late', 'https://late.example/api')['success']), $bound('late'));

$db->connect()->exec("INSERT INTO nn_cate (cid, name, model) VALUES (20, '科幻/奇幻', 0)"); // 以前建的，名称里有斜杠
$store = array('shop' => array('api' => 'https://shop.example/api', 'name' => '商店'));
$named = array(array(1, 0, '动作/冒险'), array(3, 0, '<b>剧情</b>'), array(4, 0, '科幻/奇幻'), array(11, 1, '警匪/悬疑'));
$blank = array(array(2, 0, ' / '), array(12, 1, ''), array(21, 2, '孤儿'), array(31, 3, ' '));
// 分类目录接口给出完整的分类树，普通采集接口里还混着没有名称的分类
$fetch = static fn(string $url): string => json_encode(array('class' => array_map(static fn(array $c): array => array('type_id' => $c[0], 'type_pid' => $c[1], 'type_name' => $c[2]),
    str_contains($url, '/fapi/type/') ? $named : array_merge($blank, $named))));
$cates = static fn(): array => $db->connect()->query('SELECT c.name, c.category, p.name FROM nn_cate c LEFT JOIN nn_cate p ON p.cid = c.cup WHERE c.cid >= 20 ORDER BY c.cid')->fetchAll(PDO::FETCH_NUM);
foreach (array('first', 'again') as $k) {
    $setConf($conf0);
    $db->connect()->exec("DELETE FROM nn_kv WHERE k IN ('api', 'bind', 'vodplayer')");
    $res = $try(static fn() => Import::fastCat('shop', true, false));
    $out['categories'][$k] = array($res, array_map(static fn(array $b): array => array($b['cid'], $b['name']), $bound('shop') ?? array()), $cates());
}
$type = array('type' => 1, 'model' => 1, 'display' => 0, 'nav_display' => 1, 'create_date' => 0, 'alias' => '');
Import::buildCategoryTree(array(0 => array('x', array('type_id' => 1, 'type_name' => '时政/要闻'), array('type_id' => 2, 'type_name' => array('a')))), $type, null, true);
$out['article category'] = array_slice($cates(), count($out['categories']['again'][2]));
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $site);
            $is($got['bom'], array(1, 3, array('甲')), 'a page that starts with a BOM: code, pages, films');
            $is($got['classes'], array(array('type_id' => 1, 'type_name' => '资讯')), 'class list whose first response has no usable row');
            $is($got['auto bind'], array(true, array('资讯' => 5)), 'binding a cached class list with malformed rows: success, stored binding');
            $tree = array(array('科幻/奇幻', 0, null), array('动作冒险', 1, null), array('警匪悬疑', 0, '动作冒险'), array('剧情', 0, null));
            foreach ($got['categories'] as $k => list($result, $bound, $created)) {
                $is($created, $tree, "categories created from the class list, {$k}: name, kind, parent");
                // 以前建的「科幻/奇幻」照旧保留、不另建重复分类；它的名称对不上，要改名或手动绑定
                $is(array($result, $bound), array(array('bound' => 3, 'skipped' => 5), array(1 => array(21, '动作/冒险'), 11 => array(22, '警匪/悬疑'), 3 => array(23, '<b>剧情</b>'))), "categories bound to the class list, {$k}: counts, stored binding");
            }
            $is($got['article category'], array(array('时政/要闻', 0, null)), 'article categories created');
        }

        // 10. 出站请求：相对跳转的解析，以及真实的 http.php 连本机临时服务。临时服务的两个端口当作两个来源；域名解析换成固定结果，
        //     系统自己解析不了这些域名，所以请求能到达临时服务，就说明那一跳固定的正是检查过的地址
        foreach (array(
            array('http://[::1]:8080/a/b', '/c', 'http://[::1]:8080/c'),
            array('https://site.example:8443/a/b.html?x=/y/z', 'c.jpg', 'https://site.example:8443/a/c.jpg'),
            array('https://site.example/a', 'HTTP://other.example/x', 'HTTP://other.example/x'),
            array('/a/b', '/c', '/c'),
            array('', 'c.jpg', 'c.jpg'),
        ) as list($base, $to, $want)) $is(http_url_resolve($base, $to), $want, "{$to} redirected from '{$base}'");
        if (extension_loaded('curl') && function_exists('stream_socket_server')) {
            $got = $runChildPhp(<<<'PHP'
putenv('no_proxy=*');
// 临时服务一次应答一个请求，按 [端口序号, 方法, 地址, Cookie, Authorization, 正文, 是否多出 X-Evil 头] 记下来；怎么应答由地址里的参数决定。标准输入关闭时退出
file_put_contents($site . '/server.php', <<<'SERVER'
<?php
$watch = array(stream_socket_server('tcp://127.0.0.1:0'), stream_socket_server('tcp://127.0.0.1:0'), 'in' => STDIN);
echo json_encode(array_map(static fn(int $n): int => (int)substr(strrchr(stream_socket_get_name($watch[$n], false), ':'), 1), array(0, 1))), "\n";
while (true) {
    $ready = $watch;
    $none = null;
    if (!stream_select($ready, $none, $none, 30) || isset($ready['in'])) exit;
    foreach ($ready as $n => $listener) {
        if (!$client = @stream_socket_accept($listener, 1)) continue;
        stream_set_timeout($client, 5);
        for ($head = ''; !str_ends_with($head, "\r\n\r\n") && is_string($line = fgets($client)); ) $head .= $line;
        $field = static fn(string $name): string => preg_match("/^$name: *([^\r]*)/mi", $head, $m) ? $m[1] : '';
        $size = (int)$field('Content-Length');
        list($method, $target) = explode(' ', $head . '  ');
        parse_str((string)parse_url('http://x' . $target, PHP_URL_QUERY), $q);
        file_put_contents($argv[1], json_encode(array($n, $method, $target, $field('Cookie'), $field('Authorization'), $size ? stream_get_contents($client, $size) : '', $field('X-Evil') !== '')) . "\n", FILE_APPEND);
        usleep(1000 * (int)($q['wait'] ?? 0));
        @fwrite($client, 'HTTP/1.1 ' . ($q['code'] ?? 200) . " X\r\nConnection: close\r\n" . (isset($q['to']) ? "Location: {$q['to']}\r\n" : '') . "\r\n" . str_repeat('x', (int)($q['size'] ?? 2)));
        usleep(1000 * (int)($q['hold'] ?? 0)); // 正文已经发完，晚一点才收尾
        fclose($client);
    }
}
SERVER);
$server = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', $site . '/server.php', $site . '/requests'), array(array('pipe', 'r'), array('pipe', 'w'), array('file', $site . '/server.err', 'w')), $pipes);
list($p0, $p1) = json_decode((string)fgets($pipes[1]), true);
list($a, $b) = array("http://a.example:$p0", "http://b.example:$p1");

$dns = array('a.example' => array('127.0.0.1'), 'b.example' => array('127.0.0.1')); // 每查一次用掉一个结果，最后一个一直有效
$source = (string)file_get_contents($root . '/core/func/misc.php');
$at = (int)strpos($source, 'function https_request(');
eval('namespace Net;
    function dns_get_record($host, $type) {
        $list = &$GLOBALS["dns"][rtrim($host, ".")];
        return $type === DNS_A && $list ? array(array("ip" => count($list) > 1 ? array_shift($list) : $list[0])) : array();
    }
    function gethostbyname($host) { return $host; }
' . substr((string)file_get_contents($root . '/core/func/http.php'), 5) . substr($source, $at, strpos($source, "\n}", $at) + 2 - $at));
$requests = static function () use ($site): array {
    $rows = is_file("$site/requests") ? array_map(static fn(string $line): array => json_decode($line, true), file("$site/requests")) : array();
    @unlink("$site/requests");
    return $rows;
};
$to = static fn(string $url, int $code = 302): string => "/?code=$code&to=" . rawurlencode($url);
$chain = static function (int $hops, int $wait) use ($to): string {
    for ($url = "/end?wait=$wait"; $hops > 1; $hops--) $url = $to($url) . "&wait=$wait";
    return $url;
};
$out = array();

// 出厂设置：内网地址一律拒绝，只有明确配置的来源例外；例外只对这一个来源有效，跳出去就重新检查
App::set('conf', array('es_private_origin' => $a, 'cloud_api' => $a));
$out['blocked'][] = array(Net\https_request($a . '/'), array_values(Net\https_request_multi(array($a . '/', $b . '/'))), Net\http_download_to_file($a . '/', $site . '/none/file')['error'], count($requests()));
foreach (array('/next', $b . '/next', 'file:///etc/passwd', "gopher://a.example:$p0/_x") as $next) $out['hops'][] = array(Net\https_request($a . $to($next), '', '', 5, 0, 0, 'es'), count($requests()));
// 建好句柄之后、发出请求之前又查了一次解析：这时变成内网地址，就不会连过去
$dns['flip.example'] = array('8.8.8.8', '127.0.0.1');
$out['rebind'] = array(Net\https_request("http://flip.example:$p0/"), $dns['flip.example'], count($requests()));
mkdir($site . '/dl');
$download = static function (string $url, int $total = 0, string $context = '', array $hosts = array()) use ($site, $requests): array {
    $res = Net\http_download_to_file($url, "$site/dl/file", 4096, 5, 5, '', $total, $context, $hosts);
    $files = array_map('basename', glob("$site/dl/*"));
    array_map(static fn(string $f): bool => unlink("$site/dl/$f"), $files);
    return array($res['error'], $res['http_code'], $files, count($requests()), $res['ok'] ? array($res['bytes'], $res['sha256']) : null);
};
$out['download']['to another private origin'] = $download($a . $to($b . '/next'), 0, 'cloud');

// 以下允许连本机：跳转后的方法、正文、Cookie 和登录头
App::set('conf', array('outbound_block_private' => 0, 'outbound_allow_private_override' => 1));
foreach (array(301, 302, 303, 307, 308) as $code) {
    foreach (array('/next', $b . '/next') as $next) {
        $status = null;
        $body = Net\https_request($a . $to($next, $code), 'k=v', 'sid=1', 5, 0, 0, '', $status);
        $url = $a . $to($next, $code);
        $ch = Net\_curl_setup($url);
        curl_setopt_array($ch, array(CURLOPT_POSTFIELDS => 'k=v', CURLOPT_COOKIE => 'sid=1', CURLOPT_HTTPHEADER => array('Authorization: Bearer t')));
        $out['redirect'][] = array($code, $next === '/next', $body, $status, Net\outbound_curl_exec($ch, $url, 5), array_map(static fn(array $row): array => array($row[0], $row[1], $row[3], $row[4], $row[5]), $requests()));
    }
}
foreach (array('https_request' => array($a, '', "sid=1\r\nX-Evil: 1"), 'http_get' => array($a, "sid=1\r\nX-Evil: 1")) as $fn => $args) {
    ("Net\\$fn")(...$args);
    list($row) = $requests();
    $out['cookie'][$fn] = array($row[3], $row[6]);
}
foreach (array(200, 404, 500) as $code) {
    $status = null;
    $out['status'][] = array(Net\https_request("$a/?code=$code", '', '', 5, 0, 0, '', $status), $status, count($requests()));
}
// 总时限由所有跳转共用。限时 1 秒时每跳至少给 1 秒，所以第二跳能走完，第三跳不再发出
foreach (array('1 second, 3 hops of 0.6 seconds' => array(600, 1, 0), '250 ms, 3 hops of 150 ms' => array(150, 250, 1), '10 seconds, 3 hops of 150 ms' => array(150, 10000, 1)) as $case => list($wait, $timeout, $ms)) {
    $out['deadline'][$case] = array(Net\https_request($a . $chain(3, $wait), '', '', $timeout, $ms), count($requests()));
}
// 并发请求：总量正好用满不算超出，哪怕收尾来得晚；多一个字节才中止
$multi = static function (array $sizes, int $total, int $parallel, int $hold = 0) use ($a, $requests): array {
    $urls = array();
    foreach ($sizes as $n => $size) $urls[] = "$a/$n?hold=$hold&size=$size";
    return array(array_map(static fn($body) => $body === false ? false : strlen($body), array_values(Net\https_request_multi($urls, 5, 5, 4096, $parallel, $total))), count($requests()));
};
$out['budget'] = array($multi(array(1024, 1024, 1), 2048, 1, 100), $multi(array(1024, 1024), 2048, 2, 100), $multi(array(1024, 1025, 1), 2048, 1), $multi(array(5000, 10), 100000, 1));
$out['multi hops'] = array(array_values(Net\https_request_multi(array($a . $to($b . '/next'), $a . $to('file:///etc/passwd')), 5)), count($requests()));
// 下载
foreach (array('a file behind a redirect' => array($a . $to($b . '/f?size=3000')), 'not modified' => array($a . '/?code=304&size=0'), 'a redirect without an address' => array($a . '/?code=302'), 'not found' => array($a . '/?code=404'),
    'too big' => array($a . '/?size=5000'), 'a redirect to a host that is not allowed' => array($a . $to($b . '/next'), 0, '', array('a.example')), 'a host that is not allowed' => array($a . '/', 0, '', array('b.example')),
    'out of time' => array($a . $chain(3, 600), 1)) as $case => $args) $out['download'][$case] = $download(...$args);
$out['download']['no such directory'] = array(Net\http_download_to_file($a . '/', $site . '/none/file')['error'], count($requests()));
array_map('fclose', $pipes);
proc_close($server);
$out['server errors'] = (string)file_get_contents($site . '/server.err');
echo json_encode($out);
PHP, $site);
            $is($got['server errors'], '', 'errors in the test server');
            $is($got['blocked'], array(array(false, array(false, false), 'ssrf', 0)), 'a private address with the default settings: request, parallel requests, download into a missing directory, requests sent');
            $is($got['hops'], array(array('xx', 2), array(false, 1), array(false, 1), array(false, 1)), 'redirects from the one trusted private origin to itself, to another private origin, to file: and to gopher:, body and requests sent');
            $is($got['rebind'], array(false, array('127.0.0.1'), 0), 'a name that turns private after the first check: body, lookups left, requests sent');
            foreach ($got['redirect'] as list($code, $same, $body, $status, $signed, $sent)) {
                $what = "a POST answered with {$code} to " . ($same ? 'the same origin' : 'another origin');
                $is(array($body, $status, $signed), array('xx', 200, 'xx'), "{$what}: body, status, body of the signed request");
                $next = $same ? ($code >= 307 ? array('POST', 'k=v') : array('GET', '')) : array('GET', '');
                $is($sent, array(
                    array(0, 'POST', 'sid=1', '', 'k=v'), array($same ? 0 : 1, $next[0], $same ? 'sid=1' : '', '', $next[1]),
                    array(0, 'POST', 'sid=1', 'Bearer t', 'k=v'), array($same ? 0 : 1, $next[0], $same ? 'sid=1' : '', $same ? 'Bearer t' : '', $next[1]),
                ), "{$what}: origin, method, cookie, authorization and body of each request");
            }
            $is($got['cookie'], array_fill_keys(array('https_request', 'http_get'), array('sid=1X-Evil: 1', false)), 'a cookie with a line break: cookie sent, extra header sent');
            $is($got['status'], array(array('xx', 200, 1), array('xx', 404, 1), array('xx', 500, 1)), 'an answer: body, status, requests sent');
            foreach ($got['deadline'] as $case => list($body, $sent)) {
                $late = !str_starts_with($case, '10 seconds');
                propAssert($body === ($late ? false : 'xx') && ($late ? $sent <= 2 : $sent === 3), "a limit of {$case}: body " . $json($body) . ", {$sent} requests");
            }
            $is($got['budget'], array(array(array(1024, 1024, false), 2), array(array(1024, 1024), 2), array(array(1024, false, false), 2), array(array(false, 10), 2)), 'parallel requests that use up the total exactly, the same two at a time, one byte over the total, one body over its own limit: sizes, requests sent');
            $is($got['multi hops'], array(array('xx', false), 3), 'parallel requests redirected to another origin and to file:, bodies and requests sent');
            propAssert(array_shift($got['download']['out of time']) === 'timeout' && $got['download']['out of time'][1] === array() && $got['download']['out of time'][2] <= 2, 'a download out of time: ' . $json($got['download']['out of time']));
            unset($got['download']['out of time']);
            $is($got['download'], array(
                'to another private origin' => array('ssrf', 302, array(), 1, null),
                'a file behind a redirect' => array('ok', 200, array('file'), 2, array(3000, hash('sha256', str_repeat('x', 3000)))),
                'not modified' => array('http_error', 304, array(), 1, null),
                'a redirect without an address' => array('http_error', 302, array(), 1, null),
                'not found' => array('http_error', 404, array(), 1, null),
                'too big' => array('too_big', 200, array(), 1, null),
                'a redirect to a host that is not allowed' => array('host_not_allowed', 302, array(), 1, null),
                'a host that is not allowed' => array('host_not_allowed', 0, array(), 0, null),
                'no such directory' => array('open_failed', 0),
            ), 'downloads: error, status, files left, requests sent, [size, hash]');
        }

        // 11. 上传图片、FTP 与本地清理、缩略图。FTP 换成 $onUpload，来源站换成 $web，其余都是真实代码
        if (class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true) && function_exists('openssl_encrypt') && function_exists('imagecreatefromstring') && function_exists('finfo_open')) {
            mkdir($site . '/img/upload', 0755, true);
            $got = $runChildPhp($dbBoot . <<<'PHP'
use App\Service\System\StorageService as Store;
use App\Service\System\ThumbnailService as Thumb;
$setConf(array('auth_key' => str_repeat('ab', 32), 'upload_url' => '/upload/'));
$ready = new ReflectionProperty(App\Service\System\AttachmentSchema::class, 'ready');
if (PHP_VERSION_ID < 80100) $ready->setAccessible(true);
$ready->setValue(null, true);
eval(str_replace('class AttachmentStorage', 'class StorageBase', substr((string)file_get_contents($root . '/core/app/Service/System/AttachmentStorage.php'), 5)));
class FtpStub extends App\Service\System\StorageBase
{
    public static function upload(array $c, string $path, string $file, ?callable $onUploaded = null): string
    {
        ($GLOBALS['onUpload'])($path);
        if ($onUploaded) $onUploaded();
        return $c['public_url'] . '/' . $path;
    }
}
class_alias('FtpStub', 'App\Service\System\AttachmentStorage');
$ftp = array('backend' => 'ftp', 'host' => 'ftp.example', 'user' => 'u', 'password' => xn_encrypt('p'), 'public_url' => 'https://cdn.example', 'keep_local' => 0);
$start = static function (array $storage) use ($fresh): PDO {
    $memo = &kv_request_cache();
    $memo = array();
    return $fresh("INSERT INTO nn_kv (k, v) VALUES ('attachment_storage', '" . json_encode($storage) . "'); CREATE TABLE nn_attachments (id INTEGER PRIMARY KEY, url_hash TEXT UNIQUE, url TEXT, origin_hash TEXT, origin TEXT, path TEXT, backend TEXT, profile TEXT, bytes INTEGER, sha256 TEXT, created INTEGER, stored_id INTEGER NOT NULL DEFAULT 0);
        CREATE TABLE nn_attachment_transfers (job_id INTEGER, source_hash TEXT, path TEXT, origin TEXT, bytes INTEGER, sha256 TEXT, uploaded INTEGER, updated INTEGER, PRIMARY KEY (job_id, source_hash));
        CREATE TABLE nn_attachment_jobs (id INTEGER PRIMARY KEY, options TEXT, state TEXT, phase INTEGER, scan_cursor INTEGER, scanned INTEGER, created INTEGER, updated INTEGER, stats_ready INTEGER, pending_count INTEGER, done_count INTEGER, failed_count INTEGER, skipped_count INTEGER, reused_count INTEGER);
        CREATE TABLE nn_attachment_items (id INTEGER PRIMARY KEY, job_id INTEGER, kind TEXT, record_id INTEGER, field TEXT, title TEXT, source TEXT, source_hash TEXT, asset_id INTEGER, state TEXT, error TEXT, started_at INTEGER, finished_at INTEGER, elapsed_ms INTEGER, result_url TEXT, sort_id INTEGER);
        CREATE TABLE nn_vod (vid INTEGER PRIMARY KEY, name TEXT, pic TEXT, pic_slide TEXT, content TEXT); CREATE TABLE nn_art (aid INTEGER PRIMARY KEY, name TEXT, pic TEXT, content TEXT); CREATE TABLE nn_cate (cid INTEGER PRIMARY KEY, name TEXT, content TEXT);
        CREATE TABLE nn_ad (id INTEGER PRIMARY KEY, name TEXT, img_url TEXT); CREATE TABLE nn_recycle (id INTEGER PRIMARY KEY, type TEXT, target_id INTEGER, data TEXT)")->connect();
};
$files = static function () use ($site): array {
    $list = array();
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$site/upload", FilesystemIterator::SKIP_DOTS)) as $f) $list[] = substr((string)$f, strlen($site) + 1);
    sort($list);
    return $list;
};
$logged = static function () use ($site): array {
    $list = array();
    foreach (glob("$site/log/*/attachment_error.php") as $f) {
        foreach (file($f, FILE_IGNORE_NEW_LINES) as $line) $list[] = rtrim(substr((string)strrchr($line, "\t"), 1));
        unlink($f);
    }
    return $list;
};
$draw = static function (string $type, int $w = 8, int $h = 6, ?callable $paint = null): string {
    $im = $type === 'gif' ? imagecreate($w, $h) : imagecreatetruecolor($w, $h);
    if ($paint) $paint($im);
    else imagefill($im, 0, 0, (int)imagecolorallocate($im, 200, 0, 0));
    ob_start();
    ("image$type")($im);
    return (string)ob_get_clean();
};
// 只有文件头是真的 PNG：尺寸任意，没有像素数据
$png = static function (int $w, int $h): string {
    $out = "\x89PNG\r\n\x1a\n";
    foreach (array('IHDR' => pack('NNC5', $w, $h, 8, 2, 0, 0, 0), 'IDAT' => (string)gzcompress(''), 'IEND' => '') as $type => $data) $out .= pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    return $out;
};
$out = array();

// 两个入口存同一份内容：[存成什么扩展名, 地址就是路径, 内容没变]，被拒绝时是 false
$save = static function (string $data, string $name, array $more = array(), string $dir = 'poster', string $url = '/') use ($site): array {
    file_put_contents("$site/incoming", $data);
    $ext = pathinfo($name, PATHINFO_EXTENSION);
    $list = array(Store::saveUploadedFile($more + array('name' => $name, 'tmp_name' => "$site/incoming", 'error' => 0, 'size' => strlen($data)), $dir, 5242880, false, 'jpg'));
    if (!$more) $list[] = Store::saveBinary($data, $ext ?: 'jpg', $dir);
    return array_map(static fn($res) => $res === false ? false : array(pathinfo($res['path'], PATHINFO_EXTENSION), $res['url'] === $url . $res['path'], file_get_contents("$site/{$res['path']}") === $data), $list);
};
$pdo = $start(array('backend' => 'local'));
$svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"><script>alert(1)</script></svg>';
foreach (array('a PNG named .jpg' => array($draw('png'), 'a.jpg'), 'a JPEG named .png' => array($draw('jpeg'), 'a.png'), 'a JPEG named .JPEG' => array($draw('jpeg'), 'a.JPEG'), 'a GIF named .webp' => array($draw('gif'), 'a.webp'),
    'a WebP named .gif' => array(base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEADsD+JaQAA3AAAAAA'), 'a.gif'), 'a PNG without an extension' => array($draw('png'), 'a'), 'a PNG of 10000 x 2500' => array($png(10000, 2500), 'a.png')) as $case => $args) $out['saved'][$case] = $save(...$args);
$out['records'] = array(count($files()), $pdo->query('SELECT path FROM nn_attachments ORDER BY path')->fetchAll(PDO::FETCH_COLUMN) === $files());
foreach (array('an SVG' => array($svg, 'a.svg'), 'an SVG named .png' => array($svg, 'a.png'), 'a script named .jpg' => array('<?php echo 1;', 'a.jpg'), 'a script that starts like a GIF' => array('GIF89a<?php echo 1;', 'a.gif'), 'a BMP named .png' => array($draw('bmp'), 'a.png'), 'a PNG named .php' => array($draw('png'), 'a.php'),
    'a PNG of 10001 x 1' => array($png(10001, 1), 'a.png'), 'a PNG of 1 x 10001' => array($png(1, 10001), 'a.png'), 'a PNG of 10000 x 2501' => array($png(10000, 2501), 'a.png'), 'a PNG of 0 x 8' => array($png(0, 8), 'a.png'),
    'a directory outside upload' => array($draw('png'), 'a.png', array(), '../x'), 'an upload error' => array($draw('png'), 'a.png', array('error' => 1)), 'more than 5 MB' => array($draw('png'), 'a.png', array('size' => 5242881))) as $case => $args) $out['rejected'][$case] = array_unique($save(...$args), SORT_REGULAR);
array_push($out['records'], count($files()), $logged());

// FTP：失败时本地文件和刚登记的记录都撤掉；记录撤不掉也照样报原来的错误
$down = static function (): void { throw new RuntimeException('FTP down'); };
foreach (array('it works' => array($ftp, static function (): void {}), 'it is down' => array($ftp, $down), 'its password cannot be decrypted' => array(array('password' => 'x') + $ftp, $down),
    'it is down and the record cannot be removed' => array($ftp, static function () use ($down): void { App::get('db')->connect()->exec('ALTER TABLE nn_attachments RENAME TO gone'); $down(); })) as $case => list($storage, $onUpload)) {
    foreach (array('saveUploadedFile', 'saveBinary') as $k => $entry) {
        $pdo = $start($storage);
        array_map(static fn(string $f): bool => unlink("$site/$f"), $files());
        file_put_contents("$site/incoming", $draw('png'));
        $res = $k ? Store::saveBinary($draw('png'), 'png') : Store::saveUploadedFile(array('name' => 'a.png', 'tmp_name' => "$site/incoming", 'size' => 1), '', 5242880, false);
        $rows = $case === 'it is down and the record cannot be removed' ? null : $pdo->query('SELECT backend FROM nn_attachments ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $out['ftp'][$case][$entry] = array($res === false ? false : $res['url'] === 'https://cdn.example/' . $res['path'], count($files()), $rows, preg_replace('/(failed: SQLSTATE).*/', '$1', $logged()));
    }
}

// 图片任务传到 FTP 后不留本地副本：地址已经换好，本地文件清理不掉（这里是中途坏了）时这一项仍算完成
foreach (array('done' => static function (): void {}, 'the local copy cannot be cleaned up' => static fn(string $path) => file_put_contents("$site/$path", 'broken'), 'FTP is down' => $down) as $case => $onUpload) {
    $pdo = $start($ftp);
    array_map(static fn(string $f): bool => unlink("$site/$f"), $files());
    $path = 'upload/images/aa/' . md5($case) . '.png';
    is_dir(dirname("$site/$path")) || mkdir(dirname("$site/$path"), 0755, true);
    file_put_contents("$site/$path", $draw('png'));
    App\Service\System\AttachmentService::record("/$path", '', $path, 'local', array('bytes' => filesize("$site/$path"), 'sha256' => hash_file('sha256', "$site/$path")));
    $options = array('target' => 'ftp', 'keep_local' => 0, 'assets' => array(), 'mode' => 'page', 'storage' => xn_encrypt(json_encode(array('password' => 'p') + $ftp)));
    foreach (array('vod' => array(1, '片', "/$path", '', ''), 'attachment_jobs' => array(7, json_encode($options), 'running', 2, 0, 0, 0, 0, 1, 1, 0, 0, 0, 0),
        'attachment_items' => array(9, 7, 'vod', 1, 'pic', '片', "/$path", hash('sha256', "/$path"), 0, 'pending', '', 0, 0, 0, null, -9)) as $table => $row) $pdo->prepare("INSERT INTO nn_$table VALUES (" . implode(',', array_fill(0, count($row), '?')) . ')')->execute($row);
    $job = App\Service\System\AttachmentJobService::step(7);
    clearstatcache();
    $out['job'][$case] = array($job['state'], array_filter($job['counts']), $pdo->query('SELECT state, error FROM nn_attachment_items')->fetch(PDO::FETCH_NUM), str_replace($path, '*', $pdo->query('SELECT pic FROM nn_vod')->fetchColumn()), is_file("$site/$path"), $logged());
}

// 缩略图：$fetched、$asked 记下取了几次图、几次问到剩余内存
eval('namespace App\Service\System;
function outbound_url_safe($url) { return !str_contains($url, "private"); }
function https_request($url, ...$more) { $GLOBALS["fetched"]++; return $GLOBALS["web"][$url] ?? false; }
function memory_headroom(): int { $GLOBALS["asked"]++; return $GLOBALS["room"] ?? \memory_headroom(); }');
$fetched = $asked = 0;
$thumb = static function (string $data, int $w = 300, ?int $room = null, string $host = 'img') use (&$web, &$fetched, &$asked, $site): array {
    static $n = 0;
    $url = "https://$host.example/" . ++$n . '.jpg';
    $web = array($url => $data);
    list($GLOBALS['room'], $fetched, $asked) = array($room, 0, 0);
    $rel = Thumb::generate($url, $w);
    return array($rel === null ? null : imagecreatefromjpeg("$site/$rel"), $fetched, $asked, $url);
};
$size = static fn(array $res) => $res[0] ? array(imagesx($res[0]), imagesy($res[0])) : null;
$photo = $draw('jpeg', 1200, 600);
$out['sizes'] = array_map($size, array('1200 x 600' => $thumb($photo), '1200 x 600, asked for 5000' => $thumb($photo, 5000), '1200 x 600, asked for 10' => $thumb($photo, 10), '100 x 80' => $thumb($draw('png', 100, 80)), '900 x 1' => $thumb($draw('png', 900, 1))));
// 左半边红色、右半边透明（透明像素本身是黑色）：右半边要变成白色
$half = static function ($im): void {
    if (imageistruecolor($im)) { imagealphablending($im, false); imagesavealpha($im, true); $clear = imagecolorallocatealpha($im, 0, 0, 0, 127); }
    else { $clear = imagecolorallocate($im, 0, 0, 0); imagecolortransparent($im, $clear); }
    imagefilledrectangle($im, 0, 0, 399, 199, $clear);
    imagefilledrectangle($im, 0, 0, 199, 199, imagecolorallocate($im, 200, 0, 0));
};
foreach (array('png', 'gif') as $type) {
    list($im) = $thumb($draw($type, 400, 200, $half));
    foreach (array(75, 225) as $x) $out['colors'][$type][] = array_map(static fn(string $k): int => (int)round(imagecolorsforindex($im, imagecolorat($im, $x, 75))[$k] / 10), array('red', 'green', 'blue'));
}
// 解码要用的内存：每像素 5 字节、每行至少 4KB，PNG 每像素再加 4 字节；差一个字节都不解码
foreach (array('png' => 1000 * 800 * 9, 'jpeg' => 1000 * 800 * 5, 'gif' => 1000 * 800 * 5) as $type => $need) {
    $data = $draw($type, 1000, 800);
    foreach (array(-1, 0) as $extra) $out['memory'][$type][] = $size($thumb($data, 300, $need + 240 * 4096 + $extra));
}
if (function_exists('memory_reset_peak_usage')) {
    foreach (array('png' => 9, 'jpeg' => 5, 'gif' => 5) as $type => $each) {
        $data = $draw($type, 2000, 1500);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $thumb($data);
        $peak = memory_get_peak_usage() - $before;
        $out['peak'][$type] = $peak <= 2000 * 1500 * $each + 225 * 4096 + 65536 ? 0 : $peak;
    }
}
foreach (array('16 million pixels' => $png(4000, 4000), 'more than 16 million pixels' => $png(4000, 4001), 'a BMP' => $draw('bmp'), 'an SVG' => $svg, 'text' => 'x', 'no answer' => '') as $case => $data) $out['refused'][$case] = array_slice($thumb($data), 0, 3);
$out['refused']['a private address'] = array_slice($thumb($photo, 300, null, 'private'), 0, 3);
$url = 'https://img.example/once.jpg';
$web = array($url => $photo);
$rel = 'upload/thumb/' . substr(sha1("$url|300"), 0, 2) . '/' . sha1("$url|300") . '.jpg';
$state = static fn(): array => array(Thumb::hasThumb($url), Thumb::url($url) === "/$rel");
$fetched = 0;
$out['once'] = array($state(), Thumb::generate($url) === $rel, Thumb::generate($url) === $rel, $fetched, $state());
file_put_contents("$site/$rel", '');
$out['empty'] = array(Thumb::hasThumb($url), Thumb::generate($url) === $rel, $fetched, Thumb::hasThumb($url), glob("$site/upload/thumb/*/*.tmp.*"));
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $site . '/img');
            foreach (array('a PNG named .jpg' => 'png', 'a JPEG named .png' => 'jpg', 'a JPEG named .JPEG' => 'jpg', 'a GIF named .webp' => 'gif', 'a WebP named .gif' => 'webp', 'a PNG without an extension' => 'png', 'a PNG of 10000 x 2500' => 'png') as $case => $ext) {
                $is($got['saved'][$case], array(array($ext, true, true), array($ext, true, true)), "{$case}, uploaded and from memory: [extension, URL matches the path, same bytes]");
            }
            $is($got['records'], array(14, true, 14, array()), 'saved pictures: files, one record each, files after the refused ones, errors logged (nothing is written before the checks)');
            foreach ($got['rejected'] as $case => $res) $is($res, array(false), "{$case} is saved");
            foreach ($got['ftp'] as $case => $entries) {
                foreach ($entries as $entry => $res) {
                    $note = ($entry === 'saveBinary' ? 'storage binary' : 'storage upload') . ' finalize failed: ';
                    $is($res, array(
                        'it works' => array(true, 1, array('local', 'ftp'), array()),
                        'it is down' => array(false, 0, array(), array($note . 'FTP down')),
                        'its password cannot be decrypted' => array(false, 0, array(), array($note . 'FTP 密码无法解密，请重新保存')),
                        'it is down and the record cannot be removed' => array(false, 0, null, array('attachment record cleanup failed: SQLSTATE', $note . 'FTP down')),
                    )[$case], "{$entry} with FTP storage, {$case}: URL on the FTP domain, local files, records, log");
                }
            }
            $damaged = '图片格式无效、超过 8MB 或单边/像素尺寸超限';
            $is($got['job'], array(
                'done' => array('finished', array('done' => 1), array('done', ''), 'https://cdn.example/*', false, array()),
                'the local copy cannot be cleaned up' => array('finished', array('done' => 1), array('done', ''), 'https://cdn.example/*', true, array('attachment item #9 local cleanup deferred: ' . $damaged)),
                'FTP is down' => array('finished', array('failed' => 1), array('failed', 'FTP down'), '/*', true, array('attachment item #9 failed: FTP down')),
            ), 'moving a picture to FTP without keeping it: job, counts, item, address in the film, local file kept, log');
            $is($got['sizes'], array('1200 x 600' => array(300, 150), '1200 x 600, asked for 5000' => array(600, 300), '1200 x 600, asked for 10' => array(60, 30), '100 x 80' => array(100, 80), '900 x 1' => array(300, 1)), 'thumbnail sizes');
            $is($got['colors'], array_fill_keys(array('png', 'gif'), array(array(20, 0, 0), array(26, 26, 26))), 'thumbnails of a half transparent picture: red half, transparent half (tenths of each channel)');
            $is($got['memory'], array_fill_keys(array('png', 'jpeg', 'gif'), array(null, array(300, 240))), 'thumbnails with one byte too little memory, and with just enough');
            $is($got['peak'] ?? array(), isset($got['peak']) ? array_fill_keys(array('png', 'jpeg', 'gif'), 0) : array(), 'memory used beyond the estimate');
            $is($got['refused'], array('16 million pixels' => array(null, 1, 1), 'more than 16 million pixels' => array(null, 1, 0), 'a BMP' => array(null, 1, 0), 'an SVG' => array(null, 1, 0), 'text' => array(null, 1, 0), 'no answer' => array(null, 1, 0), 'a private address' => array(null, 0, 0)), 'pictures without a thumbnail: result, downloads, memory checks');
            $is(array($got['once'], $got['empty']), array(array(array(false, false), true, true, 1, array(true, true)), array(false, true, 2, true, array())), 'one thumbnail asked for twice, then emptied: [exists, URL points to it] before, results, downloads and state after; exists, result, downloads, exists again, half-written files');
        }
    } finally {
        rmdir_recusive($site);
    }
});

// =========================================================================
// P101: 同一段业务代码在 SQLite、PostgreSQL、MySQL 上结果相同：表、列、索引的检查与按连接区分的备忘，db_new() 的 sqlite 与 proxy，整行覆盖，数据库缓存的写入、回收与清空，
//       各 Service 的引号与分页，聚合条件与重复影片，文章标签；建表语句统一 utf8mb4；主题 1、6 详情页切换线路后还原播放按钮
// =========================================================================
runProperty('P101', 'Same results on SQLite, PostgreSQL and MySQL: metadata probes, the database behind a proxy, cache table writes and cleanup, quoted names and paging in services, aggregate conditions, duplicate films and article tags; utf8mb4 tables; the resume button after switching lines', 1, static function (PropRng $r, int $t) use ($runChildPhp, $dbBoot) {
    $root = rtrim(APP_PATH, '/\\');
    $json = static fn($v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $is = static function ($got, $want, string $what) use ($json): void {
        propAssert($got === $want, $what . ': got ' . $json($got) . ', expected ' . $json($want));
    };
    $site = sys_get_temp_dir() . '/p101_' . getmypid() . '_' . bin2hex(random_bytes(4));
    mkdir($site, 0755);
    try {
        if (class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            // 三种数据库的替身，数据都在 SQLite 文件里。sqlite 原样执行；pgsql 和 mysql 先按真库的规矩挑错，真库不认的写法记进 $refused 并报错，
            // 认的换成 SQLite 能执行的写法再执行。驱动会吞掉报错、只写日志，所以每一段最后都要核对 $refused 和错误日志是空的
            $boot = $dbBoot . <<<'PHP'
if (class_exists('Pdo\Sqlite')) { class SqliteBase extends Pdo\Sqlite {} } else { class SqliteBase extends PDO {} } // PDO::sqliteCreateFunction() 从 8.5 起弃用
class Sim extends SqliteBase
{
    public static array $sent = array();    // 收到的语句
    public static array $refused = array(); // 其中真库会报错的
    private string $dialect;
    public function __construct(string $file, string $dialect)
    {
        parent::__construct('sqlite:' . $file, null, null, PdoDriver::connOptions('sqlite'));
        $this->dialect = $dialect;
        $this->raw('PRAGMA synchronous = OFF');
        $add = method_exists($this, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
        $this->$add('regexp', static fn($pattern, $text): int => (int)preg_match("/$pattern/u", (string)$text), 2);
        $this->$add('concat', static fn(...$parts): string => implode('', $parts));
        // 系统表按库里真实的表、列和索引生成
        if ('pgsql' === $dialect) $this->raw(<<<'SQL'
ATTACH DATABASE ':memory:' AS information_schema;
CREATE TABLE information_schema.tables AS SELECT 'public' AS table_schema, name AS table_name FROM main.sqlite_master WHERE type IN ('table', 'view');
CREATE TABLE information_schema.columns AS SELECT 'public' AS table_schema, m.name AS table_name, c.name AS column_name, c.pk AS pk,
    CASE WHEN c.type LIKE 'varchar(%' THEN 'character varying' WHEN c.type LIKE 'char(%' THEN 'character' ELSE lower(c.type) END AS data_type,
    CASE WHEN c.type LIKE '%char(%' THEN CAST(substr(c.type, instr(c.type, '(') + 1) AS INTEGER) END AS character_maximum_length
    FROM main.sqlite_master m JOIN pragma_table_info(m.name) c WHERE m.type IN ('table', 'view');
CREATE TABLE information_schema.pg_indexes AS SELECT 'public' AS schemaname, tbl_name AS tablename, name AS indexname FROM main.sqlite_master WHERE type = 'index';
SQL);
    }
    /** 准备数据用，不算业务代码发出的语句 */
    public function raw(string $sql): void { parent::exec($sql); }
    private function adapt(string $sql): string
    {
        self::$sent[] = $sql;
        if ('sqlite' === $this->dialect) return $sql;
        list($bad, $swap) = 'pgsql' === $this->dialect
            ? array('/`|\bLIMIT\s+\d+\s*,|\bIGNORE\b|\bREPLACE\s+INTO\b|\bDUPLICATE\s+KEY\b|^\s*(?:SHOW|DESCRIBE|PRAGMA)\b|\bREGEXP\b|\b(?:rowid|sqlite_master)\b|\bSET\s+\w+\.|^\s*DELETE\b[^(]*\bLIMIT\b/i', array(
                '/^SELECT a\.attname.* FROM pg_index i .*$/s' => "SELECT column_name AS attname, (data_type = 'integer' AND (SELECT COUNT(*) FROM columns p WHERE p.table_name = c.table_name AND p.pk > 0) = 1) AS auto FROM columns c WHERE pk > 0 AND table_name = ?",
                '/\bctid\b/' => 'rowid', '/\bcurrent_schema\(\)/' => "'public'", '/ ~ /' => ' REGEXP ',
            ))
            : array('/"|\bON\s+CONFLICT\b|\bOR\s+IGNORE\b|^\s*PRAGMA\b|\b(?:ctid|rowid|sqlite_master|NUMERIC)\b|\|\|| ~ /i', array(
                '/^(DELETE FROM (\S+) WHERE )(.* LIMIT \d+)$/' => '$1rowid IN (SELECT rowid FROM $2 WHERE $3)', '/\bINSERT IGNORE\b/' => 'INSERT OR IGNORE', '/\bON DUPLICATE KEY UPDATE\b/' => 'ON CONFLICT DO UPDATE SET',
                '/^SHOW TABLES LIKE /' => 'SELECT name FROM sqlite_master WHERE name LIKE ', '/^SHOW COLUMNS FROM `(\w+)`$/' => "SELECT name FROM pragma_table_info('$1')",
                '/^DESCRIBE `(\w+)` `(\w+)`$/' => "SELECT name AS Field, type AS Type FROM pragma_table_info('$1') WHERE name = '$2'",
                '/^SHOW INDEX FROM `(\w+)` WHERE Key_name = /' => "SELECT name AS Key_name FROM pragma_index_list('$1') WHERE name = ",
            ));
        if (preg_match($bad, (string)preg_replace("/'(?:[^']|'')*'/", "''", $sql), $m)) {
            self::$refused[] = $sql;
            throw new PDOException('syntax error at or near ' . $m[0]);
        }
        // SQLite 不认 TRUNCATE 和带括号的 UNION 分段；聚合结果与绑定值比较时，另外两种库按数字比
        $swap += array('/^TRUNCATE TABLE /' => 'DELETE FROM ', '/(^|\) UNION ALL )\(SELECT/' => '$1SELECT * FROM (SELECT', '/( HAVING \w+\([^()]*\) \S+ )\?/' => '$1CAST(? AS NUMERIC)');
        return (string)preg_replace(array_keys($swap), array_values($swap), $sql);
    }
    public function exec(string $statement): int|false { return parent::exec($this->adapt($statement)); }
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false { return parent::query($this->adapt($query)); }
    public function prepare(string $query, array $options = array()): PDOStatement|false { return parent::prepare($this->adapt($query), $options); }
}
class SimDb extends PdoDriver
{
    public function __construct(string $file, string $dialect) { parent::__construct(array('type' => $dialect, 'master' => array('name' => $file, 'tablepre' => 'nn_'))); }
    public function connect(): ?PDO { return $this->wlink ??= new Sim($this->conf['master']['name'], $this->type); }
}
// 建库；返回的连接只用来准备和核对数据
$make = static function (string $name, string $ddl) use ($site): PDO {
    $raw = new PDO("sqlite:$site/$name.db", null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM));
    $raw->exec("PRAGMA synchronous = OFF; $ddl");
    return $raw;
};
$table = static fn(string $name, string $key, string $texts, string $ints, string $more = ''): string => "CREATE TABLE nn_$name ($key INTEGER PRIMARY KEY"
    . preg_replace('/(\w+) ?/', ", $1 TEXT NOT NULL DEFAULT ''", $texts) . preg_replace('/(\w+) ?/', ', $1 INTEGER NOT NULL DEFAULT 0', $ints) . "$more); ";
$read = static fn(PDO $raw, string $sql): array => array_map(static fn(array $row): array => array_map('strval', $row), $raw->query($sql)->fetchAll());
// 取走到目前为止的语句；查 PostgreSQL 主键的那句已由 P97 检查
$sent = static function (string $only = '//'): array {
    list($list, Sim::$sent) = array(Sim::$sent, array());
    return array_values(array_filter($list, static fn(string $sql): bool => !str_contains($sql, 'FROM pg_index i') && preg_match($only, $sql) === 1));
};
$call = static fn(string $class, string $method, ...$args) => Closure::bind(static fn() => $class::$method(...$args), null, $class)(); // 私有静态方法
$errors = static fn(): array => array(Sim::$refused, implode('', array_map('file_get_contents', glob($site . '/log/*/*error*.php') ?: array())));
$out = array('sql' => array());

PHP;
            $dialects = array('sqlite', 'pgsql', 'mysql');
            $each = static function (string $name, string $code) use ($runChildPhp, $boot, $site, $dialects): array {
                $got = array();
                foreach ($dialects as $type) {
                    mkdir("$site/$name-$type", 0755);
                    $got[$type] = $runChildPhp($boot . "\$type = '$type';\n" . $code, "$site/$name-$type");
                }
                return $got;
            };
            $q = static fn(string $type, string $sql): string => 'mysql' === $type ? str_replace('"', '`', $sql) : $sql; // 期望的语句按双引号写，MySQL 换成反引号

            // 1. 表、列、索引的检查：各查各的系统表，别的 schema 里的同名对象不算；名字不合法时不查库
            $got = $runChildPhp($boot . <<<'PHP'
use App\Service\Account\SessionService;
$setConf(array());
$make('session', 'CREATE TABLE nn_session (sid varchar(128) PRIMARY KEY, code char(32), uid INTEGER, note TEXT, raw); CREATE INDEX uid_note ON nn_session (uid, note);
CREATE TABLE nn_other (id INTEGER PRIMARY KEY, v TEXT); CREATE INDEX other_v ON nn_other (v); CREATE VIEW nn_view AS SELECT sid FROM nn_session');
$make('empty', 'CREATE TABLE nn_x (id INTEGER)');
foreach (array('sqlite', 'pgsql', 'mysql') as $type) {
    App::set('db', $db = new SimDb("$site/session.db", $type));
    if ('pgsql' === $type) $db->connect()->raw("INSERT INTO tables VALUES ('other', 'nn_elsewhere'); INSERT INTO columns (table_schema, table_name, column_name, data_type) VALUES ('other', 'nn_session', 'elsewhere', 'text'); INSERT INTO pg_indexes VALUES ('other', 'nn_session', 'elsewhere')");
    $found = array(db_find_table('nn_session'), db_find_field('nn_session', 'sid'), db_find_index('nn_session', 'uid_note'));
    $out['sql'][$type] = $sent();
    $types = array_map(static fn(string $f) => db_column_type('nn_session', $f), array('sid', 'code', 'uid', 'note', 'raw', 'none'));
    $out['probes'][$type] = array(
        'found' => $found,
        'tables' => array_map('db_find_table', array('nn_view', 'nn_none', 'nn_elsewhere', "nn'x", '', null)),
        'fields' => array_map(static fn($f): bool => db_find_field('nn_session', $f), array('raw', 'none', 'elsewhere')),
        'indexes' => array_map(static fn(string $i): bool => db_find_index('nn_session', $i), array('other_v', 'none', 'elsewhere')),
        'types' => $types,
        'lengths' => array_map(static fn($v): int => SessionService::parseColumnLen($v), $types),
    );
    $sent();
    $out['bad names'][$type] = array(db_find_field('nn_session', 'a`b"c'), db_find_field('nn_session', "sid\n"), db_find_field('nn_session', array('sid')), db_find_field('nn"x', 'sid'), db_column_type("nn_session\n", 'sid'), db_find_index(null, 'uid_note'), db_find_index('nn_session', 'a"b'), $sent());
}
$out['errors'] = $errors();

// 备忘按连接和数据库类型区分；确认存在的结果跨请求共享，键里带数据库类型和库名。每项为 [是否存在, 查了几次库]
$probe = static function (PdoDriver $db) use ($sent): array { App::set('db', $db); $sent(); return array(db_find_table('nn_other'), count($sent())); };
list($a, $b, $c) = array(new SimDb("$site/session.db", 'sqlite'), new SimDb("$site/empty.db", 'sqlite'), new SimDb("$site/session.db", 'pgsql'));
$c->connect()->raw('DELETE FROM information_schema.tables');
$out['memo'] = array($probe($a), $probe($b), $probe($c), $probe($a), $probe($b), $probe($c), $probe(new SimDb("$site/session.db", 'sqlite')));
// 连接释放后，它的对象编号分给了连着另一个库的新连接
$first = new SimDb("$site/session.db", 'sqlite');
$id = spl_object_id($first);
$out['reused id'] = array($probe($first));
App::set('db', $b);
unset($first);
$hold = array();
do { $hold[] = $next = new SimDb("$site/empty.db", 'sqlite'); } while (spl_object_id($next) !== $id && count($hold) < 1000);
array_push($out['reused id'], spl_object_id($next) === $id, $probe($next));

// 没有连接；连接不是 PdoDriver，没有 conf 或 conf 的内容不对
$all = static fn(): array => array(db_find_table('nn_session'), db_find_field('nn_session', 'sid'), db_column_type('nn_session', 'sid'), db_find_index('nn_session', 'uid_note'));
unset($_SERVER['db']);
$out['no connection'] = array($all());
$_SERVER['db'] = null;
$out['no connection'][] = $all();
class Bare { public function quote($v) { return "'$v'"; } public function sql_find_one($sql) { return preg_match("/ LIKE '(\w+)'$/", $sql, $m) ? array($m[1]) : false; } }
class BareConf extends Bare { public $conf; public function __construct($conf) { $this->conf = $conf; } }
foreach (array(new Bare(), new BareConf(null), new BareConf('x'), new BareConf(array('master' => 'x'))) as $i => $stub) {
    $_SERVER['db'] = $stub;
    $out['no conf'][] = db_find_table('nn_bare' . $i);
}

// db_new()：proxy 只表示经连接池连接，真正的数据库类型要保留下来，驱动和连接池都按它拼引号和 DSN
$node = array('host' => 'h', 'name' => "$site/session.db", 'tablepre' => 'nn_');
$proxy = static fn(array $c): array => array('type' => 'proxy', 'proxy' => $c + array('master' => $node));
$pool = fn() => $this->pool;
$dsn = fn() => $this->buildDsn(array('host' => 'h', 'name' => 'n'));
foreach (array(
    'proxy.type' => $proxy(array('type' => 'pgsql', 'driver' => 'sqlite')),
    'proxy.driver' => $proxy(array('driver' => ' Postgres ')),
    'proxy.driver after a useless proxy.type' => $proxy(array('type' => 'proxy', 'driver' => 'sqlite')),
    'proxy.master.type' => $proxy(array('type' => '', 'master' => array('type' => 'sqlite') + $node)),
    'driver next to db.type' => array('type' => 'proxy', 'driver' => 'pgsql', 'master' => $node),
    'pdo_mysql' => $proxy(array('type' => 'pdo_mysql')),
    'not text' => $proxy(array('type' => array('pgsql'))),
    'nothing' => $proxy(array()),
) as $case => $c) {
    $db = db_new($c);
    $out['proxy'][$case] = array(get_class($db), $db->type, $db->qi('a'), Closure::bind($dsn, Closure::bind($pool, $db, ProxyDriver::class)(), ConnectionPool::class)());
}
foreach (array('sqlite' => array('type' => 'sqlite', 'master' => $node), 'sqlite in its own section' => array('type' => 'sqlite', 'sqlite' => array('master' => $node)), 'proxy in front of sqlite' => $proxy(array('driver' => 'sqlite'))) as $case => $c) {
    App::set('db', $db = db_new($c));
    $out['sqlite'][$case] = array(get_class($db), $db->type, db_find_table('nn_other'), db_column_type('nn_session', 'sid'), db_table('other')->insert(array('v' => $case)), (int)$db->sql_find_one('SELECT COUNT(*) AS n FROM nn_other')['n']);
}
$out['postgres'] = db_new(array('type' => 'postgres', 'master' => $node))->type;
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $site);
            $is($got['sql'], array(
                'sqlite' => array("SELECT name FROM sqlite_master WHERE type IN ('table','view') AND name = 'nn_session'", 'PRAGMA table_info("nn_session")', 'PRAGMA index_list("nn_session")'),
                'pgsql' => array("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = 'nn_session'",
                    "SELECT column_name, data_type, character_maximum_length FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'nn_session' AND column_name = 'sid'",
                    "SELECT indexname AS name FROM pg_indexes WHERE schemaname = current_schema() AND tablename = 'nn_session' AND indexname = 'uid_note'"),
                'mysql' => array("SHOW TABLES LIKE 'nn_session'", 'DESCRIBE `nn_session` `sid`', "SHOW INDEX FROM `nn_session` WHERE Key_name = 'uid_note'"),
            ), 'statements probing a table, a column and an index');
            foreach ($dialects as $type) {
                $is($got['probes'][$type], array(
                    'found' => array(true, true, true),
                    'tables' => array(true, false, false, false, false, false),
                    'fields' => array(true, false, false),
                    'indexes' => array(false, false, false),
                    'types' => $type === 'pgsql' ? array('character varying(128)', 'character(32)', 'integer', 'text', false, false) : array('varchar(128)', 'char(32)', 'INTEGER', 'TEXT', false, false),
                    'lengths' => array(128, 32, 0, 0, 0, 0),
                ), "{$type} probes");
                $is($got['bad names'][$type], array(false, false, false, false, false, false, false, array()), "{$type} probes with illegal names: results, statements");
            }
            $is($got['errors'], array(array(), ''), 'probes: refused statements, errors logged');
            $is($got['memo'], array(array(true, 1), array(false, 1), array(false, 1), array(true, 0), array(false, 0), array(false, 0), array(true, 0)), 'one table looked up through three connections twice, then through a new connection: [exists, statements]');
            $is($got['reused id'], array(array(true, 0), true, array(false, 1)), 'a new connection with the object id of a closed one: old result, same id, new result');
            $is(array($got['no connection'], $got['no conf']), array(array_fill(0, 2, array(false, false, false, false)), array(true, true, true, true)), 'probes without a connection, and through objects without usable settings');
            $behind = array('pgsql' => array('ProxyDriver', 'pgsql', '"a"', 'pgsql:host=h;port=5432;dbname=n'), 'sqlite' => array('ProxyDriver', 'sqlite', '"a"', 'sqlite:n'), 'mysql' => array('ProxyDriver', 'mysql', '`a`', 'mysql:host=h;port=3306;dbname=n;charset=utf8mb4'));
            $is($got['proxy'], array('proxy.type' => $behind['pgsql'], 'proxy.driver' => $behind['pgsql'], 'proxy.driver after a useless proxy.type' => $behind['sqlite'], 'proxy.master.type' => $behind['sqlite'],
                'driver next to db.type' => $behind['pgsql'], 'pdo_mysql' => $behind['mysql'], 'not text' => $behind['mysql'], 'nothing' => $behind['mysql']), 'db_new() with a proxy: class, type, quoted name, DSN of the pool');
            $is($got['sqlite'], array('sqlite' => array('PdoDriver', 'sqlite', true, 'varchar(128)', 1, 1), 'sqlite in its own section' => array('PdoDriver', 'sqlite', true, 'varchar(128)', 2, 2), 'proxy in front of sqlite' => array('ProxyDriver', 'sqlite', true, 'varchar(128)', 3, 3)),
                'db_new() with SQLite: class, type, table found, column type, inserted id, rows');
            $is($got['postgres'], 'pgsql', 'db_new() with postgres');

            // 2. 整行覆盖与数据库缓存：过期记录每次最多回收 200 行，删满就说明还有积压，下次接着删；没删满则 5 分钟内不再删
            $text = 'it\'s "x" \\ ?';
            $kept = array('forever', 'later', 'p_n');
            foreach ($each('write', '$text = ' . var_export($text, true) . ";\n" . <<<'PHP'
require_once "$root/core/cache/cache_mysql.php";
$setConf(array());
$raw = $make('site', "CREATE TABLE nn_cache (k varchar(32) PRIMARY KEY, v text, expiry INTEGER NOT NULL DEFAULT 0); CREATE TABLE nn_x (\"order\" TEXT, \"count\" INTEGER, name TEXT);
INSERT INTO nn_x VALUES ('a', 1, 'O''Brien \"x\"'), ('a', 3, 'O''Brien \"x\"'), ('b', 9, 'y')");
App::set('db', $db = new SimDb("$site/site.db", $type));
$refused = static function (callable $work): bool { try { $work(); return false; } catch (InvalidArgumentException $e) { return true; } };

$out['replace'] = array(false !== db_replace('cache', array('k' => 'a', 'v' => 'old', 'expiry' => 0)), false !== db_replace('cache', array('v' => $text, 'k' => 'a', 'expiry' => 5)), $read($raw, 'SELECT k, v, expiry FROM nn_cache'));
$out['sql']['replace'] = $sent();
$out['nothing to replace'] = array(db_replace('cache', array('bad col' => 1)), db_replace('cache', array()), $refused(static fn() => db_replace('ca"che', array('k' => 'x'))), $sent());
$raw->exec('DELETE FROM nn_cache');

// set() 每次有 1/50 的机会回收，用固定的随机种子决定抽中或抽不中
$seed = static function (bool $hit): int { for ($s = 1; ; $s++) { mt_srand($s); if ((1 === mt_rand(1, 50)) === $hit) return $s; } };
$seeds = array($seed(false), $seed(true));
$cache = new cache_mysql(array('db' => $db, 'cachepre' => 'p_'));
$set = static function (int $gc, string $key, $value, int $ttl = 0) use ($cache, $seeds): bool { mt_srand($seeds[$gc]); return $cache->set($key, $value, $ttl); };
$long = str_repeat('k', 40);
$out['cache'] = array($set(0, 'a', array('n' => 1), 60), $set(0, 'a', array('n' => $text)), $set(0, $long, 'x'), $cache->get('a'), $cache->get($long), $cache->has('a'), $cache->get('none'),
    $read($raw, 'SELECT k, expiry FROM nn_cache ORDER BY k'), $cache->delete('a'), $cache->delete('a'), $cache->get('a'));
$raw->exec("DELETE FROM nn_cache; WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 250) INSERT INTO nn_cache SELECT 'old' || i, '1', 5 FROM n; INSERT INTO nn_cache VALUES ('forever', '1', 0), ('later', '1', " . (time() + 1000) . ')');
$sent();
foreach (array(0, 1, 1, 1) as $i => $gc) {
    if ($i === 3) $raw->exec("INSERT INTO nn_cache VALUES ('old', '1', 5)");
    $set($gc, 'n', 1);
    $out['expired'][] = array((int)$read($raw, "SELECT COUNT(*) FROM nn_cache WHERE k LIKE 'old%'")[0][0], array_column($read($raw, "SELECT k FROM nn_cache WHERE k NOT LIKE 'old%' ORDER BY k"), 0));
}
$out['sql']['expired'] = preg_replace('/\b\d{10}\b/', 'NOW', $sent('/^DELETE/'));
$out['clear'] = array($cache->clear(), $read($raw, 'SELECT k FROM nn_cache'));
$out['sql']['clear'] = $sent();

// 列名是保留字，值里有引号
$cond = array('order' => 'a', 'count' => array('>' => 0), 'name' => array('O\'Brien "x"', 'z'));
$sort = array('count' => -1, 'order' => 1);
$out['sql']['conditions'] = array(db_cond_to_sqladd($cond), db_orderby_to_sqladd($sort + array('x"y' => 1)));
$out['conditions'] = array(array_map('intval', array_column($db->find('x', $cond, $sort, 2, 1, '', array('count')), 'count')), $refused(static fn() => db_cond_to_sqladd(array('a"b' => 1))), db_orderby_to_sqladd(array('x"y' => 1)));
$out['sql']['page'] = preg_replace('/ +/', ' ', $sent());
$out['truncate'] = array(db_truncate('x'), $read($raw, 'SELECT name FROM nn_x'));
$out['sql']['truncate'] = $sent();
$out['errors'] = $errors();
$out['truncate a missing table'] = $db->truncate('nn_none');
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP) as $type => $res) {
                $sql = $res['sql'];
                unset($res['sql']);
                $is($res, array(
                    'replace' => array(true, true, array(array('a', $text, '5'))),
                    'nothing to replace' => array(false, false, true, array()),
                    'cache' => array(true, true, true, array('n' => $text), 'x', true, null, array(array(md5('p_' . str_repeat('k', 40)), '0'), array('p_a', '0')), true, true, null),
                    'expired' => array(array(250, $kept), array(50, $kept), array(0, $kept), array(1, $kept)),
                    'clear' => array(true, array()),
                    'conditions' => array(array(1), true, ''),
                    'truncate' => array(true, array()),
                    'errors' => array(array(), ''),
                    'truncate a missing table' => false,
                ), "{$type}: replacing rows, the cache table, conditions and emptying tables");
                $upsert = static fn(string $cols): string => "INSERT INTO \"nn_cache\" ({$cols}) VALUES (?,?,?) ON CONFLICT (\"k\") DO UPDATE SET \"v\" = EXCLUDED.\"v\", \"expiry\" = EXCLUDED.\"expiry\"";
                $old = '"expiry" > 0 AND "expiry" < NOW LIMIT 200';
                $rowId = array('sqlite' => 'rowid', 'pgsql' => 'ctid')[$type] ?? '';
                $where = $q($type, ' WHERE "order"=\'a\' AND "count" > 0 AND "name" IN (') . '\'O\'\'Brien "x"\',\'z\')';
                $order = $q($type, ' ORDER BY "count"  DESC ,"order"  ASC ');
                $empty = $type === 'sqlite' ? 'DELETE FROM' : 'TRUNCATE TABLE';
                $is($sql, array(
                    'replace' => $type === 'pgsql' ? array($upsert('"k","v","expiry"'), $upsert('"v","k","expiry"'))
                        : array($q($type, 'REPLACE INTO nn_cache ("k","v","expiry") VALUES (') . "'a','old',0)", $q($type, 'REPLACE INTO nn_cache ("v","k","expiry") VALUES (') . '\'it\'\'s "x" \\ ?\',\'a\',5)'),
                    'expired' => array_fill(0, 2, $q($type, 'DELETE FROM "nn_cache" WHERE ' . ($rowId === '' ? $old : "{$rowId} IN (SELECT {$rowId} FROM \"nn_cache\" WHERE {$old})"))),
                    'clear' => array($q($type, "{$empty} \"nn_cache\"")),
                    'conditions' => array($where, $order),
                    'page' => array(preg_replace('/ +/', ' ', $q($type, 'SELECT "count" FROM "nn_x"') . $where . $order) . ($type === 'pgsql' ? 'LIMIT 1 OFFSET 1' : 'LIMIT 1,1')),
                    'truncate' => array($q($type, "{$empty} \"nn_x\"")),
                ), "{$type}: the statements for them");
            }

            // 3. 各 Service：筛选统计、首页频道、子栏目最新、标签、热词、批次明细、采集查重、聚合条件与重复影片
            foreach ($each('services', <<<'PHP'
use App\Repository\RepositoryFactory;
use App\Service\Admin\HotManageService;
use App\Service\Block\VodBlockService;
use App\Service\Collection\ApiBatchItemService;
use App\Service\Collection\ApiBatchService;
use App\Service\Collection\ApiExecutionService;
use App\Service\Content\CateService;
use App\Service\Content\KeywordService;
use App\Service\Content\TagFlowService;
use App\Service\Content\VideoService;
use App\Service\Front\TypeService;
$setConf(array('tag_num' => 5, 'url_rewrite_on' => 0, 'route' => array_combine(array('vod', 'art', 'tag', 'list', 'cate'), array('vod', 'art', 'tag', 'list', 'cate'))));
\App\Service\System\ThrottleService::$storeDir = $site . '/throttle';
$_SERVER['lang'] += array_fill_keys(array('month_ago', 'day_ago', 'hour_ago', 'minute_ago', 'second_ago'), '');
$raw = $make('site', "CREATE TABLE nn_kv (k TEXT PRIMARY KEY, v TEXT, expiry INTEGER NOT NULL DEFAULT 0); INSERT INTO nn_kv (k, v) VALUES ('content_schema_v1', '1'), ('article_tag_schema_v1', '{\"done\":1}'); "
    . $table('vod', 'vid', implode(' ', array_diff(VideoService::allColumns(), array('vid', 'cid', 'status', 'views', 'favorites', 'likes', 'create_date'))), 'cid status views favorites likes create_date')
    . $table('art', 'aid', 'name tag pic', 'cid views favorites likes create_date') . $table('vod_vid', 'vid', '', 'cid') . $table('art_aid', 'aid', '', 'cid')
    . $table('tag', 'tagid', 'name', 'count', ', UNIQUE (name)') . $table('tag_id', 'id', '', 'tagid vid', ', UNIQUE (tagid, vid)') . $table('tag_art', 'id', '', 'tagid aid', ', UNIQUE (tagid, aid)')
    . $table('search_hot', 'id', 'keyword', 'count create_time update_time', ', UNIQUE (keyword)') . $table('api_import_batch', 'id', 'source_code', 'status')
    . $table('api_import_batch_item', 'id', 'vod_name action_type result_status diff_fields diff_snapshot update_scope', 'batch_id vid cid create_date')
    . "INSERT INTO nn_vod (vid, cid, name, status, views, area, lang, year) VALUES (1, 2, '甲', 0, 10, '美国', '英语', '2024'), (2, 2, '甲', 0, 50, '美国', '英语', '2024'), (3, 2, '乙', 1, 30, '香港', '粤语', '2023'), (4, 3, '甲', 0, 40, '中国大陆', '国语', '2024'),
        (5, 3, '丙', 0, 20, '', '', ''), (6, 6, '丁', 0, 5, '日本', '日语', '2022'), (7, 6, '乙', 0, 70, '日本', '日语', '2022'), (8, 4, '戊', 0, 99, '', '', ''), (9, 3, '己', 2, 100, '', '', ''); INSERT INTO nn_vod_vid SELECT vid, cid FROM nn_vod WHERE status = 0;
        INSERT INTO nn_art (aid, cid, name, views) VALUES (1, 8, '早', 5), (2, 8, '晚', 3), (3, 10, '午', 1); INSERT INTO nn_art_aid SELECT aid, cid FROM nn_art; INSERT INTO nn_tag (tagid, name, count) VALUES (3, '动作', 9);
        INSERT INTO nn_search_hot (id, keyword, count, update_time) VALUES (1, 'a1', 5, 1), (2, 'a2', 9, 1), (3, 'a3', 7, 1), (4, 'a4', 7, 1), (5, 'b1', 8, 1);
        INSERT INTO nn_api_import_batch_item (id, batch_id, vod_name, action_type, result_status, diff_fields) VALUES (1, 7, '甲', 'skip', 'unchanged', ''), (2, 7, '乙', 'update', 'update', '[\"播放地址\",\"封面\"]'), (3, 7, '丙', 'skip', 'skip', ''),
        (4, 7, '丁', 'skip', 'unbound', ''), (5, 7, '戊', 'create', 'create', ''), (6, 7, '甲二', 'skip', 'unchanged', ''), (7, 8, '己', 'skip', 'origin_pending', '')");
// 1、5 是影视频道，7、9 是文章频道；4 号栏目不开放
list($gid, $grouplist, $catelist) = array(0, array(0 => array('allowread' => 1)), array());
foreach (array(1 => array(0, 0, 1), 2 => array(1, 0, 0), 3 => array(1, 0, 0), 4 => array(1, 0, 0), 5 => array(0, 0, 1), 6 => array(5, 0, 0), 7 => array(0, 1, 1), 8 => array(7, 1, 0), 9 => array(0, 1, 1), 10 => array(9, 1, 0)) as $cid => list($cup, $model, $category))
    $catelist[$cid] = array('cid' => $cid, 'cup' => $cup, 'type' => 1, 'model' => $model, 'category' => $category, 'name' => "c$cid", 'alias' => '', 'url' => "/c$cid", 'videos' => 0, 'accesson' => $cid === 4 ? 1 : 0, 'accesslist' => array());
App::set('db', $db = new SimDb("$site/site.db", $type));

$out['facets'] = $call(TypeService::class, 'rawFacets', array(3, 2))['rows'];
$out['default channel'] = TypeService::defaultCid($catelist);
$out['sql']['facets'] = $sent('/GROUP BY/');
$nav = array_intersect_key($catelist, array(1 => 0, 5 => 0, 7 => 0, 9 => 0));
$pick = static fn(array $channels): array => array_map(static fn(array $ch): array => array($ch['videos'] ?? $ch['arts'], array_keys($ch['list']), array_map(static fn(array $v): int => (int)($v['vid'] ?? $v['aid']), $ch['top'])), $channels);
$out['channels'] = array($pick(VodBlockService::channels('vod', $nav, $catelist, 2, 2)), $pick(VodBlockService::channels('art', $nav, $catelist, 1, 1)));
$out['sql']['channels'] = $sent('/UNION ALL/');
$out['latest'] = array_map(static fn(int $dir): array => array_keys($call(CateService::class, 'cateTopRows', 'vod_vid', 'vid', array(2, 3, 6), 1, $dir)), array(-1, 1));
$out['sql']['latest'] = $sent();

$out['tags'] = array_map(static fn(int $i): array => array_map(static fn(string $map): array => json_decode($map, true), TagFlowService::postBatch(array(1 => '科幻,动作', 2 => '动作, 冒险 ,科幻'), false)), array(1, 2));
array_push($out['tags'], $read($raw, 'SELECT tagid, name, count FROM nn_tag ORDER BY tagid'), $read($raw, 'SELECT tagid, vid FROM nn_tag_id ORDER BY tagid, vid'));
$out['sql']['tags'] = array_slice($sent('/nn_tag(?:_id)?\W/'), 0, 4);

$words = static function (string $word) use ($call): array { $page = $call(HotManageService::class, 'findPage', $word, 2, 2); return array((int)$page['count'], array_values(array_column($page['rows'], 'keyword'))); };
$out['hot words'] = array($words('a'), $words(''));
$out['sql']['hot words'] = $sent('/ LIKE .* LIMIT /');
foreach (array(array('192.0.2.1', '新词 &amp; x'), array('192.0.2.1', '新词 &amp; x'), array('192.0.2.2', '新词 &amp; x'), array('192.0.2.3', 'a1')) as list($_SERVER['REMOTE_ADDR'], $word)) KeywordService::record($word); // 第二次还在限速内
$out['recorded words'] = $read($raw, 'SELECT keyword, count, update_time > 1 FROM nn_search_hot WHERE id = 1 OR id > 5 ORDER BY id');
$out['sql']['recorded words'] = array_values(array_unique($sent('/^INSERT/')));

$items = static function (array $filters, int $page): array { $res = ApiBatchItemService::paginateFiltered(7, $filters, $page, 2); return array($res['total'], $res['page'], $res['totalpage'], array_map('intval', array_column($res['items'], 'id'))); };
$out['batch items'] = array($items(array(), 2));
$out['sql']['batch items'] = $sent('/ LIMIT /');
array_push($out['batch items'], $items(array('action_type' => 'skip'), 2), $items(array('field_group' => 'play'), 1), $items(array('keyword' => '甲'), 1), $items(array('action_type' => 'no_player'), 9));
$out['batch skips'] = array_map(static fn(array $s): array => array($s['total'], $s['dominant_key'] ?? ''), ApiBatchItemService::skipBreakdownBatch(array(7, 8, 99)));
$out['batch columns'] = array(ApiBatchService::itemSupportsField('result_status'), ApiBatchService::itemSupportsField('none'));

// 聚合条件：数字按数字比，文本按文本比；写法不在白名单里的一律拒绝
$vod = static fn(): QueryBuilder => RepositoryFactory::vod()->builder();
$having = static function (string $expr, string $op, $value) use ($vod): array {
    $query = $vod()->select(array('name'))->groupBy('name')->having($expr, $op, $value)->orderBy('name');
    return array(substr($query->toSql(), strpos($query->toSql(), ' HAVING ') + 8), array_column($query->get(), 'name'));
};
$out['having'] = array($having('count(*)', '>', 1), $having('COUNT(vid)', '>=', 3), $having('Count(distinct cid)', '>', 1), $having('sum(views)', '>=', 100), $having('AVG(views)', '>', 33.3), $having('Min(views)', '>', 30), $having('max(views)', '<=', 50), $having('name', '>', '己'));
$out['wrongly accepted'] = array();
foreach (array('COUNT(*); DROP TABLE nn_vod', 'COUNT(*) OR 1=1', 'RAND()', 'a+b', 't.col', 'COUNT(t.col)', 'COUNT( * )', 'COUNT(*) ', "COUNT(*)\n", "name\n", 'COUNT(DISTINCT *)', 'COUNT(DISTINCT cid,vid)', 'SUM(*)', 'SUM(DISTINCT views)', 'COUNT(`vid`)', 'COUNT("vid")', 'GROUP_CONCAT(name)', 'SLEEP(5)', '1', '') as $expr) {
    try { $vod()->having($expr, '>', 1); $out['wrongly accepted'][] = $expr; } catch (InvalidArgumentException $e) {}
}
foreach (array('> 0 OR 1 =', 'IN', '') as $op) {
    try { $vod()->having('COUNT(*)', $op, 1); $out['wrongly accepted'][] = $op; } catch (InvalidArgumentException $e) {}
}
$sent();
$out['duplicates'] = VideoService::findDuplicates();
$out['sql']['duplicates'] = $sent();

// 采集查重：片名前带全角空格的旧记录靠 LIKE 找回来，片名里的 % 和 _ 不当通配符
$raw->exec("INSERT INTO nn_vod (vid, cid, name) VALUES (10, 2, '\u{3000}旧 100%_=片'), (11, 2, '\u{3000}旧 1000__片')");
$film = static fn(int $id, string $name): array => array('vod_id' => $id, 'type_id' => 1, 'type_name' => '电影', 'vod_name' => $name);
$index = array('ids' => array(1 => 2), 'names' => array('电影' => 2), 'legacy' => array(), 'pending' => array(), 'pendingIds' => array());
$out['stored films'] = array_map('array_keys', $call(ApiExecutionService::class, 'findExistingVideos', array($film(1, '甲'), $film(2, '旧 100%_=片'), $film(3, '没有')), $index));
$out['sql']['stored films'] = array_map(static fn(string $sql): string => (string)strstr($sql, ' OR ', true), array_slice($sent('/ LIKE /'), 0, 1));
$out['errors'] = $errors();
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP) as $type => $res) {
                $sql = $res['sql'];
                $having = $res['having'];
                unset($res['sql'], $res['having']);
                $is($res, array(
                    'facets' => array(array('', '', '', 1), array('中国大陆', '国语', '2024', 1), array('美国', '英语', '2024', 2)),
                    'default channel' => 1,
                    'channels' => array(array(1 => array(4, array(5, 4), array(2, 4)), 5 => array(2, array(7, 6), array(7, 6))), array(7 => array(2, array(2), array(1)), 9 => array(1, array(3), array(3)))),
                    'latest' => array(array(2, 5, 7), array(1, 4, 6)),
                    'tags' => array_merge(array_fill(0, 2, array(1 => array(4 => '科幻', 3 => '动作'), 2 => array(3 => '动作', 5 => '冒险', 4 => '科幻'))),
                        array(array(array('3', '动作', '2'), array('4', '科幻', '2'), array('5', '冒险', '1')), array(array('3', '1'), array('3', '2'), array('4', '1'), array('4', '2'), array('5', '2')))),
                    'hot words' => array(array(4, array('a3', 'a1')), array(5, array('a4', 'a3'))),
                    'recorded words' => array(array('a1', '6', '1'), array('新词 &amp; x', '2', '1')),
                    'batch items' => array(array(6, 2, 3, array(4, 3)), array(4, 2, 2, array(3, 1)), array(1, 1, 1, array(2)), array(2, 1, 1, array(6, 1)), array(1, 1, 1, array(3))),
                    'batch skips' => array(7 => array(4, 'unchanged'), 8 => array(1, 'origin_pending'), 99 => array(0, '')),
                    'batch columns' => array(true, false),
                    'wrongly accepted' => array(),
                    'duplicates' => array(array('group_vid' => 1, 'name' => '甲', 'vids' => array(1, 2, 4), 'count' => 3, 'states' => array(3)), array('group_vid' => 3, 'name' => '乙', 'vids' => array(3, 7), 'count' => 2, 'states' => array(1 => 1, 0 => 1))),
                    'stored films' => array('2:甲' => array(1, 2), '2:旧 100%_=片' => array(10)),
                    'errors' => array(array(), ''),
                ), "{$type}: results of the services");
                $mark = $type === 'sqlite' ? 'CAST(? AS NUMERIC)' : '?';
                $want = array();
                foreach (array(array('COUNT(*) >', array('乙', '甲')), array('COUNT("vid") >=', array('甲')), array('COUNT(DISTINCT "cid") >', array('乙', '甲')), array('SUM("views") >=', array('乙', '己', '甲')),
                    array('AVG("views") >', array('乙', '己', '戊', '甲')), array('MIN("views") >', array('己', '戊')), array('MAX("views") <=', array('丁', '丙', '甲')), array('"name" >', array('戊', '甲'))) as list($expr, $names)) {
                    $want[] = array($q($type, $expr . ' ' . ($expr === '"name" >' ? '?' : $mark) . ' ORDER BY "name" ASC'), $names);
                }
                $is($having, $want, "{$type}: aggregate conditions and the names they keep");
                $union = static fn(string $outer, string ...$parts): string => $q($type, implode(' UNION ALL ', array_map(static fn(string $part): string => $type === 'sqlite' ? "SELECT {$outer} FROM ({$part})" : "({$part})", $parts)));
                $latest = static fn(string $id, string $index, string $marks, int $n): string => "SELECT ? AS ch_cid, \"{$id}\" FROM \"nn_{$index}\" WHERE \"cid\" IN ({$marks}) ORDER BY \"{$id}\" DESC LIMIT {$n}";
                $top = static fn(string $id, string $table, string $marks, string $status, int $n): string => "SELECT ? AS ch_cid, \"{$id}\" FROM \"nn_{$table}\" WHERE \"cid\" IN ({$marks}){$status} ORDER BY \"views\" DESC LIMIT {$n}";
                $each1 = static fn(string $dir): array => array_fill(0, 3, "SELECT \"vid\", \"cid\" FROM \"nn_vod_vid\" WHERE \"cid\" = ? ORDER BY \"vid\" {$dir} LIMIT 1");
                $insert = array('sqlite' => 'INSERT OR IGNORE INTO', 'pgsql' => 'INSERT INTO', 'mysql' => 'INSERT IGNORE INTO')[$type];
                $skip = $type === 'pgsql' ? ' ON CONFLICT DO NOTHING' : '';
                $is($sql, array(
                    'facets' => array($q($type, 'SELECT "area", "lang", "year", COUNT(*) AS n FROM "nn_vod" WHERE cid IN (2,3) AND "status" IN (0) GROUP BY "area", "lang", "year"'), $q($type, 'SELECT cid, COUNT(*) AS n FROM "nn_vod" WHERE "status" IN (0) GROUP BY cid')),
                    'channels' => array(
                        $union('ch_cid, "vid"', $latest('vid', 'vod_vid', '?,?,?', 2), $latest('vid', 'vod_vid', '?,?', 2)), $union('ch_cid, "vid"', $top('vid', 'vod', '?,?,?', ' AND "status" IN (0)', 2), $top('vid', 'vod', '?,?', ' AND "status" IN (0)', 2)),
                        $union('ch_cid, "aid"', $latest('aid', 'art_aid', '?,?', 1), $latest('aid', 'art_aid', '?,?', 1)), $union('ch_cid, "aid"', $top('aid', 'art', '?,?', '', 1), $top('aid', 'art', '?,?', '', 1)),
                    ),
                    'latest' => array($union('"vid", "cid"', ...$each1('DESC')), $union('"vid", "cid"', ...$each1('ASC'))),
                    'tags' => array($q($type, 'SELECT "tagid", "name" FROM "nn_tag" WHERE "name" IN (?,?,?) ORDER BY "tagid" ASC'), $q($type, "{$insert} \"nn_tag\" (\"name\",\"count\") VALUES (?,?),(?,?){$skip}"),
                        $q($type, 'SELECT "tagid", "name" FROM "nn_tag" WHERE "name" IN (?,?) ORDER BY "tagid" ASC'), $q($type, "{$insert} \"nn_tag_id\" (\"tagid\",\"vid\") VALUES (?,?),(?,?),(?,?),(?,?),(?,?){$skip}")),
                    'hot words' => array($q($type, 'SELECT "id", "keyword", "count", "create_time", "update_time" FROM "nn_search_hot" WHERE "keyword" LIKE ? ORDER BY "count" DESC, "update_time" DESC, "id" DESC ') . ($type === 'pgsql' ? 'LIMIT 2 OFFSET 2' : 'LIMIT 2,2')),
                    'recorded words' => array($type === 'mysql' ? 'INSERT INTO `nn_search_hot` (`keyword`,`count`,`create_time`,`update_time`) VALUES (?,1,?,?) ON DUPLICATE KEY UPDATE `count`=`count`+1,`update_time`=?'
                        : 'INSERT INTO "nn_search_hot" (keyword,count,create_time,update_time) VALUES (?,1,?,?) ON CONFLICT (keyword) DO UPDATE SET count = "nn_search_hot".count + 1, update_time = ?'),
                    'batch items' => array($q($type, 'SELECT "id","batch_id","vid","cid","vod_name","action_type","result_status","diff_fields","diff_snapshot","update_scope","create_date" FROM "nn_api_import_batch_item" WHERE "batch_id" = ? ORDER BY "id" DESC LIMIT 2 OFFSET 2')),
                    'duplicates' => array($q($type, "SELECT \"name\",COUNT(*) as count FROM \"nn_vod\" GROUP BY \"name\" HAVING COUNT(*) > {$mark} ORDER BY \"count\" DESC LIMIT 200"), $q($type, 'SELECT "vid","name","status" FROM "nn_vod" WHERE "name" IN (?,?) ORDER BY "vid" ASC')),
                    'stored films' => array($q($type, 'SELECT vid,cid,name FROM "nn_vod" WHERE cid IN (?) AND (name LIKE ? ESCAPE \'=\'')),
                ), "{$type}: statements of the services");
            }

            // 4. 文章标签：升级前按影片自己保存的标签核对绑定；同名标签已换了 ID 时跳过；迁移、同步和重算重复执行结果不变
            foreach ($each('tags', <<<'PHP'
use App\Service\Content\ArticleTagService as Tags;
$setConf(array('tag_num' => 5));
$raw = $make('site', "CREATE TABLE nn_kv (k TEXT PRIMARY KEY, v TEXT, expiry INTEGER NOT NULL DEFAULT 0); INSERT INTO nn_kv (k, v) VALUES ('content_schema_v1', '1'); " . $table('vod', 'vid', 'tag', 'cid status') . $table('art', 'aid', 'tag', 'cid')
    . $table('tag', 'tagid', 'name', 'count', ', UNIQUE (name)') . $table('tag_id', 'id', '', 'tagid vid', ', UNIQUE (tagid, vid)') . $table('tag_art', 'id', '', 'tagid aid', ', UNIQUE (tagid, aid)')
    // 3、4、5 号的绑定其实来自同号的文章：影片自己的标签里没有 12 号
    . "INSERT INTO nn_vod (vid, cid, tag) VALUES (1, 2, '{\"12\":\"x\"}'), (2, 2, '{\"12\" : \"x\", \"1\" :\"y\"}'), (3, 2, '{\"112\":\"x\"}'), (4, 2, ''), (5, 2, '{\"5\":\"12\"}'), (11, 2, '{\"21\":\"甲\"}');
    INSERT INTO nn_tag_id (tagid, vid) VALUES (12, 1), (12, 2), (1, 2), (12, 3), (12, 4), (12, 5), (21, 10), (21, 11), (22, 99); INSERT INTO nn_tag (tagid, name, count) VALUES (3, '动作', 9), (9, '同名', 0)");
list($gid, $grouplist, $catelist) = array(0, array(0 => array('allowread' => 1)), array(2 => array('cid' => 2, 'name' => '电影', 'accesson' => 0)));
App::set('db', $db = new SimDb("$site/site.db", $type));
$out['before the upgrade'] = array(Tags::visibleCount(12), Tags::visibleCount(1));
$out['sql']['before the upgrade'] = $call(Tags::class, 'legacyVideoCondition');
$raw->exec("INSERT INTO nn_kv (k, v) VALUES ('article_tag_schema_v1', '{\"done\":1}')");
$out['after the upgrade'] = array(Tags::visibleCount(12), $call(Tags::class, 'legacyVideoCondition'));

$sent();
foreach (array(1, 2) as $i) Tags::ensureNames(array(3 => '改名', 5 => '新\'标签"', 7 => '同名'));
$out['names'] = $read($raw, 'SELECT tagid, name, count FROM nn_tag ORDER BY tagid');
$out['sql']['names'] = $sent('/^INSERT/')[0];
$state = static fn(): array => array($read($raw, 'SELECT tagid, aid FROM nn_tag_art ORDER BY tagid, aid'), $read($raw, 'SELECT tagid, vid FROM nn_tag_id WHERE tagid > 20 ORDER BY tagid, vid'), $read($raw, 'SELECT tagid, count FROM nn_tag WHERE tagid > 20 ORDER BY tagid'));
foreach (array(1, 2) as $i) Tags::migrateRows(array(array('aid' => 10, 'tag' => '{"21":"甲","22":"乙"}'), array('aid' => 11, 'tag' => '{"21":"甲"}')));
$out['migrated'] = $state();
$out['sql']['migrated'] = array_slice($sent('/^(?:INSERT|DELETE|UPDATE)/'), 0, 4);
foreach (array(1, 2) as $i) Tags::sync(10, array(22 => '乙', 23 => '丙'));
$out['synced'] = $state();
$out['sql']['synced'] = array_slice($sent('/^(?:INSERT|DELETE)/'), 0, 3);
Tags::sync(10, array());
$out['cleared'] = $state();
$out['errors'] = $errors();
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP) as $type => $res) {
                $sql = $res['sql'];
                unset($res['sql']);
                $videos = array(array('21', '11'), array('22', '99'));
                $is($res, array(
                    'before the upgrade' => array(2, 1),
                    'after the upgrade' => array(5, ''),
                    'names' => array(array('3', '动作', '9'), array('5', '新\'标签"', '0'), array('9', '同名', '0')),
                    'migrated' => array(array(array('21', '10'), array('21', '11'), array('22', '10')), $videos, array(array('21', '3'), array('22', '2'))),
                    'synced' => array(array(array('21', '11'), array('22', '10'), array('23', '10')), $videos, array(array('21', '2'), array('22', '2'), array('23', '1'))),
                    'cleared' => array(array(array('21', '11')), $videos, array(array('21', '2'), array('22', '1'), array('23', '0'))),
                    'errors' => array(array(), ''),
                ), "{$type}: article tags [article links, video links, totals]");
                $insert = array('sqlite' => 'INSERT OR IGNORE INTO', 'pgsql' => 'INSERT INTO', 'mysql' => 'INSERT IGNORE INTO')[$type];
                $names = $q($type, "{$insert} \"nn_tag\" (tagid,name,\"count\") VALUES (?,?,0)");
                $links = static fn(int $n): string => $q($type, "{$insert} \"nn_tag_art\" (tagid,aid) VALUES " . implode(',', array_fill(0, $n, '(?,?)'))) . ($type === 'pgsql' ? ' ON CONFLICT (tagid,aid) DO NOTHING' : '');
                $skip = $type === 'pgsql' ? ' ON CONFLICT DO NOTHING' : '';
                $is($sql, array(
                    'before the upgrade' => array('sqlite' => " AND replace(c.tag,' ','') LIKE '%\"' || r.tagid || '\":%'", 'pgsql' => " AND c.tag ~ CONCAT('\"',r.tagid,'\"[[:space:]]*:')", 'mysql' => " AND c.tag REGEXP CONCAT('\"',r.tagid,'\"[[:space:]]*:')")[$type],
                    'names' => $names . ',(?,?,0)' . $skip,
                    'migrated' => array($names . ',(?,?,0)' . $skip, $links(3), $q($type, 'DELETE FROM "nn_tag_id" WHERE (vid=? AND tagid IN (?,?))'),
                        $q($type, 'UPDATE "nn_tag" AS t SET "count"=(SELECT COUNT(DISTINCT v.vid) FROM "nn_tag_id" v WHERE v.tagid=t.tagid)+(SELECT COUNT(*) FROM "nn_tag_art" a WHERE a.tagid=t.tagid) WHERE t.tagid IN (?,?)')),
                    'synced' => array($names . $skip, $q($type, 'DELETE FROM "nn_tag_art" WHERE aid=? AND tagid NOT IN (?,?)'), $links(2)),
                ), "{$type}: statements for article tags");
            }
        }

        // 5. 上面没有执行到的语句也不能写死反引号或 `LIMIT 起点,条数`（KeywordService 和 cache_mysql 的 MySQL 分支除外）
        foreach (array('Front/TypeService', 'Block/VodBlockService', 'Content/TagFlowService', 'Content/CateService', 'Content/ArticleTagService', 'Admin/HotManageService', 'Collection/ApiBatchItemService', 'Collection/ApiBatchService', 'Collection/Traits/ApiVideoImportTrait') as $file) {
            $strings = '';
            foreach (token_get_all((string)file_get_contents("{$root}/core/app/Service/{$file}.php")) as $tok) {
                if (is_array($tok) && in_array($tok[0], array(T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE), true)) $strings .= $tok[1] . "\n";
            }
            if ($file === 'Content/TagFlowService') { // 清理标签名时要去掉的标点里有一个反引号，与加引号无关
                $strings = str_replace("'`'", '', $strings, $n);
                $is($n, 1, 'lone backticks in TagFlowService, the one in its punctuation list');
            }
            propAssert($strings !== '' && !str_contains($strings, '`'), "{$file} quotes a name with backticks on every database");
            propAssert(!preg_match('/\bLIMIT\s*\d*[\'"]?\s*,/i', $strings), "{$file} pages with LIMIT offset,rows on every database");
        }

        // 6. 建表语句：每张表都是 utf8mb4
        $sql = (string)preg_replace('/^\s*(?:#|--).*$/m', '', (string)file_get_contents("{$root}/core/install/install.sql"));
        $tables = preg_match_all('/^CREATE TABLE (?:IF NOT EXISTS )?`(\w+)`.*?^\)([^;]*);/ms', $sql, $m, PREG_SET_ORDER);
        $is($tables, preg_match_all('/\bCREATE TABLE\b/i', $sql), 'tables parsed from install.sql');
        propAssert($tables > 30, "install.sql creates only {$tables} tables");
        foreach ($m as list(, $name, $options)) propAssert(preg_match('/\bCHARSET=utf8mb4\b/', $options) === 1, "{$name} is not a utf8mb4 table:{$options}");
        propAssert(!preg_match('/\butf8(?:mb3)?(?:_\w+)?\b/i', $sql, $m), 'install.sql still uses ' . ($m[0] ?? ''));

        // 7. 主题 1、6 详情页：有观看记录时按钮是「继续播放」。刚打开页面保持不变；切换线路后链接换成该线路的第一集，文字还原，续播标记和提示一起去掉
        $fn = static fn(string $js, string $name): string => preg_match('/\bfunction ' . $name . '\([^)]*\)\s*(\{(?:[^{}]++|(?1))*+\})/', $js, $m) === 1 ? $m[1] : '';
        foreach (array(1 => array('firstPlayBtn', 'syncFirstPlay', 'activate'), 6 => array('playNow', 'syncPlayNow', 'activateSource')) as $n => list($btn, $sync, $switch)) {
            $file = "{$root}/template/niuniucms_template{$n}/js/theme.js";
            if (!is_file($file)) continue;
            $js = (string)file_get_contents($file);
            propAssert(preg_match("/if \({$btn}\.hasAttribute\('data-nn-resumed'\)\) \{\s*if \(keepResume\) return;\s*var label = {$btn}\.querySelector\('span'\) \|\| {$btn};\s*label\.textContent = {$btn}\.getAttribute\('data-nn-default-label'\) \|\| '[^']+';"
                . "\s*{$btn}\.removeAttribute\('data-nn-resumed'\);\s*{$btn}\.removeAttribute\('title'\);\s*\}\s*{$btn}\.setAttribute\('href', href\);/", $fn($js, $sync)) === 1, "template{$n} does not restore the play button when its link moves to another line");
            $is(array(substr_count($js, "{$sync}(idx, keepResume);"), substr_count($js, "{$switch}(idx, false);"), substr_count($js, "{$switch}(0, true);")), array(1, 1, 1), "template{$n}: calls passing keepResume on, dropping it on a click, keeping it on load");
            $resume = $fn($js, 'initDetailResumeAndStrips');
            $at = array_map(static fn(string $code) => strpos($resume, $code), array("ctaEl.setAttribute('data-nn-resumed', '1');", "ctaEl.setAttribute('data-nn-default-label', ((span || ctaEl).textContent || '').trim());", 'span.textContent = epLabel;', "ctaEl.textContent = '';"));
            propAssert(!in_array(false, $at, true) && $at[1] < min($at[2], $at[3]), "template{$n} does not remember the default label before replacing it");
        }
    } finally {
        rmdir_recusive($site);
    }
});

// =========================================================================
// P102: 爬虫验证（普通访客、仿冒与真实的爬虫、内网、关键词里的空白项、搜狗手机浏览器、IPv4 映射地址）和设置页说明；宿主机路径守卫；
//       采集配置在 SQLite、PostgreSQL、MySQL 上的写入；没写值的 HTML 属性；服务器配置拒绝的文件和目录
// =========================================================================
runProperty('P102', 'Crawler checks for visitors, forged and genuine crawlers, and their settings page; the host path guard; collection settings on SQLite, PostgreSQL and MySQL; HTML attributes without a value; files and directories the server samples refuse', 1, static function (PropRng $r, int $t) use ($runChildPhp, $dbBoot) {
    $root = rtrim(APP_PATH, '/\\');
    $json = static fn($v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    $is = static function ($got, $want, string $what) use ($json): void {
        propAssert($got === $want, $what . ': got ' . $json($got) . ', expected ' . $json($want));
    };
    $site = sys_get_temp_dir() . '/p102_' . getmypid() . '_' . bin2hex(random_bytes(4));
    mkdir($site, 0755);
    try {
        // 1. 爬虫验证。先登记固定的 DNS 记录：地址反查出的主机名，以及这个主机名正查出的地址
        $ptr = $hosts = array();
        $dns = static function (string $ip, string $host, ?array $ips = null) use (&$ptr, &$hosts): void {
            $ptr[$ip] = $host;
            $hosts[strtolower(rtrim($host, '.'))] = $ips ?? array($ip);
        };
        $dns('203.0.113.21', 'host-21.evil.test');
        $dns('203.0.113.22', 'crawl-22.googlebot.com', array('66.249.66.22'));
        $dns('203.0.113.23', 'evilgooglebot.com');
        $dns('203.0.113.24', 'googlebot.com.evil.test');
        $dns('66.249.66.1', 'Crawl-1.Googlebot.com.', array('198.51.100.7', '66.249.66.1'));
        foreach (array(2, 3, 4) as $n) $dns("66.249.66.{$n}", "crawl-{$n}.googlebot.com");
        $dns('2001:4860:4801:10::1', 'crawl-v6.googlebot.com', array('2001:4860:4801:0010:0:0:0:1'));
        $chrome = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
        $google = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
        $baidu = 'Mozilla/5.0 (compatible; Baiduspider/2.0; +http://www.baidu.com/search/spider.html)';
        // 每项为：访客地址、User-Agent、配置、逐次访问的结果（429 是被拦）、一共查了哪些 DNS 记录
        $cases = array(
            // 没有自称爬虫的访客不查 DNS，照常受 IP 限流
            'Chrome' => array('203.0.113.1', $chrome, array('ip_limit' => 2), array('passed', 'passed', 429), array()),
            'Firefox' => array('203.0.113.2', 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0', array(), array('passed'), array()),
            'iPhone' => array('203.0.113.3', 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1', array(), array('passed'), array()),
            'Chrome over IPv6' => array('2400:3200:1::9', $chrome, array(), array('passed'), array()),
            'the Sogou mobile browser' => array('203.0.113.5', 'Mozilla/5.0 (Linux; U; Android 14; zh-cn) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/109.0 Mobile Safari/537.36 SogouMSE,SogouMobileBrowser/7.32', array(), array('passed'), array()),
            // 列表里的空白项不算命中任何人，关键词前后的空格不影响识别
            'Chrome with nothing but blank keywords' => array('203.0.113.6', $chrome, array('bot_list' => array('', '  ', null, "\t")), array('passed'), array()),
            'Chrome with some blank keywords' => array('203.0.113.7', $chrome, array('bot_list' => array('', 'Googlebot', ' ')), array('passed'), array()),
            'a forged Googlebot with some blank keywords' => array('203.0.113.8', $google, array('bot_list' => array('', ' Googlebot ', ' ')), array(429), array('203.0.113.8')),
            // 仿冒的：没有反查记录、反查域不对、主机名正查不到这个地址。拦下之后的惩罚期内不再查 DNS
            'a forged Googlebot' => array('203.0.113.11', $google, array(), array(429, 429), array('203.0.113.11')),
            'a forged googlebot in lower case' => array('203.0.113.12', strtolower($google), array(), array(429), array('203.0.113.12')),
            'a forged Baiduspider' => array('203.0.113.21', $baidu, array(), array(429), array('203.0.113.21')),
            'a forged Sogou spider' => array('203.0.113.13', 'Sogou web spider/4.0(+http://www.sogou.com/docs/help/webmasters.htm#07)', array(), array(429), array('203.0.113.13')),
            'a reverse record that googlebot.com does not confirm' => array('203.0.113.22', $google, array(), array(429), array('203.0.113.22', 'crawl-22.googlebot.com')),
            'a reverse record under evilgooglebot.com' => array('203.0.113.23', $google, array(), array(429), array('203.0.113.23')),
            'a reverse record under googlebot.com.evil.test' => array('203.0.113.24', $google, array(), array(429), array('203.0.113.24')),
            'a Google address claiming to be Baiduspider' => array('66.249.66.2', $baidu, array(), array(429), array('66.249.66.2')),
            'a keyword without a registered domain' => array('203.0.113.15', 'FooBot/1.0', array('bot_list' => array('Googlebot', 'FooBot')), array(429), array()),
            'no User-Agent' => array('203.0.113.16', '', array(), array(429), array()),
            // 设置页说的办法：真正的 DuckDuckBot 通不过核验时，从列表里删掉它就按普通访客处理
            'DuckDuckBot failing the check' => array('203.0.113.25', 'DuckDuckBot/1.1; (+http://duckduckgo.com/duckduckbot.html)', array(), array(429), array('203.0.113.25')),
            'DuckDuckBot after its keyword is removed' => array('203.0.113.26', 'DuckDuckBot/1.1; (+http://duckduckgo.com/duckduckbot.html)', array('bot_list' => array('Googlebot', 'Baiduspider')), array('passed'), array()),
            // 旧配置里的 verify_dns 不管写什么都一样核验
            'a forged Googlebot with verify_dns off' => array('203.0.113.17', $google, array('verify_dns' => false), array(429), array('203.0.113.17')),
            'a forged Googlebot with verify_dns on' => array('203.0.113.18', $google, array('verify_dns' => true), array(429), array('203.0.113.18')),
            // 真实的爬虫通过核验以后，照样受 IP 和 Session 限流
            'Googlebot up to the IP limit' => array('66.249.66.1', $google, array('ip_limit' => 2), array('passed', 'passed', 429), array_merge(...array_fill(0, 3, array('66.249.66.1', 'crawl-1.googlebot.com')))),
            'Googlebot up to the session limit' => array('66.249.66.3', $google, array('session_limit' => 1), array('passed', 429), array_merge(...array_fill(0, 2, array('66.249.66.3', 'crawl-3.googlebot.com')))),
            'Googlebot over IPv6' => array('2001:4860:4801:10::1', $google, array(), array('passed'), array('2001:4860:4801:10::1', 'crawl-v6.googlebot.com')),
            // 双栈监听时的 IPv4 映射地址按里面的 IPv4 判断，不当成内网
            'Googlebot on a mapped address' => array('::ffff:66.249.66.4', $google, array(), array('passed'), array('66.249.66.4', 'crawl-4.googlebot.com')),
            'a forged Googlebot on a mapped address' => array('::ffff:203.0.113.19', $google, array(), array(429), array('203.0.113.19')),
            'a forged Googlebot with verification off' => array('203.0.113.20', $google, array('verify_robot' => false), array('passed'), array()),
        );
        foreach (array('127.0.0.1', '10.1.2.3', '172.16.5.5', '192.168.1.9', '::1', 'fd00::5') as $ip) $cases["Googlebot from {$ip}"] = array($ip, $google, array(), array('passed'), array());
        // 出厂列表里的每个关键词都登记了反查域，对得上的都放行
        $defaults = "{$root}/core/config/throttle.default.php";
        $builtin = (include is_file($defaults) ? $defaults : "{$root}/core/config/throttle.php")['bot_list'];
        $names = array('Googlebot' => 'crawl-5.googlebot.com', 'Baiduspider' => 'baiduspider-5.crawl.baidu.com', 'bingbot' => 'msnbot-5.search.msn.com', 'YandexBot' => 'spider-5.yandex.com', 'Sogou' => 'sogouspider-5.crawl.sogou.com', '360Spider' => 'spider-5.so.com', 'DuckDuckBot' => 'crawl-5.duckduckgo.com');
        $is($builtin, array_keys($names), 'built-in keywords');
        $n = 40;
        foreach ($names as $bot => $host) {
            $dns($ip = '198.51.100.' . ++$n, $host);
            $cases["a genuine {$bot}"] = array($ip, "Mozilla/5.0 (compatible; {$bot}/2.0; spider)", array(), array('passed'), array($ip, $host));
        }
        $code = <<<'PHP'
spl_autoload_register(static function ($class) use ($root) {
    if (str_starts_with($class, 'Psr\\')) require_once "$root/core/psr/" . str_replace('\\', '/', substr($class, 4)) . '.php';
});
foreach (array('func/security', 'func/http', 'cache/CacheInterface', 'cache/StaticCache', 'cache/MultiLayerCache', 'cache/cache') as $f) require_once "$root/core/$f.php";
$g_multi_cache = new MultiLayerCache(array(array('driver' => 'static')));
App\Service\System\ThrottleService::$storeDir = "$site/throttle";
App::set('conf', $conf = array('cdn_on' => 0, 'log_path' => "$site/log/"));
// 中间件在命令行下整体放行：在它的命名空间内换成 Web 环境，接住状态码；默认解析器用到的两个函数也换成固定的记录
eval('namespace App\Middleware;
    const PHP_SAPI = "fpm-fcgi";
    function header($line) {}
    function http_response_code($code) { $GLOBALS["status"] = $code; }
    function gethostbyaddr($ip) { $GLOBALS["asked"][] = $ip; return $GLOBALS["ptr"][$ip] ?? $ip; }
    function outbound_host_ips($host) { $GLOBALS["asked"][] = $host; return $GLOBALS["hosts"][$host] ?? false; }');
class Offline extends App\Middleware\ThrottleMiddleware
{
    protected function reverseDns(string $ip): string { $GLOBALS['asked'][] = $ip; return $GLOBALS['ptr'][$ip] ?? ''; }
    protected function forwardDns(string $host): array { $GLOBALS['asked'][] = $host; return $GLOBALS['hosts'][$host] ?? array(); }
}
list($class, $cases, $ptr, $hosts) = json_decode(file_get_contents("$site/cases.json"), true);
$next = new class implements Psr\Http\Server\RequestHandlerInterface { public function handle($request) { return 'passed'; } };
$_SERVER['SCRIPT_FILENAME'] = APP_PATH . 'index.php';
$out = array();
foreach ($cases as $name => list($ip, $ua, $config, $want)) {
    session_id('p102-' . count($out));
    $_SERVER['REMOTE_ADDR'] = $_SERVER['ip'] = $ip;
    $_SERVER['HTTP_USER_AGENT'] = $ua;
    $asked = $results = array();
    foreach ($want as $visit) {
        ob_start();
        $result = (new $class($config + array('enable' => true, 'verify_robot' => true, 'session_limit' => 100000, 'ip_limit' => 100000, 'ip_window' => 600)))->process(null, $next);
        $results[] = '' === ob_get_clean() ? $result : $status; // 被拦时一定要有提示页
    }
    $out[$name] = array($results, $asked);
}
$check = Closure::bind(function (string $ip): bool { return $this->isCrawler('', $ip); }, new $class(), App\Middleware\ThrottleMiddleware::class);
$out['empty'] = array($check('203.0.113.30'), $check('10.0.0.1'));
echo json_encode($out);
PHP;
        foreach (array('Offline' => 'an injected resolver', 'App\Middleware\ThrottleMiddleware' => 'the default resolver') as $class => $how) {
            mkdir($dir = "{$site}/" . strlen($class), 0755);
            file_put_contents("{$dir}/cases.json", $json(array($class, $cases, $ptr, $hosts)));
            $got = $runChildPhp($code, $dir);
            foreach ($cases as $name => $case) $is($got[$name], array($case[3], $case[4]), "{$name}, {$how}");
            $is($got['empty'], array(false, true), "an empty User-Agent from outside and from the local network, {$how}");
        }

        // 2. 设置页：不再说命中关键词就不受限流；列出的内置关键词与出厂配置、中间件默认值一致；没有内联脚本
        $page = (string)file_get_contents("{$root}/core/admin/html/set_throttle.html");
        foreach (array('不受限流', 'User-Agent 白名单') as $old) propAssert(!str_contains($page, $old), "set_throttle.html still says {$old}");
        foreach (array('爬虫验证关键词', '命中关键词不会免除 Session / IP 限流', '公网请求要通过 DNS 正反向核验（FCrDNS），仿冒的爬虫会被拦截', '没有登记反查域，开启验证后，含有它们的请求一律拒绝', '真正的 <code>DuckDuckBot</code> 也可能被拒') as $say) propAssert(str_contains($page, $say), "set_throttle.html does not say {$say}");
        propAssert(preg_match('~内置支持核验的关键词：(.+?)。~u', $page, $m) === 1 && preg_match_all('~<code>([^<]+)</code>~', $m[1], $m) > 0, 'set_throttle.html no longer lists the built-in keywords');
        $is($m[1], $builtin, 'keywords listed on the settings page');
        $is((new ReflectionProperty(\App\Middleware\ThrottleMiddleware::class, 'botList'))->getDefaultValue(), $builtin, 'keywords the middleware falls back to');
        propAssert(!preg_match('~<script(?![^>]*\ssrc=)|\son\w+\s*=|javascript:~i', $page), 'set_throttle.html has an inline script');

        // 3. 宿主机路径守卫：root 用户目录也算泄漏；网站目录、网址和变量里的 root 不算。样例拼出来写，全仓搜索宿主机路径时才不会搜到这里
        $home = '/' . 'root/';
        propAssert(!str_contains((string)file_get_contents("{$root}/core/model/session.php"), $home), 'core/model/session.php still names a directory on the host');
        foreach (array('tools', 'core') as $dir) mkdir("{$site}/guard/{$dir}", 0755, true);
        copy("{$root}/tools/code_guard.php", "{$site}/guard/tools/code_guard.php");
        $guard = static function (array $lines) use ($site): string {
            file_put_contents("{$site}/guard/core/x.php", "<?php\n" . implode("\n", $lines) . "\n");
            $proc = proc_open(array(PHP_BINARY, "{$site}/guard/tools/code_guard.php"), array(1 => array('pipe', 'w'), 2 => array('redirect', 1)), $pipes);
            propAssert(is_resource($proc), 'cannot start the guard');
            $out = (string)stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($proc);
            return preg_match('/\[\w+\] host-abs-path\s+count=\d+/', $out, $m) === 1 ? (string)preg_replace('/\s+/', ' ', $m[0]) : $out;
        };
        $is($guard(array("// 原文件在 {$home}backup-*", "\$f = '{$home}.ssh/id';", "\$c = \"cp {$home}a.sql .\";")), '[FAIL] host-abs-path count=3', 'paths under the home directory of root');
        $is($guard(array("// 见 /var/www{$home}a.php", '$f = "$root/core/a.php" . $webroot . "/b";', "\$u = 'https://example.com{$home}';", '// chroot/a')), '[PASS] host-abs-path count=0', 'other paths with root in them');

        // 4. 采集配置写库：SQLite 上真跑；PostgreSQL 和 MySQL 也用 SQLite 文件代跑，但先按真库的规矩挑错
        if (class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $got = $runChildPhp($dbBoot . <<<'PHP'
use App\Service\Collection\CollectionCategoryService as Cates;
class Wire extends PDO
{
    public static array $sent = array();
    private string $dialect;
    public function __construct(string $file, string $dialect)
    {
        parent::__construct("sqlite:$file", null, null, PdoDriver::connOptions('sqlite'));
        $this->dialect = $dialect;
    }
    public function prepare(string $query, array $options = array()): PDOStatement|false
    {
        self::$sent[] = $query;
        $bad = array('sqlite' => '/(?!)/', 'pgsql' => '/`|\bREPLACE\b/i', 'mysql' => '/"|\bON\s+CONFLICT\b/i')[$this->dialect];
        if (preg_match($bad, $query, $m)) throw new PDOException('syntax error at or near ' . $m[0]);
        return parent::prepare('sqlite' === $this->dialect ? $query : str_replace(' FOR UPDATE', '', $query), $options); // 行锁只有 SQLite 不认，不能替它去掉
    }
}
class WireDb extends PdoDriver
{
    public function __construct(private string $file, string $type) { parent::__construct(array('type' => $type, 'master' => array('name' => $file, 'tablepre' => 'nn_'))); }
    public function connect(): ?PDO { return $this->wlink ??= new Wire($this->file, $this->type); }
}
$out = array();
foreach (array('sqlite', 'pgsql', 'postgres', 'mysql') as $type) {
    App::set('db', $db = new WireDb("$site/$type.db", $type));
    $setConf(array('bind' => array('x' => 1))); // bind 只在配置里有，库里还没有
    $pdo = $db->connect();
    $pdo->exec("CREATE TABLE nn_kv (k TEXT PRIMARY KEY, v TEXT, expiry INTEGER NOT NULL DEFAULT 0); INSERT INTO nn_kv VALUES ('api', '{\"old\":\"旧源\"}', 99), ('other', '\"keep\"', 77)");
    $rows = static fn(): array => array_map(static fn(array $row): array => array_map('strval', $row), $pdo->query('SELECT k, v, expiry FROM nn_kv ORDER BY k')->fetchAll(PDO::FETCH_NUM));
    $memo =& kv_request_cache();
    $memo = Wire::$sent = array();
    $given = null;
    $saved = Cates::updateKvKeys(array('bind', 'api', 'api', "bad key'"), static function (array $current) use (&$given): array {
        $given = $current;
        return array('api' => $current['api'] + array('new' => "O'Neil \"采集\" \\ `x`"), 'bind' => array('y' => 2), 'other' => array('changed'));
    });
    $result = array('type' => $db->type, 'saved' => $saved, 'given' => $given, 'sent' => Wire::$sent, 'rows' => $rows(), 'conf' => array(App::get('conf')['api'] ?? null, App::get('conf')['bind']));
    $memo = array(); // 换一个请求再读
    $result['read back'] = array(kv_get('api'), kv_get('bind'), kv_get('other'));
    // 回调中止、第二项编码失败（第一项已经写进事务）、回调抛异常：都不留下改动，事务也要结束
    $before = $rows();
    $result['aborted'] = array(
        Cates::updateKvKeys(array('api'), static fn(array $current): ?array => null),
        Cates::updateKvKeys(array('api', 'bind'), static fn(array $current): array => array('api' => array('lost' => 1), 'bind' => array("\xB1"))),
        Cates::updateKvKeys(array('api'), static function (array $current): array { throw new RuntimeException('stop'); }),
        $rows() === $before, $pdo->inTransaction(),
    );
    unset($memo);
    $out[$type] = $result;
}
echo json_encode($out);
PHP, $site);
            $api = array('old' => '旧源', 'new' => "O'Neil \"采集\" \\ `x`");
            foreach (array('sqlite' => 'sqlite', 'pgsql' => 'pgsql', 'postgres' => 'pgsql', 'mysql' => 'mysql') as $name => $type) {
                $table = $type === 'mysql' ? '`nn_kv`' : '"nn_kv"';
                $want = array(
                    'type' => $type, 'saved' => true, 'given' => array('api' => array('old' => '旧源'), 'bind' => array('x' => 1)),
                    'sent' => array(
                        "SELECT k,v FROM {$table} WHERE k IN (?,?) ORDER BY k" . ($type === 'sqlite' ? '' : ' FOR UPDATE'),
                        $type === 'pgsql' ? "INSERT INTO {$table} (k, v, expiry) VALUES (?, ?, 0) ON CONFLICT (k) DO UPDATE SET v = EXCLUDED.v, expiry = 0" : "REPLACE INTO {$table} (k,v,expiry) VALUES (?,?,0)",
                    ),
                    'rows' => array(array('api', (string)json_encode($api, JSON_UNESCAPED_UNICODE), '0'), array('bind', '{"y":2}', '0'), array('other', '"keep"', '77')),
                    'conf' => array($api, array('y' => 2)), 'read back' => array($api, array('y' => 2), 'keep'),
                    'aborted' => array(false, false, false, true, false),
                );
                foreach ($want as $what => $value) $is($got[$name][$what], $value, "collection settings on {$name}, {$what}");
            }
        }
        // 这个文件里 MySQL 专有的写法只剩上面核对过的两处
        $strings = '';
        foreach (token_get_all((string)file_get_contents("{$root}/core/app/Service/Collection/CollectionCategoryService.php")) as $tok) {
            if (is_array($tok) && in_array($tok[0], array(T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE), true)) $strings .= $tok[1] . "\n";
        }
        $is(preg_match_all('/`|\bFOR UPDATE\b|\bREPLACE INTO\b|\bIGNORE\b|\bDUPLICATE KEY\b|\bGET_LOCK\b|\bSHARE MODE\b|\bBINARY\b|\bLIMIT\s*\d*[\'"]?\s*,/i', $strings, $m) ? $m[0] : array(), array('FOR UPDATE', 'REPLACE INTO'), 'MySQL syntax in CollectionCategoryService');

        // 5. 没写值的属性（<a href>）与写成空值的结果相同，也不触发 PHP 的弃用提示；旁边的危险属性照样去掉，正常的属性和正文保留
        $notices = array();
        set_error_handler(static function (int $no, string $msg) use (&$notices): bool { $notices[$msg] = true; return true; });
        try {
            for ($i = 0; $i < 300; $i++) {
                $tag = $r->pick(array('a', 'img', 'p', 'div', 'span', 'font', 'table', 'td'));
                $bare = $empty = '';
                for ($n = $r->range(1, 4); $n > 0; $n--) {
                    $name = $r->pick(array('href', 'src', 'style', 'width', 'height', 'size', 'border', 'class', 'face', 'color', 'alt', 'label', 'title', 'target', 'type', 'wmode', 'value', 'cellpadding', 'allowfullscreen', 'align', 'valign', 'name', 'onclick', 'onerror', 'data-x', 'srcdoc', 'formaction', 'HREF', 'OnLoad'));
                    $bare .= " {$name}";
                    $empty .= " {$name}=\"\"";
                }
                $clean = xn_html_safe("<{$tag}{$bare}>正文</{$tag}>");
                $is($clean, xn_html_safe("<{$tag}{$empty}>正文</{$tag}>"), "<{$tag}{$bare}> and the same attributes with empty values");
                propAssert(str_contains($clean, '正文') && !preg_match('/\s(?:on\w+|data-x|srcdoc|formaction)\b/i', $clean), "<{$tag}{$bare}> became {$clean}");
            }
            foreach (array(
                '<a href onclick="alert(1)" title="说明">正文</a>' => array('title="说明"', '正文</a>'),
                '<a target href="javascript:alert(1)">正文</a>' => array('正文</a>'),
                '<img alt src="/upload/a.jpg" onerror=alert(1)>' => array('src="/upload/a.jpg"'),
                '<p style onmouseover=alert(1) align="center">正文</p>' => array('align="center"', '正文</p>'),
            ) as $html => $keep) {
                $clean = xn_html_safe($html);
                propAssert(!preg_match('/\son\w+|alert|javascript/i', $clean), "{$html} became {$clean}");
                foreach ($keep as $part) propAssert(str_contains($clean, $part), "{$html} lost {$part}: {$clean}");
            }
        } finally {
            restore_error_handler();
        }
        $is(array_keys($notices), array(), 'PHP notices for attributes without a value');

        // 6. 服务器配置：放进网站目录的数据库、压缩包和编辑器备份，依赖目录，任意层级的隐藏目录，三份都拒绝；页面、图片和样式照常
        $confs = array();
        foreach (array('.htaccess.example', '.skills/deploy/nginx.conf.example', 'docker/nginx.conf') as $file) $confs[$file] = (string)preg_replace('/^\h*#.*$/m', '', (string)file_get_contents("{$root}/{$file}"));
        // nginx 的取舍顺序：精确匹配、带 ^~ 的最长前缀、按出现顺序的第一条正则、最长前缀；选中的块里还嵌着 location 的，再找一层
        $nginx = static function (string $conf, string $uri) use (&$nginx): bool {
            preg_match_all('/\blocation\s+(?:(=|~\*?|\^~)\s+)?(\S+)\s*(\{(?:[^{}]++|(?3))*\})/', $conf, $blocks, PREG_SET_ORDER);
            $exact = $prefix = $regex = null;
            foreach ($blocks as $loc) {
                if ($loc[1] === '=') $exact ??= $loc[2] === $uri ? $loc : null;
                elseif (str_starts_with($loc[1], '~')) $regex ??= preg_match('~' . $loc[2] . '~' . ($loc[1] === '~*' ? 'i' : ''), $uri) === 1 ? $loc : null;
                elseif (str_starts_with($uri, $loc[2]) && strlen($loc[2]) > strlen($prefix[2] ?? '')) $prefix = $loc;
            }
            $hit = $exact ?? (($prefix[1] ?? '') === '^~' ? $prefix : $regex ?? $prefix);
            if ($hit === null) return false;
            $body = substr($hit[3], 1, -1);
            return preg_match('/^\s*deny all;/', $body) === 1 || $nginx($body, $uri);
        };
        $apache = static function (string $conf, string $uri): bool {
            propAssert(preg_match('/^<FilesMatch "(.+)">$/m', $conf, $files) === 1 && preg_match_all('/^\h*RewriteRule (\S+) - \[F,L,NC\]$/m', $conf, $rules) > 3, '.htaccess.example has another layout, update this test');
            foreach ($rules[1] as $rule) if (preg_match('~' . $rule . '~i', ltrim($uri, '/')) === 1) return true;
            return preg_match('~' . $files[1] . '~', basename($uri)) === 1;
        };
        $lists = array();
        foreach ($confs as $file => $conf) {
            $refuses = $file === '.htaccess.example' ? $apache : $nginx;
            foreach (array('sql', 'sqlite', 'sqlite3', 'db', 'db3', 'sqlite-wal', 'sqlite3-shm', 'db-journal', 'bak', 'old', 'orig', 'save', 'swp', 'swo', 'log', 'env', 'tar', 'tgz', 'tar.gz', 'tar.bz2', 'tar.xz', 'sql.zst', 'zip', 'rar', '7z', 'php~', 'html~') as $ext) {
                foreach (array('', 'static/', 'template/default/') as $dir) {
                    $uri = "/{$dir}site." . ($r->bool() ? strtoupper($ext) : $ext);
                    propAssert($refuses($conf, $uri), "{$file} serves {$uri}");
                }
            }
            foreach (array('/vendor/autoload.php', '/Vendor/composer/installed.php', '/graphify-out/graph.html', '/.git/HEAD', '/template/niuniucms_template1/.git/config', '/static/.svn/entries', '/upload/.hidden/a.jpg',
                '/upload/2026/site.sqlite', '/upload/2026/site.DB-wal', '/upload/2026/site.tar.xz', '/upload/2026/a.php', '/core/config/config.php', '/data/config.php', '/runtime/log/a.php', '/tools/code_guard.php') as $uri) {
                propAssert($refuses($conf, $uri), "{$file} serves {$uri}");
            }
            foreach (array('/', '/index.php', '/admin.php', '/vod-1.html', '/vendors-1.html', '/graphify-outline.html', '/types-1_~2009_.html', '/static/js/app.js', '/static/js/vendor/a.js', '/static/css/db.css', '/static/img/logo.png', '/template/default/js/portal.js', '/upload/2026/a.jpg', '/robots.txt', '/favicon.ico') as $uri) {
                propAssert(!$refuses($conf, $uri), "{$file} refuses {$uri}");
            }
            $lists[$file] = preg_match('/\\\\\.\((bak\|old\|\S+?\\\\x7e)\)\$/', $conf, $m) === 1 ? $m[1] : "none in {$file}";
        }
        propAssert(count(array_unique($lists)) === 1, 'the three extension lists differ: ' . $json($lists));
    } finally {
        rmdir_recusive($site);
    }
});

// =========================================================================
// P103: 后台一键升级：原因码与说明、先回复再执行、状态文件、中断识别、备份、站长自己的文件、最低 PHP、迁移确认、修复安装、更新检查、升级前检查、首页与侧栏
// =========================================================================
runProperty('P103', 'One-click upgrade: reason codes and texts, early response, status file, interrupted runs, backups, owner files, PHP floor, migration and repair gates, update checks, environment checks, dashboard and menu', 1, static function (PropRng $r, int $t) use ($runChildPhp, $upgradeBoot) {
    $json = static fn($v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    $is = static function ($got, $want, string $what) use ($json): void {
        propAssert($got === $want, $what . ': got ' . $json($got) . ', expected ' . $json($want));
    };
    $cloud = \App\Service\System\CloudOpsService::class;
    $status = \App\Service\System\UpgradeStatusService::class;
    $deploy = \App\Service\System\UpgradeDeployService::class;
    $root = rtrim(APP_PATH, '/\\');

    // 1. 更新日志：只剩文字和换行，标签、属性、外链图片、脚本都不留
    $raw = '<h3 class="t">v1.0.6</h3><p style="x">修复 &amp; 优化<br>第二行<BR/>第三行</p><ul><li>甲</li><li><b onclick="x()">乙</b></li></ul><img class="ad" src="https://evil.example/t.gif" onerror="x()">'
        . '<script>alert(1)</script><style>p{}</style><table><tr><td>a</td><td>b</td></tr></table>' . "\r\n\r\n\r\n\r\n" . '<p>&lt;video&gt;&nbsp; 标签</p><script>x(';
    $is($cloud::plainUpdateLog($raw), "v1.0.6\n修复 & 优化\n第二行\n第三行\n甲\n乙\nab\n\n<video> 标签", 'plainUpdateLog()');
    $is($cloud::plainUpdateLog(str_repeat('更', 121), 120), str_repeat('更', 120) . '…', 'a log of 121 characters cut to 120');
    $is($cloud::plainUpdateLog(str_repeat('更', 120), 120), str_repeat('更', 120), 'a log of exactly 120 characters');
    for ($i = 0; $i < 40; $i++) {
        $words = array();
        $html = '';
        for ($k = $r->range(1, 8); $k > 0; $k--) {
            $tag = $r->pick(array('p', 'li', 'h2', 'div', 'span', 'a', 'b', 'td', 'font', 'iframe'));
            $words[] = 'w' . $r->range(100, 999);
            $html .= "<{$tag}" . $r->pick(array('', ' class="x"', " style='a'", ' onclick="y()"', ' href="https://evil.example/"', ' data-x=1')) . '>' . end($words)
                . $r->pick(array('', '<br>', '<img src="https://evil.example/x.png" class="y">', '<svg onload=y()></svg>', '<!-- c -->')) . "</{$tag}>";
        }
        $plain = $cloud::plainUpdateLog($html);
        preg_match_all('/w\d{3}/', $plain, $m);
        propAssert($m[0] === $words && strpbrk($plain, '<>="') === false, 'plainUpdateLog() keeps markup or loses text: ' . $json(array($html, $plain)));
    }

    // 2. 原因码：一个不多一个不少，每个都有自己的说明；说明里没有日志名和绝对路径
    $codes = array('config_unwritable', 'zip_ext_missing', 'sodium_missing', 'invalid_url', 'host_not_allowed', 'lock_busy', 'download_failed', 'sig_missing', 'sig_invalid', 'version_mismatch', 'already_latest', 'min_php_unsupported', 'zip_invalid',
        'migration_confirm_required', 'preflight_blocked', 'disk_insufficient', 'apply_rolled_back', 'migration_failed', 'version_write_failed', 'store_unconfigured', 'down_path_missing');
    $table = array_keys((new ReflectionClass($status))->getConstant('FAILURES'));
    propAssert(array_diff($codes, $table) === array() && array_diff($table, $codes) === array(), 'the reason codes are ' . $json($table));
    $texts = array_map(static fn(string $code): string => $status::failureText($code), $codes);
    propAssert(count(array_unique($texts)) === count($codes) && preg_grep('/^升级没有完成|upgrade_error/u', $texts) === array(), 'a reason code has no text of its own: ' . $json($texts));

    // 3. 可写性：环境检查和真正发布前的预检给出同样的结论
    $site = sys_get_temp_dir() . '/p103_' . getmypid() . '_' . bin2hex(random_bytes(4));
    foreach (array('codes', 'flow', 'check', 'env', 'cache', 'route', 'same/live/dir', 'same/pkg') as $dir) mkdir($site . '/' . $dir, 0755, true);
    try {
        file_put_contents($site . '/same/live/file', 'x');
        symlink($site . '/env', $site . '/same/live/link');
        foreach (array('dir/new.txt' => '', 'a/b/new.txt' => '', 'file' => '', 'dir' => '目标为同名目录', 'file/new.txt' => '父路径与现有文件冲突', 'link/new.txt' => '目标含符号链接', 'link' => '目标含符号链接') as $rel => $want) {
            $is($deploy::fileBlockReason($site . '/same/live', $rel), $want, "fileBlockReason({$rel})");
            rmdir_recusive($site . '/same/pkg');
            mkdir(dirname($site . '/same/pkg/' . $rel), 0755, true);
            file_put_contents($site . '/same/pkg/' . $rel, 'x');
            $res = $deploy::applyDirectory($site . '/same/pkg', $site . '/same/live');
            $is(array($res['ok'], $res['blocked'] ?? array()), array($want === '', $want === '' ? array() : array("{$rel}（{$want}）")), "a deployment of {$rel}");
        }
        foreach (array('../x', '/x', 'a//b', 'a/./b', 'C:/x', "a\0b", 'a./b', '') as $rel) propAssert($deploy::fileBlockReason($site . '/same/live', $rel) !== '', 'an illegal path passes: ' . $json($rel));
        $is(array($deploy::directoryBlockReason($site . '/same/live', ''), $deploy::directoryBlockReason($site . '/same/live', 'dir/not/there'), $deploy::directoryBlockReason($site . '/same/live', 'link'), $deploy::directoryBlockReason($site . '/same/live', 'file')),
            array('', '', '目标含符号链接', '父路径与现有文件冲突'), 'directoryBlockReason()');
        $is(array($deploy::diskState(null, 1), $deploy::diskState(99, 100), $deploy::diskState(100, 100)), array('unknown', 'fail', 'pass'), 'diskState()');

        if (function_exists('sodium_crypto_sign_keypair') && class_exists('ZipArchive')) {
            $boot = $upgradeBoot . <<<'PHP'
use App\Service\Admin\SystemMaintenanceService as Maintenance;
use App\Service\System\UpgradeStatusService as Status;
// 这几个函数在升级代码的命名空间里换成可控的：结果不受跑测试的是不是 root、机器剩多少空间影响。
// missing 假装没有的扩展类或函数，locked 假装不可写的目录，disk 剩余字节数，config=false 时写不了配置文件，store 商店 api.php 的响应，asked 问过商店几次
$usual = $fake = array('missing' => '', 'locked' => '', 'disk' => null, 'config' => true, 'store' => '', 'asked' => 0);
eval('namespace App\Service\System;' . <<<'CODE'
function class_exists($name, ...$more) { return $name !== $GLOBALS['fake']['missing'] && \class_exists($name, ...$more); }
function function_exists($name) { return $name !== $GLOBALS['fake']['missing'] && \function_exists($name); }
function is_writable($path) { $locked = $GLOBALS['fake']['locked']; return ($locked === '' || !str_starts_with($path . '/', $locked . '/')) && \is_writable($path); }
function disk_free_space($dir) { return $GLOBALS['fake']['disk'] ?? \disk_free_space($dir); }
function file_replace_var(...$args) { return $GLOBALS['fake']['config'] && \file_replace_var(...$args); }
function https_request($url, ...$more) { $GLOBALS['fake']['asked']++; return $GLOBALS['fake']['store']; }
CODE);
function kv_cache_get($key) { return null; }
function kv_cache_set($key, $value) { return true; }
$dir = $site . '/runtime/cache/';
$file = Status::statusFile($dir);
$put = static function (string $rel, string $body) use ($site): void {
    if (!is_dir(dirname($site . '/' . $rel))) mkdir(dirname($site . '/' . $rel), 0755, true);
    file_put_contents($site . '/' . $rel, $body);
};
// 重建当前版本为 1.0.5 的站点，升级一次，返回结果和站点现状。live 站点里另有的文件，pkg 升级包里另有的文件，ver 包内版本，says 商店公布的版本，min_php 包内声明，
// net / fake 改网络和环境，prepare 升级前执行，keep=true 沿用现有站点，options 传给 updateDown()
$up = static function (array $o = array()) use (&$net, &$fake, $usual, $kp, $site, $setConf, $dir, $file, $put): array {
    $o += array('live' => array(), 'pkg' => array(), 'ver' => '1.0.6', 'says' => null, 'min_php' => '', 'url' => 'https://store.invalid/x.zip', 'net' => array(), 'fake' => array(), 'conf' => array(), 'prepare' => null, 'keep' => false, 'options' => array());
    if (!$o['keep']) {
        foreach (array_diff(scandir($site), array('.', '..')) as $f) is_dir($site . '/' . $f) ? rmdir_recusive($site . '/' . $f) : unlink($site . '/' . $f);
        foreach (array('core/config', 'plugins', 'template', 'runtime/cache') as $d) mkdir($site . '/' . $d, 0755, true);
        $o['live'] += array('core/x.php' => 'old', 'secret_adm.php' => 'old', 'data/config.php' => "<?php\nreturn array(\n  'version' => '1.0.5',\n);\n");
    }
    foreach ($o['live'] as $f => $body) $put($f, $body);
    foreach (glob($site . '/runtime/log/*/upgrade_error.php') as $f) unlink($f);
    $zip = new ZipArchive();
    $zip->open($site . '/runtime/pkg.zip', ZipArchive::CREATE);
    $minPhp = $o['min_php'] === '' ? '' : "  'min_php' => '" . $o['min_php'] . "',\n";
    foreach ($o['pkg'] + array('admin.php' => 'new', 'core/x.php' => 'new', 'core/config/config.default.php' => "<?php\nreturn array(\n  'version' => '" . $o['ver'] . "',\n" . $minPhp . ");\n") as $f => $body) $zip->addFromString($f, $body);
    $zip->close();
    $body = $o['net']['body'] ?? (string)file_get_contents($site . '/runtime/pkg.zip');
    unlink($site . '/runtime/pkg.zip');
    $net = $o['net'] + array('body' => $body, 'seen' => array(), 'sig' => base64_encode(sodium_crypto_sign_detached('cms|upgrade|' . $o['ver'] . '|' . hash('sha256', $body), sodium_crypto_sign_secretkey($kp))));
    $fake = $o['fake'] + $usual;
    $setConf($o['conf'] + array('admin_entry' => 'secret_adm.php'));
    if ($o['prepare']) $o['prepare']();
    $ok = Cloud::updateDown($o['url'], $o['says'] ?? $o['ver'], $o['options']);
    $fake = $usual;
    clearstatcache();
    $backups = array();
    foreach (glob($site . '/runtime/backup/*') as $d) $backups[basename($d)] = (string)(json_decode((string)@file_get_contents($d . '/tx.json'), true)['status'] ?? '');
    return array('ok' => $ok, 'code' => Cloud::upgradeFailureCode(), 'blocked' => Cloud::upgradeBlockedPaths(), 'text' => $ok ? '' : Maintenance::upgradeFailure(Cloud::upgradeFinishError())['msg'], 'status' => Status::read($file),
        'x' => (string)@file_get_contents($site . '/core/x.php'), 'version' => is_file($site . '/data/config.php') ? (include $site . '/data/config.php')['version'] : '', 'downloads' => count($net['seen']),
        'left' => array_map('basename', glob($dir . 'upgrade_*')), 'backups' => $backups, 'log' => implode('', array_map('file_get_contents', glob($site . '/runtime/log/*/upgrade_error.php'))));
};
$migration = array('runtime/upgrade_sql.php' => "<?php\nfile_put_contents(APP_PATH . 'migrated.txt', (string)@file_get_contents(APP_PATH . 'runtime/cache/.cms_upgrade_status.php'));\n");

PHP;

            // 4. 每个失败出口都走一遍真实的 updateDown()
            $got = $runChildPhp($boot . <<<'PHP'
function cache_truncate() { return true; }
$audit = array();
function admin_audit_log($action, $detail = array()) { $GLOBALS['audit'][] = array($action, $detail); }
$other = null;
$wrong = base64_encode(sodium_crypto_sign_detached('cms|upgrade|1.0.6|' . str_repeat('0', 64), sodium_crypto_sign_secretkey($kp)));
$out = array(
    'config_unwritable' => $up(array('prepare' => static fn() => unlink($site . '/data/config.php'))),
    'zip_ext_missing' => $up(array('fake' => array('missing' => 'ZipArchive'))),
    'sodium_missing' => $up(array('fake' => array('missing' => 'sodium_crypto_sign_verify_detached'))),
    'store_unconfigured' => $up(array('conf' => array('cloud_api' => ''))),
    'invalid_url' => $up(array('url' => 'ftp://store.invalid/x.zip')),
    'host_not_allowed' => $up(array('url' => 'https://evil.invalid/x.zip')),
    'already_latest' => $up(array('ver' => '1.0.5')),
    'lock_busy' => $up(array('prepare' => static function () use (&$other, $dir) { $other = fopen($dir . '.cms_upgrade.lock', 'c'); flock($other, LOCK_EX); })),
    'download_failed' => $up(array('net' => array('fail' => array('error' => 'http_error', 'http_code' => 503)))),
    'sig_missing' => $up(array('net' => array('sig' => ''))),
    'sig_invalid' => $up(array('net' => array('sig' => $wrong))),
    'version_mismatch' => $up(array('ver' => '1.0.7', 'says' => '1.0.6')),
    'min_php_unsupported' => $up(array('min_php' => '99.1')),
    'zip_invalid' => $up(array('net' => array('body' => 'PK, but not a zip'))),
    'migration_confirm_required' => $up(array('pkg' => $migration)),
    'preflight_blocked' => $up(array('fake' => array('locked' => $site . '/core'))),
    'disk_insufficient' => $up(array('fake' => array('disk' => 10.0))),
    'apply_rolled_back' => $up(array('pkg' => array(str_repeat('z', 241) . '.txt' => 'x'))), // 临时文件名超长，写不出来
    'migration_failed' => $up(array('pkg' => array('runtime/upgrade_sql.php' => '<?php return false;'), 'options' => array('confirm_migration' => true))),
    'version_write_failed' => $up(array('fake' => array('config' => false))),
);
$out['conflict'] = $up(array('live' => array('blocked' => 'a file'), 'pkg' => array('blocked/a.txt' => 'x')));
$out['many conflicts'] = $up(array('live' => array('blocked' => 'a file'), 'pkg' => array_combine(array_map(static fn(int $i): string => "blocked/{$i}.txt", range(1, 23)), array_fill(0, 23, 'x'))));
$out['admin entry'] = $up(array('prepare' => static function () use ($site) { unlink($site . '/secret_adm.php'); symlink($site . '/core/x.php', $site . '/secret_adm.php'); }));
// 经过 SystemMaintenanceService：没有下载地址；失败记审计，带原因码
$setConf(array());
$out['down_path_missing'] = Maintenance::upgrade('1.0.6', $dir, array('down_path' => ''));
$out['audit'] = $audit;
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $site . '/codes');
            foreach (array_diff($codes, array('down_path_missing')) as $code) {
                $u = $got[$code];
                $is(array($u['ok'], $u['code'], $u['left']), array(false, $code, array()), "upgrade, {$code}: result, reason code, files left in runtime/cache");
                propAssert(str_contains($u['log'], "[{$code}]"), "upgrade, {$code}: not in the log: {$u['log']}");
                // 给人看的说明：不带绝对路径、后台入口名、日志原文，只有权限问题才让人去改属主
                propAssert(!preg_match('#' . preg_quote($site, '#') . '|secret_adm|update_down|ZipArchive error|\[' . $code . '\]#', $u['text'] . $json($u['blocked'])), "upgrade, {$code}: the text shows internals: {$u['text']}");
                $is(str_contains($u['text'], 'chown -R www:www') && str_contains($u['text'], '网站防篡改'), in_array($code, array('config_unwritable', 'preflight_blocked', 'apply_rolled_back'), true), "upgrade, {$code}: the text asks to fix permissions");
                if (in_array($code, array('migration_failed', 'version_write_failed'), true)) {
                    $is(array($u['x'], $u['version'], array_values($u['backups'])), array('new', '1.0.5', array('committed')), "upgrade, {$code}: core/x.php, version, backups");
                    propAssert(str_contains($u['text'], '把 runtime/backup/' . key($u['backups']) . '/files/ 里的内容复制回站点根目录'), "upgrade, {$code}: the text does not say where the old files are: {$u['text']}");
                } else {
                    $is(array($u['x'], $u['backups']), array('old', array()), "upgrade, {$code}: core/x.php, backups");
                    propAssert(str_starts_with($u['text'], explode('。', $status::failureText($code))[0]), "upgrade, {$code}: shown as {$u['text']}");
                }
                // 拿到锁之后的失败写进状态文件，页面靠它显示结果；拿锁之前的由提交的响应直接返回
                $early = in_array($code, array('config_unwritable', 'zip_ext_missing', 'sodium_missing', 'store_unconfigured', 'invalid_url', 'host_not_allowed', 'already_latest', 'lock_busy'), true);
                $is(array($u['status']['stage'] ?? '', $u['status']['reason_code'] ?? '', $u['status']['message'] ?? ''), $early ? array('', '', '') : array('failed', $code, $u['text']), "upgrade, {$code}: the status file");
                $is($u['downloads'], $early ? 0 : 1, "upgrade, {$code}: downloads");
            }
            propAssert(str_starts_with($got['lock_busy']['text'], '已有升级正在后台进行') && str_contains($got['already_latest']['text'], '同版本修复安装'), 'the texts for a busy lock and for the same version: ' . $got['lock_busy']['text'] . $got['already_latest']['text']);
            propAssert(str_contains($got['download_failed']['text'], 'HTTP 503') && str_contains($got['min_php_unsupported']['text'], '需要 PHP 99.1 或更高，当前是 ' . PHP_VERSION), 'the texts leave out the details: ' . $got['download_failed']['text'] . $got['min_php_unsupported']['text']);
            $blocked = $got['preflight_blocked'];
            propAssert(in_array('core/x.php（文件及父目录不可写）', $blocked['blocked'], true) && $blocked['status']['blocked'] === $blocked['blocked'] && str_contains($blocked['text'], '· core/x.php（文件及父目录不可写）'), 'the paths that cannot be written are not listed: ' . $json($blocked));
            $is(array($got['conflict']['code'], $got['conflict']['blocked'], str_contains($got['conflict']['text'], 'chown')), array('preflight_blocked', array('blocked/a.txt（父路径与现有文件冲突）'), false), 'a path conflict, which no chown can fix');
            propAssert(count($got['many conflicts']['blocked']) === 20 && str_contains($got['many conflicts']['text'], '（共 23 处，只列出前 20 处）') && substr_count($got['many conflicts']['text'], "\n· ") === 20, '23 conflicts are shown as: ' . $got['many conflicts']['text']);
            $is(array($got['admin entry']['code'], $got['admin entry']['blocked']), array('preflight_blocked', array('后台入口文件（目标含符号链接）')), 'a renamed admin entry that cannot be replaced');
            $is(array($got['down_path_missing']['success'], $got['down_path_missing']['reason_code'], $got['audit']), array(false, 'down_path_missing', array(array('system_upgrade_failed', array('requested_version' => '1.0.6', 'reason_code' => 'down_path_missing')))), 'a store without a package: result, reason code, audit');

            // 5. 先回复再执行、状态文件、站长自己的文件、迁移确认、修复安装、最低 PHP、中断识别与备份
            $got = $runChildPhp($boot . <<<'PHP'
function cache_truncate() { return true; }
$out = $calls = array();
$peek = static function () use ($file): array { $s = Status::read($file); return array($s['stage'] ?? '', $s['reason_code'] ?? '', $s['target_version'] ?? '', $s['applied_version'] ?? '', ($s['pid'] ?? 0) === getmypid(), ($s['started_at'] ?? 0) > 0 && ($s['updated_at'] ?? 0) >= $s['started_at']); };
$locked = static function () use (&$calls, &$net, $dir, $peek): void { $calls[] = array(Status::running($dir), count($net['seen']), $peek()); };

// 一次完整的升级。缓存目录里有上次崩溃留下的包和解压目录，还有不归升级管的文件
$own = array('robots.txt' => 'pkg', 'favicon.ico' => 'pkg', 'static/logo.png' => 'pkg', 'template/default/a.html' => 'pkg');
$out['full'] = $up(array(
    'live' => array('robots.txt' => 'mine', 'static/logo.png' => 'mine', 'template/default/a.html' => 'mine', 'runtime/cache/upgrade_1.0.6_1_ab.zip' => 'x', 'runtime/cache/upgrade_1.0.6_1_ab.zip.0f.part' => 'x', 'runtime/cache/upgrade_tmp_1.0.6_1_ab/core/x.php' => 'x', 'runtime/cache/theme_a.zip' => 'x'),
    'pkg' => $own + $migration, 'options' => array('confirm_migration' => true, 'on_locked' => $locked),
    'net' => array('during' => static function () use (&$out, $peek, $dir) { $out['downloading'] = array($peek(), array_map('basename', glob($dir . '*'))); }),
));
$out['calls'] = $calls;
$out['files'] = array_map(static fn(string $f): string => file_get_contents($site . '/' . $f), array_keys($own));
$out['migrating'] = json_decode(explode("\n", file_get_contents($site . '/migrated.txt'))[1], true)['stage'];
$out['raw'] = explode("\n", file_get_contents($file));
$out['done'] = array($peek(), Status::running($dir), Status::overview($dir, $site));
$out['no own files'] = $up(array('pkg' => $own));
$out['no own files, after'] = array_map(static fn(string $f): string => file_get_contents($site . '/' . $f), array_keys($own));

// 状态文件写不了时查不到进度：不提前回复，升级照常做完
$calls = array();
$out['no status'] = $up(array('options' => array('on_locked' => $locked, 'status_file' => $site . '/nope/status.php')));
$out['no status calls'] = count($calls);
$out['custom status'] = $up(array('options' => array('status_file' => $site . '/data/up.php')));
$out['custom status file'] = Status::read($site . '/data/up.php')['stage'] ?? '';

// 迁移要先确认；同版本要声明是修复安装，修复安装不执行也不留下迁移脚本
$calls = array();
$ran = static fn(): array => array(is_file($site . '/migrated.txt'), is_file($site . '/runtime/upgrade_sql.php'));
$out['unconfirmed'] = array($up(array('pkg' => $migration)), $ran());
$out['confirmed'] = array($up(array('pkg' => $migration, 'options' => array('confirm_migration' => true))), $ran());
$out['same version'] = array($up(array('ver' => '1.0.5', 'pkg' => $migration, 'options' => array('confirm_migration' => true, 'on_locked' => $locked))), $ran());
$out['older version'] = array($up(array('ver' => '1.0.4', 'options' => array('on_locked' => $locked))), $ran());
$out['refused before the lock'] = count($calls);
$out['repair'] = array($up(array('ver' => '1.0.5', 'pkg' => $migration, 'options' => array('repair' => true))), $ran());
$out['repair with another version'] = array($up(array('pkg' => $migration, 'options' => array('repair' => true, 'confirm_migration' => true))), $ran());

// 包内声明的最低 PHP
foreach (array('' => 'not set', PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION => 'met', PHP_VERSION => 'exact', PHP_MAJOR_VERSION . '.' . (PHP_MINOR_VERSION + 1) => 'too new', 'abc' => 'not a version') as $min => $name) $out['php'][$name] = $up(array('min_php' => (string)$min))['ok'];

// 中断：备份停在 applying，锁又空着
$tx = static fn(string $id, string $status, int $ago): array => array("runtime/backup/upgrade_tx_{$id}/tx.json" => json_encode(array('status' => $status, 'time' => time() - $ago)), "runtime/backup/upgrade_tx_{$id}/files/core/x.php" => 'the only old copy ' . $id);
$look = static function () use ($dir, $site): array { $o = Status::overview($dir, $site); return array($o['running'], $o['lock'], array_column($o['interrupted'], 'id'), implode("\n", $o['recovery'])); };
$halfway = static fn(string $stage): array => array('runtime/cache/.cms_upgrade_status.php' => "<?php exit;?>\n" . json_encode(array('stage' => $stage, 'message' => 'x', 'target_version' => '1.0.6', 'started_at' => 5, 'updated_at' => 6)));
$up();
foreach ($halfway('applying') + $tx('2_b', 'applying', 50) + $tx('1_a', 'applying', 90) + $tx('0_z', 'committed', 200) as $f => $body) $put($f, $body);
foreach (glob($site . '/runtime/backup/*') as $d) if (!preg_match('/_[abz]$/', $d)) rmdir_recusive($d);
$out['interrupted'] = $look();
$out['interrupted, lock busy'] = (static function () use ($dir, $look): array { $fp = fopen($dir . '.cms_upgrade.lock', 'c'); flock($fp, LOCK_EX); $seen = $look(); fclose($fp); return $seen; })();
foreach (array('downloading', 'applying', 'migrating', 'finalizing') as $stage) { $put(key($halfway($stage)), current($halfway($stage))); $o = Status::overview($dir, $site); $out['died'][$stage] = array($o['died'], $o['stage'], $o['running'], $o['message']); }
// 重新升级，这次迁移失败：要退回旧版本得先放第二次的备份，再放最早那次的；两份中断备份原样保留
$out['again'] = $up(array('keep' => true, 'live' => array('core/x.php' => 'half new'), 'pkg' => array('runtime/upgrade_sql.php' => '<?php return false;'), 'options' => array('confirm_migration' => true)));
$out['after again'] = $look();
$out['once more'] = $up(array('keep' => true));
foreach (array('1_a', '2_b') as $id) $out['kept'][$id] = array(json_decode(file_get_contents($site . "/runtime/backup/upgrade_tx_{$id}/tx.json"), true)['status'], file_get_contents($site . "/runtime/backup/upgrade_tx_{$id}/files/core/x.php"));

// 清编译缓存不碰状态文件和锁；读状态不认链接、残缺内容和不认识的阶段
$put('runtime/cache/core_x.php', '<?php');
App\Service\System\AddonService::clearTmpDir($dir);
$out['cleared'] = array(is_file($dir . 'core_x.php'), is_file($file), is_file($dir . '.cms_upgrade.lock'));
foreach (array('<?php exit;?>', "<?php exit;?>\n{", "<?php exit;?>\n{\"stage\":\"nope\"}", "<?php exit;?>\n[]") as $body) { file_put_contents($file, $body); $out['unreadable'][] = Status::read($file); }
unlink($file);
symlink($site . '/data/config.php', $file);
$out['link'] = array(Status::write($file, array('stage' => 'done')), Status::read($file), str_contains(file_get_contents($site . '/data/config.php'), 'version'));
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $site . '/flow');
            $full = $got['full'];
            $is(array($full['ok'], $full['code'], $full['x'], $full['version'], $full['left'], array_values($full['backups']), $full['log']), array(true, '', 'new', '1.0.6', array(), array('committed'), ''), 'a full upgrade: result, reason code, core/x.php, version, leftovers, backups, log');
            $is($got['calls'], array(array(true, 0, array('starting', '', '1.0.6', '', true, true))), 'on_locked: called once, with the lock held, nothing downloaded and the status written');
            $is($got['downloading'], array(array('downloading', '', '1.0.6', '', true, true), array('theme_a.zip')), 'during the download: status, and leftovers of a crashed run are gone while other files stay');
            $is($got['migrating'], 'migrating', 'the stage while the migration runs');
            $is(array($got['raw'][0], count($got['raw']), json_decode($got['raw'][1], true)['applied_version']), array('<?php exit;?>', 2, '1.0.6'), 'the layout of the status file');
            $is(array($got['done'][0], $got['done'][1], $got['done'][2]['stage'], $got['done'][2]['percent'], $got['done'][2]['interrupted'], $got['done'][2]['lock']), array(array('done', '', '1.0.6', '1.0.6', true, true), false, 'done', 100, array(), 'free'), 'after the upgrade: status, lock, overview');
            $is($got['files'], array('mine', 'pkg', 'mine', 'pkg'), 'robots.txt, favicon.ico, static/logo.png, template/default/a.html: files of the owner stay, a missing one is released, the default theme is replaced');
            $is(array($got['no own files']['ok'], $got['no own files, after']), array(true, array('pkg', 'pkg', 'pkg', 'pkg')), 'a site without these files gets all of them');
            $is(array($got['no status']['ok'], $got['no status']['x'], $got['no status calls'], $got['no status']['status']), array(true, 'new', 0, array()), 'an upgrade whose status file cannot be written');
            $is(array($got['custom status']['ok'], $got['custom status file'], $got['custom status']['status']), array(true, 'done', array()), 'the status_file option');
            $gate = static fn(array $case): array => array($case[0]['ok'], $case[0]['code'], $case[0]['x'], $case[0]['downloads'], $case[1]);
            $is($gate($got['unconfirmed']), array(false, 'migration_confirm_required', 'old', 1, array(false, false)), 'a migration nobody confirmed: result, code, core/x.php, downloads, [migrated, script left]');
            $is($gate($got['confirmed']), array(true, '', 'new', 1, array(true, false)), 'a confirmed migration');
            $is($gate($got['same version']), array(false, 'already_latest', 'old', 0, array(false, false)), 'the same version without repair');
            $is($gate($got['older version']), array(false, 'already_latest', 'old', 0, array(false, false)), 'an older version');
            $is($got['refused before the lock'], 0, 'on_locked must not run for a request that is refused right away');
            $is($gate($got['repair']), array(true, '', 'new', 1, array(false, false)), 'a repair with the same version: the migration is skipped');
            $is(array($got['repair'][0]['version'], $got['repair'][0]['status']['repair']), array('1.0.5', true), 'a repair: version, status');
            $is($gate($got['repair with another version']), array(false, 'version_mismatch', 'old', 0, array(false, false)), 'a repair with another version');
            $is($got['php'], array('not set' => true, 'met' => true, 'exact' => true, 'too new' => false, 'not a version' => true), 'min_php in the package');
            $ids = array('upgrade_tx_2_b', 'upgrade_tx_1_a');
            $is(array_slice($got['interrupted'], 0, 3), array(false, 'free', $ids), 'interrupted upgrades: running, lock, backups from new to old');
            propAssert(preg_match('#依次把 runtime/backup/upgrade_tx_2_b/files/、runtime/backup/upgrade_tx_1_a/files/ 里的内容复制回站点根目录#', $got['interrupted'][3]) === 1 && str_contains($got['interrupted'][3], '重新升级一次'), 'the recovery steps: ' . $got['interrupted'][3]);
            $is($got['interrupted, lock busy'], array(true, 'busy', array(), ''), 'while an upgrade runs its own backup is not an interruption');
            foreach (array('downloading' => '站点文件没有改动', 'applying' => '可能有一部分程序文件已经替换', 'migrating' => '数据库迁移没有完成', 'finalizing' => '版本号还没有写入') as $stage => $text) {
                $is(array_slice($got['died'][$stage], 0, 3), array(true, 'failed', false), "a run that died while {$stage}");
                propAssert(str_contains($got['died'][$stage][3], $text), "a run that died while {$stage}: {$got['died'][$stage][3]}");
            }
            $new = array_values(array_diff(array_keys($got['again']['backups']), array('upgrade_tx_0_z', 'upgrade_tx_1_a', 'upgrade_tx_2_b')));
            $is(array($got['again']['code'], count($new), $got['after again'][2]), array('migration_failed', 1, array()), 'a second attempt that fails in the migration: code, new backups, interruptions still shown');
            propAssert(str_contains($got['again']['text'], "依次把 runtime/backup/{$new[0]}/files/、runtime/backup/upgrade_tx_2_b/files/、runtime/backup/upgrade_tx_1_a/files/ 里的内容复制回站点根目录"), 'going back to the old version needs every backup, the first one last: ' . $got['again']['text']);
            $is(array($got['once more']['ok'], count($got['once more']['backups']), array_count_values($got['once more']['backups'])), array(true, 3, array('applying' => 2, 'committed' => 1)), 'after a successful upgrade: result, backups, their states');
            $is($got['kept'], array('1_a' => array('applying', 'the only old copy 1_a'), '2_b' => array('applying', 'the only old copy 2_b')), 'the backups of interrupted upgrades');
            $is($got['cleared'], array(false, true, true), 'clearTmpDir(): compiled file, status file, lock file');
            $is($got['unreadable'], array(array(), array(), array(), array()), 'broken status files');
            $is($got['link'], array(false, array(), true), 'a status file that is a symlink');

            // 6. 检查更新：结果单独存放，不动采集和海报共用的 code 缓存；商店连不上时保留已知的版本
            $got = $runChildPhp($boot . <<<'PHP'
$store = array('cloud_version' => '1.0.6', 'update_log' => '<p>修复<b class="x">一</b></p><p>二</p>', 'down_path' => '/?api=cms', 'cms_sha256' => str_repeat('a', 64), 'cms_size' => 5 * 1048576, 'cms_sig' => 's',
    'cms_release_level' => 'security', 'cms_min_php' => '8.1.0', 'cms_has_db_migration' => true, 'cms_published_at' => 1767225600);
$ask = static function (?array $answer, bool $force = false) use (&$fake, &$ttl): array {
    $fake['store'] = null === $answer ? false : json_encode($answer);
    $fake['asked'] = 0;
    $info = Cloud::checkUpdate($force);
    return array($info, $fake['asked'], $ttl['cms_update_info'] ?? null);
};
$setConf(array());
$view = static fn(string $version = '1.0.5'): array => Cloud::updateView(Cloud::updateInfo(), $version);
$out['never'] = array(Cloud::updateInfo(), $view());
$cache['code'] = json_encode(array('cloud_version' => '1.0.6', 'list' => array('shared')));
$out['from the shared cache'] = $view();
$out['first'] = $ask($store);
$out['views'] = array('1.0.5' => $view('1.0.5'), '1.0.6' => $view('1.0.6'), '1.0.10' => $view('1.0.10'));
$out['again'] = $ask($store);
$out['forced'] = $ask(array('cloud_version' => '1.0.7') + $store, true);
$cache['cms_update_info']['checked_at'] = time() - 21601;
$out['expired'] = $ask($store);
$out['down'] = $ask(null, true);
$out['down view'] = $view();
$out['down again'] = $ask($store);
$cache['cms_update_info']['checked_at'] = time() - 601;
$out['down, later'] = $ask($store);
$empty = array('update_log' => '', 'down_path' => '/?api=cms', 'cms_sha256' => '', 'cms_size' => 0, 'cms_sig' => '', 'cms_release_level' => null, 'cms_min_php' => null, 'cms_has_db_migration' => null, 'cms_published_at' => null);
$out['no package'] = array($ask($empty, true)[0], $view());
$bad = array('cloud_version' => '1.0.9"><script>x()</script>', 'update_log' => array('x'), 'down_path' => 5, 'cms_sha256' => 'zz', 'cms_size' => -3, 'cms_release_level' => 'huge', 'cms_min_php' => '8; rm', 'cms_has_db_migration' => 'yes', 'cms_published_at' => 'soon');
$out['malformed'] = $ask($bad, true)[0];
$out['shared'] = $cache['code'];

// cloudVersionFresh()：拿到新数据才覆写 code，连不上时原样留着
$before = $cache['cms_update_info'];
$fresh = static function ($answer) use (&$fake, &$cache): array { $fake['store'] = $answer; $fake['asked'] = 0; return array(Cloud::cloudVersionFresh(), $cache['code'] ?? null, $fake['asked']); };
$out['fresh'] = array('down' => $fresh(false), 'not json' => $fresh('<html>'), 'no package' => $fresh(json_encode($empty)), 'newer' => $fresh(json_encode(array('cloud_version' => '1.0.8'))));
$out['fresh ttl'] = $ttl['code'];
$out['untouched'] = $cache['cms_update_info'] === $before;
unset($cache['code']);
$out['fresh']['down, nothing cached'] = $fresh(false);
$setConf(array('cloud_api' => ''));
$out['no store'] = array(Cloud::cloudVersionFresh(), $view()['note'], $view()['stale']);
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
PHP, $site . '/check');
            $none = array('cloud_version' => '', 'update_log_plain' => '', 'cms_size' => 0, 'cms_sha256' => '', 'cms_release_level' => null, 'cms_min_php' => null, 'cms_has_db_migration' => null, 'cms_published_at' => null);
            $is($got['never'][0], array('checked_at' => 0, 'ok' => false) + $none + array('down_path' => ''), 'updateInfo() before the first check');
            $is(array($got['never'][1]['state'], $got['never'][1]['title'], $got['never'][1]['stale'], $got['never'][1]['checked']), array('unknown', '尚未检查更新', true, '从未'), 'the view before the first check');
            $is(array($got['from the shared cache']['title'], $got['from the shared cache']['stale']), array('发现新版本 v1.0.6', true), 'the view taken from the shared cache');
            list($info, $asked, $ttl) = $got['first'];
            propAssert(abs(time() - $info['checked_at']) < 30, 'checked_at is ' . $info['checked_at']);
            unset($info['checked_at']);
            $is(array($info, $asked, $ttl), array(array('ok' => true, 'cloud_version' => '1.0.6', 'update_log_plain' => "修复一\n二", 'cms_size' => 5242880, 'cms_sha256' => str_repeat('a', 64), 'cms_release_level' => 'security', 'cms_min_php' => '8.1.0', 'cms_has_db_migration' => true, 'cms_published_at' => 1767225600, 'down_path' => '/?api=cms'), 1, 21600), 'the first check: info, requests, lifetime');
            $is(array_column($got['views'], 'title'), array('发现新版本 v1.0.6', '当前已是最新版本', '当前已是最新版本'), 'the titles for an older, the same and a newer site');
            $view = $got['views']['1.0.5'];
            $is(array($view['level'], $view['min_php'], $view['size'], $view['migration'], $view['stale'], $view['summary'], $view['note']), array('安全更新', '8.1.0', '5.00M', '有，升级前需要备份数据库', false, "修复一\n二", ''), 'the package details');
            $is(array($got['again'][1], $got['forced'][1], $got['forced'][0]['cloud_version'], $got['expired'][1]), array(0, 1, '1.0.7', 1), 'requests: result still valid, forced check and its version, result expired');
            $is(array($got['down'][0]['ok'], $got['down'][0]['cloud_version'], $got['down'][2], $got['down view']['title'], $got['down view']['note']), array(false, '1.0.6', 600, '发现新版本 v1.0.6', '商店暂时连不上，显示的是之前查到的结果。'), 'the store is down: ok, version kept, lifetime, title, note');
            $is(array($got['down again'][1], $got['down, later'][1], $got['down, later'][0]['ok']), array(0, 1, true), 'after a failure: requests within ten minutes, requests later, result');
            $is(array($got['no package'][0]['ok'], $got['no package'][0]['cloud_version'], $got['no package'][1]['title'], $got['no package'][1]['note']), array(true, '', '当前已是最新版本', '商店目前没有可用的升级包。'), 'a store without a verified package leaves cloud_version out');
            unset($got['malformed']['checked_at'], $got['malformed']['ok']);
            $is($got['malformed'], $none + array('down_path' => ''), 'malformed fields count as missing');
            $old = $json(array('cloud_version' => '1.0.6', 'list' => array('shared')));
            $is($got['shared'], $old, 'the shared cache after all these checks');
            $noPackage = $got['fresh']['no package'];
            $is(array($got['fresh']['down'], $got['fresh']['not json'], $noPackage[0], $got['fresh']['newer'], $got['fresh']['down, nothing cached'], $got['fresh ttl'], $got['untouched']),
                array(array('1.0.6', $old, 1), array('1.0.6', $old, 1), null, array('1.0.8', '{"cloud_version":"1.0.8"}', 1), array(null, null, 1), 600, true), 'cloudVersionFresh(): store down, not JSON, no package, newer version, nothing cached, lifetime, cms_update_info untouched');
            $is($got['no store'], array(null, '没有配置商店地址（cloud_api），无法检查更新。', false), 'a site without a store');

            // 7. 升级前检查：查不到的如实显示未检测；Docker 只认镜像里写明的标记
            $got = $runChildPhp($boot . <<<'PHP'
foreach (array('core/config/config.php' => '<?php return array();', 'data/config.php' => '<?php return array();', 'secret_adm.php' => 'x', 'core/app/a.php' => 'x', 'core/vendor/a.php' => 'x', 'upload/a' => 'x', 'runtime/cache/a' => 'x', 'runtime/log/deep/a' => 'x', '.git/a' => 'x', 'node_modules/a' => 'x', 'plugins/p/a' => 'x') as $f => $body) $put($f, $body);
$check = static function (array $change = array(), array $info = array()) use (&$fake, $usual): array {
    $fake = $change + $usual;
    $rows = Status::environment($GLOBALS['conf'], $info + Cloud::updateInfo());
    $fake = $usual;
    return array_combine(array_column($rows, 'key'), array_map(static fn(array $row): array => array($row['state'], $row['detail'], $row['items']), $rows));
};
$setConf(array('admin_entry' => 'secret_adm.php'));
$out = array('good' => $check(array('disk' => 1e12)), 'scan' => Status::scanDirectories($site), 'few' => Status::scanDirectories($site, 2));
$out['locked'] = $check(array('locked' => $site . '/core/app'));
$out['all locked'] = $check(array('locked' => rtrim($site, '/')));
$out['no sodium'] = $check(array('missing' => 'sodium_crypto_sign_verify_detached'))['ext'];
$out['no zip'] = $check(array('missing' => 'ZipArchive'))['ext'];
$out['php'] = array($check(array(), array('cms_min_php' => '99.1'))['php'], $check(array(), array('cms_min_php' => PHP_VERSION))['php'][0]);
$out['disk'] = array('full' => $check(array('disk' => 1048576.0))['disk'], 'enough' => $check(array('disk' => 200 * 1048576.0))['disk'][0], 'big package' => $check(array('disk' => 200 * 1048576.0), array('cms_size' => 20 * 1048576))['disk'][0],
    'no function' => $check(array('missing' => 'disk_free_space'))['disk'], 'no answer' => $check(array('disk' => false))['disk'][0]);
putenv('NNCMS_DEPLOY=docker');
$out['docker'] = array(Status::dockerDeploy(), $check()['deploy']);
putenv('NNCMS_DEPLOY=bare');
$out['other marker'] = Status::dockerDeploy();
putenv('NNCMS_DEPLOY');
$out['no marker'] = Status::dockerDeploy();
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $site . '/env');
            $is(array_map(static fn(array $row): string => $row[0], $got['good']), array('php' => 'pass', 'ext' => 'pass', 'write' => 'pass', 'disk' => 'pass', 'deploy' => 'pass'), 'the environment of a healthy site');
            // 站点根、core、core/app、core/config、plugins、plugins/p、runtime；运行数据、站长数据、点目录和依赖目录不查
            $is($got['scan'], array('dirs' => 7, 'blocked' => array(), 'complete' => true), 'scanDirectories()');
            $is(array($got['few']['dirs'], $got['few']['complete']), array(2, false), 'scanDirectories() with too many directories');
            $is(array($got['locked']['write'][0], $got['locked']['write'][2]), array('fail', array('core/app/（目录不可写）')), 'a directory that cannot be written');
            propAssert(str_contains($got['locked']['write'][1], 'chown -R www:www') && !str_contains($json($got), $site) && !str_contains($json($got), 'secret_adm'), 'the environment table gives no advice, or shows an absolute path or the admin entry: ' . $json($got['all locked']['write']));
            propAssert(array_diff(array('data/config.php（站点配置文件不存在或不可写）', '后台入口文件（文件及父目录不可写）', 'runtime/backup/（目录不可写）', '站点根目录（目录不可写）'), $got['all locked']['write'][2]) === array(), 'config, admin entry or backup directory are not checked: ' . $json($got['all locked']['write'][2]));
            propAssert($got['no sodium'][0] === 'fail' && str_contains($got['no sodium'][1], 'sodium') && $got['no zip'][0] === 'fail' && str_contains($got['no zip'][1], 'zip'), 'missing extensions: ' . $json(array($got['no sodium'], $got['no zip'])));
            propAssert($got['php'][0][0] === 'fail' && str_contains($got['php'][0][1], '99.1') && $got['php'][1] === 'pass', 'the PHP version check: ' . $json($got['php']));
            $is(array($got['disk']['full'][0], $got['disk']['enough'], $got['disk']['big package'], $got['disk']['no function'][0], $got['disk']['no answer']), array('fail', 'pass', 'fail', 'unknown', 'unknown'), 'disk space: 1 MB, 200 MB, 200 MB for a 20 MB package, disk_free_space() disabled, no answer');
            propAssert(str_starts_with($got['disk']['no function'][1], '未检测'), 'an unknown disk state is shown as ' . $got['disk']['no function'][1]);
            $is(array($got['docker'], $got['other marker'], $got['no marker']), array(array(true, array('fail', '当前为 Docker 镜像部署，核心目录只读，请通过重建/拉取新镜像升级', array())), false, false), 'the Docker marker');

            // 8. 路由：先回复再执行、没有 fastcgi_finish_request 时等结果、状态与检查接口、权限与令牌、Docker 部署
            $route = $boot . <<<'PHP'
foreach (array('core/func/security.php', 'core/func/url.php', 'core/func/param.php', 'core/func/form.php', 'core/lib/encrypt.php') as $f) require_once $root . '/' . $f;
define('IN_ADMIN', true);
define('ADMIN_PATH', $root . '/core/admin/');
function cache_truncate() { $GLOBALS['cache'] = array(); return true; }
function group_access($gid, $access) { return true; }
function user_read($uid) { return array('uid' => $uid, 'gid' => 1, 'password' => 'p'); }
function _include($file) { file_put_contents($GLOBALS['site'] . '/blank.html', ''); return str_ends_with($file, '/set_upgrade.html') ? $GLOBALS['site'] . '/page.html' : $GLOBALS['site'] . '/blank.html'; }
$_SESSION = array();
$_SERVER = array('HTTP_HOST' => 'site.example.com', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'lang' => include $root . '/core/lang/zh_cn.php') + $_SERVER;
$up(array('says' => '0.0.1', 'pkg' => array('robots.txt' => 'pkg'))); // 只为搭好站点和升级包，不会真的升级
$setConf($base = array('admin_entry' => 'secret_adm.php', 'path' => './', 'sitename' => 's', 'url_rewrite_on' => 0));
App::set('time', time());
require $root . '/core/admin/admin.func.php';
list($uid, $gid, $version, $cloud_version, $method, $request) = array(1, 1, '1.0.5', '1.0.6', 'GET', array());
$fake['store'] = json_encode(array('cloud_version' => '1.0.6', 'update_log' => '<p>x</p>', 'down_path' => '/?api=cms'));
$send = static function (string $method, array $request) use ($root): void {
    extract($GLOBALS, EXTR_SKIP);
    $_REQUEST = $request + array('0' => 'set', '1' => 'upgrade');
    include $root . '/core/admin/route/set.php';
};
$token = static fn(): array => array('type' => '1', 'safe_token' => bull_token_set(1, 'admin_set_upgrade'));

PHP;
            $request = static function (string $code) use ($runChildPhp, $route, $site): array {
                $answer = $runChildPhp($route . $code, $site . '/route');
                clearstatcache();
                return array($answer, (string)file_get_contents($site . '/route/core/x.php'), json_decode(explode("\n", (string)@file_get_contents($site . '/route/runtime/cache/.cms_upgrade_status.php'))[1] ?? 'null', true)['stage'] ?? '');
            };
            // 回复发出时还没有开始下载；之后不再输出任何内容（否则子进程的输出不是一段合法的 JSON）
            $fpm = "function fastcgi_finish_request(): bool { file_put_contents(\$GLOBALS['site'] . '/answered', json_encode(array(count(\$GLOBALS['net']['seen']), ob_get_level()))); return true; }\nob_start(); ob_start(); echo 'noise';\n";
            list($answer, $x, $stage) = $request($fpm . "\$send('POST', \$token());");
            $is(array($answer['code'], $answer['started'], $x, $stage, json_decode((string)file_get_contents($site . '/route/answered'), true)), array(0, true, 'new', 'done', array(0, 0)), 'POST under php-fpm: code, started, core/x.php, stage, [downloads, output buffers] when the answer was sent');
            propAssert(preg_match('/[?&]0=set&1=upgrade&op=status$/', $answer['status_url']) === 1, 'the status address is ' . $answer['status_url']);
            $after = "register_shutdown_function(static function () { file_put_contents(\$GLOBALS['site'] . '/after', Cloud::updateView(Cloud::updateInfo(), '1.0.6')['title']); });\n";
            list($answer, $x, $stage) = $request($after . "\$send('POST', \$token());");
            $is(array($answer['code'], $answer['message'], isset($answer['started']), $x, $stage), array(0, '更新版本成功', false, 'new', 'done'), 'POST without fastcgi_finish_request(): code, message, started, core/x.php, stage');
            $is((string)file_get_contents($site . '/route/after'), '当前已是最新版本', 'the upgrade clears the caches, the page opened next says');
            foreach (array( // 名称 => array(请求, 期望的原因码)；都在回复浏览器之前就有结果
                'a repair of another version' => array("\$send('POST', \$token() + array('repair' => '1'));", 'version_mismatch'),
                'no new version' => array("\$fake['store'] = json_encode(array('cloud_version' => '1.0.5', 'down_path' => '/?api=cms')); \$send('POST', \$token());", 'already_latest'),
                'a store without a package' => array("\$fake['store'] = json_encode(array('update_log' => '')); \$send('POST', \$token());", 'down_path_missing'),
                'an unreachable store' => array("\$fake['store'] = false; \$send('POST', \$token());", 'download_failed'),
                'no store' => array("\$setConf(array('cloud_api' => '') + \$base); \$send('POST', \$token());", 'store_unconfigured'),
                'a Docker deployment' => array("putenv('NNCMS_DEPLOY=docker'); \$send('POST', \$token());", 'preflight_blocked'),
                'a busy lock' => array("\$other = fopen(\$dir . '.cms_upgrade.lock', 'c'); flock(\$other, LOCK_EX); \$send('POST', \$token());", 'lock_busy'),
            ) as $name => list($code, $reason)) {
                list($answer, $x, $stage) = $request($fpm . $code);
                $is(array($answer['code'], $answer['reason_code'], isset($answer['started']), $x, $stage), array(-1, $reason, false, 'old', ''), "POST, {$name}: code, reason, started, core/x.php, stage");
            }
            propAssert(str_starts_with($request("putenv('NNCMS_DEPLOY=docker'); \$send('POST', \$token());")[0]['message'], '当前为 Docker 镜像部署，核心目录只读，请通过重建/拉取新镜像升级'), 'a Docker deployment gets another text');
            foreach (array('a wrong token' => "\$send('POST', array('type' => '1', 'safe_token' => 'x'));", 'no token' => "\$send('POST', array('type' => '1'));", 'another admin' => "\$gid = 2; \$send('POST', \$token());", 'another admin asking for the status' => "\$gid = 2; \$send('GET', array('op' => 'status'));", 'another admin checking' => "\$gid = 2; \$send('GET', array('op' => 'check'));") as $name => $code) {
                list($answer, $x, $stage) = $request($fpm . $code);
                $is(array($answer['code'] === 0, isset($answer['started']) || isset($answer['update']) || isset($answer['running']), $x, $stage), array(false, false, 'old', ''), "{$name}: accepted, data, core/x.php, stage");
            }
            $answer = $request("\$send('GET', array('op' => 'status'));")[0];
            $is(array($answer['code'], $answer['running'], $answer['lock'], $answer['interrupted'], $answer['recovery']), array(0, false, 'free', array(), array()), 'GET op=status');
            $asked = "register_shutdown_function(static function () { file_put_contents(\$GLOBALS['site'] . '/asked', \$GLOBALS['fake']['asked']); });\n";
            foreach (array('' => 0, "'force' => '1'" => 1) as $force => $requests) {
                $answer = $request($asked . "Cloud::checkUpdate(); \$fake['asked'] = 0; \$send('GET', array('op' => 'check', {$force}));")[0];
                $is(array($answer['code'], $answer['update']['title'], $answer['update']['log'], array_column($answer['env'], 'key'), (int)file_get_contents($site . '/route/asked'), isset($answer['update']['down_path'])), array(0, '发现新版本 v1.0.6', 'x', array('php', 'ext', 'write', 'disk', 'deploy'), $requests, false), "GET op=check, {$force}: requests to the store with a valid result");
            }
            // 打开页面本身不联网，哪怕从没检查过
            $page = "ob_start(); register_shutdown_function(static function () { \$html = ob_get_clean(); echo json_encode(array(\$html, \$GLOBALS['fake']['asked'])); });\nfile_put_contents(\$site . '/page.html', '<?php echo \$header[\"title\"], \"|\", \$upgrade[\"view\"][\"title\"], \"|\", count(\$upgrade[\"env\"]), \"|\", \$upgrade[\"docker\"] ? 1 : 0, \"|\", \$upgrade[\"status\"][\"lock\"];');\n\$send('GET', array());";
            $is($request($page)[0], array('系统升级|尚未检查更新|5|0|free', 0), 'GET: page data, requests to the store');
        }

        // 9. 清数据缓存、清编译缓存都不动状态文件和升级锁
        $dir = $site . '/cache/';
        $file = $status::statusFile($dir);
        propAssert($status::write($file, array('stage' => 'applying', 'message' => '<?php x(); ?></script>')) && !str_contains(substr((string)file_get_contents($file), 13), '<'), 'the status file can carry PHP or markup');
        file_put_contents($dir . '.cms_upgrade.lock', '');
        file_put_contents($dir . 'core_x.php', '<?php');
        cache_set('p103_probe', 'x', 60);
        cache_truncate();
        \App\Service\System\AddonService::clearTmpDir($dir);
        $is(array(cache_get('p103_probe'), is_file($dir . 'core_x.php'), $status::read($file)['stage'] ?? '', is_file($dir . '.cms_upgrade.lock')), array(null, false, 'applying', true), 'after clearing the caches: cached value, compiled file, status, lock');

        // 10. 首页、升级页、侧栏：三种状态说清楚，只有版本更新才提示；商店给的内容不会变成标签；其他管理员看不到升级入口
        file_put_contents($site . '/blank.html', '');
        $got = $runChildPhp('$blank = ' . var_export($site . '/blank.html', true) . ";\n" . <<<'PHP'
use App\Service\System\CloudOpsService as Cloud;
use App\Service\System\UpgradeStatusService as Status;
foreach (array('core/func/security.php', 'core/func/url.php', 'core/func/param.php', 'core/func/form.php', 'core/lib/encrypt.php') as $f) require_once $root . '/' . $f;
define('ADMIN_PATH', $root . '/core/admin/');
define('ADMIN_URL', '/admin.php');
define('APP_NAME', 'nncms');
function cache_get($key) { return $GLOBALS['info']; }
function group_access($gid, $access) { return true; }
function user_read($uid) { return array('uid' => $uid, 'gid' => 1, 'password' => 'p'); }
function _include($file) { return preg_match('#/html/(?:index|set_upgrade)\.html$#', $file) ? $file : $GLOBALS['blank']; }
$_SESSION = $nnzs = array();
$_SERVER['HTTP_HOST'] = 'site.example.com';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['lang'] = include $root . '/core/lang/zh_cn.php';
$_SERVER['conf'] = $conf = array('cloud_api' => 'https://store.invalid/', 'auth_key' => str_repeat('k', 64), 'path' => './', 'url_rewrite_on' => 0, 'admin_entry' => 'admin.php', 'fast_api' => 1);
App::set('conf', $conf);
App::set('time', time());
$known = static fn(string $cloud, array $more = array()): array => $more + array('checked_at' => time(), 'ok' => true, 'cloud_version' => $cloud, 'update_log_plain' => "修复 <img src=x onerror=alert(1)>\n第二行</script><script>x()</script>" . str_repeat('长', 200));
$render = static function (string $page, int $gid, array $upgrade = array()) use ($root, $conf, $nnzs): string {
    $version = '1.0.5';
    $view = Cloud::updateView(Cloud::updateInfo(), $version);
    $cms_update = $view;
    $cloud_version = $view['cloud_version'] ?: $version;
    $input = array('safe_token' => form_hidden('safe_token', 't'));
    $upgrade += array('view' => $view, 'env' => array(array('key' => 'write', 'name' => '目录', 'state' => 'unknown', 'detail' => '<i>d</i>', 'items' => array('a/', 'b/'))), 'docker' => false,
        'status' => array('running' => false, 'stage' => '', 'stage_text' => '', 'percent' => 0, 'reason_code' => '', 'message' => '', 'target_version' => '', 'repair' => false, 'started_at' => 0, 'updated_at' => 0, 'recovery' => array()));
    ob_start();
    include $root . "/core/admin/html/{$page}.html";
    return (string)ob_get_clean();
};
$state = static fn(array $more): array => array('status' => $more + array('running' => false, 'stage' => 'failed', 'stage_text' => '升级失败', 'percent' => 100, 'reason_code' => 'download_failed', 'message' => "<b>第一行</b>\n第二行", 'target_version' => '1.0.6', 'repair' => false, 'started_at' => 1, 'updated_at' => 1, 'recovery' => array()));
$out = array();
foreach (array('never' => null, 'same' => $known('1.0.5'), 'newer' => $known('1.0.6'), 'older' => $known('1.0.4'), 'ten' => $known('1.0.10'), 'no package' => $known(''), 'migration' => $known('1.0.6', array('cms_has_db_migration' => true)), 'expired' => $known('1.0.6', array('checked_at' => time() - 21601))) as $name => $info) {
    foreach (array('index', 'set_upgrade') as $page) $out[$page][$name] = $render($page, 1);
    $out['sub'][$name] = $render('index', 2);
    foreach (array(1, 2) as $gid) {
        $GLOBALS['gid'] = $gid;
        $items = App\Service\Admin\AdminMenuService::items('index', '', $conf, '1.0.5', Cloud::updateInfo()['cloud_version'] ?: '1.0.5', array(), 1);
        $item = array_values(array_filter($items, static fn(array $it): bool => str_contains($it['anchor_open'] ?? '', '1=upgrade"')));
        $out['menu'][$gid][$name] = array(count($item), $item[0]['visible'], str_contains($item[0]['badge'], ' d-none'), str_contains(App\Service\Admin\AdminMenuService::render($items, 'index', ''), 'data-upgrade-new'));
    }
}
$info = $known('1.0.6');
$out['page'] = array('failed' => $render('set_upgrade', 1, $state(array())), 'failed, updated since' => $render('set_upgrade', 1, $state(array('target_version' => '1.0.5'))), 'failed repair' => $render('set_upgrade', 1, $state(array('target_version' => '1.0.5', 'repair' => true))),
    'running' => $render('set_upgrade', 1, $state(array('running' => true, 'stage' => 'applying', 'stage_text' => '正在替换程序文件', 'percent' => 70))), 'interrupted' => $render('set_upgrade', 1, $state(array('recovery' => array('1. 第一步', '2. 第二步')))), 'docker' => $render('set_upgrade', 1, array('docker' => true)));
$out['fields'] = array_keys(Cloud::updateView(Cloud::updateInfo(), '1.0.5'));
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP, $root);
        // 元素的可见性看 class 里有没有 d-none；$tag 取出带某个属性的开标签
        $tag = static function (string $html, string $attr): string { return preg_match('/<[a-z]+\b[^<>]*\s' . preg_quote($attr, '/') . '[^<>]*>/', $html, $m) === 1 ? $m[0] : ''; };
        $shown = static function (string $html, string $attr) use ($tag): bool { propAssert($tag($html, $attr) !== '', "no element with {$attr}"); return !str_contains($tag($html, $attr), 'd-none'); };
        $enabled = static fn(string $html, string $id): bool => !str_contains($tag($html, "id=\"{$id}\""), ' disabled');
        $titles = array('never' => '尚未检查更新', 'same' => '当前已是最新版本', 'newer' => '发现新版本 v1.0.6', 'older' => '当前已是最新版本', 'ten' => '发现新版本 v1.0.10', 'no package' => '当前已是最新版本', 'migration' => '发现新版本 v1.0.6', 'expired' => '发现新版本 v1.0.6');
        foreach ($titles as $name => $title) {
            $new = str_starts_with($title, '发现');
            foreach (array($got['index'][$name], $got['sub'][$name], $got['set_upgrade'][$name]) as $html) propAssert(str_contains($html, 'data-upgrade="title">' . $title . '<'), "{$name}: a page does not say {$title}");
            $is(array(substr_count($got['index'][$name], 'data-upgrade-new'), $shown($got['index'][$name], 'data-upgrade-new'), $enabled($got['set_upgrade'][$name], 'upgradeStart')), array(2, $new, $new), "{$name}: upgrade hints on the dashboard, shown, upgrade button enabled");
            $is(array($got['menu'][1][$name], $got['menu'][2][$name]), array(array(1, true, !$new, true), array(1, false, !$new, false)), "{$name}: the menu item of the super admin and of another admin: count, visible, badge hidden, rendered");
            $is(array(str_contains($got['sub'][$name], 'data-upgrade-new'), str_contains($got['sub'][$name], '<script')), array(false, false), "{$name}: another admin gets an upgrade link or checks for updates");
            $is($shown($got['set_upgrade'][$name], 'id="upgradeMigration"'), $name === 'migration', "{$name}: the migration has to be confirmed");
            $is($enabled($got['set_upgrade'][$name], 'confirmRepair'), $name === 'same', "{$name}: a repair can be chosen");
            foreach (array($got['index'][$name], $got['set_upgrade'][$name]) as $html) {
                propAssert(preg_match('#<script id="nnUpgradeBoot" type="application/json">(.*?)</script>#s', $html, $m) === 1 && is_array($data = json_decode($m[1], true)), "{$name}: no data block");
                $is($data['stale'], in_array($name, array('never', 'expired'), true), "{$name}: the browser is asked to check again");
            }
        }
        foreach (array_merge($got['index'], $got['sub'], $got['set_upgrade'], $got['page']) as $html) {
            preg_match_all('/<script\b([^>]*)>(.*?)<\/script>/s', $html, $m, PREG_SET_ORDER);
            foreach ($m as $s) propAssert(str_contains($s[1], ' src="/static/js/') ? $s[2] === '' : str_contains($s[1], 'type="application/json"'), 'an inline script: ' . substr($s[0], 0, 200));
            propAssert(!preg_match('/<img src=x|<[a-z][^<>]*\son[a-z]+\s*=|<i>d|<b>第一行/i', $html), 'text from the store or from a message became markup');
        }
        preg_match('/data-upgrade="summary">(.*?)<\/div>/s', $got['index']['newer'], $m);
        $is(mb_strlen(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8'), 121, 'the length of the summary on the dashboard');
        propAssert(str_contains($got['set_upgrade']['newer'], str_repeat('长', 200)) && str_contains($tag($got['set_upgrade']['newer'], 'data-upgrade="log"'), 'white-space:pre-wrap'), 'the upgrade page cuts the log or loses its line breaks');
        $page = $got['page'];
        $is(array_map(static fn(string $html): array => array($shown($html, 'id="upgradeResult"'), $shown($html, 'id="upgradeProgress"'), $shown($html, 'id="upgradeInterrupted"'), $enabled($html, 'upgradeStart')), $page), array(
            'failed' => array(true, false, false, true), 'failed, updated since' => array(false, false, false, true), 'failed repair' => array(true, false, false, true),
            'running' => array(false, true, false, false), 'interrupted' => array(true, false, true, true), 'docker' => array(false, false, false, false),
        ), 'the upgrade page: last failure, progress, interruption, upgrade button enabled');
        propAssert(str_contains($page['failed'], '&lt;b&gt;第一行&lt;/b&gt;' . "\n第二行") && str_contains($page['interrupted'], "1. 第一步\n2. 第二步") && str_contains($page['interrupted'], '检测到上次升级中途中断') && str_contains($page['docker'], $status::DOCKER_NOTICE) && str_contains($page['failed'], '请先备份数据库') && str_contains($page['failed'], '>未检测<'), 'a message is missing on the upgrade page');
    } finally {
        rmdir_recusive($site);
    }

    // 11. 页面与脚本的约定：数据块的键、元素 id 和字段名两边一致；脚本只写文字，失败原因不用会自动消失的提示；商店的更新日志不解析成 HTML
    $src = static fn(string $rel): string => (string)file_get_contents(APP_PATH . $rel);
    list($checkJs, $upgradeJs) = array($src('static/js/admin/upgrade-check.js'), $src('static/js/admin/set-upgrade.js'));
    foreach (array('index' => $checkJs, 'set_upgrade' => $checkJs . $upgradeJs) as $name => $js) {
        $html = $src("core/admin/html/{$name}.html");
        preg_match('#<script id="nnUpgradeBoot".*?</script>#s', $html, $m);
        preg_match_all("/^    '(\w+)' => /m", $m[0], $keys);
        preg_match_all('/\bboot\.(\w+)/', $js, $used);
        list($keys, $used) = array($keys[1], array_values(array_unique($used[1])));
        sort($keys);
        sort($used);
        $is($keys, $used, "{$name}.html: values in the data block and values the scripts read");
        preg_match_all('/data-upgrade="(\w+)"/', $html, $m);
        propAssert($m[1] !== array() && array_diff($m[1], $got['fields']) === array(), "{$name}.html shows fields that do not exist: " . $json($m[1]));
        propAssert(strpos($html, 'upgrade-check.js?v=') > strpos($html, 'id="nnUpgradeBoot"') && !str_contains($html, 'xn_html_safe'), "{$name}.html loads the script before its data, or prints HTML from the store");
    }
    $html = $src('core/admin/html/set_upgrade.html');
    preg_match_all("/\\$\\('#(\w+)'\\)/", $upgradeJs, $m);
    propAssert(count(array_unique($m[1])) > 8, 'the element scan is broken');
    foreach (array_unique($m[1]) as $id) $is(substr_count($html, "id=\"{$id}\""), 1, "elements with the id {$id}");
    propAssert(!preg_match('/\.html\(|innerHTML|insertAdjacentHTML|document\.write|\beval\(|\.append\(|\$\.alert|showToast/', $checkJs . $upgradeJs), 'the upgrade scripts write HTML, or report failures in a popup that closes by itself');
    foreach (array('core/admin/html/index.html' => 2, 'core/app/Service/Admin/AdminMenuService.php' => 1) as $rel => $count) $is(preg_match_all('/version_compare\((?:\(string\))?\$cloud_version, (?:\(string\))?\$version, \'>\'\)/', $src($rel)), $count, "version comparisons in {$rel}");
    foreach (array_merge(glob(APP_PATH . 'core/admin/html/*.html'), glob(APP_PATH . 'core/admin/route/*.php'), glob(APP_PATH . 'core/app/Service/Admin/*.php')) as $f) {
        propAssert(!preg_match('/\$cloud_version\s*!=|!=\s*\$cloud_version/', (string)file_get_contents($f)), basename($f) . ' takes any other version for a new one');
    }
    propAssert(preg_match('/^env\[NNCMS_DEPLOY\] = docker$/m', $src('docker/www.conf')) === 1 && !str_contains($src('core/app/Service/System/UpgradeStatusService.php'), '.dockerenv'), 'the image does not say that it is a Docker deployment');
});

// =========================================================================
// P105: 没有 throttle.php / domain.php 的新装站（限流默认开启、设置页、登录注册次数、站群保存）；Redis 假死时的读超时；
//       地址替换只认 play / pic / img；列表页无效 cid 返回 404；密码长度提示；发行包的内容与自检
// =========================================================================
runProperty('P105', 'Throttling and site groups without throttle.php and domain.php, Redis read timeouts, replacement types, lists without a category, password hints and release packages', 1, static function (PropRng $r, int $t) use ($runChildPhp) {
    $root = rtrim(APP_PATH, '/\\');
    $json = static fn($v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    $is = static function ($got, $want, string $what) use ($json): void {
        propAssert($got === $want, $what . ': got ' . $json($got) . ', expected ' . $json($want));
    };
    $tmp = sys_get_temp_dir() . '/p105_' . getmypid() . '_' . bin2hex(random_bytes(4));
    mkdir($tmp, 0755);
    try {
        // 1. 限流的出厂默认值：默认文件、中间件内置的副本、仓库里的 throttle.php 三处一致
        $factory = array('enable' => true, 'session_limit' => 90, 'session_window' => 60, 'ip_limit' => 300, 'ip_window' => 60, 'penalty_base' => 60, 'penalty_max' => 300,
            'api_token_exempt' => true, 'api_limit' => 30, 'api_window' => 600, 'login_max' => 10, 'login_window' => 300, 'register_max' => 10, 'register_window' => 3600,
            'verify_blacklist' => true, 'verify_robot' => false, 'bot_list' => array('Googlebot', 'Baiduspider', 'bingbot', 'YandexBot', 'Sogou', '360Spider', 'DuckDuckBot'));
        $is(include "{$root}/core/config/throttle.default.php", $factory, 'core/config/throttle.default.php');
        $is(include "{$root}/core/config/throttle.php", $factory, 'core/config/throttle.php in the repository');
        $is((new \ReflectionClassConstant(\App\Middleware\ThrottleMiddleware::class, 'FACTORY_DEFAULTS'))->getValue(), $factory, 'the copy built into ThrottleMiddleware');
        $psr = <<<'PHP'
spl_autoload_register(static function ($class) use ($root) {
    if (str_starts_with($class, 'Psr\\')) require_once "$root/core/psr/" . str_replace('\\', '/', substr($class, 4)) . '.php';
});

PHP;
        mkdir("{$tmp}/bare/core/app/Middleware", 0755, true);
        mkdir("{$tmp}/bare/core/config", 0755);
        copy("{$root}/core/app/Middleware/ThrottleMiddleware.php", "{$tmp}/bare/core/app/Middleware/ThrottleMiddleware.php");
        $got = $runChildPhp($psr . <<<'PHP'
require "$site/core/app/Middleware/ThrottleMiddleware.php";
$out = array('missing' => App\Middleware\ThrottleMiddleware::defaults());
foreach (array('partial' => "<?php return array('ip_limit' => 5);", 'damaged' => '<?php return 1;') as $name => $body) {
    file_put_contents("$site/core/config/throttle.default.php", $body);
    $out[$name] = App\Middleware\ThrottleMiddleware::defaults();
}
echo json_encode($out);
PHP, "{$tmp}/bare");
        $is($got, array('missing' => $factory, 'partial' => array_replace($factory, array('ip_limit' => 5)), 'damaged' => $factory), 'defaults() without a usable default file');

        // 2. 五种站点各走一遍：中间件管道、真实的设置页、保存、登录与注册次数、批量添加站群。读配置时有任何警告，子进程的输出都不是合法的 JSON
        $code = $psr . <<<'PHP'
use App\Service\Admin\SetManageService as Settings;
use App\Service\Front\UserService as Users;
use App\Service\System\MiddlewarePipelineService as Pipeline;
define('ADMIN_PATH', "$root/core/admin/");
$conf = array('cdn_on' => 0, 'log_path' => "$site/log/", 'path' => './', 'url_rewrite_on' => 0);
foreach (array('func/security', 'func/http', 'func/url', 'func/param', 'func/form', 'func/file', 'lib/encrypt', 'cache/CacheInterface', 'cache/StaticCache', 'cache/MultiLayerCache', 'cache/cache', 'admin/admin.func') as $f) require_once "$root/core/$f.php";
function user_read($uid) { return array('uid' => $uid, 'gid' => 1, 'password' => 'p'); }
function _include($file) { return $GLOBALS['site'] . '/blank.html'; }
// 限流中间件在命令行下整体放行：在它的命名空间内换成 Web 环境；注册走到令牌校验就停
eval('namespace App\Middleware { const PHP_SAPI = "fpm-fcgi"; function header($line) {} function http_response_code($code) {} }
namespace App\Service\Front { function message($code, $message, $extra = array()) { throw new \DomainException($message); } }');
foreach (array('data', 'static/js/admin', 'runtime/cache') as $dir) is_dir("$site/$dir") || mkdir("$site/$dir", 0755, true);
foreach (array('blank.html', 'static/js/admin/set-throttle.js') as $file) touch("$site/$file");
$g_multi_cache = new MultiLayerCache(array(array('driver' => 'static')));
App\Service\System\ThrottleService::$storeDir = "$site/throttle";
App::set('conf', $conf);
App::set('time', $now = time()); // 整个进程用同一个时间，计数不会跨过窗口
$_SERVER = array('HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64)', 'SCRIPT_FILENAME' => "$site/index.php", 'HTTP_HOST' => 'site.example.com', 'REQUEST_METHOD' => 'POST') + $_SERVER;
$_SESSION = array();
$visits = static function (string $ip, int $max, bool $newSession): int { // 被拦下之前放行了几次，最多访问 $max 次
    $_SERVER['REMOTE_ADDR'] = $_SERVER['ip'] = $ip;
    for ($n = 0; $n < $max; $n++) {
        session_id('p105' . substr(md5($ip), 0, 8) . ($newSession ? $n : ''));
        ob_start();
        $passed = Pipeline::run();
        ob_end_clean();
        if (!$passed) break;
    }
    return $n;
};
$form = static function () use ($root): array { // 渲染设置页，按浏览器提交表单的方式取出每一项
    extract(Settings::throttlePage(1));
    ob_start();
    include "$root/core/admin/html/set_throttle.html";
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . ob_get_clean());
    $fields = array();
    foreach ((new DOMXPath($dom))->query('//form//input|//form//textarea') as $e) {
        if ($e->getAttribute('type') !== 'radio' || $e->hasAttribute('checked')) $fields[$e->getAttribute('name')] = $e->nodeName === 'textarea' ? $e->textContent : $e->getAttribute('value');
    }
    return $fields;
};
$save = static function (array $fields) use ($site) { // 提交表单，返回写进 data/throttle.php 的内容
    $_REQUEST = $fields;
    $result = Settings::saveThrottle(1);
    return 0 === $result['code'] ? include "$site/data/throttle.php" : $result['message'];
};
$out = array(
    'config' => Closure::bind(static fn() => Pipeline::loadConfig('throttle'), null, Pipeline::class)(),
    'session' => $visits('203.0.113.1', 95, false),
    'ip' => $visits('203.0.113.2', 305, true),
    'login' => login_rate_limits(),
);
$_SERVER['REMOTE_ADDR'] = $_SERVER['ip'] = '203.0.113.3';
$answers = array();
for ($i = 0; $i < 11; $i++) try { Users::handleCreate($conf, 0, $now); } catch (DomainException $e) { $answers[] = $e->getMessage(); }
$out['register'] = array_search(lang('login_too_frequent'), $answers, true);
$out['form'] = $fields = $form();
$out['saved'] = $save($fields);
$out['empty'] = $save(array('safe_token' => $fields['safe_token']));
$out['off'] = array($save(array('enable' => '0') + $form()), $form()['enable'], $visits('203.0.113.4', 95, false));
$add = static fn(string $lines): array => array(App\Service\System\CloudOpsService::siteBatchAdd($lines), array_keys((include "$site/data/domain.php")['site']));
$out['sites'] = array($add("a.example.com|A\nb.example.com|B"), $add("b.example.com|B\nc.example.com|C"));
echo json_encode($out);
PHP;
        $template = array('core/config/throttle.php' => file_get_contents("{$root}/core/config/throttle.php"), 'core/config/throttle.default.php' => file_get_contents("{$root}/core/config/throttle.default.php"));
        $custom = array('session_limit' => 3, 'ip_limit' => 5, 'login_max' => 7, 'login_window' => 120, 'register_max' => 2);
        $off = array('enable' => false);
        $php = static fn(array $config): string => '<?php return ' . var_export($config, true) . ';';
        foreach (array( // 名称 => array(站点里的文件, 在出厂默认值之上生效的设置)
            'a site installed from a release package' => array(array(), array()),
            'a site running from the repository' => array($template, array()),
            'a site with the template copied to data/' => array(array('data/throttle.php' => $template['core/config/throttle.php']) + $template, array()),
            'a site with throttling switched off' => array(array('data/throttle.php' => $php($off)), $off),
            'a site with a few settings of its own' => array(array('core/config/throttle.php' => $php($custom)), $custom),
            'a site with a damaged throttle.php' => array(array('data/throttle.php' => '<?php return 1;'), array()),
        ) as $name => list($files, $own)) {
            $site = $tmp . '/site' . substr(md5($name), 0, 6);
            foreach ($files + array('index.php' => '') as $rel => $body) {
                is_dir(dirname("{$site}/{$rel}")) || mkdir(dirname("{$site}/{$rel}"), 0755, true);
                file_put_contents("{$site}/{$rel}", $body);
            }
            $got = $runChildPhp($code, $site);
            $want = array_replace($factory, $own);
            $is($got['config'], $want, "{$name}: settings of the middleware");
            $is(array($got['session'], $got['ip']), $want['enable'] ? array($want['session_limit'], $want['ip_limit']) : array(95, 305), "{$name}: requests let through in one session, and from one address");
            $is($got['login'], array($want['login_max'], $want['login_window']), "{$name}: login attempts and window");
            $is($got['register'], $want['register_max'], "{$name}: registrations let through");
            $fields = array('safe_token' => $got['form']['safe_token']);
            foreach ($want as $key => $value) if ($key !== 'penalty_base' && $key !== 'penalty_max') $fields[$key] = is_array($value) ? implode("\n", $value) : (string)(int)$value;
            propAssert(strlen($fields['safe_token']) > 20 && $fields == $got['form'], "{$name}: the settings page shows " . $json($got['form']) . ', expected ' . $json($fields));
            $is($got['saved'], $want, "{$name}: saving the page unchanged");
            $is($got['empty'], $factory, "{$name}: saving a form without any field");
            $is($got['off'], array(array_replace($factory, $off), '0', 95), "{$name}: switching throttling off on the page");
            $is($got['sites'], array(array('批量添加完成，共添加 2 条记录', array('a.example.com', 'b.example.com')), array('批量添加完成，共添加 1 条记录；已存在跳过 1 条（b.example.com）', array('a.example.com', 'b.example.com', 'c.example.com'))), "{$name}: adding site groups");
        }
        // 发行包不带这两个文件，直接 include 会报警告
        $read = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), static fn($f): bool => !in_array($f->getFilename(), array('.git', 'data', 'runtime', 'upload', 'tools', 'vendor', 'node_modules'), true))) as $f) {
            if ($f->getExtension() !== 'php') continue;
            foreach (preg_grep('/\b(?:include|require)(?:_once)?\b[^;]*nncms_runtime_path\(\s*[\'"](?:domain|throttle)\.php/', file($f->getPathname())) as $n => $line) {
                $read++;
                propAssert(str_contains($line, 'is_file('), $f->getFilename() . ':' . ($n + 1) . ' includes domain.php or throttle.php without checking that it exists');
            }
        }
        propAssert($read > 0, 'the scan for unguarded includes is broken');

        // 3. Redis 读超时。先用记下调用的替身核对顺序和取值：建连时就带上，建连后、认证和选库之前再设一次
        $got = $runChildPhp(<<<'PHP'
class Redis
{
    const OPT_READ_TIMEOUT = 3;
    public static array $calls = array();
    public function __call($name, $args) { self::$calls[] = array_merge(array($name), $args); return true; }
}
foreach (array('cache/CacheInterface', 'cache/pool/RedisPool', 'cache/RedisDriver') as $f) require_once "$root/core/$f.php";
use App\Service\Account\SessionService as Session;
$set = Closure::bind(static function () { Session::$redisInstance = null; Session::$redisFailedAt = 0; }, null, Session::class);
$out = array();
foreach (array('unset' => null, 'zero' => 0, 'negative' => -3, 'tiny' => 0.05, 'text' => '3.5', 'junk' => 'x', 'huge' => 99) as $name => $value) {
    foreach (array('connect' => '', 'pconnect' => 'pp') as $how => $pid) {
        $config = array('host' => 'h', 'port' => 7, 'timeout' => 2, 'auth' => 'pw', 'db' => 4, 'persistent_id' => $pid) + (null === $value ? array() : array('read_timeout' => $value));
        Redis::$calls = array();
        Closure::bind(static function () { RedisPool::$pools = array(); }, null, RedisPool::class)();
        (new RedisDriver($config))->get('k');
        $out[$name][$how] = array_slice(Redis::$calls, 0, 4);
    }
    App::set('conf', array('cookie_pre' => 'ck_', 'cache_path' => "$site/cache/", 'cache' => array('type' => 'redis', 'redis' => $config)));
    Redis::$calls = array();
    $set();
    Session::redis();
    $out[$name]['session'] = Redis::$calls;
}
echo json_encode($out, JSON_PRESERVE_ZERO_FRACTION);
PHP, $tmp, array('-n')); // -n：不载入 ini 里的 redis 扩展，才能定义同名的类
        foreach (array('unset' => 1.5, 'zero' => 0.2, 'negative' => 0.2, 'tiny' => 0.2, 'text' => 3.5, 'junk' => 0.2, 'huge' => 30.0) as $name => $seconds) {
            $after = array(array('setOption', 3, $seconds), array('auth', 'pw'), array('select', 4));
            $is($got[$name]['connect'], array_merge(array(array('connect', 'h', 7, 2.0, null, 0, $seconds)), $after), "RedisPool, read_timeout {$name}");
            $is($got[$name]['pconnect'], array_merge(array(array('pconnect', 'h', 7, 2.0, 'pp', 0, $seconds)), $after), "RedisPool with a persistent connection, read_timeout {$name}");
            $is($got[$name]['session'], array_merge(array(array('pconnect', 'h', 7, 1, 'pp_sess', 0, $seconds)), $after), "SessionService, read_timeout {$name}");
        }
        // 再连一个只接受连接、从不回应的端口（相当于 Redis 假死），连续几个请求都要很快失败。扩展的持久连接池里先放一条上个请求留下的好连接：
        // 第一次取用时探测失败，扩展会把新建的连接留在池里，所以第二次才看得出建连时有没有带上读超时。
        // 没带上就按 default_socket_timeout 等，这里设成 5 秒，不让用例卡一分钟
        if (extension_loaded('redis')) {
            $got = $runChildPhp(<<<'PHP'
foreach (array('func/file', 'cache/CacheInterface', 'cache/pool/RedisPool', 'cache/RedisDriver') as $f) require_once "$root/core/$f.php";
use App\Service\Account\SessionService as Session;
$server = stream_socket_server('tcp://127.0.0.1:0');
$config = array('host' => '127.0.0.1', 'port' => (int)substr((string)strrchr(stream_socket_get_name($server, false), ':'), 1), 'read_timeout' => 0.2);
App::set('conf', array('cookie_pre' => 'ck_', 'cache_path' => "$site/cache/", 'log_path' => "$site/log/", 'cache' => array('type' => 'redis', 'redis' => $config)));
$next = Closure::bind(static function () { // 换到下一个请求，熔断已过期
    Session::$redisInstance = null;
    Session::$redisFailedAt = 0;
    if (is_file($breaker = Session::redisBreakerFile())) unlink($breaker);
}, null, Session::class);
$out = array();
foreach (array(
    'session' => static fn() => Session::redis(),
    'cache' => static fn() => (new RedisDriver($config))->get('k'),
    'persistent cache' => static fn() => (new RedisDriver($config + array('persistent_id' => 'pp')))->get('k'),
) as $name => $open) {
    (new RedisPool($config, 'pp'))->get();
    for ($i = 0; $i < 3; $i++) {
        $next();
        $start = microtime(true);
        $result = $open();
        $out[$name][] = array(round(microtime(true) - $start, 2), $result);
    }
}
echo json_encode($out);
PHP, $tmp, array('-d', 'default_socket_timeout=5'));
            foreach ($got as $name => $requests) {
                propAssert(array_column($requests, 1) === array(null, null, null) && max(array_column($requests, 0)) < 3, "a Redis that stopped answering holds up the {$name}: [seconds, result] of three requests " . $json($requests));
            }
        }

        // 4. 地址替换：留空按 play，img 与 pic 相同；其他类型一条 SQL 都不发，直接拒绝
        $replace = \App\Service\Content\DomainReplaceService::class;
        $db = new class(array('type' => 'sqlite', 'master' => array('tablepre' => 'nn_'))) extends PdoDriver {
            public array $queries = array();
            public function connect(): ?\PDO { return null; }
            public function prepare_execute(string $sql, array $params = array())
            {
                $this->queries[] = $sql;
                return new class { public function fetchAll($mode = null): array { return array(); } };
            }
        };
        propSandbox($db, array(), array(), static function () use ($replace, $db, $is) {
            $rule = array('old_domain' => 'old.example.com', 'new_domain' => 'new.example.com', 'timeout' => 60);
            $is(array($replace::run($rule)['code'], $replace::run($rule)['col']), array(0, 'play_url'), 'a replacement without a type');
            foreach (array('' => 'play_url', ' ' => 'play_url', 'play' => 'play_url', ' Play ' => 'play_url', 'pic' => 'pic', 'img' => 'pic', 'IMG' => 'pic') as $type => $col) {
                $db->queries = array();
                $res = $replace::run(array('type' => $type) + $rule);
                $is(array($res['code'], $res['col'], str_contains($db->queries[0] ?? '', "`{$col}`")), array(0, $col, true), "a replacement of type '{$type}': code, column, the column is in the SQL");
            }
            $db->queries = array();
            foreach (array('picture', 'evil', 'play_url', 'play,pic', '0', 0, 'pic`', array('pic')) as $type) {
                $is($replace::run(array('type' => $type) + $rule), array('code' => -1, 'msg' => '替换类型无效（仅支持 play、pic、img）', 'updated' => 0, 'col' => '', 'old' => 'old.example.com', 'new' => 'new.example.com', 'timeout' => 60), 'a replacement of type ' . json_encode($type));
            }
            $is($db->queries, array(), 'SQL sent for refused types');
            // 商店推送走批量入口，类型原样传进来：认不出的跳过，其余照常执行
            $batch = $replace::runBatch(array(array('type' => 'evil') + $rule, array('type' => 'img') + $rule, array('type' => '') + $rule, $rule));
            $is(array($batch['code'], $batch['applied'], $batch['skipped'], $batch['failed']), array(0, 3, 1, 0), 'a pushed batch with one unknown type: code, applied, skipped, failed');
        });

        // 5. 列表页没有有效的 cid：页面和 JSON 都是 404。密码提示写清长度，MD5 摘要另给说明
        function_exists('PropRoute\http_response_code') || eval('namespace PropRoute; function http_response_code($code) { $GLOBALS["prop_status"] = $code; return true; }');
        foreach (array('missing' => array(), 'empty' => array(1 => ''), 'zero' => array(1 => '0'), 'not a number' => array(1 => 'abc')) as $name => $request) {
            foreach (array('page' => array(false, array('view', 0, '404.html', 404)), 'JSON' => array(true, array('message', -1, lang('data_malformation'), 404))) as $kind => list($wantsJson, $want)) {
                $GLOBALS['prop_status'] = 200;
                $signal = propRoute('route/list.php', array('json' => $wantsJson, 'conf' => App::get('conf')), array(0 => 'lists') + $request);
                $is(array($signal->kind, $signal->status, $signal->getMessage(), $GLOBALS['prop_status']), $want, "a list {$kind} with a cid that is {$name}: outcome, code, text, HTTP status");
            }
        }
        foreach (array('123' => '6～64', str_repeat('x', 65) => '6～64', md5('secret') => 'MD5', strtoupper(md5('secret')) => 'MD5') as $password => $hint) {
            $err = '';
            propAssert(is_password((string)$password, $err) === FALSE && str_contains($err, $hint), "the password {$password} is refused with: {$err}");
        }
        propAssert(is_password('123456', $err) === TRUE && is_password(str_repeat('x', 64), $err) === TRUE, 'a password of 6 or 64 characters is refused');
        foreach (array('password_length_incorrect' => '64', 'password_is_digest' => 'MD5') as $key => $hint) propAssert(str_contains(\App\Service\System\LanguageService::get($key, 'en_us'), $hint), "en_us has no text for {$key}");

        // 6. 发行包。在一个手工写成的 git 仓库上执行真实的打包脚本：该带的一个不少，不该带的一个不多
        $git = $tmp . '/git';
        $object = static function (string $type, string $body) use ($git): string {
            $raw = $type . ' ' . strlen($body) . "\0" . $body;
            $sha = sha1($raw);
            is_dir($dir = $git . '/objects/' . substr($sha, 0, 2)) || mkdir($dir, 0755, true);
            file_put_contents($dir . '/' . substr($sha, 2), gzcompress($raw));
            return $sha;
        };
        $tree = static function (array $files) use (&$tree, $object): string { // 路径 => 内容，或 array(模式, 内容)
            $names = $dirs = array();
            foreach ($files as $path => $file) {
                list($name, $rest) = explode('/', $path, 2) + array(1 => null);
                if (null !== $rest) $dirs[$name][$rest] = $file;
                else $names[$name] = is_array($file) ? array($file[0], $object('blob', $file[1])) : array('100644', $object('blob', $file));
            }
            foreach ($dirs as $name => $inner) $names[$name] = array('40000', $tree($inner));
            ksort($names, SORT_STRING);
            $body = '';
            foreach ($names as $name => list($mode, $sha)) $body .= "{$mode} {$name}\0" . hex2bin($sha);
            return $object('tree', $body);
        };
        $commit = static fn(array $files): string => $object('commit', "tree {$tree($files)}\nauthor A <a@example.com> 1750000000 +0800\ncommitter A <a@example.com> 1750000001 +0800\n\ncommitter B <b@example.com> 1 +0000\n");
        $build = static function (string $out, string $ref = '', array $env = array()) use ($root, $git): array { // 返回 array(退出码, 标准输出, 标准错误)
            $proc = proc_open(array_merge(array(PHP_BINARY, $root . '/tools/build_release_zip.php', $out), '' === $ref ? array() : array($ref)), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $env + array('GIT_DIR' => $git) + getenv());
            propAssert(is_resource($proc), 'cannot start the release script');
            $output = array((string)stream_get_contents($pipes[1]), (string)stream_get_contents($pipes[2]));
            return array_merge(array(proc_close($proc)), $output);
        };
        $kept = array('.htaccess.example' => 'x', 'README.md' => 'x', 'index.php' => 'x', 'plugin.php' => array('100755', 'run'), 'core/admin/tools/config.php' => 'x', 'core/config/upgrade_deleted.php' => 'x', 'data/.htaccess' => 'x', 'plugins/demo/docker/throttle.php' => 'x',
            'runtime/.gitkeep' => '', 'runtime/log/.gitkeep' => '', 'static/123' => 'x', 'static/中文 名.png' => random_bytes(70000), 'template/default/html/.htaccess' => 'x', 'template/default/conf/domain.php' => 'x');
        foreach (array('core/config/config.default.php', 'core/config/throttle.default.php', 'tools/.htaccess', 'tools/collect.php', 'tools/queue_worker.php') as $path) $kept[$path] = (string)file_get_contents("{$root}/{$path}");
        $dropped = array_fill_keys(array('.dockerignore', '.env', '.env.example', '.gitattributes', '.github/workflows/ci.yml', '.gitignore', '.skills/.htaccess', '.skills/更新记录.md', 'CLAUDE.md', 'Dockerfile', 'docker-compose.yml', 'docker/nginx.conf', 'install.lock',
            'core/config/config.php', 'core/config/database.php', 'core/config/domain.php', 'core/config/install.lock', 'core/config/site.php', 'core/config/throttle.php', 'core/install.lock', 'data/config.php', 'data/domain.php', 'data/install.lock', 'data/other.php',
            'data/throttle.php', 'template/default/.gitattributes', 'tools/av_precheck.sh', 'tools/build_release_zip.php', 'tools/cache_selftest.php', 'tools/code_guard.php', 'tools/property_selftest.php', 'tools/tmpl_compat_scan.php', 'tools/tmpl_selftest.php'), 'must not ship');
        $main = $commit($kept + $dropped);
        $tag = $object('tag', "object {$main}\ntype commit\ntag v1\ntagger A <a@example.com> 1750000000 +0800\n\nv1\n");
        mkdir($git . '/refs/heads/dev', 0755, true);
        file_put_contents($git . '/HEAD', "ref: refs/heads/main\n");
        file_put_contents($git . '/refs/heads/main', $main . "\n");
        file_put_contents($git . '/packed-refs', "# pack-refs with: peeled fully-peeled sorted \n{$main} refs/remotes/origin/main\n{$tag} refs/tags/v1\n^{$main}\n");
        $version = (include "{$root}/core/config/config.default.php")['version'];
        $entries = static function (string $file): array { // 条目名 => 内容；顺便用升级时的校验再查一遍
            $zip = new \ZipArchive();
            propAssert($zip->open($file) === true && \App\Service\System\CloudOpsService::validateUpgradeZip($zip), basename($file) . ' cannot be used for an upgrade');
            $files = array();
            for ($i = 0; $i < $zip->numFiles; $i++) $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
            $zip->getExternalAttributesName('plugin.php', $system, $attributes);
            $zip->close();
            return array($files, $attributes >> 16);
        };
        $out = $tmp . '/release.zip';
        list($exit, $stdout, $stderr) = $build($out);
        propAssert($exit === 0 && $stderr === '' && str_contains($stdout, $main) && str_contains($stdout, $version) && str_contains($stdout, count($kept) . ' 个') && str_contains($stdout, (string)hash_file('sha256', $out)), "packing HEAD ended with {$exit}: {$stdout}{$stderr}");
        list($files, $mode) = $entries($out);
        ksort($kept, SORT_STRING);
        $is(array_keys($files), array_keys($kept), 'files in the release package');
        foreach ($kept as $path => $body) propAssert($files[$path] === (is_array($body) ? $body[1] : $body), "{$path} was changed on its way into the package");
        $is(decoct($mode), '100755', 'the mode of an executable file');
        $hash = hash_file('sha256', $out);
        foreach (array('main', 'refs/heads/main', 'v1', 'origin/main', $main, substr($main, 0, 12)) as $ref) {
            list($exit, $stdout, $stderr) = $build($again = $tmp . '/again.zip', $ref, array('TZ' => 'XYZ-9'));
            propAssert($exit === 0 && str_contains($stdout, $main) && hash_file('sha256', $again) === $hash, "packing {$ref} in another time zone ended with {$exit} and a different package: {$stdout}{$stderr}");
        }
        // 失败时说明原因、退出码非零、不留下产物；还没开始写就失败的，原来的同名包不动
        foreach (array('no-such-branch' => '找不到', 'main~1' => '不支持', str_repeat('0', 40) => '没有', $tree(array('a' => 'x')) => '不是一个提交') as $ref => $reason) {
            list($exit, , $stderr) = $build($out, (string)$ref);
            propAssert($exit === 1 && str_contains($stderr, $reason) && hash_file('sha256', $out) === $hash, "packing {$ref} ended with {$exit}: {$stderr}");
        }
        foreach (array(
            'a symbolic link' => array(array('static/link' => array('120000', '/etc/passwd')) + $kept, 'symlink'),
            'two names that differ in case only' => array(array('INDEX.php' => 'x') + $kept, 'duplicate'),
            'no version' => array(array('core/config/config.default.php' => '<?php return array();') + $kept, '版本号'),
        ) as $name => list($files, $reason)) {
            copy($again, $out);
            list($exit, , $stderr) = $build($out, $commit($files));
            clearstatcache();
            propAssert($exit === 1 && str_contains($stderr, $reason) && glob($out . '*') === array(), "a commit with {$name} ended with {$exit}, left " . $json(array_map('basename', glob($out . '*'))) . " and said: {$stderr}");
        }
        $broken = $kept;
        unset($broken['core/config/throttle.default.php']);
        list($exit, , $stderr) = $build($out, $commit($broken));
        propAssert($exit === 0 && str_contains($stderr, 'throttle.default.php'), "nobody is told that the package has no throttle.default.php: {$exit} {$stderr}");
        $blob = sha1('blob ' . strlen($kept['tools/collect.php']) . "\0" . $kept['tools/collect.php']);
        file_put_contents($git . '/objects/' . substr($blob, 0, 2) . '/' . substr($blob, 2), gzcompress("blob 1\0x"));
        list($exit, , $stderr) = $build($again);
        propAssert($exit === 1 && str_contains($stderr, '损坏') && hash_file('sha256', $again) === $hash, "a damaged git object ended with {$exit}: {$stderr}");
        foreach (array($tmp . '/release.tar', $tmp . '/.zip') as $bad) $is(array($build($bad)[0], is_file($bad)), array(2, false), 'exit code and file for the output name ' . basename($bad));

        // 有真实仓库时再打一次 HEAD：大部分对象在 pack 里，要还原 delta
        if (is_dir($root . '/.git/objects')) {
            list($exit, $stdout, $stderr) = $build($out, 'HEAD', array('GIT_DIR' => $root . '/.git'));
            propAssert($exit === 0, "packing HEAD of this repository ended with {$exit}: {$stdout}{$stderr}");
            $names = array_keys($entries($out)[0]);
            $is(array_values(array_diff(array('index.php', 'core/config/config.default.php', 'tools/.htaccess', 'tools/collect.php', 'tools/queue_worker.php'), $names)), array(), 'files missing from the package of HEAD');
            $is(array_values(array_intersect($names, array_keys($dropped))), array(), 'files that must not be in the package of HEAD');
            $is(array_values(preg_grep('#selftest|^(?:docker|\.skills|\.git)|^tools/(?!\.htaccess$|collect\.php$|queue_worker\.php$)#', $names)), array(), 'development files in the package of HEAD');
            propAssert(in_array('core/config/throttle.default.php', $names, true) !== str_contains($stderr, 'throttle.default.php'), 'the package of HEAD has no throttle.default.php and nobody is told');
        }
    } finally {
        rmdir_recusive($tmp);
    }
});

// =========================================================================
// P106: 播放器排序优化——后台按 sort 升序展示与持久化、拒绝非法/NaN 排序值、刷新 vod_read_ver 与整页缓存、
//       采集源更新保留已有 sort、前台 playData 按 sort 升序且保留原线路槽位 n（老播放 URL 不错位）
// =========================================================================
runProperty('P106', 'Player sort order end-to-end: admin sorting, invalid rank rejection, cache bump, import sort preservation and stable front-end slot mapping', 1, static function (PropRng $r, int $t) use ($runChildPhp): void {
    $is = static function ($got, $want, string $msg): void {
        propAssert($got === $want, "{$msg}\n  got:  " . json_encode($got, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n  want: " . json_encode($want, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    };

    // 1. sortMap / nextRank / playerPage：即使底层 KV 仍是乱序，页面渲染与工具函数均按 sort 升序稳定排列
    $messy = array(
        'default' => array('from' => 'default', 'show' => '默认播放器', 'parse' => '', 'sort' => 50),
        'wujin_nw' => array('from' => 'wujin_nw', 'show' => '无尽无水印', 'parse' => '', 'sort' => 111),
        'nowm' => array('from' => 'nowm', 'show' => '无水印资源', 'parse' => '', 'sort' => 222),
        'niuniu' => array('from' => 'niuniu', 'show' => '牛牛资源', 'parse' => 'https://p.example/jx?u=', 'sort' => 66, 'prefer_external' => 1),
        'yaya' => array('from' => 'yaya', 'show' => '鸭鸭资源', 'parse' => '', 'sort' => 888),
        'kuaiche' => array('from' => 'kuaiche', 'show' => '快车资源', 'parse' => '', 'sort' => 333),
        'nosort' => array('from' => 'nosort', 'show' => '缺省排序', 'parse' => ''),
    );
    $sorted = \App\Service\Admin\PlayerConfigService::sortMap($messy);
    $is(array_keys($sorted), array('default', 'niuniu', 'wujin_nw', 'nowm', 'kuaiche', 'yaya', 'nosort'), 'sortMap did not order players ascending by sort');
    $is($sorted['niuniu']['prefer_external'] ?? 0, 1, 'sortMap dropped prefer_external');
    $is(\App\Service\Admin\PlayerConfigService::nextRank($sorted), 1010, 'nextRank should round above current max valid sort');
    $is(\App\Service\Admin\PlayerConfigService::nextRank(array()), 100, 'nextRank on empty player map');

    $page = \App\Service\Admin\SetManageService::playerPage(array('vodplayer' => $messy), 1);
    $is(array_keys($page['arrlist']), array('default', 'niuniu', 'wujin_nw', 'nowm', 'kuaiche', 'yaya', 'nosort'), 'playerPage did not sort arrlist ascending');
    $is($page['next_rank'], 1010, 'playerPage next_rank');

    // 2. PlayerConfigService::sort / add：持久化重排、拒绝 NaN/空串/负数/超界、同步刷新 vod_read_ver 与整页缓存
    $db = propSqliteDriver('CREATE TABLE nn_kv (k TEXT PRIMARY KEY, v TEXT, expiry INTEGER NOT NULL DEFAULT 0)');
    if ($db) {
        propSandbox($db, array('vodplayer' => $messy, 'api' => array(), 'bind' => array()), array(1 => array('gid' => 1, 'name' => 'admin', 'manageset' => 1, 'manageapi' => 1)), static function () use ($db, $messy, $is): void {
            $memo =& kv_request_cache();
            $memo = array();
            $db->connect()->prepare('REPLACE INTO nn_kv (k,v) VALUES (?,?)')->execute(array('vodplayer', json_encode($messy, JSON_UNESCAPED_UNICODE)));
            $stored = static fn(): array => json_decode((string)$db->connect()->query("SELECT v FROM nn_kv WHERE k='vodplayer'")->fetchColumn(), true);

            // 非法排序值全部拒绝，防止前端 NaN/空串被 intval 归零冲到首位
            foreach (array('', 'NaN', '-1', 'abc', '12.5', '1000000', null) as $badRank) {
                $res = \App\Service\Admin\PlayerConfigService::sort(array(array('id' => 'kuaiche', 'rank' => $badRank)));
                propAssert($res['success'] === false, 'invalid rank was accepted: ' . json_encode($badRank));
            }
            $is($stored()['kuaiche']['sort'], 333, 'failed sort mutated stored vodplayer');

            // 正常批量保存：同值按提交顺序稳定落库，且刷新 vod_read_ver 与 page_content_ver
            $rvBefore = cache_shared_get('vod_read_ver');
            $pvBefore = cache_get('page_content_ver');
            $res = \App\Service\Admin\PlayerConfigService::sort(array(
                array('id' => 'kuaiche', 'rank' => '10'),
                array('id' => 'yaya', 'rank' => 20),
                array('id' => 'niuniu', 'rank' => 20),
                array('id' => 'default', 'rank' => 30),
                array('id' => 'wujin_nw', 'rank' => 40),
                array('id' => 'nowm', 'rank' => 50),
                array('id' => 'nosort', 'rank' => 60),
            ));
            propAssert($res['success'] === true, 'valid sort failed: ' . json_encode($res));
            $wantOrder = array('kuaiche', 'yaya', 'niuniu', 'default', 'wujin_nw', 'nowm', 'nosort');
            $is($res['order'] ?? null, $wantOrder, 'sort() returned unexpected order');
            $is($res['next_rank'] ?? null, 70, 'sort() returned unexpected next_rank');
            $is(array_keys($stored()), $wantOrder, 'stored vodplayer keys not sorted');
            propAssert(cache_shared_get('vod_read_ver') !== $rvBefore, 'sort() did not bump vod_read_ver');
            propAssert(cache_get('page_content_ver') !== $pvBefore, 'sort() did not bump page_content_ver');

            // SetManagePlayerTrait::playerAdd 拒绝空串/负数/非整数 player_rank（防清空排序静默归零冲到首位）
            $bakPost = $_POST;
            $bakReq = $_REQUEST;
            $addTok = bull_token_set(1, 'admin_set_player_add');
            try {
                foreach (array('', '-5', 'abc', '1000000') as $badModalRank) {
                    $_POST = $_REQUEST = array(
                        'safe_token' => $addTok,
                        'player_code' => 'niuniu',
                        'player_edit' => 'niuniu',
                        'player_name' => '牛牛测试',
                        'player_url' => '',
                        'player_rank' => $badModalRank,
                    );
                    $modalRes = \App\Service\Admin\SetManageService::playerAdd(1);
                    propAssert(($modalRes['code'] ?? 0) === 1, 'playerAdd accepted invalid player_rank: ' . json_encode($badModalRank));
                    $addTok = bull_token_set(1, 'admin_set_player_add');
                }
                // savePlayer 返回续期 safe_token_save 与最新 next_rank
                $saveTok = bull_token_set(1, 'admin_set_player');
                $_POST = $_REQUEST = array(
                    'safe_token' => $saveTok,
                    'type' => 2,
                    'data' => array(array('id' => 'kuaiche', 'rank' => '15')),
                );
                $saveRes = \App\Service\Admin\SetManageService::savePlayer(1);
                propAssert(($saveRes['code'] ?? -1) === 0 && !empty($saveRes['extra']['safe_token_save']) && ($saveRes['extra']['next_rank'] ?? 0) === 70, 'savePlayer did not return refreshed token and next_rank: ' . json_encode($saveRes));
            } finally {
                $_POST = $bakPost;
                $_REQUEST = $bakReq;
            }

            // add() 编辑已有外链播放器保留 prefer_external 并按新 sort 重排；改为空串（站内）时清除 prefer_external
            $resEdit = \App\Service\Admin\PlayerConfigService::add('niuniu', '牛牛直连', 'https://8.8.8.8/jx?u=', 5);
            propAssert($resEdit['success'] === true, 'add() edit failed: ' . json_encode($resEdit));
            $afterEdit = $stored();
            $is(array_key_first($afterEdit), 'niuniu', 'add() did not re-sort vodplayer after rank change');
            $is($afterEdit['niuniu']['prefer_external'] ?? 0, 1, 'add() dropped prefer_external on remote url edit');

            $resInline = \App\Service\Admin\PlayerConfigService::add('niuniu', '牛牛站内', '', 5);
            propAssert($resInline['success'] === true, 'add() inline switch failed');
            propAssert(empty($stored()['niuniu']['prefer_external']), 'add() kept prefer_external after switching to inline');

            // ApiSourceService::set() 更新既有采集源时保留已调好的 sort，不再重置为 1000
            $resSrc = \App\Service\Collection\ApiSourceService::set('niuniu', 'https://8.8.8.8/api.php', '牛牛新名', 'https://8.8.8.8/p2?u=', 0, true);
            propAssert($resSrc['success'] === true, 'ApiSourceService::set failed: ' . json_encode($resSrc));
            $is($stored()['niuniu']['sort'], 5, 'ApiSourceService::set reset custom player sort to 1000');

            // CollectionSetupService::mergePlayer() 切换官方播放器时保留已有 sort
            $refMerge = new \ReflectionMethod(\App\Service\Collection\CollectionSetupService::class, 'mergePlayer');
            if (PHP_VERSION_ID < 80100) $refMerge->setAccessible(true);
            $merged = $refMerge->invoke(null, $stored(), 'niuniu', array('player' => 'https://8.8.8.8/off?u='), 'official', '牛牛官方', true);
            $is($merged['niuniu']['sort'], 5, 'CollectionSetupService::mergePlayer reset custom player sort to 1000');
            $is($merged['niuniu']['prefer_external'], 1, 'CollectionSetupService::mergePlayer did not set prefer_external');
        });
    }

    // 3. 前台 playData() / VodService::build() / PlayService::build()：按播放器 sort 升序展示线路，保留原始 1 基槽位 n 不破坏老播放 URL
    $frontPlayers = array(
        'kuaiche' => array('from' => 'kuaiche', 'show' => '快车资源', 'parse' => '', 'sort' => 333),
        'niuniu' => array('from' => 'niuniu', 'show' => '牛牛资源', 'parse' => '', 'sort' => 66),
        'empty_top' => array('from' => 'empty_top', 'show' => '空集置顶', 'parse' => '', 'sort' => 10),
        'tie_a' => array('from' => 'tie_a', 'show' => '同分甲', 'parse' => '', 'sort' => 200),
        'tie_b' => array('from' => 'tie_b', 'show' => '同分乙', 'parse' => '', 'sort' => 200),
    );
    $confFront = array('url_rewrite_on' => 1, 'path' => './', 'route' => array('play' => 'plays', 'vod' => 'vods'), 'vodplayer' => $frontPlayers, 'danmu' => array('on' => 0));
    $pd = array();
    propSandbox(null, $confFront, array(), static function () use (&$pd, $is): void {
        // DB 原始顺序：1=kuaiche(333), 2=tie_a(200), 3=orphan(无配置), 4=niuniu(66), 5=empty_top(10,无有效集), 6=tie_b(200)
        $from = 'kuaiche$$$tie_a$$$orphan$$$niuniu$$$empty_top$$$tie_b';
        $url = implode('$$$', array(
            '第1集$https://v.example/kc1.m3u8#第2集$https://v.example/kc2.m3u8',
            '第1集$https://v.example/ta1.m3u8',
            '第1集$https://v.example/or1.m3u8',
            '第1集$https://v.example/nn1.m3u8',
            '坏地址$javascript:alert(1)',
            '第1集$https://v.example/tb1.m3u8',
        ));
        $pd = \App\Service\Content\VideoService::playData($from, $url, '', 77);
        $is(array_column($pd, 'from'), array('empty_top', 'niuniu', 'tie_a', 'tie_b', 'kuaiche', 'orphan'), 'playData did not sort lines by player sort ASC (with ties stable and orphan last)');
        $is(array_column($pd, 'n'), array(5, 4, 2, 6, 1, 3), 'playData did not preserve original 1-based slot numbers n');
        $is($pd[1]['url'], 'plays-77-4-1.html', 'top playable line URL did not preserve original slot n=4');
        $is($pd[4]['url'], 'plays-77-1-1.html', 'lower-priority line URL did not preserve original slot n=1');
    });

    // 在独立子进程里真调 VodService::build() 与 PlayService::build()，验证老播放页 URL (n=1) 与新首选线路 (n=4) 均精准命中
    $site = sys_get_temp_dir() . '/p106_' . getmypid() . '_' . bin2hex(random_bytes(4));
    mkdir($site, 0755, true);
    try {
        file_put_contents($site . '/fixture.json', json_encode(array('conf' => $confFront, 'pd' => $pd), JSON_UNESCAPED_UNICODE));
        $childOut = $runChildPhp(<<<'PHP'
$fx = json_decode((string)file_get_contents($site . '/fixture.json'), true);
$GLOBALS['video'] = array('vid' => 77, 'cid' => 1, 'name' => '测试片', 'url' => 'vods-77.html', 'pic' => '/p.jpg', 'content' => '', 'play_data' => $fx['pd']);
class P106Stub {
    public static function __callStatic($name, $args) {
        return array(
            'read' => $GLOBALS['video'],
            'accessUser' => true,
            'videoVisible' => true,
            'forArea' => array(),
            'ensureVideoTagsAndRelated' => array(),
            'check' => false,
            'incViews' => true,
            'recordTopView' => true,
        )[$name] ?? false;
    }
}
foreach (array('Content\VideoService', 'Content\ContentVisibilityService', 'Content\CateService', 'Content\LikeService', 'Content\FavoriteService', 'Content\RelationService', 'Front\AdService') as $cls) {
    class_alias('P106Stub', 'App\Service\\' . $cls);
}
App::set('conf', $fx['conf']);
$cates = array(1 => array('cid' => 1, 'cup' => 0, 'name' => '电影'));
$vod = \App\Service\Front\VodService::build(77, 0, 0, $fx['conf'], $cates, array());
$p1 = \App\Service\Front\PlayService::build(77, 1, 2, 0, 0, $fx['conf'], $cates, array());
$p4 = \App\Service\Front\PlayService::build(77, 4, 1, 0, 0, $fx['conf'], $cates, array());
$p5 = \App\Service\Front\PlayService::build(77, 5, 1, 0, 0, $fx['conf'], $cates, array());
$p99 = \App\Service\Front\PlayService::build(77, 99, 1, 0, 0, $fx['conf'], $cates, array());
echo json_encode(array(
    'vod' => array($vod['play_urls'], $vod['first_play_key'], $vod['first_play_n']),
    'p1' => array($p1['found'] ?? false, $p1['froms'] ?? '', $p1['play_url'] ?? '', $p1['play_urls'] ?? ''),
    'p4' => array($p4['found'] ?? false, $p4['froms'] ?? '', $p4['play_url'] ?? '', $p4['play_urls'] ?? ''),
    'p5' => array($p5['found'] ?? false, $p5['reason'] ?? '', $p5['cause'] ?? ''),
    'p99' => array($p99['found'] ?? false, $p99['reason'] ?? '', $p99['cause'] ?? ''),
), JSON_UNESCAPED_UNICODE);
PHP, $site);
        $is($childOut['vod'] ?? null, array('plays-77-4-1.html', 1, 4), 'VodService::build() did not pick top sorted playable line niuniu');
        $is($childOut['p1'] ?? null, array(true, 'kuaiche', 'https://v.example/kc2.m3u8', 'plays-77-4-1.html'), 'PlayService::build() broke existing slot n=1 after player reorder');
        $is($childOut['p4'] ?? null, array(true, 'niuniu', 'https://v.example/nn1.m3u8', 'plays-77-4-1.html'), 'PlayService::build() did not resolve top sorted slot n=4');
        $is($childOut['p5'] ?? null, array(false, 'redirect', 'episode_not_found'), 'PlayService::build() on empty slot n=5 should redirect with episode_not_found');
        $is($childOut['p99'] ?? null, array(false, 'redirect', 'play_from_not_found'), 'PlayService::build() on unknown slot n=99 should redirect with play_from_not_found');
    } finally {
        rmdir_recusive($site);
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
