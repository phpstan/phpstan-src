<?php declare(strict_types = 1);

namespace DebugBacktrace;

use function PHPStan\Testing\assertType;

foreach (debug_backtrace() as $frame) {
	foreach ($frame['args'] ?? [] as $key => $arg) {
		assertType('(int|string)', $key);
		assertType('__recursive<array<__recursion>|bool|float|int|object|resource|string|null>', $arg);

		if (!is_array($arg)) {
			continue;
		}

		foreach ($arg as $nestedArg) {
			assertType('__recursive<array<__recursion>|bool|float|int|object|resource|string|null>', $nestedArg);
		}
	}
}

function exceptionTraces(\Throwable $throwable, \Exception $exception, \Error $error, \LogicException $logicException, \ReflectionGenerator $generator): void
{
	assertType('array<__recursive<array<__recursion>|bool|float|int|object|resource|string|null>>', $throwable->getTrace()[0]['args'] ?? []);
	assertType('array<__recursive<array<__recursion>|bool|float|int|object|resource|string|null>>', $exception->getTrace()[0]['args'] ?? []);
	assertType('array<__recursive<array<__recursion>|bool|float|int|object|resource|string|null>>', $error->getTrace()[0]['args'] ?? []);
	assertType('array<__recursive<array<__recursion>|bool|float|int|object|resource|string|null>>', $logicException->getTrace()[0]['args'] ?? []);
	assertType('array<__recursive<array<__recursion>|bool|float|int|object|resource|string|null>>', $generator->getTrace(0)[0]['args'] ?? []);
}
