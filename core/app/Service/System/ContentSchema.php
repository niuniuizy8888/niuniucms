<?php
namespace App\Service\System;

/** 内容相关的一次性升级：弹幕增加集号列，老采集片改为已发布，清掉索引表里的未发布影片。 */
class ContentSchema
{
    private const STATE_KEY = 'content_schema_v1';
    /** 老采集片的发布时间戳；单独记录，让只跑过旧版升级的站点也能补做 */
    private const PUBLISH_KEY = 'content_publish_v1';
    private const CHUNK = 500;
    private const MAX_SECONDS = 10;
    private const NAME_INDEX_KEY = 'vod_name_index_v1';

    /**
     * 前台只读标记，不建列、不改数据。先看请求内副本，再走共享缓存（kv_set 写入时两者都会失效），
     * 整页缓存命中的请求不为它查库；kv_cache_get 未命中时会回库并记入请求内副本，一次请求最多查一次。
     */
    public static function ready(): bool
    {
        $memo =& kv_request_cache();
        return 1 === (int)(array_key_exists(self::STATE_KEY, $memo) ? $memo[self::STATE_KEY] : kv_cache_get(self::STATE_KEY));
    }

    /**
     * 影片名索引从前缀索引 `name`(191) 换成完整索引：前缀索引用不上 GROUP BY name，重复影片页 31.5 万部时
     * 整表扫描加临时表 4.8 秒，完整索引后 0.36 秒（varchar(255) utf8mb4 共 1020 字节，在 InnoDB 3072 上限内）。
     * 只由重复影片页调用；在线 DDL（INPLACE + LOCK=NONE）不锁表，31.5 万行约 1.5 秒。
     * 结果记入 KV：1=已是完整索引，2=改索引失败（如老库 COMPACT 行格式不支持长索引），两者都不再重试；失败只记日志。
     */
    public static function ensureNameIndex(): void
    {
        if (0 !== (int)kv_cache_get(self::NAME_INDEX_KEY)) return;
        try {
            $db = _SERVER('db');
            $pdo = $db->connect();
            if (!$pdo || $db->inTransaction() || $pdo->inTransaction()) return;
            $vod = ArticleTagSchema::table('vod');
            $sub = null;
            foreach ($pdo->query("SHOW INDEX FROM $vod WHERE Key_name = 'idx_name'")->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $sub = $r['Sub_part'];
            }
            if ($sub === null) { kv_set(self::NAME_INDEX_KEY, 1); return; } // 已是完整索引（或站长自建了别的索引），不动
            // MyISAM 单个索引上限 1000 B，放不下完整索引（1020 B），保留前缀索引，不再尝试
            $stmt = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            $stmt->execute(array(trim($vod, '`')));
            if (0 !== strcasecmp((string)$stmt->fetchColumn(), 'InnoDB')) { kv_set(self::NAME_INDEX_KEY, 2); return; }
            $lock = 'nn_vod_name_index_' . substr(hash('sha256', $db->tablepre . $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 32);
            if ((int)ArticleTagSchema::sql('SELECT GET_LOCK(?, 0)', [$lock])->fetchColumn() !== 1) return;
            try {
                $pdo->exec("ALTER TABLE $vod DROP INDEX `idx_name`, ADD INDEX `idx_name` (`name`), ALGORITHM=INPLACE, LOCK=NONE");
                kv_set(self::NAME_INDEX_KEY, 1);
            } catch (\Throwable $e) {
                kv_set(self::NAME_INDEX_KEY, 2);
                xn_log('vod name index upgrade failed (duplicate page stays slow, see core/install/upgrade_20261219_vod_name_index.sql): ' . $e->getMessage(), 'error');
            } finally {
                ArticleTagSchema::sql('SELECT RELEASE_LOCK(?)', [$lock]);
            }
        } catch (\Throwable $e) {
            xn_log('vod name index check failed: ' . $e->getMessage(), 'error');
        }
    }

    /** 后台页面与采集入口调用；失败只记日志，未升级时各功能按旧方式工作。 */
    public static function ensure(): void
    {
        try {
            if (!self::ready() || !self::publishedAt()) self::migrate();
        } catch (\Throwable $e) {
            xn_log('content schema upgrade failed: ' . $e->getMessage(), 'error');
        }
    }

    private static function publishedAt(): int
    {
        return (int)kv_get(self::PUBLISH_KEY);
    }

    /**
     * 1.0.4 采集照抄源站 vod_status（1=已发布），那时前台也不看状态；
     * 升级前进回收站的这类影片，恢复时同样按已发布处理。
     */
    public static function legacyCollected(array $row, int $deletedAt): bool
    {
        $at = self::publishedAt();
        return (int)($row['vod_id'] ?? 0) > 0 && 1 === (int)($row['status'] ?? 0) && (!$at || $deletedAt <= $at);
    }

    /**
     * 老采集片改为已发布并补回索引。逐批提交、可重复执行；超时返回 false，下次从剩余的继续。
     */
    private static function publishCollected(\PDO $pdo, string $vod, string $index): bool
    {
        $deadline = microtime(true) + self::MAX_SECONDS;
        $last = 0;
        while ($vids = ArticleTagSchema::sql("SELECT vid FROM $vod WHERE vid>? AND vod_id>0 AND status=1 ORDER BY vid LIMIT " . self::CHUNK, [$last])->fetchAll(\PDO::FETCH_COLUMN)) {
            $marks = implode(',', array_fill(0, count($vids), '?'));
            $pdo->beginTransaction();
            try {
                ArticleTagSchema::sql("UPDATE $vod SET status=0 WHERE vid IN ($marks) AND status=1", $vids);
                ArticleTagSchema::sql("INSERT IGNORE INTO $index (vid,cid) SELECT vid,cid FROM $vod WHERE vid IN ($marks) AND status=0", $vids);
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            $last = (int)end($vids);
            if (count($vids) === self::CHUNK && microtime(true) > $deadline) return false;
        }
        return true;
    }

    private static function migrate(): void
    {
        $db = _SERVER('db');
        $pdo = $db->connect();
        if (!$pdo || $db->inTransaction() || $pdo->inTransaction()) return;
        $lock = 'content_schema_' . substr(hash('sha256', (string)$pdo->query('SELECT DATABASE()')->fetchColumn() . $db->tablepre), 0, 40);
        // 正在由别的请求升级时直接返回，不让页面等待
        if ((int)ArticleTagSchema::sql('SELECT GET_LOCK(?, 0)', [$lock])->fetchColumn() !== 1) return;
        try {
            $danmu = ArticleTagSchema::table('danmu');
            // 很老的库可能没有弹幕表：跳过加列，不能卡住后面的发布与标记
            if (db_find_table($db->tablepre . 'danmu') && !in_array('ep', $pdo->query("SHOW COLUMNS FROM $danmu")->fetchAll(\PDO::FETCH_COLUMN), true)) {
                $pdo->exec("ALTER TABLE $danmu ADD ep INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '集号(0=升级前的旧弹幕,归第1集)' AFTER vid");
            }
            $vod = ArticleTagSchema::table('vod'); $index = ArticleTagSchema::table('vod_vid'); $cate = ArticleTagSchema::table('cate');
            if (!self::publishedAt()) {
                if (!self::publishCollected($pdo, $vod, $index)) return;
            }
            $pdo->beginTransaction();
            try {
                $pdo->exec("DELETE i FROM $index i JOIN $vod v ON v.vid=i.vid WHERE v.status<>0");
                $pdo->exec("UPDATE $cate c SET c.videos=(SELECT COUNT(*) FROM $index i WHERE i.cid=c.cid)");
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            self::publishedAt() or kv_set(self::PUBLISH_KEY, time());
            kv_set(self::STATE_KEY, 1);
            // 单行缓存里还是旧状态，整批换代
            cache_shared_set('vod_read_ver', bin2hex(random_bytes(8)), 0);
            \App\Service\Content\CateService::deleteCache();
            \App\Service\Front\TypeService::bumpFacets();
            page_cache_bump();
        } finally {
            ArticleTagSchema::sql('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }
}
