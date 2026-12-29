<?php
namespace App\Service\Content;

class VideoService
{
    use VideoStickyTrait, VideoQueryTrait, \App\Service\Content\Traits\ListAccessFilterTrait, \App\Service\Content\Traits\ContentRankTrait, \App\Service\Content\Traits\ContentQueryTrait;

    // ---- ContentRankTrait 配置（主线 2 第二刀：Art/Video 排行族同构） ----
    protected static function rankTopTable(): string { return 'vod_top'; }
    protected static function queryDescIndexCachePrefix(): string { return 'video_find_desc_'; }

    /** ContentRankTrait 配置点：排行明细表（vod_top）的内容主键列名。@return string */
    protected static function rankTopIdCol(): string { return 'vid'; }
    /** ContentRankTrait 配置点：「同 IP 同内容 60s 去重」缓存键前缀（逐字节保持历史口径，改动会令存量去重缓存失效）。@return string */
    protected static function rankIpCachePrefix(): string { return 'top_vod_ip_'; }
    /** ContentRankTrait 配置点：时间窗热度榜结果缓存键前缀（hitList 用，TTL 300s）。@return string */
    protected static function rankHitCachePrefix(): string { return 'top_hit_cid_vod_'; }
    /** ContentRankTrait 配置点：内容主表名（'hits' 全周期榜直接按主表 views 列取数时用）。@return string */
    protected static function rankContentTable(): string { return 'vod'; }
    /** ContentRankTrait 配置点：内容主表仓库（RepositoryFactory::vod()，incViews 攒批后 bigUpdate 回写 views 用）。@return \App\Repository\DbTableRepository */
    protected static function rankViewsRepo() { return \App\Repository\RepositoryFactory::vod(); }
    /** ContentRankTrait 配置点：按 id 列表升序装配条目；Video 侧固定 light=TRUE（排除 play_from/play_url 等大字段）。@return array|NULL 无数据返回 NULL */
    protected static function rankFindAsc(array $ids, int $pagesize) { return self::findAsc($ids, $pagesize, true); }

    // ---- ContentQueryTrait 配置（主线 2 第三刀：Art/Video 查询族同构） ----
    protected static function queryIndexRepo() { return \App\Repository\RepositoryFactory::vodVid(); }
    /** ContentQueryTrait 配置点：内容主键列名（cond/orderby 构造与 find 结果键列均用它）。@return string */
    protected static function queryIdCol(): string { return 'vid'; }
    /** ContentQueryTrait 配置点：indexIds 未显式传列时的默认列 array('vid')（Video 侧显式给列，天然规避 SELECT *；Art 侧返回空数组走全列留痕）。@return array */
    protected static function queryIndexIdsDefaultCol(): array { return array('vid'); }
    /** ContentQueryTrait 配置点：内容主表仓库（RepositoryFactory::vod()，vod 全列表）。@return \App\Repository\DbTableRepository */
    protected static function queryContentRepo() { return \App\Repository\RepositoryFactory::vod(); }
    /** ContentQueryTrait 配置点：按分类计数，转发 ContentQueryRepository::videoCountByCid()（数的是 vod_vid 索引表）。@return int */
    protected static function queryCountByCidImpl($cid, $d) { return \App\Repository\RepositoryFactory::contentQuery()->videoCountByCid($cid, $d); }
    /** ContentQueryTrait 配置点：listIndexByCid 缓存键前缀（后接 cid_page_pagesize；逐字节历史口径，改动会令存量缓存全量失效）。@return string */
    protected static function queryListIndexCachePrefix(): string { return 'video_find_vid_'; }
/** ContentQueryTrait 配置点：主表写入实现，转发兼容壳 video__update()→RepositoryFactory::vod()->update()（$id 传数组经 applyCond 变 IN 可批量）。@return int|false 影响行数；底层空参/失败为 false */
    protected static function queryUpdateImpl($id, array $update) { return \App\Repository\RepositoryFactory::vod()->update(array('vid' => $id), self::fitColumns($update)); }

    /**
     * vod 表 varchar/char 列宽（字符数，utf8mb4；与 core/install/install.sql 及线上 DESCRIBE 一致）。
     * 采集源字段（演员/简介/编剧/副标等）常超长，严格模式下 MySQL 报 SQLSTATE[22001] Data too long 整行入库失败。
     */
    private const VOD_COLUMN_LIMITS = array(
        'alias' => 32, 'tag' => 255, 'uptime' => 255, 'name' => 255, 'sub' => 255, 'en' => 255, 'letter' => 1,
        'pic' => 1024, 'pic_slide' => 1024, 'actor' => 255, 'director' => 255, 'writer' => 100, 'behind' => 100,
        'blurb' => 255, 'remarks' => 100, 'pubdate' => 100, 'serial' => 20, 'area' => 20, 'lang' => 10,
        'year' => 10, 'version' => 30, 'play_from' => 255, 'play_server' => 255, 'play_note' => 255,
    );

    /**
     * 入库前按 vod 列宽截断字符串字段（多字节安全，按字符计）；非字符串值与未知列原样保留。
     * 采集（videoRowPayload / fastDbBuildVodRow）与 VideoService::update 统一经此收口。
     * @param array $row 列=>值
     * @return array 截断后的行
     */
    public static function fitColumns(array $row): array
    {
        foreach (self::VOD_COLUMN_LIMITS as $col => $max) {
            if (isset($row[$col]) && is_string($row[$col])) {
                $row[$col] = self::fitText($row[$col], $max);
            }
        }
        return $row;
    }

    /**
     * 字符串截断到 $max 个字符（UTF-8 多字节安全），并去掉截断造成的半截 HTML 实体
     * （采集字段入库前已 htmlspecialchars，`&amp;` 被切成 `&am` 会在前台显示乱码）。
     */
    public static function fitText(string $s, int $max): string
    {
        if (function_exists('mb_strlen')) {
            if (mb_strlen($s, 'UTF-8') <= $max) return $s;
            $cut = mb_substr($s, 0, $max, 'UTF-8');
        } else {
            if (strlen($s) <= $max) return $s;
            $cut = (string)@iconv('UTF-8', 'UTF-8//IGNORE', substr($s, 0, $max));
        }
        return (string)preg_replace('/&#?[A-Za-z0-9]{0,8}$/', '', $cut);
    }
    /** ContentQueryTrait 配置点：read()/update() 内容行缓存键前缀（后接 intval(vid)，缓存键 vod_<id> 的历史口径）。@return string */
    protected static function queryCachePrefix(): string { return 'vod_'; }
    /**
     * 显式列清单（SQL 专项审计修复 R10 / P0-2）
     *
     * 修复前：queryFindShell 调 video__find() **未传 col** ⇒ DbTableRepository::find 落到
     * `$col ?: array('*')` ⇒ SELECT * 拉全 40 列，含 `play_url`（实测均值 5,398 字节、
     * 最大 171,527 字节）与 `content`。而列表/区块热路径（listByCid→unifiedPull、
     * stickyVideoItems）传的 light=TRUE 根本不装配 play_data ⇒ 这些字节纯浪费：
     * 单次 20 行列表请求多读 ~120KB。
     * 现按 light 分层取列：轻量层只取 format()/listAccessFilter()/模板实际引用的列；
     * 仅在 light=FALSE（详情/编辑需要装配 play_data）时才补 play_from/play_url。
     * `content` 不进本方法：列表与 unifiedPull 均不消费（详情走 read()/video__read）。
     */
    protected static function queryFindCols(bool $light): array
    {
        $cols = array(
            'vid', 'cid', 'name', 'sub', 'en', 'letter', 'pic', 'pic_slide', 'alias',
            'tag', 'actor', 'director', 'writer', 'behind', 'blurb', 'remarks',
            'pubdate', 'total', 'serial', 'area', 'lang', 'year', 'version', 'level',
            'douban_id', 'douban_score', 'status', 'sticky', 'uptime', 'vod_id',
            'views', 'favorites', 'likes', 'create_date', 'cup', 'play_server', 'play_note',
        );
        if (!$light) {
            $cols[] = 'play_from';
            $cols[] = 'play_url';
        }
        return $cols;
    }
    /**
     * ContentQueryTrait 配置点：主表批量查询壳，转发兼容壳 video__find()→RepositoryFactory::vod()->find()，
     * 结果以 vid 为键；$col 须传 queryFindCols() 产出的显式列清单（传空数组会落 SELECT * 全 40 列，R10 留痕）。
     * @return array vid 为键的行集，无结果空数组
     */
    protected static function queryFindShell(array $cond, array $orderby, int $page, int $pagesize, array $col = array()) { return \App\Repository\RepositoryFactory::vod()->find($cond, $orderby, $page, $pagesize, 'vid', $col); }

    public static function findColsLight(): array
    {
        return self::queryFindCols(TRUE);
    }

    /** vod 表完整列清单（供行级锁刷新等需要含 content/play_url 全字段的写链路复用，避免 SELECT *） */
    public static function allColumns(): array
    {
        $cols = self::queryFindCols(FALSE);
        $cols[] = 'content';
        return $cols;
    }

/**
     * ContentQueryTrait 配置点：行格式化桥，转发 self::format(&$row, $light)。
     * 语义是按引用原地补展示字段（url/cate_name/日期/tag_fmt 等）；$light=FALSE 时装配 play_data。
     * @param array $row 按引用修改
     * @return array|NULL format() 空行早退无返回（NULL）、正常路径返回装配后的行数组；
     *         返回值无统一契约，调用方不得消费，以 $row 的引用修改为准
     */
    protected static function queryFormatRow(&$row, $light = FALSE) { return self::format($row, $light); }
    /**
     * ContentQueryTrait 配置点：单行读取壳，转发兼容壳 video__read(array('vid' => $id))→vod()->findOne()，
     * 返回原始行（未做 format 加工、未转义处理）。
     * @return array|NULL 行数据；无命中 NULL
     */
    protected static function queryReadShell($id) { return \App\Repository\RepositoryFactory::vod()->findOne(array('vid' => $id)); }
    /** ContentQueryTrait 配置点：read() 内容行缓存 TTL 秒数（Art 侧 3600，Video 侧 1800）。@return int */
    protected static function queryReadTtl(): int { return 1800; }
    /**
     * ContentQueryTrait 配置点：索引表（vod_vid）分页取 id 壳，转发兼容壳 video_vid__find()，
     * 固定只取 vid 列（显式列消 SELECT *）；结果以 vid 为键。
     * @return array vid 为键的行集，空结果空数组
     */
    protected static function queryIndexFindShell(array $cond, array $orderby, int $page, int $pagesize) { return \App\Repository\RepositoryFactory::vodVid()->find($cond, $orderby, $page, $pagesize, 'vid', array('vid')); }
    /**
     * ContentQueryTrait 配置点：列表统一拉取装配桥——经 self::unifiedPull() 回主表、
     * 会员权限过滤（listAccessFilter）、按传入 idlist 顺序重排后取 'videolist' 键。
     * @param array $idlist vid 集合
     * @param bool $light 透传给 find，决定取不取 play_from/play_url 大字段
     * @return array|'' 行列表；idlist 为空时 unifiedPull 短路 NULL，array_value 缺省返回空字符串（调用方按 falsy 处理）
     */
    protected static function queryPullForList($idlist, $light = TRUE) { return array_value(self::unifiedPull(array('vidlist' => $idlist, 'light' => $light)), 'videolist'); }
    /** ContentQueryTrait 配置点：findByKeyword 传给 ContentQueryRepository::searchByKeyword 的表名标识。@return string */
    protected static function querySearchType(): string { return 'vod'; }

    /**
     * 按分集符 `#` 切开一条播放线路。`&#39;`、`&#x27;` 这类 HTML 数字实体里的 `#` 属于集名，不切；
     * 普通地址末尾的 `&#`、没有分号的 `&#2` 仍按分集符处理。采集、合并和播放页共用，切法必须一致。
     * @return string[]
     */
    public static function splitPlayEpisodes(string $group): array
    {
        $parts = preg_split('/(?<!&)#|(?<=&)#(?!(?:\d+|[xX][0-9a-fA-F]+);)/', $group);
        return is_array($parts) ? $parts : explode('#', $group);
    }

    /**
     * 播放源 URL 装配（原 core.php video_play 下沉）
     * @param string $play_from 播放源（$$$ 分隔多源）
     * @param string $play_url 播放地址（$$$ 分隔，组内 # 分隔、$ 分隔名称与地址）
     * @param string $alias 栏目别名（伪静态路由前缀）
     * @param int $vid 视频 ID
     * @return array 播放源列表
     */
    public static function playData(string $play_from, string $play_url, string $alias, int $vid): array
    {
        $conf = _SERVER('conf');
        $route_page_vodplay = $conf['route']['play'];
        $from_list = explode('$$$', $play_from);
        $url_list = explode('$$$', $play_url);

        // 构建 URL 模板（外层一次，避免内层循环反复调 url()）
        $rewrite = $conf['url_rewrite_on'] ?? 0;
        $path    = $conf['path'] ?? './';
        $useAlias = $rewrite > 1 && !empty($alias);
        $routePrefix = $useAlias ? xn_urlencode($alias) : $route_page_vodplay;
        /** @var string|null sprintf 模板，null 时降级调 url() */
        switch ($rewrite) {
            case 0: $urlTpl = "?{$routePrefix}-%d-%d-%d.html"; break;
            case 1: $urlTpl = "{$routePrefix}-%d-%d-%d.html"; break;
            case 2: $urlTpl = "{$path}{$routePrefix}/%d/%d/%d.html"; break;
            case 3: $urlTpl = "{$path}{$routePrefix}/%d/%d/%d"; break;
            default: $urlTpl = null; break;
        }

        $result = [];
        $vp_cfg = $conf['vodplayer'] ?? array();
        foreach ($from_list as $i => $from) {
            $info = [];
            if (!isset($url_list[$i])) continue;
            $group_urls = self::splitPlayEpisodes($url_list[$i]);
            $epNo = 0;
            foreach ($group_urls as $j => $ep) {
                $ep = trim($ep);
                $named = (bool)preg_match('#^(.*)\$(https?://.*)$#i', $ep, $em);
                // 没写集名的裸地址（地址里可能带 $）也要能播放；既无地址又无分隔符的是坏数据
                $bare = !$named && preg_match('#^https?://#i', $ep);
                if (!$bare && !str_contains($ep, '$')) continue;
                ++$epNo;
                if ($named) {
                    $title = $em[1];
                    $real_url = $em[2];
                } elseif ($bare) {
                    $title = '';
                    $real_url = $ep;
                } else {
                    [$title, $real_url] = explode('$', $ep, 2);
                }
                if (trim($title) === '') $title = '第' . $epNo . '集';
                $cleanPlayUrl = xn_url_strip($real_url);
                // 读侧协议与反斜杠闸：拦截历史脏库或绕过路径注入的 javascript:/data:/vbscript: 与反斜杠伪装
                if (function_exists('xn_url_scheme_ok') && !xn_url_scheme_ok($cleanPlayUrl, array('http', 'https'))) {
                    --$epNo;
                    continue;
                }
                if (function_exists('xn_url_probe') && str_contains(xn_url_probe($cleanPlayUrl), '\\')) {
                    --$epNo;
                    continue;
                }
                $rwurl = $urlTpl !== null
                    ? sprintf($urlTpl, $vid, $i + 1, $epNo)
                    : url($route_page_vodplay . '-' . $vid . '-' . ($i + 1) . '-' . $epNo, '', false);
                $info[] = [
                    'n' => $epNo,
                    // 集名里已有的实体（如 &#39;）不再转一次，否则页面上会显示成 &#39; 字样
                    'name' => htmlspecialchars((string)$title, ENT_QUOTES, 'UTF-8', false),
                    'url' => $rwurl,
                    // 读侧字符闸：防存量库行中的引号/尖括号经 iframe src 逃逸（入库闸见 xn_url_strip 注释）
                    'play_url' => $cleanPlayUrl,
                ];
            }
            $result[] = [
                'n'    => ($i + 1),
                'name' => htmlspecialchars((string)($vp_cfg[$from]['show'] ?? $vp_cfg['default']['show'] ?? ''), ENT_QUOTES, 'UTF-8'),
                'url'  => $info[0]['url'] ?? '',
                'from' => xn_url_strip($from), // 主题会原样输出；正常的播放器代码不含这些字符
                'info' => $info,
            ];
        }
        // 所有线路都没有可播的集（播放地址为空或全是坏数据）时返回空数组，模板据此显示「暂无播放地址」，
        // 不再输出一个链接为空的线路按钮。只有部分线路为空时保留原下标与线路号 n，播放页按 n 匹配不会错位
        $hasPlayable = false;
        foreach ($result as $g) {
            if (!empty($g['info'])) {
                $hasPlayable = true;
                break;
            }
        }
        if (!$hasPlayable) {
            return [];
        }
        // 按后台播放器配置的 sort 升序排列线路（数字越小越靠前；同值保留原始顺序，未登记的孤立线路沉底）；
        // 每条线路仍保留原始 1 基槽位号 n 与对应播放链接，避免调序导致既有播放页 URL 错位或失效。
        if (count($result) > 1 && !empty($vp_cfg) && is_array($vp_cfg)) {
            $sortKeys = [];
            foreach ($result as $item) {
                $rawFrom = $from_list[$item['n'] - 1] ?? '';
                if (isset($vp_cfg[$rawFrom]) && is_array($vp_cfg[$rawFrom])) {
                    $sortKeys[$item['n']] = (isset($vp_cfg[$rawFrom]['sort']) && is_numeric($vp_cfg[$rawFrom]['sort']))
                        ? intval($vp_cfg[$rawFrom]['sort'])
                        : 1000;
                } else {
                    $sortKeys[$item['n']] = PHP_INT_MAX;
                }
            }
            usort($result, static function (array $a, array $b) use ($sortKeys): int {
                $sa = $sortKeys[$a['n']] ?? PHP_INT_MAX;
                $sb = $sortKeys[$b['n']] ?? PHP_INT_MAX;
                return $sa !== $sb ? ($sa <=> $sb) : ($a['n'] <=> $b['n']);
            });
        }
        return $result;
    }

    /**
     * 重复视频分组（GROUP BY name + HAVING COUNT(*) > 1；PostgreSQL 的 HAVING 不认 SELECT 里的别名）
     * @return array [['group_vid','name','vids'=>array,'count','states'=>状态=>部数], ...]
     */
    public static function findDuplicates(): array
    {
        $db = _SERVER('db') ?? NULL;
        if (!$db) return array();
        $rows = \App\Repository\RepositoryFactory::vod()->builder()
            ->select(array('name', 'COUNT(*) as count'))
            ->groupBy('name')
            ->having('COUNT(*)', '>', 1)
            ->orderBy('count', 'DESC')
            ->limit(200)
            ->get();
        if (empty($rows)) return array();

        $names = array_values(array_unique(array_column($rows, 'name')));
        $byName = $states = array();
        foreach (array_chunk($names, 200) as $chunk) {
            $vidRows = \App\Repository\RepositoryFactory::vod()->builder()
                ->select(array('vid', 'name', 'status'))
                ->whereIn('name', $chunk)
                ->orderBy('vid', 'ASC')
                ->get();
            foreach ((array)$vidRows as $vr) {
                $n = (string)($vr['name'] ?? '');
                if (!isset($byName[$n])) $byName[$n] = array();
                if (count($byName[$n]) < 200) {
                    $byName[$n][] = intval($vr['vid']);
                    $status = intval($vr['status']);
                    $states[$n][$status] = ($states[$n][$status] ?? 0) + 1;
                }
            }
        }

        $duplicates = array();
        foreach ($rows as $row) {
            $name = (string)$row['name'];
            $vids = $byName[$name] ?? array();
            if (count($vids) < 2) continue;
            $duplicates[] = array(
                'group_vid' => $vids[0],
                'name' => $name,
                'vids' => $vids,
                'count' => intval($row['count']),
                'states' => $states[$name] ?? array(),
            );
        }
        return $duplicates;
    }

    /** 批量改发布状态，并同步搜索索引；返回实际存在的条数。 */
    public static function setStatus(array $ids, int $status): int
    {
        $names = \App\Service\Collection\VideoOriginService::saveStatus($ids, $status);
        if ($names && !empty(_SERVER('conf')['es_on']) && \App\Service\System\ElasticService::available()) {
            if (0 === $status) {
                $docs = array();
                foreach ($names as $vid => $name) $docs[] = array('vid' => $vid, 'name' => $name);
                \App\Service\System\ElasticService::bulkInsert($docs);
            } else {
                foreach ($names as $vid => $_) \App\Service\System\ElasticService::deleteOne((int)$vid);
            }
        }
        return count($names);
    }

    /**
     * 合并重复视频：把来源视频的线路追加到目标视频，成功后来源进回收站。
     * 来源编码和地址都相同的线路只留一条；任一部已发布，合并结果就保持已发布。
     * @throws \RuntimeException 不能合并的原因；此时目标与来源都不变
     */
    public static function mergeVideos(int $target_vid, array $source_vids): void
    {
        $vids = array_values(array_unique(array_filter(array_map('intval', array_merge(array($target_vid), $source_vids)), static fn($v) => $v > 0)));
        $rows = \App\Repository\RepositoryFactory::vod()->find(array('vid' => $vids), array('vid' => 1), 1, count($vids), 'vid');
        if (empty($rows[$target_vid])) throw new \RuntimeException('影片已不存在，请刷新后重试');
        $target = $rows[$target_vid];
        unset($rows[$target_vid]);
        if (!$rows) throw new \RuntimeException('没有可合并的重复影片，请刷新后重试');
        if (!array_filter($rows, static fn($v) => trim((string)$v['play_url']) !== '')) throw new \RuntimeException('其余影片没有播放地址，无需合并，可直接删除');

        $published = 0 === intval($target['status']);
        $lines = self::playLines($target);
        foreach ($rows as $row) {
            $lines += self::playLines($row);
            $published = $published || 0 === intval($row['status']);
        }
        $update = array();
        foreach (array('play_from', 'play_url', 'play_server', 'play_note') as $field) {
            $values = array_column($lines, $field);
            if ('play_url' === $field) {
                $joined = implode('', $values) === '' ? '' : \App\Service\Collection\ApiExecutionService::joinPlayUrlGroups($values);
                $update[$field] = '' === $joined ? '' : \App\Service\Collection\ApiExecutionService::filterPlayUrlGroups(xn_url_strip($joined));
            } else {
                $update[$field] = implode('', $values) === '' ? '' : implode('$$$', $values);
                // 超宽会被截断成残缺线路，宁可不合并
                if (mb_strlen($update[$field], 'UTF-8') > 255) {
                    throw new \RuntimeException('合并后共 ' . count($lines) . ' 条线路，超过单部影片能保存的数量，请先删掉一些重复影片');
                }
            }
        }
        if (FALSE === self::update($target_vid, $update)) throw new \RuntimeException('影片保存失败，请稍后重试');
        if ($published && 0 !== intval($target['status'])) self::setStatus(array($target_vid), 0);
        foreach (array_keys($rows) as $source_vid) self::deleteAll($source_vid);
    }

    /** 拆出一部影片的线路；键含来源编码与地址，合并时用来去重。 */
    private static function playLines(array $video): array
    {
        if (trim((string)$video['play_url']) === '') return array();
        $cols = array();
        foreach (array('play_from', 'play_server', 'play_note') as $field) $cols[$field] = explode('$$$', (string)($video[$field] ?? ''));
        $lines = array();
        foreach (explode('$$$', (string)$video['play_url']) as $i => $url) {
            $line = array('play_url' => $url);
            foreach ($cols as $field => $values) $line[$field] = $values[$i] ?? '';
            $lines[$line['play_from'] . "\n" . $url] = $line;
        }
        return $lines;
    }

    /**
     * 彻底删除视频（单 id 或数组批量）：回收站快照 + 全部关联面清理。
     * 链路：set_time_limit(0) → video__find 取回整行（取不到行 ⇒ FALSE）→ tag_video 关联删除 +
     * tag.count 按引用次数 bigUpdate 递减 → 涉置顶时清 sticky_video_list、推进 sticky_video_ver、
     * 删 vod_sticky 行 → snapshotVod() 落回收站（含 vod_vid 关联行，供恢复重建）→ 逐 vid 失效 vod_<id>
     * 行缓存 → 删 vod 主表与 vod_vid 索引表 → 清 runtime 计数缓存。
     * ⚠ 函数本身不做权限/CSRF 判定，调用方（后台路由）负责；返回值不反映各步 DELETE 的 rowCount。
     * @param int|array $vid vid 或 vid 数组
     * @return bool TRUE=删除链路执行完毕；FALSE=入参为空或库中无对应行
     */
    public static function deleteAll($vid, bool $deferExternal = false)
    {
        if (!$deferExternal) {
            \App\Service\Front\TypeService::bumpFacets(); // 筛选统计缓存失效
        }
        if (empty($vid)) return FALSE;
        \App\Service\System\ArticleTagSchema::ensureReady();
        set_time_limit(0);
        $n = is_array($vid) ? count($vid) : 1;
        $videolist = \App\Repository\RepositoryFactory::vod()->find(array('vid' => $vid), array('vid' => 1), 1, $n, 'vid');
        if (empty($videolist)) return FALSE;

        $vids = array();
        $tagarr = array();
        $tagvids = array();
        $sticky_vids = array();
        $affectedCids = array();
        foreach ($videolist as $video) {
            $vids[] = $video['vid'];
            $vcid = intval($video['cid'] ?? 0);
            if ($vcid > 0) $affectedCids[$vcid] = true;
            if (!empty($video['tag'])) {
                $tagvids[] = $video['vid'];
                $_tagarr = xn_json_decode($video['tag']);
                foreach ((array)$_tagarr as $_tagid => $tagname) {
                    isset($tagarr[$_tagid]) ? $tagarr[$_tagid] += 1 : $tagarr[$_tagid] = 1;
                }
            }
            if (!empty($video['sticky'])) {
                $sticky_vids[] = $video['vid'];
            }
        }

        // 先落回收站快照再删主表，主表删除失败绝不提前破坏 tag_id / vod_sticky
        if ($vids && false === self::snapshotVod($videolist)) return FALSE;
        if ($vids && FALSE === \App\Repository\RepositoryFactory::vod()->delete(array('vid' => $vids))) {
            return FALSE;
        }
        if ($vids) {
            \App\Repository\RepositoryFactory::vodVid()->delete(array('vid' => $vids));
        }

        $relRowsByTag = array();
        if (!empty($tagvids)) {
            $arlist = \App\Service\Content\TagFlowService::videoFindByVidAll($tagvids);
            if ($arlist) {
                $ids = array();
                foreach ($arlist as $val) {
                    $ids[] = $val['id'];
                    $_t = intval($val['tagid']);
                    isset($relRowsByTag[$_t]) or $relRowsByTag[$_t] = 0;
                    ++$relRowsByTag[$_t];
                }
                \App\Repository\RepositoryFactory::tagVideo()->delete(array('id' => $ids));
            }
        }

        if (!empty($tagarr)) {
            if ($deferExternal) {
                \App\Service\Content\ArticleTagService::recount(array_merge(array_keys($relRowsByTag), array_keys($tagarr)), false);
            } else {
                \App\Service\Content\TagFlowService::decrementTagCounts($relRowsByTag, $tagarr);
            }
        }
        if (!empty($sticky_vids)) {
            \App\Repository\RepositoryFactory::stickyVod()->delete(array('vid' => $sticky_vids));
            if (!$deferExternal) {
                cache_delete('sticky_video_list');
                cache_shared_set('sticky_video_ver', time(), 86400);
            }
        }

        if (!$deferExternal) {
            foreach (array_keys($affectedCids) as $acid) {
                CateService::update($acid, array('videos' => self::countByCid($acid)));
            }
            foreach ($vids as $_vid) content_cache_delete('vod_', $_vid);
            if (!empty(_SERVER('conf')['es_on'])) {
                foreach ($vids as $_vid) \App\Service\System\ElasticService::deleteOne((int)$_vid);
            }
            cache_delete('runtime');
        }
        return TRUE;
    }

    /**
     * 删除视频（单 id 或数组批量）：软删口径——先 snapshotVod() 写回收站快照，再经 video__delete 删 vod 主表行，
     * 成功后同步清理 vod_vid 索引行、tag_video 关联与 tag.count 递减、置顶行及 sticky 缓存
     * （与 deleteAll 对齐；此前软删只删主表致孤儿残留，审计修复），并失效受影响行的 vod_<id> 缓存。
     * 'runtime' 计数缓存恒清（与 ArtService 同口径：批量删同样影响内容计数，不因 id 个数而异）。
     * ⚠ 函数本身不做权限/CSRF 判定，调用方负责。
     * @param int|array $vid vid 或 vid 数组
     * @return int|false video__delete 的影响行数（无匹配行为 0）；入参为空或底层返回 FALSE 时为 FALSE
     */
    public static function delete($vid)
    {
        \App\Service\Front\TypeService::bumpFacets(); // 筛选统计缓存失效
        if (empty($vid)) return FALSE;
        \App\Service\System\ArticleTagSchema::ensureReady();
        // 软删：先写回收站快照再物理删除；快照失败 ⇒ 中止（审查修复轮 C1，fail-closed）
        $n = is_array($vid) ? count($vid) : 1;
        $videolist = \App\Repository\RepositoryFactory::vod()->find(array('vid' => $vid), array('vid' => 1), 1, $n, 'vid');
        if (false === self::snapshotVod($videolist)) return FALSE;
        $r = \App\Repository\RepositoryFactory::vod()->delete(array('vid' => $vid));
        if (FALSE === $r) return FALSE;
        // 同步清理索引/标签/置顶关联（与 deleteAll 对齐；此前软删只删主表，vod_vid/tag_id/sticky 孤儿残留，审计修复）
        $vids = is_array($vid) ? array_values($vid) : array($vid);
        $tagarr = array();
        $tagvids = array();
        $sticky_vids = array();
        $affectedCids = array();
        foreach ($videolist as $video) {
            $vcid = intval($video['cid'] ?? 0);
            if ($vcid > 0) $affectedCids[$vcid] = true;
            if (!empty($video['tag'])) {
                $tagvids[] = $video['vid'];
                $_tagarr = xn_json_decode($video['tag']);
                foreach ((array)$_tagarr as $_tagid => $tagname) {
                    isset($tagarr[$_tagid]) ? $tagarr[$_tagid] += 1 : $tagarr[$_tagid] = 1;
                }
            }
            if (!empty($video['sticky'])) {
                $sticky_vids[] = $video['vid'];
            }
        }
        $relRowsByTag = array();
        if (!empty($tagvids)) {
            $arlist = \App\Service\Content\TagFlowService::videoFindByVidAll($tagvids); // 分页取尽（旧 pagesize 启发式上限清理不净）
            if ($arlist) {
                $ids = array();
                foreach ($arlist as $val) {
                    $ids[] = $val['id'];
                    // 顺带统计每个 tagid 实际删了几行绑定（重复绑定时恒减 1 会让 tag.count 虚高）
                    $_t = intval($val['tagid']);
                    isset($relRowsByTag[$_t]) or $relRowsByTag[$_t] = 0;
                    ++$relRowsByTag[$_t];
                }
                \App\Repository\RepositoryFactory::tagVideo()->delete(array('id' => $ids));
            }
        }
        // 标签计数回补按**实际删掉的绑定行数**（存量库同一 (tagid,vid) 可能多行），
        // 且走 TagFlowService::decrementTagCounts() 以失效 web_tag_{tagid} 缓存（原 bigUpdate 不清）。
        !empty($tagarr) && \App\Service\Content\TagFlowService::decrementTagCounts($relRowsByTag, $tagarr);
        if (!empty($sticky_vids)) {
            cache_delete('sticky_video_list');
            cache_shared_set('sticky_video_ver', time(), 86400);
            \App\Repository\RepositoryFactory::stickyVod()->delete(array('vid' => $sticky_vids));
        }
        if ($vids) {
            \App\Repository\RepositoryFactory::vodVid()->delete(array('vid' => $vids));
            foreach (array_keys($affectedCids) as $acid) {
                CateService::update($acid, array('videos' => self::countByCid($acid)));
            }
            if (!empty(_SERVER('conf')['es_on'])) {
                foreach ($vids as $_vid) \App\Service\System\ElasticService::deleteOne((int)$_vid);
            }
        }
        if (is_array($vid)) {
            foreach ($vid as $_vid) content_cache_delete('vod_', $_vid);
        } else {
            content_cache_delete('vod_', $vid);
        }
        cache_delete('runtime'); // 计数缓存失效（此前写 'videos-' 键与 runtime_init 的 'vod' 键错配，总数永不更新；审计修复；现恒清，与 ArtService 同口径）
        return $r;
    }

    // 视频快照入回收站（软删前置；含 vod_vid 关联行，恢复时重建）。
    // ⚠ 审查修复轮 C1：任一条 put 失败返回 FALSE——调用方据此**中止删除**（fail-closed：
    // 快照写不进去就绝不能删主表，否则内容不可恢复且无留痕；旧实现无视返回值照删）。
    private static function snapshotVod(array $videolist)
    {
        // P-1（2026-10-10 性能修复）：单次 whereIn 分块取回 + PHP 分桶（原：每 vid 一次 SELECT，
        // 批量上限 500 条时 = 500 次往返）。块大小 200 与 admin_param_ids 口径一致。
        $bucket = array();
        $vids = array();
        foreach ($videolist as $video) $vids[] = intval($video['vid']);
        foreach (array_chunk($vids, 200) as $chunk) {
            $rows = db_table('vod_vid')->whereIn('vid', $chunk)->get();
            foreach ((array)$rows as $r) $bucket[intval($r['vid'])][] = $r;
        }
        $done = array();
        foreach ($videolist as $video) {
            $vid = intval($video['vid']);
            if (false === \App\Service\Content\RecycleService::put(\App\Service\Content\RecycleService::TYPE_VOD, $vid, array('row' => $video, 'vod_vid' => $bucket[$vid] ?? array()))) {
                xn_log('snapshotVod: recycle put failed for vid=' . $vid . ', delete aborted', 'recycle_error');
                // ⚠ 补偿清理（复核修正）：失败前已写入的 k-1 条是「半快照」——内容仍在主表却挂在回收站里，
                //   既恢复不了（恢复会因主键已存在而失败）又只能 purge，属幻影条目。这里按本批 vid 回删。
                if (!empty($done)) {
                    \App\Repository\RepositoryFactory::table('recycle', 'id')->delete(array('type' => \App\Service\Content\RecycleService::TYPE_VOD, 'target_id' => $done));
                    xn_log('snapshotVod: rolled back ' . count($done) . ' partial snapshot(s): ' . implode(',', $done), 'recycle_error');
                }
                return false;
            }
            $done[] = $vid;
        }
        return true;
    }
}
