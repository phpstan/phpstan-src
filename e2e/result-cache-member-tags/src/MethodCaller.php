<?php declare(strict_types = 1);

namespace ResultCacheE2EMemberTags;

function callMake(Foo $foo): Base
{
	return $foo->make();
}
