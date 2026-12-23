<?php declare(strict_types = 1);

namespace JsonDecodeBenevolent;

function takesString(string $s): void
{
}

/**
 * @param array<mixed> $a
 */
function takesArray(array $a): void
{
}

function unchecked(string $json): void
{
	takesString(json_decode($json));
	takesArray(json_decode($json, true));
	takesString(json_decode($json, true)['a']);
}

function checked(string $json): void
{
	$value = json_decode($json);
	if (is_string($value)) {
		takesString($value);
	}

	$value = json_decode($json, true);
	if (is_array($value)) {
		takesArray($value);
		if (isset($value['a']) && is_string($value['a'])) {
			takesString($value['a']);
		}
	}
}
