<?php declare(strict_types = 1);

namespace Bug16052;

function run(QueryBuilder $queryBuilder): void
{
	$queryBuilder->getQuery();
}

/**
 * @template-covariant TKey
 * @template-covariant TResult
 */
final class Query
{
}

class QueryBuilder
{

	/**
	 * @return Query<mixed>
	 */
	public function getQuery()
	{
		return new Query();
	}

}
