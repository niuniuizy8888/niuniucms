<?php
namespace App\Service\Account\Handler;
class DualSessionHandler implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface
{
    private $ttl;

    public function __construct()
    {
        $conf = _SERVER('conf');
        $this->ttl = (int)($conf['online_hold_time'] ?? 1800);
    }

    /** @param string $path @param string $name */
    public function open($path, $name): bool { return true; }
    /**
     * SessionHandlerInterface::close 契约实现 —— 本处理器无每请求连接需释放
     * （Redis 句柄由 _sess_redis() 全局复用），恒 TRUE。
     * @return bool
     */
    public function close(): bool { return true; }

    /**
     * SessionHandlerInterface::read 实现 —— **双存储三级取数**（本处理器是会话读取的主入口）：
     *  1) Redis 快路径：键 redisKey($id) 命中即取（匿名会话留在 Redis，省一次 MySQL 查询）；
     *     值经 @unserialize（allowed_classes 为 false，**禁对象还原**，防反序列化 gadget），
     *     不是数组就当未命中继续往下；整段包 try/catch，**Redis 挂了不影响走 MySQL**。
     *  2) MySQL 慢路径：session_read($id) 裸查主行、**不自动建行**（auto-create 会给扫描器留垃圾行）；
     *     bigdata 行再从 session_data 表取真实 data（主行的 data 列是空的）。查询异常按「无行」处理。
     *  3) 全新会话：不调 sess_new 预建 MySQL 记录，**由 write() 首次写入时决定存储位置**；
     *     同时把一份全零骨架放进 $GLOBALS['g_session']。
     * 每级都会写 SessionService::$loadedFrom（'redis' / 'mysql' / 'none'）——
     * 这是 bull_session_is_empty() 与后台「非法操作」失败分类器的**判据来源**（§五 会话排障口径：
     * session_empty 要指向会话存储本身），删掉或写错这个打点会让运维方向从第一步就错。
     * 命中时同步还原 $_SESSION['uid'] / ['cid']（这两列单独建列，不进 session_encode 的 data），
     * 并把整行原始数组放进 $GLOBALS['g_session'] 供写库短路/diff 使用；**返回值只是 data 段**（给 PHP decode 用）。
     * @param string $id 会话 ID（PHP 传入）
     * @return string 会话数据原始串（session 序列化格式）；各级都没取到 = 空串（PHP 视为新会话）
     */
    #[\ReturnTypeWillChange]
    public function read($id): string
    {
        $akTag = \App\Service\Account\SessionService::authKeyTag();
        // 1. Redis 快路径（匿名 session）
        $redis = \App\Service\Account\SessionService::redis();
        if ($redis) {
            try {
                $val = $redis->get($this->redisKey($id));
                if ($val !== false) {
                    $arr = @unserialize($val, ['allowed_classes' => false]);
                    if (is_array($arr)) {
                        $raw = (string)($arr['data'] ?? '');
                        $parsed = $raw !== '' ? \App\Service\Account\SessionService::parseSessionData($raw) : array();
                        if (isset($parsed['_ak']) && !hash_equals($akTag, (string)$parsed['_ak'])) {
                            $this->delRedis($id);
                        } else {
                            \App\Service\Account\SessionService::$loadedFrom = 'redis';
                            \App\Service\Account\SessionService::$loadedSid = (string)$id;
                            if (isset($arr['uid'])) $_SESSION['uid'] = $arr['uid'];
                            if (isset($arr['cid'])) $_SESSION['cid'] = $arr['cid'];
                            $GLOBALS['g_session'] = $arr;
                            \App\Service\Account\SessionService::$initialKeys = array_keys($parsed);
                            return $raw;
                        }
                    }
                }
            } catch (\Throwable $e) {
                \App\Service\Account\SessionService::markRedisFail();
            }
        }

        // 2. MySQL 慢路径（登录 session）
        try {
            $arr = \App\Repository\RepositoryFactory::table('session', 'sid')->findOne(array('sid' => $id)); // 裸 DB 查询，不 auto-create
        } catch (\Throwable $e) {
            $arr = null;
        }
        if ($arr && is_array($arr)) {
            if (!empty($arr['bigdata'])) {
                $arr2 = \App\Repository\RepositoryFactory::table('session_data', 'sid')->findOne(array('sid' => $id));
                $arr['data'] = $arr2['data'] ?? $arr['data'];
            }
            $raw = (string)($arr['data'] ?? '');
            $parsed = $raw !== '' ? \App\Service\Account\SessionService::parseSessionData($raw) : array();
            if (isset($parsed['_ak']) && !hash_equals($akTag, (string)$parsed['_ak'])) {
                $this->delMySQL($id);
            } else {
                \App\Service\Account\SessionService::$loadedFrom = 'mysql';
                \App\Service\Account\SessionService::$loadedSid = (string)$id;
                $GLOBALS['g_session'] = $arr;
                if (isset($arr['uid'])) $_SESSION['uid'] = $arr['uid'];
                if (isset($arr['cid'])) $_SESSION['cid'] = $arr['cid'];
                \App\Service\Account\SessionService::$initialKeys = array_keys($parsed);
                return $raw;
            }
        }

        // 3. 全新 session：不调用 sess_new（避免预建 MySQL 记录），
        //    由 write() 首次写入时决定存储位置
        \App\Service\Account\SessionService::$loadedFrom = 'none'; // 服务端没有这份会话（分类器要用这个事实）
        \App\Service\Account\SessionService::$loadedSid = NULL;
        \App\Service\Account\SessionService::$initialKeys = array();
        $GLOBALS['g_session'] = [
            'sid'       => $id,
            'uid'       => 0,
            'cid'       => 0,
            'data'      => '',
            'ip'        => 0,
            'last_date' => 0,
            'url'       => '',
            'useragent' => '',
            'bigdata'   => 0,
        ];
        return '';
    }

    #[\ReturnTypeWillChange]
    /** @param string $id @param string $data */
    public function write($id, $data): bool
    {
        $time = _SERVER('time');         $longip = _SERVER('longip');         global $g_session;
        $uid = (int)_SESSION('uid');

        if ($uid > 0) {
            // 已登录 → 写入 MySQL，清理 Redis
            $this->delRedis($id);
            $cid = (int)_SESSION('cid');
            unset($_SESSION['uid'], $_SESSION['cid']);
            $data and $data = (session_status() === PHP_SESSION_ACTIVE) ? session_encode() : '';
            // 并发写覆盖竞态维护：键级合并（与 SessionService::write 同口径，严格区分 DB 错误 false 与行已删除 []）
            $cur = null;
            $curData = '';
            $curReadFailed = false;
            try {
                $curRows = \App\Repository\RepositoryFactory::table('session', 'sid')
                    ->builder()
                    ->select(array('sid', 'uid', 'cid', 'url', 'last_date', 'data', 'ip', 'useragent', 'bigdata'))
                    ->where('sid', '=', $id)
                    ->limit(1)
                    ->get();
                if ($curRows === false) {
                    $curReadFailed = true;
                } elseif (is_array($curRows) && isset($curRows[0])) {
                    $cur = $curRows[0];
                }
                if (is_array($cur)) {
                    $curData = (string)($cur['data'] ?? '');
                    if (1 == intval($cur['bigdata'] ?? 0)) {
                        $curRows2 = \App\Repository\RepositoryFactory::table('session_data', 'sid')
                            ->builder()
                            ->select(array('sid', 'data'))
                            ->where('sid', '=', $id)
                            ->limit(1)
                            ->get();
                        $curRow2 = (is_array($curRows2) && isset($curRows2[0])) ? $curRows2[0] : null;
                        $curData = (string)($curRow2['data'] ?? '');
                    }
                }
            } catch (\Throwable $e) {
                $curData = '';
                $curReadFailed = true;
            }
            // 防并发登出/踢人后会话复活：本请求启动时从 MySQL 加载的就是同一 sid，
            // 现确认库中行已被并发删除（非 DB 异常），跳过写回不再把已销毁的登录态写活。
            if (!$curReadFailed && !is_array($cur)
                && \App\Service\Account\SessionService::$loadedFrom === 'mysql'
                && \App\Service\Account\SessionService::$loadedSid === (string)$id) {
                return true;
            }
            if ($data !== '' || $curData !== '' || $uid > 0) {
                $parsedCur = \App\Service\Account\SessionService::parseSessionData($curData);
                $parsedNew = $data !== '' ? \App\Service\Account\SessionService::parseSessionData($data) : array();
                $merged = $parsedCur;
                foreach (\App\Service\Account\SessionService::$initialKeys as $initKey) {
                    if (!array_key_exists($initKey, $parsedNew)) {
                        unset($merged[$initKey]);
                    }
                }
                foreach ($parsedNew as $k => $v) {
                    $merged[$k] = $v;
                }
                $merged['_ak'] = \App\Service\Account\SessionService::authKeyTag();
                $data = $merged === $parsedCur ? $curData : \App\Service\Account\SessionService::buildSessionData($merged);
            }
            // P-9（2026-10-10 性能修复）：会话数据未变化时短路写库。
            // 登录态每请求原为 1 次合并读 + 1~2 次写（putRow/putData），只读页面也照写。
            // session_delay_update>0 且数据与库内一致且 last_date 在窗口内 ⇒ 跳过写；
            // safe_token 指纹环等安全字段变化必然使 $data 与 $curData 不一致 ⇒ 恒写，不受影响。
            $confArr = (array)_SERVER('conf');
            $delay = intval($confArr['session_delay_update'] ?? 0);
            $lastDate = is_array($cur) ? intval($cur['last_date'] ?? 0) : 0;
            $skipWrite = $delay > 0 && is_array($cur) && $data === $curData && ($time - $lastDate) < $delay;
            $arr = [
                'sid'       => $id,
                'uid'       => $uid,
                'cid'       => $cid,
                'url'       => _SERVER('REQUEST_URI') ?? '',
                'last_date' => $time,
                'data'      => $data,
                'ip'        => $longip,
                'useragent' => _SERVER('HTTP_USER_AGENT') ?? '',
                'bigdata'   => 0,
            ];
            if ($skipWrite) {
                // 只读页快速路径：url/useragent/last_date 等「不重要数据」允许延迟 $delay 秒
                // （与 config 注释口径一致）；内存 $g_session 照常更新，返回成功。
                $g_session = $arr;
                return true;
            }
            // data 字段超长处理：超过 255 字符时存入 session_data 表
            // 修复：统一走 SessionService::putRow()/putData()（列宽截断 + 失败重试 + 留痕），
            // 不再直接 session_create()——nncms_session.url char(32)/useragent char(128) 在严格模式下
            // 会 1406 静默丢主行，导致 safe_token 场景环永远读不回来（全站写操作被拒）。
            $datalen = strlen($data);
            if ($datalen > 255) {
                $arr['data'] = '';
                $arr['bigdata'] = 1;
                \App\Service\Account\SessionService::putRow($id, $arr);
                \App\Service\Account\SessionService::putData($id, $data, $time);
            } else {
                \App\Service\Account\SessionService::putRow($id, $arr);
                if (is_array($cur) && 1 == intval($cur['bigdata'] ?? 0)) {
                    try { \App\Repository\RepositoryFactory::table('session_data', 'sid')->delete(['sid' => $id]); } catch (\Throwable $e) {}
                }
            }
            $g_session = $arr;
        } else {
            // 匿名会话：仅在原会话确实从 MySQL 加载（例如登出退回匿名）时才删 MySQL，避免每次匿名访问打两条无谓 DELETE
            if (\App\Service\Account\SessionService::$loadedFrom === 'mysql') {
                $this->delMySQL($id);
            }
            $cid = (int)_SESSION('cid');
            unset($_SESSION['uid'], $_SESSION['cid']);
            $rawNew = ($data && session_status() === PHP_SESSION_ACTIVE) ? session_encode() : '';
            $parsedNew = $rawNew !== '' ? \App\Service\Account\SessionService::parseSessionData($rawNew) : array();
            \App\Service\Account\SessionService::stripTransientAnonKeys($parsedNew);
            unset($parsedNew['uid']);
            $redis = \App\Service\Account\SessionService::redis();
            $parsedCur = array();
            if ($redis && \App\Service\Account\SessionService::$loadedFrom === 'redis') {
                try {
                    $curVal = $redis->get($this->redisKey($id));
                    if ($curVal !== false) {
                        $curArr = @unserialize($curVal, ['allowed_classes' => false]);
                        if (is_array($curArr) && !empty($curArr['data'])) {
                            $parsedCur = \App\Service\Account\SessionService::parseSessionData((string)$curArr['data']);
                            \App\Service\Account\SessionService::stripTransientAnonKeys($parsedCur);
                        }
                    }
                } catch (\Throwable $e) {
                    \App\Service\Account\SessionService::markRedisFail();
                    $redis = null;
                }
            }
            $merged = $parsedCur;
            foreach (\App\Service\Account\SessionService::$initialKeys as $initKey) {
                if (!array_key_exists($initKey, $parsedNew)) {
                    unset($merged[$initKey]);
                }
            }
            foreach ($parsedNew as $k => $v) {
                $merged[$k] = $v;
            }
            unset($merged['_ak']);
            if (!empty($merged)) {
                $merged['_ak'] = \App\Service\Account\SessionService::authKeyTag();
            }
            $data = empty($merged) ? '' : \App\Service\Account\SessionService::buildSessionData($merged);
            // 全新匿名纯浏览请求（已剔除 cid/page 等瞬态渲染键）无任何有效会话数据时不落 Redis/MySQL，防爬虫/压测写放大
            if ('' === $data && \App\Service\Account\SessionService::$loadedFrom === 'none') {
                return true;
            }
            $redisSaved = false;
            if ($redis) {
                $all = [
                    'uid'       => 0,
                    'cid'       => $cid,
                    'data'      => $data,
                    'ip'        => $longip,
                    'last_date' => $time,
                    'url'       => _SERVER('REQUEST_URI') ?? '',
                    'useragent' => _SERVER('HTTP_USER_AGENT') ?? '',
                ];
                try {
                    if ($redis->setex($this->redisKey($id), $this->ttl, serialize($all))) {
                        $g_session = $all;
                        $redisSaved = true;
                    } else {
                        \App\Service\Account\SessionService::markRedisFail();
                    }
                } catch (\Throwable $e) {
                    \App\Service\Account\SessionService::markRedisFail();
                }
            }
            if (!$redisSaved && '' !== $data) {
                // Redis 不可用/写入失败时兜底走 SessionService::write()（含键级合并、bigdata>255 拆分及孤儿清理）
                $_SESSION['uid'] = 0;
                $_SESSION['cid'] = $cid;
                \App\Service\Account\SessionService::write($id, true);
                if (function_exists('xn_log')) xn_log('session_redis_unavailable_fallback_mysql sid_hash=' . substr(hash('sha256', (string)$id), 0, 12), 'session_write_error');
            }
        }
        return true;
    }

    /**
     * 上线前审计 AUTH-01：实现 validateId，使 session.use_strict_mode 真正生效。
     * 仅当服务端已有该 sid（Redis 或 MySQL）时才接受客户端提交的会话 ID，否则 PHP 换发新 ID。
     */
    public function validateId($id): bool
    {
        if (!is_string($id) || $id === '' || strlen($id) > 128 || !preg_match('#^[A-Za-z0-9,-]+$#', $id)) {
            return false;
        }
        $redis = \App\Service\Account\SessionService::redis();
        if ($redis) {
            try {
                if ($redis->exists($this->redisKey($id))) return true;
            } catch (\Throwable $e) {}
        }
        try {
            $arr = \App\Repository\RepositoryFactory::table('session', 'sid')->findOne(array('sid' => $id));
            if (is_array($arr) && !empty($arr)) return true;
        } catch (\Throwable $e) {}
        return false;
    }

    /**
     * 滑动续期：仅刷新存储侧 TTL / last_date，避免严格模式下「未改写 data」时会话被 GC。
     */
    public function updateTimestamp($id, $data): bool
    {
        return $this->write($id, $data);
    }

    #[\ReturnTypeWillChange]
    /** @param string $id */
    public function destroy($id): bool
    {
        $this->delRedis($id);
        return \App\Service\Account\SessionService::destroy($id);
    }

    #[\ReturnTypeWillChange]
    /** @param int $maxlifetime */
    public function gc($maxlifetime): int
    {
        // Redis 匿名 session 由 TTL 自动过期，无需 GC
        // MySQL 登录 session 由 PHP GC 或 sess_gc 清理
        return \App\Service\Account\SessionService::gc($maxlifetime);
    }

    /** 会话 ID 对应的 Redis 键：带站点前缀，多站共用一个 Redis 库时互不读写 */
    private function redisKey(string $id): string
    {
        return \App\Service\Account\SessionService::redisKeyPrefix() . $id;
    }

    /**
     * 删除 Redis 侧匿名会话键 redisKey($id)；Redis 不可用或命令异常一律吞掉（销毁正确性由 MySQL 侧
     * 与 Redis TTL 兜底，此处失败不阻断登出流程）。
     * @param string $id 会话 ID
     * @return void
     */
    private function delRedis(string $id): void
    {
        $redis = \App\Service\Account\SessionService::redis();
        if ($redis) {
            try { $redis->del($this->redisKey($id)); } catch (\Throwable $e) {}
        }
    }

    /**
     * 删 MySQL 侧会话。
     * 修复：原来只删主行，session_data 行留在表里成孤儿（gc 以主行为基准，永远扫不到它们），
     * 现场 91 个 data 行对 66 个主行。两张表必须一起删（与 SessionService::destroy() 同口径）。
     */
    private function delMySQL(string $id): void
    {
        try { \App\Repository\RepositoryFactory::table('session', 'sid')->delete(['sid' => $id]); } catch (\Throwable $e) {}
        try { \App\Repository\RepositoryFactory::table('session_data', 'sid')->delete(['sid' => $id]); } catch (\Throwable $e) {}
    }
}
