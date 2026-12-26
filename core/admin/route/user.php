<?php
!defined('DEBUG') and exit('Access Denied.');

// hook admin_user_start.php
FALSE === group_access($gid, 'manageuser') and message(1, lang('user_group_insufficient_privilege'));
$action = param(1, 'list');
$system_group = array(0, 1, 2); 
switch ($action) {
    case 'list':
        $filters = array(
            'page' => param('page', 1),
            'srchtype' => param('srchtype'),
            'keyword' => admin_param_text('keyword', '', 100),
        );
        extract(\App\Service\Admin\UserManageService::listPage($filters, $grouplist, $uid), EXTR_SKIP);
        include _include(ADMIN_PATH . 'html/user_list.html');
        break;
    case 'create': 
        if ('GET' == $method) { 
            FALSE === group_access($gid, 'managecreateuser') and message(1, lang('user_group_insufficient_privilege'));
            extract(\App\Service\Admin\UserManageService::createPage($grouplist, $uid), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/user_create.html');
        } elseif ('POST' == $method) {
            \App\Service\Admin\UserManageService::create($uid, $gid, $longip, $time);
            message(0, lang('create_successfully'));
        }
        break;
    case 'update':
        $_uid = param('uid', 0);
        if ('GET' == $method) {
            FALSE === group_access($gid, 'manageupdateuser') and message(1, lang('user_group_insufficient_privilege'));
            // 表单会显示邮箱等资料，与保存时同一判断；账号不存在时由 updatePage() 提示
            $_target = \App\Service\Account\UserService::read($_uid);
            if (!empty($_target) && !\App\Service\Admin\UserManageService::canManageTargetUser(intval($uid), intval($gid), $_target, false)) {
                message(1, lang('user_group_insufficient_privilege'));
            }
            extract(\App\Service\Admin\UserManageService::updatePage($_uid, $grouplist, $uid), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/user_update.html');
        } elseif ('POST' == $method) {
            try {
                \App\Service\Admin\UserManageService::update($_uid, $uid, $gid);
            } catch (\DomainException $e) {
                message(1, $e->getMessage());
            }
            message(0, lang('update_successfully'));
        }
        break;
    case 'delete':
        if ('POST' != $method) message(-1, lang('method_error'));
        $_uid = param('uid', 0);
        \App\Service\Admin\UserManageService::delete($_uid, $uid, $gid);
        message(0, lang('delete_successfully'));
        break;
     case 'group_list': 
        if ('GET' == $method) { 
            extract(\App\Service\Admin\UserManageService::groupListPage($grouplist, $system_group, $uid, intval($gid)), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/user_group_list.html');
        } elseif ('POST' == $method) {
            try {
                $saved = \App\Service\Admin\UserManageService::saveGroups($grouplist, $system_group, $uid, $gid);
            } catch (\DomainException $e) {
                message(1, $e->getMessage());
            }
            FALSE === $saved and message(-1, lang('save_failed'));
            message(0, lang('save_successfully'));
        }
        break;
    case 'group_update':
        $_gid = param('gid', 0);
        if ('GET' == $method) {
            extract(\App\Service\Admin\UserManageService::groupUpdatePage($_gid, $uid, $gid), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/user_group_update.html');
        } elseif ('POST' == $method) {
            FALSE === \App\Service\Admin\UserManageService::updateGroup($_gid, $uid, $gid) and message(-1, lang('update_failed'));
            message(0, lang('edit_successfully'));
        }
        break; 
    default:
        message(-1, lang('data_malformation'));
        break;
}
// hook admin_user_end.php

