<?php // lint >= 8.0

namespace Bug16043;

use function PHPStan\Testing\assertType;

/** @param \Generator<int, string> $g */
function consume(\Generator $g): void {}

/** @param iterable<int, string> $it */
function f(mixed $m, object $o, iterable $it): void {
	if ($m instanceof \SplObjectStorage) {
		assertType('SplObjectStorage', $m);
		$m->offsetSet($o, 1);
	}
	if ($o instanceof \ArrayAccess) {
		assertType('ArrayAccess', $o);
		$o['a'] = 1;
	}
	if ($it instanceof \Generator) {
		assertType('Generator<int, string, mixed, mixed>', $it);
		consume($it);
	}
}
