<?php // lint >= 8.4

namespace BodiesOutsideOfAnalysis;

use function PHPStan\dumpType;

class UsesTrait
{

	use OutsideTrait;

}

function hooks(Hooked $hooked, HookedConstructor $constructor, UsesTrait $usesTrait): void
{
	$hooked->readInAnonymousClass = 1;
	$hooked->readInNestedFunction = 1;
	$hooked->backed = 1;
	$hooked->virtual = 1;
	$constructor->promoted = 1;
	$usesTrait->inTrait = 1;
	echo $usesTrait->inTrait;
}

function calls(UsesTrait $usesTrait, HookedConstructor $constructor): void
{
	notVariadic(1, 2);
	variadic(1, 2);
	variadicInClosure(1, 2);
	byVersion(1);
	$usesTrait->many(1, 2);
	dumpType($usesTrait->setValue(1));
	dumpType($constructor->getName());
	dumpType(generator());
	dumpType(byVersion(1));
}

function invalid(WithInvalidName $a): void
{
	$a->doFoo();
}
