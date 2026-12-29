<?php
namespace App\Service\Collection;

class ApiSourceService
{
    /**
     * 采集源地址解析：与 ApiExecutionService::fetchJson 同口径——先 core_decrypt（商店旧密文），
     * 解不出则认明文。最终地址必须是带主机名的 http/https，否则返回 ''（file:/gopher:/javascript: 等一律拒）。
     * 内网/元数据地址由出站层 outbound_url_safe 在实际请求时再拦一道，这里只管协议形态。
     * @param string $api 表单/配置里的采集源地址（密文或明文）
     * @param bool $allowLegacyDecrypt 只有读取已入库的旧数据才允许解密；新提交的地址传 false，
     *                                 必须是明文，否则提交密文再看报错就能把它解出来
     * @return string 可用的明文 http(s) 基址；非法返回 ''
     */
    public static function resolveUrl(string $api, bool $allowLegacyDecrypt = true): string
    {
        $api = trim($api);
        if ('' === $api) return '';
        $url = $allowLegacyDecrypt && function_exists('core_decrypt') ? (string)core_decrypt($api) : '';
        '' === $url and $url = $api;
        $p = parse_url($url);
        if (!is_array($p) || empty($p['host'])) return '';
        if (!in_array(strtolower((string)($p['scheme'] ?? '')), array('http', 'https'), true)) return '';
        return $url;
    }

    /** 替换采集动作参数，保留线路路径和其他参数的原始编码。 */
    public static function withQuery(string $url, array $parameters, array $defaults = []): string
    {
        $parts = explode('?', explode('#', $url, 2)[0], 2);
        $query = [];
        foreach (explode('&', $parts[1] ?? '') as $pair) {
            $key = urldecode(explode('=', $pair, 2)[0]);
            unset($defaults[$key]);
            if ($pair !== '' && !array_key_exists($key, $parameters)) $query[] = $pair;
        }
        $query[] = http_build_query($parameters + $defaults, '', '&', PHP_QUERY_RFC3986);
        return $parts[0] . '?' . implode('&', $query);
    }

    /**
     * 能否改动已有播放器和全站默认播放器（「设置」权限 manageset，与播放器设置页同一权限）。
     * 采集权限 manageapi 只管采集源，不能顺带改写前台播放地址。
     * @param bool|null $canManageSet 调用方已判断好的结果；null 时按当前登录的管理员判断，
     *                                命令行等没有登录管理员的场景放行，后台请求识别不出身份则拒绝
     */
    public static function canManagePlayers(?bool $canManageSet = null): bool
    {
        if ($canManageSet !== null) return $canManageSet;
        $gid = intval($GLOBALS['gid'] ?? 0);
        if ($gid > 0) return \App\Service\Account\GroupService::access($gid, 'manageset');
        return PHP_SAPI === 'cli' || !defined('IN_ADMIN');
    }

    /**
     * 保存或更新采集源
     * 
     * @param string $code 采集源编码
     * @param string $api API地址
     * @param string $name 名称
     * @param string $play 播放器解析地址
     * @param int|null $model 0 视频、1 文章；未指定时保留已有类型，旧混合源保持未标记
     * @param bool|null $canManageSet 能否改动已有播放器，见 canManagePlayers()；不能时只更新采集源，
     *                                已有播放器原样保留，提交了不同的解析地址则整次保存失败
     * @return array ['success' => bool, 'msg' => string]
     */
    public static function set(string $code, string $api, string $name, string $play, ?int $model = null, ?bool $canManageSet = null): array
    {
        if ('' === $code || !preg_match('#^[A-Za-z0-9_.-]{1,32}$#D', $code)) {
            return ['success' => false, 'msg' => '采集源编码仅允许字母/数字/下划线/点/短横线（1-32 位）'];
        }
        $canManageSet = self::canManagePlayers($canManageSet);
        // default 是没有专属播放器的线路共用的兜底播放器，改它等于改全站
        if (!$canManageSet && 'default' === strtolower($code)) {
            return ['success' => false, 'msg' => '编码 default 是全站默认播放器，需要「设置」权限才能修改'];
        }
        if ('' === self::resolveUrl($api, false)) {
            return ['success' => false, 'msg' => '采集源地址必须为 http/https 协议'];
        }

        // 播放器解析地址校验：与 player_parse_kind() 同口径，拒绝引号/尖括号/控制字符与非法协议
        $play = trim($play);
        if ('' !== $play) {
            $kind = function_exists('player_parse_kind') ? player_parse_kind($play) : (preg_match('#^https?://[^\s<>"\'`\\\\\x00-\x1F\x7F]+$#i', $play) ? 'remote' : 'bad');
            if ('bad' === $kind) {
                return ['success' => false, 'msg' => '播放器解析地址格式无效（支持留空内置播放、站内 / 路径或 http/https 地址）'];
            }
            // 与播放器设置页 PlayerConfigService::add() 同一道内网地址闸
            if ('remote' === $kind && outbound_block_private() && !outbound_url_safe($play, TRUE)) {
                return ['success' => false, 'msg' => '禁止使用内网/保留地址作为播放器解析地址'];
            }
        }

        if ($model !== null && !in_array($model, [0, 1], true)) {
            return ['success' => false, 'msg' => '采集类型无效'];
        }

        $denied = false;
        $deniedNewExternal = false;
        $ok = CollectionCategoryService::updateKvKeys(['api', 'vodplayer'], static function (array $current) use ($code, $api, $name, $play, $model, $canManageSet, &$denied, &$deniedNewExternal) {
            $apiMap = $current['api'] ?? [];
            $playerMap = $current['vodplayer'] ?? [];
            // 在锁内核对：没有「设置」权限时已有播放器只能原样保留；新建播放器只允许站内内置（空串或 @local），不得注入外链解析地址
            $keepPlayer = !$canManageSet && isset($playerMap[$code]);
            if ($keepPlayer && '' !== $play && !self::samePlayer($play, $playerMap[$code])) {
                $denied = true;
                return null;
            }
            if (!$canManageSet && !isset($playerMap[$code]) && '' !== $play && '@local' !== $play) {
                $deniedNewExternal = true;
                return null;
            }
            $resolvedModel = $model ?? CollectionCategoryService::sourceModel($code, ['api' => $apiMap]);
            $entry = [
                'api' => $api,
                'code' => $code,
            ];
            if ($resolvedModel !== null) $entry['model'] = $resolvedModel;
            $apiMap[$code] = $entry;
            if ($keepPlayer) return ['api' => $apiMap];
            $existingSort = \App\Service\Admin\PlayerConfigService::sortValue($playerMap[$code] ?? null, 1000);
            $preferExternal = !empty($playerMap[$code]['prefer_external']) && '' !== $play;
            unset($playerMap[$code]);
            $playerMap[$code] = [
                'status' => '1',
                'from' => $code,
                'show' => $name,
                'des' => $name,
                'target' => '_self',
                'ps' => '1',
                'parse' => $play,
                'sort' => $existingSort,
                'tip' => '' === $play ? '站内本地播放器，无需安装任何插件' : '无需安装任何插件',
            ];
            if ($preferExternal) {
                $playerMap[$code]['prefer_external'] = 1;
            }
            return ['api' => $apiMap, 'vodplayer' => $playerMap];
        });
        if ($denied) {
            return ['success' => false, 'msg' => '该编码已有播放器，修改解析地址需要「设置」权限；只更新采集地址时请将播放器地址留空'];
        }
        if ($deniedNewExternal) {
            return ['success' => false, 'msg' => '配置外链播放器解析地址需要「设置」权限；无此权限时请将播放器地址留空以使用站内内置播放器'];
        }
        if (!$ok) {
            return ['success' => false, 'msg' => '保存采集源失败，请稍后重试'];
        }
        // 播放器地址与名称直接写在视频与播放页缓存里，改动后同步刷新 vod_read_ver 与整页缓存
        \App\Service\Admin\PlayerConfigService::invalidatePlayerCaches();

        admin_audit_log('api_source_set', ['code' => $code]);

        return ['success' => true, 'msg' => '设置采集源、播放器成功'];
    }

    /** 提交的解析地址与已有播放器是否相同；空串和 @local 都表示站内播放器。 */
    private static function samePlayer(string $play, $player): bool
    {
        $parse = is_array($player) ? trim((string)($player['parse'] ?? '')) : '';
        return ($play === '@local' ? '' : $play) === ($parse === '@local' ? '' : $parse);
    }

    /**
     * 删除采集源（注意：保留 vodplayer[$code]，防止已入库历史视频失去播放器配置导致无法播放）
     * 
     * @param string $code 采集源编码
     * @return array ['success' => bool, 'msg' => string]
     */
    public static function delete(string $code): array
    {
        $ok = CollectionCategoryService::updateKvKeys(['api', 'bind'], static function (array $current) use ($code) {
            $apiMap = $current['api'] ?? [];
            $bindMap = $current['bind'] ?? [];
            unset($apiMap[$code], $bindMap[$code]);
            return ['api' => $apiMap, 'bind' => $bindMap];
        });
        if (!$ok) {
            return ['success' => false, 'msg' => '移除采集源失败，请稍后重试'];
        }

        admin_audit_log('api_source_del', ['code' => $code]);

        return ['success' => true, 'msg' => '移除采集源成功'];
    }
}
