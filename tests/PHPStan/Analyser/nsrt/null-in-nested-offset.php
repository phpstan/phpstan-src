<?php // lint >= 8.0

declare(strict_types = 1);

namespace NullInNestedOffset;

use function PHPStan\Testing\assertType;

class Foo
{

	/** @var array{nested: array{null: null}} */
	public array $shape = ['nested' => ['null' => null]];

	/** @param array{a: array{null: null, int: int, nullable: int|null, falsey: 0, truthy: 5}} $a */
	public function nested(array $a): void
	{
		assertType('false', isset($a['a']['null']));
		assertType("'default'", $a['a']['null'] ?? 'default');
		assertType('true', empty($a['a']['null']));

		assertType('true', isset($a['a']['int']));
		assertType('int', $a['a']['int'] ?? 'default');

		assertType('bool', isset($a['a']['nullable']));
		assertType("'default'|int", $a['a']['nullable'] ?? 'default');

		assertType('true', empty($a['a']['falsey']));
		assertType('false', empty($a['a']['truthy']));
	}

	/** @param array{a?: array{null: null}} $a */
	public function maybeMissing(array $a): void
	{
		assertType('false', isset($a['a']['null']));
		assertType("'default'", $a['a']['null'] ?? 'default');
	}

	public function property(self $foo): void
	{
		assertType('false', isset($foo->shape['nested']['null']));
		assertType("'default'", $foo->shape['nested']['null'] ?? 'default');
	}

	public function increment(): void
	{
		$a = [[1, 2], [3, null]];
		$i = 0;
		assertType('false', isset($a[++$i][1]));
		$i = 0;
		assertType("'default'", $a[++$i][1] ?? 'default');
	}

}
