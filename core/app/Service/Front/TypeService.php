<?php
namespace App\Service\Front;

/**
 * 前台 types 筛选页（route/type.php 唯一取数入口）。
 * URL：?types-{cid}_{area}_{year}_{lang}[_{sort}][-{page}].html
 *  - 空段保位；sort ∈ {''(=最新), hot}；year 支持 'YYYY'（精确）与 '~YYYY'（≤YYYY，「更早」；不用 '-'，它是页码分隔符）。
 *  - 选项值来自库内真实数据（facets），同义词/多值字段在 PHP 侧展开成「原始值 IN 列表」，
 *    查询仍走等值索引（不做 LIKE 全表扫）。
 *  - 非法选项值 / 不存在的 cid ⇒ not_found=1（路由回 404）；越界页 ⇒ redirect（302 末页）。
 */
class TypeService
{
    /** 排序白名单：段值 => [显示名, 排序字段]。库内 douban_score 仅 1 条有值 ⇒ 不提供「评分」。 */
    public const SORTS = array(
        '' => array('最新', 'vid'),
        'hot' => array('最热', 'views'),
    );

    /** 地区/语言同义词：归一名 => 等价写法（多值字段按 , / 、 拆分后逐段匹配）。 */
    private const SYN = array(
        'lang' => array(
            '国语' => array('国语', '汉语普通话', '普通话', '华语', '汉语', '国语对白', '汉语普通话Manda', '普通话Manda', 'Mandarin'),
            '粤语' => array('粤语', '广东话', '粤语对白', 'Cantonese'),
            '闽南语' => array('闽南语', '台语'),
            '英语' => array('英语', 'English', '英文'),
            '韩语' => array('韩语', '韩国语'),
            '日语' => array('日语', '日本语'),
        ),
        'area' => array(
            '中国大陆' => array('中国大陆', '大陆', '内地', '国产', '中国'),
            '中国香港' => array('中国香港', '香港', '港台'),
            '中国台湾' => array('中国台湾', '台湾', '港台'),
            '美国' => array('美国', 'USA'),
            '韩国' => array('韩国', '南韩'),
        ),
    );

    private const YEAR_SHOW = 6;     // 年份行显示最近 N 个，其余归入「更早」
    private const OPT_SHOW = 12;     // 地区/语言主行最多 N 项，其余进「更多」
    private const AUTO_MIN = 10;     // 配置未列的库内值，条数 ≥ 此值才自动补入
    private const FACET_TTL = 1800;  // 统计缓存（另有版本键主动失效，见 bumpFacets）
    private static array $facetMemo = array();
    private static int $bumpSeq = 0;

    /** 兼容旧调用（原 core.php type_urls 下沉）：按配置列表出链接（不再被 build 使用）。 */
    public static function typeUrls($cid, $conf, $areaarray, $yeararray, $langarray, $req_area, $req_lang, $req_year)
    {
        $route_type = $conf['route']['type'];
        $out = array();
        foreach (array('area' => $areaarray, 'year' => $yeararray, 'lang' => $langarray) as $type => $arr) {
            foreach (self::cleanList($arr) as $val) {
                $p = array('area' => $req_area, 'year' => $req_year, 'lang' => $req_lang);
                $p[$type] = $val;
                $out[$type][] = array('name' => $val, 'url' => self::url($route_type, $cid, $p['area'], $p['year'], $p['lang'], ''));
            }
        }
        return $out;
    }

    private static function cleanList($arr): array
    {
        $out = array();
        foreach ((array)$arr as $v) {
            $v = htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8', false);
            if ('' === $v || in_array($v, $out, TRUE)) continue;
            $out[] = $v;
        }
        return $out;
    }

    /**
     * 统一 URL 构造：空 sort 省略第 5 段（兼容旧 4 段链接）；page>1 追加 -page；page='{page}' 出模板。
     * 「-」和「_」是路由与筛选条件的分隔符，rawurlencode() 不会编码它们，值里带这两个字符（zh-CN、en_US）时要另外编码；
     * 拆解时 seg() 的 rawurldecode() 会还原。
     */
    public static function url($route_type, $cid, $area, $year, $lang, $sort, $page = 1)
    {
        $enc = static function ($v): string {
            return strtr(rawurlencode(html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8')), array('-' => '%2D', '_' => '%5F'));
        };
        $seg = intval($cid) . '_' . $enc($area) . '_' . $enc($year) . '_' . $enc($lang);
        if ((string)$sort !== '') $seg .= '_' . $enc($sort);
        if ($page === '{page}') return url($route_type . '-' . $seg . '-{page}', '', FALSE);
        $page = intval($page);
        return url($route_type . '-' . $seg . ($page > 1 ? '-' . $page : ''), '', FALSE);
    }

    /** 原始值 → 归一名列表（多值拆分 + 同义词；港台同时归香港/台湾）。 */
    private static function canonList($field, $raw)
    {
        $out = array();
        foreach (preg_split('#\s*[,，/、|]\s*#u', trim((string)$raw)) as $part) {
            $part = htmlspecialchars($part, ENT_QUOTES, 'UTF-8', false);
            if ($part === '' || $part === '0' || $part === '暂无' || $part === '未知') continue;
            $hit = FALSE;
            foreach (self::SYN[$field] ?? array() as $name => $list) {
                if (in_array($part, $list, TRUE)) { $out[$name] = 1; $hit = TRUE; }
            }
            $hit || $out[$part] = 1;
        }
        return array_keys($out);
    }

    /** 统计缓存版本键：分类缓存清理 / 视频导入 / 删除 / 回收站还原时调用，下次查询即重算（支持同进程多次失效）。 */
    public static function bumpFacets(): void
    {
        self::$facetMemo = array();
        if (!function_exists('cache_shared_set')) return;
        ++self::$bumpSeq;
        cache_shared_set('nn_type_facet_ver', sprintf('%.6f_%d', microtime(TRUE), self::$bumpSeq), 0);
    }

    /**
     * 栏目树内三字段原始值分布：['area'=>[raw=>n],'year'=>..,'lang'=>..,'rows'=>[[area,lang,year,n],...]]。
     * 单次 GROUP BY(area,lang,year) 贴合 idx_filter 顺序（实测比 3 次扫快 5.2x）。
     * rows 保留三字段的组合条数，筛选页的结果总数直接由它求和（见 countFromFacets），不再每次 COUNT(*)。
     */
    private static function rawFacets(array $cids)
    {
        $cids = array_values(array_filter(array_map('intval', $cids)));
        sort($cids);
        $ver = function_exists('cache_shared_get') ? strval(cache_shared_get('nn_type_facet_ver')) : '';
        $vis = \App\Service\Content\ContentVisibilityService::fingerprint();
        $key = 'nn_type_facets_' . md5(implode(',', $cids) . '|' . $ver . '|' . $vis);
        if (isset(self::$facetMemo[$key])) return self::$facetMemo[$key];
        $emptyOut = array('area' => array(), 'year' => array(), 'lang' => array(), 'rows' => array());
        if (empty($cids)) return self::$facetMemo[$key] = $emptyOut;
        $loader = static function () use ($cids, $emptyOut): array {
            $out = $emptyOut;
            $db = $_SERVER['db'];
            $tb = $db->qi((isset($db->tablepre) ? $db->tablepre : 'nncms_') . 'vod');
            $cols = $db->qi('area') . ', ' . $db->qi('lang') . ', ' . $db->qi('year');
            $cond = ' WHERE cid IN (' . implode(',', $cids) . ') AND ' . \App\Service\Content\ContentVisibilityService::videoStatusSql($db->qi('status'));
            foreach ((array)$db->sql_find("SELECT $cols, COUNT(*) AS n FROM $tb$cond GROUP BY $cols") as $r) {
                $n = intval($r['n']);
                $a = (string)$r['area'];
                $l = (string)$r['lang'];
                $y = (string)$r['year'];
                $out['rows'][] = array($a, $l, $y, $n);
                $out['area'][$a] = ($out['area'][$a] ?? 0) + $n;
                $out['lang'][$l] = ($out['lang'][$l] ?? 0) + $n;
                $out['year'][$y] = ($out['year'][$y] ?? 0) + $n;
            }
            return $out;
        };
        if (function_exists('cache_remember')) {
            $c = cache_remember($key, self::FACET_TTL, $loader);
        } else {
            $c = function_exists('cache_get') ? cache_get($key) : NULL;
            if (!is_array($c) || !isset($c['lang'])) {
                $c = $loader();
                function_exists('cache_set') && cache_set($key, $c, self::FACET_TTL);
            }
        }
        if (!is_array($c) || !isset($c['lang'])) {
            $c = $loader();
            function_exists('cache_set') && cache_set($key, $c, self::FACET_TTL);
        }
        return self::$facetMemo[$key] = $c;
    }

    /**
     * 由 rawFacets 的组合条数求筛选结果总数，与 `COUNT(*) WHERE cid IN 本栏目树 AND 状态可见 AND area/lang/year IN (原始值)` 口径一致。
     * 31.5 万部实测：地区筛选的 COUNT(*) 要 1.4 秒（status 不在任何索引里，只能逐行回表），求和不查库。
     * 统计缓存与列表同样在导入/删除/还原时经 bumpFacets 失效，最长滞后 FACET_TTL。
     * @param array $raw rawFacets 结果（旧缓存没有 rows 时返回 NULL，调用方回退 COUNT）
     * @param array $where 列表查询条件（只看 area/lang/year 三个 IN 列表）
     * @return int|null
     */
    private static function countFromFacets(array $raw, array $where)
    {
        if (!isset($raw['rows']) || !is_array($raw['rows'])) return NULL;
        $sets = array();
        foreach (array('area' => 0, 'lang' => 1, 'year' => 2) as $f => $i) {
            if (isset($where[$f])) $sets[$i] = array_flip(array_map('strval', (array)$where[$f]));
        }
        $n = 0;
        foreach ($raw['rows'] as $r) {
            foreach ($sets as $i => $set) {
                if (!isset($set[(string)$r[$i]])) continue 2;
            }
            $n += intval($r[3]);
        }
        return $n;
    }

    /** 归一名 => 条数（多值记录对每个归一名各计一次）。 */
    private static function canonCounts($field, array $raw)
    {
        $out = array();
        foreach ($raw as $v => $n) {
            if ($field === 'year') {
                if (preg_match('/^(19|20)\d\d$/', trim((string)$v))) $out[trim((string)$v)] = ($out[trim((string)$v)] ?? 0) + $n;
                continue;
            }
            foreach (self::canonList($field, $v) as $name) $out[$name] = ($out[$name] ?? 0) + $n;
        }
        return $out;
    }

    /** 选中值 → 命中的原始值 IN 列表（空数组 = 无匹配）。 */
    private static function matchRaw($field, $sel, array $raw)
    {
        $hit = array();
        foreach ($raw as $v => $n) {
            $v = (string)$v;
            if ($field === 'year') {
                $y = trim($v);
                if (!preg_match('/^(19|20)\d\d$/', $y)) continue;
                if ($sel[0] === '~' ? intval($y) <= intval(substr($sel, 1)) : $y === $sel) $hit[] = $v;
                continue;
            }
            if ($v === $sel || in_array($sel, self::canonList($field, $v), TRUE)) $hit[] = $v;
        }
        return $hit;
    }

    /** 默认频道 cid（影片最多的频道（?types.html 无 cid 时的默认）。 */
    public static function defaultCid(array $catelist)
    {
        $db = $_SERVER['db'];
        $ver = function_exists('cache_shared_get') ? strval(cache_shared_get('nn_type_facet_ver')) : '';
        $key = 'nn_type_cidnum_' . md5($ver);
        $cntLoader = static function () use ($db): array {
            $rows = array();
            $tb = $db->qi((isset($db->tablepre) ? $db->tablepre : 'nncms_') . 'vod');
            foreach ((array)$db->sql_find("SELECT cid, COUNT(*) AS n FROM $tb WHERE " . \App\Service\Content\ContentVisibilityService::videoStatusSql($db->qi('status')) . " GROUP BY cid") as $r) {
                $rows[intval($r['cid'])] = intval($r['n']);
            }
            return $rows;
        };
        // 每个前台页面的底部导航「片库」链接都会走到这里。统计缓存随每次采集入库/删除失效，
        // 失效后第一个访客要等一次全表 GROUP BY（31.5 万部实测 3.7～7 秒，并发时多个请求同时扫）。
        // 只是挑影片最多的频道，分类表维护的 videos 计数足够（$catelist 自带，零查询）；
        // 计数全为 0（从未维护计数的旧库）时才退回实时统计。
        $cnt = array();
        foreach ($catelist as $v) {
            $cnt[intval($v['cid'] ?? 0)] = intval($v['videos'] ?? 0);
        }
        if (!array_filter($cnt)) {
            if (function_exists('cache_remember')) {
                $cnt = cache_remember($key, self::FACET_TTL, $cntLoader);
            } else {
                $cnt = function_exists('cache_get') ? cache_get($key) : NULL;
            }
            if (!is_array($cnt)) {
                $cnt = $cntLoader();
                function_exists('cache_set') && cache_set($key, $cnt, self::FACET_TTL);
            }
        }
        // 仅在模型为视频（model===0）且当前用户组可读的分类中选取默认片库频道
        $visible = \App\Service\Content\ContentVisibilityService::categoryIds();
        $visibleMap = array_fill_keys(array_map('intval', $visible), true);
        $first = 0; $best = 0; $bestN = 0; $anyVod = 0;
        foreach ($catelist as $v) {
            if (intval($v['model'] ?? 0) !== 0) continue;
            $c = intval($v['cid']);
            if (!isset($visibleMap[$c])) continue;
            $anyVod || $anyVod = $c;
            if (intval($v['category'] ?? 0) != 1) continue;
            $first || $first = $c;
            $n = $cnt[$c] ?? 0;
            foreach ($catelist as $s) {
                $sc = intval($s['cid'] ?? 0);
                if (intval($s['cup'] ?? 0) == $c && intval($s['model'] ?? 0) === 0 && isset($visibleMap[$sc])) {
                    $n += $cnt[$sc] ?? 0;
                }
            }
            if ($n > $bestN) { $best = $c; $bestN = $n; }
        }
        return $best ?: ($first ?: $anyVod);
    }

    /** 路由段解码 + 收尾转义（XSS F-01 口径：解码后 htmlspecialchars 是最后一步）。 */
    private static function seg($v)
    {
        $v = (string)$v;
        if ($v !== '' && FALSE !== strpos($v, '%')) {
            $d = rawurldecode($v);
            $v = $d !== $v ? $d : xn_urldecode($v);
        }
        return htmlspecialchars(trim($v), ENT_QUOTES, 'UTF-8', false);
    }

    /**
     * 拆解路由段 {cid}_{area}_{year}_{lang}[_{sort}]：第 5 段以后的内容忽略，各段解码并转义。
     * route/type.php 用同一结果拼整页缓存键，所以这里返回的就是 build() 会用到的全部筛选输入。
     * @return array [cid, area, year, lang, sort]；没有栏目段时 cid 取 $fallbackCid（可能为 0，由 build() 选默认栏目）
     */
    public static function parseFilter($type, $fallbackCid = 0): array
    {
        $parts = array_pad('' !== (string)$type ? explode('_', (string)$type) : array(), 5, '');
        return array(intval($parts[0]) ?: intval($fallbackCid), self::seg($parts[1]), self::seg($parts[2]), self::seg($parts[3]), self::seg($parts[4]));
    }

    /**
     * 筛选页数据装配。返回模板变量（extract）；另含 not_found / redirect 两个控制键。
     * @return array
     */
    public static function build($type, $page, $fallbackCid, $conf, $catelist, $areaarray, $yeararray, $langarray)
    {
        $rt = $conf['route']['type'];
        list($cid, $req_area, $req_year, $req_lang, $req_sort) = self::parseFilter($type, $fallbackCid);
        $cid || $cid = self::defaultCid($catelist);
        $page = max(1, intval($page));
        $base = array('cid' => $cid, 'not_found' => 0, 'forbidden' => 0, 'redirect' => '');

        $cate = ($cid && isset($catelist[$cid])) ? \App\Service\Content\CateService::read($cid) : array();
        if (empty($cate)) { $base['not_found'] = 1; return $base; }
        $visibleCids = \App\Service\Content\ContentVisibilityService::categoryIds();
        if (!in_array(intval($cid), $visibleCids, TRUE)) {
            $base['forbidden'] = 1;
            return $base;
        }

        // 频道 = 自身 + 直属子栏目；子栏目 = 自身
        $parent = intval($cate['cup'] ?? 0) ?: $cid;
        $cids = array($cid);
        if (intval($cate['category'] ?? 0) == 1) {
            foreach ($catelist as $v) intval($v['cup'] ?? 0) == $cid && $cids[] = intval($v['cid']);
        }
        $cids = array_values(array_unique(array_filter($cids)));
        // 与当前用户组可读分类求交集，禁止通过筛选面统计或结果泄漏受限分类影片
        $cids = array_values(array_intersect($cids, $visibleCids));

        // ---- 参数校验（非法 ⇒ 404，避免无限组合被收录） ----
        $raw = self::rawFacets($cids);
        $cnt = array('area' => self::canonCounts('area', $raw['area']), 'year' => self::canonCounts('year', $raw['year']), 'lang' => self::canonCounts('lang', $raw['lang']));
        $okVal = function ($f, $v) use ($cnt, $areaarray, $langarray, $visibleCids) {
            if ($v === '') return TRUE;
            if ($f === 'year') return (bool)preg_match('/^~?(19|20)\d\d$/', $v);
            $conf_list = $f === 'area' ? self::cleanList($areaarray) : self::cleanList($langarray);
            if (isset($cnt[$f][$v]) || in_array($v, $conf_list, TRUE) || isset(self::SYN[$f][$v])) return TRUE;
            // 带着筛选条件切换栏目时，本栏目可能没有这个值；全站存在即合法，显示「没有符合条件的影片」而不是 404
            return isset(self::canonCounts($f, self::rawFacets($visibleCids)[$f])[$v]);
        };
        if (!$okVal('area', $req_area) || !$okVal('year', $req_year) || !$okVal('lang', $req_lang) || !isset(self::SORTS[$req_sort])) {
            $base['not_found'] = 1;
            return $base;
        }

        // ---- 查询条件：选中值展开为原始值 IN 列表（同义 + 多值 + 年份区间），仍走等值索引 ----
        $empty = empty($cids);
        $where = $empty ? array() : array('cid' => count($cids) > 1 ? $cids : $cids[0], 'status' => \App\Service\Content\ContentVisibilityService::videoStatuses());
        foreach (array('area' => $req_area, 'year' => $req_year, 'lang' => $req_lang) as $f => $v) {
            if ($v === '') continue;
            $m = self::matchRaw($f, $v, $raw[$f]);
            $m ? $where[$f] = $m : $empty = TRUE;
        }
        $pagesize = max(1, intval($conf['pagesize'] ?? 20));
        $listsize = max(1, intval($conf['listsize'] ?? 100));
        $num = $empty ? 0 : (self::countFromFacets($raw, $where) ?? intval(\App\Service\Content\VideoService::count($where)));
        $totalpage = min($listsize, max(1, (int)ceil($num / $pagesize)));
        if ($page > $totalpage) {
            $base['totalpage'] = $totalpage;
            $base['redirect'] = self::url($rt, $cid, $req_area, $req_year, $req_lang, $req_sort, $totalpage);
            return $base;
        }
        $videolist = array();
        if ($num > 0) {
            global $gid;
            $order = array(self::SORTS[$req_sort][1] => -1);
            $order['vid'] = -1;
            $vodRepo = \App\Repository\RepositoryFactory::vod();
            $lightCols = \App\Service\Content\VideoService::findColsLight();
            $sortCol = self::SORTS[$req_sort][1];
            $offset = ($page - 1) * $pagesize;
            // 多个栏目按热度排序：`cid IN (...) ORDER BY views` 用不上 (cid, views) 索引，只能全表扫描再排序
            // （31.5 万部实测 0.55~1 秒）。改为每个栏目各取前「偏移 + 一页」条（走 cid_views 索引，单栏目 1~11 毫秒）
            // 再合并排序；栏目太多或翻得太深时仍用原查询。
            $mergeSort = $sortCol !== 'vid' && is_array($where['cid']) && count($where['cid']) <= 30 && $offset + $pagesize <= 2000;
            if ($mergeSort) {
                $cand = array();
                foreach ($where['cid'] as $oneCid) {
                    $w = $where;
                    $w['cid'] = $oneCid;
                    foreach ((array)$vodRepo->find($w, $order, 1, $offset + $pagesize, '', array('vid', $sortCol)) as $r) {
                        $cand[] = array(intval($r['vid']), intval($r[$sortCol] ?? 0));
                    }
                }
                usort($cand, static function ($a, $b) { return $b[1] <=> $a[1] ?: $b[0] <=> $a[0]; });
                $vids = array_column(array_slice($cand, $offset, $pagesize), 0);
                if ($vids) {
                    $fetched = $vodRepo->find(array('vid' => $vids), array(), 1, count($vids), 'vid', $lightCols);
                    foreach ($vids as $_vid) {
                        if (isset($fetched[$_vid])) $videolist[$_vid] = $fetched[$_vid];
                    }
                }
            } elseif ($page > 1) {
                // 延迟回表（两阶段 ID 查）：先在窄索引上跳过深分页偏移，再按主键批量回表 20 行（实测提速 5x~7x）
                $idRows = $vodRepo->find($where, $order, $page, $pagesize, '', array('vid'));
                $vids = array_values(array_filter(array_map('intval', array_column((array)$idRows, 'vid'))));
                if ($vids) {
                    $fetched = $vodRepo->find(array('vid' => $vids), array(), 1, count($vids), 'vid', $lightCols);
                    foreach ($vids as $_vid) {
                        if (isset($fetched[$_vid])) $videolist[$_vid] = $fetched[$_vid];
                    }
                }
            } else {
                $videolist = $vodRepo->find($where, $order, $page, $pagesize, 'vid', $lightCols);
            }
            foreach ($videolist as &$video) \App\Service\Content\VideoService::format($video, TRUE);
            unset($video);
            \App\Service\Content\VideoService::listAccessFilter($videolist, $gid);
        }

        // ---- 选项行 ----
        $u = function ($a, $y, $l, $s = NULL, $c = NULL) use ($rt, $cid, $req_sort) {
            return self::url($rt, $c === NULL ? $cid : $c, $a, $y, $l, $s === NULL ? $req_sort : $s);
        };
        $type_urls = array('cate' => array(), 'area' => array(), 'year' => array(), 'lang' => array(), 'sort' => array());
        $type_more = array('area' => array(), 'lang' => array());
        $visibleMap = array_flip($visibleCids);
        foreach ($catelist as $v) {
            $vcid = intval($v['cid'] ?? 0);
            if (!isset($visibleMap[$vcid])) continue;
            if (intval($v['cup'] ?? 0) != $parent || intval($v['category'] ?? 0) != 0 || empty($v['name'])) continue;
            $type_urls['cate'][] = array('id' => strval($vcid), 'name' => $v['name'], 'url' => $u($req_area, $req_year, $req_lang, NULL, $vcid));
        }
        usort($type_urls['cate'], function ($a, $b) { return intval($a['id']) <=> intval($b['id']); });

        foreach (array('area' => self::cleanList($areaarray), 'lang' => self::cleanList($langarray)) as $f => $conf_list) {
            $sel = $f === 'area' ? $req_area : $req_lang;
            $opts = array();
            foreach ($cnt[$f] as $name => $n) {
                $name = (string)$name;
                if ($name === '其它' || $name === '其他') continue;
                if ($n >= self::AUTO_MIN || (in_array($name, $conf_list, TRUE) && $n > 0) || $name === $sel) $opts[$name] = $n;
            }
            $sel !== '' && !isset($opts[$sel]) && $opts[$sel] = 0;
            arsort($opts);
            $i = 0;
            foreach ($opts as $name => $n) {
                $p = array('area' => $req_area, 'year' => $req_year, 'lang' => $req_lang);
                $p[$f] = $name;
                $item = array('name' => htmlspecialchars($name, ENT_QUOTES, 'UTF-8', false), 'num' => $n, 'url' => $u($p['area'], $p['year'], $p['lang']));
                if (++$i <= self::OPT_SHOW || $name === $sel) $type_urls[$f][] = $item; else $type_more[$f][] = $item;
            }
            if (in_array('其它', $conf_list, TRUE) && (($cnt[$f]['其它'] ?? 0) > 0 || $sel === '其它')) {
                $p = array('area' => $req_area, 'year' => $req_year, 'lang' => $req_lang);
                $p[$f] = '其它';
                $type_urls[$f][] = array('name' => '其它', 'num' => $cnt[$f]['其它'] ?? 0, 'url' => $u($p['area'], $p['year'], $p['lang']));
            }
        }

        $years = $cnt['year'];
        krsort($years, SORT_NUMERIC);
        $yk = array_keys($years);
        $shown = array_slice($yk, 0, self::YEAR_SHOW);
        foreach ($shown as $y) $type_urls['year'][] = array('name' => strval($y), 'url' => $u($req_area, strval($y), $req_lang));
        if ($req_year !== '' && $req_year[0] !== '~' && !in_array($req_year, array_map('strval', $shown), TRUE)) {
            $type_urls['year'][] = array('name' => $req_year, 'url' => $u($req_area, $req_year, $req_lang));
        }
        if (count($yk) > self::YEAR_SHOW) {
            $tok = '~' . (intval(end($shown)) - 1);
            $type_urls['year'][] = array('name' => '更早', 'url' => $u($req_area, $tok, $req_lang), 'token' => $tok);
            $type_urls['year_early'] = $tok;
        }
        $year_early = $type_urls['year_early'] ?? '';
        unset($type_urls['year_early']);
        // 「更早」高亮：当前值是任意 YYYY- 区间
        $year_is_range = ($req_year !== '' && $req_year[0] === '~') ? 1 : 0;

        foreach ($type_urls['year'] as &$yv) {
            $yv['on'] = (isset($yv['token']) ? $year_is_range : ($req_year === $yv['name'])) ? 1 : 0;
        }
        unset($yv);
        foreach (self::SORTS as $k => $v) $type_urls['sort'][] = array('key' => $k, 'name' => $v[0], 'url' => $u($req_area, $req_year, $req_lang, $k));

        $type_reset = array(
            'cate' => $u($req_area, $req_year, $req_lang, NULL, $parent),
            'area' => $u('', $req_year, $req_lang),
            'year' => $u($req_area, '', $req_lang),
            'lang' => $u($req_area, $req_year, ''),
            'all' => self::url($rt, $cid, '', '', '', ''),
        );
        $chips = array();
        $req_area !== '' && $chips[] = array('name' => $req_area, 'url' => $type_reset['area']);
        $req_year !== '' && $chips[] = array('name' => $year_is_range ? (substr($req_year, 1) . '年及以前') : $req_year, 'url' => $type_reset['year']);
        $req_lang !== '' && $chips[] = array('name' => $req_lang, 'url' => $type_reset['lang']);
        $req_sort !== '' && $chips[] = array('name' => self::SORTS[$req_sort][0], 'url' => $u($req_area, $req_year, $req_lang, ''));

        // ---- SEO：≥2 条件 / 排序 / 翻页 ⇒ noindex,follow；canonical 指向栏目首页或单条件页 ----
        $ncond = ($req_area !== '') + ($req_year !== '') + ($req_lang !== '');
        $noindex = ($ncond >= 2 || $req_sort !== '' || $page > 1 || $num == 0) ? 1 : 0;
        $canonical = $ncond == 1 ? self::url($rt, $cid, $req_area, $req_year, $req_lang, '') : $type_reset['all'];

        $page_url = self::url($rt, $cid, $req_area, $req_year, $req_lang, $req_sort, '{page}');
        // 分页只列到 $totalpage：$num 是真实结果数，超过 listsize 上限的页码点开只会被 302 回末页
        $index_page = $num > $pagesize ? index_page($page_url, min($num, $totalpage * $pagesize), $page, $pagesize) : '';
        // 第 1 页链接去掉 -1 后缀，与 canonical/无页码 URL 统一（避免重复页）
        $index_page && $index_page = str_replace('"' . str_replace('{page}', '1', $page_url) . '"', '"' . self::url($rt, $cid, $req_area, $req_year, $req_lang, $req_sort, 1) . '"', $index_page);

        return array(
            'cid' => $cid, 'cate' => $cate, 'not_found' => 0, 'redirect' => '',
            'req_area' => $req_area, 'req_year' => $req_year, 'req_lang' => $req_lang, 'req_sort' => $req_sort,
            'type_urls' => $type_urls, 'type_more' => $type_more, 'type_reset' => $type_reset, 'type_parent' => $parent,
            'year_is_range' => $year_is_range, 'year_early' => $year_early,
            'chips' => $chips, 'chip_n' => count($chips), 'filter_noindex' => $noindex, 'filter_canonical' => $canonical,
            'sonlist' => array(), 'num' => $num, 'page' => $page, 'pagesize' => $pagesize, 'totalpage' => $totalpage,
            'page_url' => $page_url, 'videolist' => $videolist, 'index_page' => $index_page, 'adlist' => AdService::forArea('list'),
        );
    }
}