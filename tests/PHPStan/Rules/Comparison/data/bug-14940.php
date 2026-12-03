<?php declare(strict_types = 1);

namespace Bug14940Comparison;

/**
 * @param array{foo?: 1, bar?: 1, baz?: 2, qux?: 2} $a
 */
function f(array $a): void
{
	$keys = array_keys($a);
	if (count($keys) === 2 && $keys[1] === 'foo') {
		echo "reachable at runtime!\n";
	}
}

// Accepted (array{...} acceptance is order-insensitive), and at runtime:
// array_keys(['qux' => 2, 'foo' => 1]) === ['qux', 'foo'] -> $keys[1] === 'foo' is TRUE
f(['qux' => 2, 'foo' => 1]);

