<?php

declare(strict_types=1);

namespace Yiisoft\Data\Cycle\Reader\Cache;

use Generator;

final class CachedCollection
{
    /**
     * @var iterable<array-key, mixed>|null
     */
    private ?iterable $collection = null;

    /**
     * @param iterable<array-key, mixed> $collection
     */
    public function setCollection(iterable $collection): void
    {
        $this->collection = $collection;
    }

    public function isCollected(): bool
    {
        return $this->collection !== null;
    }

    /**
     * @return iterable<array-key, mixed>|null
     */
    public function getCollection(): ?iterable
    {
        return $this->collection;
    }

    /**
     * @return Generator<array-key, mixed>
     */
    public function getGenerator(): Generator
    {
        if ($this->collection !== null) {
            yield from $this->collection;
        }
    }
}
