<?php // lint >= 8.0

namespace FunctionImplicitNullable;

use stdClass;

function doFoo(
	$a = null,
	int $b = 1,
	int $c = null,
	mixed $d = null,
	int|string $e = null,
	int|string|null $f = null,
	stdClass $g = null,
	stdClass|int $i = null,
	?stdClass $h = null,
): void
{
}

function doBar(
	false $flag = null,
	true $true = null,
	bool $bool = null,
): void
{
}
