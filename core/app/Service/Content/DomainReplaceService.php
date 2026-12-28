<?php
namespace App\Service\Content;

/**
 * 域名替换执行器（新增）
 *
 * **唯一执行口径**：本地把 `play_url` / `pic` 里的老域名就地替换成新域名。
 * 三个调用方共用本类，保证「谁点的、怎么触发的」都一样：
 *   ① 站点机器通道 `api.php?route=replace`（token 鉴权）—— 给外部/脚本用；
 *   ② 后台「设置 → 地址替换」的「执行替换」按钮 —— **本地先执行**，再上报商店；
 *   ③ 后台「从商店拉取并应用」—— 逐条按商店记录调用。
 *
 * 为什么后台按钮不"HTTP 回环打自己的 api.php"：本站自己的地址多是内网/回环
 * （实测 192.0.2.100:8744），而全站出站闸 `outbound_url_safe()` 对私网/回环是**硬拦**的
 * （防 SSRF，红线不允许绕过）⇒ 回环请求会被自己的安全闸挡下。故后台与 api.php
 * **直接调用同一个服务方法**：代码路径完全相同，且不引入回环、DNS 依赖与双份超时预算。
 *
 * 安全口径（与接收链 `api.php?route=store_push` 逐字一致）：
 *   · 列名硬编码白名单（play → `play_url`，pic/img → `pic`），不接受外部传入列名；其他 type 直接拒绝，只有留空按 play；
 *   · 域名格式闸 `^[A-Za-z0-9.-]+(:\d+)?$`（只允许域名与可选端口）；
 *   · old === new 直接拒绝；全部走预编译绑定参数（REPLACE/LIKE 均绑定值）；
 *   · 每次调用 `set_time_limit()` 单独放宽执行时限（大表 REPLACE 可能很慢），
 *     上限 1800 秒、下限 5 秒，避免被拿来当"无限执行"入口。
 */
class DomainReplaceService
{
    /** 允许的 type → 列名（白名单，禁外部传列名） */
    const COLUMNS = array('play' => 'play_url', 'pic' => 'pic');

    /** 超时上下限（秒） */
    const TIMEOUT_MIN = 5;
    const TIMEOUT_MAX = 1800;
    const TIMEOUT_DEFAULT = 300;

    /**
     * 域名格式闸：只允许域名 + 可选端口（不含 scheme/路径/空格）
     */
    public static function validDomain($d): bool
    {
        if (!is_string($d) || '' === $d || strlen($d) > 259) return false;
        // 要求有效域名（含至少一个点且每段符合 DNS 标签规则）或合法 IPv4，允许可选 :1-65535 端口
        $host = $d;
        if (preg_match('/^([^:]+):(\d{1,5})$/D', $d, $m)) {
            $host = $m[1];
            $port = (int)$m[2];
            if ($port < 1 || $port > 65535) return false;
        } elseif (str_contains($d, ':')) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return true;
        }
        return 1 === preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/D', $host);
    }

    /**
     * 归一化超时参数（秒）
     */
    public static function normalizeTimeout($t): int
    {
        $t = intval($t);
        if ($t <= 0) return self::TIMEOUT_DEFAULT;
        return max(self::TIMEOUT_MIN, min(self::TIMEOUT_MAX, $t));
    }

    public static function replaceUrlAuthority(string $url, string $old, string $new): string
    {
        $trimmed = trim($url);
        // 浏览器把 \ 当成 /，真正的主机在它前面：https://other.com\.old.com/ 访问的是 other.com
        if ($trimmed === '' || !preg_match('#^((?:https?:)?//)([^/?\#\\\\]+)(.*)$#is', $trimmed, $m)) {
            return $url;
        }
        $prefix = $m[1];
        $authority = $m[2];
        $rest = $m[3];
        $userInfo = '';
        $hostPort = $authority;
        $atPos = strrpos($authority, '@');
        if ($atPos !== false) {
            $userInfo = substr($authority, 0, $atPos + 1);
            $hostPort = substr($authority, $atPos + 1);
        }
        $oldLower = strtolower($old);
        if (str_contains($oldLower, ':')) {
            $oldHostPart = substr($oldLower, 0, (int)strpos($oldLower, ':'));
            $isIpOld = (false !== filter_var($oldHostPart, FILTER_VALIDATE_IP));
            $hpLower = strtolower($hostPort);
            if ($hpLower === $oldLower) {
                $newHostPort = $new;
            } elseif (!$isIpOld && str_ends_with($hpLower, '.' . $oldLower)) {
                $subPrefix = substr($hostPort, 0, strlen($hostPort) - strlen($oldLower));
                if (!self::validSubPrefix($subPrefix)) return $url;
                $newHostPort = $subPrefix . $new;
            } else {
                return $url;
            }
        } else {
            $uHost = $hostPort;
            $uPort = '';
            if (preg_match('/^([^:]+):(\d{1,5})$/D', $hostPort, $pm)) {
                $uHost = $pm[1];
                $uPort = $pm[2];
            }
            $uHostLower = strtolower($uHost);
            $isIpOld = (false !== filter_var($oldLower, FILTER_VALIDATE_IP));
            if ($uHostLower === $oldLower) {
                $mappedHost = $new;
            } elseif (!$isIpOld && str_ends_with($uHostLower, '.' . $oldLower)) {
                $subPrefix = substr($uHost, 0, strlen($uHost) - strlen($oldLower));
                if (!self::validSubPrefix($subPrefix)) return $url;
                $mappedHost = $subPrefix . $new;
            } else {
                return $url;
            }
            $newHostPort = (str_contains($new, ':') || $uPort === '') ? $mappedHost : ($mappedHost . ':' . $uPort);
        }
        $rebuilt = $prefix . $userInfo . $newHostPort . $rest;
        return $trimmed === $url ? $rebuilt : str_replace($trimmed, $rebuilt, $url);
    }

    /** 子域名前缀（形如 `v2.`、`a.b.`）的每一段都要是合法 DNS 标签；`.old.com`、`a..old.com`、`-a.old.com` 不是子域名 */
    private static function validSubPrefix(string $subPrefix): bool
    {
        // 只去掉与主域之间的那一个点：用 rtrim 会把 `a..` 也当成合法的 `a`
        return 1 === preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/D', substr($subPrefix, 0, -1));
    }

    public static function replaceFieldValue(string $val, string $type, string $old, string $new): string
    {
        if ($val === '' || stripos($val, $old) === false) {
            return $val;
        }
        if ($type === 'pic') {
            return self::replaceUrlAuthority($val, $old, $new);
        }
        $groups = explode('$$$', $val);
        $gChanged = false;
        foreach ($groups as $gi => $group) {
            if (stripos($group, $old) === false) continue;
            $eps = explode('#', $group);
            $eChanged = false;
            foreach ($eps as $ei => $ep) {
                if (stripos($ep, $old) === false) continue;
                $parts = explode('$', $ep);
                $pChanged = false;
                $inUrl = false;
                foreach ($parts as $pi => $part) {
                    if (preg_match('#^(?:https?:)?//#i', ltrim($part))) {
                        $inUrl = true;
                        $replaced = self::replaceUrlAuthority($part, $old, $new);
                        if ($replaced !== $part) {
                            $parts[$pi] = $replaced;
                            $pChanged = true;
                        }
                    }
                    // 进了地址的查询串，后面的 $https://… 都是参数值，不是另一个地址
                    if ($inUrl && str_contains($part, '?')) break;
                }
                if ($pChanged) {
                    $eps[$ei] = implode('$', $parts);
                    $eChanged = true;
                }
            }
            if ($eChanged) {
                $groups[$gi] = implode('#', $eps);
                $gChanged = true;
            }
        }
        return $gChanged ? implode('$$$', $groups) : $val;
    }

    /**
     * 执行一条替换
     *
     * @param array $p old_domain / new_domain / type(play|pic|img，留空为 play) / timeout(秒，选填)
     * @return array {code:0|−1, msg:string, updated:int, col:string, old:string, new:string, timeout:int}
     */
    public static function run(array $p): array
    {
        $rawType = $p['type'] ?? '';
        $rawType = is_scalar($rawType) ? strtolower(trim((string)$rawType)) : 'invalid';
        $type = array('' => 'play', 'play' => 'play', 'pic' => 'pic', 'img' => 'pic')[$rawType] ?? '';
        $old = isset($p['old_domain']) ? trim((string)$p['old_domain']) : '';
        $new = isset($p['new_domain']) ? trim((string)$p['new_domain']) : '';
        $timeout = self::normalizeTimeout($p['timeout'] ?? 0);

        if ('' === $type) {
            return array('code' => -1, 'msg' => '替换类型无效（仅支持 play、pic、img）',
                'updated' => 0, 'col' => '', 'old' => $old, 'new' => $new, 'timeout' => $timeout);
        }
        if (!self::validDomain($old) || !self::validDomain($new)) {
            return array('code' => -1, 'msg' => '域名格式非法（只允许字母数字点横线，可带端口；不含 http:// 与路径）',
                'updated' => 0, 'col' => '', 'old' => $old, 'new' => $new, 'timeout' => $timeout);
        }
        if (strtolower($old) === strtolower($new)) {
            return array('code' => -1, 'msg' => '新旧域名相同，无需替换',
                'updated' => 0, 'col' => '', 'old' => $old, 'new' => $new, 'timeout' => $timeout);
        }
        $db = _SERVER('db');
        if (!$db) {
            return array('code' => -1, 'msg' => '数据库不可用', 'updated' => 0, 'col' => '', 'old' => $old, 'new' => $new, 'timeout' => $timeout);
        }
        $col = self::COLUMNS[$type];
        $vod = $db->tablepre . 'vod';
        $dryRun = !empty($p['dry_run']);

        if (function_exists('set_time_limit')) {
            @set_time_limit($timeout);
        }

        $pdo = method_exists($db, 'connect') ? $db->connect() : null;
        $lockName = '';
        $isMysql = ($pdo instanceof \PDO)
            ? (strtolower((string)$pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)) === 'mysql')
            : (stripos((string)($db->type ?? 'mysql'), 'mysql') !== false);
        if (!$dryRun && $pdo instanceof \PDO && $isMysql) {
            try {
                $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
                $lockName = 'collect_vod_' . substr(hash('sha256', $db->tablepre . $dbName), 0, 32);
                $lkStmt = $pdo->prepare('SELECT GET_LOCK(?, 30)');
                $lkStmt->execute(array($lockName));
                if ((int)$lkStmt->fetchColumn() !== 1) {
                    return array('code' => -1, 'failed' => true, 'msg' => '当前有采集或替换任务正在执行，请稍后重试',
                        'updated' => 0, 'col' => $col, 'old' => $old, 'new' => $new, 'timeout' => $timeout);
                }
            } catch (\Throwable $e) {
                return array('code' => -1, 'failed' => true, 'msg' => '获取替换锁失败，请稍后重试',
                    'updated' => 0, 'col' => $col, 'old' => $old, 'new' => $new, 'timeout' => $timeout);
            }
        }

        // 有真实连接时，读、写、事务都直接用上面持锁的这一条主库连接：驱动的 prepare_execute 在读写分离下会读到
        // 落后的从库，断线后还会换一条没有锁的连接继续。约定与它相同：失败记日志并返回 false。
        $execute = static function (string $sql, array $args) use ($pdo, $db) {
            if (!$pdo instanceof \PDO) return $db->prepare_execute($sql, $args);
            try {
                $stmt = $pdo->prepare($sql);
                return $stmt && $stmt->execute($args) ? $stmt : false;
            } catch (\PDOException $e) {
                $db->error($e->getCode(), $e->getMessage());
                return false;
            }
        };
        $tx = $pdo instanceof \PDO ? $pdo : (method_exists($db, 'beginTransaction') ? $db : null);
        $qVid = self::quoteIdent($db, 'vid');
        $qCol = self::quoteIdent($db, $col);
        $qVod = self::quoteIdent($db, $vod);

        $likeEscaped = '%' . strtr($old, array('!' => '!!', '%' => '!%', '_' => '!_')) . '%';
        $lastVid = 0;
        $updated = 0;
        $samples = array();
        try {
            while (true) {
                $selStmt = $execute(
                    "SELECT {$qVid}, {$qCol} FROM {$qVod} WHERE {$qVid} > ? AND {$qCol} LIKE ? ESCAPE '!' ORDER BY {$qVid} ASC LIMIT 500",
                    array($lastVid, $likeEscaped)
                );
                if (!$selStmt) {
                    return array('code' => -1, 'failed' => true, 'msg' => 'SQL 执行失败（详见 runtime/log 的 sql 错误通道）',
                        'updated' => $updated, 'col' => $col, 'old' => $old, 'new' => $new, 'timeout' => $timeout);
                }
                $rows = $selStmt->fetchAll(\PDO::FETCH_ASSOC);
                if (empty($rows)) break;
                $batchUpdates = array();
                $batchOrig = array();
                foreach ($rows as $row) {
                    $vid = (int)$row['vid'];
                    $lastVid = $vid;
                    $origVal = (string)($row[$col] ?? '');
                    $nextVal = self::replaceFieldValue($origVal, $type, $old, $new);
                    if ($nextVal === $origVal) continue;
                    // pic 列为 varchar(1024)，替换后若超出列宽跳过并记日志，避免严格模式 1406 拖垮整批
                    if ($col === 'pic' && mb_strlen($nextVal, 'UTF-8') > 1024) {
                        if (function_exists('xn_log')) xn_log('domain_replace skipped pic >1024 chars vid=' . $vid, 'domain_replace_error');
                        continue;
                    }
                    if ($dryRun) {
                        $updated++;
                        if (count($samples) < 10) {
                            $samples[] = array(
                                'vid' => $vid,
                                'before' => mb_substr($origVal, 0, 160, 'UTF-8'),
                                'after' => mb_substr($nextVal, 0, 160, 'UTF-8'),
                            );
                        }
                    } else {
                        $batchUpdates[$vid] = $nextVal;
                        $batchOrig[$vid] = $origVal;
                    }
                }
                if (!$dryRun && !empty($batchUpdates)) {
                    $inTx = false;
                    $batchUpdated = 0;
                    try {
                        // 调用方已经开着事务时不另开，由它提交
                        $inTx = $tx && !$tx->inTransaction() && $tx->beginTransaction();
                        foreach ($batchUpdates as $uVid => $uVal) {
                            // 带上读到的原值：读出之后被编辑或采集改过的行不覆盖，留给下一次替换
                            $upStmt = $execute(
                                "UPDATE {$qVod} SET {$qCol} = ? WHERE {$qVid} = ? AND {$qCol} = ?",
                                array($uVal, $uVid, $batchOrig[$uVid])
                            );
                            if (!$upStmt) throw new \RuntimeException('vod update failed vid=' . $uVid);
                            $batchUpdated += max(0, intval($upStmt->rowCount()));
                        }
                        if ($inTx && !$tx->commit()) throw new \RuntimeException('事务提交失败');
                    } catch (\Throwable $e) {
                        if ($inTx) {
                            try { if ($tx->inTransaction()) $tx->rollBack(); } catch (\Throwable $ignored) {}
                        } else {
                            $updated += $batchUpdated; // 没有自己的事务可回滚，失败前改过的行仍然算数
                        }
                        $reason = $e->getMessage();
                        if ($e instanceof \PDOException) {
                            // 驱动原文可能带表名和 SQL 片段，只进日志
                            $db->error($e->getCode(), $reason);
                            $reason = '数据库事务失败（详见 runtime/log 的 sql 错误通道）';
                        }
                        return array('code' => -1, 'failed' => true, 'msg' => '批量写回失败：' . $reason,
                            'updated' => $updated, 'col' => $col, 'old' => $old, 'new' => $new, 'timeout' => $timeout);
                    }
                    $updated += $batchUpdated;
                    // 绕过了驱动的写入口，写后读主库的窗口要自己打开
                    if ($pdo instanceof \PDO && method_exists($db, 'notifyWrite')) $db->notifyWrite();
                }
                if (count($rows) < 500) break;
            }
        } finally {
            if ($lockName !== '' && $pdo instanceof \PDO) {
                try {
                    $relStmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                    $relStmt->execute(array($lockName));
                } catch (\Throwable $e) {}
            }
            if (!$dryRun && $updated > 0) {
                // 即使中途分批失败提前返回，已提交批次仍须失效单行读缓存与页缓存
                if (function_exists('cache_shared_set')) {
                    try { cache_shared_set('vod_read_ver', bin2hex(random_bytes(8)), 0); } catch (\Throwable $e) {}
                }
                if (function_exists('page_cache_bump')) {
                    try { \page_cache_bump(); } catch (\Throwable $e) {}
                }
            }
        }
        if ($dryRun) {
            return array('code' => 0, 'msg' => '预览完成（未写入数据库）', 'updated' => $updated,
                'dry_run' => true, 'samples' => $samples, 'col' => $col, 'old' => $old, 'new' => $new, 'timeout' => $timeout);
        }
        return array('code' => 0, 'msg' => '替换完成', 'updated' => $updated,
            'col' => $col, 'old' => $old, 'new' => $new, 'timeout' => $timeout);
    }

    /**
     * 标识符按驱动方言加引号。SQLite 例外：qi() 给的是双引号，列名不存在时 SQLite 会把它当字符串继续执行而不报错，
     * 所以用它同样支持的反引号；驱动没有 qi() 时也用反引号。
     */
    private static function quoteIdent($db, string $ident): string
    {
        if ('sqlite' !== ($db->type ?? '') && method_exists($db, 'qi')) return $db->qi($ident);
        return '`' . str_replace('`', '``', $ident) . '`';
    }

    /**
     * 批量执行（供「从商店拉取并应用」用）：逐条调用 run()，累计改写行数
     *
     * @param array $rows 形如 [['type'=>'play','old_domain'=>'a','new_domain'=>'b'], …]
     * @return array {code,msg,rows,applied,changed,skipped,failed,timeout}
     */
    public static function runBatch(array $rows, $timeout = 0): array
    {
        $timeout = self::normalizeTimeout($timeout);
        if (function_exists('set_time_limit')) {
            @set_time_limit($timeout);
        }
        $applied = 0;
        $changed = 0;
        $skipped = 0;
        $failed = 0;
        foreach ($rows as $r) {
            if (!is_array($r)) { $skipped++; continue; }
            $one = self::run(array(
                'type'       => isset($r['type']) ? $r['type'] : 'play',
                'old_domain' => isset($r['old_domain']) ? $r['old_domain'] : '',
                'new_domain' => isset($r['new_domain']) ? $r['new_domain'] : '',
                'timeout'    => $timeout,
            ));
            if (0 === $one['code']) {
                $applied++;
                $changed += intval($one['updated']);
            } elseif (!empty($one['failed'])) {
                $failed++;
            } else {
                $skipped++;
            }
        }
        return array(
            'code' => $failed > 0 ? -1 : 0,
            'msg' => $failed > 0 ? '批量替换部分或全部执行失败，请稍后重试' : '批量替换完成',
            'rows' => count($rows),
            'applied' => $applied,
            'changed' => $changed,
            'skipped' => $skipped,
            'failed' => $failed,
            'timeout' => $timeout,
        );
    }
}
