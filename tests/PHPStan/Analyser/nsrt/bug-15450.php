<?php // lint >= 8.1

namespace Bug15450;

use function PHPStan\Testing\assertType;

class Foo
{

	/**
	 * @param array<string, mixed> $strings
	 * @param array<int<1, max>, int> $positive
	 * @param non-empty-array<string, int> $nonEmpty
	 * @param array<string, string>|list<int> $union
	 */
	public function arrayIsList(array $strings, array $positive, array $nonEmpty, array $union): void
	{
		assertType('bool', array_is_list($strings));
		assertType('false', array_is_list($nonEmpty));

		if (array_is_list($strings)) {
			assertType('array{}', $strings);
		} else {
			assertType('non-empty-array<string, mixed>', $strings);
		}

		if (array_is_list($positive)) {
			assertType('array{}', $positive);
		}

		if (array_is_list($nonEmpty)) {
			assertType('*NEVER*', $nonEmpty);
		}

		if (array_is_list($union)) {
			assertType('list<int>', $union);
		}
	}

	/**
	 * @param list<string> $list
	 * @param non-empty-list<string> $nonEmptyList
	 */
	public function arrayKeyExists(array $list, array $nonEmptyList): void
	{
		if (!array_key_exists(0, $list)) {
			assertType('array{}', $list);
		} else {
			assertType('non-empty-list<string>&hasOffset(0)', $list);
		}

		if (!array_key_exists(1, $list)) {
			assertType('list<string>', $list);
		}

		if (array_key_exists(0, $nonEmptyList)) {
			return;
		}

		assertType('*NEVER*', $nonEmptyList);
	}

}
