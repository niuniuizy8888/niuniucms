<?php
namespace App\Service\Collection;

class ApiArtService
{
    /**
     * 设置文章采集源
     * 
     * @param string $code 采集源编码
     * @param string $api API地址
     * @param string $name 名称
     * @return array ['success' => bool, 'msg' => string]
     */
    public static function set(string $code, string $api, string $name): array
    {
        if ('' === $code || !preg_match('#^[A-Za-z0-9_.-]{1,32}$#D', $code)) {
            return ['success' => false, 'msg' => '采集源编码仅允许字母/数字/下划线/点/短横线（1-32 位）'];
        }
        if ('' === ApiSourceService::resolveUrl($api, false)) {
            return ['success' => false, 'msg' => '采集源地址必须为 http/https 协议'];
        }

        $ok = CollectionCategoryService::updateKvKeys(['api'], static function (array $current) use ($code, $api) {
            $apiMap = $current['api'] ?? [];
            $apiMap[$code] = [
                'api' => $api,
                'code' => $code,
                'model' => 1,
            ];
            return ['api' => $apiMap];
        });
        if (!$ok) {
            return ['success' => false, 'msg' => '设置采集源失败，请稍后重试'];
        }

        admin_audit_log('api_set_art', ['code' => $code]);

        return ['success' => true, 'msg' => '设置采集源成功'];
    }

    /**
     * 删除文章采集源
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

        admin_audit_log('api_artdel', ['code' => $code]);

        return ['success' => true, 'msg' => '移除采集源成功'];
    }

    /**
     * 文章自动绑定所有同名分类
     * 
     * @param string $code 采集源编码
     * @param string $api API地址
     * @return array ['success' => bool, 'msg' => string]
     */
    public static function autoBindAll(string $code, string $api): array
    {
        $conf = _SERVER('conf');
        $hasStored = isset($conf['api'][$code]['api']) && '' !== (string)$conf['api'][$code]['api'];
        $api = $hasStored ? (string)$conf['api'][$code]['api'] : $api;
        
        if (empty($code) || empty($api)) {
            return ['success' => false, 'msg' => '参数不完整'];
        }
        if (!$hasStored && '' === ApiSourceService::resolveUrl($api, false)) {
            return ['success' => false, 'msg' => '采集源地址必须为 http/https 协议'];
        }
        $model = CollectionCategoryService::sourceModel($code, $conf);
        if ($model !== null && $model !== 1) return ['success' => false, 'msg' => '采集源类型不符，请在视频采集中绑定分类'];
        
        $apiarr = \App\Service\Collection\ApiExecutionService::sourceClassList($code, $api);
        if (empty($apiarr)) {
            return ['success' => false, 'msg' => '未取到采集源分类（源站不可达或接口无 class 字段），已保留原有绑定'];
        }

        $catelist = CollectionCategoryService::targets(1);
        $arrlista = arrlist_key_values($catelist, 'name', 'cid');
        
        $catelistarr = array();
        foreach ($apiarr as $key => $value) {
            // 缓存里可能还有旧的坏条目：分类名不是文本时不能拿来当数组键
            if (!is_array($value) || !is_scalar($value['type_name'] ?? null)) continue;
            $sitetype = (string)$value['type_name'];
            $tname = htmlspecialchars($sitetype, ENT_QUOTES, 'UTF-8');
            $match_cid = $arrlista[$sitetype] ?? $arrlista[$tname] ?? '';
            if (!empty($sitetype) && !empty($match_cid)) {
                $catelistarr[] = array(
                    'cid' => $match_cid,
                    'name' => $sitetype,
                );
            }
        }
        $catelistarr = arrlist_key_values($catelistarr, 'name', 'cid');

        if (empty($catelistarr)) {
            return ['success' => false, 'msg' => '源站 ' . count($apiarr) . ' 个分类在本地无同名分类，未做任何绑定（请先执行「一键采集」或「创建分类」）'];
        }

        $ok = CollectionCategoryService::updateKvKeys(['bind'], static function (array $current) use ($code, $catelistarr) {
            $bindMap = $current['bind'] ?? [];
            $bindMap[$code] = $catelistarr;
            return ['bind' => $bindMap];
        });
        if (!$ok) {
            return ['success' => false, 'msg' => '保存分类绑定失败，请稍后重试'];
        }
        
        admin_audit_log('api_art_auto', array('code' => $code));
        
        return ['success' => true, 'msg' => '绑定已有分类成功：绑定 ' . count($catelistarr) . ' 个（源站 ' . count($apiarr) . ' 个）'];
    }
}
