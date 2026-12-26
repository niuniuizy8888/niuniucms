<?php
!defined('DEBUG') and exit('Access Denied.');

// hook route_index_start.php

$page = param(1, 1);
// 发布前检查修复（C-3）：深分页钳制（route/list.php 同款）
$page = max(1, intval($page));
// 超过上限的页码直接 404（不查库、不碰缓存）：钳到末页会让无数个页码都返回同一页内容
if ($page > max(1, intval($conf['listsize'] ?? 50))) {
    http_response_code(404);
    include _include(APP_PATH . '404.html');
    return;
}
// 页面级缓存 1800s（仅 DEBUG=0 线上模式启用）。键只由本页真正用到、且校验过的参数组成（同 vod.php / art.php）：
// 带进原始查询参数的话，/?keyword=1、/?p=99、/?63=x 每变一个值就绕过缓存，并多写一份整页
$cacheKey = "page_index_" . md5($route . '_p' . $page . '_u' . intval($uid) . '_g' . $gid . '_v' . \App\Service\Content\ContentVisibilityService::fingerprint() . '_r' . ($conf['url_rewrite_on'] ?? 0) . '_j' . ($json ? 1 : 0));
if (page_cache_start($cacheKey)) return;
extract(\App\Service\Front\IndexService::build($catelist, intval($cid_count), $conf, $page, $route));
if (!$found) {
    http_response_code(404);
    include _include(APP_PATH . '404.html');
    return;
}
$_SESSION['cid'] = $cid;
$indexCanonRel = intval($page) > 1 ? str_replace('{page}', (string)intval($page), (string)$page_url) : '/';
\App\Service\Front\SeoService::apply($conf['seo']['index'], [
    'sitename' => $conf['sitename'],
], [
    'url' => \App\Service\Front\SeoService::canonicalUrl($indexCanonRel),
    'robots' => intval($page) > 1 ? 'noindex,follow' : '',
]);
if ($json) {
    $api_json['seo'] = $seo;
    $api_json['num'] = $num;
    $api_json['page'] = $page;
    $api_json['pagesize'] = $pagesize;
    $api_json['page_url'] = $page_url;
    $api_json['linklist'] = $linklist;
    $api_json['videolist'] = $videolist;
    $api_json['adlist'] = $adlist;
    $conf['api_on'] ? message(0, $api_json) : (http_response_code(403) and message(-1, lang('closed')));
} else {
    include _file(view_load('index'));
}
// hook route_index_end.php
page_cache_end($cacheKey, 1800);
