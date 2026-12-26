<?php
namespace App\Service\Content;

class KeywordService
{
    public static function hotPayload(array $conf): array
    {
        $hours = isset($conf['search_cache_time']) ? intval($conf['search_cache_time']) : 6;
        $hours <= 0 and $hours = 6;
        $ttl = $hours * 3600;
        $payload = array(
            'items' => self::hotItems($conf, 50, $ttl),
            'ttl' => $ttl,
        );
        return array('payload' => $payload, 'ttl' => $ttl);
    }

    /** 热门搜索词列表：空结果仅缓存 30s，避免表缺失或瞬时异常长期钉死为空白 */
    public static function hotItems(array $conf, int $limit = 50, ?int $ttl = NULL): array
    {
        $limit = max(1, $limit);
        $hours = isset($conf['search_cache_time']) ? intval($conf['search_cache_time']) : 6;
        $hours <= 0 and $hours = 6;
        NULL === $ttl and $ttl = $hours * 3600;

        $rw = intval($conf['url_rewrite_on'] ?? 0);
        $cache_key = 'hot_search_items_v4_' . $limit . '_' . self::cacheVersion() . '_r' . $rw;
        $loader = static function () use ($limit, $conf): array {
            $out = array();
            $table = _SERVER('db')->tablepre . 'search_hot';
            if (db_find_table($table)) {
                $rows = \App\Repository\RepositoryFactory::hotKeyword()->find(array(), array('count' => -1, 'update_time' => -1), 1, $limit, 'id');
                $out = self::formatHotRows($rows, $conf);
            }
            return $out;
        };
        if (function_exists('cache_remember')) {
            $items = cache_remember($cache_key, $ttl, $loader, array('empty_ttl' => 30));
            return is_array($items) ? $items : array();
        }
        $items = cache_get($cache_key);
        if (is_array($items)) {
            return $items;
        }
        $items = $loader();
        cache_set($cache_key, $items, empty($items) ? 30 : $ttl);
        return $items;
    }

    public static function invalidateCache(): void
    {
        cache_shared_set(self::cacheVersionKey(), time() . '_' . mt_rand(1000, 9999));
        function_exists('page_cache_bump') and page_cache_bump(true);
    }

    /** keyword 已在入库侧做单次 HTML 转义，此处不再二次转义 */
    public static function formatHotRows($rows, array $conf): array
    {
        if (empty($rows) || !is_array($rows)) return array();

        $items = array();
        $rank = 1;
        foreach ($rows as $row) {
            $kw = trim((string)($row['keyword'] ?? ''));
            if ($kw === '') continue;
            $items[] = array(
                'rank' => $rank,
                'n' => $rank,
                'keyword' => $kw,
                'count' => intval($row['count'] ?? 0),
                'url' => self::searchUrl($kw, $conf),
            );
            $rank++;
        }
        return $items;
    }

    /** 记录搜索热词（按 IP 与 IP+词 双层 60s 限速抑制写放大；IPv6 归并到 /64，轮换后缀不会得到新额度） */
    public static function record($keyword): void
    {
        $db = _SERVER('db');
        $table = $db->tablepre . 'search_hot';
        $kw = trim((string)$keyword);
        if ($kw !== '' && db_find_table($table)) {
            // 入参已转义，直接按字符截断会把 &amp; / &#039; 切成半截；fitText 会去掉半截实体
            $kw = \App\Service\Content\VideoService::fitText($kw, 64);
            $throttle_key = function_exists('ip_rate_bucket') ? ip_rate_bucket((string)ip()) : (string)ip();
            if (!\App\Service\System\ThrottleService::check('search_hot_ip', $throttle_key, 20, 60)) {
                return;
            }
            if (!\App\Service\System\ThrottleService::check('search_hot', $throttle_key . '|' . md5($kw), 1, 60)) {
                return;
            }
            $now = time();
            if (in_array($db->type, array('pgsql', 'sqlite'), true)) { // ON DUPLICATE KEY 只有 MySQL 支持
                $qTable = $db->qi($table);
                $db->prepare_execute(
                    "INSERT INTO {$qTable} (keyword,count,create_time,update_time) VALUES (?,1,?,?) ON CONFLICT (keyword) DO UPDATE SET count = {$qTable}.count + 1, update_time = ?",
                    array($kw, $now, $now, $now)
                );
            } else {
                $db->prepare_execute(
                    "INSERT INTO `{$table}` (`keyword`,`count`,`create_time`,`update_time`) VALUES (?,1,?,?) ON DUPLICATE KEY UPDATE `count`=`count`+1,`update_time`=?",
                    array($kw, $now, $now, $now)
                );
            }
        }
    }

    public static function cacheVersion(): string
    {
        $version = cache_shared_get(self::cacheVersionKey());
        return $version ? (string)$version : '0';
    }

    protected static function cacheVersionKey(): string
    {
        return 'hot_search_items_v4_ver';
    }

    protected static function searchUrl(string $keyword, array $conf): string
    {
        $keyword = trim(decode_stored_text($keyword));
        if ($keyword === '') return '';

        $rw = intval($conf['url_rewrite_on'] ?? 0);
        // search-hot 是热词接口地址，搜索「hot」时带上页码避开
        if ($rw >= 1 && $rw <= 3 && $keyword === 'hot') return 1 === $rw ? '/search-hot-1.html' : (2 === $rw ? '/search/hot/1.html' : '/search/hot/1');
        if ($rw === 0) {
            return '/?search.html&keyword=' . urlencode($keyword);
        } elseif ($rw === 1) {
            return '/search-' . rawurlencode($keyword) . '.html';
        } elseif ($rw === 2) {
            return '/search/' . rawurlencode($keyword) . '.html';
        } elseif ($rw === 3) {
            return '/search/' . rawurlencode($keyword);
        }

        return url('search', array('keyword' => $keyword), false);
    }
}
