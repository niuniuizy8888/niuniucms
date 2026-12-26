<?php
/**
 * 字符串辅助函数 polyfill（项目下限 PHP 8.0，这些函数 8.0 已内置；保留仅作兜底，不影响 8.x）。
 *
 * 说明：
 * - PHP 8+ 已内建 str_contains/str_starts_with/str_ends_with，这里仅在缺失时补定义。
 * - 必须在核心函数与业务代码之前加载。
 */

if (!function_exists('str_contains')) {
    function str_contains($haystack, $needle)
    {
        $haystack = (string)$haystack;
        $needle = (string)$needle;
        if ($needle === '') return true;
        return strpos($haystack, $needle) !== false;
    }
}

if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle)
    {
        $haystack = (string)$haystack;
        $needle = (string)$needle;
        if ($needle === '') return true;
        return strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}

if (!function_exists('str_ends_with')) {
    function str_ends_with($haystack, $needle)
    {
        $haystack = (string)$haystack;
        $needle = (string)$needle;
        if ($needle === '') return true;
        $len = strlen($needle);
        if ($len > strlen($haystack)) return false;
        return substr($haystack, -$len) === $needle;
    }
}

if (!function_exists('array_is_list')) {
    function array_is_list(array $array): bool
    {
        if ($array === array()) return true;
        $expectedKey = 0;
        foreach ($array as $k => $_) {
            if ($k !== $expectedKey) return false;
            $expectedKey++;
        }
        return true;
    }
}
