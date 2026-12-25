<?php
namespace App\Service\Front;

/**
 * SEO 模板变量装配（原 core.php seo_apply/seo_replace_vars 下沉）
 */
class SeoService
{
    /**
     * 替换模板变量 {$key} 占位符
     */
    public static function replaceVars($template, $vars = [])
    {
        // 一次性替换：影片名、搜索词等内容里本身带的 {$xxx} 不会被当成占位符再替换一轮
        $map = array();
        foreach ($vars as $key => $val) {
            if (is_scalar($val) || null === $val) {
                $map['{$' . $key . '}'] = (string)$val;
            }
        }
        return $map ? strtr((string)$template, $map) : $template;
    }

    /**
     * 文章详情页 SEO 配置：早期默认值把关键词和描述填反了（关键词是正文摘要，描述是栏目页的套话）。
     * 两项都还是那套旧默认值时按新默认值输出；站长改过任意一项就原样使用。只改内存，不写配置文件。
     */
    public static function artConfig($tpl): array
    {
        $tpl = is_array($tpl) ? $tpl : array();
        $oldDes = '{$name}栏目收集整理最新好看的{$name}大全，提供{$name}排行榜前十推荐，{$name}，同时支持手机无广告在线浏览';
        if (($tpl['seo_key'] ?? '') === '{$des}' && ($tpl['seo_des'] ?? '') === $oldDes) {
            $tpl['seo_key'] = '{$name},{$cate_name},{$name}最新资讯,{$sitename}';
            $tpl['seo_des'] = '{$des}';
        }
        return $tpl;
    }

    /**
     * 应用 SEO 配置到请求级 $seo 全局状态（模板 {$seo.t/$seo.k/$seo.d} 与 API $api_json['seo'] 读取）
     * @param array $tpl_array SEO 配置段（seo_title/seo_key/seo_des）
     * @param array $vars 变量替换表
     * @param array $meta 页面级附加 SEO 元数据（canonical/og_image/og_url/robots/jsonld 等）
     */
    public static function apply($tpl_array, $vars = [], $meta = [])
    {
        global $seo;
        isset($seo) || $seo = array();
        $keys = ['seo_title' => 't', 'seo_key' => 'k', 'seo_des' => 'd'];
        foreach ($keys as $k => $h) {
            if (!empty($tpl_array[$k])) {
                $seo[$h] = self::replaceVars($tpl_array[$k], $vars);
            }
        }
        // 页面级 SEO 元数据（全部防覆写：未提供时保持既有值，模板 {$seo.xxx} 条件输出）
        foreach ($meta as $k => $v) {
            if ($v === '' || $v === null) {
                continue;
            }
            if (isset($seo[$k]) && $seo[$k] !== '') {
                continue;
            }
            $seo[$k] = $v;
        }
    }

    /**
     * 当前请求规范 URL（canonical 缺省值）
     * - 伪静态（rewrite>=2）：去 query（页面标识在 path 段）
     * - 动态（rewrite<2）：保留页面标识（.html 在 query 内）与分页参数，去掉其余查询参数
     */
    public static function currentUrl()
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
        if (empty($uri)) {
            $uri = '/';
        }
        $conf = _SERVER('conf');
        $rewrite = intval(is_array($conf) ? ($conf['url_rewrite_on'] ?? 0) : 0);
        if ($rewrite >= 2) {
            $uri = strtok($uri, '?');
            if ($uri === '' || $uri === '/') {
                $uri = '/';
            }
        } elseif (FALSE !== ($q = strpos($uri, '?'))) {
            // 只保留页面标识与分页等有效参数；统计参数不入缓存键，写进 canonical 会随整页缓存发给所有访客
            // 取值以 $_REQUEST（路由实际读到的参数，page_cache_uri_key 同源）为准，不照抄原始查询串：
            // 两边口径不一致时，访客可以把任意参数写进别人也会命中的那份整页缓存里
            $route = '';
            $routeSlots = 0;
            $params = array();
            $routeInQuery = preg_match('#(^|/|\.php)$#i', substr($uri, 0, $q));
            foreach (explode('&', substr($uri, $q + 1)) as $i => $part) {
                if (!preg_match('#^([^-&?=/]+)=(.*)$#s', $part, $m)) {
                    // 首段且不含等号才是页面标识（list-1.html）
                    if (0 === $i && $routeInQuery && '' !== $part && !str_contains($part, '=')) {
                        $route = explode('?', $part, 2)[0];
                        // 页面标识按 - 拆出的每一段各占一个位置（xn_url_parse 同款拆法）
                        // 入口脚本名（index.php）不占位置
                        $routeSlots = '.php' === substr($route, -4) ? 0 : count(explode('-', (string)preg_replace('/\.html$/i', '', $route)));
                    }
                    continue;
                }
                $k = $m[1];
                if (isset($params[$k]) || !isset($_REQUEST[$k]) || !is_scalar($_REQUEST[$k])) continue;
                if (preg_match('/^(0|[1-9]\d?)$/', $k)) {
                    // 位置参数（index.php?0=list&1=3 这种写法）：仅 0..63、无前导零；
                    // 已被页面标识占用的位置，路由读到的是页面标识里的值，查询串里的只是重复，不写进 canonical
                    if ((int)$k > 63 || (int)$k < $routeSlots || (string)$_REQUEST[$k] !== urldecode($m[2])) continue;
                    $params[$k] = $k . '=' . rawurlencode((string)$_REQUEST[$k]);
                } elseif (in_array($k, array('page', 'p', 'cid'), TRUE)) {
                    $params[$k] = $k . '=' . intval($_REQUEST[$k]);
                } elseif ('keyword' === $k) {
                    $params[$k] = $k . '=' . rawurlencode((string)$_REQUEST[$k]);
                }
            }
            // 与缓存键同样按参数名排序：同一页不因参数顺序不同而得到不同的 canonical
            ksort($params, SORT_STRING);
            $query = implode('&', array_merge('' === $route ? array() : array($route), array_values($params)));
            $uri = substr($uri, 0, $q) . ('' === $query ? '' : '?' . $query);
        }
        $base = rtrim(http_url_path(), '/');
        // 剥离引号/尖括号/控制字符与反斜杠（URL 本身不含这些字符），避免在裸输出模板逃逸属性，
        // 同时不在源头把 & 编码成 &amp; 以免 {h:$seo.url} 二次转义成 &amp;amp;。
        return (string)preg_replace('/[\x00-\x1F\x7F"\'`<>\\\\]/', '', $base . '/' . ltrim($uri, '/'));
    }

    /**
     * 基于实体规范相对 URL 拼装绝对 canonical URL，避免整页缓存把任意未入键查询串写进 canonical/JSON-LD。
     */
    public static function canonicalUrl(string $relUrl = ''): string
    {
        if ('' === trim($relUrl)) {
            return self::currentUrl();
        }
        $base = rtrim(http_url_path(), '/');
        if (preg_match('#^https?://#i', $relUrl)) {
            $url = $relUrl;
        } else {
            $rel = ltrim((string)preg_replace('#^(?:\./)+#', '', $relUrl), '/');
            $url = $base . '/' . $rel;
        }
        return (string)preg_replace('/[\x00-\x1F\x7F"\'`<>\\\\]/', '', $url);
    }
}
