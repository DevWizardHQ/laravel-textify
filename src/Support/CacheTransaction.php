<?php

declare(strict_types=1);

namespace DevWizard\Textify\Support;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\FailoverStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

final class CacheTransaction
{
    // Rows written here stay locked until the app commits, and a deadlock would roll its transaction back.
    public static function holdsWrites(Repository $cache): bool
    {
        $store = $cache->getStore();

        if ($store instanceof FailoverStore) {
            foreach ((new \ReflectionProperty($store, 'stores'))->getValue($store) as $name) {
                if (config("cache.stores.{$name}.driver") === 'database' && self::holdsWrites(Cache::store($name))) {
                    return true;
                }
            }
        }

        return $store instanceof DatabaseStore && $store->getConnection()->transactionLevel() > 0;
    }
}
