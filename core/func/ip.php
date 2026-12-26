<?php
/**
 * IP 地址处理（ip/safe_long2ip/ip2long_v6/long2ip_v6）
 * 从 core/func/misc.php 拆分而来，由 core/core.php 在 misc.php 后加载
 */
/**
 * Cloudflare 官方边缘节点 IPv4 / IPv6 CIDR 网段（https://www.cloudflare.com/ips/）
 * @return array<int, string>
 */
function cloudflare_ip_cidrs(): array
{
    return array(
        // IPv4
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        // IPv6
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    );
}

/**
 * 判断单个 IP（IPv4/IPv6）是否命中规则列表（支持单 IP、CIDR 网段及 'cloudflare'/'loopback' 简写）
 * @param string $ip
 * @param array  $rules
 * @return bool
 */
function ip_in_cidr_list(string $ip, array $rules): bool
{
    $ip = trim($ip);
    if ($ip === '' || empty($rules)) return false;
    $ipBin = @inet_pton($ip);
    if ($ipBin === false) return false;
    $ipLen = strlen($ipBin);

    static $parsedCache = array();
    $expanded = array();
    foreach ($rules as $r) {
        if (!is_string($r) && !is_numeric($r)) continue;
        $r = trim((string)$r);
        if ($r === '') continue;
        $lk = strtolower($r);
        if ($lk === 'cloudflare') {
            foreach (cloudflare_ip_cidrs() as $cf) $expanded[] = $cf;
        } elseif ($lk === 'loopback') {
            $expanded[] = '127.0.0.0/8';
            $expanded[] = '::1/128';
        } else {
            $expanded[] = $r;
        }
    }

    foreach ($expanded as $rule) {
        if (!isset($parsedCache[$rule])) {
            if (str_contains($rule, '/')) {
                list($net, $bitsRaw) = explode('/', $rule, 2);
                $netBin = @inet_pton(trim($net));
                if ($netBin === false || !ctype_digit(trim($bitsRaw))) {
                    $parsedCache[$rule] = false;
                } else {
                    $maxBits = strlen($netBin) * 8;
                    $bits = min($maxBits, max(0, intval($bitsRaw)));
                    $parsedCache[$rule] = array($netBin, strlen($netBin), $bits);
                }
            } else {
                $netBin = @inet_pton($rule);
                $parsedCache[$rule] = ($netBin === false)
                    ? false
                    : array($netBin, strlen($netBin), strlen($netBin) * 8);
            }
        }
        $entry = $parsedCache[$rule];
        if ($entry === false || $entry[1] !== $ipLen) continue;
        list($netBin, , $bits) = $entry;
        if ($bits === 0) return true;
        $fullBytes = intdiv($bits, 8);
        $remBits = $bits % 8;
        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($netBin, 0, $fullBytes)) {
            continue;
        }
        if ($remBits > 0) {
            $mask = (0xFF << (8 - $remBits)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($netBin[$fullBytes]) & $mask)) {
                continue;
            }
        }
        return true;
    }
    return false;
}

/**
 * 判断指定 IP 是否属于 Cloudflare 官方边缘回源网段
 */
function ip_is_cloudflare_edge(string $ip): bool
{
    return ip_in_cidr_list($ip, cloudflare_ip_cidrs());
}

/**
 * 解析当前生效的受信代理规则列表：
 * - 若显式配置了 cdn_trusted_ips（数组或逗号/换行分隔字符串），按配置解析（支持单 IP、CIDR、cloudflare 关键字）；
 * - 若未显式配置（空），默认内置本机回环反代（127.0.0.0/8, ::1）与 Cloudflare 官方边缘网段。
 */
function cdn_trusted_proxy_rules(?array $conf = null): array
{
    if (!is_array($conf)) {
        $conf = function_exists('_SERVER') ? (array)_SERVER('conf') : array();
    }
    if (!empty($conf['cdn_trusted_ips'])) {
        $raw = $conf['cdn_trusted_ips'];
        $items = is_array($raw) ? $raw : preg_split('/[\s,;]+/', (string)$raw, -1, PREG_SPLIT_NO_EMPTY);
        $trusted = array_values(array_filter(array_map('trim', (array)$items), static function ($v) {
            return $v !== '';
        }));
        if (!empty($trusted)) {
            return $trusted;
        }
    }
    return array_merge(array('127.0.0.0/8', '::1/128'), cloudflare_ip_cidrs());
}

/**
 * 从转发头单个节点剥离可选端口（兼容 IPv4:port、[IPv6]:port 与引号包裹），
 * 仅在剥离后为合法 IPv4/IPv6 时返回规范 IP 字符串，任何非法非空形态一律返回空串（供调用方 fail-closed）。
 */
function ip_strip_optional_port(string $raw): string
{
    $cand = trim($raw, " \t\r\n\"'");
    if ($cand === '') return '';
    if (preg_match('/^\[([0-9a-fA-F:.]+)\](?::(\d{1,5}))?$/', $cand, $m)) {
        if (isset($m[2]) && $m[2] !== '') {
            $p = (int)$m[2];
            if ($p < 1 || $p > 65535) return '';
        }
        return false !== filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? $m[1] : '';
    }
    if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):(\d{1,5})$/', $cand, $m)) {
        $p = (int)$m[2];
        if ($p < 1 || $p > 65535) return '';
        return false !== filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $m[1] : '';
    }
    return false !== filter_var($cand, FILTER_VALIDATE_IP) ? $cand : '';
}

/**
 * 判断当前请求是否经由可验证的 Cloudflare 边缘节点接入（直连 Cloudflare 边缘 IP，
 * 或本机回环 Nginx/Caddy 反代且最右侧外网跳为 Cloudflare 边缘 IP）。
 * 回环反代的 X-Real-IP 与 X-Forwarded-For 都在时，两者必须同时指向 Cloudflare 边缘。
 */
function request_from_verified_cloudflare(string $remote): bool
{
    $remote = ip_strip_optional_port($remote);
    if ($remote === '') return false;
    if (ip_is_cloudflare_edge($remote)) return true;
    if (ip_in_cidr_list($remote, array('127.0.0.0/8', '::1/128'))) {
        $realIsEdge = false;
        // 本机反代显式设置了 X-Real-IP 时优先校验该跳，防止反代未剥离客户端伪造的 X-Forwarded-For
        if (!empty($_SERVER['HTTP_X_REAL_IP']) && is_string($_SERVER['HTTP_X_REAL_IP'])) {
            $realNorm = ip_strip_optional_port($_SERVER['HTTP_X_REAL_IP']);
            if ($realNorm === '') return false;
            if (!ip_in_cidr_list($realNorm, array('127.0.0.0/8', '::1/128'))) {
                if (!ip_is_cloudflare_edge($realNorm)) return false;
                // 也可能是反代（如 Caddy 默认配置）只写 X-Forwarded-For、原样放过了客户端伪造的 X-Real-IP，
                // 所以还要看下面最右侧外网跳：对不上就不认
                $realIsEdge = true;
            }
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR']) && is_string($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = array_reverse(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
            foreach ($parts as $rawPart) {
                $trimmed = trim($rawPart);
                if ($trimmed === '') continue;
                $cand = ip_strip_optional_port($trimmed);
                // 遇到无法解析的非空跳立即 fail-closed，严禁 continue 向左穿透进客户端可控段
                if ($cand === '') return false;
                if (ip_in_cidr_list($cand, array('127.0.0.0/8', '::1/128'))) continue;
                return ip_is_cloudflare_edge($cand);
            }
        }
        return $realIsEdge;
    }
    return false;
}

/**
 * 归一化用于后台可选 IP 绑定的网段前缀（IPv4 取 /24，IPv6 取 /64），
 * 避免运营商 CGNAT 出口微调或 IPv6 临时隐私地址后缀轮换导致频繁掉登录。
 */
function ip_bind_subnet(string $ip, bool $exact = false): string
{
    $ip = trim($ip);
    if ($ip === '' || false === filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    $bin = @inet_pton($ip);
    if ($bin === false) return $ip;
    if ($exact) {
        $norm = @inet_ntop($bin);
        return $norm !== false ? $norm : $ip;
    }
    if (strlen($bin) === 4) {
        $masked = substr($bin, 0, 3) . "\x00";
        $norm = @inet_ntop($masked);
        return ($norm !== false ? $norm : $ip) . '/24';
    }
    if (strlen($bin) === 16) {
        $masked = substr($bin, 0, 8) . str_repeat("\x00", 8);
        $norm = @inet_ntop($masked);
        return ($norm !== false ? $norm : $ip) . '/64';
    }
    return $ip;
}

/**
 * 限流维度 IP 归并键：IPv4 保持单地址，IPv4-mapped IPv6（::ffff:x.x.x.x）还原为 IPv4，
 * IPv6 归并到 /64 前缀（防止攻击者利用单个 /64 网段无限轮换后缀绕过登录/注册/搜索限流）。
 */
function ip_rate_bucket(string $ip = ''): string
{
    $ip = trim($ip !== '' ? $ip : (string)ip());
    if ($ip === '') return '';
    if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m) && false !== filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return $m[1];
    }
    if (false !== filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $bin = @inet_pton($ip);
        if ($bin !== false && strlen($bin) === 16) {
            if (substr($bin, 0, 12) === str_repeat("\x00", 10) . "\xff\xff") {
                $v4 = @inet_ntop(substr($bin, 12, 4));
                if ($v4 !== false) return $v4;
            }
            return ip_bind_subnet($ip, false);
        }
    }
    if (false !== filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return $ip;
    }
    return $ip;
}

function ip()
{
    $conf = _SERVER('conf');
    $confArr = is_array($conf) ? $conf : array();
    $remote = trim((string)_SERVER('REMOTE_ADDR'));

    // 开箱即用保护：当直连对端属于 Cloudflare 官方边缘网段且携带合法 CF-Connecting-IP 时，
    // 即使新装站点尚未进后台打开 cdn_on，也自动还原真实访客 IP
    // （可通过 conf['cdn_auto_cloudflare'] = 0 显式关闭）。非 Cloudflare 外网 IP 伪造头一律忽略。
    // 没开 cdn_on 就没有声明过本机反代可信：回环反代转来的 X-Real-IP / X-Forwarded-For 可能是客户端自己写的，
    // 只有开了 cdn_on 才据此判断上游是不是 Cloudflare。
    $autoCf = !array_key_exists('cdn_auto_cloudflare', $confArr) || !empty($confArr['cdn_auto_cloudflare']);
    if ($autoCf && !empty($_SERVER['HTTP_CF_CONNECTING_IP']) && is_string($_SERVER['HTTP_CF_CONNECTING_IP'])
        && (empty($confArr['cdn_on']) ? ip_is_cloudflare_edge(ip_strip_optional_port($remote)) : request_from_verified_cloudflare($remote))) {
        $cfIp = ip_strip_optional_port($_SERVER['HTTP_CF_CONNECTING_IP']);
        if ($cfIp !== '') {
            return $cfIp;
        }
    }

    if (empty($confArr['cdn_on'])) {
        return $remote;
    }
    // 仅当直连 IP 属于受信代理白名单（cdn_trusted_ips，支持单 IP 与 CIDR；留空默认本机回环 + Cloudflare 网段）
    // 时才采信转发头，否则回退 REMOTE_ADDR，防伪造转发头绕过登录限流/风控
    $trusted = cdn_trusted_proxy_rules($confArr);
    if (empty($trusted) || !ip_in_cidr_list($remote, $trusted)) {
        return $remote;
    }
    // 若站长显式指定了反代覆盖的单头（如 HTTP_CF_CONNECTING_IP / HTTP_X_REAL_IP / HTTP_CDN_SRC_IP），优先取之
    $explicitHeader = !empty($confArr['cdn_ip_header']) && is_string($confArr['cdn_ip_header'])
        ? strtoupper(trim($confArr['cdn_ip_header'])) : '';
    if ($explicitHeader !== '') {
        if (!str_starts_with($explicitHeader, 'HTTP_')) {
            $explicitHeader = 'HTTP_' . str_replace('-', '_', $explicitHeader);
        }
        $cand = ip_strip_optional_port((string)($_SERVER[$explicitHeader] ?? ''));
        if ($cand !== '') {
            return $cand;
        }
    }
    // 上游为 Cloudflare 时优先采信权威单值头 CF-Connecting-IP
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP']) && is_string($_SERVER['HTTP_CF_CONNECTING_IP'])
        && request_from_verified_cloudflare($remote)) {
        $cfIp = ip_strip_optional_port($_SERVER['HTTP_CF_CONNECTING_IP']);
        if ($cfIp !== '') {
            return $cfIp;
        }
    }
    // 本机回环反代若设置了 X-Real-IP 且该跳本身不是上游受信 CDN，优先取 X-Real-IP（防反代只设 X-Real-IP 未清客户端伪造 XFF）；
    // 但当 X-Forwarded-For 同时存在且 X-Real-IP 格式非法或为内网私网地址时，绝不让客户端伪造的 X-Real-IP 覆盖公网 XFF（防 Caddy 等默认透传 X-Real-IP 的反代绕过限流与 verify_robot）
    $loopbackRealIp = '';
    $hasXff = !empty($_SERVER['HTTP_X_FORWARDED_FOR']) && is_string($_SERVER['HTTP_X_FORWARDED_FOR']);
    $privateRanges = array('10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.0/8', '169.254.0.0/16', '::1/128', 'fc00::/7', 'fe80::/10');
    if (ip_in_cidr_list($remote, array('127.0.0.0/8', '::1/128'))
        && !empty($_SERVER['HTTP_X_REAL_IP']) && is_string($_SERVER['HTTP_X_REAL_IP'])) {
        $loopbackRealIp = ip_strip_optional_port($_SERVER['HTTP_X_REAL_IP']);
        if ($loopbackRealIp === '') {
            if (!$hasXff) {
                return $remote;
            }
        } elseif (!ip_in_cidr_list($loopbackRealIp, $trusted)) {
            if (!$hasXff || !ip_in_cidr_list($loopbackRealIp, $privateRanges)) {
                return $loopbackRealIp;
            }
        }
    }
    // 采信 X-Forwarded-For，从右向左跳过受信代理网段（兼容 IP:port）；遇非法跳立即 break fail-closed，绝不向左穿透
    if ($hasXff) {
        $parts = array_reverse(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
        foreach ($parts as $rawPart) {
            $trimmed = trim($rawPart);
            if ($trimmed === '') continue;
            $cand = ip_strip_optional_port($trimmed);
            if ($cand === '') {
                break;
            }
            if (!ip_in_cidr_list($cand, $trusted)) {
                return $cand;
            }
        }
    }
    if ($loopbackRealIp !== '') {
        return $loopbackRealIp;
    }
    return $remote;
}
/**
 * 把库里存的「IP 长整型」还原成可显示的 IP 串，IPv4 / IPv6 通吃（原注释「转IP格式，支持IPV4 IPV6」）。
 *
 * 三个分支：
 *  1) **非数值**入参（历史脏数据、或调用方误传了点分十进制原文）：不报错，直接 htmlspecialchars
 *     （ENT_QUOTES）原样回显——所以本函数可以安全地用在「值可能是串」的展示位上，
 *     但它**不是转义函数**，数值分支的返回串没经过转义（点分/冒号形态本身无 HTML 元字符）。
 *  2) **位数大于 10**（IPv4 无符号长整型最多 4294967295，正好 10 位）⇒ 判为 IPv6 的大整数，转 long2ip_v6()。
 *  3) 其余按 IPv4：`long2ip(-(4294967295 - (值 - 1)))` 是「无符号 32 位 → PHP 有符号 int」的补码换算，
 *     与写入侧 bull_longip()（ip2long，32 位 OS 下负值再 sprintf 成无符号串）互为逆运算。
 *
 * 数据口径（取证：SessionService 在线列表的 ip_fmt、UserService 的 create_ip_fmt/login_ip_fmt）：
 * 列里存的是 bull_longip() 的结果，**IPv6 访客存的是 0**（bull_longip 刻意避开需要 GMP/BCMATH 的换算），
 * 因此 0 还原成 0.0.0.0、而不是真实 IPv6；显示 IPv6 只能靠别处的原始串。
 * @param string|int|float $longip 数据库里的 IP 长整型（取证：可能是 int，也可能是 char 列取出的数字串，
 *                                 以及缺失时调用方兜底传的 0；见 SessionService 的 `$arr['ip'] ?? 0`）
 * @return string 点分十进制 IPv4、冒号分段的 IPv6，或非数值入参的转义回显
 */
function safe_long2ip($longip)
{
    if (!is_numeric($longip)) return htmlspecialchars((string)$longip, ENT_QUOTES, 'UTF-8');
    // IPV6
    if (strlen((string)$longip) > 10) return long2ip_v6((string)$longip);
    $longip = intval(4294967295 - ($longip - 1));
    return long2ip(-$longip);
}
/**
 * 把「IPv6 的大整数形态」还原成标准 IPv6 文本串（原注释写的两条：「IPV6 转数字 / 转 IPV6」，
 * 按代码实际方向只有后者成立——本函数是**数字转 IPv6**，IPv6 转数字（ip2long_v6）在全仓并无实现，
 * 文件头注释里的该名字属失效引用，需要时另补，勿据此以为库里能存 IPv6 大整数）。
 *
 * 做法：十进制大整数 → 二进制串（优先 GMP，其次 BCMath 逐位取模，两者都用 bignum，避开 64 位溢出）
 * → 左补零到 128 位 → 每 16 位一组 dechex → 冒号连接 → 交给 inet_pton + inet_ntop 做**规范化**
 * （顺带把前导零与连续零段压成标准形态）。
 * 失败面：两个扩展都没装时 trigger_error(E_USER_ERROR) —— 这是**致命错误**，页面直接中断
 * （DEBUG=0 时 error_handle() 返回 FALSE 走 PHP 内部处理），不是返回 FALSE，调用方别指望降级；
 * 入参超过 128 位（非法量级）时补零不生效， inet_pton 会解不出而返回 FALSE，最终在 inet_ntop 处报错。
 * 当前仓库里唯一的入口是 safe_long2ip() 的「位数大于 10」分支，而 bull_longip() 对 IPv6 一律写 0，
 * 所以这条链在现网数据形态下几乎不会被触发（保留是给 IPv6 落库改造用的）。
 * @param string|int $dec IPv6 的十进制大整数表示（取证：来自 safe_long2ip() 透传的数据库数字值，
 *                        BCMath 分支要求是可参与 bcmath 运算的数字串）
 * @return string 规范化后的 IPv6 文本（如 2001:db8::1）
 */
function ip2long_v6(string $ip): string
{
    $packed = @inet_pton($ip);
    if ($packed === false || strlen($packed) !== 16) return '0';
    // 纯 PHP 128 位大端转十进制（不依赖 GMP/BCMath 扩展）
    $dec = '0';
    foreach (unpack('n8', $packed) as $chunk) {
        // dec = dec * 65536 + chunk
        $carry = (int)$chunk;
        $out = '';
        for ($i = strlen($dec) - 1; $i >= 0; $i--) {
            $prod = ((int)$dec[$i]) * 65536 + $carry;
            $out = ($prod % 10) . $out;
            $carry = intdiv($prod, 10);
        }
        if ($carry > 0) $out = $carry . $out;
        $dec = ltrim($out, '0');
        if ($dec === '') $dec = '0';
    }
    return $dec;
}

function long2ip_v6($dec)
{
    $dec = trim((string)$dec);
    // 严格校验无符号十进制且 <= 2^128 - 1，防止超宽串被截取成伪造 IPv6 或触发 TypeError
    if (!preg_match('/^\d+$/', $dec)) return '0.0.0.0';
    $dec = ltrim($dec, '0');
    if ($dec === '') return '::';
    $max128 = '340282366920938463463374607431768211455';
    if (strlen($dec) > 39 || (strlen($dec) === 39 && strcmp($dec, $max128) > 0)) {
        return '0.0.0.0';
    }
    if (function_exists('gmp_init')) {
        $bin = gmp_strval(gmp_init($dec, 10), 2);
    } elseif (function_exists('bcadd')) {
        $bin = '';
        $cur = $dec;
        do {
            $bin = bcmod($cur, '2') . $bin;
            $cur = bcdiv($cur, '2', 0);
        } while (bccomp($cur, '0') > 0);
    } else {
        // 纯 PHP 十进制除 2 转二进制，无扩展也能安全工作
        $bin = '';
        $cur = $dec;
        while ($cur !== '' && $cur !== '0') {
            $next = '';
            $rem = 0;
            $len = strlen($cur);
            for ($i = 0; $i < $len; $i++) {
                $d = $rem * 10 + (int)$cur[$i];
                $q = intdiv($d, 2);
                $rem = $d % 2;
                if ($next !== '' || $q > 0) $next .= $q;
            }
            $bin = $rem . $bin;
            $cur = $next;
        }
    }
    $bin = str_pad($bin, 128, '0', STR_PAD_LEFT);
    $ip = array();
    for ($bit = 0; $bit <= 7; $bit++) {
        $bin_part = substr($bin, $bit * 16, 16);
        $ip[] = dechex(bindec($bin_part));
    }
    $ip = implode(':', $ip);
    $packed = @inet_pton($ip);
    return $packed !== false ? (string)inet_ntop($packed) : '0.0.0.0';
}
