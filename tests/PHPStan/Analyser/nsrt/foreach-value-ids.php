<?php declare(strict_types = 1);

namespace ForeachValueIds;

use Exception;
use function PHPStan\Testing\assertType;

class Foo
{

	public function doFoo(): void
	{
	}

}

/** @param array<int, int|string> $a */
function narrowed(array $a): void
{
	foreach ($a as $v) {
		if (!is_int($v)) {
			throw new Exception();
		}
	}
	assertType('array<int, int>', $a);
}

/** @param array<int, int|string> $a */
function narrowedThroughCopy(array $a): void
{
	foreach ($a as $v) {
		$copy = $v;
		if (!is_int($copy)) {
			throw new Exception();
		}
	}
	assertType('array<int, int>', $a);
}

/** @param array<int, mixed> $a */
function impureCallOnTheValue(array $a): void
{
	foreach ($a as $v) {
		if (!$v instanceof Foo) {
			throw new Exception();
		}
		$v->doFoo();
	}
	assertType('array<int, ForeachValueIds\Foo>', $a);
}

/** @param array<int, int|string> $a */
function reassigned(array $a): void
{
	foreach ($a as $v) {
		$v = 1;
	}
	assertType('array<int, int|string>', $a);
}

/** @param array<int, int|string> $a */
function reassignedToTheSameTypeInALoop(array $a): void
{
	foreach ($a as $v) {
		if (!is_int($v)) {
			throw new Exception();
		}
		while (rand(0, 1) === 1) {
			$v = rand();
		}
	}
	assertType('array<int, int|string>', $a);
}

/** @param array<int|string, int|string> $a */
function keyReassignedToTheSameTypeInALoop(array $a): void
{
	foreach ($a as $k => $v) {
		if (!is_int($k)) {
			throw new Exception();
		}
		while (rand(0, 1) === 1) {
			$k = rand();
		}
	}
	assertType('array<int|string, int|string>', $a);
}

/**
 * @param array<int, int|string> $a
 * @param array<int, int> $b
 */
function boundByAnotherForeach(array $a, array $b): void
{
	foreach ($a as $v) {
		if (!is_int($v)) {
			throw new Exception();
		}
		while (rand(0, 1) === 1) {
			foreach ($b as $v) {
			}
		}
	}
	assertType('array<int, int|string>', $a);
}

/** @param array<int, int> $a */
function valueOfAnEarlierIteration(array $a): void
{
	$previous = 0;
	$alsoPrevious = 0;
	foreach ($a as $v) {
		assertType('bool', $previous === $v);
		$previous = $v;
		$alsoPrevious = $v;
		assertType('true', $previous === $v);
		assertType('true', $previous === $alsoPrevious);
	}
}

/** @param non-empty-array<int, int> $a */
function valueOfAnEarlierWalk(array $a): void
{
	$previous = null;
	do {
		foreach ($a as $v) {
		}
		assertType('bool', $previous === $v);
		$previous = $v;
	} while (rand(0, 1) === 1);
}

/** @param array{a: int|string, b: int|string} $a */
function unrolled(array $a): void
{
	$previous = null;
	foreach ($a as $k => $v) {
		assertType('bool', $previous === $v);
		$previous = $v;
	}
}

/**
 * The inner foreach gives $previous another ID without mentioning it, so
 * replaying it in a later pass must not bring back the type from the pass before.
 *
 * @param non-empty-list<int> $row
 */
function replayedForeach(array $row): void
{
	$previous = null;
	$v = 0;
	$seen = null;
	foreach ([1, 2, 3] as $i) {
		$p1 = 'a';
		$p2 = 1.5;
		$p3 = true;
		while (true) {
			foreach ($row as $v) {
				echo 1;
			}
			if (rand(0, 1) === 1) {
				$previous = $v;
				$v = 7;
				break;
			}
			$v = 7;
			$seen = [$i => $previous];
			$previous = $p1;
			$p1 = $p2;
			$p2 = $p3;
		}
	}
	assertType("array{1: 1.5|'a'|true|null}|array{2: 1.5|'a'|int|true}|array{3: 1.5|'a'|int|true}|null", $seen);
}
