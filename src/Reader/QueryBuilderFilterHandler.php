<?php

declare(strict_types=1);

namespace Yiisoft\Data\Cycle\Reader;

use Yiisoft\Data\Reader\FilterInterface;

interface QueryBuilderFilterHandler
{
    /**
     * Get matching filter class name.
     *
     * If the filter is active, a corresponding handler will be used during matching.
     *
     * @return string The filter class name.
     *
     * @return class-string
     */
    public function getFilterClass(): string;

    /**
     * @param array<class-string, QueryBuilderFilterHandler> $handlers
     *
     * @return array<mixed> The arguments for the `where()` method of the query builder.
     */
    public function getAsWhereArguments(FilterInterface $filter, array $handlers): array;
}
