<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
/**
 * NiuNiuCMS 静态代码守卫（纯 PHP CLI，零外部依赖；不随发布包打包）
 *
 * 用法：
 *   php tools/code_guard.php            # 按基线校验（超限或触犯零容忍规则返回非 0）
 *   php tools/code_guard.php --verbose  # 打印每条命中明细
 *   php tools/code_guard.php --strict   # 忽略基线，所有规则均按 0 容忍校验
 */
error_reporting(E_ALL & ~E_DEPRECATED);

$ROOT = dirname(__DIR__);
$verbose = in_array('--verbose', $argv, true) || in_array('-v', $argv, true);
$strict = in_array('--strict', $argv, true);

// 棘轮基线（只能随清理往下压，禁止往上调；0 = 零容忍硬规则）
$BUDGETS = array(
    'php-syntax'                       => 0,
    'trait-constant'                   => 0,   // trait 常量需 PHP 8.2+，本项目最低 8.0
    'unserialize-unsafe'               => 0,
    'e-user-error'                     => 0,
    'host-abs-path'                    => 0,
    'model-sentinel-sync'              => 0,
    'select-star'                      => 0,   // 已清零（Step 4）
    'dead-cache-config'                => 0,   // 已清零（Step 2）
    'app-mirror-keys-sync'             => 0,   // 已清零（Step 2）
    'orphan-docblock'                  => 0,   // 已清零（Step 2）
    'inline-https-fallback'            => 0,   // 已清零（Step 2）
    'hardcoded-runtime-config'         => 0,   // 已清零（Step 3）
    'deprecated-model-call-in-service' => 0,   // 已清零（Step 3）
    'core-service-message-exit'        => 0,   // 采集/内容/队列/配置/运维/设置/回收站/任务核心 Service 零容忍 message() 硬退出
    'discarded-bull-token-set'         => 0,   // 禁止丢弃 bull_token_set() 返回值（防隐式写入/24 槽 LRU 挤出/前后端 scene 漂移）
    'double-urlencode-pagination'      => 0,   // 禁止给 url($route, $extra) 再手动 urlencode（http_build_query 会双重编码 %25）
    'admin-get-form-missing-route'     => 0,   // 后台 <form method="get"> 必须提交到 admin_entry 且带 hidden name="0"（防 action 查询串丢失跳回首页）
    'service-missing-return-type'      => 289, // 棘轮上限（479 -> 411 -> 295 -> 289，只减不增）
    'service-message-exit'             => 174, // 棘轮上限（230 -> 193 -> 180 -> 174，只减不增）
);

$findings = array();
foreach ($BUDGETS as $rule => $_) {
    $findings[$rule] = array();
}

function guard_add(array &$findings, string $rule, string $file, int $line, string $detail): void
{
    $findings[$rule][] = array('file' => $file, 'line' => $line, 'detail' => $detail);
}

// 收集需要扫描的 PHP 文件
$phpFiles = array();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT, FilesystemIterator::SKIP_DOTS));
foreach ($it as $entry) {
    if (!$entry->isFile()) continue;
    $rel = str_replace('\\', '/', substr($entry->getPathname(), strlen($ROOT) + 1));
    if (preg_match('#^(\.git|runtime|data|upload|vendor|node_modules|tools|static|template/[^/]+/libs|\.skills)/#', $rel)) {
        continue;
    }
    if (preg_match('#\.php$#i', $rel)) {
        $phpFiles[$rel] = $entry->getPathname();
    }
}
ksort($phpFiles);

// 1. 收集 core/model/*.php 中 @deprecated 标记的函数名，并校验语法
$deprecatedModelFuncs = array();
$modelDefinedSymbols = array(); // basename => ['funcs'=>[lower=>true], 'classes'=>[lower=>true]]
$tokenCache = array();
$codeCache = array();

foreach ($phpFiles as $rel => $abs) {
    $code = file_get_contents($abs);
    if ($code === false) continue;
    $codeCache[$rel] = $code;
    try {
        $tokens = token_get_all($code, TOKEN_PARSE);
    } catch (\ParseError $e) {
        guard_add($findings, 'php-syntax', $rel, $e->getLine(), $e->getMessage());
        continue;
    }
    $tokenCache[$rel] = $tokens;

    // trait 内定义常量在 PHP 8.0/8.1 上是编译期致命错误（8.2 才支持），高版本 lint 查不出来
    $traitPending = false;
    $traitDepth = null;
    $depth = 0;
    foreach ($tokens as $tk) {
        if ($tk === '{' || (is_array($tk) && in_array($tk[0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true))) {
            $depth++;
            if ($traitPending) { $traitDepth = $depth; $traitPending = false; }
        } elseif ($tk === '}') {
            if ($traitDepth === $depth) $traitDepth = null;
            $depth--;
        } elseif (is_array($tk) && $tk[0] === T_TRAIT) {
            $traitPending = true;
        } elseif (is_array($tk) && $tk[0] === T_CONST && $traitDepth !== null && $depth === $traitDepth) {
            guard_add($findings, 'trait-constant', $rel, $tk[2], 'trait 常量需 PHP 8.2+，请移到使用该 trait 的类');
        }
    }

    if (preg_match('#^core/model/([^/]+)\.php$#', $rel, $mm)) {
        $base = $mm[1] . '.php';
        // 仅当文件级头注释（/** ... */ 或 // @deprecated 兼容壳）声明整文件转发时，才把整文件函数视为已废弃
        $head = substr($code, 0, 800);
        $fileHasDeprecatedHeader = (
            preg_match('#/\*\*[^*]*\*+(?:[^/*][^*]*\*+)*/#s', $head, $hm)
            && strpos($hm[0], '@deprecated') !== false
            && strpos($hm[0], '全部函数转发') !== false
        ) || (bool)preg_match('#^<\?php\s*//\s*@deprecated\s+兼容壳#m', $head);
        $modelDefinedSymbols[$base] = array('funcs' => array(), 'classes' => array());
        $braceDepth = 0;
        $lastDoc = '';
        for ($i = 0, $n = count($tokens); $i < $n; $i++) {
            $t = $tokens[$i];
            if ($t === '{') { $braceDepth++; continue; }
            if ($t === '}') { $braceDepth = max(0, $braceDepth - 1); continue; }
            if (!is_array($t)) continue;
            if ($t[0] === T_DOC_COMMENT) {
                $lastDoc = $t[1];
                continue;
            }
            if ($t[0] === T_CLASS && $braceDepth === 0) {
                for ($j = $i + 1; $j < $n; $j++) {
                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                        $modelDefinedSymbols[$base]['classes'][strtolower($tokens[$j][1])] = true;
                        break;
                    }
                }
                $lastDoc = '';
            } elseif ($t[0] === T_FUNCTION && $braceDepth === 0) {
                for ($j = $i + 1; $j < $n; $j++) {
                    if ($tokens[$j] === '(') break;
                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                        $fn = $tokens[$j][1];
                        $modelDefinedSymbols[$base]['funcs'][strtolower($fn)] = true;
                        if ($fileHasDeprecatedHeader || strpos($lastDoc, '@deprecated') !== false) {
                            $deprecatedModelFuncs[strtolower($fn)] = $rel . ':' . $fn;
                        }
                        break;
                    }
                }
                $lastDoc = '';
            } elseif (!in_array($t[0], array(T_WHITESPACE, T_COMMENT), true)) {
                $lastDoc = '';
            }
        }
    }
}

// 2. 逐文件规则扫描
$runtimeCfgFiles = array('config.php', 'database.php', 'domain.php', 'install.lock', 'throttle.php', 'site.php');
$runtimeCfgWhitelist = array(
    'core/paths.php'                                    => true,
    'core/core.php'                                     => true, // nncms_runtime_path 不可用时的启动兜底
    'core/lib/core.php'                                 => true, // nncms_runtime_path 不可用时的启动兜底
    'core/app/Service/System/MiddlewarePipelineService.php' => true, // nncms_runtime_path 不可用时的兜底
    'index.php'                                         => true, // 安装锁旧路径兼容搬迁
);

$serviceMethodsTotal = 0;
$serviceMethodsNoReturn = 0;
$serviceMethodsUntypedParam = 0;
$serviceStrictFiles = 0;
$serviceFilesTotal = 0;

foreach ($phpFiles as $rel => $abs) {
    if (!isset($tokenCache[$rel])) continue;
    $code = $codeCache[$rel];
    $tokens = $tokenCache[$rel];
    $n = count($tokens);
    $isService = (strpos($rel, 'core/app/Service/') === 0);

    // 2a. 本机绝对路径泄漏检测
    if (preg_match_all('#([A-Za-z]:\\\\(?:Users|ant|xampp|wamp|phpstudy|laragon)\\\\|/mnt/[a-z]/|/Users/[A-Za-z0-9._-]+/|/home/[A-Za-z0-9._-]+/|(?<![A-Za-z0-9_])/root/)#i', $code, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as $hit) {
            $line = substr_count(substr($code, 0, $hit[1]), "\n") + 1;
            guard_add($findings, 'host-abs-path', $rel, $line, '发现本机绝对路径: ' . $hit[0]);
        }
    }

    // 2b. function_exists('http_is_https') 内联回退副本 & 分页参数双重 urlencode 检测
    if (preg_match_all('/function_exists\s*\(\s*[\'"]http_is_https[\'"]\s*\)/', $code, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as $hit) {
            $line = substr_count(substr($code, 0, $hit[1]), "\n") + 1;
            guard_add($findings, 'inline-https-fallback', $rel, $line, '重复内联 function_exists(http_is_https) 回退');
        }
    }
    if (preg_match_all('/(?:^\s*[^\/\*\#\n]*\$extra\s*\[[^\]]+\]\s*=\s*(?:raw)?urlencode\s*\(|\burl\s*\([^;\n]*=>\s*(?:raw)?urlencode\s*\()/im', $code, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as $hit) {
            $line = substr_count(substr($code, 0, $hit[1]), "\n") + 1;
            guard_add($findings, 'double-urlencode-pagination', $rel, $line, '传给 url() 的 $extra 禁止手动 urlencode（会导致 http_build_query 双重编码）');
        }
    }

    // 2c. 逐 token 扫描
    $seenNonHeaderCode = false;
    $firstDocSkipped = false;
    $declKeywords = array(
        T_FUNCTION, T_CLASS, T_INTERFACE, T_TRAIT, T_CONST,
        T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL, T_VAR,
    );
    if (defined('T_ENUM')) $declKeywords[] = T_ENUM;
    if (defined('T_READONLY')) $declKeywords[] = T_READONLY;
    if (defined('T_ATTRIBUTE')) $declKeywords[] = T_ATTRIBUTE;

    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if (!is_array($t)) continue;
        $id = $t[0];
        $text = $t[1];
        $line = $t[2];

        // E_USER_ERROR 禁用
        if ($id === T_STRING && strcasecmp($text, 'E_USER_ERROR') === 0) {
            guard_add($findings, 'e-user-error', $rel, $line, '禁止使用 PHP 8.4 已弃用的 E_USER_ERROR');
        }

        // unserialize 安全检查（必须显式传 allowed_classes）
        if ($id === T_STRING && strcasecmp($text, 'unserialize') === 0) {
            // 排除函数定义、方法调用 ->unserialize / ::unserialize
            $prevSig = null;
            for ($p = $i - 1; $p >= 0; $p--) {
                if (is_array($tokens[$p]) && in_array($tokens[$p][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) continue;
                $prevSig = $tokens[$p];
                break;
            }
            $nextSig = null;
            for ($q = $i + 1; $q < $n; $q++) {
                if (is_array($tokens[$q]) && in_array($tokens[$q][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) continue;
                $nextSig = $tokens[$q];
                break;
            }
            $isMethodOrDef = is_array($prevSig) && in_array($prevSig[0], array(T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON), true);
            if (!$isMethodOrDef && $nextSig === '(') {
                // 扫描到匹配的右括号
                $depth = 0;
                $callBuf = '';
                for ($q = $i + 1; $q < $n; $q++) {
                    $tok = $tokens[$q];
                    $s = is_array($tok) ? $tok[1] : $tok;
                    $callBuf .= $s;
                    if ($s === '(') $depth++;
                    elseif ($s === ')') {
                        $depth--;
                        if ($depth <= 0) break;
                    }
                }
                if (stripos($callBuf, 'allowed_classes') === false) {
                    guard_add($findings, 'unserialize-unsafe', $rel, $line, 'unserialize() 缺少 allowed_classes 选项');
                }
            }
        }

        // SELECT * FROM 检查（仅字符串常量中的 SQL 语句）
        if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
            if (preg_match('/\bSELECT\s+\*\s+FROM\b/i', $text)) {
                guard_add($findings, 'select-star', $rel, $line, 'SQL 禁止使用 SELECT * FROM');
            }
            // 硬编码 core/config/<runtime> 路径检查
            if (!isset($runtimeCfgWhitelist[$rel]) && preg_match('#core/config/(' . implode('|', array_map(function ($x) { return preg_quote($x, '#'); }, $runtimeCfgFiles)) . ')#', $text, $cm)) {
                // 跳过纯错误提示文本里同时提到 data/ 的友好提示
                if (strpos($text, 'data/') === false) {
                    guard_add($findings, 'hardcoded-runtime-config', $rel, $line, '硬编码运行期路径/文案: core/config/' . $cm[1]);
                }
            }
        }

        // 孤儿 docblock 检测
        if ($id === T_DOC_COMMENT) {
            // 首个文件头 docblock 跳过
            if (!$seenNonHeaderCode && !$firstDocSkipped) {
                $firstDocSkipped = true;
                continue;
            }
            // 跳过单行内联 /** @var ... */ 类型注解（通常紧跟变量赋值）
            if (strpos($text, "\n") === false && strpos($text, '@var ') !== false) {
                continue;
            }
            // 找下一个非空白、非普通注释 token
            $nextTok = null;
            for ($q = $i + 1; $q < $n; $q++) {
                if (is_array($tokens[$q]) && in_array($tokens[$q][0], array(T_WHITESPACE, T_COMMENT), true)) continue;
                $nextTok = $tokens[$q];
                break;
            }
            $nextIsDecl = is_array($nextTok) && in_array($nextTok[0], $declKeywords, true);
            if (!$nextIsDecl) {
                $nextIsDoc = is_array($nextTok) && $nextTok[0] === T_DOC_COMMENT;
                $looksLikeFuncDoc = (bool)preg_match('/@(param|return|deprecated)\b|转发\s+[A-Z]\w+::/u', $text);
                if ($nextIsDoc || $looksLikeFuncDoc) {
                    $firstLine = trim(str_replace(array('/**', '*/', '*'), '', strtok($text, "\n")));
                    guard_add($findings, 'orphan-docblock', $rel, $line, '孤儿 docblock（无紧邻函数/类声明）: ' . mb_substr($firstLine, 0, 60));
                }
            }
        } elseif (!in_array($id, array(T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_NAMESPACE, T_USE, T_DECLARE), true)) {
            $seenNonHeaderCode = true;
        }

        // 禁止丢弃 bull_token_set() 返回值（防多余 LRU 写入或与视图 token 脱节）
        if ($id === T_STRING && strcasecmp($text, 'bull_token_set') === 0) {
            $prevSig = null;
            for ($p = $i - 1; $p >= 0; $p--) {
                if (is_array($tokens[$p]) && in_array($tokens[$p][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) continue;
                $prevSig = $tokens[$p];
                break;
            }
            $nextSig = null;
            for ($q = $i + 1; $q < $n; $q++) {
                if (is_array($tokens[$q]) && in_array($tokens[$q][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) continue;
                $nextSig = $tokens[$q];
                break;
            }
            $isStandaloneCall = ($nextSig === '(')
                && (in_array($prevSig, array(';', '{', '}'), true)
                    || (is_array($prevSig) && in_array($prevSig[0], array(T_OPEN_TAG, T_LOGICAL_AND, T_BOOLEAN_AND, T_LOGICAL_OR, T_BOOLEAN_OR), true)));
            if ($isStandaloneCall) {
                guard_add($findings, 'discarded-bull-token-set', $rel, $line, 'bull_token_set() 返回值被丢弃，请直接赋值给 safe_token 变量或删除冗余调用');
            }
        }

        // Service 层专属检查：调用 @deprecated model 函数 & message() 硬退出
        if ($isService && $id === T_STRING) {
            $lower = strtolower($text);
            $prevSig = null;
            for ($p = $i - 1; $p >= 0; $p--) {
                if (is_array($tokens[$p]) && in_array($tokens[$p][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) continue;
                $prevSig = $tokens[$p];
                break;
            }
            $nextSig = null;
            for ($q = $i + 1; $q < $n; $q++) {
                if (is_array($tokens[$q]) && in_array($tokens[$q][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) continue;
                $nextSig = $tokens[$q];
                break;
            }
            $isPlainFuncCall = ($nextSig === '(')
                && !(is_array($prevSig) && in_array($prevSig[0], array(T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW), true));
            if ($isPlainFuncCall) {
                if (isset($deprecatedModelFuncs[$lower])) {
                    guard_add($findings, 'deprecated-model-call-in-service', $rel, $line, $text . '() -> ' . $deprecatedModelFuncs[$lower]);
                }
                if ($lower === 'message') {
                    guard_add($findings, 'service-message-exit', $rel, $line, 'Service 内直接调用 message() 硬退出');
                    $isCoreNoExit = (strpos($rel, 'core/app/Service/Collection/') === 0)
                        || (strpos($rel, 'core/app/Service/Content/') === 0)
                        || (strpos($rel, 'core/app/Service/Admin/Traits/SetManage') === 0)
                        || in_array($rel, array(
                            'core/app/Service/Admin/ConfigRuntimeService.php',
                            'core/app/Service/Admin/ConfigBootstrapService.php',
                            'core/app/Service/Admin/SystemMaintenanceService.php',
                            'core/app/Service/Admin/SetManageService.php',
                            'core/app/Service/Admin/PlayerConfigService.php',
                            'core/app/Service/Admin/RecycleManageService.php',
                            'core/app/Service/Admin/TaskManageService.php',
                            'core/app/Service/System/TaskQueueService.php',
                            'core/app/Service/System/CloudOpsService.php',
                            'core/app/Service/System/ElasticService.php',
                            'core/app/Service/System/StorageService.php',
                        ), true);
                    if ($isCoreNoExit) {
                        guard_add($findings, 'core-service-message-exit', $rel, $line, '核心/批处理/队列 Service 禁止直接 message() 硬退出（会绕过锁释放与事务回滚）');
                    }
                }
            }
        }
    }

    // 2d. Service 类型覆盖率统计
    if ($isService) {
        $serviceFilesTotal++;
        if (preg_match('/declare\s*\(\s*strict_types\s*=\s*1\s*\)/', $code)) {
            $serviceStrictFiles++;
        }
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || $t[0] !== T_FUNCTION) continue;
            // 必须是类/Trait 方法（跳过闭包：紧跟 '(' 的是匿名函数）
            $j = $i + 1;
            while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
            if ($j >= $n || $tokens[$j] === '(') continue;
            $fnName = is_array($tokens[$j]) ? $tokens[$j][1] : '';
            if (strpos($fnName, '__') === 0) continue; // 构造/魔术方法无返回类型
            $serviceMethodsTotal++;

            // 定位参数列表 (...)
            while ($j < $n && $tokens[$j] !== '(') $j++;
            $pStart = $j + 1;
            $depth = 1;
            $j++;
            $paramTokens = array();
            while ($j < $n && $depth > 0) {
                if ($tokens[$j] === '(') $depth++;
                elseif ($tokens[$j] === ')') {
                    $depth--;
                    if ($depth === 0) break;
                }
                $paramTokens[] = $tokens[$j];
                $j++;
            }
            $pEnd = $j; // 指向 ')'

            // 检查参数是否有未标注类型的变量
            $hasUntyped = false;
            $inDefault = false;
            $sawTypeBeforeVar = false;
            $subDepth = 0;
            foreach ($paramTokens as $pt) {
                if ($pt === '(' || $pt === '[') { $subDepth++; continue; }
                if ($pt === ')' || $pt === ']') { $subDepth--; continue; }
                if ($subDepth > 0) continue;
                if ($pt === ',') {
                    $inDefault = false;
                    $sawTypeBeforeVar = false;
                    continue;
                }
                if ($pt === '=') { $inDefault = true; continue; }
                if ($inDefault) continue;
                if (is_array($pt)) {
                    if ($pt[0] === T_VARIABLE) {
                        if (!$sawTypeBeforeVar) $hasUntyped = true;
                    } elseif (in_array($pt[0], array(T_STRING, T_ARRAY, T_CALLABLE, T_NS_SEPARATOR), true)
                        || (defined('T_NAME_QUALIFIED') && $pt[0] === T_NAME_QUALIFIED)
                        || (defined('T_NAME_FULLY_QUALIFIED') && $pt[0] === T_NAME_FULLY_QUALIFIED)) {
                        $sawTypeBeforeVar = true;
                    }
                } elseif ($pt === '?' || $pt === '|') {
                    $sawTypeBeforeVar = true;
                }
            }
            if ($hasUntyped) $serviceMethodsUntypedParam++;

            // 检查 ')' 到 '{' 或 ';' 之间是否有 ':' 返回类型
            $hasReturnType = false;
            for ($k = $pEnd + 1; $k < $n; $k++) {
                if ($tokens[$k] === '{' || $tokens[$k] === ';') break;
                if ($tokens[$k] === ':') { $hasReturnType = true; break; }
            }
            if (!$hasReturnType) {
                $serviceMethodsNoReturn++;
                guard_add($findings, 'service-missing-return-type', $rel, $t[2], $fnName . '() 缺少返回类型声明');
            }
        }
    }
}

// 3. 专项架构不变量检查
// 3a. index.inc.php $model_sentinels 与 core/model/*.php 定义同步检查
if (isset($codeCache['index.inc.php']) && preg_match('/\$model_sentinels\s*=\s*array\s*\((.*?)\);/s', $codeCache['index.inc.php'], $sm)) {
    if (preg_match_all("/'([^']+\\.php)'\\s*=>\\s*(array\\([^)]+\\)|'[^']+')/", $sm[1], $pairs, PREG_SET_ORDER)) {
        foreach ($pairs as $pair) {
            $mFile = $pair[1];
            preg_match_all("/'([^']+)'/", $pair[2], $syms);
            foreach ($syms[1] as $sym) {
                $isClass = (strpos($sym, 'class:') === 0);
                $name = strtolower($isClass ? substr($sym, 6) : $sym);
                $bucket = $isClass ? 'classes' : 'funcs';
                if (empty($modelDefinedSymbols[$mFile][$bucket][$name])) {
                    guard_add($findings, 'model-sentinel-sync', 'index.inc.php', 40, "哨兵 {$mFile} => {$sym} 在 core/model/{$mFile} 中不存在");
                }
            }
        }
    }
}

// 3b. App::MIRROR_KEYS 与 App::migrateFromServer() 同步检查
if (isset($codeCache['core/App.php'])) {
    $appCode = $codeCache['core/App.php'];
    if (preg_match('/const\s+MIRROR_KEYS\s*=\s*(?:array\s*\((.*?)\)|\[(.*?)\])\s*;/s', $appCode, $mk)
        && preg_match('/function\s+migrateFromServer\s*\(\)\s*:\s*void\s*\{(.*?)\}/s', $appCode, $mf)) {
        if (strpos($mf[1], 'self::MIRROR_KEYS') === false) {
            $mkBody = $mk[1] !== '' ? $mk[1] : ($mk[2] ?? '');
            preg_match_all("/'([^']+)'/", $mkBody, $mirrorKeys);
            preg_match_all("/'([^']+)'/", $mf[1], $migratedKeys);
            $missing = array_diff($mirrorKeys[1], $migratedKeys[1]);
            if (!empty($missing)) {
                guard_add($findings, 'app-mirror-keys-sync', 'core/App.php', 96, 'migrateFromServer() 缺少 MIRROR_KEYS 中的键: ' . implode(', ', $missing));
            }
        }
    }
}

// 3c. 安装器 & 默认配置的死缓存层检查（禁止 yac；memcached 必须带 cachepre）
foreach (array('core/config/config.default.php', 'core/install/index.php') as $cfgPath) {
    if (!isset($codeCache[$cfgPath])) continue;
    $lines = explode("\n", $codeCache[$cfgPath]);
    foreach ($lines as $idx => $ln) {
        if (preg_match("/'driver'\s*=>\s*'yac'/", $ln)) {
            guard_add($findings, 'dead-cache-config', $cfgPath, $idx + 1, "已移除的死缓存层 'yac' 仍残留在配置模板中");
        }
        if (preg_match("/'driver'\s*=>\s*'memcached'/", $ln) && strpos($ln, 'cachepre') === false) {
            guard_add($findings, 'dead-cache-config', $cfgPath, $idx + 1, 'memcached 层配置缺少 cachepre（多站共享 memcached 会串键）');
        }
    }
}

// 3d. 后台模板 <form method="get"> 路由段检查（H-17 防回归：HTML GET 表单会丢弃 action 中的查询串）
foreach ((array)@glob($ROOT . '/core/admin/html/*.html') as $admHtml) {
    $html = @file_get_contents($admHtml);
    if (!is_string($html) || $html === '') continue;
    $relHtml = str_replace('\\', '/', substr($admHtml, strlen($ROOT) + 1));
    if (preg_match_all('#<form\b([^>]*)>(.*?)</form>#is', $html, $fms, PREG_OFFSET_CAPTURE)) {
        foreach ($fms[0] as $idx => $fullMatch) {
            $attrs = $fms[1][$idx][0];
            $body = $fms[2][$idx][0];
            if (!preg_match('#\bmethod\s*=\s*["\']?get\b#i', $attrs)) continue;
            $lineNo = substr_count(substr($html, 0, $fullMatch[1]), "\n") + 1;
            $usesUrlAction = (bool)preg_match('#\baction\s*=\s*["\'][^"\']*url\s*\(#i', $attrs);
            $hasRouteInput = (bool)preg_match('#<input\b[^>]*\bname\s*=\s*["\']0["\']#i', $body);
            if ($usesUrlAction || !$hasRouteInput) {
                guard_add($findings, 'admin-get-form-missing-route', $relHtml, $lineNo, '后台 GET 表单缺少 hidden name="0" 路由段或 action 含 url() 查询串');
            }
        }
    }
}

// 4. 汇总输出
echo "=== NiuNiuCMS Code Guard (" . count($phpFiles) . " PHP files) ===\n";
$failed = 0;
foreach ($BUDGETS as $rule => $budget) {
    $count = count($findings[$rule]);
    $limit = $strict ? 0 : $budget;
    $ok = ($count <= $limit);
    if (!$ok) $failed++;
    $status = $ok ? 'PASS' : 'FAIL';
    $note = ($limit > 0 && $count < $limit) ? "  (可收紧基线至 {$count})" : '';
    echo sprintf("  [%s] %-34s count=%-4d budget=%-4d%s\n", $status, $rule, $count, $limit, $note);
    if (!$ok || ($verbose && $count > 0)) {
        $show = $verbose ? $findings[$rule] : array_slice($findings[$rule], 0, 20);
        foreach ($show as $item) {
            echo sprintf("         - %s:%d  %s\n", $item['file'], $item['line'], $item['detail']);
        }
        if (!$verbose && $count > 20) {
            echo sprintf("         ... 另有 %d 条（使用 --verbose 查看全部）\n", $count - 20);
        }
    }
}

echo sprintf(
    "\nService 类型指标 (%d files, %d methods): strict_types=%d/%d, 缺返回类型=%d (%.1f%%), 含无类型参数=%d (%.1f%%)\n",
    $serviceFilesTotal,
    $serviceMethodsTotal,
    $serviceStrictFiles,
    $serviceFilesTotal,
    $serviceMethodsNoReturn,
    $serviceMethodsTotal > 0 ? ($serviceMethodsNoReturn * 100.0 / $serviceMethodsTotal) : 0,
    $serviceMethodsUntypedParam,
    $serviceMethodsTotal > 0 ? ($serviceMethodsUntypedParam * 100.0 / $serviceMethodsTotal) : 0
);

if ($failed > 0) {
    echo "\ncode_guard: FAILED ({$failed} 条规则超限)\n";
    exit(1);
}
echo "\ncode_guard: OK\n";
exit(0);
