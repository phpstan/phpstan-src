<?php declare(strict_types = 1);

namespace ConditionalConsequenceRespecifiesComparison;

use function PHPStan\Testing\assertType;

function countVerdict(string $payload, bool $withImages): void
{
	if ($withImages) {
		$lines = 5;
	} else {
		$lines = 4;
	}
	$parts = explode("\n", $payload, $lines);

	if (count($parts) !== $lines) {
		return;
	}

	if ($withImages) {
		assertType('array{string, string, string, string, string}', $parts);
	} else {
		assertType('array{string, string, string, string}', $parts);
	}
}
