<?php // lint >= 8.4
namespace CoverageGapB1UnionPropertyHookAsserts;

use function PHPStan\Testing\assertType;

final class A
{
	public ?string $name = null;

	public bool $named {
		/** @phpstan-assert-if-true !null $this->name */
		get => $this->name !== null;
	}
}

final class B
{
	public ?string $name = null;

	public bool $named {
		/** @phpstan-assert-if-true !null $this->name */
		get => $this->name !== null;
	}
}

final class C
{
	public ?string $name = null;

	public bool $named = true;
}

function both(A|B $x): void
{
	if ($x->named) {
		assertType('string', $x->name);
	} else {
		assertType('null', $x->name);
	}
}

function single(A $x): void
{
	if (!$x->named) {
		assertType('null', $x->name);
	}
}

function oneHooked(A|C $x): void
{
	if ($x->named) {
		assertType('string|null', $x->name);
	}
}
