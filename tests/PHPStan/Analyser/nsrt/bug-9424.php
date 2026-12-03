<?php declare(strict_types = 1);

namespace Bug9424;

use function PHPStan\Testing\assertType;

/**
 * @phpstan-type FooResult array{foo: int<0, max>}
 * @return FooResult
 */
function foo(): array {
	return ['foo' => 1];
}

function (): void {
	assertType('array{foo: int<0, max>}', foo());
};
