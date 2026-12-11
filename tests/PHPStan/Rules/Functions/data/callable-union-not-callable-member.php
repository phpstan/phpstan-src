<?php declare(strict_types = 1);

namespace CallableUnionNotCallableMember;

/**
 * @param (\Closure(int): void)|(\Closure(string): void)|int $callable
 */
function doFoo($callable): void
{
	$callable(1);
}
