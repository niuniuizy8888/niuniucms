<?php
namespace App\Service\System;

/**
 * 通用限流服务（固定窗口计数，APCu 原子通道优先）
 * 场景化固定窗口计数。
 * 安全修复：原 cache_get → ++ → cache_set 为「读-改-写」三步，并发请求可在窗口内
 * 互相覆盖计数实现限流穿透（爆破场景实测可放大并发绕过）。现优先 APCu 原子计数（单机共享内存、
 * 天然原子），未启用 APCu 时退到本地 flock 文件计数；两者都不可用时保留原缓存路径兜底。
 * 说明：计数为「每 Web 节点」粒度（爆破防护的正确粒度）；跨节点共享计数在接入 Redis 后可替换。
 */
class ThrottleService
{
    /**
     * 计数存不下来时必须拒绝的场景：存不住的计数永远是第 1 次，放行就等于可以无限次试密码、试令牌或批量注册。
     * 其余场景仍按第 1 次放行，不因存储故障让整站打不开。
     */
    private const FAIL_CLOSED_SCENES = array('install_token', 'login', 'passwd_change', 'register', 'user_create', 'admin_login');

    /**
     * 本地计数文件目录可注入（默认 APP_PATH/runtime/throttle，写不了时退到系统临时目录；
     * 单测以独立临时目录注入，保持进程内 hermetic——文件计数天然跨进程持久，测试不能共享）
     */
    public static $storeDir = null;
    /**
     * 计数并判断是否允许继续
     * @param string $scene 场景名（login/register/upload/...）
     * @param string $key 限流键（IP/UID/邮箱等）
     * @param int $maxAttempts 窗口内最大次数
     * @param int $window 窗口秒数
     * @return bool true=放行 false=超限，或安全场景的计数无处可存
     */
    public static function check(string $scene, string $key, int $maxAttempts = 5, int $window = 300): bool
    {
        $count = self::hit($scene, $key, $window);
        if ($count === null) {
            if (in_array($scene, self::FAIL_CLOSED_SCENES, true)) {
                // 用户只会看到「过于频繁」，真正的原因只有这里能查到
                function_exists('xn_log') and xn_log('throttle counter for "' . $scene . '" cannot be stored, request refused: make runtime/throttle writable', 'throttle_error');
                return false;
            }
            $count = 1;
        }
        return $count <= $maxAttempts;
    }

    /**
     * 窗口内计数加一并返回加一后的次数（APCu 与文件两条通道都是原子的，并发调用不会互相覆盖）
     * @return int|null null=没有任何地方能存下这次计数
     */
    public static function hit(string $scene, string $key, int $window): ?int
    {
        $rateKey = 'throttle_' . $scene . '_' . md5($key);
        $now = intval(_SERVER('time')) ?: time();
        return self::countAtomicApcu($rateKey, $window)
            ?? self::countAtomicFile($rateKey, $window, $now)
            ?? self::countFallbackCache($rateKey, $window, $now);
    }

    /**
     * 只读探查当前窗口是否仍未触顶（不递增计数；用于登录前判断失败计数是否已满，只在真正验密失败时才调 check() 累加）。
     * @return bool true=尚未触顶（当前已累计次数 < $maxAttempts）；false=已达或超过上限
     */
    public static function peek(string $scene, string $key, int $maxAttempts = 5, int $window = 300): bool
    {
        $rateKey = 'throttle_' . $scene . '_' . md5((string)$key);
        $now = intval(_SERVER('time')) ?: time();

        if (function_exists('apcu_fetch')) {
            $ok = false;
            $val = apcu_fetch($rateKey, $ok);
            if ($ok && is_int($val)) {
                return $val < $maxAttempts;
            }
        }
        // 目录是否可写会变，计数可能落在任何一个候选位置：任意一处触顶即为触顶
        foreach (self::storeDirs() as $dir => $public) {
            if ($public && !self::isPrivateDir($dir)) continue;
            $file = self::countFile($dir, $rateKey, $window);
            if (@is_file($file) && self::activeCount(self::decode((string)@file_get_contents($file)), $window, $now) >= $maxAttempts) {
                return false;
            }
        }
        return !function_exists('cache_get') || self::activeCount(cache_get($rateKey), $window, $now) < $maxAttempts;
    }

    /**
     * APCu 原子计数：add(0) 建窗 + inc(+1) 递增
     * 判定原则：仅当本进程内首次调用成功读写才启用 APCu 通道；任何 False 立即永久回退文件层
     * （避免「键不存在被当作放行」造成限流静默失效，如 apc.enabled=0/CLI 未启用场景）
     * @return int|null null 表示需走文件层
     */
    private static function countAtomicApcu(string $rateKey, int $window)
    {
        static $apcuUsable = null;
        if ($apcuUsable === false) {
            return null;
        }
        if (!function_exists('apcu_add') || !function_exists('apcu_inc')) {
            $apcuUsable = false;
            return null;
        }
        $ok = false;
        apcu_add($rateKey, 0, $window); // 建窗口（已存在则失败，不影响后续递增）
        $count = apcu_inc($rateKey, 1, $ok, $window);
        if ($ok === false || $count === false || !is_int($count)) {
            if ($apcuUsable === null) {
                $apcuUsable = false; // 首次即不可用：本机回退文件层
            }
            return null; // 运行中偶发失败（恰过期等）：本请求走文件层，不推翻已确认可用的判断
        }
        $apcuUsable = true;
        return intval($count);
    }

    /**
     * 本地文件 + flock 原子计数（APCu 不可用时的单机方案）
     * @return int|null null 表示没有可用的计数文件（交给缓存兜底）
     */
    private static function countAtomicFile(string $rateKey, int $window, int $now): ?int
    {
        foreach (self::storeDirs() as $dir => $public) {
            @is_dir($dir) || @mkdir($dir, $public ? 0700 : 0750, !$public);
            if ($public && !self::isPrivateDir($dir)) continue;
            $count = self::countInFile(self::countFile($dir, $rateKey, $window), $window, $now);
            if ($count === null) continue;
            // 概率清理过期计数文件（1% 概率，每次最多扫描 200 个），防 *.cnt 长期堆积耗尽 inode
            if (mt_rand(1, 100) === 1) {
                self::gcCountFiles($dir, $now);
            }
            return $count;
        }
        return null;
    }

    /**
     * 计数文件目录，按顺序使用第一个可写的：runtime/throttle，其次是系统临时目录里本站专用的子目录
     * @return array 目录 => 上级是否为人人可写的公共目录
     */
    private static function storeDirs(): array
    {
        if (self::$storeDir !== null) return array((string)self::$storeDir => false);
        $appPath = defined('APP_PATH') ? APP_PATH : dirname(__DIR__, 4) . '/';
        $private = 'nncms_throttle_' . substr(hash('sha256', defined('APP_PATH') ? APP_PATH : __DIR__), 0, 12);
        return array($appPath . 'runtime/throttle' => false, rtrim(sys_get_temp_dir(), '/\\') . '/' . $private => true);
    }

    /**
     * 公共临时目录里谁都能抢先放好同名目录或符号链接，借此改写计数，甚至让本站清空自己的文件：
     * 只使用本进程用户自己建的、别人写不进去的真实目录。
     */
    private static function isPrivateDir(string $dir): bool
    {
        if (DIRECTORY_SEPARATOR === '\\') return @is_dir($dir); // Windows 没有可比对的属主与权限位
        $stat = @lstat($dir);
        if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0040000 || ($stat['mode'] & 0022) !== 0) return false;
        if (function_exists('posix_geteuid')) return $stat['uid'] === posix_geteuid();
        $own = @tmpfile(); // 没有 posix 扩展：新建文件的属主就是本进程用户
        return $own !== false && fstat($own)['uid'] === $stat['uid'];
    }

    private static function countFile(string $dir, string $rateKey, int $window): string
    {
        return $dir . '/' . md5($rateKey . '|' . $window) . '.cnt'; // 键含窗口参数，防不同调用方读同一文件
    }

    /** @return int|null null=文件打不开、锁不上或写不进去（如磁盘已满） */
    private static function countInFile(string $file, int $window, int $now): ?int
    {
        $fp = @fopen($file, 'c+');
        if (!$fp) return null;
        if (!@flock($fp, LOCK_EX)) {
            fclose($fp);
            return null;
        }
        $state = self::decode((string)fread($fp, 1024));
        $active = self::activeCount($state, $window, $now);
        // 审查轮 U-1（R2 遗留）：窗口仍有效时保留原起点，固定窗口不随每次尝试滑动延长
        // （旧实现每次都写 first=now ⇒ 持续尝试则窗口永不结束，限流形同虚设）。
        $data = serialize(array('count' => $active + 1, 'first' => $active > 0 ? intval($state['first']) : $now));
        // 先覆盖再截到新长度：磁盘写满时原地覆盖多半仍能成功，先清空则会丢掉已有计数
        rewind($fp);
        $stored = @fwrite($fp, $data) === strlen($data) && fflush($fp);
        $stored and @ftruncate($fp, strlen($data));
        @flock($fp, LOCK_UN);
        fclose($fp);
        if (!$stored) return null;
        // 清理按「修改时间超过 1 小时」判断：更长的窗口把修改时间后移，保证窗口内不被删
        if ($window > 3600) @touch($file, $now + $window - 3600);
        return $active + 1;
    }

    /** @return mixed 计数文件内容；空文件或内容损坏为 false */
    private static function decode(string $raw): mixed
    {
        return $raw !== '' ? @unserialize($raw, array('allowed_classes' => false)) : false;
    }

    /** 窗口内已计的次数；没有记录、记录损坏或窗口已过为 0 */
    private static function activeCount($state, int $window, int $now): int
    {
        if (!is_array($state) || !isset($state['first'], $state['count'])) return 0;
        $age = $now - intval($state['first']);
        return $age >= 0 && $age <= $window ? intval($state['count']) : 0;
    }

    private static function gcCountFiles(string $dir, int $now): void
    {
        $files = @glob($dir . '/*.cnt');
        if (!is_array($files) || count($files) < 50) return;
        $checked = 0;
        foreach ($files as $f) {
            if (++$checked > 200) break;
            $mt = @filemtime($f);
            if ($mt !== false && ($now - $mt) > 3600) {
                @unlink($f);
            }
        }
    }

    /**
     * 缓存层兜底（非原子，仅在无本地写能力时使用）
     * @return int|null null=没有写进跨请求的缓存：未启用缓存、驱动写入失败，或只剩当前请求自己的内存层
     */
    private static function countFallbackCache(string $rateKey, int $window, int $now): ?int
    {
        if (!function_exists('cache_get') || !function_exists('cache_set') || !function_exists('cache_shared_get')) {
            return null;
        }
        $state = cache_get($rateKey);
        $active = self::activeCount($state, $window, $now);
        cache_set($rateKey, array('count' => $active + 1, 'first' => $active > 0 ? intval($state['first']) : $now), $window);
        // 多层缓存的内存层总是写入成功，读回共享层才能确认下一个请求也看得到
        return self::activeCount(cache_shared_get($rateKey), $window, $now) > $active ? $active + 1 : null;
    }
}
