<?php // lint >= 8.0

namespace CallableTemplateCircularBoundSites;

/**
 * @method void m(callable<A of B, B of A>(A): B $cb)
 * @method \Closure<T of T>(T): T n()
 * @property callable<A of B, B of A>(A): B $prop
 */
class Host
{

	/** @var callable<T = U, U = T>(T): U */
	public const C = 'strlen';

	public function __construct(
		/** @var callable<A of B, B of A>(A): B */
		public $promoted,
	)
	{
	}

	public function inline(): void
	{
		/** @var \Closure<A of B, B of A>(A): B $v */
		$v = static fn ($x) => $x;

		/** @var callable<T>(T): T $fine */
		$fine = static fn ($x) => $x;
	}

}
