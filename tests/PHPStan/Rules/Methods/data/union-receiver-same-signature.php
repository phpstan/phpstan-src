<?php // lint >= 8.1

declare(strict_types = 1);

namespace UnionReceiverSameSignature;

class Foo
{

	public function foo(int $i): void
	{
	}

}

function correlatedWithMemberWithoutMethod(bool $c): void
{
	$x = null;
	$y = 'none';
	if ($c) {
		$x = new Foo();
		$y = 1;
	}

	$x->foo($y);
}

enum E: int
{

	case A = 1;
	case B = 2;
	case C = 3;

	public function label(int $pad): string
	{
		return str_pad($this->name, $pad);
	}

}

function enumCases(): void
{
	foreach (E::cases() as $e) {
		$e->label(1);
		$e->label('1');
	}
}
