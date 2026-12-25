<?php // lint >= 8.1

declare(strict_types = 1);

namespace ArrayAccessWriteForgetsCalls;

use function PHPStan\Testing\assertType;

/** @implements \ArrayAccess<int, int> */
class Bag implements \ArrayAccess, \Countable
{

	/** @var array<int, int> */
	private array $items = [];

	public int $marker = 0;

	public function offsetExists(mixed $offset): bool
	{
		return isset($this->items[$offset]);
	}

	public function offsetGet(mixed $offset): int
	{
		return $this->items[$offset] ?? 0;
	}

	public function offsetSet(mixed $offset, mixed $value): void
	{
		if ($offset === null) {
			$this->items[] = $value;
		} else {
			$this->items[$offset] = $value;
		}
	}

	public function offsetUnset(mixed $offset): void
	{
		unset($this->items[$offset]);
	}

	public function count(): int
	{
		return count($this->items);
	}

}

/** @implements \ArrayAccess<int, int> */
final class Frozen implements \ArrayAccess, \Countable
{

	/** @param array<int, int> $items */
	public function __construct(private array $items)
	{
	}

	public function offsetExists(mixed $offset): bool
	{
		return isset($this->items[$offset]);
	}

	public function offsetGet(mixed $offset): int
	{
		return $this->items[$offset] ?? 0;
	}

	/** @phpstan-pure */
	public function offsetSet(mixed $offset, mixed $value): never
	{
		throw new \LogicException();
	}

	/** @phpstan-pure */
	public function offsetUnset(mixed $offset): never
	{
		throw new \LogicException();
	}

	public function count(): int
	{
		return count($this->items);
	}

}

class Holder
{

	public function __construct(public Bag $bag)
	{
	}

	public function appendToProperty(): void
	{
		if ($this->bag->count() === 0) {
			$this->bag[] = 1;
			assertType('int<0, max>', $this->bag->count());
		}
	}

}

/** @param \ArrayObject<int, int> $ao */
function writes(Bag $bag, \ArrayObject $ao, int $i): void
{
	if ($bag->count() === 0) {
		$bag[] = 1;
		assertType('int<0, max>', $bag->count());
	}
	if (count($bag) === 0) {
		$bag[] = 1;
		assertType('int<0, max>', count($bag));
	}
	if ($bag->count() === 0) {
		$bag[$i] = 1;
		assertType('int<0, max>', $bag->count());
	}
	if ($bag->marker === 1) {
		$bag[] = 1;
		assertType('int', $bag->marker);
	}
	if ($bag->count() === 0) {
		$bag[0] += 1;
		assertType('int<0, max>', $bag->count());
	}
	if ($bag->count() === 0) {
		$bag[0]++;
		assertType('int<0, max>', $bag->count());
	}
	if ($bag->count() === 0) {
		[$bag[0]] = [1];
		assertType('int<0, max>', $bag->count());
	}
	if ($ao->count() === 0) {
		$ao[] = 1;
		assertType('int<0, max>', $ao->count());
	}
	if (count($ao) === 0) {
		$ao[] = 1;
		assertType('int<0, max>', count($ao));
	}
}

function writtenOffsetIsRemembered(Bag $bag): void
{
	$bag[0] = 6;
	assertType('6', $bag[0]);
}

function pureOffsetSetKeepsCalls(Frozen $frozen): void
{
	if ($frozen->count() === 0) {
		try {
			$frozen[] = 1;
		} catch (\LogicException) {
		}
		assertType('0', $frozen->count());
	}
}

class StaticHolder
{

	public static Bag $bag;

	public static function appendToStaticProperty(): void
	{
		if (self::$bag->count() === 0) {
			self::$bag[] = 1;
			assertType('int<0, max>', self::$bag->count());
		}
	}

}

function closures(Bag $bag): void
{
	if ($bag->count() === 0) {
		$f = function () use ($bag): void {
			$bag[] = 1;
		};
		$f();
		assertType('int<0, max>', $bag->count());
	}
}

function otherOffsetsAndObjects(Bag $bag, Bag $other, int $i): void
{
	if ($other->count() === 0 && $i === 3) {
		$bag[0] = 6;
		$bag[1] = 7;
		// offsetSet() may change any offset
		assertType('int', $bag[0]);
		assertType('7', $bag[1]);
		assertType('int<0, max>', $bag->count());
		assertType('0', $other->count());
		assertType('3', $i);
	}
	if ($bag->count() === 0) {
		$bag[0] = 6;
		$bag[] = 7;
		assertType('int', $bag[0]);
	}
}

/**
 * @param \ArrayObject<string, int|string> $ao
 * @param \SplFixedArray<\DateTimeImmutable|null> $fixed
 */
function otherOffsetsOfBuiltins(\ArrayObject $ao, \SplFixedArray $fixed): void
{
	$ao['count'] = 1;
	$ao['dir'] = '/tmp';
	assertType('int|string|null', $ao['count']);

	if ($fixed[0] !== null) {
		$fixed[1] = new \DateTimeImmutable();
		assertType('DateTimeImmutable|null', $fixed[0]);
	}
}

/** @implements \ArrayAccess<string, Bag> */
final class Shelf implements \ArrayAccess, \Countable
{

	/** @var array<string, Bag> */
	private array $bags = [];

	public function offsetExists(mixed $offset): bool
	{
		return isset($this->bags[$offset]);
	}

	public function offsetGet(mixed $offset): Bag
	{
		return $this->bags[$offset] ??= new Bag();
	}

	public function offsetSet(mixed $offset, mixed $value): void
	{
		if ($offset === null) {
			$this->bags[] = $value;
		} else {
			$this->bags[$offset] = $value;
		}
	}

	public function offsetUnset(mixed $offset): void
	{
		unset($this->bags[$offset]);
	}

	public function count(): int
	{
		return count($this->bags);
	}

}

/**
 * @param \ArrayObject<string, array<string, int>> $nested
 * @param \ArrayObject<string, object> $objects
 */
function nestedWrites(Shelf $shelf, \ArrayObject $nested, \ArrayObject $untyped, \ArrayObject $objects, int $i): void
{
	if ($shelf->count() === 0 && $i === 3) {
		// offsetGet() of the root may hand out what the write changes
		$shelf['a'][] = 1;
		assertType('int<0, max>', $shelf->count());
		assertType('3', $i);
	}
	if ($nested->count() === 0 && $i === 3) {
		// ArrayObject writes a nested element in place
		$nested['a']['b'] = 1;
		assertType('int<0, max>', $nested->count());
		assertType('3', $i);
	}
	if ($untyped->count() === 0 && $i === 3) {
		$untyped['a']['b'] = 1;
		assertType('int<0, max>', $untyped->count());
		assertType('3', $i);
	}
	if ($objects->count() === 0) {
		$objects['a']['b'] = 1;
		assertType('int<0, max>', $objects->count());
	}
}

function nonLiteralOffsets(Bag $bag, Holder $holder, int $i): void
{
	$bag[0] = 6;
	$bag[$i] = 7;
	assertType('int', $bag[0]);

	$holder->bag[0] = 6;
	$holder->bag[1] = 7;
	assertType('int', $holder->bag[0]);
}

function foreachTarget(Bag $bag): void
{
	if ($bag->count() === 0) {
		foreach ([1, 2] as $bag[0]) {
		}
		assertType('int<0, max>', $bag->count());
	}
}

function coalesceAssign(Bag $bag): void
{
	if ($bag->count() === 0) {
		$bag[0] ??= 1;
		assertType('int<0, max>', $bag->count());
	}
}

/**
 * @param \SplObjectStorage<object, int> $storage
 */
function builtins(\SplObjectStorage $storage, object $o): void
{
	if ($storage->count() === 0) {
		$storage[$o] = 1;
		assertType('int<0, max>', $storage->count());
	}
}
