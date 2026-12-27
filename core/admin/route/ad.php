<?php
!defined('DEBUG') and exit('Access Denied.');

// hook admin_ad_start.php
FALSE === group_access($gid, 'managead') and message(-1, lang('user_group_insufficient_privilege')); // 先校验广告管理权限门禁，再检测表结构
if (!db_find_table($db->tablepre . 'ad')) {
    message(-1, '缺少数据表 ad（新装使用 core/install/install.sql）。老库请手动执行建表 SQL：'
        . 'CREATE TABLE `' . $db->tablepre . 'ad` ('
        . '`id` int(11) unsigned NOT NULL AUTO_INCREMENT,'
        . '`name` varchar(128) NOT NULL DEFAULT \'\','
        . '`url` varchar(255) NOT NULL DEFAULT \'\','
        . '`img_url` varchar(255) NOT NULL DEFAULT \'\','
        . '`area` varchar(32) NOT NULL DEFAULT \'\','
        . '`add_time` int(11) unsigned NOT NULL DEFAULT 0,'
        . '`end_time` int(11) unsigned NOT NULL DEFAULT 0,'
        . 'PRIMARY KEY (`id`), KEY `area` (`area`), KEY `add_time` (`add_time`), KEY `end_time` (`end_time`)'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;');
}
$action = param(1, 'list');
if ('GET' == $method) {
    extract(\App\Service\Admin\AdManageService::listPage(intval($uid)), EXTR_SKIP); // S-4：防覆盖路由局部变量
    include _include(ADMIN_PATH . 'html/ad.html');
} elseif ('POST' == $method) {
    $type = param('type', 0);
    if (1 == $type) {
        $result = \App\Service\Admin\AdManageService::create(intval($uid), $time);
        message($result['code'], $result['message']);
    } elseif (2 == $type) {
        $result = \App\Service\Admin\AdManageService::update(intval($uid), $time);
        message($result['code'], $result['message']);
    } elseif (3 == $type) {
        $result = \App\Service\Admin\AdManageService::uploadImage(intval($uid), $time, $conf);
        message(0, array('url' => $result['url']));
    } elseif (4 == $type) {
        $result = \App\Service\Admin\AdManageService::toggleAutoInject(intval($uid));
        message($result['code'], $result['message']);
    } elseif (0 == $type) {
        \App\Service\Admin\AdManageService::delete(intval($uid));
        message(0, lang('delete_successfully'));
    } else {
        message(-1, lang('data_malformation')); // 不认识的操作不能落到删除上
    }
}

