<?php
namespace App\Service\Collection\Traits;

/**
 * 云端异步采集控制（从 ApiExecutionService 拆分）
 */
trait ApiCloudRsyncTrait
{
    /**
     * 后台异步采集动作分发（start/stop/restart/see/seeall）
     */
    public static function rsync(string $type, string $from_code): array
    {
        switch ($type) {
            case 'start':
                admin_audit_log('api_rsync_start', array('code' => $from_code));
                return array('mode' => 'redirect', 'msg' => self::rsyncMsg(self::rsyncStart($from_code), '启动'));
            case 'stop':
                admin_audit_log('api_rsync_stop', array('code' => $from_code));
                return array('mode' => 'redirect', 'msg' => self::rsyncMsg(self::rsyncStop($from_code), '停止'));
            case 'restart':
                admin_audit_log('api_rsync_restart', array('code' => $from_code));
                return array('mode' => 'redirect', 'msg' => self::rsyncMsg(self::rsyncRestart($from_code), '重启'));
            case 'see':
                return array('mode' => 'view', 'res' => self::rsyncInfoCode($from_code));
            case 'seeall':
                return array('mode' => 'view', 'res' => self::rsyncInfo($from_code));
            default:
                return array('mode' => 'none');
        }
    }

    /**
     * 异步动作结果消息：原实现 `$r['msg'] ?? ''` —— 失败路径（未配采集源、源站页数取不到、
     * 商店不可达/任务不存在）全部回空串，后台只是"静默跳回去"，看起来像按钮没反应。改为始终有话可说。
     */
    private static function rsyncMsg($r, string $action): string
    {
        if (is_array($r) && !empty($r['msg'])) return (string)$r['msg'];
        return $action . '失败：商店无响应或任务不存在（请检查 cloud_api 配置与商店 rsync 端点/worker）';
    }

    /** 模态框操作：暂停复用云端保留断点的 stop，启动会从断点继续。 */
    public static function cloudAction(string $action, string $code): array
    {
        if (!in_array($action, ['register','start','pause','stop','status'], true)
            || !preg_match('/^[A-Za-z0-9_.-]{1,32}$/', $code)) {
            return ['code'=>1, 'message'=>'操作或采集源无效'];
        }
        // 路由已拦一次，这里防止以后新增的入口漏判
        if ($action === 'register' && isset($GLOBALS['gid']) && intval($GLOBALS['gid']) !== 1) {
            return ['code'=>1, 'message'=>'仅超级管理员可执行云端站点注册'];
        }
        $conf = _SERVER('conf');
        if (empty($conf['api'][$code]['api']) || empty($conf['bind'][$code])) {
            return ['code'=>1, 'message'=>'请先选择分类并保存采集配置'];
        }
        if (!outbound_url_safe(url_domain())) {
            return ['code'=>1, 'message'=>'当前站点地址无法供云端访问。请部署到支持海外访问的公网域名后，再注册和使用云端异步采集。'];
        }
        if ($action === 'register') {
            $r = \App\Service\System\CloudOpsService::storeInstallRegister(true);
            admin_audit_log('api_cloud_register', ['ok'=>!empty($r['ok'])]);
            return ['code'=>!empty($r['ok']) ? 0 : 1, 'message'=>!empty($r['ok']) ? '本站已注册到云端，可以启动采集。' : ($r['msg'] ?? '注册失败，请重试')];
        }
        if ($action === 'status') {
            $token = function_exists('store_wire_token') ? (string)store_wire_token() : (string)api_wire_token('api');
            $taskCode = md5($token . $code . 'all');
            $r = self::remoteSyncBase(self::rsyncUrl('tasks', 'status', 'token=' . urlencode($token) . '&code=' . $taskCode), FALSE);
            if (!is_array($r) || (!isset($r['progress']) && !isset($r['total']))) {
                return ['code'=>1, 'message'=>(string)($r['msg'] ?? '未查询到任务，请先注册并启动采集')];
            }
            return ['code'=>0, 'message'=>'进度已更新', 'task'=>self::normalizeRsyncTask($r, $code)];
        }
        $r = $action === 'start' ? self::rsyncStart($code) : self::rsyncStop($code);
        $msg = is_array($r) ? trim((string)($r['msg'] ?? '')) : '';
        $ok = is_array($r) && (array_key_exists('code', $r)
            ? in_array($r['code'], [0, '0'], true)
            : (bool)preg_match('/^(ok|success|pending|stopped)$/i', $msg));
        admin_audit_log('api_cloud_' . $action, ['source'=>$code, 'ok'=>$ok]);
        $labels = ['start'=>'已请求启动，已有断点时将继续采集。', 'pause'=>'已请求暂停，请查看进度确认任务状态。', 'stop'=>'已请求停止，请查看进度确认任务状态。'];
        if ($ok && $action === 'start' && $msg === 'running') {
            return ['code'=>0, 'message'=>'已启动采集，云端已确认任务状态为「采集中」。'];
        }
        if ($ok && $action !== 'start' && ($msg === '任务已停止' || strcasecmp($msg, 'stopped') === 0)) {
            return ['code'=>0, 'message'=>$action === 'pause' ? '已暂停采集，当前页处理结束后停下，可从断点继续。' : '已停止采集，云端保留断点，可从任务详情继续。'];
        }
        return ['code'=>$ok ? 0 : 1, 'message'=>$ok ? $labels[$action] : ($msg !== '' ? $msg : '云端未确认操作，请稍后重试或查看进度')];
    }

    /**
     * 异步任务行归一（真机实测形状差异）。
     *
     * 商店两个 status 视图**形状不同**，而模板只按一种写：
     *   列表 `?api=rsync/status&token=`        → `[{id,token,`**`From_code`**`,page,`**`count`**`,progress,`**`status`**`,fail,last_error}]`
     *   单个 `?api=rsync/status&token=&code=`  → `{progress,`**`msg`**`(=状态),`**`total`**`(=总页数),fail,last_error}`
     * 后果：`seeall` 的「资源来源」列恒空（大小写不符）；`see` 的 总页数=0、剩余页为负、状态列空白，
     * 且单任务对象被 `foreach` 当列表遍历 ⇒ 渲染出一堆垃圾行。这里统一成模板认识的形状。
     */
    private static function normalizeRsyncTask($row, string $code = ''): array
    {
        if (!is_array($row)) return array();
        return array(
            'from_code'  => (string)($row['from_code'] ?? ($row['From_code'] ?? $code)),
            'progress'   => intval($row['progress'] ?? 0),
            'count'      => intval($row['count'] ?? ($row['total'] ?? 0)),
            'status'     => (string)($row['status'] ?? ($row['msg'] ?? '')),
            'fail'       => intval($row['fail'] ?? 0),
            'last_error' => (string)($row['last_error'] ?? ''),
            'page'       => intval($row['page'] ?? 1),
        );
    }


    /**
     * 启动云端异步采集任务：读分页书签（pageBookmarkKey，越界钳回 1）+ apiPageCount 取全量总页数，
     * 以 taskCode=md5(token.源码.'all') 请求商店 rsync/start（空 h = 不限窗口，与 count 同口径，
     * 窗口化改造要求见体内注释）。所有失败路径都返回带 msg 的数组（不再回 FALSE/空 ⇒ 后台静默）。
     * @param string $code 采集源编码（conf['api'] 的键）
     * @return array 商店响应（已确认的 running 归一为业务码 0），或本地错误消息
     */
    public static function rsyncStart(string $code)
    {
        $conf = _SERVER('conf');
        // token 派生化：出网 URL 一律用 api_wire_token（auth_key 不再出现在 URL/日志/云端存储）
        $token = function_exists('store_wire_token') ? (string)store_wire_token() : (string)api_wire_token('api');
        $fromCode = $code;
        $encodeurl = isset($conf['api'][$code]['api']) ? $conf['api'][$code]['api'] : '';
        // 修复：失败路径给**明确文案**（原返回 FALSE/array() ⇒ 后台静默跳回，像按钮没反应）
        if ('' === $encodeurl) {
            return array('msg' => '该采集源尚未加入本站（请先「一键采集」后再启动异步采集）');
        }
        // 上线前审计修复（H-A1）：$code 直拼缓存键与全站共享键空间碰撞，统一加前缀。
        // 发布前检查修复（A-6）：键口径收敛 pageBookmarkKey()（原此处丢 'pg' 后缀与写侧失配=续页恒空）
        $model = (int)($conf['api'][$code]['model'] ?? 0);
        $page = (int)cache_get(self::pageBookmarkKey($code, $model === 1 ? 'artpg' : 'pg'));
        $allPage = self::apiPageCount($encodeurl, $model);
        $taskCode = md5($token . $fromCode . 'all');
        if ($allPage != lang('api_err')) {
            // 修复：书签缺失时 cache_get 返回 null，旧实现直接拼出 `page=`（空串）⇒
            // 商店 `param_int('page')` 对"键存在但空"取 (int)''=0 ⇒ 403 `page 必须为正整数`，
            // 后台「异步采集」按钮 100% 失败。商店契约（API.md §6.1）要求 1 ≤ page ≤ count，故此处夹紧。
            if ($page < 1 || $page > (int)$allPage) $page = 1;
            // 口径统一：`apiPageCount()` 用 `h=''` 取的是**全量页数**，故此处**不传 `h`**
            // （商店存空 = 不限窗口），worker 回调时透传空 h ⇒ 每页覆盖范围与 count 同口径。
            // 若日后要把「异步采集」改成按窗口增量（如只拉最近 24h/168h），必须**同时**：
            //   ① 本查询带上 `&h=24`（写进 rsync_tasks.h，worker 回调透传）
            //   ② 用同一个窗口算 count（apiPageCount 需接受 h 参数），否则又会「分母全量/分子窗口」错位。
            $query = http_build_query(array(
                'token' => $token,
                'from_code' => $fromCode,
                'count' => (int)$allPage,
                'page' => (int)$page,
                'code' => $taskCode,
            ));
            $r = self::remoteSyncBase(self::rsyncUrl('api', 'start', $query));
            // 官方启动接口的 code 是回显的任务标识，不能按数字业务码解释。
            if (is_array($r) && is_string($r['msg'] ?? null) && strcasecmp(trim($r['msg']), 'running') === 0) {
                $replyCode = $r['code'] ?? null;
                if (!array_key_exists('code', $r) || $replyCode === $taskCode || in_array($replyCode, [0, '0'], true)) {
                    return ['code'=>0, 'msg'=>'running'];
                }
                return ['code'=>1, 'msg'=>'云端未确认当前任务已启动，请查看进度'];
            }
            return is_array($r) ? $r : array('msg' => '启动失败：商店 rsync 端点无响应');
        }
        return array('msg' => '启动失败：取不到源站总页数（源 API 不可达或返回异常），请确认采集源可用');
    }

    /**
     * 暂停与停止共用商店 rsync/stop。以 HTTP 状态和商店回执共同确认，保留断点。
     * @param string $code 采集源编码
     * @return array 含业务码及可显示消息的动作结果
     */
    public static function rsyncStop(string $code)
    {
        // token 派生化：出网 URL 一律用 api_wire_token（auth_key 不再出现在 URL/日志/云端存储）
        $token = function_exists('store_wire_token') ? (string)store_wire_token() : (string)api_wire_token('api');
        $taskCode = md5($token . $code . 'all');
        $result = self::remoteSyncBase(self::rsyncUrl('api-stop', 'stop', "token=$token&code=$taskCode"), true, $httpStatus);
        $msg = is_string($result['msg'] ?? null) ? trim($result['msg']) : '';
        // 官方 stop 成功只返回中文 msg，旧商店也可能用数字业务码或英文回执。
        $confirmed = $msg === '任务已停止' || preg_match('/^(ok|success|pending|stopped)$/iD', $msg);
        $ok = is_array($result) && (array_key_exists('code', $result) ? in_array($result['code'], [0, '0'], true) : $confirmed);
        if ($httpStatus >= 200 && $httpStatus < 300 && $ok && $msg !== '任务不存在或已结束') {
            return ['code'=>0, 'msg'=>$msg !== '' ? $msg : '停止请求已受理'];
        }
        $error = $msg !== '' && !$confirmed ? $msg : '云端未确认任务停止';
        if ($httpStatus < 200 || $httpStatus >= 300) {
            $error .= $httpStatus ? '（HTTP ' . $httpStatus . '）' : '（未收到商店响应）';
        }
        return ['code'=>1, 'msg'=>$error];
    }

    /**
     * 重启云端异步采集：按 taskCode 请求商店 rsync/restart，并带上 from_code 供商店重建任务。
     * @param string $code 采集源编码
     * @return mixed remoteSyncBase 直传（期望 array；URL 非法/JSON 坏时可为空数组/null）
     */
    public static function rsyncRestart(string $code)
    {
        $conf = _SERVER('conf');
        if (!preg_match('/^[A-Za-z0-9_.-]{1,32}$/', $code)) {
            return array('msg' => '无效的采集源标识');
        }
        // token 派生化：出网 URL 一律用 api_wire_token（auth_key 不再出现在 URL/日志/云端存储）
        $token = function_exists('store_wire_token') ? (string)store_wire_token() : (string)api_wire_token('api');
        $fromCode = $code;
        $taskCode = md5($token . $fromCode . 'all');
        $query = http_build_query(array('token' => $token, 'code' => $taskCode, 'from_code' => $fromCode));
        return self::remoteSyncBase(self::rsyncUrl('api-restart', 'restart', $query));
    }

    /**
     * 异步任务**列表**（`?api=rsync/status&token=`，商店返回 JSON 数组）——归一到模板形状。
     * 无任务/端点异常时返回空数组（保证模板 foreach 安全）。
     */
    public static function rsyncInfo(string $code, int $timeout = 30)
    {
        // token 派生化：出网 URL 一律用 api_wire_token（auth_key 不再出现在 URL/日志/云端存储）
        $token = function_exists('store_wire_token') ? (string)store_wire_token() : (string)api_wire_token('api');
        $status = 0;
        $res = self::remoteSyncBase(self::rsyncUrl('tasks', 'status', "token=$token"), FALSE, $status, $timeout);
        if (!is_array($res)) return array();
        $out = array();
        foreach ($res as $row) {
            $n = self::normalizeRsyncTask($row, $code);
            if (!empty($n)) $out[] = $n;
        }
        return $out;
    }

    /**
     * 异步任务**单条**（`?api=rsync/status&token=&code=`）。
     * 商店返回的是**单个对象** `{progress,msg,total,fail,last_error}`，而模板按列表 foreach ——
     * 直接返回对象会把它当列表遍历出 5 行垃圾；故这里统一包成 1 元素列表并归一键名。
     */
    public static function rsyncInfoCode(string $code)
    {
        // token 派生化：出网 URL 一律用 api_wire_token（auth_key 不再出现在 URL/日志/云端存储）
        $token = function_exists('store_wire_token') ? (string)store_wire_token() : (string)api_wire_token('api');
        $taskCode = md5($token . $code . 'all');
        $res = self::remoteSyncBase(self::rsyncUrl('tasks', 'status', "token=$token&code=$taskCode"), FALSE);
        if (!is_array($res)) return array();
        $n = self::normalizeRsyncTask($res, $code);
        return empty($n) ? array() : array($n);
    }

    /**
     * 云端异步采集基址（B3）：conf['cloud_api']（商店服务端，明文直连）优先；
     * 未配置时回落旧云端加密地址（core_decrypt）。store 模式下端点映射：
     * api→rsync/start、api-stop→rsync/stop、api-restart→rsync/restart、tasks→rsync/status。
     */
    private static function rsyncIsStore()
    {
        $conf = _SERVER('conf');
        return '' !== trim(isset($conf['cloud_api']) ? (string)$conf['cloud_api'] : '');
    }

    /**
     * 云端异步采集基址（B3）：取 conf['cloud_api'] 归一为带尾斜杠的 URL 并做 host 白名单
     * 校验——基址决定 api_wire_token('api') 派生令牌的出网去向（可无鉴权驱动 cron/rsync 写库），
     * scheme 仅放行 http(s)、host 必须等于 cloud_api 主机或其子域（审计 M-A3）。
     * 旧云端 legacy 分支已移除：未配置或校验失败一律 fail-closed 返回空串，调用方据此不发请求。
     * @return string 合法基址（形如 https://host/）；不可用为 ''
     */
    private static function rsyncBase()
    {
        $conf = _SERVER('conf');
        $cloudApi = trim(isset($conf['cloud_api']) ? (string)$conf['cloud_api'] : '');
        // ：legacy 分支（core_decrypt(codes()['rsync']) + 官方域名白名单）已移除——
        // 官方旧云端不再使用；未配 cloud_api 时直接 fail-closed 返回空（云采集不可用是显式的）。
        if ('' === $cloudApi) return '';
        $base = rtrim($cloudApi, '/') . '/';
        $allowedHosts = array(strtolower((string)parse_url($base, PHP_URL_HOST)));
        // 上线前审计修复（M-A3）：出网基址域名白名单——基址决定 api_wire_token('api')
        // 派生的命中去向（可无鉴权驱动 cron/rsync 写库）；白名单=管理员显式配置的 cloud_api 主机。
        // 校验失败 fail-closed 返回空。
        if ('' === trim((string)$base)) return '';
        $u = parse_url((string)$base);
        $scheme = strtolower((string)($u['scheme'] ?? ''));
        $host = strtolower((string)($u['host'] ?? ''));
        if (!in_array($scheme, array('http', 'https'), TRUE) || '' === $host) return '';
        $hostOk = FALSE;
        foreach ($allowedHosts as $allow) {
            if ('' === $allow) continue;
            if ($host === $allow || substr($host, -strlen('.' . $allow)) === '.' . $allow) { $hostOk = TRUE; break; }
        }
        if (!$hostOk) {
            if (function_exists('xn_log')) xn_log('rsync base host not allowed: ' . $host, 'api_rsync_error');
            return '';
        }
        return $base;
    }

    /** 由旧端点路径+查询串构造最终 URL（store 模式映射到 index.php?api=rsync/*，参数零改动） */
    private static function rsyncUrl($legacyPath, $storeEp, $query)
    {
        $base = self::rsyncBase();
        if ('' === trim($base)) return '';
        if (self::rsyncIsStore()) return $base . 'index.php?api=rsync/' . $storeEp . '&' . $query;
        return $base . $legacyPath . '?' . $query;
    }

    /** 明文基址请求（store 模式；来源基址在 fetchJson/fetchVideoJson 内经 core_decrypt 解出后直连） */
    private static function remoteSyncBase($url, bool $allowRepair = TRUE, &$httpStatus = null, int $timeout = 30)
    {
        $httpStatus = 0;
        if ('' === trim((string)$url)) return array();
        $html = https_request($url, '', '', max(1, $timeout), 0, 8 * 1048576, 'cloud', $httpStatus);
        $arr = xn_json_decode($html);
        // token 自愈：仅超级管理员主动触发写操作时允许按当前 auth_key 补登记一次，
        // 避免只读查询或普通子管理员绕过超管门禁触发向云端上报站点地址与令牌。
        if ($allowRepair && is_array($arr) && (!isset($GLOBALS['gid']) || 1 === intval($GLOBALS['gid']))) {
            $msg = is_string($arr['msg'] ?? null) ? trim($arr['msg']) : '';
            if ('' !== $msg && preg_match('#无效 token|站点未启用#u', $msg)) {
                $repair = \App\Service\System\CloudOpsService::storeInstallRegister();
                if (!empty($repair['ok'])) {
                    return self::remoteSyncBase($url, FALSE, $httpStatus, $timeout);
                }
            }
        }
        return $arr;
    }
}
