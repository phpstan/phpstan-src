<?php declare(strict_types = 1);

namespace Bug16034;

use function PHPStan\Testing\assertType;

class Box
{
	public ?int $foo = null;
}

/** @param non-empty-list<Box|null> $stack */
function replaceTop(array $stack, Box $box): ?int
{
	$stack[count($stack) - 1] = $box;
	assertType('Bug16034\Box', $stack[count($stack) - 1]);
	return $stack[count($stack) - 1]->foo;
}

/** @param non-empty-list<Box|null> $stack */
function replaceLast(array $stack, Box $box): ?int
{
	$stack[array_key_last($stack)] = $box;
	assertType('Bug16034\Box', $stack[array_key_last($stack)]);
	return $stack[array_key_last($stack)]->foo;
}

/** @param non-empty-array<string, int|null> $a */
function replaceFirst(array $a): void
{
	$a[array_key_first($a)] = 5;
	assertType('5', $a[array_key_first($a)]);
}

/** @param non-empty-list<array{x: int, y: string}> $stack */
function replaceInTop(array $stack): void
{
	$stack[count($stack) - 1]['x'] = 1;
	assertType('1', $stack[count($stack) - 1]['x']);
}

class Stack
{

	/** @var non-empty-list<Box|null> */
	private array $items = [null];

	public function replaceTop(Box $box): void
	{
		$this->items[count($this->items) - 1] = $box;
		assertType('Bug16034\Box', $this->items[count($this->items) - 1]);
	}

}

/** @param list<Box|null> $stack */
function maybeEmpty(array $stack, Box $box): void
{
	// an empty list makes the key -1, and the write adds an offset
	$stack[count($stack) - 1] = $box;
	assertType('Bug16034\Box|null', $stack[count($stack) - 1]);
}

/** @param non-empty-array<int, Box|null> $a */
function notList(array $a, Box $box): void
{
	// [5 => null] makes the key 0, and the write adds an offset
	$a[count($a) - 1] = $box;
	assertType('Bug16034\Box|null', $a[count($a) - 1]);
}

/** @param non-empty-list<list<int>> $stack */
function countsValues(array $stack): void
{
	// a recursive count reads the values, which the write changes
	$stack[count($stack, COUNT_RECURSIVE) - 1] = [1, 2];
	assertType('list<int>', $stack[count($stack, COUNT_RECURSIVE) - 1]);
}
