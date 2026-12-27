<?php
namespace App\Service\Admin;

class SetManageService
{
    use \App\Service\Admin\Traits\SetManageWebsiteTrait;
    use \App\Service\Admin\Traits\SetManagePlayerTrait;
    use \App\Service\Admin\Traits\SetManageDanmuTrait;
    use \App\Service\Admin\Traits\SetManageDomainTrait;
    use \App\Service\Admin\Traits\SetManageEsTrait;
    use \App\Service\Admin\Traits\SetManageThrottleTrait;
    /**
     * 「设置 → 路由」页数据装配（GET 侧，调用点 core/admin/route/set.php case 'route'）。
     * @param array $conf 站点配置（取 conf['route']：路由名 => 别名 映射，直接作表单行）
     * @param int   $uid  当前管理员 uid，用于签发场景令牌 admin_set_route
     * @return array {header:{title}, arrlist: 路由别名映射, safe_token: string|FALSE（用户不存在时 bull_token_set 回 FALSE）}
     *         返回的数组供路由层 extract(..., EXTR_SKIP) 注入模板变量
     */
    public static function routePage(array $conf, int $uid): array
    {
        return array(
            'header' => array(
                'title' => lang('route_set'),
            ),
            'arrlist' => $conf['route'],
            'safe_token' => bull_token_set($uid, 'admin_set_route'),
        );
    }

    /**
     * 保存路由别名（POST）：先 verifyToken 复核场景令牌 admin_set_route（不通过即 message 终止，fail-closed），
     * 再把 $_POST['data'] 原样交 ConfigRuntimeService::saveRoutes() 写入 **KV 运行时配置层**
     * （config_runtime_set_values，不物理改写 config.php）。
     * ⚠ 取参用 _POST() 而非 admin_param_*：不做转义也不做类型归一，值形态完全由表单决定。
     * ⚠ 历史缺陷（已修）：底层曾按「行数组（每行含 id/rank）」消费表单，而 set_route.html 提交的是
     *   `data[路由名]=别名` 扁平映射 ⇒ PHP 8 下 TypeError，路由页保存 100% 失败。
     *   现底层已改为按扁平映射处理（白名单既有键 + xn_safe_word 归一别名），本处只负责取参与门禁。
     * _POST('data') 是**原始未转义值**（见 core/func/globals.php），可能缺失或根本不是数组
     *   （`data=x` 或 `data[k][]=v` 形态）——底层形参是 array，直传会 TypeError，故本处判型兜底。
     * @param int $uid 当前管理员 uid
     * @return array {code: 0, message: string}——失败口径沿用同族：底层 success=false 时
     *         message(-1, msg) 直接输出提示页并 exit（本方法不返回）
     */
    public static function saveRoutes(int $uid): array
    {
        self::verifyToken($uid, 'admin_set_route');
        $post = _POST('data');
        $result = ConfigRuntimeService::saveRoutes(is_array($post) ? $post : array());
        if (empty($result['success'])) {
            return array('code' => -1, 'message' => $result['msg']);
        }
        return array('code' => 0, 'message' => $result['msg']);
    }

    /**
     * 「设置 → 运行状态」页数据装配（GET，只读页无写操作 ⇒ 不带 safe_token）。
     * @param array $conf 站点配置（透传给 layersInfo() 读 cache.multi）
     * @return array {header:{title}, input:{op: HTML 提示条字符串}}；该 HTML 由 layersInfo() 生成，
     *         内容仅含配置里的驱动名与固定文案，模板侧按原样输出（属既有「后台可渲染 HTML」口径）
     */
    public static function opPage(array $conf): array
    {
        return array(
            'header' => array(
                'title' => lang('set_op'),
            ),
            'input' => array(
                'op' => self::layersInfo($conf),
            ),
        );
    }

    /**
     * 「设置 → 伪静态」页数据装配（GET）：四个 rewrite 档位单选 + 场景令牌 admin_set_rw。
     * @param array $conf 站点配置（读 url_rewrite_on，缺省 0=默认非静态）
     * @param int   $uid  当前管理员 uid
     * @return array {header:{title}, input:{rewrite: form_radio 生成的 HTML}, safe_token: string|FALSE}
     */
    public static function rewritePage(array $conf, int $uid): array
    {
        $rewrite = array('0' => '默认', '1' => '伪静态1', '2' => '伪静态2', '3' => '伪静态3');
        return array(
            'header' => array(
                'title' => lang('set_rw'),
            ),
            'input' => array(
                'rewrite' => form_radio('rewrite', $rewrite, array_value($conf, 'url_rewrite_on', 0)),
            ),
            'safe_token' => bull_token_set($uid, 'admin_set_rw'),
        );
    }

    /**
     * 保存伪静态档位（POST）：verifyToken(admin_set_rw) → ConfigBootstrapService::saveRewrite()。
     * ⚠ 这一项不走 KV 运行时层：伪静态/站点路径/cookie 域是**启动期配置**（入口在 KV 注入前就要读），
     *   由 ConfigBootstrapService 物理改写 core/config/config.php。入参经 admin_param_int 钳制在 0-3。
     * @param int $uid 当前管理员 uid
     * @return array {code: 0, message: string}（底层 success 键在此被丢弃，失败靠 message()/异常中断表达）
     */
    public static function saveRewrite(int $uid): array
    {
        self::verifyToken($uid, 'admin_set_rw');
        $result = ConfigBootstrapService::saveRewrite(admin_param_int('rewrite', 0, 0, 3));
        return array('code' => empty($result['success']) ? -1 : 0, 'message' => $result['msg']);
    }

    /**
     * 「设置 → 缓存」页数据装配（GET）：两个清理勾选框 + 场景令牌 admin_set_cache。
     * @param int $uid 当前管理员 uid
     * @return array {header:{title}, input:{clear_tmp, clear_cache: form_checkbox HTML}, safe_token: string|FALSE}
     */
    public static function cachePage(int $uid): array
    {
        return array(
            'header' => array(
                'title' => lang('set_cache'),
            ),
            'input' => array(
                'clear_tmp' => form_checkbox('clear_tmp', 1),
                'clear_cache' => form_checkbox('clear_cache'),
            ),
            'safe_token' => bull_token_set($uid, 'admin_set_cache'),
        );
    }

    /**
     * 执行清缓存（POST）：verifyToken(admin_set_cache) → SystemMaintenanceService::clearCache()。
     * 动作（在底层）：清 30 天前排行历史 →（勾选时）cache_truncate + 页缓存版本令牌强制推进 → 重置 website KV 的
     * grouplist 镜像 →（勾选时）rmdir_recusive 删编译产物 → tmpl_prewarm 预热 → 审计 cache_cleanup。
     * @param array $conf 站点配置（仅取 conf['cache_path'] 作为待清理的编译产物目录）
     * @param int   $uid  当前管理员 uid
     * @return array {code: 0, message: string}（底层 clearCache 恒 success=true，本层不透传 success 键）
     */
    public static function clearCache(array $conf, int $uid): array
    {
        self::verifyToken($uid, 'admin_set_cache');
        $result = SystemMaintenanceService::clearCache(
            admin_param_int('clear_tmp'),
            admin_param_int('clear_cache'),
            $conf['cache_path']
        );
        return array('code' => 0, 'message' => $result['msg']);
    }

    /**
     * 「设置 → 系统升级」页数据装配（GET）。只读缓存和本地文件，不联网：商店连不上时页面一样能马上打开，
     * 检查结果过期时由 upgrade-check.js 在页面打开后异步刷新（见 upgradeCheck）。
     * @param int    $uid     当前管理员 uid（签发场景令牌 admin_set_upgrade）
     * @param string $version 当前版本
     * @param array  $conf    站点配置
     * @return array {header:{title}, input:{safe_token: form_hidden HTML}, upgrade:{view, env, status, docker}}
     */
    public static function upgradePage(int $uid, string $version, array $conf): array
    {
        $info = \App\Service\System\CloudOpsService::updateInfo();
        return array(
            'header' => array(
                'title' => '系统升级',
            ),
            'input' => array(
                'safe_token' => form_hidden('safe_token', bull_token_set($uid, 'admin_set_upgrade')),
            ),
            'upgrade' => array(
                'view' => \App\Service\System\CloudOpsService::updateView($info, $version),
                'env' => \App\Service\System\UpgradeStatusService::environment($conf, $info),
                'status' => \App\Service\System\UpgradeStatusService::overview((string)$conf['cache_path'], APP_PATH),
                'docker' => \App\Service\System\UpgradeStatusService::dockerDeploy(),
            ),
        );
    }

    /**
     * 检查有没有新版本（GET set-upgrade&op=check）。上次的结果没过期时直接返回它，$force=true 时一定问一次商店。
     * @return array {code:0, message, update: CloudOpsService::updateView(), env: UpgradeStatusService::environment()}
     */
    public static function upgradeCheck(bool $force, string $version, array $conf): array
    {
        $info = \App\Service\System\CloudOpsService::checkUpdate($force);
        return array(
            'code' => 0,
            'message' => '',
            'update' => \App\Service\System\CloudOpsService::updateView($info, $version),
            'env' => \App\Service\System\UpgradeStatusService::environment($conf, $info),
        );
    }

    /** 升级进度、锁和中断状态（GET set-upgrade&op=status）。@return array {code:0} + UpgradeStatusService::overview() */
    public static function upgradeStatus(string $cachePath): array
    {
        return array('code' => 0) + \App\Service\System\UpgradeStatusService::overview($cachePath, APP_PATH);
    }

    /**
     * 执行系统升级（POST）：校验场景令牌 → 向商店确认当下的版本和下载地址 → SystemMaintenanceService::upgrade()。
     * 仅超级管理员可执行，由路由层把守。覆盖全站程序文件，属高危写操作。
     * @param int    $uid       当前管理员 uid
     * @param string $cachePath 编译产物目录（升级后强制清理）
     * @param array  $options   repair / confirm_migration / on_locked，含义见 CloudOpsService::updateDown()
     * @return array {code, message, extra:{reason_code, blocked}} code=0 成功；失败时 message 是可直接展示的多行说明
     */
    public static function upgrade(int $uid, string $cachePath, array $options = array()): array
    {
        self::verifyToken($uid, 'admin_set_upgrade');
        $refused = null;
        if (\App\Service\System\UpgradeStatusService::dockerDeploy()) {
            $refused = array('success' => false, 'msg' => \App\Service\System\UpgradeStatusService::DOCKER_NOTICE . '。站点文件没有改动。', 'reason_code' => 'preflight_blocked', 'blocked' => array());
        } elseif ('' === \App\Service\System\CloudOpsService::storeBase()) {
            $refused = SystemMaintenanceService::upgradeFailure('', 'store_unconfigured', array());
        } else {
            // 页面上的版本可能是几小时前查到的：升级到哪个版本、从哪里下载，一律以商店此刻的回答为准
            $info = \App\Service\System\CloudOpsService::checkUpdate(true);
            if (!$info['ok']) {
                $refused = SystemMaintenanceService::upgradeFailure('', 'download_failed', array(), '商店暂时连不上');
            } elseif ('' === $info['cloud_version'] || '' === $info['down_path']) {
                $refused = SystemMaintenanceService::upgradeFailure('', 'down_path_missing', array());
            }
        }
        $result = $refused ?? SystemMaintenanceService::upgrade($info['cloud_version'], $cachePath, array('down_path' => $info['down_path']) + $options);
        $extra = array('reason_code' => $result['reason_code'], 'blocked' => $result['blocked']);
        if (empty($result['success'])) {
            return array('code' => -1, 'message' => $result['msg'], 'extra' => $extra);
        }
        return array('code' => 0, 'message' => jump($result['msg'], url('set-upgrade', array(), TRUE), 3), 'extra' => $extra);
    }

    /**
     * 「设置 → SEO」页数据装配（GET）：本方法只给标题与场景令牌，页面字段由模板 set_seo.html 自行渲染。
     * @param int $uid 当前管理员 uid（签发场景令牌 admin_set_seo）
     * @return array {header:{title}, safe_token: string|FALSE}
     */
    public static function seoPage(int $uid): array
    {
        return array(
            'header' => array(
                'title' => lang('seo'),
            ),
            'safe_token' => bull_token_set($uid, 'admin_set_seo'),
        );
    }

    /**
     * 保存单页 SEO 三件套（POST）：verifyToken(admin_set_seo) → ConfigRuntimeService::saveSeo()
     * → 写 KV 运行时层 seo[page]（不物理改写 config.php）。
     * 转义口径在底层：$page 走字符集白名单（防属性位逃逸，审计 M-A1），
     * seo_title/seo_key 经 filter_all_html + htmlspecialchars(ENT_QUOTES)，seo_des 经 xn_html_safe + ENT_QUOTES
     * ——前台 <title>/meta 是属性上下文，白名单过滤不处理引号。
     * @param array $conf 站点配置（作为 seo 现值基底，底层 array 合并后整体回写）
     * @param int   $uid  当前管理员 uid
     * @return array {code: 0, message: string}（底层恒 success=true）
     */
    public static function saveSeo(array $conf, int $uid): array
    {
        self::verifyToken($uid, 'admin_set_seo');
        $result = ConfigRuntimeService::saveSeo(
            admin_param_text('page', '', 50),
            admin_param_text('seo_title', '', 255),
            admin_param_text('seo_key', '', 255),
            admin_param_text('seo_des', '', 500),
            $conf
        );
        return array('code' => empty($result['success']) ? -1 : 0, 'message' => $result['msg']);
    }

    /**
     * 地址替换页（可**直接下发替换**，不再只是只读展示）
     *
     * 页面数据：① 商店下发的替换记录（`$nnzs['replist']`，模板侧读取）② 资源站下拉（供替换表单选
     * source_id）③ 场景令牌 `admin_set_rep`（POST 必带，走 admin_bull_token_guard）。
     */
    public static function repPage(int $uid): array
    {
        $conf = (array)_SERVER('conf');
        $storePushOn = (1 === intval($conf['store_push_on'] ?? 0));
        $sources = array();
        if ($storePushOn) {
            $codes = \App\Service\System\CloudOpsService::cloudPayload();
            foreach ((array)($codes['api'] ?? array()) as $code => $v) {
                if (!is_array($v)) continue;
                $sources[] = array(
                    'code' => (string)$code,
                    'id'   => intval($v['id'] ?? 0),
                    'name' => (string)($v['name'] ?? $code),
                );
            }
        }
        $prefillTypeRaw = strtolower(admin_param_text('type', 'play', 10));
        $prefillType = in_array($prefillTypeRaw, array('pic', 'img'), true) ? 'pic' : 'play';
        $prefillOld = trim((string)admin_param_text('old', '', 255));
        $prefillNew = trim((string)admin_param_text('new', '', 255));
        if ($prefillOld !== '' && !\App\Service\Content\DomainReplaceService::validDomain($prefillOld)) {
            $prefillOld = '';
        }
        if ($prefillNew !== '' && !\App\Service\Content\DomainReplaceService::validDomain($prefillNew)) {
            $prefillNew = '';
        }
        return array(
            'header' => array(
                'title' => lang('rep'),
            ),
            'sources' => $sources,
            'store_push_on' => $storePushOn,
            'prefill_type' => $prefillType,
            'prefill_old' => $prefillOld,
            'prefill_new' => $prefillNew,
            'safe_token' => bull_token_set($uid, 'admin_set_rep'),
        );
    }

    /**
     * 执行替换（POST）：站长默认直接替换本站数据库；仅当站点显式开启 store_push_on=1 且勾选上报时才同步上报商店。
     */
    public static function replaceSubmit(int $uid): array
    {
        self::verifyToken($uid, 'admin_set_rep');
        $old = trim((string)admin_param_text('old_domain', '', 255));
        $new = trim((string)admin_param_text('new_domain', '', 255));
        $rawType = strtolower(admin_param_text('type', 'play', 10));
        $type = in_array($rawType, array('pic', 'img'), true) ? 'pic' : 'play';
        $code = admin_param_text('code', '', 32);
        $sid = admin_param_int('source_id', 0, 0);
        $remark = admin_param_text('remark', '', 255);
        $push = admin_param_int('push', 0, 0, 1);
        $reportStore = admin_param_int('report_store', 0, 0, 1);
        $conf = (array)_SERVER('conf');
        $storePushOn = (1 === intval($conf['store_push_on'] ?? 0));
        $timeout = \App\Service\Content\DomainReplaceService::normalizeTimeout(admin_param_int('timeout', 0, 0, 3600));
        if ($storePushOn && $reportStore && '' === $code && $sid <= 0) {
            return array('code' => -1, 'message' => '上报商店时请选择归属资源站');
        }
        if (!\App\Service\Content\DomainReplaceService::validDomain($old)
            || !\App\Service\Content\DomainReplaceService::validDomain($new)) {
            return array('code' => -1, 'message' => '域名格式非法：只允许字母数字点横线，可带端口（不含 http:// 与路径）');
        }
        if (strtolower($old) === strtolower($new)) {
            return array('code' => -1, 'message' => '新旧域名相同，无需替换');
        }

        // 本地立即执行（支持精确主机名及 *.old_domain 子域名匹配）
        $local = \App\Service\Content\DomainReplaceService::run(array(
            'type' => $type, 'old_domain' => $old, 'new_domain' => $new, 'timeout' => $timeout,
        ));
        if (0 !== $local['code']) {
            admin_audit_log('set_rep_submit', array('stage' => 'local_fail', 'type' => $type, 'old' => $old, 'new' => $new, 'msg' => $local['msg']));
            return array('code' => -1, 'message' => '本地替换失败：' . $local['msg']);
        }

        $colLabel = ('play' === $type ? '播放地址 play_url' : '图片地址 pic');
        $localMsg = '本站已替换 ' . intval($local['updated']) . ' 行（' . $colLabel . '：' . $old . ' → ' . $new . '）';

        // 普通站长站点（store_push_on=0）或单行一键替换（report_store=0）：仅执行本站替换，不反向往商店上报
        if (!$storePushOn || !$reportStore) {
            admin_audit_log('set_rep_submit', array(
                'type' => $type, 'old' => $old, 'new' => $new,
                'timeout' => $timeout, 'local_updated' => intval($local['updated']),
            ));
            return array('code' => 0, 'message' => $localMsg);
        }

        // 仅在显式开启 store_push_on=1 且勾选上报商店时执行
        $up = \App\Service\System\CloudOpsService::storeReplaceSubmit(array(
            'source_id' => $sid, 'code' => $code, 'type' => $type,
            'old_domain' => $old, 'new_domain' => $new, 'remark' => $remark, 'push' => $push,
        ));
        admin_audit_log('set_rep_submit', array(
            'source' => $code, 'source_id' => $sid, 'type' => $type, 'old' => $old, 'new' => $new,
            'timeout' => $timeout, 'local_updated' => intval($local['updated']),
            'store_ok' => $up['ok'] ? 1 : 0, 'store_msg' => mb_substr((string)$up['msg'], 0, 200),
        ));
        if (!$up['ok']) {
            return array('code' => 0, 'message' => $localMsg . '；⚠️ 商店上报失败：'
                . ($up['msg'] !== '' ? $up['msg'] : '商店无响应') . '（本站已生效）');
        }
        $tail = !empty($up['data']['pushed']) ? '；商店已开始向其它站点推送' : '（未触发推送，可在商店后台「替换管理」手动推送）';
        return array('code' => 0, 'message' => $localMsg . '；商店已登记：' . ($up['msg'] !== '' ? $up['msg'] : 'ok') . $tail);
    }

    /**
     * 合并商店的两份替换清单（api=replacements 近期窗口、?macapi 全量历史），按发生时间从早到晚排好：
     * a→b、b→c 倒着执行会停在 b。没有时间的记录当作最早，时间相同的保持清单原有顺序。
     * 两份清单大量重叠，每条规则都要扫一遍影片表，重复的只留一次；
     * 但又换回某个域名之后，当初把它换走的规则可以再出现（a→b→a→b 最后要落在 b）。
     * @return array 形如 [['type'=>'play','old_domain'=>'a','new_domain'=>'b'], …]，供 DomainReplaceService::runBatch
     */
    private static function orderedReplaceRules(array $storeRows, array $macRows): array
    {
        $rules = array();
        foreach (array_merge(array_values($storeRows), array_values($macRows)) as $i => $r) {
            if (!is_array($r)) continue;
            $o = trim((string)($r['old_domain'] ?? ($r['old'] ?? '')));
            $n = trim((string)($r['new_domain'] ?? ($r['new'] ?? '')));
            if ($o === '' || $n === '') continue;
            $t = in_array(strtolower((string)($r['type'] ?? 'play')), array('pic', 'img'), true) ? 'pic' : 'play';
            $time = intval($r['created_at'] ?? 0) ?: (strtotime((string)($r['addtime'] ?? '')) ?: 0);
            $rules[] = array('order' => array($time, $i), 'rule' => array('type' => $t, 'old_domain' => $o, 'new_domain' => $n));
        }
        usort($rules, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);
        $merged = array();
        $seen = array();
        foreach (array_column($rules, 'rule') as $rule) {
            $t = $rule['type'];
            $o = strtolower($rule['old_domain']);
            $n = strtolower($rule['new_domain']);
            if (isset($seen[$t][$o][$n])) continue;
            $seen[$t][$o][$n] = true;
            unset($seen[$t][$n]);
            $merged[] = $rule;
        }
        return $merged;
    }

    /**
     * 「一键应用全部云端替换记录」——合并商店 api=replacements 与 ?macapi replist 去重后，按发生先后在本地批量改写
     */
    public static function replacePull(int $uid): array
    {
        self::verifyToken($uid, 'admin_set_rep');
        list($rows, $err) = \App\Service\System\CloudOpsService::storeReplacements();
        if ('' !== $err && (str_contains($err, '验签') || str_contains($err, '签名'))) {
            return array('code' => -1, 'message' => '拉取失败：' . $err);
        }
        $mac = \App\Service\System\CloudOpsService::niuniuzsCodes(FALSE);
        $macRows = (is_array($mac) && isset($mac['replist']) && is_array($mac['replist'])) ? $mac['replist'] : array();
        $merged = self::orderedReplaceRules((array)$rows, $macRows);
        if (empty($merged) && '' !== $err) return array('code' => -1, 'message' => '拉取失败：' . $err);
        if (empty($merged)) return array('code' => 0, 'message' => '当前没有可应用的云端替换记录');
        $timeout = \App\Service\Content\DomainReplaceService::normalizeTimeout(admin_param_int('timeout', 0, 0, 3600));
        $r = \App\Service\Content\DomainReplaceService::runBatch($merged, $timeout);
        $failedCnt = intval($r['failed'] ?? 0);
        $ok = (0 === intval($r['code'] ?? 0) && 0 === $failedCnt);
        admin_audit_log('set_rep_pull', array(
            'rows' => intval($r['rows'] ?? 0), 'applied' => intval($r['applied'] ?? 0),
            'changed' => intval($r['changed'] ?? 0), 'skipped' => intval($r['skipped'] ?? 0),
            'failed' => $failedCnt, 'timeout' => $timeout,
        ));
        if (!$ok) {
            $errMsg = !empty($r['msg']) ? (string)$r['msg'] : ("拉取应用部分失败：失败 {$failedCnt} 条");
            return array('code' => -1, 'message' => $errMsg);
        }
        return array('code' => 0, 'message' => '已拉取 ' . intval($r['rows']) . ' 条替换并应用：命中 ' . intval($r['applied']) . ' 条，'
            . '实际改写 ' . intval($r['changed']) . ' 行' . ($r['skipped'] ? '，跳过非法/无效 ' . intval($r['skipped']) . ' 条' : '')
            . '（时限 ' . $timeout . 's）');
    }

    /**
     * 「设置 → 清空所有数据」确认页数据装配（GET）：勾选框 clear_data 是唯一的执行开关（防误触）。
     * @param int $uid 当前管理员 uid（签发场景令牌 admin_rm）
     * @return array {header:{title:'清空所有数据'}, input:{clear_data: form_checkbox HTML, safe_token: form_hidden HTML}}
     */
    public static function clearDataPage(int $uid): array
    {
        return array(
            'header' => array(
                'title' => '清空所有数据',
            ),
            'input' => array(
                'clear_data' => form_checkbox('clear_data', 1),
                'safe_token' => form_hidden('safe_token', bull_token_set($uid, 'admin_rm')),
                'confirm_word' => form_text('confirm_word', ''),
            ),
        );
    }

    /**
     * 执行全站数据清空（POST）——**破坏性最高**的后台动作：verifyToken(admin_rm) → SystemMaintenanceService::clearAllData()。
     * 底层按 16 表白名单 truncate（内容/分类/标签/会话/排行/缓存），不动 user/group/config/audit；
     * 未勾选 clear_data、或部分表 truncate 失败时底层返回 success=false ⇒ 本层 `message(-1, msg)`
     * 输出提示页并 exit（msg 会带失败表清单）。
     * 逐表 truncate 的结果现已由底层如实上报并聚合进 data_clear 审计的 failed_tables 字段。
     * @param array $conf 站点配置（仅取 conf['cache_path']）
     * @param int   $uid  当前管理员 uid
     * @return array {code: 0, message: string} 仅在成功路径到达
     */
    public static function clearData(array $conf, int $uid): array
    {
        $nextToken = self::verifyToken($uid, 'admin_rm');
        if ('清空' !== trim((string)param('confirm_word', '', FALSE))) {
            return array('code' => 1, 'message' => '请在确认框中输入「清空」两个字后再提交', 'extra' => array('safe_token' => $nextToken));
        }
        $result = SystemMaintenanceService::clearAllData(
            admin_param_int('clear_data', 0, 0, 1),
            $conf['cache_path']
        );
        if (empty($result['success'])) {
            return array('code' => -1, 'message' => $result['msg'], 'extra' => array('safe_token' => $nextToken));
        }
        return array('code' => 0, 'message' => $result['msg']);
    }

/**
     * 「设置 → 密钥轮换」页数据（GET，仅超级管理员；门禁在 route/set.php）。
     * 只展示当前 api 派生令牌的掩码，auth_key 本体不出现在页面。
     * @return array {header, safe_token, api_token_mask, legacy_on}
     */
    public static function authKeyPage(int $uid): array
    {
        $tok = function_exists('api_wire_token') ? (string)api_wire_token('collect') : '';
        $conf = (array)_SERVER('conf');
        return array(
            'header' => array('title' => '更换 auth_key'),
            'safe_token' => bull_token_set($uid, 'admin_authkey'),
            'api_token_mask' => '' === $tok ? '（未配置）' : substr($tok, 0, 4) . str_repeat('*', 24) . substr($tok, -4),
            'legacy_on' => 1 === intval($conf['api_legacy_token'] ?? 0),
        );
    }

    /**
     * 一键更换 auth_key（POST，仅超级管理员；CSRF 场景 admin_authkey；需输入确认词「更换」）。
     * 效果：config.php 写入新的 64 位随机 auth_key（回读校验）⇒ 后台 admin_token、前台免登录令牌、
     * api.php 派生令牌全部失效；同时清空 session/session_data 表，所有已登录会话（含本人）立即下线。
     * 返回新 api 令牌（仅本次显示一次）与后续操作提示。
     * @return array {code, message}
     */
    public static function rotateAuthKey(int $uid): array
    {
        $nextToken = self::verifyToken($uid, 'admin_authkey');
        if ('更换' !== trim((string)param('confirm_word', '', FALSE))) {
            return array('code' => 1, 'message' => '请在确认框中输入「更换」两个字后再提交', 'extra' => array('safe_token' => $nextToken));
        }
        $file = \nncms_runtime_path_w('config.php');
        if (!is_file($file) || !is_writable($file)) {
            return array('code' => 1, 'message' => '更换失败：' . $file . ' 不可写，请检查文件权限（需运行 PHP 的用户可写）', 'extra' => array('safe_token' => $nextToken));
        }
        $newKey = bin2hex(random_bytes(32));
        // M-2 part2：商店关系令牌与 auth_key 解耦——轮换时若本站尚无（或非法）store_report_token
        // 则补生成一枚随机值一并落盘（此后商店身份不随 auth_key 轮换漂移）；已有合法值则保留不动。
        $conf0 = (array)_SERVER('conf');
        $oldKey = (string)($conf0['auth_key'] ?? '');
        $curStoreTok = isset($conf0['store_report_token']) ? (string)$conf0['store_report_token'] : '';
        $vars = array('auth_key' => $newKey);
        $newStoreTok = '';
        if ('' === $curStoreTok || !preg_match('#^[A-Za-z0-9]{16,64}$#', $curStoreTok)) {
            $newStoreTok = bin2hex(random_bytes(16));
            $vars['store_report_token'] = $newStoreTok;
        }
        $r = file_replace_var($file, $vars);
        clearstatcache(TRUE, $file);
        function_exists('opcache_invalidate') && @opcache_invalidate($file, TRUE);
        $check = @include $file;
        if (FALSE === $r || !is_array($check) || !hash_equals($newKey, (string)($check['auth_key'] ?? ''))) {
            return array('code' => 1, 'message' => '更换失败：写入 ' . $file . ' 后回读不一致，auth_key 未变更', 'extra' => array('safe_token' => $nextToken));
        }
        // 当前请求内切到新密钥：派生新的 api 令牌、补登记（如启用了安装上报）都按新值计算
        $conf = (array)_SERVER('conf');
        $conf['auth_key'] = $newKey;
        if ('' !== $newStoreTok) $conf['store_report_token'] = $newStoreTok;
        class_exists('App', FALSE) and \App::set('conf', $conf);
        $_SERVER['conf'] = $conf;
        $GLOBALS['conf'] = $conf;
        // FTP 密码与附件里的存储凭据是用 auth_key 加密的，须趁旧密钥还在手里时换成新密钥加密
        try {
            set_time_limit(0);
            $unreadable = \App\Service\System\AttachmentStorage::rekey($oldKey);
        } catch (\Throwable $e) {
            $unreadable = -1;
            xn_log('attachment credentials re-encryption failed: ' . $e->getMessage(), 'attachment_error');
        }
        $newApi = (string)api_wire_token('collect');
        $newReplace = (string)api_wire_token('replace');
        // 所有会话下线（前台 + 后台）：清空会话表并同步销毁当前请求内存会话与前台免登录 Cookie，防止 shutdown 写回复活
        $s1 = db_truncate('session');
        $s2 = db_truncate('session_data');
        admin_token_clean();
        \App\Service\Account\UserAuthService::tokenClear();
        $_SESSION = array();
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_destroy();
        }
        admin_audit_log('auth_key_rotate', array('uid' => $uid, 'session_cleared' => ($s1 && $s2) ? 1 : 0));
        $reg = '';
        if (!empty($conf['install_report']) && class_exists('\\App\\Service\\System\\CloudOpsService')) {
            $res = \App\Service\System\CloudOpsService::storeInstallRegister(FALSE);
            $reg = !empty($res['ok']) ? "\n已向商店补登记新的采集令牌。" : "\n商店补登记未完成（" . (string)($res['msg'] ?? '') . "），云端采集首次失败时会自动补登记。";
        }
        $msg = 'auth_key 已更换。所有用户与管理员（包括你）都需要重新登录。'
            . "\n新的采集令牌（仅显示这一次）：" . $newApi
            . "\n地址替换专用令牌（仅供超级管理员使用）：" . $newReplace
            . "\n请在采集页面、附件管理中重新复制计划任务命令，替换宝塔中的旧命令。不同用途的令牌不能混用。"
            . ((1 === intval($conf['api_legacy_token'] ?? 0)) ? "\n注意：api_legacy_token=1，旧的「auth_key 原文当 token」用法同样已失效。" : '')
            . (($s1 && $s2) ? '' : "\n会话表清空失败，已登录用户可能要到会话过期才下线。")
            . (0 === $unreadable ? '' : "\n部分 FTP 凭据没能换成新密钥，请到附件管理重新填写并保存 FTP 密码。")
            . $reg;
        return array('code' => 0, 'message' => $msg);
    }

    private static function verifyToken(int $uid, string $scene): string
    {
        $safeToken = param('safe_token');
        return (string)admin_bull_token_guard($uid, $scene, $safeToken);
    }
}
