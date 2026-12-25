<?php
/**
 * @deprecated 兼容壳 — 全部函数转发到 \App\Service\Content\VideoService / ArtService
 * 新代码禁止调用，应直接使用 VideoService 或 ArtService。
 */
// hook model_top_start.php
$tablepre = ($GLOBALS['db'] ?? null) ? $GLOBALS['db']->tablepre : 'nncms_';
/**
 * @deprecated 兼容壳：转发 ArtService::clearTopHistory(intval($days))。
 * 原注释「清理超过 N 天的 IP 记录」只说了半件事：实际删的是**文章排行主明细表与对应的 _ip 明细表**
 * 两张里 create_date 早于 (now − days*86400) 的行（QueryBuilder delete 带 where，符合防全表误写红线）。
 * 计划任务/维护脚本口径，**无事务**：两张表逐条删，中途失败会留下「主表清了、ip 表没清」的半成品状态。
 * 本壳无返回值，删了多少行拿不到；排查清理是否生效看排行表 create_date 分布，不是看返回值。
 * ⚠ 保留天数传 0 或负数会算出「未来时间点」⇒ 等价于把排行明细清空，计划任务里务必给正数。
 * @param int $days 保留窗口天数（默认 30；壳内 intval，非数字串归 0，见上）
 * @return void 无返回值（底层 clearTopHistory 也是 void）
 */
function art_del($days = 30)
{
    // hook model_top_art_del_start.php

    \App\Service\Content\ArtService::clearTopHistory(intval($days));
    // hook model_top_art_del_end.php
}
/**
 * @deprecated 兼容壳：转发 VideoService::clearTopHistory——清理 vod_top 与 vod_top_ip
 * 两张明细表中 create_date 早于 (now − $days*86400) 的行（无事务、逐表 DELETE）。
 * 新代码用 VideoService::clearTopHistory。
 * @param int $days 保留天数（调用处多为计划任务常量）
 * @return void
 */
function vod_del($days = 30)
{
    // hook model_top_vod_del_start.php

    \App\Service\Content\VideoService::clearTopHistory(intval($days));
    // hook model_top_vod_del_end.php
}
