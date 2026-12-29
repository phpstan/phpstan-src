<?php // lint >= 8.0

namespace OverlappingTypeIsNotProof;

class Foo
{

	/** @param array<mixed> $a */
	public function anotherValue(array $a): void
	{
		if ($a['k'] == 'banana') {
			$x = 1;
		}
		if ($a['k'] == 'other') {
			echo $x;
		}
	}

	/** @param array<mixed> $a */
	public function notNull(array $a): void
	{
		if ($a['k'] == 'banana') {
			$x = 1;
		}
		if ($a['k'] !== null) {
			echo $x;
		}
	}

	public function superglobal(): void
	{
		if ($_GET['k'] == 'banana') {
			$x = 1;
		}
		if ($_GET['k'] == 'other') {
			echo $x;
		}
	}

	/** @param array<mixed> $a */
	public function anotherNeedle(array $a): void
	{
		if (in_array('x', $a, true)) {
			$x = 1;
		}
		if (in_array('y', $a, true)) {
			echo $x;
		}
	}

	/**
	 * @param array<int> $ints
	 * @param array<int|string> $scalars
	 */
	public function listFromEitherBranch(array $ints, array $scalars, bool $c): void
	{
		if ($c) {
			$v = $ints;
			$x = 1;
		} else {
			$v = $scalars;
		}
		if (array_is_list($v)) {
			echo $x;
		}
	}

	/**
	 * @param non-falsy-string|int $a
	 * @param lowercase-string $b
	 */
	public function memberOfOneBranch($a, string $b, bool $c): void
	{
		if ($c) {
			$v = $a;
			$x = 1;
		} else {
			$v = $b;
		}
		if (is_int($v)) {
			echo $x;
		}
		if (is_string($v)) {
			echo $x;
		}
	}

	/**
	 * @param non-falsy-string|\stdClass $a
	 * @param lowercase-string $b
	 */
	public function objectOrString($a, string $b, bool $c): void
	{
		if ($c) {
			$v = $a;
			$x = 1;
		} else {
			$v = $b;
		}
		if (is_object($v)) {
			echo $x;
		}
		if ($v === 'abc') {
			echo $x;
		}
	}

	/**
	 * @param \stdClass|\Countable $a
	 * @param \stdClass|\Traversable<int, int> $b
	 */
	public function objectOfBothTypes(object $a, object $b, bool $c): void
	{
		if ($c) {
			$v = $a;
			$x = 1;
		} else {
			$v = $b;
		}
		if ($v instanceof \Countable) {
			echo $x;
		}
	}

	/** @param array<int, string|object> $b */
	public function callableOrArray(?callable $a, array $b, bool $c): void
	{
		if ($c) {
			$v = $a;
			$x = 1;
		} else {
			$v = $b;
		}
		if (is_callable($v)) {
			echo $x;
		}
		if ($v === null) {
			echo $x;
		}
	}

	/** @param array<int, string|object> $b */
	public function onlyCallableOrArray(callable $a, array $b, bool $c): void
	{
		if ($c) {
			$v = $a;
			$x = 1;
		} else {
			$v = $b;
		}
		if (is_callable($v)) {
			echo $x;
		}
	}

}
