<?php declare(strict_types = 1);

namespace PureUnlessStubParameterNames;

function apply(callable $callback): int
{
	return $callback();
}

function replace(string $subject, int &$count = 0): string
{
	$count = 1;

	return $subject;
}

class Mapper
{

	public function map(callable $callback): int
	{
		return $callback();
	}

}

/** @phpstan-pure */
function pureCalls(Mapper $mapper): string
{
	apply(static fn (): int => 1);
	$mapper->map(static fn (): int => 1);

	return replace('a');
}

/** @phpstan-pure */
function impureCalls(Mapper $mapper): string
{
	$cb = static function (): int {
		echo 'a';

		return 1;
	};
	$count = 0;

	apply($cb);
	$mapper->map($cb);

	return replace('a', $count);
}
