<?php
/**
 * @deprecated 兼容壳 — tag__* 转发到 RepositoryFactory，tag_* 转发到 \App\Service\Content\TagService / TagFlowService
 * 新代码禁止调用，应直接使用 TagService 或 RepositoryFactory。
 */
// hook model_tag_start.php
function tag__create($arr = array(), $d = NULL)
{
    // hook model_tag_tag__create_start.php

    $r = \App\Repository\RepositoryFactory::tag()->insert($arr, $d);
    // hook model_tag_tag__create_end.php
    return $r;
}
/**
 * @deprecated 兼容壳 — 按条件更新 tag 表，转发 RepositoryFactory::tag()->update()。新代码用 TagService/RepositoryFactory。
 * 副作用：底层 DbTableRepository::update() 成功时调 bumpContentPageCache()（tag 在内容表白名单内）⇒ 推进整页缓存版本令牌。
 * @param array $cond   查询条件（列=>值；值传数组走 IN；列名非法会被 applyCond 静默跳过，条件清空后仓储层返回 FALSE）
 * @param array $update 列名=>值 更新集；列名以 + / - 结尾走该列原子自增/自减表达式
 * @param \PdoDriver|null $d 连接选择器，NULL=默认连接（db_table()），非 NULL 直连该库
 * @return int|FALSE 影响行数；$cond 或 $update 为空返回 FALSE
 */
function tag__update($cond = array(), $update = array(), $d = NULL)
{
    // hook model_tag_tag__update_start.php

    $r = \App\Repository\RepositoryFactory::tag()->update($cond, $update, $d);
    // hook model_tag_tag__update_end.php
    return $r;
}
/**
 * @deprecated 兼容壳 — 按条件读单行标签，转发 RepositoryFactory::tag()->findOne()。新代码用 TagService::readById()/readByName()。
 * @param array $cond    查询条件（列=>值；值传数组走 IN）
 * @param array $orderby 排序（列=>1 升序 / -1 降序）
 * @param array $col     列清单，空数组 = SELECT *（findOne 不做 sql_star_select 留痕，但 tag 表列窄、无大字段）
 * @param \PdoDriver|null $d 连接选择器，NULL=默认连接
 * @return array|null 行数组；未命中或查询失败均为 NULL（非 FALSE、非空数组）
 */
function tag__read($cond = array(), $orderby = array(), $col = array(), $d = NULL)
{
    // hook model_tag_tag__read_start.php

    $r = \App\Repository\RepositoryFactory::tag()->findOne($cond, $orderby, $col, $d);
    // hook model_tag_tag__read_end.php
    return $r;
}
/**
 * @deprecated 兼容壳 — 分页查标签列表，转发 RepositoryFactory::tag()->find()。新代码用 TagService::find()/RepositoryFactory::tag()。
 * @param array $cond     查询条件（列=>值；值传数组走 IN）
 * @param array $orderby  排序（列=>1 升序 / -1 降序）
 * @param int   $page     页码（从 1 起，底层 max(1,$page) 钳制）
 * @param int   $pagesize 每页条数
 * @param string $key     结果重建索引用的列名，默认 tagid；传空串则返回 0..n 顺序键
 * @param array $col      列清单，空数组 = SELECT * 并按 DEBUG 记 sql_star_select 留痕（审计 R10）
 * @param \PdoDriver|null $d 连接选择器，NULL=默认连接
 * @return array 以 $key 列值为键的行列表；无结果=空数组。⚠ 键为 vid/tagid 一类可重复列时后行覆盖前行
 */
function tag__find($cond = array(), $orderby = array(), $page = 1, $pagesize = 20, $key = 'tagid', $col = array(), $d = NULL)
{
    // hook model_tag_tag__find_start.php

    $arr = \App\Repository\RepositoryFactory::tag()->find($cond, $orderby, $page, $pagesize, $key, $col, $d);
    // hook model_tag_tag__find_end.php
    return $arr;
}
/**
 * @deprecated 兼容壳 — 按 tagid 删标签，转发 RepositoryFactory::tag()->delete(array('tagid'=>$tagid))。
 * 不清任何缓存（web_tag_* 失效在 TagService::delete() 一侧），也不动 tag_id 关联表。
 * @param mixed $tagid 标签主键（绑定值；NULL 会被 applyCond 转成 `tagid IS NULL`）
 * @param \PdoDriver|null $d 连接选择器，NULL=默认连接
 * @return int|FALSE 影响行数（0=无匹配）；底层仅在条件数组为空时返回 FALSE，本壳恒传非空条件
 */
function tag__delete($tagid, $d = NULL)
{
    // hook model_tag_tag__delete_start.php

    $r = \App\Repository\RepositoryFactory::tag()->delete(array('tagid' => $tagid), $d);
    // hook model_tag_tag__delete_end.php
    return $r;
}
/**
 * @deprecated 兼容壳 — 按条件统计标签数，转发 RepositoryFactory::tag()->count()（声明返回 int）。
 * @param array $cond 查询条件，空数组=全表
 * @param \PdoDriver|null $d 连接选择器，NULL=默认连接
 * @return int 命中行数（转发目标声明 int，查询失败也归 0）
 */
function tag__count($cond = array(), $d = NULL)
{
    // hook model_tag_tag__count_start.php

    $n = \App\Repository\RepositoryFactory::tag()->count($cond, $d);
    // hook model_tag_tag__count_end.php
    return $n;
}
/**
 * @deprecated 兼容壳 — 分页查标签关联行，转发 RepositoryFactory::tagVideo()->find()。
 * @param array $cond     查询条件（列=>值；值传数组走 IN，如 array('vid'=>$vid)）
 * @param array $orderby  排序（列=>1 升序 / -1 降序）
 * @param int   $page     页码（从 1 起）
 * @param int   $pagesize 每页条数
 * @param string $key     结果重建索引用的列名，默认 vid；传空串则返回顺序键列表
 * @param array $col      列清单，空数组 = SELECT *（tag_id 仅 id/tagid/vid 三列，代价可忽略）
 * @param \PdoDriver|null $d 连接选择器，NULL=默认连接
 * @return array 以 $key 列值为键的行列表；无结果=空数组。⚠ 默认键 vid：一个视频命中多标签时只剩一行，
 *         需要「一视频的全部标签」请传 $key=''
 */
function tag_video__find($cond = array(), $orderby = array(), $page = 1, $pagesize = 20, $key = 'vid', $col = array(), $d = NULL)
{
    // hook model_tag_tag_video__find_start.php

    $arr = \App\Repository\RepositoryFactory::tagVideo()->find($cond, $orderby, $page, $pagesize, $key, $col, $d);
    // hook model_tag_tag_video__find_end.php
    return $arr;
}
/**
 * @deprecated 兼容壳 — 批量写入标签关联行，转发 RepositoryFactory::tagVideo()->bigInsert()。
 * 这是采集/保存标签链路（TagFlowService::process）的实际写入点；副作用=成功时推进整页缓存版本令牌。
 * ⚠ tag_id 带 UNIQUE(tagid,vid)（新装库见 core/install/install.sql；存量库去重后补充唯一索引）。因此本壳**默认走 INSERT IGNORE**：
 *   撞唯一键的行单独跳过，而不是让整条多值语句 1062 失败把同批其它标签一起丢掉
 *   （失败会被 prepare_execute 吞成 rowCount=0：异常不上抛、只写一条 db_error 日志留痕
  *    （实测形如 `errno=23000 … 1062 Duplicate entry '101-888' for key 'uk_tagid_vid'`），
  *    所以调用方拿不到任何错误信号）。
 *   调用方 TagFlowService::process() 仍会先按已绑定集合过滤 —— 那是为了让 tag.count 只在
 *   真正新增绑定时才 +1，两者职责不同，别以为可以只留一个。
 * @param array $arr 行列表 array(array('tagid'=>..,'vid'=>..), ...)（列清单取首行的键，缺列补 NULL）
 * @param \PdoDriver|null $d 连接选择器，NULL=默认连接
 * @param bool $ignore 是否 INSERT IGNORE，默认 TRUE（本表有唯一键）；传 FALSE 会退回"撞键即整批失败"
 * @return int|FALSE 实际插入行数（被跳过的不计入）；$arr 为空返回 FALSE
 */
function tag_video_big_insert($arr = array(), $d = NULL, $ignore = TRUE)
{
    // hook model_tag_tag_video_big_insert_start.php

    $r = \App\Repository\RepositoryFactory::tagVideo()->bigInsert($arr, $d, (bool) $ignore);
    // hook model_tag_tag_video_big_insert_end.php
    return $r;
}
function tag_create($arr)
{
    // hook model_tag_tag_create_start.php

    // hook model_tag_tag_create_end.php
    return \App\Service\Content\TagService::create($arr);
}
// 标签名查询
function tag_read_name($name)
{
    // hook model_tag_tag_read_name_start.php

    // hook model_tag_tag_read_name_end.php
    return \App\Service\Content\TagService::readByName($name);
}
// 标签tagid查询
/**
 * @deprecated 兼容壳 — 按 tagid 集合分页查标签，转发 TagService::findByTagIds()（单值等值、数组走 IN）。
 * @param mixed $tagids   标签主键或主键数组
 * @param int   $page     页码（转发目标声明 int）
 * @param int   $pagesize 每页条数（转发目标声明 int）
 * @return array|null 以 tagid 为键（tagid 升序）、补 i 并 tag_format() 的行列表；无结果返回 NULL
 */
function tag_find_by_tagids($tagids, $page, $pagesize)
{
    // hook model_tag_tag_find_by_tagids_start.php

    // hook model_tag_tag_find_by_tagids_end.php
    return \App\Service\Content\TagService::findByTagIds($tagids, $page, $pagesize);
}
/**
 * @deprecated 兼容壳 — 全表标签计数，转发 TagService::count()（→ tag__count → 仓储 count）。
 * @return int 标签总数（转发目标声明 int）
 */
function tag_count()
{
    // hook model_tag_tag_count_start.php

    // hook model_tag_tag_count_end.php
    return \App\Service\Content\TagService::count();
}
/**
 * 标签行展示字段装配（引用改参，无返回值）：给 $val 补前台标签页 url。
 * url = url($conf['route']['tag'] . '-' . $val['tagid'], '', FALSE) —— 第三参 FALSE = 强制前台链接（不走后台入口）。
 * 边界：$val 为空数组直接 return（不写 url 键、不报错）；未带 tagid 键会触发 Undefined array key 告警。
 * ⚠ 装配出的 url 未经转义，前台模板 {$var} 为裸 echo，来源必须可信。
 * @param array &$val 引用传入的标签行；命中时新增 $val['url'] 键
 * @return void
 */
function tag_format(&$val)
{
    // hook model_tag_tag_format_start.php

    global $conf;
    // hook model_tag_tag_format_end.php
    if (empty($val)) return; 
    $val['url'] = url($conf['route']['tag'].'-'. $val['tagid'], '', FALSE); 
}
//--------------------------cache--------------------------
//--------------其他方法-------------
// 标签预处理 一般出入的是数组
// 修改内容标签预处理 $newtag数组, $oldtag旧的json数据
// 删除标签和绑定的主题
// 标签数据处理 $arr=新提交的数组 $tagarr=保留的旧标签
