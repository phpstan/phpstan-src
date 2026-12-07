<?php declare(strict_types = 1);

namespace ResultCacheE2EMemberTags;

function readBaz(Foo $foo): Base
{
	return $foo->baz;
}
