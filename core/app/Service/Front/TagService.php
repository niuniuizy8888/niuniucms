<?php
namespace App\Service\Front;

class TagService
{
    /**
     * 装配当前用户可读内容的标签云；标签名称、条数与分页均排除不可读分类。
     * 没有可读标签时 taglist 为 null，保留模板的空列表约定。
     *
     * @param int   $page 页码（路由 intval(param(2,1)) 传入）
     * @param array $conf 站点配置（读 tagsize/listsize/route.tag）
     * @return array {found:true, page, pagesize, count, num(截断后展示条数), page_url, taglist(array|null), adlist}；
     *               页码越界时 {found:false, reason:'page_not_found'}，由路由出 404
     */
    public static function buildList($page, $conf)
    {
        $page = max(1, (int)$page);
        // 越界页一律 404（与首页/频道/列表同口径）：钳到末页会让无数个页码都输出同一页并各占一份整页缓存
        if ($page > max(1, (int)($conf['listsize'] ?? 50))) return array('found' => false, 'reason' => 'page_not_found');
        $pagesize = max(1, min(100, (int)$conf['tagsize']));
        $visible = \App\Service\Content\ArticleTagService::visibleTags($page, $pagesize);
        $count = $visible['count'];
        if (page_out_of_range($page, $count, $pagesize)) return array('found' => false, 'reason' => 'page_not_found');
        $taglist = $visible['rows'] ?: null;
        $page_url = url($conf['route']['tag'] . '-list-{page}', array());
        $num = $count > $pagesize * $conf['listsize'] ? $pagesize * $conf['listsize'] : $count;

        return array(
            'found' => true,
            'page' => $page,
            'pagesize' => $pagesize,
            'count' => $count,
            'num' => $num,
            'page_url' => $page_url,
            'taglist' => $taglist,
            'adlist' => AdService::forArea('tag'),
        );
    }

    /**
     * 装配标签详情页数据（route/tag.php 详情分支）：按 tagid 取标签（走缓存）后
     * 经 RelationService::buildTagMixedList 组装可读分类的混合内容列表。
     * 标签不存在或没有可读内容时均返回 found=FALSE，由路由统一出 404。
     *
     * @param int   $tagid 标签主键（路由已 intval，页码由调用方钳制到 1..conf.listsize）
     * @param int   $page  页码
     * @param array $conf  站点配置（读 pagesize/listsize/route.tag）
     * @return array found=TRUE 时 {found, tagid, tags, page, pagesize, num, page_url, videolist, cid:0, adlist}；
     *               未命中时 {found:false, reason:'tag_not_found'}；页码越界时 {found:false, reason:'page_not_found'}
     */
    public static function buildDetail($tagid, $page, $conf)
    {
        $pagesize = max(1, min(100, (int)$conf['pagesize']));
        $tags = \App\Service\Content\TagService::readByIdCache($tagid);
        if (empty($tags)) {
            return array('found' => false, 'reason' => 'tag_not_found');
        }
        $tags['count'] = \App\Service\Content\ArticleTagService::visibleCount((int)$tagid);
        if ($tags['count'] === 0) return array('found' => false, 'reason' => 'tag_not_found');

        $page_url = url($conf['route']['tag'] . '-' . $tagid . '-{page}', array());
        $num = $tags['count'] > $pagesize * $conf['listsize'] ? $pagesize * $conf['listsize'] : $tags['count'];
        // 越界页 404（与首页/频道/列表同口径），不再钳到末页重复输出
        $page = max(1, intval($page));
        if (page_out_of_range($page, $num, $pagesize)) return array('found' => false, 'reason' => 'page_not_found');

        $videolist = \App\Service\Content\RelationService::buildTagMixedList($tagid, $tags['name'], $page, $pagesize);

        return array(
            'found' => true,
            'tagid' => $tagid,
            'tags' => $tags,
            'page' => $page,
            'pagesize' => $pagesize,
            'num' => $num,
            'page_url' => $page_url,
            'videolist' => $videolist,
            'cid' => 0,
            'adlist' => AdService::forArea('tag'),
        );
    }
}
