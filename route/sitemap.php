<?php
!defined('DEBUG') and exit('Access Denied.');
$action = (string)param(1, '');
$sub = (string)param(2, '');
$sub2 = (string)param(3, '');
// 前导零分片（如 001 / art-01 / xml-01 / xml-art-01）或越界分片 → 404（防重复缓存键分裂，不进页缓存）
if (preg_match('/^0\d+$/', $action)
    || ('art' === $action && preg_match('/^0\d+$/', $sub))
    || ('xml' === $action && (preg_match('/^0\d+$/', $sub) || ('art' === $sub && preg_match('/^0\d+$/', $sub2))))
    // 不用计数就能判定的格式错误留在缓存之前，乱写的分片名不进页缓存查找、不占渲染锁
    || !('' === $action || 'list' === $action || ctype_digit($action)
        || ('art' === $action && ('' === $sub || ctype_digit($sub)))
        || ('xml' === $action && ('' === $sub || ctype_digit($sub) || ('art' === $sub && ctype_digit($sub2)))))) {
    http_response_code(404);
    header('Content-type: text/plain');
    exit;
}
if ('xml' === $action) {
    $canonicalShard = 'xml' . ('' === $sub ? '' : ('art' === $sub ? ('_art_' . intval($sub2)) : ('_' . intval($sub))));
} else {
    $canonicalShard = ('art' === $action) ? ('art_' . intval($sub)) : ('' === $action ? '0' : (ctype_digit($action) ? (string)intval($action) : $action));
}
$cacheKey = "page_sitemap_public_" . md5($canonicalShard . '_r' . ($conf['url_rewrite_on'] ?? 0)
    . '_access' . \App\Service\Content\SitemapVisibilityService::fingerprint());
if (page_cache_start($cacheKey, function () use ($action) { header('Content-type: ' . ('xml' === $action ? 'application/xml; charset=utf-8' : 'text/plain')); })) return;
// 越界判断要做一次全表 COUNT（31.5 万部约 0.3 秒）：放在缓存命中之后，有效分片命中缓存时不再计数；
// 越界请求返回 404 且不写缓存，随便编的页号写不进页缓存
if (\App\Service\Front\SitemapService::shardOutOfRange($action, $sub, $conf, $sub2)) {
    http_response_code(404);
    header('Content-type: text/plain');
    exit;
}

// hook route_sitemap_start.php

$data = \App\Service\Front\SitemapService::build($action, $conf);
header('Content-type: ' . $data['content_type']);
echo $data['body'];
// hook route_sitemap_end.php
page_cache_end($cacheKey, 1800);
