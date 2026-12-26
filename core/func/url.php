<?php
/**
 * Url 函数
 * 从 misc.php 拆分
 */

function xn_urlencode($s)
{
    $s = urlencode($s);
    $s = str_replace('_', '_5f', $s);
    $s = str_replace('-', '_2d', $s);
    $s = str_replace('.', '_2e', $s);
    $s = str_replace('+', '_2b', $s);
    $s = str_replace('=', '_3d', $s);
    $s = str_replace('%', '_', $s);
    return $s;
}

/**
 * xn_urlencode() 的逆过程：先把 `_` 还原成 `%`，再交给 urldecode()。
 *
 * 配套编码把 `_` 当转义引导符（_5f=_、_2d=-、_2e=.、_2b=+、_3d==，其余 urlencode 结果原样），
 * 目的是让别名/筛选串里不出现 `%`、`-`、`.`、`=` 这些会撞路由分隔符的字符。解码是**整串一次性替换**，
 * 因此对未经 xn_urlencode() 编码的输入不安全：原文里本来就有的 `_`（如 my_alias）会被当成 `%` 前缀——
 * 紧跟两位十六进制时被解回对应字符，否则留下裸 `%`。只应对「确定由 xn_urlencode() 产出」的段调用。
 *
 * @param string $s 编码后的字符串（非字符串入参按 PHP 标量强转处理）
 * @return string 解码结果
 */
function xn_urldecode($s)
{
    $s = str_replace('_', '%', $s);
    $s = urldecode($s);
    return $s;
}

// 获取 http://xxx.com/path/
// ============================================================================
// [URL] URL 函数
// ============================================================================

/**
 * 上线前审计 WEB-01：Host 白名单。
 * 收集：conf['allowed_hosts']（逗号分隔或数组）、conf['site_host']、domain.php 全部 site 键、
 * conf['cookie_domain']（去前导点）。
 * 严格模式（硬拒不在名单的 Host）仅在 conf['site_host'] 或 conf['allowed_hosts'] 非空时开启——
 * 二者是站长显式配置；仅有 domain.php 站群键 / cookie_domain 时不进入严格模式，避免「加站群后
 * 主站 Host 不在 domain.site 里而被锁死」。严格模式下 domain 键与 cookie_domain 仍并入白名单。
 * 未开严格模式：字符净化后放行（依赖 nginx server_name）。
 * @param string|null $host 主机（可带端口）；NULL 取当前请求
 * @param array|null $domain 站群配置；NULL 取 $GLOBALS['domain']
 * @param array|null $conf 站点配置；NULL 取 _SERVER('conf') / $GLOBALS['conf']
 * @return bool
 */
function http_host_allowed($host = null, $domain = null, $conf = null)
{
    return http_host_match($host, $domain, $conf) !== '';
}

/**
 * Host 命中白名单的方式（参数同 http_host_allowed）。
 * @return string ''=拒绝；'open'=未开严格模式；'exact'=已登记；'www'=www/裸域配对；'cookie'=cookie_domain 子域；
 *                'site'=站群主域名下未单独登记的子域（'cookie' 与 'site' 的主机名不可枚举，整页缓存不得收录，见 page_cache_host_cacheable）
 */
function http_host_match($host = null, $domain = null, $conf = null): string
{
    if ($host === null) {
        $host = (string)(_SERVER('HTTP_HOST') ?? ($_SERVER['HTTP_HOST'] ?? ''));
    }
    $host = preg_replace('#[^A-Za-z0-9._:\[\]-]#', '', (string)$host);
    if ($host === '') return '';
    // 去端口比白名单（兼容 [IPv6]:port、裸 IPv6 如 ::1 与 host:port）
    $name = $host;
    if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $name, $m)) {
        $name = $m[1];
    } elseif (substr_count($name, ':') === 1 && preg_match('/^([^:]+):\d+$/', $name, $m)) {
        $name = $m[1];
    }
    $name = strtolower(rtrim((string)$name, '.'));
    if ($name === '') return '';

    if (!is_array($conf)) {
        $conf = function_exists('_SERVER') ? _SERVER('conf') : null;
        if (!is_array($conf)) $conf = (isset($GLOBALS['conf']) && is_array($GLOBALS['conf'])) ? $GLOBALS['conf'] : array();
    }
    if (!is_array($domain)) {
        $domain = (isset($GLOBALS['domain']) && is_array($GLOBALS['domain'])) ? $GLOBALS['domain'] : array();
    }

    $stripHost = static function (string $h): string {
        $h = trim($h);
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $h, $hm)) {
            $h = $hm[1];
        } elseif (substr_count($h, ':') === 1 && preg_match('/^([^:]+):\d+$/', $h, $hm)) {
            $h = $hm[1];
        }
        return strtolower(rtrim($h, '.'));
    };

    $exactAllow = array();
    if (!empty($conf['allowed_hosts'])) {
        $raw = $conf['allowed_hosts'];
        $parts = is_array($raw) ? $raw : preg_split('/[\s,]+/', (string)$raw, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($parts as $p) {
            $p = $stripHost((string)$p);
            if ($p !== '') $exactAllow[$p] = true;
        }
    }
    if (!empty($conf['site_host'])) {
        $p = $stripHost((string)$conf['site_host']);
        if ($p !== '') $exactAllow[$p] = true;
    }
    $cookieDomain = '';
    if (!empty($conf['cookie_domain'])) {
        $cd = strtolower(ltrim(rtrim(trim((string)$conf['cookie_domain']), '.'), '.'));
        if ($cd !== '') {
            $exactAllow[$cd] = true;
            // 仅真正的多段域名允许作为 cookie_domain 子域匹配，禁止 IP 或单段主机通配
            if (filter_var($cd, FILTER_VALIDATE_IP) === false && str_contains($cd, '.')) {
                $cookieDomain = $cd;
            }
        }
    }
    $siteKeys = array();
    if (!empty($domain['site']) && is_array($domain['site'])) {
        foreach (array_keys($domain['site']) as $k) {
            $p = $stripHost((string)$k);
            if ($p !== '') $exactAllow[$p] = $siteKeys[$p] = true;
        }
    }
    // 严格模式：仅 site_host / allowed_hosts 显式配置时硬拒。domain.php 站群键单独存在不得锁死主站。
    $strict = false;
    if (!empty($conf['site_host']) && trim((string)$conf['site_host']) !== '') {
        $strict = true;
    } elseif (!empty($conf['allowed_hosts'])) {
        if (is_array($conf['allowed_hosts'])) {
            $strict = !empty($conf['allowed_hosts']);
        } else {
            $strict = trim((string)$conf['allowed_hosts']) !== '';
        }
    }
    if (!$strict) return 'open';
    if (!$exactAllow) return 'open';
    if (isset($exactAllow[$name])) return 'exact';
    // www 与裸域视为同一站点：登记任一个即放行另一个（仅此一对，不放宽到其他子域；IP 与单段主机不适用）
    $bare = str_starts_with($name, 'www.') ? substr($name, 4) : $name;
    if (str_contains($bare, '.') && filter_var($bare, FILTER_VALIDATE_IP) === false
        && isset($exactAllow[$name === $bare ? 'www.' . $bare : $bare])) {
        return 'www';
    }
    // 子域通配仅两种：显式配置的 cookie_domain；以主域名登记的站群站点（与 site_group_key() 的回退口径一致）。
    // site_host / allowed_hosts 以及 m.a.com 这类子域形态的站群键都不泛化。
    if ($cookieDomain !== '' && str_ends_with($name, '.' . $cookieDomain)) return 'cookie';
    if ($siteKeys && function_exists('get_domain') && isset($siteKeys[get_domain($name)])) return 'site';
    return '';
}

/**
 * 判断当前请求是否为 HTTPS：
 * - $honorForceHttps=true（URL/重定向生成侧）认 conf['force_https']；Cookie Secure 位传 false 仅认真实传输层，防纯 HTTP 误开 force_https 锁死后台；
 * - 认 SERVER_PORT=443、HTTPS!=off/0；
 * - 直连方是 Cloudflare 边缘 IP 时，采信 X-Forwarded-Proto 与 CF-Visitor；
 * - 开启 cdn_on 后，本机回环反代与命中 cdn_trusted_ips 的代理也采信。没开时不信回环：反代没清掉客户端自带的同名头时，
 *   任何人都能把请求伪装成 HTTPS。由本机 Nginx/Caddy 终结 TLS 的站点需要开 cdn_on（只开 force_https 时 Cookie 不带 Secure）。
 *
 * @param array|null $conf 站点配置；NULL 时取 _SERVER('conf') / $GLOBALS['conf']
 * @param bool $honorForceHttps 是否把 conf['force_https'] 视为 HTTPS
 * @return bool
 */
function http_is_https($conf = null, bool $honorForceHttps = true): bool
{
    if (!is_array($conf)) {
        $conf = function_exists('_SERVER') ? _SERVER('conf') : null;
        if (!is_array($conf)) {
            $conf = (isset($GLOBALS['conf']) && is_array($GLOBALS['conf'])) ? $GLOBALS['conf'] : array();
        }
    }
    if ($honorForceHttps && !empty($conf['force_https'])) {
        return true;
    }
    if (443 == intval(_SERVER('SERVER_PORT'))) {
        return true;
    }
    $https = strtolower(trim((string)_SERVER('HTTPS', 'off')));
    if ($https !== '' && $https !== 'off' && $https !== '0') {
        return true;
    }
    $remote = trim((string)_SERVER('REMOTE_ADDR'));
    $cdnOn = !empty($conf['cdn_on']);
    $hasExplicitTrusted = !empty($conf['cdn_trusted_ips']);
    $trustedProxy = $cdnOn && !$hasExplicitTrusted && ($remote === '127.0.0.1' || $remote === '::1');
    $autoCf = !array_key_exists('cdn_auto_cloudflare', $conf) || !empty($conf['cdn_auto_cloudflare']);
    // request_from_verified_cloudflare 遇到回环会去看 X-Real-IP / X-Forwarded-For，没开 cdn_on 时这些头同样可伪造，所以只认直连的边缘 IP
    $isCloudflare = $autoCf && function_exists('ip_is_cloudflare_edge')
        && ($cdnOn ? request_from_verified_cloudflare($remote) : ip_is_cloudflare_edge($remote));
    if (!$trustedProxy && $isCloudflare) {
        $trustedProxy = true;
    }
    if (!$trustedProxy && $cdnOn) {
        if (function_exists('cdn_trusted_proxy_rules') && function_exists('ip_in_cidr_list')) {
            $trustedProxy = ($remote !== '' && ip_in_cidr_list($remote, cdn_trusted_proxy_rules($conf)));
        } elseif ($hasExplicitTrusted) {
            $raw = $conf['cdn_trusted_ips'];
            $trusted = array_filter(array_map('trim', is_array($raw) ? $raw : explode(',', (string)$raw)));
            $trustedProxy = ($remote !== '' && in_array($remote, $trusted, TRUE));
        }
    }
    if ($trustedProxy) {
        $proto = strtolower(trim((string)_SERVER('HTTP_X_FORWARDED_PROTO')));
        if (str_contains($proto, ',')) {
            // 取最右端（离源站最近的受信反代追加值），避免客户端伪造最左项
            $parts = array_values(array_filter(array_map('trim', explode(',', $proto))));
            $proto = $parts ? end($parts) : '';
        }
        if ('https' === $proto) {
            return true;
        }
        // 仅当未显式收到上游 X-Forwarded-Proto（如反代明确传 http）且来自 Cloudflare 或开启 CDN 时才回落 CF-Visitor
        if ('' === $proto && ($isCloudflare || $cdnOn)) {
            $cfVisitor = (string)_SERVER('HTTP_CF_VISITOR');
            if ($cfVisitor !== '' && preg_match('/"scheme"\s*:\s*"https"/i', $cfVisitor)) {
                return true;
            }
        }
    }
    return false;
}

function http_is_native_https(): bool
{
    if (443 === intval(_SERVER('SERVER_PORT'))) {
        return true;
    }
    $https = strtolower(trim((string)_SERVER('HTTPS', 'off')));
    return $https !== '' && $https !== 'off' && $https !== '0';
}

function http_url_path()
{
    $conf = _SERVER('conf');
    $host = _SERVER('HTTP_HOST');
    // 审计修复（XSS-01）+ WEB-01：净化 Host；不在白名单时回退 site_host / SERVER_NAME，避免 canonical/og:url 反射攻击者域名。
    $host = preg_replace('#[^A-Za-z0-9._:\[\]-]#', '', (string)$host);
    $domain = (isset($GLOBALS['domain']) && is_array($GLOBALS['domain'])) ? $GLOBALS['domain'] : array();
    if ('' === $host || !http_host_allowed($host, $domain, is_array($conf) ? $conf : array())) {
        $fallback = '';
        if (is_array($conf) && !empty($conf['site_host'])) $fallback = (string)$conf['site_host'];
        if ('' === $fallback) $fallback = (string)_SERVER('SERVER_NAME');
        $host = preg_replace('#[^A-Za-z0-9._:\[\]-]#', '', $fallback);
    }
    // 规范化 Host（去除尾点，仅保留与 SERVER_PORT 或显式配置一致的非默认端口，阻断 Host: example.com:1337 反射/页缓存投毒）
    $hostPort = 0;
    $isBracketV6 = false;
    if (preg_match('/^\[([^\]]+)\](?::(\d+))?$/', (string)$host, $hm)) {
        $host = $hm[1];
        $hostPort = isset($hm[2]) ? (int)$hm[2] : 0;
        $isBracketV6 = true;
    } elseif (substr_count((string)$host, ':') === 1 && preg_match('/^([^:]+):(\d+)$/', (string)$host, $hm)) {
        $host = $hm[1];
        $hostPort = (int)$hm[2];
    }
    $host = rtrim((string)$host, '.');
    if ('' === $host) $host = 'localhost';
    $http = http_is_https(is_array($conf) ? $conf : array()) ? 'https' : 'http';
    $defaultPort = ($http === 'https') ? 443 : 80;
    if ($hostPort > 0 && $hostPort <= 65535 && $hostPort !== $defaultPort) {
        $srvPort = (int)($_SERVER['SERVER_PORT'] ?? 0);
        $explicitHostPort = false;
        $normFull = strtolower(($isBracketV6 ? '[' . $host . ']' : $host) . ':' . $hostPort);
        if (is_array($conf)) {
            $cfgHosts = array();
            if (!empty($conf['site_host'])) $cfgHosts[] = (string)$conf['site_host'];
            if (!empty($conf['allowed_hosts'])) {
                $rawAh = $conf['allowed_hosts'];
                $cfgHosts = array_merge($cfgHosts, is_array($rawAh) ? $rawAh : preg_split('/[\s,]+/', (string)$rawAh, -1, PREG_SPLIT_NO_EMPTY));
            }
            foreach ($cfgHosts as $ch) {
                if (strtolower(trim((string)$ch)) === $normFull) {
                    $explicitHostPort = true;
                    break;
                }
            }
        }
        $allowSrvPort = !($http === 'https' && !http_is_native_https());
        if ($explicitHostPort || ($allowSrvPort && $srvPort > 0 && $hostPort === $srvPort)) {
            $host = ($isBracketV6 ? '[' . $host . ']' : $host) . ':' . $hostPort;
        } elseif ($isBracketV6) {
            $host = '[' . $host . ']';
        }
    } elseif ($isBracketV6) {
        $host = '[' . $host . ']';
    }
    $script = (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php');
    $script = preg_replace('#[^A-Za-z0-9._/\-]#', '', $script);
    $script = preg_replace('#/+#', '/', (string)$script);
    if ($script === '' || $script[0] !== '/') $script = '/index.php';
    $len = strrpos($script, '/');
    $path = ($len === FALSE || $len === 0) ? '' : substr($script, 0, $len);
    !isset($conf['url_rewrite_on']) and $conf['url_rewrite_on'] = 0;
    $conf['url_rewrite_on'] < 2 and $path = $path . '/';
    return "$http://$host$path";
}

// 将参数添加到 URL

/**
 * URL format: http://www.domain.com/demo/?user-login.htm?a=b&c=d
 * URL format: http://www.domain.com/demo/?user-login.htm&a=b&c=d
 * URL format: http://www.domain.com/demo/user-login.htm?a=b&c=d
 * URL format: http://www.domain.com/demo/user-login.htm&a=b&c=d
 * array(
 *     0 => user,
 *     1 => login
 *     a => b
 *     c => d
 * )
 */
function xn_url_parse($request_url, $conf = array(), $access = '')
{
    $url_access = GLOBALS('url_access');
    if ($url_access || 'manage' == $access) return $_GET;
    if ('access' == $access || !$access) {
        !isset($conf['url_rewrite_on']) and $conf['url_rewrite_on'] = 0;
        if ($conf['url_rewrite_on'] < 2) {
            // `/?list-1.html` 是路由；`/?utm_source=x`、`/?0=danmu` 是普通查询参数，不能当成路由名（否则首页 404）
            if (0 == $conf['url_rewrite_on'] && !preg_match('#^[^?]*/\?[^-&?=/]+=#', $request_url)) {
                $request_url = str_replace('/?', '/', $request_url);
            }
            $arr = parse_url($request_url);
            $q = array_value($arr, 'path');
            substr_count($q, '/') > 2 && FALSE === stripos($q, '/install') and http_location('/');
            $pos = strrpos($q, '/');
            FALSE === $pos && $pos = -1;
            $q = substr($q, $pos + 1); // 截取最后一个 / 后面的内容
            // 查找第一个 ? & 进行分割
            $sep = !str_contains($q, '?') ? strpos($q, '&') : FALSE;
            if (FALSE !== $sep) {
                // 对后半部分截取，并且分析
                $front = substr($q, 0, $sep);
                $behind = substr($q, $sep + 1);
            } else {
                $front = $q;
                $behind = '';
            }
            if ('.html' == substr($front, -5)) $front = substr($front, 0, -5);
            // 入口脚本（index.php/admin 等）不作为路由段，避免覆盖查询串中的数字参数（?0=danmu）
            if ('.php' == substr($front, -4)) $front = '';
            $r = $front ? explode('-', $front) : array();
            // 将后半部分合并
            $arr1 = $arr2 = $arr3 = array();
            $behind and parse_str($behind, $arr1);
            // 将 xxx.htm?a=b&c=d 放到后面，并且修正 $_GET
            if (!empty($arr['query'])) {
                parse_str($arr['query'], $arr2);
            } else {
                !empty($_GET) and $_GET = array();
            }
            $arr3 = $arr1 + $arr2;
            if ($arr3) {
                //array_diff_key($arr3, $_GET) || array_diff_key($_GET, $arr3);
                count($arr3) != count($_GET) and $_GET = $arr3;
            } else {
                !empty($_GET) and $_GET = array();
            }
            $r += $arr3;
        } else {
            $r = xn_url_parse_path_format($_SERVER['REQUEST_URI']);
        }
        // 兼容插件无等号裸查询路由在伪静态 1/2/3 档位下的解析
        if (empty($r[0])) {
            $rawQ = (string)parse_url((string)$request_url, PHP_URL_QUERY);
            if ($rawQ === '' && !empty($_SERVER['REQUEST_URI'])) {
                $rawQ = (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_QUERY);
            }
            if ($rawQ !== '' && !str_contains($rawQ, '=') && !str_contains($rawQ, '&')) {
                $cleanQ = preg_replace('/\.html$/i', '', $rawQ);
                if (is_string($cleanQ) && preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/', $cleanQ)) {
                    $segs = explode('-', $cleanQ);
                    unset($r[$rawQ]);
                    foreach ($segs as $si => $sv) {
                        $r[$si] = $sv;
                    }
                }
            }
        }
        isset($r[0]) && ('admin' == $r[0] || 'index.php' == $r[0]) and $r[0] = 'index';
    }
    return $r;
}

/**
 * 支持 URL format: http://www.domain.com/user/login?a=1&b=2
 * array(
 *     0 => user,
 *     1 => login,
 *     a => 1,
 *     b => 2
 * )
 */
function xn_url_parse_path_format($s)
{
    $request_url = explode('?', $s);
    $url = str_replace('.html', '', $request_url[0]);
    $url = trim($url, '/');
    $get = explode('/', $url);
    if (!empty($request_url[1])) {
        parse_str($request_url[1], $arr2);
        $get = xn_request_merge($get, $arr2);
    }
    return $get;
}

/**
 * 合并请求参数：后面的同名具名参数覆盖前面的；数字键是路由位置参数（param(0..63)），
 * 保持原编号且先到先得。不能用 array_merge——它会把 `?100=3` 重新编号成下一个位置参数。
 */
function xn_request_merge(array ...$sources): array
{
    $out = array();
    foreach ($sources as $source) {
        foreach ($source as $k => $v) {
            if (!is_int($k)) {
                $out[$k] = $v;
            } elseif ($k >= 0 && $k < 64 && (!isset($out[$k]) || '' === $out[$k])) {
                $out[$k] = $v;
            }
        }
    }
    return $out;
}

/**
 * 站内链接生成（前台路由 `页名-id-…` 形态 → 按伪静态开关拼 URL），返回**相对站点的路径串**。
 *
 * 按 conf['url_rewrite_on'] 四档分支：0=`路径?页名-参数.html`；1=`路径页名-参数.html`；
 * 2/3=取 conf['path'] 并把 `-` 换成 `/`（2 补 .html，3 不带后缀，即真·伪静态）；未配该键按 0 处理。
 * 后台链接覆盖：$url_access 为 TRUE（后台入口 admin.php 里置的布尔）且首段不在
 * operate/attach/read/category/list/my/forum/thread 白名单内，或 $url_access 显式为 3 时，
 * 一律改写成 `/后台入口文件?参数`——入口名取 conf['admin_entry']（安装时可随机改名，缺省 admin.php），
 * 且带前导 `/` 走绝对路径（这两点都是历史 404 修复，别改回相对或硬编码）。
 * 只有后台页面（IN_ADMIN）和有 intoadmin 权限的用户能拿到这种链接；其他人得到的是同一路由的普通前台地址，
 * 因为主题模板可以直接调用本函数，而改名后的入口不能让访客看到。
 *
 * ⚠ 返回值不做转义：结果直接进模板 {$var}（裸 echo）。参数段应来自受控来源；
 * 含用户可控内容时由调用方按上下文自行 xn_h() / htmlspecialchars()。
 *
 * @param string $url 路由串（形如 'vod-read-123'；含 '/' 时最后一段前的部分当路径保留）
 * @param array $extra 追加查询参数（http_build_query 拼接，已有 ? 则用 &）
 * @param bool|int|null $url_access NULL=读 GLOBALS('url_access')；TRUE=后台；3=强制后台形态
 * @return string 相对路径 URL（可能以 / 开头，如后台链接与 2/3 档的 conf['path']）
 */
function url($url, $extra = array(), $url_access = NULL)
{
    $conf = _SERVER('conf');
    NULL === $url_access and $url_access = GLOBALS('url_access');
    !isset($conf['url_rewrite_on']) and $conf['url_rewrite_on'] = 0;
    $r = $path = $query = '';
    if ($url && str_contains($url, '/')) {
        $path = substr($url, 0, strrpos($url, '/') + 1);
        $query = substr($url, strrpos($url, '/') + 1);
    } else {
        $path = '';
        $query = $url;
    }
    if (0 == $conf['url_rewrite_on']) {
        $r = $path . '?' . $query . '.html';
    } elseif (1 == $conf['url_rewrite_on']) {
        $r = $path . $query . '.html';
    } elseif (2 == $conf['url_rewrite_on'] || 3 == $conf['url_rewrite_on']) {
        if (!str_contains($query, '-')) {
            $r = $conf['path'] . $query;
        } else {
            $r = $conf['path'] . str_replace('-', '/', $query) . (2 == $conf['url_rewrite_on'] ? '.html' : '');
        }
    }
    $arr = explode('-', $query);
    $filter = array('operate', 'attach', 'read', 'category', 'list', 'my', 'forum', 'thread');
    // 后台链接：基底用后台入口文件（admin_entry，安装时可自动随机化），
    // 此前硬编码 index.php 导致改名后后台导航/表单全部落到前台入口（上线前审计修复）
    // 修复：补前导 / 改为绝对路径，避免从 /<入口改名后的文件名>/index/xxx 页面渲染时
    // 被浏览器解析为相对路径 /<入口改名后的文件名>/index/<入口改名后的文件名>?... 而导致表单/API 全部 404
    $wantAdmin = (TRUE === $url_access && !in_array($arr[0], $filter, TRUE)) || 3 === $url_access;
    if ($wantAdmin && ((defined('IN_ADMIN') && IN_ADMIN) || (function_exists('group_access') && group_access(intval($GLOBALS['gid'] ?? 0), 'intoadmin')))) {
        $adminBase = !empty($conf['admin_entry']) ? $conf['admin_entry'] : 'admin.php';
        $r = '/' . $adminBase . '?' . http_build_query($arr);
    }
    /*$json = param('json', 0);
    if ($json) {
        empty($extra) and $extra = array();
        $extra['json'] = $json;
    }*/
    // 附加参数
    if ($extra) {
        $args = http_build_query($extra);
        $sep = !str_contains($r, '?') ? '?' : '&';
        $r .= $sep . $args;
    }
    return $r;
}

/**
 * sitemap 专用链接生成：与 url() 同一套四档伪静态分支，但有四处刻意不同，不能互相替换——
 *  ① 后缀一律 .txt（0/1 档补 .txt，2 档补 .txt，3 档不带后缀）；
 *  ② 后台改写白名单只留 operate（前台页面 id 全部允许）；
 *  ③ 后台基底硬编码 index.php 且不加前导 `/`（ sitemap 要的是可被爬虫直接抓的站点根相对形态，
 *     不走 admin_entry 改名逻辑）；
 *  ④ 其余路径切分/参数拼接与 url() 一致。
 *
 * @param string $url 路由串（同 url()）
 * @param array $extra 追加查询参数
 * @param bool|int|null $url_access NULL=读 GLOBALS('url_access')；语义同 url()
 * @return string sitemap 用相对路径（.txt 形态）
 */
function url_sitemap($url, $extra = array(), $url_access = NULL)
{
    $conf = _SERVER('conf');
    NULL === $url_access and $url_access = GLOBALS('url_access');
    !isset($conf['url_rewrite_on']) and $conf['url_rewrite_on'] = 0;
    $r = $path = $query = '';
    if ($url && str_contains($url, '/')) {
        $path = substr($url, 0, strrpos($url, '/') + 1);
        $query = substr($url, strrpos($url, '/') + 1);
    } else {
        $path = '';
        $query = $url;
    }
    if (0 == $conf['url_rewrite_on']) {
        $r = $path . '?' . $query . '.txt';
    } elseif (1 == $conf['url_rewrite_on']) {
        $r = $path . $query . '.txt';
    } elseif (2 == $conf['url_rewrite_on'] || 3 == $conf['url_rewrite_on']) {
        if (!str_contains($query, '-')) {
            $r = $conf['path'] . $query;
        } else {
            $r = $conf['path'] . str_replace('-', '/', $query) . (2 == $conf['url_rewrite_on'] ? '.txt' : '');
        }
    }
    $arr = explode('-', $query);
    $filter = array('operate');
    if ((TRUE === $url_access && !in_array($arr[0], $filter, TRUE)) || 3 === $url_access) {
        $r = 'index.php?' . http_build_query($arr);
    }
    if ($extra) {
        $args = http_build_query($extra);
        $sep = !str_contains($r, '?') ? '?' : '&';
        $r .= $sep . $args;
    }
    return $r;
}

// ============================================================================
// 播放器解析地址形态（vodplayer[*]['parse']）
// ============================================================================
// 播放器条目只有「解析地址前缀」这一个字段，而它历史上必须是 http/https 完整地址，
// 于是「用本站自己的播放器」根本没法配置：留空会被前台判 player_not_found（整页 404）、
// 填站内路径会被同一套 scheme 校验挡掉、填本站绝对地址又被后台的内网地址闸拦下。
// 本函数把三种形态收敛成一个口径，前台（PlayService）与后台保存（PlayerConfigService）共用，
// 避免两处各写一份规则、日后放宽时漏改一边。
//   inline —— 空串 / '@local'：站内内置播放器（artplayer + 弹幕，模板内联渲染，不 iframe）
//   same   —— 以单个 '/' 开头的站内路径：同源 iframe 播放页（可用 {vid}/{sid}/{nid}/{url} 占位符）
//   remote —— http/https 完整地址：第三方解析站（与历史行为逐字节一致）
//   bad    —— 其它一律拒绝（javascript: / data: / //host 协议相对 / 反斜杠 / 空白 / 控制字符）
function player_parse_kind($url)
{
    $url = trim((string) $url);
    if ('' === $url || '@local' === $url) {
        return 'inline';
    }
    if ('/' === $url[0] && 0 !== strpos($url, '//') && preg_match('#^/[A-Za-z0-9_./?&=%+~{}-]*$#', $url)) {
        return 'same';
    }
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    // 审计修复（XSS-02）：remote 前缀会原样拼进 <iframe src="{$player}">，
    // 仅校验 scheme 会放行 http:path 或 http://x/"><script>…（属性闭合注入）。补完整 authority 与字符闸。
    if (('http' === $scheme || 'https' === $scheme)
        && preg_match('~^https?://[^/?#\s]+~i', $url)
        && !preg_match('#[\s<>"\'`\\\\\x00-\x1F\x7F]#', $url)) {
        return 'remote';
    }
    return 'bad';
}

/**
 * 把地址还原成浏览器最终看到的样子，供 `//`、反斜杠、协议判断使用：数字实体（可省略分号）与命名实体最多解三轮，
 * 再去掉浏览器解析地址时会忽略的空白和控制符。解码规则与 xn_url_scheme_ok() 相同，两处要一起改。
 * 返回值只用来判断，不要拿去入库或输出。
 */
function xn_url_probe(string $url): string
{
    for ($i = 0; $i < 3; $i++) {
        // 只还原 ASCII 码位；按单字节还原汉字实体会凭空造出反斜杠
        $next = preg_replace_callback('/&#(?:x0*([0-9a-f]{1,6})|0*([0-9]{1,7}));?/i', static function (array $m): string {
            $cp = $m[1] !== '' ? hexdec($m[1]) : intval($m[2]);
            return $cp <= 127 ? chr($cp) : $m[0];
        }, $url);
        $next = html_entity_decode((string)$next, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($next === $url) break;
        $url = $next;
    }
    return (string)preg_replace('/[\x00-\x20\x7F]/', '', $url);
}

// 播放器解析地址里的占位符展开：{vid}/{sid}/{nid} 取本站整数，{url} 取播放直链。
// 没有任何占位符时保持老契约「前缀 + 播放直链」直接拼接（第三方解析站走这条，语义不变）。
function player_parse_build($parse, $vid, $sid, $nid, $play_url)
{
    $parse = trim((string) $parse);
    $isSameOrigin = ('' !== $parse && '/' === $parse[0] && 0 !== strpos($parse, '//'));
    $r = str_replace(
        array('{vid}', '{sid}', '{nid}'),
        array(intval($vid), intval($sid), intval($nid)),
        $parse
    );
    if (str_contains($r, '{url}')) {
        $r = str_replace('{url}', (string) $play_url, $r);
    } else {
        $r = $r . $play_url;
    }
    // 站内播放页拼上播放直链后不能变成外站地址；直链里的 &#47; 之类会在 iframe 属性里被浏览器还原
    if ($isSameOrigin && preg_match('#^(?:[/\\\\]{2}|[a-z][a-z0-9+.\-]*:)|\\\\#i', xn_url_probe($r))) {
        return '';
    }
    return $r;
}

// return http://domain.com OR https://domain.com
