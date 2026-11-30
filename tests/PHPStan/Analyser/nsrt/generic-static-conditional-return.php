<?php // lint >= 8.0

declare(strict_types = 1);

namespace GenericStaticConditionalReturn;

use function PHPStan\Testing\assertType;

class Promise
{

}

class Result
{

}

/**
 * @template TConcurrent of bool
 */
abstract class Base
{

	/** @return static<false> */
	public function sync(): static
	{
		throw new \Exception();
	}

	/** @return (TConcurrent is true ? Promise : Result) */
	public function inherited(): Promise|Result
	{
		throw new \Exception();
	}

}

/**
 * @template TConcurrent of bool
 * @extends Base<TConcurrent>
 */
class Child extends Base
{

	/** @return (TConcurrent is true ? Promise : Result) */
	public function own(): Promise|Result
	{
		throw new \Exception();
	}

	/** @return (TConcurrent is true ? 'promise' : 'result') */
	public function withoutObjects(): string
	{
		throw new \Exception();
	}

}

/**
 * @param Child<true> $concurrent
 * @param Child<false> $sync
 */
function test(Child $concurrent, Child $sync): void
{
	assertType('GenericStaticConditionalReturn\Promise', $concurrent->own());
	assertType('GenericStaticConditionalReturn\Result', $sync->own());

	// static<false> is the same Child<false> as the declared one
	assertType('GenericStaticConditionalReturn\Child<false>', $concurrent->sync());
	assertType('GenericStaticConditionalReturn\Result', $concurrent->sync()->own());
	assertType('GenericStaticConditionalReturn\Result', $concurrent->sync()->inherited());
	assertType('\'result\'', $concurrent->sync()->withoutObjects());
}
