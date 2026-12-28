<?php
/**
 * 牛牛CMS 采集接口入口（依据 task/main.go 协议恢复，替代 SourceGuardian 混淆版）
 *
 * 调用方与协议：
 *   1. 异步采集调度服务（main.go，监听 8122）：
 *      - 健康检测：GET api.php?token={api_token}&route=api            → 200 响应体含 "ok"
 *      - 单页采集：GET api.php?route=rsync&token={api_token}&from_code={源code}&page={n}&h={窗口小时数}
 *        逐页回调执行视频+文章入库；成功响应含 "ok"（main.go 以 body 含 "ok" 判定成功，
 *        否则重试 10 次后标失败）
 *        **`h` 语义（修口径错位）**：`h` = 源站「最近 N 小时更新」窗口，商店
 *        rsync-task worker 直接透传任务行里的 `h`；`h` 为空 = **不限窗口（全量）**。
 *        此前空值被硬编码兜底成 `24`，而 CMS 的 `rsyncStart()` 用 `apiPageCount()`（`h=''`）
 *        算出的 `count` 是全量页数 ⇒ 「总页数/剩余页」按全量显示、每页却只拉 24h 窗口
 *        （实测 wsym3u8 全量 6288 页 vs 24h 仅 7 页），任务必然长期空跑且剩余页失真。
 *        现改为**空值即空值**（老 worker 显式传 h=24 时行为不变）。
 *   2. **本地地址替换执行器**：POST api.php?route=replace，使用 replace 专用令牌
 *        参数放在 POST 正文：old_domain=old.com&new_domain=new.com&type=play|pic&timeout=300
 *      把本站 `play_url`（type=play）或 `pic`（type=pic）里的老域名就地替换为新域名，
 *      回 JSON `{code:0,updated:N,…}`。**这是"替换"的唯一执行口径**：后台「设置→地址替换」
 *      的「执行替换」/「从商店拉取并应用」都调用同一个 `DomainReplaceService`（后台不 HTTP 回环
 *      打自己——本站地址多为内网/回环，会被出站闸 `outbound_url_safe()` 硬拦）。
 *      `timeout` 为**单次替换的 PHP 执行时限**（秒，5–1800，默认 300；大表 REPLACE 很慢）。
 *   3. 宝塔计划任务：GET api.php?route=collect&code={源code}&h=24，请求头 X-NNCMS-Token 鉴权。
 *        每请求处理一页，curl -L 跟随本站跳转续采；完成返回任务编号，失败返回 HTTP 错误。
 *        旧 route=cron 仍仅登记任务并响应 "ok"，可用 format=json 查看登记结果。
 *
 * 凭据按用途分离：api_wire_token('collect' / 'images' / 'replace' / 'store_push')。
 * 旧 api 令牌只兼容采集与健康检测，不能用于图片任务或直接地址替换。
 * 商店凭据用于健康检测、rsync 和带签名的推送；替换凭据只应交给超级管理员。
 * 入口与限流共用 api_wire_token_allows，恒时比较、空密钥拒绝，图片任务仅接受请求头。
 */
define('SKIP_ROUTE', TRUE); // 复用 index.php 框架引导链，跳过前台路由分发（admin.php 同模式）
!defined('DEBUG') AND define('DEBUG', 0);

// 机器通道跳过全局 XSS 过滤（XssFilterMiddleware 的既定开关 $_SERVER['XSS_SKIP']，见
// MiddlewarePipelineService::runXssFilter）。理由（真机实测）：该中间件对 $_POST 全量
// htmlspecialchars ⇒ store_push 的 `payload` JSON 里 `"` 变成 `&quot;`，json_decode 必然失败，
// 后台路由恒回 `{"code":1,"msg":"bad payload"}`（症状被上游 SSRF 闸遮蔽，放开内网后立刻暴露）。
// 本入口的请求体是结构化载荷（token/JSON/域名），安全边界由「出口 token 恒时校验 + 各路由自身
// 白名单校验」承担，而非全局转义；转义仍按红线在输出前最后一步做。
$_SERVER['XSS_SKIP'] = TRUE;

include __DIR__ . '/index.php';

// index.php 引导完成后 $conf 全局可用；兼容 _SERVER('conf') 门面
$conf = isset($conf) && is_array($conf) ? $conf : (_SERVER('conf') ?: array());

// ---- 按用途校验机器凭据；旧采集命令不能获得其他用途权限 ----
// N-02（上线前审计）：商店替换推送 worker（rsync_task pushOne）把 token 放 POST body，
// 此前仅读 $_GET 导致 store_push 恒 403（fail-closed 死路）——GET/POST 双通道兼容读取，恒时比较逻辑不变。
// L-4（R4）：token 读取优先级 —— ① 请求头 X-NNCMS-Token（推荐，不进 access_log/URL）② POST body
//            ③ ?token=（**已弃用**，仅为老 cron/老 worker 兼容；会进 access_log，升级后请改 header 形态）。
$hdrTok = is_string($_SERVER['HTTP_X_NNCMS_TOKEN'] ?? NULL) ? $_SERVER['HTTP_X_NNCMS_TOKEN'] : '';
$token  = '' !== $hdrTok ? $hdrTok
    : ($_POST['token'] ?? ($_GET['token'] ?? ''));
$route = $_GET['route'] ?? 'api';
$tokFromGet = $hdrTok === '' && !isset($_POST['token']) && isset($_GET['token']);
if (!api_wire_token_allows($token, $route, $hdrTok !== '')) {
    http_response_code(403);
    exit('invalid token');
}

// L-4（R4）：鉴权通过且用了已弃用的 ?token= 查询串 ⇒ 记一条脱敏弃用告警（WARN 级别在 DEBUG=0 生产环境亦落盘；每小时至多一条，避免刷屏）。
if ($tokFromGet && class_exists('\App\Service\System\LoggerService')) {
    $__m = strlen($token) > 8 ? substr($token, 0, 4) . str_repeat('*', max(0, strlen($token) - 8)) . substr($token, -4) : '****';
    if (!class_exists('\App\Service\System\ThrottleService') || \App\Service\System\ThrottleService::check('api_token_dep', 'g', 1, 3600)) {
        \App\Service\System\LoggerService::channel(
            'api_token_deprecated',
            \App\Service\System\LoggerService::LEVEL_WARN,
            'api.php 使用了已弃用的 ?token= 查询串鉴权（token 已脱敏：' . $__m . '）；请改用 header X-NNCMS-Token'
        );
    }
}

switch ($route) {

    case 'images':
        // 上方统一鉴权已要求 images 专用凭据及 X-NNCMS-Token 请求头。
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        try {
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            $job = \App\Service\System\AttachmentJobService::step((int)($_GET['job'] ?? 0));
            if ($job['state'] === 'running') {
                http_response_code(302);
                header('Location: ?route=images&job=' . (int)$job['id']);
            } elseif (in_array($job['state'], ['paused','stopped'], true)) http_response_code(409);
            elseif ($job['state'] === 'finished' && $job['counts']['failed']) http_response_code(422);
            $states = ['running'=>'处理中','paused'=>'已暂停，请在后台继续任务','stopped'=>'已停止','finished'=>'处理完成'];
            echo '图片任务 #' . $job['id'] . '：' . $states[$job['state']] . '；已就绪 ' . ($job['counts']['reused']??0) . '，本次成功 ' . $job['counts']['done'] . '，失败 ' . $job['counts']['failed'] . "\n";
        } catch (\Throwable $e) {
            http_response_code(400);
            echo '图片任务执行失败，请到后台附件管理查看详情' . "\n";
            xn_log($e->getMessage(), 'attachment_error');
        }
        exit;

    // 宝塔 curl：每次处理一页，302 只指向本站当前入口，-L 自动续采。
    case 'collect':
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        try {
            $result = \App\Service\Collection\CollectionScheduleService::runHttp($_GET);
            http_response_code($result['status']);
            if ($result['status'] === 302) header('Location: ?route=collect&task=' . (int)$result['id']);
            echo $result['message'] . "\n";
        } catch (\Throwable $e) {
            http_response_code($e instanceof \InvalidArgumentException ? 400 : 500);
            if (!($e instanceof \InvalidArgumentException)) xn_log('scheduled collection failed: ' . $e->getMessage(), 'task_error');
            echo ($e instanceof \InvalidArgumentException ? $e->getMessage() : '采集失败，请在后台任务管理查看详情') . "\n";
        }
        exit;

    // ---- 健康检测（main.go /check 调用） ----
    case 'api':
        header('Content-Type: text/plain; charset=utf-8');
        echo 'ok';
        exit;

    // ---- 计划任务采集（后台任务页 cron URL，入队异步逐源执行） ----
    case 'cron':
        $json = ($_GET['format'] ?? '') === 'json';
        try {
            $hours = \App\Service\Collection\ApiExecutionService::cronHours($_GET['h'] ?? 24);
            if ($hours === null) throw new \InvalidArgumentException('采集窗口必须为 1–8760 小时');
            $code = $_GET['froms'] ?? '';
            if ($code === '') $code = $_GET['code'] ?? '';
            if (!is_string($code)) throw new \InvalidArgumentException('采集源格式无效');
            $tasks = trim($code) !== ''
                ? \App\Service\Collection\CollectionScheduleService::enqueue(explode(',', $code), $hours)
                : \App\Service\Collection\ApiExecutionService::cronRun(0, $hours);
            if ($json) {
                header('Content-Type: application/json; charset=utf-8');
                $reused = count(array_filter($tasks, static fn($task) => $task['reused']));
                echo json_encode(array('code' => 0, 'message' => $tasks
                    ? '新增 ' . (count($tasks) - $reused) . ' 个任务，复用 ' . $reused . ' 个已有任务。此命令仅入队，采集尚未完成；请确认独立队列执行程序已配置。'
                    : '本次未触发全源入队（未到触发间隔、其他请求正在处理或没有已绑定分类的来源），不代表采集完成。', 'tasks' => $tasks), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            } else {
                // 兼容旧调用方；页面新生成的命令改用 collect 入口。
                header('Content-Type: text/plain; charset=utf-8');
                echo 'ok';
            }
        } catch (\Throwable $e) {
            http_response_code($e instanceof \InvalidArgumentException ? 400 : 500);
            $message = $e instanceof \InvalidArgumentException ? $e->getMessage() : '任务入队失败，请检查后台及服务器日志';
            if (!($e instanceof \InvalidArgumentException)) xn_log('cron enqueue failed: ' . $e->getMessage(), 'task_error');
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array('code' => 1, 'message' => $message), JSON_UNESCAPED_UNICODE);
        }
        exit;

    // ---- 单页异步采集（main.go runTask 每页回调） ----
    case 'rsync':
        $fromCode = isset($_GET['from_code']) ? (string)$_GET['from_code'] : '';
        $page = isset($_GET['page']) ? intval($_GET['page']) : 1;
        // 修口径错位：`h` 原为「空即兜底 24h」，但 rsyncStart() 下发的 count 是
        // **全量页数**（apiPageCount 用 h=''）⇒ 每页只拉 24h 窗口而分母是全量，剩余页失真、
        // 任务长期空跑。改为**空值透传为空**（= 源站不限窗口/全量），与 count 口径一致；
        // 只允许数字（源站窗口参数），异常值一律按空处理（防注入源站查询串）。
        $h = isset($_GET['h']) ? preg_replace('#[^0-9]#', '', (string)$_GET['h']) : '';
        $apis = isset($conf['api']) && is_array($conf['api']) ? $conf['api'] : array();
        if ('' === $fromCode || empty($apis[$fromCode]['api'])) {
            http_response_code(400);
            exit('unknown from_code');
        }
        if (!isset($conf['bind'][$fromCode])) {
            // 未绑定分类：直接报错（importVideoData/importArtData 内部会 exit，预检避免假成功）
            http_response_code(400);
            exit('from_code not bind');
        }
        $encodeurl = (string)$apis[$fromCode]['api'];
        try {
            // 向导保存的源只走对应类型；未标注类型的旧混合源继续兼容两条链路。
            $model = (int)($apis[$fromCode]['model'] ?? -1);
            $resV = $resA = [lang('api_err')];
            if ($model !== 1) $resV = \App\Service\Collection\ApiExecutionService::videoApiPage($encodeurl, $fromCode, '', $page, $h);
            if ($model !== 0) $resA = \App\Service\Collection\ApiExecutionService::artApiPage($encodeurl, $fromCode, '', $page, $h);
        } catch (\Throwable $e) {
            // 单页失败不返回 "ok" → main.go 侧重试（最多 10 次）
            if (function_exists('xn_log')) {
                xn_log('api rsync failed: ' . $e->getMessage(), 'api_rsync_error');
            }
            http_response_code(500);
            exit('rsync error');
        }
        // fetch 失败时 videoApiPage/artApiPage 返回 api_err 数组（不抛异常）——
        // 当前启用的链路均失败才报错；跳过的类型不计作成功。
        $errText = lang('api_err');
        $strV = implode('|', (array)$resV);
        $strA = implode('|', (array)$resA);
        $vFailed = '' !== $errText && str_contains($strV, $errText);
        $aFailed = '' !== $errText && str_contains($strA, $errText);
        // 未标注类型的旧源：记住哪条链路曾经成功过。曾成功的链路这次失败就是漏页，必须报错让云端重试；
        // 从未成功过的链路视为该源没有这类内容，不影响结果。
        $missed = false;
        if ($model !== 0 && $model !== 1) {
            $seenKey = 'rsync_kind_' . md5($fromCode . '|' . $encodeurl);
            $seen = (array)(cache_get($seenKey) ?: array());
            $now = $seen;
            $vFailed or $now['v'] = 1;
            $aFailed or $now['a'] = 1;
            $missed = ($vFailed && !empty($seen['v'])) || ($aFailed && !empty($seen['a']));
            $now !== $seen and cache_set($seenKey, $now, 30 * 86400);
        }
        if (($vFailed && $aFailed) || $missed) {
            http_response_code(500);
            exit('rsync fetch error');
        }
        header('Content-Type: text/plain; charset=utf-8');
        echo 'ok';
        exit;

    // ---- 本地地址替换执行器（新增；token 已在入口恒时校验）----
    // 与后台「地址替换」共用 DomainReplaceService：列名白名单 / 域名格式闸 / 预编译 REPLACE /
    // 单次替换可单独放宽 PHP 执行时限（timeout 秒，5–1800，默认 300）。
    case 'replace':
        header('Content-Type: application/json; charset=utf-8');
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            echo xn_json_encode(array('code' => -1, 'msg' => 'method_not_allowed'));
            exit;
        }
        $rr = \App\Service\Content\DomainReplaceService::run(array(
            'type'       => isset($_POST['type']) ? (string)$_POST['type'] : 'play',
            'old_domain' => isset($_POST['old_domain']) ? (string)$_POST['old_domain'] : '',
            'new_domain' => isset($_POST['new_domain']) ? (string)$_POST['new_domain'] : '',
            'timeout'    => isset($_POST['timeout']) ? intval($_POST['timeout']) : 0,
        ));
        if (0 !== $rr['code']) {
            http_response_code(400);
        }
        echo xn_json_encode($rr);
        exit;

    // ---- 商店替换推送接收（rsync_task /push-replacements → 本路由）----
    // POST token=同上（安装上报登记的站点令牌，恒时校验已在入口完成）+ payload=JSON
    // {source, replacements:[{type:play|pic, old_domain, new_domain}], pushed_at}
    // 应用：play → vod.play_url；pic → vod.pic（预编译 REPLACE 原子替换；幂等：已替换过=0 行）
    case 'store_push':
        header('Content-Type: application/json; charset=utf-8');
        // R3-4：入站推送双保险——站点显式开启 store_push_on，且清单带商店 Ed25519 签名（同 NNCMS_STORE_SIGN_PUBKEY）。
        if (1 !== intval($conf['store_push_on'] ?? 0)) {
            http_response_code(403);
            echo json_encode(array('code' => 1, 'msg' => 'store_push disabled (store_push_on!=1)'));
            exit;
        }
        $pushPayload = isset($_POST['payload']) ? (string)$_POST['payload'] : '';
        $pushSig = isset($_SERVER['HTTP_X_STORE_SIG']) ? trim((string)$_SERVER['HTTP_X_STORE_SIG']) : '';
        if ('' === $pushSig && isset($_POST['sig'])) $pushSig = trim((string)$_POST['sig']);
        $pushExp = isset($_SERVER['HTTP_X_STORE_SIG_EXP']) ? intval($_SERVER['HTTP_X_STORE_SIG_EXP']) : (isset($_POST['sig_exp']) ? intval($_POST['sig_exp']) : 0);
        if ($pushExp <= 0 || $pushExp < time() || $pushExp > time() + 86400 * 7) {
            http_response_code(403);
            echo json_encode(array('code' => 1, 'msg' => 'store_push signature expiry missing, expired, or out of range'));
            exit;
        }
        $payloadSha = hash('sha256', $pushPayload);
        $pushMsg = 'store_push|' . $payloadSha . '|' . $pushExp;
        $pushChk = \App\Service\System\CloudOpsService::verifyStoreSignature($pushMsg, $pushSig);
        if (!$pushChk['ok']) {
            http_response_code(403);
            echo json_encode(array('code' => 1, 'msg' => 'store_push signature rejected: ' . $pushChk['msg']));
            exit;
        }
        $pushData = json_decode($pushPayload, TRUE);
        if (!is_array($pushData) && '' !== $pushPayload) {
            $pushData = json_decode(htmlspecialchars_decode($pushPayload, ENT_QUOTES), TRUE);
        }
        $pushReps = is_array($pushData) && isset($pushData['replacements']) && is_array($pushData['replacements'])
            ? $pushData['replacements'] : array();
        if (!count($pushReps)) {
            echo json_encode(array('code' => 1, 'msg' => 'bad payload'));
            exit;
        }
        if (count($pushReps) > 100) {
            http_response_code(400);
            echo json_encode(array('code' => 1, 'msg' => 'too many replacements (max 100)'));
            exit;
        }
        // 重放防护：利用主库 kv 主键原子抢占消除并发 TOCTOU；若后续 runBatch 失败则回滚释放重放键以允许合法重试
        $replayKey = 'store_push_seen_' . $payloadSha;
        $replayDbKey = 'spush_' . substr($payloadSha, 0, 26); // 32 字符适配 kv.k char(32)
        $replayExp = max(time() + 60, $pushExp + 60);
        $dbClaimed = false;
        $spDb = _SERVER('db');
        $spPdo = ($spDb && method_exists($spDb, 'connect')) ? $spDb->connect() : null;
        if ($spPdo instanceof \PDO) {
            $kvTbl = $spDb->qi($spDb->tablepre . 'kv');
            $delExpStmt = $spPdo->prepare("DELETE FROM {$kvTbl} WHERE k = ? AND expiry > 0 AND expiry < ?");
            $delExpStmt->execute(array($replayDbKey, time()));
            $insSql = stripos((string)($spDb->type ?? 'mysql'), 'sqlite') !== false
                ? "INSERT OR IGNORE INTO {$kvTbl} (k, v, expiry) VALUES (?, '1', ?)"
                : (in_array(strtolower((string)($spDb->type ?? 'mysql')), array('pgsql', 'postgres'), true)
                    ? "INSERT INTO {$kvTbl} (k, v, expiry) VALUES (?, '1', ?) ON CONFLICT (k) DO NOTHING"
                    : "INSERT IGNORE INTO {$kvTbl} (k, v, expiry) VALUES (?, '1', ?)");
            $claimStmt = $spPdo->prepare($insSql);
            $claimStmt->execute(array($replayDbKey, $replayExp));
            if ($claimStmt->rowCount() < 1) {
                http_response_code(409);
                echo json_encode(array('code' => 1, 'msg' => 'store_push payload already processed'));
                exit;
            }
            $dbClaimed = true;
        } elseif (function_exists('cache_shared_get') && cache_shared_get($replayKey)) {
            http_response_code(409);
            echo json_encode(array('code' => 1, 'msg' => 'store_push payload already processed'));
            exit;
        }
        try {
            $batchRes = \App\Service\Content\DomainReplaceService::runBatch($pushReps, 300);
        } catch (\Throwable $e) {
            if ($dbClaimed && $spPdo instanceof \PDO) {
                try {
                    $relKv = $spPdo->prepare("DELETE FROM {$kvTbl} WHERE k = ?");
                    $relKv->execute(array($replayDbKey));
                } catch (\Throwable $ignore) {}
            }
            if (function_exists('cache_delete')) cache_delete($replayKey);
            http_response_code(503);
            echo json_encode(array('code' => 1, 'msg' => 'store_push execution error, please retry'));
            exit;
        }
        if (0 !== intval($batchRes['code'] ?? 0)) {
            if ($dbClaimed && $spPdo instanceof \PDO) {
                try {
                    $relKv = $spPdo->prepare("DELETE FROM {$kvTbl} WHERE k = ?");
                    $relKv->execute(array($replayDbKey));
                } catch (\Throwable $ignore) {}
            }
            if (function_exists('cache_delete')) cache_delete($replayKey);
            http_response_code(503);
            echo json_encode(array('code' => 1, 'msg' => $batchRes['msg'] ?? 'store_push batch failed, please retry'));
            exit;
        }
        $pushDone = intval($batchRes['changed'] ?? 0);
        if (function_exists('cache_shared_set')) {
            cache_shared_set($replayKey, 1, max(60, $pushExp - time() + 60));
        }
        // 发布前检查修复（A-5）：敏感批量替换审计留痕——'_audit' 后缀通道按 LoggerService
        // 永久结论恒落盘（isAuditChannel），补「谁在何时替换了什么」的溯源面
        xn_log(xn_json_encode(array(
            'source' => isset($pushData['source']) ? substr((string)$pushData['source'], 0, 64) : '',
            'replacements' => count($pushReps),
            'updated' => $pushDone,
            'pushed_at' => isset($pushData['pushed_at']) ? substr((string)$pushData['pushed_at'], 0, 32) : '',
        )), 'store_push_audit');
        echo json_encode(array('code' => 0, 'msg' => 'ok', 'updated' => $pushDone));
        exit;

    default:
        http_response_code(400);
        exit('unknown route');
}
