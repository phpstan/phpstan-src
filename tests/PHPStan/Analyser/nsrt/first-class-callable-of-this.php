<?php // lint >= 8.1

declare(strict_types = 1);

namespace FirstClassCallableOfThis;

use function PHPStan\Testing\assertType;

class ParentClass
{

	public ?int $property = null;

	/** @phpstan-impure */
	public function change(): int
	{
		$this->property = 5;

		return 1;
	}

	/** @phpstan-assert !null $this->property */
	public function check(): void
	{
		if ($this->property === null) {
			throw new \Exception();
		}
	}

	/** @phpstan-pure */
	public function pure(): int
	{
		return 1;
	}

	/** @phpstan-impure */
	public static function staticChange(): int
	{
		return 1;
	}

}

class Unrelated
{

	/** @phpstan-impure */
	public function change(): int
	{
		return 1;
	}

}

class Foo extends ParentClass
{

	public function impureMethod(): void
	{
		$this->property = null;
		$f = $this->change(...);
		assertType('null', $this->property);
		$f();
		assertType('int|null', $this->property);
	}

	public function impureParentMethod(): void
	{
		$this->property = null;
		$f = parent::change(...);
		$f();
		assertType('int|null', $this->property);
	}

	public function impureSelfMethod(): void
	{
		$this->property = null;
		$f = self::change(...);
		$f();
		assertType('int|null', $this->property);
	}

	public function insideClosure(): void
	{
		$f = $this->change(...);
		$g = function () use ($f): void {
			$this->property = null;
			$f();
			assertType('int|null', $this->property);
		};
		$g();
	}

	public function insideClosureBoundToAnotherObject(ParentClass $object): void
	{
		$f = $this->change(...);
		\Closure::bind(function () use ($f): void {
			$this->property = null;
			$f();
			assertType('null', $this->property);
		}, $object, ParentClass::class)();
	}

	public function assertingMethod(): void
	{
		$f = $this->check(...);
		assertType('int|null', $this->property);
		$f();
		assertType('int', $this->property);
	}

	public function pureMethod(): void
	{
		$this->property = null;
		$f = $this->pure(...);
		$r = $f();
		assertType('null', $this->property);
	}

	public function impureStaticMethod(): void
	{
		$this->property = null;
		$f = self::staticChange(...);
		$f();
		assertType('null', $this->property);
	}

	public function methodOfAnotherObject(ParentClass $object): void
	{
		$this->property = null;
		$f = $object->change(...);
		$f();
		assertType('null', $this->property);
	}

	public function methodOfThisOrAnotherObject(ParentClass $object, bool $b): void
	{
		$this->property = null;
		($b ? $this : $object)->change();
		assertType('null', $this->property);
		$f = ($b ? $this : $object)->change(...);
		$f();
		assertType('null', $this->property);
	}

	public function methodOfThisOrUnrelatedObject(Unrelated $object, bool $b): void
	{
		$this->property = null;
		($b ? $this : $object)->change();
		assertType('null', $this->property);
		$f = ($b ? $this : $object)->change(...);
		$f();
		assertType('null', $this->property);
	}

	public function insideStaticClosure(): void
	{
		$f = $this->change(...);
		$g = static function () use ($f): void {
			assertType('int', $f());
		};
		$g();
	}

}
