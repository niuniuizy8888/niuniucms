<?php
// PHP 版本下限：唯一定义点，闸门与环境检查页都用它，避免两处漂移。
// 最低 PHP 8.0（与 README、商店页一致），推荐 8.2+。本文件只用 7.x 也能解析的语法，
// 低版本访问时给出明确提示（503），而不是解析错误或空白 500。
define('NNCMS_PHP_MIN', '8.0');
define('NNCMS_PHP_RECOMMEND', '8.2');
if (version_compare(PHP_VERSION, NNCMS_PHP_MIN, '<')) {
    if (!headers_sent()) {
        http_response_code(503);
        header('Content-Type: text/html; charset=utf-8');
    }
    die('牛牛CMS 需要 PHP ' . NNCMS_PHP_MIN . ' 或更高版本（推荐 ' . NNCMS_PHP_RECOMMEND . '+）。当前版本：' . PHP_VERSION . '。请在主机面板中切换 PHP 版本后重试。');
}
// APP_PATH/INSTALL_PATH 由根目录 install.php 预定义；直接访问本文件时兜底（nginx 已 deny core/）
!defined('APP_PATH') AND define('APP_PATH', realpath(__DIR__ . '/../../') . '/');
!defined('INSTALL_PATH') AND define('INSTALL_PATH', __DIR__ . '/');
require_once APP_PATH . 'core/paths.php'; // U-2
// 审计修复（F-04）：install.php 是公开入口。此前无条件 define('DEBUG', 2)，
// 使 core/core.php 打开 display_errors + error_reporting(E_ALL)；已安装站点访问 /install.php
// 时整条引导链在开调试态下执行（失败即向访客泄漏绝对路径/内部信息）。已安装（install.lock 或
// config.php 在位）时用生产态 DEBUG=0，安装向导阶段才保留调试态。
// 旧版 1.0.x 站点标记（根目录 config/config.php、install.lock、install/index.php）：存在即视为「已安装、待升级」，
// 安装向导一律拒绝（防止先覆盖新版程序包、尚未运行 upgrade.php 的窗口期被他人重装接管）。
define('NNCMS_LEGACY_MARK', is_file(APP_PATH . 'config/config.php') ? 'config/config.php' : (is_file(APP_PATH . 'install.lock') ? 'install.lock' : (is_file(APP_PATH . 'install/index.php') ? 'install/index.php' : '')));
// 安装锁：新位置 data/install.lock（回退 core/config/install.lock / core/install.lock）
define('NNCMS_INSTALL_LOCK', nncms_runtime_path('install.lock'));
define('NNCMS_INSTALL_LOCK_LEGACY', APP_PATH . 'core/install.lock');
define('NNCMS_INSTALL_CFG_EXISTS', is_file(nncms_runtime_path('config.php')));
define('DEBUG', (is_file(NNCMS_INSTALL_LOCK) || is_file(NNCMS_INSTALL_LOCK_LEGACY) || NNCMS_INSTALL_CFG_EXISTS || '' !== NNCMS_LEGACY_MARK) ? 0 : 2);
define('MESSAGE_HTM_PATH', INSTALL_PATH . 'html/message.html');
$conf = (include APP_PATH . 'core/config/config.default.php');
// 安装向导阶段 config.php 尚未生成，出厂 auth_key 为空 ⇒ core.php 会走 xn_auth_key_fallback()：
// 每个向导页都往 auth_key_error 写一条「缺 key」并落一个 .auth_key_fallback.php——纯误报（用户报告日志里
// 5 条 auth_key_error 全是 /install.php 请求）。向导期给一个仅内存、跨请求稳定的临时值即可；
// 真正的站点密钥由下方 xn_rand(64) 写入 config.php 并回读校验。
if (empty($conf['auth_key'])) {
    // 仅在真正未安装态（DEBUG !== 0）才持久化向导 CSRF 密钥；已安装站点命中 /install.php 时只用纯内存随机值，绝不写盘
    $conf['auth_key'] = DEBUG ? install_csrf_secret() : bin2hex(random_bytes(32));
}
$conf['log_path'] = APP_PATH .'runtime/log/';
$conf['cache_path'] = APP_PATH . 'runtime/cache/';
include APP_PATH . 'core/core.php';
include APP_PATH . 'core/model/addons.php';
include APP_PATH . 'core/model/user.php';
$lang=include APP_PATH . 'core/lang/zh_cn.php';
$_SERVER['lang'] = $lang;
(is_file(NNCMS_INSTALL_LOCK) || is_file(NNCMS_INSTALL_LOCK_LEGACY)) AND message(0, jump($lang['already_installed'], './'));
NNCMS_INSTALL_CFG_EXISTS AND message(0, jump($lang['installed_tips'], './'));
if ('' !== NNCMS_LEGACY_MARK) {
    http_response_code(403);
    message(-1, '检测到旧版牛牛CMS 的数据（' . NNCMS_LEGACY_MARK . '），这是一个待升级的站点，安装向导已禁用。请上传并运行 upgrade.php 完成升级；如确实要全新安装，请先删除旧版的 config/、install/ 目录与根目录 install.lock。');
}
// 安装入口文件名（修正：html 内硬编码 index.php 相对跳转在 install.php 入口下
// 解析为站点前台 index.php 导致"继续安装不跳转"；改为动态取当前脚本名，白名单过滤防注入）
$install_entry = basename($_SERVER['SCRIPT_NAME'] ?? 'install.php');
if (!preg_match('#^[A-Za-z0-9_.\-]+$#', $install_entry)) {
    $install_entry = 'install.php';
}
$action = param('action');
if (empty($action)) {
    if ($method == 'GET') {
       include INSTALL_PATH . "html/index.html"; 
}
}elseif ($action == 'chenk') { 
    $agree = param('agree', 0);
    if (1 != $agree) http_location($install_entry); 
    if ($method == 'GET') {
        $succeed = 1;
        $env = $write = $funclist = array();
        get_env($env, $write, $funclist);
        include INSTALL_PATH . "html/chenk.html";
    }
}elseif ($action == 'database') {
    if ($method == 'GET') { 
        $agree = param('agree', 0);
        if (1 != $agree) http_location($install_entry); 
        $succeed = 1; 
        $pdo_mysql_support = extension_loaded('pdo_mysql');
        $myisam_support = extension_loaded('pdo_mysql');
        $innodb_support = extension_loaded('pdo_mysql'); 
        !$pdo_mysql_support AND message(-1, lang('evn_not_support_php_mysql')); 
        // 跳过环境检测页直达本步时同样拦截（必需扩展 / 可写目录 / 核心文件）
        ($precheck = install_precheck_error()) AND message(-1, $precheck);
        $install_csrf = install_csrf_token((string)$conf['auth_key']);
        $install_token_required = install_token_required();
        $install_token_from_env = trim((string)getenv('NNCMS_INSTALL_TOKEN')) !== '';
        if ($install_token_required && !$install_token_from_env) {
            if ('' === install_ensure_token()) {
                message(-1, '无法在 runtime/ 目录生成一次性安装令牌，请确认 runtime/ 目录可写后刷新重试。');
            }
        }
        include INSTALL_PATH . "html/database.html";
    } else {
        // 安全加固：全环境（含本机/局域网）一律校验同源头（Sec-Fetch-Site / Origin）与安装表单 CSRF 令牌，阻断外部恶意网页跨站自动提交抢装
        install_assert_same_origin();
        $submittedCsrf = trim((string)param('install_csrf', '', FALSE));
        if (!install_verify_csrf($submittedCsrf, (string)$conf['auth_key'])) {
            message(-1, '安装表单安全校验已过期或无效，请返回上一步刷新安装页面后重新提交。');
        }
        // 安全加固：公网访问（或显式配置 NNCMS_INSTALL_TOKEN）时强制一次性安装令牌，防未装窗口期被抢装/探测内网
        if (install_token_required()) {
            $tokIpKey = function_exists('ip_rate_bucket') ? ip_rate_bucket() : (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
            if (class_exists('\App\Service\System\ThrottleService') && !\App\Service\System\ThrottleService::check('install_token', $tokIpKey, 10, 300)) {
                message(-1, '安装令牌校验过于频繁，请5分钟后再试。');
            }
            $expectedInstallToken = install_ensure_token();
            $submittedInstallToken = trim((string)param('install_token', '', FALSE));
            if ($expectedInstallToken === '' || $submittedInstallToken === '' || !hash_equals($expectedInstallToken, $submittedInstallToken)) {
                message('install_token', '公网安装须填写有效的一次性安装令牌（请登录服务器查看 runtime/install_token.php 第 2 行）。');
            }
        }
        $type = 'pdo_mysql';
        $engine = param('engine');
        $host = trim((string)param('host', '', FALSE));
        $name = trim((string)param('name'));
        $user = trim((string)param('user', '', FALSE));
        $password = (string)param('password', '', FALSE);
        $tablepre = trim((string)param('tablepre'));
        $force = param('force');
        $adminemail = param('adminemail');
        $adminuser = param('adminuser');
        $adminpassRaw = (string)param('adminpass', '', FALSE);
        $adminpassrepeatRaw = (string)param('adminpassrepeat', '', FALSE);
        $adminpass = param('adminpass');
        empty($host) AND message('host', lang('dbhost_is_empty'));
        empty($name) AND message('name', lang('dbname_is_empty'));
        empty($user) AND message('user', lang('dbuser_is_empty'));
        empty($adminuser) AND message('adminuser', lang('adminuser_is_empty'));
        empty($adminpassRaw) AND message('adminpass', lang('adminpass_is_empty'));
        $adminpassrepeatRaw !== $adminpassRaw and message('adminpassrepeat', lang('password_incorrect'));
        empty($adminemail) AND message('adminemail', lang('email_is_empty'));
        !is_email($adminemail, $emailErr) AND message('adminemail', $emailErr ?: lang('email_format_mismatch'));
        // 主机格式白名单（支持域名、IPv4、[IPv6] 及可选 :port），并在写入 config 与建库前完成 host/port 拆分
        if (!preg_match('/^(?:[A-Za-z0-9.-]{1,253}|\[[0-9a-fA-F:]+\])(?::[0-9]{1,5})?$/D', $host)) {
            message('host', '数据库主机格式不合法：仅允许域名、IPv4 或 [IPv6] 及可选端口');
        }
        $dsnHost = $host;
        $port = 3306;
        if (preg_match('/^\[([0-9a-fA-F:]+)\](?::([0-9]{1,5}))?$/D', $host, $hm)) {
            $dsnHost = $hm[1];
            if (isset($hm[2]) && $hm[2] !== '') $port = (int)$hm[2];
        } elseif (preg_match('/^([A-Za-z0-9.-]+):([0-9]{1,5})$/D', $host, $hm)) {
            $dsnHost = $hm[1];
            $port = (int)$hm[2];
        }
        if ($port < 1 || $port > 65535) {
            message('host', '数据库端口不合法（范围 1-65535）');
        }
        if (!in_array(strtolower((string)$engine), array('innodb', 'myisam'), TRUE)) {
            $engine = 'innodb';
        } else {
            $engine = strtolower((string)$engine);
        }
        // 管理员用户名/密码强度校验（按原始密码长度校验，防止 HTML 实体膨胀绕过 12 位下限）
        if (!preg_match('#^[a-zA-Z0-9_]{2,16}$#', $adminuser)) {
            message('adminuser', '管理员用户名不合法：仅允许字母、数字、下划线，长度 2-16');
        }
        if (strlen($adminpassRaw) < 12) { // 安全审查 L-5：6 → 12
            message('adminpass', '管理员密码至少 12 位');
        }
        // 安装过程排他互斥锁：防止并发 POST /install.php?action=database 造成重装竞态
        $installLockTarget = nncms_runtime_path_w('install.lock');
        $installMutexFile = dirname($installLockTarget) . '/.install.mutex';
        $installMutexFp = @fopen($installMutexFile, 'c+');
        if ($installMutexFp === false || !@flock($installMutexFp, LOCK_EX | LOCK_NB)) {
            message(-1, '安装程序正在执行中，请勿重复提交。');
        }
        register_shutdown_function(static function () use ($installMutexFp) {
            if (is_resource($installMutexFp)) {
                @flock($installMutexFp, LOCK_UN);
                @fclose($installMutexFp);
            }
            // 保留 0 字节 .install.mutex 节点不 unlink，避免 POSIX flock 在 unlink/重建不同 inode 时失去排他性
        });
        if (is_file($installLockTarget) || is_file(NNCMS_INSTALL_LOCK_LEGACY) || is_file(nncms_runtime_path('config.php'))) {
            message(0, jump($lang['already_installed'], './'));
        }
        // POST 直达时同样拦截缺少 pdo_mysql 的环境（GET 页已拦截，防绕过）
        !extension_loaded('pdo_mysql') AND message(-1, lang('evn_not_support_php_mysql'));
        // 写库前先做环境前置检查：缺必需扩展、目录不可写、核心文件缺失都在这里给出明确提示，
        // 避免写到一半才因权限失败（以前会冒出 array_merge() TypeError）
        ($precheck = install_precheck_error()) AND message(-1, $precheck);
        // 表前缀标识符校验（install_sql_file 将其拼接进建表 SQL，防反引号逃逸）
        if (!_db_is_valid_ident($tablepre)) {
            message('tablepre', '表前缀不合法：仅允许字母、数字、下划线，且以字母或下划线开头');
        }
        // 库名校验：MySQL 反引号包裹后支持数字开头（如 38_123_cms），
        // 这里只继续限制到字母/数字/下划线，避免把连字符、空格等字符带进 DSN / CREATE DATABASE。
        if (!_db_is_valid_database_name($name)) {
            message('name', '数据库名称不合法：仅允许字母、数字、下划线，可数字开头，例如 38_123_cms');
        }
        ini_set('default_socket_timeout', 5);
        $conf['db']['type'] = $type;
        $conf['db']['pdo_mysql']['master']['host'] = $dsnHost;
        $conf['db']['pdo_mysql']['master']['port'] = $port;
        $conf['db']['pdo_mysql']['master']['name'] = $name;
        $conf['db']['pdo_mysql']['master']['user'] = $user;
        $conf['db']['pdo_mysql']['master']['password'] = $password;
        $conf['db']['pdo_mysql']['master']['tablepre'] = $tablepre;
        $conf['db']['pdo_mysql']['master']['engine'] = $engine;
        // 每次安装用不同前缀：同域名重装时，Redis/Memcached/APCu 里旧站的设置不会被新站读到并写回新库
        $pre = preg_replace('#[^a-zA-Z0-9_.\-]#', '', ($_SERVER['HTTP_HOST'] ?? 'localhost')) . '_' . bin2hex(random_bytes(3)) . '_';
        $conf['cache']['memcached']['cachepre'] = $pre;
        $conf['cache']['mysql']['cachepre'] = $pre;
        $_SERVER['db'] = $db = db_new($conf['db']);
        $r = db_connect($db);
        if (!$r) {
            if (1049 == $errno) {
                // 库不存在：自动建库（复用前面已拆分校验的 $dsnHost / $port）
                $created = FALSE;
                try {
                    $attr = array(PDO::ATTR_TIMEOUT => 5);
                    $link = new PDO("mysql:host=$dsnHost;port=$port", $user, $password, $attr);
                    $created = $link->exec("CREATE DATABASE `$name`");
                } catch (PDOException $e) {
                    $errno = $e->getCode();
                    $errstr = $e->getMessage();
                }
                if (FALSE === $created) {
                    $error = isset($link) ? $link->errorInfo() : array();
                    $errno = $error[1] ?? $errno;
                    $errstr = $error[2] ?? $errstr;
                    message(-1, install_db_error_message($errno, $errstr, $dsnHost, $port));
                }
                // 建库成功后重建站点连接（修复：原 $db 指向尚不存在的库，
                // 建库后未重连导致后续 install.sql 全部执行失败）
                $_SERVER['db'] = $db = db_new($conf['db']);
                $db and $r = db_connect($db);
                if (!$r) {
                    message(-1, install_db_error_message($errno, $errstr, $dsnHost, $port));
                }
            } else {
                message(-1, install_db_error_message($errno, $errstr, $dsnHost, $port));
            }
        } 
        $cfgFile = nncms_runtime_path_w('config.php');
        $cfgTmpFile = $cfgFile . '.installing.' . getmypid() . '.php';
        register_shutdown_function(static function () use ($cfgTmpFile) {
            if (is_file($cfgTmpFile)) @unlink($cfgTmpFile);
        });
        if (!@copy(APP_PATH . 'core/config/config.default.php', $cfgTmpFile) || !is_file($cfgTmpFile)) {
            message(-1, '无法写入配置文件（' . $cfgFile . '）：请确认 data/ 或 core/config/ 对运行 PHP 的用户可写后重试。');
        }
        $report = param('report', 0);
        $replace = array();
        $replace['db'] = $conf['db'];
        // 添加多层缓存配置（最快优先顺序）
        $conf['cache']['multi'] = array(
            'enable' => true,
            'layers' => array(
                array('driver' => 'static'),
                array('driver' => 'apcu',      'config' => array('cachepre' => $pre)),
                array('driver' => 'redis',     'config' => array('host' => '127.0.0.1', 'port' => 6379, 'cachepre' => $pre)),
                array('driver' => 'memcached', 'config' => array('servers' => array(array('host' => '127.0.0.1', 'port' => 11211)), 'cachepre' => $pre)),
                array('driver' => 'mysql',     'config' => array('cachepre' => $pre)),
            ),
        );
        $replace['cache'] = $conf['cache'];
        $replace['cookie_pre'] = $tablepre;
        $rand = xn_rand(64);
        $replace['auth_key'] = $rand;
        $storeReportToken = bin2hex(random_bytes(16));
        $replace['store_report_token'] = $storeReportToken;
        $replace['installed'] = 1;
        $replace['install_report'] = !empty($report) ? 1 : 0;
        $replace['cms_lang'] = 'zh_cn';
        $replace['admin_entry'] = 'admin.php';
        $conf['admin_entry'] = 'admin.php'; // done.html 展示实际入口名
        $replace['outbound_block_private'] = 1;
        $replace['admin_bind_ip'] = 0;
        $_installRawHost = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
        $_installHost = $_installRawHost;
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $_installHost, $_ihm)) {
            $_installHost = $_ihm[1];
        } elseif (substr_count($_installHost, ':') === 1 && preg_match('/^([^:]+):\d+$/', $_installHost, $_ihm)) {
            $_installHost = $_ihm[1];
        }
        $_installHost = strtolower(rtrim($_installHost, '.'));
        if ($_installHost !== ''
            && $_installHost !== 'localhost'
            && filter_var($_installHost, FILTER_VALIDATE_IP) === false
            && str_contains($_installHost, '.')
            && preg_match('/^[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?$/', $_installHost)
        ) {
            $replace['site_host'] = $_installHost;
            if (str_starts_with($_installHost, 'www.') && substr_count($_installHost, '.') >= 2) {
                $replace['allowed_hosts'] = $_installHost . ',' . substr($_installHost, 4);
            }
        }
        if (function_exists('request_from_verified_cloudflare') && request_from_verified_cloudflare(trim((string)($_SERVER['REMOTE_ADDR'] ?? '')))
            && !empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            $replace['cdn_on'] = 1;
        }
        if (!file_replace_var($cfgTmpFile, $replace)) {
            @unlink($cfgTmpFile);
            message(-1, '写入配置文件失败（' . $cfgFile . '）：请确认目录可写后重试。');
        }
        clearstatcache(TRUE, $cfgTmpFile);
        function_exists('opcache_invalidate') && @opcache_invalidate($cfgTmpFile, TRUE);
        $writtenConf = call_user_func(function ($f) { return @include $f; }, $cfgTmpFile);
        if (!is_array($writtenConf) || !isset($writtenConf['auth_key']) || $writtenConf['auth_key'] !== $rand || 64 !== strlen((string)$writtenConf['auth_key'])) {
            @unlink($cfgTmpFile);
            message(-1, '写入配置文件 ' . $cfgFile . ' 后校验失败（auth_key 未写入）：请确认该文件可写且未被安全软件拦截后重新安装。');
        }
        unset($writtenConf);
        $conf['auth_key'] = $rand;
        $dbConfigFile = nncms_runtime_path('database.php');
        is_file($dbConfigFile) and @rename($dbConfigFile, preg_replace('/\.php$/i', '.installed.bak.php', $dbConfigFile));
        $conf['cache']['mysql']['db'] = $db;
        $_SERVER['cache'] = $cache = !empty($conf['cache']) ? cache_new($conf['cache']) : NULL;
        // 先完成导库与覆盖默认管理员密码，再将临时 config 原子切换为正式 config.php 并写 install.lock，杜绝中途异常导致半成品 302 死循环
        install_sql_file($tablepre, INSTALL_PATH . 'install.sql', $engine, $cfgTmpFile);
        $password = password_hash_custom($adminpass);
        $update = array('username' => $adminuser, 'email' => $adminemail, 'password' => $password, 'salt' => '', 'create_date' => $time);
        $r = db_update('user', array('uid' => 1), $update);
        if (!$r) {
            @unlink($cfgTmpFile);
            message(-1, '管理员账号写入失败（请检查数据库权限）。默认凭据未被覆盖，安装已中止，请修正数据库权限后重试安装');
        }
        if (!empty($report)) {
            $defaults = include APP_PATH . 'core/config/config.default.php';
            $cloudApi = isset($defaults['cloud_api']) ? rtrim(trim((string)$defaults['cloud_api']), '/') : '';
            $post = array(
                'token' => $storeReportToken,
                'host' => _SERVER('HTTP_HOST'),
                'domain' => (http_is_https($conf) ? 'https' : 'http') . '://' . _SERVER('HTTP_HOST'),
                'serverip' =>_SERVER('SERVER_ADDR'),
                'cms_version' => isset($defaults['version']) ? (string)$defaults['version'] : '',
                'php_version' => PHP_VERSION,
                'sitename' => isset($defaults['sitename']) ? (string)$defaults['sitename'] : '',
            );
            $reportUrl = '' !== $cloudApi ? $cloudApi . '/index.php?api=install' : '';
            if ('' !== $reportUrl) {
                $json = https_request($reportUrl, $post, '', 500, 1, 8 * 1048576, 'cloud');
            } else {
                xn_log('install report skipped: cloud_api is empty', 'install_report');
            }
        }
        $cfgPlaced = @rename($cfgTmpFile, $cfgFile);
        if (!$cfgPlaced) {
            $cfgPlaced = @copy($cfgTmpFile, $cfgFile);
            @unlink($cfgTmpFile);
        }
        if (!$cfgPlaced || !is_file($cfgFile)) {
            @unlink($cfgTmpFile);
            message(-1, '写入配置文件 ' . $cfgFile . ' 失败：请确认该文件对运行 PHP 的用户（如 www）可写。');
        }
        clearstatcache(TRUE, $cfgFile);
        function_exists('opcache_invalidate') && @opcache_invalidate($cfgFile, TRUE);
        $lockWritePath = nncms_runtime_path_w('install.lock');
        if (FALSE === @file_put_contents($lockWritePath, 'install_time:' . date('Y-m-d H:i:s'), LOCK_EX)) {
            @unlink($cfgFile);
            message(-1, '无法写入 install.lock（' . $lockWritePath . '）：已回滚 config.php 避免重定向死循环，请确认 data/ 或 core/config/ 可写后重新提交安装。');
        }
        function_exists('ensure_dir_deny_htaccess') && ensure_dir_deny_htaccess(dirname($lockWritePath));
        foreach (array(APP_PATH . 'runtime/install_token.php', APP_PATH . 'runtime/install_token.txt', APP_PATH . 'runtime/.install_csrf_key.php', install_csrf_fallback_path()) as $tokFile) {
            is_file($tokFile) and @unlink($tokFile);
        }
        // 独立安装完成页（成功走专用完成页，风格与安装向导一致；失败仍走 message.html）
        include INSTALL_PATH . 'html/done.html';
        exit;
    }
}
/**
 * 安装向导「环境检测」页的数据装配（三个参数全部按引用回填，函数本身无返回值）。
 *
 *  · $env：系统/PHP 版本检查项，每项 {name,must,current,need,status}；status 由 version_compare
 *    对 PHP 下限（NNCMS_PHP_MIN，现 8.0）取值，os 项恒 status=1（仅展示 Unix-like 建议，不做实际阻断）。
 *  · $funclist：扩展/函数依赖清单 [{name,tip,msg,ok,must}]，来自 install_ext_list()：
 *    must=TRUE（pdo/pdo_mysql/mbstring/ctype/tokenizer/iconv/json/openssl/filter）缺失时 chenk.html
 *    置 $succeed=0 阻断下一步；其余（curl/gd/zip/fileinfo/glob/zlib）只提示不阻断。
 *  · $write：可写目录检测（来自 install_writable_dirs()：runtime/log、runtime/cache、upload、plugins、
 *    template、core/config 六项；core/ 本身不再要求可写，第 2 轮 U-2）。目录不存在时
 *    先 @mkdir(0755, recursive) 再判 xn_is_writable()；检测用 APP_PATH 绝对路径（原相对 CWD 写法在
 *    HTTP 下工作目录不可控会全部误报不可写，已修）。
 *
 * 仅在安装向导（install.lock 不存在时才可达）里被调用，不作为运行时 API。
 *
 * @param array $env      按引用回填：环境检查项表
 * @param array $write    按引用回填：目录标签 => 是否可写（bool）
 * @param array $funclist 按引用回填：扩展/函数依赖清单
 * @return void
 */
function get_env(&$env, &$write, &$funclist)
{
    $env['os']['name'] = lang('os');
    $env['os']['must'] = TRUE;
    $env['os']['current'] = PHP_OS;
    $env['os']['need'] = lang('unix_like');
    $env['os']['status'] = 1; 
    $env['php_version']['name'] = lang('php_version');
    $env['php_version']['must'] = TRUE;
    $env['php_version']['current'] = PHP_VERSION;
    $env['php_version']['need'] = NNCMS_PHP_MIN;
    $env['php_version']['status'] = version_compare(PHP_VERSION, NNCMS_PHP_MIN) >= 0;
    // 核心文件完整性（NNCMS_CORE_FILES_CHECK）：引导链直接引用的类文件缺一即全站 500。
    // 典型诱因是主机安全软件把含高危函数名黑名单的文件（TemplateService.php 等）误判隔离，
    // 或上传不完整；在安装前拦下并点名缺失文件，避免「安装完成后首页/后台 HTTP 500」。
    $coreMissing = install_missing_core_files();
    $env['core_files']['name'] = '核心文件完整性';
    $env['core_files']['must'] = TRUE;
    $env['core_files']['current'] = $coreMissing ? '缺失：' . implode('、', $coreMissing) . '（可能被主机安全软件隔离或上传不完整，请重新上传并加白名单）' : '完整';
    $env['core_files']['need'] = '完整';
    $env['core_files']['status'] = $coreMissing ? 0 : 1;
    // 函数/扩展依赖检查：清单见 install_ext_list()；must=TRUE 缺失时阻断安装（succeed=0），其余仅提示
    $funclist = install_ext_list();
    $writedir = install_writable_dirs();
    $write = array();
    foreach ($writedir as $label => $dir) {
        // 修正：原实现用相对 CWD 路径 './../xxx'，HTTP 下工作目录不可控导致
        // 全部误报不可写；改为 APP_PATH 绝对路径检测。目录不存在时自动创建（安装运行
        // 本来就依赖这些目录，父目录可写即视为可写）。
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, TRUE);
        }
        $write[$label] = xn_is_writable($dir);
    }
}
/**
 * 安装期扩展依赖清单（依据代码实际用法核对）：
 *  - 必需（缺失会在安装后前台/后台直接 fatal）：pdo + pdo_mysql（数据库）、mbstring（mb_* 无兜底，
 *    前台路由/登录限流/校验函数都用）、ctype（ctype_digit 用于登录态与路由校验）、tokenizer
 *    （模板/插件编译管线与安全闸用 token_get_all，缺失时首页空白、后台 500）、iconv（分词与截断）、
 *    json、openssl（加密与 Cookie，拒绝降级）、filter（filter_var，每个请求解析域名都用）。
 *  - 可选（缺失只影响对应功能）：curl（采集/云端/升级）、gd（缩略图）、zip（模板/插件安装与在线升级）、
 *    fileinfo（上传 MIME 检测，缺失降级为扩展名白名单）、glob 函数、zlib（zlib_encode/zlib_decode）。
 * @return array[] [{name,tip,msg,ok,must}]
 */
function install_ext_list()
{
    $req = '（必需）缺失将导致安装后页面 500 或空白，请在 PHP 设置中安装/启用该扩展后刷新本页';
    return array(
        array('name' => 'pdo',        'tip' => 'function_pdo_not_exists',       'msg' => 'PDO ' . $req,       'ok' => extension_loaded('pdo'),        'must' => TRUE),
        array('name' => 'pdo_mysql',  'tip' => 'function_pdo_mysql_not_exists', 'msg' => 'pdo_mysql ' . $req, 'ok' => extension_loaded('pdo_mysql'),  'must' => TRUE),
        array('name' => 'mbstring',   'tip' => 'function_mb_substr_not_exists', 'msg' => 'mbstring ' . $req,  'ok' => extension_loaded('mbstring'),   'must' => TRUE),
        array('name' => 'ctype',      'tip' => '',                              'msg' => 'ctype ' . $req,     'ok' => extension_loaded('ctype'),      'must' => TRUE),
        array('name' => 'tokenizer',  'tip' => '',                              'msg' => 'tokenizer ' . $req, 'ok' => function_exists('token_get_all'), 'must' => TRUE),
        array('name' => 'iconv',      'tip' => '',                              'msg' => 'iconv ' . $req,     'ok' => function_exists('iconv'),       'must' => TRUE),
        array('name' => 'json',       'tip' => '',                              'msg' => 'json ' . $req,      'ok' => function_exists('json_encode'), 'must' => TRUE),
        array('name' => 'openssl',    'tip' => 'function_openssl_not_exists',   'msg' => 'openssl ' . $req,   'ok' => extension_loaded('openssl'),    'must' => TRUE),
        array('name' => 'filter',     'tip' => '',                              'msg' => 'filter ' . $req,    'ok' => function_exists('filter_var'),  'must' => TRUE),
        array('name' => 'dom',        'tip' => '',                              'msg' => '（推荐）dom 未安装：文章富文本净化将降级使用内置白名单解析器', 'ok' => class_exists('\DOMDocument'), 'must' => FALSE),
        array('name' => 'curl',       'tip' => 'function_curl_not_exists',      'msg' => '（可选）curl 未安装：采集、云端服务与在线升级不可用', 'ok' => extension_loaded('curl'), 'must' => FALSE),
        array('name' => 'gd',         'tip' => 'function_gd_not_exists',        'msg' => '（可选）gd 未安装：图片缩略功能不可用', 'ok' => extension_loaded('gd'), 'must' => FALSE),
        array('name' => 'zip',        'tip' => 'function_zip_not_exists',       'msg' => '（可选）zip 未安装：模板/插件下载安装与在线升级不可用', 'ok' => class_exists('ZipArchive'), 'must' => FALSE),
        array('name' => 'fileinfo',   'tip' => 'function_fileinfo_not_exists',  'msg' => '（可选）fileinfo 未安装：上传文件改用扩展名白名单校验', 'ok' => function_exists('finfo_open'), 'must' => FALSE),
        array('name' => 'glob',       'tip' => 'function_glob_not_exists',      'msg' => '（可选）glob 函数被禁用：部分目录扫描功能不可用（php.ini 的 disable_functions 中去掉 glob）', 'ok' => function_exists('glob'), 'must' => FALSE),
        array('name' => 'zlib',       'tip' => 'function_gzcompress_not_exists','msg' => '（可选）zlib 不可用：页缓存压缩不可用（自动退回不压缩）', 'ok' => function_exists('zlib_encode') && function_exists('zlib_decode'), 'must' => FALSE),
    );
}

/**
 * 安装与运行必须可写的目录（标签 => 绝对路径）。core/config/ 要写 config.php、database.php、domain.php 与 install.lock；
 * core/ 其余部分应保持只读（第 2 轮 U-2：安装锁已从 core/install.lock 迁到 core/config/install.lock）。
 * @return array
 */
function install_writable_dirs()
{
    return array(
        '../runtime/log/'   => APP_PATH . 'runtime/log/',
        '../runtime/cache/' => APP_PATH . 'runtime/cache/',
        '../upload/'        => APP_PATH . 'upload/',
        '../plugins/'       => APP_PATH . 'plugins/',
        '../template/'      => APP_PATH . 'template/',
        '../data/'          => APP_PATH . 'data/',
    );
}

/**
 * 核心文件完整性：引导链直接引用的类文件与模板安全规则数据，缺一即全站 500 或模板全部被拒。
 * 典型诱因是主机安全软件误判隔离或上传不完整。
 * @return string[] 缺失（或为空）的相对路径
 */
function install_missing_core_files()
{
    $coreFiles = array(
        'core/app/Service/System/TemplateService.php',
        'core/app/Service/System/LexicalSafetyService.php',
        'core/app/Service/System/AddonService.php',
        'core/app/Service/System/MiddlewarePipelineService.php',
        'core/app/Service/System/TaskQueueService.php',
        'core/app/Service/System/CloudOpsService.php',
        'core/app/Service/Account/SessionService.php',
        'core/app/Service/Collection/ApiExecutionService.php',
        'core/app/Service/Front/RouteMetaService.php',
        'core/app/Service/Front/TypeService.php',
        // 入口引导链与模型层：index.inc.php 合并加载 core/model/*.php，任一被清空/隔离即全站 fatal
        // （用户实测：core/model/view.php 含安全注释样例被杀毒清空 ⇒ Call to undefined function _file()）
        'index.inc.php',
        'core/core.php',
        'core/func/misc.php',
        'core/func/file.php',
        'core/model/addons.php',
    );
    foreach (array('runtime', 'kv', 'config_runtime', 'user', 'session', 'cate', 'vod', 'art', 'tag', 'like',
                   'favorites', 'link', 'view', 'ad', 'api_import_batch', 'block', 'phpanalysis', 'phpanalys', 'top') as $m) {
        $coreFiles[] = 'core/model/' . $m . '.php';
    }
    $missing = array();
    foreach ($coreFiles as $cf) {
        if (!is_file(APP_PATH . $cf) || filesize(APP_PATH . $cf) <= 0) $missing[] = $cf;
    }
    // 关键函数定义抽检：文件在但内容被杀毒「清洗」（截断/挖空）时 filesize>0 也会漏判
    $mustDefine = array(
        'core/model/view.php' => array('_file', 'view_load'),
        'core/model/kv.php' => array('kv_get'),
        'core/model/runtime.php' => array('runtime_init'),
        'core/model/addons.php' => array('_include'),
    );
    foreach ($mustDefine as $cf => $fns) {
        if (in_array($cf, $missing, TRUE)) continue;
        $code = (string)@file_get_contents(APP_PATH . $cf);
        foreach ($fns as $fn) {
            if (!preg_match('#\bfunction\s+' . preg_quote($fn, '#') . '\s*\(#i', $code)) {
                $missing[] = $cf . '（内容不完整，缺 ' . $fn . '()）';
                break;
            }
        }
    }
    return $missing;
}

/**
 * 写库前的环境前置检查（数据库步骤 GET/POST 共用，防止跳过环境检测页直达）。
 * @return string 空串=通过；否则为给站长看的错误说明
 */
function install_precheck_error()
{
    $missingExt = array();
    foreach (install_ext_list() as $e) {
        if ($e['must'] && !$e['ok']) $missingExt[] = $e['name'];
    }
    if ($missingExt) {
        return '缺少必需的 PHP 扩展：' . implode('、', $missingExt) . '。请在主机面板的 PHP 设置中安装/启用后重试（缺失会导致安装后页面 500 或空白）。';
    }
    $bad = array();
    foreach (install_writable_dirs() as $label => $dir) {
        is_dir($dir) or @mkdir($dir, 0755, TRUE);
        if (!is_dir($dir) || !xn_is_writable($dir)) $bad[] = substr($label, 3);
    }
    if ($bad) {
        return '以下目录不可写：' . implode('、', $bad) . '。请把站点目录的属主改为运行 PHP 的用户（如 www），或授予写权限后重试。';
    }
    $core = install_missing_core_files();
    if ($core) {
        return '核心文件缺失：' . implode('、', $core) . '。可能被主机安全软件隔离或上传不完整，请重新上传并加入白名单后重试。';
    }
    return '';
}

/**
 * 执行安装 SQL 文件（建表 + 初始数据），安装器专用。
 *
 * 三步文本替换后逐条 db_exec：① 统一换行（;\r\n → ;\n，随后按 ;\n 切句）；② 把 install.sql 里
 * 固定的 `niuniucms_` 前缀换成用户填写的 $tablepre；③ 把 ENGINE=MyISAM / ENGINE=InnoDB 一律改写成
 * 选定的引擎。$engine 走 myisam/innodb 白名单，非法或缺失值**回退 innodb**（产品基线是全库 InnoDB；
 * MyISAM 仍可显式选，但默认安装出的站不落在 MyISAM 上）。
 *
 * ⚠ 这里是全库少有的「直接执行拼好的 SQL」的地方（非 QueryBuilder 路径）：SQL 文本来自仓库内的
 * install.sql，注入面只在表前缀标识符上，而调用方在进入本函数前已用 _db_is_valid_ident() 校验过
 * $tablepre（仅字母数字下划线、字母/下划线开头），新代码不要照抄这个写法。
 * 任一语句失败即 message(-1, ...) 终止安装（带上 sql 片段与 $errno/$errstr 全局变量），不做续跑。
 *
 * @param string $tablepre 表前缀（须已通过标识符校验）
 * @param string $sqlfile  install.sql 的绝对路径
 * @param string $engine   目标存储引擎，白名单 myisam/innodb，其余归一为 innodb
 * @return void
 */
function install_sql_file($tablepre, $sqlfile, $engine = 'innodb', $cfgFileOnFail = '')
{
    global $errno, $errstr;
    // 引擎白名单（表单 radio 值 myisam/innodb），替换 install.sql 内的 ENGINE=。
    // 修正：非法/缺失值时原回退 'myisam'（向导默认值也是 myisam），
    // 与产品基线（全库 InnoDB、事务、3072B 索引上限）矛盾；现回退 InnoDB（MyISAM 仍可显式选）。
    if (!in_array(strtolower((string)$engine), array('myisam', 'innodb'), TRUE)) {
        $engine = 'innodb';
    }
    $engine = strtoupper($engine);
    $s = file_get_contents($sqlfile);
    $s = str_replace(";\r\n", ";\n", $s);
    $s = str_replace("`niuniucms_", "`$tablepre", $s);
    $s = str_replace('ENGINE=MyISAM', 'ENGINE=' . $engine, $s);
    $s = str_replace('ENGINE=InnoDB', 'ENGINE=' . $engine, $s);
    if ('MYISAM' === $engine) {
        // MyISAM 单个索引上限 1000 B，utf8mb4 的 varchar(255) 完整索引 1020 B 会报 1071，影片名索引改回前缀
        $s = str_replace('KEY `idx_name` (`name`)', 'KEY `idx_name` (`name`(191))', $s);
    }
    $arr = explode(";\n", $s);
    foreach ($arr as $sql) {
        $sql = trim($sql);
        if (empty($sql)) continue;
        if (FALSE === db_exec($sql)) {
            if ($cfgFileOnFail !== '' && is_file($cfgFileOnFail)) @unlink($cfgFileOnFail);
            if (function_exists('xn_log')) {
                xn_log('install_sql_file failed errno=' . $errno . ' errstr=' . $errstr . ' sql=' . substr($sql, 0, 200), 'install_error');
            }
            message(-1, '初始化数据表失败（详细原因已记录到 runtime/log/），请检查数据库权限与版本后重试。');
        }
    }
}

/**
 * 安装器数据库名校验：允许数字开头，但仍只接受字母/数字/下划线。
 * 口径与表前缀分开：表前缀继续走 _db_is_valid_ident()（首字符须字母/下划线），
 * 数据库名则放宽以兼容诸如 38_123_cms 这类主机商默认命名。
 *
 * @param mixed $name 用户提交的数据库名
 * @return bool
 */
function _db_is_valid_database_name($name): bool
{
    return is_string($name) && (bool)preg_match('#^[A-Za-z0-9_]+$#D', $name);
}

/** 判断 IP 是否为本机回环或私网地址 */
function install_ip_is_private(string $addr): bool
{
    $norm = function_exists('ip_strip_optional_port') ? ip_strip_optional_port($addr) : trim($addr);
    if ($norm === '' || false === filter_var($norm, FILTER_VALIDATE_IP)) return false;
    if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $norm, $m)) {
        $norm = $m[1];
    }
    return function_exists('ip_in_cidr_list') && ip_in_cidr_list($norm, array(
        '127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '169.254.0.0/16',
        '::1/128', 'fc00::/7', 'fe80::/10',
    ));
}

/** 判断当前安装请求是否来自本机/局域网（任何反代转发头出现公网或异常不可解析地址一律 fail-closed 按公网处理） */
function install_is_local_request(): bool
{
    $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if (!install_ip_is_private($remote)) {
        return false;
    }
    foreach (array('HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_X_CLIENT_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR') as $hdr) {
        if (empty($_SERVER[$hdr]) || !is_string($_SERVER[$hdr])) continue;
        foreach (explode(',', $_SERVER[$hdr]) as $part) {
            $trimmed = trim($part);
            if ($trimmed === '') continue;
            $cand = function_exists('ip_strip_optional_port') ? ip_strip_optional_port($trimmed) : $trimmed;
            if ($cand === '' || !install_ip_is_private($cand)) {
                return false;
            }
        }
    }
    if (!empty($_SERVER['HTTP_FORWARDED']) && is_string($_SERVER['HTTP_FORWARDED'])) {
        if (!preg_match_all('/(?:^|[;,\s])for\s*=\s*("[^"]+"|[^\s;,]+)/i', $_SERVER['HTTP_FORWARDED'], $fm) || empty($fm[1])) {
            return false;
        }
        foreach ($fm[1] as $rawFor) {
            $cand = function_exists('ip_strip_optional_port') ? ip_strip_optional_port($rawFor) : trim($rawFor, "\"' ");
            if ($cand === '' || !install_ip_is_private($cand)) {
                return false;
            }
        }
    }
    return true;
}

/** 校验目录为本用户独享的非软链私有目录（防共享主机 /tmp 预创建或软链劫持） */
function install_csrf_dir_is_private(string $dir): bool
{
    if (!is_dir($dir) || is_link($dir)) return false;
    if (DIRECTORY_SEPARATOR === '\\') return true;
    $st = @lstat($dir);
    if (!is_array($st)) return false;
    if (function_exists('posix_geteuid') && (int)$st['uid'] !== posix_geteuid()) return false;
    if (((int)$st['mode'] & 0077) !== 0) return false;
    return true;
}

/** 临时目录兜底路径（仅在 runtime/ 尚不可写时于当前用户独享 0700 子目录存放安装期随机 CSRF 密钥，安装完成即删） */
function install_csrf_fallback_path(): string
{
    $uidTag = function_exists('posix_geteuid') ? (string)posix_geteuid() : '0';
    $tag = substr(hash('sha256', 'nncms_install_csrf|' . APP_PATH . '|' . $uidTag), 0, 16);
    $dir = rtrim(sys_get_temp_dir(), '/\\') . '/nncms_install_' . $uidTag . '_' . $tag;
    return $dir . '/.install_csrf_key.php';
}

/** 安全读取非软链 CSRF 密钥文件（若为符号链接或属主异常直接忽略） */
function install_csrf_read_secret_file(string $path): string
{
    if (is_link($path) || !is_file($path)) return '';
    if (DIRECTORY_SEPARATOR !== '\\') {
        $st = @lstat($path);
        if (!is_array($st)) return '';
        if (function_exists('posix_geteuid') && (int)$st['uid'] !== posix_geteuid()) return '';
    }
    $raw = (string)@file_get_contents($path);
    $existing = trim((string)preg_replace('/^<\?php\b.*?\?>\s*/is', '', $raw));
    return preg_match('/^[a-f0-9]{64}$/iD', $existing) ? strtolower($existing) : '';
}

/** 原子写入 CSRF 密钥文件（不跟随软链、先 0600 临时文件再 rename） */
function install_csrf_write_secret_file(string $path, string $payload): bool
{
    if (is_link($path)) return false;
    $dir = dirname($path);
    if (is_link($dir)) return false;
    $tmp = $dir . '/.install_csrf_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.tmp';
    $fp = @fopen($tmp, 'xb');
    if (!is_resource($fp)) return false;
    @chmod($tmp, 0600);
    $ok = (fwrite($fp, $payload) === strlen($payload));
    fclose($fp);
    if (!$ok) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    @chmod($path, 0600);
    return true;
}

/** 读取或生成安装期随机 32 字节 CSRF 签名密钥（跨请求稳定，不依赖可预测路径/主机名，安装完成即删） */
function install_csrf_secret(): string
{
    $runtimePath = APP_PATH . 'runtime/.install_csrf_key.php';
    $existing = install_csrf_read_secret_file($runtimePath);
    if ($existing !== '') return $existing;

    // 若上一请求因 runtime/ 尚不可写已落盘在私有兜底目录，优先复用并迁移到 runtime/，避免修改权限后首次提交 CSRF 失配
    $fallbackPath = install_csrf_fallback_path();
    $fallbackDir = dirname($fallbackPath);
    $runtimeDir = dirname($runtimePath);
    if (!is_dir($runtimeDir)) @mkdir($runtimeDir, 0755, TRUE);
    $runtimeWritable = is_dir($runtimeDir) && !is_link($runtimeDir) && is_writable($runtimeDir);

    if (install_csrf_dir_is_private($fallbackDir)) {
        $existingTmp = install_csrf_read_secret_file($fallbackPath);
        if ($existingTmp !== '') {
            if ($runtimeWritable) {
                install_csrf_write_secret_file($runtimePath, "<?php exit('Access Denied'); ?>\n" . $existingTmp . "\n");
            }
            return $existingTmp;
        }
    }

    $secret = bin2hex(random_bytes(32));
    $payload = "<?php exit('Access Denied'); ?>\n" . $secret . "\n";
    if ($runtimeWritable && install_csrf_write_secret_file($runtimePath, $payload)) {
        return $secret;
    }

    if (!is_dir($fallbackDir)) {
        @mkdir($fallbackDir, 0700, TRUE);
        @chmod($fallbackDir, 0700);
    }
    if (install_csrf_dir_is_private($fallbackDir)) {
        install_csrf_write_secret_file($fallbackPath, $payload);
    }
    return $secret;
}

/** 生成安装表单无状态 CSRF 令牌（绑定随机安装密钥与 UTC 日期，免除未配置 PHP 会话环境的 Cookie 依赖） */
function install_csrf_token(string $authKey, int $dayOffset = 0): string
{
    $day = gmdate('Y-m-d', time() + ($dayOffset * 86400));
    return substr(hash_hmac('sha256', 'nncms_install_csrf|' . $day, $authKey), 0, 32);
}

/** 校验安装表单 CSRF 令牌（兼容跨 UTC 零点前后的当日与前一日窗口） */
function install_verify_csrf(string $submitted, string $authKey): bool
{
    if ($submitted === '' || $authKey === '') return false;
    return hash_equals(install_csrf_token($authKey, 0), $submitted)
        || hash_equals(install_csrf_token($authKey, -1), $submitted);
}

/** 阻断浏览器跨站自动提交安装请求（Sec-Fetch-Site: cross-site 与异源 Origin） */
function install_assert_same_origin(): void
{
    $secSite = strtolower(trim((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')));
    if ($secSite === 'cross-site') {
        http_response_code(403);
        message(-1, '拒绝跨站安装请求（Sec-Fetch-Site），请直接在浏览器打开本站安装页面提交。');
    }
    if (!empty($_SERVER['HTTP_ORIGIN']) && is_string($_SERVER['HTTP_ORIGIN'])) {
        $origin = trim($_SERVER['HTTP_ORIGIN']);
        if (strtolower($origin) === 'null') {
            http_response_code(403);
            message(-1, '拒绝匿名来源（Origin: null）跨站安装请求。');
        }
        $op = @parse_url($origin);
        $oScheme = is_array($op) && !empty($op['scheme']) ? strtolower((string)$op['scheme']) : '';
        $oHost = is_array($op) && !empty($op['host']) ? strtolower((string)$op['host']) : '';
        if (!in_array($oScheme, array('http', 'https'), true) || $oHost === '') {
            http_response_code(403);
            message(-1, '拒绝跨站安装请求（Origin 格式不合法）。');
        }
        if (str_contains($oHost, ':') && $oHost[0] !== '[') {
            $oHost = '[' . $oHost . ']';
        }
        $oHasExplicitPort = is_array($op) && !empty($op['port']);
        $oPort = $oHasExplicitPort ? (int)$op['port'] : ($oScheme === 'https' ? 443 : 80);

        $reqRaw = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
        $reqHostOnly = '';
        $reqPortExplicit = 0;
        if (preg_match('/^(\[[0-9a-f:]+\])(?::(\d+))?$/', $reqRaw, $rm)) {
            $reqHostOnly = $rm[1];
            $reqPortExplicit = isset($rm[2]) && $rm[2] !== '' ? (int)$rm[2] : 0;
        } elseif (preg_match('/^([^:]+)(?::(\d+))?$/', $reqRaw, $rm)) {
            $reqHostOnly = $rm[1];
            $reqPortExplicit = isset($rm[2]) && $rm[2] !== '' ? (int)$rm[2] : 0;
        }
        $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
            || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
        $reqPort = $reqPortExplicit > 0 ? $reqPortExplicit : ($isHttps ? 443 : 80);
        // 主机名必须完全一致；若任一侧带显式端口（或非 CDN HTTPS->HTTP 代理回源默认端口），有效端口也必须严格一致
        $portMatches = ($oPort === $reqPort) || (!$oHasExplicitPort && $reqPortExplicit === 0 && in_array($oPort, array(80, 443), true));
        if ($reqHostOnly === '' || $oHost !== $reqHostOnly || !$portMatches) {
            http_response_code(403);
            message(-1, '拒绝跨站安装请求（Origin 与当前站点不一致）。');
        }
    }
}

/** 是否必须校验一次性安装令牌（显式配置 NNCMS_INSTALL_TOKEN 或公网访问时开启） */
function install_token_required(): bool
{
    if (trim((string)getenv('NNCMS_INSTALL_TOKEN')) !== '') {
        return true;
    }
    return !install_is_local_request();
}

/**
 * 读取或生成一次性安装令牌（优先环境变量 NNCMS_INSTALL_TOKEN，否则读写带 PHP 退出哨兵的 runtime/install_token.php）。
 * 即使 Nginx/Caddy/IIS 尚未配置 runtime/ 目录禁止规则，HTTP 直访 .php 也会被 PHP-FPM 执行 exit() 输出空体，杜绝明文泄漏。
 */
function install_ensure_token(): string
{
    $envTok = trim((string)getenv('NNCMS_INSTALL_TOKEN'));
    if ($envTok !== '') {
        return $envTok;
    }
    $path = APP_PATH . 'runtime/install_token.php';
    if (is_file($path)) {
        $raw = (string)@file_get_contents($path);
        $existing = trim((string)preg_replace('/^<\?php\b.*?\?>\s*/is', '', $raw));
        if (preg_match('/^[A-Za-z0-9_-]{16,128}$/', $existing)) {
            return $existing;
        }
    }
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, TRUE);
    }
    function_exists('ensure_dir_deny_htaccess') && ensure_dir_deny_htaccess($dir);
    $token = bin2hex(random_bytes(16));
    $payload = "<?php exit('Access Denied'); ?>\n" . $token . "\n";
    if (false === @file_put_contents($path, $payload, LOCK_EX)) {
        return '';
    }
    @chmod($path, 0600);
    // 清理旧版明文遗留文件（若存在）
    $legacyTxt = APP_PATH . 'runtime/install_token.txt';
    is_file($legacyTxt) and @unlink($legacyTxt);
    return $token;
}

/** 脱敏数据库连接错误：原始 $errno/$errstr 仅记入 runtime/log/，前端不泄露内网端口探测差异 */
function install_db_error_message($errno, $errstr, string $host, int $port): string
{
    if (function_exists('xn_log')) {
        xn_log('install db connect failed host=' . $host . ':' . $port . ' errno=' . (string)$errno . ' errstr=' . (string)$errstr, 'install_error');
    }
    $code = intval($errno);
    if ($code === 1045) {
        return '数据库连接失败：账号或密码错误，或当前来源无权登录（详细原因已记录到 runtime/log/）。';
    }
    if ($code === 1044) {
        return '数据库连接失败：当前账号缺少建库或访问权限，请在面板中先创建数据库并授权（详细原因已记录到 runtime/log/）。';
    }
    return '数据库连接失败：请检查数据库地址、端口及服务状态后重试（详细原因已记录到 runtime/log/）。';
}
