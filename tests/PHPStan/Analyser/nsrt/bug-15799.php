<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug15799;

use function PHPStan\Testing\assertType;

/**
 * @return ($name is null ? null : string)
 */
function label(?string $name = null): ?string
{
	return $name;
}

/**
 * @template T of string|null
 * @param T $name
 * @return T
 */
function tlabel(?string $name = null): ?string
{
	return $name;
}

/** @param list<string> $names */
function unpackPossiblyEmptyList(array $names): void
{
	assertType('null', label(...[]));
	assertType('string', label(...['foo']));
	assertType('string', label('foo'));
	assertType('null', label());
	assertType('string|null', label(...$names));
	assertType('string|null', tlabel(...$names));
}

/** @param non-empty-list<string> $names */
function unpackNonEmptyList(array $names): void
{
	assertType('string', label(...$names));
	assertType('string', tlabel(...$names));
}

/** @param array<string> $names */
function unpackPossiblyEmptyArray(array $names): void
{
	assertType('string|null', label(...$names));
}

/** @param non-empty-array<string> $names */
function unpackNonEmptyArray(array $names): void
{
	assertType('string', label(...$names));
}

/** @param array{0?: string, 1?: string} $names */
function unpackArrayShapeWithOptionalKeys(array $names): void
{
	assertType('string|null', label(...$names));
}

/** @param array{0: string, 1?: string} $names */
function unpackArrayShapeWithRequiredKey(array $names): void
{
	assertType('string', label(...$names));
}
