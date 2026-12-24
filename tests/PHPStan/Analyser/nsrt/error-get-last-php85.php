<?php // lint >= 8.5

namespace ErrorGetLastPhp85;

use function PHPStan\Testing\assertType;

function test(): void
{
	assertType("array{type: int, message: string, file: string, line: int, trace?: list<array{function: string, line?: int, file?: string, class?: class-string, type?: '->'|'::', args?: array<__recursive<array<__recursion>|bool|float|int|object|resource|string|null>>, object?: object}>}|null", error_get_last());
}
