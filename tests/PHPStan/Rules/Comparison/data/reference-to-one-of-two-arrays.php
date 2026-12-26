<?php declare(strict_types = 1);

namespace ReferenceToOneOfTwoArrays;

/**
 * @param array<string, bool> $fields
 * @return array<mixed>
 */
function doFoo(array $fields): array
{
	$payload = [];
	$extensions = [];
	foreach ($fields as $name => $isExtension) {
		$cursor = &$payload;
		if ($isExtension) {
			$cursor = &$extensions;
		}
		$cursor[$name] = 1;
	}

	if ($payload === []) {
		return [];
	}
	if ($extensions !== []) {
		$payload['extensions'] = $extensions;
	}

	return $payload;
}
