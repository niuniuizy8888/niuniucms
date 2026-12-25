<?php
// @deprecated 兼容壳 — 底层函数转发到 RepositoryFactory，业务函数转发到 VideoService。新代码禁止调用。

/**
 * 取热搜词条目列表 —— 转发 KeywordService::hotItems()（读 search_hot 表，带缓存）。
 * @param int $pagesize 条目数（内部 intval）
 * @return array 每项含 rank/n/keyword/count/url
 */
function hot_search($pagesize = 20)
{
    // hook model_vod_hot_search_start.php

   // hook model_vod_hot_search_end.php
   return \App\Service\Content\KeywordService::hotItems((array)_SERVER('conf'), intval($pagesize));
}
/**
 * 按 vid 更新视频 —— 转发 RepositoryFactory::vod()->update()。
 * @param int $vid 主键
 * @param array $update 更新字段
 * @param object|null $d 连接选择器
 * @return int|FALSE 影响行数；$update 为空返回 FALSE
 */
function video__update($vid, $update, $d = NULL)
{
    // hook model_vod_video__update_start.php

    $r = \App\Repository\RepositoryFactory::vod()->update(array('vid' => $vid), $update, $d);
    // hook model_vod_video__update_end.php
    return $r;
}
/**
 * 按条件读单条视频 —— 转发 RepositoryFactory::vod()->findOne()（原始行，未做 format 加工）。
 * @param array $cond 条件数组
 * @param array $orderby 排序（决定多条命中时取哪条）
 * @param array $col 显式列清单（空=SELECT *）
 * @param object|null $d 连接选择器
 * @return array|NULL 单行数据；无命中返回 NULL
 */
function video__read($cond = array(), $orderby = array(), $col = array(), $d = NULL)
{
    // hook model_vod_video__read_start.php

    $video = \App\Repository\RepositoryFactory::vod()->findOne($cond, $orderby, $col, $d);
    // hook model_vod_video__read_end.php
    return $video;
}
/**
 * 按 vid 删除视频 —— 转发 RepositoryFactory::vod()->delete()（仅删主表，不清关联缓存/置顶）。
 * @param int $vid 主键
 * @param object|null $d 连接选择器
 * @return int|FALSE 影响行数
 */
function video__delete($vid, $d = NULL)
{
    // hook model_vod_video__delete_start.php

    $r = \App\Repository\RepositoryFactory::vod()->delete(array('vid' => $vid), $d);
    // hook model_vod_video__delete_end.php
    return $r;
}
/**
 * 查视频列表 —— 转发 RepositoryFactory::vod()->find()（原始行，未做 format 加工）。
 * @param array $cond 条件数组
 * @param array $orderby 排序（列=>1/-1）
 * @param int $page 页码（自 1 起）
 * @param int $pagesize 每页条数
 * @param string $key 结果按键列重排，默认 'vid'
 * @param array $col 显式列清单（空=SELECT *，vod 表 40 列会读取放大）
 * @param object|null $d 连接选择器
 * @return array 行数组（按 $key 重排键），无结果返回空数组
 */
function video__find($cond = array(), $orderby = array(), $page = 1, $pagesize = 20, $key = 'vid', $col = array(), $d = NULL)
{
    // hook model_vod_video__find_start.php

    $videolist = \App\Repository\RepositoryFactory::vod()->find($cond, $orderby, $page, $pagesize, $key, $col, $d);
    // hook model_vod_video__find_end.php
    return $videolist;
}
/**
 * 统计今日（服务器本地 0 点起的自然日区间 [start, start+1d)）新增视频数。
 * 转发 RepositoryFactory::vod()->count()，固定按 create_date 范围条件。
 * @return int 记录数
 */
function video_count_day()
{
    // hook model_vod_video_count_day_start.php

    $now = time();
    $start = strtotime(date('Y-m-d 00:00:00', $now));
    $end   = strtotime('+1 day', $start);
    $n= \App\Repository\RepositoryFactory::vod()->count(['create_date' => ['>=' => $start, '<' => $end] ]);
    // hook model_vod_video_count_day_end.php
    return $n;
}
/**
 * 统计视频数 —— 转发 RepositoryFactory::vod()->count()。
 * @param array $cond 条件数组
 * @param object|null $d 连接选择器
 * @return int 记录数
 */
function video_count($cond = array(), $d = NULL)
{
    // hook model_vod_video_count_start.php

    $n = \App\Repository\RepositoryFactory::vod()->count($cond, $d);
    // hook model_vod_video_count_end.php
    return $n;
}
/**
 * 查索引表列表 —— 转发 RepositoryFactory::vodVid()->find()。
 * @param array $cond 条件数组
 * @param array $orderby 排序（列=>1/-1）
 * @param int $page 页码（自 1 起）
 * @param int $pagesize 每页条数
 * @param string $key 结果按键列重排，默认 'vid'
 * @param array $col 显式列清单（空=SELECT *）
 * @param object|null $d 连接选择器
 * @return array 行数组（按 $key 重排键），无结果返回空数组
 */
function video_vid__find($cond = array(), $orderby = array(), $page = 1, $pagesize = 20, $key = 'vid', $col = array(), $d = NULL)
{
    // hook model_vod_video_vid__find_start.php

    $arr = \App\Repository\RepositoryFactory::vodVid()->find($cond, $orderby, $page, $pagesize, $key, $col, $d);
    // hook model_vod_video_vid__find_end.php
    return $arr;
}
/**
 * 按分类分页取索引表 —— 转发 VideoService::indexIdsByCid()。
 * @param int $cid 分类 ID（空值不查库，直接返回空数组）
 * @param int $page 页码（intval）
 * @param int $pagesize 每页条数（intval）
 * @param bool $desc TRUE=按 vid 倒序
 * @return array 行数组（仅 vid 列，以 vid 为键）；无结果返回空数组
 */
function video_vid_find_by_cid($cid, $page = 1, $pagesize = 1000, $desc = TRUE)
{
    // hook model_vod_video_vid_find_by_cid_start.php

    // hook model_vod_video_vid_find_by_cid_end.php
    return \App\Service\Content\VideoService::indexIdsByCid($cid, intval($page), intval($pagesize), (bool)$desc, 'vid', array('vid'));
}
/**
 * 更新视频并失效详情缓存 —— 转发 VideoService::update()（$vid/$update 为空返回 FALSE；
 * 成功后按 vid 删 vod_<id> 缓存；$vid 支持传数组批量清缓存）。
 * @param int|array $vid 视频 ID（或 ID 数组）
 * @param array $update 更新字段
 * @return int|FALSE 影响行数
 */
function video_update($vid, $update)
{
    // hook model_vod_video_update_start.php

    // hook model_vod_video_update_end.php
    return \App\Service\Content\VideoService::update($vid, $update);
}
/**
 * 读单条视频（格式化后）—— 转发 VideoService::read()，进程内 static + 分布式缓存（TTL 见 queryReadTtl）。
 * @param int $vid 视频 ID
 * @return array|NULL 格式化后的视频行；$vid 为空或查无返回 NULL
 */
function video_read($vid)
{
    // hook model_vod_video_read_start.php

    // hook model_vod_video_read_end.php
    return \App\Service\Content\VideoService::read($vid);
}
/**
 * @deprecated 已下沉 VideoService::listAccessFilter，此函数仅做兼容委托
 */
function video_list_access_filter(&$videolist, $gid)
{
    // hook model_vod_video_list_access_filter_start.php

    // hook model_vod_video_list_access_filter_end.php
    return \App\Service\Content\VideoService::listAccessFilter($videolist, $gid);
}
//------------------------ 其他方法 ------------------------
/**
 * 首页置顶映射（sticky==1）—— 转发 VideoService::stickyIndexMap()，按 create_date 倒序。
 * @return array|NULL 以 vid 为键的置顶行；置顶缓存为空返回 NULL
 */
function sticky_index_video()
{
    // hook model_vod_sticky_index_video_start.php

    // hook model_vod_sticky_index_video_end.php
    return \App\Service\Content\VideoService::stickyIndexMap();
}
