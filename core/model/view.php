<?php
// hook model_view_start.php
/**
 * 模板编译预热 - 遍历所有模板文件触发编译缓存，避免首次访问编译延迟
 * 用法: tmpl_prewarm()              # 仅编译过期/缺失的
 *       tmpl_prewarm(true)          # 强制全部重新编译
 *       tmpl_prewarm(false, true)   # 静默模式，返回数组
 */
/**
 * 计算模板源文件对应的编译缓存产物路径（tmpl_prewarm 与 _file 共用单一事实源，防止强刷路径失配）。
 */
function view_compiled_path($srcfile): string
{
    $conf = _SERVER('conf');
    $cachePath = is_array($conf) && isset($conf['cache_path']) ? (string)$conf['cache_path'] : (APP_PATH . 'runtime/cache/');
    $normApp = rtrim(str_replace('\\', '/', APP_PATH), '/') . '/';
    $normSrc = str_replace('\\', '/', (string)$srcfile);
    $rel = str_starts_with($normSrc, $normApp) ? substr($normSrc, strlen($normApp)) : ltrim($normSrc, '/');
    $safeRel = preg_replace('#[^A-Za-z0-9_.-]#', '_', $rel);
    $extOrig = file_ext($normSrc);
    return $cachePath . $safeRel . '.' . substr(md5($rel), 0, 8) . ($extOrig ? '.' . $extOrig : '.html');
}

function tmpl_prewarm(bool $force = false, bool $silent = false): array
{
    // hook model_view_tmpl_prewarm_start.php

    $result = ['total' => 0, 'compiled' => 0, 'errors' => []];
    $files = glob_recursive(\App\Service\System\TemplateService::themeHtmlGlob());
    if (empty($files)) return $result;
    foreach ($files as $srcFile) {
        $result['total']++;
        try {
            if ($force) {
                $compiled = view_compiled_path($srcFile);
                if (is_file($compiled)) @unlink($compiled);
                if (is_file($compiled . '.meta')) @unlink($compiled . '.meta');
            }
            _file($srcFile);
            $result['compiled']++;
            !$silent and print("  [OK] " . str_replace(APP_PATH, '', $srcFile) . "\n");
        } catch (\Throwable $e) {
            $result['errors'][] = basename($srcFile) . ': ' . $e->getMessage();
            !$silent and print("  [ERR] " . str_replace(APP_PATH, '', $srcFile) . " - " . $e->getMessage() . "\n");
        }
    }
    if (!$silent) {
        printf("\n\u6a21\u677f\u7f16\u8bd1\u9884\u70ed\u5b8c\u6210: %d/%d \u6210\u529f\n", $result['compiled'], $result['total']);
        if ($result['errors']) printf("%d \u5931\u8d25\n", count($result['errors']));
    }
    // hook model_view_tmpl_prewarm_end.php
    return $result;
}

/**
 * 模板编译器核心：把模板源编译成缓存产物并返回产物路径，供 `include _file(...)` 使用。
 *
 * 失效判定：产物或旁边的 .meta 缺失 / DEBUG>1 / 源比产物新 / 指纹不同（编译规则版本、广告自动插入开关、源文件与子模板）/ hook 签名变化，任一命中即重编。
 * 重编流水（顺序敏感）：读 overwrite 替换后的源 → BOM 剥离 → 先剥模板原生 PHP
 * （tpl_allow_php 安全规则，只作用于模板作者内容）→ 内联插件 hook 标记 →
 * 依次展开 {inc:}/{php}/{block:}/{loop:}/{if:}/点语法变量/{@EXPR}/{$var}/<template include>
 * → 写盘前产物语法闸（解析失败拒写，有旧产物沿用、无旧产物降级合法空产物，签名不推进=每请求重试）。
 * 末尾按 conf['compress']（0/1/2）对 html/php 产物做去空白/去注释压缩。
 *
 * 安全要点（审计 S-1/High）：编译产物里 `{$var}` 是**裸 echo**（见 process_vars* 返回值），
 * 输出层零转义——整条 XSS 防线押在「入库前已转义」纪律上，新增入库字段必须显式转义。
 *
 * @param string $srcfile 模板源绝对路径（view_load()/tmpl_prewarm() 产出）
 * @param bool $adInject 传 false 表示这次不自动插入广告位，只在插入后的页面没通过检查时由本函数自己使用
 * @return string 编译缓存产物的绝对路径（$conf['cache_path'] 下，路径分隔符转下划线）
 */
function _file($srcfile, bool $adInject = true)
{
    // hook model_view__file_start.php

    global $conf;
    $tmpfile = view_compiled_path($srcfile);
    $resolvedSrc = \App\Service\System\AddonService::findOverwrite($srcfile);
    $srcM = is_file($resolvedSrc) ? (int)filemtime($resolvedSrc) : (is_file($srcfile) ? (int)filemtime($srcfile) : 0);
    $tmpM = is_file($tmpfile) ? filemtime($tmpfile) : 0;
    // 0 字节产物（杀毒清空/磁盘配额/写一半）且源非空 ⇒ 视为失效重建，不让空产物长期驻留
    $activeSize = is_file($resolvedSrc) ? (int)@filesize($resolvedSrc) : (is_file($srcfile) ? (int)@filesize($srcfile) : 0);
    $tmpZero = $tmpM && 0 === (int)@filesize($tmpfile) && $srcM && $activeSize > 0;
    // 审查轮 U-1：mtime 粒度 1 秒，用「实际生效源（含 overwrite）及子模板 mtime|字节数」指纹兜底（产物旁 .meta）
    $srcZ = $srcM ? $activeSize : 0;
    $tplScope = view_tpl_in_scope($srcfile);
    // 先判断类是否存在：只覆盖了一部分核心文件时不能白屏
    $adOn = $tplScope && class_exists(\App\Service\System\AdInjectService::class) && \App\Service\System\AdInjectService::enabled();
    // cv 是编译规则版本，改了编译规则就加一：手工覆盖文件升级后模板源没有变化，靠它让旧产物立即重编；切换广告开关同理
    $mainFp = 'cv2|' . ($tplScope ? ($adOn ? 'ad1|' : 'ad0|') : '') . ($resolvedSrc !== $srcfile ? ('ow|' . $resolvedSrc . '|') : '') . $srcM . '|' . $srcZ;
    $metafile = $tmpfile . '.meta';
    $fpStale = false;
    if (is_file($tmpfile)) {
        $metaOld = is_file($metafile) ? @file_get_contents($metafile) : false;
        if ($metaOld === false) {
            $fpStale = true; // 没有指纹就无从判断产物新旧，重编一次补上
        } else {
            $metaArr = @json_decode($metaOld, true);
            if (is_array($metaArr) && isset($metaArr['main'])) {
                if ($metaArr['main'] !== $mainFp) {
                    $fpStale = true;
                } elseif (!empty($metaArr['deps']) && is_array($metaArr['deps'])) {
                    foreach ($metaArr['deps'] as $depPath => $depSig) {
                        $dm = is_file($depPath) ? (int)@filemtime($depPath) : 0;
                        $dz = is_file($depPath) ? (int)@filesize($depPath) : 0;
                        if (($dm . '|' . $dz) !== $depSig) {
                            $fpStale = true;
                            break;
                        }
                    }
                }
            } elseif ($metaOld !== $mainFp) {
                $fpStale = true;
            }
        }
    }
    if (!is_file($tmpfile) || $tmpZero || $fpStale || DEBUG > 1 || ($srcM && $tmpM && $srcM > $tmpM) || \App\Service\System\AddonService::hookSigStaleFor($tmpfile)) {
        $s = @file_get_contents($resolvedSrc);
        if (!is_string($s)) $s = '';
        if ($s !== '' && substr($s, 0, 3) === "\xEF\xBB\xBF") $s = substr($s, 3);
        $s = ltrim($s);
        $s = preg_replace('#(?:\<\?.*?\?\>|\<\?.*)#s', '', $s);
        $s = preg_replace('#<!--(?!\{hook\b)[\s\S]*?-->#', ' ', $s);
        $blockedHtml = '<!-- template blocked --><div style="margin:12px;padding:10px 14px;border:1px solid #e0b4b4;background:#fff6f6;color:#9f3a38;font-size:14px">'
            . '该页面模板未通过安全检查，已停止渲染。请站长到后台查看提示并修正模板文件。</div>';
        $tplGateWhy = $tplScope ? view_tpl_body_gate($s) : '';
        if ('' !== $tplGateWhy) {
            xn_log('template main body content gate rejected: ' . $srcfile . ' :: ' . $tplGateWhy, 'addon_compile_error');
            \App\Service\System\AddonService::degradedMark($tmpfile, $srcfile, 'template content gate: ' . $tplGateWhy);
            $s = $blockedHtml;
        }
        $incDeps = array();
        if ($resolvedSrc !== $srcfile) {
            $incDeps[$resolvedSrc] = (int)@filemtime($resolvedSrc) . '|' . (int)@filesize($resolvedSrc);
        }
        $reg_arr = '[a-zA-Z_]\w*(?:\[\w+\]|\[\'\w+\'\]|\[\"\w+\"\]|\[\$[a-zA-Z_]\w*\])*';
        // 1) 展开 {inc:} 与 <template include>（暂不内联受信插件 hook，防止与模板标签拼接混淆）
        $s = preg_replace_callback(
            '#\{inc\:([\w|\/\.]+)\}#',
            function ($matches) use ($srcfile, $tplScope, &$incDeps) {
                return process_inc($matches, dirname($srcfile), $tplScope, $incDeps);
            },
            $s
        );
        $prevIncScope = \App\Service\System\AddonService::$g_include_tpl_scope;
        \App\Service\System\AddonService::$g_include_tpl_scope = $tplScope;
        try {
            for ($i = 0; $i < 10; ++$i) {
                if (!str_contains($s, '<template')) break;
                $s = preg_replace_callback('#<template\sinclude="(.*?)">(.*?)</template>#is', array(\App\Service\System\AddonService::class, 'includeTemplateCallback'), $s);
            }
        } finally {
            \App\Service\System\AddonService::$g_include_tpl_scope = $prevIncScope;
        }
        // 主题没接广告位的内容页：把广告片段（模板源文本）插进正文，后面照常过闸、编译
        $adSlot = '';
        $adInserted = false;
        if ($tplScope && '' === $tplGateWhy && class_exists(\App\Service\System\AdInjectService::class)) {
            list($adSlot, $withAd) = \App\Service\System\AdInjectService::inject($s, $srcfile, $incDeps);
            if ('auto' === $adSlot && $adOn) {
                if ($adInject) {
                    $s = $withAd;
                    $adInserted = true;
                } else {
                    $adSlot = 'none';
                }
            }
        }
        // 插入广告后才没通过检查（多半是主题自带的广告片段有错）：改为不插入重新编译，不能让正常页面因为广告被停用或变成空白
        $dropAd = static function (string $why) use ($srcfile): string {
            xn_log('ad slot auto-insert skipped: ' . $srcfile . ' :: ' . $why, 'addon_compile_error');
            return _file($srcfile, false);
        };
        // 2) 处理 {php} / {@EXPR}（禁用时替换为空格而非空串，阻断 <{php}{/php}?php 字符拼接重组）
        $allow_tpl_php = !empty($conf['tpl_allow_php']);
        if (!$allow_tpl_php) {
            $phpStripped = 0;
            $s = preg_replace('#\{php\}.*?\{\/php\}#s', ' ', $s, -1, $phpStripped);
            if ($phpStripped > 0) {
                xn_log('template tag stripped: {php} x' . $phpStripped . ' in ' . $srcfile, 'config_audit');
                function_exists('admin_audit_log') and admin_audit_log('config_forbidden_key_blocked', array('key' => 'tpl_tag_php', 'file' => $srcfile, 'count' => $phpStripped));
            }
        }
        $allow_tpl_expr = !empty($conf['tpl_allow_expr']);
        if (!$allow_tpl_expr) {
            $exprStripped = 0;
            $s = preg_replace('#\{\@[^\}]+\}#', ' ', $s, -1, $exprStripped);
            if ($exprStripped > 0) {
                xn_log('template tag stripped: {@EXPR} x' . $exprStripped . ' in ' . $srcfile, 'config_audit');
                function_exists('admin_audit_log') and admin_audit_log('config_forbidden_key_blocked', array('key' => 'tpl_tag_expr', 'file' => $srcfile, 'count' => $exprStripped));
            }
        }
        // 3) 展开后的总闸复检：此时尚未内联插件 hook，也尚未发射编译器 PHP 标签；
        // 先剥离跨 {inc:}/<template include> 拼合出的非 hook HTML 注释，再复检残留 <? 标签与表达式安全闸。
        $s = preg_replace('#<!--(?!\{hook\b)[\s\S]*?-->#', ' ', $s);
        if ($tplScope && '' === $tplGateWhy) {
            if (!$allow_tpl_php && str_contains($s, '<?')) {
                $tplGateWhy = 'php_tag_reconstructed';
            } else {
                $tplGateWhy = view_tpl_body_gate($s);
            }
            if ($adInserted && '' !== $tplGateWhy) return $dropAd($tplGateWhy);
            if ('' !== $tplGateWhy) {
                xn_log('template assembled content gate rejected: ' . $srcfile . ' :: ' . $tplGateWhy, 'addon_compile_error');
                \App\Service\System\AddonService::degradedMark($tmpfile, $srcfile, 'template content gate: ' . $tplGateWhy);
                $s = $blockedHtml;
            } else {
                $s = view_tpl_scope_rewrite($s);
            }
        }
        // 4) 编译受控模板指令
        if ($allow_tpl_php && '' === $tplGateWhy) {
            $s = preg_replace('#\{php\}(.*?)\{\/php\}#s', '<?php \\1 ?>', $s);
        }
        // 属性值里可以有成对的花括号（title="{$cate.name}"），不能在第一个 } 处就当标签结束。属性按字面量传给 block 函数：
        // 生成的调用语句先换成占位符，后面几轮标签替换碰不到它，第 5 步之前再还原，否则引号里的 {$...}、{if:...} 会被改写成语法错误
        $blockCalls = array();
        $s = preg_replace_callback(
            '#\{block\:([a-zA-Z_]\w*)\040?((?>"(?:[^"\r\n{}]++|\{[^"\r\n{}]*+\})*+"|[^\r\n\}])*?)\}(.*?)\{\/block\}#s',
            static function (array $m) use (&$blockCalls): string { return process_block($m, $blockCalls); },
            $s
        );
        while (preg_match('#\{loop\:\$' . $reg_arr . '(?:\040\$[a-zA-Z_]\w*){1,2}\}.*?\{\/loop\}#s', $s))
            $s = preg_replace_callback('#\{loop\:(\$' . $reg_arr . '(?:\040\$[a-zA-Z_]\w*){1,2})\}(.*?)\{\/loop\}#s', 'process_loop', $s);
        while (preg_match('#\{if\:[^\r\n\}]+\}.*?\{\/if\}#s', $s))
            $s = preg_replace_callback('#\{if\:([^\r\n\}]+)\}(.*?)\{\/if\}#s', 'process_if', $s);
        // {h:$a.b} / {h:$a['b']} / {h:$a}：HTML 转义输出（htmlspecialchars ENT_QUOTES，不二次编码已有实体）
        $s = preg_replace_callback('#\{h\:\$([a-zA-Z_]\w*(?:\.[a-zA-Z0-9_]+|\[\'[a-zA-Z0-9_]+\'\])*)\}#', 'process_vars_h', $s);
        $s = preg_replace_callback('#\{\$([a-zA-Z_]\w*(?:\.[a-zA-Z0-9_]+)+)\}#', 'process_vars_dot', $s);
        if ($allow_tpl_expr && '' === $tplGateWhy) {
            $s = preg_replace('#\{\@([^\}]+)\}#', '<?php echo(\\1); ?>', $s);
        }
        $s = preg_replace_callback('#\{(\$' . $reg_arr . ')\}#', 'process_vars', $s);
        $blockCalls && $s = strtr($s, $blockCalls);
        // 5) 压缩处理在插件 hook 内联与最终语法闸之前完成：仅对 T_INLINE_HTML 段做空白与注释压缩，绝不跨越 PHP 标签边界
        $ext = file_ext($tmpfile);
        $is_html = in_array($ext, array('htm', 'html'), true);
        if ($is_html && 0 == DEBUG && !empty($conf['compress'])) {
            $preCompress = $s;
            $compressed = \App\Service\System\LexicalSafetyService::compressInlineHtml($s, (int)$conf['compress']);
            if (is_string($compressed) && '' !== trim($compressed)) {
                $s = $compressed;
            }
            if ('' === trim($s) && '' !== trim($preCompress)) {
                xn_log('template compress empty, fallback uncompressed ' . $tmpfile, 'compile_error');
                $s = $preCompress;
            }
        }
        // 5b) 终态词法复验（仅限前台主题模板且未开启原生 PHP/自由表达式）：阻断任何编译/压缩后逃逸出的危险调用
        if ($tplScope && !$allow_tpl_php && !$allow_tpl_expr && '' === $tplGateWhy) {
            $compiledFindings = \App\Service\System\LexicalSafetyService::scanCompiledTemplate($s);
            if (!empty($compiledFindings)) {
                $cf0 = $compiledFindings[0];
                $tplGateWhy = trim((string)($cf0['kind'] ?? '') . ' ' . (string)($cf0['name'] ?? ''));
                if ('' === $tplGateWhy) $tplGateWhy = 'compiled template gate rejected';
                if ($adInserted) return $dropAd($tplGateWhy);
                xn_log('template compiled content gate rejected: ' . $srcfile . ' :: ' . $tplGateWhy, 'addon_compile_error');
                \App\Service\System\AddonService::degradedMark($tmpfile, $srcfile, 'template content gate: ' . $tplGateWhy);
                $s = $blockedHtml;
            }
        }
        // 6) 内联受信插件 hook（模板模式下仅在 T_INLINE_HTML token 内展开 <!--{hook ...}--> 并补空格防开标签重组）
        $beforeHooks = $s;
        $s = \App\Service\System\AddonService::inlineHookMarkers($s, $tplScope);
        $hookErr = $s === $beforeHooks ? NULL : \App\Service\System\AddonService::artifactParseError($s);
        if (NULL !== $hookErr) {
            // 各钩子单独合法、拼接后才出错：整页去掉钩子输出，而不是落成空白页
            xn_log('template hooks skipped ' . $srcfile . ' :: ' . $hookErr, 'addon_compile_error');
            $s = preg_replace('#<!--\{hook\s+(.*?)\}-->#', ' ', $beforeHooks);
        }
        if ($tplScope) {
            $s = '<?php $__tplconf = view_tpl_conf(isset($conf) ? $conf : null); $__tplnull = null; if (isset($user) && is_array($user) && class_exists(\App\Service\Account\UserService::class)) { $user = \App\Service\Account\UserService::safeInfo($user); } $sid = null; ?>' . $s;
        }
        // 7) 最终语法闸（作用于完整最终代码，之后单次原子落盘）
        $tplParseErr = \App\Service\System\AddonService::artifactParseError($s);
        $fgTplRejected = (NULL !== $tplParseErr);
        if ($adInserted && $fgTplRejected) return $dropAd((string)$tplParseErr);
        if ($fgTplRejected) {
            xn_log('template artifact rejected ' . $tmpfile . ' :: ' . $tplParseErr, 'addon_compile_error');
            if (is_file($tmpfile) && (int)filesize($tmpfile) > 0) {
                return $tmpfile;
            }
            $s = "<?php "; // 合法空产物降级
        }
        if (!$fgTplRejected) {
            \App\Service\System\AddonService::hookSigSave($tmpfile);
            if ($tplScope && '' === $tplGateWhy) \App\Service\System\AddonService::degradedClear($tmpfile);
        }
        if ('php' == $ext && 0 == DEBUG && !empty($conf['compress'])) {
            $stripTmp = $tmpfile . '.' . getmypid() . '.' . mt_rand(1000, 9999) . '.strip.tmp';
            $preCompress = $s;
            file_put_contents_try($stripTmp, $s);
            $stripped = trim((string)@php_strip_whitespace($stripTmp));
            @unlink($stripTmp);
            if ('' !== $stripped) $s = $stripped;
            elseif ('' !== trim($preCompress)) {
                xn_log('template compress empty, fallback uncompressed ' . $tmpfile, 'compile_error');
                $s = $preCompress;
            }
        }
        file_put_contents_try($tmpfile, $s);
        function_exists('opcache_invalidate') && @opcache_invalidate($tmpfile, TRUE);
        if (is_file($tmpfile) && (int)@filesize($tmpfile) > 0) {
            @file_put_contents($metafile, json_encode(array(
                'main' => $mainFp,
                'deps' => $incDeps,
                'ad' => $adSlot,
            ), JSON_UNESCAPED_SLASHES), LOCK_EX);
        }
    }
    // hook model_view__file_end.php
    return $tmpfile;
}
/**
 * 点语法变量转数组下标：`a.b.c` → `$a['b']['c']`（供模板 `{$a.b}` 编译）。
 *
 * @param string $str 不含前导 $ 的点分变量路径（process_vars_dot 的捕获组 1）
 * @return string 以 $ 开头的 PHP 数组访问表达式
 */
function dot_to_array_syntax($str)
{
    // hook model_view_dot_to_array_syntax_start.php

    $parts = explode('.', $str);
    $base = array_shift($parts);
    // hook model_view_dot_to_array_syntax_end.php
    return '$' . $base . implode('', array_map(function($v) { return "['$v']"; }, $parts));
}
/**
 * 编译 `{$a.b.c}` 点语法变量为裸 echo PHP 段（未定义时输出空串）。
 * _file() 的 preg_replace_callback 回调，入参为其捕获组（当前正则仅 1 组，$matches[2] 恒缺省）。
 *
 * @param array $matches preg 捕获数组：[1]=点分变量路径
 * @return string `<?php echo isset(...) ? ... : ''; ?>` 片段（输出层不转义，见 _file 注释）
 */
function process_vars_dot($matches)
{
    // hook model_view_process_vars_dot_start.php

    $var = dot_to_array_syntax($matches[1]);
    $default = isset($matches[2]) ? $matches[2] : "''";
    // hook model_view_process_vars_dot_end.php
    return "<?php echo isset($var) ? $var : $default; ?>";
}
/**
 * 编译 `{h:$a.b}` / `{h:$a}` 为转义 echo（htmlspecialchars ENT_QUOTES UTF-8，double_encode=false）。
 * 用于采集来源字段（名称/备注/简介等）在 HTML 文本与属性位的输出。
 *
 * @param array $matches preg 捕获数组：[1]=变量路径（不含 $）
 * @return string PHP 片段
 */
function process_vars_h($matches)
{
    $norm = preg_replace('/\[\'([a-zA-Z0-9_]+)\'\]/', '.$1', (string)$matches[1]);
    $var = false === strpos($norm, '.') ? '$' . $norm : dot_to_array_syntax($norm);
    return "<?php echo isset($var) ? htmlspecialchars((string)$var, ENT_QUOTES, 'UTF-8', false) : ''; ?>";
}
/**
 * 编译 `{$var}` / `{$arr[key]}` 型变量为裸 echo PHP 段（未定义输出空串）。
 * 与 process_vars_dot 同为 _file() 的回调；变量表达式先经 rep_double + rep_vars 规范化引号与下标。
 * 输出层不转义（S-1 裸 echo 位置），转义纪律见 _file 注释。
 *
 * @param array $matches preg 捕获数组：[1]=含 $ 前缀的变量表达式
 * @return string `<?php echo isset($vars) ? $vars : ''; ?>` 片段
 */
function process_vars($matches)
{
    // hook model_view_process_vars_start.php

    $vars = rep_double($matches[1]);
    $vars = rep_vars($vars);
    // hook model_view_process_vars_end.php
    return "<?php echo isset($vars) ? $vars : ''; ?>";
}
/**
 * 反斜杠转义双引号还原：`\"` → `"`（模板表达式里给引号加的反斜杠在此去掉）。
 * 供 process_vars/process_if/process_loop/process_block 统一预处理捕获内容。
 *
 * @param string $s 待处理片段
 * @return string 替换后的字符串
 */
function rep_double($s)
{
    // hook model_view_rep_double_start.php

    // hook model_view_rep_double_end.php
    // 历史 preg_replace /e 遗留反转义已废除：在词法安全扫描后执行 str_replace('\"', '"') 会造成引号提前闭合与沙箱绕过
    return $s;
}
/**
 * 变量下标规范化：把 `[key]` 统一成合法 PHP 数组下标。
 *  · `[word]` / `["word"]` → `['word']`（裸词与双引号键转单引号字符串键）；
 *  · `['123']` → `[123]`（纯数字的引号键还原为整数下标）。
 *
 * @param string $s 含方括号下标的变量表达式
 * @return string 规范化后的表达式
 */
function rep_vars($s)
{
    // hook model_view_rep_vars_start.php

    $s = \App\Service\System\LexicalSafetyService::rewriteNonStringPhp((string)$s, function ($chunk) {
        return preg_replace('#\[([a-zA-Z_]\w*)\]#', "['\\1']", $chunk);
    });
    // hook model_view_rep_vars_end.php
    return $s;
}
/**
 * 审查轮 U-1：{if:}/{elseif:}/{loop:} 表达式里的 `$var.key.key2` 点号路径转数组下标（与 {$a.b} 同义）。
 * 修复 {if:$conf.db} 之类「`.db` 被当成字符串拼接未定义常量」导致的 500 fatal——现编译为
 * `$conf['db']`（再经作用域改写/脱敏 + 保存/渲染内容闸的凭据键闸统一处置）。
 * 仅对非字符串分段匹配 `$变量(.标识符)+`：不触及字符串字面量、`$a.'str'`、`$a.$b` 等。
 * 后面跟着 `(` 的整段不转：`$v.count('x')` 一旦变成 `$v['count']('x')`，词法闸按函数名 count 放行的写法就成了动态调用。
 * 用占有量词，避免回溯后只转前半截（`$v['coun']t('x')`）。
 */
function rep_dot($s)
{
    return \App\Service\System\LexicalSafetyService::rewriteNonStringPhp((string)$s, function ($chunk) {
        return preg_replace_callback('#\$[a-zA-Z_]\w*+(?:\.[a-zA-Z0-9_]++)++(?!\s*\()#', function ($m) {
            $parts = explode('.', $m[0]);
            $base = array_shift($parts);
            return $base . implode('', array_map(function ($v) {
                return ctype_digit($v) ? '[' . $v . ']' : "['" . $v . "']";
            }, $parts));
        }, $chunk);
    });
}
/**
 * 编译 `{if:EXPR}...{elseif:EXPR}...{else}...{/if}` 块为 PHP if 结构（支持嵌套，_file() 里 while 循环反复调用直至无残留）。
 * 条件与块体均先经 rep_double/rep_vars 规范化；{elseif:} 子块交 rep_elseif 回调展开。
 * 注意：EXPR 原样进入 `if (...)`——模板作者可控表达式，受 tpl_allow_php/tpl_allow_expr 同款纪律约束，勿投喂不可信模板。
 *
 * @param array $matches preg 捕获数组：[1]=条件表达式，[2]=if 块体
 * @return string `<?php if (...) { ?>...<?php } ?>` 片段
 */
function process_if($matches)
{
    // hook model_view_process_if_start.php

    $expr = rep_double($matches[1]);
    $expr = rep_dot($expr);
    $expr = rep_vars($expr);
    $s = preg_replace_callback('#\{elseif\:([^\r\n\}]+)\}#', 'rep_elseif', rep_double($matches[2]));
    $s = str_replace('{else}', '<?php }else{ ?>', $s);
    // hook model_view_process_if_end.php
    return "<?php if ($expr) { ?>$s<?php } ?>";
}
/**
 * 编译 `{elseif:EXPR}` 为 PHP `}elseif(...){` 片段（在 process_if 块体内被 preg_replace_callback 调用）。
 *
 * @param array $matches preg 捕获数组：[1]=条件表达式
 * @return string `<?php }elseif($expr) { ?>` 片段
 */
function rep_elseif($matches)
{
    // hook model_view_rep_elseif_start.php

    $expr = rep_double($matches[1]);
    $expr = rep_dot($expr);
    $expr = rep_vars($expr);
    // hook model_view_rep_elseif_end.php
    return "<?php }elseif($expr) { ?>";
}
/**
 * 编译 `{loop:$arr $v $k}...{/loop}` 为 PHP foreach 结构。
 * 捕获组 1 按空格拆成「数组表达式 [+ 值变量名 + 键变量名]」：值默认 $v、键默认空；
 * 生成的循环先 is_array 守卫再 foreach，避免非数组触发 warning。
 *
 * @param array $matches preg 捕获数组：[1]="arr [valueVar] [keyVar]" 声明串，[2]=循环体
 * @return string `<?php if(isset($arr) && is_array($arr)){ foreach(...){ ?>...<?php }} ?>` 片段
 */
function process_loop($matches)
{
    // hook model_view_process_loop_start.php

    $args = explode(' ', rep_double($matches[1]));
    $s = rep_double($matches[2]);
    $arr = rep_vars(rep_dot($args[0]));
    $v = empty($args[1]) ? '$v' : $args[1];
    $k = empty($args[2]) ? '' : $args[2] . '=>';
    // hook model_view_process_loop_end.php
    // 安全加固：按值遍历而非按引用（&$v），消除循环结束后悬空引用篡改外层同名变量
    return "<?php if(isset($arr) && is_array($arr)) { foreach($arr as $k$v) { ?>$s<?php }} ?>";
}
/**
 * 编译 `{inc:文件名}` ——把子模板内容内联进主模板源。
 * 查找顺序：优先当前模板同目录（$basedir 上下文）→ 主题 html 根 → 默认主题 html 根；均未命中则返回空串。
 * 命中的文件再经 findOverwrite() 换成插件 overwrite/ 里的替换版（与主模板一致）。
 * 文件名拒 NUL/`..`（路径穿越防线）；被引入内容统一交 process_inc_body() 收口：
 * 重剥原生 PHP + 内容闸（VULN-C02 RCE 链的封堵点，命中即整段丢弃并留痕）。
 *
 * @param array  $matches preg 捕获数组：[1]={inc:} 目标相对路径
 * @param string $basedir 当前模板所在目录（_file() 用 dirname($srcfile) 传入；空则跳过同目录查找）
 * @return string 内联后的子模板内容（合法纯 HTML 段）或空串
 */
function process_inc($matches, $basedir = '', $tplScope = false, &$incDeps = null)
{
    // hook model_view_process_inc_start.php

    global $config;
    $filename = $matches[1];
    if (str_contains($filename, '/')) {
        $arr = explode('/', $filename, 2);
        $filename = $arr[0] . '/' . $arr[1];
    }
    $filename = ltrim($filename, '/');
    if ($filename === '' || str_contains($filename, "\0") || str_contains($filename, '..')) return ' ';
    // 如果有上下文，就优先从当前模板所在目录找
    if ($basedir) {
        $tpl_file = $basedir . '/' . $filename;
        if (file_exists($tpl_file)) {
            $tpl_file = \App\Service\System\AddonService::findOverwrite($tpl_file);
            if (is_array($incDeps)) $incDeps[$tpl_file] = (int)@filemtime($tpl_file) . '|' . (int)@filesize($tpl_file);
            return process_inc_body(file_get_contents($tpl_file), $tplScope);
        }
    }
    // 否则，走默认
    $tpl_file = \App\Service\System\TemplateService::themeHtmlBase($config['theme'] ?? '') . $filename;
    if (!file_exists($tpl_file)) {
        $tpl_file = \App\Service\System\TemplateService::defaultHtmlFile($filename);
    }

    // hook model_view_process_inc_end.php
    if (file_exists($tpl_file)) {
        $tpl_file = \App\Service\System\AddonService::findOverwrite($tpl_file);
        if (is_array($incDeps)) $incDeps[$tpl_file] = (int)@filemtime($tpl_file) . '|' . (int)@filesize($tpl_file);
        return process_inc_body(file_get_contents($tpl_file), $tplScope);
    }
    // 缺失子模板返回空格而非空串，阻断前后字符拼合形成原生 PHP 标签
    return ' ';
}

/**
 * {inc:} 被内联内容的统一收口（上线前审计修复，VULN-C02）
 *
 * 根因：主模板在 _file() 里先执行 `preg_replace('#(?:\<\?.*?\?\>|\<\?.*)#s','',$s)` 剥离原生 PHP，
 * **之后**才由 process_inc() 把 {inc:} 指向的文件原样拼入，且**不再重剥** ⇒ 被引入文件里的
 * `<?php ?>` 直达编译产物并执行。叠加主题 zip 内容闸只扫 `.html/.htm` 条目、`$dangerExt` 也不含
 * .txt，构成完整执行链：zip 内 index.html=`{inc:x.txt}`（过闸）+ x.txt 内含原生 PHP 开标签片段
 * （永不扫描）⇒ 产物可执行任意代码。
 * 注：此处刻意不写出可执行的 PHP 片段示例——主机杀毒（Imunify360/ClamAV 等）按特征串扫描，
 * 注释里的「开标签+高危函数」字面量曾让本文件或其编译中间产物被清空（用户实测 core_model_view.php=0 字节）。
 *
 * 处置（两道，缺一不可——只做其中一道仍可绕）：①与主模板同口径重剥原生 PHP；
 * ②重跑与模板编辑器同口径的内容闸（legacyRegexFindings + LexicalSafetyService::scanTemplate），
 * 命中即整段丢弃并留痕。闸函数不可用时 fail-closed（丢弃内容而不是放行）。
 * 注意：<template include> 走 AddonService::includeTemplateCallback，同一位置同样位于剥 PHP 之后，
 * 已在该回调内做等价收口。
 */
function process_inc_body($s, $tplScope = false)
{
    if (!is_string($s) || $s === '') return ' ';
    // ① 与 _file() 同口径剥离原生 PHP 与非 hook HTML 注释（{inc:} 引入的子模板不接受模板作者原生 PHP）
    $s = preg_replace('#(?:\<\?.*?\?\>|\<\?.*)#s', '', $s);
    $s = preg_replace('#<!--(?!\{hook\b)[\s\S]*?-->#', ' ', $s);
    // ② 内容闸：与 view_tpl_body_gate() 同口径——仅词法扫描拦截，旧版正则仅记录不误杀三方主题
    try {
        if (class_exists('\App\Service\System\TemplateService')
            && class_exists('\App\Service\System\LexicalSafetyService')) {
            $findings = \App\Service\System\LexicalSafetyService::scanTemplate($s, true); // {php} 块由 _file() 按 tpl_allow_php 剥除或编译
            if (!empty($findings)) {
                if (function_exists('xn_log')) {
                    $first = $findings[0];
                    $reason = is_array($first) ? ((string)($first['kind'] ?? '') . ' ' . (string)($first['name'] ?? '')) : (string)$first;
                    xn_log('template {inc:} content gate rejected: ' . $reason, 'addon_compile_error');
                }
                return ' ';
            }
            $legacy = \App\Service\System\TemplateService::legacyRegexFindings($s);
            if (!empty($legacy) && function_exists('xn_log')) {
                $l0 = $legacy[0];
                xn_log('template {inc:} legacy-rule notice (not blocked): ' . (is_array($l0) ? json_encode($l0, JSON_UNESCAPED_UNICODE) : (string)$l0), 'addon_compile_error');
            }
        } else {
            if (function_exists('xn_log')) xn_log('template {inc:} content gate unavailable, fail-closed', 'addon_compile_error');
            return ' ';
        }
    } catch (\Throwable $e) {
        if (function_exists('xn_log')) xn_log('template {inc:} content gate error: ' . $e->getMessage(), 'addon_compile_error');
        return ' ';
    }
    // 变量作用域改写（$conf -> $__tplconf 等）留给 _file() 在 assembled view_tpl_body_gate() 之后统一执行，
    // 避免此处提前生成 $__tplconf 后在总闸复检时触发 legacyRegexFindings 对 `$_` 的误报。
    // 子模板内的 <!--{hook ...}--> 标记留给 _file() 在总闸复检与指令编译完成后统一内联，
    // 两侧补空格阻断跨文件首尾字符拼接成 PHP 标签或超全局名。
    return ' ' . $s . ' ';
}

/**
 * 安全审查第 2 轮：主模板正文内容闸（与 process_inc_body 同口径：legacyRegexFindings + LexicalSafetyService::scanTemplate）。
 * @param string $s 已剥离原生 PHP 的模板正文
 * @return string 空串=通过；非空=拒绝原因（闸不可用/规则缺失/异常一律 fail-closed 返回原因）
 */
function view_tpl_body_gate($s)
{
    if (!is_string($s) || '' === $s) return '';
    // 核心文件版本错位时给出明确提示，避免误报成「模板正文 content gate / player.html 写坏」
    $coreIncomplete = '核心不完整：TemplateService 缺少 templateVarRootAllowlist/templateConfView，请完整升级核心后清空 runtime/cache';
    try {
        if (!class_exists('\App\Service\System\TemplateService') || !class_exists('\App\Service\System\LexicalSafetyService')) {
            return $coreIncomplete;
        }
        if (!method_exists('\App\Service\System\TemplateService', 'templateVarRootAllowlist')
            || !method_exists('\App\Service\System\TemplateService', 'templateConfView')
            || !method_exists('\App\Service\System\LexicalSafetyService', 'scanTemplate')) {
            return $coreIncomplete;
        }
        // 主体模板只按词法扫描（与编译产物同口径）拦截；旧版正则规则对存量/商店主题误报较多
        // （例如 MacCMS 风格 {:func()} 在本引擎里只是字面文本、不会被编译执行），只记日志不拦截，避免整页被停。
        $findings = \App\Service\System\LexicalSafetyService::scanTemplate($s, true); // {php} 块由 _file() 按 tpl_allow_php 剥除或编译
        if (empty($findings)) {
            $legacy = \App\Service\System\TemplateService::legacyRegexFindings($s);
            if (!empty($legacy) && function_exists('xn_log')) {
                $l0 = $legacy[0];
                xn_log('template legacy-rule notice (not blocked): ' . (is_array($l0) ? json_encode($l0, JSON_UNESCAPED_UNICODE) : (string)$l0), 'addon_compile_error');
            }
            return '';
        }
        $first = $findings[0];
        $why = is_array($first) ? trim((string)($first['kind'] ?? '') . ' ' . (string)($first['name'] ?? '')) : (string)$first;
        return '' === $why ? 'content gate finding' : $why;
    } catch (\Throwable $e) {
        $msg = $e->getMessage();
        // Call to undefined method App\Service\System\TemplateService::...
        if (false !== stripos($msg, 'undefined method') && false !== strpos($msg, 'TemplateService::')) {
            return $coreIncomplete;
        }
        return 'content gate error: ' . $msg;
    }
}

/**
 * 安全审查 H-1：源文件是否属于前台主题模板作用域（template/ 下）。
 * 后台模板（core/admin/html）与插件模板是受信代码，不做改写。
 */
function view_tpl_in_scope($srcfile)
{
    $root = \App\Service\System\TemplateService::templateRoot();
    $real = realpath((string)$srcfile);
    $rootReal = realpath($root);
    if ($real === false || $rootReal === false) return strpos(str_replace('\\', '/', (string)$srcfile), str_replace('\\', '/', $root)) === 0;
    $rootReal = rtrim(str_replace('\\', '/', $rootReal), '/') . '/';
    return strpos(str_replace('\\', '/', $real), $rootReal) === 0;
}

/**
 * 安全审查 H-1：主题模板作者内容的变量改写（编译期，作用于剥 PHP 之后、内联 hook 之前）。
 * $conf → $__tplconf（脱敏副本，见 view_tpl_conf）；$GLOBALS / $_SERVER 等超全局 → $__tplnull。
 */
function view_tpl_scope_rewrite($s)
{
    if (!is_string($s) || $s === '' || strpos($s, '$') === false) return $s;
    // R3-1：超全局 + 引导期/运行期机密全局（$secret_* / $dbConf / $db / $cache / $g_multi_cache / $pdo）→ 空变量；$conf → 脱敏副本
    $s = preg_replace('#\$(?:GLOBALS|_(?:SERVER|SESSION|COOKIE|GET|POST|REQUEST|ENV|FILES)|secret_conf|secret_value|dbConf|db|cache|g_multi_cache|pdo)\b#', '$__tplnull', $s);
    // R3-1：$sid（会话 ID）不进主题模板
    $s = preg_replace('#\$sid\b#', '$__tplnull', $s);
    return preg_replace('#\$conf\b#', '$__tplconf', $s);
}

/**
 * 安全审查 H-1：模板可见的 $conf 脱敏副本（展示类白名单键；嵌套凭据键剔除）。
 * @param mixed $conf 渲染点作用域内的 $conf；null 时读全局
 * @return array
 */
function view_tpl_conf($conf = null)
{
    // 部分升级缺 templateConfView 时避免播放页直接 fatal 白屏；返回空脱敏 conf 并记一次日志
    if (!class_exists('\App\Service\System\TemplateService')
        || !method_exists('\App\Service\System\TemplateService', 'templateConfView')) {
        static $tplConfCoreLogged = false;
        if (!$tplConfCoreLogged && function_exists('xn_log')) {
            $tplConfCoreLogged = true;
            xn_log('核心不完整：TemplateService 缺少 templateVarRootAllowlist/templateConfView，请完整升级核心后清空 runtime/cache', 'addon_compile_error');
        }
        return array();
    }
    return \App\Service\System\TemplateService::templateConfView($conf);
}
/*function process_inc($matches)
{ 
    global $config;
    if (strpos($matches[1], '/') != false) { 
        $arr = explode('/', $matches[1]);
        $filename = $arr[0] . '/' . $arr[1];
    } else {
        $filename = $matches[1];
    }
    $tpl_file = APP_PATH . 'template/' . $config['theme'] . '/html/' . $filename;
    if (!file_exists($tpl_file)) $tpl_file = APP_PATH . 'template/default/html/' . $filename; 
    return file_get_contents($tpl_file);
}*/
/**
 * 编译 `{block:名称 属性="值"}...{/block}`：开头是给 $data 赋值的 block_* 调用，结尾 unset。属性值是字面量，其中的模板标签不求值。
 * @param array $matches preg 捕获数组：[1]=block 名、[2]=属性串、[3]=块内容
 * @param array|null $stash 传入数组时，调用语句以「占位符 => 代码」存进去，返回值里只留占位符，由调用方在标签全部编译完后还原
 * @return string
 */
function process_block($matches, &$stash = null)
{
    // hook model_view_process_block_start.php

    $func = $matches[1];
    $config = $matches[2];
    $s = $matches[3];
    $s = rep_double($s);
    $config = rep_double($config);
    $config_arr = array();
    preg_match_all('#([a-zA-Z_]\w*)="(.*?)" #', $config . ' ', $m);
    foreach ($m[2] as $k => $v) {
        if (isset($v)) $config_arr[strtolower($m[1][$k])] = $v;
    }
    unset($m);
    $blockFn = 'block_' . $func;
    $allowBlocks = \App\Service\System\TemplateService::safeBlockCallAllowlist();
    if (!in_array(strtolower($blockFn), $allowBlocks, true)) {
        return '<?php $data = array(); ?>' . $s . '<?php unset($data); ?>';
    }
    $func_str = $blockFn . '(' . var_export($config_arr, 1) . ');';
    $before = $after = ''; 
    $before .= '<?php $data = ' . $func_str . ' ?>';
    $after .= '<?php unset($data); ?>'; 
    // hook model_view_process_block_end.php
    if (is_array($stash)) {
        $mark = 'NNBLOCK' . bin2hex(random_bytes(12)) . 'END';
        $stash[$mark] = $before;
        $before = $mark;
    }
    return $before . $s . $after;
}
/**
 * @deprecated 兼容壳：模板路径解析（原注释口径），转发 TemplateService::resolveFrontViewFile()。
 * 本壳只负责把「环境三要素」凑齐后交给服务层：
 *  - 主题名：global $config['theme'] 优先（非数组 config 会被归一成空数组），缺省走
 *    TemplateService::currentTheme()（后台设置的当前主题）；
 *  - 模板模式：$config['setting']['tpl_mode']（0/1/2，决定设备前缀形态）；
 *  - **设备探测：get_device()** ⇒ 同一 URL 在手机/微信/pad/PC 上会解析到不同模板文件
 *    （0=pc、1=wechat、2=pad、3=mobile）。
 * 服务层的解析链：主题定制（`<id>_<设备前缀名>`，仅主题 conf.json 的 installed 非空才启用）
 * → 主题通用（`<设备前缀名>`）→ 兜底回退（$dir 非空取**插件视图**，否则取 default 主题），
 * 回退档用不带设备前缀的默认文件名。
 * ⚠ 末级回退档**不校验 is_file** ⇒ 返回的路径可能指向不存在的文件，白屏/报错发生在后续 include 处；
 *   排查模板问题先看解析出的路径与主题目录是否对得上，而不是看本函数是否「成功」。
 * @param string $type 视图类型（经服务层 frontViewDefaultFile 映射成默认文件名；未知类型全链为空串）
 * @param int|string $id 分类/文章定制模板 id（0 = 不启用 id 前缀；壳内 intval）
 * @param string $dir 插件目录名（插件视图兜底用；空串 = 回退 default 主题）
 * @return string 模板文件路径（末级回退档不保证文件存在）
 */
function view_load($type = '', $id = 0, $dir = '')
{
    // hook model_view_view_load_start.php

    global $config;
    if (!is_array($config)) $config = [];
    $theme = !empty($config['theme']) ? (string)$config['theme'] : \App\Service\System\TemplateService::currentTheme();
    $tpl_mode = $config['setting']['tpl_mode'] ?? 0;
     isset($tpl_mode) || $tpl_mode = 0;
    $detect = get_device();
    // 导航高亮（服务端口径）：站点 URL 为 query 形态（/?cates-15.html），pathname 恒为 '/'，
    // 前端按 pathname 比对无法区分栏目 ⇒ 在此按 $id 沿 catelist.cup 上溯到顶级 cid。
    nn_nav_state((string)$type, intval($id));
    // hook model_view_view_load_end.php
    return \App\Service\System\TemplateService::resolveFrontViewFile((string)$type, intval($id), (string)$dir, $theme, intval($tpl_mode), intval($detect));
}



/**
 * 计算导航高亮状态并写入全局：$nav_active（顶级栏目 cid，0=无）、$nav_route（视图类型）、
 * $nav_home（首页=1）、$nav_pku（片库类列表页=1）。模板只做简单等值比较（{if:} 不得含函数调用）。
 * @param string $type 视图类型（index/list/category/type/video/player/tag/search/art/page...）
 * @param int $id 当前栏目 cid（0=无）
 * @return void
 */
function nn_nav_state($type, $id)
{
    $catelist = isset($GLOBALS['catelist']) && is_array($GLOBALS['catelist']) ? $GLOBALS['catelist'] : array();
    $cid = intval($id);
    $guard = 0;
    while ($cid && isset($catelist[$cid]) && intval($catelist[$cid]['cup'] ?? 0) > 0 && $guard++ < 10) {
        $cid = intval($catelist[$cid]['cup']);
    }
    if ($cid && !isset($catelist[$cid])) $cid = 0;
    $GLOBALS['nav_active'] = $cid;
    $GLOBALS['nav_route'] = $type;
    $GLOBALS['nav_home'] = $type === 'index' ? 1 : 0;
    $GLOBALS['nav_pku'] = in_array($type, array('list', 'category', 'type', 'cate', 'lists'), TRUE) ? 1 : 0;
}
