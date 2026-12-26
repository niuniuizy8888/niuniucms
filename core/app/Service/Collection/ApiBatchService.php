<?php
namespace App\Service\Collection;

class ApiBatchService
{
    /**
     * 采集批次管理页视图数据装配：在 list() 结果上追加两组分页 HTML。
     *
     * @param array $params 前台请求参数（batch_id/page/item_page/过滤项等，均可缺省）
     * @param int   $uid    当前管理员 uid，用于签发回滚场景 safe_token
     * @return array list() 的全量键 + batch_items_pagination/batch_list_pagination（均为 pagination() 生成的 HTML 串）
     */
    public static function page(array $params, int $uid): array
    {
        $data = self::list($params, $uid);
        // EXTR_SKIP 纵深防御（S-4 同款）：list() 返回内部固定键，与局部 $data/$params/$uid 无碰撞，
        // SKIP 不改变现行为，仅杜绝未来键名演化时意外覆盖方法作用域变量
        extract($data, EXTR_SKIP);

        $batch_item_extra = array(
            'batch_id' => $batch_id,
            'page' => $page,
            'action_type' => $batch_filter_action_type,
            'field_group' => $batch_filter_field_group,
            'keyword' => $batch_filter_keyword,
            'item_page' => '{page}',
            'item_pagesize' => $batch_items_pagesize,
        );
        $data['batch_items_pagination'] = !empty($batch) ? pagination(url('api-batch', $batch_item_extra, TRUE), $batch_items_total, $batch_items_page, $batch_items_pagesize) : '';

        $batch_list_extra = array(
            'page' => '{page}',
            'batch_id' => $batch_id,
            'item_page' => $item_page,
            'item_pagesize' => $item_pagesize,
            'action_type' => $batch_filter_action_type,
            'field_group' => $batch_filter_field_group,
            'keyword' => $batch_filter_keyword,
            'risk_level' => $batch_risk_level,
            'batch_sort' => $batch_sort,
        );
        $data['batch_list_pagination'] = pagination(url('api-batch', $batch_list_extra, TRUE), $batch_count, $page, 20);
        return $data;
    }

    /**
     * 获取批次列表及相关分析数据
     * 
     * @param array $params 请求参数
     * @param int $uid 用户ID
     * @return array 视图所需的数据
     */
    public static function list(array $params, int $uid): array
    {
        self::requireTables();
        
        $batch_id = intval($params['batch_id'] ?? 0);
        $page = intval($params['page'] ?? 1);
        $item_page = intval($params['item_page'] ?? 1);
        $item_pagesize = intval($params['item_pagesize'] ?? 20);
        
        $batch_filter_action_type = $params['action_type'] ?? 'all';
        $batch_filter_field_group = $params['field_group'] ?? 'all';
        $batch_filter_keyword = $params['keyword'] ?? '';
        $batch_risk_level = $params['risk_level'] ?? 'all';
        $batch_sort = $params['batch_sort'] ?? 'latest';
        
        $batch_action_options = \App\Service\Collection\ApiBatchItemService::actionOptions();
        $batch_risk_options = \App\Service\Collection\ApiBatchRiskService::riskLevelOptions();
        $batch_sort_options = \App\Service\Collection\ApiBatchRiskService::listSortOptions();
        
        if (!array_key_exists($batch_filter_action_type, $batch_action_options)) {
            $batch_filter_action_type = 'all';
        }
        if (!array_key_exists($batch_filter_field_group, \App\Service\Collection\ApiBatchItemService::fieldGroupOptions())) {
            $batch_filter_field_group = 'all';
        }
        if (!array_key_exists($batch_risk_level, $batch_risk_options)) {
            $batch_risk_level = 'all';
        }
        if (!array_key_exists($batch_sort, $batch_sort_options)) {
            $batch_sort = 'latest';
        }
        
        $batch = $batch_id ? self::read($batch_id) : array();
        $batch_source = self::find(array(), 1, 200);
        $batch_list_result = self::listPrepare($batch_source, array(
            'risk_level' => $batch_risk_level,
        ), $batch_sort, $page, 20);
        
        $batchlist = $batch_list_result['items'];
        $batch_count = intval($batch_list_result['total']);
        $page = intval($batch_list_result['page']);
        
        $batch_overview_source = array_slice($batch_list_result['all_items'], 0, min(200, $batch_count));
        $batch_overview = self::listAnalyze($batch_overview_source);
        
        $batch_item_supports_result_status = self::itemSupportsField('result_status');
        if (!empty($batch_item_supports_result_status) && !empty($batchlist)) {
            $skipBatchIds = array();
            foreach ($batchlist as $row) {
                if (intval($row['duplicate_num'] ?? 0) > 0 && intval($row['id'] ?? 0) > 0) {
                    $skipBatchIds[] = intval($row['id']);
                }
            }
            $skipMap = $skipBatchIds ? ApiBatchItemService::skipBreakdownBatch($skipBatchIds) : array();
            foreach ($batchlist as $idx => $row) {
                $bid = intval($row['id'] ?? 0);
                if (isset($skipMap[$bid])) {
                    $batchlist[$idx]['_skip_breakdown'] = $skipMap[$bid];
                }
            }
        }
        
        $batch_filters = array(
            'action_type' => $batch_filter_action_type,
            'field_group' => $batch_filter_field_group,
            'keyword' => $batch_filter_keyword,
        );
        
        $batch_item_result = !empty($batch) ? \App\Service\Collection\ApiBatchItemService::paginateFiltered($batch_id, $batch_filters, $item_page, $item_pagesize, 5000) : array('items' => array(), 'total' => 0, 'page' => 1, 'pagesize' => $item_pagesize, 'totalpage' => 1);
        
        $batch_analysis_items = !empty($batch) ? \App\Service\Collection\ApiBatchItemService::filterResult($batch_id, $batch_filters, 1000) : array();
        $batch_analysis = \App\Service\Collection\ApiBatchItemService::analyze($batch_analysis_items);
        
        return array(
            'batch_id' => $batch_id,
            'page' => $page,
            'item_page' => $item_page,
            'item_pagesize' => $item_pagesize,
            'batch_filter_action_type' => $batch_filter_action_type,
            'batch_filter_field_group' => $batch_filter_field_group,
            'batch_filter_keyword' => $batch_filter_keyword,
            'batch_risk_level' => $batch_risk_level,
            'batch_sort' => $batch_sort,
            'batch_action_options' => $batch_action_options,
            'batch_risk_options' => $batch_risk_options,
            'batch_sort_options' => $batch_sort_options,
            'batch' => $batch,
            'batch_resume' => !empty($batch) && 0 === intval($batch['status'] ?? 0) ? self::resumeParams($batch, $uid) : array(),
            'batch_supports_updated_num' => self::supportsUpdatedNum(),
            'batch_item_supports_action_type' => self::itemSupportsField('action_type'),
            'batch_item_supports_result_status' => $batch_item_supports_result_status,
            'batch_item_supports_diff_fields' => self::itemSupportsField('diff_fields'),
            'batch_item_supports_update_scope' => self::itemSupportsField('update_scope'),
            'batch_item_supports_diff_snapshot' => self::itemSupportsField('diff_snapshot'),
            'batchlist' => $batchlist,
            'batch_count' => $batch_count,
            'batch_overview' => $batch_overview,
            'batch_field_group_options' => \App\Service\Collection\ApiBatchItemService::fieldGroupOptions(),
            'safe_token' => bull_token_set($uid, 'admin_api_batch_rollback'),
            'batch_filters' => $batch_filters,
            'batch_items' => $batch_item_result['items'],
            'batch_items_total' => intval($batch_item_result['total']),
            'batch_items_page' => intval($batch_item_result['page']),
            'batch_items_pagesize' => intval($batch_item_result['pagesize']),
            'batch_items_totalpage' => intval($batch_item_result['totalpage']),
            'batch_analysis' => $batch_analysis,
        );
    }

    /**
     * 中途断开的批次从已保存的下一页继续；策略以批次状态里保存的为准。
     * 旧批次没有可靠的策略记录时返回空数组（只能回滚或重新创建）。
     */
    private static function resumeParams(array $batch, int $uid): array
    {
        $state = CollectionBatchStateService::read(intval($batch['id']));
        if (($state['v'] ?? 0) !== 1 || ($state['items_version'] ?? 0) !== 1) return array();
        // 状态不完整（缺来源或策略）就不给「继续」入口
        foreach (array('code', 'limit', 'mode', 'scope') as $need) {
            if (!isset($state[$need]) || !is_scalar($state[$need]) || '' === (string)$state[$need]) return array();
        }
        return array(
            'safe_token' => bull_token_set($uid, 'admin_api_fastdb'),
            'stage' => 'import',
            'batch_id' => intval($batch['id']),
            'code' => (string)$state['code'],
            'limit' => intval($state['limit']),
            'update_mode' => (string)$state['mode'],
            'update_scope' => (string)$state['scope'],
            'p' => intval($batch['last_page'] ?? 0) + 1,
        );
    }

    /**
     * 导出批次明细为CSV
     * 
     * @param int $batchId 批次ID
     * @param array $filters 过滤条件
     */
    public static function exportCsv(int $batchId, array $filters): void
    {
        self::requireTables();
        $export_items = \App\Service\Collection\ApiBatchItemService::filterResult($batchId, $filters, 5000);
        $export_rows = \App\Service\Collection\ApiBatchItemService::exportRows($export_items);
        
        if (ob_get_level()) ob_end_clean();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="batch_' . $batchId . '_audit.csv"');
        echo "\xEF\xBB\xBF";
        $fp = fopen('php://output', 'w');

        $csvSafe = array(__CLASS__, 'sanitizeCsvCell');
        if (!empty($export_rows)) {
            fputcsv($fp, array_map($csvSafe, array_keys($export_rows[0])), ',', '"', '');
            foreach ($export_rows as $row) {
                fputcsv($fp, array_map($csvSafe, $row), ',', '"', '');
            }
        } else {
            fputcsv($fp, array('动作', '结果', 'VID', 'CID', '名称', '差异字段', '更新范围', '前后值', '导入时间'), ',', '"', '');
        }
        fclose($fp);
        exit;
    }

    /** CSV 公式注入中和：同时校验原始首字符（含 \t/\r/\n/|）与去前导空白后的首字符，防 " =..." / "\n=..." 绕过 */
    public static function sanitizeCsvCell($v): string
    {
        $v = is_scalar($v) ? (string)$v : '';
        if ('' === $v) return '';
        $trimmed = ltrim($v, " \t\r\n\0\x0B");
        if (false !== strpos("=+-@|\t\r\n", $v[0]) || ('' !== $trimmed && false !== strpos("=+-@|", $trimmed[0]))) {
            return "'" . $v;
        }
        return $v;
    }

    /**
     * 回滚批次
     * 
     * @param int $batchId 批次ID
     * @return array 回滚结果
     */
    public static function rollback(int $batchId): array
    {
        self::requireTables();
        $result = self::rollbackRaw($batchId);
        
        if (intval($result['code']) === 0) {
            admin_audit_log('api_fastdb_rollback', array(
                'batch_id' => $batchId, 
                'rollback_num' => intval($result['rollback_num'] ?? 0)
            ));
        }
        
        return $result;
    }
    /**
     * 批次主表完整表名（含库前缀）。db 连接未装载（未安装态）时回退默认前缀 nncms_。
     *
     * @return string 如 nncms_api_import_batch
     */
    public static function table(): string
    {
        $db = _SERVER('db') ?? null;
        return $db ? $db->tablepre . 'api_import_batch' : 'nncms_api_import_batch';
    }

    /**
     * 批次明细表完整表名（含库前缀），回退口径同 table()。
     *
     * @return string 如 nncms_api_import_batch_item
     */
    public static function itemTable(): string
    {
        $db = _SERVER('db') ?? null;
        return $db ? $db->tablepre . 'api_import_batch_item' : 'nncms_api_import_batch_item';
    }

    /**
     * 明细表是否含某列（MySQL 用 SHOW COLUMNS 一次取全部列并进程内 memo；其他数据库没有这条语句，逐列查）。
     * 用于兼容旧库缺新列的降级：表未就绪时直接判 FALSE，不做探测。
     *
     * @param string $field 列名（db_find_field 内部有白名单正则防反引号逃逸）
     * @return bool
     */
    public static function itemSupportsField($field): bool
    {
        static $cols = NULL;
        $field = (string)$field;
        if ($cols === NULL) {
            if (!self::tablesReady()) return FALSE;
            $db = _SERVER('db');
            $tbl = self::itemTable();
            if ($db && method_exists($db, 'prepare_execute') && !in_array($db->type ?? 'mysql', array('pgsql', 'sqlite'), TRUE)) {
                $st = $db->prepare_execute('SHOW COLUMNS FROM ' . $db->qi($tbl));
                if ($st) {
                    $cols = array();
                    foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $c) {
                        $cols[(string)$c] = TRUE;
                    }
                }
            }
            if ($cols === NULL) {
                return db_find_field($tbl, $field);
            }
        }
        return !empty($cols[$field]);
    }

    /**
     * 批次主表与明细表是否都已建表（仅在就绪为 TRUE 时做进程内缓存，避免重复 SHOW TABLES）。
     *
     * @return bool 两张表都存在为 TRUE
     */
    public static function tablesReady(): bool
    {
        static $ready = FALSE;
        if ($ready) return TRUE;
        if (db_find_table(self::table()) && db_find_table(self::itemTable())) {
            $ready = TRUE;
            return TRUE;
        }
        return FALSE;
    }

    /**
     * 未建表时给运维的提示文案。
     *
     * @return string
     */
    public static function tablesHint(): string
    {
        return '采集批次表不存在，请确认新装使用 install/install.sql（已集成 api_import_batch 表）或手动建表。';
    }

    /**
     * 批次主表是否含 updated_num 列（进程内 memo，NULL 表示尚未探测）。
     *
     * @return bool 存在为 TRUE；表未就绪或旧库缺列为 FALSE
     */
    public static function supportsUpdatedNum(): bool
    {
        static $supported = NULL;
        if ($supported !== NULL) return $supported;
        if (!self::tablesReady()) {
            $supported = FALSE;
            return $supported;
        }
        $supported = db_find_field(self::table(), 'updated_num');
        return $supported;
    }

    /**
     * 写入批次主表前的列兼容过滤：旧库不支持 updated_num 时剥掉
     * updated_num / updated_num+ / updated_num-（自增/自减表达式键）三键，避免 DESCRIBE 缺列报错。
     *
     * @param mixed $update 待写入的更新数组
     * @return array 过滤后的数组；非数组入参返回空数组
     */
    public static function filterUpdate($update): array
    {
        if (!is_array($update)) return array();
        if (!self::supportsUpdatedNum()) {
            unset($update['updated_num'], $update['updated_num+'], $update['updated_num-']);
        }
        return $update;
    }

    /**
     * 写入明细表前的列兼容过滤：逐列查 itemSupportsField()，
     * 剥离旧库不支持的 action_type/result_status/diff_fields/update_scope/diff_snapshot。
     *
     * @param mixed $row 待插入的明细行数组
     * @return array 过滤后的行；入参非数组时返回空数组
     */
    public static function itemFilterRow($row): array
    {
        if (!is_array($row)) return array();
        if (!self::itemSupportsField('action_type')) {
            unset($row['action_type']);
        }
        if (!self::itemSupportsField('result_status')) {
            unset($row['result_status']);
        }
        if (!self::itemSupportsField('diff_fields')) {
            unset($row['diff_fields']);
        }
        if (!self::itemSupportsField('update_scope')) {
            unset($row['update_scope']);
        }
        if (!self::itemSupportsField('diff_snapshot')) {
            unset($row['diff_snapshot']);
        }
        return $row;
    }

    /** 表缺失时抛 RuntimeException（由路由边界转为提示，避免绕过锁释放与事务回滚） */
    public static function requireTables(): void
    {
        if (!self::tablesReady()) {
            throw new \RuntimeException(self::tablesHint());
        }
    }

    /**
     * 批次主表插入（先经 filterUpdate 剥不支持列）。走 QueryBuilder 真·预编译路径。
     *
     * @param array      $arr 列名=>值 的插入数据
     * @param object|null $d  连接/从库选择器（PdoDriver 实例；NULL 用默认主库）
     * @return int|false 新行自增 ID；空数组入参返回 FALSE
     */
    public static function rawCreate($arr, $d = NULL): int|false
    {
        $arr = self::filterUpdate($arr);
        return \App\Repository\RepositoryFactory::table('api_import_batch', 'id')->insert($arr, $d);
    }

    /**
     * 按主键 id 更新批次主表一行（先经 filterUpdate 剥不支持列）。
     *
     * @param int|string  $id     批次主键
     * @param array       $update 列名=>值（+/- 后缀列为自增/自减表达式）
     * @param object|null $d      连接/从库选择器
     * @return int|false 影响行数；空条件或空更新返回 FALSE
     */
    public static function rawUpdate($id, $update, $d = NULL): int|false
    {
        $update = self::filterUpdate($update);
        return \App\Repository\RepositoryFactory::table('api_import_batch', 'id')->update(array('id' => $id), $update, $d);
    }

    /**
     * 按主键读批次主表单行（QueryBuilder first，SELECT 全列）。
     *
     * @param int|string  $id 批次主键
     * @param object|null $d  连接/从库选择器
     * @return array|null 命中行关联数组；不存在返回 NULL
     */
    public static function rawRead($id, $d = NULL): ?array
    {
        return \App\Repository\RepositoryFactory::table('api_import_batch', 'id')->read($id, 'id', $d);
    }

    /**
     * 批次主表条件分页查询。
     *
     * @param array       $cond     where 条件（列名=>值，值含 +/- 后缀为算术表达式）
     * @param array       $orderby  列名=>方向（-1=DESC，1=ASC）
     * @param int         $page     页码（从 1 起）
     * @param int         $pagesize 每页条数
     * @param string      $key      非空则以该列值作结果数组键（默认 'id'）
     * @param array       $col      显式列清单；空数组=SELECT *（会被记 sql_star_select 留痕）
     * @param object|null $d        连接/从库选择器
     * @return array 行数组（$key 非空时按该键索引）；无结果返回空数组
     */
    public static function rawFind($cond = array(), $orderby = array('id' => -1), $page = 1, $pagesize = 20, $key = 'id', $col = array(), $d = NULL): array
    {
        return \App\Repository\RepositoryFactory::table('api_import_batch', 'id')->find($cond, $orderby, $page, $pagesize, $key, $col, $d);
    }

    /**
     * 批次主表条件计数。
     *
     * @param array       $cond 条件；空=全表计数
     * @param object|null $d    连接/从库选择器
     * @return int 匹配行数
     */
    public static function rawCount($cond = array(), $d = NULL): int
    {
        return \App\Repository\RepositoryFactory::table('api_import_batch', 'id')->count($cond, $d);
    }

/**
     * 明细表条件分页查询（$key 默认空串 ⇒ 结果按数字下标返回，非按主键索引）。
     *
     * @param array       $cond     where 条件
     * @param array       $orderby  列名=>方向
     * @param int         $page     页码
     * @param int         $pagesize 每页条数（默认 100）
     * @param string      $key      结果索引列；空=不重排
     * @param array       $col      显式列清单；空=SELECT *（留痕）
     * @param object|null $d        连接/从库选择器
     * @return array 行数组；无结果返回空数组
     */
    public static function itemRawFind($cond = array(), $orderby = array('id' => -1), $page = 1, $pagesize = 100, $key = '', $col = array(), $d = NULL): array
    {
        return \App\Repository\RepositoryFactory::table('api_import_batch_item', 'id')->find($cond, $orderby, $page, $pagesize, $key, $col, $d);
    }

/**
     * 明细表条件删除；空条件返回 FALSE 防全表删。
     *
     * @param array       $cond 删除条件
     * @param object|null $d    连接/从库选择器
     * @return int|false 影响行数 / FALSE
     */
    public static function itemRawDelete($cond = array(), $d = NULL): int|false
    {
        return \App\Repository\RepositoryFactory::table('api_import_batch_item', 'id')->delete($cond, $d);
    }

    /**
     * 明细表批量插入（单条多值 INSERT，bulkInsert）。
     *
     * @param array       $rows 行数组的数组
     * @param object|null $d    连接/从库选择器
     * @return int|false 插入行数；空数组返回 FALSE
     */
    public static function itemBigInsert($rows, $d = NULL): int|false
    {
        return \App\Repository\RepositoryFactory::table('api_import_batch_item', 'id')->bigInsert($rows, $d);
    }

    /**
     * 建批次主表记录（对外入口）：先过 requireTables 建表守卫，再转发兼容壳
     * api_import_batch__create()（保留 model 层 hook 埋点）落到 rawCreate()。
     *
     * @param array $arr 列名=>值
     * @return int|false 新批次 ID / FALSE（空数组）
     */
    public static function create($arr): int|false
    {
        self::requireTables();
        return self::rawCreate($arr);
    }

    /**
     * 按主键更新批次主表一行（守卫同 create，转 rawUpdate 并剥不支持列）。
     *
     * @param int|string $id     批次主键
     * @param array      $update 列名=>值
     * @return int|false 影响行数 / FALSE（空更新）
     */
    public static function update($id, $update): int|false
    {
        self::requireTables();
        return self::rawUpdate($id, $update);
    }

    /**
     * 读批次主表单行（守卫同 create，转 rawRead）。
     *
     * @param int|string $id 批次主键
     * @return array|null 命中行 / NULL（不存在）
     */
    public static function read($id): ?array
    {
        self::requireTables();
        return self::rawRead($id);
    }

    /**
     * 批次主表条件分页查询（固定 id 倒序、以 id 作结果键，转 rawFind）。
     *
     * @param array $cond     where 条件
     * @param int   $page     页码
     * @param int   $pagesize 每页条数
     * @return array 以批次 id 索引的行数组
     */
    public static function find($cond = array(), $page = 1, $pagesize = 20): array
    {
        self::requireTables();
        return self::rawFind($cond, array('id' => -1), $page, $pagesize, 'id');
    }

    /**
     * 批次主表条件计数（守卫同 create，转 rawCount）。
     *
     * @param array $cond 条件；空=全表计数
     * @return int
     */
    public static function count($cond = array()): int
    {
        self::requireTables();
        return self::rawCount($cond);
    }

    /**
     * 批次列表内存预处理：逐行附加风险画像（attachRiskProfile，含 _risk_score 等派生键）
     * → 按 risk_level 过滤 → 按 $sort 排序（latest=倒序 id / risk_desc / skipped_desc / changed_desc，
     * 同分均以 id 倒序兜底）→ 切页。全量结果在 all_items 键返回，供上层做总览统计。
     * 注意是 PHP 侧分页，调用方须自行控制 $batches 规模（list() 上限 200）。
     *
     * @param array $batches   批次行数组
     * @param array $filters   目前仅消费 risk_level 键
     * @param string $sort     排序模式（见上）
     * @param int   $page      页码（越界自动钳到末页）
     * @param int   $pagesize  每页条数
     * @return array {items, all_items, total, page, pagesize, totalpage}
     */
    public static function listPrepare($batches, $filters = array(), $sort = 'latest', $page = 1, $pagesize = 20): array
    {
        $page = max(1, intval($page));
        $pagesize = max(1, intval($pagesize));
        $risk_level = $filters['risk_level'] ?? 'all';
        $prepared = array();

        foreach ($batches as $batch) {
            $batch = \App\Service\Collection\ApiBatchRiskService::attachRiskProfile($batch);
            $level = \App\Service\Collection\ApiBatchRiskService::levelKey(intval($batch['_risk_score'] ?? 0));
            if ($risk_level !== 'all' && $level !== $risk_level) {
                continue;
            }
            $prepared[] = $batch;
        }

        usort($prepared, function ($a, $b) use ($sort) {
            if ($sort === 'risk_desc') {
                $cmp = intval($b['_risk_score'] ?? 0) <=> intval($a['_risk_score'] ?? 0);
                return $cmp !== 0 ? $cmp : (intval($b['id'] ?? 0) <=> intval($a['id'] ?? 0));
            }
            if ($sort === 'skipped_desc') {
                $cmp = intval($b['duplicate_num'] ?? 0) <=> intval($a['duplicate_num'] ?? 0);
                if ($cmp !== 0) return $cmp;
                return intval($b['_risk_score'] ?? 0) <=> intval($a['_risk_score'] ?? 0);
            }
            if ($sort === 'changed_desc') {
                $a_changed = intval($a['imported_num'] ?? 0) + intval($a['updated_num'] ?? 0);
                $b_changed = intval($b['imported_num'] ?? 0) + intval($b['updated_num'] ?? 0);
                $cmp = $b_changed <=> $a_changed;
                return $cmp !== 0 ? $cmp : (intval($b['id'] ?? 0) <=> intval($a['id'] ?? 0));
            }
            return intval($b['id'] ?? 0) <=> intval($a['id'] ?? 0);
        });

        $total = count($prepared);
        $totalpage = $total > 0 ? intval(ceil($total / $pagesize)) : 1;
        if ($page > $totalpage) {
            $page = $totalpage;
        }
        $offset = ($page - 1) * $pagesize;

        return array(
            'items' => array_slice($prepared, $offset, $pagesize),
            'all_items' => $prepared,
            'total' => $total,
            'page' => $page,
            'pagesize' => $pagesize,
            'totalpage' => $totalpage,
        );
    }

    /**
     * 批次总览聚合统计：累计完成/回滚批次数、导入/更新总量、平均风险分，
     * 并挑出变更最多/跳过最多/风险最高三个 TOP 批次（后两者经 attachSkipBreakdown
     * 追加跳过原因细分）。空入参返回全零骨架。
     *
     * @param array $batches 批次行数组（foreach 值拷贝，不回写调用方）
     * @return array {total_batches, finished_batches, rolled_back_batches, total_imported,
     *               total_updated, avg_risk_score, top_updated_batch, top_skipped_batch, top_risk_batch}
     */
    public static function listAnalyze($batches): array
    {
        $stats = array(
            'total_batches' => count($batches),
            'finished_batches' => 0,
            'rolled_back_batches' => 0,
            'total_imported' => 0,
            'total_updated' => 0,
            'avg_risk_score' => 0,
            'top_updated_batch' => array(),
            'top_skipped_batch' => array(),
            'top_risk_batch' => array(),
        );
        if (empty($batches)) return $stats;

        $risk_sum = 0;
        $top_updated = NULL;
        $top_skipped = NULL;
        $top_risk = NULL;

        foreach ($batches as $batch) {
            $status = intval($batch['status'] ?? 0);
            $imported = max(0, intval($batch['imported_num'] ?? 0));
            $updated = max(0, intval($batch['updated_num'] ?? 0));
            $skipped = max(0, intval($batch['duplicate_num'] ?? 0));
            $risk = \App\Service\Collection\ApiBatchRiskService::profile($batch);
            $risk_score = intval($risk['score'] ?? 0);

            if ($status === 1) $stats['finished_batches']++;
            if ($status === 2) $stats['rolled_back_batches']++;
            $stats['total_imported'] += $imported;
            $stats['total_updated'] += $updated;
            $risk_sum += $risk_score;

            $batch['_risk_score'] = $risk_score;
            $batch['_risk_label'] = $risk['label'] ?? \App\Service\Collection\ApiBatchRiskService::label($risk_score);
            $batch['_risk_summary'] = $risk['summary'] ?? '';
            $batch['_risk_reasons'] = $risk['reasons'] ?? array();

            if ($top_updated === NULL || $imported + $updated > intval($top_updated['imported_num'] ?? 0) + intval($top_updated['updated_num'] ?? 0)) {
                $top_updated = $batch;
            }
            if ($top_skipped === NULL || $skipped > intval($top_skipped['duplicate_num'] ?? 0)) {
                $top_skipped = $batch;
            }
            if ($top_risk === NULL || $risk_score > intval($top_risk['_risk_score'] ?? 0)) {
                $top_risk = $batch;
            }
        }

        $stats['avg_risk_score'] = round($risk_sum / max(1, count($batches)), 2);
        $stats['top_updated_batch'] = $top_updated ?: array();
        $stats['top_skipped_batch'] = !empty($top_skipped) ? \App\Service\Collection\ApiBatchItemService::attachSkipBreakdown($top_skipped) : array();
        $stats['top_risk_batch'] = !empty($top_risk) ? \App\Service\Collection\ApiBatchItemService::attachSkipBreakdown($top_risk) : array();
        return $stats;
    }

    /**
     * 向批次追加明细行：逐行 itemFilterRow 剥旧库不支持列后 bigInsert 单语句批量写入。
     *
     * @param int|string $batch_id 批次主键（空则直接拒绝）
     * @param array      $rows     明细行数组
     * @return int|false 插入行数；入参为空或全部行被剥空返回 FALSE
     */
    public static function appendItems($batch_id, $rows): int|false
    {
        if (empty($batch_id) || empty($rows)) return FALSE;
        self::requireTables();
        $filtered_rows = array();
        foreach ($rows as $row) {
            $row = self::itemFilterRow($row);
            if (!empty($row)) {
                $filtered_rows[] = $row;
            }
        }
        if (empty($filtered_rows)) return FALSE;
        return self::itemBigInsert($filtered_rows);
    }

    /**
     * 回滚一个采集批次（低层实现）：
     *  · 批次不存在 / status=2 已回滚 → 直接返回 code=-1（fail-closed，不做破坏性操作）；
     *  · 无明细行 → 仅置 status=2 并返回 rollback_num=0；
     *  · 有明细行 → 取 vid 集合（明细表支持 action_type 列时仅回滚本批 create 动作产生的行，
     *    update 动作影响的旧内容不还原），经 VideoService::deleteAll 删视频，删全部明细，
     *    置 status=2/rollback_date/rollback_num，最后清分类列表缓存。
     *
     * @param int|string $batch_id 批次主键
     * @return array {code:0|(-1), message:string, rollback_num?:int}
     */
    public static function rollbackRaw($batch_id): array
    {
        try {
            return CollectionBatchStateService::withLock((int)$batch_id, static function () use ($batch_id) {
                \App\Service\System\ArticleTagSchema::ensureReady();
                $db = _SERVER('db');
                $pdo = ($db && method_exists($db, 'connect')) ? $db->connect() : null;
                $vodLockName = '';
                $isMysql = ($pdo instanceof \PDO)
                    ? (strtolower((string)$pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)) === 'mysql')
                    : (stripos((string)($db->type ?? 'mysql'), 'mysql') !== false);
                if ($pdo instanceof \PDO && $isMysql) {
                    $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
                    $vodLockName = 'collect_vod_' . substr(hash('sha256', $db->tablepre . $dbName), 0, 32);
                    $lkStmt = $pdo->prepare('SELECT GET_LOCK(?, 30)');
                    $lkStmt->execute(array($vodLockName));
                    if ((int)$lkStmt->fetchColumn() !== 1) {
                        throw new \RuntimeException('当前有采集或替换任务正在执行，请稍后再试');
                    }
                }
                $committedDeletedVids = array();
                try {
                    if ($db->inTransaction() || !$db->beginTransaction()) throw new \RuntimeException('无法开始回滚，请稍后重试');
                    try {
                        $result = self::rollbackLocked((int)$batch_id, $committedDeletedVids);
                        if ((int)$result['code'] !== 0) { $db->rollBack(); return $result; }
                        if (!$db->commit()) throw new \RuntimeException('批次回滚保存失败，请重试');
                    } catch (\Throwable $e) { $db->rollBack(); throw $e; }
                } finally {
                    if ($vodLockName !== '' && $pdo instanceof \PDO) {
                        try {
                            $relStmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                            $relStmt->execute(array($vodLockName));
                        } catch (\Throwable $e) {}
                    }
                }
                // 事务成功提交后再清理外部 ES 索引与各层缓存，避免回滚导致 ES/缓存不可逆失真
                \App\Service\Front\TypeService::bumpFacets();
                foreach ($committedDeletedVids as $_vid) {
                    content_cache_delete('vod_', $_vid);
                }
                if (!empty(_SERVER('conf')['es_on']) && $committedDeletedVids) {
                    foreach ($committedDeletedVids as $_vid) {
                        \App\Service\System\ElasticService::deleteOne((int)$_vid);
                    }
                }
                cache_delete('sticky_video_list');
                cache_shared_set('sticky_video_ver', time(), 86400);
                cache_delete('runtime');
                \App\Service\Content\CateService::deleteCache();
                page_cache_bump();
                return $result;
            });
        } catch (\RuntimeException $e) {
            return ['code'=>-1, 'message'=>$e instanceof \PDOException ? '批次回滚失败，请检查数据库后重试' : $e->getMessage()];
        }
    }

    private static function rollbackLocked(int $batch_id, array &$committedDeletedVids = array()): array
    {
        self::requireTables();
        $batch = CollectionBatchStateService::batch($batch_id);
        if (empty($batch)) {
            return array('code' => -1, 'message' => '批次不存在');
        }
        if (intval($batch['status']) === 2) {
            return array('code' => -1, 'message' => '该批次已回滚');
        }
        if (!self::itemSupportsField('action_type')
            && (CollectionBatchStateService::read($batch_id)['items_version'] ?? 0) !== 1) {
            return ['code'=>-1, 'message'=>'旧批次明细无法区分新增和更新，不能安全自动回滚；现有内容已保留，请先核对批次明细'];
        }
        $hasActionType = self::itemSupportsField('action_type');
        // 分页扫全批次明细（消除 100,000 条截断导致静默漏删），同时收集受影响分类重算 cate.videos
        $chunkSize = 2000;
        $scanPage = 1;
        $hasAnyItem = false;
        $affectedCids = array();
        $deletedVids = array();
        while (true) {
            $chunk = \App\Service\Collection\ApiBatchItemService::findByBatch($batch_id, $scanPage, $chunkSize);
            if (empty($chunk)) break;
            $hasAnyItem = true;
            $chunkVids = array();
            foreach ($chunk as $item) {
                if ($hasActionType && ($item['action_type'] ?? 'create') !== 'create') continue;
                $vid = intval($item['vid'] ?? 0);
                if ($vid > 0 && !isset($deletedVids[$vid])) {
                    $chunkVids[] = $vid;
                    $deletedVids[$vid] = true;
                    $itemCid = intval($item['cid'] ?? 0);
                    if ($itemCid > 0) $affectedCids[$itemCid] = true;
                }
            }
            if (!empty($chunkVids)) {
                foreach (array_chunk($chunkVids, 200) as $delPart) {
                    // 同时读取影片当前实际 cid（可能已在后台改过分类），避免现分类 cate.videos 虚高
                    $existingRows = \App\Repository\RepositoryFactory::vod()->find(array('vid' => $delPart), array('vid' => 1), 1, count($delPart), 'vid', array('vid', 'cid'));
                    if (empty($existingRows)) continue;
                    foreach ($existingRows as $er) {
                        $curCid = intval($er['cid'] ?? 0);
                        if ($curCid > 0) $affectedCids[$curCid] = true;
                    }
                    $existingVids = array_map('intval', array_keys($existingRows));
                    if (FALSE === \App\Service\Content\VideoService::deleteAll($existingVids, true)) {
                        xn_log('rollback aborted: VideoService::deleteAll returned FALSE, batch=' . $batch_id, 'api_batch_error');
                        return array('code' => -1, 'message' => '回滚失败：内容未被删除（多为回收站快照写入失败），批次保持未回滚，请检查回收站表结构后重试');
                    }
                    foreach ($existingVids as $ev) $committedDeletedVids[$ev] = $ev;
                }
            }
            if (count($chunk) < $chunkSize) break;
            $scanPage++;
        }
        if (!$hasAnyItem) {
            $saved = self::update($batch_id, array(
                'status' => 2,
                'rollback_date' => time(),
                'rollback_num' => 0,
                'note' => '批次无可回滚内容',
            ));
            if (!$saved) throw new \RuntimeException('批次回滚状态保存失败');
            return array('code' => 0, 'message' => '批次无可回滚内容', 'rollback_num' => 0);
        }
        // 重算受影响分类视频计数，避免回滚后 cate.videos 虚高
        foreach (array_keys($affectedCids) as $acid) {
            $cnt = \App\Service\Content\VideoService::countByCid($acid);
            \App\Service\Content\CateService::update($acid, array('videos' => $cnt));
        }
        if (self::itemRawDelete(array('batch_id' => $batch_id)) === false) throw new \RuntimeException('批次明细清理失败');
        $saved = self::update($batch_id, array(
            'status' => 2,
            'rollback_date' => time(),
            'rollback_num' => count($committedDeletedVids), // 批次导入后已被人工删除的影片不算在内
            'note' => '已回滚批次导入内容',
        ));
        if (!$saved) throw new \RuntimeException('批次回滚状态保存失败');
        \App\Service\Content\CateService::deleteCache();
        return array('code' => 0, 'message' => '回滚成功', 'rollback_num' => count($committedDeletedVids));
    }

}
