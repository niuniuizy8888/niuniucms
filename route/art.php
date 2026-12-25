<?php
!defined('DEBUG') and exit('Access Denied.');


// hook route_art_start.php
$aid = intval(param(1, 0));
$alias_cid = $alias_cid ?? 0;
// 整页缓存 1800s（审查修复轮 D：内容页接入；仅 DEBUG=0，key 含 uid/gid 按人隔离——
// 会员专属内容的 403/404 早退分支不会走到 cache_end，无污染；内容版本令牌由
// page_cache_start 内部叠加，改内容/标签即失效）。
// ⚠ key 另含 alias_cid（复核修正）：别名 URL 与规范 URL 渲染的 `$seo['url']`（canonical/JSON-LD）
//   不同，两种形态必须各存一份；alias_cid 是有界整数（别名由后台维护）⇒ 不会像整条 URI 那样
//   被 ?keyword=… 之类白名单参数放大成无限键空间（VULN-M02「键材料必须有界」口径）。
$cacheKey = "page_art_" . md5($aid . '_u' . intval($uid) . '_g' . intval($gid) . '_a' . intval($alias_cid) . '_r' . ($conf['url_rewrite_on'] ?? 0) . '_j' . ($json ? 1 : 0));
$cacheKey .= '_access' . \App\Service\Content\ContentVisibilityService::fingerprint();
$cacheRow = art_read($aid);
// 权限检查先于缓存输出；拒绝时继续走下方原有的 403/404 分支，不开启缓存缓冲。
$cacheReadable = !empty($cacheRow) && \App\Service\Content\CateService::accessUser(intval($cacheRow['cid'] ?? 0), intval($gid), 'allowread');
if ($cacheReadable && page_cache_start($cacheKey)) {
    // ⚠ 命中缓存也要计数（复核修正）：浏览量/榜单是**业务数据**，若命中即 return，同一内容 1800s 内
    //   只记 1 次浏览，热榜与「浏览量」被系统性低估（属本批引入的行为回归）。这里用已带分布式缓存的
    //   单行读拿 cid（art_{id} 缓存命中时零查询），把 build() 里的两个计数副作用补齐后原样返回。
    \App\Service\Content\ArtService::incViews($aid);
    \App\Service\Content\ArtService::recordTopView($aid, intval($cacheRow['cid'] ?? 0));
    return;
}
$data = \App\Service\Front\ArtService::build($aid, intval($uid), intval($gid), $conf, $catelist, $cate_nav, intval($alias_cid));
if (!($data['found'] ?? false)) {
    if (($data['reason'] ?? '') === 'redirect') {
        http_location($data['url']);
        return;
    }
    if (($data['reason'] ?? '') === 'forbidden') {
        http_response_code(403);
        if ($json) {
            message(-1, lang('forbidden'));
        }
        $header['title'] = '无权限';
        \App\Service\Front\SeoService::apply(array('seo_title' => '无权限 - ' . $conf['sitename']));
        $msg = $message = '您无权访问此内容，请登录或升级会员';
        include _file(view_load('message'));
        return;
    }
    http_response_code(404);
    include _include(APP_PATH . '404.html');
    return;
}
extract($data);
// 正文在模板里原样输出，这里再净化一次：入库净化管不到的存量数据也不能带脚本出去（与 vod.php / play.php 同口径）
$art['content'] = \App\Service\Content\ArtService::safeContent((string)($art['content'] ?? ''));
\App\Service\Front\SeoService::apply(\App\Service\Front\SeoService::artConfig($conf['seo']['art'] ?? array()), [
    'name' => $art['name'],
    'des' => xn_html_safe(content_summary($art['content'])),
    'cate_name' => $cate['name'],
    'sitename' => $conf['sitename'],
], [
    'url' => \App\Service\Front\SeoService::canonicalUrl((string)($art['url'] ?? '')),
    'image' => ('' === trim((string)($art['pic'] ?? '')) ? '' : (strncasecmp((string)$art['pic'], 'http', 4) === 0 ? $art['pic'] : rtrim(http_url_path(), '/') . '/' . ltrim((string)$art['pic'], '/'))),
]);
$artLd = array(
    '@context' => 'https://schema.org',
    '@type' => 'Article',
    'headline' => html_entity_decode((string)($art['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
    'description' => html_entity_decode((string)($seo['d'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
    'image' => html_entity_decode((string)($art['pic'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
    'publisher' => array(
        '@type' => 'Organization',
        'name' => html_entity_decode((string)($nncms['site_name'] ?? $conf['sitename'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
    ),
);
if (!empty($cate['name'])) $artLd['articleSection'] = html_entity_decode((string)$cate['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
if (!empty($seo['url'])) $artLd['url'] = html_entity_decode((string)$seo['url'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
if (!empty($art['create_date'])) $artLd['datePublished'] = date('c', intval($art['create_date']));
$art_jsonld = json_encode($artLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
$_SESSION['cid'] = $cid;
if ($json) {
    $api_json['cid'] = $cid;
    $api_json['cate_name'] = $cate['name'];
    $api_json['cate_url'] = $cate['url'];
    $api_json['seo'] = $seo;
    $api_json['art'] = $art;
    $api_json['likelist'] = $likelist;
    $api_json['adlist'] = $adlist;
    $conf['api_on'] ? message(0, $api_json) : (http_response_code(403) and message(-1, lang('closed')));
} else {
    include _file(view_load('art', $cid));
}
// hook route_art_end.php

page_cache_end($cacheKey);

