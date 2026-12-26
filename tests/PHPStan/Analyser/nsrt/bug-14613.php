<?php // lint >= 8.0

namespace Bug14613;

use function PHPStan\Testing\assertType;

class TypeChecker {
	// assertArrayType: determines the narrowest type for ValueTStr in phpstan-assert, but the widest type for KeyTStr
	/**
	 *
	 * @template KeyTStr of 'string'|'integer'
	 * @template ValueTStr of 'string'|'integer'
	 * 
	 * @param KeyTStr $keyType
	 * @param ValueTStr $elemType
	 * 
	 * @phpstan-assert array<(KeyTStr is 'integer' ? int : (KeyTStr is 'string' ? string : never)), (ValueTStr is 'integer' ? int : (ValueTStr is 'string' ? string : never))> $value
	 */
	public static function assertArrayType(mixed $value, string $keyType, string $elemType): void {
		
	}


	// assertArrayType2: finds KeyT in phpstan-assert, but not ValueT
	/**
	 *
	 * @template KeyTStr of 'string'|'integer'
	 * @template ValueTStr of 'string'|'integer'
	 * 
	 * @param KeyTStr $keyType
	 * @param ValueTStr $elemType
	 * 
	 * @phpstan-type KeyT (KeyTStr is 'integer' ? int : (KeyTStr is 'string' ? string : never))
	 * @phpstan-type ValueT (ValueTStr is 'integer' ? int : (ValueTStr is 'string' ? string : never))
	 * @phpstan-assert array<KeyT, ValueT> $value
	 */
	public static function assertArrayType2(mixed $value, string $keyType, string $elemType): void {
		
	}

	/**
	 *
	 * @param array<mixed> $a
	 */
	public static function main(array $a): void {
		self::assertArrayType($a, 'integer', 'string');
		assertType('array<int, string>', $a);
	}

	/**
	 *
	 * @param array<mixed> $a
	 */
	public static function main2(array $a): void {
		self::assertArrayType2($a, 'integer', 'string');
		assertType('array<int, string>', $a);
	}
}
