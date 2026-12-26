<?php
namespace App\Service\Collection\Traits;

/**
 * fastDb 快速采集族（从 ApiImportService 拆出，Trait 组合，消除 898 行神类）
 * FASTDB_* 常量定义在 ApiImportService：trait 常量需 PHP 8.2+，本项目最低支持 8.0。
 */
trait ApiImportFastDbTrait
{
    /** Read-only preview uses the same matching and play-update planner as normal collection (chunked to bound peak memory on 64MB snapshots). */
    public static function fastDbPreview(string $code, int $sample_limit = 12, string $update_scope = 'all', bool $force_refresh = false): array
    {
        @set_time_limit(120);
        $sample_limit = max(1, $sample_limit);
        $preview = ['total'=>0,'importable'=>0,'updatable'=>0,'unchanged'=>0,'unbound'=>0,
            'samples'=>['importable'=>[],'updatable'=>[],'unchanged'=>[],'unbound'=>[]], 'unbound_types'=>[]];
        $items = self::fastDbLoadList($code, true, $force_refresh);
        foreach (array_chunk($items, 2000) as $chunk) {
            foreach (\App\Service\Collection\ApiExecutionService::previewFastVideoData($chunk, $code, $update_scope) as $row) {
                $status = $row['status']; $preview['total']++; $preview[$status]++;
                if ($status === 'unbound' && $row['type_name'] !== '') $preview['unbound_types'][$row['type_name']] = $row['type_name'];
                if (count($preview['samples'][$status]) < $sample_limit) $preview['samples'][$status][] = $row;
            }
        }
        $preview['unbound_types'] = array_values($preview['unbound_types']);
        return $preview;
    }

    public static function fastDbSnapshotFile(string $code): string
    {
        if (!preg_match('#^[a-zA-Z0-9_\-]+$#', $code)) {
            throw new \RuntimeException('非法的采集源标识');
        }
        return APP_PATH . 'runtime/' . $code . '.json';
    }

    public static function fastDbSnapshotDigest(string $code): string
    {
        $conffile = self::fastDbSnapshotFile($code);
        if (!is_file($conffile)) {
            self::fastDbLoadList($code, true, false);
        }
        $digest = @hash_file('sha256', $conffile);
        if (!is_string($digest) || $digest === '') {
            throw new \RuntimeException('无法计算快速采集数据摘要，请重试');
        }
        return $digest;
    }

    /** The batch's saved policy is authoritative; client policy fields are compatibility-only. */
    public static function fastDbRun(string $code, int $page, $limit, int $batch_id = 0, string $update_mode = 'skip', string $update_scope = 'all'): array
    {
        return \App\Service\Collection\CollectionBatchStateService::withLock($batch_id, static function () use ($code, $page, $batch_id) {
            $batch = \App\Service\Collection\CollectionBatchStateService::batch($batch_id);
            $state = \App\Service\Collection\CollectionBatchStateService::read($batch_id);
            $replay = \App\Service\Collection\CollectionBatchStateService::validate($batch, $state, $code, $page);
            if ($replay !== null) return $replay;
            // import 执行期严禁自动 TTL 刷新，防止中途快照变更导致 digest 不一致中断批次
            $items = self::fastDbLoadList($state['code'], false, false);
            $digest = self::fastDbSnapshotDigest($state['code']);
            if (isset($state['digest']) && !hash_equals($state['digest'], $digest)) {
                // 兼容升级前存量批次（旧批次摘要基于 json_encode($items)）
                $legacyDigest = hash('sha256', json_encode($items, JSON_THROW_ON_ERROR));
                if (!hash_equals($state['digest'], $legacyDigest)) {
                    throw new \RuntimeException('快速采集数据已变化，已导入内容保留；请重新创建批次');
                }
                $digest = $state['digest'];
            }
            $state['digest'] = $digest;
            $limit = (int)$state['limit']; $total = count($items); $maxPage = max(1, (int)ceil($total / $limit));
            if ($page > $maxPage) throw new \RuntimeException('采集页码超出数据范围');
            $slice = array_slice($items, ($page - 1) * $limit, $limit);
            $receipt = [];
            // Warm schema capability checks before entering the content transaction.
            \App\Service\Collection\ApiBatchService::supportsUpdatedNum();
            foreach (['action_type','result_status','diff_fields','diff_snapshot','update_scope'] as $field) \App\Service\Collection\ApiBatchService::itemSupportsField($field);
            \App\Service\Collection\ApiExecutionService::importVideoData(['data'=>$slice], $code,
                ['mode'=>$state['mode'], 'scope'=>$state['scope']],
                static function (array $rows) use (&$receipt, $batch_id, $page, $maxPage, $total, $state) {
                    $counts = ['create'=>0,'update'=>0,'skip'=>0]; $items = []; $time = time();
                    foreach ($rows as $row) {
                        $counts[$row['action_type']]++;
                        // Legacy item tables cannot distinguish updates/skips from inserts during rollback.
                        if (!\App\Service\Collection\ApiBatchService::itemSupportsField('action_type') && $row['action_type'] !== 'create') continue;
                        $row['batch_id'] = $batch_id; $row['create_date'] = $time; $row['update_scope'] = $state['scope'];
                        $row['diff_fields'] = json_encode($row['diff_fields'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                        $row['diff_snapshot'] = json_encode($row['diff_snapshot'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                        $items[] = $row;
                    }
                    foreach (array_chunk($items, 500) as $chunk) {
                        if (\App\Service\Collection\ApiBatchService::appendItems($batch_id, $chunk) !== count($chunk)) throw new \RuntimeException('批次明细保存失败，本页已回滚，请重试');
                    }
                    $update = ['processed_num+'=>count($rows),'imported_num+'=>$counts['create'],'updated_num+'=>$counts['update'],
                        'duplicate_num+'=>$counts['skip'],'last_page'=>$page,'total_num'=>$total,'status'=>$page >= $maxPage ? 1 : 0,
                        'finish_date'=>$page >= $maxPage ? $time : 0];
                    if (!\App\Service\Collection\ApiBatchService::update($batch_id, $update)) throw new \RuntimeException('批次进度保存失败，本页已回滚，请重试');
                    $receipt = ['status'=>$page >= $maxPage ? 'done' : 'progress','total'=>$total,'page'=>$page,'max_page'=>$maxPage,
                        'processed'=>count($rows),'inserted'=>$counts['create'],'updated'=>$counts['update'],'duplicates'=>$counts['skip'],
                        'batch_id'=>$batch_id,'next_page'=>$page + 1];
                    $state['receipt'] = $receipt;
                    \App\Service\Collection\CollectionBatchStateService::save($batch_id, $state);
                });
            return $receipt;
        });
    }

    /**
     * 读取采集源的快速入库数据列表：流式下载到独立临时文件、校验非空 list 后原子 rename 落盘；
     * 仅在 preview/prepare 阶段允许 TTL 刷新或手动强制刷新，import 阶段固定读取既有快照。
     */
    public static function fastDbLoadList(string $code, bool $allowRefresh = false, bool $forceRefresh = false): array
    {
        $conffile = self::fastDbSnapshotFile($code);
        $hasLocal = is_file($conffile);
        $needDownload = !$hasLocal;
        if ($hasLocal && $allowRefresh) {
            $mtime = @filemtime($conffile);
            if ($forceRefresh || ($mtime !== false && (time() - (int)$mtime) > self::FASTDB_SNAPSHOT_TTL)) {
                $needDownload = true;
            }
        }
        if ($needDownload) {
            $cb = \App\Service\System\CloudOpsService::storeBase();
            $arrlist = \App\Service\System\CloudOpsService::cloudPayload()['api'] ?? array();
            if (!empty($arrlist[$code]['fast_down'])) {
                $fast_url = \App\Service\System\CloudOpsService::storeUrl($arrlist[$code]['fast_down']);
            } else {
                $fast_url = ('' !== $cb) ? $cb . 'fast/' . $code . '.json' : '';
            }
            if ('' === $fast_url) {
                if ($hasLocal && !$forceRefresh) {
                    $needDownload = false;
                } else {
                    throw new \RuntimeException('未配置云端地址（cloud_api），无法获取快速入库数据');
                }
            }
        }
        if ($needDownload) {
            $dir = dirname($conffile);
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            $stageFile = $conffile . '.dl.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
            $dl = function_exists('http_download_to_file')
                ? http_download_to_file($fast_url, $stageFile, self::FASTDB_MAX_BYTES, 60, 3, '', 90, 'cloud')
                : array('ok' => false, 'error' => 'no_downloader');
            $validList = null;
            if (!empty($dl['ok']) && is_file($stageFile)) {
                $sz = @filesize($stageFile);
                if ($sz !== false && $sz > 0 && $sz <= self::FASTDB_MAX_BYTES) {
                    $rawStage = @file_get_contents($stageFile);
                    $probe = is_string($rawStage) ? xn_json_decode($rawStage) : null;
                    if (is_array($probe) && !empty($probe['list']) && is_array($probe['list'])) {
                        $validList = $probe['list'];
                    }
                }
            }
            if ($validList !== null) {
                $renamed = @rename($stageFile, $conffile);
                if (!$renamed) {
                    $renamed = @copy($stageFile, $conffile);
                    @unlink($stageFile);
                }
                clearstatcache(true, $conffile);
                if ($renamed) {
                    return $validList;
                }
            } else {
                @unlink($stageFile);
            }
            if (!$hasLocal || $forceRefresh) {
                $errReason = ($dl['error'] ?? '') === 'too_big' ? '快速数据包体积超过 64MB 安全上限' : "{$fast_url} 无有效 list";
                throw new \RuntimeException("该采集源未提供快速入库数据（{$errReason}）——请改用「采集」，或联系商店侧上架 fast 数据");
            }
        }
        clearstatcache(true, $conffile);
        $fsize = @filesize($conffile);
        if ($fsize === false || $fsize <= 0 || $fsize > self::FASTDB_MAX_BYTES) {
            throw new \RuntimeException("快速入库快照文件不可读或超出 64MB 限制（{$code}）");
        }
        $arr = xn_json_decode((string)file_get_contents($conffile));
        if (empty($arr['list']) || !is_array($arr['list'])) {
            throw new \RuntimeException("请联系客服处理无法获取 {$code} json数据");
        }
        return $arr['list'];
    }

    /**
     * 采集源纯文本字段取值：部分源会在备注、演员等字段里带 `<b>`、`<font color=red>` 甚至 `<script>`，
     * 入库后虽不会执行（随后仍做 htmlspecialchars），但会把标签原样显示在页面上。这里先解码实体
     * （源站已转义的 `&lt;b&gt;` 也一并处理），再删 script/style 整段和其余成对标签，`<br>`、`</p>` 换成空格。
     * 只删形如 `<字母…>` 的标签，「评分<8」这类单独的 `<` 原样保留。不含 `<` 与 `&` 的文本原样返回，
     * 已入库的普通数据比对时不会被判为「有变化」。
     * @param mixed $s 源站字段值
     * @return string 去标签后的纯文本（未转义，调用方负责 htmlspecialchars）
     */
    public static function sourcePlainText($s): string
    {
        $s = (string)$s;
        if (!str_contains($s, '<') && !str_contains($s, '&')) return $s;
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $s) ?? $s;
        $s = preg_replace('#<br\s*/?>|</p\s*>#i', ' ', $s) ?? $s;
        $s = preg_replace('#</?[a-zA-Z][^<>]*>#', '', $s) ?? $s;
        $s = preg_replace('/[ \t]{2,}/', ' ', $s) ?? $s;
        return trim($s);
    }

    /**
     * 把采集源行组装成可写入 vod 主表的完整行（与普通视频采集 videoRowPayload 入库口径严格一致）：
     * 文本展示字段（副标题/演员/导演/编剧/简介/备注/地区/语言）先经 sourcePlainText 去掉 HTML 标签，再统一
     * htmlspecialchars(ENT_QUOTES, UTF-8)；演员/导演/编剧再过 bull_format_text 统一分隔符（备注不过，保留「HD/中字」原样）；
     * content 经 xn_html_safe 富文本白名单净化；pic 仅接受 http(s) 协议并 xn_url_strip；
     * play_* 三字段经 xn_url_strip；douban_score 钳位 0~9.9；letter 优先取合法 vod_letter，否则取未转义英文名 ASCII 首字符。
     * @param array $v 采集源行（vod_* 键名）
     * @param int|string $cid 本地分类 id（内部 intval）
     * @param int $time create_date 时间戳（0=取当前 time()）
     * @return array 与 vod 表列对齐的完整行（views/sticky/tag 等系统列给默认值）
     */
    public static function fastDbBuildVodRow($v, $cid, $time = 0): array
    {
        $time = $time ?: time();
        $rawName = preg_replace('/^[\s\p{Z}\x{200B}\x{FEFF}]+|[\s\p{Z}\x{200B}\x{FEFF}]+$/u', '', (string)($v['vod_name'] ?? '')) ?? trim((string)($v['vod_name'] ?? ''));
        $rawEn = trim((string)($v['vod_en'] ?? ''));
        $rawLetter = trim((string)($v['vod_letter'] ?? ''));
        if ($rawLetter !== '' && preg_match('/^[A-Za-z0-9]$/', $rawLetter)) {
            $letter = strtoupper($rawLetter);
        } elseif ($rawEn !== '' && preg_match('/[A-Za-z0-9]/', $rawEn, $lm)) {
            $letter = strtoupper($lm[0]);
        } else {
            $letter = '';
        }
        $en = htmlspecialchars($rawEn, ENT_QUOTES, 'UTF-8');
        $fmtText = static function ($s): string {
            $str = self::sourcePlainText($s);
            return function_exists('bull_format_text') ? (string)bull_format_text($str, true) : $str;
        };
        // 按 vod 列宽截断（防 Data too long；update 行复用本函数，截断后 diff 才不会每次都判「有变化」）
        return \App\Service\Content\VideoService::fitColumns(array(
            'cid'          => intval($cid),
            'views'        => 0,
            'sticky'       => 0,
            'create_date'  => $time,
            'alias'        => '',
            'tag'          => '',
            'status'       => 0,
            'uptime'       => htmlspecialchars(trim((string)($v['vod_time'] ?? '')), ENT_QUOTES, 'UTF-8'),
            'vod_id'       => max(0, min(4294967295, intval($v['vod_id'] ?? 0))),
            'name'         => htmlspecialchars($rawName, ENT_QUOTES, 'UTF-8'),
            'sub'          => htmlspecialchars(trim(self::sourcePlainText($v['vod_sub'] ?? '')), ENT_QUOTES, 'UTF-8'),
            'en'           => $en,
            'letter'       => $letter,
            'pic'          => (preg_match('#^https?://#i', (string)($v['vod_pic'] ?? '')) ? xn_url_strip($v['vod_pic']) : ''),
            'pic_slide'    => '',
            'actor'        => htmlspecialchars($fmtText($v['vod_actor'] ?? ''), ENT_QUOTES, 'UTF-8'),
            'director'     => htmlspecialchars($fmtText($v['vod_director'] ?? ''), ENT_QUOTES, 'UTF-8'),
            'writer'       => htmlspecialchars($fmtText($v['vod_writer'] ?? ''), ENT_QUOTES, 'UTF-8'),
            'behind'       => '',
            'blurb'        => htmlspecialchars(self::sourcePlainText($v['vod_blurb'] ?? ''), ENT_QUOTES, 'UTF-8'),
            'remarks'      => htmlspecialchars(self::sourcePlainText($v['vod_remarks'] ?? ''), ENT_QUOTES, 'UTF-8'),
            'pubdate'      => '',
            'total'        => max(0, min(16777215, intval($v['vod_total'] ?? 0))),
            'serial'       => (string)max(0, min(16777215, intval($v['vod_serial'] ?? 0))),
            'area'         => htmlspecialchars(self::sourcePlainText($v['vod_area'] ?? ''), ENT_QUOTES, 'UTF-8'),
            'lang'         => htmlspecialchars(self::sourcePlainText($v['vod_lang'] ?? ''), ENT_QUOTES, 'UTF-8'),
            'year'         => max(0, min(9999, intval($v['vod_year'] ?? 0))),
            'version'      => '',
            'level'        => 0,
            'douban_id'    => max(0, min(4294967295, intval($v['vod_douban_id'] ?? 0))),
            'douban_score' => min(9.9, max(0.0, round(floatval($v['vod_douban_score'] ?? 0), 1))),
            'content'      => xn_html_safe((string)($v['vod_content'] ?? '')),
            'play_from'    => xn_url_strip($v['vod_play_from'] ?? ''),
            'play_server'  => xn_url_strip($v['vod_play_server'] ?? ''),
            'play_note'    => xn_url_strip($v['vod_play_note'] ?? ''),
            'play_url'     => \App\Service\Collection\ApiExecutionService::filterPlayUrlGroups(xn_url_strip((string)($v['vod_play_url'] ?? ''))),
            'cup'          => 0,
            'favorites'    => 0,
            'likes'        => 0,
        ));
    }

    /**
     * 更新场景专用行：复用 fastDbBuildVodRow（含同套入库转义）后，只保留 21 个允许被采集覆盖的列
     * （剔除 views/create_date/status/likes 等系统/统计列，避免覆盖回退本地数据）。
     * @param array $v 采集源行（vod_* 键名；签名未声明类型，按数组偏移使用）
     * @param int|string $cid 本地分类 id
     * @return array 可安全 update 到已有 vid 的列子集
     */
    public static function fastDbBuildUpdateRow($v, $cid): array
    {
        $row = self::fastDbBuildVodRow($v, $cid, time());
        return array(
            'cid'          => $row['cid'],
            'uptime'       => $row['uptime'],
            'vod_id'       => $row['vod_id'],
            'en'           => $row['en'],
            'letter'       => $row['letter'],
            'pic'          => $row['pic'],
            'actor'        => $row['actor'],
            'director'     => $row['director'],
            'writer'       => $row['writer'],
            'blurb'        => $row['blurb'],
            'remarks'      => $row['remarks'],
            'area'         => $row['area'],
            'lang'         => $row['lang'],
            'year'         => $row['year'],
            'douban_id'    => $row['douban_id'],
            'douban_score' => $row['douban_score'],
            'content'      => $row['content'],
            'play_from'    => $row['play_from'],
            'play_server'  => $row['play_server'],
            'play_note'    => $row['play_note'],
            'play_url'     => $row['play_url'],
        );
    }

    /**
     * 更新范围选项：update_scope 取值 => 中文标签，兼作 fastDbRun 中 scope 合法值的白名单。
     * @return array<string, string> 如 'all'=>'全部差异字段'
     */
    public static function fastDbUpdateScopeOptions(): array
    {
        return array(
            'all' => '全部差异字段',
            'play' => '仅播放器相关',
            'content' => '仅封面与简介资料',
            'meta' => '仅分类与基础资料',
        );
    }

    /**
     * 按更新范围抽取待比对/待写入列：play=播放器相关，content=封面简介资料，meta=分类与基础资料；
     * 'all' 的列集合直接取 fastDbDiffLabels 的键（新增可比对列需同步两处）。
     * @param array $update_row fastDbBuildUpdateRow 产物
     * @param string $update_scope 范围键；未知的取值回落 'all'
     * @return array 仅含该范围列的 update_row 子集（不存在的列跳过）
     */
    public static function fastDbFilterUpdateRowByScope(array $update_row, string $update_scope): array
    {
        $scopes = array(
            'all' => array_keys(self::fastDbDiffLabels()),
            'play' => array('uptime', 'play_from', 'play_server', 'play_note', 'play_url'),
            'content' => array('pic', 'actor', 'director', 'writer', 'blurb', 'remarks', 'content'),
            'meta' => array('cid', 'vod_id', 'en', 'letter', 'area', 'lang', 'year', 'douban_id', 'douban_score'),
        );
        $update_scope = isset($scopes[$update_scope]) ? $update_scope : 'all';
        $filtered = array();
        foreach ($scopes[$update_scope] as $field) {
            if (array_key_exists($field, $update_row)) {
                $filtered[$field] = $update_row[$field];
            }
        }
        return $filtered;
    }

    /**
     * 差异字段名清单（中文标签）：先把 $update_row 按 $update_scope 过滤，再逐列比较
     * （int 值按 intval 比，其余按 trim 后的字符串比）。
     * @param array $existing_row 根据当前查重规则选中的库内 vod 行
     * @param array $update_row 采集侧组装行（未过滤也可，内部会按 scope 过滤）
     * @param string $update_scope 比较范围
     * @return array<int, string> 有差异字段的中文标签列表（无差异=空数组）
     */
    public static function fastDbDiffFields(array $existing_row, array $update_row, string $update_scope = 'all'): array
    {
        $labels = self::fastDbDiffLabels();
        $update_row = self::fastDbFilterUpdateRowByScope($update_row, $update_scope);
        $diff_fields = array();
        foreach ($update_row as $field => $value) {
            $old_value = $existing_row[$field] ?? '';
            if (is_int($value)) {
                $new_normalized = intval($value);
                $old_normalized = intval($old_value);
            } else {
                $new_normalized = trim((string)$value);
                $old_normalized = trim((string)$old_value);
            }
            if ($new_normalized !== $old_normalized) {
                $diff_fields[] = $labels[$field] ?? $field;
            }
        }
        return $diff_fields;
    }

    /**
     * 差异快照：与 fastDbDiffFields 同套比较逻辑，但输出每字段的 field/label/old/new 四元组
     * （old/new 拍平成 string 存批次明细，供后台差异展示与回滚参考）。
     * @param array $existing_row 库内 vod 行
     * @param array $update_row 采集侧组装行
     * @param string $update_scope 比较范围
     * @return array<int, array{field:string,label:string,old:string,new:string}> 差异明细；无差异为空数组
     */
    public static function fastDbDiffSnapshot(array $existing_row, array $update_row, string $update_scope = 'all'): array
    {
        $labels = self::fastDbDiffLabels();
        $update_row = self::fastDbFilterUpdateRowByScope($update_row, $update_scope);
        $snapshot = array();
        foreach ($update_row as $field => $value) {
            $old_value = $existing_row[$field] ?? '';
            if (is_int($value)) {
                $new_normalized = intval($value);
                $old_normalized = intval($old_value);
            } else {
                $new_normalized = trim((string)$value);
                $old_normalized = trim((string)$old_value);
            }
            if ($new_normalized === $old_normalized) {
                continue;
            }
            $snapshot[] = array(
                'field' => $field,
                'label' => $labels[$field] ?? $field,
                'old' => (string)$old_value,
                'new' => (string)$value,
            );
        }
        return $snapshot;
    }

    /**
     * 可比对列名 => 中文标签映射；其键集合同时定义 scope 'all' 的列全集（fastDbFilterUpdateRowByScope 取 array_keys）。
     * @return array<string, string> 如 'play_url'=>'播放地址'
     */
    public static function fastDbDiffLabels(): array
    {
        return array(
            'cid' => '分类',
            'uptime' => '更新时间',
            'vod_id' => '资源站ID',
            'en' => '英文名',
            'letter' => '首字母',
            'pic' => '封面',
            'actor' => '演员',
            'director' => '导演',
            'writer' => '编剧',
            'blurb' => '简介',
            'remarks' => '备注',
            'area' => '地区',
            'lang' => '语言',
            'year' => '年份',
            'douban_id' => '豆瓣ID',
            'douban_score' => '豆瓣分',
            'content' => '内容',
            'play_from' => '播放来源',
            'play_server' => '播放服务器',
            'play_note' => '播放备注',
            'play_url' => '播放地址',
        );
    }
}
