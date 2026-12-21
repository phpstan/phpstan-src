<?php declare(strict_types = 1);

/*
 * instructions: 781.8M
 * cycles: 935.4M
 * memory: 1.519MiB
 */

namespace BenchIssetOrChainOptionalKeys;

/**
 * @param array{a1?: int, b1?: int, a2?: int, b2?: int, a3?: int, b3?: int, a4?: int, b4?: int, a5?: int, b5?: int, a6?: int, b6?: int, a7?: int, b7?: int} $a
 */
function f(array $a): void
{
	if (isset($a['a1']) || isset($a['b1'])) {
		echo 'x';
	}
	if (isset($a['a2']) || isset($a['b2'])) {
		echo 'x';
	}
	if (isset($a['a3']) || isset($a['b3'])) {
		echo 'x';
	}
	if (isset($a['a4']) || isset($a['b4'])) {
		echo 'x';
	}
	if (isset($a['a5']) || isset($a['b5'])) {
		echo 'x';
	}
	if (isset($a['a6']) || isset($a['b6'])) {
		echo 'x';
	}
	if (isset($a['a7']) || isset($a['b7'])) {
		echo 'x';
	}
}
