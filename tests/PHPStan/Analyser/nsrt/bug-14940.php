<?php declare(strict_types = 1);

namespace Bug14940;

use function PHPStan\Testing\assertType;

/**
 * @param array{foo?: 1, bar?: 1, baz?: 2, qux?: 2} $a
 */
function f(array $a): void
{
	$keys = array_keys($a);
	assertType("list{0?: 'bar'|'baz'|'foo'|'qux', 1?: 'bar'|'baz'|'foo'|'qux', 2?: 'bar'|'baz'|'foo'|'qux', 3?: 'bar'|'baz'|'foo'|'qux'}", $keys);
	if (count($keys) === 2 && $keys[1] === 'foo') {
		echo "reachable at runtime!\n";
	}
}

// Accepted (array{...} acceptance is order-insensitive), and at runtime:
// array_keys(['qux' => 2, 'foo' => 1]) === ['qux', 'foo'] -> $keys[1] === 'foo' is TRUE
f(['qux' => 2, 'foo' => 1]);

