<?php
/**
 * 发行包打包脚本（仅 CLI，本身不进发行包）
 *
 *   php tools/build_release_zip.php <输出.zip> [git-ref]
 *
 * git-ref 默认 HEAD，也可以是分支、标签、远程分支（origin/main）或提交号。只打包该提交里的文件：
 * 工作区没提交的改动和没入库的文件不会进包，所以要先提交再打包。
 *
 * - 文件直接从 .git 的对象库读取，每个对象都核对 SHA-1；不需要 git 命令（运行镜像里没有 git）。
 * - 运行时配置、安装锁、自测和开发工具、Docker 与内部维护文件不进包，规则见 release_excluded()。
 * - 打好的包要通过在线升级用的 CloudOpsService::validateUpgradeZip()，之后才改成正式文件名。
 * - 条目按路径排序，时间取提交时间：同一环境下重复打包，产物逐字节相同。
 *
 * 退出码：0 成功；1 失败，不留下产物；2 参数不对。
 */

namespace App\Service\System {
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        exit('CLI only');
    }

    /** 日志替身：校验不通过的原因直接打到终端，不写 runtime/log */
    final class LoggerService
    {
        public const LEVEL_ERROR = 'ERROR';

        public static function channel(string $channel, string $level, string $message): void
        {
            fwrite(STDERR, $message . PHP_EOL);
        }
    }
}

namespace {
    use App\Service\System\CloudOpsService;

    /** tools/ 下站点运行要用到的文件，其余都是自测、检查和打包工具 */
    const RELEASE_TOOLS = array('tools/.htaccess', 'tools/queue_worker.php', 'tools/collect.php');

    /** 这个文件是否不进发行包 */
    function release_excluded(string $path): bool
    {
        // 运行时配置和安装锁属于各个站点，带进包里会在升级时盖掉站长的设置
        if (preg_match('#^(?:core/config/(?:config|database|domain|throttle|site)\.php|data/.+\.php|(?:core/config/|core/|data/)?install\.lock)$#i', $path)) {
            return true;
        }
        if (0 === stripos($path, 'tools/')) return !in_array($path, RELEASE_TOOLS, true);
        // Docker 部署文件、内部维护说明、仓库自身的点文件（根目录只留 .htaccess 示例）
        return 1 === preg_match('#^(?:docker/|Dockerfile$|docker-compose\.|CLAUDE\.md$|\.(?!htaccess))|/\.(?:dockerignore|gitignore|gitattributes)$#', $path);
    }

    /** 只读的 git 对象库：松散对象和 pack（索引 v2） */
    final class ReleaseGitObjects
    {
        private const PACK_TYPES = array(1 => 'commit', 2 => 'tree', 3 => 'blob', 4 => 'tag');

        /** HEAD 所在目录；worktree 的 HEAD 是自己的，分支、标签和对象与主仓库共用 $commonDir */
        private string $gitDir;
        private string $commonDir;
        /** @var string[] 对象目录，含 alternates 引用的其他仓库 */
        private array $objectDirs = array();
        /** @var array[] 每个 pack：[索引内容, 对象数, pack 文件句柄] */
        private array $packs = array();

        public function __construct(string $gitDir)
        {
            // worktree 和子模块里的 .git 是一个文件，写着真正的目录
            if (is_file($gitDir) && preg_match('/^gitdir: (.+)$/m', (string)file_get_contents($gitDir), $m)) {
                $gitDir = self::path(dirname($gitDir), $m[1]);
            }
            $this->gitDir = $this->commonDir = $gitDir;
            if (is_file($gitDir . '/commondir')) {
                $this->commonDir = self::path($gitDir, trim((string)file_get_contents($gitDir . '/commondir')));
            }
            if (!is_dir($this->commonDir . '/objects')) throw new RuntimeException('找不到 git 仓库：' . $gitDir);
            $this->addObjects($this->commonDir . '/objects');
        }

        private static function path(string $base, string $path): string
        {
            return preg_match('#^(?:/|[A-Za-z]:[/\\\\])#', $path) ? $path : $base . '/' . $path;
        }

        private function addObjects(string $dir): void
        {
            if (!is_dir($dir) || in_array($dir, $this->objectDirs, true)) return;
            $this->objectDirs[] = $dir;
            foreach (is_dir($dir . '/pack') ? scandir($dir . '/pack') : array() as $name) {
                if ('.idx' !== substr($name, -4)) continue;
                $index = (string)file_get_contents($dir . '/pack/' . $name);
                if ("\377tOc\0\0\0\2" !== substr($index, 0, 8)) throw new RuntimeException('不支持的 pack 索引：' . $name);
                $this->packs[] = array($index, unpack('N', $index, 1028)[1], fopen($dir . '/pack/' . substr($name, 0, -4) . '.pack', 'rb'));
            }
            $alternates = $dir . '/info/alternates';
            foreach (is_file($alternates) ? file($alternates, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : array() as $line) {
                if ('#' !== $line[0]) $this->addObjects(self::path($dir, $line));
            }
        }

        /** 引用或提交号对应的提交；附注标签取它指向的提交。@return array [提交号, 根目录树, 提交时间] */
        public function commit(string $ref): array
        {
            $sha = $this->resolve($ref);
            list($type, $body) = $this->read($sha);
            while ('tag' === $type && preg_match('/^object ([0-9a-f]{40})\n/', $body, $m)) {
                $sha = $m[1];
                list($type, $body) = $this->read($sha);
            }
            if ('commit' !== $type || !preg_match('/^tree ([0-9a-f]{40})\n(?:.+\n)*?committer .* (\d+) [+-]\d{4}\n/', $body, $m)) {
                throw new RuntimeException($ref . ' 不是一个提交');
            }
            return array($sha, $m[1], (int)$m[2]);
        }

        private function resolve(string $ref): string
        {
            if (preg_match('/^[0-9a-f]{40}$/', $ref)) return $ref;
            if (preg_match('#[\x00-\x20~^:?*\[\\\\\x7f]|\.\.|@\{|^[-/]|/$#', $ref)) {
                throw new RuntimeException('不支持这种写法：' . $ref . '（请用分支、标签或提交号）');
            }
            foreach (array('', 'refs/', 'refs/tags/', 'refs/heads/', 'refs/remotes/') as $prefix) {
                $sha = $this->ref($prefix . $ref);
                if ('' !== $sha) return $sha;
            }
            $found = preg_match('/^[0-9a-f]{4,39}$/', $ref) ? $this->abbreviated($ref) : array();
            if (1 !== count($found)) {
                throw new RuntimeException(($found ? '提交号不唯一，请写长一些：' : '找不到分支、标签或提交：') . $ref);
            }
            return $found[0];
        }

        private function ref(string $name, int $depth = 0): string
        {
            foreach (array($this->gitDir, $this->commonDir) as $dir) {
                $value = is_file($dir . '/' . $name) ? trim((string)file_get_contents($dir . '/' . $name)) : '';
                if (preg_match('/^[0-9a-f]{40}$/', $value)) return $value;
                if ($depth < 5 && preg_match('/^ref: (\S+)$/', $value, $m)) return $this->ref($m[1], $depth + 1);
            }
            $packed = is_file($this->commonDir . '/packed-refs') ? (string)file_get_contents($this->commonDir . '/packed-refs') : '';
            return preg_match('/^([0-9a-f]{40}) ' . preg_quote($name, '/') . '$/m', $packed, $m) ? $m[1] : '';
        }

        /** 以 $prefix 开头的提交和标签 */
        private function abbreviated(string $prefix): array
        {
            $found = array();
            foreach ($this->objectDirs as $dir) {
                $dir .= '/' . substr($prefix, 0, 2);
                foreach (is_dir($dir) ? scandir($dir) : array() as $name) $found[] = substr($prefix, 0, 2) . $name;
            }
            foreach ($this->packs as list($index, $count)) {
                $i = self::position($index, $count, (string)hex2bin(str_pad($prefix, 40, '0')));
                for (; $i < $count && 0 === strpos($sha = bin2hex(substr($index, 1032 + 20 * $i, 20)), $prefix); $i++) $found[] = $sha;
            }
            return array_values(array_filter(array_unique($found), function (string $sha) use ($prefix): bool {
                return 0 === strpos($sha, $prefix) && 40 === strlen($sha) && in_array($this->read($sha)[0], array('commit', 'tag'), true);
            }));
        }

        /** 目录树里的全部文件。@return array 路径 => [模式, SHA-1] */
        public function files(string $tree, string $dir = ''): array
        {
            $files = array();
            $data = $this->read($tree)[1];
            for ($p = 0; $p < strlen($data); $p = $nul + 21) {
                $nul = strpos($data, "\0", $p);
                list($mode, $name) = explode(' ', substr($data, $p, $nul - $p), 2);
                $sha = bin2hex(substr($data, $nul + 1, 20));
                if ('40000' === $mode) $files += $this->files($sha, $dir . $name . '/');
                else $files[$dir . $name] = array($mode, $sha);
            }
            return $files;
        }

        /** @return array [类型, 内容] */
        public function read(string $sha): array
        {
            $object = $this->loose($sha) ?? $this->packed($sha);
            if (null === $object) throw new RuntimeException('对象库里没有 ' . $sha . '（浅克隆只带最近的提交）');
            if (sha1($object[0] . ' ' . strlen($object[1]) . "\0" . $object[1]) !== $sha) throw new RuntimeException('对象已损坏：' . $sha);
            return $object;
        }

        private function loose(string $sha): ?array
        {
            foreach ($this->objectDirs as $dir) {
                $file = $dir . '/' . substr($sha, 0, 2) . '/' . substr($sha, 2);
                if (!is_file($file)) continue;
                $raw = explode("\0", (string)@gzuncompress((string)file_get_contents($file)), 2);
                return array(explode(' ', $raw[0])[0], $raw[1] ?? '');
            }
            return null;
        }

        private function packed(string $sha): ?array
        {
            $bin = (string)hex2bin($sha);
            foreach ($this->packs as list($index, $count, $pack)) {
                $i = self::position($index, $count, $bin);
                if ($i >= $count || substr($index, 1032 + 20 * $i, 20) !== $bin) continue;
                $offset = unpack('N', $index, 1032 + 24 * $count + 4 * $i)[1];
                // 最高位为 1 表示偏移超过 2 GB，真正的值在后面的 64 位表里
                if ($offset & 0x80000000) $offset = unpack('J', $index, 1032 + 28 * $count + 8 * ($offset & 0x7fffffff))[1];
                // 沿着 delta 找到完整对象，再从里到外逐层还原
                $deltas = array();
                list($type, $base, $data) = self::entry($pack, $offset);
                while (6 === $type) {
                    $deltas[] = $data;
                    list($type, $base, $data) = self::entry($pack, $offset = $base);
                }
                if (7 === $type) {
                    $deltas[] = $data;
                    list($name, $data) = $this->read($base);
                } else {
                    $name = self::PACK_TYPES[$type] ?? '';
                }
                foreach (array_reverse($deltas) as $delta) $data = self::patch($data, $delta);
                return array($name, $data);
            }
            return null;
        }

        /** 索引里第一个不小于 $bin 的对象序号 */
        private static function position(string $index, int $count, string $bin): int
        {
            $low = 0;
            while ($low < $count) {
                $middle = ($low + $count) >> 1;
                if (strcmp(substr($index, 1032 + 20 * $middle, 20), $bin) < 0) $low = $middle + 1;
                else $count = $middle;
            }
            return $low;
        }

        /** pack 里的一个条目。@param resource $pack  @return array [类型号, delta 的基准（6 为偏移，7 为 SHA-1）, 解压后的数据] */
        private static function entry($pack, int $offset): array
        {
            fseek($pack, $offset);
            $chunk = (string)fread($pack, 8192);
            $byte = ord($chunk[0]);
            $type = ($byte >> 4) & 7;
            // 头部其余的位是解压后的长度，用不上：内容对不对由 SHA-1 判断
            for ($p = 1; $byte & 0x80; $p++) $byte = ord($chunk[$p]);
            $base = null;
            if (6 === $type) {
                $byte = ord($chunk[$p++]);
                $distance = $byte & 0x7f;
                while ($byte & 0x80) {
                    $byte = ord($chunk[$p++]);
                    $distance = (($distance + 1) << 7) | ($byte & 0x7f);
                }
                $base = $offset - $distance;
            } elseif (7 === $type) {
                $base = bin2hex(substr($chunk, $p, 20));
                $p += 20;
            }
            $inflate = inflate_init(ZLIB_ENCODING_DEFLATE);
            $data = '';
            for ($chunk = substr($chunk, $p); '' !== $chunk; $chunk = (string)fread($pack, 65536)) {
                $data .= inflate_add($inflate, $chunk);
                if (ZLIB_STREAM_END === inflate_get_status($inflate)) break;
            }
            return array($type, $base, $data);
        }

        /** 用 delta 从基准内容还原出目标内容 */
        private static function patch(string $base, string $delta): string
        {
            $p = 0;
            // 开头两个变长整数是基准和目标的长度
            for ($i = 0; $i < 2; $i++) while (ord($delta[$p++]) & 0x80);
            $out = '';
            while ($p < strlen($delta)) {
                $op = ord($delta[$p++]);
                if (!($op & 0x80)) {
                    $out .= substr($delta, $p, $op);
                    $p += $op;
                    continue;
                }
                $from = $length = 0;
                for ($i = 0; $i < 4; $i++) if ($op & (0x01 << $i)) $from |= ord($delta[$p++]) << (8 * $i);
                for ($i = 0; $i < 3; $i++) if ($op & (0x10 << $i)) $length |= ord($delta[$p++]) << (8 * $i);
                $out .= substr($base, $from, $length ?: 0x10000);
            }
            return $out;
        }
    }

    $out = (string)($argv[1] ?? '');
    $ref = (string)($argv[2] ?? 'HEAD');
    if ($argc > 3 || '' === $ref || !preg_match('/[^\/\\\\]\.zip$/i', $out)) {
        fwrite(STDERR, '用法：php tools/build_release_zip.php <输出.zip> [git-ref，默认 HEAD]' . PHP_EOL);
        exit(2);
    }
    // 读写出现任何警告都算失败（弃用提示除外）
    set_error_handler(static function (int $no, string $message): bool {
        if (!(error_reporting() & $no)) return false;
        throw new RuntimeException($message);
    }, E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
    ini_set('memory_limit', '512M');
    putenv('TZ=UTC'); // zip 里的时间按本地时区写，固定下来才能重复打出同一个包

    $part = $out . '.part';
    try {
        if (!class_exists('ZipArchive')) throw new RuntimeException('需要 PHP 的 zip 扩展');
        require dirname(__DIR__) . '/core/app/Service/System/CloudOpsService.php';

        $git = new ReleaseGitObjects((string)(getenv('GIT_DIR') ?: dirname(__DIR__) . '/.git'));
        list($commit, $tree, $time) = $git->commit($ref);
        $all = $git->files($tree);
        $files = array_filter($all, static fn($path): bool => !release_excluded((string)$path), ARRAY_FILTER_USE_KEY);
        ksort($files, SORT_STRING);
        // 先把内容全部读出来再动输出文件：提交号写错或对象读不出来时，原有的同名包不受影响
        $contents = array_map(static fn(array $file): string => $git->read($file[1])[1], $files);

        foreach (array($out, $part) as $old) if (is_file($old)) unlink($old);
        $zip = new ZipArchive();
        if (true !== $zip->open($part, ZipArchive::CREATE | ZipArchive::OVERWRITE)) throw new RuntimeException('无法写入 ' . $part);
        foreach ($files as $path => list($mode)) {
            $path = (string)$path;
            if (!$zip->addFromString($path, $contents[$path]) || !$zip->setMtimeName($path, $time)
                || !$zip->setExternalAttributesName($path, ZipArchive::OPSYS_UNIX, octdec($mode) << 16)) {
                throw new RuntimeException('无法写入条目 ' . $path);
            }
        }
        if (!$zip->close()) throw new RuntimeException('无法写入 ' . $part);

        if (true !== $zip->open($part, ZipArchive::RDONLY)) throw new RuntimeException('打好的包无法打开');
        $valid = $zip->numFiles === count($files) && CloudOpsService::validateUpgradeZip($zip);
        $zip->close();
        if (!$valid) throw new RuntimeException('没有通过升级包校验');
        $version = CloudOpsService::packageVersionFromZip($part);
        if ('' === $version) throw new RuntimeException('包里的 core/config/config.default.php 读不出版本号');
        rename($part, $out);
    } catch (\Throwable $e) {
        if (is_file($part)) unlink($part);
        fwrite(STDERR, '打包失败：' . $e->getMessage() . PHP_EOL);
        exit(1);
    }

    echo implode(PHP_EOL, array(
        '已生成 ' . $out,
        '  提交    ' . $commit,
        '  版本    ' . $version,
        '  文件    ' . count($files) . ' 个（另有 ' . (count($all) - count($files)) . ' 个按规则排除）',
        '  SHA-256 ' . hash_file('sha256', $out),
    )) . PHP_EOL;
    if (!isset($files['core/config/throttle.default.php'])) {
        fwrite(STDERR, '注意：这个提交里没有 core/config/throttle.default.php，用这个包新装的站不会默认开启限流。改动提交了吗？' . PHP_EOL);
    }
}
