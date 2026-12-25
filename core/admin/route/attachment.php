<?php
!defined('DEBUG') and exit('Access Denied.');
FALSE === group_access($gid, 'manageset') and message(1, lang('user_group_insufficient_privilege'));
$action = param(1, 'list');
$attachment_revision = substr(hash_file('sha256', APP_PATH.'static/js/attachment.js'), 0, 16);
if ($method === 'POST') {
    $submitted_token = admin_param_text('safe_token', '');
    $next_token = bull_token_verify($uid, $submitted_token, 'admin_attachment');
    if ($next_token === false) admin_bull_token_guard($uid, 'admin_attachment', $submitted_token);
    // Verification rotates the session token. Send it before releasing the session lock,
    // including on operation failures, so long-running AJAX chains keep a valid token.
    header('X-NNCMS-CSRF-Token: ' . $next_token);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-NNCMS-Attachment-Revision: '.$attachment_revision);
    try {
        // Read original POST values: global HTML escaping must not alter FTP credentials.
        $input = array_intersect_key($_REQUEST, $_POST);
        $op = admin_param_text('op', '');
        $id = admin_param_int('id');
        $current_ui = admin_param_int('ui_protocol') >= 3;
        $input['legacy_states'] = !$current_ui;
        if ($current_ui && admin_param_text('ui_revision','') !== $attachment_revision) {
            echo json_encode(['code'=>1,'refresh'=>true,'message'=>'附件页面已更新，请刷新页面并恢复原任务，进度已保留'],JSON_UNESCAPED_UNICODE);
            exit;
        }
        switch ($op) {
            case 'save':
                if (intval($gid) !== 1) {
                    $submittedBackend = isset($input['backend']) ? trim((string)$input['backend']) : '';
                    $storedStorage = \App\Service\System\AttachmentStorage::settings();
                    $touchesFtp = ($submittedBackend === 'ftp') || (($storedStorage['backend'] ?? 'local') === 'ftp');
                    if (!$touchesFtp) {
                        // 非超管页面上 host/user/password/public_url 均为空，仅当显式填入这些 FTP 凭据字段时才视为尝试改 FTP；
                        // 不再拿已脱敏的默认值 port/directory/passive/tls/timeout 比对存储值（既消除布尔探测，也不误杀 local_url 保存）。
                        foreach (['host', 'user', 'password', 'public_url'] as $fk) {
                            if (array_key_exists($fk, $input) && trim((string)$input[$fk]) !== '') {
                                $touchesFtp = true;
                                break;
                            }
                        }
                    }
                    if ($touchesFtp) {
                        throw new \RuntimeException('仅超级管理员可配置或修改 FTP 远程存储');
                    }
                    // 非超管仅允许更新 local_url，彻底阻断借 backend=local 篡改隐藏 FTP 参数
                    $input = ['backend' => 'local', 'local_url' => (string)($input['local_url'] ?? '')];
                } else {
                    $input = \App\Service\System\AttachmentStorage::fromForm($input);
                }
                \App\Service\System\AttachmentStorage::save($input);
                $result = ['message'=>'存储设置已保存，已有图片不会自动迁移'];
                break;
            case 'probe':
                if (intval($gid) !== 1) {
                    throw new \RuntimeException('仅超级管理员可测试 FTP 远程连接');
                }
                $result = ['message'=>\App\Service\System\AttachmentStorage::probe(\App\Service\System\AttachmentStorage::fromForm($input), !empty($_POST['upload']))];
                break;
            case 'preview':
                if (intval($gid) !== 1 && trim((string)($input['target'] ?? '')) === 'ftp') {
                    throw new \RuntimeException('仅超级管理员可预览或发起 FTP 远程同步任务');
                }
                $result = \App\Service\System\AttachmentJobService::preview($input);
                break;
            case 'create':
                if (intval($gid) !== 1 && trim((string)($input['target'] ?? '')) === 'ftp') {
                    throw new \RuntimeException('仅超级管理员可发起 FTP 远程同步任务');
                }
                $result = \App\Service\System\AttachmentJobService::create($input);
                break;
            case 'step':
                if (intval($gid) !== 1) {
                    \App\Service\System\AttachmentSchema::ensure();
                    $jobOptRaw = \App\Service\System\AttachmentSchema::sql('SELECT options FROM ' . \App\Service\System\AttachmentSchema::table('attachment_jobs') . ' WHERE id=?', [$id])->fetchColumn();
                    $jobOpt = is_string($jobOptRaw) ? json_decode($jobOptRaw, true) : null;
                    if (($jobOpt['target'] ?? '') === 'ftp') {
                        throw new \RuntimeException('仅超级管理员可操作 FTP 远程同步任务');
                    }
                }
                $result = \App\Service\System\AttachmentJobService::step($id);
                break;
            case 'status':
                if (intval($gid) !== 1) {
                    \App\Service\System\AttachmentSchema::ensure();
                    $jobOptRaw = \App\Service\System\AttachmentSchema::sql('SELECT options FROM ' . \App\Service\System\AttachmentSchema::table('attachment_jobs') . ' WHERE id=?', [$id])->fetchColumn();
                    $jobOpt = is_string($jobOptRaw) ? json_decode($jobOptRaw, true) : null;
                    if (($jobOpt['target'] ?? '') === 'ftp') {
                        throw new \RuntimeException('仅超级管理员可查看 FTP 远程同步任务');
                    }
                }
                $result = \App\Service\System\AttachmentJobService::status($id);
                break;
            case 'details':
                if (intval($gid) !== 1) {
                    \App\Service\System\AttachmentSchema::ensure();
                    $jobOptRaw = \App\Service\System\AttachmentSchema::sql('SELECT options FROM ' . \App\Service\System\AttachmentSchema::table('attachment_jobs') . ' WHERE id=?', [$id])->fetchColumn();
                    $jobOpt = is_string($jobOptRaw) ? json_decode($jobOptRaw, true) : null;
                    if (($jobOpt['target'] ?? '') === 'ftp') {
                        throw new \RuntimeException('仅超级管理员可查看 FTP 远程同步任务明细');
                    }
                }
                $result = \App\Service\System\AttachmentJobService::details($id,$input);
                break;
            case 'references': $result = \App\Service\System\AttachmentService::references($id); break;
            case 'pause': case 'resume': case 'stop': case 'retry':
                if (intval($gid) !== 1) {
                    \App\Service\System\AttachmentSchema::ensure();
                    $jobOptRaw = \App\Service\System\AttachmentSchema::sql('SELECT options FROM ' . \App\Service\System\AttachmentSchema::table('attachment_jobs') . ' WHERE id=?', [$id])->fetchColumn();
                    $jobOpt = is_string($jobOptRaw) ? json_decode($jobOptRaw, true) : null;
                    if (($jobOpt['target'] ?? '') === 'ftp') {
                        throw new \RuntimeException('仅超级管理员可操控 FTP 远程同步任务');
                    }
                }
                $result = \App\Service\System\AttachmentJobService::control($id,$op,admin_param_int('item_id'));
                break;
            case 'delete':
                if (intval($gid) !== 1) {
                    \App\Service\System\AttachmentSchema::ensure();
                    $assetBackend = \App\Service\System\AttachmentSchema::sql('SELECT backend FROM ' . \App\Service\System\AttachmentSchema::table('attachments') . ' WHERE id=?', [$id])->fetchColumn();
                    if ($assetBackend === 'ftp') {
                        throw new \RuntimeException('仅超级管理员可删除 FTP 远程附件');
                    }
                }
                $result = \App\Service\System\AttachmentService::delete($id);
                break;
            case 'overview':
                $result = \App\Service\System\AttachmentJobService::overview($input);
                if (intval($gid) !== 1 && isset($result['jobs']) && is_array($result['jobs'])) {
                    $result['jobs'] = array_values(array_filter($result['jobs'], static fn($j) => (($j['options']['target'] ?? '') !== 'ftp')));
                }
                break;
            default: throw new \InvalidArgumentException('操作无效');
        }
        if (!in_array($op,['preview','step','status','details','references','overview'],true)) admin_audit_log('attachment_'.$op, ['id'=>$id]);
        if (!$current_ui) {
            // Tabs opened before the reuse state was introduced know only "skipped".
            // Preserve their progress totals and labels until the page is refreshed.
            $legacy = static function ($value) use (&$legacy) {
                if (!is_array($value)) return $value;
                if (($value['state']??'') === 'reused') $value['state']='skipped';
                if (isset($value['counts']['reused'])) {
                    $value['counts']['skipped'] += $value['counts']['reused'];
                    $value['counts']['reused']=0;
                    $value['work_total']=$value['total'];
                }
                foreach ($value as $key=>$item) if (is_array($item)) $value[$key]=$legacy($item);
                return $value;
            };
            $result=$legacy($result);
        }
        echo json_encode(['code'=>0,'data'=>$result],JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (\Throwable $e) {
        xn_log('attachment operation failed: '.$e->getMessage(),'attachment_error');
        echo json_encode(['code'=>1,'message'=>$e instanceof \PDOException ? '数据库操作失败，请查看服务器日志' : $e->getMessage()],JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}
$safe_token = bull_token_set($uid, 'admin_attachment');
$storage = \App\Service\System\AttachmentStorage::settings();
$attachment_data = \App\Service\System\AttachmentJobService::overview([]);
if (intval($gid) !== 1) {
    // 非超管不暴露超管配置的 FTP 服务器元数据、FTP 任务及图片机器凭据
    $storage['host'] = '';
    $storage['port'] = 21;
    $storage['user'] = '';
    $storage['directory'] = '/';
    $storage['public_url'] = '';
    $storage['passive'] = true;
    $storage['tls'] = false;
    $storage['keep_local'] = true;
    $storage['timeout'] = 15;
    $storage['has_password'] = false;
    if (isset($attachment_data['jobs']) && is_array($attachment_data['jobs'])) {
        $attachment_data['jobs'] = array_values(array_filter($attachment_data['jobs'], static fn($j) => (($j['options']['target'] ?? '') !== 'ftp')));
    }
}
// 用单独的变量，不改写全局 $catelist（公共头尾模板也会读它）
$attach_catelist = cate_list_cache();
is_array($attach_catelist) || $attach_catelist = [];
// 单页（category=2）没有视频和文章，不作为筛选项。
$attach_catelist = array_filter($attach_catelist, static fn($c) => 2 !== (int)($c['category'] ?? 0));
$header = ['title'=>'附件管理'];
include _include(ADMIN_PATH . 'html/attachment.html');
