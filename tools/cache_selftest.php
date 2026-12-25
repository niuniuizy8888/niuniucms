<?php
// CLI 回归：只使用内存替身，不读取站点配置或写入站点数据库。
namespace App\Repository {
    class RepositoryFactory {
        public static $rows = array();
        public static $fail = false;
        public static function table($table, $key) { return new self(); }
        public function findOne($cond) { return self::$rows[$cond['k']] ?? null; }
        public function replace($row) { if (self::$fail) return false; self::$rows[$row['k']] = $row; return 0; }
        public function delete($cond) { if (self::$fail) return false; unset(self::$rows[$cond['k']]); return 1; }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
    define('DEBUG', 0);
    define('APP_PATH', dirname(__DIR__) . '/');
    define('CORE_PATH', APP_PATH . 'core/');
    require APP_PATH . 'core/cache/CacheInterface.php';
    require APP_PATH . 'core/cache/StaticCache.php';
    require APP_PATH . 'core/cache/pool/RedisPool.php';
    require APP_PATH . 'core/cache/RedisDriver.php';
    require APP_PATH . 'core/cache/MultiLayerCache.php';
    require APP_PATH . 'core/func/misc.php';
    require APP_PATH . 'core/model/kv.php';
    require APP_PATH . 'core/model/runtime.php';
    $conf = array('cache_path' => sys_get_temp_dir() . '/nncms-cache-test-' . bin2hex(random_bytes(6)) . '/');
    mkdir($conf['cache_path'], 0700, true);
    function _SERVER($k, $default = null) { return $k === 'conf' ? $GLOBALS['conf'] : $default; }
    // PHP 8.0 的反射默认不能访问私有成员；8.1 起默认可访问，8.5 调 setAccessible() 会报弃用
    function cst_prop($class, string $name): \ReflectionProperty { $p = new \ReflectionProperty($class, $name); if (PHP_VERSION_ID < 80100) $p->setAccessible(true); return $p; }
    function cst_method($class, string $name): \ReflectionMethod { $m = new \ReflectionMethod($class, $name); if (PHP_VERSION_ID < 80100) $m->setAccessible(true); return $m; }
    function array_value($arr, $k, $default = '') { return $arr[$k] ?? $default; }
    function cache_get($k) { return $GLOBALS['suiteCache']->get($k); }
    function cache_set($k, $v, $ttl = 0) { return $GLOBALS['suiteCache']->set($k, $v, $ttl); }
    function cache_delete($k) { return $GLOBALS['suiteCache']->delete($k); }
    function cache_shared_get($k) { return $GLOBALS['suiteCache']->sharedGet($k); }
    function user_count() { return 1; }
    function video_count() { return 0; }
    function video_count_day() { return 0; }
    function art_count() { return 0; }
    function art_count_day() { return 0; }
    function online_count() { return 1; }
    function art_del() {}
    function vod_del() {}

    class TestLayer implements \CacheInterface {
        public $rows = array();
        public $ttls = array();
        public $writes = 0;
        public $reads = 0;
        private $name;
        public function __construct($name) { $this->name = $name; }
        public function getName() { return $this->name; }
        public function get(string $key) { ++$this->reads; return $this->rows[$key] ?? null; }
        public function set(string $key, $value, int $ttl = 0) { ++$this->writes; $this->rows[$key] = $value; $this->ttls[$key] = $ttl; return true; }
        public function delete(string $key) { unset($this->rows[$key]); return true; }
        public function clear() { $this->rows = array(); return true; }
        public function has(string $key) { return array_key_exists($key, $this->rows); }
        public function getMultiple(array $keys) { $out = array(); foreach ($keys as $k) $out[$k] = $this->get($k); return $out; }
        public function setMultiple(array $items, int $ttl = 0) { foreach ($items as $k => $v) $this->set($k, $v, $ttl); return true; }
        public function deleteMultiple(array $keys) { foreach ($keys as $k) $this->delete($k); return true; }
        public function increment(string $key, int $step = 1) { $v = ($this->get($key) ?? 0) + $step; $this->set($key, $v); return $v; }
        public function decrement(string $key, int $step = 1) { return $this->increment($key, -$step); }
        public function ping() { return true; }
    }
    function layers($drivers) {
        (new StaticCache())->clear();
        $cache = new MultiLayerCache(array(array('driver' => 'static')));
        $all = array_merge(array(new StaticCache()), $drivers);
        cst_prop(MultiLayerCache::class, 'layers')->setValue($cache, $all);
        cst_prop(MultiLayerCache::class, 'layerNames')->setValue($cache, array_map(function ($d) { return $d->getName(); }, $all));
        return $cache;
    }
    $pass = $fail = 0;
    function check($name, $condition) {
        global $pass, $fail;
        if ($condition) { ++$pass; } else { ++$fail; echo 'FAIL: ' . $name . PHP_EOL; }
    }
    try {
        foreach (array(false, true) as $batch) {
            $upper = new TestLayer('apcu'); $lower = new TestLayer('redis');
            $lower->set('legacy', 'value', 1); $c = layers(array($upper, $lower));
            $value = $batch ? $c->getMultiple(array('legacy'))['legacy'] : $c->get('legacy');
            check('unknown TTL value readable', $value === 'value');
            check('unknown TTL not promoted', !$upper->has('legacy'));
            $reads = $lower->reads;
            if ($batch) $c->getMultiple(array('legacy')); else $c->get('legacy');
            check('unknown TTL request memo retained', $lower->reads === $reads);
            $c->set('known', 'value', 10);
            cst_prop(MultiLayerCache::class, 'expiryCache')->setValue($c, array('known' => time() + 2));
            $upper->delete('known'); (new StaticCache())->clear();
            if ($batch) $c->getMultiple(array('known')); else $c->get('known');
            check('read hit not promoted even with local deadline', !$upper->has('known'));
            $remaining = cst_method(MultiLayerCache::class, 'backfillTtl')->invoke($c, 'known');
            check('known deadline reduced', $remaining > 0 && $remaining <= 2);
            $c->set('permanent', 'value', 0); $upper->delete('permanent'); (new StaticCache())->clear();
            if ($batch) $c->getMultiple(array('permanent')); else $c->get('permanent');
            check('cached value not promoted using possibly stale permanent metadata', !$upper->has('permanent') && $lower->get('permanent') === 'value');
        }
        $lower = new TestLayer('mysql'); $suiteCache = layers(array($lower));
        $sourceCalls = 0;
        $source = function () use (&$sourceCalls) { ++$sourceCalls; return 'source'; };
        $suiteCache->getWithSource('short_source', $source, 1);
        $suiteCache->getWithSource('short_source', $source, 1);
        check('one second source cache', $sourceCalls === 1 && $lower->ttls['short_source'] === 1);

        kv_set('test_kv', 'old'); kv_get('test_kv'); kv_set('test_kv', 'new');
        check('KV read after write', kv_get('test_kv') === 'new');
        check('KV shared refill current', kv_cache_get('test_kv') === 'new');
        (new StaticCache())->clear(); check('KV subsequent shared read', kv_cache_get('test_kv') === 'new');
        kv_delete('test_kv'); check('KV read after delete', kv_get('test_kv') === null && kv_cache_get('test_kv') === null);
        foreach (array(0, false, '', array()) as $i => $v) { kv_cache_set('falsy_' . $i, $v, 3); check('KV falsy hit ' . $i, kv_cache_get('falsy_' . $i) === $v); }
        $long = str_repeat('x', 40); kv_cache_set($long, 'long', 3); check('KV long key', kv_cache_get($long) === 'long'); kv_delete($long); check('KV long delete', kv_cache_get($long) === null);
        kv_cache_set('fail', 'old', 10); kv_get('fail'); \App\Repository\RepositoryFactory::$fail = true;
        check('KV failed write reported', kv_cache_set('fail', 'bad') === false);
        check('KV failed write keeps cache', kv_get('fail') === 'old' && kv_cache_get('fail') === 'old');
        check('KV failed delete keeps cache', kv_delete('fail') === false && kv_get('fail') === 'old');
        \App\Repository\RepositoryFactory::$fail = false;
        kv_set('setting', array('key' => 'old')); setting_get('key'); kv_set('setting', array('key' => 'new')); check('setting memo cleared', setting_get('key') === 'new');
        \App\Repository\RepositoryFactory::$fail = true; setting_set('key', 'bad'); check('setting failure keeps memo', setting_get('key') === 'new'); \App\Repository\RepositoryFactory::$fail = false;

        $v = null;
        for ($i = 0; $i < 4; ++$i) { page_cache_bump(); $next = cache_shared_get('page_content_ver'); check('every mutation bumps', $next !== null && $next !== $v); $v = $next; }
        cache_set('runtime', array('users' => 1), 0); $runtime = runtime_init();
        $snapshot = $lower->get('runtime'); $deadline = $snapshot['_expires_at'];
        check('legacy runtime obtains deadline', $deadline > time());
        $writes = $lower->writes; runtime_save(); check('read-only runtime not rewritten', $writes === $lower->writes);
        runtime_set('users+', 1); runtime_save(); $changed = $lower->get('runtime');
        check('runtime mutation persisted', $changed['users'] === 2);
        check('runtime deadline not extended', $changed['_expires_at'] === $deadline && $lower->ttls['runtime'] > 0 && $lower->ttls['runtime'] <= 300);
        $writes = $lower->writes; runtime_save(); check('unchanged runtime deduplicated', $writes === $lower->writes);
        cache_delete('runtime'); runtime_save(); check('read does not resurrect invalidated runtime', cache_get('runtime') === null);
        $state =& runtime_cache_state(); $state['expires'] = time() - 1; runtime_set('users+', 1); runtime_save(); check('expired snapshot not republished', cache_get('runtime') === null);
        class FailingRedisStub extends \RedisDriver {
            public $failOp = true;
            public $clearedCount = 0;
            public $deletedKeys = array();
            public function __construct() {}
            public function lastOpFailed(): bool { return $this->failOp; }
            public function ping(): bool { return !$this->failOp; }
            public function get(string $key) { return null; }
            public function set(string $key, $value, int $ttl = 0): bool { return !$this->failOp; }
            public function delete(string $key): bool { if ($this->failOp) return false; $this->deletedKeys[] = $key; return true; }
            public function deleteMultiple(array $keys): bool { if ($this->failOp) return false; $this->deletedKeys = array_merge($this->deletedKeys, array_values($keys)); return true; }
            public function clear(): bool { if ($this->failOp) return false; ++$this->clearedCount; return true; }
            public function lock(string $key, int $ttl = 10): bool { return false; }
            public function unlock(string $key): bool { return false; }
        }
        cst_prop(MultiLayerCache::class, 'breakerOpen')->setValue(null, array());
        cst_prop(MultiLayerCache::class, 'breakerPending')->setValue(null, array());
        cst_prop(MultiLayerCache::class, 'breakerClearPending')->setValue(null, array());
        @unlink($conf['cache_path'] . '.breaker_state.json');
        $badRedis = new FailingRedisStub();
        $fallbackMysql = new TestLayer('mysql');
        $fallbackMysql->set('hot_k', 'from_mysql', 60);
        $mlc = layers(array($badRedis, $fallbackMysql));
        check('read lastOpFailed trips redis breaker and reads fallback', $mlc->get('hot_k') === 'from_mysql');
        $openMap = cst_prop(MultiLayerCache::class, 'breakerOpen')->getValue();
        check('redis breaker opened on failed get', isset($openMap['redis']));

        // lock fallback: reset breaker, verify lock() failure with lastOpFailed falls back to local flock fast
        cst_prop(MultiLayerCache::class, 'breakerOpen')->setValue(null, array());
        @unlink($conf['cache_path'] . '.breaker_state.json');
        $t0 = microtime(true);
        $srcVal = $mlc->getWithSource('anti_bd_k', function () { return 'computed_fast'; }, 30);
        $elapsedMs = (microtime(true) - $t0) * 1000;
        check('lock outage falls back to flock without 8s backoff', $srcVal === 'computed_fast' && $elapsedMs < 500);

        // pending_clear recorded when clear() runs while breaker is open
        $mlc->clear();
        $pendingClear = cst_prop(MultiLayerCache::class, 'breakerClearPending')->getValue();
        check('clear records pending_clear for tripped redis', isset($pendingClear['redis']));
        cst_prop(MultiLayerCache::class, 'breakerOpen')->setValue(null, array());
        cst_prop(MultiLayerCache::class, 'breakerPending')->setValue(null, array());
        cst_prop(MultiLayerCache::class, 'breakerClearPending')->setValue(null, array());
        @unlink($conf['cache_path'] . '.breaker_state.json');

        // 熔断期间待补删键超过上限：改为恢复后整层清空，不得悄悄丢掉最早的键
        $overRedis = new FailingRedisStub();
        $over = layers(array($overRedis, new TestLayer('mysql')));
        $over->delete('first_key');
        for ($i = 0; $i < 3; ++$i) $over->deleteMultiple(array_map(static function ($n) use ($i) { return 'bulk_' . $i . '_' . $n; }, range(1, 200)));
        $pendingKeys = cst_prop(MultiLayerCache::class, 'breakerPending')->getValue();
        $pendingClear = cst_prop(MultiLayerCache::class, 'breakerClearPending')->getValue();
        check('pending overflow falls back to a full clear', isset($pendingClear['redis']) && empty($pendingKeys['redis']));
        $over->delete('after_overflow');
        $pendingKeys = cst_prop(MultiLayerCache::class, 'breakerPending')->getValue();
        check('no further keys queued once a clear is pending', empty($pendingKeys['redis']));
        cst_prop(MultiLayerCache::class, 'breakerOpen')->setValue(null, array());
        cst_prop(MultiLayerCache::class, 'breakerPending')->setValue(null, array());
        cst_prop(MultiLayerCache::class, 'breakerClearPending')->setValue(null, array());
        @unlink($conf['cache_path'] . '.breaker_state.json');

        // 命令行进程够不到网页进程的 APCu：它的删除必须让网页侧的本机缓存失效
        $sharedStore = new TestLayer('mysql');
        $webLocal = new TestLayer('apcu');
        $web = layers(array($webLocal, $sharedStore));
        $web->set('vod_1', 'old', 60);
        check('local layer holds the row', $webLocal->get('vod_1') === 'old');
        $cli = layers(array($sharedStore));
        cst_prop(MultiLayerCache::class, 'localLayerMissing')->setValue($cli, true);
        $cli->delete('vod_1');
        $nextRequest = layers(array($webLocal, $sharedStore));
        check('a CLI delete reaches the web process local cache', $nextRequest->get('vod_1') === null);
        $nextRequest->set('vod_2', 'kept', 60);
        $another = layers(array($webLocal, $sharedStore));
        check('local cache is not cleared again without a new CLI write', $another->get('vod_2') === 'kept' && $webLocal->get('vod_2') === 'kept');

        // #1 MultiLayerCache::remember() 单飞防击穿 + 合法 falsy 值 + 锁竞争等待命中 + 锁内双查命中 + 重入隔离
        $remLower = new TestLayer('mysql');
        $remCache = layers(array($remLower));
        foreach (array('f_false' => false, 'f_zero' => 0, 'f_empty_str' => '', 'f_empty_arr' => array()) as $fk => $fv) {
            $calls = 0;
            $v1 = $remCache->remember($fk, 60, function () use (&$calls, $fv) { ++$calls; return $fv; });
            $v2 = $remCache->remember($fk, 60, function () use (&$calls, $fv) { ++$calls; return $fv; });
            check('remember preserves falsy ' . $fk, $v1 === $fv && $v2 === $fv && $calls === 1);
        }

        $skipCalls = 0;
        $remCache->remember('skip_empty_k', 60, function () use (&$skipCalls) { ++$skipCalls; return array(); }, array('skip_empty' => true));
        $remCache->remember('skip_empty_k', 60, function () use (&$skipCalls) { ++$skipCalls; return array(); }, array('skip_empty' => true));
        check('remember skip_empty does not cache empty array', $skipCalls === 2 && !$remLower->has('skip_empty_k'));

        $emptyTtlCalls = 0;
        $remCache->remember('empty_ttl_k', 3600, function () use (&$emptyTtlCalls) { ++$emptyTtlCalls; return array(); }, array('empty_ttl' => 30));
        $remCache->remember('empty_ttl_k', 3600, function () use (&$emptyTtlCalls) { ++$emptyTtlCalls; return array(); }, array('empty_ttl' => 30));
        check('remember empty_ttl overrides TTL for empty result', $emptyTtlCalls === 1 && ($remLower->ttls['empty_ttl_k'] ?? -1) === 30);

        $nullCalls = 0;
        $n1 = $remCache->remember('null_cached_k', 60, function () use (&$nullCalls) { ++$nullCalls; return null; }, array('cache_null' => true, 'null_ttl' => 15));
        $n2 = $remCache->remember('null_cached_k', 60, function () use (&$nullCalls) { ++$nullCalls; return 'unexpected'; }, array('cache_null' => true, 'null_ttl' => 15));
        check('remember cache_null caches NULL_MARKER and skips loader', $n1 === null && $n2 === null && $nullCalls === 1 && ($remLower->ttls['null_cached_k'] ?? -1) === 15);

        // 重入保护（同键不死锁）+ 跨键嵌套 remember（无实例字段串扰）
        $reentryRes = null;
        $outerRes = $remCache->remember('outer_k', 60, function () use ($remCache, &$reentryRes) {
            $reentryRes = $remCache->remember('outer_k', 60, function () { return 'should_not_run'; });
            $inner = $remCache->remember('inner_k', 60, function () { return 'inner_ok'; });
            return 'outer:' . $inner;
        });
        check('remember guards same-key reentry and supports nested distinct keys', $reentryRes === null && $outerRes === 'outer:inner_ok');

        // 模拟锁竞争：首轮锁被 leader 占用且 leader 写完缓存 → follower 退避醒来直接命中缓存，loader=0 次
        class ContendedRedisStub extends \RedisDriver {
            public $store = array();
            public $mode = 'wait_hit';
            public $lockCalls = 0;
            public $unlockCalls = 0;
            public function __construct() {}
            public function lastOpFailed(): bool { return false; }
            public function get(string $key) { return array_key_exists($key, $this->store) ? $this->store[$key] : null; }
            public function set(string $key, $value, int $ttl = 0): bool { $this->store[$key] = $value; return true; }
            public function delete(string $key): bool { unset($this->store[$key]); return true; }
            public function deleteMultiple(array $keys): bool { foreach ($keys as $k) unset($this->store[$k]); return true; }
            public function clear(): bool { $this->store = array(); return true; }
            public function lock(string $key, int $ttl = 10): bool {
                ++$this->lockCalls;
                $targetKey = str_starts_with($key, '_sf:') ? substr($key, 4) : $key;
                if ($this->mode === 'wait_hit') {
                    $this->store[$targetKey] = 'from_leader_wait';
                    return false;
                }
                if ($this->mode === 'double_check') {
                    $this->store[$targetKey] = 'from_leader_double_check';
                    return true;
                }
                return true;
            }
            public function unlock(string $key): bool { ++$this->unlockCalls; return true; }
        }
        $sfRedis = new ContendedRedisStub();
        $sfCache = layers(array($sfRedis));
        $followerLoaderCalls = 0;
        $wVal = $sfCache->remember('sf_wait_key', 60, function () use (&$followerLoaderCalls) {
            ++$followerLoaderCalls;
            return 'from_follower';
        }, array('backoff_ms' => 5, 'max_attempts' => 3));
        check('singleflight follower hits cache after backoff without invoking loader', $wVal === 'from_leader_wait' && $followerLoaderCalls === 0 && $sfRedis->lockCalls === 1);

        $sfRedis->mode = 'double_check';
        $sfRedis->lockCalls = 0;
        $sfRedis->unlockCalls = 0;
        $dcLoaderCalls = 0;
        $dcVal = $sfCache->remember('sf_dc_key', 60, function () use (&$dcLoaderCalls) {
            ++$dcLoaderCalls;
            return 'from_follower';
        }, array('backoff_ms' => 5));
        check('singleflight double-check under lock skips loader and releases lock', $dcVal === 'from_leader_double_check' && $dcLoaderCalls === 0 && $sfRedis->lockCalls === 1 && $sfRedis->unlockCalls === 1);

        // Half-open breaker probe & pending delete/clear preservation until recovery succeeds
        $mutateBreaker = cst_method(MultiLayerCache::class, 'mutateBreakerState');
        cst_prop(MultiLayerCache::class, 'breakerOpen')->setValue(null, array());
        cst_prop(MultiLayerCache::class, 'breakerPending')->setValue(null, array());
        cst_prop(MultiLayerCache::class, 'breakerClearPending')->setValue(null, array());
        @unlink($conf['cache_path'] . '.breaker_state.json');
        $probeRedis = new FailingRedisStub();
        $probeMysql = new TestLayer('mysql');
        $probeMysql->set('probe_k', 'mysql_val', 60);
        $probeMlc = layers(array($probeRedis, $probeMysql));
        $probeMlc->get('probe_k'); // trips breaker
        $probeMlc->clear();
        // Record a delete timestamp strictly newer than pending_clear so both clear() and deleteMultiple() must flush
        $mutateBreaker->invoke($probeMlc, static function () {
            $prop = cst_prop(MultiLayerCache::class, 'breakerPending');
            $cur = $prop->getValue();
            $cur['redis']['stale_key_after_clear'] = time() + 5;
            $prop->setValue(null, $cur);
        });
        // Age trippedAt past 30s cooldown on disk + memory while Redis is STILL down
        $mutateBreaker->invoke($probeMlc, static function () {
            $prop = cst_prop(MultiLayerCache::class, 'breakerOpen');
            $prop->setValue(null, array('redis' => time() - 60));
        });
        (new StaticCache())->clear();
        $probeMlc->get('probe_k');
        $stillOpen = cst_prop(MultiLayerCache::class, 'breakerOpen')->getValue();
        $stillPending = cst_prop(MultiLayerCache::class, 'breakerPending')->getValue();
        $stillClear = cst_prop(MultiLayerCache::class, 'breakerClearPending')->getValue();
        check('failed half-open probe keeps breaker open and retains pending clear/deletes',
            isset($stillOpen['redis']) && (time() - $stillOpen['redis']) <= 5
            && isset($stillPending['redis']['stale_key_after_clear'])
            && isset($stillClear['redis']));

        // Now Redis recovers: age trippedAt past 30s cooldown again and verify probe + flush succeed before closing breaker
        $probeRedis->failOp = false;
        $mutateBreaker->invoke($probeMlc, static function () {
            $prop = cst_prop(MultiLayerCache::class, 'breakerOpen');
            $prop->setValue(null, array('redis' => time() - 60));
        });
        (new StaticCache())->clear();
        $probeMlc->get('probe_k');
        $closedOpen = cst_prop(MultiLayerCache::class, 'breakerOpen')->getValue();
        $closedPending = cst_prop(MultiLayerCache::class, 'breakerPending')->getValue();
        $closedClear = cst_prop(MultiLayerCache::class, 'breakerClearPending')->getValue();
        check('successful half-open probe flushes clear/deletes and closes breaker',
            !isset($closedOpen['redis'])
            && empty($closedPending['redis'])
            && !isset($closedClear['redis'])
            && $probeRedis->clearedCount === 1
            && in_array('stale_key_after_clear', $probeRedis->deletedKeys, true));

        // Real RedisDriver regression: non-sequential getMultiple keys, int pack/INCRBY compatibility, string '5' round-trip, legacy 'i:5;' migration, ping release
        class InMemoryRedisConn {
            public $kv = array();
            public $lastErr = null;
            public function ping() { return true; }
            public function close() {}
            public function ttl($k) { return array_key_exists($k, $this->kv) ? 60 : -2; }
            public function clearLastError() { $this->lastErr = null; }
            public function getLastError() { return $this->lastErr; }
            public function get($k) { return array_key_exists($k, $this->kv) ? $this->kv[$k] : false; }
            public function set($k, $v, $opts = null) { $this->kv[$k] = (string)$v; return true; }
            public function setex($k, $ttl, $v) { $this->kv[$k] = (string)$v; return true; }
            public function mget(array $keys) {
                $out = array();
                foreach ($keys as $k) $out[] = array_key_exists($k, $this->kv) ? $this->kv[$k] : false;
                return $out;
            }
            public function incrBy($k, $step) {
                if (!array_key_exists($k, $this->kv)) { $this->kv[$k] = (string)$step; return (int)$step; }
                if (!preg_match('/^-?\d+\z/', (string)$this->kv[$k])) {
                    $this->lastErr = 'ERR value is not an integer or out of range';
                    return false;
                }
                $next = (int)$this->kv[$k] + (int)$step;
                $this->kv[$k] = (string)$next;
                return $next;
            }
            public function decrBy($k, $step) { return $this->incrBy($k, -$step); }
            public function eval($script, $args = array(), $numKeys = 0) {
                $k = $args[0];
                $step = (int)$args[1];
                $cur = $this->kv[$k] ?? false;
                if ($cur === false) { $this->kv[$k] = (string)$step; return $step; }
                if (preg_match('/^-?\d+\z/', (string)$cur)) {
                    $n = (int)$cur + $step;
                    $this->kv[$k] = (string)$n;
                    return $n;
                }
                if (preg_match('/^i:(-?\d+);\z/', (string)$cur, $m)) {
                    $n = (int)$m[1] + $step;
                    $this->kv[$k] = (string)$n;
                    return $n;
                }
                return false;
            }
        }
        class InMemoryRedisPoolStub {
            public $conn;
            public $gets = 0;
            public $puts = 0;
            public function __construct($conn) { $this->conn = $conn; }
            public function get() { ++$this->gets; return $this->conn; }
            public function put($c) { ++$this->puts; }
        }
        $memConn = new InMemoryRedisConn();
        $memPool = new InMemoryRedisPoolStub($memConn);
        $rdRef = new \ReflectionClass(\RedisDriver::class);
        /** @var \RedisDriver $rd */
        $rd = $rdRef->newInstanceWithoutConstructor();
        cst_prop(\RedisDriver::class, 'prefix')->setValue($rd, 'nn_');
        cst_prop(\RedisDriver::class, 'pool')->setValue($rd, $memPool);

        check('RedisDriver::ping releases borrowed connection back to pool', $rd->ping() === true && $memPool->gets === $memPool->puts);
        $rd->set('cnt', 5, 60);
        check('RedisDriver::set packs int as native decimal and increments cleanly',
            $rd->get('cnt') === 5 && $rd->increment('cnt', 3) === 8 && $rd->decrement('cnt', 2) === 6 && $rd->get('cnt') === 6);
        $rd->set('num_str', '5', 60);
        check('RedisDriver::set preserves numeric string type without coercing to int', $rd->get('num_str') === '5');
        $memConn->kv['nn_legacy_cnt'] = 'i:41;';
        check('RedisDriver::increment migrates legacy serialized i:N; integer', $rd->increment('legacy_cnt', 1) === 42 && $rd->get('legacy_cnt') === 42);
        $sparseKeys = array_filter(array('miss_0', 'cnt', 'num_str'), function ($k) { return $k !== 'miss_0'; }); // keys [1=>'cnt', 2=>'num_str']
        $multiOut = $rd->getMultiple($sparseKeys);
        check('RedisDriver::getMultiple handles non-sequential array keys accurately',
            ($multiOut['cnt'] ?? null) === 6 && ($multiOut['num_str'] ?? null) === '5');
    } finally {
        $runtime = array();
        foreach (glob($conf['cache_path'] . 'locks/*') ?: array() as $lf) @unlink($lf);
        @rmdir($conf['cache_path'] . 'locks');
        @unlink($conf['cache_path'] . '.breaker_state.php');
        @unlink($conf['cache_path'] . '.breaker_state.json');
        @unlink($conf['cache_path'] . '.breaker_state.json.lock');
        @rmdir($conf['cache_path']);
    }
    echo 'RESULT: pass=' . $pass . ' fail=' . $fail . PHP_EOL;
    exit($fail ? 1 : 0);
}
