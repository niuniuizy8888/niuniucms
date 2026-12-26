<?php
namespace App\Service\Collection\Traits;

use App\Service\Collection\ApiSourceService;

/**
 * 远端资源站 HTTP/JSON 抓取与分类清单读取（从 ApiExecutionService 拆分）
 */
trait ApiRemoteFetchTrait
{
    /**
     * 取采集源全量总页数（h='' 不限窗口口径，rsyncStart 的分母）：
     * 按内容类型取页，拿不到 pagecount 时原样返回 lang('api_err') 字符串——
     * 调用方用 `$allPage != lang('api_err')` 区分成败，不是 int|false 语义。
     * @param string $encodeurl 采集源地址（core_decrypt 密文或明文 http(s)）
     * @return mixed 源站 pagecount（JSON 解出的 int/float/string 原样透传）或错误文案字符串
     */
    private static function apiPageCount($encodeurl, int $model = 0)
    {
        $apidate = $model === 1 ? self::fetchArtJson($encodeurl, '', '', '') : self::fetchVideoJson($encodeurl, '', '', '');
        if (!isset($apidate['page']['pagecount'])) {
            return lang('api_err');
        }
        return $apidate['page']['pagecount'];
    }


    /**
     * 视频通道取页：转发 fetchJson(..., ac='videolist')（MacCMS 协议）。
     * @param string $encodeurl 采集源地址（密文或明文 http(s)）
     * @param string $t 源站时间参数（urlencode 透传）
     * @param int|string $pg 页码
     * @param string $h 小时窗口（''=全量）
     * @return array 结构同 fetchJson（成功含 page/data；失败 code=1002）
     */
    public static function fetchVideoJson($encodeurl, $t, $pg, $h): array
    {
        return self::fetchJson($encodeurl, $t, $pg, $h, 'videolist');
    }

    /**
     * 图文通道取页：转发 fetchJson(..., ac='detail')（MacCMS 协议）。
     * @param string $encodeurl 采集源地址（密文或明文 http(s)）
     * @param string $t 源站时间参数（urlencode 透传）
     * @param int|string $pg 页码
     * @param string $h 小时窗口（''=全量）
     * @return array 结构同 fetchJson
     */
    public static function fetchArtJson($encodeurl, $t, $pg, $h): array
    {
        return self::fetchJson($encodeurl, $t, $pg, $h, 'detail');
    }

    /**
     * MacCMS 协议底层取页：core_decrypt($encodeurl) 解出基址，解不出但原值本身是 http(s)
     * 明文时直通（新商店下发明文 URL，见体内注释）；GET `?ac=$ac&t=&pg=&h=&ids=&wd=`。
     * 响应非 JSON → array(code=1002, msg 含 url+响应前 150 字摘要)——失败也是数组，
     * 调用方统一以 isset(page.pagecount) 判成败。
     * 成功归一为 {code:1, msg, page:{page,pagecount,pagesize,recordcount,url}, type:[], data:[行]}；
     * ac=videolist 且行带 dl（下载源分组对象）时展开成 vod_play_from/url/server/note
     * （'$$$' 分隔，server 填 'no'、note 留空）。
     * @param string $encodeurl 采集源地址（core_decrypt 密文或明文 http(s)）
     * @param string $t 源站时间参数（urlencode）
     * @param int|string $pg 页码（urlencode）
     * @param string $h 小时窗口（urlencode，''=全量）
     * @param string $ac 协议动作 videolist|detail
     * @return array 归一结构（键 data/page/code/msg）
     */
    private static function fetchJson($encodeurl, $t, $pg, $h, $ac): array
    {
        // 旧密文地址解密后不得出现在报错和日志里，否则提交密文看报错就等于拿到明文
        $wasEncrypted = !preg_match('#^https?://#i', trim((string)$encodeurl));
        $decodeurl = core_decrypt($encodeurl);
        // 新商店对接：商店下发的是**明文** URL（不加密），core_decrypt 解不出即返回空串，
        // 旧实现据此把整条链判死（症状：后台「今日/本周/全部采集」报 `JSON格式错误, url: ?ac=…`——
        // base URL 为空）。仅当原值本身就是 http(s) 时才直通；出站仍全程过 outbound_url_safe。
        if ('' === $decodeurl && preg_match('#^https?://#i', (string)$encodeurl)) {
            $decodeurl = (string)$encodeurl;
        }
        $params = ['ac'=>$ac, 'pg'=>$pg, 'h'=>$h];
        if ($t !== '' && $t !== null) $params['t'] = $t;
        $url = ApiSourceService::withQuery((string)$decodeurl, $params, ['t'=>'','ids'=>'','wd'=>'']);
        $safeLogUrl = $wasEncrypted ? '[redacted-legacy-url]' : \App\Service\System\LoggerService::redactUrl((string)$url);
        $html = https_request($url, '', '', 30, 0, 8 * 1048576); // 传输中 8MB 上限（审查修复：采集页整包入内存面）
        // 部分源站的响应带 UTF-8 BOM，直接解码会整页失败
        $json = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', (string)$html), true);
        if (!is_array($json) || !isset($json['page'], $json['pagecount'], $json['limit'], $json['total'], $json['list'])
            || !is_array($json['list']) || !is_numeric($json['pagecount']) || (int)$json['pagecount'] < 0) {
            // 源不可达 / 被出站闸拦截（https_request 返回 FALSE）/ 非 JSON：留错误日志（URL 已剥离 userinfo 与敏感 query），不再静默
            xn_log('collect fetch failed: ' . (FALSE === $html ? 'request blocked or unreachable' : 'invalid json') . ', url: ' . $safeLogUrl, 'error');
            return array('code' => 1002, 'msg' => 'JSON格式错误' . ', url: ' . $safeLogUrl . ', response: ' . mb_substr((string)$html, 0, 150));
        }
        $array_page = array();
        $array_page['page'] = $json['page'];
        $array_page['pagecount'] = $json['pagecount'];
        $array_page['pagesize'] = $json['limit'];
        $array_page['recordcount'] = $json['total'];
        $array_page['url'] = $url;
        $array_data = self::normalizeSourceRows($json['list'], $ac);
        if (count($array_data) < count($json['list'])) {
            xn_log('collect: dropped ' . (count($json['list']) - count($array_data)) . ' malformed item(s), url: ' . $safeLogUrl, 'error');
        }
        return array('code' => 1, 'msg' => $ac === 'videolist' ? 'json' : 'ok', 'page' => $array_page, 'type' => array(), 'data' => $array_data);
    }

    /**
     * 源站条目整形：第三方数据不可信，一条坏数据（null、字符串、字段为数组）不得让整页采集中断。
     * 非对象条目丢弃，字段统一成标量，缺失的分类名与名称补空串；videolist 的 dl 分组展开为播放字段。
     * @param array $list 源站返回的 list
     * @param string $ac 协议动作 videolist|detail
     * @return array 从 0 连续编号的条目
     */
    public static function normalizeSourceRows(array $list, string $ac): array
    {
        $defaults = $ac === 'videolist' ? self::videoRowDefaults() : array('type_name' => '', 'art_name' => '');
        $rows = array();
        foreach ($list as $v) {
            if (!is_array($v)) continue;
            $dl = $v['dl'] ?? null;
            unset($v['dl']);
            $v = self::flattenSourceRow($v) + $defaults;
            $sources = $urls = array();
            foreach ($ac === 'videolist' && is_array($dl) ? $dl : array() as $source => $group) {
                if (!is_string($group)) continue;
                // `$$$` 是线路分隔符，线路名和地址里都不能有，否则后面的线路会整体错位；
                // 先剥掉引号等字符再处理，免得入库时剥掉它们又拼出新的分隔符
                $source = str_replace('$', '', xn_url_strip((string)$source));
                $group = (string)preg_replace('/\${3,}/', '#', xn_url_strip($group));
                if ($source === '' || $group === '') continue;
                $sources[] = $source;
                $urls[] = $group;
            }
            // dl 里没有可用地址时保留条目自带的 vod_play_*，不能用空结果覆盖
            if ($sources) {
                $v['vod_play_from'] = implode('$$$', $sources);
                $v['vod_play_url'] = self::joinPlayUrlGroups($urls);
                $v['vod_play_server'] = implode('$$$', array_fill(0, count($sources), 'no'));
                $v['vod_play_note'] = implode('$$$', array_fill(0, count($sources), ''));
            }
            $rows[] = $v;
        }
        return $rows;
    }

    /** 字段统一成标量：null 视为空，布尔转 1/空，简单列表用逗号连接，更深的结构丢弃。 */
    private static function flattenSourceRow(array $row): array
    {
        foreach ($row as $field => $value) {
            if (is_array($value)) {
                $plain = array_filter($value, 'is_scalar');
                $row[$field] = count($plain) === count($value) ? implode(',', $plain) : '';
            } elseif ($value === null || is_bool($value)) {
                $row[$field] = $value ? '1' : '';
            }
        }
        return $row;
    }

    /** 视频条目会读取的全部源站字段，缺省为空串。 */
    private static function videoRowDefaults(): array
    {
        return array_fill_keys(explode(',', 'type_name,vod_id,vod_name,vod_en,vod_sub,vod_letter,vod_status,vod_hits,vod_total,vod_serial,vod_actor,vod_director,vod_writer,vod_blurb,vod_remarks,vod_area,vod_lang,vod_year,vod_douban_id,vod_douban_score,vod_content,vod_pic,vod_play_from,vod_play_url,vod_play_server,vod_play_note'), '');
    }

    /**
     * HTTP GET 拉取（原 core.php get_url 下沉）
     * @param string $encurl 目标 URL（历史为 core_decrypt 密文；亦接受明文 http(s)）
     * @return string 响应内容，失败返回空串
     */
    public static function httpGet(string $encurl): string
    {
        $url = core_decrypt($encurl);
        // 新商店对接：商店 `cloudPayload()['list'][*]['api']` 是**明文** URL，
        // 而本函数原先只认密文 ⇒ 明文一律解出空串 ⇒ 后台「自动绑定」拿不到源分类、
        // 却仍把 kv('bind') 写成空数组并报成功（绑定被静默清空）。明文直通不放松出站闸：
        // 下面 outbound_url_safe() + outbound_curl_exec() 逐跳复查照旧全跑。
        if ('' === $url && preg_match('#^https?://#i', $encurl)) {
            $url = $encurl;
        }
        if (!$url) return '';
        $res = https_request($url, '', '', 10, 0, 8 * 1048576);
        return $res === false ? '' : $res;
    }

    /**
     * 取采集源**分类列表**（`class`）——新商店对接修复（原先 4 处各自为政）。
     *
     * 真凶是「明文被 `core_decrypt` 判死」（见 httpGet 注释），本方法只是把取 class 的口径收成一处，
     * 并加一条防御性次级请求：先按原 URL 取一次；**若拿不到 class 且 URL 上还没有 `ac=` 参数**，
     * 补 `ac=list` 再取一次。
     *
     * 关于 `ac=list`（口径已实测纠偏，勿再照抄旧说法）：本站测试源 `example.com/.../vod/`
     * **裸 URL 本身就返回 `class`×60**（`ac=videolist` 那种才不带 class）；补 `ac=list` 只是为
     * 「根路径不返回 class」的其它 MacCMS 源留的兜底，属无害冗余，不是本站故障原因。
     *
     * 两次都拿不到返回空数组——调用方据此 fail-closed（不得把空结果写库/缓存/清空既有绑定）。
     *
     * @param string $api 采集源 api 地址（明文或历史密文均可）
     * @return array class 数组（失败为空数组）
     */
    public static function fetchSourceClassList(string $api): array
    {
        $api = trim($api);
        if ('' === $api) return array();
        $cands = array($api);
        if (!preg_match('#[?&]ac=#i', $api)) {
            $cands[] = $api . (false === strpos($api, '?') ? '?' : '&') . 'ac=list';
        }
        foreach ($cands as $u) {
            $raw = self::httpGet($u);
            if ('' === trim((string)$raw)) continue;
            $arr = is_array($raw) ? $raw : xn_json_decode($raw);
            if (is_array($arr) && !empty($arr['class']) && is_array($arr['class'])) {
                // 分类名会被当作数组键使用，不是文本的坏条目在这里就去掉
                $rows = array_values(array_filter($arr['class'], static fn($row) => is_array($row) && is_scalar($row['type_name'] ?? null)));
                if ($rows) return $rows;
            }
        }
        xn_log('collect class list failed: ' . \App\Service\System\LoggerService::redactUrl($api), 'error');
        return array();
    }

    /**
     * 新目录与升级前的 api_cls_<code> 隔离，旧缓存仅作为绑定来源的历史依据。
     *
     * **空结果不写缓存**：分类取空多为网络/契约问题（可自愈），旧实现把空数组也 `cache_set` 1 小时，
     * 一次失败即把后续 1 小时全部毒化成「源无分类」。命中空缓存视为未命中。
     *
     * @param string $code 采集源编码
     * @param string $api  采集源 api 地址（非空时优先；为空则回退 conf['api'][$code]['api']）
     * @return array
     */
    public static function sourceClassList(string $code, string $api = ''): array
    {
        $cacheKey = 'api_cls_v2:' . $code;
        $cached = cache_get($cacheKey);
        if (is_array($cached) && !empty($cached)) return $cached;

        // 已保存的源以配置为准；未保存（向导首次绑定）才用传入地址，且同样过协议闸
        $conf = _SERVER('conf');
        $stored = isset($conf['api'][$code]['api']) ? (string)$conf['api'][$code]['api'] : '';
        $api = '' !== $stored ? $stored : trim($api);
        if ('' === ApiSourceService::resolveUrl($api)) return array();
        $cls = self::fetchSourceClassList($api);
        if (!empty($cls)) cache_set($cacheKey, $cls, 3600);
        return $cls;
    }
}
