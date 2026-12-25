<?php
namespace App\Service\Content;

/** Read permissions shared by frontend lists, recommendations and their caches. */
class ContentVisibilityService
{
    public static function categoryIds(): array
    {
        global $catelist, $gid;
        $ids = [];
        foreach ((array)$catelist as $cid => $cate) {
            if ((int)$cid > 0 && CateService::accessUser((int)$cid, (int)$gid, 'allowread')) $ids[] = (int)$cid;
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /** Recompute from current permissions, including when an existing page cache could be hit. */
    public static function fingerprint(): string
    {
        return hash('sha256', implode(',', self::categoryIds()));
    }

    /**
     * 求「请求分类」与「当前用户组可读分类」的交集：
     * - 未指定（null / '' / 0 / '0'）→ 全部可读分类；
     * - 显式传入空数组 []（例如受限父栏目展开后无任何可读子栏目）→ 必须返回空数组，禁止 fail-open 回落全站。
     */
    public static function intersectCategories($requested): array
    {
        $allowed = self::categoryIds();
        if ($requested === null || $requested === '' || $requested === 0 || $requested === '0') {
            return $allowed;
        }
        if (is_array($requested)) {
            if (count($requested) === 0) return [];
            $requested = array_map('intval', $requested);
        } else {
            $requested = [intval($requested)];
        }
        return array_values(array_intersect($allowed, $requested));
    }

    /**
     * 前台放行的影片状态。内容升级（ContentSchema）完成前多放行 1：1.0.4 采集照抄源站 vod_status
     * （1=已发布），与本站「待审核」同值，此时拦截会让老站的采集片全部消失。
     */
    public static function videoStatuses(): array
    {
        return \App\Service\System\ContentSchema::ready() ? array(0) : array(0, 1);
    }

    public static function videoVisible(array $row): bool
    {
        // 已发布的影片、没有状态列的行（文章）不需要查升级标记
        if (0 === intval($row['status'] ?? 0)) return true;
        return in_array(intval($row['status'] ?? 0), self::videoStatuses(), true);
    }

    /** 拼进 SQL 的同一条件；$column 只传写死的列名。 */
    public static function videoStatusSql(string $column): string
    {
        return $column . ' IN (' . implode(',', self::videoStatuses()) . ')';
    }

    public static function filter(array $rows): array
    {
        global $gid;
        $isAdmin = defined('IN_ADMIN') && IN_ADMIN;
        foreach ($rows as $key => $row) {
            if (!CateService::accessUser((int)($row['cid'] ?? 0), (int)$gid, 'allowread')) {
                unset($rows[$key]);
                continue;
            }
            if (!$isAdmin && is_array($row) && !self::videoVisible($row)) {
                unset($rows[$key]);
            }
        }
        return $rows;
    }
}
