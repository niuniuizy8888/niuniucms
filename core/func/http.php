<?php
/**
 * HTTP/cURL 请求与出站安全闸（本文件实际函数：http_get / _curl_setup / https_post /
 * outbound_* 闸族 / http_url_resolve / https_request_multi / http_download_to_file）
 * 从 core/func/misc.php 拆分而来，由 core/core.php 在 misc.php 后加载。
 * 注：https_request() 仍在 core/func/misc.php（经 _curl_setup 过同一道闸），save_image()/http_post()/
 * https_get()/http_multi_get() 本仓不存在，勿再按旧清单去找。
 */
if (!function_exists('outbound_default_ua')) {
    /**
     * 出站统一 User-Agent：默认采用固定的桌面浏览器标准 UA（兼容第三方资源站 WAF），
     * 可通过 conf['outbound_ua'] 覆盖，禁止透传当前访客的真实 HTTP_USER_AGENT。
     */
    function outbound_default_ua(): string
    {
        $conf = function_exists('_SERVER') ? _SERVER('conf') : null;
        if (!is_array($conf)) {
            $conf = (isset($GLOBALS['conf']) && is_array($GLOBALS['conf'])) ? $GLOBALS['conf'] : array();
        }
        if (!empty($conf['outbound_ua']) && is_string($conf['outbound_ua'])) {
            $custom = trim((string)preg_replace('/[\r\n\x00-\x1F\x7F]+/', ' ', $conf['outbound_ua']));
            if ($custom !== '') return $custom;
        }
        return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    }
}

function http_get($url, $cookie = '', $timeout = 30, $times = 3, $context = '')
{
    // Streams resolve the hostname again after validation; require IP-pinned cURL.
    if (!extension_loaded('curl')) return FALSE;
    return https_post($url, '', $cookie, $timeout, 'GET', $context);
}
/**
 * Shared cURL setup: initializes handle with common options.
 * Callers should set HEADER, USERAGENT, method-specific options, and execute.
 */
function _curl_setup($url, $context = '') {
    // SSRF 防护：出站 URL 统一校验（scheme + DNS 解析 + 内网 IP 拦截），失败返回 FALSE
    $pinned = NULL;
    if (!extension_loaded('curl') || !outbound_url_safe($url, TRUE, $pinned, $context)) return FALSE;
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    if (!empty($pinned)) curl_setopt($ch, CURLOPT_RESOLVE, $pinned);
    if (class_exists('\CURLFile')) {
        curl_setopt($ch, CURLOPT_SAFE_UPLOAD, true);
    } else {
        defined('CURLOPT_SAFE_UPLOAD') and curl_setopt($ch, CURLOPT_SAFE_UPLOAD, false);
    }
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
    // SSRF 防护：禁止重定向到内网地址
    curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
    // TLS 校验无条件配置（覆盖 http→https 跳转），且缺省 fail-closed 开启证书校验
    $cfg = function_exists('_SERVER') ? _SERVER('conf') : NULL;
    if (!is_array($cfg)) $cfg = (isset($GLOBALS['conf']) && is_array($GLOBALS['conf'])) ? $GLOBALS['conf'] : array();
    $ssl_verify = array_key_exists('ssl_verify', $cfg) ? !empty($cfg['ssl_verify']) : true;
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $ssl_verify);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $ssl_verify ? 2 : 0);
    curl_setopt($ch, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
    curl_setopt($ch, CURLOPT_ENCODING, 'gzip');
    return $ch;
}

/**
 * HTTPS GET请求（委托给 https_post）
 * @param string $url 请求地址
 * @param string $cookie Cookie字符串
 * @param int $timeout 超时时间（秒）
 * @param int $times 重试次数
 * @return string|false 响应内容
 */
function https_post($url, $post = '', $cookie = '', $timeout = 30, $method = 'POST', $context = '')
{
    if (!extension_loaded('curl')) return FALSE;
    $context = outbound_request_context($url, $context);
    $ch = _curl_setup($url, $context);
    if (FALSE === $ch) return FALSE;
    is_array($post) and $post = http_build_query($post);
    is_array($cookie) and $cookie = http_build_query($cookie);
    $cookie = preg_replace('/[\r\n\0]/', '', (string)$cookie); // 换行会在请求里多写出一个头
    curl_setopt($ch, CURLOPT_HEADER, false);
    curl_setopt($ch, CURLOPT_USERAGENT, outbound_default_ua());
    if ('POST' === $method) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    }
    $header = array('Content-type: application/x-www-form-urlencoded', 'X-Requested-With: XMLHttpRequest');
    $cookie and $header[] = "Cookie: $cookie";
    curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    $data = outbound_curl_exec($ch, $url, $timeout, 5, FALSE, 8 * 1048576, $context);
    if (FALSE === $data) return FALSE;
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($http_code >= 400) return xn_error(-1, "HTTP Error: {$http_code}");
    return $data;
}
// 并发 HTTP 请求实现见本文件下方的 https_request_multi()：
//   · 复用 _curl_setup / outbound_url_safe / http_url_resolve 三个内部辅助函数；
//   · 循环用 curl_multi_select(0.5) 阻塞等待；
//   · 带逐跳重定向 SSRF 复查、CURLOPT_RESOLVE 固定已校验 IP、单响应体上限。

/**
 * IPv4 出站安全：显式网段表拒绝内网/保留/链路本地/CGNAT/文档/组播/广播
 * （不依赖 filter_var NO_PRIV/NO_RES 的版本实现差异）
 */
function outbound_ipv4_safe($ip)
{
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return FALSE;
    $long = sprintf('%u', ip2long($ip));
    if ($long <= 0x00FFFFFF) return FALSE;                          // 0.0.0.0/8
    if ($long >= 0x0A000000 && $long <= 0x0AFFFFFF) return FALSE;   // 10.0.0.0/8
    if ($long >= 0x7F000000 && $long <= 0x7FFFFFFF) return FALSE;   // 127.0.0.0/8
    if ($long >= 0xA9FE0000 && $long <= 0xA9FEFFFF) return FALSE;   // 169.254.0.0/16 链路本地
    if ($long >= 0xAC100000 && $long <= 0xAC1FFFFF) return FALSE;   // 172.16.0.0/12
    if ($long >= 0xC0A80000 && $long <= 0xC0A8FFFF) return FALSE;   // 192.168.0.0/16
    if ($long >= 0x64400000 && $long <= 0x647FFFFF) return FALSE;   // 100.64.0.0/10 CGNAT
    if ($long >= 0xC0000000 && $long <= 0xC00000FF) return FALSE;   // 192.0.0.0/24 IETF 协议保留（RFC 6890）
    if ($long >= 0xC0000200 && $long <= 0xC00002FF) return FALSE;   // 192.0.2.0/24 文档
    if ($long >= 0xC6120000 && $long <= 0xC613FFFF) return FALSE;   // 198.18.0.0/15 benchmark
    if ($long >= 0xC6336400 && $long <= 0xC63364FF) return FALSE;   // 198.51.100.0/24 文档
    if ($long >= 0xCB007100 && $long <= 0xCB0071FF) return FALSE;   // 203.0.113.0/24 文档
    if ($long >= 0xE0000000 && $long <= 0xFFFFFFFF) return FALSE;   // 224.0.0.0/4 组播 + 240.0.0.0/4 保留/广播
    return TRUE;
}

/**
 * IPv6 出站安全：拒绝回环/ULA/链路本地/组播/文档段/IPv4 内嵌
 */
function outbound_ipv6_safe($ip)
{
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) return FALSE;
    $ip = strtolower(trim($ip, '[]'));
    if ($ip === '::' || $ip === '::1') return FALSE;
    $bin = @inet_pton($ip);
    if (FALSE === $bin || strlen($bin) !== 16) return FALSE;
    // 修复（SSRF 绕过）：此前仅拦点分 v4-mapped 文本形态，hex 形态（::ffff:7f00:1）与
    // IPv4-兼容/::/96、NAT64 64:ff9b::/96、6to4 2002::/16、Teredo 2001::/32 全部穿透。统一在字节层解码内嵌 v4。
    $embedded = outbound_v6_embedded4($bin);
    if (NULL !== $embedded) {
        return outbound_ipv4_safe($embedded);
    }
    $b0 = ord($bin[0]);
    if (($b0 & 0xFE) === 0xFC) return FALSE;                                  // fc00::/7 ULA
    if ($b0 === 0xFE && (ord($bin[1]) & 0xC0) === 0x80) return FALSE;         // fe80::/10 链路本地
    if ($b0 === 0xFE && (ord($bin[1]) & 0xC0) === 0xC0) return FALSE;         // fec0::/10 废弃站点本地
    if ($b0 === 0xFF) return FALSE;                                           // ff00::/8 组播
    if ($b0 === 0x01 && ord($bin[1]) === 0x00 && substr($bin, 2, 6) === "\x00\x00\x00\x00\x00\x00") return FALSE; // 100::/64 discard RFC 6666
    if ($b0 === 0x00 && ord($bin[1]) === 0x64 && ord($bin[2]) === 0xFF && ord($bin[3]) === 0x9B && ord($bin[4]) === 0x00 && ord($bin[5]) === 0x01) return FALSE; // 64:ff9b:1::/48 local NAT64
    if ($b0 === 0x20 && ord($bin[1]) === 0x01 && ord($bin[2]) === 0x0D && ord($bin[3]) === 0xB8) return FALSE; // 2001:db8::/32 文档
    return TRUE;
}

/**
 * 从 16 字节 IPv6 地址解码内嵌 IPv4（无内嵌形态返回 NULL）
 * 覆盖：::ffff:a.b.c.d/96 mapped、::ffff:0:a.b.c.d/96 translated、::a.b.c.d/96 compat、64:ff9b::/96 NAT64、2002::/16 6to4、2001::/32 Teredo
 */
function outbound_v6_embedded4($bin)
{
    $o = array();
    for ($i = 0; $i < 16; $i++) {
        $o[$i] = ord($bin[$i]);
    }
    $zeroRun = function ($from, $to) use ($o) {
        for ($i = $from; $i <= $to; $i++) {
            if ($o[$i] !== 0) return FALSE;
        }
        return TRUE;
    };
    // IPv4-mapped（::ffff:x）与 IPv4-compatible（::x，已废弃但解析器仍接受）
    if ($o[0] === 0x00 && $zeroRun(1, 9) && (($o[10] === 0xFF && $o[11] === 0xFF) || ($o[10] === 0x00 && $o[11] === 0x00))) {
        return sprintf('%d.%d.%d.%d', $o[12], $o[13], $o[14], $o[15]);
    }
    // IPv4-translated（::ffff:0:a.b.c.d/96，RFC 2765）
    if ($zeroRun(0, 7) && $o[8] === 0xFF && $o[9] === 0xFF && $o[10] === 0x00 && $o[11] === 0x00) {
        return sprintf('%d.%d.%d.%d', $o[12], $o[13], $o[14], $o[15]);
    }
    // NAT64 well-known 前缀 64:ff9b::/96
    if ($o[0] === 0x00 && $o[1] === 0x64 && $o[2] === 0xFF && $o[3] === 0x9B && $zeroRun(4, 11)) {
        return sprintf('%d.%d.%d.%d', $o[12], $o[13], $o[14], $o[15]);
    }
    // 6to4 2002::/16：字节 2-5 即内嵌 IPv4
    if ($o[0] === 0x20 && $o[1] === 0x02) {
        return sprintf('%d.%d.%d.%d', $o[2], $o[3], $o[4], $o[5]);
    }
    // Teredo 2001::/32：末尾 4 字节按位取反为客户端 IPv4
    if ($o[0] === 0x20 && $o[1] === 0x01 && $o[2] === 0x00 && $o[3] === 0x00) {
        return sprintf('%d.%d.%d.%d', 255 - $o[12], 255 - $o[13], 255 - $o[14], 255 - $o[15]);
    }
    return NULL;
}

/**
 * 是否是会被 inet_aton 当成 IPv4 的数字主机：点分十进制、八进制（0177.0.0.1）、十六进制（0x7f000001）、
 * 十进制大整数（2130706433）、两/三段简写（127.1）。不含尾点，调用方先去掉再判断。
 */
function outbound_host_numeric(string $host): bool
{
    return 1 === preg_match('/^(?:0x[0-9a-f]+|\d+)(?:\.(?:0x[0-9a-f]+|\d+))*$/i', $host) || false !== @ip2long($host);
}

/**
 * 出站主机名形态：中括号里的 IPv6 字面量，或点分的 ASCII 标签（下划线放行，容器内部服务名会用到）。
 * - 只收 ASCII 字面形态：cURL 会解码 %xx、把非 ASCII 转成 punycode，实际连接的域名就不再是校验过的那个；中文域名须填 xn-- 形式。
 * - 标签不得为空，也不得以 `-` 开头：CURLOPT_RESOLVE 里 `-host:port` 是「删除这条记录」，IP 固定会悄悄失效。
 * - 尾点默认拒绝：cURL 7.82 之前会去掉它、之后保留，校验和固定的写法与实际连接的可能对不上。
 *   $allowRootDot 给不解析、不固定 IP 的纯形态检查用；数字主机带尾点（127.0.0.1.）任何情况下都拒绝。
 */
function outbound_host_shape_ok(string $host, bool $allowRootDot = false): bool
{
    if (!preg_match('/^(?:\[[0-9A-Fa-f:.]+\]|(?!-)[A-Za-z0-9_-]+(?:\.(?!-)[A-Za-z0-9_-]+)*\.?)$/D', $host)) return false;
    if (!str_ends_with($host, '.')) return true;
    return $allowRootDot && !outbound_host_numeric(rtrim($host, '.'));
}

/**
 * 主机解析为全部 A/AAAA 记录（防 gethostbyname 单记录漏检）
 * @return array|false IP 列表；解析失败返回 false（fail-closed）
 */
function outbound_host_ips($host)
{
    $host = trim((string)$host, '[]');
    // 判断数字主机要先去掉尾点：127.0.0.1.、127.1. 过不了 filter_var，会被当成域名送去解析
    $checkHost = rtrim($host, '.');
    if ($checkHost === '') return FALSE;
    if (filter_var($checkHost, FILTER_VALIDATE_IP)) return $checkHost === $host ? array($host) : FALSE;
    // 安全加固：拒绝非标准写法的数字 IPv4，
    // 消除 PHP filter_var 与 libcurl inet_aton 归一化差异配合 resolv.conf search 域造成的 SSRF 绕过面
    if (outbound_host_numeric($checkHost)) {
        return FALSE;
    }
    $ips = array();
    if (function_exists('dns_get_record')) {
        // 对含点域名优先附加尾点（FQDN）查询，防止操作系统 search 域拼接泛解析劫持；无命中且具备标准字母顶级域时再回退原串
        $candidates = str_contains($host, '.') ? array(rtrim($host, '.') . '.') : array($host);
        if (str_contains($host, '.') && preg_match('/\.[a-zA-Z]{2,}$/', rtrim($host, '.'))) {
            $candidates[] = rtrim($host, '.');
        }
        foreach ($candidates as $queryHost) {
            foreach (array('A', 'AAAA') as $type) {
                $recs = @dns_get_record($queryHost, constant('DNS_' . $type));
                if (!is_array($recs)) continue;
                foreach ($recs as $r) {
                    if ('A' === $type && !empty($r['ip'])) $ips[] = $r['ip'];
                    if ('AAAA' === $type && !empty($r['ipv6'])) $ips[] = $r['ipv6'];
                }
            }
            if (!empty($ips)) break;
        }
    }
    if (empty($ips)) {
        $ip = @gethostbyname($host);
        if (is_string($ip) && $ip !== $host && false !== filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ips[] = $ip;
        }
    }
    return empty($ips) ? FALSE : array_values(array_unique($ips));
}

/**
 * 出站内网/保留段拦截开关（安全审查 M-3：出厂默认拦截）
 *
 * 取值来源（任一命中即生效）：conf['outbound_block_private']（config.php / config.default.php）。
 *   · 1（config.default 出厂默认 / 新安装写入）⇒ 内网/回环/链路本地/保留段拒绝（见 outbound_ipv4_safe/
 *     outbound_ipv6_safe）；显式商店请求经 outbound_request_context 精确来源校验后豁免，商店推送/更新不受影响。
 *   · 0 ⇒ 一律放行（内网 ES、内网采集源等需要时由管理员显式配置）。
 * **不随开关变化的硬约束**：scheme 只允许 http/https、必须含 host、DNS 解析失败 fail-closed、
 * 重定向逐跳复查、CURLOPT_RESOLVE 固定已校验 IP；所有出站仍必须经 outbound_url_safe() 统一入口
 * （红线不变：不得新增绕过本入口的出站点）。
 */
function outbound_block_private()
{
    $conf = function_exists('_SERVER') ? _SERVER('conf') : NULL;
    if (!is_array($conf) || !array_key_exists('outbound_block_private', $conf)) {
        // 兼容：容器未注入 conf 时（CLI 探针/单元用例）回落到全局 $conf
        $conf = (isset($GLOBALS['conf']) && is_array($GLOBALS['conf'])) ? $GLOBALS['conf'] : NULL;
    }
    // 上线前审计 INFRA-02：默认拦截。outbound_block_private=0 被忽略，除非显式危险开关
    // outbound_allow_private_override=1（不出现在常规后台表单；需改配置文件）。
    if (!is_array($conf)) return true;
    if (!empty($conf['outbound_block_private'])) return true;
    if (!empty($conf['outbound_allow_private_override'])) return false;
    return true;
}

/** Canonical origin used only for explicitly trusted service requests. */
function outbound_origin($url)
{
    $p = is_string($url) ? @parse_url($url) : FALSE;
    if (!$p || empty($p['host']) || isset($p['user']) || isset($p['pass'])) return '';
    $scheme = strtolower((string)($p['scheme'] ?? ''));
    if (!in_array($scheme, array('http', 'https'), TRUE)) return '';
    $port = isset($p['port']) ? (int)$p['port'] : ('https' === $scheme ? 443 : 80);
    return $scheme . '://' . strtolower(trim($p['host'], '[]')) . ':' . $port;
}

/**
 * Only cloud-specific and Elasticsearch call sites may request a context. Exact scheme,
 * host and port must match cloud_api ('cloud') or es_private_origin ('es'); both live in the
 * config file only. Ordinary collection/image requests pass no context.
 * Callers keep the returned value across redirects: once lost, it stays lost.
 */
function outbound_request_context($url, $context = '')
{
    $keys = array('cloud' => 'cloud_api', 'es' => 'es_private_origin');
    if (!isset($keys[$context])) return '';
    $conf = function_exists('_SERVER') ? _SERVER('conf') : NULL;
    $origin = outbound_origin($url);
    $trusted = is_array($conf) ? outbound_origin($conf[$keys[$context]] ?? '') : '';
    return '' !== $origin && $origin === $trusted ? $context : '';
}

/**
 * 出站 URL 安全校验（SSRF 防护统一入口）
 * 内网/保留段拦截由 outbound_block_private() 决定是否生效（出厂默认拦截，安全审查 M-3）；
 * 无论开关如何，scheme/host 形状闸与 DNS 解析 fail-closed 都恒生效，并回填 $resolved 供 IP 固定。
 * @param string $url 目标 URL
 * @param bool $resolve_dns 是否解析 DNS 校验 IP（默认 true）
 * @return bool true=安全放行；false=拒绝（scheme 非法/host 缺失/解析失败/开关开启时命中内网保留地址且非可信主机）
 */
function outbound_url_safe($url, $resolve_dns = TRUE, &$resolved = NULL, $context = '')
{
    if (!is_string($url) || $url === '') return FALSE;
    // 拒绝控制字符、空白、反斜杠与 user:pass@，防止 parse_url 与 libcurl 解析差异
    if (preg_match('/[\x00-\x20\x7F\\\\]/', $url)) return FALSE;
    $parsed = @parse_url($url);
    if (!$parsed || empty($parsed['scheme']) || empty($parsed['host']) || isset($parsed['user']) || isset($parsed['pass'])) return FALSE;
    if (!in_array(strtolower($parsed['scheme']), array('http', 'https'), TRUE)) return FALSE;
    // 主机名写法必须与 cURL 实际连接的一致，否则下面的校验和 IP 固定都落空；不解析时没有固定记录要对，域名的尾点可以留
    if (!outbound_host_shape_ok($parsed['host'], !$resolve_dns)) return FALSE;
    $port = isset($parsed['port']) ? intval($parsed['port']) : ('https' === strtolower($parsed['scheme']) ? 443 : 80);
    if ($port < 1 || $port > 65535) return FALSE;
    if (!$resolve_dns) return TRUE;
    $ips = outbound_host_ips($parsed['host']);
    if (FALSE === $ips) return FALSE; // 解析失败 fail-closed
    $hostname = strtolower(trim($parsed['host'], '[]'));
    $block_private = outbound_block_private();
    $trusted = !$block_private || '' !== outbound_request_context($url, $context);
    $resolved = array();
    $v4 = array();
    $v6 = array();
    foreach ($ips as $ip) {
        if (!$trusted) {
            if (!str_contains($ip, ':')) {
                if (!outbound_ipv4_safe($ip)) return FALSE;
            } else {
                if (!outbound_ipv6_safe($ip)) return FALSE;
            }
        }
        if (!str_contains($ip, ':')) {
            $v4[] = $ip;
        } else {
            $v6[] = $ip;
        }
    }
    $pick = !empty($v4) ? $v4 : $v6;
    $addrList = array();
    foreach ($pick as $ip) {
        $addrList[] = !str_contains($ip, ':') ? $ip : '[' . trim($ip, '[]') . ']';
    }
    // 已为标准 IP 字面量（尤其 [IPv6]）时 libcurl 直连字面量无 DNS 解析，无需塞入 CURLOPT_RESOLVE（且裸 IPv6 含冒号会导致 RESOLVE 语法错误）
    if (!empty($addrList) && false === filter_var($hostname, FILTER_VALIDATE_IP)) {
        // libcurl 要求同一 host:port 的多地址合并在单条逗号分隔记录中
        $resolved[] = $hostname . ':' . $port . ':' . implode(',', array_unique($addrList));
    }
    return TRUE;
}

/**
 * 手动跟随重定向执行（每跳复查目标 URL 的 SSRF 安全性）
 * @param resource $ch 已初始化的 curl handle（FOLLOWLOCATION 应为 false）
 * @param string $url 起始 URL（按引用更新为最终 URL）
 * @param int $timeout 整次请求的时间预算（秒），所有跳转和域名解析共用，不会每跳重新计时；0 不限时
 * @param int $max_redirects 最大跟随跳数（默认 5）
 * @param bool $msMode TRUE=$timeout 的单位是**毫秒**（如安装上报 500ms），每跳按剩余毫秒数设置超时；
 *                     不能改用秒级选项，那会把 500ms 变成 500 秒，挂住 FPM worker。
 * @param int $maxBytes 解压后的单响应体上限；0 使用 8MB 默认值
 * @param string $context 仅显式商店调用传 cloud；离开商店来源后不可恢复
 * @return string|false 响应体；校验失败或超过限制返回 false
 */
function outbound_curl_exec(&$ch, &$url, $timeout, $max_redirects = 5, $msMode = FALSE, $maxBytes = 8388608, $context = '')
{
    // cURL passes decompressed chunks to WRITEFUNCTION; progress counters measure
    // compressed transfer bytes and cannot enforce a memory limit.
    $maxBytes = (int)$maxBytes > 0 ? (int)$maxBytes : 8 * 1048576;
    $context = outbound_request_context($url, $context);
    $body = '';
    curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($handle, $chunk) use (&$body, $maxBytes) {
        $length = strlen($chunk);
        if ($length > $maxBytes - strlen($body)) return 0;
        $body .= $chunk;
        return $length;
    });
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    $timeout = (int)$timeout;
    $deadline = $timeout > 0 ? microtime(TRUE) + ($msMode ? $timeout / 1000 : $timeout) : 0;
    for ($i = 0; $i <= $max_redirects; $i++) {
        $context = outbound_request_context($url, $context);
        $pinned = NULL;
        if (!outbound_url_safe($url, TRUE, $pinned, $context)) return FALSE;
        if (!empty($pinned)) curl_setopt($ch, CURLOPT_RESOLVE, $pinned);
        curl_setopt($ch, CURLOPT_URL, $url);
        if ($deadline) {
            $rem = $deadline - microtime(TRUE);
            if ($rem <= 0) return FALSE;
            if ($msMode) {
                $hopTimeout = max(1, (int)ceil($rem * 1000));
                curl_setopt($ch, CURLOPT_TIMEOUT_MS, $hopTimeout);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, min(10000, $hopTimeout));
            } else {
                $hopTimeout = max(1, (int)ceil($rem));
                curl_setopt($ch, CURLOPT_TIMEOUT, $hopTimeout);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(10, $hopTimeout));
            }
        }
        $body = '';
        if (FALSE === curl_exec($ch)) return FALSE;
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $next = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        if (!in_array($code, array(301, 302, 303, 307, 308), TRUE) || empty($next)) return $body;
        if ($i === $max_redirects) return FALSE;
        if (!preg_match('#^https?://#i', $next)) $next = http_url_resolve($url, $next);
        // 商店受信通道严禁 HTTPS -> HTTP 重定向降级
        if ('cloud' === $context && 0 === stripos($url, 'https://') && 0 !== stripos($next, 'https://')) {
            return FALSE;
        }
        // 301/302/303 跳转转为 GET 并清空 POST 载荷，防止令牌/表单体被转发至重定向目标
        if (in_array($code, array(301, 302, 303), TRUE)) {
            // 顺序不能反：设置 POSTFIELDS 会让 cURL 重新切回 POST，HTTPGET 必须最后设置
            curl_setopt($ch, CURLOPT_POSTFIELDS, '');
            curl_setopt($ch, CURLOPT_HTTPGET, true);
        }
        // 跨源跳转剥离 Cookie / Authorization 头；跨源 307/308 同步清空 POST 载荷转为 GET，防敏感表单体跨域泄露
        if (outbound_origin($next) !== outbound_origin($url)) {
            curl_setopt($ch, CURLOPT_COOKIE, '');
            curl_setopt($ch, CURLOPT_HTTPHEADER, array('Cookie:', 'Authorization:'));
            if (in_array($code, array(307, 308), TRUE)) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, '');
                curl_setopt($ch, CURLOPT_HTTPGET, true);
            }
        }
        $url = $next;
    }
    return FALSE;
}

/**
 * 相对 URL 解析（RFC 3986 简化版：路径/查询拼接）
 */
function http_url_resolve($base, $relative)
{
    $bp = @parse_url($base);
    if (!$bp || empty($bp['scheme']) || empty($bp['host'])) return $relative;
    if ($relative === '' || $relative[0] === '#') return $base;
    // 自带协议的地址原样返回：ftp:、file: 等由 outbound_url_safe() 拒绝，不能当成相对路径拼到来源站点上
    if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $relative)) return $relative;
    // //host/path 自带主机，只沿用 $base 的协议；必须先于下面的 / 开头判断，否则会被拼到 $base 主机后面
    if (str_starts_with($relative, '//')) return $bp['scheme'] . ':' . $relative;
    $scheme = $bp['scheme'] . '://' . $bp['host'];
    if (!empty($bp['port'])) $scheme .= ':' . $bp['port'];
    if ($relative[0] === '/') return $scheme . $relative;
    // 只有查询串时沿用来源的完整路径，末段文件名不能丢
    if ($relative[0] === '?') return $scheme . (isset($bp['path']) && $bp['path'] !== '' ? $bp['path'] : '/') . $relative;
    $path = isset($bp['path']) ? $bp['path'] : '/';
    $dir = preg_replace('#/[^/]*$#', '/', $path);
    if ($dir === '') $dir = '/';
    return $scheme . $dir . $relative;
}

/**
 * 并发 HTTP(S) 请求（采集性能专项）：curl_multi 并行下载多个 URL。
 * SSRF 语义与 https_request 完全一致——初始与**每个重定向跳**均经 outbound_url_safe 校验，
 * 并以 CURLOPT_RESOLVE 固定已校验 IP（消除 DNS 重绑定窗口）；禁自动跟随重定向。
 * 用途：采集导入时限量预取海报；未完成项保持 false，调用者不得绕过预算逐张重试。
 *
 * @param string[] $urls
 * @param int $timeout       单请求超时（秒）
 * @param int $max_redirects 最大重定向跳数
 * @param int $max_bytes     单响应体上限（超出即中止并记为失败，防内存膨胀）
 * @param int $concurrency   同时运行的请求数
 * @param int $max_total_bytes 整批响应体累计上限，包含失败和重定向响应已接收的字节
 * @param int $max_requests  整批最多处理的原始 URL 数；整批时间限制为 timeout + 10 秒
 * @return array<string,string|false> 原始 URL => 响应体；被拒/失败为 false
 */
function https_request_multi(array $urls, $timeout = 10, $max_redirects = 5, $max_bytes = 3145728, $concurrency = 4, $max_total_bytes = 25165824, $max_requests = 100)
{
    $result = array();
    $urls = array_values(array_unique(array_filter(array_map('strval', $urls), function ($u) {
        return '' !== $u && preg_match('#^https?://#i', $u);
    })));
    if (empty($urls)) return $result;
    foreach ($urls as $u) $result[$u] = false;
    if (!extension_loaded('curl')) return $result;
    $mh = curl_multi_init();
    if (!$mh) return $result;

    $timeout   = max(1, intval($timeout));
    $max_bytes = max(1024, intval($max_bytes));
    $concurrency = max(1, min(8, intval($concurrency)));
    $max_total_bytes = max(1024, intval($max_total_bytes));
    $max_requests = max(1, intval($max_requests));
    $max_redirects = max(0, intval($max_redirects));
    $queue = array_slice($urls, 0, $max_requests);
    $cursor = 0;
    $received_total = 0;
    $budget_exhausted = false;
    $deadline = microtime(true) + $timeout + 10;
    $keyOf = function ($ch) { return is_object($ch) ? spl_object_id($ch) : (int)$ch; };
    $meta = array();

    $spawn = function ($orig, $url, $redirects) use ($mh, &$meta, $timeout, $max_bytes, $max_total_bytes, &$received_total, &$budget_exhausted, $deadline, $keyOf) {
        $pinned = NULL;
        if (!outbound_url_safe($url, TRUE, $pinned)) return;
        $ch = _curl_setup($url);
        if (FALSE === $ch) return;
        $k = $keyOf($ch);
        // Track the handle before configuring it so exceptions also release it in finally.
        $meta[$k] = array('handle' => $ch, 'orig' => $orig, 'url' => $url, 'redirects' => (int)$redirects, 'body' => '', 'too_big' => false);
        if (!empty($pinned)) curl_setopt($ch, CURLOPT_RESOLVE, $pinned);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 0);
        curl_setopt($ch, CURLOPT_TIMEOUT, max(1, min($timeout, (int)ceil($deadline - microtime(true)))));
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(5, $timeout));
        curl_setopt($ch, CURLOPT_USERAGENT, outbound_default_ua());
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch2, $chunk) use (&$meta, $keyOf, $max_bytes, $max_total_bytes, &$received_total, &$budget_exhausted) {
            $k2 = $keyOf($ch2);
            if (!isset($meta[$k2])) return 0;
            $length = strlen($chunk);
            if ($budget_exhausted || $length > $max_total_bytes - $received_total) {
                $budget_exhausted = true;
                return -1;
            }
            // Count discarded response bodies too: failed/redirected requests cannot reset the budget.
            // 正好用满不算超出：最后一个响应可能已经收完，只是还没收到结束标记
            $received_total += $length;
            if (strlen($meta[$k2]['body']) + $length > $max_bytes) {
                $meta[$k2]['too_big'] = true;
                return -1;
            }
            $meta[$k2]['body'] .= $chunk;
            return $length;
        });
        curl_multi_add_handle($mh, $ch);
    };
    try {
        while (microtime(true) < $deadline && !$budget_exhausted) {
            while (count($meta) < $concurrency && $cursor < count($queue) && $received_total < $max_total_bytes && microtime(true) < $deadline) {
                $url = $queue[$cursor++];
                $spawn($url, $url, 0);
            }
            if (!$meta) break;
            if (curl_multi_exec($mh, $active) !== CURLM_OK) break;
            while (FALSE !== ($info = curl_multi_info_read($mh))) {
                $ch = $info['handle'];
                $k  = $keyOf($ch);
                if (!isset($meta[$k])) { curl_multi_remove_handle($mh, $ch); if (is_resource($ch)) curl_close($ch); continue; }
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $next = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
                $isRedirect = in_array($code, array(301, 302, 303, 307, 308), true);
                if (0 === $info['result'] && !$meta[$k]['too_big'] && $isRedirect && !empty($next)
                    && $meta[$k]['redirects'] < $max_redirects && !$budget_exhausted && microtime(true) < $deadline) {
                    if (!preg_match('#^https?://#i', $next)) $next = http_url_resolve($meta[$k]['url'], $next);
                    $pinned = NULL;
                    if (outbound_url_safe($next, TRUE, $pinned)) {
                        curl_multi_remove_handle($mh, $ch);
                        $meta[$k]['url'] = $next;
                        $meta[$k]['redirects']++;
                        $meta[$k]['body'] = '';
                        if (!empty($pinned)) curl_setopt($ch, CURLOPT_RESOLVE, $pinned);
                        curl_setopt($ch, CURLOPT_URL, $next);
                        curl_setopt($ch, CURLOPT_TIMEOUT, max(1, min($timeout, (int)ceil($deadline - microtime(true)))));
                        curl_multi_add_handle($mh, $ch);
                        continue;
                    }
                }
                if (0 === $info['result'] && !$meta[$k]['too_big'] && $code >= 200 && $code < 300) {
                    $result[$meta[$k]['orig']] = $meta[$k]['body'];
                }
                curl_multi_remove_handle($mh, $ch);
                if (is_resource($ch)) curl_close($ch);
                unset($meta[$k]);
            }
            if (!$meta && $cursor >= count($queue)) break;
            if ($meta && !$budget_exhausted && microtime(true) < $deadline) curl_multi_select($mh, 0.25);
        }
    } finally {
        // Deadline, byte budget, curl errors and exceptions all release unfinished transfers.
        foreach ($meta as $entry) {
            curl_multi_remove_handle($mh, $entry['handle']);
            if (is_resource($entry['handle'])) curl_close($entry['handle']);
        }
        $meta = array();
        curl_multi_close($mh);
    }
    return $result;
}

/**
 * 流式下载到文件（远程 ZIP 链路的统一下载器）。
 *
 * 背景（代码审查 #1）：模板包 / 插件包 / 整包升级三条链路原先都是
 * `https_request()` 把整个响应体读进内存，**之后**才 `strlen()` 判 200MB 上限。
 * 那个上限在内存维度上毫无意义——被判超限时 200MB 已经驻留 PHP 内存，
 * 并发几个请求即打满 memory_limit；且 `fwrite(fopen(...))` 无错误检查，
 * 写盘失败会静默留下空文件，把下游的「不是 zip」伪装成下载成功。
 *
 * 本下载器把上限前置到**传输过程**：写回调按块累加，一旦超过 $max_bytes 立即
 * 返回 -1 中止该次 curl 传输（对齐 https_request_multi 的既有做法），
 * 因此内存峰值只有单块大小（约 16KB × 并发数），与包体大小无关。
 *
 * 安全语义与 https_request 完全一致：
 *   - 初始与**每个重定向跳**均经 outbound_url_safe()（scheme + DNS + 内网段）
 *   - CURLOPT_RESOLVE 固定已校验 IP，消除「校验与实际请求之间」的 DNS 重绑定窗口
 *   - scheme 限 http/https；禁自动跟随重定向，改手动逐跳复核
 *   - ssl_verify 生效（与 _curl_setup 同口径）
 *
 * 写盘采用「写临时文件 → 成功后 rename」：失败路径不会留下半截文件被误当成包；
 * 临时文件与目标同目录，保证 rename 原子（同一文件系统）。
 *
 * @param string $url           下载地址（内部仍会过 SSRF 闸）
 * @param string $destPath      落盘目标路径（需已确保父目录存在）
 * @param int    $maxBytes      包体上限（字节）；超出即中止并为该次传输记为 too_big
 * @param int    $timeout       单请求超时（秒）
 * @param int    $maxRedirects  最大重定向跳数
 * @param string $expectPrefix  期望的响应体起始字节（如 'PK'）；不匹配即失败。'' = 不检查
 * @param int    $totalTimeout  所有重定向共用的传输时间预算（秒）；0 保留逐请求超时
 * @return array{ok:bool,bytes:int,sha256:string,error:string,http_code:int}
 *         error 取值：ssrf（地址不合法、解析失败或指向内网）/ host_not_allowed / open_failed
 *                     / http_error（最终状态码不是 2xx）/ https_downgrade_blocked / empty / too_big
 *                     / prefix_mismatch / transfer_failed / timeout / write_failed / rename_failed / ok
 */
function http_download_to_file($url, $destPath, $maxBytes = 209715200, $timeout = 60, $maxRedirects = 5, $expectPrefix = '', $totalTimeout = 0, $context = '', $allowedHosts = array())
{
    $fail = function ($error, $bytes = 0, $code = 0) {
        return array('ok' => FALSE, 'bytes' => (int)$bytes, 'sha256' => '', 'error' => $error, 'http_code' => (int)$code);
    };

    $url = trim((string)$url);
    if ('' === $url || !preg_match('~^https?://~i', $url)) return $fail('ssrf');
    if (!extension_loaded('curl')) return $fail('ssrf');

    $maxBytes = max(1024, (int)$maxBytes);
    $timeout  = max(1, (int)$timeout);
    $expectPrefix = (string)$expectPrefix;

    $deadline = $totalTimeout > 0 ? microtime(TRUE) + (int)$totalTimeout : 0;
    $allowedHosts = is_array($allowedHosts) ? array_values(array_filter(array_map(static function ($h) {
        return strtolower(rtrim(trim((string)$h), '.'));
    }, $allowedHosts))) : array();
    $hostAllowed = static function ($target) use ($allowedHosts) {
        if (!$allowedHosts) return TRUE;
        $host = strtolower(rtrim((string)parse_url($target, PHP_URL_HOST), '.'));
        foreach ($allowedHosts as $ah) {
            if ($host === $ah || ('' !== $host && substr($host, -strlen('.' . $ah)) === '.' . $ah)) return TRUE;
        }
        return FALSE;
    };
    // 起始地址先过检查再建临时文件：被拒绝的请求不会碰目标目录
    $context = outbound_request_context($url, $context);
    $pinned = NULL;
    if (!$hostAllowed($url)) return $fail('host_not_allowed');
    if (!outbound_url_safe($url, TRUE, $pinned, $context)) return $fail('ssrf');

    $tmpPath = $destPath . '.' . bin2hex(random_bytes(6)) . '.part';
    $fp = @fopen($tmpPath, 'wb');
    if (!$fp) return $fail('open_failed');

    $bytes     = 0;
    $tooBig    = FALSE;
    $writeFail = FALSE;
    $hashCtx   = hash_init('sha256');
    $prefix    = '';
    $code      = 0;
    $current   = $url;
    $success   = FALSE;
    $lastErr   = '';
    $storeSig  = '';
    $storeSigExp = 0;
    $errno = 0;

    for ($hop = 0; $hop <= $maxRedirects; $hop++) {
        $storeSig = '';
        $storeManifestSig = '';
        $storeSigExp = 0;
        if ($hop > 0) {
            if ($deadline && microtime(TRUE) >= $deadline) { $errno = CURLE_OPERATION_TIMEDOUT; break; }
            if (!$hostAllowed($current)) { $lastErr = 'host_not_allowed'; break; }
            $context = outbound_request_context($current, $context);
            $pinned = NULL;
            if (!outbound_url_safe($current, TRUE, $pinned, $context)) { $lastErr = 'ssrf'; break; }
        }
        $remaining = $deadline ? (int)ceil($deadline - microtime(TRUE)) : $timeout;
        if ($remaining <= 0) { $errno = CURLE_OPERATION_TIMEDOUT; break; }

        $ch = curl_init();
        if (FALSE === $ch) break;
        $opts = array(
            CURLOPT_URL => $current,
            CURLOPT_RETURNTRANSFER => FALSE,
            CURLOPT_HEADER => FALSE,
            CURLOPT_FOLLOWLOCATION => FALSE,   // 逐跳手动校验
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => min($timeout, $remaining),
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout, $remaining),
            CURLOPT_NOSIGNAL => TRUE,
            CURLOPT_USERAGENT => 'NiuNiuCms/1.0 (+package-download)',
            CURLOPT_WRITEFUNCTION => function ($ch2, $chunk) use (&$bytes, &$tooBig, &$writeFail, &$hashCtx, &$prefix, $fp, $maxBytes) {
                $len = strlen($chunk);
                if ($bytes + $len > $maxBytes) { $tooBig = TRUE; return -1; } // 中止传输
                hash_update($hashCtx, $chunk);
                if (strlen($prefix) < 8) $prefix .= substr($chunk, 0, 8 - strlen($prefix));
                $w = @fwrite($fp, $chunk);
                if ($w === FALSE || $w < $len) { $writeFail = TRUE; return -1; }
                $bytes += $len;
                return $len;
            },
            // M-1（R4）：捕获商店随包下发的 Ed25519 签名头（覆盖包体 hex sha256），交由调用方 fail-closed 验签
            CURLOPT_HEADERFUNCTION => function ($ch2, $line) use (&$storeSig, &$storeManifestSig, &$storeSigExp) {
                $p = strpos($line, ':');
                if (FALSE === $p) return strlen($line);
                $name = substr($line, 0, $p);
                $val = trim(substr($line, $p + 1));
                if (0 === strcasecmp($name, 'X-Store-Sig')) {
                    $storeSig = $val;
                } elseif (0 === strcasecmp($name, 'X-Store-Manifest-Sig')) {
                    $storeManifestSig = $val;
                } elseif (0 === strcasecmp($name, 'X-Store-Sig-Exp')) {
                    $storeSigExp = preg_replace('/[^0-9]/', '', $val);
                }
                return strlen($line);
            },
        );
        if (!empty($pinned)) $opts[CURLOPT_RESOLVE] = $pinned;
        if (0 === strpos(strtolower($current), 'https://')) {
            $conf = function_exists('_SERVER') ? _SERVER('conf') : (isset($_SERVER['conf']) ? $_SERVER['conf'] : NULL);
            $verify = (is_array($conf) && array_key_exists('ssl_verify', $conf)) ? !empty($conf['ssl_verify']) : TRUE;
            $opts[CURLOPT_SSL_VERIFYPEER] = $verify;
            $opts[CURLOPT_SSL_VERIFYHOST] = $verify ? 2 : 0;
            $opts[CURLOPT_SSLVERSION] = CURL_SSLVERSION_TLSv1_2;
        }
        curl_setopt_array($ch, $opts);

        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $next = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $errno = curl_errno($ch);
        // 不调用 curl_close()：PHP 8.0 起它已无副作用，8.5 起发 Deprecated（每次下载刷一条告警）。
        // handle 由 GC 回收，与 outbound_curl_exec 的做法一致。

        // 主动中止（超限 / 写失败）：不是网络故障，按对应原因返回
        if ($tooBig || $writeFail) break;

        // HTTP 层错误：明确判失败。注意 curl 对 404/500 会把错误页当 body 写入，
        // 若不查状态码就会把错误页当成「下载成功」交给下游（原 https_request 即有此问题）。
        if ($code >= 400 || 0 === $code) {
            if ($ok === FALSE || $errno) break;
            $success = FALSE;
            break;
        }
        if (in_array($code, array(301, 302, 303, 307, 308), TRUE) && !empty($next)) {
            if (!preg_match('~^https?://~i', $next)) $next = http_url_resolve($current, $next);
            // 安全加固：禁止文件下载在重定向时从 HTTPS 降级到明文 HTTP
            if (0 === stripos($current, 'https://') && 0 !== stripos($next, 'https://')) {
                $lastErr = 'https_downgrade_blocked';
                $success = FALSE;
                break;
            }
            $current = $next;
            // A redirect body is not part of the final file or its signed digest.
            if (!@ftruncate($fp, 0) || !@rewind($fp)) { $writeFail = TRUE; break; }
            $bytes = 0;
            $prefix = '';
            $hashCtx = hash_init('sha256');
            continue; // 下一跳重新校验（含 DNS 与内网段）
        }
        if ($ok === FALSE || $errno) break;
        // 304、没有 Location 的 301/302 等：传输虽然正常，内容却不是要下载的文件
        if ($code < 200 || $code >= 300) { $lastErr = 'http_error'; break; }

        $success = TRUE;
        break;
    }

    if (!@fclose($fp)) {
        @unlink($tmpPath);
        return $fail('write_failed', $bytes, $code);
    }
    if ($tooBig) {
        @unlink($tmpPath);
        return $fail('too_big', $bytes, $code);
    }
    if ($writeFail) {
        @unlink($tmpPath);
        return $fail('write_failed', $bytes, $code);
    }
    if (!$success) {
        @unlink($tmpPath);
        return $fail($lastErr !== '' ? $lastErr : ($errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : ($code >= 400 ? 'http_error' : 'transfer_failed')), $bytes, $code);
    }
    if (0 === $bytes) {
        @unlink($tmpPath);
        return $fail('empty', 0, $code);
    }
    if ('' !== $expectPrefix && 0 !== strpos($prefix, $expectPrefix)) {
        @unlink($tmpPath);
        return $fail('prefix_mismatch', $bytes, $code);
    }
    if (!@rename($tmpPath, $destPath)) {
        @unlink($tmpPath);
        return $fail('rename_failed', $bytes, $code);
    }

    return array(
        'ok' => TRUE,
        'bytes' => (int)$bytes,
        'sha256' => hash_final($hashCtx),
        'error' => 'ok',
        'http_code' => (int)$code,
        'store_sig' => $storeSig,
        'store_manifest_sig' => $storeManifestSig,
        'store_sig_exp' => intval($storeSigExp),
    );
}
