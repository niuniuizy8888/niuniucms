<?php
!defined('DEBUG') and exit('Access Denied.');

// hook route_category_start.php

$cid = intval(param(1, 0));
$page = intval(param(2, 1));
// 上线前安全审计修复（VULN-M01）：深分页钳制——与 route/list.php 的
// `$page = min(max(1, $page), max(1, intval($conf['listsize'] ?? 50)))` 同口径（用符号锚点，勿写行号）。
// 本文件此前漏加（list/index/type/tag 均已加），`/cates-1-999999999` 会生成 OFFSET≈2×10^10
// 的超深分页并把结果缓存 1800s，未认证即可驱动深度索引扫描（资源耗尽）。
$page = max(1, $page);
// 超过上限的页码直接 404（不查库、不碰缓存）：钳到末页会让无数个页码都返回同一页内容
if ($page > max(1, intval($conf['listsize'] ?? 50))) {
    http_response_code(404);
    include _include(APP_PATH . '404.html');
    return;
}
$hit = param(3);
// 排行维度只认这四个值，其余按普通列表处理（与 CategoryService 同口径），不为乱填的值另存一份缓存
in_array($hit, array('hits', 'hits_day', 'hits_week', 'hits_month'), true) or $hit = '';
// 页面级缓存 1800s（仅 DEBUG=0 线上模式启用）。键只由校验过的参数组成，无关的查询参数不会生成新键（同 vod.php / art.php）
$cacheKey = "page_cate_" . md5($cid . '_p' . $page . '_h' . $hit . '_u' . intval($uid) . '_g' . $gid . '_v' . \App\Service\Content\ContentVisibilityService::fingerprint() . '_r' . ($conf['url_rewrite_on'] ?? 0) . '_j' . ($json ? 1 : 0));
if (page_cache_start($cacheKey)) return;
$data = \App\Service\Front\CategoryService::build($cid, $page, $hit, $conf, $catelist, $cate_nav, $route_cate);


// hook route_category_data_after.php
if (!($data['found'] ?? false)) {
    if (($data['reason'] ?? '') === 'redirect' && '' !== ($data['url'] ?? '')) {
        http_location($data['url']);
        return;
    }
    if (($data['reason'] ?? '') === 'data_malformation') {
        message(1, lang('data_malformation'));
    }
    if (($data['reason'] ?? '') === 'forbidden') {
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
    http_response_code(404);
    include _include(APP_PATH . '404.html');
    return;
}

route_list_page(
    $data['type'],
    $data['cid'],
    $data['cate'],
    $data['num'],
    $data['page'],
    $data['pagesize'],
    $data['page_url'],
    $data['items'],
    $conf,
    $data['extra']
);
// hook route_category_end.php
page_cache_end($cacheKey, 1800);
