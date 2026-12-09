<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug10735;

use function PHPStan\Testing\assertType;

/**
 * @template T
 */
class Map
{
	/** @param array<T> $pairs */
	function __construct(private array $pairs)
	{}

	/** @return T|null */
	function get(string|int $key): mixed
	{
		return $this->pairs[$key] ?? null;
	}

	/** @param T $value */
	function set(string|int $key, mixed $value): void
	{
		$this->pairs[$key] = $value;
	}

	/**
	 * @param callable(array-key, T):array-key $mapper
	 * @return Map<Map<T>>
	 */
	function group(callable $mapper): Map
	{
		/** @var Map<Map<T>> $mapOfGroups */
		$mapOfGroups = new Map([]);
		assertType('Bug10735\\Map<Bug10735\\Map<T (class Bug10735\\Map, argument)>>', $mapOfGroups);
		
		foreach ($this->pairs as $key => $value) {
			$groupKey = $mapper($key, $value);
			$group = $mapOfGroups->get($groupKey);

			assertType('Bug10735\\Map<T (class Bug10735\\Map, argument)>|null', $group);

			if ($group === null) {
				/** @var Map<T> $group */
				$group = new Map([]);
				$mapOfGroups->set($groupKey, $group);
			}

			$group->set($key, $value);
		}

		return $mapOfGroups;
	}
}

