<?php declare(strict_types = 1);

namespace CallableVoidUsed;

/**
 * @param callable(): void $callable
 * @param callable(): ($nullable is true ? void : null) $conditional
 * @param callable(): null $null
 */
function doFoo(callable $callable, callable $conditional, callable $null, \Closure $any, bool $nullable): void
{
	$callable();
	$closure = static function (): void {
	};
	$closure();

	var_dump($callable());
	var_dump($closure());
	$a = $closure();
	var_dump($null());
	var_dump($any());

	if ($nullable) {
		var_dump($conditional());
	} else {
		var_dump($conditional());
	}
}
