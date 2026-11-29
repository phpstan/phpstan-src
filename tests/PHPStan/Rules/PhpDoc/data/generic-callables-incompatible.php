<?php declare(strict_types=1); // lint > 8.0

namespace GenericCallablesIncompatible;

use Closure;
use stdClass;

/**
 * @param Closure<stdClass>(stdClass $val): stdClass $existingClass
 */
function existingClass(Closure $existingClass): void
{
}

/**
 * @param Closure<TypeAlias>(TypeAlias $val): TypeAlias $existingTypeAlias
 */
function existingTypeAlias(Closure $existingTypeAlias): void
{
}

/**
 * @param Closure<T of Invalid>(T $val): T $invalidBoundType
 */
function invalidBoundType(Closure $invalidBoundType): void
{
}

/**
 * @param Closure<T of null>(T $val): T $closure
 */
function testNull(Closure $closure): void
{
}

/**
 * @template T
 * @param Closure<T>(T $val): T $shadows
 */
function testShadowFunction(Closure $shadows): void
{
}

/**
 * @param-out Closure<stdClass>(stdClass $val): stdClass $existingClass
 */
function existingClassParamOut(Closure &$existingClass): void
{
}

/**
 * @template U
 */
class Test
{
	/**
	 * @template T
	 * @param Closure<T, U>(T $val): T $shadows
	 */
	function testShadowMethod(Closure $shadows): void
	{
	}

	/**
	 * @template T
	 * @return Closure<T, U>(T $val): T
	 */
	function testShadowMethodReturn(): Closure
	{
	}
}

/**
 * @return Closure<stdClass>(stdClass $val): stdClass
 */
function existingClassReturn(): Closure
{
}

/**
 * @return Closure<TypeAlias>(TypeAlias $val): TypeAlias
 */
function existingTypeAliasReturn(): Closure
{
}

/**
 * @return Closure<T of Invalid>(T $val): T
 */
function invalidBoundTypeReturn(): Closure
{
}

/**
 * @return Closure<T of null>(T $val): T
 */
function nullReturn(): Closure
{
}

/**
 * @template T
 * @return Closure<T>(T $val): T
 */
function testShadowFunctionReturn(): Closure
{
}

/**
 * @template U
 */
class Test2
{
	/**
	 * @param Closure<stdClass>(stdClass $val): stdClass $existingClass
	 */
	public function existingClass(Closure $existingClass): void
	{
	}

	/**
	 * @param Closure<TypeAlias>(TypeAlias $val): TypeAlias $existingTypeAlias
	 */
	public function existingTypeAlias(Closure $existingTypeAlias): void
	{
	}

	/**
	 * @param Closure<T of Invalid>(T $val): T $invalidBoundType
	 */
	public function invalidBoundType(Closure $invalidBoundType): void
	{
	}

	/**
	 * @param Closure<T of null>(T $val): T $closure
	 */
	public function nullType(Closure $closure): void
	{
	}

	/**
	 * @return Closure<stdClass>(stdClass $val): stdClass
	 */
	public function existingClassReturn(): Closure
	{
	}

	/**
	 * @return Closure<TypeAlias>(TypeAlias $val): TypeAlias
	 */
	public function existingTypeAliasReturn(): Closure
	{
	}

	/**
	 * @return Closure<T of Invalid>(T $val): T
	 */
	public function invalidBoundTypeReturn(): Closure
	{
	}

	/**
	 * @return Closure<T of null>(T $val): T
	 */
	public function nullReturn(): Closure
	{
	}
}

/**
 * @template T
 * @param-out Closure<T>(T $val): T $existingClass
 */
function shadowsParamOut(Closure &$existingClass): void
{
}

/**
 * @template T
 * @param-out list<Closure<T>(T $val): T> $existingClasses
 */
function shadowsParamOutArray(array &$existingClasses): void
{
}

/**
 * @template T
 * @return list<Closure<T>(T $val): T>
 */
function shadowsReturnArray(): array
{
}

/**
 * @template T
 */
class Test3
{
	/**
	 * @param Closure<T>(T): T $shadows
	 */
	public function __construct(private Closure $shadows) {}
}

/**
 * @param Closure<T>(Closure<T of int>(T): T, T): T $shadowsEnclosing
 * @param Closure<T>(Closure<U of int>(U): T, T): T $doesNotShadow
 */
function testShadowEnclosingCallable(Closure $shadowsEnclosing, Closure $doesNotShadow): void
{
}

/**
 * @template T of object
 */
class ArrayKeyTemplates
{

	/**
	 * @template K of string
	 * @param array<K of 'a'|'b', list<K>> $shadowsMethod
	 * @param array{a: int, ...<K of string, list<K>>} $shadowsMethodInShape
	 * @param Closure<V>(array<V of 'a', V>): void $shadowsCallable
	 * @param array<J of 'a', Closure<J>(J): void> $callableShadowsKey
	 * @param array<class-string<T>, T> $declaresNothing
	 * @return array<K of 'a'|'b', K>
	 */
	public function doFoo(array $shadowsMethod, array $shadowsMethodInShape, Closure $shadowsCallable, array $callableShadowsKey, array $declaresNothing): array
	{
		return [];
	}

}

/**
 * @template T
 */
interface Box {}

/**
 * Only an array key declares a template.
 *
 * @param array<int, K of string> $inValue
 * @param list<K of int> $inList
 * @param Box<K of int> $inGenericObject
 * @param iterable<K of int, K> $inIterable
 * @param array<K of int> $withoutValue
 * @param array<K of object, K> $boundNotArrayKey
 * @param class-string-map<T of int, T> $boundNotObject
 * @param array<K of int, K> $declared
 */
function templateDeclarations(array $inValue, array $inList, Box $inGenericObject, iterable $inIterable, array $withoutValue, array $boundNotArrayKey, array $boundNotObject, array $declared): void
{
}
