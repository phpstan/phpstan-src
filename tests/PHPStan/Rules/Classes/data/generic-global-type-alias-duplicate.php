<?php declare(strict_types = 1);

namespace GenericGlobalTypeAliasDuplicate;

/**
 * @phpstan-type Exported int
 */
class Foo
{

}

/**
 * @phpstan-type GlobalGenericTypeAlias bool
 */
class Bar
{

}

/**
 * @phpstan-import-type Exported from Foo as GlobalGenericTypeAlias
 */
class Baz
{

}
