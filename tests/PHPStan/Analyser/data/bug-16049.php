<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug16049;

use function PHPStan\Testing\assertType;

function knownVariables(string $name): void {
	assertType('non-empty-string', getenv('APP_ENV'));
	assertType('non-empty-string', getenv('APP_SECRET', false));
	assertType('string|false', getenv('OTHER'));
	assertType('string|false', getenv('APP_ENV', true));
	assertType('string|false', getenv($name));
	assertType('array<string, string>', getenv());
}
