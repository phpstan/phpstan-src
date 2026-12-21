<?php declare(strict_types = 1);

namespace ClosureDeclaredReturnTypeMixedWitness;

use function PHPStan\Testing\assertType;

/**
 * @template K of array-key
 * @template V
 * @param callable(mixed, mixed): array<K, V> $callback
 * @return array<K, V>
 */
function mapWithKeys(callable $callback): array
{
	return [];
}

function doFoo(): void
{
	$inferred = fn ($value, $key) => [$key => is_string($key) ? $value : null];
	$declared = fn ($value, $key): array => [$key => is_string($key) ? $value : null];
	assertType('array<mixed+null>', mapWithKeys($inferred));
	assertType('array<mixed+null>', mapWithKeys($declared));

	$declaredClosure = function ($value, $key): array {
		return [$key => is_string($key) ? $value : null];
	};
	assertType('array<mixed+null>', mapWithKeys($declaredClosure));
}
