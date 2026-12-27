<?php
namespace App\Service\Admin;

class SystemMaintenanceService
{
    /**
     * 清缓存执行体（本方法不自带门禁；调用链 route/set.php case 'cache' POST → SetManageService::clearCache，
     * 组权限位 manageset + CSRF 场景 'admin_set_cache'）。
     * 动作序列：清 30 天前排行历史（art/vod）→（可选）cache_truncate + 页缓存版本强制推进（R6-04：
     * 防版本令牌回落 '0' 命中其他 worker 的旧 APCu 条目）→ 重置 website KV 的 grouplist 镜像 →
     * （可选）clearTmpDir 精确删编译产物（保留熔断/锁/签名状态文件）→ tmpl_prewarm 预热（异常仅记 cache_error，不影响返回值）→ 审计。
     * @param int $clear_tmp 1=同时删除编译产物（$cache_path）
     * @param int $clear_cache 1=清空 KV/多层缓存
     * @param string $cache_path 编译产物目录（$conf['cache_path']）
     * @return array{success:true, msg:string} 恒成功（各子步骤内部容错）
     */
    public static function clearCache(int $clear_tmp, int $clear_cache, string $cache_path): array
    {
        global $runtime;
        \App\Service\Content\ArtService::clearTopHistory(30);
        \App\Service\Content\VideoService::clearTopHistory(30);
        $clear_cache and cache_truncate();
        // R6-04：清空缓存会一并清掉版本令牌，若版本回落 '0'，其他 FPM worker 的
        // 旧 APCu 条目（_cv0）可能被重新命中——清空后强制推进一次版本，保持单调失效。
        $clear_cache and function_exists('page_cache_bump') and page_cache_bump(TRUE);
        $clear_cache and $runtime = NULL;
        $g_website = kv_cache_get('website');
        if (!is_array($g_website)) $g_website = array();
        $g_website['grouplist'] = '';
        kv_cache_set('website', $g_website);
        // 精确清编译产物（白名单扩名 + 跳过点文件与 lock_*）：见 AddonService::clearTmpDir() 注释——
        // 曾经的 rmdir_recusive($cache_path) 会连坐删除 .breaker_state.php（含熔断期补偿删除队列）、
        // .addon_hooksigs.json、.sess_col_limits.php 与活动互斥锁。
        $clear_tmp and \App\Service\System\AddonService::clearTmpDir($cache_path);
        // R7-P02：清缓存（尤其删编译产物）后预热模板编译，消除部署/清缓存后
        // 首访与并发首访的模板编译 + 冷渲染尖峰。tmpl_prewarm 为只读渲染，异常不影响清缓存结果。
        if (function_exists('tmpl_prewarm')) {
            try { tmpl_prewarm(false, true); } catch (\Throwable $e) {
                function_exists('xn_log') and xn_log('tmpl_prewarm after clearCache failed: ' . $e->getMessage(), 'cache_error');
            }
        }
        admin_audit_log('cache_cleanup', array('clear_tmp' => intval(!empty($clear_tmp)), 'clear_cache' => intval(!empty($clear_cache))));
        return array('success' => true, 'msg' => lang('admin_clear_successfully'));
    }

    /**
     * 升级失败的返回值。$finishError 非空 = 站点文件已经改动、只是没有完整收尾：须清数据与整页缓存，避免新代码读旧缓存；
     * 空串 = 部署前中止或已回滚，缓存仍与现有程序匹配，不动，说明文字由原因码得出（不读、也不回显 upgrade_error 日志）。
     * @param ?string $reasonCode 原因码；null = 取 CloudOpsService 记录的最近一次升级失败
     * @param ?array  $blocked    有问题的相对路径；null 同上
     * @param string  $detail     给了 $reasonCode 时的补充说明，如「商店连不上」
     * @return array{success:bool, msg:string, reason_code:string, blocked:array}
     */
    public static function upgradeFailure(string $finishError, ?string $reasonCode = null, ?array $blocked = null, string $detail = ''): array
    {
        if (null === $reasonCode) $detail = \App\Service\System\CloudOpsService::upgradeFailureDetail();
        $reasonCode = $reasonCode ?? \App\Service\System\CloudOpsService::upgradeFailureCode();
        $blocked = $blocked ?? \App\Service\System\CloudOpsService::upgradeBlockedPaths();
        if ('' !== $finishError) {
            self::clearCachesAfterUpgrade();
        } else {
            $finishError = \App\Service\System\UpgradeStatusService::failureText($reasonCode, $blocked, $detail);
        }
        return array('success' => false, 'msg' => $finishError, 'reason_code' => $reasonCode, 'blocked' => $blocked);
    }

    /** 清掉全部缓存，只留下刚查到的版本信息：没有它，升级后的页面会先显示「尚未检查更新」 */
    private static function clearCachesAfterUpgrade(): void
    {
        $checked = \App\Service\System\CloudOpsService::updateInfo();
        cache_truncate();
        \App\Service\System\CloudOpsService::storeUpdateInfo($checked);
        function_exists('page_cache_bump') and page_cache_bump(TRUE);
    }

    /**
     * 系统升级执行体（门禁在 SetManageService::upgrade：CSRF 场景 'admin_set_upgrade' + 仅超级管理员）。
     * 升级包地址只认商店 api.php 给的 down_path 并经 cloudUrl() 归一；没有配置商店或商店没有可用的包时直接失败。
     * 成功路径：CloudOpsService::updateDown → 全套缓存清理（同 clearCache 语义）
     * → 审计记「config.php 实际回读版本」（updateDown 以包内自陈版本落盘）；失败也记审计，带原因码。
     * @param string $cloud_version 期望升级到的版本号（调用层已现查刷新）
     * @param string $cache_path 编译产物目录（升级后强制清理）
     * @param array $options down_path (string) 调用层现查到的升级包地址，不给则取 code 缓存里的；其余原样传给 updateDown()
     * @return array{success:bool, msg:string, reason_code:string, blocked:array} 失败时 msg 是由原因码得来的说明，细节在 upgrade_error 日志
     */
    public static function upgrade(string $cloud_version, string $cache_path, array $options = array()): array
    {
        global $runtime;
        $failed = static function (array $result) use ($cloud_version): array {
            admin_audit_log('system_upgrade_failed', array('requested_version' => $cloud_version, 'reason_code' => $result['reason_code']));
            return $result;
        };
        if ('' === \App\Service\System\CloudOpsService::storeBase()) return $failed(self::upgradeFailure('', 'store_unconfigured', array()));
        $down_path = \App\Service\System\CloudOpsService::cloudUrl($options['down_path'] ?? (\App\Service\System\CloudOpsService::cloudPayload()['down_path'] ?? ''));
        if ('' === $down_path) return $failed(self::upgradeFailure('', 'down_path_missing', array()));
        if (!\App\Service\System\CloudOpsService::updateDown($down_path, $cloud_version, $options)) {
            return $failed(self::upgradeFailure(\App\Service\System\CloudOpsService::upgradeFinishError()));
        }
        self::clearCachesAfterUpgrade();
        $runtime = NULL;
        $g_website = kv_cache_get('website');
        if (!is_array($g_website)) $g_website = array();
        $g_website['grouplist'] = '';
        kv_cache_set('website', $g_website);
        \App\Service\System\AddonService::clearTmpDir($cache_path);
        // 审计记"实际落盘版本"：updateDown 以**包内自陈版本**为准写回 config.php
        // （传入值可能来自 600s 缓存/本站版本），从配置里回读一次，审计才与站点真实状态一致。
        $applied = $cloud_version;
        $cfgFile = \nncms_runtime_path('config.php');
        if (is_file($cfgFile)) {
            $cfgSrc = (string)@file_get_contents($cfgFile);
            if (preg_match("#^[ \t]*'version'[ \t]*=>[ \t]*'([0-9]+(?:\.[0-9]+){1,3}(?:-[A-Za-z0-9._-]+)?)'#m", $cfgSrc, $mV)) {
                $applied = $mV[1];
            }
        }
        admin_audit_log('system_upgrade', array('version' => $applied, 'requested_version' => $cloud_version, 'repair' => intval(!empty($options['repair']))));
        return array('success' => true, 'msg' => '更新版本成功', 'reason_code' => '', 'blocked' => array());
    }

    /**
     * 清空站点数据执行体——**破坏性最高**的维护入口（门禁在 SetManageService::clearData：
     * CSRF 场景 'admin_rm' + manageset）。必须显式勾选 $clear_data=1 才动作（防误触）。
     * truncate 白名单 16 表（内容/分类/标签/会话/排行/缓存，逐表 RepositoryFactory::table()->truncate()），
     * 以及 $optionalTables 里实际存在的关联表（弹幕/互动/回收站/采集批次/附件记录/任务队列/热搜/广告/邀请码）；
     * **不动** user/group/config/audit 等账号与配置表。附件只清数据库记录，磁盘和远程存储上的文件不删。随后清空 vodplayer/api/bind 三组 KV、
     * 重置 tg/email/agg 运行时配置、全套缓存清理与编译产物删除，审计 data_clear。
     * @param int $clear_data 确认开关（0=拒绝执行）
     * @param string $cache_path 编译产物目录
     * @return array{success:bool, msg:string} success=false 有两种：未勾选确认，或**部分表 truncate 失败**
     *         （msg 会列出失败表名；底层 PdoDriver::truncate 已修成如实返回，故此处可感知）。
     *         注意失败时其余表已清空，属部分完成状态，msg 已提示需重试/核对。
     */
    public static function clearAllData(int $clear_data, string $cache_path): array
    {
        $conf = _SERVER('conf');         global $runtime;
        if (!$clear_data) {
            return array('success' => false, 'msg' => '请勾选"清空所有数据"确认框');
        }
        $clearTables = array(
            'art' => 'aid', 'art_aid' => 'aid', 'cache' => 'id', 'cate' => 'cid',
            'link' => 'id', 'session' => 'sid', 'session_data' => 'id', 'tag' => 'tagid',
            'tag_id' => 'id', 'vod' => 'vid', 'vod_sticky' => 'vid', 'vod_vid' => 'vid',
            'vod_top' => 'vid', 'vod_top_ip' => 'id', 'art_top' => 'aid', 'art_top_ip' => 'id',
        );
        // 关联业务表：同步清空以防新入库视频/文章复用自增 ID 后挂接旧弹幕、点赞、收藏、回收站或旧批次回滚记录
        $optionalTables = array(
            'tag_art' => 'id', 'danmu' => 'id', 'like' => 'id', 'favorites' => 'id',
            'recycle' => 'id', 'api_import_batch' => 'id', 'api_import_batch_item' => 'id',
            'vod_origin' => 'vid', 'vod_category_guard' => 'vid',
            'scheduler_tasks' => 'id', 'search_hot' => 'id', 'ad' => 'id', 'invitation' => 'id',
            'attachments' => 'id', 'attachment_jobs' => 'id', 'attachment_items' => 'id', 'attachment_transfers' => 'job_id',
        );
        $failed = array();
        foreach ($clearTables as $_table => $_pk) {
            // ⚠ 不再忽略返回值：PdoDriver::truncate 修正后可如实报失败，而这是破坏性最高的入口，
            //   静默"清空成功"会让运营以为站点已清空、实际残留半截数据（比失败本身更坏）。
            false === \App\Repository\RepositoryFactory::table($_table, $_pk)->truncate() and $failed[] = $_table;
        }
        $db = _SERVER('db');
        $tablepre = is_object($db) && isset($db->tablepre) ? (string)$db->tablepre : '';
        foreach ($optionalTables as $_table => $_pk) {
            if (!function_exists('db_find_table') || db_find_table($tablepre . $_table)) {
                false === \App\Repository\RepositoryFactory::table($_table, $_pk)->truncate() and $failed[] = $_table;
            }
        }

        config_runtime_set_values(array('tg' => '', 'email' => ''));
        // 统计代码只存物理 config.php（不允许经 runtime_conf 覆盖）
        if ('' !== (string)($conf['agg'] ?? '') && FALSE === file_replace_var(\nncms_runtime_path_w('config.php'), array('agg' => ''))) {
            xn_log('clear data: agg not cleared, config.php is not writable', 'error');
        }
        $conf['vodplayer'] = array();
        $conf['api'] = array();
        $conf['bind'] = array();
        kv_set('vodplayer', $conf['vodplayer']);
        kv_set('api', $conf['api']);
        kv_set('bind', $conf['bind']);

        cache_truncate();
        function_exists('page_cache_bump') and page_cache_bump(TRUE);
        $runtime = NULL;
        $g_website = kv_cache_get('website');
        if (!is_array($g_website)) $g_website = array();
        $g_website['grouplist'] = '';
        kv_cache_set('website', $g_website);
        \App\Service\System\AddonService::clearTmpDir($cache_path);
        admin_audit_log('data_clear', array('clear_data' => $clear_data, 'failed_tables' => $failed));
        if (!empty($failed)) {
            // 如实报失败：此时其余表已清空，属**部分完成**状态，必须让运营看到并去核对
            return array('success' => false, 'msg' => '部分表清空失败：' . implode(', ', $failed)
                . '（其余表已清理；失败原因见 runtime/log 的 db_error 通道，请重试或手工核对残留）');
        }
        return array('success' => true, 'msg' => '数据清理成功');
    }

    /**
     * 批量添加站群域名：委托 CloudOpsService::siteBatchAdd（逐行域名格式校验 + 白名单落盘在彼处）。
     * 门禁在 SetManageDomainTrait::addDomain（CSRF 场景 'admin_domain_add' + manageset）；
     * 入参已由调用点 admin_param_text('batch_sites', '', 100000) 限长 100KB。
     * @param string $input 多行域名清单原始文本
     * @return array{success:true, msg:string} msg 为 siteBatchAdd 的结果摘要（success 恒为 true，失败信息看 msg）
     */
    public static function batchAddDomainSites(array $domain, string $input, array $opts = array()): array
    {
        $res = ConfigBootstrapService::batchAddDomainSites($domain, $input, $opts);
        admin_audit_log('domain_batch_add', array('added' => intval($res['added'] ?? 0)));
        return $res;
    }

    /**
     * 创建 ES 搜索索引（门禁在 SetManageEsTrait::createEs，场景 'admin_set_es' + manageset）。
     * 实际请求与错误处理在 ElasticService::createIndex；本方法只记审计并包装返回。
     * @return array{success:true, msg:string}
     */
    public static function esCreate(): array
    {
        admin_audit_log('es_create', array());
        $res = \App\Service\System\ElasticService::createIndex();
        if (!is_array($res)) {
            return array('success' => false, 'msg' => 'ES 服务连接失败，请检查主机地址、认证凭据及网络可达性');
        }
        if (isset($res['error'])) {
            $errType = is_array($res['error']) ? (string)($res['error']['type'] ?? '') : '';
            if ('resource_already_exists_exception' === $errType) {
                return array('success' => false, 'msg' => 'ES 索引已存在，无需重复创建');
            }
            $reason = is_array($res['error']) ? (string)($res['error']['reason'] ?? $errType) : (string)$res['error'];
            return array('success' => false, 'msg' => 'ES 索引创建失败' . ($reason !== '' ? '：' . $reason : ''));
        }
        return array('success' => true, 'msg' => 'ES 索引创建成功');
    }

    /**
     * 删除 ES 搜索索引数据（门禁在 SetManageEsTrait::deleteEs，场景 'admin_set_es'）。
     * @return array{success:bool, msg:string}
     */
    public static function esDelete(): array
    {
        admin_audit_log('es_del', array());
        $res = \App\Service\System\ElasticService::clearIndex();
        if (!is_array($res)) {
            return array('success' => false, 'msg' => 'ES 服务连接失败，无法清空索引数据');
        }
        if (isset($res['error'])) {
            $errType = is_array($res['error']) ? (string)($res['error']['type'] ?? '') : '';
            if ('index_not_found_exception' === $errType) {
                return array('success' => false, 'msg' => 'ES 索引尚未创建，无需清空');
            }
            $reason = is_array($res['error']) ? (string)($res['error']['reason'] ?? $errType) : (string)$res['error'];
            return array('success' => false, 'msg' => 'ES 索引清空失败' . ($reason !== '' ? '：' . $reason : ''));
        }
        $deleted = intval($res['deleted'] ?? 0);
        return array('success' => true, 'msg' => "ES 索引数据已清空（共清理 {$deleted} 条文档）");
    }

    /**
     * 把全部已发布影片的 vid 与片名分批写入 ES（按 vid 续读，每批 100 条）。
     * 没有得到「已写入」回执的一律算失败（包括整批没有响应的），只要有失败就不报成功。
     * @param object $db 未使用，保留以兼容调用方
     * @return array{success:bool, msg:string}
     */
    public static function esBulkImport($db): array
    {
        set_time_limit(0);
        $page_size = 100;
        $last = $total = $saved = 0;
        // 与前台同一口径：老站内容升级没跑完时，1.0.4 的采集片（状态值 1）也要导入
        \App\Service\System\ContentSchema::ensure();
        $statuses = \App\Service\Content\ContentVisibilityService::videoStatuses();
        do {
            $rows = \App\Repository\RepositoryFactory::vod()->builder()->select(array('vid', 'name'))
                ->whereIn('status', $statuses)->where('vid', '>', $last)->orderBy('vid', 'ASC')->limit($page_size)->get();
            if (false === $rows) return array('success' => false, 'msg' => '影片读取失败，ES 批量写入已中断，请查看日志后重试');
            $docs = array();
            foreach ($rows as $row) {
                $last = intval($row['vid']);
                $name = trim((string)$row['name']);
                if ('' !== $name) $docs[] = array('vid' => $last, 'name' => $name);
            }
            if ($docs) {
                $total += count($docs);
                $result = \App\Service\System\ElasticService::bulkInsert($docs);
                foreach ((array)($result['items'] ?? array()) as $item) {
                    $status = intval($item['index']['status'] ?? 0);
                    if ($status >= 200 && $status < 300) $saved++;
                }
            }
        } while (count($rows) === $page_size);
        $failed = $total - $saved;
        admin_audit_log('es_bulk', array('total' => $total, 'success' => $saved, 'failed' => $failed));
        if ($total > 0 && 0 === $saved) {
            return array('success' => false, 'msg' => 'ES 批量写入失败：无法连接 ES 服务或索引不可用，请先检查连接状态并确认已创建索引');
        }
        $msg = "总数据量：{$total}，成功：{$saved}，失败：{$failed}";
        return $failed > 0
            ? array('success' => false, 'msg' => "批量写入没有全部完成，{$msg}。请检查 ES 服务后重新执行，已写入的会覆盖更新")
            : array('success' => true, 'msg' => "批量写入完成！{$msg}");
    }
}
