<?php

namespace Bug15377Coalesce;

use function PHPStan\Testing\assertType;

function assigned(?string $s): void
{
	$x = array_map(fn ($id) => $id, array_reduce(explode(',', $s ?? ''), fn ($acc, $id) => $id !== '' ? array_merge($acc, [$id]) : $acc, []));
	assertType('list<non-empty-string>', $x);
}

function notAssigned(?string $s): void
{
	assertType('list<non-empty-string>', array_map(fn ($id) => $id, array_reduce(explode(',', $s ?? ''), fn ($acc, $id) => $id !== '' ? array_merge($acc, [$id]) : $acc, [])));
}
