<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug10068;

class Foo
{
	/** @param array<string, bool> $spy */
	public function __construct(private array &$spy)
	{
	}

	public function doSomething(): void
	{
		$this->spy['doSomething'] = true;
	}
}

class Bar
{
	/** @param array<string, bool> $spy */
	public function __construct(private array $spy)
	{
	}

	public function doSomething(): void
	{
		$this->spy['doSomething'] = true;
	}
}

function (): void {
	$spy = [];
	$foo = new Foo($spy);
	$foo->doSomething();
	print_r($spy);
};
