<?php
// PHP cannot run this file: the mutual trait use is a fatal error ("Trait not found"). It only checks PHPStan does not loop on the cycle.
namespace CoverageGapTraitUseCycle;

use function PHPStan\Testing\assertType;

trait TraitTwo
{
	use TraitOne;

	public function onTraitTwo(): string
	{
		return 'two';
	}
}

trait TraitOne
{
	use TraitTwo;

	public function onTraitOne(): int
	{
		return 1;
	}
}

class One
{
	use TraitOne;
}

function f(One $one): void
{
	assertType('int', $one->onTraitOne());
}
