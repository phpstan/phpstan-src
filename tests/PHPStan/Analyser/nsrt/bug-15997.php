<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug15997;

use LogicException;
use function array_key_first;
use function array_key_last;
use function array_search;
use function PHPStan\Testing\assertType;

class Foo
{

	/**
	 * @param list<array{name: string, periods: list<array{when: string, events: list<string>}>}> $sections
	 */
	public function withEvent(array $sections, string $event): void
	{
		$section = array_key_last($sections) ?? throw new LogicException('no section');
		$period = array_key_last($sections[$section]['periods']) ?? throw new LogicException('no period');
		$sections[$section]['periods'][$period]['events'] = [...$sections[$section]['periods'][$period]['events'], $event];
		assertType('non-empty-list<array{name: string, periods: list<array{when: string, events: list<string>}>}>', $sections);
	}

	/**
	 * @param array<string, array{when: string, count: int}> $rows
	 */
	public function writes(array $rows): void
	{
		$first = array_key_first($rows) ?? throw new LogicException('no row');
		$rows[$first]['count'] = 1;
		assertType('non-empty-array<string, array{when: string, count: int}>', $rows);
	}

	/**
	 * @param array<string, array{when: string, count: int}> $rows
	 * @param array{when: string, count: int} $row
	 */
	public function keyMayNotBeFound(array $rows, array $row): void
	{
		$key = array_search($row, $rows, true) ?? throw new LogicException('never null');
		assertType('string|false', $key);
		assertType('array<string, array{when: string, count: int}>', $rows);
	}

	/**
	 * @param array<string, array{when: string, count: int}> $rows
	 */
	public function otherKey(array $rows): void
	{
		$key = array_key_first($rows) ?? 'other';
		$rows[$key]['count'] = 1;
		assertType('non-empty-array<string, array{when: string, count: int}|array{when?: string, count: 1}>', $rows);
	}

	/**
	 * @param array<string, int> $rows
	 */
	public function keyComparedWithTrue(array $rows): void
	{
		if (($first = array_key_first($rows)) !== true) {
			assertType('string|null', $first);
			assertType('array<string, int>', $rows);
		}
		if (($found = array_search(5, $rows, true)) !== true) {
			assertType('string|false', $found);
			assertType('array<string, int>', $rows);
		}
	}

	/**
	 * @param array<string, int|string> $rows
	 */
	public function searchThatMayBeLoose(array $rows, bool $strict): void
	{
		$key = array_search(5, $rows, $strict);
		if ($key !== false) {
			assertType('int|string', $rows[$key]);
		}

		$key = array_search(5, $rows, 1);
		if ($key !== false) {
			assertType('int|string', $rows[$key]);
		}

		$key = array_search(5, $rows, true);
		if ($key !== false) {
			assertType('5', $rows[$key]);
		}
	}

}
