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
