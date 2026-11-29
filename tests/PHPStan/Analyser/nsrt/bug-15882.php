<?php declare(strict_types = 1);

namespace Bug15882;

use function PHPStan\Testing\assertType;

/**
 * @param mixed $all
 * @return list<mixed>
 */
function packages($all): array
{
	return array_reduce($all, function ($found, $item) {
		if (isset($item['p'])) {
			$found[] = $item['p'];
		}
		assertType('list<mixed~null>', $found);

		return $found;
	}, []);
}
