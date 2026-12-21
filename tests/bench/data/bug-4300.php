<?php declare(strict_types=1);

/*
 * instructions: 25.75M
 * cycles: 41.17M
 * memory: 185.8KiB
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
