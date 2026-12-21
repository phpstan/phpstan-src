<?php // lint >= 8.0
namespace CoverageGapTemplateArgumentMarkerUnionParam;

use function PHPStan\Testing\assertType;

/**
 * @template TKey of array-key
 * @template TValue
 * @implements \IteratorAggregate<TKey, TValue>
 */
final class Coll implements \IteratorAggregate
{
	/**
	 * @template K of array-key
	 * @template V
	 * @param callable(TValue, TKey): array<K, V> $callback
	 * @return self<K, V>
	 */
	public function mapWithKeys(callable $callback): self
	{
		throw new \LogicException();
	}

	/**
	 * @param array<array-key, TKey>|string $keys
	 * @return self<TKey, TValue>
	 */
	public function only(array|string $keys): self
	{
		return $this;
	}

	/** @return \ArrayIterator<TKey, TValue> */
	public function getIterator(): \ArrayIterator
	{
		return new \ArrayIterator([]);
	}
}

/**
 * @param Coll<int, string> $names
 * @param list<string> $wanted
 */
function widened(Coll $names, array $wanted): void
{
	$byKey = $names->mapWithKeys(fn (string $name): array => [mb_strtolower($name) => $name]);
	assertType('CoverageGapTemplateArgumentMarkerUnionParam\Coll<string, string>', $byKey); // could be CoverageGapTemplateArgumentMarkerUnionParam\Coll<lowercase-string, string>
	assertType('CoverageGapTemplateArgumentMarkerUnionParam\Coll<string, string>', $byKey->only($wanted)); // could be CoverageGapTemplateArgumentMarkerUnionParam\Coll<lowercase-string, string>
}

/**
 * @param Coll<int, string> $names
 */
function kept(Coll $names): void
{
	$byKey = $names->mapWithKeys(fn (string $name): array => [mb_strtolower($name) => $name]);
	assertType('CoverageGapTemplateArgumentMarkerUnionParam\Coll<lowercase-string, string>', $byKey);
	assertType('CoverageGapTemplateArgumentMarkerUnionParam\Coll<lowercase-string, string>', $byKey->only('a'));
}
