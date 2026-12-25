<?php
/**
 * @deprecated 兼容壳 — 全部函数转发到 \App\Service\Content\LikeService
 * 新代码禁止调用，应直接使用 LikeService 类。
 */
// hook model_like_start.php
!defined('DEBUG') and exit('Access Denied.');
/** 转发 LikeService::add($aid, $uid, 1)——文章点赞记录新增（不自动加 art.likes 计数，配套用 art_like_view）。
 *  @param int $aid 文章 ID @param int $uid 用户 ID
 *  @return int|FALSE 自增 id；并发撞 uid_aid 唯一键时为底层失败值 */
function art_like($aid, $uid)
{
    // hook model_like_art_like_start.php

    // hook model_like_art_like_end.php
    return \App\Service\Content\LikeService::add($aid, $uid, 1);
}
/** 转发 LikeService::add($aid, $uid, 0)——视频点赞记录新增（写 vid 列；不自动加 vod.likes，配套用 vod_like_view）。形参名 $aid 实为 vid。
 *  @param int $aid 视频 ID（vid） @param int $uid 用户 ID
 *  @return int|FALSE 自增 id；并发撞 uid_vid 唯一键时为底层失败值 */
function vod_like($aid, $uid)
{
    // hook model_like_vod_like_start.php

    // hook model_like_vod_like_end.php
    return \App\Service\Content\LikeService::add($aid, $uid, 0);
}
