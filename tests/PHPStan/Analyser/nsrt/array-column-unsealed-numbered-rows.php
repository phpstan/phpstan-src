<?php

namespace ArrayColumnUnsealedNumberedRows;

use function PHPStan\Testing\assertType;

/**
 * @param array{x: array{v: 1}, ...<string, array{v: 3}>} $row
 * @param array{x: array{v: 1}, y?: array{v: 2}, ...<string, array{v: 3}>} $rows
 * @param array{x: array{v: 1}, ...<string, array{w: 3}>} $tailWithoutColumn
 * @param array{x: array{id: 'a', v: 1}, ...<string, array{v: 3}>} $tailWithoutIndex
 * @param list{array{v: 1}, ...<array{v: 3}>} $list
 */
function doFoo(array $row, array $rows, array $tailWithoutColumn, array $tailWithoutIndex, array $list): void
{
	// the rows are numbered by their positions, whatever their keys are
	assertType('array{1, ...<3>}', array_column($row, 'v'));
	assertType('array{1, ...<3>}', array_column($row, 'v', 'nope'));
	assertType('true', array_is_list(array_column($row, 'v')));
	assertType('list{0: 1|2|3, 1?: 1|2|3, ...<3>}', array_column($rows, 'v'));
	assertType('array{a: 1, ...<int<0, max>, 3>}', array_column($tailWithoutIndex, 'v', 'id'));

	assertType('array{1}', array_column($tailWithoutColumn, 'v'));
	assertType('array{1, ...<3>}', array_column($list, 'v'));
}
