<?php declare(strict_types = 1);

namespace Bug16003;

use function PHPStan\Testing\assertType;

class Item {}

class Builder
{
	/**
	 * @phpstan-assert CountBuilder $this
	 */
	public function selectCount(): static
	{
		return $this;
	}

	/** @return list<mixed> */
	public function getResult(): array
	{
		return [];
	}
}

class CountBuilder extends Builder
{
	/** @return list<array{1: int}> */
	#[\Override]
	public function getResult(): array
	{
		return [];
	}
}

/**
 * @param list<mixed> $rows
 */
function countRows(array $rows): int
{
	return count($rows);
}

/**
 * @param list<Item> $items
 */
function useItems(array $items): void
{
}

function doFoo(Builder $builder): void
{
	// the assertion is about the clone, which is thrown away
	$count = countRows((clone $builder)->selectCount()->getResult());

	// a new clone of the unchanged $builder
	$current = clone $builder;
	assertType('Bug16003\Builder', $current);
	assertType('list<mixed>', $current->getResult());
	useItems($current->getResult());

	echo $count;
}

function doStatement(Builder $builder): void
{
	(clone $builder)->selectCount();
	assertType('Bug16003\Builder', clone $builder);
	assertType('Bug16003\Builder', $builder);

	$builder->selectCount();
	assertType('Bug16003\CountBuilder', $builder);
}

function doNew(): void
{
	(new Builder())->selectCount();
	assertType('Bug16003\Builder', new Builder());
}

function doInstanceof(Builder $builder): void
{
	assert((clone $builder) instanceof CountBuilder);
	assertType('Bug16003\Builder', clone $builder);

	assert(is_a(clone $builder, CountBuilder::class));
	assertType('Bug16003\Builder', clone $builder);

	assert(is_a(new Builder(), CountBuilder::class));
	assertType('Bug16003\Builder', new Builder());
}
