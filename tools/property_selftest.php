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
// 须在标准输出打印一个 JSON，返回其解码结果。子进程有任何多余输出都会解码失败，并连同原文一起报出。
$runChildPhp = static function (string $code, string $site): array {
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
        $proc = proc_open(array(PHP_BINARY, $file, rtrim(APP_PATH, '/\\'), $site), array(1 => array('pipe', 'w'), 2 => array('redirect', 1)), $pipes);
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
$up = static function (string $pkgVer, string $expected, array $more = array(), string $signedVer = '', string $url = 'https://store.invalid/x.zip') use (&$net, $pack, $sign, $site, $left): array {
    $logRel = 'runtime/log/' . date('Ym') . '/upgrade_error.php';
    foreach (array('core/config/upgrade_deleted.php', 'pwned.txt', 'migrated.txt', $logRel) as $f) if (is_file($site . '/' . $f)) unlink($site . '/' . $f);
    file_put_contents($site . '/core/x.php', 'live');
    file_put_contents($site . '/old.txt', 'old');
    file_put_contents($site . '/data/config.php', "<?php\nreturn array(\n  'version' => '1.0.5',\n);\n");
    $files = $more + array('core/x.php' => 'pkg');
    if ('' !== $pkgVer) $files['core/config/config.default.php'] = "<?php\nreturn array(\n  'version' => '" . $pkgVer . "',\n);\n";
    $net = array('body' => $pack($files), 'sig' => '', 'calls' => 0);
    $net['sig'] = $sign('cms|upgrade|' . ('' !== $signedVer ? $signedVer : $pkgVer) . '|' . hash('sha256', $net['body']));
    $ok = Cloud::updateDown($url, $expected);
    return array('ok' => $ok, 'live' => file_get_contents($site . '/core/x.php'), 'version' => (include $site . '/data/config.php')['version'], 'old' => is_file($site . '/old.txt'),
        'pwned' => is_file($site . '/pwned.txt'), 'migrated' => is_file($site . '/migrated.txt'), 'left' => $left('upgrade_'), 'calls' => $net['calls'], 'logged' => is_file($site . '/' . $logRel));
};
$cipher = base64_encode((string)openssl_encrypt('https://store.invalid/x.zip', 'AES-256-CBC', hash('sha256', SECRET, true), OPENSSL_RAW_DATA, str_repeat("\0", 16)));
$listOf = static fn(string $body): array => array('core/config/upgrade_deleted.php' => "<?php\n" . $body);
$out['up'] = array(
    'newer' => $up('1.0.6', '1.0.6', $listOf("/** 清单 */\nreturn array(\n    'old.txt',\n);\n")),
    'same version' => $up('1.0.5', '1.0.5'),
    'migration' => $up('1.0.6', '1.0.6', array('runtime/upgrade_sql.php' => "<?php\nfile_put_contents(APP_PATH . 'migrated.txt', '1');\n")),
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
    foreach (array('older', 'older than announced', 'other than announced', 'signed for the announced version only', 'no version inside', 'code in the cleanup list', 'encrypted url') as $k) {
        $u = $res['up'][$k];
        propAssert($u['ok'] === false && $u['live'] === 'live' && $u['version'] === '1.0.5' && $u['old'] && !$u['pwned'], "upgrade, {$k}: the site changed: " . json_encode($u));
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
    class_exists('Redis') || eval('class Redis {}'); // 没装扩展时只借用类名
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
            propAssert(preg_match('/\$pid = self::redisPersistentId\(\$cfg\);\s*if \(true !== \$r->pconnect\([^;]*, \$pid\)\)/', (string)file_get_contents(APP_PATH . 'core/app/Service/Account/SessionService.php')) === 1, 'SessionService::redis() does not connect with the derived persistent id');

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
    class_exists('Redis') || eval('class Redis {}'); // 没装扩展时只借用类名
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

echo "\n";
if (!empty($failures)) {
    foreach ($failures as $f) echo "  " . $f . "\n";
    echo sprintf("property_selftest: FAILED (%d/%d properties passed, %d assertions)\n", $passedProps, $totalProps, $totalAssertions);
    exit(1);
}
echo sprintf("property_selftest: OK (%d/%d properties passed, %d assertions, seed=%d)\n", $passedProps, $totalProps, $totalAssertions, $seed);
exit(0);
