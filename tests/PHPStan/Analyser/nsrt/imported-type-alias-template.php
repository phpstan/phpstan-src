<?php

namespace ImportedTypeAliasTemplateNsrt;

use function PHPStan\Testing\assertType;

/**
 * @template T of object
 * @phpstan-type TList list<T>
 * @phpstan-type TNested array{items: TList}
 */
class Coll
{

	/** @param TList $l */
	public function own($l): void
	{
		assertType('list<T of object (class ImportedTypeAliasTemplateNsrt\Coll, argument)>', $l);
	}

}

/**
 * @phpstan-import-type TList from Coll
 * @phpstan-import-type TNested from Coll
 */
class Importer
{

	/**
	 * @param TList $l
	 * @param TNested $n
	 */
	public function a($l, $n): void
	{
		assertType('list<object>', $l);
		assertType('array{items: list<object>}', $n);
	}

}

/**
 * @template T of int
 * @phpstan-import-type TList from Coll
 */
class SameNameTemplate
{

	/** @param TList $l */
	public function a($l): void
	{
		assertType('list<object>', $l);
	}

}
