<?php
/**
 * @deprecated 兼容壳 — link__* 转发到 RepositoryFactory，link_* 转发到 \App\Service\Content\LinkService
 * 新代码禁止调用，应直接使用 LinkService 或 RepositoryFactory。
 */
// hook model_link_start.php
/**
 * @deprecated 兼容壳：转发 RepositoryFactory::link()->count($cond, $d)——友链表条件计数。
 * （LinkService 也有同名 count()，语义一致。）
 * @param array $cond WHERE 条件
 * @param \PdoDriver|null $d 连接/从库选择器
 * @return int 签名 : int（语句失败归 0）
 */
function link_count($cond = array(), $d = NULL)
{
    // hook model_link_link_count_start.php

    $n = \App\Repository\RepositoryFactory::link()->count($cond, $d);
    // hook model_link_link_count_end.php
    return $n;
}
/**
 * @deprecated 兼容壳：转发 LinkService::create((array)$arr)——REPLACE INTO 友链行并推进 link_cache_ver 换代前台缓存。
 * @param mixed $arr link 表行数据（array 之外会被 (array) 强转）
 * @return int|false REPLACE 的 lastInsertId（执行失败坍缩为 0）；空数据=FALSE
 */
function link_create($arr)
{
    // hook model_link_link_create_start.php

    // hook model_link_link_create_end.php
    return \App\Service\Content\LinkService::create((array)$arr);
}
/**
 * @deprecated 兼容壳：转发 LinkService::delete(intval($id))——按主键物理删除并换代 link_cache_ver。
 * @param mixed $id 主键（0 短路 FALSE）
 * @return int|false 影响行数（id 不存在为 0，不算失败）
 */
function link_delete($id)
{
    // hook model_link_link_delete_start.php

    // hook model_link_link_delete_end.php
    return \App\Service\Content\LinkService::delete(intval($id));
}
/**
 * @deprecated 兼容壳：转发 LinkService::listCache()——前台友链列表热路径：键 friends_link_{ver}_{page}_{pagesize}
 * 走 MultiLayerCache（TTL 3600s），写路径经 deleteCache() 换代 link_cache_ver 即时失效。
 * @param int $page     页码（1 起）
 * @param int $pagesize 每页条数
 * @return array 行列表；空结果/异常恒归一为空数组（不返回 NULL）
 */
function link_get($page = 1, $pagesize = 100)
{
    // hook model_link_link_get_start.php

    // hook model_link_link_get_end.php
    return \App\Service\Content\LinkService::listCache(intval($page), intval($pagesize));
}
