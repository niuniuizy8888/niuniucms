<?php
/**
 * File 函数
 * 从 misc.php 拆分
 */

/**
 * HTTP GET请求（自动选择curl或file_get_contents）
 * @param string $url 请求地址
 * @param string $cookie Cookie字符串
 * @param int $timeout 超时时间（秒）
 */
// 安全请求一个 URL
// ini_set('default_socket_timeout', 60);
// 将变量写入到文件，根据后缀判断文件格式，先备份，再写入，写入失败，还原备份
// ============================================================================
// [FILE] 文件操作函数
// ============================================================================

function file_replace_var($filepath, $replace = array(), $pretty = FALSE)
{
    $ext = file_ext($filepath);
    if ('php' !== $ext && 'js' !== $ext && 'json' !== $ext) {
        return FALSE;
    }

    // 跨进程互斥锁：串行化同一配置文件的 读→合并→写 周期，防止并发覆盖丢失更新
    $lockDir = defined('APP_PATH') ? (APP_PATH . 'runtime/tmp/') : (rtrim(sys_get_temp_dir(), '/\\') . '/');
    if (!is_dir($lockDir)) {
        @mkdir($lockDir, 0755, true);
        if (defined('APP_PATH') && function_exists('ensure_dir_deny_htaccess')) {
            ensure_dir_deny_htaccess($lockDir);
        }
    }
    $real = @realpath($filepath);
    $lockPath = $lockDir . 'file_replace_' . sha1($real !== FALSE ? $real : $filepath) . '.lock';
    $lockFp = @fopen($lockPath, 'cb');
    $locked = false;
    if ($lockFp) {
        $locked = @flock($lockFp, LOCK_EX);
    }

    try {
        clearstatcache(true, $filepath);
        if ('php' == $ext) {
            if (!is_file($filepath) || !is_readable($filepath)) return FALSE;
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($filepath, true);
            }
            $arr = include $filepath;
            if (!is_array($arr)) return FALSE;
            $arr = array_merge($arr, $replace);
            $s = "<?php\r\nreturn " . var_export($arr, true) . ";\r\n?>";
            $bak = $filepath . '.bak.' . getmypid() . '.' . bin2hex(random_bytes(6));
            $hasBak = xn_copy($filepath, $bak);
            $r = file_put_contents_try($filepath, $s);
            if ($r != strlen($s)) {
                if ($hasBak) {
                    xn_copy($bak, $filepath);
                    @unlink($bak);
                }
                return FALSE;
            }
            if ($hasBak) @unlink($bak);
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($filepath, true);
            }
            return $r;
        } else {
            $s = file_get_contents_try($filepath);
            $arr = xn_json_decode($s);
            if (empty($arr)) return FALSE;
            $arr = array_merge($arr, $replace);
            $s = xn_json_encode($arr, $pretty);
            $bak = $filepath . '.bak.' . getmypid() . '.' . bin2hex(random_bytes(6));
            $hasBak = xn_copy($filepath, $bak);
            $r = file_put_contents_try($filepath, $s);
            if ($r != strlen($s)) {
                if ($hasBak) {
                    xn_copy($bak, $filepath);
                    @unlink($bak);
                }
                return FALSE;
            }
            if ($hasBak) @unlink($bak);
            return $r;
        }
    } finally {
        if ($lockFp) {
            if ($locked) @flock($lockFp, LOCK_UN);
            @fclose($lockFp);
        }
    }
}

/**
 * 带重试的二进制读文件：最多 $times 次 fopen，失败每次 sleep(1)（⚠ 渲染期不要调，会阻塞 FPM worker）。
 * 一次 fread 读完 filesize() 报告的字节数；空文件直接返回 ''（不报错）。
 * 与 file_get_contents() 的差别只在重试与显式 open/read，不做 filesize 上限保护 ⇒ 大文件照样整包入内存。
 * @param string $file  文件路径
 * @param int    $times 尝试次数（默认 3；传 1 即不重试）
 * @return string|FALSE 文件内容（'' 表示空文件）；$times 次都没打开成功返回 FALSE
 */
function file_get_contents_try($file, $times = 3)
{
    while ($times-- > 0) {
        $fp = fopen($file, 'rb');
        if ($fp) {
            $size = filesize($file);
            if (0 == $size) {
                fclose($fp);
                return '';
            }
            $s = fread($fp, $size);
            fclose($fp);
            return $s;
        } else {
            sleep(1);
        }
    }
    return FALSE;
}

/**
 * 原子安全写文件（本项目所有配置/编译产物落盘的统一入口）：
 * 目录缺失先递归 mkdir ⇒ 写 `原名.tmp.<pid>.<随机>` 临时文件（排他锁 flock LOCK_EX）⇒ rename 到位，
 * rename 失败退化为 xn_copy + unlink 临时文件。失败重试 $times 次，每次 sleep(1)。
 * 关键语义：返回值是**写入字节数**而非布尔，所以调用方按 `$r != strlen($s)` 判失败（见 file_replace_var）；
 * 目标不可写/rename 与 copy 都失败 ⇒ FALSE。临时文件名带 pid+随机数，避免并发写同一目标互相踩。
 * @param string $file  目标路径
 * @param string $s     写入内容
 * @param int    $times 尝试次数（默认 3）
 * @return int|FALSE 成功=fwrite 写入字节数；失败=FALSE
 */
function file_put_contents_try($file, $s, $times = 3)
{
    while ($times-- > 0) {
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $tmp = $file . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(6));
        $fp = fopen($tmp, 'wb');
        if ($fp && flock($fp, LOCK_EX)) {
            $n = fwrite($fp, $s);
            fflush($fp);
            version_compare(PHP_VERSION, '5.3.2', '>=') and flock($fp, LOCK_UN);
            fclose($fp);
            $ok = @rename($tmp, $file);
            if (!$ok) {
                $ok = xn_copy($tmp, $file);
                @unlink($tmp);
            }
            clearstatcache();
            return $ok ? $n : FALSE;
        } else {
            $fp && fclose($fp);
            @unlink($tmp);
            sleep(1);
        }
    }
    return FALSE;
}


// 文件后缀名，不包含 .
function file_ext($filename, $max = 16)
{
    $ext = strtolower(substr(strrchr($filename, '.'), 1));
    $ext = xn_urlencode($ext);
    strlen($ext) > $max and $ext = substr($ext, 0, $max);
    if (!preg_match('#^\w+$#', $ext)) $ext = 'attach';
    return $ext;
}

// 获取路径中的文件名（兼容无斜杠裸文件名与反斜杠路径）
function file_name($path)
{
    $norm = str_replace('\\', '/', (string)$path);
    $pos = strrpos($norm, '/');
    return $pos === false ? $norm : substr($norm, $pos + 1);
}

// 递归遍历目录
function glob_recursive($pattern, $flags = 0)
{
    $files = glob($pattern, $flags);
    if (!is_array($files)) $files = array();
    $dirs = glob(dirname($pattern) . '/*', GLOB_ONLYDIR | GLOB_NOSORT);
    if (is_array($dirs)) {
        foreach ($dirs as $dir) {
            if (is_link($dir)) continue;
            $files = array_merge($files, glob_recursive($dir . '/' . basename($pattern), $flags));
        }
    }
    return $files;
}

// 递归删除目录，这个函数比较危险，传参一定要小心
function rmdir_recusive($dir, $keepdir = 0)
{
    if ('/' == $dir || './' == $dir || '../' == $dir) return FALSE; // 不允许删除根目录，避免程序意外删除数据。
    if (!is_dir($dir) || is_link($dir)) return FALSE;
    '/' != substr($dir, -1) and $dir .= '/';
    $files = glob($dir . '*'); // +glob($dir.'.*')
    if (!is_array($files)) $files = array();
    $hidden = glob($dir . '.*');
    if (is_array($hidden)) {
        foreach ($hidden as $v) {
            if (substr($v, -1) != '.' && substr($v, -2) != '..') $files[] = $v;
        }
    }
    $filearr = $dirarr = array();
    if ($files) {
        foreach ($files as $file) {
            if (!is_link($file) && is_dir($file)) {
                $dirarr[] = $file;
            } else {
                $filearr[] = $file;
            }
        }
    }
    if ($filearr) {
        foreach ($filearr as $file) {
            xn_unlink($file);
        }
    }
    if ($dirarr) {
        foreach ($dirarr as $file) {
            rmdir_recusive($file);
        }
    }
    if (!$keepdir) xn_rmdir($dir);
    return TRUE;
}

/**
 * 安全 copy()：先 is_file() 挡掉目录/不存在路径（源是目录时 copy() 会发出 warning 并回 FALSE，这里直接 FALSE）。
 * 目标已存在则覆盖；⚠ copy() **不保留**源文件 mtime 与权限位（实测目标 mtime=复制时刻、权限按默认 umask 落盘），
 * 依赖时间戳/权限做后续判断（如 file_backup 的 filesize 对比）时注意这一点。
 * @param string $src  源文件路径
 * @param string $dest 目标路径
 * @return bool 成功=copy() 的 TRUE；源不是常规文件或复制失败=FALSE
 */
function xn_copy($src, $dest)
{
    $r = is_file($src) ? copy($src, $dest) : FALSE;
    return $r;
}


/**
 * 安全 rmdir()：先 is_dir() 判定，避免对不存在路径/文件发 warning。仅能删**空目录**（rmdir 语义）。
 * @param string $dir 目录路径
 * @return bool 成功删除=TRUE；不是目录或 rmdir 失败=FALSE
 */
function xn_rmdir($dir)
{
    $r = is_dir($dir) ? rmdir($dir) : FALSE;
    return $r;
}

/**
 * 安全 unlink()：先 is_file() 判定，路径不存在或是目录时直接 FALSE（不发 warning、不动权限）。
 * ⚠ is_file() 跟随符号链接：指向常规文件的软链会被判为文件并 unlink（删掉的是软链本身，非目标）。
 * @param string $file 文件路径
 * @return bool 删除成功=TRUE；否则 FALSE
 */
function xn_unlink($file)
{
    $r = (is_link($file) || is_file($file)) ? @unlink($file) : FALSE;
    return $r;
}


// 取得路径：001/123

// 递归拷贝目录
/**
 * 递归复制目录
 *
 * 健壮性修复（升级"假成功"真机实测）：
 *  ① **覆盖失败先 unlink 再重试**——`copy()` 判定的是**目标文件**可写位；站点若混有 root 属主文件
 *     （手工 SFTP/面板以 root 上传、早期 root 解包，实测测试站有 501 个 644 root:root），www 覆盖
 *     必然失败，而旧实现**静默跳过** ⇒ 升级"成功"了但文件没变。改为：`copy()` 失败时先 `@unlink()`
 *     （删文件只需**父目录**可写，站点根通常对 www 可写）再复制一次，新文件由 www 属主落盘。
 *  ② 失败**不再静默**：可选的 `$errors` 收集器（引用传入）记录无法落盘的路径，供调用方（云端升级）
 *     据此判定"升级不完整"并报错，而不是回一个 success。既有调用方不传该参数 ⇒ 行为与旧版一致。
 *
 * @param string $src 源目录
 * @param string $dst 目标目录
 * @param array|null $errors 失败路径收集器（按引用累加）
 */
function copy_recusive($src, $dst, &$errors = NULL)
{
    '/' == substr($src, -1) and $src = substr($src, 0, -1);
    '/' == substr($dst, -1) and $dst = substr($dst, 0, -1);
    $dir = @opendir($src);
    if (!$dir) {
        is_array($errors) and $errors[] = $src . '（目录无法打开）';
        return;
    }
    if (!is_dir($dst) && !@mkdir($dst, 0777, TRUE) && !is_dir($dst)) {
        is_array($errors) and $errors[] = $dst . '（目录无法创建）';
        closedir($dir);
        return;
    }
    while (FALSE !== ($file = readdir($dir))) {
        if (($file != '.') && ($file != '..')) {
            if (is_link($src . '/' . $file)) {
                continue;
            }
            if (is_dir($src . '/' . $file)) {
                copy_recusive($src . '/' . $file, $dst . '/' . $file, $errors);
            } else {
                $ok = xn_copy($src . '/' . $file, $dst . '/' . $file);
                if (!$ok) {
                    // 目标可能是 root 属主/只读文件：先删（父目录可写即可）再复制
                    @unlink($dst . '/' . $file);
                    $ok = xn_copy($src . '/' . $file, $dst . '/' . $file);
                }
                if (!$ok && is_array($errors)) $errors[] = $dst . '/' . $file;
            }
        }
    }
    closedir($dir);
}

/**
 * 搬移目录（目标不得已存在，其父目录必须存在）。优先 rename()；
 * rename() 不能跨文件系统搬目录（Docker 中 runtime/plugins/template 是各自独立的卷），此时改为
 * 「复制到目标同级临时目录 → 源目录改名让位 → 临时目录就位 → 删除源」。
 * 任一步失败都清掉临时目录并保留源目录；源目录自身或内部含符号链接时不做复制，直接失败。
 * @param string $src 源目录
 * @param string $dst 目标目录
 * @return bool 成功=TRUE；失败=FALSE（源目录保持原样）
 */
function xn_move_dir($src, $dst)
{
    $src = rtrim((string)$src, '/');
    $dst = rtrim((string)$dst, '/');
    if ('' === $src || '' === $dst || !is_dir($src)) return FALSE;
    if (file_exists($dst) || is_link($dst) || !is_dir(dirname($dst))) return FALSE;
    if (@rename($src, $dst)) return TRUE;
    if (is_link($src)) return FALSE;
    $iter = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iter as $f) {
        if ($f->isLink()) return FALSE;
    }
    // 点开头：插件、模板列表都用 glob('*') 扫描，搬移途中不会被当成插件或模板
    $rand = bin2hex(random_bytes(4));
    $tmp = dirname($dst) . '/.' . basename($dst) . '.' . $rand . '.new';
    $old = dirname($src) . '/.' . basename($src) . '.' . $rand . '.old';
    $errors = array();
    copy_recusive($src, $tmp, $errors);
    if (!empty($errors) || !is_dir($tmp) || !@rename($src, $old)) {
        rmdir_recusive($tmp);
        return FALSE;
    }
    if (!@rename($tmp, $dst)) {
        @rename($old, $src);
        rmdir_recusive($tmp);
        return FALSE;
    }
    rmdir_recusive($old);
    return TRUE;
}

// 随机字符
function xn_rand($n = 16)
{
    // 优先 CSPRNG（文件名/别名不可预测性，审计修复）；低版本回退 mt_rand
    $str = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    $len = strlen($str);
    $return = '';
    $bytes = function_exists('random_bytes') ? random_bytes($n) : '';
    if ($bytes !== '') {
        for ($i = 0; $i < $n; $i++) {
            $return .= $str[ord($bytes[$i]) % $len];
        }
        return $return;
    }
    for ($i = 0; $i < $n; $i++) {
        $r = mt_rand(1, $len);
        $return .= $str[$r - 1];
    }
    return $return;
}

// 检测文件是否可写，兼容 windows
function xn_is_writable($file)
{
    if (PHP_OS != 'WINNT') {
        return is_writable($file);
    } else {
        // 如果是 windows，比较麻烦，这也只是大致检测，不够精准。
        if (is_file($file)) {
            $fp = fopen($file, 'a+');
            if (!$fp) return FALSE;
            fclose($fp);
            return TRUE;
        } elseif (is_dir($file)) {
            $tmpfile = $file . uniqid() . '.tmp';
            $r = touch($tmpfile);
            if (!$r) return FALSE;
            if (!is_file($tmpfile)) return FALSE;
            xn_unlink($tmpfile);
            return TRUE;
        } else {
            return FALSE;
        }
    }
}

// 解码客户端提交的 base64 数据
function base64_decode_file_data($data)
{
    if ('data:' == substr($data, 0, 5)) {
        $data = substr($data, strpos($data, ',') + 1);    // 去掉 data:image/png;base64,
    }
    $data = base64_decode($data);
    return $data;
}

/**
 * 确保指定目录内存在 Apache 禁止直接 Web 访问的 .htaccess（幂等，不覆盖已有文件）
 */
function ensure_dir_deny_htaccess(string $dir): void
{
    $dir = rtrim($dir, "/\\");
    if ($dir === '' || !is_dir($dir)) return;
    $ht = $dir . '/.htaccess';
    if (is_file($ht)) return;
    $body = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n";
    @file_put_contents($ht, $body, LOCK_EX);
}



