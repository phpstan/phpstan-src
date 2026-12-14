<?php declare(strict_types = 1);

namespace Bug16036;

use function PHPStan\Testing\assertType;

/** @template T */
class Inv {
	/** @param T $v */
	public function set($v): void {}
}

/**
 * @param Inv|Inv<*> $a
 * @param Inv<*>|Inv $b
 * @param Inv<*> $star
 */
function f($a, $b, Inv $raw, Inv $star, bool $x): void {
	assertType('Bug16036\Inv', $a);
	assertType('Bug16036\Inv', $b);
	$p = $x ? $raw : $star;
	$q = $x ? $star : $raw;
	assertType('Bug16036\Inv', $p);
	assertType('Bug16036\Inv', $q);
	if (is_a($star, Inv::class)) {
		assertType('Bug16036\Inv<*>', $star);
	}
}
