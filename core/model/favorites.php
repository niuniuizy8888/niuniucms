<?php
/**
 * @deprecated 兼容壳 — 全部函数转发到 \App\Service\Content\FavoriteService
 * 新代码禁止调用，应直接使用 FavoriteService 类。
 */
// hook model_favorites_start.php
!defined('DEBUG') and exit('Access Denied.');
/**
 * @deprecated 兼容壳：转发 FavoriteService::add($aid, $uid, 1)——新增文章收藏（model=1，写 aid 列；
 * 表带 uid_aid/uid_vid 双唯一键防跨类型撞键），并清该行 check 结果缓存。新代码直接调 FavoriteService。
 * @param int|string $aid 文章主键（底层 intval）
 * @param int|string $uid 会员 uid（底层 intval）
 * @return int|false 收藏行自增 id（语句失败=0）
 */
function art_favorites($aid, $uid)
{
    // hook model_favorites_art_favorites_start.php

    // hook model_favorites_art_favorites_end.php
    return \App\Service\Content\FavoriteService::add($aid, $uid, 1);
}
/**
 * @deprecated 兼容壳：转发 FavoriteService::add($aid, $uid, 0)——新增视频收藏（model=0，写 vid 列）。
 * ⚠ 形参名沿袭 $aid，实际语义是 vid。新代码直接调 FavoriteService。
 * @param int|string $aid 视频 vid（形参名为历史遗留）
 * @param int|string $uid 会员 uid
 * @return int|false 收藏行自增 id
 */
function vod_favorites($aid, $uid)
{
    // hook model_favorites_vod_favorites_start.php

    // hook model_favorites_vod_favorites_end.php
    return \App\Service\Content\FavoriteService::add($aid, $uid, 0);
}
