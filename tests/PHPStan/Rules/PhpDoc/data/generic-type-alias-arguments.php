<?php declare(strict_types = 1);

namespace GenericTypeAliasArguments;

/**
 * @phpstan-type Single<T> array{value: T}
 * @phpstan-type KeyVal<TKey of array-key, TValue> array{key: TKey, value: TValue}
 * @phpstan-type Numbers<N of int|float> list<N>
 * @phpstan-type PairWithDefault<A, B = A> array{A, B}
 * @phpstan-type Bounded<A of int|string, B of A> array{A, B}
 * @phpstan-type AllDefaults<A = int, B = A> array{A, B}
 */
class Foo
{

	/**
	 * @param Single<int, string> $tooMany
	 * @param KeyVal<string> $tooFew
	 * @param Numbers<string> $outsideBound
	 * @param Bounded<int, string> $outsideDependentBound
	 * @param Single<int> $ok
	 * @param KeyVal<string, int> $okKeyVal
	 * @param Numbers<int> $okNumbers
	 * @param PairWithDefault<int> $okDefault
	 * @param PairWithDefault<int, string> $okBoth
	 * @param Bounded<int|string, int> $okDependentBound
	 * @param Single $bare
	 * @param PairWithDefault $bareWithRequired
	 * @param AllDefaults $okBareAllDefaults
	 */
	public function doFoo(array $tooMany, array $tooFew, array $outsideBound, array $outsideDependentBound, array $ok, array $okKeyVal, array $okNumbers, array $okDefault, array $okBoth, array $okDependentBound, array $bare, array $bareWithRequired, array $okBareAllDefaults): void
	{
	}

	/**
	 * @template T
	 * @template N of int
	 * @param Numbers<T> $templateOutsideBound
	 * @param Numbers<N> $templateWithinBound
	 */
	public function doBar(array $templateOutsideBound, array $templateWithinBound): void
	{
	}

	/**
	 * @return Single<int, string>
	 */
	public function doBaz(): array
	{
		return ['value' => 1];
	}

}

/**
 * @template T of int|string
 * @phpstan-type WithClassBound<U of T> array{T, U}
 */
class ClassTemplateInBound
{

	/**
	 * @param WithClassBound<1> $notAT
	 * @param WithClassBound<T> $ok
	 */
	public function doFoo(array $notAT, array $ok): void
	{
	}

}
