<?php
/**
 * Memcached 缓存驱动
 * 基于 Memcached 扩展的标准键值操作
 */
class MemcachedDriver implements CacheInterface
{
    /** @var MemcachedPool|null */
    private $pool = null;
    /** @var Memcached|null */
    private $connection = null;
    /** @var string */
    private $prefix;
    /** @var bool 清缓存时是否 flush 整个 memcached 实例（默认关：共享实例上会误伤他人，见 clear()） */
    private $flushOnClear = false;
    /** @var bool 最近一次操作是否因连接不可达或命令异常失败 */
    private $lastOpFailed = false;
    /** @var array<string,int>|null 本地共享代际前缀缓存（按秒/按请求复用，零 Memcached 额外 RTT） */
    private static $genMap = null;
    /** @var int */
    private static $genLoadedAt = 0;

    public function __construct(array $config = [])
    {
        $this->prefix = $config['cachepre'] ?? '';
        $this->flushOnClear = !empty($config['flush_on_clear']);
        $this->pool   = new MemcachedPool($config, $config['persistent_id'] ?? '');
    }

    /** 最近一次驱动调用是否发生底层连接/协议故障（区别于正常 RES_NOTFOUND miss） */
    public function lastOpFailed(): bool
    {
        return $this->lastOpFailed;
    }

    /** @return string 驱动名标识（'memcached'，工厂/熔断层按此键选路与记日志） */
    public function getName(): string { return 'memcached'; }

    private const PAYLOAD_PREFIX = 'NNS1:';

    private function genStateFile(): string
    {
        $conf = function_exists('_SERVER') ? _SERVER('conf') : null;
        $cachePath = (is_array($conf) && !empty($conf['cache_path']))
            ? (string)$conf['cache_path']
            : (defined('APP_PATH') ? APP_PATH . 'runtime/cache/' : './runtime/cache/');
        return rtrim($cachePath, '/\\') . '/.memcached_gen.json';
    }

    private function genNamespace(): string
    {
        return $this->prefix !== '' ? $this->prefix : '_default_';
    }

    private function currentGen(): int
    {
        $now = time();
        if (self::$genMap === null || (PHP_SAPI === 'cli' && $now !== self::$genLoadedAt)) {
            self::$genLoadedAt = $now;
            $file = $this->genStateFile();
            if (is_file($file)) {
                $raw = @file_get_contents($file);
                $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
                self::$genMap = is_array($decoded) ? $decoded : [];
            } else {
                self::$genMap = [];
            }
        }
        return max(0, (int)(self::$genMap[$this->genNamespace()] ?? 0));
    }

    private function bumpGen(): bool
    {
        $file = $this->genStateFile();
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
        $lockFp = @fopen($file . '.lock', 'c');
        if ($lockFp) {
            @flock($lockFp, LOCK_EX);
        }
        try {
            $map = [];
            if (is_file($file)) {
                $raw = @file_get_contents($file);
                $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
                if (is_array($decoded)) $map = $decoded;
            }
            $ns = $this->genNamespace();
            $map[$ns] = max(0, (int)($map[$ns] ?? 0)) + 1;
            $json = json_encode($map);
            $tmp = $file . '.' . getmypid() . '.' . bin2hex(random_bytes(6)) . '.tmp';
            $ok = false;
            if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
                $ok = @rename($tmp, $file);
                if (!$ok) {
                    $ok = @copy($tmp, $file);
                    @unlink($tmp);
                }
            } else {
                @unlink($tmp);
            }
            if ($ok) {
                self::$genMap = $map;
                self::$genLoadedAt = time();
            }
            return $ok;
        } finally {
            if ($lockFp) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
        }
    }

    private function physicalKey(string $key): string
    {
        $gen = $this->currentGen();
        $effPre = $gen > 0 ? ($this->prefix . 'g' . $gen . ':') : $this->prefix;
        $k = $effPre . $key;
        if (strlen($k) <= 250 && !preg_match('/[\x00-\x20\x7F]/', $k)) return $k;
        // 超过 250 字节或含空白/控制字符的键统一哈希，防止 RES_BAD_KEY_PROVIDED 触发自锁熔断
        $suffix = '_' . md5(($gen > 0 ? ('g' . $gen . ':') : '') . $key);
        $cleanPre = (string)preg_replace('/[\x00-\x20\x7F]/', '_', $effPre);
        $head = substr($cleanPre, 0, max(0, 250 - strlen($suffix)));
        return $head . $suffix;
    }

    /** Memcached 协议规定 >30 天（2592000s）的过期值必须以 Unix 时间戳传递 */
    private function normalizeExpiry(int $ttl): int
    {
        if ($ttl <= 0) return 0;
        return $ttl > 2592000 ? (time() + $ttl) : $ttl;
    }

    /** PHP 侧显式序列化：整数直存兼容 increment/decrement，其余封包避免扩展层对象反序列化 */
    private function packValue($value)
    {
        if (is_int($value)) return $value;
        return self::PAYLOAD_PREFIX . serialize($value);
    }

    /** PHP 侧安全解包：强制 allowed_classes=false，阻断反序列化对象注入 */
    private function unpackValue($raw)
    {
        if (is_string($raw) && 0 === strncmp($raw, self::PAYLOAD_PREFIX, 5)) {
            $body = substr($raw, 5);
            $val = @unserialize($body, ['allowed_classes' => false]);
            if ($val === false && $body !== 'b:0;') return null;
            return $val;
        }
        return is_object($raw) ? null : $raw;
    }

    /** @return Memcached|null */
    private function conn()
    {
        if ($this->connection) return $this->connection;
        $this->connection = $this->pool !== null ? $this->pool->get() : null;
        return $this->connection;
    }

    /** @return void */
    private function release()
    {
        if ($this->connection) {
            if ($this->pool !== null) {
                $this->pool->put($this->connection);
            }
            $this->connection = null;
        }
    }

    /**
     * 读单键（带 prefix）。
     * ⚠ 故障归一修复（审查）：旧实现只把 RES_NOTFOUND 归 miss，连接失败/超时等其它错误码
     *   会返回扩展给的 false ⇒ 上层 MultiLayerCache 把 false 当「合法缓存值」**命中并回填**
     *   （可回填进 apcu 且永不过期）——全站读到假值、读路径还不触发熔断。现只有
     *   RES_SUCCESS 才算命中（false 是合法缓存值，结果码可区分），其余一切归 null=miss。
     * @param string $key 逻辑键
     * @return mixed 命中值（可为 false）；未命中或任何驱动故障为 null
     */
    public function get(string $key)
    {
        $this->lastOpFailed = false;
        $mem = $this->conn(); if (!$mem) { $this->lastOpFailed = true; return null; }
        try {
            $k = $this->physicalKey($key);
            $val = $mem->get($k);
            $code = $mem->getResultCode();
            if ($code === \Memcached::RES_SUCCESS) return $this->unpackValue($val);
            if ($code !== \Memcached::RES_NOTFOUND) $this->lastOpFailed = true;
            return null;
        } catch (\Throwable $e) {
            $this->lastOpFailed = true;
            return null;
        } finally { $this->release(); }
    }

    /**
     * 写键值（cachepre 前缀拼接后经 PHP 侧安全封包写入 Memcached）。
     * @param string $key 逻辑键（自动加 prefix）
     * @param mixed $value 任意可序列化值
     * @param int $ttl 存活秒数；<=0 归一为 0=永不过期，>30 天自动转为 Unix 时间戳
     * @return bool 取不到池连接或 set 失败 false
     */
    public function set(string $key, $value, int $ttl = 0): bool
    {
        $this->lastOpFailed = false;
        $mem = $this->conn(); if (!$mem) { $this->lastOpFailed = true; return false; }
        try {
            $exp = $this->normalizeExpiry($ttl);
            $ok = $mem->set($this->physicalKey($key), $this->packValue($value), $exp);
            if (!$ok) $this->lastOpFailed = true;
            return $ok;
        } catch (\Throwable $e) {
            $this->lastOpFailed = true;
            return false;
        } finally { $this->release(); }
    }

    /**
     * 删除单键（带 prefix）。
     * @param string $key 逻辑键
     * @return bool 连接不可用或服务端报错为 false；键不存在仍为 true
     */
    public function delete(string $key): bool
    {
        $this->lastOpFailed = false;
        $mem = $this->conn(); if (!$mem) { $this->lastOpFailed = true; return false; }
        try {
            if ($mem->delete($this->physicalKey($key))) return true;
            $code = $mem->getResultCode();
            $ok = ($code === \Memcached::RES_NOTFOUND || $code === \Memcached::RES_SUCCESS);
            if (!$ok) $this->lastOpFailed = true;
            return $ok;
        } catch (\Throwable $e) {
            $this->lastOpFailed = true;
            return false;
        } finally { $this->release(); }
    }

    /**
     * 清空缓存。默认不 flush 整个实例（避免误清同实例其它应用），改为递增本地共享代际前缀版本号，
     * 使本前缀下的旧键立即整体失效且无需逐次读写向 Memcached 额外发 get；
     * 显式开启 flush_on_clear 时同步执行实例级 flush。
     * @return bool
     */
    public function clear(): bool
    {
        $this->lastOpFailed = false;
        if (empty($this->flushOnClear)) {
            return $this->bumpGen();
        }
        $mem = $this->conn(); if (!$mem) { $this->lastOpFailed = true; return false; }
        try {
            $ok = $mem->flush();
            if (!$ok) $this->lastOpFailed = true;
            $this->bumpGen();
            return $ok;
        } catch (\Throwable $e) {
            $this->lastOpFailed = true;
            return false;
        } finally { $this->release(); }
    }

    /**
     * 键存在性判断——实现为 get() !== null：多发一次网络往返，且值为 NULL 的键会被判不存在。
     * @param string $key 逻辑键
     * @return bool
     */
    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    /**
     * 批量读（getMulti 一次往返，键经 physicalKey 归一、结果映射回原键名）。
     * @param array $keys 逻辑键列表
     * @return array 原键 => 值；未命中的键值为 null；无连接时全部 null（array_fill_keys）
     */
    public function getMultiple(array $keys): array
    {
        $this->lastOpFailed = false;
        if (empty($keys)) return [];
        $mem = $this->conn(); if (!$mem) { $this->lastOpFailed = true; return array_fill_keys($keys, null); }
        try {
            $map = array();
            foreach ($keys as $k) {
                $map[$k] = $this->physicalKey($k);
            }
            $vals = $mem->getMulti(array_values($map));
            $code = $mem->getResultCode();
            $endCode = defined('Memcached::RES_END') ? \Memcached::RES_END : \Memcached::RES_SUCCESS;
            if ($vals === false || !in_array($code, [\Memcached::RES_SUCCESS, \Memcached::RES_NOTFOUND, $endCode], true)) {
                $this->lastOpFailed = true;
                return array_fill_keys($keys, null);
            }
            $result = [];
            foreach ($map as $k => $pk) {
                $result[$k] = (is_array($vals) && array_key_exists($pk, $vals)) ? $this->unpackValue($vals[$pk]) : null;
            }
            return $result;
        } catch (\Throwable $e) {
            $this->lastOpFailed = true;
            return array_fill_keys($keys, null);
        } finally { $this->release(); }
    }

    /**
     * 批量写（setMulti 一次往返，键经 physicalKey 归一）。
     * @param array $items 逻辑键 => 值
     * @param int $ttl 存活秒数；<=0 归一 0=永不过期，>30 天自动转为 Unix 时间戳
     * @return bool 无连接或 setMulti 失败 false
     */
    public function setMultiple(array $items, int $ttl = 0): bool
    {
        $this->lastOpFailed = false;
        if (empty($items)) return true;
        $mem = $this->conn(); if (!$mem) { $this->lastOpFailed = true; return false; }
        try {
            $prefixed = [];
            foreach ($items as $k => $v) {
                $prefixed[$this->physicalKey($k)] = $this->packValue($v);   // 同 get()/set()/delete() 的键口径
            }
            $ok = $mem->setMulti($prefixed, $this->normalizeExpiry($ttl));
            if (!$ok) $this->lastOpFailed = true;
            return $ok;
        } catch (\Throwable $e) {
            $this->lastOpFailed = true;
            return false;
        } finally { $this->release(); }
    }

    /**
     * 批量删（deleteMulti，键加 prefix）。
     * @param array $keys 逻辑键列表
     * @return bool 全部成功（含键不存在）为 true；无连接或任一结果码为故障 false；空列表短路 true
     */
    public function deleteMultiple(array $keys): bool
    {
        $this->lastOpFailed = false;
        if (empty($keys)) return true; // 空列表短路（与 RedisDriver 同口径，省一次往返）
        $mem = $this->conn(); if (!$mem) { $this->lastOpFailed = true; return false; }
        try {
            $prefixed = array_map(function($k) { return $this->physicalKey($k); }, $keys);
            $r = $mem->deleteMulti($prefixed);
            if (is_array($r)) {
                foreach ($r as $code) {
                    if ($code !== true && $code !== \Memcached::RES_NOTFOUND) {
                        $this->lastOpFailed = true;
                        return false;
                    }
                }
                return true;
            }
            $ok = (bool)$r;
            if (!$ok) $this->lastOpFailed = true;
            return $ok;
        } catch (\Throwable $e) {
            $this->lastOpFailed = true;
            return false;
        } finally { $this->release(); }
    }

    /**
     * 原子自增（服务端操作，键经 physicalKey 归一）。
     * @param string $key 逻辑键（须已存在且值为数值，否则扩展返回 false——无「不存在则初始化」语义）
     * @param int $step 增量
     * @return int|false 新值；无连接或键不可增为 false
     */
    public function increment(string $key, int $step = 1)
    {
        $mem = $this->conn(); if (!$mem) return false;
        try { return $mem->increment($this->physicalKey($key), $step); } finally { $this->release(); }
    }

    /**
     * 原子自减（服务端操作，键经 physicalKey 归一；键须已存在，同 increment 的失败语义）。
     * @param string $key 逻辑键
     * @param int $step 减量
     * @return int|false 新值；无连接或键不可减为 false
     */
    public function decrement(string $key, int $step = 1)
    {
        $mem = $this->conn(); if (!$mem) return false;
        try { return $mem->decrement($this->physicalKey($key), $step); } finally { $this->release(); }
    }

    /**
     * 健康探测：借连接发 getVersion，按结果码 RES_SUCCESS 判定服务可达。
     * 任何 Throwable（连接池异常等）吞掉返回 false。
     * ⚠ 连接泄漏已修：原实现借了 $this->conn() 却**没有** finally release()（本类其余方法都有），
     *   每 ping 一次就从池里吞掉一条连接；当前全仓无调用点（MultiLayerCache 熔断走异常计数），
     *   故未爆——一旦接入健康检查就会耗尽池。现与同族一致归还。
     * @return bool
     */
    public function ping(): bool
    {
        try {
            $mem = $this->conn(); if (!$mem) return false;
            $vers = $mem->getVersion();
            return $mem->getResultCode() === Memcached::RES_SUCCESS;
        } catch (\Throwable $e) { return false; } finally { $this->release(); }
    }
}
