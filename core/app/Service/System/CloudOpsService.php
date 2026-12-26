<?php
namespace App\Service\System;

class CloudOpsService
{
    /** 文件已部署但收尾失败时给后台展示的原因；空串 = 失败发生在部署完成之前（或没有失败） */
    private static string $upgradeFinishError = '';

    /**
     * 升级成功后要落库的站点设置：迁移脚本改过设置时以迁移后的为准，避免被本请求里的旧快照盖回去。
     * @param mixed $config 本请求持有的设置  @param mixed $before 迁移前库中设置  @param mixed $after 迁移后库中设置
     */
    public static function settingsAfterUpgrade($config, $before, $after, string $version): array
    {
        if (is_array($after) && $after && ($after !== $before || !is_array($config) || !$config)) $config = $after;
        return array_merge(is_array($config) ? $config : array(), array(
            'name' => 'NiuNIUCms',
            'version' => $version,
            'official_version' => $version,
            'version_date' => time(),
            'upgrade' => 0,
        ));
    }

    public static function upgradeFinishError(): string
    {
        return self::$upgradeFinishError;
    }

    /** 升级前检查：版本号最后要写回 config.php，写不了就不该开始覆盖文件。@return string 空串=可写 */
    public static function upgradeConfigError(string $configFile): string
    {
        clearstatcache(true, $configFile);
        return (is_file($configFile) && is_writable($configFile)) ? '' : '配置文件不存在或不可写：' . basename($configFile);
    }

    /**
     * 升级收尾（文件已全部就位后调用）：数据库迁移 → 清编译缓存 → 写版本号。
     * 版本号最后写：迁移失败时站点仍显示旧版本，可再次点击升级重试；无论成败都清编译缓存，避免新代码配旧产物。
     * 迁移脚本抛异常或 return false 视为失败，脚本保留在原处供排查（下次升级会用包内脚本覆盖）。
     * @param string $migrationFile 迁移脚本绝对路径；空串=本次升级不带迁移
     * @return string 空串=成功；否则为可直接展示的失败原因（细节在 upgrade_error 日志）
     */
    public static function finalizeUpgrade(string $version, string $configFile, string $migrationFile, string $cachePath): string
    {
        // 迁移脚本在本方法作用域内 include，需保持可直接使用 $conf / $config（既有升级包的约定）
        $conf = _SERVER('conf');
        global $config;
        $error = '';
        if ('' !== $migrationFile) {
            try {
                if (!is_file($migrationFile)) {
                    throw new \RuntimeException('migration script missing');
                }
                if (false === (include AddonService::includeFile($migrationFile))) {
                    throw new \RuntimeException('migration script returned false');
                }
                @unlink($migrationFile);
            } catch (\Throwable $e) {
                self::upgradeLogError('update_down error: migration failed: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
                $error = '程序文件已更新，但数据库迁移未完成，版本号未变更。请查看 runtime/log 下的 upgrade_error，处理后重新点击升级';
            }
        }
        // 精确清编译产物（对齐「不要清掉熔断/锁状态」的硬性规定，见 AddonService::clearTmpDir 注释）
        AddonService::clearTmpDir($cachePath);
        if ('' !== $error) return $error;
        if (!file_replace_var($configFile, array('version' => $version))) {
            self::upgradeLogError('update_down error: failed to write version into config.php');
            return '程序文件与数据库已更新，但版本号写入配置文件失败。请确认配置文件可写后重新点击升级';
        }
        return '';
    }

    /**
     * 云端升级链统一错误日志：走 runtime/log 的 upgrade_error 通道，
     * 统一脱敏并受 10MB 自动覆盖策略约束。
     */
    private static function upgradeLogError(string $message): void
    {
        LoggerService::channel('upgrade_error', LoggerService::LEVEL_ERROR, $message);
    }

    /**
     * 商店服务端 base（`conf['cloud_api']`；空=未接商店）。
     * 与 `AddonService::storeBase()` 同口径，只在此处实现一次。
     */
    public static function storeBase()
    {
        $conf = _SERVER('conf');
        $u = trim(isset($conf['cloud_api']) ? (string)$conf['cloud_api'] : '');
        return '' === $u ? '' : rtrim($u, '/') . '/';
    }

    /** 当前请求站点 host（安装上报/补登记口径）；遵循 http_host_allowed() 与 site_host 回退，防止 Host 头欺骗登记 */
    private static function reportHost(): string
    {
        $conf = _SERVER('conf');
        $confArr = is_array($conf) ? $conf : array();
        $domain = (isset($GLOBALS['domain']) && is_array($GLOBALS['domain'])) ? $GLOBALS['domain'] : array();
        $rawHost = preg_replace('#[^A-Za-z0-9._:\[\]-]#', '', (string)_SERVER('HTTP_HOST'));
        if ('' !== $rawHost && (!function_exists('http_host_allowed') || http_host_allowed($rawHost, $domain, $confArr))) {
            return (string)$rawHost;
        }
        $fallback = '';
        if (!empty($confArr['site_host'])) $fallback = (string)$confArr['site_host'];
        if ('' === $fallback) $fallback = (string)_SERVER('SERVER_NAME');
        $fallback = preg_replace('#[^A-Za-z0-9._:\[\]-]#', '', $fallback);
        return (string)$fallback;
    }

    /** 当前请求站点 scheme（统一复用可信代理与 force_https 规则）。 */
    private static function reportScheme(): string
    {
        $conf = _SERVER('conf');
        return http_is_https(is_array($conf) ? $conf : null) ? 'https' : 'http';
    }

    /**
     * 向商店补登记当前站点的异步采集 token。
     *
     * 用途：安装上报漏掉 / 历史 auth_key 变更后 token 漂移时，云端异步采集与替换下发会收到
     * 「无效 token 或站点未启用」；此处按**当前运行配置**重发一份登记并由调用方重试一次请求，
     * 让站点自愈，不要求站长重装或手工改库。
     */
    public static function storeInstallRegister(bool $force = FALSE): array
    {
        $store = self::storeBase();
        if ('' === $store) return array('ok' => FALSE, 'msg' => '未配置商店地址（config: cloud_api），无法补登记 token');
        $conf = _SERVER('conf');
        if (!$force && empty($conf['install_report'])) {
            return array('ok' => FALSE, 'msg' => '安装时未启用安装上报，当前未自动补登记');
        }
        $token = function_exists('store_wire_token') ? (string)store_wire_token() : (function_exists('api_wire_token') ? (string)api_wire_token('api') : '');
        if ('' === $token) return array('ok' => FALSE, 'msg' => '本站缺少采集令牌（auth_key 未配置），无法补登记 token');
        $host = self::reportHost();
        if ('' === $host) return array('ok' => FALSE, 'msg' => '取不到本站域名，无法补登记 token');
        $payload = array(
            'token' => $token,
            'host' => $host,
            'domain' => self::reportScheme() . '://' . $host,
            'serverip' => (string)_SERVER('SERVER_ADDR'),
            'cms_version' => isset($conf['version']) ? (string)$conf['version'] : '',
            'php_version' => PHP_VERSION,
            'sitename' => isset($conf['sitename']) ? (string)$conf['sitename'] : '',
        );
        // 商店登记成功返回 HTTP 200 空正文，参数错误也可能空正文。令牌仅发送给配置的登记端点。
        $raw = https_request($store . 'index.php?api=install', $payload, '', 8, 0, 8 * 1048576, 'cloud', $status, 0);
        $result = is_string($raw) && $raw !== '' ? xn_json_decode($raw) : null;
        $code = $result['code'] ?? null;
        if ($status === 200 && ($raw === '' || $code === 0 || $code === '0')) {
            return array('ok' => TRUE, 'msg' => 'ok');
        }
        $detail = is_array($result) && is_string($result['msg'] ?? null) ? trim($result['msg']) : '';
        if ($status === 0) {
            $err = '未收到商店响应';
        } elseif ($status !== 200) {
            $err = 'HTTP ' . $status . ($detail !== '' ? '，' . $detail : '');
        } elseif ($raw === FALSE) {
            $err = '读取商店回执失败';
        } else {
            $err = $detail !== '' ? $detail : '商店返回了无法确认成功的登记回执';
        }
        if (function_exists('xn_log')) xn_log('store install register rejected: ' . $err, 'cloud');
        return array('ok' => FALSE, 'msg' => '云端注册失败：' . $err);
    }

    /**
     * 云端 code 数据（`cloud_version` / `update_log` / `rsync` / `down_path` / `api` / `list` / `tmpl` / `artapi`）。
     *
     * 走 `{base}api.php` —— API.md §0.1 定义的「CMS 云端 code 抓取入口」，
     * 顶层 JSON、**无 `{code,data}` 壳、无需也不得 `core_decrypt`**（商店不加密）。
     *
     * **已彻底移除 legacy 回退**：旧 `get_code()`（`conf['auth_salt']` +
     * 内置密文 + `core_decrypt`）与旧官方域名（`poster.example.com` / 旧官方云端 `example.com`）**一律不再使用**；
     * 现域名统一来自配置项 `cloud_host`（派生 `cloud_api`）。
     * 未配 `cloud_api` 时**直接返回 null 并留痕**——云功能整体不可用是**显式**的，
     * 而不是静默回落到一个已停用的旧云端（静默回落会让"配置漏了"伪装成"功能正常"）。
     *
     * @param bool $cacheOnly TRUE 时只读缓存绝不发请求（后台入口引导期强制走此路，见 admin.php 注释）
     * @return array|null
     */
    public static function codes($cacheOnly = false)
    {
        $store = self::storeBase();
        if ('' === $store) {
            self::logNoStore('codes');
            return null;
        }
        $raw = cache_get('code');
        if (empty($raw) && !$cacheOnly) {
            $raw = self::storeFetch($store . 'api.php');
        }
        if (empty($raw)) return null;
        $arr = xn_json_decode($raw);
        return is_array($arr) ? $arr : null;
    }

    /**
     * 「未配置 cloud_api」留痕（低频、进程内去重，避免每请求刷日志）。
     */
    private static function logNoStore($where)
    {
        static $logged = FALSE;
        if ($logged) return;
        $logged = TRUE;
        if (function_exists('xn_log')) {
            try { xn_log('cloud_api 未配置，云端功能不可用（legacy 旧云端已于 停用）: ' . $where, 'cloud'); } catch (\Throwable $e) {}
        }
    }

    /**
     * 云端（商店）版本号读取：优先只读 `code` 缓存（cacheOnly，不在渲染/引导期触发网络）；
     * 缓存缺失且 cloud_api 已配置时才回源 storeFetch 一次。cloud_api 未配置恒返 null（留痕 cloud 日志）。
     * 需要「当下真实版本」（如升级页）请用 cloudVersionFresh()——本方法可能返回 600s 内的旧值。
     * @return string|null 版本号（形如 1.0.3，键 cloud_version）；取不到返回 null 由调用方兜底
     */
    public static function cloudVersion()
    {
        $res = self::codes(TRUE);
        if (!is_array($res) && '' !== self::storeBase()) {
            $res = self::codes(FALSE);
        }
        return is_array($res) ? ($res['cloud_version'] ?? null) : null;
    }

    /**
     * 强制向商店确认当下云版本（**忽略 600s 的 `code` 缓存**），供后台「系统升级」页使用。
     *
     * 为什么需要它：后台入口 `admin.php` 按 F-01 加固只读缓存（禁止引导期出网，必须保留），
     * 而 `code` 键 TTL 600s 且**后台路径上没有任何地方刷新它** ⇒ 升级页读到的可能是十分钟前的旧版本；
     * 缓存冷时 `admin.func.php` 更会直接把**本站当前版本**当成云端版本。
     * 症状：升级成功后版本号不前进、后台永远提示可升级（真机实测）。
     * 商店不可达 ⇒ 回落缓存值（不改变既有可用性，也不新增失败模式）。
     *
     * @return string|null 形如 1.0.3；取不到返回 null 由调用方兜底
     */
    public static function cloudVersionFresh()
    {
        if ('' === self::storeBase()) return null;
        $cached = self::codes(TRUE);
        cache_delete('code');
        $fresh = self::codes(FALSE);
        $res = is_array($fresh) ? $fresh : $cached;
        $v = is_array($res) ? ($res['cloud_version'] ?? null) : null;
        return (is_string($v) && '' !== $v) ? $v : null;
    }

    /**
     * 牛牛助手数据（`?macapi`，API.md §0.3，顶层 14 键同序）——取 `{base}?macapi`。
     * 旧海报接口 `https://example.com/?macapi` 已于 停用，无任何回退。
     */
    public static function niuniuzsCodes($cacheOnly = false)
    {
        $apistr = cache_get('niuniuzs_code');
        if (empty($apistr) && !$cacheOnly) {
            $apistr = self::niuniuzsGetCode();
        }
        if (empty($apistr)) {
            return null;
        }
        return xn_json_decode($apistr);
    }

    /**
     * 实时拉取牛牛助手数据（`{cloud_api}?macapi`）并维护 1800s 缓存；
     * 失败/空响应写 60s 退避标记后回落旧缓存（退避窗口内本方法直接返回缓存，不再出网）。
     * cloud_api 未配置 ⇒ 返回空串（fail-closed，不发往旧云端）。超时收紧为 8s。
     * @return string|null 原始 JSON 串；失败且无缓存时可回落到 cache_get 的值（含 NULL）
     */
    public static function niuniuzsGetCode()
    {
        $store = self::storeBase();
        if ('' === $store) {
            self::logNoStore('niuniuzsGetCode');
            return '';
        }
        // ：①超时由默认 30s 收紧到 8s；②失败后 60s 退避。
        // 背景：后台「替换信息」在**已登录**请求上会补一次刷新（见 admin.func.php），
        // 若商店不可达，原实现每个后台页都要同步白等 30s 且每次重试；退避后只在窗口外重试。
        if (cache_get('niuniuzs_code_backoff')) {
            return (string)cache_get('niuniuzs_code');
        }
        $res = https_request($store . '?macapi', '', '', 8, 0, 8 * 1048576, 'cloud');
        if ('' === trim((string)$res)) {
            cache_set('niuniuzs_code_backoff', 1, 60);
            $res = cache_get('niuniuzs_code');
        } else {
            cache_set('niuniuzs_code', $res, 1800);
        }
        return $res;
    }

    /**
     * 商店端点取数（600s 缓存，与 `AddonService::storePlugins()` 同节奏）。
     * 失败返回空串且**不写缓存**（保持 legacy 的"失败不缓存"语义，避免把一次超时固化 10 分钟）。
     */
    private static function storeFetch($url)
    {
        $res = https_request($url, '', '', 15, 0, 8 * 1048576, 'cloud');
        if (!is_string($res) || '' === trim($res)) return '';
        if (is_array(xn_json_decode($res))) {
            cache_set('code', $res, 600);
        }
        return $res;
    }

    /**
     * 读商店最近 30 天替换记录（`{base}index.php?api=replacements`，只读）。
     *
     * 用途：① 后台「查看商店最近 30 天替换记录」页 ② **局域网/内网部署的"拉取应用"**
     * （商店的推送通道 `push-replacements` 按 M4 审查**无条件拒绝私网目标**——push 会带安装令牌，
     * 属刻意收紧，Go 侧还有用例锁定；故商店与站点同处内网时，改由站点**主动拉取**并本地应用）。
     *
     * @return array [行数组, 错误文案]（错误为空串即成功；失败返回空数组，不抛异常）
     */
    public static function storeReplacements(): array
    {
        $store = self::storeBase();
        if ('' === $store) return array(array(), '未配置商店地址（config: cloud_api）');
        $rawBody = (string)https_request($store . 'index.php?api=replacements', '', '', 20, 0, 8 * 1048576, 'cloud');
        return self::parseStoreReplacementsResponse($rawBody);
    }

    /**
     * 解析并校验商店替换清单响应：带签名时只返回验签通过的 list_json 解码结果，
     * 绝不返回未验签的 data.list（防止 signed list_json + tampered list 拼装绕过）。
     * @return array{0:array,1:string} [行数组, 错误文案]
     */
    public static function parseStoreReplacementsResponse(string $rawBody): array
    {
        $arr = xn_json_decode($rawBody);
        if (!is_array($arr) || !isset($arr['data']) || !is_array($arr['data'])) {
            return array(array(), '商店无响应或返回格式异常');
        }
        $data = $arr['data'];
        $rawSig = (array_key_exists('sig', $data) && $data['sig'] !== '' && $data['sig'] !== null)
            ? $data['sig']
            : (array_key_exists('sig', $arr) ? $arr['sig'] : '');
        $hasSig = ($rawSig !== '' && $rawSig !== null);
        if ($hasSig) {
            if (!is_string($rawSig)) {
                return array(array(), '商店替换清单验签失败：签名格式无效');
            }
            $sig = trim($rawSig);
            $exp = intval($data['exp'] ?? ($arr['exp'] ?? 0));
            if ($exp <= time() || $exp > time() + 7 * 86400) {
                return array(array(), '商店替换清单签名已过期或时间戳无效');
            }
            $hasListJson = array_key_exists('list_json', $data);
            if ($hasListJson) {
                if (!is_string($data['list_json'])) {
                    return array(array(), '商店替换清单签名载荷格式无效');
                }
                $signedPayload = $data['list_json'];
            } else {
                if (!isset($data['list']) || !is_array($data['list']) || !array_is_list($data['list'])) {
                    return array(array(), '商店无响应或返回格式异常');
                }
                $signedPayload = (string)json_encode($data['list'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $chk = self::verifyStoreSignature('store_push|' . hash('sha256', $signedPayload) . '|' . $exp, $sig);
            if (!$chk['ok']) {
                return array(array(), '商店替换清单验签失败：' . (string)($chk['msg'] ?? 'invalid signature'));
            }
            if ($hasListJson) {
                $decoded = json_decode($signedPayload, true);
                if (!is_array($decoded) || !array_is_list($decoded)) {
                    return array(array(), '商店替换清单签名载荷格式无效');
                }
                return array($decoded, '');
            }
            return array($data['list'], '');
        }
        if (!isset($data['list']) || !is_array($data['list']) || !array_is_list($data['list'])) {
            return array(array(), '商店无响应或返回格式异常');
        }
        return array($data['list'], '');
    }

    /**
     * 提交一条**域名替换**给商店（新增，后台「设置→地址替换」的「执行替换」按钮）。
     *
     * 契约：`POST {cloud_api}index.php?api=replace` + `token`（= 本站安装时上报的 wire 令牌，
     * 商店按 `installs.token` 且 status=1 校验）+ source_id/code + type(play|pic) +
     * old_domain/new_domain（纯域名，可带端口）+ remark + push(默认 1：登记后商店立即通知
     * rsync-task worker 全站推送；=0 只登记)。商店侧同一张 `domain_replacements` 表、同一套
     * 域名格式闸（与商店后台 `?c=replacements` 的 op=save 等价），两条路都能被 worker 推送消费。
     *
     * 出站仍全程过 `outbound_url_safe`（走 https_request），商店主机在可信豁免名单内。
     */
    public static function storeReplaceSubmit(array $payload): array
    {
        $store = self::storeBase();
        if ('' === $store) return array('ok' => FALSE, 'msg' => '未配置商店地址（config: cloud_api），无法下发替换');
        // M-2 part2：向商店下发/推送替换默认关闭（store_push_on=0）——一次登记即触发全站推送，风险高；
        // 商店端另有 push_api_enabled 闸 + store-key 签名清单双保险。两处任一未开即拒（fail-closed）。
        $conf = _SERVER('conf');
        $spOn = (is_array($conf) && isset($conf['store_push_on'])) ? intval($conf['store_push_on']) : 0;
        if (1 !== $spOn) {
            return array('ok' => FALSE, 'msg' => '本站已禁用向商店下发替换（store_push_on=0）；如需启用请在 config 打开，并确保商店端 push_api_enabled=1 且使用 store-key 签名清单');
        }
        $token = function_exists('store_wire_token') ? (string)store_wire_token() : (function_exists('api_wire_token') ? (string)api_wire_token('api') : '');
        if ('' === $token) return array('ok' => FALSE, 'msg' => '本站缺少采集令牌（auth_key 未配置），无法下发替换');
        $payload['token'] = $token;
        $url = $store . 'index.php?api=replace';
        $raw = https_request($url, $payload, '', 20, 0, 8 * 1048576, 'cloud');
        $arr = xn_json_decode((string)$raw);
        if (!is_array($arr)) {
            self::logNoStore('replace');
            return array('ok' => FALSE, 'msg' => '商店无响应或返回非 JSON（' . $url . '）');
        }
        $msg = trim((string)($arr['msg'] ?? ''));
        if ('' !== $msg && preg_match('#无效 token|站点未启用#u', $msg)) {
            $repair = self::storeInstallRegister();
            if (!empty($repair['ok'])) {
                $raw = https_request($url, $payload, '', 20, 0, 8 * 1048576, 'cloud');
                $arr = xn_json_decode((string)$raw);
                if (!is_array($arr)) {
                    self::logNoStore('replace-retry');
                    return array('ok' => FALSE, 'msg' => '商店补登记后重试替换失败（返回非 JSON）');
                }
            }
        }
        return array(
            'ok'   => (0 === intval($arr['code'] ?? -1)),
            'msg'  => (string)($arr['msg'] ?? ''),
            'data' => (isset($arr['data']) && is_array($arr['data'])) ? $arr['data'] : array(),
        );
    }

    /**
     * 读云端 code 载荷（**统一入口，勿再各自 `cache_get('code') + core_decrypt`**）。
     *
     * 商店服务端**完全不加密**（`API.md` 无任何加密概念、商店代码里没有解密函数），
     * 其 `api.php` 是明文顶层 JSON；只有 legacy 官方云端才走「密文 + `core_decrypt`」。
     * 故按模式分流：store 直接 `json_decode`（**一次解密都不做**）；legacy 先解密再解析。
     *
     * @param bool $cacheOnly TRUE 时只读缓存绝不发请求
     * @return array 解析后的数组；不可用时为空数组
     */
    public static function cloudPayload($cacheOnly = false)
    {
        $res = self::codes($cacheOnly);
        return is_array($res) ? $res : array();
    }

    /**
     * 商店**自陈的 `site_url` 主机**（`?api=site` → `data.site_url`）。
     *
     * 用途：商店用它自己的 `site_url` 拼所有绝对 URL（商店侧 `model/cloud.php::cloud_site_url()`），
     * 而该值与 CMS 的 `cloud_api` **可以不同**（本站实况：商店写 `192.0.2.3:2651`、
     * CMS 配 `127.0.0.1:2651`）。要正确归一，参照系必须是**商店自陈的地址**，而不是拿
     * `cloud_api` 的 host 去猜——后者在两者不一致时必然失配（实测过）。
     *
     * 缓存 600s；取不到返回空串（`storeUrl()` 随即退化为不改写，行为与不归一一致）。
     */
    public static function storeSiteHost()
    {
        static $host = NULL;
        if (NULL !== $host) return $host;
        $host = '';
        $cached = cache_get('store_site_host');
        if (is_string($cached)) { $host = $cached; return $host; }
        $store = self::storeBase();
        if ('' === $store) return $host;
        $arr = xn_json_decode((string)https_request($store . '?api=site', '', '', 10, 0, 8 * 1048576, 'cloud'));
        $u = (is_array($arr) && isset($arr['data']['site_url'])) ? (string)$arr['data']['site_url'] : '';
        $h = strtolower((string)parse_url($u, PHP_URL_HOST));
        if ('' !== $h) {
            $host = $h;
            cache_set('store_site_host', $h, 600);
        }
        return $host;
    }

    /**
     * 商店生成的**绝对 URL 归一为对客户端可达的地址**。
     *
     * 商店把自身配置的 `site_url` 写进它生成的绝对 URL（`api.php` 的 `tmpl.*.pic`/`downurl`、
     * `rsync`、`down_path`，`?api=plugin|template` 的图标与 `download_url`）。当商店 `site_url`
     * 与 CMS 的 `cloud_api` 不同（本站实况：商店写 `192.0.2.3:2651`，CMS 配 `127.0.0.1:2651`），
     * 客户端拿到的就是**不可达地址**；且该来源不符合显式商店请求的 `outbound_request_context()` 精确来源限制，
     * 会被 `outbound_url_safe()` 直接拦下，表现为"下载失败"而无明显线索。
     *
     * 处置：URL 主机**恰为商店主机**（`cloud_api` 的 host）时，只取 path+query+fragment 拼回
     * `cloud_api` 基址——仍走商店、路径不变，但落到可达地址上。非商店主机的绝对 URL 与
     * 相对路径一律原样返回（**不越权改写**）。
     *
     * @param string $url 云端给出的 URL
     * @return string 可用于请求的 URL；无法处理时原样返回
     */
    public static function storeUrl($url)
    {
        if (!is_string($url)) return '';
        $url = trim($url);
        if ('' === $url) return '';
        $store = self::storeBase();
        if ('' === $store) return $url;
        if (!preg_match('#^https?://#i', $url)) return $url;
        $uHost = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ('' === $uHost) return $url;
        // 参照系：商店自陈 site_url 的 host；取不到时退回 cloud_api 的 host
        $refs = array_filter(array(
            self::storeSiteHost(),
            strtolower((string)parse_url($store, PHP_URL_HOST)),
        ), function ($h) { return '' !== $h; });
        if (!in_array($uHost, $refs, TRUE)) return $url;   // 非商店主机 → 不越权改写
        $path = (string)parse_url($url, PHP_URL_PATH);
        $q = parse_url($url, PHP_URL_QUERY);
        $f = parse_url($url, PHP_URL_FRAGMENT);
        return rtrim($store, '/') . $path
            . (is_string($q) && '' !== $q ? '?' . $q : '')
            . (is_string($f) && '' !== $f ? '#' . $f : '');
    }

    /**
     * 云端返回的资源地址归一（配合 store 模式）。
     *
     * **为什么要它**：legacy 云端把这些字段以**密文**下发（`hb`/`rsync`/`down_path` 均需
     * `core_decrypt()` 还原）；而 商店服务端**完全不加密**，其 `api.php` 下发的是**明文地址**——
     * ** `hb` 为绝对 URL**（实测 `http://api.example.com/?hb`；旧版是站内相对 `/?hb`），
     * `rsync`/`down_path` 同为绝对 URL。实测 `core_decrypt('/?hb')` 返回**空串**
     * （明文本就不是合法 base64+AES 载荷）——若不做分支，store 模式下
     * `VodEditService::posterSync()` 会静默失效、海报一张也同步不到。
     *
     * 口径：**先归一可达地址、绝不解密**（商店不加密）。绝对 http(s) 原样放行、站内相对路径补商店基址、
     * 商店自陈主机的绝对 URL 改写为 `cloud_api` 基址；其余（空值/非法 scheme）返回空串。
     * 旧 legacy 的 `core_decrypt` 分支已于 移除。
     *
     * @param mixed $value 云端字段原值
     * @return string 可用地址；不可用时为空串
     */
    public static function cloudUrl($value)
    {
        if (!is_string($value)) return '';
        $v = trim($value);
        if ('' === $v) return '';
        // 修复（海报更新恒 0 条）：商店曾以**站内相对路径** `"/?hb"` 下发（API.md §0.1 旧例），
        // 旧实现原样返回 ⇒ 调用方拿 `/?hb` 去 https_request（无 host）必然失败。现商店下发绝对 URL，
        // 但**两种形态都必须兼容**（老商店/缓存里的旧值）：站内相对路径一律补**商店基址**
        // （绝不当作本站路径——那是商店的路径）。
        if (str_starts_with($v, '/') && 0 !== strpos($v, '//')) {
            $store = self::storeBase();
            if ('' === $store) return '';
            $v = rtrim($store, '/') . $v;
        }
        $v = self::storeUrl($v);
        return (preg_match('#^https?://#i', $v) || str_starts_with($v, '/')) ? $v : '';
    }

/**
     * 校验 Ed25519 detached 签名。`$message` 为被签名原文（主题/插件默认=zip 的 hex sha256；
     * CMS 升级/store_push 用清单串）。fail-closed。
     * @param string $message 被签名消息
     * @param string $sigB64  base64 签名
     * @return array{ok:bool,msg:string}
     */
    public static function verifyStoreSignature($message, $sigB64)
    {
        $message = (string)$message;
        $sigB64 = trim((string)$sigB64);
        if (!defined('NNCMS_STORE_SIGN_PUBKEY') || '' === (string)NNCMS_STORE_SIGN_PUBKEY) {
            return array('ok' => FALSE, 'msg' => '缺少商店签名公钥（NNCMS_STORE_SIGN_PUBKEY 未定义），已拒绝安装');
        }
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            return array('ok' => FALSE, 'msg' => '服务器未启用 libsodium（sodium）扩展，无法校验商店包签名，已拒绝安装（请启用 php-sodium 后重试）');
        }
        if ('' === $sigB64) {
            return array('ok' => FALSE, 'msg' => '商店未随包下发签名（可能为旧版商店或包未签名），已拒绝安装');
        }
        if (!preg_match('~^[A-Za-z0-9+/]+={0,2}$~', $sigB64)) {
            return array('ok' => FALSE, 'msg' => '商店包签名格式非法，已拒绝安装');
        }
        $pk = base64_decode((string)NNCMS_STORE_SIGN_PUBKEY, TRUE);
        $sig = base64_decode($sigB64, TRUE);
        if (FALSE === $pk || FALSE === $sig
            || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return array('ok' => FALSE, 'msg' => '商店签名或公钥长度非法，已拒绝安装');
        }
        $ok = FALSE;
        try { $ok = sodium_crypto_sign_verify_detached($sig, $message, $pk); }
        catch (\Throwable $e) { $ok = FALSE; }
        return $ok ? array('ok' => TRUE, 'msg' => '')
                   : array('ok' => FALSE, 'msg' => '商店包签名校验未通过（包可能被篡改，或密钥不匹配），已拒绝安装');
    }

    /**
     * R3-2：CMS 升级包清单验签。消息格式 `cms|upgrade|<version>|<sha256>|<expiry_unix>`
     * （兼容无过期字段的 `cms|upgrade|<version>|<sha256>` 域分离清单，拒绝纯 sha256 跨制品重放）。
     * 校验类型、未过期、sha256 一致。
     * @return array{ok:bool,msg:string}
     */
    public static function verifyStoreManifest($type, $name, $version, $sha256Hex, $sigB64, $expiry = 0)
    {
        $type = strtolower(trim((string)$type));
        $name = trim((string)$name);
        $version = trim((string)$version);
        $sha256Hex = strtolower(trim((string)$sha256Hex));
        $expiry = intval($expiry);
        if (!in_array($type, array('cms', 'upgrade'), true)) {
            return array('ok' => FALSE, 'msg' => '升级包签名类型不匹配（期望 cms/upgrade）');
        }
        if ($expiry > 0 && $expiry < time()) {
            return array('ok' => FALSE, 'msg' => '升级包签名已过期，已拒绝安装');
        }
        if (!preg_match('/^[a-f0-9]{64}$/', $sha256Hex)) {
            return array('ok' => FALSE, 'msg' => '升级包摘要格式非法，已拒绝安装');
        }
        // 优先清单消息（含过期时间；0=不过期）
        $msg = 'cms|upgrade|' . $version . '|' . $sha256Hex . '|' . $expiry;
        $chk = self::verifyStoreSignature($msg, $sigB64);
        if ($chk['ok']) return $chk;
        // 兼容无过期字段的 CMS 专属清单（仍绑定 cms|upgrade|version 域分离，拒绝主题/插件纯 sha256 跨制品重放）
        if ($expiry <= 0) {
            $msg2 = 'cms|upgrade|' . $version . '|' . $sha256Hex;
            $chk2 = self::verifyStoreSignature($msg2, $sigB64);
            if ($chk2['ok']) return $chk2;
        }
        return array('ok' => FALSE, 'msg' => '升级包清单签名校验未通过（包可能被篡改、类型不匹配或密钥不符），已拒绝安装');
    }

    /**
     * 商店插件/主题包验签：签名必须覆盖 `type|name|version|sha256|expiry`，优先取 X-Store-Manifest-Sig 头，
     * 没有该头时 X-Store-Sig 里的签名也要满足同样格式。只签 sha256 的旧签名不接受：
     * 它不绑定类型、目录和版本，剥掉清单头就能拿别的包或旧版本顶替。
     * @return array{ok:bool,msg:string}
     */
    public static function verifyStorePackageSignature(string $type, string $name, string $version, string $sha256Hex, string $sigB64, int $expiry = 0, string $manifestSigB64 = ''): array
    {
        $type = strtolower(trim($type));
        $name = trim($name);
        $version = trim($version);
        $sha256Hex = strtolower(trim($sha256Hex));
        $manifestSigB64 = trim($manifestSigB64);
        if ($expiry > 0 && $expiry < time()) {
            return array('ok' => FALSE, 'msg' => '商店包签名已过期，已拒绝安装');
        }
        if (!preg_match('/^[a-f0-9]{64}$/', $sha256Hex)) {
            return array('ok' => FALSE, 'msg' => '商店包摘要格式非法，已拒绝安装');
        }
        if ($type === '' || $name === '') {
            return array('ok' => FALSE, 'msg' => '商店包缺少类型或目录，无法校验签名，已拒绝安装');
        }
        $sig = $manifestSigB64 !== '' ? $manifestSigB64 : $sigB64;
        $message = $type . '|' . $name . '|' . $version . '|' . $sha256Hex;
        $chk = self::verifyStoreSignature($message . '|' . $expiry, $sig);
        if (!$chk['ok'] && $expiry <= 0) {
            // 不带过期字段的清单串同样绑定类型、目录和版本
            $noExpiry = self::verifyStoreSignature($message, $sig);
            if ($noExpiry['ok']) return $noExpiry;
        }
        return $chk;
    }

    /**
     * 升级包版本准入校验（防回滚与版本调包）：
     * - 包内版本号不能为空；
     * - 传入了预期版本时必须精确一致；
     * - 不能低于当前站点版本（同版本允许用于修复安装）。
     */
    public static function upgradeVersionAllowed(string $pkgVer, string $currentVer, string $expectedVer = ''): bool
    {
        $pkgVer = trim($pkgVer);
        $currentVer = trim($currentVer);
        $expectedVer = trim($expectedVer);
        if ('' === $pkgVer) return false;
        if ('' !== $expectedVer && $pkgVer !== $expectedVer) return false;
        if ('' !== $currentVer && version_compare($pkgVer, $currentVer, '<')) return false;
        return true;
    }

    /**
     * 纯词法解析「仅返回字符串字面量列表」的 PHP 文件（如 upgrade_deleted.php），全程不 include/不执行任何代码。
     * 只允许 `<?php return array('a', ...);` 或 `<?php return ['a', ...];`（可含注释与尾逗号）；
     * 含任何变量、调用、常量、拼接、键映射、双引号插值或尾随语句一律返回 null。
     */
    public static function loadLiteralStringListPhp(string $file): ?array
    {
        if (!is_file($file)) return null;
        $code = @file_get_contents($file);
        if (!is_string($code) || '' === $code) return null;
        if (str_starts_with($code, "\xEF\xBB\xBF")) {
            $code = substr($code, 3);
        }
        $raw = @token_get_all($code);
        if (!is_array($raw) || empty($raw)) return null;
        $tokens = array();
        foreach ($raw as $t) {
            if (is_array($t)) {
                if (in_array($t[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) continue;
                $tokens[] = $t;
            } else {
                $tokens[] = array(0, $t);
            }
        }
        $n = count($tokens);
        if ($n < 5 || $tokens[0][0] !== T_OPEN_TAG || $tokens[1][0] !== T_RETURN) return null;
        $pos = 2;
        if ($tokens[$pos][0] === T_ARRAY) {
            $pos++;
            if ($pos >= $n || $tokens[$pos][1] !== '(') return null;
            $close = ')';
            $pos++;
        } elseif ($tokens[$pos][1] === '[') {
            $close = ']';
            $pos++;
        } else {
            return null;
        }
        $items = array();
        $expectItem = true;
        $closed = false;
        while ($pos < $n) {
            $tok = $tokens[$pos];
            if ($tok[0] === 0 && $tok[1] === $close) {
                $closed = true;
                $pos++;
                break;
            }
            if (!$expectItem) {
                if ($tok[0] === 0 && $tok[1] === ',') {
                    $expectItem = true;
                    $pos++;
                    continue;
                }
                return null;
            }
            if ($tok[0] !== T_CONSTANT_ENCAPSED_STRING) return null;
            $val = self::decodePhpStringLiteral((string)$tok[1]);
            if ($val === null) return null;
            $items[] = $val;
            $expectItem = false;
            $pos++;
        }
        if (!$closed) return null;
        if ($pos >= $n || $tokens[$pos][0] !== 0 || $tokens[$pos][1] !== ';') return null;
        $pos++;
        if ($pos < $n && $tokens[$pos][0] === T_CLOSE_TAG) {
            $pos++;
            if ($pos < $n && $tokens[$pos][0] === T_INLINE_HTML && '' === trim((string)$tokens[$pos][1])) {
                $pos++;
            }
        }
        if ($pos !== $n) return null;
        return $items;
    }

    /** 仅解码无插值的 PHP 字符串字面量（单引号 / 双引号），用于 loadLiteralStringListPhp */
    private static function decodePhpStringLiteral(string $lit): ?string
    {
        $len = strlen($lit);
        if ($len < 2) return null;
        $q = $lit[0];
        if ($lit[$len - 1] !== $q) return null;
        $inner = substr($lit, 1, -1);
        if ($q === "'") {
            return str_replace(array("\\\\", "\\'"), array("\\", "'"), $inner);
        }
        if ($q === '"') {
            return stripcslashes($inner);
        }
        return null;
    }

    /**
     * 下载并应用云端升级包（整站覆盖，高危写路径）。链路与防线：
     * ① $url 非 http(s) 形态先试 core_decrypt 还原（兼容商店旧密文下发），仍不合法拒绝；
     * ② 主机白名单纵深 = 仅 cloud_api 主机及其子域（302 逐跳复查不变）；
     * ③ http_download_to_file 流式下载（200MB 上限、全程 120 秒、PK 魔数校验）落 runtime/cache/<版本>.zip；
     * ④ zip 闸：条目 ≤5000、validateUpgradeZip、总解压体积 ≤1GB、符号链接条目拒收；
     * ⑤ 解压临时目录 → 复制回站点根；记录版本以包内自陈为准（与传入不一致时按包内值并写 upgrade_error 日志）。
     * 任一闸失败即返回 FALSE 并清理已下载的包。
     * 从下载到收尾全程持有 acquireUpgradeLock() 的独占锁，同一站点同时只会有一个升级在跑；浏览器断开不会中断。
     * @param string $url 商店下发的包地址（明文或 core_encrypt 密文）
     * @param string $cloud_version 商店下发版本号（仅用作临时路径命名，最终记录值取包内版本）
     * @return bool TRUE=下载校验并覆盖成功；FALSE=任一环节拒绝（error_log 留痕）
     */
    public static function updateDown($url, $cloud_version)
    {
        // 从下载到收尾要跑几分钟：浏览器断开、默认的执行时长上限都不能把进程停在写文件的半途
        @ignore_user_abort(true);
        function_exists('set_time_limit') && @set_time_limit(300);
        $conf = _SERVER('conf');         global $config;
        self::$upgradeFinishError = '';
        $configFile = \nncms_runtime_path_w('config.php');
        $configError = self::upgradeConfigError($configFile);
        if ('' !== $configError) {
            self::upgradeLogError('update_down error: ' . $configError . '（未改动任何站点文件）');
            return false;
        }
        if (!class_exists('ZipArchive')) {
            self::upgradeLogError('update_down error: PHP zip extension not loaded (ZipArchive missing)');
            return false;
        }
        if (!is_string($url) || $url === '') {
            self::upgradeLogError('update_down error: invalid download url payload');
            return false;
        }
        if (!preg_match('#^https?://#i', $url)) {
            self::upgradeLogError('update_down error: unsupported download url');
            return false;
        }
        // 域名白名单纵深防御（上线前加固；收敛为**单一来源**）：
        // 升级包**只允许 `cloud_api` 主机**（含其子域）。官方 niuniuzs/niuniucms 域名已按裁定
        // 彻底退出（`cloud_api` 为唯一源），不再保留兼容白名单。
        // 防的是「cloud_api 响应被篡改后指向任意地址」；SSRF 守卫（scheme+DNS+内网段）与
        // ssl_verify 为第一道防线，**逐跳重定向复查保持不变**（302 到非白名单主机仍被拒）。
        $cloudHosts = array();
        $storeHost = strtolower((string)parse_url(self::storeBase(), PHP_URL_HOST));
        if ('' !== $storeHost) $cloudHosts[] = $storeHost;
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        $hostAllowed = false;
        foreach ($cloudHosts as $cloudHost) {
            if ($host === $cloudHost || substr($host, -strlen('.' . $cloudHost)) === '.' . $cloudHost) {
                $hostAllowed = true;
                break;
            }
        }
        if ('' === $host || !$hostAllowed) {
            self::upgradeLogError('update_down error: download host not allowed');
            return false;
        }
        if ('https' === strtolower((string)parse_url(self::storeBase(), PHP_URL_SCHEME)) && 0 === stripos($url, 'http://')) {
            $url = 'https://' . substr($url, 7);
        }
        $cloud_version = trim(basename((string)$cloud_version));
        if ('' === $cloud_version || !preg_match('/^[0-9]+(?:\.[0-9]+){1,3}(?:-[A-Za-z0-9._-]+)?$/D', $cloud_version)) {
            self::upgradeLogError('update_down error: invalid cloud_version format');
            return false;
        }
        $lockFp = self::acquireUpgradeLock((string)($conf['cache_path'] ?? ''));
        if (!is_resource($lockFp)) return false;
        $save_path = APP_PATH . 'runtime/cache/upgrade_' . $cloud_version . '_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.zip';
        try {
        $dl = http_download_to_file($url, $save_path, 200 * 1048576, 60, 5, 'PK', 120, 'cloud', $cloudHosts);
        if (!$dl['ok'] || $dl['bytes'] < 4) {
            if (is_file($save_path)) @unlink($save_path);
            self::upgradeLogError('update_down error: download failed (' . $dl['error'] . ', ' . $dl['bytes'] . 'B)');
            return false;
        }
        // R3-2：CMS 升级包**强制**验签（fail-closed，与主题/插件同口径）。去掉 X-Store-Sig 即拒绝（防降级）。
        // 优先使用新版清单签名头 X-Store-Manifest-Sig，兼容旧版 X-Store-Sig；先读包内自陈版本做权威清单验签，避免后台 600s 缓存版本滞后误拒合法新包。
        $cmsSig = (string)($dl['store_manifest_sig'] ?? '') !== ''
            ? (string)$dl['store_manifest_sig']
            : (string)($dl['store_sig'] ?? '');
        if ('' === $cmsSig) {
            @unlink($save_path);
            self::upgradeLogError('update_down signature rejected: missing X-Store-Sig (unsigned upgrade packages are not allowed)');
            return false;
        }
        $destpath = APP_PATH;
        $zip = new \ZipArchive();
        if ($zip->open($save_path) !== TRUE) {
            // 发布前检查修复（B-6）：失败路径清理已下载的升级包，防 runtime/cache 残留 zip
            @unlink($save_path);
            self::upgradeLogError('ZipArchive error: cannot open ' . $save_path);
            return false;
        }
        // 条目数限制（防 zip 炸弹）
        $zipNumFiles = (int)$zip->numFiles;
        if ($zipNumFiles > 5000) {
            $zip->close();
            @unlink($save_path);
            self::upgradeLogError('ZipArchive error: too many entries');
            return false;
        }
        if (!self::validateUpgradeZip($zip)) {
            $zip->close();
            @unlink($save_path);
            return false;
        }
        // 版本号以包内 `core/config/config.default.php` 自陈 version 为权威源，严禁缺失、与下发不一致或低于当前版本（防降级重放）。
        $pkgVer = self::packageVersionFromZip($save_path);
        $currentVer = defined('APP_VERSION') ? (string)APP_VERSION : (string)($conf['version'] ?? '');
        if (!self::upgradeVersionAllowed($pkgVer, $currentVer, (string)$cloud_version)) {
            $zip->close();
            @unlink($save_path);
            self::upgradeLogError('update_down version rejected: pkg=' . $pkgVer . ' expected=' . $cloud_version . ' current=' . $currentVer);
            return false;
        }
        $sigExp = intval($dl['store_sig_exp'] ?? 0);
        $sigChk = self::verifyStoreManifest('cms', 'upgrade', $pkgVer, (string)$dl['sha256'], $cmsSig, $sigExp);
        if (!$sigChk['ok']) {
            $zip->close();
            @unlink($save_path);
            self::upgradeLogError('update_down signature rejected: ' . $sigChk['msg']);
            return false;
        }
        $cloud_version = $pkgVer;
        // 解压前逐条目校验：总解压体积上限 1GB + 符号链接条目直接拒绝（审计修复）
        $totalSize = 0;
        for ($i = 0; $i < $zipNumFiles; $i++) {
            $st = $zip->statIndex($i);
            if ($st === false) continue;
            $totalSize += intval($st['size']);
            if ($totalSize > 1024 * 1048576) {
                $zip->close();
                @unlink($save_path);
                self::upgradeLogError('ZipArchive error: total uncompressed size exceeds limit');
                return false;
            }
            $opsys = 0;
            $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && ($opsys & 0xFF) === 3 && (($attr >> 16) & 0xF000) === 0xA000) {
                $zip->close();
                @unlink($save_path);
                self::upgradeLogError('ZipArchive error: symlink entry rejected: ' . $st['name']);
                return false;
            }
        }
        // 解压到唯一临时目录 → 删除符号链接条目 → 校验提取结果 → 再复制回站点根
        $tmpdir = APP_PATH . 'runtime/cache/upgrade_tmp_' . $cloud_version . '_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '/';
        @mkdir($tmpdir, 0755, true);
        if (!is_dir($tmpdir)) {
            $zip->close();
            @unlink($save_path);
            self::upgradeLogError('ZipArchive error: cannot create tmp dir');
            return false;
        }
        $extracted = self::extractZipBounded($zip, $tmpdir, 1024 * 1048576);
        $zip->close();
        if (!$extracted) {
            @unlink($save_path);
            rmdir_recusive($tmpdir, 0);
            self::upgradeLogError('ZipArchive error: extractTo failed');
            return false;
        }
        $hasUpgradeSql = is_file($tmpdir . 'runtime/upgrade_sql.php');
        // 扫描解压产物，删除符号链接（文件与目录）——发布前检查修复（B-6）：
        // glob 不匹配点前缀条目（.x 软链可存活到 copy_recusive 被跟随复制），
        // 改 scandir 栈式遍历（含点条目；is_link 先于 is_dir 判定，不跟链下钻）。
        $scanStack = array($tmpdir);
        while ($scanStack) {
            $scanDir = array_pop($scanStack);
            $scanEntries = @scandir($scanDir);
            if (!is_array($scanEntries)) continue;
            foreach ($scanEntries as $scanEntry) {
                if ('.' === $scanEntry || '..' === $scanEntry) continue;
                $scanPath = $scanDir . $scanEntry;
                if (is_link($scanPath)) { @unlink($scanPath); continue; }
                if (is_dir($scanPath)) $scanStack[] = $scanPath . '/';
            }
        }
        // 升级包是「出厂态」（内置插件 conf.json 一律 installed=0/enable=0），而本方法是
        // 整包覆盖 APP_PATH —— 不做保留会把线上已启用插件静默关停（发布打包轮）。
        // 快照/回填只针对**升级前已存在的插件目录**：包内新增插件不在快照内，保持包内出厂态，
        // 不会出现"表还没建就被启用"。与 AddonService::installFromUpload 的 $keepFlags=TRUE 同一约定。
        //
        // 事务式可回滚发布（UpgradeDeployService）：
        //   ① 全量预检：校验全部条目归属、无目标符号链接、全部路径可写、剩余磁盘空间 ≥ 2x、备份目录可写（不通过不碰任何活文件）；
        //   ② 逐文件备份旧文件并校验体积 → 同目录临时文件原子写入 + rename 替换 + opcache_invalidate；
        //   ③ 任意文件写入失败即自动逆序恢复所有已覆盖文件并删除新增文件/目录，彻底消除"半升级坏站"与"静默假成功"。
        $pluginState = self::snapshotPluginState();
        $excludeFiles = array('install.lock', 'core/install.lock', 'data/install.lock');
        foreach (array('config', 'database', 'domain', 'throttle', 'site') as $_cfgName) {
            $excludeFiles[] = 'core/config/' . $_cfgName . '.php';
            $excludeFiles[] = 'data/' . $_cfgName . '.php';
        }
        // 后台入口：出厂包只带 admin.php，线上入口在安装时已随机改名。发布前就把包内 admin.php 改成线上文件名，
        // 入口才会和其他文件走同一套预检（可写性、符号链接）、备份与回滚，默认名 admin.php 也不会落到站点根。
        $liveAdminEntry = isset($conf['admin_entry']) ? trim((string)$conf['admin_entry']) : '';
        $pkgHasEntry = is_file($tmpdir . 'admin.php');
        $hadLiveEntry = false;
        $entryStaged = false;
        if ('' !== $liveAdminEntry && (strcasecmp($liveAdminEntry, 'admin.php') !== 0 || self::isSeparateAdminEntry(APP_PATH, $liveAdminEntry))) {
            if (!preg_match('#^[A-Za-z0-9_\-]{1,64}\.php$#D', $liveAdminEntry)) {
                // 不知道线上入口是哪个文件，没法升级它；根目录原本没有 admin.php 时也不要新放一个出来
                if (!file_exists(APP_PATH . 'admin.php')) {
                    $excludeFiles[] = 'admin.php';
                    self::upgradeLogError('update_down: admin_entry invalid, admin entry not upgraded: ' . $liveAdminEntry);
                }
            } elseif (!$pkgHasEntry) {
                $excludeFiles[] = $liveAdminEntry;
            } else {
                // 包里另有同名文件（不分大小写）时只能留下一个，入口和那个文件必有一个被盖掉，宁可不升级
                $nameTaken = false;
                foreach ((array)@scandir($tmpdir) as $_pkgName) {
                    if ('admin.php' !== $_pkgName && strcasecmp((string)$_pkgName, $liveAdminEntry) === 0) $nameTaken = true;
                }
                $entryStaged = !$nameTaken && @rename($tmpdir . 'admin.php', $tmpdir . $liveAdminEntry);
                if (!$entryStaged) {
                    @unlink($save_path);
                    rmdir_recusive($tmpdir, 0);
                    self::upgradeLogError('update_down rejected: cannot stage admin entry as ' . $liveAdminEntry . ($nameTaken ? ' (the package already contains a file with this name, change admin_entry first)' : ''));
                    return false;
                }
                $hadLiveEntry = is_file(APP_PATH . $liveAdminEntry);
            }
        }
        $pkgRetiredFile = $tmpdir . 'core/config/upgrade_deleted.php';
        $liveRetiredFile = APP_PATH . 'core/config/upgrade_deleted.php';
        if (is_file($pkgRetiredFile)) {
            $retiredRaw = self::loadLiteralStringListPhp($pkgRetiredFile);
            if ($retiredRaw === null) {
                @unlink($save_path);
                rmdir_recusive($tmpdir, 0);
                self::upgradeLogError('update_down rejected: invalid or non-literal upgrade_deleted.php in package');
                return false;
            }
            $retiredFiles = $retiredRaw;
        } elseif (is_file($liveRetiredFile)) {
            $retiredFiles = self::loadLiteralStringListPhp($liveRetiredFile) ?? array();
        } else {
            $retiredFiles = array();
        }
        $retiredFiles = self::retiredFilesToDelete($retiredFiles, $pluginState);
        // 预清理磁盘上可能残留的历史 runtime/upgrade_sql.php，仅在本次验签升级包确实携带该迁移脚本时才执行
        $upgradefile = APP_PATH . 'runtime/upgrade_sql.php';
        if (is_file($upgradefile)) {
            @unlink($upgradefile);
        }
        $deploy = UpgradeDeployService::applyDirectory($tmpdir, APP_PATH, array(
            'exclude_prefixes' => array(
                'data/',
                'upload/',
                'runtime/cache/',
                'runtime/log/',
                'runtime/backup/',
                'runtime/session/',
            ),
            'exclude_files' => $excludeFiles,
            'delete_files' => $retiredFiles,
        ));
        rmdir_recusive($tmpdir, 0);
        if (!$deploy['ok']) {
            if (is_file($save_path)) @unlink($save_path);
            if (($deploy['stage'] ?? '') !== 'preflight' && ($deploy['stage'] ?? '') !== 'collect') {
                // 回滚完成后仅恢复插件启用状态；applyDirectory 已将后台入口回滚至原状，禁止在回滚态调用 syncAdminEntry 以免误删入口
                self::restorePluginState($pluginState);
            }
            $rbMsg = (($deploy['stage'] ?? '') === 'preflight' || ($deploy['stage'] ?? '') === 'collect')
                ? '未改动任何站点文件'
                : sprintf('已自动回滚 %d 个文件（回滚异常 %d 个）', (int)($deploy['rolled_back'] ?? 0), count((array)($deploy['rollback_errors'] ?? array())));
            $errMsg = (string)($deploy['error'] ?? 'unknown error');
            xn_log('云端升级中止：' . $errMsg . '；' . $rbMsg . ' —— 如为权限问题请 chown -R www:www 站点根目录后重试', 'upgrade_error');
            self::upgradeLogError('update_down aborted (' . (string)($deploy['stage'] ?? 'unknown') . '): ' . $errMsg . ' | ' . $rbMsg);
            return false;
        }
        self::restorePluginState($pluginState);
        if ($entryStaged) {
            // 入口已随事务写到线上文件名，这里只清掉以前的升级留在根目录的默认 admin.php；
            // 线上入口原先不存在时先留着它：管理员可能正是从 admin.php 进来的
            if ($hadLiveEntry) self::removeDefaultAdminEntry(APP_PATH, $liveAdminEntry);
        } elseif ($pkgHasEntry) {
            self::syncAdminEntry();
        }
        if (is_file($save_path)) @unlink($save_path);
        // 版本号属启动期配置：入口与云版本展示在 KV 注入前即读取，保留物理写 config.php；收尾任一步失败返回 false 避免假成功
        $settingsBefore = setting_get('conf');
        self::$upgradeFinishError = self::finalizeUpgrade($cloud_version, $configFile, $hasUpgradeSql ? $upgradefile : '', (string)$conf['cache_path']);
        if ('' !== self::$upgradeFinishError) return false;
        $config = self::settingsAfterUpgrade($config, $settingsBefore, setting_get('conf'), $cloud_version);
        setting_set('conf', $config);
        return TRUE;
        } finally {
            // 只解锁、不删锁文件：删掉它会让正等着的进程锁到另一个文件上，互斥就失效了
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }

    /**
     * 抢占本站点的升级独占锁（非阻塞 flock）。
     *
     * 锁跟着文件句柄走，进程退出时由系统自动释放，因此不需要「超过多少秒算过期」——旧的 120 秒过期回收
     * 会在升级还没结束时放进第二个升级，且先结束的一方会删掉后来者的锁。
     * 优先用缓存目录里的点文件（清缓存不会删它）；缓存目录不可写时退到系统临时目录，文件名按站点根路径区分。
     *
     * @return resource|null 已加锁的句柄；已有升级在跑或两处都建不了锁文件时为 null（已写 upgrade_error 日志）
     */
    private static function acquireUpgradeLock(string $cachePath): mixed
    {
        $files = array();
        if ('' !== $cachePath && is_dir($cachePath)) $files[] = rtrim($cachePath, '/\\') . '/.cms_upgrade.lock';
        $files[] = rtrim(sys_get_temp_dir(), '/\\') . '/nncms_upgrade_' . substr(hash('sha256', (string)(realpath(APP_PATH) ?: APP_PATH)), 0, 16) . '.lock';
        foreach ($files as $file) {
            if (is_link($file)) continue;
            // 锁文件可能是另一个系统用户（如命令行）建的，没有写权限时只读打开同样能加锁
            $lockFp = @fopen($file, 'cb') ?: @fopen($file, 'rb');
            if (!is_resource($lockFp)) continue;
            $busy = 0;
            if (flock($lockFp, LOCK_EX | LOCK_NB, $busy)) return $lockFp;
            fclose($lockFp);
            if ($busy) {
                self::upgradeLogError('update_down error: another upgrade is already in progress');
                return null;
            }
            // 走到这里说明该文件系统不支持文件锁，换下一个位置
        }
        self::upgradeLogError('update_down error: cannot create the upgrade lock file');
        return null;
    }

    /**
     * 升级包条目路径安全校验（M1 加固）
     * 规范化后逐段检查：拒绝 `..` 段 / 绝对路径 / Windows 盘符 / NUL / 空名及 data/ 运行时配置覆盖
     * @param \ZipArchive $zip 已打开的 zip
     * @return bool true=全部条目安全
     */
    public static function validateUpgradeZip(\ZipArchive $zip)
    {
        $seen = array();
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = (string)$zip->getNameIndex($i);
            if ($entry === '' || str_contains($entry, "\0")) {
                self::upgradeLogError('ZipArchive error: illegal path in entry ' . $entry);
                return false;
            }
            $norm = str_replace('\\', '/', $entry);
            while (str_starts_with($norm, './')) {
                $norm = substr($norm, 2);
            }
            // 拒绝绝对路径（前导 / 或 Windows 盘符）、空名及含空段 `//` 的路径
            if ($norm === '' || $norm[0] === '/' || str_contains($norm, ':') || str_contains(rtrim($norm, '/'), '//')) {
                self::upgradeLogError('ZipArchive error: illegal path in entry ' . $entry);
                return false;
            }
            // 拒绝符号链接条目（Unix S_IFLNK）
            $opsys = 0;
            $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr)
                && (($opsys & 0xFF) === \ZipArchive::OPSYS_UNIX)
                && ((($attr >> 16) & 0170000) === 0120000)) {
                self::upgradeLogError('ZipArchive error: symlink entry rejected: ' . $entry);
                return false;
            }
            foreach (explode('/', rtrim($norm, '/')) as $seg) {
                if ($seg === '' || $seg === '..' || $seg === '.' || rtrim($seg, '. ') !== $seg) {
                    self::upgradeLogError('ZipArchive error: illegal path in entry ' . $entry);
                    return false;
                }
            }
            // 禁止升级包覆盖运行时配置数据目录 data/、遗留 core/config/ 及安装锁文件
            $lowerNorm = strtolower($norm);
            if (preg_match('#^(?:data|core/config)/(?:config|database|domain|throttle|site)\.php$#', $lowerNorm)
                || preg_match('#^(?:data/|core/)?install\.lock$#', $lowerNorm)) {
                self::upgradeLogError('ZipArchive error: runtime config overwrite blocked: ' . $entry);
                return false;
            }
            $dedupKey = rtrim($lowerNorm, '/');
            if ($dedupKey === '' || isset($seen[$dedupKey])) {
                self::upgradeLogError('ZipArchive error: duplicate entry rejected: ' . $entry);
                return false;
            }
            $seen[$dedupKey] = true;
        }
        return true;
    }

    /**
     * 升级清理清单里属于「已安装插件」的文件（含 static/<插件目录>/ 下的配套文件）不删：
     * 出厂包不再附带某个插件，不代表站长不再使用它。
     * 未安装的仍按清单清理。
     *
     * @param array $files       core/config/upgrade_deleted.php 的相对路径清单
     * @param array $pluginState snapshotPluginState() 的返回值（升级前的状态）
     * @return array 本次实际要删除的相对路径
     */
    public static function retiredFilesToDelete(array $files, array $pluginState): array
    {
        return array_values(array_filter($files, static function ($file) use ($pluginState): bool {
            // static/<插件目录>/ 下是插件放在站点静态目录的配套文件，与插件本体同进退
            return !preg_match('#^(?:plugins|static)/([^/]+)/#', (string)$file, $m) || empty($pluginState[$m[1]]['installed']);
        }));
    }

    /**
     * 升级前快照「本机插件运行态」（发布打包轮）。
     *
     * 背景：出厂安装包把 5 个内置插件的 conf.json 一律归零（installed=0/enable=0），
     * 而 updateDown() 是整包覆盖 APP_PATH ⇒ 直接覆盖会把线上已启用插件静默关停
     * （启用状态是"本机运行态"，不是包内出厂态，升级不得改写）。
     * 约定与 AddonService::installFromUpload 的 $keepFlags=TRUE（商店更新保留启用状态）一致。
     *
     * @param string|null $base 站点根（默认 APP_PATH；仅供离线/沙箱场景注入，必须以 / 结尾）
     * @return array $_dir => array('installed'=>0|1, 'enable'=>0|1)
     */
    public static function snapshotPluginState($base = NULL)
    {
        $state = array();
        $base = (NULL === $base) ? APP_PATH : rtrim($base, '/\\') . '/';
        $paths = glob($base . 'plugins/*', GLOB_ONLYDIR);
        if (!is_array($paths)) return $state;
        foreach ($paths as $path) {
            $conffile = $path . '/conf.json';
            if (!is_file($conffile)) continue;
            $arr = xn_json_decode(file_get_contents($conffile));
            if (!is_array($arr)) continue;
            $state[basename($path)] = array(
                'installed' => !empty($arr['installed']) ? 1 : 0,
                'enable'    => !empty($arr['enable']) ? 1 : 0,
            );
        }
        return $state;
    }

    /**
     * 升级后回填快照：只改 installed/enable 两个键，其余字段保留包内新版内容。
     * fail-safe：插件已被本包移除（目录/conf.json 不存在）或包内 conf.json 非法 JSON ⇒ 跳过
     * （宁可停在包内出厂态，也不写坏文件）；回填失败留痕。
     *
     * @param array       $state snapshotPluginState() 的返回值
     * @param string|null $base  站点根（默认 APP_PATH）
     * @return int 实际改写条数
     */
    public static function restorePluginState(array $state, $base = NULL)
    {
        $done = 0;
        $base = (NULL === $base) ? APP_PATH : rtrim($base, '/\\') . '/';
        foreach ($state as $dir => $flags) {
            if (!is_string($dir) || '' === $dir || str_contains($dir, '/') || str_contains($dir, '\\')) continue;
            $conffile = $base . 'plugins/' . $dir . '/conf.json';
            if (!is_file($conffile)) continue;
            $arr = xn_json_decode(file_get_contents($conffile));
            if (!is_array($arr)) {
                self::upgradeLogError('update_down: plugin conf invalid, skip state restore: ' . $dir);
                continue;
            }
            $want = array(
                'installed' => !empty($flags['installed']) ? 1 : 0,
                'enable'    => !empty($flags['enable']) ? 1 : 0,
            );
            $cur = array(
                'installed' => !empty($arr['installed']) ? 1 : 0,
                'enable'    => !empty($arr['enable']) ? 1 : 0,
            );
            if ($cur === $want) continue;
            // file_replace_var 对 json 走 xn_json_decode→array_merge→xn_json_encode，解码失败返回 FALSE 且不落盘
            $r = file_replace_var($conffile, $want, TRUE);
            if (FALSE === $r) {
                self::upgradeLogError('update_down: plugin state restore failed: ' . $dir);
                continue;
            }
            $done++;
        }
        return $done;
    }

    /**
     * 读取升级包**自陈版本**（包内 `core/config/config.default.php` 的 `version`）。
     *
     * 这是升级链上唯一的权威版本源：构建脚本（build-release.sh）把命令行版本同时写进
     * 包内 config.default.php 与商店 `cloud_version`，两者同源同值；而调用方 `updateDown()`
     * 收到的版本号来自后台引导期的 `code` 缓存（TTL 600s，且后台路径无人刷新；缓存冷时
     * admin.func.php 会回落到本站当前版本）⇒ 用它写回 config.php 会让**版本号永不前进**、
     * 后台永远提示可升级（真机实测：商店 1.0.3、升级成功、站点仍记 1.0.2）。
     *
     * @param string $zipPath 已下载到本地的升级包路径
     * @return string 合法版本号（形如 1.0.3）；无该条目/格式不合法一律返回 ''（调用方回落传入值）
     */
    public static function packageVersionFromZip($zipPath)
    {
        if (!is_string($zipPath) || '' === $zipPath || !is_file($zipPath)) return '';
        if (!class_exists('ZipArchive')) return '';
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== TRUE) return '';
        $st = $zip->statName('core/config/config.default.php');
        if (!is_array($st) || intval($st['size'] ?? -1) < 0 || intval($st['size'] ?? 0) > 65536) {
            $zip->close();
            return '';
        }
        $def = $zip->getFromName('core/config/config.default.php', 65536);
        $zip->close();
        if (!is_string($def) || '' === $def) return '';
        return preg_match("#^[ \t]*'version'[ \t]*=>[ \t]*'([0-9]+(?:\.[0-9]+){1,3}(?:-[A-Za-z0-9._-]+)?)'#m", $def, $m) ? $m[1] : '';
    }

    /**
     * $entry 是不是与默认名 admin.php 互不相干的另一个文件。
     *
     * Windows / macOS 的文件系统默认不区分大小写，`Admin.php` 就是 `admin.php`；硬链接、软链接也会让两个名字
     * 指向同一份内容。结果直接决定能不能删 admin.php，所以拿不准时一律回答「不是」。
     */
    private static function isSeparateAdminEntry(string $base, string $entry): bool
    {
        clearstatcache(true);
        $packed = $base . 'admin.php';
        $live = $base . $entry;
        if (strcasecmp($entry, 'admin.php') === 0) {
            // 只差大小写：目录里同时列得出两个名字才是两个文件；只列得出 $entry 时，还要用默认名确实访问不到它
            $names = @scandir($base);
            if (!is_array($names) || !in_array($entry, $names, true)) return false;
            if (!in_array('admin.php', $names, true)) return !file_exists($packed);
        }
        $realPacked = realpath($packed);
        $realLive = realpath($live);
        if (false === $realPacked || false === $realLive || $realPacked === $realLive) return false;
        if (DIRECTORY_SEPARATOR === '\\' && strcasecmp($realPacked, $realLive) === 0) return false;
        $statPacked = @stat($packed);
        $statLive = @stat($live);
        if (!is_array($statPacked) || !is_array($statLive)) return false;
        return $statPacked['dev'] !== $statLive['dev'] || $statPacked['ino'] !== $statLive['ino'];
    }

    /** 删除站点根的默认入口 admin.php；它就是线上入口本身（或无法确认不是）时不删，否则后台会没有入口可进 */
    private static function removeDefaultAdminEntry(string $base, string $entry): bool
    {
        $packed = $base . 'admin.php';
        if (!is_file($packed) || is_link($packed) || !self::isSeparateAdminEntry($base, $entry)) return false;
        if (!@unlink($packed)) {
            self::upgradeLogError('update_down: cannot remove the default admin.php, please delete it manually');
            return false;
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($packed, true);
        }
        return true;
    }

    /**
     * 用站点根的默认入口 `admin.php` 更新改过名的线上入口（发布打包轮）。
     *
     * 出厂包**只带 `admin.php`**（config.default.php 的 admin_entry 出厂值），而安装向导成功后会把它随机改名
     * 并回写 config.admin_entry。`updateDown()` 在发布前就把包内 admin.php 改成线上文件名，入口随事务一起预检、
     * 备份和回滚；没有这样改名的升级（如入口名不合法）才由本方法收尾。
     *
     * 处理：线上入口名合法且该文件确实存在时，用**包内新版入口内容**覆盖它（保留文件名与权限位），
     * 成功后删除包内带回的 `admin.php`。任一条不满足即维持原状：
     *   - 入口名就是 admin.php（只差大小写也算，Windows / macOS 上是同一个文件）⇒ 不动
     *   - 入口名非法（非 `^[A-Za-z0-9_-]{1,64}\.php$` / 含路径分隔 / realpath 逃出站点根）⇒ 不写，
     *     且**保留** admin.php（防配置被改成任意路径写；admin_entry 已在 KV 剥除名单内，属纵深防御）
     *   - 线上入口文件不存在或是软链 ⇒ 不写且**保留** admin.php（否则会把后台彻底锁死，包内 admin.php 至少还能作为线索）
     *   - 包内无 admin.php（非本出厂形态）⇒ 不动
     *   - 内容已一致 ⇒ 只删 admin.php
     *   - 两个名字指向同一个文件（硬链接等）或无法确认 ⇒ 不删 admin.php
     *
     * @param string|null $base 站点根（默认 APP_PATH；仅供离线/沙箱场景注入）
     * @return string noop|removed|synced|skipped
     */
    public static function syncAdminEntry($base = NULL)
    {        $base = (NULL === $base) ? APP_PATH : rtrim($base, '/\\') . '/';
        $packed = $base . 'admin.php';
        if (!is_file($packed) || is_link($packed)) return 'noop';
        $conf = function_exists('_SERVER') ? _SERVER('conf') : NULL;
        $entry = (is_array($conf) && isset($conf['admin_entry'])) ? trim((string)$conf['admin_entry']) : '';
        if ('' === $entry || strcasecmp($entry, 'admin.php') === 0) return 'noop'; // 未改名：包内 admin.php 就是本机入口
        // 入口名白名单（与安装向导同口径 + 末尾必须是 .php）
        if (!preg_match('#^[A-Za-z0-9_\-]{1,64}\.php$#', $entry) || basename($entry) !== $entry) {
            self::upgradeLogError('update_down: admin_entry invalid, keep packed admin.php: ' . $entry);
            return 'skipped';
        }
        $live = $base . $entry;
        if (is_link($live)) {
            self::upgradeLogError('update_down: admin entry is a symlink, keep packed admin.php: ' . $entry);
            return 'skipped';
        }
        if (!is_file($live)) {
            self::upgradeLogError('update_down: admin entry file missing, keep packed admin.php: ' . $entry);
            return 'skipped';
        }
        // 纵深：目标必须真实落在站点根内（防软链目录/相对路径逃逸）
        $realLive = realpath($live);
        $realBase = realpath($base);
        if (FALSE === $realLive || FALSE === $realBase || strpos($realLive, rtrim($realBase, '/\\') . DIRECTORY_SEPARATOR) !== 0) {
            self::upgradeLogError('update_down: admin entry out of site root, keep packed admin.php: ' . $entry);
            return 'skipped';
        }
        $new = file_get_contents($packed);
        if (!is_string($new) || '' === $new) {
            self::upgradeLogError('update_down: packed admin entry unreadable, keep as is');
            return 'skipped';
        }
        $old = file_get_contents($live);
        if ($old === $new) {
            // 已是同一份代码：入口无需改写，仅清掉包内带回的默认名文件
            return self::removeDefaultAdminEntry($base, $entry) ? 'removed' : 'noop';
        }
        $mode = fileperms($live);
        $r = file_put_contents_try($live, $new);
        if (FALSE === $r || $r !== strlen($new) || file_get_contents($live) !== $new) {
            self::upgradeLogError('update_down: admin entry sync failed: ' . $entry);
            return 'skipped'; // 保留 admin.php，线上入口维持旧版（可用但未更新）
        }
        FALSE !== $mode and @chmod($live, $mode & 0777);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($live, true);
        }
        self::removeDefaultAdminEntry($base, $entry);
        return 'synced';
    }

    /**
     * 按真实落盘字节限流流式解压 ZipArchive（防中央目录伪造 size=0 的压缩炸弹绕过 statIndex 预检、
     * 限制最大条目数并逐级校验祖先软链不得逃出目标根目录）。
     */
    public static function extractZipBounded(\ZipArchive $zip, string $destDir, int $maxBytes, int $maxEntries = 5000): bool
    {
        $numFiles = (int)$zip->numFiles;
        if ($maxBytes <= 0 || $maxEntries <= 0 || $numFiles > $maxEntries || !self::validateUpgradeZip($zip)) {
            return false;
        }
        $destRoot = rtrim($destDir, '/\\') . DIRECTORY_SEPARATOR;
        if (!is_dir($destRoot) && !@mkdir($destRoot, 0755, true)) {
            return false;
        }
        $realRoot = realpath($destRoot);
        if ($realRoot === false) {
            return false;
        }
        $realRoot = rtrim($realRoot, '/\\');
        $realRootPrefix = $realRoot . DIRECTORY_SEPARATOR;
        $ensureSafeDir = static function (string $relDir) use ($destRoot, $realRoot, $realRootPrefix): bool {
            if ($relDir === '' || $relDir === '.') return true;
            $cur = rtrim($destRoot, '/\\');
            foreach (explode('/', trim($relDir, '/')) as $part) {
                if ($part === '' || $part === '.' || $part === '..' || rtrim($part, '. ') !== $part) return false;
                $cur .= DIRECTORY_SEPARATOR . $part;
                if (is_link($cur)) return false;
                if (!is_dir($cur)) {
                    if (file_exists($cur) || !@mkdir($cur, 0755)) return false;
                }
                $rp = realpath($cur);
                if ($rp === false) return false;
                $rp = rtrim($rp, '/\\');
                if ($rp !== $realRoot && !str_starts_with($rp, $realRootPrefix)) return false;
            }
            return true;
        };
        $written = 0;
        $seen = array();
        for ($i = 0; $i < $numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            $st = $zip->statIndex($i);
            if (!is_array($st)) {
                return false;
            }
            $declSize = isset($st['size']) ? (int)$st['size'] : 0;
            if ($declSize < 0 || $declSize > $maxBytes) {
                return false;
            }
            $rel = str_replace('\\', '/', $name);
            while (str_starts_with($rel, './')) {
                $rel = substr($rel, 2);
            }
            if ($rel === '' || str_starts_with($rel, '/') || str_contains($rel, '..') || str_contains(rtrim($rel, '/'), '//')) {
                return false;
            }
            $dedupKey = rtrim(strtolower($rel), '/');
            if ($dedupKey === '' || isset($seen[$dedupKey])) {
                return false;
            }
            $seen[$dedupKey] = true;
            if (str_ends_with($rel, '/')) {
                if (!$ensureSafeDir($rel)) return false;
                continue;
            }
            $parentRel = dirname($rel);
            if ($parentRel !== '.' && $parentRel !== '' && !$ensureSafeDir($parentRel)) {
                return false;
            }
            $targetPath = $destRoot . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $parentReal = realpath(dirname($targetPath));
            if ($parentReal === false) return false;
            $parentReal = rtrim($parentReal, '/\\');
            if ($parentReal !== $realRoot && !str_starts_with($parentReal, $realRootPrefix)) {
                return false;
            }
            if (is_link($targetPath)) {
                return false;
            }
            $in = method_exists($zip, 'getStreamIndex') ? @$zip->getStreamIndex($i) : @$zip->getStream($name);
            if (!is_resource($in)) {
                return false;
            }
            $out = @fopen($targetPath, 'wb');
            if (!is_resource($out)) {
                fclose($in);
                return false;
            }
            while (!feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false) {
                    fclose($in);
                    fclose($out);
                    @unlink($targetPath);
                    return false;
                }
                $len = strlen($chunk);
                if ($len === 0) continue;
                $written += $len;
                if ($written > $maxBytes) {
                    fclose($in);
                    fclose($out);
                    @unlink($targetPath);
                    return false;
                }
                if (fwrite($out, $chunk) !== $len) {
                    fclose($in);
                    fclose($out);
                    @unlink($targetPath);
                    return false;
                }
            }
            fclose($in);
            fclose($out);
        }
        return true;
    }

    /**
     * 站群批量添加：解析多行「域名|站点名|模板目录|伪静态档位」文本，逐行归一后写回 core/config/domain.php 的 $site 数组（file_replace_var 物理改写）。
     * 行处理：get_domain() 归一为可注册根域（非法即跳行）；不足 4 段跳行；已存在的域名跳行（不覆盖）；
     * path 含 `..` 或以 `/` 开头归空、不存在则随机取可用模板目录（无可用时 default）；
     * site_rewrite 空或 >=4 时 rand(0,3) 兜底。
     * @param string $input_text 上游调用方传入的多行原始文本（转义形态取决于取参路径，本方法不再转义）
     * @return string 固定汇总文案「批量添加完成，共添加 N 条记录」（写盘结果不回读校验）
     */
    public static function siteBatchAdd($input_text)
    {
        // 兼容壳：解析/校验/转义统一在 ConfigBootstrapService::batchAddDomainSites（此前本处 site_name 未转义、
        // 域名不校验、填 0 的伪静态被随机化）。后台入口已直接调用新实现，本方法仅为旧插件保留。
        // 旧插件 API 语义是「留空即随机」，此处显式传 random 以保持兼容（后台默认已改为跟随主站）。
        $domain = include \nncms_runtime_path('domain.php');
        $res = \App\Service\Admin\ConfigBootstrapService::batchAddDomainSites(is_array($domain) ? $domain : array(), (string)$input_text, array('random_path' => TRUE, 'random_rewrite' => TRUE));
        return $res['msg'];
    }
}
