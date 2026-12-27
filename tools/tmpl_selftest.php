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
 * 校验三件事：
 *  1) 攻击语料（赋值/$$/反引号/-> / :: / new / 闭包 / 插值 / GLOBALS / 超全局 / include /
 *     call_user_func / array_map 回调 / 变量函数 / 强制转换(array) / 命名空间限定名 等）必须被拒绝；
 *  2) 合法语料（!empty($v['remarks'])、$k==0、group_access()、function_exists、defined、
 *     xn_debug_info、DEBUG、isset、嵌套数组、三元、点号公开键路径 等）必须通过；
 *  3) 全部内置主题能完整编译，每个内容页恰好一处广告位；广告位自动插入只发生在该插的页面和位置。
 */
error_reporting(E_ALL & ~E_DEPRECATED);
$ROOT = dirname(__DIR__);
require $ROOT . '/core/app/Service/System/TemplateService.php';
require $ROOT . '/core/app/Service/System/LexicalSafetyService.php';
require $ROOT . '/core/app/Service/System/AdInjectService.php';
require $ROOT . '/core/app/Service/Front/AdService.php';
use App\Service\Front\AdService;
use App\Service\System\AdInjectService;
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
function ad_check($name, $ok, &$fail, &$pass) {
    if (!$ok) { echo "  [FAIL ad-slot] {$name}\n"; $fail++; } else { $pass++; }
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

// 全部内置主题与会员中心模板完整 _file() 编译回归：零拦截降级、零残留 {h:...} / {block:...}、语法合法，且会员页 url_access=false。
// 同时核对广告位：每个内容页恰好一处，其余页面没有。$adOwnPages 里的页面必须由主题自己放：自动插入的位置会被固定页头盖住，或把播放器往下顶
$adPages = array('index', 'list', 'category', 'type', 'tag', 'tag_list', 'search', 'page', 'art', 'art_list', 'art_category', 'video', 'player');
$adOwnPages = array('default' => $adPages, 'niuniucms_template1' => array('index', 'video', 'player'));
for ($i = 2; $i <= 10; $i++) $adOwnPages['niuniucms_template' . $i] = array('player');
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
    foreach (array_merge(array('user'), array_keys($adOwnPages)) as $theme) {
        $tplFiles = glob($ROOT . '/template/' . $theme . '/html/{,*/}*.html', GLOB_BRACE) ?: array();
        if (!$tplFiles && str_starts_with($theme, 'niuniucms_template')) {
            echo "  [skip] template/{$theme} 不在当前目录（该主题不随公开仓库发布）\n";
            continue;
        }
        $compileErrs = $contentPages = 0;
        foreach ($tplFiles as $tf) {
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
            $page = basename($normTf, '.html');
            $slot = json_decode((string)@file_get_contents($compiledPath . '.meta'), true)['ad'] ?? 'missing';
            $ads = substr_count($compiledCode, 'class="nn-ads"');
            if ('user' !== $theme && str_ends_with(dirname($normTf), '/html') && in_array($page, $adPages, true)) {
                $contentPages++;
                $adOk = 1 === $ads && ('native' === $slot || ('auto' === $slot && !in_array($page, $adOwnPages[$theme], true)));
            } else {
                $adOk = '' === $slot && (0 === $ads || str_ends_with($normTf, '/public/ad.html'));
            }
            if (!$adOk) {
                echo "  [FAIL ad-slot] {$normTf}: slot='{$slot}' count={$ads}\n";
                $compileErrs++;
            }
        }
        if ($compileErrs === 0 && count($tplFiles) >= ('user' === $theme ? 5 : 30) && $contentPages === ('user' === $theme ? 0 : 13)) {
            $pass++;
        } else {
            echo "  [FAIL full-compile] {$theme}: files=" . count($tplFiles) . " content={$contentPages} errors={$compileErrs}\n";
            $fail++;
        }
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

    // ------------------------------------------------------------------
    // 广告位自动插入
    // ------------------------------------------------------------------
    echo "== ad slot: insert position ==\n";
    // [AD] 标出应插入的位置，没有 [AD] 表示不该插入
    $adAnchors = array(
        'main 优先，哪怕 </header> 在它前面' => '<body><header>h</header><main class="a">[AD]<p>x</p></main>',
        '没有 main 时取首个 </header>，后面还有也不管' => "<body><HEADER>h</HEADER \n>[AD]<section><header>s</header></section>",
        '两种都没有：不插，不落到 <body> 后面' => '<body class="a"><div>x</div></body>',
        '名字只是以 main、header 开头的标签不算' => '<body><main-nav>x</main-nav><header-top>x</header-top><p>x</p></body>',
        '{if:} 里的 main 跳过，取后面顶层的' => '{if:$a}<main>a</main>{/if}<main id="b">[AD]b</main>',
        '{if:}{else} 两边的 main 都跳过，改用 </header>' => '<header>h</header>[AD]{if:$a}<main>a</main>{else}<main>b</main>{/if}',
        '{loop:} 里的 </header> 跳过' => '{loop:$list $v}<article><header>x</header></article>{/loop}<header>h</header>[AD]',
        '{block:} 里的 main 跳过' => '{block:vod_top cid="" n="5"}<main>x</main>{/block}<header>h</header>[AD]',
        '嵌套控制块里只有里外两层都闭合才算顶层' => '{if:$a}{loop:$list $v}<main>{/loop}<header></header>{/if}<p>x</p>',
        '脚本、样式、注释里的标签不算' => '<script>var a="<main>";</script><style>/* <main> */</style><!-- <main> --><main>[AD]x</main>',
        '脚本、样式、注释里的控制块指令不干扰深度' => '<script>var a="{if:1}";</script><style>/* {loop:$x $y} */</style><!-- {block:a} --><main>[AD]x</main>',
        '<template>、<dialog> 里的标签不算' => '<template><main>t</main></template><dialog open><header>d</header></dialog><header>h</header>[AD]',
        '嵌套的 <dialog> 到最外层结束才算出来' => '<dialog><dialog>a</dialog><main>b</main></dialog><main>[AD]c</main>',
        '没有结束标签的 <dialog> 之后都不插' => '<dialog><header>h</header><main>x</main>',
        '开标签里模板指令带 >' => '<main class="{if:$k>0}x{/if}" {if:count($list)>3}data-n="1"{/if}>[AD]<p>x</p></main>',
        '开标签引号里带 >，属性跨行' => "<main\n data-a=\"a>b\"\n class='c>d'>[AD]<p>x</p></main>",
        '开标签没有写完' => '<body><main class="a',
    );
    foreach ($adAnchors as $name => $marked) {
        $want = strpos($marked, '[AD]');
        $got = AdInjectService::anchor(str_replace('[AD]', '', $marked));
        ad_check("{$name}：应在 " . (false === $want ? '-1' : $want) . "，实际 {$got}", $got === (false === $want ? -1 : $want), $fail, $pass);
    }

    echo "== ad slot: switch value and incomplete ads ==\n";
    foreach (array(array(null, true), array('', true), array(1, true), array('1', true), array(true, true), array(0, false), array('0', false), array(false, false)) as list($value, $want)) {
        $GLOBALS['conf']['ad_auto_inject'] = $value;
        ad_check('开关值 ' . var_export($value, true) . ' 应为' . ($want ? '开' : '关'), $want === AdInjectService::enabled(), $fail, $pass);
    }
    unset($GLOBALS['conf']['ad_auto_inject']);
    foreach (array(
        array('只有本地图片', '', '', 'upload/a.png', true),
        array('只有外站图片', '', '', 'https://img.example.com/a.png', true),
        array('名称加链接', '名称', 'https://e.com/', '', true),
        array('只有链接', '', 'https://e.com/', '', false),
        array('链接加空白名称', " \t", 'https://e.com/', '', false),
        array('只有名称', '名称', '', '', false),
        array('名称加不合法的链接', '名称', 'javascript:alert(1)', '', false),
        array('链接加不合法的图片', '', 'https://e.com/', 'javascript:alert(1)', false),
    ) as list($name, $title, $url, $img, $want)) {
        $ad = AdService::present(array('id' => 1, 'name' => $title, 'url' => $url, 'img_url' => $img, 'area' => 'all'));
        ad_check($name . ($want ? '：应展示' : '：不应展示'), $want === is_array($ad), $fail, $pass);
    }

    echo "== ad slot: compile pipeline ==\n";
    // 在临时站点里按顺序改文件、改设置、编译同一批页面。APP_PATH 是常量，要另起一个进程；仓库里的主题不受影响
    $adRunner = <<<'PHP'
    <?php
    error_reporting(E_ALL & ~E_DEPRECATED);
    list(, $core, $site) = $argv;
    define('APP_PATH', $site . '/');
    define('CORE_PATH', $core . '/');
    define('DEBUG', 0);
    $conf = array('cache_path' => $site . '/cache/', 'tmp_path' => $site . '/cache/', 'view_path' => array(), 'disabled_addons' => 0, 'compress' => 0);
    $setting = $logs = array();
    function _SERVER($k, $def = null) { return 'conf' === $k ? $GLOBALS['conf'] : ($_SERVER[$k] ?? $def); }
    function xn_json_encode($v) { return json_encode($v, JSON_UNESCAPED_UNICODE); }
    function xn_json_decode($j) { return json_decode((string)$j, true); }
    function xn_log($msg, $file = 'error') { $GLOBALS['logs'][] = $msg; }
    function array_value($arr, $k, $def = '') { return is_array($arr) && isset($arr[$k]) ? $arr[$k] : $def; }
    function setting_get($k) {
        if ('conf' === $k) return array('theme' => 't');
        if ('no database' === ($GLOBALS['setting'][$k] ?? null)) throw new RuntimeException('no database');
        return $GLOBALS['setting'][$k] ?? null;
    }
    foreach (array('app/Service/System/TemplateService', 'app/Service/System/LexicalSafetyService', 'app/Service/System/AddonService', 'func/url', 'func/file', 'model/view') as $f) require $core . '/' . $f . '.php';
    mkdir($conf['cache_path'], 0700, true);
    $out = array();
    foreach (json_decode(stream_get_contents(STDIN), true) as $name => $step) {
        foreach ($step['put'] ?? array() as $f => $body) {
            $f = $site . '/template/' . $f;
            is_dir(dirname($f)) || mkdir(dirname($f), 0700, true);
            file_put_contents($f, $body);
        }
        foreach ($step['del'] ?? array() as $f) unlink($site . '/template/' . $f);
        if (!empty($step['load'])) require $core . '/app/Service/System/AdInjectService.php';
        if (isset($step['set'])) $setting['ad_auto_inject'] = $step['set'];
        if (isset($step['conf'])) $conf = array_filter($step['conf'] + $conf, static fn($v) => 'unset' !== $v);
        clearstatcache(true);
        $logs = array();
        if (!empty($step['status'])) {
            $out[$name] = \App\Service\System\AdInjectService::themeStatus('t');
            continue;
        }
        $file = $site . '/template/' . $step['page'];
        $art = view_compiled_path($file);
        // 在旧产物末尾做记号：编译后记号还在，说明没有重编
        if (is_file($art)) file_put_contents($art, '<!--old-->', FILE_APPEND);
        if ('drop' === ($step['meta'] ?? '')) unlink($art . '.meta');
        if ('old' === ($step['meta'] ?? '')) file_put_contents($art . '.meta', preg_replace('/"main":"cv\d+\|(?:ad[01]\|)?/', '"main":"', file_get_contents($art . '.meta')));
        $code = (string)file_get_contents(_file($file));
        $meta = json_decode((string)file_get_contents($art . '.meta'), true);
        $html = '';
        if (isset($step['vars'])) {
            ob_start();
            (static function ($__file, $__vars) { extract($__vars); include $__file; })($art, $step['vars']);
            $html = ob_get_clean();
        }
        $out[$name] = array('fresh' => !str_ends_with($code, '<!--old-->'), 'code' => $code, 'ad' => $meta['ad'] ?? null, 'html' => $html,
            'error' => \App\Service\System\AddonService::artifactParseError($code), 'logs' => implode("\n", $logs));
    }
    echo json_encode($out, JSON_INVALID_UTF8_SUBSTITUTE);
    PHP;
    $adList = 't/html/list.html';
    $adOwn = 't/html/public/ad.html';
    $adDefault = 'default/html/public/ad.html';
    $adDefaultBody = (string)file_get_contents($ROOT . '/template/' . $adDefault);
    $adMain = '<body><header>H</header><main class="{if:$k>0}x{/if}"><p>body</p></main></body>';
    // 默认主题的广告片段恰好出现一次 / 一处也没有；两种情况下页面原有内容都要在，而且产物语法正确
    $adOnce = static fn(array $r): bool => 1 === substr_count($r['code'], 'class="nn-ads"') && str_contains($r['code'], '<p>body</p>') && null === $r['error'];
    $adNone = static fn(array $r): bool => !str_contains($r['code'], 'adlist') && !str_contains($r['code'], 'nn-ads') && str_contains($r['code'], '<p>body</p>') && null === $r['error'];
    $adAuto = static fn(array $r): bool => $r['fresh'] && 'auto' === $r['ad'] && $adOnce($r) && '' === $r['logs'];
    $adCases = array(
        // 编译缓存失效
        '还没有自动插入类（只覆盖了一部分核心文件）：页面照常编译' => array('page' => $adList, 'put' => array($adDefault => $adDefaultBody, $adList => $adMain), 'ok' => static fn($r) => '' === $r['ad'] && $adNone($r)),
        '类补齐后：旧产物自动重编并插入' => array('page' => $adList, 'load' => 1, 'ok' => $adAuto),
        '什么都没变：不重编' => array('page' => $adList, 'ok' => static fn($r) => !$r['fresh']),
        '.meta 丢失：强制重编并补上' => array('page' => $adList, 'meta' => 'drop', 'ok' => $adAuto),
        '.meta 是旧编译器写的（没有版本号）：重编' => array('page' => $adList, 'meta' => 'old', 'ok' => $adAuto),
        // 开关
        '关闭开关：立即重编，不再插入' => array('page' => $adList, 'set' => 0, 'ok' => static fn($r) => $r['fresh'] && 'auto' === $r['ad'] && $adNone($r)),
        '关闭后再访问：不重编' => array('page' => $adList, 'ok' => static fn($r) => !$r['fresh'] && $adNone($r)),
        '重新开启：立即重编并插入' => array('page' => $adList, 'set' => 1, 'ok' => $adAuto),
        '配置文件里关闭，优先于后台设置' => array('page' => $adList, 'conf' => array('ad_auto_inject' => false), 'ok' => static fn($r) => $r['fresh'] && $adNone($r)),
        '设置读取出错（数据库不可用）：按开启处理' => array('page' => $adList, 'conf' => array('ad_auto_inject' => 'unset'), 'set' => 'no database', 'ok' => $adAuto),
        // 广告片段的来源
        '默认主题的片段修改后：用到它的页面跟着重编' => array('page' => $adList, 'set' => 1, 'put' => array($adDefault => $adDefaultBody . "\n"), 'ok' => $adAuto),
        '主题后来补上自己的片段：重编并改用它' => array('page' => $adList, 'put' => array($adOwn => '{if:!empty($adlist)}<div class="mine">{loop:$adlist $ad}{h:$ad.name}{/loop}</div>{/if}'), 'ok' => static fn($r) => $r['fresh'] && 'auto' === $r['ad'] && 1 === substr_count($r['code'], 'class="mine"') && !str_contains($r['code'], 'nn-ads')),
        '主题片段修改后：页面跟着重编' => array('page' => $adList, 'put' => array($adOwn => '{if:!empty($adlist)}<div class="mine two">{loop:$adlist $ad}{h:$ad.name}{/loop}</div>{/if}'), 'ok' => static fn($r) => $r['fresh'] && str_contains($r['code'], 'class="mine two"')),
        '主题片段是空壳（没输出 $adlist）：改用默认主题的' => array('page' => $adList, 'put' => array($adOwn => '<div class="mine"></div>'), 'ok' => static fn($r) => $adAuto($r) && !str_contains($r['code'], 'class="mine"')),
        '主题片段没通过内容闸：改用默认主题的' => array('page' => $adList, 'put' => array($adOwn => '{if:!empty($adlist) && phpinfo()}<div class="mine">x</div>{/if}'), 'ok' => static fn($r) => $r['fresh'] && 'auto' === $r['ad'] && $adOnce($r) && !str_contains($r['code'], 'phpinfo')),
        '主题片段的条件写错（插入后语法不通过）：放弃插入，页面不受影响，并记日志' => array('page' => $adList, 'put' => array($adOwn => '{if:!empty($adlist) &&}<div class="mine">x</div>{/if}'), 'ok' => static fn($r) => $r['fresh'] && 'none' === $r['ad'] && $adNone($r) && str_contains($r['logs'], 'ad slot auto-insert skipped')),
        '放弃插入后再访问：不会每次都重编' => array('page' => $adList, 'ok' => static fn($r) => !$r['fresh'] && $adNone($r)),
        '主题片段删掉后：回到默认主题的' => array('page' => $adList, 'del' => array($adOwn), 'ok' => $adAuto),
        // 主题自己接入了：不再插入
        '页面自己输出 $adlist：不再插入' => array('page' => 't/html/101_list.html', 'put' => array('t/html/101_list.html' => '<main><p>body</p>{loop:$adlist $ad}<b>{h:$ad.name}</b>{/loop}</main>'), 'ok' => static fn($r) => 'native' === $r['ad'] && !str_contains($r['code'], 'nn-ads') && null === $r['error']),
        '页面用 {inc:public/ad.html} 接入：只有一处' => array('page' => 't/html/102_list.html', 'put' => array('t/html/102_list.html' => '<main><p>body</p>{inc:public/ad.html}</main>'), 'ok' => static fn($r) => 'native' === $r['ad'] && $adOnce($r) && !str_contains(strstr($r['code'], '<p>body</p>', true), 'nn-ads')),
        '公共头部里输出 $adlist：不再插入' => array('page' => 't/html/103_list.html', 'put' => array('t/html/103_list.html' => '{inc:public/top.html}<main><p>body</p></main>', 't/html/public/top.html' => '<header>{loop:$adlist $ad}<b>{h:$ad.name}</b>{/loop}</header>'), 'ok' => static fn($r) => 'native' === $r['ad'] && !str_contains($r['code'], 'nn-ads')),
        // 插入位置
        '没有 main：插在公共头部的 </header> 后面' => array('page' => 't/html/104_list.html', 'put' => array('t/html/104_list.html' => '{inc:public/head.html}<p>body</p>', 't/html/public/head.html' => '<body><header>H</header>'), 'ok' => static fn($r) => $adAuto($r) && 1 === preg_match('#</header>\s*<\?php if#', $r['code'])),
        'main 只出现在 {block:} 里：改用 </header>' => array('page' => 't/html/105_list.html', 'put' => array('t/html/105_list.html' => '<header>H</header><p>body</p>{block:vod_top cid="" n="5"}<main>x</main>{/block}'), 'ok' => static fn($r) => $adAuto($r) && 1 === preg_match('#</header>\s*<\?php if#', $r['code'])),
        '没有合适的位置：不插入，不落到 <body> 后面' => array('page' => 't/html/106_list.html', 'put' => array('t/html/106_list.html' => '<body><div><p>body</p></div></body>'), 'ok' => static fn($r) => 'none' === $r['ad'] && $adNone($r) && '' === $r['logs']),
        // 渲染结果
        '有广告：紧跟在 main 开标签后面，名称转义，空条跳过' => array('page' => $adList, 'vars' => array('k' => 1, 'adlist' => array(
            array('id' => 1, 'name' => '"><script>alert(1)</script>', 'url' => 'https://e.com/?a=1&b=2', 'img_url' => '', 'area' => 'all'),
            array('id' => 2, 'name' => '', 'url' => 'https://e.com/', 'img_url' => '', 'area' => 'all'),
            array('id' => 3, 'name' => 'pic', 'url' => '', 'img_url' => '/upload/a.png', 'area' => 'all'),
        )), 'ok' => static fn($r) => 1 === preg_match('#<main class="x">\s*<style>[^<]*</style>\s*<div class="nn-ads"#', $r['html']) && 2 === substr_count($r['html'], 'class="nn-ad"') && !str_contains($r['html'], '<script') && str_contains($r['html'], 'href="https://e.com/?a=1&amp;b=2"') && str_contains($r['html'], '<img src="/upload/a.png"')),
        '没有广告：不输出任何标签和样式' => array('page' => $adList, 'vars' => array('k' => 0, 'adlist' => array()), 'ok' => static fn($r) => !str_contains($r['html'], 'nn-ad') && !str_contains($r['html'], '<style') && str_contains($r['html'], '<main class="">')),
        '开启一级压缩：片段完整' => array('page' => 't/html/107_list.html', 'conf' => array('compress' => 1), 'put' => array('t/html/107_list.html' => $adMain), 'ok' => static fn($r) => $adAuto($r) && str_contains($r['code'], 'calc(100% + .02px)')),
        '开启二级压缩：片段完整' => array('page' => 't/html/108_list.html', 'conf' => array('compress' => 2), 'put' => array('t/html/108_list.html' => $adMain), 'ok' => static fn($r) => $adAuto($r) && str_contains($r['code'], 'calc(100% + .02px)')),
    );
    // 13 种内容页及其定制 id、设备前缀都会插入；其他页面即使有 <main> 也不插
    foreach (array_merge(array_diff($adPages, array('list')), array('12_list', 'm.list', 'pad.index', '12_m.video')) as $page) {
        $adCases["内容页 {$page}.html：插入"] = array('page' => "t/html/{$page}.html", 'put' => array("t/html/{$page}.html" => $adMain), 'ok' => $adAuto);
    }
    foreach (array('t/html/404.html', 't/html/message.html', 't/html/danmu.html', 't/html/my_list.html', 't/html/lists.html', 't/html/public/list.html', 't/html/user/index.html', 't/html/a/b/index.html', 'user/html/index.html') as $page) {
        $adCases["非内容页 {$page}：不插入"] = array('page' => $page, 'put' => array($page => $adMain), 'ok' => static fn($r) => '' === $r['ad'] && $adNone($r));
    }
    $adCases['主题广告位检测：三类页面数量与实际一致'] = array('status' => 1, 'ok' => static fn($r) => array('native' => 3, 'auto' => 21, 'none' => array('106_list.html')) === $r);

    if (!function_exists('proc_open')) {
        echo "  [skip] 当前环境禁用了 proc_open，以下 " . count($adCases) . " 项没有运行\n";
    } else {
        $adSite = $tmpCompileDir . 'ad_site';
        mkdir($adSite, 0700);
        file_put_contents($tmpCompileDir . 'ad_runner.php', $adRunner);
        $proc = proc_open(array(PHP_BINARY, $tmpCompileDir . 'ad_runner.php', $ROOT . '/core', $adSite), array(array('pipe', 'r'), array('pipe', 'w'), array('redirect', 1)), $pipes);
        fwrite($pipes[0], (string)json_encode(array_map(static fn($c) => array_diff_key($c, array('ok' => 1)), $adCases)));
        fclose($pipes[0]);
        $adOut = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($proc);
        $adRes = json_decode($adOut, true);
        if (!is_array($adRes)) echo '  子进程没有正常结束：' . substr($adOut, 0, 800) . "\n";
        foreach ($adCases as $name => $case) ad_check($name, isset($adRes[$name]) && $case['ok']($adRes[$name]), $fail, $pass);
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
