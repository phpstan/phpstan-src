<?php declare(strict_types=1);

/*
 * instructions: 26.33M
 * cycles: 41.87M
 * memory: 250.3KiB
 */

namespace Bug4300;

class Widget
{

	public function getDefault(): int
	{
		$column1 = [];
		$column2 = [];

		$column = count($column1) > count($column2) ? 2 : 1;

		return $column;
	}

}
