<?php
namespace App\Middleware;

use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 限流中间件（渐进式迁移版）
 * 防止暴力破解、DDoS 攻击、恶意爬虫
 * 
 * 功能：
 * 1. 基于 IP + Session 的多维度限流
 * 2. 依据实际执行入口识别请求
 * 3. 真实后台入口豁免（登录另有专项限流）
 * 4. 爬虫验证：自称搜索引擎爬虫的公网请求做 DNS 正反向核验，拦截仿冒；通过的照样受限流
 * 5. 黑名单机制
 * 6. 阶梯惩罚（违规次数越多，封禁时间越长；penalty_max 封顶）
 * 
 * 渐进式兼容：
 * - 不强制返回 ResponseInterface（兼容 echo/exit）
 * - 通过 $_SERVER 传递限流状态
 * - 可配置开关（运行时 throttle.php，没写的键用出厂默认值，见 defaults()）
 *
 * 修复轮（用户实测「刷新十几次后浏览器显示 HTTP ERROR 429」）：
 * ① 429 响应此前只调 xn_error()（该函数仅写 $errno/$errstr 全局，从不渲染），
 *    MiddlewarePipelineService::run() 收 false → index.inc.php `exit;` ⇒ **空响应体**
 *    （nginx 记 5 字节=分块编码终止符），浏览器对空体 4xx 显示自带错误页
 *    「该网页无法正常运作 HTTP ERROR 429」，用户误判为站点故障。今起直出错误内容：
 *    HTML 走独立页面 `429.html`（webroot 纯静态读取 + `{{SECONDS}}/{{REASON}}/{{SITENAME}}`
 *    占位符替换，页面内倒计时归零自动刷新；文件缺失回退内联最小页），
 *    XHR/format=json|xml/api.php（如 `?danmu-list.html?...&format=xml`）回 JSON 短体。
 * ② 阶梯惩罚此前**只写不读**（penalty: 键无任何读取点）＝死代码，而 Retry-After 头
 *    照 6^n*10 外发（实测 16796160 秒=194 天，纯误导）。今起真正生效并按 penalty_max 封顶，
 *    惩罚期内直接拒绝且**不再累加违规**（否则「被拒→违规+1→惩罚翻 6 倍」自锁死循环）。
 * ③ 删除 recordRequest() 热路径无效写（request_log: 键全仓无读取点，且值含当小时全部 IP
 *    列表，每请求读改写 6 层缓存=纯开销）。
 * 修复轮（异步采集被自己人限流）：`/api.php` 的 30 请求/600 秒窗口对**机器通道**是错的——
 *   商店 rsync-task worker 逐页回调，第 31 页必撞 429 ⇒ worker 重试 10 次后记 `page fail`，
 *   任务转 `异常（error）`（真机实测 `page 31: http 429 | page fail`）。现按持有**有效 wire 令牌**
 *   分流豁免（详见 process() 内注释与 hasValidWireToken()），匿名/错令牌的洪水防护口径不变。
 */
class ThrottleMiddleware implements MiddlewareInterface
{
    /** 出厂默认值的内置副本，core/config/throttle.default.php 缺失时使用；两处必须一致，各键的含义见那个文件 */
    private const FACTORY_DEFAULTS = [
        'enable' => true,
        'session_limit' => 90,
        'session_window' => 60,
        'ip_limit' => 300,
        'ip_window' => 60,
        'penalty_base' => 60,
        'penalty_max' => 300,
        'api_token_exempt' => true,
        'api_limit' => 30,
        'api_window' => 600,
        'login_max' => 10,
        'login_window' => 300,
        'register_max' => 10,
        'register_window' => 3600,
        'verify_blacklist' => true,
        'verify_robot' => false,
        'bot_list' => ['Googlebot', 'Baiduspider', 'bingbot', 'YandexBot', 'Sogou', '360Spider', 'DuckDuckBot'],
    ];

    /** @var array */
    private $config;
    
    /** @var array 爬虫验证关键词，默认是 verifyBotDns() 登记了反查域的 7 个 */
    private $botList = self::FACTORY_DEFAULTS['bot_list'];
    
    /** @var bool 是否启用爬虫验证 */
    private $verifyRobot = false;

    /**
     * 限流的出厂默认值：读 core/config/throttle.default.php，文件缺失或缺键时用内置副本。
     * 发行包和升级包都不带 throttle.php，读取运行时配置的地方要把它覆盖在这份默认值上，新装站的限流才会默认开启。
     */
    public static function defaults(): array
    {
        $file = dirname(__DIR__, 2) . '/config/throttle.default.php';
        $defaults = is_file($file) ? include $file : [];
        return array_merge(self::FACTORY_DEFAULTS, is_array($defaults) ? $defaults : []);
    }

    public function __construct(array $config = [])
    {
        $this->config = array_merge(self::defaults(), $config);
        
        if (!empty($this->config['bot_list'])) {
            $this->botList = $this->config['bot_list'];
        }
        $this->verifyRobot = (bool)$this->config['verify_robot'];
    }

    /**
     * 限流主入口（PSR-15 形状 + 渐进式兼容：不强制 Response，拦截时自行 echo 响应体后返回 FALSE）。
     * 判定顺序（enable=FALSE 总开关最先）：
     *  ① 实际执行后台入口且具备后台入口标记 ⇒ 放行；
     *  ② /api.php 机器通道：持**有效 wire 令牌**（hasValidWireToken，hash_equals 恒时）整体豁免限流，
     *     匿名/错令牌先查黑名单(0)，再走独立洪水窗口（api_limit/api_window，超限 reason=1）；
     *  ③ 通用面按序：空 UA(1) → 黑名单(0) → 阶梯惩罚期内直接拒(2，不累加违规) →
     *     爬虫验证失败(5，需 verify_robot) → Session 超限(3) → IP 超限(5)，任一命中进 restrictAccess/deny 落 429。
     * 放行则透传 $handler->handle()；拦截返回 FALSE（上层 run() 收 false ⇒ index.inc.php exit）。
     * @param mixed $request 请求对象（管道传入的 PSR-7 形状 App\Request；签名刻意未声明类型）
     * @param RequestHandlerInterface $handler 下游处理器
     * @return mixed 下游 handle() 返回值；被拒时为 false
     */
    public function process($request, RequestHandlerInterface $handler)
    {
        // 限流未启用或 CLI 脚本执行，直接放行
        if (!$this->config['enable'] || PHP_SAPI === 'cli') {
            return $handler->handle($request);
        }
        
        // 仅对已认证的后台管理员会话豁免前台限流；未登录请求访问 admin.php 仍走 IP 黑名单与基础 IP 限流，
        // 防止攻击者高频无 Cookie GET /admin.php 刷爆会话表或擦除审计日志。
        if ($this->isAdminEntry()) {
            $conf = _SERVER('conf') ?: [];
            $cookiePre = (string)($conf['cookie_pre'] ?? '');
            $hasAdminAuth = !empty($_COOKIE[$cookiePre . 'admin_token']) && 1 === intval(_SESSION('admin_ok'));
            if ($hasAdminAuth) {
                return $handler->handle($request);
            }
            $adminIp = $this->getClientIp();
            if ($this->config['verify_blacklist'] && $this->inBlacklist($adminIp)) {
                return $this->restrictAccess(0, $adminIp, 'admin_anon', time());
            }
            $adminIpLimit = max(30, (int)($this->config['ip_limit'] ?? 60));
            $adminIpWindow = max(10, (int)($this->config['ip_window'] ?? 60));
            if ($this->isOverLimit('throttle:adminip:' . $this->getRateBucket($adminIp), $adminIpLimit, $adminIpWindow)) {
                return $this->restrictAccess(5, $adminIp, 'admin_anon', time());
            }
            return $handler->handle($request);
        }

        // 修复：api.php（采集/计划任务，token 鉴权入口）此前被 '/api' 前缀整体误豁免、零防护。
        // 改走独立宽松窗口——合法 cron 基线 ≤2 请求/分（余量充足），洪水/枚举仍可拦截。
        //
        // 修复（用户实测「异步采集 异常（error）：page 31: http 429 | page fail」）：
        // 原口径对**机器通道**是错的——商店 rsync-task worker 逐页回调 `?route=rsync`，一次采集动辄
        // 数百上千页（实测第 31 页撞 429，worker 重试 10 次后记 fail ⇒ 任务转 error）。现按「是否持
        // **有效 wire 令牌**」分流：令牌校验通过＝已鉴权的机器流量（本机 cron / 商店 worker / 商店推送）
        // ⇒ **不限流**；无令牌或令牌错 ⇒ 维持原 30/600s 洪水防护（匿名扫描的拦截口径**不降低**）。
        // 注意：豁免的只是"限流"，令牌校验本身仍在 api.php 内 fail-closed 403 —— 未鉴权请求一步也走不了。
        if ('api.php' === $this->requestBasename()) {
            if (!empty($this->config['api_token_exempt']) && $this->hasValidWireToken()) {
                return $handler->handle($request);
            }
            $apiIp = $this->getClientIp();
            if ($this->config['verify_blacklist'] && $this->inBlacklist($apiIp)) {
                return $this->restrictAccess(0, $apiIp, 'api', time());
            }
            $apiLimit = isset($this->config['api_limit']) ? (int)$this->config['api_limit'] : 30;
            $apiWindow = isset($this->config['api_window']) ? (int)$this->config['api_window'] : 600;
            if ($this->isOverLimit('throttle:apiip:' . $this->getRateBucket($apiIp), $apiLimit, $apiWindow)) {
                return $this->restrictAccess(1, $apiIp, 'api', time());
            }
            return $handler->handle($request);
        }
        
        $now = time();
        $ip = $this->getClientIp();
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $sessionId = session_id() ?: 'no_session';
        
        // 空 UA 限制
        if (empty($userAgent)) {
            return $this->restrictAccess(1, $ip, $sessionId, $now);
        }
        
        // 黑名单检查
        if ($this->config['verify_blacklist'] && $this->inBlacklist($ip)) {
            return $this->restrictAccess(0, $ip, $sessionId, $now);
        }
        
        // 阶梯惩罚期内：直接拒绝，且不再累加违规（惩罚时长已定，续刷不升级）
        $penaltyWait = $this->penaltyRemaining($ip, $now);
        if ($penaltyWait > 0) {
            return $this->deny(2, $penaltyWait);
        }
        
        // 爬虫验证
        if ($this->verifyRobot && !$this->isCrawler($userAgent, $ip)) {
            return $this->restrictAccess(5, $ip, $sessionId, $now);
        }
        
        // Session 限流
        if ($this->isOverLimit('throttle:session:' . $sessionId, $this->config['session_limit'], $this->config['session_window'])) {
            return $this->restrictAccess(3, $ip, $sessionId, $now);
        }
        
        // IP 限流
        if ($this->isOverLimit('throttle:ip:' . $this->getRateBucket($ip), $this->config['ip_limit'], $this->config['ip_window'])) {
            return $this->restrictAccess(5, $ip, $sessionId, $now);
        }
        
        return $handler->handle($request);
    }
    
    /**
     * 与 api.php 共用分用途令牌校验；另一用途的有效令牌不能豁免当前路由限流。
     */
    private function hasValidWireToken(): bool
    {
        // 与 api.php 对齐：header 优先，其次 POST body，最后兼容旧 query token。
        $hdrTok = is_string($_SERVER['HTTP_X_NNCMS_TOKEN'] ?? null) ? $_SERVER['HTTP_X_NNCMS_TOKEN'] : '';
        $token = '' !== $hdrTok ? $hdrTok : ($_POST['token'] ?? $_GET['token'] ?? '');
        if (!is_string($token) || $token === '') return false;
        $route = $_GET['route'] ?? 'api';
        return is_string($route) && function_exists('api_wire_token_allows')
            && api_wire_token_allows($token, $route, $hdrTok !== '');
    }

    /**
     * 后台入口标记只能由入口脚本定义；同时核实实际执行文件位于应用根目录。
     * 不依赖 URL 或 admin_entry 配置，兼容子目录、入口改名及改名后的配置提示页。
     * 此处确认入口身份；登录状态、操作权限及登录专项限流仍由后台统一门禁校验。
     */
    private function isAdminEntry(): bool
    {
        if (!defined('IN_ADMIN') || !IN_ADMIN || !defined('SKIP_ROUTE') || !SKIP_ROUTE) return false;
        $entry = $this->requestBasename();
        return $entry !== '' && !in_array($entry, ['index.php', 'api.php', 'install.php'], true)
            && pathinfo($entry, PATHINFO_EXTENSION) === 'php';
    }

    /**
     * 当前实际执行的应用入口。SCRIPT_FILENAME 来自服务器，不能按重写前的 URL 猜测。
     */
    private function requestBasename(): string
    {
        if (!defined('APP_PATH') || !is_string($_SERVER['SCRIPT_FILENAME'] ?? null)) return '';
        $root = realpath(APP_PATH);
        $script = realpath($_SERVER['SCRIPT_FILENAME']);
        if ($root === false || $script === false || dirname($script) !== $root) return '';
        return basename($script);
    }

    /**
     * 获取客户端真实 IP
     */
    private function getClientIp(): string
    {
        // 复用全局 ip()：仅在 cdn_on 且直连 IP 命中 cdn_trusted_ips 白名单时才采信转发头，防伪造 IP 绕过限流
        if (function_exists('ip')) {
            return (string)ip();
        }
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    /**
     * 计数、违规与惩罚用的归并地址：IPv6 按 /64，否则同一访客换个后缀就能绕过。
     * 黑名单、内网判断与 DNS 反查针对具体地址，仍用原始 IP。
     */
    private function getRateBucket(string $ip): string
    {
        return function_exists('ip_rate_bucket') ? ip_rate_bucket($ip) : $ip;
    }
    
    /**
     * 检查是否超过限流阈值
     *
     * 上线前审计修复（VULN-M07）：原实现是 cache_get → cache_set 的**读改写**，
     * 属 TOCTOU——并发突发时所有请求读到同一计数、各自 +1 覆盖，上限形同虚设。
     * 现委托 ThrottleService::check()：APCu add/inc 原子通道 + flock 文件回退 + 缓存兜底，
     * 与登录/注册/弹幕/论坛/API 各场景同一实现（此前只有本中间件未收口）。
     * 键名沿用调用方传入的限流键（保持既有键语义与运维可读性），仅由 ThrottleService
     * 统一加 `throttle_<scene>_` 前缀命名空间。
     */
    private function isOverLimit(string $cacheKey, int $limit, int $window): bool
    {
        if (class_exists('\\App\\Service\\System\\ThrottleService')) {
            // check() 语义：返回 true=放行（count <= max）；本方法返回 true=超限，故取反
            return !\App\Service\System\ThrottleService::check('mw', $cacheKey, $limit, $window);
        }
        // 极端兜底（类不可用）：保留原读改写行为，避免限流整体失效
        if (!function_exists('cache_get') || !function_exists('cache_set')) {
            return false; // 缓存不可用时跳过限流
        }

        $count = (int)cache_get($cacheKey);
        if ($count >= $limit) {
            return true;
        }

        cache_set($cacheKey, $count + 1, $window);
        return false;
    }
    
    /**
     * 检查是否在黑名单
     */
    private function inBlacklist(string $ip): bool
    {
        if (!function_exists('cache_get')) return false;
        
        $key = 'ip_blacklist:' . $ip;
        return (bool)cache_get($key);
    }
    
    /**
     * 惩罚剩余秒数（0=无惩罚）
     *
     * 修复轮：超长惩罚（> penalty_max）一律判为历史/异常值并清除——旧实现
     * 按 6^n*10 写入过 5~194 天的 penalty 键（实测 penalty:192.0.2.12=466560s、
     * penalty:192.0.2.9=16796160s），若照读照封＝IP 被锁数天且重置 Redis 也无效
     * （MultiLayerCache 每层独立，APCu 按 FPM worker 各自持有）。收敛口径：惩罚永不超过
     * penalty_max，来源可疑即失效放行。
     */
    private function penaltyRemaining(string $ip, int $now): int
    {
        if (!function_exists('cache_get')) return 0;
        
        $penaltyKey = 'penalty:' . $this->getRateBucket($ip);
        $expire = (int)cache_get($penaltyKey);
        if ($expire <= $now) return 0;
        
        $max = max(1, (int)$this->config['penalty_max']);
        $wait = $expire - $now;
        if ($wait > $max) {
            if (function_exists('cache_delete')) cache_delete($penaltyKey);
            return 0;
        }
        
        return $wait;
    }
    
    /**
     * 爬虫核验。返回值是「能否继续」，不是「是不是爬虫」：
     *  - true：内网地址；没有自称爬虫的普通访客；自称爬虫且通过 DNS 核验。都还要过后面的 Session / IP 限流
     *  - false：User-Agent 为空；自称爬虫但没通过核验（仿冒，或关键词没有登记反查域）
     * User-Agent 含 bot_list 里的关键词就算自称爬虫。
     */
    private function isCrawler(string $userAgent, string $ip): bool
    {
        // 双栈监听时 IPv4 访客显示为 ::ffff:1.2.3.4，PHP 把这一段算作保留地址，不还原就会全被当成内网
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m)) $ip = $m[1];
        
        // 内网 IP 放行
        if ($this->isPrivateIp($ip)) return true;
        
        if (empty($userAgent)) return false;
        
        foreach ($this->botList as $bot) {
            $bot = trim((string)$bot);
            // stripos() 找空串的结果是 0，空白项不跳过就会命中所有访客
            if ($bot === '' || stripos($userAgent, $bot) === false) continue;
            // 搜狗手机浏览器的 User-Agent 含 SogouMobileBrowser，是普通访客；搜狗的爬虫都自称 spider
            if (strcasecmp($bot, 'Sogou') === 0 && stripos($userAgent, 'spider') === false) continue;
            return $this->verifyBotDns($bot, $ip);
        }
        
        return true;
    }
    
    /**
     * DNS 正反向核验（FCrDNS）：IP 反查出的主机名要属于该爬虫登记的域，这个主机名再正查，结果要包含原 IP。
     */
    private function verifyBotDns(string $bot, string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) return false;
        $domains = [
            'googlebot'   => ['googlebot.com', 'google.com'],
            'baiduspider' => ['baidu.com', 'baidu.jp'],
            'bingbot'     => ['search.msn.com', 'bing.com'],
            'yandexbot'   => ['yandex.ru', 'yandex.net', 'yandex.com'],
            'sogou'       => ['sogou.com'],
            '360spider'   => ['so.com', '360.cn'],
            'duckduckbot' => ['duckduckgo.com'], // 官方只公布 IP 列表，没有说明反查域名，真正的 DuckDuckBot 也可能通不过
        ];
        $allowed = $domains[strtolower($bot)] ?? [];
        if (empty($allowed)) return false; // 未登记反查域的爬虫 fail-closed
        $host = strtolower(rtrim($this->reverseDns($ip), '.'));
        if ($host === '') return false;
        $matched = false;
        foreach ($allowed as $expected) {
            if ($host === $expected || str_ends_with($host, '.' . $expected)) {
                $matched = true;
                break;
            }
        }
        if (!$matched) return false;
        // 正向 DNS 复验（FCrDNS）：解析到的 A/AAAA 记录必须包含原请求 IP，防止伪造 PTR 记录
        $ipBin = @inet_pton($ip);
        foreach ($this->forwardDns($host) as $fip) {
            $fBin = @inet_pton((string)$fip);
            if ($ipBin !== false && $fBin !== false && $ipBin === $fBin) {
                return true;
            }
        }
        return false;
    }
    
    /** 反查主机名，查不到返回空串。单元测试在子类里换成固定结果，不发真实的 DNS 请求 */
    protected function reverseDns(string $ip): string
    {
        $host = @gethostbyaddr($ip);
        return is_string($host) && $host !== $ip ? $host : '';
    }
    
    /** 正查主机名的全部 A / AAAA 地址，查不到返回空数组。单元测试同样在子类里替换 */
    protected function forwardDns(string $host): array
    {
        $ips = function_exists('outbound_host_ips') ? outbound_host_ips($host) : @gethostbynamel($host);
        return is_array($ips) ? $ips : [];
    }
    
    /**
     * 检查是否为内网 IP（非法 IP 串绝不误判为内网）
     */
    private function isPrivateIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) return false;
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
    
    /**
     * 限制访问（统一响应）
     *
     * 修复轮：惩罚时长 6^n 增长并 penalty_max 封顶；Retry-After 与页面提示
     * 一律用本次实际封禁秒数（旧实现外发 6^8*10=16796160 秒，却从不真正封禁）。
     */
    private function restrictAccess(int $reason, string $ip, string $sessionId, int $now)
    {
        $base = max(1, (int)$this->config['penalty_base']);
        
        // 仅「速率型」违规（3=Session 超限 / 5=IP·爬虫超限）才落粘性阶梯惩罚：
        // 黑名单(0)/空 UA·api 洪水(1) 是逐请求判定、请求本身已在渲染前被拒，
        // 若也落 60s+ 粘性 IP 封禁，内网 NAT 后的正常用户会被无 UA 监控脚本一次误伤（实测口径）
        if (!in_array($reason, [3, 5], true)) {
            return $this->deny($reason, $base);
        }
        
        // 阶梯惩罚：base * 6^(违规次数-1)，封顶 penalty_max
        $bucket = $this->getRateBucket($ip);
        $violations = $this->recordViolation($bucket);
        $max = max($base, (int)$this->config['penalty_max']);
        $penaltyTime = (int)min($base * pow(6, min($violations, 8) - 1), $max);
        
        if (function_exists('cache_set')) {
            cache_set('penalty:' . $bucket, $now + $penaltyTime, $penaltyTime);
        }
        
        return $this->deny($reason, $penaltyTime);
    }
    
    /**
     * 输出 429 响应（修复轮：必须有响应体——空体 4xx 会被浏览器替换成
     * 自带错误页「该网页无法正常运作 HTTP ERROR 429」，用户读不到任何原因与重试提示）
     */
    private function deny(int $reason, int $retryAfter)
    {
        $retryAfter = max(1, (int)$retryAfter);
        
        http_response_code(429);
        header('Retry-After: ' . $retryAfter);
        
        $msg = '访问过于频繁，请稍后再试。';
        if ($this->isDataRequest()) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(
                ['code' => 0, 'msg' => $msg, 'retry_after' => $retryAfter],
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
            );
            return FALSE;
        }
        
        header('Content-Type: text/html; charset=utf-8');
        echo $this->errorPageHtml($retryAfter, $reason);
        
        return FALSE;
    }
    
    /**
     * 429 页面渲染：读 webroot/429.html（纯静态读取 + 占位符替换，不走模板编译与主题）
     *
     * 用户裁定：429 用独立页面显示——倒计时归零后自动刷新。页面内 JS 按
     * 截止时间戳（Date.now）+ 250ms 轮询计算剩余秒数，后台标签页计时器被节流也不会多等。
     * 文件缺失/不可读时回退内联最小页，保证「429 绝不空响应体」不依赖磁盘文件。
     */
    private function errorPageHtml(int $retryAfter, int $reason): string
    {
        $html = '';
        if (defined('APP_PATH')) {
            $file = APP_PATH . '429.html';
            if (is_file($file)) {
                $html = (string)@file_get_contents($file);
            }
        }
        if (trim($html) === '') {
            return $this->fallbackErrorHtml($retryAfter, $reason);
        }
        
        $conf = function_exists('_SERVER') ? _SERVER('conf') : null;
        $sitename = (is_array($conf) && !empty($conf['sitename'])) ? (string)$conf['sitename'] : '本站';
        
        return str_replace(
            array('{{SECONDS}}', '{{REASON}}', '{{SITENAME}}'),
            array((string)$retryAfter, (string)$reason, htmlspecialchars($sitename, ENT_QUOTES, 'UTF-8')),
            $html
        );
    }
    
    /**
     * 内联兜底错误页（429.html 缺失时使用）
     */
    private function fallbackErrorHtml(int $retryAfter, int $reason): string
    {
        return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>429 - 访问过于频繁</title>'
            . '<meta http-equiv="refresh" content="' . $retryAfter . '"></head>'
            . '<body style="margin:0;font:16px/1.7 system-ui,-apple-system,\'Microsoft YaHei\',sans-serif;'
            . 'background:#0f1218;color:#e8ecf3"><div style="max-width:520px;margin:12vh auto;padding:28px 32px;'
            . 'text-align:center"><h1 style="font-size:20px;margin:0 0 12px">访问过于频繁</h1>'
            . '<p style="margin:0 0 8px;color:#8a93a6">请稍后再试，本页将自动刷新。</p>'
            . '<p style="margin:0;color:#6f7889;font-size:14px">剩余 <b style="color:#ffb454">'
            . $retryAfter . '</b> 秒</p>'
            . '<p style="margin:14px 0 0;color:#4d5567;font-size:12px">T' . $reason . '</p>'
            . '</div></body></html>';
    }
    
    /**
     * 是否数据请求（XHR / format=json|xml / Accept: application/json）
     * 播放页弹幕 ?danmu-list.html?...&format=xml 走此分支，避免前端把整页 HTML 当弹幕解析
     */
    private function isDataRequest(): bool
    {
        // api.php（cron/rsync/商店推送，token 鉴权）协议面一律 JSON，不吃 HTML 错误页
        if ('api.php' === $this->requestBasename()) return true;
        
        $xrw = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
        if ($xrw === 'xmlhttprequest') return true;
        
        $format = strtolower((string)($_GET['format'] ?? $_REQUEST['format'] ?? ''));
        if ($format === 'json' || $format === 'xml') return true;
        
        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        return $accept !== '' && str_contains($accept, 'application/json');
    }
    
    /**
     * 记录一次违规并返回 24 小时内的累计次数（供阶梯惩罚升级）。
     * 加一与读取是同一次原子操作：此前先读缓存再写回，并发违规互相覆盖，惩罚升不上去。
     * @return int 累计次数，至少为 1（计数无处可存时按首次处理）
     */
    private function recordViolation(string $bucket): int
    {
        if (!class_exists('\\App\\Service\\System\\ThrottleService')) return 1;
        return \App\Service\System\ThrottleService::hit('mw_viol', 'violation:' . $bucket, 86400) ?? 1;
    }
}
