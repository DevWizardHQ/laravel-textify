<?php

declare(strict_types=1);

namespace DevWizard\Textify\Support;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\Repository;

final class CacheTransaction
{
    // Rows written here stay locked until the app commits, and a deadlock would roll its transaction back.
    public static function holdsWrites(Repository $cache): bool
    {
        $store = $cache->getStore();

        return $store instanceof DatabaseStore && $store->getConnection()->transactionLevel() > 0;
    }
}
