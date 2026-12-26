<?php declare(strict_types = 1);

namespace CallNarrowedInOneBranch;

use function PHPStan\Testing\assertType;

/** @phpstan-pure */
function maybeInt(): ?int
{
	return 1;
}

/**
 * @phpstan-pure
 * @return array{type: 'a', a: int}|array{type: 'b', b: int}
 */
function shape(): array
{
	return ['type' => 'a', 'a' => 1];
}

function conditionInVariable(bool $c): void
{
	if ($c && maybeInt() === null) {
		echo 'x';
	}

	$isInt = maybeInt() !== null;
	if ($isInt) {
		assertType('int', maybeInt());
	} else {
		assertType('null', maybeInt());
	}
}

function comparedWithNullable(bool $c, ?int $v): void
{
	if ($c && maybeInt() !== null) {
		echo 'x';
	}

	$same = maybeInt() === $v;
	if ($same) {
		assertType('int|null', maybeInt());
	}
}

function loop(bool $c, bool $d): void
{
	if ($d && maybeInt() !== null) {
		echo 'x';
	}

	while (maybeInt() === null) {
		if ($c) {
			assertType('null', maybeInt());
			break;
		}
	}

	assertType('int|null', maybeInt());
}

function notIsset(bool $c): void
{
	if ($c && isset(shape()['a'])) {
		echo shape()['a'];
	}

	if (!isset(shape()['a'])) {
		assertType("array{type: 'b', b: int}", shape());
	}
}

/** @param array<int> $a */
function countOfArray(bool $d, array $a): void
{
	$empty = count($a) === 0;
	if ($empty && $d) {
		echo 1;
	}
	if ($empty) {
		echo 2;
	}

	assertType('int<0, max>', count($a));
}
