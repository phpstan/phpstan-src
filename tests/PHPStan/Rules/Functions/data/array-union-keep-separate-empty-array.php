<?php declare(strict_types = 1);

namespace ArrayUnionKeepSeparateEmptyArrayRule;

/** @param list<string>|array{text: string} $data */
function consume(array $data): void
{
}

/** @param list<string>|array{text: string}|null $param */
function coalesce(?array $param): void
{
	consume($param ?? []);
}

/** @param list<string>|array{text: string}|null $param */
function ternary(?array $param): void
{
	consume($param === null ? [] : $param);
}

/** @param list<string>|array{text: string}|null $param */
function ifAssign(?array $param): void
{
	if ($param === null) {
		$param = [];
	}

	consume($param);
}
