<?php
namespace App\Service\Block;

class ArtBlockService
{
    /**
     * 单分类「最新文章」区块数据：ArtService::listByCid 两步取数（索引表→主表装配，desc=TRUE）。
     * 附带分类名/链接（cate_read，缓存缺失时各键走空串兜底）。
     * @param int $cid 分类 id
     * @param int $n 条数上限
     * @return array {artlist: array（无结果经 ?: 归一为空数组）, cate_name, cate_url, cid}
     */
    public static function single($cid, int $n): array
    {
        $cate = \App\Service\Content\CateService::read(intval($cid));
        $artlist = \App\Service\Content\ArtService::listByCid($cid, 1, $n, true);
        return array(
            'artlist' => $artlist ?: array(),
            'cate_name' => $cate['name'] ?? '',
            'cate_url' => $cate['url'] ?? '',
            'cid' => $cate['cid'] ?? intval($cid),
        );
    }

    /**
     * 单分类「点击排行」区块数据：按主表 views 降序并经可见性过滤。
     * @param int $cid 分类 id
     * @param int $n 条数上限
     * @return array {artlist: array, cate_name, cate_url, cid}
     */
    public static function singleTop($cid, int $n): array
    {
        $cate = \App\Service\Content\CateService::read(intval($cid));
        $ranked = \App\Service\Content\QueryService::rankArtByHit('hits', $cid, 1, $n);
        return array(
            'artlist' => is_array($ranked['items'] ?? null) ? array_values($ranked['items']) : array(),
            'cate_name' => $cate['name'] ?? '',
            'cate_url' => $cate['url'] ?? '',
            'cid' => $cate['cid'] ?? intval($cid),
        );
    }
    /**
     * 随机文章区块。⚠ $cid 只用于取展示用分类名，**不参与筛选**：
     * 候选取全站 art_aid 索引最新 max(n*5,100) 条，shuffle 后截 n 个，再 findAsc 回表。
     * 大站注意候选窗是「最新的 n*5 条内随机」，非全表随机。
     * @param int $cid 仅展示分类名
     * @param int $n 条数
     * @return array|NULL {list: 按 aid 升序的格式化行, cate_name}；索引/回表任一环为空 ⇒ NULL
     */
    public static function random($cid, int $n)
    {
        $allowed = \App\Service\Content\ContentVisibilityService::categoryIds();
        if (!$allowed || $n <= 0) return array('list' => array(), 'cate_name' => '');
        $rows = \App\Repository\RepositoryFactory::artAid()->find(array('cid' => $allowed), array('aid' => -1), 1, max($n * 5, 100), 'aid', array('aid'));
        if (!$rows) return NULL;
        $aids = array_keys($rows);
        $total = min(count($aids), $n);
        shuffle($aids);
        $aidarr = array_slice($aids, 0, $total);
        $items = \App\Service\Content\ContentVisibilityService::filter((array)\App\Service\Content\ArtService::findAsc($aidarr, $total));
        if (!$items) return NULL;
        $cate = \App\Service\Content\CateService::read(intval($cid));
        return array(
            'list' => $items,
            'cate_name' => $cate['name'] ?? '',
        );
    }

    /**
     * 时间窗热榜区块：ArtService::hitRows（art_top 明细聚合，行形态 {aid,cnt}）取前 n 个 aid，
     * 再 findAsc 回表装配整行。⚠ 输出顺序是 aid 升序，hitRows 的 cnt 热度序在 array_column 处丢失。
     * @param string $type 'd'/'w'/'m' 或完整 hits_* 名
     * @param int $n 条数
     * @param int|array|null $cid 限定分类（NULL=全站）
     * @return array 文章行数组（热榜空或回表空 ⇒ 空数组）
     */
    public static function hitPeriod(string $type, int $n, $cid = NULL): array
    {
        $allowed = \App\Service\Content\ContentVisibilityService::intersectCategories($cid);
        if (empty($allowed) || $n <= 0) return array();
        $map = array('d' => 'hits_day', 'w' => 'hits_week', 'm' => 'hits_month', 'hits_day' => 'hits_day', 'hits_week' => 'hits_week', 'hits_month' => 'hits_month');
        $hitType = $map[strtolower($type)] ?? 'hits_day';
        $ranked = \App\Repository\RepositoryFactory::contentQuery()->hitRankIds('art_top', 'aid', $allowed, $hitType, 1, $n);
        if (empty($ranked['ids'])) return array();
        $items = \App\Service\Content\ArtService::findAsc($ranked['ids'], $n);
        $items = \App\Service\Content\ContentVisibilityService::filter(is_array($items) ? $items : array());
        if (empty($items)) return array();
        $byId = array();
        foreach ($items as $it) {
            if (isset($it['aid'])) $byId[intval($it['aid'])] = $it;
        }
        $ordered = array();
        foreach ($ranked['ids'] as $rid) {
            $rid = intval($rid);
            if (isset($byId[$rid])) $ordered[] = $byId[$rid];
        }
        return $ordered;
    }
}
