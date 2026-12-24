<?php declare(strict_types = 1);

namespace PHPStan\Benchmark;

use LogicException;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\TrinaryLogic;
use Tally\Attribute\Before;
use Tally\Attribute\Expected;
use Tally\ScratchDirectory;

final class PhpMethodReflectionBench
{

	private ?ExtendedMethodReflection $method = null;

	private ?ExtendedMethodReflection $objectMethod = null;

	public function __construct(private ScratchDirectory $scratch)
	{
	}

	#[Before]
	public function boot(): void
	{
		$reflectionProvider = BenchContainer::create($this->scratch)->getByType(ReflectionProvider::class);
		BenchFixtures::declare($this->scratch, <<<'PHP'
			namespace PhpMethodReflectionBench;

			class Member
			{

				public function doubleValues(): void
				{
				}

				public function findDate(): \DateTimeImmutable
				{
				}

				public function findValues(): \ArrayObject
				{
				}

			}
			PHP);
		$this->method = $reflectionProvider->getClass('PhpMethodReflectionBench\Member')->getNativeMethod('doubleValues');
		$this->method->getName();

		$reflectionProvider->getClass('PhpMethodReflectionBench\Member')->getNativeMethod('findDate')->hasSideEffects();
		$this->objectMethod = $reflectionProvider->getClass('PhpMethodReflectionBench\Member')->getNativeMethod('findValues');
		$this->objectMethod->getVariants();
	}

	/**
	 * A method returning an object of another class: the class is not loaded to find out it is not $this.
	 */
	#[Expected(instructions: '3.211K', cycles: '24.92K', memory: '40B')]
	public function benchHasSideEffects(): TrinaryLogic
	{
		if ($this->objectMethod === null) {
			throw new LogicException('boot() did not run.');
		}

		return $this->objectMethod->hasSideEffects();
	}

	#[Expected(instructions: '679', cycles: '5.619K', memory: '0B')]
	public function benchGetNameAgain(): string
	{
		if ($this->method === null) {
			throw new LogicException('boot() did not run.');
		}

		return $this->method->getName();
	}

}
