<?php declare(strict_types = 1);

namespace TernaryAssignConditionNarrowsVariable;

use function PHPStan\Testing\assertType;

function ternary(bool $withImages): void
{
	$lines = $withImages ? 5 : 4;
	assertType('4|5', $lines);

	if ($withImages) {
		assertType('5', $lines);
	} else {
		assertType('4', $lines);
	}
}

function ternaryNullable(?string $s): void
{
	$len = $s !== null ? 1 : 0;
	if ($s !== null) {
		assertType('1', $len);
	} else {
		assertType('0', $len);
	}
}

function countVerdict(string $payload, bool $withImages): void
{
	$lines = $withImages ? 5 : 4;
	$parts = explode("\n", $payload, $lines);

	if (count($parts) !== $lines) {
		return;
	}
	assertType('array{0: string, 1: string, 2: string, 3: string, 4?: string}', $parts);

	if ($withImages) {
		assertType('5', $lines);
		assertType('array{string, string, string, string, string}', $parts);
	} else {
		assertType('4', $lines);
		assertType('array{string, string, string, string}', $parts);
	}
}
