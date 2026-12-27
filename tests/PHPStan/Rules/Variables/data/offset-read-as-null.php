<?php // lint >= 8.0

declare(strict_types = 1);

namespace OffsetReadAsNull;

class Foo
{

	/** @var array<string, non-falsy-string> */
	public array $strings = [];

	/** @var array{a: non-falsy-string} */
	public array $shape = ['a' => 'b'];

	public ?self $next = null;

	/** @return array<string, non-falsy-string> */
	public function getStrings(): array
	{
		return $this->strings;
	}

}

function comparedOffset(?Foo $foo): void
{
	if ($foo?->strings['a'] === null) {
		echo 'missing';
	}
	echo $foo?->strings['a'] ?? 'default';
	echo isset($foo?->strings['a']);
	echo empty($foo?->strings['a']);
}

function comparedOffsetInMatch(?Foo $foo): void
{
	echo match (true) {
		$foo?->strings['a'] === null => 1,
		default => 2,
	};
	echo $foo?->strings['a'] ?? 'default';
	echo isset($foo?->strings['a']);
	echo empty($foo?->strings['a']);
}

function comparedOffsetOfShape(?Foo $foo): void
{
	if ($foo?->shape['a'] === null) {
		echo 'missing';
	}
	echo $foo?->shape['a'] ?? 'default';
	echo isset($foo?->shape['a']);
	echo empty($foo?->shape['a']);
}

function comparedOffsetOfLongerChain(?Foo $foo): void
{
	if ($foo?->next?->strings['a'] === null) {
		echo 'missing';
	}
	echo $foo?->next?->strings['a'] ?? 'default';
	echo isset($foo?->next?->strings['a']);
	echo empty($foo?->next?->strings['a']);
}

function truthyOffset(?Foo $foo): void
{
	if ($foo?->strings['a']) {
		echo 'exists';
	}
	echo $foo?->strings['a'] ?? 'default';
	echo isset($foo?->strings['a']);
	echo empty($foo?->strings['a']);
}

function insideTheBranches(?Foo $foo): void
{
	if ($foo?->strings['a'] === null) {
		echo $foo?->strings['a'] ?? 'default';
		echo isset($foo?->strings['a']);
		echo empty($foo?->strings['a']);
	} else {
		echo $foo?->strings['a'] ?? 'default';
		echo isset($foo?->strings['a']);
		echo empty($foo?->strings['a']);
	}
}

/** @param array<string, non-falsy-string> $strings */
function variableKey(array $strings, string $key): void
{
	if ($strings[$key] === null) {
		echo 'missing';
	}
	echo $strings[$key] ?? 'default';
	$strings[$key] = 'written';
	echo $strings[$key] ?? 'default';
	echo isset($strings[$key]);
	echo empty($strings[$key]);
}

/** @param array<string, non-falsy-string> $strings */
function writtenOnOnePath(array $strings, string $key, bool $write): void
{
	if ($write) {
		$strings[$key] = 'written';
	}
	echo $strings[$key] ?? 'default';
	echo isset($strings[$key]);
	echo empty($strings[$key]);
}

/** @param array<string, non-falsy-string> $strings */
function unreachableBranch(array $strings, string $key): void
{
	if ($strings[$key] === null) {
		echo $strings[$key] ?? 'default';
		echo isset($strings[$key]);
		echo empty($strings[$key]);
	}
}

/** @param array<string, non-falsy-string>|null $strings */
function unreachableBranchOfNullableArray(?array $strings, string $key): void
{
	if ($strings[$key] === null) {
		echo $strings[$key] ?? 'default';
		echo isset($strings[$key]);
		echo empty($strings[$key]);
	}
}
