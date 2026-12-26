<?php
!defined('DEBUG') and exit('Access Denied.');

// hook admin_hot_start.php
FALSE === group_access($gid, 'managehot') and message(1, lang('user_group_insufficient_privilege'));

$action = param(1, 'search');

if ('GET' == $method) {
    $filters = array(
        'page' => param('page', 1),
        'keyword' => admin_param_text('keyword', '', 100),
    );
    extract(\App\Service\Admin\HotManageService::searchPage($filters, $uid), EXTR_SKIP);
    include _include(ADMIN_PATH . 'html/hot_search.html');
    exit;
}

if ('POST' == $method) {
    $type = admin_param_int('type');
    if (1 == $type) {
        $deleted = \App\Service\Admin\HotManageService::delete($uid);
        FALSE === $deleted and message(-1, lang('delete_failed'));
        0 === $deleted and message(-1, '该热门搜索不存在或已被删除，请刷新列表');
        message(0, lang('delete_successfully'));
    } elseif (2 == $type) {
        FALSE === \App\Service\Admin\HotManageService::truncate($uid) and message(-1, lang('delete_failed'));
        message(0, '已清空');
    } else {
        message(-1, lang('parameter_error'));
    }
}

