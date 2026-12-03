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

echo "\nRESULT: pass={$pass} fail={$fail}\n";
exit($fail === 0 ? 0 : 1);
