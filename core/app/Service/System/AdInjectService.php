<?php
namespace App\Service\System;

/**
 * 广告位自动插入：主题的内容页没有输出 $adlist 时，编译时把广告片段放到正文开头。
 * 只影响编译产物，不改主题文件；放进去的是模板源文本，和页面其余部分一起过内容闸、一起编译。
 */
class AdInjectService
{
    /** 会带广告数据的 13 种内容页，允许定制 id 与设备前缀（如 12_m.list.html） */
    private const PAGE_RE = '/^(?:[0-9]+_)?(?:(?:m|pad)\.)?(?:index|list|category|type|tag|tag_list|search|page|art|art_list|art_category|video|player)\.html$/iD';

    /** 主题没有广告位时是否自动插入：没设置过算开启，只有明确存成 0 / false 才关闭。 */
    public static function enabled(): bool
    {
        $value = $GLOBALS['conf']['ad_auto_inject'] ?? null;
        if (null === $value && function_exists('setting_get')) {
            try {
                $value = setting_get('ad_auto_inject');
            } catch (\Throwable $e) {
                $value = null; // 读不到设置（离线自检、数据库故障）按默认值处理，不影响编译
            }
        }
        return !in_array($value, array(0, '0', false), true);
    }

    /** 开关是否由配置文件固定（固定后后台的设置不起作用）。 */
    public static function lockedByConfig(): bool
    {
        return isset($GLOBALS['conf']['ad_auto_inject']);
    }

    /** 是否为某个主题 html/ 根目录下的内容页。public/ 等子目录、内置会员中心（template/user）和 404 等页面都不算。 */
    public static function isContentPage(string $srcfile): bool
    {
        $root = realpath(TemplateService::templateRoot());
        $file = realpath($srcfile);
        if (false === $root || false === $file || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) return false;
        $parts = explode('/', strtr(substr($file, strlen($root) + 1), '\\', '/'));
        return 3 === count($parts) && 'user' !== $parts[0] && 'html' === $parts[1] && 1 === preg_match(self::PAGE_RE, $parts[2]);
    }

    /**
     * 判断一个页面怎样接入广告，并给出插好广告片段的正文，是否采用由编译器决定。
     * @param string $s 展开 {inc:} 与 <template include> 之后的模板正文
     * @param string $srcfile 模板源文件路径
     * @param array $deps 编译依赖（路径 => "mtime|字节数"），查找过的片段文件会加进去，改动后页面自动重编
     * @return array{0:string,1:string} [接入方式, 正文]。native 主题自己输出了 $adlist；auto 可自动插入；none 没有合适的位置；空串 不是内容页。
     *                                  除 auto 外正文都原样返回
     */
    public static function inject(string $s, string $srcfile, array &$deps): array
    {
        if (!self::isContentPage($srcfile)) return array('', $s);
        if (preg_match('/\$adlist\b/', $s)) return array('native', $s);
        $at = self::anchor($s);
        $ad = $at < 0 ? '' : self::fragment($srcfile, $deps);
        return '' === $ad ? array('none', $s) : array('auto', substr($s, 0, $at) . $ad . substr($s, $at));
    }

    /**
     * 插入位置：首个顶层 <main> 开标签之后；没有时取首个顶层 </header> 之后；都没有返回 -1，不往 <body> 后面插。
     * 顶层指不在 {if:}/{loop:}/{block:} 里：放在那些块里可能整块不输出，也可能重复输出多次。
     */
    public static function anchor(string $s): int
    {
        $html = self::maskInert($s);
        preg_match_all('#\{(?:if|loop|block):|\{/(?:if|loop|block)\}#', $html, $m, PREG_OFFSET_CAPTURE);
        $controls = $m[0];
        foreach (array('#<main(?![\w:.-])#i' => true, '#</header\s*>#i' => false) as $re => $isOpenTag) {
            preg_match_all($re, $html, $m, PREG_OFFSET_CAPTURE);
            $depth = 0;
            $next = 0;
            foreach ($m[0] as list($tag, $at)) {
                for (; isset($controls[$next]) && $controls[$next][1] < $at; $next++) {
                    $depth = '/' === $controls[$next][0][1] ? max(0, $depth - 1) : $depth + 1;
                }
                if ($depth > 0) continue;
                $end = $at + strlen($tag);
                $isOpenTag and $end = self::openTagEnd($s, $end);
                if ($end > 0) return $end;
            }
        }
        return -1;
    }

    /**
     * 当前主题各内容页的广告位情况，后台广告页用。结果取自编译时的记录，和前台实际效果一致；没编译过的页面在这里先编译。
     * @param string $theme 主题目录名，空串为当前主题
     * @return array{native:int,auto:int,none:string[]} 主题自带广告位的页数、可自动插入的页数、没有合适位置的文件名。出错时为已统计到的部分
     */
    public static function themeStatus(string $theme = ''): array
    {
        $status = array('native' => 0, 'auto' => 0, 'none' => array());
        try {
            $theme = '' !== $theme ? $theme : TemplateService::currentTheme();
            foreach (glob(TemplateService::templateRoot() . $theme . '/html/*.html') ?: array() as $file) {
                if (!self::isContentPage($file)) continue;
                $meta = json_decode((string)@file_get_contents(_file($file) . '.meta'), true);
                $slot = is_array($meta) ? ($meta['ad'] ?? '') : '';
                if ('none' === $slot) $status['none'][] = basename($file);
                elseif ('native' === $slot || 'auto' === $slot) $status[$slot]++;
            }
        } catch (\Throwable $e) {
            function_exists('xn_log') and xn_log('ad slot status failed: ' . $e->getMessage(), 'error');
        }
        return $status;
    }

    /** 广告片段源文本：先用主题自己的 public/ad.html；没有、是空壳（没输出 $adlist）或没通过内容闸时用默认主题的。 */
    private static function fragment(string $srcfile, array &$deps): string
    {
        foreach (array(dirname($srcfile) . '/public/ad.html', TemplateService::defaultHtmlFile('public/ad.html')) as $file) {
            $file = AddonService::findOverwrite($file);
            $exists = is_file($file);
            // 不存在的也记下来：主题以后补上自己的片段时要重编
            $deps[$file] = $exists ? (int)@filemtime($file) . '|' . (int)@filesize($file) : '0|0';
            $ad = $exists ? (string)process_inc_body(@file_get_contents($file), true) : '';
            if (preg_match('/\$adlist\b/', $ad)) return $ad;
        }
        return '';
    }

    /** 把脚本、样式、注释、{php} 段和 <template>、<dialog> 里的内容换成等长空格：里面的标签不在页面上显示，不能当插入位置。 */
    private static function maskInert(string $s): string
    {
        $blank = static fn(array $m): string => str_repeat(' ', strlen($m[0]));
        // 没有结束标签的一直遮到末尾，宁可不插
        $s = (string)preg_replace_callback('#<(script|style)(?![\w:.-]).*?(?:</\1\s*>|\z)|<!--.*?(?:-->|\z)|\{php\}.*?(?:\{/php\}|\z)#is', $blank, $s);
        preg_match_all('#<(/?)(?:template|dialog)(?![\w:.-])#i', $s, $tags, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        $depth = $from = 0;
        foreach ($tags as list($tag, $slash)) {
            if ('' === $slash[0]) {
                0 === $depth++ and $from = $tag[1];
            } elseif ($depth > 0 && 0 === --$depth) {
                $s = substr_replace($s, str_repeat(' ', $tag[1] - $from), $from, $tag[1] - $from);
            }
        }
        return $depth > 0 ? str_pad(substr($s, 0, $from), strlen($s)) : $s;
    }

    /** 从标签名后面逐字符找到开标签的结束位置（> 的后一位），引号和模板指令 {...} 里的 > 不算；没有结束返回 -1。 */
    private static function openTagEnd(string $s, int $i): int
    {
        $quote = '';
        for ($n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            if ('{' === $c && preg_match('#\{(?:else|(?:[$@/]|\w+:)[^\r\n}]*)\}#A', $s, $m, 0, $i)) {
                $i += strlen($m[0]) - 1;
            } elseif ('' !== $quote) {
                $c === $quote and $quote = '';
            } elseif ('"' === $c || "'" === $c) {
                $quote = $c;
            } elseif ('>' === $c) {
                return $i + 1;
            }
        }
        return -1;
    }
}
