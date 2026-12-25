<?php
namespace App\Service\Collection;

use App\Service\Collection\Traits\ApiArtImportTrait;
use App\Service\Collection\Traits\ApiCloudRsyncTrait;
use App\Service\Collection\Traits\ApiRemoteFetchTrait;
use App\Service\Collection\Traits\ApiVideoImportTrait;

/**
 * 采集执行协调器：定时入队、作业令牌、分页调度（具体实现拆分为四个内聚 Trait）
 */
class ApiExecutionService
{
    use ApiCloudRsyncTrait;
    use ApiRemoteFetchTrait;
    use ApiVideoImportTrait;
    use ApiArtImportTrait;

    /** 最近一次 videoApiPage/artApiPage 的未入库计数，由 runPagedApi 逐页取走累计。 */
    private static array $lastPageSkipped = array();

    /**
     * 计划任务心跳（机器通道 api.php 与后台手动触发共用）：cron1 到期（或 $force）时把
     * conf['api'] 里每个启用源按源拆分入队 TaskQueueService（cron_source 任务，异步逐源执行，
     * cron_1_last_date=+1500s。cron2 分支把 cron_2_last_date 刷到明日 0 点实现每日一次
     * （⚠ 已修：原第三参 TRUE 被 int $ttl coerce 成 1 秒 TTL，日频形同虚设，现与 cron1 同样不传 TTL）。
     * 本身不直接出网采集。
     * @param int $force 非 0=忽略 cron_1_last_date 强制入队；0=按到期判定
     * @return array 入队结果；尚未到触发时间或其他请求持锁时为空。
     */
    public static function cronRun($force = 0, int $hours = 24)
    {
        $conf = _SERVER('conf');         $time = _SERVER('time');         global $runtime;
        $tasks = array();
        $cron1LastDate = cache_get('cron_1_last_date');
        $cron2LastDate = cache_get('cron_2_last_date');
        if ($time > $cron1LastDate || $force) {
            $lock = cache_get('cron_lock_1');
            if (NULL === $lock) {
                cache_set('cron_lock_1', 1, 10);
                try {
                    \App\Service\Account\SessionService::gc($conf['online_hold_time']);
                    $runtime['onlines'] = max(1, \App\Service\Account\SessionService::onlineCount());
                    $apilist = $conf['api'];
                    // 队列化：计划任务按源拆分入队（异步逐源执行，避免同步全量超时）
                    if (is_array($apilist)) {
                        foreach ($apilist as $k => $v) {
                            if (empty($v['api']) || empty($conf['bind'][$k])) continue;
                            $tasks = array_merge($tasks, CollectionScheduleService::enqueue(array((string)$k), $hours));
                        }
                    }
                    cache_set('cron_1_last_date', ($time + 1500));
                } finally {
                    cache_delete('cron_lock_1');
                }
            }
        }
        if ($time > $cron2LastDate || $force) {
            $lock = cache_get('cron_lock_2');
            if (NULL === $lock) {
                cache_set('cron_lock_2', 1, 10);
                $today = strtotime(date('Ymd')) + 86400;
                cache_set('cron_2_last_date', $today);
                cache_delete('cron_lock_2');
            }
        }
        return $tasks;
    }

    /** 签发分页采集作业令牌（写入当前会话并带 30 分钟滑动续期） */
    public static function issueCollectJob(int $uid, string $route, string $code, string $type): string
    {
        $now = time();
        if (!isset($_SESSION['_collect_jobs']) || !is_array($_SESSION['_collect_jobs'])) {
            $_SESSION['_collect_jobs'] = array();
        }
        foreach ($_SESSION['_collect_jobs'] as $jid => $meta) {
            if (!is_array($meta) || intval($meta['exp'] ?? 0) < $now) {
                unset($_SESSION['_collect_jobs'][$jid]);
            }
        }
        $jobId = bin2hex(random_bytes(16));
        $_SESSION['_collect_jobs'][$jobId] = array(
            'uid' => $uid,
            'route' => $route,
            'code' => $code,
            'type' => $type,
            'exp' => $now + 1800,
        );
        if (count($_SESSION['_collect_jobs']) > 16) {
            $_SESSION['_collect_jobs'] = array_slice($_SESSION['_collect_jobs'], -16, NULL, TRUE);
        }
        return $jobId;
    }

    public static function verifyCollectJob(int $uid, string $route, string $code, string $type, string $jobId): bool
    {
        if ($jobId === '' || !isset($_SESSION['_collect_jobs'][$jobId]) || !is_array($_SESSION['_collect_jobs'][$jobId])) {
            return false;
        }
        $meta = $_SESSION['_collect_jobs'][$jobId];
        $now = time();
        if (intval($meta['exp'] ?? 0) < $now) {
            unset($_SESSION['_collect_jobs'][$jobId]);
            return false;
        }
        if (intval($meta['uid'] ?? -1) !== $uid
            || (string)($meta['route'] ?? '') !== $route
            || (string)($meta['code'] ?? '') !== $code
            || (string)($meta['type'] ?? '') !== $type) {
            return false;
        }
        $_SESSION['_collect_jobs'][$jobId]['exp'] = $now + 1800;
        return true;
    }

    /** 本次采集会话已累计的未入库条数（会话不存在时为空）。 */
    private static function collectJobSkipped(string $jobId): array
    {
        $saved = $jobId !== '' ? ($_SESSION['_collect_jobs'][$jobId]['skipped'] ?? array()) : array();
        return is_array($saved) ? array_map('intval', $saved) : array();
    }

    public static function clearCollectJob(string $jobId): void
    {
        if ($jobId !== '' && isset($_SESSION['_collect_jobs'][$jobId])) {
            unset($_SESSION['_collect_jobs'][$jobId]);
        }
    }

    /** 后台视频分页采集入口（day|week|all） */
    public static function videoApi(string $type, string $api, string $code, int $page, int $uid = 0, int $batch = 1, string $jobId = ''): array
    {
        $page = max(1, $page);
        admin_audit_log('api_collect_video', array('type' => $type, 'code' => $code, 'page' => $page, 'batch' => $batch));
        return self::runPagedApi($type, $api, $code, $page, 'videoApiPage', 'pg', 'api-list', $uid, $batch, $jobId);
    }

    /**
     * 后台图文分页采集入口：写 api_collect_art 审计后转发 runPagedApi
     * （页执行器 artApiPage、书签后缀 artpg、成功回跳路由 api-art_list）。
     * @param string $type 采集窗口 day|week|all
     * @param string $api 采集源 api 地址（密文或明文 http(s)）
     * @param string $code 采集源编码
     * @param int $page 起始页码
     * @param int $uid 操作者 UID（下一页作业号绑定用）
     * @return array runPagedApi 的三态结果
     */
    public static function artApi(string $type, string $api, string $code, int $page, int $uid = 0, int $batch = 1, string $jobId = ''): array
    {
        $page = max(1, $page);
        admin_audit_log('api_collect_art', array('type' => $type, 'code' => $code, 'page' => $page, 'batch' => $batch));
        return self::runPagedApi($type, $api, $code, $page, 'artApiPage', 'artpg', 'api-art_list', $uid, $batch, $jobId);
    }

    /**
     * 采集分页书签缓存键统一口径（发布前检查修复 A-6/F-Critical：H-A1 只改了 rsync 读侧且丢失
     * 'pg' 后缀，与写侧 runPagedApi（原裸键 $code.'pg'）及 api_list.html「继续采集」读侧三处
     * 键形不一致——rsync 续页恒读空。收敛单源：api_pg_ 前缀隔离共享键空间 + 后缀区分 vod/art）。
     */
    public static function pageBookmarkKey(string $code, string $suffix = 'pg'): string
    {
        return 'api_pg_' . preg_replace('#[^A-Za-z0-9_-]#', '_', $code) . $suffix;
    }

    /**
     * 分页采集通用驱动（videoApi/artApi 的共用体）：$type 映射小时窗口
     * （day→24/week→168/all→'' 全量，非法值直接回 error）；调 $runner 执行当页导入，
     * 结果行 implode('<br>') 后以「整串 == lang('api_ok')」判完成。
     * 未完成时：$type=all 把当前页写入分页书签 pageBookmarkKey($code,$cacheSuffix)
     * （api_err 页码原地不前进，可重试）；返回 resstr+jump=下一页 URL
     * （带 admin_api_exec 场景 safe_token，绑定 $uid）。
     * @param string $type 采集窗口 day|week|all
     * @param string $api 采集源 api 地址
     * @param string $code 采集源编码
     * @param int $page 当前页码
     * @param string $runner 页执行器（本类静态方法名 videoApiPage/artApiPage）
     * @param string $cacheSuffix 书签后缀 pg|artpg
     * @param string $successUrl 完成后回跳路由 api-list|api-art_list（同时决定 jump 路由名）
     * @param int $uid 操作者 UID
     * @return array 三态：{error,msg} | {done,msg,success_url} | {done:false,resstr,jump}
     */
    private static function runPagedApi(string $type, string $api, string $code, int $page, string $runner, string $cacheSuffix, string $successUrl, int $uid = 0, int $batch = 1, string $jobId = ''): array
    {
        $hoursMap = array(
            'day' => '24',
            'week' => '168',
            'all' => '',
        );
        if (!array_key_exists($type, $hoursMap)) {
            return array('error' => true, 'msg' => lang('data_malformation'));
        }

        // 采集地址一律按 code 取已保存配置（ApiSourceService::set 已做协议校验），不信任 URL 参数里的 api——
        // 否则保存侧校验形同虚设，可直接 ?api=gopher://… 让服务端出网
        $conf = _SERVER('conf');
        $api = isset($conf['api'][$code]['api']) ? (string)$conf['api'][$code]['api'] : '';
        if ('' === ApiSourceService::resolveUrl($api)) {
            return array('error' => true, 'msg' => '采集源不存在或地址无效，请先在采集列表中设置该采集源');
        }

        $h = $hoursMap[$type];
        $t = '';
        // ⚠ 批处理（2026-10 采集提速）：逐页通路的真实瓶颈不是入库，而是**每页一次的浏览器往返**：
        //   跳转延迟固定 3s（jump 默认）＋整页加载。真机实测单页服务端仅 1.1s（远端取页 0.95s 占 87%、
        //   本地入库 20 条 0.14s），却因 3s 延迟变成 ~4.1s/页。这里改成**一次请求内连采 $batch 页**
        //   （服务端顺序循环，仍逐页请求源站，不并发、不改每页间隔），把 N-1 次延迟与页面加载省掉。
        //   $batch 由 route 的 pages 参数给出（1..10，默认 1=旧行为）。
        $batch = max(1, min(10, $batch));
        // 墙钟预算：单请求最多在服务端连采 ~20s 就收（后续页由 jump 在新请求里继续）。
        // 目的有二：① 不长时间占住一个 FPM worker（源站卡住时每页 curl 超时 30s）；
        // ② 让「连采」与「进度可见」兼得——用户每 ~20s 仍能看到一次结果页。
        $budget = 20.0;
        $t0 = microtime(true);
        $lines = array();
        $nextp = $page;
        $lastDone = $page;
        $err = false;
        // 未入库条数跨页、跨请求累计（存在本次采集会话里）：逐条提示在自动翻页里一闪而过，
        // 连采时最后一批的逐条结果还会被「采集完成」整个吞掉，站长只能靠完成时的汇总知道漏了什么
        $skippedTotal = self::collectJobSkipped($jobId);
        for ($i = 0; $i < $batch; $i++) {
            if ($i > 0 && (microtime(true) - $t0) >= $budget) break;
            $curp = $page + $i;
            self::$lastPageSkipped = array();
            $res = call_user_func(array(__CLASS__, $runner), $api, $code, $t, $curp, $h);
            foreach (self::$lastPageSkipped as $reason => $count) {
                $skippedTotal[$reason] = ($skippedTotal[$reason] ?? 0) + (int)$count;
            }
            $resstr = implode('<br>', $res);
            $lastDone = $curp;
            if ($resstr == lang('api_ok')) {
                // 全量已采完：清掉断点，列表不再显示「继续采集」
                if ($type === 'all') cache_delete(self::pageBookmarkKey($code, $cacheSuffix));
                self::clearCollectJob($jobId);
                $summary = CollectionScheduleService::skipText(array('skipped' => $skippedTotal));
                // 主动不绑定的分类不算待处理；其余原因要站长动手，完成页停住不自动跳走
                $needsAction = array_sum(array_diff_key($skippedTotal, array('unbound' => 0))) > 0;
                return array(
                    'done' => true,
                    'msg' => lang('api_ok') . ($summary !== '' ? ' ' . $summary : ''),
                    'success_url' => $successUrl,
                    'summary' => $summary,
                    'needs_action' => $needsAction,
                    'lines' => $lines,
                );
            }
            if ($resstr == lang('api_err')) {
                // 源不可达/契约坏：停在本页（与旧逻辑一致），不再往下刷页
                $err = true;
                $nextp = $curp;
                $lines[] = '第 ' . $curp . ' 页：' . $resstr;
                break;
            }
            $lines[] = ($batch > 1 ? '第 ' . $curp . ' 页：' : '') . $resstr;
            $nextp = $curp + 1;
        }

        if ($type === 'all') {
            // 发布前检查修复（A-6）：书签键收敛 pageBookmarkKey()（读写侧单源）
            cache_set(self::pageBookmarkKey($code, $cacheSuffix), $err ? $nextp : $lastDone);
        }
        $resstr = implode('<hr>', $lines);
        if ($batch > 1 && !$err) {
            $resstr = '<div class="text-muted fs-13 mb-2">本次连采 ' . count($lines) . ' 页（' . $page . ' → ' . $lastDone . '）</div>' . $resstr;
        }

        $jumpRoute = $successUrl === 'api-list' ? 'api-api' : 'api-art_api';
        if ($jobId === '') {
            $jobId = self::issueCollectJob($uid, $jumpRoute, $code, $type);
        }
        if (isset($_SESSION['_collect_jobs'][$jobId]) && is_array($_SESSION['_collect_jobs'][$jobId])) {
            $_SESSION['_collect_jobs'][$jobId]['skipped'] = $skippedTotal;
        }
        $nextFields = array(
            'p' => $nextp,
            'h' => $h,
            't' => $t,
            'code' => $code,
            'type' => $type,
            'pages' => $batch,
            'job' => $jobId,
        );
        // 源站故障时同一页最多自动重试 3 次（间隔 5 秒），仍失败就停下等人工点击
        $retry = $err ? ($page === $nextp ? max(0, intval(_POST('retry', 0))) + 1 : 1) : 0;
        $autoNext = $retry <= 3;
        if ($err) {
            $nextFields['retry'] = $autoNext ? $retry : 0;
            if (!$autoNext) $resstr .= '<hr>已连续多次取不到该页，自动重试已停止。请检查资源站是否可用，再点击下方按钮重试。';
        }
        return array(
            'done' => false,
            'page' => $page,
            'next_page' => $nextp,
            'resstr' => $resstr,
            'failed' => $err,
            'auto_next' => $autoNext,
            'next_action' => url($jumpRoute, array(), TRUE),
            'next_fields' => $nextFields,
        );
    }

    /**
     * 视频采集单页执行器：fetchVideoJson 取页 → 无 pagecount 回 api_err（源不可达/契约坏）、
     * $pg 超总页数回 api_ok（完成信号，runPagedApi 据此判 done），否则进 importVideoData 入库。
     * 后台分页采集（runPagedApi）与机器通道 api.php 单页采集共用本入口。
     * @param string $encodeurl 采集源地址（core_decrypt 密文或明文 http(s)）
     * @param string $code 采集源编码（conf['bind'] 分类映射键）
     * @param string $t 源站时间参数（现行调用方恒传 ''）
     * @param int $pg 页码
     * @param string $h 小时窗口（''=全量，'24'/'168'）
     * @return array 结果行列表（展示用 HTML 片段，见 importVideoData）
     */
    public static function videoApiPage($encodeurl, $code, $t, $pg, $h)
    {
        $apidate = self::fetchVideoJson($encodeurl, $t, $pg, $h);
        if (!isset($apidate['page']['pagecount'])) {
            return array(lang('api_err'));
        }
        if ($pg > $apidate['page']['pagecount']) {
            return array(lang('api_ok'));
        }
        $skipped = array();
        $lines = self::importVideoData($apidate, $code, null, null, $skipped);
        self::$lastPageSkipped = $skipped;
        return $lines;
    }

    /**
     * 视频全量 cron 采集：把 fetchVideoJson/importVideoData 交给 cronFetchLoop 从第 1 页跑到尾页。
     * @param string $encodeurl 采集源地址（密文或明文 http(s)）
     * @param string $code 采集源编码
     * @param string $h 小时窗口（旧任务默认 '24'）
     * @return string 逐页结果拼接文本（行以 <br> 分隔、页间 <hr>；异常含 lang('api_err')），仅供留痕，调用方不解析结构
     */
    public static function videoApiCron($encodeurl, $code, $h, bool $strict = false)
    {
        return self::cronFetchLoop(array(__CLASS__, 'fetchVideoJson'), array(__CLASS__, 'importVideoData'), $encodeurl, $code, $h, $strict);
    }

    /**
     * cron_source 任务处理器（TaskQueueService 注册回调；解耦后由组合根接线）
     * 单采集源增量拉取（h 为小时窗口，旧任务默认 24）。
     * 与机器通道 route=rsync 保持一致：向导保存的采集源按类型执行，
     * 未标注类型的旧配置仍兼容视频、文章两条入库链。
     * @param array $param 任务参数（code=采集源编码，h=可选小时窗口）
     */
    public static function taskCronSource(array $param, int $taskId = 0)
    {
        if ($taskId > 0) return CollectionScheduleService::collectPage($param, $taskId);
        $conf = _SERVER('conf');
        $code = (string)($param['code'] ?? '');
        $cfg = is_array($conf['api'] ?? null) ? ($conf['api'][$code] ?? array()) : array();
        if (empty($cfg['api'])) throw new \RuntimeException('采集源不存在: ' . $code);
        // bind 预检（审查修复）：importVideoData/importArtData 未绑定分类时 exit(lang('api_no_set'))，
        // 会越过 TaskQueueService::process() 的 try/catch 使任务永久卡 running；此处预检改为抛异常，
        // 走队列的失败→重试（上限 3）→failed 状态机，不再产生僵尸任务
        if (!isset($conf['bind'][$code])) throw new \RuntimeException('采集源未绑定分类: ' . $code);
        $hours = self::cronHours($param['h'] ?? 24);
        if ($hours === null) throw new \RuntimeException('采集时间范围无效');
        $encodeurl = (string)$cfg['api'];
        $model = (int)($cfg['model'] ?? -1);
        if ($model !== 1) self::videoApiCron($encodeurl, $code, (string)$hours, true);
        if ($model !== 0) self::artApiCron($encodeurl, $code, (string)$hours, true);
    }

    /** HTTP 入口和队列消费共用窗口校验，禁止负数、数组及异常超大范围。 */
    public static function cronHours($value): ?int
    {
        if (!is_int($value) && !is_string($value)) return null;
        if (!preg_match('/^[0-9]{1,4}$/D', (string)$value)) return null;
        $hours = (int)$value;
        return $hours >= 1 && $hours <= 8760 ? $hours : null;
    }

    /**
     * 注册采集任务处理器（组合根 index.php 调用；Admin → System 方向，域依赖 DAG 保持无环）
     */
    public static function registerTaskHandlers(): void
    {
        \App\Service\System\TaskQueueService::registerHandler('cron_source', array(__CLASS__, 'taskCronSource'));
    }

    /**
     * 图文采集单页执行器：fetchArtJson 取页 → 无 pagecount 回 api_err、页码越界回 api_ok，
     * 否则进 importArtData 入库。与 videoApiPage 同构（后台分页 + api.php 机器通道共用）。
     * @param string $encodeurl 采集源地址（密文或明文 http(s)）
     * @param string $code 采集源编码
     * @param string $t 源站时间参数（现行调用方恒传 ''）
     * @param int $pg 页码
     * @param string $h 小时窗口（''=全量，'24'/'168'）
     * @return array 结果行列表（展示用 HTML 片段，见 importArtData）
     */
    public static function artApiPage($encodeurl, $code, $t, $pg, $h)
    {
        $apidate = self::fetchArtJson($encodeurl, $t, $pg, $h);
        if (!isset($apidate['page']['pagecount'])) {
            return array(lang('api_err'));
        }
        if ($pg > $apidate['page']['pagecount']) {
            return array(lang('api_ok'));
        }
        $skipped = array();
        $lines = self::importArtData($apidate, $code, false, $skipped);
        self::$lastPageSkipped = $skipped;
        return $lines;
    }

    /**
     * 图文全量 cron 采集：fetchArtJson/importArtData 交给 cronFetchLoop 逐页跑完。
     * @param string $encodeurl 采集源地址（密文或明文 http(s)）
     * @param string $code 采集源编码
     * @param string $h 小时窗口
     * @return string 逐页结果拼接文本（同 videoApiCron，仅供留痕）
     */
    public static function artApiCron($encodeurl, $code, $h, bool $strict = false)
    {
        return self::cronFetchLoop(array(__CLASS__, 'fetchArtJson'), array(__CLASS__, 'importArtData'), $encodeurl, $code, $h, $strict);
    }

    /**
     * cron 逐页采集循环：先取一次页信息拿 pagecount，再 1..count 逐页 fetch+import；
     * 每页导入后触发 addon.hook.collect.page 事件（payload 仅摘要）。
     * ⚠ 注意 $import 对未绑定分类的源直接 exit(lang('api_no_set'))（非异常）——队列路径
     * 已由 taskCronSource 预检把该场景转成可重试的 RuntimeException。
     * @param callable $fetch 取页器 (encodeurl,t,pg,h)=>array（fetchVideoJson/fetchArtJson）
     * @param callable $import 入库器 (apidate,code)=>array（importVideoData/importArtData）
     * @param string $encodeurl 采集源地址（密文或明文 http(s)）
     * @param string $code 采集源编码
     * @param string $h 小时窗口
     * @return string 逐页结果拼接文本（页间 <hr>；源不可达段含 lang('api_err')）
     */
    private static function cronFetchLoop($fetch, $import, $encodeurl, $code, $h, bool $strict = false)
    {
        $t = $pg = '';
        $res = '';
        $apidate = call_user_func($fetch, $encodeurl, $t, $pg, $h);
        if (!isset($apidate['page']['pagecount'])) {
            if ($strict) throw new \RuntimeException('采集取页失败：' . $code . ' page=' . (int)$pg);
            $res .= lang('api_err');
        } else {
            $maxPages = min(max(0, (int)$apidate['page']['pagecount']), 5000);
            for ($i = 1; $i <= $maxPages; $i++) {
                $pg = $i;
                $apires = call_user_func($fetch, $encodeurl, $t, $pg, $h);
                if (!isset($apires['page']['pagecount'])) {
                    if ($strict) throw new \RuntimeException('采集取页失败：' . $code . ' page=' . (int)$pg);
                    $res .= lang('api_err');
                } elseif ($pg > $apires['page']['pagecount']) {
                    $res .= lang('api_ok');
                } else {
                    $data = ($import === array(__CLASS__, 'importArtData'))
                        ? self::importArtData($apires, $code, $strict)
                        : call_user_func($import, $apires, $code);
                    // 容器方案 P3：采集页导入完成事件（插件可 App::listen 注册；
                    // 0 监听时零行为变化。payload 仅摘要，不携带全量结果）
                    \App::fire('addon.hook.collect.page', array(
                        'code' => $code,
                        'page' => (int)$pg,
                        'lines' => is_array($data) ? count($data) : 1,
                    ));
                    $res .= (is_array($data) ? implode('<br>', $data) : $data) . "<hr>\n";
                }
            }
        }
        return $res;
    }
}
