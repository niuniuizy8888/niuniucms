<?php
namespace App\Service\Collection;

class ApiSourceService
{
    /**
     * 采集源地址解析：与 ApiExecutionService::fetchJson 同口径——先 core_decrypt（商店旧密文），
     * 解不出则认明文。最终地址必须是带主机名的 http/https，否则返回 ''（file:/gopher:/javascript: 等一律拒）。
     * 内网/元数据地址由出站层 outbound_url_safe 在实际请求时再拦一道，这里只管协议形态。
     * @param string $api 表单/配置里的采集源地址（密文或明文）
     * @return string 可用的明文 http(s) 基址；非法返回 ''
     */
    public static function resolveUrl(string $api): string
    {
        $api = trim($api);
        if ('' === $api) return '';
        $url = function_exists('core_decrypt') ? (string)core_decrypt($api) : '';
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
     * 保存或更新采集源
     * 
     * @param string $code 采集源编码
     * @param string $api API地址
     * @param string $name 名称
     * @param string $play 播放器解析地址
     * @param int|null $model 0 视频、1 文章；未指定时保留已有类型，旧混合源保持未标记
     * @return array ['success' => bool, 'msg' => string]
     */
    public static function set(string $code, string $api, string $name, string $play, ?int $model = null): array
    {
        if ('' === $code || !preg_match('#^[A-Za-z0-9_.-]{1,32}$#', $code)) {
            return ['success' => false, 'msg' => '采集源编码仅允许字母/数字/下划线/点/短横线（1-32 位）'];
        }
        if ('' === self::resolveUrl($api)) {
            return ['success' => false, 'msg' => '采集源地址必须为 http/https 协议'];
        }

        // 播放器解析地址校验：与 player_parse_kind() 同口径，拒绝引号/尖括号/控制字符与非法协议
        $play = trim($play);
        if ('' !== $play) {
            $kind = function_exists('player_parse_kind') ? player_parse_kind($play) : (preg_match('#^https?://[^\s<>"\'`\\\\\x00-\x1F\x7F]+$#i', $play) ? 'remote' : 'bad');
            if ('bad' === $kind) {
                return ['success' => false, 'msg' => '播放器解析地址格式无效（支持留空内置播放、站内 / 路径或 http/https 地址）'];
            }
        }

        if ($model !== null && !in_array($model, [0, 1], true)) {
            return ['success' => false, 'msg' => '采集类型无效'];
        }

        $ok = CollectionCategoryService::updateKvKeys(['api', 'vodplayer'], static function (array $current) use ($code, $api, $name, $play, $model) {
            $apiMap = $current['api'] ?? [];
            $playerMap = $current['vodplayer'] ?? [];
            $resolvedModel = $model ?? CollectionCategoryService::sourceModel($code, ['api' => $apiMap]);
            $entry = [
                'api' => $api,
                'code' => $code,
            ];
            if ($resolvedModel !== null) $entry['model'] = $resolvedModel;
            $apiMap[$code] = $entry;
            unset($playerMap[$code]);
            $playerMap[$code] = [
                'status' => '1',
                'from' => $code,
                'show' => $name,
                'des' => $name,
                'target' => '_self',
                'ps' => '1',
                'parse' => $play,
                'sort' => '1000',
                'tip' => '无需安装任何插件',
            ];
            return ['api' => $apiMap, 'vodplayer' => $playerMap];
        });
        if (!$ok) {
            return ['success' => false, 'msg' => '保存采集源失败，请稍后重试'];
        }

        admin_audit_log('api_source_set', ['code' => $code]);

        return ['success' => true, 'msg' => '设置采集源、播放器成功'];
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
