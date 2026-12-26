<?php
!defined('DEBUG') and exit('Access Denied.');

// hook route_type_start.php

$page = param(2, 1);
// 发布前检查修复（C-3）：深分页钳制（route/list.php 同款）
$page = max(1, intval($page));
// 上限以内的越界页由 TypeService 按真实总页数 302 到末页；超过上限的直接 404，不查库、不碰缓存（缺省 100 与 TypeService 一致）。
// JSON 接口照旧由 TypeService 返回空列表和 redirect，客户端据此知道已经翻完，这种请求也不进缓存
$pageAllowed = $page <= max(1, intval($conf['listsize'] ?? 100));
if (!$pageAllowed && !$json) {
    http_response_code(404);
    include _include(APP_PATH . '404.html');
    return;
}
$type = param(1, '', FALSE);
$fallbackCid = intval(param('cid', 0));
// 页面级缓存 1800s（仅 DEBUG=0 线上模式启用）。键取拆解后的筛选条件，与 build() 用的是同一份：
// 多余的段、同一取值的不同编码写法、无关的查询参数都不会生成新键
$cacheKey = "page_type_" . md5(serialize(\App\Service\Front\TypeService::parseFilter($type, $fallbackCid)) . '_p' . $page . '_u' . intval($uid) . '_g' . $gid . '_v' . \App\Service\Content\ContentVisibilityService::fingerprint() . '_r' . ($conf['url_rewrite_on'] ?? 0) . '_j' . ($json ? 1 : 0));
if ($pageAllowed && page_cache_start($cacheKey)) return;
$data = \App\Service\Front\TypeService::build($type, $page, $fallbackCid, $conf, $catelist, $areaarray, $yeararray, $langarray);


// hook route_type_data_after.php
// 非法 cid / 选项值 ⇒ 404（不写页缓存）；越界页 ⇒ 302 末页（search 同款）
if (!empty($data['forbidden'])) {
    http_response_code(403);
    if ($json) {
        message(-1, lang('forbidden'));
    }
    $header['title'] = '无权限';
    \App\Service\Front\SeoService::apply(array('seo_title' => '无权限 - ' . $conf['sitename']));
    $msg = $message = '您无权访问此栏目，请登录或升级会员';
    include _file(view_load('message'));
    return;
}
if (!empty($data['not_found'])) {
    http_response_code(404);
    include _include(APP_PATH . '404.html');
    return;
}
if (!empty($data['redirect'])) {
    if (!$json) {
        http_location($data['redirect']);
        return;
    }
    if ($conf['api_on']) {
        message(0, array(
            'cid' => intval($data['cid'] ?? 0),
            'page' => intval($page),
            'totalpage' => intval($data['totalpage'] ?? 1),
            'videolist' => array(),
            'redirect' => $data['redirect'],
        ));
    } else {
        http_response_code(403);
        message(-1, lang('closed'));
    }
    return;
}
extract($data);
$_SESSION['cid'] = $cid;
\App\Service\Front\SeoService::apply($conf['seo']['type'], [
    'name' => isset($cate['name']) ? $cate['name'] : '片库',
    'page' => $page,
    'area' => $req_area,
    'lang' => $req_lang,
    'year' => $req_year,
    'sitename' => $conf['sitename'],
], [
    'url' => \App\Service\Front\SeoService::canonicalUrl((string)$filter_canonical),
    'robots' => $filter_noindex ? 'noindex,follow' : '',
]);
if ($json) {
    $api_json['cid'] = $cid;
    $api_json['cate_name'] = isset($cate['name']) ? $cate['name'] : '片库';
    $api_json['cate_url'] = isset($cate['url']) ? $cate['url'] : '';
    $api_json['area'] = $req_area;
    $api_json['lang'] = $req_lang;
    $api_json['year'] = $req_year;
    $api_json['type_urls'] = $type_urls;
    $api_json['sonlist'] = $sonlist;
    $api_json['seo'] = $seo; 
    $api_json['num'] = $num;
    $api_json['page'] = $page;
    $api_json['pagesize'] = $pagesize; 
    $api_json['page_url'] = $page_url;
    $api_json['videolist'] = $videolist;
    $api_json['adlist'] = $adlist;
    $conf['api_on'] ? message(0, $api_json) : (http_response_code(403) and message(-1, lang('closed')));
} else {
    include _file(view_load('type', $cid));
}
// hook route_type_end.php
page_cache_end($cacheKey, 1800);
