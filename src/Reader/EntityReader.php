<?php

declare(strict_types=1);

namespace Yiisoft\Data\Cycle\Reader;

use Closure;
use Cycle\Database\Query\SelectQuery;
use Cycle\ORM\Select;
use Cycle\ORM\Select\QueryBuilder;
use Generator;
use InvalidArgumentException;
use Yiisoft\Data\Cycle\Exception\NotSupportedFilterException;
use Yiisoft\Data\Cycle\Reader\FilterHandler\LikeHandler\LikeHandlerFactory;
use Yiisoft\Data\Reader\DataReaderInterface;
use Yiisoft\Data\Reader\Filter\All;
use Yiisoft\Data\Reader\FilterInterface;
use Yiisoft\Data\Reader\Sort;
use Yiisoft\Data\Cycle\Reader\Cache\CachedCollection;
use Yiisoft\Data\Cycle\Reader\Cache\CachedCount;

use function is_int;
use function array_key_exists;

use const SORT_DESC;

/**
 * @template TKey as array-key
 * @template TValue as array|object
 *
 * @implements DataReaderInterface<TKey, TValue>
 */
final class EntityReader implements DataReaderInterface
{
    /**
     * @var Select<object>|(SelectQuery&iterable<array-key, array|object>)
     */
    private Select|SelectQuery $query;
    /**
     * @var non-negative-int|null
     */
    private ?int $limit = null;
    private int $offset = 0;
    private ?Sort $sorting = null;
    private FilterInterface $filter;
    private CachedCount $countCache;
    private CachedCollection $itemsCache;
    private CachedCollection $oneItemCache;
    /**
     * @var array<class-string, QueryBuilderFilterHandler>
     */
    private array $filterHandlers = [];

    /**
     * @param Select<object>|(SelectQuery&iterable<array-key, array|object>) $query
     * @param QueryBuilderFilterHandler[] $extraFilterHandlers
     **/
    public function __construct(Select|SelectQuery $query, array $extraFilterHandlers = [])
    {
        $this->query = clone $query;
        $this->countCache = new CachedCount($this->query);
        $this->itemsCache = new CachedCollection();
        $this->oneItemCache = new CachedCollection();
        /** @var SelectQuery&iterable<array-key, array|object> $query The `Select` proxy passes unknown calls, including `getDriver()`, to its builder. */
        $query = $this->query;
        $likeHandler = LikeHandlerFactory::getLikeHandler($query->getDriver()?->getType() ?? 'SQLite');
        $this->setFilterHandlers(
            new FilterHandler\AllHandler(),
            new FilterHandler\NoneHandler(),
            new FilterHandler\AndXHandler(),
            new FilterHandler\OrXHandler(),
            new FilterHandler\BetweenHandler(),
            new FilterHandler\EqualsHandler(),
            new FilterHandler\EqualsNullHandler(),
            new FilterHandler\GreaterThanHandler(),
            new FilterHandler\GreaterThanOrEqualHandler(),
            new FilterHandler\InHandler(),
            new FilterHandler\LessThanHandler(),
            new FilterHandler\LessThanOrEqualHandler(),
            $likeHandler,
            new FilterHandler\NotHandler(),
            ...$extraFilterHandlers,
        );

        $this->filter = new All();
    }

    public function getSort(): ?Sort
    {
        return $this->sorting;
    }

    /**
     */
    public function withLimit(?int $limit): static
    {
        if ($limit < 0) {
            throw new InvalidArgumentException('$limit must not be less than 0.');
        }
        $new = clone $this;
        if ($new->limit !== $limit) {
            $new->limit = $limit;
            $new->itemsCache = new CachedCollection();
        }
        return $new;
    }

    /**
     */
    public function withOffset(int $offset): static
    {
        $new = clone $this;
        if ($new->offset !== $offset) {
            $new->offset = $offset;
            $new->itemsCache = new CachedCollection();
        }
        return $new;
    }

    /**
     */
    public function withSort(?Sort $sort): static
    {
        $new = clone $this;
        if ($new->sorting !== $sort) {
            $new->sorting = $sort;
            $new->itemsCache = new CachedCollection();
            $new->oneItemCache = new CachedCollection();
        }
        return $new;
    }

    /**
     */
    public function withFilter(FilterInterface $filter): static
    {
        $new = clone $this;
        if ($new->filter !== $filter) {
            $new->filter = $filter;
            $new->itemsCache = new CachedCollection();
            $new->oneItemCache = new CachedCollection();
            $new->resetCountCache();
        }
        return $new;
    }

    public function count(): int
    {
        return $this->countCache->getCount();
    }

    public function read(): iterable
    {
        if ($this->itemsCache->getCollection() === null) {
            $query = $this->buildSelectQuery();
            $this->itemsCache->setCollection($query->fetchAll());
        }

        /** @var iterable<TKey, TValue> $collection */
        $collection = $this->itemsCache->getCollection();

        return $collection;
    }

    public function readOne(): array|object|null
    {
        if (!$this->oneItemCache->isCollected()) {
            $item = $this->itemsCache->isCollected()
                // get the first item from a cached collection
                ? $this->itemsCache->getGenerator()->current()
                // read data with limit 1
                : $this->withLimit(1)->getIterator()->current();
            $this->oneItemCache->setCollection($item === null ? [] : [$item]);
        }

        /** @var TValue|null $item */
        $item = $this->oneItemCache->getGenerator()->current();

        return $item;
    }

    /**
     * Get Iterator without caching
     */
    public function getIterator(): Generator
    {
        yield from $this->itemsCache->getCollection() ?? $this->buildSelectQuery()->getIterator();
    }

    public function getSql(): string
    {
        $query = $this->buildSelectQuery();
        return (string) ($query instanceof Select ? $query->buildQuery() : $query);
    }

    public function getFilter(): FilterInterface
    {
        return $this->filter;
    }

    public function getLimit(): ?int
    {
        return $this->limit;
    }

    public function getOffset(): int
    {
        return $this->offset;
    }

    private function setFilterHandlers(QueryBuilderFilterHandler ...$filterHandlers): void
    {
        $handlers = [];
        foreach ($filterHandlers as $filterHandler) {
            $handlers[$filterHandler->getFilterClass()] = $filterHandler;
        }
        $this->filterHandlers = array_merge($this->filterHandlers, $handlers);
    }

    /**
     * @return Select<object>|(SelectQuery&iterable<array-key, array|object>)
     */
    private function buildSelectQuery(): SelectQuery|Select
    {
        $newQuery = clone $this->query;
        if ($this->offset !== 0) {
            $newQuery->offset($this->offset);
        }
        if ($this->sorting !== null) {
            $newQuery->orderBy($this->normalizeSortingCriteria($this->sorting->getCriteria()));
        }
        if ($this->limit !== null) {
            $newQuery->limit($this->limit);
        }

        $newQuery->andWhere($this->makeFilterClosure($this->filter));

        return $newQuery;
    }

    private function makeFilterClosure(FilterInterface $filter): Closure
    {
        return function (QueryBuilder|SelectQuery $select) use ($filter) {
            if (!array_key_exists($filter::class, $this->filterHandlers)) {
                throw new NotSupportedFilterException($filter::class);
            }
            /** @var QueryBuilderFilterHandler $handler */
            $handler = $this->filterHandlers[$filter::class];
            $select->where(...$handler->getAsWhereArguments($filter, $this->filterHandlers));
        };
    }

    private function resetCountCache(): void
    {
        $newQuery = clone $this->query;
        $newQuery->andWhere($this->makeFilterClosure($this->filter));

        $this->countCache = new CachedCount($newQuery);
    }

    /**
     * @param array<string, int> $criteria
     *
     * @return array<string, string>
     */
    private function normalizeSortingCriteria(array $criteria): array
    {
        foreach ($criteria as $field => $direction) {
            if (is_int($direction)) {
                $direction = match ($direction) {
                    SORT_DESC => 'DESC',
                    default => 'ASC',
                };
            }
            $criteria[$field] = $direction;
        }

        return $criteria;
    }
}
