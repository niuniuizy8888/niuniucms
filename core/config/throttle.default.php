<?php
/**
 * 限流的出厂默认值：防止暴力破解、CC 攻击、恶意爬虫。
 *
 * 随发行包和升级包分发，升级时会被覆盖，不要在这里改本站的设置。本站的设置在 throttle.php
 * （后台「设置 → 限速设置」保存到 data/），它写明的键覆盖这里的值；没有 throttle.php 时全部用这里的值。
 * 改动这里要同步 ThrottleMiddleware::FACTORY_DEFAULTS：本文件缺失时用那一份。
 */

return [
    // 总开关。关闭时 ThrottleMiddleware 直接放行全部请求，不计数也不封禁。
    // 注意：阈值会影响异步采集——商店 rsync-task worker 逐页回调本站 api.php，窗口过小或关掉令牌豁免
    // （api_token_exempt）时会出现 page fail / 任务「异常（error）」。改阈值前请先读后台「限速设置」页的红色提示。
    'enable' => true,

    // Session 限流（原 30/60 会误伤带轮询的播放页）
    'session_limit' => 90,      // 单 Session 在窗口内的最大请求数
    'session_window' => 60,     // Session 时间窗口（秒）

    // IP 限流（原 10/600 会误伤 NAT、宽带共享出口后面的正常用户；300/60 相当于持续 5 次/秒，超过任何真人行为，仍可挡 CC）
    'ip_limit' => 300,          // 单 IP 在窗口内的最大请求数
    'ip_window' => 60,          // IP 时间窗口（秒）

    // 浏览器带 cookie 时 nginx 页缓存不命中，每个页面请求都计数；播放页浏览一次 = 页面 + 弹幕接口两个请求。
    // 连续刷新约 45 次/分就到 Session 上限，之后 429 直到 60 秒窗口过去，这是设计行为。

    // 阶梯惩罚：第 n 次违规封禁 penalty_base * 6^(n-1) 秒，penalty_max 封顶
    'penalty_base' => 60,       // 首次速率违规封禁秒数（与 session_window 同量级）
    'penalty_max' => 300,       // 封禁上限（秒）；24 小时内重复违规最多封 5 分钟

    // api.php 机器通道。异步采集逐页回调 `?route=rsync`，一次任务数百上千页，套用下面的窗口会在第 31 页回 429
    'api_token_exempt' => true, // 持有效令牌的机器流量（计划任务、商店 worker、商店推送）不限流
    'api_limit' => 30,          // 没有令牌或令牌错误时，窗口内的最大请求数
    'api_window' => 600,        // 上者的时间窗口（秒）

    // 登录限流：同 IP 尝试次数，前台、后台分别计数
    'login_max' => 10,
    'login_window' => 300,      // 登录限流窗口（秒）

    // 注册限流
    'register_max' => 10,       // 同 IP 注册次数上限
    'register_window' => 3600,  // 注册限流窗口（秒）

    // 黑名单
    'verify_blacklist' => true, // 启用黑名单检查

    // 爬虫验证：开启后，User-Agent 含下方关键词的公网请求要通过 DNS 正反向核验（FCrDNS），不通过的返回 429。
    // 通过核验的爬虫和没有自称爬虫的普通访客，都照常受 Session / IP 限流
    'verify_robot' => false,    // 启用爬虫验证

    // 爬虫验证关键词。下面 7 个登记了反查域；自行添加的其他关键词无从核验，开启爬虫验证后含有它们的请求一律拒绝。
    // DuckDuckGo 官方只公布爬虫的 IP 列表，没有说明反查域名，真正的 DuckDuckBot 也可能被拒；需要它抓取时在后台删掉那一行即可
    'bot_list' => [
        'Googlebot',
        'Baiduspider',
        'bingbot',
        'YandexBot',
        'Sogou',
        '360Spider',
        'DuckDuckBot',
    ],

    // 仅真实后台入口豁免通用限流；机器接口按当前路由的有效令牌决定豁免。
    // 不支持 URL 前缀或文件扩展名豁免，避免重写后的前台动态请求绕过限流。
];
