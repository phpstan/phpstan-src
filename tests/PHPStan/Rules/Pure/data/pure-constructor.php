<?php // lint >= 8.0

namespace PureConstructor;

final class Foo
{

	private string $prop;

	public static $staticProp = 1;

	/** @phpstan-pure */
	public function __construct(
		public int $test,
		string $prop,
	)
	{
		$this->prop = $prop;
		self::$staticProp++;
	}

}

final class Bar
{

	private string $prop;

	/** @phpstan-impure */
	public function __construct(
		public int $test,
		string $prop,
	)
	{
		$this->prop = $prop;
	}

}

final class AssignOtherThanThis
{
	private int $i = 0;

	/** @phpstan-pure */
	public function __construct(
		self $other,
	)
	{
		$other->i = 1;
	}
}

final class WriteThroughArguments
{
	/** @var list<int> */
	private array $items = [3, 1, 2];

	/** @var int|string */
	private $p = 1;

	/** @var array<string, list<int>> */
	private array $nested = ['a' => [3, 1, 2]];

	/** @phpstan-pure */
	public function __construct(
		self $other,
	)
	{
		sort($this->items);
		next($this->items);
		settype($this->p, 'string');
		array_multisort($this->items);
		end($this->nested['a']);
		next($other->items);
	}
}
