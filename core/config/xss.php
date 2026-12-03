<?php
/**
 * 预留富文本字段白名单配置（当前全站输入转义与富文本白名单由 param() / xn_html_safe() 统一执行）
 */

return [
    'enable' => false,
    'allow_html_fields' => [
        'content',
    ],
    'replace_original' => false,
    'max_depth' => 32,
    'skip_routes' => [],
];
