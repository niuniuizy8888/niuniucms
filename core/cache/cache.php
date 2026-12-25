<?php
/**
 * 缓存入口 — 前向兼容包装
 * 保留原有函数接口，新增 MultiLayerCache 多层缓存支持
 */

// 新缓存组件（始终加载 — 多层缓存配置独立于主 cache.type，需要所有驱动）
include_once __DIR__ . '/CacheInterface.php';
include_once __DIR__ . '/StaticCache.php';
include_once __DIR__ . '/ApcuDriver.php';
include_once __DIR__ . '/YacDriver.php';
include_once __DIR__ . '/RedisDriver.php';
include_once __DIR__ . '/MemcachedDriver.php';
include_once __DIR__ . '/pool/RedisPool.php';
include_once __DIR__ . '/pool/MemcachedPool.php';
// 注：cache_mysql.php（MySQL 持久降级层）**不在此清单**——它由 core.php 的「传统缓存驱动加载」段
// （include CORE_PATH . 'cache/cache_mysql.php'）在 cache.php
// 之后、cache_multi_init() 之前加载（该处注释即「MultiLayerCache MySQL 层依赖 cache_mysql 类」）。
// 排查记录：曾误判此处漏加载并补了一条 include_once，导致与 core.php 的 include
// 撞成「Cannot redeclare class cache_mysql」（任务队列消费路径立即炸）。真正原因是我当时的
// 探针绕过了 core.php 直接 include cache.php，属**观测方式错误**，代码本无缺陷。**请勿再加回。**
include_once __DIR__ . '/MultiLayerCache.php';

/**
 * 单层缓存工厂（原有接口，兼容旧代码）
 */

function cache_new($cacheconf) {
	if ($cacheconf && !empty($cacheconf['enable'])) {
		$type = $cacheconf['type'] ?? 'mysql';
		switch ($type) {
			case 'redis':
				return new RedisDriver(is_array($cacheconf['redis'] ?? null) ? $cacheconf['redis'] : array());
			case 'memcached':
				return new MemcachedDriver(is_array($cacheconf['memcached'] ?? null) ? $cacheconf['memcached'] : array());
			case 'apcu':
				return function_exists('apcu_fetch') ? new ApcuDriver(is_array($cacheconf['apcu'] ?? null) ? $cacheconf['apcu'] : array()) : null;
			case 'pdo_mysql':
			case 'mysql':
				$cfg = is_array($cacheconf['mysql'] ?? null) ? $cacheconf['mysql'] : array();
				// 缓存无独立 db 配置时复用全局连接，避免 db_new 因缺 type 报错
				empty($cfg['db']) && !empty($_SERVER['db']) and $cfg['db'] = $_SERVER['db'];
				return new cache_mysql($cfg);
			case 'yac':
				return extension_loaded('yac') ? new YacDriver(is_array($cacheconf['yac'] ?? null) ? $cacheconf['yac'] : array()) : null;
			default:
				return xn_error(-1, '不支持的 cache type:' . $type);
		}
	}
	return NULL;
}
/** @var MultiLayerCache|null 全局多层缓存实例 */
$g_multi_cache = null;

/**
 * 初始化多层缓存（自动从配置加载）
 */
function cache_multi_init(): ?MultiLayerCache
{
    global $conf;
    try {
        if (empty($conf['cache']['multi']['enable'])) return null;
        $cfg = $conf['cache']['multi'];
        $layers = $cfg['layers'] ?? [];
        if (empty($layers)) return null;
        return new MultiLayerCache($layers);
    } catch (\Throwable $e) {
        xn_log("MultiLayerCache init error: " . $e->getMessage(), 'cache_error');
        return null;
    }
}

/**
 * 获取缓存（保留原接口，自动使用多层缓存）
 */
function _cache_key($k, $c = NULL) {
    $cache = isset($_SERVER['cache']) ? $_SERVER['cache'] : null;
    $c = $c ? $c : $cache;
    if (!$c) return [null, null];
    // 安全审查 U-3：单驱动模式下若驱动是 MySQL，整页缓存键（page_ 前缀，page_content_ 版本令牌除外）不落库
    if ($c instanceof cache_mysql && strncmp((string)$k, 'page_', 5) === 0 && strncmp((string)$k, 'page_content_', 13) !== 0) return [null, null];
    // cache_mysql::prefixed() 内部已统一加 cachepre 并做 32 字节 md5 截断，此处不再重复拼接前缀（避免单驱动下双重前缀/双重哈希）
    if ($c instanceof cache_mysql) {
        return [$c, (string)$k];
    }
    $prefix = isset($c->cachepre) ? (string)$c->cachepre : '';
    $k = $prefix . $k;
    return [$c, $k];
}

/**
 * 读缓存（前向兼容接口）：多层缓存启用时恒走 MultiLayerCache::get（$c 参数被忽略）；
 * 单驱动模式经 _cache_key 拼前缀（超 32 字符取 md5）后读 $c 或 $_SERVER['cache']。
 *
 * @param string       $k 缓存键（不含驱动 cachepre）
 * @param object|null  $c 单驱动模式的缓存驱动实例；NULL 用全局默认驱动
 * @return mixed 命中值；未命中或缓存未装载返回 NULL
 */
function cache_get($k, $c = NULL) {
    global $g_multi_cache;
    if ($c === NULL && $g_multi_cache !== null) return $g_multi_cache->get($k);
    list($c, $k) = _cache_key($k, $c);
    if (!$c) return null;
    return $c->get($k);
}

/**
 * 设置缓存（保留原接口，自动使用多层缓存）
 */
function cache_set($k, $v, $life = 0, $c = NULL) {
    global $g_multi_cache;
    if ($c === NULL && $g_multi_cache !== null) return $g_multi_cache->set($k, $v, $life);
    list($c, $k) = _cache_key($k, $c);
    if (!$c) return null;
    return $c->set($k, $v, $life);
}

/**
 * 删除缓存（保留原接口）
 */
function cache_delete($k, $c = NULL) {
    global $g_multi_cache;
    if ($c === NULL && $g_multi_cache !== null) return $g_multi_cache->delete($k);
    list($c, $k) = _cache_key($k, $c);
    if (!$c) return null;
    return $c->delete($k);
}

/**
 * 防击穿读-建一体化入口（Singleflight）：
 *  - 多层缓存启用时直接委托 MultiLayerCache::remember()（Redis 分布式锁优先，降级本机非阻塞 flock）；
 *  - 单驱动模式复用本机站点锁目录（cache_path/locks/cr_*.lock）实现同等双查 + 指数退避 + 中途复查；
 *  - 未装载任何缓存驱动时直接执行 $loader()，零额外开销。
 *
 * @param string   $k       缓存键（不含驱动 cachepre）
 * @param int      $life    正常数据 TTL（秒，0=永久）
 * @param callable $loader  未命中时的回源构造器
 * @param array    $options 可选项：lock_ttl/max_attempts/backoff_ms/cache_null/null_ttl/skip_empty/empty_ttl/suppress_exceptions
 * @param object|null $c    单驱动模式显式指定驱动；NULL 用默认驱动
 * @return mixed
 */
function cache_remember($k, $life, callable $loader, array $options = array(), $c = NULL) {
    global $g_multi_cache;
    $key = (string)$k;
    $ttl = (int)$life;
    if ($g_multi_cache !== null && $c === NULL) {
        return $g_multi_cache->remember($key, $ttl, $loader, $options);
    }

    list($drv, $realKey) = _cache_key($key, $c);
    if (!$drv) {
        return $loader();
    }

    $skipEmpty = !empty($options['skip_empty']);
    $emptyTtl = (array_key_exists('empty_ttl', $options) && $options['empty_ttl'] !== null) ? max(0, (int)$options['empty_ttl']) : null;
    $maxAttempts = isset($options['max_attempts']) && (int)$options['max_attempts'] > 0 ? (int)$options['max_attempts'] : 5;
    $backoffMs = isset($options['backoff_ms']) && (int)$options['backoff_ms'] > 0 ? (int)$options['backoff_ms'] : 30;

    $hit = $drv->get($realKey);
    if ($hit !== null) {
        return $hit;
    }

    static $inFlight = array();
    if (isset($inFlight[$key])) {
        return null;
    }
    $inFlight[$key] = true;

    $cachePath = _SERVER('conf')['cache_path'] ?? './runtime/cache/';
    $lockDir = rtrim((string)$cachePath, '/\\') . '/locks';
    if (!is_dir($lockDir)) @mkdir($lockDir, 0755, true);
    $lockFile = $lockDir . '/cr_' . md5($key) . '.lock';

    $storeResult = static function ($data) use ($drv, $realKey, $ttl, $skipEmpty, $emptyTtl) {
        if ($data !== null && !($skipEmpty && empty($data))) {
            $writeTtl = ($emptyTtl !== null && empty($data)) ? $emptyTtl : $ttl;
            $drv->set($realKey, $data, $writeTtl);
        }
        return $data;
    };

    try {
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $fp = @fopen($lockFile, 'c');
            if ($fp && @flock($fp, LOCK_EX | LOCK_NB)) {
                try {
                    $again = $drv->get($realKey);
                    if ($again !== null) {
                        return $again;
                    }
                    return $storeResult($loader());
                } finally {
                    @flock($fp, LOCK_UN);
                    @fclose($fp);
                }
            }
            if ($fp) @fclose($fp);

            $capMs = max($backoffMs, 150);
            $baseSleep = min($backoffMs * (1 << min($attempt - 1, 4)), $capMs);
            $jitter = mt_rand(1, max(1, min(35, $backoffMs)));
            usleep(($baseSleep + $jitter) * 1000);

            $waited = $drv->get($realKey);
            if ($waited !== null) {
                return $waited;
            }
        }
        $finalHit = $drv->get($realKey);
        if ($finalHit !== null) {
            return $finalHit;
        }
        return $storeResult($loader());
    } finally {
        unset($inFlight[$key]);
    }
}

/**
 * 删除内容单行缓存（安全审查第 2 轮 U-4）：ContentQueryTrait::read() 的键为 前缀+intval(id)，
 * 站群站点伪静态档位与主站不同时另起 `_rw0`..`_rw3` 变体键；内容更新/删除时主键与 4 个变体键一并删除，
 * 避免站群站点在短 TTL 内继续展示已更新/已删除的内容。
 * @param string $prefix 'vod_' / 'art_'
 * @param int|string|array $id 单个或数组
 * @return void
 */
function cache_delete_multiple(array $keys, $c = NULL) {
    if (empty($keys)) return true;
    global $g_multi_cache;
    if ($c === NULL && $g_multi_cache !== null) return $g_multi_cache->deleteMultiple($keys);
    $ok = true;
    foreach ($keys as $k) {
        $r = cache_delete($k, $c);
        $ok = ($r !== false) && $ok;
    }
    return $ok;
}

function content_cache_delete($prefix, $id) {
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)$id), static function ($v) {
        return $v > 0;
    })));
    if (empty($ids)) return;
    $readVer = (string)cache_shared_get($prefix . 'read_ver');
    $keys = array();
    foreach ($ids as $_id) {
        $k = $prefix . $_id;
        $keys[] = $k;
        for ($rw = 0; $rw <= 3; $rw++) {
            $keys[] = $k . '_rw' . $rw;
        }
        if ($readVer !== '') {
            $kv = $k . '_rv' . $readVer;
            $keys[] = $kv;
            for ($rw = 0; $rw <= 3; $rw++) {
                $keys[] = $kv . '_rw' . $rw;
            }
        }
    }
    cache_delete_multiple($keys);
}

/**
 * 读取「跨进程共享层」值（内容缓存失效专项）：跳过 static/apcu/yac，
 * 直接读 redis/memcached/mysql——用于内容版本令牌（APCu 是各 FPM worker 独立的，看不到别的 worker 写入）。
 * 单驱动模式回退 cache_get（语义一致）。
 * @return mixed 未命中 null
 */
function cache_shared_get($k) {
    global $g_multi_cache;
    if ($g_multi_cache !== null && method_exists($g_multi_cache, 'sharedGet')) return $g_multi_cache->sharedGet($k);
    return cache_get($k);
}

/**
 * 写入「跨进程共享层」值（与 cache_shared_get 配对，供重放保护与跨进程版本令牌使用）。
 * 多层模式下 cache_set() 会同时写入共享层（redis/memcached/mysql）及本地层，确保所有 worker 均可见。
 */
function cache_shared_set($k, $v, $life = 0) {
    return cache_set($k, $v, $life);
}

/**
 * 清空整个缓存空间（后台「设置→缓存」与维护动作使用）。
 * 多层模式未显式指定 $c 时调 MultiLayerCache::clear()；单驱动模式兼容新版 clear() 与旧版 truncate()。
 * 注意：这是逻辑清空，勿与直接删除 runtime/cache/* 状态文件混淆——后者会清掉熔断/并发闸状态文件。
 *
 * @param object|null $c 单驱动模式的缓存驱动实例；NULL 用默认驱动
 * @return bool|null 驱动清空结果；缓存未装载或驱动无清空方法时返回 NULL
 */
function cache_truncate($c = NULL) {
	global $g_multi_cache;
	// 多层缓存模式：未显式传入特定驱动实例时使用 clear()
	if ($c === NULL && $g_multi_cache !== null) {
		return $g_multi_cache->clear();
	}
	$cache = $_SERVER['cache'];
	$c = $c ? $c : $cache;
	if(!$c) return null;
	// 新版驱动使用 clear()，旧版驱动可能使用 truncate()
	$r = method_exists($c, 'clear') ? $c->clear() : (method_exists($c, 'truncate') ? $c->truncate() : null);
	return $r;
}

