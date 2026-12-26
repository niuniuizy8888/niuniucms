<?php
!defined('DEBUG') and exit('Access Denied.');

// hook route_play_start.php

$vid = intval(param(1, 0));
$play_from = intval(param(2));
$ep = intval(param(3));
$alias_cid = $alias_cid ?? 0;
// 整页缓存 1800s（审查修复轮 D：播放页接入；仅 DEBUG=0。key 含 uid/gid 按人隔离——匿名
// （uid=0/gid=0）共享同一份缓存；403/404 早退不落缓存；内容版本令牌自动失效；
// alias_cid 入键区分别名/规范 URL 的 canonical 输出）
$cacheKey = "page_play_" . md5($vid . '_' . $play_from . '_' . $ep . '_u' . intval($uid) . '_g' . intval($gid) . '_a' . intval($alias_cid) . '_r' . ($conf['url_rewrite_on'] ?? 0) . '_j' . ($json ? 1 : 0));
$cacheKey .= '_access' . \App\Service\Content\ContentVisibilityService::fingerprint();
$cacheRow = video_read($vid);
// 权限检查先于缓存输出；拒绝时继续走下方原有的 403/404 分支，不开启缓存缓冲。
$cacheReadable = !empty($cacheRow) && \App\Service\Content\ContentVisibilityService::videoVisible($cacheRow) && \App\Service\Content\CateService::accessUser(intval($cacheRow['cid'] ?? 0), intval($gid), 'allowread');
if ($cacheReadable && page_cache_start($cacheKey)) {
    // 同 vod.php：命中缓存也补记浏览量/榜单，避免播放页 1800s 内只计一次
    \App\Service\Content\VideoService::incViews($vid);
    \App\Service\Content\VideoService::recordTopView($vid, intval($cacheRow['cid'] ?? 0));
    return;
}
$data = \App\Service\Front\PlayService::build($vid, $play_from, $ep, intval($uid), intval($gid), $conf, $catelist, $cate_nav, intval($alias_cid));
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
        $msg = $message = '您无权观看此内容，请登录或升级会员';
        include _file(view_load('message'));
        return;
    }
    http_response_code(404);
    include _include(APP_PATH . '404.html');
    return;
}
extract($data);
$header['title'] = $video['name'];
$header['mobile_link'] = $video['url'];
$video['content'] = xn_html_safe((string)($video['content'] ?? ''));
// 集名兜底：空或误存为 URL 时按 1 起始的集序号显示
if ('' === trim((string)$play_name) || preg_match('#^https?://#i', (string)$play_name)) {
    $play_name = '第' . max(1, intval($ep ?? 1)) . '集';
}
\App\Service\Front\SeoService::apply($conf['seo']['play'], [
    'play_name' =>  $play_name,
    'name' => $video['name'],
    'lang' => $video['lang'],
    'area' => $video['area'],
    'year' => $video['year'],
    'remarks' => $video['remarks'],
    'des' => xn_html_safe(content_summary($video['content'])),
    'cate_name' => $cate['name'],
    'sitename' => $conf['sitename'],
], [
    'url' => \App\Service\Front\SeoService::canonicalUrl(
        (isset($play_list[$ep - 1]['url']) && $play_list[$ep - 1]['url'] !== '')
            ? $play_list[$ep - 1]['url']
            : url((!empty($conf['route']['play']) ? $conf['route']['play'] : 'play') . '-' . $vid . '-' . $play_from . '-' . $ep)
    ),
    'image' => ('' === trim((string)($video['pic'] ?? '')) ? '' : (strncasecmp((string)$video['pic'], 'http', 4) === 0 ? $video['pic'] : rtrim(http_url_path(), '/') . '/' . ltrim((string)$video['pic'], '/'))),
    'robots' => 'noindex,follow',
]);
$_SESSION['cid'] = $cid;
if ($json) {
    $api_json['cid'] = $cid;
    $api_json['cate_name'] = $cate['name'];
    $api_json['cate_url'] = $cate['url'];
    $api_json['play_name'] = $play_name;
    $api_json['play_m3u8'] = $play_url;
    $api_json['seo'] = $seo;
    $api_json['video'] = $video;
    $api_json['likelist']=$likelist ?: array();
    $api_json['adlist'] = $adlist;
    $conf['api_on'] ? message(0, $api_json) : (http_response_code(403) and message(-1, lang('closed')));
} else {
    // player_urls JSON（PlayService 已由 json_html_safe 开启 JSON_HEX_TAG|AMP|APOS|QUOT，此处兜底防空并兼容旧钩子覆写）
    $play_json_safe = str_replace(array('</', '<!--'), array('<\/', '\u003C!--'), (string)($play_json ?: '[]'));
    // 弹幕发送 CSRF token（游客 UA 绑定；danmu.html 的 beforeEmit 携带校验，审计修复）
    // ⚠ 审查修复轮 D（整页缓存配套）：匿名流量（uid=0）恒下发空串——游客 token 是按 UA 派生的
    // （bull_token_set(0,·) 内 md5(User-Agent)），共享缓存页里烧进去的 token 只对「生成该页的 UA」
    // 有效，其他 UA 的访客拿着它发弹幕必被恒时校验拒绝；空串则播放器走 POST 现签端点取会话级新签。
    // 会员（uid>0）不走共享缓存（key 按 uid 隔离），token 按人派生，继续直发。
    $danmu_token = ($uid > 0 && !_SERVER('NNCMS_L0')) ? bull_token_set(0, 'danmu_send') : '';
    $dmConf = is_array($conf['danmu'] ?? null) ? $conf['danmu'] : array();
    $safeAdUrl = static function ($u): string {
        if (!is_string($u)) {
            return '';
        }
        $s = trim($u);
        if ($s === '' || !preg_match('#^(https?://|/(?![/\\\\]))#i', $s) || preg_match('/[<>"\'`\x00-\x1F\x7F\\\\]/', $s)) {
            return '';
        }
        return $s;
    };
    $danmu_config_json = json_encode(array(
        'danmu_toggle' => intval($dmConf['danmu_toggle'] ?? 1),
        'pause_ad' => intval($dmConf['pause_ad'] ?? 1),
        'select_col' => intval($dmConf['selec_col'] ?? 1),
        'ep' => intval($ep),
        'play_from' => intval($play_from),
        'vid' => (string)$vid,
        'danmu_list' => (string)($danmu_list ?? ''),
        'danmu_send' => (string)($danmu_send ?? ''),
        'danmu_token' => (string)$danmu_token,
        'danmu_token_api' => (string)($danmu_token_api ?? ''),
        'start_ad_on' => intval($dmConf['start_ad_on'] ?? 1),
        'start_ad' => intval($dmConf['start_ad'] ?? 0),
        'start_img_ad' => $safeAdUrl($dmConf['start_img_ad'] ?? ''),
        'start_mp4_ad' => $safeAdUrl($dmConf['start_mp4_ad'] ?? ''),
        'start_ad_url' => $safeAdUrl($dmConf['start_ad_url'] ?? ''),
        'start_close_time' => intval($dmConf['start_close_time'] ?? 5),
        'start_all_time' => intval($dmConf['start_all_time'] ?? 10),
        'stop_ad' => $safeAdUrl($dmConf['stop_ad'] ?? ''),
        'stop_ad_url' => $safeAdUrl($dmConf['stop_ad_url'] ?? ''),
    ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
    include _file(view_load('player', $cid));
}

// hook route_play_end.php

page_cache_end($cacheKey);
