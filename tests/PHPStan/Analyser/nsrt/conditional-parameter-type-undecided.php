<?php

namespace ConditionalParameterTypeUndecided;

use function PHPStan\Testing\assertType;

/**
 * @template T
 * @param ($mode is 'list' ? list<T> : T) $v
 * @return T
 */
function listOrValue(string $mode, $v)
{
}

/**
 * @template T
 * @param ($wrap is true ? list<T> : T) $v
 * @return T
 */
function wrapped($v, bool $wrap = false)
{
}

/**
 * @template T
 * @param ($mode is 'value' ? T : null) $v
 * @return T
 */
function valueOrNull(string $mode, $v)
{
}

/**
 * @template T
 * @param ($mode is 'int' ? callable(T): int : callable(T): string) $cb
 * @return T
 */
function callbacks(string $mode, callable $cb)
{
}

/**
 * @template T
 * @template U
 * @param ($mode is 'a' ? T : ($mode is 'b' ? list<T> : array<string, U>)) $v
 * @return T
 */
function nested(string $mode, $v)
{
}

function (string $mode, bool $wrap): void {
	// the condition is undecided, so T is what either branch infers
	assertType('1|array{1}', listOrValue($mode, [1]));
	assertType('1|array{1}', wrapped([1], $wrap));

	// null tells nothing about T, as for T|null
	assertType('mixed', valueOrNull($mode, null));
	assertType('5', valueOrNull($mode, 5));

	// only the branch the argument may be infers
	assertType('int', callbacks($mode, static fn (int $i): int => $i));

	assertType('1|array{1}', nested($mode, [1]));
	// list<T> cannot be an array with a string key
	assertType('array{k: \'v\'}', nested($mode, ['k' => 'v']));

	// decided conditions are unchanged
	assertType('1', listOrValue('list', [1]));
	assertType('array{1}', listOrValue('value', [1]));
};
