<?php // lint >= 8.1

namespace ArrayLiteralUnpackedListWithStringKey;

use function array_is_list;
use function PHPStan\Testing\assertType;

class Foo
{

	/**
	 * @param list<string> $list
	 * @param array{a: int} $shape
	 * @param array{a?: int} $optionalShape
	 * @param array{a: int, 0?: int} $mixedShape
	 * @param array{0?: int} $listShape
	 */
	public function doFoo(array $list, array $shape, array $optionalShape, array $mixedShape, array $listShape): void
	{
		assertType("non-empty-array<'k'|int, 1|string>", [...$list, 'k' => 1]);
		assertType("non-empty-array<'k'|int, 1|2|string>", [...$list, 2, 'k' => 1]);
		assertType('bool', array_is_list([...$list, 'k' => 1]));

		assertType("non-empty-array<'a'|int, int|string>&hasOffsetValue('a', int)", [...$list, ...$shape]);
		assertType("non-empty-array<'a'|int, int|string>&hasOffsetValue('a', int)", [...$list, ...$mixedShape]);
		assertType("array<'a'|int, int|string>", [...$list, ...$optionalShape]);
		assertType('bool', array_is_list([...$list, ...$optionalShape]));

		assertType('list<string>', [...$list, ...$list]);
		assertType('non-empty-list<1|string>', [...$list, 1]);
		assertType('list<int|string>', [...$list, ...$listShape]);
	}

}
