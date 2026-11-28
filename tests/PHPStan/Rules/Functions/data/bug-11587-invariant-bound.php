<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug11587InvariantBound;

use Closure;

/**
 * @template T
 */
final class InvariantDataType
{
	/**
	 * @param T $value
	 */
	public function __construct(
		public mixed $value,
	) {}
}

/**
 * @template TIn
 * @template TOut
 * @template TInvariantData of InvariantDataType<TOut>
 *
 * @param TInvariantData $invariant
 * @param Closure(TIn): TOut $a
 * @param Closure(TIn): TOut $b
 * @return TOut
 *
 */
function randomCall(InvariantDataType $invariant, Closure $a, Closure $b): mixed
{
	// Here I can accidentally mutate $invariant->value with $a or $b output.
	// AND BROKE VARIANCE OF InvariantDataType
	// Currently, it is InvariantDataType<int> at both runtime and compile time.
	// However, it can become InvariantDataType<string> at runtime while remaining InvariantDataType<int> at compile time."
	throw new \RuntimeException('never');
}

\PHPStan\dumpType(randomCall(
	new InvariantDataType(value: 42), // Not good.
	fn (int $a) => 100,
    fn (int $a) => 'String',
));

