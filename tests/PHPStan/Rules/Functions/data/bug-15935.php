<?php declare(strict_types = 1);

namespace Bug15935;

function takesInt(int $i): void {}

/**
 * @param mixed $m
 */
function foo(bool $c, $m, \PDOException $e): void
{
	takesInt($c ? 0 : $e->getCode()); // (int|string) is benevolent, not reported
	takesInt($c ? $m : $e->getCode()); // int|string given
}
