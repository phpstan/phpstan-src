<?php // lint >= 8.0

namespace FixMethodNameCase;

class Foo
{

	public function fooBar(): self
	{
		$this->foobar();
		$this->fooBar();
		$this?->FOOBAR();

		return $this
			->foobar()
			->FooBar();
	}

}

class MagicCall
{

	private function secret(): void
	{
	}

	public function __call(string $name, array $args)
	{
	}

}

trait FooTrait
{

	public function doFoo(): void
	{
		$this->inusingclass();
	}

}

class UsesTrait
{

	use FooTrait;

	public function inUsingClass(): void
	{
	}

}

class AlsoUsesTrait
{

	use FooTrait;

	public function InUsingClass(): void
	{
	}

}

function (Foo $foo, MagicCall $magicCall): void {
	$foo->{'foobar'}();
	$magicCall->SECRET();
};
