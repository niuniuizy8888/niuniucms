<?php
!defined('DEBUG') and exit('Access Denied.');

// hook route_tag_start.php

$action = param(1);
$tagPage = max(1, intval(param(2, 1)));
// 超过上限的页码直接 404（不查库、不碰缓存），不再钳到末页重复输出
if ($tagPage > max(1, intval($conf['listsize'] ?? 50))) {
    http_response_code(404);
    include _include(APP_PATH . '404.html');
    return;
}
// 页面级缓存 1800s（仅 DEBUG=0 线上模式启用）。键只由校验过的参数组成，无关的查询参数不会生成新键（同 vod.php / art.php）
$cacheKey = "page_tag_" . md5(('list' === $action ? 'list' : intval(param(1, 0))) . '_p' . $tagPage . '_u' . intval($uid) . '_g' . $gid . '_r' . ($conf['url_rewrite_on'] ?? 0) . '_j' . ($json ? 1 : 0));
$cacheKey .= '_access' . \App\Service\Content\ContentVisibilityService::fingerprint();
if (page_cache_start($cacheKey)) return;
switch ($action) {
    case 'list':
        $data = \App\Service\Front\TagService::buildList($tagPage, $conf);
        if (!($data['found'] ?? false)) {
            http_response_code(404);
            include _include(APP_PATH . '404.html');
            return;
        }
        extract($data);
        $index_page = index_page($page_url, $num, $page, $pagesize);
        $_SESSION['cid'] = 0;
        $_SESSION['num'] = $num;
        $_SESSION['page'] = $page;
        $_SESSION['pagesize'] = $pagesize;
        $_SESSION['page_url'] = $page_url;
        // 第 1 页的规范地址不带页码（同 route_list_page()）
        $tagListCanon = intval($page) > 1 ? str_replace('{page}', (string)intval($page), (string)$page_url) : url($conf['route']['tag'] . '-list');
        \App\Service\Front\SeoService::apply($conf['seo']['tag_list'], [
            'page' => $page,
            'sitename' => $conf['sitename'],
        ], [
            'url' => \App\Service\Front\SeoService::canonicalUrl($tagListCanon),
            'robots' => intval($page) > 1 ? 'noindex,follow' : '',
        ]);
        if ($json) {
            $api_json['seo'] = $seo;
            $api_json['num'] = $num;
            $api_json['page'] = $page;
            $api_json['pagesize'] = $pagesize;
            $api_json['page_url'] = $page_url;
            $api_json['taglist'] = $taglist;
            $api_json['adlist'] = $adlist;
            $conf['api_on'] ? message(0, $api_json) : (http_response_code(403) and message(-1, lang('closed')));
        } else {
            include _file(view_load('tag_list'));
        }
        break;
    default:
        $data = \App\Service\Front\TagService::buildDetail(intval(param(1, 0)), $tagPage, $conf);
        if (!($data['found'] ?? false)) {
            http_response_code(404);
            include _include(APP_PATH . '404.html');
            return;
        }
        extract($data);
        $index_page = index_page($page_url, $num, $page, $pagesize);
        $_SESSION['cid'] = 0;
        // 第 1 页的规范地址就是标签自己的链接
        $tagDetailCanon = intval($page) <= 1 && !empty($tags['url']) ? (string)$tags['url'] : str_replace('{page}', (string)intval($page), (string)$page_url);
        \App\Service\Front\SeoService::apply($conf['seo']['tag'], [
            'name' => $tags['name'],
            'page' => $page,
            'sitename' => $conf['sitename'],
        ], [
            'url' => \App\Service\Front\SeoService::canonicalUrl($tagDetailCanon),
            'robots' => intval($page) > 1 ? 'noindex,follow' : '',
        ]);
        if ($json) {
            $api_json['tagid'] = $tagid;
            $api_json['tag_name'] = $tags['name'];
            $api_json['seo'] = $seo;
            $api_json['num'] = $num;
            $api_json['page'] = $page;
            $api_json['pagesize'] = $pagesize;
            $api_json['page_url'] = $page_url;
            $api_json['videolist'] = $videolist;
            $api_json['adlist'] = $adlist;
            $conf['api_on'] ? message(0, $api_json) : (http_response_code(403) and message(-1, lang('closed')));
        } else {
            include _file(view_load('tag', $cid));
        }
        break;
}
// hook route_tag_end.php
page_cache_end($cacheKey, 1800);
