<?php

namespace ConditionalGuardOverlappingOtherBranch;

use function array_filter;
use function array_unique;
use function is_string;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;
use PHPStan\TrinaryLogic;

class Foo
{

	/** @var int|string|null */
	public $p;

	/** @phpstan-impure */
	public function mutate(): void
	{
		$this->p = 1;
	}

	/** @param array<int> $arr */
	public function propertyForgottenInOtherBranch(array $arr): void
	{
		if (is_string($this->p)) {
			echo 1;
		} else {
			unset($arr['l']);
			$this->mutate();
		}
		if ($arr === []) {
			return;
		}
		assertType('int|string|null', $this->p);
	}

}

/** @param array<int> $arr */
function definedInOurBranch(array $arr, bool $c): void
{
	if ($c) {
		$x = 1;
	} else {
		$arr = array_filter($arr);
	}
	if ($arr === []) {
		return;
	}
	assertVariableCertainty(TrinaryLogic::createMaybe(), $x);
}

/** @param list<int> $list */
function definedInOtherBranch(array $list, bool $c): void
{
	if ($c) {
		$x = 1;
	} else {
		$list = array_unique($list);
	}
	if ($list !== []) {
		assertVariableCertainty(TrinaryLogic::createMaybe(), $x);
	}
}

/** @param array<int|string> $arr */
function disjointGuard(array $arr, bool $c): void
{
	if ($c) {
		$x = 1;
		$value = $arr;
	} else {
		$value = null;
	}
	if ($value !== null) {
		assertVariableCertainty(TrinaryLogic::createYes(), $x);
	} else {
		assertVariableCertainty(TrinaryLogic::createNo(), $x);
	}
}

/** @param int<0, 10> $i */
function disjointRemainder(int $i, bool $c): void
{
	if ($c) {
		$x = 1;
	} elseif ($i >= 5) {
		return;
	}
	if ($i >= 5) {
		assertVariableCertainty(TrinaryLogic::createYes(), $x);
	} else {
		assertVariableCertainty(TrinaryLogic::createMaybe(), $x);
	}
}

/**
 * @param array<int> $arr
 * @param array<int, int>|null $other
 */
function overlappingArrays(array $arr, ?array $other, bool $c): void
{
	if ($c) {
		$value = $arr;
		$x = 1;
	} else {
		$value = $other;
	}
	if ($value !== null) {
		assertVariableCertainty(TrinaryLogic::createMaybe(), $x);
	}
}

/**
 * @param non-empty-string $s
 * @param mixed $m
 */
function mixedWithoutString(string $s, $m, bool $c): void
{
	if ($c) {
		$value = $s;
	} else {
		$value = $m;
		$x = 1;
	}
	if ($value === 5) {
		assertVariableCertainty(TrinaryLogic::createYes(), $x);
	} else {
		assertVariableCertainty(TrinaryLogic::createMaybe(), $x);
	}
}
