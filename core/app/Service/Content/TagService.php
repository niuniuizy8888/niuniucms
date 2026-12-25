<?php
namespace App\Service\Content;

class TagService
{
    /** @return int|false */
    public static function create(array $data)
    {
        if (empty($data)) return FALSE;
        return \App\Repository\RepositoryFactory::tag()->insert($data);
    }

    public static function readByName(string $name): ?array
    {
        $row = \App\Repository\RepositoryFactory::tag()->findOne(array('name' => $name));
        if (!is_array($row)) return NULL;
        tag_format($row);
        return $row;
    }

    public static function readById($tagid): ?array
    {
        $row = \App\Repository\RepositoryFactory::tag()->findOne(array('tagid' => $tagid));
        if (!is_array($row)) return NULL;
        tag_format($row);
        return $row;
    }

    /** @return int|false */
    public static function update($tagid, array $update)
    {
        if (empty($tagid) || empty($update)) return FALSE;
        $result = \App\Repository\RepositoryFactory::tag()->update(array('tagid' => $tagid), $update);
        if (FALSE === $result) return FALSE;
        if (is_array($tagid)) {
            foreach ($tagid as $_tagid) {
                cache_delete('web_tag_' . $_tagid);
            }
        } else {
            cache_delete('web_tag_' . $tagid);
        }
        ArticleTagService::bumpRevision();
        return $result;
    }

    public static function find(int $page, int $pagesize, bool $desc = TRUE): ?array
    {
        $orderby = $desc ? -1 : 1;
        $arrlist = \App\Repository\RepositoryFactory::tag()->find(array('count' => array('>' => 0)), array('tagid' => $orderby), $page, $pagesize, 'tagid');
        if (empty($arrlist)) return NULL;
        $i = 0;
        foreach ($arrlist as &$val) {
            ++$i;
            $val['i'] = $i;
            tag_format($val);
        }
        unset($val);
        return $arrlist;
    }

    public static function findByTagIds($tagids, int $page, int $pagesize): ?array
    {
        $arrlist = \App\Repository\RepositoryFactory::tag()->find(array('tagid' => $tagids), array('tagid' => 1), $page, $pagesize, 'tagid');
        if (empty($arrlist)) return NULL;
        $i = 0;
        foreach ($arrlist as &$val) {
            ++$i;
            $val['i'] = $i;
            tag_format($val);
        }
        unset($val);
        return $arrlist;
    }

    public static function count(): int
    {
        return \App\Repository\RepositoryFactory::tag()->count(array('count' => array('>' => 0)));
    }

    public static function videoFind($tagid, int $page, int $pagesize): ?array
    {
        return TagFlowService::videoFind($tagid, $page, $pagesize);
    }

    public static function videoFindByVid($vid, int $page, int $pagesize)
    {
        return TagFlowService::videoFindByVid($vid, $page, $pagesize);
    }

    /** @return int|false */
    public static function delete($tagid)
    {
        if (empty($tagid)) return FALSE;
        $read = self::readById($tagid);
        if (empty($read)) return FALSE;
        $result = \App\Repository\RepositoryFactory::tag()->delete(array('tagid' => $tagid));
        if (FALSE === $result) return FALSE;
        cache_delete('web_tag_' . $tagid);
        cache_delete('web_tag_' . md5($read['name']));
        ArticleTagService::bumpRevision();
        return $result;
    }

    public static function readByIdCache($tagid): ?array
    {
        $key = 'web_tag_' . $tagid;
        $memoKey = $key . '_' . ArticleTagService::revision();
        static $cache = array();
        if (isset($cache[$memoKey])) return $cache[$memoKey];
        $row = cache_get($key);
        if (NULL === $row) {
            $row = self::readById($tagid);
            $row and cache_set($key, $row, 1800);
        }
        $cache[$memoKey] = is_array($row) ? $row : NULL;
        return $cache[$memoKey];
    }
}
