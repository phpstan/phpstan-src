<?php

namespace ArrayShapeMaybeList;

use function PHPStan\Testing\assertType;

class Foo
{

	public function eitherKeyOrder(bool $b): void
	{
		$same = $b ? [1 => 'a', 0 => 'b'] : [0 => 'b', 1 => 'a'];
		if (array_is_list($same)) {
			echo 'list';
		}
		assertType('bool', $b);
	}

	public function eitherKeyOrderOfThree(bool $b): void
	{
		$same = $b ? ['a', 'b', 'c'] : [2 => 'c', 0 => 'a', 1 => 'b'];
		if (array_is_list($same)) {
			assertType('true', $b);
		}
		assertType('bool', $b);
	}

	public function appendedOrAssigned(bool $b): void
	{
		$array = [];
		if ($b) {
			$array[1] = 'b';
			$array[0] = 'a';
		} else {
			$array[] = 'a';
			$array[] = 'b';
		}
		if (array_is_list($array)) {
			echo 'list';
		}
		assertType('bool', $b);
	}

	/**
	 * @param array{int, ...<int<0, max>, int>} $array
	 * @param list{int, ...<int>} $list
	 */
	public function unsealed(array $array, array $list): void
	{
		assertType('bool', array_is_list($array));
		assertType('true', array_is_list($list));
	}

}
