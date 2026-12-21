<?php

namespace Analyser\JsonDecode\Recursive;

use function PHPStan\Testing\assertType;

/**
 * @phpstan-type Json_Value scalar|null|array<array-key, Json_Value>
 */
class Foo
{

	/**
	 * @return array<array-key, Json_Value>|null
	 */
	public function decodeArray(string $json): ?array
	{
		$parsed = json_decode($json, true);
		assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>', $parsed);

		if (!is_array($parsed)) {
			return null;
		}

		assertType('array<__recursive<(array<__recursion>|bool|float|int|string|null)>>', $parsed);

		return $parsed;
	}

	public function nested(string $json): void
	{
		$parsed = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($parsed) || !isset($parsed['a']) || !is_array($parsed['a'])) {
			return;
		}

		assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>', $parsed['a']['b']);
	}

	public function objects(string $json): void
	{
		$parsed = json_decode($json);
		if (!is_array($parsed)) {
			return;
		}

		assertType('list<__recursive<(bool|float|int|list<__recursion>|stdClass|string|null)>>', $parsed);
	}

	public function unchecked(string $json): void
	{
		$parsed = json_decode($json, true);

		// used without a check, an offset of the benevolent union is the whole union again
		assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>', $parsed['a']);
		assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>', $parsed['a']['b']);
	}

	public function checked(string $json): void
	{
		$parsed = json_decode($json, true);

		if (isset($parsed['a'])) {
			assertType('non-empty-array<__recursive<(array<__recursion>|bool|float|int|string|null)>>&hasOffsetValue(\'a\', (array<__recursive<(array<__recursion>|bool|float|int|string|null)>>|bool|float|int|string))', $parsed);
			assertType('(array<__recursive<(array<__recursion>|bool|float|int|string|null)>>|bool|float|int|string)', $parsed['a']);
		}

		if (is_array($parsed) && isset($parsed['a']) && is_string($parsed['a'])) {
			assertType('string', $parsed['a']);
		}
	}

}
