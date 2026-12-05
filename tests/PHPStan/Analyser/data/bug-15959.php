<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug15959;

function bar(array $data): mixed
{
	return $data;
}

function foo(array $items): void
{
	$data = ['a' => 1];
	$modified = null;
	foreach ($items as $item) {
		$data = $modified ?? $data;
		$modified = bar($data);
	}
}
