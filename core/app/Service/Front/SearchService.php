<?php
namespace App\Service\Front;

class SearchService
{
    /** 搜索关键词最大字符长度（防超长关键词触发全表 LIKE 慢查询 DoS） */
    public const MAX_KEYWORD_LENGTH = 64;

    public static function hotPayload(array $conf): array
    {
        return \App\Service\Content\KeywordService::hotPayload($conf);
    }

    /** @var int 路径/查询串解析出的搜索页码（resolveKeyword 写入） */
    protected static $pathPage = 1;
    /** @var string 路径末段被当作页码时的原文，前导零照留（供「关键词本身以 -数字 结尾」回退判定） */
    protected static $pathPageSeg = '';

    /** 路径末段是否被解析为页码 @return string 该段原文；未解析为页码时为空串 */
    public static function pathPageSegment(): string
    {
        return self::$pathPageSeg;
    }

    /** 搜索页码：须在 resolveKeyword() 之后调用 @return int */
    public static function resolvePage(): int
    {
        return self::$pathPage;
    }

    /**
     * 解析搜索关键词（原始读取 → 单次 URL 解码 → 末尾统一单层转义，防双层编码 XSS）。
     */
    public static function resolveKeyword(): string
    {
        $keyword = param('keyword', '', FALSE);
        self::$pathPage = max(1, intval(param('page', 1)));
        self::$pathPageSeg = '';
        if ($keyword == '' || $keyword === null) {
            // 路径形态 search-<关键词>[-<页码>]：关键词可含「-」，路由已按「-」拆段，这里重新拼回；
            // 段数 ≥2 且末段为纯数字时视为页码
            $segs = array();
            for ($i = 1; $i < 64; $i++) {
                $_seg = param($i, '', FALSE); // 路由段（框架统一入口，原始值，后续统一解码/转义）
                if (!is_string($_seg) || '' === $_seg) break;
                $segs[] = str_replace('.html', '', $_seg);
            }
            if (count($segs) >= 2 && ctype_digit((string)end($segs))) {
                // 先留原文再取整：EVA-01 的「01」、2046-0 的「0」取整后就拼不回原来的关键词了
                self::$pathPageSeg = substr((string)array_pop($segs), 0, self::MAX_KEYWORD_LENGTH);
                self::$pathPage = max(1, intval(self::$pathPageSeg));
            }
            $keyword = implode('-', $segs);
        }
        $keyword = (string)$keyword;
        // URL 段解码：rewrite=0 时路由段取自 REQUEST_URI path（xn_url_parse 不解码），
        // 中文关键词到达此处为 %E6%80%92... 形态（与 TypeService 同批修复）
        if ($keyword !== '' && false !== strpos($keyword, '%')) {
            $decoded = rawurldecode($keyword);
            if ($decoded !== $keyword) {
                $keyword = $decoded;
            } else {
                $keyword = xn_urldecode($keyword);
            }
        }
        $keyword = trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $keyword));
        if ($keyword !== '') {
            $keyword = function_exists('mb_substr')
                ? mb_substr($keyword, 0, self::MAX_KEYWORD_LENGTH, 'UTF-8')
                : substr($keyword, 0, self::MAX_KEYWORD_LENGTH);
        }
        return htmlspecialchars($keyword, ENT_QUOTES, 'UTF-8');
    }

    /** 搜索结果页数据装配：转 Content\QueryService::searchVideos()（ES 优先、前导通配 LIKE 回退）后整形成模板需要的键集。keyword 与 keyword_decode 当前是同值双键（历史模板两键并存，勿擅自合并）；num 恒等于**过滤后返回条数**（≤60），不是全库命中总数；adlist 为搜索页与全站广告。⚠ $keyword 应是 resolveKeyword() 的转义出口，本方法不再转义也不做剥离。@param mixed $keyword 已转义的关键词 @param array $conf 站点配置（es_on 等） @return array {cid:int,keyword,keyword_decode,search_type:'like'|'mysql_fallback',videolist:array,adlist:array,num:int} */
    public static function build($keyword, $conf, $page = 1)
    {
        $keyword_decode = $keyword;
        $query = \App\Service\Content\QueryService::searchVideos($keyword, $conf);
        $videolist = array_value($query, 'videolist', array());
        $search_type = array_value($query, 'search_type', 'like');
        $num = intval(array_value($query, 'num', count($videolist)));
        // 结果分页（命中集本身有上限，这里在内存中按 conf.pagesize 切片）；链接形如 search-<关键词>-<页码>
        $pagesize = max(1, intval($conf['pagesize'] ?? 20));
        $maxPage = max(1, (int)ceil($num / $pagesize));
        $page = max(1, intval($page));
        $linkKeyword = html_entity_decode((string)$keyword, ENT_QUOTES, 'UTF-8');
        $page_url = url('search-' . rawurlencode($linkKeyword) . '-{page}', array());
        $redirect = '';
        if ('' !== (string)$keyword && $page > $maxPage) {
            // 有结果回末页；没有结果回第 1 页，用不带页码段的写法（search-<词>-1 的「1」会被再次当成关键词的一部分去试）
            $redirect = $num > 0 ? str_replace('{page}', (string)$maxPage, $page_url) : url('search', array('keyword' => $linkKeyword));
        }
        $page = min($page, $maxPage);
        $videolist = array_slice((array)$videolist, ($page - 1) * $pagesize, $pagesize);
        $index_page = '' === (string)$keyword ? '' : index_page($page_url, $num, $page, $pagesize);

        return array(
            'cid' => 0,
            'keyword' => $keyword,
            'keyword_decode' => $keyword_decode,
            'search_type' => $search_type,
            'videolist' => $videolist,
            'adlist' => AdService::forArea('search'),
            'num' => $num,
            'page' => $page,
            'pagesize' => $pagesize,
            'page_url' => $page_url,
            'index_page' => $index_page,
            'redirect' => $redirect,
        );
    }

    /** 记录热词（入参为 resolveKeyword() 已单层转义文本，内部不再二次转义） */
    public static function recordKeyword($keyword): void
    {
        \App\Service\Content\KeywordService::record($keyword);
    }
}
