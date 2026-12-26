<?php
namespace App\Service\Collection\Traits;

use App\Service\Collection\ApiImportService;
use App\Service\Collection\CollectionCategoryService;
use App\Service\Collection\CollectionScheduleService;
use App\Service\Collection\LegacyVideoBindingService;
use App\Service\Collection\VideoCategoryCatalog;
use App\Service\Collection\VideoMatchRuleService;
use App\Service\Collection\VideoOriginService;
use App\Service\Collection\VideoRemarksService;
use App\Service\Collection\VideoVersionService;

/**
 * 视频采集入库、查重匹配与播放源合并（从 ApiExecutionService 拆分）
 */
trait ApiVideoImportTrait
{
    /**
     * 视频采集页入库（importVideo 主流程）：按 conf['bind'][$code] 的「源类型名→cid」映射逐条处理——
     * 默认按「去除首尾空白后的片名 + 本地分类」取候选，再核对豆瓣 ID / 年份；
     * 自定义模式只核对用户选择的字段，未选分类时可跨分类匹配。
     * 同页新增/更新立即刷新内存索引。
     * 持站点级采集锁，在主库事务中重新查重并写入，避免不同源或异步请求并发重复插入。
     * 新条目 videoRowPayload 组装载荷 → RepositoryFactory::vod()->insert → video_vid_create
     * → 分类计数 +1 → applyPosterAndTag（海报/标签补充更新）。down_pic=1 且函数可用时先
     * https_request_multi 限量预取新增条目海报；失败或超限保留外链，后续可在附件管理补同步。
     * ⚠ 未绑定分类（conf['bind'][$code] 缺失）直接 exit(lang('api_no_set'))，不是返回值失败。
     * 入库转义边界在 videoRowPayload（htmlspecialchars/xn_html_safe/xn_url_strip），结果行输出已转义。
     * @param array $data fetchJson/fetchVideoJson 的返回结构（须含 'data' 源数据行列表）
     * @param string $code 采集源编码
     * @param array|null $fastOptions 内部快速入库策略；NULL 保持普通采集行为
     * @param callable|null $onCommit 内部批次回执，必须与视频及版本来源在同一事务保存
     * @return array 每条一行的展示文本（序号 + 名称 + 着色结果描述），供拼接输出
     */
    public static function importVideoData($data, $code, ?array $fastOptions = null, ?callable $onCommit = null, ?array &$skipped = null)
    {
        $skipped = array('confirm' => 0, 'origin' => 0, 'unbound' => 0, 'player' => 0);
        \App\Service\System\ArticleTagSchema::ensureReady();
        VideoOriginService::ensureReady();
        $conf = _SERVER('conf');
        if ($fastOptions !== null) {
            if (!in_array($fastOptions['mode'] ?? '', ['skip', 'update'], true)
                || !array_key_exists($fastOptions['scope'] ?? '', ApiImportService::fastDbUpdateScopeOptions())) throw new \InvalidArgumentException('快速采集策略无效');
            $data['data'] = self::normalizeFastVideoRows($data['data']);
            // Fast imports keep their existing external-poster / lazy-tag behavior.
            $conf['down_pic'] = 0;
        }
        $matchRule = VideoMatchRuleService::settings($conf);
        $param = array('filter' => 0);
        $config = $conf['api_api']['vod'];
        $players = $conf['vodplayer'];
        if (!isset($conf['bind'][$code])) {
            throw new \RuntimeException(lang('api_no_set'));
        }
        $savedBindings = (array)$conf['bind'][$code];
        // 分类目录在采集锁外获取；入库时仍在事务内重新校验本地分类和父级。
        $catalog = VideoCategoryCatalog::forImport((string)($conf['api'][$code]['api'] ?? ''), $savedBindings, $data['data'], $code);
        $ress = array();

        // 采集性能专项：并发预取新增条目的海报，替代逐张串行下载（curl_multi，SSRF 逐跳校验）。
        // 条件与 applyPosterAndTag 一致（down_pic 开启）、仅新增条目（已存在的走 mergePlayUpdates 不下载）、
        // 键与 videoRowPayload 的 $arr['pic'] 同口径；失败/超限保留外链，禁止单发回退绕过整批预算。
        $poster_prefetch = array();
        if (!empty($conf['down_pic']) && $conf['down_pic'] == 1 && function_exists('https_request_multi')) {
            $apicate = CollectionCategoryService::videoBindings($savedBindings, catalog: $catalog);
            $origins = VideoOriginService::context($data['data'], (string)$code);
            $existing_vods = self::findExistingVideos($data['data'], $apicate, $matchRule, [], $origins['excluded']);
            $prefetch_urls = array();
            foreach ($data['data'] as $pv) {
                $cid = CollectionCategoryService::videoTarget($apicate, $pv);
                if (!$cid || empty($pv['vod_name'])) continue;
                $origin = VideoOriginService::resolve($pv, $origins);
                if ($origin['row'] || $origin['blocked']) continue;
                $candidates = $existing_vods[self::videoIdentity(self::storedVodName($pv['vod_name']), $cid, $matchRule)] ?? array();
                if (self::matchingVideo($candidates, VideoMatchRuleService::sourceMetadata($pv, $cid), $matchRule, $origins['excluded'][(int)($pv['vod_id'] ?? 0)] ?? [])) continue;
                if (!preg_match('#^https?://#i', (string)($pv['vod_pic'] ?? ''))) continue;
                $pu = xn_url_strip($pv['vod_pic']);
                if ('' !== $pu) $prefetch_urls[$pu] = $pu;
            }
            if ($prefetch_urls) {
                try {
                    $poster_prefetch = https_request_multi(array_values($prefetch_urls), 10, 5, 3145728);
                } catch (\Throwable $e) {
                    $poster_prefetch = array();
                    xn_log('collection image prefetch failed: ' . $e->getMessage(), 'attachment_error');
                }
                $ready = count(array_filter($poster_prefetch, static fn($bytes) => is_string($bytes) && $bytes !== ''));
                $deferred = count($prefetch_urls) - $ready;
                if ($deferred > 0) {
                    xn_log('collection image prefetch deferred ' . $deferred . ' URL(s): request failed or batch limit reached '
                        . '(4 concurrent, 24 MiB total, 100 URLs, 20 seconds). External URLs are preserved; retry in attachment management.', 'attachment_error');
                }
            }
        }

        \App\Service\System\ContentSchema::ensure();
        $db = _SERVER('db');
        $pdo = $db->connect();
        if (!$pdo || $db->inTransaction()) throw new \RuntimeException('采集数据库暂不可用，请稍后重试');
        // 同站视频采集按页串行写入；远程取页、海报下载均不占用此锁。
        $lock = 'collect_vod_' . substr(hash('sha256', $db->tablepre . $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 32);
        $stmt = $pdo->prepare('SELECT GET_LOCK(?, 30)');
        $stmt->execute(array($lock));
        if ((int)$stmt->fetchColumn() !== 1) throw new \RuntimeException('其他视频采集正在入库，请稍后重试当前页');
        $created = $renamed = $categoryCounts = $touched = $movedCategories = $receipts = $pendingOrigins = $touchDateVids = array();
        \App\Repository\DbTableRepository::withoutPageCacheBump(function () use (
            &$created, &$renamed, &$categoryCounts, &$touched, &$movedCategories, &$receipts, &$pendingOrigins, &$touchDateVids, &$ress, &$skipped,
            $db, $pdo, $lock, $savedBindings, $catalog, $code, $data, $matchRule, $fastOptions, $players, $param, $config, $onCommit
        ) {
        try {
            if (!$db->beginTransaction()) throw new \RuntimeException('无法开始采集事务');
            $apicate = CollectionCategoryService::videoBindings($savedBindings, catalog: $catalog);
            LegacyVideoBindingService::checkBeforeImport($code, $savedBindings, $catalog);
            $origins = VideoOriginService::context($data['data'], (string)$code);
            $existing_vods = self::findExistingVideos($data['data'], $apicate, $matchRule,
                $fastOptions !== null ? array_keys(ApiImportService::fastDbDiffLabels()) : [], $origins['excluded']);
            $candidates = $origins['rows'];
            foreach ($existing_vods as $rows) foreach ($rows as $vid => $row) $candidates[$vid] = $row;
            if (!empty($candidates) && stripos((string)($db->type ?? 'mysql'), 'sqlite') === false) {
                $candVids = array_values(array_unique(array_filter(array_map('intval', array_keys($candidates)), static fn($id) => $id > 0)));
                sort($candVids);
                if (!empty($candVids)) {
                    $vodTbl = $db->qi($db->tablepre . 'vod');
                    $vodColsSql = implode(', ', array_map(array($db, 'qi'), \App\Service\Content\VideoService::allColumns()));
                    foreach (array_chunk($candVids, 500) as $vidChunk) {
                        $ph = implode(',', array_fill(0, count($vidChunk), '?'));
                        $lkSel = $pdo->prepare("SELECT {$vodColsSql} FROM {$vodTbl} WHERE vid IN ({$ph}) ORDER BY vid ASC FOR UPDATE");
                        if ($lkSel && $lkSel->execute($vidChunk)) {
                            foreach ($lkSel->fetchAll(\PDO::FETCH_ASSOC) as $freshRow) {
                                $fVid = (int)$freshRow['vid'];
                                if (isset($candidates[$fVid])) {
                                    $manualCid = $candidates[$fVid]['_manual_cid'] ?? null;
                                    $candidates[$fVid] = array_merge($candidates[$fVid], $freshRow);
                                    if ($manualCid !== null) $candidates[$fVid]['_manual_cid'] = $manualCid;
                                }
                                if (isset($origins['rows'][$fVid])) {
                                    $mCid = $origins['rows'][$fVid]['_manual_cid'] ?? null;
                                    $origins['rows'][$fVid] = array_merge($origins['rows'][$fVid], $freshRow);
                                    if ($mCid !== null) $origins['rows'][$fVid]['_manual_cid'] = $mCid;
                                }
                                foreach ($existing_vods as $idKey => $bucket) {
                                    if (isset($bucket[$fVid])) {
                                        $existing_vods[$idKey][$fVid] = array_merge($bucket[$fVid], $freshRow);
                                    }
                                }
                            }
                        }
                    }
                }
            }
            $versionStates = VideoVersionService::load($candidates);
            $originalStates = $versionStates;
            foreach ($data['data'] as $k => $v) {
                // 豆瓣编号可作重复判定依据：源站乱填的「1 OR 1=1」「tt123」按整数截取会变成 1/0 之类的假编号，
                // 把不相干的影片判成同一部。只认纯数字，其余按无编号处理
                if (isset($v['vod_douban_id']) && !preg_match('/^\s*\d{1,10}\s*$/D', (string)$v['vod_douban_id'])) $v['vod_douban_id'] = 0;
                $color = 'red';
                $des = '';
                $msg = '';
                $arr = array();
                $receipt = ['vid'=>0, 'cid'=>0, 'vod_name'=>self::storedVodName($v['vod_name'] ?? ''), 'action_type'=>'skip', 'result_status'=>'unbound', 'diff_fields'=>[], 'diff_snapshot'=>[]];
                $cid = CollectionCategoryService::videoTarget($apicate, $v);
                if (!$cid) {
                    $skipped[CollectionCategoryService::bindingPending($apicate, $v) ? 'confirm' : 'unbound']++;
                    // 上线前审计修复（H-A2）：$v['type_name'] 来自远端采集接口，
                    // 原样拼入 $ress 后经 api_res.html 裸 echo（采集=任意第三方源的信任边界，存储型后台 XSS）。
                    $des = lang('api_type_ok') . htmlspecialchars((string)$v['type_name'], ENT_QUOTES, 'UTF-8');
                } elseif (self::storedVodName($v['vod_name'] ?? '') === '') {
                    $des = lang('api_url_err');
                } else {
                    $origin = VideoOriginService::resolve($v, $origins);
                    if ($origin['blocked']) {
                        $skipped['origin']++;
                        $receipt['result_status'] = 'origin_pending';
                        $ress[] = ($k + 1) . '、' . htmlspecialchars($v['vod_name'], ENT_QUOTES, 'UTF-8') . ' <font color="orange">历史来源待确认，已保留原影片和播放地址；请到视频管理的分类核对确认。</font>';
                        if ($fastOptions !== null) $receipts[] = $receipt;
                        continue;
                    }
                    if (!empty($origin['row']['_manual_cid'])) $cid = (int)$origin['row']['cid'];
                    $payload = self::videoRowPayload($v, $cid, $players, $param);
                    $arr = $payload['arr'];
                    if ($fastOptions !== null) $arr['uptime'] = \App\Service\Content\VideoService::fitColumns(['uptime'=>htmlspecialchars(trim((string)($v['vod_time'] ?? '')), ENT_QUOTES, 'UTF-8')])['uptime'];
                    $cid = $arr['cid'];
                    $tags = $payload['tags'];
                    $cj_play_from_arr = $payload['cj_play_from'];
                    $cj_play_url_arr = $payload['cj_play_url'];
                    $cj_play_server_arr = $payload['cj_play_server'];
                    $cj_play_note_arr = $payload['cj_play_note'];
                    $identity = self::videoIdentity($arr['name'], $cid, $matchRule);
                    $owner = VideoVersionService::owner((string)$code, (int)$arr['vod_id']);
                    $info = $origin['row'] ?? self::matchingVideo($existing_vods[$identity] ?? array(), $arr, $matchRule, $origins['excluded'][(int)$arr['vod_id']] ?? []);
                    if (!$info && !$cj_play_from_arr && !empty($payload['dropped_from'])) {
                        // 源站线路在本站都没有对应播放器：照常新建只会在前台发布一个没有任何播放线路的空壳页面，
                        // 而逐条提示在自动翻页里一闪而过。新片不入库并计入未入库原因（完成提示、任务页、错误日志都能看到）；已有影片仍按原规则更新。
                        $skipped['player']++;
                        $receipt['result_status'] = 'skip';
                        $ress[] = ($k + 1) . '、' . htmlspecialchars($v['vod_name'], ENT_QUOTES, 'UTF-8') . " <font color='orange'>未入库：源站线路 "
                            . htmlspecialchars(implode(',', array_unique($payload['dropped_from'])), ENT_QUOTES, 'UTF-8') . ' 在本站没有对应播放器，请在「配置采集」中核对播放器</font>';
                        if ($fastOptions !== null) $receipts[] = $receipt;
                        continue;
                    }
                    if (!$info) {
                        $vid = \App\Repository\RepositoryFactory::vod()->insert($arr);
                        if (!$vid) throw new \RuntimeException('视频入库失败，本页已回滚，请重试');
                        $categoryCounts[$cid] = ($categoryCounts[$cid] ?? 0) + 1;
                        $color = 'green';
                        $des = lang('api_db_ok');
                        if (count($cj_play_from_arr) > substr_count($arr['play_from'], '$$$') + 1) $des .= ' 线路数已达上限';
                        // 同一页后续条目必须看到刚插入的影片和最新播放组。
                        $existing_vods[$identity][$vid] = array_merge($arr, array('vid' => $vid));
                        $versionStates[$vid] = VideoVersionService::seed($arr, $owner);
                        $created[$vid] = array('vid' => $vid, 'cid' => $cid, 'tags' => $tags, 'arr' => $arr);
                        $touched[$vid] = $vid;
                        $receipt['action_type'] = $receipt['result_status'] = 'create';
                    } else {
                        $vid = $info['vid'];
                        if ($fastOptions !== null) {
                            $nextState = $versionStates[$vid];
                            $update = self::fastVideoUpdate($v, $payload, $info, $fastOptions['scope'], $config, $owner, $nextState);
                            $receipt['diff_fields'] = ApiImportService::fastDbDiffFields($info, $update);
                            $receipt['diff_snapshot'] = ApiImportService::fastDbDiffSnapshot($info, $update);
                            $receipt['result_status'] = !$receipt['diff_fields'] ? 'unchanged' : ($fastOptions['mode'] === 'skip' ? 'skipped_update' : 'update');
                            if ($fastOptions['mode'] === 'skip') $update = [];
                            else $versionStates[$vid] = $nextState;
                            if ($receipt['result_status'] === 'update') $receipt['action_type'] = 'update';
                        } else {
                            $update = self::mergePlayUpdates($info, $cj_play_from_arr, $cj_play_url_arr, $cj_play_server_arr, $cj_play_note_arr, $config, $des, $color, $owner, $versionStates[$vid]);
                            // Remarks have their own update rule; unchanged/disabled play updates must not suppress them.
                            $updateRules = array_map('trim', explode(',', (string)($config['uprule'] ?? '')));
                            if (in_array('d', $updateRules, true) && trim($arr['remarks']) !== ''
                                && $arr['remarks'] !== (string)($info['remarks'] ?? '')) {
                                if (VideoRemarksService::isRegression((string)($info['remarks'] ?? ''), $arr['remarks'])) {
                                    $des .= ($des !== '' ? ' ' : '') . lang('api_remarks_kept');
                                } else {
                                    $update['remarks'] = $arr['remarks'];
                                    $color = 'green';
                                    $des .= ($des !== '' ? ' ' : '') . lang('api_remarks_up');
                                }
                            }
                            $update['create_date'] = time();
                            // 只整理首尾空白；站长改过的片名不跟随源站
                            if ($info['name'] !== $arr['name'] && self::storedVodName(htmlspecialchars_decode((string)$info['name'], ENT_QUOTES)) === $arr['name']) {
                                $update['name'] = $renamed[(int)$vid] = $arr['name'];
                            }
                            // 本地为空，或本地值就是上次从这个来源得到的值时，跟随源站更正；站长改过的保留
                            $before = $origins['evidence'][(int)$arr['vod_id']] ?? array();
                            foreach (array('year' => 'vod_year', 'douban_id' => 'vod_douban_id') as $field => $sourceField) {
                                if (empty($arr[$field]) || (string)$arr[$field] === (string)($info[$field] ?? '')) continue;
                                if (empty($info[$field]) || (isset($origin['row']) && (int)($before[$sourceField] ?? 0) === (int)$info[$field])) $update[$field] = $arr[$field];
                            }
                        }
                        // 事务内直接写仓储，补齐列宽截断避免多源合并溢出 play_from/play_server/play_note(255) 触发严格模式 1406
                        $fitUpdate = \App\Service\Content\VideoService::fitColumns($update);
                        if ($update) {
                            if (count($update) === 1 && isset($update['create_date'])) {
                                // 仅刷新时间戳的已有影片延后合并为 1 条 WHERE vid IN (...) UPDATE
                                $touchDateVids[(int)$vid] = (int)$update['create_date'];
                            } else {
                                unset($touchDateVids[(int)$vid]);
                                if (FALSE === \App\Repository\RepositoryFactory::vod()->update(array('vid' => $vid), $fitUpdate)) {
                                    throw new \RuntimeException('视频更新失败，本页已回滚，请重试');
                                }
                            }
                        }
                        if (isset($update['cid']) && (int)$update['cid'] !== (int)$info['cid']) {
                            if (isset($created[$vid])) {
                                // A row created earlier in this page has no index yet: insert only its final category.
                                $oldCid = (int)$created[$vid]['cid'];
                                if (--$categoryCounts[$oldCid] === 0) unset($categoryCounts[$oldCid]);
                                $categoryCounts[(int)$update['cid']] = ($categoryCounts[(int)$update['cid']] ?? 0) + 1;
                                $created[$vid]['cid'] = (int)$update['cid'];
                                $created[$vid]['arr']['cid'] = (int)$update['cid'];
                            } else {
                                // 只改已有的索引行：未发布的影片没有索引行，不能在这里补出来
                                if (\App\Repository\RepositoryFactory::vodVid()->update(['vid'=>(int)$vid], ['cid'=>(int)$update['cid']]) === false) throw new \RuntimeException('视频分类关联更新失败');
                                if (\App\Repository\RepositoryFactory::table('vod_sticky', 'vid')->update(['vid'=>(int)$vid], ['cid'=>(int)$update['cid']]) === false) throw new \RuntimeException('视频推荐分类更新失败');
                            }
                            $movedCategories[(int)$info['cid']] = $movedCategories[(int)$update['cid']] = true;
                        }
                        self::refreshCandidate($existing_vods, $identity, $info, $fitUpdate, $matchRule);
                        // 没有改动的影片不必清缓存，「仅新增」模式下整页都可能是这种情况
                        if ($update) $touched[$vid] = $vid;
                    }
                    $sourceRecord = VideoOriginService::withEvidence($v, $origins);
                    $pendingOrigins[] = array('item' => $sourceRecord, 'row' => $existing_vods[$identity][$vid], 'verified' => true);
                    VideoOriginService::rememberContext($origins, $sourceRecord, $existing_vods[$identity][$vid]);
                    $receipt['vid'] = (int)$vid;
                    $receipt['cid'] = (int)($existing_vods[$identity][$vid]['cid'] ?? $cid);
                    // 本站无对应播放器的来源整组被剔除：显式提示，避免「采集完成」却丢了播放地址
                    if (!empty($payload['dropped_from'])) {
                        $msg .= " <font color='orange'>（未配置播放器，已跳过来源：" . htmlspecialchars(implode(',', array_unique($payload['dropped_from'])), ENT_QUOTES, 'UTF-8') . '）</font>';
                    }
                }
                if ($fastOptions !== null) $receipts[] = $receipt;
                $ress[] = ($k + 1) . '、' . htmlspecialchars($v['vod_name'], ENT_QUOTES, 'UTF-8') . " <font color='{$color}'>" . $des . '</font>' . $msg . '';
            }
            foreach (array_chunk($created, 500) as $chunk) {
                $indexes = array_map(static fn($item) => array('vid' => $item['vid'], 'cid' => $item['cid']), $chunk);
                if (\App\Repository\RepositoryFactory::vodVid()->bigInsert($indexes) !== count($indexes)) {
                    throw new \RuntimeException('视频分类关联写入失败，本页已回滚，请重试');
                }
            }
            foreach ($categoryCounts as $cid => $count) {
                if (!\App\Service\Content\CateService::update(intval($cid), array('videos+' => $count))) throw new \RuntimeException('分类计数更新失败，本页已回滚，请重试');
            }
            if ($movedCategories) {
                $cateTable = $db->qi($db->tablepre . 'cate'); $indexTable = $db->qi($db->tablepre . 'vod_vid');
                $ids = array_keys($movedCategories);
                $countStmt = $pdo->prepare('UPDATE ' . $cateTable . ' c SET c.videos=(SELECT COUNT(*) FROM ' . $indexTable . ' v WHERE v.cid=c.cid) WHERE c.cid IN (' . implode(',', array_fill(0,count($ids),'?')) . ')');
                if (!$countStmt || !$countStmt->execute($ids)) throw new \RuntimeException('分类计数更新失败');
            }
            if ($touchDateVids) {
                $nowTouch = max($touchDateVids);
                foreach (array_chunk(array_keys($touchDateVids), 500) as $vidChunk) {
                    if (FALSE === \App\Repository\RepositoryFactory::vod()->update(array('vid' => $vidChunk), array('create_date' => $nowTouch))) {
                        throw new \RuntimeException('视频更新失败，本页已回滚，请重试');
                    }
                }
            }
            if ($pendingOrigins) {
                VideoOriginService::rememberBatch((string)$code, $pendingOrigins);
            }
            $changedStates = array();
            foreach ($versionStates as $vid => $state) {
                if (isset($originalStates[$vid]) ? $state !== $originalStates[$vid] : !empty($state['groups'])) $changedStates[$vid] = $state;
            }
            VideoVersionService::save($changedStates);
            if ($onCommit !== null) $onCommit($receipts);
            if (!$db->commit()) throw new \RuntimeException('采集提交失败，请重试当前页');
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        } finally {
            $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute(array($lock));
        }
        });
        // 提交后仅对已有影片一次性批量失效单行缓存（新建影片入库前不存在 vod_{vid} 缓存）
        $updatedExistingVids = array_values(array_diff($touched, array_keys($created)));
        if ($updatedExistingVids) {
            content_cache_delete('vod_', $updatedExistingVids);
        }
        if ($movedCategories) \App\Service\Content\CateService::deleteCache();
        // 改名的老片可能是待审核/草稿：不能借改名重新写进搜索索引
        if ($renamed && !empty($conf['es_on'])) {
            $visible = \App\Repository\RepositoryFactory::vod()->builder()->select(array('vid'))
                ->whereIn('vid', array_keys($renamed))->whereIn('status', \App\Service\Content\ContentVisibilityService::videoStatuses())->get();
            $renamed = is_array($visible) ? array_intersect_key($renamed, array_column($visible, 'vid', 'vid')) : array();
        }
        \App\Service\System\ElasticService::indexVideos(array_map(static fn($item) => (string)$item['arr']['name'], $created) + $renamed);
        if ($fastOptions !== null) {
            if ($touched) page_cache_bump();
            if ($created || $movedCategories) \App\Service\Front\TypeService::bumpFacets();
            return $ress;
        }
        CollectionScheduleService::logSkipped((string)$code, $skipped);
        if ($created) {
            // 影片已提交：海报/标签后处理出错不能再跳过下面的缓存失效
            try {
                self::syncCreatedPostersAndTags($created, $conf, $poster_prefetch);
            } catch (\Throwable $e) {
                xn_log('collection poster/tag sync failed: ' . $e->getMessage(), 'error');
            }
        }
        if ($touched) page_cache_bump();
        if ($created || $movedCategories) \App\Service\Front\TypeService::bumpFacets();
        return $ress;
    }

    private static function normalizeFastVideoRows(array $rows): array
    {
        $defaults = self::videoRowDefaults();
        foreach ($rows as &$row) {
            if (!is_array($row)) throw new \RuntimeException('快速入库数据格式错误');
            $row = self::flattenSourceRow($row) + $defaults;
        }
        return $rows;
    }

    /** The same calculation is used by the fast preview and the locked importer. */
    private static function fastVideoUpdate(array $source, array $payload, array $info, string $scope, array $config, string $owner, array &$state): array
    {
        $update = ApiImportService::fastDbFilterUpdateRowByScope(ApiImportService::fastDbBuildUpdateRow($source, $payload['arr']['cid']), $scope);
        if (isset($update['remarks']) && VideoRemarksService::isRegression((string)($info['remarks'] ?? ''), (string)$update['remarks'])) {
            unset($update['remarks']);
        }
        foreach (['play_from','play_url','play_server','play_note'] as $field) unset($update[$field]);
        // 源站没给的资料是空串或 0，不能拿来清空本地已有内容；0 只对数值字段算「没给」，首字母「0」等文字照常更新
        $zeroIsEmpty = array('cid', 'uptime', 'vod_id', 'year', 'douban_id', 'douban_score');
        $update = array_filter($update, static fn($value, $field) => (string)$value !== ''
            && !(in_array($field, $zeroIsEmpty, true) && is_numeric($value) && (float)$value == 0), ARRAY_FILTER_USE_BOTH);
        // 已存到本站或 FTP 的海报不换回外链
        if (isset($update['pic']) && self::storedPoster((string)($info['pic'] ?? ''))) unset($update['pic']);
        if (in_array($scope, ['all','play'], true)) {
            // Choosing fast "update play" authorizes updates, while shared ownership still protects other HD entries.
            $config['uprule'] = 'a'; $des = ''; $color = '';
            $update += self::mergePlayUpdates($info, $payload['cj_play_from'], $payload['cj_play_url'], $payload['cj_play_server'], $payload['cj_play_note'], $config, $des, $color, $owner, $state);
        }
        foreach ($update as $field => $value) {
            if (ApiImportService::fastDbSameValue($field, $info[$field] ?? '', $value)) unset($update[$field]);
        }
        return $update;
    }

    private static function storedPoster(string $pic): bool
    {
        if ($pic === '') return false;
        if (!preg_match('#^https?://#i', $pic) || \App\Service\System\AttachmentStorage::localPath($pic) !== '') return true;
        $public = (string)\App\Service\System\AttachmentStorage::settings()['public_url'];
        return $public !== '' && str_starts_with(html_entity_decode($pic, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $public . '/');
    }

    /** Read-only fast preview, retaining every same-name candidate and the configured matching rule. */
    public static function previewFastVideoData(array $items, string $code, string $scope): array
    {
        VideoOriginService::ensureReady();
        $conf = _SERVER('conf'); $rule = VideoMatchRuleService::settings($conf);
        $items = self::normalizeFastVideoRows($items);
        $saved = (array)($conf['bind'][$code] ?? []);
        $catalog = VideoCategoryCatalog::forImport((string)($conf['api'][$code]['api'] ?? ''), $saved, $items, $code);
        $bindings = CollectionCategoryService::videoBindings($saved, catalog: $catalog);
        $origins = VideoOriginService::context($items, $code);
        $candidates = self::findExistingVideos($items, $bindings, $rule, array_keys(ApiImportService::fastDbDiffLabels()), $origins['excluded']);
        $rows = $origins['rows']; foreach ($candidates as $bucket) foreach ($bucket as $vid => $row) $rows[$vid] = $row;
        $states = VideoVersionService::load($rows); $result = []; $previewId = -1;
        foreach ($items as $source) {
            $cid = CollectionCategoryService::videoTarget($bindings, $source);
            $name = self::storedVodName($source['vod_name']);
            $row = ['vod_name'=>(string)$source['vod_name'], 'type_name'=>$source['type_name'], 'vod_id'=>(int)$source['vod_id'], 'cid'=>$cid, 'vod_time'=>$source['vod_time'] ?? '', 'vid'=>0, 'diff_fields'=>[], 'diff_snapshot'=>[]];
            if ($cid < 1 || $name === '') { $row['status']='unbound'; $result[]=$row; continue; }
            $origin = VideoOriginService::resolve($source, $origins);
            if ($origin['blocked']) { $row['status']='origin_pending'; $row['reason']='历史来源待确认，请先到分类核对确认'; $result[]=$row; continue; }
            if (!empty($origin['row']['_manual_cid'])) $row['cid'] = $cid = (int)$origin['row']['cid'];
            $payload = self::videoRowPayload($source, $cid, $conf['vodplayer'] ?? [], ['filter'=>0]);
            $identity = self::videoIdentity($name, $cid, $rule);
            $info = $origin['row'] ?? self::matchingVideo($candidates[$identity] ?? [], $payload['arr'], $rule, $origins['excluded'][(int)$row['vod_id']] ?? []);
            $owner = VideoVersionService::owner($code, (int)$source['vod_id']);
            if ($info) {
                $vid = (int)$info['vid'];
                $update = self::fastVideoUpdate($source, $payload, $info, $scope, $conf['api_api']['vod'] ?? [], $owner, $states[$vid]);
                $row['vid'] = max(0, $vid);
                $row['diff_fields'] = ApiImportService::fastDbDiffFields($info, $update);
                $row['diff_snapshot'] = ApiImportService::fastDbDiffSnapshot($info, $update);
                $row['status'] = $row['diff_fields'] ? 'updatable' : 'unchanged';
                self::refreshCandidate($candidates, $identity, $info, $update, $rule);
            } else {
                if (!$payload['cj_play_from'] && !empty($payload['dropped_from'])) {
                    // 与 importVideoData() 同一条规则：线路在本站都没有对应播放器的新片不会入库，也不参与后续条目的匹配
                    $row['status'] = 'skip';
                    $row['reason'] = '源站线路 ' . implode(',', array_unique($payload['dropped_from'])) . ' 在本站没有对应播放器';
                    $result[] = $row; continue;
                }
                $row['status'] = 'importable'; $vid = $previewId--;
                $candidates[$identity][$vid] = $payload['arr'] + ['vid'=>$vid];
                $states[$vid] = VideoVersionService::seed($payload['arr'], $owner);
            }
            VideoOriginService::rememberContext($origins, VideoOriginService::withEvidence($source, $origins), $candidates[$identity][$vid]);
            $result[] = $row;
        }
        return $result;
    }

    /** 片名已经过 storedVodName()；只有启用分类条件时才按本地 cid 分桶。 */
    private static function videoIdentity(string $name, $cid, ?array $rule = null): string
    {
        $rule = $rule ?? VideoMatchRuleService::settings(_SERVER('conf'));
        return (VideoMatchRuleService::usesCategory($rule) ? (int)$cid : 0) . ':' . $name;
    }

    /** 同页后续条目要按更新后的数据匹配：写入本条所在的桶；影片原先在别的桶（改过片名或分类）时，那一份同步更新，已不属于那里就移走。 */
    private static function refreshCandidate(array &$buckets, string $identity, array $info, array $update, array $rule): void
    {
        $bucketOf = static fn(array $row): string => self::videoIdentity(self::storedVodName(htmlspecialchars_decode((string)$row['name'], ENT_QUOTES)), $row['cid'], $rule);
        $vid = $info['vid'];
        $row = array_merge($info, $update);
        $old = $bucketOf($info);
        if ($old !== $identity && isset($buckets[$old][$vid])) {
            if ($bucketOf($row) === $old) $buckets[$old][$vid] = $row;
            else unset($buckets[$old][$vid]);
        }
        $buckets[$identity][$vid] = $row;
    }

    /** 默认规则核对元数据冲突；自定义规则按管理员选择的条件匹配。 */
    private static function matchingVideo(array $candidates, array $incoming, ?array $rule = null, array $excluded = []): ?array
    {
        if ($excluded) $candidates=array_diff_key($candidates,$excluded);
        $rule = $rule ?? VideoMatchRuleService::settings(_SERVER('conf'));
        $id = max(0, (int)($incoming['douban_id'] ?? 0));
        if ($rule['mode'] === 'custom') {
            // 即使只勾选片名，两边不同的有效豆瓣编号也不能共用播放记录。
            if ($id) $candidates = array_filter($candidates, static fn($row) => empty($row['douban_id']) || $id === (int)$row['douban_id']);
            return VideoMatchRuleService::matchCustom($candidates, $incoming, $rule);
        }
        $year = max(0, (int)($incoming['year'] ?? 0));
        $best = array(); $bestScore = -1;
        foreach ($candidates as $row) {
            $rowId = max(0, (int)($row['douban_id'] ?? 0));
            $rowYear = max(0, (int)($row['year'] ?? 0));
            if (!VideoOriginService::compatible($year,$id,$row)) continue;
            $sameId = $id && $id === $rowId;
            // 相同豆瓣 ID 优先；缺失信息不作为冲突，但不能随意挑选同名重拍片。
            $score = $sameId ? 10 : (($id === $rowId && $year === $rowYear) ? 8 : (($year && $year === $rowYear) ? 4 : 0));
            if ($score > $bestScore) { $best = array(); $bestScore = $score; }
            if ($score === $bestScore) $best[] = $row;
        }
        if (!$best) return null;
        $ids = $years = array();
        foreach ($best as $row) {
            if (!empty($row['douban_id'])) $ids[(int)$row['douban_id']] = true;
            if (!empty($row['year'])) $years[(int)$row['year']] = true;
        }
        if (count($ids) > 1 || ($bestScore !== 10 && count($years) > 1)) return null;
        usort($best, static fn($a, $b) => (int)$a['vid'] <=> (int)$b['vid']);
        return $best[0];
    }

    /**
     * 分批查重，不使用默认分页上限；正式写入时由调用方的驱动事务保证读主库。
     * 对未命中的片名再兼容历史前后空格，避免升级后旧记录被当成新影片。
     * 保留同名候选，交 matchingVideo 核对作品信息，不在采集时删除用户已有内容。
     */
    private static function findExistingVideos(array $items, array $bindings, ?array $rule = null, array $extraFields = [], array $excluded = []): array
    {
        $rule = $rule ?? VideoMatchRuleService::settings(_SERVER('conf'));
        $useCategory = VideoMatchRuleService::usesCategory($rule);
        $wanted = $names = $cids = $found = array();
        foreach ($items as $item) {
            $cid = CollectionCategoryService::videoTarget($bindings, $item);
            if (!$cid) continue;
            $name = self::storedVodName($item['vod_name'] ?? '');
            if ($name === '') continue;
            $wanted[self::videoIdentity($name, $cid, $rule)] = $name;
            $names[$name] = $name;
            $raw = \App\Service\Content\VideoService::fitColumns(array('name' => htmlspecialchars((string)$item['vod_name'], ENT_QUOTES, 'UTF-8')));
            $names[$raw['name']] = $raw['name'];
            $cids[$cid] = $cid;
        }
        if (!$wanted) return $found;
        $fields = array('vid', 'cid', 'alias', 'name', 'year', 'douban_id', 'remarks', 'play_from', 'play_url', 'play_server', 'play_note');
        $fields = array_values(array_unique(array_merge($fields, $extraFields)));
        if ($rule['mode'] === 'custom') $fields = array_values(array_unique(array_merge($fields, $rule['fields'])));
        $remember = static function (array $rows) use (&$found, $wanted, $rule) {
            foreach ($rows as $row) {
                $key = self::videoIdentity(self::storedVodName(htmlspecialchars_decode($row['name'], ENT_QUOTES)), $row['cid'], $rule);
                if (isset($wanted[$key])) $found[$key][$row['vid']] = $row;
            }
        };
        foreach (array_chunk(array_values($names), 500) as $chunk) {
            $query = \App\Repository\RepositoryFactory::vod()->builder()->select($fields)->whereIn('name', $chunk);
            if ($useCategory) $query->whereIn('cid', array_values($cids));
            $rows = $query->get();
            if ($rows === false) throw new \RuntimeException('视频查重失败，已停止本页采集');
            $remember($rows);
        }
        $missing = array();
        foreach ($items as $item) {
            $cid = CollectionCategoryService::videoTarget($bindings, $item);
            if (!$cid) continue;
            $name = self::storedVodName($item['vod_name'] ?? '');
            $key = self::videoIdentity($name, $cid, $rule);
            if ($name !== '' && !self::matchingVideo($found[$key] ?? array(), VideoMatchRuleService::sourceMetadata($item, $cid), $rule, $excluded[(int)($item['vod_id'] ?? 0)] ?? [])) $missing[$key] = true;
        }
        if ($missing) {
            $db = _SERVER('db');
            $prefix = $db->tablepre;
            if (!preg_match('/^[A-Za-z0-9_]+$/', $prefix)) throw new \RuntimeException('无效的数据表前缀');
            $table = $db->qi($prefix . 'vod');
            // 只取轻量元数据，再按匹配 vid 取播放地址；兼容旧全角空格、NBSP 等首尾空白。
            $cidSql = implode(',', array_fill(0, count($cids), '?'));
            $categorySql = $useCategory ? "cid IN ($cidSql) AND " : '';
            $spaces = preg_split('//u', " \t\r\n\v\f\u{0085}\u{00A0}\u{1680}\u{2000}\u{2001}\u{2002}\u{2003}\u{2004}\u{2005}\u{2006}\u{2007}\u{2008}\u{2009}\u{200A}\u{200B}\u{2028}\u{2029}\u{202F}\u{205F}\u{3000}\u{FEFF}", -1, PREG_SPLIT_NO_EMPTY);
            $patterns = array_map(static fn($space) => $space . '%', $spaces);
            foreach ($missing as $key => $_) $patterns[] = strtr($wanted[$key], array('=' => '==', '%' => '=%', '_' => '=_')) . '%';
            $legacyIds = array();
            foreach (array_chunk(array_unique($patterns), 100) as $chunk) {
                $prefixSql = implode(' OR ', array_fill(0, count($chunk), "name LIKE ? ESCAPE '='"));
                $params = array_merge($useCategory ? array_values($cids) : array(), $chunk);
                $stmt = $db->prepare_execute("SELECT vid,cid,name FROM {$table} WHERE {$categorySql}($prefixSql)", $params);
                if (!$stmt) throw new \RuntimeException('历史视频查重失败，已停止本页采集');
                while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                    $key = self::videoIdentity(self::storedVodName(htmlspecialchars_decode($row['name'], ENT_QUOTES)), $row['cid'], $rule);
                    if (isset($missing[$key])) $legacyIds[(int)$row['vid']] = (int)$row['vid'];
                }
            }
            foreach (array_chunk($legacyIds, 500) as $chunk) {
                $rows = \App\Repository\RepositoryFactory::vod()->builder()->select($fields)->whereIn('vid', $chunk)->get();
                if ($rows === false) throw new \RuntimeException('历史视频读取失败，已停止本页采集');
                $remember($rows);
            }
        }
        return $found;
    }

    /**
     * 采集源单行（MacCMS 字段）→ vod 入库载荷：数值字段 intval/floatval、文本字段
     * htmlspecialchars(ENT_QUOTES)、content 过 xn_html_safe、pic 仅认 http(s) 且过 xn_url_strip。
     * play 族（vod_play_from/url/server/note）按 '$$$' 拆组，剔除空组与本站无播放器（$players）的组，
     * play_url/server/note 重join时再过 xn_url_strip 字符闸（防前台属性逃逸，入库侧落点）。
     * @param array $v 源数据行（vod_name/vod_pic/vod_play_from… 原始 JSON 行）
     * @param int|string $cid 目标分类 ID（conf['bind'][$code][$type_name]）
     * @param array $players 本站播放器表 conf['vodplayer']，键=播放器名（不在表内的播放组被剔除）
     * @param array $param 采集选项（filter>0 时按 filter_from 名单跳过播放组；现行调用恒 filter=0）
     * @return array {arr: vod 插入载荷, tags: 标签串, cj_play_from/cj_play_url/cj_play_server/cj_play_note: 拆组后的播放组数组}
     */
    private static function videoRowPayload($v, $cid, $players, $param): array
    {
        $arr = array();
        $arr['vod_id'] = max(0, min(4294967295, intval($v['vod_id'] ?? 0)));
        $arr['name'] = self::storedVodName($v['vod_name']);
        $arr['en'] = htmlspecialchars((string)($v['vod_en'] ?? ''), ENT_QUOTES);
        $arr['sub'] = htmlspecialchars(ApiImportService::sourcePlainText($v['vod_sub'] ?? ''), ENT_QUOTES);
        $arr['letter'] = htmlspecialchars((string)($v['vod_letter'] ?? ''), ENT_QUOTES);
        // 不采信源站 vod_status：MacCMS 源 1=已发布，本站 1=待审核，口径相反；前台只放行 status=0。
        // 源站接口只输出已发布内容，入库一律记为通过（与 fastDb 快速采集同口径）。
        $arr['status'] = 0;
        $arr['views'] = max(0, min(2147483647, intval($v['vod_hits'] ?? 0)));
        $arr['total'] = max(0, min(16777215, intval($v['vod_total'] ?? 0)));
        $arr['serial'] = max(0, min(16777215, intval($v['vod_serial'] ?? 0)));
        $arr['actor'] = htmlspecialchars(bull_format_text(ApiImportService::sourcePlainText($v['vod_actor'] ?? ''), true), ENT_QUOTES);
        $arr['director'] = htmlspecialchars(bull_format_text(ApiImportService::sourcePlainText($v['vod_director'] ?? ''), true), ENT_QUOTES);
        $arr['writer'] = htmlspecialchars(bull_format_text(ApiImportService::sourcePlainText($v['vod_writer'] ?? ''), true), ENT_QUOTES);
        $arr['blurb'] = htmlspecialchars(ApiImportService::sourcePlainText($v['vod_blurb'] ?? ''), ENT_QUOTES);
        // 文本字段先去 HTML 标签（见 ApiImportService::sourcePlainText）；备注不再把 / | 、 换成逗号，保留「HD/中字」原样
        $arr['remarks'] = htmlspecialchars(ApiImportService::sourcePlainText($v['vod_remarks'] ?? ''), ENT_QUOTES);
        $arr['area'] = htmlspecialchars(ApiImportService::sourcePlainText($v['vod_area'] ?? ''), ENT_QUOTES);
        $arr['lang'] = htmlspecialchars(ApiImportService::sourcePlainText($v['vod_lang'] ?? ''), ENT_QUOTES);
        $arr['year'] = max(0, min(9999, intval($v['vod_year'] ?? 0)));
        $arr['douban_id'] = max(0, min(4294967295, intval($v['vod_douban_id'] ?? 0)));
        $arr['douban_score'] = min(9.9, max(0.0, round(floatval($v['vod_douban_score'] ?? 0), 1)));
        $arr['content'] = xn_html_safe($v['vod_content'] ?? '');
        $arr['pic'] = preg_match('#^https?://#i', (string)($v['vod_pic'] ?? '')) ? xn_url_strip((string)$v['vod_pic']) : '';
        $arr['create_date'] = time();
        $arr['cid'] = intval($cid);
        $get_tag = get_tag((string)($v['vod_name'] ?? ''));
        // 源站可能缺 area/lang/year/type_name，直接复用上面已清洗的值
        $tags = $arr['area'] . ',' . $arr['lang'] . ',' . $arr['year'] . ',' . htmlspecialchars((string)($v['type_name'] ?? ''), ENT_QUOTES) . ',' . htmlspecialchars((string)$get_tag, ENT_QUOTES);
        $arr['alias'] = uniq_id();
        if (empty($v['vod_play_url'])) {
            $v['vod_play_url'] = '';
        }

        // 先做字符闸（剔引号/尖括号/控制符）再按 $$$ 拆组，避免剥离字符后拼出新的 $$$ 分隔或脚本协议
        $sources = explode('$$$', xn_url_strip((string)($v['vod_play_from'] ?? '')));
        $sourceUrls = explode('$$$', xn_url_strip((string)($v['vod_play_url'] ?? '')));
        $sourceServers = explode('$$$', xn_url_strip((string)($v['vod_play_server'] ?? '')));
        $sourceNotes = explode('$$$', xn_url_strip((string)($v['vod_play_note'] ?? '')));
        $cj_play_from_arr = $cj_play_url_arr = $cj_play_server_arr = $cj_play_note_arr = $positions = array();
        $dropped_from = array();
        foreach ($sources as $kk => $vv) {
            if (empty($vv) || empty($players[$vv])) {
                '' !== trim((string)$vv) and $dropped_from[] = (string)$vv;
                continue;
            }
            if (($param['filter'] ?? 0) > 0 && in_array($vv, explode(',', $param['filter_from'] ?? ''), true)) {
                continue;
            }
            $url = self::filterPlayUrlScheme(rtrim((string)($sourceUrls[$kk] ?? ''), '#'));
            if (isset($positions[$vv])) {
                // 同一条源数据中的重复播放组是并列资源，不是先后更新；保留全部不同地址。
                $index = $positions[$vv];
                $entries = array_merge(self::splitPlayEpisodes($cj_play_url_arr[$index]), self::splitPlayEpisodes($url));
                $cj_play_url_arr[$index] = implode('#', array_unique(array_filter($entries, static fn($entry) => $entry !== '')));
                continue;
            }
            $positions[$vv] = count($cj_play_from_arr);
            $cj_play_from_arr[] = $vv;
            $cj_play_url_arr[] = $url;
            $cj_play_server_arr[] = $sourceServers[$kk] ?? '';
            $cj_play_note_arr[] = $sourceNotes[$kk] ?? '';
        }
        // play_from 放不下的线路整条跳过（规则同 mergePlayUpdates），四个字段的分组始终一一对应；
        // 返回的 cj_* 仍是全部线路，已有影片靠它更新自己已经存下的线路
        $kept = array();
        foreach ($cj_play_from_arr as $i => $source) {
            if (self::playFromFits($kept, $source)) $kept[$i] = $source;
        }
        $arr['play_from'] = implode('$$$', $kept);
        // play 族入库字符闸：剔除引号/尖括号/控制字符，并在组尾 $ 与 $$$ 之间补 # 防止分隔位左移把下一组集名变成地址
        $arr['play_url'] = xn_url_strip(self::joinPlayUrlGroups(array_intersect_key($cj_play_url_arr, $kept)));
        $arr['play_server'] = self::alignPlayMeta($kept, $cj_play_server_arr);
        $arr['play_note'] = self::alignPlayMeta($kept, $cj_play_note_arr);

        return array(
            // 按 vod 列宽截断（防 SQLSTATE[22001] Data too long：actor/blurb/writer/sub 等采集字段超长）
            'arr' => \App\Service\Content\VideoService::fitColumns($arr),
            'tags' => $tags,
            'cj_play_from' => $cj_play_from_arr,
            'cj_play_url' => $cj_play_url_arr,
            'cj_play_server' => $cj_play_server_arr,
            'cj_play_note' => $cj_play_note_arr,
            'dropped_from' => $dropped_from,
        );
    }

    /**
     * 远端片名 → 去除首尾空白（保留片名内部空格）→ 转义 → vod 列宽截断。
     * 入库（videoRowPayload）与查重（importVideoData whereIn / 预取跳过）必须共用本函数，否则口径漂移即重复入库。
     * @param mixed $name 远端 vod_name 原文
     * @return string 与 vod.name 存储值逐字节一致的文本
     */
    private static function storedVodName($name): string
    {
        $name = preg_replace('/^[\\s\\p{Z}\\x{200B}\\x{FEFF}]+|[\\s\\p{Z}\\x{200B}\\x{FEFF}]+$/u', '', (string)$name) ?? trim((string)$name);
        $row = \App\Service\Content\VideoService::fitColumns(array('name' => htmlspecialchars($name, ENT_QUOTES, 'UTF-8')));
        return (string)$row['name'];
    }

    /** 与播放页同一套切集规则，见 VideoService::splitPlayEpisodes()。@return string[] */
    private static function splitPlayEpisodes(string $group): array
    {
        return \App\Service\Content\VideoService::splitPlayEpisodes($group);
    }

    /** play_from 列宽 255：再加一条线路是否还放得下。 */
    private static function playFromFits(array $from, string $source): bool
    {
        return mb_strlen(implode('$$$', array_merge($from, array($source))), 'UTF-8') <= 255;
    }

    /**
     * 按 $from 的线路顺序拼接 server/note：缺的补空，分组数始终与 play_from 相同；
     * 超过列宽时从最后一条线路起清空说明，不截断分隔符。
     */
    private static function alignPlayMeta(array $from, array $values, int $maxLen = 255): string
    {
        $out = array();
        foreach ($from as $i => $_) $out[] = (string)($values[$i] ?? '');
        for ($i = count($out) - 1; $i >= 0 && mb_strlen(implode('$$$', $out), 'UTF-8') > $maxLen; $i--) $out[$i] = '';
        return xn_url_strip(\App\Service\Content\VideoService::fitText(implode('$$$', $out), $maxLen));
    }

    /** 与 VideoService::playData() 一致的单集地址提取 */
    private static function extractPlayEpisodeUrl(string $ep): string
    {
        $trimmed = trim($ep);
        if (preg_match('#^(.*)\$(https?://.*)$#i', $trimmed, $em)) {
            return trim($em[2]);
        }
        if (preg_match('#^https?://#i', $trimmed)) {
            return $trimmed;
        }
        $pos = strpos($trimmed, '$');
        return trim(false === $pos ? $trimmed : substr($trimmed, $pos + 1));
    }

    /** 校验单集（及包含 `#` 实体时按字面 `#` 切出的每一段）都不携带非 http/https 协议 */
    private static function playEpisodeSchemeAllowed(string $ep): bool
    {
        $url = self::extractPlayEpisodeUrl($ep);
        if (!xn_url_scheme_ok($url, array('http', 'https')) || (function_exists('xn_url_probe') && str_contains(xn_url_probe($url), '\\'))) {
            return false;
        }
        if (str_contains($ep, '#')) {
            foreach (explode('#', $ep) as $piece) {
                $trimmed = trim($piece);
                if ($trimmed === '') continue;
                if (!preg_match('#^https?://#i', $trimmed) && !str_contains($trimmed, '$')) continue;
                $partUrl = self::extractPlayEpisodeUrl($trimmed);
                if (!xn_url_scheme_ok($partUrl, array('http', 'https')) || (function_exists('xn_url_probe') && str_contains(xn_url_probe($partUrl), '\\'))) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * 单个播放组（`集名$地址#集名$地址`）逐集协议闸：地址带 scheme（含 HTML 实体/控制符混淆）时只放行 http/https，
     * javascript:/data:/vbscript: 等整集剔除；无 scheme 的解析 ID（如 `第1集$abc123`）和空地址集（`第1集$`）原样保留。
     * @param string $group 单个播放组原文
     * @return string 过滤后的播放组
     */
    private static function filterPlayUrlScheme(string $group): string
    {
        if ('' === $group) return '';
        $out = array();
        foreach (self::splitPlayEpisodes($group) as $ep) {
            if (self::playEpisodeSchemeAllowed($ep)) {
                $out[] = $ep;
            }
        }
        return implode('#', $out);
    }

    /**
     * 用 `$$$` 拼接多条播放线路：若非末段线路以 `$` 结尾（如空地址集 `第1集$`），补 `#` 与 `$$$` 隔开，
     * 防止 `explode('$$$')` 贪婪左切把下一条线路的集名吞成播放地址。
     * @param array<int,string> $groups
     */
    public static function joinPlayUrlGroups(array $groups): string
    {
        $vals = array_values($groups);
        $last = count($vals) - 1;
        for ($i = 0; $i < $last; $i++) {
            $g = (string)$vals[$i];
            if (str_ends_with($g, '$')) {
                $g .= '#';
            }
            $vals[$i] = $g;
        }
        if ($last >= 0) {
            $vals[$last] = (string)$vals[$last];
        }
        return implode('$$$', $vals);
    }

    /** 多线路播放地址统一协议闸（保持线路段数不变，防 `$`+`$$$` 分隔错位） */
    public static function filterPlayUrlGroups(string $playUrl): string
    {
        $groups = array();
        foreach (explode('$$$', $playUrl) as $group) {
            $groups[] = self::filterPlayUrlScheme($group);
        }
        return self::joinPlayUrlGroups($groups);
    }

    /**
     * 批量处理新建影片的海报转存与标签落库：
     * - 标签走单次事务内 TagFlowService::postBatch + bigUpdate 批量回写 vod.tag，消除 N×40 SQL 与逐条 fsync；
     * - 已预取成功且开启 down_pic 的海报仍在事务外完成文件转存，并沿用 withUrlReference / cleanupCollected 保护引用计数。
     */
    private static function syncCreatedPostersAndTags(array $created, array $conf, array $prefetch = array()): void
    {
        $picByVid = array();
        if (!empty($conf['down_pic'])) {
            $storage = null;
            foreach ($created as $item) {
                $arr = $item['arr'] ?? array();
                $bytes = !empty($arr['pic']) ? ($prefetch[$arr['pic']] ?? null) : null;
                if (!is_string($bytes) || $bytes === '') continue;
                try {
                    if ($storage === null) {
                        $storage = \App\Service\System\AttachmentStorage::settings(true);
                    }
                    $asset = \App\Service\System\AttachmentService::transfer($arr['pic'], $storage['backend'], $storage, $bytes);
                    $picByVid[(int)$item['vid']] = $asset['url'];
                } catch (\Throwable $e) {
                    xn_log('collection image sync failed: ' . $e->getMessage(), 'attachment_error');
                }
            }
        }

        $tagInputs = array();
        foreach ($created as $item) {
            $vid = (int)$item['vid'];
            if (!empty($item['tags'])) $tagInputs[$vid] = (string)$item['tags'];
        }

        $tagByVid = array();
        $db = _SERVER('db');
        $writeTags = static function (array $tagInputs, bool $assumeNew) use ($db, $picByVid, &$tagByVid): void {
            \App\Repository\DbTableRepository::withoutPageCacheBump(static function () use ($db, $tagInputs, $assumeNew, $picByVid, &$tagByVid) {
                $inTx = $db && !$db->inTransaction() && $db->beginTransaction();
                // 事务内的写失败必须抛出来，才能回滚并进入重试/暂存；默认模式下只返回 false
                $strict = $inTx && method_exists($db, 'setStrictTxException');
                $prevStrict = $strict && method_exists($db, 'isStrictTxException') ? (bool)$db->isStrictTxException() : false;
                $strict and $db->setStrictTxException(true);
                try {
                    $rawTags = \App\Service\Content\TagFlowService::postBatch($tagInputs, false, $assumeNew);
                    $bulkTagUpdates = array();
                    foreach ($rawTags as $vid => $tagJson) {
                        $tagJson = self::fitTagJson((string)$tagJson);
                        if ($tagJson === '') continue;
                        $tagByVid[$vid] = $tagJson;
                        // 不含本地海报的条目走单条 CASE WHEN 批量回写；含本地海报的条目留给 withUrlReference 事务保护
                        if (!isset($picByVid[$vid])) {
                            $bulkTagUpdates[$vid] = array('tag' => $tagJson);
                        }
                    }
                    if ($bulkTagUpdates) {
                        foreach (array_chunk($bulkTagUpdates, 200, true) as $chunk) {
                            \App\Repository\RepositoryFactory::vod()->bigUpdate(array('vid' => array_keys($chunk)), $chunk, NULL, false);
                        }
                    }
                    if ($inTx && !$db->commit()) throw new \RuntimeException('标签写入提交失败');
                } catch (\Throwable $e) {
                    if ($inTx && $db->inTransaction()) $db->rollBack();
                    throw $e;
                } finally {
                    $strict and $db->setStrictTxException($prevStrict);
                }
            });
        };
        if ($tagInputs) {
            for ($try = 1; $try <= 3; $try++) {
                try {
                    $writeTags($tagInputs, true);
                    break;
                } catch (\Throwable $e) {
                    $tagByVid = array();
                    if ($try < 3) { usleep(100000 * $try); continue; }
                    xn_log('collection tag write deferred, vids=' . implode(',', array_slice(array_keys($tagInputs), 0, 50)) . ': ' . $e->getMessage(), 'error');
                    self::deferTags($tagInputs);
                }
            }
        }
        self::retryDeferredTags($writeTags, $tagInputs);

        foreach ($picByVid as $vid => $picUrl) {
            $vod_update = array('pic' => $picUrl);
            if (isset($tagByVid[$vid])) $vod_update['tag'] = $tagByVid[$vid];
            try {
                $save = static fn() => \App\Repository\DbTableRepository::withoutPageCacheBump(
                    static fn() => \App\Service\Content\VideoService::update($vid, $vod_update)
                );
                $saved = \App\Service\System\AttachmentService::withUrlReference($picUrl, $save);
                if ($saved === false) throw new \RuntimeException(lang('update_thread_failed'));
            } catch (\Throwable $e) {
                xn_log('collection image reference deferred: ' . $e->getMessage(), 'attachment_error');
                unset($vod_update['pic']);
                if ($vod_update) {
                    \App\Repository\DbTableRepository::withoutPageCacheBump(
                        static fn() => \App\Service\Content\VideoService::update($vid, $vod_update)
                    );
                }
            }
            if (!empty($vod_update['pic'])) {
                try { \App\Service\System\AttachmentService::cleanupCollected($vod_update['pic']); }
                catch (\Throwable $e) { xn_log('collection image cleanup deferred: ' . $e->getMessage(), 'attachment_error'); }
            }
        }
    }

    /**
     * 待补标签队列直接读库：kv_get() 带进程内副本，长时间运行的采集进程会一直看不到别的进程写入的内容。
     */
    private static function deferredTagState(): ?array
    {
        $row = \App\Repository\RepositoryFactory::table('kv', 'k')->findOne(array('k' => 'collect_tag_retry'));
        $state = is_array($row) ? xn_json_decode((string)($row['v'] ?? '')) : NULL;
        return is_array($state) ? $state : NULL;
    }

    /** 标签多次写入失败后暂存，下次采集入库时补写；最多保留最近 500 部影片。 */
    private static function deferTags(array $tagInputs): void
    {
        try {
            $saved = self::deferredTagState();
            $items = (is_array($saved['items'] ?? null) ? $saved['items'] : array());
            $items = array_slice($tagInputs + $items, 0, 500, true);
            kv_set('collect_tag_retry', array('tries' => 0, 'items' => $items));
        } catch (\Throwable $e) {
            xn_log('collection tag defer failed: ' . $e->getMessage(), 'error');
        }
    }

    /** 补写之前暂存的标签：只补仍存在且还没有标签的影片；连续 5 次失败后放弃并留日志。 */
    private static function retryDeferredTags(callable $writeTags, array $current): void
    {
        $saved = null;
        try {
            $saved = self::deferredTagState();
            $items = is_array($saved['items'] ?? null) ? array_diff_key($saved['items'], $current) : array();
            if (!$items) return;
            // 直接用查询构造器：Repository::find() 把查询失败也变成空数组，会被当成「影片都已删除」而清空队列
            $found = \App\Repository\RepositoryFactory::vod()->builder()->select(array('vid', 'tag'))->whereIn('vid', array_map('intval', array_keys($items)))->get();
            if (!is_array($found)) throw new \RuntimeException('影片读取失败');
            $rows = array_column($found, null, 'vid');
            $items = array_filter(array_intersect_key($items, $rows), static fn($vid) => '' === (string)($rows[$vid]['tag'] ?? ''), ARRAY_FILTER_USE_KEY);
            if ($items) {
                $writeTags($items, false);
                content_cache_delete('vod_', array_keys($items));
            }
            $rest = array_intersect_key($saved['items'], $current);
            $rest ? kv_set('collect_tag_retry', array('tries' => 0, 'items' => $rest)) : kv_delete('collect_tag_retry');
        } catch (\Throwable $e) {
            // 队列本身没读出来时只记日志：此时回写会把待补的标签清空
            if (!is_array($saved) || !is_array($saved['items'] ?? null)) {
                xn_log('collection deferred tag retry skipped: ' . $e->getMessage(), 'error');
                return;
            }
            $tries = (int)($saved['tries'] ?? 0) + 1;
            xn_log('collection deferred tag retry ' . $tries . ' failed: ' . $e->getMessage(), 'error');
            try {
                $tries >= 5 ? kv_delete('collect_tag_retry') : kv_set('collect_tag_retry', array('tries' => $tries, 'items' => $saved['items'] ?? array()));
            } catch (\Throwable $ignored) {
                xn_log('collection deferred tag state save failed: ' . $ignored->getMessage(), 'error');
            }
        }
    }

    private static function fitTagJson(string $tagJson): string
    {
        return \App\Service\Content\TagFlowService::fitTagJson($tagJson);
    }

    /**
     * 重名视频的播放组合并（仅当 conf['api_api']['vod']['uprule'] 含 'a' 才动作）：
     * 采集组名库里没有 → 整组追加；已有且 play_url 不同 → 替换该组
     * （urlrole=1 时按 '#' 分集与旧值合并去重）。电影的 HD / HD粤语等版本入口单独保护：
     * 同一来源条目的入口更新地址，其他资源/版本保留；普通剧集仍遵循原有合并/覆盖规则。
     * 每次操作都基于已合并的最新播放组。
     * 仅在真发生合并时返回 play_from/play_url/play_server/play_note
     * （后三者出 xn_url_strip 字符闸；play_from 原样）。
     * @param array $info 库中既有 vod 行（取 play_from/play_url/play_server/play_note）
     * @param array $cj_play_from_arr 采集侧播放组名数组（videoRowPayload 产出）
     * @param array $cj_play_url_arr 采集侧播放地址数组（与上同键位）
     * @param array $cj_play_server_arr 采集侧 server 数组
     * @param array $cj_play_note_arr 采集侧 note 数组
     * @param array $config conf['api_api']['vod']（uprule/urlrole 升级规则）
     * @param string $des 引用出参：追加结果描述（无需更新/新增组/更新组等 lang 文案）
     * @param string $color 引用出参：发生合并时改写为 'green'
     * @return array 待 video_update 的字段集；无需更新时为空数组
     */
    private static function mergePlayUpdates(array $info, array $cj_play_from_arr, array $cj_play_url_arr, array $cj_play_server_arr, array $cj_play_note_arr, array $config, &$des, &$color, string $owner, array &$versionState): array
    {
        if (strpos(',' . ($config['uprule'] ?? ''), 'a') === false || !$cj_play_from_arr) return array();
        $from = empty($info['play_from']) ? array() : explode('$$$', $info['play_from']);
        // 组尾 `$#` 里的 `#` 是 joinPlayUrlGroups() 拼接时补的，不算内容，否则每次都会被当成地址有变化
        $urls = array_map(static fn($group) => str_ends_with($group, '$#') ? substr($group, 0, -1) : $group, explode('$$$', (string)$info['play_url']));
        $servers = explode('$$$', (string)$info['play_server']);
        $notes = explode('$$$', (string)$info['play_note']);
        $changed = false;
        foreach ($cj_play_from_arr as $k => $source) {
            if ($source === '') { $des .= lang('api_play_err'); continue; }
            $url = xn_url_strip($cj_play_url_arr[$k] ?? '');
            // 源站这次没给地址：不新增空线路，已有线路的地址和版本归属都保持原样
            if ($url === '') { $des .= lang('api_code_nup'); continue; }
            // 依据当前播放组查找；即使两个来源地址相同，也应保留各自的线路。
            $index = array_search($source, $from, true);
            // 放不下的新线路整条跳过，保持 play_from 与 play_url 分组严格对齐，也不登记归属
            if ($index === false && !self::playFromFits($from, $source)) { $des .= ' 线路数已达上限'; continue; }
            $current = $index === false ? '' : ($urls[$index] ?? '');
            $groupState = $versionState['groups'][$source] ?? array();
            // 即使地址未变，也要认领完全一致的历史入口，后续换链才能按来源更新。
            $versions = VideoVersionService::merge($current, $url, $owner, $groupState);
            if ($groupState) $versionState['groups'][$source] = $groupState;
            else unset($versionState['groups'][$source]);
            // 先算出合并后的地址，和现有地址不同才算更新
            if ($url === $current) {
                $merged = $current;
            } elseif ($versions !== null) {
                $merged = $versions;
            } elseif (($config['urlrole'] ?? 0) == 1) {
                $entries = array_merge(self::splitPlayEpisodes($current), self::splitPlayEpisodes($url));
                $merged = implode('#', array_unique(array_filter($entries, static fn($entry) => $entry !== '')));
            } else {
                $merged = $url;
            }
            if ($index === false) {
                $index = count($from);
                $from[$index] = $source;
                $urls[$index] = $url;
                $servers[$index] = $cj_play_server_arr[$k] ?? '';
                $notes[$index] = $cj_play_note_arr[$k] ?? '';
                $changed = true;
                $color = 'green';
                $des .= lang('api_code_ok');
            } elseif ($merged !== $current) {
                $urls[$index] = $merged;
                $changed = true;
                $color = 'green';
                $des .= lang('api_code_up');
            } else {
                $des .= lang('api_code_nup');
            }
        }
        if (!$changed) return array();
        $alignedUrls = array();
        foreach ($from as $i => $_) {
            $alignedUrls[] = (string)($urls[$i] ?? '');
        }
        return array(
            'play_from' => implode('$$$', $from),
            'play_url' => xn_url_strip(self::joinPlayUrlGroups($alignedUrls)),
            'play_server' => self::alignPlayMeta($from, $servers),
            'play_note' => self::alignPlayMeta($from, $notes),
        );
    }
}
