<?php
namespace App\Service\Content;

class FavoriteService extends AbstractReactionService
{
    protected static function repo(): \App\Repository\DbTableRepository { return \App\Repository\RepositoryFactory::favorite(); }
    protected static function counterColumn(): string { return 'favorites'; }
    protected static function cachePrefix(): string { return 'fav_check_'; }
}
