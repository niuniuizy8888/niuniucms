<?php
namespace App\Service\Content;

class LikeService extends AbstractReactionService
{
    protected static function repo(): \App\Repository\DbTableRepository { return \App\Repository\RepositoryFactory::like(); }
    protected static function counterColumn(): string { return 'likes'; }
    protected static function cachePrefix(): string { return 'like_check_'; }
}
