<?php declare(strict_types = 1);

namespace GenericGlobalTypeAliasArguments;

// the global aliases are in tests/PHPStan/Rules/PhpDoc/generic-global-type-aliases.neon

class Foo
{

	/**
	 * @param GlobalSingle<int> $fine
	 * @param GlobalSingle<int, string> $tooMany
	 * @param GlobalSingle $bare
	 * @param GlobalNumbers<string> $outsideBound
	 * @param GlobalGrowing<int> $growing
	 */
	public function doFoo($fine, $tooMany, $bare, $outsideBound, $growing): void
	{
	}

	/**
	 * @template T of string
	 * @param GlobalNumbers<T> $templateOutsideBound
	 */
	public function doBar($templateOutsideBound): void
	{
	}

}
