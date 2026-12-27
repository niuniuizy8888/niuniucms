<?php
namespace App\Service\System;

/**
 * 系统升级的进度、失败说明、中断识别与升级前环境检查。
 *
 * 真正的升级在 CloudOpsService::updateDown() 与 UpgradeDeployService；这里除了状态文件不写任何东西，
 * 供「系统升级」页和它的 op=status 接口使用。页面上给出的说明都从原因码得来，不读 upgrade_error 日志。
 */
class UpgradeStatusService
{
    /** 升级阶段 => array(进度百分比, 显示文字)；done 与 failed 之外都是进行中 */
    private const STAGES = array(
        'starting' => array(5, '正在准备升级'),
        'downloading' => array(15, '正在下载升级包'),
        'verifying' => array(40, '正在校验并解压升级包'),
        'preflight' => array(55, '正在检查文件权限和磁盘空间'),
        'applying' => array(70, '正在替换程序文件'),
        'migrating' => array(85, '正在执行数据库迁移'),
        'finalizing' => array(95, '正在清理缓存并写入版本号'),
        'done' => array(100, '升级完成'),
        'failed' => array(100, '升级失败'),
    );

    /** 原因码 => array(发生了什么, 怎么处理) */
    private const FAILURES = array(
        'config_unwritable' => array('站点配置文件不存在或不可写，升级没有开始', self::PERMISSION_HINT),
        'zip_ext_missing' => array('PHP 没有启用 zip 扩展，无法解压升级包，升级没有开始', '请安装 PHP 的 zip 扩展并重启 PHP 后重试（宝塔：软件商店 → 对应 PHP 版本 → 安装扩展）。'),
        'sodium_missing' => array('PHP 没有启用 sodium 扩展，无法校验升级包签名，升级没有开始', '请安装 PHP 的 sodium 扩展并重启 PHP 后重试（宝塔：软件商店 → 对应 PHP 版本 → 安装扩展）。'),
        'invalid_url' => array('商店给出的升级包地址不正确，升级没有开始', '请点「立即检查更新」后重试，仍然不行请联系商店。'),
        'host_not_allowed' => array('升级包地址不在商店（cloud_api）的域名下，已拒绝下载', '请核对站点配置里的 cloud_api，或联系商店。'),
        'lock_busy' => array('已有升级正在后台进行', '请等它结束，不要重复点击。'),
        'download_failed' => array('升级包下载失败，站点文件没有改动', '请确认服务器能访问商店，稍后重试。'),
        'sig_missing' => array('升级包没有附带商店签名，已拒绝安装，站点文件没有改动', '请联系商店重新发布升级包。'),
        'sig_invalid' => array('升级包签名校验没有通过（内容可能被改动，或签名已过期），已拒绝安装，站点文件没有改动', '请稍后重试，仍然不行请联系商店。'),
        'version_mismatch' => array('升级包的版本和预期不一致，已拒绝安装，站点文件没有改动', '请点「立即检查更新」后重试。'),
        'already_latest' => array('当前已是最新版本，无需升级', '需要重新覆盖当前版本的程序文件时，请使用「同版本修复安装」。'),
        'min_php_unsupported' => array('新版本需要更高版本的 PHP，升级没有开始，站点文件没有改动', '请先在服务器或面板里切换 PHP 版本，再重新升级。'),
        'zip_invalid' => array('升级包内容不符合要求（文件损坏，或含有不允许的路径），已拒绝安装，站点文件没有改动', '请稍后重试，仍然不行请联系商店。'),
        'migration_confirm_required' => array('这个版本带有数据库迁移脚本，需要确认后才能升级，站点文件没有改动', '请先备份数据库（宝塔：数据库 → 备份），再勾选确认并重新升级。'),
        'preflight_blocked' => array('有文件或目录无法写入，升级没有开始，站点文件没有改动', '请按上面的说明处理后重试。'),
        'disk_insufficient' => array('磁盘空间不足，升级没有开始，站点文件没有改动', '请清理磁盘空间后重试。'),
        'apply_rolled_back' => array('替换文件时出错，已恢复成升级前的文件', self::PERMISSION_HINT),
        'migration_failed' => array('程序文件已更新，但数据库迁移没有完成，版本号没有变', '请处理迁移报错后重新点击升级。'),
        'version_write_failed' => array('程序文件和数据库已更新，但版本号没能写入配置文件', self::PERMISSION_HINT),
        'store_unconfigured' => array('没有配置商店地址（cloud_api），无法在线升级', '请先在站点配置里填写 cloud_api。'),
        'down_path_missing' => array('商店暂时没有可用的升级包', '请稍后再试。'),
    );

    private const PERMISSION_HINT = '请在服务器上执行 chown -R www:www 站点根目录；使用宝塔时，再检查是否开启了「网站防篡改」，升级期间需要先关闭。';

    /** Docker 镜像部署时的说明：页面、环境检查和提交升级时用同一句 */
    public const DOCKER_NOTICE = '当前为 Docker 镜像部署，核心目录只读，请通过重建/拉取新镜像升级';

    /** 可写性检查跳过的目录：运行数据和站长数据，升级包不会写到这些地方 */
    private const SCAN_SKIP = array('runtime/cache', 'runtime/log', 'runtime/session', 'runtime/backup', 'upload', 'data');

    /** 状态文件的默认位置。点文件：清编译缓存和清数据缓存都不会删它 */
    public static function statusFile(string $cachePath): string
    {
        return rtrim('' === $cachePath ? APP_PATH . 'runtime/cache' : $cachePath, '/\\') . '/.cms_upgrade_status.php';
    }

    /**
     * 写状态文件：首行 `<?php exit;?>`，第二行 JSON。先写同目录临时文件再改名，轮询读到的总是完整内容。
     */
    public static function write(string $file, array $status): bool
    {
        // JSON_HEX_TAG：内容里不会出现 `<?`，这个 .php 文件就算被直接访问也只有首行会执行
        $json = json_encode($status, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json) || !is_dir(dirname($file)) || is_link($file)) return false;
        $body = "<?php exit;?>\n" . $json;
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $body) === strlen($body) && @rename($tmp, $file)) return true;
        @unlink($tmp);
        // Windows 上目标正被读取时不能改名覆盖，退回直接写
        return is_file($file) && @file_put_contents($file, $body, LOCK_EX) === strlen($body);
    }

    /** 读状态文件；没有、读不出或内容不对时为空数组 */
    public static function read(string $file): array
    {
        if (!is_file($file) || is_link($file)) return array();
        $parts = explode("\n", (string)@file_get_contents($file), 2);
        $status = json_decode($parts[1] ?? '', true);
        return is_array($status) && is_string($status['stage'] ?? null) && isset(self::STAGES[$status['stage']]) ? $status : array();
    }

    public static function stageText(string $stage): string
    {
        return self::STAGES[$stage][1] ?? '';
    }

    /** 升级锁的候选文件，按优先顺序：缓存目录里的点文件；缓存目录用不了时是系统临时目录里按站点根路径区分的文件 */
    public static function lockFiles(string $cachePath): array
    {
        $files = array();
        if ('' !== $cachePath && is_dir($cachePath)) $files[] = rtrim($cachePath, '/\\') . '/.cms_upgrade.lock';
        $files[] = rtrim(sys_get_temp_dir(), '/\\') . '/nncms_upgrade_' . substr(hash('sha256', (string)(realpath(APP_PATH) ?: APP_PATH)), 0, 16) . '.lock';
        return $files;
    }

    /** 现在有没有升级在跑：试着加一下共享锁，不新建锁文件 */
    public static function running(string $cachePath): bool
    {
        foreach (self::lockFiles($cachePath) as $file) {
            if (is_link($file) || !is_file($file)) continue;
            $fp = @fopen($file, 'rb');
            if (!is_resource($fp)) continue;
            $busy = 0;
            if (flock($fp, LOCK_SH | LOCK_NB, $busy)) flock($fp, LOCK_UN);
            fclose($fp);
            if ($busy) return true;
        }
        return false;
    }

    /**
     * 停在半途的升级留下的备份，从新到旧。调用方须先确认没有升级在跑。
     *
     * 之后又完整部署过一次的不算：那次已经把全部程序文件换成同一版本，再按提示复制旧文件回来反而会弄坏站点。
     *
     * @return array<int, array{id:string,status:string,time:int,path:string}>
     */
    public static function interrupted(string $siteRoot): array
    {
        $all = UpgradeDeployService::transactions(rtrim($siteRoot, '/\\') . '/runtime/backup');
        $committed = 0;
        foreach ($all as $tx) if ('committed' === $tx['status']) $committed = max($committed, $tx['time']);
        $out = array();
        foreach ($all as $tx) {
            if (!in_array($tx['status'], array('applying', 'rollback_partial', 'rollback_failed'), true) || $tx['time'] < $committed) continue;
            $out[] = $tx + array('path' => 'runtime/backup/' . $tx['id'] . '/files/');
        }
        return $out;
    }

    /** 中断后的恢复步骤，每项一步，已带序号（纯文本） */
    public static function recoverySteps(array $interrupted): array
    {
        $paths = array_column($interrupted, 'path');
        if (!$paths) return array();
        return array(
            '1. 后台还能正常使用：重新升级一次，程序会把全部文件重新覆盖一遍。',
            '2. 站点打不开或报错：' . self::restoreHint($paths) . '，恢复成升级前的文件。',
            '3. 站点恢复正常之前不要删除备份目录；确认正常后把它删掉，这条提示就不再出现。',
        );
    }

    /**
     * 用备份恢复旧文件的做法。
     * @param array $paths 备份路径，从新到旧。中断过的升级重来一次时，后一份备份里已经混有新文件，最早那份才全是旧的，所以最后复制它
     */
    public static function restoreHint(array $paths): string
    {
        return count($paths) > 1
            ? '依次把 ' . implode('、', $paths) . ' 里的内容复制回站点根目录（严格按这个顺序，后复制的覆盖先复制的）'
            : '把 ' . implode('', $paths) . ' 里的内容复制回站点根目录';
    }

    /**
     * 升级状态总览，「系统升级」页和 op=status 接口共用。
     *
     * 状态还停在中间阶段、升级锁却没人占用，说明那次升级的进程已经没了（被主机结束、服务器重启等），按失败处理。
     */
    public static function overview(string $cachePath, string $siteRoot): array
    {
        $file = self::statusFile($cachePath);
        $running = self::running($cachePath);
        $status = self::read($file);
        $interrupted = $running ? array() : self::interrupted($siteRoot);
        $stage = (string)($status['stage'] ?? '');
        $halfway = '' !== $stage && 'done' !== $stage && 'failed' !== $stage;
        if (!$running && ($halfway || $interrupted) && self::running($cachePath)) {
            // 查锁之后、读状态之前刚好有升级开始：以它的状态为准
            $running = true;
            $interrupted = array();
            $status = self::read($file);
            $stage = (string)($status['stage'] ?? '');
        }
        $died = !$running && $halfway;
        $message = (string)($status['message'] ?? '');
        if ($died) {
            $after = array(
                'applying' => '可能有一部分程序文件已经替换，请重新升级一次；站点打不开时按恢复步骤处理。',
                'migrating' => '程序文件已经更新，数据库迁移没有完成，请重新点击升级。',
                'finalizing' => '程序文件已经更新，版本号还没有写入，请重新点击升级。',
            );
            $message = '上次升级在「' . self::stageText($stage) . '」时中断了。' . ($after[$stage] ?? '站点文件没有改动，可以直接重新升级。');
        }
        return array(
            'running' => $running,
            'lock' => $running ? 'busy' : 'free',
            'stage' => $died ? 'failed' : $stage,
            'stage_text' => $died ? self::stageText('failed') : self::stageText($stage),
            'percent' => $died ? 100 : (self::STAGES[$stage][0] ?? 0),
            'reason_code' => (string)($status['reason_code'] ?? ''),
            'message' => $message,
            'blocked' => array_values((array)($status['blocked'] ?? array())),
            'target_version' => (string)($status['target_version'] ?? ''),
            'applied_version' => (string)($status['applied_version'] ?? ''),
            'repair' => !empty($status['repair']),
            'started_at' => (int)($status['started_at'] ?? 0),
            'updated_at' => (int)($status['updated_at'] ?? 0),
            'died' => $died,
            'interrupted' => $interrupted,
            'recovery' => self::recoverySteps($interrupted),
        );
    }

    /**
     * 原因码对应的完整说明（多行纯文本）：发生了什么、涉及哪些路径、怎么处理。
     *
     * @param array  $blocked 有问题的相对路径
     * @param string $detail  补充说明，如「HTTP 503」；不能含日志原文、绝对路径或后台入口名
     */
    public static function failureText(string $code, array $blocked = array(), string $detail = ''): string
    {
        list($what, $advice) = self::FAILURES[$code] ?? array('升级没有完成', '详细原因记录在 runtime/log 的 upgrade_error 日志里。');
        // 预检不通过也可能是软链接或同名目录，那种情况改属主没有用
        if ('preflight_blocked' === $code && (!$blocked || preg_grep('/不可写|无法/', $blocked))) $advice = self::PERMISSION_HINT;
        $lines = array($what . ('' === $detail ? '' : '（' . $detail . '）') . '。');
        foreach ($blocked as $path) $lines[] = '· ' . $path;
        $lines[] = $advice;
        return implode("\n", $lines);
    }

    /** 是否 Docker 镜像部署：看镜像在 docker/www.conf 里写明的标记，不靠猜 */
    public static function dockerDeploy(): bool
    {
        return 'docker' === getenv('NNCMS_DEPLOY');
    }

    /**
     * 找出站点代码目录里不能新建文件的目录，判定与真正发布时相同。
     *
     * @return array{dirs:int,blocked:array,complete:bool} complete=false：目录太多，没有查完
     */
    public static function scanDirectories(string $siteRoot, int $limit = 5000): array
    {
        $root = rtrim(str_replace('\\', '/', $siteRoot), '/');
        $blocked = array();
        $dirs = 0;
        $stack = array('');
        while ($stack && $dirs < $limit) {
            $rel = array_pop($stack);
            $dirs++;
            $reason = UpgradeDeployService::directoryBlockReason($root, $rel);
            if ('' !== $reason) $blocked[] = ('' === $rel ? '站点根目录' : $rel . '/') . '（' . $reason . '）';
            if ('' !== $rel && is_link($root . '/' . $rel)) continue;
            foreach ((array)@scandir($root . '/' . $rel) as $name) {
                // 点目录（.git、.well-known 等）和依赖目录不在升级包里
                if (!is_string($name) || '.' === $name[0] || 'vendor' === $name || 'node_modules' === $name) continue;
                $sub = '' === $rel ? $name : $rel . '/' . $name;
                if (!in_array($sub, self::SCAN_SKIP, true) && is_dir($root . '/' . $sub)) $stack[] = $sub;
            }
        }
        sort($blocked);
        return array('dirs' => $dirs, 'blocked' => $blocked, 'complete' => !$stack);
    }

    /**
     * 升级前环境检查。state：pass 通过 / fail 不满足 / unknown 查不到（如实显示，不当作通过）。
     *
     * 这里只给提示，真正拦截的是升级过程自己的预检：不在升级包里的目录（如自建目录）不可写并不影响升级。
     *
     * @param array $info CloudOpsService::updateInfo() 的结果
     * @return array<int, array{key:string,name:string,state:string,detail:string,items:array}>
     */
    public static function environment(array $conf, array $info): array
    {
        $rows = array();
        $add = static function (string $key, string $name, string $state, string $detail, array $items = array()) use (&$rows): void {
            $rows[] = array('key' => $key, 'name' => $name, 'state' => $state, 'detail' => $detail, 'items' => $items);
        };

        $minPhp = (string)($info['cms_min_php'] ?? '') ?: '8.0.0';
        $add('php', 'PHP 版本', version_compare(PHP_VERSION, $minPhp, '>=') ? 'pass' : 'fail', '当前 ' . PHP_VERSION . '，需要 ' . $minPhp . ' 或更高');

        $missing = array();
        if (!function_exists('sodium_crypto_sign_verify_detached')) $missing[] = 'sodium（校验升级包签名）';
        if (!class_exists('ZipArchive')) $missing[] = 'zip（解压升级包）';
        $add('ext', '必要扩展', $missing ? 'fail' : 'pass', $missing ? '缺少 ' . implode('、', $missing) . '，安装后重启 PHP' : 'sodium、zip 已启用');

        $scan = self::scanDirectories(APP_PATH);
        $blocked = array();
        $configFile = \nncms_runtime_path_w('config.php');
        if ('' !== CloudOpsService::upgradeConfigError($configFile)) {
            $blocked[] = (str_starts_with($configFile, APP_PATH) ? substr($configFile, strlen(APP_PATH)) : basename($configFile)) . '（站点配置文件不存在或不可写）';
        }
        foreach (array('runtime/cache', 'runtime/backup') as $dir) {
            if ('' !== ($reason = UpgradeDeployService::directoryBlockReason(APP_PATH, $dir))) $blocked[] = $dir . '/（' . $reason . '）';
        }
        // 名字不合法的入口升级时会跳过，不算写入问题；这里也不写出入口的文件名
        $entry = trim((string)($conf['admin_entry'] ?? ''));
        if (preg_match('#^[A-Za-z0-9_\-]{1,64}\.php$#D', $entry) && '' !== ($reason = UpgradeDeployService::fileBlockReason(APP_PATH, $entry))) $blocked[] = '后台入口文件（' . $reason . '）';
        $blocked = array_merge($blocked, $scan['blocked']);
        $items = array_slice($blocked, 0, 20);
        if (count($blocked) > 20) $items[] = '其余 ' . (count($blocked) - 20) . ' 处略';
        if ($blocked) {
            $detail = '有 ' . count($blocked) . ' 处无法写入。' . (preg_grep('/不可写/', $blocked) ? self::PERMISSION_HINT : '请按括号里的原因处理。') . '不属于本程序的目录（如自建目录）可以忽略。';
        } else {
            $detail = $scan['complete'] ? '已检查 ' . $scan['dirs'] . ' 个目录和关键文件，均可写入' : '目录较多，只检查了前 ' . $scan['dirs'] . ' 个，其余以升级时的检查为准';
        }
        $add('write', '目录与关键文件', $blocked ? 'fail' : ($scan['complete'] ? 'pass' : 'unknown'), $detail, $items);

        $free = UpgradeDeployService::diskFree(APP_PATH);
        $need = max(200 * 1048576, 12 * (int)($info['cms_size'] ?? 0));
        $state = UpgradeDeployService::diskState($free, $need);
        $add('disk', '磁盘空间', $state, 'unknown' === $state ? '未检测：主机不允许查询剩余空间，请自行确认不少于 ' . \humansize($need) : '剩余 ' . \humansize($free) . '，需要 ' . \humansize($need));

        $docker = self::dockerDeploy();
        $add('deploy', '部署方式', $docker ? 'fail' : 'pass', $docker ? self::DOCKER_NOTICE : '可以在网页上升级');
        return $rows;
    }
}
