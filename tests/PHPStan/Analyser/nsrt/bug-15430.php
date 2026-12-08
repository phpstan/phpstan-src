<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug15430;

use function PHPStan\Testing\assertType;

/** @template T */
final class Box
{
	/** @param T $value */
	public function __construct(private mixed $value)
	{
	}

	/** @return T */
	public function get(): mixed
	{
		return $this->value;
	}

	/** @param T $value */
	public function set(mixed $value): void
	{
		$this->value = $value;
	}
}

/** @template T of positive-int */
final class PositiveBox
{
	/** @param T $value */
	public function __construct(private mixed $value)
	{
	}

	/** @return T */
	public function get(): mixed
	{
		return $this->value;
	}

	/** @param T $value */
	public function set(mixed $value): void
	{
		$this->value = $value;
	}
}

/** @template T */
final class Coll
{
	/** @param list<T> $items */
	public function __construct(private array $items = [])
	{
	}

	/** @param T $item */
	public function add(mixed $item): void
	{
		$this->items[] = $item;
	}

	/** @return T|null */
	public function last(): mixed
	{
		return $this->items[count($this->items) - 1] ?? null;
	}

	/** @return list<T> */
	public function all(): array
	{
		return $this->items;
	}
}

/** @param callable(): void $callback */
function repeat(int $times, callable $callback): void
{
	for ($i = 0; $i < $times; $i++) {
		$callback();
	}
}

/**
 * @template U
 * @param Box<U> $box
 * @return U
 */
function unbox(Box $box): mixed
{
	return $box->get();
}

function test(): void
{
	$count = new Box(0);

	repeat(5, function () use ($count): void {
		$count->set($count->get() + 1);
	});

	assertType('Bug15430\Box<int<0, max>>', $count);
	assertType('int<0, max>', $count->get());
}

function straightLine(): void
{
	$count = new Box(0);
	$count->set($count->get() + 1);
	assertType('Bug15430\Box<int<0, max>>', $count);
}

function loop(): void
{
	$count = new Box(0);
	for ($i = 0; $i < 5; $i++) {
		$count->set($count->get() + 1);
	}
	assertType('Bug15430\Box<int<0, max>>', $count);
}

function readIntoVariable(): void
{
	$name = new Box('a');
	$value = $name->get();
	$value .= 'b';
	$name->set($value);
	assertType('Bug15430\Box<literal-string&lowercase-string&non-falsy-string>', $name);
}

function readThroughGenericFunction(): void
{
	$count = new Box(0);
	$count->set(unbox($count) + 1);
	assertType('Bug15430\Box<int<0, max>>', $count);
}

function readInForeach(): void
{
	$items = new Coll([1]);
	foreach ($items->all() as $item) {
		$items->add($item + 1);
	}
	assertType('Bug15430\Coll<int<1, max>>', $items);
}

function emptyCollection(): void
{
	$items = new Coll([]);
	$items->add(1);
	$items->add(($items->last() ?? 0) + 1);
	assertType('Bug15430\Coll<int<1, max>>', $items);
}

function withinTheBound(): void
{
	$count = new PositiveBox(1);
	$count->set($count->get() + 1);
	assertType('Bug15430\PositiveBox<int<1, max>>', $count);
}

function appendToList(): void
{
	$list = new Box([]);
	$items = $list->get();
	$items[] = 1;
	$list->set($items);
	assertType('Bug15430\Box<list<1>>', $list);
}

function writtenBackUnchanged(): void
{
	$count = new Box(0);
	$count->set($count->get());
	assertType('Bug15430\Box<0>', $count);
}

function writtenWithoutReading(): void
{
	$count = new Box(0);
	$count->set(1);
	assertType('Bug15430\Box<0|1>', $count);

	$items = new Coll([1, 2]);
	$items->add(3);
	assertType('Bug15430\Coll<1|2|3>', $items);
}

function readAfterWriting(): void
{
	$items = new Coll([]);
	$items->add(1);
	$items->add(2);
	assertType('Bug15430\Coll<1|2>', $items);
	assertType('1|2|null', $items->last());
}
