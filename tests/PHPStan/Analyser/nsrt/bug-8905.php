<?php declare(strict_types = 1);

namespace Bug8905;

use function PHPStan\Testing\assertType;

interface QueryResponseInterface {}

/**
 * @template T of QueryResponseInterface
 */
interface QueryInterface {}

/**
 * @template T of QueryResponseInterface
 *
 * @extends QueryInterface<T>
 */
interface CacheableQueryInterface extends QueryInterface {}

interface QueryCacheRepositoryInterface
{
    /**
     * @template T of QueryResponseInterface
     *
     * @param CacheableQueryInterface<T> $query
     *
     * @return T|null
     */
    public function get(CacheableQueryInterface $query): ?QueryResponseInterface;
}

interface QueryBusInterface
{
    /**
     * @template T of QueryResponseInterface
     *
     * @param QueryInterface<T> $query
     *
     * @return T
     */
    public function handle(QueryInterface $query): QueryResponseInterface;
}

class QueryBus implements QueryBusInterface {
	
	public QueryCacheRepositoryInterface $queryCacheRepository;

    public function handle(QueryInterface $query): QueryResponseInterface
	{
		$response = null;

		if ($query instanceof CacheableQueryInterface) {
			assertType('Bug8905\\CacheableQueryInterface<T of Bug8905\\QueryResponseInterface (method Bug8905\\QueryBusInterface::handle(), argument)>', $query);
			$response = $this->queryCacheRepository->get($query);
		}
		
		if ($response === null) {
			throw new \RuntimeException (); // Would warm cache here
		}

		return $response;
	}
}

