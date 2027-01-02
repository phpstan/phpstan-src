<?php declare(strict_types = 1);

namespace PureByRefPropertyWrites;

final class Holder
{

	/** @var list<int> */
	public array $items = [3, 1, 2];

}

final class Writes
{

	/** @var list<int> */
	public array $items = [3, 1, 2];

	/** @var array<string, list<int>> */
	public array $nested = ['a' => [3, 1, 2]];

	/** @var array<mixed> */
	public array $matches = [];

	/** @phpstan-pure */
	public function wither(): self
	{
		$new = clone $this;
		next($new->items);

		return $new;
	}

	/** @phpstan-pure */
	public function newStatic(): int
	{
		$s = new static();
		next($s->items);

		return 1;
	}

	/** @phpstan-pure */
	public static function inStaticMethod(Holder $h): int
	{
		next($h->items);

		return 1;
	}

	/** @phpstan-pure */
	public function sortOffset(): int
	{
		sort($this->nested['a']);

		return 1;
	}

	/** @phpstan-pure */
	public function outParameter(string $s): int
	{
		preg_match('/x/', $s, $this->matches);

		return 1;
	}

	/** @phpstan-pure */
	public function previous(): int
	{
		prev($this->items);

		return 1;
	}

	/** @phpstan-pure */
	public function walkByValue(): int
	{
		array_walk($this->items, static function (int $v): void {
		});

		return 1;
	}

	/** @phpstan-pure */
	public function walkByReference(): int
	{
		array_walk($this->items, static function (int &$v): void {
			$v++;
		});

		return 1;
	}

	/** @phpstan-pure */
	public function walkRecursive(): int
	{
		array_walk_recursive($this->nested, static function (int &$v): void {
		});

		return 1;
	}

	/** @phpstan-pure */
	public function convertEncoding(): int
	{
		mb_convert_variables('UTF-8', 'ASCII', $this->matches);

		return 1;
	}

}

final class Constructor
{

	private Holder $holder;

	/** @var list<int> */
	private array $items = [3, 1, 2];

	/**
	 * @phpstan-pure
	 * @param list<int> $list
	 */
	public function __construct(array $list)
	{
		$this->holder = new Holder();
		next($this->holder->items);
		usort($list, function (int $a, int $b): int {
			reset($this->items);

			return $a <=> $b;
		});
		call_user_func(fn () => end($this->items));
	}

}

final class Filler
{

	/**
	 * @pure-unless-parameter-passed $out
	 * @param list<int>|null $out
	 */
	public function fill(?array &$out = null): int
	{
		$out = [1];

		return 1;
	}

	/**
	 * @pure-unless-parameter-passed $out
	 * @param list<int>|null $out
	 */
	public static function fillStatically(?array &$out = null): int
	{
		$out = [1];

		return 1;
	}

}

/**
 * A by-reference parameter of a method is written back, so a property passed
 * to it is reported as an assignment, next to the call itself.
 */
final class ThroughMethods
{

	/** @var list<int>|null */
	public ?array $items = null;

	/** @phpstan-pure */
	public function viaMethod(Filler $filler): int
	{
		return $filler->fill($this->items);
	}

	/** @phpstan-pure */
	public function viaStaticMethod(): int
	{
		return Filler::fillStatically($this->items);
	}

}

final class ThroughGlobal
{

	/**
	 * The property of an object reached through global is written too, so it is
	 * reported next to the access, like an assignment to it.
	 *
	 * @phpstan-pure
	 */
	public function movePointer(): int
	{
		global $holder;
		if (!$holder instanceof Holder) {
			return 0;
		}

		next($holder->items);

		return 1;
	}

}
