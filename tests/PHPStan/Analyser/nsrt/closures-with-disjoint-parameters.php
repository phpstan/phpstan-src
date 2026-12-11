<?php declare(strict_types = 1);

namespace ClosuresWithDisjointParameters;

use function PHPStan\Testing\assertType;

function test(bool $b): void
{
	$greetInt = fn (int $value): string => 'I am ' . $value;
	$greetString = fn (string $value): string => 'I am ' . $value;
	$entry = $b
		? ['elements' => [1, 2, 3], 'greet' => $greetInt]
		: ['elements' => ['hello', 'world'], 'greet' => $greetString];

	if ($entry['greet'] === $greetInt) {
		assertType('array{1, 2, 3}', $entry['elements']);
	}
}
