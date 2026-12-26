<?php
namespace App\Service\System;

/**
 * 远程海报本地缩略图（R7-P09）
 *
 * 背景：首页/列表 227 张远程海报来自第三方图床，客户端多域连接 + 无尺寸约束。
 * 设计（灰度安全、无运行时阻塞）：
 *   - url()      ：渲染期只查本地是否已有缩略图，有则返回本地 URL，无则**原样回退远程 URL**
 *                  （绝不在渲染路径出网，未预热时行为与改造前逐字节一致）。
 *   - generate() ：批量/后台调用——outbound_url_safe 统一 SSRF 网关 + finfo MIME 校验 +
 *                  体积上限 + GD 缩放，落 upload/thumb/<aa>/<sha1>.jpg；任何失败返回 null。
 * 缩略图键含源 URL 与目标宽度；同一源不同宽度各自缓存。
 */
class ThumbnailService
{
    const REL_DIR = 'upload/thumb/';
    const MAX_BYTES = 3145728;     // 源图体积上限 3MB
    const MAX_PIXELS = 16000000;   // 像素上限 16MP，防止压缩像素炸弹 OOM；解码前还会按剩余内存再判一次
    const MAX_DIM = 10000;         // 单边最大像素
    const MAX_WIDTH = 300;         // 缩略最大宽度
    const JPEG_QUALITY = 82;

    /** 渲染期：本地有缩略图用本地，否则回退原图（远程）；相对/站内地址原样返回 */
    public static function url(string $src, int $w = self::MAX_WIDTH): string
    {
        $src = trim($src);
        if ($src === '' || 0 !== stripos($src, 'http')) return $src;
        $w = max(60, min(intval($w), 600));
        $rel = self::cacheRel($src, $w);
        return is_file(\APP_PATH . $rel) ? self::publicUrl($rel) : $src;
    }

    /** 本地是否已有可用的缩略图（不出网、不生成）；判定与 generate() 开头的「已生成」一致，空文件不算 */
    public static function hasThumb(string $src, int $w = self::MAX_WIDTH): bool
    {
        $src = trim($src);
        if ($src === '' || 0 !== stripos($src, 'http')) return false;
        $file = \APP_PATH . self::cacheRel($src, max(60, min($w, 600)));
        return is_file($file) && @filesize($file) > 0;
    }

    /** 生成缩略图；成功返回相对路径（upload/thumb/...），失败返回 null（fail-safe） */
    public static function generate(string $src, int $w = self::MAX_WIDTH): ?string
    {
        $src = trim($src);
        if ($src === '' || 0 !== stripos($src, 'http')) return null;
        $w = max(60, min(intval($w), 600));
        $rel = self::cacheRel($src, $w);
        $dest = \APP_PATH . $rel;
        if (is_file($dest) && @filesize($dest) > 0) return $rel;

        // 统一出站 SSRF 网关（scheme + 全记录 DNS + 内网段 + IP 固定）；不通过直接放弃
        if (!function_exists('outbound_url_safe') || !function_exists('https_request')) return null;
        if (!outbound_url_safe($src)) return null;
        $data = @https_request($src, '', '', 8, 0, self::MAX_BYTES); // 批量场景 8s 足够，直接按上限截断
        if (!is_string($data) || $data === '' || strlen($data) > self::MAX_BYTES) return null;

        // 真实 MIME（fileinfo 必需；缺失 fail-closed）
        if (!function_exists('finfo_open')) return null;
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $fi ? (string)finfo_buffer($fi, $data) : '';
        $fi and (PHP_VERSION_ID < 80500) and finfo_close($fi);
        if (strpos($mime, 'image/') !== 0 || stripos($mime, 'image/svg') === 0) return null;

        // 解码前先看图片头：只收允许的格式，像素数和解码内存都不能超限，防止体积很小、像素很大的图片耗尽内存
        $dim = @getimagesizefromstring($data);
        if (!is_array($dim) || !in_array((int)($dim[2] ?? 0), StorageService::ALLOWED_IMAGETYPES, true)) return null;
        $iw = (int)$dim[0];
        $ih = (int)$dim[1];
        if ($iw < 1 || $ih < 1 || $iw > self::MAX_DIM || $ih > self::MAX_DIM || ((float)$iw * (float)$ih) > self::MAX_PIXELS) {
            return null;
        }
        $tw = min($iw, $w);
        $th = $iw > $w ? max(1, (int)round($ih * $w / $iw)) : $ih;
        if (self::decodeBytes($iw, $ih, (int)$dim[2]) + self::decodeBytes($tw, $th, IMAGETYPE_JPEG) > memory_headroom()) return null;

        if (!function_exists('imagecreatefromstring')) return null;
        $src_img = @imagecreatefromstring($data);
        if (!$src_img) return null;
        // JPEG 没有透明通道：先铺白底再画上去，否则 PNG/GIF/WebP 的透明区域会变成黑色
        $img = @imagecreatetruecolor($tw, $th);
        if (!$img) return null;
        imagefill($img, 0, 0, (int)imagecolorallocate($img, 255, 255, 255));
        imagealphablending($img, true);
        if (!imagecopyresampled($img, $src_img, 0, 0, 0, 0, $tw, $th, imagesx($src_img), imagesy($src_img))) return null;
        unset($src_img);
        $dir = dirname($dest);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return null;
        $tmp = $dest . '.tmp.' . getmypid() . '.' . mt_rand(100000, 999999);
        $ok = @imagejpeg($img, $tmp, self::JPEG_QUALITY);
        if ($ok && !@rename($tmp, $dest)) {
            @unlink($tmp);
            $ok = false;
        } elseif (!$ok) {
            @unlink($tmp);
        }
        return $ok ? $rel : null;
    }

    /**
     * 一张图在 GD 里大约占多少内存：每像素按 5 字节算，且每行（每像素 4 字节）按 4KB 取整；
     * PNG 解码时还要同时放一份原始像素，每像素再加 4 字节。
     */
    private static function decodeBytes(int $w, int $h, int $type): int
    {
        $bytes = max($w * 5, (int)ceil($w / 1024) * 4096);
        return $h * ($type === IMAGETYPE_PNG ? $bytes + $w * 4 : $bytes);
    }

    /**
     * 缩略图落盘相对路径的纯函数映射：sha1("源URL|宽度") → upload/thumb/<哈希前2位>/<哈希>.jpg。
     * 源 URL 或宽度任一变化即换键（同源不同宽各自独立缓存）；两级目录摊平文件数。
     * 不判存在性、不出网——存在性检查在 url()/generate()。
     * @param string $src 远程源图 URL（调用方已保证非空且 http 前缀）
     * @param int $w 目标宽度（内部 intval 参与哈希）
     * @return string 相对 APP_PATH 的路径，签名已声明 string
     */
    private static function cacheRel(string $src, int $w): string
    {
        $h = sha1($src . '|' . intval($w));
        return self::REL_DIR . substr($h, 0, 2) . '/' . $h . '.jpg';
    }

    /**
     * 相对路径 → 浏览器可见 URL：剥离 rel 的 'upload/' 段后接 conf['upload_url'] 基址
     * （配置缺失/非数组回落 '/upload/'）。基址可指向 CDN/独立域，但拼接不做 URL 校验——
     * 私有方法现仅 url() 一处调用且喂 cacheRel 产物，新增调用方勿传外部输入。
     * @param string $rel cacheRel() 产出的相对路径
     * @return string 签名已声明 string
     */
    private static function publicUrl(string $rel): string
    {
        // A generated thumbnail is local until explicitly migrated; FTP defaults must not repoint it.
        return AttachmentStorage::localUrl($rel);
    }
}
