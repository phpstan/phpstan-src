<?php declare(strict_types = 1);

namespace RecursiveTypes;

use function PHPStan\Testing\assertType;

class Foo
{

	/**
	 * @param __recursive<array<string, string|__recursion>> $nested
	 */
	public function offsets(array $nested): void
	{
		assertType('__recursive<array<string, __recursion|string>>', $nested);
		assertType('__recursive<array<string, __recursion|string>>|string', $nested['a']);
		if (is_array($nested['a'])) {
			assertType('__recursive<array<string, __recursion|string>>', $nested['a']);
			assertType('__recursive<array<string, __recursion|string>>|string', $nested['a']['b']);
		} else {
			assertType('string', $nested['a']);
		}

		foreach ($nested as $key => $value) {
			assertType('string', $key);
			assertType('__recursive<array<string, __recursion|string>>|string', $value);
		}
	}

	/**
	 * @param __recursive<array<string, string|__recursion>>&non-empty-array $nonEmpty
	 */
	public function nonEmpty(array $nonEmpty): void
	{
		assertType('__recursive<array<string, __recursion|string>>&non-empty-array', $nonEmpty);
	}

	/**
	 * @param __recursive<array{value: int, children: list<__recursion>}> $tree
	 */
	public function shape(array $tree): void
	{
		assertType('int', $tree['value']);
		assertType('list<__recursive<array{value: int, children: list<__recursion>}>>', $tree['children']);
		assertType('int', $tree['children'][0]['children'][0]['value']);
	}

	/**
	 * @param __recursive<array{top: int, rest: array{}|__recursion}> $stack
	 */
	public function shapeNextToItself(array $stack): void
	{
		assertType('__recursive<array{top: int, rest: array{}|__recursion}>', $stack);
		assertType('array{}|__recursive<array{top: int, rest: array{}|__recursion}>', $stack['rest']);
		assertType('int', $stack['rest']['top'] ?? 0);
	}

	/**
	 * @param __recursive<array{0|__recursion}>|__recursive<array{0|__recursion}>|int $twice
	 * @param __recursive<array{0|__recursion}>|array{0}|int $holdsShape
	 * @param __recursive<array{0|__recursion}>|array{1} $holdsNot
	 */
	public function union($twice, $holdsShape, array $holdsNot): void
	{
		assertType('__recursive<array{0|__recursion}>|int', $twice);
		assertType('__recursive<array{0|__recursion}>|int', $holdsShape);
		assertType('__recursive<array{0|__recursion}>|array{1}', $holdsNot);
	}

	/**
	 * @param __recursive<array<int|__recursive<array<string, string|__recursion>>|__recursion>> $twoBinders
	 */
	public function nestedBinders(array $twoBinders): void
	{
		// the inner __recursion refers to the inner __recursive<…>, the outer one to the outer
		assertType('__recursive<array<__recursion|__recursive<array<string, __recursion|string>>|int>>|__recursive<array<string, __recursion|string>>|int', $twoBinders[0]);
		if (is_array($twoBinders[0]) && is_string($twoBinders[0]['a'] ?? null)) {
			assertType('string', $twoBinders[0]['a']);
		}
	}

}

/**
 * @template T
 * @param __recursive<array<T|__recursion>> $nested
 * @return T
 */
function leaf(array $nested)
{
	throw new \Exception();
}

function (): void {
	assertType('1|2|3', leaf([1, [2, [3]]]));
	assertType("1.5|'a'|'b'", leaf(['a', ['b', [1.5]]]));
	assertType('1', leaf([1]));
	assertType('*NEVER*', leaf([]));
};

/**
 * @param __recursive<array<int|__recursion>> $ints
 * @param __recursive<array<string, int|__recursion>> $stringKeys
 * @param __recursive<array<'a'|__recursion>> $as
 */
function leafOfRecursive(array $ints, array $stringKeys, array $as): void
{
	// the references take the nested arrays, the template only the leaves
	assertType('int', leaf($ints));
	assertType('int', leaf($stringKeys));
	assertType("1|'a'", leaf([1, $as]));
}
