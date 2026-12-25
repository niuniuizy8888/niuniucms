<?php
namespace App\Service\Content;

class LinkService
{
    /** @return int|false */
    public static function create(array $data)
    {
        if (empty($data)) return FALSE;
        $r = \App\Repository\RepositoryFactory::link()->replace($data);
        self::deleteCache();
        return $r;
    }

    /** @return int|false */
    public static function update(int $id, array $update)
    {
        if (empty($id) || empty($update)) return FALSE;
        $r = \App\Repository\RepositoryFactory::link()->update(array('id' => $id), $update);
        self::deleteCache();
        return $r;
    }

    public static function find(int $page = 1, int $pagesize = 100): array
    {
        return \App\Repository\RepositoryFactory::link()->find(array(), array('rank' => -1), $page, $pagesize);
    }

    /** 友链列表缓存（后台列表与前台共用，返回全部）：空结果仅缓存 30s，避免查询异常被长期钉死为空白 */
    public static function listCache(int $page = 1, int $pagesize = 100): array
    {
        $ver = (int)cache_shared_get('link_cache_ver');
        $key = 'friends_link_' . $ver . '_' . $page . '_' . $pagesize;
        $rows = cache_get($key);
        if (NULL === $rows) {
            $rows = self::find($page, $pagesize);
            $rows = $rows ?: array();
            cache_set($key, $rows, empty($rows) ? 30 : 3600);
        }
        return $rows ?: array();
    }

    /**
     * 前台友链：只返回有名称且地址是 http(s) 的（后台允许地址留空，留空的仍须在后台列表可见）。
     * 地址在输出前再核对一次协议：旧库里可能有 javascript: 之类的地址，模板的 {h:} 拦不住。
     */
    public static function frontList(int $page = 1, int $pagesize = 100): array
    {
        return array_values(array_filter(self::listCache($page, $pagesize), static fn($row): bool => !empty($row['name']) && 1 === preg_match('#^https?://#i', (string)($row['url'] ?? ''))));
    }

    /** @return int|false */
    public static function delete(int $id)
    {
        if (empty($id)) return FALSE;
        $r = \App\Repository\RepositoryFactory::link()->delete(array('id' => $id));
        self::deleteCache();
        return $r;
    }

    public static function sortBatch(array $rows): int|false
    {
        if (empty($rows)) return 0;

        $changed = 0;
        foreach ($rows as $row) {
            $id = intval($row['id'] ?? 0);
            $rank = max(0, min(65535, intval($row['rank'] ?? 0)));
            $oldRank = intval($row['oldrank'] ?? 0);
            if (empty($id) || $rank === $oldRank) continue;
            if (FALSE === \App\Repository\RepositoryFactory::link()->update(array('id' => $id), array('rank' => $rank))) {
                return FALSE;
            }
            $changed++;
        }
        $changed > 0 and self::deleteCache();
        return $changed;
    }

    public static function count(array $cond = array(), $d = NULL): int
    {
        return \App\Repository\RepositoryFactory::link()->count($cond, $d);
    }

    public static function deleteCache(): bool
    {
        $ver = (int)cache_shared_get('link_cache_ver');
        cache_shared_set('link_cache_ver', $ver + 1, 86400 * 30);
        // 首页整页缓存里也有友链，一并失效。
        page_cache_bump();
        return TRUE;
    }
}
