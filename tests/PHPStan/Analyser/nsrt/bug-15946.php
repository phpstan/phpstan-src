<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug15946Types;

use function PHPStan\Testing\assertType;

/**
 * @param array<int, string>|array<string, string> $types
 */
function copyTypes(array $types): void
{
	$copy = [];
	foreach ($types as $key => $type) {
		$copy[$key] = $type;
	}

	assertType('array<int, string>|array<string, string>', $copy);
}

enum ParameterType { case STRING; }
enum ArrayParameterType { case STRING; }

/**
 * @param array<int<0, max>, string|ParameterType|ArrayParameterType>|array<string, string|ParameterType|ArrayParameterType> $types
 */
function nonArrayTypes(array $types): void
{
	$nonArrayTypes = [];
	foreach ($types as $key => $type) {
		if ($type instanceof ArrayParameterType) {
			return;
		}

		$nonArrayTypes[$key] = $type;
	}

	assertType('array<int<0, max>, Bug15946Types\ParameterType|string>|array<string, Bug15946Types\ParameterType|string>', $nonArrayTypes);
}

/**
 * @param array<int, string>|array<string, int> $types
 */
function swapKeysAndValues(array $types): void
{
	$flipped = [];
	foreach ($types as $key => $type) {
		$flipped[$type] = $key;
	}

	assertType('array<int, string>|array<string, int>', $flipped);
}
