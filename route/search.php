<?php
!defined('DEBUG') and exit('Access Denied.');

// hook route_search_start.php

$action = param(1);
// 仅 search-hot 本身是热词接口；search-hot-1、search-hot-xxx 是搜索「hot」「hot-xxx」的结果页
if ($action == 'hot' && '' === (string)param(2, '') && '' === (string)param('keyword', '')) {
    $hot = \App\Service\Front\SearchService::hotPayload($conf);
    $payload = $hot['payload'];
    $ttl = $hot['ttl'];
    if ($json) {
        $api_json['items'] = array_value($payload, 'items', array());
        $api_json['list'] = array();
        if ($api_json['items'] && is_array($api_json['items'])) {
            foreach ($api_json['items'] as $it) {
                $api_json['list'][] = array_value($it, 'keyword', '');
            }
        }
        $api_json['ttl'] = $ttl;
        $conf['api_on'] ? message(0, $api_json) : (http_response_code(403) and message(-1, lang('closed')));
    } else {
        // 统一结构 + api_on 门控（此前裸 payload 且绕过门控；审计修复）
        if (!$conf['api_on']) {
            http_response_code(403);
            message(-1, lang('closed'));
        }
        $api_json['items'] = array_value($payload, 'items', array());
        $api_json['list'] = array();
        foreach ((array)$api_json['items'] as $it) {
            $api_json['list'][] = array_value($it, 'keyword', '');
        }
        $api_json['ttl'] = $ttl;
        header('Content-Type: application/json; charset=utf-8');
        echo xn_json_encode($api_json) ?: '{}';
    }
    exit;
}

if ($conf['search_on']!=1) {
    if ($json) {
        http_response_code(403);
        message(-1, '暂不支持搜索');
    }
    $keyword = \App\Service\Front\SearchService::resolveKeyword();
    \App\Service\Front\SeoService::apply($conf['seo']['searchs'], [
    'name' => $keyword.'搜索关闭',
    'num' => 0,
    'sitename' => $conf['sitename'],
]);
$msg='暂不支持搜索';
include _file(view_load('message'));
exit;
}
 
$keyword = \App\Service\Front\SearchService::resolveKeyword();
$searchPage = \App\Service\Front\SearchService::resolvePage();
// 路径末段按页码解析时的原文（search-EVA-01 的「01」）；?keyword=…&page=… 没有这一段，为空串
$pathPageSeg = \App\Service\Front\SearchService::pathPageSegment();
// 关键词是「0」而末段非空（search-0-1）时下面会改搜「0-1」，同样要过频控
if ($keyword || '' !== $pathPageSeg) {
    // 安全审查 U-3：搜索页缓存键只由「解析后的关键词 + 页码 + 路径末段原文 + 用户组 + 伪静态档位」构成（与 build() 实际输入一致），
    // 不再取原始 URI——随机追加参数/编码变体不再各占一键；长关键词（>30 字）与深分页（>10）不缓存，键空间有界。
    // 末段原文必须进键：search-26-7 可能显示「26-7」的结果，不能与 ?keyword=26&page=7 共用一份
    $kwLen = function_exists('mb_strlen') ? mb_strlen($keyword . $pathPageSeg, 'UTF-8') : strlen($keyword . $pathPageSeg);
    $searchCacheHit = false;
    if (!$json && DEBUG == 0 && $kwLen <= 30 && $searchPage <= 10) {
        $searchCacheKey = 'page_search_' . md5('kw:' . $keyword . '_p' . $searchPage . '_s' . $pathPageSeg . '_u' . intval($uid) . '_g' . $gid . '_v' . \App\Service\Content\ContentVisibilityService::fingerprint() . '_r' . ($conf['url_rewrite_on'] ?? 0));
        $searchCacheHit = page_cache_start($searchCacheKey);
        $search_cache_started = !$searchCacheHit;
    }
    // 未命中整页缓存的实时搜索施加单 IP（IPv6 按 /64）温和频控（30次/60s），防随机词全表 LIKE 扫库 DoS
    $searchThrottleIp = function_exists('ip_rate_bucket') ? ip_rate_bucket() : ip();
    if (!$searchCacheHit && class_exists('\App\Service\System\ThrottleService')
        && !\App\Service\System\ThrottleService::check('front_search', $searchThrottleIp, 30, 60)) {
        if (!empty($search_cache_started) && ob_get_level() > 0) {
            ob_end_clean();
            $search_cache_started = false;
        }
        http_response_code(429);
        if ($json) {
            message(-1, '搜索过于频繁，请稍后再试');
        }
        \App\Service\Front\SeoService::apply($conf['seo']['searchs'], [
            'name' => $keyword,
            'num' => 0,
            'sitename' => $conf['sitename'],
        ]);
        $msg = '搜索过于频繁，请稍后再试';
        include _file(view_load('message'));
        exit;
    }
    // 命中整页缓存的搜索不占频控额度，但热词照常计入（同 vod/art 命中缓存也补记浏览量），record() 自带单 IP 限速。
    // 这一页当初若改搜了整串，记的也是整串
    if ($searchCacheHit) {
        $_hit_kw = '' === $pathPageSeg ? null : cache_get(page_cache_vkey($searchCacheKey . '_kw'));
        \App\Service\Front\SearchService::recordKeyword(is_string($_hit_kw) && '' !== $_hit_kw ? $_hit_kw : $keyword);
        exit;
    }
}
$data = \App\Service\Front\SearchService::build($keyword, $conf, $searchPage);
// 末段的数字也可能属于关键词（26-27、T-800、EVA-01、2046-0）：前面的词没有结果、页码越界或末段带前导零时，
// 改搜整串的第 1 页；整串也没有结果就维持原来的解析
if ('' !== $keyword && '' !== $pathPageSeg
    && (0 === intval($data['num'] ?? 0) || !empty($data['redirect']) || str_starts_with($pathPageSeg, '0'))) {
    $_alt_kw = $keyword . '-' . $pathPageSeg;
    $_alt = \App\Service\Front\SearchService::build($_alt_kw, $conf, 1);
    if (!empty($_alt['num'])) {
        $keyword = $_alt_kw;
        $data = $_alt;
        // 供上面命中整页缓存时记热词；存得比页面久，页面还在时一定读得到。条件与 page_cache_end() 写缓存一致
        if (!empty($search_cache_started) && intval($uid) < 1 && page_cache_host_cacheable()) {
            cache_set(page_cache_vkey($searchCacheKey . '_kw'), $keyword, 600);
        }
    }
}
// 越界页 → 302：有结果回末页，没有结果回第 1 页
if (!empty($data['redirect']) && !$json) {
    http_location($data['redirect']);
}
// 热词在关键词确定之后才记：被 429 拦下的请求不写库，跳转的请求由跳转后的那一页记一次
if ($keyword) {
    \App\Service\Front\SearchService::recordKeyword($keyword);
}
extract($data);
$num = intval($num ?? 0);
$_SESSION['cid'] = 0;
\App\Service\Front\SeoService::apply($conf['seo']['searchs'], [
    'name' => $keyword,
    'num' => $num,
    'sitename' => $conf['sitename'],
], [
    'robots' => ($keyword && $num > 0) ? 'noindex,follow' : 'noindex,nofollow',
]);
if ($json) {
    $api_json['cid'] = 0;
    $api_json['seo'] = $seo;
    $api_json['keyword'] = $keyword;
    $api_json['keyword_decode'] = $keyword_decode;
    $api_json['search_type'] = $search_type;
    $api_json['count'] = $num;
    $api_json['videolist'] = $videolist;
    $api_json['adlist'] = $adlist;
    $conf['api_on'] ? message(0, $api_json) : (http_response_code(403) and message(-1, lang('closed')));
} else {
    include _file(view_load('search', $cid));
    if (!empty($search_cache_started)) {
        page_cache_end($searchCacheKey, 300);
    }
}
// hook route_search_end.php

