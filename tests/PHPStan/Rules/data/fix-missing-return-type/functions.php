<?php

namespace FixMissingReturnTypeFunction;

function returnsInt()
{
	return 1;
}

/**
 * Does nothing.
 */
function returnsNothing()
{
	echo 'x';
}

function returnsArray(): array
{
	return ['a' => 1];
}

function generator()
{
	yield 'a' => 1;
	return true;
}

function alwaysThrows()
{
	throw new \Exception();
}

function maybeReturnsInt(bool $b)
{
	if ($b) {
		return 1;
	}
}

function bareReturn(bool $b)
{
	if ($b) {
		return;
	}

	return 1;
}

function returnsObjects(bool $b)
{
	if ($b) {
		return new \ArrayObject([]);
	}

	return new \ArrayIterator([]);
}

function returnsFalse()
{
	return false;
}

/**
 * @return \Generator<int, string, float, bool>
 */
function receivesFloats(): \Generator
{
	$x = yield 'a';
	return true;
}

/**
 * @return \Generator<int, string, int|float, void>
 */
function receivesNumbers(): \Generator
{
	$x = yield 'b';
}

function delegates(bool $b)
{
	yield from [1 => 'c'];
	yield from receivesFloats();
	yield from receivesNumbers();
	yield from $b ? receivesFloats() : ['d'];
}

function delegatesToIterator()
{
	yield from new \ArrayIterator(['e' => 'f']);
}

/**
 * @param mixed $m
 */
function returnsMixed($m)
{
	return $m;
}

/**
 * @param array<string, mixed> $a
 */
function returnsArrayOfMixed(array $a)
{
	return ['a' => $a];
}

/**
 * @param mixed $m
 */
function yieldsMixed($m)
{
	yield $m;
}

/**
 * @param array<string> $a
 * @param iterable<int> $i
 */
function returnsArrayOfStrings(array $a, iterable $i, bool $b)
{
	return $b ? $a : $i;
}

/**
 * @return never
 */
function declaredNever()
{
	throw new \Exception();
}

function returnsNever()
{
	return declaredNever();
}

/**
 * @return void
 */
function declaredVoid()
{
}

function returnsVoid()
{
	return declaredVoid();
}

abstract class AbstractAnimal
{
}

interface Named
{
}

interface Aged
{
}

function returnsAnonymousSubclass()
{
	return new class extends AbstractAnimal {
	};
}

function returnsAnonymousImplementation()
{
	return new class implements Named {
	};
}

function returnsAnonymousWithInterfaces()
{
	return new class implements Named, Aged {
	};
}

function returnsAnonymousClass()
{
	return new class {
	};
}

function returnsAnonymousClassOrNull(bool $b)
{
	return $b ? new class extends AbstractAnimal {
	} : null;
}

function returnsAnonymousInArray()
{
	return [new class extends AbstractAnimal {
	}];
}

function returnsSmallShape()
{
	return ['id' => 1, 'name' => 'foo', 'tags' => ['a', 'b'], 'active' => true, 'parent' => null];
}

function returnsLargeShape()
{
	return ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5, 'f' => 6, 'g' => 7, 'h' => 8, 'i' => 9, 'j' => 10, 'k' => 'eleven'];
}

function returnsShapeWithNonAsciiKey()
{
	return ['příliš' => 'žluťoučký', 'kůň' => 'úpěl'];
}

function returnsShapeWithEndOfCommentKey()
{
	return ['a*/' => 1];
}

function dataProvider()
{
	return [
		['today', '+9 days', true, null],
		['-5 days', '+30 days', false, '/Requested ship date.*/'],
	];
}

/**
 * @param list<int> $ints
 */
function returnsListOfConstantString(array $ints)
{
	$strings = [];
	foreach ($ints as $int) {
		$strings[] = 'x';
	}

	return $strings;
}

function yieldsConstantStrings()
{
	yield 'a';
	yield 'b';
}

/**
 * @param array{a: 'x', ...<string, 'y'>} $a
 */
function returnsUnsealedShape(array $a)
{
	return $a;
}

/**
 * @param array{...<string, array{b: 'z', ...<int, 1>}>} $a
 */
function returnsNestedUnsealedShape(array $a)
{
	return $a;
}

class Response
{
}

class RedirectResponse extends Response
{
}

function returnsNewResponses(bool $b)
{
	if ($b) {
		return new RedirectResponse();
	}

	return new Response();
}

function returnsNewResponsesInArray(bool $b)
{
	return [$b ? new RedirectResponse() : new Response()];
}

/**
 * @param array<mixed> $a
 */
function returnsArrayOfMixedValues(array $a)
{
	return $a;
}

/**
 * @param iterable<mixed> $i
 */
function returnsIterableOfMixedValues(iterable $i)
{
	return $i;
}

/**
 * @param array<array<mixed>> $a
 */
function returnsNestedArrayOfMixedValues(array $a)
{
	return $a;
}

/** @param array<int, int|null> $parents */
function buildTree(array $parents): array
{
	$nodes = [];
	foreach ($parents as $id => $parentId) {
		$nodes[$id] = ['id' => $id, 'children' => []];
	}

	$tree = [];
	foreach ($parents as $id => $parentId) {
		if ($parentId !== null && isset($nodes[$parentId])) {
			$nodes[$parentId]['children'][] = &$nodes[$id];
			continue;
		}

		$tree[] = &$nodes[$id];
	}

	return $tree;
}

/**
 * @phpstan-type Node array{id: int, children: list<Node>}
 * @param Node $node
 */
function returnsRecursiveShape(array $node)
{
	return $node;
}

function alwaysThrowsWithUnreachableReturn()
{
	throw new \RuntimeException('fixme');

	return 'some value';
}

function alwaysThrowsWithUnreachableBareReturn()
{
	throw new \RuntimeException('fixme');

	return;
}

function returnsIntWithUnreachableBareReturn()
{
	return 1;

	return;
}

function alwaysThrowsWithClosureReturningValue()
{
	$f = function () {
		return 1;
	};
	$o = new class {
		public function foo()
		{
			return 1;
		}
	};

	throw new \RuntimeException('fixme');
}
