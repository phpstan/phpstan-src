<?php // lint >= 8.0

namespace DebugBacktraceNamed;

use function PHPStan\Testing\assertType;

function trace(...$args): void
{
	assertType('__recursive<array<__recursion>|bool|float|int|object|resource|string|null>', debug_backtrace()[0]['args']['x'] ?? null);
	assertType('__recursive<array<__recursion>|bool|float|int|object|resource|string|null>', (new \Exception())->getTrace()[0]['args']['x'] ?? null);
}

trace(1, x: 2);
