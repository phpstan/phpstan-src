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
	assertType('non-empty-string', getenv(name: 'APP_ENV'));
	assertType('non-empty-string', getenv(local_only: false, name: 'APP_ENV'));
	assertType('string|false', getenv(name: 'APP_ENV', local_only: true));
	assertType('string|false', getenv(name: 'OTHER'));
}
