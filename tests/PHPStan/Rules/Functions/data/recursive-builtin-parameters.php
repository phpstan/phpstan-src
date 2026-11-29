<?php declare(strict_types = 1);

namespace RecursiveBuiltinParameters;

class Obj
{

}

/**
 * @param array<string, string|int|array<string, string|null>> $nested
 */
function doFoo(array $nested, string $s): void
{
	// mb_check_encoding() checks nested arrays, and passes over ints, floats, bools and nulls
	mb_check_encoding(['a' => ['b' => 'c', 'd' => 1, 'e' => null]], 'UTF-8');
	mb_check_encoding($nested, 'UTF-8');
	mb_check_encoding(['a' => [new Obj()]], 'UTF-8');

	mb_convert_encoding(['a' => ['b' => 'c', 'd' => 1.5]], 'UTF-8');
	mb_convert_encoding(['a' => ['b' => new Obj()]], 'UTF-8');

	// compact() takes nested arrays of variable names
	compact('s', ['nested', ['s']]);
	compact('s', ['nested', [1]]);
}

/**
 * @param array<string, list<int>>|Obj $maybeArray
 */
function walk($maybeArray): void
{
	// what may not be an array is walked like array_walk() does
	array_walk_recursive($maybeArray, function ($value): void {
		strlen($value);
	});
}
