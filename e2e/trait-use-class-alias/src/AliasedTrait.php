<?php declare(strict_types = 1);

namespace TraitUseClassAlias;

trait AliasedTrait
{

	public function foo(): int
	{
		return 'not an int';
	}

}
