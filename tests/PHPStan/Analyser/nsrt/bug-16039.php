<?php // lint >= 8.0

declare(strict_types=1);

namespace Bug16039;

use function PHPStan\Testing\assertType;

/** @template T */
interface Query {}

/**
 * @template T
 * @implements Query<T>
 */
class CacheableQuery implements Query {
	public function hit(): void {}
	public function warm(): void {}
}

final class Plain {}

/** @param Query<string>|Plain $q */
function f($q): void {
	if ($q instanceof CacheableQuery) {
		$q->hit();
	}
	assertType('Bug16039\Plain|Bug16039\Query<string>', $q);
	if ($q instanceof CacheableQuery) {
		$q->warm();
	}
}
