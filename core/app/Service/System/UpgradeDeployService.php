<?php
namespace App\Service\System;

/**
 * 事务式可回滚目录发布器（核心升级专用）
 *
 * 阶段：
 *  1. Collect：迭代扫描暂存目录，拒绝任意符号链接与非法路径段，过滤受保护目录/文件；
 *  2. Preflight：全量校验目标路径归属、目标路径无符号链接、全量目录/文件可写性、磁盘剩余空间（默认 2x）及备份目录可写；
 *  3. Apply：按序逐文件备份旧文件（校验备份体积）→ 同目录临时文件原子写入并校验体积、保留权限位 → rename 替换 → opcache_invalidate；
 *  4. Rollback：任一文件失败立即逆序恢复所有已覆盖文件、删除新增文件与空目录；全部恢复成功后自动清理备份目录，若回滚本身有异常则保留备份目录供人工恢复。
 */
class UpgradeDeployService
{
    /**
     * 将暂存目录 $stageDir 事务式发布到目标根目录 $destRoot。
     *
     * 可选参数 $options：
     *  - backup_dir (string): 自定义备份目录；默认落在 $destRoot/runtime/backup/upgrade_tx_<ts>_<hex>
     *  - exclude_prefixes (string[]): 跳过的相对前缀（如 data/、upload/、runtime/cache/）
     *  - exclude_files (string[]): 跳过的相对文件路径（大小写不敏感）
     *  - keep_backup (bool): 提交后是否保留备份目录，默认 false；中途失败但已完整回滚时站点与发布前一致，备份照样删除
     *  - min_free_multiplier (float): 磁盘剩余空间倍数阈值，默认 2.0（<=0 关闭检查）
     *  - before_write (?callable): 每文件写入前回调 function(string $rel, int $index): void（供测试注入故障）
     *
     * 失败时 blocked 是有问题的相对路径；预检失败另有 disk：true = 磁盘空间不足。
     *
     * @return array{ok:bool,stage:string,files?:int,created_dirs?:int,applied?:int,rolled_back?:int,rollback_errors?:array,blocked?:array,blocked_count?:int,disk?:bool,backup_dir?:string,error?:string}
     */
    public static function applyDirectory(string $stageDir, string $destRoot, array $options = array()): array
    {
        $stageReal = realpath($stageDir);
        $destReal = realpath($destRoot);
        if ($stageReal === false || !is_dir($stageReal)) {
            return array('ok' => false, 'stage' => 'collect', 'error' => 'stage directory does not exist');
        }
        if ($destReal === false || !is_dir($destReal)) {
            return array('ok' => false, 'stage' => 'collect', 'error' => 'destination root does not exist');
        }
        $stageReal = rtrim(str_replace('\\', '/', $stageReal), '/');
        $destReal = rtrim(str_replace('\\', '/', $destReal), '/');
        if ($stageReal === $destReal) {
            return array('ok' => false, 'stage' => 'collect', 'error' => 'stage directory must differ from destination root');
        }

        $excludePrefixes = array();
        foreach ((array)($options['exclude_prefixes'] ?? array()) as $p) {
            $np = ltrim(strtolower(str_replace('\\', '/', (string)$p)), '/');
            if ($np !== '') {
                if (!str_ends_with($np, '/')) $np .= '/';
                $excludePrefixes[] = $np;
            }
        }
        $excludeFiles = array();
        foreach ((array)($options['exclude_files'] ?? array()) as $ef) {
            $nf = ltrim(strtolower(str_replace('\\', '/', (string)$ef)), '/');
            if ($nf !== '') $excludeFiles[$nf] = true;
        }
        $keepBackup = !empty($options['keep_backup']);
        $freeMultiplier = isset($options['min_free_multiplier']) ? (float)$options['min_free_multiplier'] : 2.0;
        $beforeWrite = (isset($options['before_write']) && is_callable($options['before_write'])) ? $options['before_write'] : null;

        // 1. Collect
        $collected = self::collectStageFiles($stageReal, $excludePrefixes, $excludeFiles);
        if (!$collected['ok']) {
            return array('ok' => false, 'stage' => 'collect', 'error' => (string)$collected['error']);
        }
        $files = $collected['files'];
        $totalBytes = (int)$collected['total_bytes'];
        $stageMap = array();
        foreach ($files as $_fi) {
            $stageMap[strtolower((string)$_fi['rel'])] = true;
        }
        $deleteFiles = self::collectDeleteFiles($destReal, (array)($options['delete_files'] ?? array()), $excludePrefixes, $excludeFiles, $stageMap);

        // 生成唯一事务备份目录
        $backupDir = isset($options['backup_dir']) && (string)$options['backup_dir'] !== ''
            ? rtrim(str_replace('\\', '/', (string)$options['backup_dir']), '/')
            : $destReal . '/runtime/backup/upgrade_tx_' . date('YmdHis') . '_' . bin2hex(random_bytes(4));

        // 2. Preflight（全量预检，未通过不改动任何目标文件）
        $pre = self::preflight($destReal, $files, $totalBytes, $backupDir, $freeMultiplier, $deleteFiles);
        if (!$pre['ok']) {
            return array(
                'ok' => false,
                'stage' => 'preflight',
                'error' => (string)$pre['error'],
                'blocked' => (array)($pre['blocked'] ?? array()),
                'blocked_count' => (int)($pre['blocked_count'] ?? 0),
                'disk' => !empty($pre['disk']),
            );
        }

        // 3. Transactional Apply
        if (function_exists('ensure_dir_deny_htaccess')) {
            ensure_dir_deny_htaccess($backupDir);
        }
        $applied = array();
        $createdDirs = array();
        $deletedTargets = array();
        $createdDirSet = array();
        self::writeJournal($backupDir, 'applying', $files, $applied);

        $current = '';
        try {
            foreach ($files as $idx => $item) {
                $rel = $current = (string)$item['rel'];
                $src = (string)$item['src'];
                $srcSize = (int)$item['size'];
                $target = $destReal . '/' . $rel;
                $parentDir = dirname($target);

                if ($beforeWrite !== null) {
                    $beforeWrite($rel, $idx);
                }

                // 逐级创建缺失目录并按自顶向下顺序记账（回滚时逆序删除空目录）
                self::ensureParentDirs($destReal, $parentDir, $createdDirs, $createdDirSet);

                $hadPrev = is_file($target);
                $prevPerms = $hadPrev ? @fileperms($target) : false;
                $prevSize = $hadPrev ? (int)@filesize($target) : 0;
                $backupPath = '';

                if ($hadPrev) {
                    $backupPath = $backupDir . '/files/' . $rel;
                    $backupParent = dirname($backupPath);
                    if (!is_dir($backupParent) && !@mkdir($backupParent, 0755, true)) {
                        throw new \RuntimeException('failed to create backup dir for: ' . $rel);
                    }
                    if (!@copy($target, $backupPath)) {
                        throw new \RuntimeException('failed to backup existing file: ' . $rel);
                    }
                    clearstatcache(true, $backupPath);
                    if (!is_file($backupPath) || (int)@filesize($backupPath) !== $prevSize) {
                        throw new \RuntimeException('backup size mismatch for: ' . $rel);
                    }
                }

                // 在真正改动目标前先登记事务日志条目，确保中途半写同样会被回滚
                $applied[] = array(
                    'rel' => $rel,
                    'target' => $target,
                    'backup' => $backupPath,
                    'had_prev' => $hadPrev,
                    'prev_perms' => $prevPerms,
                    'prev_size' => $prevSize,
                );

                self::replaceFile($src, $srcSize, $target, $hadPrev, $prevPerms, $idx);
            }

            foreach ($deleteFiles as $dIdx => $delRel) {
                $current = $delRel;
                $target = $destReal . '/' . $delRel;
                if (!is_file($target)) continue;
                if ($beforeWrite !== null) {
                    $beforeWrite($delRel, count($files) + $dIdx);
                }
                $prevPerms = @fileperms($target);
                $prevSize = (int)@filesize($target);
                $backupPath = $backupDir . '/files/' . $delRel;
                $backupParent = dirname($backupPath);
                if (!is_dir($backupParent) && !@mkdir($backupParent, 0755, true)) {
                    throw new \RuntimeException('failed to create backup dir for deleted file: ' . $delRel);
                }
                if (!@copy($target, $backupPath)) {
                    throw new \RuntimeException('failed to backup retired file: ' . $delRel);
                }
                clearstatcache(true, $backupPath);
                if (!is_file($backupPath) || (int)@filesize($backupPath) !== $prevSize) {
                    throw new \RuntimeException('backup size mismatch for retired file: ' . $delRel);
                }
                $applied[] = array(
                    'rel' => $delRel,
                    'target' => $target,
                    'backup' => $backupPath,
                    'had_prev' => true,
                    'prev_perms' => $prevPerms,
                    'prev_size' => $prevSize,
                );
                if (DIRECTORY_SEPARATOR === '\\' && !is_writable($target)) {
                    @chmod($target, 0666);
                }
                if (!@unlink($target)) {
                    throw new \RuntimeException('failed to remove retired file: ' . $delRel);
                }
                $deletedTargets[] = $target;
                clearstatcache(true, $target);
                if (function_exists('opcache_invalidate')) {
                    @opcache_invalidate($target, true);
                }
            }
        } catch (\Throwable $e) {
            $rb = self::rollback($applied, $createdDirs, $backupDir);
            return array(
                'ok' => false,
                'stage' => 'apply',
                'error' => $e->getMessage(),
                'blocked' => $current === '' ? array() : array($current),
                'applied' => count($applied),
                'rolled_back' => (int)$rb['rolled_back'],
                'rollback_errors' => (array)$rb['errors'],
                'backup_dir' => empty($rb['errors']) ? '' : $backupDir,
            );
        }

        // 4. Commit：顺带自底向上清理因移除废弃文件而变空的子目录（非空目录 @rmdir 安全跳过，不触碰站点根）
        foreach ($deletedTargets as $delTarget) {
            $curDir = str_replace('\\', '/', dirname($delTarget));
            while ($curDir !== '' && $curDir !== $destReal && str_starts_with($curDir, $destReal . '/')) {
                if (!is_dir($curDir) || is_link($curDir)) break;
                if (!@rmdir($curDir)) break;
                $curDir = str_replace('\\', '/', dirname($curDir));
            }
        }
        if ($keepBackup) {
            self::writeJournal($backupDir, 'committed', $files, $applied);
        } else {
            self::removeTree($backupDir);
        }
        return array(
            'ok' => true,
            'stage' => 'committed',
            'files' => count($applied),
            'deleted' => count($deletedTargets),
            'created_dirs' => count($createdDirs),
            'backup_dir' => $keepBackup ? $backupDir : '',
        );
    }

    /**
     * 收集暂存目录中的所有常规文件（拒绝符号链接与穿越路径）。
     *
     * @return array{ok:bool,files?:array,total_bytes?:int,error?:string}
     */
    private static function collectStageFiles(string $stageReal, array $excludePrefixes, array $excludeFiles): array
    {
        $files = array();
        $totalBytes = 0;
        $stack = array('');
        while (!empty($stack)) {
            $subRel = array_pop($stack);
            $dirAbs = $subRel === '' ? $stageReal : ($stageReal . '/' . $subRel);
            $entries = @scandir($dirAbs);
            if (!is_array($entries)) {
                return array('ok' => false, 'error' => 'cannot read stage directory: ' . ($subRel === '' ? '.' : $subRel));
            }
            foreach ($entries as $name) {
                if ($name === '.' || $name === '..') continue;
                if (str_contains($name, "\0") || str_contains($name, '/') || str_contains($name, '\\')) {
                    return array('ok' => false, 'error' => 'illegal entry name in stage: ' . $name);
                }
                $rel = $subRel === '' ? $name : ($subRel . '/' . $name);
                $abs = $stageReal . '/' . $rel;
                if (is_link($abs)) {
                    return array('ok' => false, 'error' => 'symlink rejected in stage: ' . $rel);
                }
                $lowerRel = strtolower($rel);
                $skipped = false;
                foreach ($excludePrefixes as $prefix) {
                    if ($lowerRel . '/' === $prefix || str_starts_with($lowerRel, $prefix)) {
                        $skipped = true;
                        break;
                    }
                }
                if ($skipped) continue;
                if (is_dir($abs)) {
                    $stack[] = $rel;
                    continue;
                }
                if (isset($excludeFiles[$lowerRel])) continue;
                if (!is_file($abs)) continue;
                $size = (int)@filesize($abs);
                $totalBytes += max(0, $size);
                $files[] = array(
                    'rel' => $rel,
                    'src' => $abs,
                    'size' => $size,
                );
            }
        }
        usort($files, static function (array $a, array $b): int {
            return strcmp((string)$a['rel'], (string)$b['rel']);
        });
        return array('ok' => true, 'files' => $files, 'total_bytes' => $totalBytes);
    }

    /**
     * 过滤并规范化待清理的历史废弃文件路径（仅保留磁盘上实际存在的非受保护常规文件候选）。
     *
     * @return string[]
     */
    private static function collectDeleteFiles(string $destReal, array $rawList, array $excludePrefixes, array $excludeFiles, array $stageMap): array
    {
        $out = array();
        $seen = array();
        foreach ($rawList as $raw) {
            if (!is_string($raw)) continue;
            $rel = ltrim(trim(str_replace('\\', '/', $raw)), '/');
            if ($rel === '') continue;
            $badSeg = false;
            foreach (explode('/', $rel) as $_seg) {
                if ($_seg === '' || $_seg === '.' || $_seg === '..' || rtrim($_seg, '. ') !== $_seg) {
                    $badSeg = true;
                    break;
                }
            }
            if ($badSeg) continue;
            $lower = strtolower($rel);
            if (isset($seen[$lower]) || isset($stageMap[$lower]) || isset($excludeFiles[$lower])) continue;
            $skip = false;
            foreach ($excludePrefixes as $prefix) {
                if ($lower . '/' === $prefix || str_starts_with($lower, $prefix)) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) continue;
            $seen[$lower] = true;
            $target = $destReal . '/' . $rel;
            if (is_file($target) || is_link($target)) {
                $out[] = $rel;
            }
        }
        return $out;
    }

    /**
     * 单个文件能不能写入（或删除）。发布前的预检和「系统升级」页的环境检查共用这一套判定，两处结论不会不同。
     *
     * @param string $destRoot 站点根目录
     * @param string $rel      相对站点根的文件路径
     * @param bool   $delete   true = 检查能否删除
     * @return string 空串 = 可以；否则为原因
     */
    public static function fileBlockReason(string $destRoot, string $rel, bool $delete = false): string
    {
        if ($rel === '' || $rel[0] === '/' || str_contains($rel, ':') || str_contains($rel, "\0")) {
            return $delete ? '删除路径非法' : '路径非法';
        }
        $cursor = rtrim(str_replace('\\', '/', $destRoot), '/');
        $segments = explode('/', $rel);
        foreach ($segments as $i => $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..' || rtrim($seg, '. ') !== $seg) return '非法路径段';
            $cursor .= '/' . $seg;
            if (is_link($cursor)) return $delete ? '待删目标含符号链接' : '目标含符号链接';
            if (!$delete && $i < count($segments) - 1 && is_file($cursor)) return '父路径与现有文件冲突';
        }
        if ($delete) {
            // Linux / macOS 上能不能删文件只看所在目录可不可写，与文件自身权限无关；Windows 上只读文件会先改权限再删
            $locked = is_file($cursor) && !is_writable(dirname($cursor)) && (DIRECTORY_SEPARATOR !== '\\' || !is_writable($cursor));
            return $locked ? '待删文件所在目录不可写' : '';
        }
        if (is_dir($cursor)) return '目标为同名目录';
        if (is_file($cursor)) {
            return (is_writable(dirname($cursor)) || is_writable($cursor)) ? '' : '文件及父目录不可写';
        }
        return self::directoryBlockReason($destRoot, dirname($rel) === '.' ? '' : dirname($rel)) === '' ? '' : '目标目录不可写';
    }

    /**
     * 目录里能不能新建文件；目录还不存在时看最近的已有上级。
     *
     * @param string $destRoot 站点根目录
     * @param string $rel      相对站点根的目录；空串 = 站点根
     * @return string 空串 = 可以；否则为原因
     */
    public static function directoryBlockReason(string $destRoot, string $rel): string
    {
        $destRoot = rtrim(str_replace('\\', '/', $destRoot), '/');
        $cursor = $destRoot;
        foreach (array_filter(explode('/', $rel), 'strlen') as $seg) {
            $cursor .= '/' . $seg;
            if (is_link($cursor)) return '目标含符号链接';
            if (is_file($cursor)) return '父路径与现有文件冲突';
        }
        $dir = self::nearestExistingDir($destRoot, $cursor);
        return ($dir !== '' && is_writable($dir)) ? '' : '目录不可写';
    }

    /** 目录所在磁盘的剩余字节数；查不到（主机禁用了 disk_free_space 等）时为 null */
    public static function diskFree(string $dir): ?float
    {
        if (!function_exists('disk_free_space')) return null;
        $free = @disk_free_space($dir);
        return $free === false ? null : (float)$free;
    }

    /** 剩余空间够不够。@return string pass 够 / fail 不够 / unknown 查不到剩余空间 */
    public static function diskState(?float $free, float $need): string
    {
        if ($free === null) return 'unknown';
        return $free < $need ? 'fail' : 'pass';
    }

    /**
     * 全量发布前预检：路径归属、目标路径无符号链接、全量可写性、剩余磁盘空间、备份目录可写。
     *
     * @return array{ok:bool,error?:string,blocked?:array,blocked_count?:int,disk?:bool}
     */
    private static function preflight(string $destReal, array $files, int $totalBytes, string $backupDir, float $freeMultiplier, array $deleteFiles = array()): array
    {
        $blocked = array();
        $blockedCount = 0;
        $paths = array();
        foreach ($files as $item) $paths[] = array((string)$item['rel'], false);
        foreach ($deleteFiles as $delRel) $paths[] = array((string)$delRel, true);
        foreach ($paths as list($rel, $delete)) {
            $reason = self::fileBlockReason($destReal, $rel, $delete);
            if ($reason === '') continue;
            $blockedCount++;
            if (count($blocked) < 20) $blocked[] = $rel . '（' . $reason . '）';
        }

        if ($blockedCount > 0) {
            return array(
                'ok' => false,
                'error' => sprintf('预检发现 %d 个路径不可写入或存在冲突：%s', $blockedCount, implode('、', array_slice($blocked, 0, 10))),
                'blocked' => $blocked,
                'blocked_count' => $blockedCount,
            );
        }

        if ($freeMultiplier > 0 && $totalBytes > 0) {
            $free = self::diskFree($destReal);
            $need = (int)ceil($totalBytes * $freeMultiplier);
            if (self::diskState($free, $need) === 'fail') {
                return array(
                    'ok' => false,
                    'error' => sprintf('磁盘可用空间不足（需约 %d 字节，当前可用 %d 字节）', $need, (int)$free),
                    'disk' => true,
                );
            }
        }

        // 提示里只写相对路径：这段文字会显示在后台
        $backupRel = str_starts_with($backupDir, $destReal . '/') ? substr($backupDir, strlen($destReal) + 1) : basename($backupDir);
        $createdHere = false;
        if (!is_dir($backupDir)) {
            if (!@mkdir($backupDir, 0755, true)) {
                return array('ok' => false, 'error' => '无法创建升级事务备份目录：' . $backupRel, 'blocked' => array(dirname($backupRel) . '（无法创建备份目录）'), 'blocked_count' => 1);
            }
            $createdHere = true;
        }
        $probe = $backupDir . '/.probe';
        if (@file_put_contents($probe, 'ok', LOCK_EX) === false) {
            if ($createdHere) self::removeTree($backupDir);
            return array('ok' => false, 'error' => '升级事务备份目录不可写：' . $backupRel, 'blocked' => array($backupRel . '（备份目录不可写）'), 'blocked_count' => 1);
        }
        @unlink($probe);
        return array('ok' => true);
    }

    /**
     * 列出升级备份（upgrade_tx_*），从新到旧。
     *
     * @param string $backupRoot 备份根目录（runtime/backup）
     * @return array<int, array{id:string,status:string,time:int}> status 为空串 = 没有可读的 tx.json
     */
    public static function transactions(string $backupRoot): array
    {
        $backupRoot = rtrim(str_replace('\\', '/', $backupRoot), '/');
        $out = array();
        foreach (is_dir($backupRoot) ? (array)@scandir($backupRoot) : array() as $id) {
            $dir = $backupRoot . '/' . $id;
            if (!is_string($id) || !str_starts_with($id, 'upgrade_tx_') || is_link($dir) || !is_dir($dir)) continue;
            $tx = is_file($dir . '/tx.json') ? json_decode((string)@file_get_contents($dir . '/tx.json'), true) : null;
            $out[] = array(
                'id' => $id,
                'status' => is_array($tx) && is_string($tx['status'] ?? null) ? $tx['status'] : '',
                'time' => is_array($tx) ? (int)($tx['time'] ?? 0) : 0,
            );
        }
        usort($out, static fn(array $a, array $b): int => array($b['time'], $b['id']) <=> array($a['time'], $a['id']));
        return $out;
    }

    /**
     * 升级全部成功后只留最近一份备份：删掉 $keepId 以外「已完成」的那些。
     * 中断的、没能完整回滚的、读不出状态的都不删：里面可能有站点唯一一份旧文件。
     *
     * @return int 删掉的份数
     */
    public static function pruneBackups(string $backupRoot, string $keepId): int
    {
        $removed = 0;
        foreach (self::transactions($backupRoot) as $tx) {
            if ($tx['status'] !== 'committed' || $tx['id'] === $keepId) continue;
            self::removeTree(rtrim($backupRoot, '/\\') . '/' . $tx['id']);
            $removed++;
        }
        return $removed;
    }

    /**
     * 原子替换单个目标文件：优先在同目录写临时文件校验体积并 rename（零半文件窗口）；
     * 父目录只读但目标文件可写时退回直接覆写并校验体积。
     */
    private static function replaceFile(string $src, int $srcSize, string $target, bool $hadPrev, $prevPerms, int $idx): void
    {
        $parentDir = dirname($target);
        if (is_writable($parentDir)) {
            $tmp = $target . '.nnupg.' . getmypid() . '.' . $idx . '.tmp';
            if (!@copy($src, $tmp)) {
                @unlink($tmp);
                throw new \RuntimeException('failed to stage temp file for: ' . $target);
            }
            clearstatcache(true, $tmp);
            if (!is_file($tmp) || (int)@filesize($tmp) !== $srcSize) {
                @unlink($tmp);
                throw new \RuntimeException('staged temp size mismatch for: ' . $target);
            }
            if ($hadPrev && is_int($prevPerms) && DIRECTORY_SEPARATOR !== '\\') {
                @chmod($tmp, $prevPerms & 0777);
            }
            if (DIRECTORY_SEPARATOR === '\\' && $hadPrev && is_file($target) && !is_writable($target)) {
                @chmod($target, 0666);
            }
            if (!@rename($tmp, $target)) {
                if (DIRECTORY_SEPARATOR === '\\') {
                    @chmod($tmp, 0666);
                    if ($hadPrev && is_int($prevPerms) && is_file($target)) {
                        @chmod($target, $prevPerms & 0777);
                    }
                }
                @unlink($tmp);
                throw new \RuntimeException('atomic rename failed for: ' . $target);
            }
            if ($hadPrev && is_int($prevPerms) && DIRECTORY_SEPARATOR === '\\') {
                @chmod($target, $prevPerms & 0777);
            }
        } else {
            if (!$hadPrev || !is_writable($target)) {
                throw new \RuntimeException('target not writable: ' . $target);
            }
            if (!@copy($src, $target)) {
                throw new \RuntimeException('direct overwrite failed for: ' . $target);
            }
            clearstatcache(true, $target);
            if (!is_file($target) || (int)@filesize($target) !== $srcSize) {
                throw new \RuntimeException('direct overwrite size mismatch for: ' . $target);
            }
        }
        clearstatcache(true, $target);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($target, true);
        }
    }

    /**
     * 逆序回滚所有已应用的文件和新建目录。
     *
     * @return array{rolled_back:int,errors:array}
     */
    public static function rollback(array $applied, array $createdDirs, string $backupDir = '', bool $keepBackup = false): array
    {
        $rolledBack = 0;
        $errors = array();
        $revApplied = array_reverse($applied);
        foreach ($revApplied as $i => $rec) {
            $rel = (string)($rec['rel'] ?? '');
            $target = (string)($rec['target'] ?? '');
            $hadPrev = !empty($rec['had_prev']);
            $backup = (string)($rec['backup'] ?? '');
            $prevPerms = $rec['prev_perms'] ?? false;
            $prevSize = (int)($rec['prev_size'] ?? 0);

            if ($hadPrev) {
                if ($backup === '' || !is_file($backup)) {
                    $errors[] = $rel . '（备份缺失）';
                    continue;
                }
                $ok = false;
                $parentDir = dirname($target);
                if (is_writable($parentDir)) {
                    $tmp = $target . '.nnrb.' . getmypid() . '.' . $i . '.tmp';
                    if (@copy($backup, $tmp)) {
                        clearstatcache(true, $tmp);
                        if (is_file($tmp) && (int)@filesize($tmp) === $prevSize) {
                            if (is_int($prevPerms) && DIRECTORY_SEPARATOR !== '\\') @chmod($tmp, $prevPerms & 0777);
                            if (DIRECTORY_SEPARATOR === '\\' && is_file($target) && !is_writable($target)) @chmod($target, 0666);
                            if (@rename($tmp, $target)) {
                                if (is_int($prevPerms) && DIRECTORY_SEPARATOR === '\\') @chmod($target, $prevPerms & 0777);
                                $ok = true;
                            }
                        }
                    }
                    if (!$ok && is_file($tmp)) {
                        if (DIRECTORY_SEPARATOR === '\\') @chmod($tmp, 0666);
                        @unlink($tmp);
                    }
                }
                if (!$ok) {
                    if (DIRECTORY_SEPARATOR === '\\' && is_file($target) && !is_writable($target)) @chmod($target, 0666);
                    if (@copy($backup, $target)) {
                        clearstatcache(true, $target);
                        if (is_file($target) && (int)@filesize($target) === $prevSize) {
                            if (is_int($prevPerms)) @chmod($target, $prevPerms & 0777);
                            $ok = true;
                        }
                    }
                }
                clearstatcache(true, $target);
                if (function_exists('opcache_invalidate')) {
                    @opcache_invalidate($target, true);
                }
                if ($ok) {
                    $rolledBack++;
                } else {
                    $errors[] = $rel . '（还原失败）';
                }
            } else {
                if (DIRECTORY_SEPARATOR === '\\' && is_file($target) && !is_writable($target)) {
                    @chmod($target, 0666);
                }
                if (!is_file($target) || @unlink($target)) {
                    clearstatcache(true, $target);
                    if (function_exists('opcache_invalidate')) {
                        @opcache_invalidate($target, true);
                    }
                    $rolledBack++;
                } else {
                    $errors[] = $rel . '（删除新增文件失败）';
                }
            }
        }

        foreach (array_reverse($createdDirs) as $d) {
            if (is_dir($d)) {
                @rmdir($d);
            }
        }

        if ($backupDir !== '') {
            if (empty($errors) && !$keepBackup) {
                self::removeTree($backupDir);
            } else {
                self::writeJournal($backupDir, empty($errors) ? 'rolled_back' : 'rollback_partial', array(), $applied, $errors);
            }
        }

        return array('rolled_back' => $rolledBack, 'errors' => $errors);
    }

    private static function nearestExistingDir(string $destReal, string $dir): string
    {
        $cur = rtrim(str_replace('\\', '/', $dir), '/');
        $guard = 0;
        while ($guard++ < 100) {
            if (is_dir($cur)) return $cur;
            if ($cur === $destReal || strlen($cur) <= strlen($destReal)) break;
            $next = dirname($cur);
            if ($next === $cur) break;
            $cur = $next;
        }
        return is_dir($destReal) ? $destReal : '';
    }

    private static function ensureParentDirs(string $destReal, string $parentDir, array &$createdDirs, array &$createdDirSet): void
    {
        $normParent = rtrim(str_replace('\\', '/', $parentDir), '/');
        if (is_dir($normParent)) return;
        $toCreate = array();
        $cur = $normParent;
        $guard = 0;
        while ($guard++ < 100 && !is_dir($cur)) {
            $toCreate[] = $cur;
            if ($cur === $destReal || strlen($cur) <= strlen($destReal)) break;
            $next = dirname($cur);
            if ($next === $cur) break;
            $cur = $next;
        }
        foreach (array_reverse($toCreate) as $d) {
            if (is_dir($d)) continue;
            if (!@mkdir($d, 0755, false) && !is_dir($d)) {
                throw new \RuntimeException('failed to create directory: ' . $d);
            }
            if (!isset($createdDirSet[$d])) {
                $createdDirSet[$d] = true;
                $createdDirs[] = $d;
            }
        }
    }

    private static function writeJournal(string $backupDir, string $status, array $files, array $applied, array $errors = array()): void
    {
        if (!is_dir($backupDir)) return;
        $payload = array(
            'status' => $status,
            'time' => time(),
            'pid' => getmypid(),
            'planned_files' => count($files),
            'applied_files' => count($applied),
            'errors' => $errors,
        );
        // 先写临时文件再改名：进程随时可能被结束，半份日志会让人看不出升级停在哪一步
        $json = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
        $tmp = $backupDir . '/tx.json.tmp';
        if (@file_put_contents($tmp, $json) === strlen($json) && @rename($tmp, $backupDir . '/tx.json')) return;
        @unlink($tmp);
        @file_put_contents($backupDir . '/tx.json', $json, LOCK_EX);
    }

    private static function removeTree(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) return;
        $stack = array(array($dir, false));
        while (!empty($stack)) {
            list($cur, $visited) = array_pop($stack);
            if ($visited) {
                @rmdir($cur);
                continue;
            }
            $entries = @scandir($cur);
            if (!is_array($entries)) {
                @rmdir($cur);
                continue;
            }
            $stack[] = array($cur, true);
            foreach ($entries as $e) {
                if ($e === '.' || $e === '..') continue;
                $p = $cur . '/' . $e;
                if (is_link($p) || !is_dir($p)) {
                    @unlink($p);
                } else {
                    $stack[] = array($p, false);
                }
            }
        }
    }
}
