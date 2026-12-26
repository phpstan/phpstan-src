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
	assertType('5|array', $tree);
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

/** @param iterable<string, mixed> $rows */
function descendInLoop(iterable $rows): void
{
	$data = [];
	foreach ($rows as $path => $value) {
		$cursor = &$data;
		foreach (explode('.', $path) as $segment) {
			if (!is_array($cursor)) {
				$cursor = [];
			}
			$cursor[$segment] ??= [];
			$cursor = &$cursor[$segment];
		}
		$cursor = $value;
		unset($cursor);
	}
	assertType('array', $data);
}

/** @param array{l: array{m: array{v: int}, k: string}, r: int} $tree */
function descendTwoLevels(array $tree): void
{
	$node = &$tree;
	$node = &$node['l']['m'];
	assertType('array{v: int}', $node);
	$node = 'written';
	assertType("'written'", $node);
	assertType('array{l: array{m: mixed, k: string}, r: int}', $tree);
}

function descendWithSideEffect(): void
{
	$data = [1 => ['a'], 2 => ['b']];
	$i = 1;
	$node = &$data;
	$node = &$node[$i++];
	assertType("array{'a'}", $node);
	assertType('2', $i);
	assertType("array{1: mixed, 2: array{'b'}}", $data);
}

/** @param \ArrayObject<string, int> $object */
function descendIntoArrayAccess(\ArrayObject $object): void
{
	$node = &$object;
	$node = &$node['x'];
	assertType('ArrayObject<string, int>', $object);
}

function reboundInOneBranch(bool $rebind): void
{
	$a = 1;
	$b = 2;
	$node = &$a;
	if ($rebind) {
		$node = &$b;
	}
	$node = 'written';
	assertType("1|'written'", $a);
	assertType("2|'written'", $b);
	assertType("'written'", $node);
	$a = 3;
	assertType("3|'written'", $node);
}

function unsetInOneBranch(bool $unset): void
{
	$a = 1;
	$b = &$a;
	$c = &$b;
	if ($unset) {
		unset($b);
	}
	$b = 'written';
	assertType("1|'written'", $a);
	assertType("1|'written'", $c);
}

function connectedInOneBranch(bool $connect): void
{
	$a = 1;
	$b = 2;
	if ($connect) {
		$b = &$a;
	}
	$a = 'written';
	assertType("1|2|'written'", $b);
}

function brokenInBothBranches(bool $x): void
{
	$a = 1;
	$b = &$a;
	if ($x) {
		unset($b);
	} else {
		$other = 2;
		$b = &$other;
	}
	$b = 'written';
	assertType('1', $a);
}

/** @param list<int> $list */
function writeAfterForeachByReference(array $list): void
{
	foreach ($list as &$value) {
	}
	$value = 'written';
	assertType("list<'written'|int>", $list);
}
