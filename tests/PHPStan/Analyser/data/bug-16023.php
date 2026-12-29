<?php

namespace Bug16023;

use function PHPStan\Testing\assertNativeType;
use function PHPStan\Testing\assertType;

function literalMatch(): void
{
	$subject = 123;
	assertType("'a'", match ($subject) {
		123 => 'a',
		default => 'b',
	});
}

/** @param 123|456 $subject */
function reachableDefault(int $subject): void
{
	assertType("'a'|'b'", match ($subject) {
		123 => 'a',
		default => 'b',
	});
}

/** @param 123 $subject */
function nativeDefaultRemainsReachable(int $subject): void
{
	assertNativeType("'a'|'b'", match ($subject) {
		123 => 'a',
		default => 'b',
	});
}

function defaultBeforeMatchingCase(): void
{
	$subject = 123;
	assertType("'a'", match ($subject) {
		default => 'b',
		123 => 'a',
	});
}

function defaultOnly(int $subject): void
{
	assertType("'fallback'", match ($subject) {
		default => 'fallback',
	});
}
