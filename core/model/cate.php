<?php
/**
 * @deprecated 兼容壳 — 全部函数转发到 \App\Service\Content\CateService 与
 * \App\Repository\RepositoryFactory::cate()，新代码禁止调用（§二.2），请直接用 Service/Repository。
 * ⚠ 本壳与 Service 的差别不止「多一层转发」：部分函数**不失效分类列表/别名缓存**
 *   （cate_list_cache / alias_cache），后台与插件建改分类请走 CateService，否则前台导航可能读旧缓存。
 *   逐函数口径见下方各自 docblock（40 个函数全部已标注）。
 */
// hook model_cate_start.php
/**
 * @deprecated 兼容壳：转发 \App\Service\Content\CateService::create()——插入分类并失效分类列表/别名缓存。
 * 新代码请直接调 CateService。
 * @param array $arr 分类行数据（cid 为自增主键，可不传）
 * @return int|false 新行自增 id（写失败为 0）；$arr 为空返回 FALSE
 */
function cate_create($arr)
{
    // hook model_cate_cate_create_start.php

    // hook model_cate_cate_create_end.php
    return \App\Service\Content\CateService::create($arr);
}
/**
 * @deprecated 兼容壳：转发 CateService::update()（内部 intval($cid)）——按 cid 更新分类并失效分类缓存。
 * @param mixed $cid 分类 id（传入即被 intval）
 * @param array $arr 字段 => 值；列名 '+'/'-' 后缀走原子自增/自减（如 son+、videos+、arts+）
 * @return int|false 受影响行数；$arr 为空返回 FALSE
 */
function cate_update($cid, $arr)
{
    // hook model_cate_cate_update_start.php

    // hook model_cate_cate_update_end.php
    return \App\Service\Content\CateService::update(intval($cid), $arr);
}
/**
 * @deprecated 兼容壳：转发 CateService::read()（内部 intval($cid)）。
 * 缓存开启时命中全局 $catelist 直接返回（未命中给 array()）；缓存关闭时直查 DB 并 format() 补 url 字段。
 * ⚠ 列表口径不含 `content` 大列（单页正文，见 CateService::findFmt）：需要正文的调用方
 * （后台分类编辑页、单页路由 route/page.php）必须显式传 $withContent=TRUE，否则返回行里没有 content 键。
 * @param mixed $cid 分类 id（传入即被 intval）
 * @param bool  $withContent TRUE=确保返回行带 content（缓存命中且缺列时补一次单行读取）
 * @return array|null 分类行；查不到为 array()（缓存开）或 NULL（缓存关，findOne 语义）
 */
function cate_read($cid, $withContent = FALSE)
{
    // hook model_cate_cate_read_start.php

    // hook model_cate_cate_read_end.php
    return \App\Service\Content\CateService::read(intval($cid), (bool)$withContent);
}
/**
 * @deprecated 兼容壳：转发 CateService::delete()（内部 intval($cid)）。
 * 级联语义：type=1 频道分批（每批 5000）删除其下视频、父类 son-1、最后失效分类缓存；
 * fail-closed——$cid 为空或不在全局 $catelist 时直接返回 FALSE，不碰数据库。
 * @param mixed $cid 分类 id（传入即被 intval）
 * @return int|false 删除的 cate 行受影响数；前置校验失败返回 FALSE
 */
function cate_delete($cid)
{
    // hook model_cate_cate_delete_start.php

    // hook model_cate_cate_delete_end.php
    return \App\Service\Content\CateService::delete(intval($cid));
}
/**
 * @deprecated 兼容壳：转发 CateService::listCache()——全量已格式化分类列表，
 * 进程级 static + 跨进程缓存（非站群域名场景写 catelist 键，TTL 7200s）。
 * 引导层（index.inc.php）用它初始化全局 $catelist。
 * @return array|null cid => 分类行；缓存缺失且回源结果非数组时返回 NULL
 */
function cate_list_cache()
{
    // hook model_cate_cate_list_cache_start.php

    // hook model_cate_cate_list_cache_end.php
    return \App\Service\Content\CateService::listCache();
}
/**
 * @deprecated 兼容壳：转发 CateService::deleteCache()——删除 catelist / cate-alias-cache 两个缓存键。
 * 目标带进程级已删标志：同一请求内多次调用只有首次真正删（分类增删改后按需再补）。无返回值。
 */
function cate_list_cache_delete()
{
    // hook model_cate_cate_list_cache_delete_start.php

    \App\Service\Content\CateService::deleteCache();
    // hook model_cate_cate_list_cache_delete_end.php
}
/**
 * @deprecated 兼容壳：转发 CateService::aliasCache()——aliasMap() 的进程级 static + 跨进程缓存版
 * （键 cate-alias-cache）。index.inc.php 的别名路由解析是唯一调用方。
 * @return array|string alias => cid 映射；无别名分类时返回空字符串 ''（非数组，调用方需判型）
 */
function cate_alias_cache()
{
    // hook model_cate_cate_alias_cache_start.php

    // hook model_cate_cate_alias_cache_end.php
    return \App\Service\Content\CateService::aliasCache();
}
/**
 * @deprecated 兼容壳：转发 CateService::categoryTree($catelist)（原注释「获取 CMS 全部栏目，
 * 包括频道的二叉树结构」）——取 type==1 的启用栏目，categoryTreeFormat 按 cup 把子栏目挂进
 * 父节点的 sonlist（**挂不上父级的不合格结构会被舍弃**），最后 array_multisort_key 按 rank 降序、以 cid 为键。
 * 数据来自**入参**（引导层预载的 $catelist），函数自身不查库；服务层有进程级缓存
 * （self::$categoryTreeCache，**只按「第一次调用」的结果缓存**，与入参内容无关）⇒
 * 同进程内换一份 $catelist 再调拿到的还是旧树，改了分类要清缓存/重发请求才生效。
 * @param array $catelist 全部栏目平表（cid 为键）
 * @return array|NULL 树形栏目结构（cid 为键、rank 降序，子级在 sonlist）；$catelist 为空 = NULL
 */
function category_tree($catelist)
{
    // hook model_cate_category_tree_start.php

    // hook model_cate_category_tree_end.php
    return \App\Service\Content\CateService::categoryTree($catelist);
}
/**
 * @param $catelist    所有版块列表
 * @return mixed    返回二叉树结构的版块列表
 */
function category_tree_format($catelist)
{
    // hook model_cate_category_tree_format_start.php

    // hook model_cate_category_tree_format_end.php
    return \App\Service\Content\CateService::categoryTreeFormat($catelist);
}
/**
 * @deprecated 兼容壳：转发 CateService::categoryList()——过滤 type=1 且 category==$category 的频道；
 * $display=1 时再要求 display==1。注意：$model 形参**不参与过滤**，只作为进程级缓存键的一部分。
 * 后台三个 ManageService 用它装配分类下拉。
 * @param array $catelist 全量分类列表
 * @param int $model 内容模型值（仅进缓存键，源码中无过滤用途）
 * @param int $display 1=仅显示条目（display=1）
 * @param int $category 匹配的 category 字段值（0=列表 1=频道页 2=单页）
 * @return array|null 过滤结果（保留原键）；空输入或无命中返回 NULL
 */
function category_list($catelist, $model = 0, $display = 0, $category = 0)
{
    // hook model_cate_category_list_start.php

    // hook model_cate_category_list_end.php
    return \App\Service\Content\CateService::categoryList($catelist, $model, $display, $category);
}
/**
 * @deprecated 兼容壳：转发 CateService::findCate()——在分类列表中找第一个 model==$model（宽松比较）
 * 且 url 非空的条目并取其 name/url；未命中或 $data 非数组时回退默认值。
 * index.inc.php 用它装配站点级 $nncms['v']（视频）/$nncms['a']（文章）。
 * @param array $data 分类列表（元素需含 model/url/name 三键）
 * @param mixed $model 内容模型值（宽松 == 比较）
 * @param string $defaultUrl 未命中时的回退 URL（默认 '/'）
 * @param string $defaultName 未命中时的回退名称（默认 '默认'）
 * @return array 含 name/url 两键的数组
 */
function findcate($data, $model, $defaultUrl = '/', $defaultName = '默认') {
    // hook model_cate_findcate_start.php

    // hook model_cate_findcate_end.php
    return \App\Service\Content\CateService::findCate($data, $model, $defaultUrl, $defaultName);
}

