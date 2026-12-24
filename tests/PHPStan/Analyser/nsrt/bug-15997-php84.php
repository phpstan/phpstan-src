<?php // lint >= 8.4

declare(strict_types = 1);

namespace Bug15997Php84;

use LogicException;
use function array_find_key;
use function PHPStan\Testing\assertType;

class Foo
{

	/**
	 * @param array<string, array{when: string, count: int}> $rows
	 */
	public function findsKey(array $rows): void
	{
		$key = array_find_key($rows, static fn (array $row): bool => $row['count'] > 1) ?? $this->fail();
		$rows[$key]['count'] = 1;
		assertType('non-empty-array<string, array{when: string, count: int}>', $rows);
	}

	private function fail(): never
	{
		throw new LogicException();
	}

}
