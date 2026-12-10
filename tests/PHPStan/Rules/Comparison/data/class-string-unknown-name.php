<?php declare(strict_types = 1);

namespace ClassStringUnknownName;

class Known {}

/**
 * @param class-string $classString
 * @param class-string<object> $objectClassString
 * @param class-string<Known> $knownClassString
 */
function compare(string $classString, string $objectClassString, string $knownClassString): void
{
	// a class PHPStan does not know may exist at runtime
	if ($classString === 'UnknownClass') {}
	if ($objectClassString === 'UnknownClass') {}
	if ($knownClassString === 'UnknownClass') {}

	// a string that cannot name a class never does
	if ($classString === 'not a class') {}
	if ($objectClassString === 'not a class') {}
	if ($knownClassString === 'not a class') {}

	// stdClass is known not to be a Known
	if ($knownClassString === 'stdClass') {}
}
