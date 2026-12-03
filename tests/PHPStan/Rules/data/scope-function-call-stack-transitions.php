<?php // lint >= 8.0

namespace ScopeFunctionCallStackTransitions;

class Foo
{

	public ?Foo $p = null;

	public ?Foo $x = null;

	public function m(): ?Foo
	{
		return null;
	}

}

function foo(callable $cb): void
{
}

function bar(callable $cb): ?Foo
{
	return null;
}

function arrowFunctions(Foo $o, ?Foo $a): void
{
	foo(fn () => $o->m());
	foo(fn () => $o->m() ?? null);
	foo(fn () => $o->p ?? null);
	foo(fn () => $o->m()->x ?? null);
	foo(fn () => $a ?? $o->m());
	foo(fn () => isset($o->p) ? $o->m() : null);
	foo(fn () => empty($o->p));
	foo(fn () => trim(bar(fn () => $o->m() ?? null)));
}

function closures(Foo $o, bool $x): void
{
	foo(function () use ($o) {
		return $o->m();
	});
	foo(function () use ($o) {
		return $o->m() ?? null;
	});
	foo(function () use ($o) {
		$a = 1;
		return $o->m();
	});
	foo(function () use ($o, $x) {
		if ($x) {
			$a = 1;
		}
		return $o->m();
	});
	foo(function () use ($o) {
		try {
			$a = 1;
		} finally {
			$a = 2;
		}
		return $o->m();
	});
	foo(function () use ($o) {
		foreach ([1, 2] as $i) {
			$o->m();
		}
		return $o->m();
	});
	trim(foo(function () use ($o) {
		return $o->m() ?? null;
	}));
}

function outsideAnyCall(Foo $o, ?Foo $a): void
{
	$o->m() ?? null;
	$a = $o->m();
	$o->p ?? null;
	$o->m();
	$x = isset($o->p) ? $o->m() : null;
}
