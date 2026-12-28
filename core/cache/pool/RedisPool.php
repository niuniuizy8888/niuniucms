<?php
/**
 * Redis 连接池
 * 支持：
 * - FPM 环境下数组栈管理空闲连接
 * - 消极心跳检测（空闲 >60s 时 ping() 校验）
 * - 按 host+port+db+persistent_id+maxSize+readTimeout 的 MD5 分桶隔离
 * - 读超时 read_timeout（秒，默认 1.5，限制在 0.2～30）：Redis 假死时尽快失败
 * - 持久连接支持
 */
class RedisPool
{
    /** @var array */
    private static $pools = [];
    /** @var array */
    private static $lastCheck = [];

    /** @var string */
    private $host;
    /** @var int */
    private $port;
    /** @var int */
    private $db;
    /** @var string */
    private $persistentId;
    /** @var int */
    private $maxSize;
    /** @var float 建连超时（秒） */
    private $timeout;
    /** @var float 读超时（秒） */
    private $readTimeout;
    /** @var string */
    private $auth;
    /** @var string */
    private $bucketKey;

    public function __construct(array $config, string $persistentId = '')
    {
        $this->host         = $config['host'] ?? '127.0.0.1';
        $this->port         = (int)($config['port'] ?? 6379);
        $this->db           = (int)($config['db'] ?? 0);
        $this->persistentId = $persistentId;
        $this->maxSize      = (int)($config['pool_max'] ?? 10);
        $this->timeout      = (float)($config['timeout'] ?? 1.0);
        $this->readTimeout  = max(0.2, min(30.0, (float)($config['read_timeout'] ?? 1.5)));
        $this->auth         = $config['auth'] ?? '';
        // 分桶 key
        $this->bucketKey = md5("{$this->host}:{$this->port}:{$this->db}:{$this->persistentId}:{$this->maxSize}:{$this->readTimeout}");
    }

    /**
     * 从连接池获取连接
     */
    public function get(): ?Redis
    {
        $now = time();
        // 优先从空闲栈获取
        if (!empty(self::$pools[$this->bucketKey])) {
            $redis = array_pop(self::$pools[$this->bucketKey]);
            if ($redis instanceof Redis) {
                // 消极心跳检测：空闲超过 60 秒时 ping
                $lc = self::$lastCheck[$this->bucketKey] ?? 0;
                if ($now - $lc > 60) {
                    try {
                        // ⚠ 审查修复轮 C8：老 phpredis（<3.1.4）的 ping() 返回字面量 '+PONG' 而非 true，
                        //    `!== true` 会把健康连接误判坏丢弃（每 60s 重建一次连接）。
                        //    RedisDriver::ping() 的口径是 `!== false`，此处对齐：字符串形态只认 '+PONG'。
                        $pong = $redis->ping();
                        // 口径与 RedisDriver::ping() 完全统一（复核修正）：`!== false` ——
                        // phpredis 新版返回 true、老版（<3.1.4）返回 '+PONG'、Predis 返回 'PONG'，
                        // 三者都是健康；只有 false/异常才算坏（原白名单会把 'PONG' 与 multi/pipeline 态
                        // 的 Redis 对象误判为坏连接并丢弃）。
                        $ok = (false !== $pong);
                        if (!$ok) { $this->discard($redis); return $this->create(); }
                    } catch (\Throwable $e) {
                        $this->discard($redis);
                        return $this->create();
                    }
                    self::$lastCheck[$this->bucketKey] = $now;
                }
                return $redis;
            }
        }
        return $this->create();
    }

    /**
     * 归还连接到连接池
     */
    public function put(?Redis $redis): void
    {
        if (!$redis) return;
        if (count(self::$pools[$this->bucketKey] ?? []) >= $this->maxSize) {
            $redis->close();
            return;
        }
        self::$pools[$this->bucketKey][] = $redis;
    }

    /**
     * 创建新连接（优先持久连接）
     */
    private function create(): ?Redis
    {
        try {
            $redis = new Redis();
            // 读超时不设时按 default_socket_timeout（60 秒）等：Redis 假死、端口还能连上时，一次 ping 就卡一分钟。
            // 建连时就要传：pconnect() 探测池里的旧连接失败会抛异常，走不到下面的 setOption()，
            // 它新建的连接却已经进了持久连接池，下次取用时照样卡一分钟
            $connected = $this->persistentId
                ? $redis->pconnect($this->host, $this->port, $this->timeout, $this->persistentId, 0, $this->readTimeout)
                : $redis->connect($this->host, $this->port, $this->timeout, null, 0, $this->readTimeout);
            if (true !== $connected) {
                $this->discard($redis);
                return null;
            }
            // 复用的旧连接保留着上次的读超时，按本次的配置重设
            if (defined('Redis::OPT_READ_TIMEOUT')) {
                $redis->setOption(\Redis::OPT_READ_TIMEOUT, $this->readTimeout);
            }
            if ($this->auth !== '' && true !== $redis->auth($this->auth)) {
                $this->discard($redis);
                return null;
            }
            if ($this->db > 0 && true !== $redis->select($this->db)) {
                $this->discard($redis);
                return null;
            }
            self::$lastCheck[$this->bucketKey] = time();
            return $redis;
        } catch (\Throwable $e) {
            DEBUG && xn_log("RedisPool create error: " . $e->getMessage(), 'cache_error');
            return null;
        }
    }

    /** 丢弃脏连接：close() 后不做任何回收（本就不回栈，调用方紧接着会 create() 新连接）。⚠ close() 前不校验连接是否仍活着——close 在连接已断时会抛异常，正是要吞掉的对象；空 catch 是刻意的，池的自愈靠「下次 get() 拿到新连接」而非留痕。仅 get() 的失败分支（心跳 ping 非 true 或抛 Throwable）调用。@param Redis $redis 待弃连接 @return void */
    private function discard(Redis $redis): void
    {
        try { $redis->close(); } catch (\Throwable $e) {}
    }

    /**
     * 获取当前连接池统计
     */
    public function stats(): array
    {
        return [
            'bucket'    => $this->bucketKey,
            'target'    => "{$this->host}:{$this->port}/{$this->db}",
            'idle'      => count(self::$pools[$this->bucketKey] ?? []),
            'max_size'  => $this->maxSize,
        ];
    }
}
