<?php declare(strict_types = 1);

namespace Bug15715;

use function PHPStan\Testing\assertType;

function loose(int $i): void
{
	if ($i == 9007199254740992.0) {
		assertType('int<9007199254740992, 9007199254740993>', $i);
	}

	if ($i == -9007199254740992.0) {
		assertType('int<-9007199254740993, -9007199254740992>', $i);
	}

	if ($i == 9007199254740991.0) {
		assertType('9007199254740991', $i);
	}

	if ($i == 5.0) {
		assertType('5', $i);
	}
}

function looseFloat(int $i, float $f): void
{
	if ($f === 9007199254740992.0 && $i == $f) {
		assertType('int<9007199254740992, 9007199254740993>', $i);
	}
}
