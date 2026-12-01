<?php // lint >= 8.0

namespace MixedWitnessShapeUnion;

use function PHPStan\Testing\assertType;

/** @param mixed[] $a */
function shapes(mixed $m, array $a, bool $c, bool $c2, bool $c3): void
{
	$holder = ['k' => $m];
	if ($c) {
		$holder['x'] = 1;
	}
	if ($c2) {
		$holder['y'] = 2;
	}
	$held = ['k' => $a['x'] ?? ''];
	assertType("array{k: mixed~null+''}", $held);
	assertType('array{k: mixed, x?: 1, y?: 2}', $c3 ? $holder : $held);
	assertType('array{k: mixed, x?: 1, y?: 2}', $c3 ? $held : $holder);

	// the merged shape keeps the witness the holding one lacks
	$holder = ['p' => $a['p'], 'q' => $a['q']];
	if ($c) {
		$holder['z'] = 1;
	}
	$held = ['p' => $a['p'], 'q' => $a['x'] ?? null];
	assertType('array{p: mixed, q: mixed+null}', $held);
	assertType('array{p: mixed, q: mixed+null, z?: 1}', $c3 ? $holder : $held);
	assertType('array{p: mixed, q: mixed+null, z?: 1}', $c3 ? $held : $holder);
}

/** @param mixed[] $a */
function lists(mixed $m, array $a, bool $c, bool $c2, bool $c3): void
{
	$holder = [$m];
	if ($c) {
		$holder[] = 1;
	}
	if ($c2) {
		$holder[] = 2;
	}
	assertType('list{0: mixed, 1?: 1|2, 2?: 2}', $holder);
	$held = [$a['x'] ?? '', 1];
	assertType("array{mixed~null+'', 1}", $held);
	assertType('list{0: mixed, 1?: 1|2, 2?: 2}', $c3 ? $holder : $held);
	assertType('list{0: mixed, 1?: 1|2, 2?: 2}', $c3 ? $held : $holder);

	// lists of one length range whose values differ in witnesses only
	$shorter = [$a['p']];
	if ($c) {
		$shorter[] = 1;
	}
	$longer = [$a['x'] ?? null, 1, 2];
	assertType('array{mixed+null, 1, 2}', $longer);
	assertType('list{0: mixed, 1?: 1, 2?: 2}', $c3 ? $shorter : $longer);
	assertType('list{0: mixed, 1?: 1, 2?: 2}', $c3 ? $longer : $shorter);
}
