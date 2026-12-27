<?php // lint >= 8.0

declare(strict_types = 1);

namespace NullOffsetOfNullableArray;

use function PHPStan\Testing\assertType;

class Foo
{

	/** @var array{a: int}|null */
	public ?array $shape = null;

	/** @var array<string, string> */
	public array $strings = [];

	/** @param array{a: int|null}|null $a */
	public function shape(?array $a): void
	{
		if ($a['a'] === null) {
			assertType('array{a: null}|null', $a);
		} else {
			assertType('array{a: int}', $a);
		}
		assertType('array{a: int}|array{a: null}|null', $a);
	}

	/** @param array<string, string|null>|null $a */
	public function generalArray(?array $a): void
	{
		if ($a['a'] === null) {
			assertType("(non-empty-array<string, string|null>&hasOffsetValue('a', null))|null", $a);
		} else {
			assertType("non-empty-array<string, string|null>&hasOffsetValue('a', string)", $a);
		}
	}

	/** @param array{x: array{y: int|null}|null}|null $a */
	public function nested(?array $a): void
	{
		if ($a['x']['y'] === null) {
			assertType('array{x: array{y: null}|null}|null', $a);
		} else {
			assertType('array{x: array{y: int}}', $a);
		}
	}

	/** @param array{a: int|null}|null $a */
	public function falsey(?array $a): void
	{
		if (!$a['a']) {
			assertType('array{a: 0|null}|null', $a);
		} else {
			assertType('array{a: int<min, -1>|int<1, max>}', $a);
		}
	}

	/** @param array{a: int|null}|null $a */
	public function isInt(?array $a): void
	{
		if (is_int($a['a'])) {
			assertType('array{a: int}', $a);
		} else {
			assertType('array{a: null}|null', $a);
		}
	}

	/** @param array<string, mixed>|null $a */
	public function offsetOfAnotherKeyType(?array $a): void
	{
		if ($a[7] >= 0.9) {
			echo 'never';
		}
		assertType('array<string, mixed>|null', $a);
	}

	/** @param array{a: int}|null $a */
	public function offsetThatDoesNotExist(?array $a): void
	{
		if ($a['b'] === null) {
			assertType('array{a: int}|null', $a);
		}
		assertType('array{a: int}|null', $a);
	}

	/** @param array<string, string>|null $a */
	public function impossibleValueAtGeneralKey(?array $a, string $key): void
	{
		if ($a[$key] === null) {
			assertType('array<string, string>|null', $a);
		}
		if (is_int($a[$key])) {
			assertType('array<string, string>|null', $a);
		}
		assertType('array<string, string>|null', $a);
	}

	/** @param array<string, string>|list<int>|null $a */
	public function possibleValueAtGeneralKey(?array $a, string $key): void
	{
		if (is_int($a[$key])) {
			assertType('list<int>|null', $a);
		}
	}

	public function nullsafe(?self $foo): void
	{
		if ($foo?->shape['a'] === null) {
			assertType('null', $foo?->shape);
		} else {
			assertType('array{a: int}', $foo->shape);
		}
		assertType('array{a: int}|null', $foo?->shape);
	}

	public function nullsafeOffsetThatMightBeMissing(?self $foo): void
	{
		if ($foo?->strings['a'] === null) {
			assertType('array<string, string>|null', $foo?->strings);
		} else {
			assertType("non-empty-array<string, string>&hasOffsetValue('a', string)", $foo->strings);
		}
		assertType('array<string, string>|null', $foo?->strings);
		assertType('5|string', $foo?->strings['a'] ?? 5);
		assertType('bool', isset($foo?->strings['a']));
		assertType('bool', empty($foo?->strings['a']));
	}

	public function nullsafeInMatch(?self $foo): void
	{
		echo match (true) {
			$foo?->shape['a'] === null => 1,
			default => 2,
		};
		assertType('array{a: int}|null', $foo?->shape);
	}

	/** @param array{a: int|null}|null $a */
	public function written(?array $a, ?int $i): void
	{
		$a['a'] = $i;
		assertType('array{a: int|null}', $a);
		$b = null;
		$b['x']['y'] = $i;
		assertType('array{x: array{y: int|null}}', $b);
	}

}
