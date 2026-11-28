<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug11587Invariant;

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
 *
 * @param InvariantDataType<TOut> $invariant
 * @param Closure(TIn): TOut $a
 * @param Closure(TIn): TOut $b
 * @return TOut
 *
 */
function randomCall(InvariantDataType $invariant, Closure $a, Closure $b): mixed
{
	// Here I can accidentally mutate $invariant->value with $a or $b output.
	throw new \RuntimeException('never');
}

\PHPStan\dumpType(randomCall(
	new InvariantDataType(value: 42), // Error. Good!
	fn (int $a) => 100,
    fn (int $a) => 'String',
));

// No error. Good!
\PHPStan\dumpType(randomCall(
	new InvariantDataType(value: 42),
	fn (int $a) => 100,
    fn (int $a) => 200,
));

