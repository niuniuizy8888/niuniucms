<?php
/**
 * 应用服务注册表与轻量事件总线（写透镜像到 $_SERVER 以兼容历史调用点）
 */
class App
{
    /** @var array<string, mixed> 实例注册表 */
    private static $registry = array();

    /** @var array<string, array<int, callable>> 事件监听器 */
    private static $listeners = array();

    /**
     * 写透镜像白名单：仅允许受控上下文键写透到 $_SERVER，防止污染 PHP 原生键（REQUEST_URI/HTTP_* 等）。
     */
    const MIRROR_KEYS = array('db', 'cache', 'conf', 'time', 'longip', 'method', 'json', 'useragent', 'ip', 'lang');

    /**
     * 注册核心上下文实例并写透同步到 $_SERVER
     *
     * @param mixed $instance
     */
    public static function set(string $id, $instance): void
    {
        if (!in_array($id, self::MIRROR_KEYS, true)) {
            throw new \InvalidArgumentException('App 容器仅接受注册键: ' . $id);
        }
        self::$registry[$id] = $instance;
        $_SERVER[$id] = $instance;
    }

    /**
     * 获取核心上下文实例
     *
     * @return mixed
     */
    public static function get(string $id)
    {
        return self::$registry[$id] ?? null;
    }

    /**
     * 检查上下文键是否已注册
     */
    public static function has(string $id): bool
    {
        return array_key_exists($id, self::$registry);
    }

    /** 读取站点配置（优先容器注册表，兜底 $_SERVER['conf']） */
    public static function conf(): array
    {
        $c = self::$registry['conf'] ?? ($_SERVER['conf'] ?? array());
        return is_array($c) ? $c : array();
    }

    /** 读取默认数据库连接实例 */
    public static function db()
    {
        return self::$registry['db'] ?? ($_SERVER['db'] ?? null);
    }

    /** 读取默认缓存实例 */
    public static function cache()
    {
        return self::$registry['cache'] ?? ($_SERVER['cache'] ?? null);
    }

    /**
     * 从引导早期的 $_SERVER 键补迁到注册表（first-write-wins，不覆盖已有非空值）
     */
    public static function migrateFromServer(): void
    {
        foreach (self::MIRROR_KEYS as $k) {
            if (isset($_SERVER[$k]) && !isset(self::$registry[$k])) {
                self::$registry[$k] = $_SERVER[$k];
            }
        }
    }

    /**
     * 触发事件并返回最终数据
     *
     * @param mixed $data
     * @return mixed
     */
    public static function fire(string $event, $data = null)
    {
        if (!isset(self::$listeners[$event])) return $data;
        foreach (self::$listeners[$event] as $listener) {
            $result = $listener($data);
            if (null !== $result) $data = $result;
        }
        return $data;
    }

    /**
     * 注册事件监听器
     */
    public static function listen(string $event, callable $listener): void
    {
        self::$listeners[$event][] = $listener;
    }

    /**
     * 清空注册表与事件监听（测试用）
     */
    public static function flush(): void
    {
        self::$registry = array();
        self::$listeners = array();
    }
}
