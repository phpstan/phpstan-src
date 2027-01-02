<?php declare(strict_types = 1);

namespace FinallyInvalidation;

use function PHPStan\Testing\assertNativeType;
use function PHPStan\Testing\assertType;

final class Foo
{

	public ?int $p = null;

	/** @phpstan-impure */
	public function reset(): void
	{
		$this->p = null;
	}

}

function impureCall(Foo $foo): void
{
	if ($foo->p === null) {
		return;
	}
	try {
		echo 'x';
	} finally {
		assertType('int', $foo->p);
		$foo->reset();
	}
	assertType('int|null', $foo->p);
	assertNativeType('int|null', $foo->p);
}

function untouched(Foo $foo, Foo $other): void
{
	if ($foo->p === null) {
		return;
	}
	try {
		echo 'x';
	} finally {
		$other = new Foo();
	}
	assertType('int', $foo->p);
}

function reassigned(Foo $foo, Foo $other): void
{
	if ($foo->p === null) {
		return;
	}
	try {
		echo 'x';
	} finally {
		$foo = $other;
	}
	assertType('int|null', $foo->p);
}

/** @param array<string, int> $list */
function reassignedOffset(array $list, string $key): void
{
	if (!isset($list[$key])) {
		return;
	}
	try {
		echo 'x';
	} finally {
		$key = 'other';
	}
	assertType('bool', isset($list[$key]));
}

function breakInTry(Foo $foo): void
{
	if ($foo->p === null) {
		return;
	}
	while (true) {
		try {
			break;
		} finally {
			$foo->reset();
		}
	}
	assertType('int|null', $foo->p);
}

function breakInTryUntouched(Foo $foo): void
{
	if ($foo->p === null) {
		return;
	}
	while (true) {
		try {
			break;
		} finally {
			echo 'x';
		}
	}
	assertType('int', $foo->p);
}
