<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
/**
 * 模板表达式/主题钩子安全闸自测（审查轮 U-1 步骤 5）。不随 build.sh 发布（tools/ 不打包）。
 * 用法：php tools/tmpl_selftest.php   （退出码 0=全过，非 0=有用例未达预期）
 * 可选：被 tools/av_precheck.sh 或 CI 调用做回归。
 *
 * 校验两件事：
 *  1) 攻击语料（赋值/$$/反引号/-> / :: / new / 闭包 / 插值 / GLOBALS / 超全局 / include /
 *     call_user_func / array_map 回调 / 变量函数 / 强制转换(array) / 命名空间限定名 等）必须被拒绝；
 *  2) 合法语料（!empty($v['remarks'])、$k==0、group_access()、function_exists、defined、
 *     xn_debug_info、DEBUG、isset、嵌套数组、三元、点号公开键路径 等）必须通过。
 */
error_reporting(E_ALL & ~E_DEPRECATED);
$ROOT = dirname(__DIR__);
require $ROOT . '/core/app/Service/System/TemplateService.php';
require $ROOT . '/core/app/Service/System/LexicalSafetyService.php';
use App\Service\System\LexicalSafetyService as LX;

$fail = 0; $pass = 0;
function expr_reject($e, &$fail, &$pass) {
    $f = LX::scanExpression($e, true);
    if (empty($f)) { echo "  [FAIL reject] {$e}\n"; $fail++; }
    else { $pass++; }
}
function expr_allow($e, &$fail, &$pass) {
    $f = LX::scanExpression($e, true);
    if (!empty($f)) { echo "  [FAIL allow ] {$e}  => " . $f[0]['kind'] . ' ' . $f[0]['name'] . "\n"; $fail++; }
    else { $pass++; }
}
function hook_reject($c, &$fail, &$pass) {
    $f = LX::scanThemeHook($c);
    if (empty($f)) { echo "  [FAIL hook-reject] {$c}\n"; $fail++; } else { $pass++; }
}
function hook_allow($c, &$fail, &$pass) {
    $f = LX::scanThemeHook($c);
    if (!empty($f)) { echo "  [FAIL hook-allow ] {$c} => " . $f[0]['kind'] . ' ' . $f[0]['name'] . "\n"; $fail++; } else { $pass++; }
}

$C = chr(96); // backtick
$attacks = array(
    '$f="sys"."tem"',
    '$f(\'id\')',
    '$$x',
    $C . 'id' . $C,
    '$o->foo()',
    '$o->$m()',
    'Foo::bar()',
    'self::x()',
    'new X()',
    'new \\ReflectionFunction("x")',
    '(new \\PharData("/tmp/x.tar"))->addFromString("a","b")',
    'use \\ReflectionFunction',
    'function(){ return 1; }',
    'fn($x)=>$x',
    '"$x"',
    '"a{$x}b"',
    '$GLOBALS["x"]',
    '$_SERVER["HTTP_HOST"]',
    '$_GET["x"]',
    '$_SESSION["uid"]',
    'include("x")',
    'require $x',
    'eval("1")',
    'call_user_func("system","id")',
    'call_user_func_array("system",array("id"))',
    'array_map("system",$a)',
    'preg_replace_callback("/x/","system",$s)',
    'system("id")',
    'exec("id")',
    'assert("1")',
    '(array)$x',
    '(object)$x',
    '$a=1',
    '$a+=1',
    '$i++',
    '${"x"}',
    '$conf["db"]',
    '$conf.db',
    '$conf.auth_key',
    '$secret_value',
    '$secret_conf',
    '$secret_conf.auth_key',
    '$dbConf',
    '$dbConf.host',
    '$sid',
    '$_SESSION["admin_ok"]',
    '$__tplconf.cloud_api',
    '\\App\\Service\\System\\TemplateService::download("http://x/e.zip","d")',
);
$legit = array(
    "!empty(\$v['remarks'])",
    "isset(\$cate['content']) && !empty(\$cate['content'])",
    '$player_local',
    "\$user_access=='1'",
    "(\$cid==\$s['cid'])",
    'isset($v[sonlist])',
    '$v[actor]',
    '$k==0',
    "(group_access(\$gid, 'intoadmin'))",
    'defined("DEBUG") && DEBUG > 0 && DEBUG < 3 && function_exists(\'xn_debug_info\')',
    "\$conf['user_create_on']",
    'xn_debug_info()',
    "count(\$list) > 0",
    "in_array(\$cid, \$arrlistall)",
    "\$k==0 ? 'active' : ''",
    "\$conf.url_rewrite_on",
    "\$conf.danmu.stop_ad",
    "\$v['a']['b']['c']",
    "htmlspecialchars(\$v['name'])",
    "\$n % 2 == 0",
);
$hook_bad = array(
    '<?php system("id"); ?>',
    '<?php eval($_POST["x"]); ?>',
    '<?php $f="sys"."tem"; $f("id"); ?>',
    '<?php call_user_func("system","id"); ?>',
    '<?php foreach($x as $y){ unlink($y); } ?>',
    '<?php kv_set($evil); ?>',
    '<?php echo 1; ?>',
    '<?php ("system")("id"); ?>',
    '<?php ["Closure", "fromCallable"]("system"); ?>',
    "<?php db_exec('UPDATE niuniucms_user SET gid=1'); ?>",
    "<?php db_query('DELETE FROM nc_block WHERE name=?', 'x'); ?>",
    '<?php kv_set("runtime_conf", array("tpl_allow_php" => 1)); ?>',
    '<?php kv_delete("setting"); ?>',
    '<?php kv_get("setting"); ?>',
    '<?php kv_get("api"); ?>',
);
$hook_good = array(
    '<?php kv_delete("theme_abc_cfg"); ?>',
    '<?php kv_get("theme_abc_cfg"); ?>',
    '<?php kv_set("theme_abc_cfg", array("k" => "v")); kv_delete("theme_abc_old"); ?>',
    '',
    '<div>pure html</div>',
);

echo "== attacks (must reject) ==\n";
foreach ($attacks as $e) expr_reject($e, $fail, $pass);
echo "== legit (must allow) ==\n";
foreach ($legit as $e) expr_allow($e, $fail, $pass);
echo "== theme hooks bad (must reject) ==\n";
foreach ($hook_bad as $c) hook_reject($c, $fail, $pass);
echo "== theme hooks good (must allow) ==\n";
foreach ($hook_good as $c) hook_allow($c, $fail, $pass);

// R3-1：变量根白名单 —— 机密根名必须被拒；常用展示根名必须放行
echo "== R3-1 var-root whitelist ==\n";
foreach (array('$secret_value','$secret_conf.auth_key','$dbConf','$sid','$GLOBALS["conf"]') as $e) {
    expr_reject($e, $fail, $pass);
}
foreach (array('$videolist','$cate.name','$user.username','$gid','$uid','$conf.sitename') as $e) {
    expr_allow($e, $fail, $pass);
}

// R2-P0：HTML 压缩禁止将 \t 删成空串（否则 <\t?php 可在安全闸之后重组为合法 PHP 开标签）
echo "== R2-P0 template tab-compress guard ==\n";
foreach (array('core/model/view.php', 'core/app/Service/System/AddonService.php') as $relFile) {
    $srcCode = (string)@file_get_contents($ROOT . '/' . $relFile);
    if ($srcCode === '' || preg_match('/str_replace\s*\(\s*(?:"\\\\t"|\'\\\\t\')\s*,\s*(?:""|\'\')/', $srcCode)) {
        echo "  [FAIL tab-compress] {$relFile} still strips \\t to empty string\n";
        $fail++;
    } else {
        $pass++;
    }
}

// 编译后 HTML 注释压缩绝不跨 PHP 标签边界折叠，且 rewriteNonStringPhp 不改写引号内字面量
echo "== inline-html compression & token-safe expr rewrite ==\n";
$crossPhpComment = "<?php if ('<!--') { ?><?php } ?><?php if (\"-->' && system('id')) { //\") { ?>X<?php } ?>";
foreach (array(1, 2) as $cmode) {
    $compOut = LX::compressInlineHtml($crossPhpComment, $cmode);
    if (strpos($compOut, "'<!--'") === false || strpos($compOut, "\"-->' && system('id')) { //\"") === false) {
        echo "  [FAIL inline-compress] compressInlineHtml(mode={$cmode}) crossed PHP tag boundary!\n";
        $fail++;
    } else {
        $pass++;
    }
    if (!empty(LX::scanCompiledTemplate($compOut))) {
        echo "  [FAIL inline-compress] scanCompiledTemplate falsely flagged untouched string literal in mode={$cmode}\n";
        $fail++;
    } else {
        $pass++;
    }
}
$escapedPhp = "<?php if (' ' && system('id')) { ?>X<?php } ?>";
if (empty(LX::scanCompiledTemplate($escapedPhp))) {
    echo "  [FAIL inline-compress] scanCompiledTemplate failed to catch escaped system() call\n";
    $fail++;
} else {
    $pass++;
}
$legitCompiled = "<?php \$data = block_vod_list(array('cid' => '1')); ?><?php if(isset(\$data['list']) && is_array(\$data['list'])) { foreach(\$data['list'] as \$k=>&\$v) { ?><?php echo isset(\$v['name']) ? htmlspecialchars((string)\$v['name'], ENT_QUOTES, 'UTF-8', false) : ''; ?><?php }} ?><?php unset(\$data); ?>";
if (!empty(LX::scanCompiledTemplate($legitCompiled))) {
    echo "  [FAIL inline-compress] scanCompiledTemplate rejected legitimate compiled template\n";
    $fail++;
} else {
    $pass++;
}
$rwLiteral = LX::rewriteNonStringPhp("'\$v.x' == \"[actor]\" && \$v.name == \$v[actor]", function ($chunk) {
    $chunk = preg_replace('#\$(\w+)\.(\w+)#', "\$\\1['\\2']", $chunk);
    return preg_replace('#\[([a-zA-Z_]\w*)\]#', "['\\1']", $chunk);
});
if ($rwLiteral !== "'\$v.x' == \"[actor]\" && \$v['name'] == \$v['actor']") {
    echo "  [FAIL inline-compress] rewriteNonStringPhp mutated string literals: {$rwLiteral}\n";
    $fail++;
} else {
    $pass++;
}

// ------------------------------------------------------------------
// 安全审计回归（C1 跨行注释/嵌套指令 desync + H1 编译产物二次闸门加固）
// ------------------------------------------------------------------
echo "== C1/H1 template sandbox regression ==\n";
$c1Templates = array(
    'multiline_comment_desync' => "{if:/*\n{if:phpinfo()}*/1}ok{/if}",
    'sameline_comment_in_if'   => "{if:1/*comment*/}ok{/if}",
    'nested_directive_in_if'   => "{if:1{if:phpinfo()}}ok{/if}",
    'unclosed_multiline_if'    => "{if:1\n&& phpinfo()}",
    'multiline_elseif_comment' => "{if:1}a{elseif:/*\n*/1}b{/if}",
    'hook_open_tag_splice'     => 'hello <<!--{hook x.php}-->?php echo 12345; ?> world',
    'space_dot_bare_const'     => '{if:$v . APP_PATH}ok{/if}',
    'conf_dynamic_index_save'  => '{$conf[$v]}',
);
foreach ($c1Templates as $label => $tpl) {
    $f = LX::scanTemplate($tpl);
    if (empty($f)) {
        echo "  [FAIL C1] scanTemplate failed to reject {$label}\n";
        $fail++;
    } else {
        $pass++;
    }
}

// Round 2 回归：scanThemeHook 拦截字符串下标拼接绕过 theme_ 前缀守卫
$r2HookAttacks = array(
    'kv_string_index_bypass' => "<?php kv_set('theme_r'[6].'theme_u'[6], array()); ?>",
    'kv_concat_bypass'       => "<?php kv_set('theme_a'.'b', array()); ?>",
);
foreach ($r2HookAttacks as $label => $code) {
    $f = LX::scanThemeHook($code);
    if (empty($f)) {
        echo "  [FAIL R2-hook] scanThemeHook failed to reject {$label}\n";
        $fail++;
    } else {
        $pass++;
    }
}

// Round 2 回归：AddonService::inlineHookMarkers 模板模式绝不将 `<<!--{hook x.php}-->?php` 重组为开标签
if (!defined('APP_PATH')) define('APP_PATH', $ROOT . '/');
if (!function_exists('xn_json_decode')) {
    function xn_json_decode($j) { return json_decode((string)$j, true); }
}
require_once $ROOT . '/core/app/Service/System/AddonService.php';
$spliceIn = 'hello <<!--{hook x.php}-->?php echo 12345; ?> world';
$spliceOut = \App\Service\System\AddonService::inlineHookMarkers($spliceIn, true);
if (strpos($spliceOut, '<' . '?') !== false) {
    echo "  [FAIL R2-inlineHook] inlineHookMarkers reconstructed PHP open tag: {$spliceOut}\n";
    $fail++;
} else {
    $pass++;
}
$strHookIn = "<?php if ('// hook foo.php' === \$v) { ?>ok<?php } ?>";
$strHookOut = \App\Service\System\AddonService::inlineHookMarkers($strHookIn, true);
if ($strHookOut !== $strHookIn) {
    echo "  [FAIL R2-inlineHook] inlineHookMarkers mutated PHP string literal: {$strHookOut}\n";
    $fail++;
} else {
    $pass++;
}

// Round 2 回归：process_block 未知区块降级 `$data = array()` 必须通过 scanCompiledTemplate
$fallbackCompiled = '<?php $data = array(); ?><div>ok</div><?php unset($data); ?>';
if (!empty(LX::scanCompiledTemplate($fallbackCompiled))) {
    echo "  [FAIL R2-block-fallback] scanCompiledTemplate rejected \$data = array() fallback\n";
    $fail++;
} else {
    $pass++;
}

$h1CompiledAttacks = array(
    'interp_string_call'   => '<?php "$x"(1); ?>',
    'curly_interp_call'    => '<?php "{$x}"(1); ?>',
    'block_cache_call'     => '<?php $data = block_cache("k", array()); ?>',
    'block_key_call'       => '<?php $data = block_key("k"); ?>',
    'db_handle_access'     => '<?php echo $db; ?>',
    'bare_secret_const'    => '<?php echo SECRET; ?>',
    'arbitrary_assign'     => '<?php $v = "x"; ?>',
    'compound_assign'      => '<?php $v .= "x"; ?>',
    'compiled_comment'     => '<?php /* hidden */ echo $v; ?>',
    'disallowed_var_root'  => '<?php echo $evil_var; ?>',
    'unlisted_function'    => '<?php echo str_rot13("abc"); ?>',
);
foreach ($h1CompiledAttacks as $label => $code) {
    $f = LX::scanCompiledTemplate($code);
    if (empty($f)) {
        echo "  [FAIL H1] scanCompiledTemplate failed to reject {$label}\n";
        $fail++;
    } else {
        $pass++;
    }
}

// 安全 block_* 显式白名单回归：不得包含 block_cache / block_key，且必须完整覆盖 core/model/block/*.php 中定义的所有公开 block_* 函数
$safeBlocks = \App\Service\System\TemplateService::safeBlockCallAllowlist();
$definedBlocks = array();
foreach (glob($ROOT . '/core/model/block/*.php') ?: array() as $bf) {
    $bc = (string)file_get_contents($bf);
    if (preg_match_all('/\bfunction\s+(block_[a-zA-Z0-9_]+)\s*\(/', $bc, $bm)) {
        foreach ($bm[1] as $fnName) {
            if ($fnName === 'block_cache' || $fnName === 'block_key') continue;
            $definedBlocks[$fnName] = true;
        }
    }
}
$missingBlocks = array_diff(array_keys($definedBlocks), $safeBlocks);
if (in_array('block_cache', $safeBlocks, true) || in_array('block_key', $safeBlocks, true) || !empty($missingBlocks)) {
    echo "  [FAIL H1] safeBlockCallAllowlist mismatch; missing=" . implode(',', $missingBlocks) . "\n";
    $fail++;
} else {
    $pass++;
}

// 全量默认主题模板静态扫描零误报回归
$defaultHtmlFiles = glob($ROOT . '/template/default/html/{,*/}*.html', GLOB_BRACE);
$defaultScanErrs = 0;
foreach ((array)$defaultHtmlFiles as $hf) {
    $findings = LX::scanTemplate((string)file_get_contents($hf));
    if (!empty($findings)) {
        echo "  [FAIL theme-scan] " . basename($hf) . " => " . json_encode($findings[0], JSON_UNESCAPED_UNICODE) . "\n";
        $defaultScanErrs++;
    }
}
if ($defaultScanErrs === 0 && count((array)$defaultHtmlFiles) >= 30) {
    $pass++;
} else {
    $fail++;
}

// 全量前台模板（default + user）完整 _file() 编译回归：零拦截降级、零残留 {h:...} / {block:...}、语法合法，且会员页 url_access=false
if (!defined('DEBUG')) define('DEBUG', 0);
if (!defined('CORE_PATH')) define('CORE_PATH', $ROOT . '/core/');
$tmpCompileDir = sys_get_temp_dir() . '/nncms_tmpl_test_' . bin2hex(random_bytes(6)) . '/';
@mkdir($tmpCompileDir, 0700, true);
$GLOBALS['conf'] = array(
    'cache_path' => $tmpCompileDir,
    'tmp_path' => $tmpCompileDir,
    'view_path' => array($ROOT . '/template/default/html/'),
    'disabled_addons' => 0,
    'compress' => 0,
);
if (!function_exists('_SERVER')) {
    function _SERVER($k, $def = null) { return $k === 'conf' ? ($GLOBALS['conf'] ?? array()) : ($_SERVER[$k] ?? $def); }
}
if (!function_exists('xn_json_encode')) {
    function xn_json_encode($v) { return json_encode($v, JSON_UNESCAPED_UNICODE); }
}
if (!function_exists('xn_log')) {
    function xn_log($msg, $file = 'error') {}
}
if (!function_exists('setting_get')) {
    function setting_get($k) { return $k === 'conf' ? array('theme' => 'default') : null; }
}
if (!function_exists('array_value')) {
    function array_value($arr, $k, $def = '') { return is_array($arr) && isset($arr[$k]) ? $arr[$k] : $def; }
}
require_once $ROOT . '/core/func/url.php';
require_once $ROOT . '/core/func/file.php';
require_once $ROOT . '/core/model/view.php';

try {
    $allTplFiles = array_merge(
        glob($ROOT . '/template/default/html/{,*/}*.html', GLOB_BRACE) ?: array(),
        glob($ROOT . '/template/user/html/{,*/}*.html', GLOB_BRACE) ?: array()
    );
    $compileErrs = 0;
    foreach ($allTplFiles as $tf) {
        $normTf = str_replace('\\', '/', $tf);
        $compiledPath = _file($normTf);
        $compiledCode = is_file($compiledPath) ? (string)file_get_contents($compiledPath) : '';
        if ($compiledCode === '' || $compiledCode === '<?php ' || str_contains($compiledCode, '<!-- template blocked -->')) {
            echo "  [FAIL full-compile] blocked or empty artifact for {$normTf}\n";
            $compileErrs++;
            continue;
        }
        if (preg_match('/\{h:\$[a-zA-Z_]|\{block_[a-zA-Z0-9_]+|\{\/block\}/', $compiledCode)) {
            echo "  [FAIL full-compile] uncompiled {h:...} or {block_...} remained in {$normTf}\n";
            $compileErrs++;
            continue;
        }
        $parseErr = \App\Service\System\AddonService::artifactParseError($compiledCode);
        if ($parseErr !== null) {
            echo "  [FAIL full-compile] PHP syntax error in {$normTf}: {$parseErr}\n";
            $compileErrs++;
        }
    }
    if ($compileErrs === 0 && count($allTplFiles) >= 40) {
        $pass++;
    } else {
        $fail++;
    }

    foreach (array(
        $ROOT . '/template/default/html/user/foot.html',
        $ROOT . '/template/user/html/foot.html',
    ) as $footFile) {
        $fc = (string)file_get_contents($footFile);
        if (preg_match('/url_access\s*=\s*true\b/', $fc) || !preg_match('/url_access\s*=\s*false\b/', $fc)) {
            echo "  [FAIL url_access] {$footFile} did not set url_access = false\n";
            $fail++;
        } else {
            $pass++;
        }
    }

    // AddonService compile_manifest 对 plugins/*/conf.json 直接改动的自动失效重建回归（无需手动调 bumpEpoch）
    $fakeApp = $tmpCompileDir . 'fake_app/';
    $fakeCache = $fakeApp . 'runtime/cache/';
    @mkdir($fakeApp . 'plugins/demo/hook', 0700, true);
    @mkdir($fakeCache, 0700, true);
    file_put_contents($fakeApp . 'plugins/demo/conf.json', json_encode(array('installed' => 1, 'enable' => 1, 'hooks_rank' => array())));
    file_put_contents($fakeApp . 'plugins/demo/hook/index_end.php', "<?php exit; ?>\n<?php \$_x = 1; ?>");
    \App\Service\System\AddonService::resetRuntimeCache();
    $mBefore = \App\Service\System\AddonService::loadManifest($fakeCache, $fakeApp);
    // 直接改盘修改 conf.json（改变字节长度覆盖同秒编辑），模拟下一请求 resetRuntimeCache 后再读
    file_put_contents($fakeApp . 'plugins/demo/conf.json', json_encode(array('installed' => 1, 'enable' => 0, 'hooks_rank' => array(), 'note' => 'disabled')));
    clearstatcache();
    \App\Service\System\AddonService::resetRuntimeCache();
    $mAfter = \App\Service\System\AddonService::loadManifest($fakeCache, $fakeApp);
    \App\Service\System\AddonService::resetRuntimeCache();
    if (!empty($mBefore['enabled_paths']) && empty($mAfter['enabled_paths']) && ($mBefore['conf_sig'] ?? '') !== ($mAfter['conf_sig'] ?? '')) {
        $pass++;
    } else {
        echo "  [FAIL manifest-conf] before=" . count($mBefore['enabled_paths'] ?? array()) . " after=" . count($mAfter['enabled_paths'] ?? array()) . "\n";
        $fail++;
    }
} finally {
    $rmDir = static function (string $d) use (&$rmDir): void {
        if (!is_dir($d)) return;
        foreach (scandir($d) ?: array() as $e) {
            if ($e === '.' || $e === '..') continue;
            $p = $d . '/' . $e;
            is_dir($p) ? $rmDir($p) : @unlink($p);
        }
        @rmdir($d);
    };
    $rmDir(rtrim($tmpCompileDir, '/'));
}

echo "\nRESULT: pass={$pass} fail={$fail}\n";
exit($fail === 0 ? 0 : 1);
