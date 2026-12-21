<?php declare(strict_types = 1);

namespace DebugBacktraceRule;

/** @param scalar|resource|null $value */
function logValue($value): void
{
}

function logBacktrace(): void
{
	foreach (debug_backtrace() as $frame) {
		foreach ($frame['args'] ?? [] as $arg) {
			if (is_array($arg) || is_object($arg)) {
				continue;
			}

			logValue($arg);
		}
	}
}
