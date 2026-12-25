<?php
namespace App\Service\Content;

/**
 * 收藏 / 点赞互动服务共同底座（FavoriteService 与 LikeService 原先 100% 镜像复制）。
 */
abstract class AbstractReactionService
{
    abstract protected static function repo(): \App\Repository\DbTableRepository;

    abstract protected static function counterColumn(): string;

    abstract protected static function cachePrefix(): string;

    /** @return int|false */
    public static function add($aid, $uid, $model)
    {
        $data = array(
            'uid' => intval($uid),
            'model' => intval($model),
            'create_date' => time(),
            'vid' => NULL,
            'aid' => NULL,
        );
        if (1 == intval($model)) {
            $data['aid'] = intval($aid);
        } else {
            $data['vid'] = intval($aid);
        }
        $result = static::repo()->insert($data);
        static::clearCheckCache($aid, $uid, $model);
        return $result;
    }

    /** @return int|false */
    public static function remove($aid, $uid, $model)
    {
        $cond = array('uid' => intval($uid), 'model' => intval($model));
        if (1 == intval($model)) {
            $cond['aid'] = intval($aid);
        } else {
            $cond['vid'] = intval($aid);
        }
        $result = static::repo()->delete($cond);
        static::clearCheckCache($aid, $uid, $model);
        return $result;
    }

    public static function check($aid, $uid, $model): bool
    {
        if (empty($uid)) return false;
        $key = static::checkCacheKey($aid, $uid, $model);
        $result = cache_get($key);
        if (NULL === $result) {
            $cond = array('uid' => intval($uid), 'model' => intval($model));
            if (1 == intval($model)) {
                $cond['aid'] = intval($aid);
            } else {
                $cond['vid'] = intval($aid);
            }
            $result = static::repo()->count($cond) > 0;
            cache_set($key, $result ? 1 : 0, 300);
        }
        return $result == 1;
    }

    public static function incrementCounter($aid, $model): void
    {
        $aid = intval($aid);
        $col = static::counterColumn();
        \App\Repository\DbTableRepository::withoutPageCacheBump(static function () use ($aid, $model, $col) {
            if (1 == intval($model)) {
                \App\Repository\RepositoryFactory::art()->update(array('aid' => $aid), array($col . '+' => 1));
                content_cache_delete('art_', $aid);
                return;
            }
            \App\Repository\RepositoryFactory::vod()->update(array('vid' => $aid), array($col . '+' => 1));
            content_cache_delete('vod_', $aid);
        });
    }

    /** 带 > 0 钳制，防止并发重复取消导致无符号列下溢或负漂移 */
    public static function decrementCounter($aid, $model): void
    {
        $aid = intval($aid);
        $col = static::counterColumn();
        \App\Repository\DbTableRepository::withoutPageCacheBump(static function () use ($aid, $model, $col) {
            if (1 == intval($model)) {
                \App\Repository\RepositoryFactory::art()->update(array('aid' => $aid, $col => array('>' => 0)), array($col . '-' => 1));
                content_cache_delete('art_', $aid);
                return;
            }
            \App\Repository\RepositoryFactory::vod()->update(array('vid' => $aid, $col => array('>' => 0)), array($col . '-' => 1));
            content_cache_delete('vod_', $aid);
        });
    }

    public static function countByUser($uid, $model): int
    {
        return static::repo()->count(array(
            'uid' => intval($uid),
            'model' => intval($model),
        ));
    }

    public static function listByUser($uid, $page, $limit, $model): array
    {
        return static::repo()->find(
            array('uid' => intval($uid), 'model' => intval($model)),
            array('id' => -1),
            intval($page),
            intval($limit),
            'id',
            array('id', 'uid', 'vid', 'aid', 'model', 'create_date')
        );
    }

    protected static function checkCacheKey($aid, $uid, $model): string
    {
        return static::cachePrefix() . intval($uid) . '_' . intval($aid) . '_' . intval($model);
    }

    protected static function clearCheckCache($aid, $uid, $model): void
    {
        cache_delete(static::checkCacheKey($aid, $uid, $model));
    }
}
