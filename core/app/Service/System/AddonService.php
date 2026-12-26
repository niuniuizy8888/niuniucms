<?php
namespace App\Service\System;

/**
 * 插件域服务（plugins/，W0 由 addons/ 改名，存量自动迁移）：编译期钩子注入 / overwrite 白名单替换 / conf.json 读写 / 生命周期 / 启用前校验 / 运行期引导
 *
 * 插件系统服务（编译管线、钩子签名与插件生命周期管理）：
 *  - R0-1 listing() 惰性接线 init()（原根因：init 全库 0 调用 → 后台插件列表恒空）
 *  - R0-2 键归一：真实数据键 enable/installed（AddonManageService 负责 enable→enabled 展示映射）
 *  - R0-3 setting_url 指向真实路由 addon-setting（原 addons-setting 路由不存在=死链）
 *  - R1-2 verifyAddonCode()：启用/安装前校验（hook `<?php exit;` 头强约定 + token_get_all TOKEN_PARSE 语法闸；
 *    初版用 php_strip_whitespace——只做词法 strip，parse error 不报错，实测无效已弃）
 *  - R1-3 hook 签名失效：hook 文件变化自动触发编译产物重建（sidecar `.hooksig`），不再只靠后台启停清缓存
 *  - R1-4 install/uninstall 生命周期脚本（install.php/uninstall.php，经 _include 编译管线）+ dependencies + software_version 校验，脚本异常回滚标志
 *  - R2-1 拆除官方商店 legacy（officialStore/officialList/officialTotal/officialRead/siteid + addons_OFFICIAL_URL：
 *         旧占位域名 example.com + siteid=md5(auth_key+IP) 明文 HTTP 外发踩 auth_key 红线 + kv life=0 恒久缓存。
 *         占位域名已并入本站域名（配置项 `cloud_host`））
 *  - R3-1 boot()：运行期引导——enabled 插件 bootstrap.php 自动装载 + addon.boot 事件（index.php 接线，SKIP_ROUTE 之前=后台同样生效）
 *  - R3-2 删除主题注册表（$themes/$themelist——主题域唯一权威 = TemplateService::loadState/templateList()）
 *  - R3-3 overwrite 白名单（允许 core/model、core/admin/html、core/admin/route、route、template、core/lang、core/admin/lang；其余路径一律不替换）
 *  - R3-4 clearTmpDir 精确清编译产物（保护 .breaker_state.php/.sess_breaker_state.php/.sess_col_limits.php/lock_*.lock）
 *
 * 信任边界（与 AdminMenuService 监听器约定一致）：插件代码 = 受信代码。启用/安装前置校验只挡
 * "机械性损坏"（语法错、缺 hook 头、缺依赖、版本不符），不做语义沙箱。
 */
class AddonService
{
    /** 插件静态缓存（每 FPM 请求重建；测试可用 resetRuntimeCache() 清空） */
    private static $addons_paths = array();
    private static $addonss = array();
    private static $g_include_slot_kv = array();
    public static $g_include_tpl_scope = false;
    private static $initialized = false;
    /** enabledPaths() / hooksSignature() 的请求级缓存（原函数级 static，改为属性以便测试复位） */
    private static $enabledPathsCache = NULL;
    private static $hooksSigCache = NULL;
    /** hook 文件名→路径列表缓存（compileSourceFileCallback 原函数级 static；提为属性以便 resetRuntimeCache 复位——新增 hook 文件在同进程内立即可见） */
    private static $hooksListCache = NULL;
    /** hook 签名聚合表缓存（单一 .addon_hooksigs.json 取代每产物一个空 .hooksig sidecar） */
    private static $hooksSigMap = NULL;
    private static $hooksSigMapPath = '';
    /** 编译清单（.addon_manifest.php）与显式代际号（.addon_epoch）的请求级缓存 */
    private const MANIFEST_VERSION = 1;
    private static $manifestCache = NULL;
    private static $manifestCachePath = '';
    private static $epochCache = NULL;
    private static $epochCachePath = '';
    /**
     * 最近一次商店插件清单拉取是否失败（FALSE=成功/未拉取）。
     * 供 AddonManageService/插件列表区分「商店未收录」与「商店暂不可达」——旧实现两者不可分辨，
     * 一次网络抖动会连"商店标识"一起静默消失，详见 storePlugins() docblock。
     */
    private static $storeFetchFailed = FALSE;
    /** 最近一次 enable/install 校验失败原因（''=无；AddonManageService::toggle 透传给 message/audit） */
    public static $lastError = '';

    /**
     * overwrite 白名单（R3-3）：允许被插件 overwrite/ 目录替换的源文件前缀。
     * 显式排除面：core/config（配置）、core/func、core/db、入口文件（index.php/admin entry）、
     * core/lib、core/app（PSR-4 直载根本不经编译管线，替换无效果）。新目录白名单需评审后追加。
     */
    const OVERWRITE_ALLOWED_ROOTS = array(
        'core/model/',
        'core/admin/html/',
        'core/admin/route/',
        'route/',
        'template/',
        'core/lang/',
        'core/admin/lang/',
    );

    /**
     * 前台主题模板能用的钩子名前缀（见 inlineHookMarkers 的模板模式）。主题可以在后台编辑、也可以从商店下载，
     * 只放行页面视图钩子，其余（admin_、model_、route_、core_、api_、install_、index_ 等）一律不展开，
     * 否则主题里写一行标记，就能让后台或模型层的插件代码在前台请求里执行。
     */
    private const THEME_HOOK_PREFIXES = array(
        'head_', 'foot_', 'player_', 'vod_', 'art_', 'list_', 'cate_', 'search_', 'tag_', 'page_', 'user_', 'nav_', 'sidebar_', 'tpl_',
    );

    /**
     * 编译管线主入口：按「源 mtime + overwrite mtime + hook/overwrite 签名 + 代际号 + 禁用开关」判定失效，
     * 失效则 编译(hook 内联/overwrite 替换) → 模板 include 展开 → 压缩 → 产物语法闸 后写缓存；
     * 产物坏时沿用旧产物，无旧产物降级为合法空产物（不推进签名、每请求重试）。
     * @param string $srcfile 源文件绝对路径
     * @return string 编译产物绝对路径（调用方 include 该文件）
     */
    public static function includeFile($srcfile)
    {
        $requested = (string)$srcfile;
        $srcfile = self::fallbackSource($requested);
        if ($srcfile !== $requested && $srcfile === self::theme404()) {
            // 主题的 404 页是主题模板，只能走模板管线（剥 PHP、过内容闸、编译标签）；本管线会把其中的 PHP 当受信源码执行
            if (function_exists('_file')) {
                // 走到 404 时多半还没有页面级 SEO，主题头部的标题会是空的
                if (empty($GLOBALS['seo']['t'])) $GLOBALS['seo']['t'] = '404 - 页面不存在';
                return \_file($srcfile);
            }
            $srcfile = \APP_PATH . 'core/html/404.html';
        }
        $conf = _SERVER('conf');
        $srcNorm = str_replace('\\', '/', (string)$srcfile);
        $appNorm = rtrim(str_replace('\\', '/', (string)\APP_PATH), '/') . '/';
        $relSrc = str_starts_with($srcNorm, $appNorm) ? substr($srcNorm, strlen($appNorm)) : ltrim($srcNorm, '/');
        $tmpfile = $conf['cache_path'] . str_replace('/', '_', $relSrc);
        $srcMtime = 0;
        $srcSize = 0;
        if (is_file($srcfile)) {
            $srcMtime = (int)filemtime($srcfile);
            $srcSize = (int)filesize($srcfile);
        }
        $overwriteFile = self::findOverwrite($srcfile);
        // disabled_addons 下 compileSourceFile 直读源文件（不走 overwrite），mtime/size 也不应计入，避免空重建
        if ($overwriteFile !== $srcfile && is_file($overwriteFile) && empty($conf['disabled_addons'])) {
            $srcMtime = max($srcMtime, (int)filemtime($overwriteFile));
            $srcSize += (int)filesize($overwriteFile);
        }
        $tmpMtime = is_file($tmpfile) ? (int)filemtime($tmpfile) : 0;
        $tmpEmpty = is_file($tmpfile) && filesize($tmpfile) == 0;
        // R1-3 hook/overwrite 签名 + 显式代际号 + disabled_addons + 源文件 mtime:size 组合指纹：
        // 常态下 $srcMtime < $tmpMtime 是正常稳态，绝不能每请求重编；
        // 把 artifactEpoch() 与源文件 mtime:size 纳入签名，稳态 O(1) 命中且插件变更/清缓存/文件回滚时单次精确重建。
        $hookSig = self::hooksSignature();
        $epoch = self::artifactEpoch();
        $daFlag = !empty($conf['disabled_addons']) ? '1' : '0';
        $compileSig = $hookSig . '|ep:' . $epoch . '|da:' . $daFlag . '|src:' . $srcMtime . ':' . $srcSize;
        $storedSig = self::hooksSigGet($tmpfile);
        $sigStale = ($storedSig !== $compileSig);
        if (!is_file($tmpfile) || $tmpEmpty || DEBUG > 1 || $sigStale || ($srcMtime && $tmpMtime && $srcMtime > $tmpMtime)) {
            $s = self::compileSourceFile($srcfile);
            $s = self::processTemplateIncludes($s);
            $s = self::compressOutput($s, $tmpfile);
            $emptyErr = self::artifactEmptyError($s, $srcfile);
            if (NULL !== $emptyErr) {
                return self::degradeToSource($srcfile, $tmpfile, $tmpEmpty, $emptyErr);
            }
            $parseErr = self::artifactParseError($s);
            $fgRejected = (NULL !== $parseErr);
            if ($fgRejected) {
                xn_log('compile artifact rejected ' . $tmpfile . ' :: ' . $parseErr, 'addon_compile_error');
                if (!$tmpEmpty && is_file($tmpfile) && (int)filesize($tmpfile) > 0) {
                    return $tmpfile;
                }
                if (self::sourceIncludable($srcfile)) {
                    self::$degraded++;
                    self::degradedMark($tmpfile, $srcfile, 'artifact parse error (hooks skipped): ' . $parseErr);
                    return $srcfile;
                }
                self::degradedMark($tmpfile, $srcfile, 'artifact parse error (empty fallback): ' . $parseErr);
                $s = "<?php "; // 合法空产物降级
                file_put_contents_try($tmpfile, $s);
                return $tmpfile; // 签名不推进（hooksSigSet 跳过）→ 每请求重试
            }
            if (!self::writeArtifact($tmpfile, $s)) {
                return self::degradeToSource($srcfile, $tmpfile, FALSE, 'artifact write/verify failed');
            }
            self::hooksSigSet($tmpfile, $compileSig);
            self::degradedClear($tmpfile);
        }
        return $tmpfile;
    }

    /** 本请求内编译降级（直接 include 源文件 / 空产物）次数；model.min 构建据此决定是否推进签名 */
    public static $degraded = 0;

    /**
     * 站点根目录的 404.html 归站长自定义（不随仓库分发）；未提供时依次用当前主题的 html/404.html
     * （配色随主题）和内置页，避免 404 输出空白。其他缺失文件原样返回，不影响可选模板的空产物行为。
     */
    public static function fallbackSource(string $srcfile): string
    {
        $isRoot404 = str_replace('\\', '/', $srcfile) === str_replace('\\', '/', \APP_PATH . '404.html');
        if (!$isRoot404 || is_file($srcfile) || self::findOverwrite($srcfile) !== $srcfile) return $srcfile;
        return self::theme404() ?? \APP_PATH . 'core/html/404.html';
    }

    /** 当前主题自带的 404 页（template/<主题>/html/404.html），没有或主题名不合法时返回 NULL */
    private static function theme404(): ?string
    {
        // 极早期（设置函数尚未加载，如自测或安装阶段）取不到主题配置时按默认主题处理
        $theme = function_exists('setting_get') ? \App\Service\System\TemplateService::currentTheme() : 'default';
        if (!preg_match('#^[A-Za-z0-9_-]{1,64}$#D', $theme)) return NULL;
        $file = \App\Service\System\TemplateService::templateRoot() . $theme . '/html/404.html';
        return is_file($file) ? $file : NULL;
    }

    /**
     * 空产物判定：编译结果非字符串，或去掉 PHP 开标签/空白后为空、而源文件本身非空。
     * @return string|NULL 失败原因；NULL=产物非空可继续
     */
    public static function artifactEmptyError($s, $srcfile)
    {
        if (!is_string($s)) return 'compile result is not a string (source unreadable?)';
        if (!self::codeBodyEmpty($s)) return NULL;
        // R3-6c：源文件根本不存在（可选模板缺省）：产物空属预期行为，
        // 不算编译降级，避免后台「缺文件」误报。文件存在但 0 字节仍照常告警。
        if (!is_file($srcfile)) return NULL;
        $srcSize = (int)@filesize($srcfile);
        if ($srcSize <= 0) return 'source file missing or 0 bytes: ' . $srcfile;
        // 源本身去注释后也为空（纯注释/占位文件）⇒ 空产物是合法结果
        if ('php' === file_ext($srcfile) && self::codeBodyEmpty((string)@php_strip_whitespace($srcfile))) return NULL;
        return 'empty artifact from non-empty source (' . $srcSize . ' bytes; antivirus/disk quota?)';
    }

    /** 去掉首个 php 开标签、末尾闭标签与空白后是否为空 */
    private static function codeBodyEmpty($s)
    {
        $body = preg_replace(array('#^\s*<\?php#i', '#\?>\s*$#'), '', (string)$s);
        return '' === trim((string)$body);
    }

    /** 源文件可直接 include：PHP 后缀、非空、可读且通过语法闸 */
    private static function sourceIncludable($srcfile)
    {
        if ('php' !== file_ext($srcfile) || !is_file($srcfile) || (int)@filesize($srcfile) <= 0) return FALSE;
        $src = @file_get_contents($srcfile);
        return is_string($src) && '' !== trim($src) && NULL === self::artifactParseError($src);
    }

    /**
     * 编译失败降级：记日志；有旧的非空产物用旧的；否则源可 include 时返回源路径；
     * 都不行才返回产物路径（不写空文件，删掉 0 字节残留，让下个请求重试）。
     */
    private static function degradeToSource($srcfile, $tmpfile, $tmpEmpty, $why)
    {
        xn_log('compile degraded ' . $tmpfile . ' :: ' . $why, 'addon_compile_error');
        // 安全审查第 2 轮 U-7：任何降级都登记到持久标记表，后台每页顶部常驻告警，直到该产物重新编译成功
        self::degradedMark($tmpfile, $srcfile, $why);
        clearstatcache(TRUE, $tmpfile);
        if (!$tmpEmpty && is_file($tmpfile) && (int)@filesize($tmpfile) > 0) return $tmpfile;
        if (is_file($tmpfile) && 0 === (int)@filesize($tmpfile)) @unlink($tmpfile);
        self::$degraded++;
        if (self::sourceIncludable($srcfile)) return $srcfile;
        // PHP 源自身也无法解析：include 它只会得到空白 500。改为直接输出友好 503（与入口 shutdown
        // 处理器的「核心文件缺失 / 编译缓存异常」页同风格，不含绝对路径），站长据提示修复后自动恢复。
        // 仅「非空且语法错误」才终止；源缺失/0 字节维持旧语义（include 无害 no-op/warning）
        if ('php' === file_ext($srcfile) && is_file($srcfile) && (int)@filesize($srcfile) > 0) self::degradedFatalPage($srcfile);
        return is_file($srcfile) ? $srcfile : $tmpfile;
    }

    /** 降级标记表（cache_path/.compile_degraded.json：{产物basename: {src,why,t}}；json 后缀不被 clearTmpDir 扁平删除） */
    private static function degradedMapFile()
    {
        $conf = _SERVER('conf');
        // R3-6dï¼éçº§åè­¦åºå¨ cache_path ä¸å¯åï¼æ­¤æ¶æ°æ°å¨ééçº§ï¼æ¶ä»è½æä¹åã
        // æ cache_path â runtime/ â ç³»ç»ä¸´æ¶ç®å½ ä¾æ¬¡éç¬¬ä¸ä¸ªå¯åç®å½ï¼è¯»åé½èµ°æ¬å½æ°ï¼å èå§ç»ä¸è´ã
        $cp = (string)($conf['cache_path'] ?? '');
        $candidates = array();
        if ($cp !== '') $candidates[] = $cp;
        if (defined('APP_PATH')) $candidates[] = \APP_PATH . 'runtime/';
        $tmp = (string)@sys_get_temp_dir();
        if ($tmp !== '') $candidates[] = rtrim($tmp, "/\\") . '/';
        foreach ($candidates as $d) {
            if ($d === '' || $d === '/' || $d === '\\') continue;
            if (is_dir($d) && is_writable($d)) return $d . '.compile_degraded.json';
        }
        // å¨é½ä¸å¯åï¼åéé¦éï¼cache_pathï¼è·¯å¾ï¼è³å°è®© degradedRead è½è¯»å°æ­¤åï¼å¯åæ¶ï¼åå¥çè®°å½ã
        return ($cp !== '' ? $cp : (defined('APP_PATH') ? \APP_PATH : '')) . '.compile_degraded.json';
    }

    private static function degradedRead()
    {
        $f = self::degradedMapFile();
        $m = is_file($f) ? json_decode((string)@file_get_contents($f), TRUE) : array();
        return is_array($m) ? $m : array();
    }

    /** 登记一次降级（同一产物同一原因已登记则不重复写盘） */
    public static function degradedMark($tmpfile, $srcfile, $why)
    {
        try {
            $k = basename((string)$tmpfile);
            $m = self::degradedRead();
            $rel = str_replace('\\', '/', (string)$srcfile);
            strpos($rel, \APP_PATH) === 0 and $rel = substr($rel, strlen(\APP_PATH));
            $why = substr(str_replace(array("\r", "\n", "\t"), ' ', (string)$why), 0, 300);
            if (isset($m[$k]) && ($m[$k]['why'] ?? '') === $why) return;
            $m[$k] = array('src' => $rel, 'why' => $why, 't' => time());
            if (count($m) > 50) $m = array_slice($m, -50, NULL, TRUE);
            @file_put_contents_try(self::degradedMapFile(), json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $e) {
        }
    }

    /** 产物重新编译成功：移除其降级登记 */
    public static function degradedClear($tmpfile)
    {
        $f = self::degradedMapFile();
        if (!is_file($f)) return;
        $k = basename((string)$tmpfile);
        $m = self::degradedRead();
        if (!isset($m[$k])) return;
        unset($m[$k]);
        $m ? @file_put_contents_try($f, json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) : @unlink($f);
    }

    /**
     * 后台告警用：当前仍处于降级状态的产物清单。产物文件已存在、非空且比登记时间新（说明之后编译成功过，
     * 如源/插件已修复、缓存被清理后重建）的条目视为已解决并顺手清除。
     * @return array<int,array{src:string,why:string,t:int}>
     */
    public static function degradedList()
    {
        $m = self::degradedRead();
        if (!$m) return array();
        $conf = _SERVER('conf');
        $dir = (string)($conf['cache_path'] ?? '');
        $out = array();
        $changed = FALSE;
        foreach ($m as $k => $row) {
            $t = intval($row['t'] ?? 0);
            $af = $dir . $k;
            // 模板内容闸拦截的条目：产物本身就是拦截提示页（总比标记新），只由源修正后重编译通过时 degradedClear 显式清除
            $gate = 0 === strpos((string)($row['why'] ?? ''), 'template content gate:');
            if (!$gate && is_file($af) && (int)@filesize($af) > 0 && (int)@filemtime($af) > $t) {
                unset($m[$k]);
                $changed = TRUE;
                continue;
            }
            $out[] = array('src' => (string)($row['src'] ?? $k), 'why' => (string)($row['why'] ?? ''), 't' => $t);
        }
        if ($changed) {
            $m ? @file_put_contents_try(self::degradedMapFile(), json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) : @unlink(self::degradedMapFile());
        }
        return $out;
    }

    /** 源与产物都不可用时的友好 503 终止页（CLI 下只输出一行文字） */
    private static function degradedFatalPage($srcfile)
    {
        $rel = str_replace('\\', '/', (string)$srcfile);
        strpos($rel, \APP_PATH) === 0 and $rel = substr($rel, strlen(\APP_PATH));
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, 'NiuNiuCMS: compile failed and source not parsable: ' . $rel . PHP_EOL);
            exit(1);
        }
        while (ob_get_level() > 0) @ob_end_clean();
        if (!headers_sent()) {
            header((isset($_SERVER['SERVER_PROTOCOL']) && is_string($_SERVER['SERVER_PROTOCOL']) && preg_match('#^HTTP/\d(\.\d)?$#', $_SERVER['SERVER_PROTOCOL']) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1') . ' 503 Service Unavailable', TRUE, 503);
            header('Retry-After: 30');
            header('Content-Type: text/html; charset=utf-8');
        }
        echo '<!doctype html><meta charset="utf-8"><title>程序文件异常</title>'
            . '<div style="max-width:680px;margin:60px auto;padding:0 16px;font:15px/1.8 sans-serif;color:#333">'
            . '<h2>牛牛CMS：程序文件异常</h2>'
            . '<p>程序文件 <code>' . htmlspecialchars($rel, ENT_QUOTES, 'UTF-8') . '</code> 编译失败且源文件本身无法解析。</p>'
            . '<p>常见原因：文件被主机安全软件清空/篡改、上传不完整，或插件 overwrite 文件有语法错误。请从原始安装包重新上传该文件（或停用相关插件）后刷新本页。</p></div>';
        exit;
    }

    /** 写产物并回读校验长度；不一致（被截断/清空）则删除并返回 FALSE */
    private static function writeArtifact($tmpfile, $s)
    {
        $n = file_put_contents_try($tmpfile, $s);
        clearstatcache(TRUE, $tmpfile);
        if (FALSE !== $n && is_file($tmpfile) && (int)filesize($tmpfile) === strlen($s)) {
            function_exists('opcache_invalidate') && @opcache_invalidate($tmpfile, TRUE);
            return TRUE;
        }
        @unlink($tmpfile);
        function_exists('opcache_invalidate') && @opcache_invalidate($tmpfile, TRUE);
        return FALSE;
    }

    /**
     * 复位进程内静态缓存（插件状态变更、清缓存、或测试切换临时目录时调用）。
     */
    public static function resetRuntimeCache(): void
    {
        self::$addons_paths = array();
        self::$addonss = array();
        self::$initialized = false;
        self::$enabledPathsCache = NULL;
        self::$hooksSigCache = NULL;
        self::$hooksListCache = NULL;
        self::$hooksSigMap = NULL;
        self::$hooksSigMapPath = '';
        self::$manifestCache = NULL;
        self::$manifestCachePath = '';
        self::$epochCache = NULL;
        self::$epochCachePath = '';
    }

    private static function resolveCachePath(?string $dir = NULL): string
    {
        if (NULL === $dir || '' === $dir) {
            $conf = function_exists('_SERVER') ? _SERVER('conf') : ($_SERVER['conf'] ?? array());
            $dir = is_array($conf) && isset($conf['cache_path']) ? (string)$conf['cache_path'] : '';
        }
        if ('' === $dir && defined('APP_PATH')) {
            $dir = \APP_PATH . 'runtime/cache/';
        }
        if ('' === $dir) return '';
        return rtrim(str_replace('\\', '/', $dir), '/') . '/';
    }

    public static function epochFile(?string $dir = NULL): string
    {
        $base = self::resolveCachePath($dir);
        return '' === $base ? '' : $base . '.addon_epoch';
    }

    public static function manifestFile(?string $dir = NULL): string
    {
        $base = self::resolveCachePath($dir);
        return '' === $base ? '' : $base . '.addon_manifest.php';
    }

    private static function manifestLockFile(?string $dir = NULL): string
    {
        $base = self::resolveCachePath($dir);
        return '' === $base ? '' : $base . '.addon_manifest.lock';
    }

    private static function atomicWriteFile(string $target, string $content, bool $invalidateOpcache = false): bool
    {
        $dir = dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0755, TRUE)) return false;
        $tmp = $target . '.' . getmypid() . '.' . mt_rand(1000, 9999) . '.tmp';
        $written = @file_put_contents($tmp, $content, LOCK_EX);
        if ($written === false || $written !== strlen($content)) {
            @unlink($tmp);
            return false;
        }
        if (!@rename($tmp, $target)) {
            $fallback = @file_put_contents($target, $content, LOCK_EX);
            @unlink($tmp);
            if ($fallback === false || $fallback !== strlen($content)) return false;
        }
        clearstatcache(TRUE, $target);
        if ($invalidateOpcache && function_exists('opcache_invalidate')) {
            @opcache_invalidate($target, TRUE);
        }
        return true;
    }

    /**
     * 读取当前编译产物显式代际号（.addon_epoch）：
     * 生产态（DEBUG=0）每个请求仅做一次轻量读，供编译清单校验与编译产物签名绑定。
     */
    public static function artifactEpoch(?string $dir = NULL): string
    {
        $base = self::resolveCachePath($dir);
        if ('' === $base) return 'ep0';
        if (NULL !== self::$epochCache && self::$epochCachePath === $base) {
            return self::$epochCache;
        }
        $ef = $base . '.addon_epoch';
        if (is_file($ef)) {
            $val = trim((string)@file_get_contents($ef));
            if ('' !== $val && strlen($val) <= 64 && 1 === preg_match('#^[A-Za-z0-9_.-]+$#', $val)) {
                self::$epochCache = $val;
                self::$epochCachePath = $base;
                return $val;
            }
        }
        // 首次初始化：加锁防多 worker 冷启生成不同代际号
        $lockFp = is_dir($base) ? @fopen($base . '.addon_manifest.lock', 'c') : false;
        if ($lockFp) @flock($lockFp, LOCK_EX);
        try {
            if (is_file($ef)) {
                $val = trim((string)@file_get_contents($ef));
                if ('' !== $val && strlen($val) <= 64 && 1 === preg_match('#^[A-Za-z0-9_.-]+$#', $val)) {
                    self::$epochCache = $val;
                    self::$epochCachePath = $base;
                    return $val;
                }
            }
            $ep = sprintf('%d_%s', time(), bin2hex(random_bytes(4)));
            if (is_dir($base)) {
                self::atomicWriteFile($ef, $ep);
            }
            self::$epochCache = $ep;
            self::$epochCachePath = $base;
            return $ep;
        } finally {
            if ($lockFp) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
        }
    }

    /**
     * 显式推进代际号并失效编译清单（插件启停/安装/卸载/上传覆盖/清编译缓存时调用）。
     * 推进后旧清单与旧签名产物在下一请求自动重建，避免清目录与并发编译之间的陈旧回写竞态。
     */
    public static function bumpEpoch(?string $dir = NULL): string
    {
        $base = self::resolveCachePath($dir);
        $prev = (NULL !== self::$epochCache && self::$epochCachePath === $base) ? (string)self::$epochCache : '';
        $ep = sprintf('%d_%s', time(), bin2hex(random_bytes(4)));
        if ($ep === $prev) {
            $ep = sprintf('%d_%s', time(), bin2hex(random_bytes(5)));
        }
        if ('' !== $base && is_dir($base)) {
            $lockFp = @fopen($base . '.addon_manifest.lock', 'c');
            if ($lockFp) @flock($lockFp, LOCK_EX);
            try {
                self::atomicWriteFile($base . '.addon_epoch', $ep);
                $mf = $base . '.addon_manifest.php';
                if (is_file($mf)) {
                    @unlink($mf);
                    if (function_exists('opcache_invalidate')) @opcache_invalidate($mf, TRUE);
                }
            } finally {
                if ($lockFp) {
                    @flock($lockFp, LOCK_UN);
                    @fclose($lockFp);
                }
            }
        }
        self::resetRuntimeCache();
        if ('' !== $base) {
            self::$epochCache = $ep;
            self::$epochCachePath = $base;
        }
        return $ep;
    }

    /**
     * 统计 plugins/<dir>/conf.json 的轻量元数据指纹（仅 stat 不读文件内容），
     * 确保直接改盘修改插件 conf.json（未调用 bumpEpoch）时也能即时失效 .addon_manifest.php。
     */
    private static function pluginsConfDigest(string $appRoot): string
    {
        $confs = glob($appRoot . 'plugins/*/conf.json');
        if (!is_array($confs) || empty($confs)) return 'empty';
        sort($confs);
        $buf = '';
        foreach ($confs as $cf) {
            $buf .= $cf . '|' . (int)@filemtime($cf) . '|' . (int)@filesize($cf) . "\n";
        }
        return md5($buf);
    }

    /**
     * 扫描当前 plugins/ 目录构建编译清单数据（enabled_paths / hooks / overwrites / hooks_sig / conf_sig）。
     */
    private static function scanManifestData(string $epoch, int $disabledFlag, string $appRoot, string $confSig = ''): array
    {
        $enabledPaths = array();
        $hooks = array();
        $overwrites = array();
        $hooksSig = '';
        if ('' === $confSig) {
            $confSig = self::pluginsConfDigest($appRoot);
        }

        if (0 === $disabledFlag) {
            $addonsPaths = glob($appRoot . 'plugins/*', GLOB_ONLYDIR);
            if (is_array($addonsPaths)) {
                sort($addonsPaths);
                $hookBuckets = array();
                $owRanks = array();
                $sigRaw = '';
                foreach ($addonsPaths as $path) {
                    $conffile = $path . '/conf.json';
                    if (!is_file($conffile)) continue;
                    $rawConf = (string)@file_get_contents($conffile);
                    $pconf = function_exists('xn_json_decode') ? xn_json_decode($rawConf) : json_decode($rawConf, TRUE);
                    if (empty($pconf) || !is_array($pconf)) continue;
                    if (empty($pconf['enable']) || empty($pconf['installed'])) continue;
                    $enabledPaths[$path] = $pconf;

                    $dir = function_exists('file_name') ? file_name($path) : basename($path);
                    $hookpaths = glob($appRoot . "plugins/$dir/hook/*.*");
                    if (is_array($hookpaths)) {
                        sort($hookpaths);
                        foreach ($hookpaths as $hp) {
                            if (!is_file($hp)) continue;
                            $sigRaw .= $hp . '|' . (int)@filemtime($hp) . '|' . (int)@filesize($hp) . "\n";
                            $hookname = function_exists('file_name') ? file_name($hp) : basename($hp);
                            $rank = isset($pconf['hooks_rank'][$hookname]) ? (int)$pconf['hooks_rank'][$hookname] : 0;
                            $hookBuckets[$hookname][] = array('hookpath' => $hp, 'rank' => $rank);
                        }
                    }

                    $owRoot = $appRoot . "plugins/$dir/overwrite";
                    if (is_dir($owRoot)) {
                        $owPrefixLen = strlen(rtrim(str_replace('\\', '/', $owRoot), '/')) + 1;
                        $it = new \RecursiveIteratorIterator(
                            new \RecursiveDirectoryIterator($owRoot, \FilesystemIterator::SKIP_DOTS)
                        );
                        foreach ($it as $f) {
                            if (!$f->isFile() || $f->isLink()) continue;
                            $absOw = str_replace('\\', '/', (string)$f->getPathname());
                            $rel = substr($absOw, $owPrefixLen);
                            if ('' === $rel || !self::overwriteAllowed($appRoot . $rel, $appRoot)) continue;
                            $owName = basename($rel);
                            $rank = isset($pconf['overwrites_rank'][$owName]) ? (int)$pconf['overwrites_rank'][$owName] : 0;
                            if (!isset($owRanks[$rel]) || $rank >= $owRanks[$rel]) {
                                $owRanks[$rel] = $rank;
                                $overwrites[$rel] = $appRoot . "plugins/$dir/overwrite/$rel";
                            }
                        }
                    }
                }
                foreach ($hookBuckets as $hookname => $arrlist) {
                    usort($arrlist, static function (array $a, array $b): int {
                        return (int)$b['rank'] <=> (int)$a['rank'];
                    });
                    $hooks[$hookname] = array_column($arrlist, 'hookpath');
                }
                ksort($hooks);
                ksort($overwrites);
                foreach ($overwrites as $owRel => $owPath) {
                    $sigRaw .= 'ow:' . $owRel . '=>' . $owPath . '|' . (int)@filemtime($owPath) . '|' . (int)@filesize($owPath) . "\n";
                }
                $hooksSig = ('' === $sigRaw) ? '' : md5($sigRaw);
            }
        }

        return array(
            'version' => self::MANIFEST_VERSION,
            'app_root' => $appRoot,
            'epoch' => $epoch,
            'conf_sig' => $confSig,
            'disabled_addons' => $disabledFlag,
            'hooks_sig' => $hooksSig,
            'enabled_paths' => $enabledPaths,
            'hooks' => $hooks,
            'overwrites' => $overwrites,
        );
    }

    private static function isManifestValid($loaded, string $epoch, int $disabledFlag, string $appRoot, string $confSig): bool
    {
        return is_array($loaded)
            && isset($loaded['version'], $loaded['app_root'], $loaded['epoch'], $loaded['conf_sig'], $loaded['disabled_addons'], $loaded['hooks_sig'], $loaded['enabled_paths'], $loaded['hooks'], $loaded['overwrites'])
            && (int)$loaded['version'] === self::MANIFEST_VERSION
            && (string)$loaded['app_root'] === $appRoot
            && (string)$loaded['epoch'] === $epoch
            && (string)$loaded['conf_sig'] === $confSig
            && (int)$loaded['disabled_addons'] === $disabledFlag
            && is_array($loaded['enabled_paths'])
            && is_array($loaded['hooks'])
            && is_array($loaded['overwrites']);
    }

    /**
     * O(1) 读取编译清单：
     *  - 生产态（DEBUG=0）：读 .addon_epoch 与 conf.json 轻量 stat 指纹校验后直接 include OPcache 缓存的 .addon_manifest.php；
     *  - 缺失/代际号或 conf.json 变化/开发态（DEBUG>0）：加锁重扫一次 plugins/ 并原子落盘。
     */
    public static function loadManifest(?string $dir = NULL, ?string $appRootOverride = NULL): array
    {
        $conf = function_exists('_SERVER') ? _SERVER('conf') : ($_SERVER['conf'] ?? array());
        $disabledFlag = (!is_array($conf) || empty($conf['disabled_addons'])) ? 0 : 1;
        $debugLevel = defined('DEBUG') ? (int)\DEBUG : 0;
        $base = self::resolveCachePath($dir);
        $appRoot = NULL !== $appRootOverride
            ? rtrim(str_replace('\\', '/', $appRootOverride), '/') . '/'
            : (defined('APP_PATH') ? (string)\APP_PATH : '');

        if (NULL !== self::$manifestCache
            && self::$manifestCachePath === $base
            && (string)(self::$manifestCache['app_root'] ?? '') === $appRoot
            && (int)(self::$manifestCache['disabled_addons'] ?? -1) === $disabledFlag) {
            return self::$manifestCache;
        }

        $epoch = self::artifactEpoch($base);
        $confSig = self::pluginsConfDigest($appRoot);
        $mf = '' !== $base ? $base . '.addon_manifest.php' : '';

        // 生产态 O(1) 命中路径：OPcache 直接返回常驻数组
        if (0 === $debugLevel && '' !== $mf && is_file($mf)) {
            $loaded = @include $mf;
            if (self::isManifestValid($loaded, $epoch, $disabledFlag, $appRoot, $confSig)) {
                self::$manifestCache = $loaded;
                self::$manifestCachePath = $base;
                return $loaded;
            }
        }

        // 开发态（DEBUG > 0）每请求实时扫描，不写死生产清单
        if ($debugLevel > 0 || '' === $base || !is_dir($base)) {
            $fresh = self::scanManifestData($epoch, $disabledFlag, $appRoot, $confSig);
            self::$manifestCache = $fresh;
            self::$manifestCachePath = $base;
            return $fresh;
        }

        // 生产态未命中或代际号变更：加锁双查后重建并原子写盘
        $lockFp = @fopen(self::manifestLockFile($base), 'c');
        if ($lockFp) @flock($lockFp, LOCK_EX);
        try {
            $epoch = self::artifactEpoch($base);
            $confSig = self::pluginsConfDigest($appRoot);
            if (is_file($mf)) {
                $loaded = @include $mf;
                if (self::isManifestValid($loaded, $epoch, $disabledFlag, $appRoot, $confSig)) {
                    self::$manifestCache = $loaded;
                    self::$manifestCachePath = $base;
                    return $loaded;
                }
            }
            $fresh = self::scanManifestData($epoch, $disabledFlag, $appRoot, $confSig);
            $php = "<?php\nreturn " . var_export($fresh, TRUE) . ";\n";
            self::atomicWriteFile($mf, $php, TRUE);
            self::$manifestCache = $fresh;
            self::$manifestCachePath = $base;
            return $fresh;
        } finally {
            if ($lockFp) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
        }
    }

    /**
     * 当前启用插件全部 hook 文件的特征签名（path|mtime|size）。
     * 生产态从编译清单 O(1) 读取；'' = 无启用插件或无 hook 文件（含 disabled_addons=1）。
     */
    public static function hooksSignature()
    {
        $m = self::loadManifest();
        self::$hooksSigCache = (string)($m['hooks_sig'] ?? '');
        return self::$hooksSigCache;
    }

    /** 聚合签名表文件（cache_path/.addon_hooksigs.json：{编译产物basename: hookSig}；json 后缀天然不被 clearTmpDir 扁平删除） */
    private static function hooksSigMapFile()
    {
        $conf = _SERVER('conf');
        return $conf['cache_path'] . '.addon_hooksigs.json';
    }

    /**
     * 从聚合签名表（cache_path 下 .addon_hooksigs.json，请求级 static 装载）读某产物的历史 hook 签名。
     * @param string $tmpfile 编译产物路径（按 basename 作键）
     * @return string|NULL 存储的签名；NULL=该产物无签名记录
     */
    private static function hooksSigGet($tmpfile)
    {
        $f = self::hooksSigMapFile();
        if (NULL === self::$hooksSigMap || self::$hooksSigMapPath !== $f) {
            $decoded = is_file($f) ? json_decode((string)file_get_contents($f), TRUE) : array();
            self::$hooksSigMap = is_array($decoded) ? $decoded : array();
            self::$hooksSigMapPath = $f;
        }
        $k = basename($tmpfile);
        return array_key_exists($k, self::$hooksSigMap) ? (string)self::$hooksSigMap[$k] : NULL;
    }

    /**
     * 把产物当前 hook 签名写回聚合表；签名未变化时跳过落盘（免重复 IO）。
     * @param string $tmpfile 编译产物路径（按 basename 作键）
     * @param string $sig hooksSignature() 的 md5 签名（可为空串=无启用 hook）
     * @return void
     */
    private static function hooksSigSet($tmpfile, $sig)
    {
        self::hooksSigGet($tmpfile); // 确保表已装载
        $k = basename($tmpfile);
        if (array_key_exists($k, self::$hooksSigMap) && (string)self::$hooksSigMap[$k] === (string)$sig) return;
        $f = self::hooksSigMapFile();
        $dir = dirname($f);
        if (!is_dir($dir)) @mkdir($dir, 0755, TRUE);
        $lockFp = is_dir($dir) ? @fopen($f . '.lock', 'c') : false;
        if ($lockFp) @flock($lockFp, LOCK_EX);
        try {
            $diskMap = is_file($f) ? json_decode((string)@file_get_contents($f), TRUE) : array();
            if (!is_array($diskMap)) $diskMap = array();
            if (is_array(self::$hooksSigMap)) {
                foreach (self::$hooksSigMap as $mk => $mv) {
                    if (!array_key_exists($mk, $diskMap)) $diskMap[$mk] = $mv;
                }
            }
            $diskMap[$k] = (string)$sig;
            self::$hooksSigMap = $diskMap;
            self::$hooksSigMapPath = $f;
            $encoded = json_encode($diskMap);
            if (is_string($encoded)) {
                self::atomicWriteFile($f, $encoded, FALSE);
            }
        } finally {
            if ($lockFp) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
        }
    }

    /** 模板层（view::_file）签名失效判定：hook/overwrite 集合变化、显式代际号推进或 disabled_addons 切换 → 模板产物需重建 */
    public static function hookSigStaleFor($tmpfile, string $srcSig = '')
    {
        $conf = function_exists('_SERVER') ? _SERVER('conf') : ($_SERVER['conf'] ?? array());
        $daFlag = (!is_array($conf) || empty($conf['disabled_addons'])) ? '0' : '1';
        $hookSig = self::hooksSignature();
        $sig = $hookSig . '|ep:' . self::artifactEpoch() . '|da:' . $daFlag . ('' === $srcSig ? '' : '|src:' . $srcSig);
        $stored = self::hooksSigGet($tmpfile);
        if (NULL === $stored) {
            // 还没登记过签名：带源文件签名的调用方（model.min.php）重建一次并登记，否则覆盖升级后的旧产物永远对不上
            return '' !== $hookSig || '1' === $daFlag || '' !== $srcSig;
        }
        return $stored !== $sig;
    }

    /** 产物重建后保存签名（含当前显式代际号、disabled_addons 状态与可选的源文件签名） */
    public static function hookSigSave($tmpfile, string $srcSig = '')
    {
        $conf = function_exists('_SERVER') ? _SERVER('conf') : ($_SERVER['conf'] ?? array());
        $daFlag = (!is_array($conf) || empty($conf['disabled_addons'])) ? '0' : '1';
        self::hooksSigSet($tmpfile, self::hooksSignature() . '|ep:' . self::artifactEpoch() . '|da:' . $daFlag . ('' === $srcSig ? '' : '|src:' . $srcSig));
    }

    /**
     * hook body 拼接的模式平衡：统计 body 内 php 开/闭标签字面出现次数，
     * 使拼接后结束态与拼接位既有模式一致——PHP 位（endInPhp=TRUE）结束须回到 PHP 态（缺开补开），
     * HTML 位结束须回到文本态（缺闭补闭）。标签序列出现在字符串字面量中时计数失衡属已知边界。
     */
    private static function balancePhpMode($t, $endInPhp)
    {
        $opens = 0;
        $closes = 0;
        if (preg_match_all('#<\?php\b#i', $t, $m)) $opens = count($m[0]);
        if (preg_match_all('#\?>#', $t, $m)) $closes = count($m[0]);
        $delta = $closes - $opens;
        if ($endInPhp && $delta > 0) $t .= str_repeat('<?php', $delta);
        if (!$endInPhp && $delta < 0) $t .= str_repeat('?>', -$delta);
        return $t;
    }

    /**
     * 已剥头、不带 php 开标签的钩子正文是否为 PHP 语句；否则按 HTML 处理。
     * 按记号判断：能解析，去掉收尾的空白/注释/闭合标签后以分号或花括号结束，
     * 且出现过变量、调用、赋值或语句关键字——「Copyright;」这类纯文字也能当常量表达式解析，不能算代码。
     */
    private static function isBarePhp($t): bool
    {
        try {
            $tokens = token_get_all("<?php\n" . (string)$t, TOKEN_PARSE);
        } catch (\Throwable $e) {
            return false;
        }
        array_shift($tokens);
        while ($tokens) {
            $last = end($tokens);
            if (is_array($last) && (in_array($last[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_CLOSE_TAG), true)
                || (T_INLINE_HTML === $last[0] && '' === trim($last[1])))) {
                array_pop($tokens);
                continue;
            }
            break;
        }
        $last = end($tokens);
        if (';' !== $last && '}' !== $last) return false;
        $plain = array(T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_LNUMBER, T_DNUMBER, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML, T_OPEN_TAG, T_CLOSE_TAG);
        foreach ($tokens as $tk) {
            if (is_array($tk) ? !in_array($tk[0], $plain, true) : in_array($tk, array('(', '=', '{'), true)) return true;
        }
        return false;
    }

    /**
     * 模板 include 标签处理（<template include="...">...</template>）
     */
    private static function processTemplateIncludes($s)
    {
        for ($i = 0; $i < 10; ++$i) {
            $s = preg_replace_callback('#<template\sinclude="(.*?)">(.*?)</template>#is', array(self::class, 'includeTemplateCallback'), $s);
            if (!str_contains($s, '<template')) break;
        }
        return $s;
    }

    /**
     * 生产模式压缩（php_strip_whitespace / HTML 压缩），与既有口径一致
     */
    private static function compressOutput($s, $tmpfile)
    {
        $conf = _SERVER('conf');
        $ext = file_ext($tmpfile);
        $isHtml = in_array($ext, array('htm', 'html'));
        if ('php' == $ext && 0 == DEBUG && $conf['compress'] > 0) {
            // php_strip_whitespace 需要真实文件：写唯一临时文件防并发踩踏
            $stripFile = $tmpfile . '.' . getmypid() . '.' . mt_rand(1000, 9999) . '.strip.tmp';
            $orig = $s;
            file_put_contents_try($stripFile, $s);
            $s = trim(php_strip_whitespace($stripFile));
            @unlink($stripFile);
            if ('' === $s && is_string($orig) && '' !== trim($orig)) {
                xn_log('php_strip_whitespace returned empty, using uncompressed ' . $tmpfile, 'addon_compile_error');
                $s = $orig;
            }
        } elseif ($isHtml && 0 == DEBUG && $conf['compress'] > 0) {
            $stripFile = $tmpfile . '.' . getmypid() . '.' . mt_rand(1000, 9999) . '.strip.tmp';
            $orig = $s;
            file_put_contents_try($stripFile, $s);
            $s = self::compileSourceFile($stripFile);
            @unlink($stripFile);
            if (!is_string($s) || ('' === trim($s) && is_string($orig) && '' !== trim($orig))) {
                xn_log('html compress read-back empty, using uncompressed ' . $tmpfile, 'addon_compile_error');
                $s = $orig;
            }
            $compressed = \App\Service\System\LexicalSafetyService::compressInlineHtml($s, (int)$conf['compress']);
            if ($compressed !== '' && '' !== trim($compressed)) {
                $s = $compressed;
            }
        }
        return $s;
    }

    /**
     * <template include="..."></template> 的 preg_replace_callback 回调（模板编译期展开）。
     * 四重收口（S9/VULN-C02）：路径须解析进 template/、plugins/、core/admin/html/ 白名单前缀
     * （拒绝对路径/../、协议包装符）；读入内容重剥原生 php 段后过 TemplateService/LexicalSafety 内容闸，
     * 命中即整段丢弃（fail-closed，闸异常同样丢弃并记 addon_compile_error）；slot 标签用父层传入内容填充。
     * @param array $m 正则捕获组：$m[1]=include 路径、$m[2]=slot 原文
     * @return string 展开后的模板片段内容；任一安全闸触发返回空串（整标签被替换为空）
     */
    public static function includeTemplateCallback(array $m)
    {
        $path = (string) $m[1];
        if ($path === '' || str_contains($path, "\0") || preg_match('#://|\\\\#', $path) || str_contains($path, '..')) {
            return ' ';
        }
        $base = defined('APP_PATH') ? APP_PATH : './';
        $real = realpath($base . ltrim($path, '/'));
        if ($real === FALSE) {
            return ' ';
        }
        // 前台主题作用域（$g_include_tpl_scope=true）仅允许包含 template/ 下模板，禁止跨作用域引入后台或插件目录
        $allowedRoots = self::$g_include_tpl_scope
            ? array(realpath($base . 'template'))
            : array(realpath($base . 'template'), realpath($base . 'plugins'), realpath($base . 'core/admin/html'));
        $ok = FALSE;
        foreach ($allowedRoots as $root) {
            if ($root !== FALSE && str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
                $ok = TRUE;
                break;
            }
        }
        if (!$ok) {
            return ' ';
        }
        // 插件 overwrite 对被引入的子模板同样生效（内容仍走下方剥 PHP 与内容闸）
        $source = rtrim($base, '/') . '/' . ltrim($path, '/');
        $overwrite = self::findOverwrite($source);
        $r = @file_get_contents($overwrite !== $source ? $overwrite : $real);
        if ($r === FALSE) {
            return ' ';
        }
        $r = preg_replace('#(?:\<\?.*?\?\>|\<\?.*)#s', '', $r);
        $r = preg_replace('#<!--(?!\{hook\b)[\s\S]*?-->#', ' ', $r);
        try {
            $incFindings = \App\Service\System\LexicalSafetyService::scanTemplate($r, true); // {php} 块由 _file() 按 tpl_allow_php 剥除或编译
            if (!empty($incFindings)) {
                if (function_exists('xn_log')) {
                    $first = $incFindings[0];
                    $reason = is_array($first) ? ((string)($first['kind'] ?? '') . ' ' . (string)($first['name'] ?? '')) : (string)$first;
                    xn_log('template <template include> content gate rejected: ' . $reason, 'addon_compile_error');
                }
                return ' ';
            }
            $legacy = \App\Service\System\TemplateService::legacyRegexFindings($r);
            if (!empty($legacy) && function_exists('xn_log')) {
                $l0 = $legacy[0];
                xn_log('template <template include> legacy-rule notice (not blocked): ' . (is_array($l0) ? json_encode($l0, JSON_UNESCAPED_UNICODE) : (string)$l0), 'addon_compile_error');
            }
        } catch (\Throwable $e) {
            if (function_exists('xn_log')) xn_log('template <template include> content gate error: ' . $e->getMessage(), 'addon_compile_error');
            return ' ';
        }
        preg_match_all('#<slot\sname="(.*?)">(.*?)</slot>#is', $m[2], $m2);
        if (!empty($m2[1])) {
            $kv = array_combine($m2[1], $m2[2]);
            foreach ($kv as $slot => $content) {
                $slotQuoted = preg_quote((string)$slot, '#');
                $r = preg_replace_callback('#<slot\sname="' . $slotQuoted . '"\s*/>#is', function () use ($content) {
                    return ' ' . (string)$content . ' ';
                }, $r);
            }
        }
        return ' ' . $r . ' ';
    }

    /**
     * W0：存量目录一次性迁移 addons/ → plugins/。
     * 触发条件：plugins/ 不存在（或为空且无任何插件子目录）且 addons/ 存在 → 整目录 rename。
     * 失败（权限/占用）静默返回、下次请求重试；成功写 runtime/cache/.plugins_migrated 标记防重复扫描。
     * plugins/ 已有内容（新装/已迁移）一律不动。
     */
    private static function migrateAddonsDir()
    {
        $newDir = \APP_PATH . 'plugins';
        $oldDir = \APP_PATH . 'addons';
        $conf = _SERVER('conf');
        $marker = (isset($conf['cache_path']) ? $conf['cache_path'] : \APP_PATH . 'runtime/cache/') . '.plugins_migrated';
        if (is_file($marker)) return;
        if (is_dir($newDir)) {
            // 新目录已存在：检查是否为空（空=上次迁移半途/新装），非空视为已迁移
            $entries = glob($newDir . '/*', GLOB_ONLYDIR);
            if (is_array($entries) && count($entries) > 0) {
                @file_put_contents($marker, '1');
                return;
            }
        }
        if (!is_dir($oldDir)) {
            @file_put_contents($marker, '1');
            return;
        }
        $oldEntries = glob($oldDir . '/*');
        if (!is_array($oldEntries) || count($oldEntries) === 0) {
            @file_put_contents($marker, '1');
            return;
        }
        if (!is_dir($newDir)) @mkdir($newDir, 0755, TRUE);
        // 逐个插件目录迁移（目录级 rename，原子性最好）；失败保留原目录下次重试
        foreach ($oldEntries as $entry) {
            $name = file_name(rtrim($entry, '/'));
            if (!self::isValidDirName($name)) continue;
            if (is_dir($newDir . '/' . $name)) continue; // 目标已存在不覆盖
            @rename($entry, $newDir . '/' . $name);
        }
        // zip/散文件不迁移（历史遗留无消费方）；清编译缓存使旧产物失效
        self::clearTmpDir();
        @file_put_contents($marker, '1');
    }

    /**
     * R0-1 插件注册表装载：幂等（self::$initialized 闸，重复调用直接返回）。
     * 先做 addons/ → plugins/ 一次性迁移，再逐个扫描 plugins 子目录读取 conf.json，
     * 填充 self::$addons_paths / self::$addonss，并收集各插件 hook 目录的文件名清单。
     * @return void
     */
    public static function init()
    {
        // 幂等：每请求仅首次调用执行填充，重复调用直接返回（避免累积脏数据与重复 I/O）
        if (self::$initialized) return;
        self::$addons_paths = array();
        self::$addonss = array();
        self::migrateAddonsDir(); // W0：addons/ → plugins/ 一次性存量迁移（幂等，失败静默重试）
        self::$addons_paths = glob(\APP_PATH . 'plugins/*', GLOB_ONLYDIR);
        if (is_array(self::$addons_paths)) {
            foreach (self::$addons_paths as $path) {
                $dir = file_name($path);
                $conffile = $path . '/conf.json';
                if (!is_file($conffile)) continue;
                $arr = xn_json_decode(file_get_contents($conffile));
                if (empty($arr) || !is_array($arr)) continue;
                // R3-2：不再在此填充主题注册表（主题唯一权威 = TemplateService::loadState）。
                // 注意：此处不再调用 readByDir()（readByDir 自身会 init()，产生递归）——
                // 展示期默认值归一收敛到 readByDir()/AddonManageService::listPage()。
                $arr['hooks'] = array();
                $hookpaths = glob(\APP_PATH . "plugins/$dir/hook/*.*");
                if (is_array($hookpaths)) {
                    foreach ($hookpaths as $hookpath) {
                        $arr['hooks'][file_name($hookpath)] = $hookpath;
                    }
                }
                self::$addonss[$dir] = $arr;
            }
        }
        self::$initialized = true;
    }

    /**
     * 插件依赖缺失清单（$_dir => 需要的最低版本）；空数组 = 依赖满足。
     * type 参数保留签名兼容；'theme' 分支随 R3-2 主题注册表删除恒返回空数组（主题依赖在 TemplateService 域）。
     */
    public static function dependencies($dir, $type = 'addons')
    {
        self::init();
        $addons = isset(self::$addonss[$dir]) ? self::$addonss[$dir] : array();
        $arr = array();
        $dependencies = isset($addons['dependencies']) && is_array($addons['dependencies']) ? $addons['dependencies'] : array();
        foreach ($dependencies as $_dir => $version) {
            // 审查修复：任一侧缺 version 键时 version_compare(null) 在 PHP 8.1+ 触发 deprecation——统一 string 收口
            $depVer = isset(self::$addonss[$_dir]['version']) ? (string)self::$addonss[$_dir]['version'] : '';
            if (!isset(self::$addonss[$_dir]) || empty(self::$addonss[$_dir]['enable']) || -1 == version_compare($depVer, (string)$version)) {
                $arr[$_dir] = $version;
            }
        }
        return $arr;
    }

/**
     * 启用插件：目录名/conf.json 校验 → software_version 与 verifyAddonCode 前置闸 → 写 enable=1 →
     * overwrite 基线存量补录（已有基线绝不重算，防洗掉漂移证据）→ clearTmpDir 强制重编产物。
     * @param string $dir 插件目录名（仅 [A-Za-z0-9_-]）
     * @return bool TRUE=成功；FALSE=任一校验/写盘失败（原因见 self::$lastError）
     */
    public static function enable($dir)
    {
        self::$lastError = '';
        if (!self::isValidDirName($dir)) return self::fail('插件目录名非法');
        $conffile = \APP_PATH . "plugins/$dir/conf.json";
        if (!is_file($conffile)) return self::fail('conf.json 不存在');
        $pconf = xn_json_decode((string)file_get_contents($conffile));
        if (!is_array($pconf) || empty($pconf['installed'])) {
            return self::fail('插件尚未安装，禁止启用');
        }
        if (!self::checkSoftwareVersion($pconf)) return FALSE;
        $missingDeps = self::dependencies($dir);
        if (!empty($missingDeps)) {
            return self::fail('缺少前置依赖插件: ' . implode(', ', array_keys($missingDeps)));
        }
        // R1-2：启用前置校验——语法坏插件此前=全站白屏（内联产物 parse error）或静默空转（空编译缓存），现在是明确报错
        if (TRUE !== self::verifyAddonCode($dir)) return FALSE;
        $r = file_replace_var($conffile, array('enable' => 1), TRUE);
        if (empty($r)) return self::fail('conf.json 写入失败');
        if (isset(self::$addonss[$dir])) self::$addonss[$dir]['enable'] = 1;
        // 存量补录：功能上线前安装的插件可能没有基线；已有基线绝不重算（否则重新启用会洗掉漂移证据）
        $pconfNow = xn_json_decode((string)file_get_contents($conffile));
        if (is_array($pconfNow) && is_dir(\APP_PATH . "plugins/$dir/overwrite") && !isset($pconfNow['overwrite_baseline'])) {
            self::overwriteBaselineWrite($dir);
        }
        self::clearTmpDir();
        function_exists('page_cache_bump') and page_cache_bump(true);
        return TRUE;
    }

    /**
     * R3-4 精确清缓存：只删编译产物（扁平 *.php/*.html/*.htm 与 *.hooksig sidecar）。
     * 原 rmdir_recusive(整个 cache_path) 会连坐删除：
     *   熔断状态（.breaker_state.php / .sess_breaker_state.php）、会话列宽缓存（.sess_col_limits.php）、
     *   互斥锁（lock_*.lock——删活动锁=破坏互斥）、下载/安装临时文件。
     * 编译产物形状 = 扁平文件名（路径分隔符已展平为 _）；html/htm 全删（模板编译产物仅落此目录）。
     *
     * ⚠ 维护入口（后台「设置→缓存」/ 系统升级 / 清空数据）必须走本方法，**不要**改回
     *   `rmdir_recusive($cache_path)`：那个函数会 glob 点文件，连坐删掉熔断状态与熔断期补偿删除队列
     *   （`.breaker_state.php`）、`.addon_hooksigs.json`、`.sess_col_limits.php` 与 `lock_*.lock`。
     * @param string|null $dir 待清理目录；NULL=取 conf['cache_path']（维护入口应显式传入路由层已解析的 $conf['cache_path']）
     */
    public static function clearTmpDir(?string $dir = NULL)
    {
        if (NULL === $dir) {
            $conf = _SERVER('conf');
            $dir = isset($conf['cache_path']) ? (string)$conf['cache_path'] : '';
        }
        $dir = (string)$dir;
        if ('' === $dir || !is_dir($dir)) return;
        '/' !== substr($dir, -1) and $dir .= '/';
        $files = glob($dir . '*');
        if (!is_array($files)) return;
        foreach ($files as $f) {
            if (!is_file($f)) continue;
            $name = file_name($f);
            if ('.' === $name[0]) continue;                        // 点文件：熔断/会话列宽等状态
            if (str_starts_with($name, 'lock_')) continue;            // 互斥锁
            $ext = strtolower(file_ext($name));
            $isSig = ('.hooksig' === substr($name, -8)) || ('.meta' === substr($name, -5));
            if ($isSig) {
                xn_unlink($f);
                continue;
            }
            if ('php' !== $ext && 'html' !== $ext && 'htm' !== $ext) continue;   // zip/临时文件等不动
            if ('html' !== $ext && 'htm' !== $ext && !str_contains($name, '_') && 'model.min.php' !== $name) continue;
            xn_unlink($f);
        }
        xn_unlink($dir . 'model.min.php');
        // 推进显式代际号并失效编译清单（同时复位本进程静态缓存，防止并发编译回写旧代际产物）
        self::bumpEpoch($dir);
    }

    /**
     * 停用插件：写 conf.json enable=0 → 同步内存标志 → clearTmpDir 强制重编（摘除 hook 内联）。
     * @param string $dir 插件目录名
     * @return bool TRUE=成功；FALSE=目录名非法/conf.json 不存在或写失败（原因见 self::$lastError）
     */
    public static function disable($dir)
    {
        self::$lastError = '';
        if (!self::isValidDirName($dir)) return self::fail('插件目录名非法');
        $conffile = \APP_PATH . "plugins/$dir/conf.json";
        if (!is_file($conffile)) return self::fail('conf.json 不存在');
        $r = file_replace_var($conffile, array('enable' => 0), TRUE);
        if (empty($r)) return self::fail('conf.json 写入失败');
        if (isset(self::$addonss[$dir])) self::$addonss[$dir]['enable'] = 0;
        self::clearTmpDir();
        function_exists('page_cache_bump') and page_cache_bump(true);
        return TRUE;
    }

    /**
     * 安装插件：依赖完整性 → software_version → verifyAddonCode 三闸 → 写 installed=1/enable=1 →
     * overwrite 基线落库 → install.php 经 _include 编译管线执行；脚本抛 Throwable 则回滚安装标志
     * （事务语义，不留半安装态）并清缓存。
     * @param string $dir 插件目录名
     * @return bool TRUE=成功；FALSE=失败（原因见 self::$lastError）
     */
    public static function install($dir)
    {
        self::$lastError = '';
        if (!self::isValidDirName($dir)) return self::fail('插件目录名非法');
        $conffile = \APP_PATH . "plugins/$dir/conf.json";
        if (!is_file($conffile)) return self::fail('conf.json 不存在');
        // R1-4：依赖完整性前置（dependencies() 自带 init 兜底）
        $missing = self::dependencies($dir);
        if (!empty($missing)) {
            return self::fail('缺少依赖插件: ' . implode(', ', array_keys($missing)));
        }
        $pconf = xn_json_decode((string)file_get_contents($conffile));
        if (!self::checkSoftwareVersion(is_array($pconf) ? $pconf : array())) return FALSE;
        if (TRUE !== self::verifyAddonCode($dir)) return FALSE;
        $r = file_replace_var($conffile, array('installed' => 1, 'enable' => 1), TRUE);
        if (empty($r)) return self::fail('conf.json 写入失败');
        if (isset(self::$addonss[$dir])) {
            self::$addonss[$dir]['installed'] = 1;
            self::$addonss[$dir]['enable'] = 1;
        }
        // overwrite 基线：记录安装时刻被覆盖原文件的 md5（漂移检测锚点）
        self::overwriteBaselineWrite($dir);
        // R1-4：生命周期脚本（对齐主题 TemplateService::install：标志先行 → 脚本后执行 → 清缓存）。
        // 经 _include 编译管线加载（与 overwrite/hook 同一信任边界与安全口径）。
        $installfile = \APP_PATH . "plugins/$dir/install.php";
        if (is_file($installfile)) {
            try {
                include self::includeFile($installfile);
            } catch (\Throwable $e) {
                // 事务语义：脚本失败回滚安装标志，避免"半安装"状态
                file_replace_var($conffile, array('installed' => 0, 'enable' => 0), TRUE);
                if (isset(self::$addonss[$dir])) {
                    self::$addonss[$dir]['installed'] = 0;
                    self::$addonss[$dir]['enable'] = 0;
                }
                self::clearTmpDir();
                return self::fail('install.php 执行异常: ' . $e->getMessage());
            }
        }
        self::clearTmpDir();
        function_exists('page_cache_bump') and page_cache_bump(true);
        return TRUE;
    }

    /**
     * 卸载插件：写 installed=0/enable=0 → 清漂移缓存 → uninstall.php 经 _include 执行；
     * 脚本抛异常回滚为「已安装但停用」。conf.json 不存在视为已卸载（幂等返回 TRUE）。
     * @param string $dir 插件目录名
     * @return bool TRUE=已卸载；FALSE=写盘或卸载脚本失败（原因见 self::$lastError）
     */
    public static function uninstall($dir)
    {
        self::$lastError = '';
        if (!self::isValidDirName($dir)) return self::fail('插件目录名非法');
        $conffile = \APP_PATH . "plugins/$dir/conf.json";
        if (!is_file($conffile)) return TRUE; // 幂等：不存在视为已卸载
        $r = file_replace_var($conffile, array('installed' => 0, 'enable' => 0), TRUE);
        if (empty($r)) return self::fail('conf.json 写入失败');
        // 卸载后不再需要漂移结论，顺手清掉缓存条目（避免 runtime 缓存里留垃圾）
        self::overwriteDriftCacheClear($dir);
        if (isset(self::$addonss[$dir])) {
            self::$addonss[$dir]['installed'] = 0;
            self::$addonss[$dir]['enable'] = 0;
        }
        // R1-4：卸载脚本（标志先行，与 TemplateService::uninstall 同序）；异常回滚为"已安装但停用"
        $uninstallfile = \APP_PATH . "plugins/$dir/uninstall.php";
        if (is_file($uninstallfile)) {
            try {
                include self::includeFile($uninstallfile);
            } catch (\Throwable $e) {
                file_replace_var($conffile, array('installed' => 1, 'enable' => 0), TRUE);
                if (isset(self::$addonss[$dir])) {
                    self::$addonss[$dir]['installed'] = 1;
                    self::$addonss[$dir]['enable'] = 0;
                }
                self::clearTmpDir();
                return self::fail('uninstall.php 执行异常: ' . $e->getMessage());
            }
        }
        self::clearTmpDir();
        function_exists('page_cache_bump') and page_cache_bump(true);
        return TRUE;
    }

    /**
     * 插件目录名校验：仅允许 [A-Za-z0-9_-]，防路径穿越逃逸 plugins/ 目录
     */
    private static function isValidDirName($dir)
    {
        return is_string($dir) && 1 === preg_match('#^[A-Za-z0-9_-]+$#', $dir);
    }

    /** zip 包硬上限（压缩包 50MB / 解压总量 200MB / 条目 5000）——zip 炸弹粗闸 */
    const ZIP_MAX_FILESIZE = 52428800;
    const ZIP_MAX_UNCOMPRESSED = 209715200;
    const ZIP_MAX_ENTRIES = 5000;

    /**
     * 插件包 zip 条目放行裁定（插件目标）。
     * ⚠ 同口径独立实现：`.domian/mall_guard.php::mall_entry_blocked($entry, false)` 属另一站点
     * （商店服务端）部署件，**禁止跨站 include 共享代码**——只能对齐语义、各自维护、改动需两侧同步。
     * 口径：dotfile（.htaccess/.user.ini 等点开头 basename）一律拒；插件包放行 .php（插件即代码产品，
     * 语法闸在 verifyAddonCode）；其余脚本/可执行扩展硬拒。
     * @return bool true=拒绝该条目
     */
    public static function entryBlocked($entry)
    {
        $raw = (string)$entry;
        if ('' === $raw || str_contains($raw, "\0")) return TRUE;
        $norm = strtolower(str_replace('\\', '/', $raw));
        while (str_starts_with($norm, './')) $norm = substr($norm, 2);
        if ('' === $norm) return TRUE;
        foreach (explode('/', rtrim($norm, '/')) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..' || rtrim($seg, '. ') !== $seg) return TRUE;
        }
        // 拒绝任何点文件或点目录段（如 .git/config、.hidden/a.php、.htaccess）
        if (preg_match('#(^|/)\.#', $norm)) return TRUE;
        $base = basename($norm);
        if ('' === $base || '.' === $base[0]) return TRUE;
        $ext = pathinfo($norm, PATHINFO_EXTENSION);
        if ('php' === $ext) {
            // 仅放行纯 .php 后缀，拒绝含内嵌危险扩展的双扩展名（如 a.phtml.php / a.htaccess.php）
            return (bool)preg_match('/\.(?:php\d+|phtml|phar|pht|phps|shtml|xht|mhtml|mht|htaccess|user\.ini)\./i', $base);
        }
        if (preg_match('/\.(?:php\d*|phtml|phar|pht|phps|shtml|xht|mhtml|mht|htaccess|user\.ini)(?:\.|$)/i', $base)) {
            return TRUE;
        }
        $dangerExt = array('phar', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'pht', 'shtml', 'xht', 'mhtml', 'mht', 'pl', 'py', 'cgi', 'sh', 'exe', 'jsp', 'asp', 'aspx');
        return in_array($ext, $dangerExt, TRUE);
    }

    /**
     * R2-3 客户端插件安装链：后台上传 zip → 条目闸 → 解压 → 落 plugins/<dir>/ → verifyAddonCode → 归一标志。
     * 成功后插件为"已落盘未启用"（installed=0/enable=0，包内自带标志一律归零）——启用必须经后台显式 install/enable 走完整闸。
     * $forceDir：手工指定插件目录名（留空=取包内唯一根子目录名；包根直接是 conf.json 时必须提供）。
     * $replace=TRUE 且目标目录已存在：旧目录整体挪入 runtime/backup/addon_<dir>_<ts>/（**保留不删**，可手工还原）。
     * 失败返回 FALSE + self::$lastError，且已发生的现场移动全部回滚。
     * @return FALSE|string 成功返回插件目录名
     */
    public static function installFromZip($zipFile, $replace = FALSE, $forceDir = '', $keepFlags = FALSE)
    {
        self::$lastError = '';
        $conf = _SERVER('conf');
        if (!is_file($zipFile)) return self::fail('上传包不存在');
        $size = (int)@filesize($zipFile);
        if ($size <= 0 || $size > self::ZIP_MAX_FILESIZE) return self::fail('包体积超限（上限 50MB）');
        if (!class_exists('ZipArchive')) return self::fail(lang('zip_ext_missing'));
        $zip = new \ZipArchive();
        if (TRUE !== $zip->open($zipFile)) return self::fail('ZIP 文件无法打开');
        // 1) 条目闸：路径穿越（绝对路径/..段/盘符，对齐 CloudOpsService::validateUpgradeZip）
        //    + 软链条目 + dotfile/危险扩展（对齐 mall_entry_blocked plugin 侧）+ zip 炸弹粗闸
        $uncompressed = 0;
        if ($zip->numFiles > self::ZIP_MAX_ENTRIES) {
            $zip->close();
            return self::fail('包条目数超限（上限 5000）');
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = (string)$zip->getNameIndex($i);
            $norm = str_replace('\\', '/', $entry);
            if ('' === $norm || str_contains($entry, "\0") || '/' === $norm[0] || str_contains($norm, ':') || preg_match('#(^|/)\.\.(/|$)#', $norm)) {
                $zip->close();
                return self::fail('非法包路径: ' . $entry);
            }
            $opsys = 0; $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr)
                && (($opsys & 0xFF) === \ZipArchive::OPSYS_UNIX)
                && ((($attr >> 16) & 0170000) === 0120000)) {
                $zip->close();
                return self::fail('软链条目被拒绝: ' . $entry);
            }
            if (self::entryBlocked($norm)) {
                $zip->close();
                return self::fail('条目被拒绝: ' . $entry);
            }
            $st = $zip->statIndex($i);
            $entrySize = (is_array($st) && isset($st['size'])) ? (int)$st['size'] : -1;
            if ($entrySize < 0) {
                $zip->close();
                return self::fail('压缩包条目大小异常: ' . $entry);
            }
            $uncompressed += $entrySize;
            if ($uncompressed > self::ZIP_MAX_UNCOMPRESSED) {
                $zip->close();
                return self::fail('解压总量超限（上限 200MB）');
            }
        }
        // 2) 解压到 cache_path 临时目录（流式计量真实写出字节，防伪造 size=0 压缩炸弹）
        $tmpDir = (isset($conf['cache_path']) ? $conf['cache_path'] : \APP_PATH . 'runtime/cache/') . 'addon_upload_' . date('YmdHis') . '_' . bin2hex(random_bytes(6)) . '/';
        if (!@mkdir($tmpDir, 0755, TRUE)) {
            $zip->close();
            return self::fail('临时目录创建失败');
        }
        if (!\App\Service\System\CloudOpsService::extractZipBounded($zip, $tmpDir, self::ZIP_MAX_UNCOMPRESSED)) {
            $zip->close();
            rmdir_recusive($tmpDir);
            return self::fail('解压失败');
        }
        $zip->close();
        // 3) 定位插件根目录与目录名：指定 $forceDir 时强制核验包内目录名/标识一致，阻断跨插件包替换攻击
        $sourceDir = '';
        $dir = '';
        if (is_file($tmpDir . 'conf.json')) {
            $sourceDir = $tmpDir; // 包根即插件根（conf.json 在 zip 根层）
            if ('' !== (string)$forceDir) $dir = (string)$forceDir;
        } else {
            $subdirs = glob($tmpDir . '*', GLOB_ONLYDIR);
            $rootEntries = glob($tmpDir . '*');
            if (is_array($subdirs) && 1 === count($subdirs) && count($rootEntries) === 1) {
                $sourceDir = rtrim($subdirs[0], '/') . '/';
                $innerDir = file_name(rtrim($subdirs[0], '/'));
                if ('' !== (string)$forceDir && $innerDir !== (string)$forceDir) {
                    rmdir_recusive($tmpDir);
                    return self::fail('插件包内部目录名（' . $innerDir . '）与目标插件（' . $forceDir . '）不一致，已拒绝替换');
                }
                $dir = ('' !== (string)$forceDir) ? (string)$forceDir : $innerDir;
            }
        }
        if ('' === $dir || '' === $sourceDir) {
            rmdir_recusive($tmpDir);
            return self::fail('无效插件包：需单一插件根目录（含 conf.json），或在表单填写目录名');
        }
        if (!self::isValidDirName($dir) || strlen($dir) > 64) {
            rmdir_recusive($tmpDir);
            return self::fail('目录名非法（仅允许 A-Za-z0-9_-，≤64 字符）: ' . $dir);
        }
        if (!is_file($sourceDir . 'conf.json')) {
            rmdir_recusive($tmpDir);
            return self::fail('无效插件包: conf.json 不存在');
        }
        if ('' !== (string)$forceDir) {
            $pkgConf = xn_json_decode((string)file_get_contents($sourceDir . 'conf.json'));
            if (is_array($pkgConf) && !empty($pkgConf['dir']) && is_string($pkgConf['dir']) && $pkgConf['dir'] !== (string)$forceDir) {
                rmdir_recusive($tmpDir);
                return self::fail('插件包 conf.json 声明的目录（' . $pkgConf['dir'] . '）与目标插件（' . $forceDir . '）不一致，已拒绝替换');
            }
        }
        // 解压后符号链接与落盘文件名复检 + 在暂存目录完成代码校验与标志归一，再原子落位（消除生产目录未校验竞态窗口）
        $stageIter = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($sourceDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        $sourcePrefixLen = strlen(rtrim(str_replace('\\', '/', $sourceDir), '/') . '/');
        foreach ($stageIter as $sf) {
            if ($sf->isLink()) {
                rmdir_recusive($tmpDir);
                return self::fail('解压产物包含符号链接，已拒绝');
            }
            $relStage = substr(str_replace('\\', '/', $sf->getPathname()), $sourcePrefixLen);
            if ($sf->isFile() && self::entryBlocked($relStage)) {
                rmdir_recusive($tmpDir);
                return self::fail('解压产物包含受限文件，已拒绝: ' . $relStage);
            }
        }
        if (TRUE !== self::verifyAddonDir($sourceDir)) {
            $err = self::$lastError;
            rmdir_recusive($tmpDir);
            return self::fail($err . '（站点未改动）');
        }
        // 4) 目标冲突：已存在 → 默认拒绝；replace=1 → 旧目录挪入 runtime/backup（保留可还原）
        $target = \APP_PATH . 'plugins/' . $dir;
        $backupPath = '';
        $prevFlags = NULL;
        $wasEnabled = FALSE;
        if (is_file($target . '/conf.json')) {
            $pj = xn_json_decode((string)file_get_contents($target . '/conf.json'));
            if (is_array($pj)) {
                $wasEnabled = !empty($pj['enable']);
                if ($keepFlags) {
                    $oldVer = trim((string)($pj['version'] ?? ''));
                    $stageMeta = xn_json_decode((string)file_get_contents($sourceDir . 'conf.json'));
                    $newVer = is_array($stageMeta) ? trim((string)($stageMeta['version'] ?? '')) : '';
                    if ('' !== $oldVer && '' !== $newVer && version_compare($newVer, $oldVer, '<')) {
                        rmdir_recusive($tmpDir);
                        return self::fail('插件包内版本（' . $newVer . '）低于本地已安装版本（' . $oldVer . '），已拒绝降级');
                    }
                    $prevFlags = array(
                        'installed' => isset($pj['installed']) ? (int)$pj['installed'] : 0,
                        'enable' => isset($pj['enable']) ? (int)$pj['enable'] : 0,
                    );
                }
            }
        }
        $stageConfFile = $sourceDir . 'conf.json';
        $arr = xn_json_decode((string)file_get_contents($stageConfFile));
        if (!$keepFlags && is_array($arr) && (!empty($arr['installed']) || !empty($arr['enable']))) {
            if (!file_replace_var($stageConfFile, array('installed' => 0, 'enable' => 0), TRUE)) {
                rmdir_recusive($tmpDir);
                return self::fail('无法归零插件激活标志，已中止');
            }
        }
        if ($keepFlags && is_array($prevFlags)) {
            if (!file_replace_var($stageConfFile, array(
                'installed' => (int)$prevFlags['installed'],
                'enable' => (int)$prevFlags['enable'],
            ), TRUE)) {
                rmdir_recusive($tmpDir);
                return self::fail('无法写回插件既有标志，已中止');
            }
        }
        if (is_dir($target)) {
            if (!$replace) {
                rmdir_recusive($tmpDir);
                return self::fail('插件目录已存在: ' . $dir . '（覆盖请勾选强制替换）');
            }
            $stamp = date('YmdHis');
            $backupPath = \APP_PATH . 'runtime/backup/addon_' . $dir . '_' . $stamp;
            if (is_dir($backupPath)) {
                $backupPath .= '_' . bin2hex(random_bytes(4));
            }
            $n = 0;
            while (is_dir($backupPath) && $n++ < 10) {
                $backupPath = \APP_PATH . 'runtime/backup/addon_' . $dir . '_' . $stamp . '_' . bin2hex(random_bytes(4));
            }
            @mkdir(dirname($backupPath), 0755, TRUE);
            function_exists('ensure_dir_deny_htaccess') and ensure_dir_deny_htaccess(dirname($backupPath));
            if (!xn_move_dir($target, $backupPath)) {
                rmdir_recusive($tmpDir);
                return self::fail('旧插件目录备份失败，已中止（未做任何改动）');
            }
        }
        // 5) 落位（同卷原子改名；跨卷先复制到 plugins/ 内再改名）
        if (!xn_move_dir($sourceDir, $target)) {
            rmdir_recusive($tmpDir);
            if ('' !== $backupPath) xn_move_dir($backupPath, $target);
            return self::fail('插件目录落位失败');
        }
        rmdir_recusive($tmpDir);
        if ($keepFlags || $wasEnabled || '' !== $backupPath) {
            self::clearTmpDir(); // 覆盖既有或已启用插件后，编译产物与页缓存必须重建
            function_exists('page_cache_bump') and page_cache_bump(true);
        } else {
            self::bumpEpoch();
        }
        self::overwriteBaselineWrite($dir);
        self::$lastError = '';
        return $dir;
    }

    /**
     * 统一失败出口：把原因写入 self::$lastError（供 AddonManageService 透传 message/audit）并恒返回 FALSE。
     * @param string $msg 失败原因
     * @return FALSE
     */
    private static function fail($msg)
    {
        self::$lastError = (string)$msg;
        return FALSE;
    }

    /**
     * R1-2 启用/安装前置校验。TRUE=通过；FALSE=不通过（原因在 self::$lastError）。
     * 1) conf.json 可解析；2) hook/*.php 必须有 "<?php exit;" 头（缺失=编译期把 <?php 字面内联进产物=全站 parse error）
     *    且剥头后载荷过语法闸；3) overwrite 递归目录内 .php、install.php/uninstall.php/setting.php/bootstrap.php 过语法闸。
     * 语法闸实现：token_get_all($code, TOKEN_PARSE)（解析器级，零外部依赖，PHP 8.x 语义一致；
     *    项目下限 8.0 见 core/install/index.php 的 NNCMS_PHP_MIN）。
     */
    public static function verifyAddonCode($dir)
    {
        if (!self::isValidDirName($dir)) return self::fail('插件目录名非法');
        return self::verifyAddonDir(\APP_PATH . 'plugins/' . $dir . '/');
    }

    private static function verifyAddonDir($base)
    {
        $base = rtrim(str_replace('\\', '/', (string)$base), '/') . '/';
        if (!is_file($base . 'conf.json')) return self::fail('conf.json 不存在');
        $conf = xn_json_decode((string)file_get_contents($base . 'conf.json'));
        if (empty($conf) || !is_array($conf)) return self::fail('conf.json 解析失败');
        $hookpaths = glob($base . 'hook/*.php');
        if (is_array($hookpaths)) {
            foreach ($hookpaths as $hp) {
                $t = (string)file_get_contents($hp);
                if (!preg_match('#^\s*<\?php\s+exit;#is', $t)) {
                    return self::fail('hook 文件缺少 "<?php exit;" 头: hook/' . file_name($hp));
                }
                $payload = preg_replace('#^\s*<\?php\s+exit;(.*?)(?:\?>)?\s*$#is', '\\1', $t);
                $err = self::phpParseError('<?php ' . $payload, 'hook/' . file_name($hp));
                if (NULL !== $err) return self::fail($err);
            }
        }
        $owDir = $base . 'overwrite';
        if (is_dir($owDir)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($owDir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (!$f->isFile() || 'php' !== strtolower($f->getExtension())) continue;
                $rel = str_replace($base, '', str_replace('\\', '/', $f->getPathname()));
                $err = self::phpParseError((string)file_get_contents($f->getPathname()), $rel);
                if (NULL !== $err) return self::fail($err);
            }
        }
        foreach (array('install.php', 'uninstall.php', 'setting.php', 'bootstrap.php') as $script) {
            if (!is_file($base . $script)) continue;
            $err = self::phpParseError((string)file_get_contents($base . $script), $script);
            if (NULL !== $err) return self::fail($err);
        }
        self::$lastError = '';
        return TRUE;
    }

/**
     * 最终编译产物语法闸（上线审核轮 ㉑）：对写盘前的拼接产物做 TOKEN_PARSE。
     * verifyAddonCode 闸的是剥头后 payload 单文件字符串，与拼接后的最终产物不是同一字符串——
     * balancePhpMode 计数失衡的静默方向（hook 含开标签字面量）产物 lint 全绿但会吞码/泄漏明文，
     * 只有最终产物级闸能拦。公开给 core/model/view.php 复用。
     */
    public static function artifactParseError($code)
    {
        try {
            token_get_all((string)$code, TOKEN_PARSE);
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
        return NULL;
    }

    /**
     * 单文件语法闸：token_get_all 带 TOKEN_PARSE 标志做解析器级校验（不依赖外部 php -l）。
     * @param string $code 待校验代码
     * @param string $label 错误描述前缀（文件相对名）
     * @return string|NULL NULL=语法 OK；字符串=「label PHP 语法解析失败: 原因」
     */
    private static function phpParseError($code, $label)
    {
        try {
            token_get_all($code, TOKEN_PARSE);
        } catch (\Throwable $e) {
            return $label . ' PHP 语法解析失败: ' . $e->getMessage();
        }
        return NULL;
    }

    /** R1-4：插件声明的目标系统版本（software_version）与当前 CMS 版本（conf['version']）兼容性 */
    private static function checkSoftwareVersion($pconf)
    {
        $need = isset($pconf['software_version']) ? trim((string)$pconf['software_version']) : '';
        if ('' === $need || '0' === $need) return TRUE;
        $conf = _SERVER('conf');
        $cms = isset($conf['version']) ? (string)$conf['version'] : '';
        if ('' === $cms) return TRUE;
        if (version_compare($cms, $need) < 0) {
            return self::fail('插件要求系统版本 ' . $need . '，当前 ' . $cms . '，禁止启用');
        }
        return TRUE;
    }

    /**
     * 已启用插件清单：生产态直接从编译清单 O(1) 返回；开发态每请求扫描 plugins/。
     * @return array 键=插件目录绝对路径，值=conf.json 解码后的数组
     */
    public static function enabledPaths()
    {
        $m = self::loadManifest();
        self::$enabledPathsCache = (array)($m['enabled_paths'] ?? array());
        return self::$enabledPathsCache;
    }

    /**
     * 读源并编译为内存字符串：disabled_addons 全局开关打开时直读原文件（不替换不内联）；
     * 否则先 findOverwrite 换源 → 剥 UTF-8 BOM → inlineHookMarkers 内联插件 hook 代码。
     * @param string $srcfile 源文件绝对路径
     * @return string|FALSE 编译后内容；file_get_contents 读失败时为 FALSE
     */
    public static function compileSourceFile($srcfile)
    {
        $conf = _SERVER('conf');
        if (!empty($conf['disabled_addons'])) {
            return file_get_contents($srcfile);
        }
        $srcfile = self::findOverwrite($srcfile);
        $s = file_get_contents($srcfile);
        if ($s !== '' && substr($s, 0, 3) === "\xEF\xBB\xBF") $s = substr($s, 3);
        return self::inlineHookMarkers($s);
    }

    /**
     * 对源码或编译后模板执行 hook 标记内联（token 级隔离）：
     *  - $templateMode=true（view::_file 模板管线）：仅在 T_INLINE_HTML token 内展开 `<!--{hook ...}-->`，
     *    绝不跨 PHP 字符串字面量匹配 `// hook`；替换结果两侧固定补空格（空替换回 `' '` 而非 `''`），
     *    彻底阻断 `<<!--{hook x.php}-->?php` 删除注释后拼接重组出 `<?php` 的沙箱绕过。
     *    钩子名必须以 THEME_HOOK_PREFIXES 里的前缀开头，其余标记换成一个空格；钩子内容里嵌套的标记同样受限。
     *  - $templateMode=false（PHP 源码 includeFile 管线）：仅在 T_INLINE_HTML 内展开 `<!--{hook ...}-->`
     *    并在 T_COMMENT 内展开 `// hook`，同样保护字符串字面量且补空格防相邻字符重组。
     */
    public static function inlineHookMarkers($s, bool $templateMode = false)
    {
        if (!is_string($s) || '' === $s) return (string)$s;
        $addonsPaths = self::enabledPaths();
        for ($i = 0; $i <= 10; ++$i) {
            $hasHtmlHook = str_contains($s, '<!--{hook');
            $hasPhpHook = !$templateMode && str_contains($s, '// hook');
            if (!$hasHtmlHook && !$hasPhpHook) {
                break;
            }
            $tokens = @token_get_all($s);
            if (!is_array($tokens)) {
                break;
            }
            $changed = false;
            $out = '';
            foreach ($tokens as $tok) {
                if (!is_array($tok)) {
                    $out .= $tok;
                    continue;
                }
                $type = $tok[0];
                $text = $tok[1];
                if ($type === T_INLINE_HTML && str_contains($text, '<!--{hook')) {
                    if (empty($addonsPaths)) {
                        $next = preg_replace('#<!--\{hook\s+(.*?)\}-->#', ' ', $text);
                    } else {
                        $next = preg_replace_callback('#<!--\{hook\s+(.*?)\}-->#', static function (array $m) use ($templateMode): string {
                            $name = trim((string)$m[1]);
                            if ($name === '' || preg_match('#\s#', $name) || ($templateMode && !self::themeHookAllowed($name))) {
                                return ' ';
                            }
                            $res = self::compileSourceFileCallback(array($m[0], '@html@' . $name));
                            return ' ' . $res . ' ';
                        }, $text);
                    }
                    if (is_string($next) && $next !== $text) {
                        $changed = true;
                        $text = $next;
                    }
                } elseif (!$templateMode && !empty($addonsPaths) && $type === T_COMMENT && preg_match('#^//\s*hook\s+(\S+)#i', $text, $hm)) {
                    $res = self::compileSourceFileCallback($hm);
                    $trail = str_ends_with($text, "\n") ? "\n" : '';
                    $next = $res . $trail;
                    if ($next !== $text) {
                        $changed = true;
                        $text = $next;
                    }
                }
                $out .= $text;
            }
            $s = $out;
            if (!$changed) {
                break;
            }
        }
        return $s;
    }

    /** 前台主题模板能否展开这个钩子：前缀白名单，默认拒绝 */
    private static function themeHookAllowed(string $name): bool
    {
        foreach (self::THEME_HOOK_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) return true;
        }
        return false;
    }

    /**
     * R3-3 overwrite 白名单：仅白名单前缀内的源文件允许被插件 overwrite/ 替换，
     * 其余（core/config、core/func、core/db、入口文件、core/app 等）一律忽略替换。
     * @return bool
     */
    public static function overwriteAllowed($srcfile, ?string $appRoot = NULL)
    {
        $rootBase = NULL !== $appRoot
            ? rtrim(str_replace('\\', '/', $appRoot), '/') . '/'
            : (defined('APP_PATH') ? rtrim(str_replace('\\', '/', (string)\APP_PATH), '/') . '/' : '');
        if ('' === $rootBase) return FALSE;
        $normSrc = str_replace('\\', '/', (string)$srcfile);
        if (!str_starts_with($normSrc, $rootBase)) return FALSE;
        $rel = ltrim(substr($normSrc, strlen($rootBase)), '/');
        if ('' === $rel) return FALSE;
        foreach (self::OVERWRITE_ALLOWED_ROOTS as $root) {
            if (str_starts_with($rel, $root)) return TRUE;
        }
        return FALSE;
    }

    /**
     * overwrite 替换解析（R3-3 白名单内）：生产态从编译清单 O(1) 哈希查找（零目录扫描），
     * 命中候选文件时再做一次 is_file 兜底防手工删文件导致断链。
     * @param string $srcfile 源文件绝对路径
     * @return string 替换文件路径；无替换或不在白名单时原样返回 $srcfile
     */
    public static function findOverwrite($srcfile)
    {
        if (!self::overwriteAllowed($srcfile)) return $srcfile;
        $m = self::loadManifest();
        if (empty($m['overwrites'])) return $srcfile;
        $rel = ltrim(str_replace('\\', '/', substr((string)$srcfile, strlen(\APP_PATH))), '/');
        if (isset($m['overwrites'][$rel]) && is_file($m['overwrites'][$rel])) {
            return (string)$m['overwrites'][$rel];
        }
        return $srcfile;
    }

    /**
     * overwrite 基线扫描：扫描插件 overwrite/ 目录，
     * 返回 array(相对APP_PATH路径 => 安装时刻原文件md5)，原文件不存在记 '__ABSENT__'。
     * 白名单外的路径 findOverwrite 不生效，不纳入基线（避免恒定噪音）。
     */
    public static function overwriteBaselineScan($dir)
    {
        $map = array();
        $owRoot = \APP_PATH . "plugins/$dir/overwrite";
        if (!is_dir($owRoot)) return $map;
        $len = strlen($owRoot . '/');
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($owRoot, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile()) continue;
            $rel = substr(str_replace('\\', '/', (string)$f->getPathname()), $len);
            if (!self::overwriteAllowed(\APP_PATH . $rel)) continue;
            $orig = \APP_PATH . $rel;
            $map[$rel] = is_file($orig) ? (string)md5_file($orig) : '__ABSENT__';
        }
        ksort($map);
        return $map;
    }

    /**
     * overwrite 基线落库（写入 conf.json 的 overwrite_baseline）。
     * 调用时机：install（安装锚点）/ installFromZip（升级重装重算）/ enable（仅存量补录）。
     * 无 overwrite/ 目录时零写入直接成功。
     */
    public static function overwriteBaselineWrite($dir)
    {
        if (!self::isValidDirName($dir)) return FALSE;
        if (!is_dir(\APP_PATH . "plugins/$dir/overwrite")) return TRUE;
        $conffile = \APP_PATH . "plugins/$dir/conf.json";
        if (!is_file($conffile)) return FALSE;
        $r = file_replace_var($conffile, array('overwrite_baseline' => self::overwriteBaselineScan($dir)), TRUE);
        // 基线变了 ⇒ 漂移结论必然要重算（代码审查 #3 的缓存失效闸）
        self::overwriteDriftCacheClear($dir);
        return !empty($r);
    }

    /**
     * overwrite 漂移检测：当前原文件 md5 对比 conf.json 记录的安装基线。
     * 核心升级改动了被覆盖文件时，插件那份整文件替换会静默过时——
     * 本方法把它变成显式维护事件（后台插件列表告警徽章）。
     * 注意：enable() 只补录缺失基线、绝不重算已有基线（否则重新启用会洗掉漂移证据）。
     *
     * 代码审查 #3 修复——**结果缓存**：本方法原先每次调用都对 overwrite/ 全目录做
     * `RecursiveDirectoryIterator` 遍历 + `md5_file()`（当年在一台装有覆盖内容的站点上实测：
     * 402 个覆盖文件时目录遍历 0.31ms、md5 全部 **19.97ms**，其余是 stat 开销），而后台插件列表
     * 对**每个已装插件**都要调一次 ⇒ 页面成本随「插件数 × 覆盖文件数」线性放大。
     * ⚠ 该 402 是历史测量样本，不是仓库现状：出厂包内 5 个插件均不带 overwrite/ 内容
     *   （`find plugins -path '*overwrite*' -type f` 实测为 0），所以未装覆盖类插件的站点看不到这个成本，
     *   但缓存机制本身仍必要——插件一旦开始覆盖文件就会立刻命中。
     *
     * 缓存校验键**只取 conf.json 的 mtime**（0.0004ms，比目录遍历快约 771 倍）：
     * 任何基线写入（install / enable / 升级重装）都会改写 conf.json ⇒ mtime 变化 ⇒ 自动失效。
     * 刻意**不做**目录遍历来当有效性校验——实测遍历 0.31ms 与 19.97ms 的 md5 同量级，
     * 那样省不到关键部分（这正是第一版实现的问题：省了 md5，却仍付遍历成本）。
     *
     * 失效途径：① conf.json mtime 变化（基线写入的天然信号）
     * ② TTL 到期（兜住「核心文件被升级改动、但 conf.json 未变」的情形）
     * ③ overwriteBaselineWrite / 卸载时显式 cache_delete
     *
     * ⚠ 权衡（须知）：核心升级改动了被覆盖文件时，插件列表的漂移徽章最多滞后
     *   `$ttl` 秒才更新。该徽章是维护提示而非安全闸，滞后可接受；要立即刷新可在
     *   升级完成后调用 overwriteDriftCacheClear()。早前版本每次实时算，无滞后但每次付 20ms/插件。
     *
     * @return array{total:int,changed:array,missing:array}
     */
    public static function overwriteDrift($dir)
    {
        $res = array('total' => 0, 'changed' => array(), 'missing' => array());
        $conffile = \APP_PATH . "plugins/$dir/conf.json";
        $pconf = is_file($conffile) ? xn_json_decode((string)file_get_contents($conffile)) : array();
        $base = (is_array($pconf) && isset($pconf['overwrite_baseline']) && is_array($pconf['overwrite_baseline'])) ? $pconf['overwrite_baseline'] : array();
        if (empty($base)) return $res;
        $res['total'] = count($base);

        // 请求级记忆（同一请求内多次调用直接复用，零额外 IO）
        static $memo = array();
        $cacheKey = 'plugin_ow_drift_v1_' . md5((string)$dir);
        if (isset($memo[$cacheKey])) return $memo[$cacheKey];

        $ttl = 600;
        $mtime = is_file($conffile) ? (string)filemtime($conffile) : '0';
        $sig = $mtime . ':' . count($base);
        if (function_exists('cache_get')) {
            $hit = cache_get($cacheKey);
            if (is_array($hit) && isset($hit['sig'], $hit['res']) && (string)$hit['sig'] === $sig) {
                $memo[$cacheKey] = $hit['res'];
                return $hit['res'];
            }
        }

        $now = self::overwriteBaselineScan($dir);
        foreach ($base as $rel => $md5) {
            if (!isset($now[$rel])) { $res['missing'][] = $rel; continue; }
            if ((string)$now[$rel] !== (string)$md5) $res['changed'][] = $rel; // 含 __ABSENT__→核心新增同路径 的情况
        }
        sort($res['changed']);
        sort($res['missing']);

        if (function_exists('cache_set')) {
            cache_set($cacheKey, array('sig' => $sig, 'res' => $res), $ttl);
        }
        $memo[$cacheKey] = $res;
        return $res;
    }

    /**
     * 清除某插件的 overwrite 漂移缓存（基线变更 / 启停 / 卸载时调用）。
     */
    public static function overwriteDriftCacheClear($dir)
    {
        if (function_exists('cache_delete')) {
            cache_delete('plugin_ow_drift_v1_' . md5((string)$dir));
        }
    }

    /**
     * 编译期钩子标记（形如「斜杠空格 hook 空格 文件名.php」）的内联回调：
     * 钩子名 → 启用插件 hook 文件列表（self::$hooksListCache 请求级缓存，按 hooks_rank 倒序拼接）；
     * 文件名须匹配 [A-Za-z0-9_-]+ 加 .php/.htm/.html/.js 后缀，不匹配视为注释文本原样返回 $m[0]（防吞注释）；
     * php 钩子按拼接上下文（PHP 位/带 @html@ 前缀=HTML 位）剥 exit; 头并归一模式态；
     * 最后过 App::fire 的 addon.hook.<name> 事件桥（无监听器时零行为变化）。
     * @param array $m 正则捕获组：$m[0]=标记原文、$m[1]=钩子名
     * @return string 内联拼接出的钩子内容（可为空串=无匹配文件）；非法钩子名时回吐标记原文
     */
    public static function compileSourceFileCallback(array $m)
    {
        $manifest = self::loadManifest();
        $hooks = (array)($manifest['hooks'] ?? array());
        self::$hooksListCache = $hooks;
        $s = '';
        $hookname = (string)$m[1];
        // 拼接上下文：标记来自模板 `<!--{hook}-->`（@html@ 前缀内部标记）= HTML 位；原生 `// hook` = PHP 位
        $isHtmlPoint = (str_starts_with($hookname, '@html@'));
        if ($isHtmlPoint) $hookname = substr($hookname, 6);
        // 钩子名合法性闸：注释文本里的「hook xxx」不是标记——原样保留原文。
        // 此前对无匹配 hook 的「标记」返回 ''，会把注释里的 // 连同文字吞掉并可能破坏语法
        //（实测：view.php 注释「// hook 的 kv 读取/...」被吞 // 后中文注释变裸代码=解析错误）。
        if (!preg_match('#^[A-Za-z0-9_-]+\.(php|htm|html|js)$#', $hookname)) return $m[0];
        if (!empty($hooks[$hookname])) {
            $fileext = file_ext($hookname);
            foreach ($hooks[$hookname] as $path) {
                $t = file_get_contents($path);
                $closedHeader = FALSE;
                if ('php' == $fileext && preg_match('#^\s*<\?php\s+exit;\s*(\?>)?#is', $t, $hm)) {
                    $closedHeader = isset($hm[1]);
                    // 剥头（修正）：exit; 后的可选闭合标签一并剥离——
                    // HTML 上下文 hook 约定头写「exit 分号加闭合标签」+ 逻辑用 php 标签包裹
                    // （裸语句在 HTML 拼接位=纯文本，旧实现会产出孤儿花括号 = 整页 parse error）；
                    // PHP 上下文裸语句格式向后完全兼容。
                    $t = preg_replace('#^\s*<\?php\s+exit;\s*(?:\?>)?(.*?)$#is', '\\1', $t);
                }
                if ('php' == $fileext && $closedHeader && !self::isBarePhp($t) && !preg_match('#^\s*<\?php\b#i', $t)) {
                    // 头部已闭合且正文不是 PHP 语句 = 正文就是 HTML：原样输出，不得包进 php 标签（否则产物语法错误、整页空白）
                    $t = self::balancePhpMode($t, FALSE);
                    if (!$isHtmlPoint) $t = '?>' . $t . '<?php ';
                } elseif ('php' == $fileext) {
                    // 上下文归一：同一份 hook 可能被任一上下文的点引用，拼接后必须恢复拼接前的模式态——
                    // PHP 位：剥掉 wrapped 格式的首开标签（嵌套开标签=解析错误），并按开/闭计数补齐使 body 结束于 PHP 态
                    //   （否则 wrapped 格式的尾闭合标签会关闭 PHP 模式，引导体泄漏成文本直到源码里裸露的
                    //   php 开标签重开=解析错误）；HTML 位：body 必须以 php 开标签自含（裸语句格式包一层），
                    //   并保证结束于文本态（模板续 HTML）。
                    // 口径：计数按 php 开标签/闭标签字面出现次数——hook 体内字符串字面量包含这两个序列时会失衡，属已知边界。
                    if ($isHtmlPoint) {
                        if (!preg_match('#^\s*<\?php\b#i', $t)) $t = "<?php\n" . $t . "\n";
                        $t = self::balancePhpMode($t, FALSE);
                    } else {
                        $t = preg_replace('#^(\s*)<\?php\b#i', '\\1', $t, 1);
                        $t = self::balancePhpMode($t, TRUE);
                    }
                }
                // 模板位逐个过语法闸：写坏的钩子只跳过它自己，不连累整页和其他插件
                if ($isHtmlPoint && NULL !== ($hookErr = self::artifactParseError($t))) {
                    function_exists('xn_log') and xn_log('hook skipped ' . $path . ' :: ' . $hookErr, 'addon_compile_error');
                    continue;
                }
                $s .= $t;
            }
        }
        // 事件桥接（主线 3）：插件可 App::listen('addon.hook.<name>', ...) 注册编译期钩子；
        // 无监听器时 App::fire 原样返回 $s，零行为变化；监听器可返回字符串覆盖/追加钩子内容
        $s = \App::fire('addon.hook.' . $hookname, $s);
        return $s;
    }

    /**
     * R0-1 本地插件列表（惰性接线 init()——原实现依赖调用方先 init，实际 0 处满足 → 后台列表恒空）。
     * type=1 插件；type=2/3 主题（R3-2 起主题注册表收敛到 TemplateService::templateList()，此处恒返回空数组）。
     * 每条记录补 'dir' 键（conf.json 本身不含目录名，后台表格此前只能显示空）。
     */
    public static function listing($cond = array(), $orderby = array(), $page = 1, $pagesize = 20, $type = 1)
    {
        self::init();
        if (1 != $type) return array();
        $arr = self::$addonss;
        foreach ($arr as $_dir => $row) {
            $arr[$_dir]['dir'] = $_dir;
        }
        return arrlist_cond_orderby($arr, $cond, $orderby, $page, $pagesize);
    }

/**
     * R3-1 运行期引导：装载 enabled 插件的 bootstrap.php（插件在此用 App::listen 注册事件监听），
     * 完成后触发 'addon.boot' 事件。bootstrap 直接 include（不经编译缓存：改动即时生效，
     * 语法已在 enable/install 时被 verifyAddonCode 闸住）；单插件引导异常只记日志不阻断整站。
     * 调用点：index.php（SKIP_ROUTE 判定之前 → 前台/后台/api 请求均可获得引导）。
     */
    public static function boot()
    {
        static $booted = FALSE;
        if ($booted) return;
        $booted = TRUE;
        $conf = _SERVER('conf');
        if (!empty($conf['disabled_addons'])) return;
        foreach (self::enabledPaths() as $path => $pconf) {
            $dir = file_name($path);
            $bootstrap = \APP_PATH . 'plugins/' . $dir . '/bootstrap.php';
            if (!is_file($bootstrap)) continue;
            try {
                include $bootstrap;
            } catch (\Throwable $e) {
                if (class_exists('\App\Service\System\LoggerService')) {
                    // 用 channel()（通道 + 级别 + 消息）；LoggerService::error() 现为 PSR-3 签名（首参为通道）
                    \App\Service\System\LoggerService::channel('addon_boot_error', 'error', 'bootstrap ' . $dir . ': ' . $e->getMessage());
                } else {
                    error_log('addon_boot_error: bootstrap ' . $dir . ': ' . $e->getMessage());
                }
            }
        }
        \App::fire('addon.boot', NULL);
    }

/* ---------------- B3：商店打通（检查更新 / 一键更新） ---------------- */

    /**
     * 最近一次商店清单拉取是否失败（页面用：失败时不能把"没查到"当成"商店未收录"）。
     * @return bool TRUE=拉取/解析失败（商店暂不可达）；FALSE=成功或尚未拉取
     */
    public static function storeFetchFailed(): bool
    {
        return self::$storeFetchFailed;
    }

    /** 商店服务端 base（conf['cloud_api']；空=未接商店，检查更新/更新功能关闭） */
    public static function storeBase()
    {
        $conf = _SERVER('conf');
        $u = trim(isset($conf['cloud_api']) ? (string)$conf['cloud_api'] : '');
        return '' === $u ? '' : rtrim($u, '/') . '/';
    }

    /**
     * 商店插件清单（600s 缓存；不可达返回空数组）。
     *
     * **数据源修正（重要）**：本方法原实现读 `{store}index.php?api=manifest`，
     * 但实测该端点**只返回模板**（49 条，`type` 全为 `2`），**插件条目恒为 0**
     * —— 于是「检查更新」永不命中、一键更新恒报「商店不存在该插件或已下架」。
     *
     * 正确的插件清单在 `{store}api.php` 的顶层 `plugins` 数组（实测 4 条），字段：
     *   dir / name / brief / author / version / software_version / icon / price
     *   / downloads / updated_at / download_url
     * 注意插件条目**没有 `type` 字段**（模板才有），故不能再按 `type===1` 过滤。
     *
     * 缓存只留所需子集（避免把整份 api.php 塞进缓存），600s 与其它商店端点同节奏。
     *
     * ⚠ **「拉取失败」与「商店确实没有插件」必须区分**（静默降级缺陷，分类导入修复轮同源）：
     *   旧实现无论成败都 `cache_set('store_plugins_v2', $out, 600)`，而失败时 `$out` 恰为空数组
     *   ⇒ 一次网络抖动就把**空表当"商店清单"缓存 10 分钟**：插件列表全部 `in_store=false`、
     *   商店标识（作者/下载量/更新于）整片消失、未安装插件还被误标「商店未收录」，且全程零日志。
     *   （实测复现：正常态命中 4/5 → 模拟一次失败后 0/5）
     *   现口径：只有**响应结构合法**（`plugins` 键存在且为数组；允许空数组——那是真的没插件）
     *   才写 600s 正缓存；拉取/解析失败**绝不写正缓存**，只写 30s 负缓存（防每请求都打商店），
     *   并写 `store_error` 通道（通道名含 error ⇒ DEBUG=0 也恒写）；页面用 storeFetchFailed()
     *   区分「商店未收录」与「商店暂不可达」。
     *
     * @return array<int,array> 已归一化的插件条目（download_url 已按商店主机改写；失败=空数组）
     */
    public static function storePlugins()
    {
        static $plugins = NULL;
        if (NULL !== $plugins) return $plugins;
        $base = self::storeBase();
        if ('' === $base) {
            $plugins = array();
            return $plugins;
        }
        $cached = cache_get('store_plugins_v2');
        if (is_array($cached)) {
            $plugins = $cached;
            return $plugins;
        }
        // 失败负缓存（30s）：上一次拉取刚失败过就别每请求再打商店；**不冒充"商店清单"**。
        if (NULL !== cache_get('store_plugins_fail')) {
            self::$storeFetchFailed = TRUE;
            $plugins = array();
            return $plugins;
        }
        $body = (string)https_request($base . 'api.php', '', '', 30, 0, 8 * 1048576, 'cloud');
        $arr = xn_json_decode($body);
        // 结构合法才认（`plugins` 键存在且为数组；空数组=商店确实没有插件，允许缓存）
        if (!is_array($arr) || !isset($arr['plugins']) || !is_array($arr['plugins'])) {
            self::$storeFetchFailed = TRUE;
            cache_set('store_plugins_fail', 1, 30);
            function_exists('xn_log') and xn_log(
                'storePlugins(): 商店插件清单拉取/解析失败（base=' . $base . '，响应 ' . strlen($body) . ' 字节）'
                . '——本次不写 600s 正缓存，商店标识暂不显示，30s 后自动重试',
                'store_error'
            );
            $plugins = array();
            return $plugins;
        }
        self::$storeFetchFailed = FALSE;
        cache_delete('store_plugins_fail');
        $raw = $arr['plugins'];
        $out = array();
        foreach ($raw as $e) {
            if (!is_array($e)) continue;
            $dir = isset($e['dir']) ? (string)$e['dir'] : '';
            if ('' === $dir || !self::isValidDirName($dir)) continue;
            $out[] = array(
                'dir' => $dir,
                'name' => isset($e['name']) ? (string)$e['name'] : '',
                'brief' => isset($e['brief']) ? (string)$e['brief'] : '',
                'author' => isset($e['author']) ? (string)$e['author'] : '',
                'version' => isset($e['version']) ? (string)$e['version'] : '',
                'software_version' => isset($e['software_version']) ? (string)$e['software_version'] : '',
                'icon' => isset($e['icon']) ? (string)$e['icon'] : '',
                'price' => isset($e['price']) ? (string)$e['price'] : '',
                'downloads' => isset($e['downloads']) ? (int)$e['downloads'] : 0,
                'updated_at' => isset($e['updated_at']) ? (int)$e['updated_at'] : 0,
                'download_url' => isset($e['download_url']) ? (string)$e['download_url'] : '',
                // 包体哈希：商店已补 sha256（2026-10-08 实测 4/4 与实际下载内容一致）。
                // 缺失或非 64 位 hex 一律归一为 '' ⇒ 调用方跳过校验而非误判失败。
                'sha256' => (isset($e['sha256']) && is_string($e['sha256']) && 1 === preg_match('#^[0-9a-f]{64}$#i', $e['sha256']))
                    ? strtolower($e['sha256']) : '',
                'sig' => (isset($e['sig']) && is_string($e['sig'])) ? trim($e['sig']) : '',
            );
        }
        cache_set('store_plugins_v2', $out, 600);
        $plugins = $out;
        return $plugins;
    }

    /**
     * 按 dir 取单个商店插件条目（不存在返回 NULL）。
     */
    public static function storePlugin($dir)
    {
        foreach (self::storePlugins() as $e) {
            if (isset($e['dir']) && $e['dir'] === $dir) return $e;
        }
        return NULL;
    }

    /**
     * 解析插件的下载地址（**优先用商店下发的 `download_url`**）。
     *
     * 为何不再手工拼接：商店下发的形态是 `{base}/?api=download&type=plugin&dir=X`
     * （注意是 `/?api=download`，不是 `/index.php?api=...`），路径与查询串都可能变；
     * 手工拼等于把商店内部路由固化进客户端，商店一改就静默 404。
     *
     * 地址经 `CloudOpsService::storeUrl()` 归一（商店 site_url 与 cloud_api 主机不一致时改写到可达主机），
     * 再做 **http→https 升级**（仅当主机就是商店主机）：本站 `cloud_api` 已是 https，
     * 商店却常在 download_url 里写死 http://，明文下载安装包是不可接受的降级。
     * 非商店主机的地址一律原样保留（不越权改写）。
     *
     * @return string 可用下载地址；无法解析返回 ''
     */
    public static function storeDownloadUrl($dir, array $entry = array())
    {
        $url = isset($entry['download_url']) ? trim((string)$entry['download_url']) : '';
        if ('' === $url) {
            // 兜底：商店未下发 download_url 时按其**对外公布的 URL 形态**拼
            // （`{base}/?api=download&type=plugin&dir=X`；注意是 `/?api=` 段，
            //  不是 `/index.php?api=`——后者实测 404）。
            // 该兜底同样依赖商店已实现 download 端点；未实现时下载会以 http_error 明确失败。
            $base = self::storeBase();
            if ('' === $base) return '';
            $url = $base . '?api=download&type=plugin&dir=' . rawurlencode($dir);
        }
        $url = \App\Service\System\CloudOpsService::storeUrl($url);
        if ('' === $url || !preg_match('~^https?://~i', $url)) return '';

        $storeHost = strtolower((string)parse_url(self::storeBase(), PHP_URL_HOST));
        $uHost = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ('https' === strtolower((string)parse_url(self::storeBase(), PHP_URL_SCHEME)) && '' !== $storeHost && $uHost === $storeHost && 0 === strpos(strtolower($url), 'http://')) {
            $url = 'https://' . substr($url, 7);
        }
        return $url;
    }

    /** 单插件可升级判定：商店存在该 dir 且版本高于本地 */
    public static function storeHasUpgrade($dir, $localVersion)
    {
        $entry = self::storePlugin($dir);
        if (NULL === $entry || '' === (string)$entry['version']) return FALSE;
        return -1 === version_compare((string)$localVersion, (string)$entry['version']) ? (string)$entry['version'] : FALSE;
    }

    /**
     * 从商店更新插件：取条目 → 下载（优先商店 download_url）→ 校验 → installFromZip(replace+keepFlags)
     * （更新已启用插件时保留 installed/enable 状态并重建编译缓存）。
     *
     * 版本校验：`software_version` 非空且高于本站版本时拒绝（商店侧声明的最低 CMS 版本）。
     * 完整性校验：商店下发 `sha256` 时**恒时比对**（`http_download_to_file` 在传输过程中
     * 已顺带算出哈希，无需回读磁盘）；商店未下发时跳过，由 HTTPS + 每跳 SSRF 校验兜底。
     */
    public static function storeUpdate($dir)
    {
        self::$lastError = '';
        if (!self::isValidDirName($dir)) return self::fail('目录名非法');
        $base = self::storeBase();
        if ('' === $base) return self::fail('未配置商店地址（cloud_api）');
        $entry = self::storePlugin($dir);
        if (NULL === $entry) return self::fail('商店不存在该插件或已下架');

        // 商店声明的软件版本要求（APP_VERSION 由 index.php 定义；CLI/安装器等
        // 不经该入口的场景回退读 conf.version，避免未定义常量）
        $need = (string)$entry['software_version'];
        if ('' !== $need) {
            $curVer = defined('APP_VERSION') ? (string)APP_VERSION : (string)(_SERVER('conf')['version'] ?? '');
            if ('' !== $curVer && version_compare($curVer, $need, '<')) {
                return self::fail('该插件要求 CMS 版本 ≥ ' . $need . '（当前 ' . $curVer . '）');
            }
        }
        $localConfPath = \APP_PATH . 'plugins/' . $dir . '/conf.json';
        if (is_file($localConfPath)) {
            $localConf = json_decode((string)@file_get_contents($localConfPath), true);
            $localVer = is_array($localConf) ? trim((string)($localConf['version'] ?? '')) : '';
            $remoteVer = trim((string)($entry['version'] ?? ''));
            if ('' !== $localVer && '' !== $remoteVer && version_compare($remoteVer, $localVer, '<')) {
                return self::fail('商店插件版本（' . $remoteVer . '）低于本地已安装版本（' . $localVer . '），已拒绝降级');
            }
        }

        $url = self::storeDownloadUrl($dir, $entry);
        if ('' === $url) return self::fail('无法解析插件下载地址（商店未下发 download_url）');

        $storeHost = strtolower(rtrim((string)parse_url($base, PHP_URL_HOST), '.'));
        $allowedHosts = $storeHost !== '' ? array($storeHost) : array();
        if (empty($allowedHosts)) return self::fail('商店地址无效（缺少主机名）');
        $tmp = _SERVER('conf')['cache_path'] . 'store_' . $dir . '_' . bin2hex(random_bytes(6)) . '.zip';
        // 流式下载并在每一跳重定向校验商店主机白名单与 PK 魔数
        $dl = http_download_to_file($url, $tmp, 200 * 1048576, 60, 5, 'PK', 0, 'cloud', $allowedHosts);
        if (!$dl['ok']) {
            if (is_file($tmp)) @unlink($tmp);
            return self::fail('下载失败：' . $dl['error']);
        }
        // 包体哈希校验（商店已下发 sha256，2026-10-08 实测 4/4 与实际内容一致）。
        // 用 hash_equals 恒时比对防时序侧信道；商店未下发 sha256 时跳过（归一为 '' 即为该情形），
        // 此时完整性仍由 HTTPS + 每跳 SSRF 校验 + 商店主机白名单兜底。
        $expectSha = (string)$entry['sha256'];
        if ('' !== $expectSha && !hash_equals($expectSha, (string)$dl['sha256'])) {
            if (is_file($tmp)) @unlink($tmp);
            return self::fail('sha256 校验失败（防传输篡改/镜像不同步），已中止并清理临时包');
        }
        // M-1（R4）：验签前置闸（fail-closed）——插件包必须带商店 Ed25519 签名。
        // 优先用 X-Store-Manifest-Sig 头；没有时取 X-Store-Sig 头或商店元数据 sig 字段，同样要绑定类型、目录、版本和已下载字节的 sha256。
        $sigB64 = (string)($dl['store_sig'] ?? '');
        if ('' === $sigB64 && isset($entry['sig'])) $sigB64 = (string)$entry['sig'];
        $sigChk = \App\Service\System\CloudOpsService::verifyStorePackageSignature(
            'plugin',
            (string)$dir,
            (string)($entry['version'] ?? ''),
            (string)$dl['sha256'],
            $sigB64,
            intval($dl['store_sig_exp'] ?? 0),
            (string)($dl['store_manifest_sig'] ?? '')
        );
        if (!$sigChk['ok']) {
            if (is_file($tmp)) @unlink($tmp);
            return self::fail('插件包验签失败：' . $sigChk['msg']);
        }
        $r = self::installFromZip($tmp, TRUE, $dir, TRUE);
        if (is_file($tmp)) @unlink($tmp); // 成功时已被 rename 落位；失败时清理临时件
        if (FALSE === $r) return FALSE;
        return TRUE;
    }
}
