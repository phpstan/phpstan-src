<?php declare(strict_types = 1);

namespace DebugBacktrace;

use function PHPStan\Testing\assertType;

foreach (debug_backtrace() as $frame) {
	foreach ($frame['args'] ?? [] as $arg) {
		assertType('__recursive<array<__recursion>|bool|float|int|object|resource|string|null>', $arg);

		if (!is_array($arg)) {
			continue;
		}

		foreach ($arg as $nestedArg) {
			assertType('__recursive<array<__recursion>|bool|float|int|object|resource|string|null>', $nestedArg);
		}
	}
}
