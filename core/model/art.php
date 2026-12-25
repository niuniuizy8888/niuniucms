<?php
/**
 * @deprecated 兼容壳 — art__* 转发到 RepositoryFactory，art_* 转发到 \App\Service\Content\ArtService
 * 新代码禁止调用，应直接使用 ArtService 或 RepositoryFactory。
 */
/** @return int|false */
function art__update(int $aid, array $update, $d = NULL)
{
    // hook model_art_art__update_start.php

    $r = \App\Repository\RepositoryFactory::art()->update(array('aid' => $aid), $update, $d);
    // hook model_art_art__update_end.php
    return $r;
}
/**
 * @deprecated 兼容壳：转发 RepositoryFactory::art()->findOne()，新代码直接用 Repository/ArtService。
 * 取 art 主表单行原始数据（未走 format），返回形态已归一：底层无记录给 null（原 FALSE 转 null）。
 * @param array $cond    WHERE 条件（列=>值，或列=>[op=>值]）
 * @param array $orderby 排序 ['列'=>1升/-1降]
 * @param array $col     列清单，空=全列
 * @param \PdoDriver|null $d 连接/从库选择器
 * @return ?array
 */
function art__read(array $cond = array(), array $orderby = array(), array $col = array(), $d = NULL): ?array
{
    // hook model_art_art__read_start.php

    $art = \App\Repository\RepositoryFactory::art()->findOne($cond, $orderby, $col, $d);
    // hook model_art_art__read_end.php
    return $art === false ? null : $art;
}
// 彻底删除
/** @return int|false */
function art__delete(int $aid, $d = NULL)
{
    // hook model_art_art__delete_start.php

    $r = \App\Repository\RepositoryFactory::art()->delete(array('aid' => $aid), $d);
    // hook model_art_art__delete_end.php
    return $r;
}
/**
 * @deprecated 兼容壳：转发 RepositoryFactory::art()->find()，按条件分页取 art 主表行集。
 * 底层 find() 空结果本就返回空数组（代码里对 FALSE 的兜底是防御性归一）；与 ArtService::find 的
 * 「NULL=无结果」口径不同，调用方注意区分。$col 省略会走 SELECT * 并被记 sql_star_select（R10 留痕）。
 * @param array  $cond     WHERE 条件
 * @param array  $orderby  排序 ['列'=>1/-1]
 * @param int    $page     页码（1 起）
 * @param int    $pagesize 每页条数
 * @param string $key      结果数组以哪列值为键（''=保留数字索引）
 * @param array  $col      列清单，空=SELECT *（留痕，热点表应显式传列）
 * @param \PdoDriver|null $d 连接/从库选择器
 * @return array
 */
function art__find(array $cond = array(), array $orderby = array(), int $page = 1, int $pagesize = 20, string $key = 'aid', array $col = array(), $d = NULL): array
{
    // hook model_art_art__find_start.php

    $artlist = \App\Repository\RepositoryFactory::art()->find($cond, $orderby, $page, $pagesize, $key, $col, $d);
    // hook model_art_art__find_end.php
    return $artlist === false ? array() : $artlist;
}
/**
 * @deprecated 兼容壳：直接走 RepositoryFactory::art()->count()。
 * 分支语义：$cond 非空按给定条件计数；$cond 为空则统计「今天」——按服务器时区
 * [当日 00:00:00, +1 天) 的 create_date 区间。
 * @param array $cond WHERE 条件
 * @param \PdoDriver|null $d 连接/从库选择器
 * @return int count 签名 : int（语句失败按 0 计）
 */
function art_count_day($cond = array(), $d = NULL)
{
    // hook model_art_art_count_day_start.php

    if (!empty($cond)) {
        $n = \App\Repository\RepositoryFactory::art()->count($cond, $d);
    } else {
        $now = time();
        $start = strtotime(date('Y-m-d 00:00:00', $now));
        $end   = strtotime('+1 day', $start);
        $n = \App\Repository\RepositoryFactory::art()->count(['create_date' => ['>=' => $start, '<' => $end] ], $d);
    }
    // hook model_art_art_count_day_end.php
    return $n;
}
/**
 * @deprecated 兼容壳：转发 ArtService::count($cond, $d)——art 主表全表口径计数（非索引表 art_aid，那是不带 __ 的 art_aid_count）。
 * @param array $cond WHERE 条件
 * @param \PdoDriver|null $d 连接/从库选择器
 * @return int
 */
function art_count($cond = array(), $d = NULL)
{
    // hook model_art_art_count_start.php

    // hook model_art_art_count_end.php
    return \App\Service\Content\ArtService::count($cond, $d);
}


//--------------------------强相关--------------------------
/**
 * @deprecated 兼容壳（文件头禁令）：转发 ArtService::update($aid, $update)——
 * **只更新 art 主表数据与对应单行缓存**（键 art_<aid>），不动 tag/关联表（原注释「如更新 tag 等」即此分工），
 * 要连关联一起写请用 art_update_all / ArtService::updateAll。
 * ⚠ Art 侧的批量是假批量：底层 queryUpdateImpl 对 $aid 做 intval，传数组恒转 1、
 *   会**静默改错 aid=1 的行**（Video 侧才支持数组 IN）⇒ 批量必须逐条调用。
 * ⚠ 本壳自身不加权限判定，后台调用方要自带权限位 + CSRF 门禁（§二.6）。
 * @param int $aid 文章 ID（空值或 $update 空 ⇒ FALSE 短路，不发 SQL）
 * @param array $update SET 列（列名带 + / - 后缀 = 自增表达式）
 * @return int|false FALSE = 空参短路或底层失败；否则影响行数（0 含「无匹配行」，SQL 层错误被 db_error 吞掉计 0）
 */
function art_update($aid, $update)
{
    // hook model_art_art_update_start.php

    // hook model_art_art_update_end.php
    return \App\Service\Content\ArtService::update($aid, $update);
}
/**
 * @deprecated 兼容壳：转发 ArtService::read($aid)——进程内 static 缓存 + MultiLayerCache 键 'art_{aid}'（TTL 3600s），
 * miss 才回表并 format 后回填；update() 会主动清该键。
 * @param int|string $aid 文章 ID（空值直接得 NULL；缓存键按 intval 归一）
 * @return array|NULL 格式化后的单行；不存在=NULL
 */
function art_read($aid)
{
    // hook model_art_art_read_start.php

    // hook model_art_art_read_end.php
    return \App\Service\Content\ArtService::read($aid);
}
//------------------------ 其他方法 ------------------------
//--------------------------cache--------------------------
/**
 * @deprecated 兼容壳：转发 RepositoryFactory::artAid()->replace($arr, $d)——art_aid 索引表 REPLACE INTO（整行插入，主键冲突则先删后插）。
 * @param array $arr 列=>值 的整行数据
 * @param \PdoDriver|null $d 连接/从库选择器
 * @return int|false lastInsertId（无自增/失败=0）；空入参=false
 */
function art_aid__create($arr = array(), $d = NULL)
{
    // hook model_art_art_aid__create_start.php

    $r = \App\Repository\RepositoryFactory::artAid()->replace($arr, $d);
    // hook model_art_art_aid__create_end.php
    return $r;
}
/**
 * @deprecated 兼容壳：转发 RepositoryFactory::artAid()->find()——索引表分页行集，底层空结果给空数组。
 * @param array  $cond     WHERE 条件
 * @param array  $orderby  排序 ['列'=>1/-1]
 * @param int    $page     页码（1 起）
 * @param int    $pagesize 每页条数
 * @param string $key      结果以哪列值为键
 * @param array  $col      列清单，空=SELECT *（sql_star_select 留痕）
 * @param \PdoDriver|null $d 连接/从库选择器
 * @return array
 */
function art_aid__find($cond = array(), $orderby = array(), $page = 1, $pagesize = 20, $key = 'aid', $col = array(), $d = NULL)
{
    // hook model_art_art_aid__find_start.php

    $arr = \App\Repository\RepositoryFactory::artAid()->find($cond, $orderby, $page, $pagesize, $key, $col, $d);
    // hook model_art_art_aid__find_end.php
    return $arr;
}
//--------------------------强相关--------------------------
/**
 * @deprecated 兼容壳：往 art_aid **索引表**写一行（原注释无，语义取自底层与调用点）。
 * 空 $arr 先短路 FALSE（不发 SQL），否则转本文件的 art_aid__create($arr)
 * → RepositoryFactory::artAid()->replace() ⇒ **REPLACE INTO 语义**：主键 aid 冲突则先删后插，
 * 所以它天然是「按 aid upsert 索引行」，重复调用不留副本，但会整行覆盖（未传的列被清成默认值）。
 * 与内容主表的关系：本函数**不碰 art 表**，只维护「分类/列表页用的 aid 索引」；
 * 删内容请走 ArtService::delete/deleteAll（它们会同步清索引），别只删索引行留孤儿内容。
 * 现网唯一调用点是采集链 ApiExecutionService（写完主表后补索引行）。
 * @param array $arr 索引表整行数据，列名 => 值（须含 aid；空数组返回 FALSE）
 * @return int|false 底层 REPLACE 的 lastInsertId（索引表无自增列 ⇒ 正常为 0）；空入参或失败 = FALSE
 */
function art_aid_create($arr)
{
    // hook model_art_art_aid_create_start.php

    if (empty($arr)) return FALSE;
    $r = art_aid__create($arr);
    if (FALSE === $r) return FALSE;
    // hook model_art_art_aid_create_end.php
    return $r;
}
