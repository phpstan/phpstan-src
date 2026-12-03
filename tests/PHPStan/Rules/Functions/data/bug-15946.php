<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug15946;

/**
 * @param array<int, string>|array<string, string> $types
 * @return array<int, string>|array<string, string>
 */
function copyTypes(array $types): array
{
	$copy = [];
	foreach ($types as $key => $type) {
		$copy[$key] = $type;
	}

	return $copy;
}

enum ParameterType { case STRING; }
enum ArrayParameterType { case STRING; }

/**
 * Like Doctrine\DBAL\Connection::expandArrayParameters()
 *
 * @param array<int<0, max>, string|ParameterType|ArrayParameterType>|array<string, string|ParameterType|ArrayParameterType> $types
 * @return array<int<0, max>, string|ParameterType>|array<string, string|ParameterType>|null
 */
function nonArrayTypes(array $types): ?array
{
	$nonArrayTypes = [];
	foreach ($types as $key => $type) {
		if ($type instanceof ArrayParameterType) {
			return null;
		}

		$nonArrayTypes[$key] = $type;
	}

	return $nonArrayTypes;
}
