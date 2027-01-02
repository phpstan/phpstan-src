<?php // lint >= 8.0

declare(strict_types = 1);

namespace UnusedPrivateMethodInTraitAdaptations;

trait Inner
{

	private function aliasedInClass(): int
	{
		return 1;
	}

	private function madePublicInClass(): int
	{
		return 2;
	}

	private function aliasedInMiddleTrait(): int
	{
		return 3;
	}

	private function notAdapted(): int // error
	{
		return 4;
	}

}

trait Middle
{

	use Inner {
		aliasedInMiddleTrait as private middleAlias;
	}

}

trait Outer
{

	use Middle;

}

class AdaptsNestedTrait
{

	use Outer {
		aliasedInClass as private alias;
		Outer::madePublicInClass as public;
	}

	public function run(): int
	{
		return $this->alias() + $this->middleAlias();
	}

}

trait FirstWithSameMethod
{

	private function same(): int
	{
		return 1;
	}

}

trait SecondWithSameMethod
{

	private function same(): int
	{
		return 2;
	}

}

class ResolvesConflict
{

	use FirstWithSameMethod, SecondWithSameMethod {
		FirstWithSameMethod::same insteadof SecondWithSameMethod;
		SecondWithSameMethod::same as private secondSame;
	}

	public function run(): int
	{
		return $this->secondSame();
	}

}

trait FirstExcluded
{

	private function excluded(): int
	{
		return 1;
	}

}

trait SecondExcluded
{

	private function excluded(): int
	{
		return 2;
	}

}

trait ResolvesConflictInTrait
{

	use FirstExcluded, SecondExcluded {
		FirstExcluded::excluded insteadof SecondExcluded;
		SecondExcluded::excluded as private secondExcluded;
	}

}

class UsesResolvedConflict
{

	use ResolvesConflictInTrait;

	public function run(): int
	{
		return $this->secondExcluded();
	}

}

trait AbstractMethod
{

	abstract private function dependency(): int;

}

trait ImplementsAbstractMethod
{

	private function dependency(): int // error
	{
		return 1;
	}

}

class UsesAbstractMethod
{

	use AbstractMethod;
	use ImplementsAbstractMethod;

}
