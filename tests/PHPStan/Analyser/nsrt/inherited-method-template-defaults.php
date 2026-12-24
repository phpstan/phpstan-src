<?php // lint >= 8.1

namespace InheritedMethodTemplateDefaults;

use function PHPStan\Testing\assertType;

interface Contract
{

	/**
	 * @template K of array-key = int
	 * @param array<K, mixed>|null $items
	 * @return array<K, static>
	 */
	public static function collect(?array $items): array;

}

class Inherited implements Contract
{

	public static function collect(?array $items): array
	{
		return [];
	}

}

class InheritedReturn implements Contract
{

	/** @param array<int, mixed>|null $items */
	public static function collect(?array $items): array
	{
		return [];
	}

}

class NotInherited implements Contract
{

	/**
	 * @param array<int, mixed>|null $items
	 * @return array<int, static>
	 */
	public static function collect(?array $items): array
	{
		return [];
	}

}

/** @template TKey of array-key */
interface GenericContract
{

	/**
	 * @template K of TKey
	 * @param K $key
	 */
	public function has($key): bool;

	/**
	 * @template T
	 * @param array<T>|null $values
	 * @return list<T>
	 */
	public function listOf(?array $values): array;

}

/** @implements GenericContract<int> */
class IntBox implements GenericContract
{

	public function has($key): bool
	{
		return true;
	}

	public function listOf(?array $values): array
	{
		return [];
	}

}

function test(IntBox $intBox): void
{
	assertType('array<int, InheritedMethodTemplateDefaults\Inherited>', Inherited::collect(null));
	assertType('array<int, InheritedMethodTemplateDefaults\InheritedReturn>', InheritedReturn::collect(null));
	assertType('static-Closure(array<int, mixed>|null): array<int, InheritedMethodTemplateDefaults\NotInherited>', NotInherited::collect(...));
	assertType('Closure<K of int>(K): bool', $intBox->has(...));
	assertType('list<mixed>', $intBox->listOf(null));
}
