<?php declare(strict_types = 1);

namespace ResultCacheE2EMemberTags;

/**
 * @method Bar make()
 * @property Baz $baz
 */
class Foo
{

	/**
	 * @param list<mixed> $args
	 */
	public function __call(string $name, array $args): mixed
	{
		return null;
	}

	public function __get(string $name): mixed
	{
		return null;
	}

}
