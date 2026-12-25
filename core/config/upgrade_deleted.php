<?php
/**
 * 历史版本已移除的旧文件路径清单（相对于站点根目录 APP_PATH）。
 * 在线升级（CloudOpsService::updateDown -> UpgradeDeployService::applyDirectory）时，
 * 若目标站点磁盘仍残留下列旧文件且新升级包中已不包含该路径，将在同一升级事务内先备份再清理（回滚时自动还原）。
 */
return array(
    'static/live/player.html',
    'plugins/live/bootstrap.php',
    'plugins/live/conf.json',
    'plugins/live/install.php',
    'plugins/live/setting.php',
    'plugins/live/uninstall.php',
    'plugins/live/hook/head_nav_end.php',
    'plugins/live/hook/index_route_default.php',
    'plugins/live/player/player.html',
    'plugins/live/player/assets/artplayer.js',
    'plugins/live/player/assets/flv.min.js',
    'plugins/live/player/assets/hls.min.js',
    'plugins/live/route/live.php',
    'plugins/live/template/.htaccess',
    'plugins/live/template/live.html',
    'core/model/vod_elastic.php',
    'core/app/Service/Content/ContentRelationService.php',
    'core/app/Service/Content/SearchHotService.php',
    'core/app/Service/Content/TagWorkflowService.php',
    'core/app/Service/Front/FrontArtService.php',
    'core/app/Service/Front/FrontCategoryService.php',
    'core/app/Service/Front/FrontDanmuService.php',
    'core/app/Service/Front/FrontIndexService.php',
    'core/app/Service/Front/FrontListService.php',
    'core/app/Service/Front/FrontMemberService.php',
    'core/app/Service/Front/FrontPlayService.php',
    'core/app/Service/Front/FrontSearchService.php',
    'core/app/Service/Front/FrontSitemapService.php',
    'core/app/Service/Front/FrontTagService.php',
    'core/app/Service/Front/FrontTypeService.php',
    'core/app/Service/Front/FrontUserService.php',
    'core/app/Service/Front/FrontVodService.php',
);
