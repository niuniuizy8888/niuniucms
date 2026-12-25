<?php
namespace App\Service\Admin\Traits;

use App\Service\Admin\ConfigRuntimeService;
use App\Service\Collection\VideoMatchRuleService;

/**
 * 站点设置（websitePage/saveWebsite）（从 SetManageService 拆分，Trait 组合）
 */
trait SetManageWebsiteTrait
{
    /**
     * 后台「站点设置」GET 视图数据：逐键 form_text/radio/textarea 生成控件 HTML
     * （sitename/logo/pagesize…/tpl_mode，键名与 saveWebsite 白名单一一对应），
     * 附 admin_set 场景 safe_token。调用方 core/admin/route/set.php（extract + set.html）。
     * @param array $conf 站点当前配置（控件预填值来源）
     * @param array $config 含 setting 层的完整配置（array_value($config,'setting') 取模板模式等）
     * @param int $uid 管理员 UID（token 场景指纹绑定）
     * @return array {header, setting, input: 控件 HTML 集, safe_token}
     */
    public static function websitePage(array $conf, array $config, int $uid): array
    {
        $setting = array_value($config, 'setting');
        $tplModeArr = array('0' => lang('mode_0'), '1' => lang('mode_1'), '2' => lang('mode_2'));

        // 升级前存在运行时配置里的旧统计代码：只做只读提示，由超管核对后手动粘贴。
        // 不预填进输入框（改别的设置时会被一并提交落盘），也不读缓存（缓存可被改写），直接读数据库。
        $legacyAgg = '';
        if (1 === intval($GLOBALS['gid'] ?? 0) && '' === (string)($conf['agg'] ?? '')) {
            $legacyRow = \App\Repository\RepositoryFactory::table('kv', 'k')->findOne(array('k' => config_runtime_cache_key()));
            $legacyConf = is_array($legacyRow) ? xn_json_decode((string)($legacyRow['v'] ?? '')) : NULL;
            if (is_array($legacyConf) && is_string($legacyConf['agg'] ?? NULL)) $legacyAgg = trim($legacyConf['agg']);
        }

        $rawTrusted = $conf['cdn_trusted_ips'] ?? array();
        $trustedText = is_array($rawTrusted) ? implode(', ', $rawTrusted) : (string)$rawTrusted;

        return array(
            'header' => array(
                'title' => lang('set_web'),
            ),
            'setting' => $setting,
            'video_match_rule' => VideoMatchRuleService::settings($conf),
            'video_match_fields' => VideoMatchRuleService::FIELDS,
            'input' => array(
                'sitename' => form_text('sitename', self::decodeStoredText($conf['sitename'])),
                'logo' => form_text('logo', $conf['logo']),
                'pagesize' => form_text('pagesize', $conf['pagesize']),
                'listsize' => form_text('listsize', $conf['listsize']),
                'linksize' => form_text('linksize', $conf['linksize']),
                'tagsize' => form_text('tagsize', $conf['tagsize']),
                'tag_num' => form_text('tag_num', $conf['tag_num'] ?? 5),
                'cdn_on' => form_radio('cdn_on', array('1' => '开', '0' => '关'), array_value($conf, 'cdn_on', 0)),
                'admin_bind_ip' => form_radio('admin_bind_ip', array('0' => '关闭（推荐）', '1' => '同网段', '2' => '严格单IP'), intval(array_value($conf, 'admin_bind_ip', 0))),
                'cdn_trusted_ips' => form_text('cdn_trusted_ips', $trustedText, '', '留空默认内置 Cloudflare 官方网段与本机反代；自定义可填 IP 或 CIDR（逗号分隔）'),
                'api_on' => form_radio('api_on', array('1' => '开', '0' => '关'), array_value($conf, 'api_on', 0)),
                'search_on' => form_radio('search_on', array('1' => '开', '0' => '关'), array_value($conf, 'search_on', 1)),
                'sitemap_tag' => form_radio('sitemap_tag', array('1' => '开', '0' => '关'), array_value($conf, 'sitemap_tag', 0)),
                'sitemap_play' => form_radio('sitemap_play', array('1' => '开', '0' => '关'), array_value($conf, 'sitemap_play', 0)),
                'sitemap_num' => form_text('sitemap_num', $conf['sitemap_num']),
                'down_pic' => form_radio_yes_no('down_pic', $conf['down_pic']),
                'area' => form_text('area', self::decodeStoredText($conf['area'])),
                'lang' => form_text('lang', self::decodeStoredText($conf['lang'])),
                'year' => form_text('year', self::decodeStoredText($conf['year'])),
                'agg' => 1 === intval($GLOBALS['gid'] ?? 0) ? form_textarea('agg', $conf['agg'], '', '100%', 100) : '',
                'agg_legacy' => htmlspecialchars($legacyAgg, ENT_QUOTES, 'UTF-8'),
                'tg' => form_text('tg', $conf['tg']),
                'email' => form_text('email', $conf['email']),
                'tpl_mode' => form_radio('tpl_mode', $tplModeArr, array_value($setting, 'tpl_mode', 0)),
            ),
            'safe_token' => bull_token_set($uid, 'admin_set'),
        );
    }

    /**
     * 入库已 htmlspecialchars 的文本（sitename/area/lang/year）回显前还原原文，
     * 交给 form_text 统一转义一次——否则每「打开→保存」一轮就多一层 &amp;。
     * @param mixed $v 配置存储值
     * @return string 原文
     */
    private static function decodeStoredText($v): string
    {
        return html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8');
    }

    /**
     * 后台「站点设置」POST 保存：先 verifyToken($uid,'admin_set') CSRF 闸（fail-closed），
     * 逐键 admin_param_int（区间钳制）/admin_param_text（长度上限）白名单取参——
     * 只认这份键清单，外部多传键进不了落库面；转发
     * ConfigRuntimeService::saveWebsiteSettings（出口侧转义在那里做，红线 §二.4；
     * 写 KV 运行时层，不物理改写 config.php）。
     * @param array $config 完整配置（作 saveWebsiteSettings 的合并底）
     * @param int $uid 管理员 UID
     * @return array {code, message} 供 message() 输出
     */
    public static function saveWebsite(array $config, int $uid, ?int $gid = null): array
    {
        self::verifyToken($uid, 'admin_set');
        $isSuperAdmin = (1 === ($gid !== null ? intval($gid) : intval($GLOBALS['gid'] ?? 0)));
        if (!$isSuperAdmin && (isset($_POST['cdn_on']) || isset($_POST['admin_bind_ip']) || isset($_POST['cdn_trusted_ips']))) {
            return array('code' => 1, 'message' => '仅超级管理员可以修改 CDN 代理及后台 IP 绑定设置');
        }
        // ⚠ 列表型字段（地区/年份/语言）**不能走 admin_param_text 的字节截断**（真机血案）：
        //   旧实现上限 area=100 / lang=50 / year=20 **字节**，而逗号列表远超此值 ⇒ 保存时被静默切断，
        //   实测 area 截到「英」（"英国"被切一半）、year 只留 4 项且尾随逗号、lang 整组为空
        //   ⇒ 前台 lists/types 页的筛选行出现**空白项**、语言整组空。这里改为三步：
        //   ① 无截断读入（admin_param_text 第三参 0 = 不限长，见该函数 `$max and substr(...)`）；
        //   ② 归一（中文逗号/顿号/竖线/分号/空白 → 英文逗号，逐项去空白、去空项、去重保序）；
        //   ③ 超出上限**明确报错**，绝不静默截断（静默截断正是本缺陷的成因）。
        $listMax = array('area' => 500, 'lang' => 300, 'year' => 500);
        $listLabel = array('area' => '地区', 'lang' => '语言', 'year' => '年份');
        $normalized = array();
        foreach ($listMax as $k => $maxBytes) {
            $normalized[$k] = self::normalizeListField(admin_param_text($k, '', 0));
            if (strlen($normalized[$k]) > $maxBytes) {
                return array('code' => -1, 'message' => sprintf(
                    '%s 取值过长（%d 字节，上限 %d 字节）：请精简后再保存。'
                    . '（旧实现在此处直接截断，会导致前台筛选行出现空白项/整组丢失）',
                    $listLabel[$k], strlen($normalized[$k]), $maxBytes
                ));
            }
        }
        $payload = array(
            'sitename' => admin_param_text('sitename', '', 100),
            'pagesize' => admin_param_int('pagesize', 20, 1, 200),
            'listsize' => admin_param_int('listsize', max(1, intval(_SERVER('conf')['listsize'] ?? 10000)), 1, 100000), // 最多可翻页数，出厂 10000
            'linksize' => admin_param_int('linksize', 20, 1, 200),
            'tagsize' => admin_param_int('tagsize', 20, 1, 200),
            'tag_num' => admin_param_int('tag_num', 20, 1, 200),
            'api_on' => admin_param_int('api_on', 0, 0, 1),
            'search_on' => admin_param_int('search_on', 0, 0, 1),
            'sitemap_tag' => admin_param_int('sitemap_tag', 0, 0, 1),
            'sitemap_play' => admin_param_int('sitemap_play', 0, 0, 1),
            'sitemap_num' => admin_param_int('sitemap_num', 100, 0, 100000),
            'down_pic' => admin_param_int('down_pic', 0, 0, 1),
            'area' => $normalized['area'],
            'lang' => $normalized['lang'],
            'year' => $normalized['year'],
            'tg' => admin_param_text('tg', '', 500),
            'email' => admin_param_text('email', '', 100),
            'tpl_mode' => admin_param_int('tpl_mode', 0, 0, 2),
        );
        // 统计代码会原样输出到每个前台页面（等同可执行脚本），只认超级管理员提交的值
        if ($isSuperAdmin && isset($_POST['agg'])) {
            $agg = trim(str_replace("\0", '', (string)param('agg', '', FALSE)));
            if (mb_strlen($agg, 'UTF-8') > 5000) {
                return array('code' => -1, 'message' => '统计代码过长，最多 5000 个字符');
            }
            $payload['agg'] = $agg;
        }
        if (isset($_POST['logo'])) {
            $payload['logo'] = admin_param_text('logo', '', 255);
        }
        if (isset($_POST['website_mode'])) {
            $payload['website_mode'] = admin_param_int('website_mode', 0, 0, 1);
        }
        if ($isSuperAdmin && isset($_POST['cdn_on'])) {
            $payload['cdn_on'] = admin_param_int('cdn_on', 0, 0, 1);
        }
        if ($isSuperAdmin && isset($_POST['admin_bind_ip'])) {
            $payload['admin_bind_ip'] = admin_param_int('admin_bind_ip', 0, 0, 2);
        }
        if ($isSuperAdmin && isset($_POST['cdn_trusted_ips'])) {
            $rawCdnIps = trim(admin_param_text('cdn_trusted_ips', '', 4000));
            $parsedIps = array();
            if ($rawCdnIps !== '') {
                foreach (preg_split('/[\s,;，；]+/u', $rawCdnIps, -1, PREG_SPLIT_NO_EMPTY) as $item) {
                    $item = trim($item);
                    if ($item === '') continue;
                    $lk = strtolower($item);
                    if ($lk === 'cloudflare' || $lk === 'loopback') {
                        $parsedIps[] = $lk;
                        continue;
                    }
                    if (str_contains($item, '/')) {
                        list($net, $bitsRaw) = explode('/', $item, 2);
                        $bin = @inet_pton(trim($net));
                        $maxBits = $bin === false ? 0 : strlen($bin) * 8;
                        $minBits = ($maxBits === 32) ? 8 : 16;
                        if ($bin === false || !ctype_digit(trim($bitsRaw)) || intval($bitsRaw) > $maxBits) {
                            return array('code' => -1, 'message' => 'CDN 受信回源网段格式无效：' . htmlspecialchars($item, ENT_QUOTES, 'UTF-8'));
                        }
                        if (intval($bitsRaw) < $minBits) {
                            return array('code' => -1, 'message' => 'CDN 受信回源网段范围过宽（前缀须至少 /' . $minBits . '）：' . htmlspecialchars($item, ENT_QUOTES, 'UTF-8'));
                        }
                        $parsedIps[] = trim($net) . '/' . intval($bitsRaw);
                    } else {
                        if (false === filter_var($item, FILTER_VALIDATE_IP)) {
                            return array('code' => -1, 'message' => 'CDN 受信回源 IP 格式无效：' . htmlspecialchars($item, ENT_QUOTES, 'UTF-8'));
                        }
                        $parsedIps[] = $item;
                    }
                }
            }
            $payload['cdn_trusted_ips'] = array_values(array_unique($parsedIps));
        }
        // 兼容旧表单：未提交规则时保留原值；自定义条件全不选表示只按片名。
        if (isset($_POST['collection_match_mode'])) {
            // 原始类型交给严格白名单校验，防止参数强转把无效数组或字符串变成有效规则。
            $payload['collection_match_mode'] = $_POST['collection_match_mode'];
            $payload['collection_match_fields'] = $_POST['collection_match_fields'] ?? array();
        }
        $result = ConfigRuntimeService::saveWebsiteSettings($payload, $config);
        return array('code' => $result['success'] ? 0 : -1, 'message' => $result['msg']);
    }

    /**
     * 逗号列表字段归一（地区/年份/语言等）：中文逗号、顿号、竖线、分号与空白统一成英文逗号，
     * 逐项去空白、**去空项**、去重（保持原顺序）。
     * 去空项是硬要求：前台筛选行是按项渲染的，尾随逗号会产生一个**空白 pill**（实测 symptom）。
     * ⚠ 不做长度截断——长度上限由调用方校验并明确报错（静默截断＝本缺陷成因）。
     * @param string $v 原始输入
     * @return string 归一后的 `a,b,c` 形态（可能为空串）
     */
    private static function normalizeListField(string $v): string
    {
        $v = str_replace(array('，', '、', '｜', '|', '；', ';'), ',', $v);
        $v = preg_replace('/\s+/u', '', $v);
        $out = array();
        foreach (explode(',', (string)$v) as $item) {
            $item = trim($item);
            if ('' === $item || in_array($item, $out, TRUE)) continue;
            $out[] = $item;
        }
        return implode(',', $out);
    }
}
