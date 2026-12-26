<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug12578;

use function PHPStan\Testing\assertType;

class Foo
{

	/**
	 * @param array<mixed> $array
	 * @param int|string $key
	 * @param 0|1 $zeroOrOne
	 * @param int<1, max> $positive
	 */
	public function unknownKey(array $array, $key, mixed $mixed, int $int, int $zeroOrOne, int $positive): void
	{
		$array[0] = false;
		assertType('non-empty-array<mixed>&hasOffsetValue(0, false)', $array);

		$a = $array;
		$a[$key] = true;
		assertType('non-empty-array<mixed>&hasOffsetValue(0, bool)', $a);
		assertType('bool', $a[0]);

		$a = $array;
		$a[$mixed] = true;
		assertType('bool', $a[0]);

		$a = $array;
		$a[$int] = true;
		assertType('bool', $a[0]);

		$a = $array;
		$a[$zeroOrOne] = true;
		assertType('bool', $a[0]);

		$a = $array;
		$a[$positive] = true;
		assertType('false', $a[0]);

		$a = $array;
		$a[1] = true;
		assertType('false', $a[0]);

		$a = $array;
		$a[0] = true;
		assertType('true', $a[0]);

		$a = $array;
		$a['0'] = true;
		assertType('true', $a[0]);

		$a = $array;
		$a[] = true;
		assertType('false', $a[0]);
	}

	/**
	 * @param array<mixed> $array
	 * @param list<array<string, mixed>> $rows
	 */
	public function loop(array $array, array $rows): void
	{
		$array[0] = false;
		foreach ($rows as $row) {
			$array[$row['key']] = true;
		}

		assertType('bool', $array[0]);
	}

	/**
	 * @param array<array{a: int, b?: string}> $array
	 */
	public function nested(array $array, int $key): void
	{
		$array[0] = ['a' => 1];
		$array[$key]['b'] = 'foo';
		assertType('int', $array[0]['a']);
	}

	/**
	 * @param array<mixed> $array
	 */
	public function reference(array $array, int $key): void
	{
		$array['foo'] = 1;
		$array[$key] = 2;
		assertType('1', $array['foo']);

		$array[$key . 'a'] = 3;
		assertType('1|3', $array['foo']);
	}

	/**
	 * @param array<mixed> $array
	 * @param class-string $className
	 */
	public function className(array $array, string $className): void
	{
		$array['Bug12578\\UnknownClass'] = 1;
		$array['not a class'] = 1;
		$array[$className] = 2;
		assertType('1|2', $array['Bug12578\\UnknownClass']);
		assertType('1', $array['not a class']);
	}

}
