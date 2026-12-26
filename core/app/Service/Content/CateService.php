<?php
namespace App\Service\Content;

class CateService
{
    /** 统一进程内记忆化桶：deleteCache() 一次清零全部派生状态（消除 7 处独立 static 互不相通的陈旧缓存缺陷） */
    private static array $memo = array();

    /** @return int|false */
    public static function create(array $data): int|false
    {
        $result = \App\Repository\RepositoryFactory::cate()->create($data);
        self::deleteCache();
        return $result;
    }

    /** @return int|false */
    public static function update(int $cid, array $data): int|false
    {
        $result = \App\Repository\RepositoryFactory::cate()->update(array('cid' => $cid), $data);
        self::deleteCache();
        return $result;
    }

    /**
     * 读单个分类（统一返回 array，未命中返回空数组）。
     * 列表缓存不含 content 大列；编辑页/单页需显式传 $withContent = true 补读正文。
     */
    public static function read(int $cid, bool $withContent = false): array
    {
        $conf = _SERVER('conf');         global $catelist;
        if (!empty($conf['cache']['enable'])) {
            if (empty($catelist[$cid])) return array();
            $row = $catelist[$cid];
            if ($withContent && !array_key_exists('content', $row)) {
                $full = \App\Repository\RepositoryFactory::cate()->findOne(array('cid' => $cid));
                if (is_array($full) && array_key_exists('content', $full)) {
                    $row['content'] = $full['content'];
                }
            }
            return $row;
        }
        $cate = \App\Repository\RepositoryFactory::cate()->findOne(array('cid' => $cid));
        if (!is_array($cate)) return array();
        self::format($cate);
        return $cate;
    }

    /**
     * 删除分类（业务级联口径，fail-closed）：
     *  · 分类必须存在于全局 $catelist（引导阶段预载），取不到即拒绝删除返回 FALSE；
     *  · type=1（频道）分批查 vod 主表（索引不含未发布影片），把该频道下全部视频走
     *    VideoService::deleteAll 级联硬删（含回收站快照/标签/置顶清理，量大耗时）；
     *  · 有父类（cup）则给父类 son- 1；
     *  · 删 cate 表行并 deleteCache()。
     * ⚠ 不校验权限，调用方（后台路由）负责权限位 + CSRF；文章面（art_aid）不在此级联范围。
     * @param int $cid 分类主键
     * @return int|false 受影响行数（cate()->delete）；入参空或分类不存在为 FALSE
     */
    public static function delete(int $cid): int|false
    {
        global $catelist;
        if (empty($cid)) return FALSE;
        $cate = $catelist[$cid] ?? array();
        if (empty($cate)) return FALSE;
        $model = intval($cate['model'] ?? 0);
        if (1 == intval($cate['type'] ?? 0)) {
            $batchSize = 200;
            if ($model === 1) {
                // 文章分类：恒取第 1 页循环删除，避免边删边翻页遗漏且避免文章成孤儿
                $guard = 0;
                while ($guard++ < 5000) {
                    $artlist = \App\Repository\RepositoryFactory::artAid()->find(array('cid' => $cid), array('aid' => 1), 1, $batchSize, 'aid', array('aid'));
                    if (empty($artlist)) break;
                    $aids = array_values(array_filter(array_map('intval', array_keys($artlist))));
                    if (empty($aids)) break;
                    if (FALSE === \App\Service\Content\ArtService::deleteAll($aids)) {
                        return FALSE;
                    }
                }
            } else {
                // 视频分类：恒取第 1 页小批次删除，消除偏移跳过 ~50% 视频与大 IN 列表隐患
                $guard = 0;
                while ($guard++ < 5000) {
                    $videolist = \App\Repository\RepositoryFactory::vod()->find(array('cid' => $cid), array('vid' => 1), 1, $batchSize, 'vid', array('vid'));
                    if (empty($videolist)) break;
                    $vids = array_values(array_filter(array_map('intval', array_keys($videolist))));
                    if (empty($vids)) break;
                    if (FALSE === \App\Service\Content\VideoService::deleteAll($vids)) {
                        return FALSE;
                    }
                }
            }
        }
        !empty($cate['cup']) and self::update(intval($cate['cup']), array('son-' => 1));
        $result = \App\Repository\RepositoryFactory::cate()->delete(array('cid' => $cid));
        self::deleteCache();
        return $result;
    }

    /**
     * 分类列表查询（进程级 static 记忆化：同参数组合在常驻 worker 内只查一次库）。
     * 转发 cate()->find(..., 'cid')——全列取回、按 cid 为键，未传列清单（cate 表列面小）；
     * 默认 orderby rank 降序、页宽 1000（≈全量）。
     * ⚠ 记忆化的数组是同引用返回，调用方就地修改会污染后续命中结果（如 findFmt 的 format 就是就地加字段）。
     * @param array $cond 查询条件（applyCond 语法）
     * @param array $orderby 列=>1/-1，默认 rank DESC
     * @param int $page 页码（1 起）
     * @param int $pagesize 页宽
     * @return array cid => 原始分类行；无结果空数组
     */
    public static function find(array $cond = array(), array $orderby = array('rank' => -1), int $page = 1, int $pagesize = 1000, array $col = array()): array
    {
        // 列清单进静态缓存键：同条件不同列口径不能互相复用（收口批次复核：列表口径排除 content）
        $key = 'find:' . md5(xn_json_encode($cond) . xn_json_encode($orderby) . $page . '_' . $pagesize . '_' . xn_json_encode($col));
        if (isset(self::$memo[$key])) return self::$memo[$key];
        self::$memo[$key] = \App\Repository\RepositoryFactory::cate()->find($cond, $orderby, $page, $pagesize, 'cid', $col);
        return self::$memo[$key];
    }

    /**
     * 分类计数：转发 cate()->count($cond)（QueryBuilder COUNT(*)）。
     * @param array $cond 查询条件；空数组 = 全表计数
     * @return int
     */
    public static function count(array $cond = array()): int
    {
        return \App\Repository\RepositoryFactory::cate()->count($cond);
    }

    /**
     * 用户组对分类的权限判定（前台阅读门禁用；fail-closed：分类不在全局 $catelist 直接 FALSE）。
     * 两档口径：
     *  · 分类开启独立权限（accesson=1）：要求「组权限位未显式置 0」且「分类 accesslist 对该 gid
     *    显式授予 $access」同时成立——分类白名单是必要条件；
     *  · 未开启：只看组权限位 $grouplist[$gid][$access]。
     * $access 为权限键名（现用调用点传 'allowread'）。依赖引导预载的 $grouplist/$catelist，不触库。
     * @param int|string $cid 分类主键
     * @param int|string $gid 用户组主键
     * @param string $access 权限键
     * @return bool
     */
    public static function accessUser($cid, $gid, string $access): bool
    {
        global $grouplist, $catelist;
        if (empty($catelist[$cid])) return FALSE;
        $group = $grouplist[$gid] ?? array();
        $cate = $catelist[$cid];
        if (!empty($cate['accesson'])) {
            return (!isset($group[$access]) || $group[$access]) && !empty($cate['accesslist'][$gid][$access]);
        }
        return !empty($group[$access]);
    }

    /**
     * cate 表 cid 最大值（≈最新分类 id）：转发 cate()->maxId('cid')。
     * @return int 无行时为 0
     */
    public static function maxId(): int
    {
        return \App\Repository\RepositoryFactory::cate()->maxId('cid');
    }

    //------------------------ 展示格式化（原 model/cate.php cate_find_fmt 等搬入） ------------------------
    /**
     * 分类列表（格式化版）——**列表口径刻意排除 `content` 大列**（收口批次复核修正）：
     * `content` 是单页正文 mediumtext，而本方法产物会被 `listCache()` 以 `catelist` 键缓存 7200s
     * 并在**每个前台请求**里作为 `$catelist` 全局携带；若随列表取回，站点有 N 个单页就把 N 份正文
     * 塞进每次请求的内存与分布式缓存（O(页面数 × 正文大小)）。单页正文改由 route/page.php 按 cid
     * 单行 `cate_read()` 取（管理员编辑页同样走 cate_read，本来就带全列）。
     * @param array    $cond     条件
     * @param array    $orderby  排序
     * @param int      $page     页码
     * @param int      $pagesize 每页条数
     * @param string[] $col      列清单（默认列表口径，不含 content）
     */
    public static function findFmt($cond = array(), $orderby = array('rank' => -1), $page = 1, $pagesize = 1000, $col = array()): array
    {
        empty($col) and $col = array(
            'cid', 'cup', 'son', 'name', 'type', 'model', 'category', 'alias', 'rank',
            'display', 'nav_display', 'create_date', 'seo_key', 'seo_des', 'seo_title', 'videos', 'arts',
        );
        $catelist = self::find($cond, $orderby, $page, $pagesize, $col);
        if ($catelist) {
            foreach ($catelist as $key => &$cate) {
                self::format($cate);
            }
        }
        return $catelist;
    }

    /**
     * 分类行展示字段就地格式化（按引用修改，原 model/cate.php 格式化面搬入）：
     * 补 create_date_fmt；type=1 的频道按 category 形态生成 url——1=专题页(cate-)、
     * 2=有内容走单页(page-{seo_des})否则列表页(list-)、3/默认=列表页；
     * url_rewrite_on>1 且有 alias 时，category 0/1 的 url 改用别名伪静态；最后恒补 type_url。
     * ⚠ url 由别名/seo_des 等入库值拼装，转义边界在入库侧（param/xn_html_safe），此处不加工不转义；
     *   空行直接返回不修改。
     * @param array $cate 分类行（须含 type/category/model 等键），按引用原地修改；本方法无返回值
     */
    public static function format(&$cate): void
    {
        $conf = _SERVER('conf');
        $route_list = $conf['route']['list'];
        $route_cate = $conf['route']['cate'];
        if (empty($cate)) return;
        $cate['create_date_fmt'] = date('Y-n-j', $cate['create_date']);
        if ($cate['type']) {
            switch ($cate['model']) {
                default:
                    switch ($cate['category']) {
                        case 1:
                            $cate['url'] = url($route_cate . '-' . $cate['cid'], array(), FALSE);
                            break;
                        case 2:
                            // 单页（审查修复轮 A4 已实现 route/page.php + page.html）：恒拼 page-<seo_des>。
                            // 此前按 videos 非空才拼、为空回退列表页——单页链接与其内容数无关，回退只会
                            // 造成语义混乱；且旧实现下该链接实际落到首页（无单页路由）。
                            $cate['url'] = url('page-' . xn_urlencode(trim((string)$cate['seo_des'])), array(), FALSE);
                            break;
                        case 3:
                            $cate['url'] = url($route_list . '-' . $cate['cid'], array(), FALSE);
                            break;
                        default:
                            $cate['url'] = url($route_list . '-' . $cate['cid'], array(), FALSE);
                            break;
                    }
                    break;
            }
            if ($conf['url_rewrite_on'] > 1 && $cate['alias']) {
                if (0 == $cate['category'] || 1 == $cate['category']) {
                    $cate['url'] = url(xn_urlencode($cate['alias']), array(), FALSE);
                }
            }
        }
        $cate['type_url'] = url($conf['route']['type'] . '-' . $cate['cid'], array(), false);
    }

    // 门户 获取需要在频道显示的栏目 cid name index_new最新显示数量
    public static function channelCategory($cid): ?array
    {
        global $catelist_show;
        $key = 'chcat:' . intval($cid);
        if (array_key_exists($key, self::$memo)) return self::$memo[$key];
        if (empty($catelist_show[$cid])) return NULL;
        $cate = $catelist_show[$cid];
        self::$memo[$key] = $cate['son'] ? arrlist_cond_orderby($catelist_show, array('cup' => $cid, 'type' => 1, 'category' => 0), array('cid' => -1), 1, 1000) : NULL;
        return self::$memo[$key];
    }

    public static function aliasMap(): array|string
    {
        global $catelist;
        $key = 'aliasMap';
        if (isset(self::$memo[$key])) return self::$memo[$key];
        if (empty($catelist)) return '';
        // 中间态：cid => alias，仅为保序做下面的 first-wins 去重，不再直接当缓存用
        $byCid = array();
        foreach ($catelist as $val) {
            if ($val['alias']) $byCid[$val['cid']] = $val['alias'];
        }
        // 重复 alias 检测：first-wins + 告警（此前 array_flip 后者静默覆盖；审计修复）
        $flip = array();
        foreach ($byCid as $cid => $alias) {
            if (isset($flip[$alias])) {
                xn_log('duplicate cate alias ignored: ' . $alias . ' (cid=' . $cid . ')', 'cate_error');
                continue;
            }
            $flip[$alias] = $cid;
        }
        self::$memo[$key] = $flip;
        return $flip;
    }

    public static function aliasCache(): array|string
    {
        $key = 'cate-alias-cache';
        $mkey = 'aliasCache';
        if (isset(self::$memo[$mkey])) return self::$memo[$mkey];
        $arr = cache_get($key);
        if (NULL === $arr) {
            $arr = self::aliasMap();
            !empty($arr) AND cache_set($key, $arr);
        }
        self::$memo[$mkey] = empty($arr) ? '' : $arr;
        return self::$memo[$mkey];
    }

    public static function listCache(): ?array
    {
        global $catelist, $domain;
        $mkey = 'listCache';
        if (isset(self::$memo[$mkey])) return self::$memo[$mkey];
        $useGlobalCache = empty($domain['site']) || !is_array($domain['site']);
        if ($useGlobalCache) {
            if (function_exists('cache_remember')) {
                $catelist = cache_remember('catelist', 7200, static function (): array {
                    // 全站分类索引保留全部父级，多个资源站分别导入后可能超过单个源的分类数。
                    return self::findFmt([], ['rank' => -1], 1, PHP_INT_MAX);
                });
            } else {
                $catelist = cache_get('catelist');
            }
        }
        if (NULL === $catelist) {
            $catelist = self::findFmt([], ['rank' => -1], 1, PHP_INT_MAX);
            if ($useGlobalCache) {
                cache_set('catelist', $catelist, 7200);
            }
        }
        self::$memo[$mkey] = is_array($catelist) ? $catelist : NULL;
        return self::$memo[$mkey];
    }

    /**
     * 失效分类列表与别名映射的进程内记忆化及跨进程缓存（支持同进程多次调用，不跳过后续失效）。
     */
    public static function deleteCache(): void
    {
        self::$memo = array();
        cache_delete('cate-alias-cache');
        cache_delete('catelist');
        \App\Service\Front\TypeService::bumpFacets();
    }

    public static function channelVideoCache($cid, $pagesize): ?array
    {
        $vis = ContentVisibilityService::fingerprint();
        $rw = intval(_SERVER('conf')['url_rewrite_on'] ?? 0);
        $site = function_exists('page_cache_site_suffix') ? page_cache_site_suffix() : '';
        // 带内容版本：新采集、改片名、改分类后立即换新，不必等 20 分钟过期
        $key = 'channel_video_' . intval($cid) . '_' . intval($pagesize) . '_v' . $vis . '_r' . $rw . $site . '_cv' . page_cache_version();
        $mkey = 'chv:' . $key;
        if (array_key_exists($mkey, self::$memo)) return self::$memo[$mkey];
        if (function_exists('page_cache_host_cacheable') && !page_cache_host_cacheable()) {
            // 域名不可信时不读写共享缓存（同 block_cache()），只在本次请求内记住结果
            $arr = self::channelVideo($cid, $pagesize);
        } elseif (function_exists('cache_remember')) {
            $arr = cache_remember($key, 1200, static function () use ($cid, $pagesize): ?array {
                return self::channelVideo($cid, $pagesize);
            }, array('skip_empty' => true));
        } else {
            $arr = cache_get($key);
            if (NULL === $arr) {
                $arr = self::channelVideo($cid, $pagesize);
                empty($arr) || cache_set($key, $arr, 1200);
            }
        }
        self::$memo[$mkey] = empty($arr) ? NULL : $arr;
        return self::$memo[$mkey];
    }

    public static function channelArtCache($cid, $pagesize): ?array
    {
        $vis = ContentVisibilityService::fingerprint();
        $rw = intval(_SERVER('conf')['url_rewrite_on'] ?? 0);
        $site = function_exists('page_cache_site_suffix') ? page_cache_site_suffix() : '';
        $key = 'channel_art_' . intval($cid) . '_' . intval($pagesize) . '_v' . $vis . '_r' . $rw . $site . '_cv' . page_cache_version();
        $mkey = 'cha:' . $key;
        if (array_key_exists($mkey, self::$memo)) return self::$memo[$mkey];
        if (function_exists('page_cache_host_cacheable') && !page_cache_host_cacheable()) {
            // 域名不可信时不读写共享缓存（同 block_cache()），只在本次请求内记住结果
            $arr = self::channelArt($cid, $pagesize);
        } elseif (function_exists('cache_remember')) {
            $arr = cache_remember($key, 1200, static function () use ($cid, $pagesize): ?array {
                return self::channelArt($cid, $pagesize);
            }, array('skip_empty' => true));
        } else {
            $arr = cache_get($key);
            if (NULL === $arr) {
                $arr = self::channelArt($cid, $pagesize);
                empty($arr) || cache_set($key, $arr, 1200);
            }
        }
        self::$memo[$mkey] = empty($arr) ? NULL : $arr;
        return self::$memo[$mkey];
    }

    /**
     * 频道页文章区块装配（不读缓存，缓存壳是 channelArtCache）：
     *  ① channelCategory($cid) 取该频道下展示中的子频道；
     *  ② 各子频道经 cateTopRows('art_aid', dir=-1) 单条 UNION ALL 批量取 aid（P-2；异常自动降级逐条）；
     *  ③ ArtService::findAsc 一次装配内容行后 array_reverse（aid 大者在前），回填 list[cid]['news']，
     *     list 按 rank 降序、cid 重排键。
     * ⚠ 本方法不产生 sticky 键（其后的 sticky 编号分支是恒不可达的死代码，从 channelVideo 拷贝残留，仅记录不动）；
     *   取页方向 dir=-1，即各子频道最新的 pagesize 条；降级路径 find 同方向。
     * @param int|string $cid 频道分类 id；空 ⇒ NULL
     * @param int $pagesize 每子频道条数
     * @return array|null 空 cid ⇒ NULL；否则 ['list' => cid=>子频道区块（news 子键可选）]
     */
    public static function channelArt($cid, $pagesize): ?array
    {
        if (empty($cid)) return NULL;
        $page = 1;
        $category_catelist = self::channelCategory($cid);
        $allowedMap = array_flip(ContentVisibilityService::categoryIds());
        $arrlist = array();
        $cate_aids = array();
        $aidlist = array();
        $cat_top_cids = array();
        if ($category_catelist) {
            foreach ($category_catelist as &$_cate) {
                $subCid = intval($_cate['cid']);
                if (!isset($allowedMap[$subCid])) continue;
                $arrlist['list'][$subCid] = array(
                    'cid' => $_cate['cid'],
                    'name' => $_cate['name'],
                    'rank' => $_cate['rank'],
                    'type' => $_cate['type'],
                    'url' => $_cate['url'],
                    'channel_new' => $pagesize,
                );
                $cat_top_cids[] = $subCid;
            }
            $aidlist += $cate_aids;
        }
        // P-2：单条 UNION ALL 取各分类 TOP-N
        if (!empty($cat_top_cids)) {
            foreach (self::cateTopRows('art_aid', 'aid', $cat_top_cids, $pagesize, -1) as $key => $_art) {
                $cate_aids[$key] = $_art;
            }
            $aidlist += $cate_aids;
        }
        $aidarr = arrlist_values($aidlist, 'aid');
        if (empty($aidarr)) {
            $arrlist['list'] = isset($arrlist['list']) ? array_multisort_key($arrlist['list'], 'rank', FALSE, 'cid') : array();
            return $arrlist;
        }
        $aidarr = array_unique($aidarr);
        $items = ArtService::findAsc($aidarr, count($aidarr));
        $items = ContentVisibilityService::filter(is_array($items) ? array_reverse($items) : array());
        foreach ($items as &$_art) {
            isset($cate_aids[$_art['aid']]) and $arrlist['list'][$_art['cid']]['news'][$_art['aid']] = $_art;
        }
        if (isset($arrlist['sticky'])) {
            $i = 0;
            foreach ($arrlist['sticky'] as &$val) {
                ++$i;
                $val['i'] = $i;
            }
        }
        isset($arrlist['list']) and $arrlist['list'] = array_multisort_key($arrlist['list'], 'rank', FALSE, 'cid');
        return $arrlist;
    }

    /**
     * 频道页视频区块装配（不读缓存，缓存壳是 channelVideoCache）：
     *  ① channelCategory($cid) 取该频道下展示中的子频道；
     *  ② 各子频道经 cateTopRows('vod_vid', dir=-1) 单条 UNION ALL 批量取 vid（P-2；异常自动降级逐条），
     *     叠加该频道置顶位 VideoService::stickyListMap($cid)；
     *  ③ VideoService::findAsc(light=TRUE，排除 play_url 大字段) 一次装配后 array_reverse
     *     （集合内按 vid 降序），回填 list[cid]['news'] 与 sticky（sticky 编 i 序号），
     *     list 按 rank 降序、cid 重排键。
     * 取页方向 dir=-1，即各子频道最新的 pagesize 条，与 indexVideo 一致；降级路径 find 同方向。
     * @param int|string $cid 频道分类 id；空 ⇒ NULL
     * @param int $pagesize 每子频道条数
     * @return array|null 空 cid ⇒ NULL；否则 ['list' => cid=>子频道区块（news 子键可选）, 'sticky' => vid=>行(可选)]
     */
    public static function channelVideo($cid, $pagesize): ?array
    {
        if (empty($cid)) return NULL;
        $page = 1;
        $category_catelist = self::channelCategory($cid);
        $allowedMap = array_flip(ContentVisibilityService::categoryIds());
        $arrlist = array();
        $cate_vids = array();
        $vidlist = array();
        $cat_top_cids2 = array();
        if ($category_catelist) {
            foreach ($category_catelist as &$_cate) {
                $subCid = intval($_cate['cid']);
                if (!isset($allowedMap[$subCid])) continue;
                $arrlist['list'][$subCid] = array(
                    'cid' => $_cate['cid'],
                    'name' => $_cate['name'],
                    'rank' => $_cate['rank'],
                    'type' => $_cate['type'],
                    'url' => $_cate['url'],
                    'channel_new' => $pagesize,
                );
                $cat_top_cids2[] = $subCid;
            }
            $vidlist += $cate_vids;
        }
        // P-2：单条 UNION ALL 取各分类 TOP-N
        if (!empty($cat_top_cids2)) {
            foreach (self::cateTopRows('vod_vid', 'vid', $cat_top_cids2, $pagesize, -1) as $key => $_video) {
                $cate_vids[$key] = $_video;
            }
            $vidlist += $cate_vids;
        }
        $stickylist = VideoService::stickyListMap($cid);
        empty($stickylist) || $vidlist += $stickylist;
        $vidarr = arrlist_values($vidlist, 'vid');
        if (empty($vidarr)) {
            $arrlist['list'] = isset($arrlist['list']) ? array_multisort_key($arrlist['list'], 'rank', FALSE, 'cid') : array();
            return $arrlist;
        }
        $vidarr = array_unique($vidarr);
        $items = VideoService::findAsc($vidarr, count($vidarr), true);
        $items = ContentVisibilityService::filter(is_array($items) ? array_reverse($items) : array());
        foreach ($items as &$_video) {
            isset($cate_vids[$_video['vid']]) and $arrlist['list'][$_video['cid']]['news'][$_video['vid']] = $_video;
            isset($stickylist[$_video['vid']]) and $arrlist['sticky'][$_video['vid']] = $_video;
        }
        if (isset($arrlist['sticky'])) {
            $i = 0;
            foreach ($arrlist['sticky'] as &$val) {
                ++$i;
                $val['i'] = $i;
            }
        }
        isset($arrlist['list']) and $arrlist['list'] = array_multisort_key($arrlist['list'], 'rank', FALSE, 'cid');
        return $arrlist;
    }

    private static function listFingerprint($catelist): string
    {
        if (!is_array($catelist)) return '0';
        $sig = count($catelist);
        foreach ($catelist as $k => $v) {
            if (!is_array($v)) continue;
            $sig .= '|' . $k . ':' . ($v['cup'] ?? '') . ':' . ($v['rank'] ?? '') . ':' . ($v['type'] ?? '') . ':' . ($v['display'] ?? '') . ':' . ($v['nav_display'] ?? '') . ':' . ($v['category'] ?? '') . ':' . ($v['name'] ?? '');
        }
        return md5($sig);
    }

    /**
     * 获取CMS全部栏目，包括频道的树形结构（按输入 $catelist 指纹缓存，避免不同入参返回陈旧树）。
     */
    public static function categoryTree($catelist): ?array
    {
        if (empty($catelist)) return NULL;
        $mkey = 'tree:' . self::listFingerprint($catelist);
        if (isset(self::$memo[$mkey])) return self::$memo[$mkey];
        $arrlist = arrlist_cond_orderby($catelist, array('type' => 1), array(), 1, count($catelist));
        $arrlist = self::categoryTreeFormat($arrlist);
        self::$memo[$mkey] = array_multisort_key($arrlist, 'rank', FALSE, 'cid');
        return self::$memo[$mkey];
    }

    /**
     * 前台导航栏专用树：仅保留 type=1、nav_display=1 且当前用户组可读（allowread）的栏目及子栏目。
     */
    public static function navTree($catelist): array
    {
        if (empty($catelist) || !is_array($catelist)) return array();
        $visFp = ContentVisibilityService::fingerprint();
        $mkey = 'navtree:' . self::listFingerprint($catelist) . ':' . $visFp;
        if (isset(self::$memo[$mkey])) return self::$memo[$mkey];
        $visibleMap = array_flip(ContentVisibilityService::categoryIds());
        $filtered = array();
        foreach ($catelist as $k => $row) {
            if (!is_array($row)) continue;
            $cid = intval($row['cid'] ?? 0);
            if ($cid <= 0 || 1 != intval($row['type'] ?? 0) || 1 != intval($row['nav_display'] ?? 0)) continue;
            if (!isset($visibleMap[$cid])) continue;
            $filtered[$k] = $row;
        }
        $arrlist = self::categoryTreeFormat($filtered);
        self::$memo[$mkey] = array_multisort_key($arrlist, 'rank', FALSE, 'cid');
        return self::$memo[$mkey];
    }

    /**
     * 格式化为树状结构 (会舍弃不合格的结构)
     */
    public static function categoryTreeFormat($catelist): array
    {
        $children = [];
        foreach ((array)$catelist as $row) $children[(int)$row['cup']][] = $row;
        // 从根开始组装，兼容任意源站排序以及多级子分类。
        $branch = static function (int $pid) use (&$branch, &$children): array {
            $out = [];
            foreach ($children[$pid] ?? [] as $row) {
                $cid = (int)$row['cid'];
                if ($cid <= 0) continue;
                if (isset($children[$cid])) $row['sonlist'] = $branch($cid);
                $out[$cid] = $row;
            }
            return $out;
        };
        return $branch(0);
    }

    /**
     * 分类自身及其全部下级的 cid（自身恒在首位；分类不存在时只返回自身，父级成环也能终止）。
     * 不做可见性过滤，供后台批量任务使用；前台列表请用 QueryService::channel*ChildCids()。
     * @return int[]
     */
    public static function withDescendants(int $cid, array $catelist): array
    {
        $children = [];
        foreach ($catelist as $row) $children[(int)($row['cup'] ?? 0)][] = (int)($row['cid'] ?? 0);
        $found = [$cid => $cid];
        $queue = [$cid];
        while ($queue) {
            foreach ($children[array_shift($queue)] ?? [] as $child) {
                if ($child <= 0 || isset($found[$child])) continue;
                $found[$child] = $queue[] = $child;
            }
        }
        return array_values($found);
    }

    /**
     * 后台可选的内容分类：指定 model 的频道与列表（频道可直接挂内容，单页不行），上级在前、下级缩进。
     * 上级缺失的分类也列出，否则编辑时会被浏览器悄悄换成第一项。
     * @return array cid=>分类行
     */
    public static function contentOptions(array $catelist, int $model): array
    {
        $children = $rows = array();
        foreach ($catelist as $row) {
            if (intval($row['model'] ?? 0) !== $model || 2 === intval($row['category'] ?? 0)) continue;
            $rows[intval($row['cid'])] = $row;
        }
        foreach ($rows as $cid => $row) {
            $cup = intval($row['cup'] ?? 0);
            $children[$cup !== $cid && isset($rows[$cup]) ? $cup : 0][] = $cid;
        }
        $out = array();
        $walk = static function (array $cids, int $depth) use (&$walk, &$out, $rows, $children): void {
            foreach ($cids as $cid) {
                if (isset($out[$cid])) continue;
                $row = $rows[$cid];
                $row['name'] = str_repeat('　', $depth) . ($row['name'] ?? '');
                $out[$cid] = $row;
                $walk($children[$cid] ?? array(), $depth + 1);
            }
        };
        $walk($children[0] ?? array(), 0);
        $walk(array_keys($rows), 0); // 上级成环的也不漏
        return $out;
    }

    /**
     * 按 model/display/category 过滤栏目列表（按入参指纹 + 条件键缓存）
     */
    public static function categoryList($catelist, $model = 0, $display = 0, $category = 0): ?array
    {
        if (empty($catelist)) return NULL;
        $mkey = 'clist:' . self::listFingerprint($catelist) . ':' . $model . '-' . $display . '-' . $category;
        if (array_key_exists($mkey, self::$memo)) return self::$memo[$mkey];
        $out = array();
        if ($display) {
            foreach ($catelist as $k => $val) {
                if (1 == $val['display'] && 1 == $val['type'] && $val['category'] == $category) {
                    $out[$k] = $val;
                }
            }
        } else {
            foreach ($catelist as $k => $val) {
                if (1 == $val['type'] && $val['category'] == $category) {
                    $out[$k] = $val;
                }
            }
        }
        self::$memo[$mkey] = empty($out) ? NULL : $out;
        return self::$memo[$mkey];
    }

/**
     * 栏目安全信息（原 cate_safe_info：原样返回）
     */
    public static function safeInfo($cate): mixed
    {
        return $cate;
    }

    /**
     * 过滤栏目 SEO 冗余字段
     */
    public static function filter($catelist): array
    {
        if (!is_array($catelist)) return array();
        foreach ($catelist as &$val) {
            unset($val['seo_des'], $val['seo_title'], $val['seo_key'], $val['create_date_fmt']);
        }
        return $catelist;
    }

    /**
     * 按 model 查找栏目（原 findcate：返回 name/url 两键数组）
     */
    public static function findCate($data, $model, $defaultUrl = '/', $defaultName = '默认'): array
    {
        if (!is_array($data) || empty($data)) {
            return array('name' => $defaultName, 'url' => $defaultUrl);
        }
        foreach ($data as $v) {
            if (!is_array($v)) continue;
            if (!isset($v['model'], $v['url'], $v['name'])) continue;
            if ($v['model'] == $model && !empty($v['url'])) {
                return array('name' => $v['name'], 'url' => $v['url']);
            }
        }
        return array('name' => $defaultName, 'url' => $defaultUrl);
    }


    /**
     * P-2（2026-10-10 性能修复）：多分类 TOP-N 批量取——单条 UNION ALL 替代逐分类 SELECT。
     *
     * 背景：首页/栏目页按「每个分类取最新 N 条」装配（原实现每分类一条 find()，
     * 分类数 N ⇒ N 次 DB 往返）。本方法把 N 条查询合并为 1 条 UNION ALL：
     *   每个子查询带各自 ORDER BY + LIMIT（语义与原 find 完全一致），cid 全部走 ? 绑定。
     *   LIMIT 数值与表名/主键列名为调用方字面量（intval / 白名单构造），无注入面。
     * 执行失败（表缺失等）→ 记日志并自动降级回逐分类查询（行为等价原实现）。
     *
     * @param string $table 索引表名（'vod_vid'/'art_aid'，调用方常量）
     * @param string $pk    主键列（'vid'/'aid'，调用方常量）
     * @param array  $cids  分类 id 列表
     * @param int    $num   每分类取多少条（intval）
     * @param int    $dir   排序方向（1=ASC 其余=DESC，与 applyOrderBy 语义一致）
     * @return array 主键 => 行（行仅含主键列，与原 find(col=[pk]) 返回形状一致）
     */
    private static function cateTopRows(string $table, string $pk, array $cids, int $num, int $dir): array
    {
        if (!$cids) return array();
        $db = _SERVER('db');
        if (!$db || !method_exists($db, 'prepare_execute')) return array();
        $num = max(1, $num);
        $order = 1 == $dir ? 'ASC' : 'DESC';
        list($qPk, $qCid, $qTable) = array($db->qi($pk), $db->qi('cid'), $db->qi($db->tablepre . $table));
        $part = "SELECT $qPk, $qCid FROM $qTable WHERE $qCid = ? ORDER BY $qPk $order LIMIT $num";
        // SQLite 不接受带括号的 UNION 分段，段内也不能直接写 ORDER BY / LIMIT，要包成子查询
        $part = 'sqlite' === $db->type ? "SELECT $qPk, $qCid FROM ($part)" : "($part)";
        $parts = array_fill(0, count($cids), $part);
        $params = array_values(array_map('intval', $cids));
        $rows = array();
        try {
            $st = $db->prepare_execute(implode(' UNION ALL ', $parts), $params);
            if ($st) {
                foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                    if (isset($r[$pk])) $rows[intval($r[$pk])] = array($pk => intval($r[$pk]));
                }
                return $rows;
            }
        } catch (\Throwable $e) {
            if (function_exists('xn_log')) {
                xn_log('cateTopRows union failed (' . $table . '): ' . $e->getMessage() . ' → fallback to per-cate queries', 'cate_union_error');
            }
        }
        // 降级路径：逐分类查询（与原实现等价）
        $repo = \App\Repository\RepositoryFactory::table($table, $pk);
        foreach ($cids as $cid) {
            $batch = $repo->find(array('cid' => $cid), array($pk => $dir), 1, $num, $pk, array($pk));
            foreach ((array)$batch as $key => $row) $rows[$key] = $row;
        }
        return $rows;
    }
}
