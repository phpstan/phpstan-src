<?php // lint >= 8.0

declare(strict_types = 1);

namespace ObjectStateInCondition;

use function count;
use function in_array;
use function PHPStan\Testing\assertType;
use function str_contains;

class Counter
{

	public int $value = 0;

	public Counter $inner;

	/** @phpstan-impure */
	public function increment(): void
	{
		$this->value++;
	}

	/** @phpstan-pure */
	public function get(): int
	{
		return $this->value;
	}

	public function __toString(): string
	{
		return (string) $this->value;
	}

	public function writesItsOwnProperty(self $other): void
	{
		if ($this == $other) {
			$this->value = 1;
			assertType('bool', $this == $other);
		}
	}

}

/** @phpstan-impure */
function incrementCounter(Counter $counter): void
{
	$counter->value++;
}

class Foo
{

	public function looseComparison(Counter $a, Counter $b): void
	{
		if ($a == $b) {
			assertType('true', $a == $b);
			assertType('false', $a != $b);
			$a->value = 1;
			assertType('bool', $a == $b);
			assertType('bool', $a != $b);
		}
		if ($a != $b) {
			$b->value++;
			assertType('bool', $a != $b);
		}
		if ($a < $b) {
			$b->value = 1;
			assertType('bool', $a < $b);
		}
	}

	public function comparisonWithConstant(Counter $a, mixed $m): void
	{
		if ($a == '1') {
			$a->value = 2;
			assertType('bool', $a == '1');
		}
		if ($m == '1') {
			if ($m instanceof Counter) {
				$m->value = 2;
				assertType('bool', $m == '1');
			}
		}
	}

	public function identity(Counter $a, Counter $b): void
	{
		if ($a !== $b) {
			$a->value = 1;
			assertType('true', $a !== $b);
		}
	}

	/** @param array<Counter> $counters */
	public function argument(Counter $a, array $counters): void
	{
		if (in_array($a, $counters)) {
			assertType('true', in_array($a, $counters));
			$a->value = 1;
			assertType('bool', in_array($a, $counters));
		}
	}

	public function castArgument(Counter $a, string $s): void
	{
		if (str_contains((string) $a, '1')) {
			assertType('true', str_contains((string) $a, '1'));
			$a->value = 2;
			assertType('bool', str_contains((string) $a, '1'));
		}
	}

	/** @param \ArrayObject<int, int> $a */
	public function nestedArgument(\ArrayObject $a, int $i): void
	{
		if (count($a) == $i) {
			$a->foo = 1;
			assertType('bool', count($a) == $i);
		}
	}

	public function otherObject(Counter $a, Counter $b, Counter $c): void
	{
		if ($a == $b) {
			$c->value = 1;
			assertType('true', $a == $b);
		}
	}

	public function alias(Counter $a, Counter $b): void
	{
		$c = $a;
		if ($a == $b) {
			$c->value = 1;
			assertType('bool', $a == $b);
		}
	}

	public function conditional(Counter $a, Counter $b): void
	{
		if ($a == $b) {
			$x = 1;
		} else {
			$x = 2;
		}
		$a->value = 1;
		if ($a == $b) {
			assertType('1|2', $x);
		}
	}

	public function objectInProperty(Counter $a, Counter $b): void
	{
		if ($a == $b) {
			$a->inner->value = 1;
			assertType('bool', $a == $b);
		}
		if ($a == $b) {
			$b->inner->inner->value = 1;
			assertType('bool', $a == $b);
		}
		if ($a == $b) {
			$a->inner->increment();
			assertType('bool', $a == $b);
		}
		if ($a !== $b) {
			$a->inner->value = 1;
			assertType('true', $a !== $b);
		}
	}

	/** @param array<Counter> $counters */
	public function objectInArray(Counter $a, array $counters, int $i): void
	{
		if (in_array($a, $counters)) {
			$counters[0]->value = 1;
			assertType('bool', in_array($a, $counters));
		}
		if (in_array($a, $counters)) {
			$counters[$i]->increment();
			assertType('bool', in_array($a, $counters));
		}
		if (in_array($a, $counters)) {
			$counters[$i]->inner->increment();
			assertType('bool', in_array($a, $counters));
		}
	}

	/** @param array<Counter> $counters */
	public function objectInArgument(Counter $a, array $counters): void
	{
		if (in_array($a, $counters)) {
			incrementCounter($counters[0]);
			assertType('bool', in_array($a, $counters));
		}
	}

	/**
	 * @param array<Counter> $counters
	 * @param array<Counter> $others
	 */
	public function otherContainer(Counter $a, array $counters, array $others): void
	{
		if (in_array($a, $counters)) {
			$others[0]->value = 1;
			assertType('true', in_array($a, $counters));
		}
	}

	/** @param array<Counter> $counters */
	public function size(array $counters, int $i): void
	{
		if (count($counters) > 2) {
			$x = 1;
		} else {
			$x = 2;
		}
		if (count($counters) == $i) {
			$counters[0]->value = 1;
			assertType('true', count($counters) == $i);
		}
		if (count($counters) > 2) {
			assertType('1', $x);
		}
	}

	public function unsetProperty(Counter $a, Counter $b): void
	{
		if ($a == $b) {
			unset($a->value);
			assertType('bool', $a == $b);
		}
		if ($a == $b) {
			unset($a->inner->value);
			assertType('bool', $a == $b);
		}
		if ($a->get() === 1) {
			unset($a->value);
			assertType('int', $a->get());
		}
		$c = $a;
		if ($a == $b) {
			unset($c->value);
			assertType('bool', $a == $b);
		}
	}

}
