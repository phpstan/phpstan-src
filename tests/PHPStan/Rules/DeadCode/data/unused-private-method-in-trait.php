<?php // lint >= 8.1

declare(strict_types = 1);

namespace UnusedPrivateMethodInTrait;

trait Methods
{

	private function usedByOneClass(): int
	{
		return 1;
	}

	private function usedByNoClass(): int // error
	{
		return 2;
	}

	private static function staticUsedByNoClass(): int // error
	{
		return 3;
	}

	private function callsItself(int $i): int // error
	{
		return $i === 0 ? 0 : $this->callsItself($i - 1);
	}

	private function usedByTrait(): int
	{
		return 4;
	}

	private function usedInCallableArray(): int
	{
		return 5;
	}

	private function usedInFirstClassCallable(): int
	{
		return 6;
	}

	private function alwaysUsed(): int
	{
		return 7;
	}

	private function __construct()
	{
	}

	private function __clone()
	{
	}

	public function publicMethod(): int
	{
		return $this->usedByTrait();
	}

}

class UserOne
{

	use Methods;

	public function run(): int
	{
		return $this->USEDBYONECLASS();
	}

	public function callables(): void
	{
		array_map([$this, 'usedInCallableArray'], []);
		array_map($this->usedInFirstClassCallable(...), []);
	}

}

class UserTwo
{

	use Methods;

}

trait Adapted
{

	private function madePublic(): void
	{
	}

	private function aliased(): void
	{
	}

	private function aliasedTwice(): void
	{
	}

	private function notAdapted(): void // error
	{
	}

	// PHPStan does not analyse a trait method the class overrides, it counts as used
	private function overridden(): void
	{
	}

}

class Adapts
{

	use Adapted {
		madePublic as public;
		aliased as private newName;
		aliasedTwice as private firstName;
		aliasedTwice as private secondName;
	}

	public function run(): void
	{
		$this->newName();
		$this->firstName();
	}

	private function overridden(): void
	{
	}

}

trait CalledDynamically
{

	private function dynamic(): void
	{
	}

}

class CallsDynamically
{

	use CalledDynamically;

	public function run(string $name): void
	{
		$this->$name();
	}

}

trait RequiresMethod
{

	abstract private function required(): int;

	abstract private function requiredButNotCalled(): int;

	public function callsRequired(): int
	{
		return $this->required();
	}

}

class ImplementsRequired
{

	use RequiresMethod;

	private function required(): int
	{
		return 1;
	}

	private function requiredButNotCalled(): int
	{
		return 2;
	}

}

trait InnerMethods
{

	private function innerUnused(): void // error
	{
	}

	private function innerUsed(): void
	{
	}

}

trait OuterMethods
{

	use InnerMethods;

	public function run(): void
	{
		$this->innerUsed();
	}

}

class UsesOuterMethods
{

	use OuterMethods;

}

enum EnumWithMethods
{

	use UsedInEnum;

	public function run(): void
	{
		$this->inEnum();
	}

}

trait UsedInEnum
{

	private function inEnum(): void
	{
	}

	private function notInEnum(): void // error
	{
	}

}
