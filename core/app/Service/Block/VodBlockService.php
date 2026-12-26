<?php
namespace App\Service\Block;

class VodBlockService
{
    /**
     * 全站/分类按累计 views 降序的热门区块（模板 block 装配入口）。
     * SQL 审计 R10 口径：显式轻量列（findColsLight，排除 play_url 等大字段）+ format(light) 不产 play_data。
     * @param mixed $cid 分类过滤（空=全站）；非空作为 find 的 cid 条件
     * @param int $n 取前 N 条
     * @return array vid 键的视频轻量行数组（每行补 n 序号）；无数据返回空数组
     */
    public static function top($cid, int $n)
    {
        $cids = \App\Service\Content\ContentVisibilityService::intersectCategories($cid);
        if (!$cids || $n <= 0) return array();
        $cond = array('cid' => $cids, 'status' => \App\Service\Content\ContentVisibilityService::videoStatuses());
        // SQL 专项审计修复（R10 / P0-2）：原省略 col ⇒ SELECT * 拉全 40 列，
        // 含 vod.play_url（实测均值 5,398 字节 / 最大 171,527 字节）。本方法随后以
        // format(..., true) 轻量装配（不产 play_data）⇒ 大字段纯浪费。改为显式列。
        $rows = \App\Repository\RepositoryFactory::vod()->find(
            $cond,
            array('views' => -1),
            1,
            $n,
            'vid',
            \App\Service\Content\VideoService::findColsLight()
        );
        $rows = \App\Service\Content\ContentVisibilityService::filter((array)$rows);
        if ($rows) {
            $i = 0;
            foreach ($rows as &$video) {
                ++$i;
                \App\Service\Content\VideoService::format($video, true);
                $video['n'] = $i;
            }
            unset($video);
        }
        return $rows ?: array();
    }

    /**
     * 单分类最新视频区块（block 语法 vid 列表形态）：按 vid 降序取该分类前 $n 条 + 分类名/链接。
     * @param mixed $cid 分类 ID（空分类时 listByCid 与 cate_read 均返回空，videolist 坍缩为空数组）
     * @param int $n 条数
     * @return array ['videolist'=>vid 键轻量行数组, 'cate_name'=>string, 'cate_url'=>string, 'cid'=>int]
     */
    public static function single($cid, int $n): array
    {
        $cate = \App\Service\Content\CateService::read(intval($cid));
        $videolist = \App\Service\Content\VideoService::listByCid($cid, 1, $n, true, true);
        return array(
            'videolist' => $videolist ?: array(),
            'cate_name' => $cate['name'] ?? '',
            'cate_url' => $cate['url'] ?? '',
            'cid' => $cate['cid'] ?? intval($cid),
        );
    }

    /**
     * 多分类独立列表批量预取（N+1 → 1 次 vid 索引查询 + 1 次视频批量拉取）
     * 与 single() 返回结构一致：array(cid => array('videolist','cate_name','cate_url','cid'))
     */
    public static function singleBatch(array $cids, int $n): array
    {
        $res = array();
        if (empty($cids) || $n <= 0) return $res;
        $n = min(intval($n), 100); // 上限保护：block 参数可控时防过大窗口
        $cids = \App\Service\Content\ContentVisibilityService::intersectCategories(
            array_slice(array_values(array_map('intval', $cids)), 0, 50)
        ); // 仅允许读取当前用户组可见分类 + 数量上限防窗口放大
        if (empty($cids)) return $res;
        // 窗口 3 倍余量：全局排序下冷门分类可能被热门占满窗口，不足部分按 cid 补查保证每组 n 条
        $vidrows = \App\Repository\RepositoryFactory::vodVid()->find(array('cid' => array_values($cids)), array('vid' => -1), 1, $n * count($cids) * 3, 'vid', array('vid', 'cid'));
        $grouped = array();
        foreach ($vidrows as $row) {
            $cid = intval($row['cid']);
            if (!isset($grouped[$cid])) $grouped[$cid] = array();
            if (count($grouped[$cid]) >= $n) continue;
            $grouped[$cid][] = intval($row['vid']);
        }
        $all = array();
        foreach ($grouped as $vids) {
            foreach ($vids as $vid) $all[$vid] = array('vid' => $vid);
        }
        $pulled = \App\Service\Content\VideoService::unifiedPull(array('vidlist' => $all, 'light' => TRUE));
        $videolist = isset($pulled['videolist']) ? $pulled['videolist'] : array();
        foreach ($cids as $cid) {
            $cate = \App\Service\Content\CateService::read(intval($cid));
            $items = array();
            foreach (isset($grouped[$cid]) ? $grouped[$cid] : array() as $vid) {
                if (isset($videolist[$vid])) $items[$vid] = $videolist[$vid];
            }
            // 窗口不足时按 cid 补查，严格保证每组 n 条（与 single() 语义一致）
            if (count($items) < $n) {
                $extra = \App\Service\Content\VideoService::listByCid($cid, 1, $n, true, true);
                if (is_array($extra)) {
                    foreach ($extra as $vid => $video) {
                        if (!isset($items[$vid])) $items[$vid] = $video;
                    }
                }
            }
            $res[$cid] = array(
                'videolist' => $items,
                'cate_name' => $cate['name'] ?? '',
                'cate_url' => $cate['url'] ?? '',
                'cid' => $cate['cid'] ?? intval($cid),
            );
        }
        return $res;
    }

    /**
     * 单分类热度排行区块（结构同 single，但 videolist 来自累计 hits 榜而非最新）。
     * @param mixed $cid 分类 ID
     * @param int $n 取前 N 条
     * @return array ['videolist'=>normalizeRankItems 规整后的条目数组, 'cate_name'=>string, 'cate_url'=>string, 'cid'=>int]
     */
    public static function singleTop($cid, int $n): array
    {
        $cate = \App\Service\Content\CateService::read(intval($cid));
        $ranked = \App\Service\Content\QueryService::rankVideoByHit('hits', $cid, 1, $n);
        return array(
            'videolist' => self::normalizeRankItems($ranked['items'] ?? array()),
            'cate_name' => $cate['name'] ?? '',
            'cate_url' => $cate['url'] ?? '',
            'cid' => $cate['cid'] ?? intval($cid),
        );
    }

    /**
     * 频道页数据装配：本频道（含子分类并集）视频列表 + hits 榜 + 频道节点 + 计数。
     * @param int $cid 频道根分类 ID
     * @param array $catelist 全部分类表（用于求子分类并集）
     * @param array $cate_nav 导航分类映射（取当前频道节点）
     * @param int $pagesize 列表页大小
     * @return array ['videolist'=>条目数组, 'top'=>normalizeRankItems 规整榜单, 'cate'=>频道节点(缺失为空数组), 'videos'=>int 总数]
     */
    public static function channel($cid, array $catelist, array $cate_nav, int $pagesize): array
    {
        $query = \App\Service\Content\QueryService::channelVideoList($cid, $catelist, 1, $pagesize, false);
        $ranked = \App\Service\Content\QueryService::rankChannelVideoByHit('hits', $query['child_cids'], 1, $pagesize);
        $cateNode = $cate_nav[$cid] ?? array();
        if (empty($cateNode) && isset($catelist[$cid])) {
            $visibleMap = array_flip(\App\Service\Content\ContentVisibilityService::categoryIds());
            if (isset($visibleMap[intval($cid)])) {
                $cateNode = $catelist[$cid];
            }
        }
        return array(
            'videolist' => $query['items'] ?: array(),
            'top' => self::normalizeRankItems($ranked['items'] ?? array()),
            'cate' => $cateNode,
            'videos' => intval($query['total'] ?? 0),
        );
    }

    /**
     * 批量频道页装配（首页多频道区块）：合并为 4 条 SQL（1 次 GROUP BY cid 计数 + 1 次 UNION ALL 最新 ID
     * + 1 次 UNION ALL 热门 ID + 1 次批量回表），消除逐频道 N+1 与未消费的 channelVideoCache 浪费（实测提速 9.4x）。
     */
    public static function channels(string $type, array $cate_nav, array $catelist, int $pagesize, int $topsize): array
    {
        if ('vod' !== $type && 'art' !== $type) return array();
        $isVod = ('vod' === $type);
        $targetModel = $isVod ? 0 : 1;
        $pagesize = max(0, intval($pagesize));
        $topsize = max(0, intval($topsize));

        $chMeta = array();
        $allChildCids = array();
        foreach ($cate_nav as $cid => $nav) {
            if (($nav['model'] ?? NULL) != $targetModel || ($nav['category'] ?? NULL) != 1) continue;
            $childCids = $isVod
                ? \App\Service\Content\QueryService::channelVideoChildCids($cid, $catelist)
                : \App\Service\Content\QueryService::channelArtChildCids($cid, $catelist);
            $chMeta[$cid] = array('nav' => $nav, 'child_cids' => $childCids);
            foreach ($childCids as $cc) $allChildCids[$cc] = $cc;
        }
        if (empty($chMeta)) return array();

        $db = _SERVER('db');
        if (!$db || !method_exists($db, 'prepare_execute')) {
            return self::channelsLegacy($type, $chMeta, $catelist, $pagesize, $topsize);
        }

        $idxTable = $db->qi($db->tablepre . ($isVod ? 'vod_vid' : 'art_aid'));
        $mainTable = $db->qi($db->tablepre . ($isVod ? 'vod' : 'art'));
        $idCol = $isVod ? 'vid' : 'aid';
        $qId = $db->qi($idCol);
        $qCid = $db->qi('cid');
        $qViews = $db->qi('views');

        // 1. 一次 GROUP BY 拿全部分类计数
        $countsByCid = array();
        if (!empty($allChildCids)) {
            $cidVals = array_values($allChildCids);
            $marks = implode(',', array_fill(0, count($cidVals), '?'));
            $stCnt = $db->prepare_execute("SELECT {$qCid}, COUNT(*) AS n FROM {$idxTable} WHERE {$qCid} IN ({$marks}) GROUP BY {$qCid}", $cidVals);
            if ($stCnt) {
                foreach ($stCnt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                    $countsByCid[intval($r['cid'])] = intval($r['n']);
                }
            }
        }

        // 2 & 3. 各用 1 次 UNION ALL 拿全部频道的最新 ID 与热榜 ID
        // SQLite 不接受带括号的 UNION 分段，段内也不能直接写 ORDER BY / LIMIT，要包成子查询
        $part = 'sqlite' === $db->type ? "SELECT ch_cid, {$qId} FROM (%s)" : '(%s)';
        $listParts = array(); $listParams = array();
        $topParts = array();  $topParams = array();
        foreach ($chMeta as $cid => $m) {
            if (empty($m['child_cids'])) continue;
            $cidsInt = array_values($m['child_cids']);
            $marks = implode(',', array_fill(0, count($cidsInt), '?'));
            if ($pagesize > 0) {
                $listParts[] = sprintf($part, "SELECT ? AS ch_cid, {$qId} FROM {$idxTable} WHERE {$qCid} IN ({$marks}) ORDER BY {$qId} DESC LIMIT {$pagesize}");
                $listParams[] = intval($cid);
                foreach ($cidsInt as $cc) $listParams[] = $cc;
            }
            if ($topsize > 0) {
                $statusCond = $isVod ? ' AND ' . \App\Service\Content\ContentVisibilityService::videoStatusSql($db->qi('status')) : '';
                $topParts[] = sprintf($part, "SELECT ? AS ch_cid, {$qId} FROM {$mainTable} WHERE {$qCid} IN ({$marks}){$statusCond} ORDER BY {$qViews} DESC LIMIT {$topsize}");
                $topParams[] = intval($cid);
                foreach ($cidsInt as $cc) $topParams[] = $cc;
            }
        }

        $listIdsByCh = array(); $topIdsByCh = array(); $needIds = array();
        if ($listParts) {
            $stList = $db->prepare_execute(implode(' UNION ALL ', $listParts), $listParams);
            if ($stList) {
                foreach ($stList->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                    $id = intval($r[$idCol]);
                    $listIdsByCh[intval($r['ch_cid'])][] = $id;
                    $needIds[$id] = $id;
                }
            }
        }
        if ($topParts) {
            $stTop = $db->prepare_execute(implode(' UNION ALL ', $topParts), $topParams);
            if ($stTop) {
                foreach ($stTop->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                    $id = intval($r[$idCol]);
                    $topIdsByCh[intval($r['ch_cid'])][] = $id;
                    $needIds[$id] = $id;
                }
            }
        }

        // 4. 一次批量回表 + 可见性过滤
        $itemMap = array();
        if ($needIds) {
            $allIds = array_values($needIds);
            $fetched = $isVod
                ? \App\Service\Content\VideoService::find($allIds, count($allIds), true, true)
                : \App\Service\Content\ArtService::find($allIds, count($allIds), true, true);
            $itemMap = \App\Service\Content\ContentVisibilityService::filter(is_array($fetched) ? $fetched : array());
        }

        $countKey = $isVod ? 'videos' : 'arts';
        $res = array();
        foreach ($chMeta as $cid => $m) {
            $total = 0;
            foreach ($m['child_cids'] as $cc) $total += $countsByCid[$cc] ?? 0;
            $list = array();
            foreach ($listIdsByCh[$cid] ?? array() as $id) {
                if (isset($itemMap[$id])) $list[$id] = $itemMap[$id];
            }
            $topRaw = array();
            foreach ($topIdsByCh[$cid] ?? array() as $id) {
                if (isset($itemMap[$id])) $topRaw[$id] = $itemMap[$id];
            }
            if (!empty($topRaw)) {
                $topRaw = arrlist_multisort($topRaw, 'views', false);
            }
            $res[$cid] = array(
                'cate' => $m['nav'],
                'top' => self::normalizeRankItems($topRaw),
                'list' => $list,
                $countKey => $total,
            );
        }
        return $res;
    }

    private static function channelsLegacy(string $type, array $chMeta, array $catelist, int $pagesize, int $topsize): array
    {
        $res = array();
        foreach ($chMeta as $cid => $m) {
            if ('vod' === $type) {
                $query = \App\Service\Content\QueryService::channelVideoList($cid, $catelist, 1, $pagesize, false);
                $ranked = \App\Service\Content\QueryService::rankChannelVideoByHit('hits', $query['child_cids'], 1, $topsize);
                $res[$cid] = array('cate' => $m['nav'], 'top' => self::normalizeRankItems($ranked['items'] ?? array()), 'list' => $query['items'] ?: array(), 'videos' => intval($query['total'] ?? 0));
            } else {
                $query = \App\Service\Content\QueryService::channelArtList($cid, $catelist, 1, $pagesize, false);
                $ranked = \App\Service\Content\QueryService::rankChannelArtByHit('hits', $query['child_cids'], 1, $topsize);
                $res[$cid] = array('cate' => $m['nav'], 'top' => self::normalizeRankItems($ranked['items'] ?? array()), 'list' => $query['items'] ?: array(), 'arts' => intval($query['total'] ?? 0));
            }
        }
        return $res;
    }

    /**
     * 随机推荐区块：先按 vid 降序取一个候选窗口（max(n*5,100) 条 id），洗牌后截前 N（上限 20），
     * 再 findAsc 轻量装配 + 按 $gid 做访问过滤（与主列表口径一致）。
     * 随机只在窗口内——分类越大，长尾 vid 越难被抽中（换取不 ORDER BY RAND() 的全表代价）。
     * @param mixed $cid 分类过滤（0/空=全站窗口）
     * @param int $n 期望条数（>20 时按 20 封顶）
     * @return array|NULL 视频条目数组；候选窗口为空返回 NULL
     */
    public static function random($cid, int $n)
    {
        $cids = \App\Service\Content\ContentVisibilityService::intersectCategories($cid);
        if (!$cids || $n <= 0) return array();
        $pagesize = max($n * 5, 100);
        $arrlist = \App\Repository\RepositoryFactory::vodVid()->find(array('cid' => $cids), array('vid' => -1), 1, $pagesize, 'vid', array('vid'));
        if (!$arrlist) return NULL;
        $vids = array_keys($arrlist);
        $total = min(count($vids), $n > 20 ? 20 : $n);
        shuffle($vids);
        $vidarr = array_slice($vids, 0, $total);
        $list = \App\Service\Content\VideoService::findAsc($vidarr, $total, true);
        if ($list) {
            global $gid;
            \App\Service\Content\VideoService::listAccessFilter($list, $gid); // 与主列表口径一致（审计修复）
        }
        return $list;
    }

    /**
     * 时间窗热度区块：从 vod_top 流水表按窗口聚合取 top-N id → findAsc 轻量装配 → 按 $gid 访问过滤。
     * @param string $type 窗口类型（d/w/m 或完整名，经 periodType 归一；未知回落 'hits'）
     * @param int $n 条数
     * @param mixed $cid 分类过滤（NULL=全站）
     * @return array 视频条目数组；窗口内无排行数据返回空数组
     */
    public static function hitPeriod(string $type, int $n, $cid = NULL)
    {
        $cid = \App\Service\Content\ContentVisibilityService::intersectCategories($cid);
        if (!$cid || $n <= 0) return array();
        $hitType = self::periodType($type);
        $ranked = \App\Repository\RepositoryFactory::contentQuery()->hitRankIds('vod_top', 'vid', $cid, $hitType, 1, $n);
        if (empty($ranked['ids'])) return array();
        $list = \App\Service\Content\VideoService::findAsc($ranked['ids'], $n, true);
        $list = \App\Service\Content\ContentVisibilityService::filter(is_array($list) ? $list : array());
        if (empty($list)) return array();
        $byId = array();
        foreach ($list as $it) {
            if (isset($it['vid'])) $byId[intval($it['vid'])] = $it;
        }
        $ordered = array();
        foreach ($ranked['ids'] as $rid) {
            $rid = intval($rid);
            if (isset($byId[$rid])) $ordered[] = $byId[$rid];
        }
        return $ordered;
    }

    /**
     * 随机海报区块：从置顶分页缓存（stickyFindCacheRand）取候选，只保留 sticky==1（本栏目级），
     * 按 create_date 降序（array_multisort_key）后交给 stickyVideoItems 轻量装配。
     * @param mixed $cid 分类过滤（''/0=不限）
     * @param int $n 候选窗口大小（注意：返回条数 ≤ 窗口内 sticky==1 的数量，不严格等于 $n）
     * @return array|NULL 视频条目数组；候选窗口为空返回 NULL，窗口内无 sticky==1 行返回空数组
     */
    public static function posterRand($cid, int $n)
    {
        $visibleCids = \App\Service\Content\ContentVisibilityService::intersectCategories($cid);
        if (empty($visibleCids) || $n <= 0) return array();
        $visibleMap = array_flip($visibleCids);
        // 有分类过滤且单分类时传该 cid，否则先取全量置顶缓存并按可见分类过滤，避免受限分类挤占前 $n 个名额
        $queryCid = ($cid !== '' && $cid !== null && $cid !== 0 && $cid !== '0') ? (count($visibleCids) === 1 ? $visibleCids[0] : '') : '';
        $arrlist = $queryCid !== ''
            ? \App\Service\Content\VideoService::stickyFindCacheRand($queryCid, 1, $n)
            : \App\Service\Content\VideoService::stickyFindCache();
        if (empty($arrlist)) return NULL;
        $arr2 = array();
        foreach ($arrlist as $val) {
            if (1 == ($val['sticky'] ?? 0) && isset($visibleMap[intval($val['cid'] ?? 0)])) {
                $arr2[$val['vid']] = $val;
            }
        }
        if (empty($arr2)) return array();
        $arr2 = array_multisort_key($arr2, 'create_date', FALSE, 'vid');
        $arr2 = array_slice($arr2, 0, $n, true);
        return \App\Service\Content\VideoService::stickyVideoItems($arr2, true);
    }

    /**
     * 首页整站推荐区块：取 stickyIndexMap（sticky==1、create_date DESC 映射）并按当前用户组可见分类过滤后取前 $n 条，
     * 经 stickyVideoItems 轻量装配。
     * @param int $n 取前 N 条（先过滤可读分类再 array_slice，防受限分类挤占名额）
     * @return array 视频条目数组；无置顶数据返回空数组
     */
    public static function stickyIndex(int $n): array
    {
        if ($n <= 0) return array();
        $arrlist = \App\Service\Content\VideoService::stickyIndexMap();
        if (empty($arrlist)) return array();
        $visibleMap = array_flip(\App\Service\Content\ContentVisibilityService::categoryIds());
        $filtered = array();
        foreach ($arrlist as $k => $row) {
            if (isset($visibleMap[intval($row['cid'] ?? 0)])) {
                $filtered[$k] = $row;
            }
        }
        if (empty($filtered)) return array();
        $out = \App\Service\Content\VideoService::stickyVideoItems(array_slice($filtered, 0, $n, true), true);
        // 推荐表里可能有改成待审核/草稿的影片，它们不显示却占着名额：不足时用后面的推荐补齐（最多再取 3 批）
        $offset = $n;
        for ($round = 0; $round < 3 && count($out) < $n && $offset < count($filtered); $round++) {
            foreach (\App\Service\Content\VideoService::stickyVideoItems(array_slice($filtered, $offset, $n, true), true) as $item) {
                if (count($out) >= $n) break;
                $out[] = $item;
            }
            $offset += $n;
        }
        return $out;
    }

    /**
     * 榜单条目规整：重排为顺序数组并补 i 连续序号，n 若上游已带（如 rankByHit 写入）则保留不覆盖。
     * @param array $items 原始条目数组（键可能不连续）
     * @return array 顺序数组，每项含 i，n（缺失时= i）
     */
    protected static function normalizeRankItems(array $items): array
    {
        $result = array();
        $i = 0;
        foreach ($items as $item) {
            ++$i;
            $item['i'] = $i;
            if (!isset($item['n'])) {
                $item['n'] = $i;
            }
            $result[] = $item;
        }
        return $result;
    }

    /**
     * 时间窗短形式归一：d/w/m → hits_day/hits_week/hits_month；其余（含完整名与未知值）统一回落 'hits'（全周期）。
     * ⚠ 与 ContentRankTrait::normalizeHitType 不同：那边未命中返回原值，这边未命中返回 'hits'。
     * @param string $type
     * @return string
     */
    protected static function periodType(string $type): string
    {
        if ('d' === $type || 'hits_day' === $type) return 'hits_day';
        if ('w' === $type || 'hits_week' === $type) return 'hits_week';
        if ('m' === $type || 'hits_month' === $type) return 'hits_month';
        return 'hits';
    }
}
