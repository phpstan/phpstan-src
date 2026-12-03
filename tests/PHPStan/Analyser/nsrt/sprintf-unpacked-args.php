<?php declare(strict_types = 1);

namespace SprintfUnpackedArgs;

use function PHPStan\Testing\assertType;
use function sprintf;

/**
 * @param non-empty-string $format
 * @param lowercase-string $lowerFormat
 * @param non-empty-string&lowercase-string $nonEmptyLowerFormat
 * @param list<string> $strings
 * @param list<non-empty-string> $nonEmptyStrings
 * @param list<lowercase-string> $lowerStrings
 * @param list<non-empty-string&lowercase-string> $nonEmptyLowerStrings
 * @param list<int> $ints
 * @param array{non-empty-string, non-empty-string} $shape
 * @param array{non-empty-string, string} $partialShape
 * @param iterable<non-empty-string> $iterable
 * @param \Traversable<int, non-empty-string> $traversable
 */
function doFoo(
	string $format,
	string $lowerFormat,
	string $nonEmptyLowerFormat,
	array $strings,
	array $nonEmptyStrings,
	array $lowerStrings,
	array $nonEmptyLowerStrings,
	array $ints,
	array $shape,
	array $partialShape,
	iterable $iterable,
	\Traversable $traversable
): void
{
	assertType('string', sprintf($format, ...$strings));
	assertType('non-empty-string', sprintf($format, ...$nonEmptyStrings));
	assertType('non-empty-string', sprintf($format, ...$ints));
	assertType('non-empty-string', sprintf($format, ...$shape));
	assertType('string', sprintf($format, ...$partialShape));
	assertType('non-empty-string', sprintf($format, ...$iterable));
	assertType('non-empty-string', sprintf($format, ...$traversable));

	assertType('non-empty-string', sprintf($format, 'a', ...$nonEmptyStrings));
	assertType('string', sprintf($format, '', ...$nonEmptyStrings));
	assertType('string', sprintf($format, 'a', ...$strings));
	assertType('non-empty-string', sprintf($format, ...$nonEmptyStrings, ...$shape));
	assertType('string', sprintf($format, ...$nonEmptyStrings, ...$strings));

	assertType('lowercase-string', sprintf($lowerFormat, ...$lowerStrings));
	assertType('lowercase-string', sprintf($lowerFormat, ...$ints));
	assertType('string', sprintf($lowerFormat, ...$strings));
	assertType('lowercase-string&non-empty-string', sprintf($nonEmptyLowerFormat, ...$nonEmptyLowerStrings));

	assertType('lowercase-string', sprintf('%s', ...$lowerStrings));
	assertType('lowercase-string&non-falsy-string', sprintf('a%s', ...$lowerStrings));
	assertType('lowercase-string&numeric-string', sprintf('%d', ...$lowerStrings));
}
