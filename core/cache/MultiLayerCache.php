<?php
/**
 * 多层缓存管理器
 * 核心功能：
 * 1. 按配置顺序逐层查询（Static → YAC → Redis → Memcached → DB）
 * 2. 缓存读命中仅回填请求内层；新回源数据按已知剩余寿命写入各层
 * 3. 防缓存击穿：分布式锁 + 双查 + 指数退避
 * 4. 故障隔离：单个驱动故障不影响整体
 * 5. 性能统计：响应时间、命中率
 */
class MultiLayerCache
{
    /** @var CacheInterface[] 按优先级排列的缓存驱动列表 */
    private $layers = [];

    /** @var string[] 驱动的层级名称 */
    private $layerNames = [];

    /** @var int 防击穿最大重试次数 */
    private $maxAttempts;

    /** @var int 锁超时时间（秒） */
    private $lockTtl;

    /** @var array 性能统计 */
    private static $stats = [];

    /** @var array 事件日志 */
    private static $events = [];

    /** @var array<string,int> 绝对截止时间：0=明确永久；缺失=未知，未知值仅回填请求内层 */
    private $expiryCache = [];

    /** @var string|null 空值标记（数据源返回 null 时以此标记写入缓存防击穿） */
    private const NULL_MARKER = "\0__NULL_CACHE__\0";

    /**
     * 跨进程共享的热层：只有这些层写成功，MySQL 层的副本才算冗余（set/setMultiple 才会改为删 MySQL 旧值）。
     * ⚠ 修复（MySQL 兜底层从不落盘）：原判定是「任一非 mysql 层写成功」，而 static 层（StaticCache，
     *   请求内数组）恒在且 set 恒返回 true ⇒ hotSet 每次都成立 ⇒ 无 APCu/Redis/Memcached 的主机上
     *   每次写都去**删** MySQL 行，缓存（页缓存、kv_cache、内容版本令牌）永远跨不过请求；Redis 中途熔断时同理。
     *   apcu/yac 也不算：sharedGet()（内容版本令牌 page_content_ver 等）只读 redis/memcached/mysql，
     *   若 APCu 写成功就删 MySQL，令牌对 sharedGet 永远不可见 ⇒ 内容更新后页缓存不失效。
     */
    private const SHARED_LAYERS = ['redis', 'memcached'];

    /** @var int 空值缓存 TTL（秒），数据源返回 null 时以此 TTL 缓存标记防止重复查询 */
    private $nullCacheTtl = 30;

    /** @var array<string,int> 驱动故障时间戳，用于熔断器（跳过不可用驱动，避免超时等待） */
    private static $breakerOpen = [];
    /** @var array<string,array<string,int>> 熔断窗口内漏删的键（driver => [key => 入队时间]），恢复后补删 */
    private static $breakerPending = [];
    /** @var array<string,int> 熔断窗口内漏执行的整层 clear（driver => 入队时间），恢复后优先清空 */
    private static $breakerClearPending = [];
    /** @var int 待补删集合每驱动上限（超限按最早入队截断，极端流量下的妥协） */
    private const PENDING_DELETE_CAP = 500;
    /** @var int 熔断器冷却时间（秒） */
    private $breakerCooldown = 30;
    /** @var string|null 熔断器锁文件路径 */
    private $breakerLockFile = null;
    /** @var bool 本进程是命令行、而站点配置了 apcu/yac：够不到网页进程的本机缓存，删除后须推进 local_epoch */
    private $localLayerMissing = false;
    /** @var bool 本请求是否已核对过 local_epoch */
    private $localEpochChecked = false;
    /** 共享层里的「本机缓存世代」键；命令行删除缓存后改写，网页进程发现变化即清空自己的 apcu/yac */
    private const LOCAL_EPOCH_KEY = 'local_epoch';
    /** @var string 站点私有文件锁目录 */
    private $fileLockDir = '';

    /**
     * @param array $layerConfig 层级配置 [['driver' => ..., 'config' => [...]], ...]
     * @param array $options     全局选项 [maxAttempts, lockTtl]
     */
    public function __construct(array $layerConfig = [], array $options = [])
    {
        $this->maxAttempts = $options['maxAttempts'] ?? 5;
        $this->lockTtl    = $options['lockTtl'] ?? 10;

        // 熔断器状态文件（JSON，不受 OPcache 缓存滞后影响）与站点私有文件锁目录
        $cachePath = _SERVER('conf')['cache_path'] ?? './runtime/cache/';
        $cleanBase = rtrim((string)$cachePath, '/\\');
        $this->breakerLockFile = $cleanBase . '/.breaker_state.json';
        $this->fileLockDir = $cleanBase . '/locks';
        $this->loadBreakerState();

        if (empty($layerConfig)) {
            // 默认配置：Static → Redis → Memcached（移除死层 yac，与 config.default.php 保持一致）
            $layerConfig = [
                ['driver' => 'static',    'config' => []],
                ['driver' => 'redis',     'config' => ['host' => '127.0.0.1', 'port' => 6379, 'cachepre' => 'mlc_']],
                ['driver' => 'memcached', 'config' => ['servers' => [['host' => '127.0.0.1', 'port' => 11211]]]],
            ];
        }

        foreach ($layerConfig as $cfg) {
            if (PHP_SAPI === 'cli' && in_array($cfg['driver'] ?? '', ['apcu', 'yac'], true)) $this->localLayerMissing = true;
            $driver = $this->createDriver($cfg['driver'], $cfg['config'] ?? []);
            if ($driver) {
                $this->layers[]     = $driver;
                $this->layerNames[] = $driver->getName();
            }
        }

        // Static 未配置时自动追加为最高优先级
        if (!$this->hasDriver('static')) {
            $static = new StaticCache();
            array_unshift($this->layers, $static);
            array_unshift($this->layerNames, 'static');
        }
    }

    // ==================== 熔断器（Circuit Breaker） ====================

    private static function driverOpFailed($layer): bool
    {
        return is_object($layer) && method_exists($layer, 'lastOpFailed') && $layer->lastOpFailed();
    }

    /**
     * 从锁文件加载熔断器状态（跨请求共享）
     */
    private function loadBreakerState(): void
    {
        if (!$this->breakerLockFile || !is_file($this->breakerLockFile)) return;
        $raw = @file_get_contents($this->breakerLockFile);
        if (!is_string($raw) || $raw === '') return;
        $data = json_decode($raw, true);
        if (is_array($data)) {
            if (isset($data['tripped']) && is_array($data['tripped'])) self::$breakerOpen = $data['tripped'];
            if (isset($data['pending']) && is_array($data['pending'])) self::$breakerPending = $data['pending'];
            if (isset($data['pending_clear']) && is_array($data['pending_clear'])) self::$breakerClearPending = $data['pending_clear'];
        }
    }

    /**
     * 排他锁下读-并-写熔断器状态文件，消除多进程并发写互相覆盖 tripped / pending / pending_clear
     */
    private function mutateBreakerState(?callable $mutator = null): void
    {
        if (!$this->breakerLockFile) {
            if ($mutator !== null) $mutator();
            return;
        }
        $dir = dirname($this->breakerLockFile);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $lockFp = @fopen($this->breakerLockFile . '.lock', 'c');
        if ($lockFp) {
            @flock($lockFp, LOCK_EX);
        }
        try {
            // 锁内以磁盘文件为权威基线重建内存状态，防止并发 Worker 把磁盘已清理的旧熔断/待删键写回复活
            if (is_file($this->breakerLockFile)) {
                $raw = @file_get_contents($this->breakerLockFile);
                $disk = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
                if (is_array($disk)) {
                    $diskTripped = array();
                    if (isset($disk['tripped']) && is_array($disk['tripped'])) {
                        foreach ($disk['tripped'] as $drv => $ts) {
                            $diskTripped[(string)$drv] = (int)$ts;
                        }
                    }
                    $diskPending = array();
                    if (isset($disk['pending']) && is_array($disk['pending'])) {
                        foreach ($disk['pending'] as $drv => $map) {
                            if (!is_array($map)) continue;
                            foreach ($map as $k => $ts) {
                                $diskPending[(string)$drv][(string)$k] = (int)$ts;
                            }
                        }
                    }
                    $diskClear = array();
                    if (isset($disk['pending_clear']) && is_array($disk['pending_clear'])) {
                        foreach ($disk['pending_clear'] as $drv => $ts) {
                            $diskClear[(string)$drv] = (int)$ts;
                        }
                    }
                    self::$breakerOpen = $diskTripped;
                    self::$breakerPending = $diskPending;
                    self::$breakerClearPending = $diskClear;
                }
            }
            if ($mutator !== null) {
                $mutator();
            }
            $content = json_encode([
                'tripped' => self::$breakerOpen,
                'pending' => self::$breakerPending,
                'pending_clear' => self::$breakerClearPending,
            ]);
            if ($content === false) return;
            $tmp = $this->breakerLockFile . '.' . getmypid() . '.' . mt_rand(1000, 9999) . '.tmp';
            if (@file_put_contents($tmp, $content, LOCK_EX) !== false) {
                if (!@rename($tmp, $this->breakerLockFile)) {
                    @copy($tmp, $this->breakerLockFile);
                    @unlink($tmp);
                }
            } else {
                @unlink($tmp);
            }
        } finally {
            if ($lockFp) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
        }
    }

    private function saveBreakerState(): void
    {
        $this->mutateBreakerState(null);
    }

    /**
     * 判断驱动是否应被熔断跳过（冷却期满后采用单飞租约半开探测，待探活与补偿删除全部成功后才正式闭合熔断器）
     */
    private function isBreakerOpen(string $driverName): bool
    {
        if (!isset(self::$breakerOpen[$driverName])) return false;
        $trippedAt = (int)self::$breakerOpen[$driverName];
        $now = time();
        if ($now - $trippedAt > $this->breakerCooldown) {
            $wonProbe = false;
            $alreadyClosed = false;
            $cooldown = $this->breakerCooldown;
            $this->mutateBreakerState(static function () use ($driverName, $now, $cooldown, &$wonProbe, &$alreadyClosed) {
                if (!isset(self::$breakerOpen[$driverName])) {
                    $alreadyClosed = true;
                    return;
                }
                if ($now - (int)self::$breakerOpen[$driverName] > $cooldown) {
                    self::$breakerOpen[$driverName] = $now;
                    $wonProbe = true;
                }
            });
            if ($alreadyClosed) return false;
            if (!$wonProbe) return true;

            $layer = $this->layerByName($driverName);
            if ($layer && method_exists($layer, 'ping')) {
                try {
                    if (!$layer->ping() || self::driverOpFailed($layer)) {
                        return true;
                    }
                } catch (\Throwable $e) {
                    return true;
                }
            }
            if (!$this->flushPendingClear($driverName)) {
                return true;
            }
            if (!$this->flushPendingDeletes($driverName)) {
                return true;
            }
            $this->mutateBreakerState(static function () use ($driverName) {
                unset(self::$breakerOpen[$driverName]);
            });
            return false;
        }
        return true;
    }

    /**
     * 打开熔断器：标记驱动不可用，冷却期内跳过
     */
    private function tripBreaker(string $driverName): void
    {
        if (isset(self::$breakerOpen[$driverName])) return; // 已熔断
        $now = time();
        $this->mutateBreakerState(static function () use ($driverName, $now) {
            self::$breakerOpen[$driverName] = $now;
        });
        $this->log('breaker_trip', '', $driverName, 0, "Circuit breaker open for {$this->breakerCooldown}s");
    }

    private function markPendingClear(string $driverName): void
    {
        if (!in_array($driverName, ['redis', 'memcached'], true)) return;
        $now = time();
        $this->mutateBreakerState(static function () use ($driverName, $now) {
            self::$breakerClearPending[$driverName] = $now;
        });
    }

    private function flushPendingClear(string $driverName): bool
    {
        if (empty(self::$breakerClearPending[$driverName])) return true;
        $clearTs = (int)self::$breakerClearPending[$driverName];
        $layer = $this->layerByName($driverName);
        if (!$layer) {
            $this->mutateBreakerState(static function () use ($driverName) {
                unset(self::$breakerClearPending[$driverName]);
            });
            return true;
        }
        try {
            $ok = $layer->clear() && !self::driverOpFailed($layer);
            if (!$ok) {
                if (in_array($driverName, ['redis', 'memcached'], true)) {
                    $now = time();
                    $this->mutateBreakerState(static function () use ($driverName, $now) {
                        self::$breakerOpen[$driverName] = $now;
                        if (empty(self::$breakerClearPending[$driverName])) {
                            self::$breakerClearPending[$driverName] = $now;
                        }
                    });
                }
                return false;
            }
        } catch (\Throwable $e) {
            if (in_array($driverName, ['redis', 'memcached'], true)) {
                $now = time();
                $this->mutateBreakerState(static function () use ($driverName, $now) {
                    self::$breakerOpen[$driverName] = $now;
                    if (empty(self::$breakerClearPending[$driverName])) {
                        self::$breakerClearPending[$driverName] = $now;
                    }
                });
            }
            $this->log('error', 'pending_clear', $driverName, 0, $e->getMessage());
            return false;
        }
        $left = false;
        $this->mutateBreakerState(static function () use ($driverName, $clearTs, &$left) {
            if (isset(self::$breakerClearPending[$driverName]) && (int)self::$breakerClearPending[$driverName] <= $clearTs) {
                unset(self::$breakerClearPending[$driverName]);
            }
            // 清空期间别的进程又登记了一次（时间更晚）：这一轮不算完成，熔断器保持打开，下次探测再清
            $left = !empty(self::$breakerClearPending[$driverName]);
            if (isset(self::$breakerPending[$driverName]) && is_array(self::$breakerPending[$driverName])) {
                foreach (self::$breakerPending[$driverName] as $k => $ts) {
                    if ((int)$ts <= $clearTs) {
                        unset(self::$breakerPending[$driverName][$k]);
                    }
                }
                if (empty(self::$breakerPending[$driverName])) {
                    unset(self::$breakerPending[$driverName]);
                }
            }
        });
        return !$left;
    }

    /**
     * 按驱动名找层实例（pending 补删用）。
     * @param string $driverName 驱动名（redis/memcached）
     * @return CacheInterface|null 未配置该层为 null
     */
    private function layerByName(string $driverName)
    {
        $idx = array_search($driverName, $this->layerNames, true);
        return ($idx === false) ? null : $this->layers[$idx];
    }

    private function addPendingDeletes(string $driverName, array $keys): void
    {
        // 整页缓存键自带内容版本号，旧键不会再被读到，不占补删名额
        $keys = array_filter($keys, static function ($k) {
            return strncmp((string)$k, 'page_', 5) !== 0 || strncmp((string)$k, 'page_content_', 13) === 0;
        });
        if (empty($keys)) return;
        $now = time();
        $this->mutateBreakerState(static function () use ($driverName, $keys, $now) {
            // 已登记恢复后整层清空：逐键记录不再需要，但要把清空时间推后，覆盖清空期间的新写入
            if (!empty(self::$breakerClearPending[$driverName])) {
                self::$breakerClearPending[$driverName] = $now;
                unset(self::$breakerPending[$driverName]);
                return;
            }
            foreach ($keys as $k) {
                self::$breakerPending[$driverName][(string)$k] = $now;
            }
            // 键太多记不下时不能丢弃最早的键（恢复后旧值会复活），改为恢复后整层清空
            if (count(self::$breakerPending[$driverName]) > self::PENDING_DELETE_CAP) {
                self::$breakerClearPending[$driverName] = $now;
                unset(self::$breakerPending[$driverName]);
            }
        });
    }

    /** 命令行进程删除缓存后改写共享世代，让网页进程清掉自己的本机缓存（两者的 APCu 互不可见）。 */
    private function bumpLocalEpoch(): void
    {
        if (!$this->localLayerMissing) return;
        $this->set(self::LOCAL_EPOCH_KEY, sprintf('%.6F-%d', microtime(true), mt_rand(1, 999999)), 604800);
    }

    /**
     * 请求首次读缓存前核对共享世代；与本机缓存里记下的不同就清空 apcu/yac。
     * 每台机器最多每 3 秒核对一次：命令行连续删除时不会每个请求都清空本机缓存，
     * 共享层是数据库时也不会每个请求多查一次库。代价是命令行的删除最多晚 3 秒在网页进程生效。
     */
    private function syncLocalEpoch(): void
    {
        if ($this->localEpochChecked) return;
        $this->localEpochChecked = true;
        if ($this->localLayerMissing) return;
        $shared = null;
        foreach ($this->layers as $layer) {
            if (!in_array($layer->getName(), ['apcu', 'yac'], true)) continue;
            try {
                if ($layer->get(self::LOCAL_EPOCH_KEY . '_chk') !== null) continue;
                $layer->set(self::LOCAL_EPOCH_KEY . '_chk', 1, 3);
            } catch (\Throwable $e) {
                // 本机层读写出错时照常核对
            }
            if ($shared === null) {
                $shared = $this->sharedGet(self::LOCAL_EPOCH_KEY);
                if ($shared === null) return;
            }
            try {
                if ($layer->get(self::LOCAL_EPOCH_KEY . '_seen') === $shared) continue;
                if ($layer->clear()) {
                    $layer->set(self::LOCAL_EPOCH_KEY . '_seen', $shared, 0);
                    $layer->set(self::LOCAL_EPOCH_KEY . '_chk', 1, 3);
                }
            } catch (\Throwable $e) {
                $this->log('error', self::LOCAL_EPOCH_KEY, $layer->getName(), 0, $e->getMessage());
            }
        }
    }

    private function flushPendingDeletes(string $driverName): bool
    {
        if (empty(self::$breakerPending[$driverName]) || !is_array(self::$breakerPending[$driverName])) return true;
        $layer = $this->layerByName($driverName);
        if (!$layer) {
            $this->mutateBreakerState(static function () use ($driverName) {
                unset(self::$breakerPending[$driverName]);
            });
            return true;
        }
        $snapshot = self::$breakerPending[$driverName];
        $keys = array_keys($snapshot);
        if (empty($keys)) return true;
        try {
            $r = $layer->deleteMultiple($keys) && !self::driverOpFailed($layer);
            if (!$r) {
                if (in_array($driverName, ['redis', 'memcached'], true)) {
                    $now = time();
                    $this->mutateBreakerState(static function () use ($driverName, $now) {
                        self::$breakerOpen[$driverName] = $now;
                    });
                }
                return false;
            }
        } catch (\Throwable $e) {
            if (in_array($driverName, ['redis', 'memcached'], true)) {
                $now = time();
                $this->mutateBreakerState(static function () use ($driverName, $now) {
                    self::$breakerOpen[$driverName] = $now;
                });
            }
            $this->log('error', 'pending_flush', $driverName, 0, $e->getMessage());
            return false;
        }
        $this->mutateBreakerState(static function () use ($driverName, $snapshot) {
            if (!isset(self::$breakerPending[$driverName]) || !is_array(self::$breakerPending[$driverName])) {
                return;
            }
            foreach ($snapshot as $k => $snapTs) {
                $ck = (string)$k;
                if (isset(self::$breakerPending[$driverName][$ck]) && (int)self::$breakerPending[$driverName][$ck] <= (int)$snapTs) {
                    unset(self::$breakerPending[$driverName][$ck]);
                }
            }
            if (empty(self::$breakerPending[$driverName])) {
                unset(self::$breakerPending[$driverName]);
            }
        });
        return true;
    }

    // ==================== 核心查询 ====================

    /** @var string|null 最近一次 get() 命中的缓存层名（调试用） */
    public static $lastHitLayer = null;
    /** @var float 最近一次 get() 耗时 ms */
    public static $lastHitMs = 0.0;

    /**
     * 安全审查 U-3（2026-10-24）：整页 HTML 缓存（page_ 前缀，含 page_lock_ 渲染锁）不落 MySQL 层。
     * 实测单条整页数百 KB（压缩后仍数十 KB），按 URI 变体逐键写 nncms_cache 表 = 低成本把库写满/拖慢主库。
     * 只走 static/apcu/yac/redis/memcached；无 Redis/Memcached 主机因此没有跨请求整页缓存（可接受，
     * 区块/查询级缓存仍照常落 MySQL）。内容版本令牌 page_content_ver / page_content_bump_ts 必须跨进程可见，
     * 仍走 MySQL（page_content_ 前缀豁免）。
     */
    private static function skipLayerForKey(string $layerName, string $key): bool
    {
        return $layerName === 'mysql' && strncmp($key, 'page_', 5) === 0 && strncmp($key, 'page_content_', 13) !== 0;
    }

    /** 批量路径：剔除不应进入该层的键 */
    private static function keysForLayer(string $layerName, array $keys): array
    {
        if ($layerName !== 'mysql') return $keys;
        $out = array();
        foreach ($keys as $k) if (!self::skipLayerForKey($layerName, (string)$k)) $out[] = $k;
        return $out;
    }

    /** 批量路径（键值对版） */
    private static function itemsForLayer(string $layerName, array $items): array
    {
        if ($layerName !== 'mysql') return $items;
        $out = array();
        foreach ($items as $k => $v) if (!self::skipLayerForKey($layerName, (string)$k)) $out[$k] = $v;
        return $out;
    }

    /**
     * 单次逐层探测并返回命中元数据（区分合法 falsy 值、NULL_MARKER 空值占位与真正未命中）。
     * 避免 getWithSource/remember 为分辨 NULL_MARKER 而重复遍历所有驱动层。
     *
     * @return array{hit:bool,value:mixed,is_null:bool,layer:int,layer_name:string}
     */
    private function readRawLayerHit(string $key, bool $allowBackfill = false): array
    {
        $this->localEpochChecked or $this->syncLocalEpoch();
        foreach ($this->layers as $i => $layer) {
            $name = $layer->getName();
            if (self::skipLayerForKey($name, $key)) continue;
            if ($this->isBreakerOpen($name)) {
                $this->log('breaker_skip', $key, $name, 0);
                continue;
            }
            $lStart = microtime(true);
            try {
                $val = $layer->get($key);
                if (in_array($name, ['redis', 'memcached'], true) && self::driverOpFailed($layer)) {
                    $this->tripBreaker($name);
                    $this->log('error', $key, $name, 0, 'driver lastOpFailed');
                    continue;
                }
                $elapsed = (microtime(true) - $lStart) * 1000;
                if ($val !== null) {
                    self::$lastHitLayer = $name;
                    self::$lastHitMs = $elapsed;
                    if ($val === self::NULL_MARKER) {
                        $this->log('null_hit', $key, $name, $elapsed);
                        return ['hit' => true, 'value' => null, 'is_null' => true, 'layer' => $i, 'layer_name' => $name];
                    }
                    $this->log('hit', $key, $name, $elapsed);
                    if ($allowBackfill && $i > 0) {
                        $this->backfill($key, $val, $i);
                    }
                    return ['hit' => true, 'value' => $val, 'is_null' => false, 'layer' => $i, 'layer_name' => $name];
                }
                $this->log('miss', $key, $name, $elapsed);
            } catch (\Throwable $e) {
                if (in_array($name, ['redis', 'memcached'], true)) {
                    $this->tripBreaker($name);
                }
                $this->log('error', $key, $name, 0, $e->getMessage());
            }
        }
        return ['hit' => false, 'value' => null, 'is_null' => false, 'layer' => -1, 'layer_name' => ''];
    }

    /** @return mixed */
    public function get(string $key)
    {
        $start = microtime(true);
        $res = $this->readRawLayerHit($key, true);
        $total = (microtime(true) - $start) * 1000;
        $this->recordStat($res['hit'], $total);
        return $res['value'];
    }

    /**
     * 多层批量查询（R7 性能项：批量 MGET/MSET）——每层一次 getMultiple（Redis=MGET、Memcached=getMulti、
     * APCu/YAC=multi-fetch），命中层再批量回填请求内层。语义与 get() 对齐：null=未命中/空值标记，
     * false 等合法 falsy 值照常返回。
     * @param string[] $keys
     * @return array<string,mixed> key=>value（未命中为 null）
     */
    public function getMultiple(array $keys): array
    {
        $keys = array_values(array_unique(array_map('strval', $keys)));
        $result = array_fill_keys($keys, null);
        if (empty($keys)) return $result;
        $this->localEpochChecked or $this->syncLocalEpoch();
        $remaining = array_fill_keys($keys, true);
        foreach ($this->layers as $i => $layer) {
            if (empty($remaining)) break;
            $name = $layer->getName();
            if ($this->isBreakerOpen($name)) continue;
            $batch = self::keysForLayer($name, array_keys($remaining));
            if (empty($batch)) continue;
            $lStart = microtime(true);
            try {
                $vals = $layer->getMultiple($batch);
                if (in_array($name, ['redis', 'memcached'], true) && self::driverOpFailed($layer)) {
                    $this->tripBreaker($name);
                    $this->log('error', 'multi', $name, 0, 'driver lastOpFailed');
                    continue;
                }
            } catch (\Throwable $e) {
                if (in_array($name, ['redis', 'memcached'], true)) $this->tripBreaker($name);
                $this->log('error', 'multi', $name, 0, $e->getMessage());
                continue;
            }
            $found = array();
            foreach ($batch as $k) {
                $v = (is_array($vals) && array_key_exists($k, $vals)) ? $vals[$k] : null;
                if ($v === null) continue;
                unset($remaining[$k]);
                if ($v === self::NULL_MARKER) { $result[$k] = null; continue; }
                $result[$k] = $v;
                $found[$k] = $v;
            }
            $elapsed = (microtime(true) - $lStart) * 1000;
            if (!empty($found)) {
                $this->log('hit', 'multi(' . count($found) . ')', $name, $elapsed);
                if ($i > 0) $this->backfillMultiple($found, $i);
            } else {
                $this->log('miss', 'multi(' . count($batch) . ')', $name, $elapsed);
            }
        }
        return $result;
    }

    /**
     * 批量回填（按 TTL 分组，保持与单键 backfill 的过期一致性）
     */
    private function backfillMultiple(array $items, int $hitLayer): void
    {
        $groups = array();
        foreach ($items as $k => $v) {
            $ttl = $this->backfillTtl($k);
            if ($ttl === -1) continue;
            $groups[$ttl ?? 'unknown'][$k] = $v;
        }
        $limit = ($hitLayer < 0) ? count($this->layers) : $hitLayer;
        for ($i = 0; $i < $limit; $i++) {
            // 驱动没有返回权威剩余 TTL；读取命中不提升到持久热层。
            if ($this->layers[$i]->getName() !== 'static') continue;
            if ($this->isBreakerOpen($this->layers[$i]->getName())) continue;
            foreach ($groups as $ttl => $chunk) {
                if ($ttl === 'unknown' && $this->layers[$i]->getName() !== 'static') continue;
                $chunk = self::itemsForLayer($this->layers[$i]->getName(), $chunk);
                if (empty($chunk)) continue;
                try {
                    $this->layers[$i]->setMultiple($chunk, $ttl === 'unknown' ? 0 : (int)$ttl);
                    $this->log('backfill', 'multi(' . count($chunk) . ')', $this->layers[$i]->getName());
                } catch (\Throwable $e) {
                    $this->log('error', 'multi', $this->layers[$i]->getName(), 0, $e->getMessage());
                }
            }
        }
    }

    /**
     * 多层批量写入（R7 性能项）：每层一次 setMultiple（Redis=pipeline、Memcached=setMulti）。
     * MySQL 层写懒惰与 set() 同口径：共享热层（redis/memcached）写成功即删除 MySQL 旧值防脏读复活；
     * 否则（只有 static/apcu/yac，或共享层熔断/写失败）照常写 MySQL。
     * @return bool
     */
    public function setMultiple(array $items, int $ttl = 0)
    {
        if (empty($items)) return true;
        foreach ($items as $k => $v) $this->expiryCache[$k] = $ttl > 0 ? time() + $ttl : 0;
        $ok = true;
        $hotSet = false;
        $allItems = $items;
        foreach ($this->layers as $layer) {
            $name = $layer->getName();
            $items = self::itemsForLayer($name, $allItems);
            if (empty($items)) continue;
            if ($name === 'mysql' && $hotSet) {
                try { $layer->deleteMultiple(array_keys($items)); } catch (\Throwable $e) {}
                continue;
            }
            if ($this->isBreakerOpen($name)) {
                // 同 set()：共享层被熔断跳过 ⇒ 登记整批键，恢复后失效其陈旧副本（防旧值遮蔽新值）
                if (in_array($name, ['redis', 'memcached'], true)) $this->addPendingDeletes($name, array_keys($items));
                continue;
            }
            try {
                $r = $layer->setMultiple($items, $ttl);
                if ($r && in_array($name, self::SHARED_LAYERS, true)) {
                    $hotSet = true;
                } elseif (!$r && in_array($name, ['redis', 'memcached'], true)) {
                    // 写失败 ⇒ 该层可能留着旧值：熔断 + 登记补删（同 delete() 失败口径）；MySQL 随后照常写入
                    $this->tripBreaker($name);
                    $this->addPendingDeletes($name, array_keys($items));
                }
                $ok = $ok && $r;
            } catch (\Throwable $e) {
                if (in_array($name, ['redis', 'memcached'], true)) {
                    $this->tripBreaker($name);
                    $this->addPendingDeletes($name, array_keys($items));
                }
                $this->log('error', 'multi', $name, 0, $e->getMessage());
                $ok = false;
            }
        }
        return $ok;
    }

    /**
     * 多层批量删除（熔断窗口补偿同 delete()：跳过的网络层键记入 pending 待补删）
     * @return bool
     */
    public function deleteMultiple(array $keys)
    {
        $keys = array_values(array_unique(array_map('strval', $keys)));
        if (empty($keys)) return true;
        foreach ($keys as $k) unset($this->expiryCache[$k]);
        $ok = true;
        $allKeys = $keys;
        foreach ($this->layers as $layer) {
            $name = $layer->getName();
            $keys = self::keysForLayer($name, $allKeys);
            if (empty($keys)) continue;
            if ($this->isBreakerOpen($name)) {
                if (in_array($name, ['redis', 'memcached'], true)) $this->addPendingDeletes($name, $keys);
                continue;
            }
            try {
                $r = $layer->deleteMultiple($keys);
                if (!$r && in_array($name, ['redis', 'memcached'], true)) {
                    $this->tripBreaker($name);
                    $this->addPendingDeletes($name, $keys);
                }
                $ok = $ok && $r;
            } catch (\Throwable $e) {
                if (in_array($name, ['redis', 'memcached'], true)) {
                    $this->tripBreaker($name);
                    $this->addPendingDeletes($name, $keys);
                }
                $this->log('error', 'multi', $name, 0, $e->getMessage());
                $ok = false;
            }
        }
        $this->bumpLocalEpoch();
        return $ok;
    }

    /**
     * 读取「跨进程共享层」的值（内容缓存失效专项）：
     * 跳过 static/apcu/yac 这些**进程内**层——各 FPM worker 有独立 APCu 段，
     * 对别的 worker 的写入不可见。取第一个命中的共享驱动（redis → memcached → mysql），
     * 供跨 worker 的内容版本令牌读取。
     * @return mixed 未命中 null
     */
    public function sharedGet(string $key)
    {
        foreach ($this->layers as $layer) {
            $name = $layer->getName();
            if (in_array($name, array('static', 'apcu', 'yac'), true)) continue;
            if (self::skipLayerForKey($name, $key)) continue;
            if ($this->isBreakerOpen($name)) continue;
            try {
                $v = $layer->get($key);
                if (in_array($name, array('redis', 'memcached'), true) && self::driverOpFailed($layer)) {
                    $this->tripBreaker($name);
                    continue;
                }
                if ($v !== null) return $v;
            } catch (\Throwable $e) {
                if (in_array($name, array('redis', 'memcached'), true)) $this->tripBreaker($name);
            }
        }
        return null;
    }

    /**
     * 通用防击穿读取（Singleflight）：命中即零锁返回；未命中时争抢单键互斥锁（Redis SET NX EX 优先，
     * 无 Redis 或已熔断则降级本机非阻塞 flock）+ 锁内双查 + 等待者指数退避并中途复查缓存。
     *
     * 可选参数 $options：
     *  - lock_ttl (int): 互斥锁超时秒数，默认 $this->lockTtl
     *  - max_attempts (int): 争锁/等待最大轮次，默认 $this->maxAttempts
     *  - backoff_ms (int): 退避基数毫秒（默认 30，上限 150 + 抖动；测试可设更小值加速）
     *  - cache_null (bool): loader 返回 null 时是否写入 NULL_MARKER 防穿透，默认 false
     *  - null_ttl (int): NULL_MARKER TTL 秒数，默认 $this->nullCacheTtl (30)
     *  - skip_empty (bool): loader 返回 empty($val) 时是否跳过写缓存，默认 false
     *  - empty_ttl (?int): loader 返回非 null 但 empty($val) 时使用的替代 TTL（如 30s）
     *  - suppress_exceptions (bool): loader 抛异常时是否记录日志并降级返回 null，默认 false
     *
     * @return mixed
     */
    public function remember(string $key, int $ttl, callable $loader, array $options = [])
    {
        $start = microtime(true);
        $cacheNull = !empty($options['cache_null']);
        $nullTtl = isset($options['null_ttl']) ? max(1, (int)$options['null_ttl']) : $this->nullCacheTtl;
        $skipEmpty = !empty($options['skip_empty']);
        $emptyTtl = (array_key_exists('empty_ttl', $options) && $options['empty_ttl'] !== null) ? max(0, (int)$options['empty_ttl']) : null;
        $lockTtl = isset($options['lock_ttl']) && (int)$options['lock_ttl'] > 0 ? (int)$options['lock_ttl'] : $this->lockTtl;
        $maxAttempts = isset($options['max_attempts']) && (int)$options['max_attempts'] > 0 ? (int)$options['max_attempts'] : $this->maxAttempts;
        $backoffMs = isset($options['backoff_ms']) && (int)$options['backoff_ms'] > 0 ? (int)$options['backoff_ms'] : 30;
        $suppressExceptions = !empty($options['suppress_exceptions']);

        // 1. 快路径：零锁查缓存（保留 false / 0 / '' / [] 等合法 falsy 值）
        $fast = $this->readRawLayerHit($key, true);
        if ($fast['hit'] && (!$fast['is_null'] || $cacheNull)) {
            $this->recordStat(true, (microtime(true) - $start) * 1000);
            return $fast['value'];
        }

        // 2. 同键重入保护：防止 loader 递归触发同一键 remember 造成死锁或无限递归
        static $inFlight = [];
        $flightKey = spl_object_id($this) . ':' . $key;
        if (isset($inFlight[$flightKey])) {
            $this->log('reentry_skip', $key, 'remember');
            return null;
        }
        $inFlight[$flightKey] = true;

        $lockKey = '_sf:' . $key;
        try {
            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                $this->log('attempt', $key, 'lock', 0, "attempt #{$attempt}");

                if ($this->acquireLock($lockKey, $lockTtl)) {
                    try {
                        // 锁内双查：若前序持有者刚写入缓存，直接命中返回，绝不重复回源
                        $doubleCheck = $this->readRawLayerHit($key, true);
                        if ($doubleCheck['hit'] && (!$doubleCheck['is_null'] || $cacheNull)) {
                            $this->log('double_check_hit', $key, $doubleCheck['layer_name']);
                            $this->recordStat(true, (microtime(true) - $start) * 1000);
                            return $doubleCheck['value'];
                        }
                        $val = $this->invokeRememberLoader($key, $ttl, $loader, $cacheNull, $nullTtl, $skipEmpty, $emptyTtl, $suppressExceptions);
                        $this->recordStat(false, (microtime(true) - $start) * 1000);
                        return $val;
                    } finally {
                        $this->releaseLock($lockKey);
                    }
                }

                // 锁被并发请求占用：指数退避 + 抖动，醒来先复查缓存（一旦 leader 写完立即返回，免再争锁）
                $capMs = max($backoffMs, 150);
                $baseSleep = min($backoffMs * (1 << min($attempt - 1, 4)), $capMs);
                $jitter = mt_rand(1, max(1, min(35, $backoffMs)));
                usleep(($baseSleep + $jitter) * 1000);

                $waited = $this->readRawLayerHit($key, true);
                if ($waited['hit'] && (!$waited['is_null'] || $cacheNull)) {
                    $this->log('wait_hit', $key, $waited['layer_name']);
                    $this->recordStat(true, (microtime(true) - $start) * 1000);
                    return $waited['value'];
                }
            }

            // 等待次数耗尽：再查一次缓存；仍未命中则降级直连回源（避免高并发下无故返回 null）
            $finalHit = $this->readRawLayerHit($key, true);
            if ($finalHit['hit'] && (!$finalHit['is_null'] || $cacheNull)) {
                $this->log('wait_hit', $key, $finalHit['layer_name']);
                $this->recordStat(true, (microtime(true) - $start) * 1000);
                return $finalHit['value'];
            }
            $this->log('giveup', $key, 'lock', 0, "max attempts {$maxAttempts} exhausted");
            $val = $this->invokeRememberLoader($key, $ttl, $loader, $cacheNull, $nullTtl, $skipEmpty, $emptyTtl, $suppressExceptions);
            $this->recordStat(false, (microtime(true) - $start) * 1000);
            return $val;
        } finally {
            unset($inFlight[$flightKey]);
        }
    }

    /**
     * 执行 remember 回源回调并按策略回填各缓存层。
     * @return mixed
     */
    private function invokeRememberLoader(
        string $key,
        int $ttl,
        callable $loader,
        bool $cacheNull,
        int $nullTtl,
        bool $skipEmpty,
        ?int $emptyTtl,
        bool $suppressExceptions
    ) {
        $this->log('fetch', $key, 'loader');
        try {
            $data = $loader();
        } catch (\Throwable $e) {
            $this->log('error', $key, 'loader', 0, $e->getMessage());
            if ($suppressExceptions) {
                return null;
            }
            throw $e;
        }

        if ($data === null) {
            if ($cacheNull) {
                $this->log('null_cache', $key, 'loader');
                $this->set($key, self::NULL_MARKER, $nullTtl);
            }
            return null;
        }

        if ($skipEmpty && empty($data)) {
            return $data;
        }
        $writeTtl = ($emptyTtl !== null && empty($data)) ? $emptyTtl : $ttl;
        $this->set($key, $data, $writeTtl);
        return $data;
    }

    /**
     * 兼容接口：带防击穿的按调用回源（缓存空值标记、loader 异常 fail-soft 返回 null）。
     * 内部委托给 remember()，不再依赖可变实例字段。
     */
    public function getWithSource(string $key, callable $source, int $ttl = 0, int $nullTtl = 30)
    {
        return $this->remember($key, $ttl, $source, [
            'cache_null' => true,
            'null_ttl' => $nullTtl,
            'suppress_exceptions' => true,
        ]);
    }

/** @return bool */
    public function set(string $key, $value, int $ttl = 0)
    {
        $this->expiryCache[$key] = $ttl > 0 ? time() + $ttl : 0;
        $ok = true;
        $hotSet = false;
        foreach ($this->layers as $layer) {
            $name = $layer->getName();
            if (self::skipLayerForKey($name, $key)) continue;
            if ($name === 'mysql' && $hotSet) {
                // 热层写入成功后，清除 MySQL 旧值而非跳过，防止脏数据复活
                try { $layer->delete($key); } catch (\Throwable $e) {}
                continue;
            }
            // 熔断器：跳过已知不可用的驱动
            if ($this->isBreakerOpen($name)) {
                if (in_array($name, ['redis', 'memcached'], true)) $this->addPendingDeletes($name, array($key));
                continue;
            }
            try {
                $r = $layer->set($key, $value, $ttl);
                if ($r && in_array($name, self::SHARED_LAYERS, true)) {
                    $hotSet = true;
                } elseif (!$r && in_array($name, ['redis', 'memcached'], true)) {
                    $this->tripBreaker($name);
                    $this->addPendingDeletes($name, array($key));
                }
                $ok = $ok && $r;
            } catch (\Throwable $e) {
                if (in_array($name, ['redis', 'memcached'], true)) {
                    $this->tripBreaker($name);
                    $this->addPendingDeletes($name, array($key));
                }
                $this->log('error', $key, $name, 0, $e->getMessage());
                $ok = false;
            }
        }
        return $ok;
    }

    /**
     * 删除缓存（所有层级）
     */
    public function delete(string $key): bool
    {
        $ok = true;
        unset($this->expiryCache[$key]);
        foreach ($this->layers as $layer) {
            $name = $layer->getName();
            if (self::skipLayerForKey($name, $key)) continue;
            if ($this->isBreakerOpen($name)) {
                // 熔断窗口内跳过网络层删除：记入待补删，防恢复后旧值复活
                if (in_array($name, ['redis', 'memcached'], true)) $this->addPendingDeletes($name, array($key));
                continue;
            }
            try {
                $r = $layer->delete($key);
                if (!$r && in_array($name, ['redis', 'memcached'], true)) {
                    $this->tripBreaker($name);
                    $this->addPendingDeletes($name, array($key)); // 删除失败即待补删
                }
                $ok = $ok && $r;
            } catch (\Throwable $e) {
                if (in_array($name, ['redis', 'memcached'], true)) {
                    $this->tripBreaker($name);
                    $this->addPendingDeletes($name, array($key));
                }
                $this->log('error', $key, $name, 0, $e->getMessage());
                $ok = false;
            }
        }
        $this->bumpLocalEpoch();
        return $ok;
    }

    /**
     * 清空所有缓存（熔断层记录 pending_clear，恢复后优先清空防旧值复活）
     */
    public function clear(): bool
    {
        $ok = true;
        $this->expiryCache = [];
        foreach ($this->layers as $layer) {
            $name = $layer->getName();
            if ($this->isBreakerOpen($name)) {
                if (in_array($name, ['redis', 'memcached'], true)) {
                    $this->markPendingClear($name);
                }
                continue;
            }
            try {
                $r = $layer->clear() && !self::driverOpFailed($layer);
                if (!$r && in_array($name, ['redis', 'memcached'], true)) {
                    $this->tripBreaker($name);
                    $this->markPendingClear($name);
                }
                $ok = $r && $ok;
            } catch (\Throwable $e) {
                if (in_array($name, ['redis', 'memcached'], true)) {
                    $this->tripBreaker($name);
                    $this->markPendingClear($name);
                }
                $ok = false;
            }
        }
        $this->bumpLocalEpoch();
        return $ok;
    }

    // ==================== Lock 管理 ====================

    private function lockFilePath(string $key): string
    {
        $dir = $this->fileLockDir !== '' ? $this->fileLockDir : './runtime/cache/locks';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        return $dir . '/mlc_' . md5($key) . '.lock';
    }

    private function acquireLock(string $key, ?int $ttl = null): bool
    {
        $ttl = ($ttl !== null && $ttl > 0) ? $ttl : $this->lockTtl;
        // 存在且未熔断的 Redis 驱动优先使用 Redis 锁；连接不可达时立即熔断并回退本机 flock，消除无意义阻塞等待
        foreach ($this->layers as $layer) {
            if ($layer instanceof RedisDriver) {
                if ($this->isBreakerOpen('redis')) {
                    break;
                }
                try {
                    $ok = $layer->lock($key, $ttl);
                    if (!$ok && self::driverOpFailed($layer)) {
                        $this->tripBreaker('redis');
                        $this->log('error', $key, 'redis', 0, 'redis lock connection failed');
                        break;
                    }
                    $this->lockMode[$key] = 'redis';
                    return $ok;
                } catch (\Throwable $e) {
                    $this->tripBreaker('redis');
                    $this->log('error', $key, 'redis', 0, $e->getMessage());
                    break;
                }
            }
        }
        // 无 Redis 或 Redis 已熔断：回退站点私有目录 flock（'c' 模式且解锁不 unlink，避免 inode 竞态）
        $tmp = $this->lockFilePath($key);
        $fp = @fopen($tmp, 'c');
        if ($fp) {
            if (@flock($fp, LOCK_EX | LOCK_NB)) {
                $this->lockFp[$key] = $fp;
                $this->lockMode[$key] = 'file';
                return true;
            }
            @fclose($fp);
        }
        return false;
    }

    /** @var array 锁资源跟踪 */
    private $lockFp = [];
    /** @var array 每个锁的获取机制（redis/file），释放必须与获取同机制 */
    private $lockMode = [];

    private function releaseLock(string $key): bool
    {
        $mode = $this->lockMode[$key] ?? '';
        $released = false;
        if ($mode === 'redis') {
            foreach ($this->layers as $layer) {
                if ($layer instanceof RedisDriver) { $released = $layer->unlock($key); break; }
            }
        } elseif (isset($this->lockFp[$key])) {
            @flock($this->lockFp[$key], LOCK_UN);
            @fclose($this->lockFp[$key]);
            unset($this->lockFp[$key]);
            $released = true;
        }
        unset($this->lockMode[$key]);
        return $released;
    }

    /**
     * 基于缓存驱动的分布式锁（R7 能力补全）：优先 Redis 的 `SET NX EX` + 唯一 token CAS 释放；
     * 无 Redis 驱动时退回本机 flock（仅单节点有效）。
     * 用法：if (cache_lock('build_x', 30)) { try { ... } finally { cache_unlock('build_x'); } }
     * @return bool true=已加锁
     */
    public function lock(string $key, int $ttl = 0): bool
    {
        return $this->acquireLock('_mlock:' . $key, $ttl > 0 ? $ttl : $this->lockTtl);
    }

    /** 释放本请求持有的缓存锁（仅删自己 token 对应的键，见 RedisDriver::unlock）；返回是否真正释放 */
    public function unlock(string $key): bool
    {
        return $this->releaseLock('_mlock:' . $key);
    }

    // ==================== 回填机制 ====================

    /** 未知返回 null，已过期返回 -1；有限 TTL 按秒级截止时间扣除已消耗寿命。 */
    private function backfillTtl(string $key): ?int
    {
        if (!array_key_exists($key, $this->expiryCache)) return null;
        $expires = $this->expiryCache[$key];
        if ($expires === 0) return 0;
        $remaining = (int)$expires - time();
        return $remaining > 0 ? $remaining : -1;
    }

    /** 回填到命中层之前；缓存命中仅回填请求内层；新源数据可显式传入 TTL 写入各层。 */
    private function backfill(string $key, $value, int $hitLayer, ?int $ttlOverride = null)
    {
        // ttlOverride 优先（用于空值标记等特殊场景），否则使用原始写入 TTL 保持一致性
        $ttl = $ttlOverride ?? $this->backfillTtl($key);
        if ($ttl === -1) return;
        $limit = ($hitLayer < 0) ? count($this->layers) : $hitLayer;
        $hotSet = false;
        for ($i = 0; $i < $limit; $i++) {
            $name = $this->layers[$i]->getName();
            // 即使本对象记录过 TTL，下层也可能已被其它请求改写。
            if ($hitLayer >= 0 && $name !== 'static') continue;
            if ($ttl === null && $name !== 'static') continue;
            if (self::skipLayerForKey($name, $key)) continue;
            if ($hitLayer < 0 && $name === 'mysql' && $hotSet) {
                try { $this->layers[$i]->delete($key); } catch (\Throwable $e) {}
                continue;
            }
            // 熔断窗口内不回填故障层（新源数据写不到该层时顺带登记 pending 补删，防止恢复后旧值遮蔽）
            if ($this->isBreakerOpen($name)) {
                if ($hitLayer < 0 && in_array($name, ['redis', 'memcached'], true)) {
                    $this->addPendingDeletes($name, array($key));
                }
                continue;
            }
            try {
                $r = $this->layers[$i]->set($key, $value, $ttl ?? 0);
                if ($hitLayer < 0 && $r && in_array($name, self::SHARED_LAYERS, true)) {
                    $hotSet = true;
                } elseif ($hitLayer < 0 && !$r && in_array($name, ['redis', 'memcached'], true)) {
                    $this->tripBreaker($name);
                    $this->addPendingDeletes($name, array($key));
                }
                $this->log('backfill', $key, $name);
            } catch (\Throwable $e) {
                if ($hitLayer < 0 && in_array($name, ['redis', 'memcached'], true)) {
                    $this->tripBreaker($name);
                    $this->addPendingDeletes($name, array($key));
                }
                $this->log('error', $key, $name, 0, $e->getMessage());
            }
        }
    }

    // ==================== 工厂 ====================

    /**
     * 按驱动名 + 配置造一个缓存驱动实例（构造期建层级用的私有工厂）。
     * 支持的类型：static（StaticCache，进程内层，无扩展依赖）、apcu、yac、redis、memcached、mysql。
     * **fail-soft 是这里的契约**：除 static 与 mysql 外都先 `extension_loaded()` 探扩展，
     * 扩展没装就返回 NULL，由调用方（层级装配处）跳过该层 ⇒ 配置里写了 redis 但机器没装 phpredis
     * 时站点照常跑，只是少一层（对应 §三.1 的驱动故障熔断口径，别改成抛异常）。
     * 未知类型（含拼错的驱动名）同样静默返回 NULL——**配错不会有任何提示**，
     * 排查层级是否符合预期要看 getReport()/调试日志，不要以为「没报错就是生效了」。
     * mysql 层走 createMysqlDriver()：复用已就绪的 `$_SERVER['db']` 连接，建不出来也只记 cache_error 日志并返回 NULL。
     * @param string $type 驱动名（小写，取证：来自 conf['cache']['multi']['layers'] 的 driver 键）
     * @param array $config 该层的配置（cachepre、host/port 等，原样透传给驱动构造函数）
     * @return CacheInterface|null 可用驱动实例；扩展缺失、类型不认识或底层连接不可用时 NULL
     */
    private function createDriver(string $type, array $config)
    {
        switch ($type) {
            case 'static':
                return new StaticCache();
            case 'apcu':
                return extension_loaded('apcu') ? new ApcuDriver($config) : null;
            case 'yac':
                return extension_loaded('yac') ? new YacDriver($config) : null;
            case 'redis':
                return extension_loaded('redis') ? new RedisDriver($config) : null;
            case 'memcached':
                return extension_loaded('memcached') ? new MemcachedDriver($config) : null;
            case 'mysql':
                return $this->createMysqlDriver($config);
            default:
                return null;
        }
    }

    /**
     * 创建 MySQL 缓存驱动（无扩展依赖，作为持久降级层）
     */
    private function createMysqlDriver(array $config)
    {
        try {
            $db = $_SERVER['db'] ?? null;
            if (!$db) return null;
            $config['db'] = $db;
            return new cache_mysql($config);
        } catch (\Throwable $e) {
            xn_log("MultiLayerCache MySQL driver create error: " . $e->getMessage(), 'cache_error');
            return null;
        }
    }

    /**
     * 判断某驱动是否已装入层级列表（按 getName() 字符串精确比对）。
     * 构造期用于：未配置 static 层时自动前插 StaticCache（§三.1 层级口径）。
     * @param string $type 驱动名（'static'/'redis'/'mysql' 等）
     * @return bool
     */
    private function hasDriver(string $type): bool
    {
        foreach ($this->layers as $layer) {
            if ($layer->getName() === $type) return true;
        }
        return false;
    }

    // ==================== 日志与统计 ====================

    /**
     * 记录一次缓存事件（命中/回填/错误/锁…），两个出口，**都受 DEBUG 门控**：
     *  1. DEBUG > 0：把事件追加进进程内静态环形数组 self::$events（超 10000 条先丢最旧一条），
     *     只给 getReport() 调试汇总消费，FPM worker 重启即清零；
     *  2. DEBUG > 1 且传了 $msg：才经 xn_log() 落 cache 通道日志（通道名不含 error ⇒ 线上 DEBUG=0 本来也不写）。
     *
     * 保留的修复记录（第六轮复审 R6-02）：原实现在**生产（DEBUG=0）下也逐事件 append**，
     * 满 10000 后每次都 array_shift（O(n) 搬移），长驻 FPM worker 每请求数百次调用累计成毫秒级无谓 CPU，
     * 而 getReport() 本来就只调试用 ⇒ 现整个记录动作挪进 DEBUG>0 分支。
     * 另：本函数原先与上层 `if ($val === null)` 各记一次同一 miss，重复分支已在上层删除。
     * ⚠ 因此**线上调用本函数是纯 no-op**，别指望靠它留审计痕迹（审计要走 LoggerService 的审计通道）。
     * @param string $event 事件名（hit/miss/set/backfill/error/giveup…，仅用于调试视图与日志文案）
     * @param string $key 缓存键
     * @param string $layer 层名（驱动 getName() 或 'lock'/'datasource' 等伪层名）
     * @param float $ms 本次操作耗时（毫秒，入数组时 round 到 2 位）
     * @param string $msg 附加说明；**非空才会写 cache 日志**（DEBUG>1 前提仍需满足）
     * @return void 无返回值
     */
    private function log(string $event, string $key, string $layer, float $ms = 0, string $msg = ''): void
    {
        // 第六轮复审修复（R6-02）：事件环形数组只在调试态（DEBUG>0）记录。
        // 生产（DEBUG=0）下原实现仍逐事件 append + 满 10000 后每次 array_shift（O(n) 搬移），
        // 长驻 FPM worker 上每个请求数百次调用累计成毫秒级无谓 CPU；且 getReport() 仅调试用。
        // 另：本行原与上层 `if ($val === null)` 重复记账同一 miss，已在上层删除重复分支。
        if (DEBUG > 0) {
            if (count(self::$events) > 10000) array_shift(self::$events);
            self::$events[] = [
                't'     => microtime(true),
                'event' => $event,
                'key'   => $key,
                'layer' => $layer,
                'ms'    => round($ms, 2),
                'msg'   => $msg,
            ];
        }
        if (DEBUG > 1 && $msg) {
            xn_log("[MultiLayerCache] {$event} {$key}@{$layer}: {$msg}", 'cache');
        }
    }

    /**
     * 记录一次 get() 命中/未命中与耗时到按秒分桶的进程内静态统计 self::$stats（跨实例、跨请求内共享，
     * 但非持久——FPM worker 重启即清零）。仅供 getReport() 调试汇总消费，不落盘。
     * @param bool  $hit 是否命中（null 视为 miss）
     * @param float $ms  本次操作耗时（毫秒）
     * @return void
     */
    private function recordStat(bool $hit, float $ms): void
    {
        $ts = time();
        if (!isset(self::$stats[$ts])) {
            self::$stats[$ts] = ['hit' => 0, 'miss' => 0, 'total_ms' => 0, 'count' => 0];
        }
        self::$stats[$ts][$hit ? 'hit' : 'miss']++;
        self::$stats[$ts]['total_ms'] += $ms;
        self::$stats[$ts]['count']++;
    }

    /**
     * 获取统计报告
     */
    public function getReport(): array
    {
        $totalHit = $totalMiss = $totalMs = $totalCount = 0;
        foreach (self::$stats as $ts => $s) {
            $totalHit   += $s['hit'];
            $totalMiss  += $s['miss'];
            $totalMs    += $s['total_ms'];
            $totalCount += $s['count'];
        }
        return [
            'layers'      => $this->layerNames,
            'total_ops'   => $totalCount,
            'hit'         => $totalHit,
            'miss'        => $totalMiss,
            'hit_ratio'   => $totalCount > 0 ? round($totalHit / $totalCount * 100, 2) : 0,
            'avg_ms'      => $totalCount > 0 ? round($totalMs / $totalCount, 2) : 0,
            'events'      => array_slice(self::$events, -100),
            'data_source' => 'callable',
        ];
    }

    public function getLayerNames(): array
    {
        return $this->layerNames;
    }
}
