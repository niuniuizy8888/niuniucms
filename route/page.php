<?php
!defined('DEBUG') and exit('Access Denied.');

// 单页路由（审查修复轮 A4）：category=2 的栏目按 seo_des 匹配渲染独立内容页，
// 替代此前「page- 落首页」的 index 兼容分支。整页缓存 1800s（仅 DEBUG=0）。
// hook route_page_start.php
$slug = trim((string)param(1, ''));
// 旧链接里的标识没有编码，「-」会被路由当成分隔符拆成几段（?page-about-us.html、/page/about/us.html），这里按顺序接回去
for ($_i = 2; '' !== $slug && $_i < 64; $_i++) {
    $_seg = trim((string)param($_i, ''));
    if ('' === $_seg) break;
    $slug .= '-' . $_seg;
}
$pageCate = null;
if ('' !== $slug) {
    $_plain = static fn(string $s): string => html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $_slugRaw = $_plain(rawurldecode($slug));
    $_slugDecoded = $_plain(xn_urldecode(rawurldecode($slug)));
    foreach ((array)$catelist as $_c) {
        if (2 !== intval($_c['category'] ?? 0)) continue;
        $stored = trim((string)($_c['seo_des'] ?? ''));
        if ('' === $stored) continue;
        // 站内现在生成的链接（CateService::format）最准，命中就用它。标识两边直接比编码结果，不解码再比：
        // xn_urlencode() 会把空格编成「+」的编码，解不回空格
        if (xn_urlencode($stored) === $slug) {
            $pageCate = $_c;
            break;
        }
        // 旧链接：标识原样写在地址里，或经过 urlencode / xn_urlencode，或库里存的就是编码后的形态
        if (null === $pageCate && ($stored === $slug || $_plain($stored) === $_slugRaw || $_plain($stored) === $_slugDecoded
            || $_plain(xn_urldecode(rawurldecode($stored))) === $_slugDecoded)) {
            $pageCate = $_c;
        }
    }
}
if (null === $pageCate) {
    http_response_code(404);
    include _include(APP_PATH . '404.html');
    exit;
}

// 阅读权限先于缓存和正文读取，旧页面也不能绕过撤权。
if (!\App\Service\Content\CateService::accessUser(intval($pageCate['cid']), intval($gid), 'allowread')) {
    http_response_code(403);
    if ($json) message(-1, lang('forbidden'));
    $header['title'] = '无权限';
    \App\Service\Front\SeoService::apply(array('seo_title' => '无权限 - ' . $conf['sitename']));
    $msg = $message = '您无权访问此内容，请登录或升级会员';
    include _file(view_load('message'));
    return;
}

// 整页缓存键（复核修正）：与 art/vod/play 同口径带 uid/gid/json/rewrite——
// 少了 uid/gid 会把「管理员视角」的整页（public/head.html 的 intoadmin 块含后台入口名与登出令牌）
// 写进全站共享缓存并回放给游客；少了 json 会让 HTML 与 JSON 分支互相串键。
// 用栏目 ID 而不是地址里的标识：同一页有新旧几种写法，都只占一份缓存
$cacheKey = "page_single_" . md5(intval($pageCate['cid']) . '_u' . intval($uid) . '_g' . intval($gid) . '_r' . ($conf['url_rewrite_on'] ?? 0) . '_j' . ($json ? 1 : 0));
$cacheKey .= '_access' . \App\Service\Content\ContentVisibilityService::fingerprint();
if (page_cache_start($cacheKey)) return;

// ⚠ 正文按需补读：全局 $catelist 是列表口径（不含 content 大列，见 CateService::findFmt），
//   单页需要正文 ⇒ 用 cate_read($cid, TRUE) 取全行；取不到（并发删除等）则回落到列表行，
//   模板对空 content 显示「暂无内容」（seo_des 是 URL 标识，不能当正文显示）。
$cate = $pageCate;
$full = cate_read(intval($pageCate['cid']), TRUE);
if (is_array($full) && !empty($full)) {
    $cate = $full + $cate;   // 全行优先（含 content），列表行补齐 format 前的缺键
}
\App\Service\Content\CateService::format($cate);   // 补 create_date_fmt 等展示字段
// 正文在模板里原样输出，这里再净化一次（与 vod.php / play.php 同口径），存量数据也不能带脚本出去
$cate['content'] = xn_html_safe((string)($cate['content'] ?? ''));
// 单页 SEO：栏目自身 seo_title/key（入库侧已转义；apply 无变量替换时原样透出）。
// 单页的 seo_des 存的是 URL 标识（如 about），不能当描述；描述取正文摘要，正文为空时用栏目名
$pageDes = content_summary((string)($cate['content'] ?? ''));
\App\Service\Front\SeoService::apply(array(
    'seo_title' => !empty($cate['seo_title']) ? $cate['seo_title'] : $cate['name'],
    'seo_key' => $cate['seo_key'] ?? '',
    'seo_des' => '' !== $pageDes ? $pageDes : $cate['name'],
), array(), array(
    'url' => \App\Service\Front\SeoService::canonicalUrl(!empty($cate['url']) ? (string)$cate['url'] : url('page-' . xn_urlencode((string)($cate['seo_des'] ?? '')))),
    'robots' => 'index,follow',
));
$adlist = \App\Service\Front\AdService::forArea('page'); // 单页没有专属位置，只有全站广告
if ($json) {
    $api_json['seo'] = $seo;
    $api_json['adlist'] = $adlist;
    $api_json['cate'] = $cate;
    $conf['api_on'] ? message(0, $api_json) : (http_response_code(403) and message(-1, lang('closed')));
} else {
    // 模板走编译管线：_file(view_load(...))（与 art.php/vod.php/play.php 同款）。
    // ⚠ 复核修正：原写法 `include _include(template('page.html'))` 调用了**不存在的 template()**
    //   函数（_include 又是 PHP 源编译管线、编译不了模板语法）⇒ 单页 HTML 主路径必然 fatal。
    include _file(view_load('page', intval($cate['cid'])));
}

// hook route_page_end.php
page_cache_end($cacheKey);
