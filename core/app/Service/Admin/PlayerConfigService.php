<?php
namespace App\Service\Admin;

class PlayerConfigService
{
    /**
     * 规范读取单条播放器配置的排序值（数字越小越靠前；缺失或非数值按 $default 兜底，范围 0～999999）。
     *
     * @param mixed $entry 单条 vodplayer 配置项
     * @param int   $default 缺省值（与新采集源默认 1000 对齐）
     * @return int
     */
    public static function sortValue($entry, int $default = 1000): int
    {
        if (is_array($entry) && isset($entry['sort']) && is_numeric($entry['sort'])) {
            return max(0, min(999999, intval($entry['sort'])));
        }
        return max(0, min(999999, $default));
    }

    /**
     * 按 sort 升序稳定排序播放器映射表（数字越小越靠前；同值优先按 $tieOrder，其次保留原相对顺序）。
     * 保留关联键（播放器代码）与所有自定义字段（如 prefer_external）。
     *
     * @param array      $players  vodplayer 关联数组
     * @param array|null $tieOrder 可选同分先后映射 [code => seq]
     * @return array
     */
    public static function sortMap(array $players, ?array $tieOrder = null): array
    {
        if (count($players) <= 1) {
            return $players;
        }
        $meta = array();
        $pos = 0;
        foreach ($players as $code => $entry) {
            $key = (string)$code;
            $meta[$key] = array(
                'sort' => self::sortValue($entry),
                'tie' => ($tieOrder !== null && isset($tieOrder[$key])) ? intval($tieOrder[$key]) : PHP_INT_MAX,
                'pos' => $pos++,
            );
        }
        $keys = array_keys($players);
        usort($keys, static function ($a, $b) use ($meta): int {
            $ma = $meta[(string)$a];
            $mb = $meta[(string)$b];
            if ($ma['sort'] !== $mb['sort']) {
                return $ma['sort'] <=> $mb['sort'];
            }
            if ($ma['tie'] !== $mb['tie']) {
                return $ma['tie'] <=> $mb['tie'];
            }
            return $ma['pos'] <=> $mb['pos'];
        });
        $sorted = array();
        foreach ($keys as $code) {
            $sorted[$code] = $players[$code];
        }
        return $sorted;
    }

    /**
     * 计算新增播放器时的建议默认排序值（排在当前最大有效序号之后，按 10 向上取整，空表返回 100）。
     *
     * @param array $players vodplayer 映射表
     * @return int
     */
    public static function nextRank(array $players): int
    {
        if (empty($players)) {
            return 100;
        }
        $max = 0;
        foreach ($players as $entry) {
            $sv = self::sortValue($entry, 1000);
            if ($sv <= 999900 && $sv > $max) {
                $max = $sv;
            }
        }
        return min(999999, ((int)floor($max / 10) + 1) * 10);
    }

    /**
     * 失效播放器关联的前台缓存：同时推进 vod_read_ver（让已缓存的 VideoService::read() 重建 play_data
     * 线路名称与顺序）并推进整页缓存版本号。
     */
    public static function invalidatePlayerCaches(): void
    {
        if (function_exists('cache_shared_set')) {
            try {
                cache_shared_set('vod_read_ver', bin2hex(random_bytes(8)), 0);
            } catch (\Throwable $e) {
            }
        }
        function_exists('page_cache_bump') and page_cache_bump(true);
    }

    /**
     * 新增/覆盖一个播放器条目（写 KV 键 vodplayer，结构 conf['vodplayer'][code]）。
     *
     * 校验顺序：code/name 为空或格式不合法返回 success=false；
     * 地址形态用前台同款 player_parse_kind() 判定，不另写 scheme 规则——空串/@local=inline（站内内置播放器）、
     * / 开头=same（同源 iframe）、http(s)=remote（第三方解析站）、其余 bad 直接拒绝返回 success=false。
     * remote 分支的 SSRF 闸：outbound_block_private() 为真时解析 host 并拒私有/保留地址（出厂拦截）
     * （用户裁定默认关闭，局域网部署下解析站常在 LAN）。inline 会把地址归零成空串存储。
     *
     * 落库前按 sort 升序整理 vodplayer 映射并保留既有 prefer_external（改为 inline 时清零），
     * 随后 kv_set('vodplayer')、刷新 vod_read_ver 与整页缓存，并 admin_audit_log('player_add') 留痕。
     *
     * @param string $player_code 播放器标识（同时作 from 与数组键）
     * @param string $player_name 显示名（同时作 show/des）
     * @param string $player_url 解析地址（可为空串=站内本地播放器）
     * @param int $player_rank 排序值（越小越前，范围 0～999999，写入 sort）
     * @return array {success:bool, msg:string}
     */
    public static function add(string $player_code, string $player_name, string $player_url, int $player_rank = 0): array
    {
        $conf = _SERVER('conf');
        if (!is_array($conf)) {
            $conf = array();
        }

        $player_code = trim($player_code);
        if (empty($player_code)) {
            return array('success' => false, 'msg' => lang('player_code_is_empty'));
        }
        if (!preg_match('/^[A-Za-z0-9_.-]{1,32}$/', $player_code)) {
            return array('success' => false, 'msg' => '播放器代码格式不合法：仅允许字母、数字、下划线、点与短横线（1-32 位）');
        }
        if (empty($player_name)) {
            return array('success' => false, 'msg' => lang('player_name_is_empty'));
        }

        // 形态口径与前台 PlayService 完全共用 player_parse_kind()，不在此另写一份 scheme 判断：
        //   空串 / @local = 站内本地播放器（artplayer + 弹幕）；/开头 = 站内播放页（同源 iframe）；
        //   http(s) = 第三方解析站。旧实现把「空地址」直接判非法，等于无法选择本站播放器。
        $kind = player_parse_kind($player_url);
        if ('bad' === $kind) {
            return array('success' => false, 'msg' => '播放器解析地址不合法：可留空（用站内本地播放器）、填站内路径（以 / 开头）或填 http/https 完整地址');
        }
        if ('remote' === $kind) {
            // 与出站闸共用 outbound_url_safe（覆盖 IPv4/IPv6/CGNAT/映射地址，受 outbound_block_private 控制）
            if (outbound_block_private() && !outbound_url_safe($player_url, TRUE)) {
                return array('success' => false, 'msg' => '禁止使用内网/保留地址作为播放器解析地址');
            }
        }
        $player_url = ('inline' === $kind) ? '' : trim($player_url);
        $player_rank = max(0, min(999999, $player_rank));
        $tip = ('remote' === $kind) ? '无需安装任何插件' : '站内本地播放器，无需安装任何插件';

        $arr = isset($conf['vodplayer']) && is_array($conf['vodplayer']) ? $conf['vodplayer'] : array();
        $existing = isset($arr[$player_code]) && is_array($arr[$player_code]) ? $arr[$player_code] : array();
        $entry = array(
            'status' => '1',
            'from' => $player_code,
            'show' => $player_name,
            'des' => $player_name,
            'target' => '_self',
            'ps' => '1',
            'parse' => $player_url,
            'sort' => $player_rank,
            'tip' => $tip,
        );
        if ('inline' !== $kind && !empty($existing['prefer_external'])) {
            $entry['prefer_external'] = 1;
        }
        $arr[$player_code] = $entry;
        $arr = self::sortMap($arr);
        $conf['vodplayer'] = $arr;
        if (FALSE === kv_set('vodplayer', $conf['vodplayer'])) {
            return array('success' => false, 'msg' => lang('save_failed'));
        }
        if (class_exists('\App')) {
            \App::set('conf', $conf);
        }
        self::invalidatePlayerCaches();
        admin_audit_log('player_add', array('code' => $player_code, 'name' => $player_name, 'kind' => $kind, 'sort' => $player_rank));
        return array('success' => true, 'msg' => lang('player_seting'));
    }

    /**
     * 批量调整播放器排序：入参是 [{id:播放器 code, rank:新排序值}, …]（后台表格提交形态），
     * 校验非负整数排序值（拒绝空串/非数字，防止 NaN 静默归零冲到首位），写回 sort 后按 sort 升序
     * （同值按提交顺序）重排 conf['vodplayer'] 并整体落库，同时刷新 vod_read_ver 与整页缓存。
     *
     * @param array $rows 排序行列表
     * @return array {success:bool, msg:string, order?:string[]}
     */
    public static function sort(array $rows): array
    {
        $conf = _SERVER('conf');
        if (!is_array($conf)) {
            $conf = array();
        }
        if (empty($rows)) {
            return array('success' => false, 'msg' => lang('data_is_empty'));
        }
        $arrs = array_filter($rows, static function ($v): bool {
            return $v !== '' && $v !== null;
        });
        $arr = isset($conf['vodplayer']) && is_array($conf['vodplayer']) ? $conf['vodplayer'] : array();
        $tieOrder = array();
        $seq = 0;
        $updated = 0;
        foreach ($arrs as $val) {
            if (!is_array($val) || !isset($val['id']) || !is_scalar($val['id'])) {
                continue;
            }
            $id = (string)$val['id'];
            if (!isset($arr[$id]) || !is_array($arr[$id])) {
                continue;
            }
            $rawRank = $val['rank'] ?? null;
            if (is_int($rawRank)) {
                $rank = $rawRank;
            } elseif (is_string($rawRank) && preg_match('/^\s*\d+\s*$/', $rawRank)) {
                $rank = intval(trim($rawRank));
            } elseif (is_float($rawRank) && is_finite($rawRank) && floor($rawRank) === $rawRank && $rawRank >= 0) {
                $rank = intval($rawRank);
            } else {
                return array('success' => false, 'msg' => '排序值必须为 0～999999 的整数');
            }
            if ($rank < 0 || $rank > 999999) {
                return array('success' => false, 'msg' => '排序值必须为 0～999999 的整数');
            }
            $arr[$id]['sort'] = $rank;
            $tieOrder[$id] = $seq++;
            $updated++;
        }
        if ($updated === 0) {
            return array('success' => false, 'msg' => lang('data_is_empty'));
        }
        $arr = self::sortMap($arr, $tieOrder);
        $conf['vodplayer'] = $arr;
        if (FALSE === kv_set('vodplayer', $conf['vodplayer'])) {
            return array('success' => false, 'msg' => lang('save_failed'));
        }
        if (class_exists('\App')) {
            \App::set('conf', $conf);
        }
        self::invalidatePlayerCaches();
        admin_audit_log('player_sort', array('count' => $updated, 'order' => array_keys($arr)));
        return array('success' => true, 'msg' => lang('update_successfully'), 'order' => array_keys($arr), 'next_rank' => self::nextRank($arr));
    }

    /** 删除播放器条目：从 conf['vodplayer'] 里 unset 该 code 后整体 kv_set 回写并刷新缓存与审计。@param string $from 播放器标识（vodplayer 的数组键） @return array {success:bool, msg:string} */
    public static function delete(string $from): array
    {
        $conf = _SERVER('conf');
        if (!is_array($conf)) {
            $conf = array();
        }
        $arr = isset($conf['vodplayer']) && is_array($conf['vodplayer']) ? $conf['vodplayer'] : array();
        if (isset($arr[$from])) unset($arr[$from]);
        $conf['vodplayer'] = $arr;
        if (FALSE === kv_set('vodplayer', $conf['vodplayer'])) {
            return array('success' => false, 'msg' => lang('delete_failed'));
        }
        if (class_exists('\App')) {
            \App::set('conf', $conf);
        }
        self::invalidatePlayerCaches();
        admin_audit_log('player_delete', array('from' => $from));
        return array('success' => true, 'msg' => lang('delete_successfully'), 'next_rank' => self::nextRank($arr));
    }
}

