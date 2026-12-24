<?php // lint >= 8.0

namespace Bug16090Variables;

class Foo
{

	public ?Foo $foo = null;

	public function bar(): ?self
	{
		return $this;
	}

}

function methodCoalesce(): void
{
	if (rand(0, 1)) {
		$a = rand(0, 1) ? new Foo() : null;
	}

	echo $a?->bar() ?? 0; // no warn, PHP does not warn for a variable the method is called on
}

function propertyOnMethodCoalesce(): void
{
	if (rand(0, 1)) {
		$b = rand(0, 1) ? new Foo() : null;
	}

	echo $b?->bar()?->foo ?? 0; // no warn
}

function methodOnPropertyCoalesce(): void
{
	if (rand(0, 1)) {
		$c = rand(0, 1) ? new Foo() : null;
	}

	echo $c?->foo?->bar() ?? 0; // warn: Undefined variable $c
}

function methodOnMethodCoalesce(): void
{
	if (rand(0, 1)) {
		$d = rand(0, 1) ? new Foo() : null;
	}

	echo $d?->bar()?->bar() ?? 0; // warn: Undefined variable $d
}
