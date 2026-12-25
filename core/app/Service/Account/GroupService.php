<?php
namespace App\Service\Account;

class GroupService
{
    /** @return int|false */
    public static function create(array $data)
    {
        if (empty($data)) return FALSE;
        $result = \App\Repository\RepositoryFactory::group()->create($data);
        self::listCacheDelete();
        return $result;
    }

    /** @return int|false */
    public static function update($gid, array $data)
    {
        $result = \App\Repository\RepositoryFactory::group()->update(array('gid' => $gid), $data);
        self::listCacheDelete();
        return $result;
    }

    public static function read($gid): ?array
    {
        $row = \App\Repository\RepositoryFactory::group()->findOne(array('gid' => $gid));
        return is_array($row) ? $row : NULL;
    }

    /** @return int|false */
    public static function delete($gid)
    {
        if (empty($gid)) return FALSE;
        $result = \App\Repository\RepositoryFactory::group()->delete(array('gid' => $gid));
        self::listCacheDelete();
        return $result;
    }

    public static function find(array $cond = array(), array $orderby = array('gid' => 1), int $page = 1, int $pagesize = 1000): array
    {
        return \App\Repository\RepositoryFactory::group()->find($cond, $orderby, $page, $pagesize, 'gid');
    }

    public static function name($gid): string
    {
        global $grouplist;
        return isset($grouplist[$gid]['name']) ? (string)$grouplist[$gid]['name'] : '';
    }

    public static function count(array $cond = array()): int
    {
        return \App\Repository\RepositoryFactory::group()->count($cond);
    }

    public static function maxId(): int
    {
        return \App\Repository\RepositoryFactory::group()->maxId('gid');
    }

    /**
     * 权限位判定（fail-closed）：gid=1 恒放行；组不存在或权限位为 0 一律拒绝。
     */
    public static function access($gid, string $access): bool
    {
        global $grouplist;
        if (empty($gid)) return FALSE;
        static $result = array();
        $k = 'group_' . $gid . '-' . $access;
        if (isset($result[$k])) return $result[$k];
        if (1 == $gid) return TRUE;
        if (!isset($grouplist[$gid])) return FALSE;
        $group = $grouplist[$gid];
        $result[$k] = !empty($group[$access]);
        return $result[$k];
    }

    public static function listCache(): array
    {
        $grouplist = cache_get('grouplist');
        if (NULL === $grouplist || FALSE === $grouplist) {
            $grouplist = self::find();
            cache_set('grouplist', $grouplist);
        }
        return is_array($grouplist) ? $grouplist : array();
    }

    public static function listCacheDelete()
    {
        $result = cache_delete('grouplist');
        if (function_exists('page_cache_bump')) page_cache_bump();
        return $result;
    }

    public static function get(): array
    {
        global $g_grouplist;
        FALSE === $g_grouplist and $g_grouplist = website_get('grouplist');
        if (empty($g_grouplist)) {
            $g_grouplist = self::find();
            $g_grouplist and self::set($g_grouplist);
        }
        return is_array($g_grouplist) ? $g_grouplist : array();
    }

    public static function set($val)
    {
        global $g_grouplist;
        $g_grouplist = $val;
        return website_set('grouplist', $g_grouplist);
    }
}
