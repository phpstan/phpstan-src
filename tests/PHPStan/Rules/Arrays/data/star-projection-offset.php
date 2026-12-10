<?php declare(strict_types = 1);

namespace StarProjectionOffset;

/**
 * @param \ArrayAccess<*, *> $x
 * @param array<mixed>|\ArrayAccess<*, *> $y
 * @param \ArrayAccess<int, *> $z
 */
function read(\ArrayAccess $x, $y, \ArrayAccess $z): void
{
	var_dump($x['k']);
	var_dump($y['k']);
	var_dump($z['k']);
	var_dump($z[1]);
}
