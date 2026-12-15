<?php

declare(strict_types=1);

namespace Yiisoft\Data\Cycle\Reader\Cache;

use Countable;

final class CachedCount
{
    /**
     * @var non-negative-int|null
     */
    private ?int $count = null;

    public function __construct(private ?Countable $collection) {}

    /**
     * @return non-negative-int
     */
    public function getCount(): int
    {
        return $this->count ?? $this->cacheCount();
    }

    /**
     * @return non-negative-int
     */
    private function cacheCount(): int
    {
        /** @var Countable $collection The collection is set until the count is cached. */
        $collection = $this->collection;
        /** @var non-negative-int $count */
        $count = $collection->count();
        $this->count = $count;
        $this->collection = null;

        return $count;
    }
}
