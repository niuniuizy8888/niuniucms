<?php
namespace App\Service\Front;

class DanmuService
{
    /** 弹幕功能是否开启（历史配置约定 0=开启 / 1=关闭，缺省关闭；全站统一走本入口避免反写） */
    public static function isToggleOn(?array $conf = null): bool
    {
        if ($conf === null) {
            $raw = _SERVER('conf');
            $conf = is_array($raw) ? $raw : array();
        }
        return 0 === intval($conf['danmu']['danmu_toggle'] ?? 1);
    }

    public static function buildList($vid, $max, ?int $gid = null, ?array $conf = null, int $ep = 0): array
    {
        $vid = intval($vid);
        $max = max(1, min(intval($max), 1000));
        $conf = $conf ?? (_SERVER('conf') ?: array());
        if (!self::isToggleOn($conf)) {
            return array('vid' => $vid, 'danmu_data' => array(), 'total' => 0, 'forbidden' => true, 'status' => 403, 'msg' => '弹幕功能已关闭');
        }
        $video = $vid > 0 ? \App\Service\Content\VideoService::read($vid) : null;
        if (empty($video) || !\App\Service\Content\ContentVisibilityService::videoVisible($video)) {
            return array('vid' => $vid, 'danmu_data' => array(), 'total' => 0, 'forbidden' => true, 'status' => 404, 'msg' => '视频不存在');
        }
        $groupId = $gid !== null ? $gid : intval($GLOBALS['gid'] ?? 0);
        if (!\App\Service\Content\CateService::accessUser(intval($video['cid'] ?? 0), $groupId, 'allowread')) {
            return array('vid' => $vid, 'danmu_data' => array(), 'total' => 0, 'forbidden' => true, 'status' => 403, 'msg' => '无权访问该视频弹幕');
        }
        $danmu_list = \App\Service\Content\DanmuService::listByVideo($vid, $max, $ep);
        $danmu_data = \App\Service\Content\DanmuService::formatData($danmu_list);
        return array(
            'vid' => $vid,
            'danmu_data' => $danmu_data,
            'total' => count($danmu_data),
        );
    }

    public static function send($conf, $uid, $user): array
    {
        if (!self::isToggleOn(is_array($conf) ? $conf : null)) {
            return array('code' => 0, 'msg' => '弹幕功能已关闭');
        }
        // CSRF token（游客 UA 绑定，播放页下发；审计修复）
        $nextToken = bull_token_verify(0, param('safe_token'), 'danmu_send');
        if (FALSE === $nextToken) {
            return array('code' => -2, 'token_error' => true, 'msg' => '非法操作');
        }
        $tok = is_string($nextToken) ? $nextToken : '';
        $throttle_key = function_exists('ip_rate_bucket') ? ip_rate_bucket((string)(_SERVER('ip') ?: ip())) : (string)(_SERVER('ip') ?: ip()); // IPv6 按 /64 归并
        if (!\App\Service\System\ThrottleService::check('danmu_send', $throttle_key, 30, 60)) {
            return array('code' => 0, 'msg' => '操作过于频繁，请稍后再试', 'safe_token' => $tok);
        }
        if ($uid > 0 && !\App\Service\System\ThrottleService::check('danmu_send_uid', (string)intval($uid), 30, 60)) {
            return array('code' => 0, 'msg' => '操作过于频繁，请稍后再试', 'safe_token' => $tok);
        }
        $validate_request = \App\Service\Content\DanmuService::validateSendRequest($conf);
        if (empty($validate_request['ok'])) {
            return array('code' => 0, 'msg' => $validate_request['msg'], 'safe_token' => $tok);
        }

        $data = \App\Service\Content\DanmuService::buildSendPayload($uid, $user);
        // 先核对影片和权限，再做防重复：防重复校验通过即占位 120 秒，放在前面时发错影片也会占住这段文字
        if (!empty($data['vid'])) {
            $video = \App\Service\Content\VideoService::read(intval($data['vid'] ?? 0));
            if (empty($video) || !\App\Service\Content\ContentVisibilityService::videoVisible($video)) {
                return array('code' => 0, 'msg' => '视频不存在', 'safe_token' => $tok);
            }
            $groupId = intval(is_array($user) ? ($user['gid'] ?? ($GLOBALS['gid'] ?? 0)) : ($GLOBALS['gid'] ?? 0));
            if (!\App\Service\Content\CateService::accessUser(intval($video['cid'] ?? 0), $groupId, 'allowread')) {
                return array('code' => 0, 'msg' => '无权对该视频发表弹幕', 'safe_token' => $tok);
            }
        }
        $validate_payload = \App\Service\Content\DanmuService::validatePayload($data);
        if (empty($validate_payload['ok'])) {
            return array('code' => 0, 'msg' => $validate_payload['msg'], 'safe_token' => $tok);
        }

        $result = \App\Service\Content\DanmuService::create($data);
        if ($result) {
            // 回传的弹幕与 danmu-list 同一格式：入库行里有访客 IP 和转义过的文字，不能原样给前端
            return array('code' => 1, 'msg' => '发送成功', 'data' => \App\Service\Content\DanmuService::formatData(array($data))[0], 'safe_token' => $tok);
        }
        return array('code' => 0, 'msg' => '发送失败', 'safe_token' => $tok);
    }
}
