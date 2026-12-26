<?php declare(strict_types = 1);

namespace BrokenReference;

use function PHPStan\Testing\assertType;

/** @param array{l: array{v: int}, r: int} $tree */
function descend(array $tree): void
{
	$node = &$tree;
	$node = &$tree['l'];
	assertType('array{v: int}', $node);
	assertType('array{l: array{v: int}, r: int}', $tree);
}

/**
 * @param array<string, mixed> $tree
 * @param list<string> $path
 */
function walkPath(array $tree, array $path): void
{
	$node = &$tree;
	foreach ($path as $key) {
		if (!isset($node[$key]) || !is_array($node[$key])) {
			$node[$key] = [];
		}
		$node = &$node[$key];
	}
	$node = 5;
	unset($node);
	assertType('array<string, mixed>', $tree);
}

function rebind(): void
{
	$a = 1;
	$other = 'other';
	$b = &$a;
	$b = &$other;
	assertType('1', $a);
	assertType("'other'", $b);

	$a = 2;
	assertType("'other'", $b);

	$b = 'written';
	assertType('2', $a);
	assertType("'written'", $other);
}

function rebindMiddleOfChain(): void
{
	$a = 1;
	$other = 'other';
	$b = &$a;
	$c = &$b;
	$b = &$other;
	$a = 2;
	assertType('2', $c);
	$c = 3;
	assertType('3', $a);
	assertType("'other'", $b);
}

function unsetMiddleOfChain(): void
{
	$a = 1;
	$b = &$a;
	$c = &$b;
	unset($b);
	$a = 2;
	assertType('2', $c);
	assertType('null', $b ?? null);
	$b = 'new';
	assertType('2', $a);
}

function rebindArraySlot(): void
{
	$x = 1;
	$other = 'other';
	$array = [&$x];
	$array[0] = &$other;
	assertType('1', $x);
	$x = 5;
	assertType("array{'other'}", $array);
}

function unsetArraySlot(): void
{
	$x = 1;
	$array = ['a' => &$x, 'b' => 2];
	unset($array['a']);
	$array['a'] = 'new';
	assertType('1', $x);
	$x = 5;
	assertType("array{b: 2, a: 'new'}", $array);
}

function otherArraySlotStaysReference(): void
{
	$x = 1;
	$y = 1;
	$array = [&$x, &$y];
	unset($array[0]);
	$x = 'x';
	$y = 'y';
	assertType("array{1: 'y'}", $array);
}

function rebindArrayWithSlot(): void
{
	$x = 1;
	$other = ['other'];
	$array = [&$x];
	$array = &$other;
	assertType('1', $x);
	$x = 5;
	assertType("array{'other'}", $array);
}

function destructuring(): void
{
	$a = 1;
	$b = &$a;
	$list = ['item'];
	[&$b] = $list;
	assertType("'item'", $b);
	assertType('1', $a);
}

function globalVariable(): void
{
	$a = 1;
	$b = &$a;
	global $b;
	assertType('1', $a);
	$b = 'written';
	assertType('1', $a);
}

function staticVariable(): void
{
	$a = 1;
	$b = &$a;
	static $b = 'initial';
	assertType('1', $a);
	$b = 'written';
	assertType('1', $a);
}

/** @param array<int, string> $strings */
function foreachByReference(array $strings): void
{
	$a = 1;
	$b = &$a;
	foreach ($strings as &$b) {
		$b = 'written';
	}
	assertType('1', $a);
}

/** @param array<int, string> $strings */
function foreachByValue(array $strings): void
{
	$a = 1;
	$b = &$a;
	foreach ($strings as $b) {
	}
	assertType('1|string', $a);
}

function arrowFunction(int $x): void
{
	$y = &$x;
	array_map(static fn (string $x) => assertType('int', $y), ['a']);
	static fn () => [$x = 'written', assertType('int', $y)];
}

function closure(int $x): void
{
	$y = &$x;
	static function () use ($x, $y): void {
		$x = 'written';
		assertType('int', $y);
	};
}
