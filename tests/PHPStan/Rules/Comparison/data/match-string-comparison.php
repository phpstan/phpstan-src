<?php // lint >= 8.0

declare(strict_types = 1);

namespace MatchStringComparison;

function order(string $a, string $b): string
{
	return match (strcmp($a, $b)) {
		-1 => 'before',
		0 => 'same',
		1 => 'after',
	};
}

function sign(string $a, string $b): string
{
	return match (true) {
		strcmp($a, $b) < 0 => 'before',
		strcmp($a, $b) > 0 => 'after',
		default => 'same',
	};
}

function spaceship(string $a, string $b): string
{
	return match ($a <=> $b) {
		-1 => 'before',
		0 => 'same',
		1 => 'after',
	};
}
