<?php declare(strict_types = 1);

namespace Bug16008Types;

use function PHPStan\Testing\assertType;

function selfKeyed(string $item): void
{
	$list = [];
	$list[\count($list) + 1] = $item;
	assertType('array{1: string}', $list);

	$list[\count($list) + 1] = 'b';
	assertType('array{1: string, 2: \'b\'}', $list);
}

function nested(string $item): void
{
	$a = ['x' => []];
	$a['x'][\count($a['x'])] = $item;
	assertType('array{x: array{string}}', $a);

	$a['x'][\count($a['x'])] = 'b';
	assertType('array{x: array{string, \'b\'}}', $a);
}

function readsKeyOfItself(): void
{
	$a = [0 => 1];
	$a[$a[0]] = 'x';
	assertType('array{1, \'x\'}', $a);
}

function inLoop(): void
{
	$list = [];
	for ($i = 0; $i < 3; $i++) {
		$list[\count($list)] = $i;
	}
	assertType('non-empty-array<int<0, max>, int<0, 2>>', $list);
}

function destructured(string $item): void
{
	$list = [];
	[$list[\count($list)]] = [$item];
	assertType('array{string}', $list);
}

/** @param list<string> $items */
function foreachTarget(array $items): void
{
	$list = [];
	foreach ($items as $list[\count($list)]) {
	}
	assertType('array<int<0, max>, string>', $list);
}

class Foo
{

	/** @var array<int, string> */
	private array $items = [];

	public function add(string $item): void
	{
		$this->items = [];
		$this->items[\count($this->items)] = $item;
		assertType('array{string}', $this->items);
	}

}
