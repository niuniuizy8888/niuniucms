<?php
namespace App\Service\Front;

/**
 * 前台广告：按页面位置取有效期内的广告，供模板变量 $adlist 使用。
 */
class AdService
{
    /**
     * @param string $area 页面位置，取值见 AdManageService::AREA_OPTIONS；「全站」广告每个页面都会带上
     * @return array 每项含 id、name、url、img_url、area；name 等为原文，模板输出须转义（{h:$ad.name}）
     */
    public static function forArea(string $area): array
    {
        $now = time();
        $out = array();
        foreach (self::live($now) as $row) {
            if ('all' !== $row['area'] && $area !== $row['area']) continue;
            $ad = self::present($row);
            if (null === $ad) continue;
            $end = intval($row['end_time']);
            // 整页缓存不能活过广告的结束时间
            if ($end > 0) $GLOBALS['page_cache_ttl_cap'] = min($GLOBALS['page_cache_ttl_cap'] ?? PHP_INT_MAX, $end - $now);
            $out[] = $ad;
        }
        return $out;
    }

    /** 前台正在展示的广告条数（未过期且内容完整，不分位置），后台广告页用。 */
    public static function liveCount(): int
    {
        return count(array_filter(self::live(time()), static fn(array $row): bool => null !== self::present($row)));
    }

    /**
     * 把一行广告数据整理成前台输出的样子。没有图片时必须同时有链接和名称，否则页面上只剩一个空框，返回 null 表示不展示。
     * 后台的保存校验和状态标记也用这里判断，不会出现后台显示「展示中」而前台没有的情况。
     * @param array $row 至少含 name、url、img_url
     * @return array|null 含 id、name、url、img_url、area
     */
    public static function present(array $row): ?array
    {
        // 输出前再核对一次地址：旧库或被改写的缓存里可能有 javascript: 之类的链接，模板的 {h:} 拦不住协议
        $url = (string)($row['url'] ?? '');
        preg_match('#^https?://#i', $url) or $url = '';
        $img = (string)($row['img_url'] ?? '');
        // 非 http(s) 的都是站内路径：去掉开头多余的斜杠和反斜杠，`//host/x.png`、`/\\host/x.png` 不能被浏览器当成外站地址
        // 带其他协议头的（javascript:、data: 等）直接丢掉，免得拼成站内路径后每次打开页面都多一条 404 请求
        if ('' !== $img && !preg_match('#^https?://#i', $img)) {
            $img = preg_match('#^[a-z][a-z0-9+.\-]*:#i', $img) ? '' : '/' . ltrim($img, '/\\');
        }
        $name = (string)($row['name'] ?? '');
        if ('' === $img && ('' === $url || '' === trim($name))) return null;
        return array('id' => intval($row['id'] ?? 0), 'name' => $name, 'url' => $url, 'img_url' => $img, 'area' => (string)($row['area'] ?? ''));
    }

    /** active() 里此刻仍未过期的行：列表最多缓存 10 分钟，期间可能有广告到期。 */
    private static function live(int $now): array
    {
        return array_filter(self::active($now), static function (array $row) use ($now): bool {
            $end = intval($row['end_time']);
            return 0 === $end || $end > $now;
        });
    }

    /** 未过期且有图片或链接的广告；键带内容版本，后台改动后 page_cache_bump() 即失效。 */
    private static function active(int $now): array
    {
        $key = 'front_ads_' . page_cache_version();
        $rows = cache_get($key);
        if (is_array($rows)) return $rows;
        $rows = array();
        $failed = false;
        // 老站可能没有广告表；读不到广告不应影响页面
        try {
            foreach (array(array('=', 0), array('>', $now)) as $end) {
                $found = \App\Repository\RepositoryFactory::table('ad', 'id')->builder()
                    ->select(array('id', 'name', 'url', 'img_url', 'area', 'end_time'))
                    ->where('end_time', $end[0], $end[1])->orderBy('id', 'DESC')->limit(200)->get();
                if (!is_array($found)) $failed = true;
                $rows = array_merge($rows, $found ?: array());
            }
        } catch (\Throwable $e) {
            $failed = true;
            xn_log('front ads read failed: ' . $e->getMessage(), 'error');
        }
        $rows = array_values(array_filter($rows, static fn($r) => '' !== $r['url'] || '' !== $r['img_url']));
        usort($rows, static fn($a, $b) => $b['id'] <=> $a['id']);
        // 读取失败只缓存 30 秒：数据库抖一下不能让广告消失 10 分钟，没有广告表的老站也不必每个请求都查
        cache_set($key, $rows, $failed ? 30 : 600);
        return $rows;
    }
}
