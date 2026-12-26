<?php
!defined('DEBUG') and exit('Access Denied.');

// hook admin_task_start.php
// 本页渲染含 api.php/cron 完整调度 URL（token 敏感）与服务器信息，可见性收紧到配置域（原 managevod 过宽；安全修复）
FALSE === group_access($gid, 'manageset') and message(1, lang('user_group_insufficient_privilege'));
$action = param(1, 'list');
if ('GET' == $method) {
    extract(\App\Service\Admin\TaskManageService::listPage($uid, intval($gid)), EXTR_SKIP);
    include _include(ADMIN_PATH . 'html/task.html');
} elseif ('POST' == $method) {
    $type = admin_param_int('type');
    if (1 == $type) {
        // 会把全部采集源加入队列，等同发起采集
        FALSE === group_access($gid, 'manageapi') and message(1, lang('user_group_insufficient_privilege'));
        $result = \App\Service\Admin\TaskManageService::cronRunOnce($uid);
        message($result['code'], $result['message']);
    } elseif (2 == $type) {
        // 队列化：手动执行采集队列（最多 20 条）
        $result = \App\Service\Admin\TaskManageService::queueRunOnce($uid, intval($gid));
        message($result['code'], $result['message']);
    } else {
        message(-1, lang('parameter_error'));
    }
}

