<?php // lint >= 8.0

namespace Bug14927;

class Handler
{

	/** @var null|(callable(int, int): string) */
	public null|array|object|string $callable1 = null;

}

/** @param array{class-string|object, string}|object|string $listener */
function listen(array|object|string $listener): void
{
}

function register(callable $callback): void
{
	listen($callback);
}
