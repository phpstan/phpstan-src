<?php // lint >= 8.0

declare(strict_types = 1);

namespace GenericGlobalTypeAliases;

use function PHPStan\Testing\assertType;

// the global aliases are in tests/PHPStan/Analyser/typeAliases.neon

class Foo
{

	/**
	 * @param GlobalSelection $selection
	 * @param GlobalEven $even
	 * @param GlobalBox<int> $box
	 * @param GlobalNumbers<float> $numbers
	 * @param GlobalPair<string> $pairWithDefault
	 * @param GlobalPair<string, bool> $pair
	 * @param GlobalBoxList<string> $boxList
	 * @param list<GlobalBox<GlobalBox<bool>>> $nested
	 */
	public function doFoo(array $selection, array $even, array $box, array $numbers, array $pairWithDefault, array $pair, array $boxList, array $nested): void
	{
		assertType('array<string, GlobalSelection|true>', $selection);
		assertType('array<string, GlobalSelection|true>|true', $selection['a']);
		assertType('array{next: array{next: GlobalEven}|null}', $even);
		assertType('array{value: int}', $box);
		assertType('list<float>', $numbers);
		assertType('array{string, string}', $pairWithDefault);
		assertType('array{string, bool}', $pair);
		assertType('list<array{value: string}>', $boxList);
		assertType('list<array{value: array{value: bool}}>', $nested);
	}

	/**
	 * @param GlobalTree<int> $ints
	 * @param GlobalTree<string> $strings
	 * @param GlobalSwapped<int, string> $swapped
	 */
	public function doRecursion(array $ints, array $strings, array $swapped): void
	{
		assertType('int', $ints['value']);
		assertType('int', $ints['children'][0]['children'][0]['children'][0]['value']);
		assertType('string', $strings['children'][0]['children'][0]['value']);
		assertType('int', $swapped[0]);
		assertType('string', $swapped[1][0][0]);
		assertType('int', $swapped[1][0][1][0][0]);
		assertType('string', $swapped[1][0][1][0][1][0][0]);
	}

	/**
	 * @template T
	 * @param GlobalBox<T> $box
	 * @return T
	 */
	public function unbox(array $box)
	{
		assertType('array{value: T (method GenericGlobalTypeAliases\Foo::unbox(), argument)}', $box);

		return $box['value'];
	}

	/**
	 * @template T
	 * @param GlobalTree<T> $tree
	 * @return list<T>
	 */
	public function flatten(array $tree): array
	{
		assertType('T (method GenericGlobalTypeAliases\Foo::flatten(), argument)', $tree['children'][0]['children'][0]['value']);

		return [];
	}

	/**
	 * @template N of int|float
	 * @param GlobalNumbers<N> $numbers
	 * @return N
	 */
	public function first(array $numbers)
	{
		assertType('list<N of float|int (method GenericGlobalTypeAliases\Foo::first(), argument)>', $numbers);

		return $numbers[0];
	}

	/**
	 * @param GlobalTree<float> $floats
	 */
	public function doCalls(bool $b, array $floats): void
	{
		assertType('bool', $this->unbox(['value' => $b]));
		assertType('list<float>', $this->flatten($floats));
		assertType('1|2', $this->first([1, 2]));
	}

}

/**
 * @phpstan-type LocalBoxes<T> list<GlobalBox<T>>
 * @phpstan-type LocalTree GlobalTree<string>
 */
class LocalAliasesOfGlobalOnes
{

	/**
	 * @param LocalBoxes<int> $boxes
	 * @param LocalTree $tree
	 */
	public function doFoo(array $boxes, array $tree): void
	{
		assertType('list<array{value: int}>', $boxes);
		assertType('string', $tree['children'][0]['children'][0]['value']);
	}

}

/**
 * @template T
 */
class ClassTemplateAsArgument
{

	/**
	 * @param GlobalBox<T> $box
	 */
	public function __construct(public array $box)
	{
		assertType('array{value: T (class GenericGlobalTypeAliases\ClassTemplateAsArgument, argument)}', $box);
	}

	public static function doFoo(): void
	{
		assertType('GenericGlobalTypeAliases\ClassTemplateAsArgument<1>', new self(['value' => 1]));
	}

}

class TemplateBounds
{

	/**
	 * @template U of GlobalBox<int>
	 * @param U $u
	 * @return U
	 */
	public function boxed(array $u): array
	{
		return $u;
	}

	public function doFoo(): void
	{
		assertType('array{value: 5}', $this->boxed(['value' => 5]));
	}

}
