<?php // lint >= 8.0

declare(strict_types = 1);

namespace UnusedPrivatePropertyInTraitInvalidPromoted;

trait PromotesOutsideOfConstructor
{

	private int $unused; // error

	public function foo(private int $notProperty): void
	{
	}

}

class UsesPromotesOutsideOfConstructor
{

	use PromotesOutsideOfConstructor;

}
