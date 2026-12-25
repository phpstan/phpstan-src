<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug16097;

use function PHPStan\Testing\assertType;

/** @template T */
class Box
{

	public static function empty(): static
	{
		throw new \LogicException('Not relevant.');
	}

	/** @param callable(T): bool $callback */
	public function filter(callable $callback): void
	{
	}

}

function rawBox(): Box
{
	return new Box();
}

interface Marker
{

}

final class ReadonlyHolder
{

	/** @var Box<int> */
	private readonly Box $box;

	public function __construct()
	{
		$this->box = Box::empty();
		assertType('Bug16097\Box<int>', $this->box);
	}

	public function test(): void
	{
		assertType('Bug16097\Box<int>', $this->box);
	}

}

final class MutableHolder
{

	/** @var Box<int> */
	private Box $box;

	/** @var Box<int> */
	private static Box $staticBox;

	/** @var Box<int> */
	private $untypedBox;

	/** @var Box<int>&Marker */
	private Box $markedBox;

	/** @var array<int, string> */
	private array $strings;

	/** @var (\Closure(int): bool)|null */
	private ?\Closure $closure = null;

	/** @var Marker */
	private $marker;

	public function __construct()
	{
		$this->box = Box::empty();
		assertType('Bug16097\Box<int>', $this->box);
	}

	public function test(): void
	{
		assertType('Bug16097\Box<int>', $this->box);

		$this->box = rawBox();
		assertType('Bug16097\Box<int>', $this->box);

		self::$staticBox = Box::empty();
		assertType('Bug16097\Box<int>', self::$staticBox);

		$this->untypedBox = Box::empty();
		assertType('Bug16097\Box<int>', $this->untypedBox);
	}

	/** @param Box<string> $strings */
	public function conflicting(Box $strings): void
	{
		$this->box = $strings;
		assertType('Bug16097\Box<string>', $this->box);
	}

	/** @param mixed[] $values */
	public function notNarrowed(array $values, \Closure $closure, object $object): void
	{
		$this->marker = $object;
		assertType('object', $this->marker);

		$this->markedBox = rawBox();
		assertType('Bug16097\Box', $this->markedBox);

		$this->strings = $values;
		assertType('array<mixed>', $this->strings);

		$this->closure = $closure;
		assertType('Closure', $this->closure);
	}

}
