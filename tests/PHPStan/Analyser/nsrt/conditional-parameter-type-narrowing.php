<?php // lint >= 8.0

namespace ConditionalParameterTypeNarrowing;

use function PHPStan\Testing\assertType;

/**
 * @param int|string $a
 * @param ($a is int ? int : string) $b
 * @param ($b is int ? 'I' : 'S') $c
 */
function chain(int|string $a, int|string $b, string $c): void
{
	if (is_int($a)) {
		assertType('int', $b);
		assertType("'I'", $c);
	} else {
		assertType('string', $b);
		assertType("'S'", $c);
	}

	assertType("'I'|'S'", $c);
}

/**
 * @param ($c is int ? 'I' : 'S') $d
 * @param ($b is int ? int : string) $c
 * @param ($a is int ? int : string) $b
 * @param int|string $a
 */
function chainDeclaredBackwards(string $d, int|string $c, int|string $b, int|string $a): void
{
	if (is_int($a)) {
		assertType('int', $c);
		assertType("'I'", $d);
	} else {
		assertType('string', $c);
		assertType("'S'", $d);
	}

	if (is_int($b)) {
		assertType("'I'", $d);
	}
}

/**
 * @param ($a is int ? int : string)|null $b
 */
function nullable(int|string $a, int|string|null $b): void
{
	if (is_int($a)) {
		assertType('int|null', $b);
	} else {
		assertType('string|null', $b);
	}
}

/**
 * @param ($a is int ? int : string)|null $b
 * @param ($b is int ? 'I' : 'S') $c
 */
function chainThroughNullable(int|string $a, int|string|null $b, string $c): void
{
	if (is_int($a)) {
		// $b can still be null, which is not int
		assertType("'I'|'S'", $c);
	}

	if (is_int($b)) {
		assertType("'I'", $c);
	}
}

/**
 * @param ($b is int ? int : string) $a
 * @param ($a is int ? int : string) $b
 */
function cycle(int|string $a, int|string $b): void
{
	if (is_int($a)) {
		assertType('int', $b);
	} else {
		assertType('string', $b);
	}
}

/**
 * @template T of int|string
 * @param T $a
 * @param (T is int ? 'I' : 'S') $c
 */
function conditionOnTemplate(int|string $a, string $c): void
{
	if (is_int($a)) {
		// T can be int|string, with an int passed for $a
		assertType("'I'|'S'", $c);
	}
}

/**
 * @param \Closure(): ($a is int ? int : string) $cb
 */
function inClosureReturnType(int|string $a, \Closure $cb): void
{
	assertType('int|string', $cb());
	if (is_int($a)) {
		assertType('int', $cb());
	} else {
		assertType('string', $cb());
	}
}

/**
 * @param \Closure(int|string $a): ($a is int ? 'I' : 'S') $cb
 */
function onClosureOwnParameter(int|string $a, \Closure $cb): void
{
	if (is_int($a)) {
		assertType("'S'", $cb('x'));
	} else {
		assertType("'I'", $cb(1));
	}
}
