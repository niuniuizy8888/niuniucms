<?php
namespace App\Service\Collection;

use App\Repository\RepositoryFactory;
use App\Service\Content\VideoService;

/** 来源身份和人工分类是业务数据，与影片同事务保存，不依赖缓存。 */
class VideoOriginService
{
    private static bool $ready = false;

    public static function table(string $name): string { return _SERVER('db')->qi(_SERVER('db')->tablepre . $name); }

    public static function sql(string $sql, array $args = []): \PDOStatement
    {
        $db = _SERVER('db');
        $stmt = $db->connect()->prepare($sql);
        if (!$stmt || !$stmt->execute($args)) throw new \RuntimeException('影片来源记录读写失败，请重试');
        // 直接用 PDO 写库要自己通知驱动，读写分离时后续读取才会改走主库；只读语句不通知，免得读请求全压到主库
        if (!preg_match('/^\s*\(?\s*(?:SELECT|SHOW|EXPLAIN|DESCRIBE)\b/i', $sql) && method_exists($db, 'notifyWrite')) $db->notifyWrite();
        return $stmt;
    }

    public static function ensureReady(): void
    {
        if (self::$ready) return;
        if (self::sql('SELECT v FROM ' . self::table('kv') . ' WHERE k=?', ['vod_origin_schema_v2'])->fetchColumn() === '1') {
            self::$ready = true; return;
        }
        if (_SERVER('db')->inTransaction()) throw new \RuntimeException('请先打开视频管理完成来源记录升级');
        $origin = self::table('vod_origin');
        self::sql('CREATE TABLE IF NOT EXISTS ' . $origin . ' (
            source VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            remote_id BIGINT UNSIGNED NOT NULL, vid INT UNSIGNED NOT NULL, alias VARCHAR(32) NOT NULL,
            type_id INT UNSIGNED NOT NULL DEFAULT 0, type_name VARCHAR(255) NOT NULL DEFAULT \'\',
            type_path VARCHAR(1000) NOT NULL DEFAULT \'\', suggested_cid INT UNSIGNED NOT NULL DEFAULT 0,
            source_year VARCHAR(10) DEFAULT NULL, source_douban_id INT UNSIGNED DEFAULT NULL, excluded TINYINT UNSIGNED NOT NULL DEFAULT 0,
            mismatch TINYINT UNSIGNED NOT NULL DEFAULT 0, verified TINYINT UNSIGNED NOT NULL DEFAULT 0,
            checked_at INT UNSIGNED NOT NULL, PRIMARY KEY(source,remote_id,vid), KEY vid(vid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        self::sql('CREATE TABLE IF NOT EXISTS ' . self::table('vod_category_guard') . ' (
            vid INT UNSIGNED NOT NULL PRIMARY KEY, alias VARCHAR(32) NOT NULL,
            cid INT UNSIGNED NOT NULL, updated_at INT UNSIGNED NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $lock = 'vod_origin_upgrade_' . substr(hash('sha256', self::sql('SELECT DATABASE()')->fetchColumn() . $origin), 0, 32);
        if ((int)self::sql('SELECT GET_LOCK(?,30)', [$lock])->fetchColumn() !== 1) throw new \RuntimeException('影片来源记录正在升级，请稍后重试');
        try {
            $columns = self::sql("SHOW COLUMNS FROM $origin")->fetchAll(\PDO::FETCH_COLUMN);
            $add = [];
            if (!in_array('source_year', $columns, true)) $add[] = 'ADD source_year VARCHAR(10) DEFAULT NULL';
            if (!in_array('source_douban_id', $columns, true)) $add[] = 'ADD source_douban_id INT UNSIGNED DEFAULT NULL';
            if (!in_array('excluded', $columns, true)) $add[] = 'ADD excluded TINYINT UNSIGNED NOT NULL DEFAULT 0';
            if ($add) self::sql("ALTER TABLE $origin " . implode(', ', $add));
            self::sql('INSERT INTO ' . self::table('kv') . ' (k,v) VALUES (?,?),(?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)',
                ['vod_origin_schema_v1','1','vod_origin_schema_v2','1']);
        } finally { self::sql('SELECT RELEASE_LOCK(?)', [$lock]); }
        self::$ready = true;
    }

    /** 与普通、云端、定时采集使用同一把锁，防止改类与入库交错。 */
    public static function locked(callable $work)
    {
        self::ensureReady();
        $db = _SERVER('db'); $pdo = $db->connect();
        if ($db->inTransaction()) throw new \LogicException('分类操作不能嵌套采集事务');
        $lock = 'collect_vod_' . substr(hash('sha256', $db->tablepre . $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 32);
        if ((int)self::sql('SELECT GET_LOCK(?,30)', [$lock])->fetchColumn() !== 1) throw new \RuntimeException('其他采集正在保存，请稍后重试');
        try {
            if (!$db->beginTransaction()) throw new \RuntimeException('无法开始分类事务');
            $result = $work();
            if (!$db->commit()) throw new \RuntimeException('分类保存失败');
            return $result;
        } catch (\Throwable $e) {
            $db->rollBack(); throw $e;
        } finally { self::sql('SELECT RELEASE_LOCK(?)', [$lock]); }
    }

    public static function name(string $name): string
    {
        $name = preg_replace('/^[\s\p{Z}\x{200B}\x{FEFF}]+|[\s\p{Z}\x{200B}\x{FEFF}]+$/u', '', $name) ?? trim($name);
        return VideoService::fitColumns(['name'=>htmlspecialchars($name, ENT_QUOTES, 'UTF-8')])['name'];
    }

    private static function remoteId($value): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]*$/D',(string)$value)) return 0;
        return (int)(filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0);
    }

    /** 一页一次取来源关联及同名候选；跨分类复用必须有来源身份或同线路地址依据。 */
    public static function context(array $items, string $code): array
    {
        $names = $ids = [];
        foreach ($items as $item) {
            $name = self::name((string)($item['vod_name'] ?? ''));
            if ($name !== '') $names[$name] = $name;
            $remoteId=self::remoteId($item['vod_id'] ?? 0);
            if ($remoteId) $ids[$remoteId] = $remoteId;
        }
        $known = $pending = $review = $excluded = $evidence = $rows = $byName = [];
        $v = self::table('vod'); $o = self::table('vod_origin'); $g = self::table('vod_category_guard');
        $fields=array_unique(array_merge(['vid','alias','cid','name','year','douban_id','remarks','play_from','play_url','play_server','play_note'],array_keys(ApiImportService::fastDbDiffLabels())));
        $columns=implode(',',array_map(static fn($field)=>'v.'._SERVER('db')->qi($field),$fields));
        $select = "SELECT $columns,IF(BINARY g.alias=BINARY v.alias AND g.cid=v.cid,g.cid,0) AS _manual_cid FROM $v v LEFT JOIN $g g ON g.vid=v.vid ";
        foreach (array_chunk(array_values($ids), 500) as $chunk) {
            $marks = implode(',', array_fill(0,count($chunk),'?'));
            $awaiting = self::pendingCondition(); $category = self::categoryCondition();
            $origins = self::sql("SELECT o.remote_id,o.vid,o.verified,o.excluded,o.source_year,o.source_douban_id,$awaiting AS pending,$category AS review FROM $o o JOIN $v v ON v.vid=o.vid AND BINARY v.alias=BINARY o.alias LEFT JOIN $g g ON g.vid=v.vid WHERE o.source=? AND o.remote_id IN ($marks) ORDER BY o.checked_at,o.vid", array_merge([$code],$chunk))->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($origins as $r) {
                $id=(int)$r['remote_id']; $vid=(int)$r['vid'];
                if ($r['source_year']!==null) $evidence[$id]=['vod_year'=>$r['source_year'],'vod_douban_id'=>$r['source_douban_id']];
                if ($r['excluded']) { $excluded[$id][$vid]=$vid; continue; }
                if ($r['verified']) $known[$id][$vid]=$vid;
                if ($r['pending']) $pending[$id][$vid]=$vid;
                if ($r['review']) $review[$id][$vid]=$vid;
            }
        }
        foreach (array_chunk(array_values($names), 250) as $chunk) {
            $marks = implode(',', array_fill(0,count($chunk),'?'));
            $found = self::sql($select . "WHERE v.name IN ($marks) LIMIT 2001", $chunk)->fetchAll(\PDO::FETCH_ASSOC);
            if (count($found)>2000) throw new \RuntimeException('同名历史影片过多，请先处理重复视频后重试');
            foreach ($found as $r) { $rows[(int)$r['vid']]=$r; $byName[self::name(htmlspecialchars_decode($r['name'],ENT_QUOTES))][(int)$r['vid']] = (int)$r['vid']; }
        }
        $missing=[];
        foreach ([$known,$pending,$excluded] as $links) foreach ($links as $vids) foreach ($vids as $vid) {
            if (!isset($rows[$vid])) $missing[$vid]=$vid;
        }
        foreach (array_chunk(array_values($missing),500) as $chunk) {
            $marks=implode(',',array_fill(0,count($chunk),'?'));
            foreach (self::sql($select . "WHERE v.vid IN ($marks)",$chunk)->fetchAll(\PDO::FETCH_ASSOC) as $r) $rows[(int)$r['vid']]=$r;
        }
        return compact('known','pending','review','excluded','evidence','rows','byName');
    }

    /** 增量详情有时省略作品资料。只有新旧依据相容时才沿用同一来源编号的上次资料。 */
    public static function withEvidence(array $item, array $context): array
    {
        $previous=$context['evidence'][self::remoteId($item['vod_id'] ?? 0)] ?? null;
        if (!$previous) return $item;
        $year=(int)($item['vod_year'] ?? 0); $id=(int)($item['vod_douban_id'] ?? 0);
        if (!self::compatible($year,$id,['year'=>$previous['vod_year'],'douban_id'=>$previous['vod_douban_id']])) return $item;
        if (!$year) $item['vod_year']=$previous['vod_year'];
        if (!$id) $item['vod_douban_id']=$previous['vod_douban_id'];
        return $item;
    }

    /** 核对列表、采集和快速预览使用相同的待确认条件。 */
    public static function pendingCondition(): string
    {
        $conflict='CASE WHEN o.source_douban_id>0 AND v.douban_id>0 THEN o.source_douban_id<>v.douban_id
            ELSE CAST(o.source_year AS UNSIGNED)>0 AND CAST(v.year AS UNSIGNED)>0 AND CAST(o.source_year AS UNSIGNED)<>CAST(v.year AS UNSIGNED) END';
        return "(o.verified=0 OR COALESCE(($conflict),0) OR " . self::categoryCondition() . ')';
    }

    /** 其中只与分类有关的部分：目录显示的分类和本地不一致，且没有人工确认过。 */
    private static function categoryCondition(): string
    {
        return '((o.mismatch=1 OR (o.suggested_cid>0 AND o.suggested_cid<>v.cid)) AND NOT COALESCE(BINARY g.alias=BINARY v.alias AND g.cid=v.cid,0))';
    }

    /** 相同有效豆瓣编号可解释年份差异；无此依据时不把已知的不同年份当成同一部影片。 */
    public static function compatible(int $year, int $douban, array $row): bool
    {
        $localId=(int)$row['douban_id']; $localYear=(int)$row['year'];
        if ($douban>0 && $localId>0) return $douban===$localId;
        return $year<=0 || $localYear<=0 || $year===$localYear;
    }

    private static function addresses(array $row, string $prefix): array
    {
        $out=[]; $urls=explode('$$$',(string)($row[$prefix.'play_url'] ?? ''));
        foreach (explode('$$$',(string)($row[$prefix.'play_from'] ?? '')) as $i=>$line) {
            foreach (explode('#',xn_url_strip($urls[$i] ?? '')) as $entry) {
                $parts=explode('$',$entry,2);
                if (count($parts)===2 && preg_match('#^https?://#i',$parts[1])) $out[$line][hash('sha256',$parts[1])]=true;
            }
        }
        return $out;
    }

    private static function sharesAddress(array $item, array $row): bool
    {
        $incoming=self::addresses($item,'vod_');
        foreach (self::addresses($row,'') as $line=>$urls) if (array_intersect_key($urls,$incoming[$line] ?? [])) return true;
        return false;
    }

    public static function resolve(array $item, array $context): array
    {
        $item=self::withEvidence($item,$context);
        $id=self::remoteId($item['vod_id'] ?? 0);
        $known=$context['known'][$id] ?? [];
        $pending=!empty($context['pending'][$id]);
        $year=(int)($item['vod_year'] ?? 0); $douban=(int)($item['vod_douban_id'] ?? 0);
        if (count($known)===1) {
            $vid=(int)reset($known); $row=$context['rows'][$vid];
            // 同一来源编号，且片名相同或有相同的播放地址（站长改过片名时）：源站后来更正年份或豆瓣编号
            // 不代表换了影片，继续更新；两样都对不上才可能是编号被挪作他用，仍须人工确认。
            if (self::name(htmlspecialchars_decode((string)$row['name'],ENT_QUOTES))===self::name((string)($item['vod_name'] ?? '')) || self::sharesAddress($item,$row)) {
                $others=array_diff_key($context['pending'][$id] ?? [],[$vid=>$vid]);
                return ['row'=>$row,'blocked'=>$others || !empty($context['review'][$id])];
            }
            if (self::compatible($year,$douban,$row)) return ['row'=>$row,'blocked'=>$pending];
        }
        if ($known || $pending) return ['row'=>null,'blocked'=>true];
        foreach ($context['excluded'][$id] ?? [] as $vid) {
            if (self::compatible($year,$douban,$context['rows'][$vid])) return ['row'=>null,'blocked'=>true];
        }
        $exact=$protected=[];
        foreach ($context['byName'][self::name((string)($item['vod_name'] ?? ''))] ?? [] as $vid) {
            $row=$context['rows'][$vid];
            if (!self::compatible($year,$douban,$row)) continue;
            if (self::sharesAddress($item,$row)) $exact[$vid]=$row;
            if (!empty($row['_manual_cid'])) $protected[$vid]=$row;
        }
        if (count($exact)===1) return ['row'=>reset($exact),'blocked'=>false];
        if ($exact) {
            $confirmed=array_intersect_key($exact,$protected);
            if (count($confirmed)===1) return ['row'=>reset($confirmed),'blocked'=>false];
        }
        // 无地址依据的同名人工改类影片不得按旧绑定另建，留给分类核对确认来源。
        return ['row'=>null,'blocked'=>(bool)($exact || $protected)];
    }

    /** 有目录时才更新分类核对信息；普通编号采集不因目录暂缺清掉已有核对结果。 */
    public static function remember(string $code, array $item, array $row, bool $verified, ?array $type = null): void
    {
        if (!_SERVER('db')->inTransaction()) throw new \LogicException('来源身份必须与影片同事务保存');
        $id=self::remoteId($item['vod_id'] ?? 0); if ($id<1 || (int)$row['vid']<1) return;
        $table=self::table('vod_origin');
        if ($verified) self::sql("DELETE FROM $table WHERE source=? AND remote_id=? AND vid<>?",[$code,$id,$row['vid']]);
        $year=VideoService::fitColumns(['year'=>(string)($item['vod_year'] ?? '')])['year'];
        $douban=max(0,min(4294967295,(int)($item['vod_douban_id'] ?? 0)));
        self::sql("INSERT INTO $table (source,remote_id,vid,alias,type_id,type_name,type_path,suggested_cid,mismatch,verified,checked_at,source_year,source_douban_id,excluded)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE
            verified=IF(VALUES(excluded)=1,0,IF(BINARY alias=BINARY VALUES(alias),GREATEST(verified,VALUES(verified)),VALUES(verified))),alias=VALUES(alias),excluded=VALUES(excluded),
            type_id=VALUES(type_id),type_name=VALUES(type_name),checked_at=VALUES(checked_at),source_year=VALUES(source_year),source_douban_id=VALUES(source_douban_id)" . ($type!==null ? ',type_path=VALUES(type_path),suggested_cid=VALUES(suggested_cid),mismatch=VALUES(mismatch)' : ''),
            [$code,$id,$row['vid'],$row['alias'],max(0,min(4294967295,(int)($item['type_id'] ?? 0))),VideoService::fitText((string)($item['type_name'] ?? ''),255),
                $type['path'] ?? '',$type['cid'] ?? 0,$type['mismatch'] ?? 0,(int)$verified,time(),$year,$douban,(int)($type['excluded'] ?? false)]);
    }

    /**
     * 批量保存来源身份（与 remember() 逐字段同语义，将整页 200 次单行 DELETE+UPSERT 合并为 2 次批量 SQL）。
     * 每项元素格式：['item'=>array, 'row'=>array, 'verified'=>bool, 'type'=>?array]。
     */
    public static function rememberBatch(string $code, array $records): void
    {
        if (empty($records)) return;
        if (!_SERVER('db')->inTransaction()) throw new \LogicException('来源身份必须与影片同事务保存');
        $table = self::table('vod_origin');
        $now = time();

        // 同批同 remote_id 合并为最后一次写入（与逐行 remember 顺序执行一致）；分有/无 $type 两组保持 ON DUPLICATE KEY 字段保护语义
        $verifiedKeep = array(); // remote_id => vid
        $noTypeRows = array();   // "remote_id:vid" => row params
        $withTypeRows = array();
        foreach ($records as $rec) {
            $item = (array)($rec['item'] ?? array());
            $row = (array)($rec['row'] ?? array());
            $verified = !empty($rec['verified']);
            $type = isset($rec['type']) && is_array($rec['type']) ? $rec['type'] : null;
            $id = self::remoteId($item['vod_id'] ?? 0);
            $vid = (int)($row['vid'] ?? 0);
            if ($id < 1 || $vid < 1) continue;
            if ($verified) {
                $verifiedKeep[$id] = $vid;
            }
            $year = VideoService::fitColumns(['year' => (string)($item['vod_year'] ?? '')])['year'];
            $douban = max(0, min(4294967295, (int)($item['vod_douban_id'] ?? 0)));
            $params = array(
                $code, $id, $vid, (string)($row['alias'] ?? ''),
                max(0, min(4294967295, (int)($item['type_id'] ?? 0))),
                VideoService::fitText((string)($item['type_name'] ?? ''), 255),
                $type['path'] ?? '', (int)($type['cid'] ?? 0), (int)($type['mismatch'] ?? 0),
                (int)$verified, $now, $year, $douban, (int)($type['excluded'] ?? false),
            );
            $pkKey = $id . ':' . $vid;
            if ($type !== null) {
                unset($noTypeRows[$pkKey]);
                $withTypeRows[$pkKey] = $params;
            } else {
                unset($withTypeRows[$pkKey]);
                $noTypeRows[$pkKey] = $params;
            }
        }

        // 1. 仅删 verified 记录指向旧 vid 的历史错绑，保留同 (source, remote_id, vid) 行以维持 type_path/mismatch 等字段
        if (!empty($verifiedKeep)) {
            $pairs = array();
            foreach ($verifiedKeep as $rid => $vid) {
                $pairs[] = array($rid, $vid);
            }
            foreach (array_chunk($pairs, 200) as $chunk) {
                $rids = array_column($chunk, 0);
                $inMarks = implode(',', array_fill(0, count($rids), '?'));
                $pairMarks = implode(',', array_fill(0, count($chunk), '(?,?)'));
                $args = array_merge(array($code), $rids);
                foreach ($chunk as $p) { $args[] = $p[0]; $args[] = $p[1]; }
                self::sql("DELETE FROM $table WHERE source=? AND remote_id IN ($inMarks) AND (remote_id, vid) NOT IN ($pairMarks)", $args);
            }
        }

        // 2. 分块批量 INSERT ... ON DUPLICATE KEY UPDATE
        $upsert = static function (array $rows, bool $includeType) use ($table): void {
            if (empty($rows)) return;
            $suffix = $includeType ? ',type_path=VALUES(type_path),suggested_cid=VALUES(suggested_cid),mismatch=VALUES(mismatch)' : '';
            foreach (array_chunk(array_values($rows), 200) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?,?,?,?,?,?,?)'));
                $flat = array();
                foreach ($chunk as $r) foreach ($r as $v) $flat[] = $v;
                self::sql(
                    "INSERT INTO $table (source,remote_id,vid,alias,type_id,type_name,type_path,suggested_cid,mismatch,verified,checked_at,source_year,source_douban_id,excluded)
                     VALUES $ph ON DUPLICATE KEY UPDATE
                     verified=IF(VALUES(excluded)=1,0,IF(BINARY alias=BINARY VALUES(alias),GREATEST(verified,VALUES(verified)),VALUES(verified))),alias=VALUES(alias),excluded=VALUES(excluded),
                     type_id=VALUES(type_id),type_name=VALUES(type_name),checked_at=VALUES(checked_at),source_year=VALUES(source_year),source_douban_id=VALUES(source_douban_id)$suffix",
                    $flat
                );
            }
        };
        $upsert($noTypeRows, false);
        $upsert($withTypeRows, true);
    }

    public static function rememberContext(array &$context, array $item, array $row): void
    {
        $vid=(int)$row['vid']; $context['rows'][$vid]=$row;
        $context['byName'][self::name(htmlspecialchars_decode($row['name'],ENT_QUOTES))][$vid]=$vid;
        if ($id=self::remoteId($item['vod_id'] ?? 0)) {
            unset($context['pending'][$id],$context['review'][$id],$context['excluded'][$id]);
            $context['known'][$id]=[$vid=>$vid];
            $context['evidence'][$id]=['vod_year'=>$item['vod_year'] ?? '', 'vod_douban_id'=>$item['vod_douban_id'] ?? 0];
        }
    }

    public static function purgeOrphans(): void
    {
        if (self::sql('SELECT v FROM '.self::table('kv').' WHERE k=?',['vod_origin_schema_v1'])->fetchColumn()!=='1') return;
        $vod=self::table('vod'); $recycle=self::table('recycle');
        foreach (['vod_origin','vod_category_guard'] as $name) {
            self::sql('DELETE m FROM '.self::table($name)." m LEFT JOIN $vod v ON v.vid=m.vid LEFT JOIN $recycle r ON r.type='vod' AND r.target_id=m.vid WHERE v.vid IS NULL AND r.id IS NULL");
        }
    }

    /** 后台编辑和核对确认共用；分类、保护标记、索引和计数一起提交。 */
    public static function saveManual(int $vid, array $update, bool $confirm = false, ?callable $after = null): bool
    {
        $result=self::locked(static function() use ($vid,$update,$confirm,$after) {
            $v=self::table('vod'); $g=self::table('vod_category_guard');
            $old=self::sql("SELECT v.vid,v.alias,v.cid,v.status,v.year,v.douban_id,IF(BINARY g.alias=BINARY v.alias AND g.cid=v.cid,g.cid,0) AS _manual_cid FROM $v v LEFT JOIN $g g ON g.vid=v.vid WHERE v.vid=? FOR UPDATE",[$vid])->fetch(\PDO::FETCH_ASSOC);
            if (!$old) throw new \RuntimeException('影片不存在，请刷新后重试');
            $cid=(int)($update['cid'] ?? $old['cid']);
            if (!isset(CollectionCategoryService::targets(0,[$cid])[$cid])) throw new \RuntimeException('请选择有效的视频分类');
            if (VideoService::update($vid,$update)===false) throw new \RuntimeException('影片保存失败');
            // 索引只收录已发布影片，前台列表、首页和计数都按它取数
            $published=(int)($update['status'] ?? $old['status'])===0;
            if (($published ? RepositoryFactory::vodVid()->replace(['vid'=>$vid,'cid'=>$cid]) : RepositoryFactory::vodVid()->delete(['vid'=>$vid]))===false) throw new \RuntimeException('分类索引保存失败');
            if (RepositoryFactory::table('vod_sticky','vid')->update(['vid'=>$vid],['cid'=>$cid])===false) throw new \RuntimeException('推荐分类保存失败');
            $alias=(string)($update['alias'] ?? $old['alias']);
            if ($confirm || $cid!==(int)$old['cid'] || !empty($old['_manual_cid'])) {
                self::sql("INSERT INTO $g (vid,alias,cid,updated_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE alias=VALUES(alias),cid=VALUES(cid),updated_at=VALUES(updated_at)",[$vid,$alias,$cid,time()]);
            }
            self::sql('UPDATE '.self::table('vod_origin').' SET alias=? WHERE vid=? AND alias=?',[$alias,$vid,$old['alias']]);
            $cate=self::table('cate'); $index=self::table('vod_vid');
            self::sql("UPDATE $cate c SET c.videos=(SELECT COUNT(*) FROM $index i WHERE i.cid=c.cid) WHERE c.cid IN (?,?)",[$cid,$old['cid']]);
            if ($after!==null) $after(array_merge($old,$update));
            return true;
        });
        self::dropVideoCaches($vid);
        return $result;
    }

    /** @param int|array $vids */
    private static function dropVideoCaches($vids): void
    {
        content_cache_delete('vod_',$vids); page_cache_bump(); \App\Service\Content\CateService::deleteCache();
        cache_delete('sticky_video_list'); cache_set('sticky_video_ver',time(),86400);
        \App\Service\Front\TypeService::bumpFacets();
    }

    /**
     * 批量改发布状态，索引与分类计数同一事务内跟上。
     * @return array vid=>name，实际存在的影片
     */
    public static function saveStatus(array $vids, int $status): array
    {
        $vids=array_values(array_unique(array_filter(array_map('intval',$vids),static fn($id)=>$id>0)));
        if (!$vids) return [];
        $names=self::locked(static function() use ($vids,$status) {
            $v=self::table('vod'); $index=self::table('vod_vid'); $cate=self::table('cate');
            $rows=self::sql("SELECT vid,cid,name FROM $v WHERE vid IN (".implode(',',array_fill(0,count($vids),'?')).') FOR UPDATE',$vids)->fetchAll(\PDO::FETCH_ASSOC);
            if (!$rows) return [];
            $ids=array_column($rows,'vid'); $marks=implode(',',array_fill(0,count($ids),'?'));
            self::sql("UPDATE $v SET status=? WHERE vid IN ($marks)",array_merge([$status],$ids));
            if ($status===0) self::sql("INSERT INTO $index (vid,cid) SELECT vid,cid FROM $v WHERE vid IN ($marks) ON DUPLICATE KEY UPDATE cid=VALUES(cid)",$ids);
            else self::sql("DELETE FROM $index WHERE vid IN ($marks)",$ids);
            $cids=array_values(array_unique(array_column($rows,'cid')));
            self::sql("UPDATE $cate c SET c.videos=(SELECT COUNT(*) FROM $index i WHERE i.cid=c.cid) WHERE c.cid IN (".implode(',',array_fill(0,count($cids),'?')).')',$cids);
            return array_column($rows,'name','vid');
        });
        if ($names) self::dropVideoCaches(array_keys($names));
        return $names;
    }
}
