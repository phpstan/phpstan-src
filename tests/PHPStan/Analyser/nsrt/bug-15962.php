<?php // lint >= 8.1

namespace Bug15962;

use function PHPStan\Testing\assertType;

assertType('lowercase-string&non-falsy-string', str_replace('a', replace: 'x', subject: 'abc'));
assertType('lowercase-string&non-falsy-string', str_replace(...['a'], replace: 'x', subject: 'abc'));

assertType('lowercase-string&non-falsy-string', str_replace('a', subject: 'abc', replace: ['x']));
assertType('lowercase-string&non-falsy-string', str_replace(...['a'], subject: 'abc', replace: ['x']));

assertType('lowercase-string&non-falsy-string', str_replace(...['search' => 'a'], subject: 'abc', replace: 'x'));

/** @param list<array{1, 2, 3}> $arrays */
function slice(array $arrays): void
{
	assertType('array{2, 3}', array_slice(...$arrays, offset: 1));
}

/** @param array{7: 1, 9: 2} $offsetAndLength */
function sliceWithUnorderedArguments(array $offsetAndLength): void
{
	assertType('array', array_slice([10, 20, 30], ...$offsetAndLength, preserve_keys: false));
}
