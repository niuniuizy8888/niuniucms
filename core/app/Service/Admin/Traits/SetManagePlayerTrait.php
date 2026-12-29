<?php
namespace App\Service\Admin\Traits;

use App\Service\Admin\PlayerConfigService;

/**
 * 播放器配置（playerAdd/playerPage/savePlayer）（从 SetManageService 拆分，Trait 组合）
 */
trait SetManagePlayerTrait
{
    /**
     * 后台新增播放器：verifyToken（场景 admin_set_player_add，失败即 message 终止）→ 取参（admin_param_*
     * 带长度钳制）→ 转 PlayerConfigService::add()（写 conf['vodplayer'] 并 kv 持久化；空 player_code/
     * name 在其内部 message 拦截）。成功时记 player_add 审计。
     * @param int $uid 管理员 ID
     * @return array code/message（成功走 jump 跳转提示，失败仅回消息；非布尔裁定，调用方看 code）
     */
    public static function playerAdd(int $uid): array
    {
        self::verifyToken($uid, 'admin_set_player_add');
        $player_code = admin_param_text('player_code', '', 50);
        $editing = admin_param_text('player_edit', '', 50);
        if ('' !== $editing && $editing !== $player_code) {
            return array('code' => 1, 'message' => '播放器代码不能修改；需要新代码时请添加播放器');
        }
        if ('' === $editing && isset(_SERVER('conf')['vodplayer'][$player_code])) {
            return array('code' => 1, 'message' => '播放器代码「' . $player_code . '」已存在，请换一个代码，或在列表中编辑原播放器');
        }
        $rawRank = _POST('player_rank');
        if (is_int($rawRank)) {
            $rank = $rawRank;
        } elseif (is_string($rawRank) && preg_match('/^\s*\d+\s*$/', $rawRank)) {
            $rank = intval(trim($rawRank));
        } else {
            return array('code' => 1, 'message' => '排序值必须为 0～999999 的整数');
        }
        if ($rank < 0 || $rank > 999999) {
            return array('code' => 1, 'message' => '排序值必须为 0～999999 的整数');
        }
        $result = PlayerConfigService::add(
            $player_code,
            admin_param_text('player_name', '', 100),
            admin_param_text('player_url', '', 1024),
            $rank
        );
        $result['success'] and admin_audit_log('player_add', array('from' => $player_code));
        return array(
            'code' => $result['success'] ? 0 : 1,
            'message' => $result['success'] ? jump($result['msg'], url('set-player', array(), TRUE), 3) : $result['msg'],
        );
    }

    /**
     * 播放器配置页数据装配：按 sort 升序整理 conf['vodplayer'] 映射列表，签发 add/save 两个场景的
     * safe_token（admin_set_player_add / admin_set_player，供页内两类写操作分别校验）。
     * @param array $conf 站点配置（含 vodplayer 表）
     * @param int $uid 管理员 ID
     * @return array header/arrlist/next_rank/safe_token/safe_token_save
     */
    public static function playerPage(array $conf, int $uid): array
    {
        $add_token = bull_token_set($uid, 'admin_set_player_add');
        $save_token = bull_token_set($uid, 'admin_set_player');
        $raw = isset($conf['vodplayer']) && is_array($conf['vodplayer']) ? $conf['vodplayer'] : array();
        $arrlist = PlayerConfigService::sortMap($raw);
        return array(
            'header' => array(
                'title' => lang('player_set'),
            ),
            'arrlist' => $arrlist,
            'next_rank' => PlayerConfigService::nextRank($arrlist),
            'safe_token' => $add_token,
            'safe_token_save' => $save_token,
        );
    }

    /**
     * 播放器批量保存（排序/删除二合一）：verifyToken（场景 admin_set_player）后按 type 分流——
     * type==2 走 PlayerConfigService::sort(_POST('data')) 重排，否则按 from 键删除该播放器。
     * @param int $uid 管理员 ID
     * @return array code/message/extra
     */
    public static function savePlayer(int $uid): array
    {
        $nextToken = self::verifyToken($uid, 'admin_set_player');
        $type = admin_param_int('type');
        admin_audit_log('player_modify', array('type' => $type));
        $baseExtra = '' !== $nextToken ? array('safe_token_save' => $nextToken) : array();
        if (2 == $type) {
            $data = _POST('data');
            if (!is_array($data)) {
                return array('code' => -1, 'message' => lang('data_malformation'), 'extra' => $baseExtra);
            }
            $result = PlayerConfigService::sort($data);
            $extra = $baseExtra;
            if (isset($result['order']) && is_array($result['order'])) {
                $extra['order'] = $result['order'];
            }
            if (isset($result['next_rank'])) {
                $extra['next_rank'] = intval($result['next_rank']);
            }
            return array(
                'code' => empty($result['success']) ? -1 : 0,
                'message' => $result['msg'],
                'extra' => $extra,
            );
        }
        $result = PlayerConfigService::delete(admin_param_text('from', '', 50));
        $extra = $baseExtra;
        if (isset($result['next_rank'])) {
            $extra['next_rank'] = intval($result['next_rank']);
        }
        return array('code' => empty($result['success']) ? -1 : 0, 'message' => $result['msg'], 'extra' => $extra);
    }
}
