<?php
namespace App\Service\Collection\Traits;

use App\Service\Collection\CollectionCategoryService;

/**
 * 图文采集入库、封面同步与 HTML 白名单净化（从 ApiExecutionService 拆分）
 */
trait ApiArtImportTrait
{
    /**
     * 图文采集页入库：按 conf['bind'][$code]「源类型名→cid」逐条处理——
     * 名称 htmlspecialchars(ENT_QUOTES)、pic 仅认 http(s) 且 html_entity_decode 后过 xn_url_strip、
     * content html_entity_decode + mac://→https:// 替换后过 xn_html_safe（富文本入库白名单，红线 §二.4）；
     * 按名查重不存在 → RepositoryFactory::art()->insert → art_aid_create → 分类计数+1 →
     * 文章专用标签（ArticleTagService::post + 120 字符截断）经 art_update 补写；已存在则跳过。
     * 定时采集使用 strict 模式：文章、分类关联与计数按页提交，数据库失败抛异常供任务重试。
     * @param array $apidate fetchJson/fetchArtJson 的返回结构（须含 'data' 源数据行列表）
     * @param string $code 采集源编码
     * @return array 每条一行的展示文本（名称已转义），供拼接输出
     */
    public static function importArtData($apidate, $code, bool $strict = false, ?array &$skipped = null)
    {
        $skipped = array('confirm' => 0, 'origin' => 0, 'unbound' => 0);
        \App\Service\System\ArticleTagSchema::ensureReady();
        $conf = _SERVER('conf');
        if (!isset($conf['bind'][$code])) {
            throw new \RuntimeException(lang('api_no_set'));
        }
        $ress = array();
        $db = _SERVER('db');
        $pdo = $db->connect();
        if (!$pdo) throw new \RuntimeException('采集数据库暂不可用，请稍后重试');
        // 同站文章采集按页串行写入，防止并发 cron/手动任务重复插入同名文章
        $lock = 'collect_art_' . substr(hash('sha256', $db->tablepre . $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 32);
        $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 30)');
        $lockStmt->execute(array($lock));
        if ((int)$lockStmt->fetchColumn() !== 1) throw new \RuntimeException('其他文章采集正在入库，请稍后重试当前页');
        $touched = $tagCache = array();
        if ($strict && ($db->inTransaction() || !$db->beginTransaction())) {
            $relStmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $relStmt->execute(array($lock));
            throw new \RuntimeException('无法开始文章采集事务，请重试');
        }
        try {
        // 逐条写入时不推进整页缓存版本：事务提交前刷新，访客会把旧内容重新写回缓存；提交后在下面统一刷新一次
        \App\Repository\DbTableRepository::withoutPageCacheBump(function () use (
            &$touched, &$tagCache, &$ress, &$skipped, $db, $pdo, $lock, $conf, $code, $apidate, $strict
        ) {
        try {
            $apicate = CollectionCategoryService::validBindings((array)$conf['bind'][$code], 1);
            foreach ($apidate['data'] as $k => $v) {
                $color = 'red';
                $des = '';
                $msg = '';
                $arr = array();
                // importArtData 是公开入口，源数据行可能缺字段：补默认值，免得 PHP 8 报未定义键和 null 参数
                $v = (array)$v + array('type_name' => '', 'art_name' => '');
                if (!isset($apicate[$v['type_name']])) {
                    $skipped['unbound']++;
                    $des = lang('api_type_ok') . htmlspecialchars((string)$v['type_name'], ENT_QUOTES, 'UTF-8');
                } elseif (empty($v['art_name'])) {
                    $des = '名称不得为空';
                } else {
                    $arr['name'] = \App\Service\Content\VideoService::fitText(htmlspecialchars((string)$v['art_name'], ENT_QUOTES, 'UTF-8'), 255);
                    $arr['views'] = max(0, min(2147483647, intval($v['art_hits'] ?? 0)));
                    $picRaw = preg_match('#^https?://#i', (string)($v['art_pic'] ?? '')) ? xn_url_strip(html_entity_decode((string)$v['art_pic'])) : '';
                    $arr['pic'] = \App\Service\Content\VideoService::fitText($picRaw, 1024);
                    $arr['create_date'] = time();
                    $cid = $apicate[$v['type_name']];
                    $arr['cid'] = $cid;
                    $get_tag = get_tag($v['art_name']);
                    $tags = $v['type_name'] . ',' . $get_tag;
                    $arr['content'] = self::sanitizeImportedArtContent($v['art_content'] ?? '');
                    // 先开单篇事务再查重：读写分离时事务内的查询走主库，从库还没同步到的同名文章也查得到
                    $rowTx = $rows = false;
                    $dedupError = '';
                    try {
                        if (!$strict && !$db->inTransaction()) {
                            $rowTx = (bool)$db->beginTransaction();
                            if (!$rowTx) throw new \RuntimeException('无法开始单篇文章事务');
                        }
                        // 查重口径同入库（转义后文本），原文比对会让带 & < > " ' 的标题重复入库
                        $rows = \App\Repository\RepositoryFactory::art()->builder()
                            ->select(array('aid', 'content', 'pic'))->where('name', '=', $arr['name'])->limit(1)->get();
                    } catch (\Throwable $dedupErr) {
                        if ($strict) throw $dedupErr;
                        $dedupError = $dedupErr->getMessage();
                    }
                    if ($rows === false) {
                        if ($strict) throw new \RuntimeException('文章查重失败，本页已回滚，请重试');
                        // 查不出结果不等于没有同名文章，这一篇跳过，下次采集再试
                        if ($rowTx) $db->rollBack();
                        xn_log('article duplicate check failed, row skipped: ' . $arr['name'] . ('' === $dedupError ? '' : ' (' . $dedupError . ')'), 'error');
                        $ress[] = ($k + 1) . '、' . htmlspecialchars((string)$v['art_name'], ENT_QUOTES, 'UTF-8') . " <font color='red'>" . lang('api_db_err') . '</font>';
                        continue;
                    }
                    $info = $rows[0] ?? null;
                    if ($info && $rowTx) {
                        // 已有文章只做单条补全，不需要事务
                        $db->rollBack();
                        $rowTx = false;
                    }
                    if (!$info) {
                        try {
                            $aid = \App\Repository\RepositoryFactory::art()->insert($arr);
                            if (!$aid || (int)$aid <= 0) {
                                if ($strict) throw new \RuntimeException('文章入库失败，本页已回滚，请重试');
                                if ($rowTx) $db->rollBack();
                                $color = 'red';
                                $des = lang('api_db_err');
                            } else {
                                $aid = (int)$aid;
                                $art_aid = array('aid' => $aid, 'cid' => $cid);
                                $indexed = \App\Repository\RepositoryFactory::artAid()->replace($art_aid);
                                if ($indexed === false) {
                                    if ($strict) throw new \RuntimeException('文章分类关联写入失败，本页已回滚，请重试');
                                    if ($rowTx) $db->rollBack();
                                    $color = 'red';
                                    $des = lang('api_db_err');
                                } else {
                                    $counted = \App\Service\Content\CateService::update(intval($cid), array('arts+' => 1));
                                    if (!$counted) {
                                        if ($strict) throw new \RuntimeException('文章分类计数更新失败，本页已回滚，请重试');
                                        if ($rowTx) $db->rollBack();
                                        $color = 'red';
                                        $des = lang('api_db_err');
                                    } else {
                                        $vod_update = array();
                                        $rawTagJson = \App\Service\Content\ArticleTagService::post($aid, $cid, $tags, false);
                                        $tag_json = \App\Service\Content\TagFlowService::fitTagJson($rawTagJson);
                                        if ($tag_json !== $rawTagJson) {
                                            \App\Service\Content\ArticleTagService::sync($aid, \App\Service\Content\ArticleTagService::map($tag_json), false);
                                        }
                                        $rowTags = (array)json_decode($tag_json, true);
                                        !empty($tag_json) and $vod_update['tag'] = $tag_json;
                                        if (!empty($vod_update) && FALSE === \App\Service\Content\ArtService::update($aid, $vod_update)) {
                                            if ($strict) throw new \RuntimeException('文章标签保存失败，本页已回滚，请重试');
                                            xn_log('article tag update failed: aid=' . $aid, 'error');
                                            $msg .= '（标签写入失败）';
                                        }
                                        if ($rowTx && !$db->commit()) {
                                            // 事务没有结束的话要在这里收掉，否则后面的文章都会写进这个失败的事务
                                            if ($db->inTransaction()) $db->rollBack();
                                            $color = 'red';
                                            $des = lang('api_db_err');
                                        } else {
                                            $touched[$aid] = $aid;
                                            $tagCache += $rowTags;
                                            $color = 'green';
                                            $des = lang('api_db_ok');
                                        }
                                    }
                                }
                            }
                        } catch (\Throwable $rowErr) {
                            if ($rowTx) $db->rollBack();
                            if ($strict) throw $rowErr;
                            xn_log('article row import failed: ' . $rowErr->getMessage(), 'error');
                            $color = 'red';
                            $des = lang('api_db_err');
                        }
                    } else {
                        $art_update = array();
                        if (!self::artContentHasText($info['content'] ?? '') && self::artContentHasText($arr['content'] ?? '')) {
                            $art_update['content'] = $arr['content'];
                        }
                        if (empty($info['pic']) && !empty($arr['pic'])) {
                            $art_update['pic'] = $arr['pic'];
                        }
                        if (!empty($art_update)) {
                            $aid = intval($info['aid']);
                            if (FALSE === \App\Service\Content\ArtService::update($aid, $art_update)) {
                                if ($strict) throw new \RuntimeException('文章更新失败，本页已回滚，请重试');
                                xn_log('article content patch failed: aid=' . $aid, 'error');
                                $des .= '内容补全失败。';
                            } else {
                                $touched[$aid] = $aid;
                                $des .= '内容补全成功。';
                            }
                        } else {
                            $des .= '内容存在 跳过。';
                        }
                    }
                }
                $ress[] = ($k + 1) . '、' . htmlspecialchars((string)$v['art_name'], ENT_QUOTES, 'UTF-8') . " <font color='{$color}'>" . $des . '</font>' . $msg . '';
            }
            if ($strict && !$db->commit()) throw new \RuntimeException('文章采集提交失败，请重试当前页');
        } catch (\Throwable $e) {
            if ($strict) {
                $db->rollBack();
                $touched = array();
            }
            throw $e;
        } finally {
            try {
                $relStmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $relStmt->execute(array($lock));
            } catch (\Throwable $ignore) {
            }
        }
        });
        } finally {
        // 仅在事务成功提交后（含非严格模式新增/补全）统一失效文章与整页缓存，杜绝回滚误刷缓存与存量补全漏刷缓存；
        // 非严格模式逐篇提交，中途抛错时前面已入库的文章同样要刷新
        if (!empty($touched)) {
            foreach ($touched as $aid) content_cache_delete('art_', $aid);
            foreach ($tagCache as $tagid => $name) {
                cache_delete('web_tag_' . $tagid);
                cache_delete('web_tag_' . md5($name));
            }
            cache_delete('cate-alias-cache');
            cache_delete('catelist');
            page_cache_bump();
            \App\Service\Front\TypeService::bumpFacets();
        }
        }
        if (!empty($conf['down_pic']) && $touched) self::syncArticlePosters($touched);
        return $ress;
    }

    /** Bound source-image downloads for the whole page; deferred images keep their external URLs. */
    private static function syncArticlePosters(array $touched): void
    {
        $deadline = microtime(true) + 20;
        $images = array();
        foreach (array_chunk(array_values($touched), 500) as $ids) {
            $rows = \App\Repository\RepositoryFactory::art()->builder()->select(['aid','pic'])->whereIn('aid', $ids)->get();
            if ($rows === false) { xn_log('article image candidates could not be read; external URLs are preserved', 'attachment_error'); return; }
            foreach ($rows as $image) {
                if (!empty($image['pic']) && preg_match('~^https?://~i', $image['pic'])) $images[$image['pic']][] = (int)$image['aid'];
            }
        }
        if (!$images) return;
        $prefetch = array();
        try {
            if (microtime(true) < $deadline && function_exists('https_request_multi')) {
                // Keep the article image size allowance; total bytes, URL count and deadline are shared per page.
                $prefetch = https_request_multi(array_keys($images), 10, 5, \App\Service\System\AttachmentStorage::MAX_BYTES);
            }
        } catch (\Throwable $e) { xn_log('article image prefetch failed: ' . $e->getMessage(), 'attachment_error'); }
        $ready = count(array_filter($prefetch, static fn($bytes) => is_string($bytes) && $bytes !== ''));
        if (count($images) > $ready) {
            xn_log('article image prefetch deferred ' . (count($images) - $ready) . ' URL(s): request failed or batch limit reached '
                . '(4 concurrent, 24 MiB total, 100 URLs, 20 seconds). External URLs are preserved; retry in attachment management.', 'attachment_error');
        }
        $processed = 0;
        $referencesChanged = false;
        foreach ($images as $source => $aids) {
            $bytes = $prefetch[$source] ?? null;
            // Empty/failed/missing entries must never trigger an unbounded single-image fallback.
            if (!is_string($bytes) || $bytes === '') continue;
            // FTP transfer/verification also share the page deadline. An in-flight transfer
            // may finish under its own timeout, but it cannot start an unlimited series.
            if ($processed >= 100 || microtime(true) >= $deadline) {
                xn_log('article image storage deferred ' . ($ready - $processed) . ' prefetched URL(s): page time/count limit reached. '
                    . 'External URLs are preserved; retry in attachment management.', 'attachment_error');
                break;
            }
            $processed++;
            try {
                $storage = \App\Service\System\AttachmentStorage::settings(true);
                $asset = \App\Service\System\AttachmentService::transfer($source, $storage['backend'], $storage, $bytes);
            } catch (\Throwable $e) { xn_log('article image sync failed: ' . $e->getMessage(), 'attachment_error'); continue; }
            foreach ($aids as $aid) {
                if ($asset['url'] === $source) continue;
                try {
                    $updated = \App\Service\System\AttachmentService::withReference($asset, static fn()=>\App\Repository\RepositoryFactory::art()->update(['aid'=>$aid,'pic'=>$source], ['pic'=>$asset['url']]));
                    if ($updated === false) throw new \RuntimeException('文章图片引用保存失败，已保留原链接');
                    if ($updated) { content_cache_delete('art_', $aid); $referencesChanged = true; }
                } catch (\Throwable $e) { xn_log('article image reference deferred: ' . $e->getMessage(), 'attachment_error'); }
            }
            if (!$storage['keep_local']) {
                try { \App\Service\System\AttachmentService::cleanupLocal($asset); }
                catch (\Throwable $e) { xn_log('article image cleanup deferred: ' . $e->getMessage(), 'attachment_error'); }
            }
        }
        // Pages may have been rendered while posters were downloading after the content commit.
        if ($referencesChanged) page_cache_bump();
    }

    /** 资讯采集补正文：已有文章只在正文确实为空时才补，避免把人工编辑内容覆盖掉。 */
    private static function artContentHasText($html): bool
    {
        $plain = html_entity_decode((string)$html, ENT_QUOTES, 'UTF-8');
        $plain = strip_tags($plain);
        $plain = preg_replace('#(?:&nbsp;|\s|　)+#u', '', $plain);
        return '' !== (string)$plain;
    }

    /**
     * 资讯源正文常带整页 HTML 包裹（<html><body><article>…），旧口径 xn_html_safe() 在这类输入上会整段清空，
     * 导致 art.content 入库为 ''。这里收口为“保留常见正文标签 + 属性审计”，用于第三方资讯采集入库；
     * 前台输出前的复检（ArtService::safeContent）也走这里。
     * @param mixed $html
     * @param bool $decodeEntities 采集源常把整段正文再做一次实体编码，入库时先解一层；
     *        已入库的正文必须传 FALSE，否则文中展示的 &lt;b&gt; 会变成真标签
     */
    public static function sanitizeImportedArtContent($html, bool $decodeEntities = true): string
    {
        $html = (string)$html;
        if (function_exists('mb_scrub')) {
            $html = mb_scrub($html, 'UTF-8');
        }
        if ($decodeEntities) $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $html = str_replace('mac://', 'https://', $html);
        $html = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $html);
        if ('' === trim($html)) return '';

        $allowedTagList = array(
            'img', 'p', 'br', 'b', 'strong', 'i', 'em', 'u', 'ul', 'ol', 'li', 'a', 'span', 'div',
            'blockquote', 'code', 'pre', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr',
            'table', 'thead', 'tbody', 'tr', 'th', 'td',
            'section', 'article', 'aside', 'nav', 'header', 'footer', 'figure', 'figcaption',
        );
        $allowedTagSet = array_fill_keys($allowedTagList, true);
        $voidTagSet = array('img' => true, 'br' => true, 'hr' => true);
        // 不要把 head 加进来：缺 </head> 时 libxml2 只在遇到 HTML4 元素时补上闭合，后面的 <article>、<section> 等正文会留在 head 里。
        // head 里的元数据标签都已逐个列出，head 本身只当外壳拆掉
        $dropSubtreeSet = array_fill_keys(array(
            'script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button',
            'textarea', 'select', 'title', 'meta', 'link', 'base', 'svg', 'math', 'template', 'noscript',
        ), true);
        // 安全加固：不向采集文章开放 id 属性，彻底消除第三方 HTML 覆盖前台既有 DOM 节点 ID（DOM Clobbering）
        $allowedCommon = array('class', 'style', 'title');
        $allowedMap = array(
            'a'   => array('href', 'target', 'rel'),
            'img' => array('src', 'alt', 'width', 'height'),
            'ol'  => array('type', 'start'),
            'ul'  => array('type'),
        );

        // 优先走 DOMDocument 白名单序列化（彻底免疫引号夹带标签 / 畸形闭合标签 / strip_tags 状态机绕过）
        if (class_exists('\DOMDocument')) {
            $prevErrors = libxml_use_internal_errors(true);
            try {
                $dom = new \DOMDocument('1.0', 'UTF-8');
                $wrapped = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div id="__nn_art_root__">' . $html . '</div></body></html>';
                $loaded = @$dom->loadHTML($wrapped, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
                if ($loaded) {
                    $root = $dom->getElementById('__nn_art_root__');
                    if ($root) {
                        $serialize = static function (\DOMNode $node, int $depth) use (&$serialize, $root, $allowedTagSet, $voidTagSet, $dropSubtreeSet, $allowedCommon, $allowedMap): string {
                            if ($depth > 48) return '';
                            $out = '';
                            foreach ($node->childNodes as $child) {
                                if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                                    $out .= htmlspecialchars((string)$child->nodeValue, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                                    continue;
                                }
                                if ($child->nodeType !== XML_ELEMENT_NODE) {
                                    continue;
                                }
                                $tag = strtolower((string)$child->nodeName);
                                // html、body 和上面套的根节点只是外壳：取内容、不计深度。按节点本身认根节点，正文里同 id 的 div 照常处理
                                if ($child === $root || 'html' === $tag || 'body' === $tag) {
                                    $out .= $serialize($child, $depth);
                                    continue;
                                }
                                if (isset($dropSubtreeSet[$tag])) {
                                    continue;
                                }
                                $inner = isset($voidTagSet[$tag]) ? '' : $serialize($child, $depth + 1);
                                if (!isset($allowedTagSet[$tag])) {
                                    $out .= $inner;
                                    continue;
                                }
                                $allowedList = array_merge($allowedCommon, $allowedMap[$tag] ?? array());
                                $cleanMap = array();
                                if ($child->hasAttributes()) {
                                    foreach ($child->attributes as $attr) {
                                        $aname = strtolower((string)$attr->nodeName);
                                        if (!in_array($aname, $allowedList, true)) continue;
                                        $aval = self::sanitizeImportedArtAttributeValue($tag, $aname, (string)$attr->nodeValue);
                                        if (null !== $aval) {
                                            $cleanMap[$aname] = (string)$aval;
                                        }
                                    }
                                }
                                if ('a' === $tag && isset($cleanMap['target']) && '_blank' === strtolower($cleanMap['target'])) {
                                    $cleanMap['rel'] = 'noopener noreferrer';
                                }
                                $attrParts = array();
                                foreach ($cleanMap as $aname => $aval) {
                                    $attrParts[] = sprintf('%s="%s"', $aname, htmlspecialchars($aval, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
                                }
                                $open = '<' . $tag . (empty($attrParts) ? '' : ' ' . implode(' ', $attrParts)) . '>';
                                $out .= isset($voidTagSet[$tag]) ? $open : ($open . $inner . '</' . $tag . '>');
                            }
                            return $out;
                        };
                        // 从整个文档而不是根节点开始：正文里多余的 </div>、</body>、</html> 会提前闭合外壳，后面的段落就落在根节点之外
                        return trim($serialize($dom, 0));
                    }
                }
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($prevErrors);
            }
        }

        // 无 ext-dom 兜底：彻底移除易被畸形标签/斜杠分隔绕过的正则净化，改为复用已验证的 XML_HTMLSax3 白名单 xn_html_safe()；
        // 不可用时 fail-closed 降级为纯文本转义。
        if (function_exists('xn_html_safe')) {
            return trim((string)xn_html_safe($html));
        }
        return trim(nl2br(htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')));
    }

    /** 资讯正文属性值白名单。 */
    private static function sanitizeImportedArtAttributeValue(string $tag, string $name, string $val): ?string
    {
        if ('img' === $tag && 'src' === $name && preg_match('#^data:image/(?:jpg|jpeg|gif|png|webp);base64,[A-Za-z0-9+/=]+$#i', trim($val))) {
            return trim($val);
        }
        if (in_array($name, array('href', 'src', 'action'), TRUE)) {
            $trimmed = trim($val);
            if ($trimmed === '' || self::isDangerousImportedArtProtocol($trimmed)) {
                return 'href' === $name ? '#' : NULL;
            }
            return $trimmed;
        }
        if ('target' === $name) {
            $t = strtolower(trim($val));
            return in_array($t, array('_blank', '_self'), TRUE) ? $t : NULL;
        }
        if ('style' === $name) {
            return self::auditImportedArtInlineStyle($val);
        }
        if ('id' === $name) {
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9\-_:.]*\z/', $val)) return NULL;
            if (in_array(strtolower($val), array('location', 'closed', 'frames', 'length', 'name', 'opener', 'status'), TRUE)) return NULL;
        }
        return $val;
    }

    /** URL 协议正向白名单：仅允许 http/https、单斜杠站内路径、#锚点或无协议前缀的相对路径。 */
    private static function isDangerousImportedArtProtocol(string $val): bool
    {
        $normalized = html_entity_decode($val, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $normalized = (string)preg_replace('/[\s\x00-\x1F\x7F-\x9F\xAD]/u', '', $normalized);
        if ($normalized === '' || preg_match('#^[/\\\\]{2}#', $normalized)) {
            return TRUE;
        }
        if (preg_match('#^(https?://|/(?![/\\\\])|\#)#i', $normalized)) {
            return FALSE;
        }
        // 无冒号且在首个 / ? # 之前不含协议分隔符的相对路径放行
        if (!preg_match('#^[^/?\#]*:#', $normalized)) {
            return FALSE;
        }
        return TRUE;
    }

    /**
     * 行内样式正向白名单净化：逐条解析属性名与纯净值并重新拼装输出（绝不原样返回原始 $style），
     * 彻底杜绝引号内 `/*...*\/` 与正则注释剥离词法失步导致的定位遮罩（position/inset/z-index）或外链 url() 绕过。
     */
    private static function auditImportedArtInlineStyle(string $style): ?string
    {
        $style = trim($style);
        if ($style === '' || strlen($style) > 1024) return NULL;
        // 含注释定界、反斜杠转义、引号、括号（url/expression/var）或 @ 规则一律直接拒绝或逐条过滤
        static $allowedProps = array(
            'color' => true, 'background-color' => true, 'text-align' => true,
            'font-weight' => true, 'font-style' => true, 'font-size' => true,
            'line-height' => true, 'text-decoration' => true, 'text-indent' => true,
            'letter-spacing' => true, 'margin' => true, 'margin-top' => true,
            'margin-right' => true, 'margin-bottom' => true, 'margin-left' => true,
            'padding' => true, 'padding-top' => true, 'padding-right' => true,
            'padding-bottom' => true, 'padding-left' => true, 'border' => true,
            'border-top' => true, 'border-right' => true, 'border-bottom' => true,
            'border-left' => true, 'border-color' => true, 'border-radius' => true,
            'width' => true, 'max-width' => true, 'height' => true, 'max-height' => true,
            'display' => true,
        );
        static $allowedDisplay = array(
            'block' => true, 'inline' => true, 'inline-block' => true,
            'flex' => true, 'table' => true, 'none' => true,
        );
        $cleanDecls = array();
        foreach (explode(';', $style) as $decl) {
            $decl = trim($decl);
            if ($decl === '') continue;
            $parts = explode(':', $decl, 2);
            if (count($parts) !== 2) continue;
            $prop = strtolower(trim($parts[0]));
            $val = trim((string)preg_replace('/\s+/', ' ', $parts[1]));
            if (!isset($allowedProps[$prop]) || $val === '' || strlen($val) > 64) continue;
            // 值仅允许十六进制颜色或纯字母/数字/小数点/百分号/逗号/空格/连字符（禁止引号、括号、斜杠、反斜杠、冒号）
            if (!preg_match('/^(?:#[0-9a-fA-F]{3,8}|[a-zA-Z0-9.,%\-\s]+)\z/', $val)) continue;
            $valLow = strtolower($val);
            if ($prop === 'display' && !isset($allowedDisplay[$valLow])) continue;
            if (preg_match('/\b(?:expression|javascript|vbscript|behavior|fixed|absolute|sticky|url)\b/', $valLow)) continue;
            $cleanDecls[] = $prop . ': ' . $val;
        }
        return empty($cleanDecls) ? NULL : implode('; ', $cleanDecls);
    }
}
